<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
require_once __DIR__.'/StatementHistory.php';
require_once __DIR__.'/DuesReview.php';
require_once __DIR__.'/PastDues.php';
require_once __DIR__.'/AccountFees.php';
require_once __DIR__.'/QuickMatching.php';

/** Allocation changes classify an existing movement; they never move money. */
trait PaymentMatching
{
    use StatementHistory;
    use DuesReview;
    use PastDues;
    use AccountFees;
    use QuickMatching;
    private function allocatedSql():string{return PaymentFunding::paidSql($this->db,'e');}
    private function transactionAllocatedSql():string{return PaymentFunding::consumedSql($this->db);}

    private function bankSourcesAvailable():bool
    {
        return (bool)(Permissions::pageModules($this->db)['bank_sources']??$this->hasTable('bank_transaction_sources'));
    }

    /** Preserve the stored legacy enum; a bank confirmation is separate, auditable provenance. */
    private function transactionSourceColumns(bool $current=false):string
    {
        if(!$this->bankSourcesAvailable())return '';
        return ',t.source AS recorded_source';
    }

    private function bankProofRows(array $rows,string $club,bool $current=false):array
    {
        if(!$rows||!array_key_exists('recorded_source',$rows[0]))return $rows;
        return BankEvidence::annotate($this->db,$club,$rows,$current);
    }

    public static function decimal(int $cents):string
    {
        return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
    }

    /** Close only the outstanding claim. No invented transaction, date, account or tax payment. */
    public function historicalCutoff():?string
    {
        $club=$this->actor()['club_id'];
        return $this->receiptRows('cutoff',$club,function()use($club){
            $q=$this->db->prepare('SELECT MIN(opened_on) FROM finance_accounts WHERE club_id=?');
            $q->execute([$club]);
            return [$q->fetchColumn()?:null];
        })[0];
    }

    public function confirmPastExpense(string $id,int $version,string $proof,bool $undo=false):void
    {
        $this->transaction(function()use($id,$version,$proof,$undo){
            $a=$this->actor(true);
            $proof=trim($proof);
            if(mb_strlen($proof)<8||mb_strlen($proof)>300)throw new DomainException('Bitte die Grundlage der Bestätigung angeben.');
            $q=$this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT');
            $q->execute([$a['club_id'],$id]);$e=$this->currentEntry($id);
            $cutoff=$this->historicalCutoff();
            if($e['kind']!=='expense'||$e['reversed_on']||(int)$e['version']!==$version||$e['allocated_cents']||
                ($undo?!$e['past_settled']:($e['status']!=='open'||!$cutoff||$e['document_date']>=$cutoff||$e['document_date']>=$this->businessDay())))
                throw new DomainException('Nur unveränderte Altbelege vor Beginn der Kontoführung ohne zugeordnete Zahlung bestätigen.');
            UnpaidExpenseChanges::assertIdle($this->db,$this->actorId,$id);
            $q=$this->db->prepare("SELECT id FROM finance_reimbursement_claims WHERE club_id=? AND entry_id=? AND state<>'cancelled' FOR SHARE NOWAIT");
            $q->execute([$a['club_id'],$id]);
            if($q->fetchColumn())throw new DomainException('Erstattungsfall zuerst prüfen.');
            $note=($undo?'Altbeleg wieder geöffnet':'Vor Beginn der Kontoführung bezahlt, keine Erstattung offen').' · '.$proof;
            $q=$this->db->prepare("UPDATE finance_entries SET notes=CONCAT(COALESCE(notes,''),CHAR(10),?),version=version+1 WHERE club_id=? AND id=? AND version=? AND paid_on IS NULL AND account_id IS NULL");
            $q->execute([$note,$a['club_id'],$id,$version]);
            if($q->rowCount()!==1)throw new DomainException('Ursprüngliche Zahlung prüfen.');
            $this->audit($a,$undo?'finance.entry.history.reopen':'finance.entry.history.confirm',$id,$version+1);
        });
    }

