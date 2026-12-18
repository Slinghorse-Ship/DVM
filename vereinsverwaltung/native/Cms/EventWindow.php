<?php declare(strict_types=1);
namespace Kulturhus\Native\Cms;

use DateTimeImmutable;
use DateTimeZone;

final class EventWindow
{
    public static function allDay(array $page):bool
    {
        return !empty($page['event_all_day']) || preg_match('/^\d{4}-\d\d-\d\d$/D',$page['event_start']??'')===1;
    }

    /** Exclusive end, in UTC. Date-only values are Berlin calendar days. */
    public static function until(array $page,DateTimeImmutable $start,?DateTimeImmutable $end):DateTimeImmutable
    {
        if (!$end || $end<=$start) {
            if (self::allDay($page)) {
                $end=$start->setTimezone(new DateTimeZone('Europe/Berlin'))->modify('tomorrow midnight');
            } else {
                $hours=preg_match('/\bopen[\s\p{Pd}]+air\b/iu',$page['title']??'')===1?4:2;
                $end=$start->setTimestamp($start->getTimestamp()+3600*$hours);
            }
        }
        return $end->setTimezone(new DateTimeZone('UTC'));
    }
}
