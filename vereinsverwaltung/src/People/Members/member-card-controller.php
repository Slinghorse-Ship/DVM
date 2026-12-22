<?php declare(strict_types=1);
/** Existing authenticated manager only. Private assets and commands keep their original profile frame. */
$memberCardHandled=false;$memberCardContext=null;$memberCardPrivate=null;$memberCardHistory=['rows'=>[],'page'=>1,'pages'=>1,'total'=>0];$memberCardAvailability=[];$memberCardWalletState=null;$memberCardError='';$memberCardContact='';$memberCardDraft=$_POST;$memberCardMayConfigure=false;
$memberCardRoute=$view==='portal'&&input($_GET,'tab')==='card';$memberWalletRoute=$view==='settings'&&input($_GET,'tab')==='member-cards';$memberCardAction=is_string($_POST['action']??null)?$_POST['action']:'';$memberCardRelated=str_starts_with($memberCardAction,'member-card-');
if(!$memberCardRoute&&!$memberWalletRoute&&!$memberCardRelated)return;
ini_set('zend.exception_ignore_args','1');header('Cache-Control: no-store, private, max-age=0');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
$memberCardPost=($_SERVER['REQUEST_METHOD']??'GET')==='POST';if($memberCardPost)$memberCardHandled=true;
$memberCardMessages=isset($nativeAccess)?(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->messages():\Kulturhus\Native\Language\MemberCardMessages::messages('de');$memberCardLocale=isset($nativeAccess)?(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->locale():'de';$memberCardText=static fn(string$s):string=>\Kulturhus\Native\Language\MemberCardMessages::text($s,$memberCardMessages);$memberCardRedirect=null;
$_SESSION['member_card_locale']=$memberCardLocale;
try{
 if(!$workspaceAllowed||(!$memberCardRoute&&!$memberWalletRoute))throw new DomainException('Zugang zum Mitgliederausweis nicht verfügbar.',403);
 if(!\Kulturhus\Verein\Database::tableExists($db,'member_card_heads'))throw new DomainException('Mitgliederausweis derzeit nicht verfügbar.',503);
 $memberCardGuard=null;
 if($nativeManagerEnabled??false){
  if(!$memberCardPost && ($finishPageRead??null)!==null && isset($nativeBridge)){
   // The manager already holds a shared lock on this verified session and its binding.
   $memberCardGuard=static function()use($nativeBridge):void{
    if($nativeBridge->managerActor()!==($_SESSION['actor']??null))throw new DomainException('Zugang zum Mitgliederausweis nicht verfügbar.',403);
   };
  }else{
   $memberCardAuth=\Kulturhus\Native\Auth\Runtime::service($db);
   $memberCardToken=is_string($_SESSION['auth_token']??null)?$_SESSION['auth_token']:'';
   $memberCardGuard=static fn()=>\Kulturhus\Native\Integration\MemberBankAuthentication::identity($db,(string)$_SESSION['actor'],$memberCardAuth,$memberCardToken);
  }
 }
 $memberCardBox=null;try{$memberCardBox=\Kulturhus\Native\Shared\SecretBox::fromFile(getenv('KH_NATIVE_PRIVATE_KEY_FILE')?:dirname(__DIR__,4).'/.local/native-cms-integration/private.key');}catch(DomainException){/* No implicit key creation. */}
 $memberCards=new \Kulturhus\Verein\MemberCards($db,(string)$_SESSION['actor'],$memberCardBox,null,$memberCardGuard);$memberCardWallet=new \Kulturhus\Verein\MemberCardWallet($db,(string)$_SESSION['actor'],$memberCardBox,null,null,$memberCardGuard);
 if($memberCardPost&&(empty($_SESSION['csrf'])||!is_string($_POST['csrf']??null)||!hash_equals((string)$_SESSION['csrf'],$_POST['csrf'])))throw new DomainException('Formular abgelaufen. Bitte neu laden.',403);
 if($memberWalletRoute){
  \Kulturhus\Verein\Web\MemberCardWalletForm::frame($_GET,$memberCardPost?$_POST:[]);$memberCardWalletState=$memberCardWallet->state();
  if($memberCardPost){\Kulturhus\Verein\Web\MemberCardWalletForm::act($memberCardWallet,$_GET,$_POST,$_FILES);$_SESSION['notice']=$memberCardText(match($memberCardAction){'member-card-wallet-probe'=>'Google-Zugang geprüft.','member-card-wallet-remove'=>'Wallet-Zugang entfernt.','member-card-wallet-toggle'=>'Wallet-Zugang geändert.',default=>'Einrichtung gespeichert.'});$memberCardRedirect=['view'=>'settings','tab'=>'member-cards'];}
 }else{
  $memberCardActor=\Kulturhus\Verein\Permissions::actor($db,(string)$_SESSION['actor']);$memberCardContact=array_key_exists('person',$_GET)?\Kulturhus\Verein\Web\MemberCardForm::text($_GET['person'],128):(string)($memberCardActor['contact_id']??'');$memberCardMayConfigure=!empty($memberCardActor['is_superuser'])&&$memberCardActor['role']!=='editor';
  if($memberCardContact==='')throw new DomainException('Diesem Zugang ist kein eigenes Mitgliederprofil zugeordnet.',404);
  if(array_key_exists('card_asset',$_GET)){
   if(($_GET['view']??null)!=='portal'||($_GET['tab']??null)!=='card'||array_diff(array_keys($_GET),['view','tab','person','card_asset','card_id'])!==[]||$memberCardPost||!is_string($_GET['card_asset'])||!in_array($_GET['card_asset'],['qr','print','apple','google'],true))throw new DomainException('Ausweisangaben erneut prüfen.',422);
   $memberCardId=\Kulturhus\Verein\Web\MemberCardForm::id($_GET['card_id']??null);$memberCardPrivate=$memberCards->card($memberCardContact,$memberCardId);$asset=$_GET['card_asset'];$method=$_SERVER['REQUEST_METHOD']??'GET';if(!in_array($method,['GET','HEAD'],true)||$method==='HEAD'&&in_array($asset,['apple','google'],true)){http_response_code(405);header('Allow: GET');exit;}
   if($asset==='qr'){$bytes=\Kulturhus\Native\Shared\Qr::png($memberCardPrivate['verify_url']);header('Content-Type: image/png');header('Content-Length: '.strlen($bytes));if($method!=='HEAD')echo$bytes;exit;}
   if($asset==='apple'){$bytes=$memberCardWallet->applePass($memberCardContact,$memberCardId,$memberCardLocale);header('Content-Type: application/vnd.apple.pkpass');header('Content-Disposition: attachment; filename="mitgliederausweis.pkpass"');header('Content-Length: '.strlen($bytes));echo$bytes;exit;}
   if($asset==='google'){header('Location: '.$memberCardWallet->googleSaveUrl($memberCardContact,$memberCardId,$memberCardLocale),true,303);exit;}
   $page=new \Kulturhus\Verein\Web\MemberCardPage((string)$_SESSION['csrf'],$memberCardMessages,$memberCardLocale);header('Content-Type: text/html; charset=utf-8');if($method!=='HEAD')echo'<!doctype html><html lang="'.e($memberCardLocale).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>'.e($memberCardText('Mitgliederausweis')).'</title><link rel="stylesheet" href="member-cards.css"><script defer src="member-cards.js"></script></head><body><main class="member-card-printsheet"><div class="member-card-print-tools"><button type="button" data-member-card-print>'.e($memberCardText('Drucken')).'</button><noscript><p>'.e($memberCardText('Ohne JavaScript über das Browsermenü drucken.')).'</p></noscript></div>'.$page->card($memberCardPrivate,\Kulturhus\Verein\Web\MemberCardPage::url($memberCardContact,['card_asset'=>'qr','card_id'=>$memberCardId])).'</main></body></html>';exit;
  }
  \Kulturhus\Verein\Web\MemberCardForm::frame($_GET,$memberCardContact,$memberCardPost?$_POST:[]);
  if($memberCardPost){$outcome=\Kulturhus\Verein\Web\MemberCardForm::act($memberCards,$memberCardContact,$_GET,$_POST);if(isset($outcome['draft'])){$memberCardDraft=$outcome['draft'];$notice=$memberCardText('Angaben geprüft. Es wurde kein Ausweis gespeichert.');}else{$_SESSION['notice']=$memberCardText(!empty($outcome['reused'])?'Der ursprüngliche Ausweisvorgang ist bereits gespeichert. Prüfe unten den aktuellen Ausweis.':($memberCardAction==='member-card-revoke'?'Ausweis gesperrt.':'Ausweis gespeichert.'));$memberCardRedirect=['view'=>'portal','tab'=>'card','person'=>$memberCardContact];}}
  if($memberCardRedirect===null)\Kulturhus\Verein\MemberCardTransactions::run($db,function()use(&$memberCardContext,&$memberCardPrivate,&$memberCardAvailability,&$memberCardHistory,$memberCards,$memberCardWallet,$memberCardContact,$memberCardDraft):void{
   $memberCardContext=\Kulturhus\Verein\Web\MemberCardForm::prepare($memberCards,$memberCardContact,$memberCardDraft);$s=$memberCardContext['state'];if($s['source']&&$s['head']&&empty($s['head']['revoked']))try{$memberCardPrivate=$memberCards->card($memberCardContact,$s['head']['card_id']);}catch(DomainException $e){if(in_array($e->getCode(),[403,503],true))throw$e;$memberCardContext['state']['notice']=$e->getMessage();}
   $memberCardAvailability=$memberCardWallet->availability($memberCardContact);$memberCardHistory=$memberCards->history($memberCardContact,\Kulturhus\Verein\Web\MemberCardForm::number($_GET['card_page']??'1',1));
  });
 }
}catch(Throwable $failure){
 if(http_response_code()<400)http_response_code($failure instanceof DomainException&&in_array($failure->getCode(),[403,404,409,422,503],true)?$failure->getCode():($failure instanceof DomainException?422:503));$memberCardError=$failure instanceof DomainException?$failure->getMessage():($memberWalletRoute?'Einrichtung derzeit nicht verfügbar.':'Mitgliederausweis derzeit nicht verfügbar.');$memberCardContext=null;$memberCardPrivate=null;
 if($memberCardRoute&&isset($memberCards)&&$memberCardContact!==''&&in_array(http_response_code(),[409,422],true))try{\Kulturhus\Verein\MemberCardTransactions::run($db,function()use(&$memberCardContext,&$memberCardPrivate,&$memberCardAvailability,&$memberCardHistory,$memberCards,$memberCardWallet,$memberCardContact,$memberCardDraft):void{$memberCardContext=\Kulturhus\Verein\Web\MemberCardForm::prepare($memberCards,$memberCardContact,$memberCardDraft);$s=$memberCardContext['state'];if($s['source']&&$s['head']&&empty($s['head']['revoked']))try{$memberCardPrivate=$memberCards->card($memberCardContact,$s['head']['card_id']);}catch(DomainException $e){if(in_array($e->getCode(),[403,503],true))throw$e;}$memberCardAvailability=$memberCardWallet->availability($memberCardContact);$memberCardHistory=$memberCards->history($memberCardContact);});}catch(Throwable){$memberCardContext=null;$memberCardPrivate=null;}
 if($memberWalletRoute&&isset($memberCardWallet)&&in_array(http_response_code(),[409,422,503],true))try{$memberCardWalletState=$memberCardWallet->state();}catch(Throwable){$memberCardWalletState=null;}
 if(!$memberCardRoute&&!$memberWalletRoute)$error=$memberCardText($memberCardError);
}finally{unset($_POST['apple_password'],$memberCardDraft['apple_password']);}
// A failed card read can leave the same contact locked when the header rechecks
// the account. Render the CSRF-checked recovery form without a second lock wait.
if ($memberCardRoute && http_response_code()===503 && isset($failure)) {
    for ($cause=$failure;$cause instanceof Throwable;$cause=$cause->getPrevious()) {
        if ($cause instanceof PDOException && in_array((int)($cause->errorInfo[1]??0),[1205,1213,3572],true)) {
            \Kulturhus\Verein\Web\MemberCardUnavailablePage::serve($_GET,$_POST,$_SESSION);
            exit;
        }
    }
}
if($memberCardRedirect!==null)redirectTo($memberCardRedirect);
