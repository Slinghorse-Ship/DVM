<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
final class InvoiceSupplierContacts
{
 public function __construct(private PDO $db,private string $actor){}
 public function create(array $data,string $key):array
 {
  $bank=self::bankFields($data);
  $company=(new Registry($this->db,$this->actor))->createOrganisationOnce($data,$key,function(){if(!(new Finance($this->db,$this->actor))->canWrite())throw new DomainException('Finanz-Bearbeitungsrecht erforderlich.');},function(array $created)use($bank){if($bank['iban']!==''||$bank['bic']!=='')$this->db->prepare('INSERT INTO supplier_bank_details VALUES(?,?,?,?,?,?)')->execute([$created['club_id'],$created['id'],$bank['iban'],$bank['bic'],$this->actor,gmdate('c')]);},array_filter($bank,static fn($v)=>$v!==''));
  return ['id'=>$company['id'],'name'=>$company['name'],'version'=>(int)$company['version'],'iban'=>$bank['iban'],'bic'=>$bank['bic']];
 }
 public static function bankFields(array $data):array
 {
  $out=[];foreach(['iban','bic'] as $field){if(isset($data[$field])&&!is_string($data[$field]))throw new DomainException('Bankangaben prüfen.');$out[$field]=$field==='iban'?($data[$field]??''):strtoupper(preg_replace('/\s+/u','',trim($data[$field]??'')));}
  $out['iban']=Iban::normalize($data['iban']??'');
  if($out['bic']!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$out['bic']))throw new DomainException('BIC prüfen.');
  return $out;
 }
 public function bank(string $contact):array
 {
  if(!(new Finance($this->db,$this->actor))->canRead())throw new DomainException('Finanz-Leserecht erforderlich.');
  $c=(new Registry($this->db,$this->actor))->contact($contact);if($c['kind']!=='organisation')throw new DomainException('Firmenkontakt erforderlich.');
  $q=$this->db->prepare('SELECT iban,bic FROM supplier_bank_details WHERE club_id=? AND contact_id=?');$q->execute([$c['club_id'],$contact]);return $q->fetch(PDO::FETCH_ASSOC)?:['iban'=>'','bic'=>''];
 }
 /** Update current supplier master data; original invoice snapshots are never rewritten. */
 public function saveBank(string $contact,int $version,array $data):int
 {
  return $this->writeBank($contact,$version,$data);
 }
 public function removeBank(string $contact,int $version):int
 {
  return $this->writeBank($contact,$version,null);
 }
 private function writeBank(string $contact,int $version,?array $data):int
 {
  $this->db->beginTransaction();
  try{
   $registry=new Registry($this->db,$this->actor);
   if(!(new Finance($this->db,$this->actor))->canWrite()||!$registry->canWrite())throw new DomainException('Zum Ändern der Lieferantenbankdaten sind Finanz- und Kontakt-Bearbeitungsrechte erforderlich.');
   $company=$registry->contact($contact);if($company['kind']!=='organisation')throw new DomainException('Bankdaten dieser Art gehören zu einem Firmenkontakt.');
   if((int)$company['version']!==$version)throw new DomainException('Der Firmenkontakt wurde inzwischen geändert. Bitte neu laden und Ihre Bankangaben vergleichen.');
   $bank=$data===null?null:self::bankFields($data);
   if($bank!==null&&$bank['iban']==='')throw new DomainException('Bitte eine IBAN eingeben. Zum Entfernen verwenden Sie „Bankverbindung entfernen“.');
   if($bank===null){$q=$this->db->prepare('DELETE FROM supplier_bank_details WHERE club_id=? AND contact_id=?');$q->execute([$company['club_id'],$contact]);if($q->rowCount()!==1)throw new DomainException('Für diesen Firmenkontakt sind keine Bankdaten hinterlegt.');}
   else{$q=$this->db->prepare('INSERT INTO supplier_bank_details(club_id,contact_id,iban,bic,actor_id,created_at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE iban=VALUES(iban),bic=VALUES(bic),actor_id=VALUES(actor_id),created_at=VALUES(created_at)');$q->execute([$company['club_id'],$contact,$bank['iban'],$bank['bic'],$this->actor,gmdate('c')]);}
   $q=$this->db->prepare("UPDATE contacts SET version=version+1 WHERE club_id=? AND id=? AND kind='organisation' AND archived_at IS NULL AND version=?");$q->execute([$company['club_id'],$contact,$version]);
   if($q->rowCount()!==1)throw new DomainException('Der Firmenkontakt wurde inzwischen geändert. Bitte neu laden und Ihre Bankangaben vergleichen.');
   $this->db->prepare('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)')->execute([$company['club_id'],$this->actor,$bank===null?'supplier.bank.removed':'supplier.bank.saved',$contact,$version+1,gmdate('c')]);
   $this->db->commit();return $version+1;
  }catch(\Throwable $error){$this->db->rollBack();throw $error;}
 }
 /** Only typography and spelling of the same legal suffix are equivalent.
  * Keep umlauts, numbers, word boundaries and different legal forms distinct. */
 private static function issuerKey(string $name):string
 {
  $key=mb_strtolower(trim(preg_replace('/[\p{Z}\s]+/u',' ',$name)),'UTF-8');
  $key=str_replace(['‐','‑','–'],'-',$key);
  $key=preg_replace('/ *& */u',' & ',$key);
  $key=preg_replace('/\bg\. *m\. *b\. *h\.?(?= |$)/u','gmbh',$key);
  $key=preg_replace('/\b(gmbh|ag|se|ug) (?:&|und) co\.?(?= (?:[\p{L}-]+ ){0,3}(?:kg|ohg|kgaa)$)/u','$1 & co',$key);
  return preg_replace('/\be\. *(k|v)\.?$/u','e.$1',$key);
 }

 /** A bounded, club-scoped search independent of the currently displayed page.
  * Never treat an incomplete result or a substring as a unique supplier. */
 public function issuerMatches(string $name):array
 {
  if(!$this->db->inTransaction())return Permissions::lockedRead($this->db,$this->actor,fn()=>$this->issuerMatches($name));
  $actor=Permissions::finance($this->db,$this->actor,true);
  [$visible,$args]=(new Registry($this->db,$this->actor))->contactVisibility();
  if(!mb_check_encoding($name,'UTF-8')||mb_strlen($name,'UTF-8')>200||preg_match('/[\x00-\x1f\x7f]/',$name))
   throw new DomainException('Firmennamen prüfen.');
  $key=self::issuerKey($name);
  if($key===''||!preg_match('/\p{L}/u',$key))throw new DomainException('Firmennamen prüfen.');
  // Use the indexed beginning of the name before any variable punctuation.
  $prefix=preg_split('/[^\p{L}\p{N}]/u',$key,2)[0];
  if($prefix==='gmbh')$prefix='g';
  $q=$this->db->prepare("SELECT c.id,c.name,c.version,LEFT(c.address,250) AS address FROM contacts c
    WHERE $visible AND c.kind='organisation' AND c.name LIKE ? ORDER BY c.name,c.id LIMIT 501");
  $q->execute([...$args,$prefix.'%']);
  $matches=[];$seen=0;
  while($row=$q->fetch(PDO::FETCH_ASSOC)){
   if(++$seen>500)throw new DomainException('Bitte die Firma in der Suche auswählen.');
   if(self::issuerKey($row['name'])===$key)$matches[]=$row;
  }
  $total=count($matches);
  $suppliers=$this->withBank($actor['club_id'],array_slice($matches,0,6));
  foreach($suppliers as $i=>$company)$suppliers[$i]['address']=$matches[$i]['address']??'';
  return ['issuer'=>$name,'suppliers'=>$suppliers,'total'=>$total,'page'=>1,'pages'=>max(1,(int)ceil($total/6)),'query'=>$name];
 }

 /** Complete six-row company search with an independently retained selected original. */
 public function page(array $input=[]):array
 {
  if(!(new Finance($this->db,$this->actor))->canWrite())throw new DomainException('Finanz-Bearbeitungsrecht erforderlich.');
  $page=(new Registry($this->db,$this->actor))->contactChoicePage(array_replace($input,['contact_kind'=>'organisation']));
  $club=Permissions::actor($this->db,$this->actor)['club_id'];
  $rows=$page['rows'];
  if($page['selected']!==null)$rows[]=$page['selected'];
  $rows=$this->withBank($club,$rows);
  if($page['selected']!==null)$page['selected']=array_pop($rows);
  $page['rows']=$rows;
  return $page;
 }
 public function options():array
 {
  if(!(new Finance($this->db,$this->actor))->canWrite())throw new DomainException('Finanz-Bearbeitungsrecht erforderlich.');
  $club=Permissions::actor($this->db,$this->actor)['club_id'];
  $companies=array_filter((new Registry($this->db,$this->actor))->contacts(),static fn(array $c):bool=>$c['kind']==='organisation');
  return $this->withBank($club,$companies);
 }
 private function withBank(string $club,array $companies):array
 {
  $banks=$out=[];
  foreach(array_chunk(array_unique(array_column($companies,'id')),500) as $ids){
   $marks=implode(',',array_fill(0,count($ids),'?'));
   $q=DocumentCatalog::query($this->db,"SELECT contact_id,iban,bic FROM supplier_bank_details WHERE club_id=? AND contact_id IN ($marks)",[$club,...$ids]);
   foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$banks[$row['contact_id']]=$row;
  }
  foreach($companies as $company){
   $bank=$banks[$company['id']]??[];
   $out[]=['id'=>$company['id'],'name'=>$company['name'],'version'=>(int)$company['version'],'iban'=>(string)($bank['iban']??''),'bic'=>(string)($bank['bic']??'')];
  }
  return $out;
 }
 public function checked(string $id,int $version):array
 {
  if(!(new Finance($this->db,$this->actor))->canWrite())throw new DomainException('Finanz-Bearbeitungsrecht erforderlich.');
  $c=(new Registry($this->db,$this->actor))->contact($id);
  if($c['kind']!=='organisation')throw new DomainException('Bitte einen Firmenkontakt auswählen.');
  if((int)$c['version']!==$version)throw new DomainException('Firmenkontakt inzwischen geändert. Bitte Firmenliste aktualisieren und erneut auswählen.');
  return $c;
 }
 public function link(string $entry,string $id,int $version):void
 {
  $c=$this->checked($id,$version);$e=(new Finance($this->db,$this->actor))->entry($entry);if($e['kind']!=='expense')throw new DomainException('Ausgabe erforderlich.');
  $this->db->prepare('INSERT INTO finance_supplier_contacts VALUES(?,?,?,?,?,?,?)')->execute([$e['club_id'],$entry,$id,$version,$c['name'],$this->actor,gmdate('c')]);
  $this->db->prepare('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)')->execute([$e['club_id'],$this->actor,'finance.supplier.linked',$entry,1,gmdate('c')]);
 }
 public function forEntry(string $id,bool $withBank=false):?array
 {
  $finance=new Finance($this->db,$this->actor);
  $e=$finance->entry($id);
  if($finance->emptyReceiptPanel($id,'supplier'))return null;
  // The invoice retains its original supplier name even without profile access.
  // Join bank details only through a readable, active organisation.
  try{[$visible,$args]=(new Registry($this->db,$this->actor))->contactVisibility();}
  catch(DomainException){$visible='FALSE';$args=[];}
  $fields=$withBank?',b.iban AS _iban,b.bic AS _bic':'';
  $bank=$withBank?'LEFT JOIN supplier_bank_details b ON b.club_id=c.club_id AND b.contact_id=c.id':'';
  $q=$this->db->prepare("SELECT s.*,c.id IS NOT NULL AS can_open $fields
    FROM finance_supplier_contacts s
    LEFT JOIN contacts c ON c.club_id=s.club_id AND c.id=s.contact_id AND c.kind='organisation' AND $visible
    $bank WHERE s.club_id=? AND s.entry_id=?");
  $q->execute([...$args,$e['club_id'],$id]);
  $r=$q->fetch(PDO::FETCH_ASSOC);
  if(!$r)return null;
  $r['can_open']=(bool)$r['can_open'];
  if($withBank){
   if($r['can_open'])$r['bank']=['iban'=>$r['_iban']??'','bic'=>$r['_bic']??''];
   unset($r['_iban'],$r['_bic']);
  }
  return $r;
 }
}
