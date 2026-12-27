<?php declare(strict_types=1);
use Kulturhus\Native\Pos\{Desk,Review,Reports,Statement,SumUpFeed,Register,SumUpRecords};
use Kulturhus\Native\Shared\{Db,SecretBox};
use Kulturhus\Native\Integration\ManagerBridge;
use Kulturhus\Verein\Finance;

$testVaultKey=random_bytes(32);$vault=new SecretBox($testVaultKey);
$desk=new Desk($db,$register,$vault);
reject(fn()=>new Desk($db,$helper,$vault),'sale helper cannot read external finance reports');
$day=(new DateTimeImmutable(Finance::today()))->modify('-2 days')->format('Y-m-d');
$desk->save(0,'paper',$account,'',$day,true);
check(!$desk->config()['automatic'],'paper mode needs no API or automatic access');
$paper=['opening'=>'50','withdrawal'=>'5','deposit'=>'3','expenses'=>'2','counted'=>'65','paper_total'=>'19',
    'event'=>$event,'reference'=>'Ordner 15','confirm'=>'1','parts'=>[['amount'=>'19','name'=>'Kaffee','tax_mode'=>'19','sphere'=>'wirtschaftlich']]];
$posting=new Statement($desk);
reject(fn()=>$posting->post(1,$day,array_replace($paper,['counted'=>'55'])),'paper statement rejects an inconsistent count');
$id=$posting->post(1,$day,$paper);
check($posting->post(1,$day,$paper)===$id,'paper day posts once even on replay');
$proof=json_decode(Db::run($db,'SELECT snapshot FROM pos_statement WHERE id=?',[$id])->fetchColumn(),true);
check($proof['review']['cash']===1900&&count($proof['entries'])===1&&$finance->entry($proof['entries'][0])['allocated_cents']===1900,'count less opening and deposits plus expenses and removals, separate assigned income');
$nc=ManagerBridge::clubKey('pos-club');
$merchant='MSYNTHETIC';
$token=$vault->seal("api:$nc:sumup",['merchant_code'=>$merchant,'token'=>'synthetic-only']);
Db::run($db,"INSERT INTO native_private_settings VALUES(?,'api-sumup',1,?,'cashier') ON DUPLICATE KEY UPDATE ciphertext=VALUES(ciphertext),version=1",[$nc,$token]);
$clearing=$finance->createAccount('SumUp Test','offline','0',$day);
$bankAccount=$finance->createAccount('Bank Test','offline','0',$day);
$sumCash=$finance->createAccount('SumUp Bar','cash','20',$day);
check(SumUpFeed::scheduled($db,'pos-club')['status']==='disabled','unapproved imports remain local');
reject(fn()=>$desk->save(1,'sumup',$sumCash,$clearing,$day,false,$bankAccount),'automatic payout needs explicit sync approval');
$mailService=new \Kulturhus\Verein\InvoiceMailbox($db,'cashier',random_bytes(32));
$mailService->save(array_replace(\Kulturhus\Verein\InvoiceMailbox::defaults(),['enabled'=>true,'email'=>'test@example.invalid',
    'imap_host'=>'imap.example.invalid','imap_user'=>'test','imap_password'=>'only-a-test']),0);
$desk->save(1,'sumup',$sumCash,$clearing,$day,true,$bankAccount,true,'forward@example.invalid');
$when=$day.'T15:22:00Z';
$record=['id'=>'sale-one','currency'=>['code'=>'EUR','scale'=>2],'state'=>'CLOSED','closed_at'=>$when,'source'=>['channel'=>'POS'],
    'items'=>[['type'=>'CATALOG','name'=>'Buch','quantity'=>1,'references'=>['catalog_reference'=>'variant01'],
        'price'=>['total_gross_amount_final'=>1070,'total_net_amount_final'=>1000,'taxes_final'=>[['tax_amount'=>70,'percentage'=>7000]]]]],
    'payments'=>[['method'=>'card','amount'=>570,'reference'=>'T010','status'=>'SUCCESSFUL'],['method'=>'cash','amount'=>500,'reference'=>'n/a','status'=>'SUCCESSFUL']],
    'price'=>['gross_amount'=>1070,'net_amount'=>1000]];
