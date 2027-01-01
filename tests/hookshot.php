<?php

/**
 * php terminal tests run hookshot
 *
 * The route list of /hookshot: folders by url, and a page a worker can draw twice.
 */

use modules\Hookshot\Controllers\HookshotController;
use modules\Hookshot\Routes;
use zFramework\Core\Route;

if (!is_dir(BASE_PATH . '/modules/Hookshot')) {
    test('hookshot', fn() => skip('the module is deleted'));
    return;
}

$with = function (array $routes, \Closure $then) {
    $saved = Route::$routes;
    Route::$routes = [];
    foreach ($routes as $name => [$method, $url, $groups]) Route::$routes[$name] = ['method' => $method, 'url' => $url, 'groups' => $groups];
    try {
        return $then();
    } finally {
        Route::$routes = $saved;
    }
};

test('routes that share a segment share a folder, a lone one does not get its own', function () use ($with) {
    $tree = $with([
        'home'  => ['GET', '/', []],
        'a'     => ['GET', '/posts', []],
        'b'     => ['DELETE', '/posts/{id}', []],
        'about' => ['', '/about', []],
        'tool'  => ['GET', '/hookshot', []],
    ], fn() => Routes::tree());

    same(4, $tree['count'], 'its own routes are not listed');
    same(['/posts'], array_column($tree['folders'], 'path'));
    same(['/posts', '/posts/{id}'], array_column($tree['folders'][0]['routes'], 'url'));
    same(['/', '/about'], array_column($tree['routes'], 'url'));
    same('ANY', $tree['routes'][1]['method']);
});

test('a crowded folder is divided by its next segment, and no route is lost', function () use ($with) {
    $routes = ['one' => ['GET', '/admin/lonely', []]];
    foreach (['posts', 'users', 'tags'] as $part) for ($i = 0; $i < 5; $i++) $routes["$part$i"] = ['GET', "/admin/$part/$i", []];

    $admin = $with($routes, fn() => Routes::tree())['folders'][0];
    same(['/admin/posts', '/admin/users', '/admin/tags'], array_column($admin['folders'], 'path'));
    same(16, count($admin['routes']) + array_sum(array_map(fn($folder) => count($folder['routes']), $admin['folders'])));
});

test('a token is added only where one is asked for', function () use ($with) {
    $routes = $with(['get' => ['GET', '/a', []], 'put' => ['PUT', '/b', []], 'api' => ['POST', '/c', ['no-csrf' => true]]], fn() => Routes::tree())['routes'];
    same([false, true, false], array_column($routes, 'csrf'));
    same([false, true, false], array_column($routes, 'spoofed'));
});

test('the page is drawn twice in one process, as a worker does', function () use ($with) {
    foreach ([1, 2] as $time) contains('/posts/{id}', (string) $with(['a' => ['GET', '/posts/{id}', []]], fn() => (new HookshotController)->index()), "time $time");
});
