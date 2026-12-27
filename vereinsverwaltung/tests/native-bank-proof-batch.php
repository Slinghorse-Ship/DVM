<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
require __DIR__.'/support/bank-group-fixture.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\{BankEvidence,BankImport};
$db=TestSupport::db();
ownBankGroupDatabase($db);
SchemaRegistry::install($db);
$db->exec("INSERT INTO clubs VALUES('own-list-club','Synthetic'),('foreign','Other');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES('own-list-admin','own-list-club','member',1)");
$actor='own-list-admin';
$club='own-list-club';
$service=new BankImport($db,$actor);
$expected=$otherLines=[];
for($i=0;$i<17;$i++){
    $case=ownBankGroupCase($db,$actor,"batch-$i",$i%2?'net-income':'split-income');
    $record=ownBankGroupObserve($db,$actor,$case)['record'];
    $reason='Synthetic verified group';
    $review=$service->groupPreview($record,$case['transactions'],$reason);
    $service->decideGroup($record,1,$case['transactions'],$reason,'',$review['hash'],true);
    $expected[$case['transactions'][0]]=$record;
    $otherLines[]=$case['transactions'][1];
}
$ids=array_reverse(array_keys($expected));
$selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
$measure=static function(bool $current)use($ids,$expected,$db,$club,$selects):array{
    $before=$selects();
    $start=hrtime(true);
    $result=BankEvidence::proofs($db,$club,[...$ids,$ids[0]],$current);
    $ms=(hrtime(true)-$start)/1e6;
    $queries=$selects()-$before;
    if(count($result)!==count($ids))throw new RuntimeException('Partial page');
    foreach($expected as $id=>$record){
        if(count($result[$id])!==1||$result[$id][0]['record_id']!==$record)throw new RuntimeException('Wrong group attribution');
    }
    echo json_encode(compact('current','ms','queries'))."\n";
    return [$result,$queries];
};
[$ordinary,$cost]=$measure(false);
if(BankEvidence::proofs($db,'foreign',$ids)!==[])throw new RuntimeException('Foreign proofs visible');
$db->beginTransaction();
try{
    [$locked,$lockedCost]=$measure(true);
    if($locked!==$ordinary)throw new RuntimeException('Locked proof differs');
    // Damage an unlisted component. Its selected sibling still needs the entire group.
    $q=$db->prepare('UPDATE finance_transactions SET cents=cents+1 WHERE club_id=? AND id=?');
    $q->execute([$club,end($otherLines)]);
    if($q->rowCount()!==1)throw new RuntimeException('Missing sibling');
    try{
        BankEvidence::proofs($db,$club,$ids,true);
        throw new RuntimeException('Damaged sibling was ignored');
    }catch(DomainException $e){if($e->getCode()!==409)throw $e;}
}finally{$db->rollBack();}
if(BankEvidence::proofs($db,$club,$ids)!==$ordinary)throw new RuntimeException('Rollback changed originals');
// A second connection can edit other groups in this club during confirmation.
// Every sibling of the selected group must remain locked until completion.
$other=TestSupport::db();
$other->beginTransaction();
$db->beginTransaction();
try{
    BankEvidence::proofs($db,$club,[array_key_first($expected)],true);
    $lock=$other->prepare('SELECT id FROM finance_transactions WHERE club_id=? AND id=? FOR UPDATE NOWAIT');
    $lock->execute([$club,$otherLines[1]]);
    if($lock->fetchColumn()!==$otherLines[1])throw new RuntimeException('Unrelated movement unavailable');
    $lock->closeCursor();
    try{
        $lock->execute([$club,$otherLines[0]]);
        throw new RuntimeException('Group sibling not locked');
    }catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==3572)throw $e;}
}finally{
    if($other->inTransaction())$other->rollBack();
    if($db->inTransaction())$db->rollBack();
}
if(max($cost,$lockedCost)>5)throw new RuntimeException('Proof reads grow per group');
echo "PASS grouped bank proofs, isolated tenants, complete originals and locking reads\n";
