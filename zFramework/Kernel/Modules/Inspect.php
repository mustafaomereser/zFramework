<?php

namespace zFramework\Kernel\Modules;

use zFramework\Core\Facades\Config;
use zFramework\Core\Route as RouteFacade;
use zFramework\Kernel\Terminal;
use zFramework\Run;

/**
 * What a developer would otherwise open five places to see: the last errors, the
 * migrations that have not run, the queries in a loop, and how the tables hang
 * together. Reads only - nothing here changes the database or a file.
 */
class Inspect
{
    /**
     * Error reports older than this are history, not something to look at now.
     */
    private const RECENT = 86400;

    /**
     * How many different errors are listed.
     */
    private const ERRORS = 20;

    /**
     * Relation methods of Traits\DB\RelationShips and Traits\Mongo\RelationShips,
     * whose first argument is the related class.
     */
    private const RELATIONS = 'hasMany|hasOne|belongsTo|belongsToMany|hasManyThrough|hasOneThrough|morphMany|morphOne|morphToMany|findRelation';

    public static function begin($methods)
    {
        if (!in_array(@Terminal::$commands[1], $methods)) return Terminal::text('[color=red]You must select in method list: ' . implode(', ', $methods) . '[/color]');
        self::{Terminal::$commands[1]}();
    }

    /**
     * Description: Recent errors, migrations that have not run, queries in a loop.
     * Usage: php terminal inspect status [--json]
     * @param --json (optional) one line of JSON, for a program
     */
    public static function status()
    {
        $status = [
            'lang'       => Config::get('app.lang'),
            'errors'     => self::errors(),
            'migrations' => Db::pending(),
            'queries'    => self::queries(),
        ];

        if (self::json($status)) return;

        Terminal::text('[color=' . ($status['errors'] ? 'red' : 'green') . ']' . count($status['errors']) . ' error(s) in the last day[/color]');
        foreach ($status['errors'] as $error) {
            Terminal::text("[color=red]-> {$error['class']}[/color] {$error['message']}");
            Terminal::text("[color=dark-gray]   {$error['where']}  {$error['url']}  x{$error['count']}  inspect error {$error['id']}[/color]");
        }

        $waiting = false;
        foreach ($status['migrations'] as $connection => $state) {
            if ($state['error']) {
                Terminal::text("\n[color=red]`$connection`: {$state['error']}[/color]");
                $waiting = true;
                continue;
            }

            foreach (['create' => 'creates', 'add' => 'adds', 'change' => 'changes', 'index' => 'indexes', 'drop' => 'asks to drop, data included (--no-ask does not ask)'] as $kind => $label) if ($state[$kind]) {
                $waiting = true;
                Terminal::text("\n[color=" . ($kind === 'drop' ? 'red' : 'yellow') . "]`$connection`: db migrate {$label}[/color]");
                foreach ($state[$kind] as $item) Terminal::text("-> $item");
            }
        }
        if (!$waiting) Terminal::text("\n[color=green]No migration is waiting.[/color]");

        if ($status['queries']) {
            Terminal::text("\n[color=yellow]Queries repeated in one request[/color]");
            foreach ($status['queries'] as $query) Terminal::text("-> {$query['times']}x {$query['source']} [color=dark-gray]{$query['url']} {$query['total_ms']} ms[/color]");
        }
    }

    /**
     * Description: One error report as text, without its page.
     * Usage: php terminal inspect error {id}
     * @param {id} the name of a file under error_logs, as `inspect status` prints it
     */
    public static function error()
    {
        $file = ERROR_LOG_DIR . '/' . basename((string) @Terminal::$commands[2]);
        if (!@Terminal::$commands[2] || !is_file($file)) return Terminal::text('[color=red]No such report. `php terminal inspect status` lists them.[/color]');

        [$count, $last] = self::counted($file);
        echo self::reportText($file) . PHP_EOL . ($count > 1 ? "\nHappened $count times, last $last.\n" : '');
    }

