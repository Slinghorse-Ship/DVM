<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
require_once dirname(__DIR__, 1).'/Infrastructure/Runtime/ProductionRuntime.php';
require_once __DIR__.'/MenuRights.php';
require_once __DIR__.'/MenuRequest.php';
final class Permissions
{
    private const PRESS="COALESCE(r.press_access,a.press_access)";
    private const MINUTES="COALESCE(r.minutes_access,a.minutes_access,CASE WHEN a.role IN ('member','members','treasurer') THEN 'read' ELSE 'none' END)";
    private const ROLE_COLUMNS=MenuRights::COLUMN.",a.*,fc.actor_id AS _local_finance,r.website_access,r.members_access,r.finance_access,r.settings_access,r.inventory_access,r.loans_access,r.documents_access,".self::PRESS." AS press_access,".self::MINUTES." AS minutes_access";
    private const ROLE_JOINS="LEFT JOIN settings_role_assignments x ON x.actor_id=a.id AND x.club_id=a.club_id LEFT JOIN settings_roles r ON r.id=x.role_id AND r.club_id=x.club_id
            LEFT JOIN actor_capabilities fc ON fc.actor_id=a.id AND fc.capability='local_finance' AND r.finance_access IS NULL".MenuRights::JOIN;

    /** The outer locking read includes the token, binding, actor and current role rows. */
    public static function managerPageQuery(bool $withDisplay=true,bool $identityOnly=false,bool $dashboard=false): array
    {
        // Commands and badge reads do not render a menu. Keep
        // the login and contact fallback needed for identity verification.
        if ($identityOnly) {
            $withDisplay=false;
            $facts="SELECT ac.login_name,COALESCE(NULLIF(c.name,''),a.id) AS fallback_name
                FROM (SELECT 1) viewer LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id LIMIT 1";
            $args=[];
        } else {
            [$facts,$args]=NavigationFacts::projection(null,null,$withDisplay,$dashboard);
        }
        $display=$withDisplay?'display_settings.*,':'';
        $settings=$withDisplay?'JOIN LATERAL ('.\Kulturhus\Native\Integration\ManagerPageSettings::projection().') display_settings ON TRUE':'';
        $sql="SELECT $display
              (SELECT MAX(version) FROM schema_migrations) AS _auth_schema_version,
              ac.actor_id AS _auth_actor_id,ac.login_name AS _auth_login_name,ac.email AS _auth_email,
              ac.suspended AS _auth_suspended,ac.active AS _auth_active,ac.verified AS _auth_verified,
              ac.email_factor AS _auth_email_factor,ac.factor_email AS _auth_factor_email,
              IF(ac.password_hash IS NULL,NULL,1) AS _auth_password_hash,
              nu.club_id AS _auth_club_id,nu.name AS _auth_name,mi.manager_club_id AS _auth_manager_club_id,mi.manager_actor_id AS _auth_manager_actor_id,
              sess.duration_mode AS _auth_session_mode,sess.created_at AS _auth_session_created_at,sess.expires_at AS _auth_session_expires_at,
              (SELECT JSON_ARRAYAGG(CONCAT(g.module,':',g.capability)) FROM native_grants g WHERE g.actor_id=nu.id) AS _auth_grants_json,
              office.enabled AS locked_office,f.*,1 AS _end_menu_fields,".self::ROLE_COLUMNS."
            FROM native_auth_sessions sess
            JOIN native_auth_accounts ac ON ac.id=sess.account_id
            JOIN native_users nu ON nu.id=ac.actor_id
            JOIN native_manager_identities mi ON mi.native_id=nu.id
            JOIN actors a ON a.id=mi.manager_actor_id AND a.club_id=mi.manager_club_id
            ".self::ROLE_JOINS."
            LEFT JOIN admission_board office ON office.club_id=a.club_id AND office.actor_id=a.id
            JOIN LATERAL ($facts) f ON TRUE
            $settings
            WHERE sess.token_hash=? AND sess.revoked_at IS NULL AND sess.expires_at>?
              AND ac.active=1 AND ac.verified=1 AND nu.active=1 AND a.active=1 FOR SHARE";
        return [$sql,$args];
    }

    private static ?\WeakMap $verifiedSessions=null;

