<?php

/**
 * php terminal tests run bench-web
 *
 * `bench web` and `inspect ready --url` against a real server: they report the
 * site's php, not the terminal's, and leave nothing in the document root.
 */

$port = random_int(8500, 8599);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$srv  = @proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-S', "127.0.0.1:$port", '-t', PUBLIC_DIR], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, BASE_PATH);
Test::cleanup(function () use ($srv) {
    if (!is_resource($srv)) return;
    proc_terminate($srv);
    proc_close($srv);
});

for ($i = 0; $i < 40 && !($up = @fsockopen('127.0.0.1', $port, $code, $error, 0.2)); $i++) usleep(100000);
if (!$up) {
    test('bench web', fn() => skip('php -S did not start'));
    return;
}
fclose($up);

$ask   = fn(string $command) => preg_replace('/\e\[[\d;]*m/', '', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/terminal') . " $command 2>&1"));
$bench = fn(string $url) => $ask('bench web --url=' . escapeshellarg($url));

test('the site answers for itself and the probe is gone', function () use ($bench, $port) {
    $output = $bench("http://127.0.0.1:$port");
    contains(PHP_VERSION . ' / cli-server', $output);
    contains('opcache', $output);
    same([], glob(public_dir('/zf-probe-*')));
});

test('an address that is not this site says so', function () use ($bench) {
    contains('did not run the file', $bench('http://127.0.0.1:1'));
    contains('Which site?', $bench('ftp://x'));
    same([], glob(public_dir('/zf-probe-*')));
});

test('inspect ready says when the site runs without opcache', function () use ($ask, $port) {
    $output = $ask("inspect ready --url=http://127.0.0.1:$port");
    truthy((bool) preg_match('/^warn +opcache is (off|missing) on the site/m', $output), $output);
    contains('opcache: http://127.0.0.1:1 did not run the file', $ask('inspect ready --url=http://127.0.0.1:1'));
    contains('--url takes the whole address', $ask('inspect ready --url=example.com'));
    contains('add --url=', $ask('inspect ready'));
    same([], glob(public_dir('/zf-probe-*')));
});
