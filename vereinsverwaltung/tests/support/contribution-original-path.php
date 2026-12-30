<?php declare(strict_types=1);
use Kulturhus\Native\{TestSupport,Shared\Db};
use Kulturhus\Verein\Documents;

/** Inspect a real issued original from two independent sessions. */
function checkContributionPath(PDO $db,string $entry,callable $check):void
{
    $club='own-list-club';
    $doc=Db::run($db,'SELECT document_id FROM contribution_invoices WHERE club_id=? AND entry_id=?',[$club,$entry])->fetchColumn();
    $reader=new Documents($db,'own-list-reader');
    $other=TestSupport::db();
    $id=Db::run($db,'SELECT folder_id FROM documents WHERE club_id=? AND id=?',[$club,$doc])->fetchColumn();
    $ids=[];
    while($id!==null&&count($ids)<31){
        $ids[]=$id;
        $id=Db::run($db,'SELECT parent_id FROM document_folders WHERE club_id=? AND id=?',[$club,$id])->fetchColumn();
    }
    $check(count($ids)===4&&$id===null,'issued annual original has four actual folder levels');
    $get=static fn()=>$reader->lockedFinancialHeads($club,[$doc])[$doc];
    $lock=static fn($id)=>Db::run($other,'SELECT id FROM document_folders WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$club,$id])->fetchColumn();
    $busy=static function(callable $read)use($check):void{
        try{$read();throw new RuntimeException('Missing financial folder lock');}
        catch(PDOException $e){$check((int)$e->errorInfo[1]===3572,'every financial ancestor participates in NOWAIT');}
    };
    $denied=static function(int $code)use($get,$check):void{
        try{$get();throw new RuntimeException('Invalid invoice path allowed');}
        catch(DomainException $e){$check($e->getCode()===$code,'changed ancestor rejected with the expected refusal');}
    };
    $db->beginTransaction();
    try{
        $count=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
        $before=$count();$original=$get();$reads=$count()-$before;
        $check($reads===3&&$original['document']['id']===$doc&&isset($original['file']['sha256']),
            'actor, original metadata and all four locked ancestors require three reads');
        $other->beginTransaction();
        try{foreach($ids as $folder)$busy(static fn()=>$lock($folder));}
        finally{$other->rollBack();}
    }finally{$db->rollBack();}
    foreach($ids as $folder){
        $other->beginTransaction();
        try{
            $check($lock($folder)===$folder,'rollback releases the ancestor');
            $db->beginTransaction();
            try{$busy($get);}finally{$db->rollBack();}
        }finally{$other->rollBack();}
    }
    $root=end($ids);
    $db->beginTransaction();
    try{
        Db::run($db,"UPDATE document_folders SET scope='members' WHERE club_id=? AND id=?",[$club,$root]);
        $denied(403);
        $db->exec("SAVEPOINT before_admission");
        Db::run($db,"UPDATE document_folders SET scope='finance',admission_only=1 WHERE club_id=? AND id=?",[$club,$root]);
        $denied(403);
        $db->exec("ROLLBACK TO SAVEPOINT before_admission");
        Db::run($db,"UPDATE document_folders SET scope='finance',parent_id=? WHERE club_id=? AND id=?",[$ids[0],$club,$root]);
        $denied(422);
        $parent=null;
        for($i=1;$i<=28;$i++){
            $key="test-financial-ancestor-$i";
            Db::run($db,"INSERT INTO document_folders(club_id,id,parent_id,name,scope) VALUES(?,?,?,?,'finance')",[$club,$key,$parent,$key]);
            $parent=$key;
            if(!in_array($i,[1,27,28],true))continue;
            Db::run($db,'UPDATE document_folders SET parent_id=? WHERE club_id=? AND id=?',[$parent,$club,$root]);
            if($i===28)$denied(422);
            else $check($get()===$original,'longer valid path preserves the issued file and document');
        }
    }finally{$db->rollBack();}
}
