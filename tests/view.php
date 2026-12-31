<?php

/**
 * php terminal tests run view
 *
 * The template engine in isolation: its own view/cache directories under
 * storage, its own settings - the application's views are never touched.
 * Settings are restored in cleanup so nothing leaks into other tests.
 */

use zFramework\Core\View;

$tmp = FRAMEWORK_PATH . '/storage/zf_test_views';
foreach (["$tmp/views/t", "$tmp/cache"] as $dir) if (!is_dir($dir)) mkdir($dir, 0777, true);

$oldConfig = View::$config ?? null;
Test::cleanup(function () use ($tmp, $oldConfig) {
    rrmdir($tmp);
    if ($oldConfig !== null) View::setSettings($oldConfig);
});

View::setSettings(['dir' => "$tmp/views", 'caches' => "$tmp/cache", 'suffix' => '', 'caching' => true, 'minify' => true]);
View::directive('pages', fn($x) => '<?php if (true): ?>');

$write = fn(string $name, string $body) => file_put_contents("$tmp/views/t/$name.php", $body);

test('layout, sections and nested view() keep their own context', function () use ($write) {
    $write('main', "<html><title>@yield('title')</title><body>@yield('body')</body></html>");
    $write('card', "<h2>@yield('title', 'Card default')</h2>");
    $write('page', "@extends('t.main')\n@section('title', 'Outer')\n@section('body')\nPAGE <?= view('t.card') ?>\n@endsection");

    $out = View::view('t.page');
    contains('<title>Outer</title>', $out);
    contains('<h2>Card default</h2>', $out, "the inner view must not inherit the outer 'title' section");
    same(trim($out), trim(View::view('t.page')), 'cache hit renders the same');
});

test('a view that is not there leaves nothing in the cache', function () use ($tmp) {
    same('', trim(@View::view('t.nowhere')));
    same([], glob("$tmp/cache/*nowhere*"));
});

test('a page that extends a layout ends where the layout does', function () use ($write) {
    $write('endlayout', "<html>@yield('body')</html>\n");
    $write('endpage', "@extends('t.endlayout')\n\n@section('body')\n<b>x</b>\n@endsection\n\n");
    foreach (['compiled', 'cached'] as $how) truthy(str_ends_with(View::view('t.endpage'), '</html>'), $how);
});

test('a bind added after the page was cached still reaches it', function () use ($write) {
    $write('bound', "<i><?= \$late ?? 'none' ?></i>");
    contains('<i>none</i>', View::view('t.bound'));

    View::bind('t.bound', fn() => ['late' => 'yes']);
    Test::cleanup(function () {
        unset(View::$binds['t.bound']);
    });
    contains('<i>yes</i>', View::view('t.bound'), 'the cached page ignored a bind its manifest did not list');
});

test('abort() inside a template discards the partial output', function () use ($write) {
    $write('boom', "<b>PARTIAL</b>@php abort(404, 'nope') @endphp AFTER");

    $level = ob_get_level();
    ob_start();
    throws(\zFramework\Core\ResponseSignal::class, fn() => View::view('t.boom'));
    $left = ob_get_clean();

    same($level, ob_get_level(), 'no buffer left open');
    falsy(str_contains((string) $left, 'PARTIAL'), 'half a page leaked in front of the response');
});

test('minify keeps script line breaks and quoted attributes', function () use ($write) {
    $write('js', "<script>\nlet a = 1\nlet b = 2\n</script><p title=\"two  spaces\">  x  </p>");

    # A debug compile skips minify on purpose - turn it off for this one render.
    $debug = $GLOBALS['framework_config']['debug'] ?? null;
    $GLOBALS['framework_config']['debug'] = false;
    \zFramework\Core\Facades\Config::clearCache();
    try {
        $out = View::view('t.js');
    } finally {
        $GLOBALS['framework_config']['debug'] = $debug;
        \zFramework\Core\Facades\Config::clearCache();
    }
    contains("let a=1\nlet b=2", $out, 'ASI-reliant javascript must survive');
    contains('title="two  spaces"', $out, 'attribute values are untouchable');
    contains('<p title="two  spaces"> x </p>', $out, 'plain html still shrinks');
});

test('an email address is not a directive, @@ escapes one', function () use ($write) {
    $write('at', "mail support@elsewhere.com | @@if(x) | @pagesdev | @pages ok @endif");

    $out = trim(View::view('t.at'));
    contains('support@elsewhere.com', $out);
    contains('@if(x)', $out);
    contains('@pagesdev', $out, '@pages must not eat the front of another word');
    contains('ok', $out);
});

test('compiled files are written atomically', function () use ($tmp) {
    same([], (array) glob("$tmp/cache/*.tmp"), 'no temp files left behind');
    truthy(is_file("$tmp/cache/t.js.manifest.php"), 'manifest exists');
});

test('an edited template is compiled again, unless auto-check is off', function () use ($write, $tmp) {
    $write('edit', 'one');
    same('one', trim(View::view('t.edit')));

    $write('edit', 'two');
    touch("$tmp/views/t/edit.php", time() + 5);
    clearstatcache();
    same('two', trim(View::view('t.edit')), 'the edit was not noticed');

    $config = View::$config;
    View::setSettings(['auto-check' => false] + $config);
    try {
        $write('edit', 'three');
        touch("$tmp/views/t/edit.php", time() + 10);
        clearstatcache();
        same('two', trim(View::view('t.edit')), 'auto-check off still looked at the template');
        View::clearCache();
        same('three', trim(View::view('t.edit')), 'clearing the cache did not bring the edit');
    } finally {
        View::setSettings($config);
    }
});

test('a broken manifest is compiled over, an old json one is removed', function () use ($write, $tmp) {
    $write('old', 'x');
    file_put_contents("$tmp/cache/t.old.manifest.json", '{}');
    file_put_contents("$tmp/cache/t.old.manifest.php", '<?php return 5;');
    same('x', trim(View::view('t.old')));
    falsy(is_file("$tmp/cache/t.old.manifest.json"), 'the json manifest stayed behind');
    truthy(is_array(include("$tmp/cache/t.old.manifest.php")), 'the manifest was not rewritten');
});

test('a cache file cut short is written again, not a 500 until it is deleted', function () use ($write, $tmp) {
    $write('cut', '<b>{{ $name }}</b>');
    same('<b>ali</b>', trim(View::view('t.cut', ['name' => 'ali'])));

    foreach (['t.cut.compiled.php' => ['<b><?php if (', ''], 't.cut.manifest.php' => ['<?php return [', '', '<?php return 5;']] as $file => $broken) foreach ($broken as $content) {
        truthy(is_file("$tmp/cache/$file"), $file);
        file_put_contents("$tmp/cache/$file", $content);
        same('<b>ali</b>', trim(View::view('t.cut', ['name' => 'ali'])), "$file: $content");
        truthy(strlen(file_get_contents("$tmp/cache/$file")) > 16, "$file was not written again");
    }

    $write('wrong', '<?php if (?>');
    foreach ([1, 2] as $time) throws(\ParseError::class, fn() => View::view('t.wrong'));
});
