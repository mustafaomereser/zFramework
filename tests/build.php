<?php

/**
 * php terminal tests run build
 *
 * `php terminal build` on a copy of this project: the pages answer the same with it,
 * an error still names the source file, and nothing depends on it being there or whole.
 */

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/zf_test_build_' . getmypid();
$copy = function (string $from, string $to) use (&$copy) {
    if (is_file($from)) return copy($from, $to);
    @mkdir($to, 0777, true);
    foreach (scandir($from) as $name) if ($name[0] !== '.' && $name !== 'uploads') $copy("$from/$name", "$to/$name");
};

mkdir("$root/zFramework", 0777, true);
foreach (['App', 'config', 'database', 'route', 'resource', 'modules', 'public_html', 'terminal', 'zFramework/Core', 'zFramework/Kernel', 'zFramework/modules', 'zFramework/bootstrap.php', 'zFramework/run.php'] as $item)
    if (file_exists(BASE_PATH . "/$item")) $copy(BASE_PATH . "/$item", "$root/$item");

mkdir("$root/zFramework/vendor");
file_put_contents("$root/zFramework/vendor/autoload.php", '<?php require_once ' . var_export(FRAMEWORK_PATH . '/vendor/autoload.php', true) . ';');

@mkdir("$root/route/dynamic", 0777, true);
file_put_contents("$root/route/dynamic/zf_test.php", '<?php
use zFramework\Core\Route;
Route::get("/zf-test/build", fn() => zFramework\Core\Facades\Response::json(["built" => (bool) zFramework\Run::$build, "modules" => array_column(zFramework\Run::$modules, "module"), "own" => count(array_filter(get_included_files(), fn($f) => str_ends_with(strtr($f, "\\\\", "/"), "zFramework/Core/Route.php")))]));
Route::get("/zf-test/idle", fn() => zFramework\Core\Facades\Response::json(["loaded" => array_values(array_filter(["Facades\\DB", "Facades\\Redis", "Facades\\Mail", "Facades\\Queue", "Facades\\Log", "Facades\\Pusher", "RequestId"], fn($class) => class_exists("zFramework\\Core\\$class", false)))]));
Route::get("/zf-test/error", fn() => view("zf_loop"));
');

file_put_contents("$root/resource/views/zf_loop.php", "@include('zf_loop')");

$debug = function (bool $on) use ($root) {
    $file = "$root/config/framework.php";
    file_put_contents($file, preg_replace("/'debug'(\s*)=>\s*\w+/", "'debug'\$1=> " . ($on ? 'true' : 'false'), file_get_contents($file), 1, $count));
    same(1, $count, 'config/framework.php has a debug key');
};
# From the copy's own directory: `terminal` includes a relative path, and from here
# it would find this project instead.
$terminal = function (string $command) use ($root): string {
    chdir($root);
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . " terminal $command 2>&1");
    chdir(BASE_PATH);
    return $output;
};
$build    = "$root/zFramework/build/" . FRAMEWORK_VERSION . '.php';

$port   = random_int(41000, 48000);
$null   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$server = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-S', "127.0.0.1:$port", '-t', "$root/public_html", "$root/public_html/index.php"], [['pipe', 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes, $root, null, ['bypass_shell' => true]);

Test::cleanup(function () use ($server, $root) {
    proc_terminate($server);
    proc_close($server);
    rrmdir($root);
});

for ($try = 0; $try < 100 && !($up = @fsockopen('127.0.0.1', $port, $code, $message, 0.1)); $try++) usleep(50000);
if ($up) fclose($up);

$get = function (string $url) use ($port): array {
    $curl = curl_init("http://127.0.0.1:$port$url");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    $body = (string) curl_exec($curl);
    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
};
$probe = fn(): array => json_decode($get('/zf-test/build')[1], true) ?? [];

test('a page that asks for nothing loads nothing for it', function () use ($get) {
    same([], json_decode($get('/zf-test/idle')[1], true)['loaded'] ?? null);
});

test('a request runs on the build, with the same modules', function () use ($terminal, $probe, $debug, $build) {
    $debug(true);
    $before = $probe();
    same(false, $before['built']);

    $output = $terminal('build');
    truthy(is_file($build), $output);

    $after = $probe();
    same(true, $after['built']);
    same(0, $after['own'], 'Route.php was still included');
    same($before['modules'], $after['modules']);
});

test('a line of the build is a line of its source', function () use ($build, $root) {
    $lines = include substr($build, 0, -4) . '.map.php';
    $lines = $lines['lines'];
    $seen  = 0;

    foreach (file($build) as $number => $text) {
        if (!preg_match('/^\s*(?:(?:public|protected|private|static) )*function (?!zf_build)\w+/', $text, $function)) continue;
        $from = null;
        foreach ($lines as $start => $file) if ($start <= $number + 1) $from = [$file, $number + 1 - $start];
        contains(trim($function[0]), file("$root/$from[0]")[$from[1]] ?? '', "$from[0]:$from[1]");
        $seen++;
    }
    truthy($seen > 150, "$seen functions");
    falsy(str_contains(file_get_contents($build), $root), 'a path of this machine is in the build');
});

test('an error in the build is reported at its source', function () use ($get, $probe) {
    truthy($probe()['built']);
    [$status, $body] = $get('/zf-test/error');
    same(500, $status);
    $body = str_replace('\/', '/', $body);
    contains('Core/View.php', $body);
    falsy(str_contains($body, 'build/' . FRAMEWORK_VERSION), $body);
});

test('with debug on a stale build is passed over, with debug off nothing checks', function () use ($root, $probe, $debug, $terminal) {
    file_put_contents("$root/zFramework/Core/Route.php", "\n# changed\n", FILE_APPEND);
    same(false, $probe()['built']);
    contains('older than its sources', $terminal('inspect ready'));

    $debug(false);
    same(true, $probe()['built']);
    $debug(true);
    $terminal('build');
    same(true, $probe()['built']);

    mkdir("$root/modules/Zfnew");
    same(false, $probe()['built'], 'a module was added');
    rmdir("$root/modules/Zfnew");
    same(true, $probe()['built']);
});

test('a build cut short is as good as none', function () use ($build, $probe, $debug) {
    $debug(false);
    $whole = file_get_contents($build);
    foreach ([substr($whole, 0, (int) (strlen($whole) / 2)), ''] as $broken) {
        file_put_contents($build, $broken);
        same(false, $probe()['built'] ?? null);
    }
    file_put_contents($build, $whole);
    same(true, $probe()['built']);
});

test('a page that answers differently takes the build away', function () use ($build, $terminal, $debug) {
    $output = $terminal('build /zf-test/build');
    contains('was removed', $output);
    falsy(is_file($build));

    $debug(true);
    $terminal('build');
    truthy(is_file($build));
    contains('Core/Route.php:1', $terminal('build where ' . array_search('zFramework/Core/Route.php', (include substr($build, 0, -4) . '.map.php')['lines'])));
    contains('Removed', $terminal('build clear'));
    falsy(is_file($build));
});