    /** Separate from actual payment dates and allocations, including on strict MySQL schemas. */
    public static function pastSettledSql(bool $lock=false):string
    {
        return "(e.kind='expense' AND e.status='open' AND INSTR(e.notes,'Vor Beginn der Kontoführung bezahlt, keine Erstattung offen · ')>0 AND
            COALESCE((SELECT h.action FROM audit_events h WHERE h.club_id=e.club_id AND h.object_id=e.id
                AND h.action IN ('finance.entry.history.confirm','finance.entry.history.reopen')
                ORDER BY h.sequence DESC LIMIT 1".($lock?' FOR SHARE NOWAIT':'')."),'')='finance.entry.history.confirm')";
    }

    private function paymentState(array $row):array
    {
        $row['allocated_cents']=(int)$row['allocated_cents'];
        $row['remaining_cents']=(int)$row['amount_cents']-$row['allocated_cents'];
        $row['past_settled']=!empty($row['past_settled'])&&!$row['allocated_cents']&&!$row['reversed_on'];
        if($row['past_settled']){$row['remaining_cents']=0;$row['status']='paid';}
        $row['payment_state']=$row['reversed_on']?'reversed':($row['status']==='cancelled'?'cancelled':($row['remaining_cents']===0?'paid':($row['allocated_cents']>0?'partial':'open')));
        return $row;
    }
    /** Each panel may reuse one ordinary result only while the same verified
     * page transaction is alive. Current proofs always take physical locks. */
    private static ?\WeakMap $movementPanels=null;
    private function movementRows(array $actor,string $panel,string $id,callable $read):array
    {
        if(!Permissions::verifiedPage($this->db,$this->actorId))return $read();
        $page=$this->db->pageRead();
        $key=[$actor['club_id'],$this->actorId,$id];
        $saved=self::$movementPanels[$page][$panel]??null;
        if($saved && $saved['key']===$key)return $saved['rows'];
        $rows=$read();
        if(count($rows)<=100){
            self::$movementPanels??=new \WeakMap();
            self::$movementPanels[$page]??=[];
            self::$movementPanels[$page][$panel]=compact('key','rows');
        }
        return $rows;
    }

    /** The manager opens one original with shared locks before displaying
     * return and settlement panels. The page transaction retains those locks.
     * A write, a different source or a plain snapshot cannot supply this proof. */
    public function originalMovement(string $id):array
    {
        if(!Permissions::verifiedPage($this->db,$this->actorId))return $this->transactionDetail($id,true);
        $actor=$this->actor();
        $row=$this->readTransactionDetail($actor,$id,true,$returned);
        if($row['id']===$id){
            $page=$this->db->pageRead();
            self::$movementPanels??=new \WeakMap();
            self::$movementPanels[$page]??=[];
            self::$movementPanels[$page]['original']=['actor'=>$this->actorId,'row'=>$row,'returned'=>$returned];
            // The locked original is already a complete display row. Reuse it
            // only in this verified page and preserve MySQL SUM's decimal string
            // for ordinary readers. Explicit current reads bypass movementRows.
            $display=$row;
            $display['allocated_cents']=(string)$row['allocated_cents'];
            self::$movementPanels[$page]['movement']=[
                'key'=>[$actor['club_id'],$this->actorId,$id],'rows'=>$display,
            ];
        }
        return $row;
    }

    private function reviewedMovement(string $id,?int &$returned=null):array
    {
        if(!$this->db->inTransaction())throw new DomainException('Aktuelle Zahlungsprüfung benötigt einen gemeinsamen Speichervorgang.');
        $actor=$this->actor();
        if(Permissions::verifiedPage($this->db,$this->actorId)){
            $saved=self::$movementPanels[$this->db->pageRead()]['original']??null;
            if($saved && $saved['actor']===$this->actorId && $saved['row']['club_id']===$actor['club_id'] && $saved['row']['id']===$id){
                $returned=$saved['returned'];
                return $saved['row'];
            }
        }
        return $this->readTransactionDetail($actor,$id,true,$returned);
    }

    public function transactionDetail(string $id,bool $current=false):array
    {
        if($current&&!$this->db->inTransaction())throw new DomainException('Aktuelle Zahlungsprüfung benötigt einen gemeinsamen Speichervorgang.');
        $a=$this->actor();
        if($current)return $this->readTransactionDetail($a,$id,true);
        return $this->movementRows($a,'movement',$id,fn()=>$this->readTransactionDetail($a,$id,false));
    }
    private function readTransactionDetail(array $a,string $id,bool $current,?int &$returned=null):array
    {
        $q=$this->db->prepare('SELECT t.*,a.name AS account_name,a.kind AS account_kind,'.($current?'0':$this->transactionAllocatedSql()).' AS allocated_cents,r.id AS reversed_by,r.booked_on AS reversed_on'.$this->transactionSourceColumns(true).' FROM finance_transactions t JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id WHERE t.club_id=? AND t.id=?'.($current?' FOR SHARE NOWAIT':''));
        $q->execute([$a['club_id'],$id]);$t=$q->fetch();if(!$t)throw new DomainException('Kontotransaktion nicht verfügbar.');
        if(array_key_exists('recorded_source',$t)){$proofs=BankEvidence::proofs($this->db,$a['club_id'],[$id],$current)[$id]??[];$t=array_replace($t,BankEvidence::describe($t,$proofs));}
        if($current){
            // Independent locking reads keep both sets additive. Include voided allocations
            // in the lock range, but count only active amounts. Re-read at every check.
            [$allocated,$internal]=PreparedQueries::read($this->db,
                'SELECT (SELECT COALESCE(SUM(CASE WHEN l.voided_at IS NULL THEN l.cents ELSE 0 END),0)
                           FROM finance_allocations l FORCE INDEX (allocations_transaction)
                          WHERE l.club_id=? AND l.transaction_id=? FOR SHARE NOWAIT) AS allocated,
                        (SELECT COALESCE(SUM(m.cents),0) FROM finance_internal_movements m
                          WHERE m.club_id=? AND (m.outgoing_id=? OR m.incoming_id=?) AND m.voided_at IS NULL FOR SHARE NOWAIT) AS internal_cents',
                [$a['club_id'],$id,$a['club_id'],$id,$id],\PDO::FETCH_NUM);
            $t['allocated_cents']=(int)$allocated+(int)$internal;
        }
        if($current&&self::excessReturnsAvailable($this->db)){$q=$this->db->prepare('SELECT cents FROM finance_excess_returns WHERE club_id=? AND (source_id=? OR returned_id=?) AND voided_at IS NULL FOR SHARE NOWAIT');$q->execute([$a['club_id'],$id,$id]);foreach($q as $movement)$t['allocated_cents']+=(int)$movement['cents'];}
        if($current){$partial=PaymentFundingLedger::counter($this->db,$a['club_id'],$id,true);$returned=(int)$partial['cents'];$t['allocated_cents']+=$returned;}
        $t['remaining_cents']=($t['reversal_of']||$t['reversed_on'])?0:abs((int)$t['cents'])-(int)$t['allocated_cents'];return $t;
    }
    public function transactions(array $filter=[]):array
    {
        $a=$this->actor();$where=['t.club_id=?'];$params=[$a['club_id']];
        if(($filter['account']??'')!==''){$this->account($filter['account']);$where[]='t.account_id=?';$params[]=$filter['account'];}
        if(!empty($filter['available']))$where[]='t.reversal_of IS NULL AND r.id IS NULL AND abs(t.cents)>'.$this->transactionAllocatedSql();
        if(($filter['direction']??'')!==''){
            if(!in_array($filter['direction'],['income','expense'],true))throw new DomainException('Ungültige Zahlungsrichtung.');
            $where[]=$filter['direction']==='expense'?'t.cents<0':'t.cents>0';
        }
        if(($filter['q']??'')!==''){$q=self::field($filter,'q',150);$where[]='(instr(lower(t.description),lower(?))>0 OR instr(lower(t.counterparty),lower(?))>0)';array_push($params,$q,$q);}
        $q=$this->db->prepare('SELECT t.*,a.name AS account_name,'.$this->transactionAllocatedSql().' AS allocated_cents,r.booked_on AS reversed_on'.$this->transactionSourceColumns().' FROM finance_transactions t JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id WHERE '.implode(' AND ',$where).' ORDER BY t.booked_on DESC,t.id LIMIT 1001');
        $q->execute($params);$rows=$q->fetchAll();if(count($rows)>1000)throw new DomainException('Mehr als 1.000 Umsätze. Bitte Konto oder Suche eingrenzen.');
        foreach($rows as &$t)$t['remaining_cents']=abs((int)$t['cents'])-(int)$t['allocated_cents'];unset($t);return $this->bankProofRows($rows,$a['club_id']);
    }
    public function allocations(string $id,bool $byTransaction=false,bool $current=false):array
    {
        if($current&&!$this->db->inTransaction())throw new DomainException('Aktuelle Zahlungsprüfung benötigt einen gemeinsamen Speichervorgang.');
        $a=$this->actor();
        if($byTransaction){
            if($current)$this->reviewedMovement($id);
            else $this->transactionDetail($id);
        }elseif($current)$this->currentEntry($id);
        else $this->entry($id);
        if($current)return $this->readAllocations($a,$id,$byTransaction,true);
        if($byTransaction)return $this->movementRows($a,'movement_links',$id,fn()=>$this->readAllocations($a,$id,true,false));
        if($this->emptyReceiptPanel($id,'allocations'))return [];
        return $this->receiptRows('receipt_links',$id,fn()=>$this->readAllocations($a,$id,false,false));
    }
    private function readAllocations(array $a,string $id,bool $byTransaction,bool $current):array
    {
        $index=$byTransaction?'allocations_transaction':'allocations_entry';
        $q=$this->db->prepare('SELECT l.*,e.number,e.display_number,e.description AS entry_description,e.kind,e.version AS entry_version,t.booked_on,t.account_id,t.description AS transaction_description,t.version AS transaction_version,t.reversal_of,a.name AS account_name,r.booked_on AS reversed_on FROM finance_allocations l FORCE INDEX ('.$index.') STRAIGHT_JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id WHERE l.club_id=? AND l.'.($byTransaction?'transaction_id':'entry_id').'=? ORDER BY t.booked_on,l.id'.($current?' FOR SHARE NOWAIT':''));
        $q->execute([$a['club_id'],$id]);return $q->fetchAll();
    }
    private static function requestKey(string $key):void
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Formular neu öffnen.');
    }
    public function createTransaction(array $data,string $key):string
    {
        $id=$this->transaction(function()use($data,$key){$id=$this->insertTransaction($data,$key);$this->autoMatchLocked($id);return $id;});
        DonationPreparation::afterTransaction($this->db,$this->actorId,$id);return $id;
    }
    private function insertTransaction(array $data,string $key,?string $reversalOf=null,bool $notify=true):string
    {
        $a=$this->actor();self::requestKey($key);
        $accountId=self::field($data,'account',100,true);$this->lockMovementAccount($accountId);$account=$this->account($accountId);
        return $this->storeLockedTransaction($a,$account,$data,$key,$reversalOf,$notify,activeBankAccount:false);
    }

    /** Only the bank writer has already locked and checked the active setting before replay. */
    private function storeLockedTransaction(array $a,array $account,array $data,string $key,?string $reversalOf,bool $notify,bool $activeBankAccount,?array &$newLocks=null):string
    {
        $newLocks=null;
        $date=self::field($data,'booked_on',10,true);self::date($date);
        $direction=self::field($data,'direction',10,true);$amount=self::cents(self::field($data,'amount',30,true));
        $description=self::field($data,'description',500,true);$counterparty=self::field($data,'counterparty',200);
        if(!$amount||!in_array($direction,['income','expense'],true))throw new DomainException('Positiven Betrag und Zahlungsrichtung prüfen.');
        $cents=$direction==='expense'?-$amount:$amount;
        $fingerprint=hash('sha256',json_encode([$account['id'],$date,$cents,$description,$counterparty,$reversalOf],JSON_THROW_ON_ERROR));
        $q=$this->db->prepare('SELECT id,fingerprint FROM finance_transactions WHERE club_id=? AND request_key=?');$q->execute([$a['club_id'],$key]);
        if($old=$q->fetch()){if(!hash_equals($old['fingerprint'],$fingerprint))throw new DomainException('Dieses Formular wurde bereits mit anderen Daten gespeichert. Bitte neu öffnen.');return $old['id'];}
        if($activeBankAccount){
            // Refresh the writer and its current role before the financial mutation.
            $a=$this->actor(true);
            if($a['club_id']!==$account['club_id'])throw new DomainException('Vereinszugang geändert.',403);
        }elseif($reversalOf===null){
            $this->requireActiveAccount($account['id']);
        }
        if($date<$account['opened_on'])throw new DomainException('Dieses Konto wird ab '.date('d.m.Y',strtotime($account['opened_on'])).' geführt. Frühere Zahlungen am Altbeleg bestätigen oder zuerst den Kontoauszug ergänzen.');
        if($date>$this->businessDay())throw new DomainException('Das Zahlungsdatum darf nicht in der Zukunft liegen.');
        if($account['kind']==='cash'){$this->assertUnclosed($account['id'],$date);$this->assertCashBalance($account,$date,$cents);}
        $id=bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,reversal_of,request_key,fingerprint) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$a['club_id'],$account['id'],$date,$counterparty,$description,$cents,$reversalOf?'reversal':'manual',$reversalOf,$key,$fingerprint]);
        // Only a successful INSERT owns this movement exclusively. An idempotent
        // return above must still take the ordinary row locks during allocation.
        if($activeBankAccount)$newLocks=[$a['club_id'],$id,$account['id']];
        $this->audit($a,'finance.transaction.created',$id,1);if($notify)ManagerNotifications::paymentReceived($this->db,$a['club_id'],$id);return $id;
    }
    public function allocate(string $transactionId,int $transactionVersion,string $entryId,int $entryVersion,string $amount,string $key):string
    {
        try{
            // Optional funding tables are checked repeatedly while locking and refreshing the same receipt.
            // Share only table existence for this command. All balances and authorizations remain live reads.
            $id=$this->transaction(fn()=>Database::withTableCache($this->db,fn()=>
                $this->insertAllocation($transactionId,$transactionVersion,$entryId,$entryVersion,$amount,$key,standalone:true)));
        }catch(\PDOException $busy){
            if($this->db->inTransaction() || !in_array((int)($busy->errorInfo[1]??0),[1205,1213,3572],true))throw $busy;
            throw new DomainException('Umsatz oder Beleg wird gerade bearbeitet. Bitte erneut prüfen.',409,$busy);
        }
        DonationPreparation::afterSource($this->db,$this->actorId,'entry',$entryId);return $id;
    }
    /** Restricted to the displayed contacts. A family shares one allocation total. */
    private function declaredPayments(string $club,int $year,bool $annual=false):array
    {
        $q=$this->db->prepare("SELECT payload FROM club_settings WHERE club_id=? AND section='dues_history'");
        $q->execute([$club]);
        $payload=(string)$q->fetchColumn();
        // Keep this ordinary read after the locked assignment checks, per payer.
        // For a compact expired statement the first cutoff is decisive only
        // when no duplicate (including escaped) key can override it.
        if($annual && preg_match('/\A\{"basis":"club_statement","through":([1-9][0-9]{3}),/',$payload,$match)
            && $year>(int)$match[1] && !str_contains($payload,'\\') && substr_count($payload,'"through"')===1){
            return [];
        }
        return self::historyForYear($payload,$year);
    }

    private static function historyForYear(string $payload,int $year):array
    {
        $history=json_decode($payload,true);
        if(($history['basis']??'')!=='club_statement'||$year>($history['through']??0))return [];
        return array_fill_keys($history['years'][$year]??[],true);
    }

    public function memberPaymentStates(array $ids,int $year):array
    {
        $club=$this->actor()['club_id'];
        if(!$ids)return [];
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $sql="SELECT DISTINCT m.contact_id,e.display_number,e.id entry_id,e.amount_cents,e.status,e.notes,r.reversed_on,
              ".$this->allocatedSql()." allocated_cents
              FROM memberships m
              LEFT JOIN member_dues_people d ON d.club_id=m.club_id AND d.contact_id=m.contact_id AND d.year=?
              LEFT JOIN finance_entries e ON e.club_id=d.club_id AND e.id=d.entry_id AND e.kind='contribution'
              LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
              WHERE m.club_id=? AND m.starts_on<=? AND (m.ends_on IS NULL OR m.ends_on>=?)
              AND m.contact_id IN ($marks)";
        $q=$this->db->prepare($sql);
        $declared=$this->declaredPayments($club,$year);
        $q->execute([$year,$club,$year.'-12-31',$year.'-01-01',...$ids]);
        return $this->paymentBadges($q,$declared);
    }

    private function paymentBadges(iterable $rows,array $declared):array
    {
        $out=[];
        foreach($rows as $r){
            $details=json_decode((string)$r['notes'],true);
            $state=$r['amount_cents']>0?$this->paymentState($r)['payment_state']:'unknown';
            $history=$state==='unknown'&&!$r['entry_id']&&isset($declared[$r['contact_id']]);
            $out[$r['contact_id']]=['state'=>$history?'paid':$state,'family'=>!empty($details['family']),
                'open_cents'=>$r['amount_cents']>0?max(0,(int)$r['amount_cents']-(int)$r['allocated_cents']):null,
                'historical'=>$history,'voucher'=>$r['display_number'],'entry_id'=>$r['entry_id']];
        }
        return $out;
    }

    public static function catalogueYear(array $query,array $filters):int
    {
        $current=(int)substr(self::today(),0,4);
        return filter_var($query['dues_year']??substr($filters['as_of'],0,4),FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>2000,'max_range'=>$current+1]])?:$current;
    }

    /** Join only visible contacts. The annual assignment is unique per club, person and year.
     * Return the two list-wide values once, even when the requested page is empty. */
    public function catalogueDuesSql(int $year,int $currentYear): array
    {
        $club=$this->actor()['club_id'];
        $former='NULL';
        $parameters=[$club];
        if ($year<$currentYear && (new Registry($this->db,$this->actorId))->canReadProfiles()) {
            $former="(SELECT JSON_ARRAYAGG(JSON_OBJECT('name',f.name,'id',f.id,'display_number',f.display_number,
                           'status',f.status,'amount_cents',f.amount_cents,'reversed_on',f.reversed_on,
                           'allocated_cents',f.allocated_cents,'pos',f.pos))
                       FROM (SELECT old.*,ROW_NUMBER() OVER (ORDER BY old.name) pos FROM (".$this->formerDuesSql().") old) f)";
            array_push($parameters,$club,$year,(string)$year);
        }
        $columns=",
            IF(v.first_row=1 OR v.id IS NULL,(SELECT payload FROM club_settings WHERE club_id=? AND section='dues_history'),NULL) _history,
            IF(v.first_row=1 OR v.id IS NULL,$former,NULL) _former,
            EXISTS(SELECT 1 FROM memberships m WHERE m.club_id=c.club_id AND m.contact_id=c.id
                   AND m.starts_on<=? AND (m.ends_on IS NULL OR m.ends_on>=?)) _covered,
            e.display_number _number,e.id _entry,e.amount_cents _amount,e.status _status,e.notes _notes,
            rev.reversed_on _reversal,".$this->allocatedSql()." _allocated";
        $joins=" LEFT JOIN member_dues_people d ON d.club_id=c.club_id AND d.contact_id=c.id AND d.year=?
                 LEFT JOIN finance_entries e ON e.club_id=d.club_id AND e.id=d.entry_id AND e.kind='contribution'
                 LEFT JOIN finance_reversals rev ON rev.club_id=e.club_id AND rev.entry_id=e.id";
        return [$columns,$joins,[...$parameters,$year.'-12-31',$year.'-01-01',$year]];
    }

    /** Consume financial columns before handing the original contact shape to the view. */
    public function extractCatalogueDues(array &$rows,int $year):array
    {
        $history=self::historyForYear((string)($rows[0]['_history']??''),$year);
        $former=json_decode($rows[0]['_former']??'[]',true,16,JSON_THROW_ON_ERROR);
        usort($former,static fn($a,$b)=>$a['pos']<=>$b['pos']);
        $payments=[];
        foreach ($rows as &$row) {
            if ($row['_covered']) {
                $payments[]=['contact_id'=>$row['id'],'display_number'=>$row['_number'],'entry_id'=>$row['_entry'],
                    'amount_cents'=>$row['_amount'],'status'=>$row['_status'],'notes'=>$row['_notes'],
                    'reversed_on'=>$row['_reversal'],'allocated_cents'=>$row['_allocated']];
            }
            unset($row['_history'],$row['_former'],$row['_covered'],$row['_number'],$row['_entry'],
                $row['_amount'],$row['_status'],$row['_notes'],$row['_reversal'],$row['_allocated']);
        }
        unset($row);
        if (($rows[0]['id']??null)===null) $rows=[];
        return ['year'=>$year,'states'=>$this->paymentBadges($payments,$history),
            'former'=>array_map($this->paymentState(...),$former)];
    }

    /** One option per debtor, including families with several covered members. */
    public function duesPayers(bool $lock=false):array
    {
        $club=$this->actor(true)['club_id'];
        // Read the club's families once, including all matches for each payer.
        // The outer locking clause does not lock a materialized subquery.
        $share=$lock?' FOR SHARE NOWAIT':'';
        $sql="SELECT /*+ NO_MERGE(f) */ c.id,c.name,f.id family_id,f.name family_name FROM contacts c
          LEFT JOIN (SELECT club_id,id,name,payer_contact_id FROM member_families
                     WHERE club_id=?$share) f ON f.club_id=c.club_id AND f.payer_contact_id=c.id
          WHERE c.club_id=? AND c.archived_at IS NULL AND (f.id IS NOT NULL OR
          (EXISTS(SELECT 1 FROM memberships m FORCE INDEX (membership_contact) WHERE m.club_id=c.club_id AND m.contact_id=c.id)
          AND NOT EXISTS(SELECT 1 FROM member_family_people p WHERE p.club_id=c.club_id AND p.contact_id=c.id)))
          ORDER BY c.name,c.id,f.id";
        $q=$this->db->prepare($sql.$share);
        $q->execute([$club,$club]);$rates=ContributionRates::all($this->db,$club,$lock);$out=[];
        foreach($q as $r){
            $rate=$rates[$r['family_id']?'family':'single'];
            $out[hash('sha256',json_encode([$r,$rate],JSON_THROW_ON_ERROR))]=$r+$rate;
        }
        return $out;
    }

    /** Reuse the annual entry. A confirmed partial payment leaves the balance outstanding. */
    public function assignAnnualPayment(string $id,int $version,string $choice,string $year,string $key,?string $amount=null,bool $partial=false,bool $quick=false):void
    {
        if(!preg_match('/^20[0-9]{2}$/D',$year))throw new DomainException('Beitragsjahr prüfen.');
        $assign=function()use($id,$version,$choice,$year,$key,$amount,$partial,$quick){
            $this->lockMovements([$id]);$t=$this->transactionDetail($id,true);
            if((int)$t['version']!==$version||$t['cents']<=0||$t['remaining_cents']<=0||$t['reversal_of']||$t['reversed_on'])
                throw new DomainException('Nur einen aktuellen offenen Zahlungseingang zuordnen.');
            $payers=$this->duesPayers(true);
            $payer=$payers[$choice]??throw new DomainException('Beitragszahler oder Tarif geändert. Bitte neu auswählen.');
            if($quick){
                $this->checkQuickSource($t);
                $rate=(int)$payer['amount_cents'];
                if($t['allocated_cents']||$rate<=0||$t['remaining_cents']<$rate||$partial!==($t['remaining_cents']>$rate)||
                    self::cents((string)$amount)!==$rate)
                    throw new DomainException('Bitte Teilzahlungen und abweichende Beträge über die Details zuordnen.');
                $hint=$this->duesHints($t,$payers);
                $matches=array_filter($hint['names'],static fn($n)=>$n['score']>=5);
                $verified=$partial?mb_strtolower(trim($t['counterparty']))===mb_strtolower(trim($payer['name'])):true;
                if(!$verified||count($matches)!==1||$hint['multiple']||$hint['year']!==$year||($hint['names'][$choice]['score']??0)<($partial?6:7))
                    throw new DomainException('Name und Beitragsjahr bitte in den Details prüfen.');
            }
            $family=$payer['family_id']??'';
            $club=$this->actor(true)['club_id'];
            $q=$this->db->prepare('SELECT 1 FROM memberships WHERE club_id=? AND contact_id=? AND starts_on<=? AND (ends_on IS NULL OR ends_on>=?) FOR SHARE NOWAIT');
            $q->execute([$club,$payer['id'],$year.'-12-31',$year.'-01-01']);
            if(!$q->fetchColumn())throw new DomainException('Keine Mitgliedschaft des Zahlers im gewählten Beitragsjahr.');
            $q=$this->db->prepare('SELECT entry_id FROM member_dues_people WHERE club_id=? AND contact_id=? AND year=? FOR SHARE NOWAIT');
            $q->execute([$club,$payer['id'],$year]);$prior=$q->fetchColumn();
            $existing=$prior&&!$quick;
            $entry=$existing?$prior:$this->annualContribution($payer['id'],(int)$year,$family,$t['booked_on'],true);
            $e=$this->currentEntry($entry);$details=json_decode($e['notes'],true);
            if(($details['payer']??null)!==$payer['id']||(!$existing&&($details['family']??'')!==$family)||$e['kind']!=='contribution'||(int)($details['year']??0)!==(int)$year||
                $e['status']!=='open'||$e['reversed_on']||(!$existing&&(int)$e['amount_cents']!==(int)$payer['amount_cents']))
                throw new DomainException('Jahresbeitrag bereits bezahlt, storniert oder abweichender Tarif. Bitte bestehenden Beleg prüfen.');
            $cents=$amount===null?$t['remaining_cents']:self::cents($amount);
            if($cents<=0||$cents>$t['remaining_cents']||$cents>$e['remaining_cents'])
                throw new DomainException('Zu hoher oder ungültiger Betrag. Am Beitrag sind noch '.self::decimal($e['remaining_cents']).' EUR offen.');
            if(!$partial&&($cents!==$t['remaining_cents']||$cents!==$e['remaining_cents']))
                throw new DomainException('Bitte die Teilzuordnung ausdrücklich bestätigen.');
            $positions=$this->positions('entry',$entry,true);
            $pos=$positions[0]??null;
            if(count($positions)===1&&$pos['sphere']===''&&$pos['account_code']===''&&(int)$pos['tax_rate']===0&&
                $e['kind']==='contribution'&&$e['category']==='membership'&&!empty($this->taxAccounts(TaxCatalog::assignmentYear((int)substr($e['document_date'],0,4)))['40000']['active'])){
                $this->updatePositionsLocked('entry',$entry,(int)$e['version'],[['description'=>$pos['description'],'amount'=>self::decimal((int)$pos['gross_cents']),
                    'tax_rate'=>'0','sphere'=>'1','account'=>'40000']],'Bestätigter Mitgliedsbeitrag ohne Gegenleistung.');
                $e=$this->currentEntry($entry);
            }
            if($quick){
                $rows=$this->positions('entry',$entry,true);
                if(count($rows)!==1||$rows[0]['sphere']!=='1'||$rows[0]['account_code']!=='40000'||(int)$rows[0]['tax_rate']!==0||
                    (int)$rows[0]['gross_cents']!==$cents||$e['category']!=='membership')
                    throw new DomainException('Buchungskonto und Bereich am Beitragsbeleg prüfen. Die Zuordnung wurde nicht gespeichert.');
            }
            // lockMovements already owns both rows FOR UPDATE in this transaction.
            // Only pass their identity. Allocation rereads the evidence and balances.
            $this->insertAllocation($id,$version,$entry,(int)$e['version'],self::decimal($cents),$key,
                newLocks:[$t['club_id'],$t['id'],$t['account_id']]);
            return $entry;
        };
        // Rebind and execute every role, schema and receipt check under its original locks.
        $entry=$this->transaction(fn()=>Permissions::withActorStatement($this->db,
            fn()=>PreparedQueries::withBatchReads($this->db,$assign)));
        DonationPreparation::afterSource($this->db,$this->actorId,'entry',$entry);
    }

    /** Classify an existing movement inside a composed, atomic financial command. */
    public function allocateWithinTransaction(string $transactionId,int $transactionVersion,string $entryId,int $entryVersion,string $amount,string $key):string
    {
        if(!$this->db->inTransaction())throw new DomainException('Zuordnung benötigt einen gemeinsamen Speichervorgang.',503);
        $this->actor(true);
        return $this->insertAllocation($transactionId,$transactionVersion,$entryId,$entryVersion,$amount,$key);
    }
    private function insertAllocation(string $transactionId,int $transactionVersion,string $entryId,int $entryVersion,string $amount,string $key,bool $standalone=false,?array $newLocks=null):string
    {
        $a=$this->actor(true);self::requestKey($key);$cents=self::cents($amount);
        // A standalone allocation only changes this movement and its receipt.
        // transactionDetail locks the joined account FOR SHARE. Cash closures
        // and composite operations still need exclusive account coordination.
        // The caller locked the account and either inserted or locked
        // the movement in this transaction. Keep the writer recheck
        // from lockMovementAccount and all current payment/evidence reads.
        if(!$standalone && $newLocks!==null && $this->db->inTransaction()
            && $newLocks[0]===$a['club_id'] && $newLocks[1]===$transactionId){
            if($this->actor(true)['club_id']!==$a['club_id'])throw new DomainException('Vereinszugang geändert.',403);
            $account=$newLocks[2];
        }else{
            $account=$this->lockMovementRow($a['club_id'],$transactionId);
            if(!$standalone)$this->lockMovementAccount($account);
            else BankEvidence::primeCatalogue($this->db);
        }
        $t=$this->transactionDetail($transactionId,true);
        if($newLocks!==null && $t['account_id']!==$account)throw new DomainException('Umsatz gehört nicht zum ausgewählten Konto.');
        if($standalone&&$t['account_kind']==='cash')$this->lockMovementAccount($account);
        $e=$this->currentEntry($entryId);
        $fundingBefore=null;if(PaymentFundingLedger::hasBasis($this->db,$a['club_id'],$entryId,true)){$q=$this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT');$q->execute([$a['club_id'],$entryId]);$e=$this->currentEntry($entryId);$fundingBefore=PaymentFundingLedger::entry($this->db,$a['club_id'],$entryId,(int)$e['amount_cents'],true);}
        $q=$this->db->prepare('SELECT * FROM finance_allocations WHERE club_id=? AND request_key=?');$q->execute([$a['club_id'],$key]);
        if($old=$q->fetch()){
            if($old['transaction_id']!==$transactionId||$old['entry_id']!==$entryId||(int)$old['cents']!==$cents||$old['voided_at'])throw new DomainException('Dieses Zuordnungsformular wurde bereits verwendet. Bitte neu öffnen.');
            return $old['id'];
        }
        if((int)$t['version']!==$transactionVersion||(int)$e['version']!==$entryVersion)throw new DomainException('Transaktion oder Beleg inzwischen geändert. Bitte neu laden.');
        if($t['reversal_of']||$t['reversed_on']||$e['reversed_on']||$e['status']==='cancelled')throw new DomainException('Korrigierte Transaktionen und verworfene Belege können nicht zugeordnet werden.');
        if(($t['cents']<0)!==($e['kind']==='expense'))throw new DomainException('Eine Geldspende benötigt einen Zahlungseingang. Einnahmen und Ausgaben dürfen nicht vermischt werden.');
        if($cents<=0||$cents>$t['remaining_cents']||$cents>$e['remaining_cents'])throw new DomainException('Der Zuordnungsbetrag übersteigt den offenen Betrag der Transaktion oder des Belegs.');
        if($t['account_kind']==='cash')$this->assertUnclosed($t['account_id'],$t['booked_on']);
        $id=bin2hex(random_bytes(16));$this->db->prepare('INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key) VALUES(?,?,?,?,?,?)')->execute([$id,$a['club_id'],$transactionId,$entryId,$cents,$key]);
        if($fundingBefore!==null){$ranges=PaymentFundingRanges::fill($fundingBefore['occupied'],$cents,(int)$e['amount_cents']);$q=$this->db->prepare('SELECT * FROM finance_allocations WHERE club_id=? AND id=? FOR SHARE NOWAIT');$q->execute([$a['club_id'],$id]);PaymentFundingOriginals::store($this->db,$q->fetch(),(int)$e['amount_cents'],$ranges,$a['id'],(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'),'fill-after-return');}
        // Full first settlement: the locked rows above already determine the last active payment.
        if($this->matchingWriter!==null&&$fundingBefore===null&&!$e['allocated_cents']&&$cents===(int)$e['amount_cents']){
            $this->db->prepare("UPDATE finance_entries SET status='paid',account_id=?,paid_on=?,version=version+1 WHERE club_id=? AND id=?")->execute([$t['account_id'],$t['booked_on'],$a['club_id'],$entryId]);
        }else $this->refreshPayment($entryId,true);
        $this->db->prepare('UPDATE finance_transactions SET version=version+1 WHERE club_id=? AND id=?')->execute([$a['club_id'],$transactionId]);
        $this->audit($a,'finance.allocation.created',$id,1);ManagerNotifications::contributionPaid($this->db,$a['club_id'],$entryId);return $id;
    }
    private function refreshPayment(string $id,bool $current=false):void
    {
        $a=$this->actor();$funded=PaymentFundingLedger::hasBasis($this->db,$a['club_id'],$id,$this->db->inTransaction());if($funded)$current=true;$e=$current?$this->currentEntry($id):$this->entry($id);$paid=$e['remaining_cents']===0;
        $sql=$current?'SELECT t.account_id,t.booked_on FROM finance_allocations l FORCE INDEX (allocations_entry) STRAIGHT_JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id LEFT JOIN finance_transactions returned ON returned.club_id=t.club_id AND returned.reversal_of=t.id WHERE l.club_id=? AND l.entry_id=? AND l.voided_at IS NULL AND returned.id IS NULL ORDER BY t.booked_on DESC,t.id LIMIT 1 FOR SHARE NOWAIT':'SELECT t.account_id,t.booked_on FROM finance_allocations l JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id WHERE l.club_id=? AND l.entry_id=? AND l.voided_at IS NULL AND NOT EXISTS(SELECT 1 FROM finance_transactions returned WHERE returned.club_id=t.club_id AND returned.reversal_of=t.id) ORDER BY t.booked_on DESC,t.id LIMIT 1';
        if($funded){
            $ledger=PaymentFundingLedger::entry($this->db,$a['club_id'],$id,(int)$e['amount_cents'],true);$last=null;$order=null;
            foreach($ledger['allocations']as$funding)if($funding['remaining_cents']>0){$original=$funding['allocation'];$candidate=[$original['source_booked_on'],$original['transaction_id'],$original['id']];if($order===null||$candidate>$order){$order=$candidate;$last=['account_id'=>$original['source_account_id'],'booked_on'=>$original['source_booked_on']];}}
            if($paid&&$last===null)throw new DomainException('Für den vollständigen Zahlungsstand fehlt eine aktive ursprüngliche Zahlung.',503);
        }else{$q=$this->db->prepare($sql);$q->execute([$a['club_id'],$id]);$last=$q->fetch();}
        // Legacy columns retain the last payment only when fully paid. The allocations are authoritative.
        $this->db->prepare('UPDATE finance_entries SET status=?,account_id=?,paid_on=?,version=version+1 WHERE club_id=? AND id=?')->execute([$paid?'paid':'open',$paid?$last['account_id']:null,$paid?$last['booked_on']:null,$a['club_id'],$id]);
    }
    /** Correct only an exact, documented manual copy. Keep the receipt and both audit trails. */
    public function reconcileManualCopy(string $entry,int $version,string $manual,string $bank,string $key):void
    {
        $this->transaction(function()use($entry,$version,$manual,$bank,$key){
            $a=$this->actor(true);$club=$a['club_id'];self::requestKey($key);
            $this->lockMovements([$manual,$bank]);
            $old=$this->transactionDetail($manual,true);$actual=$this->transactionDetail($bank,true);
            $this->checkQuickSource($actual);
            $e=$this->currentEntry($entry);
            if($old['source']!=='manual'||$old['reversal_of']||$old['reversed_on']||$old['remaining_cents']||
                $actual['source']!=='bank'||$actual['account_kind']!=='offline'||$actual['allocated_cents']||
                $actual['cents']>=0||!trim($actual['counterparty'])||!trim($actual['description'])||
                $e['version']!=$version||$e['payment_state']!=='paid'||$e['kind']!=='expense'||$e['amount_cents']!=-$old['cents']||
                $e['counterparty']!==$old['counterparty']||$e['description']!==$old['description'])
                throw new DomainException('Bitte den vollständigen Beleg, die manuelle Zahlung und den Banknachweis prüfen.');
            foreach(['account_id','booked_on','counterparty','description','cents'] as $field)
                if($old[$field]!==$actual[$field])throw new DomainException('Bankumsatz und manuelle Zahlung stimmen nicht überein.');
            $q=$this->db->prepare('SELECT id,cents FROM finance_allocations WHERE club_id=? AND transaction_id=? AND entry_id=? AND voided_at IS NULL FOR UPDATE NOWAIT');
            $q->execute([$club,$manual,$entry]);$links=$q->fetchAll();
            if(count($links)!==1||$links[0]['cents']!=$e['amount_cents']||PaymentFunding::movementHasExecution($this->db,$club,$manual,true))
                throw new DomainException('Geteilte oder anderweitig belegte Zahlung zuerst prüfen.');
            $q=$this->db->prepare('SELECT id FROM finance_reimbursement_claims WHERE club_id=? AND paid_transaction_id=? FOR SHARE NOWAIT');
            $q->execute([$club,$manual]);
            if($q->fetchColumn())throw new DomainException('Bestätigte Erstattung zuerst prüfen.');
            $q=$this->db->prepare("SELECT 1 FROM audit_events WHERE club_id=? AND object_id=? AND object_version=? AND action='finance.payment.recorded' FOR SHARE NOWAIT");
            $q->execute([$club,$entry,$version]);
            if(!$q->fetchColumn())throw new DomainException('Manuelle Erfassung nicht nachgewiesen.');
            $reason='Manuelle Doppelerfassung berichtigt. Identischer Bankumsatz bereits vorhanden.';
            $this->releaseAllocationLocked($links[0]['id'],(int)$old['version'],$version,$reason);
            $amount=self::decimal((int)$e['amount_cents']);
            $this->insertTransaction(['account'=>$old['account_id'],'booked_on'=>$old['booked_on'],'direction'=>'income','amount'=>$amount,
                'counterparty'=>$old['counterparty'],'description'=>$reason],$key,$manual,false);
            $this->db->prepare('UPDATE finance_transactions SET version=version+1 WHERE club_id=? AND id=?')->execute([$club,$manual]);
            $this->insertAllocation($bank,(int)$actual['version'],$entry,(int)$this->currentEntry($entry)['version'],$amount,bin2hex(random_bytes(16)));
            $this->audit($a,'finance.manual-duplicate.corrected',$manual,(int)$old['version']+2);
        });
    }

    /** Existing booked debit only. No payment order, invoice approval or new movement. */
    public function recordedDebit(array $entry,string $preferred=''):?array
    {
        if($entry['kind']!=='expense'||$entry['payment_state']!=='open'||$entry['allocated_cents']||!$this->canWrite())return null;
        $club=$this->actor(true)['club_id'];
        if(!$this->bankSourcesAvailable())return null;
        $sql="SELECT DISTINCT t.id FROM finance_transactions t JOIN bank_transaction_sources s ON s.club_id=t.club_id AND s.transaction_id=t.id
            WHERE t.club_id=? AND t.cents=? AND t.reversal_of IS NULL AND s.kind='imported'
            AND NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)
            AND NOT EXISTS(SELECT 1 FROM finance_allocations l WHERE l.club_id=t.club_id AND l.transaction_id=t.id AND l.voided_at IS NULL)";
        $args=[$club,-(int)$entry['amount_cents']];
        if($preferred!==''){$sql.=' AND t.id=?';$args[]=$preferred;}
        else{$sql.=' AND t.booked_on=? AND t.counterparty=?';array_push($args,$entry['document_date'],$entry['counterparty']);}
        $q=$this->db->prepare($sql.' LIMIT 2');$q->execute($args);$ids=$q->fetchAll(\PDO::FETCH_COLUMN);
        if(count($ids)!==1)return null;
        $t=$this->transactionDetail($ids[0]);
        return $t['source']==='bank'&&!$t['allocated_cents']&&$t['account_kind']==='offline'?$t:null;
    }

    public function confirmBookedExpense(string $entry,int $version,string $transaction,int $txVersion,string $key,string $claimId='',int $claimVersion=0):void
    {
        $this->transaction(function()use($entry,$version,$transaction,$txVersion,$key,$claimId,$claimVersion){
            $a=$this->actor(true);$club=$a['club_id'];self::requestKey($key);
            $this->lockMovements([$transaction]);
            $this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT')->execute([$club,$entry]);
            $e=$this->currentEntry($entry);$t=$this->transactionDetail($transaction,true);
            $this->requireActiveAccount($t['account_id']);
            if($e['kind']!=='expense'||$e['version']!=$version||$t['version']!=$txVersion||$e['reversed_on']||$t['reversal_of']||$t['reversed_on']||
                $t['account_kind']!=='offline'||$t['source']!=='bank'||$t['cents']!=-$e['amount_cents']||$t['bank_proved_cents']!=$e['amount_cents'])
                throw new DomainException('Bitte den vollständigen Banknachweis und den aktuellen Beleg erneut öffnen.');
            $q=$this->db->prepare("SELECT r.*,c.name FROM finance_reimbursement_claims r LEFT JOIN contacts c ON c.club_id=r.club_id AND c.id=r.contact_id AND c.archived_at IS NULL
                WHERE r.club_id=? AND r.entry_id=? AND r.state<>'cancelled' FOR UPDATE NOWAIT");
            $q->execute([$club,$entry]);$claim=$q->fetch();
            if($claim){
                FinancePaymentAuthority::require($this->db,$this->actorId);
                if($claim['id']!==$claimId||(int)$claim['version']!==$claimVersion||!in_array($claim['state'],['open','approved'],true)||
                    $claim['amount_cents']!=$e['amount_cents']||$claim['paid_transaction_id']||!trim($t['counterparty'])||
                    mb_strtolower(trim((string)$claim['name']))!==mb_strtolower(trim($t['counterparty'])))
                    throw new DomainException('Person, Betrag und Stand der privaten Erstattung prüfen.');
            }elseif($claimId!=='')throw new DomainException('Erstattungsfall geändert.');
            $alreadyLinked=$claim&&$e['payment_state']==='paid'&&$e['allocated_cents']==$e['amount_cents'];
            if(!$alreadyLinked&&($e['payment_state']!=='open'||$t['allocated_cents']||$e['allocated_cents']))throw new DomainException('Zahlung bereits zugeordnet oder verändert.');
            UnpaidExpenseChanges::assertIdle($this->db,$this->actorId,$entry,!$alreadyLinked);
            if(!$alreadyLinked)$this->insertAllocation($transaction,$txVersion,$entry,$version,self::decimal((int)$e['amount_cents']),$key);
            if(!$claim)return;
            $q=$this->db->prepare('SELECT id FROM finance_allocations WHERE club_id=? AND entry_id=? AND transaction_id=? AND cents=? AND voided_at IS NULL FOR SHARE NOWAIT');
            $q->execute([$club,$entry,$transaction,$e['amount_cents']]);
            if(!$q->fetchColumn())throw new DomainException('Vollständige Zahlungszuordnung fehlt.');
            $q=$this->db->prepare("UPDATE finance_reimbursement_claims SET state='paid',paid_transaction_id=?,version=version+1 WHERE club_id=? AND id=? AND version=?");
            $q->execute([$transaction,$club,$claimId,$claimVersion]);
            if($q->rowCount()!==1)throw new DomainException('Erstattungsfall wurde geändert.');
            $this->audit($a,'finance.reimbursement.bank-confirmed',$claimId,$claimVersion+1);
        });
    }

    private function checkManualCopy(array $e,string $accountId,string $date,int $amount):void
    {
        $this->lockMovementAccount($accountId);
        $q=$this->db->prepare("SELECT t.id FROM finance_transactions t JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id
            WHERE t.club_id=? AND t.account_id=? AND a.kind='offline' AND t.booked_on=? AND t.cents=? AND t.reversal_of IS NULL
            AND ((TRIM(t.counterparty)<>'' AND TRIM(t.counterparty)=TRIM(?)) OR (TRIM(t.description)<>'' AND TRIM(t.description)=TRIM(?)))
            AND NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id) LIMIT 1 FOR SHARE NOWAIT");
        $q->execute([$e['club_id'],$accountId,$date,$e['kind']==='expense'?-$amount:$amount,$e['counterparty'],$e['description']]);
        if($q->fetchColumn())throw new DomainException('Am selben Tag ist eine passende Zahlung bereits im Konto. Bitte „Vorhandenen Kontoumsatz zuordnen“ wählen. Es wurde kein zweiter Umsatz angelegt.');
    }

    public function releaseAllocation(string $id,int $transactionVersion,int $entryVersion,string $reason):void
    {
        try{$entry=$this->transaction(fn()=>$this->releaseAllocationLocked($id,$transactionVersion,$entryVersion,$reason));}catch(\PDOException $failure){
            if(in_array((int)($failure->errorInfo[1]??0),[1205,1213,3572],true))throw new DomainException('Zuordnung oder Konto wird gerade bearbeitet. Den aktuellen Stand erneut prüfen.',503,$failure);
            throw $failure;
        }
        DonationPreparation::afterSource($this->db,$this->actorId,'entry',$entry);
    }
    private function releaseAllocationLocked(string $id,int $transactionVersion,int $entryVersion,string $reason):string
    {
            $a=$this->actor(true);$reason=trim($reason);if($reason===''||!mb_check_encoding($reason,'UTF-8')||mb_strlen($reason,'UTF-8')>500)throw new DomainException('Bitte einen Korrekturgrund angeben (höchstens 500 Zeichen).',422);
            $q=$this->db->prepare('SELECT * FROM finance_allocations WHERE club_id=? AND id=? FOR UPDATE NOWAIT');$q->execute([$a['club_id'],$id]);$l=$q->fetch();if(!$l)throw new DomainException('Zuordnung nicht verfügbar.',403);
            if($l['voided_at']){if($l['void_reason']!==$reason)throw new DomainException('Diese Zuordnung ist bereits mit einem anderen Grund aufgehoben. Den ursprünglichen Verlauf prüfen.',409);return $l['entry_id'];}
            $this->lockMovements([$l['transaction_id']]);$t=$this->transactionDetail($l['transaction_id'],true);$e=$this->currentEntry($l['entry_id']);
            if((int)$t['version']!==$transactionVersion||(int)$e['version']!==$entryVersion||$t['reversed_on']||$t['reversal_of']||$e['reversed_on'])throw new DomainException('Zuordnung inzwischen geändert oder bereits gegengebucht. Aktuellen Stand prüfen.',409);
            PaymentFunding::assertAllocationMutable($this->db,$a['club_id'],$id);DonationReceipts::assertPaymentMutable($this->db,$a['club_id'],$id);
            if($t['account_kind']==='cash')$this->assertUnclosed($t['account_id'],$t['booked_on']);
            $this->db->prepare('UPDATE finance_allocations SET voided_at=?,void_reason=? WHERE club_id=? AND id=?')->execute([gmdate('Y-m-d\TH:i:s\Z'),$reason,$a['club_id'],$id]);
            $this->refreshPayment($e['id'],true);$this->db->prepare('UPDATE finance_transactions SET version=version+1 WHERE club_id=? AND id=?')->execute([$a['club_id'],$t['id']]);
            $this->audit($a,'finance.allocation.released',$id,2);return $e['id'];

    }
    public function canReverseEntry(string $id,bool $current=false):bool
    {
        $e=$current?$this->currentEntry($id):$this->entry($id);if($e['payment_state']!=='paid')return false;
        $q=$this->db->prepare("SELECT id FROM finance_reimbursement_claims WHERE club_id=? AND entry_id=? AND state<>'cancelled'".($current?' FOR SHARE NOWAIT':''));$q->execute([$e['club_id'],$id]);
        if($q->fetchColumn())return false;
        $allocations=array_values(array_filter($this->allocations($id,false,$current),fn($l)=>!$l['voided_at']));
        if(PaymentFundingLedger::hasBasis($this->db,$e['club_id'],$id,$current)){$funding=PaymentFundingLedger::entry($this->db,$e['club_id'],$id,(int)$e['amount_cents'],$current);$allocations=array_values(array_filter($allocations,static fn(array$l):bool=>($funding['allocations'][$l['id']]['remaining_cents']??0)>0));}
        if(count(array_unique(array_column($allocations,'transaction_id')))!==1)return false;$t=$this->transactionDetail($allocations[0]['transaction_id'],$current);
        return !$t['reversal_of']&&!$t['reversed_on']&&!PaymentFunding::movementHasExecution($this->db,$e['club_id'],$t['id'],$current)&&(int)$t['allocated_cents']===(int)$e['amount_cents']&&abs((int)$t['cents'])===(int)$e['amount_cents'];
    }

    /** Link two actual movements; a failed debit reopens its demand without inventing money. */
    public function reconcileReturnedDebitLocked(string $entryId,string $positiveTxId,string $negativeTxId,string $reason):void
    {
        $a=$this->actor(true);
        if(!$this->db->inTransaction())throw new DomainException('Rücklastschrift benötigt einen gemeinsamen Speichervorgang.');
        $reason=trim($reason);
        if($reason===''||!mb_check_encoding($reason,'UTF-8')||mb_strlen($reason,'UTF-8')>500)throw new DomainException('Rücklastschriftgrund mit höchstens 500 Zeichen angeben.');
        $e=$this->currentEntry($entryId);$original=$this->transactionDetail($positiveTxId,true);$returned=$this->transactionDetail($negativeTxId,true);
        if($e['kind']!=='contribution'||$e['payment_state']!=='paid'||$original['account_kind']==='cash'
            ||$original['account_id']!==$returned['account_id']||$positiveTxId===$negativeTxId
            ||(int)$original['cents']!==(int)$e['amount_cents']||(int)$returned['cents']!==-(int)$e['amount_cents']
            ||$original['reversal_of']||$original['reversed_on']||$returned['reversal_of']||$returned['reversed_on']
            ||(int)$returned['allocated_cents']!==0||$returned['booked_on']<$original['booked_on']){
            throw new DomainException('Nur eine vollständige ungeteilte Beitragszahlung und ihre gleich hohe Rücklastschrift auf demselben Konto können zusammengeführt werden.');
        }
        $links=array_values(array_filter($this->allocations($positiveTxId,true,true),static fn($l)=>!$l['voided_at']));
        if(count($links)!==1||$links[0]['entry_id']!==$entryId||(int)$links[0]['cents']!==(int)$e['amount_cents'])throw new DomainException('Geteilte Beitragszahlung bitte gesondert prüfen.');
        if(DocumentCatalog::query($this->db,"SELECT 1 FROM donation_receipt_claims WHERE club_id=? AND source_type='payment' AND source_id=? FOR SHARE NOWAIT",[$a['club_id'],$links[0]['id']])->fetchColumn())throw new DomainException('Zuerst die zugehörige Zuwendungsbescheinigung begründet stornieren.');
        $this->db->prepare('UPDATE finance_transactions SET reversal_of=?,version=version+1 WHERE club_id=? AND id=?')->execute([$positiveTxId,$a['club_id'],$negativeTxId]);
        $this->db->prepare('UPDATE finance_transactions SET version=version+1 WHERE club_id=? AND id=?')->execute([$a['club_id'],$positiveTxId]);
        $this->refreshPayment($entryId,true);
        $this->audit($a,'finance.debit.returned',$entryId,(int)$e['version']+1);
    }
}
