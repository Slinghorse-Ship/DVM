<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__,2).'/vendor/autoload.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry,Integration\ManagerBridge,Delivery\Outbox,Shared\SecretBox,Shared\Db,Communication\Workspace,Communication\Campaigns,Web\Communication\Actions};
use Kulturhus\Verein\Database;
use Kulturhus\Native\Communication\{Subscribers,NewsletterDeliveryCatalogue};
function verify(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$c=TestSupport::config();
function boundDb(array $c):PDO{
    $db=Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',$c['username'],$c['password']);
    $db->bindManagerClub('mailing-club');
    return $db;
}
$raw=TestSupport::db();
SchemaRegistry::install($raw);
$raw->exec("INSERT INTO clubs VALUES('mailing-club','Synthetic Club');
INSERT INTO contacts(id,club_id,kind,name) VALUES ('other','mailing-club','person','Before');
INSERT INTO actors(id,club_id,role,is_superuser) VALUES('mailing-admin','mailing-club','members',1)");
$db=boundDb($c);
$access=(new ManagerBridge($db,'mailing-admin'))->access();
$club=$access->club();
$actor=$access->user()['id'];
Db::run($db,"INSERT INTO native_club_settings VALUES(?,1,?,?,UTC_TIMESTAMP())",[$club,json_encode(['name'=>'Synthetic','address'=>'Address','origin'=>'https://club.example.invalid','logo_id'=>'']),$actor]);
Db::run($db,"INSERT INTO native_auth_accounts(id,actor_id,email,active,verified,created_at) VALUES(?,?,?,1,1,UTC_TIMESTAMP())",[bin2hex(random_bytes(16)),$actor,'mail-admin@example.invalid']);
$root=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/mail-lock-'.bin2hex(random_bytes(5));
mkdir($root,0700);mkdir($root.'/media',0700);
file_put_contents($root.'/private.key',random_bytes(32));chmod($root.'/private.key',0600);
putenv('KH_NATIVE_PRIVATE_KEY_FILE='.$root.'/private.key');
$box=SecretBox::fromFile($root.'/private.key');
$ins=$db->prepare("INSERT INTO khn_newsletter_subscribers VALUES (?,?,?,?,?,?,'original',1,'2020-01-01',NULL,'2020-01-01','2020-01-01')");
$db->beginTransaction();
for($i=0;$i<1000;++$i) $ins->execute([$club,sprintf('%032x',$i+1),"subscriber-$i@example.invalid",'Synthetic','confirmed','["events","news"]']);
$db->commit();
$work=new Workspace($db,$access,'newsletter',$root.'/media');
$actions=new Actions($db,$access,$root.'/media','test');
$counts=fn(PDO $conn)=>$conn->query("SHOW SESSION STATUS WHERE Variable_name IN ('Questions','Com_select','Com_update','Com_insert','Bytes_sent','Bytes_received')")->fetchAll(PDO::FETCH_KEY_PAIR);
function measure(PDO $db,string $label,callable $fn):array{
    global $counts;
    $before=$counts($db);
    memory_reset_peak_usage();$memory=memory_get_usage();$usage=getrusage();$start=hrtime(true);
    $result=$fn();
    $time=round((hrtime(true)-$start)/1e6,2);$peak=memory_get_peak_usage()-$memory;
    $cpuUs=static fn(array $r)=>($r['ru_utime.tv_sec']+$r['ru_stime.tv_sec'])*1000000+$r['ru_utime.tv_usec']+$r['ru_stime.tv_usec'];
    $cpu=$cpuUs(getrusage())-$cpuUs($usage);
    $stats=[];foreach($counts($db)as$name=>$value)$stats[$name]=$value-$before[$name]-($name==='Questions'?1:0);
    echo json_encode(compact('label','time','peak','cpu','stats'),JSON_THROW_ON_ERROR)."\n";
    return [$result,$stats];
}

$subscribers=new Subscribers($db,$access);
[$total,$cost]=measure($db,'count',fn()=>$subscribers->eligibleCount('all'));
verify($total===1000 && $cost['Com_select']<=4,'confirmed audience counted without loading addresses into PHP');
$item=$work->save(['title'=>'Synthetic newsletter','body'=>'No external transport.']);
$item=$work->approve($item['id'],1);
$post=['csrf'=>'test','operation'=>'communication-schedule','id'=>$item['id'],'version'=>'2','scheduled_at'=>'2024-01-01T10:00'];
$writer=boundDb($c);
$writer->beginTransaction();
try {
    $writer->exec("UPDATE contacts SET name='Concurrent' WHERE club_id='mailing-club' AND id='other'");
    [$result,$stats]=measure($db,'schedule-1000',fn()=>$actions->action('newsletter',$post,[]));
    verify($writer->inTransaction()&&!$db->inTransaction()&&$stats['Com_select']<=135,
        'a thousand recipients can be scheduled while the same club writes an unrelated contact');
    verify($result['section']==='planning'&&$result['planning_view']==='history'&&$result['newsletter_item']===$item['id']
        &&$result['newsletter_kind']==='campaign'&&str_contains($result['notice'],'1000'),
        'the manager returns the actual planned count and scoped delivery history');
} finally { $writer->rollBack(); }
$route=\Kulturhus\Native\Web\Communication\PlanningFormState::route('newsletter',$result);
verify($route['planning_view']==='history'&&$route['newsletter_page']==='1'
    &&$route['newsletter_kind']==='campaign'&&$route['newsletter_item']===$item['id'],'the return route opens page one of this edition');
$stale=false;
try { $actions->action('newsletter',$post,[]); } catch(DomainException) { $stale=true; }
$jobs=Db::run($db,"SELECT id FROM native_delivery_jobs WHERE club_id=? AND kind='campaign' ORDER BY id",[$club])->fetchAll(PDO::FETCH_COLUMN);
verify($stale&&count($jobs)===1000,'a second tab cannot duplicate the accepted schedule');
[$history,$cost]=measure($db,'history',fn()=>NewsletterDeliveryCatalogue::page($db,$access,$box,$result));
verify($history['total']===1000&&count($history['rows'])===6&&$cost['Com_select']<=12,'one scoped page reads six messages with bounded queries');
[$detail,$cost]=measure($db,'focus',fn()=>NewsletterDeliveryCatalogue::page($db,$access,$box,$result+['newsletter_job'=>$jobs[0]]));
verify($detail['selected']['original']['id']===$item['id']&&$cost['Com_select']<=15,'focused original shares page ciphertext and validation');
[$queue,$cost]=measure($db,'queue',fn()=>$work->queue());
verify($queue[0]['recipient_count']===1000&&$cost['Bytes_sent']<20000,'queue summary omits private snapshots and the full list');
$ins->execute([$club,sprintf('%032x',2000),'later@example.invalid','Synthetic','confirmed','["events","news"]']);
$campaigns=new Campaigns($db,$access,$box,$root.'/media');
$repeat=$campaigns->queue($item['id'],'2024-01-01 09:00:00');
sort($repeat,SORT_STRING);
verify($repeat===$jobs,'a later opt-in cannot enlarge a scheduled selection');
$work->runDue('2024-01-02T10:00:00Z');
$latest=$work->get($item['id']);
verify($latest['status']==='scheduled'&&$latest['version']===3&&$work->queue()[0]['status']==='ready',
    'local preparation cannot invalidate the approval of an existing delivery');
$worker=new Outbox($raw,$box);
$delivered=[];
$transport=static function($club,$payload,$kind,$job)use(&$delivered):string{
    $delivered[]=$job['id'];
    return 'synthetic-only';
};
$send=static fn(array $ids)=>$worker->run($transport,count($ids),['campaign'],$club,$ids);
[$messages,$cost]=measure($raw,'delivery-25',fn()=>$send(array_slice($jobs,0,25)));
verify(count($delivered)===25&&count(array_unique($delivered))===25&&array_unique(array_column($messages,'status'))===['sent']
    &&$cost['Com_select']<=420,'live rights checked without resolving the same publisher twice per message');
verify($send(array_slice($jobs,0,25))===[],'completed test messages are never delivered twice');
$recipient=static function(string $id)use($club,$db,$box):string{
    $cipher=Db::run($db,'SELECT ciphertext FROM native_delivery_jobs WHERE club_id=? AND id=?',[$club,$id])->fetchColumn();
    return $box->open('job:'.$club.':'.$id,$cipher)['subscriber'];
};
$hold=static function(string $id)use($writer,$club,$recipient):void{
    $writer->beginTransaction();
    Db::run($writer,'SELECT id FROM khn_newsletter_subscribers WHERE club_id=? AND id=? FOR UPDATE',[$club,$recipient($id)])->fetch();
};
$dueNow=static fn(string $id)=>Db::run($db,'UPDATE native_delivery_jobs SET due_at=UTC_TIMESTAMP() WHERE club_id=? AND id=?',[$club,$id]);
$raw->exec("SET SESSION innodb_lock_wait_timeout=2");
$hold($jobs[25]);
try{
    $states=$send([$jobs[25],$jobs[26]]);
    verify($states[0]['status']==='pending'&&$states[0]['reason']==='newsletter_lock_retry'&&$states[1]['status']==='sent'
        &&end($delivered)===$jobs[26]&&$send([$jobs[25]])===[],'a busy subscriber defers only its own message and respects the retry delay');
}finally{$writer->rollBack();}
$dueNow($jobs[25]);
verify($send([$jobs[25]])[0]['status']==='sent'&&$send([$jobs[25]])===[],'a released subscriber receives exactly one synthetic delivery');
$hold($jobs[27]);
try{
    foreach(['newsletter_lock_retry','newsletter_lock_final','newsletter_lock_stopped']as$reason){
        $dueNow($jobs[27]);
        $result=$send([$jobs[27]])[0];
        verify($result['reason']===$reason,'bounded retry stage '.$reason);
    }
}finally{$writer->rollBack();}
verify($result['status']==='cancelled'&&!in_array($jobs[27],$delivered,true),'permanent lock stops before transport');
$hold($jobs[28]);
try{$send([$jobs[28]]);}finally{$writer->rollBack();}
Db::run($db,"UPDATE khn_newsletter_subscribers SET status='unsubscribed' WHERE club_id=? AND id=?",[$club,$recipient($jobs[28])]);
$dueNow($jobs[28]);
verify($send([$jobs[28]])[0]['status']==='cancelled'&&!in_array($jobs[28],$delivered,true),'withdrawal is rechecked before a retry');
$uncertain=$worker->run(static function():never{
    $error=new PDOException('synthetic failure after dispatch');$error->errorInfo=['HY000',1205,'test'];throw $error;
},1,['campaign'],$club,[$jobs[29]]);
verify($uncertain[0]['status']==='uncertain'&&$send([$jobs[29]])===[],'a transport-side lock error is never a safe retry');
// Suspend the old worker immediately after it reserves the job. A second connection
// recovers the expired reservation before the first can begin transport.
final class PausedNewsletterWorker extends PDO{
    public Closure $onCommit;
    public function commit():bool{
        $ok=parent::commit();
        ($this->onCommit)();
        return $ok;
    }
}
$paused=new PausedNewsletterWorker('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',
    $c['username'],$c['password'],[PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$paused->onCommit=static function()use($raw,$jobs,$club,$send):void{
    if(Db::run($raw,"UPDATE native_delivery_jobs SET started_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE
        WHERE club_id=? AND id=? AND status='processing'",[$club,$jobs[31]])->rowCount()) $send([$jobs[31]]);
};
$recovered=(new Outbox($paused,$box))->run($transport,1,['campaign'],$club,[$jobs[31]]);
verify($recovered[0]['status']==='uncertain'&&$recovered[0]['reason']==='newsletter_interrupted_review'
    &&!in_array($jobs[31],$delivered,true)&&$send([$jobs[31]])===[],'a resumed worker honors recovery without replay or false cancellation');
$writer->beginTransaction();
try{
    $writer->exec("UPDATE contacts SET name='Concurrent' WHERE club_id='mailing-club' AND id='other'");
    $managed=(new Outbox($db,$box))->run($transport,1,['campaign'],$club,[$jobs[32]]);
    verify($managed[0]['status']==='sent'&&$writer->inTransaction(),'the managed worker needs no unrelated writer lock');
}finally{$writer->rollBack();}
Db::run($db,'UPDATE khn_newsletter_subscribers SET unsubscribed_at=UTC_TIMESTAMP() WHERE club_id=? AND id=?',[$club,$recipient($jobs[33])]);
verify($send([$jobs[33]])[0]['status']==='cancelled'&&!in_array($jobs[33],$delivered,true),'withdrawal timestamp overrides an inconsistent active flag');
$other=$work->save(['title'=>'Empty edition','body'=>'No external transport.','audience'=>'events']);
$work->approve($other['id'],1);
Db::run($db,"UPDATE khn_newsletter_subscribers SET purposes=JSON_ARRAY('news') WHERE club_id=?",[$club]);
verify($subscribers->eligibleCount('events')===0,'no recipient consents to this edition');
$blocked=false;
try{$actions->action('newsletter',['id'=>$other['id']]+$post,[]);}catch(DomainException){$blocked=true;}
verify($blocked&&count($work->queue())===1&&$work->get($other['id'])['status']==='approved','empty audience leaves the edition approved without scheduling');
Db::run($db,"UPDATE khn_newsletter_subscribers SET purposes=JSON_ARRAY('news','events') WHERE club_id=?",[$club]);
$source="SELECT id FROM native_delivery_jobs WHERE club_id=? AND kind='campaign' ORDER BY due_at DESC,id DESC LIMIT 6 OFFSET ";
foreach ([1,2,17,160] as $page) {
    $expected=Db::run($db,$source.(($page-1)*6),[$club])->fetchAll(PDO::FETCH_COLUMN);
    $history=NewsletterDeliveryCatalogue::page($db,$access,$box,['newsletter_page'=>(string)$page]);
    verify(array_column($history['rows'],'id')===$expected&&$history['total']===1000,
        'mixed delivery states preserve exact date and ID order on page '.$page);
}
$db->exec("UPDATE native_auth_accounts SET active=0 WHERE email='mail-admin@example.invalid'");
verify($send([$jobs[30]])[0]['status']==='cancelled'&&!in_array($jobs[30],$delivered,true),'account revocation is checked again for each delivery');
unlink($root.'/private.key');
