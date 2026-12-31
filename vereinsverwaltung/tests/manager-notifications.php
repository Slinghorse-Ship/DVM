<?php declare(strict_types=1);
require_once __DIR__.'/support/reviewed-document-share.php';
/** Real source services, isolated native MySQL, local callback only. Never mail/push providers. */
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\{Database,Registry,Settings,SettingsSchema,Finance,Documents,PortalDocuments,VolunteerForm,ContributionInvoices,ManagerNotifications as N,PushNotifications};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS $label\n";}
function denied(callable $fn,string $label):void{try{$fn();}catch(DomainException){check(true,$label);return;}throw new RuntimeException($label);}
$q=static function(string $sql,array $args=[])use($db){$s=$db->prepare($sql);$s->execute($args);return $s;};
$key=static fn()=>bin2hex(random_bytes(16));
$db->exec("INSERT INTO clubs VALUES('a','Synthetic A'),('b','Synthetic B');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin','a','members',1),('foreign','b','members',1),('reader','a','member',0)");
$settings=new Settings($db,'admin');$registry=new Registry($db,'admin');$finance=new Finance($db,'admin');$docs=new Documents($db,'admin');
$role=$settings->saveRole('',0,['name'=>'Synthetic finance read','finance_access'=>'read','members_access'=>'none','inventory_access'=>'none','documents_access'=>'none','loans_access'=>'none','settings_access'=>false]);$settings->assignRole('reader',$role,0);
$people=[];foreach(['one','two'] as $actor){$people[$actor]=$registry->saveContact(null,0,'person','Synthetic '.$actor,'shared@example.invalid',"Testweg 1\n12345 Musterstadt");$registry->addMembership($people[$actor],'SYN-'.$actor,'aktiv','2025-01-01');$q("INSERT INTO actors(id,club_id,role,contact_id) VALUES(?,'a','member',?)",[$actor,$people[$actor]]);}
$sub=static function(string $actor):array{return ['endpoint'=>'https://fcm.googleapis.com/fcm/send/synthetic-'.$actor,'keys'=>['p256dh'=>rtrim(strtr(base64_encode("\x04".str_repeat("\x00",64)),'+/','-_'),'='),'auth'=>rtrim(strtr(base64_encode(str_repeat('a',16)),'+/','-_'),'=')]];};
foreach(['admin','reader','one','two','foreign'] as $actor)(new PushNotifications($db,$actor))->save($sub($actor));
$prefs=static fn($actor)=>new N($db,$actor);
check($prefs('admin')->state()['selected']===['chat'],'legacy chat stays enabled while other topics default off');
denied(fn()=>$prefs('one')->save(['invoices'],0),'ordinary member cannot subscribe to finance');
$prefs('admin')->save(['invoices','payments','events'],0);$prefs('reader')->save(['invoices','payments'],0);foreach(['one','two'] as $actor)$prefs($actor)->save(['documents','contributions','events'],0);$prefs('foreign')->save(['invoices','payments'],0);
denied(fn()=>$prefs('admin')->save([],0),'stale preference version rejected');
check($prefs('admin')->state()['version']===1,'stale preferences unchanged');
// Four local devices, including two members with separate document subscriptions.
$db->beginTransaction();
try{
    $sameActor=static function(string $actor)use($db):bool{
        $full=\Kulturhus\Verein\Permissions::actor($db,$actor);
        $notice=\Kulturhus\Verein\Permissions::documentNoticeActor($db,$actor);
        ksort($full);ksort($notice);
        return $full===$notice;
    };
    check($sameActor('one')&&$sameActor('reader')&&$sameActor('admin'),'device reads preserve the full member, assigned and superuser roles');
    $q("UPDATE actors SET role='editor' WHERE id='two'");
    check($sameActor('two'),'editor restrictions are identical in the device read');
    $q("UPDATE actors SET role='member' WHERE id='two'");
    $reads=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $before=$reads();
    N::documentAvailable($db,'a','own-personal-notice',$people['one']);
    $cost=$reads()-$before;
    $queue=static fn()=>$q("SELECT s.actor_id FROM manager_push_deliveries d JOIN push_subscriptions s ON s.id=d.subscription_id
        JOIN manager_notifications n ON n.id=d.notification_id WHERE n.club_id='a' AND n.topic='documents' ORDER BY s.actor_id")->fetchAll(PDO::FETCH_COLUMN);
    check($cost>0&&$cost<=7&&$queue()===['one'],'personal document checks four devices and reads details only for its recipient');
    N::documentAvailable($db,'a','own-personal-notice',$people['one']);
    $prefs('two')->save([],1);
    N::documentAvailable($db,'a','own-other-notice',$people['two']);
    check($queue()===['one'],'personal document replay and a fresh opt-out create no additional deliveries');
}finally{$db->rollBack();}
$calls=[];$send=static function($subscription,$payload)use(&$calls){$calls[]=['actor'=>substr($subscription['endpoint'],strrpos($subscription['endpoint'],'-')+1),'payload'=>json_decode($payload,true,8,JSON_THROW_ON_ERROR)];return 'sent';};
$drain=static function()use($db,$send,&$calls):array{$calls=[];N::dispatch($db,$send);usort($calls,static fn($a,$b)=>[$a['actor'],$a['payload']['type']]<=>[$b['actor'],$b['payload']['type']]);return $calls;};
$pdf="%PDF-1.4\nSynthetic only";
$upload=static fn($title)=>$docs->upload('synthetic.pdf',$pdf,['title'=>$title,'kind'=>'receipt','scope'=>'finance','document_date'=>'2026-09-01','links'=>[]],$key());
$doc=$upload('Private synthetic title');$sent=$drain();check(count($sent)===2&&array_column($sent,'actor')===['admin','reader'],'real receipt upload notifies only opted-in own-club finance actors');
check($sent[0]['payload']===['type'=>'invoices'],'payload contains no document title, ID or amount');N::invoiceReceived($db,'a',$doc);check($drain()===[],'same original invoice does not replay');
$rollbackBefore=(int)$q('SELECT COUNT(*) FROM manager_notifications')->fetchColumn();
denied(fn()=>$docs->uploadMany([['name'=>'first.pdf','bytes'=>$pdf],['name'=>'second.pdf','bytes'=>$pdf,'folder'=>'nonexistent-folder']],['title'=>'Atomic synthetic batch','kind'=>'receipt','scope'=>'finance','document_date'=>'2026-09-01','links'=>[]],$key()),'second failed upload aborts actual multi-document batch');
check((int)$q('SELECT COUNT(*) FROM manager_notifications')->fetchColumn()===$rollbackBefore&&$drain()===[],'first successful upload hook rolls back with failed batch');
$privateDoc=$docs->upload('protected.pdf',$pdf,['title'=>'Protected receipt','kind'=>'receipt','scope'=>'finance','document_date'=>'2026-09-01','links'=>['contact:'.$people['one']]],$key());
check((int)$q('SELECT COUNT(*) FROM manager_push_deliveries d JOIN manager_notifications n ON n.id=d.notification_id JOIN push_subscriptions s ON s.id=d.subscription_id WHERE n.source_id=? AND s.actor_id=?',[$privateDoc,'reader'])->fetchColumn()===0,'enqueue excludes finance-only reader from protected contact invoice');$drain();
$db->exec('START TRANSACTION');N::eventPublished($db,'a','rolled-back',date('c',time()+86400));$db->exec('ROLLBACK');check(!$q("SELECT 1 FROM manager_notifications WHERE source_id='rolled-back'")->fetchColumn(),'notification creation follows outer rollback');
$hidden=$upload('Restricted invoice');$q("UPDATE documents SET scopes='[\"finance\",\"members\"]' WHERE id=?",[$hidden]);$sent=$drain();check(array_column($sent,'actor')===['admin'],'dispatch rechecks all document scopes, not only finance');
$doc=$upload('Role revoked before dispatch');$noFinance=$settings->saveRole('',0,['name'=>'Synthetic no finance','finance_access'=>'none','members_access'=>'none','inventory_access'=>'none','documents_access'=>'none','loans_access'=>'none','settings_access'=>false]);$settings->assignRole('reader',$noFinance,1);$sent=$drain();check(array_column($sent,'actor')===['admin'],'finance role loss cancels queued hints');
$settings->assignRole('reader',$role,2);
$doc=$upload('Optout before dispatch');$prefs('reader')->save([],1);$sent=$drain();check(array_column($sent,'actor')===['admin'],'opt-out cancels pending deliveries');$prefs('reader')->save(['invoices','payments'],2);N::invoiceReceived($db,'a',$doc);check($drain()===[],'later opt-in never replays prior events');
$doc=$upload('Broken subscription');$q("UPDATE push_subscriptions SET subscription='null' WHERE actor_id='admin'");$sent=$drain();check(array_column($sent,'actor')===['reader'],'scalar subscription cancels safely without blocking another valid device');(new PushNotifications($db,'admin'))->save($sub('admin'));
$doc=$upload('Uncertain send');$calls=[];$attempts=0;N::dispatch($db,static function()use(&$attempts){++$attempts;throw new RuntimeException('Uncertain synthetic transport');});check($attempts===2,'each pending delivery attempted once');check($drain()===[],'uncertain outcomes are not automatically retried');
$doc=$upload('Interrupted send');$q("UPDATE manager_push_deliveries SET state='sending',updated_at=? WHERE state='pending'",[gmdate('c',time()-1000)]);check($drain()===[],'stale in-flight deliveries become uncertain without replay');
$doc=$upload('Invalid endpoint');$invalid=$sub('admin');$invalid['endpoint']='https://127.0.0.1/private';$q('UPDATE push_subscriptions SET subscription=? WHERE actor_id=?',[json_encode($invalid),'admin']);$sent=$drain();check(array_column($sent,'actor')===['reader'],'invalid stored endpoint never reaches transport');(new PushNotifications($db,'admin'))->save($sub('admin'));
$shared=$docs->upload('personal.pdf',$pdf,['title'=>'Personal synthetic document','kind'=>'other','scope'=>'members','document_date'=>'2026-09-01','links'=>[]],$key());
$portal=new PortalDocuments($db,'admin');ownReviewedDocumentShare($portal,$docs,$shared,$people['one'],true);$sent=$drain();check(array_column($sent,'actor')===['one'],'actual portal share targets contact ID, not matching email');ownReviewedDocumentShare($portal,$docs,$shared,$people['one'],true);check($drain()===[],'same shared revision does not duplicate');
ownReviewedDocumentShare($portal,$docs,$shared,$people['two'],true);ownReviewedDocumentShare($portal,$docs,$shared,$people['two'],false);check($drain()===[],'revoked share cancels before delivery');
$newdoc=$docs->upload('personal2.pdf',$pdf,['title'=>'Second personal document','kind'=>'other','scope'=>'members','document_date'=>'2026-09-01','links'=>[]],$key());ownReviewedDocumentShare($portal,$docs,$newdoc,$people['two'],true);$q('UPDATE contacts SET archived_at=? WHERE id=?',[gmdate('c'),$people['two']]);check($drain()===[],'archived contact receives no pending own-document hint');$q('UPDATE contacts SET archived_at=NULL WHERE id=?',[$people['two']]);
$starts=date('c',time()+86400);N::eventPublished($db,'a','new-event',$starts);$moved=date('c',time()+172800);N::eventRescheduled($db,'a','new-event',$moved);check($q("SELECT starts_at FROM manager_notifications WHERE source_id='new-event'")->fetchColumn()===$moved,'reschedule updates pending event date exactly');$before=(int)$q('SELECT COUNT(*) FROM manager_notifications')->fetchColumn();N::eventRescheduled($db,'a','never-published',$moved);check((int)$q('SELECT COUNT(*) FROM manager_notifications')->fetchColumn()===$before,'rescheduling does not create a new publication notification');N::eventRemoved($db,'a','new-event');check($drain()===[],'removed published event cancels pending hints');
$bank=$finance->createAccount('Synthetic bank','offline','0','2026-01-01');
$transaction=$finance->createTransaction(['account'=>$bank,'booked_on'=>'2026-09-01','direction'=>'income','amount'=>'5','description'=>'No reference'],$key());$sent=$drain();check(count($sent)===2&&$sent[0]['payload']===['type'=>'payments'],'actual transaction creation queues payment hints');
$entry=$finance->createAnnualContribution($people['one'],2026,'');$invoices=new ContributionInvoices($db,'admin');$draft=$invoices->issue($entry);check($draft['state']==='draft'&&$drain()===[],'incomplete contribution draft sends no document notification');
$amount=$finance->entry($entry)['amount_cents'];$part=intdiv($amount,2);$pay=$finance->createTransaction(['account'=>$bank,'booked_on'=>'2026-09-01','direction'=>'income','amount'=>Finance::decimal($amount),'description'=>'Another unreferenced payment'],$key());$drain();$finance->allocate($pay,1,$entry,1,Finance::decimal($part),$key());check($drain()===[],'partial allocation sends no fully-paid contribution hint');$finance->allocate($pay,2,$entry,2,Finance::decimal($amount-$part),$key());check($drain()===[],'fully paid draft still sends no issued contribution hint');
$settings->save('club',array_replace(SettingsSchema::defaults('club'),['name'=>'Synthetic Club','street'=>'Testweg 1','postcode'=>'12345','city'=>'Musterstadt']),0);$settings->save('bank',array_replace(SettingsSchema::defaults('bank'),['account_id'=>$bank,'holder'=>'Synthetic Club','iban'=>'DE89370400440532013000']),0);
$issued=$invoices->issue($entry);$sent=$drain();check($issued['state']==='issued'&&count($sent)===2&&array_unique(array_column($sent,'actor'))===['one'],'issuing paid draft sends own document and full-payment hints only to recipient');
$portalFile=(new PortalDocuments($db,'one'))->file($issued['document_id']);check($portalFile['bytes']===$docs->file($issued['document_id'])['bytes'],'portal downloads issued latest revision instead of older draft');$invoices->issue($entry);check($drain()===[],'repeated issuance does not repeat notifications');
$older=$finance->createAnnualContribution($people['one'],2025,'');$invoices->issue($older);$drain();
$olderAmount=$finance->entry($older)['amount_cents'];$olderHalf=intdiv($olderAmount,2);$olderTx=$finance->createTransaction(['account'=>$bank,'booked_on'=>'2026-09-01','direction'=>'income','amount'=>Finance::decimal($olderAmount),'description'=>'Synthetic unassigned old contribution'],$key());$drain();
$finance->allocate($olderTx,1,$older,1,Finance::decimal($olderHalf),$key());check($drain()===[],'already issued invoice receives no paid notification for partial settlement');
$finance->allocate($olderTx,2,$older,2,Finance::decimal($olderAmount-$olderHalf),$key());$sent=$drain();check(count($sent)===1&&$sent[0]===['actor'=>'one','payload'=>['type'=>'contributions']],'final partial allocation of issued invoice sends exactly one own paid hint');
$volunteer=(new VolunteerForm($db,'admin'))->save($people['one'],['first_name'=>'Synthetic','last_name'=>'One','birthday'=>'1980-01-01','street'=>'Testweg 1','city'=>'12345 Musterstadt'],false,$key());$sent=$drain();check(array_column($sent,'actor')===['one']&&$sent[0]['payload']===['type'=>'documents'],'actual volunteer form creation notifies only its recipient');
$q("INSERT INTO actors(id,club_id,role,minutes_access) VALUES('no-minutes','a','member','none')");denied(fn()=>$prefs('no-minutes')->save(['minutes'],0),'minutes opt-in requires actual protocol read permission');
check(!in_array('minutes',$prefs('one')->state()['selected'],true),'new minutes category is off by default');
foreach(['admin','one','foreign'] as $actor){$state=$prefs($actor)->state();$prefs($actor)->save([...$state['selected'],'minutes'],$state['version']);}
$minutes=new \Kulturhus\Verein\Minutes($db,'admin');$minutesData=['title'=>'Private synthetic meeting','meeting_on'=>'2026-09-01','source_kind'=>'editor','body_html'=>'<p>Private synthetic contents.</p>'];
$minute=$minutes->save('',0,$minutesData,$key());N::minutesAvailable($db,'a',$minute);check($drain()===[],'draft protocol cannot notify even through direct API');
$minutes->transition($minute,1,'publish');$sent=$drain();check(count($sent)===2&&array_column($sent,'actor')===['admin','one']&&$sent[0]['payload']===['type'=>'minutes'],'actual first publication notifies opted-in own-club readers without content');
N::minutesAvailable($db,'a',$minute,2);check($drain()===[],'later revision cannot generate another publication hint');
$minutes->transition($minute,2,'withdraw');$minutes->transition($minute,3,'publish');check($drain()===[],'withdraw and republish never duplicate first publication');
$minute2=$minutes->save('',0,$minutesData+['unused'=>''], $key());$minutes->transition($minute2,1,'publish');$q("UPDATE actors SET minutes_access='none' WHERE id='one'");$sent=$drain();check(array_column($sent,'actor')===['admin'],'protocol read permission is rechecked before dispatch');$q("UPDATE actors SET minutes_access=NULL WHERE id='one'");
$minute3=$minutes->save('',0,$minutesData,$key());$minutes->transition($minute3,1,'publish');$minutes->transition($minute3,2,'withdraw');check($drain()===[],'withdraw immediately cancels pending protocol hints');
$devices=new PushNotifications($db,'one');
$second=$sub('second');
$devices->save($second);
$personal=static function(int $revision)use($db,$people,$shared):void{
    $db->beginTransaction();
    try{N::documentAvailable($db,'a',$shared,$people['one'],$revision);$db->commit();}
    catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
};
$personal(31);
check(array_column($drain(),'actor')===['one','second'],'every device of the document recipient receives its own hint');
$personal(32);
(new PushNotifications($db,'foreign'))->save($second);
check(array_column($drain(),'actor')===['one'],'moving a device to another club discards its queued personal hint');
$personal(33);
$devices->remove($sub('one')['endpoint']);
check($drain()===[],'removing the last own device cancels its personal queue');
$devices->save($sub('one'));
$personal(34);
$expired=0;
N::dispatch($db,static function()use(&$expired){++$expired;return 'expired';});
check($expired===1&&$devices->count()===0&&$drain()===[],'expired device is removed without replay');
check((int)$q('SELECT COUNT(*) FROM club_outbox')->fetchColumn()===0,'no mail queued');
check(\Kulturhus\Verein\Tests\MySqlFixture::integrity($db)==='ok'&&\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db)===[],'notification and source database integrity');
echo "$n manager notification checks passed; callbacks only, no providers\n";
