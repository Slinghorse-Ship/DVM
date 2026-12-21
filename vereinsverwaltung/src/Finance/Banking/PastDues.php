<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Historical payment evidence is independent of today's family, rate and membership status. */
trait PastDues
{
    private static function formerNameKey(string $name):string
    {
        $parts=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower(trim($name)),-1,PREG_SPLIT_NO_EMPTY);
        sort($parts,SORT_STRING);
        return implode(' ',$parts);
    }

    public function pastPayers(int $year):array
    {
        $club=$this->actor(true)['club_id'];
        $q=$this->db->prepare("SELECT c.id,c.name,m.member_number,e.display_number FROM contacts c
            JOIN memberships m ON m.club_id=c.club_id AND m.contact_id=c.id
            LEFT JOIN member_dues_people d ON d.club_id=c.club_id AND d.contact_id=c.id AND d.year=?
            LEFT JOIN finance_entries e ON e.club_id=d.club_id AND e.id=d.entry_id
            WHERE c.club_id=? AND c.archived_at IS NULL AND c.kind='person' AND m.starts_on<=? AND (m.ends_on IS NULL OR m.ends_on>=?)
            ORDER BY c.name,m.starts_on");
        $q->execute([$year,$club,$year.'-12-31',$year.'-01-01']);
        return array_column($q->fetchAll(),null,'id');
    }

    public function formerDuesRows(int $year):array
    {
        $club=$this->actor()['club_id'];
        if(!(new Registry($this->db,$this->actorId))->canReadProfiles())return [];
        $q=$this->db->prepare("SELECT c.name,e.id,e.display_number,e.status,e.amount_cents,r.reversed_on,".$this->allocatedSql()." allocated_cents
            FROM member_dues_people d JOIN contacts c ON c.club_id=d.club_id AND c.id=d.contact_id
            JOIN finance_entries e ON e.club_id=d.club_id AND e.id=d.entry_id
            LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
            WHERE d.club_id=? AND d.year=? AND c.archived_at IS NULL AND e.kind='contribution'
            AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(e.notes),e.notes,'{}'),'$.payer'))=c.id
            AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(e.notes),e.notes,'{}'),'$.former_exit_year'))=?
            ORDER BY c.name");
        $q->execute([$club,$year,(string)$year]);
        return array_map($this->paymentState(...),$q->fetchAll());
    }

    private function formerPayer(array $a,string $name,int $year,string $start,string $end,string $evidence):string
    {
        $registry=new Registry($this->db,$this->actorId);
        if(!$registry->canWrite())throw new DomainException('Zum Anlegen ist das Mitglieder-Schreibrecht erforderlich.');
        $key=self::formerNameKey($name);
        if($key===''||!str_contains($key,' ')||strlen($name)>150)throw new DomainException('Vor- und Nachnamen der einzelnen Person prüfen.');
        // A matching name must contain its longest word, independent of order and punctuation.
        $words=explode(' ',$key);usort($words,static fn($a,$b)=>strlen($b)<=>strlen($a));
        $q=$this->db->prepare("SELECT name,archived_at FROM contacts WHERE club_id=?
            AND (archived_at IS NOT NULL OR LOCATE(?,LOWER(name))>0 OR LENGTH(name)<>CHAR_LENGTH(name)) FOR SHARE NOWAIT");
        $q->execute([$a['club_id'],$words[0]]);$archived=0;
        foreach($q as $r){
            if($r['archived_at']!==null)++$archived;
            elseif(self::formerNameKey($r['name'])===$key)throw new DomainException('Kontakt bereits vorhanden. Bitte Profil und vorhandene Belege prüfen.');
        }
        if($archived){
            $archive=new ContactArchive($this->db,$this->actorId,ContactArchive::serverKey());
            if($archive->hasArchivedName(static fn($stored)=>self::formerNameKey($stored)===$key,$archived))
                throw new DomainException('Name bereits im Archiv. Bitte vorhandenen Beleg oder das archivierte Profil prüfen.');
        }
        $exact=$start!==''||$end!=='';
        if($exact){
            self::date($start);self::date($end);
            if($start>$end||$start>$year.'-12-31'||$end<$year.'-01-01'||$end>$this->businessDay())
                throw new DomainException('Die belegte Mitgliedschaft muss das Beitragsjahr einschließen und bereits beendet sein.');
        }
        $note=$exact?'Ehemaliges Mitglied.':'Ehemaliges Mitglied · Austrittsjahr '.$year.' laut Verein. Eintritt und genauer Austritt offen.';
        $id=$registry->saveContact(null,0,'person',$name,'','',['notes'=>$note.' Nachweis: '.$evidence]);
        if($exact){
            // A null mail choice skips account provisioning entirely.
            $membership=$registry->addMembership($id,'','aktiv',$start,null);
            $registry->endMembership($membership,1,$end);
        }
        return $id;
    }

    public function matchPastDues(string $transaction,int $version,array $form,string $request):string
    {
        return $this->transaction(function()use($transaction,$version,$form,$request){
            $a=$this->actor(true);$club=$a['club_id'];self::requestKey($request);
            $year=self::field($form,'dues_year',4,true);
            $type=self::field($form,'past_type',12,true);
            $payer=self::field($form,'past_payer',128,true);
            $other=self::field($form,'past_relative',128);
            $evidence=self::field($form,'past_evidence',250,true);
            if(!preg_match('/^20\d\d$/D',$year)||(int)$year<2020||$year>=substr($this->businessDay(),0,4)
                ||!in_array($type,['single','family'],true)||($other!==''&&($type!=='family'||$other===$payer))
                ||($form['confirm_past']??'')!=='1')throw new DomainException('Bitte Vorjahr, Beitragsart und Nachweis bestätigen.');
            $this->lockMovements([$transaction]);$t=$this->transactionDetail($transaction,true);
            $this->checkQuickSource($t);
            if((int)$t['version']!==$version||$t['account_kind']!=='offline'||$t['cents']<=0||$t['allocated_cents']
                ||self::cents(self::field($form,'past_amount',25,true))!==(int)$t['remaining_cents'])
                throw new DomainException('Bitte nur einen vollständigen, noch offenen Bankeingang in bestätigter Höhe auswählen.');
            if(isset($this->cashBankChoices()['deposit'][$transaction]))throw new DomainException('Bargeldeinzahlung bitte über die Kasse prüfen.');
            $new=$payer==='new';$yearOnly=false;
            if($new){
                $start=self::field($form,'former_start',10);$end=self::field($form,'former_end',10);
                $yearOnly=$start===''&&$end==='';
                if($yearOnly&&($form['exit_year_confirmed']??'')!=='1')throw new DomainException('Eintritt und Austritt angeben oder das Austrittsjahr ausdrücklich bestätigen.');
                $payer=$this->formerPayer($a,self::field($form,'former_name',150,true),(int)$year,$start,$end,$evidence);
            }
            $covered=$other!==''?[$payer,$other]:[$payer];
            $names=[];
            foreach($covered as $person){
                $q=$this->db->prepare("SELECT name FROM contacts WHERE club_id=? AND id=? AND archived_at IS NULL AND kind='person' FOR UPDATE NOWAIT");
                $q->execute([$club,$person]);$personName=$q->fetchColumn();
                if(!$personName)throw new DomainException('Profil fehlt oder ist archiviert.');
                $names[]=$personName;
                if(!$yearOnly||$person!==$payer){
                    $q=$this->db->prepare('SELECT 1 FROM memberships WHERE club_id=? AND contact_id=? AND starts_on<=? AND (ends_on IS NULL OR ends_on>=?) FOR SHARE NOWAIT');
                    $q->execute([$club,$person,$year.'-12-31',$year.'-01-01']);
                    if(!$q->fetchColumn())throw new DomainException('Mitgliedschaft für dieses Jahr im Profil prüfen.');
                }
                $q=$this->db->prepare('SELECT entry_id FROM member_dues_people WHERE club_id=? AND contact_id=? AND year=? FOR SHARE NOWAIT');
                $q->execute([$club,$person,(int)$year]);
                if($q->fetchColumn())throw new DomainException('Ein Jahresbeleg ist bereits vorhanden. Bitte den vorhandenen Beleg zuordnen.');
                $q=$this->db->prepare("SELECT entry_id FROM contribution_invoices WHERE club_id=? AND recipient_contact_id=? AND year=? FOR SHARE NOWAIT");
                $q->execute([$club,$person,(int)$year]);
                if($q->fetchColumn())throw new DomainException('Vorhandene Beitragsrechnung prüfen.');
            }
            if(array_intersect_key($this->declaredPayments($club,(int)$year),array_flip($covered)))throw new DomainException('Dieses Jahr gilt bereits als bezahlt. Den ursprünglichen Nachweis prüfen.');
            $key=substr(hash('sha256','annual-dues:'.$club.':person:'.$payer.':'.$year),0,32);
            $family=$type==='family'?'historical-'.$key:null;
            $description=($family?'Familienbeitrag':'Einzelbeitrag').' · '.$names[0].' · '.$year;
            $notes=['year'=>(int)$year,'payer'=>$payer,'covered_contacts'=>$covered,'family'=>$family,
                'historical_payment'=>true,'evidence'=>$evidence,'former_exit_year'=>$yearOnly?(int)$year:null,
                'contribution_rate'=>['amount_cents'=>(int)$t['cents'],'basis'=>'confirmed_history']];
            $amount=self::decimal((int)$t['cents']);$day=$t['booked_on'];$created=false;
            $entry=$this->createEntryLocked(['kind'=>'contribution','category'=>'membership','description'=>$description,
                'counterparty'=>$names[0],'document_date'=>$day,'due_date'=>$day,'notes'=>json_encode($notes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                'positions'=>[['description'=>$description,'amount'=>$amount,'sphere'=>'1','account'=>'40000','tax_rate'=>'0']]],$key,null,$created);
            if(!$created)throw new DomainException('Vorhandenen Jahresbeleg prüfen.');
            foreach($covered as $person)$this->db->prepare('INSERT INTO member_dues_people(club_id,contact_id,year,entry_id) VALUES(?,?,?,?)')->execute([$club,$person,(int)$year,$entry]);
            $this->insertAllocation($transaction,$version,$entry,1,$amount,$request);
            $this->audit($a,'dues.history.matched',$entry,1);
            return $entry;
        });
    }
}
