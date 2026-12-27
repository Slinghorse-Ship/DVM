<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__,2).'/vendor/autoload.php';
require dirname(__DIR__).'/src/bootstrap.php';
require __DIR__.'/support/editorial-browser-fixture.php';
require __DIR__.'/support/original-database-hash.php';

use Kulturhus\Native\Appearance\{Schema,Preferences,Values,View,Conflict};
use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Native\Integration\{ManagerBridge,ManagerPage,ManagerPageSettings};
use Kulturhus\Native\Auth\SessionAccess;
use Kulturhus\Native\TestSupport;
use Kulturhus\Verein\{Settings,SettingsSchema};

$db=TestSupport::db();\Kulturhus\Native\Installer\SchemaRegistry::install($db);TestSupport::seed($db);Schema::install($db);Schema::install($db);
$fixture=ownEditorialBrowserFixture($db);$auth=\Kulturhus\Native\Auth\Runtime::service($db);$checks=0;
function appearanceCheck(bool $ok,string $label):void{global$checks;if(!$ok)throw new RuntimeException('FAIL '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function appearanceDeny(callable $action,string $label,bool $conflict=false):void{try{$action();}catch(DomainException $error){appearanceCheck(!$conflict||$error instanceof Conflict,$label);return;}throw new RuntimeException('FAIL expected refusal '.$label);}
$access=new SessionAccess($db,$auth,$fixture['accounts']['admin']['token']);$preferences=new Preferences($db,$access);$settings=new Settings($db,$fixture['accounts']['admin']['actor']);
// Use a real manager connection for the read-only and concurrent save paths.
$cfg = TestSupport::config();
$connect = static fn() => \Kulturhus\Verein\Database::connect(
    'mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4', $cfg['username'], $cfg['password']
);
$manager = $connect();
$previewQuery=['view'=>'finance','tab'=>'contribution-mails'];
$previewPost=['action'=>'contribution-run-native','contributionrun_intent'=>'annual','data'=>['day'=>'2026-01-01']];
$acceptPost=array_replace($previewPost,['contributionrun_intent'=>'accept','contributionrun_approved'=>'1']);
appearanceCheck(ManagerPage::contributionPreview($previewQuery,$previewPost,[])
    &&!ManagerPage::personalCommand($previewQuery,$previewPost,[])
    &&!ManagerPage::contributionPreview($previewQuery,$acceptPost,[])
    &&ManagerPage::personalCommand($previewQuery,$acceptPost,[])
    &&!ManagerPage::contributionPreview($previewQuery,$previewPost,['file'=>[]])
    &&!ManagerPage::contributionPreview($previewQuery+['native_endpoint'=>'other'],$previewPost,[])
    &&!ManagerPage::contributionPreview($previewQuery,$previewPost+['contributionrun_approved'=>'1'],[]),
    'only an exact non-approving contribution preview can use the read-only page');
foreach(['de','en'] as $locale){
    $labels=require dirname(__DIR__).'/native/Language/compiled-'.$locale.'.php';
    appearanceCheck($labels===\Kulturhus\Native\Language\ManagerMessages::build($locale),
        'packaged manager labels match the complete '.$locale.' dictionary');
}
unset($labels);


$blocker = $connect();
$guarded = \Kulturhus\Native\Auth\Runtime::service($manager);
$device = $guarded->passwordLogin('workflow-member@example.invalid', 'Own isolated workflow password 2026!', 'personal-device');
$day = $guarded->selectSessionDuration($device['session_token'], 'day')['session_token'];
$bridge = ManagerBridge::fromNativeSession($manager, $guarded, $day);
$ownAccess = $bridge->personalAccess();
$personal = new Preferences($manager, $ownAccess);
appearanceCheck($ownAccess->websiteCapabilities() === [], 'personal member access has no implicit website rights');
$originalName = \Kulturhus\Native\Shared\Identity::forClub($manager,$ownAccess->club())['name'];
appearanceCheck(\Kulturhus\Native\Shared\Identity::displayName($manager,$ownAccess) === $originalName, 'header uses original club name');
$manager->beginTransaction();
try {
    Db::run($manager, "INSERT INTO club_settings VALUES(?, 'club', ?, 1, ?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)",
        [$fixture['club'],json_encode(['name'=>'Own header club']),gmdate('c')]);
    appearanceCheck(\Kulturhus\Native\Shared\Identity::displayName($manager,$ownAccess) === 'Own header club',
        'updated manager name overrides native fallback immediately');
} finally {
    $manager->rollBack();
}
$blocker->beginTransaction();
try {
    $default = $personal->state();
    $updated = $personal->save(['admin_color'=>'dark'], $default['version'], $default['scope']);
    appearanceCheck($updated['version'] === 1 && $updated['data']['admin_color'] === 'dark',
        'own first save with sliding session completes while unrelated manager writer is active');
    appearanceDeny(fn() => $personal->save([], 0, $default['scope']), 'concurrent stale appearance edit rejected', true);
    appearanceCheck($blocker->inTransaction() && !$manager->inTransaction(), 'separate transaction lifetimes preserved');
} finally {
    $blocker->rollBack();
}
$selects = static fn() => (int)$manager->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
// Installed communication features share one read on this page only.
$editorFeatures=static fn()=>[
    \Kulturhus\Native\Communication\DocumentAttachments::installed($manager),
    \Kulturhus\Native\Communication\EditionSaveRequests::installed($manager),
    (new \Kulturhus\Native\Communication\EventDrafts($manager,$ownAccess,'press'))->installed(),
    (new \Kulturhus\Native\Communication\EventDrafts($manager,$ownAccess,'social'))->installed(),
    \Kulturhus\Native\Cms\MediaAvailability::installed($manager),
];
$directFeatures=$editorFeatures();
foreach([1,2] as $pass){
    $manager->beginPageRead();
    try{
        $before=$selects();
        appearanceCheck($editorFeatures()===$directFeatures && $editorFeatures()===$directFeatures && $selects()-$before===1,
            'editor schema matches independent checks once per page '.$pass);
    }finally{$manager->rollBack();}
}
$before = $selects();
$ownAccess->readView(static function () use ($ownAccess): void {
    for ($i=0; $i<20; $i++) {
        $ownAccess->user();
        $ownAccess->managerActor();
        $ownAccess->websiteCapabilities();
    }
});
appearanceCheck($selects()-$before === 2 && !$manager->inTransaction(), 'one session and one role query per header');
appearanceDeny(fn() => $ownAccess->readView(static fn() => throw new DomainException('render failed')), 'render errors propagate');
appearanceCheck(!$manager->inTransaction(), 'failed header releases shared locks');
// The menu can consume a read model but may not grant any service permission.
$oldManager=getenv('KH_NATIVE_MANAGER');
$oldAuth=getenv('VEREIN_AUTH');
putenv('KH_NATIVE_MANAGER=1');
putenv('VEREIN_AUTH=native');
try {
    foreach ([
        ['view'=>'finance','tab'=>'tax','tax_year'=>'2025','tax_preview'=>'annual'],
        ['view'=>'finance','tab'=>'tax','tax_review'=>'1','year'=>'2025','q'=>'Bank'],
        ['view'=>'finance','tab'=>'tax','tax_entries'=>'1','issue'=>'missing','p'=>'2'],
        ['view'=>'dashboard','period'=>'3'], ['view'=>'website','tab'=>'news'],
        ['view'=>'finance','tab'=>'receipts','page'=>'2'], ['view'=>'documents','tab'=>'workflows'],
        ['view'=>'portal','tab'=>'own'], ['view'=>'portal','tab'=>'card'], ['view'=>'calendar'], ['view'=>'settings','section'=>'bank'],
        ['view'=>'help','help_topic'=>'access'], ['view'=>'members','list'=>'birthdays'],
    ] as $route) {
        appearanceCheck(ManagerPage::supports($route,'GET') && ManagerPage::supports($route,'HEAD')
            && !ManagerPage::supports($route,'POST') && !ManagerPage::supports($route+['download'=>'1'],'GET')
            && !ManagerPage::supports($route+['native_endpoint'=>'1'],'GET'),'bounded manager page '.$route['view']);
    }
    foreach ([['view'=>'chat','native_item'=>str_repeat('a',32),'chat_before'=>'22'],['view'=>'chat'],['view'=>'chat','chat_page'=>'2'],['view'=>'settings','tab'=>'roles','roles_q'=>'A'],['view'=>'settings','tab'=>'roles'],['tab'=>'account','view'=>'settings']] as $route) {
        appearanceCheck(ManagerPage::directory($route,'GET') && !ManagerPage::supports($route,'GET')
            && !ManagerPage::directory($route,'POST') && !ManagerPage::directory($route+['id'=>'1'],'GET'),
            'full directory before page '.$route['view']);
    }
    appearanceCheck(!ManagerPage::directory(['view'=>'chat','native_item'=>'bad'],'GET')
        && !ManagerPage::directory(['view'=>'chat','chat_before'=>'22'],'GET')
        && !ManagerPage::supports(['view'=>'members','id'=>'other'],'GET')
        && !ManagerPage::supports(['view'=>'finance','tab'=>'unknown'],'GET')
        && !ManagerPage::supports(['view'=>'calendar','q'=>[]],'GET')
        && !ManagerPage::supports(['view'=>'settings','tab'=>'status','status_json'=>'1'],'GET'),
        'unknown, detail, malformed and endpoint requests retain independent checks');
    // A real, populated member page including a saved filter and a local pending bank notice.
    $owner=$fixture['accounts']['admin'];
    $profile=new Settings($manager,$owner['actor']);
    $manager->beginTransaction();
    try{
        $version=$profile->section('account')['version'];
        $before=$selects();
        $profile->saveAppearance(['admin_color'=>'dark'],$version);
        appearanceCheck($selects()-$before===2 && $profile->section('account')['version']===$version+1,
            'one owner and profile lock plus one authorization for the appearance save');
        appearanceDeny(fn()=>$profile->saveAppearance(['admin_color'=>'light'],$version),'stale concurrent appearance change rejected');
    }finally{$manager->rollBack();}
    $registry=new \Kulturhus\Verein\Registry($manager,$owner['actor']);
    $person=$registry->saveContact(null,0,'person','Synthetic Catalogue','','');
    $registry->addMembership($person,'CAT-001','aktiv','2020-01-01');
    $blocker->beginTransaction();
    try{
        $savedList=$registry->saveList('Synthetic Filter',['list'=>'current']);
        appearanceDeny(fn()=>$registry->saveList('Synthetic Filter',['list'=>'all']),'shared saved list name remains unique');
        $temporary=$registry->saveList('Temporary Filter',['list'=>'all']);
        $registry->deleteList($temporary);
        appearanceCheck($blocker->inTransaction()&&!$manager->inTransaction(),'independent list changes do not queue behind another writer');
    }finally{$blocker->rollBack();}
    $club=$fixture['club'];
    $viewer=static fn()=>\Kulturhus\Verein\Permissions::dashboardViewer($manager,$owner['actor']);
    $second=$fixture['accounts']['member']['actor'];
    Db::run($manager,"UPDATE actors SET contact_id=? WHERE club_id=? AND id=?",[$person,$club,$owner['actor']]);
    Db::run($manager,"INSERT INTO admission_board VALUES(?,?,'1. Vorstand',1,1)",[$club,$owner['actor']]);
    try{
        ManagerBridge::fromNativeSession($manager,$guarded,$owner['token'])->personalAccess();
        $before=$selects();
        $binding=ManagerBridge::bindPage($manager,$guarded,$owner['token'],dashboard:true);
        appearanceCheck($binding!==null,'the dashboard verifies the current projection');
        [,,,,$releaseDashboard]=$binding;
        try{
            appearanceCheck($viewer()===[['id'=>$person,'name'=>'Synthetic Catalogue'],true] && $selects()===$before+1,
                'profile and sole active chair come from one verified session read');
            $before=$selects();
            (new \Kulturhus\Verein\Finance($manager,$owner['actor']))->dashboardOverview('2025-01-01','2025-12-31');
            appearanceCheck($selects()===$before+1,'monthly figures and account preview share one page read');
            $blocker->exec('START TRANSACTION');
            try{
                try{
                    Db::run($blocker,'SELECT id FROM contacts WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$person]);
                    throw new RuntimeException('Dashboard profile was not locked');
                }catch(PDOException $e){
                    appearanceCheck((int)$e->errorInfo[1]===3572,'profile stays locked until this page is released');
                }
            }finally{$blocker->rollBack();}
        }finally{$releaseDashboard();}
        appearanceCheck($viewer()===null,'dashboard facts expire at the end of the read');
        Db::run($manager,"INSERT INTO admission_board VALUES(?,?,'1. Vorstand',1,1)",[$club,$second]);
        $binding=ManagerBridge::bindPage($manager,$guarded,$owner['token'],dashboard:true);
        appearanceCheck($binding!==null,'the dashboard verifies the current projection');
        [,,,,$releaseDashboard]=$binding;
        try{
            appearanceCheck($viewer()[1]===false,'two active chairs grant no review access');
            $blocker->exec('START TRANSACTION');
            try{
                try{
                    Db::run($blocker,'SELECT actor_id FROM admission_board WHERE club_id=? AND actor_id=? FOR UPDATE NOWAIT',[$club,$second]);
                    throw new RuntimeException('Competing chair was not locked');
                }catch(PDOException $e){
                    appearanceCheck((int)$e->errorInfo[1]===3572,'other chair candidates are locked inside the subquery');
                }
            }finally{$blocker->rollBack();}
        }finally{$releaseDashboard();}
    }finally{
        Db::run($manager,'DELETE FROM admission_board WHERE club_id=? AND actor_id IN (?,?)',[$club,$owner['actor'],$second]);
        Db::run($manager,'UPDATE actors SET contact_id=NULL WHERE club_id=? AND id=?',[$club,$owner['actor']]);
        ManagerBridge::fromNativeSession($manager,$guarded,$owner['token'])->personalAccess();
    }
    $before=$selects();
    [,,,$commandAccess,$releaseCommand]=ManagerBridge::bindPage($manager,$guarded,$owner['token'],identityOnly:true);
    try {
        appearanceCheck($commandAccess->managerActor()===$owner['actor'] && $selects()-$before===1
            && $commandAccess->pageDisplay($manager)===null
            && \Kulturhus\Verein\Permissions::pageModules($manager)===null,
            'command resolves identity and permissions without building display or menu data');
    } finally { $releaseCommand(); }
    appearanceCheck(!$manager->inTransaction() && !\Kulturhus\Verein\Permissions::verifiedPage($manager,$owner['actor']),
        'the read transaction and cached authorization end before dispatch');
    require_once dirname(__DIR__).'/src/Auth/ManagerWorkflowAccess.php';
    $picker=new \Kulturhus\Verein\ManagerWorkflowAccess($manager,$owner['actor']);
    $expectedPeople=$picker->participants();
    $before=$selects();
    [,,,$normalAccess,$endNormal]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck($viewer()===null,'unlocked menu hints cannot be used as dashboard authorization');
        $normal=ManagerPageSettings::load($manager,$normalAccess,['view'=>'members']);
        $normalPage=$registry->contactPage(['list'=>'current'],1,25,2025);
        appearanceCheck($selects()-$before===2 && $normalPage['total']===1 && !$normal['approvals'] && !$normal['lists'],
            'two reads for the normal member catalogue with dues and an empty bank queue');
        $before=$selects();
        appearanceCheck($picker->participants()===$expectedPeople && $selects()-$before===2,
            'workflow names and document rights match per-account checks with two bulk reads');
        $modules=\Kulturhus\Verein\Permissions::pageModules($manager);
        $before=$selects();
        appearanceCheck($modules['bank_sources'] && $modules['excess_returns'] && $modules['reimbursement_actions']
            && $modules['outgoing_invoices'] && $modules['schema_version']===\Kulturhus\Verein\Database::SCHEMA_VERSION
            && \Kulturhus\Verein\BankEvidence::groupsAvailable($manager)
            && \Kulturhus\Verein\Finance::excessReturnsAvailable($manager) && $selects()===$before,
            'bank source and refund capabilities share the authenticated page without a schema query');
        appearanceCheck($modules['inspections'] && $modules['workflows'] && (int)$modules['funding_tables']===3,
            'installed modules are detected during the normal page read');
    }finally{$endNormal();}
    // Exercise the compatibility path on the disposable schema, then reuse the same connection.
    $db->exec('RENAME TABLE dwf_inspection_versions TO own_missing_inspection_versions');
    try{
        [,,,$incompleteAccess,$releaseIncomplete]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
        try{
            $partial=\Kulturhus\Verein\Permissions::pageModules($manager);
            appearanceCheck($partial!==null && !$partial['inspections'] && $partial['workflows']
                && (int)$partial['funding_tables']===3 && $incompleteAccess->managerActor()===$owner['actor'],
                'missing optional table disables only the affected module on a verified page');
        }finally{$releaseIncomplete();}
    }finally{$db->exec('RENAME TABLE own_missing_inspection_versions TO dwf_inspection_versions');}
    $db->exec('RENAME TABLE bank_transaction_sources TO own_missing_sources, finance_excess_returns TO own_missing_excess, bank_payment_group_links TO own_missing_group_links');
    try{
        [,,,,$releaseBank]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
        try{
            $partial=\Kulturhus\Verein\Permissions::pageModules($manager);
            $before=$selects();
            appearanceCheck(!$partial['bank_sources'] && !$partial['excess_returns'] && $partial['inspections']
                && !\Kulturhus\Verein\BankEvidence::groupsAvailable($manager)
                && !\Kulturhus\Verein\Finance::excessReturnsAvailable($manager) && $selects()===$before,
                'missing banking tables preserve other modules and the negative result for this page');
        }finally{$releaseBank();}
    }finally{$db->exec('RENAME TABLE own_missing_sources TO bank_transaction_sources, own_missing_excess TO finance_excess_returns, own_missing_group_links TO bank_payment_group_links');}
    [,,,,$releaseRestored]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck(\Kulturhus\Verein\Permissions::pageModules($manager)===$modules,
            'restored module is visible on the next page without restarting PHP');
    }finally{$releaseRestored();}
    $taxAccess=new \Kulturhus\Verein\WorkspaceAccess($manager,$owner['actor'],$club);
    $bookValues=['view'=>'finance','tab'=>'book-values'];
    [,,,,$endTax]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $before=$selects();
        appearanceCheck(!$taxAccess->allows($bookValues) && !$taxAccess->depreciationEnabled() && $selects()===$before,
            'book values are off without tax settings and require no additional read');
    }finally{$endTax();}
    Db::run($manager,"INSERT INTO club_settings VALUES(?, 'tax', ?, 1, ?)",
        [$club,json_encode(['accounting_basis'=>'balance']),gmdate('c')]);
    try{
        [,,,,$endTax]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
        try{
            $before=$selects();
            appearanceCheck($taxAccess->allows($bookValues) && $taxAccess->depreciationEnabled() && $selects()===$before,
                'the next finance page uses its own balance setting from the verified viewer');
        }finally{$endTax();}
    }finally{Db::run($manager,"DELETE FROM club_settings WHERE club_id=? AND section='tax'",[$club]);}
    appearanceCheck(!$taxAccess->depreciationEnabled(),'closing the page drops the depreciation hint');
    Db::run($manager,'INSERT INTO finance_accounts VALUES(?,?,?,?,?,?)',['budget-bank',$club,'Synthetic notice','offline',0,'2026-01-01']);
    $filters=new \Kulturhus\Verein\Finance($manager,$owner['actor']);
    $bankOriginal=$filters->account('budget-bank');
    [,,,,$endOptions]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $before=$selects();
        $options=$filters->paymentAccountOptions();
        appearanceCheck($options===$filters->paymentAccountOptions() && $selects()===$before+1
            && array_column($options,null,'id')['budget-bank']===['id'=>'budget-bank','name'=>'Synthetic notice','kind'=>'offline'],
            'account filters share one projection without balances for the current page');
        $accounts=array_column($filters->paymentAccounts(),null,'id');
        appearanceCheck($accounts['budget-bank']['balance_cents']===0 && $filters->paymentAccountOptions()===$options,
            'the bank overview still receives the full ledger balance');
        $before=$selects();
        appearanceCheck($filters->account('budget-bank')===$bankOriginal
            && $filters->account('budget-bank')===$bankOriginal && $selects()===$before,
            'journal and page filters reuse the exact original account without exposing settings or repeating queries');
        $schedule=new \Kulturhus\Verein\FintsScheduledSync($manager,$owner['actor'],dirname(getenv('KH_NATIVE_TEST_CONFIG')));
        appearanceCheck($schedule->overview('budget-bank')===[] && $selects()===$before+1,
            'verified bank schedule needs one read, including the empty result');
        $before=$selects();
        appearanceCheck($filters->accountSettings('budget-bank')===['fints_read'=>1,'fints_write'=>0,'active'=>1,'tax_account'=>'','version'=>0]
            && $selects()-$before===1,'the payment page reads default switches without taking a write lock');
        appearanceDeny(fn()=>$filters->accountSettings('unavailable-bank'),'the read path cannot invent an unavailable account');
    }finally{$endOptions();}
    Db::run($manager,'INSERT INTO finance_account_settings(club_id,account_id,active) VALUES(?,?,0)',[$club,'budget-bank']);
    try{
        [,,,,$endOptions]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
        try{
            appearanceCheck(!in_array('budget-bank',array_column($filters->paymentAccountOptions(),'id'),true),
                'a disabled bank disappears from the next authorized page');
            appearanceDeny(fn()=>$filters->requireActiveAccount('budget-bank'),'the locked payment read still rejects a disabled bank');
            $blocker->exec('START TRANSACTION');
            try{
                try{
                    Db::run($blocker,'SELECT active FROM finance_account_settings WHERE club_id=? AND account_id=? FOR UPDATE NOWAIT',[$club,'budget-bank']);
                    throw new RuntimeException('A payment page lost its bank setting lock');
                }catch(PDOException $failure){
                    appearanceCheck((int)$failure->errorInfo[1]===3572,'a concurrent writer cannot change the account during payment review');
                }
            }finally{$blocker->rollBack();}
        }finally{$endOptions();}
    }finally{Db::run($manager,'DELETE FROM finance_account_settings WHERE club_id=? AND account_id=?',[$club,'budget-bank']);}
    Db::run($manager,'INSERT INTO bank_account_mappings VALUES(?,?,?,?,?,?,?,?,?)',
        [$club,'budget-map','fints','PRODUCTION',hash('sha256','local-fixture'),'budget-bank','Synthetic notice',$owner['actor'],gmdate('c')]);
    Db::run($manager,'INSERT INTO fints_sync_runs(club_id,id,mapping_id,window_key,state,started_at) VALUES(?,?,?,?,?,?)',
        [$club,'budget-run','budget-map','synthetic-window','needs_auth',gmdate('c')]);
    $reference=new \Kulturhus\Verein\Finance($manager,$owner['actor']);
    $notices=$reference->pendingBankApprovals();
    $states=$reference->memberPaymentStates([$person],2025);
    $menu = static fn($access) => [\Kulturhus\Verein\ManagerNavigation::groups($access),\Kulturhus\Verein\ManagerNavigation::search($access)];
    foreach ($fixture['accounts'] as $name=>$account) {
        $workspace = new \Kulturhus\Verein\WorkspaceAccess($manager,$account['actor'],$fixture['club']);
        $expected = \Kulturhus\Verein\Permissions::navigationRead(static fn()=>$menu($workspace));
        $before=$selects();
        $standalone=\Kulturhus\Verein\Permissions::navigationRead(static fn()=>$menu($workspace->forMenu()));
        appearanceCheck($standalone===$expected && $selects()-$before===1,'one viewer read for matching menu and search '.$name);
        $facts=\Kulturhus\Verein\NavigationFacts::load($manager,['club_id'=>$club,'id'=>$account['actor']]);
        appearanceCheck($facts!==null,'standalone viewer resolves in this club '.$name);
        $expectedName=trim((string)$facts['login_name'])!==''?$facts['login_name']:$facts['fallback_name'];
        $referenceAccess=ManagerBridge::fromNativeSession($manager,$guarded,$account['token'])->personalAccess();
        $expectedIdentity=\Kulturhus\Native\Shared\Identity::forClub($manager,$referenceAccess->club());
        $expectedAppearance=(new Preferences($manager,$referenceAccess))->state();
        $expectedSetup=(new Settings($manager,$account['actor']))->setupStatus();
        $expectedLanguage=(new \Kulturhus\Native\Language\Catalog($manager,$referenceAccess))->interfacePack();
        if($name==='admin'){
            $compiledBrowser=require dirname(__DIR__).'/native/Language/compiled-browser.php';
            $json=\Kulturhus\Native\Language\ManagerMessages::browserJson($expectedLanguage['messages']);
            appearanceCheck(($expectedLanguage['builtinGerman']??false)
                &&$compiledBrowser===['json'=>$json,'attribute'=>htmlspecialchars($json,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')],
                'built-in browser messages and safe HTML match the default catalogue');
        }
        $before=$selects();
        $binding=ManagerBridge::bindPage($manager,$guarded,$account['token']);
        appearanceCheck($binding!==null && $selects()-$before===1,'combined session, grants and role '.$name);
        [,,,$catalogueAccess,$endCatalogue]=$binding;
        try {
            $bound=\Kulturhus\Verein\Permissions::boundPageActor($manager,$account['actor']);
            appearanceCheck($bound['_name']===$expectedName && $bound['club_id']===$club && $selects()-$before===1,
                'locked session and standalone menu resolve the same viewer without another lookup '.$name);
            $expectedReads=$name==='admin'?2:1;
            $display=ManagerPageSettings::load($manager,$catalogueAccess,['view'=>'members','show_lists'=>'1']);
            $labels=new \Kulturhus\Native\Language\Catalog($manager,$catalogueAccess);
            appearanceCheck($display['appearance']===$expectedAppearance && $labels->interfacePack()===$expectedLanguage
                && $labels->locale()===$expectedLanguage['locale']
                && \Kulturhus\Native\Shared\Identity::forClub($manager,$catalogueAccess->club())===$expectedIdentity
                && $selects()-$before===$expectedReads,'shared language, branding and versioned appearance '.$name);
            $entries=\Kulturhus\Verein\Permissions::navigationRead(static fn()=>$menu($workspace->forMenu()));
            $catalogueAllowed=$workspace->allows(['view'=>'members','list'=>'current']);
            appearanceCheck($entries===$expected && $selects()-$before===$expectedReads,'display, optional bank hints and menu '.$name);
            if ($name==='admin') {
                $page=$registry->contactPage(['list'=>'current'],1,25,2025);
                appearanceCheck($catalogueAllowed && $selects()-$before===3 && $page['total']===1 &&
                    $page['dues']['states']===$states && $display['lists'][0]['id']===$savedList &&
                    count($notices)===1 && $display['approvals']==$notices,'three reads include member dues, saved list and pending approval');
            } else {
                appearanceCheck(!$catalogueAllowed && !$display['lists'] && !$display['approvals'],'no catalogue data or bank hints for '.$name);
            }
            $start=$selects();
            appearanceCheck((new Settings($manager,$account['actor']))->setupStatus()===$expectedSetup
                && $selects()-$start<=1,'dashboard indicators match direct reads '.$name);
        } finally {
            $endCatalogue();
        }
        appearanceCheck(ManagerPageSettings::identity($manager,$referenceAccess->club())===null,
            'no prepared branding outside page '.$name);
        $viewer=ManagerBridge::fromNativeSession($manager,$guarded,$account['token']);
        [$active,$release]=$viewer->personalPage();
        try {
            $before=$selects();
            $projected=\Kulturhus\Verein\Permissions::navigationRead(static fn()=>$menu($workspace->forMenu()));
            appearanceCheck($projected===$expected && $active->managerActor()===$account['actor'] && $selects()===$before,
                'no additional SQL for menu and search within personal page '.$name);
            try {
                $manager->exec('UPDATE actors SET active=active WHERE 1=0');
                throw new RuntimeException('Unexpected writable page');
            } catch (PDOException $denied) {
                appearanceCheck((int)$denied->errorInfo[1]===1792,'database blocks writes during page read '.$name);
            }
        } finally {
            $release();
        }
        appearanceCheck(!$manager->inTransaction() && $manager->pageRead()===null,'page releases locks '.$name);
    }
    $directoryBridge=ManagerBridge::fromNativeSession($manager,$guarded,$owner['token']);
    $expectedDirectory=$directoryBridge->access()->directory('chat');
    $chatAccess=$directoryBridge->access();
    $chat=new \Kulturhus\Native\Chat\Workspace($manager,$chatAccess);
    $room=$chat->create('Synthetic meeting',[ManagerBridge::actorKey($fixture['accounts']['member']['actor'],$club)])['id'];
    $blocker->beginTransaction();
    try{
        $before=$selects();
        $sent=$chat->send($room,'Test',bin2hex(random_bytes(16)));
        echo 'Chat send SELECTs ',($selects()-$before),PHP_EOL;
        $chat->edit($room,(int)$sent['seq'],'Updated',1);
        $polls=new \Kulturhus\Native\Chat\Polls($manager,$chatAccess);
        $poll=$polls->create($room,'Test?',['A','B'],null,bin2hex(random_bytes(16)));
        $polls->vote($room,$poll['id'],2,0,bin2hex(random_bytes(16)));
        appearanceCheck($blocker->inTransaction()&&!$manager->inTransaction(),'chat writes use independent thread locks');
    }finally{$blocker->rollBack();}
    $badge=['native_endpoint'=>'chat-status','item'=>'','chat_badge'=>'1'];
    appearanceCheck(ManagerPage::supports($badge,'GET') && !ManagerPage::supports($badge,'POST')
        && !ManagerPage::supports(array_replace($badge,['item'=>$room]),'GET')
        && !ManagerPage::supports($badge+['other'=>'1'],'GET'),'only the exact personal chat badge uses the individual read');
    $expectedBadge=\Kulturhus\Native\Chat\Catalogue::badge($manager,$chatAccess);
    $before=$selects();
    [,,,$badgeAccess,$finishBadge]=ManagerBridge::bindPage($manager,$guarded,$owner['token'],identityOnly:true);
    try{
        $status=(new \Kulturhus\Native\Web\ChatView($manager,$badgeAccess,$fixture['root'].'/chat-files'))->status('',$badge);
        appearanceCheck($status===$expectedBadge && $selects()-$before===2,'session and badge need two reads without the full directory');
    }finally{$finishBadge();}
    $before=$selects();
    $directoryRead=ManagerBridge::bindPage($manager,$guarded,$owner['token'],true);
    appearanceCheck($directoryRead!==null,'current club directory is available');
    [,,,$directoryAccess,$releaseDirectory]=$directoryRead;
    try{
        $guard=ManagerBridge::sessionGuard($manager,$owner['actor'],$owner['token']);
        $guard();
        appearanceCheck($directoryAccess->directory('chat')===$expectedDirectory && $selects()-$before===3,
            'session and full club directory in three reads including the nested guard');
        $before=$selects();
        $view=new \Kulturhus\Native\Web\ChatView($manager,$directoryAccess,$fixture['root'].'/chat-files');
        $html=$view->manager($room);
        echo 'Chat room SELECTs ',($selects()-$before),PHP_EOL;
        appearanceCheck(str_contains($html,'Updated')&&str_contains($html,'Test?'),'full chat with poll renders in the read-only page');
        appearanceDeny(fn()=>ManagerBridge::sessionGuard($manager,$owner['actor'],$day)(),
            'a different authenticated account cannot reuse the bound page');
    }finally{$releaseDirectory();}
    $before=$selects();
    $guard();
    appearanceCheck($selects()>$before,'nested guard reauthenticates after release');
    $memberId=ManagerBridge::actorKey($fixture['accounts']['member']['actor'],$club);
    Db::run($manager,"UPDATE native_users SET name='Synthetic stale projection' WHERE id=?",[$memberId]);
    appearanceCheck(ManagerBridge::bindPage($manager,$guarded,$owner['token'],true)===null&&!$manager->inTransaction(),
        'a stale second identity releases all page locks before repair');
    appearanceCheck($directoryBridge->access()->directory('chat')===$expectedDirectory,'regular repair restores the original directory');

    foreach(['2000-02-29','1996-02-29','1980-03-01','1991-04-02','1988-02-29','1984-02-29'] as $i=>$birthday){
        $person=$registry->saveContact(null,0,'person','Synthetic '.$i,'','',['birthday'=>$birthday]);
        if($i!==3)$registry->addMembership($person,'DASH-'.$i,$i%2?'aktiv':'passiv','2020-02-29');
    }
    foreach(array_merge(['Österreich','Zeller','zeller'],array_fill(0,14,'Berger')) as $i=>$name){
        $person=$registry->saveContact(null,0,'person',$name,'','',['birthday'=>'1992-02-29']);
        $registry->addMembership($person,'INTAKE-'.$i,'aktiv','2020-02-29');
    }
    $registry->saveAnniversaryRules([['name'=>'Leap anniversary','months'=>60],['name'=>'Month end','months'=>61]],0);
    $part=static fn(string $name,callable $read)=>$read();
    foreach(['2025-02-28','2025-03-01','2028-02-29'] as $today){
        [,,,,$releaseFigures]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
        try{
            $before=$selects();
            $figures=$registry->dashboardFigures($today,'2025-02-01','2025-04-01',$part);
            $count=$selects()-$before;
        }finally{$releaseFigures();}
        [,,,,$releaseFigures]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
        try{
            $boundedPart=static function(string $name,callable $read)use($registry,$today){
                if($name==='birthdays'){
                    appearanceCheck(count($registry->birthdayAgenda($today))<=6,
                        'a shared intake date cannot load the entire birthday cohort');
                }
                return $read();
            };
            $before=$selects();
            $snapshot=$registry->dashboardFigures($today,'2025-02-01','2025-04-01',$boundedPart,true);
            appearanceCheck($snapshot===$figures && $selects()-$before===1,
                'fresh dashboard matches the locked overview in one read '.$today);
        }finally{$releaseFigures();}
        appearanceCheck($count===2 && $figures['members']===$registry->memberOverview($today)
            && !$figures['default_anniversaries']
            && $figures['birthdays']===array_slice($registry->birthdayAgenda($today),0,3)
            && $figures['anniversaries']===array_slice($registry->anniversaries('2025-02-01','2025-04-01'),0,3),
            'bounded dashboard matches full private lists including ties and leap dates '.$today);
    }
    $finance=new \Kulturhus\Verein\Finance($manager,$owner['actor']);
    $expense=['kind'=>'expense','description'=>'Synthetic original','amount'=>'10','category'=>'general',
        'document_date'=>'2026-10-24','due_date'=>'2026-10-25','counterparty'=>'Synthetic supplier'];
    $receipt=$finance->createEntry($expense,bin2hex(random_bytes(16)));
    $otherReceipt=$finance->createEntry(array_replace($expense,['description'=>'Other original','kind'=>'income']),bin2hex(random_bytes(16)));
    $documents=new \Kulturhus\Verein\Documents($manager,$owner['actor']);
    $doc=$documents->upload('proof.txt','Synthetic evidence',['title'=>'Receipt','kind'=>'other',
        'document_date'=>'2026-10-24','links'=>['entry:'.$receipt]],bin2hex(random_bytes(16)));
    $source=new \Kulturhus\Verein\Web\FinancialOriginalSource($manager,$owner['actor']);
    $query=$source::request('finance',['entry'=>$receipt]);
    $selection=['source_type'=>'entry','source_id'=>$receipt];
    $expected=$documents->listing($selection);
    $receiptSource=$documents->source('entry',$receipt);
    $approvals=new \Kulturhus\Verein\InvoiceApprovals($manager,$owner['actor']);
    $decision=$approvals->currentState($receipt);
    $independentFile=$documents->currentFinancialDocument($doc);
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $original=$source->read($query);
        $another=new \Kulturhus\Verein\Finance($manager,$owner['actor']);
        $before=$selects();
        appearanceCheck($original['state']==='ready' && $another->entry($receipt)===$original['row']
            && $another->currentEntry($receipt)===$original['row'] && $selects()===$before,
            'receipt panels share one locked original on this verified page');
        appearanceCheck($another->entry($otherReceipt)['id']===$otherReceipt,'another receipt requires its own original');
        appearanceCheck($approvals->state($receipt)===$decision && $approvals->currentState($receipt)===$decision,
            'approval, document and payment hashes match the independent locked review');
        $before=$selects();
        $transferDocs=new \Kulturhus\Verein\Documents($manager,$owner['actor']);
        appearanceCheck($transferDocs->currentFinancialDocument($doc)===$independentFile && $selects()===$before,
            'the payment form sees the same complete locked file, path and scope as an independent read');
        appearanceCheck($approvals->currentState($receipt)===$decision && $selects()-$before===1,
            'repeated payment review still reads the latest decision');
        $before=$selects();
        appearanceCheck($transferDocs->documentPage([$doc])===$expected && $selects()===$before,
            'the attachment panel reuses the ordinary review metadata, keeping locked originals separate');
        $items=\Kulturhus\Verein\InvoicePositionReview::class;
        appearanceCheck($items::details($manager,$owner['actor'],$receipt)===[] && $selects()===$before,
            'even empty invoice item details are shared with the display review');
        appearanceCheck($items::details($manager,$owner['actor'],$receipt,true)===[] && $selects()>$before,
            'payment still checks the current item details under lock');
        $before=$selects();
        $transferDocs->checkInvoiceOriginals([$doc]);
        appearanceCheck(count($independentFile['folders'])>1 && $selects()-$before===2,
            'one locking read for document and latest file, one for the known folder path');
        $positions=$finance->positions('entry',$receipt);
        $before=$selects();
        appearanceCheck($positions!==[] && $another->positions('entry',$receipt)===$positions && $selects()===$before,
            'accounting and approval panels share ordinary positions');
        appearanceCheck($another->positions('entry',$receipt,true)===$positions && $selects()>$before,
            'a financial decision still locks positions after a display read');
        $before=$selects();
        appearanceCheck(array_column($expected,'id')===[$doc] && $documents->listing($selection)===$expected
            && $documents->source('entry',$receipt)===$receiptSource && $selects()===$before,
            'first attachment panel reuses the reviewed single link and the full source path');
        $expenseClaims=new \Kulturhus\Verein\ExpenseReimbursements($manager,$owner['actor']);
        appearanceCheck(!$expenseClaims->previewIsCredit($receipt) && $selects()===$before,
            'advance display reuses the checked credit status of this exact invoice');
        appearanceCheck(!$expenseClaims->isCredit($receipt) && $selects()>$before,
            'a direct credit check still reads the locked original');
        appearanceCheck($approvals::displayedEvidence($manager,$second,$receipt)===null
            && $approvals::displayedEvidence($manager,$owner['actor'],$otherReceipt)===null,
            'review evidence does not cross actors or expenses');
        $before=$selects();
        appearanceCheck($documents->listing($selection)===$expected && $selects()===$before,
            'a second panel reuses the receipt links on this page');
        $blocker->exec('START TRANSACTION');
        try{
            appearanceCheck(Db::run($blocker,'SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT',
                [$club,$otherReceipt])->fetchColumn()===$otherReceipt,'another receipt remains independently editable');
            try{
                Db::run($blocker,'SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$receipt]);
                throw new RuntimeException('The verified receipt lost its original lock');
            }catch(PDOException $e){appearanceCheck((int)$e->errorInfo[1]===3572,'only the selected receipt is protected');}
        }finally{$blocker->rollBack();}
    }finally{$releaseReceipt();}
    // The directory can move between the ordinary review and the payment check.
    $oldRoot=$independentFile['folders'][0]['id'];
    $newRoot=bin2hex(random_bytes(16));
    $unrelatedRoot=bin2hex(random_bytes(16));
    Db::run($blocker,"INSERT INTO document_folders(club_id,id,name,scope) VALUES(?,?,'New receipt root','finance'),
        (?,?,'Unrelated receipt root','finance')",[$club,$newRoot,$club,$unrelatedRoot]);
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $documents->checkInvoiceAttachments([$doc]);
        Db::run($blocker,'UPDATE document_folders SET parent_id=? WHERE club_id=? AND id=?',[$newRoot,$club,$oldRoot]);
        $documents->checkInvoiceOriginals([$doc]);
        $moved=$documents->currentFinancialDocument($doc);
        appearanceCheck($moved['folders'][0]['id']===$newRoot && $moved['path']==='/New receipt root'.$independentFile['path'],
            'the locked path follows a new parent absent from the display snapshot');
        $blocker->exec('START TRANSACTION');
        try{
            appearanceCheck(Db::run($blocker,'SELECT id FROM document_folders WHERE club_id=? AND id=? FOR UPDATE NOWAIT',
                [$club,$unrelatedRoot])->fetchColumn()===$unrelatedRoot,'another folder in the same club remains independently editable');
            Db::run($blocker,'SELECT id FROM document_folders WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$newRoot]);
            throw new RuntimeException('Moved parent was not protected');
        }catch(PDOException $e){
            appearanceCheck((int)$e->errorInfo[1]===3572,'a newly discovered ancestor is locked before payment');
        }finally{$blocker->rollBack();}
    }finally{
        $releaseReceipt();
        Db::run($blocker,'UPDATE document_folders SET parent_id=NULL WHERE club_id=? AND id=?',[$club,$oldRoot]);
        Db::run($blocker,'DELETE FROM document_folders WHERE club_id=? AND id IN (?,?)',[$club,$newRoot,$unrelatedRoot]);
    }
    $documents->newVersion($doc,1,'proof.txt','New evidence','Synthetic correction');
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck($source->read($query)['state']==='ready' && $documents->listing($selection)[0]['revision']===2
            && $approvals->currentState($receipt)['hash']!==$decision['hash'],'the next page reads the corrected attachment and approval hash');
        $blocker->exec('START TRANSACTION');
        try{
            $lockFile='SELECT revision FROM document_files WHERE club_id=? AND document_id=? AND revision=? FOR UPDATE NOWAIT';
            appearanceCheck((int)Db::run($blocker,$lockFile,[$club,$doc,1])->fetchColumn()===1,
                'payment review leaves the superseded file version unlocked');
            try{
                Db::run($blocker,$lockFile,[$club,$doc,2]);
                throw new RuntimeException('Latest file was not protected');
            }catch(PDOException $e){
                appearanceCheck((int)$e->errorInfo[1]===3572,'the latest revision stays locked until payment review ends');
            }
        }finally{$blocker->rollBack();}
    }finally{$releaseReceipt();}
    $transfers=new \Kulturhus\Verein\Finance\Banking\NativeTransfer\TransferRequests($manager,$owner['actor']);
    $emptyHistory=\Kulturhus\Verein\ReimbursementActionOriginals::history($manager,$owner['actor'],$receipt);
    appearanceCheck($finance->receiptPreview($receipt,true)===null,'an expense preview requires a verified manager page');
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $displayed=$finance->receiptPreview($receipt,true);
        $review=$approvals->state($receipt);
        $mailView=new \Kulturhus\Verein\InvoiceMailView($manager,$owner['actor']);
        $before=$selects();
        appearanceCheck($mailView->withMail([$doc])===[] && $selects()===$before,
            'a readable upload without original mail needs no additional mail query');
        $knownDocs=$documents->listing($selection);
        $before=$selects();
        appearanceCheck((new \Kulturhus\Verein\Documents($manager,$owner['actor']))->listing($selection)===$knownDocs
            && $knownDocs[0]['id']===$doc && $selects()===$before,
            'inventory and invoice panels reuse one authorised receipt listing');
        appearanceCheck((new \Kulturhus\Verein\InvoiceSupplierContacts($manager,$owner['actor']))->forEntry($receipt)===null
            && (new \Kulturhus\Verein\InvoiceInbox($manager,$owner['actor']))->eventAssignment($receipt)===null
            && $items::forEntry($manager,$owner['actor'],$receipt)===[]
            && (new \Kulturhus\Verein\Inventory($manager,$owner['actor']))->linkedItemsPage('expense',$receipt)['count']===0
            && $approvals->state($receipt)===$review && $selects()===$before,
            'empty expense panels and an absent approval require no further display queries');
        $claims=new \Kulturhus\Verein\ExpenseReimbursements($manager,$owner['actor']);
        appearanceCheck($claims->previewForEntry($receipt)===null,'a receipt without private advances needs no contact or payment row');
        $before=$selects();
        appearanceCheck($displayed['kind']==='expense' && $displayed['id']===$receipt
            && \Kulturhus\Verein\ReimbursementActionOriginals::previewHistory($manager,$owner['actor'],$receipt)===$emptyHistory
            && $selects()-$before===1,'an empty reimbursement timeline needs one read and no payment locks');
        appearanceDeny(fn()=>\Kulturhus\Verein\ReimbursementActionOriginals::previewHistory($manager,$owner['actor'],$otherReceipt),
            'the short history check still rejects income');
        $blocker->exec('START TRANSACTION');
        try{
            appearanceCheck(Db::run($blocker,'SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT',
                [$club,$receipt])->fetchColumn()===$receipt,'another user can edit the expense while the ordinary review renders');
            $busy=$source->read($query);
            appearanceCheck($busy['state']==='unavailable' && $busy['status']===503 && $busy['row']===null,
                'a locked expense cannot be passed to the payment form');
        }finally{$blocker->rollBack();}
        (new \Kulturhus\Verein\Documents($blocker,$owner['actor']))->newVersion($doc,2,'proof.txt','Updated evidence','Concurrent file correction');
        appearanceCheck($source->read($query)['state']==='ready','a file revision alone does not change the expense amount');
        try{
            $transfers->paymentSection($receipt,'',$review);
            throw new RuntimeException('The payment form accepted a superseded document');
        }catch(DomainException $changed){
            appearanceCheck($changed->getCode()===409,'the payment review detects a concurrent file correction before opening a form');
        }
    }finally{$releaseReceipt();}
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->receiptPreview($receipt,true);
        $updatedReview=$approvals->state($receipt);
        appearanceCheck($source->read($query)['state']==='ready' && $updatedReview['hash']!==$review['hash']
            && $transfers->reviewedEntry($receipt,$updatedReview)===$transfers->entry($receipt),
            'a new expense page opens with exactly the current transfer evidence');
        foreach(['decision_id'=>'unexpected','documents_readable'=>false,'status'=>'approved'] as $field=>$difference){
            appearanceDeny(fn()=>$transfers->reviewedEntry($receipt,array_replace($updatedReview,[$field=>$difference])),
                'a stale expense review cannot start a payment with altered '.$field);
        }
    }finally{$releaseReceipt();}
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck($finance->incomingPreview($receipt)===null,'an expense needs its locked original before the transfer form');
        $earlier=$finance->incomingPreview($otherReceipt);
        appearanceCheck($earlier!==null && $finance->entry($otherReceipt)===$earlier
            && $finance->allocationFundingHistory($otherReceipt)===[],
            'incoming receipt and allocation history can render before the final check');
        Db::run($blocker,'UPDATE finance_entries SET version=version+1 WHERE club_id=? AND id=?',[$club,$otherReceipt]);
        $changed=$source->read($source::request('finance',['entry'=>$otherReceipt]));
        appearanceCheck($changed['state']==='unavailable' && $changed['status']===409 && $changed['row']===null
            && $finance->currentEntry($otherReceipt)['version']===$earlier['version']+1,
            'a concurrent correction cannot mix two original versions or populate the page cache');
    }finally{$releaseReceipt();}
    $mailBytes="From: sender@example.invalid\r\nSubject: Synthetic evidence\r\n\r\nUnsent local test";
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->receiptPreview($receipt,true);
        $beforeMail=$approvals->state($receipt);
        Db::run($blocker,'INSERT INTO invoice_mail_originals(club_id,mailbox_key,message_uid,sha256,bytes,created_at) VALUES(?,?,?,?,?,?)',
            [$club,'synthetic','17',hash('sha256',$mailBytes),$mailBytes,gmdate('c')]);
        Db::run($blocker,'INSERT INTO invoice_mail_original_links VALUES(?,?,?,?)',[$club,$doc,'synthetic','17']);
        appearanceCheck($mailView->withMail([$doc])===[] && $source->read($query)['state']==='ready',
            'the earlier display keeps its original mail snapshot');
        try{
            $transfers->paymentSection($receipt,'',$beforeMail);
            throw new RuntimeException('A concurrent original mail was missed');
        }catch(DomainException $changed){
            appearanceCheck($changed->getCode()===409,'a new mail invalidates the prepared payment review');
        }
    }finally{$releaseReceipt();}
    $withMail=$approvals->state($receipt);
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->receiptPreview($receipt,true);
        appearanceCheck($approvals->state($receipt)===$withMail && $withMail['hash']!==$beforeMail['hash']
            && $mailView->withMail([$doc])===[$doc=>true] && $mailView->listing($doc)[0]['available']
            && $mailView->original($doc,'synthetic','17')===$mailBytes,
            'the new display agrees with the independent mail hash and checks the original bytes');
        $clarified=(new \Kulturhus\Verein\InvoiceApprovals($blocker,$owner['actor']))->clarify(
            $receipt,$withMail['hash'],'','Synthetic clarification',bin2hex(random_bytes(16)));
        appearanceCheck($approvals->state($receipt)===$withMail && $approvals->currentState($receipt)['decision_id']===(string)$clarified,
            'a concurrent first decision is visible to the locking read even when the display had no approval');
    }finally{$releaseReceipt();}
    $independentEntry=$finance->entry($otherReceipt);
    $independentSource=$documents->source('entry',$otherReceipt);
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $before=$selects();
        appearanceCheck($finance->incomingPreview($otherReceipt)===$independentEntry
            && $finance->allocations($otherReceipt)===[]
            && $another->excessReturnsForEntry($otherReceipt)['total']===0
            && $selects()===$before+1,'an empty payment history is known from the receipt alone');
        $finance->positions('entry',$otherReceipt);
        $before=$selects();
        appearanceCheck($another->positionHistory('entry',$otherReceipt)===[] && $selects()===$before,
            'no additional read for absent accounting revisions');
        appearanceCheck($documents->receiptWithoutLinks($otherReceipt)
            && $documents->source('entry',$otherReceipt)===$independentSource
            && $documents->listing(['source_type'=>'entry','source_id'=>$otherReceipt])===[]
            && $selects()===$before+2,'a checked receipt source and its path suffice when no documents are linked');
        appearanceCheck(!$documents->receiptWithoutLinks($receipt) && $documents->listing($selection)[0]['id']===$doc,
            'empty document information never crosses receipt boundaries');
        (new \Kulturhus\Verein\Finance($blocker,$owner['actor']))->recordPayment(
            $otherReceipt,(int)$independentEntry['version'],'budget-bank','2026-10-26','4.00');
        $newLinks=$another->allocations($otherReceipt,false,true);
        appearanceCheck(count($newLinks)===1 && $newLinks[0]['cents']==400,
            'a locking payment read sees a concurrent first allocation even on an empty display');
        $conflict=$source->read($source::request('finance',['entry'=>$otherReceipt]));
        appearanceCheck($conflict['state']==='unavailable' && $conflict['status']===409,
            'a new payment invalidates the prepared empty receipt');
    }finally{$releaseReceipt();}
    $link=$newLinks[0];
    $finance->releaseAllocation($link['id'],(int)$link['transaction_version'],(int)$link['entry_version'],'Synthetic release');
    $position=$finance->positions('entry',$otherReceipt)[0];
    $finance->updatePositions('entry',$otherReceipt,(int)$finance->entry($otherReceipt)['version'],[[
        'description'=>'Corrected synthetic item','amount'=>'10.00','sphere'=>$position['sphere'],'account'=>$position['account_code'],
        'tax_rate'=>(string)$position['tax_rate'],'booking_key'=>$position['booking_key'],'input_tax'=>$position['input_tax'],
    ]],'Synthetic revision');
    $linked=$documents->upload('added.txt','New evidence',['title'=>'New receipt evidence','kind'=>'other',
        'document_date'=>'2026-10-26','links'=>['entry:'.$otherReceipt]],bin2hex(random_bytes(16)));
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck($finance->incomingPreview($otherReceipt)['allocated_cents']===0
            && $finance->allocations($otherReceipt)[0]['void_reason']==='Synthetic release'
            && $another->positionHistory('entry',$otherReceipt)[0]['reason']==='Synthetic revision',
            'released payments and corrected positions remain visible at zero net payment');
        appearanceCheck(!$documents->receiptWithoutLinks($otherReceipt)
            && $documents->listing(['source_type'=>'entry','source_id'=>$otherReceipt])[0]['id']===$linked,
            'the same connection sees a new document on the next page');
    }finally{$releaseReceipt();}
    $xmlReceipt=$finance->createEntry($expense,bin2hex(random_bytes(16)));
    $xmlSelection=['source_type'=>'entry','source_id'=>$xmlReceipt];
    $validator=new \Kulturhus\Verein\EInvoiceValidator($manager,$owner['actor']);
    $xmlFiles=[];
    $template='<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><cbc:ID>%s</cbc:ID></Invoice>';
    for($i=0;$i<4;$i++){
        $xml=sprintf($template,'Test-'.$i);
        $xmlFiles[]=$documents->upload('invoice.xml',$xml,['title'=>'Test XML '.$i,'kind'=>'receipt',
            'document_date'=>'2026-10-2'.$i,'links'=>['entry:'.$xmlReceipt]],bin2hex(random_bytes(16)));
    }
    $report=static function(string $file,string $state,string $body)use($manager,$owner,$club,$documents){
        $data=$documents->file($file);
        Db::run($manager,'INSERT INTO einvoice_validations(club_id,document_id,revision,sha256,actor_id,validator_sha256,configuration_sha256,state,scenario,report,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            [$club,$file,$data['revision'],$data['sha256'],$owner['actor'],hash('sha256','local'),hash('sha256','test'),$state,'UBL',$body,gmdate('c')]);
    };
    $report($xmlFiles[0],'invalid','First check');
    $report($xmlFiles[0],'valid','Latest check');
    $report($xmlFiles[2],'valid','Previous revision');
    $documents->newVersion($xmlFiles[2],1,'invoice.xml',sprintf($template,'Updated'),'Synthetic correction');
    $independent=[];
    foreach($documents->listing($xmlSelection) as $xmlRow){
        $id=$xmlRow['id'];
        $independent[$id]=['inspection'=>\Kulturhus\Verein\EInvoiceInspection::document($documents,$id),
            'validation'=>$validator->latest($id)];
    }
    $lockedFiles=array_map($documents->currentFinancialDocument(...),$xmlFiles);
    appearanceCheck(iterator_to_array($validator->receiptPreviews($xmlReceipt))===[],
        'XML batch requires a verified page even with known identifiers');
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->receiptPreview($xmlReceipt,true);
        $approvals->state($xmlReceipt);
        $attached=$documents->listing($xmlSelection);
        appearanceCheck(array_column($attached,'id')===array_reverse($xmlFiles),
            'multiple files retain the full document date order after review');
        $before=$selects();
        $previews=iterator_to_array($validator->receiptPreviews($xmlReceipt));
        appearanceCheck($selects()===$before+1 && array_keys($previews)===array_keys($independent),
            'one query supplies all small XML files and their latest reports in panel order');
        foreach($previews as $id=>$preview){
            $expectedReport=$independent[$id]['validation'];
            $actualReport=$preview['validation'];
            if($expectedReport!==null){
                $expectedReport=array_intersect_key($expectedReport,array_flip(['id','revision','sha256','state','scenario','created_at','report','current']));
                ksort($expectedReport);
            }
            if($actualReport!==null)ksort($actualReport);
            appearanceCheck($preview['inspection']===$independent[$id]['inspection'] && $actualReport===$expectedReport,
                'batched XML and validation fields match the independent read');
        }
        appearanceCheck($previews[$xmlFiles[0]]['validation']['report']==='Latest check'
            && $previews[$xmlFiles[0]]['validation']['current'] && $previews[$xmlFiles[1]]['validation']===null
            && !$previews[$xmlFiles[2]]['validation']['current']
            && $previews[$xmlFiles[2]]['inspection']['fields']['Rechnungsnummer']==='Updated',
            'current, missing and superseded reports remain distinct');
        // Simulate an approval whose last batch no longer contains all direct links.
        $documents->checkInvoiceOriginals([$xmlFiles[3]]);
        $before=$selects();
        appearanceCheck($documents->reviewedInvoiceOriginals($xmlFiles)===$lockedFiles && $selects()===$before+2,
            'the transfer view locks earlier originals and ancestors together in the requested order');
        $before=$selects();
        appearanceCheck($documents->reviewedInvoiceOriginals([$xmlFiles[3]])===[$lockedFiles[3]] && $selects()===$before,
            'the final approval batch remains reusable without a second locked read');
        $different=new \Kulturhus\Verein\EInvoiceValidator($manager,$second);
        appearanceCheck(iterator_to_array($different->receiptPreviews($xmlReceipt))===[],
            'another actor cannot reuse the authorised XML rows');
        $paused=$validator->receiptPreviews($xmlReceipt);
        $paused->rewind();
    }finally{$releaseReceipt();}
    appearanceDeny(fn()=>$paused->next(),'a paused XML display cannot continue after its verified page closes');
    $largeReport=str_repeat('R',65537);
    $report($xmlFiles[1],'invalid',$largeReport);
    $documents->newVersion($xmlFiles[3],1,'invoice.xml',sprintf($template,'Large').str_repeat(' ',1048576),'Large XML');
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $documents->listing($xmlSelection);
        $before=$selects();
        $previews=iterator_to_array($validator->receiptPreviews($xmlReceipt));
        appearanceCheck($selects()===$before+3 && $previews[$xmlFiles[1]]['validation']['report']===$largeReport
            && $previews[$xmlFiles[3]]['inspection']['fields']['Rechnungsnummer']==='Large',
            'large XML and long report are read separately without truncating either one');
    }finally{$releaseReceipt();}
    $separate=$finance->createEntry($expense,bin2hex(random_bytes(16)));
    $separateSource=$documents->source('entry',$separate);
    $separateDoc=$documents->upload('separate.txt','Independent source path',[
        'title'=>'Other folder','kind'=>'other','document_date'=>'2026-10-24',
        'folder'=>$documents->saveFolder('',0,'Independent folder','','finance'),
        'links'=>['entry:'.$separate]],bin2hex(random_bytes(16)));
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->receiptPreview($separate,true);
        $approvals->state($separate);
        $before=$selects();
        $rows=$documents->listing(['source_type'=>'entry','source_id'=>$separate]);
        appearanceCheck($rows[0]['id']===$separateDoc && $rows[0]['folder_id']!==$separateSource['folder_id']
            && $documents->source('entry',$separate)===$separateSource && $selects()>$before,
            'the document folder never substitutes for a different expense folder');
    }finally{$releaseReceipt();}
    $partial=$finance->createEntry(array_replace($expense,['kind'=>'donation','description'=>'Partial receipt']),bin2hex(random_bytes(16)));
    $finance->recordPayment($partial,1,'budget-bank','2026-10-24','3.00');
    $expectedLinks=$finance->allocations($partial);
    $movement=$expectedLinks[0]['transaction_id'];
    $expectedMovement=$finance->transactionDetail($movement);
    [,,,,$releaseMovement]=ManagerBridge::bindPage($manager,$guarded,$owner['token'],lockedMovement:true);
    try{
        $proof=$finance->originalMovement($movement);
        $before=$selects();
        appearanceCheck($another->transactionDetail($movement)===$expectedMovement && $selects()===$before,
            'the locked bank original supplies the exact ordinary display row without fetching bank evidence twice');
        appearanceCheck($another->transactionDetail($movement,true)===$proof && $selects()>$before,
            'a physical current read is required even if the original was loaded first');
    }finally{$releaseMovement();}
    [,,,,$releaseMovement]=ManagerBridge::bindPage($manager,$guarded,$owner['token'],lockedMovement:true);
    try{
        $links=$finance->allocations($movement,true);
        $periods=$finance->duesPeriods();
        $before=$selects();
        appearanceCheck($links===$expectedLinks && $another->allocations($movement,true)===$links
            && $another->transactionDetail($movement)===$expectedMovement && $finance->duesPeriods()===$periods
            && $selects()===$before,'bank panels reuse only the verified page movement, links and membership periods');
        $proof=$finance->originalMovement($movement);
        appearanceCheck($proof['id']===$movement && (int)$proof['allocated_cents']===300 && $selects()>$before,
            'the bank original always acquires locks after a display read');
        $before=$selects();
        appearanceCheck($another->allocations($movement,true,true)===$links && $selects()===$before+1,
            'the locked original still requires a current locking read of the links');
        $before=$selects();
        appearanceCheck($another->transactionDetail($movement,true)===$proof && $selects()>$before,
            'explicit current detail checks always read through to the database');
        $reopen=$finance->paymentReturnSource($movement);
        $before=$selects();
        appearanceCheck(!$reopen['eligible'] && $another->paymentReturnSource($movement)===$reopen && $selects()===$before,
            'the search for a returned payment shares the locked display evidence');
        $correction=$finance->groupReversalSource($movement);
        appearanceCheck(!$correction['eligible'] && $selects()>$before,
            'a document correction never inherits the decision to reopen a demand');
    }finally{$releaseMovement();}
    $blocker->exec('START TRANSACTION');
    try{
        Db::run($blocker,'SELECT id FROM finance_transactions WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$movement]);
        [,,,,$releaseMovement]=ManagerBridge::bindPage($manager,$guarded,$owner['token'],lockedMovement:true);
        try{
            $finance->originalMovement($movement);
            throw new RuntimeException('An expired original was reused');
        }catch(PDOException $busy){
            appearanceCheck(($busy->errorInfo[1]??0)===3572,'a fresh request must respect another session editing this movement');
        }finally{$releaseMovement();}
    }finally{$blocker->rollBack();}
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck($finance->incomingPreview($partial)['remaining_cents']===700 && $finance->allocations($partial)===$expectedLinks
            && $finance->transactionDetail($movement)===$expectedMovement,'partial receipt matches independent allocation and bank reads');
        $before=$selects();
        appearanceCheck($another->allocations($partial)===$expectedLinks && $another->transactionDetail($movement)===$expectedMovement
            && $selects()===$before,'the same receipt and bank movement need no repeated display queries');
        appearanceCheck($another->allocations($receipt)===[] && $selects()>$before,'another receipt cannot reuse the payment links');
        $before=$selects();
        appearanceCheck($another->transactionDetail($movement,true)['id']===$movement && $selects()>$before,
            'current bank proofs never reuse an ordinary read');
        $before=$selects();
        appearanceCheck($another->allocations($partial,false,true)===$expectedLinks && $selects()>$before,
            'current allocations still take physical locks');
    }finally{$releaseReceipt();}
    $finance->recordPayment($partial,(int)$finance->entry($partial)['version'],'budget-bank','2026-10-25','7.00');
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck($finance->incomingPreview($partial)['remaining_cents']===0 && count($another->allocations($partial))===2,
            'new page on the same connection sees the second payment');
        $before=$selects();
        appearanceCheck($another->currentEntry($partial)['allocated_cents']===1000 && $selects()===$before+1,
            'one current read covers both allocations and checks for stored funding');
        $blocker->exec('START TRANSACTION');
        try{
            appearanceCheck(Db::run($blocker,'SELECT id FROM finance_allocations WHERE club_id=? AND id=? FOR UPDATE NOWAIT',
                [$club,$link['id']])->fetchColumn()===$link['id'],'a separate receipt in this club stays editable');
            foreach($finance->allocations($partial) as $part){
                try{
                    Db::run($blocker,'SELECT id FROM finance_allocations WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$part['id']]);
                    throw new RuntimeException('Missing payment lock');
                }catch(PDOException $busy){
                    appearanceCheck(($busy->errorInfo[1]??0)===3572,'each original allocation stays locked during the decision');
                }
            }
        }finally{$blocker->rollBack();}
    }finally{$releaseReceipt();}
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->incomingPreview($partial);
        $blocker->exec('START TRANSACTION');
        try{
            Db::run($blocker,'SELECT id FROM finance_allocations WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$part['id']]);
            $busy=$source->read($source::request('finance',['entry'=>$partial]));
            appearanceCheck($busy['state']==='unavailable' && $busy['status']===503 && $busy['row']===null,
                'a busy allocation prevents approval even after a complete display');
        }finally{$blocker->rollBack();}
    }finally{$releaseReceipt();}
    $manager->beginTransaction();
    try{
        $ledger=\Kulturhus\Verein\PaymentFundingLedger::entry($manager,$club,$partial,1000,true);
        $stored=\Kulturhus\Verein\PaymentFundingLedger::storeBaselines($manager,$ledger,$owner['actor'],'2026-10-26T12:00:00.000000+00:00');
        appearanceCheck(count($stored)===2,'two synthetic original amounts saved for the funded receipt');
        $manager->commit();
    }finally{if($manager->inTransaction())$manager->rollBack();}
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->incomingPreview($partial);
        $blocker->exec('START TRANSACTION');
        try{
            Db::run($blocker,'SELECT id FROM finance_allocations WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$link['id']]);
            $request=$source::request('finance',['entry'=>$partial]);
            $checked=$source->read($request);
            appearanceCheck($checked['state']==='ready' && $checked['row']['allocated_cents']===1000,
                'full funding verification tolerates a write lock on another receipt');
        }finally{$blocker->rollBack();}
    }finally{$releaseReceipt();}
    [,,,,$releaseReceipt]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        $finance->incomingPreview($partial);
        $blocker->exec('START TRANSACTION');
        try{
            Db::run($blocker,'SELECT allocation_id FROM finance_allocation_funding WHERE club_id=? AND allocation_id=? FOR UPDATE NOWAIT',
                [$club,$part['id']]);
            $busy=$source->read($request);
            appearanceCheck($busy['state']==='unavailable' && $busy['status']===503 && $busy['row']===null,
                'an unavailable original cent record prevents a payment decision');
        }finally{$blocker->rollBack();}
    }finally{$releaseReceipt();}
    $before=$selects();
    $dayBinding=ManagerBridge::bindPage($manager,$guarded,$day);
    appearanceCheck($dayBinding!==null && $selects()===$before+1,'sliding session validates with one locked query');
    $dayBinding[4]();
    appearanceCheck($guarded->sessionDuration($day)['mode']==='day','sliding session remains active after the read');
    $guarded->logout($day);
    appearanceDeny(fn()=>ManagerBridge::bindPage($manager,$guarded,$day),'combined read rejects revoked session');
    appearanceCheck(!$manager->inTransaction(),'combined denial releases its read transaction');
} finally {
    putenv($oldManager===false?'KH_NATIVE_MANAGER':'KH_NATIVE_MANAGER='.$oldManager);
    putenv($oldAuth===false?'VEREIN_AUTH':'VEREIN_AUTH='.$oldAuth);
}
appearanceDeny(fn()=>$bridge->personalPage(), 'new page rechecks logout');
appearanceCheck(!$manager->inTransaction() && $manager->pageRead()===null,'failed page releases read state');
appearanceDeny(fn() => $ownAccess->readView(static fn() => true), 'new header rejects revoked session before rendering');
appearanceDeny(fn() => $ownAccess->websiteCapabilities(), 'grouped website access checks revocation');
appearanceDeny(fn() => \Kulturhus\Native\Shared\Identity::displayName($manager,$ownAccess), 'header checks revocation');
appearanceDeny(fn() => $personal->state(), 'personal access validates revoked sessions on every read');
$schemaBefore=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$countsBefore=[(int)$db->query('SELECT COUNT(*) FROM club_settings')->fetchColumn(),(int)$db->query('SELECT COUNT(*) FROM native_appearance_preferences')->fetchColumn()];
$first=$preferences->state();appearanceCheck($first['data']===Values::defaults()&&$first['version']===0&&$first['storage']==='account','bound account reads defaults from its existing personal settings authority');
appearanceCheck($countsBefore===[(int)$db->query('SELECT COUNT(*) FROM club_settings')->fetchColumn(),(int)$db->query('SELECT COUNT(*) FROM native_appearance_preferences')->fetchColumn()],'reading preferences creates neither an account row nor a native fallback row');
appearanceCheck(array_intersect_key(SettingsSchema::defaults('account'),Values::defaults())===Values::defaults(),'integrated and standalone appearance share the exact same default contract');
$settings->save('account',array_replace(SettingsSchema::defaults('account'),['display_name'=>'Mein eigenes Profil ä🙂','reply_email'=>'own-profile@example.invalid','page_size'=>'40']),0);$state=$preferences->state();
$oldProfile=$settings->section('account')['data'];$allTables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$protected=array_values(array_diff($allTables,['club_settings','settings_revisions','audit_events','native_appearance_preferences','native_appearance_revisions']));$before=ownOriginalDatabaseHash($db,$protected);
$foreignFilter=static function(string $table)use($fixture):array{return match($table){'club_settings','settings_revisions'=>[' WHERE NOT (club_id=? AND section=?)',[$fixture['club'],'account:'.$fixture['accounts']['admin']['actor']]],'audit_events'=>[' WHERE NOT (club_id=? AND actor_id=? AND object_id=?)',[$fixture['club'],$fixture['accounts']['admin']['actor'],'account:'.$fixture['accounts']['admin']['actor']]],default=>['',[]]};};
$otherProfiles=ownOriginalDatabaseHash($db,['club_settings','settings_revisions','audit_events'],$foreignFilter);$selected=['admin_view'=>'focus','admin_color'=>'dark','admin_density'=>'compact'];
$saved=$preferences->save($selected,$state['version'],$state['scope']);appearanceCheck($saved['data']===$selected&&$saved['version']===$state['version']+1&&$saved['storage']==='account','bound account deliberately saves one existing profile CAS and returns its actual selected layout');
appearanceCheck(array_diff_key($settings->section('account')['data'],Values::defaults())===array_diff_key($oldProfile,Values::defaults()),'appearance changes retain every exact unrelated personal profile value');
appearanceCheck((int)$db->query('SELECT COUNT(*) FROM native_appearance_preferences')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM native_appearance_revisions')->fetchColumn()===0,'bound account never creates a contradictory second preference');
appearanceCheck((new Preferences($db,new SessionAccess($db,$auth,$fixture['accounts']['reader']['token'])))->state()['data']===Values::defaults(),'another person never inherits the selected layout');
$after=ownOriginalDatabaseHash($db,$allTables);appearanceDeny(fn()=>$preferences->save(Values::defaults(),$state['version'],$state['scope']),'stale bound preference rejects original CAS without retry',true);appearanceCheck(ownOriginalDatabaseHash($db,$allTables)===$after,'stale preference retains every current and historical original row');
foreach([['admin_view'=>'arbitrary.css'],['admin_color'=>[]],['admin_density'=>'tiny'],['actor'=>'reader'],['admin_view'=>'<script>'],['admin_view'=>true]]as$bad)appearanceDeny(fn()=>$preferences->save($bad,$saved['version'],$saved['scope']),'unknown or malformed preferences cannot become styles, targets or stored HTML');
appearanceDeny(fn()=>$preferences->save($selected,-1,$saved['scope']),'negative original preference version rejected');appearanceDeny(fn()=>$preferences->save($selected,$saved['version'],'wrong'),'another account scope cannot authorize a save',true);appearanceCheck(ownOriginalDatabaseHash($db,$allTables)===$after,'all malformed preference inputs preserve exact stored originals');
$legacy=array_diff_key($settings->section('account')['data'],Values::defaults());$legacy['display_name']='Bewusst geändertes eigenes Profil';$settings->save('account',$legacy,$saved['version']);appearanceCheck($preferences->state()['data']===$selected&&$settings->section('account')['data']['display_name']===$legacy['display_name'],'older profile forms preserve all separately saved appearance choices');
$current=$preferences->state();$profile=$settings->section('account')['data'];$profile['start_view']='finance';$profile['retained_metadata']=['exact'=>'ä🙂 original'];Db::run($db,'UPDATE club_settings SET payload=? WHERE club_id=? AND section=?',[json_encode($profile,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$fixture['club'],'account:'.$fixture['accounts']['admin']['actor']]);
$saved=$preferences->save(Values::defaults(),$current['version'],$current['scope']);appearanceCheck(array_diff_key($settings->section('account')['data'],Values::defaults())===array_diff_key($profile,Values::defaults()),'appearance-only save never normalizes retained metadata or an unavailable prior start view');
appearanceCheck(ownOriginalDatabaseHash($db,$protected)===$before&&ownOriginalDatabaseHash($db,['club_settings','settings_revisions','audit_events'],$foreignFilter)===$otherProfiles,'all business data and every other profile revision and audit remain byte exact');
$rollback=ownOriginalDatabaseHash($db,$allTables);$db->beginTransaction();$preferences->save($selected,$saved['version'],$saved['scope']);$db->rollBack();appearanceCheck(ownOriginalDatabaseHash($db,$allTables)===$rollback,'outer rollback restores the same profile, immutable revision and audit together');
$db->exec("CREATE TRIGGER own_appearance_failure BEFORE INSERT ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Owned appearance rollback check'");try{$preferences->save($selected,$saved['version'],$saved['scope']);throw new RuntimeException('Expected owned history failure.');}catch(PDOException){}finally{$db->exec('DROP TRIGGER own_appearance_failure');}appearanceCheck(ownOriginalDatabaseHash($db,$allTables)===$rollback,'late audit failure rolls back the account preference and its newly inserted history without losing originals');
$readerPreferences=new Preferences($db,new SessionAccess($db,$auth,$fixture['accounts']['reader']['token']));$readerState=$readerPreferences->state();$readerSaved=$readerPreferences->save($selected,$readerState['version'],$readerState['scope']);appearanceCheck($readerSaved['data']===$selected&&$readerSaved['storage']==='account','a genuine read-only account can deliberately change its own appearance without website management rights');appearanceCheck($preferences->state()===$saved,'read-only own preference changes never alter the original administrator preference');
$native=new Preferences($db,new Access($db,'editor'));$nativeState=$native->state();appearanceCheck($nativeState['storage']==='native'&&$nativeState['version']===0&&$nativeState['data']===Values::defaults(),'truly unbound native account receives a separate read-only default without a manager actor');
$nativeSaved=$native->save($selected,0,$nativeState['scope']);appearanceCheck($nativeSaved['version']===1&&$nativeSaved['data']===$selected&&$native->state()===$nativeSaved,'unbound native preference has a real persistent own CAS');
appearanceDeny(fn()=>$native->save(Values::defaults(),0,$nativeState['scope']),'native first-save replay cannot silently overwrite the chosen layout',true);
appearanceCheck((int)$db->query('SELECT COUNT(*) FROM native_appearance_revisions')->fetchColumn()===1,'native preference keeps one immutable revision per deliberate save');
$nativeBefore=ownOriginalDatabaseHash($db,['native_appearance_preferences','native_appearance_revisions']);$db->beginTransaction();$native->save(Values::defaults(),1,$nativeSaved['scope']);$db->rollBack();appearanceCheck(ownOriginalDatabaseHash($db,['native_appearance_preferences','native_appearance_revisions'])===$nativeBefore,'unbound outer rollback restores its original preference and revision');
Db::run($db,"INSERT INTO native_users (id,club_id,name) VALUES ('own-appearance-race','synthetic-a','Own concurrent appearance account')");$race=(new Preferences($db,new Access($db,'own-appearance-race')))->state();$workers=[];
try{
    foreach(['focus','compact']as$choice){$process=proc_open([...TestSupport::phpCommand(),__DIR__.'/support/appearance-race-worker.php',$choice,$race['scope']],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Own preference race worker unavailable.');stream_set_timeout($pipes[1],15);stream_set_timeout($pipes[2],15);$workers[]=[$process,$pipes];if(trim((string)fgets($pipes[1]))!=='ready')throw new RuntimeException('Own preference race did not become ready.');}
    foreach($workers as[$process,$pipes]){fwrite($pipes[0],"go\n");fflush($pipes[0]);fclose($pipes[0]);}
    $outcomes=[];foreach($workers as[$process,$pipes]){$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);if($status!==0||$errors!=='')throw new RuntimeException('Own preference race failed: '.$errors);$outcomes[]=json_decode(trim($output),true,8,JSON_THROW_ON_ERROR)['result'];}$workers=[];sort($outcomes);
    appearanceCheck($outcomes===['conflict','saved']&&(new Preferences($db,new Access($db,'own-appearance-race')))->state()['version']===1,'two genuine parallel first saves serialize with exactly one accepted original CAS');
    appearanceCheck((int)Db::run($db,"SELECT COUNT(*) FROM native_appearance_revisions WHERE actor_id='own-appearance-race'")->fetchColumn()===1,'parallel first save creates exactly one immutable preference revision');
}finally{foreach($workers as[$process,$pipes]){foreach($pipes as$pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process)){proc_terminate($process);proc_close($process);}}}
// A valid later binding changes the authority, even if both independent CAS counters are zero.
$newActor='own-later-appearance';Db::run($db,"INSERT INTO actors (id,club_id,role) VALUES (?,?,'member')",[$newActor,$fixture['club']]);$nativeId=ManagerBridge::actorKey($newActor,$fixture['club']);Db::run($db,'INSERT INTO native_users (id,club_id,name,active) VALUES (?,?,?,1)',[$nativeId,ManagerBridge::clubKey($fixture['club']),'Own later-bound account']);$later=new Preferences($db,new Access($db,$nativeId));$unbound=$later->state();Db::run($db,'INSERT INTO native_manager_identities (native_id,manager_actor_id,manager_club_id) VALUES (?,?,?)',[$nativeId,$newActor,$fixture['club']]);appearanceDeny(fn()=>$later->save($selected,0,$unbound['scope']),'later server-side binding refuses an old unbound form instead of switching its target silently',true);appearanceCheck($later->state()['storage']==='account'&&$later->state()['version']===0&&$later->state()['data']===Values::defaults(),'newly bound account follows only its existing account authority without backfill');
$movedActor=$fixture['accounts']['editor']['actor'];$movedPreferences=new Preferences($db,new SessionAccess($db,$auth,$fixture['accounts']['editor']['token']));$movedState=$movedPreferences->state();$otherClub='own-appearance-moved-club';Db::run($db,'INSERT INTO clubs VALUES (?,?)',[$otherClub,'Own separate club for stale-binding proof']);Db::run($db,'INSERT INTO club_settings VALUES (?,?,?,?,?)',[$otherClub,'account:'.$movedActor,json_encode(array_replace(SettingsSchema::defaults('account'),['display_name'=>'Private profile in another current club']),JSON_THROW_ON_ERROR),17,gmdate('Y-m-d\TH:i:s\Z')]);Db::run($db,'UPDATE actors SET club_id=? WHERE id=?',[$otherClub,$movedActor]);$movedOriginals=ownOriginalDatabaseHash($db,$allTables);
appearanceDeny(fn()=>$movedPreferences->state(),'old native session cannot read a profile after the original actor moves to another club');appearanceDeny(fn()=>$movedPreferences->save($selected,$movedState['version'],$movedState['scope']),'old native session cannot write another current club through a retained manager binding');appearanceDeny(fn()=>(new SessionAccess($db,$auth,$fixture['accounts']['editor']['token']))->user(),'actual standalone access refuses a stale original actor-to-club binding before language and account projection');appearanceCheck(ownOriginalDatabaseHash($db,$allTables)===$movedOriginals,'refused actor-move reads and writes retain every original profile revision and other club byte');Db::run($db,'UPDATE actors SET club_id=? WHERE id=?',[$fixture['club'],$movedActor]);appearanceCheck($movedPreferences->state()===$movedState,'restored exact original binding resumes only its original personal preference');
$view=View::render($saved,'own-csrf',['admin_view'=>'focus','admin_color'=>'dark','admin_density'=>'compact','appearance_version'=>'1','appearance_scope'=>'old-scope'],'Eine neuere Fassung ist vorhanden.','de');$dom=new DOMDocument();@$dom->loadHTML('<?xml encoding="UTF-8">'.$view);$xpath=new DOMXPath($dom);appearanceCheck($xpath->evaluate('string(//input[@name="appearance_version"]/@value)')==='1'&&$xpath->evaluate('string(//input[@name="appearance_scope"]/@value)')==='old-scope'&&$xpath->query('//input[@name="admin_view"][@value="focus"][@checked]')->length===1,'conflict form retains exact own layout choice and the old CAS and authority scope');$reloads=[];$validReloads=true;foreach($xpath->query('//a/@href')as$link){$href=$link->nodeValue;$parts=parse_url($href);parse_str($parts['query']??'',$query);$reloads[]=$href;$validReloads=$validReloads&&($parts['path']??'')==='/account'&&($parts['fragment']??'')==='account-appearance'&&($query['section']??null)==='appearance'&&is_string($query['refresh']??null)&&$query['refresh']!==''&&!isset($parts['host'])&&count($query)===2;}
appearanceCheck($validReloads&&count($reloads)===2&&$xpath->query('//form[@method="post"]')->length===1,'failed preference offers explicit current-state and discard links with an ordinary NoJS form');
appearanceCheck($reloads[0]===$reloads[1]&&!str_contains(View::render($saved,'own-csrf',null,'','de'),htmlspecialchars($reloads[0],ENT_QUOTES,'UTF-8')),'newly rendered discard and recovery use fresh GET targets without leaking identity or original form values');
appearanceCheck(str_contains(View::render($saved,'own-csrf',null,'','en'),'Save layout')&&!str_contains(View::render($saved,'own-csrf',null,'','en'),'Ansicht speichern'),'supplied account appearance selector has explicit German and English labels');
appearanceCheck(str_contains(Values::attributes($selected),'data-admin-view="focus"')&&!str_contains(Values::attributes($selected),'<'),'layout attributes come only from fixed validated enums');
$account=\Kulturhus\Native\Web\Account::forNative($db,$auth,'own-csrf','own-appearance-client');$session=['auth_token'=>$fixture['accounts']['admin']['token']];$now=$preferences->state();appearanceDeny(fn()=>$account->action(['operation'=>'select-appearance','csrf'=>'wrong']+$selected+['appearance_version'=>(string)$now['version'],'appearance_scope'=>$now['scope']],$session),'actual native account action checks existing CSRF before an appearance mutation');$result=$account->action(['operation'=>'select-appearance','csrf'=>'own-csrf']+$selected+['appearance_version'=>(string)$now['version'],'appearance_scope'=>$now['scope']],$session);appearanceCheck($result['redirect']==='/account?section=appearance#account-appearance'&&$preferences->state()['data']===$selected,'actual native account uses deliberate existing-auth action and a fixed personal redirect');
$rendered=$account->render('/account',['section'=>'appearance'],$session);appearanceCheck(str_contains($rendered,'id="account-appearance"')&&str_contains($rendered,'name="operation" value="select-appearance"')&&str_contains($rendered,'data-admin-view="focus"'),'actual native account renders its real selected personal layout and form');
$auth->logout($fixture['accounts']['reader']['token']);$revoked=new Preferences($db,new SessionAccess($db,$auth,$fixture['accounts']['member']['token']));$revokedState=$revoked->state();$auth->logout($fixture['accounts']['member']['token']);appearanceDeny(fn()=>$revoked->save($selected,$revokedState['version'],$revokedState['scope']),'revoked genuine session cannot save a preference through an already-created service');
appearanceCheck($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)===$schemaBefore,'preference reads and writes perform no schema mutation');
$ticketEntries=\Kulturhus\Verein\ManagerNavigation::search(new \Kulturhus\Verein\WorkspaceAccess($db,$fixture['accounts']['admin']['actor']));$ticketLabels=\Kulturhus\Native\Language\ManagerLabels::search($ticketEntries,\Kulturhus\Native\Language\ManagerLabels::messages('en'));$ticketMatches=array_values(array_filter($ticketLabels,static fn(array$row):bool=>($row['route']['tickets']??null)==='1'));appearanceCheck(count($ticketMatches)===1&&$ticketMatches[0]['label']==='Manage tickets'&&$ticketMatches[0]['route']===['view'=>'website','tab'=>'events','tickets'=>'1'],'ticket management has a distinct localized direct route instead of inheriting the event editor label');
$readerNavigation=\Kulturhus\Verein\ManagerNavigation::search(new \Kulturhus\Verein\WorkspaceAccess($db,$fixture['accounts']['member']['actor']));appearanceCheck(!array_filter($readerNavigation,static fn(array$row):bool=>($row['route']['tickets']??null)==='1'),'an account without website rights does not gain ticket management from the new search destination');
if(getenv('DVM_APPEARANCE_BROWSER')==='1'){require __DIR__.'/support/appearance-browser-fixture.php';ownAppearanceBrowser($db,$fixture);}
$assets=\Kulturhus\Verein\ManagerPageAssets::manifest();$sample='<html><head><link rel="stylesheet" href="style.css"></head><body><main><link rel="stylesheet" href="member-profile.css"><link rel="stylesheet" href="https://example.invalid/authored.css"></main></body></html>';$prepared=\Kulturhus\Verein\ManagerPageAssets::versionHtml($sample,$assets);$head=substr($prepared,0,strpos($prepared,'</head>'));
appearanceCheck(str_contains($head,$assets['member-profile.css']['url'])&&strpos($head,$assets['style.css']['url'])<strpos($head,$assets['member-profile.css']['url'])&&substr_count($prepared,$assets['member-profile.css']['url'])===1,'module styles block first paint in their original cascade order');
appearanceCheck(strpos($prepared,'https://example.invalid/authored.css')>strpos($prepared,'<body>'),'stylesheet preparation touches only registered manager assets');
$managerAppearance=View::render($saved,'own-csrf',null,'','de','?view=appearance');appearanceCheck(str_contains($managerAppearance,'name="action" value="appearance-save"')&&str_contains($managerAppearance,'action="?view=appearance#account-appearance"')&&!str_contains($managerAppearance,'/account?'),'integrated selector uses one normal own preference save inside the current manager');
echo json_encode(['suite'=>'native-appearance','checks'=>$checks,'original_business_tables'=>count($protected),'original_bytes'=>'exact','external_actions'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
