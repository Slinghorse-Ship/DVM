<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require dirname(__DIR__).'/src/Web/View.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry,Integration\ManagerBridge,Language\Catalog};
use Kulturhus\Verein\{Finance,Documents,Settings,SettingsSchema,DonationForms,DonationReceipts,Registry,DonationCollections,DonationWaivers};
use Kulturhus\Verein\Web\DonationCollectionState;
$db=TestSupport::db();SchemaRegistry::install($db);$n=0;$key=static fn()=>bin2hex(random_bytes(16));$check=static function(bool$ok,string$label)use(&$n):void{if(!$ok)throw new RuntimeException($label);++$n;echo 'PASS '.$label."\n";};
$db->exec("INSERT INTO clubs VALUES('own-list-club','Own donation forms'),('donation-form-foreign','Foreign');INSERT INTO actors(id,club_id,role,is_superuser)VALUES('own-list-admin','own-list-club','member',1),('own-list-reader','own-list-club','member',0),('own-outgoing-electronic-finance','own-list-club','member',0),('own-list-foreign','donation-form-foreign','member',1);INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,inventory_access,documents_access,settings_access,version)VALUES('own-list-club','donation-form-reader','Reader','','none','read','none','none',0,1),('own-list-club','donation-form-finance','Finance only','','none','write','none','none',0,1);INSERT INTO settings_role_assignments VALUES('own-list-reader','own-list-club','donation-form-reader',1),('own-outgoing-electronic-finance','own-list-club','donation-form-finance',1)");
$finance=new Finance($db,'own-list-admin');$forms=new DonationForms($db,'own-list-admin');$receipts=new DonationReceipts($db,'own-list-admin');$documents=new Documents($db,'own-list-admin');$account=$finance->createAccount('0','offline','0','2025-01-01');$settings=new Settings($db,'own-list-admin');$settings->save('club',array_replace(SettingsSchema::defaults('club'),['name'=>'Fiktiver Musterverein','street'=>'Musterweg 1','postcode'=>'12345','city'=>'Musterstadt']),0);
$pdf=static function(string $marker):string{$objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>'];foreach([1,2]as$page){$stream="BT /F1 24 Tf 72 720 Td (Owned original $marker page $page) Tj ET";$objects[]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 7 0 R >> >> /Contents '.($page===1?'4':'6').' 0 R >>';$objects[]='<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";}$objects[]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';$bytes="%PDF-1.4\n";$offsets=[0];foreach($objects as$i=>$object){$offsets[]=strlen($bytes);$bytes.=($i+1)." 0 obj\n".$object."\nendobj\n";}$xref=strlen($bytes);$bytes.="xref\n0 8\n0000000000 65535 f \n";foreach(array_slice($offsets,1)as$offset)$bytes.=sprintf("%010d 00000 n \n",$offset);return$bytes."trailer\n<< /Size 8 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";};
$notice=$documents->upload('own-tax-notice.pdf',$pdf('synthetic tax notice'),['title'=>'Own synthetic tax notice','kind'=>'other','scope'=>'finance','document_date'=>'2025-02-01','links'=>[]],$key());
$settings->save('tax',array_replace(SettingsSchema::defaults('tax'),['office'=>'Musterstadt','number'=>'00/000/00000','purpose'=>'Förderung von Kunst und Kultur','notice_type'=>'exemption','exemption_date'=>'2025-02-01','assessment'=>'2022 bis 2024','membership_deductible'=>'no','notice_document_id'=>$notice,'receipt_signatory'=>'Own synthetic authority','receipt_authority_reviewed'=>true]),0);
$registry=new Registry($db,'own-list-admin');$collections=new DonationCollections($db,'own-list-admin');$waivers=new DonationWaivers($db,'own-list-admin');
$unrelated=$registry->saveContact(null,0,'person','Unrelated private member','private@example.invalid',"Private road 2\n12345 Private city");
$make=static function(string$tag,bool$waiverOnly=false)use($registry,$finance,$account,$key,$collections,$waivers,$documents,$pdf):array{
    $contact=$registry->saveContact(null,0,'person','Sammelbestätigung und Aufwandsverzicht',$tag.'@example.invalid',"Own donor road 1\n12345 Own city");$payments=[];
    // Separate actual payments so the duplicate bank movement guard stays active.
    static $day=1;
    $booked=sprintf('-09-%02d',++$day);
    foreach([2025,2026]as$year){$entry=$finance->createEntry(['kind'=>'donation','description'=>'0','counterparty'=>'Own donor','amount'=>'50','category'=>'donations','document_date'=>$year.'-09-01','due_date'=>$year.'-09-01'],$key());$finance->assignDonationContact('entry',$entry,1,$contact);$finance->recordPayment($entry,2,$account,$year.$booked);$payments[$year]=$finance->allocations($entry)[0]['id'];}
    $claim=$documents->upload('own-claim.pdf',$pdf('entitlement '.$tag),['title'=>'0','kind'=>'other','scope'=>'finance','document_date'=>'2026-08-01','links'=>[]],$key());$declaration=$documents->upload('own-waiver.pdf',$pdf('waiver '.$tag),['title'=>'Own complete waiver evidence','kind'=>'other','scope'=>'finance','document_date'=>'2026-08-04','links'=>[]],$key());
    $waiverInput=['contact_id'=>$contact,'amount'=>'25','agreed_on'=>'2026-08-01','incurred_on'=>'2026-08-02','due_on'=>'2026-08-03','waived_on'=>'2026-08-04','regular'=>'0','claim_document_id'=>$claim,'waiver_document_id'=>$declaration,'description'=>' Own full entitlement and actual expense 0 ','unconditional'=>'1','payable_when_granted'=>'1','payable_when_waived'=>'1','reviewed'=>'1'];$waiver=$waivers->save($waiverInput,$key());
    $data=['contact_id'=>$contact,'from'=>'2026-01-01','to'=>'2026-12-31','payment_ids'=>$waiverOnly?[]:[$payments[2026]],'waiver_ids'=>[$waiver],'reviewed'=>'1'];$data['to']=min(date('Y-m-d'),$data['to']);
    $newClaim=$documents->upload('own-unused-claim.pdf',$pdf('new entitlement '.$tag),['title'=>'Own unused entitlement','kind'=>'other','scope'=>'finance','document_date'=>'2026-08-01','links'=>[]],$key());$newDeclaration=$documents->upload('own-unused-waiver.pdf',$pdf('new waiver '.$tag),['title'=>'Own unused declaration','kind'=>'other','scope'=>'finance','document_date'=>'2026-08-04','links'=>[]],$key());$newWaiverInput=array_replace($waiverInput,['claim_document_id'=>$newClaim,'waiver_document_id'=>$newDeclaration]);
    return ['contact'=>$contact,'payments'=>$payments,'waiver'=>$waiver,'waiver_input'=>$waiverInput,'new_waiver_input'=>$newWaiverInput,'data'=>$data,'query'=>['view'=>'finance','tab'=>'donation-collections','contact'=>$contact,'year'=>'2026']];
};
$cases=['fresh'=>$make('fresh'),'create-front-js-en'=>$make('front-create'),'create-direct-nojs-de'=>$make('direct-create',true),'issued'=>$make('issued')];
$preview=$collections->build($cases['issued']['data']);$issued=$collections->issue($cases['issued']['data'],$key(),hash('sha256',json_encode($preview,JSON_THROW_ON_ERROR)));$cases['issued']['document']=$issued;$cases['issued']['original']=$documents->file($issued,1);
// A single page must resolve linked payers without reading each financial entry separately.
$selects=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$issuedContact=$cases['issued']['contact'];
$start=$selects();
$page=$collections->overview($issuedContact,2026);
$baseQueries=$selects()-$start;
$check($page['error']===''&&count($page['choices']['payments'])===1&&$page['choices']['payments'][0]['receipt_id']!==null,'one claimed payment for the selected year and donor');
$check($page['choices']===$collections->choices($issuedContact,2026)&&$page['donors']===$collections->donors(),'same choices and donors via standalone services');
$foreign=(new DonationCollections($db,'own-list-foreign'))->overview($issuedContact,2026);
$check($foreign['error']!==''&&!$foreign['donors']&&!$foreign['choices']['payments'],'other club cannot see a linked donor or their payments');
$db->beginTransaction();
try{
    $recipient=$cases['fresh']['contact'];
    $payment=$cases['fresh']['payments'][2025];
    $entryId=$db->query("SELECT entry_id FROM finance_allocations WHERE club_id='own-list-club' AND id='$payment'")->fetchColumn();
    $db->exec("UPDATE finance_entries SET kind='contribution',notes=JSON_OBJECT('payer','$recipient','year',2024,'family',1)
        WHERE club_id='own-list-club' AND id='$entryId'");
    $db->exec("DELETE FROM donation_contacts WHERE club_id='own-list-club' AND source_type='entry' AND source_id='$entryId'");
    $db->exec("INSERT INTO member_dues_people VALUES ('own-list-club','$unrelated',2024,'$entryId'),('own-list-club','$recipient',2024,'$entryId')");
    $page=$collections->overview($recipient,2025);
    $group=$page['annual']['groups'][0];
    $check(count($page['annual']['groups'])===1&&$group['id']===$recipient&&$group['year']===2025&&$group['available']===5000
        &&isset($group['periods']['Familienbeitrag 2024']),'family members share one payment attributed to the actual payer and payment year');
    $check(!$page['choices']['payments']&&!in_array($unrelated,array_column($page['donors'],'id'),true),'covered member stays private and non-deductible dues stay unavailable');
    $db->exec("UPDATE club_settings SET payload=JSON_SET(payload,'$.membership_deductible','yes') WHERE club_id='own-list-club' AND section='tax'");
    $db->exec("INSERT INTO contribution_invoices VALUES ('own-list-club','$entryId','$notice','$issuedContact','',2024,'draft','[]','2025-01-01')");
    $start=$selects();
    $page=$collections->overview($issuedContact,2025);
    $check($selects()-$start<=$baseQueries,'no extra SELECT per payer or family link');
    $check(count($page['annual']['groups'])===1&&$page['annual']['groups'][0]['id']===$issuedContact
        &&$page['annual']['groups'][0]['available']===5000&&in_array($payment,array_column($page['choices']['payments'],'id'),true)
        &&!$collections->choices($recipient,2025)['payments'],'invoice recipient takes precedence and linked dues count once');
    $db->exec("UPDATE contacts SET archived_at='2025-12-01' WHERE club_id='own-list-club' AND id='$issuedContact'");
    $page=$collections->overview($issuedContact,2025);
    $check($page['error']!==''&&!$page['annual']['groups']&&!$page['choices']['payments'],'archived recipient unavailable without fallback to covered member');
    $db->exec("DELETE FROM contribution_invoices WHERE club_id='own-list-club' AND entry_id='$entryId'");
    $db->exec("UPDATE finance_entries SET notes='legacy text' WHERE club_id='own-list-club' AND id='$entryId'");
    $page=$collections->overview($recipient,2025);
    $check(!$page['annual']['groups']&&!$page['choices']['payments'],'legacy notes never supply an implicit payer');
}finally{$db->rollBack();}
$c=$cases['fresh'];$post=['action'=>'donation-collection-preview','request_key'=>$key(),'data'=>array_replace($c['data'],['from'=>'2025-01-01','to'=>'2025-12-31','payment_ids'=>[$c['payments'][2025]],'waiver_ids'=>[],'reviewed'=>''])];
$state=DonationCollectionState::read($post,$c['query']);$check($state['year']==='2025'&&$state['selected']['payment_ids']===[$c['payments'][2025]],'original posted period and selection take priority over a different URL year');
$edited=$post;$edited['collection_year']='2026';$state=DonationCollectionState::read($edited,$c['query']);$check($state['year']==='2026'&&$state['data']['from']==='2025-01-01','explicit original source year survives later edits of the period');
$ids=[$c['payments'][2025],$c['payments'][2025],str_repeat('a',32)];$check(DonationCollectionState::missing($ids,[['id'=>$ids[0]]])===[$ids[0],$ids[2]],'unavailable and duplicate original choices remain separately represented');
foreach([['payment_ids'=>'bad'],['payment_ids'=>[['bad']]],['from'=>['bad']],['other'=>'bad']]as$bad){$input=$post;$input['data']=array_replace($input['data'],$bad);$check(DonationCollectionState::read($input,$c['query'])['invalid_shape'],'invalid original input structure is blocked and retained without normalizing it into a legal choice');}
$access=[];foreach(['own-list-admin','own-outgoing-electronic-finance','own-list-reader','own-list-foreign']as$actor)$access[$actor]=(new ManagerBridge($db,$actor,'native',static fn()=>null))->access();
$render=static function(array$query,string$actor,array$post=[],?array$preview=null)use($db,$access):DOMXPath{
    $_GET=$query;$_POST=$post;$_SESSION=['actor'=>$actor,'csrf'=>'own-collection-csrf'];$nativeAccess=$access[$actor];$collectionService=new DonationCollections($db,$actor);$waiverService=new DonationWaivers($db,$actor);$collectionCanWrite=(new Finance($db,$actor))->canWrite();$collectionPreview=$preview;$collectionError='';
    ob_start();try{require dirname(__DIR__).'/views/Finance/Donations/donation-collections.php';$html=ob_get_contents();}finally{ob_end_clean();}$dom=new DOMDocument();$old=libxml_use_internal_errors(true);try{$dom->loadHTML('<?xml encoding="UTF-8">'.$html);}finally{libxml_clear_errors();libxml_use_internal_errors($old);}return new DOMXPath($dom);
};
$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
foreach(['de','en']as$locale)foreach(['own-list-admin','own-outgoing-electronic-finance','own-list-reader']as$actor){(new Catalog($db,$access[$actor]))->select($locale);$before=ownOriginalDatabaseHash($db,$tables);$xp=$render($c['query'],$actor,$post);
    $check($xp->evaluate('string(//h1)')===($locale==='en'?'Combined donation certificates and expense waivers':'Sammelbestätigung und Aufwandsverzicht'),'fixed collection heading follows personal language');$check($xp->evaluate('string(//select[@name="contact"]/option[@selected])')==='Sammelbestätigung und Aufwandsverzicht','original donor equal to a German heading stays literal');
    $check($xp->evaluate('string(//input[@name="year"]/@value)')==='2025','actual rejected original source year remains visible instead of another URL year');
    if($actor!=='own-list-reader'){$check($xp->evaluate('count(//input[@name="data[payment_ids][]" and @checked and @value="'.$c['payments'][2025].'"])')===1.0&&$xp->evaluate('count(//input[@name="data[payment_ids][]" and @value="'.$c['payments'][2026].'"])')===0.0,'actual source list preserves the whole original selected year without showing a different year');
        $missing=$post;$missing['collection_year']='2026';$xp=$render($c['query'],$actor,$missing);$check($xp->evaluate('count(//*[@data-collection-missing]//input[@checked])')===1.0,'an original choice outside the visible filter remains checked until explicitly removed');
        $wp=['action'=>'donation-waiver-save','data'=>array_replace($c['waiver_input'],['claim_document_id'=>str_repeat('b',32),'description'=>' Whole original draft 0 '])];$xp=$render($c['query'],$actor,$wp);$check($xp->evaluate('string(//select[@name="data[claim_document_id]"]/option[@selected]/@value)')===str_repeat('b',32)&&$xp->evaluate('string(//textarea[@name="data[description]"])')===' Whole original draft 0 ','unavailable original evidence and complete own waiver text remain in a rejected form');
    }else$check($xp->evaluate('count(//*[@data-collection-review])')===0.0&&str_contains($xp->evaluate('string(//*[@data-collection-readonly-original])'),$c['payments'][2025]),'financial reading cannot obtain a new statutory producer');
    if($actor!=='own-list-admin')$check($xp->evaluate('count(//option[contains(text(),"Unrelated private member")])')===0.0,'finance-only source picker never exposes an unrelated private member');$check(ownOriginalDatabaseHash($db,$tables)===$before,'all actual views and unavailable original selections preserve every whole row and schema');
}
$before=ownOriginalDatabaseHash($db,$tables);$reason='Own original 0 '.str_repeat('ä',800);$receiptNumber=json_decode($cases['issued']['original']['snapshot'],true,512,JSON_THROW_ON_ERROR)['receipt_number'];$denied=false;try{$collections->cancel($receiptNumber,$reason);}catch(DomainException){$denied=true;}$xp=$render($cases['issued']['query'],'own-list-admin',['action'=>'donation-collection-cancel','receipt_id'=>$receiptNumber,'reason'=>$reason]);$check($denied&&$xp->evaluate('string(//input[@name="reason"]/@value)')===$reason,'actual refused certificate cancellation retains the whole original reason');
$denied=false;try{$waivers->cancel($c['waiver'],1,$reason);}catch(DomainException){$denied=true;}$xp=$render($c['query'],'own-list-admin',['action'=>'donation-waiver-cancel','id'=>$c['waiver'],'version'=>'1','reason'=>$reason]);$check($denied&&$xp->evaluate('string(//details[@open]//textarea[@name="reason"])')===$reason,'actual refused waiver cancellation retains the whole original reason');$check(ownOriginalDatabaseHash($db,$tables)===$before,'both refused cancellations and complete reason views preserve every whole earlier business row');
$check($documents->file($issued,1)===$cases['issued']['original'],'earlier statutory collective PDF and whole original snapshot remain exact');
if(getenv('DVM_DONATION_COLLECTION_BROWSER')==='1')require __DIR__.'/support/donation-collection-interface-browser-fixture.php';
echo json_encode(['suite'=>'native-donation-collection-interface','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
