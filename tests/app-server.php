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
use zFramework\Core\Facades\Response;
use zFramework\Core\Helpers\File;
use zFramework\Core\Route;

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
});
ROUTES);
Test::cleanup(function () use ($routes, $made) {
    @unlink($routes);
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
