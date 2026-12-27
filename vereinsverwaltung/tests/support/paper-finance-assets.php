<?php declare(strict_types=1);
use Kulturhus\Verein\{Settings,SettingsSchema,BoardSignature,Finance,Registry,ContributionInvoices,OutgoingInvoices,Documents,DocumentPreview,Permissions};

// Real trusted invoice consumers must not turn a historical private signature into a logo.
(static function(PDO $db,callable $check):void{
$db->exec("INSERT INTO clubs VALUES('own-paper-finance','Own paper invoice association');INSERT INTO actors(id,club_id,role,is_superuser)VALUES('own-paper-office','own-paper-finance','members',1),('own-paper-treasurer','own-paper-finance','treasurer',0)");
$s=new Settings($db,'own-paper-office');$f=new Finance($db,'own-paper-treasurer');$r=new Registry($db,'own-paper-office');$docs=new Documents($db,'own-paper-treasurer');$key=static fn()=>bin2hex(random_bytes(16));
$s->save('club',array_replace(SettingsSchema::defaults('club'),['name'=>'Own legal invoice issuer','street'=>'Own legal street 1','postcode'=>'23456','city'=>'Own legal town']),0);
$account=$f->createAccount('Own invoice bank','offline','0','2026-01-01');$s->save('bank',array_replace(SettingsSchema::defaults('bank'),['account_id'=>$account,'holder'=>'Own legal invoice issuer','iban'=>'DE89370400440532013000']),0);
$im=imagecreatetruecolor(60,24);imagefill($im,0,0,imagecolorallocate($im,255,255,255));imageline($im,4,18,52,5,imagecolorallocate($im,20,40,90));ob_start();imagepng($im);$png=(string)ob_get_clean();unset($im);
$paper=array_replace(SettingsSchema::defaults('paper'),['sender_source'=>'custom','sender_name'=>'Own separate letter sender','sender_street'=>'Own separate street 2','sender_city'=>'34567 Own separate town']);$s->save('paper',$paper,0,['logo'=>$png]);
$board=new BoardSignature($db,'own-paper-office');$board->save($png,1,true);$signature=$board->asset();$paper=$s->section('paper');$normalLogo=$s->asset($paper['data']['logo']);
$person=$r->saveContact(null,0,'person','Own invoice recipient','own-recipient@example.invalid','Own street 3, 34567 Own recipient town');
$entryInput=['kind'=>'contribution','description'=>'Own earlier issued contribution','amount'=>'17.00','category'=>'membership','document_date'=>'2026-10-21','due_date'=>'2026-11-21','notes'=>json_encode(['payer'=>$person,'year'=>2026],JSON_THROW_ON_ERROR)];
$issuer=new ContributionInvoices($db,'own-paper-treasurer');$oldEntry=$f->createEntry($entryInput,$key());$oldIssued=$issuer->issue($oldEntry);$oldFile=$docs->file($oldIssued['document_id']);$oldSnapshot=json_decode($oldFile['snapshot'],true,512,JSON_THROW_ON_ERROR);
$outgoing=new OutgoingInvoices($db,'own-paper-treasurer');$id=$outgoing->save('',0,['domestic_confirmed'=>'1','seller_contact'=>'Own invoice office','buyer_name'=>'Own recipient','buyer_street'=>'Own street','buyer_postcode'=>'23456','buyer_city'=>'Own town','buyer_email'=>'buyer@example.invalid','buyer_reference'=>'OWN-1','description'=>'Own actual invoice draft','note'=>'Own note','vat_reason'=>'Own tax-free case','document_date'=>'2026-10-21','delivery_date'=>'2026-10-21','due_date'=>'2026-11-21','category'=>'general','contact_id'=>'','payment_account'=>$account,'positions'=>[['description'=>'Own invoice position','quantity'=>'1','unit'=>'C62','unit_gross'=>'17','tax_rate'=>'0','sphere'=>'3','account'=>'40000']]],$key());
$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$before=ownOriginalDatabaseHash($db,$tables);$normal=$outgoing->preview($id);$normalPdf=DocumentPreview::pdf($normal);$normalReadOnly=ownOriginalDatabaseHash($db,$tables)===$before;
$letter=DocumentPreview::letter($s,['recipient'=>'Own literal recipient','subject'=>'Own sender policy','body'=>'Own actual letter','date'=>'2026-10-21']);
$malformed=$paper['data'];$malformed['logo']=$signature['id'];$q=$db->prepare("UPDATE club_settings SET payload=? WHERE club_id='own-paper-finance' AND section='paper'");$q->execute([json_encode($malformed,JSON_THROW_ON_ERROR)]);
$before=ownOriginalDatabaseHash($db,$tables);$outgoingPrivate=false;$outgoingCode=0;try{$doc=$outgoing->preview($id);$outgoingPrivate=base64_decode($doc['assets']['logo']['base64']??'',true)===$signature['bytes']&&str_starts_with(DocumentPreview::pdf($doc),'%PDF-');}catch(DomainException$e){$outgoingCode=$e->getCode();}$outgoingReadOnly=ownOriginalDatabaseHash($db,$tables)===$before;
$nextEntry=$f->createEntry(array_replace($entryInput,['description'=>'Own next contribution']),$key());$before=ownOriginalDatabaseHash($db,$tables);$contributionPrivate=false;$contributionCode=0;try{$new=$issuer->issue($nextEntry);$newSnapshot=json_decode($docs->file($new['document_id'])['snapshot'],true,512,JSON_THROW_ON_ERROR);$contributionPrivate=base64_decode($newSnapshot['assets']['logo']['base64']??'',true)===$signature['bytes'];}catch(DomainException$e){$contributionCode=$e->getCode();}$contributionReadOnly=ownOriginalDatabaseHash($db,$tables)===$before;
$before=ownOriginalDatabaseHash($db,$tables);$oldPreserved=$issuer->issue($oldEntry)===$oldIssued&&$docs->file($oldIssued['document_id'])===$oldFile&&ownOriginalDatabaseHash($db,$tables)===$before;

$check(!Permissions::actor($db,'own-paper-treasurer')['settings_access']&&$normalReadOnly&&str_starts_with($normalPdf,'%PDF-')&&base64_decode($normal['assets']['logo']['base64'],true)===$normalLogo['bytes'],'actual finance-only invoice preview retains its legitimate logo without borrowing general settings rights or writing any business row');
$check($normal['paper']['sender_name']==='Own legal invoice issuer'&&$oldSnapshot['paper']['sender_name']==='Own legal invoice issuer'&&$letter['paper']['sender_name']==='Own separate letter sender','both actual invoice kinds retain the legal association issuer while the deliberate custom sender remains available to regular letters');
$check(!$outgoingPrivate&&$outgoingCode===403&&$outgoingReadOnly,'actual finance-only outgoing preview refuses current private signature pixels from a genuine malformed old logo reference without changing any business row');
$check(!$contributionPrivate&&$contributionCode===403&&$contributionReadOnly,'actual finance-only contribution issuance refuses current private signature pixels and rolls back every document notification and business row');
$check($oldPreserved,'already issued actual contribution returns its exact earlier original file and all business rows despite a later malformed current logo');
$board->save($png,2,true);$current=$s->section('paper');
// Keep both full database comparisons outside the lock response timer.
$refuse=static function(callable $read,int $code,?float &$elapsedMs=null)use($db,$tables):bool{
    $before=ownOriginalDatabaseHash($db,$tables);
    $rejected=false;
    $started=hrtime(true);
    try{$read();}catch(DomainException $failure){$rejected=$failure->getCode()===$code;}
    $elapsedMs=(hrtime(true)-$started)/1e6;
    return $rejected&&ownOriginalDatabaseHash($db,$tables)===$before;
};
$check($current['data']['signature']!==$signature['id']&&$current['data']['logo']===$signature['id']&&$refuse(fn()=>$outgoing->preview($id),403),'actual outgoing finance reader also refuses a genuine historical signature reference after the board has replaced its current signature');
$check($refuse(fn()=>$issuer->issue($nextEntry),403),'actual contribution finance reader also refuses historical private signature pixels with every complete row unchanged');
$before=ownOriginalDatabaseHash($db,$tables);$check($issuer->issue($oldEntry)===$oldIssued&&$docs->file($oldIssued['document_id'])===$oldFile&&ownOriginalDatabaseHash($db,$tables)===$before,'replacement of the current private signature preserves the complete already issued legal invoice and its original byte stream');
$repaired=$current['data'];$repaired['logo']=$paper['data']['logo'];$q->execute([json_encode($repaired,JSON_THROW_ON_ERROR)]);
$damage=$db->prepare("UPDATE settings_assets SET bytes=? WHERE club_id='own-paper-finance' AND id=?");$damage->execute(['Own deliberately damaged source bytes',$paper['data']['logo']]);
$check($refuse(fn()=>$outgoing->preview($id),503),'actual outgoing preview rejects bytes that differ from the selected legitimate logo checksum without silently replacing the source or writing any row');
$check($refuse(fn()=>$issuer->issue($nextEntry),503),'actual contribution issuance rejects damaged legitimate logo bytes before storing any invoice document history or notification');
$damage->execute([$normalLogo['bytes'],$paper['data']['logo']]);$before=ownOriginalDatabaseHash($db,$tables);$again=$outgoing->preview($id);$check($again['paper']['sender_name']==='Own legal invoice issuer'&&base64_decode($again['assets']['logo']['base64'],true)===$normalLogo['bytes']&&ownOriginalDatabaseHash($db,$tables)===$before,'return of the exact legitimate logo restores the same finance-only read without general rights or any invented replacement file');
$new=$issuer->issue($nextEntry);$newFile=$docs->file($new['document_id']);$newSnapshot=json_decode($newFile['snapshot'],true,512,JSON_THROW_ON_ERROR);
$check($new['state']==='issued'&&$newSnapshot['paper']['sender_name']==='Own legal invoice issuer'&&base64_decode($newSnapshot['assets']['logo']['base64'],true)===$normalLogo['bytes']&&!isset($newSnapshot['assets']['signature'])&&$docs->file($oldIssued['document_id'])===$oldFile,'actual finance-only contribution issuance resumes with its genuine logo legal issuer and no private signature asset while preserving the earlier complete issued file');
$busyEntry=$f->createEntry(array_replace($entryInput,['description'=>'Own locked-logo contribution']),$key());$busyBefore=ownOriginalDatabaseHash($db,$tables);
$cfg=\Kulturhus\Native\TestSupport::config();$busyDb=new PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'].';dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$busyDb->beginTransaction();$busyDb->prepare('SELECT id FROM settings_assets WHERE club_id=? AND id=? FOR UPDATE')->execute(['own-paper-finance',$paper['data']['logo']]);
try{
 $db->beginTransaction();$busy=$refuse(fn()=>$outgoing->preview($id),503,$previewMs);$caller=$db->inTransaction();$db->rollBack();
 $check($busy&&$caller&&$previewMs<2000&&ownOriginalDatabaseHash($db,$tables)===$busyBefore,'actual independent logo row lock refuses an outgoing preview promptly with a retryable domain result and preserves its existing caller transaction and every complete row');
 $busy=$refuse(fn()=>$issuer->issue($busyEntry),503,$issueMs);
 echo json_encode(['locked_logo_ms'=>['preview'=>$previewMs,'issue'=>$issueMs]]).PHP_EOL;
 $check($busy&&!$db->inTransaction()&&$issueMs<2000&&ownOriginalDatabaseHash($db,$tables)===$busyBefore,'actual independent logo row lock refuses contribution issuance promptly and rolls back its entire invoice transaction without a document or notification');
}finally{if($db->inTransaction())$db->rollBack();$busyDb->rollBack();}
})($db,$check);
