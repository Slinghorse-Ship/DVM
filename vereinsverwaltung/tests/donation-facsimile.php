<?php declare(strict_types=1);
require __DIR__.'/donation-collections.php';
use Kulturhus\Verein\Tests\MySqlFixture;
use Kulturhus\Verein\{BoardSignature,DonationReceipts,DonationSignature,DonationSigning,Settings,Finance,Documents};
$signatureChecks=$checks;
$chair=$registry->saveContact(null,0,'person','Erika Vorstand','','');
$db->prepare("INSERT INTO actors(id,club_id,role,contact_id,is_superuser) VALUES('chair','a','member',?,1)")->execute([$chair]);
$db->exec("INSERT INTO admission_board VALUES('a','chair','1. Vorstand',1,1)");
$db->prepare("INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES('a','manager','admission.board.permission','chair',1,?)")->execute([gmdate('c')]);
$chairSettings=new Settings($db,'chair');
$saveTax=static fn(array $values)=>$chairSettings->save('tax',$values,$chairSettings->section('tax')['version']);
$approved=array_replace($tax,['electronic_receipts'=>true,'receipt_signatory'=>'Erika Vorstand','receipt_notified_on'=>'2025-02-04']);
denied(fn()=>$saveTax($approved),'absent signature never approved');
$draw=imagecreatetruecolor(400,96);imagefill($draw,0,0,0xffffff);
for($x=5;$x<394;$x++)imageline($draw,$x,45+(int)(31*sin($x/18)),$x,48+(int)(31*sin($x/18)),0x233876);
ob_start();imagepng($draw);$png=ob_get_clean();
$asset=new BoardSignature($db,'chair');
$editPaper=static function(string $heading)use($chairSettings):void{
    $paper=$chairSettings->section('paper');
    $chairSettings->save('paper',['header_text'=>$heading]+$paper['data'],$paper['version']);
};
$editPaper('Before the signature');
$asset->save($png,$asset->state()['version'],true);
foreach(['','2025-02-29','2099-12-31'] as $date)denied(fn()=>$saveTax(['receipt_notified_on'=>$date]+$approved),'notification requires an actual past or current date');
denied(fn()=>$saveTax(['receipt_signatory'=>'Other Person']+$approved),'another signatory cannot approve');
denied(fn()=>$settings->save('tax',$approved,$settings->section('tax')['version']),'ordinary finance access cannot authorize the signature');
check(!DonationSignature::enabled(['electronic_receipts'=>true]),'undated legacy option has no effect');
$receiptService=new DonationReceipts($db,'writer');
$money=array_replace($forms->defaults('money',$entries[0],$payments[0]),['waiver'=>'no','receipt_reviewed'=>'1']);
$before=$service->build($input);
$saveTax($approved);
$editPaper('Later letterhead with unchanged signature');
denied(fn()=>$service->issue($input,$key(),hash('sha256',json_encode($before,JSON_THROW_ON_ERROR))),'changed approval requires fresh collection review');
denied(fn()=>$settings->save('tax',['electronic_receipts'=>false]+$approved,$settings->section('tax')['version']),'ordinary finance access cannot revoke the signature');
$newClaim=$docs->upload('claim2.pdf',$pdf,['title'=>'New synthetic entitlement','scope'=>'finance','kind'=>'other','document_date'=>'2026-06-01'],$key());
$newWaiver=$docs->upload('waiver2.pdf',$pdf,['title'=>'New synthetic waiver','scope'=>'finance','kind'=>'other','document_date'=>'2026-08-05'],$key());
$waiverId=$waivers->save(array_replace($w,['claim_document_id'=>$newClaim,'waiver_document_id'=>$newWaiver,'description'=>'Weiterer vorher belegter Anspruch','amount'=>'17,25']),$key());
$waiverInput=['waiver_ids'=>[$waiverId]]+$input;
check($service->build($waiverInput)['signature_mode']==='handwritten','mixed collection cannot automatically sign a waiver');
$waiverInput['payment_ids']=[];
$waiverPreview=$service->build($waiverInput);
$waiverDocId=$service->issue($waiverInput,$key(),hash('sha256',json_encode($waiverPreview,JSON_THROW_ON_ERROR)));
$manual=(new DonationSigning($db,'chair'))->state($waiverDocId);
check(!$manual['automatic']&&$manual['personal']&&$manual['signatory']==='Erika Vorstand','waiver needs personal signature and scan even with active procedure');
$draft=$forms->build($money);
check(!isset($draft['signature_image'])&&!isset($draft['procedure']),'draft unsigned');
// Count executed reads, including the independent locked recheck. Never record the pixels.
final class FacsimileReads extends PDOStatement
{
    public static array $images=[],$origins=[];
    public static ?Closure $beforeStore=null;
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        $ok=parent::execute($params);
        $sql=$this->queryString;
        if(self::$beforeStore&&self::$origins&&str_contains($sql,'FROM document_requests ')){
            $change=self::$beforeStore;
            self::$beforeStore=null;
            $change();
        }
        if(str_contains($sql,'FROM settings_assets')&&str_contains($sql,'bytes'))self::$images[]=$this->rowCount();
        if(str_contains($sql,'FROM settings_revisions')&&str_contains($sql,"section='paper'"))
            self::$origins[]=[$this->rowCount(),str_contains($sql,'FOR SHARE NOWAIT')];
        return $ok;
    }
}
$measureIssue=static function(callable $issue,string $kind)use($db):string{
    $original=$db->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    FacsimileReads::$images=FacsimileReads::$origins=[];
    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[FacsimileReads::class,[]]);
    try{$id=$issue();}finally{$db->setAttribute(PDO::ATTR_STATEMENT_CLASS,$original);}
    check(FacsimileReads::$images===[1,1],$kind.' loads the image once for the PDF and once at commit');
    check(FacsimileReads::$origins===[[1,false],[1,true]],$kind.' reads only the original revision and rechecks under lock');
    return $id;
};
// Revoke the office from a second connection after PDF creation, before the locked rebuild.
$otherConnection=MySqlFixture::existing(MySqlFixture::dsn($db));
$raceKey=$key();
FacsimileReads::$beforeStore=static fn()=>$otherConnection->exec("UPDATE admission_board SET enabled=0 WHERE club_id='a' AND actor_id='chair'");
try{
    denied(fn()=>$measureIssue(fn()=>$receiptService->issue($money,$raceKey),'revoked'),'revoked during issue blocks filing');
    check(FacsimileReads::$beforeStore===null&&!$db->inTransaction()&&
        !$db->query("SELECT 1 FROM donation_receipts WHERE club_id='a' AND request_key='$raceKey'")->fetchColumn(),
        'independent office change observed and no receipt committed');
}finally{
    FacsimileReads::$beforeStore=null;
    $otherConnection->exec("UPDATE admission_board SET enabled=1 WHERE club_id='a' AND actor_id='chair'");
}
$issued=$measureIssue(fn()=>$receiptService->issue($money,$raceKey),'single');
$data=$docs->file($issued);
$signed=json_decode($data['snapshot'],true,32,JSON_THROW_ON_ERROR);
check($signed['signature_mode']==='board_facsimile'&&$signed['procedure']['signer']==='chair'&&$signed['issued_by']==='writer'&&
    $signed['procedure']['notified_on']==='2025-02-04'&&!isset($signed['signature_image']),'authorized automatic signing without exposing raw pixels');
