<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\Finance;
$db=TestSupport::db();
SchemaRegistry::install($db);
$db->exec("INSERT INTO clubs VALUES('quick-test','Sample');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('quick-admin','quick-test','member',1)");
$f=new Finance($db,'quick-admin');
$key=fn()=>bin2hex(random_bytes(16));
$cash=$f->createAccount('Prüfkasse '.$key(),'cash','1000','2025-01-01');
$src=fn($d,$amt='12.34')=>$f->createTransaction(['account'=>$cash,'booked_on'=>$d,'amount'=>$amt,'direction'=>'expense','counterparty'=>'Testlieferant','description'=>'Test Druckkosten'],$key());
$rec=fn($d,$amt='12.34',$code='66000',$sphere='3')=>$f->createEntry(['kind'=>'expense','description'=>'Testdruck','category'=>'culture','counterparty'=>'Testlieferant','document_date'=>$d,'due_date'=>$d,'positions'=>[['description'=>'Druck','amount'=>$amt,'sphere'=>$sphere,'account'=>$code,'tax_rate'=>'0','input_tax'=>'none']]],$key());
$expect=static function($ok,$msg){if(!$ok)throw new Exception($msg);};
$deny=static function($fn) {try{$fn();}catch(DomainException $ex){return;}throw new Exception('Should have been rejected');};
$a=$src('2025-01-01');$e=$rec('2025-01-01');
$pending=$f->cashCloseChecks($cash,'2025-02-01');
$expect($pending['pending']===1&&$pending['next']===$a,'pending');
$save=fn($tx,$item,$amt='12.34',$ver=1)=>$f->quickAllocate($tx,$ver,$item,1,$amt,$key());
$deny(fn()=>$save($a,$e,'12.30'));$deny(fn()=>$save($a,$e,'12.34',99));
$deny(fn()=>$f->closeCashbook($cash,'2025-01-01','987.66'));
$save($a,$e);
$deny(fn()=>$save($a,$e));
$expect($f->entry($e)['payment_state']==='paid'&&$f->transactionDetail($a)['remaining_cents']===0,'paid');
$expect(!$f->cashCloseChecks($cash,'2025-02-01')['pending'],'cleared');
$f->closeCashbook($cash,'2025-01-01','987.66');
$expect($f->cashCloseChecks($cash,'2025-01-01')===[],'closed');
$denied=$f->transactionDetail($a);$denied['remaining_cents']=1234;$deny(fn()=>$f->checkQuickSource($denied));
echo "cash OK ";
$b=$src('2025-02-01');$expect(!$f->recurringPosting($f->transactionDetail($b)),'single');
$e2=$rec('2025-02-01');$save($b,$e2);
$c=$src('2025-03-01','24.83');$t=$f->transactionDetail($c);$prev=$f->recurringPosting($t);
$expect($prev&&$prev['position']['account']==='66000'&&$prev['position']['amount']==='24.83'&&count($prev['examples'])===2,'suggestion');
echo "recurring OK ";
$bad=$rec('2025-03-01','24.83','','3');$deny(fn()=>$save($c,$bad,'24.83'));
$e3=$rec('2025-03-01','24.83','66000','1');
$expect($f->matchPosting($f->entry($bad))['problems']!==[],'missing');
$save($c,$e3,'24.83');$d=$src('2025-04-01');
$expect(!$f->recurringPosting($f->transactionDetail($d)),'conflict');
$e4=$rec('2025-04-01','16.34');$deny(fn()=>$save($d,$e4));
$f->allocate($d,1,$e4,1,'10.00',$key());
$expect($f->entry($e4)['remaining_cents']===634&&$f->transactionDetail($d)['remaining_cents']===234,'partial');
$deny(fn()=>$save($d,$e4,'2.34',2));
echo "incomplete, stale, duplicate, conflict, partial OK ";
$other=$src('2025-04-03','36.41');
$e5=$rec('2025-04-03','36.41','66000','9');
$deny(fn()=>$save($other,$e5,'36.41'));
$f->allocate($other,1,$e5,1,'36.41',$key());
$report=$f->cashCloseChecks($cash,'2025-04-30');
$expect($report['pending']===1&&count($report['checks'])===1&&$report['checks'][0]['id']===$e5,'separate financial checks');
$registry=new \Kulturhus\Verein\Registry($db,'quick-admin');
$member=$registry->saveContact(null,0,'person','Synthetic Member','','');
$registry->addMembership($member,'','aktiv','2025-01-01',false);
$declared=json_encode(['basis'=>'club_statement','through'=>2025,'years'=>[2025=>[$member]]],JSON_THROW_ON_ERROR);
$db->prepare("INSERT INTO club_settings VALUES('quick-test','dues_history',?,1,UTC_TIMESTAMP())")->execute([$declared]);
$prior=$f->memberPaymentStates([$member],2025)[$member];
$expect($prior['state']==='paid'&&$prior['historical']&&!$prior['voucher'],'historical settlement without a voucher');
$expect(!$f->memberPaymentStates([$member],2024),'no settlement before joining');
$deny(fn()=>$f->createAnnualContribution($member,2025,''));
// A payer may occur more than once. Identical names must not merge payment choices.
$db->beginTransaction();
try{
    foreach(['payer-a','payer-b','child-a','payer-hidden'] as $person){
        $db->prepare("INSERT INTO contacts(club_id,id,kind,name) VALUES('quick-test',?,'person','Synthetic Twin')")->execute([$person]);
        $db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
            VALUES(?,'quick-test',?,?,'aktiv','2025-01-01')")->execute(['m-'.$person,$person,'n-'.$person]);
    }
    $db->exec("UPDATE contacts SET archived_at=UTC_TIMESTAMP() WHERE id='payer-hidden' AND club_id='quick-test'");
    $db->exec("INSERT INTO member_families(club_id,id,name,payer_contact_id) VALUES
        ('quick-test','f2','Family','payer-a'),('quick-test','f1','Family','payer-a'),('quick-test','f3','Family','payer-hidden')");
    $db->exec("INSERT INTO member_family_people(club_id,contact_id,family_id) VALUES
        ('quick-test','payer-a','f1'),('quick-test','child-a','f1')");
    $visible=$f->duesPayers();
    $expect($visible===$f->duesPayers(true),'displayed choices and locked choices match including keys and rates');
    $twins=array_filter($visible,static fn($p)=>$p['name']==='Synthetic Twin');
    $expect(array_values(array_map(static fn($p)=>[$p['id'],$p['family_id']],$twins))===
        [['payer-a','f1'],['payer-a','f2'],['payer-b',null]],'all distinct family choices and independent payer in order');
}finally{$db->rollBack();}
$choices=array_filter($f->duesPayers(),fn($p)=>$p['id']===$member);
$choice=array_key_first($choices);$fee=(int)$choices[$choice]['amount_cents'];
$tx=$f->createTransaction(['account'=>$cash,'booked_on'=>'2025-05-01','direction'=>'income','amount'=>$f::decimal($fee+100),
    'counterparty'=>'Synthetic Member','description'=>'Test Mitgliedsbeitrag 2025'],$key());
$f->assignAnnualPayment($tx,1,$choice,'2025',$key(),$f::decimal($fee),true,true);
$payment=$f->transactionDetail($tx);$gift=$f->contributionRemainder($payment);
$expect($payment['remaining_cents']===100&&$gift['id']===$member&&$gift['paid']===$fee,'remainder is still open');
$donate=fn($proof,$confirm)=>$f->donateContributionRemainder($tx,(int)$payment['version'],$proof,$key(),$confirm);
$deny(fn()=>$donate($gift['proof'],false));
$deny(fn()=>$donate('stale',true));
$donation=$donate($gift['proof'],true);
$deny(fn()=>$donate($gift['proof'],true));
$expect($f->transactionDetail($tx)['remaining_cents']===0&&count($f->allocations($tx,true))===2,'one payment with two allocations');
$expect($f->entry($gift['entry'])['amount_cents']===$fee&&$f->entry($gift['entry'])['payment_state']==='paid','contribution unchanged');
$expect($f->donationContact('entry',$donation)['id']===$member&&$f->entry($donation)['amount_cents']===100&&
    $f->positions('entry',$donation)[0]['account_code']==='40500','confirmed donor and amount');
require_once dirname(__DIR__).'/src/Documents/AnnualDonations.php';
$overview=new \Kulturhus\Verein\AnnualDonations($db,'quick-admin');
$year=$overview->finance()[$member.'/2025'];
$expect(count($year['rows'])===1&&$year['money']===100&&$year['total']===100&&$year['pending']===100,'annual overview excludes dues without a confirmed deduction');
$expect($year['unclaimed'][0]['source_id']===$donation,'annual overview points to the exact gift');
$taxSetting=$db->prepare("INSERT INTO club_settings VALUES('quick-test','tax',?,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE payload=VALUES(payload)");
foreach(['no'=>0,'yes_pending_notice'=>$fee,'yes'=>$fee] as $status=>$expectedFee){
    $taxSetting->execute([json_encode(['membership_deductible'=>$status],JSON_THROW_ON_ERROR)]);
    $checked=$overview->finance()[$member.'/2025'];
    $summary=$overview->financeIndex()[$member.'/2025'];
    $expect($summary===array_replace($checked,['rows'=>[]]),'annual index retains all totals, claims and exact source links without PDF details');
    $expect($checked['dues']===$expectedFee&&$checked['total']===$expectedFee+100&&$checked['pending']===100,'eligible dues and gift balances remain distinct');
}
$real=$f->memberPaymentStates([$member],2025)[$member];
$expect($real['state']==='paid'&&!$real['historical']&&$real['voucher'],'payment evidence takes precedence');
$numbers=array_column($checked['rows'],'voucher','kind');
$expect($numbers['dues']===$real['voucher']&&$numbers['money']!==$real['voucher']&&$numbers['money'],'distinct gift and membership vouchers');
$deny(fn()=>$overview->financePdf($member,'2024'));
$deny(fn()=>$overview->own());
$postal=\Kulturhus\Verein\DonationForms::donorAddress(['name'=>'Synthetic Member','address'=>'Testweg 1, 12345 Testort']);
$expect($postal==="Synthetic Member\nTestweg 1\n12345 Testort",'postal formatting preserves contact data');
// Two different households have both a namesake payer and a namesake relative.
foreach (['a','b'] as $suffix) {
    foreach (['adult'=>'Paula Becker','child'=>'Max Winter'] as $kind=>$name) {
        $person=$kind.'-'.$suffix;
        $db->prepare("INSERT INTO contacts(club_id,id,kind,name) VALUES('quick-test',?,'person',?)")->execute([$person,$name]);
        $db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
            VALUES(?,'quick-test',?,?,'aktiv','2025-01-01')")->execute(['m-'.$person,$person,'n-'.$person]);
    }
    $db->prepare("INSERT INTO member_families(club_id,id,name,payer_contact_id) VALUES('quick-test',?,'Family',?)")
        ->execute(['family-'.$suffix,'adult-'.$suffix]);
    foreach (['adult','child'] as $kind) {
        $db->prepare("INSERT INTO member_family_people(club_id,contact_id,family_id) VALUES('quick-test',?,?)")
            ->execute([$kind.'-'.$suffix,'family-'.$suffix]);
    }
}
$options=$f->duesPayers();
$twins=array_filter($options,static fn($row)=>$row['name']==='Paula Becker');
$expect(count($twins)===2&&count(array_unique(array_column($twins,'amount_cents')))===1,'same name and family fee');
$chosen=array_key_last($twins);
$fee=(int)$twins[$chosen]['amount_cents'];
foreach (['Paula Becker'=>7,'Max Winter'=>6] as $name=>$score) {
    $tx=$f->createTransaction(['account'=>$cash,'booked_on'=>'2025-05-02','direction'=>'income','amount'=>Finance::decimal($fee),
        'counterparty'=>$name,'description'=>'Beitrag 2025'],$key());
    $hints=$f->duesHints($f->transactionDetail($tx),$options);
    $expect(array_column($hints['names'],'score')===[$score,$score],'two equally strong matches');
    try {
        $f->assignAnnualPayment($tx,1,$chosen,'2025',$key(),Finance::decimal($fee),false,true);
        throw new RuntimeException('ambiguous quick match accepted');
    } catch (DomainException $e) {
        $expect(str_contains($e->getMessage(),'Name und Beitragsjahr'),'ambiguity rejected by the name check');
    }
    $expect(!$f->allocations($tx,true)&&$f->transactionDetail($tx)['remaining_cents']===$fee,'still unallocated');
}
$f->assignAnnualPayment($tx,1,$chosen,'2025',$key());
$covered=$db->query("SELECT contact_id FROM member_dues_people WHERE club_id='quick-test' AND year=2025
    AND contact_id IN ('adult-a','adult-b','child-a','child-b') ORDER BY contact_id")->fetchAll(PDO::FETCH_COLUMN);
$expect($covered===['adult-b','child-b']&&count($f->allocations($tx,true))===1&&$f->transactionDetail($tx)['remaining_cents']===0,
    'only the explicitly selected second household is paid');
$payment=$f->allocations($tx,true)[0];
$receipt=$payment['entry_id'];
$positions=$f->positions('entry',$receipt);
$history=$f->positionHistory('entry',$receipt);
$expect(count($history)===1 && count($positions)===1 && (int)$positions[0]['gross_cents']===$fee
    && $positions[0]['account_code']==='40000' && $positions[0]['sphere']==='1','one correct posting');
$before=json_decode($history[0]['previous_positions'],true,flags:JSON_THROW_ON_ERROR);
$after=json_decode($history[0]['next_positions'],true,flags:JSON_THROW_ON_ERROR);
$expect(count($before)===1 && $before[0]['account_code']==='' && (int)$before[0]['gross_cents']===$fee
    && count($after)===1 && $after[0]['account_code']==='40000' && (int)$after[0]['gross_cents']===$fee,
    'original amount and classification history preserved');
echo "ambiguous payer and relative rejected, second family paid OK ";
echo "PASS\n";
