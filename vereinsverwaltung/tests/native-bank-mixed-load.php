<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
// Opt-in service-level load test. One simultaneous arrival, bounded PHP workers.
// Includes connection setup and authorization. No HTTP, browser, SMTP or bank requests.
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{Finance,Database};
$c=TestSupport::config();
if($c['owner']!=='isolated-native-ci'||$c['label']!=='native-bank-mixed-load'||getenv('KH_NATIVE_CI')!=='1'
    ||$c['host']!=='127.0.0.1'||(int)$c['port']!==13371)throw new RuntimeException('Isolated load fixture required');
const USERS=1000, WORKERS=12;
function stats(PDO $db): array {
    return $db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Questions','Com_select','Com_update','Com_insert','Handler_read_next','Bytes_sent')")->fetchAll(PDO::FETCH_KEY_PAIR);
}
function cpu():int{
    $r=getrusage();
    return ($r['ru_utime.tv_sec']+$r['ru_stime.tv_sec'])*1000000+$r['ru_utime.tv_usec']+$r['ru_stime.tv_usec'];
}
if(($argv[1]??null)==='--worker'){
    echo "ready\n";
    while(($line=fgets(STDIN))!==false){
        // Each club gets 50 reads, 25 amount mismatches, and 25 pairs racing
        // for the same 25 payments, always from distinct actor accounts.
        $index=(int)$line;$n=$index%8;$j=intdiv($index,8);$mode=$j%5;
        $club="club-$n";$bank="bank-$n";$actor="actor-$n-$j";
        $op=match($mode){0,1=>'read',2=>'none',3,4=>'match'};
        $start=hrtime(true);$cpu=cpu();memory_reset_peak_usage();
        try{
            $db=Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',$c['username'],$c['password']);
            $db->bindManagerClub($club);
            $connected=hrtime(true);
            $before=stats($db);
            $operationStart=hrtime(true);
            $f=new Finance($db,$actor);
            if($op==='read'){
                $page=$f->transactionsPage(['account'=>$bank],1,20);
                if(count($page['rows'])!==20||(int)$page['total']!==50)throw new RuntimeException('count mismatch');
                foreach($page['rows']as$row)if(!str_starts_with($row['id'],"t-$n-"))throw new RuntimeException('foreign read');
                $result=0;
            }else{
                $id="t-$n-".(intdiv($j,5)+($op==='none'?25:0));
                $result=$f->matchRecordedTransactions($bank,[$id]);
                if($op==='none'&&$result!==0)throw new RuntimeException('wrong allocation');
            }
            $stop=hrtime(true);$elapsed=round(($stop-$start)/1e6,2);$cpu=round((cpu()-$cpu)/1000,2);$mem=memory_get_peak_usage();
            // Keep the original end-to-end time. Exclude the initial status
            // probe from the isolated connection and finance operation timings.
            $stats=['connectMs'=>round(($connected-$start)/1e6,2),'operationMs'=>round(($stop-$operationStart)/1e6,2)];
            foreach(stats($db)as$key=>$v)$stats[$key]=$v-$before[$key]-($key==='Questions'?1:0);
            echo json_encode(compact('index','op','start','stop','elapsed','cpu','mem','stats','result'))."\n";
            unset($f,$db,$page);
        }catch(Throwable $e){
            echo json_encode(['error'=>get_class($e),'message'=>substr($e->getMessage(),0,140),'where'=>basename($e->getFile()).':'.$e->getLine(),'index'=>$index])."\n";
        }
    }
    exit;
}
$db=TestSupport::db();
SchemaRegistry::install($db);
// Keep the original data set for comparisons. The larger variant changes
// only the number of people per club, never the number of workers or requests.
$groups=getenv('DVM_BANK_LARGE_CLUBS')==='1'?10:1;
$members=8*250*$groups;
$db->beginTransaction();
for($n=0;$n<8;$n++){
    $club="club-$n";
    $db->exec("INSERT INTO clubs VALUES('$club','Synthetic');
    INSERT INTO actors(id,club_id,role,is_superuser) WITH RECURSIVE seq(i) AS (SELECT 0 UNION ALL SELECT i+1 FROM seq WHERE i<124)
        SELECT CONCAT('actor-$n-',i),'$club','treasurer',0 FROM seq;
    INSERT INTO finance_accounts(id,club_id,kind,name,opening_cents,opened_on) VALUES('bank-$n','$club','offline','Synthetic',0,'2020-01-01');
    INSERT INTO contacts(id,club_id,kind,name,legacy_member_number) WITH RECURSIVE
        seq(i) AS (SELECT 0 UNION ALL SELECT i+1 FROM seq WHERE i<249),
        batches(j) AS (SELECT 0 UNION ALL SELECT j+1 FROM batches WHERE j+1<$groups),
        people(i) AS (SELECT i+250*j FROM seq CROSS JOIN batches)
        SELECT CONCAT('p-$n-',i),'$club','person',CONCAT('Synthetic Person ',i),CONCAT('ALT-',i) FROM people;
    INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) SELECT id,club_id,id,CONCAT('M-',id),'aktiv','2020-01-01' FROM contacts WHERE club_id='$club';
    INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint)
        WITH RECURSIVE seq(i) AS (SELECT 0 UNION ALL SELECT i+1 FROM seq WHERE i<49)
        SELECT CONCAT('t-$n-',i),'$club','bank-$n','2025-01-10','Fixture',CONCAT('Zahlung für KH-',LPAD(i+1,5,'0')),IF(i<25,1500,1000),'manual',LPAD(i+1,32,'0'),SHA2(CONCAT('$n-',i),256) FROM seq");
    for($k=0;$k<5;++$k){
        $val=$k*1000;
        $db->exec("INSERT INTO finance_entries(id,club_id,number,kind,description,counterparty,amount_cents,document_date,due_date,status,category,request_key,display_number)
            WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<1000)
            SELECT CONCAT('e-$n-',i+$val),'$club',i+$val,'income','Synthetic','Payer',1500,'2025-01-01','2025-02-01','open','general',LPAD(i+$val,32,'0'),CONCAT('KH-',LPAD(i+$val,5,'0')) FROM seq");
    }
}
$db->commit();
if((int)$db->query('SELECT COUNT(*) FROM memberships')->fetchColumn()!==$members)throw new RuntimeException('Unexpected fixture size');
$workers=$results=$errors=[];
try{
    for($i=0;$i<WORKERS;$i++){
        $proc=proc_open([...TestSupport::phpCommand(),__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
        if(!is_resource($proc))throw new RuntimeException('Worker could not start');
        $workers[(int)$pipes[1]]=[$proc,$pipes[0],$pipes[1]];
        stream_set_timeout($pipes[1],20);
        if(trim((string)fgets($pipes[1]))!=='ready')throw new RuntimeException('Worker failed');
    }
    echo "8 clubs, 1000 actors, 40k entries, $members memberships, wave ready\n";
    $start=hrtime(true);
    $next=0;
    foreach($workers as [$proc,$in,$out])fwrite($in,($next++)."\n");
    while($workers){
        $read=array_column($workers,2);$write=$except=null;
        if(!stream_select($read,$write,$except,45))throw new RuntimeException('timeout');
        foreach($read as $out){
            $key=(int)$out;
            [$proc,$in]=$workers[$key];
            $line=fgets($out);if(!$line)throw new RuntimeException('worker lost');
            $item=json_decode($line,true,16,JSON_THROW_ON_ERROR);
            if(isset($item['error'])){if(!$errors)echo $line;$errors[]=$item;}else $results[$item['index']]=$item;
            if($next<USERS)fwrite($in,($next++)."\n");
            else{
                unset($workers[$key]);
                fclose($in);fclose($out);
                if(proc_close($proc)!==0)throw new RuntimeException('Worker exit failed');
            }
        }
    }
}finally{
    foreach($workers as [$proc,$in,$out]){
        fclose($in);fclose($out);proc_terminate($proc);proc_close($proc);
    }
}
// Wall and CPU times in milliseconds. Queue starts when all 1,000 requests arrive.
function report(array $results,int $start):array{
    $m=[];foreach($results as $r){
        $data=['total'=>($r['stop']-$start)/1e6,'queue'=>($r['start']-$start)/1e6,'service'=>$r['elapsed'],'cpu'=>$r['cpu'],'MB'=>$r['mem']/1048576]+$r['stats'];
        foreach($data as$key=>$v)$m[$key][]=$v;
    }
    foreach($m as$key=>$values){sort($values);$m[$key]=array_map(fn($p)=>round($values[(int)floor((count($values)-1)*$p)],2),[.5,.95,1]);}
    return $m;
}
echo json_encode(['percentiles'=>['p50','p95','max'],'workers'=>WORKERS,'success'=>count($results),'errors'=>count($errors),'matches'=>array_sum(array_column($results,'result')),'all'=>report($results,$start)])."\n";
foreach(['read','none','match'] as $op)echo json_encode([$op,report(array_filter($results,fn($r)=>$r['op']===$op),$start)])."\n";
$accepted=$db->query("SELECT l.club_id,COUNT(*) n,COUNT(DISTINCT transaction_id) t,COUNT(DISTINCT entry_id) e,SUM(l.cents) amount,
    SUM(l.transaction_id<>CONCAT('t-',SUBSTRING_INDEX(l.club_id,'-',-1),'-',e.number-1) OR e.status<>'paid') wrong
    FROM finance_allocations l JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id GROUP BY l.club_id")->fetchAll(PDO::FETCH_ASSOC);
if((int)$db->query('SELECT COUNT(*) FROM finance_allocations')->fetchColumn()!==200)throw new RuntimeException('Unexpected allocation count');
if(count($accepted)!==8||count($results)!==USERS||$errors||array_sum(array_column($results,'result'))!==200)throw new RuntimeException('incomplete wave');
foreach($accepted as $row)if($row['n']!=25||$row['t']!=25||$row['e']!=25||$row['amount']!=37500||$row['wrong']!=0)throw new RuntimeException('invalid ledger');
echo "PASS all eight ledgers, duplicates, club assignments and amounts\n";
