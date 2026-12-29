<?php

/**
 * php terminal tests run worker
 *
 * What differs under RoadRunner, where PHP runs on the CLI SAPI: request headers
 * and uploaded files. The worker itself is not started here.
 */

use zFramework\Core\Helpers\File;

define('ZF_WORKER', true);

$upload = fn(string $name, string $path, int $error = UPLOAD_ERR_OK) => new class($name, $path, $error) {
    public function __construct(private string $name, private string $path, private int $error) {}
    public function getClientFilename() { return $this->name; }
    public function getClientMediaType() { return 'text/plain'; }
    public function getError() { return $this->error; }
    public function getSize() { return $this->error ? 0 : filesize($this->path); }
    public function getStream() { return $this->error ? throw new RuntimeException('no stream') : $this; }
    public function getMetadata($key) { return $key === 'uri' ? $this->path : null; }
};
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

test('uploads take the shape of $_FILES', function () use ($upload, $temporary) {
    $path  = $temporary('one');
    $files = File::fromPsr([
        'image'   => $upload('../a.txt', $path),
        'empty'   => $upload('', '', UPLOAD_ERR_NO_FILE),
        'gallery' => [$upload('b.txt', $path), $upload('c.txt', $path)],
    ]);

    same(['name' => 'a.txt', 'full_path' => '../a.txt', 'type' => 'text/plain', 'tmp_name' => $path, 'error' => 0, 'size' => 3], $files['image']);
    same(['', UPLOAD_ERR_NO_FILE], [$files['empty']['tmp_name'], $files['empty']['error']]);
    same(['b.txt', 'c.txt'], $files['gallery']['name']);
    same([$path, $path], $files['gallery']['tmp_name']);
});

test('File::upload() stores what the worker received', function () use ($upload, $temporary, $target) {
    $_FILES = File::fromPsr(['one' => $upload('a.txt', $temporary('one')), 'many' => [$upload('b.txt', $temporary('two')), $upload('c.txt', $temporary('three'))]]);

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
