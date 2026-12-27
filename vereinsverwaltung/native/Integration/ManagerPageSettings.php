<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use Kulturhus\Native\Language\Catalog;
use Kulturhus\Native\Shared\{Db,Identity};
use Kulturhus\Verein\{Finance,FintsScheduledSync,MySqlDatabaseConnection,Permissions,Registry,SettingsSchema};

/** Viewer settings for the current page. Independent collections must not multiply profile rows. */
final class ManagerPageSettings
{
    private static ?\WeakMap $branding=null;

    private static ?\WeakMap $editorModules=null;

    /** Only editors that need these optional tables pay for the schema check.
     * Each subsequent page (including after a migration) reads fresh flags. */
    public static function editorModules(\PDO $db):?array
    {
        if(!$db instanceof MySqlDatabaseConnection || !($page=$db->pageRead()))return null;
        self::$editorModules??=new \WeakMap();
        if(isset(self::$editorModules[$page]))return self::$editorModules[$page];
        try{
            $row=Db::run($db,"SELECT
                    (SELECT version FROM native_schema_versions WHERE module='communication') AS version,
                    COUNT(CASE WHEN table_name IN ('native_communication_documents','khcms_documents','khcms_media_policy') THEN 1 END)=3 AS documents,
                    MAX(table_name='native_communication_save_requests') AS requests,
                    MAX(table_name='native_press_event_origins') AS press,
                    MAX(table_name='native_social_event_origins') AS social,
                    MAX(table_name='khcms_media_removal_states' AND table_type='BASE TABLE') AS removal
                FROM information_schema.tables WHERE table_schema=DATABASE()
                  AND table_name IN ('native_communication_documents','khcms_documents','khcms_media_policy',
                    'native_communication_save_requests','native_press_event_origins','native_social_event_origins',
                    'khcms_media_removal_states')")->fetch();
        }catch(\PDOException $error){
            // Older installations can lack the version registry.
            if(!in_array((int)($error->errorInfo[1]??0),[1054,1146],true))throw $error;
            return null;
        }
        return self::$editorModules[$page]=[
            'documents'=>$row['documents'] && (int)$row['version']>=17,
            'requests'=>$row['requests'] && (int)$row['version']>=16,
            'press'=>(bool)$row['press'],'social'=>(bool)$row['social'],'removal'=>(bool)$row['removal'],
        ];
    }

    /** A single row per identity. LIMIT keeps this derived table outside the
     * session's locking join. Inspect only the latest run of each mapping.
     * The hint never authorizes or exposes the actual pending bank notices. */
    public static function projection():string
    {
        return "SELECT own.payload AS _display_account,own.version AS _display_version,own.updated_at AS _display_updated_at,
                c.payload AS _display_club,c.version AS _display_club_version,
                n.payload AS _display_native_club,n.version AS _display_native_version,
                lang.config_json AS _display_config_json,pref.locale AS _display_locale,
                EXISTS(SELECT 1 FROM bank_account_mappings m
                    WHERE m.club_id=a.club_id AND m.provider='fints' AND m.environment='PRODUCTION'
                      AND (SELECT l.state FROM fints_sync_runs l WHERE l.club_id=m.club_id AND l.mapping_id=m.id
                        AND l.id=(".FintsScheduledSync::LATEST_RUN_ID_SQL."))='needs_auth') AS _display_may_have_pending
            FROM (SELECT 1) viewer
            LEFT JOIN club_settings own ON own.club_id=a.club_id AND own.section=CONCAT('account:',a.id)
            LEFT JOIN club_settings c ON c.club_id=a.club_id AND c.section='club'
            LEFT JOIN native_club_settings n ON n.club_id=nu.club_id
            LEFT JOIN native_language_settings lang ON lang.club_id=nu.club_id
            LEFT JOIN native_language_preferences pref ON pref.club_id=nu.club_id AND pref.actor_id=nu.id
            LIMIT 1";
    }

    /** Same two branding sources as Identity::forClub, scoped to this verified native club. */
    public static function identity(MySqlDatabaseConnection $db,string $club): ?array
    {
        $page=$db->pageRead();
        if (!$page || !isset(self::$branding[$page][$club])) return null;
        [$manager,$row,$native]=self::$branding[$page][$club];
        return Identity::combined(Identity::storedData($native),ManagerClub::profileData($manager,$row));
    }

    public static function load(MySqlDatabaseConnection $db,ManagerAccess $access,array $query): ?array
    {
        $modules=Permissions::pageModules($db);
        if ($modules===null) return null;
        $actor=$access->managerActor();
        $club=$access->managerClub();
        $native=$access->user();
        $finance=new Finance($db,$actor);
        $registry=new Registry($db,$actor);
        $row=$access->pageDisplay($db);
        $params=[];
        $lists='NULL';
        if (($query['view']??'')==='members' && (isset($query['show_lists'])||isset($query['saved'])) && $registry->canWrite()) {
            $lists="(SELECT JSON_ARRAYAGG(JSON_OBJECT('id',l.id,'name',l.name,'filters',l.filters,'position',l.pos))
                       FROM (SELECT id,name,filters,ROW_NUMBER() OVER (ORDER BY name) pos FROM saved_lists WHERE club_id=?) l)";
            $params[]=$club;
        }
        $bank='NULL';
        if (($row['may_have_pending']??true) && $modules['fints'] && $finance->canWrite() && (($query['view']??'')!=='members' || $registry->canReadProfiles())) {
            $bank="(SELECT JSON_ARRAYAGG(JSON_OBJECT('account_id',p.account_id,'name',p.name,'phase',p.phase,
                     'started_at',p.started_at,'approval_step',p.approval_step,'imported',p.imported))
                     FROM (".Finance::pendingApprovalSql().") p)";
            $params[]=$club;
        }
        try {
            if ($row===null) {
                $sql="SELECT $lists AS saved,$bank AS pending,
                        own.payload AS account,own.version,own.updated_at,c.payload AS club,c.version AS club_version,
                        n.payload AS native_club,n.version AS native_version,lang.config_json,pref.locale
                      FROM (SELECT 1) viewer
                      LEFT JOIN club_settings own ON own.club_id=? AND own.section=?
                      LEFT JOIN club_settings c ON c.club_id=? AND c.section='club'
                      LEFT JOIN native_club_settings n ON n.club_id=?
                      LEFT JOIN native_language_settings lang ON lang.club_id=?
                      LEFT JOIN native_language_preferences pref ON pref.club_id=? AND pref.actor_id=?";
                $row=Db::run($db,$sql,[...$params,$club,'account:'.$actor,$club,
                    $native['club_id'],$native['club_id'],$native['club_id'],$native['id']])->fetch();
            } elseif ($params) {
                $row+=Db::run($db,"SELECT $lists AS saved,$bank AS pending",$params)->fetch();
            }
        } catch (\PDOException $error) {
            if (($error->errorInfo[1]??null)!==1146) throw $error;
            return null;
        }
        self::$branding??=new \WeakMap();
        self::$branding[$db->pageRead()]=[$native['club_id']=>[$club,
            $row['club']===null ? false : ['payload'=>$row['club'],'version'=>$row['club_version']],
            $row['native_club']===null ? false : ['payload'=>$row['native_club'],'version'=>$row['native_version']],
        ]];
        $saved=json_decode($row['saved']??'[]',true,16,JSON_THROW_ON_ERROR);
        usort($saved,static fn($a,$b)=>$a['position']<=>$b['position']);
        $account=$row['account']===null ? SettingsSchema::defaults('account') : json_decode($row['account'],true,512,JSON_THROW_ON_ERROR);
        $appearance=\Kulturhus\Native\Appearance\Preferences::accountState($native,
            ['manager_actor_id'=>$actor,'manager_club_id'=>$club],
            ['data'=>$account,'version'=>(int)$row['version'],'updated_at'=>$row['updated_at']??'']);
        return [
            'lists'=>$saved,
            'approvals'=>Finance::activeApprovals(json_decode($row['pending']??'[]',true,16,JSON_THROW_ON_ERROR)),
            'account'=>$account,'appearance'=>$appearance,
            'clubName'=>(string)(json_decode($row['club']??$row['native_club']??'{}',true,32,JSON_THROW_ON_ERROR)['name']??''),
            'language'=>(new Catalog($db,$access))->preparePage($row['config_json'],$row['locale']),
        ];
    }
}
