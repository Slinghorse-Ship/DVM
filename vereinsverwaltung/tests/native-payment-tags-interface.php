<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry,Integration\ManagerBridge};
use Kulturhus\Verein\{Finance,FinanceReports,PaymentTags,FinanceReportExport};
$db=TestSupport::db();SchemaRegistry::install($db);$ownPaymentTagProofDb=TestSupport::config()['database'];$checks=0;$key=static fn()=>bin2hex(random_bytes(16));$check=static function(bool$ok,string$label)use(&$checks):void{if(!$ok)throw new RuntimeException('FAIL '.$label);++$checks;echo 'PASS '.$label."\n";};
 // Recreate the exact preceding empty tag-schema boundary only in this fresh owned database.
 if($db->query('SELECT DATABASE()')->fetchColumn()!==$ownPaymentTagProofDb||!preg_match('/\Akh_native_[a-f0-9]{24}\z/D',$ownPaymentTagProofDb))throw new RuntimeException('Own migration probe boundary required.');foreach(['finance_payment_tag_assignments','finance_payment_tag_states','finance_payment_tag_events','finance_payment_tags']as$table){if((int)$db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn()!==0)throw new RuntimeException('Only own empty tag setup may be removed.');$db->exec('DROP TABLE `'.$table.'`');}$db->exec('DELETE FROM schema_migrations WHERE version>=128');
 $db->exec("INSERT INTO clubs VALUES('own-list-club','Own tag originals'),('own-report-foreign','Other tag originals');INSERT INTO actors(id,club_id,role,is_superuser)VALUES('own-list-admin','own-list-club','member',1),('own-list-foreign','own-report-foreign','member',1),('own-report-general','own-list-club','member',0)");$finance=new \Kulturhus\Verein\Finance($db,'own-list-admin');$tags=new \Kulturhus\Verein\PaymentTags($db,'own-list-admin');$bank=$finance->createAccount('Own original tag account','offline','0','2026-01-01');$entry=$finance->createEntry(['kind'=>'income','description'=>'Own complete payment source','counterparty'=>'Own original payer','category'=>'general','document_date'=>'2026-09-01','due_date'=>'2026-09-01','amount'=>'100'],$key());$finance->recordPayment($entry,1,$bank,'2026-09-01');$source=$db->query("SELECT id FROM finance_transactions WHERE club_id='own-list-club'")->fetchColumn();$originalMoney=$db->query('SELECT * FROM finance_transactions ORDER BY club_id,id')->fetchAll();\Kulturhus\Verein\Database::ensureContributionRates($db);$oldTables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$oldBusiness=array_values(array_diff($oldTables,['schema_migrations']));$beforeMigration=ownOriginalDatabaseHash($db,$oldBusiness,null,true);$oldVersions=$db->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll();$check(!$tags->available()&&$tags->catalogue()===[],'old schema reads show no fabricated tags or automatic migration');
 \Kulturhus\Verein\Database::migrate($db);$newTables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
 $added=array_values(array_diff($newTables,$oldTables));sort($added);
 $expected=['finance_payment_tag_assignments','finance_payment_tag_events','finance_payment_tag_states','finance_payment_tags'];
 $check($added===$expected&&!array_diff($oldTables,$newTables),'one additive migration adds exactly four tag tables');$check(ownOriginalDatabaseHash($db,$oldBusiness,null,true)===$beforeMigration&&array_slice($db->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll(),0,count($oldVersions))===$oldVersions,'filled old schema definitions whole rows and migration prefix remain exact');
 $allTables=$newTables;$oldAudit=(int)$db->query('SELECT COALESCE(MAX(sequence),0) FROM audit_events')->fetchColumn();$protected=static fn(string$table):array=>$table==='audit_events'?[' WHERE sequence<=?',[$oldAudit]]:['',[]];$beforeTags=ownOriginalDatabaseHash($db,$oldBusiness,$protected,true);$createKey=$key();$created=$tags->saveTag(null,0,'0',true,$createKey);$tag=$created['first'];$check($tag['name']==='0'&&(int)$tag['version']===1,'literal zero label is genuinely stored');$check($tags->saveTag(null,0,'0',true,$createKey)['event']===$created['event'],'accepted catalogue replay retains exact first and actor');
 $assignKey=$key();$first=$tags->assign($source,0,[$tag['id']=>1],$assignKey);$state=$tags->state($source);$check($state['version']===1&&array_column($state['tags'],'id')===[$tag['id']],'explicit metadata assignment records actual selected tag');$check($db->query('SELECT * FROM finance_transactions ORDER BY club_id,id')->fetchAll()===$originalMoney,'tag save changes no original payment cell or financial version');
 // A read of the payment tags must coexist with an unrelated writer of the same club.
 $cfg=TestSupport::config();
 $connect=static fn()=>\Kulturhus\Verein\Database::connect(
     'mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password']);
 $writer=$connect();$viewer=$connect();
 $writer->bindManagerClub('own-list-club');$viewer->bindManagerClub('own-list-club');
 $expectedHistory=$tags->history('transaction',$source);
 $writer->beginTransaction();
 try{
  $readPanel=(new PaymentTags($viewer,'own-list-admin'))->panel($source);
  $check($readPanel===$state+['history'=>$expectedHistory] && !$viewer->inTransaction() && $writer->inTransaction(),
      'one original tag panel retains exact history while the same club writer is occupied');
 }finally{$writer->rollBack();}
 $cleared=$tags->assign($source,1,[],$key());$replay=$tags->assign($source,0,[$tag['id']=>1],$assignKey);$check($tags->state($source)['version']===2&&$tags->state($source)['tags']===[]&&$replay['event']===$first['event']&&$replay['first']['tags'][0]['name']==='0','old accepted first stays separate from later consciously cleared current selection');
 $renamed=$tags->saveTag($tag['id'],1,'Own changed current tag',false,$key());$check($tags->saveTag(null,0,'0',true,$createKey)['first']['name']==='0'&&$tags->tag($tag['id'])['name']==='Own changed current tag','renamed current label never replaces accepted catalogue first');
 $failed=false;try{$tags->assign($source,2,[$tag['id']=>2],$key());}catch(DomainException$failure){$failed=$failure->getCode()===422;}$check($failed&&$tags->state($source)['version']===2,'inactive labels cannot be newly assigned and refusal preserves metadata');$tags->saveTag($tag['id'],2,'Own changed current tag',true,$key());$tags->assign($source,2,[$tag['id']=>3],$key());
 $check(ownOriginalDatabaseHash($db,$oldBusiness,$protected,true)===$beforeTags,'all metadata operations preserve every earlier whole business row definition source receipt allocation and audit prefix');
 $guarded=[];foreach(['UPDATE finance_payment_tag_events SET request_sha256=request_sha256','DELETE FROM finance_payment_tag_events']as$sql){try{$db->exec($sql);$guarded[]=false;}catch(PDOException$failure){$guarded[]=$failure->getCode()==='45000';}}$check($guarded===[true,true],'whole accepted tag event history rejects update and deletion');
 $db->beginTransaction();$db->exec("UPDATE clubs SET name='Own preceding tag caller work' WHERE id='own-list-club'");$caller=ownOriginalDatabaseHash($db,$allTables);$tags->state($source);$failed=false;try{$tags->saveTag(null,0,'Own caller rejected write',true,$key());}catch(DomainException$failure){$failed=$failure->getCode()===409;}$check($failed&&$db->inTransaction()&&ownOriginalDatabaseHash($db,$allTables)===$caller,'tag reads and refused writes preserve genuine caller ownership and all preceding work');$db->rollBack();
 $finance->reverse($entry,2,'2026-09-02','Own original reversal fixture');$counter=$db->query("SELECT id FROM finance_transactions WHERE club_id='own-list-club' AND reversal_of IS NOT NULL")->fetchColumn();$moneyBeforeRead=ownOriginalDatabaseHash($db,$allTables);$inherited=$tags->state($counter);$check($inherited['inherited']&&$inherited['transaction_id']===$source&&array_column($inherited['tags'],'id')===[$tag['id']],'automatic counter movement reads the exact original payment label set');$failed=false;try{$tags->assign($counter,0,[$tag['id']=>3],$key());}catch(DomainException$failure){$failed=$failure->getCode()===422;}$check($failed&&ownOriginalDatabaseHash($db,$allTables)===$moneyBeforeRead,'automatic counter refuses a divergent independently assigned label set without any row change');
 $failed=false;try{(new \Kulturhus\Verein\PaymentTags($db,'own-list-foreign'))->state($source);}catch(DomainException$failure){$failed=$failure->getCode()===404;}$check($failed,'another club cannot read known payment metadata');$failed=false;try{(new \Kulturhus\Verein\PaymentTags($db,'own-report-general'))->catalogue();}catch(DomainException$failure){$failed=$failure->getCode()===403;}$check($failed,'current finance authority is required before catalogue access');
 $beforeRepeat=ownOriginalDatabaseHash($db,$allTables);\Kulturhus\Verein\Database::migrate($db);$check(ownOriginalDatabaseHash($db,$allTables)===$beforeRepeat,'repeat migration preserves all old and accepted new whole rows and definitions');
