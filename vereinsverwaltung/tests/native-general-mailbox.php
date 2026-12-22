<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');ob_start();
require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';
require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\TestSupport;
use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\Communication\{Mailbox,MailboxPage,MailboxTransport};
use Kulturhus\Native\Communication\Mail\Mime;
use Kulturhus\Verein\Communication\MailboxForm;
use Kulturhus\Native\Delivery\DeliveryNotStarted;

function ownMailboxAccount():array{return ['host'=>'smtp.example.invalid','port'=>587,'username'=>'mailbox@example.invalid','password'=>'Own synthetic SMTP password','from'=>'mailbox@example.invalid','reply_to'=>'mailbox@example.invalid'];}
final class OwnMailboxCommit extends PDO
{
    public bool $lose=false;
    public bool $decline=false;
    public function commit():bool
    {
        if($this->decline){$this->decline=false;parent::rollBack();throw new PDOException('Own actually rolled-back mailbox commit');}
        $ok=parent::commit();if($this->lose){$this->lose=false;throw new PDOException('Own actually accepted mailbox commit acknowledgement lost');}return $ok;
    }
}
$db=TestSupport::db();
$originalRoot=dirname((string)getenv('KH_NATIVE_TEST_CONFIG')).'/mail-originals-'.TestSupport::config()['database'];if(!is_dir($originalRoot))mkdir($originalRoot,0700);putenv('VEREIN_PRIVATE_ROOT='.$originalRoot);
if(in_array($argv[1]??'',['--send','--kill'],true)){
    $input=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);$key=base64_decode($input['key'],true);
    $sender=static function(array $account,array $message)use($input):string{file_put_contents($input['calls'],"handoff\n",FILE_APPEND|LOCK_EX);if($input['kill'])posix_kill(getmypid(),SIGKILL);usleep(200000);return $message['message_id'];};
    $mailbox=new Mailbox($db,'own-mail-admin',$key,null,$sender,static fn()=>ownMailboxAccount());while(microtime(true)<$input['start'])usleep(1000);
    try{echo $mailbox->send($input['id'],$input['version'],true)['state'];}catch(DomainException){echo 'denied';}exit;
}
Kulturhus\Native\Installer\SchemaRegistry::install($db);$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{if(!$ok)throw new RuntimeException('FAIL '.$label);++$n;echo 'PASS '.$label."\n";};
$deny=static function(callable $f,string $label)use($check):void{try{$f();}catch(DomainException){$check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);};
$baselineTables=array_values(array_filter($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),static fn(string $table):bool=>!str_starts_with($table,'native_mailbox_')&&$table!=='native_schema_versions'));
$baselineHash=ownOriginalDatabaseHash($db,$baselineTables);
foreach(['native_mailbox_events','native_mailbox_replies','native_mailbox_messages']as$table)$db->exec('DROP TABLE '.$table);
Db::run($db,"UPDATE native_schema_versions SET version=13 WHERE module='delivery'");Kulturhus\Native\Installer\SchemaRegistry::install($db);
$check(ownOriginalDatabaseHash($db,$baselineTables)===$baselineHash,'real delivery-13 upgrade adds only empty mailbox tables and preserves all original business bytes');
$check((int)Db::run($db,"SELECT version FROM native_schema_versions WHERE module='delivery'")->fetchColumn()===\Kulturhus\Native\Installer\SchemaRegistry::VERSIONS['delivery']&&(int)$db->query('SELECT COUNT(*) FROM native_mailbox_messages')->fetchColumn()===0,'explicit maintenance installs the current delivery target without inventing any messages');
Db::run($db,"INSERT INTO clubs VALUES('own-mail-club','Own mailbox'),('own-mail-foreign','Foreign mailbox')");
foreach(['own-mail-admin'=>['own-mail-club',1],'own-mail-board'=>['own-mail-club',0],'own-mail-member'=>['own-mail-club',0],'own-mail-other'=>['own-mail-foreign',1]]as$id=>[$club,$super])Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,?,'members',?)",[$id,$club,$super]);
Db::run($db,"INSERT INTO admission_board(club_id,actor_id,office,enabled,version) VALUES('own-mail-club','own-mail-board','Own board office',1,1)");
$store=Kulturhus\Native\Integration\ManagerBridge::clubKey('own-mail-club');$boardId=Kulturhus\Native\Integration\ManagerBridge::actorKey('own-mail-board','own-mail-club');
$key=random_bytes(32);$batch=[];$validity=41;$reads=0;$calls=0;
$reader=static function(array $config,int $current,int $last)use(&$batch,&$validity,&$reads):array{++$reads;$after=$current===$validity?$last:0;return ['uidvalidity'=>$validity,'messages'=>array_slice(array_values(array_filter($batch,static fn(array $row):bool=>$row['uid']>$after)),0,25)];};
$sender=static function(array $account,array $message)use(&$calls):string{++$calls;return $message['message_id'];};
$account=static fn()=>ownMailboxAccount();$mailbox=new Mailbox($db,'own-mail-admin',$key,$reader,$sender,$account);$other=new Mailbox($db,'own-mail-other',$key,$reader,$sender,$account);$board=new Mailbox($db,'own-mail-board',$key,$reader,$sender,$account);
// On a native page, list candidates in one query regardless of board size.
$flags=['KH_NATIVE_MANAGER'=>getenv('KH_NATIVE_MANAGER'),'VEREIN_AUTH'=>getenv('VEREIN_AUTH')];
putenv('KH_NATIVE_MANAGER=1');putenv('VEREIN_AUTH=native');
$db->beginTransaction();
try {
    $db->exec("INSERT INTO actors(id,club_id,role,is_superuser,active) VALUES
        ('inactive','own-mail-club','members',1,0),('editor','own-mail-club','editor',1,1)");
    $db->exec("INSERT INTO actors(id,club_id,role,is_superuser)
        WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<100)
        SELECT CONCAT('assigned-',i),'own-mail-club','members',1 FROM n");
    $selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
    $start=$selects();
    $people=array_column($mailbox->people(),'id');
    $check(count($people)===102 && in_array($boardId,$people,true) && $selects()-$start<=3,
        'only active native board and superusers in this club with bounded query count');
    $db->exec("UPDATE admission_board SET enabled=0 WHERE actor_id='own-mail-board'");
    $check(!in_array($boardId,array_column($mailbox->people(),'id'),true),'withdrawn office disappears on next selection');
} finally {
    $db->rollBack();
    foreach($flags as $name=>$value)putenv($value===false?$name:$name.'='.$value);
}
$settings=['enabled'=>'1','email'=>'mailbox@example.invalid','imap_host'=>'imap.example.invalid','imap_user'=>'own-user','folder'=>'INBOX','since'=>'2026-01-01','imap_password'=>'Own original synthetic IMAP password'];
$longClub=str_repeat('c',128);$longActor=str_repeat('a',128);Db::run($db,'INSERT INTO clubs VALUES(?,?)',[$longClub,'Own long identity']);Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES(?,?,'members',1)",[$longActor,$longClub]);
$longRaw="From: own@example.invalid\r\nSubject: Own long identity\r\n\r\nOwn original";
$longMailbox=new Mailbox($db,$longActor,$key,static fn()=>['uidvalidity'=>9,'messages'=>[['uid'=>1,'original'=>$longRaw]]],$sender,$account);$longMailbox->saveSettings($settings,0);$longMailbox->fetch();$longMessage=$longMailbox->listing()['rows'][0];
$check($longMailbox->original($longMessage['id'])===$longRaw&&strlen($longMailbox->people()[0]['id'])===64,'actual 128-character manager identities retain an authenticated source without truncating storage keys');
$attachmentRaw="From: Sender@example.invalid\r\nReply-To: CaseSensitive@example.invalid\r\nSubject: =?UTF-8?B?".base64_encode(str_repeat('🙂',100))."?=\r\nContent-Type: application/octet-stream\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode("Own attachment\0\xff");
$attachmentBox=new Mailbox($db,$longActor,$key,static fn()=>['uidvalidity'=>10,'messages'=>[['uid'=>1,'original'=>$attachmentRaw]]],$sender,$account);$attachmentBox->fetch();$attachmentId=$attachmentBox->listing()['rows'][0]['id'];
$unicodeReply=$attachmentBox->saveReply($attachmentId,bin2hex(random_bytes(16)),0,str_repeat('🙂',20000));$unicodeMime=MailboxTransport::compose(ownMailboxAccount(),$unicodeReply['payload']);
$check($attachmentBox->original($attachmentId)===$attachmentRaw&&$unicodeMime->getTo()[0]->getAddress()==='CaseSensitive@example.invalid'&&mb_strlen($unicodeReply['payload']['text'],'UTF-8')===20000&&strlen($unicodeMime->getSubject())<=320,'attachment-only original permits a conscious Unicode reply and preserves the exact case-sensitive destination');
$deny(fn()=>$attachmentBox->saveReply($attachmentId,bin2hex(random_bytes(16)),0,str_repeat('🙂',20001)),'reply character limit counts Unicode characters without silently losing text');
$lineId=bin2hex(random_bytes(16));$attachmentBox->saveReply($attachmentId,$lineId,0,"Own first line\r\nOwn second line");
$check($attachmentBox->saveReply($attachmentId,$lineId,0,"Own first line\nOwn second line")['payload']['text']==="Own first line\nOwn second line",'equivalent native and JavaScript form line endings recover the same original human reply');
$check($mailbox->settings()['version']===0&&!$mailbox->settings()['data']['enabled'],'optional mailbox starts disabled without credentials or network');
$deny(fn()=>$mailbox->fetch(),'disabled mailbox cannot fetch');$deny(fn()=>$board->saveSettings($settings,0),'board office alone cannot change shared credentials');
$mailbox->saveSettings($settings,0);$state=$mailbox->settings();$check($state['version']===1&&$state['password_set']&&!array_key_exists('imap_password',$state['data'])&&!array_key_exists('binding',$state['data']),'settings redact credentials and retain explicit activation');
$deny(fn()=>$mailbox->saveSettings($settings,0),'stale settings cannot overwrite the original account');
$deny(fn()=>$mailbox->saveSettings(array_replace($settings,['imap_user'=>'other-user','imap_password'=>'']),1),'changed account cannot silently reuse the original password');
$raw=static fn(int $i):string=>"From: Own original sender <sender@example.invalid>\r\nReply-To: reply@example.invalid\r\nTo: mailbox@example.invalid\r\nSubject: Original subject $i\r\nMessage-ID: <own-original-".($i===2?1:$i)."@example.invalid>\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nOriginal human text $i ä🙂 <script>notExecuted()</script>\r\n";
for($i=1;$i<=31;$i++)$batch[]=['uid'=>$i,'original'=>$raw($i)];
$protected=array_values(array_filter($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),static fn(string $table):bool=>!str_starts_with($table,'native_mailbox_')&&$table!=='native_private_settings'));$protectedHash=ownOriginalDatabaseHash($db,$protected);
$check($mailbox->fetch()===['new'=>25,'existing'=>0]&&$mailbox->fetch()===['new'=>6,'existing'=>0]&&$mailbox->fetch()===['new'=>0,'existing'=>0],'bounded sequential IMAP batches advance their original cursor and repeat without duplicates');
$check($mailbox->listing()['total']===31&&count($mailbox->listing()['rows'])===6&&count($mailbox->listing('active','all',6)['rows'])===1,'all messages including repeated Message-ID are reachable through six bounded originals');
$id=Db::run($db,'SELECT id FROM native_mailbox_messages WHERE club_id=? AND message_uid=1',[$store])->fetchColumn();$message=$mailbox->get($id);
$check($mailbox->original($id)===$raw(1)&&$message['envelope']['text']==="Original human text 1 ä🙂 <script>notExecuted()</script>\r\n",'authenticated retained source preserves every original MIME byte and exact human plain text');
$cipher=Db::run($db,"SELECT envelope_cipher,original_cipher FROM native_mailbox_messages WHERE club_id=? AND id=?",[$store,$id])->fetch();
$check(!str_contains($cipher['envelope_cipher'],'sender@example.invalid')&&!str_contains($cipher['original_cipher'],'Original human text'),'addresses text and full original are encrypted separately');
$check(\Kulturhus\Verein\Communication\MailboxOriginalStorage::external($cipher['original_cipher'])&&strlen($cipher['original_cipher'])<4096,'even a short original mail is a private file and SQL contains only its authenticated reference');
$deny(fn()=>$other->get($id),'foreign club cannot read a known original identifier');$deny(fn()=>$other->original($id),'foreign club cannot download a known source');
$ordinary=new Mailbox($db,'own-mail-member',$key,$reader,$sender,$account);$deny(fn()=>$ordinary->listing(),'general members role does not grant access to private board mail');
$deny(fn()=>$mailbox->listing('broken'),'invalid state cannot widen an inbox');$deny(fn()=>Mailbox::page([]),'array page input cannot bypass bounded pagination');
$changed=$mailbox->change($id,1,$boardId,'active');$check((int)$changed['version']===2&&$board->listing('active','mine')['total']===1,'current board person can be assigned and find their original message');
$deny(fn()=>$mailbox->change($id,1,'','archived'),'stale assignment form cannot overwrite a newer decision');$foreignAssignment=$other->people()[0]['id'];$deny(fn()=>$mailbox->change($id,2,$foreignAssignment,'active'),'assignment cannot cross the current club');
$changed=$mailbox->change($id,2,$boardId,'archived');$check($mailbox->listing('archived')['total']===1&&$mailbox->original($id)===$raw(1),'local archive retains original bytes and every server identity');
$mailbox->change($id,3,'','active');$check($mailbox->history($id)['total']===3&&$mailbox->history($id)['rows'][2]['payload']['after']['assigned']===$boardId,'assignment and archive decisions keep their immutable original history');
$request=bin2hex(random_bytes(16));$reply=$mailbox->saveReply($id,$request,0,'Own human reply ä🙂');
$check($mailbox->saveReply($id,$request,0,'Own human reply ä🙂')['id']===$request&&$mailbox->replies($id)['total']===1,'lost draft response repeats the exact original intention once');
$deny(fn()=>$mailbox->saveReply($id,$request,0,'Different content for accepted key'),'changed draft replay cannot replace the saved human text');
$mime=MailboxTransport::compose(ownMailboxAccount(),$reply['payload']);$check($mime->getTo()[0]->getAddress()==='reply@example.invalid'&&$mime->getHeaders()->get('In-Reply-To')->getBodyAsString()==='<own-original-1@example.invalid>','actual MIME replies only to the selected original Reply-To with its exact parent identity');
$smtpStream=new class extends \Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream{
 public function initialize():void{$this->in=fopen('php://memory','w+');$this->out=fopen('php://memory','w+');fwrite($this->out,"220 synthetic.example.invalid SMTP\r\n250 synthetic.example.invalid\r\n250 Ok\r\n250 Ok\r\n354 Send message\r\n250 2.0.0 Ok: queued as DVM1854QUEUE\r\n221 Bye\r\n");rewind($this->out);}
 protected function getReadConnectionDescription():string{return'synthetic in-memory SMTP';}
};
$smtpTransport=new \Symfony\Component\Mailer\Transport\Smtp\SmtpTransport($smtpStream);$smtpReceipt=$smtpTransport->send($mime);
$check($smtpReceipt->getMessageId()==='DVM1854QUEUE'&&\Kulturhus\Native\Delivery\MailMessage::acceptedMessageId($smtpReceipt)===$reply['payload']['message_id'],'actual SMTP 250 queue acknowledgement correlates its accepted MIME identity without confusing the provider queue ID');
$deny(fn()=>\Kulturhus\Native\Delivery\MailMessage::acceptedMessageId(null),'missing SMTP acceptance never becomes a sent confirmation');
$deny(fn()=>$mailbox->send($request,1,false),'SMTP requires separate conscious confirmation');
$accepted=$mailbox->send($request,1,true);$check($accepted['state']==='accepted'&&$calls===1&&$mailbox->send($request,1,true)['state']==='accepted'&&$calls===1,'confirmed SMTP acceptance is retained and a stale HTTP send replay never sends twice');
$deny(fn()=>$mailbox->saveReply($id,$request,(int)$accepted['version'],'Changed sent text'),'accepted reply cannot be edited into another transport');
$uncertainCalls=0;$uncertainService=new Mailbox($db,'own-mail-admin',$key,$reader,static function()use(&$uncertainCalls):string{++$uncertainCalls;throw new RuntimeException('Own lost external acknowledgement');},$account);
$uncertain=$uncertainService->saveReply($id,bin2hex(random_bytes(16)),0,'Own unclear SMTP original');$result=$uncertainService->send($uncertain['id'],1,true);
$check($result['state']==='uncertain'&&$uncertainService->send($uncertain['id'],1,true)['state']==='uncertain'&&$uncertainCalls===1,'unconfirmed SMTP handoff remains uncertain and cannot be repeated');
$unclearHtml=(new MailboxPage($db,'own-mail-admin','own-mail-csrf',$uncertainService))->render(['view'=>'messages','tab'=>'inbox','mail'=>$id,'reply'=>$uncertain['id']]);
$unclearDom=new DOMDocument();@$unclearDom->loadHTML('<?xml encoding="utf-8" ?>'.$unclearHtml);$unclearPath=new DOMXPath($unclearDom);
$check(!str_contains($unclearHtml,'Versandergebnis unklar')&&!str_contains($unclearHtml,'nicht erneut senden')&&$unclearPath->query('//*[@data-mailbox-reply-id="'.$uncertain['id'].'"]//*[contains(@class,"mailbox-reply-status")]')->length===0&&$uncertainService->reply($uncertain['id'])['state']==='uncertain','uncertain reply shows its actual saved conversation without technical warnings or an invented sent status');
$blockedService=new Mailbox($db,'own-mail-admin',$key,$reader,static fn()=>throw new DeliveryNotStarted('mail_configuration_missing'),$account);$blocked=$blockedService->saveReply($id,bin2hex(random_bytes(16)),0,'Own unbegun transport');$blocked=$blockedService->send($blocked['id'],1,true);
$check($blocked['state']==='blocked'&&$mailbox->send($blocked['id'],(int)$blocked['version'],true)['state']==='accepted','known unbegun SMTP failure preserves the same draft for one conscious continuation');
$reply=$mailbox->saveReply($id,bin2hex(random_bytes(16)),0,'Own exact preflight original');$wrong=new Mailbox($db,'own-mail-admin',$key,$reader,$sender,static fn()=>array_replace(ownMailboxAccount(),['username'=>'changed-smtp-user']));$deny(fn()=>$wrong->send($reply['id'],1,true),'changed SMTP identity cannot redirect an existing reply intention');
Db::run($db,"UPDATE admission_board SET enabled=0 WHERE actor_id='own-mail-board'");$deny(fn()=>$board->get($id),'withdrawn office loses existing original and assigned access immediately');$deny(fn()=>$mailbox->change($id,4,$boardId,'active'),'withdrawn recipient cannot receive a fresh assignment');
Db::run($db,"UPDATE admission_board SET enabled=1 WHERE actor_id='own-mail-board'");
$check(Mime::mailbox("From: sender@example.invalid\r\nReply-To: one@example.invalid\r\nReply-To: two@example.invalid\r\n\r\nOwn body")['reply_to']==='','ambiguous Reply-To never becomes a reply destination');
$malformed="Own malformed but retained original\0\xff";$batch[]=['uid'=>32,'original'=>$malformed];$mailbox->fetch();$malformedId=Db::run($db,"SELECT id FROM native_mailbox_messages WHERE message_uid=32 AND club_id=?",[$store])->fetchColumn();
$check(!$mailbox->get($malformedId)['envelope']['readable']&&$mailbox->original($malformedId)===$malformed,'unsupported source remains byte-exact for explicit original download');$deny(fn()=>$mailbox->saveReply($malformedId,bin2hex(random_bytes(16)),0,'Do not guess a recipient'),'unreadable mail cannot create an invented automatic reply');
$before=ownOriginalDatabaseHash($db,['native_mailbox_messages','native_mailbox_events','native_mailbox_replies','native_private_settings']);$batch[]=['uid'=>33,'original'=>$raw(33)];$batch[]=['uid'=>34,'original'=>str_repeat('x',Mime::MAX_ORIGINAL_BYTES+1)];$deny(fn()=>$mailbox->fetch(),'oversize second source rolls back every message and the cursor from the whole batch');
$check(ownOriginalDatabaseHash($db,['native_mailbox_messages','native_mailbox_events','native_mailbox_replies','native_private_settings'])===$before,'failed batch leaves every earlier original decision reply and credential byte unchanged');array_pop($batch);array_pop($batch);
$page=new MailboxPage($db,'own-mail-admin','own-mailbox-csrf',$mailbox);$html=$page->render(['mail'=>$id]);$check(!str_contains($html,'Own original synthetic IMAP password')&&!str_contains($html,'<script>notExecuted()')&&str_contains($html,'&lt;script&gt;notExecuted()&lt;/script&gt;'),'real page masks credentials and escapes human text without rendering provider HTML');
$deny(fn()=>$page->action(['action'=>'mailbox-fetch','csrf'=>'wrong']),'real form adapter rejects an expired original CSRF');
$quickKey=bin2hex(random_bytes(16));$quickQuery=['view'=>'messages','tab'=>'inbox','mail'=>$id];$quickPost=['action'=>'mailbox-reply-save-send','csrf'=>'own-mailbox-csrf','mailbox_state'=>'active','mailbox_assigned'=>'all','mailbox_page'=>'1','mail'=>$id,'reply_id'=>$quickKey,'reply_version'=>'0','reply_text'=>'Own direct conversation reply <&> 0'];$quickBefore=$calls;
$quickResult=$page->action($quickPost,$quickQuery);$quickSaved=$mailbox->reply($quickKey);$quickReplay=$page->action($quickPost,$quickQuery);
$check($quickResult['reply']===$quickKey&&$quickReplay['reply']===$quickKey&&$quickSaved['state']==='accepted'&&$quickSaved['payload']['text']===$quickPost['reply_text']&&$calls===$quickBefore+1&&$mailbox->reply($quickKey)===$quickSaved,'one conversation Send saves and delivers exactly once; retry returns the same accepted original without SMTP duplication');

