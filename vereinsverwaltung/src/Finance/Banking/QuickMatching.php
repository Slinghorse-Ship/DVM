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
        $q=$this->db->prepare("SELECT e.id,e.display_number,e.description,e.category,e.amount_cents,e.document_date,MIN(t.booked_on) first_day,
            GROUP_CONCAT(DISTINCT NULLIF(p.account_code,'') ORDER BY p.account_code SEPARATOR ', ') codes,
            MAX(p.account_code IS NULL OR p.account_code='') missing_account,
            MAX(p.sphere IS NULL OR p.sphere NOT IN ('1','2','3','4')) review_sphere
            FROM finance_transactions t JOIN finance_allocations l ON l.club_id=t.club_id AND l.transaction_id=t.id
            JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
            LEFT JOIN accounting_positions p ON p.club_id=e.club_id AND p.entry_id=e.id
            WHERE t.club_id=? AND t.account_id=? AND t.booked_on BETWEEN ? AND ? AND t.reversal_of IS NULL
            AND l.voided_at IS NULL AND e.status<>'cancelled' AND $net>0
            AND NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)
            AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
            GROUP BY e.id,e.display_number,e.description,e.category,e.amount_cents,e.document_date HAVING missing_account OR review_sphere ORDER BY first_day,e.id");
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

    /** Only the remainder of one fully paid annual contribution can use the shortcut. */
    public function contributionRemainder(array $t,bool $lock=false):?array
    {
        $club=$this->actor(true)['club_id'];
        if($t['cents']<=0||$t['remaining_cents']<=0||!$t['allocated_cents']||$t['reversal_of']||$t['reversed_on']||
            !TaxCatalog::hasYear((int)substr($t['booked_on'],0,4)))return null;
        $t['allocated_cents']=(int)$t['allocated_cents'];
        $links=array_values(array_filter($this->allocations($t['id'],true,$lock),static fn($r)=>$r['voided_at']===null));
        if(count($links)!==1||$links[0]['kind']!=='contribution'||(int)$links[0]['cents']!==$t['allocated_cents'])return null;
        $entry=$lock?$this->currentEntry($links[0]['entry_id']):$this->entry($links[0]['entry_id']);
        if($entry['status']!=='paid'||$entry['reversed_on']||$entry['remaining_cents']!==0||$entry['category']!=='membership'||
            (int)$entry['amount_cents']!==$t['allocated_cents'])return null;
        $notes=json_decode($entry['notes'],true);
        if(empty($notes['payer'])||empty($notes['year']))return null;
        $q=$this->db->prepare('SELECT c.id,c.name FROM contacts c JOIN member_dues_people d ON d.contact_id=c.id AND d.club_id=c.club_id
            WHERE c.club_id=? AND c.id=? AND c.archived_at IS NULL AND d.entry_id=? AND d.year=?'.($lock?' FOR SHARE NOWAIT':''));
        $q->execute([$club,$notes['payer'],$entry['id'],$notes['year']]);$payer=$q->fetch();
        $name=static fn($n)=>mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$n)));
        if(!$payer||$name($payer['name'])===''||$name($payer['name'])!==$name($t['counterparty']))return null;
        $q=$this->db->prepare("SELECT id FROM contacts WHERE club_id=? AND archived_at IS NULL AND LOWER(TRIM(name))=LOWER(TRIM(?)) AND id<>? LIMIT 1".($lock?' FOR SHARE NOWAIT':''));
        $q->execute([$club,$payer['name'],$payer['id']]);
        if($q->fetchColumn())return null;
        $q=$this->db->prepare("SELECT e.id FROM finance_entries e LEFT JOIN donation_contacts d ON d.club_id=e.club_id AND d.source_type='entry' AND d.source_id=e.id
            WHERE e.club_id=? AND e.kind='donation' AND e.status<>'cancelled' AND e.amount_cents=? AND (d.contact_id=? OR LOWER(TRIM(e.counterparty))=LOWER(TRIM(?)))
            AND (e.status='open' OR e.document_date=?) LIMIT 1".($lock?' FOR SHARE NOWAIT':''));
        $q->execute([$club,$t['remaining_cents'],$payer['id'],$payer['name'],$t['booked_on']]);
        if($q->fetchColumn())return null;
        $proof=hash('sha256',json_encode([$club,$t['id'],$t['version'],$entry['id'],$entry['version'],$links[0]['id'],$payer,$t['remaining_cents']],JSON_THROW_ON_ERROR));
        return $payer+['year'=>(int)$notes['year'],'paid'=>$t['allocated_cents'],'amount'=>$t['remaining_cents'],'proof'=>$proof,'entry'=>$entry['id']];
    }

    /** Deliberately separate from dues. Never issue or transmit a receipt from this operation. */
    public function donateContributionRemainder(string $id,int $version,string $proof,string $key,bool $confirmed):string
    {
        if(!$confirmed)throw new DomainException('Bitte den freiwilligen Spendenwunsch ohne Gegenleistung bestätigen.');
        self::requestKey($key);
        return $this->transaction(function()use($id,$version,$proof,$key){
            $a=$this->actor(true);$this->lockMovements([$id]);$t=$this->transactionDetail($id,true);
            $this->checkQuickSource($t);
            $gift=$this->contributionRemainder($t,true);
            if(!$gift||(int)$t['version']!==$version||!hash_equals($gift['proof'],$proof))
                throw new DomainException('Person, Beitrag oder Restbetrag hat sich geändert. Bitte Umsatz neu öffnen.');
            $amount=self::decimal($gift['amount']);$day=$t['booked_on'];$description='Freiwillige Geldspende zusätzlich zum Mitgliedsbeitrag';
            $created=false;
            $entry=$this->createEntryLocked(['kind'=>'donation','category'=>'donations','description'=>$description,
                'document_date'=>$day,'due_date'=>$day,'counterparty'=>$gift['name'],
                'notes'=>'Spendenwunsch für den Restbetrag ausdrücklich bestätigt. Ohne Gegenleistung. Zugehöriger Beitragsbeleg '.$gift['entry'].'.',
                'positions'=>[['description'=>$description,'amount'=>$amount,'sphere'=>'1','account'=>'40500','tax_rate'=>'0']]],
                $key,null,$created);
            if(!$created)throw new DomainException('Vorgang bereits verarbeitet. Bitte Umsatz neu öffnen.');
            $this->db->prepare("INSERT INTO donation_contacts (club_id,source_type,source_id,contact_id) VALUES(?,'entry',?,?)")
                ->execute([$a['club_id'],$entry,$gift['id']]);
            $this->audit($a,'donation.contact.assigned','entry:'.$entry.':'.$gift['id'],1);
            $this->insertAllocation($id,$version,$entry,1,$amount,$key);
            $this->audit($a,'donation.remainder.confirmed',$entry,1);
            return $entry;
        });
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
