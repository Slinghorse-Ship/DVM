<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use Kulturhus\Native\Integration\StadtLandFunk\{Connection,OwnPostsPage,Sender};
use Kulturhus\Native\Shared\{Access,Db};
use DomainException;
use PDO;

/** Only retire unchanged automatic news for the current club and event. */
final class EventNewsReplacement
{
    public function __construct(private PDO $db, private Connection $connection) {}

    private function posts(Access $access,array $identity):array
    {
        $items=[]; $pages=1; $sequence=null;
        for ($i=0;$i<$pages;$i++) {
            $raw=$this->connection->publicationRead($access,$identity['connection_id'],Sender::postsPath($identity,$i));
            $page=OwnPostsPage::read($raw,$i);
            $sequence??=OwnPostsPage::sequence($page);
            $pages=max(1,$page['total_pages']);
            if ($sequence!==OwnPostsPage::sequence($page) || ($i+1<$pages && count($page['content'])!==50)) {
                throw new DomainException('Vereinsnews erneut abgleichen.');
            }
            foreach ($page['content'] as $post) {
                $id=Sender::id($post['id']??null);
                if (isset($items[$id])) throw new DomainException('Vereinsnews nicht eindeutig.');
                $items[$id]=$post;
            }
        }
        return $items;
    }

    public static function matches(array $post,array $identity,string $id,string $hash,?string $image,string $title):bool
    {
        $news=$post['newsItem']??null;
        $pictures=$news['images']??[];
        return ($post['type']??'')==='NEWS_ITEM' && ($post['id']??'')===$id && ($news['id']??'')===$id
            && !empty($identity['organization_id']) && Sender::owns($news,$identity)
            && ($news['creator']['id']??null)===$identity['account_id'] && empty($news['externalId'])
            && ($news['title']??null)===$title && is_string($news['text']??null)
            && hash_equals($hash,hash('sha256',$news['text']))
            && is_array($pictures) && count($pictures)===1 && !empty($pictures[0]['id'])
            && ($image===null || $pictures[0]['id']===$image);
    }

    private function mark(array $row,string $from,string $to):bool
    {
        return Db::run($this->db,"UPDATE native_stadtland_event_news SET status=?,updated_at=UTC_TIMESTAMP()
            WHERE club_id=? AND page_id=? AND slot=? AND remote_id=? AND status=?",
            [$to,$row['club_id'],$row['page_id'],$row['slot'],$row['remote_id'],$from])->rowCount()===1;
    }

    /** Both deadlines are calendar times in Berlin, including DST and exclusive midnight ends. */
    public static function expiry(array $row):\DateTimeImmutable
    {
        $utc=new \DateTimeZone('UTC');
        $local=new \DateTimeZone('Europe/Berlin');
        $start=new \DateTimeImmutable($row['starts_at'],$utc);
        if ($row['slot']==='d7') return $start->setTimezone($local)->setTime(0,1);
        $end=!empty($row['ends_at'])?new \DateTimeImmutable($row['ends_at'],$utc):null;
        $payload=json_decode($row['payload_json'],true,64,JSON_THROW_ON_ERROR);
        $until=\Kulturhus\Native\Cms\EventWindow::until($payload,$start,$end);
        return $until->modify('-1 second')->setTimezone($local)->modify('tomorrow')->setTime(0,1);
    }

    private function unchanged(array $row):bool
    {
        $current=Db::run($this->db,"SELECT revision,starts_at,ends_at FROM khcms_events
            WHERE club_id=? AND page_id=? AND is_notice=0",[$row['club_id'],$row['page_id']])->fetch(PDO::FETCH_ASSOC);
        return $current && (int)$current['revision']===(int)$row['current_revision']
            && $current['starts_at']===$row['starts_at'] && $current['ends_at']===$row['ends_at'];
    }

    private function retire(Access $access,array $identity,array $row):bool
    {
        $id=Sender::id($row['remote_id']);
        $reminder=$row['slot']==='d7';
        $title=$reminder?EventNews::REMINDER:EventNews::TODAY;
        $result=$reminder?'replaced':'expired';
        $status=$row['status'];
        $claim=match($status){'sent'=>'retiring1','retiring1'=>'retiring2','retiring2'=>'retiring3',default=>'retire_review'};
        if (!$this->mark($row,$status,$claim)) return false;
        $items=$this->posts($access,$identity);
        $get=fn()=>$this->connection->reminderStatus($access,$identity,$id);
        $match=static fn(array $p)=>self::matches($p,$identity,$id,$row['text_hash'],$row['image_id'],$title);
        if (!isset($items[$id])) {
            return $get()===[] && $this->mark($row,$claim,$result);
        }
        if ($status==='retiring3') return false;
        if (!$match($items[$id]) || !$match($get())) {
            $this->mark($row,$claim,'retire_review');
            return false;
        }
        if (!$this->unchanged($row)) {
            $this->mark($row,$claim,'sent');
            return false;
        }
        $confirmed=false;
        try {
            $this->connection->retireReminder($access,$identity,$id,null);
            $confirmed=true;
        } catch (\DomainException|\RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
        }
        $items=$this->posts($access,$identity);
        if (isset($items[$id])) return false;
        if (!$confirmed && $get()!==[]) return false;
        return $this->mark($row,$claim,$result);
    }

    public function run(Access $access,?\DateTimeImmutable $now=null):string
    {
        if ($this->db->inTransaction()) throw new DomainException('Separater News-Abgleich erforderlich.');
        $club=$access->require('social','publish')['club_id'];
        $access->require('website','read');
        $local=new \DateTimeZone('Europe/Berlin');
        $now=($now??new \DateTimeImmutable())->setTimezone($local);
        $midnight=$now->setTime(0,0);
        if ($now<$now->setTime(0,1)) $midnight=$midnight->modify('-1 day');
        $utc=new \DateTimeZone('UTC');
        $from=$midnight->setTimezone($utc)->format('Y-m-d H:i:s');
        $to=$midnight->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $rows=Db::run($this->db,"SELECT a.*,e.revision AS current_revision,e.starts_at,e.ends_at,r.payload_json
            FROM native_stadtland_event_news a
            JOIN khcms_events e ON e.club_id=a.club_id AND e.page_id=a.page_id
            JOIN khcms_revisions r ON r.club_id=e.club_id AND r.page_id=e.page_id AND r.revision=e.revision
            WHERE a.club_id=? AND a.image_id IS NOT NULL AND a.remote_id IS NOT NULL AND e.is_notice=0
              AND ((a.slot='d7' AND e.starts_at<?) OR (a.slot='d0' AND e.starts_at<? AND (e.ends_at IS NULL OR e.ends_at<=?)))
              AND (a.status='sent' OR (a.status IN ('retiring1','retiring3') AND a.updated_at<=?)
                   OR (a.status='retiring2' AND a.updated_at<=?))
            ORDER BY e.starts_at,a.page_id,a.slot",[$club,$to,$from,$from,gmdate('Y-m-d H:i:s',$now->getTimestamp()-60),
                gmdate('Y-m-d H:i:s',$now->getTimestamp()-600)])->fetchAll(PDO::FETCH_ASSOC);
        $identity=null;$result='idle';
        foreach ($rows as $row) {
            if ($now<self::expiry($row)) continue;
            $identity??=$this->connection->publicationIdentity($access);
            if (empty($identity['organization_id'])) throw new DomainException('Vereinsabsender der News prüfen.');
            if (!$this->retire($access,$identity,$row)) $result='review';
            elseif ($result!=='review') $result=$row['slot']==='d7'?'replaced':'expired';
        }
        return $result;
    }
}
