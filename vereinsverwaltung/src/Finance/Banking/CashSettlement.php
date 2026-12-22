<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Reconcile a completed cash handover. All receipt allocations and both transfers commit together. */
trait CashSettlement
{
    private function cashPair(string $from,string $to,string $date,int $amount,string $label,string $key):void
    {
        $base=['amount'=>self::decimal($amount),'booked_on'=>$date,'description'=>$label];
        $out=$this->insertTransaction($base+['account'=>$from,'direction'=>'expense'],$key,null,false);
        $in=$this->insertTransaction($base+['account'=>$to,'direction'=>'income'],bin2hex(random_bytes(16)),null,false);
        $this->insertInternalMovement($out,1,$in,1,$base['amount'],$label,bin2hex(random_bytes(16)));
    }

    private function cashRecipient(array $row,array $a,array &$created):array
    {
        $registry=new Registry($this->db,$this->actorId);
        $id=self::field($row,'contact',64,true);
        if(in_array($id,['person','organisation'],true)){
            if(!$registry->canWrite())throw new DomainException('Kontakt-Bearbeitungsrecht erforderlich.');
            $name=self::field($row,'name',128,true);
            $email=self::field($row,'email',254);
            $address=self::field($row,'address',500);
            $signature=json_encode([$id,$name,$email,$address],JSON_THROW_ON_ERROR);
            if(isset($created[$signature]))return $created[$signature];
            $q=$this->db->prepare("SELECT id FROM contacts WHERE club_id=? AND (LOWER(TRIM(name))=LOWER(?) OR (email<>'' AND LOWER(email)=LOWER(?))) LIMIT 1 FOR UPDATE");
            $q->execute([$a['club_id'],$name,$email]);
            if($q->fetchColumn())throw new DomainException('Kontakt bereits vorhanden. Bitte den vorhandenen Namen auswählen oder den archivierten Kontakt prüfen.');
            $new=$registry->saveContact(null,0,$id,$name,$email,$address);
            return $created[$signature]=$registry->contact($new);
        }
        $c=$registry->contact($id);
        $q=$this->db->prepare('SELECT version FROM contacts WHERE club_id=? AND id=? AND archived_at IS NULL FOR SHARE NOWAIT');
        $q->execute([$a['club_id'],$id]);
        if((int)$c['version']!==(int)($row['contactVersion']??0)||(int)$q->fetchColumn()!==(int)$c['version']||mb_strlen($c['name'])>128)
            throw new DomainException('Kontakt geändert oder Name zu lang. Bitte erneut prüfen.');
        return $c;
    }

    /** Existing, entirely unassigned ATM movements. No bank action or account information is requested. */
    public function cashBankChoices():array
    {
        return $this->cashChoicesForAccounts(null);
    }

