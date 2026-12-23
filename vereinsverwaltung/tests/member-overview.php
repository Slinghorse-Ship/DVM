<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\Database;use Kulturhus\Verein\Registry;use Kulturhus\Verein\Finance;
$tests=0;function check(bool $ok,string $label):void{global $tests;++$tests;if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function denied(callable $fn,string $label):void{try{$fn();}catch(DomainException){check(true,$label);return;}throw new RuntimeException('Not denied: '.$label);}
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);$db->exec("INSERT INTO clubs VALUES('a','Test A'),('b','Test B'); INSERT INTO actors(id,club_id,role) VALUES('manager','a','members'),('colleague','a','members'),('other','b','members'),('editor','a','editor'),('fin','a','treasurer')");
$r=new Registry($db,'manager');$colleague=new Registry($db,'colleague');$other=new Registry($db,'other');
function person(Registry $r,string $name,string $birthday,string $starts=''):string{$id=$r->saveContact(null,0,'person',$name,'','',['birthday'=>$birthday]);if($starts!=='')$r->addMembership($id,substr($id,0,10),'aktiv',$starts);return $id;}
$jan=person($r,'January · Test','1990-01-03','2021-01-31');$sep=person($r,'September · Test','2000-09-07','2016-09-08');$leap=person($r,'Leap · Test','2000-02-29','2020-02-29');$external=person($r,'External · Test','1980-09-06');$foreign=person($other,'Foreign · Test','1990-09-06','2016-01-01');
$db->prepare("INSERT INTO actors(id,club_id,role,contact_id) VALUES('own','a','member',?)")->execute([$sep]);$own=new Registry($db,'own');
$stats=$r->memberOverview('2026-09-05');check($stats['members']===3&&$stats['active']===3&&$stats['contacts']===1,'dashboard distinguishes member and external contact counts');
check($stats['age_count']===3&&$stats['average_age']===29.0,'average excludes external contacts and uses completed ages');
check($stats['linked']===1,'linked count uses real active personal accounts');
check($own->memberOverview('2026-09-05')['members']===1&&$own->memberOverview('2026-09-05')['contacts']===0,'own dashboard does not expose club totals');
denied(fn()=>(new Registry($db,'fin'))->memberOverview('2026-09-05'),'finance role has no implicit member metrics');
$births=$r->birthdayAgenda('2026-09-05');check(array_column($births,'id')===[$external,$sep,$jan,$leap],'birthday ordering starts at next date and wraps year');
check($births[1]['days']===2&&$births[1]['age']===26,'birthday shows days until event and age being reached');
check($births[2]['occasion_on']==='2027-01-03','January birthday moves into next calendar year');
check($births[3]['occasion_on']==='2027-02-28','leap birthday uses last valid February date');
check($r->birthdayAgenda('2026-09-07',0)[0]['id']===$sep,'birthday today is included');
check(count($own->birthdayAgenda('2026-09-05'))===1,'own birthday list is scoped');
check($other->birthdayAgenda('2026-09-05')[0]['id']===$foreign,'birthday tenant boundary');
denied(fn()=>$r->birthdayAgenda('2026-02-30'),'invalid birthday reference date denied');
check(Registry::dateAfterMonths('2020-02-29',12)==='2021-02-28','year anniversary clamps leap day');
check(Registry::dateAfterMonths('2024-01-31',1)==='2024-02-29','month anniversary clamps to leap-month end');
check(Registry::dateAfterMonths('2021-01-31',1)==='2021-02-28','month anniversary avoids March overflow');
$ann=$r->anniversaries('2026-09-01','2026-09-30');check(count($ann)===1&&$ann[0]['id']===$sep&&$ann[0]['anniversary']==='10 Jahre','anniversary uses configured duration and membership entry');
$settings=$r->anniversaryRules();check(count($settings['rules'])===8&&$settings['version']===0,'default anniversary rules require no read-time mutation');
$rules=Registry::rulesFromForm(['First month','Decade',''],['1','10',''],['months','years','years']);check($rules===[['name'=>'First month','months'=>1],['name'=>'Decade','months'=>120]],'months and years convert without retaining empty form row');
$r->saveAnniversaryRules($rules,0);check($r->anniversaryRules()['version']===1&&count($r->anniversaryRules()['rules'])===2,'custom anniversary rules persist');
check($other->anniversaryRules()['version']===0,'anniversary rules cannot cross clubs');
denied(fn()=>$colleague->saveAnniversaryRules([],0),'stale anniversary settings conflict rejected');
denied(fn()=>$own->saveAnniversaryRules([],1),'member cannot change club anniversary rules');
denied(fn()=>$r->saveAnniversaryRules([['name'=>'Bad','months'=>0]],1),'zero duration rejected');
denied(fn()=>$r->saveAnniversaryRules([['name'=>'One','months'=>12],['name'=>'Duplicate','months'=>12]],1),'duplicate anniversary durations rejected');
denied(fn()=>Registry::rulesFromForm(['X'],['1.5'],['years']),'fractional anniversary duration rejected');
denied(fn()=>Registry::rulesFromForm(['X'],[],[]),'misaligned settings arrays rejected');
check($r->anniversaries('2026-09-01','2026-09-30','missing')===[],'anniversary search narrows results');
$member=$r->memberships($sep)[0];$r->endMembership($member['id'],1,'2026-09-04');check($r->anniversaries('2026-09-01','2026-09-30')===[],'former membership is excluded from upcoming jubilees');
$r->addMembership($sep,'rejoined','aktiv','2026-09-05');check($r->anniversaries('2026-09-01','2026-09-30')[0]['starts_on']==='2016-09-08','multiple memberships use earliest entry per MW-O012');
$part=static fn(string $name,callable $read)=>$read();
$dashboard=static fn(Registry $viewer)=>$viewer->dashboardFigures('2026-09-05','2026-09-01','2026-09-30',$part);
$db->prepare("INSERT INTO actors(id,club_id,role,contact_id,active) VALUES('second-login','a','member',?,1),('inactive-login','a','member',?,0)")
    ->execute([$sep,$jan]);
