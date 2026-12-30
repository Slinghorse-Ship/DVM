<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\TestSupport;use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Settings,Registry,Finance,CatalogPricing,CatalogBilling,CatalogBillingAutomation,Database};
$db=TestSupport::db();if(($argv[1]??'')==='worker'){echo json_encode((new CatalogBillingAutomation($db,'own-price-admin'))->run(null,20),JSON_THROW_ON_ERROR);exit;}
Kulturhus\Native\Installer\SchemaRegistry::install($db);$n=0;$check=static function(bool $ok,string $label)use(&$n){if(!$ok)throw new RuntimeException($label);++$n;echo 'PASS '.$label."\n";};$deny=static function(callable $f,string $label)use($check){try{$f();}catch(DomainException){$check(true,$label);return;}throw new RuntimeException($label);};
Db::run($db,"INSERT INTO clubs VALUES('own-catalog-a','Own automatic A'),('own-catalog-b','Own automatic B')");foreach(['own-price-admin'=>'own-catalog-a','own-price-other'=>'own-catalog-b','own-auto-worker'=>'own-catalog-a']as$actor=>$club)Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,?,'members',1)",[$actor,$club]);Database::ensureContributionRates($db);
$settings=new Settings($db,'own-price-admin');$registry=new Registry($db,'own-price-admin');$auto=new CatalogBillingAutomation($db,'own-price-admin');$finance=new Finance($db,'own-price-admin');$today=CatalogBillingAutomation::today();$future=(new DateTimeImmutable($today))->modify('+2 days')->format('Y-m-d');
$person=$registry->saveContact(null,0,'person','Own automatic person','own-auto@example.invalid','Own original address',['birthday'=>'2000-10-14']);$member=$registry->addMembership($person,'','aktiv','2020-01-01',false);
$make=static function(string $name,string $interval='month',string $pricing='fixed',array $overrides=[])use($settings,$person,$db){$data=array_replace(Settings::catalogDefaults('service'),['name'=>$name,'amount'=>'29.00','interval'=>$interval,'tax_rate'=>'19','active'=>true,'pricing'=>$pricing,'tiers'=>$pricing==='fixed'?[]:[['from'=>0,'amount'=>'10.00'],['from'=>18,'amount'=>'29.00']]],$overrides);$catalog=$settings->saveCatalog('',0,'service',$data);$settings->assign($catalog,$person,'2020-01-01','');$assignment=Db::run($db,'SELECT id FROM catalog_assignments WHERE catalog_id=?',[$catalog])->fetchColumn();return compact('catalog','assignment','data');};
$activate=static function(array $source,string $first,?CatalogBillingAutomation $service=null)use($auto){$service??=$auto;$quote=$service->review($source['assignment'],$first,'full');$key=bin2hex(random_bytes(16));$state=$service->change($source['assignment'],(int)($service->get($source['assignment'])['version']??0),$first,'full',30,$quote['fingerprint'],$key,true);return compact('quote','key','state');};
$one=$make('Own automatic monthly');$approved=$activate($one,$today);$all=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$check((int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===0,'explicit approval enables policy without creating any receipt or payment');
$before=ownOriginalDatabaseHash($db,$all);$check($auto->change($one['assignment'],0,$today,'full',30,$approved['quote']['fingerprint'],$approved['key'],true)==$approved['state']&&ownOriginalDatabaseHash($db,$all)===$before,'exact accepted activation replay preserves every complete original row');$deny(fn()=>$auto->change($one['assignment'],0,$today,'full',31,$approved['quote']['fingerprint'],$approved['key'],true),'changed activation input cannot repurpose an accepted request');
// A real conflicting editor must leave the approval and the entire due period intact.
$editor=TestSupport::db();
$underLock=static function(string $sql,string $id,callable $work)use($editor){
    $editor->beginTransaction();
    try{
        if(!Db::run($editor,$sql,[$id])->fetchColumn())throw new RuntimeException('Expected an existing locked source');
        return $work();
    }finally{$editor->rollBack();}
};
$locked=$underLock('SELECT id FROM catalog_assignments WHERE id=? FOR UPDATE',$one['assignment'],fn()=>$auto->run());
$check($locked===['billed'=>0,'existing'=>0,'paused'=>0,'skipped'=>1]&&!$db->inTransaction()
    &&ownOriginalDatabaseHash($db,$all)===$before,'busy assignment remains active and due after NOWAIT, got '.json_encode($locked));
$timeoutDb=TestSupport::db();
$timeoutDb->exec('SET SESSION innodb_lock_wait_timeout=1');
$timeout=new CatalogBillingAutomation($timeoutDb,'own-price-admin');
$waiting=$underLock('SELECT assignment_id FROM native_catalog_automation WHERE assignment_id=? FOR UPDATE',$one['assignment'],fn()=>$timeout->run());
$check($waiting===$locked&&!$timeoutDb->inTransaction()&&ownOriginalDatabaseHash($db,$all)===$before,
    'busy plan rolls back and preserves the exact original deadline and approval');

$busyClub=$underLock('SELECT id FROM clubs WHERE id=? FOR UPDATE','own-catalog-a',fn()=>$timeout->run());
$check($busyClub===$locked&&!$timeoutDb->inTransaction(),'busy club does not pause a due plan');

// The public single-period API does not inherit the worker's lock or authority.
$deny(fn()=>(new Finance($db,'own-price-other'))->billScheduledPeriod('own-catalog-a',$one['assignment'],1,$today),
    'direct billing refuses a foreign club even for an existing plan');
try{
    $underLock('SELECT id FROM clubs WHERE id=? FOR UPDATE','own-catalog-a',
        fn()=>(new Finance($timeoutDb,'own-price-admin'))->billScheduledPeriod('own-catalog-a',$one['assignment'],1,$today));
    throw new RuntimeException('expected direct billing to wait for the club lock');
}catch(PDOException $failure){
    $check((int)($failure->errorInfo[1]??0)===1205&&!$timeoutDb->inTransaction()&&ownOriginalDatabaseHash($db,$all)===$before,
        'direct billing still takes the club lock before any receipt change');
}
// Disable the worker after selection but before its first transactional read.
$gate=new class(TestSupport::config(),$editor)extends PDO{
    public bool $changed=false;
    public function __construct(array $config,private PDO $writer){
        parent::__construct('mysql:host=127.0.0.1;port=13371;dbname='.$config['database'].';charset=utf8mb4',
            $config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    }
    public function beginTransaction():bool{
        if(!$this->changed){
            $this->changed=$this->writer->exec("UPDATE actors SET active=0 WHERE id='own-auto-worker' AND active=1")===1;
        }
        return parent::beginTransaction();
    }
};
try{
    $deny(fn()=>(new CatalogBillingAutomation($gate,'own-auto-worker'))->run(),
        'revoked worker cannot bill or pause after initial plan selection');
}finally{
    if($gate->changed)$editor->exec("UPDATE actors SET active=1 WHERE id='own-auto-worker'");
}
$check($gate->changed&&!$gate->inTransaction()&&ownOriginalDatabaseHash($db,$all)===$before,
    'revocation between selection and billing leaves the entire database unchanged after restoring the worker');

// Force a real late lock timeout after the receipt, positions and number have been written.
$db->exec("CREATE TRIGGER own_auto_busy BEFORE INSERT ON native_catalog_automation_runs FOR EACH ROW
    BEGIN DECLARE k CHAR(32); SELECT request_key INTO k FROM native_catalog_automation_changes
    WHERE club_id=NEW.club_id AND assignment_id=NEW.assignment_id AND version=NEW.policy_version FOR UPDATE; END");
try{
    $late=$underLock('SELECT request_key FROM native_catalog_automation_changes WHERE request_key=? FOR UPDATE',$approved['key'],fn()=>$timeout->run());
    $check($late===$locked&&!$timeoutDb->inTransaction()&&ownOriginalDatabaseHash($db,$all)===$before,
        'late lock rolls back receipt, number, journal and positions before deferral');
}finally{$db->exec('DROP TRIGGER own_auto_busy');}
$check($auto->run()['billed']===1,'explicit local worker creates the one due recurring receipt');$run=Db::run($db,'SELECT * FROM native_catalog_automation_runs WHERE assignment_id=?',[$one['assignment']])->fetch();$entry=$finance->entry($run['entry_id']);$check((int)$entry['amount_cents']===2900&&$entry['counterparty']==='Own automatic person'&&$entry['document_date']===$today&&$entry['due_date']===(new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d'),'actual invoice keeps approved gross amount, recipient, scheduled date and thirty-day payment term');
$check((int)Db::run($db,'SELECT tax_cents FROM accounting_positions WHERE entry_id=?',[$run['entry_id']])->fetchColumn()===463,'actual original taxable receipt independently retains four euros sixty-three cents tax');
$before=ownOriginalDatabaseHash($db,$all);$check($auto->run()['billed']===0&&ownOriginalDatabaseHash($db,$all)===$before,'same-day repeated local worker changes no row and creates no second receipt');
$check($auto->get($one['assignment'])['next_on']===CatalogBillingAutomation::nextDate($today,1,(int)substr($today,8)),'accepted receipt and next due date advance together');
$check(CatalogBillingAutomation::nextDate('2024-01-31',1,31)==='2024-02-29'&&CatalogBillingAutomation::nextDate('2024-02-29',1,31)==='2024-03-31'&&CatalogBillingAutomation::nextDate('2025-01-31',1,31)==='2025-02-28','calendar schedule clamps leap month then returns to the approved day thirty-one');
$check(CatalogBillingAutomation::nextDate('2024-11-30',3,30)==='2025-02-28'&&CatalogBillingAutomation::nextDate('2024-02-29',12,29)==='2025-02-28','quarterly and annual schedules retain actual calendar anchors');
// Re-present a completed period. An existing charge requires an exclusive
// lock, while another reader of the run journal must not delay the worker.
$rerun=$one['assignment'];
$setDue=static fn()=>Db::run($db,'UPDATE native_catalog_automation SET next_on=? WHERE club_id=? AND assignment_id=?',
    [$today,'own-catalog-a',$rerun]);
$setDue();
$protected=['native_catalog_automation_runs','native_catalog_charges','finance_entries','accounting_positions','number_counters'];
$originals=ownOriginalDatabaseHash($db,$protected);
$pendingHash=ownOriginalDatabaseHash($db,$all);
$chargeRead="SELECT id FROM native_catalog_charges WHERE club_id='own-catalog-a' AND assignment_id=? FOR SHARE";
// Target the same unique secondary key as the worker. A primary-row
// lock alone need not conflict with a covering shared index read.
$journal="SELECT id FROM native_catalog_automation_runs WHERE club_id='own-catalog-a' AND assignment_id=? AND scheduled_on=".$db->quote($today);
foreach([$chargeRead,$journal.' FOR UPDATE'] as $conflict){
    $started=hrtime(true);
    $busy=$underLock($conflict,$rerun,fn()=>$timeout->run());
    echo 'History conflict ms '.round((hrtime(true)-$started)/1e6,3)."\n";
    $check($busy===$locked&&!$timeoutDb->inTransaction()&&ownOriginalDatabaseHash($db,$all)===$pendingHash,
        'busy history leaves the full due period intact under '.$conflict);
}
$shared=$underLock($journal.' FOR SHARE',$rerun,fn()=>$timeout->run());
$check($shared===['billed'=>0,'existing'=>1,'paused'=>0,'skipped'=>0]
    &&$auto->get($rerun)['next_on']===CatalogBillingAutomation::nextDate($today,1,(int)substr($today,8))
    &&ownOriginalDatabaseHash($db,$protected)===$originals,'shared journal reader permits existing-period replay without new rows');

// A stale approval or invalid calendar still encounters a busy charge first.
// Neither can let an unrelated journal lock turn a required pause into a skip.
$validPlan=$auto->get($rerun);
foreach(['source_hash'=>str_repeat('0',64),'interval_months'=>0] as $column=>$invalid){
    $setDue();
    Db::run($db,"UPDATE native_catalog_automation SET $column=? WHERE club_id=? AND assignment_id=?",[$invalid,'own-catalog-a',$rerun]);
    $pendingHash=ownOriginalDatabaseHash($db,$all);
    $busy=$underLock($chargeRead,$rerun,fn()=>$timeout->run());
    $check($busy===$locked&&ownOriginalDatabaseHash($db,$all)===$pendingHash,"busy charge precedes review for $column");
    $pause=$underLock($journal.' FOR UPDATE',$rerun,fn()=>$timeout->run());
    $check($pause['paused']===1&&$auto->get($rerun)['reason']==='review'
        &&ownOriginalDatabaseHash($db,$protected)===$originals,"journal lock cannot hide invalid $column");
    Db::run($db,"UPDATE native_catalog_automation SET $column=?,status=?,reason=?,version=?,next_on=?,changed_at=?
        WHERE club_id=? AND assignment_id=?",[$validPlan[$column],$validPlan['status'],$validPlan['reason'],$validPlan['version'],
        $validPlan['next_on'],$validPlan['changed_at'],'own-catalog-a',$rerun]);
}
$check($auto->get($rerun)===$validPlan,'restored synthetic plan keeps its exact prior version and due date');
$pauseKey=bin2hex(random_bytes(16));$paused=$auto->change($one['assignment'],1,$today,'full',30,$approved['quote']['fingerprint'],$pauseKey,false);$before=ownOriginalDatabaseHash($db,$all);$check($paused['status']==='paused'&&$auto->change($one['assignment'],1,$today,'full',30,$approved['quote']['fingerprint'],$pauseKey,false)==$paused&&ownOriginalDatabaseHash($db,$all)===$before,'explicit pause and its exact replay preserve complete original receipts and policy revision');
$deny(fn()=>$auto->change($one['assignment'],1,$future,'full',30,$auto->review($one['assignment'],$future,'full')['fingerprint'],bin2hex(random_bytes(16)),true),'stale version cannot reactivate a paused policy');$resumed=$activate($one,$future);$check($resumed['state']['version']===3&&$auto->run()['billed']===0,'fresh reviewed reactivation advances version and waits for explicitly selected future date');
$once=$make('Own once','once');$deny(fn()=>$activate($once,$today),'once-only assignment has no automatic recurring activation');$deny(fn()=>$auto->review($one['assignment'],'2020-01-01','full'),'activation cannot silently start retroactive historical billing');$deny(fn()=>$auto->run($future),'worker cannot bill a future invoice date');$deny(fn()=>$auto->run(null,21),'worker bounds each invocation to twenty owned plans');
$linked=Kulturhus\Verein\ContributionRates::all($db,'own-catalog-a')['single'];$settings->assign($linked['id'],$person,'2020-01-01','');$linkedId=Db::run($db,'SELECT id FROM catalog_assignments WHERE catalog_id=?',[$linked['id']])->fetchColumn();$deny(fn()=>$auto->review($linkedId,$today,'full'),'statutory annual rate remains in its independent full-year contribution job');$deny(fn()=>(new CatalogBillingAutomation($db,'own-price-other'))->get($one['assignment']),'foreign club cannot inspect the owned policy');
$sourceChanged=$make('Own changed rules');$activate($sourceChanged,$today);$new=$sourceChanged['data'];$new['amount']='40.00';$settings->saveCatalog($sourceChanged['catalog'],1,'service',$new);$count=(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn();$check($auto->run()['paused']===1&&$auto->get($sourceChanged['assignment'])['reason']==='review'&&(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===$count,'changed tariff source pauses without issuing a newly priced receipt');$activate($sourceChanged,$today);$check($auto->run()['billed']===1&&(int)Db::run($db,'SELECT amount_cents FROM finance_entries WHERE description LIKE ?', ['Own changed rules%'])->fetchColumn()===4000,'human renewed current-price approval creates exactly the corrected original receipt');
$manual=$make('Own already manual');$activate($manual,$today);$quote=$auto->review($manual['assignment'],$today,'full');$manualId=$finance->createCatalogCharges([['assignment_id'=>$manual['assignment'],'fingerprint'=>$quote['fingerprint']]],$today,$today,'full',null,bin2hex(random_bytes(16)))[0];$original=$finance->entry($manualId);$check($auto->run()['existing']===1&&$finance->entry($manualId)===$original&&$auto->history($manual['assignment'])['rows'][0]['entry_id']===$manualId,'manual prior overlapping period keeps its entire original receipt and is linked instead of billed twice');
$age=$make('Own stable age rules','month','age');Db::run($db,'UPDATE catalog_assignments SET starts_on=? WHERE id=?',['2010-01-01',$age['assignment']]);$ageNow=(new CatalogPricing($db,'own-price-admin'))->quote($age['assignment'],$today);$agePrevious=(new CatalogPricing($db,'own-price-admin'))->quote($age['assignment'],'2017-10-14');$check($ageNow['source_fingerprint']===$agePrevious['source_fingerprint']&&$ageNow['amount_cents']===2900&&$agePrevious['amount_cents']===1000,'approved birthday and age tiers remain one source while legitimate age-based price advances');
$duration=$make('Own stable duration rules','month','duration');$durationQuote=(new CatalogPricing($db,'own-price-admin'))->quote($duration['assignment'],$today);$db->beginTransaction();$locked=(new CatalogPricing($db,'own-price-admin'))->quote($duration['assignment'],$today,'full',null,true);$db->rollBack();$check($durationQuote['source_fingerprint']===$locked['source_fingerprint'],'locked complete membership source matches the read-only reviewed original');
$revoked=$make('Own revoked author');$activate($revoked,$today);Db::run($db,"UPDATE actors SET active=0 WHERE id='own-price-admin'");$workerAuto=new CatalogBillingAutomation($db,'own-auto-worker');$check($workerAuto->run()['paused']===1,'currently suspended approver pauses an active policy under the still-authorized worker');$deny(fn()=>$auto->change($one['assignment'],0,$today,'full',30,$approved['quote']['fingerprint'],$approved['key'],true),'suspended actor cannot use an accepted activation replay');Db::run($db,"UPDATE actors SET active=1 WHERE id='own-price-admin'");
$rollback=$make('Own failed atomic journal');$activate($rollback,$today);$db->exec("CREATE TRIGGER own_auto_failure BEFORE INSERT ON native_catalog_automation_runs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Own injected after receipt failure'");$before=ownOriginalDatabaseHash($db,$all);try{$auto->run();throw new RuntimeException('Expected journal failure');}catch(PDOException){$check(ownOriginalDatabaseHash($db,$all)===$before,'failure after actual receipt creation rolls back receipt, position, numbers, audits, journal and next date together');}finally{$db->exec('DROP TRIGGER own_auto_failure');}$check($auto->run()['billed']===1,'safe local retry after definite rollback creates one receipt');
$lost=$make('Own accepted automatic COMMIT');$activate($lost,$today);$cfg=TestSupport::config();$fault=new class($cfg)extends PDO{public function __construct(array$c){parent::__construct('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);}public function commit():bool{parent::commit();
    $unknown=new PDOException('Own accepted automatic COMMIT acknowledgement lost');
    $unknown->errorInfo=['HY000',1205,'Synthetic lock error after COMMIT'];
    throw $unknown;
}};try{(new CatalogBillingAutomation($fault,'own-price-admin'))->run();throw new RuntimeException('Expected lost COMMIT');}catch(PDOException){$check(!$fault->inTransaction(),'real accepted COMMIT acknowledgement loss leaves the original local receipt committed');}$before=ownOriginalDatabaseHash($db,$all);$check($auto->run()['billed']===0&&ownOriginalDatabaseHash($db,$all)===$before&&$auto->history($lost['assignment'])['total']===1,'retry after lost accepted COMMIT sees advanced due date and preserves all original rows');
$parallel=$make('Own parallel automatic');
$unlocked=$make('Own unrelated due plan');
if(strcmp($parallel['assignment'],$unlocked['assignment'])>0)[$parallel,$unlocked]=[$unlocked,$parallel];
(new Kulturhus\Verein\AssignmentPrices($db,'own-price-admin'))->change($parallel['assignment'],0,'fixed','24.00',bin2hex(random_bytes(16)));
$activate($parallel,$today);$activate($unlocked,$today);
$originalPlan=$auto->get($parallel['assignment']);
$batch=$underLock('SELECT assignment_id FROM native_assignment_prices WHERE assignment_id=? FOR UPDATE',$parallel['assignment'],fn()=>$auto->run());
$check($batch===['billed'=>1,'existing'=>0,'paused'=>0,'skipped'=>1]&&$auto->get($parallel['assignment'])===$originalPlan
    &&$auto->history($parallel['assignment'])['total']===0&&$auto->history($unlocked['assignment'])['total']===1,
    'busy personal price remains exactly due and the next unlocked plan bills in the same pass');
$processes=[];for($i=0;$i<2;$i++){$p=proc_open([...TestSupport::phpCommand(),__FILE__,'worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$processes[]=[$p,$pipes];}$results=[];foreach($processes as[$p,$pipes]){$text=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0||$err!=='')throw new RuntimeException($err);$results[]=json_decode($text,true,512,JSON_THROW_ON_ERROR);}$check(array_sum(array_column($results,'billed'))===1&&$auto->history($parallel['assignment'])['total']===1,'two actual independent PHP processes create one accepted receipt and one original run');
$retried=$auto->history($parallel['assignment'])['rows'][0];
$check((int)$finance->entry($retried['entry_id'])['amount_cents']===2400&&$retried['scheduled_on']===$today
    &&(int)Db::run($db,'SELECT COUNT(*) FROM native_catalog_charges WHERE assignment_id=?',[$parallel['assignment']])->fetchColumn()===1
    &&$auto->run()['billed']===0,'two retrying workers preserve the original personal price and create one charge for the missed date');
$backlog=$make('Own explicit missed periods');$activate($backlog,$today);$backlogStart=(new DateTimeImmutable($today))->modify('first day of this month')->modify('-7 months')->format('Y-m-d');Db::run($db,'UPDATE native_catalog_automation SET next_on=?,schedule_day=1 WHERE assignment_id=?',[$backlogStart,$backlog['assignment']]);$billed=0;for($i=0;$i<8;$i++)$billed+=$auto->run()['billed'];$history=$auto->history($backlog['assignment']);$lastHistory=$auto->history($backlog['assignment'],2);$check($billed===8&&$history['total']===8&&count($history['rows'])===6&&count($lastHistory['rows'])===2,'eight actual missed monthly periods are billed once per invocation and reachable as six plus two original history rows');$before=ownOriginalDatabaseHash($db,$all);$check($auto->run()['billed']===0&&ownOriginalDatabaseHash($db,$all)===$before,'fully caught-up recurring plan waits for its next genuine period without further row changes');
foreach(['own-auto-read'=>['read','read'],'own-auto-finance-only'=>['none','write']]as$actor=>$grants){Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,'own-catalog-a','members',0)",[$actor]);Db::run($db,'INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version) VALUES(?,?,?,?,?,?,0,1)',['own-catalog-a',$actor,$actor,'',$grants[0],$grants[1]]);Db::run($db,'INSERT INTO settings_role_assignments VALUES(?,?,?,1)',[$actor,'own-catalog-a',$actor]);$deny(fn()=>(new CatalogBillingAutomation($db,$actor))->change($one['assignment'],0,$today,'full',30,$approved['quote']['fingerprint'],$approved['key'],true),'current reduced '.$actor.' permissions reject even the accepted activation replay');}
$cli=$make('Own actual private CLI');$activate($cli,$today);$access=(new Kulturhus\Native\Integration\ManagerBridge($db,'own-price-admin','native',static fn()=>null))->access();$origin='https://auto-worker.example.invalid';$root=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/own-auto-worker-'.$cfg['database'];mkdir($root,0700);foreach(['private','auth']as$name){file_put_contents($root.'/'.$name.'.key',random_bytes(32));chmod($root.'/'.$name.'.key',0600);}
$settings->save('club',array_replace(Kulturhus\Verein\SettingsSchema::defaults('club'),['name'=>'Own automatic club']),0);(new Kulturhus\Native\Shared\Identity($db,$access))->save(['origin'=>$origin,'club_version'=>1],0);$config=['dsn'=>'mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4','username'=>$cfg['username'],'password'=>$cfg['password'],'key_file'=>$root.'/private.key','manager_key_file'=>$root.'/private.key','auth_key_file'=>$root.'/auth.key','club_id'=>'own-catalog-a','origin'=>$origin,'catalog_actor'=>'own-auto-worker'];$configFile=$root.'/worker.php';file_put_contents($configFile,'<?php return '.var_export($config,true).';');chmod($configFile,0600);$options=['config'=>$configFile,'catalog-billing'=>false,'limit'=>'1'];
foreach(['fixture','send','receive','push','publish','meta','stadtlandfunk','social-check','events','mail-replies','press']as$flag)$deny(fn()=>Kulturhus\Native\Integration\Jobs\Worker::run($options+[$flag=>false]),'private tariff mode rejects unrelated '.$flag.' before processing');
$p=proc_open([...TestSupport::phpCommand(),dirname(__DIR__).'/bin/native-delivery-worker.php','--config='.$configFile,'--catalog-billing','--limit=1'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$text=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);$result=json_decode($text,true);if($exit!==0){try{Kulturhus\Native\Integration\Jobs\Worker::run($options);}catch(Throwable $e){echo get_class($e).' '.$e->getMessage()."\n";}}else if(($result['catalog_billing']['billed']??0)!==1)echo json_encode($result)."\n";$check($exit===0&&$err===''&&$result['catalog_billing']['billed']===1&&$result['transport']==='local-only'&&$result['deliveries']===[],'actual dedicated CLI entry creates one due local receipt without any transport');
file_put_contents($root.'/recovery-hold','Own maintenance hold');$deny(fn()=>Kulturhus\Native\Integration\Jobs\Worker::run($options),'restoration hold blocks tariff CLI before financial processing');unlink($root.'/recovery-hold');
$metadata=Db::run($db,"SELECT * FROM native_worker_runs WHERE club_id=? ORDER BY started_at DESC LIMIT 1",[$access->club()])->fetch();$check(json_decode($metadata['modes_json'],true)['catalog-billing']===true&&json_decode($metadata['summary_json'],true)['catalog_billing']['billed']===1&&!str_contains($metadata['summary_json'],'Own automatic person'),'worker history retains only selected mode and counts without recipient originals');
$check((int)$db->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM contribution_deliveries')->fetchColumn()===0,'optional recurring billing creates no bank transaction, payment submission or invoice mail');
if(getenv('DVM_CATALOG_AUTOMATION_BROWSER')==='1'){
 $browserA=$make('Own browser automatic A');$browserB=$make('Own browser automatic B');require __DIR__.'/support/catalog-pricing-browser-fixture.php';$browser=ownCatalogPricingBrowser($db,['auto_a'=>$browserA['assignment'],'auto_b'=>$browserB['assignment'],'today'=>$today,'auto_history'=>$backlog['assignment']]);$count=(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn();$tables=array_values(array_diff($all,['native_auth_sessions']));$keys=[];foreach($tables as$table){$columns=Db::run($db,"SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION",[$table])->fetchAll(PDO::FETCH_COLUMN);$values=$db->query('SELECT `'.implode('`,`',$columns).'` FROM `'.$table.'`')->fetchAll(PDO::FETCH_NUM);$keys[$table]=compact('columns','values');}$filter=static function(string $table)use($keys){$k=$keys[$table];if(!$k['values'])return[' WHERE 0=1',[]];$args=[];foreach($k['values']as$row)array_push($args,...$row);return[' WHERE (`'.implode('`,`',$k['columns']).'`) IN ('.implode(',',array_fill(0,count($k['values']),'('.implode(',',array_fill(0,count($k['columns']),'?')).')')).')',$args];};$originals=ownOriginalDatabaseHash($db,$tables,$filter);
 try{$p=proc_open(['node',__DIR__.'/catalog-automation-browser.mjs'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);while(($line=fgets($pipes[1]))!==false)echo$line;fclose($pipes[1]);if(proc_close($p)!==0)throw new RuntimeException('Actual automatic billing browser failed');$check((int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===$count,'actual JS and plain activation and pause never themselves create a receipt');$check($auto->get($browserA['assignment'])['status']==='paused'&&$auto->get($browserB['assignment'])['status']==='paused','actual JS and plain controls persist both final human pause states');$check(ownOriginalDatabaseHash($db,$tables,$filter)===$originals,'actual browser approval, exact retries, history and pauses preserve every earlier whole original row');}finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);}
}
// Commit the first receipt on the real worker connection. A second connection
// changes one role before the next attempt can acquire its club lock.
(static function()use($db,$cfg,$today,$make,$activate,$check):void{
    $club='own-catalog-a';
    foreach(['cashier','worker']as$role){
        $id='own-scheduled-'.$role;
        Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,?,'member',0)",[$id,$club]);
        Db::run($db,"INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version)
            VALUES(?,?,?,'','read','write',0,1)",[$club,$id,$id]);
        Db::run($db,'INSERT INTO settings_role_assignments VALUES(?,?,?,1)',[$id,$club,$id]);
        $a=Kulturhus\Verein\Permissions::actor($db,$id);
        $check(empty($a['is_superuser'])&&!$a['settings_access']&&$a['finance_access']==='write'&&$a['members_access']==='read',
            "scheduled $role uses only the assigned financial and member scope");
    }
    $cashier=new CatalogBillingAutomation($db,'own-scheduled-cashier');
    $taxable=$make('Own scheduled gross price',overrides:['amount'=>'119.00','sphere'=>'3','tax_account'=>'40000']);
    $activate($taxable,$today,$cashier);
    $worker=new CatalogBillingAutomation($db,'own-scheduled-worker');
    $check($worker->run()['billed']===1,'a distinct authorized worker bills the reviewed taxable service');
    $readPosition=fn()=>Db::run($db,"SELECT p.*,e.number,e.display_number,e.amount_cents,r.actor_id AS runner,c.quote_json
        FROM native_catalog_automation_runs r JOIN native_catalog_charges c
          ON c.club_id=r.club_id AND c.assignment_id=r.assignment_id AND c.entry_id=r.entry_id AND c.quote_json=r.quote_json
        JOIN finance_entries e ON e.id=r.entry_id AND e.club_id=r.club_id
        JOIN accounting_positions p ON p.entry_id=e.id AND p.club_id=e.club_id
        WHERE r.club_id=? AND r.assignment_id=?",[$club,$taxable['assignment']])->fetchAll(PDO::FETCH_ASSOC);
    $rows=$readPosition();
    $row=$rows[0]??[];
    $check(count($rows)===1&&$row['runner']==='own-scheduled-worker'&&(int)$row['amount_cents']===11900
        &&(int)$row['gross_cents']===11900&&(int)$row['tax_rate']===19&&(int)$row['tax_cents']===1900
        &&$row['sphere']==='3'&&$row['account_code']==='40000'&&$row['account_name']!==''
        &&$row['account_category']==='revenue'&&$row['catalog_year']!==null,
        'scheduled 119 EUR retains 19 EUR tax and the original full account assignment');
    $check($worker->run()['billed']===0&&$readPosition()===$rows,'scheduled replay preserves taxable position, quote and number');
    $plan=fn($id)=>Db::run($db,'SELECT * FROM native_catalog_automation WHERE club_id=? AND assignment_id=?',[$club,$id])->fetch();
    $count=fn()=>(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn();
    foreach(['cashier','worker']as$role){
        $pair=[$make("Own $role transition A"),$make("Own $role transition B")];
        foreach($pair as$item)$activate($item,$today,$cashier);
        $ids=array_column($pair,'assignment');
        sort($ids,SORT_STRING);
        [$first,$second]=$ids;
        $before=$count();
        $pending=$plan($second);
        $snapshot=static function()use($db,$club,$first,$plan,$count){
            $entry=Db::run($db,'SELECT e.*,c.id AS charge_ref,c.quote_json AS charge_quote,r.id AS run_ref,r.quote_json AS run_quote,
                    r.actor_id AS runner,r.scheduled_on AS run_day
                FROM native_catalog_charges c JOIN finance_entries e ON e.club_id=c.club_id AND e.id=c.entry_id
                JOIN native_catalog_automation_runs r ON r.club_id=e.club_id AND r.entry_id=e.id AND r.assignment_id=c.assignment_id
                WHERE c.club_id=? AND c.assignment_id=?',[$club,$first])->fetchAll(PDO::FETCH_ASSOC);
            return [$entry,$plan($first),$count()];
        };
        $probe=new class($cfg,$db,'own-scheduled-'.$role,$snapshot)extends PDO{
            public array $original=[];
            public function __construct(array $config,private PDO $editor,private string $role,private Closure $snapshot){
                parent::__construct('mysql:host=127.0.0.1;port=13371;dbname='.$config['database'].';charset=utf8mb4',
                    $config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
            }
            public function commit():bool{
                $ok=parent::commit();
                if(!$this->original){
                    if(!$ok||$this->inTransaction())throw new RuntimeException('Expected final first commit');
                    $this->original=($this->snapshot)();
                    $q=$this->editor->prepare("UPDATE settings_roles SET finance_access='read',version=version+1
                        WHERE club_id='own-catalog-a' AND id=? AND finance_access='write'");
                    $q->execute([$this->role]);
                    if($q->rowCount()!==1)throw new RuntimeException('Expected one changed role');
                }
                return $ok;
            }
        };
        $result=null;$denied=false;
        try{$result=(new CatalogBillingAutomation($probe,'own-scheduled-worker'))->run($today,2);}
        catch(DomainException $e){
            if($role!=='worker'||!str_contains($e->getMessage(),'Finanz- und Mitgliederberechtigung'))throw $e;
            $denied=true;
        }
        [$entry,$approved,$after]=$snapshot();
        $check(!$probe->inTransaction()&&$probe->original===[$entry,$approved,$after]&&$after===$before+1
            &&count($entry)===1&&$entry[0]['runner']==='own-scheduled-worker'&&$entry[0]['run_day']===$today
            &&(int)$entry[0]['amount_cents']===2900&&$approved['approved_by']==='own-scheduled-cashier'&&$approved['next_on']>$today,
            "revoking $role rights after commit preserves the first receipt and advanced plan");
        foreach(['native_catalog_charges','native_catalog_automation_runs']as$table){
            $check(!Db::run($db,"SELECT 1 FROM $table WHERE club_id=? AND assignment_id=?",[$club,$second])->fetchColumn(),
                "revocation for $role leaves no second row in $table");
        }
        $later=$plan($second);
        if($role==='worker'){
            $check($denied&&$later===$pending,'revoked worker cannot bill or pause the second approved plan');
        }else{
            $check($result===['billed'=>1,'existing'=>0,'paused'=>1,'skipped'=>0]&&$later['status']==='paused'
                &&$later['reason']==='review'&&$later['next_on']===$today&&$later['approved_by']===$pending['approved_by']
                &&$later['source_hash']===$pending['source_hash'],'revoked approver pauses only the second plan for review');
            Db::run($db,"UPDATE settings_roles SET finance_access='write',version=version+1 WHERE club_id=? AND id=?",
                [$club,'own-scheduled-cashier']);
        }
    }
})();
$originalTables=array_values(array_diff($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),['native_catalog_automation','native_catalog_automation_changes','native_catalog_automation_runs','native_schema_versions']));$upgradeOriginals=ownOriginalDatabaseHash($db,$originalTables);foreach(['native_catalog_automation','native_catalog_automation_changes','native_catalog_automation_runs']as$table)$db->exec('DROP TABLE '.$table);$db->exec("UPDATE native_schema_versions SET version=5 WHERE module='identity'");Kulturhus\Native\Installer\SchemaRegistry::install($db);$check(ownOriginalDatabaseHash($db,$originalTables)===$upgradeOriginals,'actual populated identity-five upgrade preserves every existing complete receipt, ledger, source, account and audit row');$check((int)$db->query('SELECT COUNT(*) FROM native_catalog_automation')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM native_catalog_automation_changes')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM native_catalog_automation_runs')->fetchColumn()===0&&$auto->run()['billed']===0,'identity-five upgrade installs only empty optional tables and never invents an earlier automatic approval');
echo json_encode(['suite'=>'native-catalog-automation','checks'=>$n,'real_parallel_workers'=>2,'actual_cli_processes'=>1,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
