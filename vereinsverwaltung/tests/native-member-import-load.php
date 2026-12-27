<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{Database,DocumentCatalog,MemberImport,Registry};

$config=TestSupport::config();
if($config['owner']!=='isolated-native-ci'||$config['label']!=='native-member-import-load'
    ||$config['host']!=='127.0.0.1'||(int)$config['port']!==13371)throw new RuntimeException('Isolated import fixture required');
$setup=TestSupport::db();
SchemaRegistry::install($setup);
$connect=static function()use($config){
    $db=Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$config['database'].';charset=utf8mb4',$config['username'],$config['password']);
    $db->bindManagerClub('a');
    return $db;
};
function check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
function deny(callable $fn,string $label):void{
    try{$fn();}catch(DomainException){check(true,$label);return;}
    throw new RuntimeException($label);
}
$setup->exec("INSERT INTO clubs VALUES('a','Sample'),('b','Other');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin-a','a','members',1),('viewer','a','member',0);
    INSERT INTO contacts(id,club_id,kind,name,email,legacy_member_number) WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<999)
        SELECT CONCAT('p',i),'a','person',CONCAT('Person ',LPAD(i,4,'0')),CONCAT('name',i,'@example.invalid'),CONCAT('OLD-',i) FROM seq;
    INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
        SELECT id,club_id,id,CONCAT('NR-',LPAD(SUBSTRING(id,2),4,'0')),'aktiv','2020-01-01' FROM contacts WHERE club_id='a';
    UPDATE contacts SET notes=REPEAT('z',5000);
    INSERT INTO contacts(id,club_id,kind,name) VALUES ('p1','b','person','New 1'),('former','a','person','Existing Contact');
    INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on,ends_on) VALUES
        ('p1','b','p1','E-1','aktiv','2020-01-01',NULL),
        ('early','a','p3','PAST-03','ehemalig','2010-01-01','2018-12-31');
    UPDATE contacts SET archived_at='2024-01-01' WHERE club_id='a' AND id='p5'");
$db=$connect();
$service=new MemberImport($db,'admin-a');
$book=static fn(array $lines)=>['date1904'=>false,'sheets'=>[['name'=>'People','rows'=>[
    ['Name','Mitgliedsnummer','Eintritt','E-Mail','Austritt','Status','Alte Mitgliedsnummer'],...$lines
]]]];
$map=MemberImport::suggest($book([]))['mapping'];
$preview=static fn($file)=>$service->preview($file,0,1,$map);
$apply=static fn($file,$hash)=>$service->apply($file,0,1,$map,'',$hash);
$hints=$preview($book([['PERSON   0003','PAST-03'],['Person 0005'],['New 1','E-1','2019','NAME1@example.invalid'],
    ['Other Name','','2019','','','','old-6']]))['rows'];
check(array_column($hints,'state')===['existing','review','new','review']
    &&$hints[0]['matches'][0]['numbers']===['PAST-03','NR-0003']&&$hints[1]['matches'][0]['archived']
    &&array_column($hints[2]['shared_email'],'id')===['p1']&&$hints[3]['matches'][0]['id']==='p6',
    'history, archived records, normalized names, shared emails and old numbers stay club scoped');
$lines=[];
for($i=1;$i<=999;$i++){
    $lines[]=["New $i",$i%3?"E-$i":'','2019',$i%2?"person$i@example.invalid":'',
        $i%5?'':'2023-02-01',$i%7?'aktiv':'passiv',"LEG-$i"];
}
$file=$book($lines);
deny(fn()=>(new MemberImport($db,'viewer'))->preview($file,0,1,$map),'no preview without write access');
$stats=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN
    ('Com_select','Com_insert','Com_update','Handler_read_next','Bytes_sent')")->fetchAll(PDO::FETCH_KEY_PAIR);
$measure=static function(string $label,callable $fn)use($stats){
    $before=$stats();$start=hrtime(true);
    $output=$fn();
    $ms=(hrtime(true)-$start)/1e6;
    $diff=$stats();
    foreach($before as$key=>$v)$diff[$key]-=$v;
    echo $label.' '.round($ms,1).' ms '.json_encode($diff)."\n";
    check($diff['Com_select']<55&&$diff['Com_insert']<50&&$diff['Com_update']<8,
        "$label uses bounded statements for 999 new members");
    // Native prepared inserts also return metadata for each bound parameter.
    // Both limits stay below the 5 MB of profile notes alone.
    $limit=$label==='preview'?600000:2800000;
    check($diff['Handler_read_next']<12000&&$diff['Bytes_sent']<$limit,
        "$label avoids repeated club scans and transfer of private notes");
    return $output;
};
$result=$measure('preview',fn()=>$preview($file));
check($result['rows'][2]['proposed_number']==='M-2019-000001'&&$result['rows'][998]['proposed_number']==='M-2019-000333'
    &&!isset($result['rows'][0]['proposed_number']),'preview distinguishes generated and explicit numbers in workbook order');
