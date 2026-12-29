<?php declare(strict_types=1);
require __DIR__.'/native-document-interface.php';
use Kulturhus\Verein\{Numbering,Settings,SettingsSchema};
use Kulturhus\Native\TestSupport;
use Kulturhus\Verein\Settings\{GeneralRequests,NumberingInput,NumberingRules};
$nnSettings=new Settings($db,'own-list-admin');$nnData=SettingsSchema::defaults('numbers');$nnSettings->save('numbers',$nnData,0);$nnConfig=TestSupport::config();
$readerBefore=ownOriginalDatabaseHash($db,$tables);
$readerStatus=null;
try{(new Settings($db,'own-list-reader'))->save('numbers',$nnData,1);}
catch(DomainException $failure){$readerStatus=$failure->getCode();}
$check($readerStatus===403&&ownOriginalDatabaseHash($db,$tables)===$readerBefore,'current valid numbering settings cannot be saved by a finance reader and preserve all rows');
$nnCaller=new PDO('mysql:host=127.0.0.1;port=13371;dbname='.$nnConfig['database'].';charset=utf8mb4',$nnConfig['username'],$nnConfig['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
// A missing rule and its standard display number must both be current locking reads.
(static function(PDO $db,PDO $other,callable $check,array $rules):void{
    $club='own-receipt-probe';
    $db->exec("INSERT INTO clubs VALUES('own-receipt-probe','Receipt probe')");
    $allocate=static fn(string $id,int $number)=>Numbering::allocate($db,$club,'invoice','2026-01-01',$id,$number);
    $count=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $db->beginTransaction();
    try{
        $db->exec("INSERT INTO assigned_numbers VALUES('foreign-list-club','receipt','KH-123456','foreign-probe')");
        $before=$count();
        $value=$allocate('initial',123456);
        $check($value==='KH-123456'&&$count()-$before===1,'one fresh rule and reservation read for a six-digit standard number scoped to the club');
        $duplicate=false;
        try{Numbering::allocate($db,$club,'expense','2026-01-01','duplicate',123456);}
        catch(DomainException $e){$duplicate=str_contains($e->getMessage(),'bereits vergeben');}
        $check($duplicate,'invoice and expense retain the same protected receipt namespace');
    }finally{$db->rollBack();}
    $db->beginTransaction();
    try{$check($allocate('retry',123456)==='KH-123456','rolled-back number can be reserved again');}
    finally{$db->rollBack();}

    $other->beginTransaction();
    try{
        $other->exec("INSERT INTO assigned_numbers VALUES('own-receipt-probe','receipt','KH-00072','busy')");
        $db->beginTransaction();
        $busy=false;
        try{$allocate('would-wait',72);}
        catch(PDOException $e){if(($e->errorInfo[1]??null)!==3572)throw $e;$busy=true;}
        $check($busy,'uncommitted receipt reservation remains a NOWAIT conflict');
    }finally{if($db->inTransaction())$db->rollBack();$other->rollBack();}

    $rules['invoice']['prefix']='PROBE-';
    $rules['invoice']['next']=97;
    $insert=$other->prepare("INSERT INTO club_settings(club_id,section,payload,version,updated_at) VALUES(?,'numbers',?,1,'2026-01-01')");
    $other->beginTransaction();
    try{
        $insert->execute([$club,json_encode($rules,JSON_THROW_ON_ERROR)]);
        $db->beginTransaction();$busy=false;
        try{$allocate('blocked',73);}catch(DomainException $e){if($e->getCode()!==503)throw $e;$busy=true;}
        $check($busy,'uncommitted numbering rule retains the busy settings error');
    }finally{if($db->inTransaction())$db->rollBack();$other->rollBack();}

    $db->beginTransaction();
    try{
        $db->query("SELECT * FROM club_settings WHERE club_id='own-receipt-probe'")->fetchAll();
        $insert->execute([$club,json_encode($rules,JSON_THROW_ON_ERROR)]);
        $other->beginTransaction();
        $other->exec("INSERT INTO assigned_numbers VALUES('own-receipt-probe','receipt','KH-00073','irrelevant')");
        foreach([97,98] as $counter){
            $expected=Numbering::format($rules['invoice'],$counter,'2026-01-01');
            $check($allocate('rule-'.$counter,73)===$expected,'current custom rule ignores locked unused standard number at '.$counter);
        }
    }finally{if($other->inTransaction())$other->rollBack();$db->rollBack();}
    $check(!(int)$db->query("SELECT COUNT(*) FROM assigned_numbers WHERE club_id='own-receipt-probe'")->fetchColumn()
        &&!(int)$db->query("SELECT COUNT(*) FROM number_counters WHERE club_id='own-receipt-probe'")->fetchColumn(),
        'late rollback leaves neither reservations nor a custom sequence');
})($db,$nnCaller,$check,$nnData);
$nnCaller->beginTransaction();$nnCaller->query('SELECT * FROM club_settings')->fetchAll();$nnCaller->query('SELECT * FROM number_counters')->fetchAll();
$db->beginTransaction();$nnAssigned=Numbering::allocate($db,'own-list-club','invoice','2026-10-20','own-first-number-original');$db->commit();$nnCurrent=$nnSettings->section('numbers');$nnEarlier=(new Settings($nnCaller,'own-list-admin'))->section('numbers');
$check($nnCurrent['data']['invoice']['next']===2&&$nnEarlier['data']['invoice']['next']===2,'current numbering settings read the actually committed next counter behind an earlier caller snapshot');
$nnRejected=false;try{(new Settings($nnCaller,'own-list-admin'))->save('numbers',$nnData,1);}catch(DomainException){$nnRejected=true;}
$check($nnRejected&&$nnCaller->inTransaction(),'an earlier desired next number below the currently committed counter is rejected before a new rule or revision is saved');$nnCaller->rollBack();
$check($db->query("SELECT value FROM assigned_numbers WHERE object_id='own-first-number-original'")->fetchColumn()===$nnAssigned&&$nnSettings->section('numbers')['data']['invoice']['next']===2,'actual previously assigned number and committed current counter remain unchanged by the rolled-back before probe');
$nnRequests=new GeneralRequests($db,'own-list-admin');$nnState=$nnSettings->section('numbers');$nnInput=['version'=>(string)$nnState['version'],'data'=>$nnState['data'],'date'=>'2026-10-20'];$nnInput['data']['invoice']['prefix']=str_repeat('ä',30);$nnInput['data']['invoice']['suffix']=str_repeat('ß',20);$nnInput['data']['member']['prefix']='0';$nnBefore=ownOriginalDatabaseHash($db,$tables);$nnPlan=$nnRequests->prepare('numbers',$nnInput);
$check($nnPlan['input']===$nnInput&&$nnPlan['normalized']['invoice']['prefix']===str_repeat('ä',30)&&$nnPlan['normalized']['invoice']['suffix']===str_repeat('ß',20)&&$nnPlan['numbering_context']['examples']['invoice']['number']===Numbering::format($nnPlan['normalized']['invoice'],2,'2026-10-20')&&ownOriginalDatabaseHash($db,$tables)===$nnBefore,'native numbering preview preserves full Unicode prefix suffix literal zero explicit date and exact examples without reserving or changing any number');
$nnKey=bin2hex(random_bytes(16));$nnCounterRows=$db->query('SELECT * FROM number_counters ORDER BY club_id,kind')->fetchAll();$nnAssignedRows=$db->query('SELECT * FROM assigned_numbers ORDER BY club_id,namespace,value')->fetchAll();$nnReceipt=$nnRequests->accept('numbers',$nnInput,$nnKey,$nnPlan['hash'],true);
$check($nnReceipt['result']['version']===2&&$nnReceipt['result']['data']===NumberingRules::normalize($nnInput['data'])&&$nnRequests->receipt('numbers',$nnKey)===$nnReceipt&&$nnReceipt['sha256']===hash('sha256',$nnReceipt['original_json']),'first accepted numbering settings bind original full input date current review actual stored rules and byte-identical private confirmation');
$check($db->query('SELECT * FROM number_counters ORDER BY club_id,kind')->fetchAll()===$nnCounterRows&&$db->query('SELECT * FROM assigned_numbers ORDER BY club_id,namespace,value')->fetchAll()===$nnAssignedRows,'accepting numbering rules allocates no number increments no counter and preserves every earlier assigned original');
$nnBefore=ownOriginalDatabaseHash($db,$tables);$check($nnRequests->accept('numbers',$nnInput,$nnKey,$nnPlan['hash'],true)===$nnReceipt&&ownOriginalDatabaseHash($db,$tables)===$nnBefore,'same accepted numbering key returns its exact first original without another settings revision or counter change');
$nnDeny=static function(callable $operation,int $code,string $label)use($check,$db,$tables):void{$before=ownOriginalDatabaseHash($db,$tables);try{$operation();throw new RuntimeException('Numbering rejection expected.');}catch(DomainException $failure){$check($failure->getCode()===$code&&ownOriginalDatabaseHash($db,$tables)===$before,$label);}};
foreach([['date'=>'2026-02-30'],['date'=>''],['version'=>'01'],['version'=>true]]as$bad){$input=array_replace($nnInput,$bad);$nnDeny(fn()=>$nnRequests->prepare('numbers',$input),422,'an invalid whole numbering date or version is rejected without fallback or reservation');}
foreach([['prefix'=>str_repeat('ä',31)],['suffix'=>str_repeat('🙂',21)],['width'=>'1x'],['next'=>'0'],['next'=>1000000000],['date'=>'other'],['prefix'=>'<script>']]as$bad){$input=$nnInput;$input['data']['invoice']=array_replace($input['data']['invoice'],$bad);$nnDeny(fn()=>$nnRequests->prepare('numbers',$input),422,'complete invalid numbering fields are rejected before numeric casts shortening substitution or a canonical write');}
$nnDeny(fn()=>$nnRequests->accept('numbers',$nnInput,bin2hex(random_bytes(16)),$nnPlan['hash'],false),422,'numbering settings require their separate explicit approval');
$nnDeny(fn()=>(new GeneralRequests($db,'own-list-reader'))->prepare('numbers',$nnInput),403,'finance readers cannot prepare numbering changes');
$nnDeny(fn()=>(new GeneralRequests($db,'own-list-foreign'))->receipt('numbers',$nnKey),404,'another club cannot retrieve a known private numbering confirmation');
$db->exec("INSERT INTO actors(id,club_id,role,is_superuser)VALUES('own-numbering-finance','own-list-club','treasurer',0),('own-numbering-settings','own-list-club','members',0)");$nnFresh=$nnSettings->section('numbers');$nnFreshInput=['version'=>(string)$nnFresh['version'],'data'=>$nnFresh['data'],'date'=>'2026-10-20'];
$check((new GeneralRequests($db,'own-numbering-finance'))->prepare('numbers',$nnFreshInput)['current']['version']===2,'current finance write permission permits numbering review without general club-settings permission');
$nnDeny(fn()=>(new GeneralRequests($db,'own-numbering-settings'))->prepare('numbers',$nnFreshInput),403,'general settings permission does not substitute for the separate current finance permission');
$nnDeny(fn()=>(new GeneralRequests($db,'own-numbering-finance'))->receipt('numbers',$nnKey),404,'another finance administrator cannot retrieve this account’s private numbering original');
$nnOldPlan=$nnRequests->prepare('numbers',$nnFreshInput);$db->beginTransaction();$nnSecondNumber=Numbering::allocate($db,'own-list-club','invoice','2026-10-20','own-second-number-original');$db->commit();
$nnDeny(fn()=>$nnRequests->accept('numbers',$nnFreshInput,bin2hex(random_bytes(16)),$nnOldPlan['hash'],true),409,'a real intervening assigned number invalidates an earlier numbering review even when the settings version has not changed');
$nnCurrent=$nnSettings->section('numbers');$nnHigher=['version'=>(string)$nnCurrent['version'],'data'=>$nnCurrent['data'],'date'=>'2026-10-20'];$nnHigher['data']['invoice']['next']=100;$nnHigherPlan=$nnRequests->prepare('numbers',$nnHigher);$db->beginTransaction();Numbering::allocate($db,'own-list-club','invoice','2026-10-20','own-third-number-original');$db->commit();
$nnDeny(fn()=>$nnRequests->accept('numbers',$nnHigher,bin2hex(random_bytes(16)),$nnHigherPlan['hash'],true),409,'even a valid higher desired counter requires deliberate re-review after actual intervening allocation');
$nnHigherPlan=$nnRequests->prepare('numbers',$nnHigher);$nnHigherReceipt=$nnRequests->accept('numbers',$nnHigher,bin2hex(random_bytes(16)),$nnHigherPlan['hash'],true);$check($nnHigherReceipt['result']['data']['invoice']['next']===100&&$nnRequests->receipt('numbers',$nnKey)===$nnReceipt&&$db->query("SELECT value FROM assigned_numbers WHERE object_id='own-second-number-original'")->fetchColumn()===$nnSecondNumber,'deliberately accepted higher numbering rules preserve every earlier assigned number and the first complete original confirmation');
require __DIR__.'/support/numbering-original-processes.php';
if(getenv('DVM_NUMBERING_BROWSER')==='1')require __DIR__.'/support/numbering-browser-fixture.php';
echo json_encode(['suite'=>'native-numbering-interface','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
