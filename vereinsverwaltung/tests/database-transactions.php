<?php declare(strict_types=1);
require __DIR__.'/../src/Infrastructure/Database/Database.php';
require_once __DIR__.'/../src/Infrastructure/Database/Transactions.php';
use Kulturhus\Verein\Infrastructure\Database\Transactions;
use Kulturhus\Verein\Tests\MySqlFixture;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function fails(callable $fn,string $label):void{try{$fn();}catch(PDOException){check(true,$label);return;}throw new RuntimeException($label);}
$db=MySqlFixture::connect();$db->exec('CREATE TABLE test_rows(id INT PRIMARY KEY,name VARCHAR(200) UNIQUE) ENGINE=InnoDB');
check(!$db->inTransaction(),'idle native connection');
$db->beginTransaction();$db->exec("INSERT INTO test_rows VALUES(1,'original')");check($db->inTransaction(),'explicit transaction active');
fails(fn()=>$db->beginTransaction(),'nested begin rejected without ending outer transaction');
check($db->inTransaction(),'outer transaction retained');$db->commit();
$db->beginTransaction();$db->exec("INSERT INTO test_rows VALUES(2,'discarded')");$db->rollBack();check((int)$db->query('SELECT COUNT(*) FROM test_rows')->fetchColumn()===1,'rollback removes writes');
$db->beginTransaction();$db->exec('SAVEPOINT inner_scope');$db->exec("INSERT INTO test_rows VALUES(2,'nested')");
$db->exec('ROLLBACK TO SAVEPOINT inner_scope');$db->exec('RELEASE SAVEPOINT inner_scope');check($db->inTransaction(),'savepoint retains caller transaction');$db->commit();
$db->beginTransaction();$db->exec("INSERT INTO test_rows VALUES(3,'must rollback')");fails(fn()=>$db->exec("INSERT INTO test_rows VALUES(4,'original')"),'duplicate rejected');
check($db->inTransaction(),'MySQL statement failure still requires explicit rollback');$db->rollBack();check((int)$db->query('SELECT COUNT(*) FROM test_rows')->fetchColumn()===1,'whole failed operation rolled back');
$db->exec('CREATE TABLE child_rows(id INT PRIMARY KEY,parent_id INT,FOREIGN KEY(parent_id) REFERENCES test_rows(id)) ENGINE=InnoDB');
$db->beginTransaction();fails(fn()=>$db->exec('INSERT INTO child_rows VALUES(1,999)'),'native immediate foreign key rejects invalid row');$db->rollBack();
$other=MySqlFixture::existing(MySqlFixture::dsn($db));$db->beginTransaction();$db->exec("INSERT INTO test_rows VALUES(2,'visible after commit')");
check((int)$other->query('SELECT COUNT(*) FROM test_rows')->fetchColumn()===1,'uncommitted data invisible across connections');
$lock='verein-write-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,48);
$q=$other->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);check((int)$q->fetchColumn()===0,'writer lock held during business transaction');
// A second connection can read committed state while the original writer holds the lock.
$count = Transactions::read($other, fn() => $other->query('SELECT COUNT(*) FROM test_rows')->fetchColumn());
check((int)$count === 1 && !$other->inTransaction(), 'independent manager read completes during a write');
$isolation = $other->query("SELECT @@transaction_isolation")->fetchColumn();
Transactions::rowLocked($other, function () use ($other) {
    $other->query("SELECT id FROM test_rows WHERE id=1 FOR UPDATE")->fetchColumn();
    $other->exec("UPDATE test_rows SET name='parallel' WHERE id=1");
});
check($other->query("SELECT name FROM test_rows WHERE id=1")->fetchColumn() === 'parallel', 'separate owner can write during business transaction');
check($other->query("SELECT @@transaction_isolation")->fetchColumn() === $isolation, 'row lock isolation does not leak to next transaction');
Transactions::rowLocked($db, fn() => $db->exec("UPDATE test_rows SET name='pending' WHERE id=2"));
check($db->inTransaction(), 'nested owner write respects caller transaction');
$pending = Transactions::read($db, fn() => $db->query('SELECT COUNT(*) FROM test_rows')->fetchColumn());
check((int)$pending === 2 && $db->inTransaction(), 'nested read joins the writer and preserves its transaction');
$q->execute([$lock]);
check((int)$q->fetchColumn() === 0, 'nested read preserves the writer lock');
$db->commit();$q->execute([$lock]);check((int)$q->fetchColumn()===1,'commit releases writer lock');$other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
check((int)$other->query('SELECT COUNT(*) FROM test_rows')->fetchColumn()===2,'committed data visible');
$db->beginTransaction();$db->rollBack();$q->execute([$lock]);check((int)$q->fetchColumn()===1,'rollback releases writer lock');$other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
Transactions::read($db, function () use ($db, $other) {
    check(Transactions::reading($db) && !Transactions::reading($other), 'read-only state scoped to one connection');
    fails(fn() => Transactions::rowLocked($db, fn() => $db->exec("DELETE FROM test_rows WHERE id=2")), 'owner writes cannot escape read-only parent');
});
check(!Transactions::reading($db), 'read-only state cleared after commit');
fails(fn() => Transactions::read($db, fn() => $db->exec("INSERT INTO test_rows VALUES(3,'blocked')")), 'standalone read rejects writes');
check(!Transactions::reading($db) && !$db->inTransaction() && (int)$db->query("SELECT COUNT(*) FROM test_rows")->fetchColumn() === 2, 'read failure rolls back cleanly');
Transactions::run($db, fn() => $db->exec("UPDATE test_rows SET name='writable' WHERE id=2"));
check($other->query("SELECT name FROM test_rows WHERE id=2")->fetchColumn() === 'writable', 'later writes remain writable');
require_once __DIR__.'/../src/Infrastructure/Database/PreparedQueries.php';
// Both triples share one prepared lookup. Neither the arguments nor the presence
// of optional payment tables may be retained, even within one assignment.
// Use the manager isolation level so a concurrent DDL commit is visible.
$db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
$db->beginTransaction();
try {
    \Kulturhus\Verein\Infrastructure\Database\PreparedQueries::withBatchReads($db, static function () use ($db,$other) {
        $count=static fn(array $tables)=>\Kulturhus\Verein\Database::tableCount($db,$tables);
        $has=static fn(string $table)=>\Kulturhus\Verein\Database::tableExists($db,$table);
        check(!$has('opt_first') && $has('test_rows') && !$has('opt_second'), 'single catalogue requests rebind names');
        $optional=['opt_first','opt_second','opt_third'];
        $existing=['test_rows','child_rows','opt_first'];
        check($count($optional)===0 && $count($existing)===2, 'same-sized catalogue requests bind their own names');
        $other->exec('CREATE TABLE opt_first(id INT PRIMARY KEY) ENGINE=InnoDB');
        check($has('opt_first') && !$has('opt_third'), 'single lookup sees new table');
        check($count($optional)===1 && $count($existing)===3, 'new optional table immediately visible on repeated lookup');
        $other->exec('DROP TABLE opt_first');
        check(!$has('opt_first') && $has('child_rows'), 'single lookup sees removed table');
        check($count($optional)===0, 'removed table not retained');
    });
} finally {
    $db->rollBack();
}
$other->exec('SET SESSION TRANSACTION READ ONLY');$other->beginTransaction();fails(fn()=>$other->exec("INSERT INTO test_rows VALUES(3,'blocked')"),'read-only bridge rejects mutation');$other->rollBack();
// A server error number alone cannot determine whether the caller still owns a transaction.
$db->beginTransaction();
$db->exec("INSERT INTO test_rows VALUES(3,'outer')");
try {
    Transactions::run($db, static function () use ($db) {
        $db->exec("INSERT INTO test_rows VALUES(4,'inner')");
        $db->exec("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213");
    });
    throw new RuntimeException('missing statement error');
} catch (PDOException $error) {
    check($error->errorInfo[1]===1213 && $db->inTransaction(), 'statement-only 1213 retains the owner');
    check($db->query('SELECT id FROM test_rows WHERE id>=3')->fetchAll(PDO::FETCH_COLUMN)===[3], 'savepoint removes only the inner write');
}
$db->rollBack();
// Reproduce an error packet arriving after a server-side rollback without racing two workers.
$db->exec("CREATE PROCEDURE abort_owner() BEGIN ROLLBACK; SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213; END");
$db->beginTransaction();
$db->exec("INSERT INTO test_rows VALUES(3,'discarded owner')");
try {
    Transactions::run($db, static function () use ($db) {
        $db->exec("INSERT INTO test_rows VALUES(4,'discarded inner')");
        $db->prepare('CALL abort_owner()')->execute();
    });
    throw new RuntimeException('missing transaction error');
} catch (PDOException $error) {
    check($error->errorInfo[1]===1213 && !$db->inTransaction(), 'original error after complete server rollback');
    check((int)$other->query('SELECT COUNT(*) FROM test_rows WHERE id>=3')->fetchColumn()===0, 'both writes discarded');
    $q->execute([$lock]);
    check((int)$q->fetchColumn()===1, 'server rollback also releases the manager lock');
    $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
}
$db->exec('DROP PROCEDURE abort_owner');
check(MySqlFixture::integrity($db)==='ok'&&MySqlFixture::foreignKeyErrors($db)===[],'native transaction integrity');
