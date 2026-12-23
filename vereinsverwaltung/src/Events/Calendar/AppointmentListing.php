<?php declare(strict_types=1);
namespace Kulturhus\Verein\Events\Calendar;

use PDO;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
use Kulturhus\Verein\Pagination;

/** Bounded original calendar reads; Registry supplies the current authenticated calendar actor. */
final class AppointmentListing
{
    /** Count the matching sources separately so the full union never needs
     * to be sorted for a first page. Standalone feeds use the PHP adapter. */
    public static function choices(PDO $db,array $actor,\DateTimeImmutable $day,bool $archive,
        string $search,int $page,?\Kulturhus\Verein\WebsiteCalendar $calendar):?array
    {
        $public=$calendar?->choiceSource($db,$actor['club_id'],$day,$archive);
        if($calendar!==null&&$public===null)return null;
        $cutoff=$day->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $internal=[
            'columns'=>'e.id,e.title,e.starts_at,e.ends_at,NULL AS cancelled',
            'title'=>'e.title','time'=>'e.starts_at','id'=>'e.id',
            'source'=>' FROM appointments e WHERE e.club_id=? AND e.starts_at '.($archive?'<':'>=').' ?'
                ." AND (?='members' OR EXISTS(SELECT 1 FROM appointment_attendees t
                    WHERE t.club_id=e.club_id AND t.appointment_id=e.id AND t.contact_id=?))",
            'args'=>[$actor['club_id'],$cutoff,$actor['role'],$actor['contact_id']],
        ];
        $sources=$public===null?[$internal]:[$internal,$public];
        $counts=[];$args=[];
        foreach($sources as $index=>$source){
            array_push($args,...$source['args']);
            if($search!==''){
                // Keep literal '%' and '_' and distinguish accents despite the default collation.
                $sources[$index]['source'].=' AND INSTR(BINARY LOWER('.$source['title'].'),BINARY LOWER(?))>0';
                $args[]=$search;
            }
            // Without a title filter this count needs only the club/date index
            // and its primary key suffix. Avoid scanning every long event body.
            $hint=$index===0&&$search===''?'/*+ INDEX(e appointments_start) */ ':'';
            $counts[]='(SELECT '.$hint.'COUNT(*)'.$sources[$index]['source'].')';
        }
        if($page===1)$rows=self::choiceRows($db,$sources,$args,$archive,0,7);
        $total=$page===1&&count($rows)<7?count($rows):(int)PreparedQueries::run($db,'SELECT '.implode('+',$counts),$args)->fetchColumn();
        $window=Pagination::window($total,$page,6);
        if($page>1){
            $size=min(6,$total-$window['offset']);
            $fromEnd=$total-$window['offset']-$size;
            $reverse=$fromEnd<$window['offset'];
            $rows=$size?self::choiceRows($db,$sources,$args,$archive!==$reverse,min($fromEnd,$window['offset']),$size):[];
            if($reverse)$rows=array_reverse($rows);
        }
        $result=[];
        foreach(array_slice($rows,0,6) as $row){
            if(!is_string($row['title']))throw new \DomainException('Veranstaltungsmetadaten prüfen.');
            $item=['id'=>$row['id'],'club_id'=>$actor['club_id'],'title'=>$row['title'],'starts_at'=>$row['starts_at'],'ends_at'=>$row['ends_at']];
            if($row['cancelled']!==null)$item+=['source'=>'website','cancelled'=>(bool)$row['cancelled']];
            $result[]=$item;
        }
        unset($window['offset']);
        return ['rows'=>$result]+$window;
    }

    /** At most offset + size rows per source can contribute to the merged page. */
    private static function choiceRows(PDO $db,array $sources,array $args,bool $descending,int $offset,int $size):array
    {
        $order=$descending?'DESC':'ASC';
        $parts=[];
        foreach($sources as $source){
            $parts[]="(SELECT ".$source['columns'].$source['source']." ORDER BY ".$source['time']." $order,"
                .$source['id']." $order LIMIT ".($offset+$size).")";
        }
        $sql="SELECT * FROM (".implode(' UNION ALL ',$parts).") choices
            ORDER BY starts_at $order,BINARY id $order LIMIT $size OFFSET $offset";
        return PreparedQueries::run($db,$sql,$args)->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function forActor(PDO $db, array $actor, array $query,int $pageSize=20): array
    {
        if(!in_array($pageSize,[6,20],true))throw new \InvalidArgumentException('Kalenderseitengröße prüfen.');
        foreach (["q", "archiv", "seite"] as $key) {
            if (!is_string($query[$key] ?? "") && !is_int($query[$key] ?? "")) {
                throw new \InvalidArgumentException(
                    "Kalenderfilter müssen einzelne Werte sein.",
                );
            }
        }
        $search = trim((string) ($query["q"] ?? ""));
        if (
            preg_match("//u", $search) !== 1 ||
            preg_match('/[\x00-\x1f\x7f]/', $search) ||
            preg_match_all("/./us", $search) > 150
        ) {
            throw new \InvalidArgumentException(
                "Suche auf 150 Zeichen ohne Steuerzeichen begrenzen.",
            );
        }
        $page = (string) ($query["seite"] ?? "");
        if ($page !== "" && (!ctype_digit($page) || strlen($page) > 9)) {
            throw new \InvalidArgumentException("Ungültige Kalenderseite.");
        }
        $archive = (string) ($query["archiv"] ?? "") === "1";
        $today = (new \DateTimeImmutable(
            "today",
            new \DateTimeZone("Europe/Berlin"),
        ))
            ->setTimezone(new \DateTimeZone("UTC"))
            ->format("Y-m-d\TH:i:s\Z");
        $where =
            "e.club_id=? AND e.starts_at " .
            ($archive ? "<" : ">=") .
            " ? AND (?='members' OR EXISTS (SELECT 1 FROM appointment_attendees t WHERE t.club_id=e.club_id AND t.appointment_id=e.id AND t.contact_id=?))";
        $parameters = [
            $actor["club_id"],
            $today,
            $actor["role"],
            $actor["contact_id"],
        ];
        if ($search !== "") {
            $where .=
                " AND LOCATE(?,CONCAT_WS(' ',e.title,e.location,e.description) COLLATE utf8mb4_unicode_ci)>0";
            $parameters[] = $search;
        }
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM appointments e WHERE " . $where,
        );
        $statement->execute($parameters);
        $window = Pagination::window(
            (int) $statement->fetchColumn(),
            max(1, (int) ($page ?: 1)),
            $pageSize,
        );
        $order = $archive ? "DESC" : "ASC";
        $statement = $db->prepare(
            "SELECT e.id,e.club_id,e.title,e.starts_at,e.ends_at,e.location,e.description,e.category,e.version,e.activity_state,e.activity_kind,e.source_reference FROM appointments e WHERE " .
                $where .
                " ORDER BY e.starts_at " .
                $order .
                ",e.id " .
                $order .
                " LIMIT " . $pageSize . " OFFSET " .
                $window["offset"],
        );
        $statement->execute($parameters);
        unset($window["offset"]);
        return ["rows" => $statement->fetchAll()] + $window;
    }
}
