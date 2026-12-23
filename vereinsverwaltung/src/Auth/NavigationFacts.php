<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use Kulturhus\Native\Integration\ManagerBridge;
use PDO;

/**
 * Display only. The original workspace and services always check direct requests.
 * One row per viewer, including when several memberships or offices match.
 */
final class NavigationFacts
{
    private const MODULE_TABLES = [
        'inspections'=>['dwf_inspections','dwf_inspection_versions'],
        'workflows'=>['dwf_folders','dwf_templates','dwf_template_versions','dwf_documents',
            'dwf_document_versions','dwf_activities','dwf_attachments','dwf_signatures','dwf_signature_files','dwf_reminders'],
        'wallets'=>['member_card_wallet_accounts'],
        'cards'=>['member_card_heads'],
        'fints'=>['fints_sync_runs'],
        'bank_sources'=>['bank_transaction_sources'],
        'bank_groups'=>['bank_payment_groups','bank_payment_group_items','bank_payment_group_links'],
        'outgoing_invoices'=>['outgoing_invoices'],
        'reimbursement_actions'=>['finance_reimbursement_actions'],
        'excess_returns'=>['finance_excess_returns'],
        'funding_tables'=>['finance_allocation_funding','finance_partial_returns','finance_partial_return_items'],
    ];

    /** MySQL resolves table names at prepare time even for an impossible predicate.
     * A missing module takes the existing fallback in Auth\Service. No business
     * rows are read here and no check is cached across transactions. */
    private static function moduleProjection(bool $complete):string
    {
        $columns=[];
        $tables=array_merge(...array_values(self::MODULE_TABLES));
        foreach(self::MODULE_TABLES as $field=>$names){
            $size=count($names);
            if($complete){
                $value=$field==='funding_tables'?$size:1;
            }else{
                $value="COUNT(CASE WHEN table_name IN ('".implode("','",$names)."') THEN 1 END)";
                if($field!=='funding_tables')$value.="=$size";
            }
            $columns[]="$value AS $field";
        }
        $select='SELECT '.implode(', ',$columns);
        if($complete)return $select.' WHERE NOT EXISTS (SELECT 1 FROM '.implode(',',$tables).' WHERE FALSE)';
        return $select." FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('".implode("','",$tables)."')";
    }

    /** Returns the same projection for a standalone menu or a joined viewer read. */
    public static function projection(?string $club,?string $id,bool $complete=false,bool $dashboard=false): array
    {
        $today=date('Y-m-d');
        $berlin=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
        $offices=FinancePaymentAuthority::OFFICES;
        $marks=implode(',',array_fill(0,count($offices),'?'));
        $modules=self::moduleProjection($complete);
        // The session query already locks the active manager and the unique
        // account for its native user. Standalone reads resolve them locally.
        $login='ac.login_name';
        $source="($modules) modules";
        $filter='';
        if($club!==null){
            $login='n.login_name';
            $source="actors a
                LEFT JOIN native_users u ON u.id=? AND u.club_id=?
                LEFT JOIN native_auth_accounts n ON n.actor_id=u.id
                CROSS JOIN ($modules) modules";
            $filter='WHERE a.club_id=? AND a.id=? AND a.active=1';
        }
        // Only explicit dashboard reads can reuse these two decisions. Lock
        // inside each query block, as the outer session lock does not propagate.
        $profile=$dashboard?'c.id AS locked_profile_id,':'';
        $profileLock=$dashboard?'FOR SHARE OF c NOWAIT':'';
        $chairLock=$dashboard?'FOR SHARE NOWAIT':'';
        $chairMatch=$dashboard?'CAST(MAX(x.id) AS BINARY)=CAST(a.id AS BINARY)':'MAX(b.actor_id)=a.id';
        $sql=<<<SQL
            SELECT
              EXISTS(SELECT 1 FROM admission_board b
                WHERE b.club_id=a.club_id AND b.actor_id=a.id AND b.enabled=1) AS board,
              (SELECT COUNT(*)=1 AND $chairMatch FROM admission_board b
                JOIN actors x ON x.club_id=b.club_id AND x.id=b.actor_id AND x.active=1 AND x.role<>'editor'
                WHERE b.club_id=a.club_id AND b.enabled=1 AND b.office='1. Vorstand' $chairLock) AS chair,
              EXISTS(SELECT 1 FROM admission_board b JOIN admission_board_checks v
                ON v.club_id=b.club_id AND v.actor_id=b.actor_id AND v.board_version=b.version AND v.office=b.office
                WHERE b.club_id=a.club_id AND b.actor_id=a.id AND b.enabled=1 AND b.office IN ($marks)) AS payment_office,
              EXISTS(SELECT 1 FROM event_voucher_helpers h WHERE h.club_id=a.club_id AND h.actor_id=a.id) AS helper,
              EXISTS(SELECT 1 FROM dwf_inspections i WHERE i.club_id=a.club_id AND i.assignee_id=a.id) AS assigned,
              $profile c.name AS contact_name, c.kind='person' AND c.archived_at IS NULL AS person,
              EXISTS(SELECT 1 FROM memberships m WHERE m.club_id=a.club_id AND m.contact_id=c.id
                AND m.status IN ('aktiv','passiv') AND m.starts_on<=? AND (m.ends_on IS NULL OR m.ends_on>=?)) AS member_now,
              EXISTS(SELECT 1 FROM memberships m WHERE m.club_id=a.club_id AND m.contact_id=c.id
                AND m.status IN ('aktiv','passiv','ehemalig') AND m.starts_on<=? AND (m.ends_on IS NULL OR m.ends_on>=?)) AS bank_member,
              s.payload AS tax, $login, COALESCE(NULLIF(c.name,''),a.id) AS fallback_name,
              modules.*
            FROM $source
            LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id
            LEFT JOIN club_settings s ON s.club_id=a.club_id AND s.section='tax'
            $filter $profileLock
            SQL;
        if ($club===null) return [$sql,[...$offices,$today,$today,$berlin,$berlin]];
        return [$sql,[...$offices,$today,$today,$berlin,$berlin,ManagerBridge::actorKey($id,$club),ManagerBridge::clubKey($club),$club,$id]];
    }