$hash=$result['hash'];
$setup->exec("INSERT INTO number_counters(club_id,kind,next_number) VALUES('a','member',40)");
deny(fn()=>$apply($file,$hash),'a changed numbering counter requires review before saving');
$setup->exec("DELETE FROM number_counters WHERE club_id='a' AND kind='member'");
$setup->exec("INSERT INTO assigned_numbers VALUES('a','member','M-2019-000001','reserved')");
check($preview($file)['rows'][2]['state']==='review','reserved automatic number cannot be offered as free');
$setup->exec("DELETE FROM assigned_numbers WHERE club_id='a' AND namespace='member'");
deny(fn()=>(new MemberImport($db,'viewer'))->apply($file,0,1,$map,'',$hash),'no write with another actor’s confirmation');
$setup->exec("UPDATE contacts SET notes='changed' WHERE club_id='a' AND id='p1'");
deny(fn()=>$apply($file,$hash),'even an unmatched private note invalidates the preview');
$hash=$preview($file)['hash'];
$setup->exec("UPDATE memberships SET starts_precision='year' WHERE club_id='a' AND id='early'");
deny(fn()=>$apply($file,$hash),'changes to a historic period invalidate the preview');
$hash=$preview($file)['hash'];
$setup->beginTransaction();
try{
    $setup->exec("UPDATE contacts SET name='Pending' WHERE club_id='a' AND id='p1'");
    try{$apply($file,$hash);throw new RuntimeException('missed conflict');}
    catch(DomainException $e){check($e->getCode()===503&&!$db->inTransaction(),'locked contact stops import, releases cursor and transaction');}
}finally{$setup->rollBack();}

$similar=$book([['A','E-März','2019'],['B','E-Marz','2019'],['C','PÄST-03','2019']]);
$conflicts=$preview($similar);
check(array_column($conflicts['rows'],'state')===['review','review','review']
    &&str_contains($conflicts['rows'][0]['note'],'mehrfach')&&str_contains($conflicts['rows'][2]['note'],'vergeben'),
    'collation conflicts within the workbook and with historical numbers are visible before confirmation');
deny(fn()=>$apply($similar,$conflicts['hash']),'collation conflicts also block locked confirmation');

$bad=$file;
$bad['sheets'][0]['rows'][998][1]='M-2019-000333';
$badPreview=$preview($bad);
check($badPreview['rows'][997]['state']==='review'&&$badPreview['rows'][998]['state']==='review',
    'automatic and explicit number conflict flags both lines');
deny(fn()=>$apply($bad,$badPreview['hash']),'conflicting proposed number rejected');
// Reproduce a race after review and verify the final unique key still
// rolls back earlier groups, their document folders and counter changes.
$late=$result['rows'];
$late[997]['record']['number']='M-2019-000333';
try{
    (new Registry($db,'admin-a'))->importMembers(fn()=>$late);
    throw new RuntimeException('missed conflict');
}catch(DomainException $e){
    check(($e->getPrevious()->errorInfo[1]??null)===1062,'late number conflict reaches the unique constraint');
}
unset($late,$result,$badPreview);
$number=static fn(string $sql)=>(int)$setup->query($sql)->fetchColumn();
check($number("SELECT COUNT(*) FROM contacts WHERE club_id='a'")===1000
    &&$number("SELECT COUNT(*) FROM memberships WHERE club_id='a'")===1000,'late error rolls back all previous groups');
foreach(['audit_events','document_folders','document_sources','manual_member_accounts','assigned_numbers','number_counters']as$table)
    check($number("SELECT COUNT(*) FROM $table WHERE club_id='a'")===0,"rollback leaves no $table");
$root=DocumentCatalog::folder($setup,'a',['Kontakte'],'members');
$setup->prepare("UPDATE document_folders SET admission_only=1 WHERE club_id='a' AND id=?")->execute([$root]);
$setup->beginTransaction();
try{
    $setup->exec("UPDATE contacts SET name='Pending' WHERE club_id='b' AND id='p1'");
    $ids=$measure('apply',fn()=>$apply($file,$hash));
}finally{$setup->rollBack();}
check(count(array_unique($ids))===999&&$number("SELECT COUNT(*) FROM contacts WHERE club_id='b'")===1,
    'another club can write the same profile key during import');
check($number("SELECT COUNT(*) FROM memberships WHERE club_id='a' AND starts_precision='year' AND starts_on='2019-01-01'")===999
    &&$number("SELECT COUNT(*) FROM memberships WHERE club_id='a' AND ends_on='2023-02-01' AND version=2 AND status='ehemalig'")===199,
    'year precision and end dates preserved');
