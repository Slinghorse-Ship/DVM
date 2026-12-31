<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;use Kulturhus\Native\Shared\Db;
require __DIR__.'/native-goods-catalogue.php';
$ownIds=Db::run($db,'SELECT id FROM finance_entries WHERE club_id=? ORDER BY number',['own-catalog-a'])->fetchAll(PDO::FETCH_COLUMN);$bank=$finance->createAccount('Own original ledger bank','offline','0','2020-01-01');
// Equal names must use the receipt number without transferring every match.
$sent=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Bytes_sent'")->fetchColumn(1);
$bytes=$sent();
$names=$finance->entriesPage([],2,'counterparty','desc',6);
$check($names['total']===1001&&array_column($names['rows'],'id')===array_slice(array_reverse($ownIds),6,6),
    'equal names keep descending receipt numbers across the page boundary');
$check($sent()-$bytes<40000,'name page transfers only the visible receipts and totals');
// A filter computes paid amounts for the whole result, including off-page
// receipts. One actual reversal must remove only its own payment.
$db->beginTransaction();
try{
    Db::run($db,"INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint)
        SELECT LEFT(SHA2(CONCAT('movement',id),256),32),club_id,?,'2026-10-01',counterparty,description,40,'manual',
            LEFT(SHA2(CONCAT('request',id),256),32),SHA2(id,256)
        FROM finance_entries WHERE club_id='own-catalog-a' AND kind='donation' ORDER BY number LIMIT 500",[$bank]);
    $db->exec("INSERT INTO finance_allocations(id,club_id,entry_id,transaction_id,cents,request_key)
        SELECT LEFT(SHA2(CONCAT('allocation',e.id),256),32),e.club_id,e.id,t.id,t.cents,t.request_key
        FROM finance_entries e JOIN finance_transactions t ON t.club_id=e.club_id AND t.id=LEFT(SHA2(CONCAT('movement',e.id),256),32)
        WHERE e.club_id='own-catalog-a';
        INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,reversal_of,request_key,fingerprint)
        SELECT LEFT(SHA2(CONCAT('return',id),256),32),club_id,account_id,booked_on,counterparty,description,-cents,'reversal',id,
            LEFT(SHA2(CONCAT('reverse',id),256),32),SHA2(CONCAT('reverse',id),256)
        FROM finance_transactions WHERE club_id='own-catalog-a' ORDER BY id LIMIT 1");
    $reads=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetchColumn(1);
    $start=$reads();
    $filtered=$finance->entriesPage(['status'=>'partial'],2,'document_date','desc',20);
    $cost=$reads()-$start;
    $check($filtered['total']===499 && $filtered['totals']['allocated']===499*40 && $filtered['totals']['remaining']===499*60
        && count($filtered['rows'])===20,'partial filter excludes the reversed payment and sums every matching original');
    $check($cost<50000,'partial filter avoids repeated scans of all bank movements');
}finally{$db->rollBack();}
$partial=$ownIds[0];$paid=$ownIds[1];$cancelled=$ownIds[2];$reversed=$ownIds[3];
$finance->recordPayment($partial,(int)$finance->entry($partial)['version'],$bank,'2026-10-02','0.40');$finance->recordPayment($paid,(int)$finance->entry($paid)['version'],$bank,'2026-10-01','1');$finance->cancel($cancelled,(int)$finance->entry($cancelled)['version']);$finance->recordPayment($reversed,(int)$finance->entry($reversed)['version'],$bank,'2026-10-02','1');$finance->reverse($reversed,(int)$finance->entry($reversed)['version'],'2026-10-03','Whole original explicit reversal');
foreach(['income','expense','contribution']as$kind)$finance->createEntry(['kind'=>$kind,'description'=>'Own extra original '.$kind,'counterparty'=>'Own '.$kind,'amount'=>'2','document_date'=>'2026-10-01','due_date'=>'2026-10-01','category'=>'general'],bin2hex(random_bytes(16)));
foreach(['2','10','02','ä','Z','Alpha','alpha','=Own %_! ä🙂']as$i=>$name)$sortIds[]=$finance->createEntry(['kind'=>'income','description'=>'Own original sorting marker '.$i,'counterparty'=>$name,'amount'=>(string)(3+$i),'document_date'=>'2026-10-01','due_date'=>'2026-10-01','category'=>'general','notes'=>'Whole original note '.$i],bin2hex(random_bytes(16)));
$foreignEntry=$foreign->createEntry(['kind'=>'income','description'=>'Foreign money original','counterparty'=>'Foreign party','amount'=>'900','document_date'=>'2026-10-01','due_date'=>'2026-10-01','category'=>'general'],bin2hex(random_bytes(16)));
$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$before=ownOriginalDatabaseHash($db,$tables);$first=$finance->entriesPage();$last=$finance->entriesPage([],1000000);$check($first['total']===1010&&$first['pages']===169&&count($first['rows'])===6&&$last['page']===169&&count($last['rows'])===2,'complete six-original ledger reaches all 1010 active records beyond the old bound');
// A small page must not transfer the entire payment history to the PHP worker.
$sent=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Rows_sent'")->fetchColumn(1);
foreach(['document_date','number','amount_cents'] as $ordering){
    $start=$sent();
    $window=$finance->entriesPage([],2,$ordering,'desc',20);
    $check($sent()-$start<60&&count($window['rows'])===20&&$window['totals']===$first['totals'],
        'database returns only one page with complete totals for '.$ordering);
}
$check($finance->entriesPage(['q'=>'No such original receipt anywhere'])['totals']===Finance::entryTotals([]),
    'empty receipt search has exact integer zero totals');
$all=[];for($p=1;$p<=169;$p++)array_push($all,...array_column($finance->entriesPage([],$p)['rows'],'id'));$expected=Db::run($db,"SELECT e.id FROM finance_entries e LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id WHERE e.club_id=? AND e.status<>'cancelled' AND r.entry_id IS NULL ORDER BY e.document_date DESC,e.number DESC",['own-catalog-a'])->fetchAll(PDO::FETCH_COLUMN);$check($all===$expected&&count(array_unique($all))===1010,'every active whole ledger original appears exactly once in original default order');
foreach(['number','document_date','counterparty','amount_cents']as$sort)foreach(['asc','desc']as$order){$old=$finance->entries(['q'=>'Own original sorting marker']);usort($old,fn($a,$b)=>(($a[$sort]<=>$b[$sort])?:($a['number']<=>$b['number']))*($order==='desc'?-1:1));$page=$finance->entriesPage(['q'=>'Own original sorting marker'],1,$sort,$order);$check($page['rows']===array_slice($old,0,6)&&$page['totals']===Finance::entryTotals($old),'whole original fields totals and PHP numeric Unicode case sorting retained for '.$sort.'/'.$order);}
foreach([['status'=>'partial'],['status'=>'paid'],['status'=>'archive'],['status'=>'cancelled'],['status'=>'reversed'],['account'=>$bank],['kind'=>'expense'],['direction'=>'expense'],['q'=>'%_! ä🙂'],['from'=>'2026-10-01','to'=>'2026-10-01','kind'=>'income']]as$filter){$old=$finance->entries($filter);$page=$finance->entriesPage($filter);$check($page['total']===count($old)&&$page['rows']===array_slice($old,0,6)&&$page['totals']===Finance::entryTotals($old),'exact original financial filter and all filtered totals retained '.json_encode($filter,JSON_UNESCAPED_UNICODE));}
// Sparse open results must still include every match in the requested order.
$openScope=['status'=>'open','q'=>'Own extra original'];
$openRows=$finance->entries($openScope);
$openPage=$finance->entriesPage($openScope,1000000);
$check(count($openRows)===3&&$openPage['page']===1&&$openPage['rows']===$openRows
    &&$openPage['totals']===Finance::entryTotals($openRows),'sparse open receipts preserve totals, order and clamped page');
$check($finance->entriesPage(['status'=>'partial'])['rows'][0]['remaining_cents']===60&&$finance->entriesPage(['status'=>'archive'])['totals']['net']===0,'partial cents and archived exclusion retain original monetary meaning');$check($finance->entriesPage(['q'=>'Foreign'])['total']===0&&$foreign->entriesPage()['total']===1,'no foreign ledger facts or original amount enter own catalogue');
foreach([0,'01','1junk',[],1000001]as$bad)$deny(fn()=>$finance->entriesPage([],$bad),'malformed ledger page rejected');foreach([[[], 'desc'],['invented','desc'],['number',[]],['number','invented']]as[$sort,$order])$deny(fn()=>$finance->entriesPage([],1,$sort,$order),'malformed ledger sorting rejected');foreach([['kind'=>[]],['q'=>[]],['from'=>'2026-02-30'],['from'=>'2026-10-03','to'=>'2026-10-01']]as$filter)$deny(fn()=>$finance->entriesPage($filter),'malformed financial filter rejected without coercion');
$check(ownOriginalDatabaseHash($db,$tables)===$before,'all complete pages filters sorts and failures preserve every whole original database row');
$protected=['finance_entries','finance_transactions','finance_allocations','finance_reversals','accounting_positions','goods_donations'];$financial=ownOriginalDatabaseHash($db,$protected);$buffered=$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);$csv=$finance->export([]);$stream=fopen('php://temp','r+');fwrite($stream,substr($csv,3));rewind($stream);$header=fgetcsv($stream,null,';','"','');$csvRows=[];while(($row=fgetcsv($stream,null,';','"',''))!==false)$csvRows[]=$row;fclose($stream);$check(count($csvRows)===1010&&count($header)===13&&str_starts_with($csv,"\xEF\xBB\xBF"),'actual CSV contains all 1010 original rows and exact original thirteen columns and BOM');$check(str_contains($csv,"'=Own %_! ä🙂")&&!str_contains($csv,'Foreign money original'),'whole CSV preserves literal Unicode formula protection and own scope');$check($db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)===$buffered&&count($finance->accounts())===1,'complete unbuffered CSV restores original PDO query mode before another real account query');$check(ownOriginalDatabaseHash($db,$protected)===$financial,'actual complete CSV never changes original entries transactions allocations reversals positions or goods');
// A note-only match must keep every exported byte but never return the large
// private notes to PHP. Compare transfer on the same connection and result.
$db->beginTransaction();
try{
    $sentBytes=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Bytes_sent'")->fetchColumn(1);
    $start=$sentBytes();
    $plain=$finance->export([]);
    $cost=$sentBytes()-$start;
    $db->exec("UPDATE finance_entries SET notes=REPEAT('Internal receipt marker ',50) WHERE club_id='own-catalog-a'");
    $start=$sentBytes();
    $matched=$finance->export(['q'=>'Internal receipt marker']);
    $extra=$sentBytes()-$start-$cost;
    $check($csv===$plain&&$plain===$matched,'private note search preserves every original CSV byte in order');
    $check($extra<65536,'large private notes stay on the database server during CSV export');
}finally{$db->rollBack();}
$check(ownOriginalDatabaseHash($db,$protected)===$financial,'private note export leaves all original ledger rows intact after rollback');
Db::run($db,'UPDATE settings_roles SET finance_access=? WHERE club_id=? AND id=?',['read','own-catalog-a',$role]);$check($reader->entriesPage()['total']===1010,'finance reader without membership access can read the complete original ledger');Db::run($db,'UPDATE settings_roles SET finance_access=? WHERE club_id=? AND id=?',['none','own-catalog-a',$role]);$deny(fn()=>$reader->entriesPage(),'existing reader immediately honors current financial role withdrawal');$deny(fn()=>$reader->export([]),'existing reader cannot export after current financial role withdrawal');
final class OwnLedgerCommitSwitch extends PDO{public ?Closure$after=null;public function commit():bool{$ok=parent::commit();if($this->after){$f=$this->after;$this->after=null;$f();}return$ok;}}
$cfg=Kulturhus\Native\TestSupport::config();$switched=new OwnLedgerCommitSwitch('mysql:host='.$cfg['host'].';port='.$cfg['port'].';dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$switched->after=static fn()=>Db::run($db,"UPDATE actors SET club_id='own-catalog-b' WHERE id='own-price-admin'");$moving=new Finance($switched,'own-price-admin');try{$deny(fn()=>$moving->entriesPage(),'real accepted read COMMIT followed by another connection moving the actor cannot expose prior-club originals');}finally{Db::run($db,"UPDATE actors SET club_id='own-catalog-a' WHERE id='own-price-admin'");}$check(!$switched->inTransaction()&&ownOriginalDatabaseHash($db,$protected)===$financial,'declined original read leaves both connections and every monetary original intact');
if(getenv('DVM_FINANCE_CATALOGUE_BROWSER')==='1'&&(Kulturhus\Native\TestSupport::config()['label']??'')==='native-finance-catalogue'){
 require __DIR__.'/support/catalog-pricing-browser-fixture.php';$browser=ownCatalogPricingBrowser($db,['bank'=>$bank,'partial'=>$partial,'paid'=>$paid,'oldest'=>$ownIds[4],'totals'=>$first['totals']]);$original=ownOriginalDatabaseHash($db,$protected);
 try{$p=proc_open(['node',__DIR__.'/finance-catalogue-browser.mjs'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);while(($line=fgets($pipes[1]))!==false)echo$line;fclose($pipes[1]);if(proc_close($p)!==0)throw new RuntimeException('Actual whole finance catalogue browser failed');}finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);}
 $check(ownOriginalDatabaseHash($db,$protected)===$original,'actual complete controller originals filters and full CSV downloads retain every original financial and goods row');
}
echo json_encode(['checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