check($dashboard($r)['members']['linked']===1 && $dashboard($own)['members']['linked']===1,
    'multiple logins count a person once and inactive logins do not count');
foreach(['manager'=>$r,'personal'=>$own,'other club'=>$other] as $access=>$viewer){
    $figures=$dashboard($viewer);
    check($figures['members']===$viewer->memberOverview('2026-09-05')
        && $figures['birthdays']===array_slice($viewer->birthdayAgenda('2026-09-05'),0,3)
        && $figures['anniversaries']===array_slice($viewer->anniversaries('2026-09-01','2026-09-30'),0,3),
        'dashboard respects '.$access.' scope and first entry after rejoining');
}
// Historical imports can have several periods with the same starting day.
// The smaller ID supplies the precision, the larger ID the current status.
$tied=person($other,'Same day','1991-09-05');
$ended=person($other,'Ended','1980-09-05');
$db->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on,ends_on,starts_precision) VALUES
    ('tie-z','b',?,'current','passiv','2016-09-06',NULL,'day'),
    ('tie-a','b',?,'old','ehemalig','2016-09-06','2016-09-06','year'),
    ('ended','b',?,'former','ehemalig','2016-09-07','2025-02-28','day')")
    ->execute([$tied,$tied,$ended]);
$figures=$dashboard($other);
check($figures['members']===$other->memberOverview('2026-09-05') && $figures['members']['passive']===1
    && $figures['birthdays']===array_slice($other->birthdayAgenda('2026-09-05'),0,3)
    && $figures['anniversaries']===[],
    'dashboard keeps former end dates, latest number and status and excludes year-only first entries');
$db->exec("UPDATE memberships SET starts_precision='day' WHERE club_id='b' AND id='tie-a'");
$figures=$dashboard($other);
check($figures['anniversaries']===$other->anniversaries('2026-09-01','2026-09-30')
    && array_column($figures['anniversaries'],'id')===[$tied],
    'a precise first entry restores the anniversary even when a previous period has an end date');
