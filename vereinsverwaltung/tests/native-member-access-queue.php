<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\TestSupport;
use Kulturhus\Verein\Database;
use Kulturhus\Verein\Infrastructure\Database\{MemberAccessQueue,WelcomeQueue};

$config=TestSupport::config();
if($config['owner']!=='isolated-native-ci'||$config['label']!=='native-member-access-queue')
    throw new RuntimeException('Isolated access queue fixture required');
$db=TestSupport::db();
Database::migrate($db);
function check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
check(MemberAccessQueue::supported($db),'test server supports invisible generated columns');
$drop="ALTER TABLE manual_member_accounts DROP INDEX member_access_queue,
    DROP COLUMN dvm_access_kind,DROP COLUMN dvm_access_created";
$db->exec($drop);
$db->exec("INSERT INTO clubs VALUES('a','Sample'),('b','Other');
    SET SESSION cte_max_recursion_depth=20000;
    INSERT INTO contacts(id,club_id,kind,name,email) WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<20000)
        SELECT CONCAT('p',i),'a','person',CONCAT('Person ',i),CONCAT('name',i,'@example.invalid') FROM seq;
    INSERT INTO contacts(id,club_id,kind,name) VALUES ('p1','b','person','Other');
    INSERT INTO manual_member_accounts(club_id,contact_id,email,username,creation_key,state,send_mail,mail_status,requested_by,created_at)
        SELECT club_id,id,email,id,id,'ready',1,'sent','admin','2020-01-02T10:00:00+00:00' FROM contacts;
    UPDATE manual_member_accounts SET state='prepared',send_mail=0,mail_status='disabled' WHERE contact_id IN('p1','p2','p3','p4','p5');
    UPDATE manual_member_accounts SET mail_status='pending',created_at='2020-01-01T10:00:00+00:00' WHERE contact_id IN('p11','p12','p13');
    UPDATE manual_member_accounts SET mail_status='sending' WHERE contact_id='p14';
    UPDATE manual_member_accounts SET mail_status='uncertain' WHERE contact_id='p15';
    UPDATE manual_member_accounts SET mail_status='pending',send_mail=0 WHERE contact_id='p16'");
$original=static function()use($db):string{
    $hash=hash_init('sha256');
    $q=$db->query('SELECT * FROM manual_member_accounts ORDER BY club_id,contact_id');
    while($row=$q->fetch(PDO::FETCH_ASSOC))hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR)."\n");
    return hash_final($hash);
};
$expected=$original();
$stats=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN
    ('Handler_read_next','Handler_read_rnd_next','Handler_read_key','Com_select','Sort_rows')")->fetchAll(PDO::FETCH_KEY_PAIR);