    /** The dues preview already knows its active banks. Posting still reads and locks them afresh. */
    private function cashChoicesForAccounts(?array $active,?string $transaction=null):array
    {
        $club=$this->actor(true)['club_id'];
        $out=['withdrawal'=>[],'deposit'=>[]];
        if(!Database::tableExists($this->db,'bank_transaction_sources'))return $out;
        $q=$this->db->prepare("SELECT t.id,t.version,t.cents,t.booked_on,t.account_id,a.name FROM finance_transactions t
            JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id
            JOIN bank_transaction_sources s ON s.club_id=t.club_id AND s.transaction_id=t.id
            JOIN bank_import_records r ON r.club_id=s.club_id AND r.id=s.record_id
            JOIN bank_account_mappings m ON m.club_id=r.club_id AND m.id=r.mapping_id AND m.account_id=t.account_id
            WHERE t.club_id=? AND a.kind='offline' AND t.reversal_of IS NULL AND t.cents<>0 AND t.booked_on<=?
            AND r.state='imported' AND r.bank_status='BOOK' AND r.currency='EUR' AND r.cents=t.cents AND r.booked_on=t.booked_on
            AND r.description=t.description AND (r.description LIKE '%girocard GA %' OR r.description LIKE '%Geldautomat%')
            AND NOT EXISTS(SELECT 1 FROM finance_transactions x WHERE x.club_id=t.club_id AND x.reversal_of=t.id)
            AND NOT EXISTS(SELECT 1 FROM finance_allocations l WHERE l.club_id=t.club_id AND l.transaction_id=t.id AND l.voided_at IS NULL)
            AND NOT EXISTS(SELECT 1 FROM finance_internal_movements i WHERE i.club_id=t.club_id AND i.voided_at IS NULL AND (i.outgoing_id=t.id OR i.incoming_id=t.id))
            ".($transaction===null?'':' AND t.id=?')." ORDER BY t.booked_on DESC,t.id");
        $params=[$club,$this->businessDay()];
        if($transaction!==null)$params[]=$transaction;
        $q->execute($params);
        if($transaction!==null){
            // The caller already locked this movement. Only its account settings matter.
            $row=$q->fetch();
            if($row&&$this->accountSettings($row['account_id'])['active']){
                $out[$row['cents']<0?'withdrawal':'deposit'][$row['id']]=$row;
            }
            return $out;
        }
        $active??=array_column($this->paymentAccounts(),'id');
        foreach($q as $r)if(in_array($r['account_id'],$active,true))$out[$r['cents']<0?'withdrawal':'deposit'][$r['id']]=$r;
        return $out;
    }

    private function settleAtm(array $input,string $kind,string $cash,string $date,int $amount,string $label,string $key):void
    {
        $id=self::field($input,$kind,64,true);
        $this->lockMovements([$id]);
        $t=$this->transactionDetail($id,true);
        if(!isset($this->cashChoicesForAccounts(null,$id)[$kind][$id])||(int)$t['version']!==(int)($input[$kind.'Version']??0)||
            $t['booked_on']!==$date||(int)$t['cents']!==($kind==='withdrawal'?-$amount:$amount)||
            $t['remaining_cents']!==$amount||$amount<=0||$t['reversal_of']||$t['reversed_on'])
            throw new DomainException('Bitte den noch offenen Bankumsatz, das Datum und den Betrag prüfen.');
        $this->assertUnclosed($t['account_id'],$date);
        $other=$this->insertTransaction(['account'=>$cash,'booked_on'=>$date,'direction'=>$kind==='withdrawal'?'income':'expense',
            'amount'=>self::decimal($amount),'description'=>$label,'counterparty'=>$t['account_name']],$key,null,false);
        $this->insertInternalMovement($id,(int)$t['version'],$other,1,self::decimal($amount),$label,bin2hex(random_bytes(16)));
    }

    public function settleCash(array $input,string $key):array
    {
        self::requestKey($key);
        $first=self::field($input,'date',10,true);
        $last=self::field($input,'returnedOn',10,true);
        self::date($first);self::date($last);
        if($first>$last||$last>$this->businessDay())throw new DomainException('Übergabe und Abrechnung müssen zeitlich zusammenpassen und bereits erfolgt sein.');
        $amount=self::cents(self::field($input,'advance',20,true));
        $back=self::cents(self::field($input,'returned',20,true));
        $person=self::field($input,'holder',100,true);
        $rows=$input['rows']??[];
        if(!$amount||!is_array($rows)||!array_is_list($rows)||!$rows||count($rows)>30)throw new DomainException('Betrag und 1 bis 30 Ausgaben erfassen.');
        return $this->transaction(function()use($first,$last,$amount,$back,$person,$rows,$key,$input){
            $a=$this->actor(true);
            $lock=$this->db->prepare('SELECT id FROM clubs WHERE id=? FOR UPDATE NOWAIT');
            $lock->execute([$a['club_id']]);
            if(!$lock->fetchColumn())throw new DomainException('Verein prüfen.');
            $withdrawal=self::field($input,'withdrawal',64);
            $deposit=self::field($input,'deposit',64);
            $needSource=$withdrawal===''||($back>0&&$deposit==='');
            $source=$needSource?self::field($input,'source',64,true):'';
            $target=self::field($input,'target',64,true);
            $reference='Bargeld · '.$person;
            $prior=$this->db->prepare('SELECT id FROM finance_transactions WHERE club_id=? AND (request_key=? OR (description=? AND booked_on=? AND cents=?)) LIMIT 1 FOR UPDATE');
            $prior->execute([$a['club_id'],$key,$reference,$first,-$amount]);
            if($prior->fetchColumn())throw new DomainException('Diese Übergabe ist bereits erfasst. Bitte Kassenbuch prüfen.');
            if($source==='first'){
                $q=$this->db->prepare("SELECT id FROM finance_accounts WHERE club_id=? AND kind='cash' FOR UPDATE");
                $q->execute([$a['club_id']]);
                $current=$q->fetchAll(\PDO::FETCH_COLUMN);
                if($current&&$current!==[$target])throw new DomainException('Bitte die vorhandene Kasse auswählen.');
                $source=$this->createAccountLocked('Vereinskasse','cash',self::field($input,'opening',20,true),$first);
            }
            if($target==='new')$target=$this->createAccountLocked('Veranstaltungskasse','cash','0',$first);
            foreach($needSource?[$source,$target]:[$target] as $id){
                $this->lockMovementAccount($id);
                if($source===$target||$this->requireActiveAccount($id)['kind']!=='cash')throw new DomainException('Zwei unterschiedliche aktive Barkassen wählen.');
            }
            if($withdrawal!=='')$this->settleAtm($input,'withdrawal',$target,$first,$amount,$reference,$key);
            else $this->cashPair($source,$target,$first,$amount,$reference,$key);
            $total=0;$created=[];$receipts=[];$seen=[];
            foreach($rows as $row){
                if(!is_array($row))throw new DomainException('Ausgaben prüfen.');
                $date=self::field($row,'date',10,true);
                self::date($date);
                if($date<$first||$date>$last)throw new DomainException('Das Zahlungsdatum muss im Abrechnungszeitraum liegen.');
                $event=self::field($row,'event',110,true);
                $id=self::field($row,'entry',64);
                $cents=self::cents(self::field($row,'amount',20,true));
                if(!$cents||($total+=$cents)>$amount)throw new DomainException('Ausgaben und übergebenen Betrag prüfen.');
                $existing=$id!=='';
                if(!$existing){
                    $recipient=$this->cashRecipient($row,$a,$created);
                    $desc=self::field($row,'description',160,true);
                    $mode=self::field($row,'proof',12)?:'original';
                    if(!in_array($mode,['original','own','signed'],true))throw new DomainException('Bitte Belegart prüfen.');
                    $number=self::field($row,'receipt',80,true);
                    if(preg_match('/[\r\n]/',$number))throw new DomainException('Belegnummer prüfen.');
                    $notes='Barbeleg '.$number;
                    $category=self::field($row,'category',30,true);
                    $rate=self::field($row,'tax',2,true);
                    $position=['description'=>$desc,'amount'=>self::decimal($cents),'tax_rate'=>$rate];
                    if($mode!=='original'){
                        if($rate!=='0'||self::field($row,'proofConfirmed',4)!=='yes')throw new DomainException('Beleg ohne Steuerausweis und tatsächliche Barzahlung bestätigen.');
                        $who=self::field($row,'legalName',150,true);
                        $address=self::field($row,'legalAddress',400,true);
                        $proof=$mode==='own'?'Eigenbeleg · Empfängerbestätigung fehlt':'Barquittung · Unterschrift laut Erfassung vorhanden';
                        $notes.="\n".$proof."\nEmpfang durch ".$who."\nAnschrift ".$address."\nAusgezahlt von ".$person."\nErfasst am ".$this->businessDay();
                        if($mode==='own')$notes.="\nGrund für fehlenden Fremdbeleg ".self::field($row,'reason',350,true);
                        $position['input_tax']='none';
                    }
                    $sphere=self::field($row,'artistSphere',2);
                    if($category==='artist'&&$sphere!==''){
                        if(!in_array($sphere,['1','3','4','9'],true))throw new DomainException('Tätigkeitsbereich prüfen.');
                        $position+=['account'=>'59000','sphere'=>$sphere];
                    }
                    $duplicate=$this->db->prepare("SELECT id FROM finance_entries WHERE club_id=? AND kind='expense' AND status<>'cancelled' AND
                        ((SUBSTRING_INDEX(notes,CHAR(10),1)=? AND (counterparty=? OR ?<>'original')) OR
                        (counterparty=? AND amount_cents=? AND document_date=? AND description=?)) LIMIT 1 FOR UPDATE");
                    $duplicate->execute([$a['club_id'],'Barbeleg '.$number,$recipient['name'],$mode,$recipient['name'],$cents,$date,$event.' · '.$desc]);
                    if($duplicate->fetchColumn())throw new DomainException('Möglicher doppelter Beleg. Bitte vorhandene Ausgabe auswählen.');
                    $id=$this->createEntryLocked(['kind'=>'expense','category'=>$category,
                        'description'=>$event.' · '.$desc,'document_date'=>$date,'due_date'=>$date,'counterparty'=>$recipient['name'],
                        'notes'=>$notes,'positions'=>[$position]],bin2hex(random_bytes(16)));
                    $this->db->prepare('INSERT INTO finance_supplier_contacts(club_id,entry_id,contact_id,contact_version,supplier_name,actor_id,created_at) VALUES(?,?,?,?,?,?,?)')
                        ->execute([$a['club_id'],$id,$recipient['id'],$recipient['version'],$recipient['name'],$a['id'],gmdate('c')]);
                    $this->audit($a,'finance.supplier.linked',$id,1);
                }else{
                    $q=$this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT');
                    $q->execute([$a['club_id'],$id]);
                    if(!$q->fetchColumn())throw new DomainException('Beleg nicht verfügbar.');
                    $q=$this->db->prepare("SELECT id FROM finance_transfer_orders WHERE club_id=? AND entry_id=? AND state IN ('prepared','approved','exported','submitted') LIMIT 1 FOR UPDATE");
                    $q->execute([$a['club_id'],$id]);
                    if($q->fetchColumn())throw new DomainException('Für diesen Beleg gibt es bereits einen Zahlungsauftrag. Bitte einzeln prüfen.');
                }
                $e=$this->currentEntry($id);
                if(isset($seen[$id])||($existing&&(int)$e['version']!==(int)($row['version']??0))||$e['kind']!=='expense'||$e['status']!=='open'||$e['remaining_cents']!==$cents||$e['reversed_on'])
                    throw new DomainException('Offener Beleg oder Restbetrag hat sich geändert. Bitte nochmals prüfen.');
                $seen[$id]=true;
                $tx=$this->insertTransaction(['account'=>$target,'booked_on'=>$date,'direction'=>'expense','amount'=>self::decimal($cents),
                    'counterparty'=>$e['counterparty'],'description'=>$reference.' · '.$event.' · '.$e['display_number']],bin2hex(random_bytes(16)),null,false);
                $this->insertAllocation($tx,1,$id,(int)$e['version'],self::decimal($cents),bin2hex(random_bytes(16)));
                $receipts[]=$e['display_number'];
            }
            if($amount!==$total+$back)throw new DomainException('Ausgaben und tatsächlich zurückgegebenes Geld stimmen nicht mit der Entnahme überein.');
            if($deposit!=='')$this->settleAtm($input,'deposit',$target,$last,$back,'Rückgabe · '.$person,bin2hex(random_bytes(16)));
            elseif($back)$this->cashPair($target,$source,$last,$back,'Rückgabe · '.$person,bin2hex(random_bytes(16)));
            return ['account'=>$withdrawal!==''?$target:$source,'paid'=>$total,'receipts'=>$receipts,'returned'=>$back];
        });
    }
}
