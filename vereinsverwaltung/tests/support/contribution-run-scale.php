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
