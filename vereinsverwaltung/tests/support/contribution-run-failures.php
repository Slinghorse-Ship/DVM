<?php declare(strict_types=1);
use Kulturhus\Verein\{ContributionInvoices,ContributionReminders,ContributionMail,MailPolicy,Permissions};
use Kulturhus\Verein\Finance\Contributions\{ContributionRunInput,ContributionRunRequests};
use Kulturhus\Native\Shared\Db;

final class OwnContributionCommitLoss extends PDO
{
    public bool $loseNext=false;
    public function commit():bool{$lose=$this->loseNext;$result=parent::commit();if($lose){$this->loseNext=false;throw new PDOException('Own actual contribution COMMIT acknowledgement lost.');}return$result;}
}

/** Real independent readers, payment writes, commit acknowledgement loss and NOWAIT locks. */
function ownContributionRunFailures(PDO $db,callable $check,array $f,array $config):array
{
    $name=(string)$db->query('SELECT DATABASE()')->fetchColumn();if(!preg_match('/\Akh_(?:test|native)_[a-f0-9]{24}\z/D',$name)||!in_array((int)$config['port'],[13371,13372],true)||$config['host']!=='127.0.0.1')throw new RuntimeException('Owned contribution failure database required.');
    $dsn='mysql:host=127.0.0.1;port='.$config['port'].';dbname='.$name.';charset=utf8mb4';$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];$caller=new PDO($dsn,$config['username'],$config['password'],$options);$loss=new OwnContributionCommitLoss($dsn,$config['username'],$config['password'],$options);
    $today=ContributionRunInput::today();$input=['data'=>['day'=>$today]];$requests=$f['requests'];$finance=$f['finance'];$deny=$f['deny'];$tables=$f['tables'];$payer=$f['payer'];$club=$f['club'];$actor=$f['actor'];
    try{
        $invoices=new ContributionInvoices($db,$actor);
        $existing=$f['existing'];$keys=[$club,$existing];
        $check($invoices->issue($existing)===$f['invoice'],'standalone replay returns only the complete issued invoice');
        $db->beginTransaction();
        try{
            $check($invoices->issue($existing)===$f['invoice'],'nested replay keeps the complete issued invoice');
            $check(Db::run($caller,'SELECT entry_id FROM contribution_invoices WHERE club_id=? AND entry_id=? FOR SHARE NOWAIT',$keys)->fetchColumn()===$existing,
                'issued invoice still permits concurrent readers');
            foreach([
                'entry reader'=>'SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR SHARE NOWAIT',
                'invoice writer'=>'SELECT entry_id FROM contribution_invoices WHERE club_id=? AND entry_id=? FOR UPDATE NOWAIT',
            ] as $kind=>$sql){
                $blocked=false;
                try{Db::run($caller,$sql,$keys)->fetchAll();}
                catch(PDOException $e){if(($e->errorInfo[1]??null)!==3572)throw $e;$blocked=true;}
                $check($blocked,'nested invoice replay blocks '.$kind);
            }
        }finally{$db->rollBack();}
        $caller->beginTransaction();
        try{
            Db::run($caller,'INSERT INTO finance_reversals(club_id,entry_id,reversed_on,reason,actor_id) VALUES(?,?,?,?,?)',
                [$club,$existing,'2026-01-02','Pending reversal',$actor]);
            $blocked=false;
            try{$invoices->issue($existing);}
            catch(PDOException $e){if(($e->errorInfo[1]??null)!==3572)throw $e;$blocked=true;}
            $check($blocked&&!$db->inTransaction(),'standalone invoice replay observes pending reversal');
        }finally{$caller->rollBack();}
        $payer('own-current-payment');
        $jan=['data'=>['day'=>'2026-01-01']];
        $review=$requests->prepare($jan);
        $check(in_array('own-current-payment',array_column($review['plan']['annual_candidates'],'contact_id'),true),
            'fresh payer is included before competing rate writes');
        $locks=[
            'catalog'=>'SELECT c.id FROM settings_catalog c JOIN membership_contribution_rates r ON r.club_id=c.club_id AND r.catalog_id=c.id WHERE c.club_id=? FOR UPDATE OF c NOWAIT',
            'links'=>'SELECT catalog_id FROM membership_contribution_rates WHERE club_id=? FOR UPDATE NOWAIT',
            'invoice settings'=>"SELECT section FROM club_settings WHERE club_id=? AND section IN ('club','bank') FOR UPDATE NOWAIT",
        ];
        foreach($locks as $kind=>$sql){
            $caller->beginTransaction();
            try{
                $check(count(Db::run($caller,$sql,[$club])->fetchAll())===2,'lock both annual rate '.$kind.' rows');
                $deny(fn()=>$requests->accept($jan,bin2hex(random_bytes(16)),$review['hash'],true),503,
                    'pending price edit blocks approval on '.$kind);
            }finally{$caller->rollBack();}
        }
        $db->beginTransaction();
        try{
            $batch=$requests->accept($jan,bin2hex(random_bytes(16)),$review['hash'],true);
            $check($batch['result']['created']>0&&!$batch['result']['errors'],'real approval keeps rate locks until commit');
            foreach($locks as $kind=>$sql){
                $blocked=false;
                try{Db::run($caller,$sql,[$club])->fetchAll();}
                catch(PDOException $e){if(($e->errorInfo[1]??null)!==3572)throw $e;$blocked=true;}
                $check($blocked,'approval blocks conflicting price writer on '.$kind);
            }
        }finally{$db->rollBack();}
        // Keep a second reader open across the first writer's commit. Both
        // the annual check and the counter must see the new winner.
        $caller->beginTransaction();
        try{
            $caller->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn();
            $entry=$finance->createAnnualContribution('own-current-payment',2026,'','2026-01-01');
            $entryKey=Db::run($db,'SELECT request_key FROM finance_entries WHERE club_id=? AND id=?',[$club,$entry])->fetchColumn();
            $beforeWinner=ownOriginalDatabaseHash($db,$tables);
            $again=(new \Kulturhus\Verein\Finance($caller,$actor))->createAnnualContribution('own-current-payment',2026,'','2026-01-01');
            $check($again===$entry&&\Kulturhus\Verein\Numbering::reserveEntry($caller,$club,$entryKey)===[0,$entry],
                'an earlier reader and the locked counter resolve the same annual entry after an independent commit');
            $caller->commit();
            $check($beforeWinner===ownOriginalDatabaseHash($db,$tables),
                'annual replay and counter collision preserve all existing business rows');
        }finally{if($caller->inTransaction())$caller->rollBack();}
        // Each scalar branch must still perform its own current, nonwaiting read.
        foreach([
            'request key'=>['SELECT id FROM finance_entries WHERE club_id=? AND request_key=? FOR UPDATE NOWAIT',[$club,$entryKey]],
            'covered person'=>['SELECT entry_id FROM member_dues_people WHERE club_id=? AND contact_id=? AND year=? FOR UPDATE NOWAIT',[$club,'own-current-payment',2026]],
        ] as $kind=>[$sql,$args]){
            $caller->beginTransaction();
            try{
                $check(Db::run($caller,$sql,$args)->fetchColumn()===$entry,'competing writer found annual '.$kind);
                $blocked=false;
                try{$finance->createAnnualContribution('own-current-payment',2026,'','2026-01-01');}
                catch(PDOException $error){if(($error->errorInfo[1]??null)!==3572)throw $error;$blocked=true;}
                $check($blocked&&!$db->inTransaction(),'annual replay observes competing writer on '.$kind);
            }finally{$caller->rollBack();}
        }
        $check($beforeWinner===ownOriginalDatabaseHash($db,$tables),'blocked annual replays leave ledger and document originals unchanged');
        (new ContributionInvoices($db,$actor))->issue($entry);
        ownInvoiceQueueChecks($db,$caller,$check,$club,$actor,$entry);
        $caller->beginTransaction();$caller->query('SELECT COUNT(*) FROM finance_allocations')->fetchColumn();$finance->recordPayment($entry,(int)$finance->entry($entry)['version'],$f['account'],'2026-02-01','20.00');$afterPayment=ownOriginalDatabaseHash($db,$tables);
        $partial=false;
        try{(new ReflectionMethod(ContributionReminders::class,'queue'))->invoke(new ContributionReminders($caller,$actor),$entry,'invoice','2026-01-01',null);}
        catch(DomainException $e){$partial=$e->getMessage()==='Teilzahlung vorhanden. Bitte den Restbetrag prüfen.';}
        $check($partial,'stale reader sees intervening partial payment before invoice enqueue');
        $oldPreview=(new ContributionReminders($caller,$actor))->preview($today);$offered=array_values(array_filter($oldPreview['reminders'],static fn(array$row):bool=>$row['entry_id']===$entry));$mail=ContributionMail::build($caller,$club,$entry,'reminder');
        $check(count($offered)===1&&$offered[0]['remaining_cents']===2800&&str_contains($mail['text'],'Offener Betrag: 28,00 €')&&!str_contains($mail['text'],'Offener Betrag: 48,00 €'),'actual older contribution caller reads the real later partial payment in both the reminder plan and actual message');$caller->rollBack();$check(ownOriginalDatabaseHash($db,$tables)===$afterPayment,'current contribution balance and message reads preserve every complete paid original row');
        $review=$requests->prepare($input);$caller->beginTransaction();$caller->query('SELECT COUNT(*) FROM finance_allocations')->fetchColumn();$finance->recordPayment($entry,(int)$finance->entry($entry)['version'],$f['account'],'2026-02-01','28.00');$paid=ownOriginalDatabaseHash($db,$tables);$oldWorker=(new ContributionReminders($caller,$actor))->preview($today);$check(!array_filter($oldWorker['reminders'],static fn(array$row):bool=>$row['entry_id']===$entry),'actual older contribution snapshot never offers a genuinely fully paid invoice');$rejectedKey=($f['key'])();$deny(fn()=>(new ContributionRunRequests($caller,$actor))->accept($input,$rejectedKey,$review['hash'],true),409,'actual full payment after contribution review rejects an obsolete scheduling approval');$caller->rollBack();$deny(fn()=>$requests->receipt($rejectedKey),404,'rejected paid contribution schedule has no invented private first');$check(ownOriginalDatabaseHash($db,$tables)===$paid,'obsolete paid contribution rejection changes no entire earlier financial row');

        $roleVersion=(int)Db::run($db,'SELECT version FROM settings_roles WHERE club_id=? AND id=?',[$club,$f['financeRole']])->fetchColumn();$caller->beginTransaction();$caller->query('SELECT COUNT(*) FROM settings_roles')->fetchColumn();$f['settings']->saveRole($f['financeRole'],$roleVersion,array_replace($f['financeRoleData'],['finance_access'=>'none']));$revoked=ownOriginalDatabaseHash($db,$tables);$deny(fn()=>(new ContributionRunRequests($caller,$actor))->receipt($f['first']['key']),403,'actual withdrawn contribution reading denies a known own first behind an older role snapshot');$caller->rollBack();$check(ownOriginalDatabaseHash($db,$tables)===$revoked,'withdrawn contribution role read preserves every entire current row');$f['settings']->saveRole($f['financeRole'],$roleVersion+1,$f['financeRoleData']);

        $payer('own-commit-loss');$lossEntry=$finance->createAnnualContribution('own-commit-loss',2026,'','2026-01-01');(new ContributionInvoices($db,$actor))->issue($lossEntry);$lossActor='own-contribution-other';$lossRequests=new ContributionRunRequests($loss,$lossActor);$lossReview=$lossRequests->prepare($input);$lossKey=($f['key'])();$loss->loseNext=true;$lost=false;try{$lossRequests->accept($input,$lossKey,$lossReview['hash'],true);}catch(PDOException$failure){if($failure->getMessage()!=='Own actual contribution COMMIT acknowledgement lost.')throw$failure;$lost=true;}
        $otherRequests=new ContributionRunRequests($db,$lossActor);$lossFirst=$otherRequests->receipt($lossKey);$check($lost&&!$loss->inTransaction()&&$lossFirst['result']['queued']===1&&$lossFirst['result']['deliveries'][0]['entry_id']===$lossEntry,'actual contribution COMMIT succeeds before its response is lost and retains the real durable one-job first');$committed=ownOriginalDatabaseHash($db,$tables);$check($lossRequests->accept($input,$lossKey,$lossReview['hash'],true)===$lossFirst&&ownOriginalDatabaseHash($db,$tables)===$committed,'lost contribution commit replay reads exact first bytes without repeating any complete business row');$deny(fn()=>$requests->receipt($lossKey),404,'another Finance author never inherits the actual lost-response personal contribution first');

        $payer('own-busy-payer');$busyEntry=$finance->createAnnualContribution('own-busy-payer',2026,'','2026-01-01');(new ContributionInvoices($db,$actor))->issue($busyEntry);$busyReview=$requests->prepare($input);$beforeBusy=ownOriginalDatabaseHash($db,$tables);$caller->beginTransaction();Db::run($caller,'SELECT * FROM clubs WHERE id=? FOR UPDATE',[$club])->fetch();$deny(fn()=>$requests->accept($input,($f['key'])(),$busyReview['hash'],true),503,'real independent club writer produces a precise busy contribution result without a partial order');$caller->rollBack();$check(ownOriginalDatabaseHash($db,$tables)===$beforeBusy,'busy contribution approval retains every complete earlier original and delivery');
        $caller->beginTransaction();Db::run($caller,'SELECT * FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE',[$club,$busyEntry])->fetch();$deny(fn()=>(new ContributionReminders($db,$actor))->preview($today),503,'real locked payment source cannot be silently classified as a blocked paid contribution');$caller->rollBack();

        $pending=Db::run($db,"SELECT * FROM contribution_deliveries WHERE club_id=? AND status='pending' ORDER BY id",[$club])->fetchAll();$check(count($pending)>=3,'actual pending contribution orders exist before transient worker locking proof');$variables=['APP_URL','APP_ENV','VEREIN_MODE','KULTURHUS_DISABLE_MAIL','KULTURHUS_LOCAL_DEMO'];$originalEnv=[];foreach($variables as$variable){$originalEnv[$variable]=getenv($variable);putenv($variable);}
        try{
            $check(MailPolicy::allowed('https://owned-contribution.example.invalid'),'worker locking proof reaches actual delivery policy with an explicit in-memory callback only');$caller->beginTransaction();foreach($pending as$row)Db::run($caller,'SELECT * FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE',[$club,$row['entry_id']])->fetch();$workerBefore=ownOriginalDatabaseHash($db,$tables);$calls=0;$sent=(new ContributionReminders($db,$actor))->dispatch('https://owned-contribution.example.invalid',static function()use(&$calls):bool{++$calls;return true;},$today);$caller->rollBack();$check($sent===0&&$calls===0&&ownOriginalDatabaseHash($db,$tables)===$workerBefore,'known transient contribution source locks leave every actual pending order unchanged and invoke no callback');
        }finally{if($caller->inTransaction())$caller->rollBack();foreach($originalEnv as$variable=>$value)putenv($value===false?$variable:$variable.'='.$value);}
        $check($requests->receipt($f['first']['key'])===$f['first']&&$otherRequests->receipt($lossKey)===$lossFirst,'later payment role and lock changes retain both entire genuinely earlier scheduling firsts');
        return compact('lossFirst','lossEntry','busyEntry','entry');
    }finally{if($caller->inTransaction())$caller->rollBack();if($loss->inTransaction())$loss->rollBack();}
}

