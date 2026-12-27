<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{Finance,Database};

$c=TestSupport::config();
if($c['label']!=='native-bank-reference-matching'||$c['owner']!=='isolated-native-ci')throw new RuntimeException('Isolated fixture required');
function connection(array $c,string $club):PDO{
    $db=Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$c['database'].';charset=utf8mb4',$c['username'],$c['password']);
    $db->bindManagerClub($club);
    return $db;
}
function verify(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$db=connection($c,'own');
$f=new Finance($db,'admin-a');
if(($argv[1]??null)==='--wait'){
    echo $db->query('SELECT CONNECTION_ID()')->fetchColumn()."\n";
    echo $f->matchRecordedTransactions($argv[2],['recheck'])."\n";
    exit;
}
SchemaRegistry::install(TestSupport::db());
$db->exec("INSERT INTO clubs VALUES('own','Synthetic'),('other','Synthetic');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin-a','own','members',1),('admin-b','other','members',1),('reader','own','member',0)");
$bank=$f->createAccount('Test','offline','0','2020-01-01');
$foreign=new Finance(connection($c,'other'),'admin-b');
$otherBank=$foreign->createAccount('Other','offline','0','2020-01-01');
$insert=$db->prepare('INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint) VALUES(?,?,?,?,?,?,?,?,?,?)');
$tx=static function(string $id,string $text,string $club='own')use($bank,$otherBank,$insert):void{
    $insert->execute([$id,$club,$club==='own'?$bank:$otherBank,'2025-06-01','Test Name',$text,1500,'manual',bin2hex(random_bytes(16)),hash('sha256',$id)]);
};
$entry=$db->prepare("INSERT INTO finance_entries (id,club_id,number,kind,description,counterparty,amount_cents,document_date,due_date,status,category,request_key,display_number)
    VALUES (?,?,?,'income','Synthetic','Payer',1500,'2025-01-01','2025-02-01','open','general',?,?)");
$receipt=static function(string $id,string $ref,string $club='own')use($entry):void{
    static $number=20000;
    $entry->execute([$id,$club,++$number,bin2hex(random_bytes(16)),$ref]);
};
$db->beginTransaction();
for($i=0;$i<20;$i++){
    $val=$i*1000;
    $db->exec("INSERT INTO finance_entries (id,club_id,number,kind,description,counterparty,amount_cents,document_date,due_date,status,category,request_key,display_number)
      WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<1000)
      SELECT CONCAT('e-',i+$val),'own',i+$val,'income','Synthetic','Payer',2400,'2025-01-01','2025-02-01','open','general',LPAD(i+$val,32,'0'),CONCAT('KH-',LPAD(i+$val,5,'0')) FROM n");
    if($i<2)$db->exec("INSERT INTO contacts(id,club_id,kind,name,legacy_member_number) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<1000)
        SELECT CONCAT('p-',i+$val),'own','person',CONCAT('Synthetic Person ',i+$val),CONCAT('ALT-',i+$val) FROM n");
}
$db->exec("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) SELECT id,club_id,id,CONCAT('M-',id),'aktiv','2020-01-01' FROM contacts WHERE club_id='own'");
// More than 1,000 collation-equivalent legacy numbers.
// Only the final former member has the exact literal reference.
$db->exec("UPDATE contacts SET legacy_member_number='Ält-X' WHERE club_id='own' AND id LIKE 'p-1%';
    UPDATE contacts SET legacy_member_number='ALT-1999' WHERE club_id='own' AND id='p-1999';
    UPDATE contacts SET legacy_member_number='Alt-X' WHERE club_id='own' AND id='p-999';
    UPDATE memberships SET status='ehemalig', ends_on='2024-12-31' WHERE club_id='own' AND contact_id='p-999';
    UPDATE contacts SET legacy_member_number='Straße 18' WHERE club_id='own' AND id='p-998'");
$page=[];
for($i=0;$i<40;++$i){
    $page[]=$id='bank-'.$i;
    $tx($id,'Anteil für Rechnung KH-'.sprintf('%05d',$i+1).' vom 02.03.2025');
}
$cases=[
    ['KV-42','Zahlung für kv-42.',1],
    ['ÜB 17/9.A','für üb 17/9.a!',1],
    ['#R 23.','Beleg #r 23. bezahlt',1],
    ['003045','Nr. 003045',1],
    ['DOC-23','DOC-234',0],
    ['DOC-45','Abc-DOC-45',0],
    ['DOC-69','DOC-69_A',0],
    ['ÄB-77','AB-77',0],
    ['ZZ-438','ZZ-438 KH-10000',0],
    ['ZZ-439','KH-10001 ZZ-439',0],
    ['VV-408','VV-408 ALT-1999',0],
    ['VV-409','VV-409 M-p-2000',0],
    ['ZZ-501','ZZ-501 '.str_repeat('.',90).' KH-20000',0],
    ['ZZ-502','ZZ-502 '.str_repeat('.',90),1],
    ['Straße-71','STRAẞE-71',1],
    ['KS-73','ks-73',1],
    ['ſP-74','sp-74',1],
    ['Straße-75','Straße-75',0],
    ['ÜB-76','Zahlung € ÜB-76',1],
    ['Ab-77.1','ÄAb-77.1',0],
    ['Straße-78','Straße-78 Fuß',1],
    ['C-31','C-31 alt-x',0],
    ['C-32','C-32 STRAẞE 18',0],
    ['C-33','C-33 M-p-999',0],
    ['C-34','C-34 ALT-X2',1],
    ['C-35','C-35 € ALT-X',0],
    ['C-36','C-36 M-p-999 Alt-X',0],
    ['C-37','C-37 m-P-123 ALT-2000',0],
    ['C–38','15,00 € · C–38',1],
    ['C–39','C–39€ALT-1999',0],
    ['C–40','C–40€M-p-999',0],
    ['C–41','€C–41…ZZ-501',0],
    ['C–42','C–42 Ω Alt-X',0],
];
foreach($cases as $i=>[$ref,$text]){
    $receipt("r-$i",$ref);
    $tx("t-$i",$text);
}
$receipt('sharp-s-alternative','STRAẞE-75');
$tx('mixed-good','OK-322');
$receipt('mixed-receipt','OK-322');
$tx('foreign-only','FOREIGN-88');
$receipt('foreign-r','FOREIGN-88','other');
$tx('other-payment','FOREIGN-88','other');
$tx('recheck','Beleg CHECK-331');
$receipt('recheck-r','CHECK-331');
$db->commit();

$count=fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Handler_read_next','Handler_read_rnd_next','Com_insert','Bytes_sent')")->fetchAll(PDO::FETCH_KEY_PAIR);
$writer=connection($c,'own');
$writer->beginTransaction();
try{
    $writer->exec("UPDATE contacts SET name='Concurrent' WHERE club_id='own' AND id='p-1'");
    $before=$count();$start=hrtime(true);
    $matches=$f->matchRecordedTransactions($bank,$page);
    $ms=(hrtime(true)-$start)/1e6;
    $cost=[];foreach($count()as$name=>$value)$cost[$name]=$value-$before[$name];
    echo json_encode(compact('ms','cost'))."\n";
    verify($matches===0&&$writer->inTransaction()&&!$db->inTransaction()&&$cost['Com_insert']===0,
        '40 mismatched amounts need no write lock during concurrent contact editing');
    verify($cost['Com_select']<=45&&$cost['Bytes_sent']<90000&&$cost['Handler_read_next']+$cost['Handler_read_rnd_next']<1700,
        '20,000 invoice numbers and 2,000 memberships stay in MySQL on amount mismatches');
    verify($foreign->matchRecordedTransactions($otherBank,['other-payment'])===1,
        'another club can write while this club is busy');
}finally{$writer->rollBack();}

$buffered=$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
$proofBefore=$count();
verify($f->matchRecordedTransactions($bank,['bank-0','mixed-good','t-8','t-9','t-10','t-11','t-29','t-30'])===1
    &&$f->allocations('mixed-good',true)[0]['entry_id']==='mixed-receipt',
    'mixed page accepts only the unique amount and preserves member and receipt conflicts');
$proofCost=[];
foreach($count()as$name=>$value)$proofCost[$name]=$value-$proofBefore[$name];
echo json_encode(['direct_references'=>$proofCost])."\n";
verify($proofCost['Handler_read_next']+$proofCost['Handler_read_rnd_next']<500,
    'current and former number checks use bounded key lookups');
verify($buffered===$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY),
    'reading number candidates restores the caller buffering mode');
$proofBytes=$proofCost['Bytes_sent'];
verify($proofBytes<95000,'direct receipt conflicts transfer only candidate numbers ('.$proofBytes.' bytes)');
try{
    $f->matchRecordedTransactions($otherBank,['bank-0']);
    throw new RuntimeException('Foreign account was ignored');
}catch(DomainException $error){
    verify(!$db->inTransaction() && $error->getMessage()==='Konto nicht verfügbar.',
        'a payment from this club cannot validate an account in another club');
}
foreach($cases as $i=>[$ref,$text,$expected]){
    $actual=$f->matchRecordedTransactions($bank,["t-$i"]);
    $links=$f->allocations("t-$i",true);
    verify($actual===$expected&&count($links)===$expected&&(!$expected||$links[0]['entry_id']==="r-$i"),
        "literal reference, direction and ambiguity case $i");
}
verify($f->matchRecordedTransactions($bank,['foreign-only'])===0,'no cross-club number lookup');
verify($f->matchRecordedTransactions($bank,['t-0'])===0,'repeating a matched page cannot allocate again');
foreach([[$f,'other-payment'],[new Finance($db,'reader'),'foreign-only']]as[$client,$id]){
    try{$client->matchRecordedTransactions($bank,[$id]);throw new RuntimeException('Unauthorized match');}
    catch(DomainException){verify(!$db->inTransaction(),'wrong club or read-only actor leaves no open transaction');}
}

// A read-only probe can see a match while the other writer has changed its amount.
// Wait for the worker to request the club lock, then commit the conflicting change.
$writer->beginTransaction();
try{
    $writer->exec("UPDATE finance_entries SET amount_cents=2300,version=version+1 WHERE club_id='own' AND id='recheck-r'");
    $proc=proc_open([...TestSupport::phpCommand(),__FILE__,'--wait',$bank],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('Synthetic matching worker unavailable');
    fclose($pipes[0]);$connection=(int)fgets($pipes[1]);
    $lock=$db->prepare("SELECT COUNT(*) FROM performance_schema.metadata_locks l JOIN performance_schema.threads t ON t.THREAD_ID=l.OWNER_THREAD_ID
        WHERE t.PROCESSLIST_ID=? AND l.OBJECT_TYPE='USER LEVEL LOCK' AND l.LOCK_STATUS='PENDING'");
    $deadline=microtime(true)+6;
    do{
        $lock->execute([$connection]);$waiting=(int)$lock->fetchColumn();
        if(!$waiting)usleep(10000);
    }while(!$waiting&&microtime(true)<$deadline);
    $writer->commit();
    $result=trim(stream_get_contents($pipes[1]));$errors=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
    verify($waiting===1&&$exit===0&&$errors===''&&$result==='0'&&$f->allocations('recheck',true)===[],
        'fresh write review never applies a candidate read before the conflicting commit');
}finally{if($writer->inTransaction())$writer->rollBack();}

// Role reuse is limited to the owned read. An outer transaction is never
// committed by the catalogue, and a later role revocation takes effect immediately.
$before=$count();
$catalogue=$f->transactionsPage(['account'=>$bank],1,20);
$queries=$count()['Com_select']-$before['Com_select'];
echo json_encode(['bank_page_selects'=>$queries])."\n";
verify(count($catalogue['rows'])===20&&$queries<=9&&!$db->inTransaction(),
    'one locked role for an owned bank read, followed by a fresh permission check');
try{
    $f->transactionsPage(['account'=>$otherBank]);
    throw new RuntimeException('Unexpected foreign account');
}catch(DomainException){verify(!$db->inTransaction(),'failed bank read releases its locked actor');}
$db->beginTransaction();
try{
    $db->exec("UPDATE finance_accounts SET name='Uncommitted' WHERE club_id='own' AND id=".$db->quote($bank));
    $outer=$f->transactionsPage(['account'=>$bank],1,20);
    verify($db->inTransaction()&&$outer['rows'][0]['account_name']==='Uncommitted','outer transaction keeps its own updates and lifetime');
    $db->exec("UPDATE actors SET active=0 WHERE id='admin-a'");
    try{
        $f->transactionsPage(['account'=>$bank]);
        throw new RuntimeException('Role reused after revocation inside transaction');
    }catch(DomainException){verify($db->inTransaction(),'nested catalogue sees a withdrawn grant and leaves rollback to its caller');}
}finally{if($db->inTransaction())$db->rollBack();}
verify($f->transactionsPage(['account'=>$bank],1,20)===$catalogue,'rollback restores the original authorized account view');
$writer->exec("UPDATE actors SET active=0 WHERE id='admin-a'");
try{
    $f->transactionsPage(['account'=>$bank]);
    throw new RuntimeException('Old grant outlived its bank read');
}catch(DomainException){verify(!$db->inTransaction(),'same finance service honors committed account revocation');}

// A missing part of the optional ledger must not appear complete because another
// operation saw all tables. Only the isolated fixture changes its own schema.
$writer->exec("UPDATE actors SET active=1 WHERE id='admin-a'");
$writer->exec('RENAME TABLE finance_partial_return_items TO saved_partial_items');
try{
    try{
        $f->transactionsPage(['account'=>$bank]);
        throw new RuntimeException('Partial schema accepted');
    }catch(DomainException $e){
        verify($e->getCode()===503&&!$db->inTransaction(),'partial return ledger remains unavailable after a prior successful read');
    }
}finally{$writer->exec('RENAME TABLE saved_partial_items TO finance_partial_return_items');}
verify($f->transactionsPage(['account'=>$bank],1,20)===$catalogue,'next read sees the repaired schema with no cached absence');

// Simulate an existing installation. No request should attempt index DDL.
// Even an interrupted or skipped index rollout must preserve ambiguous matches.
$maintenance=TestSupport::db();
$contacts=static fn()=>$maintenance->query("SELECT * FROM contacts ORDER BY club_id,id")->fetchAll(PDO::FETCH_ASSOC);
$original=$contacts();
$maintenance->exec("ALTER TABLE contacts DROP INDEX contacts_legacy_member");
$tx('old-db','OLD-88 alt-1999');
$receipt('old-receipt','OLD-88');
verify($f->matchRecordedTransactions($bank,['old-db'])===0,
    'legacy number still blocks an unrelated receipt without the maintenance index');
$shape=static fn()=>$maintenance->query("SELECT COLUMN_NAME,SUB_PART FROM information_schema.statistics
    WHERE table_schema=DATABASE() AND table_name='contacts' AND index_name='contacts_legacy_member'
    ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_NUM);
verify($shape()===[],'ordinary matching never changes the schema');
Database::migrate($maintenance);
verify($shape()===[['club_id',null],['legacy_member_number',80]]&&$original===$contacts(),
    'maintenance adds the nonunique legacy lookup and preserves every original contact');
verify($f->matchRecordedTransactions($bank,['old-db'])===0,
    'repaired lookup still checks the exact former number');
$maintenance->exec("ALTER TABLE contacts MODIFY legacy_member_number MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ('')");
verify($f->matchRecordedTransactions($bank,['old-db'])===0&&!$db->inTransaction(),
    'binary historic numbers fall back to literal checks even when the receipt collation is supported');
