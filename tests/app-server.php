<?php

/**
 * php terminal tests run app-server
 *
 * tests/http.php again, with php-application-server in place of php -S, and what
 * can only go wrong there: two visitors in one worker, headers, uploads.
 */

$binary = getenv('APP_SERVER') ?: FRAMEWORK_PATH . '/vendor/bin/app-server';

if (!extension_loaded('pcntl') || !is_file($binary)) {
    test('php-application-server', fn() => skip('needs pcntl and mustafaomereser/php-application-server'));
    return;
}

# One worker: every request meets what the one before it left behind.
$server = fn(int $port) => [PHP_BINARY, $binary, BASE_PATH . '/server.json', "--listen=127.0.0.1:$port", '--workers=1', '--pid-file=' . sys_get_temp_dir() . "/zf_test_$port.pid"];

# Two routes of our own, read by the worker because route/dynamic/ is.
$routes = BASE_PATH . '/route/dynamic/zf_test_app_server.php';
$made   = !is_dir(dirname($routes)) && mkdir(dirname($routes));
file_put_contents($routes, <<<'ROUTES'
<?php
use App\Models\User;
use App\ZfTestState;
use zFramework\Core\Facades\{Alerts, Auth, DB, Defer, Lang, Response};
use zFramework\Core\Helpers\{Date, File};
use zFramework\Core\{Route, View};

Route::pre('/zf-test')->noCSRF()->group(function () {
    Route::post('/upload', function () {
        $path = File::upload('/uploads/zf_test_app_server', $_FILES['f'], ['accept' => ['txt']]);
        $text = $path ? file_get_contents(public_dir($path)) : 'refused';
        rrmdir(public_dir('/uploads/zf_test_app_server'));
        return $text;
    });
    Route::get('/header', function () {
        Response::header('X-Test', $_GET['v']);
        Response::header('X-Fine', '1');
        return 'ok';
    });

    Route::get('/files', fn() => (string) count(scandir('/proc/self/fd')));

    # Everything a visitor can leave behind. /state says what the worker holds.
    Route::get('/state', function () {
        $handler = fn(string $kind) => [("set_{$kind}_handler")(null), ("restore_{$kind}_handler")()][0] !== null;
        $state   = [
            'ini' => ini_get_all(null, false), 'env' => getenv('ZF_TEST'), 'timezone' => date_default_timezone_get(), 'locale' => setlocale(LC_ALL, 0),
            'encoding' => mb_internal_encoding(), 'umask' => umask(), 'directory' => getcwd(), 'buffers' => ob_get_level(),
            'error handler' => $handler('error'), 'exception handler' => $handler('exception'), 'global' => globals('zf_test'),
            'menu' => array_keys($GLOBALS['menu'] ?? []), 'binds' => array_keys(View::$binds), 'directives' => array_keys(View::$directives),
            'user' => Auth::check(), 'locale of the page' => Lang::currentLocale(), 'alerts' => Alerts::get(), 'class' => ZfTestState::$who,
        ];
        try {
            $db    = new DB;
            $value = fn(string $sql) => $db->prepare($sql)->fetch(PDO::FETCH_NUM)[0] ?? null;
            foreach (['@zf_test', '@@session.sql_mode', '@@session.time_zone', '@@session.autocommit', '@@session.foreign_key_checks', "IS_USED_LOCK('zf_test')"] as $what) $state[$what] = $value("SELECT $what");
            $state['transaction'] = $db->connection()->inTransaction();
            $state['model']       = (string) json_encode(Auth::model()->buildQuery['where'] ?? []);
        } catch (Throwable) {
        }
        return Response::json($state);
    });
    $leave = [
        'php'         => function () { ini_set('memory_limit', '777M'); ini_set('precision', '5'); error_reporting(0); setlocale(LC_ALL, 'C.UTF-8'); mb_internal_encoding('ISO-8859-9'); umask(0); putenv('ZF_TEST=x'); set_time_limit(77); chdir('/'); Date::setLocale('Asia/Tokyo'); },
        'handlers'    => function () { set_error_handler(fn() => true); set_error_handler(fn() => false); set_exception_handler(fn() => null); },
        'globals'     => function () { globals('zf_test', 'ali'); $GLOBALS['menu']['zf_test'] = ['title' => 'x']; ZfTestState::$who = 'ali'; },
        'view'        => function () { View::bind('zf_test', fn() => ['who' => 'ali']); View::directive('zf_test', fn() => 'ali'); },
        'language'    => function () { Lang::locale('en'); Alerts::success('for ali'); },
        'output'      => function () { Response::status(418); ob_start(); ob_start(); echo 'x'; },
        'connection'  => function () { $db = new DB; foreach (["SET @zf_test = 'ali'", "SET SESSION sql_mode = ''", "SET SESSION time_zone = '+09:00'", 'SET SESSION foreign_key_checks = 0', "DO GET_LOCK('zf_test', 1)", 'SET SESSION autocommit = 0'] as $sql) $db->prepare($sql); },
        'transaction' => function () { (new User)->beginTransaction(); },
        'model'       => function () { Auth::model()->where('id', 999999); },
        'exception'   => function () { date_default_timezone_set('Asia/Tokyo'); globals('zf_test', 'ali'); throw new RuntimeException('zf-test'); },
        'abort'       => function () { date_default_timezone_set('Asia/Tokyo'); globals('zf_test', 'ali'); abort(403); },
    ];
    Route::get('/leave/{what}', function ($what) use ($leave) { $leave[$what](); return 'ok'; });
    Route::get('/later', function () {
        $file = sys_get_temp_dir() . '/zf_test_later_' . getmypid();
        Defer::after(function () use ($file) { usleep(700_000); file_put_contents($file, (string) $_SERVER['REQUEST_URI']); });
        return $file;
    });
    Route::get('/pid', fn() => (string) getmypid());
    Route::get('/no-database', function () {
        $GLOBALS['databases']['connections']['zf_test_down'] = ['mysql:host=127.0.0.1;port=1;dbname=x', 'x', '', 'options' => []];
        new DB('zf_test_down');
        return 'not reached';
    });
    Route::get('/leaves', fn() => Response::json(array_keys($leave)));
});
ROUTES);
file_put_contents($class = BASE_PATH . '/App/ZfTestState.php', '<?php namespace App; class ZfTestState { public static $who = null; static function flushRequestState(): void { self::$who = null; } }');
Test::cleanup(function () use ($routes, $made, $class) {
    @unlink($routes);
    @unlink($class);
    if ($made) @rmdir(dirname($routes));
});

