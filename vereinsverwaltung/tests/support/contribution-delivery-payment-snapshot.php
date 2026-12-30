<?php declare(strict_types=1);
use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{ContributionInvoices,ContributionReminders};
use Kulturhus\Verein\Finance\Contributions\ContributionRunInput;

/** Synchronize real independent finance writes with the real preparation reads. */
final class OwnContributionDeliverySnapshotPDO extends PDO
{
    public array $invoiceReads=[];
    public array $recipientReads=[];
    public ?Closure $checkLocks=null;
    public ?Closure $beforeSource=null;
    public ?Closure $insideMessage=null;
    public function exec(string $statement):int|false
    {
        if($this->beforeSource!==null&&strtoupper(trim($statement))==='START TRANSACTION')foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,10)as$call)if(($call['class']??null)==='Kulturhus\\Verein\\ContributionReminders'&&($call['function']??null)==='dispatch'){if(($this->beforeSource)())$this->beforeSource=null;break;}
        return parent::exec($statement);
    }
    public function prepare(string $query,array $options=[]):PDOStatement|false
    {
        if(str_contains($query,'FROM contacts c')||str_contains($query,'FROM membership_welcome WHERE club_id=? AND entry_id=?')){
            $this->recipientReads[]=$this->inTransaction()&&str_contains($query,'FROM contacts c')
                &&str_contains($query,'FROM membership_welcome')&&str_contains($query,'FROM contribution_invoices')
                &&str_contains($query,'FROM contribution_deliveries')&&substr_count($query,'FOR SHARE NOWAIT')>=5;
        }
        if(str_contains($query,'SELECT i.state,f.snapshot,')){
            if($this->checkLocks!==null)($this->checkLocks)();
            if(!$this->inTransaction()||!str_contains($query,'f.revision=? FOR SHARE NOWAIT'))
                throw new RuntimeException('Locked invoice revision expected');
            $this->invoiceReads[]=match(true){
                str_contains($query,'LEFT(f.bytes,5) AS prefix,SHA2(f.bytes,256) AS digest')=>'digest',
                str_contains($query,'f.snapshot,f.bytes')=>'bytes',
                default=>throw new RuntimeException('Expected a verified PDF source'),
            };
        }
        if($this->insideMessage!==null&&str_contains($query,"section='texts_contributions'"))foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,8)as$call)if(($call['class']??null)==='Kulturhus\\Verein\\ContributionMail'&&($call['function']??null)==='compose'){$hook=$this->insideMessage;$this->insideMessage=null;$hook();break;}
        return parent::prepare($query,$options);
    }
}

