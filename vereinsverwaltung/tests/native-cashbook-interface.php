<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';
require __DIR__.'/support/original-database-hash.php';require dirname(__DIR__).'/src/Web/View.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\Finance;
$db=TestSupport::db();SchemaRegistry::install($db);$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{if(!$ok)throw new RuntimeException($label);++$n;echo 'PASS '.$label."\n";};
$key=static fn()=>bin2hex(random_bytes(16));
$db->exec("INSERT INTO clubs VALUES('cashbook-own','Own actual cashbook'),('cashbook-foreign','Other cashbook');INSERT INTO actors(id,club_id,role,is_superuser)VALUES('cashbook-admin','cashbook-own','member',1),('cashbook-reader','cashbook-own','member',0),('cashbook-foreign','cashbook-foreign','member',1);INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version)VALUES('cashbook-own','cashbook-read','Cashbook reader','','none','read',0,1);INSERT INTO settings_role_assignments VALUES('cashbook-reader','cashbook-own','cashbook-read',1)");
$f=new Finance($db,'cashbook-admin');$cash=$f->createAccount('Cashbook <&> ä🙂','cash','1000','2020-01-01');$bank=$f->createAccount('Original own bank','offline','1000','2020-01-01');
$actual=static fn(string $account,string $day,string $direction,string $amount,string $reference)=>$f->createTransaction(['account'=>$account,'booked_on'=>$day,'direction'=>$direction,'amount'=>$amount,'counterparty'=>'0','description'=>$reference],$key());
// A late entry cannot hide an earlier shortfall behind later receipts.
$backdated=$f->createAccount('Retrospective cash check','cash','10.00','2020-01-01');
$actual($backdated,'2021-03-03','expense','9.00','Late debit');
$actual($backdated,'2021-03-04','income','100.00','Later receipt');
foreach(['2021-03-01','2021-03-03'] as $date){
    try{
        $actual($backdated,$date,'expense','2.00','Would overdraw');
        throw new RuntimeException('Negative daily close accepted');
    }catch(DomainException $e){
        $check(str_contains($e->getMessage(),'Kassenbestand')&&!$db->inTransaction(),'backdating checks the intervening daily close '.$date);
    }
}
$actual($backdated,'2021-03-04','expense','101.00','Same day receipt covers expense');
$check($f->cashbook($backdated,'2021-03-01','2021-03-04')['closing']===0,'same-day net is valid and rejected postings leave no trace');
$actual($backdated,'2021-03-05','income','10.00','Later credit');
try{
    $actual($backdated,'2021-03-06','expense','10.01','Negative on new last day');
    throw new RuntimeException('Negative final day accepted');
}catch(DomainException $e){
    $check(str_contains($e->getMessage(),'Kassenbestand'),'new final day cannot become negative');
}
$actual($cash,'2021-05-31','income','0.10','Whole prior positive');$actual($cash,'2021-05-31','expense','0.05','Whole prior negative');
for($i=0;$i<83;$i++)$actual($cash,$i<41?'2021-06-01':'2021-06-02',$i%4===0?'expense':'income',$i%4===0?'0.25':'1.00','Whole period original '.$i.' <&> ä🙂');
$source=$actual($cash,'2021-06-01','income','2.50','0 whole mixed cash original');$out=$actual($bank,'2021-06-01','expense','1.50','Own real bank counter');
$receiptA=$f->createEntry(['kind'=>'income','category'=>'general','description'=>'Whole original receipt zero','amount'=>'0.50','document_date'=>'2021-06-01','due_date'=>'2021-06-01'],$key());
$receiptB=$f->createEntry(['kind'=>'income','category'=>'general','description'=>'Whole original receipt wording','amount'=>'0.50','document_date'=>'2021-06-01','due_date'=>'2021-06-01'],$key());
// Synthetic historical originals with literal labels; never rewrite them after their actual financial decisions.
$q=$db->prepare('UPDATE finance_entries SET display_number=? WHERE id=?');$q->execute(['0',$receiptA]);$literal='Eigener Geldtransfer, <&> ä🙂';$q->execute([$literal,$receiptB]);
$f->allocate($source,1,$receiptA,1,'0.50',$key());$f->allocate($source,2,$receiptB,1,'0.50',$key());$f->linkInternalMovement($source,3,$out,1,'1.50','Whole own cash-bank original',$key());
$actual($cash,'2021-06-03','income','7','Outside selected period');
$whole=$f->cashbook($cash,'2021-06-01','2021-06-02');$csv=$f->exportCashbook($cash,'2021-06-01','2021-06-02');$repeatCsv=$f->exportCashbook($cash,'2021-06-01','2021-06-02');
$check($csv===$repeatCsv&&substr_count($csv,"\n")===count($whole['rows'])+2,'whole-period CSV keeps every original row independently of a display page');
$nativeAccess=(new \Kulturhus\Native\Integration\ManagerBridge($db,'cashbook-admin','native',static fn()=>null))->access();$catalog=new \Kulturhus\Native\Language\Catalog($db,$nativeAccess);$catalog->select('en');
$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$before=ownOriginalDatabaseHash($db,$tables);$seen=[];$previous=$whole['opening'];$typed=null;
for($page=1;$page<=3;$page++){
 $read=$f->cashbookPage($cash,'2021-06-01','2021-06-02',$page);
 $check($read['page']===$page&&$read['pages']===3&&$read['total']===84&&count($read['rows'])<=40,'actual cashbook page '.$page.' loads only its bounded original rows');
 foreach(['opening','closing','income','expense','account','closures']as$field)$check($read[$field]===$whole[$field],'cashbook page '.$page.' retains the complete-period '.$field);
 $check($read['page_opening']===$previous,'cashbook page '.$page.' carries the exact preceding page balance');
 foreach($read['rows']as$row){$expected=$whole['rows'][count($seen)];$check($row['transaction_id']===$expected['transaction_id']&&$row['balance']===$expected['balance']&&$row['description']===$expected['description']&&$row['counterparty']===$expected['counterparty'],'cashbook source order exact cents running balance and whole originals agree with the original full book');$seen[]=$row['transaction_id'];if($row['id']===$source)$typed=$row;}
 $previous=$read['page_closing'];
}
$check(count(array_unique($seen))===84&&$previous===$whole['closing'],'all original cash rows are reachable exactly once and final carry equals the whole-period closing balance');
$check($typed!==null&&$typed['receipts']===[['id'=>$receiptA,'number'=>'0'],['id'=>$receiptB,'number'=>$literal]]&&(int)$typed['internal_cents']===150&&$typed['remaining_cents']===0,'typed cash associations retain literal zero comma Unicode and label-like receipt originals beside the actual own transfer');
$last=$f->cashbookPage($cash,'2021-06-01','2021-06-02','999999');$check($last['page']===3&&count($last['rows'])===4,'valid large cash page clamps to the final actual page');
$empty=$f->cashbookPage($cash,'2021-05-30','2021-05-30');$check($empty['rows']===[]&&$empty['pages']===1&&$empty['opening']===100000&&$empty['closing']===100000&&$empty['page_opening']===$empty['page_closing'],'empty cash period retains actual initial funds without invented rows');
foreach([0,-1,'1.5','1000001',null,[]]as$invalid){$denied=false;try{$f->cashbookPage($cash,'2021-06-01','2021-06-02',$invalid);}catch(DomainException){$denied=true;}$check($denied,'invalid whole cash page is rejected without replacing its input');}
foreach([[$cash,'2021-06-02','2021-06-01'],[$cash,'2019-12-31','2021-06-02'],[$bank,'2021-06-01','2021-06-02']]as$args){$denied=false;try{$f->cashbookPage(...$args);}catch(DomainException){$denied=true;}$check($denied,'cash projection respects the actual account kind and complete valid cash period');}
$check((new Finance($db,'cashbook-reader'))->cashbookPage($cash,'2021-06-01','2021-06-02',2)===$f->cashbookPage($cash,'2021-06-01','2021-06-02',2),'current finance reader sees the same original bounded cash page');
$denied=false;try{(new Finance($db,'cashbook-foreign'))->cashbookPage($cash,'2021-06-01','2021-06-02');}catch(DomainException){$denied=true;}$check($denied,'foreign association cannot read another cash account');
$db->beginTransaction();try{$db->exec("INSERT INTO contacts(id,club_id,kind,name)VALUES('cashbook-caller-work','cashbook-own','person','Whole caller-owned pending work')");$f->cashbookPage($cash,'2021-06-01','2021-06-02',2);$check($db->inTransaction()&&(int)$db->query("SELECT COUNT(*) FROM contacts WHERE id='cashbook-caller-work'")->fetchColumn()===1,'cash projection preserves its caller transaction and all earlier uncommitted work');}finally{if($db->inTransaction())$db->rollBack();}
$check($f->cashbook($cash,'2021-06-01','2021-06-02')===$whole,'bounded display leaves the complete original cashbook DTO exact');
$render=static function(array $get)use($db,$f,$nativeAccess):DOMXPath{
 $saved=[$_GET,$_POST,$_SESSION??[]];$_GET=['view'=>'finance','tab'=>'bank']+$get;$_POST=[];$_SESSION=['actor'=>'cashbook-admin','csrf'=>str_repeat('a',64)];$finance=$f;$accountRows=$f->accounts();$documents=new \Kulturhus\Verein\Documents($db,'cashbook-admin');$inventory=new \Kulturhus\Verein\Inventory($db,'cashbook-admin');$canFinance=true;$error='';
 ob_start();try{require dirname(__DIR__).'/views/Finance/Banking/bank.php';$html=ob_get_clean();}catch(Throwable $failure){ob_end_clean();throw $failure;}finally{[$_GET,$_POST,$_SESSION]=$saved;}
 $dom=new DOMDocument();$dom->loadHTML('<meta charset="utf-8">'.$html,LIBXML_NOERROR|LIBXML_NOWARNING);return new DOMXPath($dom);
};
$view=$render(['account'=>$cash,'from'=>'2021-06-01','to'=>'2021-06-02','cash_page'=>'2','bank_q'=>'0 <&>']);$middle=$f->cashbookPage($cash,'2021-06-01','2021-06-02',2);
$comparison=$view->query('//form[@data-cash-count]/output')->item(0);
$check($comparison && $comparison->getAttribute('data-date')==='2021-06-02'
    && $comparison->getAttribute('data-balance')===(string)$middle['closing']
    && str_contains($comparison->getAttribute('data-short'),'{amount}')
    && $view->query('//form[@data-cash-count]//input[@name="counted" and @value=""]')->length===1,
    'cash count compares the full period on a middle page and requires an independent count');