denied(fn()=>(new DonationSigning($db,'chair'))->paper($issued,$signed['receipt_number'],'1','Ordner'),'automatic receipt never needs paper confirmation');
$keep=$data['sha256'];
$receiptService->cancel($signed['receipt_number'],'synthetic');
$preview=$service->build($input);
check($preview['procedure']['notified_on']==='2025-02-04','money collection automatically signed');
$batch=$measureIssue(fn()=>$service->issue($input,$key(),hash('sha256',json_encode($preview,JSON_THROW_ON_ERROR))),'collection');
foreach(['single'=>$issued,'collection'=>$batch] as $kind=>$id){
    $download=$docs->downloadFile($id);
    if(getenv('KULTURHUS_TEST_PDF_OUTPUT')&&getenv('VEREIN_MODE')==='synthetic')file_put_contents(getenv('KULTURHUS_TEST_PDF_OUTPUT').'/'.$kind.'-signed.pdf',$download['bytes']);
    $tmp=tempnam(sys_get_temp_dir(),'receipt-');
    try{
        file_put_contents($tmp,$download['bytes']);
        $read=proc_open(['pdftotext',$tmp,'-'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        $text=preg_replace('/\s+/',' ',stream_get_contents($pipes[1]));
        fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($read)===0&&str_contains($text,'Die maschinelle Erstellung wurde dem Finanzamt am 04.02.2025 angezeigt.')&&
            !str_contains($text,'ENTWURF')&&str_contains($download['bytes'],'/Encrypt')&&str_contains($download['bytes'],'/Image'),$kind.' signed PDF notice, image and write protection');
        if($kind==='collection'){
            foreach(['Gesamtbetrag der Zuwendung','Zeitraum der Sammelbestätigung','Anlage zur Sammelbestätigung','Gesamtsumme','Ob es sich um den Verzicht auf Erstattung von Aufwendungen handelt','haftet für die entgangene Steuer'] as $required)
                check(str_contains($text,$required),'collection includes '.$required);
            check(!str_contains($text,'Förderung Förderung'),'purpose prefix only once in collection');
        }
    }finally{unlink($tmp);}
}
$receiptService->cancel(json_decode($docs->file($batch)['snapshot'],true)['receipt_number'],'synthetic');
$goodsForm=$forms->defaults('goods',$goods)+['receipt_reviewed'=>'1'];
$goodsForm['donor']="Robin Muster\nTestweg 3\n00000 Musterort";
$goodsId=$receiptService->issue($goodsForm,$key());
check(json_decode($docs->file($goodsId)['snapshot'],true)['signature_mode']==='handwritten','goods remain handwritten');
denied(fn()=>$service->build(['digital'=>'1','notified_on'=>'2025-02-04','attest'=>'1']+$input),'forged form flags refused');
$personal=new DonationSigning($db,'chair');
$info=$personal->state($goodsId);
$statuses=$personal->summaries($service->receipts());
check(!$statuses[$manual['receipt']]['ready']&&!isset($statuses[$signed['receipt_number']]),'open waiver listed for upload and cancelled receipts excluded');
check(!$personal->summaries($receiptService->listing('goods',$goods))[$info['receipt']]['ready'],'goods list shows missing signature');
$waiverReceipt=$manual['receipt'];
denied(fn()=>$personal->paper($waiverDocId,$waiverReceipt,'1',' '),'archive requires a real location');
denied(fn()=>$personal->paper($waiverDocId,$waiverReceipt,'0','Ordner 1'),'archive requires independent confirmation');
denied(fn()=>(new DonationSigning($db,'reader'))->paper($waiverDocId,$waiverReceipt,'1','Ordner 1'),'reader cannot confirm filing');
denied(fn()=>(new DonationSigning($db,'foreign'))->paper($waiverDocId,$waiverReceipt,'1','Ordner 1'),'foreign club cannot confirm filing');
$archiveId=$personal->paper($waiverDocId,$waiverReceipt,'1','Spenden 2026, Fach 1');
$archived=$personal->state($waiverDocId);
$summary=$personal->summaries($service->receipts())[$waiverReceipt];
check($summary['paper']&&!$summary['ready']&&$archived['paper']===$archiveId&&$archived['location']==='Spenden 2026, Fach 1'&&!$archived['automatic']&&!$archived['scan'],'paper filing preserves the distinction from a signed PDF');
denied(fn()=>$personal->paper($waiverDocId,$waiverReceipt,'1','Ordner 2'),'duplicate filing blocked');
$receiptService->cancel($waiverReceipt,'Synthetic cancellation');
check($docs->document($archiveId)['state']==='archived','paper record archived with cancelled receipt');
check($info['personal']&&!$info['automatic']&&!$info['scan'],'goods request personal signature and scan');
denied(fn()=>(new DonationSigning($db,'writer'))->approve($goodsId,$info['receipt'],'1'),'finance cannot impersonate board');
denied(fn()=>$personal->approve($goodsId,$info['receipt'],'0'),'explicit personal review required');
denied(fn()=>$personal->approve($goodsId,'stale','1'),'other receipt rejected');
$review=$personal->approve($goodsId,$info['receipt'],'1');
check($personal->state($goodsId)['review']===$review&&!$personal->state($goodsId)['scan'],'personal confirmation never replaces original scan');
denied(fn()=>$personal->approve($goodsId,$info['receipt'],'1'),'online confirmation cannot be repeated');
denied(fn()=>\Kulturhus\Verein\DocumentPreview::checkDonationScan($docs->downloadFile($goodsId)['bytes'],$docs->file($goodsId)['bytes']),'unsigned template download rejected as scan');
check(!$docs->canEdit($review),'personal approval cannot be edited or unlinked');
$receiptService->cancel($info['receipt'],'Synthetic cancellation after personal review');
check($docs->document($review)['state']==='archived'&&$personal->state($goodsId)===null,'cancellation archives the linked personal approval');
$db->exec("UPDATE admission_board SET enabled=0 WHERE actor_id='chair'");
denied(fn()=>$receiptService->issue($money,$key()),'revoked office blocks issue');
$db->exec("UPDATE admission_board SET enabled=1 WHERE actor_id='chair'");
$asset->save($png,$asset->state()['version'],true);
denied(fn()=>$receiptService->issue($money,$key()),'new signature even with identical bytes needs new release');
denied(fn()=>(new DonationSignature($db,'writer'))->render($signed),'standalone PDF cannot reuse an obsolete approval');
$saveTax(['electronic_receipts'=>false]+$approved);
check($receiptService->build($money)['signature_mode']==='handwritten'&&$docs->file($issued)['sha256']===$keep,'deactivation preserves historical originals');
echo ($checks-$signatureChecks)." facsimile checks passed\n";
