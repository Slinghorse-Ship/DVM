<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/Finance/Tax/TaxReviewQueue.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{Database,Registry,TaxReviewQueue,TaxAnnualReport};
$c=TestSupport::config();
if($c['label']!=='native-manager-concurrency'||$c['owner']!=='isolated-native-ci')throw new RuntimeException('Isolated fixture required');
$connect=static fn()=>Database::connect("mysql:host=127.0.0.1;port=13371;dbname=".$c['database'].";charset=utf8mb4",$c['username'],$c['password']);
$db=$connect();
const WORKERS=8;
$invoice=['kind'=>'expense','amount'=>'12.00','document_date'=>'2025-03-01','due_date'=>'2025-03-01',
    'description'=>'Synthetic invoice','counterparty'=>'Fixture','category'=>'general'];
if(($argv[1]??'')==='--receipts'){
    $db->bindManagerClub('c');
    $finance=new \Kulturhus\Verein\Finance($db,'finance-c');
    $finance->createEntry($invoice,$argv[2]);
    $finance->createEntry($invoice,bin2hex(random_bytes(16)));
    exit;
}
if(($argv[1]??'')==='--responses'){
    $offset=(int)$argv[3];
    for($i=1+$offset;$i<=1000;$i+=WORKERS){
        (new Registry($db,'actor-p'.$i))->respond($argv[2],$i%2?'ja':'nein',2);
    }
    exit;
}
SchemaRegistry::install($db);
// Maintenance may be repeated after an interrupted deployment. Requests never run DDL.
$indexShape=static fn()=>$db->query("SELECT TABLE_NAME,INDEX_NAME,COLUMN_NAME,SUB_PART FROM information_schema.statistics
    WHERE table_schema=DATABASE() AND INDEX_NAME IN ('contacts_legacy_member','entries_club_day_number','transactions_club_day','audit_club_object_sequence','dues_club_year_entry','deliveries_club_year_day','history_club_document_sequence','files_club_digest','acquisitions_club_digest')
    ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX")->fetchAll();
$firstShape=$indexShape();
Database::migrate($db);
if(count($firstShape)!==27||$firstShape!==$indexShape())throw new RuntimeException('Unexpected reporting access paths');

$db->exec("INSERT INTO clubs VALUES('a','Sample'),('b','Other');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin-a','a','members',1),('admin-b','b','members',1),('finance-a','a','treasurer',0);
    INSERT INTO contacts(id,club_id,kind,name) VALUES ('foreign','b','person','Other');
    INSERT INTO contacts(id,club_id,kind,name) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<1000)
        SELECT CONCAT('p',i),'a','person',CONCAT('Sample ',i) FROM n;
    INSERT INTO actors(id,club_id,role,contact_id) SELECT CONCAT('actor-',id),club_id,'member',id FROM contacts;
    INSERT INTO document_folders(club_id,id,name,scope) VALUES('a','root','Receipts','finance');
    INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,created_at)
        SELECT 'a',id,'root',name,'receipt','2025-01-03',JSON_ARRAY('finance'),'upload','2025-01-03' FROM contacts WHERE club_id='a' ORDER BY id LIMIT 100;
    INSERT INTO document_files(club_id,document_id,revision,name,mime,bytes,sha256,created_at,snapshot)
        SELECT club_id,id,1,'test.pdf','application/pdf','test',SHA2('test',256),'2025-01-03','{}' FROM documents");
