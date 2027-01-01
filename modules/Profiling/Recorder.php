<?php

namespace modules\Profiling;

use zFramework\Core\Facades\Config;

/**
 * Records what each request cost - one JSON file per request under
 * analysis/profiling/ - so runs can be compared over time.
 *
 * Where `bench run` measures one moment on demand, this collects many samples of
 * real traffic: what a page costs on an ordinary afternoon, and whether a deploy
 * changed it.
 *
 * Timing comes from two points a module can see: this class is started from the
 * module callback, once boot and the global middlewares are done, and finishes
 * at shutdown. That gives boot and handle. Splitting handle further into
 * controller and view comes from the framework, which reports them to Profiler.
 *
 * Switched on in config/framework.php under profiling.
 */
class Recorder
{
    /**
     * When the module's callback ran: boot and the global middlewares are done,
     * the route has not been matched yet.
     */
    private static ?float $booted = null;

    /**
     * Whether this request is being recorded, decided once.
     */
    private static ?bool $recording = null;

    /**
     * Stage durations reported by the framework, in nanoseconds. A stage may be
     * reported more than once - several controllers cannot happen, but a view
     * rendered after a redirect can - so they accumulate.
     */
    private static array $stages = [];

    /**
     * The same reports one by one, [stage, start ms, duration ms, detail, more], for the
     * Replay tab, in the order they ended. Only with debug on: a query's statement is in there.
     */
    private static array $events = [];

    /**
     * Files loaded when boot was done.
     */
    private static int $files = 0;

    /**
     * Set when the Replay tab asked for this request: where it will look for the record.
     */
    private static ?string $run = null;

    const EVENTS = 1000;

    /**
     * What a stage is counted under in breakdown().
     */
    const GROUPS = [
        'boot'       => 'boot',
        'middleware' => 'middleware',
        'route'      => 'framework',
        'finish'     => 'framework',
        'controller' => 'controller',
        'connect'    => 'database',
        'schema'     => 'database',
        'query'      => 'database',
        'view'       => 'view',
        'partial'    => 'view',
        'compile'    => 'view',
        'session'    => 'session',
        'cache'      => 'cache',
        'http'       => 'http',
        'mail'       => 'mail',
        'analyzer'   => 'analyzer',
        'deferred'   => 'deferred',
    ];

    public static function flushRequestState(): void
    {
        self::$booted = self::$recording = self::$run = null;
        self::$stages = self::$events = [];
        self::$files  = 0;
    }

    /**
     * Start recording, if this request is one of the sampled ones.
     *
     * Called from the module's callback, which Run::handle() reaches after the
     * global middlewares and before the route is matched.
     *
     * @return void
     */
    public static function begin(): void
    {
        if (!self::sampling()) return;

        self::$booted = microtime(true);
        self::$files  = count(get_included_files());
        $debug        = Config::debug();

        # From here the framework reports each stage it finishes. Without this
        # call it reports nothing and the timing code in it costs a comparison.
        \zFramework\Core\Profiler::listen(function (string $stage, float $ns, ?string $detail, array $more, float $ended) use ($debug) {
            self::$stages[$stage] = (self::$stages[$stage] ?? 0) + $ns;

            # A loop fills the list with what it repeats; the stages around it still get in.
            if (!$debug || (count(self::$events) >= self::EVENTS && !in_array($stage, ['boot', 'route', 'controller', 'view', 'finish'], true))) return;

            $ended = ($ended - self::started()) * 1000;
            self::$events[] = [$stage, round(max(0, $ended - $ns / 1e6), 3), round($ns / 1e6, 3), $detail === null ? null : mb_substr(trim(preg_replace('/\s+/', ' ', $detail)), 0, 2000), $more];
        });

        # Registered again when its turn comes, which puts it last: the session is written
        # at shutdown as well, and the visitor waits for that too.
        register_shutdown_function(fn() => register_shutdown_function([self::class, 'write']));
    }

    private static function started(): float
    {
        return (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? self::$booted);
    }

    /**
     * Is this request being recorded?
     *
     * Config first, since that is the switch people reach for, then the rate -
     * on a busy site every request is not worth a file.
     *
     * @return bool
     */
    private static function sampling(): bool
    {
        if (self::$recording !== null) return self::$recording;

        if (PHP_SAPI === 'cli') return self::$recording = false;

        # Asked for by name from the Replay tab: recorded whatever the switch and the
        # rate say, but only where debug is on, and kept apart from the real traffic.
        if (Config::debug() && self::isRun($id = $_SERVER['HTTP_X_PROFILE_RUN'] ?? '')) {
            self::$run = $id;
            return self::$recording = true;
        }

        if (!Config::framework('profiling.enabled')) return self::$recording = false;

        # Reading the report is not traffic.
        if (preg_match('~^/profiling(?:[/?]|$)~', $_SERVER['REQUEST_URI'] ?? '')) return self::$recording = false;

        $rate = (float) (Config::framework('profiling.rate') ?? 1);
        if ($rate >= 1) return self::$recording = true;
        if ($rate <= 0) return self::$recording = false;

        return self::$recording = (mt_rand() / mt_getrandmax()) < $rate;
    }

