<?php declare(strict_types=1);
// No database, site configuration, external server or active installation.
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/src/autoload.php';
require dirname(__DIR__).'/src/Web/ManagerPageAssets.php';

use Kulturhus\Native\Integration\{ManagerPage,ProductionSite,PublicSite};
use Kulturhus\Native\Web\PublicAssets;
use Kulturhus\Native\Language\{InvoiceEntryMessages,ManagerMessages,PhotoMessages};
use Kulturhus\Verein\ManagerPageAssets;
use Kulturhus\Verein\Finance\Banking\NativeTransfer\TransferInput;

$check=static function(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
// An approved invoice can open the payment form with only the HTTP autoloader.
$payment=TransferInput::initial('test-invoice');
$payment['operation']='pay';
$payment['data']=array_replace($payment['data'],['account'=>'test-bank','execution_date'=>'2026-10-15',
    'purpose'=>'Testrechnung','reason'=>'Testzahlung','transfer_mode'=>'instant']);
$check(TransferInput::normalize($payment)===$payment,'direct payment form can validate a transfer on first access');
foreach([['view'=>'dashboard'],['view'=>'dashboard','period'=>'12','dashboard_reviews_page'=>'2'],
    ['view'=>'finance','tab'=>'bank','dues_review'=>'1','dues_choose'=>'payment','dues_form'=>'past'],
    ['view'=>'finance','tab'=>'receipts','per_page'=>'20','order'=>'desc','sort'=>'document_date'],
    ['view'=>'finance','tab'=>'contributions','q'=>'2025','page'=>'2'],
    ['view'=>'finance','tab'=>'inbox'],['view'=>'finance','tab'=>'inbox','inbox_doc'=>'original'],
    ['view'=>'members','list'=>'contacts','q'=>'Sample'],['view'=>'members','page'=>'3','show_lists'=>'1','dues_year'=>'2025']] as $route){
    foreach(['GET','HEAD'] as $method)$check(ManagerPage::summaryRead($route,$method,[],[]),'read-only overview '.$method);
    $check(!ManagerPage::summaryRead($route,'POST',[],[])&&!ManagerPage::summaryRead($route,'GET',['action'=>'save'],[])
        && !ManagerPage::summaryRead($route,'GET',[],['file'=>[]]),'commands and uploads need full dispatch');
}
foreach([[],['view'=>'dashboard','document_file'=>'abc'],['view'=>'dashboard','period'=>[]],
    ['view'=>'members','saved'=>'abc'],['view'=>'members','tab'=>'archive'],['view'=>'members','list'=>'birthdays'],
    ['view'=>'members','id'=>'abc'],['view'=>'members','import'=>'1'],['view'=>'members','download'=>'xlsx'],
    ['view'=>'finance','tab'=>'inbox','invoice_supplier_options'=>'1'],
    ['view'=>'finance','tab'=>'inbox','assign_mode'=>'1'],['view'=>'finance','tab'=>'inbox','document_file'=>'abc'],
    ['view'=>'finance','tab'=>'receipts','entry'=>'abc'],['view'=>'finance','tab'=>'contributions','new_entry'=>'1'],
    ['view'=>'finance','tab'=>'receipts','per_page'=>[]],
    ['view'=>'finance','tab'=>'bank','dues_review'=>'1','enable_continue'=>'1'],
    ['native_endpoint'=>'chat-status','chat_badge'=>'1','item'=>'']] as $route){
    $check(!ManagerPage::summaryRead($route,'GET',[],[]),'specialized and unresolved requests retain their handlers');
}
$journal=['view'=>'finance','tab'=>'bank'];
foreach([$journal,$journal+['account'=>'bank','bank_page'=>'2','bank_q'=>'0','assignment'=>'open',
    'bank_from'=>'2026-01-01','bank_to'=>'2026-12-31','bank_amount'=>'2,50','bank_direction'=>'out'],
    $journal+['account'=>'cash','cash_page'=>'2','from'=>'2026-01-01','to'=>'2026-12-31']] as $route){
    foreach(['GET','HEAD'] as $method)$check(ManagerPage::summaryRead($route,$method,[],[]),'journal and cash filters share the verified read');
    $check(!ManagerPage::summaryRead($route,'POST',[],[]) && !ManagerPage::summaryRead($route,'GET',['action'=>'create-account'],[])
        && !ManagerPage::summaryRead($route,'GET',[],['file'=>[]]),'bank writes never use the early release path');
}
foreach(['payment_order','bank_import','new_account','new_transaction','fints','edit_account','directory',
    'cash_settle','year_review','document_file','transaction','entry','import_original','unknown'] as $key){
    $check(!ManagerPage::supports($journal+['bank_page'=>'2',$key=>'1'],'GET'),'bank action preserves full dispatch '.$key);
}
$check(!ManagerPage::supports($journal+['bank_q'=>[]],'GET'),'malformed journal query uses full validation');
$movement=$journal+['account'=>'sample','transaction'=>str_repeat('f',32),'bank_page'=>'2'];
foreach([$movement,$movement+['match_draft'=>str_repeat('a',32)],$movement+['payment_tag'=>str_repeat('c',32)],
    $movement+['tag_history'=>'transaction'],$movement+['tag_history'=>'transaction','tag_until'=>'10'],
    $movement+['tag_history'=>'catalogue','payment_tag'=>str_repeat('c',32)],
    $movement+['partial_panel'=>'1'],$movement+['dues_panel'=>'current'],$movement+['dues_panel'=>'former'],$movement+['tag_receipt'=>str_repeat('d',32)],$movement+['match_q'=>'0','match_page'=>'2','own_q'=>'','own_page'=>'1','own_account'=>'cash',
    'excess_q'=>'0','excess_history_page'=>'1','excess_page'=>'3']] as $query){
    foreach(['GET','HEAD'] as $method)$check(ManagerPage::summaryRead($query,$method,[],[]),'exact payment and candidate pages share a verified read');
    $check(!ManagerPage::supports($query,'POST') && !ManagerPage::summaryRead($query,'GET',['action'=>'allocate'],[])
        && !ManagerPage::summaryRead($query,'GET',[],['file'=>[]]),'allocation, edits and uploads keep the write path');
}
foreach([['tag_history'=>'catalogue'],['tag_history'=>'other'],['tag_until'=>'1'],
    ['tag_history'=>'transaction','tag_until'=>[]],['tag_history'=>'transaction','tag_until'=>'0'],
    ['entry'=>str_repeat('e',32)],['match_draft'=>'held'],['payment_tag'=>'other'],['tag_receipt'=>[]],['dues_panel'=>[]],['dues_panel'=>'other'],['partial_panel'=>[]],['partial_panel'=>'0'],['dues_review'=>'1'],['quick_match'=>'1'],
    ['match_q'=>[]],['transaction'=>[]],['transaction'=>''],['transaction'=>str_repeat('a',32)."\n"],
    ['payment_order'=>'1'],['unknown'=>'1']] as $special){
    $check(!ManagerPage::supports(array_replace($movement,$special),'GET'),'partial and special payment requests retain full handling');
}
$modules=json_decode(file_get_contents(__DIR__.'/../src/module-files.json'),true,64,JSON_THROW_ON_ERROR);
$check((require __DIR__.'/../src/compiled-module-files.php')===$modules,'release module map matches development');
foreach(['Web/ApplicationCataloguePage','Web/ApplicationReviewForm','Web/ManualApplicationPage','Web/ApplicationSetupForm',
    'Web/MemberBankSettingsPage','Web/MemberArchivePage','Web/DocumentAssociationForm','Web/DocumentSharingForm',
    'EditorialModules','EditorialModulePreferences','SocialMediaWorkspace','NewsletterWorkspace','BalancePeriodSourceForm',
    'BalanceSourceDecisionForm','BalancePostingForm','BalanceYearClosingForm','BalanceSetupForm','BalanceMappingForm'] as $name){
    $check(class_exists('Kulturhus\\Verein\\'.str_replace('/','\\',$name)),'autoload manager form '.$name);
}
foreach(['de','en'] as $locale){
    $messages=InvoiceEntryMessages::messages($locale);
    $labels=InvoiceEntryMessages::client($messages);
    if($locale==='de')$check($labels===[],'do not repeat default invoice labels in HTML');
    foreach(InvoiceEntryMessages::ENGLISH as $source=>$_){
        $check(($labels[$source]??$source)===InvoiceEntryMessages::text($source,$messages),'invoice client translation '.$locale);
    }
}
$override='1. Rechnungsdaten';
$check(InvoiceEntryMessages::client([InvoiceEntryMessages::key($override)=>'Individuell'])===[$override=>'Individuell'],'retain custom invoice labels');
$review=['view'=>'finance','tab'=>'bank','dues_review'=>'1','account'=>'local','dues_filter'=>'2025',
    'dues_page'=>'3','dues_search'=>'Test','dues_all'=>'0','dues_choose'=>'payment','dues_form'=>'past'];
foreach(['GET','HEAD'] as $method){
    foreach(['social','press'] as $module){
        $events=['view'=>$module,'section'=>'events'];
        $check(!ManagerPage::supports($events,$method)&&!ManagerPage::supports($events+['source'=>'website'],$method),
            'event history and selection keep independent authorization '.$module.' '.$method);
    }
    $check(ManagerPage::supports(['view'=>'social','section'=>'compose'],$method),'regular social composer keeps shared page read '.$method);
}
foreach(['GET','HEAD'] as $method)$check(ManagerPage::supports($review,$method),'dues selection shares native page authorization');
$check(!ManagerPage::supports($review,'POST'),'dues assignment needs fresh write authorization');
foreach([['transaction'=>'payment'],['payment_order'=>'1'],['bank_import'=>'1'],['dues_page'=>[]],
    ['dues_review'=>'0'],['tab'=>'receipts'],['download'=>'1']] as $extra){
    $check(!ManagerPage::supports(array_replace($review,$extra),'GET'),'mixed dues and bank actions use their own handlers');
}
$inbox=['view'=>'finance','tab'=>'inbox','status'=>'open','inbox_page'=>'2','inbox_q'=>'Test','inbox_year'=>'2026'];
$detail=$inbox+['inbox_doc'=>'original'];
$checks=['view'=>'documents','tab'=>'checks'];
$check(ManagerPage::supports($checks+['check'=>'proof-1'],'GET')&&ManagerPage::supports($checks+['new_check'=>'1'],'HEAD'),'check forms can read a single page snapshot');
$check(ManagerPage::supports($checks+['check_page'=>'2','q'=>'Ä','state'=>'active','attention'=>'due','check_category'=>'permit'],'GET'),'check filters use the same read path');
$check(!ManagerPage::supports($checks+['check'=>'proof-1'],'POST')&&!ManagerPage::supports($checks+['download'=>'proof-1'],'GET'),'check writes and downloads remain separate');
$check(!ManagerPage::supports($checks+['check'=>['proof-1']],'GET')&&!ManagerPage::supports(['view'=>'documents','check'=>'proof-1'],'GET'),'check routes require scalar inputs and the correct tab');
$check(ManagerPage::supports($inbox,'GET')&&ManagerPage::supports($detail,'GET')&&ManagerPage::supports($detail,'HEAD'),'filtered invoice list and detail');
$check(!ManagerPage::supports($detail,'POST'),'writes keep the full command path');
$check(!ManagerPage::supports($detail+['assign_mode'=>'1'],'GET')&&!ManagerPage::supports($detail+['new_entry'=>'1'],'GET'),'assignment and creation keep separate paths');
$check(!ManagerPage::supports(array_replace($detail,['inbox_doc'=>['original']]),'GET'),'no structured invoice id');
$check(!ManagerPage::supports($detail+['invoice_supplier_options'=>'1'],'GET'),'no mixed detail and supplier lookup');
$suppliers=['view'=>'finance','tab'=>'inbox','invoice_supplier_options'=>'1'];
$check(ManagerPage::supports($suppliers+['q'=>'Müller','page'=>'1','exact'=>'1'],'GET'),'supplier suggestions');
$check(!ManagerPage::supports($suppliers,'POST'),'supplier reads only');
$check(!ManagerPage::supports($suppliers+['invoice_supplier_create'=>'1'],'GET'),'no mixed supplier requests');
$check(!ManagerPage::supports($suppliers+['q'=>['name']],'GET'),'no structured company lookup');
$check(!ManagerPage::supports(array_replace($suppliers,['tab'=>'bank']),'GET'),'supplier lookup belongs to inbox');
$changes=['view'=>'members','tab'=>'changes'];
$personal=['view'=>'portal','tab'=>'changes'];
$check(ManagerPage::supports($changes+['q'=>'Müller','page'=>'2','state'=>''],'GET'),'review page with filters');
$check(ManagerPage::supports($personal+['compose'=>'1'],'HEAD'),'personal form');
$check(!ManagerPage::supports($personal,'POST'),'write keeps full change handling');
$check(!ManagerPage::supports($changes+['compose'=>'1'],'GET'),'no submission on board route');
$check(!ManagerPage::supports($personal+['q'=>['x']],'GET'),'no structured filter');
$check(!ManagerPage::supports($changes+['other'=>'1'],'GET'),'unknown review options');
$receipt=['view'=>'finance','tab'=>'receipts'];
foreach(['receipts','contributions'] as $tab){
    $detail=['view'=>'finance','tab'=>$tab,'entry'=>str_repeat('a',32),'q'=>'0','page'=>'3','per_page'=>'20','order'=>'desc'];
    foreach(['GET','HEAD'] as $method){
        $check(ManagerPage::receiptRead($detail,$method,[],[]) && !ManagerPage::summaryRead($detail,$method,[],[]),
            'original shares authorization but retains its payment and session handlers');
    }
    $check(!ManagerPage::supports($detail,'POST') && !ManagerPage::receiptRead($detail,'GET',['action'=>'record-payment'],[])
        && !ManagerPage::receiptRead($detail,'HEAD',[],['upload'=>[]]),'receipt writes keep their own authorization');
    foreach([['entry'=>''],['entry'=>'invalid'],['entry'=>['wrong']],['entry'=>str_repeat('a',32)."\n"],
        ['candidate'=>str_repeat('b',32)],['candidate'=>['wrong']],['match_account'=>'other'],['payment_match'=>'1'],
        ['edit_positions'=>'1'],['transfer_draft'=>'abc'],['transaction'=>'other'],['new_entry'=>'1'],['download'=>'1']] as $other){
        $check(!ManagerPage::supports(array_replace($detail,$other),'GET'),'mixed or invalid receipt needs separate handling');
    }
}
$picker=$receipt+['entry'=>str_repeat('b',32),'reimbursement_member_page'=>'2','reimbursement_member_search'=>'0'];
$check(ManagerPage::receiptRead($picker,'GET',[],[])&&!ManagerPage::summaryRead($picker,'GET',[],[]),
    'member lookup on an exact expense keeps receipt review and session handling');
$payments=$receipt+['entry'=>str_repeat('c',32),'reimbursement_payment_search'=>'0','reimbursement_payment_page'=>'2'];
$check(ManagerPage::receiptRead($payments,'HEAD',[],[])&&!ManagerPage::supports($payments,'POST')
    &&!ManagerPage::receiptRead($payments+['reimbursement_key'=>'x'],'GET',[],[]),
    'payment candidate filters keep the receipt path without allowing write actions or saved results');
$check(!ManagerPage::supports($picker,'POST')&&!ManagerPage::supports($picker+['reimbursement_key'=>'x'],'GET')
    &&!ManagerPage::supports(array_replace($picker,['reimbursement_member_search'=>['other']]),'GET')
    &&!ManagerPage::supports($receipt+['reimbursement_member_page'=>'1'],'GET')
    &&!ManagerPage::supports(array_replace($picker,['tab'=>'contributions']),'GET'),
    'member picker parameters never enable commands, lists or other tabs');
$entry=['action'=>'create-entry','position_amount'=>['5.00']];
$check(ManagerPage::personalCommand($receipt,$entry,[]),'plain receipt');
$check(!ManagerPage::personalCommand($receipt,$entry+['inbox_guided'=>'1'],[]),'inbox keeps its own checks');
$check(!ManagerPage::personalCommand($receipt,$entry,['upload'=>[]]),'file processing retains the full path');
$check(!ManagerPage::personalCommand($receipt+['other'=>'1'],$entry,[]),'unknown options');
$check(!ManagerPage::personalCommand(['view'=>'members','id'=>'first'],['action'=>'save','id'=>'second'],[]),'different profile');
$check(!ManagerPage::personalCommand(['view'=>'members'],['action'=>['save']],[]),'invalid action');
$check(!ManagerPage::personalCommand(['view'=>'settings'],['action'=>'identity-assign'],[]),'directory operation');

// The client already has the source text. Preserve every namespaced
// mapping whenever a translation or club-specific label is present.
$german=ManagerMessages::build('de');
$compiled=require dirname(__DIR__).'/native/Language/compiled-browser.php';
$check(ManagerMessages::browserJson($german)==='{}'&&$compiled===['json'=>'{}','attribute'=>'{}'],
    'German browser defaults need no repeated dictionary');
foreach(ManagerMessages::browser($german) as $key=>$label){
    $check($label===$key||in_array($key,['photo:'.$label,'minutes:'.$label,'content:'.$label,'media:'.$label],true),
        'omitted browser label matches a supported client fallback');
}
$custom=$german;
$custom[PhotoMessages::key('Wiederherstellen')]='Noch einmal <&> "Foto"';
foreach([ManagerMessages::build('en'),$custom] as $messages){
    $check(json_decode(ManagerMessages::browserJson($messages),true,512,JSON_THROW_ON_ERROR)===ManagerMessages::browser($messages),
        'translated and customised browser messages keep exact keys, values and precedence');
}
$check(ManagerMessages::browserJson($german)==='{}','overrides cannot leak to the next German page');

$private=sys_get_temp_dir().'/manager-assets-'.bin2hex(random_bytes(12));
if (!mkdir($private,0700)) throw new RuntimeException('Private directory required');
try {
    foreach (['VEREIN_PRIVATE_ROOT'=>$private,'VEREIN_DATABASE'=>'disabled','VEREIN_AUTH'=>'native',
        'KH_NATIVE_MANAGER'=>'1','VEREIN_ALLOWED_HOSTS'=>'assets.example.invalid','VEREIN_CLUB'=>'synthetic',
        'VEREIN_PUBLIC_URL'=>'https://assets.example.invalid','KULTURHUS_LOCAL_DEMO'=>'0'] as $name=>$value) {
        putenv($name.'='.$value);
    }
    putenv('VEREIN_MODE=synthetic');
    $assets=ManagerPageAssets::manifest();
    putenv('VEREIN_MODE=production');
    $check(ManagerPageAssets::manifest()===$assets,'release and local asset URLs must match');
    $registry=ManagerPageAssets::registry();
    $check($registry===(require __DIR__.'/../src/Web/compiled-manager-assets.php'),'release uses the shipped registry');
    $check(array_keys($registry)===['assets','json'],'only public assets may be shared');
    foreach(["a'&<>","b"] as $identity){
        $views=['members',"test'&<>"];
        $page=['protocol'=>1,'identity'=>$identity,'views'=>$views];
        foreach([true,false] as $partial){
            $json=ManagerPageAssets::navigationJson($identity,$views,$partial?null:$registry);
            $expected=$page+($partial?['reuseAssets'=>true]:['assets'=>$assets]);
            $check($json===json_encode($expected,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP),
                'session navigation and escaping match the full encoder');
        }
    }
    putenv('KH_NATIVE_MANAGER=0');
    $check(!isset(ManagerPageAssets::manifest()['native-manager.js']),'standalone manager keeps its own asset list');
    putenv('KH_NATIVE_MANAGER=1');
    $check(\Kulturhus\Native\Web\BootstrapAssets::tags('',$assets)===\Kulturhus\Native\Web\BootstrapAssets::tags(''),
        'manager uses the same pinned Bootstrap files as the standalone renderer');
    $journalStyle=\Kulturhus\Native\Web\BootstrapAssets::MANAGER_STYLE;
    $vendorStyle='bootstrap-'.\Kulturhus\Native\Web\BootstrapAssets::VERSION.'.min.css';
    $standard=\Kulturhus\Native\Web\BootstrapAssets::tags('',$assets);
    $journal=\Kulturhus\Native\Web\BootstrapAssets::tags('',$assets,largeJournal:true);
    $check(substr_count($journal,$assets[$journalStyle]['url'])===1
        &&str_replace($assets[$journalStyle]['url'],$assets[$vendorStyle]['url'],$journal)===$standard,
        'large journal replaces only the framework URL and keeps its position');
    $check(\Kulturhus\Native\Web\BootstrapAssets::tags('',largeJournal:true)===$standard,
        'use the pinned original when the manager registry is unavailable');
    foreach (['members','website'] as $view) {
        $check(\Kulturhus\Native\Integration\Assets::tags($view,$assets)===\Kulturhus\Native\Integration\Assets::tags($view),
            'manager assets match standalone file versions for '.$view);
    }
    $_SERVER['HTTP_HOST']='assets.example.invalid';
    $_SERVER['HTTPS']='on';
    foreach (['app.js','native-manager.js','style.css',$vendorStyle,$journalStyle] as $file) {
        $_SERVER['REQUEST_URI']='/vereinsverwaltung/'.$assets[$file]['url'];
        $_GET=['v'=>substr($assets[$file]['url'],-16)];
        foreach (['GET','HEAD'] as $method) {
            $_SERVER['REQUEST_METHOD']=$method;
            http_response_code(200);
            ob_start();
            ProductionSite::serve();
            $body=ob_get_clean();
            $check(http_response_code()===200 && ($method==='HEAD' ? $body==='' : substr(hash('sha256',$body),0,16)===$_GET['v']),
                'static response must not require a database or session');
        }
    }
    $body='<script src="manager-interface.js"></script><link rel="stylesheet" href="style.css?v=14"></head>'
        .'<body><link rel="stylesheet" href="member-profile.css"><a href="style.css">Link</a>'
        .'<link rel="stylesheet" href="https://example.invalid/other.css"></body>';
    foreach(['data-unchanged="1"','content="'.str_repeat('Änderung &amp; Übersicht ',4000).'"'] as $attribute){
        $head='<!doctype html><html lang="de"><head><meta name="manager-interface" '.$attribute.'>';
        $page=ManagerPageAssets::versionHtml($head.$body,$assets,strlen($head));
        $check($page===ManagerPageAssets::versionHtml($head.$body,$assets)
            &&str_starts_with($page,$head.'<script src="'.$assets['manager-interface.js']['url'].'"')
            &&str_contains($page,'href="'.$assets['member-profile.css']['url'].'"></head><body>')
            &&str_contains($page,'href="https://example.invalid/other.css"'),
            'full and partial navigation keep all metadata, version the first script and move only registered styles');
    }
    $de=\Kulturhus\Native\Language\ManagerLabels::messages('de');
    $en=\Kulturhus\Native\Language\ManagerLabels::messages('en');
    $de['nav_group_start']='Custom label';
    $check(\Kulturhus\Native\Language\ManagerLabels::messages('de-DE')['nav_group_start']!=='Custom label'
        &&$en===\Kulturhus\Native\Language\ManagerLabels::messages('en-GB')
        &&$en!==\Kulturhus\Native\Language\ManagerLabels::messages('de'),
        'built-in menu labels stay independent of locale variants and custom wording');
    $check(preg_match('/^[a-f0-9]{64}$/D',PublicAssets::versions()['@website']??'')===1,
        'website version is part of the installed package');
    foreach (PublicSite::assets()+['/assets/account.css'=>dirname(__DIR__).'/native/Web/assets/account.css'] as $path=>$file) {
        if ($path==='/assets/saxophone.jpg') continue; // depends on the club indexing settings
        $digest=hash_file('sha256',$file);
        $check(PublicAssets::version($file)===substr($digest,0,16),'invalid release version for '.$path);
        $_GET=['v'=>substr($digest,0,16)];
        $_SERVER['REQUEST_URI']=$path.'?v='.$_GET['v'];
        foreach (['GET','HEAD'] as $method) {
            $_SERVER['REQUEST_METHOD']=$method;
            http_response_code(200);
            ob_start();
            ProductionSite::serve();
            $body=ob_get_clean();
            $check(http_response_code()===200&&($method==='HEAD'?$body==='':hash('sha256',$body)===$digest),
                'database-free public file '.$path.' '.$method);
        }
    }
    foreach (['/assets/saxophone.jpg','/assets/unknown.css','/assets/../public/app.js',
              '/media/abc/thumb','/website-document/example','/api/v1','/login/'] as $path) {
        $check(!PublicSite::staticAsset($path,'GET'),'unregistered or club-dependent path '.$path);
    }
    $_SERVER['REQUEST_URI']='/assets/public.js';
    $_SERVER['HTTP_IF_NONE_MATCH']='"'.hash_file('sha256',PublicSite::assets()['/assets/public.js']).'"';
    foreach (['GET'=>304,'HEAD'=>304,'POST'=>405] as $method=>$status) {
        $_SERVER['REQUEST_METHOD']=$method;
        http_response_code(200);
        ob_start();
        ProductionSite::serve();
        $check(ob_get_clean()===''&&http_response_code()===$status,'public asset method and validator '.$method);
    }
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    $_SERVER['REQUEST_METHOD']='GET';
    $_SERVER['HTTPS']='off';
    http_response_code(200);
    ob_start();
    ProductionSite::serve();
    $rejected=ob_get_clean();
    $check(in_array(http_response_code(),[301,302,307,308,403],true)
        &&$rejected!==file_get_contents(PublicSite::assets()['/assets/public.js']),'HTTPS check precedes asset selection');
    $check(session_status()===PHP_SESSION_NONE,'asset delivery starts no session');
} finally {
    if (is_file($private.'/operations.lock')) unlink($private.'/operations.lock');
    rmdir($private);
}
echo "PASS manager command selection and database-free manager and website assets\n";
