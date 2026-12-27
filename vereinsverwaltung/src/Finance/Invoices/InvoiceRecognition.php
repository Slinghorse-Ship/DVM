<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;
use Kulturhus\Verein\Infrastructure\Database\Transactions;

/** Explicit local OCR, immutable original binding, and no financial mutation. */
final class InvoiceRecognition
{
 private const TYPES=['application/pdf','application/xml','image/jpeg','image/png','image/heic','image/heif'];
 public const VERSION='16';
 public function __construct(private PDO $db,private string $actor){}
 private function inventoryContext(string $item):array
 {
  $inventory=new Inventory($this->db,$this->actor);if(!$inventory->canWrite()||!(new Finance($this->db,$this->actor))->canWrite())throw new DomainException('Finanz- und Inventar-Bearbeitungsrechte erforderlich.');
  return $inventory->item($item);
 }
 public function runInventory(string $document,int $revision,string $item):array
 {
  $inventoryItem=$this->inventoryContext($item);$doc=$this->context($document,true);
  if(!array_filter($doc['links'],static fn($link)=>($link['source_type']==='item'&&$link['source_id']===$item)||($link['source_type']==='entry'&&!empty($inventoryItem['source_entry'])&&$link['source_id']===$inventoryItem['source_entry'])))throw new DomainException('Die Rechnung gehört nicht zu diesem Gegenstand.');
  return $this->run($document,$revision);
 }
 public function runStaged(string $token,string $action,string $field,string $key,string $item):array
 {
  require_once dirname(__DIR__, 2).'/Infrastructure/Media/LiveUploads.php';
  $guard=function()use($action,$field,$item){
   $this->inventoryContext($item);
   if(!(new Finance($this->db,$this->actor))->canWrite()||!(new Inventory($this->db,$this->actor))->canWrite()||!(new Documents($this->db,$this->actor))->canWrite())throw new DomainException('Finanz-, Inventar- und Dokument-Bearbeitungsrechte erforderlich.');
   if(!in_array($action,['document-upload','document-upload-many'],true)||!in_array($field,LiveUploads::FIELDS[$action]??[],true))throw new DomainException('Bitte einen Rechnungsupload auswählen.');
  };
  $guard();$original=LiveUploads::snapshot($this->actor,$token,$action,$field,$key);
  $result=self::extract($original['bytes'],$original['mime']);
  $guard();$current=LiveUploads::snapshot($this->actor,$token,$action,$field,$key);
  if(!hash_equals($original['sha256'],$current['sha256']))throw new DomainException('Rechnungsupload wurde inzwischen geändert.');
  return $result+['sha256'=>$original['sha256'],'staging'=>true];
 }
 private function context(string $id,bool $write=false):array
 {
  $actor=Permissions::actor($this->db,$this->actor);
  if(!in_array($actor['finance_access'],$write?['write']:['read','write'],true))
   throw new DomainException('Finanzberechtigung für die Rechnungserkennung erforderlich.',403);
  $doc=(new Documents($this->db,$this->actor))->documentPage([$id])[0];
  if($actor['club_id']!==$doc['club_id'])throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
  self::checkDocument($doc);
  return $doc;
 }

 private static function checkDocument(array $doc):void
 {
  if(!in_array($doc['kind'],['receipt','invoice'],true)||!in_array('finance',$doc['scopes'],true))
   throw new DomainException('Bitte einen Finanzbeleg auswählen.');
 }