    /**
     * Where records live.
     *
     * @return string
     */
    public static function directory(): string
    {
        return base_path('/analysis/profiling');
    }

    /**
     * Write this request's record. Runs at shutdown, after the response.
     *
     * @return void
     */
    public static function write(): void
    {
        if (self::$booted === null) return;

        $started = self::started();
        $ended   = microtime(true);

        $directory = self::directory() . (self::$run ? '/runs' : '');
        if (!is_dir($directory)) @mkdir($directory, 0755, true);

        # Stop writing rather than delete: old records are what a comparison is
        # made against. Clear them from /profiling when they no longer describe
        # the code that is running.
        $keep = (int) (Config::framework('profiling.keep') ?? 200);
        if (!self::$run && $keep > 0 && count(glob("$directory/*.json") ?: []) >= $keep) return;

        $record = [
            'at'      => date('Y-m-d H:i:s'),
            'url'     => strtok($_SERVER['REQUEST_URI'] ?? '/', '?'),
            'method'  => $_SERVER['REQUEST_METHOD'] ?? 'GET',
            'status'  => http_response_code() ?: 200,

            # boot   everything before the route was matched: bootstrap, the route
            #        table, providers, modules, the global middlewares.
            # handle matching, the controller, rendering, and the response.
            'boot_ms'   => round((self::$booted - $started) * 1000, 3),
            'handle_ms' => round(($ended - self::$booted) * 1000, 3),
            'total_ms'  => round(($ended - $started) * 1000, 3),

            # Inside handle, reported by the framework. view is part of
            # controller, not additional to it - a controller returning a view
            # spends most of its time there.
            'controller_ms' => round((self::$stages['controller'] ?? 0) / 1e6, 3),
            'view_ms'       => round((self::$stages['view'] ?? 0) / 1e6, 3),

            'memory_mb' => round(memory_get_peak_usage() / 1048576, 2),
            'files'     => count(get_included_files()),

            # Recorded alongside, since the same code costs very different things
            # depending on them.
            'opcache'   => function_exists('opcache_get_status') && (@\opcache_get_status(false)['opcache_enabled'] ?? false),
            'apcu'      => \zFramework\Core\GlobalCache::apcu(),
            'analyzer'  => Queries::analyzing(),
        ];

        if (Config::debug()) {
            $callback = \zFramework\Core\Route::$calledRoute['callback'] ?? null;
            $record  += [
                'boot_files' => self::$files,
                'handler'    => is_array($callback) && isset($callback[1]) && is_string($callback[0]) ? "$callback[0]::$callback[1]()" : null,
                'events'     => self::$events,
            ];
        }

        # What only the browser would know, and a redirect not even that one.
        if (self::$run) $record['headers'] = array_map(fn($header) => preg_replace('/^(Set-Cookie:\s*[^=]+=)[^;]*/i', '$1...', $header), headers_list());

        @file_put_contents(
            $directory . '/' . (self::$run ?? date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 6)) . '.json',
            json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }

