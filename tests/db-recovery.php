<?php

/**
 * php terminal tests run db-recovery [--db=local]
 *
 * What happens when the server drops the connection: outside a transaction the
 * query is sent again, inside one nothing may be written until it is rolled back.
 */

use zFramework\Core\Facades\DB;

try {
    $pdo = Test::pdo();
} catch (\Throwable $e) {
    test('database connection', fn() => skip('no database on `' . Test::db() . '`: ' . $e->getMessage()));
    return;
}

if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
    test('database connection', fn() => skip('`' . Test::db() . '` is ' . $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) . ', this file tests MySQL'));
    return;
}

# A second connection: it does the killing, and reads what was really committed.
$dsn   = $GLOBALS['databases']['dsn'][Test::db()];
$other = new \PDO($dsn[0], $dsn[1], $dsn[2] ?? null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$table = Test::table('recovery');

$other->exec("DROP TABLE IF EXISTS $table");
$other->exec("CREATE TABLE $table (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20)) ENGINE=InnoDB");
(new DB(Test::db()))->forgetScheme();

Test::cleanup(function () use ($other, $table) {
    $other->exec("DROP TABLE IF EXISTS $table");
    (new DB(Test::db()))->forgetScheme();
});

$db   = fn() => (new DB(Test::db()))->table($table);
$kill = function (DB $db) use ($other) {
    $other->exec('KILL ' . (int) $db->connection()->query('SELECT CONNECTION_ID()')->fetchColumn());
    usleep(200_000);
};
$rows = function () use ($other, $table) {
    $names = $other->query("SELECT name FROM $table ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    $other->exec("DELETE FROM $table");
    return $names;
};
$throws = function (Closure $call): ?\Throwable {
    try {
        $call();
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
};

test('outside a transaction the query is sent again', function () use ($db, $kill, $rows) {
    $one = $db();
    $kill($one);
    $one->insert(['name' => 'again']);
    same(['again'], $rows());
});

test('a connection lost inside a transaction leaves nothing behind', function () use ($db, $kill, $rows, $throws, $table) {
    $one = $db();
    $two = $db();

    $one->beginTransaction();
    $one->insert(['name' => 'a']);
    $kill($one);

    truthy($throws(fn() => $one->insert(['name' => 'b'])), 'the write that met the lost connection fails');
    truthy($throws(fn() => $one->table($table)->insert(['name' => 'c'])), 'so does the next one');
    truthy($throws(fn() => $two->insert(['name' => 'd'])), 'on another instance too');
    contains('nothing was committed', $throws(fn() => $one->commit())?->getMessage() ?? '');
    same([], $rows());

    $one->rollback();
    $two->insert(['name' => 'after']);
    same(['after'], $rows());
});

test('a transaction can begin on a connection that idled out', function () use ($db, $kill, $rows) {
    $one = $db();
    $kill($one);

    $one->beginTransaction();
    $one->insert(['name' => 'kept']);
    $one->commit();
    same(['kept'], $rows());
});

test('an instance left on the dead connection joins the new one, and its transaction', function () use ($db, $kill, $rows, $table) {
    $one = $db();
    $two = $db();
    $kill($one);

    $one->beginTransaction();
    $one->insert(['name' => 'one']);
    $two->insert(['name' => 'two']);
    $one->rollback();
    same([], $rows());
});
