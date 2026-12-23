<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
use Kulturhus\Verein\Infrastructure\Database\Transactions;
require_once __DIR__.'/DocumentCheckCreations.php';
final class DocumentChecks
{
 use DocumentCheckCreations;
 public const CATEGORIES=['hygiene'=>'Hygiene / Belehrung','alcohol'=>'Ausschank / Gaststättenanzeige','first_aid'=>'Erste-Hilfe-Ausbildung','kit'=>'Erste-Hilfe-Tasche / Material','liability'=>'Vereinshaftpflicht','event_insurance'=>'Veranstaltungsversicherung','insurance'=>'Weitere Versicherung','permit'=>'Weitere Genehmigung','other'=>'Sonstiger Nachweis'];
 public function __construct(private PDO $db,private string $actor,private Registry $registry){}
 public static function defaults():array{return ['id'=>'','version'=>0,'title'=>'','category'=>'other','document_id'=>'','contact_id'=>'','event_id'=>'','responsible'=>'','valid_until'=>'','review_on'=>'','reminder_days'=>30,'notes'=>'','state'=>'active'];}
 private function authority():array{return BoardAccess::require($this->db,$this->actor);}
 public function actor():array{return $this->authority();}
 public function get(string $id,bool $lock=false):array{$a=$this->authority();$r=DocumentCatalog::query($this->db,'SELECT * FROM document_checks WHERE club_id=? AND id=?'.($lock&&$this->db->inTransaction()?' FOR UPDATE':''),[$a['club_id'],$id])->fetch();if(!$r)throw new DomainException('Nachweis nicht verfügbar.');return $r;}
 public static function status(array $r,string $today,bool $available):array
 {
  if($r['state']==='archived')return ['key'=>'archived','label'=>'Archiviert','due'=>'','alert'=>false];
  $dates=array_values(array_filter([$r['valid_until'],$r['review_on']]));sort($dates);$due=$dates[0]??'';
  if($r['valid_until']!==''&&$r['valid_until']<$today)return ['key'=>'expired','label'=>'Abgelaufen','due'=>$due,'alert'=>true];
  if(!$available)return ['key'=>'missing','label'=>'Nachweis fehlt / nicht verfügbar','due'=>$due,'alert'=>true];
  if($r['review_on']!==''&&$r['review_on']<=$today)return ['key'=>'review','label'=>'Prüfung fällig','due'=>$due,'alert'=>true];
  if($due==='')return ['key'=>'undated','label'=>'Ohne Frist – Prüftermin festlegen','due'=>'','alert'=>true];
  if($due<=(new \DateTimeImmutable($today))->modify('+'.(int)$r['reminder_days'].' days')->format('Y-m-d'))return ['key'=>'soon','label'=>'Bald fällig','due'=>$due,'alert'=>true];
  return ['key'=>'valid','label'=>'Nachweis vorhanden / aktuell','due'=>$due,'alert'=>false];
 }
 public function listing(bool $archived=false):array
 {
  return $this->readSelection(['state'=>$archived?'archived':'active'],1,0)['rows'];
 }

 private const METADATA='club_id,id,version,title,category,document_id,contact_id,event_id,responsible,valid_until,review_on,reminder_days,state,updated_at';

