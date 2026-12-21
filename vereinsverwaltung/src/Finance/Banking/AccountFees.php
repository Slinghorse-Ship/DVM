<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

trait AccountFees
{
    /** Match a single monthly charge, never a balance, interest or composite settlement. */
    public static function monthlyCharge(string $date,int $cents,string $description):bool
    {
        if(!in_array($cents,[-200,-220,-240],true))return false;
        $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$day||$day->format('Y-m-d')!==$date||$day->format('t')-$day->format('d')>5)return false;
        $end=$day->format('t.m.Y');
        // A bank can use commercial day 30 in the second (interest period) date.
        $period='30.'.$day->format('m.Y');
        $text=preg_replace('/\s+/u',' ',trim($description));
        if(!preg_match('/^Abschluss per (\d\d\.\d\d\.\d{4}) Saldo Rechnungsabschluss per (\d\d\.\d\d\.\d{4}) incl\. Abschlussbetrag -? ?[\d.]+,\d\d Entgelte: - (\d+,\d\d)$/Du',$text,$m))return false;
        return $m[1]===$end&&in_array($m[2],[$end,$period],true)&&self::decimal(-$cents)===str_replace(',','.',$m[3]);
    }

    public static function cardCharge(string $date,int $cents,string $name,string $description):bool
    {
        if($cents!==-750||!in_array($name,['Ausgabe einer Debitkarte','Jahrespreis girocard'],true))return false;
        $text=preg_replace('/\s+/u','',$description);
        return preg_match('/^Kartendaten:[\p{L}.\x27-]+IBANDE\d{20}Gültigbis\d{2}\.\d{4}Folge-Nr\.\d+AusgabeeinerDebitkarte:Jahrespreisgirocardbezahltbis12\.(\d{4})$/Du',$text,$m)===1
            &&$m[1]===substr($date,0,4);
    }

    /** Require the bank's structured charge classification in addition to the statement text. */
    public static function bankChargeEvidence(string $payload,bool $card):bool
    {
        $raw=json_decode($payload,true);
        $xml=$raw['camt_entry']??null;
        if(!is_string($xml)||str_contains($xml,'<!'))return false;
        $domain=$card?'<Cd>MDOP</Cd><SubFmlyCd>CHRG</SubFmlyCd>':'<Cd>OPCL</Cd><SubFmlyCd>ACCC</SubFmlyCd>';
        $xml=preg_replace('/>\s+</u','><',$xml);
        $prefix='<BkTxCd><Domn><Cd>ACMT</Cd><Fmly>'.$domain.'</Fmly></Domn>';
        return str_contains($xml,$prefix)&&substr_count($xml,'<BkTxCd>')===substr_count($xml,$prefix);
    }

    public function assignAccountFeeLocked(string $id):bool
    {
        if(!$this->db->inTransaction())throw new DomainException('Zuordnung nur im laufenden Speichervorgang.');
        $a=$this->actor(true);
        $this->lockMovements([$id]);
        $t=$this->transactionDetail($id,true);
        $date=$t['booked_on'];$sum=(int)$t['cents'];
        $card=self::cardCharge($date,$sum,$t['counterparty'],$t['description']);
        if($t['reversal_of']||$t['reversed_on']||(int)$t['remaining_cents']!==-$sum||
            (!$card&&($t['counterparty']!==''||!self::monthlyCharge($date,$sum,$t['description'])))||$this->allocations($id,true,true))return false;
        $settings=$this->accountSettings($t['account_id']);
        if(empty($settings['active'])||empty($settings['fints_read']))return false;
        $q=$this->db->prepare("SELECT r.id,r.description,r.counterparty,r.booked_on,r.cents FROM bank_transaction_sources s
            JOIN bank_import_records r ON r.club_id=s.club_id AND r.id=s.record_id
            JOIN bank_account_mappings m ON m.club_id=r.club_id AND m.id=r.mapping_id
            JOIN finance_accounts b ON b.club_id=m.club_id AND b.id=m.account_id
            WHERE s.club_id=? AND s.transaction_id=? AND s.kind='imported' AND r.state='imported'
            AND r.bank_status='BOOK' AND r.currency='EUR' AND m.provider='fints' AND m.environment='PRODUCTION'
            AND m.account_id=? AND b.kind='offline' FOR SHARE NOWAIT");
        $q->execute([$a['club_id'],$id,$t['account_id']]);
        $proof=$q->fetchAll();
        if(count($proof)!==1||$proof[0]['description']!==$t['description']||$proof[0]['counterparty']!==$t['counterparty']||
            $proof[0]['booked_on']!==$date||(int)$proof[0]['cents']!==$sum)return false;
        $q=$this->db->prepare("SELECT payload,sha256 FROM bank_import_observations WHERE club_id=? AND record_id=? ORDER BY run_id,ordinal LIMIT 1");
        $q->execute([$a['club_id'],$proof[0]['id']]);
        $raw=$q->fetch();
        if(!$raw||!hash_equals($raw['sha256'],hash('sha256',$raw['payload']))||!self::bankChargeEvidence($raw['payload'],$card))return false;
        $month=substr($date,0,7);
        $period=$card?'card:'.substr($month,0,4).':'.preg_replace('/\s+/u','',explode('IBAN',$t['description'])[0]):$month;
        $key=substr(hash('sha256','bank-fee:'.$t['account_id'].':'.$period),0,32);
        $q=$this->db->prepare("SELECT id FROM finance_entries WHERE club_id=? AND (request_key=? OR
            (kind='expense' AND document_date LIKE ? AND amount_cents=? AND
             (category IN ('bank_fees','bank_card') OR LOWER(description) REGEXP 'bankgeb|kontof|rechnungsabschluss|abschluss per|geldverkehr|girocard|debitkarte'))) LIMIT 1 FOR UPDATE");
        $q->execute([$a['club_id'],$key,$month.'-%',-$sum]);
        if($q->fetchColumn())return false;
        $catalog=$this->taxAccounts(TaxCatalog::assignmentYear((int)substr($date,0,4)));
        if(empty($catalog['68550']['active']))return false;
        $label=$card?'Bankgebühr · Jahrespreis girocard '.substr($date,0,4):'Kontoführungsgebühr · '.substr($date,5,2).'.'.substr($date,0,4);
        $amount=self::decimal(-$sum);
        $entry=$this->createEntryLocked(['kind'=>'expense','category'=>$card?'bank_card':'bank_fees','description'=>$label,
            'document_date'=>$date,'due_date'=>$date,'notes'=>$card?'FinTS · Ausgabe einer Debitkarte · Jahrespreis':'FinTS · '.$t['description'],
            'positions'=>[['description'=>$label,'amount'=>$amount,'sphere'=>'9','account'=>'68550','tax_rate'=>'0','input_tax'=>'none']]],
            $key,null,$created);
        if(!$created)return false;
        $this->insertAllocation($id,(int)$t['version'],$entry,(int)$this->currentEntry($entry)['version'],$amount,$key);
        return true;
    }
}
