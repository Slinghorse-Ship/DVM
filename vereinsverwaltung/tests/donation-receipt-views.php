<?php
require __DIR__.'/donation-receipts.php';
require __DIR__.'/../src/Web/View.php';
set_error_handler(static function(int $severity,string $message,string $file,int $line):never{throw new ErrorException($message,0,$severity,$file,$line);});
$_SESSION=['actor'=>'writer','csrf'=>str_repeat('a',64)];$_POST=[];
$_GET=['kind'=>'money','source_id'=>$entry];$canFinance=true;
ob_start();require __DIR__.'/../views/Finance/Donations/donation-forms.php';$html=ob_get_clean();
check(!str_contains($html,'value="donation-issue"')&&str_contains($html,'value="donation-cancel"'),'already certified source offers cancellation instead of duplicate issuance');
check(str_contains($html,'Bereits bescheinigt.')&&str_contains($html,'Unterschrift noch offen · Ablage dokumentieren'),'writer sees the existing receipt and the outstanding signature action');
foreach([$issued,$replacement]as$documentId){
    check(str_contains($html,e(url(['view'=>'documents','doc'=>$documentId]))),'original and replacement remain linked to their own documents');
}
$_SESSION['actor']='reader';$finance=new \Kulturhus\Verein\Finance($db,'reader');
ob_start();require __DIR__.'/../views/Finance/Donations/donation-forms.php';$html=ob_get_clean();
check(!str_contains($html,'value="donation-issue"')&&!str_contains($html,'value="donation-cancel"'),'reader sees neither mutation action');
check(str_contains($html,'Unterschrift noch offen')&&!str_contains($html,'Ablage dokumentieren')&&str_contains($html,'Storniert'),'reader sees unsigned and cancelled statuses without a filing action');
check(str_contains($html,e(url(['view'=>'finance','tab'=>'receipts','entry'=>$entry])))&&str_contains($html,'Zurück zum Beleg'),'linked money form returns to its source receipt');
$_GET=['kind'=>'goods'];
ob_start();require __DIR__.'/../views/Finance/Donations/donation-forms.php';$html=ob_get_clean();
check(str_contains($html,e(url(['view'=>'donations','tab'=>'goods'])))&&str_contains($html,'Für eine nummerierte Bescheinigung'),'unlinked goods form retains donation type and explains issuance entry point');
$return=[\Kulturhus\Verein\Web\DonationFormState::class,'afterCancellation'];
$money=['view'=>'settings','tab'=>'donation-forms','kind'=>'money','source_id'=>$entry];
$part=$money+['payment_id'=>'payment-2'];
check($return('money',$entry,$part+['action'=>'donation-cancel','reason'=>'private','document_file'=>'extra'])===$part,'cancel returns only the selected payment and entry without replay or download fields');
check($return('money',$entry,$money)===$money,'whole donation stays unfiltered after cancellation');
check($return('money',$entry,['source_id'=>'different']+$part)===$money,'never carry a payment across donation entries');
check($return('money',$entry,['payment_id'=>['invalid']]+$money)===$money,'reject non-scalar payment navigation');
$goods=array_replace($money,['kind'=>'goods']);
check($return('goods',$entry,$goods+['payment_id'=>'unrelated'])===$goods,'goods return has no payment filter');
echo "13 receipt view checks passed\n";
