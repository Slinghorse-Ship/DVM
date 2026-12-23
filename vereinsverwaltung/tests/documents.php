<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\{Database,Documents,DocumentCatalog,DocumentRecords,Registry,Finance,Inventory,Settings,MembershipApplications};
$tests=0;function check(bool $ok,string $label):void{global $tests;$tests++;if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}function denied(callable $fn,string $label):void{try{$fn();}catch(DomainException){check(true,$label);return;}throw new RuntimeException('Not denied: '.$label);}
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{if(!(error_reporting()&$severity))return false;throw new ErrorException($message,0,$severity,$file,$line);});
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);$db->exec("INSERT INTO clubs VALUES('a','Testverein A'),('b','Testverein B');INSERT INTO actors(id,club_id,role) VALUES('manager','a','members'),('other','b','members'),('finance','a','treasurer'),('editor','a','editor'),('reader','a','members'),('member','a','member'),('orga','a','members');INSERT INTO actor_capabilities VALUES('manager','local_finance'),('other','local_finance')");
$db->exec("UPDATE actors SET is_superuser=1 WHERE id IN ('manager','other')");
$d=new Documents($db,'manager');$other=new Documents($db,'other');$f=new Finance($db,'manager');$reg=new Registry($db,'manager');$settings=new Settings($db,'manager');$i=new Inventory($db,'manager');$key=fn()=>bin2hex(random_bytes(16));
$person=$reg->saveContact(null,0,'person','Mara Test','mara@example.invalid','Teststraße 1');$reg->addMembership($person,'TEST-1','aktiv','2026-01-01');
$entry=$f->createEntry(['kind'=>'donation','description'=>'Testspende','amount'=>'12.34','document_date'=>'2026-09-01','due_date'=>'2026-09-01','category'=>'donations'],$key());
$goods=$f->createGoods(['donor'=>'Mara Test','description'=>'Pult','designation'=>'Lesepult','valuation'=>'Testnachweis','received_on'=>'2026-09-01','amount'=>'150'],$key());
$item=$i->saveItem('',0,['code'=>'TEST-PULT','name'=>'Pult','source_kind'=>'goods','source_id'=>$goods],$key());$loc=$i->saveLocation('',0,['name'=>'Lager'],$key());$i->move($item,0,['kind'=>'receive','location'=>$loc,'quantity'=>'2','reason'=>'Testzugang'],$key());
$loan=$i->reserve(['contact'=>$person,'purpose'=>'Kulturabend','starts_on'=>'2026-09-01','due_on'=>'2026-09-10','lines'=>[['item'=>$item,'location'=>$loc,'quantity'=>'1','stock_version'=>'1']]],$key());
$account=$f->createAccount('Handkasse','cash','40','2026-09-01');$event=$reg->saveAppointment(null,0,['title'=>'Sitzung','start'=>'2026-09-05T12:00','end'=>'2026-09-05T13:00','location'=>'Kulturhus','description'=>'Test','category'=>'verein'],[]);
$apps=new MembershipApplications($db,'a','manager');$config=$apps->settings();$config['config']['enabled']=true;$apps->saveSettings($config['config'],0);$application=$apps->submit(['first_name'=>'Anna','last_name'=>'Test','email'=>'anna@example.invalid','birthday'=>'1990-01-02','address'=>'Teststraße 2'],$key(),1,true);
check(str_starts_with($d->source('entry',$entry)['path'],'/Spenden/2026/Geldspenden/'),'money donation has numbered yearly folder');
check(str_contains($d->source('goods',$goods)['path'],'/Spenden/2026/Sachspenden/'),'goods folder separate from money');
check(str_contains($d->source('loan',$loan)['path'],'/Inventar/Ausleihen/2026/'),'loan folder indexed on creation');
check(count($d->sources())===8,'all eight source types indexed');
check(count($d->writableSources())===8,'bulk source choices retain all authorized source types');
$orga=DocumentCatalog::folder($db,'a',['Orga'],'orga');$sub=$d->saveFolder('',0,'Protokolle',$orga,'orga');$child=$d->saveFolder('',0,'Vorstand',$sub,'orga');
denied(fn()=>$d->saveFolder('',0,'../privat',$orga,'orga'),'path traversal in folder names blocked');
denied(fn()=>$d->saveFolder('',0,'Protokolle',$orga,'orga'),'duplicate sibling folder rejected');
denied(fn()=>$d->saveFolder($sub,1,'Protokolle',$child,'orga'),'folder cycle rejected');
denied(fn()=>$d->saveFolder($sub,0,'Neu',$orga,'orga'),'stale folder update rejected');
$foreign=$other->saveFolder('',0,'Fremd','','orga');denied(fn()=>$d->saveFolder('',0,'A',$foreign,'orga'),'foreign parent rejected');
$data=['title'=>'Sitzungsprotokoll','kind'=>'other','folder'=>$child,'document_date'=>'2026-09-05','notes'=>'Vorstand','links'=>[]];$request=$key();$doc=$d->upload('Protokoll.txt','Fassung 1',$data,$request);
check($d->file($doc)['bytes']==='Fassung 1','original bytes preserved');check($d->upload('Protokoll.txt','Fassung 1',$data,$request)===$doc,'upload retry creates only one file');
denied(fn()=>$d->upload('Protokoll.txt','Verändert',$data,$request),'reused request with different bytes denied');
check(count($d->listing(['unassigned'=>'1']))===1,'unassigned intake visible');check(count($d->listing(['folder'=>$sub,'recursive'=>'1']))===1,'recursive folder filter');check(count($d->listing(['folder'=>$sub]))===0,'direct folder filter');
$d->saveFolder($sub,1,'Sitzungen',$orga,'orga');check($d->document($doc)['path']==='/Orga/Sitzungen/Vorstand','folder rename preserves document identity and path');
$d->newVersion($doc,1,'Protokoll-v2.txt','Fassung 2','Korrektur');check($d->file($doc)['bytes']==='Fassung 2'&&$d->file($doc,1)['bytes']==='Fassung 1','older version remains downloadable');
denied(fn()=>$d->newVersion($doc,1,'No.txt','No','Veraltet'),'stale file version rejected');check(count($d->versions($doc))===2,'two immutable versions');
foreach(['UPDATE document_files SET bytes=x\'31\'','DELETE FROM document_files','UPDATE document_history SET action=\'bad\'','DELETE FROM document_history'] as $sql){try{$db->exec($sql);throw new RuntimeException('Immutable write accepted');}catch(PDOException){check(true,'immutable file/history SQL guard');}}
$d->update($doc,2,$data+['state'=>'archived','reason'=>'Abgelegt']);check(!in_array($doc,array_column($d->listing(),'id'),true)&&count($d->listing(['state'=>'archived']))===1,'archive hidden from active list');
denied(fn()=>$d->newVersion($doc,3,'No.txt','No','Archiv'),'archived version write rejected');$d->update($doc,3,$data+['state'=>'active','reason'=>'Wieder benötigt']);
$financial=['title'=>'Nachweis Testspende','kind'=>'donation','document_date'=>'2026-09-01','links'=>['goods:'.$goods,'item:'.$item]];$linked=$d->upload('Nachweis.txt','Wertnachweis',$financial,$key());
check(count($d->document($linked)['links'])===2,'one file linked to donation and item');check($db->query("SELECT COUNT(*) FROM document_files WHERE document_id='$linked'")->fetchColumn()===1,'multiple associations do not copy bytes');check($i->files($item)[0]['id']===$linked,'inventory uses canonical file');
$finOnly=new Documents($db,'finance');denied(fn()=>$finOnly->file($linked),'finance-only role cannot read inventory-linked shared file');
$readerRole=$settings->saveRole('',0,['name'=>'Lesen','members_access'=>'none','finance_access'=>'none','inventory_access'=>'read','loans_access'=>'read','documents_access'=>'read','settings_access'=>false]);$settings->assignRole('reader',$readerRole,0);$reader=new Documents($db,'reader');
check($reader->file($doc)['bytes']==='Fassung 2','orga reader downloads permitted original');denied(fn()=>$reader->file($linked),'inventory reader cannot read financial attachment');
check(array_values(array_filter($reader->sources(),fn($s)=>$s['source_id']===$item))[0]['document_count']===0,'counts do not expose inaccessible shared documents');
denied(fn()=>$reader->upload('A.txt','A',$data,$key()),'read-only upload denied');denied(fn()=>$reader->update($doc,4,$data+['reason'=>'No']),'read-only metadata edit denied');
denied(fn()=>$other->file($doc),'foreign file denied');denied(fn()=>$other->upload('A.txt','A',$data,$key()),'foreign folder upload denied');denied(fn()=>$other->upload('A.txt','A',$financial,$key()),'foreign source upload denied');
foreach(['member','editor'] as $who){$svc=new Documents($db,$who);check(!$svc->canRead(),$who.' has no general document access');denied(fn()=>$svc->file($doc),$who.' file denied');}
$d->update($linked,1,['title'=>'Nachweis verschoben','kind'=>'other','folder'=>$orga,'links'=>[],'document_date'=>'2026-09-01','reason'=>'Prüfung']);check($d->document($linked)['scopes']===['finance','inventory','orga'],'moving/unlinking keeps earlier protection');denied(fn()=>$reader->file($linked,1),'old file stays protected after unlinking');
$before=$db->query('SELECT COUNT(*) FROM documents')->fetchColumn();$history=$db->query('SELECT COUNT(*) FROM document_history')->fetchColumn();$db->exec("CREATE TRIGGER test_doc_rollback BEFORE INSERT ON audit_events FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test'; END");try{$d->upload('Atomic.txt','Original',['title'=>'Atomic'],$key());throw new RuntimeException('Expected rollback');}catch(PDOException){}$db->exec('DROP TRIGGER test_doc_rollback');check($db->query('SELECT COUNT(*) FROM documents')->fetchColumn()===$before&&$db->query('SELECT COUNT(*) FROM document_history')->fetchColumn()===$history,'audit failure rolls back file and metadata');
foreach([['../a.txt','hello'],['a.svg','<svg/>'],['a.html','<script>'],['a.pdf','not PDF'],['a.txt',"bad\0"],['large.txt',str_repeat('a',10485761)]] as [$name,$bytes])denied(fn()=>$d->upload($name,$bytes,$data,$key()),'invalid upload '.$name);
denied(fn()=>$d->upload('A.txt','A',['title'=>'Fake','kind'=>'record'],$key()),'uploaded file cannot impersonate generated record');
$incoming=$d->upload('Rechnung.txt','Testrechnung',['title'=>'Eingangsrechnung','kind'=>'receipt','scope'=>'orga'],$key());check(str_starts_with($d->document($incoming)['path'],'/Finanzen/'),'financial document kind selects finance intake automatically');
$beforeMoney=$db->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn();$recordSvc=new DocumentRecords($db,'manager');
foreach(['entry'=>$entry,'goods'=>$goods,'contact'=>$person,'item'=>$item,'loan'=>$loan,'account'=>$account,'application'=>$application,'appointment'=>$event] as $type=>$id){$snapshot=$recordSvc->build($type,$id);check(count($snapshot['record']['sections'])>0,'consistent snapshot '.$type);if($type==='entry')check(str_contains($snapshot['record']['warning'],'KEINE Zuwendungsbescheinigung'),'internal donation clearly distinct from certificate');if($type==='item')check(!isset($snapshot['snapshot']['unit_value_cents']),'inventory snapshot omits financial values');}
$generated=$d->generated('Export.csv',"Name\nTest",['title'=>'Export','kind'=>'export','scope'=>'orga'],$key(),['data'=>'fixed']);denied(fn()=>$d->newVersion($generated,1,'Fake.txt','Fake','Ersetzen'),'generated file cannot be replaced by upload');
denied(fn()=>$d->update($generated,1,['title'=>'Fake','kind'=>'certificate','document_date'=>'2026-09-05','reason'=>'Umbenennen']),'generated record cannot become a certificate');
denied(fn()=>$d->update($doc,4,['title'=>'Fake','kind'=>'record','document_date'=>'2026-09-05','reason'=>'Umbenennen']),'uploaded record cannot adopt generated kind');
check($db->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn()===$beforeMoney,'document operations never create money movements');
$role=$settings->saveRole('',0,['name'=>'Orga schreiben','members_access'=>'none','finance_access'=>'none','inventory_access'=>'none','loans_access'=>'none','documents_access'=>'write','settings_access'=>false]);$settings->assignRole('orga',$role,0);$orgaSvc=new Documents($db,'orga');check($orgaSvc->canWrite(),'document-only role independent of members');$k=$key();$own=$orgaSvc->upload('Orga.txt','A',['title'=>'Orga'],$k);$settings->saveRole($role,1,['name'=>'Orga schreiben','members_access'=>'none','finance_access'=>'none','inventory_access'=>'none','loans_access'=>'none','documents_access'=>'read','settings_access'=>false]);denied(fn()=>$orgaSvc->upload('Orga.txt','A',['title'=>'Orga'],$k),'revoked write permission checked on request replay');
$eventDoc=$d->upload('Termin.txt','Protokoll',['title'=>'Terminnachweis','links'=>['appointment:'.$event]],$key());$reg->deleteAppointment($event,1);
check($d->file($eventDoc)['bytes']==='Protokoll','deleted appointment retains associated file');
$d->update($eventDoc,1,['title'=>'Terminnachweis erläutert','kind'=>'other','document_date'=>'2026-09-05','links'=>['appointment:'.$event],'reason'=>'Historische Zuordnung erhalten']);check(count($d->document($eventDoc)['links'])===1,'metadata edit preserves link to deleted source');
denied(fn()=>$d->upload('No.txt','No',['title'=>'No','links'=>['appointment:'.$event]],$key()),'new links to deleted sources denied');
// Source panels must return the same authorised originals, in the same order,
// as the full catalogue. Cross the batch boundary and include restricted links.
$sourceFilter=['source_type'=>'goods','source_id'=>$goods];
$restricted=$d->upload('Zusatz.txt','Restricted original',$financial,$key());
foreach(range(1,101) as $n){
    $panelId=$d->upload("Anlage-$n.txt","Original $n",['title'=>"Anlage $n",'kind'=>'other',
        'document_date'=>'2026-09-01','links'=>['goods:'.$goods]],$key());
}
$d->update($panelId,1,['title'=>'Archiv','document_date'=>'2026-09-01','kind'=>'other','links'=>['goods:'.$goods],
    'state'=>'archived','reason'=>'Archivtest']);
