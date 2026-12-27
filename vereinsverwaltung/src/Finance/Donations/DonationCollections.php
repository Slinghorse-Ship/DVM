<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
require_once __DIR__.'/DonationWaivers.php';
require_once __DIR__.'/AnnualDuesRelease.php';
/** A single donor, explicit sources, official collective form and atomically claimed evidence. */
final class DonationCollections
{
 public function __construct(private PDO $db,private string $actor){}
 private function access(bool $write=false):array{return Permissions::finance($this->db,$this->actor,$write);}
 private function q(string $sql,array $args=[]):\PDOStatement{return DocumentCatalog::query($this->db,$sql,$args);}
 public function receipts():array{$a=$this->access();return $this->q('SELECT r.* FROM donation_receipts r WHERE r.club_id=? AND EXISTS(SELECT 1 FROM donation_receipt_sources s WHERE s.club_id=r.club_id AND s.receipt_id=r.id) ORDER BY r.issued_at DESC,r.id DESC LIMIT 200',[$a['club_id']])->fetchAll();}
 public function cancel(string $id,string $reason):void{$a=$this->access(true);if(!$this->q('SELECT 1 FROM donation_receipt_sources WHERE club_id=? AND receipt_id=? LIMIT 1',[$a['club_id'],$id])->fetchColumn())throw new DomainException('Sammelbestätigung nicht verfügbar.');(new DonationReceipts($this->db,$this->actor))->cancel($id,$reason);}
 /** The invoice recipient takes precedence over a historical, string-valued payer. */
 private static function payerSql():string
 {
  $payer="JSON_EXTRACT(IF(JSON_VALID(e.notes),e.notes,'{}'),'$.payer')";
  return "CASE WHEN i.recipient_contact_id NOT IN ('','0') THEN i.recipient_contact_id
    WHEN JSON_TYPE($payer)='STRING' THEN JSON_UNQUOTE($payer) COLLATE utf8mb4_unicode_ci END";
 }
 /** Group by actual payment year and debtor, never by covered family member. */
 public function annualContributions():array
 {
  $a=$this->access();
  $tax=(new Settings($this->db,$this->actor))->section('tax')['data'];
  return $this->contributions($a['club_id'],$tax);
 }
 private function contributions(string $club,array $tax):array
 {
  $enabled=($tax['membership_deductible']??'')==='yes'&&!empty($tax['receipt_authority_reviewed'])
   &&!empty($tax['notice_document_id']);
  $net=PaymentFunding::remainingSql($this->db,'l');
  // Start with linked entries. UNION counts a family or invoiced dues payment only once.
  $payerSql=self::payerSql();
  $rows=$this->q("SELECT YEAR(t.booked_on) payment_year,t.counterparty,e.notes,i.year invoice_year,
    $payerSql payer,p.name,
    $net paid,c.receipt_id FROM (
      SELECT club_id,entry_id FROM contribution_invoices WHERE club_id=?
      UNION SELECT club_id,entry_id FROM member_dues_people WHERE club_id=?
    ) dues
    JOIN finance_entries e ON e.club_id=dues.club_id AND e.id=dues.entry_id
    JOIN finance_allocations l ON l.club_id=e.club_id AND l.entry_id=e.id
    JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id
    LEFT JOIN contribution_invoices i ON i.club_id=e.club_id AND i.entry_id=e.id
    JOIN contacts p ON p.club_id=e.club_id AND p.id=($payerSql) AND p.archived_at IS NULL
    LEFT JOIN donation_receipt_claims c ON c.club_id=l.club_id AND c.source_type='payment' AND c.source_id=l.id
    WHERE e.kind='contribution' AND e.status!='cancelled' AND l.voided_at IS NULL
    AND t.cents>0 AND t.reversal_of IS NULL AND t.booked_on<=?
    AND NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)
    AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
    HAVING paid>0 ORDER BY t.booked_on DESC,l.id",[$club,$club,Finance::today()]);
  $groups=[];
  foreach($rows as $row){
   $details=json_decode($row['notes'],true);
   $payer=$row['payer'];
   if(!is_string($payer)||$payer==='')continue;
   $key=$row['payment_year'].'/'.$payer;
   if(!isset($groups[$key])){
    $name=$row['name'];
    if(!$name)continue;
    $groups[$key]=['id'=>$payer,'name'=>$name,'year'=>(int)$row['payment_year'],'available'=>0,'claimed'=>0,'periods'=>[],'senders'=>[]];
   }
   $groups[$key][$row['receipt_id']?'claimed':'available']+=(int)$row['paid'];
   $period=trim((empty($details['family'])?'Beitrag':'Familienbeitrag').' '.($details['year']??$row['invoice_year']??''));
   $groups[$key]['periods'][$period]=true;
   $sender=trim((string)$row['counterparty']);
   if(mb_strtolower($sender)!==mb_strtolower($groups[$key]['name']))$groups[$key]['senders'][$sender?:'unbekannt']=true;
  }
  return ['enabled'=>$enabled,'groups'=>array_values($groups),'notice'=>$tax['exemption_date']??'','scope'=>$tax['assessment']??''];
 }