denied(fn()=>$dashboard(new Registry($db,'fin')),'no access to dashboard membership history through finance role');
$writer=\Kulturhus\Verein\Tests\MySqlFixture::existing(\Kulturhus\Verein\Tests\MySqlFixture::dsn($db));
$writer->beginTransaction();
try{
    $writer->exec("UPDATE anniversary_settings SET rules='[]' WHERE club_id='a'");
    $errors=[];
    $safePart=static function(string $name,callable $read)use(&$errors){
        try{return $read();}catch(DomainException $e){$errors[$name]=$e->getCode();return null;}
    };
    $partial=$r->dashboardFigures('2026-09-05','2026-09-01','2026-09-30',$safePart);
    check($errors===['anniversaries'=>503] && $partial['anniversaries']===[] && !$partial['default_anniversaries']
        && $partial['birthdays']===array_slice($r->birthdayAgenda('2026-09-05'),0,3)
        && $partial['members']===$r->memberOverview('2026-09-05'),'locked rules isolate the affected panel and never expose uncommitted settings');
    check($dashboard($other)['default_anniversaries'],'a different club can still read default anniversaries');
}finally{$writer->rollBack();}
$other->saveAnniversaryRules([],0);
foreach(['2','10','12','1','7','9'] as $name)person($other,$name,'1992-09-05');
$figures=$dashboard($other);
check($figures['birthdays']===array_slice($other->birthdayAgenda('2026-09-05'),0,3)
    && $figures['anniversaries']===[],'numeric contact labels and empty custom rules match the full agenda');
$db->exec("UPDATE anniversary_settings SET rules='broken' WHERE club_id='b'");
$errors=[];
$partial=$other->dashboardFigures('2026-09-05','2026-09-01','2026-09-30',static function(string $name,callable $read)use(&$errors){
    try{return $read();}catch(Throwable $e){$errors[]=$name;return null;}
});
check($errors===['anniversaries'] && $partial['members']===$figures['members'] && $partial['birthdays']===$figures['birthdays']
    && !$partial['default_anniversaries'] && $partial['anniversaries']===[],'damaged rules do not replace a private agenda with defaults');
$db->exec("UPDATE anniversary_settings SET rules='[]' WHERE club_id='b'");
$r->setFavourite($jan,true);$r->setFavourite($jan,true);check($r->favouriteIds()===[$jan],'repeated favourite action does not duplicate');
check($colleague->favouriteIds()===[],'favourites are personal even within same club');
denied(fn()=>$r->setFavourite($foreign,true),'foreign contact cannot be favourited');
denied(fn()=>$own->setFavourite($sep,true),'read-only member cannot write favourites');
check(count($r->favouriteContacts('January'))===1&&$r->favouriteContacts('September')===[],'favourite search uses current contact data');
$r->setFavourite($jan,false);check($r->favouriteContacts()===[],'removing favourite keeps profile');check($r->contact($jan)['id']===$jan,'favourite removal does not delete profile');
$db->exec("CREATE TRIGGER fail_overview_audit BEFORE INSERT ON audit_events FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test audit failure'; END");try{$r->setFavourite($jan,true);throw new RuntimeException('Expected audit failure');}catch(PDOException){}check($r->favouriteIds()===[],'favourite write rolls back with audit');
try{$r->saveAnniversaryRules([],1);throw new RuntimeException('Expected audit failure');}catch(PDOException){}check($r->anniversaryRules()['version']===1,'settings rollback includes version and rules');$db->exec('DROP TRIGGER fail_overview_audit');
$f=new Finance($db,'fin');$bank=$f->createAccount('Test bank','offline','100','2026-01-01');$cash=$f->createAccount('Test cash','cash','20','2026-01-01');$data=['kind'=>'donation','description'=>'Test','counterparty'=>'Test','amount'=>'30','category'=>'donations','document_date'=>'2026-08-01','due_date'=>'2026-08-01'];$don=$f->createEntry($data,bin2hex(random_bytes(16)));$exp=$f->createEntry(array_replace($data,['kind'=>'expense','amount'=>'10']),bin2hex(random_bytes(16)));$o=$f->overview('2026-08-01','2026-08-31');check($o['funds']===12000&&$o['projected']===14000,'projected balance includes open receivables less payables while funds stay separate');
$f->recordPayment($don,1,$bank,'2026-08-05');$paid=$f->overview('2026-08-01','2026-08-31');check($paid['funds']===15000&&$paid['projected']===14000,'settlement moves from receivables to cash without doubling projected balance');
$totals=Finance::entryTotals($f->entries());check($totals['income']===3000&&$totals['expense']===1000&&$totals['remaining']===1000&&$totals['net']===2000,'list totals reconcile all matching receipt amounts');$f->cancel($exp,1);check(Finance::entryTotals($f->entries())['expense']===0,'cancelled receipt excluded from list totals');
$db->exec("UPDATE actors SET active=0 WHERE id='manager'");denied(fn()=>$r->favouriteIds(),'favourite access revocation immediate');denied(fn()=>$r->anniversaryRules(),'anniversary settings access revocation immediate');
echo "$tests overview checks passed\n";