$db->exec("INSERT INTO actors(id,club_id,role,is_superuser)VALUES('own-list-reader','own-list-club','member',0),('own-outgoing-electronic-finance','own-list-club','member',0);INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,inventory_access,documents_access,settings_access,version)VALUES('own-list-club','own-tag-reader','Tag reader','','none','read','none','none',0,1),('own-list-club','own-tag-writer','Tag writer','','none','write','none','none',0,1);INSERT INTO settings_role_assignments VALUES('own-list-reader','own-list-club','own-tag-reader',1),('own-outgoing-electronic-finance','own-list-club','own-tag-writer',1)");
$reports=new FinanceReports($db,'own-list-admin');$makePayment=static function(string$kind,string$amount,string$description)use($finance,$bank,$key,$db):string{$entry=$finance->createEntry(['kind'=>$kind,'description'=>$description,'counterparty'=>'Own literal tag payer','category'=>'general','document_date'=>'2026-09-10','due_date'=>'2026-09-10','amount'=>$amount],$key());$finance->recordPayment($entry,1,$bank,'2026-09-10');$q=$db->prepare('SELECT transaction_id FROM finance_allocations WHERE club_id=? AND entry_id=?');$q->execute(['own-list-club',$entry]);return$q->fetchColumn();};
$incomeSource=$makePayment('income','30','Own thirty tagged source');$expenseSource=$makePayment('expense','9','Own nine tagged source');$unlabelledSource=$makePayment('income','5','Own five unlabelled source');
$tagA=$tags->saveTag(null,0,'Own literal Einnahmen & Ausgaben <tag> "0"',true,$key())['first'];$tagB=$tags->saveTag(null,0,'Own shared report tag',true,$key())['first'];
$base=['from'=>'2026-09-01','to'=>'2026-09-30','account'=>$bank];$default=$reports->income($base);$tags->assign($incomeSource,0,[$tagA['id']=>1,$tagB['id']=>1],$key());$tags->assign($expenseSource,0,[$tagB['id']=>1],$key());
$check($reports->income($base)===$default&&$default['totals']===['income_cents'=>3500,'expense_cents'=>900,'result_cents'=>2600],'actual metadata preserves the exact complete raw report contract and all default financial values');
$one=$reports->income($base+['tags'=>[$tagA['id']]]);$both=$reports->income($base+['tags'=>[$tagA['id'],$tagB['id']]]);$check($one['totals']['result_cents']===3000&&$both['totals']===['income_cents'=>3000,'expense_cents'=>900,'result_cents'=>2100],'multiple real tags use any selection without doubling the shared thirty-euro payment');
$filtered=$reports->interfaceRead('journal',$base+['tags'=>[$tagB['id']]]);$check($filtered['signed_total_cents']===2100&&count($filtered['rows'])===2&&array_column($filtered['rows'][0]['tags']?[$filtered['rows'][0]]:[],'transaction_id')!==[],'actual journal includes real tag labels and the exact filtered cashflow');
$whole=$reports->income($base+['tags'=>[$tag['id']]]);$check($whole['totals']['result_cents']===0,'selected original and its automatic counter cancel exactly through inherited tags');
$dayLabels=$reports->interfaceRead('income',$base+['tags'=>[$tagB['id']]]);
$check($dayLabels['totals']===$both['totals']&&$dayLabels['rows'][0]['tags']===[$tagA['name'],$tagB['name']],
 'income lists shared labels once and retains the other label on a matching payment');