$txn=['id'=>'tt01','transaction_code'=>'T010','status'=>'SUCCESSFUL','amount'=>5.7,'currency'=>'EUR','payment_type'=>'POS','timestamp'=>$when];
$payment=['id'=>19,'date'=>$day,'type'=>'PAYOUT','status'=>'SUCCESSFUL','currency'=>'EUR','amount'=>5.62,'fee'=>0.08,'reference'=>'SUMTEST','transaction_code'=>'T010'];
$paths=[];
$reader=static function($path,$headers)use(&$record,$db,&$txn,$payment,&$paths){
    if($db->inTransaction()||!str_contains($path,'/merchants/MSYNTHETIC/')||!str_starts_with($headers[1],'User-Agent:'))throw new RuntimeException('connection binding');
    $paths[]=$path;
    if(str_contains($path,'/payouts?'))$body=[$payment];
    elseif(str_contains($path,'/transactions/history?'))$body=['items'=>[$txn],'links'=>[]];
    elseif(str_contains($path,'pagination_token='))$body=['items'=>[$record]];
    else $body=['items'=>[$record],'pagination_token'=>'page/2='];
    return ['status'=>200,'body'=>$body];
};
$feed=new SumUpFeed($desk,$reader);
$first=$feed->run(2);
check($first['records']===3&&count($paths)===4&&$feed->run(2)['records']===0,'repeat and overlapping pages import each sale, card and payout once');
reject(fn()=>SumUpRecords::normalize('sales',$record+['merchant_code'=>'WRONG'],$merchant),'wrong merchant rejected');
$review=new Review($desk);$before=$review->sales($merchant,$day);
check($before['gross']===1070&&$before['cash']===500&&$before['card']===570&&$before['unassigned']===1070,'split payment imported once, unknown product stays for review');
$itemKey=array_key_first($before['items']);
$review->map(2,$itemKey,'zweck','7',false,0);
$after=$review->sales($merchant,$day);
check($after['positions'][0]['account']==='43000'&&$after['positions'][0]['sphere']==='3'&&$after['unassigned']===0,'catalogue and tax mapped for this club');
$csv="Z_KASSE_ID;Z_NR;Z_BUCHUNGSTAG;Z_SE_BARZAHLUNGEN;Z_SE_ZAHLUNGEN\nK01;5;$day;5,00;10,70\n";
reject(fn()=>Reports::inspect($csv,Finance::today()),'wrong date on recognized Z report cannot be overridden manually');
$file=tempnam(sys_get_temp_dir(),'dvm-z');
$zip=new ZipArchive();$zip->open($file,ZipArchive::OVERWRITE);$zip->addFromString('data/cashpointclosing.csv',$csv);$zip->close();
$bytes=file_get_contents($file);unlink($file);
require __DIR__.'/pos-mail.php';
$reports=new Reports($desk);$receipt=$reports->upload(2,$day,$bytes);
check($receipt===$reports->upload(2,$day,$bytes)&&$reports->download($receipt)['bytes']===$bytes,'identical encrypted DSFinV-K ZIP retained once and downloadable');
reject(fn()=>(new Reports(new Desk($db,new Register($db,'other-cashier'),$vault)))->download($receipt),'other club cannot read original');
$sum=['event'=>$event,'opening'=>'20','deposit'=>'0','expenses'=>'0','withdrawal'=>'0','counted'=>'25','report'=>$receipt,'confirm'=>'1','snapshot'=>Review::hash($after)];
reject(fn()=>$posting->post(2,$day,array_replace($sum,['snapshot'=>Review::hash($before)])),'stale review cannot post');
check(!empty($review->payouts($merchant,$day,$clearing)['blocked']),'payout without a posted card sale stays for review');
$daily=new \Kulturhus\Native\Pos\DayClose($desk);
$cfg=$desk->config();
check(isset($daily->prepare($cfg,$day,$before)['blocked']),'unknown tax assignment never permits a one-button close');
$plan=$daily->prepare($cfg,$day,$after);
check(($plan['expected']??0)===2500&&$plan['opening']===2000,'expected cash comes from ledger and SumUp without inventing a count');
$panel=new \Kulturhus\Native\Pos\DeskPanel($desk,'test');
$screen=$panel->render([]);
check(str_contains($screen,'desk-confirm')&&str_contains($screen,'25,00')&&str_contains($screen,$day),'oldest unposted day is ready without manual entry');
$one=['csrf'=>'test','operation'=>'desk-confirm','version'=>'2','day'=>$day,'proposal'=>Review::hash($plan),'confirm'=>'1'];
reject(fn()=>$panel->action(array_replace($one,['proposal'=>str_repeat('0',64)]),[]),'stale close rejected before any financial write');
reject(fn()=>$panel->action(array_replace($one,['confirm'=>'']),[]),'no automatic counting or booking');
$panel->action($one+['counted'=>'666','withdrawal'=>'200','report'=>'forged'],[]);
$closed=$posting->post(2,$day,$sum);
$paid=json_decode(Db::run($db,'SELECT snapshot FROM pos_statement WHERE id=?',[$closed])->fetchColumn(),true);
check($paid['count_confirmed']&&$paid['count']['counted']===2500&&$paid['difference']===0&&$paid['original']['id']===$receipt,'one click binds exact original and attested count, ignoring forged fields');
check($finance->entry($paid['entries'][0])['allocated_cents']===1070&&$closed===$posting->post(2,$day,$sum),'mixed payment assigned to one original without replay');
check($posting->settle(2)===0,'no automatic settlement without an independent bank credit');
$importer=new \Kulturhus\Verein\BankImport($db,'cashier');
$remote=['name'=>'Synthetic payout bank','account_id'=>['iban'=>'DE89370400440532013000']];
$mapping=$importer->map('fints','PRODUCTION',$remote,$bankAccount);
$incoming=['entry_reference'=>'synthetic-bank','transaction_amount'=>['currency'=>'EUR','amount'=>'5.62'],
    'credit_debit_indicator'=>'CRDT','status'=>'BOOK','booking_date'=>$day,'debtor'=>['name'=>'SumUp'],
    'remittance_information'=>['SumUp SUMTEST']];
