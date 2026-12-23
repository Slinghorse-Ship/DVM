<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;

/** Review is separate from importing receipts, recording past payments and future bank submission. */
final class InvoiceApprovals
{
 public const APPROVAL_REQUIRED='Zuerst die aktuelle Originalrechnung prüfen und freigeben. Dafür ist eine ausdrückliche Freigabe durch ein bestätigtes Vorstandsamt oder den Superuser erforderlich.';
 public function __construct(private PDO $db,private string $actorId){}
 private bool $currentRead=false;
 private function q(string $sql,array $args=[]):\PDOStatement{if($this->currentRead&&preg_match('/\ASELECT\b/i',ltrim($sql)))$sql.=' FOR SHARE NOWAIT';return DocumentCatalog::query($this->db,$sql,$args);}
 private function actor():array{$a=Permissions::actor($this->db,$this->actorId);if(!in_array($a['finance_access'],['read','write'],true))throw new DomainException('Finanzberechtigung erforderlich.');return $a;}
 private function office(string $actor):?array{
  // Invoice review and payment submission use the same explicit authority:
  // a confirmed board office with finance write access or a superuser.
  try{return FinancePaymentAuthority::find($this->db,$actor);}catch(DomainException){return null;}
 }
 public function canApprove():bool{return $this->office($this->actorId)!==null;}
 private function latest(string $club,string $entry):?array
 {
  if(!$this->currentRead && (new Finance($this->db,$this->actorId))->emptyReceiptPanel($entry,'approval'))return null;
  return $this->q('SELECT * FROM invoice_approvals WHERE club_id=? AND entry_id=? ORDER BY id DESC LIMIT 1',[$club,$entry])->fetch()?:null;
 }
 private static ?\WeakMap $pageSnapshots=null;

 private function snapshot(string $entry):array{
  $a=$this->actor();
  // Rendering the progress, approval history and payment form requests
  // the same evidence. Never substitute an ordinary read for a locking one.
  $page=Permissions::verifiedPage($this->db,$this->actorId)?$this->db->pageRead():null;
  $mode=(int)$this->currentRead;
  if($page){
   $saved=self::$pageSnapshots[$page][$mode]??null;
   if($saved && $saved['key']===[$this->actorId,$a['club_id'],$entry])return $saved['snapshot'];
  }
  $f=new Finance($this->db,$this->actorId);$r=$this->currentRead?$f->currentEntry($entry):$f->entry($entry);if($r['kind']!=='expense')throw new DomainException('Die Rechnungsfreigabe gilt für Ausgaben.');
  // A locking read must also see a first, concurrently added mail link.
  $mailLock=$this->currentRead?' FOR SHARE NOWAIT':'';
  $mailField=$page?",EXISTS(SELECT 1 FROM invoice_mail_original_links m
      WHERE m.club_id=d.club_id AND m.document_id=d.id $mailLock) AS has_mail":'';
  $fileJoin=$this->currentRead?Documents::LOCKED_FILE_JOIN:Documents::LATEST_FILE_JOIN;
  $files=$this->q("SELECT d.id,d.version,d.state,d.scopes,d.origin,d.kind,f.mime,f.revision,f.sha256 $mailField
      FROM document_links l JOIN documents d ON d.club_id=l.club_id AND d.id=l.document_id
      $fileJoin
      WHERE l.club_id=? AND l.source_type='entry' AND l.source_id=? ORDER BY d.id",[$a['club_id'],$entry])->fetchAll();
  $allReadable=true;$documents=new Documents($this->db,$this->actorId);
  $mailLinks=$linked=[];
  foreach($files as $offset=>$file){
   if($mailField!==''){
    $mailLinks[$file['id']]=(bool)$file['has_mail'];
    unset($files[$offset]['has_mail']);
    if(!$file['has_mail'])continue;
   }
   $linked[$file['id']]=$file;
  }
  $grouped=$this->bundleMessages($a['club_id'],$linked);
  $messages=[];
  $ids=array_column($files,'id');
  foreach($files as $file){
   foreach($grouped[$file['id']]??[] as $message){
    $messages[]=$message;
    foreach($message['attachments'] as $attachment)$ids[]=$attachment['id'];
   }
  }
  $ids=array_values(array_unique($ids));
  if($page){
   foreach(array_chunk($ids,100) as $batch){
    try{
     if($this->currentRead)$documents->checkInvoiceOriginals($batch);
     else $documents->checkInvoiceAttachments($batch);
    }catch(DomainException){$allReadable=false;}
   }
  }else{
   foreach($ids as $id){
    try{$this->currentRead?$documents->currentFinancialDocument($id):$documents->document($id);}
    catch(DomainException){$allReadable=false;}
   }
  }
  $positions=$f->positions('entry',$entry,$this->currentRead);
  $details=InvoicePositionReview::details($this->db,$this->actorId,$entry,$this->currentRead);
  $issuedCredit=CreditRefundSource::originals($this->db,$this->actorId,$entry);
  $json=self::encodeSnapshot($r,$positions,$files,$messages,$details,$issuedCredit);
  $originals=count(array_filter($files,fn($file)=>$file['state']==='active'&&$file['origin']==='upload'&&in_array($file['mime'],['application/pdf','application/xml','image/jpeg','image/png','image/heic','image/heif'],true)));
  if($issuedCredit)++$originals;
  $snapshot=['entry'=>$r,'json'=>$json,'hash'=>hash('sha256',$json),'documents_readable'=>$allReadable,'document_count'=>count($files),'original_count'=>$originals,'issued_credit'=>$issuedCredit!==null];
  if($page && $allReadable){
   self::$pageSnapshots??=new \WeakMap();
   self::$pageSnapshots[$page]??=[];
   self::$pageSnapshots[$page][$mode]=['key'=>[$this->actorId,$a['club_id'],$entry],'snapshot'=>$snapshot,'mail'=>count($mailLinks)<=100?$mailLinks:[]];
  }
  return $snapshot;
 }
 /** Only the ordinary review of this exact expense can supply display facts.
  * The mail map is keyed by directly linked files, never by mail siblings.
  * Its size is bounded, so require the actual file count as well. */
 public static function displayedEvidence(PDO $db,string $actor,string $entry):?array
 {
  if(!Permissions::verifiedPage($db,$actor))return null;
  $saved=self::$pageSnapshots[$db->pageRead()][0]??null;
  if(!$saved || $saved['key']!==[$actor,Permissions::actor($db,$actor)['club_id'],$entry])return null;
  $snapshot=$saved['snapshot'];
  if($snapshot['entry']['id']!==$entry)return null;
  return ['credit'=>$snapshot['issued_credit'],
          'only_document'=>$snapshot['document_count']===1?array_key_first($saved['mail']):null];
 }

