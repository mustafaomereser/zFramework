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

file_put_contents($router, '<?php
define("PUBLIC_DIR", ' . var_export(BASE_PATH . '/public_html', true) . ');
define("BASE_PATH", ' . var_export(BASE_PATH, true) . ');
include ' . var_export(BASE_PATH . '/zFramework/bootstrap.php', true) . ';
$GLOBALS["framework_config"]["debug"] = false;
$GLOBALS["framework_config"]["route"]["caching"] = false;
$GLOBALS["databases"]["connections"] = ["local" => ["mysql:host=127.0.0.1;port=1;dbname=x", "x", "x", "options" => [[PDO::ATTR_TIMEOUT, 1], [PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION]]]];
zFramework\Core\Route::get("/zf-test-db", fn() => (new App\Models\User)->first());
zFramework\Core\Route::get("/zf-test-boom", function () { zFramework\Core\Facades\Session::set("zf-test", 1); throw new RuntimeException("zf-test-boom"); });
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

Test::cleanup(function () use ($srv, $router, $log, $before) {
    if (is_resource($srv)) {
        $pid = proc_get_status($srv)['pid'] ?? null;
        if (PHP_OS_FAMILY === 'Windows' && $pid) exec("taskkill /F /T /PID $pid >NUL 2>&1");
        else proc_terminate($srv);
        proc_close($srv);
    }
    foreach (array_diff(glob(ERROR_LOG_DIR . '/*') ?: [], $before) as $file)
        if (preg_match('/zf-test-/', (string) @file_get_contents($file))) @unlink($file);
    @unlink($router);
    @unlink($log);
});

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
