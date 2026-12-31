<?php

/**
 * php terminal tests run http-production
 *
 * What a visitor gets with debug off, over a real socket: a router script boots the
 * framework with its own config and a database nobody listens on.
 */

$port   = random_int(8700, 8799);
$router = tempnam(sys_get_temp_dir(), 'zfprod');
$log    = tempnam(sys_get_temp_dir(), 'zfprod');
$before = glob(ERROR_LOG_DIR . '/*') ?: [];
$seen   = glob(ERROR_LOG_DIR . '/.seen/*') ?: [];

file_put_contents($router, '<?php
define("PUBLIC_DIR", ' . var_export(BASE_PATH . '/public_html', true) . ');
define("BASE_PATH", ' . var_export(BASE_PATH, true) . ');
include ' . var_export(BASE_PATH . '/zFramework/bootstrap.php', true) . ';
$GLOBALS["framework_config"]["debug"] = false;
$GLOBALS["framework_config"]["route"]["caching"] = false;
$GLOBALS["databases"]["connections"] = ["local" => ["mysql:host=127.0.0.1;port=1;dbname=x", "x", "x", "options" => [[PDO::ATTR_TIMEOUT, 1], [PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION]]]];
zFramework\Core\Route::get("/zf-test-db", fn() => (new App\Models\User)->first());
zFramework\Core\Route::get("/zf-test-boom", function () { zFramework\Core\Facades\Session::set("zf-test", 1); throw new RuntimeException("zf-test-boom"); });
$GLOBALS["framework_config"]["error"] = ["logging" => true, "callback" => ZfTestTold::class . "::add"];
class ZfTestTold { static function add($path, $html) { file_put_contents(__FILE__ . ".told", basename($path) . " " . strlen($html) . "\n", FILE_APPEND); } }
zFramework\Core\Route::get("/zf-test-said", fn() => throw new RuntimeException("zf-test-said " . $_GET["n"]));
zFramework\Core\Route::get("/zf-test-fatal", function () { ini_set("memory_limit", "64M"); $x = str_repeat("zf-test-", 1 << 24); });
zFramework\Core\Route::get("/zf-test-noview", fn() => "before" . view("zf-test-nowhere") . "after");
zFramework\Core\Route::get("/zf-test-abort", fn() => abort(418, "zf-test-teapot"));
zFramework\Core\Route::get("/zf-test-throw", fn() => throw new RuntimeException("zf-test-boom"));
zFramework\Run::begin();
');

$srv = @proc_open(
    escapeshellarg(PHP_BINARY) . " -d display_errors=1 -S 127.0.0.1:$port -t public_html " . escapeshellarg($router),
    [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
    $pipes,
    BASE_PATH,
    null,
    ['bypass_shell' => true]
);

Test::cleanup(function () use ($srv, $router, $log, $before, $seen) {
    if (is_resource($srv)) {
        $pid = proc_get_status($srv)['pid'] ?? null;
        if (PHP_OS_FAMILY === 'Windows' && $pid) exec("taskkill /F /T /PID $pid >NUL 2>&1");
        else proc_terminate($srv);
        proc_close($srv);
    }
    foreach (array_diff(glob(ERROR_LOG_DIR . '/*') ?: [], $before) as $file)
        if (preg_match('/zf-test-/', (string) @file_get_contents($file))) @unlink($file);
    foreach (array_diff(glob(ERROR_LOG_DIR . '/.seen/*') ?: [], $seen) as $file) @unlink($file);
    @unlink($router);
    @unlink("$router.told");
    @unlink($log);
});

require_once FRAMEWORK_PATH . '/modules/error_handlers/once.php';

$request = function (string $path, array $headers = []) use ($port): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10]);
    $out = (string) curl_exec($ch);
    $at  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($out, 0, $at), substr($out, $at)];
};

for ($i = 0, $up = false; $i < 20 && !$up; $i++) {
    usleep(150_000);
    $up = $request('/no/such/page')[0] > 0;
}
if (!$up) {
    test('http server', fn() => skip("php -S did not answer on 127.0.0.1:$port"));
    return;
}

test('an error answers with the id its log lines have', function () use ($request) {
    [, $head, $body] = $request('/zf-test-boom', ['Accept: application/json', 'X-Request-Id: zf-test-request-1']);
    contains('X-Request-Id: zf-test-request-1', $head);
    same('zf-test-request-1', json_decode($body, true)['request'] ?? null, $body);

    [, $head, $body] = $request('/zf-test-boom');
    truthy((bool) preg_match('/^X-Request-Id: ([0-9a-f]{16})\r$/m', $head, $m), $head);
    contains($m[1], $body);
});

