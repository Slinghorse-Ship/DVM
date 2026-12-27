<?php declare(strict_types=1);
require __DIR__.'/native-document-interface.php';
use Kulturhus\Verein\{Settings,Registry,Finance,AssignmentPrices,CatalogBilling,CatalogPricing};
use Kulturhus\Verein\Settings\{BillingInput,BillingRepository,BillingRequests,CatalogRequests,AssignmentRequests,PersonalPriceRequests,GeneralRequests};

$bs=new Settings($db,'own-list-admin');$br=new Registry($db,'own-list-admin');$bf=new Finance($db,'own-list-admin');$bq=new BillingRequests($db,'own-list-admin');$bp=new BillingRepository($db,'own-list-admin');$bc=new CatalogRequests($db,'own-list-admin');$ba=new AssignmentRequests($db,'own-list-admin');$bprice=new PersonalPriceRequests($db,'own-list-admin');
$catalogInput=['id'=>'','kind'=>'service','version'=>'0','data'=>array_replace(Settings::catalogDefaults('service'),['name'=>str_repeat('ä',160),'description'=>str_repeat('🙂',2000),'amount'=>'29.00','interval'=>'month','sphere'=>'3','tax_account'=>'40000','tags'=>'0'])];$catalogPlan=$bc->prepare($catalogInput);$catalogOriginal=$bc->accept($catalogInput,bin2hex(random_bytes(16)),$catalogPlan['hash'],true);$catalogId=$catalogOriginal['result']['id'];$billingIds=[];$billingPeople=[];$assignmentOriginals=[];
for($i=0;$i<8;$i++){$person=$br->saveContact(null,0,'person','Own complete billing source '.str_pad((string)$i,2,'0',STR_PAD_LEFT),'billing-'.$i.'@example.invalid','Own original billing address',['birthday'=>'2000-01-01']);$raw=['operation'=>'create','tab'=>'services','id'=>'','version'=>'0','data'=>['catalog_id'=>$catalogId,'contact_id'=>$person,'start'=>'2020-01-01','end'=>'']];$plan=$ba->prepare($raw);$original=$ba->accept($raw,bin2hex(random_bytes(16)),$plan['hash'],true);$billingIds[]=$original['result']['id'];$billingPeople[]=$person;$assignmentOriginals[]=$original;}
$priceInput=['tab'=>'services','id'=>$billingIds[0],'version'=>'0','data'=>['mode'=>'fixed','value'=>'31,00']];$pricePlan=$bprice->prepare($priceInput);$priceOriginal=$bprice->accept($priceInput,bin2hex(random_bytes(16)),$pricePlan['hash'],true);
// The one mutable receipt counter is checked against every newly issued number.
function billingOriginals(PDO $db,array $tables,callable $filter):string{
    return ownOriginalDatabaseHash($db,$tables,static function(string $table)use($filter):array{
        [$where,$args]=$filter($table);
        if($table==='number_counters'){
            $where.=' AND NOT(club_id=? AND kind=?)';
            array_push($args,'own-list-club','entry');
        }
        return [$where,$args];
    });
}
function billingNext(PDO $db):int{
    return (int)$db->query("SELECT next_number FROM number_counters WHERE club_id='own-list-club' AND kind='entry'")->fetchColumn();
}
function billingNumbers(PDO $db,int $first,int $count):bool{
    $q=$db->prepare("SELECT number FROM finance_entries WHERE club_id='own-list-club' AND number>=? ORDER BY number");
    $q->execute([$first]);
    return $first>0&&billingNext($db)===$first+$count
        &&array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))===range($first,$first+$count-1);
}
$initialNumber=billingNext($db);
$input=['tab'=>'services','assignments'=>array_slice($billingIds,0,6),'data'=>['date'=>'2026-10-20','due'=>'2026-11-20','mode'=>'full','price_day'=>'']];$oldMax=(int)$db->query("SELECT COALESCE(MAX(number),0) FROM finance_entries WHERE club_id='own-list-club'")->fetchColumn();$oldRaw=[];foreach($tables as$table)$oldRaw[$table]=$db->query('SELECT * FROM '.$table)->fetchAll();$primary=[];foreach($db->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND CONSTRAINT_NAME='PRIMARY' ORDER BY TABLE_NAME,ORDINAL_POSITION")->fetchAll()as$pk)$primary[$pk['TABLE_NAME']][]=$pk['COLUMN_NAME'];
$oldBillingFilter=static function(string $table)use($oldRaw,$primary,$billingIds):array{if(!$oldRaw[$table])return[' WHERE 0=1',[]];$cols=$primary[$table]??[];if(!$cols)throw new RuntimeException('Actual old billing primary keys required.');$args=[];foreach($oldRaw[$table]as$row)foreach($cols as$col)$args[]=$row[$col];$where=' WHERE ('.implode(',',$cols).') IN ('.implode(',',array_fill(0,count($oldRaw[$table]),'('.implode(',',array_fill(0,count($cols),'?')).')')).')';if($table==='native_assignment_prices'){$where.=' AND NOT(club_id=? AND assignment_id=?)';array_push($args,'own-list-club',$billingIds[0]);}return[$where,$args];};$oldBillingHash=billingOriginals($db,$tables,$oldBillingFilter);
$before=ownOriginalDatabaseHash($db,$tables);$plan=$bq->prepare($input);
$check($plan['input']===$input&&count($plan['quotes'])===6&&$plan['quotes'][0]['amount_cents']===3100&&$plan['sources'][0]['catalog']['data']['name']===str_repeat('ä',160)&&$plan['sources'][0]['catalog']['data']['description']===str_repeat('🙂',2000)&&$plan['sources'][0]['personal_price']['version']===1&&$plan['sources'][0]['tax_account']['code']==='40000'&&ownOriginalDatabaseHash($db,$tables)===$before,'complete six-assignment billing preview retains full raw dates selected order Unicode source selected tax account and actual personal price without consuming a number or creating any business row');
$denyBilling=static function(callable $operation,int $code,string $label)use($db,$tables,$check):void{$before=ownOriginalDatabaseHash($db,$tables);$denied=false;try{$operation();}catch(DomainException $failure){$denied=$failure->getCode()===$code;}$check($denied&&ownOriginalDatabaseHash($db,$tables)===$before,$label);};
$denyBilling(fn()=>$bq->accept($input,bin2hex(random_bytes(16)),$plan['hash'],false),422,'local financial billing requires a separate explicit confirmation without consuming a number');
foreach([['assignments'=>[]],['assignments'=>[$billingIds[0],$billingIds[0]]],['assignments'=>array_slice($billingIds,0,7)],['assignments'=>[$billingIds[0].'x']],['extra'=>'0']]as$bad)$denyBilling(fn()=>$bq->prepare(array_replace($input,$bad)),422,'a whole invalid missing duplicate over-limit foreign-shaped selection or unknown field substitutes no tariff and creates no financial record');
foreach([['date'=>'2026-02-30'],['date'=>'0'],['due'=>'0'],['due'=>'2026-10-19'],['mode'=>'unknown'],['price_day'=>'2026-02-30']]as$bad){$invalid=$input;$invalid['data']=array_replace($input['data'],$bad);$denyBilling(fn()=>$bq->prepare($invalid),422,'whole invalid financial dates calculation and original zero remain unaccepted without coercion or number consumption');}
$key=bin2hex(random_bytes(16));$first=$bq->accept($input,$key,$plan['hash'],true);$entryIds=array_column(array_column($first['result'],'entry'),'id');$numbers=array_column(array_column($first['result'],'entry'),'number');
$check($first['input']===$input&&count($first['result'])===6&&count(array_unique($entryIds))===6&&$numbers===range($oldMax+1,$oldMax+6)&&$first['sha256']===hash('sha256',$first['original_json'])&&$bq->receipt($key)===$first,'actual accepted six-item batch retains one first private full input and review original bound to six distinct real entries and assigned numbers exact JSON SHA-256 and time');
foreach($first['result']as$i=>$actual)$check((int)$actual['entry']['amount_cents']===($i===0?3100:2900)&&$actual['positions'][0]['account_code']==='40000'&&$actual['positions'][0]['sphere']==='3'&&$actual['charge']['batch_key']===$key&&$actual['charge']['assignment_id']===$billingIds[$i]&&$bp->actual($actual['entry']['id'])===$actual,'every actual first financial position keeps its own reviewed amount consciously selected tax account complete source and independently read canonical entry');
$before=ownOriginalDatabaseHash($db,$tables);$check($bq->accept($input,$key,$plan['hash'],true)===$first&&ownOriginalDatabaseHash($db,$tables)===$before,'same accepted native billing key reads the first full original without another entry position number audit or approval');
$changed=$input;$changed['data']['due']='2026-11-21';$denyBilling(fn()=>$bq->accept($changed,$key,$plan['hash'],true),409,'changed full billing input cannot repurpose an accepted first key or alter its original financial records');
$denyBilling(fn()=>$bq->accept($input,bin2hex(random_bytes(16)),$plan['hash'],true),409,'a second key cannot create another financial batch for periods already deliberately billed');
$denyBilling(fn()=>$bq->history('services',['page'=>'999999']),422,'whole invalid first financial confirmation page selects no substitute page');$denyBilling(fn()=>$bq->history('services',['query'=>str_repeat('🙂',151)]),422,'whole overlong financial confirmation search is neither shortened nor applied to substitute records');
foreach([$bc,$ba,$bprice]as$closed)$denyBilling(fn()=>$closed->receipt($key),404,'other original decoders cannot substitute a financial batch first original');$denyBilling(fn()=>(new BillingRequests($db,'own-list-foreign'))->receipt($key),404,'a foreign club cannot retrieve a known private first financial batch original');
$next=$priceInput;$next['version']='1';$next['data']['value']='39.00';$nextPlan=$bprice->prepare($next);$bprice->accept($next,bin2hex(random_bytes(16)),$nextPlan['hash'],true);$check((new CatalogPricing($db,'own-list-admin'))->quote($billingIds[0],'2026-10-20')['amount_cents']===3900&&$bq->receipt($key)===$first&&$bp->actual($entryIds[0])===$first['result'][0]&&$bc->receipt($catalogOriginal['key'])===$catalogOriginal&&$ba->receipt($assignmentOriginals[0]['key'])===$assignmentOriginals[0]&&$bprice->receipt($priceOriginal['key'])===$priceOriginal,'a later actual personal price does not rewrite any earlier whole financial entry position charge source first billing or earlier tariff assignment and personal-price original');
require __DIR__.'/support/billing-original-failures.php';
// Six initial items, one lost acknowledgement, one intervening charge and 24 past periods.
$check($initialNumber===$oldMax+1&&billingNumbers($db,$initialNumber,32),'all 32 committed receipts advance the sequence exactly once with no rollback gaps');
$check(billingOriginals($db,$tables,$oldBillingFilter)===$oldBillingHash&&$bp->actual($entryIds[0])===$first['result'][0]&&$bq->receipt($key)===$first,'all native financial previews approvals current reads failures and original lookups preserve every complete prior business row outside the separately verified price and entry counter');
require __DIR__.'/support/billing-original-processes.php';
if(getenv('DVM_CATALOG_BILLING_INTERFACE_BROWSER')==='1')require __DIR__.'/support/billing-browser-fixture.php';
echo json_encode(['suite'=>'native-catalog-billing-interface','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
