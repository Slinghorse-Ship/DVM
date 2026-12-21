<?php declare(strict_types=1);
namespace Kulturhus\Verein\Infrastructure\Database;

use PDO;

/** Composed services commit together; an inner failure rolls back its own writes. */
final class Transactions
{
    public static function run(PDO $db, callable $operation): mixed
    {
        return self::execute($db, $operation, false);
    }

    /** Only for independent preferences with explicit row locks. Never bypass an outer transaction. */
    public static function preference(PDO $db, callable $operation): mixed
    {
        return self::execute($db, $operation, true);
    }

    private static function execute(PDO $db, callable $operation, bool $preference): mixed
    {
        if ($db->inTransaction()) {
            $savepoint = "kulturhus_" . bin2hex(random_bytes(8));
            $db->exec("SAVEPOINT " . $savepoint);
            try {
                $result = $operation();
                $db->exec("RELEASE SAVEPOINT " . $savepoint);
                return $result;
            } catch (\Throwable $error) {
                if ($db->inTransaction()) {
                    $db->exec("ROLLBACK TO SAVEPOINT " . $savepoint);
                    $db->exec("RELEASE SAVEPOINT " . $savepoint);
                }
                throw $error;
            }
        }
        if ($preference && $db instanceof \Kulturhus\Verein\MySqlDatabaseConnection) {
            $db->exec('START TRANSACTION');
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
