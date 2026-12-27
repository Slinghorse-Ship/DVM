<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/Auth/WorkspaceAccess.php';
require_once dirname(__DIR__).'/src/Web/TaskHelp.php';
use Kulturhus\Verein\{Database,Finance,Permissions,WorkspaceAccess};
use Kulturhus\Verein\Web\TaskHelp;
use Kulturhus\Native\Chat\{Schema,Workspace};
use Kulturhus\Native\Shared\Access;
use Kulturhus\Native\Web\ChatView;

$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');
Database::migrate($db);
$db->exec("INSERT INTO clubs VALUES('a','Sample'),('b','Other');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES('manager','a','members',1),('other','b','members',1),('limited','a','member',0)");
$check=static function(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
};
$count=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
$finance=new Finance($db,'manager');
$pageSummary=static function()use($db,$finance,$check):array{
    $selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $db->beginPageRead();
    try{
        Permissions::actor($db,'manager');
        $before=$selects();
        $result=$finance->dashboardOverview('2025-01-01','2025-12-31');
        $check($selects()===$before+2,'one standalone schema check and one page read for monthly totals, funds and six account previews');
        return $result;
    }finally{$db->rollBack();}
};
$check($pageSummary()===$finance->dashboardOverview('2025-01-01','2025-12-31'),'empty account preview keeps zero totals');
(new Finance($db,'other'))->createAccount('Other','offline','50','2024-01-01');
for($i=0;$i<12;$i++)$ids[]=$finance->createAccount('Sample '.sprintf('%02d',$i),'offline','10','2024-01-01');
$finance->saveAccountSettings($ids[1],0,false,'',false,false);
$before=$count();$accounts=$finance->accounts();$cost=$count()-$before;
$check(count($accounts)===12&&$cost<20,'bounded settings reads for twelve own accounts');
foreach($accounts as $row){
    $single=$finance->accountSettings($row['id']);
    if(array_intersect_key($row,$single)!=$single)throw new RuntimeException('Account settings differ');
}
$summary=$finance->dashboardOverview('2025-01-01','2025-12-31');
$check($summary['overview']===$finance->overview('2025-01-01','2025-12-31')&&$summary['overview']['funds']===11000
    &&$summary['accounts_total']===12&&$summary['accounts']===array_slice($accounts,0,6),'dashboard totals exclude inactive and foreign accounts');
$check($pageSummary()===$summary,'account preview matches all active totals even without monthly postings');
$db->beginPageRead();
try{
    $selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $visible=$finance->paymentAccounts();
    $before=$selects();
    $finance->canRead();
    $permissionCost=$selects()-$before;
    $before=$selects();
    $check($finance->paymentAccounts()===$visible && count($visible)===11 && $selects()-$before===$permissionCost,
        'repeated reads check permissions and reuse only this page’s account balances');
    $check(count((new Finance($db,'other'))->paymentAccounts())===1,'account snapshot excludes other clubs');
}finally{$db->rollBack();}
// An open account edit must not block either dues list, even with pending deposits.
$db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint)
 VALUES(?,'a',?,'2025-01-01','Sample Person','Beitrag 2025',4800,'manual',?,?)")
    ->execute([bin2hex(random_bytes(16)),$ids[0],bin2hex(random_bytes(16)),hash('sha256','sample')]);