 /** Read the original's digest at source. Never trust a cached hash without checking the bytes. */
 private function cached(string $club,string $id,array $file,bool $claim=false):?array
 {
  $q=$this->db->prepare('SELECT r.state,r.result_json,r.lease_until,r.revision,r.sha256,r.parser_version,
      SHA2(f.bytes,256) actual_hash FROM invoice_recognition r
      LEFT JOIN document_files f ON f.club_id=r.club_id AND f.document_id=r.document_id
        AND f.revision=r.revision AND f.revision=? AND BINARY r.parser_version=?
      WHERE r.club_id=? AND r.document_id=?');
  $q->execute([$file['revision'],self::VERSION,$club,$id]);
  $row=$q->fetch();
  if(!$row)return null;
  $active=(int)$row['lease_until']>time();
  if($claim&&$active)throw new DomainException('Die Rechnungserkennung läuft bereits. Bitte kurz warten.',409);
  if($row['parser_version']!==self::VERSION||(int)$row['revision']!==(int)$file['revision']
     ||!hash_equals($file['sha256'],$row['sha256'])||!hash_equals($row['sha256'],(string)$row['actual_hash']))return null;
  $result=json_decode($row['result_json'],true,512,JSON_THROW_ON_ERROR);
  return array_replace($result,[
   'state'=>$row['state']==='running'&&!$active?'failed':$row['state'],
   'revision'=>(int)$row['revision'],'sha256'=>$row['sha256'],
  ]);
 }

 private static function checkInput(array $file,int $revision):void
 {
  if($revision!==0&&$revision!==(int)$file['revision'])throw new DomainException('Die Datei wurde inzwischen geändert. Bitte neu öffnen.');
  if(!in_array($file['mime'],self::TYPES,true))throw new DomainException('Rechnungsauslese unterstützt XML, PDF, JPG, PNG und HEIC.');
  if((int)$file['size']>10485760)throw new DomainException('Texterkennung: höchstens 10 MB.');
 }

 private function lookup(string $id,?int $requestedRevision):?array
 {
  $read=function()use($id,$requestedRevision){
   $doc=$this->context($id,$requestedRevision!==null);
   if($requestedRevision!==null)self::checkInput($doc,$requestedRevision);
   return $this->cached($doc['club_id'],$id,$doc,$requestedRevision!==null);
  };
  return $this->db->inTransaction()?$read():Permissions::lockedRead($this->db,$this->actor,$read);
 }

 public function result(string $id):?array
 {
  return $this->lookup($id,null);
 }

 /** The PDF worker checks embedded XML before extracting text or doing OCR.
  * A verified plain-PDF result needs no second Python worker on reopening.
  * Hybrid invoices still go through the original XML inspection and validation UI. */
 public function pdfPreview(string $id):array
 {
  $documents=new Documents($this->db,$this->actor);
  $preview=[];
  if($this->db instanceof MySqlDatabaseConnection&&$this->db->pageRead()){
   $doc=$this->context($id);
   if($doc['mime']!=='application/pdf')throw new DomainException('Bitte ein Rechnungs-PDF auswählen.');
   $preview['recognition']=$result=$this->cached($doc['club_id'],$id,$doc);
   if(($result['state']??null)==='ready'&&in_array($result['method']??null,['text','ocr','mixed'],true)){
    return ['inspection'=>null,'recognition'=>$result];
   }
  }
  return ['inspection'=>EInvoiceInspection::document($documents,$id)]+$preview;
 }

 /** A cached POST still requires write access and an exact original revision. */
 public function readyForRun(string $id,int $revision):?array
 {
  $cached=$this->lookup($id,$revision);
  return ($cached['state']??'')==='ready'?$cached:null;
 }

 /** Serialize the first claim as well as retries on the existing document, never on the whole club. */
 private function withDocument(string $id,callable $action):array
 {
  try{
   return Transactions::rowLocked($this->db,function()use($id,$action){
    $club=Permissions::finance($this->db,$this->actor,true)['club_id'];
    $q=$this->db->prepare('SELECT id FROM documents WHERE club_id=? AND id=? FOR UPDATE NOWAIT');
    $q->execute([$club,$id]);
    if($q->fetchColumn()!==$id)throw new DomainException('Dokument nicht verfügbar.');
    $head=(new Documents($this->db,$this->actor))->currentFinancialDocument($id);
    if($head['trashed'])throw new DomainException('Rechnung wurde gelöscht. Sie kann im Papierkorb wiederhergestellt werden.');
    self::checkDocument($head['document']);
    return $action($club,$head['file']??throw new DomainException('Dokumentversion nicht verfügbar.'));
   });
  }catch(\PDOException $error){
   if(($error->errorInfo[1]??null)!==3572)throw $error;
   throw new DomainException('Die Rechnungserkennung läuft bereits. Bitte kurz warten.',409,$error);
  }
 }

 private function claim(string $id,int $revision):array
 {
  return $this->withDocument($id,function($club,$file)use($id,$revision){
   self::checkInput($file,$revision);
   $cached=$this->cached($club,$id,$file,true);
   if(($cached['state']??'')==='ready')return ['cached'=>$cached];

   $token=bin2hex(random_bytes(16));
   $q=$this->db->prepare("INSERT INTO invoice_recognition
       (club_id,document_id,revision,sha256,parser_version,state,result_json,lease_token,lease_until,updated_at,actor_id)
       VALUES(?,?,?,?,?,'running','{}',?,?,?,?) ON DUPLICATE KEY UPDATE
       revision=VALUES(revision),sha256=VALUES(sha256),parser_version=VALUES(parser_version),state='running',
       result_json='{}',lease_token=VALUES(lease_token),lease_until=VALUES(lease_until),
       updated_at=VALUES(updated_at),actor_id=VALUES(actor_id)");
   $q->execute([$club,$id,$file['revision'],$file['sha256'],self::VERSION,$token,time()+120,gmdate('c'),$this->actor]);
   return ['club'=>$club,'token'=>$token,'revision'=>(int)$file['revision'],'hash'=>$file['sha256'],'mime'=>$file['mime']];
  });
 }

 private function recognize(string $id,array $job):array
 {
  $q=$this->db->prepare('SELECT bytes FROM document_files WHERE club_id=? AND document_id=? AND revision=?');
  $q->execute([$job['club'],$id,$job['revision']]);
  $bytes=$q->fetchColumn();
  $q->closeCursor();
  if(!is_string($bytes)||!hash_equals($job['hash'],hash('sha256',$bytes)))
   throw new DomainException('Die Datei wurde während der Erkennung geändert. Bitte erneut starten.');
  return self::extract($bytes,$job['mime']);
 }

 public function run(string $id,int $revision=0):array
 {
  if($this->db->inTransaction())throw new \LogicException('Die Rechnungserkennung benötigt eine eigene Transaktion.');
  // Fast path for a repeated click. A miss is checked again after locking the document.
  $cached=$this->readyForRun($id,$revision);
  if($cached!==null)return $cached;
  $job=$this->claim($id,$revision);
  if(isset($job['cached']))return $job['cached'];

  try{
   return $this->complete($id,$job);
  }catch(\Throwable $failure){
   // A concurrent replacement must keep its lease. On loss of connectivity the timeout still applies.
   try{
    $release=$this->db->prepare("UPDATE invoice_recognition SET state='failed',lease_token='',lease_until=0,updated_at=?
        WHERE club_id=? AND document_id=? AND lease_token=? AND state='running'");
    $release->execute([gmdate('c'),$job['club'],$id,$job['token']]);
   }catch(\PDOException){}
   throw $failure;
  }
 }

 private function complete(string $id,array $job):array
 {
  // No database transaction or document lock spans the external process.
  try{$result=$this->recognize($id,$job);}
  catch(DomainException $e){$result=['state'=>'failed','error'=>$e->getMessage(),'fields'=>[],'items'=>[]];}
  $json=json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
  return $this->withDocument($id,function($club,$file)use($id,$job,$result,$json){
   if($club!==$job['club']||(int)$file['revision']!==$job['revision']||!hash_equals($job['hash'],$file['sha256']))
    throw new DomainException('Die Datei wurde während der Erkennung geändert. Bitte erneut starten.');
   $q=$this->db->prepare("UPDATE invoice_recognition r JOIN document_files f
       ON f.club_id=r.club_id AND f.document_id=r.document_id AND f.revision=r.revision
       SET r.state=?,r.result_json=?,r.lease_token='',r.lease_until=0,r.updated_at=?
       WHERE r.club_id=? AND r.document_id=? AND r.lease_token=? AND r.revision=?
         AND r.sha256=? AND r.sha256=SHA2(f.bytes,256)");
   $q->execute([$result['state'],$json,gmdate('c'),$club,$id,$job['token'],$job['revision'],$job['hash']]);
   if($q->rowCount()!==1)throw new DomainException('Die Erkennung wurde inzwischen ersetzt. Bitte neu öffnen.');
   return $result+['revision'=>$job['revision'],'sha256'=>$job['hash']];
  });
 }
 /** Keep the original first lock compatible with existing installations. */
 private static function workerSlot(string $directory,int $limit)
 {
  for($slot=1;$slot<=$limit;$slot++){
   $path=$directory.'/invoice-recognition'.($slot===1?'':'-'.$slot).'.lock';
   $lock=@fopen($path,'c');
   if($lock===false)throw new DomainException('Texterkennung kann derzeit nicht sicher gestartet werden.');
   @chmod($path,0600);
   if(flock($lock,LOCK_EX|LOCK_NB,$busy))return $lock;
   fclose($lock);
   if(!$busy)throw new DomainException('Texterkennung kann derzeit nicht sicher gestartet werden.');
  }
  throw new DomainException('Es wird gerade eine Rechnung ausgelesen. Bitte kurz warten und erneut starten.',409);
 }

 public static function extract(string $bytes,string $mime,string $mode='recognize'):array
 {
  if(!in_array($mode,['recognize','preview','embedded_xml','report_text'],true)||(in_array($mode,['embedded_xml','report_text'],true)&&$mime!=='application/pdf')||($mode==='preview'&&!in_array($mime,['image/heic','image/heif'],true)))throw new DomainException('Ungültiger Bildvorgang.');
  if(strlen($bytes)>10485760||!in_array($mime,self::TYPES,true))throw new DomainException('Dateigröße oder Dateityp für Texterkennung nicht zulässig.');
  if($mime==='application/xml'){if($mode!=='recognize')throw new DomainException('Ungültiger XML-Vorgang.');return self::structured($bytes,'xml');}
  $config=getenv('VEREIN_OCR_RUNTIME');
  if(!$config){
   $root=getenv('VEREIN_PRIVATE_ROOT');
   $installed=$root?rtrim($root,'/').'/runtime-config/ocr.json':'';
   $config=$installed!==''&&is_file($installed)?$installed:dirname(dirname(__DIR__, 2),2).'/.local/vereinsverwaltung/ocr-runtime.json';
  }
  $runtime=self::runtime($config);
  $lock=self::workerSlot(dirname(realpath($config)),$runtime['worker_limit']??2);
  $dir=sys_get_temp_dir().'/kulturhus-ocr-'.bin2hex(random_bytes(16));$process=null;$pipes=[];
  try{if(!mkdir($dir,0700))throw new DomainException('Arbeitsordner für Texterkennung fehlt.');file_put_contents($dir.'/input.bin',$bytes);chmod($dir.'/input.bin',0600);file_put_contents($dir.'/request.json',json_encode(['mime'=>$mime,'runtime'=>$runtime,'mode'=>$mode],JSON_THROW_ON_ERROR));chmod($dir.'/request.json',0600);
   $environment=['PATH'=>PHP_OS_FAMILY==='Windows'?'C:\\Windows\\System32':'/usr/bin:/bin','LANG'=>'C.UTF-8','LC_ALL'=>'C.UTF-8','TMPDIR'=>$dir,'TMP'=>$dir,'TEMP'=>$dir,'OMP_THREAD_LIMIT'=>'1','OMP_NUM_THREADS'=>'1'];if(PHP_OS_FAMILY==='Windows')$environment['SystemRoot']='C:\\Windows';if(getenv('KULTURHUS_LOCAL_DEMO')==='1')$environment['KULTURHUS_LOCAL_DEMO']='1';
   $process=proc_open([$runtime['python'],'-X','utf8','-s',dirname(__DIR__, 2).'/../tools/recognize-invoice.py',$dir],[0=>['file',$dir.'/request.json','r'],1=>['file',$dir.'/result.json','w'],2=>['file',$dir.'/error.log','w']],$pipes,dirname(__DIR__, 2),$environment,['bypass_shell'=>true]);if(!is_resource($process))throw new DomainException('Texterkennung konnte nicht gestartet werden.');$deadline=microtime(true)+95;
   do{$status=proc_get_status($process);if(!$status['running'])break;if(microtime(true)>$deadline){proc_terminate($process);throw new DomainException('Texterkennung dauerte zu lange. Bitte weniger Seiten verwenden.');}usleep(50000);}while(true);proc_close($process);$process=null;
   if($status['exitcode']!==0||!is_file($dir.'/result.json')||filesize($dir.'/result.json')>(($mode==='embedded_xml'||$mime==='application/pdf')?2900000:($mode==='preview'?2100000:600000)))throw new DomainException('Datei konnte nicht sicher erkannt werden. Bitte Original manuell prüfen.');$result=json_decode((string)file_get_contents($dir.'/result.json'),true);if(!is_array($result)||!in_array($result['state']??'',['ready','failed'],true))throw new DomainException('Texterkennung lieferte kein gültiges Ergebnis.');
   if($mode==='recognize'&&!empty($result['embedded'])){$xml=base64_decode((string)($result['xml_base64']??''),true);if($xml===false||strlen($xml)>2097152)throw new DomainException('Eingebettete Rechnungsdaten nicht sicher auswertbar.');return self::structured($xml,'embedded_xml');}
   return $result;
  }finally{if(is_resource($process)){proc_terminate($process);proc_close($process);}foreach(glob($dir.'/*')?:[] as $path)if(is_file($path))unlink($path);if(is_dir($dir))rmdir($dir);flock($lock,LOCK_UN);fclose($lock);}
 }
 private static function structured(string $xml,string $source):array
 {
  require_once __DIR__.'/EInvoiceInspection.php';
  if(strlen($xml)>10485760||EInvoiceInspection::inspect($xml)['state']!=='recognized')throw new DomainException('Keine sicher erkannte strukturierte XML-Rechnung.');
  $details=EInvoiceFields::details($xml);$warnings=is_array($details['warnings']??null)?$details['warnings']:[];
  if(array_filter($details['items']??[],static fn($item)=>!empty($item['ambiguous'])))$warnings[]='Mindestens eine Position enthält mehrdeutige Angaben. Bitte am Original prüfen.';
  if(!empty($details['items_truncated']))$warnings[]='Nicht alle Positionen werden angezeigt. Bitte vollständiges Original prüfen.';
  $warnings[]='Strukturierte Rechnungsdaten: Angaben am Original prüfen; noch keine formale Regelprüfung.';
  return array_replace($details,['state'=>'ready','method'=>'xml','source'=>$source,'warnings'=>array_values(array_unique($warnings))]);
 }
 /** Resolve only trusted configuration paths, relative to its private file, in CLI and PHP-FPM. */
 public static function runtime(string $path):array
 {
  $file=realpath($path);if($file===false||!is_file($file))throw new DomainException('Lokale Texterkennung ist noch nicht eingerichtet.');
  $runtime=json_decode((string)file_get_contents($file),true);if(!is_array($runtime)||empty($runtime['python']))throw new DomainException('Lokale Texterkennung ist nicht betriebsbereit.');
  if(array_key_exists('worker_limit',$runtime)&&!in_array($runtime['worker_limit'],[1,2],true))
   throw new DomainException('Lokale Texterkennung ist nicht betriebsbereit.');
  $resolve=static function($value,bool $directory=false)use($file):string{
   if(!is_string($value)||$value===''||str_contains($value,"\0"))throw new DomainException('Lokale Texterkennung ist nicht betriebsbereit.');
   $absolute=$value[0]==='/'||$value[0]==='\\'||preg_match('~^[A-Za-z]:[/\\\\]~D',$value);
   $resolved=realpath($absolute?$value:dirname($file).DIRECTORY_SEPARATOR.$value);
   if($resolved===false||($directory?!is_dir($resolved):!is_file($resolved)))throw new DomainException('Lokale Texterkennung ist nicht betriebsbereit.');return $resolved;
  };
  foreach(['python','tesseract','tesseract_loader'] as $key)if(isset($runtime[$key]))$runtime[$key]=$resolve($runtime[$key]);
  foreach(['tessdata','tesseract_library_path'] as $key)if(isset($runtime[$key]))$runtime[$key]=$resolve($runtime[$key],true);
  if(isset($runtime['sandbox_read_roots'])){if(!is_array($runtime['sandbox_read_roots']))throw new DomainException('Lokale Texterkennung ist nicht betriebsbereit.');$runtime['sandbox_read_roots']=array_map(static fn($value)=>$resolve($value,true),$runtime['sandbox_read_roots']);}
  if(isset($runtime['tesseract_loader'])!==isset($runtime['tesseract_library_path']))throw new DomainException('Lokale Texterkennung ist nicht vollständig eingerichtet.');
  return $runtime;
 }
}
