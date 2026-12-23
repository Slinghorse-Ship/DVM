<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\Database;
use Kulturhus\Verein\Registry;
use Kulturhus\Verein\Finance;
use Kulturhus\Verein\ExpenseReimbursements;

$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);
$ok=0;function ok(bool $value,string $label):void{global $ok;if(!$value)throw new RuntimeException($label);++$ok;echo "PASS $label\n";}
$db->exec("INSERT INTO clubs VALUES('club','Testverein');INSERT INTO actors(id,club_id,role) VALUES('treasurer','club','treasurer');INSERT INTO finance_accounts VALUES('bank','club','Vereinskonto','offline',100000,'2026-01-01')");
$contact=bin2hex(random_bytes(16));$db->prepare("INSERT INTO contacts(id,club_id,kind,name,email,address) VALUES(?,?,?,?,?,?)")->execute([$contact,'club','person','Mitglied Beispiel','member@example.invalid','Vereinsweg 1']);$membership=bin2hex(random_bytes(16));$db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES(?,?,?,?,?,?)")->execute([$membership,'club',$contact,'M-1','aktiv','2026-01-01']);
$finance=new Finance($db,'treasurer');$entry=$finance->createEntry(['kind'=>'expense','description'=>'Bühnenteil privat gekauft','counterparty'=>'Lieferant GmbH','amount'=>'119.00','document_date'=>'2026-09-10','due_date'=>'2026-09-10','category'=>'inventory','notes'=>''],bin2hex(random_bytes(16)));
$service=new ExpenseReimbursements($db,'treasurer');$claim=$service->createForEntry($entry,$contact,'member',bin2hex(random_bytes(16)));$row=$service->forEntry($entry);ok($row!==null&&$row['state']==='open'&&$row['contact_name']==='Mitglied Beispiel','private advance creates an open reimbursement claim');ok($row['invoice_recipient_label']==='Mitglied','invoice recipient is retained');
$open=$finance->entriesPage(['kind'=>'expense','status'=>'open'])['rows'];
$advances=$finance->receiptAdvances($open);
ok(count($advances)===1&&$advances[$entry]['contact_name']===$row['contact_name']&&$advances[$entry]['state']==='open','receipt list distinguishes open private advances');
ok(!$finance->receiptAdvances([]),'no advance for empty selection');
require_once __DIR__.'/../native/bootstrap.php';
require_once __DIR__.'/../src/Web/View.php';
$render=static function()use($finance):string{
    $_SESSION=['actor'=>'treasurer','csrf'=>'Synthetic'];
    $_GET=['view'=>'finance','tab'=>'receipts','kind'=>'expense','status'=>'open'];$_POST=[];
    $view='finance';$tab='receipts';$accountRows=$finance->accounts();
    ob_start();try{require __DIR__.'/../views/Finance/Accounting/finance-table.php';return ob_get_contents();}finally{ob_end_clean();}
};
$html=$render();
ok(str_contains($html,'data-receipt-advance')&&str_contains($html,'#reimbursement')&&str_contains($html,'Erstattung offen')&&str_contains($html,'Mitglied Beispiel')&&!str_contains($html,'Bereits zugeordnet'),'pending advance shows the person and a direct link instead of a misleading zero allocation');
$tx=$finance->createTransaction(['account'=>'bank','booked_on'=>'2026-09-10','direction'=>'expense','amount'=>'119.00','counterparty'=>'Mitglied Beispiel','description'=>'Erstattung Bühnenteil'],bin2hex(random_bytes(16)));$finance->allocate($tx,1,$entry,1,'119.00',bin2hex(random_bytes(16)));$db->exec("UPDATE finance_reimbursement_claims SET state='approved' WHERE id='$claim'");$txDetail=$finance->transactionDetail($tx);$service->linkPaid($claim,1,$tx,(int)$txDetail['version'],bin2hex(random_bytes(16)));$row=$service->forEntry($entry);ok($row['state']==='paid'&&$row['paid_transaction_id']===$tx,'assigned reimbursement transaction closes the claim');
try{$service->createForEntry($entry,$contact,'club',bin2hex(random_bytes(16)));throw new RuntimeException('conflicting claim accepted');}catch(DomainException){ok(true,'conflicting reimbursement claim is rejected');}
ok(!$finance->receiptAdvances($finance->entriesPage(['kind'=>'expense'])['rows']),'settled claim leaves the pending list');
$picker=new \Kulturhus\Verein\ReimbursementCommands($db,'treasurer');
$one=$picker->members();
ok($one===$picker->members('',1,true),'a short member preview retains the exact count');
ok(count($one['rows'])===1 && array_keys($one['rows'][0])===['id','name','version']
    && $one===$picker->members('BEISPIEL') && $one===$picker->members($contact),'member selection keeps the exact row and supports name or id');
$none=['rows'=>[],'count'=>0,'page'=>1,'pages'=>1];
ok($picker->members('missing')===$none && $picker->members('missing',20)===$none,'empty member selection retains page one');
for($i=2;$i<=23;$i++){
    if($i===21)ok($picker->members('',1,true)===$picker->members(),'twenty members still fit on one complete page');
    $id=bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO contacts(id,club_id,kind,name,email,address) VALUES(?,?,?,?,?,?)")
        ->execute([$id,'club','person',sprintf('Test %02d',$i),'','']);
    $db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES(?,?,?,?,?,?)")
        ->execute([bin2hex(random_bytes(16)),'club',$id,'M-'.$i,'aktiv','2026-01-01']);
}
$first=$picker->members('Test');
$last=$picker->members('Test',99);
ok($first['count']===22 && $first['pages']===2 && count($first['rows'])===20 && $last['page']===2
    && array_column($last['rows'],'name')===['Test 22','Test 23']
    && $picker->members()['count']===23,'first page totals and clamped last member page agree');
$preview=$picker->members('',1,true);
ok($preview['rows']===$picker->members()['rows']&&$preview['count']===null&&$preview['pages']===null,
 'the unfiltered receipt offers the same first twenty without a full count');
ok($first===$picker->members('Test',1,true)&&$last===$picker->members('Test',99,true),
 'search and explicit page selection retain totals and page boundaries');
echo "$ok reimbursement checks passed\n";
