<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
require_once __DIR__.'/../src/Auth/WorkspaceAccess.php';
use Kulturhus\Verein\{Database,Registry,MemberChangeRequests,WorkspaceAccess};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);$db->exec("INSERT INTO clubs VALUES('a','A'),('b','B');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('board','a','members',1),('staff','a','members',0),('foreign-board','b','members',1),('readonly-board','a','member',0);INSERT INTO admission_board VALUES('a','readonly-board','Schriftwart',1,1)");
$reg=new Registry($db,'board');$contact=$reg->saveContact(null,0,'person','Erika Beispiel','familie@example.invalid',"Alte Straße 1\n12345 Beispielort",['phone'=>'123','birthday'=>'1961-01-01','notes'=>'Interne Notiz','honorary'=>1,'legacy_member_number'=>'ALT7']);$otherContact=$reg->saveContact(null,0,'person','Anton Muster','familie@example.invalid','Andere Straße');$nonMember=$reg->saveContact(null,0,'person','Nur Kontakt','','');
$db->prepare("INSERT INTO actors(id,club_id,role,contact_id) VALUES('member','a','member',?),('other','a','member',?),('contact-only','a','member',?)")->execute([$contact,$otherContact,$nonMember]);$db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES('m','a',?,'M1','aktiv','2020-01-01'),('m2','a',?,'M2','aktiv','2020-01-01')")->execute([$contact,$otherContact]);
$secret=str_repeat('k',32);$self=new MemberChangeRequests($db,'member',$secret);$board=new MemberChangeRequests($db,'board',$secret);$other=new MemberChangeRequests($db,'other',$secret);$key=static fn()=>bin2hex(random_bytes(16));$checks=0;
function ok(bool $value,string $label):void{global $checks;if(!$value)throw new RuntimeException($label);$checks++;echo "PASS $label\n";}
function denied(callable $call,string $label):void{try{$call();}catch(DomainException){ok(true,$label);return;}throw new RuntimeException('Expected denial: '.$label);}
$original=$reg->contact($contact);$data=array_intersect_key($original,MemberChangeRequests::FIELDS);$after=$data;$after['phone']='456';$after['address']="Neue Straße 5\n12345 Beispielort";
ok($self->canSubmit()&&$board->canReview(),'current member proposes and authorized board reviews');ok(!(new MemberChangeRequests($db,'staff',$secret))->canReview(),'ordinary member administrator is not board');ok(!(new MemberChangeRequests($db,'readonly-board',$secret))->canReview(),'board without member write permission cannot approve');ok(!(new MemberChangeRequests($db,'contact-only',$secret))->canSubmit(),'contact without membership cannot submit');
ok((new WorkspaceAccess($db,'member'))->allows(['view'=>'portal','tab'=>'changes']),'own route allowed');ok(!(new WorkspaceAccess($db,'member'))->allows(['view'=>'members','tab'=>'changes']),'review route blocked for ordinary member');
denied(fn()=>$self->submit($data,(int)$original['version'],$key()),'unchanged proposal refused');$browserData=$data;$browserData['address']=str_replace("\n","\r\n",$data['address']);denied(fn()=>$self->submit($browserData,(int)$original['version'],$key()),'native browser CRLF line endings alone are not a data change');denied(fn()=>$self->submit($after+['is_superuser'=>'1'],(int)$original['version'],$key()),'fields outside contact allowlist rejected');$bad=$after;$bad['email']='broken';denied(fn()=>$self->submit($bad,(int)$original['version'],$key()),'email plausibility checked');denied(fn()=>$self->submit($after,999,$key()),'stale own form rejected');
$requestKey=$key();$id=$self->submit($after,(int)$original['version'],$requestKey);ok($reg->contact($contact)===$original,'submission leaves actual profile unchanged');ok($self->submit($after,(int)$original['version'],$requestKey)===$id,'submit replay idempotent');ok(count($self->listing(false,''))===1,'only one request stored');$cipher=$db->query('SELECT ciphertext FROM member_change_requests')->fetchColumn();ok(!str_contains($cipher,'Neue Straße')&&!str_contains($cipher,'Erika'),'snapshots encrypted at rest');denied(fn()=>(new MemberChangeRequests($db,'board',str_repeat('z',32)))->get($id,true),'wrong secret cannot read snapshot');
denied(fn()=>$self->submit($after,(int)$original['version'],$key()),'only one pending request per profile');$changed=$after;$changed['name']='Anderer Name';denied(fn()=>$self->submit($changed,(int)$original['version'],$requestKey),'changed replay refused');denied(fn()=>$other->get($id),'shared family email gives no request access');denied(fn()=>(new MemberChangeRequests($db,'foreign-board',$secret))->get($id,true),'foreign club board cannot read');denied(fn()=>$self->review($id,1,'accepted',''),'member cannot approve own request');denied(fn()=>(new MemberChangeRequests($db,'staff',$secret))->review($id,1,'accepted',''),'staff without board cannot approve');denied(fn()=>$board->review($id,2,'accepted',''),'stale request version refused');
$board->review($id,1,'accepted','Geprüft');$approved=$reg->contact($contact);ok($approved['phone']==='456'&&$approved['address']===$after['address'],'board approval changes proposed fields');$unchanged=$approved;$unchanged['phone']=$original['phone'];$unchanged['address']=$original['address'];$unchanged['version']=$original['version'];ok($unchanged===$original,'all unrelated profile fields retained');$board->review($id,1,'accepted','Geprüft');ok($reg->contact($contact)===$approved,'approval replay does not increment profile twice');ok($self->get($id)['state']==='accepted'&&$self->get($id)['data']['decision_note']==='Geprüft','member sees accepted status and board reply');
denied(fn()=>$self->withdraw($id,1),'accepted request cannot be withdrawn');$data=array_intersect_key($approved,MemberChangeRequests::FIELDS);$data['email']='neue-kontaktadresse@example.invalid';$id2=$self->submit($data,(int)$approved['version'],$key());$board->review($id2,1,'rejected','Bitte zunächst klären.');ok($reg->contact($contact)===$approved&&$self->get($id2)['state']==='rejected','rejection keeps profile untouched and documents reason');
$id3=$self->submit($data,(int)$approved['version'],$key());$reg->saveContact($contact,(int)$approved['version'],'person',$approved['name'],$approved['email'],$approved['address'],array_replace(array_intersect_key($approved,array_flip(['phone','birthday','notes','honorary'])),['phone'=>'789']));denied(fn()=>$board->review($id3,1,'accepted',''),'parallel profile edit blocks stale adoption');ok($board->get($id3,true)['conflict']&&$self->get($id3)['state']==='pending','conflict preserved for comparison rather than silently lost');$self->withdraw($id3,1);$self->withdraw($id3,1);ok($self->get($id3)['state']==='withdrawn','withdrawal idempotent');
$current=$self->ownContact();$data=array_intersect_key($current,MemberChangeRequests::FIELDS);$data['name']='Erika Neuername';$id4=$self->submit($data,(int)$current['version'],$key());$db->exec("UPDATE actors SET active=0 WHERE id='member'");denied(fn()=>$self->get($id4),'disabled actor loses own read access');$db->exec("UPDATE actors SET active=1 WHERE id='member';UPDATE memberships SET status='ehemalig',ends_on='2026-01-01' WHERE id='m'");denied(fn()=>$self->ownContact(),'former membership cannot propose');denied(fn()=>$board->review($id4,1,'accepted',''),'former member proposal cannot be accepted');$board->review($id4,1,'rejected','Mitgliedschaft beendet');
$db->exec("UPDATE contacts SET archived_at='2026-09-09T00:00:00Z' WHERE id='".$contact."'");denied(fn()=>$board->get($id4,true),'archived profile snapshots not shown in normal review');ok($board->listing(true,'')===[],'archived requests removed from ordinary list');

