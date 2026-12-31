<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Database,Finance,FinancePaymentAuthority,MenuRights,Permissions,TaxPreparation};
use Kulturhus\Verein\Infrastructure\Database\Transactions;
use DomainException;
use PDO;

final class Books
{
    public const OFFICE=['view'=>'finance','tab'=>'reports'];
    public const PORTAL=['view'=>'portal','tab'=>'documents'];
    private string $club;
    private Figures $figures;

    public function __construct(private PDO $db,private string $actor,private bool $portal=false)
    {
        $this->club=$this->access()['club_id'];
        $this->figures=new Figures($db,$this->club,$actor);
    }

    private function access(bool $write=false):array
    {
        $a=Permissions::actor($this->db,$this->actor);
        if((isset($this->club)&&$a['club_id']!==$this->club)||$a['role']==='editor'
            ||!MenuRights::allows($a,$this->portal?self::PORTAL:self::OFFICE,$write)
            ||(!$this->portal&&!in_array($a['finance_access'],$write?['write']:['read','write'],true)))
            throw new DomainException('Keine Berechtigung für diesen Kassenbericht.',403);
        if($this->portal){
            $a['portal_member']=$this->members($a['club_id'],[$this->actor])[0]??null;
            if(!$a['portal_member'])throw new DomainException('Für das Vereinsportal ist eine laufende Mitgliedschaft erforderlich.',403);
        }
        return $a;
    }

