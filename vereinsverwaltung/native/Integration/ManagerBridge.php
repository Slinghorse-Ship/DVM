<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use DomainException;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
use PDO;
use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Verein\ProductionRuntime;
use Kulturhus\Verein\MenuRights;
require_once dirname(__DIR__,2).'/src/Auth/MenuRights.php';

// Native-only entry points can bind a session before the manager controller runs.
require_once dirname(__DIR__,2).'/src/autoload.php';

/**
 * The caller supplies ONLY the actor resolved by the existing authenticated manager
 * session. This adapter does not authenticate, read request parameters, or choose roles.
 * Both sets of tables must live on this same PDO connection. No passwords are copied.
 */
final class ManagerBridge
{
    private string $club;
    private bool $sessionBound = false;
    private ?array $lockedViewer = null;
    private ?object $page = null;
    private ?array $pageDirectory = null;
    private ?array $pageDisplay = null;

    /** Only the allowlisted read-only controller paths may span several services. */
    public function openPageRead(): ?\Closure
    {
        if (!$this->sessionBound || !$this->db instanceof \Kulturhus\Verein\MySqlDatabaseConnection
            || $this->db->inTransaction()) return null;

        $page = $this->db->beginPageRead();
        $release = function () use ($page): void {
            $this->lockedViewer = null;
            $this->page = null;
            if ($this->db->pageRead() === $page) $this->db->rollBack();
        };
        try {
            $login=$this->assertIdentity();
            [$viewer,$contact,$complete]=\Kulturhus\Verein\Permissions::pageViewer($this->db,$this->actorId,$this->club);
            if ($complete) {
                $viewer['_name']=trim((string)$login)!=='' ? $login : ($contact!==null && $contact!=='' ? $contact : $viewer['id']);
                $this->lockedViewer=$viewer;
            } else {
                $this->lockedViewer=$this->source($this->actorId,$login);
            }
            $this->page = $page;
            return $release;
        } catch (\Throwable $error) {
            $release();
            throw $error;
        }
    }

    /** Member list fallback when the native directory requires repair. */
    public static function catalogueRequest(array $query,string $method): bool
    {
        return ($query['view']??'')==='members' && !isset($query['tab'])
            && ($query['list']??'')!=='birthdays' && ManagerPage::supports($query,$method);
    }

