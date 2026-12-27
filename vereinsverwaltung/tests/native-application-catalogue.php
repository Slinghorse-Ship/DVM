<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\TestSupport;use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Database,MembershipApplications,MembershipApplicationCatalogue,Registry};
$db=TestSupport::db();Kulturhus\Native\Installer\SchemaRegistry::install($db);$n=0;
$check=static function(bool$ok,string$label)use(&$n){if(!$ok)throw new RuntimeException($label);$n++;echo'PASS '.$label."\n";};
$deny=static function(callable$f,string$label)use($check){try{$f();}catch(DomainException){$check(true,$label);return;}throw new RuntimeException($label);};
Db::run($db,"INSERT INTO clubs VALUES('own-catalog-a','Own admission A'),('own-catalog-b','Own admission B')");
foreach(['own-price-admin'=>'own-catalog-a','own-price-other'=>'own-catalog-b']as$actor=>$club)Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,?,'members',1)",[$actor,$club]);
Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES('own-admission-reader','own-catalog-a','members',0),('own-admission-board','own-catalog-a','member',0)");
Db::run($db,"INSERT INTO admission_board(club_id,actor_id,office,enabled,version) VALUES('own-catalog-a','own-admission-board','Kassenwart',1,1)");
Database::ensureContributionRates($db);$intake=new MembershipApplications($db,'own-catalog-a','own-price-admin');$config=$intake->settings()['config'];$config['enabled']=true;$config['notice_text']='Own original admission consent ä🙂';$intake->saveSettings($config,0);
$answers=['first_name'=>'Own catalogue applicant','last_name'=>'Original','birthday'=>'1990-01-02','email'=>'own-catalogue@example.invalid','address'=>'Own original admission address','membership_type'=>'single','annual_fee_cents'=>4800,'payment'=>'invoice','source'=>'online','family_members'=>'','family_reference'=>''];
for($i=0;$i<503;$i++){$id=hash('md5','own-catalogue-'.$i);$data=array_replace($answers,['last_name'=>sprintf('%04d',$i),'email'=>'person-'.$i.'@example.invalid']);if($i===501)$data['first_name']='Own catalogue applicant %_! ä🙂';Db::run($db,"INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at) VALUES(?,'own-catalog-a',?,'pending',?,?,?,1,'2026-10-14T01:00:00Z')",[$id,hash('md5','own-request-'.$i),json_encode($data,JSON_THROW_ON_ERROR),json_encode($config,JSON_THROW_ON_ERROR),json_encode(['title'=>$config['notice_title'],'text'=>$config['notice_text'],'accepted'=>true,'at'=>'2026-10-14T01:00:00Z'],JSON_THROW_ON_ERROR)]);}
$foreign=hash('md5','own-foreign-admission');Db::run($db,"INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at) VALUES(?,'own-catalog-b',?,'pending',?,'{}','{}',1,'2026-10-14T01:00:00Z')",[$foreign,$foreign,json_encode(array_replace($answers,['first_name'=>'Own foreign private admission']),JSON_THROW_ON_ERROR)]);
$catalogue=new MembershipApplicationCatalogue($db,'own-price-admin');$first=$catalogue->page();$check($first['total']===503&&count($first['rows'])===6&&$first['pages']===84,'actual more-than-five-hundred pending originals have exact count and six visible summaries');
$ids=[];for($page=1;$page<=$first['pages'];$page++)array_push($ids,...array_column($catalogue->page(['applications_page'=>(string)$page])['rows'],'id'));
$check(count($ids)===503&&count(array_unique($ids))===503&&count($catalogue->page(['applications_page'=>'84'])['rows'])===5,'all five-hundred-three exact originals remain reachable once across eighty-four short pages');
$check($ids===Db::run($db,"SELECT id FROM membership_applications WHERE club_id='own-catalog-a' AND status='pending' ORDER BY submitted_at DESC,id DESC")->fetchAll(PDO::FETCH_COLUMN),'equal-time direct pages preserve actual original time and identifier order');
$check($catalogue->page(['applications_page'=>'999999'])['page']===84,'out-of-range valid page safely opens last current short page');
$check($catalogue->page(['applications_q'=>'%_!'])['total']===1&&$catalogue->page(['applications_q'=>'ä🙂'])['total']===1,'human search treats wildcard-like text literally and retains original Unicode');
$check($catalogue->page(['applications_q'=>'Own catalogue applicant 0502'])['total']===1&&$catalogue->page(['applications_q'=>'PERSON-502@EXAMPLE.INVALID'])['total']===1,'actual full human name and case-independent email find an original beyond five hundred');
$check($catalogue->page(['applications_q'=>'no matching admission'])['total']===0&&$catalogue->page(['applications_q'=>'no matching admission'])['pages']===1,'empty search retains counted first page and no fabricated row');
$selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$start=$selects();
$catalogue->page();
$listQueries=$selects()-$start;
$start=$selects();
$lastSearch=$catalogue->page(['applications_q'=>'Own catalogue applicant','applications_page'=>'999999']);
$check($selects()-$start===$listQueries-1,'search obtains the exact total and visible results in one statement');
$check($lastSearch['page']===84&&$lastSearch['total']===503&&$lastSearch['pages']===84
    &&array_column($lastSearch['rows'],'id')===array_slice($ids,-5),
    'one search preserves the last partial page and stable order even beyond the final page');
