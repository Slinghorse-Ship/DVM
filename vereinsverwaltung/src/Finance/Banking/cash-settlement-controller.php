<?php declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try{
    if(!$workspaceAllowed||$view!=='finance'||($_GET['tab']??null)!=='bank'||($_SERVER['REQUEST_METHOD']??'')!=='POST'||
       empty($_SESSION['csrf'])||!hash_equals($_SESSION['csrf'],input($_POST,'csrf'))||input($_POST,'confirmed')!=='yes')
        throw new DomainException('Bitte Abrechnung erneut öffnen und bestätigen.');
    $json=$_POST['settlement']??null;
    if(!is_string($json)||strlen($json)>150000||!is_array($payload=json_decode($json,true,6)))throw new DomainException('Bitte die Angaben prüfen.');
    echo json_encode($finance->settleCash($payload,input($_POST,'request_key')),JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    http_response_code(422);
    echo json_encode(['error'=>$e instanceof DomainException?$e->getMessage():'Abrechnung nicht bestätigt. Bitte zuerst das Kassenbuch prüfen.']);
}
exit;