function ownContributionDeliveryPaymentSnapshot(PDO $db,callable $check,array $f,array $config):array
{
    $name=(string)$db->query('SELECT DATABASE()')->fetchColumn();if(!preg_match('/\Akh_(?:test|native)_[a-f0-9]{24}\z/D',$name)||($config['host']??null)!=='127.0.0.1'||!in_array((int)($config['port']??0),[13371,13372],true))throw new RuntimeException('Owned payment snapshot database required.');
    $clockMethod=new ReflectionMethod(ContributionReminders::class,'now');
    $check($clockMethod->invoke(null,'2026-10-22',new DateTimeImmutable('2026-10-21T22:30:00Z'))==='2026-10-21T22:30:00Z','actual Berlin midnight keeps the real preceding UTC date instead of creating a future delivery attempt');
    $check($clockMethod->invoke(null,'2026-01-15',new DateTimeImmutable('2026-01-14T23:30:00Z'))==='2026-01-14T23:30:00Z','winter Berlin midnight also retains the true UTC date for interrupted-send age');
    $check($clockMethod->invoke(null,'2026-01-01',new DateTimeImmutable('2026-10-21T22:30:00Z'))==='2026-01-01T22:30:00Z','explicit historical canonical worker-day clock remains compatible with controlled scheduling and thirty-day tests');
    $dsn='mysql:host=127.0.0.1;port='.$config['port'].';dbname='.$name.';charset=utf8mb4';$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];$variables=['APP_URL','APP_ENV','VEREIN_MODE','KULTURHUS_DISABLE_MAIL','KULTURHUS_LOCAL_DEMO'];$env=[];foreach($variables as$v){$env[$v]=getenv($v);putenv($v);}$timeout=(int)$db->query('SELECT @@session.innodb_lock_wait_timeout')->fetchColumn();$db->exec('SET SESSION innodb_lock_wait_timeout=1');$proofs=[];
    try{
        $texts=$f['settings']->section('texts_contributions');$templates=$texts['data'];$templates['reminder']['attach_pdf']=true;$f['settings']->save('texts_contributions',$templates,$texts['version']);
        foreach(['before-source','inside-message']as$index=>$mode){
            $payer='own-prepared-payment-'.$index;($f['payer'])($payer);$entry=$f['finance']->createAnnualContribution($payer,2026,'','2026-01-01');$original=(new ContributionInvoices($db,$f['actor']))->issue($entry);$originalFile=(new ContributionInvoices($db,$f['actor']))->currentOriginal($entry)['file'];$run=(new ContributionReminders($db,$f['actor']))->run(ContributionRunInput::today(),true);$check($run['queued']===1,'prepared-payment '.$mode.' probe uses one genuinely newly queued canonical reminder');$job=Db::run($db,'SELECT * FROM contribution_deliveries WHERE club_id=? AND entry_id=?',[$f['club'],$entry])->fetch();
            \Kulturhus\Native\Shared\Db::run($db,"INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) SELECT club_id,actor_id,'contribution.mail.approved',id,1,created_at FROM contribution_deliveries WHERE status='pending' AND club_id=?",[$f['club']]);
        $source=new OwnContributionDeliverySnapshotPDO($dsn,$config['username'],$config['password'],$options);$writes=0;$attempts=0;$blocked=false;$pay=static function()use($f,$entry,&$writes):void{$current=$f['finance']->entry($entry);$f['finance']->recordPayment($entry,(int)$current['version'],$f['account'],ContributionRunInput::today(),'20.00');++$writes;};
            $locked=[];
            $source->checkLocks=static function()use($db,$f,$payer,$entry,&$locked):void{
                foreach(['contacts'=>['id',$payer],'contribution_invoices'=>['entry_id',$entry]] as $table=>[$column,$id]){
                    try{
                        Db::run($db,"SELECT $column FROM $table WHERE club_id=? AND $column=? FOR UPDATE NOWAIT",[$f['club'],$id])->fetch();
                    }catch(PDOException $failure){
                        if(($failure->errorInfo[1]??0)!==3572)throw $failure;
                        $locked[]=$table;
                    }
                }
            };
            if($mode==='before-source')$source->beforeSource=static function()use($db,$job,$f,$pay,&$attempts):bool{$status=Db::run($db,'SELECT status FROM contribution_deliveries WHERE club_id=? AND id=?',[$f['club'],$job['id']])->fetchColumn();if($status!=='sending')return false;++$attempts;$pay();return true;};
            else $source->insideMessage=static function()use($pay,&$attempts,&$blocked):void{++$attempts;try{$pay();}catch(PDOException $failure){if(!in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw $failure;$blocked=true;}};
            $captured=null;$sent=(new ContributionReminders($source,$f['actor']))->dispatch('https://own-contribution.example.invalid',static function($to,$subject,$text,$html,$attachments)use(&$captured,$db,$job,$f,$source,&$blocked,$pay):bool{
                $row=Db::run($db,'SELECT * FROM contribution_deliveries WHERE club_id=? AND id=?',[$f['club'],$job['id']])->fetch();$captured=['no_open_transaction'=>!$source->inTransaction(),'recorded'=>$row['sent_remaining_cents'],'state'=>$row['status'],'has28'=>str_contains($text,'28,00 €'),'has48'=>str_contains($text,'48,00 €'),'pdf_sha256'=>$attachments?hash('sha256',$attachments[0]['bytes']):null];if($blocked)$pay();return false;
            },ContributionRunInput::today());$after=Db::run($db,'SELECT * FROM contribution_deliveries WHERE club_id=? AND id=?',[$f['club'],$job['id']])->fetch();$amount=$mode==='before-source'?2800:4800;
            $check($source->recipientReads===[true,true],
                'claim and preparation independently read one locked recipient and history set each: '.$mode);
            $check($locked===['contacts','contribution_invoices','contacts','contribution_invoices'],
                'both delivery decisions hold the contact and invoice against independent writers: '.$mode);
            $check($source->invoiceReads===['digest',$amount===2800?'digest':'bytes'],
                'two independent locked PDF checks transfer bytes only for a full-amount attachment in this race: '.$mode);
            $check($attempts===1&&$writes===1&&($f['finance']->entry($entry)['remaining_cents']===2800),'prepared-payment '.$mode.' race performs exactly one real independent partial payment without synthetic ledger substitutions');
            $check($captured!==null&&$captured['no_open_transaction']&&$captured['state']==='sending'&&$captured['recorded']===$amount&&$captured[$amount===2800?'has28':'has48']&&!$captured[$amount===2800?'has48':'has28'],'actual prepared message and durable attempt amount agree before callback with no financial locks held during transport boundary: '.$mode);
            $check($sent===0&&$after['status']==='uncertain'&&$after['sent_remaining_cents']===$amount&&$captured['pdf_sha256']===($amount===4800?$originalFile['sha256']:null),'actual unknown acknowledgement retains exactly the prepared amount and omits the full-amount PDF on partial payment: '.$mode);
            $check($blocked===($mode==='inside-message'),'the atomic source and message snapshot excludes a real interleaving finance writer only while preparing: '.$mode);$proofs[]=$after;
        }
        $db->beginTransaction();try{$db->exec("UPDATE clubs SET name='Own earlier caller pending save' WHERE id='own-contribution-native'");$before=ownOriginalDatabaseHash($db,$f['tables']);$calls=0;($f['deny'])(fn()=>(new ContributionReminders($db,$f['actor']))->dispatch('https://own-contribution.example.invalid',static function()use(&$calls):bool{++$calls;return true;}),503,'a caller transaction cannot perform external delivery before its durable job claim');$check($db->inTransaction()&&$calls===0&&ownOriginalDatabaseHash($db,$f['tables'])===$before,'rejected caller transaction retains all earlier work and invokes no delivery callback');}finally{if($db->inTransaction())$db->rollBack();}
        // Race a reconciliation lock and a new release with a real worker.
        // This is a separate synthetic connection and a callback, never SMTP.
        $club=$f['club'];$actor=$f['actor'];$today=ContributionRunInput::today();
        $worker=new ContributionReminders($db,$actor);
        for($index=1;$index<=3;++$index){
            $payer='own-acknowledgement-'.$index;($f['payer'])($payer);
            $entry=$f['finance']->createAnnualContribution($payer,2026,'','2026-01-01');
            (new ContributionInvoices($db,$actor))->issue($entry);
        }
        $run=$worker->run($today,true);
        $jobs=Db::run($db,"SELECT * FROM contribution_deliveries WHERE club_id=? AND actor_id=? AND status='pending'
            ORDER BY scheduled_for,created_at,id",[$club,$actor])->fetchAll();
        $check($run['queued']===3&&count($jobs)===3,'three independent pending reminders for the acknowledgement race');
        $approval="INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,1,?)";
        foreach($jobs as $job)Db::run($db,$approval,[$club,$actor,'contribution.mail.approved',$job['id'],$today]);
        $other=new PDO($dsn,$config['username'],$config['password'],$options);$calls=[];
        $capture=static function($to)use(&$calls,$other,$jobs,$approval,$actor,$club,$today):bool{
            $calls[]=$to;
            if(count($calls)===1){
                Db::run($other,$approval,[$club,$actor,'contribution.mail.release',$jobs[1]['id'],$today]);
                $other->beginTransaction();
                Db::run($other,'SELECT * FROM contribution_deliveries WHERE club_id=? AND id=? FOR UPDATE',[$club,$jobs[0]['id']])->fetch();
            }
            return true;
        };
        $url='https://own-contribution.example.invalid';
        try{
            $sent=$worker->dispatch($url,$capture,$today);
            $states=Db::run($db,"SELECT id,status FROM contribution_deliveries WHERE club_id=? AND actor_id=?",[$club,$actor])->fetchAll(PDO::FETCH_KEY_PAIR);
            $check($sent===1&&$calls===[$jobs[0]['recipient_email'],$jobs[2]['recipient_email']]
                &&$states[$jobs[0]['id']]==='sending'&&$states[$jobs[1]['id']]==='pending'&&$states[$jobs[2]['id']]==='sent',
                'a blocked acknowledgement never retries the transport, a changed release waits and the next free job finishes');
        }finally{if($other->inTransaction())$other->rollBack();}
        $check($worker->dispatch($url,$capture,$today)===1&&$worker->dispatch($url,$capture,$today)===0
            &&count($calls)===3&&$calls[2]===$jobs[1]['recipient_email'],'only the newly released job is sent next, with no replay of the unknown outcome');
    }finally{$db->exec('SET SESSION innodb_lock_wait_timeout='.$timeout);foreach($env as$v=>$value)putenv($value===false?$v:$v.'='.$value);}
    return $proofs;
}
