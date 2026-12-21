<?php declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try{
    if(!$workspaceAllowed||$view!=='settings'||($_GET['section']??null)!=='bank'||($_GET['tab']??'')!==''||
       ($_SERVER['REQUEST_METHOD']??'')!=='POST'||empty($_SESSION['csrf'])||!hash_equals($_SESSION['csrf'],input($_POST,'csrf')))
        throw new DomainException('Bankeinstellungen erneut öffnen.');
    $json=$_POST['statement']??null;
    if(!is_string($json)||strlen($json)>1000000||!is_array($payload=json_decode($json,true,6)))throw new DomainException('Kleineren Auszugszeitraum wählen.');
    $commit=input($_POST,'action')==='statement-commit';
    $key=hash('sha256',$_SESSION['actor']."\0".$json);
    $prior=$_SESSION['statement_review']??[];
    unset($_SESSION['statement_review']);
    if($commit&&(($prior['expires']??0)<time()||($prior['key']??'')!==$key||input($_POST,'confirmed')!=='yes'||
        !hash_equals($prior['token']??'',input($_POST,'review'))))throw new DomainException('Vorschau abgelaufen oder geändert. Bitte nochmals prüfen.');
    $result=$finance->extendStatementHistory($payload,$commit);
    if(!$commit){
        $result['token']=bin2hex(random_bytes(16));
        $_SESSION['statement_review']=['expires'=>time()+600,'key'=>$key,'token'=>$result['token']];
    }
    echo json_encode($result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    http_response_code(422);
    echo json_encode(['error'=>$e instanceof DomainException?$e->getMessage():'Übernahme nicht bestätigt. Bitte Kontostand prüfen und Vorschau neu starten.']);
}
exit;
