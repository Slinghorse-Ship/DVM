<?php declare(strict_types=1);
// Only local fixtures. BankImport receives an in-memory response, never a bank client.
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\{BankImport,Database,Finance,Documents,DocumentRecords,InvoiceApprovals};
$db=Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');
Database::migrate($db);
$db->exec("INSERT INTO clubs VALUES('a','Testverein'),('b','Anderer Testverein');
 INSERT INTO actors(id,club_id,role,is_superuser) VALUES('a','a','member',1),('b','b','member',1),('r','a','member',0)");
$key=static fn()=>bin2hex(random_bytes(16));
$check=static function($ok,$msg){if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";};
$deny=static function($fn,$msg)use($check){try{$fn();}catch(DomainException $ex){$check(true,$msg);return;}throw new RuntimeException($msg);};
$f=new Finance($db,'a');$import=new BankImport($db,'a');$day='2025-08-03';
$bank=$f->createAccount('Bank','offline','2000','2025-01-01');
$remote=['uid'=>'synthetic','name'=>'Local','account_id'=>['iban'=>'DE89370400440532013000']];
$map=$import->map('enable','PRODUCTION',$remote,$bank);
$bankRow=static fn($ref,$text,$amount)=>['entry_reference'=>$ref,'transaction_amount'=>['currency'=>'EUR','amount'=>$amount],
 'credit_debit_indicator'=>'DBIT','status'=>'BOOK','booking_date'=>$day,'creditor'=>['name'=>'Testbank'],'remittance_information'=>[$text]];
$import->fetch($map,'PRODUCTION',$remote,$day,$day,$key(),static fn()=>['transactions'=>[
 $bankRow('w','Bargeldabhebung Teststadt','900.00'),$bankRow('fee','Gebühr Geldautomat','5.00'),$bankRow('card','Kartenzahlung','77.00')
]]);
$choices=$f->cashBankChoices()['withdrawal'];
$check(count($choices)===1,'only verified withdrawal, no fee or card purchase');
$t=reset($choices);$id=$t['id'];
$check(!$f->cashBankChoices('missing')['withdrawal']&&!(new Finance($db,'b'))->cashBankChoices($id)['withdrawal'],'stale and foreign bank choices excluded');
$check(isset($f->journalWithdrawals([['transaction_id'=>$id,'cents'=>-90000,'remaining_cents'=>90000,'description'=>'Bargeldabhebung Teststadt']],$f->paymentAccounts())[$id]),'journal offers direct split');
$base=['event'=>'Sommerfest','date'=>$day,'entry'=>'','contact'=>'organisation','tax'=>'0','proof'=>'original'];
$paper=['proofConfirmed'=>'yes','archive'=>'yes','place'=>'Teststadt','serviceDate'=>$day,'legalAddress'=>'Testweg 1, Teststadt'];
$room=['amount'=>'100','name'=>'Testsaal','receipt'=>'S-1','description'=>'Saalmiete','category'=>'rooms','account'=>'63100','sphere'=>'3','tax'=>'19']+$base;
$artist=['amount'=>'500','name'=>'Testband','receipt'=>'BQ-2','description'=>'Künstlerhonorar','category'=>'artist','account'=>'59000','sphere'=>'3','proof'=>'signed','legalName'=>'Test Person']+$paper+$base;
$food=['amount'=>'300','name'=>'Testküche','receipt'=>'F-3','description'=>'Verpflegung','category'=>'culture','tax'=>'7']+$base;
$input=['withdrawal'=>$id,'withdrawalVersion'=>$t['version'],'target'=>'new','date'=>$day,'returnedOn'=>$day,'holder'=>'Test Kasse','advance'=>'900','returned'=>'0','rows'=>[$room,$artist,$food]];
$request=$key();
$deny(fn()=>(new Finance($db,'r'))->settleCash($input,$key()),'no finance permissions');
$deny(fn()=>(new Finance($db,'b'))->settleCash($input,$key()),'other club cannot settle');
$wrong=$input;$wrong['returned']='0.01';
$deny(fn()=>$f->settleCash($wrong,$key()),'one cent discrepancy');
foreach([['proofConfirmed',''],['legalName',''],['tax','19'],['serviceDate','not-a-date']]as[$k,$v]){
 $bad=$input;$bad['rows'][1][$k]=$v;
 $deny(fn()=>$f->settleCash($bad,$key()),'invalid artist receipt '.$k);
}
$bad=$input;$bad['rows'][2]['entry']='missing';
$deny(fn()=>$f->settleCash($bad,$key()),'last line fails after document generation');
foreach(['contacts','finance_entries','finance_internal_movements','finance_allocations','document_links']as$table)
 $check(!$db->query("SELECT COUNT(*) FROM ".$table)->fetchColumn(),'rollback '.$table);
$result=$f->settleCash($input,$request);
$check($result['paid']===90000&&$result['returned']===0&&count($result['details'])===3,'100 + 500 + 300 in one settlement');
$check($f->transactionDetail($id)['remaining_cents']===0&&!$f->cashBankChoices()['withdrawal'],'bank source used once');
$check((int)$db->query('SELECT COUNT(*) FROM finance_internal_movements')->fetchColumn()===1&&
 (int)$db->query('SELECT SUM(cents) FROM finance_allocations')->fetchColumn()===90000,'single transfer and only three expenses');
$check((int)$db->query("SELECT SUM(cents) FROM finance_transactions WHERE account_id<>'".$bank."'")->fetchColumn()===0,'event cash balances to zero');
$docs=new Documents($db,'a');
foreach($result['details']as$i=>$d){
 $e=$f->entry($d['entry']);$position=$f->positions('entry',$d['entry'])[0];
 $check($e['payment_state']==='paid'&&(int)$e['amount_cents']===[10000,50000,30000][$i],'paid in full '.$i);
 $check((int)$position['tax_rate']===[19,0,7][$i]&&$position['input_tax']===['unknown','none','unknown'][$i],'independent tax and deduction '.$i);
 $check($position['account_code']===['63100','59000',''][$i],'manual allocation or deferred '.$i);
}
$d=$result['details'][1];
$check(str_starts_with($docs->file($d['document'])['bytes'],'%PDF-'),'stored artist receipt PDF');
$check((new InvoiceApprovals($db,'a'))->state($d['entry'])['original_count']===0,'unsigned copy is not supplier evidence');
$deny(fn()=>(new Documents($db,'b'))->file($d['document']),'foreign receipt protected');
$deny(fn()=>$f->settleCash($input,$request),'duplicate form');
$deny(fn()=>$f->settleCash($input,$key()),'duplicate withdrawal');
$own=['proof'=>'own','issuer'=>'Test Kasse','receipt'=>'EB-4','reason'=>'Original trotz Nachfrage nicht erhältlich','legalName'=>'Test Handel','name'=>'Test Handel','amount'=>'10','tax'=>'0']+$paper+$food;
$cash=$f->createAccount('Andere Kasse','cash','100',$day);
$other=['withdrawal'=>'','advance'=>'15','returned'=>'5','source'=>$cash,'target'=>$result['account'],'rows'=>[$own]]+$input;
$bad=$other;unset($bad['rows'][0]['reason']);
$deny(fn()=>$f->settleCash($bad,$key()),'own voucher requires explanation');
$r=$f->settleCash($other,$key());$detail=$r['details'][0];
$check($r['paid']===1000&&$r['returned']===500&&$detail['document']===(new DocumentRecords($db,'a'))->expenseEvidence($detail['entry'])['voucher'],'cash return and linked internal voucher');
$open=$f->createEntry(['kind'=>'expense','description'=>'Frühere Rechnung','category'=>'rooms','counterparty'=>'Test Laden','document_date'=>'2025-08-02','due_date'=>$day,'amount'=>'25'],$key());
$payment=['entry'=>$open,'version'=>1,'date'=>$day,'event'=>'Markt','amount'=>'25'];
$single=['amount'=>'5','contact'=>'once','name'=>'Kiosk','description'=>'Kopierpapier','receipt'=>'F-4','tax'=>'19','category'=>'office','sphere'=>'1','account'=>'68150']+$base;
$mix=['advance'=>'30','returned'=>'0','rows'=>[$payment,$single]]+$other;
$bad=$mix;$bad['rows'][0]['version']=0;
$deny(fn()=>$f->settleCash($bad,$key()),'stale existing receipt');
$bad=$mix;$bad['rows'][1]['account']='18000';
$deny(fn()=>$f->settleCash($bad,$key()),'no bank account as expense');
$check($f->entry($open)['status']==='open','existing receipt unchanged after rejected split');
$count=(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn();
$r=$f->settleCash($mix,$key());
$check($r['details'][0]['entry']===$open&&$f->entry($open)['status']==='paid'&&(int)$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===$count+1,'existing receipt and one new receipt');
$check(!$db->query("SELECT COUNT(*) FROM contacts WHERE name='Kiosk'")->fetchColumn(),'one-off recipient stays off the contact list');
$check($f->entry($r['details'][1]['entry'])['counterparty']==='Kiosk','one-off name on receipt');
