<?php declare(strict_types=1);
require __DIR__.'/free-list-interface-browser-fixture.php';
$finance->saveAccountSettings($bank,0,true,'18000');
$profiles=[];foreach(['front','direct']as$app)foreach([true,false]as$js)foreach(['de','en']as$locale)$profiles[]=['tag'=>$app.'-'.($js?'js':'nojs').'-'.$locale,'app'=>$app,'js'=>$js,'locale'=>$locale];
$db->exec("INSERT INTO contacts(id,club_id,kind,name) VALUES ('report-auditor','own-list-club','person','Prüfperson');
    UPDATE actors SET contact_id='report-auditor' WHERE club_id='own-list-club' AND id='own-list-reader';
    INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
    VALUES('report-auditor','own-list-club','report-auditor','512','aktiv','2020-01-01')");
$db->exec("INSERT INTO pos_sales VALUES ('own-list-club','year-proof','year-shift','paid','{}',300,300,0,'year-test','hash','own-list-admin',1,
    '2023-12-31 22:50:00',JSON_OBJECT('created_at','2023-12-31T23:10:00+00:00','tax',JSON_ARRAY()));
    INSERT INTO pos_closings VALUES ('own-list-club','year-shift','own-list-admin',300,300,0,'',NULL,'{}','2023-12-31 23:30:00')");
// A second shift spans two pages and includes an older receipt via its closing.
$db->exec("INSERT INTO pos_sales WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<100)
    SELECT 'own-list-club',CONCAT('page-',LPAD(i,3,'0')),'page-shift','paid','{}',300,300,0,CONCAT('page-',i),
        'hash','own-list-admin',1,'2024-01-02',JSON_OBJECT('created_at','2024-01-02T09:00:00Z','tax',JSON_ARRAY()) FROM seq;
    INSERT INTO pos_sales VALUES ('own-list-club','linked-prior','page-shift','paid','{}',300,300,0,'linked-prior','hash',
        'own-list-admin',1,'2023-12-31',JSON_OBJECT('created_at','2023-12-31T22:00:00Z','tax',JSON_ARRAY()));
    INSERT INTO pos_closings VALUES ('own-list-club','page-shift','own-list-admin',30300,30300,0,'',NULL,'{}','2024-01-02 12:00:00')");
// The 2024 opening balance stays at €3. Both pagers now have a second page.
$reviewBank=$db->query("SELECT id FROM finance_accounts WHERE club_id='own-list-club' AND name LIKE 'Own current bank coding%'")->fetchColumn();
if(!$reviewBank)throw new RuntimeException('Missing review account');
for($i=1;$i<=42;$i++){
    $reviewEntry=$finance->createEntry(['kind'=>$i===42?'expense':'income','description'=>'Vereinsfest & Café '.$i,'counterparty'=>'Test '.$i,
        'amount'=>$i===42?'41':'1','category'=>'general','document_date'=>'2024-02-01','due_date'=>'2024-02-01'],bin2hex(random_bytes(16)));
    $finance->recordPayment($reviewEntry,1,$reviewBank,'2024-02-01');
}
// Report as projected from Pos\Settlement::post. The closing itself may be outside the review year.
$movement=$db->query("SELECT id FROM finance_transactions WHERE club_id='own-list-club' AND booked_on='2024-02-01' AND cents=100 ORDER BY id LIMIT 1")->fetchColumn();
if(!$movement)throw new RuntimeException('Missing payment');
$db->prepare("UPDATE pos_closings SET report_json=? WHERE club_id='own-list-club' AND shift_id='year-shift'")
    ->execute([json_encode(['groups'=>['3/43000'=>['gross'=>107,'tax'=>7],'4/44000'=>['gross'=>119,'tax'=>19]],
        'entries'=>[str_repeat('a',32)],'unassigned'=>74,'transfer'=>str_repeat('b',32),'private'=>'excluded-note'])]);
$db->prepare("INSERT INTO pos_closings VALUES ('own-list-club','other-year','own-list-admin',100,99,-1,?,NULL,?,'2025-01-01 00:01:00'),
    ('own-list-club','old-format','own-list-admin',0,0,0,'',NULL,?,'2024-01-02'),
    ('own-list-club','no-cash','own-list-admin',0,0,0,'',NULL,?,'2024-01-02')")
    ->execute(['Wechselgeld '.str_repeat('X',96),json_encode(['groups'=>[],'entries'=>[],'unassigned'=>100,'transfer'=>$movement]),
        json_encode(['groups'=>['<alt>'=>['gross'=>100,'rate'=>'<b>Alt</b>']],'unassigned'=>0,'transfer'=>null,'entries'=>[]]),
        json_encode(['groups'=>[],'entries'=>[],'unassigned'=>0,'transfer'=>null])]);
$fixture=ownFreeListInterfaceBrowser($db,['profiles'=>$profiles,'account'=>$bank,'foreign_account'=>$foreignBank]);$privateKeys=[];foreach(['auth','private']as$reportKey)$privateKeys[$reportKey]=hash_file('sha256',$fixture['input']['root'].'/'.$reportKey.'.key');
try{
    $auth=\Kulturhus\Native\Auth\Runtime::service($db);
    $authority=(new \Kulturhus\Native\Integration\ManagerBridge($db,'later-admin','native',static fn()=>null))->access();
    foreach(['office','auditor'] as $role){
        $actor='later-'.$role;
        $email=$actor.'@example.invalid';
        $bridge=new \Kulturhus\Native\Integration\ManagerBridge($db,$actor,'native',static fn()=>null);
        $bridge->access();
        $invite=$auth->createInvitation($authority,$bridge->nativeActorId(),$email);
        $auth->acceptInvitation($invite['token'],$fixture['input']['password']);
        $fixture['input']['accounts'][$role]=compact('actor','email');
    }
    $treasuryProcess=proc_open(['node',dirname(__DIR__).'/treasury-browser.mjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);
    fwrite($pipes[0],json_encode($fixture['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);
    if(proc_close($treasuryProcess)!==0)throw new RuntimeException('Kassenbericht browser workflow failed.');
    $browserBefore=ownOriginalDatabaseHash($db,$tables);
    $process=proc_open(['node',dirname(__DIR__).'/finance-report-interface-browser.mjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);fwrite($pipes[0],json_encode($fixture['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);if(proc_close($process)!==0)throw new RuntimeException('Actual financial report browser failed.');}finally{foreach($fixture['servers']as[$server,$log]){proc_terminate($server);proc_close($server);fclose($log);}}
$result=json_decode(file_get_contents($fixture['input']['root'].'/finance-report-results.json'),true,64,JSON_THROW_ON_ERROR);$check(count($result['profiles'])===8&&count($result['keyboards'])===2&&count($result['downloads'])===8&&count($result['journal_downloads'])===8,'all eight real report variants include scoped exports and two actual keyboard confirmations');
$check(ownOriginalDatabaseHash($db,$tables)===$browserBefore,'complete report browser preserves every whole business row schema money source and approval');
foreach($result['downloads']as$reportExport){if(!preg_match('/\Areport-(?:front|direct)-(?:js|nojs)-(?:de|en)\.xlsx\z/D',$reportExport))throw new RuntimeException('Owned report export required.');$reportZip=new ZipArchive();if($reportZip->open($fixture['input']['root'].'/'.$reportExport)!==true)throw new RuntimeException('Actual exported XLSX unavailable.');try{$reportXml=$reportZip->getFromName('xl/worksheets/sheet1.xml');$check(is_string($reportXml)&&str_contains($reportXml,'30.00')&&str_contains($reportXml,'9.00')&&str_contains($reportXml,'21.00')&&!str_contains($reportXml,'Foreign secret'),'actual whole original XLSX retains exact thirty nine twenty-one and excludes foreign account '.$reportExport);}finally{$reportZip->close();}}
foreach($result['journal_downloads']as$reportExport){if(!preg_match('/\Areport-journal-(?:front|direct)-(?:js|nojs)-(?:de|en)\.xlsx\z/D',$reportExport))throw new RuntimeException('Owned journal download required.');$reportZip=new ZipArchive();if($reportZip->open($fixture['input']['root'].'/'.$reportExport)!==true)throw new RuntimeException('Actual journal XLSX unavailable.');try{$reportXml=$reportZip->getFromName('xl/worksheets/sheet1.xml');$check(is_string($reportXml)&&substr_count($reportXml,'18000')>=2&&str_contains($reportXml,'Kein ursprünglicher Buchungsnachweis')&&str_contains($reportXml,'30.00')&&str_contains($reportXml,'9.00')&&!str_contains($reportXml,'SKR-Kontonummer des Geldkontos fehlt')&&!str_contains($reportXml,'Foreign secret'),'actual downloaded journal contains current bank side exact money and explicit provenance '.$reportExport);}finally{$reportZip->close();}}
foreach($privateKeys as$reportKey=>$reportHash)$check(hash_file('sha256',$fixture['input']['root'].'/'.$reportKey.'.key')===$reportHash,'actual report browser preserves whole private '.$reportKey.' key');
