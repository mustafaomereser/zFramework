<?php

/**
 * php terminal tests run helpers
 *
 * The small surface everything leans on: back()'s referer guard, path
 * traversal in File, upload name policy, locale from Accept-Language,
 * string/date/size helpers, Config edge cases.
 */

use zFramework\Core\Facades\Lang;
use zFramework\Core\Facades\Str;
use zFramework\Core\Helpers\Date;
use zFramework\Core\Helpers\File;
use zFramework\Core\ResponseSignal;

test('config() answers the same from memory as from the file', function () {
    $ask = fn() => [config('app.lang'), config('app.none'), config('app.lang.deeper'), config('app..lang'), config('model.consts.created_at'), count(config('app.0')), count(config('app'))];
    \zFramework\Core\Facades\Config::clearCache();
    $cold = array_map(function ($key) {
        \zFramework\Core\Facades\Config::clearCache();
        $value = config($key);
        return is_array($value) ? count($value) : $value;
    }, ['app.lang', 'app.none', 'app.lang.deeper', 'app..lang', 'model.consts.created_at', 'app.0', 'app']);

    config('app');
    config('model');
    same($cold, $ask());
});

test('back() only follows a same-host referer', function () {
    $target = function (string $referer) {
        $_SERVER['HTTP_HOST']    = 'localhost';
        $_SERVER['HTTP_REFERER'] = $referer;
        try {
            back();
        } catch (ResponseSignal $e) {
            return $e->headers['Location'] ?? null;
        }
    };

    same('http://localhost/orders?p=2', $target('http://localhost/orders?p=2'));
    same('/', $target('https://attacker.example/phish'));
    same('/', $target('//attacker.example'));
    same('/orders', $target('/orders'));
});

test('File refuses to leave the public directory', function () {
    $outside = BASE_PATH . '/zf_test_outside.txt';
    file_put_contents($outside, 'x');
    Test::cleanup(fn() => @unlink($outside));

    same(false, File::delete('../zf_test_outside.txt'));
    truthy(file_exists($outside), 'the file above the webroot must survive');
    throws(ResponseSignal::class, fn() => File::download('../zf_test_outside.txt'));
});

test('server-executable upload names are refused', function () {
    truthy(File::executable('shell.php'));
    truthy(File::executable('x.php.jpg'), 'multi-extension handlers read every segment');
    truthy(File::executable('.htaccess'));
    falsy(File::executable('photo.jpg'));
});

test('Accept-Language cannot name a directory', function () {
    $locale = function (string $header) {
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $header;
        Lang::locale(null, false);
        return Lang::$locale;
    };

    same(config('app.lang'), $locale('..'));
    same(config('app.lang'), $locale('./'));
    same('tr', $locale('tr-TR,tr;q=0.9'));
});

test('a missing app.lang directory falls back once, without a cookie', function () {
    $app = config('app');
    Test::cleanup(fn() => \zFramework\Core\Facades\Config::clearCache());
    \zFramework\Core\Facades\Config::$caches['app'] = ['lang' => 'zz-none'] + $app;

    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'qq';
    $cookie = \zFramework\Core\Facades\Cookie::keyparse('lang');
    unset($_COOKIE[$cookie]);

    truthy(Lang::locale(null, false), 'recursed until the stack ran out');
    same(Lang::list()[0], Lang::$locale, 'the first language there is');
    falsy(isset($_COOKIE[$cookie]), 'the fallback wrote the cookie the caller declined');
});

test('the project\'s language file wins, the core fills only what it lacks', function () {
    $dir = BASE_PATH . '/resource/lang/zf_test_partial';
    @mkdir($dir, 0777, true);
    file_put_contents("$dir/errors.php", "<?php return ['file' => ['type' => 'BENIM {file_types}']];");
    $was = Lang::$locale;
    Test::cleanup(function () use ($dir, $was) {
        rrmdir($dir);
        Lang::locale($was, false);
    });
    Lang::locale('zf_test_partial', false);

    same('BENIM jpg', Lang::get('errors.file.type', ['file_types' => 'jpg']), 'an edited message is the one used');
    contains('expired', (string) Lang::get('errors.csrf.no-verify'), 'a key the project lacks comes from zFramework/Core/lang');
    same(null, Lang::get('lang.no-such-key'), 'application text has no core default - still null');
});

test('multibyte, timestamps and sizes behave at the edges', function () {
    same('çç', Str::limit('çç', 3));
    same('ççç...', Str::limit('ççççç', 3));
    same('1 minute', Date::timeago(time() - 90), 'an int is already a moment');
    same('1023.00B', File::humanFileSize(1023));
    same('1.00KB', File::humanFileSize(1024));
});

test('a missing config key is null at any depth', function () {
    same(null, config('push-notification.apps.zzz'));
    same(null, config('push-notification.apps.zzz.channel'));
    truthy(is_array(config('mail.from')), 'lists still come back whole');
});

