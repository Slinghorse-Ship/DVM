<?php declare(strict_types=1);
namespace Kulturhus\Verein\Infrastructure\Database;

use PDO;

/** Composed services commit together; an inner failure rolls back its own writes. */
final class Transactions
{
    private static ?\WeakMap $readers = null;

    public static function reading(PDO $db): bool
    {
        return isset(self::$readers[$db])
            || ($db instanceof \Kulturhus\Verein\MySqlDatabaseConnection && $db->pageRead() !== null);
    }

    public static function run(PDO $db, callable $operation): mixed
    {
        return self::execute($db, $operation, null);
    }

    /** Only for independent preferences with explicit row locks. Never bypass an outer transaction. */
    public static function preference(PDO $db, callable $operation): mixed
    {
        return self::execute($db, $operation, 'START TRANSACTION');
    }

    /**
     * A standalone manager read must not queue behind the database-wide writer.
     * MySQL enforces read-only access. Nested calls keep the caller's transaction
     * and savepoint semantics, including reads of its uncommitted changes.
     */
    public static function read(PDO $db, callable $operation): mixed
    {
        if ($db->inTransaction() || !$db instanceof \Kulturhus\Verein\MySqlDatabaseConnection) {
            return self::execute($db, $operation, null);
        }
        self::$readers ??= new \WeakMap();
        self::$readers[$db] = true;
        try {
            return self::execute($db, $operation, 'START TRANSACTION READ ONLY');
        } finally {
            unset(self::$readers[$db]);
        }
    }

    /**
     * Only for InnoDB operations that lock an existing owner before reading or
     * inserting dependent rows. READ COMMITTED avoids locking unrelated gaps
     * on first insert. Never change the isolation or lifetime of an outer unit.
     */
    public static function rowLocked(PDO $db, callable $operation): mixed
    {
        if (!$db->inTransaction()) {
            $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        return self::execute($db, $operation, 'START TRANSACTION');
    }

    private static function execute(PDO $db, callable $operation, ?string $managerStart): mixed
    {
        if ($db->inTransaction()) {
            $savepoint = "kulturhus_" . bin2hex(random_bytes(8));
            $db->exec("SAVEPOINT " . $savepoint);
            try {
                $result = $operation();
                $db->exec("RELEASE SAVEPOINT " . $savepoint);
                return $result;
            } catch (\Throwable $error) {
                try {
                    // mysqlnd can still report the pre-error status after InnoDB
                    // discarded the entire transaction. Refresh it without touching
                    // tables. A statement timeout can leave the owner active.
                    if ($db->inTransaction() && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                        $db->exec('DO 0');
                    }
                    if ($db->inTransaction()) {
                        $db->exec("ROLLBACK TO SAVEPOINT " . $savepoint);
                        $db->exec("RELEASE SAVEPOINT " . $savepoint);
                    } elseif ($db instanceof \Kulturhus\Verein\MySqlDatabaseConnection) {
                        $db->releaseAfterServerRollback();
                    }
                } catch (\Throwable) {
                    // An unusable savepoint cannot safely isolate the inner writes.
                    // Abort the owner too and retain the original operation failure.
                    try {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                    } finally {
                        throw $error;
                    }
                }
                throw $error;
            }
        }
        if ($managerStart !== null && $db instanceof \Kulturhus\Verein\MySqlDatabaseConnection) {
            $db->exec($managerStart);
        } else {
            $db->beginTransaction();
        }
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }
}
