<?php declare(strict_types=1);
require_once __DIR__.'/../../src/Web/ManagerNavigation.php';
require_once __DIR__.'/../../native/Shared/Product.php';
require_once __DIR__.'/../../src/Shared/FormValidation.php';
$managerLanguageCatalog=($nativeManagerEnabled??false)&&isset($nativeAccess)?new \Kulturhus\Native\Language\Catalog($db,$nativeAccess):null;
$managerPack=$managerPageSettings['language']??$memberCataloguePack??$managerLanguageCatalog?->interfacePack();
$managerLanguageLocale=$managerPack['locale']??'de';
require_once __DIR__.'/../../native/Language/ManagerMessages.php';
$managerLanguageMessages=$managerPack['messages']??\Kulturhus\Native\Language\ManagerMessages::messages('de');
require_once __DIR__.'/../../src/Documents/InterfaceText.php';
\Kulturhus\Verein\Documents\InterfaceText::configure($managerLanguageMessages);
$mailingInterfaceAction=($mailingsHandled??false)&&!mb_check_encoding(input($_POST,'action'),'UTF-8')?'':input($_POST,'action');
$managerText=static fn(string $source):string=>\Kulturhus\Native\Language\ManagerMessages::text($source,$managerLanguageMessages);
if(($view??'')==='finance'&&($tab??'')==='tax'&&((input($_GET,'balance')==='1'&&(input($_GET,'corrections')==='1'||input($_GET,'segments')==='1'||input($_GET,'clearings')==='1'||(input($_GET,'tax_reconciliation')==='1'&&input($_GET,'periods')!=='1')||input($_GET,'periods')==='1'))||str_starts_with(input($_POST,'action'),'balance-correction-')||str_starts_with(input($_POST,'action'),'balance-segment-')||str_starts_with(input($_POST,'action'),'balance-clearing-')||str_starts_with(input($_POST,'action'),'balance-tax-reconciliation-')||str_starts_with(input($_POST,'action'),'balance-period-'))){$error=\Kulturhus\Native\Language\BalanceFilingMessages::text($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\BalanceFilingMessages::text($notice,$managerLanguageMessages);}
if($view==='members'&&($_GET['import']??null)==='1'){$error=\Kulturhus\Native\Language\MemberExcelMessages::text($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\MemberExcelMessages::text($notice,$managerLanguageMessages);}
if(\Kulturhus\Verein\Web\OccasionForm::marked($_GET)||in_array($_POST['action']??null,\Kulturhus\Verein\Web\OccasionForm::ACTIONS,true)){$error=\Kulturhus\Native\Language\OccasionMessages::text($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\OccasionMessages::text($notice,$managerLanguageMessages);}
$activityReportAction=is_string($_POST['action']??null)?trim($_POST['action']):'';$activityReportCurrentContext=$view==='documents'&&$tab==='activity-reports';$activityReportOriginalAllowed=false;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&str_starts_with($activityReportAction,'activity-report-')){foreach(in_array($_POST['report_kind']??null,['tax','assembly'],true)?[$_POST['report_kind']]:['tax','assembly']as$activityReportScopeKind){$activityReportScope=new \Kulturhus\Verein\ActivityReportReview($db,(string)$_SESSION['actor'],null,$activityReportScopeKind);$activityReportOriginalAllowed=$activityReportScope->canRead()&&($activityReportAction==='activity-report-prepare'?$activityReportScope->canPrepare():(in_array($activityReportAction,['activity-report-edit','activity-report-regenerate','activity-report-approve'],true)||($_POST['with_signature']??null)==='1'?$activityReportScope->isChair():true));if($activityReportOriginalAllowed)break;}}
$activityReportCrossedContext=($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&str_starts_with($activityReportAction,'activity-report-')&&(!$activityReportCurrentContext||!$workspaceAllowed)&&$activityReportOriginalAllowed;
if($activityReportCurrentContext||$activityReportCrossedContext){$error=\Kulturhus\Native\Language\ActivityReportMessages::text($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\ActivityReportMessages::text($notice,$managerLanguageMessages);}
$memberChangeAction=is_string($_POST['action']??null)?trim($_POST['action']):'';$memberChangeCurrentContext=in_array($view,['members','portal'],true)&&$tab==='changes';$memberChangeCrossedContext=($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&str_starts_with($memberChangeAction,'member-change-')&&!$memberChangeCurrentContext&&($memberChangeAction==='member-change-review'?(new \Kulturhus\Verein\MemberChangeRequests($db,(string)$_SESSION['actor']))->canReview():(new \Kulturhus\Verein\MemberChangeRequests($db,(string)$_SESSION['actor']))->canSubmit());
if($memberChangeCurrentContext||$memberChangeCrossedContext){$error=\Kulturhus\Native\Language\MemberChangeMessages::text($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\MemberChangeMessages::text($notice,$managerLanguageMessages);}
$minutesCrossedContext=($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&is_string($_POST['action']??null)&&str_starts_with(trim($_POST['action']),'minutes-')&&$view!=='minutes'&&(new \Kulturhus\Verein\Minutes($db,(string)$_SESSION['actor']))->canRead();
if($view==='minutes'||$minutesCrossedContext){$error=\Kulturhus\Native\Language\MinutesMessages::text($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\MinutesMessages::text($notice,$managerLanguageMessages);}
$taxCatalogueCrossedContext=($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&($_POST['action']??null)==='save-tax-account'&&!($view==='settings'&&$tab==='tax-accounts')&&$canFinance;
if(($view==='settings'&&in_array($tab,['tax-accounts','booking-keys'],true))||$taxCatalogueCrossedContext){$error=\Kulturhus\Native\Language\TaxCatalogueMessages::text($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\TaxCatalogueMessages::text($notice,$managerLanguageMessages);}
if($view==='messages'&&$tab==='inbox'){$error=\Kulturhus\Native\Language\MailboxMessages::notice($error,$managerLanguageMessages);$notice=\Kulturhus\Native\Language\MailboxMessages::notice($notice,$managerLanguageMessages);}
$mailboxCrossedContext=empty($mailboxSettingsContext)&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&is_string($_POST['action']??null)&&str_starts_with(trim($_POST['action']),'mailbox-')&&!($view==='messages'&&$tab==='inbox')&&\Kulturhus\Verein\BoardAccess::allowed($db,(string)$_SESSION['actor']);
if($mailboxCrossedContext||!empty($mailboxSettingsContext))$error=\Kulturhus\Native\Language\MailboxMessages::notice($error,$managerLanguageMessages);
$navigationEditingProfile=$editingProfile??false;$navigationMemberships=$memberships??[];
[$signedInName,$demoEnvironment,$demoLabel,$clubDisplay,$roles,$menuGroups,$menuRoute,$menuKey,$menuSearch,$showAccount,$showAppearance,$taskHelpEntry,$portalTabs,$renderedTaskHelp]=\Kulturhus\Verein\Permissions::navigationRead(static function()use($canWebsite,$website,$workspaceAccess,$view,$tab,$filters,$production,$navigationEditingProfile,$navigationMemberships,$managerLanguageCatalog,$db,$registry,$finance):array{
$workspaceAccess=$workspaceAccess->forMenu();
$editingProfile=$navigationEditingProfile;$memberships=$navigationMemberships;
$signedInName='';
$demoEnvironment=!$production;
$demoLabel=\Kulturhus\Verein\LocalRuntime::demo()?'Übungsumgebung · Demodaten':($demoEnvironment?'Lokale Testdaten':'');
$clubDisplay=\Kulturhus\Verein\LocalRuntime::demo()?'Übungsverein':'Mein Verein';
$roles=['demo-manager'=>'Superuser · Vereinsverwaltung','demo-finance'=>'Kassenwart','demo-member'=>'Mitglied · eigenes Profil','demo-editor'=>'Redaktion · Website'];
$menuGroups=\Kulturhus\Verein\ManagerNavigation::groups($workspaceAccess);
$menuRoute=array_replace($_GET,['view'=>$view,'tab'=>$tab]);
if($view==='members')$menuRoute['list']=($editingProfile??false)&&!empty($_GET['id'])?(empty($memberships)?'contacts':'members'):($filters['list']??'all');
if($view==='website'&&$tab===''&&$canWebsite&&array_keys($website->areas())===['press'])$menuRoute['tab']='press';
$menuKey=\Kulturhus\Verein\ManagerNavigation::key($menuRoute);
if($view==='members'&&!$workspaceAccess->allows(['view'=>'members']))$menuKey='portal:own';
$menuSearch=\Kulturhus\Verein\ManagerNavigation::search($workspaceAccess);
$showAccount=$managerLanguageCatalog!==null&&$workspaceAccess->allows(['view'=>'settings','tab'=>'account']);
$showAppearance=$managerLanguageCatalog!==null&&$workspaceAccess->allows(['view'=>'appearance']);
$taskHelpEntry=$workspaceAccess->allows(['view'=>'help'])
    ? \Kulturhus\Verein\Web\TaskHelp::contextRoute($workspaceAccess,$view,$tab,$_GET)
    : null;
$portalTabs = [];
if (($view==='portal' && in_array($tab,['own','documents','bank','changes','card'],true)) || ($view==='members' && $menuKey==='portal:own')) {
    foreach (['changes','card','bank'] as $portalTab) {
        $portalTabs[$portalTab] = $workspaceAccess->allows(['view'=>'portal','tab'=>$portalTab]);
    }
    $portalTabs['card'] = $portalTabs['card'] && (!empty(\Kulturhus\Verein\Permissions::actor($db,(string)$_SESSION['actor'])['contact_id']) || ($view==='portal' && $tab==='card'));
}
$helpQuery=$view==='help' ? $_GET : ['view'=>'help','help_topic'=>$taskHelpEntry['help_topic']??'access'];
$renderedTaskHelp=\Kulturhus\Verein\Web\TaskHelp::prepare($workspaceAccess,$registry->canWrite(),$finance->canWrite(),$helpQuery,true);
return [$signedInName,$demoEnvironment,$demoLabel,$clubDisplay,$roles,$menuGroups,$menuRoute,$menuKey,$menuSearch,$showAccount,$showAppearance,$taskHelpEntry,$portalTabs,$renderedTaskHelp];
});
unset($navigationEditingProfile,$navigationMemberships);
$managerAppearanceState = null;
$nameForHeader = '';
if($nativeManagerEnabled??false){
    [$menuGroups,$menuSearch,$managerAppearanceState,$nameForHeader,$signedInName] =
        \Kulturhus\Native\Integration\Navigation::header($db,$nativeAccess,$menuGroups,$menuSearch,$showAccount,
            $managerPageSettings['appearance']??null,$managerPageSettings['clubName']??null);
}
// The source menu already uses the unmodified German labels.
if($managerLanguageCatalog && !($managerPack['builtinGerman']??false)){$menuGroups=\Kulturhus\Native\Language\ManagerLabels::groups($menuGroups,$managerLanguageMessages);$menuSearch=\Kulturhus\Native\Language\ManagerLabels::search($menuSearch,$managerLanguageMessages);}
?>
<?php require __DIR__.'/brand-context.php';
require_once __DIR__.'/../../src/Web/ManagerPageAssets.php';
$managerRegistry=\Kulturhus\Verein\ManagerPageAssets::registry();
$managerAssets=$managerRegistry['assets'];
require_once __DIR__.'/../../native/Appearance/Values.php';

$managerAppearanceData=$managerAppearanceState['data']??\Kulturhus\Native\Appearance\Values::fromAccount($settings->section('account')['data']);
$managerAppearanceAttributes=\Kulturhus\Native\Appearance\Values::attributes($managerAppearanceData);
$managerIdentity=hash('sha256',(string)$_SESSION['actor'].'|'.(string)$_SESSION['csrf']);
$managerViews=array_values(array_diff(array_keys($views),['handbook']));
$navigationJson=\Kulturhus\Verein\ManagerPageAssets::navigationJson($managerIdentity,$managerViews,$managerRegistry);
// Reuse labels and asset registrations only when both still match this
// document. Permissions, menu links, notices and workspace are always rebuilt.
$browserFile=__DIR__.'/../../native/Language/compiled-browser.php';
$browserPack=($managerPack['builtinGerman']??false) && getenv('VEREIN_MODE')==='production' && is_file($browserFile)
    ? require $browserFile : null;
$browserMessages=$browserPack['json']??\Kulturhus\Native\Language\ManagerMessages::browserJson($managerLanguageMessages);
$browserVersion=hash('sha256',$navigationJson."\0".$managerLanguageLocale."\0".$browserMessages);
$keepMessages=($_SERVER['REQUEST_METHOD']??'')==='GET'
    && ($_SERVER['HTTP_X_KULTURHUS_NAVIGATION']??'')==='1'
    && hash_equals($browserVersion,$_SERVER['HTTP_X_KULTURHUS_INTERFACE']??'');
if($keepMessages){
    $navigationJson=\Kulturhus\Verein\ManagerPageAssets::navigationJson($managerIdentity,$managerViews,null);
}
header('Cache-Control: private, no-store');
header('Content-Type: text/html; charset=utf-8');header('X-Kulturhus-Page: manager-v1');
ob_start(); ?>
<?php
$tariffWorkspace=$view==='settings'&&in_array($tab,['rates','services'],true)
    &&(!empty($automationNativeRoute)||!empty($billingNativeRoute)||!empty($personalPriceNativeRoute)
        ||!empty($assignmentNativeRoute)||!empty($tariffNativeRoute));
$loadModuleTools=$view!=='dashboard'&&!$tariffWorkspace;
$bankRead=bankReadWithoutEditors($view,$tab,$_SERVER['REQUEST_METHOD']??'',$_GET);
$loadEditors=$loadModuleTools&&!$bankRead;
// Only large journals justify a separate stylesheet download. Use the authorised result, never a requested size.
$largeJournal=!empty($financeReportPageState['available'])
    &&$financeReportPageState['values']['report_type']==='journal'
    &&count($financeReportPageState['report']['rows'])>=1000;
$managerClubName=$nameForHeader!==''?$nameForHeader:$clubDisplay; ?>
<!doctype html><html lang="<?= e($managerLanguageLocale) ?>"><head><meta charset="utf-8"><meta name="manager-navigation" content='<?= $navigationJson ?>'><meta name="manager-interface" data-version="<?= $browserVersion ?>" <?php if($keepMessages): ?>data-unchanged="1"<?php else: ?>content="<?= $browserPack['attribute']??e($browserMessages) ?>"<?php endif ?>><?php $managerMetadataBytes=ob_get_length(); ?><script src="manager-interface.js"></script><script src="manager-lifecycle.js"></script>
<?php if($loadEditors): ?>
<link rel="stylesheet" href="photo-import.css"><script src="photo-import.js?v=2" defer></script><link rel="stylesheet" href="photo-editor.css?v=2"><script src="photo-editor.js?v=2" defer></script><script src="photo-copy.js?v=2" defer></script><script src="photo-library.js?v=2" defer></script>
<?php endif ?>
<meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($managerText($views[$view])) ?> · <?= e(\Kulturhus\Native\Shared\Product::TITLE) ?></title><meta name="theme-color" content="#e6bc35"><meta name="application-name" content="DVM"><meta name="apple-mobile-web-app-title" content="DVM"><link rel="manifest" href="push-manifest.webmanifest"><link rel="icon" type="image/svg+xml" sizes="any" href="dvm-icon.svg"><?php if($nativeManagerEnabled??false)echo \Kulturhus\Native\Web\BootstrapAssets::tags('', $managerAssets, includeTicketAndSocial: !$bankRead, largeJournal: $largeJournal); ?><link rel="stylesheet" href="style.css?v=14"><link rel="stylesheet" href="admissions.css?v=2"><link rel="stylesheet" href="form-validation.css?v=1"><script defer src="form-validation.js?v=7"></script><meta name="iban-country-lengths" content="<?= e(json_encode(\Kulturhus\Verein\Iban::LENGTHS,JSON_THROW_ON_ERROR)) ?>"><meta name="iban-country-patterns" content="<?= e(json_encode(\Kulturhus\Verein\Iban::PATTERNS,JSON_THROW_ON_ERROR)) ?>"><script defer src="iban-validation.js?v=2"></script><meta name="form-validation-post" content="<?= e(json_encode(['action'=>$mailingInterfaceAction,'fields'=>(\Kulturhus\Verein\FormValidation::fieldError($error)||($calendarFieldError??false)||($memberProfileFieldError??false)||($inventoryLocationFieldError??false)||($inventoryItemFieldError??false)||($inventoryMoveFieldError??false)),'identity'=>scalarFields($_POST,['id','target','doc','section','inbox_doc'])],JSON_THROW_ON_ERROR)) ?>"><link rel="stylesheet" href="dialogs.css?v=1"><script defer src="dialogs.js?v=1"></script><script defer src="app.js?v=15"></script><script defer src="workflows.js?v=7"></script><script defer src="choice-lists.js?v=1"></script><link rel="stylesheet" href="workflows.css?v=2"><link rel="stylesheet" href="navigation.css?v=3"><link rel="stylesheet" href="task-help.css?v=1"><link rel="stylesheet" href="simple-lists.css?v=1"><script defer src="simple-lists.js?v=2"></script>
<?php if($loadModuleTools||$tariffWorkspace): ?>
<link rel="stylesheet" href="settings.css?v=4"><link rel="stylesheet" href="account-settings.css?v=1"><script defer src="settings.js?v=3"></script>
<?php if(!$bankRead): ?><script defer src="tariff-native.js?v=1"></script><?php endif ?>
<?php endif ?>
<link rel="stylesheet" href="inventory.css?v=6"><link rel="stylesheet" href="select-search.css?v=1"><script defer src="select-search.js?v=6"></script>
<?php if($loadModuleTools): ?>
<script defer src="inventory.js?v=9"></script><link rel="stylesheet" href="documents.css?v=8">
<?php endif ?>
<?php if(!$tariffWorkspace&&!in_array($view,['dashboard','members','members-extra','contacts-extra','finance','donations','documents','inventory','material','chat','help','free','audit','gema'],true)): ?><link rel="stylesheet" href="website.css?v=2"><script defer src="website.js?v=modules1"></script><link rel="stylesheet" href="website-native.css?v=3"><link rel="stylesheet" href="newsletter-builder.css?v=2"><link rel="stylesheet" href="editorial-modules.css?v=1"><script defer src="website-native.js?v=modules1"></script><script defer src="newsletter-builder.js?v=modules1"></script><script defer src="website-navigation.js?v=modules1"></script><script defer src="editorial-design.js?v=1"></script><?php endif ?>
<?php if($loadModuleTools): ?>
<script defer src="documents.js?v=6"></script>
<?php endif ?>
<?php if($view==='finance'&&$tab==='reports'): ?><link rel="stylesheet" href="finance-reports.css?v=1"><script defer src="finance-reports.js?v=1"></script><?php endif ?><?php if($view==='finance'&&in_array($tab,['receipts','inbox'],true)): ?><link rel="stylesheet" href="invoice-approval.css?v=2"><?php endif ?><meta name="live-upload-restore" content="<?= e(json_encode(['action'=>$mailingInterfaceAction,'groupIds'=>arrayInput($_POST,'document_group_ids'),'groupLinks'=>is_array($_POST['document_group_links']??null)?$_POST['document_group_links']??[]:[],'groupFolders'=>is_array($_POST['document_group_folders']??null)?$_POST['document_group_folders']:[],'groupScopes'=>is_array($_POST['document_group_scopes']??null)?$_POST['document_group_scopes']:[],'fileGroups'=>is_array($_POST['document_groups']??null)?$_POST['document_groups']:[],'dates'=>is_array($_POST['document_dates']??null)?$_POST['document_dates']:[],'titles'=>is_array($_POST['document_titles']??null)?$_POST['document_titles']:[],'tokens'=>is_array($_POST['live_uploads']??null)?$_POST['live_uploads']:[],'files'=>array_map(static fn($r)=>['name'=>$r['name'],'key'=>$r['key']],array_filter($_SESSION['live_uploads']??[],static fn($r)=>($r['actor']??'')===($_SESSION['actor']??'')))],JSON_THROW_ON_ERROR)) ?>">
<?php if($loadEditors): ?>
<link rel="stylesheet" href="live-uploads.css?v=3"><script defer src="document-upload-groups.js?v=5"></script><script defer src="live-uploads.js?v=10"></script>
<?php endif ?>
<?php if($view==='handbook'): ?><link rel="stylesheet" href="handbook.css?v=2"><?php endif ?><?php if(($view==='finance'&&$tab==='bank')||!empty($treasuryRoute)): ?><link rel="stylesheet" href="bank-workflows.css?v=9"><?php endif ?><?php if($view==='members'): ?><?php if($editingProfile??false): ?><link rel="stylesheet" href="member-profile.css?v=5"><?php else: ?><link rel="stylesheet" href="member-list.css?v=3"><?php endif ?><?php endif ?><?php if($view==='settings'&&$tab==='roles'&&!($roleNativeRoute??false)): ?><script defer src="role-editor.js?v=1"></script><?php endif ?><link rel="stylesheet" href="brand.css?v=1"><?php if($nativeManagerEnabled??false)echo \Kulturhus\Native\Integration\Assets::tags($view, $managerAssets, $tariffWorkspace, $bankRead); ?><link rel="stylesheet" href="modern.css"><noscript><link rel="stylesheet" href="navigation-no-script.css"></noscript></head><body data-brand="<?= e($designBrand) ?>"<?= $managerAppearanceAttributes ?>>
<a class="skip" href="#main"><?= e($managerText('Zum Inhalt')) ?></a><aside class="sidebar" id="navigation" tabindex="-1">
<button type="button" class="btn btn-outline theme-secondary mobile-nav-close" data-menu-close><?= e($managerText('Menü schließen')) ?></button><noscript><a class="btn btn-outline theme-secondary mobile-nav-close-no-script" href="#main"><?= e($managerText('Menü schließen')) ?></a></noscript>
<a class="brand" href="?view=dashboard"><span class="brand-mark">D</span><strong>DVM<small>DeinVereinsManager</small></strong></a>
<div class="club-label"><?= e($managerClubName) ?></div><nav aria-label="<?= e($managerText('Hauptnavigation')) ?>">
<label class="menu-search"><?= e($managerText('Funktion finden')) ?><input class="form-control" type="search" data-menu-search placeholder="<?= e($managerText('z. B. Rechnung, Mitglied, GEMA')) ?>" aria-controls="menu-search-results"></label><small data-menu-search-status role="status"></small>
<div id="menu-search-results" class="menu-search-results" hidden><?php foreach($menuSearch as $entry): ?><a href="<?= e(url($entry['route']).(($entry['anchor']??'')==='connections'?'#connections':'')) ?>" hidden><?= e($entry['label']) ?></a><?php endforeach ?></div>
<?php foreach($menuGroups as $menuGroup):$active=in_array($menuKey,array_column($menuGroup['items'],'id'),true); ?>
<details class="nav-group <?= $active?'active':'' ?>" <?= $active&&$managerAppearanceData['admin_view']!=='focus'?'open':'' ?>><summary aria-label="<?= e($menuGroup['label']) ?>" title="<?= e($menuGroup['label']) ?>"><?= icon($menuGroup['icon']) ?><span><?= e($menuGroup['label']) ?></span><?= icon('chevron') ?></summary><div class="subnav nav flex-column"><strong class="nav-flyout-title"><?= e($menuGroup['label']) ?></strong><?php $showTaxHeading=true;foreach($menuGroup['items'] as $entry):
    if($showTaxHeading&&str_starts_with($entry['id'],'tax:')):$showTaxHeading=false; ?>
        <strong class="finance-tax-heading"><?= e(\Kulturhus\Native\Language\ManagerMessages::text('Steuern',$managerLanguageMessages??[])) ?></strong>
    <?php endif;require __DIR__.'/navigation-item.php'; endforeach ?></div></details><?php endforeach ?></nav><div class="sidebar-bottom"><?php if($nativeManagerEnabled??false): if($showAccount): ?><a class="account-link" href="?view=settings&amp;tab=account&amp;account_native=1"><span class="user-avatar">K</span><span><?= e($signedInName) ?><small><?= e($managerText('Mein Konto')) ?></small></span></a><?php endif;else: ?><details class="demo-access"><summary><span class="user-avatar"><?= $_SESSION['actor']==='demo-member'?'MM':'KV' ?></span><span>Testzugang<small><?= e($roles[$_SESSION['actor']]??'') ?></small></span></summary><form method="post"><?= csrf().hidden('action','persona') ?><label for="persona">Testrolle</label><select class="form-control" id="persona" name="actor"><?php foreach($roles as $key=>$label): ?><option value="<?= $key ?>" <?= $_SESSION['actor']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach ?></select><button class="btn btn-solid theme-primary">Testansicht öffnen</button></form></details><?php endif ?><button class="btn btn-outline theme-secondary collapse-sidebar" data-collapse><?= icon('arrow') ?><span><?= e($managerText('Einklappen')) ?></span></button></div></aside><button type="button" class="btn btn-outline theme-secondary menu-backdrop" data-menu-backdrop tabindex="-1" aria-label="<?= e($managerText('Menü schließen')) ?>"></button>
<div class="app"><header class="topbar"><button class="btn btn-outline theme-secondary icon-button mobile-menu" aria-label="<?= e($managerText('Navigation öffnen')) ?>" aria-controls="navigation" aria-expanded="false" data-menu><?= icon('menu') ?></button><noscript><a class="btn btn-outline theme-secondary mobile-menu-no-script" href="#navigation" aria-label="<?= e($managerText('Navigation öffnen')) ?>" aria-controls="navigation"><?= e($managerText('Menü')) ?></a></noscript><span class="breadcrumb"><?= e($managerClubName) ?></span><span class="test-badge"><span></span> <?= getenv('KULTURHUS_LOCAL_DEMO')?e($managerText('Synthetische Testdaten')):(($production||($nativeManagerEnabled??false))?e($managerText('Geschützter Vereinsbereich')):e($demoLabel)) ?></span><?php if($showAppearance): ?><a class="btn btn-outline theme-secondary" data-appearance-entry href="?view=appearance#account-appearance"><?=e($managerLanguageLocale==='en'?'Appearance':'Ansicht')?></a><?php endif ?><?php if($taskHelpEntry!==null):?><a class="btn btn-outline theme-secondary" data-task-help-entry href="<?=e(url($taskHelpEntry))?>" <?= $view==='help'?'aria-current="page"':'' ?> aria-label="<?=e($managerText('Hilfe'))?>"><?=e($managerText('Hilfe'))?></a><?php require __DIR__.'/../Help/inline.php';endif; ?><?php if($canWrite): ?><a class="icon-button" aria-label="<?= e($managerText('Änderungsverlauf')) ?>" href="?view=audit"><?= icon('clock') ?></a><?php endif ?></header><main id="main" tabindex="-1"<?= $view==='calendar'?' data-calendar-interface':($view==='gema'?' data-gema-interface':'') ?><?= $managerAppearanceAttributes ?>>
<?php if(($workspaceAllowed??false)&&($canFinance??false)&&$finance->canWrite()&&empty($_GET['payment_order'])):
 foreach(($managerPageSettings['approvals']??$finance->pendingBankApprovals()) as $approval):
 $inBankDialog=$view==='finance'&&$tab==='bank'&&input($_GET,'fints')==='1'&&input($_GET,'account')===$approval['account_id'];
 if($inBankDialog&&in_array($fintsStatus['phase']??'',['ready','tan','poll','decoupled'],true))continue; ?>
 <section class="notice" role="status" data-bank-approval>
  <div><strong><?= e($approval['name']) ?> · <?= e($approval['approval_step']) ?> · <?= $approval['phase']==='tan'?'Neue TAN nötig':'Bankfreigabe nötig' ?></strong>
   <div>Der automatische Abruf wartet. Bitte neu verbinden, den Leseabruf bei der Bank bestätigen und die Umsätze übernehmen.</div>
  </div>
  <a class="btn btn-solid theme-primary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$approval['account_id'],'fints'=>'1'])) ?>#fints-manual">Bankabruf freigeben</a>
 </section>
<?php endforeach;endif ?>
<?php if($notice!==''): ?><div class="notice" role="status"><?= icon('check') ?><?= e($notice) ?></div><?php endif ?><?php if($error!==''): ?><section class="error" role="alert" tabindex="-1"><strong><?= e($managerText('Bitte prüfen')) ?></strong><p><?= e($error) ?></p></section><?php endif ?>
<?php if($mailboxCrossedContext):require __DIR__.'/../Communication/mailbox-original-error.php';elseif($activityReportCrossedContext):$reportText=static fn(string $text,array $values=[]):string=>\Kulturhus\Native\Language\ActivityReportMessages::text($text,$managerLanguageMessages,$values);$reportFailure=new DomainException('Tätigkeitsbericht im ursprünglich geöffneten Bereich prüfen.',422);echo '<link rel="stylesheet" href="activity-reports.css?v=1"><div class="content activity-reports" data-activity-reports>';require __DIR__.'/../Governance/Reports/original.php';echo '</div>';elseif($memberChangeCrossedContext):$reviewChanges=$memberChangeAction==='member-change-review';$changeBase=['view'=>$reviewChanges?'members':'portal','tab'=>'changes'];$changeText=static fn(string $source,array $values=[]):string=>\Kulturhus\Native\Language\MemberChangeMessages::text($source,$managerLanguageMessages,$values);$changeUrl=static fn(array $query=[]):string=>url($changeBase+$query);$changeUiFailure=new DomainException('Mitgliederänderung im ursprünglich geöffneten Bereich prüfen.',422);echo '<link rel="stylesheet" href="member-changes.css?v=2"><div class="content member-changes" data-member-changes>';require __DIR__.'/../People/Members/Changes/original.php';echo '</div>';elseif($minutesCrossedContext):$minutes=new \Kulturhus\Verein\Minutes($db,(string)$_SESSION['actor']);$minutesText=static fn(string $source,array $values=[]):string=>\Kulturhus\Native\Language\MinutesMessages::text($source,$managerLanguageMessages,$values);$minutesUrl=static fn(array $query=[]):string=>url(['view'=>'minutes']+$query);$minutesUiFailure=new DomainException('Protokolle im ursprünglich geöffneten Bereich prüfen.',422);echo '<link rel="stylesheet" href="minutes.css?v=4"><div class="minutes-workspace" data-minutes-workspace>';require __DIR__.'/../Governance/Minutes/original.php';echo '</div>';elseif($taxCatalogueCrossedContext):$taxCatalogueTab='tax-accounts';$taxCatalogueText=static fn(string $s,array $values=[]):string=>\Kulturhus\Native\Language\TaxCatalogueMessages::text($s,$managerLanguageMessages,$values);$taxCatalogueFailure=new DomainException('Katalog im ursprünglich geöffneten Bereich prüfen.',422);require __DIR__.'/../Finance/Tax/tax-catalogue-error.php';elseif(isset($mailingPageState)&&$mailingsHandled):require __DIR__.'/../Communication/mailings.php';elseif(isset($nativeSystemErrorContent)):echo $nativeSystemErrorContent;elseif(isset($invoiceDraftReadState)&&$invoiceDraftReadState['state']!=='ready'):require __DIR__.'/../Finance/Invoices/invoice-draft-recovery.php';elseif($workspaceAllowed&&(($view==='settings'&&$tab==='api')||$workflowWorkspace||isset($nativeManagerContent)||($view==='portal'&&$tab==='vouchers')||($view==='documents'&&$tab==='activity-reports')||in_array($view,['free','minutes','material','handbook','help','appearance'],true)||$view==='dashboard'||$canRead||$canFinance||$settings->canManage()||$inventory->canReadLoans()||$documents->canRead()||($canWebsite&&in_array($view,['website','social','newsletter','press'],true))||($canAdmissions&&$view==='portal'&&in_array($tab,['application','admissions'],true)))): ?>

<?php if($portalTabs): ?>
<nav class="module-tabs section-sub-nav nav" aria-label="<?= e($managerText('Meine Vereinsdaten')) ?>"><a class="nav-link" href="?view=portal&amp;tab=own" <?= !in_array($tab,['documents','bank','changes','card'],true)?'aria-current="page"':'' ?>><?= e($managerText('Mein Profil')) ?></a><a class="nav-link" href="?view=portal&amp;tab=documents" <?= $tab==='documents'?'aria-current="page"':'' ?>><?= e($managerText('Meine Belege')) ?></a><?php if($portalTabs['changes']): ?><a class="nav-link" href="?view=portal&amp;tab=changes" <?= $tab==='changes'?'aria-current="page"':'' ?>><?= e($managerText('Meine Angaben ändern')) ?></a><?php endif ?><?php if($portalTabs['card']): ?><a class="nav-link" href="<?=e(url(['view'=>'portal','tab'=>'card']+(input($_GET,'person')!==''?['person'=>input($_GET,'person')]:[])))?>" <?= $tab==='card'?'aria-current="page"':'' ?>><?=e($managerText('Mitgliederausweis'))?></a><?php endif ?><?php if($portalTabs['bank']): ?><a class="nav-link" href="?view=portal&amp;tab=bank" <?= $tab==='bank'?'aria-current="page"':'' ?>><?= e($managerText('Bankverbindung & SEPA')) ?></a><?php endif ?></nav>
<?php endif ?>
<?php if(isset($nativeManagerContent)):echo $nativeManagerContent;elseif(!empty($treasuryRoute)):\Kulturhus\Native\Treasury\Page::show($db,$view,$_GET,$_POST);elseif($view==='appearance'):require __DIR__.'/../Auth/appearance.php';elseif($view==='help'):require __DIR__.'/../Help/tasks.php';elseif($view==='handbook'):require __DIR__.'/../Help/handbook.php';elseif(in_array($view,['finance','donations'],true)):
// A failed final check must discard the entire receipt including its forms.
// Suppress implicit buffer flushes on an interrupted render.
ob_start(static fn(string $html):string=>'');
try{
    if(isset($pendingOriginal))$financialOriginalSource=array_replace($pendingOriginal,['state'=>'ready','row'=>$financeEntry]);
    require __DIR__.'/../Finance/Accounting/finance.php';
    if(isset($pendingOriginal)){
        $financialOriginalSource=$originalReader->read($pendingOriginal);
        if($financialOriginalSource['state']==='ready' && ($deferReceiptTransfer??false)){
            // Still buffered. Only prepare payment controls for the same
            // original, evidence and approval as the visible review.
            require __DIR__.'/../../src/Web/transfer-page.php';
            if($error!==''){
                ob_clean();
                echo '<div class="error" role="alert">'.e($error).'</div>';
            }else{
                require __DIR__.'/../Finance/Accounting/receipt-payments.php';
            }
        }
        if($financialOriginalSource['state']!=='ready'){
            ob_clean();
            http_response_code(422);
            require __DIR__.'/../Finance/Accounting/financial-original-unavailable.php';
        }
    }
}catch(PDOException $failure){
    if(!isset($pendingOriginal) || !in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw $failure;
    // A related row (e.g. an existing reimbursement) may already be busy
    // while preparing the receipt, before the final original check.
    ob_clean();
    http_response_code(422);
    $financialOriginalSource=array_replace($pendingOriginal,['state'=>'unavailable','status'=>503,
        'message'=>'Die ursprüngliche Finanzquelle wird gerade bearbeitet. Bitte erneut prüfen.']);
    require __DIR__.'/../Finance/Accounting/financial-original-unavailable.php';
}catch(DomainException $ex){
    ob_clean();
    echo '<div class="error" role="alert">'.e($ex->getMessage()).'</div>';
}
echo ob_get_clean();
elseif($view==='members'&&$canRead):require __DIR__.'/../People/Members/members.php';elseif($view==='dashboard'):$homeActor=\Kulturhus\Verein\Permissions::actor($db,(string)$_SESSION['actor']);require __DIR__.((isset($dashboardState)?$dashboardState['personal']:($homeActor['members_access']==='none'&&!$canFinance&&!$settings->canManage()))?'/../People/Members/member-home.php':'/dashboard.php');elseif($view==='calendar'&&$canCalendar):require __DIR__.'/../Events/calendar.php';elseif($view==='audit'&&$canWrite): ?>
<div class="page-heading"><div><h1><?= e($managerText('Änderungsverlauf')) ?></h1><p><?= e($managerText('Letzte 100 gespeicherte Vorgänge')) ?></p></div></div><div class="content"><div class="table-scroll"><table class="table"><thead><tr><th><?= e($managerText('Zeitpunkt (Berlin)')) ?></th><th><?= e($managerText('Aktion')) ?></th><th><?= e($managerText('Akteur')) ?></th></tr></thead><tbody><?php $history=\Kulturhus\Verein\ActorNames::rows($db,\Kulturhus\Verein\Permissions::actor($db,(string)$_SESSION['actor'])['club_id'],$history,'actor_id');foreach($history as $h): ?><tr><td><?= e((new DateTimeImmutable($h['happened_at']))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i:s')) ?></td><td><?= e($h['action']) ?></td><td><?= e($h['name']) ?></td></tr><?php endforeach ?></tbody></table></div><p class="muted"><?= e($managerText('Änderungshistorie; kein manipulationssicherer Betriebsnachweis.')) ?></p></div>
<?php else:require __DIR__.'/module.php';endif ?>
<?php if($view==='settings'&&!in_array($tab,['status','api','system'],true))require __DIR__.'/../Settings/settings-software.php'; ?>
<?php endif ?></main></div><script defer src="live-search.js?v=1"></script><script defer src="manager-panels.js"></script><script defer src="manager-navigation.js"></script></body></html>
<?php return ob_get_clean();
