<?php declare(strict_types=1);
namespace Kulturhus\Verein {
 function file_get_contents(string $path):string|false{
  $raw=\file_get_contents($path);
  return !empty($GLOBALS['changed_file'])&&str_contains($path,$GLOBALS['changed_file'])?$raw.' ':$raw;
 }
}
namespace {
 require __DIR__.'/../src/Finance/Tax/TaxCatalog.php';
 use Kulturhus\Verein\{TaxCatalog,DatevComparisonCatalog};
 $rows=TaxCatalog::accounts(2025);if(!$rows['41850']['blocked'])throw new RuntimeException('Original comparison guard missing');
 foreach(TaxCatalog::YEARS as $year){
  $all=TaxCatalog::accounts($year);
  $selected=TaxCatalog::selectedAccounts($year,array_keys($all));
  if($selected!==$all)throw new RuntimeException('Indexed catalogue differs from the original edition');
 }
 foreach(['comparison-only-2025-r82.json','skr42-2025.json','skr42-2026.json'] as $file){
  $year=str_contains($file,'2026')?2026:2025;
  $GLOBALS['changed_file']=$file;
  $checks=[fn()=>TaxCatalog::selectedAccounts($year,['41850','01350'])];
  if($year===2025)$checks[]=fn()=>TaxCatalog::accounts(2025);
  foreach($checks as $read){
   try{$read();throw new RuntimeException('Warmed PHP cache hid a changed original proof');}
   catch(DomainException){}
  }
  unset($GLOBALS['changed_file']);
 }
 if(!TaxCatalog::accounts(2025)['41850']['blocked']||TaxCatalog::hasYear(2024))throw new RuntimeException('Catalogue fallback or blocked meaning changed');
 echo "Original comparison classification remains source-bound after PHP cache warmup; no database writes.\n";
}