// Exercise pagination with ties, archived records, two current people and another club.
$searchId=$reg->saveContact(null,0,'person','Müller %_0','test@example.invalid','Beispielstraße 5');
$db->prepare("INSERT INTO actors(id,club_id,role,contact_id) VALUES('search-member','a','member',?)")->execute([$searchId]);
$db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES('m3','a',?,'M3','passiv','2020-01-01')")->execute([$searchId]);
$mine=new MemberChangeRequests($db,'search-member',$secret);
$submit=static function(MemberChangeRequests $service,int $phone)use($key):string{
    $own=$service->ownContact();
    $fields=array_intersect_key($own,MemberChangeRequests::FIELDS);
    $fields['phone']=(string)$phone;
    return $service->submit($fields,(int)$own['version'],$key());
};
for($i=0;$i<25;$i++)$mine->withdraw($submit($mine,500+$i),1);
$pending=$submit($mine,525);
$otherPending=$submit($other,123);
$expected=$db->query("SELECT r.id FROM member_change_requests r JOIN contacts c
    ON c.id=r.contact_id AND c.club_id=r.club_id WHERE r.club_id='a' AND c.archived_at IS NULL
    ORDER BY r.created_at DESC,r.id")->fetchAll(PDO::FETCH_COLUMN);
ok(count($expected)===27,'only current unarchived profiles in fixture');
foreach([1,2,3] as $n){
    $page=$board->page(true,'','',$n);
    ok($page['total']===27 && $page['pages']===3 && $page['page']===$n &&
        array_column($page['rows'],'id')===array_slice($expected,12*($n-1),12),'stable review pagination '.$n);
    ok(array_keys($page['rows'][0])===['id','state','created_at','name'],'list exposes only display fields '.$n);
}
try{$board->page(true,'','',4);throw new RuntimeException('missing page accepted');}
catch(DomainException $e){ok($e->getCode()===422,'missing page requires an explicit new choice');}
foreach([['MÜLLER',26],['Muller',0],['%_0',26],['0',26],['Anton',1],['Erika',0],['%',26],['a',1]] as [$term,$count]){
    ok($board->page(true,'',$term,1)['total']===$count && count($board->listing(true,'',$term))===$count,'literal name search '.$term);
}
ok($board->page(true,'withdrawn','Müller',3)['total']===25,'combined state and search');
ok(array_column($board->page(true,'pending','Müller',1)['rows'],'id')===[$pending],'search narrows pending reviews');
foreach([['','',2],['withdrawn','',1],['','Anton',1],['rejected','',1]] as [$state,$term,$n]){
    $page=$mine->page(false,$state,$term,$n);
    ok(array_column($page['pending'],'id')===[$pending] && !in_array($otherPending,array_column($page['rows'],'id'),true),
       'own pending guard survives filtering and pagination');
}
denied(fn()=>$mine->page(true,'','',1),'member cannot list reviews');
denied(fn()=>$self->page(false,'','',1),'archived profile cannot browse requests');
$foreign=new MemberChangeRequests($db,'foreign-board',$secret);
ok($foreign->page(true,'','Müller',1)['total']===0 && $foreign->page(true,'','',1)['rows']===[],'review stays inside club');
$db->beginPageRead();
ok($mine->ownContact()['id']===$searchId && $other->ownContact()['id']===$otherContact &&
   $mine->get($pending)['current']['id']===$searchId,'read-only contact lookup is actor specific');
$db->commit();
$db->exec("UPDATE memberships SET status='ehemalig',ends_on='2026-01-01' WHERE id='m3'");
$db->beginPageRead();
ok(!$mine->canSubmit() && $other->canSubmit(),'new page sees changed membership');
$db->rollBack();
ok(!$board->get($pending,true)['current_member'],'review sees former membership');
ok((int)$db->query('SELECT COUNT(*) FROM processwire_identities')->fetchColumn()===0,'no ProcessWire identity changes');foreach(['finance_entries','finance_transactions','mail_outbox','club_chat_messages','push_deliveries'] as $table){if(!Database::tableExists($db,$table))continue;ok((int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,$table.' not populated');}ok(\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db)===[],'foreign keys valid');echo "$checks checks passed\n";
