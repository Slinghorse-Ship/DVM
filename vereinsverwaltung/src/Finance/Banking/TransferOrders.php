<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;
use DOMDocument;
require_once dirname(dirname(__DIR__, 2),2).'/banking/PaymentRules.php';
use Kulturhus\Banking\PaymentRules;

/**
 * Reviewed outgoing SEPA transfers for supplier invoices.
 *
 * Creating and approving an order never books a payment. After a Kassenwart or
 * confirmed board-office approval, the order may either be exported for the
 * bank portal or submitted
 * through the reviewed FinTS dialog. In both cases the invoice stays open
 * until the actual bank transaction is imported and matched here.
 */
final class TransferOrders
{
 public function __construct(private PDO $db,private string $actor,private MemberBankVault $vault){}
 private function q(string $sql,array $args=[]):\PDOStatement{if($this->db->inTransaction()&&preg_match('/\ASELECT\b/i',ltrim($sql)))$sql.=' FOR SHARE NOWAIT';$q=$this->db->prepare($sql);$q->execute($args);return $q;}
 private function access():array{return Permissions::finance($this->db,$this->actor,true);}
 public function canManage():bool{try{$this->office($this->actor);return true;}catch(DomainException){return false;}}
 public function canSend():bool{return $this->canManage();}
 private function office(string $actor):array{return FinancePaymentAuthority::require($this->db,$actor);}
 private function busy(\Throwable $failure):void{if($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Überweisungsauftrag oder Quelle wird gerade bearbeitet. Erneut prüfen.',503,$failure);}
 private function tx(callable $work):mixed{try{return \Kulturhus\Verein\Infrastructure\Database\Transactions::run($this->db,function()use($work){$a=$this->access();if(!DocumentCatalog::query($this->db,'SELECT id FROM clubs WHERE id=? FOR UPDATE NOWAIT',[$a['club_id']])->fetchColumn())throw new DomainException('Eigenen aktiven Verein auswählen.',403);return $work();});}catch(\Throwable $failure){$this->busy($failure);throw $failure;}}
 private function read(callable $work):array{$own=!$this->db->inTransaction();try{if($own)$this->db->exec('START TRANSACTION');$value=$work();if($own)$this->db->commit();return $value;}catch(\Throwable $failure){if($own&&$this->db->inTransaction())$this->db->rollBack();$this->busy($failure);throw $failure;}}
 private function audit(string $action,string $id,int $version):void{$a=$this->access();$this->q('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],$action,$id,$version,gmdate('c')]);}
 public function ordersForEntry(string $entry):array{$a=$this->access();return $this->q('SELECT id,entry_id,account_id,execution_date,state,version,total_cents,created_at,bank_reference FROM finance_transfer_orders WHERE club_id=? AND entry_id=? ORDER BY created_at DESC',[$a['club_id'],$entry])->fetchAll();}
 /** A fresh payment is allowed only after every prior submission is actually resolved. */
 public function assertNoPendingOrder(string $entry,string $exclude=''):void{$this->read(function()use($entry,$exclude):array{$a=$this->access();$orders=$this->q("SELECT id,state FROM finance_transfer_orders WHERE club_id=? AND entry_id=? AND state IN ('prepared','approved','exported','submitted') ORDER BY id",[$a['club_id'],$entry])->fetchAll();$finance=new Finance($this->db,$this->actor);foreach($orders as$order)if($order['id']!==$exclude&&($order['state']!=='submitted'||!$finance->paymentReturnResolvesTransfer($order['id'])))throw new DomainException('Für diese Rechnung besteht bereits ein laufender Überweisungsauftrag.',409);return [];});}
 public function get(string $id):array{$a=$this->access();$r=$this->q('SELECT * FROM finance_transfer_orders WHERE club_id=? AND id=?',[$a['club_id'],$id])->fetch();if(!$r)throw new DomainException('Überweisungsauftrag nicht verfügbar.');$r['snapshot']=$this->vault->openTransfer($id,$r['sealed_snapshot']);$r['transport']=$this->transport($id);return $r;}
 private static function purpose(string $value):string{$value=trim($value);if($value===''||mb_strlen($value)>140||preg_match('/[\x00-\x1f\x7f]/',$value))throw new DomainException('Verwendungszweck mit höchstens 140 Zeichen eingeben.');return $value;}
 private static function today(?\DateTimeImmutable $clock=null):string{return Finance::today($clock);}
 private static function maskedSnapshot(array $snapshot):array
 {
  $mask=static fn(string $iban):string=>substr($iban,0,2).' •••• '.substr($iban,-4);$part=static fn(array $bank):array=>['name'=>$bank['name'],'xml_name'=>mb_substr($bank['name'],0,70),'iban_masked'=>$mask($bank['iban']),'bic'=>$bank['bic']];
  return array_intersect_key($snapshot,array_fill_keys(['entry_id','entry_version','number','account_id','execution_date','purpose','total_cents','recipient_kind','credit_refund'],true))+['source_version'=>$snapshot['source_version']??1,'recipient_contact_name'=>$snapshot['recipient_contact_name']??$snapshot['recipient']['name'],'transfer_mode'=>$snapshot['transfer_mode']??'standard','source'=>$part($snapshot['source']),'recipient'=>$part($snapshot['recipient'])];
 }
 /** Masked immutable decision source; the XML and its bank accounts stay encrypted. */
 public function decisionSnapshot(string $id,bool $validate=false):array
 {
  return $this->read(function()use($id,$validate):array{$order=$this->get($id);$snapshot=$validate?$this->current($order):$order['snapshot'];$sealedHash=hash('sha256',$order['sealed_snapshot']);$transport=$order['transport'];unset($order['sealed_snapshot'],$order['snapshot'],$order['transport']);return ['order'=>$order,'sealed_sha256'=>$sealedHash,'xml_sha256'=>hash('sha256',$snapshot['xml']),'xml_bytes'=>strlen($snapshot['xml']),'source'=>self::maskedSnapshot($snapshot),'transport'=>$transport];});
 }
 /** Historical bank original; current payment authority and the protected key are required on every read. */
 public function exportedOriginal(string $id,string $sealedHash,string $xmlHash):string
 {
  return $this->read(function()use($id,$sealedHash,$xmlHash):array{$this->office($this->actor);$order=$this->get($id);if(!in_array($order['state'],['exported','submitted'],true)||!hash_equals($sealedHash,hash('sha256',$order['sealed_snapshot'])))throw new DomainException('Ursprüngliche exportierte Bankdatei nicht verfügbar.',404);$snapshot=$order['snapshot'];if(!hash_equals($xmlHash,hash('sha256',$snapshot['xml'])))throw new DomainException('Ursprüngliche exportierte Bankdatei bitte prüfen lassen.',503);return ['xml'=>$snapshot['xml']];})['xml'];
 }
 private function snapshot(string $entry,string $account,string $execution,string $purpose,string $mode='standard',bool $checkDate=true,int $sourceVersion=0):array
 {
  if(!in_array($sourceVersion,[0,1,2,3],true))throw new DomainException('Ursprüngliche Überweisungsquelle bitte prüfen lassen.',503);$a=$this->access();$f=new Finance($this->db,$this->actor);$e=$f->currentEntry($entry);if($e['kind']!=='expense')throw new DomainException('Nur eine Ausgabe kann bezahlt werden.');if(!in_array($e['payment_state'],['open','partial'],true)||$e['remaining_cents']<=0)throw new DomainException('Diese Rechnung ist bereits vollständig bezahlt oder abgeschlossen.');$paymentReport=(new InvoicePaymentReports($this->db,$this->actor))->summary($entry,true);if(($paymentReport['state']??'')==='reported')throw new DomainException('Diese Rechnung wurde bereits als bezahlt gemeldet. Erst die Zahlungsmeldung prüfen oder zurücknehmen; keine zweite Zahlung vorbereiten.');
  PaymentRules::transferMode($mode);BankImport::date($execution);if($checkDate&&($execution<self::today()||($mode==='instant'&&$execution!==self::today())))throw new DomainException('Ausführungstag prüfen. Echtzeitüberweisungen bitte am Ausführungstag vorbereiten.');$purpose=self::purpose($purpose);
  $bank=$this->q('SELECT * FROM finance_accounts WHERE club_id=? AND id=?',[$a['club_id'],$account])->fetch();if(!$bank)throw new DomainException('Konto nicht verfügbar.');$accountSettings=$f->accountSettings($account);
  if(!(int)$accountSettings['active'])throw new DomainException('Dieses Konto ist deaktiviert. Für neue Zahlungen ein aktives Konto wählen.');
  if($bank['kind']!=='offline')throw new DomainException('Für eine Überweisung ein aktives Bankkonto auswählen.');if(!(int)($accountSettings['fints_write']??0))throw new DomainException('FinTS-Schreiben ist für dieses Vereinskonto noch gesperrt. In den Kontoeinstellungen zuerst „Erlaubt“ auswählen.');
  $clubBank=(new Settings($this->db,$this->actor))->section('bank')['data'];if(($clubBank['account_id']??'')!==$account)throw new DomainException('Dieses Vereinskonto zuerst als Bankverbindung des Vereins hinterlegen.');$sourceIban=Iban::normalize((string)($clubBank['iban']??''));if($sourceIban==='')throw new DomainException('Vereins-IBAN in den Vereinseinstellungen fehlt.');$sourceBic=strtoupper(preg_replace('/\s+/','',(string)($clubBank['bic']??'')));if($sourceBic!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$sourceBic))throw new DomainException('Vereins-BIC prüfen.');
  if(in_array($sourceVersion,[1,2],true)&&$this->q("SELECT id FROM outgoing_invoices WHERE club_id=? AND entry_id=? AND kind='credit'",[$a['club_id'],$entry])->fetchColumn())throw new DomainException('Älteren Gutschriftauftrag am ursprünglichen Käufer neu prüfen. Noch nicht exportierte Aufträge verwerfen und neu vorbereiten; bereits exportierte oder eingereichte Aufträge zuerst bei der Bank klären. Frühere Bankdatei bleibt im Verlauf.',409);
  $credit=in_array($sourceVersion,[0,3],true)?CreditRefundSource::read($this->db,$this->actor,$entry,$this->vault):null;if($sourceVersion===3&&!$credit)throw new DomainException('Ursprüngliche Gutschrift für diesen Zahlungsauftrag fehlt.',409);if($sourceVersion===0)$sourceVersion=$credit?3:2;
  $claim=$this->q("SELECT r.contact_id,r.state,c.name FROM finance_reimbursement_claims r JOIN contacts c ON c.club_id=r.club_id AND c.id=r.contact_id WHERE r.club_id=? AND r.entry_id=?",[$a['club_id'],$entry])->fetch();
  if($claim&&$claim['state']==='cancelled')$claim=false;
  if($credit){
   if($claim)throw new DomainException('Eine Gutschrift ist keine private Auslage. Ursprünglichen Beleg prüfen.',409);
   $bankData=$credit['bank'];$recipientName=trim((string)$bankData['holder']);$recipientContactName=(string)$credit['summary']['current_contact_name'];$recipientIban=Iban::normalize((string)$bankData['iban']);$recipientBic=strtoupper(preg_replace('/\s+/','',(string)($bankData['bic']??'')));
   if($recipientName===''||mb_strlen($recipientName)>200||$recipientIban==='')throw new DomainException('Gespeicherte Bankverbindung des ursprünglichen Rechnungsempfängers prüfen.',409);
   if($recipientBic!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$recipientBic))throw new DomainException('Gespeicherte Bankverbindung des ursprünglichen Rechnungsempfängers prüfen.',409);
  }elseif($claim){
   if($claim['state']!=='approved')throw new DomainException('Die private Erstattung muss zuerst freigegeben werden.');
   $memberBank=$this->vault->currentBankForInvoiceReimbursement($entry,(string)$claim['contact_id']);$bankData=$memberBank['bank'];$recipientContactName=trim((string)$claim['name']);$recipientName=$sourceVersion===1?$recipientContactName:trim((string)$bankData['holder']);$recipientIban=Iban::normalize((string)$bankData['iban']);$recipientBic=strtoupper(preg_replace('/\s+/','',(string)($bankData['bic']??'')));
   if($recipientContactName===''||$recipientName===''||mb_strlen($recipientName)>($sourceVersion===1?70:200))throw new DomainException('Mitglied und tatsächlichen Kontoinhaber für die Erstattung prüfen.');
   if($recipientIban==='')throw new DomainException('IBAN des Mitglieds für die Erstattung prüfen.');
   if($recipientBic!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$recipientBic))throw new DomainException('BIC des Mitglieds prüfen.');
  }else{
   $supplier=$this->q("SELECT s.supplier_name,b.iban,b.bic
     FROM finance_supplier_contacts s
     JOIN contacts c ON c.club_id=s.club_id AND c.id=s.contact_id
     LEFT JOIN supplier_bank_details b ON b.club_id=s.club_id AND b.contact_id=s.contact_id
     WHERE s.club_id=? AND s.entry_id=? AND c.kind='organisation' AND c.archived_at IS NULL",[$a['club_id'],$entry])->fetch();
   if(!$supplier)throw new DomainException('Zuerst einen aktiven Firmenkontakt als Lieferant zuordnen.');
   if(trim((string)$supplier['iban'])==='')throw new DomainException('Für den Lieferanten ist noch keine IBAN hinterlegt. Originalrechnung und Firmenkontakt prüfen.');$recipientIban=Iban::normalize((string)$supplier['iban']);$recipientBic=strtoupper(preg_replace('/\s+/','',(string)($supplier['bic']??'')));if($recipientBic!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$recipientBic))throw new DomainException('Lieferanten-BIC prüfen.');
   $recipientName=trim((string)$supplier['supplier_name']);if($recipientName===''||mb_strlen($recipientName)>70)throw new DomainException('Lieferantenname für die Bankdatei prüfen.');
  }
  $sourceName=trim((string)($clubBank['holder']??''))?:(string)($bank['name']??'Verein');
  return ['entry_id'=>$entry,'entry_version'=>(int)$e['version'],'number'=>(string)$e['display_number'],'account_id'=>$account,'execution_date'=>$execution,'purpose'=>$purpose,'total_cents'=>(int)$e['remaining_cents'],'source'=>['name'=>$sourceName,'iban'=>$sourceIban,'bic'=>$sourceBic],'recipient'=>['name'=>$recipientName,'iban'=>$recipientIban,'bic'=>$recipientBic],'recipient_kind'=>$credit?'credit-refund':($claim?'member-reimbursement':'supplier')]+($mode==='instant'?['transfer_mode'=>'instant']:[])+($sourceVersion>=2?['source_version'=>$sourceVersion]+(($claim||$credit)?['recipient_contact_name'=>$recipientContactName]:[]):[])+($credit?['credit_refund'=>$credit['summary']]:[]);
 }
 private static function previewOf(array $s):array
 {
  $mode=$s['transfer_mode']??'standard';
  return ['hash'=>hash('sha256',json_encode($s,JSON_THROW_ON_ERROR)),'transfer_mode'=>$mode,'entry_id'=>$s['entry_id'],'number'=>$s['number'],'execution_date'=>$s['execution_date'],'purpose'=>$s['purpose'],'total_cents'=>$s['total_cents'],'recipient_name'=>$s['recipient']['name'],'iban_masked'=>substr($s['recipient']['iban'],0,2).' •••• '.substr($s['recipient']['iban'],-4),'source'=>self::maskedSnapshot($s)];
 }
 public function preview(string $entry,string $account,string $execution,string $purpose,string $mode='standard'):array
 {
  return $this->read(function()use($entry,$account,$execution,$purpose,$mode):array{
   if($mode==='instant')$execution=self::today();
   return self::previewOf($this->snapshot($entry,$account,$execution,$purpose,$mode));
  });
 }
 /** Both choices are for today. Only the instant snapshot includes a mode in its hashed data. */
 public function paymentPreviews(string $entry,string $account,string $execution,string $purpose):array
 {
  return $this->read(function()use($entry,$account,$execution,$purpose):array{
   PaymentRules::transferMode('standard');
   $today=$this->snapshot($entry,$account,$execution,$purpose,'instant');
   $instant=self::previewOf($today);
   unset($today['transfer_mode']);
   return ['standard'=>self::previewOf($today),'instant'=>$instant];
  });
 }
 public function prepare(string $entry,string $account,string $execution,string $purpose,string $expected,string $key,string $mode='standard'):string
 {
  if(!preg_match('/^[a-f0-9]{32}$/D',$key)||!preg_match('/^[a-f0-9]{64}$/D',$expected))throw new DomainException('Zahlungsformular neu öffnen.');return $this->tx(function()use($entry,$account,$execution,$purpose,$expected,$key,$mode){$a=$this->access();$old=$this->q('SELECT id,snapshot_hash FROM finance_transfer_orders WHERE club_id=? AND request_key=?',[$a['club_id'],$key])->fetch();if($old){if(!hash_equals($old['snapshot_hash'],$expected))throw new DomainException('Zahlungsformular bereits anders verwendet.');return $old['id'];}$s=$this->snapshot($entry,$account,$execution,$purpose,$mode);$hash=hash('sha256',json_encode($s,JSON_THROW_ON_ERROR));if(!hash_equals($hash,$expected))throw new DomainException('Rechnung, Bankdaten oder Betrag verändert. Vorschau erneut prüfen.');$this->assertNoPendingOrder($entry);$id=bin2hex(random_bytes(16));$created=gmdate('Y-m-d\TH:i:s\Z');$s['id']=$id;$s['created_at']=$created;$s['xml']=self::xml($s);$this->q("INSERT INTO finance_transfer_orders(club_id,id,entry_id,account_id,execution_date,state,created_by,created_at,request_key,snapshot_hash,sealed_snapshot,total_cents) VALUES(?,?,?,?,?,'prepared',?,?,?,?,?,?)",[$a['club_id'],$id,$entry,$account,$execution,$a['id'],$created,$key,$hash,$this->vault->sealTransfer($id,$s),$s['total_cents']]);$this->audit('finance.transfer.prepared',$id,1);return $id;});
 }
 private function current(array $order,bool $checkDate=true):array{$s=$order['snapshot']??$this->vault->openTransfer($order['id'],$order['sealed_snapshot']);$now=$this->snapshot($s['entry_id'],$s['account_id'],$s['execution_date'],$s['purpose'],$s['transfer_mode']??'standard',$checkDate,$s['source_version']??1);if(!hash_equals((string)$order['snapshot_hash'],hash('sha256',json_encode($now,JSON_THROW_ON_ERROR))))throw new DomainException('Rechnung, Bankdaten oder Betrag wurden geändert. Überweisungsauftrag neu vorbereiten.');return $s;}
 /** A connection lease excludes clarification during a provider step, without a financial transaction. */
 public function acquireFintsLease(string $id):string
 {
  $a=$this->access();$name='dvm-trf-'.substr(hash('sha256',$a['club_id']."\0".$id),0,55);if((int)DocumentCatalog::query($this->db,'SELECT GET_LOCK(?,0)',[$name])->fetchColumn()!==1)throw new DomainException('Ein FinTS-Schritt für diesen Auftrag läuft gerade. Nach Abschluss den tatsächlichen Ausgang erneut prüfen.',503);return $name;
 }
 public function releaseFintsLease(string $name):void{if(!preg_match('/\Advm-trf-[a-f0-9]{55}\z/D',$name))throw new DomainException('FinTS-Auftragssperre prüfen.',503);DocumentCatalog::query($this->db,'SELECT RELEASE_LOCK(?)',[$name]);}
 /** A durable attempt survives dialog expiry, cancellation and a lost bank response. */
 private function transport(string $id):?array
 {
  $a=$this->access();$row=$this->q("SELECT sequence,actor_id,action,object_version,happened_at FROM audit_events WHERE club_id=? AND object_id=? AND action IN ('finance.transfer.fints_claimed','finance.transfer.fints_not_sent','finance.transfer.fints_submitted','finance.transfer.fints_confirmed') ORDER BY sequence DESC LIMIT 1",[$a['club_id'],$id])->fetch();
  if($row)return ['pending'=>$row['action']==='finance.transfer.fints_claimed','event'=>$row];
  $order=$this->q('SELECT state,version FROM finance_transfer_orders WHERE club_id=? AND id=?',[$a['club_id'],$id])->fetch();if(!$order||$order['state']!=='approved')return null;
  if($this->q("SELECT 1 FROM audit_events WHERE club_id=? AND object_id=? AND action='finance.transfer.tracking_ready' LIMIT 1",[$a['club_id'],$id])->fetchColumn())return null;
  $approval=$this->q("SELECT sequence,actor_id,action,object_version,happened_at FROM audit_events WHERE club_id=? AND object_id=? AND action='finance.transfer.approved' AND object_version=? ORDER BY sequence DESC LIMIT 1",[$a['club_id'],$id,(int)$order['version']])->fetch();if(!$approval)throw new DomainException('Ursprüngliche Freigabe dieses früheren Überweisungsauftrags bitte prüfen lassen.',503);
  return ['pending'=>true,'legacy'=>true,'event'=>$approval];
 }
 private function noPendingTransport(string $id):void{if($this->transport($id)['pending']??false)throw new DomainException('FinTS-Ausgang dieses Auftrags ist noch offen. Bankstatus anhand eines tatsächlichen Nachweises klären; nicht erneut senden, exportieren oder verwerfen.',409);}
 public function claimFints(string $id,int $version,?string $previousDialogHash=null):array
 {
  if($this->db->inTransaction())throw new DomainException('FinTS erst nach Abschluss des offenen Speichervorgangs starten.',409);
  return $this->tx(function()use($id,$version,$previousDialogHash):array{if($previousDialogHash!==null){$previous=$this->transport($id);if(!($previous['legacy']??false)||!preg_match('/\A[a-f0-9]{64}\z/D',$previousDialogHash))throw new DomainException('Den ursprünglichen früheren Bankdialog oder einen tatsächlichen Banknachweis prüfen.',409);$payload=$this->fintsPayloadSource($id,$version);$parts=['transfer',$payload['order_id'],$payload['order_version'],$payload['source_iban'],$payload['xml']];if(($payload['transfer_mode']??'standard')!=='standard')$parts[]=$payload['transfer_mode'];$bound=hash('sha256',json_encode($parts,JSON_THROW_ON_ERROR));if(!hash_equals($previousDialogHash,$bound))throw new DomainException('Zahlungsauftrag verändert oder aus einer älteren Sitzung. Bitte neu prüfen.',409);}else $payload=$this->fintsPayload($id,$version);$this->audit('finance.transfer.fints_claimed',$id,$version);$payload['attempt_id']=(int)$this->transport($id)['event']['sequence'];return $payload;});
 }
 /** Only the same encrypted dialog may continue its own still-current attempt. */
 public function resumeFints(string $id,int $version,int $attempt):array
 {
  return $this->read(function()use($id,$version,$attempt):array{$a=$this->access();$transport=$this->transport($id);if(!$transport||!$transport['pending']||$attempt<1||(int)$transport['event']['sequence']!==$attempt||$transport['event']['actor_id']!==$a['id']||(int)$transport['event']['object_version']!==$version)throw new DomainException('Diesen offenen FinTS-Auftrag im ursprünglichen Bankdialog fortsetzen oder anhand des Banknachweises klären.',409);return $this->fintsPayloadSource($id,$version);});
 }
 /** Explicit bank evidence resolves an unknown outcome without sending or posting money. */
 public function resolveFints(string $id,int $version,int $attempt,bool $accepted,string $reference):void
 {
  $reference=trim($reference);if($reference===''||mb_strlen($reference,'UTF-8')>200||preg_match('/[\x00-\x1f\x7f]/',$reference))throw new DomainException('Tatsächliche Bankbestätigung mit Auftragsnummer und geprüftem Nachweis vollständig angeben.',422);
  $lease=$this->acquireFintsLease($id);try{$this->tx(function()use($id,$version,$attempt,$accepted,$reference):void{$a=$this->access();$this->office($this->actor);$order=$this->get($id);$transport=$this->transport($id);if($order['state']!=='approved'||(int)$order['version']!==$version||!($transport['pending']??false)||(int)$transport['event']['sequence']!==$attempt||(int)$transport['event']['object_version']!==$version)throw new DomainException('Genau den aktuellen offenen FinTS-Ausgang erneut prüfen.',409);
   $this->q('UPDATE finance_transfer_orders SET state=?,bank_reference=?,version=version+1 WHERE club_id=? AND id=?',[$accepted?'submitted':'approved',$accepted?$reference:$order['bank_reference'],$a['club_id'],$id]);$this->audit($accepted?'finance.transfer.fints_confirmed':'finance.transfer.fints_not_sent',$id,$version+1);
  });}finally{$this->releaseFintsLease($lease);}
 }
 /** Return the immutable, revalidated payload for a direct FinTS submission. */
 public function fintsPayload(string $id,int $version):array{return $this->read(function()use($id,$version):array{$this->noPendingTransport($id);$r=$this->get($id);$this->assertNoPendingOrder($r['entry_id'],$id);return $this->fintsPayloadSource($id,$version);});}
 private function fintsPayloadSource(string $id,int $version):array{$this->office($this->actor);$r=$this->get($id);if($r['state']!=='approved'||(int)$r['version']!==$version)throw new DomainException('Nur ein aktuell freigegebener Auftrag kann über FinTS gesendet werden.');(new InvoiceApprovals($this->db,$this->actor))->assertApproved($r['entry_id'],true);$s=$this->current($r);$o=$this->office((string)$r['approved_by']);if((int)$o['version']!==(int)$r['office_version'])throw new DomainException('Freigabeamt geändert. Auftrag neu prüfen.');return ['order_id'=>$r['id'],'order_version'=>(int)$r['version'],'account_id'=>$r['account_id'],'source_iban'=>$s['source']['iban'],'xml'=>$s['xml'],'reference'=>'FinTS KH'.$r['id'],'transfer_mode'=>$s['transfer_mode']??'standard'];}
 /** Mark only a bank-confirmed FinTS result as submitted; never books the invoice. */
 public function markFintsSubmitted(string $id,int $version,string $reference,int $attempt=0):void{$reference=trim($reference);if($reference===''||mb_strlen($reference)>200)throw new DomainException('Bankbestätigung prüfen.');$this->tx(function()use($id,$version,$reference,$attempt){$a=$this->access();$this->office($this->actor);$transport=$this->transport($id);if($transport['pending']??false){if($attempt<1||(int)$transport['event']['sequence']!==$attempt||$transport['event']['actor_id']!==$a['id']||(int)$transport['event']['object_version']!==$version)throw new DomainException('Genau den aktuellen offenen FinTS-Ausgang erneut prüfen.',409);}elseif($attempt!==0)throw new DomainException('Genau den aktuellen offenen FinTS-Ausgang erneut prüfen.',409);$r=$this->get($id);if($r['state']!=='approved'||(int)$r['version']!==$version)throw new DomainException('Überweisungsauftrag wurde bereits verarbeitet oder geändert.');if(!($transport['pending']??false)){$this->current($r);$this->office((string)$r['approved_by']);}$this->q("UPDATE finance_transfer_orders SET state='submitted',bank_reference=?,version=version+1 WHERE club_id=? AND id=?",[$reference,$a['club_id'],$id]);$this->audit('finance.transfer.fints_submitted',$id,$version+1);});}
 public function approve(string $id,int $version):void{$this->tx(function()use($id,$version){$a=$this->access();$r=$this->get($id);if($r['state']!=='prepared'||(int)$r['version']!==$version)throw new DomainException('Unveränderten vorbereiteten Überweisungsauftrag auswählen.');$this->assertNoPendingOrder($r['entry_id'],$id);$this->current($r);$o=$this->office($this->actor);(new InvoiceApprovals($this->db,$this->actor))->assertApproved($r['entry_id'],true);$this->q("UPDATE finance_transfer_orders SET state='approved',approved_by=?,approved_at=?,office_version=?,version=version+1 WHERE club_id=? AND id=?",[$a['id'],gmdate('c'),$o['version'],$a['club_id'],$id]);$this->audit('finance.transfer.approved',$id,$version+1);$this->audit('finance.transfer.tracking_ready',$id,$version+1);});}
 public function export(string $id,int $version):string{return $this->tx(function()use($id,$version){$a=$this->access();$this->noPendingTransport($id);$this->office($this->actor);$r=$this->get($id);if(!in_array($r['state'],['approved','exported'],true)||(int)$r['version']!==$version)throw new DomainException('Zuerst den aktuellen Zahlungsauftrag freigeben.');(new InvoiceApprovals($this->db,$this->actor))->assertApproved($r['entry_id'],true);$this->assertNoPendingOrder($r['entry_id'],$id);$s=$this->current($r);$o=$this->office((string)$r['approved_by']);if((int)$o['version']!==(int)$r['office_version'])throw new DomainException('Freigabeamt geändert. Auftrag neu prüfen.');if($r['state']==='approved'){$this->q("UPDATE finance_transfer_orders SET state='exported',exported_at=?,version=version+1 WHERE club_id=? AND id=?",[gmdate('c'),$a['club_id'],$id]);$this->audit('finance.transfer.exported',$id,$version+1);}return $s['xml'];});}
 public function submitted(string $id,int $version,string $reference):void{$reference=trim($reference);if($reference===''||mb_strlen($reference)>200)throw new DomainException('Bankbestätigung oder Auftragsnummer eingeben.');$this->tx(function()use($id,$version,$reference){$a=$this->access();$this->office($this->actor);$r=$this->get($id);if($r['state']!=='exported'||(int)$r['version']!==$version)throw new DomainException('Unveränderten exportierten Auftrag auswählen.');$this->q("UPDATE finance_transfer_orders SET state='submitted',bank_reference=?,version=version+1 WHERE club_id=? AND id=?",[$reference,$a['club_id'],$id]);$this->audit('finance.transfer.externally_submitted',$id,$version+1);});}
 public function cancel(string $id,int $version):void{$this->tx(function()use($id,$version){$a=$this->access();$this->noPendingTransport($id);$r=$this->get($id);if(!in_array($r['state'],['prepared','approved'],true)||(int)$r['version']!==$version)throw new DomainException('Exportierte Überweisungen zuerst bei der Bank klären.');$this->q("UPDATE finance_transfer_orders SET state='cancelled',version=version+1 WHERE club_id=? AND id=?",[$a['club_id'],$id]);$this->audit('finance.transfer.cancelled',$id,$version+1);});}
 public static function xml(array $s):string
 {
  $mode=PaymentRules::transferMode($s['transfer_mode']??'standard');$d=new DOMDocument('1.0','UTF-8');$d->formatOutput=true;$ns='urn:iso:std:iso:20022:tech:xsd:pain.001.001.09';$root=$d->createElementNS($ns,'Document');$d->appendChild($root);$add=static function($parent,string $name,?string $value=null)use($d,$ns){$n=$d->createElementNS($ns,$name);if($value!==null)$n->appendChild($d->createTextNode($value));$parent->appendChild($n);return $n;};$init=$add($root,'CstmrCdtTrfInitn');$h=$add($init,'GrpHdr');$add($h,'MsgId','KH'.$s['id']);$add($h,'CreDtTm',$s['created_at']);$add($h,'NbOfTxs','1');$add($h,'CtrlSum',Finance::decimal($s['total_cents']));$add($add($h,'InitgPty'),'Nm',mb_substr($s['source']['name'],0,70));$p=$add($init,'PmtInf');$add($p,'PmtInfId','KH'.$s['id']);$add($p,'PmtMtd','TRF');$add($p,'BtchBookg','false');$add($p,'NbOfTxs','1');$add($p,'CtrlSum',Finance::decimal($s['total_cents']));$type=$add($p,'PmtTpInf');$lvl=$add($type,'SvcLvl');$add($lvl,'Cd','SEPA');if($mode==='instant')$add($add($type,'LclInstrm'),'Cd','INST');$req=$add($p,'ReqdExctnDt');$add($req,'Dt',$s['execution_date']);$add($add($p,'Dbtr'),'Nm',mb_substr($s['source']['name'],0,70));$sourceAcct=$add($add($p,'DbtrAcct'),'Id');$add($sourceAcct,'IBAN',$s['source']['iban']);$agent=$add($add($p,'DbtrAgt'),'FinInstnId');if($s['source']['bic']!=='')$add($agent,'BICFI',$s['source']['bic']);else $add($add($agent,'Othr'),'Id','NOTPROVIDED');$add($p,'ChrgBr','SLEV');$tx=$add($p,'CdtTrfTxInf');$add($add($tx,'PmtId'),'EndToEndId','KH'.substr($s['id'],0,24).'-1');$amt=$add($add($tx,'Amt'),'InstdAmt',Finance::decimal($s['total_cents']));$amt->setAttribute('Ccy','EUR');if($s['recipient']['bic']!=='')$add($add($add($tx,'CdtrAgt'),'FinInstnId'),'BICFI',$s['recipient']['bic']);$add($add($tx,'Cdtr'),'Nm',mb_substr($s['recipient']['name'],0,70));$add($add($add($tx,'CdtrAcct'),'Id'),'IBAN',$s['recipient']['iban']);$add($add($tx,'RmtInf'),'Ustrd',mb_substr($s['purpose'],0,140));$xml=$d->saveXML();if($xml===false||!$d->documentElement||$d->documentElement->localName!=='Document')throw new DomainException('Überweisungsdatei konnte nicht erstellt werden.');$old=libxml_use_internal_errors(true);try{if(!$d->schemaValidate(dirname(dirname(__DIR__, 2),2).'/banking/schemas/pain.001.001.09_GBIC_5.xsd'))throw new DomainException('Überweisungsdatei entspricht nicht dem SEPA-Format. Angaben prüfen.');}finally{libxml_clear_errors();libxml_use_internal_errors($old);}return $xml;
 }
}
