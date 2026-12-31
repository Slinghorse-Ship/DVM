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
        // The second family member alone can block the payer. A later key can
        // override an apparently expired cutoff, even when JSON-escaped.
        $db->exec('SAVEPOINT annual_history');
        try{
            $history=$db->prepare("INSERT INTO club_settings VALUES(?,'dues_history',?,1,UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE payload=VALUES(payload)");
            $dues=new \Kulturhus\Verein\Finance($db,$actor);
            $bill=static fn(int $year)=>$dues->createAnnualContribution('bulk-000',$year,'bulk-family','2026-01-01');
            $prefix='{"basis":"club_statement","through":';
            $paid='"years":{"2025":["bulk-259"],"2026":["bulk-259"]}}';
            foreach([
                'current'=>[2026,'2026,'],
                'earlier'=>[2025,'2025,'],
                'overridden'=>[2026,'2025,"through":2026,'],
                'escaped'=>[2026,'2025,"thr\u006fugh":2026,'],
                'string'=>[2026,'"2026",'],
            ]as$case=>[$year,$cutoff]){
                $history->execute([$club,$prefix.$cutoff.$paid]);
                $denied=false;
                try{$bill($year);}catch(DomainException $e){$denied=str_contains($e->getMessage(),'laut Verein als bezahlt');}
                $check($denied,"$case declaration of a covered family member prevents a duplicate charge");
            }
            $history->execute([$club,$prefix.'2025,'.$paid]);
            $annual=$bill(2026);
            $history->execute([$club,$prefix.'2026,'.$paid]);
            $check($annual!==''&&$bill(2026)===$annual,'expired declaration permits one bill and later declaration preserves replay');
        }finally{$db->exec('ROLLBACK TO SAVEPOINT annual_history');}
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
        $source=$review['source']['rates'];
        $check(array_column($source,'membership_type')===['family','single'],'ordered raw family and individual rates are part of the review');
        $byType=array_column($source,null,'membership_type');
        $catalog=$db->prepare("UPDATE settings_catalog SET payload=JSON_SET(payload,'$.amount','137.29'),version=version+1 WHERE club_id=? AND id=?");
        $catalog->execute([$club,$byType['family']['id']]);
        $stale=false;
        try{$requests->accept($input,bin2hex(random_bytes(16)),$review['hash'],true);}
        catch(DomainException $e){if($e->getCode()!==409)throw $e;$stale=true;}
        $check($stale&&!(int)$db->query("SELECT COUNT(*) FROM finance_entries WHERE club_id='$club'")->fetchColumn(),
            'a changed family rate invalidates review before any invoice');
        $review=$requests->prepare($input);
        $byType=array_column($review['source']['rates'],null,'membership_type');
        $db->exec('SAVEPOINT test_inactive_rate');
        $db->prepare('UPDATE settings_catalog SET active=0 WHERE club_id=? AND id=?')->execute([$club,$byType['single']['id']]);
        $inactive=false;
        try{$requests->accept($input,bin2hex(random_bytes(16)),$review['hash'],true);}
        catch(DomainException $e){$inactive=str_contains($e->getMessage(),'aktiv sein');}
        $db->exec('ROLLBACK TO SAVEPOINT test_inactive_rate');
        $check($inactive,'inactive linked price still fails full validation');
        // Exercise the configured invoice path separately, retaining the
        // original default-section run below on exactly the same payers.
        $db->exec('SAVEPOINT configured_invoices');
        try{
            $settings=new \Kulturhus\Verein\Settings($db,'own-contribution-admin');
            $paper=\Kulturhus\Verein\SettingsSchema::defaults('paper');
            $paper['footer_left']='Own reviewed annual footer';
            $settings->save('paper',$paper,0);
            $texts=\Kulturhus\Verein\SettingsSchema::defaults('texts_contributions');
            $texts['invoice']['intro']='Own reviewed annual introduction';
            $settings->save('texts_contributions',$texts,0);
            $stale=false;
            try{$requests->accept($input,bin2hex(random_bytes(16)),$review['hash'],true);}
            catch(DomainException $e){if($e->getCode()!==409)throw $e;$stale=true;}
            $check($stale,'new invoice settings invalidate the previous approval');
            $configured=$requests->prepare($input);
            $configuredKey=bin2hex(random_bytes(16));
            $before=$counter();
            $run=$requests->accept($input,$configuredKey,$configured['hash'],true);
            $reads=$counter()-$before;
            $configuredReads=$reads;
            $check($reads>0&&$reads<=333&&$run['result']['created']===12&&$run['result']['queued']===12
                &&!$run['result']['errors'],'twelve configured annual invoices reuse locked settings within 333 selects');
            $check($reads<=321,'configured annual approval reads ledger and invoices within 321 selects');
            $check($reads<=305,'configured annual run reuses its locked offline account across twelve payers');
            $accountId=json_decode(array_column($configured['source']['settings'],'payload','section')['bank'],true,512,JSON_THROW_ON_ERROR)['account_id'];
            $editor=\Kulturhus\Native\TestSupport::db();
            $editor->beginTransaction();
            try{
                $busy=false;
                try{$editor->prepare('SELECT id FROM finance_accounts WHERE club_id=? AND id=? FOR UPDATE NOWAIT')->execute([$club,$accountId]);}
                catch(PDOException $e){if((int)$e->errorInfo[1]!==3572)throw $e;$busy=true;}
                $check($busy,'the selected account remains locked after the final nested invoice');
            }finally{$editor->rollBack();}
            $files=$db->query("SELECT snapshot,sha256,SHA2(bytes,256) AS actual FROM document_files
                WHERE club_id='$club' AND mime='application/pdf'")->fetchAll();
            $check(count($files)===12,'all configured invoices have an original PDF');
            foreach($files as $file){
                $doc=json_decode($file['snapshot'],true,512,JSON_THROW_ON_ERROR);
                $check($doc['payment_account_id']===$accountId,'each invoice uses the exact reviewed offline account');
                $check($file['actual']===$file['sha256']&&$doc['paper']['footer_left']===$paper['footer_left']
                    &&str_ends_with($doc['text']['intro'],$texts['invoice']['intro']),'issued PDF digest and reviewed invoice settings match');
            }
            $check($requests->accept($input,$configuredKey,$configured['hash'],true)===$run,
                'configured annual approval replays the original delivery orders');
        }finally{$db->exec('ROLLBACK TO SAVEPOINT configured_invoices');}
        $check($requests->prepare($input)['hash']===$review['hash'],'rolled back invoice settings leave the original review intact');

        // Use dated original invoices so all twelve are overdue on the review day.
        $db->exec('SAVEPOINT own_manual_reminders');
        try{
            $worker=new \Kulturhus\Verein\ContributionReminders($db,$actor);
            $january=$worker->run('2026-01-01',true,null,'2026-01-01');
            $check($january['created']===12&&$january['queued']===12&&!$january['errors'],
                'twelve issued invoices with one family prepare a separate reminder approval');
            $db->prepare("UPDATE contribution_deliveries SET status='sent',sent_at='2026-01-01T12:00:00Z'
                WHERE club_id=? AND type='invoice' AND status='pending'")->execute([$club]);
            $april=['data'=>['day'=>'2026-04-04']];
            $pending=$requests->prepare($april);
            $check(count($pending['plan']['reminders'])===12,'all twelve overdue invoices are eligible');
            $reminderKey=bin2hex(random_bytes(16));
            $approve=static fn()=>$requests->accept($april,$reminderKey,$pending['hash'],true);
            $start=$counter();
            $receipt=$approve();
            $reads=$counter()-$start;
            $check($reads>0&&$reads<=118&&$receipt['result']['queued']===12&&!$receipt['result']['errors'],
                "twelve manual reminders reuse funding schema checks within 118 selects ($reads)");
            $start=$counter();
            $check(\Kulturhus\Verein\PaymentFunding::available($db)&&$counter()-$start===1,
                'funding table scope ends before the enclosing transaction ends');
            $check($receipt['review']['hash']===$pending['hash']&&$approve()===$receipt
                &&!$requests->prepare($april)['plan']['reminders'],
                'the reviewed reminder receipt replays without another delivery');
        }finally{$db->exec('ROLLBACK TO SAVEPOINT own_manual_reminders');}

        $key=bin2hex(random_bytes(16));
        $before=$counter();
        $accepted=$requests->accept($input,$key,$review['hash'],true);
        $selects=$counter()-$before;
        $result=$accepted['result'];
        $check($result['created']===12&&$result['queued']===12&&!$result['errors']
            &&count($result['contributions'])===12&&count($result['deliveries'])===12,
            'all twelve fresh annual invoices retain their proofs and delivery orders');
        $check($selects>0&&$selects<=356,'annual approval including family, proofs and queue stays within 356 selects');
        $check($selects<=345,'annual approval combines single payer checks within 345 selects');
        $check($selects<=333,'annual approval with default settings reads ledger and invoices within 333 selects');
        $check($selects<=$configuredReads+12,'default paper and text need at most one fresh settings read per invoice beyond the configured run');
        $editor->beginTransaction();
        try{
            $busy=false;
            try{$editor->prepare('SELECT id FROM finance_accounts WHERE club_id=? AND id=? FOR UPDATE NOWAIT')->execute([$club,$accountId]);}
            catch(PDOException $e){if((int)$e->errorInfo[1]!==3572)throw $e;$busy=true;}
            $check($busy,'default paper and text retain the reviewed account lock through the final invoice');
        }finally{$editor->rollBack();}
        $check($accepted['review']['hash']===$review['hash']&&$accepted['review']['source']['rates']===$review['source']['rates'],
            'acceptance retains original rate order payloads and review hash');
        $kinds=['family'=>0,'single'=>0];
        foreach($db->query("SELECT amount_cents,notes FROM finance_entries WHERE club_id='$club'") as $entry){
            $notes=json_decode($entry['notes'],true,32,JSON_THROW_ON_ERROR);
            $type=$notes['family']?'family':'single';
            ++$kinds[$type];
            $raw=$byType[$type];
            $cents=$type==='family'?13729:\Kulturhus\Verein\Finance::cents(json_decode($raw['payload'],true,32,JSON_THROW_ON_ERROR)['amount']);
            $check((int)$entry['amount_cents']===$cents&&$notes['contribution_rate']===['id'=>$raw['id'],'version'=>(int)$raw['version'],'amount_cents'=>$cents],
                'annual entry retains reviewed rate identity version and cents for '.$type);
        }
        $check($kinds===['family'=>1,'single'=>11],'eleven individual rates and one family rate');
        $expired=false;
        try{$requests->ratesFor($db,$club,$actor);}catch(LogicException){$expired=true;}
        $check($expired&&$db->inTransaction(),'manual rate scope ends even inside a longer caller transaction');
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

    // A different issuer may commit while this job renders outside its transaction.
    $winner=null;
    $worker->afterRead=static function()use($other,$actor,$entry,&$winner):void{
        $winner=(new \Kulturhus\Verein\ContributionInvoices($other,$actor))->issue($entry);
    };
    $observed=$service->issue($entry);
    $check($winner!==null&&$winner['state']==='issued'&&$observed===$winner,
        'revalidation returns the exact concurrently issued invoice');
    $files=$other->prepare('SELECT COUNT(*) FROM document_files WHERE club_id=? AND document_id=?');
    $files->execute([$club,$winner['document_id']]);
    $check((int)$files->fetchColumn()===1,'competing issuance leaves one original PDF revision');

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
        $first=$service->currentOriginal($ids[0])['file'];
        // Synthetic history inside this rollback only. A later unrelated
        // action must not hide the most recent trash decision.
        $history=$db->prepare('INSERT INTO document_history(club_id,document_id,actor_id,action,version,happened_at,details)
            VALUES(?,?,?,?,?,UTC_TIMESTAMP(),?)');
        $document=$proofs[$ids[0]]['invoice']['document_id'];
        $history->execute([$club,$document,$actor,'trashed',2,'{}']);
        $history->execute([$club,$document,$actor,'viewed',3,'{}']);
        $blocked=false;
        try{$service->reviewProofs($club,$ids);}
        catch(DomainException $e){$blocked=$e->getCode()===409&&str_contains($e->getMessage(),'Papierkorb');}
        $check($blocked,'bulk proof rejects latest trash decision even with later unrelated history');
        $history->execute([$club,$document,$actor,'trash-restored',4,'{}']);
        $check($service->reviewProofs($club,$ids)===$proofs,'restoring one document preserves the entire ordered proof batch');
        // Each invalid revision exists only inside this rolled-back fixture.
        $revision=(int)$first['revision'];
        $insert=$db->prepare('INSERT INTO document_files(club_id,document_id,revision,name,mime,bytes,sha256,created_at,created_by,snapshot)
            VALUES(?,?,?,?,?,?,?,?,?,?)');
        foreach(['digest','prefix'] as $fault){
            $bytes=$first['bytes'];
            if($fault==='prefix')$bytes[0]='!';
            else $bytes[strlen($bytes)-1]=$bytes[strlen($bytes)-1]^"\x01";
            $digest=$fault==='prefix'?hash('sha256',$bytes):$first['sha256'];
            $insert->execute([$club,$first['document_id'],++$revision,$first['name'],$first['mime'],
                $bytes,$digest,$first['created_at'],$first['created_by'],$first['snapshot']]);
            $rejected=false;
            try{$service->reviewProofs($club,$ids);}
            catch(DomainException $e){
                $rejected=$e->getCode()===503&&$e->getMessage()==='Ursprüngliches Beitragsrechnungs-PDF bitte prüfen lassen.';
            }
            $check($insert->rowCount()===1&&$rejected,'locked batch refuses invalid original PDF '.$fault);
        }
    }finally{$db->rollBack();}
}
