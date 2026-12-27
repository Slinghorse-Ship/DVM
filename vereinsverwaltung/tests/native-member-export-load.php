<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{Database,MemberWorkbook,Registry};

$config=TestSupport::config();
if($config['owner']!=='isolated-native-ci'||$config['label']!=='native-member-export-load'
    ||$config['host']!=='127.0.0.1'||(int)$config['port']!==13371)throw new RuntimeException('Isolated export fixture required');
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
    INSERT INTO member_families(club_id,id,name,payer_contact_id) VALUES('a','pair','Family 1','p1');
    INSERT INTO member_family_people VALUES('a','p1','pair'),('a','p2','pair');
    INSERT INTO contacts(id,club_id,kind,name) VALUES ('p1','b','person','Someone else'),('outside','b','person','Foreign');
    INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on,ends_on) VALUES
        ('p1','b','p1','NR-0001','aktiv','2020-01-01',NULL),
        ('early','a','p3','PAST-03','ehemalig','2010-01-01','2018-12-31');
    UPDATE memberships SET starts_precision='year' WHERE club_id='a' AND id='p3';
    UPDATE memberships SET status='ehemalig',ends_on='2022-01-01' WHERE club_id='a' AND id='p4'");
Database::ensureContributionRates($setup);
$db=$connect();
$registry=new Registry($db,'admin-a');
$stats=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Com_insert','Bytes_sent')")->fetchAll(PDO::FETCH_KEY_PAIR);
$writer=$connect();
$writer->beginTransaction();
try{
    $writer->exec("UPDATE contacts SET name='Pending' WHERE club_id='a' AND id='p1'");
    $before=$stats();
    $start=hrtime(true);
    $bytes=$registry->exportMemberWorkbook('members','');
    $ms=(hrtime(true)-$start)/1e6;
    $cost=$stats();
    foreach($before as$key=>$v)$cost[$key]-=$v;
    echo json_encode(compact('ms','cost'))."\n";
    check(str_starts_with($bytes,'PK')&&$cost['Com_select']<=6&&$cost['Com_insert']===1&&$cost['Bytes_sent']<180000
        &&$writer->inTransaction()&&!$db->inTransaction(),'999 members share a bounded export without waiting for the club writer');
    $ids=array_map(fn($i)=>"p$i",range(100,1));
    foreach(['','2021-08-03']as$day){
        $fields=$day?['name','member_number','as_of']:['name','email'];
        $before=$stats();
        $csv=$registry->exportContacts($ids,$fields,'csv',$day);
        $after=$stats();
        check($after['Com_select']-$before['Com_select']<=3&&$after['Com_insert']-$before['Com_insert']===1
            &&substr_count($csv,"\r\n")===101&&str_contains($csv,'Person 0100')&&strpos($csv,'Person 0100')<strpos($csv,'Person 0001')
            &&str_contains($csv,'Person 0001')&&!str_contains($csv,'Pending')&&!str_contains($csv,'Someone else')
            &&(!$day||str_contains($csv,'NR-0001;2021-08-03')),'100 selected contacts keep their order and committed data for '.($day?:'today'));
    }
}finally{$writer->rollBack();}
$read=static fn(string $scope,string $q='')=>MemberWorkbook::records($db,'admin-a',$scope,$q);
$rows=$read('members');
check(count($rows)===999&&$rows[0]['name']==='Person 0001'&&$rows[2]['start']==='2020'
    &&$rows[2]['number']==='NR-0003'&&$rows[2]['annual_fee']==='48.00','re-entry exports only the latest period with year precision');
check($rows[0]['annual_fee']==='72.00'&&$rows[1]['annual_fee']==='0.00'&&$rows[0]['family_payer']==='ja'
    &&$rows[1]['family_payer']==='nein'&&$rows[1]['family_key']==='ID:pair','only the explicit family payer carries the family fee');
check(count($read('current'))===998&&array_column($read('former'),'_contact_id')===['p4']
    &&!$read('members','PAST-03')&&array_column($read('members','NR-0003'),'_contact_id')===['p3']
    &&$read('members',' old-999 ')[0]['_contact_id']==='p999'
    &&$read('members','NAME51@')[0]['_contact_id']==='p51','status and search follow the current membership and authorized contact');
deny(fn()=>$registry->exportContacts(['p1','outside'],['name']),'mixed-club selection is rejected in full');
deny(fn()=>(new Registry($db,'viewer'))->exportMemberWorkbook('members',''),'ordinary member cannot export the club');
$setup->exec("INSERT INTO contacts(id,club_id,kind,name) VALUES ('extra','a','person','Extra');
    INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES ('extra','a','extra','1000','aktiv','2020-01-01')");
$mode=$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
deny(fn()=>$registry->exportMemberWorkbook('members',''),'a thousandth member rejects the whole workbook');
check(!$db->inTransaction()&&$mode===$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)
    &&(int)$db->query("SELECT COUNT(*) FROM audit_events WHERE club_id='a' AND action IN ('members.excel.exported','contacts.exported')")->fetchColumn()===3
    &&count($read('former'))===1,'rejected exports leave no audit entry, transaction or unbuffered cursor');

$db->beginTransaction();
try{
    $db->exec("UPDATE contacts SET name='Pending export' WHERE club_id='a' AND id='p3'");
    $csv=$registry->exportContacts(['p3'],['name']);
    deny(fn()=>$registry->exportContacts(['p3','outside'],['name']),'mixed selection still fails inside another transaction');
    check($db->inTransaction()&&str_contains($csv,'Pending export'),
        'nested export sees its caller changes without committing them');
}finally{if($db->inTransaction())$db->rollBack();}
check((int)$setup->query("SELECT COUNT(*) FROM audit_events WHERE club_id='a' AND action='contacts.exported'")->fetchColumn()===2,
    'outer rollback removes its export event');
$setup->exec("UPDATE actors SET active=0 WHERE id='admin-a'");
deny(fn()=>$registry->exportContacts(['p3'],['name']),'the next contact export sees access revocation');
deny(fn()=>$registry->exportMemberWorkbook('former',''),'the next workbook export sees access revocation');
