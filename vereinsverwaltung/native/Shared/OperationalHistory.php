<?php declare(strict_types=1);
namespace Kulturhus\Native\Shared;

use PDO;

/** Keep the newest 1,000 eligible entries per club. Only terminal records qualify. */
final class OperationalHistory
{
    public static function workers(PDO $db, string $club): int
    {
        return self::prune($db, $club, 'native_worker_runs', 'started_at', 'finished_at IS NOT NULL', []);
    }

    public static function information(PDO $db, string $club, int $now): int
    {
        return self::prune($db, $club, 'native_system_events', 'created_at',
            'notice=0 AND created_at<?', [$now - 90 * 86400]);
    }

    public static function tasks(PDO $db, string $club, int $now): int
    {
        return self::prune($db, $club, 'native_system_runs', 'finished_at',
            "status IN ('completed','cancelled') AND finished_at<?", [$now - 90 * 86400]);
    }

    private static function prune(PDO $db, string $club, string $table, string $order, string $eligible, array $args): int
    {
        // A locking OFFSET scan would also lock the first thousand rows.
        // Discover candidates without locks, then recheck them by primary key.
        $ids = Db::run($db, "SELECT id FROM $table WHERE club_id=? AND $eligible
            ORDER BY $order DESC,id DESC LIMIT 1000,100", [$club,...$args])->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) return 0;

        // LIMIT forces materialization before DELETE. A busy row can wait for
        // the next cleanup, without delaying unrelated tasks or their claims.
        $marks = implode(',', array_fill(0, count($ids), '?'));
        return Db::run($db, "DELETE r FROM (
                SELECT id FROM $table FORCE INDEX (PRIMARY)
                WHERE club_id=? AND id IN ($marks) AND $eligible
                ORDER BY id LIMIT 100 FOR UPDATE SKIP LOCKED
            ) expired STRAIGHT_JOIN $table r ON r.id=expired.id
            WHERE r.club_id=? AND $eligible", [$club,...$ids,...$args,$club,...$args])->rowCount();
    }
}