/** Same payment as the two-connection test. All extra evidence is rolled back. */
function ownInvoiceQueueChecks(PDO $db,PDO $other,callable $check,string $club,string $actor,string $entry):void
{
    $service=new ContributionReminders($db,$actor);
    $method=new ReflectionMethod($service,'queue');
    $enqueue=static fn()=>$method->invoke($service,$entry,'invoice','2026-01-01',null);
    $reason=static function()use($enqueue):string{
        try{$enqueue();}catch(DomainException $e){return $e->getMessage();}
        throw new RuntimeException('Expected invoice refusal');
    };
    $args=[$club,$entry];
    $db->beginTransaction();
    try{
        $application=static function(PDO $connection,string $id,string $type,string $day)use($club,$actor):void{
            Db::run($connection,"INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at,reviewed_at,reviewed_by,contact_id)
                VALUES(?,?,?,'accepted',?,'{}','{}',1,?,?,?,'own-current-payment')",
                [$id,$club,$id,json_encode(['membership_type'=>$type]),$day,$day,$actor]);
        };
        $application($db,'queue-family','family_member','2025-12-01');
        $check($reason()==='Familienangehörige erhalten keine eigene Beitragsmail.','invoice queue respects accepted family application');
        $application($db,'queue-single','single','2025-12-02');
        Db::run($db,"UPDATE contacts SET notes='queue retry only' WHERE club_id=? AND id='own-current-payment'",[$club]);
        $id=$enqueue();
        $job=Db::run($db,'SELECT * FROM contribution_deliveries WHERE club_id=? AND id=?',[$club,$id])->fetch();
        $invoice=Db::run($db,'SELECT * FROM contribution_invoices WHERE club_id=? AND entry_id=?',$args)->fetch();
        $check($job['document_id']===$invoice['document_id']&&$job['recipient_contact_id']===$invoice['recipient_contact_id']
            &&$job['recipient_email']==='own-current-payment@example.invalid','annual queue retains issued document and payer');
        $source=$service->deliverySource($id,'2026-01-01');
        $check($source['current']['recipient']['notes']==='queue retry only','retry still returns the full payer after queue projection');
        $open='Für diesen Beitrag läuft bereits ein Versand oder der Versandstatus ist ungeklärt.';
        foreach(['pending','sending','uncertain','sent','skipped'] as $status){
            Db::run($db,'UPDATE contribution_deliveries SET status=? WHERE club_id=? AND id=?',[$status,$club,$id]);
            $check(in_array($status,['sent','skipped'],true)?$enqueue()===null:$reason()===$open,'invoice cycle zero prevents duplicate for '.$status);
        }
        Db::run($db,"UPDATE contribution_deliveries SET type='reminder',cycle=2,status='sending' WHERE club_id=? AND id=?",[$club,$id]);
        Db::run($db,"INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at)
            VALUES('queue-test',?,'queue-test','pending','{}','{}','{}',1,'2026-01-01')",[$club]);
        Db::run($db,"INSERT INTO membership_welcome(club_id,application_id,contact_id,membership_id,email,entry_id,payload,invoice_status,created_at)
            VALUES(?,'queue-test','own-current-payment','membership-own-current-payment','own-current-payment@example.invalid',?,'{}','sent','2026-01-01')",$args);
        $check($reason()===$open,'open reminder wins before existing welcome');
        Db::run($db,"UPDATE contribution_deliveries SET status='sent' WHERE club_id=? AND id=?",[$club,$id]);
        $check($reason()==='Erste Beitragsrechnung wird mit der Aufnahme versendet.','even completed welcome prevents invoice');
        Db::run($db,"UPDATE contribution_invoices SET state='draft' WHERE club_id=? AND entry_id=?",$args);
        $check($reason()==='Beitragsrechnung ist noch nicht vollständig ausgegeben.','draft refusal precedes welcome');
        Db::run($db,"UPDATE contribution_invoices SET state='issued',recipient_contact_id='own-existing-payer' WHERE club_id=? AND entry_id=?",$args);
        $check($reason()==='Rechnung und Beitragszahler passen nicht zusammen.','another invoice recipient rejected before welcome');
        $db->rollBack();
    }finally{if($db->inTransaction())$db->rollBack();}

    // Even uncommitted inserts missed by an older consistent read must conflict.
    foreach(['contacts','membership_applications','contribution_invoices','membership_welcome','contribution_deliveries'] as $table){
        $other->beginTransaction();
        try{
            $other->query('SELECT COUNT(*) FROM contribution_deliveries')->fetchColumn();
            $db->beginTransaction();
            if($table==='contacts'){
                Db::run($db,"UPDATE contacts SET email='' WHERE club_id=? AND id='own-current-payment'",[$club]);
            }elseif($table==='membership_applications'){
                $application($db,'busy-application','family_member','2025-12-01');
            }elseif($table==='contribution_invoices'){
                Db::run($db,'SELECT * FROM contribution_invoices WHERE club_id=? AND entry_id=? FOR UPDATE',$args)->fetch();
            }elseif($table==='membership_welcome'){
                Db::run($db,"INSERT INTO membership_applications(id,club_id,request_key,status,answers,configuration,consent_snapshot,configuration_version,submitted_at)
                    VALUES('busy',?,'busy','pending','{}','{}','{}',1,'2026-01-01')",[$club]);
                Db::run($db,"INSERT INTO membership_welcome(club_id,application_id,contact_id,membership_id,email,entry_id,payload,created_at)
                    VALUES(?,'busy','own-current-payment','membership-own-current-payment','own-current-payment@example.invalid',?,'{}','2026-01-01')",$args);
            }else{$enqueue();}
            $busy=false;
            try{$method->invoke(new ContributionReminders($other,$actor),$entry,'invoice','2026-01-01',null);}
            catch(PDOException $e){if(($e->errorInfo[1]??null)!==3572)throw $e;$busy=true;}
            $check($busy,'invoice queue detects concurrent writer on '.$table);
        }finally{
            if($other->inTransaction())$other->rollBack();
            if($db->inTransaction())$db->rollBack();
        }
    }
}
