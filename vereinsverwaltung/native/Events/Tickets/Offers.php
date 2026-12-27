<?php declare(strict_types=1);
namespace Kulturhus\Native\Events\Tickets;
use PDO;
use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Native\Cms\{Pages,Events,EventDetails};
use Kulturhus\Native\Communication\Content;
use Kulturhus\Native\Events\Workflow;

final class Offers
{
    public const TAX_MODES=[
        'review'=>'Noch unklar – vor der Buchung prüfen',
        'small'=>'Kleinunternehmer (§ 19 UStG)',
        'exempt'=>'Steuerbefreite Leistung',
        '7'=>'7 % Umsatzsteuer',
        '19'=>'19 % Umsatzsteuer',
    ];
    public static function taxMode(mixed $value):string
    {
        if(!is_string($value)||!isset(self::TAX_MODES[$value]))throw new \DomainException('Umsatzsteuer prüfen.');
        return $value;
    }
    public const SPHERES=['ideell'=>'Ideeller Bereich','vermoegen'=>'Vermögensverwaltung','zweck'=>'Zweckbetrieb','wirtschaftlich'=>'Wirtschaftlicher Geschäftsbetrieb'];
    public function __construct(private PDO $db,private Access $access){}
    public function get(string $page):?array
    {
        Content::id($page);$club=$this->access->require('website','read')['club_id'];
        $row=Db::run($this->db,'SELECT * FROM native_ticket_offers WHERE club_id=? AND page_id=?',[$club,$page])->fetch();
        return $row?self::project($this->db,$row):null;
    }
    public function save(string $page,array $input,int $version):array
    {
        Content::id($page);$club=$this->access->require('website','manage')['club_id'];
        if(!is_int($input['capacity']??null)||$input['capacity']<1||$input['capacity']>100000||!is_int($input['price_cents']??null)||$input['price_cents']<0||$input['price_cents']>10000000||!is_bool($input['active']??null)||$version<0||$version>=2147483647)throw new \DomainException('Ticketkontingent, Centpreis und Verkaufswahl prüfen.');
        if(isset($input['accounting_sphere'])&&(!is_string($input['accounting_sphere'])||!isset(self::SPHERES[$input['accounting_sphere']])))throw new \DomainException('Fachliche Zuordnung des Eintritts prüfen.');
        return Db::atomic($this->db,function()use($page,$input,$version,$club):array{
            $actor=$this->access->require('website','manage');if($actor['club_id']!==$club)throw new \DomainException('Vereinszuordnung geändert.');
            Db::run($this->db,'SELECT generation FROM khcms_state WHERE club_id=? FOR UPDATE',[$club])->fetchColumn();
            $row=Db::run($this->db,'SELECT * FROM native_ticket_offers WHERE club_id=? AND page_id=? FOR UPDATE',[$club,$page])->fetch();
            $event=(new Pages($this->db,$this->access))->get($page);
            if(!EventDetails::isEvent($event)||$event['archived']||($event['trashed_at']??null)!==null)throw new \DomainException('Aktuelle eigene Veranstaltung auswählen.');
            if(($row?(int)$row['version']:0)!==$version)throw new \DomainException('Ticketangebot inzwischen geändert. Bitte neu laden.');
            $stats=self::stats($this->db,$club,$page);
            $door=$input['door_capacity']??(int)($row['door_capacity']??0);
            if(!is_int($door)||$door<0||$door>$input['capacity'])throw new \DomainException('Plätze für die externe Abendkasse prüfen.');
            if($input['capacity']-$door<$stats['allocated'])throw new \DomainException('Kontingent darf bestätigte oder laufende Bestellungen nicht unterschreiten.');
            if($input['active']){
                $workflow=Workflow::forClub($this->db,$club);
                if($workflow['tickets']!=='native'||($input['price_cents']>0&&!in_array($workflow['payment'],['sumup','stripe'],true)))throw new \DomainException('Eigenes Ticketsystem und passenden Zahlungsanbieter zuerst auswählen.');
            }
            Db::run($this->db,'INSERT INTO native_ticket_offers(club_id,page_id,version,capacity,door_capacity,price_cents,accounting_sphere,tax_mode,active,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE version=VALUES(version),capacity=VALUES(capacity),door_capacity=VALUES(door_capacity),price_cents=VALUES(price_cents),accounting_sphere=VALUES(accounting_sphere),tax_mode=VALUES(tax_mode),active=VALUES(active),updated_by=VALUES(updated_by),updated_at=VALUES(updated_at)',[$club,$page,$version+1,$input['capacity'],$door,$input['price_cents'],$input['accounting_sphere']??$row['accounting_sphere']??'zweck',self::taxMode($input['tax_mode']??$row['tax_mode']??'review'),(int)$input['active'],$actor['id']]);
            Db::run($this->db,'UPDATE khcms_state SET generation=generation+1 WHERE club_id=?',[$club]);
            return $this->get($page);
        });
    }
    public static function stats(PDO $db,string $club,string $page):array
    {
        // Use a current locking read even if the cash desk opened an earlier snapshot.
        $row=Db::run($db,"SELECT
            SUM(CASE WHEN status='reserved' AND checkout_id IS NULL AND operation_token IS NULL AND expires_at<? THEN 0
                     WHEN status IN ('reserved','creating_checkout','awaiting_payment','payment_uncertain') THEN quantity ELSE 0 END) AS held,
            SUM(CASE WHEN status IN ('paid','payment_review','refund_pending') THEN quantity ELSE 0 END) AS sold
            FROM native_ticket_orders WHERE club_id=? AND page_id=?".($db->inTransaction()?' FOR SHARE':''),[time(),$club,$page])->fetch();
        $held=(int)$row['held'];$sold=(int)$row['sold'];
        return ['held'=>$held,'sold'=>$sold,'allocated'=>$held+$sold];
    }
    private static function project(PDO $db,array $row):array
    {
        $stats=self::stats($db,$row['club_id'],$row['page_id']);
        return ['page_id'=>$row['page_id'],'version'=>(int)$row['version'],'capacity'=>(int)$row['capacity'],'price_cents'=>(int)$row['price_cents'],'accounting_sphere'=>$row['accounting_sphere'],'tax_mode'=>$row['tax_mode'],'active'=>(bool)$row['active'],...$stats,'door_capacity'=>(int)$row['door_capacity'],'remaining'=>max(0,(int)$row['capacity']-(int)$row['door_capacity']-$stats['allocated'])];
    }
    public static function publicOffer(PDO $db,string $club,string $page):?array
    {
        Content::id($page);$workflow=Workflow::forClub($db,$club,$db->inTransaction());
        if($workflow['tickets']!=='native')return null;
        $event=(new Events($db,$club))->publicId($page,$db->inTransaction());
        if(!$event||!in_array($event['event_status'],['scheduled','started','postponed'],true))return null;
        $start=EventDetails::start($event);if(!$start)return null;$end=EventDetails::end($event);
        $saleUntil=$end??$start->setTimezone(new \DateTimeZone($event['event_timezone']??'Europe/Berlin'))->modify('tomorrow')->setTime(0,0);
        if($saleUntil<=new \DateTimeImmutable('now',new \DateTimeZone('UTC')))return null;
        $row=Db::run($db,'SELECT * FROM native_ticket_offers WHERE club_id=? AND page_id=? AND active=1'.($db->inTransaction()?' FOR SHARE':''),[$club,$page])->fetch();
        if(!$row)return null;
        $offer=self::project($db,$row);
        return $offer+['event'=>$event,'payment_provider'=>$offer['price_cents']===0?'free':$workflow['payment']];
    }
}