    public static function load(PDO $db,array $actor): ?array
    {
        [$sql,$parameters]=self::projection($actor['club_id'],$actor['id']);
        try {
            $stmt=$db->prepare($sql);
            $stmt->execute($parameters);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\PDOException $error) {
            // Optional modules may not yet be installed. Keep their usual availability checks.
            if (($error->errorInfo[1]??null)!==1146) throw $error;
            return null;
        }
    }

    /** Unlisted routes and unusual identifiers use the original service check. */
    public static function visible(array $row,array $a,array $route):?bool
    {
        $view=$route['view']??'dashboard';
        $tab=$route['tab']??'';
        $editor=$a['role']==='editor';
        $super=!$editor&&!empty($a['is_superuser']);
        $board=!$editor&&($super||$row['board']);
        $person=!empty($a['contact_id'])&&$row['person'];
        $documents=$board||in_array($a['documents_access'],['read','write'],true);
        if ($view==='documents' && $tab==='activity-reports') {
            $kind=$route['report_kind']??'tax';
            if (!in_array($kind,['tax','assembly'],true)) return null;
            return !$editor && ($row['chair'] || ($kind==='tax' ? in_array($a['finance_access'],['read','write'],true) : $documents));
        }
        if ($view==='documents' && $tab==='workflows') return !$editor && $row['workflows'] && $documents;
        if (($view==='documents' && $tab==='inspections') || ($view==='portal' && $tab==='signatures')) {
            if ($editor) return false;
            $name=trim((string)$row['login_name'])!==''?$row['login_name']:$row['fallback_name'];
            if (!preg_match('/\A[A-Za-z0-9_.:@-]{1,128}\z/D',$a['id']) || trim($name)==='' || mb_strlen($name)>200
                || preg_match('/[\s\x00-\x1f\x7f<>]/u',$a['club_id'])) return null;
            return $view==='portal' ? (bool)$row['workflows'] : $row['inspections'] && ($documents||$row['assigned']);
        }
        if ($view==='portal') {
            return match ($tab) {
                'vouchers'=>!$editor && ($board || $row['helper'] || $person),
                'changes'=>!$editor && $person && $row['member_now'],
                'bank'=>!$editor && ($super || ($a['finance_access']==='write' && $row['payment_office']) || ($person && $row['bank_member'])),
                'card'=>!$editor && $row['cards'] && (!empty($a['contact_id']) || in_array($a['members_access'],['read','write'],true)),
                default=>null,
            };
        }
        if ($view==='settings' && $tab==='member-cards') return $super && $row['wallets'];
        if ($view==='settings' && $tab==='system') {
            if (!$super || !$a['settings_access']) return false;
            foreach (['texts','events','gallery'] as $area) if (EditorialPolicy::level($a,$area)!=='write') return false;
            return true;
        }
        return null;
    }
}
