<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__,2).'/vendor/autoload.php';
require __DIR__.'/support/own-website-pdf.php';
require __DIR__.'/support/original-database-hash.php';

use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Native\Shared\{Access,Db,Identity,SecretBox};
use Kulturhus\Native\Delivery\{Outbox,DeliveryNotStarted};
use Kulturhus\Native\Communication\{Campaigns,DocumentAttachments,EditionPdfs,EditionSaveRequests,Workspace};

function verify(bool $ok,string $label):void{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

$db=TestSupport::db();
SchemaRegistry::install($db);
TestSupport::seed($db);
$admin=new Access($db,'admin');
$club=$admin->club();
$box=new SecretBox(random_bytes(32));
$out=new Outbox($db,$box);
$root=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/pdf-storage-'.bin2hex(random_bytes(6));
mkdir($root,0700);
mkdir($root.'/media',0700);
(new Identity($db,$admin))->save(['name'=>'Synthetic','origin'=>'https://newsletter.example.invalid','logo_id'=>''],0);
$small=ownWebsitePdf('Synthetic PDF '.chr(255));
$larger=ownWebsitePdf(str_repeat('b',1048576));
file_put_contents($root.'/one.pdf',$small);
file_put_contents($root.'/two.pdf',$larger);
$files=[['path'=>$root.'/one.pdf','name'=>'One.pdf'],['path'=>$root.'/two.pdf','name'=>'Two.pdf']];
$input=['id'=>'','title'=>'Synthetic attachments','body_html'=>'<p>Synthetic</p>','kind'=>'edition',
    'template'=>'newsletter-standard','audience'=>'news','blocks'=>[],'document_attachments'=>[],'attachment_rights'=>[]];
$work=new Workspace($db,$admin,'newsletter',$root.'/media');
$saved=(new EditionSaveRequests($db,$admin,$root.'/media'))->save($input,0,bin2hex(random_bytes(16)),$files);
$store=new DocumentAttachments($db,$admin,$root.'/media');
$due='2020-01-01 10:00:00';
$old=['to'=>'original@example.invalid','subject'=>'Old','html'=>'<p>Legacy</p>',
    'document_attachments'=>$store->freeze([$saved['document_attachments'][0]],true)];
$legacy=$out->enqueue($club,'test','old-copy',$old,$due,$admin,'edit');
$cfg=TestSupport::config();
verify($cfg['owner']==='isolated-native-ci'&&$cfg['label']==='native-newsletter-pdf-storage','isolated schema fixture');
$db->exec('DROP TABLE native_newsletter_pdf_parts');
$db->exec("UPDATE native_schema_versions SET version=19 WHERE module='communication'");
$prev=array_values(array_diff($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),['native_schema_versions']));
$before=ownOriginalDatabaseHash($db,$prev,null,true);
SchemaRegistry::install($db);
SchemaRegistry::install($db);
$added=array_diff($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),$prev,['native_schema_versions']);
verify(array_values($added)===['native_newsletter_pdf_parts']&&ownOriginalDatabaseHash($db,$prev,null,true)===$before
    &&(int)$db->query("SELECT version FROM native_schema_versions WHERE module='communication'")->fetchColumn()===20,
    '19 to 20 adds one table and preserves every earlier row, definition and encrypted job on replay');
