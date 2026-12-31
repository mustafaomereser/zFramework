<?php

/**
 * php terminal tests run inspect [--db=local]
 *
 * `inspect status / map / ready / error` through the real command. A child process
 * replaces the connection list with keys on a scratch database this file creates.
 * With ZF_PGSQL_TEST (see tests/pgsql.php) the same runs on PostgreSQL as well.
 */

$folder = 'zftestinspect';
$dir    = BASE_PATH . "/database/migrations/$folder";
$runner = tempnam(sys_get_temp_dir(), 'zfinspect');
$logs   = [];
@mkdir($dir, 0777, true);

Test::cleanup(function () use ($dir, $runner, &$logs) {
    rrmdir($dir);
    foreach (array_merge([$runner], $logs) as $file) @unlink($file);
});

$migration = function (string $name, string $table, string $db, string $columns) use ($dir, $folder) {
    file_put_contents("$dir/$name.php", "<?php\nnamespace Database\\Migrations\\$folder;\n\nclass $name\n{\n    static \$table = '$table';\n    static \$db = '$db';\n\n    public static function columns()\n    {\n        return $columns;\n    }\n}\n");
};

$connect = function (array $connections) use ($runner) {
    file_put_contents($runner, "<?php\ndefine('BASE_PATH', " . var_export(BASE_PATH, true) . ");\ninclude BASE_PATH . '/zFramework/bootstrap.php';\n\$GLOBALS['databases']['connections'] = " . var_export($connections, true) . ";\nzFramework\\Run::includer(FRAMEWORK_PATH . '/modules', false);\nzFramework\\Run::includer(FRAMEWORK_PATH . '/modules/error_handlers/loader.php');\nzFramework\\Kernel\\Terminal::begin(\$argv);\n");
};

$run = fn(string ...$words) => preg_replace('/\e\[[\d;]*m/', '', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' ' . implode(' ', array_map('escapeshellarg', $words)) . ' 2>&1'));

$json = function (string $what) use ($run) {
    $out = $run('inspect', $what, '--json');
    foreach (explode("\n", $out) as $line) if (str_starts_with($line, 'json:')) return json_decode(substr($line, 5), true, flags: JSON_THROW_ON_ERROR);
    throw new Exception("no json line in: $out");
};

$servers = [];
try {
    Test::pdo();
    # From the file: once connected, the entry in $GLOBALS is the PDO itself.
    $servers['the database'] = array_slice((include BASE_PATH . '/database/connections.php')[Test::db()], 0, 3);
} catch (\Throwable $e) {
    test('database connection', fn() => skip('no database: ' . $e->getMessage()));
}
if ($env = getenv('ZF_PGSQL_TEST')) $servers['PostgreSQL'] = explode('|', $env);

