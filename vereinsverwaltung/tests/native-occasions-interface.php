<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');ob_start();
require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';require __DIR__.'/support/editorial-browser-fixture.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry,Shared\Db};
use Kulturhus\Verein\{Registry,Settings};
use Kulturhus\Verein\Web\OccasionForm;
$cfg=TestSupport::config();$db=TestSupport::db();
if(($cfg['owner']??'')!=='isolated-native-ci'||($cfg['label']??'')!=='native-occasions-interface'||($cfg['host']??'')!=='127.0.0.1'||($cfg['port']??0)!==13371||$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)!==[])throw new RuntimeException('Fresh owned occasions fixture required.');
final class OwnOccasionCommit extends PDO{public bool $lose=false;public function commit():bool{$ok=parent::commit();if($this->lose){$this->lose=false;throw new PDOException('Own occasion COMMIT accepted before response loss');}return$ok;}}
SchemaRegistry::install($db);$f=ownEditorialBrowserFixture($db);$actor=$f['accounts']['admin']['actor'];$r=new Registry($db,$actor);$n=0;
$check=static function(bool$ok,string$why)use(&$n):void{if(!$ok)throw new RuntimeException($why);++$n;echo'PASS '.$why.PHP_EOL;};
$deny=static function(callable$run,string$why,?int$code=null)use($check):void{$failure=null;try{$run();}catch(DomainException$e){$failure=$e;}$check($failure!==null&&($code===null||$failure->getCode()===$code),$why);};
$q=['view'=>'members-extra','tab'=>'anniversaries','edit_rules'=>'1'];$post=['action'=>'save-anniversary-rules','occasion_complete'=>'1','version'=>'0','rule_name'=>['0 Own rule <&> ä🙂'],'rule_duration'=>['10'],'rule_unit'=>['years']];
$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$before=ownOriginalDatabaseHash($db,$tables);
foreach([
 ['view'=>'members','list'=>'birthdays','size'=>null],['view'=>'members','list'=>'birthdays','page'=>null],['view'=>'members-extra','tab'=>'anniversaries','from'=>null],['view'=>'members','list'=>'birthdays','page'=>'0'],['view'=>'members','list'=>'birthdays','page'=>['2']],['view'=>'members','list'=>'birthdays','size'=>'20x'],['view'=>'members','list'=>'birthdays','q'=>['0']],['view'=>'members','list'=>'birthdays','q'=>str_repeat('ä',80)],['view'=>'members','list'=>'birthdays','q'=>"invalid\xff"],['view'=>'members','list'=>'birthdays','id'=>'0'],['view'=>'members-extra','tab'=>'anniversaries','from'=>'2026-02-30'],['view'=>'members-extra','tab'=>'anniversaries','from'=>'2026-12-31','to'=>'2026-01-01'],['view'=>'members-extra','tab'=>'anniversaries','edit_rules'=>'0'],['view'=>'contacts-extra','tab'=>'favourites','from'=>'2026-01-01'],['view'=>'contacts-extra','tab'=>'favourites','q'=>null],
]as$i=>$raw)$deny(static fn()=>OccasionForm::query($raw),'malformed complete original query is refused without a replacement '.$i,422);
$neutral=['view'=>'members','list'=>'birthdays','status'=>'','kind'=>'','sort'=>'name','direction'=>'ASC','as_of'=>''];$check(OccasionForm::query($neutral)['kind']==='birthdays','existing neutral member-list selector opens the dedicated birthday view');$deny(static fn()=>OccasionForm::query(array_replace($neutral,['status'=>'aktiv'])),'a meaningful member status filter is never silently ignored by birthdays',422);
$source=OccasionForm::saved(['view'=>'members','saved'=>'0','page'=>'2'],['id'=>'0'],Registry::filters(['list'=>'birthdays','q'=>'0']));$check($source['q']==='0'&&$source['page']==='2','original saved birthday definition retains its literal zero search and requested page');$deny(static fn()=>OccasionForm::saved(['view'=>'members','saved'=>'other'],['id'=>'0'],Registry::filters(['list'=>'birthdays'])),'a saved birthday definition cannot substitute another original selection',422);
$messages=\Kulturhus\Native\Language\ManagerMessages::messages('en');$check(\Kulturhus\Native\Language\OccasionMessages::text('1 Jahr',$messages)==='1 year'&&\Kulturhus\Native\Language\OccasionMessages::text('{years} Jahre',$messages,['years'=>25])==='25 years','built-in unsaved default rule labels have their fixed English forms');
$state=OccasionForm::query(['view'=>'members','list'=>'birthdays','q'=>'0','page'=>'2','size'=>'20']);$check($state['q']==='0'&&$state['page']===2&&$state['route']['q']==='0','literal zero search and explicit second page remain exact');
foreach([
 ['rule_edit'=>null],['rule_name'=>null,'rule_duration'=>null,'rule_unit'=>null],['version'=>'0x'],['version'=>0],['version'=>['0']],['occasion_complete'=>'0'],['rule_name'=>[['Own structured name']]],['rule_name'=>[2=>'Own sparse name']],['rule_duration'=>['10','11']],['rule_unit'=>null],['rule_name'=>array_fill(0,25,'Own retained name')],['rule_edit'=>'remove:23'],['action'=>' save-anniversary-rules'],['unrelated'=>'Own crossed field'],
]as$i=>$change)$deny(static fn()=>OccasionForm::draft($q,array_replace($post,$change)),'malformed exact original rules form is refused '.$i,422);
$deny(static fn()=>OccasionForm::draft(['view'=>'members','list'=>'birthdays'],$post),'rules cannot be saved from crossed original birthday workspace',422);
$draft=OccasionForm::draft($q,$post+['rule_edit'=>'add']);$check($draft['editing']&&count($draft['rows'])===2&&$draft['rows'][0]['name']===$post['rule_name'][0]&&$draft['version']==='0','JavaScript-free add keeps complete original row and version without saving');
$check(OccasionForm::draft($q,$post+['rule_edit'=>'remove:0'])['rows']===[],'JavaScript-free remove can deliberately leave a zero-rule draft');
$deny(static fn()=>OccasionForm::rules($draft),'draft editing cannot enter the rule saving service',422);
$odd=OccasionForm::draft($q,array_replace($post,['rule_unit'=>['Own unknown unit'],'rule_duration'=>['0 invalid duration']]));$check($odd['rows'][0]['unit']==='Own unknown unit'&&$odd['rows'][0]['duration']==='0 invalid duration','invalid original rule unit and duration remain literal in corrective draft');
$deny(static fn()=>OccasionForm::rules($odd),'invalid original unit is not replaced with years');
foreach([[['nested']],['0'=>'Own associative'] ]as$names)if(!array_is_list($names)||is_array($names[0]??null))$deny(static fn()=>Registry::rulesFromForm($names,['1'],['years']),'domain parsing refuses structured rule values');
$fp=['action'=>'set-favourite','id'=>'0','enabled'=>'1','favourite_return'=>'birthdays'];$check(OccasionForm::favourite(['view'=>'members','list'=>'birthdays'],$fp)['id']==='0','nonempty zero profile target is retained rather than substituted');
foreach([['enabled'=>['1']],['enabled'=>'yes'],['id'=>[]],['favourite_return'=>'anniversaries'],['action'=>' set-favourite']]as$i=>$change)$deny(static fn()=>OccasionForm::favourite(['view'=>'members','list'=>'birthdays'],array_replace($fp,$change)),'malformed favourite intention is refused '.$i);
$deny(static fn()=>OccasionForm::favourite(['view'=>'members','id'=>'different'],array_diff_key($fp,['favourite_return'=>1])),'favourite cannot retarget a different opened profile',409);
$shown=OccasionForm::rejectedValues(['q'=>['Own <search>'],'secret'=>'omit'],['csrf'=>'omit','version'=>['Own version'],'enabled'=>['token'=>'omit']]);
if($shown!==['Name suchen'=>['Own <search>'],'Jubiläumsregeln'=>['Own version']])throw new RuntimeException('Unexpected disclosure in original field summary.');
$packet=OccasionForm::originals(['view'=>'members','list'=>'birthdays','q'=>"Own \xff"],['rule_name'=>['Own literal <&>'],'version'=>['0'],'csrf'=>'Own never reflected CSRF','bank_password'=>'Own never reflected password']);$check(str_contains($packet,'base64')&&str_contains($packet,'Own literal <&>')&&!str_contains($packet,'Own never reflected'),'typed original packet retains bytes and structured values without authentication secrets');
$check(ownOriginalDatabaseHash($db,$tables)===$before,'all invalid selections and read-only draft operations preserve every complete business and schema row');
$id=$r->saveContact(null,0,'person','Own original birthday <&> ä🙂','','',['birthday'=>'2000-02-29']);$r->addMembership($id,'00001','aktiv','2016-01-31');
$check($r->birthdayAgenda('2027-02-28',0)[0]['id']===$id&&$r->birthdayAgenda('2027-02-28',0)[0]['age']===27,'actual leap birthday clamps to February end with correct completed age');
$check(Registry::dateAfterMonths('2024-01-31',1)==='2024-02-29','actual anniversary calendar clamps month ends');
$r->saveAnniversaryRules(OccasionForm::rules(OccasionForm::draft($q,$post)),0);$saved=$r->anniversaryRules();$check($saved['version']===1&&$saved['rules'][0]===['name'=>$post['rule_name'][0],'months'=>120],'actual rule save keeps the human original name and exact duration');
$before=ownOriginalDatabaseHash($db,$tables);$deny(static fn()=>$r->saveAnniversaryRules([],0),'actual stale rule version is refused with conflict',409);$check(ownOriginalDatabaseHash($db,$tables)===$before,'stale rule error preserves all complete originals');
$db->exec("CREATE TRIGGER own_occasion_abort BEFORE INSERT ON audit_events FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Own occasion audit abort'; END");
$before=ownOriginalDatabaseHash($db,$tables);foreach([static fn()=>$r->setFavourite($id,true),static fn()=>$r->saveAnniversaryRules([],1)]as$run){$failed=false;try{$run();}catch(PDOException$e){$failed=str_contains($e->getMessage(),'Own occasion audit abort');}$check($failed&&ownOriginalDatabaseHash($db,$tables)===$before,'actual audit SQL abort rolls back the whole favourite or rules change and keeps its original failure');}$db->exec('DROP TRIGGER own_occasion_abort');
$fault=new OwnOccasionCommit('mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$fr=new Registry($fault,$actor);
$fault->lose=true;$caught=null;try{$fr->saveAnniversaryRules([['name'=>'Own accepted original rules','months'=>120]],1);}catch(Throwable$e){$caught=$e;}$check($caught instanceof PDOException&&$caught->getMessage()==='Own occasion COMMIT accepted before response loss'&&$r->anniversaryRules()['version']===2,'accepted actual rules COMMIT keeps its exact original response-loss error and saved outcome');
$fault->lose=true;$caught=null;try{$fr->setFavourite($id,true);}catch(Throwable$e){$caught=$e;}$check($caught instanceof PDOException&&$caught->getMessage()==='Own occasion COMMIT accepted before response loss'&&in_array($id,$r->favouriteIds(),true),'accepted actual favourite COMMIT retains the exact original and personal outcome');
$before=ownOriginalDatabaseHash($db,$tables);$r->setFavourite($id,true);$check(ownOriginalDatabaseHash($db,$tables)===$before,'explicit repeat of the same desired favourite creates no duplicate or extra audit');
$deny(static fn()=>(new Registry($db,$f['accounts']['reader']['actor']))->saveAnniversaryRules([],2),'current unrelated role cannot change anniversary rules');
$year=$r->saveContact(null,0,'person','Own year-only joining original','','');$r->addMembership($year,'00002','aktiv','2015-01-01',false,null,'year');
$check(!in_array($year,array_column($r->anniversaries('2025-01-01','2025-12-31'),'id'),true),'year-only membership does not invent a day-specific anniversary');
$first=$r->memberships($id)[0];$r->endMembership($first['id'],(int)$first['version'],'2018-12-31');$r->addMembership($id,'00003','aktiv','2020-01-01',false);
$anniversary=$r->anniversaries('2026-01-01','2026-01-31');$check(count($anniversary)===1&&$anniversary[0]['id']===$id&&$anniversary[0]['starts_on']==='2016-01-31','actual rejoined member retains earliest original entry for anniversary calculation');
$pageDb=\Kulturhus\Verein\Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password']);
$reader=new Registry($pageDb,$actor);
$fault->beginTransaction();
try{
    $fault->prepare("UPDATE contacts SET name='Uncommitted' WHERE id=?")->execute([$id]);
    $fault->prepare("UPDATE memberships SET status='ehemalig', ends_on='2026-01-30' WHERE contact_id=? AND ends_on IS NULL")->execute([$id]);
    $pageDb->beginPageRead();
    $check($reader->anniversaries('2026-01-01','2026-01-31')===$anniversary
        &&$reader->birthdayAgenda('2027-02-28',0)[0]['name']===$anniversary[0]['name'],
        'read-only pages show the committed profile during concurrent contact and membership edits');
    $pageDb->commit();
    $deny(static fn()=>$reader->anniversaries('2026-01-01','2026-01-31'),'a later transaction still uses current locked originals',503);
}finally{
    if($pageDb->inTransaction())$pageDb->rollBack();
    $fault->rollBack();
}
$current=$r->memberships($id)[1];$r->endMembership($current['id'],(int)$current['version'],'2026-01-30');$check($r->anniversaries('2026-01-31','2026-01-31')===[],'actual ended membership is excluded after its recorded last day');
$before=ownOriginalDatabaseHash($db,$tables);$fault->beginTransaction();try{$fault->query('SELECT * FROM anniversary_settings FOR UPDATE')->fetchAll();$deny(static fn()=>$r->saveAnniversaryRules([],2),'actual concurrent original rule lock is refused recoverably',503);}finally{if($fault->inTransaction())$fault->rollBack();}$check(ownOriginalDatabaseHash($db,$tables)===$before,'actual concurrent refusal preserves all complete original business and schema rows');
if(ob_get_level()>0)ob_end_flush();
echo json_encode(['suite'=>'occasions-interface-models','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
if(getenv('DVM_OCCASIONS_BROWSER')==='1')require __DIR__.'/support/occasions-interface-browser-fixture.php';
echo json_encode(['suite'=>'native-occasions-interface','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
