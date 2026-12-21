<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\Communication\{Mailbox,MailboxPage,MailboxForm};
use Kulturhus\Native\Delivery\DeliveryNotStarted;
$db=TestSupport::db();
$private=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/outgoing-'.TestSupport::config()['database'];
mkdir($private,0700);putenv('VEREIN_PRIVATE_ROOT='.$private);
SchemaRegistry::install($db);
$db->exec("DROP TABLE native_mailbox_outgoing");
SchemaRegistry::install($db);
$db->exec("INSERT INTO clubs VALUES('a','Sample'),('b','Other');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin-a','a','members',1),('admin-b','b','members',1),('reader','a','members',0)");
$n=0;$check=static function(bool $ok)use(&$n){if(!$ok)throw new RuntimeException("Check $n failed");++$n;};
$deny=static function(callable $fn)use($check){try{$fn();}catch(DomainException){$check(true);return;}$check(false);};
$key=random_bytes(32);$calls=0;$mode='accepted';
$sender=static function($account,$message)use(&$calls,&$mode){
    ++$calls;
    if($mode==='blocked')throw new DeliveryNotStarted('mail_configuration_missing');
    return $mode==='accepted'?$message['message_id']:'';
};
$reader=static fn()=>['uidvalidity'=>21,'messages'=>[['uid'=>9,'original'=>"From: sender@example.invalid\r\nSubject: Fixture\r\nMessage-ID: <sample@test.invalid>\r\n\r\nTest"],
    ['uid'=>10,'original'=>"From: ads@example.invalid\r\nX-Spam-Flag: YES\r\nSubject: Fixture ad\r\n\r\nTest"],
    ['uid'=>11,'original'=>"From: other@example.invalid\r\nSubject: Dringend neue IBAN\r\n\r\nTest"]
]];
$account=static fn()=>['host'=>'smtp.example.invalid','port'=>587,'username'=>'sample@example.invalid','password'=>'fixture','from'=>'sample@example.invalid','reply_to'=>'sample@example.invalid'];
$box=new Mailbox($db,'admin-a',$key,$reader,$sender,$account);
$box->saveSettings(['enabled'=>'1','email'=>'sample@example.invalid','imap_host'=>'imap.example.invalid','imap_user'=>'sample','folder'=>'INBOX','since'=>'2026-01-01','imap_password'=>'fixture'],0);
$id=static fn()=>bin2hex(random_bytes(16));
$send=static fn($token)=>$box->composeNew($token,1,'receiver@example.invalid','Sample & preview','Synthetic <strong>text</strong> ä');
$first=$id();$send($first);$deny(fn()=>$send($first));$check($calls===1);
$check($box->outbox()['rows'][0]['state']==='accepted');
$check(!str_contains($db->query('SELECT ciphertext FROM native_mailbox_outgoing')->fetchColumn(),'Synthetic'));
$box->fetch();$message=$box->listing()['rows'][0]['id'];
$reply=$box->saveReply($message,$id(),0,'Distinct human reply');
$check($box->outbox(1,'distinct')['rows'][0]['state']==='draft');
$box->send($reply['id'],1,true);
$check($box->outbox(1,'DISTINCT')['rows'][0]['state']==='accepted');
$check($box->outbox()['total']===2);
foreach(['blocked','uncertain'] as $mode){
    $token=$id();$deny(fn()=>$send($token));$deny(fn()=>$send($token));
    $check(in_array($mode,array_column($box->outbox()['rows'],'state'),true));
}
$check($calls===4);
$mode='accepted';for($i=0;$i<6;$i++)$send($id());
$check(count($box->outbox(2)['rows'])===4&&count($box->outbox(2,'synthetic')['rows'])===3);
$check((new Mailbox($db,'admin-b',$key,$reader,$sender,$account))->outbox()['total']===0);
$check((new Mailbox($db,'admin-a',$key,$reader,$sender,$account,'press'))->outbox()['total']===0);
$deny(fn()=>(new Mailbox($db,'reader',$key,$reader,$sender,$account))->outbox());
$query=['view'=>'messages','tab'=>'inbox','mailbox_state'=>'outbox','mailbox_account'=>'board'];
$deny(fn()=>MailboxForm::query($query+['mail'=>$message]));
$page=new MailboxPage($db,'admin-a','synthetic',$box);
$html=$page->render($query+['mailbox_q'=>'synthetic']);
$check(str_contains($html,'data-mailbox-outbox')&&str_contains($html,'&lt;strong&gt;text&lt;/strong&gt;')&&!str_contains($html,'Synthetic <strong>'));
$check(str_contains($page->render($query+['mailbox_q'=>'distinct']),'Gespräch öffnen'));
$check(str_contains($html,'class="mx-last-folders"')&&strpos($html,'Papierkorb')<strpos($html,'Postausgang'));
$check($calls===10);
$counts=$box->counts('all');
$check($counts['active']===1&&$counts['spam']===1&&$counts['risk']===1);
foreach(['risk','spam']as$folder){
    $held=$box->listing($folder)['rows'][0];
    $check(!empty($box->get($held['id'])['envelope']['filter_reason']));
    $deny(fn()=>$box->original($held['id']));
}
$inbox=$page->render(['view'=>'messages','tab'=>'inbox']);
$check(str_contains($inbox,'Nachrichten abrufen')&&!str_contains($inbox,'mailbox-review')&&!str_contains($inbox,'Posteingang prüfen'));
$check(!str_contains($inbox,'Postfach einrichten')&&!str_contains($inbox,'mailbox[imap_password]'));
$settings=$page->settingsPanel([],true);
$check(str_contains($settings,'view=settings&amp;section=mail&amp;mailbox_account=board')&&str_contains($settings,'mailbox[imap_password]'));
echo "$n checks passed without external transport\n";