 public function donors():array
 {
  return $this->overview()['donors'];
 }
 /** Share one calculation within this render, including after a preview or a correction. */
 public function overview(string $contact='',?int $year=null):array
 {
  $a=$this->access();
  [$annual,$donors,$tax]=$this->sources($a['club_id']);
  $choices=['payments'=>[],'waivers'=>[]];
  $error='';
  if($contact!==''&&$year!==null){
   try{$choices=$this->readChoices($a,$contact,$year,$donors,$tax);}
   catch(DomainException $e){$error=$e->getMessage();}
  }
  return compact('donors','annual','choices','error');
 }
 public function choices(string $contact,int $year):array
 {
  $a=$this->access();
  [,$donors,$tax]=$this->sources($a['club_id']);
  return $this->readChoices($a,$contact,$year,$donors,$tax);
 }
 private function sources(string $club):array
 {
  $tax=(new Settings($this->db,$this->actor))->section('tax')['data'];
  $annual=$this->contributions($club,$tax);
  // Only financial links may make a contact visible to a finance reader.
  $donors=$this->q("SELECT c.id,c.name FROM (
    SELECT club_id,contact_id FROM donation_contacts WHERE club_id=?
    UNION SELECT club_id,contact_id FROM donation_waivers WHERE club_id=?
    UNION SELECT club_id,recipient_contact_id FROM contribution_invoices WHERE club_id=?
   ) linked JOIN contacts c ON c.club_id=linked.club_id AND c.id=linked.contact_id
   WHERE c.archived_at IS NULL ORDER BY c.name,c.id LIMIT 1000",[$club,$club,$club])->fetchAll();
  $byId=array_column($donors,null,'id');
  foreach($annual['groups'] as $payer)$byId[$payer['id']]=['id'=>$payer['id'],'name'=>$payer['name']];
  return [$annual,array_values($byId),$tax];
 }
 private function readChoices(array $a,string $contact,int $year,array $donors,array $tax):array
 {
  if($year<2000||$year>(int)date('Y'))throw new DomainException('Jahr prüfen.');
  if(!in_array($contact,array_column($donors,'id'),true))throw new DomainException('Zugeordneten Spender auswählen.');
  $net=PaymentFunding::remainingSql($this->db,'l');
  $payer=self::payerSql();
  // Keep the 2000-payment check across all donors. Resolve only one contact per allocation.
  $rows=$this->q("SELECT * FROM (
    SELECT l.id,l.entry_id,e.kind,e.description,t.booked_on,$net cents,c.receipt_id,p.id payer
    FROM finance_allocations l
    JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
    JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id
    LEFT JOIN donation_receipt_claims c ON c.club_id=l.club_id AND c.source_type='payment' AND c.source_id=l.id
    LEFT JOIN donation_contacts d ON d.club_id=e.club_id AND d.source_type='entry' AND d.source_id=e.id
    LEFT JOIN contribution_invoices i ON i.club_id=e.club_id AND i.entry_id=e.id
    LEFT JOIN contacts p ON p.club_id=e.club_id AND p.archived_at IS NULL AND p.id=(
      CASE WHEN e.kind='donation' THEN d.contact_id
       WHEN i.recipient_contact_id NOT IN ('','0') OR EXISTS(
        SELECT 1 FROM member_dues_people m WHERE m.club_id=e.club_id AND m.entry_id=e.id
       ) THEN NULLIF(($payer),'0') END)
    WHERE l.club_id=? AND e.kind IN('donation','contribution') AND e.status!='cancelled'
    AND NOT EXISTS(SELECT 1 FROM finance_reversals x WHERE x.club_id=e.club_id AND x.entry_id=e.id)
    AND l.voided_at IS NULL AND t.cents>0 AND t.reversal_of IS NULL AND t.booked_on BETWEEN ? AND ?
    AND NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)
   ) payments WHERE cents>0 ORDER BY booked_on,id LIMIT 2001",[$a['club_id'],$year.'-01-01',$year.'-12-31']);
  $out=[];
  $deductible=($tax['membership_deductible']??'')==='yes';
  $count=0;
  foreach($rows as $r){
   if(++$count>2000)throw new DomainException('Mehr als 2000 Spendenzahlungen im Jahr; Auswahl eingrenzen lassen.');
   if($r['payer']!==$contact||($r['kind']==='contribution'&&!$deductible))continue;
   unset($r['payer']);
   $out[]=$r;
  }
  $waivers=$this->q('SELECT w.*,c.receipt_id FROM donation_waivers w LEFT JOIN donation_waiver_receipt_claims c ON c.club_id=w.club_id AND c.waiver_id=w.id WHERE w.club_id=? AND w.contact_id=? AND w.cancelled_at IS NULL AND w.waived_on BETWEEN ? AND ? ORDER BY w.waived_on,w.id',[$a['club_id'],$contact,$year.'-01-01',$year.'-12-31'])->fetchAll();
  return ['payments'=>$out,'waivers'=>$waivers];
 }
 private static function ids(mixed $rows):array{if(!is_array($rows)||!array_is_list($rows)||count($rows)>100)throw new DomainException('Höchstens 100 Zuwendungen auswählen.');foreach($rows as $id)if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new DomainException('Zuwendungsauswahl prüfen.');if(count(array_unique($rows))!==count($rows))throw new DomainException('Zuwendung doppelt ausgewählt.');sort($rows);return $rows;}
 public function build(array $input):array
 {
  return $this->buildSnapshot($input,new DonationSignature($this->db,$this->actor));
 }
 private function buildSnapshot(array $input,DonationSignature $signature):array
 {
  $a=$this->access(true);if(array_diff(array_keys($input),['contact_id','from','to','payment_ids','waiver_ids','reviewed']))throw new DomainException('Unbekannte Angaben zur Sammelbestätigung.');
  if(($input['reviewed']??'')!=='1')throw new DomainException('Zuwendungen, Zeitraum und Ausstellungsberechtigung ausdrücklich prüfen.');
  foreach(['from','to'] as $key){$v=$input[$key]??'';if(!is_string($v))throw new DomainException('Zeitraum prüfen.');$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);if(!$d||$d->format('Y-m-d')!==$v||$v>date('Y-m-d'))throw new DomainException('Zeitraum prüfen.');}
  if($input['from']>$input['to']||substr($input['from'],0,4)!==substr($input['to'],0,4))throw new DomainException('Zeitraum innerhalb eines Kalenderjahres auswählen.');
  $person=DocumentCatalog::raw($this->db,$a['club_id'],'contact',is_string($input['contact_id']??null)?$input['contact_id']:'');if(!$person||$person['archived_at']||count(array_filter(explode("\n",DonationForms::donorAddress($person))))<3)throw new DomainException('Tatsächlichen Zuwender mit vollständiger Anschrift auswählen.');
  $payments=self::ids($input['payment_ids']??[]);$waivers=self::ids($input['waiver_ids']??[]);if(!$payments&&!$waivers||count($payments)+count($waivers)>100)throw new DomainException('Eine bis 100 tatsächliche Zuwendungen auswählen.');
  $forms=new DonationForms($this->db,$this->actor);$receipts=new DonationReceipts($this->db,$this->actor);$rows=[];$children=[];$links=[];$total=0;$base=null;
  foreach($payments as $id){
   $allocation=$this->q('SELECT entry_id FROM finance_allocations WHERE club_id=? AND id=?',[$a['club_id'],$id])->fetch();if(!$allocation)throw new DomainException('Zahlung nicht verfügbar.');
   $details=$forms->sourceDetails('money',$allocation['entry_id'],$id);$source=$details['source'];$donor=$source['kind']==='contribution'?$forms->contributionPayer($allocation['entry_id']):['id'=>$source['linked_donor_id']??''];
   if(($donor['id']??'')!==$person['id'])throw new DomainException('Alle Zuwendungen müssen demselben tatsächlich zugeordneten Kontakt gehören.');if($details['claimed'])throw new DomainException('Eine ausgewählte Zahlung ist bereits bescheinigt.');
   $values=array_replace($forms->defaults('money',$allocation['entry_id'],$id),['waiver'=>'no','receipt_reviewed'=>'1']);$child=$receipts->build($values,true);$date=$source['payment_date'];$amount=(int)$source['payment_amount'];
   $rows[]=['source_type'=>'entry','source_id'=>$allocation['entry_id'],'claim_id'=>$id,'date'=>$date,'type'=>$source['kind']==='contribution'?'Mitgliedsbeitrag':'Geldzuwendung','waiver'=>false,'amount_cents'=>$amount];$children[]=$child;$base??=$child;$links[]='entry:'.$allocation['entry_id'];$total+=$amount;
  }
  foreach($waivers as $id){
   $w=(new DonationWaivers($this->db,$this->actor))->entry($id);if($w['contact_id']!==$person['id'])throw new DomainException('Aufwandsverzicht gehört einem anderen Zuwender.');if($this->q('SELECT 1 FROM donation_waiver_receipt_claims WHERE club_id=? AND waiver_id=?',[$a['club_id'],$id])->fetchColumn())throw new DomainException('Aufwandsverzicht bereits bescheinigt.');
   foreach(['claim_document','waiver_document'] as $key){$saved=$w['data'][$key];$d=(new Documents($this->db,$this->actor))->document($saved['id']);if($d['state']!=='active'||$d['revision']!==$saved['revision']||$d['sha256']!==$saved['sha256']||$d['version']!==$saved['version'])throw new DomainException('Anspruchs- oder Verzichtsnachweis wurde verändert.');}
   $authority=DonationAuthority::read($this->db,$this->actor);$values=array_replace($forms->defaults('money'),['donor'=>DonationForms::donorAddress($person),'amount'=>number_format($w['amount_cents']/100,2,',',''),'donated_on'=>$w['waived_on'],'waiver'=>'yes']);$child=$forms->build($values);if($child['missing'])throw new DomainException('Steuerangaben fehlen.');$child['authority']=$authority['authority'];$child['waiver']=$w['data'];$base??=$child;$children[]=$child;
   $rows[]=['source_type'=>'waiver','source_id'=>$id,'claim_id'=>$id,'date'=>$w['waived_on'],'type'=>'Geldzuwendung','waiver'=>true,'amount_cents'=>(int)$w['amount_cents']];$total+=(int)$w['amount_cents'];
  }
  foreach($rows as $row)if($row['date']<$input['from']||$row['date']>$input['to'])throw new DomainException('Zuwendung liegt außerhalb des gewählten Zeitraums.');usort($rows,static fn($a,$b)=>[$a['date'],$a['claim_id']]<=>[$b['date'],$b['claim_id']]);
  if(count(array_unique($links))>30)throw new DomainException('Höchstens 30 unterschiedliche Spendenbelege pro Sammelbestätigung auswählen.');
  if($total>9999999999)throw new DomainException('Gesamtbetrag zu groß.');
  $tax=(new Settings($this->db,$this->actor))->section('tax')['data'];
  $procedure=$waivers?[]:$signature->procedure($tax);
  return ['kind'=>'donation_collection','collection'=>['donor'=>DonationForms::donorAddress($person),'contact_id'=>$person['id'],'from'=>$input['from'],'to'=>$input['to'],'amount_cents'=>$total,'rows'=>$rows,'form'=>$base['donation_form'],'non_deductible_memberships'=>($tax['membership_deductible']??'')==='no'],'children'=>$children,'links'=>array_values(array_unique($links)),'issued_by'=>$a['id'],'issued_on'=>date('Y-m-d'),'signature_mode'=>$procedure?'board_facsimile':'handwritten','procedure'=>$procedure,'template_sha256'=>hash_file('sha256',dirname(__DIR__, 2).'/../resources/donation-forms/collective-original.pdf')];
 }
 public function issue(array $input,string $key,?string $expectedHash=null):string
 {
  $a=$this->access(true);if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Formular neu öffnen.');ksort($input);$hash=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));$old=$this->q('SELECT * FROM donation_receipts WHERE club_id=? AND request_key=?',[$a['club_id'],$key])->fetch();
  if($old){if($old['input_hash']!==$hash||$old['issued_by']!==$a['id'])throw new DomainException('Vorgangskennung anders verwendet.');(new Documents($this->db,$this->actor))->document($old['document_id']);return $old['document_id'];}
  $signature=new DonationSignature($this->db,$this->actor);
  $snapshot=$this->buildSnapshot($input,$signature);
  if($expectedHash===null||!hash_equals(hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR)),$expectedHash))throw new DomainException('Zuerst aktuelle Sammelvorschau prüfen.');
  $id='ZB-'.date('Y').'-'.strtoupper(bin2hex(random_bytes(6)));$snapshot['receipt_number']=$id;
  $bytes=$signature->renderPrepared($snapshot);
  $before=function()use($input,$snapshot){$current=$this->build($input);unset($snapshot['receipt_number']);if($current!==$snapshot)throw new DomainException('Zuwendungen oder Nachweise wurden seit der Vorschau geändert.');};
  $after=function(string $doc)use($snapshot,$a,$id,$key,$hash){
   $this->q('INSERT INTO donation_receipts(club_id,id,document_id,request_key,input_hash,kind,source_id,issued_at,issued_by) VALUES(?,?,?,?,?,?,?,?,?)',[$a['club_id'],$id,$doc,$key,$hash,'money',$snapshot['collection']['rows'][0]['source_id'],gmdate('c'),$a['id']]);
   $sources=[];foreach($snapshot['collection']['rows'] as $r){if($r['source_type']==='waiver')$this->q('INSERT INTO donation_waiver_receipt_claims VALUES(?,?,?)',[$a['club_id'],$r['source_id'],$id]);else $this->q("INSERT INTO donation_receipt_claims VALUES(?,'payment',?,?)",[$a['club_id'],$r['claim_id'],$id]);$k=$r['source_type'].'|'.$r['source_id'].'|'.$r['date'];if(!isset($sources[$k]))$sources[$k]=$r;else $sources[$k]['amount_cents']+=$r['amount_cents'];}
   foreach($sources as $r)$this->q('INSERT INTO donation_receipt_sources VALUES(?,?,?,?,?,?)',[$a['club_id'],$id,$r['source_type'],$r['source_id'],$r['amount_cents'],$r['date']]);
   $this->q('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,1,?)',[$a['club_id'],$a['id'],'donation.collection.issued',$id,gmdate('c')]);
  };
  return (new Documents($this->db,$this->actor))->generated(strtolower($id).'.pdf',$bytes,['title'=>'Sammelzuwendungsbestätigung '.$id,'kind'=>'certificate','scope'=>'finance','document_date'=>$snapshot['issued_on'],'links'=>$snapshot['links'],'notes'=>$snapshot['procedure']?'Maschinell mit Faksimile des Vorstands erstellt. Kein Versand.':'Sammelbestätigung mit Anlage. Zur eigenhändigen Unterschrift durch eine berechtigte Person. Unterschriebenes Doppel aufbewahren. Kein Versand.'],$key,$snapshot,$before,$after);
 }
}
