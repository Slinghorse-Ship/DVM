<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use DomainException;
use PDO;
use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Verein\ProductionRuntime;

require_once dirname(__DIR__,2).'/src/Infrastructure/Runtime/ProductionRuntime.php';
require_once dirname(__DIR__,2).'/src/Communication/EditorialPolicy.php';

/**
 * The caller supplies ONLY the actor resolved by the existing authenticated manager
 * session. This adapter does not authenticate, read request parameters, or choose roles.
 * Both sets of tables must live on this same PDO connection. No passwords are copied.
 */
final class ManagerBridge
{
    private string $club;
    private ?\Closure $identityGuard;
    public function __construct(private PDO $db, private string $actorId, private string $provider='legacy', ?callable $identityGuard=null)
    {
        if ($actorId === '' || strlen($actorId)>128 || preg_match('/[\x00-\x1f]/',$actorId)) throw new DomainException('Gültiger Vereinszugang erforderlich.');
        if (!in_array($provider,['legacy','native'],true)||($provider==='native'&&$identityGuard===null))throw new DomainException('Geprüfte serverseitige Anmeldequelle erforderlich.');
        if (ProductionRuntime::enabled()&&$provider!=='native')throw new DomainException('Der Produktivbetrieb benötigt den nativen Vereinszugang.');
        $this->identityGuard=$identityGuard===null?null:\Closure::fromCallable($identityGuard);
        $actor=$this->source($actorId,$this->assertIdentity());$this->actorId=$actor['id'];$this->club=$actor['club_id'];
    }

    public function managerClub(): string { $this->current(); return $this->club; }
    public function managerActor(): string { $this->current(); return $this->actorId; }
    public function nativeActorId(): string { return self::actorKey($this->actorId,$this->club); }
    public static function clubKey(string $club): string { return hash('sha256',"manager-club\0".$club); }
    public static function actorKey(string $actor,string $club): string { return hash('sha256',"manager-actor\0".$club."\0".$actor); }