test('a database that is down is a 503 with Retry-After, as page and as json', function () use ($request) {
    foreach ([[], ['Accept: application/json']] as $headers) {
        [$code, $head, $body] = $request('/zf-test-db', $headers);
        same(503, $code, $body);
        contains('Retry-After: 5', $head);
        falsy(str_contains($body, 'SQLSTATE'), 'the visitor is not told what failed');
    }
});

test('an exception is a bare 500, and the session it touched still gets its cookie', function () use ($request) {
    [$code, $head, $body] = $request('/zf-test-boom');
    same(500, $code);
    falsy(str_contains($body, 'zf-test-boom'), $body);
    falsy(str_contains($body, 'Warning'), $body);
    contains('Set-Cookie: PHPSESSID', $head);

    # One that never touched it: clearing what the page showed came after the headers.
    [$code, , $body] = $request('/zf-test-throw', ['Cookie: PHPSESSID=' . str_repeat('a', 32)]);
    same(500, $code);
    falsy(str_contains($body, 'Warning'), $body);
});

$reports = fn(string $holding) => array_values(array_filter(array_diff(glob(ERROR_LOG_DIR . '/*') ?: [], $before), fn($file) => str_contains(strtok((string) file_get_contents($file), "\n"), $holding)));

test('the same error again is one report with a count, and is told every time', function () use ($request, $reports, $router) {
    @unlink("$router.told");
    for ($i = 0; $i < 5; $i++) same(500, $request('/zf-test-said?n=one')[0]);
    same(500, $request('/zf-test-said?n=two')[0]);

    same(1, count($one = $reports('zf-test-said one')));
    same(1, count($reports('zf-test-said two')), 'another message is another report');
    same(5, errorReportCount($one[0])[0]);

    $told = file("$router.told", FILE_IGNORE_NEW_LINES);
    same(6, count($told), 'a notification for each');
    foreach ($told as $line) truthy((int) explode(' ', $line)[1] > 10000, "the report goes with it: $line");

    # Written over in place: still a whole page.
    $html = file_get_contents($one[0]);
    truthy(str_starts_with($html, '<!--zf:{') && str_ends_with(rtrim($html), '</html>'));

    # Deleted by hand, it is a first one again.
    unlink($one[0]);
    $request('/zf-test-said?n=one');
    same(1, errorReportCount($reports('zf-test-said one')[0])[0]);
});

test('a fatal is counted as well', function () use ($request, $reports) {
    for ($i = 0; $i < 3; $i++) $request('/zf-test-fatal');
    $files = array_values(array_filter($reports('zf-test-fatal'), fn($file) => str_ends_with($file, '.fatal.txt')));
    same(1, count($files));
    same(3, errorReportCount($files[0])[0]);
});

test('one place keeps so many different messages, then counts the newest', function () {
    $written = [];
    $write   = function () use (&$written) {
        $written[] = $path = ERROR_LOG_DIR . '/zf-test-limit-' . count($written) . '.txt';
        file_put_contents($path, "zf-test-limit\n" . errorReportCounter(1) . "\n");
        return $path;
    };
    for ($i = 0; $i < 9; $i++) $last = errorReportOnce('zf-test-limit', "message $i", $write, 4);

    same(4, count($written));
    same(end($written), $last);
    same(6, errorReportCount($last)[0]);
    same(1, errorReportCount($written[0])[0]);
    @unlink(ERROR_LOG_DIR . '/.seen/' . md5('zf-test-limit'));
});

test('a view that is not there is a warning in error_logs, and the page goes on', function () use ($request, $router) {
    $reports = fn() => array_values(array_filter(glob(ERROR_LOG_DIR . '/*-Warning.html') ?: [], fn($file) => str_contains(file_get_contents($file), 'zf-test-nowhere')));
    $told    = (string) @file_get_contents("$router.told");

    for ($i = 0; $i < 3; $i++) {
        [$status, , $body] = $request('/zf-test-noview');
        same(200, $status);
        contains('before', $body);
        contains('after', $body);
    }

    same(1, count($reports()), 'one report');
    same(3, errorReportCount($reports()[0])[0]);
    contains('no such view', file_get_contents($reports()[0]));
    same($told, (string) @file_get_contents("$router.told"), 'the callback was called');

    # abort() looks for a page of its own for the code, and does without.
    $before = count(glob(ERROR_LOG_DIR . '/*-Warning.html'));
    $answer = $request('/zf-test-abort');
    same(418, $answer[0]);
    contains('zf-test-teapot', $answer[2]);
    same($before, count(glob(ERROR_LOG_DIR . '/*-Warning.html')));

    foreach (glob(FRAMEWORK_PATH . '/storage/views/zf-test-nowhere.*') as $file) @unlink($file);
});
