<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\Finance;

/** An expected balance is only a proposal. A human must count and explicitly attest to it. */
final class DayClose
{
    public function __construct(private Desk $desk){}

    public function pending(array $cfg):array
    {
        return Db::run($this->desk->db,"SELECT DISTINCT i.day FROM pos_imports i
            WHERE i.club_id=? AND i.merchant=? AND i.kind='sales' AND i.day>=? AND i.day<?
            AND JSON_UNQUOTE(JSON_EXTRACT(i.summary,'$.channel'))='POS'
            AND NOT EXISTS (SELECT 1 FROM pos_statement s WHERE s.club_id=i.club_id
                AND s.merchant=i.merchant AND s.day=i.day AND s.scope='sales')
            ORDER BY i.day LIMIT 31",[$this->desk->club,$cfg['merchant'],$cfg['since_day'],Finance::today()])->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function complete(array $cfg,string $day):bool
    {
        $midnight=(new \DateTimeImmutable($day,new \DateTimeZone('Europe/Berlin')))->modify('+1 day')->getTimestamp();
        $sync=Db::run($this->desk->db,"SELECT cursor_json FROM pos_sync WHERE club_id=? AND merchant=?
            AND kind IN ('sales','transactions') AND synced_at IS NOT NULL AND last_error=''",
            [$this->desk->club,$cfg['merchant']])->fetchAll(\PDO::FETCH_COLUMN);
        foreach($sync as$json)if((json_decode($json,true,32,JSON_THROW_ON_ERROR)['last']??0)<$midnight)return false;
        return count($sync)===2;
    }

    public function prepare(array $cfg,string $day,array $review,bool $lock=false):array
    {
        $d=$this->desk;
        $block=static fn(string $message)=>['blocked'=>$message];
        if($cfg['mode']!=='sumup'||$day>=Finance::today()||!$review['proof']||$day<$cfg['since_day'])
            return $block('Einen abgeschlossenen Verkaufstag wählen.');
        if(!$this->complete($cfg,$day))return $block('Verkäufe und Zahlungen nach Tagesende vollständig abrufen.');
        if($review['issues']||$review['other']||$review['refunds']||$review['gross']<=0||$review['cash']<0||
            $review['card']<0||$review['cash']+$review['card']!==$review['gross']||array_sum($review['credits'])!==$review['card'])
            return $block('Zahlungsarten, Trinkgeld oder Rückgaben einzeln prüfen.');
        if($review['unassigned'])return $block('Artikel und Steuern einmal zuordnen oder den Tag manuell prüfen.');
        $reports=Db::run($d->db,'SELECT id,fingerprint,summary FROM pos_reports WHERE club_id=? AND merchant=? AND day=?',
            [$d->club,$cfg['merchant'],$day])->fetchAll();
        $proof=null;
        foreach($reports as$row){
            $meta=json_decode($row['summary'],true,16,JSON_THROW_ON_ERROR);
            if($meta['ext']==='tar'||($meta['kind']??'z')==='payout')continue;
            if($meta['cash']===null)return $block('Das Original ist nicht eindeutig lesbar. Bitte die Werte manuell prüfen.');
            if($meta['cash']!==$review['cash']||$meta['total']!==$review['gross'])
                return $block('Z-Bericht und Verkaufsdaten weichen ab. Kassen und Zeitraum prüfen.');
            if($proof)return $block('Mehrere Originale vorhanden. Bitte das richtige auswählen.');
            $proof=['id'=>$row['id'],'hash'=>$row['fingerprint'],'numbers'=>$meta['numbers']];
        }
        if(!$proof)return $block('Der Z-Bericht fehlt noch. Original aus dem SumUp Download-Center übernehmen.');
        if(($this->pending($cfg)[0]??null)!==$day)return $block('Zuerst den ältesten offenen Verkaufstag abschließen.');
        $account=Db::run($d->db,"SELECT name,opening_cents,opened_on FROM finance_accounts
            WHERE club_id=? AND id=? AND kind='cash'".($lock?' FOR UPDATE':''),
            [$d->club,$cfg['cash_account']])->fetch();
        if(!$account||$account['opened_on']>$day)return $block('Datum und Handkasse prüfen.');
        $cash=Db::run($d->db,"SELECT COALESCE(SUM(IF(booked_on<?,cents,0)),0) carry,
            COALESCE(SUM(IF(booked_on=? AND cents>0,cents,0)),0) incoming,
            COALESCE(SUM(IF(booked_on=? AND cents<0,-cents,0)),0) outgoing
            FROM finance_transactions WHERE club_id=? AND account_id=? AND booked_on<=?".($lock?' FOR SHARE':''),
            [$day,$day,$day,$d->club,$cfg['cash_account'],$day])->fetch();
        if($cash['incoming'])return $block('Bereits gebuchte Bareingänge dieses Tages auf Doppelbuchungen prüfen.');
        $opening=(int)$account['opening_cents']+(int)$cash['carry'];
        $outgoing=(int)$cash['outgoing'];
        $expected=$opening+$review['cash']-$outgoing;
        if($expected<0||$opening<0)return $block('Kassenbestand prüfen.');
        $zone=new \DateTimeZone('Europe/Berlin');
        $local=new \DateTimeImmutable($day,$zone);
        $events=[];
        $rows=Db::run($d->db,'SELECT id,title,starts_at FROM event_voucher_events
            WHERE club_id=? AND starts_at>=? AND starts_at<? ORDER BY starts_at,id',
            [$d->club,$local->modify('-1 day')->format('Y-m-d'),$local->modify('+2 days')->format('Y-m-d')]);
        foreach($rows as$row){
            if((new \DateTimeImmutable($row['starts_at'],$zone))->setTimezone($zone)->format('Y-m-d')===$day)$events[]=$row;
        }
        if(count($events)>1)return $block('Mehrere Veranstaltungen am selben Tag. Zuordnung auswählen.');
        $event=$events[0]??['id'=>'','title'=>'Ohne einzelne Veranstaltung'];
        return compact('day','proof','opening','outgoing','expected','event')+['account'=>$account['name'],
            'sales'=>Review::hash($review),'version'=>(int)$cfg['version']];
    }

    public function confirmed(array $cfg,string $day,array $review,string $digest):array
    {
        $p=$this->prepare($cfg,$day,$review,true);
        if(isset($p['blocked'])||!hash_equals(Review::hash($p),$digest))
            throw new \DomainException('Der Tagesabschluss hat sich geändert. Bitte neu prüfen und nachzählen.');
        return ['report'=>$p['proof']['id'],'snapshot'=>$p['sales'],'event'=>$p['event']['id'],
            'opening'=>Finance::decimal($p['opening']),'deposit'=>'0','withdrawal'=>Finance::decimal($p['outgoing']),
            'expenses'=>'0','counted'=>Finance::decimal($p['expected'])];
    }
}
