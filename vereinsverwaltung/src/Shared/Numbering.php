<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
/** Called only by authorized services inside their existing MySQL transaction. */
final class Numbering
{
    public static function format(array $rule,int $n,string $date):string
    {
        return $rule['prefix'].match($rule['date']){'year'=>substr($date,0,4).'-','month'=>str_replace('-','',substr($date,0,7)).'-',default=>''}.str_pad((string)$n,$rule['width'],'0',STR_PAD_LEFT).$rule['suffix'];
    }
    /**
     * All receipt producers share one transactional sequence per club, including
     * dues, invoice imports and manual entries. Display numbers remain separate.
     * @return array{int,?string} Internal number, or the winning entry on replay.
     */
    public static function reserveEntry(PDO $db,string $club,string $key):array
    {
        if(!$db->inTransaction())throw new DomainException('Belegnummer benötigt eine laufende Buchung.');
        // Concurrent first writers converge on the same unique row. The lock
        // belongs to the caller's transaction and rolls back with the receipt.
        $db->prepare("INSERT INTO number_counters(club_id,kind,next_number) VALUES(?,'entry',1)
            ON DUPLICATE KEY UPDATE next_number=next_number")->execute([$club]);
        // A request with the same key may have committed while we waited.
        // An import may have added a higher number. Inspect just the last index
        // key without taking a lock on an unrelated receipt being edited.
        $q=$db->prepare("SELECT n.next_number,e.id,
                (SELECT f.number FROM finance_entries f WHERE f.club_id=n.club_id
                 ORDER BY f.number DESC LIMIT 1) AS latest
            FROM number_counters n
            LEFT JOIN finance_entries e ON e.club_id=n.club_id AND e.request_key=?
            WHERE n.club_id=? AND n.kind='entry' FOR SHARE");
        $q->execute([$key,$club]);
        [$number,$existing,$latest]=$q->fetch(PDO::FETCH_NUM);
        if($existing!==null)return [0,$existing];
        $number=(int)$number;
        if($number===1){
            // Lazy initialization on existing installations. A current, indexed
            // read also works inside an older repeatable-read transaction.
            $q=$db->prepare('SELECT number FROM finance_entries WHERE club_id=? ORDER BY number DESC LIMIT 1 FOR SHARE NOWAIT');
            $q->execute([$club]);
            $number=(int)$q->fetchColumn()+1;
        }
        $number=max($number,(int)$latest+1);
        if($number<1||$number>=2147483647)throw new DomainException('Interner Belegnummernkreis ausgeschöpft.');
        $db->prepare("UPDATE number_counters SET next_number=? WHERE club_id=? AND kind='entry'")->execute([$number+1,$club]);
        return [$number,null];
    }

    public static function allocate(PDO $db,string $club,string $kind,string $date,string $object,int $fallback=0):string
    {
        if(!$db->inTransaction()||!in_array($kind,['invoice','expense','member'],true))throw new DomainException('Nummernvergabe benötigt einen eigenen laufenden Fachvorgang.');
        try{
            $q=$db->prepare("SELECT c.id,s.payload FROM clubs c LEFT JOIN club_settings s
                ON s.club_id=c.id AND s.section='numbers' WHERE c.id=? FOR SHARE NOWAIT");
            $q->execute([$club]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new DomainException('Eigenen aktiven Verein auswählen.',403);
        }catch(\PDOException $failure){
            if(in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))
                throw new DomainException('Nummernkreis wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);
            throw $failure;
        }
        $payload=$row['payload'];
        $namespace=$kind==='member'?'member':'receipt';
        if(!$payload&&$fallback>0)$value=sprintf('KH-%05d',$fallback);
        else{
            $rules=$payload?json_decode($payload,true,512,JSON_THROW_ON_ERROR):SettingsSchema::defaults('numbers');
            $db->prepare('INSERT INTO number_counters(club_id,kind,next_number)VALUES(?,?,?)ON DUPLICATE KEY UPDATE next_number=next_number')->execute([$club,$kind,(int)$rules[$kind]['next']]);
            $q=$db->prepare('SELECT next_number FROM number_counters WHERE club_id=? AND kind=? FOR UPDATE NOWAIT');$q->execute([$club,$kind]);$n=max((int)($q->fetchColumn()?:1),(int)$rules[$kind]['next']);if($n>999999999)throw new DomainException('Nummernkreis ausgeschöpft.');
            $value=self::format($rules[$kind],$n,$date);
            $db->prepare('INSERT INTO number_counters VALUES(?,?,?) ON DUPLICATE KEY UPDATE next_number=VALUES(next_number)')->execute([$club,$kind,$n+1]);
        }
        $q=$db->prepare('SELECT 1 FROM assigned_numbers WHERE club_id=? AND namespace=? AND value=? FOR SHARE NOWAIT');$q->execute([$club,$namespace,$value]);$exists=$q->fetchColumn();
        if($namespace==='member'){$q=$db->prepare('SELECT 1 FROM memberships WHERE club_id=? AND member_number=? FOR SHARE NOWAIT');$q->execute([$club,$value]);$exists=$exists||$q->fetchColumn();}
        if($exists)throw new DomainException('Nummer '.$value.' ist bereits vergeben. Bitte den nächsten Wert im Nummernkreis erhöhen.');
        $db->prepare('INSERT INTO assigned_numbers VALUES(?,?,?,?)')->execute([$club,$namespace,$value,$object]);return $value;
    }
}
