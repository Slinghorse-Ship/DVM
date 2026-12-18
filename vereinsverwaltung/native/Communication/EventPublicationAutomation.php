<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use DomainException;
use PDO;
use RuntimeException;
use Kulturhus\Native\Cms\{Events, EventDetails};
use Kulturhus\Native\Delivery\Outbox;
use Kulturhus\Native\Shared\{Authority, Db, SecretBox};

final class EventPublicationAutomation
{
    public function __construct(private PDO $db, private SecretBox $box, private string $mediaRoot) {}

    public function run(string $club, string $since, Meta $meta, PersonalPublication $personal, int $limit): array
    {
        $summary = ['prepared'=>0, 'review'=>0, 'updated'=>0, 'changes_pending'=>0, 'deliveries'=>[]];
        if (!preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $since)) {
            throw new DomainException('Beginn der automatischen Veranstaltungsveröffentlichung prüfen.');
        }
        $lock = 'event-publish:'.substr(hash('sha256', $club), 0, 45);
        if ((int)Db::run($this->db,'SELECT GET_LOCK(?,0)',[$lock])->fetchColumn() !== 1) return $summary;
        try {
            $settings = Db::run($this->db, 'SELECT * FROM native_social_event_preparation_settings
                WHERE club_id=? AND enabled=1', [$club])->fetch();
            if (!$settings) return $summary;
            $access = Authority::resolve($this->db, ['club_id'=>$club, 'created_by'=>$settings['actor_id'],
                'authority'=>$settings['authority']]);
            $access->require('social','publish');
            $config = EventPreparations::config(json_decode($settings['config_json'],true,32,JSON_THROW_ON_ERROR));
            $workspace = new Workspace($this->db,$access,'social',$this->mediaRoot);
            $limit = max(1,min(10,$limit));
            $rows = Db::run($this->db, "SELECT p.* FROM native_social_event_preparations p
                JOIN khcms_events e ON e.club_id=p.club_id AND e.page_id=p.page_id AND e.revision=p.page_revision
                WHERE p.club_id=? AND p.created_at>=? AND p.slot='initial'
                AND p.state IN ('ready','auto_scheduled') AND p.kind='post'
                AND e.status IN ('scheduled','sold_out') AND e.starts_at>UTC_TIMESTAMP()
                AND (NOT EXISTS (SELECT 1 FROM native_delivery_sources s JOIN native_delivery_jobs j ON j.id=s.job_id
                    WHERE s.club_id=p.club_id AND s.item_id=p.item_id AND j.kind='meta')
                    OR (p.kind='post' AND NOT EXISTS (SELECT 1 FROM native_delivery_sources s
                    JOIN native_delivery_jobs j ON j.id=s.job_id WHERE s.club_id=p.club_id
                    AND s.item_id=p.item_id AND j.kind='stadtlandfunk')))
                ORDER BY p.updated_at,p.item_id LIMIT ".$limit,[$club,$since])->fetchAll();
            foreach ($rows as $row) {
                if (!in_array($row['kind'],$config['formats'],true)) continue;
                try {
                    $item = Db::atomic($this->db,function()use($club,$row,$workspace):array{
                        $current=Db::run($this->db,'SELECT version,state,item_version FROM native_social_event_preparations
                            WHERE club_id=? AND item_id=? FOR UPDATE',[$club,$row['item_id']])->fetch();
                        $item=$workspace->get($row['item_id'],true);
                        if (!$current || (int)$current['version']!==(int)$row['version'] ||
                            (int)$current['item_version']!==$item['version']) {
                            throw new DomainException('Entwurfsfassung inzwischen geändert.');
                        }
                        if ($current['state']==='auto_scheduled' && $item['status']==='approved') return $item;
                        if ($current['state']!=='ready' || $item['status']!=='draft') {
                            throw new DomainException('Automatisch vorbereiteten Entwurf neu prüfen.');
                        }
                        $item=$workspace->approve($item['id'],$item['version']);
                        Db::run($this->db,"UPDATE native_social_event_preparations
                            SET state='auto_scheduled',item_version=?,version=version+1,updated_at=UTC_TIMESTAMP(6)
                            WHERE club_id=? AND item_id=?",[$item['version'],$club,$item['id']]);
                        return $item;
                    });
                    $due=gmdate('Y-m-d H:i:s');
                    foreach (['meta','stadtlandfunk'] as $kind) {
                        try {
                            $exists=Db::run($this->db,'SELECT 1 FROM native_delivery_sources s
                                JOIN native_delivery_jobs j ON j.id=s.job_id WHERE s.club_id=? AND s.item_id=? AND j.kind=? LIMIT 1',
                                [$club,$item['id'],$kind])->fetchColumn();
                            if ($exists) continue;
                            if ($kind==='meta') $meta->queue($access,$item['id'],$due,$this->mediaRoot,instagramPostOnly:true);
                            else $personal->queue($access,$item['id'],$item['version'],$due,$this->mediaRoot,true);
                            ++$summary['prepared'];
                        } catch (DomainException|RuntimeException $error) {
                            ++$summary['review'];
                            error_log('Kulturhus event publishing '.$kind.' '.$row['page_id'].': '.$error->getMessage());
                        }
                    }
                } catch (DomainException|RuntimeException $error) {
                    ++$summary['review'];
                    error_log('Kulturhus event approval '.$row['page_id'].': '.$error->getMessage());
                }
                Db::run($this->db,'UPDATE native_social_event_preparations SET updated_at=UTC_TIMESTAMP(6)
                    WHERE club_id=? AND item_id=?',[$club,$row['item_id']]);
            }

            $jobs = Db::run($this->db, "SELECT j.id FROM native_delivery_jobs j
                JOIN native_delivery_sources s ON s.club_id=j.club_id AND s.job_id=j.id
                JOIN native_social_event_preparations p ON p.club_id=s.club_id AND p.item_id=s.item_id AND p.item_version=s.item_version
                JOIN khcms_events e ON e.club_id=p.club_id AND e.page_id=p.page_id AND e.revision=p.page_revision
                WHERE j.club_id=? AND j.kind IN ('meta','stadtlandfunk') AND j.status='pending' AND j.due_at<=UTC_TIMESTAMP()
                AND p.created_at>=? AND p.slot='initial' AND p.state='auto_scheduled' AND p.kind='post'
                AND e.status IN ('scheduled','sold_out') AND e.starts_at>UTC_TIMESTAMP()
                ORDER BY j.due_at,j.id LIMIT ".($limit*3),[$club,$since])->fetchAll(PDO::FETCH_COLUMN);
            $summary['deliveries'] = (new Outbox($this->db,$this->box))->run(
                function(string $club,array $payload,string $kind,array $job)use($access,$meta,$personal):string{
                    $row=Db::run($this->db,'SELECT p.page_id,p.page_revision FROM native_social_event_preparations p
                        JOIN native_delivery_sources s ON s.club_id=p.club_id AND s.item_id=p.item_id AND s.item_version=p.item_version
                        WHERE s.club_id=? AND s.job_id=?',[$club,$job['id']])->fetch();
                    $event=$row?(new Events($this->db,$club,$access))->publicId($row['page_id'],true):null;
                    if (!$event || $event['published_version']!==(int)$row['page_revision'] ||
                        !in_array($event['event_status'],['scheduled','sold_out'],true) ||
                        EventDetails::start($event)->getTimestamp()<=time()) {
                        throw new DomainException('Veranstaltungsfassung inzwischen geändert.');
                    }
                    if ($kind==='meta' && (($payload['kind']??null)!=='post'||($payload['channel']??null)!=='instagram')) {
                        throw new DomainException('Automatische Feedposts gehen nur an Instagram.');
                    }
                    return $kind==='meta'?$meta->send($club,$payload,$job)
                        :$personal->send($club,$payload,$job,$this->mediaRoot);
                },$limit*3,['meta','stadtlandfunk'],$club,$jobs);
            $edits=Db::run($this->db,"SELECT j.id FROM native_delivery_jobs j
                JOIN native_delivery_sources s ON s.club_id=j.club_id AND s.job_id=j.id AND s.module='social'
                JOIN native_social_event_origins o ON o.club_id=s.club_id AND o.item_id=s.item_id
                JOIN native_event_sources src ON src.club_id=o.club_id AND src.page_id=o.page_id AND src.state='active'
                JOIN khcms_events e ON e.club_id=o.club_id AND e.page_id=o.page_id
                WHERE j.club_id=? AND j.kind='stadtlandfunk' AND j.status='sent'
                AND e.status IN ('scheduled','sold_out') AND e.starts_at>UTC_TIMESTAMP()
                AND e.revision>o.revision AND (
                    e.revision>COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(src.metadata_json,'$.stadtlandfunk_sync.revision')) AS UNSIGNED),0)
                    OR JSON_UNQUOTE(JSON_EXTRACT(src.metadata_json,'$.stadtlandfunk_sync.status'))='pending'
                ) ORDER BY e.starts_at,j.id LIMIT ".min(2,$limit),[$club])->fetchAll(PDO::FETCH_COLUMN);
            foreach($edits as $id){
                try{
                    $result=$personal->refreshSent($access,$id,$this->mediaRoot,$config['locale']);
                    if($result==='updated')++$summary['updated'];
                    if($result==='pending')++$summary['changes_pending'];
                    if($result==='review')++$summary['review'];
                }catch(DomainException|\RuntimeException $error){
                    if($error instanceof \PDOException)throw $error;
                    ++$summary['review'];
                }
            }
            try {
                $summary['event_news'] = $personal->eventNews($access,$this->mediaRoot);
                if ($summary['event_news'] === 'review') ++$summary['review'];
            } catch (DomainException|RuntimeException $error) {
                ++$summary['review'];
                $summary['event_news'] = 'review';
                error_log('StadtLandFunk event news: '.get_class($error).' in '.basename($error->getFile()).':'.$error->getLine());
            }
            try {
                $instagram = $meta->refreshEventPosts($access, $since, $config);
                if ($instagram === 'updated') ++$summary['updated'];
                if ($instagram === 'pending') ++$summary['changes_pending'];
                if ($instagram === 'review') ++$summary['review'];
            } catch (DomainException|RuntimeException $error) {
                ++$summary['review'];
                error_log('Instagram event sync: '.get_class($error).' in '.basename($error->getFile()).':'.$error->getLine());
            }
            return $summary;
        } finally {
            Db::run($this->db,'SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}
