<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use Kulturhus\Native\Shared\{Db, SecretBox};
use PDO;

/** Only confirmation links determine the deadline. Profile edits cannot extend it. */
final class NewsletterExpiry
{
    public static function visible(string $table='khn_newsletter_subscribers'): string
    {
        if (!in_array($table,['khn_newsletter_subscribers','s'],true)) throw new \LogicException();
        return "($table.status='confirmed' OR ($table.status='pending' AND EXISTS (
            SELECT 1 FROM khn_newsletter_tokens valid_link
            WHERE valid_link.club_id=$table.club_id AND valid_link.subscriber_id=$table.id
            AND valid_link.kind='confirm' AND valid_link.consumed_at IS NULL AND valid_link.expires_at>UTC_TIMESTAMP()
        )))";
    }

    private static function due(): string
    {
        return "(s.status='unsubscribed' OR (s.status='pending' AND s.confirmed_at IS NULL
            AND NOT ".self::visible('s')." AND (
                s.updated_at<=UTC_TIMESTAMP()-INTERVAL 48 HOUR OR EXISTS(
                    SELECT 1 FROM khn_newsletter_tokens expired_link WHERE expired_link.club_id=s.club_id
                    AND expired_link.subscriber_id=s.id AND expired_link.kind='confirm'
                    AND expired_link.expires_at<=UTC_TIMESTAMP()
                )
            )))";
    }

    public static function candidates(PDO $db,string $club): array
    {
        return Db::run($db,"SELECT s.id FROM khn_newsletter_subscribers s WHERE s.club_id=? AND ".self::due().
            " ORDER BY s.updated_at,s.id LIMIT 100",[$club])->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Leave unreadable jobs untouched. Never guess a subscriber from damaged data. */
    private static function payload(SecretBox $box,string $club,string $id,string $cipher,int &$issues):?array
    {
        try{
            $payload=$box->open('job:'.$club.':'.$id,$cipher);
            if(!array_key_exists('subscriber',$payload)||is_string($payload['subscriber']))return $payload;
        }catch(\DomainException|\JsonException $error){}
        ++$issues;
        error_log('newsletter_expiry_unreadable_job '.substr(hash('sha256',$club.':'.$id),0,16));
        return null;
    }

    public static function run(PDO $db,SecretBox $box,string $club,?array $only=null,int &$issues=0): int
    {
        $issues=0;
        $ids=$only??self::candidates($db,$club);
        if (!$ids) return 0;
        sort($ids,SORT_STRING);
        return Db::atomic($db,static function()use($db,$box,$club,$ids,&$issues):int{
            $targets=[];
            foreach ($ids as $id) {
                // Subscriber first, then tokens, as in redemption and renewal. Recheck after locking.
                $s=Db::run($db,"SELECT id,email,status,confirmed_at,updated_at,updated_at<=UTC_TIMESTAMP()-INTERVAL 48 HOUR AS old_request
                    FROM khn_newsletter_subscribers WHERE club_id=? AND id=? FOR UPDATE",[$club,$id])->fetch(PDO::FETCH_ASSOC);
                if (!$s || !in_array($s['status'],['pending','unsubscribed'],true)) continue;
                if ($s['status']==='pending') {
                    if ($s['confirmed_at']!==null) continue;
                    $tokens=Db::run($db,"SELECT expires_at<=UTC_TIMESTAMP() expired,consumed_at FROM khn_newsletter_tokens
                        WHERE club_id=? AND subscriber_id=? AND kind='confirm' FOR UPDATE",[$club,$id])->fetchAll(PDO::FETCH_ASSOC);
                    $expired=(bool)$s['old_request'];
                    foreach ($tokens as $token) {
                        if ($token['consumed_at']===null && $token['expired']!==null && !$token['expired']) continue 2;
                        if ($token['expired']) $expired=true;
                    }
                    if (!$expired) continue;
                }
                if ($s['status']==='unsubscribed' && !str_ends_with($s['email'],'@removed.invalid')) {
                    Db::run($db,"INSERT IGNORE INTO native_newsletter_blocks(club_id,email_hash,created_at)
                        VALUES(?,?,UTC_TIMESTAMP())",[$club,$box->fingerprint('email:'.strtolower($s['email']))]);
                }
                $targets[$id]=$s;
            }
            if (!$targets) return 0;

            // Old requests can have several replaced links. Match the encrypted subscriber ID,
            // never a name or email. Leave unrelated recipients, campaign originals and tests alone.
            $jobs=[];
            $empty=[];
            $hasWithdrawal=in_array('unsubscribed',array_column($targets,'status'),true);
            $kinds=$hasWithdrawal ? "'confirm','renewal','reminder','campaign'" : "'confirm','renewal','reminder'";
            $cursor='';
            do {
                $page=Db::run($db,"SELECT id,ciphertext FROM native_delivery_jobs WHERE club_id=? AND id>?
                    AND kind IN ($kinds) ORDER BY id LIMIT 25",[$club,$cursor])->fetchAll(PDO::FETCH_ASSOC);
                foreach ($page as $job) {
                    $cursor=$job['id'];
                    $payload=self::payload($box,$club,$cursor,$job['ciphertext'],$issues);
                    if($payload===null)continue;
                    if ($hasWithdrawal && $payload===[]) $empty[]=$cursor;
                    $id=$payload['subscriber']??'';
                    if (isset($targets[$id])) $jobs[$cursor]=$id;
                }
            } while (count($page)===25);
            foreach ($jobs as $job=>$id) {
                $j=Db::run($db,"SELECT kind,status,ciphertext FROM native_delivery_jobs WHERE club_id=? AND id=? FOR UPDATE",[$club,$job])->fetch();
                if (!$j) continue;
                $locked=self::payload($box,$club,$job,$j['ciphertext'],$issues);
                if (($locked['subscriber']??null)!==$id) {
                    unset($targets[$id]);
                    if($locked!==null)++$issues;
                    continue;
                }
                if ($j['status']==='processing') unset($targets[$id]);
            }
            if (!$targets) return 0;
            $removed=[];
            // Legacy withdrawals wiped the body but left an empty confirmation in the manager.
            foreach ($empty as $job) {
                $j=Db::run($db,"SELECT ciphertext FROM native_delivery_jobs WHERE club_id=? AND id=? AND kind IN ('confirm','reminder')
                    AND status<>'processing' FOR UPDATE",[$club,$job])->fetchColumn();
                if (is_string($j) && self::payload($box,$club,$job,$j,$issues)===[]) {
                    Db::run($db,"DELETE FROM native_delivery_jobs WHERE club_id=? AND id=?",[$club,$job]);
                }
            }
            foreach ($targets as $id=>$row) {
                $args=[$club,$id];
                $prior=Db::run($db,"SELECT 1 FROM khn_newsletter_consent_events WHERE club_id=? AND subscriber_id=?
                    AND action IN ('admin_unsubscribed','unsubscribed') LIMIT 1",$args)->fetchColumn();
                if (($row['status']==='pending' && $prior) && !str_ends_with($row['email'],'@removed.invalid')) {
                    Db::run($db,"INSERT IGNORE INTO native_newsletter_blocks(club_id,email_hash,created_at)
                        VALUES(?,?,UTC_TIMESTAMP())",[$club,$box->fingerprint('email:'.strtolower($row['email']))]);
                }
                // Keep the membership application's completion marker so it cannot enqueue again.
                Db::run($db,"UPDATE native_application_newsletters SET subscriber_id=NULL,job_id=NULL,status='blocked'
                    WHERE club_id=? AND subscriber_id=?",$args);
                foreach (['native_newsletter_renewals','native_newsletter_renewal_events','native_newsletter_confirmation_batches',
                          'khn_newsletter_tokens','khn_newsletter_consent_events'] as $table) {
                    Db::run($db,"DELETE FROM $table WHERE club_id=? AND subscriber_id=?",$args);
                }
                Db::run($db,"DELETE FROM khn_newsletter_subscribers WHERE club_id=? AND id=? AND status IN ('pending','unsubscribed')",$args);
            }
            foreach ($jobs as $job=>$id) {
                if (!isset($targets[$id])) continue;
                $deleted=Db::run($db,"DELETE FROM native_delivery_jobs WHERE club_id=? AND id=? AND kind IN ('confirm','reminder','renewal')",[$club,$job]);
                if ($deleted->rowCount()) {
                    $removed[$job]=true;
                } else {
                    Db::run($db,"UPDATE native_delivery_jobs SET reason='consent_withdrawn',external_id=NULL,
                        status=IF(status='pending','cancelled',status),ciphertext=? WHERE club_id=? AND id=? AND kind='campaign'",
                        [$box->seal('job:'.$club.':'.$job,[]),$club,$job]);
                }
            }
            if ($removed) {
                $batches=Db::run($db,"SELECT id,job_ids FROM native_newsletter_confirmation_batches WHERE club_id=? AND subscriber_id='' FOR UPDATE",[$club]);
                foreach ($batches->fetchAll(PDO::FETCH_ASSOC) as $batch) {
                    try{$original=json_decode($batch['job_ids'],true,16,JSON_THROW_ON_ERROR);}
                    catch(\JsonException){$original=null;}
                    if(!is_array($original)||!array_is_list($original)||count(array_filter($original,'is_string'))!==count($original)){
                        ++$issues;
                        error_log('newsletter_expiry_unreadable_batch '.substr(hash('sha256',$club.':'.$batch['id']),0,16));
                        continue;
                    }
                    $keep=array_values(array_diff($original,array_keys($removed)));
                    if ($keep===$original) continue;
                    if (!$keep) Db::run($db,'DELETE FROM native_newsletter_confirmation_batches WHERE club_id=? AND id=?',[$club,$batch['id']]);
                    else Db::run($db,'UPDATE native_newsletter_confirmation_batches SET job_ids=? WHERE club_id=? AND id=?',[json_encode($keep,JSON_THROW_ON_ERROR),$club,$batch['id']]);
                }
            }
            return count($targets);
        });
    }
}
