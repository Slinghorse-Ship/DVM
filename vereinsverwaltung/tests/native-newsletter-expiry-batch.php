<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Native\Shared\SecretBox;
use Kulturhus\Native\Communication\NewsletterExpiry;
use Kulturhus\Native\Delivery\NewsletterRecipients;
$db=TestSupport::db();
SchemaRegistry::install($db);
$box=new SecretBox(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
function expiryCheck(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$insert=$db->prepare("INSERT INTO khn_newsletter_subscribers VALUES (?,?,?,?,?,'[]','original',1,NULL,NULL,'2020-01-01','2020-01-01')");
$token=$db->prepare("INSERT INTO khn_newsletter_tokens VALUES (?,?,?,'confirm',?,NULL,'2020-01-01')");
$job=$db->prepare("INSERT INTO native_delivery_jobs(id,club_id,dedupe,kind,actor_id,authority,capability,due_at,status,ciphertext)
    VALUES(?,?,?,'confirm','admin','local','newsletter','2020-01-01',?,?)");
$consent=$db->prepare("INSERT INTO khn_newsletter_consent_events VALUES(?,?,?,'unsubscribed','','admin','2020-01-01')");
$mark=$db->prepare("INSERT INTO native_application_newsletters VALUES(?,?,?,?,?,'done','2020-01-01')");
$ids=[];$jobs=[];
$db->beginTransaction();
foreach(['left','right']as$club){
    for($i=0;$i<104;++$i){
        $id=sprintf('%032x',$i+1);
        $email="subscriber-$i@example.invalid";
        $j=substr(hash('sha256',$club.$id),0,32);
        if($club==='left'){$ids[]=$id;$jobs[]=$j;}
        $insert->execute([$club,$id,$email,'Synthetic',$i===103?'confirmed':($i===99?'unsubscribed':'pending')]);
        $token->execute([hash('sha256',$j),$club,$id,'2020-01-02']);
        if($i===101)$token->execute([hash('sha256','valid'.$j),$club,$id,'2099-01-01']);
        if($i===2)$consent->execute([$j,$club,$id]);
        $job->execute([$j,$club,hash('sha256',$j),$i===100?'processing':'pending',
            $box->seal('job:'.$club.':'.$j,['subscriber'=>$id])]);
        $mark->execute([$club,$j,$j,$id,$j]);
    }
}
$db->prepare("INSERT INTO native_newsletter_confirmation_batches VALUES('left',?,'admin','local','',?,?,'2020-01-01')")
    ->execute([$jobs[0],hash('sha256','preview'),json_encode($jobs,JSON_THROW_ON_ERROR)]);
$db->commit();
require __DIR__.'/support/original-database-hash.php';
$tables=['khn_newsletter_subscribers','khn_newsletter_tokens','khn_newsletter_consent_events','native_newsletter_blocks',
    'native_newsletter_renewals','native_newsletter_renewal_events','native_application_newsletters',
    'native_newsletter_confirmation_batches','native_delivery_jobs'];
$buffered=$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
$initial=ownOriginalDatabaseHash($db,$tables);
$db->exec("CREATE TRIGGER expiry_abort BEFORE DELETE ON native_delivery_jobs
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='own expiry abort'");
$stopped=false;
try { NewsletterExpiry::run($db,$box,'left'); }
catch(PDOException $e) { $stopped=$e->getCode()==='45000'&&str_contains($e->getMessage(),'own expiry abort'); }
finally { $db->exec('DROP TRIGGER expiry_abort'); }
expiryCheck($stopped&&!$db->inTransaction()&&ownOriginalDatabaseHash($db,$tables)===$initial,
    'late failure rolls back every subscriber, link, suppression, marker, job and group');
$count=static fn(string $table,string $where)=>(int)$db->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn();
$status=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Questions','Com_select','Com_update','Com_delete','Com_insert')")->fetchAll(PDO::FETCH_KEY_PAIR);
$other=TestSupport::db();
$other->beginTransaction();
$other->exec("UPDATE khn_newsletter_subscribers SET name='Pending' WHERE club_id='right'");
$db->exec('SET SESSION innodb_lock_wait_timeout=1');
$before=$status();
memory_reset_peak_usage();$startCpu=getrusage();$memory=memory_get_usage();$start=hrtime(true);
$issues=0;$removed=NewsletterExpiry::run($db,$box,'left',null,$issues);
$time=round((hrtime(true)-$start)/1e6,2);$peak=memory_get_peak_usage()-$memory;
$endCpu=getrusage();
$cpuUs=static fn(array $r)=>($r['ru_utime.tv_sec']+$r['ru_stime.tv_sec'])*1000000+$r['ru_utime.tv_usec']+$r['ru_stime.tv_usec'];
$cpu=$cpuUs($endCpu)-$cpuUs($startCpu);
$other->rollBack();
$stats=[];
foreach($status()as$name=>$value)$stats[$name]=$value-$before[$name]-($name==='Questions'?1:0);
echo json_encode(compact('removed','issues','time','peak','cpu','stats'),JSON_THROW_ON_ERROR)."\n";
expiryCheck($db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)===$buffered,'streaming restores the connection for subsequent queries');
expiryCheck($stats['Questions']<=35,'bounded SQL for a hundred confirmations with two withdrawals');
expiryCheck($removed===100&&$issues===0&&$count('khn_newsletter_subscribers',"club_id='left'")===4,'cleanup stops at one hundred expired requests');
expiryCheck($count('native_application_newsletters',"club_id='left' AND status='blocked' AND subscriber_id IS NULL AND job_id IS NULL")===100,'application completion markers survive with references cleared');
expiryCheck($count('native_newsletter_blocks',"club_id='left'")===2,'current and prior withdrawals keep suppression records');
expiryCheck($count('native_delivery_jobs',"club_id='left'")===4&&
    json_decode($db->query("SELECT job_ids FROM native_newsletter_confirmation_batches WHERE club_id='left'")->fetchColumn(),true)===array_slice($jobs,100),
    'only removed confirmations leave group batches');
expiryCheck(NewsletterExpiry::run($db,$box,'left',array_slice($ids,100),$issues)===1&&$issues===0,'processing, valid renewed and confirmed contacts survive a targeted retry');
expiryCheck(NewsletterExpiry::run($db,$box,'left')===0&&$count('khn_newsletter_subscribers',"club_id='left'")===3,'repeat cleanup remains idempotent');
expiryCheck($count('khn_newsletter_subscribers',"club_id='right'")===104&&$count('khn_newsletter_tokens',"club_id='right'")===105
    &&$count('native_delivery_jobs',"club_id='right'")===104&&$count('native_application_newsletters',"club_id='right' AND status='done'")===104,
    'identical subscriber ids in another club keep all records');

$campaign=bin2hex(random_bytes(16));
$db->prepare("INSERT INTO native_delivery_jobs(id,club_id,dedupe,kind,actor_id,authority,capability,due_at,status,ciphertext)
    VALUES(?,'left',?,'campaign','admin','local','publish','2020-01-01','pending',?)")
    ->execute([$campaign,hash('sha256',$campaign),$box->seal('job:left:'.$campaign,['subscriber'=>$ids[100]])]);
$db->prepare("UPDATE khn_newsletter_subscribers SET status='unsubscribed' WHERE club_id='left' AND id=?")->execute([$ids[100]]);
expiryCheck(NewsletterExpiry::run($db,$box,'left')===0&&$count('native_delivery_jobs',"club_id='left' AND kind='campaign' AND status='pending'")===1,
    'one processing job protects all sibling jobs until the worker finishes');
$db->exec("UPDATE native_delivery_jobs SET status='sent' WHERE club_id='left' AND status='processing'");
expiryCheck(NewsletterExpiry::run($db,$box,'left')===1,'withdrawn contact released after processing');
$original=$db->query("SELECT status,reason,ciphertext FROM native_delivery_jobs WHERE club_id='left' AND kind='campaign'")->fetch();
expiryCheck($original['status']==='cancelled'&&$original['reason']==='consent_withdrawn'&&$box->open('job:left:'.$campaign,$original['ciphertext'])===[],
    'withdrawal cancels and redacts a campaign without deleting its original job');
expiryCheck(NewsletterExpiry::run($db,$box,'right',$ids)===101&&$count('khn_newsletter_subscribers',"club_id='right'")===3,
    'targeted selection crosses the batch boundary without losing a valid contact');

// A club with large, encrypted campaign bodies must not buffer a whole page of attachments.
$insert->execute(['large',$ids[0],'withdrawn@example.invalid','Synthetic','unsubscribed']);
$large=$db->prepare("INSERT INTO native_delivery_jobs(id,club_id,dedupe,kind,actor_id,authority,capability,due_at,status,ciphertext)
    VALUES(?,'large',?,'campaign','admin','local','publish','2020-01-01','pending',?)");
$db->beginTransaction();
foreach(array_slice($ids,0,32) as $id){
    $j=bin2hex(random_bytes(16));
    $large->execute([$j,hash('sha256',$j),$box->seal('job:large:'.$j,['subscriber'=>$id,'body'=>str_repeat('x',512*1024)])]);
}
$db->commit();
memory_reset_peak_usage();
$startMemory=memory_get_usage();
$removed=NewsletterExpiry::run($db,$box,'large');
$extra=memory_get_peak_usage()-$startMemory;
echo "Campaign cleanup peak delta $extra bytes\n";
expiryCheck($removed===1&&$extra<12*1024*1024&&$count('native_delivery_jobs',"club_id='large' AND status='pending'")===31,
    'streamed cleanup retains unrelated large encrypted campaigns with bounded memory');

// Repeated withdrawals must not re-lock each already redacted campaign.
$insert->execute(['archive',$ids[0],'former@example.invalid','Synthetic','unsubscribed']);
$archived=$db->prepare("INSERT INTO native_delivery_jobs(id,club_id,dedupe,kind,actor_id,authority,capability,due_at,status,ciphertext,reason)
    VALUES(?,'archive',?,?,'admin','local','publish','2020-01-01',?,?,'consent_withdrawn')");
$db->beginTransaction();
for($i=0;$i<1000;++$i){
    $j=bin2hex(random_bytes(16));
    $archived->execute([$j,hash('sha256',$j),'campaign',$i%2?'cancelled':'sent',$box->seal('job:archive:'.$j,[])]);
}
$db->commit();
$archiveHash=ownOriginalDatabaseHash($db,['native_delivery_jobs']);
$before=$status();
$start=hrtime(true);
$removed=NewsletterExpiry::run($db,$box,'archive',null,$issues);
$ms=round((hrtime(true)-$start)/1e6,2);
$selects=$status()['Com_select']-$before['Com_select'];
echo "1000 redacted campaigns: $selects SELECT, $ms ms\n";
expiryCheck($removed===1&&$issues===0&&ownOriginalDatabaseHash($db,['native_delivery_jobs'])===$archiveHash,
    'redacted sent and cancelled campaigns remain byte-for-byte unchanged');
expiryCheck($selects<=4,'withdrawal never performs an individual lookup for each redacted campaign');

for ($i=0;$i<10;++$i) {
    expiryCheck(NewsletterRecipients::indexLegacy($db,$box,'archive')===100,'one bounded migration batch of authenticated campaign bodies');
}
expiryCheck(NewsletterRecipients::indexLegacy($db,$box,'archive')===0&&
    $count('native_delivery_jobs',"club_id='archive' AND recipient_key=''")===1000,
    'redacted originals have no recipient link and leave the migration queue');
$insert->execute(['archive',$ids[1],'another@example.invalid','Synthetic','unsubscribed']);
$before=$status();
$start=hrtime(true);
$removed=NewsletterExpiry::run($db,$box,'archive',null,$issues);
$ms=round((hrtime(true)-$start)/1e6,2);
$selects=$status()['Com_select']-$before['Com_select'];
echo "1000 indexed redacted campaigns: $selects SELECT, $ms ms\n";
expiryCheck($removed===1&&$issues===0&&$selects<=4,'indexed archive ignored during another withdrawal');

$insert->execute(['archive',$ids[2],'withdrawal@example.invalid','Synthetic','unsubscribed']);
$key=NewsletterRecipients::key($box,'archive',$ids[2]);
expiryCheck(strlen($key)===64&&$key!==NewsletterRecipients::key($box,'other',$ids[2])
    &&$key!==NewsletterRecipients::key(new SecretBox(random_bytes(32)),'archive',$ids[2]),
    'recipient lookup is private and scoped to the club');
$db->beginTransaction();
for ($i=0;$i<205;++$i) {
    $id=bin2hex(random_bytes(16));
    $archived->execute([$id,hash('sha256',$id),$i%2?'confirm':'reminder','cancelled',$box->seal('job:archive:'.$id,[])]);
}
foreach (['campaign','renewal','confirm'] as $kind) {
    $id=bin2hex(random_bytes(16));
    $archived->execute([$id,hash('sha256',$id),$kind,$kind==='confirm'?'processing':'sent',
        $box->seal('job:archive:'.$id,$kind==='campaign'?['subscriber'=>$ids[2]]:[])]);
}
$db->commit();
for ($i=0;$i<3;++$i) NewsletterRecipients::indexLegacy($db,$box,'archive');
expiryCheck($count('native_delivery_jobs',"club_id='archive' AND recipient_key='$key' AND kind='campaign'")===1,
    'a legacy reason cannot hide an unredacted campaign');
$before=$status();
$removed=NewsletterExpiry::run($db,$box,'archive',null,$issues);
$after=$status();
expiryCheck($removed===1&&$issues===0&&$after['Com_select']-$before['Com_select']<=10
    &&$after['Com_delete']-$before['Com_delete']<=12,'legacy confirmations are rechecked and erased in batches');
expiryCheck($count('native_delivery_jobs',"club_id='archive'")===1003
    &&$count('native_delivery_jobs',"club_id='archive' AND kind='campaign' AND recipient_key=''")===1001
    &&$count('native_delivery_jobs',"club_id='archive' AND kind='confirm' AND status='processing'")===1
    &&$count('native_delivery_jobs',"club_id='archive' AND kind='renewal'")===1,
    'processing confirmations, empty renewals and campaign originals survive legacy cleanup');

// A worker page can contain 100 withdrawals. Suppression must survive retries and anonymisation.
foreach(['withdrawn','previous'] as $club){
    $expected=[];
    $db->beginTransaction();
    foreach(array_slice($ids,0,100) as $i=>$id){
        $email=$i===99?'gone@removed.invalid':"Member-$i@example.invalid";
        $insert->execute([$club,$id,$email,'Synthetic',$club==='withdrawn'?'unsubscribed':'pending']);
        if($club==='previous')$consent->execute([substr(hash('sha256',$club.$id),0,32),$club,$id]);
        if($i!==99)$expected[]=$box->fingerprint('email:'.strtolower($email));
    }
    $db->prepare("INSERT INTO native_newsletter_blocks VALUES(?,?,'2020-01-01')")->execute([$club,$expected[0]]);
    $db->commit();
    $before=$status();
    $removed=NewsletterExpiry::run($db,$box,$club,null,$issues);
    $inserts=$status()['Com_insert']-$before['Com_insert'];
    echo "100 $club subscribers: $inserts INSERT\n";
    $lookup=$db->prepare('SELECT email_hash,created_at FROM native_newsletter_blocks WHERE club_id=?');
    $lookup->execute([$club]);
    $blocks=$lookup->fetchAll(PDO::FETCH_KEY_PAIR);
    $actual=array_keys($blocks);
    sort($actual,SORT_STRING);
    sort($expected,SORT_STRING);
    expiryCheck($removed===100&&$issues===0&&$actual===$expected&&in_array('2020-01-01 00:00:00',$blocks,true),
        "$club suppression preserves the existing record and skips removed addresses");
    expiryCheck($inserts===1,"$club suppression writes one batch per worker page");
}