    private static function isRun(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-f0-9]{16}$/', $id) === 1;
    }

    /**
     * The record of a request the Replay tab asked for, once: reading it deletes it,
     * and any other nobody came back for within the hour.
     *
     * @param string $id
     * @return array|null Null until the request has been written.
     */
    public static function takeRun(string $id): ?array
    {
        if (!self::isRun($id)) return null;

        $record = null;
        foreach (glob(self::directory() . '/runs/*.json') ?: [] as $file) {
            if ($mine = basename($file, '.json') === $id) $record = json_decode((string) @file_get_contents($file), true);
            if (($mine && $record) || @filemtime($file) < time() - 3600) @unlink($file);
        }

        return is_array($record) ? $record : null;
    }

    /**
     * Where a request's time went, in parts that add up to the whole: view is taken
     * out of controller, controller out of handle.
     *
     * @param array $record
     * @return array ['boot' => ms, 'framework' => ms, 'controller' => ms, 'view' => ms]
     */
    public static function parts(array $record): array
    {
        $controller = min($record['controller_ms'] ?? 0, $record['handle_ms']);
        $view       = min($record['view_ms'] ?? 0, $controller);

        return [
            'boot'       => $record['boot_ms'],
            'framework'  => round($record['handle_ms'] - $controller, 3),
            'controller' => round($controller - $view, 3),
            'view'       => $view,
        ];
    }

    /**
     * One request step by step, and every millisecond of it counted once: a step's own
     * time is what the steps inside it do not account for.
     *
     * @param array $record
     * @return array{steps: array, parts: array} steps: [stage, start, ms, own ms, depth, detail, more],
     *               in the order they began. parts: group => ms, adding up to total_ms; see GROUPS.
     */
    public static function breakdown(array $record): array
    {
        $total  = $record['total_ms'];
        $events = $record['events'] ?? [];

        # Recorded with debug off, or before boot was measured.
        if (!in_array('boot', array_column($events, 0), true)) array_unshift($events, ['boot', 0, $record['boot_ms'], null]);
        if (!isset($record['events'])) foreach (['view', 'controller'] as $stage)
            if ($time = $record["{$stage}_ms"] ?? 0) $events[] = [$stage, $total - $time, $time, null];

        # Reported when they end, so what is inside a step is already on the pile. By the
        # middle, as two clocks never agree on where one step stops and the next begins.
        $pile = [];
        foreach ($events as $event) {
            [$stage, $start, $time, $detail] = $event;
            $inside = [];
            while ($pile && end($pile)['start'] + end($pile)['ms'] / 2 >= $start) array_unshift($inside, array_pop($pile));
            $pile[] = ['stage' => $stage, 'start' => $start, 'ms' => $time, 'detail' => $detail, 'more' => $event[4] ?? [], 'inside' => $inside];
        }

        $steps = [];
        $parts = array_fill_keys([...array_values(self::GROUPS), 'unmeasured'], 0);
        $walk  = function (array $pile, int $depth) use (&$walk, &$steps, &$parts) {
            foreach ($pile as $step) {
                $own = max(0, $step['ms'] - array_sum(array_column($step['inside'], 'ms')));
                $parts[self::GROUPS[$step['stage']] ?? 'controller'] += $own;
                $steps[] = [$step['stage'], $step['start'], $step['ms'], round($own, 3), $depth, $step['detail'], $step['more']];
                $walk($step['inside'], $depth + 1);
            }
        };
        $walk($pile, 0);

        $parts['unmeasured'] = max(0, $total - array_sum($parts));

        return ['steps' => $steps, 'parts' => array_map(fn($ms) => round($ms, 3), $parts)];
    }

    /**
     * Every record on disk, newest first.
     *
     * @return array
     */
    public static function all(): array
    {
        $records = [];

        foreach (glob(self::directory() . '/*.json') ?: [] as $file) {
            $record = json_decode(@file_get_contents($file), true);
            if (is_array($record) && isset($record['total_ms'])) $records[] = $record + ['file' => basename($file)];
        }

        usort($records, fn($a, $b) => strcmp($b['file'], $a['file']));

        return $records;
    }

    /**
     * Records grouped by url, with the numbers that survive a noisy machine.
     *
     * Median rather than mean, since one request that waited on a busy disk
     * drags an average somewhere no request actually went. best is closest to
     * what the work costs; the distance to worst is the machine interfering.
     *
     * @param array|null $records Some of all(); all of them when left out.
     * @return array
     */
    public static function summary(?array $records = null): array
    {
        $groups = [];
        foreach ($records ?? self::all() as $record) $groups[$record['url']][] = $record;

        $summary = [];
        foreach ($groups as $url => $records) {
            $totals = array_column($records, 'total_ms');
            $boots  = array_column($records, 'boot_ms');
            sort($totals);
            usort($records, fn($a, $b) => $a['total_ms'] <=> $b['total_ms']);

            $summary[] = [
                'url'       => $url,
                'runs'      => count($records),
                'best_ms'   => $totals[0],
                'median_ms' => $totals[intdiv(count($totals), 2)],
                'worst_ms'  => $totals[count($totals) - 1],
                'boot_ms'   => count($boots) ? round(array_sum($boots) / count($boots), 3) : 0,
                'memory_mb' => max(array_column($records, 'memory_mb')),
                'files'     => max(array_column($records, 'files')),

                # The request in the middle, whole: its parts belong together, which
                # the medians of each part would not.
                'median'    => $records[intdiv(count($records), 2)],
            ];
        }

        usort($summary, fn($a, $b) => $b['median_ms'] <=> $a['median_ms']);

        return $summary;
    }

    /**
     * Delete every record.
     *
     * @return int How many went.
     */
    public static function clear(): int
    {
        $gone = 0;
        foreach (glob(self::directory() . '/*.json') ?: [] as $file) if (@unlink($file)) $gone++;

        return $gone;
    }
}