$importer->fetch($mapping,'PRODUCTION',$remote,$day,$day,bin2hex(random_bytes(16)),static fn()=>['transactions'=>[$incoming]]);
$bankId=Db::run($db,'SELECT id FROM finance_transactions WHERE account_id=?',[$bankAccount])->fetchColumn();
$beforeMail=$ledger();
$later=$receiveMail([$mailFixture(6,'reports@sumup.com','SumUp Auszahlung','payout.csv',$payoutCsv."\n")]);
check($later['sumup_reports']['assigned']===1&&$ledger()===$beforeMail&&$finance->transactionDetail($bankId)['remaining_cents']===562,
    'new matching mail with a confirmed day and exact bank credit never books fees or allocates money');
$mixed=$mailFixture(7,'reports@sumup.com','SumUp Auszahlung','payout.csv',$payoutCsv);
$invoice=$mailFixture(7,'reports@sumup.com','SumUp Auszahlung','Rechnung.pdf','%PDF-1.4 synthetic invoice');
$mixed['original']=substr($mixed['original'],0,-strlen("--test-boundary--\r\n")).substr($invoice['original'],strpos($invoice['original'],"--test-boundary\r\nContent-Type: application"));
$mixed['attachments'][]=$invoice['attachments'][0];
$combined=$receiveMail([$mixed]);
check($combined['new']===1&&$combined['sumup_reports']['assigned']===1&&count($mailService->recent())===1
    &&array_slice($ledger(),0,3)===array_slice($beforeMail,0,3)&&$finance->transactionDetail($bankId)['remaining_cents']===562,
    'mixed mail stores an invoice and a report separately without changing any financial posting or settlement');
