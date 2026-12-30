<?php declare(strict_types=1);
if(($argv[1]??'')==='--library-page'){require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/autoload.php';$db=\Kulturhus\Native\TestSupport::db();$library=new \Kulturhus\Verein\DocumentLibrary(new \Kulturhus\Verein\Documents($db,'own-price-admin'));$page=$library->page(['scope'=>'finance','q'=>'unrelated'],1,6);echo json_encode(['total'=>$page['total'],'rows'=>count($page['rows']),'peak_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR);exit;}
require __DIR__.'/native-invoice-intake-review.php';
use Kulturhus\Native\Shared\Db;use Kulturhus\Verein\{DocumentLibrary,ManagerDocumentWorkflows,Documents};
$library=new DocumentLibrary($docs);$legacy=$docs->listing(['state'=>'all']);
$check($library->page(['state'=>'all'],1)['rows']===array_slice($legacy,0,25),'new general document page retains exact first twenty-five original rows');
$librarySelects=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$startReads=$librarySelects();
$library->page(['state'=>'all'],1,6);
$smallReads=$librarySelects()-$startReads;
$startReads=$librarySelects();
$large=$library->page(['state'=>'all'],1,100);
$check($librarySelects()-$startReads<=$smallReads+4&&$large['rows']===array_slice($legacy,0,100),'a hundred documents retain every exact field with bounded query growth');
foreach([['state'=>'active'],['state'=>'archived'],['state'=>'all','kind'=>'receipt'],['state'=>'trash'],['state'=>'active','unassigned'=>'1'],['state'=>'all','q'=>'unrelated'],['state'=>'all','folder'=>$docs->document($open)['folder_id'],'recursive'=>'1'],['state'=>'all','source_type'=>'entry','source_id'=>$entry]]as$filters){$old=$docs->listing($filters);$new=$library->page($filters,1,25);$check($new['total']===count($old)&&$new['rows']===array_slice($old,0,25),'bounded general selection preserves original state, kind, trash, notes, folder, source and unassigned semantics');}
$total=count($legacy);$last=$library->page(['state'=>'all'],999999,25);$check($last['total']===$total&&$last['rows']===array_slice($legacy,($last['page']-1)*25,25),'actual last general document page retains all original final entries');
$check(array_keys($docs->libraryIndex()[0])===['id','document_date','created_at'],'complete general index excludes every full note, file byte and document payload');
Db::run($db,"INSERT INTO actors(id,club_id,role,is_superuser) VALUES('own-library-settings','own-catalog-a','member',0)");Db::run($db,"INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version) VALUES('own-catalog-a','own-library-settings-role','Own settings-only reader','','none','none',1,1)");Db::run($db,"INSERT INTO settings_role_assignments VALUES('own-library-settings','own-catalog-a','own-library-settings-role',1)");
$empty=['values'=>array_fill_keys(['VEREINS_IBAN','VEREINS_BIC','KONTOINHABER','GLAEUBIGER_ID','PAYPAL_LINK'],'')];$bank=$empty;$bank['values']['VEREINS_IBAN']='Own original private financial marker';$previewData=['title'=>'Own original protected preview','kind'=>'preview','scope'=>'settings'];$preview=$docs->generated('Own original preview.pdf','%PDF-1.4',$previewData,bin2hex(random_bytes(16)),$bank);Db::run($db,"UPDATE documents SET scopes='[\"settings\"]' WHERE id=?",[$preview]);$settingsDocs=new Documents($db,'own-library-settings');$safe=$settingsDocs->generated('Own empty preview.pdf','%PDF-1.4',array_replace($previewData,['title'=>'Own original bank-free preview']),bin2hex(random_bytes(16)),$empty);$settingsLibrary=new DocumentLibrary($settingsDocs);
$check($settingsLibrary->page(['state'=>'all'])['total']===1&&$settingsLibrary->page(['state'=>'all'])['rows'][0]['id']===$safe,'original reconstructed preview finance protection applies before title, count or page disclosure');$check($library->page(['scope'=>'finance','kind'=>'preview'])['total']===1&&$library->page(['scope'=>'finance','kind'=>'preview'])['rows'][0]['id']===$preview,'effective original reconstructed preview scopes retain finance-filter discoverability');
// The latest stored snapshot can require finance access even if the legacy
// document row lists settings alone. Denied rows must never fill a page slot.
$db->beginTransaction();
try{
    $allowedIds=$guardedIds=[];
    for($i=0;$i<49;++$i){
        $id=substr(hash('sha256','library-preview-'.$i),0,32);
        $hasFinance=$i%3===0;
        $latest=$hasFinance?$preview:$safe;
        $first=$hasFinance?$safe:$preview;
        Db::run($db,"INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,notes,created_at,created_by,admission_only)
            SELECT club_id,?,folder_id,'Batch snapshot',kind,document_date,scopes,origin,notes,created_at,created_by,admission_only
            FROM documents WHERE club_id='own-catalog-a' AND id=?",[$id,$safe]);
        foreach([1=>$first,2=>$latest] as $revision=>$from){
            Db::run($db,"INSERT INTO document_files(club_id,document_id,revision,name,mime,bytes,sha256,created_at,created_by,snapshot)
                SELECT club_id,?,?,name,mime,bytes,sha256,created_at,created_by,snapshot
                FROM document_files WHERE club_id='own-catalog-a' AND document_id=? AND revision=1",[$id,$revision,$from]);
        }
        if($hasFinance)$guardedIds[]=$id;else $allowedIds[]=$id;
    }
    sort($allowedIds);sort($guardedIds);
    $query=['q'=>'Batch snapshot','kind'=>'preview'];
    $startReads=$librarySelects();
    $allowedPage=$settingsLibrary->page($query,9999,6);
    $reads=$librarySelects()-$startReads;
    $check($allowedPage['total']===32&&$allowedPage['page']===6&&array_column($allowedPage['rows'],'id')===array_slice($allowedIds,30)
        &&array_map('intval',array_column($allowedPage['rows'],'revision'))===[2,2],'mixed old previews use the current revision before clamping the last page');
    $check($reads<=$smallReads+10,'preview permissions use bounded reads for multiple pages');
    $check(array_column($docs->libraryIndex($query+['scope'=>'finance']),'id')===$guardedIds,'only the currently protected snapshots match finance');
    $choices=$settingsDocs->checkChoicePage('Batch snapshot',3);
    $check($choices['total']===32&&array_column($choices['rows'],'id')===array_slice($allowedIds,12,6),'check selection omits inaccessible previews before paging');
}finally{$db->rollBack();}
$check($settingsLibrary->count($query)===0,'no preview result carries into a new transaction');
// The index is the complete reference, independent of the bounded query.
$allKeys=$docs->libraryIndex(['state'=>'active'],true);
$freeKeys=array_values(array_filter($allKeys,static fn($r)=>$r['unassigned']));
foreach([false,true] as $onlyFree){
    $expectedKeys=$onlyFree?$freeKeys:$allKeys;
    foreach([[1,6],[2,6],[4,25],[PHP_INT_MAX,100]] as [$number,$size]){
        $selection=$library->overview($onlyFree?['unassigned'=>'1']:[],$number,$size);
        $slice=\Kulturhus\Verein\Pagination::slice($expectedKeys,$number,$size);
        $check($selection['total']===count($allKeys)&&$selection['unassigned']===count($freeKeys)
            &&$selection['page']['page']===$slice['page']&&$selection['page']['pages']===$slice['pages']
            &&$selection['page']['total']===count($expectedKeys)
            &&array_column($selection['page']['rows'],'id')===array_column($slice['rows'],'id'),
            'ordered library prefix preserves the complete tab counts and exact page');
    }
}
$first=$docs->libraryCandidates(['state'=>'active'],true,6);
$check(count($first['index'])<=12+2&&$first['total']===count($allKeys)&&$first['unassigned']===count($freeKeys),
    'ordinary assigned and unassigned keys stay bounded alongside the two previews');
$check($settingsLibrary->overview()['total']===1&&$settingsLibrary->overview()['unassigned']===0,
    'denied generated preview is excluded from both counters without displaying any page');
// With a tax notice configured, the current file MIME still decides assignment.
$db->beginTransaction();
try{
    Db::run($db,"INSERT INTO club_settings(club_id,section,payload,version,updated_at)
        VALUES('own-catalog-a','tax',?,1,UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE payload=VALUES(payload)",[json_encode(['notice_document_id'=>$open],JSON_THROW_ON_ERROR)]);
    $check($library->overview()['unassigned']===count($freeKeys),'a non-PDF upload is not silently treated as a notice');
    Db::run($db,"INSERT INTO document_files(club_id,document_id,revision,name,mime,bytes,sha256,created_at,created_by,snapshot)
        SELECT club_id,?,2,name,mime,bytes,sha256,created_at,created_by,snapshot FROM document_files
        WHERE club_id='own-catalog-a' AND document_id=? AND revision=1",[$open,$safe]);
    $notice=$library->overview(['unassigned'=>'1']);
    $check($notice['total']===count($allKeys)&&$notice['unassigned']===count($freeKeys)-1
        &&$notice['page']['total']===$notice['unassigned'],'only the current PDF revision is assigned to the tax notice');
    $check($docs->document($open)['revision']==2&&$library->count(['unassigned'=>'1'])===$notice['unassigned'],
        'notice assignment agrees across the filter and the tab total');
}finally{$db->rollBack();}
$check($library->overview()['unassigned']===count($freeKeys),'rolled back revision and tax setting leave no stale counter');
$sortLength=(int)$db->query('SELECT @@session.max_sort_length')->fetchColumn();
try{
    $db->exec('SET SESSION max_sort_length=16');
    $shortKeys=$docs->libraryCandidates(['state'=>'active'],true,6);
    $shortPage=$library->overview([],2,6);
    $check(count($shortKeys['index'])===count($allKeys)
        &&array_column($shortPage['page']['rows'],'id')===array_column(array_slice($allKeys,6,6),'id')
        &&(int)$db->query('SELECT @@session.max_sort_length')->fetchColumn()===16,
        'short server sort limits keep full keys for bytewise PHP ordering without changing the session');
}finally{$db->exec('SET SESSION max_sort_length='.$sortLength);}
$workflow=new ManagerDocumentWorkflows($db,'own-price-admin');$template=$workflow->store->saveTemplate('',0,['title'=>'Own exact original library template','fields'=>[['key'=>'note','label'=>'Original human note','type'=>'text','required'=>false]],'provenance'=>[]]);$workflow->store->publishTemplate($template,1);$assessment=$workflow->store->createDocument($template,'','Own original shared assessment');$source=$workflow->store->document($assessment);$summary=$workflow->store->librarySummary($assessment);$originalSummary=array_intersect_key($source,array_flip(['id','club_id','title','status','version','updated_at','attachments']));ksort($summary);ksort($originalSummary);$check($summary===$originalSummary,'HSE metadata source preserves exact original fields and attachment revision without reading risk values');
$combined=new DocumentLibrary($docs,$workflow);$all=$combined->page(['state'=>'all'],1,100);$check($all['total']===count($docs->listing(['state'=>'all']))+1&&count(array_unique(array_column($all['rows'],'id')))===count($all['rows']),'whole general library keeps original HSE source among central files without duplicates or source copies');$hse=$combined->page(['scope'=>'hse']);$check($hse['total']===1&&$hse['rows'][0]['route']===['view'=>'documents','tab'=>'workflows','wf_doc'=>$assessment,'wf_revision'=>1],'exact current HSE original route and revision remain separate from operational inspection');
$activeTotal=$combined->count(['state'=>'active']);
$unlinkedTotal=$combined->count(['state'=>'active','unassigned'=>'1']);
foreach([[],['unassigned'=>'1'],['state'=>'archived'],['scope'=>'finance'],['scope'=>'hse'],['q'=>'unrelated']] as $filters){
    $overview=$combined->overview($filters,2,6);
    $check($overview['total']===$activeTotal&&$overview['unassigned']===$unlinkedTotal&&$overview['page']===$combined->page($filters,2,6),
        'navigation totals and selected page retain independent counts, scope, search and HSE originals');
}
$check($settingsLibrary->overview([])['page']===$settingsLibrary->page([],1,6),'protected previews remain private in the combined library');
$deny(fn()=>$docs->documentPage([$open,$foreign]),'no mixed-club batch even if the first original is visible');
$p=proc_open([...\Kulturhus\Native\TestSupport::phpCommand(),'-d','memory_limit=16M',__FILE__,'--library-page'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$result=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);if($exit!==0)throw new RuntimeException('Cold general original library failed: '.substr($error!==''?$error:$result,0,400));$cold=json_decode($result,true,512,JSON_THROW_ON_ERROR);$check($cold['total']===2000&&$cold['rows']===6&&$cold['peak_bytes']<=16*1024*1024,'actual cold sixteen-megabyte general catalogue delivers six exact originals using only compact complete source keys');
$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$before=ownOriginalDatabaseHash($db,$tables);$combined->page(['scope'=>'hse']);$settingsLibrary->page(['state'=>'all']);$library->page(['state'=>'all','unassigned'=>'1']);$check(ownOriginalDatabaseHash($db,$tables)===$before,'general catalogue, original preview and HSE summary reads preserve every complete earlier row');
if(getenv('DVM_DOCUMENT_LIBRARY_BROWSER')==='1'){
 require __DIR__.'/support/catalog-pricing-browser-fixture.php';$browser=ownCatalogPricingBrowser($db,['open'=>$open,'archived'=>$archived,'foreign'=>$foreign,'guarded'=>$guarded,'trash'=>$trash,'folder'=>$docs->document($open)['folder_id']]);$protected=array_values(array_diff($tables,['native_auth_sessions']));$originalHash=ownOriginalDatabaseHash($db,$protected);
 try{$p=proc_open(['node',__DIR__.'/document-library-browser.mjs'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);while(($line=fgets($pipes[1]))!==false)echo$line;fclose($pipes[1]);if(proc_close($p)!==0)throw new RuntimeException('Actual general document library browser failed');$check(ownOriginalDatabaseHash($db,$protected)===$originalHash,'actual general library filter, source, page and original return preserve all previous records and bytes');}finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);}
}
echo json_encode(['suite'=>'native-document-library','checks'=>$n,'unrelated_originals'=>2000,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