$check($view->query('//*[@data-cashbook-transaction]')->length===40&&$view->query('//*[@data-cashbook-interface]//table')->length===0,'actual cashbook view renders only forty complete responsive originals without a wide table');
$check($view->evaluate('string(//*[@data-cashbook-page-opening])')===euro($middle['page_opening'])&&$view->evaluate('string(//*[@data-cashbook-page-closing])')===euro($middle['page_closing']),'actual cash page displays its own correct beginning and final carry');
$selected=[];foreach($view->query('//form[input[@name="action" and @value="auto-match"]]/input[@name="transactions[]"]')as$node)$selected[]=$node->getAttribute('value');
$check($selected===array_column($middle['rows'],'transaction_id'),'actual automatic matching selects exactly the visible original cash page');
$sourceLink=$view->evaluate('string((//*[@data-cashbook-source]/@href)[1])');parse_str((string)parse_url($sourceLink,PHP_URL_QUERY),$context);
$check(($context['cash_page']??'')==='2'&&($context['from']??'')==='2021-06-01'&&($context['to']??'')==='2021-06-02'&&($context['bank_q']??'')==='0 <&>','actual cash source links retain the whole period exact page and literal original bank search');
$check(str_contains($view->evaluate('string(//*[@data-cashbook-interface])'),'not a tax income and expense report')&&str_contains($view->evaluate('string(//*[@data-cashbook-interface])'),'Complete cash period'),'actual English cash display distinguishes full-period physical funds from a tax classification');
$sourceIndex=array_search($source,$seen,true);$sourcePage=(int)floor($sourceIndex/40)+1;$view=$render(['account'=>$cash,'from'=>'2021-06-01','to'=>'2021-06-02','cash_page'=>(string)$sourcePage]);$article='//*[@data-cashbook-transaction="'.$source.'"]';
$check($view->evaluate('string('.$article.'//div[@class="cashbook-receipts"]/a[1])')==='0'&&$view->evaluate('string('.$article.'//div[@class="cashbook-receipts"]/a[2])')===$literal,'actual English cash receipt links retain literal zero comma Unicode and German label-like original numbers');
$check($view->evaluate('string('.$article.'//p[@class="cashbook-association"])')==='Own-account transfer','only the actual typed own-transfer label follows the current language');
$view=$render(['account'=>$cash,'from'=>'2021-06-01','to'=>'2021-06-02','cash_page'=>'1.5']);
$check($view->evaluate('string(//form[@data-cashbook-filter]//input[@name="cash_page"]/@value)')==='1.5'&&str_contains($view->evaluate('string(//*[@data-cashbook-error])'),'whole page number'),'invalid cash page keeps the whole input and actual translated correction');
$check($view->query('//*[@data-cashbook-period-totals]')->length===0&&$view->query('//form[input[@name="action" and @value="auto-match"]]')->length===0,'rejected cash page does not invent totals or offer an unrelated automatic match');
$check(ownOriginalDatabaseHash($db,$tables)===$before,'all bounded cash reads retain every whole original table definition row financial decision and key');
if(getenv('DVM_CASHBOOK_BROWSER')==='1')require __DIR__.'/support/cashbook-browser-fixture.php';
// The first unassigned movement sits just beyond the 200-row batch boundary.
$batch=$f->createAccount('Batch closing','cash','0','2020-01-01');
$db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,description,cents,source,request_key,fingerprint)
    WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<201)
    SELECT LPAD(n,32,'0'),'cashbook-own',?,'2021-08-01','Batch receipt',100,'manual',LPAD(n,32,'0'),SHA2(n,256) FROM seq")->execute([$batch]);
