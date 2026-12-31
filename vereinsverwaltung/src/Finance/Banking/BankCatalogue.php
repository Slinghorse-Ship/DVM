<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Complete read-only catalogues; only the requested page loads whole originals. */
trait BankCatalogue
{
    /** Only a fresh bank dialog may collect a TAN. Never reuse a worker challenge. */
    public function pendingBankApprovals():array
    {
        $actor=$this->actor(true);
        if(!$this->hasTable('fints_sync_runs'))return [];
        $q=$this->db->prepare(self::pendingApprovalSql());
        $q->execute([$actor['club_id']]);
        return self::activeApprovals($q->fetchAll());
    }

    /** Bind only the verified source club after checking finance write access. */
    public static function pendingApprovalSql():string
    {
        return "SELECT m.account_id,a.name,r.phase,r.started_at,
            CASE WHEN r.message LIKE 'Saldoabfrage %' THEN 'Saldoabfrage' WHEN r.message LIKE 'Umsatzabfrage %' THEN 'Umsatzabfrage' WHEN r.message LIKE 'Anmeldung bei %' THEN 'Anmeldung' ELSE 'Bankabruf' END approval_step,
            (SELECT MAX(b.started_at) FROM bank_import_runs b WHERE b.club_id=m.club_id AND b.mapping_id=m.id AND b.state='complete') imported
            FROM bank_account_mappings m JOIN finance_accounts a ON a.club_id=m.club_id AND a.id=m.account_id
            LEFT JOIN finance_account_settings s ON s.club_id=m.club_id AND s.account_id=m.account_id
            LEFT JOIN fints_sync_settings p ON p.club_id=m.club_id AND p.mapping_id=m.id
            JOIN fints_sync_runs r ON r.club_id=m.club_id AND r.mapping_id=m.id
            WHERE m.club_id=? AND m.provider='fints' AND m.environment='PRODUCTION' AND COALESCE(s.active,1)=1
            AND COALESCE(s.fints_read,1)=1 AND COALESCE(p.enabled,1)=1 AND r.state='needs_auth'
            AND r.id=(".FintsScheduledSync::LATEST_RUN_ID_SQL.")";
    }

    public static function activeApprovals(array $rows):array
    {
        return array_filter($rows,static fn($r)=>!$r['imported']||strtotime($r['imported'])<=strtotime($r['started_at']));
    }

    public function latestStatement(string $account):?array
    {
        return $this->latestStatements([$account])[$account]??null;
    }

