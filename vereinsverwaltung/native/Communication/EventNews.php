<?php
declare(strict_types=1);

namespace Kulturhus\Native\Communication;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Kulturhus\Native\Cms\{Events, EventDetails};
use Kulturhus\Native\Integration\StadtLandFunk\{Connection, OwnPostsPage, Sender};
use Kulturhus\Native\Shared\{Access, Db, Identity};

final class EventNews
{
    public const TODAY = '📅 Heute ist es so weit!';
    public const REMINDER = '📅 In 7 Tagen ist es so weit!';

    public function __construct(private PDO $db, private Connection $connection, private string $mediaRoot) {}

    /** Use calendar dates so the local time survives both daylight saving changes. */
    public static function window(DateTimeImmutable $now, string $slot='d7'): ?array
    {
        $local = $now->setTimezone(new DateTimeZone('Europe/Berlin'));
        if ((int)$local->format('H')<($slot==='d0'?5:18)) return null;
        $day = $slot==='d0' ? $local->setTime(0,0) : $local->modify('+7 days')->setTime(0,0);
        $utc = new DateTimeZone('UTC');
        return [$day->setTimezone($utc)->format('Y-m-d H:i:s'),
            ($slot==='d0'?$local:$day)->modify('+1 day')->setTime(0,0)->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    public static function message(array $page, string $origin, string $slot='d7'): array
    {
        $date = EventDetails::start($page)?->setTimezone(new DateTimeZone('Europe/Berlin'));
        $location = trim($page['event_location'] ?? '');
        $address = trim($page['event_address'] ?? '');
        if ($address === '' && preg_match('/^(.+),\s*([^,]+),\s*(\d{5}),\s*DE$/u', $location, $parts)) {
            $location = trim($parts[1]).', '.$parts[3].' '.trim($parts[2]);
        }
        $place = implode(', ',array_unique(array_filter([$location,$address])));
        if (!$date || !$origin || !$place || empty($page['slug']) || empty($page['title'])) {
            throw new DomainException('Titel, Ort, Termin und Link für Veranstaltungsnews prüfen.');
        }
        $url = rtrim($origin,'/').'/'.trim($page['slug'],'/').'/';
        $today = $slot==='d0';
        $text = ($today ? "Heute ist es so weit! Hier findet ihr alle Infos zur heutigen Veranstaltung.\n\n"
            : "Schon etwas vor? Wir möchten euch herzlich zur kommenden Veranstaltung einladen.\n\n")
            ."🎭 ".$page['title']."\n📅 ".$date->format('d.m.Y')."\n🕐 ".$date->format('H:i')." Uhr\n📍 ".$place
            ."\n\nMehr erfahren\n".$url
            ."\n\nWir freuen uns auf euch!";
        return ['title'=>$today?self::TODAY:self::REMINDER,'place'=>$place,'time'=>$date->format('H:i'),'text'=>$text,'url'=>$url,'date'=>$date->format('d.m.Y'),'event'=>$page['title']];
    }

    private function existing(Access $access, array $identity, array $message, ?string $expected): ?string
    {
        $pages = 1;
        $sequence = null;
        $seen = [];
        for ($number=0; $number<$pages; ++$number) {
            $raw = $this->connection->publicationRead($access,$identity['connection_id'],Sender::postsPath($identity,$number));
            $page = OwnPostsPage::read($raw,$number);
            $sequence ??= OwnPostsPage::sequence($page);
            $pages = max(1,$page['total_pages']);
            if ($sequence !== OwnPostsPage::sequence($page) || ($number+1<$pages && count($page['content']) !== 50)) {
                throw new DomainException('Liste der Vereinsnews hat sich geändert.');
            }
            foreach ($page['content'] as $post) {
                $id = Sender::id($post['id'] ?? null);
                if (isset($seen[$id])) throw new DomainException('Überlappende Vereinsbeiträge.');
                $seen[$id] = true;
                if (($post['type'] ?? '') !== 'NEWS_ITEM') continue;
                $news = $post['newsItem'] ?? null;
                if (!is_array($news) || !is_string($news['text'] ?? null)) {
                    throw new DomainException('Vereinsnews nicht vollständig lesbar.');
                }
                if (($news['title'] ?? '') !== $message['title']) continue;
                $copy = ($news['title'] ?? '')."\n".$news['text'];
                if (str_contains($copy,rtrim($message['url'],'/')) ||
                    (str_contains($copy,$message['event']) && str_contains($copy,$message['date']))) {
                    if (($news['organizationId'] ?? '') !== $identity['organization_id']) {
                        throw new DomainException('Vereinsabsender der News prüfen.');
                    }
                    if ($expected!==null && (count($news['images']??[])!==1 ||
                        ($news['images'][0]['id']??'')!==$expected || $news['text']!==$message['text'])) {
                        throw new DomainException('News-Bild und Text prüfen.');
                    }
                    return $id;
                }
            }
        }
        return null;
    }

    public static function todayAt(DateTimeImmutable $start):DateTimeImmutable
    {
        $day=$start->setTimezone(new DateTimeZone('Europe/Berlin'));
        return $day->setTime(5,0);
    }

    public function run(Access $access, ?DateTimeImmutable $now=null): string
    {
        $now ??= new DateTimeImmutable();
        $retirement=(new EventNewsReplacement($this->db,$this->connection))->run($access,$now);
        foreach (['d0','d7'] as $slot) {
            $result=$this->deliver($access,$now,$slot);
            if ($result!=='idle') break;
        }
        return $retirement==='review'?'review':$result;
    }

    private function deliver(Access $access, DateTimeImmutable $now, string $slot): string
    {
        $window = self::window($now,$slot);
        if (!$window) return 'idle';
        if ($this->db->inTransaction()) throw new DomainException('Eigenen News-Lauf verwenden.');
        $club = $access->require('social','publish')['club_id'];
        $access->require('website','read');
        $statement = Db::run($this->db, "SELECT DISTINCT e.page_id,e.revision,e.starts_at,e.ends_at,n.page_id AS recorded_page,n.status,n.updated_at,n.image_id,n.text_hash
            FROM khcms_events e
            JOIN native_event_sources src ON src.club_id=e.club_id AND src.page_id=e.page_id
            LEFT JOIN native_stadtland_event_news n ON n.club_id=e.club_id AND n.page_id=e.page_id AND n.slot=?
            WHERE e.club_id=? AND e.starts_at>=? AND e.starts_at<? AND e.status='scheduled' AND e.is_notice=0
              AND src.state='active' AND src.source IN ('facebook','eventbrite')
              AND (n.page_id IS NULL OR (n.status='checking' AND n.updated_at<=?))
            ORDER BY recorded_page IS NULL DESC,e.starts_at,e.page_id",
            [$slot,$club,...$window,gmdate('Y-m-d H:i:s',$now->getTimestamp()-60)]);
        $candidates=$statement->fetchAll(PDO::FETCH_ASSOC);
        $page=null;
        foreach ($candidates as $row) {
            $start=new DateTimeImmutable($row['starts_at'],new DateTimeZone('UTC'));
            if ($slot==='d0') {
                if ($now<self::todayAt($start)) continue;
                $old=Db::run($this->db,"SELECT status,remote_id FROM native_stadtland_event_news WHERE club_id=? AND page_id=? AND slot='d7'",
                    [$club,$row['page_id']])->fetch(PDO::FETCH_ASSOC);
                if ($old && $old['status']!=='replaced') continue;
            }
            $candidate=(new Events($this->db,$club,$access))->publicId($row['page_id']);
            if (!$candidate || $candidate['published_version']!==(int)$row['revision'] || $candidate['event_status']!=='scheduled') continue;
            if ($slot==='d0' && $now>=\Kulturhus\Native\Cms\EventWindow::until($candidate,$start,EventDetails::end($candidate))) continue;
            $page=$candidate;
            break;
        }
        if (!$page) return 'idle';
        $message = self::message($page,Identity::forClub($this->db,$club)['origin'],$slot);
        $identity = $this->connection->publicationIdentity($access);
        if (empty($identity['organization_id'])) throw new DomainException('Vereinsabsender fehlt.');
        $remote=$this->existing($access,$identity,$message,$row['image_id']);
        if ($slot==='d0' && $row['status']!==null && $row['status']!=='checking') return 'review';
        if ($row['status']===null) {
            $imageId=null;
            if (!$remote) {
                // Uploading the image does not publish a post.
                $photo=StadtLandImage::upload($this->db,$access,$this->mediaRoot,$page,$slot,$this->connection,$identity['connection_id']);
                $temp=Sender::id($photo['id']??null);
                $imageId=Sender::id($photo['mediaItem']['id']??null);
            }
            if ($slot==='d0' && !$remote) {
                $reminder=$message;$reminder['title']=self::REMINDER;
                $current=Db::run($this->db,"SELECT revision,starts_at FROM khcms_events WHERE club_id=? AND page_id=? AND status='scheduled' AND is_notice=0",[$club,$row['page_id']])->fetch();
                if (!$current || (int)$current['revision']!==(int)$row['revision'] || $current['starts_at']!==$row['starts_at']) return 'idle';
                if ($this->existing($access,$identity,$reminder,null)!==null) return 'review';
                $remote=$this->existing($access,$identity,$message,null);
                if ($remote!==null) $imageId=null;
            }
            // Reserve before the POST. A timeout or process restart may only trigger a read.
            $count = Db::run($this->db, "INSERT INTO native_stadtland_event_news
                (club_id,page_id,slot,revision,event_start,status,remote_id,image_id,text_hash,created_at,updated_at)
                SELECT club_id,page_id,?,revision,starts_at,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM khcms_events
                WHERE club_id=? AND page_id=? AND revision=? AND starts_at=? AND status='scheduled' AND is_notice=0",
                [$slot,$remote ? 'existing':'checking',$remote,$imageId,hash('sha256',$message['text']),$club,$row['page_id'],$row['revision'],$row['starts_at']])->rowCount();
            if ($remote) return 'existing';
            if ($count !== 1) return 'idle';
            $this->connection->createNews($access,$identity,$message['title'],$message['text'],$temp);
            $remote = $this->existing($access,$identity,$message,$imageId);
        }
        Db::run($this->db, "UPDATE native_stadtland_event_news
            SET status=CASE WHEN ? IS NOT NULL THEN 'sent' WHEN created_at<=UTC_TIMESTAMP()-INTERVAL 15 MINUTE
                THEN 'review' ELSE 'checking' END,remote_id=?,updated_at=UTC_TIMESTAMP()
            WHERE club_id=? AND page_id=? AND slot=? AND status='checking'",[$remote,$remote,$club,$row['page_id'],$slot]);
        return $remote ? 'sent' : 'review';
    }
}