    public static function fromNativeSession(PDO $db,\Kulturhus\Native\Auth\Service $auth,#[\SensitiveParameter] string $token): self
    {
        $session=$auth->resolveManagerSession($token);$nativeId=$session['actor_id']??'';
        if(!is_string($nativeId)||$nativeId==='')throw new DomainException('Geprüfte Kontozuordnung fehlt.');
        $binding=$session;
        if(!$binding||!hash_equals(self::actorKey($binding['manager_actor_id'],$binding['manager_club_id']),$nativeId))throw new DomainException('Dieses Konto besitzt noch keine bestätigte Vereinszuordnung.');
        $actor=$binding['manager_actor_id'];$club=$binding['manager_club_id'];
        $guard=static function(PDO $connection,string $expectedActor)use($auth,$token,$nativeId,$actor,$club):string {
            $current=$auth->resolveManagerSession($token);
            if($expectedActor!==$actor||($current['actor_id']??null)!==$nativeId||($current['club_id']??null)!==self::clubKey($club))throw new DomainException('Sitzungszuordnung geändert.');
            if($current['manager_actor_id']!==$actor||$current['manager_club_id']!==$club)throw new DomainException('Vereinszuordnung geändert.');
            return (string)($current['login_name']??'');
        };
        $bridge=new self($db,$actor,'native',$guard);
        if($bridge->managerClub()!==$club)throw new DomainException('Vereinszuordnung geändert.');
        return $bridge;
    }

    /** Call once after existing login resolution and explicit schema installation. */
    public function access(): Access
    {
        if ($this->db->inTransaction()) throw new \LogicException('Manager-Anbindung vor dem fachlichen Speichervorgang herstellen.');
        // A clean projection is a comparison, not a write. Never use projected grants as authority.
        $this->current();
        $this->db->exec('START TRANSACTION READ ONLY');
        try{
            $clean=$this->projectClub(true)!==null;
            $this->db->commit();
        }catch(\Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
        if($clean){$this->current();return new ManagerAccess($this->db,$this);}
        for($attempt=0;;++$attempt){
            try{
                Db::atomic($this->db,function(): void { $this->current(); $this->projectClub(); });
                break;
            }catch(\PDOException $error){
                if($attempt>=2||(int)($error->errorInfo[1]??0)!==1213)throw $error;
                usleep(15000*($attempt+1));
            }
        }
        return new ManagerAccess($this->db,$this);
    }

    public function user(): array { return $this->nativeUser($this->current()); }

    public function requireCapability(string $module,string $capability): array
    {
        $actor=$this->current();
        if (!in_array($capability,$this->capabilities($actor)[$module]??[],true)) throw new DomainException('Für diese Aktion fehlt die aktuelle Vereinsberechtigung.');
        // Chat successor selection and notification enqueue use native joins directly.
        // Refresh their complete club projection under the service's own transaction.
        if ($module==='chat' && $this->db->inTransaction()) $this->projectClub();
        return $this->nativeUser($actor);
    }

    public function directory(string $module): array
    {
        $this->requireCapability($module,'read');
        $read=function()use($module):array {
            $rows=$this->projectClub();
            $rows=array_filter($rows,fn(array $actor):bool=>in_array('read',$this->capabilities($actor)[$module]??[],true)
                && ($module!=='chat'||$actor['_directory_visible']));
            $result=array_map($this->nativeUser(...),array_values($rows));
            usort($result,static fn(array $a,array $b):int=>[$a['name'],$a['id']]<=>[$b['name'],$b['id']]);
            return $result;
        };
        return $this->db->inTransaction()?$read():Db::atomic($this->db,$read);
    }

    private function current(): array
    {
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
    private function sourceRows(?string $id,bool $lock,?string $loginName=null):array
    {
        $legacy=$this->provider==='legacy';
        $sql='SELECT a.*,r.website_access AS _website,r.settings_access AS _settings,r.press_access AS _press,
                c.name AS _contact,c.archived_at AS _archived,c.id AS _contact_id'.
                ($legacy?',pw.pw_user_id AS _pw_id,pw.enabled AS _enabled':'').'
            FROM actors a
            LEFT JOIN settings_role_assignments x ON x.actor_id=a.id AND x.club_id=a.club_id
            LEFT JOIN settings_roles r ON r.id=x.role_id AND r.club_id=a.club_id
            LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id '.
            ($legacy?'LEFT JOIN processwire_identities pw ON pw.actor_id=a.id ':'').
            'WHERE '.($id!==null?'a.id=?':'a.club_id=?').' ORDER BY a.id'.($lock?' FOR SHARE':'');
        $rows=[];
        foreach(Db::run($this->db,$sql,[$id??$this->club]) as $a){
            if(!(int)$a['active']||($legacy&&$a['_pw_id']!==null&&!(int)$a['_enabled']))continue;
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
        $result['chat']=$actor['role']==='editor'?[]:['read','edit'];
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
        foreach($actors as $a){
            $u=$this->nativeUser($a);$id=$u['id'];
            $binding=$bindings[$id]??null;$projected=$users[$id]??null;
            if(!$binding&&$projected)throw new DomainException('Native Benutzerkennung bereits anderweitig vergeben.');
            if(($binding&&($binding['manager_actor_id']!==$a['id']||$binding['manager_club_id']!==$a['club_id']))||
                ($projected&&$projected['club_id']!==$u['club_id']))throw new DomainException('Ungültige native Identitätszuordnung.');
            if($compareOnly&&(!$binding||!$projected||$projected['name']!==$u['name']||(int)$projected['active']!==1))return null;
            if(!$projected){
                Db::run($this->db,'INSERT INTO native_users(id,club_id,name,active) VALUES(?,?,?,1)',[$id,$u['club_id'],$u['name']]);
            }elseif($projected['name']!==$u['name']||(int)$projected['active']!==1){
                Db::run($this->db,'UPDATE native_users SET name=?,active=1 WHERE id=?',[$u['name'],$id]);
            }
            if(!$binding)Db::run($this->db,'INSERT INTO native_manager_identities(native_id,manager_actor_id,manager_club_id) VALUES(?,?,?)',[$id,$a['id'],$a['club_id']]);
            if(!$this->projectGrants($id,$this->capabilities($a),$grants[$id]??[],$compareOnly))return null;
        }
        foreach(array_diff($old,$active) as $id){
            if((int)($users[$id]['active']??0)===1){
                if($compareOnly)return null;
                Db::run($this->db,'UPDATE native_users SET active=0 WHERE id=?',[$id]);
            }
            if(!$this->projectGrants($id,[],$grants[$id]??[],$compareOnly))return null;
        }
        return $actors;
    }

    private function projectGrants(string $id,array $capabilities,array $current,bool $compareOnly):bool
    {
        $expected=[];
        foreach($capabilities as $module=>$caps)foreach($caps as $cap)$expected[]=$module.':'.$cap;
        sort($current,SORT_STRING);
        sort($expected,SORT_STRING);
        if($current===$expected)return true;
        if($compareOnly)return false;
        Db::run($this->db,'DELETE FROM native_grants WHERE actor_id=?',[$id]);
        foreach($capabilities as $module=>$caps)foreach($caps as $cap)
            Db::run($this->db,'INSERT INTO native_grants(actor_id,module,capability) VALUES(?,?,?)',[$id,$module,$cap]);
        return true;
    }
}
