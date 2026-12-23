<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';require_once __DIR__.'/../src/Auth/WorkspaceAccess.php';
use Kulturhus\Verein\{Database,Registry,Documents,DocumentChecks,WorkspaceAccess};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);Database::migrate($db);$db->exec("INSERT INTO clubs VALUES('a','A'),('b','B');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin','a','members',1),('other','b','members',1),('member','a','member',0),('editor','a','editor',0)");$r=new Registry($db,'admin');$c=new DocumentChecks($db,'admin',$r);$n=0;
function check(bool $v,string $label):void{global $n;if(!$v)throw new RuntimeException($label);$n++;echo "PASS $label\n";}
function denied(callable $f,string $label):void{try{$f();}catch(DomainException){check(true,$label);return;}throw new RuntimeException($label);}
$d=array_replace(DocumentChecks::defaults(),['title'=>'Policy','category'=>'liability','review_on'=>'2026-10-01','reminder_days'=>30]);$id=$c->save('',0,$d);check(count($c->listing())===1,'missing document can be monitored');check($c->listing()[0]['status']['key']==='missing','missing proof never shown valid');
check(DocumentChecks::status($d,'2026-09-06',true)['key']==='soon','lead time drives reminder');check(DocumentChecks::status($d,'2026-08-01',true)['key']==='valid','future review is current');
check(DocumentChecks::status(array_replace($d,['valid_until'=>'2026-09-05']),'2026-09-06',true)['key']==='expired','expired proof detected');check(DocumentChecks::status(array_replace($d,['review_on'=>'2026-09-06']),'2026-09-06',true)['key']==='review','review due today');check(DocumentChecks::status(array_replace($d,['review_on'=>'']),'2026-09-06',true)['key']==='undated','no invented expiry');
$person=$r->saveContact(null,0,'person','Person','','');$event=$r->saveAppointment(null,0,['title'=>'Event','start'=>'2026-10-01T18:00','end'=>'2026-10-01T20:00','category'=>'verein'],[]);$d['contact_id']=$person;$d['event_id']=$event;$c->save($id,1,$d);check($c->get($id)['event_id']===$event,'event and person share canonical IDs');
denied(fn()=>$c->save($id,1,$d),'stale update rejected');denied(fn()=>$c->save($id,2,array_replace($d,['valid_until'=>'2026-02-30'])),'invalid calendar date rejected');denied(fn()=>$c->save($id,2,array_replace($d,['document_id'=>'foreign'])),'foreign document rejected');denied(fn()=>$c->save($id,2,array_replace($d,['contact_id'=>'foreign'])),'foreign person rejected');denied(fn()=>$c->save($id,2,array_replace($d,['event_id'=>'foreign'])),'foreign event rejected');denied(fn()=>(new DocumentChecks($db,'other',new Registry($db,'other')))->get($id),'tenant boundary enforced');denied(fn()=>(new DocumentChecks($db,'member',new Registry($db,'member')))->listing(),'member cannot read private checks');
check((new WorkspaceAccess($db,'member'))->allows(['view'=>'portal','tab'=>'safety']),'member can open safety guide');check(!(new WorkspaceAccess($db,'member'))->allows(['view'=>'documents']),'guide does not grant document access');check(!(new WorkspaceAccess($db,'editor'))->allows(['view'=>'portal','tab'=>'safety']),'editor boundary retained');
$docs=new Documents($db,'admin');$file=$docs->upload('Policy.txt','Policy evidence',['title'=>'Policy evidence','kind'=>'other','document_date'=>'2026-09-06','notes'=>'','links'=>[]],bin2hex(random_bytes(16)));$linked=$c->save('',0,array_replace($d,['document_id'=>$file]));check($c->get($linked)['document_id']===$file,'real uploaded evidence linked');$linkedRows=array_values(array_filter($c->listing(),fn($row)=>$row['id']===$linked));check($linkedRows[0]['document_available'],'linked evidence resolves through protected document service');$c->save($linked,1,array_replace($d,['document_id'=>$file,'state'=>'archived']));
$db->exec("UPDATE actors SET is_superuser=0 WHERE id='admin'");denied(fn()=>$c->save($id,2,$d),'revoked board authority cannot save');$db->exec("UPDATE actors SET is_superuser=1 WHERE id='admin'");
$c->save($id,2,array_replace($d,['state'=>'archived']));check(!$c->listing()&&count($c->listing(true))===2,'archive preserves record and stops reminders');check(!(\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db)[0]??false),'foreign keys valid');$key=bin2hex(random_bytes(16));$uploaded=$c->saveWithUpload('',0,$d,'Policy.txt','Uploaded policy',$key);check($c->get($uploaded)['document_id']!=='','inline upload automatically linked');check($c->saveWithUpload('',0,$d,'Policy.txt','Uploaded policy',$key)===$uploaded,'repeated upload does not duplicate');
$before=(int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn();denied(fn()=>$c->saveWithUpload('',0,array_replace($d,['title'=>'']),'Policy.txt','Invalid record',bin2hex(random_bytes(16))),'invalid check rolls back upload');check((int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn()===$before,'no orphan document after failure');
denied(fn()=>(new DocumentChecks($db,'member',new Registry($db,'member')))->saveWithUpload('',0,$d,'Policy.txt','Denied',bin2hex(random_bytes(16))),'member cannot upload private proof');
$db->beginTransaction();
try{
    $keys=[];
    for($i=0;$i<13;++$i){
        $keys[]=$docs->upload("Example$i.txt","Local proof $i",['title'=>"Datei $i",'kind'=>'other','notes'=>'Nachweis für Übung','document_date'=>'2025-01-01'],bin2hex(random_bytes(16)));
    }
    $library=new \Kulturhus\Verein\DocumentLibrary($docs);
    foreach([1,2,999] as $number){
        $expected=$library->page(['q'=>'für Übung','state'=>'active'],$number,6);
        $choice=$docs->checkChoicePage('für Übung',$number);
        check($choice===$expected&&$choice['total']===13,'document source page matches the complete permission-filtered library');
    }
    $unknown=$docs->checkChoicePage('Missing proof',999);
    check(!$unknown['rows']&&$unknown['total']===0&&$unknown['page']===1,'empty search remains empty after clamping');
}finally{$db->rollBack();}
// Exercise the large page and dashboard against the complete original record status.
$db->beginTransaction();
try{
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin'));
    $insert=$db->prepare('INSERT INTO document_checks(club_id,id,title,category,document_id,responsible,valid_until,review_on,reminder_days,state,updated_at,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach(['active','archived'] as $state){
        for($i=0;$i<65;++$i){
            $name=$i===1?'Hygiene 100%_Ä':'Prüfung '.str_repeat('🙂',280).str_pad((string)$i,3,'0',STR_PAD_LEFT);
            $valid=match($i%5){
                0=>'',
                1=>$today->modify('-1 day')->format('Y-m-d'),
                2=>$today->modify('+30 days')->format('Y-m-d'),
                3=>$today->modify('+31 days')->format('Y-m-d'),
                4=>$today->format('Y-m-d'),
            };
            $review=$i%7===0?$today->format('Y-m-d'):'';
            $values=[$name,($i%2?'permit':'other'),($i%6===0?'':$file),'Vorstand '.$i,$valid,$review,30,$state,gmdate('c'),'Private notes'];
            $insert->execute(['a',"check-$state-$i",...$values]);
            $insert->execute(['b',"check-$state-$i",...$values]);
        }
        $all=$c->listing($state==='archived');
        $alerts=array_values(array_filter($all,static fn(array $row):bool=>$row['status']['alert']));
        $ids=static fn(array $rows):array=>array_column($rows,'id');
        $pages=[];
        foreach([1,2,9999] as $i){
            $page=$c->page(['state'=>$state,'check_page'=>$i]);
            check($page['all_total']===count($all)&&$page['total']===count($all)&&!array_column($page['rows'],'notes'),'bounded metadata excludes private notes and foreign records');
            array_push($pages,...$page['rows']);
        }
        check($ids($pages)===$ids($all)&&array_column($pages,'status')===array_column($all,'status'),'long Unicode titles and status order agree across all pages');
        $due=$c->page(['state'=>$state,'attention'=>'due','check_page'=>9999]);
        check($due['total']===count($alerts)&&$ids($due['rows'])===array_slice($ids($alerts),($due['page']-1)*25,25),'filtered counts and stale last-page links follow the original alert rules');
        $search=$c->page(['state'=>$state,'q'=>'%_ä','check_category'=>'permit']);
        check($search['total']===1&&$search['rows'][0]['title']==='Hygiene 100%_Ä','search preserves literal wildcard characters and case-insensitive Unicode');
        if($state==='active'){
            $summary=$c->summary();
            check($summary['open']===count($alerts)&&$summary['total']===count($all)&&$ids($summary['rows'])===array_slice($ids($alerts),0,8),'dashboard alerts respect missing files and the exact reminder boundary');
        }
    }
    denied(fn()=>(new Documents($db,'member'))->availableCheckDocuments([$file]),'ordinary member cannot probe evidence availability');
    check($db->inTransaction(),'check selection retains the caller transaction');
}finally{$db->rollBack();}
echo "$n document check tests passed\n";