$emptySearch=$catalogue->page(['status'=>'','applications_q'=>'no matching admission','applications_page'=>'500']);
$check($emptySearch['rows']===[]&&$emptySearch['delivery']===[]&&$emptySearch['total']===0
    &&$emptySearch['page']===1&&$emptySearch['pages']===1,'empty mixed search has one empty page');
$check(array_keys($first['rows'][0])===['id','status','submitted_at','version','first_name','last_name','email'],'bounded list returns only summary metadata without original consent or complete answer payload');
$check((new MembershipApplicationCatalogue($db,'own-admission-board'))->page()['total']===503,'actual personally assigned board office can read its own short application catalogue');
Db::run($db,"UPDATE admission_board SET enabled=0 WHERE actor_id='own-admission-board'");$deny(fn()=>(new MembershipApplicationCatalogue($db,'own-admission-board'))->page(),'removed current personal board office immediately loses private catalogue access');Db::run($db,"UPDATE admission_board SET enabled=1 WHERE actor_id='own-admission-board'");
$deny(fn()=>(new MembershipApplicationCatalogue($db,'own-admission-reader'))->page(),'general members role cannot read private board applications');
$other=new MembershipApplicationCatalogue($db,'own-price-other');$check($other->page()['total']===1&&$other->page()['rows'][0]['id']===$foreign,'foreign authenticated board sees only its own exact private application');
$deny(fn()=>(new MembershipApplications($db,'own-catalog-b','own-price-other'))->application($ids[0]),'direct selected foreign application cannot bypass original reviewer ownership');
foreach([['status'=>[]],['status'=>'other'],['applications_page'=>'0'],['applications_page'=>'1000000'],['applications_page'=>[]],['applications_q'=>[]],['applications_q'=>"\0"],['applications_q'=>str_repeat('ä',151)]]as$bad)$deny(fn()=>$catalogue->page($bad),'invalid catalogue controls cannot expand current private scope');
$all=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$before=ownOriginalDatabaseHash($db,$all);foreach(['pending','accepted','rejected','']as$status)$catalogue->page(['status'=>$status]);$check(ownOriginalDatabaseHash($db,$all)===$before,'all own/foreign catalogue reads and status selections preserve every complete earlier database row');
$make=static function(string$name)use($intake,$answers){return$intake->submit(array_replace(array_intersect_key($answers,MembershipApplications::FIELDS),['first_name'=>$name]),bin2hex(random_bytes(16)),1,true,true,false,false,false);};
$accepted=$make('Own completed original');$intake->review($accepted,1,'accepted','Original documented board decision','OWN-ADM-1','2026-10-14','',true,'2026-10-14','single');
$rejected=$make('Own rejected original');$intake->review($rejected,1,'rejected','Original rejected board decision','','','',true,'2026-10-14','');
$check($catalogue->page(['status'=>'accepted'])['total']===1&&$catalogue->page(['status'=>'rejected'])['total']===1&&$catalogue->page(['status'=>''])['total']===505,'actual original acceptance and refusal remain separately discoverable with correct overall count');
$completed=$catalogue->page(['status'=>'accepted']);
$delivery=Db::run($db,"SELECT w.welcome_status,w.invoice_status,i.state AS invoice_state FROM membership_welcome w
    LEFT JOIN contribution_invoices i ON i.club_id=w.club_id AND i.entry_id=w.entry_id
    WHERE w.club_id=? AND w.application_id=?",['own-catalog-a',$accepted])->fetch(PDO::FETCH_ASSOC);
$check($delivery&&$completed['delivery']===[$accepted=>$delivery]&&$first['delivery']===[]
    &&$catalogue->page(['status'=>'rejected'])['delivery']===[]
    &&(new MembershipApplicationCatalogue($db,'own-price-other'))->page(['status'=>''])['delivery']===[],
    'only visible own accepted applications carry the three delivery labels, without payment or mail data');
$focused=$catalogue->page(['status'=>'','applications_q'=>'Own completed original','applications_page'=>5]);
$check($focused['delivery']===$completed['delivery']&&$focused['rows']===$completed['rows']
    &&$focused['page']===1&&$focused['total']===1,'mixed search keeps only matching original summaries and their delivery state');
if(getenv('DVM_APPLICATION_CATALOGUE_BROWSER')==='1'){
 $a=$make('Own actual browser applicant A');$b=$make('Own actual browser applicant B');
 require __DIR__.'/support/catalog-pricing-browser-fixture.php';$browser=ownCatalogPricingBrowser($db,['applications'=>[$a,$b],'foreign'=>$foreign,'older'=>$ids[502]]);
 $tables=array_values(array_diff($all,['native_auth_sessions']));$keys=[];$quote=chr(96);foreach($tables as$table){$columns=Db::run($db,"SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION",[$table])->fetchAll(PDO::FETCH_COLUMN);$sql='SELECT '.$quote.implode($quote.','.$quote,$columns).$quote.' FROM '.$quote.$table.$quote.($table==='membership_applications'?' WHERE id NOT IN (?,?)':'');$values=Db::run($db,$sql,$table==='membership_applications'?[$a,$b]:[])->fetchAll(PDO::FETCH_NUM);$keys[$table]=compact('columns','values');}$filter=static function(string$table)use($keys,$quote){$k=$keys[$table];if(!$k['values'])return[' WHERE 0=1',[]];$args=[];foreach($k['values']as$row)array_push($args,...$row);return[' WHERE ('.$quote.implode($quote.','.$quote,$k['columns']).$quote.') IN ('.implode(',',array_fill(0,count($k['values']),'('.implode(',',array_fill(0,count($k['columns']),'?')).')')).')',$args];};$originals=ownOriginalDatabaseHash($db,$tables,$filter);
 try{$p=proc_open(['node',__DIR__.'/application-catalogue-browser.mjs'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);while(($line=fgets($pipes[1]))!==false)echo$line;fclose($pipes[1]);if(proc_close($p)!==0)throw new RuntimeException('Actual private application catalogue browser failed');
 $check($intake->application($a)['status']==='rejected'&&$intake->application($b)['status']==='rejected','actual JS/plain selected original review accepts exactly the two documented refusals');
 $check(ownOriginalDatabaseHash($db,$tables,$filter)===$originals,'actual selected refusal changes no earlier application, consent, original PDF, contact, profile, role or financial row');
 }finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);}
}
echo json_encode(['suite'=>'native-application-catalogue','checks'=>$n,'seeded_pending_originals'=>503,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