$byTransaction=array_column($filtered['rows'],'tags','transaction_id');
$check($byTransaction[$incomeSource]===[$tagA['name'],$tagB['name']]&&$byTransaction[$expenseSource]===[$tagB['name']],
 'journal keeps separate labels for both payments on the same date');
$counterDay=$reports->interfaceRead('income',['from'=>'2026-09-02','to'=>'2026-09-02','account'=>$bank,'tags'=>[$tag['id']]]);
$check($counterDay['totals']['result_cents']<0&&$counterDay['rows'][0]['tags']===[$tags->tag($tag['id'])['name']],
 'reversal alone inherits the current label even when its original is outside the interval');
$beforeRead=ownOriginalDatabaseHash($db,$allTables);$reports->interfaceRead('income',$base+['tags'=>[$tagB['id']]]);$tags->history('transaction',$incomeSource);$check(ownOriginalDatabaseHash($db,$allTables)===$beforeRead,'actual tagged report and original metadata history read no business writes');
$readerTags=new PaymentTags($db,'own-list-reader');$check(count($readerTags->catalogue())===3,'finance reader sees existing same-club labels');$denied=static function(callable$f,int$code,string$label)use($check):void{try{$f();}catch(DomainException$e){$check($e->getCode()===$code,$label);return;}throw new RuntimeException('Accepted '.$label);};
$denied(fn()=>$readerTags->assign($incomeSource,1,[],$key()),403,'read-only financial permission never writes tags');
$foreignTags=new PaymentTags($db,'own-list-foreign');$foreignTag=$foreignTags->saveTag(null,0,'Foreign secret tag',true,$key())['first'];$denied(fn()=>$reports->income($base+['tags'=>[$foreignTag['id']]]),422,'known foreign catalogue id never broadens report scope');
$denied(fn()=>$tags->saveTag(null,0,'OWN SHARED REPORT TAG',true,$key()),409,'case-insensitive duplicate label refuses without replacing originals');
$denied(fn()=>$tags->assign($incomeSource,0,[],$key()),409,'stale metadata version cannot clear a newer saved selection');
$other=TestSupport::db();$other->beginTransaction();try{$q=$other->prepare('SELECT id FROM finance_transactions WHERE club_id=? AND id=? FOR UPDATE');$q->execute(['own-list-club',$incomeSource]);$at=microtime(true);$denied(fn()=>$tags->assign($incomeSource,1,[],$key()),503,'independent raw PDO held money source refuses tag mutation promptly');$check(microtime(true)-$at<3,'actual source contention uses NOWAIT');}finally{$other->rollBack();}
$other->beginTransaction();try{$q=$other->prepare('SELECT id FROM finance_payment_tags WHERE club_id=? AND id=? FOR UPDATE');$q->execute(['own-list-club',$tagA['id']]);$at=microtime(true);$denied(fn()=>$tags->saveTag($tagA['id'],1,'Own conflicting rename',true,$key()),503,'independent raw PDO held catalogue row refuses competing rename');$check(microtime(true)-$at<3,'actual catalogue contention uses NOWAIT');}finally{$other->rollBack();}
$allBeforeFailure=ownOriginalDatabaseHash($db,$allTables);$db->exec("CREATE TRIGGER own_tag_failure BEFORE INSERT ON finance_payment_tag_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Owned exact tag rollback fixture'");try{$failed=false;try{$tags->assign($incomeSource,1,[],$key());}catch(PDOException$e){$failed=$e->getCode()==='45000';}$check($failed,'actual SQL event failure refuses metadata acceptance');}finally{$db->exec('DROP TRIGGER own_tag_failure');}$check(ownOriginalDatabaseHash($db,$allTables)===$allBeforeFailure,'failed SQL append rolls back the entire assignment state labels and audit');
final class OwnTagLostAcknowledgement extends PDO{public bool$fail=false;public function commit():bool{$result=parent::commit();if($this->fail){$this->fail=false;throw new PDOException('Owned committed response loss');}return$result;}}
$cfg=TestSupport::config();$lost=new OwnTagLostAcknowledgement('mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$lostTags=new PaymentTags($lost,'own-list-admin');$lostKey=$key();$lost->fail=true;$failed=false;try{$lostTags->assign($unlabelledSource,0,[$tagB['id']=>1],$lostKey);}catch(PDOException){$failed=true;}$accepted=$lostTags->assign($unlabelledSource,0,[$tagB['id']=>1],$lostKey);$check($failed&&$accepted['replayed']&&$tags->state($unlabelledSource)['version']===1,'real committed response loss resumes the exact first once without a second metadata event');$tags->assign($unlabelledSource,1,[],$key());
$writerTags=new PaymentTags($db,'own-outgoing-electronic-finance');$db->exec("UPDATE settings_roles SET finance_access='none' WHERE club_id='own-list-club' AND id='own-tag-writer'");$denied(fn()=>$writerTags->assign($incomeSource,1,[],$key()),403,'revoked current financial role refuses metadata writes');$db->exec("UPDATE settings_roles SET finance_access='write' WHERE club_id='own-list-club' AND id='own-tag-writer'");
$export=$reports->interfaceRead('income',$base+['tags'=>[$tagB['id']]]);$bytes=FinanceReportExport::xlsx($export);$file=tempnam(sys_get_temp_dir(),'own-tags-xlsx-');file_put_contents($file,$bytes);$zip=new ZipArchive();try{if($zip->open($file)!==true)throw new RuntimeException('Owned tag XLSX failed.');$xml=$zip->getFromName('xl/worksheets/sheet1.xml');$check(str_contains($xml,'Own shared report tag')&&str_contains($xml,'30.00')&&str_contains($xml,'9.00')&&str_contains($xml,'21.00')&&!str_contains($xml,'Foreign secret'),'actual tag XLSX contains literal names and exact selected thirty nine twenty-one');}finally{$zip->close();unlink($file);}
foreach(['own-list-admin','own-list-reader','own-list-foreign','own-report-general','own-outgoing-electronic-finance']as$actor)(new ManagerBridge($db,$actor,'native',static fn()=>null))->access()->user();
require dirname(__DIR__).'/src/Web/View.php';
$renderTags=static function(string$actor,string$locale,array$post=[],bool$compared=false)use($db,$incomeSource):array{$_GET=['view'=>'finance','tab'=>'bank','transaction'=>$incomeSource];$_POST=$post;$_SESSION=['actor'=>$actor,'csrf'=>'own-tag-form-csrf'];$finance=new Finance($db,$actor);$t=$finance->transactionDetail($incomeSource);$financeMatchSavedPost=$post;$paymentTagsCompared=$compared;$nativeAccess=(new ManagerBridge($db,$actor,'native',static fn()=>null))->access();(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->select($locale);ob_start();try{require dirname(__DIR__).'/views/Finance/Accounting/payment-tags.php';$html=ob_get_contents();}finally{ob_end_clean();}$dom=new DOMDocument();$previous=libxml_use_internal_errors(true);try{$dom->loadHTML('<?xml encoding="UTF-8">'.$html);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}return['html'=>$html,'xp'=>new DOMXPath($dom)];};
$tagViewTables=array_values(array_diff($allTables,['native_language_preferences']));$viewBefore=ownOriginalDatabaseHash($db,$tagViewTables);
foreach(['de','en']as$locale){$shown=$renderTags('own-list-admin',$locale);$check($shown['xp']->evaluate('string(//*[@data-payment-tags]/h2)')===($locale==='en'?'Payment tags':'Zahlungstags')&&str_contains($shown['html'],'Own literal Einnahmen &amp; Ausgaben &lt;tag&gt;'),'real tag view follows locale and escapes literal source labels '.$locale);$oldKey=$key();$body=['action'=>'payment-tags-assign','transaction_id'=>$incomeSource,'tag_version'=>'0','tag_key'=>$oldKey,'tag_choices'=>[$tagA['id']=>'1']];$shown=$renderTags('own-list-admin',$locale,$body);$check($shown['xp']->evaluate('string(//*[@data-payment-tags-assign]//*[@name="tag_key"]/@value)')===$oldKey&&$shown['xp']->evaluate('string(//*[@data-payment-tags-assign]//*[@name="tag_version"]/@value)')==='0'&&str_contains($shown['html'],$oldKey),'stale form retains whole original metadata version and request key '.$locale);$shown=$renderTags('own-list-admin',$locale,$body,true);$check($shown['xp']->evaluate('string(//*[@data-payment-tags-assign]//*[@name="tag_key"]/@value)')!==$oldKey&&$shown['xp']->evaluate('string(//*[@data-payment-tags-assign]//*[@name="tag_version"]/@value)')==='1'&&str_contains($shown['html'],$oldKey),'conscious compare creates a separate new intent while old original remains visible '.$locale);$body['tag_choices']=['whole'=>['nested'=>'Own unsupported whole tag selection']];$shown=$renderTags('own-list-admin',$locale,$body);$check($shown['xp']->query('//*[@data-payment-tags-assign]/fieldset[@disabled]')->length===1&&str_contains($shown['html'],'Own unsupported whole tag selection'),'unsupported nested choice remains whole and requires explicit reopening '.$locale);$shown=$renderTags('own-list-reader',$locale);$check($shown['xp']->query('//form')->length===0&&str_contains($shown['html'],'Own literal Einnahmen'),'actual tag view exposes no write form to finance reader '.$locale);}
$renderTagReport=static function(string$type)use($db,$base,$tagB):array{$_GET=['view'=>'finance','tab'=>'reports','report_type'=>$type]+$base+['tags'=>[$tagB['id']]];$_POST=[];$_SESSION=['actor'=>'own-list-admin','csrf'=>'own-tag-report-csrf'];ob_start();try{require dirname(__DIR__).'/views/Finance/Accounting/finance-reports.php';$html=ob_get_contents();}finally{ob_end_clean();}$dom=new DOMDocument();$previous=libxml_use_internal_errors(true);try{$dom->loadHTML('<?xml encoding="UTF-8">'.$html);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}return['html'=>$html,'xp'=>new DOMXPath($dom)];};
foreach(['income','journal']as$type){$shown=$renderTagReport($type);$columns=$shown['xp']->query('//table/thead/tr/th')->length;$rows=$shown['xp']->query('//tr[@data-report-row]');$proper=true;foreach($rows as$row)$proper=$proper&&$shown['xp']->query('./td',$row)->length===$columns&&str_contains($shown['xp']->evaluate('string(./td[last()])',$row),'Own shared report tag');$check($proper&&$rows->length>0,'actual '.$type.' table retains complete matching server-rendered header cells and literal tag values without JavaScript');}
$check(ownOriginalDatabaseHash($db,$tagViewTables)===$viewBefore,'all actual tag form correction comparison and reader views preserve every whole business table and schema');
// An independently recorded bank return keeps its own metadata when linked later.
$tagC=$tags->saveTag(null,0,'Own existing payment original tag',true,$key())['first'];$tagD=$tags->saveTag(null,0,'Own independently recorded return tag',true,$key())['first'];$returnEntry=$finance->createEntry(['kind'=>'income','amount'=>'12','description'=>'Own later linked twelve-euro original','category'=>'general','document_date'=>'2026-09-15','due_date'=>'2026-09-15'],$key());$finance->recordPayment($returnEntry,1,$bank,'2026-09-15');$q=$db->prepare('SELECT transaction_id FROM finance_allocations WHERE club_id=? AND entry_id=?');$q->execute(['own-list-club',$returnEntry]);$returnOriginal=$q->fetchColumn();$actualReturn=$finance->createTransaction(['account'=>$bank,'booked_on'=>'2026-09-16','direction'=>'expense','amount'=>'12','description'=>'Own independently recorded bank return'],$key());$tags->assign($returnOriginal,0,[$tagC['id']=>1],$key());$returnAccepted=$tags->assign($actualReturn,0,[$tagD['id']=>1],$key());$returnHistory=$tags->history('transaction',$actualReturn);$finance->reverse($returnEntry,2,'2026-09-16','Own actual independently recorded bank return linked later',$actualReturn,(int)$finance->transactionDetail($actualReturn)['version']);
$actualReturnState=$tags->state($actualReturn);$check(!$actualReturnState['inherited']&&$actualReturnState['transaction_id']===$actualReturn&&array_column($actualReturnState['tags'],'id')===[$tagD['id']],'linking an already recorded actual return preserves its own whole-payment tags instead of hiding them behind the original');$check($tags->history('transaction',$actualReturn)===$returnHistory&&$tags->receipt($returnAccepted['event']['id'],$actualReturn)===$returnAccepted['event'],'already recorded actual return keeps its own exact accepted tag first and history after financial linking');
$originalTagged=$reports->income($base+['tags'=>[$tagC['id']]]);$returnTagged=$reports->income($base+['tags'=>[$tagD['id']]]);$check($originalTagged['totals']['result_cents']===1200&&$returnTagged['totals']['result_cents']===-1200&&$reports->income($base+['tags'=>[$tagC['id'],$tagD['id']]])['totals']['result_cents']===0,'independently tagged original and actual return filter their real separate twelve-euro movements and cancel together exactly');
$returnJournal=$reports->interfaceRead('journal',$base+['tags'=>[$tagD['id']]]);$check(count($returnJournal['rows'])===1&&$returnJournal['signed_total_cents']===-1200&&$returnJournal['rows'][0]['tags']===[$tagD['name']],'journal labels the already recorded linked return from its own actual metadata');
$returnFinancialBefore=$db->query('SELECT * FROM finance_transactions ORDER BY club_id,id')->fetchAll();$tags->assign($actualReturn,1,[$tagC['id']=>1,$tagD['id']=>1],$key());$check($db->query('SELECT * FROM finance_transactions ORDER BY club_id,id')->fetchAll()===$returnFinancialBefore&&count($tags->state($actualReturn)['tags'])===2,'already recorded linked return remains independently tag-editable without any financial version amount source or allocation change');
if(getenv('DVM_PAYMENT_TAG_BROWSER')==='1')require __DIR__.'/support/payment-tags-interface-browser-fixture.php';
// Verify the bound manager path independently of the unscoped migration fixture.
(static function()use($connect,$key,$check,$denied,$bank,$foreignTag,$source,$counter):void{
 $editor=$connect();$other=$connect();
 foreach([$editor,$other] as $db)$db->bindManagerClub('own-list-club');
 $f=new Finance($editor,'own-list-admin');
 $tags=new PaymentTags($editor,'own-list-admin');
 $foreign=new PaymentTags($connect(),'own-list-foreign');
 $id=$f->createTransaction(['account'=>$bank,'direction'=>'income','amount'=>'17.41',
    'description'=>'Synthetic tag batches','booked_on'=>'2026-09-10'],$key());
 $choices=[];
 for($i=0;$i<21;$i++){
  $label=$tags->saveTag(null,0,'Batch label '.$i,true,$key())['first'];
  $choices[$label['id']]=1;
 }
 $first=array_slice($choices,0,20,true);
 $second=array_slice($choices,1,20,true);
 $stats=static fn()=>$editor->query("SHOW SESSION STATUS WHERE Variable_name IN
   ('Com_select','Com_insert','Handler_delete')")->fetchAll(PDO::FETCH_KEY_PAIR);
 $other->beginTransaction();
 try{
  $held=$other->prepare('SELECT id FROM finance_payment_tags WHERE club_id=? AND id=? FOR UPDATE NOWAIT');
  $held->execute(['own-list-club',array_key_last($choices)]);
  $start=$stats();
  $accepted=$tags->assign($id,0,$first,$key());
  $after=$stats();
  $check($other->inTransaction()&&!$editor->inTransaction()&&count($accepted['first']['tags'])===20,
   'twenty tags save while a club writer and an unrelated tag are occupied');
  $check($after['Com_select']-$start['Com_select']<=18 && $after['Com_insert']-$start['Com_insert']===4,
   'twenty labels need one catalogue read and one batch insert');
  $denied(fn()=>$tags->assign($id,1,$second,$key()),503,'a blocked choice stops the whole batch');
  $check(!$editor->inTransaction() && $tags->state($id)['version']===1,'blocked choice releases the source with no partial changes');
 }finally{$other->rollBack();}
 $other->beginTransaction();
 try{
  $held=$other->prepare('SELECT version FROM finance_payment_tag_states WHERE club_id=? AND transaction_id=? FOR UPDATE NOWAIT');
  $held->execute(['own-list-club',$id]);
  $at=microtime(true);
  $denied(fn()=>$tags->assign($id,1,$second,$key()),503,'a locked selection does not wait for a redundant state insert');
  $check(microtime(true)-$at<3 && !$editor->inTransaction(),'the selection conflict promptly releases all row locks');
 }finally{$other->rollBack();}
 $denied(fn()=>$tags->assign($id,1,[$foreignTag['id']=>1],$key()),404,'another club cannot supply even one selected label');
 $denied(fn()=>$tags->assign($id,1,$choices,$key()),422,'twenty-one choices cannot enter a single assignment');
 $stale=$second;$stale[array_key_last($stale)]=2;
 $denied(fn()=>$tags->assign($id,1,$stale,$key()),409,'one stale label prevents all changes');
 $retry=$key();
 $start=$stats();
 $saved=$tags->assign($id,1,$second,$retry);
 $after=$stats();
 $check($after['Handler_delete']-$start['Handler_delete']===1 && count($saved['first']['tags'])===20,
  'one changed tag leaves the nineteen retained links intact');
 for($i=2;$i<22;$i++)$tags->assign($id,$i,$i%2?$second:$first,$key());
 $page=$tags->historyPage('transaction',$id);
 $check(count($page['rows'])===10 && $page['newer']===0 && $page['older']===12,'tag history loads only ten recent versions');
 $tags->assign($id,22,[],$key());
 $older=$tags->historyPage('transaction',$id,(string)$page['older']);
 $last=$tags->historyPage('transaction',$id,(string)$older['older']);
 $check($last['older']===0 && $last['newer']===12 && $older['newer']===22
   && array_map('intval',array_column([...$page['rows'],...$older['rows'],...$last['rows']],'result_version'))===range(22,1),
   'a newer saved selection does not shift older pages or hide a prior version');
 $check($tags->assign($id,1,$second,$retry)['event']===$saved['event'] && $tags->state($id)['version']===23
   && count($tags->history('transaction',$id))===23,'an exact old submission never reactivates cleared labels or creates another event');
 $check($tags->historyPage('transaction',$counter)===$tags->historyPage('transaction',$source),
   'a reversal uses only the history of the original selection');
 $denied(fn()=>$foreign->historyPage('transaction',$id),404,'another club cannot read a known tag history page');
 $denied(fn()=>$tags->historyPage('transaction',$id,'-1'),422,'invalid history cursor is rejected');
 $denied(fn()=>$tags->historyPage('transaction',$id,'24'),422,'a future revision cannot become a history page');
})();
require __DIR__.'/support/payment-tag-catalogue-concurrency.php';
checkPaymentTagCatalogue($db,$connect,$check,$denied,$key);
echo json_encode(['suite'=>'native-payment-tags-interface','checks'=>$checks,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
