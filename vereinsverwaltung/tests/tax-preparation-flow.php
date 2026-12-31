<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\{Database,Finance,Documents,TaxPreparation,TaxPreparationFlow};
$n=0;function check(bool $v,string $why):void{global $n;if(!$v)throw new RuntimeException($why);$n++;echo "PASS $why\n";}
function denied(callable $f,string $why):void{try{$f();}catch(DomainException){check(true,$why);return;}throw new RuntimeException($why);}
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);$db->exec("INSERT INTO clubs VALUES('a','Synthetic A'),('b','Synthetic B');INSERT INTO actors(id,club_id,role) VALUES('finance','a','treasurer'),('member','a','member'),('other','b','treasurer')");
$service=new TaxPreparation($db,'finance');$docs=new Documents($db,'finance');$finance=new Finance($db,'finance');$key=fn()=>bin2hex(random_bytes(16));
$account=$finance->createAccount('Synthetic bank','offline','0','2025-01-01');
function input(array $a,string $k,string $default=''):string{return is_string($a[$k]??null)?$a[$k]:$default;}
function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function hidden(string $k,mixed $v):string{return '<input type="hidden" name="'.e($k).'" value="'.e($v).'">';}
function csrf():string{return hidden('csrf','synthetic');}
function url(array $a):string{return '?'.http_build_query($a);}
$workpapers=static function(array $query)use($db):string{
    $_SERVER['REQUEST_METHOD']='GET';$_SESSION=['actor'=>'finance'];$_POST=[];
    $_GET=['view'=>'finance','tab'=>'tax','tax_workpapers'=>'1']+$query;
    ob_start();require __DIR__.'/../views/Finance/Tax/tax-preparation.php';return ob_get_clean();
};
$berlinYear=(int)(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y');
$defaultForm=$workpapers([]);
foreach(['from_year','to_year'] as $field){
    check(str_contains($defaultForm,'name="'.$field.'" type="number" min="2000" max="'.$berlinYear.'" value="'.($berlinYear-1).'"'),'workpapers default to the last completed Berlin year and allow the current year '.$field);
}
foreach(['2024','2000',(string)$berlinYear,null,'1999',(string)($berlinYear+1),'2024x',['2024']] as $year){
    $page=$workpapers(['tax_year'=>$year,'year'=>'2021','action'=>'discard','q'=>'discard']);
    $valid=in_array($year,['2024','2000',(string)$berlinYear],true);
    $suffix=$valid?'&amp;tax_year='.$year:'';
    check(str_contains($page,'href="?view=finance&amp;tab=tax'.$suffix.'">Jahresabschluss &amp; Steuern</a>'),'workpapers return only a valid closing year '.json_encode($year));
}
$input=['from_year'=>'2025','to_year'=>'2025','activity_report'=>'Synthetic activity','tax_year_notes'=>['2025'=>['record_completeness_note'=>'Synthetic original note']]];
$session=[];$preview=TaxPreparationFlow::preview($service,'finance',$input,$session);$token=$preview['token'];$save=$input+['tax_preview_token'=>$token];
check(count($session['tax_previews'])===1&&strlen(serialize($session))<2000,'session contains small receipts only');check(!str_contains(serialize($session),'Synthetic original note')&&!str_contains(serialize($session),'Synthetic activity'),'no report text or document bytes in session');
denied(function()use($service,$save,&$session){TaxPreparationFlow::save($service,'other',$save,$session);},'token bound to actor');
$expired=$session;$expired['tax_previews'][$token]['expires']=time()-1;denied(function()use($service,$save,&$expired){TaxPreparationFlow::save($service,'finance',$save,$expired);},'expired preview refused');
$changed=$save;$changed['activity_report']='Edited after preview';denied(function()use($service,$changed,&$session){TaxPreparationFlow::save($service,'finance',$changed,$session);},'changed form rejected');
$bad=$session;$bad['tax_previews'][$token]['hash']=str_repeat('0',64);denied(function()use($service,$save,&$bad){TaxPreparationFlow::save($service,'finance',$save,$bad);},'changed expected preview hash refused');check(count($docs->listing())===0,'failed preview saves create no documents');
for($i=0;$i<4;$i++)TaxPreparationFlow::preview($service,'finance',$input,$session);check(count($session['tax_previews'])===3&&!isset($session['tax_previews'][$token]),'at most three previews retained');
$preview=TaxPreparationFlow::preview($service,'finance',$input,$session);$save=$input+['tax_preview_token'=>$preview['token']];
$finance->createTransaction(['account'=>$account,'booked_on'=>'2025-05-01','direction'=>'income','amount'=>'10','description'=>'Synthetic later payment'],$key());
denied(function()use($service,$save,&$session){TaxPreparationFlow::save($service,'finance',$save,$session);},'database change after preview blocks save');check(count($docs->listing())===0,'database mismatch stores no document');
$pdf='%PDF-1.4'.str_repeat(' synthetic attachment',10000);$attachment=$docs->upload('synthetic.pdf',$pdf,['title'=>'Synthetic attachment','kind'=>'receipt','scope'=>'finance'],$key());$selected=$input+['tax_documents'=>[$attachment]];
$preview=TaxPreparationFlow::preview($service,'finance',$selected,$session);check(strlen(serialize($session))<4000,'large PDF remains outside session');$save=$selected+['tax_preview_token'=>$preview['token']];
$db->prepare('INSERT INTO document_files SELECT club_id,document_id,2,name,mime,bytes,sha256,created_at,created_by,snapshot FROM document_files WHERE document_id=? AND revision=1')->execute([$attachment]);$db->prepare('UPDATE documents SET version=version+1 WHERE id=?')->execute([$attachment]);
denied(function()use($service,$save,&$session){TaxPreparationFlow::save($service,'finance',$save,$session);},'attachment revision change refuses stale preview');check(count($docs->listing())===1,'revision mismatch creates no export');
$preview=TaxPreparationFlow::preview($service,'finance',$selected,$session);$save=$selected+['tax_preview_token'=>$preview['token']];$id=TaxPreparationFlow::save($service,'finance',$save,$session);$stored=$service->saved($id);$bytes=$docs->file($id)['bytes'];check($stored['hash']===$preview['hash']&&$stored['snapshot']===$preview['snapshot'],'saved snapshot exactly matches preview');
$finance->createTransaction(['account'=>$account,'booked_on'=>'2025-05-02','direction'=>'income','amount'=>'7','description'=>'Synthetic post-save payment'],$key());check(TaxPreparationFlow::save($service,'finance',$save,$session)===$id,'saved POST replay ignores later database changes');check(count($docs->listing())===2&&$docs->file($id)['bytes']===$bytes,'saved replay creates no duplicate and preserves ZIP bytes');
foreach(['tax_saved','tax_resume'] as $route){
    $page=$workpapers([$route=>$id,'tax_year'=>'2024']);
    check(str_contains($page,'href="?view=finance&amp;tab=tax">Jahresabschluss &amp; Steuern</a>'),'no unrelated year propagated for '.$route);
}
$newInput=$selected;$newInput['tax_year_notes']['2025']['record_completeness_note']='Later edited note';TaxPreparationFlow::preview($service,'finance',$newInput,$session);check($service->saved($id)['snapshot']===$stored['snapshot'],'later manual inputs cannot change saved snapshot');
denied(fn()=>(new TaxPreparation($db,'other'))->saved($id),'foreign club cannot read saved snapshot');denied(fn()=>(new TaxPreparation($db,'member'))->saved($id),'non-finance member cannot read snapshot');denied(fn()=>(new TaxPreparation($db,'member'))->build(2025,2025,''),'non-finance member cannot preview');
$other=new TaxPreparation($db,'other');denied(fn()=>$other->build(2025,2025,'',[$attachment]),'foreign attachment cannot enter preparation');
// Compare the paginated tax selection with the original document permission checks.
check($service->recent()===[$docs->document($id)] && $other->recent()===[], 'recent packages preserve metadata and tenant boundaries');
denied(fn()=>(new TaxPreparation($db,'member'))->attachmentsPage(),'no tax attachment list without finance access');
$examples=[];
for($i=0;$i<19;++$i){
    $examples[]=$docs->upload("test-$i.pdf","%PDF-1.4 synthetic $i",[
        'title'=>"März_100% · $i", 'kind'=>'receipt', 'scope'=>'finance', 'document_date'=>'2025-03-01',
    ],$key());
}
$db->exec("INSERT INTO document_folders(club_id,id,parent_id,name,scope) VALUES
    ('a','restricted',NULL,'Restricted','members'),('a','nested','restricted','Nested','finance')");
$db->prepare("UPDATE documents SET folder_id='nested' WHERE club_id='a' AND id=?")->execute([$examples[0]]);
$db->prepare("UPDATE documents SET admission_only=1 WHERE club_id='a' AND id=?")->execute([$examples[1]]);
$db->prepare("UPDATE documents SET state='archived' WHERE club_id='a' AND id=?")->execute([$examples[2]]);
$db->prepare("UPDATE documents SET scopes=JSON_ARRAY('finance','members') WHERE club_id='a' AND id=?")->execute([$examples[3]]);
$db->prepare("INSERT INTO document_files SELECT club_id,document_id,2,'other.txt','text/plain',bytes,sha256,created_at,created_by,snapshot
    FROM document_files WHERE club_id='a' AND document_id=? AND revision=1")->execute([$examples[4]]);
$event=$db->prepare("INSERT INTO document_history(club_id,document_id,actor_id,action,version,happened_at,details)
    VALUES('a',?,'finance',?,1,'2025-03-01','{}')");
$event->execute([$examples[5],'trashed']);
$event->execute([$examples[6],'trashed']);
$event->execute([$examples[6],'trash-restored']);
$matches=array_values(array_filter($docs->listing(),static fn($r)=>$r['origin']==='upload'&&$r['scopes']===['finance']&&$r['mime']==='application/pdf'));
check(count($matches)===14 && $service->attachments()===$matches, 'full selection respects protected ancestors, admission, scope, archive, latest revision and trash');
check($other->attachmentsPage()['count']===0, 'foreign documents do not affect counts');
check($docs->taxPdfList(selected:array_slice($examples,0,7))===[$examples[6]], 'only the restored selected PDF remains eligible');
$selectedRows=array_values(array_filter($matches,static fn($r)=>str_starts_with($r['title'],'März_100%')));
$selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$before=$selects();
$second=$service->attachmentsPage('MÄRZ_100%',2);
check($selects()-$before<20, 'page queries stay bounded independently of document count');
check($second['count']===13 && $second['pages']===3 && $second['rows']===array_slice($selectedRows,6,6), 'literal UTF-8 search and page order match authorized originals');
$last=$service->attachmentsPage('MÄRZ_100%',1000000);
check($last['page']===3 && $last['rows']===array_slice($selectedRows,12), 'large page request resolves to the actual last page');
check($service->attachmentsPage('MÄRZ%')['count']===0 && $service->attachmentsPage($attachment)['rows']===[$docs->document($attachment)], 'wildcards stay literal and id search uses latest revision');
$expectedOptions=[];
foreach($docs->listing() as $row){
    if(in_array('finance',$row['scopes'],true))$expectedOptions[]=['id'=>$row['id'],'title'=>$row['title'],'revision'=>$row['revision']];
}
$before=$selects();
check($docs->financialEvidenceOptions()===$expectedOptions, 'waiver choices match authorized document titles including generated exports and non-PDF files');
check($selects()-$before<12, 'waiver choices do not fetch versions or links per document');
check((new Documents($db,'other'))->financialEvidenceOptions()===[], 'foreign waiver evidence stays private');
denied(fn()=>(new Documents($db,'member'))->financialEvidenceOptions(),'waiver evidence requires finance rights');
// The simple tax settings form also uses the note to recognise notices.
$notice=$db->prepare("UPDATE documents SET kind='other',notes='FREISTELLUNG' WHERE club_id='a' AND id=?");
foreach(array_slice($examples,0,7) as $example)$notice->execute([$example]);
$db->prepare("UPDATE documents SET kind='other',title='Finanzamt' WHERE club_id='a' AND id=?")->execute([$examples[7]]);
$before=$selects();
$options=$docs->financialEvidenceOptions(taxNoticesOnly:true);
check($selects()-$before<12, 'simple settings load notice options without reading every document separately');
$ids=array_column($options,'id');
sort($ids);
$expectedIds=[$examples[6],$examples[7]];
sort($expectedIds);
check($ids===$expectedIds, 'notice options respect title, note, original type, latest PDF, archive, trash, folder and all scopes');
check((new Documents($db,'other'))->financialEvidenceOptions(taxNoticesOnly:true)===[], 'foreign notice choices stay private');
// The automatic draft may reuse only a verified, readable original in the recent window.
$auto=new \Kulturhus\Verein\TaxAutoPreparation($db,'finance');
$expected=$service->editValues($id);
check($service->latestEditValues(2025)===$expected && $other->latestEditValues(2025)===null,'original answers and club isolation');
denied(fn()=>(new TaxPreparation($db,'member'))->latestEditValues(2025),'no automatic answers without finance access');
$old=$service->build(2024,2024,'Prior year')['snapshot'];
$oldIds=[];
for($i=0;$i<11;++$i){
    $oldIds[]=$docs->generated('previous.zip',$bytes,[
        'title'=>"Prior preparation $i",'kind'=>'export','scope'=>'finance','document_date'=>'2024-12-31',
    ],$key(),$old);
}
$before=$selects();
$defaults=$auto->get(2025)['input'];
check($selects()-$before<=15 && !$db->inTransaction(),'twelve working papers need a bounded read with no lingering locks');
unset($defaults['auto_answers']);
check($defaults===$expected,'draft reuses matching year only, including notes, attachments and activity');
$before=$selects();
check($auto->get(2023)['input']['activity_report']==='' && $selects()-$before<=12,'no reopening other years for an empty draft');
$event->execute([$id,'trashed']);
check($service->latestEditValues(2025)===null,'trashed package cannot prefill a draft');
$event->execute([$id,'trash-restored']);
$folder=$db->prepare("UPDATE documents SET folder_id=? WHERE club_id='a' AND id=?");
$folder->execute(['nested',$id]);
check($service->latestEditValues(2025)===null,'revoked access to a parent hides prior answers');
$folder->execute([$stored['document']['folder_id'],$id]);
// Classification uses the original revision, but the latest revision supplies the answers and year.
$db->prepare("INSERT INTO document_files SELECT club_id,document_id,2,name,mime,bytes,sha256,created_at,created_by,?
    FROM document_files WHERE club_id='a' AND document_id=? AND revision=1")
    ->execute([json_encode($stored['snapshot'],JSON_THROW_ON_ERROR),$oldIds[0]]);
$event->execute([$id,'trashed']);
check($service->latestEditValues(2025)===$expected,'latest permitted revision can change the matching year');
$event->execute([$oldIds[0],'trashed']);
$event->execute([$id,'trash-restored']);
// Simulated storage corruption in isolated memory only, bypass immutable trigger explicitly.
$db->exec('DROP TRIGGER document_files_no_update');$tampered=$stored['snapshot'];$tampered['activity']='Tampered';$db->prepare('UPDATE document_files SET snapshot=? WHERE document_id=?')->execute([json_encode($tampered),$id]);denied(fn()=>$service->saved($id),'snapshot tampering detected');
check($service->latestEditValues(2025)===null,'damaged archived answers never prefill the form');
check(\Kulturhus\Verein\Tests\MySqlFixture::integrity($db)==='ok'&&!(\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db)[0]??false),'flow preserves relational integrity');
echo "$n tax preparation flow checks passed; isolated memory, no network or mail\n";
