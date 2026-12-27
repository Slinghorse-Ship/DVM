<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use Kulturhus\Native\Shared\{Db, SecretBox};
use Kulturhus\Native\Delivery\NewsletterRecipients;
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
        // Lock existing subscriber rows before any dependent writes. A nested withdrawal
        // keeps its caller's transaction, a standalone worker needs no manager-wide lock.
        return Db::rowLocked($db,static function()use($db,$box,$club,$ids,&$issues):int{
            $targets=self::lockTargets($db,$box,$club,$ids);
            if (!$targets) return 0;

            // Old requests can have several replaced links. Match the encrypted subscriber ID,
            // never a name or email. Leave unrelated recipients, campaign originals and tests alone.
            $jobs=[];
            $empty=[];
            $hasWithdrawal=in_array('unsubscribed',array_column($targets,'status'),true);
            $kinds=$hasWithdrawal ? "'confirm','renewal','reminder','campaign'" : "'confirm','renewal','reminder'";
            // The index narrows candidates only. Stream legacy rows until the worker has
            // indexed them and always authenticate the sealed binding again under lock.
            $keys=[];
            foreach ($targets as $target) $keys[]=NewsletterRecipients::key($box,$club,$target['id']);
            if ($hasWithdrawal) $keys[]=NewsletterRecipients::EMPTY_CONFIRMATION;
            $marks=self::marks($keys);
            $rows=Db::stream($db,"SELECT id,kind,ciphertext FROM native_delivery_jobs FORCE INDEX (delivery_recipient)
                WHERE club_id=? AND (recipient_key IS NULL OR recipient_key IN ($marks)) AND kind IN ($kinds)",
                [$club,...$keys]);
            foreach ($rows as $job) {
                $jobId=$job['id'];
                $payload=self::payload($box,$club,$jobId,$job['ciphertext'],$issues);
                if ($payload===null) continue;
                if ($hasWithdrawal && $payload===[] && in_array($job['kind'],['confirm','reminder'],true)) {
                    $empty[]=$jobId;
                }
                $id=$payload['subscriber']??'';
                if (isset($targets[$id])) $jobs[$jobId]=$id;
            }
            unset($job,$payload);
            ksort($jobs,SORT_STRING);
            sort($empty,SORT_STRING);
            $campaigns=[];
            // A processing job protects the entire recipient, including earlier matched jobs.
            // Recheck the encrypted binding after locking, in primary key order across all pages.
            foreach (array_chunk($jobs,100,true) as $group) {
                $marks=self::marks($group);
                $rows=Db::stream($db,"SELECT id,kind,status,ciphertext FROM native_delivery_jobs FORCE INDEX (PRIMARY)
                    WHERE club_id=? AND id IN ($marks) ORDER BY id FOR UPDATE",[$club,...array_keys($group)]);
                foreach ($rows as $j) {
                    $job=$j['id'];
                    $id=$group[$job];
                    unset($group[$job]);
                    $locked=self::payload($box,$club,$job,$j['ciphertext'],$issues);
                    if (($locked['subscriber']??null)!==$id) {
                        unset($targets[$id]);
                        if($locked!==null)++$issues;
                    } elseif ($j['status']==='processing') {
                        unset($targets[$id]);
                    } elseif ($j['kind']==='campaign') {
                        $campaigns[$job]=$id;
                        unset($jobs[$job]);
                    } elseif (!in_array($j['kind'],['confirm','reminder','renewal'],true)) {
                        unset($jobs[$job]);
                    }
                }
                unset($j,$locked);
                // A concurrent cleanup may have removed jobs between the scan and the lock.
                foreach ($group as $missing=>$id) unset($jobs[$missing]);
            }
            if (!$targets) return 0;
            $removed=[];
            // Legacy withdrawals wiped the body but left an empty confirmation in the manager.
            foreach (array_chunk($empty,100) as $group) {
                $marks=self::marks($group);
                $rows=Db::stream($db,"SELECT id,ciphertext FROM native_delivery_jobs FORCE INDEX (PRIMARY)
                    WHERE club_id=? AND id IN ($marks) AND kind IN ('confirm','reminder')
                    AND status<>'processing' ORDER BY id FOR UPDATE",[$club,...$group]);
                $erase=[];
                foreach ($rows as $j) {
                    if (self::payload($box,$club,$j['id'],$j['ciphertext'],$issues)===[]) $erase[]=$j['id'];
                }
                if (!$erase) continue;
                $marks=self::marks($erase);
                Db::run($db,"DELETE FROM native_delivery_jobs WHERE club_id=? AND id IN ($marks)
                    AND kind IN ('confirm','reminder') AND status<>'processing'",[$club,...$erase]);
                $removed+=array_fill_keys($erase,true);
            }
            self::eraseTargets($db,$box,$club,$targets);
            foreach (array_chunk($jobs,100,true) as $group) {
                $erase=array_filter($group,static fn($id)=>isset($targets[$id]));
                if (!$erase) continue;
                $marks=self::marks($erase);
                $deleted=Db::run($db,"DELETE FROM native_delivery_jobs WHERE club_id=? AND id IN ($marks)
                    AND kind IN ('confirm','reminder','renewal')",[$club,...array_keys($erase)]);
                if ($deleted->rowCount()!==count($erase)) throw new \RuntimeException('Newsletter-Aufträge erneut prüfen.');
                $removed+=$erase;
            }
            foreach (array_chunk($campaigns,100,true) as $group) {
                $redact=array_filter($group,static fn($id)=>isset($targets[$id]));
                if (!$redact) continue;
                $values=[];
                foreach ($redact as $job=>$id) array_push($values,$job,$box->seal('job:'.$club.':'.$job,[]));
                $cases=str_repeat(' WHEN ? THEN ?',count($redact));
                $marks=self::marks($redact);
                Db::run($db,"UPDATE native_delivery_jobs SET reason='consent_withdrawn',external_id=NULL,recipient_key='',
                    status=IF(status='pending','cancelled',status),ciphertext=CASE id $cases END
                    WHERE club_id=? AND id IN ($marks) AND kind='campaign'",[...$values,$club,...array_keys($redact)]);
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

    private static function marks(array $rows):string
    {
        return implode(',',array_fill(0,count($rows),'?'));
    }

    /** Subscriber before links, as in redemption. Never act on the earlier candidate snapshot alone. */
    private static function lockTargets(PDO $db,SecretBox $box,string $club,array $ids):array
    {
        $targets=[];
        foreach (array_chunk($ids,100) as $group) {
            $marks=self::marks($group);
            $rows=Db::run($db,"SELECT id,email,status,confirmed_at,updated_at<=UTC_TIMESTAMP()-INTERVAL 48 HOUR AS old_request
                FROM khn_newsletter_subscribers FORCE INDEX (PRIMARY)
                WHERE club_id=? AND id IN ($marks) ORDER BY id FOR UPDATE",[$club,...$group])->fetchAll(PDO::FETCH_ASSOC);
            $pending=$withdrawn=[];
            foreach ($rows as $s) {
                if ($s['status']==='unsubscribed') {
                    $withdrawn[]=$s['email'];
                    $targets[$s['id']]=$s;
                } elseif ($s['status']==='pending' && $s['confirmed_at']===null) {
                    $pending[$s['id']]=$s;
                }
            }
            self::suppress($db,$box,$club,$withdrawn);
            if (!$pending) continue;
            $marks=self::marks($pending);
            $links=Db::run($db,"SELECT subscriber_id,expires_at<=UTC_TIMESTAMP() expired,consumed_at FROM khn_newsletter_tokens
                WHERE club_id=? AND subscriber_id IN ($marks) AND kind='confirm'
                ORDER BY subscriber_id,token_hash FOR UPDATE",[$club,...array_keys($pending)]);
            while ($link=$links->fetch(PDO::FETCH_ASSOC)) {
                $id=$link['subscriber_id'];
                if (!isset($pending[$id])) continue;
                if ($link['consumed_at']===null && $link['expired']!==null && !$link['expired']) unset($pending[$id]);
                elseif ($link['expired']) $pending[$id]['old_request']=true;
            }
            foreach ($pending as $id=>$row) if ($row['old_request']) $targets[$id]=$row;
        }
        return $targets;
    }

    /** At most one locked group. Keep existing suppression dates when a worker retries. */
    private static function suppress(PDO $db,SecretBox $box,string $club,array $emails):void
    {
        $hashes=[];
        foreach ($emails as $email) {
            if (!str_ends_with($email,'@removed.invalid')) $hashes[]=$box->fingerprint('email:'.strtolower($email));
        }
        if (!$hashes) return;
        sort($hashes,SORT_STRING);
        $args=[];
        foreach ($hashes as $hash) array_push($args,$club,$hash);
        $values=implode(',',array_fill(0,count($hashes),'(?,?,UTC_TIMESTAMP())'));
        Db::run($db,"INSERT IGNORE INTO native_newsletter_blocks(club_id,email_hash,created_at) VALUES $values",$args);
    }

    private static function eraseTargets(PDO $db,SecretBox $box,string $club,array $targets):void
    {
        foreach (array_chunk($targets,100,true) as $group) {
            $marks=self::marks($group);
            $args=[$club,...array_keys($group)];
            $prior=Db::run($db,"SELECT DISTINCT subscriber_id FROM khn_newsletter_consent_events
                WHERE club_id=? AND subscriber_id IN ($marks) AND action IN ('admin_unsubscribed','unsubscribed')",$args);
            $withdrawn=[];
            foreach ($prior->fetchAll(PDO::FETCH_COLUMN) as $id) {
                if ($group[$id]['status']==='pending') $withdrawn[]=$group[$id]['email'];
            }
            self::suppress($db,$box,$club,$withdrawn);
            // Keep the membership application's completion marker so it cannot enqueue again.
            Db::run($db,"UPDATE native_application_newsletters SET subscriber_id=NULL,job_id=NULL,status='blocked'
                WHERE club_id=? AND subscriber_id IN ($marks)",$args);
            foreach (['native_newsletter_renewals','native_newsletter_renewal_events','native_newsletter_confirmation_batches',
                      'khn_newsletter_tokens','khn_newsletter_consent_events'] as $table) {
                Db::run($db,"DELETE FROM $table WHERE club_id=? AND subscriber_id IN ($marks)",$args);
            }
            Db::run($db,"DELETE s FROM khn_newsletter_subscribers s FORCE INDEX (PRIMARY) WHERE club_id=? AND id IN ($marks)
                AND status IN ('pending','unsubscribed')",$args);
        }
    }
}