$payout=$review->payouts($merchant,$day,$clearing);
$bankPost=['bank'=>$bankId,'snapshot'=>Review::hash($payout),'confirm'=>'1'];
Db::run($db,"UPDATE bank_import_records SET state='conflict' WHERE club_id=? AND reference=?",['pos-club','synthetic-bank']);
check($posting->settle(2)===0,'bank conflict prevents automatic settlement');
Db::run($db,"UPDATE bank_import_records SET state='imported' WHERE club_id=? AND reference=?",['pos-club','synthetic-bank']);
check($posting->settle(2)===1&&$posting->settle(2)===0,'one exact imported credit and approved original settle only once');
$transfer=Db::run($db,"SELECT id FROM pos_statement WHERE scope='bank'")->fetchColumn();
check($posting->post(2,$day,$bankPost,true)===$transfer&&$finance->transactionDetail($bankId)['remaining_cents']===0,'bank credit linked to settlement once without duplicate revenue');
check((int)Db::run($db,'SELECT SUM(cents) FROM finance_transactions WHERE account_id=?',[$clearing])->fetchColumn()===0,'SumUp account clears after fee and payout');
check(!empty($review->payouts($merchant,$day,$clearing)['blocked']),'settled card credit cannot cover another payout');
$txn['status']='REFUNDED';
check($feed->run(2)['records']===1&&(int)Db::run($db,'SELECT changed FROM pos_statement WHERE id=?',[$closed])->fetchColumn()===1,'late refund flags the closed day instead of reposting');
$panel=new \Kulturhus\Native\Pos\DeskPanel($desk,'test');
$screen=$panel->render(['day'=>$day]);
check(str_contains($screen,'sale-one')&&str_contains($screen,'T010')&&str_contains($screen,'Nachträgliche Änderung')&&str_contains($screen,'Zähldifferenz'),'day displays underlying payments, changes and event total');
check(str_contains($panel->render(['day'=>$day,'list'=>'transactions']),'REFUNDED'),'transaction details show refund');
$next=(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
$multi=$csv."K01;6;$next;2,00;4,70\n";
$ids=$reports->batch(2,$multi);
check(array_keys($ids)===[$day,$next]&&$ids===$reports->batch(2,$multi)&&$reports->download($ids[$next])['bytes']===$multi,'two Z days share one encrypted original and replay is idempotent');
reject(fn()=>$reports->batch(2,$multi."K01;6;$next;2,00;4,70\n"),'duplicate Z within archive cannot double totals');
$sample="SumUp Tagesabschlussbericht\nBerichtsdatum: 01.03.2026\nZ-Nummer: 52\nBarzahlungen: 5,00 EUR\nGesamtbetrag: 10,70 EUR";
check(\Kulturhus\Native\Pos\ClosingFile::pdfFields($sample)===['2026-03-01','52',500,1070],'German digital Z text with day and number parsed');
check(\Kulturhus\Native\Pos\ClosingFile::pdfFields($sample."\nBar: 2,00 EUR")===null,'ambiguous PDF requires review');
$private=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/z-inbox-test';
$inbox=$private.'/sumup-z/'.$merchant;
mkdir($inbox,0700,true);
try{
    $files=new \Kulturhus\Native\System\PrivateFiles($private);
    $input=$inbox.'/test.csv';
    file_put_contents($input,str_replace('K01;5','K02;7',$csv));chmod($input,0600);
    $poll=new \Kulturhus\Native\Pos\ReportInbox($desk,$files);
    check($poll->poll(2)===1&&$poll->poll(2)===0,'worker reads private Z file once with no provider or payment call');
    symlink($input,$inbox.'/link.csv');
    check($poll->poll(2)===0&&(bool)Db::run($db,"SELECT last_error FROM pos_sync WHERE kind='reports'")->fetchColumn(),'linked files are refused');
}finally{
    if(is_link($inbox.'/link.csv'))unlink($inbox.'/link.csv');
    if(is_file($input))unlink($input);
    rmdir($inbox);rmdir($private.'/sumup-z');rmdir($private);
}
$desk->save(2,'external','','',$day,true);
reject(fn()=>$feed->run(2),'old access blocked after switch');
reject(fn()=>$posting->post(3,$day,$paper),'TSE preparation cannot book a real sale');

$testConfig=getenv('KH_NATIVE_TEST_CONFIG');
try{
    putenv('KH_NATIVE_TEST_CONFIG');
    check(!$register->testDesk()&&str_contains($web->render([]),'Echtbetrieb gesperrt'),'without synthetic DB binding the default is locked');
    reject(fn()=>$register->requireFiscalDesk(),'no live sale without an external TSE');
    reject(fn()=>$register->open($event,$account,100),'no real cash opening');
    $gate=$register->open($event,$account,0,['name'=>'Einlass Probe']);
    reject(fn()=>$register->close($gate,100,'Test',0),'entry-only shift cannot create a cash difference');
    $register->close($gate,0);
}finally{putenv('KH_NATIVE_TEST_CONFIG='.$testConfig);}
