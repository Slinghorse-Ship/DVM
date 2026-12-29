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
        $namespace=$kind==='member'?'member':'receipt';
        $standard=$fallback>0?sprintf('KH-%05d',$fallback):null;
        $exists=null;
        if($namespace==='receipt'&&$standard!==null)
            [$payload,$exists]=self::receiptRules($db,$club,$standard);
        else $payload=self::lockedRules($db,$club);
        if(!$payload&&$standard!==null)$value=$standard;
        else{
            $rules=$payload?json_decode($payload,true,512,JSON_THROW_ON_ERROR):SettingsSchema::defaults('numbers');
            $db->prepare('INSERT INTO number_counters(club_id,kind,next_number)VALUES(?,?,?)ON DUPLICATE KEY UPDATE next_number=next_number')->execute([$club,$kind,(int)$rules[$kind]['next']]);
            $q=$db->prepare('SELECT next_number FROM number_counters WHERE club_id=? AND kind=? FOR UPDATE NOWAIT');$q->execute([$club,$kind]);$n=max((int)($q->fetchColumn()?:1),(int)$rules[$kind]['next']);if($n>999999999)throw new DomainException('Nummernkreis ausgeschöpft.');
            $value=self::format($rules[$kind],$n,$date);
            $db->prepare('INSERT INTO number_counters VALUES(?,?,?) ON DUPLICATE KEY UPDATE next_number=VALUES(next_number)')->execute([$club,$kind,$n+1]);
        }
        if($exists===null){
            $q=$db->prepare('SELECT 1 FROM assigned_numbers WHERE club_id=? AND namespace=? AND value=? FOR SHARE NOWAIT');$q->execute([$club,$namespace,$value]);$exists=$q->fetchColumn();
        }
        if($namespace==='member'){$q=$db->prepare('SELECT 1 FROM memberships WHERE club_id=? AND member_number=? FOR SHARE NOWAIT');$q->execute([$club,$value]);$exists=$exists||$q->fetchColumn();}
        if($exists)throw new DomainException('Nummer '.$value.' ist bereits vergeben. Bitte den nächsten Wert im Nummernkreis erhöhen.');
        $db->prepare('INSERT INTO assigned_numbers VALUES(?,?,?,?)')->execute([$club,$namespace,$value,$object]);return $value;
    }

    /** Read the current rules for each receipt. Only the standard number is
     * known before custom formatting. Its probe needs its own locking clause.
     * @return array{?string,?bool} Null occupancy requires the ordinary check. */
    private static function receiptRules(PDO $db,string $club,string $standard):array
    {
        try{
            // Gate the lookup key itself: MySQL can pre-evaluate a scalar in a CASE branch.
            $q=$db->prepare("SELECT s.payload,
                    (SELECT 1 FROM assigned_numbers a
                     WHERE a.club_id=c.id AND a.namespace='receipt'
                        AND a.value=IF(s.payload IS NULL,?,NULL) FOR SHARE NOWAIT) AS occupied
                FROM clubs c LEFT JOIN club_settings s ON s.club_id=c.id AND s.section='numbers'
                WHERE c.id=? FOR SHARE NOWAIT");
            $q->execute([$standard,$club]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new DomainException('Eigenen aktiven Verein auswählen.',403);
        }catch(\PDOException $failure){
            // Distinguish busy settings (503) from a busy reservation (abort).
            // Never proceed with allocation after a failed locking read.
            if(in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))self::lockedRules($db,$club);
            throw $failure;
        }
        return [$row['payload'],$row['payload']===null?(bool)$row['occupied']:null];
    }

    private static function lockedRules(PDO $db,string $club):?string
    {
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
        return $row['payload'];
    }

    /** Read only. The final review locks the rule and any existing counter.
     * Creating the counter and reserving numbers is deferred until acceptance. */
    public static function memberSequence(PDO $db,string $club,bool $locked):array
    {
        $q=$db->prepare("SELECT s.payload,n.next_number FROM clubs c
            LEFT JOIN club_settings s ON s.club_id=c.id AND s.section='numbers'
            LEFT JOIN number_counters n ON n.club_id=c.id AND n.kind='member'
            WHERE c.id=?".($locked?' FOR SHARE NOWAIT':''));
        $q->execute([$club]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new DomainException('Eigenen aktiven Verein auswählen.',403);
        $rule=self::memberRule($row['payload']);
        return [$rule,max((int)($row['next_number']?:1),(int)$rule['next'])];
    }

    private static function memberRule(?string $payload):array
    {
        return ($payload?json_decode($payload,true,512,JSON_THROW_ON_ERROR):SettingsSchema::defaults('numbers'))['member'];
    }

    /** In workbook order. Only generated numbers consume the member counter.
     * The caller inserts the memberships in the same transaction. Both unique
     * keys remain authoritative if a concurrent writer claims a number. */
    public static function allocateMembers(PDO $db,string $club,array $startsByMembership):array
    {
        if(!$db->inTransaction())throw new \LogicException('A member import needs a transaction.');
        if(!$startsByMembership)return [];
        $rule=self::memberRule(self::lockedRules($db,$club));
        $first=(int)$rule['next'];
        $db->prepare("INSERT INTO number_counters(club_id,kind,next_number) VALUES(?,'member',?)
            ON DUPLICATE KEY UPDATE next_number=next_number")->execute([$club,$first]);
        $q=$db->prepare("SELECT next_number FROM number_counters WHERE club_id=? AND kind='member' FOR UPDATE NOWAIT");
        $q->execute([$club]);
        $n=max((int)($q->fetchColumn()?:1),$first);
        $numbers=[];$reservations=[];
        foreach($startsByMembership as$id=>$start){
            if($n>999999999)throw new DomainException('Nummernkreis ausgeschöpft.');
            $value=self::format($rule,$n++,$start);
            $numbers[$id]=$value;
            $reservations[]=[$club,'member',$value,$id];
        }
        $marks=implode(',',array_fill(0,count($numbers),'?'));
        $q=$db->prepare("SELECT member_number FROM memberships WHERE club_id=? AND member_number IN ($marks) LIMIT 1 FOR SHARE NOWAIT");
        $q->execute([$club,...array_values($numbers)]);
        $taken=$q->fetchColumn();
        if($taken!==false)throw new DomainException('Nummer '.$taken.' ist bereits vergeben. Bitte den nächsten Wert im Nummernkreis erhöhen.');
        try{
            \Kulturhus\Verein\Infrastructure\Database\PreparedQueries::insertRows($db,
                'INSERT INTO assigned_numbers(club_id,namespace,value,object_id)',$reservations);
        }catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)!==1062)throw $e;
            throw new DomainException('Eine Mitgliedsnummer ist bereits reserviert. Bitte den nächsten Wert im Nummernkreis prüfen.',409,$e);
        }
        $db->prepare("UPDATE number_counters SET next_number=? WHERE club_id=? AND kind='member'")->execute([$n,$club]);
        return $numbers;
    }
}
