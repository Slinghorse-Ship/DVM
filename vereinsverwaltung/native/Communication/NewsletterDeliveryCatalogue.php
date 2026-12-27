<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use PDO;
use DomainException;
use Kulturhus\Native\Shared\{Access,Db,SecretBox};

/** Read-only, complete delivery history. At most one private message is decrypted at a time. */
final class NewsletterDeliveryCatalogue
{
    public const KINDS=['all'=>'Alle Mailarten','campaign'=>'Newsletterausgabe','test'=>'Testausgabe','confirm'=>'Anmeldebestätigung','reminder'=>'Bestätigungserinnerung','renewal'=>'Erneute Bestätigung'];
    public const STATES=PressDeliveryCatalogue::STATES;
    public const PAGE_SIZE=6;
    public const REASONS=[
        'newsletter_lock_retry'=>'Daten werden gerade bearbeitet. Erneute Prüfung in einer Minute.',
        'newsletter_lock_final'=>'Daten sind noch gesperrt. Letzte Prüfung in fünf Minuten.',
        'newsletter_lock_stopped'=>'Nach drei Sperrkonflikten gestoppt. Diese Nachricht wurde nicht versandt.',
        'consent_withdrawn'=>'Abmeldung','authority_or_consent_changed'=>'Berechtigung oder Einwilligung geändert','transport_result_unknown'=>'Versandergebnis offen','newsletter_interrupted_review'=>'Unterbrochener Versand · Ergebnis prüfen','digest_period_paused'=>'Periode pausiert','digest_send_window_not_started'=>'Versandfenster beginnt später','digest_send_window_expired'=>'Versandfenster abgelaufen']+\Kulturhus\Native\Delivery\DeliveryNotStarted::LABELS;
    public static function state(array $query): array
    {
        $state=$query['newsletter_state']??'all';$kind=$query['newsletter_kind']??'all';
        if(!is_string($state)||!isset(self::STATES[$state])||!is_string($kind)||!isset(self::KINDS[$kind]))throw new DomainException('Zustellfilter prüfen.');
        $page=SubscriberSelection::number($query['newsletter_page']??1);$item=$query['newsletter_item']??'';$focus=$query['newsletter_job']??'';
        foreach([$item,$focus]as$id){if(!is_string($id))throw new DomainException('Zustellung auswählen.');if($id!=='')Content::id($id);}
        return ['state'=>$state,'kind'=>$kind,'page'=>$page,'item'=>$item,'focus'=>$focus];
    }
    public static function page(PDO $db,Access $access,SecretBox $box,array $query=[]): array
    {
        $actor=$access->require('newsletter','read');$club=$actor['club_id'];$state=self::state($query);
        $join=' FROM native_delivery_jobs j LEFT JOIN native_delivery_sources s ON s.job_id=j.id AND s.club_id=j.club_id AND s.module=\'newsletter\'';
        $where="j.club_id=? AND j.kind IN ('campaign','test','confirm','reminder','renewal')";$args=[$club];
        if($state['item']!==''){$where.=' AND s.item_id=?';$args[]=$state['item'];}
        if($state['kind']!=='all'){$where.=' AND j.kind=?';$args[]=$state['kind'];}
        $countFrom=$state['item']===''?' FROM native_delivery_jobs j':$join;
        $counts=[];foreach(Db::run($db,'SELECT j.status,COUNT(*) total'.$countFrom.' WHERE '.$where.' GROUP BY j.status',$args)->fetchAll()as$r)$counts[$r['status']]=(int)$r['total'];
        if($state['state']!=='all'){$where.=' AND j.status=?';$args[]=$state['state'];}
        $columns='j.id,j.kind,j.status,j.attempts,j.due_at,j.started_at,j.completed_at,j.external_id,j.reason,s.item_id,s.item_version';
        $focus=null;
        if($state['focus']!==''){
            $focus=Db::run($db,'SELECT '.$columns.$join.' WHERE '.$where.' AND j.id=?',[...$args,$state['focus']])->fetch();
            if(!$focus)throw new DomainException('Zustellung in diesem Verlauf nicht verfügbar.');
            $ahead=(int)Db::run($db,'SELECT COUNT(*)'.$countFrom.' WHERE '.$where.' AND (j.due_at>? OR (j.due_at=? AND j.id>?))',[...$args,$focus['due_at'],$focus['due_at'],$focus['id']])->fetchColumn();$state['page']=1+intdiv($ahead,self::PAGE_SIZE);
        }
        $total=$state['state']==='all'?array_sum($counts):($counts[$state['state']]??0);
        $pages=max(1,(int)ceil($total/self::PAGE_SIZE));$state['page']=min($state['page'],$pages);
        $offset=($state['page']-1)*self::PAGE_SIZE;
        $limit=$offset+self::PAGE_SIZE;
        $order=' ORDER BY j.due_at DESC,j.id DESC';
        $sql='SELECT '.$columns.$join;
        $states=self::STATES;
        unset($states['all']);
        // The due index groups each club by status first. For a shallow unfiltered
        // page, at most the first K rows of any status can appear in the first K
        // overall. Limit before joining the originals or reading the job details.
        if ($state['item']==='' && $state['state']==='all' && !array_diff_key($counts,$states)
            && $limit<=600 && $total>count($states)*$limit) {
            $parts=[];
            $params=[];
            foreach (array_keys($states) as $status) {
                $parts[]="(SELECT j.id,j.due_at FROM native_delivery_jobs j
                    WHERE $where AND j.status=? $order LIMIT $limit)";
                array_push($params,...$args);
                $params[]=$status;
            }
            $sql.=' JOIN (SELECT id FROM ('.implode(' UNION ALL ',$parts).') candidates
                ORDER BY due_at DESC,id DESC LIMIT '.self::PAGE_SIZE.' OFFSET '.$offset.') page_ids
                ON page_ids.id=j.id';
            $args=[...$params,...$args];
            $offset=0;
        }
        $rows=Db::run($db,$sql.' WHERE '.$where.$order.' LIMIT '.self::PAGE_SIZE.' OFFSET '.$offset,$args)->fetchAll(PDO::FETCH_ASSOC);
        $selected=self::readMessages($db,$access,$club,$box,$rows,$focus);
        if ($access->require('newsletter','read')['club_id']!==$club) throw new DomainException('Falscher Verein.');
        return ['rows'=>$rows,'selected'=>$selected,'total'=>$total,'pages'=>$pages,'counts'=>$counts,...$state];
    }

    /** At most six jobs. Read each sealed message once and recheck all six bindings
     * after the cursor closes, including withdrawals that raced the original lookup. */
    private static function readMessages(PDO $db,Access $access,string $club,SecretBox $box,array &$rows,?array $focus):?array
    {
        $stale='Zustellung inzwischen geändert. Verlauf neu öffnen.';
        $positions=array_flip(array_column($rows,'id'));
        if ($focus && !isset($positions[$focus['id']])) throw new DomainException($stale);
        if (!$rows) return null;
        if ($access->require('newsletter','read')['club_id']!==$club) throw new DomainException('Falscher Verein.');
        $marks=implode(',',array_fill(0,count($rows),'?'));
        $args=[$club,...array_keys($positions)];
        $proofs=[];
        $selected=null;
        foreach (Db::stream($db,"SELECT id,kind,ciphertext FROM native_delivery_jobs
            WHERE club_id=? AND id IN ($marks)",$args) as $record) {
            $id=$record['id'];
            $i=$positions[$id];
            if ($record['kind']!==$rows[$i]['kind']) throw new DomainException($stale);
            $proofs[$id]=hash('sha256',$record['ciphertext']);
            $payload=$box->open('job:'.$club.':'.$id,$record['ciphertext']);
            $rows[$i]+=self::metadata($payload);
            if ($id===($focus['id']??null)) {
                $selected=$rows[$i];
                $selected['message']=self::message($payload);
                $reference=array_intersect_key($payload,['newsletter_original'=>true,'approval'=>true]);
            }
            unset($payload,$record);
        }
        if (count($proofs)!==count($rows)) throw new DomainException($stale);
        if ($selected) $selected['original']=self::original($db,$club,$selected,$reference);
        if ($access->require('newsletter','read')['club_id']!==$club) throw new DomainException('Falscher Verein.');
        $current=Db::run($db,"SELECT id,SHA2(ciphertext,256) FROM native_delivery_jobs
            WHERE club_id=? AND id IN ($marks)",$args)->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($proofs as $id=>$hash) {
            if (!isset($current[$id]) || !hash_equals($hash,$current[$id])) throw new DomainException($stale);
        }
        return $selected;
    }

    private static function metadata(array $payload): array
    {
        $removed=$payload===[];$email=$removed?'':Content::email($payload['to']??'');
        return ['email'=>$email,'subject'=>Content::text($payload['subject']??'',320),'removed'=>$removed,'prepared'=>is_string($payload['text']??null)||is_string($payload['html']??null)];
    }
    private static function message(array $payload): string
    {
        $text=$payload['text']??null;
        if(!is_string($text)){$html=$payload['html']??'';$text=is_string($html)?\Kulturhus\Native\Shared\RichText::plain($html):'';}
        // Reading delivery history never gives another person a working consent/unsubscribe token.
        return preg_replace('~https?://[^\s<>"\']+/newsletter/(?:bestaetigen|abmelden|ausgabe)/\?token=[a-f0-9]{64}~i','[Persönlicher Newsletterlink]',$text)??'';
    }
    private static function original(PDO $db,string $club,array $row,array $payload): ?array
    {
        if($payload===[])return null;
        $reference=$payload['newsletter_original']??null;
        if($reference!==null){
            if(!is_array($reference)||!is_string($reference['item']??null)||!is_int($reference['version']??null)||$reference['version']<1||!is_string($reference['view_hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$reference['view_hash']))throw new DomainException('Ursprüngliche Newsletterfassung prüfen.');
            Content::id($reference['item']);
            $source=Db::run($db,'SELECT item_id,item_version,snapshot_json FROM native_campaign_views WHERE club_id=? AND token_hash=?',[$club,$reference['view_hash']])->fetch();
            if(!$source||$source['item_id']!==$reference['item']||(int)$source['item_version']!==$reference['version'])throw new DomainException('Ursprüngliche Newsletterfassung nicht verfügbar.');
            if(!is_string($reference['snapshot_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$reference['snapshot_sha256'])||!hash_equals($reference['snapshot_sha256'],hash('sha256',$source['snapshot_json'])))throw new DomainException('Gespeicherte Newsletterfassung stimmt nicht mit dem ursprünglichen Auftrag überein.');
            if($row['item_id']!==null&&($row['item_id']!==$source['item_id']||(int)$row['item_version']!==(int)$source['item_version']))throw new DomainException('Newsletterbezug der Zustellung prüfen.');
            $snapshot=json_decode($source['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
            return ['id'=>$source['item_id'],'version'=>(int)$source['item_version'],'title'=>Content::text($snapshot['title']??'',300,true),'sha256'=>hash('sha256',$source['snapshot_json'])];
        }
        if($row['item_id']!==null){
            $approval=$payload['approval']??[];
            if(($approval['item']??null)!==$row['item_id']||($approval['version']??null)!==(int)$row['item_version'])throw new DomainException('Originalbezug des Newsletterauftrags prüfen.');
            $json=Db::run($db,'SELECT payload FROM khn_newsletter_revisions WHERE club_id=? AND item_id=? AND version=?',[$club,$row['item_id'],$row['item_version']])->fetchColumn();
            if(!is_string($json))throw new DomainException('Gespeicherte Newsletterfassung nicht verfügbar.');$snapshot=json_decode($json,true,64,JSON_THROW_ON_ERROR);
            return ['id'=>$row['item_id'],'version'=>(int)$row['item_version'],'title'=>Content::text($snapshot['title']??'',300,true),'sha256'=>hash('sha256',$json)];
        }
        return null;
    }
}
