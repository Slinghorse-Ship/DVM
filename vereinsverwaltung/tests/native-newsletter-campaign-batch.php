<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__,2).'/vendor/autoload.php';
use Kulturhus\Native\TestSupport;
use Kulturhus\Native\Shared\{Access,Db,Identity,SecretBox};
use Kulturhus\Native\Communication\{Workspace,Campaigns};
$db=TestSupport::db();
require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';
if (($argv[1]??'')==='--schedule') {
    echo "ready\n";
    flush();
    $input=json_decode(stream_get_contents(STDIN),true,5,JSON_THROW_ON_ERROR);
    $worker=new Campaigns($db,new Access($db,'admin'),new SecretBox(base64_decode($input['key'],true)));
    echo json_encode($worker->queue($input['id'],$input['due']),JSON_THROW_ON_ERROR);
    exit;
}
\Kulturhus\Native\Installer\SchemaRegistry::install($db);TestSupport::seed($db);
$access=new Access($db,'admin');$club=$access->club();$key=random_bytes(32);$box=new SecretBox($key);
$identity=new Identity($db,$access);$identity->save(['name'=>'Own original newsletter club','origin'=>'https://newsletter.example.invalid','address'=>'Own fixture address'],$identity->get()['version']);

$ins=$db->prepare("INSERT INTO khn_newsletter_subscribers VALUES (?,?,?,?,?,?,'original',1,'2020-01-01',NULL,'2020-01-01','2020-01-01')");
$db->beginTransaction();
for($i=0;$i<103;++$i) {
    $ins->execute([$i===102?'another':$club,sprintf('%032x',$i+1),"subscriber-$i@example.invalid",'Synthetic',
        $i===100?'pending':'confirmed',$i===101?'["events"]':'["events","news"]']);
}
$db->commit();
$work=new Workspace($db,$access,'newsletter');
$item=$work->save(['title'=>'Synthetic newsletter','body'=>'No actual transport.']);
$item=$work->approve($item['id'],1);
$campaigns=new Campaigns($db,$access,$box);
$due='2033-01-01 10:00:00';
$queue=fn()=>Db::atomic($db,fn()=>$campaigns->queue($item['id'],$due));
$status=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Questions','Com_select','Com_update','Com_delete','Com_insert')")->fetchAll(PDO::FETCH_KEY_PAIR);
$tables=['native_delivery_jobs','native_delivery_sources','native_campaign_views','khn_newsletter_tokens'];
$original=ownOriginalDatabaseHash($db,$tables);
$db->exec("CREATE TRIGGER campaign_abort BEFORE INSERT ON native_delivery_sources
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='own campaign abort'");
$stopped=false;
try { $queue(); }
catch(PDOException $e){ $stopped=$e->getCode()==='45000'&&str_contains($e->getMessage(),'own campaign abort'); }
finally { $db->exec('DROP TRIGGER campaign_abort'); }
campaignCheck($stopped&&!$db->inTransaction()&&ownOriginalDatabaseHash($db,$tables)===$original,
    'an interrupted campaign leaves no links, snapshots, sources or jobs');
$before=$status();
memory_reset_peak_usage();$startCpu=getrusage();$memory=memory_get_usage();$start=hrtime(true);
$jobs=$queue();$records=count($jobs);
$time=round((hrtime(true)-$start)/1e6,2);$peak=memory_get_peak_usage()-$memory;
$endCpu=getrusage();
$cpuUs=static fn(array $r)=>($r['ru_utime.tv_sec']+$r['ru_stime.tv_sec'])*1000000+$r['ru_utime.tv_usec']+$r['ru_stime.tv_usec'];
$cpu=$cpuUs($endCpu)-$cpuUs($startCpu);
$stats=[];
foreach($status()as$name=>$value)$stats[$name]=$value-$before[$name]-($name==='Questions'?1:0);
echo json_encode(compact('records','time','peak','cpu','stats'),JSON_THROW_ON_ERROR)."\n";

function campaignCheck(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
campaignCheck($records===100&&count(array_unique($jobs))===100,'one job for each eligible recipient only');
$rows=$db->query("SELECT j.id,j.ciphertext,j.recipient_key,j.dedupe,s.item_id,s.item_version FROM native_delivery_jobs j
    JOIN native_delivery_sources s ON s.club_id=j.club_id AND s.job_id=j.id WHERE j.kind='campaign'")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
$tokens=array_flip($db->query("SELECT token_hash FROM khn_newsletter_tokens WHERE kind='unsubscribe'")->fetchAll(PDO::FETCH_COLUMN));
foreach($jobs as $i=>$id){
    $sub=sprintf('%032x',$i+1);
    $row=$rows[$id];$payload=$box->open('job:'.$club.':'.$id,$row['ciphertext']);
    preg_match('/token=([a-f0-9]{64})/',$payload['headers']['List-Unsubscribe'],$match);
    if($row['item_id']!==$item['id']||(int)$row['item_version']!==$item['version']||$payload['subscriber']!==$sub
        ||$payload['to']!=="subscriber-$i@example.invalid"||!isset($tokens[hash('sha256',$match[1])])
        ||$row['recipient_key']!==Kulturhus\Native\Delivery\NewsletterRecipients::key($box,$club,$sub)
        ||$row['dedupe']!==hash('sha256','campaign:'.$item['id'].':'.$item['version'].':'.$sub))
        throw new RuntimeException('Invalid campaign link or original');
    unset($tokens[hash('sha256',$match[1])]);
}
campaignCheck(!$tokens,'source, ordering, stored token hashes, encrypted payloads and idempotency keys agree');
campaignCheck($stats['Questions']<=100,'a hundred short campaign messages require at most a hundred SQL statements');
$accepted=ownOriginalDatabaseHash($db,$tables);
$repeat=$queue();
campaignCheck($repeat===$jobs,'repeat preserves exact job ids');
campaignCheck($accepted===ownOriginalDatabaseHash($db,$tables),'replay neither issues new links nor replaces any original');
$db->exec("DELETE FROM native_grants WHERE actor_id='admin' AND module='newsletter' AND capability='manage'");
$denied=false;
try { $queue(); } catch(DomainException $e) { $denied=true; }
campaignCheck($denied&&ownOriginalDatabaseHash($db,$tables)===$accepted,'lost recipient rights prevent even a replay');
$db->exec("INSERT INTO native_grants(actor_id,module,capability) VALUES('admin','newsletter','manage')");
$ins->execute([$club,sprintf('%032x',150),'later@example.invalid','Synthetic','confirmed','["events","news"]']);
$extended=$queue();
campaignCheck(count($extended)===101&&array_slice($extended,0,100)===$jobs
    &&(int)$db->query("SELECT COUNT(*) FROM khn_newsletter_tokens")->fetchColumn()===101,
    'a new consenting recipient on page two receives just one new link');

// Release two genuinely independent PHP/MySQL clients together, both scheduling a fresh edition.
$rival=$work->save(['title'=>'Race','body'=>'No actual transport.']);
$rival=$work->approve($rival['id'],1);
$processes=[];
for($i=0;$i<2;++$i){
    $process=proc_open([...TestSupport::phpCommand(),__FILE__,'--schedule'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process)||fgets($pipes[1])!=="ready\n")throw new RuntimeException('Scheduling process failed');
    $processes[]=[$process,$pipes];
}
foreach($processes as [$process,$pipes]){
    fwrite($pipes[0],json_encode(['id'=>$rival['id'],'key'=>base64_encode($key),'due'=>$due],JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
}
$outcomes=[];
foreach($processes as [$process,$pipes]){
    $output=stream_get_contents($pipes[1]);
    $errors=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($process)!==0||$errors!=='')throw new RuntimeException('Concurrent newsletter scheduling failed');
    $outcomes[]=json_decode($output,true,4,JSON_THROW_ON_ERROR);
}
campaignCheck($outcomes[0]===$outcomes[1]&&count(array_unique($outcomes[0]))===101
    &&(int)$db->query("SELECT COUNT(*) FROM khn_newsletter_tokens")->fetchColumn()===202
    &&(int)$db->query("SELECT COUNT(*) FROM native_delivery_jobs WHERE kind='campaign'")->fetchColumn()===202
    &&(int)$db->query("SELECT COUNT(*) FROM native_delivery_sources WHERE module='newsletter'")->fetchColumn()===202,
    'two simultaneous schedulers keep a single original, private link and job per subscriber');
