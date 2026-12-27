<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require dirname(__DIR__,2).'/vendor/autoload.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\TestSupport;use Kulturhus\Native\Shared\{Db,SecretBox,Identity};use Kulturhus\Native\Auth\Service;use Kulturhus\Native\Integration\{ManagerBridge,MemberAccounts,MemberDelivery};use Kulturhus\Native\Delivery\{MailAccount,DeliveryNotStarted};use Kulturhus\Verein\{Registry,Settings,SettingsSchema,Finance,AdmissionVotes,MembershipApplications};
$db=TestSupport::db();Kulturhus\Native\Installer\SchemaRegistry::install($db);$n=0;$check=static function(bool$ok,string$label)use(&$n){if(!$ok)throw new RuntimeException($label);$n++;echo'PASS '.$label."\n";};Db::run($db,"INSERT INTO clubs VALUES('own-member-preflight','Own member club')");Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES('own-member-admin','own-member-preflight','members',1),('own-member-board','own-member-preflight','member',0)");$access=(new ManagerBridge($db,'own-member-admin','native',static fn()=>null))->access();$origin='https://membership-preflight.example.invalid';
$root=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/membership-preflight';mkdir($root,0700);file_put_contents($root.'/private.key',random_bytes(32));chmod($root.'/private.key',0600);putenv('KH_NATIVE_PRIVATE_KEY_FILE='.$root.'/private.key');putenv('KH_NATIVE_MANAGER=1');putenv('VEREIN_AUTH=native');$box=SecretBox::fromFile($root.'/private.key');$auth=new Service($db,random_bytes(32));$accounts=new MemberAccounts($db,$auth,$box);$registry=new Registry($db,'own-member-admin');$settings=new Settings($db,'own-member-admin');$settings->save('club',array_replace(SettingsSchema::defaults('club'),['name'=>'Own member club','street'=>'Own fixture street','postcode'=>'00000','city'=>'Own fixture city']),0);(new Identity($db,$access))->save(['origin'=>$origin,'club_version'=>1],0);$mail=new MailAccount($db,$box,static fn()=>Kulturhus\Verein\Infrastructure\Runtime\ServerKey::nativeRuntime($root.'/private.key'));
$manual=$registry->saveContact(null,0,'person','Own manual member','manual@example.invalid','Own fixture address');$registry->addMembership($manual,'','aktiv','2026-01-01',true);$prepared=$accounts->prepare('own-member-preflight',$manual);$onboarding=Db::run($db,'SELECT * FROM native_member_onboarding WHERE club_id=? AND contact_id=?',['own-member-preflight',$manual])->fetch();$before=ownOriginalDatabaseHash($db,['contacts','memberships','native_auth_accounts','native_member_onboarding']);$result=$accounts->run('own-member-preflight',$origin,static fn($message)=>$mail->prepare($access->club(),$message,'membership'));$check(($result['held']??0)===1&&Db::run($db,'SELECT mail_status FROM manual_member_accounts WHERE club_id=? AND contact_id=?',['own-member-preflight',$manual])->fetchColumn()==='pending','known missing mailbox retains pending manual original instead of unknown onboarding send');$check($accounts->prepare('own-member-preflight',$manual)===$prepared&&Db::run($db,'SELECT * FROM native_member_onboarding WHERE club_id=? AND contact_id=?',['own-member-preflight',$manual])->fetch()===$onboarding&&ownOriginalDatabaseHash($db,['contacts','memberships','native_auth_accounts','native_member_onboarding'])===$before,'manual retry retains exact original account setup token cipher person and membership');
foreach(['KULTURHUS_DISABLE_MAIL'=>'0','KULTURHUS_LOCAL_DEMO'=>'0','VEREIN_MODE'=>'production','APP_ENV'=>'production']as$name=>$value)putenv($name.'='.$value); // Capturing/local MIME callbacks only; never SMTP.
$serverKey=Kulturhus\Verein\Infrastructure\Runtime\ServerKey::nativeRuntime($root.'/private.key');$channels=new Kulturhus\Verein\MailChannelSettings($db,'own-member-admin',$serverKey);$state=$channels->state();$state['data']['channels']['board']=array_replace($state['data']['channels']['board'],['override'=>true,'host'=>'smtp.example.invalid','port'=>'587','user'=>'own-member-mail','password'=>'Own synthetic membership mail','from'=>'members@example.invalid','reply'=>'reply@example.invalid']);$channels->save($state['data'],0);$manualMessages=[];$result=$accounts->run('own-member-preflight',$origin,static function($message)use($mail,$access,&$manualMessages){$mail->prepare($access->club(),$message,'membership');$manualMessages[]=$message;});$check($result['sent']===1&&count($manualMessages)===1&&str_contains($manualMessages[0]['text'],$prepared['setup_token']),'same manual setup token reaches corrected shared mailbox once');$check($accounts->run('own-member-preflight',$origin,static fn()=>throw new RuntimeException('No second manual access'))['sent']===0,'completed original access mail never repeats');
(new AdmissionVotes($db,'own-member-admin'))->grant('own-member-board',0,'Schriftführer',true,true);$bank=array_replace(SettingsSchema::defaults('bank'),['account_id'=>(new Finance($db,'own-member-admin'))->createAccount('Own contribution bank','offline','0','2026-01-01'),'holder'=>'Own member club','iban'=>'DE89370400440532013000','bic'=>'COBADEFFXXX']);$settings->save('bank',$bank,0);$applications=new MembershipApplications($db,'own-member-preflight','own-member-board');$config=$applications->settings()['config'];$config['enabled']=true;(new MembershipApplications($db,'own-member-preflight','own-member-admin'))->saveSettings($config,0);$application=$applications->submit(['first_name'=>'Own','last_name'=>'Admission','birthday'=>'1990-01-02','email'=>'admission@example.invalid','address'=>'Own fixture street\n00000 Own fixture city','membership_type'=>'single'],bin2hex(random_bytes(16)),1,true);$contact=$applications->review($application,1,'accepted','Own confirmed board decision',start:date('Y-m-d'),externalDecision:true,decisionDate:date('Y-m-d'),familyTarget:'single');$welcome=Db::run($db,'SELECT * FROM membership_welcome WHERE club_id=? AND application_id=?',['own-member-preflight',$application])->fetch();$check($welcome['welcome_status']==='pending'&&$welcome['entry_id']!==null&&$welcome['invoice_status']==='waiting','actual board admission queues separate welcome and original issued contribution');$accounts->prepare('own-member-preflight',$contact);$account=$accounts->prepare('own-member-preflight',$contact);$private=Db::run($db,'SELECT * FROM native_member_onboarding WHERE club_id=? AND contact_id=?',['own-member-preflight',$contact])->fetch();$protected=['contacts','memberships','membership_applications','finance_entries','finance_transactions','contribution_invoices','documents','document_files'];$before=ownOriginalDatabaseHash($db,$protected);
$locker=TestSupport::db();
$attempts=0;
$capture=static function()use(&$attempts):void{++$attempts;};
$locker->beginTransaction();
try{
    Db::run($locker,"UPDATE contacts SET name='Pending' WHERE club_id=? AND id=?",['own-member-preflight',$contact]);
    $locked=MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,$capture,$capture);
    $pending=Db::run($db,'SELECT welcome_status,invoice_status FROM membership_welcome WHERE club_id=? AND application_id=?',
        ['own-member-preflight',$application])->fetch(PDO::FETCH_ASSOC);
    $check($attempts===0&&$locked['welcome']===0&&$pending===['welcome_status'=>'pending','invoice_status'=>'waiting']
        &&!$db->inTransaction(),'busy profile defers the original welcome and its invoice without a delivery attempt');
}finally{$locker->rollBack();}
$check($accounts->prepare('own-member-preflight',$contact)===$account
    &&ownOriginalDatabaseHash($db,$protected)===$before,'busy profile leaves the original account and admission unchanged');
