<?php

/**
 * php terminal tests run stream
 *
 * Response::stream() and File::download() over a real socket: under php -S, and
 * under php-application-server where it is installed.
 */

$routes = BASE_PATH . '/route/dynamic/zf_test_stream.php';
$made   = !is_dir(dirname($routes)) && mkdir(dirname($routes));
$file   = PUBLIC_DIR . '/zf_test_stream.bin';
file_put_contents($routes, <<<'ROUTES'
<?php
use zFramework\Core\Facades\{Response, Session};
use zFramework\Core\Helpers\File;
use zFramework\Core\Route;

Route::pre('/zf-stream')->noCSRF()->group(function () {
    Route::get('/steps', fn() => Response::stream(function () {
        Session::set('zf_test_stream', 'kept');
        for ($i = 1; $i <= 3; $i++) {
            yield "step $i\n";
            usleep(300000);
        }
    }, 'text/plain'));
    Route::get('/session', fn() => (string) Session::get('zf_test_stream'));
    Route::get('/abort', fn() => Response::stream(function () { abort(404); yield 'x'; }));
    Route::get('/early', fn() => Response::stream(function () { throw new RuntimeException('zf-test early'); yield 'x'; }));
    Route::get('/late', fn() => Response::stream(function () { yield 'one '; throw new RuntimeException('zf-test late'); }));
    Route::get('/nothing', fn() => Response::stream(function () { return 'no yield'; }));
    Route::get('/download', fn() => File::download('/zf_test_stream.bin'));
    Route::get('/peak', fn() => (string) (memory_get_peak_usage(true) >> 20));
});
ROUTES);
$handle = fopen($file, 'wb');
for ($i = 0; $i < 48; $i++) fwrite($handle, str_repeat(chr(65 + $i % 26), 1 << 20));
fclose($handle);
$before = glob(ERROR_LOG_DIR . '/*') ?: [];
Test::cleanup(function () use ($routes, $made, $file, $before) {
    @unlink($routes);
    if ($made) @rmdir(dirname($routes));
    @unlink($file);
    foreach (array_diff(glob(ERROR_LOG_DIR . '/*') ?: [], $before) as $log)
        if (preg_match('/zf-test (early|late)|Response::stream\(\) wants/', (string) @file_get_contents($log))) @unlink($log);
});

$servers = ['php -S' => fn(int $port) => [PHP_BINARY, '-d', 'memory_limit=32M', '-S', "127.0.0.1:$port", '-t', 'public_html', 'public_html/index.php']];
$binary  = getenv('APP_SERVER') ?: FRAMEWORK_PATH . '/vendor/bin/app-server';
if (extension_loaded('pcntl') && is_file($binary))
    $servers['app-server'] = fn(int $port) => [PHP_BINARY, '-d', 'memory_limit=32M', $binary, BASE_PATH . '/server.json', "--listen=127.0.0.1:$port", '--workers=1', '--max-workers=1', '--pid-file=' . sys_get_temp_dir() . "/zf_test_$port.pid"];

$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
foreach ($servers as $name => $command) {
    $port    = Test::port();
    $process = proc_open($command($port), [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, BASE_PATH, null, ['bypass_shell' => true]);
    Test::cleanup(function () use ($process) {
        proc_terminate($process);
        proc_close($process);
    });
    for ($i = 0; $i < 60 && !($up = @fsockopen('127.0.0.1', $port, $code, $error, 0.2)); $i++) usleep(100000);
    if ($up) fclose($up);

    # [status, headers, body, seconds until the first byte of it, seconds in all]
    $ask = function (string $path, string $cookie = '', bool $head = false) use ($port): array {
        $headers = $body = '';
        $first   = null;
        $start   = microtime(true);
        $ch      = curl_init("http://127.0.0.1:$port/zf-stream/$path");
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 20, CURLOPT_COOKIE => $cookie, CURLOPT_NOBODY => $head, CURLOPT_ACCEPT_ENCODING => null,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) { $headers .= $line; return strlen($line); },
            CURLOPT_WRITEFUNCTION  => function ($ch, $part) use (&$body, &$first, $start) { $first ??= microtime(true) - $start; $body .= $part; return strlen($part); },
        ]);
        curl_exec($ch);
        return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $headers, $body, $first, microtime(true) - $start];
    };

    test("$name: the parts arrive one by one, and the session is kept", function () use ($ask) {
        [$status, $headers, $body, $first, $all] = $ask('steps');
        same([200, "step 1\nstep 2\nstep 3\n"], [$status, $body]);
        truthy($all > 0.75 && $first < $all - 0.5, "first after $first s, all after $all s");
        contains('X-Accel-Buffering: no', $headers);
        contains('text/plain', $headers);
        truthy(preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)/mi', $headers, $cookie), 'the cookie');
        same('kept', $ask('session', $cookie[1])[2]);
    });

    test("$name: before the first part it is an ordinary page, after it the response ends", function () use ($ask) {
        same(404, $ask('abort')[0]);
        same(500, $ask('early')[0]);
        same(500, $ask('nothing')[0]);
        $late = $ask('late');
        same([200, 'one '], [$late[0], $late[2]]);
        same(200, $ask('peak')[0], 'the next request');
    });

    test("$name: a download is complete, and is never in memory as a whole", function () use ($ask, $file) {
        [$status, $headers, $body] = $ask('download');
        same([200, md5_file($file)], [$status, md5($body)]);
        contains('Content-Length: ' . filesize($file), $headers);
        contains('zf_test_stream.bin', $headers);
        truthy((int) $ask('peak')[2] < 32);
        same('', $ask('download', head: true)[2], 'HEAD');
    });
}