    /**
     * Description: What to look at before this goes live. Changes nothing.
     * Usage: php terminal inspect ready [--url=https://example.com] [--json]
     * @param --url (optional) the site, to ask whether its own php runs with opcache
     * @param --json (optional) one line of JSON, for a program
     */
    public static function ready()
    {
        $checks = self::checks();
        if (self::json($checks)) return;

        $colors = ['ok' => 'green', 'warn' => 'yellow', 'fail' => 'red'];
        foreach ($checks as $check) {
            Terminal::text("[color={$colors[$check['state']]}]" . str_pad($check['state'], 5) . "[/color] {$check['title']}");
            if ($check['state'] !== 'ok' && $check['hint']) Terminal::text("      [color=dark-gray]{$check['hint']}[/color]");
        }

        $states = array_count_values(array_column($checks, 'state'));
        Terminal::text("\n" . (($states['fail'] ?? 0)
            ? "[color=red]Not ready: {$states['fail']} to fix, " . ($states['warn'] ?? 0) . ' to look at.[/color]'
            : (($states['warn'] ?? 0) ? "[color=yellow]Nothing stops it, {$states['warn']} to look at.[/color]" : '[color=green]Ready.[/color]')));
        if (!isset(Terminal::$parameters['--url'])) Terminal::text('[color=dark-gray]Whether the site runs with opcache is not looked at: add --url=https://example.com[/color]');
    }

    /**
     * Description: The tables, how big they are, what points at what, what is wrong where.
     * Usage: php terminal inspect map [--json]
     * @param --json (optional) one line of JSON, for a program
     */
    public static function map()
    {
        $map = self::tables();
        if (self::json($map)) return;

        foreach ($map['tables'] as $table) {
            $near = [];
            foreach ($map['relations'] as [$from, $to]) if ($from === $table['name']) $near[] = $to;
            Terminal::text('[color=' . ($table['errors'] ? 'red' : ($table['repeats'] || $table['pending'] ? 'yellow' : 'green')) . ']' . str_pad($table['name'], 32) . '[/color] ' . str_pad(number_format($table['rows']), 12, ' ', STR_PAD_LEFT) . '' . ($near ? ' [color=dark-gray]' . implode(', ', $near) . '[/color]' : ''));
        }
    }

    /**
     * @return bool Whether --json was asked, and answered.
     */
    private static function json(array $data): bool
    {
        if (!in_array('--json', Terminal::$parameters)) return false;

        # On a line of its own: the terminal prints blank lines first, and a notice
        # may come before it.
        echo PHP_EOL . 'json:' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL;
        return true;
    }

    /**
     * The errors of the last day, the same one once, newest first.
     */
    private static function errors(): array
    {
        $files = [];
        foreach (glob(ERROR_LOG_DIR . '/*.{html,txt}', GLOB_BRACE) ?: [] as $file) if (($at = @filemtime($file)) > time() - self::RECENT) $files[$file] = $at;
        arsort($files);

        $errors = [];
        foreach (array_slice($files, 0, 300, true) as $file => $at) {
            $error = self::report($file);
            $key   = $error['class'] . '|' . $error['where'] . '|' . preg_replace('/\d+/', '#', $error['message']);

            if (isset($errors[$key])) $errors[$key]['count'] += $error['count'];
            elseif (count($errors) < self::ERRORS) $errors[$key] = ['id' => basename($file), 'at' => $at] + $error;
        }

        return array_values($errors);
    }

