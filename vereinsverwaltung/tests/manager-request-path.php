<?php declare(strict_types=1);
// No database, site configuration, external server or active installation.
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/src/autoload.php';
require dirname(__DIR__).'/src/Web/ManagerPageAssets.php';

use Kulturhus\Native\Integration\{ManagerPage,ProductionSite,PublicSite};
use Kulturhus\Native\Web\PublicAssets;
use Kulturhus\Verein\ManagerPageAssets;

$check=static function(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$receipt=['view'=>'finance','tab'=>'receipts'];
$entry=['action'=>'create-entry','position_amount'=>['5.00']];
$check(ManagerPage::personalCommand($receipt,$entry,[]),'plain receipt');
$check(!ManagerPage::personalCommand($receipt,$entry+['inbox_guided'=>'1'],[]),'inbox keeps its own checks');
$check(!ManagerPage::personalCommand($receipt,$entry,['upload'=>[]]),'file processing retains the full path');
$check(!ManagerPage::personalCommand($receipt+['other'=>'1'],$entry,[]),'unknown options');
$check(!ManagerPage::personalCommand(['view'=>'members','id'=>'first'],['action'=>'save','id'=>'second'],[]),'different profile');
$check(!ManagerPage::personalCommand(['view'=>'members'],['action'=>['save']],[]),'invalid action');
$check(!ManagerPage::personalCommand(['view'=>'settings'],['action'=>'identity-assign'],[]),'directory operation');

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
    $check(\Kulturhus\Native\Web\BootstrapAssets::tags('',$assets)===\Kulturhus\Native\Web\BootstrapAssets::tags(''),
        'manager uses the same pinned Bootstrap files as the standalone renderer');
    foreach (['members','website'] as $view) {
        $check(\Kulturhus\Native\Integration\Assets::tags($view,$assets)===\Kulturhus\Native\Integration\Assets::tags($view),
            'manager assets match standalone file versions for '.$view);
    }
    $_SERVER['HTTP_HOST']='assets.example.invalid';
    $_SERVER['HTTPS']='on';
    foreach (['app.js','native-manager.js','style.css'] as $file) {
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
