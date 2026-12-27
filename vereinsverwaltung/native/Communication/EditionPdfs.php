<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use DomainException;
use PDO;
use Kulturhus\Native\Shared\{Db,SecretBox};
use Kulturhus\Native\Delivery\DeliveryNotStarted;

/** A sealed, immutable mail copy per edition. Names and hashes live only in sealed jobs.
 * Parts are bound to the browser original and have no delivery addresses or unsubscribe tokens. */
final class EditionPdfs
{
    private const PART = 1048576;
    private const CACHE_BYTES = 4194304;
    private ?string $lastKey = null;
    private array $lastFiles = [];

    public function __construct(private PDO $db, private SecretBox $box) {}

    public static function install(PDO $db):void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS native_newsletter_pdf_parts (
            club_id VARCHAR(64) NOT NULL, view_hash CHAR(64) NOT NULL,
            part SMALLINT UNSIGNED NOT NULL, ciphertext MEDIUMTEXT CHARACTER SET ascii NOT NULL,
            PRIMARY KEY(club_id,view_hash,part)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }

    private static function key(string $club,string $view,array $manifest):string
    {
        return 'newsletter-pdf:'.hash('sha256',json_encode([$club,$view,$manifest],JSON_THROW_ON_ERROR));
    }

    public function store(string $club,string $view,array $frozen):array
    {
        if (!$this->db->inTransaction()) throw new \LogicException('Die Versandplanung benötigt eine Transaktion.');
        $manifest=[];
        foreach ($frozen as $file) {
            unset($file['base64']);
            $manifest[]=$file;
        }
        $key=self::key($club,$view,$manifest);
        $part=0;
        foreach ($frozen as $file) {
            for ($offset=0;$offset<strlen($file['base64']);$offset+=self::PART) {
                $sealed=$this->box->seal($key.':'.$part,[substr($file['base64'],$offset,self::PART)]);
                Db::run($this->db,'INSERT INTO native_newsletter_pdf_parts (club_id,view_hash,part,ciphertext)
                    VALUES (?,?,?,?)',[$club,$view,$part++,$sealed]);
            }
        }
        return $manifest;
    }

    /** Called only after authorization. Cache one small original for this worker run. */
    public function files(string $club,array $payload):array
    {
        try {
            $view=$payload['newsletter_original']['view_hash']??null;
            $files=$payload['document_attachments']['archive_v1']??null;
            if (!is_string($view)||!preg_match('/\A[a-f0-9]{64}\z/D',$view)||!is_array($files)
                ||!array_is_list($files)||!$files||count($files)>DocumentAttachments::MAX_FILES
                ||array_keys($payload['document_attachments'])!==['archive_v1']) throw new DomainException();
            $key=self::key($club,$view,$files);
            if ($key===$this->lastKey) return $this->lastFiles;
            $this->lastKey=null;
            $this->lastFiles=[];
            $total=0;
            $lengths=[];
            foreach ($files as $index=>$file) {
                if (!is_int($file['bytes']??null)||$file['bytes']<8||isset($file['base64'])
                    ||($total+=$file['bytes'])>DocumentAttachments::MAX_BYTES) throw new DomainException();
                $files[$index]['base64']='';
                $lengths[]=intdiv($file['bytes']+2,3)*4;
            }
            $part=$index=0;
            foreach (Db::stream($this->db,'SELECT part,ciphertext FROM native_newsletter_pdf_parts
                WHERE club_id=? AND view_hash=? ORDER BY part',[$club,$view]) as $row) {
                if ((int)$row['part']!==$part||!isset($lengths[$index])) throw new DomainException();
                $data=$this->box->open($key.':'.$part++,$row['ciphertext'])[0]??null;
                if (!is_string($data)||strlen($data)!==min(self::PART,$lengths[$index])) throw new DomainException();
                $files[$index]['base64'].=$data;
                $lengths[$index]-=strlen($data);
                if ($lengths[$index]===0) ++$index;
            }
            if ($index!==count($files)) throw new DomainException();
            // The transport still validates the original PDF bytes before composing MIME.
            if ($total<=self::CACHE_BYTES) {
                $this->lastKey=$key;
                $this->lastFiles=$files;
            }
            return $files;
        } catch (DomainException|\JsonException $error) {
            throw new DeliveryNotStarted('newsletter_pdf_invalid');
        }
    }
}
