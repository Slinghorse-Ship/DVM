<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Native\Web\PublicRoutes;
use Kulturhus\Verein\MySqlDatabaseConnection;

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

    public function __construct(private MySqlDatabaseConnection $db,private string $club)
    {
        $this->page=$db->pageRead()??throw new \LogicException('Eine Lesetransaktion ist erforderlich.');
        parent::__construct($db,ProductionSite::publicActor($club));
    }

    public function user():array
    {
        if($this->db->pageRead()!==$this->page)throw new \DomainException('Seitenaufruf beendet.');
        if($this->reader!==null)return $this->reader;
        $reader=Db::run($this->db,"SELECT u.id,u.club_id,u.name,u.active FROM native_users u
            JOIN native_grants g ON g.actor_id=u.id AND g.module='website' AND g.capability='read'
            WHERE u.id=? AND u.club_id=? AND u.active=1 FOR SHARE",
            [ProductionSite::publicActor($this->club),ManagerBridge::clubKey($this->club)])->fetch(\PDO::FETCH_ASSOC);
        if(!$reader||!hash_equals(ProductionSite::publicActor($this->club),$reader['id'])||!hash_equals(ManagerBridge::clubKey($this->club),$reader['club_id']))
            throw new \DomainException('Öffentlicher Vereinszugang nicht verfügbar.');
        return $this->reader=$reader;
    }

    public function require(string $module,string $capability):array
    {
        if($module==='website'&&$capability==='read')return $this->user();
        return parent::require($module,$capability);
    }
}