foreach ($servers as $label => $server) {
    $scratch = 'zf_test_inspect_db';
    $pdo     = new PDO($server[0], $server[1] ?? null, $server[2] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if (!in_array($pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'])) continue;

    $pdo->exec("DROP DATABASE IF EXISTS $scratch");
    Test::cleanup(fn() => $pdo->exec("DROP DATABASE IF EXISTS $scratch"));

    $server[0] = preg_replace('/dbname=[^;]*/', "dbname=$scratch", $server[0]);

    test("$label: before, between and after a migrate", function () use ($pdo, $scratch, $server, $connect, $migration, $run, $json) {
        $pdo->exec("CREATE DATABASE $scratch");
        $connect(['zf_inspect' => $server]);

        $migration('Authors', 'zf_authors', 'zf_inspect', "['id' => ['primary'], 'name' => ['varchar:50']]");
        $migration('Books', 'zf_books', 'zf_inspect', "['id' => ['primary'], 'zf_author_id' => ['int'], 'title' => ['varchar:50'], 'old' => ['int', 'nullable']]");

        $state = $json('status')['migrations'];
        same('not in database/connections.php', $state['local']['error'] ?? null, 'a migration that names a connection nobody has');
        same(null, $state['zf_inspect']['error']);
        $created = $state['zf_inspect']['create'];
        sort($created);
        same(['zf_authors', 'zf_books'], $created);

        $out   = $run('db', 'migrate');
        $clean = ['error' => null, 'create' => [], 'add' => [], 'change' => [], 'index' => [], 'drop' => []];
        same($clean, $json('status')['migrations']['zf_inspect'], "nothing waits after a migrate: $out");

        $migration('Books', 'zf_books', 'zf_inspect', "['id' => ['primary'], 'zf_author_id' => ['int'], 'title' => ['varchar:90', 'index'], 'pages' => ['int', 'nullable']]");
        $state = $json('status')['migrations']['zf_inspect'];
        same(['zf_books.pages'], $state['add']);
        same(['zf_books.title'], $state['change']);
        same(['zf_books.old'], $state['drop']);
        same(1, count($state['index']), json_encode($state['index']));

        contains('no migration has zf_books.old', $run('inspect', 'ready'));

        # It said so and did nothing.
        same($state, $json('status')['migrations']['zf_inspect']);

        # The column nobody declares waits for an answer; everything else is done.
        $out = $run('db', 'migrate');
        same(array_replace($clean, ['drop' => ['zf_books.old']]), $json('status')['migrations']['zf_inspect'], $out);

        $out = $run('db', 'migrate', '--no-ask');
        same($clean, $json('status')['migrations']['zf_inspect'], $out);
    });

    test("$label: a column taken out of a migration and put back comes back", function () use ($migration, $run, $json) {
        $with    = "['id' => ['primary'], 'zf_author_id' => ['int'], 'title' => ['varchar:90', 'index'], 'pages' => ['int', 'nullable']]";
        $without = "['id' => ['primary'], 'zf_author_id' => ['int'], 'title' => ['varchar:90', 'index']]";
        foreach ([$without, $with] as $columns) {
            sleep(1); # the up-to-date check compares whole seconds
            $migration('Books', 'zf_books', 'zf_inspect', $columns);
            $out = $run('db', 'migrate', '--no-ask');
        }

        same([], $json('status')['migrations']['zf_inspect']['add'], $out);
    });

    test("$label: the map has the tables and what they point at", function () use ($json) {
        $map    = $json('map');
        $tables = array_column($map['tables'], null, 'name');
        truthy(isset($tables['zf_authors'], $tables['zf_books']), json_encode($map));
        truthy(in_array(['zf_books', 'zf_authors'], $map['relations']), 'zf_author_id has a table zf_authors beside it');
        same(false, $tables['zf_books']['pending']);
    });
}

test('a server that is down is an answer, not an error page', function () use ($connect, $json, $run, $migration, $dir) {
    rrmdir($dir);
    mkdir($dir);
    $migration('Down', 'zf_down', 'zf_down', "['id' => ['primary']]");
    $connect(['zf_down' => ['mysql:host=127.0.0.1;port=1;dbname=x', 'x', 'x']]);

    $status = $json('status');
    truthy((bool) $status['migrations']['zf_down']['error'], json_encode($status['migrations']));
    same([], $json('map')['tables']);
    contains('zf_down', $run('inspect', 'ready'));
});

test('an error is listed once, with the application\'s line and the query', function () use (&$logs, $json, $run) {
    $report = "Something\n\nTRACE\n  CORE   zFramework/Core/Facades/DB.php:10  x()\n  APP    terminal:6  y()\n  APP    App/Models/ZfTest.php:42  z()\n\nQUERIES\n  1. SELECT &lt;x&gt; FROM zf_test_gone  0.10 ms\n      SQLSTATE[42S02]: gone\n";
    foreach ([7, 8] as $number) {
        $logs[] = $file = ERROR_LOG_DIR . "/zf-test-inspect-$number.html";
        @mkdir(ERROR_LOG_DIR, 0755, true);
        file_put_contents($file, '<!--zf:' . json_encode(['class' => 'ZfTestException', 'message' => "row $number is gone", 'url' => 'GET /zf-test']) . "-->\n<html><pre id=\"as-text\" hidden>$report</pre></html>");
    }
    $logs[] = $old = ERROR_LOG_DIR . '/zf-test-inspect-old.html';
    file_put_contents($old, '<!--zf:{"class":"ZfTestOld","message":"","url":""}-->');
    touch($old, time() - 90000);

    $errors = array_values(array_filter($json('status')['errors'], fn($error) => str_starts_with($error['class'], 'ZfTest')));
    same(1, count($errors), json_encode($errors));
    same(2, $errors[0]['count']);
    same('App/Models/ZfTest.php:42', $errors[0]['where'], 'not the entry point, not the core');
    same('SELECT <x> FROM zf_test_gone', $errors[0]['sql']);

    contains('SELECT <x> FROM zf_test_gone', $run('inspect', 'error', $errors[0]['id']));
    contains('No such report', $run('inspect', 'error', '../config/app.php'));
});

test('ready reads routes with closures in them', function () use ($run) {
    $out = $run('inspect', 'ready');
    contains('routes are', $out);
    truthy(!str_contains($out, 'Cannot use object'), $out);
});
