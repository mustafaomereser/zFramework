<?php

namespace modules\Hookshot;

use zFramework\Core\Route;

/**
 * The route table, in the folders the page lists it in.
 */
class Routes
{
    /**
     * A folder is opened for a url segment that at least this many routes share, one
     * more inside another folder...
     */
    const FOLDER = 2;

    /**
     * ...and divided by its next segment only when it holds more than this.
     */
    const CROWDED = 12;

    /**
     * @return array ['path' => '', 'count' => int, 'routes' => [...], 'folders' => [the same again]]
     */
    public static function tree(): array
    {
        $routes = [];
        foreach (Route::$routes as $name => $route) {
            $url = '/' . trim((string) ($route['url'] ?? ''), '/');
            if ($url === '/hookshot' || str_starts_with($url, '/hookshot/')) continue;

            $method   = strtoupper($route['method'] ?: 'ANY');
            $routes[] = [
                'name'        => (string) $name,
                'method'      => $method,
                'url'         => $url,
                'csrf'        => !in_array($method, ['GET', 'ANY'], true) && empty($route['groups']['no-csrf']),
                # A form can only GET and POST; the rest travel as POST + _method.
                'spoofed'     => !in_array($method, ['GET', 'POST', 'ANY'], true),
                'middlewares' => array_map(fn($class) => is_string($class) ? $class : get_debug_type($class), $route['groups']['middlewares'][0] ?? []),
            ];
        }

        return self::folder('', $routes, 0);
    }

    private static function folder(string $path, array $routes, int $depth): array
    {
        $folder = ['path' => $path, 'count' => count($routes), 'routes' => [], 'folders' => []];

        if ($depth > 0 && count($routes) <= self::CROWDED) {
            $folder['routes'] = $routes;
            return $folder;
        }

        $groups = [];
        foreach ($routes as $key => $route) {
            $segment = explode('/', $route['url'])[$depth + 1] ?? '';
            if ($segment !== '' && $segment[0] !== '{') $groups[$segment][] = $key;
        }

        foreach ($groups as $segment => $keys) {
            # One that holds everything would only repeat the folder it is in.
            if (count($keys) < self::FOLDER + min(1, $depth) || ($depth > 0 && count($keys) === count($routes))) continue;
            $folder['folders'][] = self::folder("$path/$segment", array_intersect_key($routes, array_flip($keys)), $depth + 1);
            foreach ($keys as $key) unset($routes[$key]);
        }

        $folder['routes'] = array_values($routes);
        return $folder;
    }
}
