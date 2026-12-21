<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

trait QuickMatching
{
    /** A shortcut may use a complete existing posting, never guess its tax treatment. */
    public function matchPosting(array $entry,bool $current=false):array
    {
        $positions=$this->positions('entry',$entry['id'],$current);
        $labels=[];$problems=[];$gross=0;
        if($entry['kind']==='expense'&&$this->hasTable('finance_reimbursement_claims')){
            $a=$this->actor();
            $q=$this->db->prepare("SELECT id FROM finance_reimbursement_claims WHERE club_id=? AND entry_id=? AND state<>'cancelled'".($current?' FOR SHARE NOWAIT':''));
            $q->execute([$a['club_id'],$entry['id']]);
            if($q->fetchColumn())$problems['expense']='Private Vorleistung und Empfänger der Erstattung prüfen';
        }
        foreach($positions as $p){
            $gross+=(int)$p['gross_cents'];
            if(!in_array($p['sphere'],['1','2','3','4'],true))$problems['sphere']='Vereinsbereich prüfen';
            if(trim((string)$p['account_code'])==='')$problems['account']='Buchungskonto ergänzen';
            $labels[]=trim($p['account_code'].' '.$p['account_name']).' · '.(TaxCatalog::SPHERES[$p['sphere']]??'Bereich fehlt');
        }
        if(!$positions||$gross!==(int)$entry['amount_cents'])$problems['total']='Belegpositionen und Summe prüfen';
        return ['labels'=>array_unique($labels),'problems'=>array_values($problems)];
    }

    public function checkQuickSource(array $t):void
    {
        $this->actor(true);
        if($t['reversal_of']||$t['reversed_on']||$t['remaining_cents']<=0)
            throw new DomainException('Dieser Umsatz ist bereits zugeordnet oder wurde korrigiert.');
        if($t['account_kind']==='cash')$this->assertUnclosed($t['account_id'],$t['booked_on']);
        $this->requireActiveAccount($t['account_id']);
    }

    /** Recheck both amounts under lock. A stale suggestion must never become a split payment. */
    public function quickAllocate(string $id,int $version,string $entry,int $entryVersion,string $amount,string $key):void
    {
        $this->transaction(function()use($id,$version,$entry,$entryVersion,$amount,$key){
            $this->lockMovements([$id]);
            $t=$this->transactionDetail($id,true);
            $this->checkQuickSource($t);
            $e=$this->currentEntry($entry);
            if($e['status']!=='open'||$e['reversed_on']||$t['remaining_cents']!==$e['remaining_cents']||
                self::cents($amount)!==$t['remaining_cents']||!in_array($e['kind'],['expense','income'],true))
                throw new DomainException('Die offenen Beträge müssen übereinstimmen. Für Teilbeträge bitte die Details öffnen.');
            $review=$this->matchPosting($e,true);
            if($review['problems'])throw new DomainException(implode(' · ',$review['problems']).'. Bitte zuerst den Beleg prüfen.');
            $this->insertAllocation($id,$version,$entry,$entryVersion,$amount,$key);
        });
    }

    /** Inspect actual allocations, not just the current journal page. Do not treat transfers as revenue. */
    public function postingChecks(string $account,string $from,string $to):array
    {
        $club=$this->actor()['club_id'];$this->account($account);
        self::date($from);self::date($to);
        $net=PaymentFunding::remainingSql($this->db,'l');
        $q=$this->db->prepare("SELECT e.id,e.display_number,e.description,MIN(t.booked_on) first_day,
            MAX(p.account_code IS NULL OR p.account_code='') missing_account,
            MAX(p.sphere IS NULL OR p.sphere NOT IN ('1','2','3','4')) review_sphere
            FROM finance_transactions t JOIN finance_allocations l ON l.club_id=t.club_id AND l.transaction_id=t.id
            JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
            LEFT JOIN accounting_positions p ON p.club_id=e.club_id AND p.entry_id=e.id
            WHERE t.club_id=? AND t.account_id=? AND t.booked_on BETWEEN ? AND ? AND t.reversal_of IS NULL
            AND l.voided_at IS NULL AND e.status<>'cancelled' AND $net>0
            AND NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)
            AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
            GROUP BY e.id,e.display_number,e.description HAVING missing_account OR review_sphere ORDER BY first_day,e.id");
        $q->execute([$club,$account,$from,$to]);
        return $q->fetchAll();
    }

    public function cashCloseChecks(string $id,string $through):array
    {
        $account=$this->account($id);
        if($account['kind']!=='cash')throw new DomainException('Bitte eine Kasse wählen.');
        $from=$account['opened_on'];self::date($through);
        $q=$this->db->prepare('SELECT MAX(closed_through) FROM cash_closures WHERE club_id=? AND account_id=?');
        $q->execute([$this->actor()['club_id'],$id]);$closed=$q->fetchColumn();
        if($closed)$from=max($from,(new \DateTimeImmutable($closed))->modify('+1 day')->format('Y-m-d'));
        if($from>$through)return [];
        $pending=$this->transactionsPage(['account'=>$id,'assignment'=>'pending','from'=>$from,'to'=>$through],1,6);
        return ['from'=>$from,'to'=>$through,'pending'=>$pending['total'],'next'=>$pending['rows'][0]['id']??null,
            'checks'=>$this->postingChecks($id,$from,$through)];
    }