$test=$out->run(static function($club,$payload)use($old):string{
    verify($payload===$old,'an existing inline PDF remains byte-exact');
    return 'synthetic';
},1,['test'],$club,[$legacy]);
verify($test[0]['status']==='sent','legacy original still reaches the simulated transport');
$ins=$db->prepare("INSERT INTO khn_newsletter_subscribers VALUES (?,?,?,?,?,?,'original',1,'2020-01-01',NULL,'2020-01-01','2020-01-01')");
for ($i=0;$i<40;++$i) $ins->execute([$club,sprintf('%032x',$i+1),"subscriber-$i@example.invalid",'Synthetic','confirmed','["news"]']);
$item=$work->approve($saved['id'],$saved['version']);
$campaign=new Campaigns($db,$admin,$box,$root.'/media');
$partCount=fn()=>(int)$db->query('SELECT COUNT(*) FROM native_newsletter_pdf_parts')->fetchColumn();
$db->beginTransaction();
$campaign->queue($item['id'],$due);
$db->rollBack();
verify($partCount()===0,'queue rollback leaves no private copies');
$jobs=$campaign->queue($item['id'],$due);
$bytes=(int)$db->query("SELECT SUM(OCTET_LENGTH(ciphertext)) FROM native_delivery_jobs WHERE kind='campaign'")->fetchColumn();
$archive=(int)$db->query("SELECT SUM(OCTET_LENGTH(ciphertext)) FROM native_newsletter_pdf_parts")->fetchColumn();
verify(count($jobs)===40&&$bytes<500000&&$archive<2100000&&$partCount()===3,'40 personal messages share exactly three encrypted parts');
verify($jobs===$campaign->queue($item['id'],$due)&&$partCount()===3,'repeated planning keeps the exact archived original');
$testJob=$campaign->queue($item['id'],$due,'own-test@example.invalid');
verify($campaign->queue($item['id'],$due,'own-test@example.invalid')===$testJob&&$partCount()===6,'repeated test delivery creates no orphan parts');
$sealed=Db::run($db,'SELECT ciphertext FROM native_delivery_jobs WHERE id=?',[$jobs[0]])->fetchColumn();
$message=$box->open('job:'.$club.':'.$jobs[0],$sealed);
$view=$message['newsletter_original']['view_hash'];
$copy=new EditionPdfs($db,$box);
try {
    DocumentAttachments::open($message['document_attachments']);
    throw new RuntimeException('An old MIME builder accepted unresolved parts');
} catch (DomainException) { verify(true,'an old MIME builder refuses to send an incomplete message'); }
verify(isset($message['document_attachments']['archive_v1'])&&count($copy->files($club,$message))===2,'only the authenticated manifest travels in the private job');
try{
    $copy->files('another-club',$message);
    throw new RuntimeException('Cache crossed a club boundary');
}catch (DeliveryNotStarted $error){verify(!$error->retryable,'another club cannot read a cached original');}
$path=$store->file($item,$item['document_attachments'][1]['id'])['path'];
file_put_contents($path,'changed after scheduling');
$delivered=[];
$send=static function($club,$payload)use(&$delivered,$small,$larger):string{
    if (array_column(DocumentAttachments::open($payload['document_attachments']),'bytes')!==[$small,$larger])
        throw new RuntimeException('Copy changed');
    $delivered[$payload['to']]=$payload['headers']['List-Unsubscribe'];
    return 'only-synthetic';
};
$count=fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Bytes_sent'")->fetchColumn(1);
$start=$count();
$states=$out->run($send,25,['campaign'],$club,array_slice($jobs,0,25));
$transferred=$count()-$start;
verify(count($delivered)===25&&count(array_unique($delivered))===25&&array_unique(array_column($states,'status'))===['sent']
    &&$transferred<4000000,'25 exact originals with distinct unsubscribe links need just one archive read per worker run');
Db::run($db,'UPDATE native_newsletter_pdf_parts SET ciphertext=REVERSE(ciphertext) WHERE club_id=? AND view_hash=? AND part=1',[$club,$view]);
$bad=$out->run($send,1,['campaign'],$club,[$jobs[25]]);
verify($bad[0]['status']==='cancelled'&&$bad[0]['reason']==='newsletter_pdf_invalid'&&count($delivered)===25,
    'a corrupted part stops the affected message before any transport');
Db::run($db,'DELETE FROM native_newsletter_pdf_parts WHERE club_id=? AND view_hash=? AND part=1',[$club,$view]);
$bad=$out->run($send,1,['campaign'],$club,[$jobs[26]]);
verify($bad[0]['reason']==='newsletter_pdf_invalid'&&count($delivered)===25,'a missing part never produces a partial email');
echo json_encode(compact('archive','bytes','transferred')+['external_actions'=>0])."\n";
