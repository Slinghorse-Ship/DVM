<?php declare(strict_types=1);

use Kulturhus\Verein\Finance\Contributions\ContributionRunRequests;

function ownContributionScale(PDO $db,callable $check,string $club,string $actor,array $input):void
{
    $db->beginTransaction();
    try{
        $contacts=$memberships=[];
        for($i=0;$i<260;++$i){
            $id=sprintf('bulk-%03d',$i);
            $contacts[]="('$id','$club','person','$id','$id@example.invalid','Weg 1')";
            $memberships[]="('m-$id','$club','$id','$id','aktiv','2025-01-01')";
        }
        $db->exec('INSERT INTO contacts(id,club_id,kind,name,email,address) VALUES '.implode(',',$contacts));
        $db->exec('INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES '.implode(',',$memberships));
        $db->exec("INSERT INTO member_families(club_id,id,name,payer_contact_id) VALUES('$club','bulk-family','Family','bulk-000')");
        $db->exec("INSERT INTO member_family_people VALUES('$club','bulk-000','bulk-family'),('$club','bulk-259','bulk-family')");
        $counter=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
        $requests=new ContributionRunRequests($db,$actor);
        $before=$counter();
        $review=$requests->prepare($input);
        $selects=$counter()-$before;
        $check($selects>0&&$selects<=30,'annual review across two groups stays within 30 selects');
        $session=[];
        $draft=['id'=>'test','review'=>$review,'previous'=>[['review'=>$review]]];
        \Kulturhus\Verein\Finance\Contributions\ContributionRunDraft::store($session,$draft);
        $saved=$session['general_settings_drafts']['test'];
        $check(!isset($saved['review']['source'])&&!isset($saved['previous'][0]['review']['source'])
            &&$saved['review']['hash']===$review['hash']&&$saved['review']['plan']===$review['plan'],
            'the private session keeps the review hash and preview without the financial proof');
        $ids=array_column($review['plan']['annual_candidates'],'contact_id');
        $check(count($ids)===259&&$ids[0]==='bulk-000'&&!in_array('bulk-259',$ids,true)
            &&array_keys($review['source']['annual'][0]['memberships'])===['bulk-000','bulk-259'],
            'family spanning two groups has one payer and both memberships in the proof');
        $db->exec("UPDATE memberships SET starts_on='2024-01-01' WHERE club_id='$club' AND contact_id='bulk-259'");
        $check($requests->prepare($input)['hash']!==$review['hash'],'a change to the final family member invalidates the first review');

        // Exercise actual issuance as well as the large preview. Keep eleven singles and one family.
        $db->exec("UPDATE memberships SET starts_on='2027-01-01' WHERE club_id='$club'
            AND contact_id BETWEEN 'bulk-012' AND 'bulk-258'");
        $review=$requests->prepare($input);
        $check(count($review['plan']['annual_candidates'])===12,'twelve annual payers include one family');
        $key=bin2hex(random_bytes(16));
        $before=$counter();
        $accepted=$requests->accept($input,$key,$review['hash'],true);
        $selects=$counter()-$before;
        $result=$accepted['result'];
        $check($result['created']===12&&$result['queued']===12&&!$result['errors']
            &&count($result['contributions'])===12&&count($result['deliveries'])===12,
            'all twelve fresh annual invoices retain their proofs and delivery orders');
        $check($selects>0&&$selects<=368,'annual approval including family, proofs and queue stays within 368 selects');
        $check($requests->accept($input,$key,$review['hash'],true)===$accepted,
            'lost response returns the identical twelve original invoices and orders');
        $check((int)$db->query("SELECT COUNT(DISTINCT entry_id) FROM member_dues_people WHERE club_id='$club'
            AND contact_id IN ('bulk-000','bulk-259') HAVING COUNT(*)=2")->fetchColumn()===1,
            'both family members share the one original annual invoice');

        $finance=new \Kulturhus\Verein\Finance($db,$actor);
        $originals=static fn()=>$db->query("SELECT document_id,revision,sha256,SHA2(bytes,256),snapshot FROM document_files WHERE club_id='$club' ORDER BY document_id,revision")->fetchAll(PDO::FETCH_NUM);
        $ledger=static fn()=>$db->query("SELECT id,number,amount_cents,request_key,version FROM finance_entries
            WHERE club_id='$club' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        $beforeReplay=$originals();
        $beforeLedger=$ledger();
        $family=$db->query("SELECT entry_id FROM member_dues_people WHERE club_id='$club' AND contact_id='bulk-000' AND year=2026")->fetchColumn();
        $check($family&&$finance->createAnnualContribution('bulk-000',2026,'bulk-family')===$family,
            'annual replay resolves both covered people to the same family invoice');
        $single=$db->query("SELECT entry_id FROM member_dues_people WHERE club_id='$club' AND contact_id='bulk-001' AND year=2026")->fetchColumn();
        $check($single&&$finance->createAnnualContribution('bulk-001',2026,'')===$single,
            'direct annual replay returns the same individual entry');
        $denied=false;
        try{(new \Kulturhus\Verein\Finance($db,'own-contribution-general'))->createAnnualContribution('bulk-001',2026,'');}
        catch(DomainException $failure){$denied=$failure->getMessage()==='Keine ausreichende Finanzberechtigung.';}
        $check($denied,'direct annual replay still requires finance write access');

        $foreignDenied=false;
        try{(new \Kulturhus\Verein\Finance($db,'own-contribution-foreign'))->createAnnualContribution('bulk-001',2026,'');}
        catch(DomainException $failure){$foreignDenied=$failure->getMessage()==='Beitragszahler nicht verfügbar oder archiviert.';}
        $check($foreignDenied&&$beforeLedger===$ledger()&&$beforeReplay===$originals(),
            'a different club cannot address this payer and replays preserve all ledger entries and originals');

        // Simulate conflicting records inside the enclosing rollback-only fixture.
        $db->exec("UPDATE member_dues_people SET entry_id='$single' WHERE club_id='$club' AND contact_id='bulk-002' AND year=2026");
        $conflict=false;
        try{$finance->createAnnualContribution('bulk-002',2026,'');}
        catch(DomainException $failure){$conflict=str_contains($failure->getMessage(),'bereits eine Beitragsforderung');}
        $check($conflict&&$beforeLedger===$ledger()&&$beforeReplay===$originals(),'conflicting annual assignment is rejected without changing original PDFs or snapshots');
    }finally{$db->rollBack();}
}

function ownContributionPdfBatch(array $document,callable $check):void
{
    $batch=new \Kulturhus\Verein\Documents\ContributionPdfBatch();
    try{
        $first=$batch->render($document);
        $document['recipient']='Second payer';
        $second=$batch->render($document);
        $check(str_starts_with($first,'%PDF-')&&str_starts_with($second,'%PDF-')&&$first!==$second,
            'each synthetic contribution produces a distinct complete PDF');
        $broken=$document;unset($broken['text']);
        $failed=false;
        try{$batch->render($broken);}catch(DomainException){$failed=true;}
        $check($failed&&str_starts_with($batch->render($document),'%PDF-'),
            'a failed renderer cannot shift the next PDF to the previous recipient');
    }finally{$batch->close();}
}

/** Change an invoice input on a second connection after the worker releases its read locks. */
function ownContributionStalePdf(PDO $other,string $actor,string $club,string $contact,string $entry,callable $check):void
{
    $config=\Kulturhus\Native\TestSupport::config();
    $database=(string)$other->query('SELECT DATABASE()')->fetchColumn();
    if($config['host']!=='127.0.0.1'||(int)$config['port']!==13371||$config['database']!==$database
        ||!preg_match('/\Akh_native_[a-f0-9]{24}\z/D',$database))throw new RuntimeException('Isolated contribution fixture required.');
    $worker=new class("mysql:host=127.0.0.1;port=13371;dbname=$database;charset=utf8mb4",
        $config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]) extends PDO {
        public ?Closure $afterRead=null;
        public function commit():bool
        {
            $result=parent::commit();
            if($callback=$this->afterRead){$this->afterRead=null;$callback();}
            return $result;
        }
    };
    $worker->afterRead=static function()use($other,$club,$contact):void{
        $update=$other->prepare("UPDATE contacts SET address='Changed test street 1' WHERE club_id=? AND id=?");
        $update->execute([$club,$contact]);
        if(!$update->rowCount())throw new RuntimeException('Missing synthetic payer.');
    };
    $stale=false;
    try{(new \Kulturhus\Verein\ContributionInvoices($worker,$actor))->issue($entry);}
    catch(DomainException $ex){if($ex->getCode()!==409)throw $ex;$stale=true;}
    $query=$other->prepare('SELECT COUNT(*) FROM contribution_invoices WHERE club_id=? AND entry_id=?');
    $query->execute([$club,$entry]);
    $check($stale&&!$worker->inTransaction()&&!(int)$query->fetchColumn(),
        'changed recipient between read and write prevents stale PDF issuance');
    $service=new \Kulturhus\Verein\ContributionInvoices($worker,$actor);
    $worker->afterRead=static function()use($other,$club,$contact):void{
        $update=$other->prepare("UPDATE memberships SET member_number='CHANGED-NUMBER' WHERE club_id=? AND contact_id=?");
        $update->execute([$club,$contact]);
        if($update->rowCount()!==1)throw new RuntimeException('Missing synthetic membership');
    };
    $stale=false;
    try{$service->issue($entry);}
    catch(DomainException $ex){if($ex->getCode()!==409)throw $ex;$stale=true;}
    $query->execute([$club,$entry]);
    $check($stale&&!$worker->inTransaction()&&!(int)$query->fetchColumn(),'changed membership prevents stale PDF issuance');

    $other->beginTransaction();
    try{
        $lock=$other->prepare('SELECT id FROM memberships WHERE club_id=? AND contact_id=? FOR UPDATE');
        $lock->execute([$club,$contact]);$lock->fetchAll();
        $busy=false;
        try{$service->issue($entry);}
        catch(PDOException $e){if(($e->errorInfo[1]??0)!==3572)throw $e;$busy=true;}
        $check($busy&&!$worker->inTransaction(),'locked membership prevents invoice read without waiting');
    }finally{$other->rollBack();}

    $worker->beginTransaction();
    try{
        $source=new ReflectionMethod($service,'source');
        $current=static fn()=>$source->invoke($service,['club_id'=>$club],$entry,false)['document']['values']['MITGLIEDSNUMMER'];
        $insert=$worker->prepare("INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES(?,?,?,?,'aktiv',?)");
        $legacy=$worker->prepare('SELECT * FROM memberships WHERE club_id=? AND contact_id=? ORDER BY starts_on DESC LIMIT 1 FOR SHARE NOWAIT');
        foreach(['2024-01-01','2025-01-01','2026-01-01'] as $start){
            $insert->execute(['test-'.$start,$club,$contact,'TEST-'.$start,$start]);
            $legacy->execute([$club,$contact]);
            $check($current()===$legacy->fetch()['member_number'],'invoice matches prior membership selection for '.$start);
        }
        $worker->prepare('DELETE FROM memberships WHERE club_id=? AND contact_id=?')->execute([$club,$contact]);
        $check($current()==='','invoice retains blank number without membership');
    }finally{$worker->rollBack();}
}

/** Actual approvals must retain the same proof as independent invoice reads. */
function ownContributionProofs(PDO $db,callable $check,string $club,string $actor,array $ids):void
{
    $service=new \Kulturhus\Verein\ContributionInvoices($db,$actor);
    $counter=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    $db->beginTransaction();
    try{
        $start=$counter();
        $proofs=$service->reviewProofs($club,$ids);
        $check(count($proofs)===count($ids)&&$counter()-$start<=16,'shared invoice folders and originals are read in groups');
        $exact=true;
        foreach($ids as $entry){
            $single=$service->currentOriginal($entry);
            $invoice=$single['invoice'];
            $file=['document_id'=>$invoice['document_id']]+$single['original']['file']+
                ['snapshot_sha256'=>hash('sha256',$single['file']['snapshot']),'draft'=>$single['snapshot']['draft']];
            if($proofs[$entry]!==compact('invoice','file'))$exact=false;
        }
        $check($exact,'bulk verification preserves every original invoice revision and digest');
    }finally{$db->rollBack();}
}