$measure=static function(string $label,bool $send,bool $bounded=true)use($db,$stats):array{
    $before=$stats();$start=hrtime(true);
    $rows=MemberAccessQueue::next($db,'a',$send,20);
    $ms=(hrtime(true)-$start)/1e6;
    $diff=$stats();
    foreach($before as$key=>$v)$diff[$key]-=$v;
    echo $label.' '.round($ms,2).' ms '.json_encode($diff)."\n";
    if($bounded)check($diff['Com_select']===1&&$diff['Handler_read_next']<50&&$diff['Handler_read_rnd_next']<50&&$diff['Sort_rows']<=40,
        "$label reads at most two short ordered lists");
    return array_column($rows,'contact_id');
};
$pending=['p11','p12','p13','p1','p2','p3','p4','p5'];
check($measure('prior schema',true,false)===$pending,'older installation can run before maintenance');
check($original()===$expected,'selecting candidates never changes the queue');
Database::migrate($db);
Database::migrate($db);
check($original()===$expected,'two maintenance runs preserve every visible value and column');
check($measure('mixed',true)===$pending,'only actionable invitations and preparations in oldest-first order');
check($measure('offline',false)===array_slice($pending,3),'without transport only accounts to prepare qualify');
check(array_column(MemberAccessQueue::next($db,'b',true,1),'contact_id')===['p1'],'another club sees only its own request');
$db->exec("UPDATE manual_member_accounts SET state='ready',send_mail=1,mail_status='sent' WHERE club_id='a'");
check($measure('idle',true)===[],'no work after 20000 completed requests');
$db->exec("UPDATE manual_member_accounts SET state=IF(MOD(CAST(SUBSTRING(contact_id,2) AS UNSIGNED),2),'prepared','ready'),
    mail_status='pending' WHERE club_id='a' AND CAST(SUBSTRING(contact_id,2) AS UNSIGNED)<=4000");
foreach([true,false] as$send){
    $where=$send?"(state='prepared' OR (state='ready' AND send_mail=1 AND mail_status='pending'))":"state='prepared'";
    $reference=$db->query("SELECT contact_id FROM manual_member_accounts WHERE club_id='a' AND $where
        ORDER BY created_at,contact_id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
    check($measure($send?'backlog with mail':'backlog offline',$send)===$reference,
        '4000 waiting requests preserve priority and contact tie-break');
    check(array_column(MemberAccessQueue::next($db,'a',$send,3),'contact_id')===array_slice($reference,0,3),
        'the limit applies to the merged result');
}
$dropWelcome='ALTER TABLE membership_welcome DROP INDEX member_welcome_queue,
    DROP COLUMN dvm_welcome_kind,DROP COLUMN dvm_welcome_created';
$db->exec($dropWelcome);
$db->exec('ALTER TABLE membership_applications DROP INDEX applications_club_status_date,
    DROP COLUMN dvm_application_status,DROP COLUMN dvm_application_date');
$db->exec("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
    SELECT id,club_id,id,id,'aktiv','2020-01-02' FROM contacts;
    INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at)
    SELECT id,club_id,id,'accepted','{}','{}','{}',1,'2020-01-02' FROM contacts;
    INSERT INTO membership_welcome(club_id,application_id,contact_id,membership_id,email,payload,welcome_status,invoice_status,created_at,account_ack_at)
    SELECT club_id,id,id,id,email,'{}','sent','skipped','2020-01-02','2020-01-02' FROM contacts;
    UPDATE membership_welcome SET welcome_status='pending',account_ack_at=NULL WHERE application_id='p1'");
$queue=static function(string $club)use($db):array{
    return array_map(static fn(array $rows)=>array_column($rows,'application_id'),[
        WelcomeQueue::pending($db,$club),WelcomeQueue::cleanups($db,$club),WelcomeQueue::invoices($db,$club)
    ]);
};
$db->exec("INSERT INTO actors(id,club_id,role,is_superuser) VALUES ('board-a','a','members',1)");
$catalogue=new \Kulturhus\Verein\MembershipApplicationCatalogue($db,'board-a');
$originalPage=$catalogue->page(['status'=>'accepted']);
check(count($originalPage['delivery'])===6,'visible delivery status works before maintenance');
check($queue('a')===[['p1'],[],[]],'old schema selects a pending welcome before maintenance');
Database::migrate($db);
Database::migrate($db);
check($catalogue->page(['status'=>'accepted'])===$originalPage,'indexed admissions preserve the entire visible page');
$before=$stats();
check($catalogue->page()['total']===0,'no pending application in completed history');
$after=$stats();
check($after['Handler_read_next']-$before['Handler_read_next']<50,'empty pending list skips all accepted applications');
check($queue('a')===[['p1'],[],[]],'maintenance preserves existing welcome status');
$db->exec("UPDATE membership_welcome SET welcome_status='sent',account_ack_at=created_at WHERE club_id='a'");
$db->query('ANALYZE TABLE membership_welcome,membership_applications')->fetchAll();
$bounded=static function(string $label)use($db,$queue,$stats):array{
    $before=$stats();
    $rows=$queue('a');
    $diff=$stats();
    foreach($before as$key=>$v)$diff[$key]-=$v;
    echo $label.' '.json_encode($diff)."\n";
    check($diff['Com_select']===3&&$diff['Handler_read_next']<80&&$diff['Handler_read_rnd_next']<90&&$diff['Sort_rows']<=40,
        "$label avoids completed history in all three stages");
    return $rows;
};
check($bounded('idle welcome')===[[],[],[]]&&$queue('b')===[['p1'],[],[]],'same application key isolated by club');
$db->exec("UPDATE membership_welcome SET welcome_status='pending',account_ack_at=NULL
    WHERE club_id='a' ORDER BY application_id LIMIT 4000;
    UPDATE membership_welcome SET account_ack_at=NULL
    WHERE club_id='a' AND welcome_status='sent' ORDER BY application_id LIMIT 4000;
    UPDATE membership_welcome SET invoice_status='waiting'
    WHERE club_id='a' AND welcome_status='sent' AND account_ack_at IS NULL ORDER BY application_id LIMIT 12");
$reference=static fn(string $where)=>$db->query("SELECT application_id FROM membership_welcome
    WHERE club_id='a' AND $where ORDER BY created_at,application_id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
check($bounded('backlog welcome')===[$reference("welcome_status='pending'"),
    $reference("welcome_status='sent' AND account_ack_at IS NULL"),[]],
    'first twenty per stage, including combined cleanup and invoice work, with stable tie-breaks');

// All twenty oldest candidates belong to the same busy cohort. Every
// selection returns only free records and releases its locks before work.
$locker=TestSupport::db();
$first=$reference("welcome_status='pending'");
$next=$db->query("SELECT application_id FROM membership_welcome
    WHERE club_id='a' AND welcome_status='pending' ORDER BY created_at,application_id LIMIT 20 OFFSET 20")->fetchAll(PDO::FETCH_COLUMN);
$marks=implode(',',array_fill(0,count($first),'?'));
foreach(['contacts'=>'id','memberships'=>'id','membership_applications'=>'id',
    'manual_member_accounts'=>'contact_id','membership_welcome'=>'application_id'] as$table=>$id){
    $locker->beginTransaction();
    try{
        $hold=$locker->prepare("SELECT $id FROM $table WHERE club_id='a' AND $id IN ($marks) FOR UPDATE");
        $hold->execute($first);
        check(count($hold->fetchAll())===20,"twenty $table rows locked on a second connection");
        $free=WelcomeQueue::pending($db,'a');
        check(array_column($free,'application_id')===$next&&!$db->inTransaction(),
            "a full group of locked $table rows cannot hide later admissions");
        check($queue('b')===[['p1'],[],[]],"identical foreign IDs remain independent of $table locks");
        $claim=$locker->prepare("SELECT application_id FROM membership_welcome WHERE club_id='a' AND application_id=? FOR UPDATE NOWAIT");
        $claim->execute([$next[0]]);
        check($claim->fetchColumn()===$next[0],'selection retains no claim on the next admission');
    }finally{$locker->rollBack();}
}
check(array_column(WelcomeQueue::pending($db,'a'),'application_id')===$first,
    'released admissions regain priority with no queue writes');
$db->exec('ALTER TABLE membership_welcome DROP INDEX member_welcome_queue');
check(array_column(WelcomeQueue::pending($db,'a'),'application_id')===$first,
    'unfinished maintenance uses the nonlocking compatibility read');
Database::migrate($db);

$db->exec('ALTER TABLE manual_member_accounts DROP INDEX member_access_queue');
Database::migrate($db);
check(count($measure('resumed maintenance',true))===20,'maintenance can resume after the column step');
$db->exec($drop);
$db->exec("ALTER TABLE manual_member_accounts ADD COLUMN dvm_access_kind TINYINT GENERATED ALWAYS AS (0) VIRTUAL INVISIBLE");
try{
    Database::migrate($db);
    throw new RuntimeException('unexpected existing column was accepted');
}catch(RuntimeException $error){
    check(str_contains($error->getMessage(),'Abweichende Spalte'),'maintenance refuses an incompatible pre-existing column');
}
