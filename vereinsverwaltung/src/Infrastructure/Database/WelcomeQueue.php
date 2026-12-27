<?php declare(strict_types=1);
namespace Kulturhus\Verein\Infrastructure\Database;

use PDO;
use PDOException;

/** Admission delivery has two independent follow-ups. A pending cleanup
 * must neither delay the invoice nor cause another welcome message. */
final class WelcomeQueue
{
    public const INDEX=['member_welcome_queue',['club_id','dvm_welcome_kind','dvm_welcome_created','application_id']];
    public const KIND="CASE WHEN welcome_status='pending' THEN 1
        WHEN welcome_status='sent' AND account_ack_at IS NULL AND invoice_status='waiting' THEN 4
        WHEN welcome_status='sent' AND account_ack_at IS NULL THEN 2
        WHEN welcome_status='sent' AND invoice_status='waiting' THEN 3 ELSE 0 END";

    public static function pending(PDO $db,string $club):array
    {
        return self::next($db,$club,[1],'w.application_id,w.contact_id,w.email,w.payload',
            'STRAIGHT_JOIN membership_applications a ON a.club_id=w.club_id AND a.id=w.application_id',
            "w.welcome_status='pending' AND a.status='accepted'",
            'STRAIGHT_JOIN contacts c ON c.club_id=w.club_id AND c.id=w.contact_id
             STRAIGHT_JOIN memberships m ON m.club_id=w.club_id AND m.id=w.membership_id',
            // An absent access request is still a candidate for review or
            // legacy provisioning. Only skip an existing, locked request.
            ' AND (EXISTS (SELECT 1 FROM manual_member_accounts r WHERE r.club_id=w.club_id
                           AND r.contact_id=w.contact_id FOR UPDATE SKIP LOCKED)
                 OR NOT EXISTS (SELECT 1 FROM manual_member_accounts r WHERE r.club_id=w.club_id
                           AND r.contact_id=w.contact_id))');
    }

    // A later manual invitation for the same contact has its own lifecycle.
    // Recheck the binding both when selecting and when deleting the setup copy.
    public const NATIVE_CLEANUP_JOIN="STRAIGHT_JOIN native_member_onboarding o
            ON o.club_id=w.club_id AND o.contact_id=w.contact_id AND w.welcome_sent_at IS NOT NULL
        STRAIGHT_JOIN manual_member_accounts r ON r.club_id=w.club_id AND r.contact_id=w.contact_id
            AND (o.invite_cipher IS NULL OR (r.application_id=w.application_id
                AND r.mail_status IN ('sent','disabled') AND o.email=w.email AND r.email=w.email))";

    public static function cleanups(PDO $db,string $club,bool $native=false):array
    {
        return self::next($db,$club,[2,4],'w.application_id',$native?self::NATIVE_CLEANUP_JOIN:'',
            "w.welcome_status='sent' AND w.account_ack_at IS NULL");
    }

    public static function invoices(PDO $db,string $club):array
    {
        return self::next($db,$club,[3,4],'w.application_id,w.entry_id',
            'STRAIGHT_JOIN contribution_invoices i ON i.club_id=w.club_id AND i.entry_id=w.entry_id',
            "w.welcome_status='sent' AND w.invoice_status='waiting' AND i.state='issued'",
            'STRAIGHT_JOIN finance_entries e ON e.club_id=i.club_id AND e.id=i.entry_id
             STRAIGHT_JOIN contacts c ON c.club_id=i.club_id AND c.id=i.recipient_contact_id');
    }

    private static function next(PDO $db,string $club,array $kinds,string $fields,string $join,string $where,
        string $related='',string $available=''):array
    {
        $from="FROM membership_welcome w $join WHERE w.club_id=? AND $where";
        if(MemberAccessQueue::supported($db)){
            // Only probe locks in an autocommit statement with an ordered
            // queue index. Never hold selection locks during preparation or
            // transport. A candidate still needs a fresh, guarded claim.
            $probe=!$db->inTransaction()&&$db->getAttribute(PDO::ATTR_AUTOCOMMIT);
            $source=$probe?"FROM membership_welcome w FORCE INDEX (member_welcome_queue)
                $join $related WHERE w.club_id=? AND $where $available":$from;
            $lock=$probe?' FOR UPDATE SKIP LOCKED':'';
            // Limit each ordered stream before merging. All kinds are disjoint.
            $parts=[];
            foreach($kinds as$kind)$parts[]="SELECT $fields,w.dvm_welcome_created $source
                AND w.dvm_welcome_kind=$kind ORDER BY w.dvm_welcome_created,w.application_id LIMIT 20$lock";
            $sql=count($parts)===1?$parts[0]:'('.implode(') UNION ALL (',$parts).')
                ORDER BY dvm_welcome_created,application_id LIMIT 20';
            try{
                return PreparedQueries::run($db,$sql,array_fill(0,count($kinds),$club))->fetchAll(PDO::FETCH_ASSOC);
            }catch(PDOException $error){
                // Columns or index not yet installed during online maintenance.
                if(!in_array((int)($error->errorInfo[1]??0),[1054,1176],true))throw $error;
            }
        }
        // Older MySQL or a rolling upgrade before maintenance.
        return PreparedQueries::run($db,"SELECT $fields $from ORDER BY w.created_at,w.application_id LIMIT 20",[$club])->fetchAll(PDO::FETCH_ASSOC);
    }
}