 /** Only the fully readable preview knows whether its exact files have mail.
  * This says nothing about permission to open a message or another attachment. */
 public static function pageMailLinks(PDO $db,string $actor,array $ids):?array
 {
  if(!Permissions::verifiedPage($db,$actor))return null;
  $saved=self::$pageSnapshots[$db->pageRead()][0]??null;
  if(!$saved || $saved['key'][0]!==$actor || $saved['key'][1]!==Permissions::actor($db,$actor)['club_id'])return null;
  $selected=array_fill_keys($ids,true);
  if(array_diff_key($selected,$saved['mail']))return null;
  return array_filter(array_intersect_key($saved['mail'],$selected));
 }

 /** Payment-boundary read with current entries, approvals, file revisions, positions and access checks. */
 public function currentState(string $entry):array
 {
  $own=!$this->db->inTransaction();$previous=$this->currentRead;try{if($own)$this->db->exec('START TRANSACTION');$this->currentRead=true;$state=$this->state($entry);if($own)$this->db->commit();return $state;}catch(\Throwable $failure){if($own&&$this->db->inTransaction())$this->db->rollBack();if($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Rechnungsfreigabe oder Original wird gerade bearbeitet. Erneut prüfen.',503,$failure);throw $failure;}finally{$this->currentRead=$previous;}
 }
 /** Snapshot metadata only. Bytes and access to each other attachment are
  * checked separately before an original message may be added to the ZIP. */
 private function bundleMessages(string $club,array $documents):array
 {
  $result=[];
  foreach(array_chunk(array_keys($documents),100) as $ids){
   $marks=implode(',',array_fill(0,count($ids),'?'));
   $rows=$this->q("SELECT l.document_id,l.mailbox_key,l.message_uid,o.sha256,o.created_at,
      d.id,d.version,d.scopes,d.state
     FROM invoice_mail_original_links l JOIN invoice_mail_originals o
      ON o.club_id=l.club_id AND o.mailbox_key=l.mailbox_key AND o.message_uid=l.message_uid
     JOIN invoice_mail_original_links a ON a.club_id=l.club_id AND a.mailbox_key=l.mailbox_key AND a.message_uid=l.message_uid
     JOIN documents d ON d.club_id=a.club_id AND d.id=a.document_id
     WHERE l.club_id=? AND l.document_id IN ($marks) ORDER BY l.document_id,l.mailbox_key,l.message_uid,d.id",[$club,...$ids]);
   foreach($rows as $row){
    $id=$row['document_id'];
    $key=[$id,$row['mailbox_key'],$row['message_uid']];
    if(($previous??null)!==$key){
     $result[$id][]=array_intersect_key($row,array_flip(['document_id','mailbox_key','message_uid','sha256','created_at']));
     $index=array_key_last($result[$id]);
     $previous=$key;
    }
    $result[$id][$index]['attachments'][]=array_intersect_key($row,array_flip(['id','version','scopes','state']));
   }
  }
  return $result;
 }

 /** Display only. Never used to authorise an approval, payment or download.
  * Compare the same serialised fields, including other mail attachments, as state().
  * Issued credits still need their complete source checks. */
 public function bundleReviews(array $entries,array $positions,array $details):array
 {
  if(!$this->db->inTransaction()||count($entries)>250)throw new DomainException('Bitte Belegauswahl für das Paket prüfen.');
  $club=$this->actor()['club_id'];
  $expenses=[];
  foreach($entries as $entry){
   if($entry['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
   if($entry['kind']==='expense')$expenses[$entry['id']]=$entry;
  }
  if(!$expenses)return [];
  $where='club_id=? AND entry_id IN ('.implode(',',array_fill(0,count($expenses),'?')).')';
  $args=[$club,...array_keys($expenses)];
  $history=$this->q("SELECT entry_id AS owner_key,a.* FROM invoice_approvals a WHERE $where ORDER BY entry_id,id DESC",$args)
    ->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);
  $issued=array_fill_keys($this->q("SELECT entry_id FROM outgoing_invoices WHERE $where",$args)->fetchAll(PDO::FETCH_COLUMN),true);
  $files=$mail=$offices=$result=[];
  if($history){
   $marks=implode(',',array_fill(0,count($history),'?'));
   $rows=$this->q("SELECT l.source_id,d.id,d.version,d.state,d.scopes,d.origin,d.kind,f.mime,f.revision,f.sha256,
      EXISTS(SELECT 1 FROM invoice_mail_original_links m WHERE m.club_id=d.club_id AND m.document_id=d.id) has_mail
     FROM document_links l JOIN documents d ON d.club_id=l.club_id AND d.id=l.document_id
     ".Documents::LATEST_FILE_JOIN."
     WHERE l.club_id=? AND l.source_type='entry' AND l.source_id IN ($marks) ORDER BY l.source_id,d.id",[$club,...array_keys($history)]);
   foreach($rows as $file){
    $id=$file['source_id'];
    if($file['has_mail'])$mail[$file['id']]=true;
    unset($file['source_id'],$file['has_mail']);
    $files[$id][]=$file;
   }
  }
  $messages=$this->bundleMessages($club,$mail);
  $office=function(string $actor)use(&$offices):?array{
   if(!array_key_exists($actor,$offices))$offices[$actor]=$this->office($actor);
   return $offices[$actor];
  };
  foreach($expenses as $id=>$entry){
   $last=$history[$id][0]??null;
   if(isset($issued[$id]))$status=$this->state($id)['status'];
   else{
    $originals=[];
    foreach($files[$id]??[] as $file){
     foreach($messages[$file['id']]??[] as $message)$originals[]=$message;
    }
    $hash=$last?hash('sha256',self::encodeSnapshot($entry,$positions[$id]??[],$files[$id]??[],$originals,$details[$id]??[],null)):'';
    $status=self::decisionStatus($entry['payment_state'],$last,$hash,$office);
   }
   $result[$id]=['status'=>$status,'history'=>$history[$id]??[]];
  }
  return $result;
 }

 private static function encodeSnapshot(array $entry,array $positions,array $files,array $messages,array $details,?array $issuedCredit):string
 {
  $snapshot=['entry'=>$entry,'positions'=>$positions,'documents'=>$files,'original_messages'=>$messages,'position_details'=>$details];
  if($issuedCredit)$snapshot['issued_credit']=$issuedCredit['source'];
  return json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
 }

 private static function decisionStatus(string $paymentState,?array $last,string $hash,callable $lookup):string
 {
  if($paymentState==='paid')return 'paid';
  if(in_array($paymentState,['cancelled','reversed'],true))return 'closed';
  if(!$last)return 'pending';
  if($last['decision']==='withdrawn')return str_starts_with((string)$last['reason'],'[Klärung]')?'clarified':'withdrawn';
  $office=$lookup($last['actor_id']);
  return hash_equals($last['snapshot_hash'],$hash)&&$office&&(int)$office['version']===(int)$last['office_version']?'approved':'changed';
 }
 public function state(string $entry):array{
  $a=$this->actor();$current=$this->snapshot($entry);$last=$this->latest($a['club_id'],$entry);$r=$current['entry'];
  $status=self::decisionStatus($r['payment_state'],$last,$current['hash'],$this->office(...));
  return ['status'=>$status,'hash'=>$current['hash'],'decision_id'=>(string)($last['id']??''),'last'=>$last,'document_count'=>$current['document_count'],'original_count'=>$current['original_count'],'documents_readable'=>$current['documents_readable'],'can_approve'=>$this->canApprove()&&$current['documents_readable']&&$current['original_count']>0&&!in_array($status,['paid','closed'],true),'can_withdraw'=>$this->canApprove()&&!in_array($status,['paid','closed'],true),'payment_state'=>$r['payment_state']];
 }
 public function history(string $entry):array{$a=$this->actor();$this->snapshot($entry);return $this->q('SELECT * FROM invoice_approvals WHERE club_id=? AND entry_id=? ORDER BY id DESC',[$a['club_id'],$entry])->fetchAll();}
 /** Only the evidence export needs the complete historical snapshots. */
 public function displayHistory(string $entry):array
 {
  $a=$this->actor();
  $this->snapshot($entry);
  return $this->q("SELECT id,decision,reason,actor_id,office_evidence,created_at,snapshot_hash,
      JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.entry.amount_cents')) AS amount_cents,
      JSON_LENGTH(snapshot,'$.documents') AS document_count
    FROM invoice_approvals WHERE club_id=? AND entry_id=? ORDER BY id DESC",[$a['club_id'],$entry])->fetchAll();
 }
 public function approve(string $entry,string $hash,string $expectedDecision,string $key,bool $reviewed):int{
  if(!$reviewed)throw new DomainException('Rechnung, Betrag, Empfänger und zugeordnete Dateien ausdrücklich prüfen.');
  return $this->decide($entry,$hash,$expectedDecision,$key,'approved','');
 }
 public function withdraw(string $entry,string $hash,string $expectedDecision,string $reason,string $key):int{
  $reason=trim($reason);if($reason===''||!mb_check_encoding($reason,'UTF-8')||mb_strlen($reason,'UTF-8')>1000)throw new DomainException('Grund für die Rücknahme angeben (maximal 1000 Zeichen).');
  return $this->decide($entry,$hash,$expectedDecision,$key,'withdrawn',$reason);
 }
 public function clarify(string $entry,string $hash,string $expectedDecision,string $reason,string $key):int{
  $reason=trim($reason);if($reason===''||!mb_check_encoding($reason,'UTF-8')||mb_strlen($reason,'UTF-8')>1000)throw new DomainException('Bitte kurz beschreiben, was noch geklärt werden muss (maximal 1000 Zeichen).');
  return $this->decide($entry,$hash,$expectedDecision,$key,'withdrawn','[Klärung] '.$reason,true);
 }
 private function decide(string $entry,string $hash,string $expectedDecision,string $key,string $decision,string $reason,bool $clarifying=false):int{
  if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Formular neu öffnen.');
  $previousRead=$this->currentRead;$this->currentRead=true;
  try{return \Kulturhus\Verein\Infrastructure\Database\Transactions::run($this->db,function()use($entry,$hash,$expectedDecision,$key,$decision,$reason,$clarifying):int{
   $a=$this->actor();$office=$this->office($this->actorId);if(!$office)throw new DomainException('Nur ein bestätigtes Vorstandsamt oder der Superuser mit Finanzbearbeitungsrecht darf Rechnungen freigeben oder die Freigabe zurücknehmen.');
   $inputHash=hash('sha256',json_encode([$entry,$hash,$expectedDecision,$decision,$reason],JSON_THROW_ON_ERROR));
   $old=$this->q('SELECT * FROM invoice_approvals WHERE club_id=? AND request_key=?',[$a['club_id'],$key])->fetch();
   if($old){if($old['actor_id']!==$a['id']||!hash_equals($old['input_hash'],$inputHash))throw new DomainException('Diese Vorgangskennung wurde für andere Angaben verwendet.');return (int)$old['id'];}
   $locked=$this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT');$locked->execute([$a['club_id'],$entry]);if($locked->fetchColumn()===false)throw new DomainException('Beleg nicht verfügbar.',403);
   $current=$this->snapshot($entry);$last=$this->latest($a['club_id'],$entry);
   if(!hash_equals($current['hash'],$hash)||(string)($last['id']??'')!==$expectedDecision)throw new DomainException('Rechnung, Dateien oder Freigabestand wurden geändert. Neu öffnen und erneut prüfen.');
   if(in_array($current['entry']['payment_state'],['paid','cancelled','reversed'],true))throw new DomainException('Bereits bezahlte oder abgeschlossene Ausgaben werden hier nicht zur Zahlung freigegeben.');
   if($decision==='approved'&&!$current['documents_readable'])throw new DomainException('Alle zugeordneten Rechnungsunterlagen müssen für die Prüfung lesbar sein.');
   if($decision==='approved'&&$current['original_count']===0)throw new DomainException('Zuerst einen aktiven Originalbeleg als PDF, XML oder Bild zuordnen. Papierbelege bitte einscannen. Interne Notizen und erzeugte Vorschauen reichen nicht.');
   if($decision==='withdrawn'&&!$clarifying&&(!$last||$last['decision']!=='approved'))throw new DomainException('Keine vorhandene Freigabe zum Zurücknehmen.');
   $this->q('INSERT INTO invoice_approvals(club_id,entry_id,actor_id,office_version,office_evidence,decision,snapshot_hash,snapshot,reason,request_key,input_hash,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$a['club_id'],$entry,$a['id'],$office['version'],json_encode($office,JSON_THROW_ON_ERROR),$decision,$hash,$current['json'],$reason,$key,$inputHash,gmdate('c')]);$id=(int)$this->db->lastInsertId();
   $this->q('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],$clarifying?'invoice.clarified':'invoice.'.$decision,$entry,$current['entry']['version'],gmdate('c')]);
   $claim=$this->q('SELECT * FROM finance_reimbursement_claims WHERE club_id=? AND entry_id=?',[$a['club_id'],$entry])->fetch();
   if($current['issued_credit'])$claim=false;
   if($claim&&$decision==='approved'&&$claim['state']==='open'){
    $now=gmdate('c');$claimUpdate=$this->q('UPDATE finance_reimbursement_claims SET state=\'approved\',approved_by=?,approved_at=?,version=version+1 WHERE club_id=? AND id=? AND version=?',[$a['id'],$now,$a['club_id'],$claim['id'],$claim['version']]);if($claimUpdate->rowCount()!==1)throw new DomainException('Rechnung, Dateien oder Freigabestand wurden geändert. Neu öffnen und erneut prüfen.',409);
    $this->q('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],'finance.reimbursement.approved',$claim['id'],((int)$claim['version'])+1,$now]);
   }elseif($claim&&$decision!=='approved'&&$claim['state']==='approved'){
    $now=gmdate('c');$claimUpdate=$this->q('UPDATE finance_reimbursement_claims SET state=\'open\',approved_by=NULL,approved_at=NULL,version=version+1 WHERE club_id=? AND id=? AND version=?',[$a['club_id'],$claim['id'],$claim['version']]);if($claimUpdate->rowCount()!==1)throw new DomainException('Rechnung, Dateien oder Freigabestand wurden geändert. Neu öffnen und erneut prüfen.',409);
    $this->q('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],'finance.reimbursement.review_reopened',$claim['id'],((int)$claim['version'])+1,$now]);
   }
   return $id;
  });}finally{$this->currentRead=$previousRead;}
 }
 /** Future payment initiators must call this under their own transaction immediately before submission. */
 public function assertApproved(string $entry,bool $current=false):void{
  $a=$this->actor();if($a['finance_access']!=='write')throw new DomainException('Finanzbearbeitungsrecht erforderlich.');
  if(($current?$this->currentState($entry):$this->state($entry))['status']!=='approved')throw new DomainException(self::APPROVAL_REQUIRED);
 }
}