$count=static function()use($db):array{
    return $db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Com_insert','Com_delete','Com_update')")->fetchAll(PDO::FETCH_KEY_PAIR);
};
$measure=static function(string $name,callable $fn)use($count){
    $before=$count();$start=hrtime(true);
    $value=$fn();
    $ms=(hrtime(true)-$start)/1e6;
    $cost=$count();
    foreach($cost as $k=>$n)$cost[$k]=(int)$n-(int)$before[$k];
    echo json_encode([$name,$cost,round($ms,2)]),PHP_EOL;
    return [$value,$cost];
};
$registry=new Registry($db,'admin-a');
$ids=$db->query("SELECT id FROM contacts WHERE club_id='a' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$data=['title'=>'Calendar','start'=>'2031-06-01T18:00','end'=>'2031-06-01T20:00'];
[$id,$create]=$measure('new-1000',fn()=>$registry->saveAppointment(null,0,$data,$ids));
[, $edit]=$measure('edit-1000',fn()=>$registry->saveAppointment($id,1,$data,$ids));
$person=new Registry($db,'actor-p1');
[, $reply]=$measure('reply',fn()=>$person->respond($id,'ja',2));
[$year,$annual]=$measure('annual',fn()=>(new TaxAnnualReport($db,'finance-a'))->build(2025));
[$result,$review]=$measure('tax-100',fn()=>(new TaxReviewQueue($db,'finance-a'))->build(2025));
echo count($result['undated_rows'])," undated",PHP_EOL;
$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException($label);
    ++$checks;echo "PASS $label\n";
};
$deny=static function(callable $fn,string $label)use($check):void{
    try{$fn();}catch(DomainException){$check(true,$label);return;}
    throw new RuntimeException($label);
};
$check(count($ids)===1000 && $create['Com_select']<40 && $create['Com_insert']<20,'bounded creation for one thousand people');
$check($edit['Com_select']<40 && $edit['Com_insert']<6 && $edit['Com_delete']===0,'unchanged invitees need no replacement');
$check($reply['Com_select']<=4 && $reply['Com_update']===1,'response loads only the current actor and event');
$check($year['reconciliation']['balanced'] && $annual['Com_select']<20,'annual reconciliation keeps the independent daily total');
$check($result['undated_count']===100 && !$result['rows'] && $review['Com_select']<30,'one hundred receipts keep their undated status without per-file reads');
$db->exec("UPDATE documents SET scopes=JSON_ARRAY('finance','inventory') WHERE id='p1';
    UPDATE documents SET admission_only=1 WHERE id='p10';
    INSERT INTO document_folders(club_id,id,name,scope) VALUES('a','hidden','Restricted','members');
    INSERT INTO document_folders(club_id,id,parent_id,name,scope) VALUES('a','nested','hidden','Nested','finance');
    UPDATE documents SET folder_id='nested' WHERE id='p100'");
$review=(new TaxReviewQueue($db,'finance-a'))->build(2025);
$check($review['undated_count']===97 && !array_intersect(['inbox:p1','inbox:p10','inbox:p100'],array_column($review['undated_rows'],'id')),
    'mixed scopes, admission and a restricted ancestor remain private');
$deny(fn()=>$registry->saveAppointment($id,2,$data,[...$ids,'foreign']),'foreign contact rejects the whole edit');
$deny(fn()=>$person->respond($id,'nein',1),'stale appointment version rejected');
$deny(fn()=>(new Registry($db,'actor-foreign'))->respond($id,'ja',2),'another club cannot answer');
// Each worker has its own PHP process and MySQL connection.
$workers=[];
$start=hrtime(true);
try{
    for($i=0;$i<WORKERS;$i++){
        $worker=proc_open([PHP_BINARY,__FILE__,'--responses',$id,(string)$i],[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes);
        if(!is_resource($worker))throw new RuntimeException('Cannot start response worker');
        $workers[]=$worker;
    }
}finally{
    $codes=array_map('proc_close',$workers);
}
echo '1000 responses, ',WORKERS,' workers, ',round((hrtime(true)-$start)/1e6)," ms\n";
$check(array_unique($codes)===[0],'all parallel response workers completed');
$matches=$db->prepare("SELECT COUNT(*) FROM appointment_attendees WHERE club_id='a' AND appointment_id=?
    AND response=IF(MOD(CAST(SUBSTR(contact_id,2) AS UNSIGNED),2)=1,'ja','nein')");
$matches->execute([$id]);
$check((int)$matches->fetchColumn()===1000,'all one thousand participant responses persisted correctly');
$other=$connect();
// Hold a snapshot from before another writer creates a common path.
// The unique key sees the concurrent commit even though ordinary reads cannot.
$db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
try{
    $winner=\Kulturhus\Verein\DocumentCatalog::folder($other,'a',['Parallel','First use'],'orga');
    $seen=\Kulturhus\Verein\DocumentCatalog::folder($db,'a',['Parallel','First use'],'orga');
    $check($winner===$seen,'concurrent first use resolves the identical committed folder path');
    $foreign=\Kulturhus\Verein\DocumentCatalog::folder($other,'b',['Parallel','First use'],'orga');
    $check($foreign!==$seen,'identical folder paths in different clubs remain independent');
}finally{$db->rollBack();}
$db->exec('SET SESSION innodb_lock_wait_timeout=1');
$other->beginTransaction();
try{
    $other->prepare("UPDATE appointment_attendees SET response='nein' WHERE club_id='a' AND appointment_id=? AND contact_id='p2'")->execute([$id]);
    $person->respond($id,'vielleicht',2);
    $check($other->inTransaction()&&!$db->inTransaction(),'the global writer and a different response can remain locked');
}finally{$other->rollBack();}
[, $shrink]=$measure('remove-999',fn()=>$registry->saveAppointment($id,2,$data,['p1','p1']));
$event=$registry->appointment($id);
$check($shrink['Com_delete']===2 && count($event['attendees'])===1 && $event['attendees'][0]['response']==='vielleicht',
    'batch removal keeps the original response and deduplicates invitees');
$deny(fn()=>(new Registry($db,'actor-p2'))->respond($id,'ja',3),'removed participant cannot respond');
$db->beginTransaction();
try{
    $person->respond($id,'nein',3);
    $check($db->inTransaction(),'an outer transaction still owns its changes');
}finally{$db->rollBack();}
$check($registry->appointment($id)['attendees'][0]['response']==='vielleicht','outer rollback restores the earlier response');
// Model independent authenticated manager requests. The callback runs
// after insertion and before commit, while numbering and all locks are live.
$clubA=$connect();$clubB=$connect();$editor=$connect();
$clubA->bindManagerClub('a');
$clubB->bindManagerClub('b');
$editor->bindManagerClub('a');
foreach([$clubA,$clubB,$editor] as $connection)$connection->exec('SET SESSION innodb_lock_wait_timeout=2');
$deny(fn()=>$editor->bindManagerClub('b'),'a request cannot switch to another club');
$deny(fn()=>(new Registry($editor,'admin-b'))->contact('foreign'),'a foreign actor cannot use the bound request');
$financeA=new \Kulturhus\Verein\Finance($clubA,'finance-a');
$financeB=new \Kulturhus\Verein\Finance($clubB,'admin-b');
$profiles=new Registry($editor,'admin-a');
$keyA=bin2hex(random_bytes(16));
$keyB=bin2hex(random_bytes(16));
$details=['custom_fields'=>[],'custom_fields_version'=>0,'phone'=>'123'];
$entryB=null;
$entryA=$financeA->createEntry($invoice,$keyA,function(string $pending)use($clubA,$clubB,$editor,$financeB,$profiles,$invoice,$keyB,$details,$check,&$entryB){
    $profiles->saveContact('p1',1,'person','Changed during invoice','','',$details);
    $check($clubA->inTransaction()&&!$editor->inTransaction(),'member editor commits during an open invoice in the same club');
    $entryB=$financeB->createEntry($invoice,$keyB);
    $check($clubA->inTransaction()&&!$clubB->inTransaction(),'another club independently creates its own first invoice');
});
$check($entryA!==$entryB && $financeA->entry($entryA)['number']==1 && $financeB->entry($entryB)['number']==1,
    'each club owns its numbering and invoice');
$ruleData=(new \Kulturhus\Verein\Settings($clubA,'admin-a'))->section('numbers')['data'];
$check(!array_key_exists('entry',$ruleData),'internal sequence is absent from editable display rules');
$deny(fn()=>$financeA->entry($entryB),'another club invoice is unavailable');
$deny(fn()=>$profiles->saveContact('p1',1,'person','Stale','',''),'a stale profile cannot overwrite another editor');
$check($profiles->contact('p1')['name']==='Changed during invoice','the earlier profile survives a conflict');
$clubA->beginTransaction();
try{
    // A non-contribution in progress cannot block the debit candidate list.
    $lock=$clubA->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE');
    $lock->execute(['a',$entryA]);
    $parallel=new \Kulturhus\Verein\Finance($editor,'finance-a');
    $newKey=bin2hex(random_bytes(16));
    $newId=$parallel->createEntry($invoice,$newKey);
    $check($clubA->inTransaction()&&!$editor->inTransaction()&&$parallel->entry($newId)['number']==2,
        'a new receipt commits beside the club writer and a locked previous receipt');
    $check($parallel->createEntry($invoice,$newKey)===$newId,'receipt replay returns the first committed record');
    $deny(fn()=>(new \Kulturhus\Verein\Finance($editor,'actor-p1'))->createEntry($invoice,$newKey),
        'replay still requires current finance write access');
    $editor->beginPageRead();
    try {
        $debits=new \Kulturhus\Verein\Finance\Banking\NativeSepa\SepaRequests($editor,'admin-a');
        $check($debits->candidates()['total']===0 && $clubA->inTransaction(),
            'unrelated expense remains locked while the debit picker opens');
    } finally { $editor->rollBack(); }
    $tables=new \Kulturhus\Verein\FreeTables($editor,'admin-a');
    $first=$tables->create('First',['Name'],['text']);
    $second=$tables->create('Second',['Name'],['text']);
    $lock=$clubA->prepare('SELECT id FROM free_tables WHERE club_id=? AND id=? FOR UPDATE');
    $lock->execute(['a',$first]);
    try{
        $tables->saveRow($first,'',0,['Contended']);
        throw new RuntimeException('Contended list unexpectedly accepted a row');
    }catch(PDOException $error){
        $check((int)($error->errorInfo[1]??0)===1205&&!$editor->inTransaction(),
            'the same sheet waits for the writer and rolls back cleanly on timeout');
    }
    $rowKey=bin2hex(random_bytes(16));
    $selectCount=static fn()=>(int)$editor->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $beforeRow=$selectCount();
    $row=$tables->saveRow($second,'',0,['Independent'],$rowKey);
    $check($selectCount()-$beforeRow<=4,'one role check, optional identity, locked sheet and combined capacity and replay read');
    $check($tables->saveRow($second,'',0,['Independent'],$rowKey)===$row,'same row and key return the original result');
    $deny(fn()=>$tables->saveRow($second,'',0,['Different'],$rowKey),'the same request key cannot change a previous row');
    $check($clubA->inTransaction()&&!$editor->inTransaction(),'a different sheet commits beside an open invoice and locked sheet');
    $deny(fn()=>(new \Kulturhus\Verein\FreeTables($clubB,'admin-b'))->table($second),'foreign sheet denied');
    $deny(fn()=>$tables->saveRow($second,$row,2,['Stale']),'invalid row version denied');
    $key=bin2hex(random_bytes(16));
    $check($tables->bulk($second,[$row.':1'],'copy',$key)===1 && $tables->bulk($second,[$row.':1'],'copy',$key)===0,
        'duplicate bulk copy returns the actual number inserted');
    $csv="Name\n".implode("\n",array_map(static fn($i)=>"Test $i",range(1,500)));
    $hash=$tables->importPreview($second,$csv)['hash'];
    $check($tables->import($second,$csv,$hash)===500 && $tables->import($second,$csv,$hash)===0,'maximum-size import remains idempotent');
    $copy=$tables->duplicate($second,'Copy',bin2hex(random_bytes(16)));
    $check(count($tables->rows($copy))===502,'multiple insert batches preserve the entire list');
    $event=$profiles->saveAppointment(null,0,['title'=>'Independent','start'=>'2031-02-01T10:00','end'=>'2031-02-01T11:00'],['p1']);
    $check($event!==''&&$clubA->inTransaction()&&!$editor->inTransaction(),'independent new event commits beside an open invoice');
    $clubA->prepare("UPDATE appointments SET title='Uncommitted' WHERE club_id='a' AND id=?")->execute([$event]);
    $editor->beginPageRead();
    try{
        $check($profiles->hasDashboardAppointment(),'calendar setup reads committed appointments alongside a concurrent edit');
        $upcoming=$profiles->dashboardAppointments('2031-02-01','2031-02-02');
        $check(array_column($upcoming['rows'],'title','id')[$event]==='Independent'&&$clubA->inTransaction(),
            'staff dashboard reads the committed event without waiting or revealing an open edit');
        $sources=(new \Kulturhus\Verein\EventVouchers($editor,'admin-a'))->sourcesPage(['query'=>$event]);
        $check(array_column($sources['rows'],'title','id')===[$event=>'Independent']&&$clubA->inTransaction(),
            'voucher picker sees only the committed event during an edit');
        $deny(fn()=>(new \Kulturhus\Verein\EventVouchers($editor,'actor-p1'))->sourcesPage(),
            'an invitation does not confer access to voucher administration');
        $own=new Registry($editor,'actor-p1');
        $deny(fn()=>$own->dashboardAppointments('2031-02-01','2031-02-02'),'individual calendar access still checks the locked appointment');
    }finally{$editor->rollBack();}
    $deny(fn()=>$profiles->saveAppointment(null,0,['title'=>'Denied','start'=>'2031-02-01T10:00','end'=>'2031-02-01T11:00'],['foreign']),
        'foreign attendee denied on independent creation');
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');
    try{$other->beginTransaction();throw new RuntimeException('An unscoped write overlapped a club write');}
    catch(PDOException $e){$check((int)$e->errorInfo[1]===1205&&!$other->inTransaction(),'unscoped maintenance cannot overlap the scoped writer');}
}finally{$clubA->rollBack();}
$editor->beginTransaction();
try{
    $editor->prepare("INSERT INTO free_table_rows(id,table_id,cells_json)
        SELECT REPLACE(UUID(),'-',''),?,JSON_ARRAY('Capacity') FROM contacts c
        CROSS JOIN (SELECT 1 UNION ALL SELECT 2) twice WHERE c.club_id='a' LIMIT 1498")->execute([$second]);
    $check($tables->saveRow($second,'',0,['Independent'],$rowKey)===$row,'an exact replay succeeds when all 2000 rows are occupied');
    $deny(fn()=>$tables->saveRow($second,'',0,['Overflow']),'a full list refuses a new row');
    $editor->exec("UPDATE actors SET active=0 WHERE id='admin-a'");
    $deny(fn()=>$tables->table($second),'a previous write cannot authorize another request after deactivation');
}finally{$editor->rollBack();}
$other->beginTransaction();$other->rollBack();
$check(!$other->inTransaction(),'the maintenance connection can be reused after a timeout');
// An authenticated, read-only manager page must be able to render the
// protected bank summary without requesting a MySQL write lock.
$db->exec("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
    VALUES('bank-membership','a','p1','Bank-1','aktiv','2020-01-01')");
$private=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/bank-'.bin2hex(random_bytes(12));
if(!mkdir($private,0700))throw new RuntimeException('Cannot create private fixture');
try{
    file_put_contents($private.'/key',random_bytes(32));
    chmod($private.'/key',0600);
    $vault=new \Kulturhus\Verein\MemberBankVault($editor,'admin-a',$private.'/key');
    $page=$editor->beginPageRead();
    try{
        $choices=$vault->memberChoices();
        $check($choices['total']===1&&$choices['rows'][0]['id']==='p1'
            &&$choices['rows'][0]['summary']['version']===0&&$editor->pageRead()===$page,
            'masked bank choices are available inside a manager read-only page');
        $check($vault->memberOverview('p1')['summary']===$vault->summary('p1'),'empty detail matches its masked summary');
        // With no bank rows, a gap lock on the supremum would block every club.
        // Probe both inserts on a separate connection and discard them before reading any data.
        $other->beginTransaction();
        try{
            $insert=$other->prepare("INSERT INTO member_bank_records(club_id,contact_id,version,key_version,ciphertext,status,updated_at)
                VALUES(?,?,1,1,'uncommitted fixture','saved','2026-01-01')");
            $insert->execute(['b','foreign']);
            $insert->execute(['a','p2']);
            $check($insert->rowCount()===1,'empty summaries do not prevent first inserts for another club or contact');
        }finally{$other->rollBack();}
    }finally{$editor->rollBack();}

    $db->exec("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
        SELECT CONCAT('bank-',id),'a',id,CONCAT('Bank-',id),'aktiv','2020-01-01' FROM contacts
        WHERE club_id='a' AND id IN ('p2','p3','p4','p5','p6','p7');
        INSERT INTO contacts(id,club_id,kind,name) VALUES ('p1','b','person','Other');
        INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
        VALUES('bank-foreign','b','p1','Bank-foreign','aktiv','2020-01-01')");
    $bankData=['holder'=>'Synthetic Holder','iban'=>'DE89370400440532013000','bic'=>''];
    $sessionHash=hash('sha256',random_bytes(16));
    foreach([['a','p1'],['a','p7'],['b','p1']] as [$club,$contact]){
        $grant=bin2hex(random_bytes(32));
        $db->prepare('INSERT INTO member_bank_grants VALUES(?,?,?,?,?,?,?,?,?,NULL)')
            ->execute([hash('sha256',$grant),$club,'admin-'.$club,$contact,'save',0,
                \Kulturhus\Verein\MemberBankVault::payloadHash('save',$bankData),$sessionHash,time()+60]);
        (new \Kulturhus\Verein\MemberBankVault($db,'admin-'.$club,$private.'/key'))->save($contact,0,$bankData,$grant,$sessionHash);
    }
    $db->exec("INSERT INTO member_bank_config(club_id,sepa_enabled,creditor_id,creditor_name,creditor_address)
        VALUES('a',1,'Test','Local synthetic club','Local address'),('b',1,'Other','Other club','Other address')");
    $expectedTerms=$vault->mandateTerms('p1');
    $expected=$vault->memberChoices();
    $editor->beginPageRead();
    try{
        \Kulturhus\Verein\Permissions::actor($editor,'admin-a');
        $selects=static fn()=>(int)$editor->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
        $before=$selects();
        $visible=$vault->memberChoices();
        $check($selects()-$before===2 && count($visible['rows'])===6 && $visible===$expected,
            'two picker queries return exactly the six original masked summaries');
        $before=$selects();
        $overview=$vault->memberOverview('p1');
        $check($selects()-$before===1 && $overview===['name'=>$expected['rows'][0]['name'],
            'summary'=>$expected['rows'][0]['summary'],'terms'=>$expectedTerms],
            'one query for the selected name, masked account and current club mandate terms');
        $check($vault->memberOverview('p8')===null && $vault->memberOverview('foreign')===null,
            'missing membership and a foreign club contact never yield an overview');
        $memberVault=new \Kulturhus\Verein\MemberBankVault($editor,'actor-p1',$private.'/key');
        $check($memberVault->memberOverview('p1')===$overview,'member sees own masked data');
        $deny(fn()=>$memberVault->memberOverview('p7'),'member cannot select another person');
        $serialized=json_encode($visible,JSON_THROW_ON_ERROR);
        $check(!str_contains($serialized,$bankData['iban'])&&!str_contains($serialized,$bankData['holder'])
            && !str_contains($serialized,'ciphertext') && $visible['rows'][0]['summary']['version']===1,
            'masked picker never returns plaintext or encrypted records');
        $other->beginTransaction();
        try{
            $lock=$other->prepare("SELECT version FROM member_bank_records WHERE club_id=? AND contact_id=? FOR UPDATE NOWAIT");
            foreach([['b','p1'],['a','p7']] as $pair){
                $lock->execute($pair);
                $check((int)$lock->fetchColumn()===1,'same ID in another club and next page remain independently writable');
                $lock->closeCursor();
            }
            try{$lock->execute(['a','p1']);$check(false,'visible protected record must stay locked');}
            catch(PDOException $error){$check(($error->errorInfo[1]??null)===3572,'visible record keeps its shared lock');}
        }finally{$other->rollBack();}
        $check($vault->memberChoices('Bank-p7')['rows'][0]['id']==='p7','member number selects the authorized person');
        $check($vault->memberChoices('',2)['rows'][0]['id']==='p7','the next page is independently accessible');
        $deny(fn()=>(new \Kulturhus\Verein\MemberBankVault($editor,'actor-p1',$private.'/key'))->memberChoices(),
            'ordinary membership cannot grant access to the picker');
    }finally{$editor->rollBack();}
}finally{
    if(is_file($private.'/key'))unlink($private.'/key');
    rmdir($private);
}
// Race a shared first request and independent receipts on separate connections.
$db->exec("INSERT INTO clubs VALUES('c','Concurrent receipts');
    INSERT INTO actors(id,club_id,role) VALUES('finance-c','c','treasurer')");
$sharedKey=bin2hex(random_bytes(16));
$workers=[];
try{
    for($i=0;$i<WORKERS;$i++){
        $worker=proc_open([PHP_BINARY,__FILE__,'--receipts',$sharedKey],[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes);
        if(!is_resource($worker))throw new RuntimeException('Cannot start receipt worker');
        $workers[]=$worker;
    }
}finally{$codes=array_map('proc_close',$workers);}
$check(array_unique($codes)===[0],'all receipt writers completed, including concurrent replays');
$numbers=$db->query("SELECT number FROM finance_entries WHERE club_id='c' ORDER BY number")->fetchAll(PDO::FETCH_COLUMN);
$check($numbers===range(1,WORKERS+1),'one shared receipt and all individual numbers are consecutive');
$check((int)$db->query("SELECT COUNT(*) FROM finance_entries e
    JOIN assigned_numbers n ON n.club_id=e.club_id AND n.namespace='receipt' AND n.object_id=e.id AND n.value=e.display_number
    JOIN document_sources d ON d.club_id=e.club_id AND d.source_type='entry' AND d.source_id=e.id
    JOIN audit_events h ON h.club_id=e.club_id AND h.action='finance.entry.created' AND h.object_id=e.id
    WHERE e.club_id='c'")->fetchColumn()===WORKERS+1,'every receipt has its display number, document source and one audit event');
$writer=$connect();
$writer->bindManagerClub('c');
$finance=new \Kulturhus\Verein\Finance($writer,'finance-c');
$retry=bin2hex(random_bytes(16));
$deny(fn()=>$finance->createEntry($invoice,$retry,static function(){throw new DomainException('Synthetic attachment failed');}),
    'a failed combined operation rolls back the receipt');
$accepted=$finance->createEntry($invoice,$retry);
$check($finance->entry($accepted)['number']===WORKERS+2,'rollback releases both the request key and the next receipt number');
$db->exec("UPDATE finance_entries SET number=72 WHERE club_id='c' AND id='$accepted'");
$next=$finance->createEntry($invoice,bin2hex(random_bytes(16)));
$check($finance->entry($next)['number']===73,'existing numbers above the sequence survive a data import');
// An open original holds shared locks for the complete display transaction.
$reader=new \Kulturhus\Verein\Finance($editor,'admin-a');
$key=static fn()=>bin2hex(random_bytes(16));
$makeMovement=static fn(string $account,string $title)=>$financeA->createTransaction([
    'account'=>$account,'direction'=>'expense','amount'=>'19.00','booked_on'=>'2025-03-02','description'=>$title
],$key());
$bank=$financeA->createAccount('Concurrent bank','offline','50','2025-01-01');
$cash=$financeA->createAccount('Counted cash','cash','100','2025-01-01');
$seen=$makeMovement($bank,'Viewing');
$other=$makeMovement($bank,'Allocating');
$cashMovement=$makeMovement($cash,'Cash allocation');
$cashReceipt=$financeA->createEntry($invoice,$key());
$otherReceipt=$financeA->createEntry($invoice,$key());
$matchKey=$key();
$editor->beginPageRead(lockedMovement:true);
try{
    $reader->originalMovement($seen);
    $reader->originalMovement($cashMovement);
    $allocation=$financeA->allocate($other,1,$otherReceipt,1,'12.00',$matchKey);
    $check($editor->inTransaction()&&!$clubA->inTransaction()&&$financeA->entry($otherReceipt)['payment_state']==='paid',
        'another bank movement on the same account can be allocated while a colleague reads');
    $check($financeA->allocate($other,1,$otherReceipt,1,'12.00',$matchKey)===$allocation && count($financeA->allocations($other,true))===1,
        'a repeated matching request after commit cannot double the payment');
    try{
        $financeA->allocate($seen,1,$cashReceipt,1,'12.00',$key());
        throw new RuntimeException('Contended movement was changed');
    }catch(DomainException $busy){
        $check($busy->getCode()===409 && !$clubA->inTransaction() && $financeA->allocations($seen,true)===[],
            'the same original remains protected and gives an actionable conflict after rollback');
    }
}finally{$editor->rollBack();}
$editor->exec('START TRANSACTION');
try{
    $lock=$editor->prepare('SELECT id FROM finance_accounts WHERE club_id=? AND id=? FOR SHARE NOWAIT');
    $lock->execute(['a',$cash]);
    $deny(fn()=>$financeA->allocate($cashMovement,1,$cashReceipt,1,'12.00',$key()),
        'cash still requires the exclusive account lock');
    $lock=$editor->prepare('SELECT id FROM finance_accounts WHERE club_id=? AND id=? FOR UPDATE NOWAIT');
    $lock->execute(['a',$bank]);
    $deny(fn()=>$financeA->allocate($seen,1,$cashReceipt,1,'12.00',$key()),
        'an exclusive bank account change still blocks the allocation');
}finally{$editor->rollBack();}
$financeA->allocate($cashMovement,1,$cashReceipt,1,'12.00',$key());
$check(count($financeA->allocations($cashReceipt))===1,'cash can be matched after the account lock is released');
echo json_encode(['suite'=>'native-manager-concurrency','checks'=>$checks,'external_actions'=>0]),PHP_EOL;
