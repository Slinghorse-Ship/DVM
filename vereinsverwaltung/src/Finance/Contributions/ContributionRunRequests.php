<?php declare(strict_types=1);
namespace Kulturhus\Verein\Finance\Contributions;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Database,PaymentFunding,Permissions,Finance,ContributionReminders,ContributionInvoices,ContributionRates};
use Kulturhus\Verein\Infrastructure\Database\{PreparedQueries,Transactions};

/** A deliberate scheduling decision; no transport, payment or inferred delivery. */
final class ContributionRunRequests
{
    public const SECTION='contribution-run';
    public function __construct(private PDO $db,private string $actorId){}
    public static function json(array $value):string{return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);}
    private function busy(\Throwable $failure):void
    {
        if(($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))||($failure instanceof DomainException&&$failure->getMessage()==='Ein Speichervorgang läuft bereits. Bitte erneut versuchen.'))throw new DomainException('Beitragslauf oder Zahlung wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);
    }
    private function read(callable $operation):array
    {
        $own=!$this->db->inTransaction();try{if($own)$this->db->exec('START TRANSACTION');$result=$operation();if($own)$this->db->commit();return $result;}
        catch(\Throwable$failure){if($own&&$this->db->inTransaction())$this->db->rollBack();$this->busy($failure);throw $failure;}
    }
    private function actor(bool $write=false):array
    {
        try{return Permissions::finance($this->db,$this->actorId,$write);}catch(DomainException$failure){throw new DomainException($write?'Aktuelle Finanzschreibberechtigung erforderlich.':'Aktuelle Finanzleseberechtigung erforderlich.',403,$failure);}
    }
    public function assertAccess(bool $write=false):array{return $this->read(fn():array=>$this->actor($write));}
    public function state(string $day):array{return $this->read(function()use($day):array{$this->actor();return(new ContributionReminders($this->db,$this->actorId))->preview($day);});}
    private function available():void
    {
        if(!Db::run($this->db,"SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='native_settings_requests'")->fetchColumn())throw new DomainException('Beitragsbestätigungen benötigen das aktuelle installierte Paket.',503);
    }
    /** Preserve each original PDF check. Read files in bounded groups. */
    private function invoiceSources(string $club,array $ids):array
    {
        $sources=[];
        foreach(array_chunk(array_unique($ids),250) as $group){
            $entries=(new Finance($this->db,$this->actorId))->currentEntries($group);
            $proofs=(new ContributionInvoices($this->db,$this->actorId))->reviewProofs($club,$group);
            foreach($entries as $entry){
                $id=$entry['id'];
                $sources[$id]=['entry'=>$entry]+($proofs[$id]??['invoice'=>null,'file'=>null]);
            }
        }
        ksort($sources);
        return $sources;
    }

    /** Keep candidate, family and membership order stable for already reviewed requests. */
    private function annualSource(string $club,array $candidates):array
    {
        $result=[];
        foreach(array_chunk($candidates,250) as $group){
            $ids=array_column($group,'contact_id');
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $contacts=array_column(Db::run($this->db,"SELECT id,name,email,address,archived_at FROM contacts WHERE club_id=? AND id IN ($marks) FOR SHARE NOWAIT",[$club,...$ids])->fetchAll(),null,'id');
            $families=$members=$byPerson=[];
            $familyIds=array_values(array_unique(array_filter(array_column($group,'family_id'),static fn($id)=>$id!=='')));
            if($familyIds){
                $marks=implode(',',array_fill(0,count($familyIds),'?'));
                $args=[$club,...$familyIds];
                $families=array_column(Db::run($this->db,"SELECT * FROM member_families WHERE club_id=? AND id IN ($marks) FOR SHARE NOWAIT",$args)->fetchAll(),null,'id');
                foreach(Db::run($this->db,"SELECT family_id,contact_id FROM member_family_people WHERE club_id=? AND family_id IN ($marks) ORDER BY family_id,contact_id FOR SHARE NOWAIT",$args) as $row){
                    $members[$row['family_id']][]=$row['contact_id'];
                    $ids[]=$row['contact_id'];
                }
            }
            foreach(array_chunk(array_unique($ids),500) as $persons){
                $marks=implode(',',array_fill(0,count($persons),'?'));
                foreach(Db::run($this->db,"SELECT * FROM memberships WHERE club_id=? AND contact_id IN ($marks) ORDER BY contact_id,starts_on,id FOR SHARE NOWAIT",[$club,...$persons]) as $membership)
                    $byPerson[$membership['contact_id']][]=$membership;
            }
            foreach($group as $row){
                $contact=$contacts[$row['contact_id']]??false;
                $family=$row['family_id']===''?null:($families[$row['family_id']]??false);
                $people=$family?($members[$row['family_id']]??[]):[$row['contact_id']];
                $memberships=[];
                foreach($people as $person)$memberships[$person]=$byPerson[$person]??[];
                $result[]=compact('contact','family','people','memberships');
            }
        }
        return $result;
    }
    private function source(array $actor,array $plan):array
    {
        $club=$actor['club_id'];$source=['invoices'=>[],'annual'=>[]];
        $ids=array_column($plan['reminders'],'entry_id');
        if($plan['annual_due']){
            $source['invoice_day']=ContributionRunInput::today();
            $source['settings']=Db::run($this->db,"SELECT section,version,payload FROM club_settings WHERE club_id=? AND section IN ('club','bank','paper','texts_contributions','tax','numbers') ORDER BY section FOR SHARE NOWAIT",[$club])->fetchAll();
            $source['rates']=Db::run($this->db,'SELECT r.membership_type,c.id,c.version,c.active,c.payload FROM membership_contribution_rates r JOIN settings_catalog c ON c.club_id=r.club_id AND c.id=r.catalog_id WHERE r.club_id=? ORDER BY r.membership_type FOR SHARE NOWAIT',[$club])->fetchAll();
            $source['annual']=$this->annualSource($club,$plan['annual_candidates']);
            foreach($plan['annual_candidates'] as $row)if($row['entry_id']!=='')$ids[]=$row['entry_id'];
        }
        $source['invoices']=$this->invoiceSources($club,$ids);
        return $source;
    }
    private static function reviewHash(array $review):string{return hash('sha256',self::json(array_intersect_key($review,array_flip(['input','normalized','plan','source']))));}
    public function prepare(array $raw):array
    {
        return $this->previewPage($raw)['review'];
    }

    /** The editor can display the same locked plan and the latest delivery list once. */
    public function previewPage(array $raw):array
    {
        $input=ContributionRunInput::capture($raw);$normalized=ContributionRunInput::normalize($input);
        return $this->read(function()use($input,$normalized):array{
            $actor=$this->actor(true);$this->available();
            Db::run($this->db,'SELECT id FROM clubs WHERE id=? FOR SHARE NOWAIT',[$actor['club_id']])->fetchColumn();
            $current=(new ContributionReminders($this->db,$this->actorId))->preview($normalized['day']);
            $plan=$current;unset($plan['deliveries']);
            $review=['input'=>$input,'normalized'=>$normalized,'plan'=>$plan,'source'=>$this->source($actor,$plan)];
            $review['hash']=self::reviewHash($review);
            return compact('review','current');
        });
    }
    private ?array $lockedApproval=null;

    public function invoiceSettingsFor(PDO $db,string $club,string $actorId):?array
    {
        $scope=$this->approvalFor($db,$club,$actorId);
        $locked=$scope['invoiceSettings'];
        $missing=$scope['missingSections'];
        if($locked===null||!$missing)return $locked;

        // At READ COMMITTED a missing row may appear between payers. Read
        // it under the original locks each time, without updating the scope.
        $marks=implode(',',array_fill(0,count($missing),'?'));
        $current=PreparedQueries::run($db,"SELECT section,payload FROM club_settings
            WHERE club_id=? AND section IN ($marks) ORDER BY section FOR SHARE NOWAIT",
            [$club,...$missing])->fetchAll(PDO::FETCH_KEY_PAIR);
        return $locked+$current;
    }

    /** Only this approval can supply prices to its own invoice loop. */
    public function ratesFor(PDO $db,string $club,string $actorId):array
    {
        return $this->approvalFor($db,$club,$actorId)['rates'];
    }

    private function approvalFor(PDO $db,string $club,string $actorId):array
    {
        if($this->lockedApproval===null||$this->db!==$db||!$db->inTransaction()
            ||$this->actorId!==$actorId||$this->lockedApproval['club']!==$club){
            throw new \LogicException('Annual data outside the current approval');
        }
        return $this->lockedApproval;
    }

    private function schedule(string $club,string $day,array $review):array
    {
        $reminders=new ContributionReminders($this->db,$this->actorId);
        // source() locked both tables before the review hash was checked.
        // Keep existing-only runs independent of today's rates.
        if(!in_array('',array_column($review['plan']['annual_candidates'],'entry_id'),true)){
            return $reminders->run($day,true,null,ContributionRunInput::today());
        }
        $scope=new self($this->db,$this->actorId);
        // Only reuse the account lock when its bank settings and the club
        // were already present and locked in this approval's source read.
        $sections=array_column($review['source']['settings'],'payload','section');
        $required=['club','bank','paper','texts_contributions'];
        $scope->lockedApproval=[
            'club'=>$club,
            'rates'=>ContributionRates::validated($review['source']['rates']),
            'invoiceSettings'=>isset($sections['club'],$sections['bank'])
                ?array_intersect_key($sections,array_flip($required)):null,
            'missingSections'=>array_values(array_diff($required,array_keys($sections))),
        ];
        try{return $reminders->run($day,true,null,ContributionRunInput::today(),$scope);}
        finally{$scope->lockedApproval=null;}
    }

    public function accept(array $raw,string $key,string $reviewHash,bool $approved):array
    {
        $input=ContributionRunInput::capture($raw);
        if(!preg_match('/\A[a-f0-9]{32}\z/D',$key)||!preg_match('/\A[a-f0-9]{64}\z/D',$reviewHash))throw new DomainException('Eigene ursprüngliche Beitragslaufkennung und Prüfung auswählen.',422);
        if(!$approved)throw new DomainException('Genau diesen geprüften Beitragslauf ausdrücklich vorbereiten.',422);
        $club=Db::run($this->db,'SELECT club_id FROM actors WHERE id=?',[$this->actorId])->fetchColumn();if(!is_string($club)||$club==='')throw new DomainException('Eigenen aktiven Verein auswählen.',403);
        try{return Transactions::run($this->db,function()use($input,$key,$reviewHash,$club):array{
            if(!Db::run($this->db,'SELECT id FROM clubs WHERE id=? FOR UPDATE NOWAIT',[$club])->fetchColumn())throw new DomainException('Eigenen aktiven Verein auswählen.',403);
            $actor=$this->actor();if($actor['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.',403);$this->available();$json=self::json($input);$inputHash=hash('sha256',self::SECTION."\0".$json);
            $old=Db::run($this->db,'SELECT * FROM native_settings_requests WHERE club_id=? AND request_key=? FOR SHARE NOWAIT',[$club,$key])->fetch();
            if($old){if($old['section']!==self::SECTION||$old['actor_id']!==$actor['id']||$old['input_json']!==$json||!hash_equals($old['input_sha256'],$inputHash))throw new DomainException('Diese Beitragslaufkennung gehört zu anderen ursprünglichen Angaben.',409);$first=$this->decode($old);if(!hash_equals($first['review']['hash'],$reviewHash))throw new DomainException('Diese Beitragslaufkennung gehört zu einer anderen ursprünglichen Prüfung.',409);return $first;}
            $this->actor(true);$review=$this->prepare($input);if(!hash_equals($review['hash'],$reviewHash))throw new DomainException('Beiträge, Zahlung oder Versandgrundlage geändert. Ganzen Beitragslauf erneut prüfen.',409);
            $day=$review['normalized']['day'];$year=(int)substr($day,0,4);$previous=Db::run($this->db,'SELECT id FROM contribution_deliveries WHERE club_id=? AND year=? AND scheduled_for=? ORDER BY id FOR SHARE NOWAIT',[$club,$year,$day])->fetchAll(PDO::FETCH_COLUMN);
            $execute=fn()=>$this->schedule($club,$day,$review);
            // Only share table metadata within this manual approval. On legacy or partial
            // installations retain the original checks and per-recipient error handling.
            $run=null;
            // Manual reminders also share this transaction. Only the presence
            // of funding tables is shared, never balances or delivery decisions.
            if(count($review['plan']['annual_candidates'])>1||count($review['plan']['reminders'])>1){
                $run=Database::withTableCache($this->db,fn()=>
                    Database::tableCount($this->db,PaymentFunding::TABLES)===count(PaymentFunding::TABLES)
                        ?$execute():null
                );
            }
            $run??=$execute();
            $after=Db::run($this->db,'SELECT * FROM contribution_deliveries WHERE club_id=? AND year=? AND scheduled_for=? ORDER BY id FOR SHARE NOWAIT',[$club,$year,$day])->fetchAll();$previous=array_fill_keys($previous,true);
            $deliveries=array_values(array_filter($after,static fn(array$row):bool=>!isset($previous[$row['id']])));
            $entries=[];
            foreach(array_chunk(array_column($review['plan']['annual_candidates'],'contact_id'),250) as $ids){
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $rows=Db::run($this->db,"SELECT entry_id FROM member_dues_people WHERE club_id=? AND year=? AND contact_id IN ($marks) FOR SHARE NOWAIT",[$club,$year,...$ids]);
                array_push($entries,...$rows->fetchAll(PDO::FETCH_COLUMN));
            }
            $contributions=$this->invoiceSources($club,$entries);
            $result=['day'=>$day,'executed'=>$run['executed'],'created'=>$run['created'],'queued'=>$run['queued'],'errors'=>$run['errors'],'deliveries'=>$deliveries,'contributions'=>$contributions];
            if($result['executed']!==true||count($deliveries)!==$result['queued'])throw new DomainException('Tatsächlichen ursprünglichen Beitragsausgang bitte prüfen lassen.',503);
            foreach($deliveries as $delivery){
                if($delivery['actor_id']!==$actor['id'])throw new DomainException('Versandfreigabe erneut prüfen.',409);
                Db::run($this->db,"INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,'contribution.mail.approved',?,1,?)",[$club,$actor['id'],$delivery['id'],gmdate('c')]);
            }
            $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$originalJson=self::json(['format'=>'dvm-contribution-run-original/1','request_key'=>$key,'club_id'=>$club,'actor_id'=>$actor['id'],'section'=>self::SECTION,'input'=>$input,'review'=>$review,'approved'=>true,'result'=>$result,'created_at'=>$now->format('Y-m-d\TH:i:s.u\Z')]);
            Db::run($this->db,'INSERT INTO native_settings_requests(club_id,request_key,actor_id,section,version,input_sha256,input_json,original_sha256,original_json,created_at)VALUES(?,?,?,?,?,?,?,?,?,?)',[$club,$key,$actor['id'],self::SECTION,1,$inputHash,$json,hash('sha256',$originalJson),$originalJson,$now->format('Y-m-d H:i:s.u')]);
            return $this->decode(Db::run($this->db,'SELECT * FROM native_settings_requests WHERE club_id=? AND request_key=?',[$club,$key])->fetch());
        });}catch(\Throwable$failure){$this->busy($failure);throw $failure;}
    }
    private function decode(array $row):array
    {
        $input=json_decode($row['input_json'],true,64,JSON_THROW_ON_ERROR);$first=json_decode($row['original_json'],true,64,JSON_THROW_ON_ERROR);
        if($row['section']!==self::SECTION||(int)$row['version']!==1||!hash_equals($row['input_sha256'],hash('sha256',self::SECTION."\0".$row['input_json']))||!hash_equals($row['original_sha256'],hash('sha256',$row['original_json']))||($first['format']??null)!=='dvm-contribution-run-original/1'||($first['section']??null)!==self::SECTION||($first['request_key']??null)!==$row['request_key']||($first['club_id']??null)!==$row['club_id']||($first['actor_id']??null)!==$row['actor_id']||($first['input']??null)!==$input||($first['review']['input']??null)!==$input||!hash_equals((string)($first['review']['hash']??''),self::reviewHash($first['review']??[]))||($first['approved']??null)!==true||($first['result']['executed']??null)!==true||($first['result']['day']??null)!==($first['review']['normalized']['day']??null)||($first['created_at']??null)!==(new DateTimeImmutable($row['created_at'],new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'))throw new DomainException('Ursprüngliche Beitragsbestätigung bitte prüfen lassen.',503);
        return ['key'=>$row['request_key'],'input'=>$input,'review'=>$first['review'],'result'=>$first['result'],'created_at'=>$first['created_at'],'original_json'=>$row['original_json'],'sha256'=>$row['original_sha256']];
    }
    public function receipt(string $key):array
    {
        if(!preg_match('/\A[a-f0-9]{32}\z/D',$key))throw new DomainException('Eigene ursprüngliche Beitragsbestätigung nicht verfügbar.',404);
        return $this->read(function()use($key):array{$actor=$this->actor();$this->available();$row=Db::run($this->db,'SELECT * FROM native_settings_requests WHERE club_id=? AND request_key=? AND section=? AND actor_id=? FOR SHARE NOWAIT',[$actor['club_id'],$key,self::SECTION,$actor['id']])->fetch();if(!$row)throw new DomainException('Eigene ursprüngliche Beitragsbestätigung nicht verfügbar.',404);return $this->decode($row);});
    }
    public function history(array $query=[]):array
    {
        $search=$query['query']??'';$page=$query['page']??'1';
        if(!is_string($search)||preg_match('//u',$search)!==1||mb_strlen($search,'UTF-8')>150||preg_match('/[\x00-\x1f\x7f]/',$search)||(!is_string($page)&&!is_int($page))||!preg_match('/\A[1-9][0-9]{0,8}\z/D',(string)$page))throw new DomainException('Ganze Beitragsbestätigungssuche und Seite prüfen.',422);
        $page=(string)$page;return $this->read(function()use($search,$page):array{$actor=$this->actor();$this->available();$where=' WHERE club_id=? AND actor_id=? AND section=?';$args=[$actor['club_id'],$actor['id'],self::SECTION];if($search!==''){$where.=' AND LOCATE(LOWER(?),LOWER(CONCAT_WS(CHAR(10),request_key,created_at,input_json)))>0';$args[]=$search;}
            ['rows'=>$rows,'total'=>$total,'pages'=>$pages]=PreparedQueries::lockedPage($this->db,
                'request_key,created_at','FROM native_settings_requests'.$where,'created_at DESC,request_key DESC',
                $args,(int)$page,25);
            $error=(int)$page>$pages?'Verfügbare ursprüngliche Beitragsbestätigungsseite auswählen.':'';
            return ['rows'=>$rows,'total'=>$total,'pages'=>$pages,'page_input'=>$page,'page'=>$error===''?(int)$page:null,'query'=>$search,'error'=>$error,'per_page'=>25];});
    }
}