include __DIR__ . '/http.php';
if (!$up) return;

test('two visitors in one worker keep their own session', function () use ($port) {
    $ask = function (string $path, string $cookie = '', ?string $body = null) use ($port): string {
        $ch = curl_init("http://127.0.0.1:$port$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10, CURLOPT_COOKIE => $cookie] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
        return (string) curl_exec($ch);
    };
    $visitors = [];
    foreach (['a', 'b'] as $who) {
        $page = $ask('/auth');
        truthy(preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $page, $cookie), 'a session of its own');
        truthy(preg_match("/_token' value='([^']+)'/", $page, $token));
        $visitors[$who] = [$cookie[1], $token[1]];
    }
    [[$cookieA, $tokenA], [$cookieB, $tokenB]] = array_values($visitors);
    truthy($cookieA !== $cookieB && $tokenA !== $tokenB);

    foreach ([[$cookieA, $tokenA, 200], [$cookieB, $tokenB, 200], [$cookieA, $tokenB, 406], ['', $tokenA, 406]] as [$cookie, $token, $expected])
        same($expected, (int) substr($ask('/sign-in', $cookie, "_token=$token&email=x@y.z&password=wrong"), 9, 3));
});

test('nothing a visitor changes is there for the next one', function () use ($port) {
    $ask  = fn(string $path) => (string) @file_get_contents("http://127.0.0.1:$port/zf-test/$path", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
    $what = json_decode($ask('leaves'), true);
    truthy($what, 'the routes answer');
    $ask('state'); # loads what is loaded once
    $before = json_decode($ask('state'), true);
    truthy(is_array($before));

    # Without a database the last ones have nothing to change.
    if (!isset($before['transaction'])) $what = array_diff($what, ['connection', 'transaction', 'model']);
    foreach ($what as $one) {
        $ask("leave/$one");
        $after = json_decode($ask('state'), true) ?? [];
        $kept  = array_filter($after, fn($value, $key) => $value !== ($before[$key] ?? null), ARRAY_FILTER_USE_BOTH);
        if (isset($kept['ini'])) $kept['ini'] = array_diff_assoc($after['ini'], $before['ini']);
        same([count($before), []], [count($after), $kept], "after `$one`");
    }
});

test('the visitor does not wait for deferred work', function () use ($port) {
    $started = microtime(true);
    $file    = (string) @file_get_contents("http://127.0.0.1:$port/zf-test/later");
    $took    = microtime(true) - $started;
    Test::cleanup(fn() => @unlink($file));
    truthy($took < 0.5, 'answered in ' . round($took, 2) . ' s');
    truthy(!is_file($file), 'and the work is not done yet');
    for ($i = 0; $i < 30 && !is_file($file); $i++) usleep(100_000);
    same('/zf-test/later', (string) @file_get_contents($file));
});

test('a connection that is not kept is closed', function () use ($port) {
    $ask = fn(string $path) => (string) @file_get_contents("http://127.0.0.1:$port/zf-test/$path", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
    $ask('leave/connection');
    $before = (int) $ask('files');
    for ($i = 0; $i < 20; $i++) $ask('leave/connection');
    truthy($before > 0 && (int) $ask('files') <= $before + 2, "$before files before, " . $ask('files') . ' after');
});

test('without its database a page is a 503, and the worker lives on', function () use ($port) {
    $ask = fn(string $path) => (string) @file_get_contents("http://127.0.0.1:$port/zf-test/$path", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
    $pid = $ask('pid');
    $ch  = curl_init("http://127.0.0.1:$port/zf-test/no-database");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
    $answer = (string) curl_exec($ch);
    same(503, curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
    contains('Retry-After: 5', $answer);
    falsy(str_ends_with($answer, 'not reached'));
    same($pid, $ask('pid'), 'the same worker');
});

test('it knows how many workers the database has connections for', function () {
    $code = 'include ' . var_export(FRAMEWORK_PATH . '/Kernel/worker.php', true) . '; $app = new App; echo json_encode($app->maxWorkers()), " "; $db = new zFramework\Core\Facades\DB; $db->prepare("SELECT 1"); $max = (int) $db->prepare("SELECT @@max_connections")->fetch(PDO::FETCH_NUM)[0]; $n = $app->maxWorkers(); echo json_encode($n >= 1 && $n <= $max * 0.8);';
    $answer = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
    if (str_contains($answer, 'SQLSTATE')) skip('no mysql');
    contains('null true', $answer);
});

test('an upload arrives, and a line break does not get into a header', function () use ($port) {
    $ask = function (string $path, array|string|null $body = null) use ($port): string {
        $ch = curl_init("http://127.0.0.1:$port$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
        return (string) curl_exec($ch);
    };
    same("one\n\n", explode("\r\n\r\n", $ask('/zf-test/upload', ['f' => new CURLStringFile("one\n\n", 'a.txt')]), 2)[1]);

    $answer = $ask('/zf-test/header?v=' . urlencode("x\r\nX-Injected: 1"));
    falsy(stripos($answer, "\nX-Injected"), 'a header of the visitor\'s choice');
    contains('X-Fine: 1', $answer);
});

test('behind https the session cookie is Secure', function () use ($port) {
    foreach (['https' => true, 'http' => false] as $scheme => $secure) {
        $ch = curl_init("http://127.0.0.1:$port/auth");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ["X-Forwarded-Proto: $scheme"]]);
        truthy(preg_match('/^Set-Cookie: PHPSESSID=([^\r\n]*)/mi', (string) curl_exec($ch), $m));
        same($secure, str_contains($m[1], '; Secure'), $scheme);
    }
});

test('one length, one type, and HEAD without a body', function () use ($port) {
    foreach (['GET', 'HEAD'] as $method) {
        $socket = stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 5);
        fwrite($socket, "$method /auth HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        [$head, $body] = explode("\r\n\r\n", stream_get_contents($socket), 2);
        same(1, preg_match_all('/^content-length:/mi', $head));
        same(1, preg_match_all('/^content-type:/mi', $head));
        same($method === 'GET', $body !== '');
    }
});
