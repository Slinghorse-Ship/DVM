<?php declare(strict_types=1);
if(isset($_GET['donation_overview'])&&input($_GET,'view')==='portal'&&input($_GET,'tab')==='documents'){
 header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
 try{
  require_once __DIR__.'/AnnualDonations.php';
  $year=input($_GET,'donation_overview');
  $bytes=(new \Kulturhus\Verein\AnnualDonations($db,(string)$_SESSION['actor']))->personalPdf($year);
  header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="Spendenuebersicht-'.$year.'.pdf"');
  echo $bytes;
 }catch(DomainException){http_response_code(403);echo 'Persönliche Spendenübersicht nicht verfügbar.';}
 catch(Throwable){http_response_code(503);echo 'Spendenübersicht derzeit nicht verfügbar.';}
 exit;
}
if(isset($_GET['dues_certificate'])&&input($_GET,'view')==='portal'&&input($_GET,'tab')==='documents'){
 header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
 try{
  require_once __DIR__.'/AnnualDuesPortal.php';
  $personalAnnual=(new \Kulturhus\Verein\AnnualDuesPortal($db,(string)$_SESSION['actor']))->file(input($_GET,'dues_payment_year'),input($_GET,'dues_certificate'));
  header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.$personalAnnual['name'].'"');
  echo $personalAnnual['bytes'];
 }catch(DomainException){http_response_code(403);echo 'Persönlicher Jahresnachweis nicht verfügbar.';}
 catch(Throwable){http_response_code(503);echo 'Jahresnachweis derzeit nicht verfügbar.';}
 exit;
}
if(isset($_GET['portal_document'])||isset($_GET['personal_voucher_file'])){
 $personalDownloadMessages=isset($nativeAccess)?(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->messages():[];
 $personalDownloadText=static fn(string $source):string=>\Kulturhus\Verein\Documents\HseInterfaceText::text($source,$personalDownloadMessages);
 header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
 try{
  $personalDownloadService=new \Kulturhus\Verein\PortalDocuments($db,(string)$_SESSION['actor']);
  $personalDownloadAsset=isset($_GET['personal_voucher_file'])?['name'=>'gutscheine.pdf','mime'=>'application/pdf','bytes'=>$personalDownloadService->voucherFile(input($_GET,'personal_voucher_file'),$websiteCalendar??null)]:$personalDownloadService->file(input($_GET,'portal_document'));
  header('Content-Type: '.$personalDownloadAsset['mime']);header('Content-Disposition: attachment; filename="beleg"; filename*=UTF-8\'\''.rawurlencode($personalDownloadAsset['name']));echo $personalDownloadAsset['bytes'];
 }catch(DomainException $failure){http_response_code($failure->getCode()===503?503:403);echo e($personalDownloadText($failure->getCode()===503?$failure->getMessage():'Beleg nicht verfügbar.'));}
 catch(Throwable){http_response_code(500);echo e($personalDownloadText('Persönliche Belege konnten nicht geladen werden.'));}
 exit;
}
