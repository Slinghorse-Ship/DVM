<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Native\Web\PublicRoutes;
use Kulturhus\Verein\MySqlDatabaseConnection;
use PDO;

/** An anonymous reader for one database-enforced read-only page. */
final class WebsitePageAccess extends Access
{
    private ?array $reader=null;
    private readonly object $page;

    public static function supports(string $path,string $method):bool
    {
        if(!in_array($method,['GET','HEAD'],true))return false;
        $route=rtrim($path,'/');
        if($route===''||$route==='/site')return true;
        if(str_starts_with($route,'/site/'))$route=substr($route,5);
        $alias=PublicRoutes::pageAlias($route);
        return $alias!==null && explode('/',$alias,2)[0]!=='mitglied-werden';
    }

    private static ?\WeakMap $pages=null;
    private readonly string $actor;
    private bool $repeatable=false;

    /** Only our own repeatable-read page can reuse a resolved URL. */
    public function repeatable(PDO $db):bool
    {
        return $this->repeatable && $this->db===$db && self::snapshot($db)===$this->page;
    }

    /** Only the scoped plain-PDO reader or the manager's SQL read-only transaction. */
    public static function snapshot(PDO $db):?object
    {
        if ($db instanceof MySqlDatabaseConnection) return $db->pageRead();
        return isset(self::$pages[$db]) && $db->inTransaction() ? self::$pages[$db] : null;
    }

    /** Own the transaction for one anonymous GET or HEAD response. */
    public static function begin(PDO $db,string $club,?string $actor=null):self
    {
        if ($db->inTransaction()) throw new \LogicException('Eine eigene Lesetransaktion ist erforderlich.');
        // Applies only to the next transaction, including on pooled connections.
        if ($db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false)
            throw new \RuntimeException('Lesetransaktion nicht verfügbar.');
        if ($db instanceof MySqlDatabaseConnection) {
            $db->beginPageRead();
        } else {
            if ($db->exec('START TRANSACTION READ ONLY')===false) throw new \RuntimeException('Lesetransaktion nicht verfügbar.');
            self::$pages??=new \WeakMap();
            self::$pages[$db]=new \stdClass();
        }
        try {
            $reader=new self($db,$club,$actor);
            $reader->repeatable=true;
            return $reader;
        } catch (\Throwable $error) {
            if (isset(self::$pages[$db])) unset(self::$pages[$db]);
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    public function finish():void
    {
        if (self::snapshot($this->db)!==$this->page) throw new \LogicException('Lesetransaktion gewechselt.');
        if (isset(self::$pages[$this->db])) unset(self::$pages[$this->db]);
        $this->db->rollBack();
    }

    public function __construct(private PDO $db,private string $club,?string $actor=null)
    {
        $this->page=self::snapshot($db)??throw new \LogicException('Eine Lesetransaktion ist erforderlich.');
        $this->actor=$actor??ProductionSite::publicActor($club);
        parent::__construct($db,$this->actor);
    }

    public function user():array
    {
        if(self::snapshot($this->db)!==$this->page)throw new \DomainException('Seitenaufruf beendet.');
        if($this->reader!==null)return $this->reader;
        $reader=Db::run($this->db,"SELECT u.id,u.club_id,u.name,u.active FROM native_users u
            JOIN native_grants g ON g.actor_id=u.id AND g.module='website' AND g.capability='read'
            WHERE u.id=? AND u.club_id=? AND u.active=1 FOR SHARE",
            [$this->actor,ManagerBridge::clubKey($this->club)])->fetch(\PDO::FETCH_ASSOC);
        if(!$reader||!hash_equals($this->actor,$reader['id'])||!hash_equals(ManagerBridge::clubKey($this->club),$reader['club_id']))
            throw new \DomainException('Öffentlicher Vereinszugang nicht verfügbar.');
        return $this->reader=$reader;
    }

    public function require(string $module,string $capability):array
    {
        if($module==='website'&&$capability==='read')return $this->user();
        return parent::require($module,$capability);
    }
}