    /**
     * class, message, url, where and sql of one report.
     */
    private static function report(string $file): array
    {
        if (str_ends_with($file, '.txt')) {
            $text = self::reportText($file);
            preg_match('/FATAL (.*) in (.+?):(\d+) \((.*)\)$/s', $text, $m);

            return ['class' => 'Fatal error', 'message' => mb_strimwidth($m[1] ?? $text, 0, 300, '…'), 'url' => $m[4] ?? '', 'where' => isset($m[2]) ? self::relative($m[2]) . ':' . $m[3] : '', 'sql' => '', 'count' => self::counted($file)[0]];
        }

        # The report opens with its own summary in a comment, see render/html.php.
        $first   = (string) @fgets($handle = fopen($file, 'r'));
        $summary = preg_match('/^<!--zf:(.*)-->/', $first, $m) ? json_decode($m[1], true) : null;
        fclose($handle);

        $text = self::reportText($file);

        # The first line of the application's own, or else where it was thrown. The
        # entry point is under every trace and says nothing.
        $where = preg_match('/^  (?:APP|VIEW)\s+(?!terminal:|\S*index\.php:)(\S.*?:\d+)(?: |$)/m', $text, $m) || preg_match('/^  [A-Z]+\s+(\S.*?:\d+)(?: |$)/m', $text, $m) ? $m[1] : '';

        # The query that failed is the one with its error on the next line.
        $sql = preg_match('/^\s+\d+\. (.*?)  [\d.]+ ms.*\R {6}\S/m', $text, $m) ? $m[1] : '';

        return [
            'class'   => $summary['class'] ?? 'Error',
            'message' => preg_replace('/\s+/', ' ', $summary['message'] ?? ''),
            'url'     => $summary['url'] ?? '',
            'where'   => $where,
            'sql'     => mb_strimwidth($sql, 0, 300, '…'),
            'count'   => self::counted($file)[0],
        ];
    }

    /**
     * How often a report happened, and when last.
     */
    private static function counted(string $file): array
    {
        require_once FRAMEWORK_PATH . '/modules/error_handlers/once.php';
        return errorReportCount($file);
    }

