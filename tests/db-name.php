<?php

/**
 * php terminal tests run db-name [--db=local]
 *
 * The database name comes from the dsn where that is certain, from the server
 * where it is not.
 */

use zFramework\Core\Facades\DB;

test('only a name the server would repeat is taken from the dsn', function () {
    $read = (new ReflectionMethod(DB::class, 'dsnDatabase'))->getClosure();

    foreach ([
        'mysql:host=127.0.0.1;port=3306;dbname=shop_1;charset=utf8mb4' => 'shop_1',
        'mysql:dbname=shop;host=127.0.0.1'                            => 'shop',
        'mysql:host=127.0.0.1; dbname = shop'                         => 'shop',
        'pgsql:host=127.0.0.1 dbname=shop port=5432'                  => 'shop',
        'sqlsrv:Server=127.0.0.1;Database=shop'                       => 'shop',
        'mysql:host=127.0.0.1;dbname=Shop'                            => null,
        'mysql:host=127.0.0.1;dbname=my shop'                         => null,
        'mysql:host=127.0.0.1;dbname=shop;;two'                       => null,
        'mysql:host=127.0.0.1;dbname=one;dbname=two'                  => null,
        "pgsql:host=127.0.0.1;dbname='shop'"                          => null,
        'mysql:host=127.0.0.1;Database=shop'                          => null,
        'mysql:host=127.0.0.1'                                        => null,
        'uri:file:///etc/dsn'                                         => null,
    ] as $dsn => $expected) same($expected, $read($dsn), $dsn);
});

try {
    $pdo = Test::pdo();
} catch (\Throwable $e) {
    test('database connection', fn() => skip('no database on `' . Test::db() . '`: ' . $e->getMessage()));
    return;
}

if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
    test('database connection', fn() => skip('this part counts queries on MySQL'));
    return;
}

$dsn  = $GLOBALS['databases']['dsn'][Test::db()];
$name = $pdo->query('SELECT DATABASE()')->fetchColumn();
$open = function (string $as) use ($dsn): array {
    $key = 'zf_name_' . $as;
    $GLOBALS['databases']['connections'][$key] = [preg_replace('/dbname=[^;]*/', "dbname=$as", $dsn[0]), $dsn[1], $dsn[2] ?? null, 'options' => []];
    $db = new DB($key);
    return [$db->dbname, (int) $db->connection()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1]];
};

test('opening a connection asks the server nothing', function () use ($open, $name) {
    if (!preg_match('/^[a-z0-9_]+$/', $name)) skip("`$name` is not a plain lower case name");
    same([$name, 0], $open($name));
});

test('a name the server folds is asked for', function () use ($open, $name, $pdo) {
    if (!(int) $pdo->query('SELECT @@lower_case_table_names')->fetchColumn()) skip('this server tells upper and lower case apart');
    same($name, $open(strtoupper($name))[0]);
});
