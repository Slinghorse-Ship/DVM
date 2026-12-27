<?php declare(strict_types=1);
// $db is the existing manager PDO. Authentication never reads a posted actor/role.
try {
    if (($pageBinding??null)!==null) {
        [$nativeBridge,$resolvedActor,$resolvedClub,$nativeAccess,$finishPageRead]=$pageBinding;
    } else {
        $nativeAuth=\Kulturhus\Native\Auth\Runtime::service($db);
        [$nativeBridge,$resolvedActor,$resolvedClub]=\Kulturhus\Native\Integration\ManagerBridge::bindSession($db,$nativeAuth,is_string($_SESSION['auth_token']??null)?$_SESSION['auth_token']:'');
    }
    if($db instanceof \Kulturhus\Verein\MySqlDatabaseConnection)$db->bindManagerClub($resolvedClub);
    if(isset($_SESSION['actor'])&&$_SESSION['actor']!==$resolvedActor){
        $authenticatedToken=$_SESSION['auth_token'];session_regenerate_id(true);
        $_SESSION=['auth_token'=>$authenticatedToken,'csrf'=>bin2hex(random_bytes(32))];unset($authenticatedToken);
    }
    $_SESSION['actor']=$resolvedActor;
    if (!isset($pageBinding)) {
        // Keep directory, administrative and other cross-account requests on
        // the full projection. Unknown parameters also use the full path.
        $memberList = \Kulturhus\Native\Integration\ManagerBridge::catalogueRequest($_GET,$_SERVER['REQUEST_METHOD']??'');
        $personalScreen = match ($_SERVER['REQUEST_METHOD'] ?? '') {
            'GET','HEAD' => $memberList || in_array($_GET, [
                ['view'=>'dashboard'], ['view'=>'appearance'],
                ['view'=>'portal'], ['view'=>'portal','tab'=>'own'], ['view'=>'help'],
            ], true),
            'POST' => $personalCommand,
            default => false,
        };
        // POST, file, endpoint and unknown routes must retain their own live checks.
        $pageRead = in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'],true)
            && ($memberList || in_array($_GET,[['view'=>'help'],['view'=>'portal'],['view'=>'portal','tab'=>'own']],true));
        if ($pageRead) {
            [$nativeAccess,$finishPageRead]=$nativeBridge->personalPage();
        } else {
            $nativeAccess=$personalScreen ? $nativeBridge->personalAccess() : $nativeBridge->access();
            if (\Kulturhus\Native\Integration\ManagerPage::directory($_GET,$_SERVER['REQUEST_METHOD']??'')) {
                $finishPageRead=$nativeBridge->openPageRead();
            }
        }
    }
    $nativeMediaRoot=(string)getenv('KH_NATIVE_MANAGER_MEDIA_ROOT');
    if($nativeMediaRoot===''||!is_dir($nativeMediaRoot))throw new RuntimeException('Privater Medienspeicher fehlt.');
    $videoPreview=($_GET['native_endpoint']??null)==='social-video'
        && in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true);
    if ($personalBadge || $personalSupplierOptions || $videoPreview) {
        // This response never writes flash or draft state. Other tabs may proceed.
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    } else {
        $nativeEmbedded=new \Kulturhus\Native\Integration\EmbeddedManager(new \Kulturhus\Native\Web\Manager($db,$nativeAccess,$nativeMediaRoot,$_SESSION['csrf'],false,true),$nativeAccess);
    }
} catch(DomainException $error) {
    if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'&&($_GET['view']??'')==='portal'&&($_GET['tab']??'')==='signatures'&&is_string($_GET['wf_sign']??null)&&preg_match('/\A[a-f0-9]{32}\z/D',$_GET['wf_sign']))$_SESSION['workflow_login_signature']=$_GET['wf_sign'];
    unset($_SESSION['auth_token'],$_SESSION['actor']);header('Location: /login/',true,303);exit;
}
if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&in_array($_POST['action']??'', ['persona','switch-role','return-to-demo'],true)){
    http_response_code(403);exit('Angemeldete Identitäten können nicht als Testrolle gewechselt werden.');
}
if(isset($_GET['native_endpoint'])){
    // exit skips the outer page cleanup. Release the personal badge snapshot here.
    try{
        \Kulturhus\Native\Integration\Endpoints::serve($db,$nativeAccess,$nativeMediaRoot,$_SESSION['csrf'],$_GET);
    }finally{
        if(($finishPageRead??null)!==null)$finishPageRead();
    }
    exit;
}
