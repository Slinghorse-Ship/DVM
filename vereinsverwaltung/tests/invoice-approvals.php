<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';require_once __DIR__.'/../src/Finance/Invoices/InvoiceApprovals.php';require __DIR__.'/../src/Web/View.php';
use Kulturhus\Verein\{Database,Finance,Documents,InvoiceApprovals,AdmissionVotes,Settings,FinanceBundle};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);
if(!Database::tableExists($db,'invoice_approvals'))throw new RuntimeException('MySQL schema missing invoice_approvals');
$db->exec("INSERT INTO clubs VALUES('a','Synthetic A'),('b','Synthetic B');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin','a','members',1),('cash','a','treasurer',0),('writer','a','treasurer',0),('reader','a','member',0),('wrong-office','a','treasurer',0),('foreign','b','members',1)");
$n=0;function check(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS $label\n";}
function denied(callable $run,string $label):void{try{$run();}catch(DomainException){check(true,$label);return;}throw new RuntimeException($label);}
$key=fn()=>bin2hex(random_bytes(16));$settings=new Settings($db,'admin');$role=$settings->saveRole('',0,['name'=>'Read only','finance_access'=>'read','members_access'=>'none']);$settings->assignRole('reader',$role,0);
$board=new AdmissionVotes($db,'admin');$board->grant('cash',0,'Kassenwart',true,true);$board->grant('wrong-office',0,'2. Vorstand',true,true);
$f=new Finance($db,'cash');$docs=new Documents($db,'admin');$a=new InvoiceApprovals($db,'cash');
$bill=['kind'=>'expense','description'=>'Synthetic invoice','amount'=>'42.50','document_date'=>'2026-09-01','due_date'=>'2026-09-10','category'=>'culture'];$entry=$f->createEntry($bill,$key());
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');$doc=$docs->upload('invoice.png',$png,['title'=>'Synthetic invoice','kind'=>'invoice','scope'=>'finance','links'=>['entry:'.$entry]],$key());
$s=$a->state($entry);check($s['status']==='pending'&&$s['can_approve'],'new expense is pending, explicit treasurer may review');
$db->prepare('INSERT INTO invoice_mail_imports(club_id,content_hash,document_id,sender,subject,received_at,imported_at,message_uid,mailbox_key,mailbox_label) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(['a',hash('sha256',$png),$doc,'invoice@example.invalid','Synthetic bill','2026-09-01',gmdate('c'),'100:1','synthetic-box','Fiktives Rechnungspostfach']);
foreach(['100:1'=>"From: invoice@example.invalid\r\nSubject: Synthetic bill\r\n\r\nOriginal explanation",'100:2'=>"From: invoice@example.invalid\r\nSubject: Correction\r\n\r\nAdditional invoice explanation"] as $uid=>$eml){$db->prepare('INSERT INTO invoice_mail_originals VALUES(?,?,?,?,?,?)')->execute(['a','synthetic-box',$uid,hash('sha256',$eml),$eml,gmdate('c')]);$db->prepare('INSERT INTO invoice_mail_original_links VALUES(?,?,?,?)')->execute(['a',$doc,'synthetic-box',$uid]);}
$s=$a->state($entry);foreach(['writer','reader','foreign'] as $actor)denied(fn()=>(new InvoiceApprovals($db,$actor))->approve($entry,$s['hash'],'',$key(),true),'no implicit approval authority for '.$actor);
check((new InvoiceApprovals($db,'admin'))->canApprove(),'superuser may approve invoices');
check((new InvoiceApprovals($db,'wrong-office'))->canApprove(),'confirmed board office may approve invoices');
denied(fn()=>$a->approve($entry,$s['hash'],'',$key(),false),'explicit review required');
check((int)$db->query('SELECT COUNT(*) FROM invoice_approvals')->fetchColumn()===0,'denied attempts leave no approval');
$token=$key();$decision=$a->approve($entry,$s['hash'],'',$token,true);check($a->state($entry)['status']==='approved','approval persists on reread');
check($a->approve($entry,$s['hash'],'',$token,true)===$decision&&count($a->history($entry))===1,'double submit returns same immutable decision');
denied(fn()=>$a->approve($entry,$s['hash'],'',$key(),true),'stale decision marker prevents second simultaneous approval');
$a->assertApproved($entry);check(true,'future bank guard accepts current explicit approval');
denied(fn()=>(new InvoiceApprovals($db,'reader'))->assertApproved($entry),'future bank guard rejects read-only caller');
$im=imagecreatetruecolor(2,2);ob_start();imagepng($im);$png2=ob_get_clean();$docs->newVersion($doc,1,'invoice.png',$png2,'Synthetic correction');check($a->state($entry)['status']==='changed','new file invalidates approval');denied(fn()=>$a->assertApproved($entry),'changed file blocks future bank guard');
denied(fn()=>$a->approve($entry,$s['hash'],(string)$decision,$key(),true),'stale file snapshot cannot be approved');
$_SESSION=['actor'=>'cash','csrf'=>'synthetic'];$_POST=['action'=>'invoice-approve','entry'=>$entry,'snapshot_hash'=>$s['hash'],'decision_id'=>(string)$decision,'request_key'=>'old'];$r=$f->entry($entry);ob_start();require __DIR__.'/../views/Finance/Invoices/invoice-approval.php';$html=ob_get_clean();check(str_contains($html,'name="snapshot_hash" value="'.$s['hash'].'"'),'failed form retains original stale snapshot');$_POST=[];
$s=$a->state($entry);$a->approve($entry,$s['hash'],$s['decision_id'],$key(),true);$s=$a->state($entry);
$row=$docs->document($doc);$docs->update($doc,(int)$row['version'],['title'=>$row['title'],'kind'=>$row['kind'],'document_date'=>$row['document_date'],'folder'=>$row['folder_id'],'scope'=>'finance','state'=>'active','notes'=>'','links'=>[],'reason'=>'Synthetic unlink']);check($a->state($entry)['status']==='changed','unlinking reviewed file invalidates approval');
$out=(new FinanceBundle($db,'admin'))->build([]);$tmp=tempnam(sys_get_temp_dir(),'approval-');file_put_contents($tmp,$out['bytes']);$zip=new ZipArchive();$zip->open($tmp);$manifest=json_decode($zip->getFromName('zuordnung.json'),true);$export=$manifest['entries'][0];check(count($export['approval_history'])===2&&count($export['approval_documents'])===2,'export includes both approvals and removed-link historical versions');
foreach($export['approval_documents'] as $meta)check(hash('sha256',$zip->getFromName($meta['path']))===$meta['expected_sha256'],'export original reviewed bytes match hash v'.$meta['revision']);
$origin=$export['approval_documents'][0]['mail_origin'];check($origin['imports'][0]['mailbox_label']==='Fiktives Rechnungspostfach'&&count($origin['original_messages'])===2,'historical invoice carries primary provenance and both associated original mails');
foreach($origin['original_messages'] as $original)check(hash('sha256',$zip->getFromName($original['path']))===$original['sha256'],'original RFC822 message hash matches '.$original['message_uid']);
$emlPaths=[];for($i=0;$i<$zip->numFiles;$i++)if(str_starts_with($zip->getNameIndex($i),'emails/'))$emlPaths[]=$zip->getNameIndex($i);check(count($emlPaths)===2,'original mails deduplicate across reviewed document versions');
$first=$export['approval_history'][1];check(hash('sha256',$first['snapshot'])===$first['snapshot_hash']&&json_decode($first['office_evidence'],true)['office']==='Kassenwart','export snapshot and immutable office evidence verifiable');$zip->close();unlink($tmp);
$db->prepare('UPDATE finance_entries SET amount_cents=amount_cents+1,version=version+1 WHERE id=?')->execute([$entry]);check($a->state($entry)['status']==='changed','amount and entry version invalidate previous approval');$db->prepare('UPDATE finance_entries SET amount_cents=amount_cents-1,version=version+1 WHERE id=?')->execute([$entry]);
$row=$docs->document($doc);$docs->update($doc,(int)$row['version'],array_replace($row,['folder'=>$row['folder_id'],'links'=>['entry:'.$entry],'reason'=>'Synthetic relink']));$s=$a->state($entry);$a->approve($entry,$s['hash'],$s['decision_id'],$key(),true);$board->grant('cash',1,'Kassenwart',false,true);check($a->state($entry)['status']==='changed','revoked office invalidates current approval');denied(fn()=>$a->assertApproved($entry),'revoked approver blocks future initiation');
$board->grant('cash',2,'Kassenwart',true,true);check($a->state($entry)['status']==='changed','reactivating office does not revive former approval');$s=$a->state($entry);$a->approve($entry,$s['hash'],$s['decision_id'],$key(),true);
$s=$a->state($entry);$withdraw=$a->withdraw($entry,$s['hash'],$s['decision_id'],'Invoice requires clarification',$key());check($a->state($entry)['status']==='withdrawn'&&$a->history($entry)[0]['reason']==='Invoice requires clarification','withdrawal adds durable reason and visible state');
$history=$a->history($entry);$display=$a->displayHistory($entry);
check(array_column($display,'id')===array_column($history,'id'),'display keeps all decisions newest first');
foreach($display as $i=>$row){
 $snapshot=json_decode($history[$i]['snapshot'],true,512,JSON_THROW_ON_ERROR);
 check(!isset($row['snapshot']) && (int)$row['amount_cents']===(int)$snapshot['entry']['amount_cents']
  && (int)$row['document_count']===count($snapshot['documents']) && $row['snapshot_hash']===$history[$i]['snapshot_hash'],
  'compact history matches the immutable export for decision '.$row['id']);
}
foreach(['UPDATE invoice_approvals SET reason=\'changed\'','DELETE FROM invoice_approvals'] as $sql){try{$db->exec($sql);throw new RuntimeException('History mutation allowed');}catch(PDOException){check(true,'direct history modification blocked');}}
$s=$a->state($entry);$a->approve($entry,$s['hash'],$s['decision_id'],$key(),true);$account=$f->createAccount('Synthetic bank','offline','0','2026-01-01');$f->recordPayment($entry,$f->entry($entry)['version'],$account,'2026-09-01');check($a->state($entry)['status']==='paid'&&!$a->state($entry)['can_approve'],'past recorded payment stays paid, no new payment approval offered');denied(fn()=>$a->assertApproved($entry),'already paid cannot pass future payment guard');
$past=$f->createEntry($bill,$key());denied(fn()=>$f->recordPayment($past,1,$account,'2026-09-01'),'duplicate same-day payment stays blocked');$f->recordPayment($past,1,$account,'2026-09-02');check($a->state($past)['status']==='paid'&&$a->history($past)===[],'historical payment recording does not create implicit approval');
$without=$f->createEntry($bill,$key());$s=$a->state($without);check(!$s['can_approve'],'missing original hides approval action');denied(fn()=>$a->approve($without,$s['hash'],'',$key(),true),'missing original also blocks direct submit');
$note=$docs->upload('note.txt','Internal note',['title'=>'Note','kind'=>'other','scope'=>'finance','links'=>['entry:'.$without]],$key());$s=$a->state($without);denied(fn()=>$a->approve($without,$s['hash'],'',$key(),true),'internal text note is not original invoice evidence');
$archived=$docs->upload('scan.png',$png,['title'=>'Scan','kind'=>'invoice','scope'=>'finance','links'=>['entry:'.$without]],$key());$row=$docs->document($archived);$docs->update($archived,1,array_replace($row,['folder'=>$row['folder_id'],'links'=>['entry:'.$without],'state'=>'archived','reason'=>'Synthetic archive']));$s=$a->state($without);denied(fn()=>$a->approve($without,$s['hash'],'',$key(),true),'archived original alone cannot authorize payment');
$db->exec("INSERT INTO actors(id,club_id,role) VALUES('unchecked','a','treasurer');INSERT INTO admission_board VALUES('a','unchecked','Kassenwart',1,1)");check(!(new InvoiceApprovals($db,'unchecked'))->canApprove(),'unconfirmed old office is not approval authority');
$person=(new \Kulturhus\Verein\Registry($db,'admin'))->saveContact(null,0,'person','Synthetic private contact','','');$row=$docs->document($doc);$docs->update($doc,(int)$row['version'],array_replace($row,['folder'=>$row['folder_id'],'links'=>['entry:'.$entry,'contact:'.$person],'reason'=>'Restrict reviewed file']));
$mailExpense=$f->createEntry($bill,$key());$safeAttachment=$docs->upload('safe.png',$png,['title'=>'Finance-visible attachment','kind'=>'invoice','scope'=>'finance','links'=>['entry:'.$mailExpense]],$key());$db->prepare('INSERT INTO invoice_mail_original_links VALUES(?,?,?,?)')->execute(['a',$safeAttachment,'synthetic-box','100:1']);
$mailView=new \Kulturhus\Verein\InvoiceMailView($db,'cash');
check($mailView->withMail([$note,$safeAttachment])===[$safeAttachment=>true],
    'mail panel selects linked originals without mixing in ordinary uploads');
denied(fn()=>$mailView->withMail([$safeAttachment,$doc]),'batch mail lookup checks every attachment before returning identifiers');
denied(fn()=>(new \Kulturhus\Verein\InvoiceMailView($db,'foreign'))->withMail([$safeAttachment]),
    'batch mail lookup refuses attachments from another club');
check($a->currentState($mailExpense)===$a->state($mailExpense),'both review modes include the restricted attachment on the same message');
check(!$a->state($mailExpense)['can_approve'],'related confidential attachment prevents implicit review of entire original email');
$restricted=(new FinanceBundle($db,'cash'))->build([]);check($restricted['historical_missing']>=2,'protected historical files explicitly flagged instead of bypassing rights');
$tmp=tempnam(sys_get_temp_dir(),'approval-');file_put_contents($tmp,$restricted['bytes']);$zip=new ZipArchive();$zip->open($tmp);$manifest=json_decode($zip->getFromName('zuordnung.json'),true);check(count($manifest['unavailable_approval_files'])>=2&&str_contains($zip->getFromName('LIESMICH.txt'),'unvollständig'),'incomplete review package is explicit in manifest and instructions');check($zip->getFromName('VERFAHREN.md')===file_get_contents(__DIR__.'/../resources/invoice-procedure.md'),'procedure description is included verbatim');$safeExport=array_column($manifest['entries'],null,'id')[$mailExpense];$mailRef=$safeExport['documents'][0]['mail_origin']['original_messages'][0];check($mailRef['state']==='unavailable'&&$restricted['mail_missing']===1&&$zip->locateName('emails/'.$mailRef['sha256'].'.eml')===false,'finance-visible attachment does not expose a restricted sibling through original EML');$zip->close();unlink($tmp);
$superEntry=$f->createEntry(array_replace($bill,['description'=>'Superuser invoice']),$key());$superDoc=$docs->upload('superuser-invoice.png',$png,['title'=>'Superuser invoice','kind'=>'invoice','scope'=>'finance','links'=>['entry:'.$superEntry]],$key());$superApproval=new InvoiceApprovals($db,'admin');$superState=$superApproval->state($superEntry);check($superState['can_approve'],'superuser approval form is available');$superApproval->approve($superEntry,$superState['hash'],$superState['decision_id'],$key(),true);check($superApproval->state($superEntry)['status']==='approved','superuser approval persists');
$boardEntry=$f->createEntry(array_replace($bill,['description'=>'Board office invoice']),$key());$boardDoc=$docs->upload('board-invoice.png',$png,['title'=>'Board office invoice','kind'=>'invoice','scope'=>'finance','links'=>['entry:'.$boardEntry]],$key());$boardApproval=new InvoiceApprovals($db,'wrong-office');$boardState=$boardApproval->state($boardEntry);check($boardState['can_approve'],'confirmed board approval form is available');$boardApproval->approve($boardEntry,$boardState['hash'],$boardState['decision_id'],$key(),true);check($boardApproval->state($boardEntry)['status']==='approved','confirmed board approval persists');
$exportStatus=static function()use($db):array{
    $bytes=(new FinanceBundle($db,'admin'))->build([])['bytes'];
    $tmp=tempnam(sys_get_temp_dir(),'approval-');
    try{
        file_put_contents($tmp,$bytes);
        $zip=new ZipArchive();$zip->open($tmp);
        $manifest=json_decode($zip->getFromName('zuordnung.json'),true,512,JSON_THROW_ON_ERROR);
        $zip->close();
        return array_column($manifest['entries'],'approval_status','id');
    }finally{unlink($tmp);}
};
$statuses=$exportStatus();
check($statuses[$entry]==='paid'&&$statuses[$past]==='paid'&&$statuses[$without]==='pending','paid and pending exports match the review with or without a decision');
check($statuses[$superEntry]==='approved'&&$statuses[$boardEntry]==='approved','bundle distinguishes board and superuser approval evidence');
$board->grant('wrong-office',1,'2. Vorstand',false,true);
$statuses=$exportStatus();
check($statuses[$boardEntry]==='changed'&&$statuses[$superEntry]==='approved','revocation is visible on the next export without affecting the other approver');
check(\Kulturhus\Verein\Tests\MySqlFixture::integrity($db)==='ok'&&!\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db),'approval workflow preserves integrity');
echo "$n invoice approval checks passed\n";