 /** A zero size requests the complete original listing. Dashboard and page reads
  * first probe one small batch so an empty club needs no extra queries. */
 private function readSelection(array $filter,int $page,int $size):array
 {
  if(!$this->db->inTransaction()){
   return Transactions::read($this->db,fn():array=>$this->readSelection($filter,$page,$size));
  }
  $club=$this->authority()['club_id'];
  $today=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
  $columns=$size?self::METADATA:'*';
  $rows=DocumentCatalog::query($this->db,"SELECT $columns FROM document_checks WHERE club_id=? AND state=?".($size?' LIMIT 26':''),[$club,$filter['state']])->fetchAll(PDO::FETCH_ASSOC);
  if($size&&count($rows)>25){
   $result=$this->largePage($club,$today,$filter,$page,$size);
  }else{
   $available=$this->available(array_column($rows,'document_id'));
   self::decorate($rows,$today,$available);
   usort($rows,static fn(array $a,array $b):int=>
    [!$a['status']['alert'],$a['status']['due']?:'9999']<=>[!$b['status']['alert'],$b['status']['due']?:'9999']
    ?:strcmp($a['title'],$b['title'])?:strcmp($a['id'],$b['id']));
   $result=['rows'=>$rows];
   if($size){
    $all=count($rows);$needle=trim($filter['q']);
    $rows=array_values(array_filter($rows,static fn(array $row):bool=>($filter['attention']!=='due'||$row['status']['alert'])
     &&($filter['check_category']===''||$row['category']===$filter['check_category'])
     &&($needle===''||mb_stripos($row['title'].' '.$row['responsible'],$needle,0,'UTF-8')!==false)));
    $result=Pagination::slice($rows,$page,$size)+['all_total'=>$all];
   }
  }
  return $result;
 }

 private function available(array $ids):array
 {
  $ids=array_filter($ids,static fn(string $id):bool=>$id!=='');
  return $ids?(new Documents($this->db,$this->actor))->availableCheckDocuments($ids):[];
 }

 private static function decorate(array &$rows,string $today,array $available):void
 {
  foreach($rows as &$row){
   $row['document_available']=isset($available[$row['document_id']]);
   $row['status']=self::status($row,$today,$row['document_available']);
  }
 }

