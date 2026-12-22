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
$other->exec('SET SESSION TRANSACTION READ ONLY');$other->beginTransaction();fails(fn()=>$other->exec("INSERT INTO test_rows VALUES(3,'blocked')"),'read-only bridge rejects mutation');$other->rollBack();
check(MySqlFixture::integrity($db)==='ok'&&MySqlFixture::foreignKeyErrors($db)===[],'native transaction integrity');