$committed=$finance->dashboardOverview('2025-01-01','2025-12-31');
$other=\Kulturhus\Verein\Tests\MySqlFixture::existing(\Kulturhus\Verein\Tests\MySqlFixture::dsn($db));
$db->exec('SET SESSION innodb_lock_wait_timeout=1');
$other->beginTransaction();
try{
    $other->exec("UPDATE finance_account_settings SET active=1 WHERE club_id='a'");
    $check($pageSummary()===$committed&&$committed['overview']['funds']===15800,'monthly totals and preview ignore an uncommitted activation');
    $db->beginPageRead();
    try{
        $fresh=$finance->paymentAccounts();
        $check($fresh!==$visible && array_column($fresh,'balance_cents','id')[$ids[0]]===5800,
            'a new page sees committed postings without leaking a pending activation');
        $check($finance->possibleDues($ids[0],'','2025',false)['total']===1 && $db->inTransaction(),
            'dues preview shares the authorized page while an account edit is still open');
        try{$finance->possibleDues($ids[1],'','2025',true);throw new RuntimeException('Pending account leaked on this page');}
        catch(DomainException){$check(true,'the preview refuses an uncommitted activation on this page');}
    }finally{$db->rollBack();}
    foreach([true,false] as $all){
        $due=$finance->possibleDues($ids[0],'','2025',$all);
        $check($due['total']===1&&!$db->inTransaction(),'dues preview reads committed accounts without a writer lock');
    }
    try{$finance->possibleDues($ids[1],'','2025',true);throw new RuntimeException('Pending activation leaked');}
    catch(DomainException){$check(true,'pending account activation remains invisible');}
}finally{$other->rollBack();}
foreach(['manager','limited'] as $actor){
    $access=new WorkspaceAccess($db,$actor);
    $full=Permissions::navigationRead(static fn()=>TaskHelp::prepare($access->forMenu(),true,true,[]));
    $index=Permissions::navigationRead(static fn()=>TaskHelp::prepare($access->forMenu(),true,true,[],true));
    $check(array_column($index['topics'],'title')===array_column($full['topics'],'title'),'visible help index preserved for '.$actor);
    foreach(array_keys(TaskHelp::TOPICS) as $topic){
        $article=Permissions::navigationRead(static fn()=>TaskHelp::prepare($access->forMenu(),true,true,['help_topic'=>$topic],true));
        $permitted=isset($full['topics'][$topic]);
        if($article['status']!==($permitted?200:403)||$article['selected']!==($full['topics'][$topic]??null)||count($article['topics'])>1)
            throw new RuntimeException('Unexpected help article '.$topic);
    }
}
$board = static fn() => \Kulturhus\Verein\BoardAccess::allowed($db,'limited');
$before=$count();
$decisions=Permissions::navigationRead(static function()use($board):array{
    return array_map(static fn()=>$board(),range(1,25));
});
$check(!array_filter($decisions) && $count()-$before<8,'repeated negative board checks share a single menu result');
$db->exec("INSERT INTO admission_board(club_id,actor_id,office,enabled,version) VALUES('a','limited','1. Vorstand',1,1)");
$check(Permissions::navigationRead(static fn()=>[$board()])===[true],'fresh menu picks up newly granted office');
$db->exec("DELETE FROM admission_board WHERE actor_id='limited'");
$check(!$board(),'board revocation immediately visible after menu');
$db->exec("INSERT INTO contacts(id,club_id,kind,name) VALUES('fav','a','person','Sample');
    INSERT INTO processwire_identities(pw_user_id,actor_id,enabled) VALUES(11,'limited',0)");
$actorSelects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$before=$actorSelects();
try{
    Permissions::actor($db,'limited');
    throw new RuntimeException('Disabled ProcessWire binding accepted');
}catch(DomainException $error){
    $check($error->getMessage()==='Kontozuordnung gesperrt.' && $actorSelects()===$before+1,
        'one current actor statement rejects a disabled identity binding');
}
$db->exec("UPDATE processwire_identities SET enabled=1 WHERE actor_id='limited'");
$db->beginTransaction();
try{
    $before=$actorSelects();
    $role=Permissions::actor($db,'limited');
    $check($role['id']==='limited' && !array_key_exists('_binding_enabled',$role) && $actorSelects()===$before+1,
        'a re-enabled identity shares the current role read without exposing binding flags');
    $other->exec('START TRANSACTION');
    try{
        $other->query("SELECT enabled FROM processwire_identities WHERE actor_id='limited' FOR UPDATE NOWAIT");
        throw new RuntimeException('Identity row not locked');
    }catch(PDOException $failure){
        $check((int)($failure->errorInfo[1]??0)===3572,'role read keeps the current identity protected until transaction end');
    }finally{$other->rollBack();}
}finally{$db->rollBack();}
$other->exec("UPDATE processwire_identities SET enabled=0 WHERE actor_id='limited'");
$directory=new \Kulturhus\Verein\ClubChat($db,'manager');
$before=$count();$available=array_column($directory->directory(),'id');$directoryCost=$count()-$before;
$check(in_array('manager',$available,true)&&!in_array('other',$available,true)&&!in_array('limited',$available,true),'chat excludes foreign and disabled accounts');
$workflows = new \Kulturhus\Verein\ManagerDocumentWorkflows($db,'manager');
$before=$count();
$check($workflows->allows(true),'own signature menu checks a valid account');
$menuCost=$count()-$before;
for($i=0;$i<30;$i++)$db->exec("INSERT INTO actors(id,club_id,role) VALUES('reader$i','a','member')");
$before=$count();$expanded=$directory->directory();
$check(count($expanded)===count($available)+30&&$count()-$before<=$directoryCost+1,'chat directory query count remains bounded');
$before=$count();
$check($workflows->allows(true) && $count()-$before===$menuCost,'signature menu query count is independent of club size');
$db->exec("INSERT INTO actors(id,club_id,role) VALUES('editor-only','a','editor')");
$check(!(new \Kulturhus\Verein\ManagerDocumentWorkflows($db,'editor-only'))->allows(true),'editor cannot open personal signatures');
$signers=array_column($workflows->signatures->members(),'id');
$check(in_array('reader29',$signers,true) && !array_intersect(['limited','editor-only','other'],$signers),'full signature directory keeps club, role and binding filters');
$registry=new \Kulturhus\Verein\Registry($db,'manager');
$other->beginTransaction();
try{
    $registry->setFavourite('fav',true);
    $check($registry->favouriteIds()===['fav']&&!$db->inTransaction(),'independent preference does not wait on a different writer');
    $before=$count();
    Permissions::lockedRead($db,'manager',static function()use($db,$check):void{
        for($i=0;$i<35;$i++)Permissions::actor($db,'manager');
        $check(Permissions::actor($db,'other')['club_id']==='b','dashboard principal is actor specific');
    });
    $check($count()-$before<12&&!$db->inTransaction(),'one locked dashboard principal for repeated checks');
}finally{$other->rollBack();}
$db->beginTransaction();
try{$registry->setFavourite('fav',false);}finally{$db->rollBack();}
$check($registry->favouriteIds()===['fav'],'nested preference respects outer rollback');
try{
    Permissions::lockedRead($db,'manager',static function()use($db):void{
        $db->exec("UPDATE actors SET active=0 WHERE id='manager'");
    });
    throw new RuntimeException('Unexpected dashboard write');
}catch(PDOException $error){$check((int)$error->errorInfo[1]===1792&&!$db->inTransaction(),'dashboard is read only even on failure');}
$db->exec("UPDATE actors SET active=0 WHERE id='manager'");
try{Permissions::actor($db,'manager');throw new RuntimeException('Actor leaked after rollback');}
catch(DomainException){$check(true,'dashboard failure never caches a revoked actor');}
$db->exec("UPDATE actors SET active=1 WHERE id='manager'");
$assets=\Kulturhus\Native\Integration\Assets::class;
foreach(['members','dashboard','finance','inventory','documents','portal','minutes'] as $route){
    $tags=$assets::tags($route);
    $check(!str_contains($tags,'native-image-studio.js')&&!str_contains($tags,'native-video-studio.js')
        &&!str_contains($tags,'native-typed-fields.js')&&str_contains($tags,'native-chat.js'),'office view keeps chat without editorial studios '.$route);
}
$check(str_contains($assets::tags('website'),'native-image-studio.js')&&str_contains($assets::tags('website'),'native-video-studio.js'),'editor still loads both studios');
\Kulturhus\Native\TestSupport::seed($db);Schema::install($db);
$editor=new Access($db,'editor');$chat=new Workspace($db,$editor);
$room=$chat->create('Sample chat',['admin']);
$chat->send($room['id'],'Synthetic message',bin2hex(random_bytes(16)));
$view=new ChatView($db,new Access($db,'admin'),sys_get_temp_dir());
$badge=$view->status('',['chat_badge'=>'1']);
$check($badge===['actor_id'=>'admin','unread_total'=>1]&&$badge['unread_total']===$view->status()['unread_total'],'badge returns only the current unread count and actor');
$other->beginTransaction();
try{
    $reader=new Workspace($db,new Access($db,'admin'));
    $reader->markRead($room['id'],999);
    $reader->markRead($room['id'],0);
    $check($view->status('',['chat_badge'=>'1'])['unread_total']===0,'chat read position advances monotonically under a separate writer');
}finally{$other->rollBack();}
$db->exec("DELETE FROM native_grants WHERE actor_id='admin' AND module='chat' AND capability='read'");
try{$view->status('',['chat_badge'=>'1']);throw new RuntimeException('Revoked badge allowed');}
catch(DomainException){$check(true,'revoked chat access immediately stops badge reads');}