 /** Resolve only distinct linked originals, then count and sort before returning
  * metadata. Keep archive, unavailable evidence and reminder rules aligned with status(). */
 private function largePage(string $club,string $today,array $filter,int $page,int $size):array
 {
  $where=' FROM document_checks WHERE club_id=? AND state=?';
  $args=[$club,$filter['state']];
  $groups=DocumentCatalog::query($this->db,'SELECT BINARY document_id AS doc,COUNT(*) AS n'.$where.' GROUP BY BINARY document_id',$args)->fetchAll(PDO::FETCH_KEY_PAIR);
  $all=array_sum($groups);
  $available=$this->available(array_map('strval',array_keys($groups)));
  unset($groups);
  $due="CASE WHEN valid_until='' THEN review_on WHEN review_on='' THEN valid_until ELSE LEAST(valid_until,review_on) END";
  // With no visible evidence, every active check needs attention.
  $alert='1';
  if($filter['state']==='archived'){
   $alert='0';$due="''";
  }elseif($available){
   // Both dates use the Berlin calendar. A missing date pair or a missing
   // document is an alert even when the reminder window has not started.
   $alert="(BINARY document_id NOT IN (SELECT BINARY j.id FROM JSON_TABLE(?, '$[*]' COLUMNS(id VARCHAR(128) PATH '$')) j)
      OR $due <= DATE_FORMAT(DATE_ADD(CAST(? AS DATE),INTERVAL reminder_days DAY),'%Y-%m-%d'))";
   array_unshift($args,json_encode(array_map('strval',array_keys($available)),JSON_THROW_ON_ERROR),$today);
  }
  if($filter['check_category']!==''){
   $where.=' AND BINARY category=?';$args[]=$filter['check_category'];
  }
  $needle=trim($filter['q']);
  if($needle!==''){
   $where.=" AND INSTR(BINARY LOWER(CONCAT(title,' ',responsible)),BINARY LOWER(?))>0";$args[]=$needle;
  }
  $matches=' FROM (SELECT id,title,'.$due.' AS due,'.$alert.' AS attention'.$where.') matches_for_club';
  if($filter['attention']==='due')$matches.=' WHERE attention=1';
  // The counted window contains only keys and sort values. Fetch full metadata
  // for the selected rows only. A stale page beyond the last needs a recount.
  $order="attention DESC,COALESCE(NULLIF(due,''),'9999'),BINARY LEFT(title,150),BINARY SUBSTRING(title,151),BINARY id";
  $filtered=$needle!==''||$filter['check_category']!==''||$filter['attention']!=='';
  $window=Pagination::window($all,$page,$size);
  $fields='c.'.str_replace(',',',c.',self::METADATA);
  $count=$filtered?'COUNT(*) OVER()':(string)$all;
  $fetch=function(int $offset)use($fields,$count,$order,$matches,$size,$args,$club,$filter):array{
   $sql="SELECT $fields,p.hits FROM (
      SELECT id,$count AS hits,ROW_NUMBER() OVER(ORDER BY $order) AS ord
      $matches ORDER BY ord LIMIT $size OFFSET $offset
     ) p JOIN document_checks c ON c.club_id=? AND c.id=p.id AND c.state=? ORDER BY p.ord";
   return DocumentCatalog::query($this->db,$sql,[...$args,$club,$filter['state']])->fetchAll(PDO::FETCH_ASSOC);
  };
  $rows=$fetch($window['offset']);
  if($filtered){
   $total=(int)($rows[0]['hits']??0);
   if(!$rows&&$window['offset']){
    $total=(int)DocumentCatalog::query($this->db,'SELECT COUNT(*)'.$matches,$args)->fetchColumn();
    $window=Pagination::window($total,$page,$size);
    if($total)$rows=$fetch($window['offset']);
   }else $window=Pagination::window($total,$page,$size);
  }
  foreach($rows as &$row)unset($row['hits']);
  unset($row);
  self::decorate($rows,$today,$available);
  unset($window['offset']);
  return ['rows'=>$rows]+$window+['all_total'=>$all];
 }
 public static function pageNumber(mixed $number):int
 {
  if((!is_string($number)&&!is_int($number))||!preg_match('/\A[1-9][0-9]{0,8}\z/D',(string)$number))throw new DomainException('Gültige Nachweisseite angeben.');return (int)$number;
 }
 /** Counted original metadata; private notes and document bodies never enter the list. */
 public function page(array $input=[]):array
 {
  $this->authority();$page=self::pageNumber(array_key_exists('check_page',$input)?$input['check_page']:1);$values=[];
  foreach(['q'=>'','state'=>'active','attention'=>'','check_category'=>'']as$key=>$default){$value=array_key_exists($key,$input)?$input[$key]:$default;if(!is_string($value)||preg_match('//u',$value)!==1||mb_strlen($value,'UTF-8')>240||preg_match('/[\x00-\x1f\x7f]/',$value))throw new DomainException('Nachweissuche und Filter prüfen.');$values[$key]=$value;}
  if(!in_array($values['state'],['active','archived'],true)||!in_array($values['attention'],['','due'],true)||($values['check_category']!==''&&!isset(self::CATEGORIES[$values['check_category']])))throw new DomainException('Nachweissuche und Filter prüfen.');
  return $this->readSelection($values,$page,25)+['filters'=>$values];
 }
 public function summary():array
 {
  $result=$this->readSelection(['state'=>'active','attention'=>'due','q'=>'','check_category'=>''],1,8);
  return ['rows'=>$result['rows'],'open'=>$result['total'],'total'=>$result['all_total']];
 }
 public function saveWithUpload(string $id,int $version,array $data,string $name,string $bytes,string $key):string
 {
  $a=$this->authority();$saved='';
  $doc=(new Documents($this->db,$this->actor))->upload($name,$bytes,['title'=>$data['title']??$name,'kind'=>'other','scope'=>!empty($data['contact_id'])?'members':'orga','document_date'=>date('Y-m-d'),'notes'=>'Nachweis: '.($data['category']??'other'),'links'=>[]],$key,function(string $doc)use($id,$version,$data,&$saved){$saved=$this->save($id,$version,array_replace($data,['document_id'=>$doc]));});
  if($saved!=='')return $saved;
  if($id!=='')throw new DomainException('Nachweis inzwischen geändert. Bitte neu laden.',409);
  $saved=DocumentCatalog::query($this->db,'SELECT id FROM document_checks WHERE club_id=? AND document_id=?',[$a['club_id'],$doc])->fetchColumn();
  if(!$saved)throw new DomainException('Upload bereits vorhanden. Bitte Datei aus der Ablage auswählen.');return $saved;
 }
 public function save(string $id,int $version,array $data):string
 {
  $ownsTransaction=!$this->db->inTransaction();if($ownsTransaction)$this->db->beginTransaction();$this->db->exec('SAVEPOINT document_check_save');try{$a=$this->authority();$old=$id!==''?$this->get($id,true):self::defaults();if((int)$old['version']!==$version)throw new DomainException('Nachweis inzwischen geändert. Bitte neu laden.',409);$r=[];
   foreach(self::defaults() as $key=>$default){if(in_array($key,['id','version','reminder_days'],true))continue;$v=$data[$key]??$default;if(!is_string($v)||preg_match('//u',$v)!==1||mb_strlen($v,'UTF-8')>($key==='notes'?5000:300)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$v))throw new DomainException('Nachweisangaben prüfen.');$r[$key]=$version&&is_string($old[$key]??null)&&str_replace(["\r\n","\r"],"\n",$v)===str_replace(["\r\n","\r"],"\n",$old[$key])?$old[$key]:trim($v);}
   if($r['title']===''||!isset(self::CATEGORIES[$r['category']])||!in_array($r['state'],['active','archived'],true))throw new DomainException('Titel, Kategorie und Status prüfen.');
   foreach(['valid_until','review_on'] as $key)if($r[$key]!==''){$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$r[$key]);if(!$d||$d->format('Y-m-d')!==$r[$key])throw new DomainException('Gültiges Kalenderdatum angeben.');}
   $days=filter_var($data['reminder_days']??30,FILTER_VALIDATE_INT);if($days===false||$days<0||$days>365)throw new DomainException('Erinnerung zwischen 0 und 365 Tagen wählen.');$r['reminder_days']=$days;
   if($r['document_id']!==''&&$r['document_id']!==$old['document_id'])(new Documents($this->db,$this->actor))->document($r['document_id']);
   if($r['contact_id']!==''&&$r['contact_id']!==$old['contact_id'])$this->registry->contact($r['contact_id']);
   if($r['event_id']!==''&&$r['event_id']!==$old['event_id'])$this->registry->appointment($r['event_id']);
   $id=$id!==''?$id:bin2hex(random_bytes(16));$r['version']=$version+1;$r['updated_at']=gmdate('c');
   if($version){$sets=implode(',',array_map(fn($k)=>$k.'=?',array_keys($r)));if(DocumentCatalog::query($this->db,'UPDATE document_checks SET '.$sets.' WHERE club_id=? AND id=? AND version=?',[...array_values($r),$a['club_id'],$id,$version])->rowCount()!==1)throw new DomainException('Nachweis inzwischen geändert. Bitte neu laden.',409);}
   else DocumentCatalog::query($this->db,'INSERT INTO document_checks(club_id,id,'.implode(',',array_keys($r)).') VALUES('.implode(',',array_fill(0,count($r)+2,'?')).')',[$a['club_id'],$id,...array_values($r)]);
   DocumentCatalog::query($this->db,'INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],'document.check.saved',$id,$version+1,gmdate('c')]);$this->db->exec('RELEASE SAVEPOINT document_check_save');if($ownsTransaction)$this->db->commit();return $id;
  }catch(\Throwable $e){if($ownsTransaction){if($this->db->inTransaction())$this->db->rollBack();}elseif($this->db->inTransaction()){$this->db->exec('ROLLBACK TO SAVEPOINT document_check_save');$this->db->exec('RELEASE SAVEPOINT document_check_save');}throw $e;}
 }
}
