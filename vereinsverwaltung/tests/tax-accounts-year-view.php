<?php declare(strict_types=1);
// Rendering only: no database, runtime configuration, mail or transport.
require __DIR__.'/../native/bootstrap.php';require __DIR__.'/../src/bootstrap.php';
function input(array $row,string $key,string $default=''):string{return (string)($row[$key]??$default);}
function e(mixed $text):string{return htmlspecialchars((string)$text,ENT_QUOTES,'UTF-8');}
function hidden(string $name,mixed $value):string{return '<input type="hidden" name="'.e($name).'" value="'.e($value).'">';}
function csrf():string{return hidden('csrf','synthetic-only');}
function url(array $params):string{return '?'.http_build_query($params);}
$count=0;
function check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException($label);$count++;}
$finance=new class{public function taxAccounts():array{return [];}public function canWrite():bool{return true;}};
$_GET=['view'=>'settings','tab'=>'tax-accounts'];$_POST=[];$canFinance=false;
ob_start();require __DIR__.'/../views/Finance/Tax/tax-accounts.php';$denied=ob_get_clean();
check(str_contains($denied,'Finanzberechtigung erforderlich.'),'finance permission remains required');
check(!str_contains($denied,'Jahresstände'),'no catalog view without permission');
$canFinance=true;
ob_start();require __DIR__.'/../views/Finance/Tax/tax-accounts.php';$html=ob_get_clean();
check(str_contains($html,'Jahresstände des Kontenplans'),'plain annual heading');
foreach([2025,2026] as $year)check(str_contains($html,'DATEV-Kontenplan '.$year),'actual source year '.$year);
check(str_contains($html,'ältere Belege'),'historical meaning explained');
foreach(['active_verified','tools/check-datev','Prüfsumme','Quelle &amp; Umfang'] as $internal)
    check(!str_contains($html,$internal),'no technical release details '.$internal);
check(str_contains($html,'save-tax-account'),'existing account editor retained');
check(str_contains($html,'rel="noreferrer"'),'source links retained safely');
$finance=new class{
    public function taxAccounts():array{return [
        '42000'=>['name'=>'Hallenfest <West> & Ost','active'=>0,'custom'=>0,'category'=>'revenue'],
        '42101'=>['name'=>'Eigener Markt','active'=>1,'custom'=>1,'category'=>'revenue'],
    ];}
};
$lookup=static function(string $code,string $locale='de')use($finance,$canFinance):string{
    $managerLanguageMessages=\Kulturhus\Native\Language\TaxCatalogueMessages::messages($locale);
    $_GET=['view'=>'settings','tab'=>'booking-keys','q'=>$code];
    ob_start();require __DIR__.'/../views/Finance/Accounting/booking-keys.php';return ob_get_clean();
};
$renamed=$lookup('42000');
check(str_contains($renamed,'Im Verein heißt es „Hallenfest &lt;West&gt; &amp; Ost“.')&&str_contains($renamed,'Im SKR42 heißt es „Erlöse“'),'escaped club name and actual reference name');
check(str_contains($renamed,'derzeit deaktiviert')&&str_contains($renamed,'q=42000&amp;active='),'inactive account remains reachable');
$custom=$lookup('42101');
check(str_contains($custom,'Vereinseigen · „Eigener Markt“ · Kategorie Betriebliche Erträge.')&&!str_contains($custom,'Im SKR42 heißt es'),'no official name for a club account');
$standard=$lookup('40000');
foreach([$standard,$custom,$renamed] as $notice)check(preg_match('/Betriebliche Erträge[.]\s+Die Sphäre/u',$notice)===1,'separate category and guidance');
check(str_contains($standard,'Im SKR42 heißt es „Echte Mitgliedsbeiträge“')&&!str_contains($standard,'Im Verein heißt es'),'standard reference only');
$english=$lookup('42000','en');
check(str_contains($english,'Your club calls it “Hallenfest &lt;West&gt; &amp; Ost”.')&&str_contains($english,'Its SKR42 name is “Erlöse”'),'translate labels and keep names literal');
echo "$count tax account year view checks passed\n";
