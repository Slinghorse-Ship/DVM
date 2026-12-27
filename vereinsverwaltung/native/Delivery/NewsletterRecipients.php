<?php declare(strict_types=1);
namespace Kulturhus\Native\Delivery;

use Kulturhus\Native\Shared\{Db,SecretBox};
use PDO;

/** NULL is unindexed. No persistent link survives redaction of the sealed message. */
final class NewsletterRecipients
{
    public const EMPTY_CONFIRMATION='legacy';

    public static function key(SecretBox $box,string $club,string $subscriber):string
    {
        return $box->fingerprint('newsletter-job:'.strlen($club).':'.$club.':'.$subscriber);
    }

    public static function forMessage(SecretBox $box,string $club,string $kind,array $message):?string
    {
        if (!in_array($kind,['campaign','confirm','renewal','reminder'],true)) return null;
        if ($message===[]) return in_array($kind,['confirm','reminder'],true)?self::EMPTY_CONFIRMATION:'';
        $id=$message['subscriber']??null;
        return is_string($id)&&$id!=='' ? self::key($box,$club,$id) : null;
    }

    /** Migrate one bounded batch outside the withdrawal. Never infer identity from status or reason. */
    public static function indexLegacy(PDO $db,SecretBox $box,string $club):int
    {
        return Db::rowLocked($db,static function()use($db,$box,$club):int{
            $keys=[];
            $rows=Db::stream($db,"SELECT id,kind,ciphertext FROM native_delivery_jobs FORCE INDEX (delivery_recipient)
                WHERE club_id=? AND recipient_key IS NULL AND kind IN ('campaign','confirm','renewal','reminder')
                AND status<>'processing' ORDER BY kind,id LIMIT 100 FOR UPDATE SKIP LOCKED",[$club]);
            foreach ($rows as $row) {
                try {
                    $message=$box->open('job:'.$club.':'.$row['id'],$row['ciphertext']);
                } catch (\DomainException|\JsonException) {
                    // Retain NULL so normal expiry can still report damaged records.
                    continue;
                }
                $key=self::forMessage($box,$club,$row['kind'],$message);
                unset($message);
                if ($key!==null) $keys[$row['id']]=$key;
            }
            if (!$keys) return 0;
            $values=[];
            foreach ($keys as $id=>$key) array_push($values,$id,$key);
            $cases=str_repeat(' WHEN ? THEN ?',count($keys));
            $marks=implode(',',array_fill(0,count($keys),'?'));
            return Db::run($db,"UPDATE native_delivery_jobs SET recipient_key=CASE id $cases END
                WHERE club_id=? AND recipient_key IS NULL AND id IN ($marks)",[...$values,$club,...array_keys($keys)])->rowCount();
        });
    }
}