check($number("SELECT COUNT(*) FROM manual_member_accounts WHERE club_id='a' AND send_mail=0 AND mail_status='disabled'")===800
    &&$number("SELECT COUNT(*) FROM manual_member_accounts WHERE club_id='a' AND state='needs_address'")===400,
    'only current members get onboarding, never a mail');
check($number("SELECT COUNT(*) FROM assigned_numbers a JOIN memberships m ON m.club_id=a.club_id
    AND m.id=a.object_id AND m.member_number=a.value WHERE a.club_id='a' AND a.namespace='member'")===333
    &&$number("SELECT next_number FROM number_counters WHERE club_id='a' AND kind='member'")===334,
    'only automatic numbers advance the counter and reservations match their owners');
check($number("SELECT COUNT(DISTINCT f.id) FROM document_sources s JOIN document_folders f ON f.club_id=s.club_id AND f.id=s.folder_id
    JOIN document_folders parent ON parent.club_id=f.club_id AND parent.id=f.parent_id WHERE s.club_id='a' AND parent.name='Mitglieder'
    AND f.admission_only=1 AND s.source_type='contact' AND s.available=1")===999,
    'separate personal folders preserve inherited protection');
check($number("SELECT COUNT(*) FROM audit_events WHERE club_id='a' AND actor_id='admin-a'")===3196
    &&$number("SELECT COUNT(*) FROM audit_events WHERE club_id='a' AND action='membership.ended.aktiv' AND object_version=2")===199,
    'complete audit trail for new, active and former members');
deny(fn()=>$apply($file,$hash),'stale replay blocked after success');
check($apply($file,$preview($file)['hash'])===[],'a repeated workbook adds nothing');
$mixed=$book([['Before','','2019'],['Existing Contact','','2019','','','','LEG-C'],['After','','2019']]);
$ordered=$apply($mixed,$preview($mixed)['hash']);
check($ordered[1]==='former'&&$setup->query("SELECT member_number FROM memberships WHERE club_id='a' AND contact_id='former'")->fetchColumn()==='M-2019-000335',
    'conversion between two new profiles preserves workbook numbering order');

Database::ensureContributionRates($setup);
$familyRows=[['Name','Mitgliedsnummer','Eintritt','Familienkennung','Familienbezeichnung','Familien-Beitragszahler']];
for($i=0;$i<100;$i++){
    $group=(string)intdiv($i,2);
    $familyRows[]=["Relative $i","F-$i",'2020',$group,"Family $group",$i%2?'ja':'nein'];
}
$families=['date1904'=>false,'sheets'=>[['name'=>'Families','rows'=>$familyRows]]];
$mapping=MemberImport::suggest($families)['mapping'];
$review=$service->preview($families,0,1,$mapping);
check($review['rows'][0]['record']['_annual_cents']===0&&$review['rows'][1]['record']['_annual_cents']===7200,
    'only the named payer owes the family rate');
$before=$stats();
$people=$service->apply($families,0,1,$mapping,'',$review['hash']);
$after=$stats();
check($after['Com_select']-$before['Com_select']<40&&$after['Com_insert']-$before['Com_insert']<20,
    '50 families need no per-profile query or insert');
check($number("SELECT COUNT(*) FROM member_families f JOIN contacts c ON c.club_id=f.club_id AND c.id=f.payer_contact_id
    WHERE f.club_id='a' AND f.version=3 AND c.name=CONCAT('Relative ',CAST(SUBSTRING(f.name,8) AS UNSIGNED)*2+1)")===50
    &&$number("SELECT COUNT(*) FROM member_family_people WHERE club_id='a'")===100,'child-first families keep their payer and revision');
$events=$setup->query("SELECT object_id FROM audit_events WHERE club_id='a' AND action LIKE 'family.assigned.%' ORDER BY sequence")->fetchAll(PDO::FETCH_COLUMN);
check(count($events)===100&&array_slice($events,0,4)===[$people[1],$people[0],$people[3],$people[2]],
    'family audit follows payer-first order for every group');
$original=(new Registry($db,'admin-a'))->family($people[0]);
$families['sheets'][0]['rows']=[$familyRows[0],['Further relative','F-100','2020','ID:'.$original['id'],'Family 0','nein']];
$review=$service->preview($families,0,1,$mapping);
$extra=$service->apply($families,0,1,$mapping,'',$review['hash']);
$joined=(new Registry($db,'admin-a'))->family($extra[0]);
check($joined['id']===$original['id']&&$joined['payer_contact_id']===$people[1]&&(int)$joined['version']===4&&count($joined['people'])===3,
    'joining an existing family keeps the reviewed payer and members');
