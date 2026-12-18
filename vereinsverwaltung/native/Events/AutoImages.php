<?php declare(strict_types=1);
namespace Kulturhus\Native\Events;

use DomainException;
use PDO;
use RuntimeException;
use Kulturhus\Native\Cms\{Conflict, EventDetails, Media, Pages};
use Kulturhus\Native\Shared\{Access, Db};

/** Sync the provider cover while preserving unpublished work and other gallery images. */
final class AutoImages
{
    public static function sync(
        PDO $db, Access $access, string $root, string $provider, array $results,
        array $covers, callable $assertAccount
    ): array {
        $club = $access->club();
        $pages = new Pages($db, $access);
        $deadline = hrtime(true) + 20_000_000_000;
        $processed = 0;
        foreach ($results as &$result) {
            if (!in_array($result['status'], ['published', 'draft', 'unchanged', 'duplicate-linked'], true)) continue;
            $page = $pages->get($result['id']);
            if (($page['media_ids'] && $provider!=='facebook') || $page['archived'] || ($page['trashed_at'] ?? null) !== null ||
                EventDetails::start($page)->getTimestamp() <= time()) continue;

            $source = Db::run($db, "SELECT * FROM native_event_sources
                WHERE club_id=? AND page_id=? AND state='active'",
                [$club, $page['id']])->fetch();
            if (!$source) continue;
            $externalId = $result['external_id'] ?? $source['external_id'];
            if ($source['source'] !== $provider) {
                $alias = Db::run($db, 'SELECT page_id FROM native_event_source_aliases
                    WHERE club_id=? AND source=? AND external_id=?', [$club,$provider,$externalId])->fetchColumn();
                if ($alias !== $page['id']) continue;
            }
            $cover = $covers[$externalId] ?? '';
            $url = is_array($cover)?$cover['url']:$cover;
            if ($url === '') continue;
            $coverKey = is_array($cover)?$cover['key']:'';
            $metadata = json_decode($source['metadata_json']??'{}',true,32,JSON_THROW_ON_ERROR)??[];
            if ($provider==='facebook' && $source['source']==='facebook' && $page['media_ids']
                && ($metadata['image_provider']??'')==='facebook'
                && ($metadata['image_source_key']??'')===$coverKey
                && ($metadata['image_media_id']??'')===$page['media_ids'][0]) continue;
            if ($processed >= 10 || hrtime(true) >= $deadline) break;
            $draft = self::draft($db, $club, $page['id']);
            $imported=self::revision($db,$club,$page['id'],(int)$source['imported_version']);
            $sameDraft=$draft!==null&&$draft===$imported;
            $publicDraft=$draft!==null&&$page['published_revision']!==null&&$draft===self::revision($db,$club,$page['id'],(int)$page['published_revision']);
            if (!$sameDraft && !($provider==='facebook'&&$source['source']==='facebook'&&$publicDraft)) continue;
            ++$processed;

            $file = tempnam($root, 'provider-photo-');
            if ($file === false) throw new RuntimeException('Privates Bildziel nicht verfügbar.');
            try {
                ImageDownload::receive($url, $file, max(1, (int)ceil(($deadline-hrtime(true))/1e9)), $provider);
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file);
                $extension = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'][$mime]
                    ?? throw new DomainException('Anbieter liefert kein unterstütztes Foto.');
                $media = new Media($db, $access, $root);
                $media->upload($file, $provider.'-'.$externalId.'.'.$extension,
                    $page['title'], null,
                    function(array $asset) use ($db, $club, $pages, $page, $source, $draft, $assertAccount, $provider, $url, $coverKey, $metadata, $imported, $publicDraft): void {
                        $assertAccount();
                        $current = Db::run($db, 'SELECT * FROM native_event_sources WHERE club_id=? AND page_id=? FOR SHARE',
                            [$club, $page['id']])->fetch();
                        if ($current !== $source || self::draft($db,$club,$page['id']) !== $draft) {
                            throw new Conflict('Veranstaltungsquelle inzwischen geändert.');
                        }
                        $data = $page;
                        $data['media_ids'] = array_values(array_unique([$asset['id'],...array_slice($page['media_ids'],1)]));
                        $saved = $pages->save($data, $page['version']);
                        $nextMetadata=$source['metadata_json'];
                        if($provider===$source['source']){
                            $metadata['image_media_id']=$asset['id'];
                            $metadata['image_sha256']=$asset['sha256'];
                            $metadata['image_provider']=$provider;
                            if ($provider==='facebook') {
                                $metadata['image_source_key']=$coverKey;
                                $metadata['facebook_local_place']=SourceImporter::placeOverrides($metadata['facebook_local_place']??[],$imported??[],$draft);
                            } else {
                                $metadata['image_source_url']=$url;
                            }
                            $nextMetadata=json_encode($metadata,JSON_THROW_ON_ERROR);
                        }
                        Db::run($db, 'UPDATE native_event_sources SET imported_version=?,metadata_json=? WHERE club_id=? AND page_id=?',
                            [$saved['version'], $nextMetadata, $club, $page['id']]);
                        if ($publicDraft) {
                            $pages->publish($saved['id'], $saved['version']);
                        }
                    });
                $result['image'] = 'attached';
            } catch (DomainException|Conflict|RuntimeException|\InvalidArgumentException $error) {
                $result['image'] = 'failed';
                error_log('Kulturhus event image '.$provider.' '.$source['external_id'].': '.$error->getMessage());
            } finally {
                if (is_file($file)) unlink($file);
            }
        }
        unset($result);
        return $results;
    }

    private static function draft(PDO $db, string $club, string $page): ?array
    {
        $payload = Db::run($db, 'SELECT draft_json FROM khcms_pages WHERE club_id=? AND id=?',
            [$club, $page])->fetchColumn();
        return is_string($payload) ? json_decode($payload, true, 512, JSON_THROW_ON_ERROR) : null;
    }

    private static function revision(PDO $db, string $club, string $page, int $revision): ?array
    {
        $payload = Db::run($db, 'SELECT payload_json FROM khcms_revisions WHERE club_id=? AND page_id=? AND revision=?',
            [$club, $page, $revision])->fetchColumn();
        return is_string($payload) ? json_decode($payload, true, 512, JSON_THROW_ON_ERROR) : null;
    }

}
