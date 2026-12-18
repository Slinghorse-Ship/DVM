<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use Closure;
use DomainException;
use PDO;
use RuntimeException;
use Kulturhus\Native\Delivery\{DeferredDelivery, StoryMediaNotPublished, UncertainDelivery};
use Kulturhus\Native\Shared\{Db, Identity};

final class InstagramStoryDelivery
{
    public function __construct(private PDO $db, private ?string $mediaRoot, private Closure $request) {}

    public function send(string $club, array $account, array $frame, array $job): string
    {
        $reference = $job['external_id'] ?? '';
        if ($reference === '' || preg_match('/\Ainstagram:story-retry:([23])\z/D', $reference, $retry)) {
            return $this->create($club,$account,$frame,(int)($retry[1]??1));
        }

        if (preg_match('/\Ainstagram:story-(check|media):([0-9_]{1,100}):([1-3]):([0-4])\z/D', $reference, $proof)) {
            return $this->verify($account, $proof[1], $proof[2], (int)$proof[3], (int)$proof[4]);
        }
        if (preg_match('/\Ainstagram:container:([0-9_]{1,100})\z/D', $reference, $legacy)) {
            if (($job['reason']??null)==='container_waiting') {
                throw new DeferredDelivery('instagram:story-container:'.$legacy[1].':1','story_container_waiting');
            }
            return $this->verify($account, 'check', $legacy[1], 1, 0);
        }
        if (!preg_match('/\Ainstagram:story-container:([0-9_]{1,100}):([1-3])\z/D', $reference, $container)) {
            throw new DomainException('Gespeicherte Instagram-Story-Kennung prüfen.');
        }

        $id = $container[1];
        $attempt = (int)$container[2];
        $checkpoint = 'instagram:story-check:'.$id.':'.$attempt.':0';
        $acknowledged = Db::run($this->db, "SELECT external_id FROM native_delivery_jobs
            WHERE club_id=? AND id=? AND kind='meta' AND status='processing'",
            [$club,$job['id']])->fetchColumn();
        if ($acknowledged !== $checkpoint) {
            throw new DomainException('Gesicherten Instagram-Veröffentlichungsauftrag prüfen.');
        }
        try {
            $state = $this->containerStatus($account, $id);
        } catch (RuntimeException) {
            if ((int)$job['attempts'] < 8) throw new DeferredDelivery($reference, 'story_container_waiting');
            throw new UncertainDelivery($reference, 'story_container_not_ready');
        }
        if ($state === 'PUBLISHED') return 'instagram:container:'.$id;
        if (in_array($state,['ERROR','EXPIRED'],true)) throw new StoryMediaNotPublished(true,$attempt);
        if ($state === 'IN_PROGRESS' && (int)$job['attempts'] < 8) {
            throw new DeferredDelivery($reference, 'story_container_waiting');
        }
        if ($state !== 'FINISHED') throw new UncertainDelivery($reference, 'story_container_not_ready');
        try {
            $media = self::id(($this->request)($account, 'POST', $account['instagram_id'].'/media_publish',
                ['creation_id'=>$id]));
        } catch (RuntimeException) {
            // The public write may already have succeeded. Persist a read-only phase.
            throw new DeferredDelivery($checkpoint, 'story_publication_verifying');
        }
        throw new DeferredDelivery('instagram:story-media:'.$media.':'.$attempt.':0', 'story_publication_verifying');
    }

    private function create(string $club,array $account,array $frame,int $attempt): string
    {
        $this->assertImage($club, $frame, $attempt);
        try {
            $id = self::id(($this->request)($account, 'POST', $account['instagram_id'].'/media',
                ['image_url'=>$frame['image_url'], 'media_type'=>'STORIES'], true));
        } catch (StoryMediaNotPublished $error) {
            throw $error->atAttempt($attempt);
        } catch (RuntimeException) {
            error_log('Kulturhus Instagram story media: transport or container ID not confirmed');
            throw new StoryMediaNotPublished(true,$attempt);
        }
        throw new DeferredDelivery('instagram:story-container:'.$id.':'.$attempt, 'story_container_waiting');
    }

    private function verify(array $account, string $kind, string $id, int $attempt, int $checks): string
    {
        $state = null;
        try {
            if ($kind === 'media') {
                $result = ($this->request)($account,'GET',$id.'?fields=id,media_product_type');
                if (($result['id'] ?? null) === $id && ($result['media_product_type'] ?? null) === 'STORY') {
                    return 'instagram:media:'.$id;
                }
            } else {
                $state = $this->containerStatus($account,$id);
                if ($state === 'PUBLISHED') return 'instagram:container:'.$id;
            }
        } catch (RuntimeException) {
            // A provider read can fail temporarily; it must not repeat publication.
        }
        if (in_array($state,['ERROR','EXPIRED'],true)) throw new StoryMediaNotPublished(true,$attempt);
        $reference = 'instagram:story-'.$kind.':'.$id.':'.$attempt.':'.$checks;
        if ($checks >= 4) throw new UncertainDelivery($reference, 'story_publication_unconfirmed');
        throw new DeferredDelivery('instagram:story-'.$kind.':'.$id.':'.$attempt.':'.($checks+1), 'story_publication_verifying');
    }

    private function containerStatus(array $account, string $id): string
    {
        $result = ($this->request)($account,'GET',$id.'?fields=id,status_code');
        if (($result['id'] ?? null) !== $id || !is_string($result['status_code'] ?? null)) {
            throw new RuntimeException('Instagram-Containerstatus nicht bestätigt.');
        }
        return $result['status_code'];
    }

    private function assertImage(string $club, array $frame, int $attempt): void
    {
        $origin = Identity::forClub($this->db,$club)['origin'];
        $prefix = $origin.'/publication-image/';
        $url = $frame['image_url'] ?? '';
        try {
            if ($origin === '' || $this->mediaRoot === null || !str_starts_with($url,$prefix)) {
                throw new DomainException('Freigabelink fehlt.');
            }
            $photo = Images::publicFile($this->db,$club,substr($url,strlen($prefix)),$this->mediaRoot);
            if (!$photo || $photo['mime'] !== 'image/jpeg' || basename($photo['path']) !== $frame['image_id'].'.jpg' ||
                !hash_equals($frame['image_hash'],hash_file('sha256',$photo['path']))) {
                throw new DomainException('Freigegebene JPEG-Datei fehlt.');
            }
            $size = @getimagesize($photo['path']);
            if (!$size || $size[0] !== 1080 || $size[1] !== 1920 || $size[2] !== IMAGETYPE_JPEG) {
                throw new DomainException('Story-Datei muss JPEG mit 1080 × 1920 Pixeln sein.');
            }
        } catch (DomainException|\InvalidArgumentException $error) {
            error_log('Kulturhus Instagram story image check: '.$error->getMessage());
            throw new StoryMediaNotPublished(false,$attempt,'story_image_invalid');
        }
    }

    private static function id(array $response): string
    {
        $id = $response['id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[0-9_]{1,100}\z/D',$id)) {
            throw new RuntimeException('Meta-Kennung nicht bestätigt.');
        }
        return $id;
    }
}
