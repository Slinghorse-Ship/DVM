<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;
use PDO;
use PDOException;
use Throwable;

/** Versioned labels for complete recorded payments. Never changes money or approvals. */
final class PaymentTags
{
 public const TABLES=['finance_payment_tags','finance_payment_tag_states','finance_payment_tag_assignments','finance_payment_tag_events'];
 public const MAX_TAGS=200;
 public const MAX_SELECTION=20;
 public function __construct(private PDO$db,private string$actorId){}
 private function actor(bool$write=false):array{$a=Permissions::actor($this->db,$this->actorId);if(!in_array($a['finance_access'],$write?['write']:['read','write'],true))throw new DomainException('Finanzberechtigung für Zahlungstags erforderlich.',403);return$a;}
 public function available():bool
 {
  $this->actor();
  return $this->installed();
 }
 private function installed():bool
 {
  // Start with the four known names. An IN-list can scan the whole schema
  // on every panel, and trigger names alone can scan other databases.
  $q=$this->db->prepare('SELECT TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_STATEMENT
   FROM information_schema.TRIGGERS
   WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_SCHEMA=DATABASE()
     AND EVENT_OBJECT_TABLE=\'finance_payment_tag_events\' AND TRIGGER_NAME IN(?,?)
     AND (SELECT COUNT(*) FROM (SELECT ? AS n UNION ALL SELECT ? UNION ALL SELECT ? UNION ALL SELECT ?) candidate
          STRAIGHT_JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=candidate.n)=4
     AND (SELECT COALESCE(MAX(version),0) FROM schema_migrations)>=128');
  $q->execute(['payment_tag_event_immutable_delete','payment_tag_event_immutable_update',...self::TABLES]);
  $missing=['DELETE'=>true,'UPDATE'=>true];
  foreach($q as $guard){
   $event=$guard['EVENT_MANIPULATION'];
   if(!isset($missing[$event]) || $guard['ACTION_TIMING']!=='BEFORE'
    || $guard['EVENT_OBJECT_TABLE']!=='finance_payment_tag_events'
    || $guard['ACTION_STATEMENT']!=="BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment tag event originals are immutable'; END"
    || $guard['TRIGGER_NAME']!=='payment_tag_event_immutable_'.strtolower($event))return false;
   unset($missing[$event]);
  }
  return !$missing;
 }
 private function ready():void{if(!$this->available())throw new DomainException('Zahlungstags benötigen die vollständige Paketaktualisierung.',503);}
 private static function json(mixed$value):string{$sort=static function(mixed$item)use(&$sort):mixed{if(!is_array($item))return$item;if(!array_is_list($item))ksort($item,SORT_STRING);foreach($item as$key=>$child)$item[$key]=$sort($child);return$item;};return json_encode($sort($value),JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);}
 private static function text(string$value,int$max):void{if(!mb_check_encoding($value,'UTF-8')||str_contains($value,"\0")||$value===''||mb_strlen($value)>$max)throw new DomainException('Ursprüngliche Zahlungstag-Angaben prüfen.',422);}
 private static function key(string$key):void{if(!preg_match('/\A[a-f0-9]{32}\z/D',$key))throw new DomainException('Ursprüngliche Vorgangskennung prüfen. Zahlungstags bewusst neu öffnen.',422);}
 private static function name(string$raw):string{self::text($raw,80);$name=trim($raw);if($name===''||preg_match('/[\x00-\x1f\x7f]/u',$raw)||preg_match('/\A\s*\z/u',$name))throw new DomainException('Tagname vollständig und ohne Steuerzeichen angeben (höchstens 80 Zeichen).',422);return$name;}
 private function read(callable $fn):mixed
 {
  if($this->db->inTransaction())return $fn();
  $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  // A standalone inspection must not acquire the club writer lock.
  return Permissions::lockedRead($this->db,$this->actorId,$fn);
 }
 private function known(array$a,string$key,string$request):?array{$q=$this->db->prepare('SELECT * FROM finance_payment_tag_events WHERE club_id=? AND request_key=?');$q->execute([$a['club_id'],$key]);$row=$q->fetch();if(!$row)return null;if($row['actor_id']!==$a['id']||$row['request_sha256']!==hash('sha256',$request)||$row['request_json']!==$request)throw new DomainException('Vorgangskennung gehört zu anderen Zahlungstag-Angaben.',409);return$row;}
 private static function result(array$event,bool$replayed):array{return['replayed'=>$replayed,'event'=>$event,'first'=>json_decode($event['next_snapshot'],true,128,JSON_THROW_ON_ERROR)];}
 private function write(array $a,string $key,string $request,callable $fn,bool $creating=false):array
 {
  if($this->db->inTransaction())throw new DomainException('Zahlungstags benötigen einen eigenen Speichervorgang.',409);
  self::key($key);
  // Both entry points have just checked finance write access. Lock and recheck
  // the current principal after starting the transaction below.
  if(!$this->installed())throw new DomainException('Zahlungstags benötigen die vollständige Paketaktualisierung.',503);
  if($known=$this->known($a,$key,$request))return self::result($known,true);
  try{
   if($this->db instanceof MySqlDatabaseConnection){
    if($creating)$this->db->beginTagCreationTransaction();
    else $this->db->beginRowTransaction();
   }else $this->db->beginTransaction();
   $current=$this->actor(true);
   if($current['club_id']!==$a['club_id'])throw new DomainException('Vereinszugang nicht verfügbar.',403);
   $known=$this->known($current,$key,$request);
   $result=$known?self::result($known,true):$fn($current);
   $this->db->commit();
   return $result;
  }catch(Throwable $failure){
   if($this->db->inTransaction())$this->db->rollBack();
   $errno=$failure instanceof PDOException?(int)($failure->errorInfo[1]??0):0;
   // A concurrent identical request may have committed between lookup and lock.
   if($errno===1062 || ($failure instanceof DomainException && $failure->getCode()===409)){
    $current=$this->actor(true);
    if($current['club_id']===$a['club_id'] && ($known=$this->known($current,$key,$request)))return self::result($known,true);
   }
   if(in_array($errno,[1205,1213,3572],true))throw new DomainException('Zahlungstags werden gerade bearbeitet. Bitte erneut prüfen.',503,$failure);
   throw $failure;
  }
 }
 private function append(array$a,string$scope,string$object,int$version,mixed$before,mixed$after,string$key,string$request):array
 {
  $id=bin2hex(random_bytes(16));$at=gmdate('Y-m-d\TH:i:s\Z');$this->db->prepare('INSERT INTO finance_payment_tag_events(club_id,id,scope,object_id,source_version,result_version,actor_id,happened_at,request_key,request_json,request_sha256,previous_snapshot,next_snapshot) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$a['club_id'],$id,$scope,$object,$version,$version+1,$a['id'],$at,$key,$request,hash('sha256',$request),self::json($before),self::json($after)]);
  $this->db->prepare('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)')->execute([$a['club_id'],$a['id'],'finance.tags.'.$scope.'.saved',$object,$version+1,$at]);return$this->known($a,$key,$request)??throw new \RuntimeException('Gespeicherter Zahlungstag-Vorgang fehlt.');
 }
 public function catalogue():array{$a=$this->actor();if(!$this->available())return[];$q=$this->db->prepare('SELECT id,name,active,version FROM finance_payment_tags WHERE club_id=? ORDER BY name,id');$q->execute([$a['club_id']]);return$q->fetchAll();}
 public function tag(string$id):array{$a=$this->actor();$this->ready();self::text($id,32);$q=$this->db->prepare('SELECT id,name,active,version FROM finance_payment_tags WHERE club_id=? AND id=?');$q->execute([$a['club_id'],$id]);return$q->fetch()?:throw new DomainException('Zahlungstag nicht verfügbar.',404);}
 public function saveTag(?string$id,int$version,string$rawName,bool$active,string$key):array
 {
  $actor=$this->actor(true);
  if(($id===null&&$version!==0)||($id!==null&&$version<1))throw new DomainException('Ursprüngliche Tagfassung prüfen.',422);
  if($id!==null)self::text($id,32);
  $name=self::name($rawName);
  $request=self::json(['scope'=>'catalogue','id'=>$id,'version'=>$version,'name'=>$rawName,'active'=>$active]);
  return $this->write($actor,$key,$request,function(array $a)use($id,$version,$name,$active,$key,$request):array{
   $club=$a['club_id'];
   // Raw PDO has no scoped creation lock. Its exclusive club row conflicts
   // with the shared check on manager creates, including an empty catalogue.
   $rawCreate=$id===null && !($this->db instanceof MySqlDatabaseConnection);
   $q=$this->db->prepare('SELECT id FROM clubs WHERE id=?'.($rawCreate?' FOR UPDATE NOWAIT':' FOR SHARE NOWAIT'));
   $q->execute([$club]);
   if($q->fetchColumn()===false)throw new DomainException('Vereinszugang nicht verfügbar.',403);
   $before=null;
   $actual=$id??bin2hex(random_bytes(16));
   if($id===null){
    // The creation lock is acquired before the first snapshot. A raw caller
    // may already have a repeatable-read snapshot and needs a current read.
    $q=$this->db->prepare($rawCreate
     ?'SELECT id FROM finance_payment_tags WHERE club_id=? FOR SHARE NOWAIT'
     :'SELECT COUNT(*) FROM finance_payment_tags WHERE club_id=?');
    $q->execute([$club]);
    $count=$rawCreate?count($q->fetchAll(PDO::FETCH_COLUMN)):(int)$q->fetchColumn();
    if($count>=self::MAX_TAGS)throw new DomainException('Höchstens 200 Zahlungstags pro Verein verwenden.',422);
   }else{
    $q=$this->db->prepare('SELECT id,name,active,version FROM finance_payment_tags WHERE club_id=? AND id=? FOR UPDATE NOWAIT');
    $q->execute([$club,$id]);
    $before=$q->fetch();
    if(!$before)throw new DomainException('Zahlungstag nicht verfügbar.',404);
    if((int)$before['version']!==$version)throw new DomainException('Zahlungstag inzwischen geändert. Zuerst vergleichen.',409);
    if($before['name']===$name&&(bool)$before['active']===$active)throw new DomainException('Keine geänderten Zahlungstag-Angaben vorhanden.',422);
   }
   // The unique (club_id,name_key) index arbitrates concurrent renames and
   // creates. A separate name lookup would race the subsequent write.
   $nameKey=hash('sha256',mb_strtolower($name,'UTF-8'));
   try{
    if($id===null){
     $this->db->prepare('INSERT INTO finance_payment_tags(club_id,id,name,name_key,active,version) VALUES(?,?,?,?,?,1)')
      ->execute([$club,$actual,$name,$nameKey,(int)$active]);
    }else{
     $q=$this->db->prepare('UPDATE finance_payment_tags SET name=?,name_key=?,active=?,version=version+1 WHERE club_id=? AND id=? AND version=?');
     $q->execute([$name,$nameKey,(int)$active,$club,$id,$version]);
     if($q->rowCount()!==1)throw new DomainException('Zahlungstag inzwischen geändert. Zuerst vergleichen.',409);
    }
   }catch(PDOException $error){
    if((int)($error->errorInfo[1]??0)!==1062 || !str_contains($error->errorInfo[2]??'','payment_tag_name'))throw $error;
    throw new DomainException('Dieser Tagname ist bereits vorhanden. Vorhandenen Zahlungstag verwenden.',409,$error);
   }
   $next=['id'=>$actual,'name'=>$name,'active'=>(int)$active,'version'=>$version+1];
   return self::result($this->append($a,'catalogue',$actual,$version,$before,$next,$key,$request),false);
  },creating:$id===null);
 }
 private function source(array$a,string$id,bool$lock=false):array{self::text($id,128);$q=$this->db->prepare('SELECT * FROM finance_transactions WHERE club_id=? AND id=?'.($lock?' FOR UPDATE NOWAIT':''));$q->execute([$a['club_id'],$id]);return$q->fetch()?:throw new DomainException('Kontoumsatz nicht verfügbar.',404);}
 /** The source lock serializes changes to this selection. Read both the
  * retained and requested catalogue rows under the same ordered shared locks. */
 private function assignmentRows(string $club,string $source,array $choices):array
 {
  $q=$this->db->prepare('SELECT tag_id FROM finance_payment_tag_assignments
   WHERE club_id=? AND transaction_id=? ORDER BY tag_id FOR SHARE NOWAIT');
  $q->execute([$club,$source]);
  $existing=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
  $ids=array_keys($existing+$choices);
  if(!$ids)return [[],[]];
  sort($ids,SORT_STRING);
  $marks=implode(',',array_fill(0,count($ids),'?'));
  $q=$this->db->prepare('SELECT id,name,active,version FROM finance_payment_tags FORCE INDEX (PRIMARY)
   WHERE club_id=? AND id IN ('.$marks.') ORDER BY name,id FOR SHARE NOWAIT');
  $q->execute([$club,...$ids]);
  $rows=array_column($q->fetchAll(),null,'id');
  $old=array_values(array_intersect_key($rows,$existing));
  if(count($old)!==count($existing))throw new DomainException('Zahlungstag nicht verfügbar.',404);
  $next=[];
  foreach($choices as $tag=>$tagVersion){
   $row=$rows[$tag]??throw new DomainException('Gewählter Zahlungstag nicht verfügbar.',404);
   if((int)$row['version']!==$tagVersion)throw new DomainException('Gewählter Zahlungstag inzwischen geändert. Zuerst vergleichen.',409);
   if(!(int)$row['active']&&!isset($existing[$tag]))throw new DomainException('Inaktive Zahlungstags können nicht neu zugeordnet werden.',422);
   $next[]=$row;
  }
  return [$old,$next];
 }
 public function state(string $id):array
 {
  return $this->read(fn()=>$this->readState($this->actor(),$id));
 }
 /** Resolve a reversal, its labels and its history in one consistent read. */
 public function panel(string $id):array
 {
  return $this->read(function()use($id):array{
   $a=$this->actor();
   $state=$this->readState($a,$id);
   $state['history']=$state['available']?$this->events($a,'transaction',$state['transaction_id']):[];
   return $state;
  });
 }
 private ?\WeakMap $pageStates=null;
 private function readState(array $a,string $id):array
 {
  $page=Permissions::verifiedPage($this->db,$this->actorId)?$this->db->pageRead():null;
  $cached=$page?($this->pageStates[$page]??null):null;
  if($cached && $cached['source']['id']===$id && $cached['source']['club_id']===$a['club_id'])return $cached;
  $source=$this->source($a,$id);
  $inherited=$source['source']==='reversal'&&$source['reversal_of']!==null;
  $origin=$inherited?$this->source($a,$source['reversal_of']):$source;
  $state=['available'=>$this->available(),'source'=>$source,'transaction_id'=>$origin['id'],'inherited'=>$inherited];
  if(!$state['available'])return $state+['version'=>0,'tags'=>[],'catalogue'=>[]];
  // The selection and its version must come from one statement even for an
  // inherited tag on a READ COMMITTED page. Keep the version with no tags.
  $state+=['version'=>0,'tags'=>[],'catalogue'=>[]];
  $q=$this->db->prepare('SELECT s.version AS selection_version,t.id,t.name,t.active,t.version,x.tag_id AS chosen
    FROM finance_transactions m
    LEFT JOIN finance_payment_tag_states s ON s.club_id=m.club_id AND s.transaction_id=m.id
    LEFT JOIN finance_payment_tags t ON t.club_id=m.club_id
    LEFT JOIN finance_payment_tag_assignments x
      ON x.club_id=m.club_id AND x.transaction_id=m.id AND x.tag_id=t.id
    WHERE m.club_id=? AND m.id=? ORDER BY t.name,t.id');
  $q->execute([$a['club_id'],$origin['id']]);
  foreach($q as $tag){
   $state['version']=(int)$tag['selection_version'];
   if($tag['id']===null)continue;
   $chosen=$tag['chosen']!==null;
   unset($tag['chosen'],$tag['selection_version']);
   $state['catalogue'][]=$tag;
   if($chosen)$state['tags'][]=$tag;
  }
  if($page){
   $this->pageStates??=new \WeakMap();
   $this->pageStates[$page]=$state;
  }
  return $state;
 }
 public function assign(string$id,int$version,array$choices,string$key):array
 {
  $actor=$this->actor(true);self::text($id,128);if($version<0||count($choices)>self::MAX_SELECTION)throw new DomainException('Ursprüngliche Zahlungstag-Auswahl prüfen.',422);
  foreach($choices as$tag=>$tagVersion)if(!is_string($tag)||!preg_match('/\A[a-f0-9]{32}\z/D',$tag)||!is_int($tagVersion)||$tagVersion<1)throw new DomainException('Ursprüngliche Zahlungstag-Auswahl prüfen.',422);ksort($choices,SORT_STRING);$request=self::json(['scope'=>'transaction','id'=>$id,'version'=>$version,'choices'=>$choices]);
  return$this->write($actor,$key,$request,function(array$a)use($id,$version,$choices,$key,$request):array{
   $source=$this->source($a,$id,true);if($source['source']==='reversal'&&$source['reversal_of']!==null)throw new DomainException('Tags an der ursprünglichen Zahlung bearbeiten. Die Gegenbuchung übernimmt diese Auswahl.',422);
   // The transaction row above also guards the first insertion. Lock an
   // existing selection explicitly before writing so contention fails promptly.
   $q=$this->db->prepare('SELECT version FROM finance_payment_tag_states
    WHERE club_id=? AND transaction_id=? FOR UPDATE NOWAIT');
   $q->execute([$a['club_id'],$id]);
   $current=$q->fetchColumn();
   if((int)$current!==$version)throw new DomainException('Zahlungstags inzwischen geändert. Zuerst vergleichen.',409);
   if($current===false){
    $this->db->prepare('INSERT INTO finance_payment_tag_states(club_id,transaction_id,version) VALUES(?,?,0)')
     ->execute([$a['club_id'],$id]);
   }
   [$old,$next]=$this->assignmentRows($a['club_id'],$id,$choices);
   $oldIds=array_column($old,'id');
   $newIds=array_keys($choices);$compare=$oldIds;sort($compare,SORT_STRING);if($compare===$newIds)throw new DomainException('Keine geänderte Zahlungstag-Auswahl vorhanden.',422);
   usort($next,static fn(array$x,array$y):int=>[$x['name'],$x['id']]<=>[$y['name'],$y['id']]);$before=['transaction_id'=>$id,'version'=>$version,'tags'=>$old];$after=['transaction_id'=>$id,'version'=>$version+1,'tags'=>$next];
   $removed=array_values(array_diff($oldIds,$newIds));
   if($removed){
    $marks=implode(',',array_fill(0,count($removed),'?'));
    $q=$this->db->prepare('DELETE FROM finance_payment_tag_assignments
     WHERE club_id=? AND transaction_id=? AND tag_id IN ('.$marks.')');
    $q->execute([$a['club_id'],$id,...$removed]);
    if($q->rowCount()!==count($removed))throw new DomainException('Zahlungstags inzwischen geändert. Zuerst vergleichen.',409);
   }
   $added=array_diff($newIds,$oldIds);
   if($added){
    $values=implode(',',array_fill(0,count($added),'(?,?,?)'));
    $args=[];
    foreach($added as $tag)array_push($args,$a['club_id'],$id,$tag);
    $this->db->prepare('INSERT INTO finance_payment_tag_assignments(club_id,transaction_id,tag_id) VALUES '.$values)->execute($args);
   }
   $q=$this->db->prepare('UPDATE finance_payment_tag_states SET version=version+1 WHERE club_id=? AND transaction_id=? AND version=?');
   $q->execute([$a['club_id'],$id,$version]);
   if($q->rowCount()!==1)throw new DomainException('Zahlungstags inzwischen geändert. Zuerst vergleichen.',409);
   return self::result($this->append($a,'transaction',$id,$version,$before,$after,$key,$request),false);
  });
 }
 /** A revision cursor keeps older pages stable as new changes arrive.
  * The immutable originals remain available through history() and receipt(). */
 public function historyPage(string $scope,string $id,?string $until=null):array
 {
  return $this->read(function()use($scope,$id,$until):array{
   $actor=$this->actor();
   if($scope==='transaction'){
    $state=$this->readState($actor,$id);
    if(!$state['available'])throw new DomainException('Zahlungstags benötigen die vollständige Paketaktualisierung.',503);
    $object=$state['transaction_id'];
    $latest=$state['version'];
   }elseif($scope==='catalogue'){
    $tag=$this->tag($id);
    $object=$tag['id'];
    $latest=(int)$tag['version'];
   }else throw new DomainException('Zahlungstag-Verlauf prüfen.',422);
   if($until!==null && (!preg_match('/\A[1-9][0-9]{0,9}\z/D',$until) || (int)$until>$latest))
    throw new DomainException('Zahlungstag-Verlauf prüfen.',422);
   $top=$until===null?$latest:(int)$until;
   $rows=[];
   if($top>0){
    $q=$this->db->prepare('SELECT happened_at,actor_id,source_version,result_version,previous_snapshot,next_snapshot
     FROM finance_payment_tag_events WHERE club_id=? AND scope=? AND object_id=? AND result_version<=?
     ORDER BY result_version DESC LIMIT 10');
    $q->execute([$actor['club_id'],$scope,$object,$top]);
    $rows=$q->fetchAll();
   }
   return ['rows'=>$rows,'older'=>$rows?(int)end($rows)['source_version']:0,
     'newer'=>$top<$latest?min($latest,$top+10):0];
  });
 }
 public function history(string$scope,string$id):array{$a=$this->actor();$this->ready();if($scope==='transaction')$id=$this->state($id)['transaction_id'];elseif($scope==='catalogue')$this->tag($id);else throw new DomainException('Zahlungstag-Verlauf prüfen.',422);return $this->events($a,$scope,$id);}
 private function events(array $a,string $scope,string $id):array{$q=$this->db->prepare('SELECT * FROM finance_payment_tag_events WHERE club_id=? AND scope=? AND object_id=? ORDER BY result_version DESC');$q->execute([$a['club_id'],$scope,$id]);return$q->fetchAll();}
 public function receipt(string$id,string$transaction):array{$a=$this->actor();$state=$this->state($transaction);self::key($id);$q=$this->db->prepare('SELECT * FROM finance_payment_tag_events WHERE club_id=? AND id=?');$q->execute([$a['club_id'],$id]);$row=$q->fetch();if(!$row||($row['scope']==='transaction'&&$row['object_id']!==$state['transaction_id']))throw new DomainException('Zahlungstag-Verlauf nicht verfügbar.',404);return$row;}
}