    /** Reviewed manager reads and command preludes only. Repair and optional-schema fallbacks use the regular entry. */
    public static function bindPage(PDO $db,\Kulturhus\Native\Auth\Service $auth,#[\SensitiveParameter] string $token,bool $directory=false,bool $identityOnly=false,bool $dashboard=false,bool $lockedMovement=false): ?array
    {
        if (!$db instanceof \Kulturhus\Verein\MySqlDatabaseConnection || $db->inTransaction()
            || !ProductionRuntime::nativeManager()) return null;
        $page=$db->beginPageRead($lockedMovement);
        $bound=false;
        try {
            [$session,$renew,$display]=\Kulturhus\Verein\Permissions::authenticatePage($db,$auth,$token,$identityOnly,$dashboard);
            if ((int)$session['schema_version']!==\Kulturhus\Verein\Database::SCHEMA_VERSION) return null;
            $bridge=self::fromResolvedSession($db,$auth,$token,$session);
            $viewer=\Kulturhus\Verein\Permissions::boundPageActor($db,$bridge->actorId);
            $grants=json_decode($session['grants_json']??'[]',true,8,JSON_THROW_ON_ERROR);
            if (!$viewer || $session['name']!==$bridge->nativeUser($viewer)['name']
                || !$bridge->projectGrants($session['actor_id'],$bridge->capabilities($viewer),$grants,true)) return null;
            $bridge->lockedViewer=$viewer;
            $bridge->page=$page;
            $bridge->pageDisplay=$display?:null;
            if ($directory && ($bridge->pageDirectory=$bridge->verifiedDirectory())===null) return null;
            $release=static function()use($bridge,$db,$page,$renew):void{
                if ($bridge->page!==$page) return;
                $bridge->lockedViewer=null;
                $bridge->pageDirectory=null;
                $bridge->pageDisplay=null;
                $bridge->page=null;
                if ($db->pageRead()===$page) {
                    $db->rollBack();
                    $renew();
                }
            };
            $access=new ManagerAccess($db,$bridge);
            $bound=true;
            return [$bridge,$bridge->actorId,$bridge->club,$access,$release];
        } catch (\PDOException $error) {
            if (!in_array($error->errorInfo[1]??null,[1054,1146],true)) throw $error;
            return null;
        } finally {
            if (!$bound && $db->pageRead()===$page) $db->rollBack();
        }
    }

    /** Consume the actor just verified by the factory, without a second session lookup. */
    public static function bindSession(PDO $db,\Kulturhus\Native\Auth\Service $auth,#[\SensitiveParameter] string $token): array
    {
        $bridge = self::fromNativeSession($db,$auth,$token);
        return [$bridge,$bridge->actorId,$bridge->club];
    }
    private ?\Closure $identityGuard;
    public function __construct(private PDO $db, private string $actorId, private string $provider='legacy', ?callable $identityGuard=null)
    {
        if ($actorId === '' || strlen($actorId)>128 || preg_match('/[\x00-\x1f]/',$actorId)) throw new DomainException('Gültiger Vereinszugang erforderlich.');
        if (!in_array($provider,['legacy','native'],true)||($provider==='native'&&$identityGuard===null))throw new DomainException('Geprüfte serverseitige Anmeldequelle erforderlich.');
        if (ProductionRuntime::enabled()&&$provider!=='native')throw new DomainException('Der Produktivbetrieb benötigt den nativen Vereinszugang.');
        $this->identityGuard=$identityGuard===null?null:\Closure::fromCallable($identityGuard);
        $login=$this->assertIdentity();
        $actor=$provider==='native' ? \Kulturhus\Verein\Permissions::boundPageActor($db,$actorId) : null;
        $actor??=$this->source($actorId,$login);
        $this->actorId=$actor['id'];
        $this->club=$actor['club_id'];
    }

    public function managerClub(): string { $this->current(); return $this->club; }
    public function managerActor(): string { $this->current(); return $this->actorId; }
    public function nativeActorId(): string { return self::actorKey($this->actorId,$this->club); }
    public static function clubKey(string $club): string { return hash('sha256',"manager-club\0".$club); }
    public static function actorKey(string $actor,string $club): string { return hash('sha256',"manager-actor\0".$club."\0".$actor); }

    /** A nested service must present the very same token or authenticate independently. */
    public static function sessionGuard(PDO $db,string $actor,#[\SensitiveParameter] string $token):\Closure
    {
        $bridge=null;
        if(!\Kulturhus\Verein\Permissions::verifiedPage($db,$actor,$token)){
            $bridge=self::fromNativeSession($db,\Kulturhus\Native\Auth\Runtime::service($db),$token);
        }
        return static function()use($db,$actor,$token,$bridge):void{
            if(\Kulturhus\Verein\Permissions::verifiedPage($db,$actor,$token))return;
            $current=$bridge??self::fromNativeSession($db,\Kulturhus\Native\Auth\Runtime::service($db),$token);
            if($current->managerActor()!==$actor)throw new DomainException('Aktuelle Sitzung geändert.');
        };
    }

    public static function fromNativeSession(PDO $db,\Kulturhus\Native\Auth\Service $auth,#[\SensitiveParameter] string $token): self
    {
        return self::fromResolvedSession($db,$auth,$token,$auth->resolveManagerSession($token));
    }

    private static function fromResolvedSession(PDO $db,\Kulturhus\Native\Auth\Service $auth,#[\SensitiveParameter] string $token,array $session): self
    {
        $nativeId=$session['actor_id']??'';
        if(!is_string($nativeId)||$nativeId==='')throw new DomainException('Geprüfte Kontozuordnung fehlt.');
        $binding=$session;
        if(!$binding||!hash_equals(self::actorKey($binding['manager_actor_id'],$binding['manager_club_id']),$nativeId))throw new DomainException('Dieses Konto besitzt noch keine bestätigte Vereinszuordnung.');
        $actor=$binding['manager_actor_id'];$club=$binding['manager_club_id'];
        // The constructor consumes the just-resolved session once. Every
        // subsequent call still checks revocation, expiry and the binding.
        $guard=static function(PDO $connection,string $expectedActor)use($auth,$token,$nativeId,$actor,$club,&$session):string {
            $current=$session ?? $auth->resolveManagerSession($token);
            $session=null;
            if($expectedActor!==$actor||($current['actor_id']??null)!==$nativeId||($current['club_id']??null)!==self::clubKey($club))throw new DomainException('Sitzungszuordnung geändert.');
            if($current['manager_actor_id']!==$actor||$current['manager_club_id']!==$club)throw new DomainException('Vereinszuordnung geändert.');
            return (string)($current['login_name']??'');
        };
        $bridge=new self($db,$actor,'native',$guard);
        if($bridge->club!==$club)throw new DomainException('Vereinszuordnung geändert.');
        $bridge->sessionBound = true;
        return $bridge;
    }

    /**
     * Personal screens do not consume the projected directory. Validate the
     * authenticated actor against the source, binding, user and grants only.
     * Missing or outdated rows still take the full repair path.
     */
    public function personalAccess(): Access
    {
        if ($this->db->inTransaction()) throw new \LogicException('Persönlichen Zugang vor dem Speichervorgang herstellen.');
        return $this->personalProjectionMatches() ? new ManagerAccess($this->db,$this) : $this->access();
    }

    /** The normal path validates the binding inside the same read as the page.
     * A stale directory is repaired outside the read, then verified again. */
    public function personalPage(): array
    {
        $release=$this->openPageRead();
        if ($release===null) return [$this->personalAccess(),null];
        try {
            if ($this->personalProjectionMatches()) return [new ManagerAccess($this->db,$this),$release];
        } catch (\Throwable $error) {
            $release();
            throw $error;
        }
        $release();
        $access=$this->access();
        return [$access,$this->openPageRead()];
    }

    private function personalProjectionMatches(): bool
    {
        $actor = $this->current();
        $user = $this->nativeUser($actor);
        $rows = Db::run($this->db,
            'SELECT u.name, g.module, g.capability FROM native_users u
             JOIN native_manager_identities i ON i.native_id=u.id
             LEFT JOIN native_grants g ON g.actor_id=u.id
             WHERE u.id=? AND u.club_id=? AND u.active=1 AND i.manager_actor_id=? AND i.manager_club_id=?',
            [$user['id'], $user['club_id'], $this->actorId, $this->club]
        )->fetchAll();
        $grants = [];
        foreach ($rows as $row) {
            if ($row['module'] !== null) $grants[] = $row['module'].':'.$row['capability'];
        }
        return $rows && $rows[0]['name']===$user['name']
            && $this->projectGrants($user['id'],$this->capabilities($actor),$grants,true);
    }

    /** Call once after existing login resolution and explicit schema installation. */
    public function access(): Access
    {
        if ($this->db->inTransaction()) throw new \LogicException('Manager-Anbindung vor dem fachlichen Speichervorgang herstellen.');
        // A clean projection is a comparison, not a write. Never use projected grants as authority.
        $this->current();
        $this->db->exec('START TRANSACTION READ ONLY');
        try{
            $clean=($this->provider==='native'?$this->verifiedDirectory():$this->projectClub(true))!==null;
            $this->db->commit();
        }catch(\Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
        if($clean){$this->current();return new ManagerAccess($this->db,$this);}
        for($attempt=0;;++$attempt){
            try{
                Db::rowLocked($this->db,function(): void {
                    // One rebuild per source club. An empty target index must
                    // not serialize first-time projections of other clubs.
                    if (!Db::run($this->db,'SELECT id FROM clubs WHERE id=? FOR UPDATE',[$this->club])->fetchColumn()) {
                        throw new DomainException('Vereinszuordnung geändert.');
                    }
                    $this->current();
                    $this->projectClub();
                });
                break;
            }catch(\PDOException $error){
                if($attempt>=2||(int)($error->errorInfo[1]??0)!==1213)throw $error;
                usleep(15000*($attempt+1));
            }
        }
        return new ManagerAccess($this->db,$this);
    }

    /** Bound only to the same authenticated viewer and read-only transaction. */
    public function pageDisplay(PDO $db):?array
    {
        return $db===$this->db && $this->readingPage() ? $this->pageDisplay : null;
    }

    public function user(): array { return $this->nativeUser($this->current()); }

    /** One live role resolution per group of website decisions. */
    public function websiteCapabilities(): array
    {
        return $this->capabilities($this->current())['website'];
    }

    public function requireCapability(string $module,string $capability): array
    {
        return $this->requireCapabilities($module,[$capability]);
    }

    public function requireChatWriter():array
    {
        return $this->requireCapabilities('chat',['read','edit']);
    }

    private function requireCapabilities(string $module,array $required):array
    {
        $actor=$this->current();
        $allowed=$this->capabilities($actor)[$module]??[];
        foreach($required as $capability)if (!in_array($capability,$allowed,true)) throw new DomainException('Für diese Aktion fehlt die aktuelle Vereinsberechtigung.');
        // Chat successor selection and notification enqueue use native joins directly.
        // Refresh their complete club projection under the service's own transaction.
        if ($module==='chat' && $this->db->inTransaction() && !$this->readingPage()) $this->projectClub();
        return $this->nativeUser($actor);
    }

    public function directory(string $module): array
    {
        $this->requireCapability($module,'read');
        $read=function()use($module):array {
            // A read-only directory derives visibility directly from the current source rows.
            $rows=$this->readingPage() ? ($this->pageDirectory??$this->sourceRows(null,false)) : $this->projectClub();
            $rows=array_filter($rows,fn(array $actor):bool=>in_array('read',$this->capabilities($actor)[$module]??[],true)
                && ($module!=='chat'||$actor['_directory_visible']));
            $result=array_map($this->nativeUser(...),array_values($rows));
            usort($result,static fn(array $a,array $b):int=>[$a['name'],$a['id']]<=>[$b['name'],$b['id']]);
            return $result;
        };
        return $this->db->inTransaction()?$read():Db::atomic($this->db,$read);
    }

    /**
     * Resolve the live session, binding and source role once for a bounded
     * read. Their FOR SHARE locks last until the read-only transaction ends.
     * Never reuse a decision for a write, a caller's transaction or a custom
     * guard. No authorization data survives this callback.
     */
    public function readView(callable $render): mixed
    {
        // A second session-bound adapter (for example the API settings panel)
        // must validate its own token before grouping display checks on the page.
        if ($this->sessionBound && $this->db instanceof \Kulturhus\Verein\MySqlDatabaseConnection
            && ($page=$this->db->pageRead())!==null && $this->lockedViewer===null) {
            $this->lockedViewer=$this->current();
            $this->page=$page;
            try {
                return $render();
            } finally {
                $this->lockedViewer=null;
                $this->page=null;
            }
        }
        if (!$this->sessionBound || $this->db->inTransaction()
            || !$this->db instanceof \Kulturhus\Verein\MySqlDatabaseConnection) {
            return $render();
        }
        return Db::read($this->db, function () use ($render) {
            $this->lockedViewer = $this->current();
            try {
                return $render();
            } finally {
                $this->lockedViewer = null;
            }
        });
    }

    private function readingPage(): bool
    {
        return $this->page!==null && $this->db->pageRead()===$this->page;
    }

    private function current(): array
    {
        if ($this->lockedViewer !== null && $this->db->inTransaction()
            && ($this->page === null || $this->db->pageRead() === $this->page)
            && \Kulturhus\Verein\Infrastructure\Database\Transactions::reading($this->db)) {
            return $this->lockedViewer;
        }
        $actor=$this->source($this->actorId,$this->assertIdentity());
        if ($actor['club_id']!==$this->club) throw new DomainException('Vereinszuordnung geändert. Bitte erneut anmelden.');
        return $actor;
    }

    private function assertIdentity(): ?string
    {
        // Native Auth supplies this guard. It must throw on expired, revoked or
        // incomplete sessions and use current locking reads inside transactions.
        if ($this->identityGuard===null)return null;
        $name=($this->identityGuard)($this->db,$this->actorId);
        return is_string($name)?$name:null;
    }

    /** Current locking reads also see revocations after an earlier repeatable-read snapshot. */
    private function source(string $id,?string $loginName): array
    {
        $rows=$this->sourceRows($id,$this->db->inTransaction(),$loginName);
        return $rows[0]??throw new DomainException('Vereinszugang nicht aktiv.');
    }

    /** Apply the same role and contact visibility rules for a single actor and a complete club. */
    private function sourceRows(?string $id,bool $lock,?string $loginName=null,?array $logins=null):array
    {
        $legacy=$this->provider==='legacy';
        $sql='SELECT a.*,'.MenuRights::COLUMN.',r.website_access AS _website,r.settings_access AS _settings,r.press_access AS _press,
                c.name AS _contact,c.archived_at AS _archived,c.id AS _contact_id'.
                ($legacy?',pw.pw_user_id AS _pw_id,pw.enabled AS _enabled':'').'
            FROM actors a
            LEFT JOIN settings_role_assignments x ON x.actor_id=a.id AND x.club_id=a.club_id
            LEFT JOIN settings_roles r ON r.id=x.role_id AND r.club_id=a.club_id '.MenuRights::JOIN.'
            LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id '.
            ($legacy?'LEFT JOIN processwire_identities pw ON pw.actor_id=a.id ':'').
            'WHERE '.($id!==null?'a.id=?':'a.club_id=?').' ORDER BY a.id'.($lock?' FOR SHARE':'');
        $rows=[];
        foreach(Db::run($this->db,$sql,[$id??$this->club]) as $a){
            if(!(int)$a['active']||($legacy&&$a['_pw_id']!==null&&!(int)$a['_enabled']))continue;
            $a['menu_limits']=empty($a['is_superuser'])?MenuRights::stored($a['menu_limits']):[];
            $a['website_access']=$a['_website'];
            $a['settings_access']=$a['_settings']??($a['role']==='members'?1:0);
            $a['press_access']=$a['_press']??$a['press_access'];
            if($a['role']==='editor')$a['settings_access']=0;
            elseif(!empty($a['is_superuser'])){$a['settings_access']=1;$a['press_access']='write';}
            $a['_directory_visible']=!$a['contact_id']||($a['_contact_id']!==null&&$a['_archived']===null);
            $a['_pw_id']=(int)($a['_pw_id']??0);
            $a['name']=($a['_contact']??'')!==''?$a['_contact']:$a['id'];
            $rows[]=$a;
        }
        if(!$rows)return [];
        // The current native session already selected its account name. Keep the
        // directory lookup for other identities and providers without this field.
        if($id!==null&&$loginName!==null){
            if(trim($loginName)!=='')$rows[0]['name']=$loginName;
        }elseif($logins!==null){
            foreach($rows as &$a){
                $login=$logins[self::actorKey($a['id'],$a['club_id'])]??'';
                if(trim($login)!=='')$a['name']=$login;
            }
            unset($a);
        }else $rows=\Kulturhus\Verein\ActorNames::rows($this->db,$rows[0]['club_id'],$rows);
        foreach($rows as &$a)$a['_name']=$a['name'];
        unset($a);
        return $rows;
    }

    private function capabilities(array $actor): array
    {
        $levels=[];
        foreach (['texts','events','gallery','newsletter','social','press'] as $area) $levels[$area]=$this->level($actor,$area);
        $website=in_array('none',array_intersect_key($levels,array_flip(['texts','events','gallery'])),true)?'none'
            :(in_array('read',array_intersect_key($levels,array_flip(['texts','events','gallery'])),true)?'read':'write');
        $result=[];
        foreach (['website'=>$website,'newsletter'=>$levels['newsletter'],'social'=>$levels['social'],'press'=>$levels['press']] as $module=>$level) {
            $result[$module]=match($level){'write'=>['read','edit','publish'],'read'=>['read'],default=>[]};
            // Content/schema management is technical; communication templates,
            // recipients and scheduling use the existing module write permission.
            if ($level==='write'&&($module!=='website'||$this->technical($actor)))$result[$module][]='manage';
        }
        $result['chat']=$actor['role']==='editor'?[]:match($actor['menu_limits']['portal:chat']??'write'){
            'none'=>[], 'read'=>['read'], default=>['read','edit'],
        };
        $result['accounts']=$this->technical($actor)?['read','manage']:[];
        return $result;
    }

    private function level(array $actor,string $area): string
    {
        $level=\Kulturhus\Verein\EditorialPolicy::level($actor,$area);
        if ($level==='none'||$this->provider==='native'||!ProductionRuntime::enabled())return $level;
        return 'none';
    }

    private function technical(array $actor): bool
    {
        if ($actor['role']==='editor'||empty($actor['is_superuser']))return false;
        return $this->provider==='native'||!ProductionRuntime::enabled();
    }

    private function nativeUser(array $a): array
    {
        return ['id'=>self::actorKey($a['id'],$a['club_id']),'club_id'=>self::clubKey($a['club_id']),
            'name'=>mb_substr((string)$a['_name'],0,160,'UTF-8'),'active'=>1];
    }

    /** Two club-scoped reads independent of directory size. A mismatch goes through
     * the existing repair transaction. Only source roles determine access. */
    private function verifiedDirectory(): ?array
    {
        $bindings=$logins=[];
        $rows=Db::run($this->db,"SELECT i.native_id,i.manager_actor_id,u.club_id,u.name,u.active,ac.login_name,
                (SELECT JSON_ARRAYAGG(CONCAT(g.module,':',g.capability)) FROM native_grants g WHERE g.actor_id=i.native_id) AS grants_json
            FROM native_manager_identities i
            LEFT JOIN native_users u ON u.id=i.native_id
            LEFT JOIN native_auth_accounts ac ON ac.actor_id=u.id
            WHERE i.manager_club_id=?",[$this->club]);
        foreach($rows as $row){
            $id=$row['native_id'];
            if(isset($bindings[$id])||$row['club_id']!==self::clubKey($this->club))return null;
            $bindings[$id]=$row;
            $logins[$id]=$row['login_name'];
        }
        $actors=$this->sourceRows(null,false,null,$logins);
        foreach($actors as $actor){
            $user=$this->nativeUser($actor);
            $id=$user['id'];
            $row=$bindings[$id]??null;
            if(!$row||$row['manager_actor_id']!==$actor['id']||(int)$row['active']!==1
                ||$row['name']!==$user['name'])return null;
            $grants=json_decode($row['grants_json']??'[]',true,8,JSON_THROW_ON_ERROR);
            if(!$this->projectGrants($id,$this->capabilities($actor),$grants,true))return null;
            unset($bindings[$id]);
        }
        foreach($bindings as $old){
            if((int)$old['active']!==0||$old['grants_json']!==null)return null;
        }
        return $actors;
    }

    /** Update only bridge-owned reference rows. Legacy tables and native demo users stay unchanged. */
    private function projectClub(bool $compareOnly=false):?array
    {
        if(!$this->db->inTransaction())throw new \LogicException('Identitätsprojektion benötigt eine Transaktion.');
        $lock=$compareOnly?'':' FOR SHARE';
        $actors=$this->sourceRows(null,!$compareOnly);
        $old=Db::run($this->db,'SELECT native_id FROM native_manager_identities WHERE manager_club_id=? ORDER BY native_id'.$lock,[$this->club])->fetchAll(PDO::FETCH_COLUMN);
        $active=array_map(fn($a)=>$this->nativeUser($a)['id'],$actors);
        $ids=array_values(array_unique([...$old,...$active]));
        sort($ids,SORT_STRING);
        $bindings=[];$users=[];$grants=[];
        foreach(array_chunk($ids,200) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            foreach(Db::run($this->db,"SELECT native_id,manager_actor_id,manager_club_id FROM native_manager_identities WHERE native_id IN ($marks) ORDER BY native_id".$lock,$chunk) as $r)$bindings[$r['native_id']]=$r;
            foreach(Db::run($this->db,"SELECT id,club_id,name,active FROM native_users WHERE id IN ($marks) ORDER BY id".$lock,$chunk) as $r)$users[$r['id']]=$r;
            foreach(Db::run($this->db,"SELECT actor_id,module,capability FROM native_grants WHERE actor_id IN ($marks) ORDER BY actor_id,module,capability".$lock,$chunk) as $r)$grants[$r['actor_id']][]=$r['module'].':'.$r['capability'];
        }
        $newUsers=$newBindings=$newGrants=[];
        foreach($actors as $a){
            $u=$this->nativeUser($a);$id=$u['id'];
            $binding=$bindings[$id]??null;$projected=$users[$id]??null;
            if(!$binding&&$projected)throw new DomainException('Native Benutzerkennung bereits anderweitig vergeben.');
            if(($binding&&($binding['manager_actor_id']!==$a['id']||$binding['manager_club_id']!==$a['club_id']))||
                ($projected&&$projected['club_id']!==$u['club_id']))throw new DomainException('Ungültige native Identitätszuordnung.');
            if($compareOnly&&(!$binding||!$projected||$projected['name']!==$u['name']||(int)$projected['active']!==1))return null;
            if(!$projected){
                $newUsers[]=[$id,$u['club_id'],$u['name'],1];
            }elseif($projected['name']!==$u['name']||(int)$projected['active']!==1){
                Db::run($this->db,'UPDATE native_users SET name=?,active=1 WHERE id=?',[$u['name'],$id]);
            }
            if(!$binding)$newBindings[]=[$id,$a['id'],$a['club_id']];
            if(!$this->projectGrants($id,$this->capabilities($a),$grants[$id]??[],$compareOnly,$newGrants))return null;
        }
        foreach(array_diff($old,$active) as $id){
            if((int)($users[$id]['active']??0)===1){
                if($compareOnly)return null;
                Db::run($this->db,'UPDATE native_users SET active=0 WHERE id=?',[$id]);
            }
            if(!$this->projectGrants($id,[],$grants[$id]??[],$compareOnly,$newGrants))return null;
        }
        if(!$compareOnly){
            // Preserve FK ordering. Only this club’s validated changes are buffered.
            PreparedQueries::insertRows($this->db,'INSERT INTO native_users(id,club_id,name,active)',$newUsers);
            PreparedQueries::insertRows($this->db,'INSERT INTO native_manager_identities(native_id,manager_actor_id,manager_club_id)',$newBindings);
            PreparedQueries::insertRows($this->db,'INSERT INTO native_grants(actor_id,module,capability)',$newGrants);
        }
        return $actors;
    }

    private function projectGrants(string $id,array $capabilities,array $current,bool $compareOnly,?array &$pending=null):bool
    {
        $expected=[];
        foreach($capabilities as $module=>$caps)foreach($caps as $cap)$expected[]=$module.':'.$cap;
        sort($current,SORT_STRING);
        sort($expected,SORT_STRING);
        if($current===$expected)return true;
        if($compareOnly)return false;
        if($pending===null)throw new \LogicException('Missing projection batch.');
        if($current)Db::run($this->db,'DELETE FROM native_grants WHERE actor_id=?',[$id]);
        foreach($capabilities as $module=>$caps)foreach($caps as $cap)
            $pending[]=[$id,$module,$cap];
        return true;
    }
}
