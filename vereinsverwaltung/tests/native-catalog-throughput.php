<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{CatalogAssignments,CatalogBillingAutomation,Database,Permissions,Settings};
$db=TestSupport::db();
SchemaRegistry::install($db);
$db->exec("INSERT INTO clubs VALUES('a','Club A'),('b','Club B');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES ('admin-a','a','members',1),('admin-b','b','members',1),('blocked','a','member',0)");
Database::ensureContributionRates($db);
$today=CatalogBillingAutomation::today();
foreach(['a','b']as$club){
    $actor="admin-$club";
    $settings=new Settings($db,$actor);
    $service=new CatalogBillingAutomation($db,$actor);
    $catalog=$settings->saveCatalog('',0,'service',array_replace(Settings::catalogDefaults('service'),[
        'name'=>'Monthly '.$club,'amount'=>'29.00','interval'=>'month','tax_rate'=>'19','active'=>true,'pricing'=>'fixed']));
    $db->exec("INSERT INTO contacts(id,club_id,kind,name)
        WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<600)
        SELECT CONCAT('$club',i),'$club','person',CONCAT('Sample ',LPAD(i,4,'0')) FROM n");
    $db->prepare("INSERT INTO catalog_assignments SELECT club_id,MD5(name),?,id,'2020-01-01',NULL,1 FROM contacts WHERE club_id=?")->execute([$catalog,$club]);
    $ids=$db->query("SELECT MD5(name) FROM contacts WHERE club_id='$club' ORDER BY name LIMIT 12")->fetchAll(PDO::FETCH_COLUMN);
    foreach(array_slice($ids,0,$club==='a'?12:1)as$id){
        $quote=$service->review($id,$today,'full');
        $service->change($id,0,$today,'full',30,$quote['fingerprint'],bin2hex(random_bytes(16)),true);
    }
}
function checkCatalog(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
function measureCatalog(PDO $db,string $label,int $rounds,callable $work):mixed{
    $status=fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Com_stmt_prepare','Com_stmt_execute','Questions','Bytes_sent','Handler_read_next','Handler_read_rnd_next')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $cpu=static function(){$r=getrusage();return ($r['ru_utime.tv_sec']+$r['ru_stime.tv_sec'])*1000000+$r['ru_utime.tv_usec']+$r['ru_stime.tv_usec'];};
    $base=$status();$start=$cpu();$times=[];$peak=0;
    for($i=0;$i<$rounds;$i++){
        memory_reset_peak_usage();$memory=memory_get_usage();$t=hrtime(true);
        $result=$work();
        $times[]=(hrtime(true)-$t)/1e6;
        $peak=max($peak,memory_get_peak_usage()-$memory);
    }
    $stats=['test'=>$label,'rounds'=>$rounds,'php_cpu_us'=>round(($cpu()-$start)/$rounds),'peak_delta_bytes'=>$peak];
    foreach($status()as$name=>$value)$stats[$name]=round(($value-$base[$name]-($name==='Questions'?1:0))/$rounds,2);
    sort($times);$stats['median_ms']=round($times[intdiv($rounds,2)],2);$stats['p95_ms']=round($times[(int)ceil(.95*$rounds)-1],2);
    echo json_encode($stats,JSON_THROW_ON_ERROR)."\n";
    return [$result,$stats];
}
$auto=new CatalogBillingAutomation($db,'admin-a');
$list=new CatalogAssignments($db,'admin-a');
$view=static function()use($db,$list){
    $db->exec('START TRANSACTION READ ONLY');
    try{
        $page=$list->automationPage('services');
        $db->commit();return $page;
    }finally{if($db->inTransaction())$db->rollBack();}
};
$view();
[$page,$cost]=measureCatalog($db,'automation-list',21,$view);
checkCatalog($page['total']===600&&count($page['rows'])===6&&$page['rows'][5]['plan']['next_on']===$today,'six current plan summaries in one club');
$editor=TestSupport::db();$editor->beginTransaction();
$editor->exec("UPDATE contacts SET name='Pending' WHERE club_id='a' AND id='a590'");
try{
    $visible=$view();
    checkCatalog($visible===$page,'editing an unrelated contact leaves the first six assignments available');
}finally{$editor->rollBack();}
checkCatalog($cost['Com_select']<=4&&$cost['Questions']<=6,'bounded page reads including access and installation checks');
checkCatalog(array_keys($page['rows'][0]['plan'])===['status','next_on','reason'],'no internal approvals or quote payloads on selection page');
checkCatalog($list->automationPage('services',['pricing_page'=>'3'])['rows'][0]['plan']===null,'unconfigured plan stays off');
checkCatalog((new CatalogAssignments($db,'admin-b'))->automationPage('services')['rows'][1]['plan']===null,
    'identical assignment IDs never expose another club’s plans');
try{
    (new CatalogAssignments($db,'blocked'))->automationPage('services');
    throw new RuntimeException('Unexpected access');
}catch(DomainException $e){checkCatalog($e->getCode()===403,'finance and member access required');}
$editor->beginTransaction();
try{
    $editor->exec("UPDATE contacts SET name='Pending' WHERE club_id='a' AND id='a1'");
    $start=hrtime(true);
    try{$view();throw new RuntimeException('Pending change must not be used');}
    catch(DomainException $failure){
        checkCatalog($failure->getCode()===503&&!$db->inTransaction(),'conflicting visible contact reports a retry instead of stale data');
        echo 'Busy source response ms '.round((hrtime(true)-$start)/1e6,2)."\n";
    }
    checkCatalog($service->run()['billed']===1,'another club can bill the same assignment id during the edit');
}finally{$editor->rollBack();}
[$batch,$timing]=measureCatalog($db,'worker-12',1,fn()=>$auto->run());
[$replay,$emptyCost]=measureCatalog($db,'worker-replay',1,fn()=>$auto->run());
checkCatalog($batch['billed']===12&&$replay['billed']===0,'twelve local receipts exactly once');
checkCatalog($emptyCost['Com_select']===3.0,'empty run reads the actor, both table names together and the due list');
checkCatalog($timing['Com_select']<=500,'one locked price calculation per due assignment');
checkCatalog($timing['Com_select']<=350,'schema checks are batched within each independent billing attempt');
checkCatalog($timing['Com_select']<=315,'locked assignment, catalogue and active contact read together without reloading the price actor');
checkCatalog($timing['Com_select']<=290,'one initial price authorization and linked-rate check within the locked context');
checkCatalog($timing['Com_select']<=278,'new receipts register their document source without a separate entry read');
checkCatalog($timing['Com_select']<=254,'one club lock and one initial worker authorization per attempt');
checkCatalog($timing['Com_select']<=242,'read optional assignment prices with the locked tariff context');
checkCatalog($timing['Com_select']<=230,'check fresh charge IDs once under the receipt counter lock');
checkCatalog($timing['Com_select']<=206,'use the locked worker for both inner quote checks without caching across receipts');
checkCatalog($timing['Com_select']<=182,'resolve the final receipt folder and conditional ancestor protection in one read');
checkCatalog($timing['Com_select']<=165,'one combined period and journal lookup per due receipt');
checkCatalog($timing['Com_stmt_execute']-$timing['Com_stmt_prepare']>=24,
    'twelve receipts reuse the prepared actor query for the price and posting checks');
checkCatalog($timing['Com_stmt_execute']-$timing['Com_stmt_prepare']>=35,
    'one worker prepares the locked actor read once across twelve independent transactions');
checkCatalog($timing['Com_stmt_execute']-$timing['Com_stmt_prepare']>=35+4*11,
    'club, plan, contribution links and price context execute again with one preparation each per batch');
checkCatalog((int)$db->query("SELECT COUNT(*) FROM native_catalog_charges c JOIN finance_entries e
    ON c.club_id=e.club_id AND c.entry_id=e.id JOIN native_catalog_automation_runs r
    ON r.club_id=c.club_id AND r.assignment_id=c.assignment_id AND r.entry_id=e.id
    WHERE e.amount_cents=2900 AND r.quote_json=c.quote_json")->fetchColumn()===13,'both clubs retain the same quote for charge and scheduled receipt');

// Exercise the actual manager connection. Plain fixture PDO has no advisory writer lock.
$c=TestSupport::config();
$connect=static function()use($c){
    $db=Database::connect("mysql:host=127.0.0.1;port=13371;dbname=".$c['database'].";charset=utf8mb4",$c['username'],$c['password']);
    $db->bindManagerClub('a');
    return $db;
};
$writer=$connect();$reader=$connect();$id=$page['rows'][0]['id'];
$writer->beginTransaction();
try{
    $start=hrtime(true);
    $writer->exec("UPDATE contacts SET name='Pending' WHERE club_id='a' AND id='a590'");
    $rows=(new CatalogAssignments($reader,'admin-a'))->automationPage('services');
    $review=(new CatalogBillingAutomation($reader,'admin-a'))->review($id,$today,'full');
    $plan=(new CatalogBillingAutomation($reader,'admin-a'))->get($id);
    $prices=new \Kulturhus\Verein\AssignmentPrices($reader,'admin-a');
    $price=$prices->get($id);
    $context=$prices->context($id);
    $quote=(new \Kulturhus\Verein\CatalogPricing($reader,'admin-a'))->quote($id,$today);
    $source=(new \Kulturhus\Verein\Settings\AssignmentRepository($reader,'admin-a'))->state($id,'services');
    $catalog=(new \Kulturhus\Verein\Settings\CatalogRepository($reader,'admin-a'))->page('services');
    $history=(new \Kulturhus\Verein\Settings\CatalogRequests($reader,'admin-a'))->history('services');
    checkCatalog($writer->inTransaction()&&!$reader->inTransaction()&&$rows['total']===600&&$plan['status']==='active'
        &&$quote['amount_cents']===2900&&$review['charge']!==null&&$price===null&&$source['id']===$id
        &&$catalog['total']===1&&$history['total']===0&&!isset($context['contact']['notes']),
        'independent manager tariff lists, prices, history and previews remain readable during a same-club edit');
    echo 'Concurrent manager read sequence ms '.round((hrtime(true)-$start)/1e6,2)."\n";
}finally{$writer->rollBack();}

// A prepared actor lookup must still bind each ID, re-read active status and
// acquire fresh locks. Failures end the scope before rollback.
$writer->beginTransaction();
try{
    try{
        Permissions::withActorStatement($writer,static function()use($writer,$editor){
            $a=Permissions::actor($writer,'admin-a');
            $b=Permissions::actor($writer,'blocked');
            checkCatalog($a['finance_access']==='write'&&$b['finance_access']==='none',
                'rebound actor cannot inherit previous financial rights');
            try{
                Permissions::actor($writer,'admin-b');
                throw new RuntimeException('Foreign club allowed');
            }catch(DomainException $e){
                checkCatalog(str_contains($e->getMessage(),'Vereinszuordnung'),'binding checked for every actor');
            }
            $editor->beginTransaction();
            try{
                try{
                    $editor->query("SELECT id FROM actors WHERE id='blocked' FOR UPDATE NOWAIT");
                    throw new RuntimeException('Missing actor lock');
                }catch(PDOException $e){
                    checkCatalog((int)$e->errorInfo[1]===3572,'second actor remains locked against another writer');
                }
            }finally{$editor->rollBack();}
            $writer->exec("UPDATE actors SET active=0 WHERE id='admin-a'");
            Permissions::actor($writer,'admin-a');
            throw new RuntimeException('Inactive actor allowed');
        });
    }catch(DomainException $e){
        checkCatalog($e->getMessage()==='Zugang nicht aktiv.','same-transaction revocation is immediately visible');
    }
}finally{$writer->rollBack();}
checkCatalog(Permissions::actor($writer,'admin-a')['finance_access']==='write','rollback restores the original authorization');

// A committed receipt releases the actor lock. An independent writer revokes
// the role before the next attempt on the same connection and SQL handle.
$extra=$db->query("SELECT MD5(name) FROM contacts WHERE club_id='a' ORDER BY name LIMIT 2 OFFSET 12")->fetchAll(PDO::FETCH_COLUMN);
sort($extra);
foreach($extra as $assignment){
    $quote=$auto->review($assignment,$today,'full');
    $auto->change($assignment,0,$today,'full',30,$quote['fingerprint'],bin2hex(random_bytes(16)),true);
}
$gate=new class($c,$editor) extends PDO{
    public int $commits=0;
    public function __construct(array $c,private PDO $other){
        parent::__construct('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',
            $c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    }
    public function commit():bool{
        $result=parent::commit();
        if(++$this->commits===1){
            if($this->other->exec("UPDATE actors SET is_superuser=0 WHERE id='admin-a' AND is_superuser=1")!==1){
                throw new RuntimeException('Expected an independent revocation');
            }
        }
        return $result;
    }
};
$job=new CatalogBillingAutomation($gate,'admin-a');
try{
    $job->run();
    throw new RuntimeException('Revoked worker continued');
}catch(DomainException $e){
    checkCatalog($gate->commits===1&&!$gate->inTransaction()&&str_contains($e->getMessage(),'Finanz- und Mitgliederberechtigung'),
        'revocation between two periods is effective before another receipt or pause');
}finally{
    $editor->exec("UPDATE actors SET is_superuser=1 WHERE id='admin-a'");
}
$pending=$db->query("SELECT assignment_id FROM native_catalog_automation WHERE club_id='a' AND status='active' AND next_on='$today'")->fetchAll(PDO::FETCH_COLUMN);
checkCatalog($pending===[$extra[1]]&&(int)$db->query("SELECT COUNT(*) FROM native_catalog_charges WHERE club_id='a'")->fetchColumn()===13,
    'first period stays committed and second stays due');
checkCatalog($job->run()['billed']===1&&$job->run()['billed']===0&&
    (int)$db->query("SELECT COUNT(*) FROM native_catalog_automation_runs WHERE club_id='a'")->fetchColumn()===14,
    'after restoring access only the outstanding period bills once');

Permissions::withWorkerActorStatement($writer,static function()use($writer,$editor){
    $writer->beginTransaction();
    try{
        $writer->exec("UPDATE actors SET is_superuser=0 WHERE id='admin-a'");
        checkCatalog(Permissions::actor($writer,'admin-a')['finance_access']==='none','temporary demotion visible on the worker connection');
    }finally{$writer->rollBack();}
    $writer->beginTransaction();
    try{
        checkCatalog(Permissions::actor($writer,'admin-a')['finance_access']==='write'
            &&Permissions::actor($writer,'blocked')['finance_access']==='none','rollback reloads current rights and rebinds the next identity');
        $editor->beginTransaction();
        try{
            $editor->query("SELECT id FROM actors WHERE id='admin-a' FOR UPDATE NOWAIT");
            throw new RuntimeException('Missing fresh lock after rollback');
        }catch(PDOException $e){
            checkCatalog((int)$e->errorInfo[1]===3572,'reused statement locks the actor again after rollback');
        }finally{$editor->rollBack();}
    }finally{$writer->rollBack();}
});

// Deterministic fault injection after the receipt was written. The separate
// connection observes only committed state. The trigger never commits.
$activateNext=static function(int $offset)use($db,$today,$auto):void{
    $id=$db->query("SELECT MD5(name) FROM contacts WHERE club_id='a' ORDER BY name LIMIT 1 OFFSET $offset")->fetchColumn();
    $q=$auto->review($id,$today,'full');
    $auto->change($id,0,$today,'full',30,$q['fingerprint'],bin2hex(random_bytes(16)),true);
};
$activateNext(14);
$attempt=new class($c) extends PDO{
    public int $starts=0;
    public string $fault='';
    public function __construct(array $c){
        parent::__construct('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',
            $c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    }
    private function failAt(string $phase):void{
        if($this->fault!==$phase)return;
        $e=new PDOException($phase);
        $e->errorInfo=['40001',1213,$phase];
        throw $e;
    }
    public function beginTransaction():bool{
        ++$this->starts;
        $this->failAt('begin');
        return parent::beginTransaction();
    }
    public function rollBack():bool{
        $ok=parent::rollBack();
        $this->failAt('rollback');
        return $ok;
    }
    public function commit():bool{
        $ok=parent::commit();
        $this->failAt('commit');
        return $ok;
    }
};
$probe=new CatalogBillingAutomation($attempt,'admin-a');
$state=static fn()=>$editor->query("SELECT (SELECT COUNT(*) FROM finance_entries WHERE club_id='a'),
    (SELECT COUNT(*) FROM assigned_numbers WHERE club_id='a' AND namespace='receipt'),
    (SELECT COUNT(*) FROM native_catalog_charges WHERE club_id='a'),
    (SELECT COUNT(*) FROM native_catalog_automation_runs WHERE club_id='a'),
    (SELECT next_number FROM number_counters WHERE club_id='a' AND kind='entry')")->fetch(PDO::FETCH_NUM);
$before=$state();
$db->exec("CREATE TRIGGER own_tariff_victim BEFORE INSERT ON native_catalog_automation_runs FOR EACH ROW
    BEGIN
        SET @hits=COALESCE(@hits,0)+1;
        IF @hits<=@failures THEN SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213, MESSAGE_TEXT='test victim'; END IF;
    END");
try{
    $attempt->exec('SET @hits=0,@failures=2');
    checkCatalog($probe->run()===['billed'=>0,'existing'=>0,'paused'=>0,'skipped'=>1]
        &&$attempt->starts===2&&!$attempt->inTransaction()&&$state()===$before,
        'two victim errors stop with one pending period and no consumed number');
    foreach(['begin','rollback','commit']as$phase){
        $attempt->starts=0;
        $attempt->fault=$phase;
        $attempt->exec('SET @hits=0,@failures='.($phase==='commit'?0:1));
        try{
            $probe->run();
            throw new RuntimeException('Expected transaction boundary failure');
        }catch(PDOException $e){
            checkCatalog($e->getMessage()===$phase&&$attempt->starts===1&&!$attempt->inTransaction()
                &&($phase==='commit'||$state()===$before),"never repeat a $phase failure even with victim diagnostics");
        }
    }
    $attempt->fault='';
    $advanced=static fn(array $row)=>array_map(static fn($n)=>(int)$n+1,$row);
    checkCatalog($probe->run()['billed']===0&&$state()===$advanced($before),'lost commit acknowledgment leaves one durable receipt');
    $activateNext(15);
    $attempt->starts=0;
    $attempt->exec('SET @hits=0,@failures=1');
    checkCatalog($probe->run()===['billed'=>1,'existing'=>0,'paused'=>0,'skipped'=>0]
        &&$attempt->starts===2&&$probe->run()['billed']===0&&$state()===$advanced($advanced($before)),
        'one victim retries the entire period exactly once with contiguous numbering');
}finally{$db->exec('DROP TRIGGER own_tariff_victim');}
