<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
require_once __DIR__.'/mysql-bootstrap.php';
require_once __DIR__.'/support/mysql-schema-proof.php';

use Kulturhus\Verein\Database;
use Kulturhus\Verein\Infrastructure\Database\{MemberAccessQueue,WelcomeQueue};
use Kulturhus\Verein\Tests\{MySqlFixture,MySqlSchemaProof};

$db=MySqlFixture::connect();
Database::migrate($db);
$db->exec("INSERT INTO clubs VALUES('a','Sample'),('b','Other');
    INSERT INTO contacts(id,club_id,kind,name) VALUES ('p','a','person','First'),('p','b','person','Second');
    INSERT INTO manual_member_accounts(club_id,contact_id,email,username,creation_key,state,send_mail,mail_status,requested_by,created_at)
    VALUES ('a','p','a@example.invalid','first','one','prepared',0,'disabled','admin-a','2020-01-02T10:00:00+00:00'),
           ('b','p','b@example.invalid','second','two','ready',1,'pending','admin-b','2020-01-02T10:00:00+00:00')");
$db->exec("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
    SELECT id,club_id,id,id,'aktiv','2020-01-02' FROM contacts;
    INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at)
    SELECT id,club_id,id,'accepted','{}','{}','{}',1,'2020-01-02' FROM contacts;
    INSERT INTO membership_welcome(club_id,application_id,contact_id,membership_id,email,payload,welcome_status,invoice_status,created_at)
    SELECT club_id,id,id,id,email,'{}',IF(club_id='a','pending','sent'),'skipped','2020-01-02' FROM contacts");
$ddl=static fn(PDO $db)=>array_map(static fn(string $table)=>MySqlSchemaProof::table($db,$table),
    ['manual_member_accounts','membership_applications','membership_welcome']);
$rows=static fn(PDO $db)=>$db->query('SELECT * FROM manual_member_accounts ORDER BY club_id,contact_id')->fetchAll(PDO::FETCH_ASSOC);
$restored=MySqlFixture::restoreBackup($db);
if($ddl($db)!==$ddl($restored)||$rows($db)!==$rows($restored))
    throw new RuntimeException('Restored access queue differs');
Database::migrate($restored);
if($rows($db)!==$rows($restored)||MySqlFixture::foreignKeyErrors($restored)
    ||array_column(WelcomeQueue::pending($restored,'a'),'application_id')!==['p']
    ||WelcomeQueue::pending($restored,'b')!==[]
    ||array_column(WelcomeQueue::cleanups($restored,'b'),'application_id')!==['p']
    ||count(MemberAccessQueue::next($restored,'a',false,1))!==1
    ||MemberAccessQueue::next($restored,'b',false,1)!==[]
    ||count(MemberAccessQueue::next($restored,'b',true,1))!==1)
    throw new RuntimeException('Restored queue selection or integrity differs');
echo "PASS restored account requests, index, transport eligibility and club boundaries\n";