    /** Only the joined session read can attest to the account and binding locks.
     * A standalone navigation projection or another viewer cannot do this. */
    public static function verifiedPage(PDO $db,string $actor,#[\SensitiveParameter] ?string $token=null):bool
    {
        if(!$db instanceof MySqlDatabaseConnection||!($page=$db->pageRead()))return false;
        $hash=self::$verifiedSessions[$page][$actor]??null;
        return $hash!==null&&($token===null||hash_equals($hash,hash('sha256',$token)));
    }

    /** Install only the viewer actually authenticated on this connection and transaction. */
    public static function authenticatePage(MySqlDatabaseConnection $db,\Kulturhus\Native\Auth\Service $auth,#[\SensitiveParameter] string $token,bool $identityOnly=false,bool $dashboard=false): array
    {
        $page=$db->pageRead() ?? throw new \LogicException('Eine Lesetransaktion ist erforderlich.');
        [$session,$columns,$renew,$display]=$auth->managerPageSession($db,$token,$identityOnly,$dashboard);
        [$facts,$actor]=self::splitFacts($columns);
        $facts['schema_version']=(int)$session['schema_version'];
        if ($actor['id']!==$session['manager_actor_id'] || $actor['club_id']!==$session['manager_club_id']) {
            throw new DomainException('Vereinszuordnung geändert.');
        }
        $actor=self::effectiveActor($actor);
        self::$pageActors ??= new \WeakMap();
        self::$pageFacts ??= new \WeakMap();
        self::$pageActors[$page]=[$actor['id']=>$actor];
        self::$pageFacts[$page]=[$actor['id']=>$facts];
        self::$verifiedSessions??=new \WeakMap();
        self::$verifiedSessions[$page]=[$actor['id']=>hash('sha256',$token)];
        return [$session,$renew,$display];
    }

    /** Expose only the feature flag, never the club's tax settings. */
    public static function pageDepreciation(PDO $db,string $id):?bool
    {
        if(!self::verifiedPage($db,$id))return null;
        $facts=self::$pageFacts[$db->pageRead()][$id]??[];
        return array_key_exists('tax',$facts)?WorkspaceAccess::usesDepreciation($facts['tax']):null;
    }

    /** Ordinary menu hints are insufficient for private dashboard data. */
    public static function dashboardViewer(PDO $db,string $id):?array
    {
        if(!self::verifiedPage($db,$id))return null;
        $facts=self::$pageFacts[$db->pageRead()][$id]??[];
        if(!array_key_exists('locked_profile_id',$facts))return null;
        $profile=$facts['person']?['id'=>$facts['locked_profile_id'],'name'=>$facts['contact_name']]:null;
        return [$profile,(bool)$facts['chair']];
    }

    /** Schema flags from the current page only. No account data is returned. */
    public static function pageModules(PDO $db): ?array
    {
        if (!$db instanceof MySqlDatabaseConnection || !($page=$db->pageRead())) return null;
        $rows=self::$pageFacts[$page]??[];
        if (!$rows || !isset(reset($rows)['workflows'])) return null;
        return array_intersect_key(reset($rows),[
            'fints'=>true,'funding_tables'=>true,'workflows'=>true,'inspections'=>true,
            'bank_sources'=>true,'bank_groups'=>true,'excess_returns'=>true,
            'outgoing_invoices'=>true,'reimbursement_actions'=>true,'schema_version'=>true,
        ]);
    }

    public static function boundPageActor(PDO $db,string $id): ?array
    {
        if (!$db instanceof MySqlDatabaseConnection || !($page=$db->pageRead())) return null;
        $a=self::$pageActors[$page][$id]??null;
        $facts=self::$pageFacts[$page][$id]??null;
        if (!$a || !$facts) return null;
        $a['_name']=trim((string)$facts['login_name'])!=='' ? $facts['login_name'] : $facts['fallback_name'];
        return $a;
    }

    private static function splitFacts(array $columns): array
    {
        $end=array_search('_end_menu_fields',array_keys($columns),true);
        if ($end===false) throw new \LogicException('Akteur fehlt.');
        return [array_slice($columns,0,$end,true),array_slice($columns,$end+1,null,true)];
    }

    public static function finance(PDO $db,string $actor,bool $write=false):array
    {
        $current=self::actor($db,$actor);
        if(!in_array($current['finance_access'],$write?['write']:['read','write'],true))throw new DomainException('Finanzberechtigung erforderlich.');
        return $current;
    }
    private static ?\WeakMap $navigationActors=null;
    private static ?\WeakMap $pageActors=null;
    private static ?\WeakMap $pageFacts=null;

    /** Only the authenticated native viewer can initialize a page snapshot. */
    public static function pageViewer(MySqlDatabaseConnection $db,string $id,string $club): array
    {
        $page=$db->pageRead() ?? throw new \LogicException('Eine Lesetransaktion ist erforderlich.');
        $facts=null;
        $a=self::readActor($db,$id,ProductionRuntime::nativeManager() ? $club : null,$facts);
        if ($a['club_id']!==$club) throw new DomainException('Vereinszuordnung geändert.');
        self::$pageActors ??= new \WeakMap();
        self::$pageActors[$page]=[$id=>$a];
        if ($facts!==null) {
            self::$pageFacts ??= new \WeakMap();
            self::$pageFacts[$page]=[$id=>$facts];
        }
        return [$a,$facts['contact_name']??null,$facts!==null];
    }

    public static function menuReadable(PDO $db): bool
    {
        return !$db->inTransaction() || ($db instanceof MySqlDatabaseConnection && $db->pageRead() !== null);
    }
    private static ?\WeakMap $navigationBoard=null;
    /** One read-only menu calculation; service and later request checks stay live. */
    public static function navigationRead(callable $read):array
    {
        if(self::$navigationActors!==null)return $read();
        self::$navigationActors=new \WeakMap();
        self::$navigationBoard=new \WeakMap();
        try{return $read();}finally{self::$navigationActors=self::$navigationBoard=null;}
    }
    /** Load viewer facts before building the menu, never for a direct action. */
    public static function menuFacts(PDO $db,string $id,?string $club): ?array
    {
        if (self::$navigationBoard===null || !self::menuReadable($db) || !ProductionRuntime::nativeManager()) return null;
        $page=$db instanceof MySqlDatabaseConnection ? $db->pageRead() : null;
        $row=null;
        try {
            if ($page===null && $club!==null && !isset(self::$navigationActors[$db][$id])) {
                $actor=self::readActor($db,$id,$club,$row);
                if ($actor['club_id']!==$club) return null;
                $actors=self::$navigationActors[$db]??[];
                $actors[$id]=$actor;
                self::$navigationActors[$db]=$actors;
            } else {
                $actor=self::actor($db,$id);
                $row=$page!==null ? self::$pageFacts[$page][$id]??null : null;
            }
        } catch (DomainException) {
            return null;
        }
        if (!isset($row['board'])) $row=NavigationFacts::load($db,$actor);
        if ($row!==null) {
            $entries=self::$navigationBoard[$db]??[];
            $entries[$actor['club_id']][$id]=(bool)$row['board'];
            self::$navigationBoard[$db]=$entries;
        }
        return $row;
    }

    /** Cache both positive and negative board decisions only when drawing the menu. */
    public static function boardMember(PDO $db,string $club,string $actor):bool
    {
        if ($db instanceof MySqlDatabaseConnection && ($page=$db->pageRead())!==null) {
            $facts=self::$pageFacts[$page][$actor]??[];
            if (array_key_exists('locked_office',$facts) && (self::$pageActors[$page][$actor]['club_id']??null)===$club) {
                return (int)$facts['locked_office']===1;
            }
        }
        $menu = self::$navigationBoard !== null && self::menuReadable($db);
        if ($menu && isset(self::$navigationBoard[$db][$club][$actor])) {
            return self::$navigationBoard[$db][$club][$actor];
        }
        $sql = 'SELECT 1 FROM admission_board WHERE club_id=? AND actor_id=? AND enabled=1';
        $enabled = (bool)DocumentCatalog::query($db, $sql.($db->inTransaction() ? ' FOR SHARE' : ''), [$club,$actor])->fetchColumn();
        if ($menu) {
            $entries = self::$navigationBoard[$db] ?? [];
            $entries[$club][$actor] = $enabled;
            self::$navigationBoard[$db] = $entries;
        }
        return $enabled;
    }
    /** Reuse one locked principal only inside the fresh read-only transaction owned here. */
    private static ?array $readPrincipal=null;
    public static function lockedRead(PDO $db,string $id,callable $read):mixed
    {
        if($db->inTransaction())throw new \LogicException('A fresh read transaction is required.');
        $previous=self::$readPrincipal;
        $db->exec('START TRANSACTION READ ONLY');
        try{
            self::$readPrincipal=[$db,$id,self::readActor($db,$id)];
            $result=$read();
            $db->commit();
            return $result;
        }catch(\Throwable $error){
            if($db->inTransaction())$db->rollBack();
            throw $error;
        }finally{
            self::$readPrincipal=$previous;
        }
    }
    public static function actor(PDO $db,string $id):array
    {
        $actor=self::roleActor($db,$id);
        return empty($actor['menu_limits'])?$actor:MenuRequest::scope($actor);
    }
    // MySQL repeats field metadata for every device. Keep the same locked
    // role joins and effective permissions, with one positional payload.
    private const NOTICE_FIELDS=[
        'id'=>'a.id','club_id'=>'a.club_id','role'=>'a.role','contact_id'=>'a.contact_id',
        'active'=>'a.active','is_superuser'=>'a.is_superuser','_local_finance'=>'fc.actor_id',
        'website_access'=>'r.website_access','members_access'=>'r.members_access',
        'finance_access'=>'r.finance_access','settings_access'=>'r.settings_access',
        'inventory_access'=>'r.inventory_access','loans_access'=>'r.loans_access',
        'documents_access'=>'r.documents_access','press_access'=>self::PRESS,'minutes_access'=>self::MINUTES,
    ];

    public static function documentNoticeActor(PDO $db,string $id):array
    {
        if(!$db->inTransaction()||self::$readPrincipal!==null
            ||($db instanceof MySqlDatabaseConnection&&$db->pageRead()!==null))return self::actor($db,$id);
        $actor=self::readActor($db,$id,notice:true);
        return empty($actor['menu_limits'])?$actor:MenuRequest::scope($actor);
    }

    /** Full role for calculating candidate destinations and displaying role assignments. */
    public static function roleActor(PDO $db,string $id):array
    {
        if ($db instanceof MySqlDatabaseConnection && ($page=$db->pageRead()) !== null) {
            // readActor takes shared locks on the active actor and effective role.
            self::$pageActors ??= new \WeakMap();
            $actors = self::$pageActors[$page] ?? [];
            if (isset($actors[$id])) return $actors[$id];
            $actors[$id] = self::readActor($db,$id);
            self::$pageActors[$page] = $actors;
            return $actors[$id];
        }
        $scope=self::$readPrincipal;
        if($scope!==null&&$scope[0]===$db&&$scope[1]===$id&&$db->inTransaction())return $scope[2];
        if(self::$navigationActors===null||$db->inTransaction())return self::readActor($db,$id);
        $actors=self::$navigationActors[$db]??[];
        if(isset($actors[$id]))return $actors[$id];
        $a=self::readActor($db,$id);$actors[$id]=$a;self::$navigationActors[$db]=$actors;return $a;
    }
    private static ?\WeakMap $actorStatements=null;

    /** One locked operation. Reuse only the prepared SQL, never a role or a decision. */
    public static function withActorStatement(PDO $db,callable $work):mixed
    {
        if(!$db->inTransaction())throw new \LogicException('Actor statement requires a transaction.');
        return self::lendActorStatement($db,$work);
    }

    /** One bounded worker invocation. Only the prepared statement survives
     * a commit. Every locked read binds its actor again and closes the cursor. */
    public static function withWorkerActorStatement(PDO $db,callable $work):mixed
    {
        if($db->inTransaction())throw new \LogicException('Worker must own its transactions.');
        return self::lendActorStatement($db,$work);
    }

    private static function lendActorStatement(PDO $db,callable $work):mixed
    {
        self::$actorStatements??=new \WeakMap();
        if(isset(self::$actorStatements[$db]))return $work();
        self::$actorStatements[$db]=[];
        try{return $work();}finally{unset(self::$actorStatements[$db]);}
    }

    private static function readActor(PDO $db,string $id,?string $club=null,?array &$facts=null,bool $notice=false):array
    {
        $lock=$db->inTransaction()?' FOR SHARE':'';
        // The capability key is unique per actor. Read the fallback with the role under the same lock.
        $fields='';
        $join='';
        $parameters=[];
        if ($club!==null) {
            [$projection,$parameters]=NavigationFacts::projection($club,$id);
            $fields='f.*,1 AS _end_menu_fields,';
            $join=" JOIN ($projection) f ON TRUE ";
        }
        // Background jobs and ProcessWire users must observe a disabled
        // binding in the same statement as the role. actor_id is unique.
        // The outer FOR SHARE also protects an existing binding when locked.
        $checkBinding=!ProductionRuntime::nativeManager();
        $bindingColumn=$checkBinding?',CASE WHEN pw.actor_id IS NULL THEN 1 ELSE pw.enabled END AS _binding_enabled':'';
        $bindingJoin=$checkBinding?'LEFT JOIN processwire_identities pw ON pw.actor_id=a.id':'';
        $columns=self::ROLE_COLUMNS;
        if($notice){
            static $projection=null;
            $columns=$projection??=MenuRights::COLUMN.',JSON_ARRAY('.implode(',',self::NOTICE_FIELDS).') AS notice_fields';
        }
        $sql="SELECT {$fields}".$columns."$bindingColumn FROM actors a ".self::ROLE_JOINS."
            $bindingJoin $join WHERE a.id=? AND a.active=1".$lock;
        try {
            $reuse=$club===null && $lock!=='' && isset(self::$actorStatements[$db]);
            $q=$reuse ? (self::$actorStatements[$db][$sql]??null) : null;
            // Lend a single handle exclusively until its cursor is closed.
            if($reuse)self::$actorStatements[$db]=[];
            $q??=$db->prepare($sql);
            $q->execute([...$parameters,$id]);
            $a=$q->fetch(PDO::FETCH_ASSOC);
            if($reuse){
                $q->closeCursor();
                self::$actorStatements[$db]=[$sql=>$q];
            }
        } catch (\PDOException $error) {
            if ($club===null || ($error->errorInfo[1]??null)!==1146) throw $error;
            return self::readActor($db,$id);
        }
        if ($a && $club!==null) {
            [$facts,$a]=self::splitFacts($a);
        }
        if($a&&$notice){
            static $keys=null;
            $a+=array_combine($keys??=array_keys(self::NOTICE_FIELDS),json_decode($a['notice_fields'],true,8,JSON_THROW_ON_ERROR));
            unset($a['notice_fields']);
        }
        if(!$a)throw new DomainException('Zugang nicht aktiv.');
        if($db instanceof MySqlDatabaseConnection)$db->checkManagerClub($a['club_id']);
        if($checkBinding){
            if(empty($a['_binding_enabled']))throw new DomainException('Kontozuordnung gesperrt.');
            unset($a['_binding_enabled']);
        }
        return self::effectiveActor($a);
    }
    /** Same role resolution for the personal actor and a batch of document participants. */
    public static function documentLevel(array $actor): string
    {
        if ($actor['role']==='editor') return 'none';
        if (!empty($actor['is_superuser'])) return 'write';
        return $actor['documents_access'] ?? ($actor['role']==='members'?'write':'none');
    }

    private static function effectiveActor(array $a):array
    {
        // The editorial login is always a separate trust boundary, even with a corrupt assignment.
        if($a['role']==='editor'){$a['members_access']='none';$a['finance_access']='none';$a['settings_access']=0;$a['minutes_access']='none';}
        if($a['members_access']===null)$a['members_access']=$a['role']==='members'?'write':'none';
        if($a['finance_access']===null)$a['finance_access']=($a['role']==='treasurer'||isset($a['_local_finance']))?'write':'none';
        unset($a['_local_finance']);
        if($a['settings_access']===null)$a['settings_access']=$a['role']==='members'?1:0;
        $a['documents_access']=self::documentLevel($a);
        foreach(['inventory_access','loans_access'] as $field){if($a['role']==='editor')$a[$field]='none';elseif($a[$field]===null)$a[$field]=$a['role']==='members'?'write':'none';}
        // Only an explicitly assigned central superuser receives full technical rights.
        // Board office and personal voting eligibility are intentionally not inferred here.
        if($a['role']!=='editor'&&!empty($a['is_superuser'])){foreach(['members_access','finance_access','inventory_access','loans_access','press_access','minutes_access'] as $field)$a[$field]='write';$a['settings_access']=1;}
        $limits=MenuRights::stored($a['menu_limits']??null);
        unset($a['menu_limits']);
        if($limits&&empty($a['is_superuser']))$a['menu_limits']=$limits;
        return $a;
    }
}
