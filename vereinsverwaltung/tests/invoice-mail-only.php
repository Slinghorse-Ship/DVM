<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';require __DIR__.'/../src/Web/View.php';
use Kulturhus\Verein\{Database,InvoiceMailbox,InvoiceMailOnly,InvoiceMailView,Finance,Settings};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');
\Kulturhus\Native\Installer\SchemaRegistry::install($db);
Database::migrate($db);
$db->exec("INSERT INTO clubs VALUES('a','Synthetic'),('b','Other');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin','a','members',1),('reader','a','members',0),('none','a','member',0),('foreign','b','members',1)");
$role=(new Settings($db,'admin'))->saveRole('',0,['name'=>'Finance reader','description'=>'Synthetic','members_access'=>'none','finance_access'=>'read','settings_access'=>false]);(new Settings($db,'admin'))->assignRole('reader',$role,0);
$key=random_bytes(32);$box=new InvoiceMailbox($db,'admin',$key);$config=array_replace(InvoiceMailbox::defaults(),['enabled'=>true,'email'=>'inbox@example.invalid','imap_host'=>'imap.example.invalid','imap_user'=>'inbox','imap_password'=>'Synthetic-only']);$box->save($config,0);
foreach(['APP_URL'=>'https://example.invalid','VEREIN_MODE'=>'production','APP_ENV'=>'production','KULTURHUS_DISABLE_MAIL'=>'0','KULTURHUS_LOCAL_DEMO'=>'0'] as $k=>$v)putenv($k.'='.$v);
$n=0;function check(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS $label\n";}
function denied(callable $fn,string $label):void{try{$fn();}catch(DomainException){check(true,$label);return;}throw new RuntimeException('Expected denial: '.$label);}
$raw="From: synthetic@example.invalid\r\nTo: inbox@example.invalid\r\nSubject: Message only\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nPlease review this message. No invoice attached.";
$mail=['uid'=>1,'sender'=>'synthetic@example.invalid','subject'=>'Message only','date'=>'2026-09-07','attachments'=>[],'original'=>$raw];$batch=['uidvalidity'=>41,'messages'=>[$mail]];
$r=$box->fetch(fn()=>$batch);$svc=new InvoiceMailOnly($db,'admin');$rows=$svc->listing();$id=$rows[0]['id'];
check($r['mail_only']===1&&$r['new']===0&&$r['failed']===0,'Mail without attachment is saved as correspondence, not failed invoice');
check((int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===0,'Mail-only creates neither fake document nor financial entry');
check($svc->original($id)===$raw&&InvoiceMailView::text($raw)['body']==='Please review this message. No invoice attached.','Original bytes and safe plain-text view preserved');
$db->exec("UPDATE invoice_mailboxes SET last_uid=0 WHERE club_id='a'");$again=$box->fetch(fn()=>$batch);check(count($svc->listing())===1&&$again['mail_only']===0,'Retry deduplicates original and correspondence');
check((new InvoiceMailOnly($db,'reader'))->original($id)===$raw,'Finance-read may view original');
denied(fn()=>(new InvoiceMailOnly($db,'reader'))->archive($id,1,true,'No write'),'Finance-read cannot archive');
denied(fn()=>(new InvoiceMailOnly($db,'none'))->listing(),'Member cannot read finance messages');denied(fn()=>(new InvoiceMailOnly($db,'foreign'))->original($id),'Cross-club mail access denied');
$svc->archive($id,1,true,'Reviewed synthetic message');check(!$svc->listing()&&count($svc->listing('archived'))===1&&$svc->original($id)===$raw,'Archive hides active row and retains original');
denied(fn()=>$svc->archive($id,1,false,'Stale'),'Stale archive version denied');$svc->archive($id,2,false,'Needed again');check(count($svc->listing())===1&&$svc->item($id)['version']===3,'Restore retains identity and increments version');
check((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action IN ('invoice-mail.archived','invoice-mail.restored')")->fetchColumn()===2,'Archive and restore have durable audit');
$mail['uid']=2;unset($mail['original']);
$failed=$box->fetch(fn()=>['uidvalidity'=>41,'messages'=>[$mail]]);
check($failed['failed']===1&&$failed['mail_only']===0&&count($svc->listing())===1
    &&str_contains($box->problems()[0]['detail'],'Originalmail fehlt'),'missing source is reported without storing a partial message');
check((int)$db->query('SELECT last_uid FROM invoice_mailboxes')->fetchColumn()===2,'a malformed message cannot permanently block later mail');
denied(fn()=>$box->fetch(static fn()=>throw new RuntimeException('Synthetic outage')),'transport failure aborts the batch');
check((int)$db->query('SELECT last_uid FROM invoice_mailboxes')->fetchColumn()===2,'failed transport keeps the cursor for retry');
$mail['uid']=3;
$mail['original']="From: synthetic@example.invalid\r\nContent-Type: text/html\r\n\r\n<script>alert(1)</script><p>Hello <img src=https://example.invalid/pixel>world</p>";$r=$box->fetch(fn()=>['uidvalidity'=>41,'messages'=>[$mail]]);$second=array_values(array_filter($svc->listing(),fn($row)=>$row['id']!==$id))[0]['id'];$text=InvoiceMailView::text($svc->original($second));check(!str_contains($text['body'],'script')&&!str_contains($text['body'],'https://')&&str_contains($text['body'],'Hello'),'HTML correspondence shown AS CHAR without active resource URL');
$_SESSION=['actor'=>'admin','csrf'=>'synthetic'];$_GET=['view'=>'finance','tab'=>'inbox','mail_only'=>$id];$_POST=[];$finance=new Finance($db,'admin');ob_start();require __DIR__.'/../views/Finance/Invoices/invoice-inbox-mail-only.php';$html=ob_get_clean();check(str_contains($html,'Original-E-Mail herunterladen')&&str_contains($html,'invoice-mail-only-archive')&&str_contains($html,'name="version" value="3"'),'Correspondence UI offers original and versioned reversible action');
$document=(new \Kulturhus\Verein\Documents($db,'admin'))->upload('synthetic.xml','<Invoice/>',['title'=>'Synthetic later invoice','kind'=>'receipt','scope'=>'finance','links'=>[]],bin2hex(random_bytes(16)));$original=$svc->item($id);$db->prepare('INSERT INTO invoice_mail_original_links VALUES(?,?,?,?)')->execute(['a',$document,$original['mailbox_key'],$original['message_uid']]);check(!array_filter($svc->listing(),fn($r)=>$r['id']===$id),'Later document association removes duplicate correspondence row');
check(\Kulturhus\Verein\Tests\MySqlFixture::integrity($db)==='ok'&&!(\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db)[0]??false),'Database integrity');echo "$n mail-only checks passed; fake IMAP only\n";
