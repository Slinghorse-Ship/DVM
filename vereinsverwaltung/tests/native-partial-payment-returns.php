<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';
require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{Finance,FinanceReports,PartialReturnOriginals,Database};
$db=TestSupport::db();SchemaRegistry::install($db);
$db->exec("INSERT INTO clubs VALUES('own-partial-club','Own actual partial-return audit');INSERT INTO actors(id,club_id,role,is_superuser)VALUES('own-partial-admin','own-partial-club','member',1)");$f=new Finance($db,'own-partial-admin');$key=static fn()=>bin2hex(random_bytes(16));$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$cases=[];
foreach(['partial-original100','two-sources60-40-partial30','two-sources60-40-full100','one-source150-refund-one100']as$kind){
 $account=$f->createAccount('Own '.$kind,'offline','1000','2020-01-01');$entry=$f->createEntry(['kind'=>'income','category'=>'general','amount'=>'100','description'=>'Own actual valid demand100 '.$kind,'document_date'=>'2026-01-01','due_date'=>'2026-01-01'],$key());$sources=[];$allocs=[];
 foreach(str_starts_with($kind,'two-sources')?['60','40']:[$kind==='one-source150-refund-one100'?'150':'100']as$amount){$source=$f->createTransaction(['account'=>$account,'direction'=>'income','amount'=>$amount,'booked_on'=>'2026-01-23','description'=>'Own actual original '.$amount],$key());$f->allocate($source,(int)$f->transactionDetail($source)['version'],$entry,(int)$f->entry($entry)['version'],$amount==='150'?'100':$amount,$key());$sources[]=$source;}
 $other=null;if($kind==='one-source150-refund-one100'){$other=$f->createEntry(['kind'=>'income','category'=>'general','amount'=>'50','description'=>'Own separate valid demand50','document_date'=>'2026-01-01','due_date'=>'2026-01-01'],$key());$f->allocate($sources[0],(int)$f->transactionDetail($sources[0])['version'],$other,(int)$f->entry($other)['version'],'50',$key());}
 $amount=in_array($kind,['two-sources60-40-full100','one-source150-refund-one100'],true)?'100':'30';$counter=$f->createTransaction(['account'=>$account,'direction'=>'expense','amount'=>$amount,'booked_on'=>'2026-01-24','description'=>'Own actual partial or multiple-source refund already recorded'],$key());$before=ownOriginalDatabaseHash($db,$tables);$denials=[];
 foreach($sources as$source){try{$f->paymentReturnReview($source,$counter,'Own actual return; original valid demand stays payable');$denials[]=null;}catch(DomainException$failure){$denials[]=$failure->getMessage();}}
 $cases[]=['case'=>$kind,'source_cents'=>array_map(fn($id)=>(int)$f->transactionDetail($id)['cents'],$sources),'counter_cents'=>(int)$f->transactionDetail($counter)['cents'],'current_paid_cents'=>(int)$f->entry($entry)['allocated_cents'],'desired_paid_after_conscious_return'=>$amount==='100'?0:7000,'other_demand_paid_cents'=>$other?(int)$f->entry($other)['allocated_cents']:null,'whole_return_denials'=>$denials,'every_existing_whole_row_unchanged'=>$before===ownOriginalDatabaseHash($db,$tables)];
}
$checks=0;$assert=static function(bool$ok,string$label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;echo "PASS $label\n";};$denied=static function(callable$run,string$label)use($assert):void{try{$run();}catch(DomainException){$assert(true,$label);return;}throw new RuntimeException('Accepted '.$label);};$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
require __DIR__.'/support/partial-return-upgrade.php';
$checkPartialPage=static function(string $account)use($f,$assert):void{
    $scope=['account'=>$account,'status'=>'partial'];
    $expected=$f->entries($scope);
    $page=$f->entriesPage($scope,1,'document_date','desc',20);
    $assert($page['total']===count($expected) && $page['rows']===array_slice($expected,0,20)
        && $page['totals']===Finance::entryTotals($expected),'partial account catalogue matches all payments after return or revocation');
    $all=['status'=>'partial'];
    $expected=$f->entries($all);
    $page=$f->entriesPage($all,1,'document_date','desc',20);
    $assert($page['total']===count($expected) && $page['rows']===array_slice($expected,0,20)
        && $page['totals']===Finance::entryTotals($expected),'partial totals across accounts follow net payments after return or revocation');
};
foreach($cases as$case){
 $kind=$case['case'];$q=$db->prepare('SELECT id FROM finance_entries WHERE description=?');$q->execute(['Own actual valid demand100 '.$kind]);$entry=$q->fetchColumn();$original=$f->entry($entry);$links=$f->allocations($entry);$source=$f->transactionDetail($links[0]['transaction_id']);$wanted=abs((int)$case['counter_cents']);$q=$db->prepare('SELECT id FROM finance_transactions WHERE account_id=? AND cents=? AND description=?');$q->execute([$source['account_id'],-$wanted,'Own actual partial or multiple-source refund already recorded']);$counter=$q->fetchColumn();$amounts=[];
 if($kind==='two-sources60-40-full100'){foreach($links as$link)$amounts[]=['allocation_id'=>$link['id'],'amount'=>Finance::decimal((int)$link['cents'])];}else{$chosen=$links[0];if($kind==='two-sources60-40-partial30')foreach($links as$link)if((int)$link['cents']===6000)$chosen=$link;$amounts[]=['allocation_id'=>$chosen['id'],'amount'=>Finance::decimal($wanted)];}
 $reporter=new FinanceReports($db,'own-partial-admin');$period=['account'=>$source['account_id'],'from'=>'2026-01-23','to'=>'2026-01-23'];$originalJournal=$reporter->journal($period);$reason="\nOwn actual service return0 ä🙂\r\n";$before=ownOriginalDatabaseHash($db,$tables);$review=$f->partialReturnReview($counter,$amounts,$reason);$assert($review['review']['available']&&$before===ownOriginalDatabaseHash($db,$tables),'actual whole preview of '.$kind.' is pure and uses current original funding');$args=[$counter,(int)$review['review']['counter']['version'],$amounts,$reason,bin2hex(random_bytes(16)),$review['hash'],true];$missing=$args;$missing[6]=false;$denied(fn()=>$f->returnPaymentParts(...$missing),'actual '.$kind.' requires separate demand-remains-valid consent');$assert($before===ownOriginalDatabaseHash($db,$tables),'unconfirmed '.$kind.' preserves every whole original table');
 $money=$db->query('SELECT * FROM finance_transactions ORDER BY id')->fetchAll();$allocations=$db->query('SELECT * FROM finance_allocations ORDER BY id')->fetchAll();$first=$f->returnPaymentParts(...$args);$now=$f->entry($entry);$current=$f->currentEntry($entry);$expected=$wanted===10000?0:7000;$assert(!$first['replayed']&&(int)$now['allocated_cents']===$expected&&(int)$current['allocated_cents']===$expected&&(int)$now['remaining_cents']===10000-$expected,'actual service '.$kind.' exposes exactly the correct paid and remaining original demand');$assert($allocations===$db->query('SELECT * FROM finance_allocations ORDER BY id')->fetchAll(),'actual service '.$kind.' preserves every original whole allocation');$exact=true;foreach($money as$row){$want=$row;if($row['id']===$counter)++$want['version'];$q=$db->prepare('SELECT * FROM finance_transactions WHERE id=?');$q->execute([$row['id']]);if($q->fetch()!==$want)$exact=false;}$assert($exact,'actual service '.$kind.' retains all whole source money and adds only its counter classification version');$assert($f->transactionDetail($counter)['remaining_cents']===0&&count($db->query('SELECT * FROM finance_transactions')->fetchAll())===count($money),'actual service '.$kind.' assigns its real counter without another money row');$report=$reporter->income(['account'=>$source['account_id'],'from'=>'2026-01-01','to'=>'2026-01-24']);$expectedNet=array_sum($case['source_cents'])-$wanted;$assert($report['totals']['income_cents']===$expectedNet&&$report['totals']['expense_cents']===0,'actual '.$kind.' returns reduce income rather than create a false expense');$journal=$reporter->journal(['account'=>$source['account_id'],'from'=>'2026-01-24','to'=>'2026-01-24']);$assert($journal['signed_total_cents']===-$wanted&&array_sum(array_column($journal['rows'],'signed_cents'))===-$wanted&&count(array_filter($journal['rows'],static fn(array$row):bool=>$row['entry_kind']==='income'))===count($journal['rows']),'actual '.$kind.' journal counter retains its exact original income receipt classification');$assert($reporter->journal($period)===$originalJournal,'actual '.$kind.' retains every complete original earlier journal row');
 $combined=$reporter->journal(['account'=>$source['account_id'],'from'=>'2026-01-23','to'=>'2026-01-24']);
 $assert($combined['rows']===array_merge($journal['rows'],$originalJournal['rows'])
     &&$combined['signed_total_cents']===$journal['signed_total_cents']+$originalJournal['signed_total_cents'],
     'journal preserves ordered original and partial return rows '.$kind);
 $facts=(new \Kulturhus\Native\Treasury\Evidence($db,'own-partial-club',2026))->movements();
 // Compare the report's indexed branches to the general projection. An
 // offsetting movement belongs to the year in which it was actually posted.
 $asOf=static function(string $day,bool $annual,bool $indexed=false)use($db,$counter):array{
  $links=\Kulturhus\Verein\PaymentFunding::movementRows($db,annualJournal:$annual,indexReturnItems:$indexed);
  $q=$db->prepare("WITH selected_payments AS (
    SELECT club_id,id,reversal_of FROM finance_transactions WHERE club_id=? AND booked_on<=?
  ), links AS ($links)
  SELECT * FROM links WHERE transaction_id=? ORDER BY movement_id,id");
  $q->execute(['own-partial-club',$day,$counter]);
  return $q->fetchAll(PDO::FETCH_ASSOC);
 };
 $db->beginTransaction();
 try{
  $db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,reversal_of,request_key,fingerprint)
   SELECT ?,club_id,account_id,'2027-01-01',counterparty,description,-cents,'reversal',id,?,SHA2(id,256)
   FROM finance_transactions WHERE club_id=? AND id=?")->execute([$key(),$key(),'own-partial-club',$counter]);
  // A filtered report can contain only the refund or only its later reversal.
  foreach(['2026-01-24'=>-$wanted,'2027-01-01'=>$wanted] as $date=>$signed){
   $report=$reporter->income(['account'=>$source['account_id'],'from'=>$date,'to'=>$date]);
   $categories=array_column($report['breakdowns']['income'],'amount_cents','key');
   $assert(($categories['income']??null)===$signed&&$report['totals']['result_cents']===$signed,
       'income breakdown preserves signed return parts '.$kind.' '.$date);
  }
  $balance=static fn(array $rows):int=>array_sum(array_map(static fn($r)=>$r['reversal_of']===null?(int)$r['cents']:-(int)$r['cents'],$rows));
  foreach(['2026-01-23'=>0,'2026-12-31'=>1,'2027-01-01'=>2]as$day=>$factor){
   $rows=$asOf($day,true);
   $assert($asOf($day,true,true)===$rows,'annual totals preserve each return item and cutoff '.$kind.' '.$day);
   $assert($rows===$asOf($day,false)&&count($rows)===count($amounts)*$factor
     &&$balance($rows)===($factor===1?-$wanted:0),'annual return identity and reversal cutoff '.$kind.' '.$day);
  }
 }finally{$db->rollBack();}
 $returnedRows=$facts['links'][$counter]??[];
 $assert(count($returnedRows)===count($amounts)&&array_unique(array_column($returnedRows,'entry_id'))===[$entry]
     &&array_sum(array_column($returnedRows,'cents'))===-$wanted,'annual evidence preserves all signed return portions '.$kind);
 $assert($f->entriesPage()['totals']===Finance::entryTotals($f->entries()),'receipt totals match individual payments with active returns');
 $checkPartialPage($source['account_id']);
 $assigned=$f->transactionsPage(['account'=>$source['account_id'],'assignment'=>'assigned','preferred'=>$counter],1,6);
 $assert($assigned['rows'][0]['id']===$counter && $assigned['rows'][0]['allocated_cents']===$wanted
     && $assigned['rows'][0]['remaining_cents']===0,'bank catalogue counts an active returned payment exactly once');
 $accepted=ownOriginalDatabaseHash($db,$tables);$again=$f->returnPaymentParts(...$args);$assert($again['id']===$first['id']&&$again['replayed']&&$accepted===ownOriginalDatabaseHash($db,$tables),'actual service '.$kind.' exact accepted replay reads only its immutable first');
 if($kind==='partial-original100'){$new=$f->createTransaction(['account'=>$source['account_id'],'direction'=>'income','amount'=>'30','booked_on'=>'2026-01-25','description'=>'Own actual thirty-euro recollection through normal existing API'],bin2hex(random_bytes(16)));$f->allocate($new,(int)$f->transactionDetail($new)['version'],$entry,(int)$now['version'],'30',bin2hex(random_bytes(16)));$repaid=$f->entry($entry);$assert($repaid['payment_state']==='paid'&&$repaid['allocated_cents']===10000&&$repaid['paid_on']==='2026-01-25','normal actual recollection fills returned cents and retains correct current payment date');$proof=PartialReturnOriginals::read($db,'own-partial-club',$first['id']);$assert($proof['review_sha256']===$args[5]&&$proof['request']['reason']===$reason,'later normal recollection leaves the whole accepted partial-return first exact');$assert($reporter->journal($period)===$originalJournal,'later normal recollection preserves the original complete journal source and cent distribution');}

 $historyBefore=ownOriginalDatabaseHash($db,$tables);$history=$f->partialReturnHistory($counter);$download=$f->partialReturnOriginal($counter,$first['id']);$assert(count($history)===1&&$history[0]['id']===$first['id']&&$download['active']&&$historyBefore===ownOriginalDatabaseHash($db,$tables),'actual '.$kind.' private history and original reads are pure');
 if($kind==='partial-original100'){
  $snapshot=ownOriginalDatabaseHash($db,$tables);$denied(fn()=>$f->partialReturnRevocationReview($counter,$first['id'],'Own original return was assigned to the wrong counter'),'later real recollection prevents restoring the same original receipt cents');$assert($snapshot===ownOriginalDatabaseHash($db,$tables),'rejected overlapping restoration preserves all whole current tables');
  $newLink=array_values(array_filter($f->allocations($entry),fn(array$l):bool=>$l['transaction_id']===$new))[0];$f->releaseAllocation($newLink['id'],(int)$f->transactionDetail($new)['version'],(int)$f->entry($entry)['version'],'Own actual later source was an unrelated unassigned amount');
 }
 $voidReason="\nOwn mistaken refund association ä🙂\r\n";$snapshot=ownOriginalDatabaseHash($db,$tables);$preview=$f->partialReturnRevocationReview($counter,$first['id'],$voidReason);$assert($snapshot===ownOriginalDatabaseHash($db,$tables),'actual '.$kind.' revocation preview preserves the whole database');$voidArgs=[$counter,$first['id'],$voidReason,bin2hex(random_bytes(16)),$preview['hash'],true];$bad=$voidArgs;$bad[5]=false;$denied(fn()=>$f->revokePaymentParts(...$bad),'actual '.$kind.' revocation requires separate current confirmation');$assert($snapshot===ownOriginalDatabaseHash($db,$tables),'unconfirmed '.$kind.' revocation preserves the whole database');
 $beforeMoney=$db->query('SELECT * FROM finance_transactions ORDER BY id')->fetchAll();$beforeAllocations=$db->query('SELECT * FROM finance_allocations ORDER BY id')->fetchAll();$initial=$download;$revoked=$f->revokePaymentParts(...$voidArgs);$restored=$f->entry($entry);$proof=$f->partialReturnOriginal($counter,$first['id']);$assert(!$revoked['active']&&!$revoked['replayed']&&$restored['allocated_cents']===10000&&$restored['payment_state']==='paid'&&$f->transactionDetail($counter)['remaining_cents']===$wanted,'actual '.$kind.' revocation restores only its exact original cents and releases existing counter classification');
 $assert($f->entriesPage()['totals']===Finance::entryTotals($f->entries()),'receipt totals match individual payments with revoked returns');
 $checkPartialPage($source['account_id']);
 $assert($asOf('2026-12-31',true)===[],'annual journal excludes revoked partial return '.$kind);
 $open=$f->transactionsPage(['account'=>$source['account_id'],'assignment'=>'open','preferred'=>$counter],1,6);
 $assert($open['rows'][0]['id']===$counter && $open['rows'][0]['allocated_cents']===0
     && $open['rows'][0]['remaining_cents']===$wanted,'bank catalogue releases only the revoked payment amount');
 $same=true;foreach(['request_json','request_sha256','review_json','review_sha256','result_json','result_sha256']as$field)if($initial[$field]!==$proof[$field])$same=false;$assert($same&&$proof['void']['request']['reason']===$voidReason&&!$proof['active'],'actual '.$kind.' revocation preserves all three initial firsts and exact raw Unicode reason');$assert($beforeAllocations===$db->query('SELECT * FROM finance_allocations ORDER BY id')->fetchAll(),'actual '.$kind.' revocation preserves every complete original allocation');$same=true;foreach($beforeMoney as$row){$want=$row;if($row['id']===$counter)++$want['version'];$q=$db->prepare('SELECT * FROM finance_transactions WHERE id=?');$q->execute([$row['id']]);if($q->fetch()!==$want)$same=false;}$assert($same,'actual '.$kind.' revocation changes only the existing counter classification version');
 $snapshot=ownOriginalDatabaseHash($db,$tables);$replay=$f->returnPaymentParts(...$args);$voidReplay=$f->revokePaymentParts(...$voidArgs);$assert($replay['replayed']&&!$replay['active']&&$voidReplay['replayed']&&$snapshot===ownOriginalDatabaseHash($db,$tables),'actual '.$kind.' original acceptance and revocation replays cannot reactivate revoked funding');$bad=$voidArgs;$bad[2].=' changed';$denied(fn()=>$f->revokePaymentParts(...$bad),'actual '.$kind.' reused revocation key rejects changed original reason');$assert($snapshot===ownOriginalDatabaseHash($db,$tables),'changed '.$kind.' revocation key preserves every original row');
 if($kind==='one-source150-refund-one100'){$q=$db->prepare('SELECT id FROM finance_entries WHERE description=?');$q->execute(['Own separate valid demand50']);$other=$f->entry($q->fetchColumn());$assert($other['allocated_cents']===5000&&$other['payment_state']==='paid','returning one hundred of actual shared150 leaves the independent fifty-euro demand fully paid');}
}
require __DIR__.'/support/partial-return-many-funding.php';
require __DIR__.'/support/partial-return-guards.php';
require __DIR__.'/support/partial-return-balance.php';
require __DIR__.'/support/partial-return-cent-postings.php';
$checks+=(static function():int{require __DIR__.'/payment-funding-ranges.php';return $checks;})();
if(getenv('DVM_PARTIAL_RETURNS_BROWSER')==='1')require __DIR__.'/support/partial-return-browser.php';
echo json_encode(['suite'=>'native-partial-payment-returns','checks'=>$checks,'schema'=>Database::SCHEMA_VERSION,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