foreach([$d,$finOnly] as $viewer){
    $rows=$viewer->listing($sourceFilter);
    check($rows===$viewer->listing($sourceFilter+['state'=>'active']),'linked panel preserves complete authorised metadata and order');
    $shown=array_column($rows,'id');
    check(count($rows)===($viewer===$d?101:100) && !in_array($panelId,$shown,true)
        && in_array($restricted,$shown,true)===($viewer===$d) && !in_array($linked,$shown,true),
        'linked panel omits archived, detached and inaccessible originals');
}
denied(fn()=>$other->listing($sourceFilter),'foreign source panel cannot expose attachments');
// Legacy inventory attachment backfill keeps the external id and runs once.
$legacy=$key();$q=$db->prepare('INSERT INTO inventory_assets VALUES(?,?,?,?,?,?,?)');$q->execute(['a',$legacy,$item,'Alt.txt','text/plain','Bestand','2026-09-01T00:00:00Z']);DocumentCatalog::backfill($db);DocumentCatalog::backfill($db);check($d->file($legacy)['bytes']==='Bestand'&&count($d->versions($legacy))===1,'legacy attachment migrated exactly once');
check(\Kulturhus\Verein\Tests\MySqlFixture::integrity($db)==='ok'&&!\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db),'database integrity and foreign keys');
echo "$tests document checks passed\n";