$cfg=TestSupport::config();$fault=new OwnMailboxCommit('mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach(['accepted','declined']as$mode){
    $count=0;$faultService=new Mailbox($fault,'own-mail-admin',$key,$reader,static function(array $account,array $payload)use($fault,$mode,&$count):string{++$count;if($mode==='accepted')$fault->lose=true;else $fault->decline=true;return $payload['message_id'];},$account);
    $draft=$faultService->saveReply($id,bin2hex(random_bytes(16)),0,'Own '.$mode.' final-commit original');$result=$faultService->send($draft['id'],1,true);$expected=$mode==='accepted'?'accepted':'uncertain';
    $check($result['state']===$expected&&$count===1,'real '.$mode.' acknowledgement produces the actual durable SMTP state');
    $saved=Db::run($db,'SELECT * FROM native_mailbox_replies WHERE club_id=? AND id=?',[$store,$draft['id']])->fetch();$again=$faultService->send($draft['id'],1,true);
    $check($again['state']===$expected&&$count===1&&Db::run($db,'SELECT * FROM native_mailbox_replies WHERE club_id=? AND id=?',[$store,$draft['id']])->fetch()===$saved,'real '.$mode.' acknowledgement never repeats SMTP or rewrites the original outcome');
}
$root=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/own-mailbox-processes';mkdir($root,0700,true);$counter=$root.'/calls.log';
$runChild=static function(string $reply,bool $kill,float $start)use($key,$counter):array{
    $process=proc_open([...TestSupport::phpCommand(),__FILE__,$kill?'--kill':'--send'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Own mailbox subprocess unavailable.');
    fwrite($pipes[0],json_encode(['id'=>$reply,'version'=>1,'key'=>base64_encode($key),'calls'=>$counter,'kill'=>$kill,'start'=>$start],JSON_THROW_ON_ERROR));fclose($pipes[0]);return [$process,$pipes];
};
$finish=static function(array $child):array{[$process,$pipes]=$child;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($process),$out,$err];};
$draft=$mailbox->saveReply($id,bin2hex(random_bytes(16)),0,'Own two-worker original');$start=microtime(true)+.8;$children=[$runChild($draft['id'],false,$start),$runChild($draft['id'],false,$start)];$results=array_map($finish,$children);
$check($results[0][0]===0&&$results[1][0]===0&&$results[0][2]===''&&$results[1][2]===''&&substr_count(file_get_contents($counter),'handoff')===1&&$mailbox->reply($draft['id'])['state']==='accepted','two real concurrent PHP workers produce one external handoff and one accepted original');
$killed=$mailbox->saveReply($id,bin2hex(random_bytes(16)),0,'Own actually killed transport');$result=$finish($runChild($killed['id'],true,microtime(true)));
$check($result[0]!==0&&$mailbox->reply($killed['id'])['state']==='sending','real SIGKILL retains the committed sending intention before any outcome rewrite');
$beforeCalls=substr_count(file_get_contents($counter),'handoff');$mailbox->send($killed['id'],1,true);$check(substr_count(file_get_contents($counter),'handoff')===$beforeCalls&&$mailbox->reply($killed['id'])['state']==='sending','reopening a killed SMTP intention never creates another transport');
$check(ownOriginalDatabaseHash($db,$protected)===$protectedHash,'all mailbox operations leave every prior business table byte-identical');
require __DIR__.'/support/mailbox-interface-models.php';
if(ob_get_level()>0)ob_end_flush();
require __DIR__.'/support/shared-mailbox-accounts.php';
// Actual authenticated MIME originals are rendered separately from the manager.
$inline=base64_encode(file_get_contents(dirname(__DIR__).'/native/Web/assets/site/apple-touch-icon.png'));
$htmlRaw="From: Own HTML sender <html@example.invalid>\r\nTo: mailbox@example.invalid\r\nMessage-ID: <own-html-original@example.invalid>\r\nSubject: Own original HTML layout\r\nMIME-Version: 1.0\r\nContent-Type: multipart/related; boundary=own-html-related\r\n\r\n--own-html-related\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n<html><head><style>td{color:#123456;background:#ffffff}@import url(https://tracker.example/style);body{background-image:url(https://tracker.example/css)}</style></head><body><table><tr><td>Own <strong>HTML original ä🙂</strong><img src=\"cid:own-logo\" alt=\"Own embedded logo\"><img src=\"https://tracker.example/pixel\" alt=\"Remote picture\"></td></tr></table><script>window.ownMailInjected=true</script><p onclick=\"window.ownMailInjected=true\">Own paragraph</p><form action=\"https://tracker.example/submit\"><input name=\"password\"></form><a href=\"javascript:alert(1)\">Unsafe</a><meta http-equiv=\"refresh\" content=\"0;url=https://tracker.example/redirect\"></body></html>\r\n--own-html-related\r\nContent-Type: image/png\r\nContent-ID: <own-logo>\r\nContent-Transfer-Encoding: base64\r\n\r\n".$inline."\r\n--own-html-related--\r\n";
$htmlCalls=0;$htmlSender=static function(array$a,array$m)use(&$htmlCalls):string{$htmlCalls++;return$m['message_id'];};$htmlBox=new Mailbox($db,'own-mail-admin',$key,static fn()=>['uidvalidity'=>8899,'messages'=>[['uid'=>1,'original'=>$htmlRaw]]],$htmlSender,static fn()=>ownMailboxAccount());$htmlBox->saveSettings($settings,$htmlBox->settings()['version']);$htmlBox->fetch();$htmlId=$htmlBox->listing()['rows'][0]['id'];$htmlView=$htmlBox->formatted($htmlId);$htmlDoc=new DOMDocument();$htmlDoc->loadHTML($htmlView);$htmlXpath=new DOMXPath($htmlDoc);
$check(str_starts_with(strtolower($htmlView),'<!doctype html>')&&$htmlXpath->query('//table//strong')->length===1&&str_contains($htmlView,'color:#123456'),'actual HTML5 mail retains original table and formatting without entering manager CSS');
$check($htmlXpath->query('//img[starts-with(@src,"data:image/png;base64,")]')->length===1&&$htmlXpath->query('//img[starts-with(@src,"https:")]')->length===0,'validated embedded raster image renders while remote image needs deliberate request');
$check($htmlXpath->query('//script|//form|//input|//meta[@http-equiv]|//*[@onclick]|//a[starts-with(@href,"javascript:")]')->length===0&&!str_contains($htmlView,'url(https://tracker.example'),'mail scripts forms redirects event attributes and remote CSS fetches removed');
$remoteView=$htmlBox->formatted($htmlId,true);$check(str_contains($remoteView,'src="https://tracker.example/pixel"')&&$htmlBox->original($htmlId)===$htmlRaw,'deliberate remote image view retains byte-exact authenticated original');
$htmlQuery=['view'=>'messages','tab'=>'inbox','mailbox_account'=>'board','mail'=>$htmlId,'mailbox_html'=>$htmlId];$check(MailboxForm::html($htmlQuery)===['id'=>$htmlId,'images'=>false],'HTML endpoint bound to exact mailbox and selected original');$deny(fn()=>MailboxForm::html(array_replace($htmlQuery,['mail'=>bin2hex(random_bytes(16))])),'HTML view cannot substitute a different selected message');$deny(fn()=>MailboxForm::html($htmlQuery+['mailbox_images'=>[]]),'remote image choice has strict scalar shape');
$htmlReplyId=bin2hex(random_bytes(16));$replyHtml='<p>Own <strong>formatted reply ä🙂</strong></p><ul><li>Original list</li></ul><script>forbidden()</script>';$htmlPlain=Kulturhus\Native\Shared\RichText::plain($replyHtml);$htmlReply=$htmlBox->saveReply($htmlId,$htmlReplyId,0,$htmlPlain,$replyHtml);$htmlWire=MailboxTransport::compose(ownMailboxAccount(),$htmlReply['payload']);
$check(str_contains($htmlReply['payload']['html'],'<strong>')&&str_contains($htmlWire->getHtmlBody(),'<ul>')&&!str_contains($htmlWire->getHtmlBody(),'<script>')&&$htmlWire->getTextBody()===$htmlReply['payload']['text'],'actual composed reply sends sanitized HTML and its derived plain alternative');
$check($htmlBox->saveReply($htmlId,$htmlReplyId,0,$htmlPlain,$replyHtml)['version']===$htmlReply['version'],'same exact formatted reply recovers original draft once');$deny(fn()=>$htmlBox->saveReply($htmlId,$htmlReplyId,0,$htmlPlain,str_replace(['<strong>','</strong>'],['<em>','</em>'],$replyHtml)),'different formatting cannot silently replace a replayed reply with same plain text');
$htmlAccepted=$htmlBox->send($htmlReplyId,$htmlReply['version'],true);$htmlBox->send($htmlReplyId,$htmlAccepted['version'],true);$check($htmlCalls===1&&$htmlBox->original($htmlId)===$htmlRaw,'formatted accepted reply hands off once and preserves original MIME bytes');
$unassignedBefore=$htmlBox->get($htmlId);$unassignedBoard=new Mailbox($db,'own-mail-board',$key,null,$htmlSender,static fn()=>ownMailboxAccount());$unassignedDraft=$unassignedBoard->saveReply($htmlId,bin2hex(random_bytes(16)),0,'Own board reply without assignment');$unassignedAccepted=$unassignedBoard->send($unassignedDraft['id'],(int)$unassignedDraft['version'],true);$unassignedBoard->send($unassignedDraft['id'],(int)$unassignedAccepted['version'],true);$check($unassignedBefore['assigned_to']===null&&$htmlBox->get($htmlId)===$unassignedBefore&&$unassignedAccepted['state']==='accepted'&&$htmlCalls===2,'actual board member replies to an unassigned original once without changing responsibility or the source');
$optionalPage=(new MailboxPage($db,'own-mail-board','own-csrf',$unassignedBoard))->render(['view'=>'messages','tab'=>'inbox','mail'=>$htmlId]);$optionalDom=new DOMDocument();$optionalErrors=libxml_use_internal_errors(true);try{$optionalDom->loadHTML($optionalPage);}finally{libxml_clear_errors();libxml_use_internal_errors($optionalErrors);}$optionalXpath=new DOMXPath($optionalDom);$check($optionalXpath->query('//a[@data-mailbox-reply-jump and @href="#mailbox-reply"]')->length===1&&$optionalXpath->query('//*[@id="mailbox-reply"]//textarea[@name="reply_text"]')->length===1&&str_contains($optionalPage,'Du kannst auch ohne zugewiesene Person antworten.')&&str_contains($optionalPage,'Zuständige Person (optional)'),'unassigned board conversation exposes its direct reply link editor and optional responsibility label');
// A formatted editor has one authoritative body, including mobile paragraph and NBSP normalization.
$projectionId=bin2hex(random_bytes(16));$projectionHtml='<div>Guten Morgen</div><div><br></div><div>Hier teste ich&nbsp;🙂</div>';$projection=$htmlBox->saveReply($htmlId,$projectionId,0,'Outdated invisible text projection',$projectionHtml);$projectionExpected="Guten Morgen\n\nHier teste ich 🙂";$projectionMime=MailboxTransport::compose(ownMailboxAccount(),$projection['payload']);$check($projection['payload']['text']===$projectionExpected&&$projectionMime->getTextBody()===$projectionExpected&&str_contains($projectionMime->getHtmlBody(),'Hier teste ich'),'mobile rich paragraph reply derives its actual MIME text without rejecting a stale hidden projection');$projectionSent=$htmlBox->send($projectionId,(int)$projection['version'],true);$projectionReplay=$htmlBox->saveReply($htmlId,$projectionId,0,'Another invisible projection',$projectionHtml);$check($projectionSent['state']==='accepted'&&$projectionReplay['state']==='accepted'&&$htmlCalls===3,'same formatted reply recovers the accepted original without another handoff despite helper text differences');$deny(fn()=>$htmlBox->saveReply($htmlId,bin2hex(random_bytes(16)),0,'Invisible nonempty helper','<script>not a body</script>'),'empty sanitized rich body never becomes an email from its hidden helper');
$trashDraft=$unassignedBoard->saveReply($htmlId,bin2hex(random_bytes(16)),0,'Own unsent reply retained through trash');$beforeTrash=$htmlBox->get($htmlId);$beforeActive=$htmlBox->listing()['total'];$trashQuery=['view'=>'messages','tab'=>'inbox','mail'=>$htmlId];$trashPost=['action'=>'mailbox-trash','csrf'=>'own-csrf','mail'=>$htmlId,'mail_version'=>(string)$beforeTrash['version'],'mailbox_account'=>'board','mailbox_state'=>'active','mailbox_assigned'=>'all','mailbox_page'=>'1'];$trashResult=(new MailboxPage($db,'own-mail-board','own-csrf',$unassignedBoard))->action($trashPost,$trashQuery);$inTrash=$htmlBox->get($htmlId);$check($inTrash['state']==='trashed'&&$inTrash['assigned_to']===null&&$htmlBox->listing()['total']===$beforeActive-1&&$htmlBox->listing('trashed')['rows'][0]['id']===$htmlId&&$trashResult['notice']==='Mail in den Papierkorb verschoben.','one actual board delete command moves an unassigned message only to the manager trash');$check($htmlBox->original($htmlId)===$htmlRaw&&$htmlBox->reply($trashDraft['id'])['payload']===$trashDraft['payload'],'trash retains byte-exact encrypted original attachments and unsent reply');$deny(fn()=>$unassignedBoard->send($trashDraft['id'],(int)$trashDraft['version'],true),'trash prevents an existing unsent reply handoff');$check($htmlCalls===3&&$htmlBox->reply($trashDraft['id'])['state']==='draft','blocked trash reply remains unsent without changing its original intent');$deny(fn()=>$other->change($htmlId,(int)$inTrash['version'],'','trashed'),'foreign club cannot delete a known message');$deny(fn()=>(new Mailbox($db,'own-mail-admin',$key,mailbox:'press'))->change($htmlId,(int)$inTrash['version'],'','trashed'),'another shared mailbox cannot delete this original');
$restorePost=array_replace($trashPost,['action'=>'mailbox-restore','mail_version'=>(string)$inTrash['version']]);$restoreResult=(new MailboxPage($db,'own-mail-board','own-csrf',$unassignedBoard))->action($restorePost,$trashQuery);$restored=$htmlBox->get($htmlId);$check($restored['state']==='active'&&$restored['assigned_to']===null&&(int)$restored['version']===(int)$beforeTrash['version']+2&&$htmlBox->original($htmlId)===$htmlRaw&&$restoreResult['notice']==='Mail wiederhergestellt.','restore returns the same original to the inbox without assigning anybody');$deny(fn()=>(new MailboxPage($db,'own-mail-board','own-csrf',$unassignedBoard))->action($trashPost,$trashQuery),'stale delete cannot remove a subsequently restored message');$check($htmlBox->get($htmlId)===$restored,'stale delete preserves the restored source exactly');
require __DIR__.'/support/mailbox-conversations-attachments.php';
require __DIR__.'/support/mailbox-usability.php';
if(getenv('DVM_GENERAL_MAILBOX_BROWSER')==='1'){
    require __DIR__.'/support/editorial-browser-fixture.php';
    $previousSecret=getenv('APP_SECRET');putenv('APP_SECRET='.bin2hex(random_bytes(32)));$fixture=ownEditorialBrowserFixture($db);
    $browserKey=Kulturhus\Verein\ContactArchive::serverKey();$channels=new Kulturhus\Verein\MailChannelSettings($db,$fixture['accounts']['admin']['actor'],$browserKey);$channelState=$channels->state();
    $channelState['data']['channels']['board']=array_replace($channelState['data']['channels']['board'],['override'=>true,'host'=>'smtp.example.invalid','port'=>'587','user'=>'mailbox@example.invalid','from'=>'mailbox@example.invalid','password'=>'Own synthetic browser SMTP password']);$channels->save($channelState['data'],$channelState['version']);
    Db::run($db,'INSERT INTO admission_board(club_id,actor_id,office,enabled,version) VALUES(?,?,?,?,1)',[$fixture['club'],$fixture['accounts']['reader']['actor'],'Own mailbox office',1]);
    (new Kulturhus\Native\Integration\ManagerBridge($db,$fixture['accounts']['admin']['actor'],'native',static fn()=>null))->access();
    $browserExtraParts="--own-mailbox-boundary\r\nContent-Type: image/png\r\nContent-Disposition: attachment; filename=photo.png\r\nContent-Transfer-Encoding: base64\r\n\r\n".$inline."\r\n--own-mailbox-boundary\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=plan.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode($ownMailboxAttachmentPdf)."\r\n";
    $browserRaw=static fn(int $i):string=>"From: Original browser sender <sender@example.invalid>\r\nReply-To: reply@example.invalid\r\nTo: mailbox@example.invalid\r\nSubject: Browser original $i\r\nMessage-ID: <own-browser-$i@example.invalid>\r\n".($i===12?"In-Reply-To: <own-browser-11@example.invalid>\r\n":"")."Content-Type: multipart/mixed; boundary=own-mailbox-boundary\r\n\r\n--own-mailbox-boundary\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nOriginal browser human text $i ä🙂 <script>notExecuted()</script>\r\n--own-mailbox-boundary\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<table style=\"background:#ffffff;color:#17352f\"><tr><td><strong>Original browser human text $i ä🙂</strong> &lt;script&gt;notExecuted()&lt;/script&gt;</td></tr></table><script>window.ownMailInjected=true</script>\r\n--own-mailbox-boundary\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=original.bin\r\nContent-Transfer-Encoding: base64\r\n\r\nAAECA/8=\r\n".$browserExtraParts."--own-mailbox-boundary--\r\n";
    $browserReader=static function(array $config,int $validity,int $last)use($browserRaw):array{$rows=[];for($i=max(1,$last+1);$i<=14;$i++)$rows[]=['uid'=>$i,'original'=>$browserRaw($i)];return ['uidvalidity'=>91,'messages'=>$rows];};
    $browserMailbox=new Mailbox($db,$fixture['accounts']['admin']['actor'],$browserKey,$browserReader);$browserMailbox->saveSettings($settings,0);$browserMailbox->fetch();
    $browserData=['board'=>Kulturhus\Native\Integration\ManagerBridge::actorKey($fixture['accounts']['reader']['actor'],$fixture['club']),'messages'=>[],'hashes'=>[]];
    foreach(['js'=>1,'basic'=>2]as$mode=>$uid){$browserData['messages'][$mode]=Db::run($db,'SELECT id FROM native_mailbox_messages WHERE club_id=? AND message_uid=?',[Kulturhus\Native\Integration\ManagerBridge::clubKey($fixture['club']),$uid])->fetchColumn();$browserData['hashes'][$mode]=hash('sha256',$browserRaw($uid));}
    $browserData['attachment_hashes']=['photo.png'=>hash('sha256',base64_decode($inline,true)),'plan.pdf'=>hash('sha256',$ownMailboxAttachmentPdf)];
    foreach(['root'=>11,'child'=>12]as$mode=>$uid)$browserData['thread'][$mode]=Db::run($db,'SELECT id FROM native_mailbox_messages WHERE club_id=? AND message_uid=?',[Kulturhus\Native\Integration\ManagerBridge::clubKey($fixture['club']),$uid])->fetchColumn();
    $browserThreadBox=new Mailbox($db,$fixture['accounts']['admin']['actor'],$browserKey,sender:static fn(array$a,array$m):string=>$m['message_id'],account:static fn()=>ownMailboxAccount());$browserThreadDraft=$browserThreadBox->saveReply($browserData['thread']['root'],bin2hex(random_bytes(16)),0,'Synthetic manager reply inside this conversation');$browserThreadBox->send($browserThreadDraft['id'],(int)$browserThreadDraft['version'],true);
    $tables=array_values(array_filter($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),static fn(string $table):bool=>!str_starts_with($table,'native_mailbox_')&&!in_array($table,['native_private_settings','native_auth_sessions','khcms_state'],true)));
    $originals=ownOriginalDatabaseHash($db,$tables);$privateFilter=static fn():array=>[' WHERE club_id<>? OR purpose NOT IN (?,?)',[Kulturhus\Native\Integration\ManagerBridge::clubKey($fixture['club']),'general-mail','general-mail-cursor']];$privateOriginals=ownOriginalDatabaseHash($db,['native_private_settings'],$privateFilter);
    $messageOriginals=[];foreach(Db::run($db,'SELECT id,binding,uidvalidity,message_uid,original_hash,envelope_cipher,original_cipher FROM native_mailbox_messages WHERE club_id=?',[Kulturhus\Native\Integration\ManagerBridge::clubKey($fixture['club'])])->fetchAll()as$row)$messageOriginals[$row['id']]=hash('sha256',serialize($row));
    $browser=ownEditorialBrowserStart($fixture,$browserData);
    try{
        $process=proc_open(['node',__DIR__.'/general-mailbox-browser.mjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);if(!is_resource($process))throw new RuntimeException('Own mailbox browser unavailable.');fwrite($pipes[0],json_encode($browser['fixture'],JSON_THROW_ON_ERROR));fclose($pipes[0]);if(proc_close($process)!==0)throw new RuntimeException('Actual mailbox manager browser failed.');
        $check(ownOriginalDatabaseHash($db,$tables)===$originals&&ownOriginalDatabaseHash($db,['native_private_settings'],$privateFilter)===$privateOriginals,'actual mailbox forms leave every original business row and unrelated private setting exact');
        foreach(Db::run($db,'SELECT id,binding,uidvalidity,message_uid,original_hash,envelope_cipher,original_cipher FROM native_mailbox_messages WHERE club_id=?',[Kulturhus\Native\Integration\ManagerBridge::clubKey($fixture['club'])])->fetchAll()as$row){if(($messageOriginals[$row['id']]??null)!==hash('sha256',serialize($row)))throw new RuntimeException('Browser changed original message bytes or server provenance.');unset($messageOriginals[$row['id']]);}
        $check($messageOriginals===[],'real assignment archive draft errors and raw downloads preserve every earlier encrypted MIME original');
        require __DIR__.'/support/mailbox-interface-browser-fixture.php';
    }finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);putenv($previousSecret===false?'APP_SECRET':'APP_SECRET='.$previousSecret);}
}
echo json_encode(['suite'=>'native-general-mailbox','checks'=>$n,'live_transport'=>false],JSON_THROW_ON_ERROR)."\n";
