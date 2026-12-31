<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\Finance;
$db=TestSupport::db();
SchemaRegistry::install($db);
$db->exec("INSERT INTO clubs VALUES('history-test','Sample');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('test-admin','history-test','member',1)");
$f=new Finance($db,'test-admin',new DateTimeImmutable('2026-07-01'));
$key=fn()=>bin2hex(random_bytes(16));
$expect=static function($ok,$msg){if(!$ok)throw new Exception($msg);};
$deny=static function($fn){try{$fn();}catch(DomainException){return;}throw new Exception('Expected rejection');};
$account=$f->createAccount('Synthetic','offline','0','2024-12-01');
$id=$f->createEntry(['kind'=>'expense','description'=>'Test','category'=>'culture','counterparty'=>'Fixture','document_date'=>'2024-04-04','due_date'=>'2024-04-04','positions'=>[['description'=>'Test','amount'=>'20','sphere'=>'3','account'=>'66000','tax_rate'=>'0','input_tax'=>'none']]],$key());
$deny(fn()=>$f->recordPayment($id,1,$account,'2024-04-04','20'));
$f->confirmPastExpense($id,1,'Confirmed by fixture');
$expect($f->entry($id)['past_settled']&&$f->currentEntry($id)['remaining_cents']===0&&!$f->transactions(),'No fictional payment');
$historical=$f->entriesPage(['kind'=>'expense']);
$expect($historical['totals']===['income'=>0,'expense'=>2000,'allocated'=>0,'remaining'=>0,'net'=>-2000]
    && $historical['rows'][0]['past_settled'],'Historical confirmation clears remaining without inventing allocation');
$deny(fn()=>$f->confirmPastExpense($id,1,'Confirmed by fixture'));
$f->confirmPastExpense($id,2,'Reopen for test',true);
$expect($f->entry($id)['remaining_cents']===2000,'Reopen');
$expect($f->entriesPage(['kind'=>'expense'])['totals']['remaining']===2000,'Reopening restores the historical expense in the complete remaining total');
$make=fn()=>$f->createTransaction(['account'=>$account,'booked_on'=>'2025-02-01','direction'=>'income','amount'=>'39','counterparty'=>'Synthetic Past','description'=>'Beitrag 2025'],$key());
$t=$make();
$copy=$f->createEntry(['kind'=>'income','description'=>'Beitrag 2025','category'=>'culture','counterparty'=>'Synthetic Past','document_date'=>'2025-02-01','due_date'=>'2025-02-01','positions'=>[['description'=>'Test','amount'=>'39','tax_rate'=>'0']]],$key());
$deny(fn()=>$f->recordPayment($copy,1,$account,'2025-02-01','39'));
$expect(count($f->transactions())===1,'Manual duplicate prevented');
$form=['past_amount'=>'39','dues_year'=>'2025','past_type'=>'single','past_payer'=>'new','former_name'=>'Synthetic Past','confirm_past'=>'1','past_evidence'=>'Fixture statement'];
$deny(fn()=>$f->matchPastDues($t,1,$form,$key()));
$form['exit_year_confirmed']='1';
$entry=$f->matchPastDues($t,1,$form,$key());
$expect($f->entry($entry)['payment_state']==='paid'&&count($f->formerDuesRows(2025))===1&&!$f->duesPayers(),'Year only');
$catalogue=new \Kulturhus\Verein\Registry($db,'test-admin');
$empty=$catalogue->contactPage(['q'=>'No matching profile'],1,25,2025);
$expect(!$empty['rows'] && count($empty['dues']['former'])===1 && $empty['dues']['former'][0]['payment_state']==='paid',
    'Empty page preserves the confirmed former payer and payment without inventing a contact');
foreach(['all','current','members'] as $list){
    $page=$catalogue->contactPage(['list'=>$list],1,25,2025);
    $expect($page['dues']===$empty['dues'],'Confirmed former payment stays visible exactly once on '.$list);
    if($list==='all'){
        $expect($page['total']===1 && $page['rows'][0]['name']==='Synthetic Past'
            && $page['rows'][0]['member_status']==='kontakt' && $page['rows'][0]['member_number']===null,
            'Exit year alone creates one contact without inventing a membership');
    }else{
        $expect($page['total']===0 && $page['rows']===[],'Exit year alone does not create a member on '.$list);
    }
}