test('images open by content, keep transparency and fail soft', function () {
    if (!function_exists('imagecreatetruecolor')) return skip('no GD');

    $dir = public_dir('/zf_test_images');
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    Test::cleanup(fn() => rrmdir($dir));

    $im = imagecreatetruecolor(200, 100);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagefilledrectangle($im, 50, 25, 150, 75, imagecolorallocate($im, 255, 0, 0));
    imagepng($im, "$dir/t.png");
    imagepng($im, "$dir/png-named.webp");
    imagejpeg($im, "$dir/p.jpg");
    imagegif($im, "$dir/g.gif");
    file_put_contents("$dir/broken.png", 'not an image');

    $png = File::resizeImage('/zf_test_images/t.png', ['width' => 50, 'height' => 50, 'desired_sizes' => false]);
    truthy($png, 'imagepng(..., 100) threw a ValueError');
    $out = imagecreatefrompng(public_dir($png));
    same([50, 25], [imagesx($out), imagesy($out)], 'aspect kept, whole pixels');
    same(127, (imagecolorat($out, 0, 0) >> 24) & 0x7F, 'the transparent corner stays transparent');

    truthy(File::resizeImage('/zf_test_images/png-named.webp', ['width' => 40, 'height' => 40]), 'a PNG called .webp');
    truthy(File::resizeImage('/zf_test_images/g.gif', ['width' => 20, 'height' => 20]), 'imagegif() takes no quality');
    $gif = File::convertImage('/zf_test_images/t.png', 'gif');
    $out = imagecreatefromgif(public_dir($gif));
    same(imagecolortransparent($out), imagecolorat($out, 0, 0), 'a transparent corner is the GIF transparent colour, not black');
    $middle = imagecolorsforindex($out, imagecolorat($out, 100, 50));
    truthy($middle['red'] > 240 && $middle['green'] < 15, 'and what was drawn stays: ' . json_encode($middle));
    $out = imagecreatefromgif(public_dir(File::convertImage('/zf_test_images/p.jpg', 'gif')));
    same(-1, imagecolortransparent($out), 'an opaque image gets no transparent colour');

    mkdir("$dir/t.png.d");
    copy("$dir/t.png", "$dir/t.png.d/t.png");
    same('/zf_test_images/t.png.d/x.png', File::resizeImage('/zf_test_images/t.png.d/t.png', ['width' => 10, 'height' => 10], 'x'), 'the name is replaced in the file, not in the directories');
    same('/zf_test_images/t.png.d/t-10x10.png', File::resizeImage('/zf_test_images/t.png.d/t.png', ['width' => 10, 'height' => 10]));
    same(false, File::resizeImage('/zf_test_images/broken.png'));

    $jpg = File::convertImage('/zf_test_images/t.png', 'jpg');
    truthy($jpg);
    same(0xFFFFFF, imagecolorat(imagecreatefromjpeg(public_dir($jpg)), 0, 0), 'transparency onto JPEG is white, not black');
    truthy(File::convertImage('/zf_test_images/p.jpg', 'webp'));
    truthy(File::convertImage('/zf_test_images/t.png', 'bmp'));
    same(false, File::convertImage('/zf_test_images/t.png', 'xyz'));
});

test('abort() as JSON carries the pending alerts', function () {
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    Test::cleanup(function () {
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        \zFramework\Core\Facades\Alerts::unset();
    });

    \zFramework\Core\Facades\Alerts::danger('zf-test-alert');
    try {
        abort(400, 'nope');
    } catch (ResponseSignal $e) {
        $body = json_decode($e->body, true);
    }

    same('nope', $body['message'] ?? null);
    same(['danger', 'zf-test-alert'], array_values($body['alerts'] ?? [])[0] ?? null);
    falsy($e->navigates(), 'an abort consumes the alerts');
});

test('Defer closes the connection under LiteSpeed too, before the jobs run', function () {
    # CLI has neither finish function. This file runs in its own process, so a
    # stand-in for LSAPI's can be declared here without leaking anywhere.
    if (function_exists('litespeed_finish_request')) return skip('a real LSAPI is loaded');
    $GLOBALS['zf_defer_order'] = [];
    eval('function litespeed_finish_request() { $GLOBALS["zf_defer_order"][] = "released"; return true; }');

    \zFramework\Core\Facades\Defer::flushRequestState();
    \zFramework\Core\Facades\Defer::after(function () { $GLOBALS['zf_defer_order'][] = 'job'; }, 'zf-test');
    \zFramework\Core\Facades\Defer::flush();

    same(['released', 'job'], $GLOBALS['zf_defer_order'], 'checking fastcgi_finish_request() alone kept LiteSpeed visitors waiting for the job');
});