$db->prepare("INSERT INTO finance_entries(id,club_id,number,kind,description,amount_cents,document_date,due_date,paid_on,account_id,status,category,request_key,display_number)
    SELECT id,club_id,1000+CAST(id AS UNSIGNED),'income',description,cents,booked_on,booked_on,booked_on,account_id,'paid','general',id,CONCAT('B',CAST(id AS UNSIGNED))
    FROM finance_transactions WHERE club_id='cashbook-own' AND account_id=?")->execute([$batch]);
$allocate=$db->prepare("INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key)
    SELECT id,club_id,id,id,cents,id FROM finance_transactions WHERE club_id='cashbook-own' AND account_id=? AND id BETWEEN ? AND ?");
$allocate->execute([$batch,sprintf('%032d',1),sprintf('%032d',200)]);
foreach([['201.00','vollständig zuordnen'],['200.00','Gezählter Bestand']] as [$counted,$message]){
    try{
        $f->closeCashbook($batch,'2021-08-01',$counted);
        throw new RuntimeException('Invalid count accepted');
    }catch(DomainException $ex){
        $check(str_contains($ex->getMessage(),$message)&&!$db->inTransaction(),'batch close rejected and rolled back for '.$message);
    }
    if($counted==='201.00')$allocate->execute([$batch,sprintf('%032d',201),sprintf('%032d',201)]);
}
$selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$start=$selects();
$closureReads=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$beforeClose=$closureReads();
$f->closeCashbook($batch,'2021-08-01','201.00');
$closingSelects=$closureReads()-$beforeClose;
$check($closingSelects>0&&$closingSelects<=27,'two batches of cash assignments use at most 27 selects with original proofs');
$check($selects()-$start<60,'closing 201 same-day transactions uses fewer than 60 SELECT statements');
$check((int)$db->query("SELECT balance_cents FROM cash_closures WHERE club_id='cashbook-own'")->fetchColumn()===20100,'batch close includes the last same-day transaction exactly once');
foreach([1,3,6] as $visiblePage){
    $start=$selects();
    $visible=$f->cashbookPage($batch,'2021-08-01','2021-08-01',$visiblePage);
    $check($selects()-$start<=12,'cashbook page '.$visiblePage.' loads balances and originals in the same bounded query budget');
    $offset=($visiblePage-1)*40;
    $last=min($offset+40,201);
    $check($visible['page_opening']===$offset*100 && $visible['page_closing']===$last*100
        && array_column($visible['rows'],'balance')===range(($offset+1)*100,$last*100,100)
        && $visible['rows'][0]['receipts']===[['id'=>sprintf('%032d',$offset+1),'number'=>'B'.($offset+1)]],
        'same-day page '.$visiblePage.' preserves every running balance and the first linked receipt');
}
// A historical closure is evidence. An imported snapshot can disagree with the original ledger.
$onClose=$f->cashbookPage($batch,'2021-08-01','2021-08-01');
$nextDay=$f->cashbookPage($batch,'2021-08-02','2021-08-02');
$check($onClose['opening']===0&&$onClose['closing']===20100&&$nextDay['opening']===20100
    &&$nextDay['rows']===[]&&$nextDay['closures']===$onClose['closures'],'cash close day is counted once and carries forward with its original evidence');
$exportBefore=$f->exportCashbook($batch,'2021-08-03','2021-08-03');
$db->beginTransaction();
try{
    $db->prepare("INSERT INTO cash_closures(id,club_id,account_id,closed_through,balance_cents)
        VALUES('legacy-count','cashbook-own',?,'2021-08-02',54321)")->execute([$batch]);
    $afterImport=$f->cashbookPage($batch,'2021-08-03','2021-08-03');
    $complete=$f->cashbook($batch,'2021-08-03','2021-08-03');
    $check($afterImport['opening']===20100&&$afterImport['closing']===20100
        &&$afterImport['page_opening']===20100&&$afterImport['page_closing']===20100
        &&$complete['opening']===20100&&$complete['closing']===20100,'unverified imported count cannot replace the original carry');
    $check($afterImport['closures']===$complete['closures']&&count($complete['closures'])===2
        &&$complete['closures'][0]['id']==='legacy-count'&&(int)$complete['closures'][0]['balance_cents']===54321
        &&$complete['closures'][1]===$nextDay['closures'][0],'both closure records stay intact despite differing count');
    $check($exportBefore===$f->exportCashbook($batch,'2021-08-03','2021-08-03')&&$db->inTransaction(),
        'imported closure leaves complete CSV and caller transaction intact');
}finally{$db->rollBack();}
// A standalone export must see the same originals as the caller-owned locking read.
$bytes=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Bytes_sent'")->fetchColumn(1);
$beforeBytes=$bytes();
$fullBatch=$f->cashbook($batch,'2021-08-01','2021-08-01');
$fullBytes=$bytes()-$beforeBytes;
$beforeBytes=$bytes();
$emptyBatch=$f->cashbook($batch,'2021-08-02','2021-08-02');
$emptyBytes=$bytes()-$beforeBytes;
$check($emptyBytes>0&&$fullBytes-$emptyBytes>201*64,'empty period carries cents without transferring the prior 201 originals');
$db->beginTransaction();
try{
    $check($emptyBatch===$f->cashbook($batch,'2021-08-02','2021-08-02')
        &&$fullBatch===$f->cashbook($batch,'2021-08-01','2021-08-01'),
        'standalone complete and empty periods agree with the entire locking read');
    foreach([['2021-06-01','2021-06-01'],['2021-06-02','2021-06-02']] as [$d1,$d2]){
        $lockingCsv[$d1]=$f->exportCashbook($cash,$d1,$d2);
    }
}finally{$db->rollBack();}
foreach($lockingCsv as $day=>$bytesCsv){
    $check($f->exportCashbook($cash,$day,$day)===$bytesCsv,'one-day export retains carry, original links and entire CSV for '.$day);
}
echo json_encode(['suite'=>'native-cashbook-interface','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
