<?php declare(strict_types=1);
// No database, site configuration, external server or active installation.
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/src/autoload.php';
require dirname(__DIR__).'/src/Web/ManagerPageAssets.php';

use Kulturhus\Native\Integration\{ManagerPage,ProductionSite};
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
    $check(session_status()===PHP_SESSION_NONE,'asset delivery starts no session');
} finally {
    if (is_file($private.'/operations.lock')) unlink($private.'/operations.lock');
    rmdir($private);
}
echo "PASS manager command selection and database-free asset delivery\n";