    /** Evidence for an editable suggestion only. Never copy an old amount, invoice number or payment. */
    public function recurringPosting(array $source):?array
    {
        $club=$this->actor(true)['club_id'];
        $name=trim((string)$source['counterparty']);
        if(!$this->hasTable('finance_reimbursement_claims')||mb_strlen($name)<4||$source['remaining_cents']<=0||$source['allocated_cents']||$source['reversal_of']||$source['reversed_on']||
            !TaxCatalog::hasYear((int)substr($source['booked_on'],0,4)))return null;
        $kind=$source['cents']<0?'expense':'income';
        $net=PaymentFunding::remainingSql($this->db,'l');
        $q=$this->db->prepare("SELECT t.id tx,t.booked_on,t.cents,e.id,e.display_number,e.category,e.kind,e.amount_cents,e.status,
            $net paid,r.id claim FROM finance_transactions t
            JOIN finance_allocations l ON l.club_id=t.club_id AND l.transaction_id=t.id AND l.voided_at IS NULL
            JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
            LEFT JOIN finance_reimbursement_claims r ON r.club_id=e.club_id AND r.entry_id=e.id AND r.state<>'cancelled'
            WHERE t.club_id=? AND t.account_id=? AND t.booked_on<? AND t.id<>? AND SIGN(t.cents)=SIGN(?)
            AND BINARY LOWER(TRIM(t.counterparty))=BINARY LOWER(?) AND t.reversal_of IS NULL
            AND NOT EXISTS(SELECT 1 FROM finance_transactions x WHERE x.club_id=t.club_id AND x.reversal_of=t.id)
            AND NOT EXISTS(SELECT 1 FROM finance_reversals x WHERE x.club_id=e.club_id AND x.entry_id=e.id)
            ORDER BY t.booked_on DESC,t.id,l.id LIMIT 3");
        $q->execute([$club,$source['account_id'],$source['booked_on'],$source['id'],$source['cents'],$name]);
        $rows=$q->fetchAll();
        if(count($rows)<2||count(array_unique(array_column($rows,'id')))!==count($rows)||
            count(array_unique(array_column($rows,'tx')))!==count($rows))return null;
        $pattern=null;$examples=[];
        foreach($rows as $r){
            if($r['kind']!==$kind||$r['status']!=='paid'||$r['claim']||abs((int)$r['cents'])!==(int)$r['paid']||
               (int)$r['paid']!==(int)$r['amount_cents']||!isset(self::CATEGORIES[$r['category']])||
               in_array($r['category'],['donations','membership','inventory'],true))return null;
            $positions=$this->positions('entry',$r['id']);
            if(count($positions)!==1)return null;
            $p=$positions[0];
            if(!$p['account_code']||!in_array($p['sphere'],['1','2','3','4'],true)||(int)$p['gross_cents']!==(int)$r['paid'])return null;
            $next=['category'=>$r['category'],'sphere'=>$p['sphere'],'account'=>$p['account_code'],'tax_rate'=>(string)$p['tax_rate'],
                'booking_key'=>(string)$p['booking_key'],'input_tax'=>(string)$p['input_tax']];
            if($pattern!==null&&$pattern!==$next)return null;
            $pattern=$next;
            $examples[]=['id'=>$r['id'],'number'=>$r['display_number'],'day'=>$r['booked_on']];
        }
        $position=array_diff_key($pattern,['category'=>1])+['amount'=>self::decimal((int)$source['remaining_cents']),
            'description'=>mb_substr(trim($source['description'])?:$name,0,300)];
        try{$this->previewEntryPositions([$position],$kind,$source['booked_on']);}catch(DomainException){return null;}
        $account=$this->taxAccounts((int)substr($source['booked_on'],0,4))[$pattern['account']]??null;
        if(empty($account['active']))return null;
        $label=self::CATEGORIES[$pattern['category']].' · '.TaxCatalog::SPHERES[$pattern['sphere']].' · '.$pattern['account'].' '.$account['name'].' · '.$pattern['tax_rate'].' % USt';
        if($kind==='expense'){
            if(!in_array($pattern['input_tax'],['none','deductible'],true))return null;
            $label.=$pattern['input_tax']==='deductible'?' · mit Vorsteuerabzug':' · ohne Vorsteuerabzug';
        }
        if($pattern['booking_key']!=='')$label.=' · BU '.$pattern['booking_key'];
        $hash=hash('sha256',json_encode([$club,$source['id'],$source['version'],$pattern,$examples,$label],JSON_THROW_ON_ERROR));
        return ['label'=>$label,'position'=>$position,'category'=>$pattern['category'],'examples'=>$examples,'hash'=>$hash];
    }
}
