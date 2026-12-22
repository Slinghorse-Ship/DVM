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
        $normal=ManagerPageSettings::load($manager,$normalAccess,['view'=>'members']);
        $normalPage=$registry->contactPage(['list'=>'current'],1,25,2025);
        appearanceCheck($selects()-$before===2 && $normalPage['total']===1 && !$normal['approvals'] && !$normal['lists'],
            'two reads for the normal member catalogue with dues and an empty bank queue');
        $before=$selects();
        appearanceCheck($picker->participants()===$expectedPeople && $selects()-$before===2,
            'workflow names and document rights match per-account checks with two bulk reads');
        $modules=\Kulturhus\Verein\Permissions::pageModules($manager);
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
    [,,,,$releaseRestored]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
    try{
        appearanceCheck(\Kulturhus\Verein\Permissions::pageModules($manager)===$modules,
            'restored module is visible on the next page without restarting PHP');
    }finally{$releaseRestored();}
    Db::run($manager,'INSERT INTO finance_accounts VALUES(?,?,?,?,?,?)',['budget-bank',$club,'Synthetic notice','offline',0,'2026-01-01']);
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
        $referenceAccess=ManagerBridge::fromNativeSession($manager,$guarded,$account['token'])->personalAccess();
        $expectedIdentity=\Kulturhus\Native\Shared\Identity::forClub($manager,$referenceAccess->club());
        $expectedAppearance=(new Preferences($manager,$referenceAccess))->state();
        $expectedSetup=(new Settings($manager,$account['actor']))->setupStatus();
        $expectedLanguage=(new \Kulturhus\Native\Language\Catalog($manager,$referenceAccess))->interfacePack();
        if($name==='admin'){
            $compiledBrowser=require dirname(__DIR__).'/native/Language/compiled-browser.php';
            $json=json_encode(\Kulturhus\Native\Language\ManagerMessages::browser($expectedLanguage['messages']),JSON_THROW_ON_ERROR);
            appearanceCheck(($expectedLanguage['builtinGerman']??false)
                &&$compiledBrowser===['json'=>$json,'attribute'=>htmlspecialchars($json,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')],
                'built-in browser messages and safe HTML match the default catalogue');
        }
        $before=$selects();
        $binding=ManagerBridge::bindPage($manager,$guarded,$account['token']);
        appearanceCheck($binding!==null && $selects()-$before===1,'combined session, grants and role '.$name);
        [,,,$catalogueAccess,$endCatalogue]=$binding;
        try {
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
    $registry->saveAnniversaryRules([['name'=>'Leap anniversary','months'=>60],['name'=>'Month end','months'=>61]],0);
    $part=static fn(string $name,callable $read)=>$read();
    foreach(['2025-02-28','2025-03-01','2028-02-29'] as $today){
        [,,,,$releaseFigures]=ManagerBridge::bindPage($manager,$guarded,$owner['token']);
        try{
            $before=$selects();
            $figures=$registry->dashboardFigures($today,'2025-02-01','2025-04-01',$part);
            $count=$selects()-$before;
        }finally{$releaseFigures();}
        appearanceCheck($count===2 && $figures['members']===$registry->memberOverview($today)
            && !$figures['default_anniversaries']
            && $figures['birthdays']===array_slice($registry->birthdayAgenda($today),0,3)
            && $figures['anniversaries']===array_slice($registry->anniversaries('2025-02-01','2025-04-01'),0,3),
            'bounded dashboard matches full private lists including ties and leap dates '.$today);
    }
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