$recipient=Db::run($db,'SELECT email FROM membership_welcome WHERE club_id=? AND application_id=?',
    ['own-member-preflight',$application])->fetchColumn();
Db::run($db,"UPDATE membership_welcome SET email='other-person@example.invalid' WHERE club_id=? AND application_id=?",
    ['own-member-preflight',$application]);
try{
    $refused=MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,$capture,$capture);
    $review=Db::run($db,'SELECT welcome_status,invoice_status FROM membership_welcome WHERE club_id=? AND application_id=?',
        ['own-member-preflight',$application])->fetch(PDO::FETCH_ASSOC);
    $check($attempts===0&&$refused['welcome']===0&&$review===['welcome_status'=>'needs_account','invoice_status'=>'waiting'],
        'a different welcome recipient still needs explicit review and cannot receive a setup link or invoice');
}finally{
    Db::run($db,"UPDATE membership_welcome SET email=?,welcome_status='pending' WHERE club_id=? AND application_id=?",
        [$recipient,'own-member-preflight',$application]);
}
$result=MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,static fn()=>throw new DeliveryNotStarted('mail_configuration_missing'),static fn()=>throw new RuntimeException('Invoice cannot precede welcome'));$check($result['welcome']===0&&Db::run($db,'SELECT welcome_status FROM membership_welcome WHERE club_id=? AND application_id=?',['own-member-preflight',$application])->fetchColumn()==='pending','known unsent welcome retains original accepted admission for retry');$check($accounts->prepare('own-member-preflight',$contact)===$account&&Db::run($db,'SELECT * FROM native_member_onboarding WHERE club_id=? AND contact_id=?',['own-member-preflight',$contact])->fetch()===$private&&ownOriginalDatabaseHash($db,$protected)===$before,'welcome retry retains original private invitation all membership rows and issued PDF bytes');
$welcomeMessages=[];$result=MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,static function($message)use($mail,$access,&$welcomeMessages){$mail->prepare($access->club(),$message,'membership');$welcomeMessages[]=$message;},static fn()=>throw new DeliveryNotStarted('mail_configuration_missing'));$held=Db::run($db,'SELECT * FROM membership_welcome WHERE club_id=? AND application_id=?',['own-member-preflight',$application])->fetch();$check($result['welcome']===1&&count($welcomeMessages)===1&&str_contains($welcomeMessages[0]['text'],$account['setup_token'])&&$held['welcome_status']==='sent'&&$held['invoice_status']==='waiting','original welcome sends once while definitely unsent separate invoice remains waiting');$check(ownOriginalDatabaseHash($db,$protected)===$before,'held contribution invoice changes no original admission accounting or PDF');
$invoiceMessages=[];$result=MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,static fn()=>throw new RuntimeException('No repeated welcome'),static function($message)use($mail,$access,&$invoiceMessages){$mail->prepare($access->club(),$message,'contributions');$invoiceMessages[]=$message;});$done=Db::run($db,'SELECT * FROM membership_welcome WHERE club_id=? AND application_id=?',['own-member-preflight',$application])->fetch();$check($result['welcome']===1&&count($invoiceMessages)===1&&count($invoiceMessages[0]['attachments'])===1&&$done['invoice_status']==='sent'&&$done['welcome_sent_at']===$held['welcome_sent_at'],'same issued invoice resumes once with original attachment without a second welcome');$check(MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,static fn()=>throw new RuntimeException('No second welcome'),static fn()=>throw new RuntimeException('No second invoice'))['welcome']===0&&ownOriginalDatabaseHash($db,$protected)===$before,'completed admission delivery never repeats or mutates any original membership invoice or PDF');
final class OwnAdmissionAcknowledgement extends PDO{public bool $armed=false;public bool $lostCleanup=false;}
final class OwnAdmissionAcknowledgedStatement extends PDOStatement{
 protected function __construct(private OwnAdmissionAcknowledgement $owner){}
 public function execute(?array$params=null):bool{$ok=parent::execute($params);
 if($this->owner->lostCleanup&&str_contains($this->queryString,"SET o.invite_cipher=NULL,w.account_ack_at=")){
     $this->owner->lostCleanup=false;
     throw new PDOException('Synthetic cleanup acknowledgement lost');
 }
 if($this->owner->armed&&str_contains($this->queryString,"UPDATE membership_welcome SET invoice_status='sent'")){$this->owner->armed=false;throw new PDOException('Own accepted admission invoice UPDATE acknowledgement lost');}return$ok;}
}
$next=$applications->submit(['first_name'=>'Own','last_name'=>'Acknowledgement','birthday'=>'1990-01-02','email'=>'admission-ack@example.invalid','address'=>'Own fixture address','membership_type'=>'single'],bin2hex(random_bytes(16)),1,true);$applications->review($next,1,'accepted','Own next board decision',start:date('Y-m-d'),externalDecision:true,decisionDate:date('Y-m-d'),familyTarget:'single');MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,static function($message)use($mail,$access){$mail->prepare($access->club(),$message,'membership');},static fn()=>throw new DeliveryNotStarted('mail_configuration_missing'));$held=Db::run($db,'SELECT * FROM membership_welcome WHERE club_id=? AND application_id=?',['own-member-preflight',$next])->fetch();$check($held['welcome_status']==='sent'&&$held['invoice_status']==='waiting','next actual admission isolates original issued invoice after one confirmed welcome');$before=ownOriginalDatabaseHash($db,$protected);$cfg=TestSupport::config();$fault=new OwnAdmissionAcknowledgement('mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$fault->setAttribute(PDO::ATTR_STATEMENT_CLASS,[OwnAdmissionAcknowledgedStatement::class,[$fault]]);$calls=0;$result=MemberDelivery::run($fault,$auth,$box,'own-member-preflight',$origin,static fn()=>throw new RuntimeException('No repeated accepted welcome'),static function($message)use($mail,$access,$fault,&$calls){$mail->prepare($access->club(),$message,'contributions');$calls++;$fault->armed=true;});$accepted=Db::run($db,'SELECT * FROM membership_welcome WHERE club_id=? AND application_id=?',['own-member-preflight',$next])->fetch();$check($calls===1&&$result['welcome']===1&&$accepted['invoice_status']==='sent'&&$accepted['invoice_sent_at']!==null,'real accepted issued-invoice UPDATE acknowledgement loss preserves sent rather than overwriting uncertainty');$check(MemberDelivery::run($db,$auth,$box,'own-member-preflight',$origin,static fn()=>throw new RuntimeException('No repeated welcome'),static fn()=>throw new RuntimeException('No repeated accepted invoice'))['welcome']===0&&Db::run($db,'SELECT * FROM membership_welcome WHERE club_id=? AND application_id=?',['own-member-preflight',$next])->fetch()===$accepted&&ownOriginalDatabaseHash($db,$protected)===$before,'accepted original invoice recovery never repeats or rewrites admission members accounting or PDF');
$invalid=$registry->saveContact(null,0,'person','Own invalid access mail','invalid-access@example.invalid','Own fixture address');$registry->addMembership($invalid,'','aktiv','2026-01-01',true);$accounts->prepare('own-member-preflight',$invalid);$before=ownOriginalDatabaseHash($db,['contacts','memberships','native_auth_accounts','native_member_onboarding']);$result=$accounts->run('own-member-preflight',$origin,static fn()=>throw new DeliveryNotStarted('mail_message_invalid'));$check($result['blocked']===1&&Db::run($db,'SELECT mail_status FROM manual_member_accounts WHERE club_id=? AND contact_id=?',['own-member-preflight',$invalid])->fetchColumn()==='disabled'&&Db::run($db,'SELECT state FROM manual_member_accounts WHERE club_id=? AND contact_id=?',['own-member-preflight',$invalid])->fetchColumn()==='needs_review'&&ownOriginalDatabaseHash($db,['contacts','memberships','native_auth_accounts','native_member_onboarding'])===$before,'definitely unsent invalid access message is stopped without changing original account invitation or membership');
// Synthetic setup copies for completed admissions. Never hand these to a transport.
$club='own-member-preflight';
$db->exec("INSERT INTO clubs VALUES('own-other-cleanup','Other cleanup');
    INSERT INTO contacts(id,club_id,kind,name,email) WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<26)
    SELECT CONCAT('clean-',LPAD(i,2,'0')),'own-member-preflight','person',CONCAT('Clean ',i),CONCAT('clean',i,'@example.invalid') FROM seq;
    INSERT INTO contacts(id,club_id,kind,name,email) VALUES('clean-07','own-other-cleanup','person','Other','other@example.invalid')");
$db->exec("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
    SELECT id,club_id,id,id,'aktiv','2020-01-02' FROM contacts WHERE id LIKE 'clean-%';
    INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at,contact_id)
    SELECT id,club_id,id,'accepted','{}','{}','{}',1,'2020-01-02',id FROM contacts WHERE id LIKE 'clean-%';
    INSERT INTO membership_welcome(club_id,application_id,contact_id,membership_id,email,payload,welcome_status,invoice_status,created_at,welcome_sent_at)
    SELECT club_id,id,id,id,email,'{}',IF(id='clean-02','uncertain','sent'),'skipped',IF(id='clean-06','2021-01-02','2020-01-02'),'2021-02-01' FROM contacts WHERE id LIKE 'clean-%';
    INSERT INTO manual_member_accounts(club_id,contact_id,email,username,creation_key,state,send_mail,mail_status,requested_by,created_at,application_id)
    SELECT club_id,id,email,id,id,'ready',0,IF(id='clean-03','pending','disabled'),'own-member-board','2020-01-02',IF(id='clean-04','other',id)
    FROM contacts WHERE id LIKE 'clean-%';
    INSERT INTO native_member_onboarding(club_id,contact_id,account_id,username,email,invite_cipher,expires_at,created_at)
    SELECT club_id,id,MD5(CONCAT(club_id,id)),id,IF(id='clean-05','changed@example.invalid',email),'synthetic',1,UTC_TIMESTAMP()
    FROM contacts WHERE id LIKE 'clean-%'");
$states=static fn(string $id)=>Db::run($db,"SELECT w.application_id,
    CASE WHEN o.invite_cipher IS NULL AND w.account_ack_at IS NOT NULL THEN 'cleared'
         WHEN o.invite_cipher='synthetic' AND w.account_ack_at IS NULL THEN 'held' ELSE 'partial' END
    FROM membership_welcome w JOIN native_member_onboarding o ON o.club_id=w.club_id AND o.contact_id=w.contact_id
    WHERE w.club_id=? AND w.application_id LIKE 'clean-%' ORDER BY w.application_id",[$id])->fetchAll(PDO::FETCH_KEY_PAIR);
$writes=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_update_multi'")->fetchColumn(1);
$locker->beginTransaction();
try{
    Db::run($locker,"SELECT contact_id FROM native_member_onboarding WHERE club_id=? AND contact_id='clean-01' FOR UPDATE",[$club])->fetch();
    $initial=$writes();
    $accounts->cleanupWelcomes($club);
    $actual=$states($club);
    $check($writes()-$initial===1&&array_values($actual)===[...array_fill(0,6,'held'),...array_fill(0,20,'cleared')]
        &&!$db->inTransaction(),'one atomic cleanup clears only twenty confirmed own original invitations behind busy and newer requests');
    $check($states('own-other-cleanup')===['clean-07'=>'held'],'same admission key of another club keeps its original invitation');
}finally{$locker->rollBack();}
$db->exec("CREATE TRIGGER reject_cleanup BEFORE UPDATE ON membership_welcome FOR EACH ROW
    BEGIN IF NEW.application_id='clean-01' AND NEW.account_ack_at IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic cleanup refusal'; END IF; END");
try{
    $accounts->cleanupWelcomes($club);
    $actual=$states($club);
    $check($actual['clean-01']==='held'&&$actual['clean-06']==='cleared'&&!in_array('partial',$actual,true),
        'one rejected cleanup leaves its encrypted copy intact and permits independent acknowledgements');
}finally{$db->exec('DROP TRIGGER reject_cleanup');}
$fault->lostCleanup=true;
$faultAccounts=new MemberAccounts($fault,$auth,$box);
$changes=static fn()=>(int)$fault->query("SHOW SESSION STATUS LIKE 'Com_update_multi'")->fetchColumn(1);
$previous=$changes();
$faultAccounts->cleanupWelcomes($club);
$check(!$fault->lostCleanup&&$changes()-$previous===1,'lost acknowledgement is confirmed by a read without another cleanup update');
$actual=$states($club);
$check($actual['clean-01']==='cleared'&&count(array_filter($actual,static fn($state)=>$state==='held'))===4,
    'retry clears only the released admission and preserves unrelated invitations');
$initial=$writes();
$accounts->cleanupWelcomes($club);
$check($writes()===$initial&&$states($club)===$actual,'repeated cleanup writes nothing');
echo json_encode(['checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
