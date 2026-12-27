<?php declare(strict_types=1);

use Kulturhus\Native\Pos\{ReportMail,Reports,PayoutFile};
use Kulturhus\Native\Shared\Db;

// Only the injected reader below supplies messages. No actual mailbox or payment transport.
$receiveMail=static function(array $messages)use($mailService,$testVaultKey):array{
    $originalEnv=[];
    foreach(['APP_URL'=>'https://example.invalid','APP_ENV'=>'fixture','VEREIN_MODE'=>'fixture','KULTURHUS_LOCAL_DEMO'=>'0','KULTURHUS_DISABLE_MAIL'=>'0']as$k=>$v){
        $originalEnv[$k]=getenv($k);putenv($k.'='.$v);
    }
    $path=tempnam(dirname(getenv('KH_NATIVE_TEST_CONFIG')),'sumup-test-key');
    $originalEnv['KH_NATIVE_PRIVATE_KEY_FILE']=getenv('KH_NATIVE_PRIVATE_KEY_FILE');
    file_put_contents($path,$testVaultKey);chmod($path,0600);putenv('KH_NATIVE_PRIVATE_KEY_FILE='.$path);
    try{
        return $mailService->fetch(static function($config,$validity,$last)use($messages){
            if(!$messages)check($last===5&&$validity===12,'report mailbox cursor advanced once');
            return ['uidvalidity'=>12,'messages'=>$messages];
        });
    }finally{
        unlink($path);
        foreach($originalEnv as$k=>$v)putenv($v===false?$k:$k.'='.$v);
    }
};
$mailFixture=static function(int $uid,string $from,string $subject,string $name,string $bytes):array{
    $raw="From: $from\r\nSubject: $subject\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=test-boundary\r\n\r\n"
        ."--test-boundary\r\nContent-Type: text/plain\r\n\r\nSynthetischer Bericht\r\n"
        ."--test-boundary\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"$name\"\r\n"
        ."Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($bytes))."--test-boundary--\r\n";
    return ['uid'=>$uid,'sender'=>$from,'subject'=>$subject,'original'=>$raw,'date'=>date('Y-m-d'),'attachments'=>[compact('name','bytes')]];
};
$payoutCsv="Auszahlungsdatum;Auszahlungsreferenz;Auszahlungsbetrag;Gebühren;Währung;Merchant Code\n$day;SUMTEST;5,62;0,08;EUR;$merchant\n";
$messages=[
    $mailFixture(1,'SumUp <reports@sumup.com>','Tagesabschlussbericht','Z-Bericht.zip',$bytes),
    $mailFixture(2,'reports@sumup.com','SumUp Auszahlungsbericht','payout.csv',$payoutCsv),
    $mailFixture(3,'forward@example.invalid','Fwd: SumUp Auszahlung','original.csv',$payoutCsv),
    $mailFixture(4,'reports@sumup.com','SumUp Auszahlung','payout.csv',str_replace($merchant,'WRONG',$payoutCsv)),
    $mailFixture(5,'reports@sumup.com','SumUp Auszahlung','payout.csv','Unreadable,synthetic'),
];
$mailConfig=ReportMail::connect($db,'cashier','pos-club',$desk->config()['report_mailbox']);
check(!$mailConfig->candidate(['from'=>'reports@sumup.com.example.invalid','subject'=>'Z-Bericht'],'Z-Bericht.pdf'),'similar domain cannot route mail to the register');
check(!$mailConfig->candidate(['from'=>'SumUp <sender@example.invalid>','subject'=>'Z-Bericht'],'Z-Bericht.pdf'),'display name alone is not a SumUp sender');
check(!$mailConfig->candidate(['from'=>'reports@sumup.com','subject'=>'SumUp Rechnung'],'Rechnung.pdf'),'ordinary invoice keeps its original import path');
check(ReportMail::connect($db,'other-cashier','pos-club',$desk->config()['report_mailbox'])===null,'foreign cashier cannot collect reports');
$ledger=static fn()=>array_map(static fn($table)=>$db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
    ['finance_transactions','finance_entries','pos_statement','documents']);
$prior=$ledger();
$received=$receiveMail($messages);
check(($received['sumup']??0)===5&&$received['sumup_reports']===['assigned'=>3,'review'=>1],'first bounded batch separates Z and payout reports, wrong merchant stays for review');
check($received['new']===0&&$mailService->recent()===[]&&$prior===$ledger(),'invoice fetch cannot post, pay, close a day or invent a receipt even with separate automatic settlement enabled');
check(Db::run($db,'SELECT bytes FROM invoice_mail_originals WHERE club_id=? AND message_uid=?',['pos-club','12:1'])->fetchColumn()===$messages[0]['original'],'exact mail original linked to SumUp report');
check((int)$db->query("SELECT COUNT(*) FROM pos_reports WHERE merchant='MSYNTHETIC'")->fetchColumn()===2,'forwarded duplicates have one report');
$seen=$receiveMail([]);
check($seen['sumup_reports']===['assigned'=>0,'review'=>1]&&$ledger()===$prior,'unreadable report goes to review on next empty fetch without financial changes');
$reports=new Reports($desk);
$payoutId=$reports->batch(2,$payoutCsv,$day,'payout')[$day];
check($reports->download($payoutId)['bytes']===$payoutCsv&&count($review->payouts($merchant,$day,$clearing)['reported'])===1,'upload after mail is idempotent and keeps payout original');
check($review->payouts($merchant,$day,$clearing)['reported'][$payoutId],'payout linked by reference, amount and fee to same merchant and date');
reject(fn()=>$reports->batch(2,$payoutCsv,$day,'z'),'payout cannot be uploaded as a Z report');
reject(fn()=>$posting->post(2,$day,['report'=>$payoutId,'opening'=>'20','counted'=>'25','deposit'=>'0','expenses'=>'0','withdrawal'=>'0',
    'confirm'=>'1','snapshot'=>\Kulturhus\Native\Pos\Review::hash($after)]),'payout cannot stand in for closing evidence');
$pdf=new PayoutFile();
check($pdf->pdf("SumUp Auszahlungsbericht\nAuszahlungsdatum: $day\nAuszahlungsreferenz: SUMTEST\nAuszahlungsbetrag: 5,62 EUR\nGebühren: 0,08 EUR")
    &&$pdf->summaries('pdf')[$day]['items']['SUMTEST']===['net'=>562,'fees'=>8],'digital payout text is distinct from closing text');
check(!PayoutFile::compare($pdf->summaries('pdf')[$day]['items'],['SUMTEST'=>['net'=>560,'fees'=>8]]),'payout amount mismatch is never treated as proof');
$opaque="Betrag;Hinweis\n5,62;anderes Layout\n";
$otherDay=\Kulturhus\Verein\Finance::today();
reject(fn()=>$reports->batch(2,$opaque,$otherDay),'ambiguous upload requires explicit report type');
$manualId=$reports->batch(2,$opaque,$otherDay,'payout')[$otherDay];
check($reports->download($manualId)['bytes']===$opaque&&!$review->payouts($merchant,$otherDay,$clearing)['reported'][$manualId],
    'unknown payout upload preserved for manual review without automatic approval');
reject(fn()=>$reports->batch(2,$opaque,$otherDay,'z'),'same unknown upload cannot change evidence type');
