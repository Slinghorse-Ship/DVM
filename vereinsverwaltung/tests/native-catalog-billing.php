<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Verein\Settings\BillingInput;
use Kulturhus\Native\{TestSupport};use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Settings,Registry,Finance,CatalogBilling,Database,ContributionRates,DocumentCatalog};
$db=TestSupport::db();
if(($argv[1]??'')==='worker'){$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);try{$ids=(new Finance($db,'own-price-admin'))->createCatalogCharges($input['items'],$input['day'],$input['due'],'full',null,$input['key']);echo json_encode(['ids'=>$ids],JSON_THROW_ON_ERROR);}catch(DomainException $e){echo json_encode(['denied'=>$e->getMessage()],JSON_THROW_ON_ERROR);}exit;}
Kulturhus\Native\Installer\SchemaRegistry::install($db);$n=0;
$check=static function(bool $ok,string $label)use(&$n){if(!$ok)throw new RuntimeException($label);++$n;echo 'PASS '.$label."\n";};
foreach(['2026-12-31T22:59:59Z'=>['2026-12-31','2027-01-31'],'2026-12-31T23:00:00Z'=>['2027-01-01','2027-02-01']] as $instant=>[$date,$due]){
    $draft=BillingInput::fromQuery('services',[],new DateTimeImmutable($instant));
    $check($draft['data']['date']===$date&&$draft['data']['due']===$due,'billing defaults follow Berlin at '.$instant);
}
$historical=BillingInput::fromQuery('rates',['billing_date'=>'2026-12-31','billing_due'=>'2027-01-20','billing_day'=>'2026-12-15'],new DateTimeImmutable('2026-12-31T23:00:00Z'));
$check($historical['data']===['date'=>'2026-12-31','due'=>'2027-01-20','mode'=>'full','price_day'=>'2026-12-15'],'preserve explicit billing, due and pricing dates at year change');
$deny=static function(callable $f,string $label)use($check){try{$f();}catch(DomainException){$check(true,$label);return;}throw new RuntimeException($label);};
Db::run($db,"INSERT INTO clubs VALUES('own-catalog-a','Own billing A'),('own-catalog-b','Own billing B')");
foreach(['own-price-admin'=>'own-catalog-a','own-price-other'=>'own-catalog-b']as$actor=>$club)Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,?,'members',1)",[$actor,$club]);Database::ensureContributionRates($db);
$settings=new Settings($db,'own-price-admin');$registry=new Registry($db,'own-price-admin');$finance=new Finance($db,'own-price-admin');$billing=new CatalogBilling($db,'own-price-admin');$today=date('Y-m-d');$due=Finance::contributionDueDate($today);
$person=$registry->saveContact(null,0,'person','Own billing person','own-billing@example.invalid','Own original address',['birthday'=>'2000-01-01']);$member=$registry->addMembership($person,'','aktiv','2020-01-01',false);
$make=static function(string $name,string $interval='month',string $amount='29.00',string $tax='0')use($settings,$person,$db){$data=array_replace(Settings::catalogDefaults('service'),['name'=>$name,'amount'=>$amount,'interval'=>$interval,'tax_rate'=>$tax,'active'=>true]);$catalog=$settings->saveCatalog('',0,'service',$data);$settings->assign($catalog,$person,'2020-01-01','');$assignment=Db::run($db,'SELECT id FROM catalog_assignments WHERE catalog_id=?',[$catalog])->fetchColumn();return compact('catalog','assignment','data');};
$first=$make('Own recurring monthly');$second=$make('Own recurring taxable','month','119.00','19');$rollbackSource=$make('Own atomic rollback');$concurrent=$make('Own parallel original');$lost=$make('Own accepted COMMIT');$future=$make('Own next interval');$once=$make('Own one time','once','25.00');
$items=static fn(array $quotes)=>array_map(static fn($q)=>['assignment_id'=>$q['assignment_id'],'fingerprint'=>$q['fingerprint']],$quotes);
$q=$billing->review([$first['assignment'],$second['assignment']],$today);$check(array_column($q,'amount_cents')===[2900,11900]&&array_column($q,'charge')===[null,null],'actual reviewed monthly quotes retain independent gross prices');$check((int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===0,'review creates no financial entry, delivery or payment');
$key=str_repeat('a',32);$ids=$finance->createCatalogCharges($items($q),$today,$due,'full',null,$key);$check(count($ids)===2&&count(array_unique($ids))===2,'explicit reviewed batch creates two distinct actual receipts');
$rows=Db::run($db,'SELECT * FROM finance_entries ORDER BY amount_cents')->fetchAll();$positions=Db::run($db,'SELECT gross_cents,tax_cents,tax_rate FROM accounting_positions ORDER BY gross_cents')->fetchAll();$check(array_column($rows,'amount_cents')===[2900,11900]&&(int)$positions[1]['tax_cents']===1900&&(int)$positions[1]['tax_rate']===19,'actual original positions book reviewed gross tariff and independently expected nineteen euro tax');
$check(array_unique(array_column($rows,'counterparty'))===['Own billing person']&&array_unique(array_column($rows,'document_date'))===[$today]&&array_unique(array_column($rows,'due_date'))===[$due],'actual invoice recipient, document date and explicit payment term are retained');
$all=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$after=ownOriginalDatabaseHash($db,$all);$check($finance->createCatalogCharges($items($q),$today,$due,'full',null,$key)===$ids&&ownOriginalDatabaseHash($db,$all)===$after,'exact accepted request replay returns original receipts without changing any complete row');
$deny(fn()=>$finance->createCatalogCharges($items(array_reverse($q)),$today,$due,'full',null,$key),'changed order cannot repurpose accepted original request key');$deny(fn()=>$finance->createCatalogCharges($items($q),$today,date('Y-m-d',strtotime($due.' +1 day')),'full',null,$key),'changed due date cannot repurpose an accepted key');
$review=$billing->review([$first['assignment']],$today);$check($review[0]['charge']['entry_id']===$ids[0],'review displays the already accepted original period receipt');$deny(fn()=>$finance->createCatalogCharges($items($review),$today,$due,'full',null,str_repeat('b',32)),'new key cannot create a second charge for an already billed period');
$changed=$first['data'];$changed['interval']='year';$settings->saveCatalog($first['catalog'],1,'service',$changed);$overlap=$billing->review([$first['assignment']],$today);$check($overlap[0]['charge']['entry_id']===$ids[0],'changed month-to-year tariff still identifies overlapping original period');$deny(fn()=>$finance->createCatalogCharges($items($overlap),$today,$due,'full',null,str_repeat('c',32)),'changed tariff interval cannot rebill overlapping months');$check($finance->createCatalogCharges($items($q),$today,$due,'full',null,$key)===$ids,'accepted exact retry survives current tariff change without rewriting original quote');
$stale=$billing->review([$rollbackSource['assignment']],$today);$change=$rollbackSource['data'];$change['amount']='31.00';$settings->saveCatalog($rollbackSource['catalog'],1,'service',$change);$deny(fn()=>$finance->createCatalogCharges($items($stale),$today,$due,'full',null,str_repeat('d',32)),'changed source version rejects the previously reviewed price before writing');
$valid=$billing->review([$rollbackSource['assignment'],$lost['assignment']],$today);$db->exec("CREATE TRIGGER own_billing_failure BEFORE INSERT ON native_catalog_charges FOR EACH ROW BEGIN IF NEW.ordinal=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Own injected second ledger failure'; END IF; END");$original=ownOriginalDatabaseHash($db,$all);try{$finance->createCatalogCharges($items($valid),$today,$due,'full',null,str_repeat('e',32));throw new RuntimeException('Expected own trigger failure');}catch(PDOException){$check(ownOriginalDatabaseHash($db,$all)===$original,'failure after real receipt insertion rolls back its ledger, positions, number and audit together');}finally{$db->exec('DROP TRIGGER own_billing_failure');}
$cfg=TestSupport::config();$fault=new class($cfg)extends PDO{public function __construct(array $c){parent::__construct('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);}public function commit():bool{parent::commit();throw new PDOException('Own accepted billing acknowledgement lost');}};
$lostQuote=$billing->review([$lost['assignment']],$today);$lostKey=str_repeat('f',32);try{(new Finance($fault,'own-price-admin'))->createCatalogCharges($items($lostQuote),$today,$due,'full',null,$lostKey);throw new RuntimeException('Expected lost acknowledgement');}catch(PDOException){$check(!$fault->inTransaction(),'actual accepted lost COMMIT acknowledgement remains committed rather than attempting destructive rollback');}
$accepted=Db::run($db,'SELECT entry_id FROM native_catalog_charges WHERE batch_key=?',[$lostKey])->fetchColumn();$before=ownOriginalDatabaseHash($db,$all);$check($finance->createCatalogCharges($items($lostQuote),$today,$due,'full',null,$lostKey)===[$accepted]&&ownOriginalDatabaseHash($db,$all)===$before,'accepted lost COMMIT retry returns the one original and preserves all complete rows');
$runPair=static function(array $inputs)use($check){$workers=[];foreach($inputs as$in){$p=proc_open([...TestSupport::phpCommand(),__FILE__,'worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('Worker missing');$workers[]=[$p,$pipes,$in];}foreach($workers as[$p,$pipes,$in]){fwrite($pipes[0],json_encode($in,JSON_THROW_ON_ERROR));fclose($pipes[0]);}$out=[];foreach($workers as[$p,$pipes]){$text=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0||$err!=='')throw new RuntimeException('Own billing worker failed: '.$err);$out[]=json_decode($text,true,512,JSON_THROW_ON_ERROR);}return$out;};
$parallel=$billing->review([$concurrent['assignment']],$today);$in=['items'=>$items($parallel),'day'=>$today,'due'=>$due,'key'=>str_repeat('1',32)];$race=$runPair([$in,$in]);$check($race[0]['ids']===$race[1]['ids']&&count($race[0]['ids'])===1,'two actual parallel PHP processes return the same accepted receipt for the same request');
$futureQuote=$billing->review([$future['assignment']],$today);$in=['items'=>$items($futureQuote),'day'=>$today,'due'=>$due,'key'=>str_repeat('2',32)];$race=$runPair([$in,array_replace($in,['key'=>str_repeat('3',32)])]);$check(count(array_filter($race,fn($r)=>isset($r['ids'])))===1&&count(array_filter($race,fn($r)=>isset($r['denied'])))===1,'two distinct concurrent keys produce one original charge and one explicit period conflict');
$previous=(new DateTimeImmutable($today))->modify('first day of previous month')->format('Y-m-d');$previousQuote=$billing->review([$concurrent['assignment']],$previous);$previousIds=$finance->createCatalogCharges($items($previousQuote),$previous,$due,'full',null,str_repeat('4',32));$currentIds=Db::run($db,'SELECT entry_id FROM native_catalog_charges WHERE batch_key=?',[str_repeat('1',32)])->fetchAll(PDO::FETCH_COLUMN);$check($previousIds!==$currentIds&&count($previousIds)===1,'different nonoverlapping recurring calendar period has its own once-only charge');
$one=$billing->review([$once['assignment']],$today);$oneId=$finance->createCatalogCharges($items($one),$today,$due,'full',null,str_repeat('5',32));$again=$billing->review([$once['assignment']],$previous);$check($again[0]['charge']['entry_id']===$oneId[0],'one-time assignment stays billed once regardless of later billing date');
$rates=ContributionRates::all($db,'own-catalog-a');$settings->assign($rates['single']['id'],$person,'2020-01-01','');$linked=Db::run($db,'SELECT id FROM catalog_assignments WHERE catalog_id=?',[$rates['single']['id']])->fetchColumn();$deny(fn()=>$billing->review([$linked],$today),'linked statutory annual rate cannot be charged through additional tariff billing');
$deny(fn()=>(new CatalogBilling($db,'own-price-other'))->review([$concurrent['assignment']],$today),'another club cannot read or bill owned assignment');foreach(['read'=>['read','read'],'limited'=>['none','write']]as$name=>$access){$actor='own-billing-'.$name;Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,'own-catalog-a','members',0)",[$actor]);Db::run($db,'INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version) VALUES(?,?,?,?,?,?,0,1)',['own-catalog-a',$actor,'Own '.$name,'',$access[0],$access[1]]);Db::run($db,'INSERT INTO settings_role_assignments VALUES(?,?,?,1)',[$actor,'own-catalog-a',$actor]);}
$deny(fn()=>(new Finance($db,'own-billing-read'))->createCatalogCharges($items($q),$today,$due,'full',null,$key),'current reader cannot replay a write even with exact accepted request');$deny(fn()=>(new CatalogBilling($db,'own-billing-limited'))->review([$first['assignment']],$today),'finance-only role cannot disclose personal assignment prices');
foreach([[],[$first['assignment'],$first['assignment']],array_fill(0,7,$first['assignment']),['bad']]as$bad)$deny(fn()=>CatalogBilling::items($bad),'malformed, empty, duplicate or excessive assignment selection is rejected');$deny(fn()=>CatalogBilling::items(['bad'],true),'malformed item shape produces a correctable domain error');
$prorated=$make('Own leap-month billing');Db::run($db,'UPDATE catalog_assignments SET starts_on=?,ends_on=? WHERE id=?',['2024-02-15','2024-02-29',$prorated['assignment']]);$proratedQuote=$billing->review([$prorated['assignment']],'2024-02-20','days');$proratedIds=$finance->createCatalogCharges($items($proratedQuote),'2024-02-20','2024-03-20','days',null,str_repeat('6',32));$check((int)Db::run($db,'SELECT amount_cents FROM finance_entries WHERE id=?',[$proratedIds[0]])->fetchColumn()===1500,'actual explicitly prorated leap-month booking retains fifteen of twenty-nine days and fifteen euros');
Db::run($db,"UPDATE actors SET active=0 WHERE id='own-price-admin'");$deny(fn()=>$finance->createCatalogCharges($items($q),$today,$due,'full',null,$key),'current actor suspension also rejects an exact accepted write replay');Db::run($db,"UPDATE actors SET active=1 WHERE id='own-price-admin'");
$check((int)$db->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM contribution_deliveries')->fetchColumn()===0,'actual local billing creates no bank transaction or automatic member invoice delivery');
$collision=$make('Own independent manual receipt namespace');$collisionKey=str_repeat('7',32);$legacyKey=substr(hash('sha256','catalog-charge:own-catalog-a:'.$collisionKey.':0'),0,32);$manualId=$finance->createEntry(['kind'=>'income','description'=>'Own earlier manual receipt','counterparty'=>'Own original unrelated recipient','category'=>'general','amount'=>'1.00','document_date'=>$today,'due_date'=>$due],$legacyKey);$manualOriginal=$finance->entry($manualId);$collisionQuote=$billing->review([$collision['assignment']],$today);$collisionIds=$finance->createCatalogCharges($items($collisionQuote),$today,$due,'full',null,$collisionKey);$check($collisionIds!==[$manualId]&&(int)$finance->entry($collisionIds[0])['amount_cents']===2900,'pre-existing manual request key cannot be adopted as a different reviewed tariff charge');$check($finance->entry($manualId)===$manualOriginal,'whole earlier manual receipt remains unchanged when the reviewed tariff charge is created');
// Simulate a random charge ID colliding with a different receipt just before reservation.
final class OwnChargeCollisionStatement extends PDOStatement
{
    protected function __construct(private PDO $db,private object $probe){}
    public function execute(?array $params=null):bool
    {
        if(str_contains($this->queryString,'SELECT n.next_number,e.id,')&&!$this->probe->fired){
            [$key,$club]=$params;
            if(!$this->db->inTransaction()||$club!=='own-catalog-a'||!preg_match('/^[a-f0-9]{32}$/D',$key))
                throw new RuntimeException('Expected a private receipt key in the billing transaction');
            $update=$this->db->prepare('UPDATE finance_entries SET request_key=? WHERE club_id=? AND id=?');
            $update->execute([$key,$club,$this->probe->manual]);
            if($update->rowCount()!==1)throw new RuntimeException('Expected one collision row');
            $this->probe->fired=true;
        }
        return parent::execute($params);
    }
}
$target=$make('Own private charge key collision');
$reviewed=$billing->review([$target['assignment']],$today);
$probe=(object)['manual'=>$manualId,'fired'=>false];
$conflict=TestSupport::db();
$conflict->setAttribute(PDO::ATTR_STATEMENT_CLASS,[OwnChargeCollisionStatement::class,[$conflict,$probe]]);
$beforeConflict=ownOriginalDatabaseHash($db,$all);
$rejected=false;
try{
    $unexpected=(new Finance($conflict,'own-price-admin'))->createCatalogCharges($items($reviewed),$today,$due,'full',null,bin2hex(random_bytes(16)));
    throw new LogicException($unexpected===[$manualId]
        ?'Private tariff key collision returned the unrelated manual receipt'
        :'Expected billing to abort on a private key collision');
}catch(RuntimeException $failure){
    $rejected=$failure->getMessage()==='Interne Belegkennung bereits vergeben.';
}
$check($probe->fired&&$rejected&&!$conflict->inTransaction(),'fresh tariff key collision cannot adopt a manual receipt');
$check(ownOriginalDatabaseHash($db,$all)===$beforeConflict&&$finance->entry($manualId)===$manualOriginal,
    'private charge key collision rolls back every change including counters and audit');
if(getenv('DVM_CATALOG_BILLING_BROWSER')==='1'){
 $browserA=$make('Own browser billing A','month','13.00');$browserB=$make('Own browser billing B','month','19.00');require __DIR__.'/support/catalog-pricing-browser-fixture.php';$browser=ownCatalogPricingBrowser($db,['billing_a'=>$browserA['assignment'],'billing_b'=>$browserB['assignment']]);
 // The four browser receipts consume four entry numbers. Verify every counter explicitly.
 $counters=static fn():array=>$db->query('SELECT * FROM number_counters ORDER BY club_id,kind')->fetchAll(PDO::FETCH_ASSOC);
 $expected=$counters();
 $firstNumber=0;
 foreach($expected as $index=>$row){
     if($row['club_id']==='own-catalog-a'&&$row['kind']==='entry'){
         $firstNumber=(int)$row['next_number'];
         $expected[$index]['next_number']=$firstNumber+4;
     }
 }
 $tables=array_values(array_diff($all,['native_auth_sessions','number_counters']));
 $keys=[];foreach($tables as$table){$columns=Db::run($db,"SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION",[$table])->fetchAll(PDO::FETCH_COLUMN);$values=$db->query('SELECT `'.implode('`,`',$columns).'` FROM `'.$table.'`')->fetchAll(PDO::FETCH_NUM);$keys[$table]=compact('columns','values');}$filter=static function(string $table)use($keys){$k=$keys[$table];if(!$k['values'])return[' WHERE 0=1',[]];$args=[];foreach($k['values']as$row)array_push($args,...$row);return[' WHERE (`'.implode('`,`',$k['columns']).'`) IN ('.implode(',',array_fill(0,count($k['values']),'('.implode(',',array_fill(0,count($k['columns']),'?')).')')).')',$args];};$before=ownOriginalDatabaseHash($db,$tables,$filter);$count=(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn();
 try{$p=proc_open(['node',__DIR__.'/catalog-billing-browser.mjs'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);while(($line=fgets($pipes[1]))!==false)echo$line;fclose($pipes[1]);if(proc_close($p)!==0)throw new RuntimeException('Actual billing browser failed');$check((int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===$count+4,'actual JS and plain reviewed two-item batches create exactly four local original receipts');
 $numbers=Db::run($db,"SELECT e.number FROM native_catalog_charges c
     JOIN finance_entries e ON e.club_id=c.club_id AND e.id=c.entry_id
     WHERE c.club_id='own-catalog-a' AND c.assignment_id IN (?,?) ORDER BY e.number",[$browserA['assignment'],$browserB['assignment']]);
 $check($firstNumber>0&&$counters()===$expected&&array_map('intval',$numbers->fetchAll(PDO::FETCH_COLUMN))===range($firstNumber,$firstNumber+3),
     'four consecutive original numbers advance only the issuing club entry counter');
 $check(ownOriginalDatabaseHash($db,$tables,$filter)===$before,'actual browser billing preserves every earlier whole original database row');}finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);}
}
// Separate clubs and a real insert trigger simulate a source registered before the creation audit.
(static function(PDO $db,callable $check):void{
    $key=static fn()=>bin2hex(random_bytes(16));
    $db->exec("INSERT INTO clubs VALUES('a','Own'),('b','Other');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin-a','a','member',1),('admin-b','b','member',1)");
    $finance=new Finance($db,'admin-a');
    $today=date('Y-m-d');
    $data=['kind'=>'income','description'=>'  Prüfung 42  ','counterparty'=>'Own','category'=>'general','amount'=>'1.00','document_date'=>$today,'due_date'=>$today];
    $root=DocumentCatalog::folder($db,'a',['Finanzen'],'finance');
    $db->prepare("UPDATE document_folders SET admission_only=1 WHERE club_id='a' AND id=?")->execute([$root]);
    $foreign=DocumentCatalog::folder($db,'b',['Other'],'finance');
    $existing=DocumentCatalog::folder($db,'a',['Original'],'finance');
    $read=static function($id)use($db){
     $q=$db->prepare("SELECT s.*,f.admission_only FROM document_sources s JOIN document_folders f ON f.club_id=s.club_id AND f.id=s.folder_id WHERE s.club_id='a' AND source_type='entry' AND source_id=?");
     $q->execute([$id]);return $q->fetch();
    };
    $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $hash=static fn()=>ownOriginalDatabaseHash($db,$tables);
    $db->exec("CREATE TRIGGER foreign_source AFTER INSERT ON finance_entries FOR EACH ROW
     INSERT INTO document_sources VALUES('b','entry',NEW.id,'Foreign','2025-01-01','finance','$foreign',1)");
    $token=$key();
    $id=$finance->createEntry($data,$token);
    $doc=$read($id);
    $check($doc&&$doc['folder_id']!==$foreign&&(int)$doc['admission_only']===1&&str_ends_with($doc['label'],' · Prüfung 42'),'new source uses normalized values and inherited restrictions despite same foreign ID');
    $before=$hash();
    $check($finance->createEntry($data,$token)===$id&&$hash()===$before,'exact replay preserves all rows and numbers');
    DocumentCatalog::register($db,'a','entry',$id);
    $check($read($id)===$doc&&$hash()===$before,'generic registration matches complete original source');
    $db->exec("CREATE TRIGGER prior_source AFTER INSERT ON finance_entries FOR EACH ROW
     INSERT INTO document_sources VALUES('a','entry',NEW.id,'Old','2025-01-01','finance','$existing',0)");
    $count=static fn()=>(int)$db->query('SELECT COUNT(*) FROM document_folders')->fetchColumn();
    $folderCount=$count();
    $next=$finance->createEntry($data,$key());
    $doc=$read($next);
    $check($doc['folder_id']===$existing&&(int)$doc['available']===1&& $count()===$folderCount&&str_ends_with($doc['label'],' · Prüfung 42'),'existing folder wins without creating orphan folders');
    $check((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE club_id='a' AND action='finance.entry.created'")->fetchColumn()===2,'one creation event per original');
    $before=$hash();
    try{
        $finance->createEntry($data,$key(),static function(){throw new RuntimeException('stop-after-audit');});
        throw new Exception('callback missing');
    }
    catch(RuntimeException $e){$check($e->getMessage()==='stop-after-audit'&&$hash()===$before,'late error rolls back document, entry, audit, foreign fixture, number and positions');}

    // Exercise both transaction modes. Reusing a named sibling must not
    // acquire a new lock on a busy parent. Creation must lock every ancestor.
    $editor=TestSupport::db();
    $path=['Finanzen','Protected branch','Level two','Level three','Level four'];
    $parents=[$root];
    for($i=2;$i<=count($path);$i++)$parents[]=DocumentCatalog::folder($db,'a',array_slice($path,0,$i),'finance');
    $parent=end($parents);
    $sibling=$key();
    $db->prepare("INSERT INTO document_folders(club_id,id,parent_id,name,scope) VALUES('a',?,?,'Existing receipt','finance')")->execute([$sibling,$parent]);
    $destination=static fn($name)=>\Kulturhus\Verein\DocumentProtection::receiptFolder($db,'a',$parent,$name);
    $busy=$editor->prepare("SELECT id FROM document_folders WHERE club_id='a' AND id=? FOR UPDATE NOWAIT");
    $timeout=(int)$db->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    try{
        foreach(['READ COMMITTED','REPEATABLE READ'] as $mode){
            $db->exec("SET TRANSACTION ISOLATION LEVEL $mode");
            $db->beginTransaction();
            $editor->beginTransaction();
            try{
                $busy->execute([$parent]);
                $check($destination('Existing receipt')===[$sibling,false],"existing sibling needs no busy ancestor lock under $mode");
                $busy->execute([$sibling]);
                $check($busy->fetchColumn()===$sibling,"matching a sibling does not lock its row under $mode");
                $editor->rollBack();
                $check($destination('New receipt')===[null,true],"deep receipt path inherits original restriction under $mode");
                $editor->beginTransaction();
                foreach($parents as $id){
                    $blocked=false;
                    try{$busy->execute([$id]);}
                    catch(PDOException $ex){if((int)$ex->errorInfo[1]!==3572)throw $ex;$blocked=true;}
                    $check($blocked,"receipt creation locks each real ancestor under $mode");
                }
                $db->rollBack();
                $busy->execute([$root]);
                $check($busy->fetchColumn()===$root,"rollback releases receipt ancestors under $mode");
            }finally{
                if($db->inTransaction())$db->rollBack();
                if($editor->inTransaction())$editor->rollBack();
            }
        }
    }finally{$db->exec("SET SESSION innodb_lock_wait_timeout=$timeout");}
})($db,$check);
echo json_encode(['suite'=>'native-catalog-billing','checks'=>$n,'real_parallel_workers'=>4,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
