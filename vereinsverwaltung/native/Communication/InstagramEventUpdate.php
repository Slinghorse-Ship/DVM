<?php
declare(strict_types=1);

namespace Kulturhus\Native\Communication;

use DomainException;
use PDO;
use RuntimeException;
use Kulturhus\Native\Cms\Events;
use Kulturhus\Native\Integration\Accounts;
use Kulturhus\Native\Shared\{Access, Db, Identity, SecretBox};

/** Runs under the club's event-publish lock. Keep the original sent job as history. */
final class InstagramEventUpdate
{
    public function __construct(
        private PDO $db,
        private SecretBox $box,
        private string $mediaRoot,
        private \Closure $call,
    ) {}

    private string $club;
    private array $account;
    private array $state;
    private int $version;

    public function run(Access $access, string $since, array $config): string
    {
        if (!in_array('post', $config['formats'], true)) return 'idle';
        $this->club = $access->require('social', 'publish')['club_id'];
        $access->require('website', 'read');
        $record = Db::run($this->db, 'SELECT version,ciphertext FROM native_instagram_event_sync WHERE club_id=?',
            [$this->club])->fetch();
        if (!$record || $this->db->inTransaction()) return 'idle';
        $this->version = (int)$record['version'];
        $this->state = $this->box->open('ig-events:'.$this->club, $record['ciphertext']);
        if (!empty($this->state['review'])) return 'review';
        if (($this->state['next'] ?? 0) > time()) return 'pending';
        $rows = $this->sources($since);
        $changes = array_filter($rows, static fn($r) => $r['changed']);
        if (!$changes && empty($this->state['batch'])) return 'idle';
        $this->account = (new Accounts($this->db,$this->box))->get($this->club,'meta');
        if ($this->state['binding'] !== Accounts::binding($this->account) ||
            $this->state['account'] !== $this->account['instagram_id']) return 'review';

        try {
            if (empty($this->state['batch'])) {
                $this->plan($access, $rows, $config);
                if (empty($this->state['batch'])) return 'unchanged';
            }
            return $this->advance($access,$rows,$config);
        } catch (DomainException|RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            $attempt = ($this->state['errors'] ?? 0) + 1;
            $this->state['errors'] = $attempt;
            $this->state['next'] = time() + ($attempt === 1 ? 60 : 600);
            error_log('Instagram event update: '.basename($error->getFile()).':'.$error->getLine());
            if ($attempt >= 3) return $this->stop('retry_limit');
            $this->save();
            return 'pending';
        }
    }

    private function save(): void
    {
        $cipher = $this->box->seal('ig-events:'.$this->club, $this->state);
        $changed = Db::run($this->db, 'UPDATE native_instagram_event_sync
            SET ciphertext=?,version=version+1,updated_at=UTC_TIMESTAMP() WHERE club_id=? AND version=?',
            [$cipher,$this->club,$this->version])->rowCount();
        if ($changed !== 1) throw new \LogicException('Instagram-Abgleich inzwischen geändert.');
        ++$this->version;
    }

    private function stop(string $reason): string
    {
        $this->state['review'] = $reason;
        $this->save();
        return 'review';
    }

