<?php

/**
 * php terminal tests run worker
 *
 * What differs under a long-running worker, where PHP runs on the CLI SAPI: request headers
 * and uploaded files. The worker itself is not started here.
 */

use zFramework\Core\Helpers\File;

define('ZF_WORKER', true);

$temporary = function (string $content): string {
    file_put_contents($path = tempnam(sys_get_temp_dir(), 'zf_test_up'), $content);
    Test::cleanup(fn() => @unlink($path));
    return $path;
};

$target = '/uploads/zf_test_' . getmypid();
Test::cleanup(fn() => @rrmdir(public_dir($target)));

test('the API middleware answers without getallheaders()', function () {
    unset($_SERVER['HTTP_AUTH_TOKEN']);
    same(true, (new App\Middlewares\API)->attempt());
});

test('File::upload() stores what the worker received', function () use ($temporary, $target) {
    $_FILES = [
        'one'  => ['name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => $temporary('one'), 'error' => 0, 'size' => 3],
        'many' => ['name' => ['b.txt', 'c.txt'], 'type' => ['text/plain', 'text/plain'], 'tmp_name' => [$temporary('two'), $temporary('three')], 'error' => [0, 0], 'size' => [3, 5]],
    ];

    $path = File::upload($target, $_FILES['one'], ['accept' => ['txt']]);
    same('one', file_get_contents(public_dir($path)));
    same(['two', 'three'], array_map(fn($path) => file_get_contents(public_dir($path)), File::upload($target, $_FILES['many'])));
});

test('a path the worker did not receive is refused', function () use ($temporary, $target) {
    $_FILES = [];
    $path   = $temporary('secret');
    same(false, File::upload($target, ['name' => 'x.txt', 'type' => '', 'tmp_name' => $path, 'error' => 0, 'size' => 6]));
    truthy(is_file($path), 'and stays where it was');
});

test('the request id: the one sent if it is fit for a log, one of our own otherwise, a new one for the next request', function () {
    $id = \zFramework\Core\RequestId::class;
    \zFramework\Run::resetState();
    $own = $id::get();
    truthy((bool) preg_match('/^[0-9a-f]{16}$/', $own), $own);
    same($own, $id::get(), 'the same for the whole request');

    try {
        foreach (['from-the-proxy_1' => true, "two\nlines-of-it" => false, 'short' => false, str_repeat('x', 65) => false] as $sent => $taken) {
            \zFramework\Run::resetState();
            $_SERVER['HTTP_X_REQUEST_ID'] = $sent;
            same($taken, $id::get() === $sent, json_encode($sent));
        }
        \zFramework\Run::resetState();
        $_SERVER['HTTP_X_REQUEST_ID'] = ['an', 'array'];
        same(16, strlen($id::get()));
    } finally {
        unset($_SERVER['HTTP_X_REQUEST_ID']);
        \zFramework\Run::resetState();
    }
});

test('an error page reaches the visitor through a buffer that was open under ours', function () {
    $config = $GLOBALS['framework_config'] ?? null;
    $routes = (new ReflectionClass(\zFramework\Run::class))->getProperty('bootRoutes');
    $table  = $routes->getValue();

    \zFramework\Core\Route::useCompiled([]);
    \zFramework\Core\Route::get('/zf-test-worker', fn() => throw new RuntimeException('zf-test-worker'));
    $routes->setValue(null, \zFramework\Core\Route::$routes);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI']    = '/zf-test-worker';

    try {
        foreach ([false => 'An unexpected error occurred', true => 'zf-test-worker'] as $debug => $expected) {
            $GLOBALS['framework_config'] = ['debug' => (bool) $debug, 'error' => ['logging' => false, 'stream' => false]] + (include BASE_PATH . '/config/framework.php');
            \zFramework\Core\Facades\Config::clearCache(); # read once per process: without this the lines above change nothing
            $level = ob_get_level();
            ob_start(); # not ours
            ob_start(); # worker.php's
            \zFramework\Run::handle();
            $body = (string) ob_get_clean();
            ob_end_clean();
            same($level, ob_get_level());
            contains($expected, $body);
            same($debug ? true : false, str_contains($body, 'zf-test-worker'), 'the message is for debug only');
            same(500, \zFramework\Core\Facades\Response::status());
            \zFramework\Run::resetState();
        }
    } finally {
        if ($config === null) unset($GLOBALS['framework_config']);
        else $GLOBALS['framework_config'] = $config;
        \zFramework\Core\Facades\Config::clearCache();
        $routes->setValue(null, $table);
    }
});

test('deferred work waits for the response, and still sees its request', function () {
    \zFramework\Run::resetState();
    $server  = $_SERVER;
    $ran     = [];
    $_SERVER = ['REMOTE_ADDR' => '192.0.2.7'] + $server;
    $_POST   = ['who' => 'ali'];

    \zFramework\Core\Facades\Defer::after(function () use (&$ran) { echo 'x'; $ran[] = ip() . ' ' . $_POST['who']; });
    \zFramework\Core\Facades\Queue::push([ZfTestDeferred::class, 'handle'], ['n' => 1]);
    \zFramework\Core\Facades\Defer::flush(); # the end of Run::handle(); the body is not sent yet
    same([[], null], [$ran, ZfTestDeferred::$got], 'nothing ran');

    $_SERVER = $_POST = [];
    ob_start();
    \zFramework\Run::resetState();
    same('', ob_get_clean(), 'what a job prints goes nowhere');
    same([['192.0.2.7 ali'], 1], [$ran, ZfTestDeferred::$got]);
    same([[], []], [$_SERVER, $_POST], 'and they are empty again');
    $_SERVER = $server;
});

test('a request that failed defers nothing in a worker either, except always', function () {
    $ran = [];
    \zFramework\Core\Facades\Defer::after(function () use (&$ran) { $ran[] = 'mail'; });
    \zFramework\Core\Facades\Defer::after(function () use (&$ran) { $ran[] = 'always'; }, always: true);
    \zFramework\Core\Facades\Defer::flush(true);
    \zFramework\Run::resetState();
    same(['always'], $ran);
});

class ZfTestDeferred
{
    public static ?int $got = null;
    public function handle(array $payload) { self::$got = $payload['n']; }
}
