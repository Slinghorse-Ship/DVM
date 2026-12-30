<?php declare(strict_types=1);
use Kulturhus\Native\Shared\Db;
use Kulturhus\Native\TestSupport;
use Kulturhus\Verein\{ContributionInvoices,ContributionReminders,Finance,Iban};
use Kulturhus\Verein\Finance\Contributions\ContributionMailPolicy;

/** Real independent MySQL connections, local bank fixture and captured messages only. */
function dailyContributionReminders(PDO $db,Finance $finance,string $account,string $day,callable $run,callable $check):void
{
    // The annual test invoice was issued on the actual approval day.
    // Settle it so the due reminders below never depend on the clock.
    $year=(int)substr($day,0,4);
    $prior=Db::run($db,"SELECT entry_id FROM member_dues_people WHERE club_id='jobs-a' AND contact_id='payer' AND year=?",[$year])->fetchColumn();
    $entry=$finance->entry($prior);
    $finance->recordPayment($prior,(int)$entry['version'],$account,$entry['document_date']);
    $actor='jobs-admin';
    $origin='jobs-a';
    $policy=new ContributionMailPolicy($db,$actor);
    $hash=hash('sha256','iban:'.Iban::normalize('DE89370400440532013000'));
    Db::run($db,"INSERT INTO bank_account_mappings VALUES(?,'daily-sync','fints','PRODUCTION',?,?,'Fixture',?,?)",
        [$origin,$hash,$account,$actor,gmdate('c')]);
    Db::run($db,"INSERT INTO fints_sync_runs(club_id,id,mapping_id,window_key,state,started_at,finished_at)
        VALUES(?,'daily-read','daily-sync','fixture','complete',?,?)",[$origin,gmdate('c',time()-60),gmdate('c')]);
    $manual=$policy->state();
    $check($manual['available']&&!$manual['automatic']&&!$manual['active'],
        'a working bank connection alone gives no automatic delivery approval');
    $policy->save(true,0);
    $readCount=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $start=$readCount();
    $version=$policy->activeVersion($origin);
    $reads=$readCount()-$start;
    $check($version===1&&$reads>0&&$reads<=5,'current automatic grant with bank and actor uses at most five selects');
    $db->beginTransaction();
    try{
        Db::run($db,"DELETE FROM club_settings WHERE club_id=? AND section='bank'",[$origin]);
        $check($policy->activeVersion($origin)===null,'a missing invoice account disables the saved grant immediately');
    }finally{$db->rollBack();}
    $check($policy->activeVersion($origin)===1,'the restored account is rechecked on the next decision');
    $orders=[];
    foreach(['busy','free','other','paid'] as $name){
        $id='daily-'.$name;
        Db::run($db,"INSERT INTO contacts(id,club_id,kind,name,email,address) VALUES(?,?,'person',?,?,'Testweg 1, 00000 Musterort')",
            [$id,$origin,$id,$id.'@example.invalid']);
        Db::run($db,"INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES(?,?,?,?,'aktiv',?)",
            ['m-'.$id,$origin,$id,$id,$day]);
        $orders[$name]=$finance->createAnnualContribution($id,$year,'',$day);
        (new ContributionInvoices($db,$actor))->issue($orders[$name]);
    }
    $finance->recordPayment($orders['paid'],(int)$finance->entry($orders['paid'])['version'],$account,$year.'-02-01');
    $today=$year.'-04-04';
    $other=TestSupport::db();
    $worker=new ContributionReminders($db,$actor);
    $mail=[];
    $send=static function(string $purpose,array $message)use(&$mail):bool{
        if($purpose==='reminders')$mail[]=$message['to'];
        return true;
    };
    $selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $before=$selects();
    $empty=$worker->scheduledReminders($origin,$year.'-01-15',1);
    $count=$selects()-$before;
    $check($empty['queued']===0&&$count>0&&$count<=6,'no reminder before due date and no manual preview history read');
    $other->beginTransaction();
    try{
        foreach(['busy','paid'] as $name)Db::run($other,'SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE',
            [$origin,$orders[$name]])->fetch();
        $result=$run($send,['today'=>$today])['contributions'];
        $check($result['status']==='retry'&&$result['blocked']===1&&$result['queued']===2&&$result['sent']===2
            &&in_array('daily-free@example.invalid',$mail,true)&&in_array('daily-other@example.invalid',$mail,true)
            &&!$db->inTransaction(),'locked overdue reminder stays due, locked paid entry is ignored and both free payers receive their reminders');
        $check(!str_contains(json_encode($result,JSON_THROW_ON_ERROR),'@')&&
            Db::run($db,"SELECT status FROM native_daily_jobs WHERE club_id=? AND job='contributions' AND day=?",[$origin,$today])->fetchColumn()==='retry',
            'unfinished daily work retains only anonymous counts and can resume today');
    }finally{if($other->inTransaction())$other->rollBack();}
    $resume=$run($send,['today'=>$today])['contributions'];
    $repeat=$run($send,['today'=>$today])['contributions'];
    $check($resume['status']==='completed'&&$resume['queued']===1&&$resume['sent']===1&&$mail[2]==='daily-busy@example.invalid'
        &&count(array_unique($mail))===3&&count($mail)===3&&$repeat['status']==='already_completed'&&!$repeat['sent'],
        'recovery processes only the formerly locked reminder and duplicate runs send nothing');
    $next=$run($send,['today'=>$year.'-04-05'])['contributions'];
    $check($next['status']==='completed'&&!$next['queued']&&count($mail)===3,'existing reminder cycle prevents a second notification');
    // Next cycle still needs the previous deliveries to enforce the contact interval.
    $later=$year.'-05-10';
    $other->beginTransaction();
    try{
        $held=Db::run($other,"SELECT id FROM contribution_deliveries
            WHERE club_id=? AND type='reminder' AND scheduled_for=? AND status='sent' FOR UPDATE",
            [$origin,$today])->fetchAll();
        $busy=$worker->scheduledReminders($origin,$later,1);
        $check(count($held)===3&&$busy['status']==='retry'&&$busy['blocked']===3&&!$busy['queued']
            &&!$db->inTransaction(),'locked previous deliveries defer every later reminder without losing the retry');
    }finally{$other->rollBack();}
    $before=$selects();
    $laterRun=$worker->scheduledReminders($origin,$later,1);
    $reads=$selects()-$before;
    $check($laterRun['status']==='completed'&&$laterRun['queued']===3&&!$laterRun['blocked']
        &&$reads>0&&$reads<=58,'three next-cycle reminders recheck originals and authorisation within 58 selects');
    $check(!$worker->scheduledReminders($origin,$later,1)['queued']&&count($mail)===3,
        'repeated preparation leaves each new cycle pending once without calling the transport');
    $policy->save(false,1);
}