    private function sources(string $since): array
    {
        $rows = Db::run($this->db, "SELECT e.page_id,e.revision,e.local_year,p.page_revision,p.item_id,
                j.id,j.external_id,j.ciphertext
            FROM native_social_event_preparations p
            JOIN khcms_events e ON e.club_id=p.club_id AND e.page_id=p.page_id
            JOIN native_event_sources src ON src.club_id=p.club_id AND src.page_id=p.page_id
            JOIN native_delivery_sources ds ON ds.club_id=p.club_id AND ds.item_id=p.item_id AND ds.module='social'
            JOIN native_delivery_jobs j ON j.club_id=ds.club_id AND j.id=ds.job_id
            WHERE p.club_id=? AND p.created_at>=? AND p.slot='initial' AND p.kind='post'
              AND p.state='auto_scheduled' AND src.state='active' AND src.source IN ('facebook','eventbrite')
              AND e.status IN ('scheduled','sold_out') AND e.starts_at>UTC_TIMESTAMP()
              AND j.kind='meta' AND j.status='sent' AND j.external_id LIKE 'instagram:media:%'
              ", [$this->club,$since])->fetchAll();
        $sources = [];
        foreach ($rows as $row) {
            $seen = $this->state['posts'][$row['id']]['revision'] ?? $row['page_revision'];
            $row['changed'] = (int)$row['revision'] > (int)$seen;
            $sources[$row['id']] = $row;
        }
        return $sources;
    }

    private function api(string $method, string $path, ?array $data=null): array
    {
        return ($this->call)($this->account,$method,$path,$data);
    }

    private function feed(): array
    {
        $response = $this->api('GET',$this->account['instagram_id'].'/media?fields=id,media_type,timestamp,caption,comments_count&limit=100');
        $posts = $response['data'] ?? null;
        if (!is_array($posts) || !array_is_list($posts)) throw new RuntimeException('Feed fehlt.');
        $prior = PHP_INT_MAX;
        foreach ($posts as $post) {
            $at = strtotime($post['timestamp'] ?? '');
            if (!$at || $at > $prior || !ctype_digit($post['id'] ?? '')) throw new RuntimeException('Feed-Reihenfolge unklar.');
            $prior = $at;
        }
        return $posts;
    }

    private static function matches(array $post, string $id, string $hash): bool
    {
        return ($post['id'] ?? '') === $id && ($post['media_type'] ?? '') === 'IMAGE'
            && hash_equals($hash, hash('sha256',$post['caption'] ?? ''));
    }

    private function plan(Access $access, array $rows, array $config): void
    {
        $events = new Events($this->db,$this->club,$access);
        $origin = Identity::forClub($this->db,$this->club)['origin'];
        if (!$origin) throw new DomainException('Vereinsdomain fehlt.');
        $checked = [];
        $candidates = [];
        foreach ($rows as $id=>$row) {
            $job = $this->box->open('job:'.$this->club.':'.$id, $row['ciphertext']);
            if (($this->state['posts'][$id]['status'] ?? '') === 'legacy') {
                $checked[$id] = ['revision'=>(int)$row['revision'],'status'=>'legacy'];
                continue;
            }
            if ($job['channel'] !== 'instagram' || $job['kind'] !== 'post' ||
                $job['approval']['item'] !== $row['item_id'] || $this->account['instagram_id'] !== $job['instagram_id'] ||
                $this->account['page_id'] !== $job['page_id'] || $this->state['binding'] !== ($job['connection_id'] ?? '')) continue;
            $post = $this->state['posts'][$id] ?? [
                'media'=>substr($row['external_id'],strlen('instagram:media:')), 'image'=>$job['image_id'],
                'caption_hash'=>hash('sha256',$job['caption']), 'published_revision'=>(int)$row['page_revision'],
                'revision'=>(int)$row['page_revision'],
            ];
            if (!$row['changed'] && ($post['status'] ?? '') === 'commented') continue;
            $page = $events->publicId($row['page_id']);
            if (!$page || $page['published_version'] !== (int)$row['revision']) continue;
            $old = Db::run($this->db,'SELECT payload_json FROM khcms_revisions WHERE club_id=? AND page_id=? AND revision=?',
                [$this->club,$page['id'],$post['published_revision']])->fetchColumn();
            if (!$old) continue;
            $old = json_decode($old,true,64,JSON_THROW_ON_ERROR);
            $content = EventDrafts::eventContent($page,$config['locale']);
            $caption = $page['title']."\n\n".$content['body']."\n".$origin.'/'.ltrim($page['slug'],'/');
            $visual = static fn(array $p) => [$p['title'],$p['event_start'],$p['event_end'] ?? '',
                $p['event_timezone'],$p['event_location'],$p['event_address'],$p['slug'],$p['media_ids'][0] ?? ''];
            $redraw = $visual($page) !== $visual($old);
            $different = $redraw || hash('sha256',$caption) !== $post['caption_hash'];
            $changed = $row['changed'] && $different;
            $post['revision'] = $page['published_version'];
            if ($row['changed']) {
                $post['status'] = $different ? 'outside_block' : 'unchanged';
                $checked[$id] = $post;
            }
            if (mb_strlen($caption) > 2200 || empty($page['media_ids'][0]) || !ctype_digit($post['media'])) {
                if ($changed) $checked[$id]['status'] = 'review';
                continue;
            }
            $year = (int)$row['local_year'];
            $candidates[$post['media']] = compact('id','caption','redraw','post','year','changed');
        }
        // Unchanged programme posts above or between edits move with the block.
        // Never cross an unrelated post, a reel, another programme year or a manual edit.
        $batch = [];
        $length = 0;
        if (array_filter($candidates,static fn($e) => $e['changed'])) {
            $feed = $this->feed();
            if (!$feed) throw new RuntimeException('Leere Instagram-Antwort.');
            foreach ($feed as $index=>$remote) {
                $entry = $candidates[$remote['id']] ?? null;
                if (!$entry || !self::matches($remote,$entry['post']['media'],$entry['post']['caption_hash'])) break;
                if (($remote['comments_count'] ?? null) !== 0) {
                    if (isset($checked[$entry['id']])) $checked[$entry['id']]['status'] = 'commented';
                    break;
                }
                if ($batch && $entry['year'] !== $batch[0]['year']) break;
                if (isset($feed[$index+1]) && strtotime($feed[$index+1]['timestamp']) === strtotime($remote['timestamp'])) break;
                $batch[] = $entry;
                if ($entry['changed']) $length = count($batch);
            }
            $batch = array_slice($batch,0,$length);
        }
        foreach ($batch as $entry) unset($checked[$entry['id']]);
        foreach ($checked as $id=>$post) $this->state['posts'][$id] = $post;
        if ($batch) {
            $this->state['batch'] = $batch;
            $this->state['below'] = $feed[count($batch)]['id'] ?? null;
        }
        unset($this->state['next'],$this->state['errors']);
        $this->save();
    }

    /** After each replacement, the already replaced suffix sits above the remaining originals. */
    private static function inOrder(array $feed, array $batch, int $index, bool $deleted=false): bool
    {
        $position = 0;
        foreach (array_slice($batch,$index+1) as $entry) {
            if (!self::matches($feed[$position++] ?? [],$entry['new'],hash('sha256',$entry['caption']))) return false;
        }
        foreach (array_slice($batch,0,$index+($deleted ? 0 : 1)) as $entry) {
            $old = $entry['post'];
            if (!self::matches($feed[$position++] ?? [],$old['media'],$old['caption_hash'])) return false;
        }
        return true;
    }

    private function advance(Access $access, array $rows, array $config): string
    {
        $batch = &$this->state['batch'];
        $index = $this->state['index'] ?? count($batch)-1;
        $entry = &$batch[$index];
        if (isset($entry['deleting'])) return $this->publish($index);
        foreach ($batch as $item) {
            $row = $rows[$item['id']] ?? null;
            if (!$row || (int)$row['revision'] !== $item['post']['revision']) {
                if (isset($this->state['index'])) return $this->stop('source_changed');
                unset($this->state['batch'],$this->state['below']);
                $this->save();
                return 'pending';
            }
        }
        $account = $this->account['instagram_id'];
        $quota = $this->api('GET',$account.'/content_publishing_limit?fields=config,quota_usage')['data'][0] ?? [];
        if (($quota['quota_usage'] ?? 0)+$index+1 > ($quota['config']['quota_total'] ?? 0)) {
            throw new RuntimeException('Instagram-Veröffentlichungslimit prüfen.');
        }
        // Prepare the full block and wait for every image before removing any original.
        $created = 0;
        for ($i=0; $i<=$index; ++$i) {
            if (isset($batch[$i]['container'])) continue;
            $this->prepare($access,$batch[$i],$rows[$batch[$i]['id']],$config);
            $this->save();
            if (++$created >= 3) return 'pending';
        }
        if ($created) return 'pending';
        for ($i=0; $i<=$index; ++$i) {
            $status = $this->api('GET',$batch[$i]['container'].'?fields=status_code')['status_code'] ?? '';
            if ($status === 'IN_PROGRESS' && time()-$batch[$i]['created'] < 900) return 'pending';
            if ($status !== 'FINISHED') return $this->stop('container_not_ready');
            ImageUsage::storedImage($this->db,$this->club,$batch[$i]['image']);
        }
        $access->require('social','publish');
        $fresh = (new Accounts($this->db,$this->box))->get($this->club,'meta');
        if (Accounts::binding($fresh) !== $this->state['binding'] || $fresh['instagram_id'] !== $account) {
            return $this->stop('account_changed');
        }
        foreach ($batch as $item) {
            $revision = Db::run($this->db,"SELECT revision FROM khcms_events WHERE club_id=? AND page_id=?
                AND status IN ('scheduled','sold_out') AND starts_at>UTC_TIMESTAMP()",
                [$this->club,$rows[$item['id']]['page_id']])->fetchColumn();
            if ((int)$revision !== $item['post']['revision']) return 'pending';
        }
        $feed = $this->feed();
        if (!self::inOrder($feed,$batch,$index)) {
            if (isset($this->state['index'])) return $this->stop('feed_changed');
            unset($this->state['batch'],$this->state['below']);
            $this->save();
            return 'pending';
        }
        // The feed may have changed since preparation. Check every remaining original.
        $remaining = array_slice($feed,count($batch)-1-$index,$index+1);
        foreach ($remaining as $offset=>$original) {
            if (($original['comments_count'] ?? null) !== 0) {
                return $this->protectComments($batch[$offset]);
            }
        }
        $comments = $this->api('GET',$entry['post']['media'].'/comments?fields=id&limit=1');
        if (($comments['data'] ?? null) !== [] || isset($comments['paging']['next'])) {
            return $this->protectComments($entry);
        }
        $entry['deleting'] = time();
        unset($this->state['errors'],$this->state['next']);
        $this->save();
        $result = $this->api('DELETE',$entry['post']['media']);
        if (($result['success'] ?? false) !== true) throw new RuntimeException('Löschung nicht bestätigt.');
        $entry['deleted'] = true;
        $this->save();
        return $this->publish($index);
    }

    private function protectComments(array $entry): string
    {
        $post = $entry['post'];
        $post['status'] = 'commented';
        $this->state['posts'][$entry['id']] = $post;
        unset($this->state['batch'], $this->state['below'], $this->state['index'],
            $this->state['errors'], $this->state['next']);
        $this->save();
        return 'unchanged';
    }

    private function prepare(Access $access, array &$item, array $row, array $config): void
    {
        $origin = Identity::forClub($this->db,$this->club)['origin'];
        $image = $item['post']['image'];
        if ($item['redraw']) {
            $page = (new Events($this->db,$this->club,$access))->publicId($row['page_id']);
            if (!$page || $page['published_version'] !== $item['post']['revision']) {
                throw new DomainException('Veranstaltung inzwischen geändert.');
            }
            $image = $this->render($access,$page,$config,EventDrafts::eventContent($page,$config['locale']),$origin);
        }
        ImageUsage::storedImage($this->db,$this->club,$image);
        (new Images($this->db,$access,$this->mediaRoot))->jpeg($image);
        $token = bin2hex(random_bytes(32));
        Db::run($this->db,"INSERT INTO native_image_capabilities(token_hash,club_id,image_id,expires_at,format)
            VALUES(?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY),'jpeg')",[hash('sha256',$token),$this->club,$image]);
        $result = $this->api('POST',$this->account['instagram_id'].'/media',
            ['image_url'=>$origin.'/publication-image/'.$token,'caption'=>$item['caption']]);
        if (!ctype_digit($result['id'] ?? '')) throw new RuntimeException('Instagram-Vorbereitung fehlgeschlagen.');
        $item['image'] = $image;
        $item['container'] = $result['id'];
        $item['created'] = time();
    }

    private function publish(int $index): string
    {
        $batch = &$this->state['batch'];
        $entry = &$batch[$index];
        $hash = hash('sha256',$entry['caption']);
        $feed = $this->feed();
        if (!isset($entry['new'])) {
            $status = $this->api('GET',$entry['container'].'?fields=status_code')['status_code'] ?? '';
            if ($status === 'PUBLISHED') {
                $matches = array_filter($feed,static fn($p) =>
                    $p['media_type'] === 'IMAGE' && strtotime($p['timestamp']) >= $entry['deleting']-5 &&
                    hash('sha256',$p['caption'] ?? '') === $hash);
                if (count($matches) !== 1) throw new RuntimeException('Instagram-Ergebnis unklar.');
                $entry['new'] = reset($matches)['id'];
            } else {
                if ($status !== 'FINISHED' || in_array($entry['post']['media'],array_column($feed,'id'),true) ||
                    !self::inOrder($feed,$batch,$index,true) ||
                    (count($batch) === 1 && ($feed[0]['id'] ?? null) !== $this->state['below']) ||
                    (!$feed && empty($entry['deleted']))) {
                    throw new RuntimeException('Instagram-Reihenfolge oder Löschstatus prüfen.');
                }
                if (($entry['attempts'] ?? 0) >= 3) return $this->stop('publish_limit');
                if (($entry['retry_at'] ?? 0) > time()) return 'pending';
                $entry['attempts'] = ($entry['attempts'] ?? 0)+1;
                $entry['retry_at'] = time()+($entry['attempts'] === 1 ? 60 : 600);
                $this->save();
                $result = $this->api('POST',$this->account['instagram_id'].'/media_publish',
                    ['creation_id'=>$entry['container']]);
                if (!ctype_digit($result['id'] ?? '')) throw new RuntimeException('Instagram-Ergebnis fehlt.');
                $entry['new'] = $result['id'];
            }
            $this->save();
        }
        $published = $this->api('GET',$entry['new'].'?fields=id,media_type,caption');
        if (!self::matches($published,$entry['new'],$hash)) throw new RuntimeException('Instagram-Text prüfen.');
        if (!self::inOrder($this->feed(),$batch,$index-1)) throw new RuntimeException('Reihenfolge prüfen.');
        $this->state['posts'][$entry['id']] = ['media'=>$entry['new'],'image'=>$entry['image'],
            'caption_hash'=>$hash,'published_revision'=>$entry['post']['revision'],
            'revision'=>$entry['post']['revision'],'status'=>'updated'];
        unset($this->state['next'],$this->state['errors']);
        if ($index > 0) $this->state['index'] = $index-1;
        else unset($this->state['batch'],$this->state['below'],$this->state['index']);
        $this->save();
        return 'updated';
    }

    private function render(Access $access, array $page, array $config, array $content, string $origin): string
    {
        $workspace = new Workspace($this->db, $access, 'social', $this->mediaRoot);
        $item = $workspace->save([
            'kind'=>'post', 'template'=>'social-post', 'status'=>'archived', 'channels'=>['instagram'],
            'title'=>$page['title'], 'body'=>$content['body'],
            'summary'=>trim($content['date']."\n".$content['place']),
            'destination_url'=>$origin.'/'.ltrim($page['slug'], '/'),
            'blocks'=>[['type'=>'image', 'media_ref'=>$page['media_ids'][0], 'alt'=>$page['title']]],
            'image_design'=>$config['design'],
        ]);
        return (new Images($this->db, $access, $this->mediaRoot))->render($item['id'])[0];
    }
}
