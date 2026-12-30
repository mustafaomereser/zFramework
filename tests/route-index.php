<?php

/**
 * php terminal tests run route-index
 *
 * Matching goes through an index grouped by the first segment. Which route wins
 * must not depend on it: the first one defined does.
 */

use zFramework\Core\Route;

$called = (new ReflectionClass(Route::class))->getProperty('calledRoute');
$routes = (new ReflectionClass(Route::class))->getProperty('routes');
$match  = function (array $define, string $uri) use ($called): ?string {
    Route::useCompiled([]);
    foreach ($define as $url) Route::get($url, ['Controller', $url]);
    $called->setValue(null, null);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI']    = $uri;
    Route::match();
    $result = $called->getValue();
    $called->setValue(null, null);
    return $result['callback'][1] ?? null;
};

test('the first definition wins, across groups', function () use ($match) {
    same('/{lang}/{id}', $match(['/{lang}/{id}', '/posts/{id}'], '/posts/5'));
    same('/posts/{id}', $match(['/posts/{id}', '/{lang}/{id}'], '/posts/5'));
    same('/{lang}/{id}', $match(['/posts/{id}', '/{lang}/{id}'], '/tr/5'));
    same('/{page}', $match(['/{page}', '/about'], '/about'));
    same('/about', $match(['/about', '/{page}'], '/about'));
    same('/posts/{id}', $match(['/a/{x}', '/posts/{id}'], '/posts/5'));
    same(null, $match(['/a/{x}'], '/b/5'));
});

test('optional and typed parameters still pass a request on', function () use ($match) {
    same('/{?lang}', $match(['/{?lang}'], '/tr'));
    same('/posts/{?page}', $match(['/posts/{?page}'], '/posts'));
    same('/posts/{slug}', $match(['/posts/{id:int}', '/posts/{slug}'], '/posts/hello'));
});

test('an index cached in the old shape is built again', function () use ($routes) {
    Route::useCompiled([]);
    Route::get('/posts/{id}', ['Controller', 'show']);
    Route::useCompiled($routes->getValue(), ['static' => [], 'dynamic' => [0 => 0]]);
    same(null, Route::currentIndex());
});

test('a generated file cut short reads as nothing, not as a ParseError', function () {
    $file = FRAMEWORK_PATH . '/storage/zf_test_cached.php';
    Test::cleanup(fn() => @unlink($file));

    foreach (["<?php\nreturn ['routes' => [" => null, "<?php return ['a' => 1];" => ['a' => 1]] as $content => $expected) {
        file_put_contents($file, $content);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
        same($expected, \zFramework\Run::cached($file));
    }
    unlink($file);
    falsy(\zFramework\Run::cached($file));
});