    /**
     * The plain text every report carries for its Copy button.
     */
    private static function reportText(string $file): string
    {
        $html = (string) @file_get_contents($file);
        if (str_ends_with($file, '.txt')) return trim((string) preg_replace('/^<!--zfn:.*-->$/m', '', $html));

        $start = strrpos($html, '<pre id="as-text" hidden>');
        if ($start === false) return '';

        $text = substr($html, $start + 25);
        return html_entity_decode(substr($text, 0, (int) strpos($text, '</pre>')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function relative(string $path): string
    {
        return str_replace(str_replace('\\', '/', BASE_PATH) . '/', '', str_replace('\\', '/', $path));
    }

    /**
     * What the analyzer recorded, where the Profiling module is there to read it.
     */
    private static function records(): array
    {
        if (!class_exists(\modules\Profiling\Queries::class)) return [];

        # A database that is down has been said already, under migrations.
        try {
            return \modules\Profiling\Queries::store() === 'file' ? \modules\Profiling\Queries::all() : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private static function queries(): array
    {
        return ($records = self::records()) ? array_slice(\modules\Profiling\Queries::repeated($records), 0, 20) : [];
    }

    /**
     * @return array tables: name, connection, rows, bytes, runs, ms, repeats, errors, pending
     *               relations: [from, to]
     */
    private static function tables(): array
    {
        $tables = $relations = [];

        foreach (Db::pending() as $connection => $state) {
            $waiting = [];
            foreach (['add', 'change', 'index', 'drop'] as $kind) foreach ($state[$kind] as $item) $waiting[strtok($item, '. ')] = true;

            foreach (Db::sizes($connection, !$state['error']) as $name => $size) $tables[$name] = ['name' => $name, 'connection' => $connection, 'rows' => $size['rows'], 'bytes' => $size['bytes'], 'runs' => 0, 'ms' => 0, 'repeats' => 0, 'errors' => 0, 'pending' => isset($waiting[strtolower($name)])];
            foreach ($state['create'] as $name) $tables[$name] ??= ['name' => $name, 'connection' => $connection, 'rows' => 0, 'bytes' => 0, 'runs' => 0, 'ms' => 0, 'repeats' => 0, 'errors' => 0, 'pending' => true];
            foreach ($state['error'] ? [] : Db::foreignKeys($connection) as $pair) $relations[implode('|', $pair)] = $pair;
        }

        foreach (self::modelRelations() as $pair) $relations[implode('|', $pair)] = $pair;

        # user_id with a table users or user beside it is a relation, declared or not.
        foreach (Db::declaredTables() as $table => $columns) foreach ($columns as $column) if (preg_match('/^(.+)_id$/', $column, $m))
            foreach ([$m[1] . 's', $m[1], $m[1] . 'es', preg_replace('/y$/', 'ies', $m[1])] as $guess) if (isset($tables[$guess])) {
                $relations["$table|$guess"] = [$table, $guess];
                break;
            }

        $records = self::records();
        foreach ($records as $record) foreach (array_unique($record['tables'] ?? []) as $name) if (isset($tables[$name])) {
            $tables[$name]['runs']++;
            $tables[$name]['ms'] = round($tables[$name]['ms'] + (float) ($record['query_time_ms'] ?? 0), 2);
        }

        $named = fn(string $text) => array_filter(array_keys($tables), fn($name) => preg_match('/(?<![\w-])' . preg_quote($name, '/') . '(?![\w-])/', $text));
        foreach (self::queries() as $query) foreach ($named($query['query']) as $name) $tables[$name]['repeats'] = max($tables[$name]['repeats'], $query['times']);

        # An error with no table in it is still the application's.
        $elsewhere = 0;
        foreach (self::errors() as $error) {
            $hit = $named($error['sql'] ?: (str_contains($error['message'], 'SQLSTATE') ? $error['message'] : ''));
            foreach ($hit as $name) $tables[$name]['errors'] += $error['count'];
            if (!$hit) $elsewhere += $error['count'];
        }

        return [
            'lang'      => Config::get('app.lang'),
            'tables'    => array_values($tables),
            'relations' => array_values(array_filter($relations, fn($pair) => $pair[0] !== $pair[1] && isset($tables[$pair[0]], $tables[$pair[1]]))),
            'errors'    => $elsewhere,
        ];
    }

    /**
     * What the models point at, read off their source: running a relation needs a row.
     */
    private static function modelRelations(): array
    {
        $tables = $found = [];
        foreach (array_merge(glob(BASE_PATH . '/App/Models/*.php') ?: [], glob(BASE_PATH . '/modules/*/Models/*.php') ?: []) as $file) {
            $source = (string) @file_get_contents($file);
            if (!preg_match('/\$table\s*=\s*([\'"])(\w+)\1/', $source, $table) || !preg_match('/^class\s+(\w+)/m', $source, $class)) continue;

            $tables[$class[1]] = $table[2];
            preg_match_all('/->(?:' . self::RELATIONS . ')\(\s*\\\\?([\w\\\\]+)::class/', $source, $related);
            foreach ($related[1] as $other) $found[] = [$table[2], substr((string) strrchr("\\$other", '\\'), 1)];
        }

        $relations = [];
        foreach ($found as [$from, $class]) if (isset($tables[$class])) $relations[] = [$from, $tables[$class]];
        return $relations;
    }

    /**
     * @return array of state (ok, warn, fail), title, hint
     */
    private static function checks(): array
    {
        global $storage_path;

        $checks = [];
        $check  = function (string $state, string $title, string $hint = '') use (&$checks) {
            $checks[] = compact('state', 'title', 'hint');
        };

        Config::debug()
            ? $check('fail', 'debug is on: a visitor sees the error page, its code and its queries', "config/framework.php: 'debug' => false")
            : $check('ok', 'debug is off');

        $missing = array_filter(['mbstring', 'openssl', 'curl', 'fileinfo'], fn($extension) => !extension_loaded($extension));
        $missing ? $check('fail', 'PHP extensions missing: ' . implode(', ', $missing), 'php.ini of the server') : $check('ok', 'PHP ' . PHP_VERSION . ' and its extensions');

        # The terminal's own opcache says nothing about the site's.
        if (isset(Terminal::$parameters['--url'])) {
            $url  = (string) Terminal::$parameters['--url'];
            $site = preg_match('#^https?://#i', $url) ? Bench::askSite($url) : '--url takes the whole address: --url=https://example.com';
            match (true) {
                is_string($site)            => $check('warn', "opcache: $site"),
                !$site['loaded']            => $check('warn', 'opcache is missing on the site: every request compiles its files again', 'install the opcache extension; on cPanel: Select PHP Version, Extensions'),
                !$site['on']                => $check('warn', 'opcache is off on the site: every request compiles its files again', 'php.ini of the site: opcache.enable=1'),
                (bool) $site['full']        => $check('warn', 'opcache is on, but full: what does not fit is compiled every time', 'php.ini of the site: raise opcache.memory_consumption'),
                default                     => $check('ok', 'opcache is on'),
            };
        }

        is_file(BASE_PATH . '/config/crypt.php') ? $check('ok', 'the crypt key exists') : $check('fail', 'there is no crypt key', 'php terminal security key --regen, once');

        foreach (['zFramework/storage' => $storage_path, 'error_logs' => ERROR_LOG_DIR] as $name => $path)
            if (is_dir($path) && !is_writable($path)) $check('fail', "$name is not writable", 'the user the web server runs as has to own it');

        foreach (Db::pending() as $connection => $state) {
            if ($state['error']) {
                $check('fail', "database `$connection`: {$state['error']}", 'database/connections.php');
                continue;
            }

            $waiting = count($state['create']) + count($state['add']) + count($state['change']) + count($state['index']);
            $waiting ? $check('fail', "database `$connection`: $waiting migration change(s) have not run", 'php terminal inspect status, then php terminal db migrate') : $check('ok', "database `$connection` matches its migrations");
            if ($state['drop']) $check('warn', "no migration has " . implode(', ', $state['drop']), 'the next db migrate asks to drop them, and with --no-ask drops them with their data; php terminal db backup first');
            if (Db::defaultAdmin($connection)) $check('fail', 'admin@localhost.com still signs in with the password admin', 'change it, or delete the user');
        }

        foreach (($GLOBALS['databases']['dsn'] ?? []) + ($GLOBALS['databases']['connections'] ?? []) as $connection => $entry) if (is_array($entry) && !empty($entry['read']))
            foreach (\zFramework\Core\Facades\DB\Replica::check($entry) as $dsn => $lag) match (true) {
                is_string($lag) => $check('fail', "replica of `$connection` ($dsn): $lag", 'the primary answers its reads meanwhile'),
                $lag === null   => $check('warn', "replica of `$connection` ($dsn): replication is stopped, or its user may not ask", 'SHOW REPLICA STATUS on that server; the right is REPLICATION CLIENT'),
                $lag > 10       => $check('warn', "replica of `$connection` ($dsn) is $lag seconds behind", "'max-lag' in database/connections.php keeps reads away from one that is"),
                default     => $check('ok', "replica of `$connection` ($dsn) is up to date"),
            };

        $dsn = array_filter($GLOBALS['databases']['connections'] ?? [], fn($connection) => is_array($connection) && preg_match('/host=localhost\b/', (string) $connection[0]));
        if ($dsn) $check('warn', 'database host is `localhost` in ' . implode(', ', array_keys($dsn)), 'IPv6 is tried first; 127.0.0.1 saves the wait');

        # As `route list` reads them: from the files, not from a cache of another day.
        RouteFacade::$routes = [];
        Run::initProviders()::findModules(base_path('/modules'))::loadModules();
        Run::includer(BASE_PATH . '/route');
        $routes = RouteFacade::$routes;

        $welcome = array_filter($routes, fn($route) => $route['callback'] === ['App\Controllers\WelcomeController', 'store']);
        if ($welcome) $check('fail', 'the welcome page runs terminal commands for anyone (POST ' . (reset($welcome)['url'] ?: '/') . ')', 'route/web.php: replace the WelcomeController route with your own');

        if (array_filter($routes, fn($route) => is_array($route['callback']) && in_array($route['callback'][0], ['modules\Examples\Controllers\ExamplesController', 'App\Controllers\ExamplesController']))) $check('warn', 'the /demo pages are still there', 'delete modules/Examples (before 3.6.1: ExamplesController and its routes)');

        is_file("$storage_path/routes.cache.php") ? $check('ok', 'routes are cached') : $check('warn', 'routes are not cached', 'php terminal route cache, as the last step of a deploy');

        if ($warning = Build::warning()) $check('fail', $warning, 'php terminal build, or php terminal build clear');

        if (Config::framework('profiling.enabled') && (float) (Config::framework('profiling.rate') ?? 1) >= 1) $check('warn', 'profiling records every request', "config/framework.php: profiling.enabled, or a small rate");

        $errors = self::errors();
        $errors ? $check('warn', count($errors) . ' different error(s) in the last day', 'php terminal inspect status') : $check('ok', 'no error in the last day');

        return $checks;
    }
}