$deny(fn()=>$f->matchPastDues($t,1,$form,$key()));
$t=$make();
$deny(fn()=>$f->matchPastDues($t,1,$form,$key()));
$form['former_name']='Previous Person';
$form['former_start']='2021-01-03';$form['former_end']='2025-02-28';
$f->matchPastDues($t,1,$form,$key());
$expect(count($f->pastPayers(2025))===1&&!$f->pastPayers(2026),'Dates');
$receipt=$f->createEntry(['kind'=>'expense','description'=>'Synthetic room hire','category'=>'culture','counterparty'=>'Fixture','document_date'=>'2025-01-03','due_date'=>'2025-01-03','positions'=>[['description'=>'Test','amount'=>'42','sphere'=>'3','account'=>'66000','tax_rate'=>'0','input_tax'=>'none']]],$key());
$f->recordPayment($receipt,1,$account,'2025-01-03','42');
$records=new \Kulturhus\Verein\DocumentRecords($db,'test-admin');
$docs=new \Kulturhus\Verein\Documents($db,'test-admin');
$fields=['recipient'=>'Fixture','issuer'=>'Test Office','purpose'=>'Room hire for fixture','confirmed'=>'1','reason'=>'Duplicate requested but unavailable'];
$records->documentExpense($receipt,2,'missing',$fields);
$expect($records->expenseEvidence($receipt)['missing'],'Missing evidence retained');
$deny(fn()=>$records->documentExpense($receipt,2,'self-voucher',$fields));
$voucher=$records->documentExpense($receipt,3,'self-voucher',$fields);
$bytes=$docs->file($voucher)['bytes'];
$expect($voucher===$records->expenseEvidence($receipt)['voucher']&&str_starts_with($bytes,'%PDF-'),'Internal PDF');
$expect((new \Kulturhus\Verein\InvoiceApprovals($db,'test-admin'))->state($receipt)['original_count']===0,'Never a supplier original');
$expect($voucher===$records->documentExpense($receipt,4,'self-voucher',$fields),'Repeated voucher stays unique');
$deny(fn()=>$records->documentExpense($receipt,4,'self-voucher',array_replace($fields,['purpose'=>'Different use'])));
$expect(count($f->transactions())===3,'No additional transaction');
$db->beginTransaction();
$c=$db->prepare("INSERT INTO contacts(id,club_id,kind,name) VALUES(?,'history-test','person',?)");
$m=$db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on,ends_on) VALUES(?,'history-test',?,?,?,'2021-01-01',?)");
for($i=0;$i<502;$i++){
    $x=$key();$c->execute([$x,$i?'Sample '.hash('sha256',$x):'Expired Example']);
    $m->execute([$key(),$x,'T'.$i,$i?'aktiv':'ehemalig',$i?null:'2024-12-31']);
}
$s=$db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint) VALUES(?,'history-test',?,'2025-01-01','Expired Example','Beitrag 2025',3900,'manual',?,?)");
for($i=0;$i<1000;$i++)$s->execute([$key(),$account,$key(),hash('sha256',$key())]);
$db->commit();
$questions=fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
foreach(['2025'=>1000,'2023'=>0] as $year=>$count){
    $start=microtime(true);$before=$questions();$review=$f->possibleDues($account,'',(string)$year,false,200);
    $queries=$questions()-$before;
    $expect($review['total']===$count&&count($review['rows'])===min($count,20)&&empty($review['rows'][0]['hints']['names']),'Eligibility and paging');
    $expect($queries<100,'Unbounded queries');
    printf("%d results, %d queries, %.3f seconds\n",$count,$queries,microtime(true)-$start);
}
// Review only the visible suggestions. The payment form still needs every
// candidate, including ties, the family payer and unrelated alternatives.
$db->beginTransaction();
try{
    foreach(['Ada Muster','Bert Muster','Clara Muster','Doris Muster','Erik Muster','Zita Muster',
        'Nora Winter','Rene Sommer','Greta Frost'] as $i=>$label){
        $c->execute(['hint-'.$i,$label]);
        $m->execute([$key(),'hint-'.$i,'HINT-'.$i,'aktiv',null]);
    }
    $db->exec("INSERT INTO member_families(club_id,id,name,payer_contact_id) VALUES('history-test','winter','Winter','hint-6');
        INSERT INTO member_family_people(club_id,contact_id,family_id) VALUES('history-test','hint-6','winter'),('history-test','hint-7','winter')");
    $single=(int)array_values(array_filter($f->duesPayers(),fn($p)=>$p['id']==='hint-8'))[0]['amount_cents'];
    $insert=$db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint)
        VALUES(?,'history-test',?,'2025-04-01',?,'Pruefgruppe 2025',?,'manual',?,?)");
    foreach(['Zita Muster','Muster','Rene Sommer','Greta Frost','Greta Frost','Unbekannt'] as $i=>$name){
        $insert->execute(['case-'.$i,$account,$name,in_array($i,[1,3],true)?$single:137,$key(),hash('sha256',$key())]);
    }
    $db->prepare("INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key)
        VALUES(?,'history-test','case-4',?,10,?)")->execute([$key(),$copy,$key()]);
    foreach([true,false] as $all){
        $complete=$f->possibleDues($account,'Pruefgruppe','2025',$all);
        $compact=$f->possibleDues($account,'Pruefgruppe','2025',$all,1,true);
        $expected=$all?['case-0','case-1','case-2','case-3','case-4','case-5']:['case-0','case-1','case-2','case-3'];
        $expect(array_column($complete['rows'],'id')===$expected && array_column($compact['rows'],'id')===$expected,
            'A late strong name and a relative qualify but partial and unmatched amounts require all deposits');
        $expect($complete['counts']===$compact['counts'] && count($complete['states'][2025])>500
            && count($compact['states'][2025])<=6,'Only visible payer states are read in the overview');
        foreach($complete['rows'] as $i=>$row){
            $row['hints']['names']=array_slice($row['hints']['names'],0,3,true);
            $expect($row===$compact['rows'][$i],'The visible matches, balances, order and certainty remain identical');
        }
        $expect(count($complete['rows'][0]['hints']['names'])===6 && !$compact['rows'][0]['certain']
            && !$compact['rows'][1]['certain'] && $compact['rows'][3]['certain'],'Common names stay ambiguous and one exact full payment stays certain');
        $familyKey=array_key_first($compact['rows'][2]['hints']['names']);
        $expect($complete['choices'][$familyKey]['id']==='hint-6','A relative still suggests the responsible family payer');
    }

    // The ten-cent allocation and an internal transfer share one incoming
    // payment. A fully allocated neighbour must never be offered again.
    $db->prepare("INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key)
        VALUES(?,'history-test','case-5',?,137,?)")->execute([$key(),$copy,$key()]);
    $db->exec("INSERT INTO finance_accounts(id,club_id,name,kind,opening_cents,opened_on)
        VALUES('other-bank','history-test','Other bank','offline',0,'2025-01-01')");
    $db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint)
        VALUES('transfer-out','history-test','other-bank','2025-04-01','Own','Transfer',-127,'manual',?,?)")->execute([$key(),hash('sha256',$key())]);
    $db->prepare("INSERT INTO finance_internal_movements(club_id,id,outgoing_id,incoming_id,cents,reason,request_key,created_by,created_at)
        VALUES('history-test',?,'transfer-out','case-4',127,'Transfer',?,'test-admin','2025-04-01')")->execute([$key(),$key()]);
    $reviewRows=static fn()=>array_column($f->possibleDues($account,'Pruefgruppe','2025',true,1,true)['rows'],'remaining_cents','id');
    $expect(array_keys($reviewRows())===['case-0','case-1','case-2','case-3'],'Both full and combined consumption remove the exact payments');
    $db->exec("UPDATE finance_internal_movements SET voided_at='2025-04-02',void_reason='Correction'
        WHERE club_id='history-test' AND incoming_id='case-4'");
    $restored=$reviewRows();
    $expect($restored['case-4']===127&&!isset($restored['case-5']),'Only the released transfer returns to the review');
}finally{$db->rollBack();}
// Unrelated deposits before the first eligible row must not shift the
// selected payments. Exercise both the bounded preview and a larger shift.
$db->beginTransaction();
try{
    $selects=fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $before=$selects();
    $first=$f->possibleDues($account,'','2025',false,1);
    $regular=$selects()-$before;
    $last=$f->possibleDues($account,'','2025',false,99999);
    $otherDeposit=$db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint)
        VALUES(?,'history-test',?,'2025-05-01','Unrelated','Spende 2025',137,'manual',?,?)");
    foreach([2,23] as $extra){
        for($i=0;$i<$extra;$i++)$otherDeposit->execute([$key(),$account,$key(),hash('sha256',$key())]);
        $before=$selects();
        $shifted=$f->possibleDues($account,'','2025',false,1);
        $reads=$selects()-$before;
        $expect($shifted===$first,'Exclusions leave the first twenty actual payments and reasons unchanged');
        $expect($reads===$regular+($extra===2?0:1),'Only a large shift needs one extra selection');
        $expect($f->possibleDues($account,'','2025',false,99999)===$last,'Oversized pages retain every last payment after exclusions');
    }
}finally{$db->rollBack();}
$multi=$f->createTransaction(['account'=>$account,'booked_on'=>'2026-01-03','direction'=>'income','amount'=>'78','counterparty'=>'Fixture','description'=>'Mitgliedsbeitrag 2025 und 2026'],$key());
foreach(['2025','2026','2024'] as $y){
    $r=$f->possibleDues($account,$multi,$y,false);
    $expect($r['total']===($y==='2024'?0:1),'All stated dues years');
    if($r['total'])$expect($r['rows'][0]['hints']['multiple']&&!$r['rows'][0]['certain'],'No automatic choice for multiple years');
}
$selection=$db->query("SELECT id FROM finance_transactions WHERE counterparty='Expired Example' LIMIT 40")->fetchAll(PDO::FETCH_COLUMN);
$before=$questions();
$expect($f->matchRecordedTransactions($account,$selection)===0,'No invented allocations');
$expect($questions()-$before<100,'Unbounded bank matching');
$other=$f->createTransaction(['account'=>$account,'booked_on'=>'2026-01-02','direction'=>'income','amount'=>'11','counterparty'=>'Fixture','description'=>'Sonstiges'],$key());
$r=$f->possibleDues($account,'','',true);
$expect($r['total']===1002&&array_slice(array_column($r['rows'],'id'),0,2)===[$multi,$other],'Mixed first page');
$r=$f->possibleDues($account,'','',true,500);
$expect($r['page']===51&&count($r['rows'])===2,'Mixed last page');
$family=$db->query("SELECT contact_id FROM memberships WHERE club_id='history-test' AND status='aktiv' AND member_number IN ('T1','T2') ORDER BY contact_id DESC")->fetchAll(PDO::FETCH_COLUMN);
$familyForm=array_replace($form,['past_type'=>'family','past_payer'=>$family[0],'past_relative'=>$family[1],'past_amount'=>'78']);
$matched=$f->matchPastDues($multi,1,$familyForm,$key());
$linked=$db->prepare("SELECT contact_id FROM member_dues_people WHERE club_id='history-test' AND year=2025 AND entry_id=? ORDER BY contact_id DESC");
$linked->execute([$matched]);
$expect(count($family)===2&&$linked->fetchAll(PDO::FETCH_COLUMN)===$family,'Both covered contacts use one historical receipt');
$deny(fn()=>$f->matchPastDues($other,1,array_replace($familyForm,['past_amount'=>'11','past_payer'=>$family[1],'past_relative'=>$family[0]]),$key()));
$archiveKey=bin2hex(random_bytes(32));putenv('APP_SECRET='.$archiveKey);
$archive=new \Kulturhus\Verein\ContactArchive($db,'test-admin',\Kulturhus\Verein\ContactArchive::serverKey());
$archived=$key();$c->execute([$archived,'Other Archive']);
$archive->archive($archived,1,'Other Archive','Synthetic test','');
$deny(fn()=>$f->matchPastDues($other,1,array_replace($form,['former_name'=>'Archive, Other','past_amount'=>'11']),$key()));
$expect($archive->hasArchivedName(fn($name)=>$name==='Other Archive',1),'Archive name comparison');
$expect(!$archive->hasArchivedName(fn($name)=>$name==='Other Person',1),'Archive distinct name');
$deny(fn()=>$archive->hasArchivedName(fn($name)=>false,2));
$expect($archive->hasFormerName('archive other',1),'Indexed archive hit');
$expect(!$archive->hasFormerName('different name',1),'Indexed archive miss');
$deny(fn()=>$archive->hasFormerName('different name',2));
$db->prepare("UPDATE contact_archives SET ciphertext='invalid' WHERE contact_id=?")->execute([$archived]);
$deny(fn()=>$archive->hasFormerName('different name',1));
echo "PASS\n";
