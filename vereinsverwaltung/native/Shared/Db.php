<?php declare(strict_types=1);
namespace Kulturhus\Native\Shared;
use PDO;
use Kulturhus\Verein\Infrastructure\Database\Transactions;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
require_once dirname(__DIR__, 2) .
    "/src/Infrastructure/Database/Transactions.php";
require_once dirname(__DIR__, 2) . "/src/Infrastructure/Database/PreparedQueries.php";
final class Db
{
    public static function run(
        PDO $db,
        string $sql,
        array $parameters = [],
    ): \PDOStatement {
        return PreparedQueries::run($db, $sql, $parameters);
    }
    /**
     * MySQL named locks span the server. Keep each existing club/resource key
     * within its database, including on shared hosts. Compute the name on the
     * same connection in the same round trip. A missing database fails closed.
     */
    private const LOCK_KEY = "SHA2(CONCAT(DATABASE(),CHAR(0),?),256)";

    public static function acquireLock(PDO $db, string $key, int $timeout = 0): bool
    {
        if ($timeout < 0) throw new \InvalidArgumentException('Ungültige Wartezeit.');
        $sql = 'SELECT GET_LOCK(' . self::LOCK_KEY . ',' . $timeout . ')';
        return (int)self::run($db, $sql, [$key])->fetchColumn() === 1;
    }

    public static function releaseLock(PDO $db, string $key): void
    {
        self::run($db, 'SELECT RELEASE_LOCK(' . self::LOCK_KEY . ')', [$key])->fetchColumn();
    }

    /** A row may contain a PDF. Stream one body at a time even for
     * locking reads. No other query may run on this connection before the cursor closes. */
    public static function stream(PDO $db,string $sql,array $args):\Generator
    {
        $buffered=$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        try {
            $stmt=self::run($db,$sql,$args);
            try {
                while ($row=$stmt->fetch(PDO::FETCH_ASSOC)) yield $row;
            } finally {
                $stmt->closeCursor();
            }
        } finally {
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);
        }
    }

    public static function read(PDO $db, callable $operation): mixed
    {
        return Transactions::read($db, $operation);
    }

    public static function rowLocked(PDO $db, callable $operation): mixed
    {
        return Transactions::rowLocked($db, $operation);
    }

    public static function atomic(PDO $db, callable $operation): mixed
    {
        return Transactions::run($db, $operation);
    }
}
