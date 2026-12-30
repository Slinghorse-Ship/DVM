<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
require_once dirname(__DIR__, 2).'/Finance/Invoices/InvoicePositionReview.php';
/** A consistent, permission-checked snapshot; original document bytes are never rewritten. */
final class FinanceBundle
{
 public function __construct(private PDO $db,private string $actor){}
 /** Only accepts document IDs already authorised by the current or historical file read. */
 private function provenance(string $club,array $ids,array &$files,int &$total,array &$missing):array
 {
  if(!$ids)return [];
  $marks=implode(',',array_fill(0,count($ids),'?'));
  $args=[$club,...$ids];
  $imports=DocumentCatalog::query($this->db,"SELECT document_id,content_hash,sender,subject,received_at,imported_at,
       message_uid,mailbox_key,mailbox_label,message_id,original_date
      FROM invoice_mail_imports WHERE club_id=? AND document_id IN ($marks)
      ORDER BY document_id,imported_at,content_hash",$args)->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);
  $validated=DocumentCatalog::query($this->db,"SELECT DISTINCT document_id FROM einvoice_validations
      WHERE club_id=? AND document_id IN ($marks)",$args)->fetchAll(PDO::FETCH_COLUMN);
  $rows=DocumentCatalog::query($this->db,"SELECT l.document_id,l.mailbox_key,l.message_uid,o.sha256,o.created_at,
       LENGTH(o.bytes) size,a.document_id attachment
      FROM invoice_mail_original_links l LEFT JOIN invoice_mail_originals o
        ON o.club_id=l.club_id AND o.mailbox_key=l.mailbox_key AND o.message_uid=l.message_uid
      JOIN invoice_mail_original_links a ON a.club_id=l.club_id AND a.mailbox_key=l.mailbox_key AND a.message_uid=l.message_uid
      WHERE l.club_id=? AND l.document_id IN ($marks) ORDER BY l.document_id,l.mailbox_key,l.message_uid",$args);
  $links=$messages=$related=[];
  $readable=array_fill_keys($ids,true);
  foreach($rows as $row){
   $key=self::messageKey($row);
   $links[$row['document_id']][$key]=true;
   $messages[$key]??=array_intersect_key($row,array_flip(['mailbox_key','message_uid','sha256','created_at','size']));
   $related[$key][$row['attachment']]=true;
  }
  // An original email can disclose attachments outside the selected period.
  // Check all of them before reading any original message bytes.
  $others=[];
  foreach($related as $attachments)$others+=array_diff_key($attachments,$readable);
  $guard=new Documents($this->db,$this->actor);
  foreach(array_chunk(array_keys($others),100) as $page){
   $readable+=array_fill_keys($guard->readableFinanceAttachments($page),true);
  }

  $batch=[];$size=0;
  foreach($messages as $key=>$message){
   unset($messages[$key]['size']);
   if(array_diff_key($related[$key],$readable)){
    $messages[$key]+=['state'=>'unavailable','reason'=>'Die Originalnachricht enthält weitere zugeordnete Unterlagen ohne ausreichende Leseberechtigung.'];
    continue;
   }
   if($batch&&(count($batch)>=100||$size+$message['size']>2097152)){
    $this->addMessages($club,$batch,$messages,$files,$total);
    $batch=[];$size=0;
   }
   $batch[]=$key;
   $size+=(int)$message['size'];
  }
  if($batch)$this->addMessages($club,$batch,$messages,$files,$total);

  $origins=[];
  foreach($ids as $id){
   $originals=[];
   foreach($links[$id]??[] as $key=>$_){
    $meta=$messages[$key];
    $originals[]=$meta;
    if($meta['state']==='unavailable')$missing[$key]=['document_id'=>$id]+$meta;
   }
   if(!empty($imports[$id])&&!$originals)$missing[$id]=['document_id'=>$id,'reason'=>'Keine zugehörige Originalnachricht vorhanden.'];
   $origins[$id]=['imports'=>$imports[$id]??[],'original_messages'=>$originals,'einvoice_validations'=>[]];
  }
  foreach($validated as $id)$origins[$id]['einvoice_validations']=$this->validations($club,$id,$files,$total);
  return $origins;
 }

 private static function messageKey(array $row):string
 {
  return json_encode([$row['mailbox_key'],$row['message_uid']],JSON_THROW_ON_ERROR);
 }

 private function addMessages(string $club,array $keys,array &$messages,array &$files,int &$total):void
 {
  $args=[$club];
  foreach($keys as $key){
   $args[]=$messages[$key]['mailbox_key'];
   $args[]=$messages[$key]['message_uid'];
  }
  $marks=implode(',',array_fill(0,count($keys),'(?,?)'));
  $rows=DocumentCatalog::query($this->db,"SELECT mailbox_key,message_uid,bytes FROM invoice_mail_originals
    WHERE club_id=? AND (mailbox_key,message_uid) IN ($marks)",$args);
  foreach($rows as $row){
   $key=self::messageKey($row);
   $hash=$messages[$key]['sha256']??null;
   if(!is_string($hash)||!is_string($row['bytes'])||!hash_equals($hash,hash('sha256',$row['bytes'])))continue;
   $path='emails/'.$hash.'.eml';
   if(!isset($files[$path])){
    $total+=strlen($row['bytes']);
    if($total>52428800)throw new \LengthException('Belegpaket über 50 MB. Zeitraum eingrenzen.');
    $files[$path]=$row['bytes'];
   }
   $messages[$key]+=['state'=>'included','path'=>$path];
  }
  foreach($keys as $key){
   if(!isset($messages[$key]['state']))$messages[$key]+=['state'=>'unavailable','reason'=>'Originalnachricht fehlt oder Prüfsumme stimmt nicht.'];
  }
 }

 private function validations(string $club,string $document,array &$files,int &$total):array
 {
  $validations=DocumentCatalog::query($this->db,'SELECT * FROM einvoice_validations WHERE club_id=? AND document_id=? ORDER BY id',[$club,$document])->fetchAll();
  foreach($validations as &$validation){$report=$validation['report'];unset($validation['report']);$reportHash=hash('sha256',$report);$reportPath='pruefberichte/'.$reportHash.'.xml';if(!isset($files[$reportPath])){$total+=strlen($report);if($total>52428800)throw new \LengthException('Belegpaket über 50 MB. Zeitraum eingrenzen.');$files[$reportPath]=$report;}$validation['report_path']=$reportPath;$validation['report_sha256']=$reportHash;
   $original=(new Documents($this->db,$this->actor))->file($document,(int)$validation['revision']);if(!hash_equals($validation['sha256'],hash('sha256',$original['bytes'])))throw new DomainException('Original zur E-Rechnungsprüfung stimmt nicht mit der gespeicherten Prüfsumme überein.');$originalPath='prueforiginale/'.$validation['sha256'].(($original['mime']??'')==='application/pdf'?'.pdf':'.xml');if(!isset($files[$originalPath])){$total+=strlen($original['bytes']);if($total>52428800)throw new \LengthException('Belegpaket über 50 MB. Zeitraum eingrenzen.');$files[$originalPath]=$original['bytes'];}$validation['original_path']=$originalPath;
  }
  unset($validation);
  return $validations;
 }
 /** The IDs come exclusively from the authorised, bounded selection in build(). */
 private function relatedRows(string $club,array $entries):array
 {
  if(!$entries)return [];
  $ids=array_column($entries,'id');
  $marks=implode(',',array_fill(0,count($ids),'?'));
  $args=[$club,...$ids];
  $where="club_id=? AND entry_id IN ($marks)";
  $query=fn(string $sql)=>DocumentCatalog::query($this->db,$sql,$args);
  $group=PDO::FETCH_GROUP|PDO::FETCH_ASSOC;
  $positions=$query('SELECT entry_id,'.Finance::POSITION_FIELDS." FROM accounting_positions WHERE $where ORDER BY entry_id,ordinal")->fetchAll($group);
  $details=$query("SELECT entry_id,ordinal,details_json,actor_id,created_at FROM invoice_position_details WHERE $where ORDER BY entry_id,ordinal")->fetchAll($group);
  $items=$query("SELECT entry_id,ordinal,item_id,description FROM invoice_position_items WHERE $where ORDER BY entry_id,ordinal,item_id")->fetchAll(PDO::FETCH_ASSOC);
  $inventory=[];
  foreach(InvoicePositionReview::withItemLabels($this->db,$this->actor,$items) as $item){
   $entry=$item['entry_id'];unset($item['entry_id']);$inventory[$entry][]=$item;
  }
  $events=$query("SELECT entry_id AS owner_key,e.* FROM finance_event_assignments e WHERE $where")->fetchAll($group);
  $links=$query("SELECT source_id,document_id FROM document_links WHERE club_id=? AND source_type='entry' AND source_id IN ($marks) ORDER BY source_id,document_id")->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_COLUMN);
  $returns=[];
  if(Finance::excessReturnsAvailable($this->db)){
   $returns=array_fill_keys($query("SELECT DISTINCT l.entry_id FROM finance_allocations l
      JOIN finance_excess_returns x ON x.club_id=l.club_id AND x.source_id=l.transaction_id
      WHERE l.club_id=? AND l.entry_id IN ($marks)")->fetchAll(PDO::FETCH_COLUMN),true);
  }
  $payments=$query("SELECT entry_id AS owner_key,p.* FROM invoice_payment_reports p WHERE $where ORDER BY entry_id,version DESC")->fetchAll($group);
  $details=array_map(InvoicePositionReview::decodeDetails(...),$details);
  $reviews=(new InvoiceApprovals($this->db,$this->actor))->bundleReviews($entries,$positions,$details);
  return compact('positions','details','inventory','events','links','returns','reviews','payments');
 }

 private function attachments(string $club,Documents $documents,array $links,array &$files,int &$total,array &$missing):array
 {
  $ids=[];
  foreach($links as $linked)foreach($linked as $id)$ids[$id]=true;
  $result=[];
  foreach(array_chunk(array_keys($ids),100) as $page){
   $downloads=$documents->financeDownloads($page,52428800-$total);
   $active=array_keys(array_filter($downloads));
   $origins=$this->provenance($club,$active,$files,$total,$missing);
   foreach($page as $id){
    if(!array_key_exists($id,$downloads))continue;
    $file=$downloads[$id];
    if(!$file){$result[$id]=null;continue;}
    $path=self::receiptPath($id,$file['revision'],$file['mime']);
    $total+=strlen($file['bytes']);
    if($total>52428800)throw new DomainException('Belegpaket über 50 MB. Zeitraum eingrenzen.');
    $files[$path]=$file['bytes'];
    $result[$id]=['path'=>$path,'title'=>$file['title'],'original_name'=>$file['name'],'revision'=>$file['revision'],
      'sha256'=>hash('sha256',$file['bytes']),'mail_origin'=>$origins[$id]];
   }
   unset($downloads);
  }
  return $result;
 }

 private static function receiptPath(string $id,int $revision,string $mime):string
 {
  $extension=match($mime){'application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/heic'=>'heic','image/heif'=>'heif','text/csv'=>'csv','application/xml'=>'xml',default=>'bin'};
  return 'belege/'.$id.'-v'.$revision.'.'.$extension;
 }

 public function build(array $filters):array
 {
  if($this->db->inTransaction())throw new DomainException('Belegpaket erst nach dem laufenden Speichervorgang erstellen. Die vorhandene Arbeit bleibt erhalten.');
  $this->db->exec('BEGIN');try{
   $finance=new Finance($this->db,$this->actor);[$entries,$csv]=$finance->bundleSelection($filters);
   $a=Permissions::finance($this->db,$this->actor);$documents=new Documents($this->db,$this->actor);$files=[];$rows=[];$missing=[];$blocked=[];$historicalMissing=[];$mailMissing=[];$total=0;
   $data=$this->relatedRows($a['club_id'],$entries);
   $attachments=$this->attachments($a['club_id'],$documents,$data['links']??[],$files,$total,$mailMissing);
   $verified=[];
   foreach($entries as $entry){
    $key=$entry['id'];
    $record=['id'=>$key,'number'=>$entry['display_number'],'description'=>$entry['description'],'date'=>$entry['document_date'],
     'amount_cents'=>(int)$entry['amount_cents'],'payment_state'=>$entry['payment_state'],'allocated_cents'=>(int)$entry['allocated_cents'],
     'positions'=>$data['positions'][$key]??[],'documents'=>[],'inventory_positions'=>$data['inventory'][$key]??[],
     'position_details'=>$data['details'][$key]??[],'event_assignment'=>$data['events'][$key][0]??null];
    foreach($data['links'][$key]??[] as $id){
     if(!array_key_exists($id,$attachments))$blocked[$key]=$entry['display_number'];
     elseif($attachments[$id]!==null)$record['documents'][]=$attachments[$id];
    }
    if($entry['kind']==='expense'){
     $record['approval_status']=$data['reviews'][$key]['status'];
     $record['approval_history']=$data['reviews'][$key]['history'];
     $record['approval_documents']=[];
     foreach($record['approval_history'] as $decision){$snapshot=json_decode($decision['snapshot'],true,512,JSON_THROW_ON_ERROR);
      foreach($snapshot['documents'] as $reference){
       // Equal decisions share one manifest row, divergent expected hashes never do.
       $refKey=$reference['id'].':'.$reference['revision'].':'.$reference['sha256'];
       if(isset($record['approval_documents'][$refKey]))continue;
       $meta=['document_id'=>$reference['id'],'revision'=>(int)$reference['revision'],'expected_sha256'=>$reference['sha256']];
       $current=$attachments[$reference['id']]??null;
       if($current&&$current['revision']===$meta['revision']&&hash_equals($meta['expected_sha256'],$current['sha256'])){
        $record['approval_documents'][$refKey]=$meta+['state'=>'included','path'=>$current['path'],'original_name'=>$current['original_name'],
         'sha256'=>$current['sha256'],'mail_origin'=>$current['mail_origin']];
        continue;
       }
       try{
        if($current&&$current['revision']===$meta['revision'])throw new DomainException('Historische Dateiprüfsumme stimmt nicht überein.');
        $known=$verified[$meta['document_id']][$meta['revision']]??null;
        $historical=$documents->financeApprovalFile($meta['document_id'],$meta['revision'],$known!==null);
        $digest=$historical['digest'];
        $path=self::receiptPath($meta['document_id'],$meta['revision'],$historical['mime']);
        if(!is_string($digest)||!hash_equals($meta['expected_sha256'],$digest)
            ||($known!==null&&($known['path']!==$path||!hash_equals($known['digest'],$digest)))){
         throw new DomainException('Historische Dateiprüfsumme stimmt nicht überein.');
        }
        if(!isset($files[$path])){$total+=strlen($historical['bytes']);if($total>52428800)throw new \LengthException('Belegpaket über 50 MB. Zeitraum eingrenzen.');$files[$path]=$historical['bytes'];}
        $meta+=['state'=>'included','path'=>$path,'original_name'=>$historical['name'],'sha256'=>$digest,'mail_origin'=>$attachments[$reference['id']]['mail_origin']??$this->provenance($a['club_id'],[$reference['id']],$files,$total,$mailMissing)[$reference['id']]];
        $verified[$meta['document_id']][$meta['revision']]=['path'=>$path,'digest'=>$digest];
       }catch(DomainException){$meta+=['state'=>'unavailable','reason'=>'Dateifassung fehlt, ist nicht freigegeben oder ihre Prüfsumme stimmt nicht mehr.'];$historicalMissing[]=['entry_id'=>$entry['id'],'number'=>$entry['display_number']]+$meta;}
       $record['approval_documents'][$refKey]=$meta;
      }
     }
     $record['approval_documents']=array_values($record['approval_documents']);
    }
    if($entry['kind']==='expense')$record['payment_report']=['meaning'=>'Eigene Zahlungsmeldung, kein Bankbeleg und keine Kontobuchung']+InvoicePaymentReports::summarizeHistory($entry,$data['payments'][$key]??[]);
    $record['excess_returns']=[];$excessPage=1;
    if(isset($data['returns'][$key])){
     do{$excess=$finance->excessReturnsForEntry($entry['id'],$excessPage);foreach($excess['rows'] as $return){$proof=['meaning'=>'Bezug einer tatsächlich erfolgten Überschussrückzahlung; ursprüngliche Forderung und Kontoumsätze bleiben erhalten','original'=>$return];$proofBytes=json_encode($proof,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);$proofPath='rueckzahlungen/'.$return['id'].'.json';if(!isset($files[$proofPath])){$total+=strlen($proofBytes);if($total>52428800)throw new DomainException('Belegpaket über 50 MB. Zeitraum eingrenzen.');$files[$proofPath]=$proofBytes;}$record['excess_returns'][]=['id'=>$return['id'],'cents'=>(int)$return['cents'],'source_id'=>$return['source_id'],'returned_id'=>$return['returned_id'],'state'=>$return['voided_at']===null?'active':'released','path'=>$proofPath,'sha256'=>hash('sha256',$proofBytes)];}++$excessPage;}while($excessPage<=$excess['pages']);
    }
    if(!$record['documents'])$missing[]=$entry['display_number'];$rows[]=$record;
   }
   $manifest=['version'=>2,'created_at'=>gmdate('c'),'filters'=>$filters,'entries'=>$rows,'without_accessible_file'=>$missing,'restricted_files_on_entries'=>array_values($blocked),'unavailable_approval_files'=>$historicalMissing,'unavailable_original_messages'=>array_values($mailMissing)];
   $files['finanzliste.csv']=$csv;$files['zuordnung.json']=json_encode($manifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
   $procedurePath=dirname(__DIR__, 2).'/../resources/invoice-procedure.md';$procedure=is_readable($procedurePath)?file_get_contents($procedurePath):false;if($procedure===false||trim($procedure)==='')throw new DomainException('Verfahrensbeschreibung für das Prüfpaket fehlt. Bitte den Betrieb prüfen.');$files['VERFAHREN.md']=$procedure;
   $files['LIESMICH.txt']="Kulturhus Belegpaket\nFinanzliste und Originaldateien des gewählten Belegzeitraums.\nZuordnung, Dateiversion und SHA-256 stehen in zuordnung.json.\nEnthalten sind aktuelle aktive Dateien sowie zugängliche historische Dateifassungen aus den Freigabeentscheidungen.\nFreigabeverlauf, ursprüngliche Prüfstände, Amtsnachweis und gegebenenfalls Mailherkunft stehen im Manifest.\nBelege ohne aktuelle zugängliche Datei: ".count($missing)."\nBelege mit weiteren geschützten Dateien: ".count($blocked)."\nNicht verfügbare historische Freigabedateien: ".count($historicalMissing)."\nBei fehlenden Dateien ist das Prüfpaket unvollständig; Berechtigungen und Ablage prüfen.\nKein DATEV-Importformat, keine zugesicherte GoBD-Konformität und kein vollständiges Systembackup.\n";
   $files['LIESMICH.txt'].="Zahlungsmeldungen stehen separat unter payment_report: eigene Meldung, kein Bankbeleg. Der tatsächliche Zahlungsstatus wird ausschließlich aus Kontozuordnungen berechnet.\n";
   $files['LIESMICH.txt'].="Tatsächliche Überschussrückzahlungen stehen mit ursprünglicher Prüfung und Korrekturverlauf unter excess_returns und rueckzahlungen/. Sie ändern die ursprüngliche Forderung nicht. Die historischen Prüfstände ersetzen keinen aktuellen Bankabruf.\n";
   $files['LIESMICH.txt'].="Nicht verfügbare Originalnachrichten: ".count($mailMissing)."\nOriginalmails liegen als unveränderte .eml-Dateien unter emails/. Auch weitere Mails mit identischem Rechnungsanhang werden getrennt nach Nachricht dokumentiert.\n";
   unset($manifest,$data,$rows,$attachments,$record,$historical,$proofBytes);
   $bytes=FinanceArchive::consume($files);
   $this->db->commit();return ['bytes'=>$bytes,'count'=>count($entries),'missing'=>count($missing),'restricted'=>count($blocked),'historical_missing'=>count($historicalMissing),'mail_missing'=>count($mailMissing)];
  }catch(\Throwable $e){$this->db->rollBack();if($e instanceof \LengthException)throw new DomainException($e->getMessage());throw $e;}
 }
}
