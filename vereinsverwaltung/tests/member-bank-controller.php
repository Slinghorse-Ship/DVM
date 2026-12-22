<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';require_once __DIR__.'/../src/Web/View.php';require_once __DIR__.'/../src/People/Members/MemberBankVault.php';
use Kulturhus\Verein\{Database,Registry,MemberBankVault};
session_start();$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);if(!Database::tableExists($db,'member_bank_grants'))throw new RuntimeException('MySQL schema missing member_bank_grants');
$db->exec("INSERT INTO clubs VALUES('a','Synthetic');INSERT INTO actors(id,club_id,role) VALUES('admin','a','members'),('member','a','member')");$registry=new Registry($db,'admin');$contact=$registry->saveContact(null,0,'person','Synthetic member','','');$other=$registry->saveContact(null,0,'person','Synthetic other','','');foreach([$contact,$other] as $id)$registry->addMembership($id,'SYN-'.substr($id,0,6),'aktiv','2020-01-01');$db->prepare('UPDATE actors SET contact_id=? WHERE id=?')->execute([$contact,'member']);
$keyDir=sys_get_temp_dir().'/kh-bank-key-'.bin2hex(random_bytes(6));if(!mkdir($keyDir,0700,true)&&!is_dir($keyDir))throw new RuntimeException('Key directory unavailable');$key=$keyDir.'/v1.key';file_put_contents($key,random_bytes(32));chmod($key,0600);putenv('VEREIN_MEMBER_BANK_KEY_PATH='.$key);$_SESSION=['actor'=>'member','csrf'=>str_repeat('c',64)];
$n=0;function ck($ok,$name){global $n;if(!$ok)throw new RuntimeException($name);$n++;}
$render=static function(array $get,array $post=[])use($db):array{
    $_GET=$get;
    $_POST=$post;
    $_SERVER['REQUEST_METHOD']=$post?'POST':'GET';
    http_response_code(200);
    $production=false;
    require __DIR__.'/../src/People/Members/member-bank-controller.php';
    ob_start();
    try{
        require __DIR__.'/../views/People/Members/member-bank.php';
        $html=ob_get_contents();
    }finally{ob_end_clean();}
    return compact('bankSummary','bankDraft','bankPending','bankError','bankOwn','bankContact','bankContactLabel',
        'memberBankHandled','bankFieldErrors','bankFormVersion','bankEmpty','bankChoices','bankStale','html');
};
$saveForm=static function(string $html):DOMXPath{
    $dom=new DOMDocument();
    @$dom->loadHTML($html);
    return new DOMXPath($dom);
};
$savePath='//form[input[@name="operation" and @value="save"]]';
$expectChooser=static function(array $response,array $eligible,string $label):void{
    $ids=array_column($response['bankChoices']['rows'],'id');
    sort($eligible);
    sort($ids);
    ck($response['bankEmpty'] && !$response['bankOwn'] && $response['bankContact']===''
        && $response['bankSummary']===[] && $response['bankError']==='' && $ids===$eligible
        && str_contains($response['html'],'data-member-bank-choices')
        && !str_contains($response['html'],'name="member_bank_contact"'),$label);
};
try{
 $route=['view'=>'portal','tab'=>'bank'];$r=$render($route);ck($r['bankOwn']&&$r['bankContactLabel']==='Synthetic member'&&$r['bankDraft']===[],'own GET authorized and masked only');
 $form=$saveForm($r['html']);
 $original=$form->evaluate('string('.$savePath.'/input[@name="member_bank_contact"]/@value)');
 ck($original===$contact,'save form is bound to the displayed member');
 $r=$render($route+['person'=>$other]);ck($r['bankSummary']===[]&&$r['bankError']!=='','other member inaccessible');
 $data=['holder'=>'Synthetic Holder','iban'=>'DE89370400440532013000','bic'=>''];$post=['action'=>'member-bank-begin','member_bank_contact'=>$original,'operation'=>'save','version'=>'0','data'=>$data,'password'=>'synthetic-not-authenticated','csrf'=>'wrong'];$r=$render($route,$post);ck($r['memberBankHandled']&&str_contains($r['bankError'],'Formular abgelaufen')&&!isset($_POST['password']),'CSRF fails before auth and password removed');
 $post['csrf']=$_SESSION['csrf'];
 $missing=$post;
 unset($missing['member_bank_contact']);
 foreach([$missing,array_replace($post,['member_bank_contact'=>$other])] as $invalid){
    $r=$render($route,$invalid);
    ck(http_response_code()===422 && $r['bankError']!=='' && $r['bankSummary']===[] && $r['bankDraft']===[]
        && !isset($_POST['password']) && (int)$db->query('SELECT COUNT(*) FROM member_bank_grants')->fetchColumn()===0,
        'missing or mismatched member identifier is rejected before granting access');
 }
 $r=$render($route,$post);ck($r['bankError']!==''&&(int)$db->query('SELECT COUNT(*) FROM member_bank_grants')->fetchColumn()===0,'local synthetic mode cannot bypass real ProcessWire factory');ck($r['bankDraft']===$data,'validated current POST draft retained only in request');
 $bad=$post;$bad['data']['iban']='DE00INVALID';$r=$render($route,$bad);ck(isset($r['bankFieldErrors']['iban'])&&$r['bankDraft']['holder']===$data['holder']&&!isset($_POST['password']),'invalid IBAN keeps other request fields and never password');$html=$r['html'];ck(str_contains($html,'aria-invalid="true"')&&str_contains($html,'bank-error-iban')&&str_contains($html,'autofocus'),'field error is accessible and focused');
 $vault=new MemberBankVault($db,'member',$key);$challenge=str_repeat('a',32);$expires=time()+200;$envelope=$vault->sealPending($contact,'save',0,$data,hash('sha256',session_id()),$challenge,$expires);$_SESSION['member_bank_pending_v1']=['contact'=>$contact,'action'=>'save','version'=>0,'challenge'=>$challenge,'expires'=>$expires,'envelope'=>$envelope];
 $r=$render($route);ck($r['bankPending']['challenge']===$challenge&&$r['bankDraft']===[],'OTP GET exposes no plaintext draft');ck(!str_contains(serialize($_SESSION),$data['iban'])&&!str_contains(serialize($_SESSION),$data['holder']),'pending session has no plaintext bank fields');
 $_SESSION['member_bank_pending_v1']['expires']=time()-1;$r=$render($route);ck($r['bankPending']===[]&&!isset($_SESSION['member_bank_pending_v1']),'expired pending cleared');
 // Two independent updates make an older edit form stale. The error form must retain its old version.
 for($version=0;$version<2;$version++){$token=bin2hex(random_bytes(32));$db->prepare('INSERT INTO member_bank_grants VALUES(?,?,?,?,?,?,?,?,?,NULL)')->execute([hash('sha256',$token),'a','member',$contact,'save',$version,MemberBankVault::payloadHash('save',$data),hash('sha256',session_id()),time()+60]);$vault->save($contact,$version,$data,$token,hash('sha256',session_id()));}
 $stale=$post;$stale['version']='1';$stale['data']['holder']='Synthetic stale edit';$before=$db->query('SELECT * FROM member_bank_records')->fetchAll();
 $r=$render($route,$stale);ck(str_contains($r['bankError'],'inzwischen geändert')&&$r['bankFormVersion']===1&&$r['bankSummary']['version']===2&&$r['bankDraft']['holder']==='Synthetic stale edit','stale update preserves submitted version and draft');
 $xp=$saveForm($r['html']);
 ck($r['bankStale'] && $xp->evaluate('string('.$savePath.'/input[@name="version"]/@value)')==='1'
    && $xp->evaluate('string('.$savePath.'/input[@name="member_bank_contact"]/@value)')===$contact
    && $xp->query($savePath.'/button[@disabled]')->length===1,
    'stale form retains the old version and original member and disables saving');
 $r=$render($route,$stale);ck(str_contains($r['bankError'],'inzwischen geändert')&&$db->query('SELECT * FROM member_bank_records')->fetchAll()===$before,'repeating stale save cannot overwrite newer bank data');
 $nonMember=$registry->saveContact(null,0,'person','Synthetic nonmember','','');$db->exec("INSERT INTO actors(id,club_id,role,is_superuser) VALUES('super','a','member',1)");$_SESSION['actor']='super';
 $expectChooser($render($route),[$contact,$other],'administrator without a contact must choose a member');
 $db->prepare('UPDATE actors SET contact_id=? WHERE id=?')->execute([$nonMember,'super']);
 $expectChooser($render($route),[$contact,$other],'administrator linked to a nonmember must choose a member');
 $r=$render($route+['person'=>$nonMember]);ck($r['bankSummary']===[]&&$r['bankError']!=='','explicit ineligible target is denied rather than silently selecting someone else');
 $db->prepare("UPDATE memberships SET status='ehemalig',ends_on='2025-12-31' WHERE contact_id=?")->execute([$other]);$db->prepare('UPDATE actors SET contact_id=? WHERE id=?')->execute([$other,'super']);
 $expectChooser($render($route),[$contact],'even a sole eligible member requires explicit selection');
 $r=$render($route+['person'=>$other]);ck($r['bankSummary']===[]&&$r['bankError']!=='','explicit former member is still denied');
 $r=$render($route+['person'=>$contact]);ck($r['bankSummary']['version']===2&&$r['bankDraft']===[]&&!$r['bankOwn']
    && $r['bankContact']===$contact && !str_contains($r['html'],$data['iban'])
    && $saveForm($r['html'])->evaluate('string('.$savePath.'/input[@name="member_bank_contact"]/@value)')===$contact,
    'explicit selection opens only the chosen masked member and binds its form to that person');
}finally{putenv('VEREIN_MEMBER_BANK_KEY_PATH');unlink($key);rmdir($keyDir);session_destroy();}
echo "$n controller checks passed; no ProcessWire auth or mail invoked\n";
