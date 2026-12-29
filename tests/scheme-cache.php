<?php

/**
 * php terminal tests run scheme-cache [--db=local]
 *
 * The table scheme a web request sees, behind an opcache that never looks at a
 * file twice: served from the PHP copy, and new again after a migration.
 */

use zFramework\Core\Facades\DB;

try {
    $pdo = Test::pdo();
} catch (\Throwable $e) {
    test('database connection', fn() => skip('no database on `' . Test::db() . '`: ' . $e->getMessage()));
    return;
}

if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
    test('database connection', fn() => skip('this file tests MySQL'));
    return;
}

if (!function_exists('opcache_get_status')) {
    test('opcache', fn() => skip('opcache is not here'));
    return;
}

$table = Test::table('scheme');
$db    = new DB(Test::db());
$pdo->exec("DROP TABLE IF EXISTS $table");
$pdo->exec("CREATE TABLE $table (id INT AUTO_INCREMENT PRIMARY KEY, first INT)");
$db->forgetScheme();

$dir = sys_get_temp_dir() . '/zf_test_scheme_' . getmypid();
@mkdir($dir);
file_put_contents("$dir/index.php", '<?php
    chdir(' . var_export(BASE_PATH, true) . ');
    define("BASE_PATH", ' . var_export(BASE_PATH, true) . ');
    define("PUBLIC_DIR", ' . var_export(BASE_PATH . '/public_html', true) . ');
    include BASE_PATH . "/zFramework/bootstrap.php";
    zFramework\Run::includer(FRAMEWORK_PATH . "/modules", false);
    $db = (new zFramework\Core\Facades\DB(' . var_export(Test::db(), true) . '))->table(' . var_export($table, true) . ');
    if (isset($_GET["paginate"])) $db->paginate(5);
    echo json_encode(["columns" => $db->columns(), "copies" => count(array_filter(get_included_files(), fn($f) => preg_match("#/_schemes/[0-9a-f]{32}\.php$#", str_replace("\\\\", "/", $f)))), "session" => session_id()]);');

$port = random_int(8700, 8799);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$srv  = @proc_open([PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.validate_timestamps=0', '-d', 'opcache.file_update_protection=0', '-S', "127.0.0.1:$port", "$dir/index.php"], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, BASE_PATH, null, ['bypass_shell' => true]);

Test::cleanup(function () use ($srv, $dir, $pdo, $table, $db) {
    if (is_resource($srv)) {
        $pid = proc_get_status($srv)['pid'] ?? null;
        if (PHP_OS_FAMILY === 'Windows' && $pid) exec("taskkill /F /T /PID $pid >NUL 2>&1");
        else proc_terminate($srv);
    }
    $pdo->exec("DROP TABLE IF EXISTS $table");
    $db->forgetScheme();
    @rrmdir($dir);
});

$ask = function (string $query = '') use ($port) {
    $ch = curl_init("http://127.0.0.1:$port/$query");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    return json_decode($raw = (string) curl_exec($ch), true) ?? $raw;
};
for ($i = 0, $answer = ''; $i < 20 && $answer === ''; $i++) {
    usleep(150_000);
    $answer = $ask();
}
if ($answer === '') {
    test('http server', fn() => skip("php -S did not answer on 127.0.0.1:$port"));
    return;
}

test('a request reads the scheme from its PHP copy', function () use ($ask) {
    # Another test file running beside this one may drop the scheme in between.
    for ($i = 0; $i < 10 && ($answer = $ask())['copies'] !== 1; $i++) usleep(50_000);
    same(['columns' => ['id', 'first'], 'copies' => 1, 'session' => ''], $answer);
});

test('a migration is seen at once, whatever opcache holds', function () use ($ask, $pdo, $table, $db) {
    foreach (['second', 'third'] as $column) {
        $pdo->exec("ALTER TABLE $table ADD $column INT");
        $db->forgetScheme();
        (new DB(Test::db()))->table($table); # the terminal reads it again, and writes scheme.json
        truthy(in_array($column, $ask()['columns']), "$column is there");
        truthy(in_array($column, $ask()['columns']), "$column is there from the copy");
    }
});

test('the scheme is kept once, by content', function () use ($ask) {
    $root = $GLOBALS['storage_path'] . '/db';
    $name = (new DB(Test::db()))->dbname;
    $hash = fn(string $db) => include glob("$root/$db/scheme.*.php")[0];
    $ask();

    same(true, is_file("$root/_schemes/" . $hash($name) . '.php'), 'the scheme is in the shared directory');
    truthy(filesize(glob("$root/$name/scheme.*.php")[0]) < 100, 'and only its hash beside the JSON');
});

test('paginate() opens no session for a visitor without one', function () use ($ask) {
    same('', $ask('?paginate=1')['session']);
});