    /** Only the editable form needs the entire list. An empty selection means nobody. */
    private function members(string $club,?array $only=null):array
    {
        if($only===[])return [];
        $args=[$club,Finance::today()];
        $filter='';
        if($only!==null){
            $filter=' AND a.id IN ('.implode(',',array_fill(0,count($only),'?')).')';
            array_push($args,...$only);
        }
        return Db::run($this->db,"SELECT a.id,c.name,c.id contact,
            EXISTS(SELECT 1 FROM admission_board b JOIN actors p ON p.club_id=b.club_id AND p.id=b.actor_id
                WHERE b.club_id=a.club_id AND p.contact_id=a.contact_id AND b.enabled=1)
            OR EXISTS(SELECT 1 FROM actors p
                LEFT JOIN settings_role_assignments x ON x.actor_id=p.id AND x.club_id=p.club_id
                LEFT JOIN settings_roles r ON r.id=x.role_id AND r.club_id=x.club_id
                LEFT JOIN actor_capabilities f ON f.actor_id=p.id AND f.capability='local_finance'
                WHERE p.club_id=a.club_id AND p.contact_id=a.contact_id AND p.active=1 AND p.role<>'editor'
                AND (p.is_superuser=1 OR r.finance_access='write' OR
                    (r.finance_access IS NULL AND (p.role='treasurer' OR f.actor_id IS NOT NULL)))) board
            FROM actors a JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id
            WHERE a.club_id=? AND a.active=1 AND a.role<>'editor' AND c.archived_at IS NULL
            AND EXISTS(SELECT 1 FROM memberships m WHERE m.club_id=c.club_id AND m.contact_id=c.id
                AND m.starts_on<=? AND m.status IN ('aktiv','passiv') AND m.ends_on IS NULL)
            $filter ORDER BY c.name,a.id",$args)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function candidates(array $actor,?array $selected=null):array
    {
        $out=[];
        foreach($this->members($this->club,$selected)as$p){
            if($p['board']||$p['id']===$this->actor||$p['contact']===$actor['contact_id'])continue;
            $out[$p['id']]=['name'=>$p['name'],'contact'=>$p['contact']];
        }
        return $out;
    }

    private function signer(array $actor):?array
    {
        $authority=FinancePaymentAuthority::find($this->db,$this->actor);
        if(($authority['office']??'')!=='Kassenwart'&&empty($actor['is_superuser']))return null;
        $name=Db::run($this->db,'SELECT name FROM contacts WHERE club_id=? AND id=?',[$this->club,$actor['contact_id']])->fetchColumn();
        return ['actor'=>$this->actor,'name'=>$name?:$this->actor,'office'=>$authority['office']??'Vereinsverwaltung'];
    }

    private function row(int $year,bool $lock=false,bool $proof=false):array
    {
        if($year<2001||$year>(int)Finance::today())throw new DomainException('Bitte ein Kalenderjahr ab 2001 bis heute auswählen.');
        // A single original only needs the review assignment. Leave the stored
        // report and all journal views intact. Preserve decode failures for bad
        // or over-deep drafts instead of hiding them by removing a subtree.
        $fields=$proof&&!$lock?"state,version,published,
            IF(state='review' AND JSON_VALID(draft),
                IF(JSON_DEPTH(draft)<32,JSON_REMOVE(draft,'$.journal'),draft),draft) draft":'*';
        $row=Db::run($this->db,"SELECT $fields FROM treasury_years WHERE club_id=? AND period=?".($lock?' FOR UPDATE':''),
            [$this->club,$year])->fetch(PDO::FETCH_ASSOC);
        if(!$row)return ['state'=>'draft','version'=>0,'published'=>null,'data'=>[]];
        $row['data']=json_decode($row['draft'],true,32,JSON_THROW_ON_ERROR);
        unset($row['draft']);
        return $row;
    }

    private function edition(int $year,?int $number=null):?array
    {
        $args=[$this->club,$year];$filter='';
        if($number!==null){$filter=' AND edition=?';$args[]=$number;}
        $row=Db::run($this->db,"SELECT snapshot,digest FROM treasury_editions WHERE club_id=? AND period=? $filter
            ORDER BY edition DESC LIMIT 1",$args)->fetch();
        if(!$row)return null;
        if(!hash_equals($row['digest'],hash('sha256',$row['snapshot'])))throw new DomainException('Archivfassung beschädigt.');
        return json_decode($row['snapshot'],true,32,JSON_THROW_ON_ERROR);
    }

    private function live(int $year,?array $previous):array
    {
        $s=$this->figures->read($year);
        $s['carry_issue']=false;
        $s['prior_version']=$previous['edition']??null;
        if($previous){
            $old=$previous['source']['accounts'];
            foreach(array_unique([...array_keys($old),...array_keys($s['accounts'])])as$id){
                // An account first opened on 1 January has no closing balance in December.
                if(!isset($old[$id])&&$s['accounts'][$id]['since']===$year.'-01-01')continue;
                if(($old[$id]['end']??0)!==($s['accounts'][$id]['start']??0))$s['carry_issue']=true;
            }
        }
        return $s;
    }

    private function initial(int $year,array $actor,array $plan):array
    {
        $defaults=['plan'=>['income'=>$plan['next_income']??null,'expense'=>$plan['next_expense']??null]];
        if(!MenuRights::allows($actor,['view'=>'finance','tab'=>'tax']))return $defaults;
        try{$notes=(new TaxPreparation($this->db,$this->actor))->latestEditValues($year)['tax_year_notes'][$year]??[];}
        catch(DomainException){return $defaults;}
        $lines=[];
        foreach($notes['reserves']??[]as$r)$lines[]=$r['purpose'].' · '.($r['closing']!==''?$r['closing'].' €':'Betrag offen');
        $defaults['texts']['reserves']=implode("\n",$lines);
        if(($notes['fixed_assets_book_value']??'')!=='')$defaults['texts']['assets']='Buchwert laut Jahresangaben '.$notes['fixed_assets_book_value'].' €';
        return $defaults;
    }

    public function years():array
    {
        return $this->visibleYears($this->access());
    }

    private function visibleYears(array $actor):array
    {
        if(!$this->portal)return Db::run($this->db,'SELECT period,state FROM treasury_years WHERE club_id=? ORDER BY period DESC',
            [$this->club])->fetchAll(PDO::FETCH_KEY_PAIR);
        $years=[];
        $rows=Db::run($this->db,"SELECT period,state,IF(state='review',JSON_REMOVE(draft,'$.journal'),NULL) draft FROM treasury_years
            WHERE club_id=? AND (published IS NOT NULL OR (state='review' AND JSON_CONTAINS(draft,JSON_QUOTE(?),'$.input.auditors')))
            ORDER BY period DESC",[$this->club,$this->actor]);
        foreach($rows as$row){
            if($row['state']==='review'){
                try{$this->reviewer(json_decode($row['draft'],true,32,JSON_THROW_ON_ERROR),$actor['portal_member']);}
                catch(DomainException){continue;}
            }
            $years[$row['period']]=$row['state']==='review'?'Prüfauftrag':'Für Mitglieder';
        }
        return $years;
    }

    private function reviewer(array $data,?array $p):array
    {
        if(time()<($data['from']??PHP_INT_MAX)||time()>=($data['until']??0)||isset($data['checks'][$this->actor])
            ||!$p||$p['board']||($data['people'][$this->actor]['contact']??null)!==$p['contact'])
            throw new DomainException('Dieser Prüfauftrag ist nicht mehr verfügbar.',403);
        return ['name'=>$p['name'],'actor'=>$this->actor];
    }

    /** Choose the year and read the report under the same rights and membership snapshot. */
    public function workspace(?int $year,?string $receiptPage=null):?array
    {
        // The report and its live journal inspect the same optional tables.
        // Share schema lookups only for this read, never the rights or figures.
        return Db::read($this->db,fn()=>Database::withTableCache($this->db,function()use($year,$receiptPage){
            $actor=$this->access();
            $years=$this->visibleYears($actor);
            if($this->portal&&!$years)return null;
            $year??=$this->portal?(int)array_key_first($years):(int)Finance::today()-1;
            $page=$this->snapshot($year,$actor,false);
            if(!$this->portal&&$page['state']==='draft'&&Report::hasUnassignedPayments($page['data']['source'])
                &&MenuRights::allows($actor,['view'=>'finance','tab'=>'bank'])){
                $page['pendingBank']=['view'=>'finance','tab'=>'bank','bank_from'=>$year.'-01-01',
                    'bank_to'=>$year.'-12-31','assignment'=>'pending','bank_page'=>1];
            }
            $audit=$journal=null;
            if($receiptPage!==null&&$page['state']==='review'&&($this->portal||self::journalAllowed($actor))){
                $evidence=new Evidence($this->db,$this->club,$year);
                if($this->portal)$audit=$evidence->listing($receiptPage);
                if(isset($page['data']['journal'])){
                    $live=$audit??$evidence->movements();
                    $current=Journal::capture($live);
                    $submitted=Journal::submitted($page['data']);
                    $accounts=$this->portal?$this->figures->accounts($year):$page['liveAccounts'];
                    unset($page['liveAccounts']);
                    $available=[];
                    foreach($live['files'] as $entry=>$files)foreach($files as $file)
                        $available[$entry][$file['id']][$file['revision']]=$file['sha256'];
                    $journal=compact('submitted','current','accounts','available');
                }
            }
            return compact('years','year','page','audit','journal');
        }));
    }

    private static function journalAllowed(array $actor):bool
    {
        return MenuRights::allows($actor,['view'=>'finance','tab'=>'bank'])
            &&MenuRights::allows($actor,['view'=>'finance','tab'=>'receipts']);
    }

    public function page(int $year):array
    {
        return Db::read($this->db,fn()=>$this->snapshot($year,$this->access(),false));
    }

    public function presentation(int $year):array
    {
        $p=Db::read($this->db,fn()=>$this->snapshot($year,$this->access(),true));
        return empty($p['data']['member'])?Report::member($p['data']):$p['data'];
    }

    private function snapshot(int $year,array $a,bool $preview,bool $proof=false):array
    {
        $row=$this->row($year,proof:$proof);$d=$row['data'];
        if($this->portal){
            if($row['state']==='review'){
                $this->reviewer($d,$a['portal_member']);
                return ['state'=>'review','data'=>$d,'version'=>$row['version'],'me'=>$this->actor,'portal'=>true];
            }
            if(!$row['published']||!($approved=$this->edition($year,(int)$row['published'])))
                throw new DomainException('Keine Freigabe für dieses Jahr.',403);
            return ['state'=>'published','data'=>Report::member($approved),'version'=>$row['published'],'portal'=>true];
        }
        if(!self::journalAllowed($a))unset($d['journal']);
        $write=$a['finance_access']==='write'&&MenuRights::allows($a,self::OFFICE,true);
        $previous=$this->edition($year-1);
        $live=Database::withTableCache($this->db,fn()=>$this->live($year,$previous));
        if($row['state']==='draft'){
            $d['source']=$live;
            $d['input']??=$write?$this->initial($year,$a,$previous['input']['plan']??[]):[];
        }
        if($preview)return ['data'=>$d,'state'=>$row['state'],'version'=>$row['version']];
        $hash=Report::hash($live);
        $changed=isset($row['data']['source'])&&Report::hash($row['data']['source'])!==$hash;
        $row['data']=$d;
        $editions=Db::run($this->db,'SELECT edition,original_hash FROM treasury_editions WHERE club_id=? AND period=? ORDER BY edition DESC',
            [$this->club,$year])->fetchAll(PDO::FETCH_KEY_PAIR);
        return $row+['portal'=>false,'liveAccounts'=>$live['accounts'],'changed'=>$changed,'write'=>$write,'editions'=>$editions,
            'people'=>$write&&$row['state']==='draft'?$this->candidates($a):[],
            'signer'=>$write&&$row['state']!=='draft'?$this->signer($a):null,'source_hash'=>$hash];
    }

    public function preview(int $year,int $version):string
    {
        $p=Db::read($this->db,fn()=>$this->snapshot($year,$this->access(),true));
        if(!in_array($p['state'],['draft','review'],true)||(int)$p['version']!==$version)
            throw new DomainException('Bitte den aktuellen Stand erneut öffnen.');
        $logo=$this->figures->logo();
        if(($logo['sha256']??null)!==$p['data']['source']['logo'])throw new DomainException('Vereinslogo geändert. Bitte neu prüfen.');
        return Printout::make($p['data'],$logo);
    }

    public function pdf(int $year,int $edition,bool $member):string
    {
        $this->access();
        if($this->portal)$member=true;
        $field=$member?'member_copy':'original';$hash=$member?'member_hash':'original_hash';
        $where=$this->portal?' AND y.published=e.edition':'';
        $r=Db::run($this->db,"SELECT e.$field bytes,e.$hash digest FROM treasury_editions e JOIN treasury_years y
            ON y.club_id=e.club_id AND y.period=e.period WHERE e.club_id=? AND e.period=? AND e.edition=? $where",
            [$this->club,$year,$edition])->fetch();
        if(!$r||!hash_equals($r['digest'],hash('sha256',$r['bytes'])))throw new DomainException('PDF nicht verfügbar.',403);
        return $r['bytes'];
    }

    private function checkReady(array $d,array $signer):void
    {
        Journal::verify($d);
        if(Report::issues($d['source'],$d['input']))throw new DomainException('Bitte alle offenen Punkte vor der Freigabe klären.');
        $auditors=$d['input']['auditors'];
        $members=array_column($this->members($this->club,$auditors),null,'id');
        foreach($auditors as$id){
            $p=$members[$id]??null;
            if(!$p||$p['board']||$p['contact']!==$d['people'][$id]['contact']||$id===$signer['actor']
                ||$p['contact']===($signer['contact']??null)||($d['checks'][$id]['actor']??null)!==$id
                ||($d['checks'][$id]['digest']??null)!==$d['basis'])
                throw new DomainException('Alle ausgewählten Personen müssen unabhängig prüfen und bestätigen.');
        }
    }

    private function prepareEdition(int $year,int $version):array
    {
        $a=$this->access(true);$signer=$this->signer($a);$row=$this->row($year);
        if(!$signer||$row['state']!=='review'||(int)$row['version']!==$version)throw new DomainException('Freigabe nicht möglich. Bericht erneut öffnen.');
        $data=$row['data'];
        $this->checkReady($data,$signer+['contact'=>$a['contact_id']]);
        $logo=$this->figures->logo();
        if(($logo['sha256']??null)!==$data['source']['logo'])throw new DomainException('Vereinslogo geändert. Bericht erneut prüfen.');
        $expected=Report::hash($data);
        $data['signer']=$signer;
        $data['approved']=gmdate('c');
        $data['edition']=$version+1;
        // Render outside of the write transaction. Commit rechecks the exact state and all source values.
        $original=Printout::make($data,$logo);
        $member=Printout::make(Report::member($data),$logo);
        return compact('data','original','member','expected');
    }

    private function store(int $year,array $edition):void
    {
        $data=$edition['data'];$snapshot=Report::json($data);
        $q=$this->db->prepare('INSERT INTO treasury_editions VALUES (?,?,?,?,?,?,?,?,?)');
        foreach([$this->club,$year,$data['edition'],$snapshot,hash('sha256',$snapshot),$edition['original'],
            hash('sha256',$edition['original']),$edition['member'],hash('sha256',$edition['member'])]as$i=>$v)
            $q->bindValue($i+1,$v,in_array($i,[5,7],true)?PDO::PARAM_LOB:PDO::PARAM_STR);
        $q->execute();
    }

    private static function instant(array $post,string $key,int $default):int
    {
        $raw=Report::text($post,$key,16);
        if($raw==='')return $default;
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,new \DateTimeZone('Europe/Berlin'));
        if(!$date||$date->format('Y-m-d\TH:i')!==$raw)throw new DomainException('Datum und Uhrzeit prüfen.');
        return $date->getTimestamp();
    }

    public function evidence(int $year,?string $file=null,?string $receiptPage=null):array
    {
        return Db::read($this->db,function()use($year,$file,$receiptPage){
            if(!$this->portal||$this->snapshot($year,$this->access(),true,proof:$file!==null)['state']!=='review')
                throw new DomainException('Kein Prüfauftrag.',403);
            $records=new Evidence($this->db,$this->club,$year);
            return $file===null?$records->listing($receiptPage):$records->download($file);
        });
    }

    public function change(int $year,array $post):void
    {
        $op=Report::text($post,'decision',25);
        if($this->portal||!in_array($op,['record','save','submit','reopen','approve','publish','hide'],true))
            throw new DomainException('Unzulässige Aktion.',403);
        if(!in_array($op,['save','hide'],true)&&($post['confirm']??null)!=='1')
            throw new DomainException('Bitte die Erklärung neben dem Häkchen bestätigen.');
        $version=filter_var($post['version']??null,FILTER_VALIDATE_INT);
        if($version===false||$version<0)throw new DomainException('Bericht neu öffnen.');
        $prepared=$op==='approve'?$this->prepareEdition($year,$version):null;
        $write=match($op){
            'record'=>Transactions::rowLocked(...),
            'reopen','hide'=>Transactions::preference(...),
            default=>Db::atomic(...),
        };
        $write($this->db,function()use($year,$version,$post,$op,$prepared){
            $a=$this->access(true);
            $row=$this->row($year,true);
            if((int)$row['version']!==$version)throw new DomainException('Zwischenzeitlich geändert. Bericht neu öffnen.',409);
            $state=$row['state'];$data=$row['data'];$published=$row['published'];
            if($op==='record'){
                $id=Report::text($post,'examiner',128);
                $note=Report::text($post,'note',700);
                $person=$this->candidates($a,[$id])[$id]??null;
                if($state!=='review'||!$person||$note===''||isset($data['checks'][$id])
                    ||($data['people'][$id]['contact']??null)!==$person['contact'])
                    throw new DomainException('Prüfperson und schriftlichen Bericht prüfen.');
                $data['checks'][$id]=['actor'=>$id,'name'=>$person['name'],'recorded_by'=>$this->actor,
                    'at'=>gmdate('c'),'note'=>$note,'digest'=>$data['basis']];
            }elseif($op==='reopen'){
                if($state==='draft')throw new DomainException('Schon im Entwurf.');
                $state='draft';$published=null;
                $data=['input'=>$data['input'],'source'=>$data['source']];
            }elseif($op==='hide'){
                if(!$published||!$this->signer($a))throw new DomainException('Nur die Vereinsverwaltung oder der Kassenwart kann die Veröffentlichung zurücknehmen.');
                $published=null;
            }else{
                $source=Database::withTableCache($this->db,fn()=>$this->live($year,$this->edition($year-1)));
                $expected=in_array($op,['save','submit'],true)?Report::text($post,'source_hash',64):Report::hash($data['source']??[]);
                if(!hash_equals(Report::hash($source),$expected))throw new DomainException('Die Finanzdaten haben sich geändert. Bitte neu prüfen.',409);
                if($op==='save'||$op==='submit'){
                    if($state!=='draft')throw new DomainException('Zuerst zur Bearbeitung öffnen.');
                    $input=Report::capture($source,$post);
                    $candidates=$this->candidates($a,$input['auditors']);
                    $people=[];
                    foreach($input['auditors']as$id){
                        if(!isset($candidates[$id])||in_array($candidates[$id]['contact'],array_column($people,'contact'),true))
                            throw new DomainException('Unterschiedliche, unabhängige Vereinsmitglieder auswählen.');
                        $people[$id]=$candidates[$id];
                    }
                    $data=compact('source','input','people')+['checks'=>[],'author'=>$this->actor];
                    if($op==='submit'){
                        if($issues=Report::issues($source,$input))throw new DomainException(implode(' ',$issues));
                        $from=self::instant($post,'audit_from',time());
                        $until=self::instant($post,'audit_until',$from+7*86400);
                        if($until<=$from||$until<=time())throw new DomainException('Prüfzeitraum prüfen.');
                        $data+=compact('from','until');
                        $facts=(new Evidence($this->db,$this->club,$year))->movements();
                        $data['journal']=Journal::pack(Journal::capture($facts));
                        $state='review';
                        $data['basis']=Report::hash($data);
                    }
                }elseif($op==='approve'){
                    $signer=$this->signer($a);
                    if($state!=='review'||!$signer||$prepared['data']['signer']!==$signer
                        ||!hash_equals($prepared['expected'],Report::hash($data)))
                        throw new DomainException('Freigabe erneut prüfen.');
                    $this->checkReady($data,$signer+['contact'=>$a['contact_id']]);
                    $this->store($year,$prepared);
                    $state='approved';$data=$prepared['data'];
                }elseif($op==='publish'){
                    if($state!=='approved'||!$this->signer($a)||$this->edition($year)!==$data)
                        throw new DomainException('Zuerst den Bericht freigeben.');
                    $published=$data['edition'];
                }
            }
            $json=Report::json($data);$next=$version+1;
            if(strlen($json)>16777215)throw new DomainException('Der Kassenbericht ist zu groß. Bitte die Vereinsverwaltung informieren.');
            if($version===0)Db::run($this->db,'INSERT INTO treasury_years VALUES(?,?,?,?,?,?)',[$this->club,$year,$next,$state,$json,$published]);
            else Db::run($this->db,'UPDATE treasury_years SET version=?,state=?,draft=?,published=? WHERE club_id=? AND period=? AND version=?',
                [$next,$state,$json,$published,$this->club,$year,$version]);
            Db::run($this->db,'INSERT INTO treasury_events VALUES(?,?,?,?,?,?,?)',
                [$this->club,$year,$next,$this->actor,$op,hash('sha256',$json),gmdate('c')]);
        });
    }
}