    /** Fetch just one completed import per visible bank account, regardless of history size. */
    public function latestStatements(array $accounts):array
    {
        $club=$this->actor()['club_id'];
        if(!$accounts)return [];
        $marks=implode(',',array_fill(0,count($accounts),'?'));
        // Select the latest key once per account, then read its mapping's history
        // once. The date is for booked rows only, the review count for review and conflict rows
        // regardless of the bank status.
        $q=$this->db->prepare("SELECT a.id AS selected_account,b.*,facts.earliest,facts.outstanding
          FROM finance_accounts a
          JOIN LATERAL (
            SELECT h.id FROM bank_account_mappings m JOIN bank_import_runs h ON h.club_id=m.club_id AND h.mapping_id=m.id
            WHERE m.club_id=a.club_id AND m.account_id=a.id AND m.provider='fints' AND m.environment='PRODUCTION' AND h.state='complete'
            ORDER BY h.started_at DESC,h.id DESC LIMIT 1
          ) latest ON TRUE
          JOIN bank_import_runs b ON b.club_id=a.club_id AND b.id=latest.id
          JOIN LATERAL (
            SELECT /*+ NO_JOIN_INDEX(r bank_import_review) */
              MIN(CASE WHEN r.bank_status='BOOK' THEN r.booked_on END) AS earliest,
              COUNT(CASE WHEN r.state IN ('review','conflict') THEN 1 END) AS outstanding
            FROM bank_import_records r WHERE r.club_id=b.club_id AND r.mapping_id=b.mapping_id
          ) facts ON TRUE
          WHERE a.club_id=? AND a.id IN ($marks)");
        $q->execute([$club,...array_values($accounts)]);$statements=[];
        foreach($q as $run){
            $id=$run['selected_account'];unset($run['selected_account']);
            $statements[$id]=$run+BankImport::statementInfo($run);
        }
        return $statements;
    }

    /** Bank flows include transfers. Only the unused part of a split payment is outstanding. */
    public function bankYears(string $id):array
    {
        // Only the transaction started by bankCatalogueRead here is known to be
        // READ ONLY. Lock current settings for sharing there, preserving the
        // existing update locks in caller-owned transactions.
        $ownRead=!$this->db->inTransaction();
        return $this->bankCatalogueRead(function()use($id,$ownRead){
            $club=$this->actor()['club_id'];
            $accounts=$this->accountRows($this->actor(),false,sharedSettings:$ownRead);
            $account=array_column($accounts,null,'id')[$id]??null;
            if(!$account||!$account['active']||$account['kind']!=='offline')throw new DomainException('Bitte ein aktives Bankkonto wählen.');
            $today=$this->businessDay();
            // In our own read, test for club adjustments once in the same statement.
            // Keep the original subqueries inside caller-owned transactions.
            [$allocated,$fundingArgs]=$ownRead
                ? PaymentFunding::catalogueConsumption($this->db,$club)
                : [$this->transactionAllocatedSql(),[]];
            $q=$this->db->prepare('SELECT YEAR(booked_on) yr,COUNT(*) n,MIN(booked_on) first_day,
                SUM(GREATEST(cents,0)) incoming,SUM(GREATEST(-cents,0)) outgoing,
                SUM(unused>0) pending,SUM(IF(cents>0,unused,0)) pending_in,SUM(IF(cents<0,unused,0)) pending_out
                FROM (SELECT t.booked_on,t.cents,CASE WHEN t.reversal_of IS NOT NULL OR r.id IS NOT NULL THEN 0
                    ELSE GREATEST(0,ABS(t.cents)-('.$allocated.')) END unused
                    FROM finance_transactions t LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id
                    WHERE t.club_id=? AND t.account_id=? AND t.booked_on<=?) flows
                GROUP BY YEAR(booked_on) ORDER BY yr');
            $q->execute([...$fundingArgs,$club,$id,$today]);
            $balance=(int)$account['opening_cents'];$years=[];
            foreach($q as $r){
                $yr=(int)$r['yr'];
                $r['from']=min($r['first_day'],max($yr.'-01-01',$account['opened_on']));
                $r['to']=min($today,$yr.'-12-31');
                $r['opening']=$balance;
                $balance+=(int)$r['incoming']-(int)$r['outgoing'];
                $r['closing']=$balance;
                $years[$yr]=$r;
            }
            return array_reverse($years,true);
        });
    }

    /** Display projection only; closing and CSV retain the complete original cashbook contract. */
    private static function validateCashbookPeriod(string $from,string $to,string $opened):void
    {
        self::date($from);
        self::date($to);
        if($from<$opened||$to<$opened)throw new DomainException('Kassenzeitraum prüfen: Beginn frühestens bei Kontoeröffnung.');
        if($from>$to)throw new DomainException('Von-Datum liegt nach Bis-Datum.');
    }

    public function cashbookPage(string $id,string $from,string $to,mixed $page=1):array
    {
        $page=self::cataloguePage($page);
        return $this->bankCatalogueRead(function()use($id,$from,$to,$page){
            $account=$this->account($id);if($account['kind']!=='cash')throw new DomainException('Dieses Konto ist keine Barkasse.');
            self::validateCashbookPeriod($from,$to,$account['opened_on']);
            $a=$this->actor();
            $q=$this->db->prepare('SELECT COALESCE(SUM(CASE WHEN booked_on<? THEN cents ELSE 0 END),0) AS prior,COALESCE(SUM(CASE WHEN booked_on>=? THEN GREATEST(cents,0) ELSE 0 END),0) AS income,COALESCE(SUM(CASE WHEN booked_on>=? THEN GREATEST(-cents,0) ELSE 0 END),0) AS expense,COUNT(CASE WHEN booked_on>=? THEN 1 END) AS total FROM finance_transactions WHERE club_id=? AND account_id=? AND booked_on<=?');
            $q->execute([$from,$from,$from,$from,$a['club_id'],$id,$to]);$totals=$q->fetch();
            $opening=(int)$account['opening_cents']+(int)$totals['prior'];$income=(int)$totals['income'];$expense=(int)$totals['expense'];$closing=$opening+$income-$expense;
            $total=(int)$totals['total'];$size=40;$pages=max(1,(int)ceil($total/$size));$page=min($page,$pages);$rows=[];
            if($total){
                // The opening balance already includes all earlier days. Page one
                // needs no running sum across the rest of the period.
                $running=$page===1?'0':'SUM(cents) OVER (ORDER BY booked_on,(cents<0),id ROWS UNBOUNDED PRECEDING)';
                $positions="SELECT id,$running AS running_cents FROM finance_transactions
                    WHERE club_id=? AND account_id=? AND booked_on BETWEEN ? AND ?
                    ORDER BY booked_on,(cents<0),id LIMIT $size OFFSET ".(($page-1)*$size);
                // Limit the narrow projection before loading the original text and allocations.
                $q=$this->db->prepare('SELECT t.id,t.id AS transaction_id,t.booked_on AS day,t.counterparty,t.description,t.cents,t.reversal_of IS NOT NULL AS reversal,r.booked_on AS reversed_on,'.$this->transactionAllocatedSql().' AS allocated_cents,'.self::INTERNAL_ALLOCATED.' AS internal_cents,'.self::excessReturnAllocatedSql($this->db).' AS excess_return_cents,p.running_cents
                    FROM ('.$positions.') p JOIN finance_transactions t ON t.club_id=? AND t.account_id=? AND t.id=p.id
                    LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id
                    ORDER BY t.booked_on,(t.cents<0),t.id');
                $q->execute([$a['club_id'],$id,$from,$to,$a['club_id'],$id]);
                $byId=[];$balance=$opening;
                foreach($q as $row){
                    $balance=$page===1?$balance+(int)$row['cents']:$opening+(int)$row['running_cents'];
                    unset($row['running_cents']);
                    $row['remaining_cents']=($row['reversal']||$row['reversed_on'])?0:abs((int)$row['cents'])-(int)$row['allocated_cents'];
                    $row['receipts']=[];$row['balance']=$balance;
                    $byId[$row['id']]=$row;
                }
                $ids=array_keys($byId);
                $marks=implode(',',array_fill(0,count($ids),'?'));
                // Typed original receipt identities; never parse, translate or truncate GROUP_CONCAT output.
                $links=PaymentFunding::movementRows($this->db);
                $q=$this->db->prepare("WITH selected_payments AS (
                        SELECT club_id,id,reversal_of FROM finance_transactions
                        WHERE club_id=? AND account_id=? AND id IN ($marks)
                    ), links AS ($links)
                    SELECT DISTINCT l.movement_id AS transaction_id,e.id,e.display_number
                    FROM links l JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
                    ORDER BY l.movement_id,e.display_number,e.id");
                $q->execute([$a['club_id'],$id,...$ids]);foreach($q as $receipt)$byId[$receipt['transaction_id']]['receipts'][]=['id'=>$receipt['id'],'number'=>$receipt['display_number']];
                $rows=array_values($byId);
            }
            $pageOpening=$rows?$rows[0]['balance']-(int)$rows[0]['cents']:$opening;$pageClosing=$rows?$rows[array_key_last($rows)]['balance']:$opening;
            $q=$this->db->prepare('SELECT * FROM cash_closures WHERE club_id=? AND account_id=? ORDER BY closed_through DESC');$q->execute([$a['club_id'],$id]);$closures=$q->fetchAll();
            return ['account'=>$account,'from'=>$from,'to'=>$to,'opening'=>$opening,'closing'=>$closing,'income'=>$income,'expense'=>$expense,'rows'=>$rows,'closures'=>$closures,'page'=>$page,'pages'=>$pages,'total'=>$total,'size'=>$size,'page_opening'=>$pageOpening,'page_closing'=>$pageClosing];
        });
    }

    private static function cataloguePage(mixed $page):int
    {
        if((!is_int($page)&&!is_string($page))||!preg_match('/^[1-9][0-9]{0,6}$/D',(string)$page)||(int)$page>1000000)throw new DomainException('Seite als ganze Zahl zwischen 1 und 1000000 eingeben.');
        return (int)$page;
    }

    private function bankCatalogueRead(callable $read):array
    {
        $club=$this->actor()['club_id'];
        if($this->db->inTransaction()){
            // A caller-owned transaction may itself change permissions. Do not retain
            // any new principal or change its isolation, lifetime or write capability.
            $result=Database::withTableCache($this->db,$read);
        }else{
            $snapshot=function()use($club,$read){
                if($this->actor()['club_id']!==$club)throw new DomainException('Vereinszugang geändert.');
                return Database::withTableCache($this->db,$read);
            };
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            if($this->db instanceof MySqlDatabaseConnection){
                $result=Permissions::lockedRead($this->db,$this->actorId,$snapshot);
            }else{
                // Plain PDO adapters own their BEGIN hooks. Preserve the identity
                // check immediately after their actual transaction boundary.
                $this->db->beginTransaction();
                try{$result=$snapshot();$this->db->commit();}
                catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
            }
        }
        // Confirm the current grant again outside our read snapshot.
        if($this->actor()['club_id']!==$club)throw new DomainException('Vereinszugang geändert.');
        return $result;
    }

    /** Facets share the search/account/date scope, independently of the chosen status. */
    public function transactionsPage(array $filter=[],mixed $page=1,int $size=40):array
    {
        $page=self::cataloguePage($page);if(!in_array($size,[6,20,40,100],true))throw new DomainException('Seitengröße prüfen.');
        foreach(['account','exclude_account','q','from','to','direction','assignment','amount','preferred'] as $key){
            if(isset($filter[$key])&&!is_string($filter[$key]))throw new DomainException('Umsatzfilter prüfen.');
            $filter[$key]=self::field($filter,$key,in_array($key,['q'],true)?150:128);
        }
        if(!in_array($filter['direction'],['','income','expense'],true)||!in_array($filter['assignment'],['','pending','open','partial','assigned','reversal'],true))throw new DomainException('Zahlungsrichtung oder Zuordnungsstatus prüfen.');
        foreach(['from','to'] as $date)if($filter[$date]!=='')self::date($filter[$date]);
        if($filter['from']!==''&&$filter['to']!==''&&$filter['from']>$filter['to'])throw new DomainException('Von-Datum liegt nach Bis-Datum.');
        $amount=$filter['amount']===''?null:self::cents($filter['amount']);
        // Only use the grouped projection for catalogue snapshots, never
        // change the queries inside a caller-owned write transaction.
        $snapshot=!$this->db->inTransaction() || ($this->db instanceof MySqlDatabaseConnection && $this->db->pageRead()!==null);
        return $this->bankCatalogueRead(function()use($filter,$page,$size,$amount,$snapshot){
            $a=$this->actor();BankEvidence::primeCatalogue($this->db);$where=['t.club_id=?'];$args=[$a['club_id']];
            foreach(['account'=>'=','exclude_account'=>'<>'] as $key=>$operator)if($filter[$key]!==''){$this->account($filter[$key]);$where[]='t.account_id'.$operator.'?';$args[]=$filter[$key];}
            if($filter['direction']!=='')$where[]=$filter['direction']==='income'?'t.cents>0':'t.cents<0';
            foreach(['from'=>'>=','to'=>'<='] as $key=>$operator)if($filter[$key]!==''){$where[]='t.booked_on'.$operator.'?';$args[]=$filter[$key];}
            if($amount!==null){$where[]='ABS(t.cents)=?';$args[]=$amount;}
            if($filter['q']!==''){$where[]='(INSTR(LOWER(t.description),LOWER(?))>0 OR INSTR(LOWER(t.counterparty),LOWER(?))>0 OR INSTR(LOWER(a.name),LOWER(?))>0 OR t.id=?)';array_push($args,$filter['q'],$filter['q'],$filter['q'],$filter['q']);}
            $wholeJournal=$snapshot && count($where)===1;
            $where=implode(' AND ',$where);
            $joins=' FROM finance_transactions t JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id WHERE '.$where;
            // A name search needs the account join. Otherwise the account is
            // already guaranteed by the composite foreign key on the movement.
            $accounts=$filter['q']!==''?'JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id':'';
            [$allocated,$fundingArgs]=PaymentFunding::catalogueConsumption($this->db,$a['club_id']);
            $countAmount=$allocated;
            $adjustments='';
            $countArgs=$fundingArgs;
            if($wholeJournal)[$countAmount,$adjustments,$countArgs]=PaymentFunding::journalConsumption($this->db,$a['club_id']);
            $facts="WITH movements AS (
                SELECT t.id,t.booked_on,t.cents,t.reversal_of,r.id AS reversed_by,$countAmount AS allocated_cents
                FROM finance_transactions t $accounts$adjustments
                LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id WHERE $where
            ), classified AS (
                SELECT id,booked_on,CASE
                    WHEN reversal_of IS NOT NULL OR reversed_by IS NOT NULL THEN 'reversal'
                    WHEN ABS(cents)=allocated_cents THEN 'assigned'
                    WHEN allocated_cents>0 THEN 'partial' ELSE 'open' END AS assignment
                FROM movements
            )";
            $available=!empty($filter['available']);
            $states=match($filter['assignment']){
                'pending'=>['open','partial'],
                ''=>['open','partial','assigned','reversal'],
                default=>[$filter['assignment']]
            };
            if($available)$states=array_values(array_intersect($states,['open','partial']));
            $condition=$states?'assignment IN ('.implode(',',array_fill(0,count($states),'?')).')':'FALSE';
            $scope=$available?" WHERE assignment IN ('open','partial')":'';
            $preferred=$filter['preferred']!==''?'(id=?) DESC,':'';
            $sortArgs=$preferred!==''?[$filter['preferred']]:[];
            // Share the materialized payment facts between counts and page
            // selection. Even an empty or out-of-range page returns the counts.
            $offset=($page-1)*$size;
            // A stale page link still needs the final page. Only when visible
            // is empty, take up to one page from the opposite end of the same
            // classified rows, reversing every sort key including priority.
            $selection='visible';
            $tailArgs=[];
            if($offset>0){
                $reverse=$preferred!==''?'(id=?) ASC,':'';
                $selection="(SELECT id,booked_on FROM visible UNION ALL
                    (SELECT id,booked_on FROM classified
                     WHERE NOT EXISTS (SELECT 1 FROM visible) AND $condition
                     ORDER BY {$reverse}booked_on ASC,id ASC LIMIT $size)) AS chosen";
                $tailArgs=[...$states,...$sortArgs];
            }
            $sql=$facts.", counts AS (
                SELECT SUM(assignment='open') AS n_open,SUM(assignment='partial') AS n_partial,
                    SUM(assignment='assigned') AS n_assigned,SUM(assignment='reversal') AS n_reversal
                FROM classified $scope
            ), visible AS (
                SELECT id,booked_on FROM classified WHERE $condition
                ORDER BY {$preferred}booked_on DESC,id DESC LIMIT $size OFFSET $offset
            )
            SELECT counts.*,id FROM counts LEFT JOIN $selection ON TRUE
            ORDER BY {$preferred}booked_on DESC,id DESC";
            $q=$this->db->prepare($sql);
            $q->execute([...$countArgs,...$args,...$states,...$sortArgs,...$tailArgs,...$sortArgs]);
            $result=$q->fetchAll();
            $counts=[];
            foreach(['open','partial','assigned','reversal'] as $state)$counts[$state]=(int)$result[0]['n_'.$state];
            $total=0;
            foreach($states as $state)$total+=$counts[$state];
            $pages=max(1,(int)ceil($total/$size));
            $rows=[];
            if($total && $page>$pages){
                // The outer ordering already restored the normal direction.
                // Keep exactly the final remainder, including a full last page.
                $result=array_slice($result,-($total%$size?:$size));
            }
            $page=min($page,$pages);
            if($total){
                $ids=array_column($result,'id');
                $q=$this->db->prepare('SELECT t.*,a.name AS account_name,a.kind AS account_kind,r.booked_on AS reversed_on,'.$allocated.' AS allocated_cents,'.self::INTERNAL_ALLOCATED.' AS internal_cents,'.self::excessReturnAllocatedSql($this->db).' AS excess_return_cents'.$this->transactionSourceColumns().$joins.' AND t.id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
                $q->execute([...$fundingArgs,...$args,...$ids]);$byId=[];foreach($q as $row){$row['allocated_cents']=(int)$row['allocated_cents'];$row['remaining_cents']=($row['reversal_of']||$row['reversed_on'])?0:abs((int)$row['cents'])-$row['allocated_cents'];$row['transaction_id']=$row['id'];$row['day']=$row['booked_on'];$row['reversal']=$row['reversal_of']!==null;$byId[$row['id']]=$row;}
                foreach($ids as $id)$rows[]=$byId[$id];$rows=$this->bankProofRows($rows,$a['club_id']);
            }
            if($this->actor()['club_id']!==$a['club_id'])throw new DomainException('Vereinszugang geändert.');
            return compact('rows','total','counts','page','pages','size','filter');
        });
    }

    public function ownMovementCandidatesPage(string $source,mixed $page=1,mixed $search='',mixed $account=''):array
    {
        $t=$this->transactionDetail($source);
        return $this->transactionsPage(['available'=>true,'direction'=>$t['cents']<0?'income':'expense','exclude_account'=>$t['account_id'],'q'=>$search,'account'=>$account],$page,20);
    }

    /**
     * Both searches rank only narrow keys before loading their details.
     * The total and the visible rows belong to one SQL statement, including
     * when another session changes the last page. An empty set has page 1.
     * Both SQL fragments are internal, with filters supplied as parameters.
     */
    private function matchingPage(string $eligible,string $details,array $args,int $page):array
    {
        $size=20;
        $offset=($page-1)*$size;
        $q=$this->db->prepare("WITH $eligible, visible AS (
            SELECT * FROM eligible
            WHERE position_no>LEAST($offset,((candidate_count-1) DIV $size)*$size)
            ORDER BY position_no LIMIT $size
        ) $details ORDER BY v.position_no");
        $q->execute($args);
        $total=0;$rows=[];
        foreach($q as $row){
            $total=(int)$row['candidate_count'];
            unset($row['candidate_count']);
            $rows[]=$row;
        }
        $pages=max(1,(int)ceil($total/$size));
        $page=min($page,$pages);
        return compact('rows','total','page','pages','size');
    }

    public function paymentCandidatesPage(string $source,mixed $page=1,mixed $search=''):array
    {
        $page=self::cataloguePage($page);if(!is_string($search))throw new DomainException('Belegsuche prüfen.');
        return $this->bankCatalogueRead(function()use($source,$page,$search){
            $t=$this->transactionDetail($source);$filter=['status'=>'open','direction'=>$t['cents']<0?'expense':'income','q'=>$search];
            [$where,$args]=$this->entryWhere($filter);
            $allocated=$this->allocatedSql();
            $eligible="balances AS (
                SELECT e.club_id,e.id,e.document_date,e.number,e.amount_cents,$allocated AS allocated_cents
                FROM finance_entries e LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
                WHERE $where AND r.entry_id IS NULL
            ), eligible AS (
                SELECT /*+ NO_MERGE(balances) */ club_id,id,allocated_cents,COUNT(*) OVER() AS candidate_count,
                    ROW_NUMBER() OVER(ORDER BY (amount_cents-allocated_cents=?) DESC,document_date DESC,number DESC,id DESC) AS position_no
                FROM balances WHERE amount_cents>allocated_cents
            )";
            $join='JOIN visible v ON v.club_id=e.club_id AND v.id=e.id';
            $details=$this->entrySelect('v.allocated_cents',$join,'v.candidate_count,').'e.club_id=?';
            $result=$this->matchingPage($eligible,$details,[...$args,$t['remaining_cents'],$t['club_id']],$page);
            $result['rows']=array_map($this->paymentState(...),$result['rows']);
            return $result+['filter'=>$filter];
        });
    }
}