test('a pagination strip is short, steady and hides no single page', function () {
    $pages = fn(int $count, int $current, string $view = 'layouts.pagination.default') => \zFramework\Core\Helpers\_Array::pages($count, $current, '?page=MARK&q=1', 'MARK', $view);
    $draw  = fn(array $pages) => implode(' ', array_map(fn($page) => $page['type'] === 'dot' ? '...' : ($page['current'] ? "[$page[page]]" : $page['page']), $pages));

    same('1 ... 48 49 [50] 51 52 ... 414', $draw($pages(414, 50)));
    same('[1] 2 3 4 5 6 7 ... 414', $draw($pages(414, 1)));
    same('1 2 3 4 [5] 6 7 ... 414', $draw($pages(414, 5)));
    same('1 ... 4 5 [6] 7 8 ... 414', $draw($pages(414, 6)));
    same('1 ... 408 409 [410] 411 412 413 414', $draw($pages(414, 410)));
    same('?page=49&q=1', $pages(414, 50)[49]['url']);

    for ($count = 0; $count <= 60; $count++) for ($current = 1; $current <= max(1, $count); $current++) {
        $strip = $pages($count, $current);
        $shown = array_column(array_filter($strip, fn($page) => $page['type'] === 'page'), 'page');

        if (count($strip) !== ($count > 15 ? 9 : $count)) return same("$count/$current", $draw($strip), 'the strip changed its length');
        if ($count && (!in_array(1, $shown) || !in_array($count, $shown) || !in_array($current, $shown))) return same("$count/$current", $draw($strip), 'first, last or current is missing');

        $last = 0;
        foreach ($strip as $key => $page) {
            if ($page['type'] === 'dot') { $gap = true; continue; }
            if ($key !== $page['page'] || ($page['page'] - $last > 1) !== isset($gap) || (isset($gap) && $page['page'] - $last < 3)) return same("$count/$current", $draw($strip), 'a gap is wrong');
            $last = $page['page'];
            unset($gap);
        }
    }

    same(range(1, 414), array_column($pages(414, 50, 'app.my-pagination'), 'page'), 'a view of your own still gets the whole list');
});

test('an array pages through the shipped view like a table does', function () {
    \zFramework\Run::bootViews();
    $_REQUEST['page'] = $_GET['page'] = 50;
    $html = \zFramework\Core\Helpers\_Array::paginate(range(1, 8280))['links']();
    unset($_REQUEST['page'], $_GET['page']);

    same(13, substr_count($html, 'page-link'), 'four arrows, seven pages and two gaps');
    same(2, substr_count($html, '…'));
    contains('page=414', $html);
    same(false, str_contains($html, 'Warning'));
});

test('Crypter writes the bytes it always wrote', function () {
    $Crypter = \zFramework\Core\Crypter::class;
    $old = [$Crypter::$key, $Crypter::$salt];
    Test::cleanup(function () use ($Crypter, $old) { [$Crypter::$key, $Crypter::$salt] = $old; });

    # The formula cookies and tokens already out there were written with.
    $formula = function (string $text, string $key, string $salt): string {
        $out = '';
        for ($i = 0; $i < strlen($text); $i++) $out .= chr((ord($text[$i]) + ord($key[($i + 1) % strlen($key)])) % 256);
        return base64_encode($out) . $salt;
    };

    mt_srand(7);
    foreach (['k', 'anahtar', random_bytes(33)] as $key) {
        [$Crypter::$key, $Crypter::$salt] = [$key, '=tuz'];
        for ($length = 0; $length <= 90; $length++) {
            $text = '';
            for ($i = 0; $i < $length; $i++) $text .= chr(mt_rand(0, 255));
            if ($Crypter::encode($text) !== $formula($text, $key, '=tuz') || $Crypter::decode($Crypter::encode($text)) !== $text) return same(bin2hex($text), 'differs', 'key ' . bin2hex($key));
        }
    }
    same('Şifre|1|ğ', $Crypter::decode($Crypter::encode('Şifre|1|ğ')));
});

test('a request that failed drops what it deferred, except always', function () {
    $ran = [];
    foreach ([false, true] as $failed) {
        \zFramework\Core\Facades\Defer::flushRequestState();
        \zFramework\Core\Facades\Defer::after(function () use (&$ran, $failed) { $ran[] = $failed ? 'failed' : 'fine'; });
        \zFramework\Core\Facades\Defer::after(function () use (&$ran) { $ran[] = 'always'; }, always: true);
        \zFramework\Core\Facades\Defer::flush($failed);
    }
    \zFramework\Core\Facades\Defer::flushRequestState();
    same(['fine', 'always', 'always'], $ran);
});

test('a log line is one line, and ends in the request id', function () {
    $file = FRAMEWORK_PATH . '/storage/logs/' . date('Y-m-d') . '.log';
    $size = is_file($file) ? filesize($file) : 0;
    \zFramework\Core\RequestId::set('zf-test-request');
    \zFramework\Core\Facades\Log::error("zf-test\nline", ['n' => 1]);
    \zFramework\Core\RequestId::set(null);

    $log = (string) file_get_contents($file);
    file_put_contents($file, substr($log, 0, $size));
    contains('ERROR: zf-test line {"n":1} request=zf-test-request' . PHP_EOL, substr($log, $size));
});
