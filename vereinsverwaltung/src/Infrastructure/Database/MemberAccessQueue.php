<?php declare(strict_types=1);
namespace Kulturhus\Verein\Infrastructure\Database;

use PDO;
use PDOException;

/** Bounded, read-only selection. The worker must still revalidate a request
 * and atomically claim each pending delivery before contacting the transport. */
final class MemberAccessQueue
{
    private const PREPARE = "state='prepared'";
    private const DELIVER = "state='ready' AND send_mail=1 AND mail_status='pending'";
    public const KIND = 'CASE WHEN '.self::PREPARE.' THEN 1 WHEN '.self::DELIVER.' THEN 2 ELSE 0 END';
    public const INDEX = ['member_access_queue',['club_id','dvm_access_kind','dvm_access_created','contact_id']];

    public static function supported(PDO $db):bool
    {
        // Older supported servers cannot hide generated columns from SELECT *.
        return version_compare((string)$db->getAttribute(PDO::ATTR_SERVER_VERSION),'8.0.23','>=');
    }

    /** When every first candidate was busy, allow one bounded refill. Never
     * try the same access request twice during a run, even after its release. */
    public static function next(PDO $db,string $club,bool $send,int $limit,array $exclude=[]):array
    {
        if($limit<1||$limit>20||count($exclude)>20)throw new \InvalidArgumentException('Ungültige Anzahl Zugangsaufträge.');
        $omit=$exclude?' AND q.contact_id NOT IN ('.implode(',',array_fill(0,count($exclude),'?')).')':'';
        $args=[$club,...array_values($exclude)];
        if(self::supported($db)){
            $refill=$exclude&&!$db->inTransaction()&&$db->getAttribute(PDO::ATTR_AUTOCOMMIT);
            $join=$refill?' FORCE INDEX (member_access_queue)
                STRAIGHT_JOIN contacts c ON c.club_id=q.club_id AND c.id=q.contact_id':'';
            $lock=$refill?' FOR UPDATE SKIP LOCKED':'';
            // At most the first N from each ordered stream can be in the first
            // N overall. Merge only those candidates, with the original tie-break.
            $part=static fn(int $kind,string $where)=>
                "SELECT q.contact_id,q.send_mail,q.mail_status,q.dvm_access_created FROM manual_member_accounts q$join
                 WHERE q.club_id=? AND q.dvm_access_kind=$kind AND $where$omit
                 ORDER BY q.dvm_access_created,q.contact_id LIMIT $limit$lock";
            $sql=$part(1,self::PREPARE);
            if($send)$sql="($sql) UNION ALL (".$part(2,self::DELIVER).")
                ORDER BY dvm_access_created,contact_id LIMIT $limit";
            try{
                return PreparedQueries::run($db,$sql,$send?[...$args,...$args]:$args)->fetchAll(PDO::FETCH_ASSOC);
            }catch(PDOException $error){
                // During a rolling upgrade the application may precede maintenance.
                if(!in_array((int)($error->errorInfo[1]??0),[1054,1176],true))throw $error;
            }
        }
        $eligible=$send?'('.self::PREPARE.' OR ('.self::DELIVER.'))':self::PREPARE;
        return PreparedQueries::run($db,"SELECT contact_id,send_mail,mail_status FROM manual_member_accounts q
            WHERE club_id=? AND $eligible$omit ORDER BY created_at,contact_id LIMIT $limit",$args)->fetchAll(PDO::FETCH_ASSOC);
    }
}
