<?php

namespace zFramework;

use zFramework\Core\Facades\Config;
use zFramework\Core\Route;

class Run
{
    static $loadtime;
    static $included = [];
    static $modules  = [];

    /**
     * Whether dump() has already emitted its stylesheet this request.
     */
    static bool $dumpStyled = false;

    /**
     * What the build holds, when the request runs on one (`php terminal build`):
     *
     *   loaded     framework files that are in it, by path, with the function that
     *              stands for the file - or null when loading the build was enough
     *   modules    module => the function that returns what its info.php returns
     *   providers  the classes in App/Providers
     *
     * Empty without a build, and then everything is found on the disk.
     */
    public static array $build = [];

    /**
     * hrtime() when somebody is profiling this request, otherwise 0. What is measured
     * starts with this and hands the difference to Profiler::mark().
     *
     * class_exists(..., false) does not autoload: with nothing profiling, asking would be
     * the only reason to compile Profiler.php.
     *
     * @return int
     */
    public static function timing(): int
    {
        return class_exists(\zFramework\Core\Profiler::class, false) && \zFramework\Core\Profiler::active() ? hrtime(true) : 0;
    }

    /**
     * The step that has just ended, for the same reader; see Profiler::lap().
     */
    private static function lap(?string $stage = null, ?string $detail = null): void
    {
        if (class_exists(\zFramework\Core\Profiler::class, false)) \zFramework\Core\Profiler::lap($stage, $detail);
    }

    /**
     * Have boot measured step by step when this request is going to be recorded.
     * Debug only: with it off this is one comparison.
     */
    private static function watch(): void
    {
        if (!Config::debug() || PHP_SAPI === 'cli' || !(isset($_SERVER['HTTP_X_PROFILE_RUN']) || Config::framework('profiling.enabled'))) return;

        global $bootstrap_at;
        $now = microtime(true);

        \zFramework\Core\Profiler::watch($bootstrap_at ? [
            ['boot', max(0, $bootstrap_at - $_SERVER['REQUEST_TIME_FLOAT']) * 1e9, 'web server and PHP, before the framework', [], $bootstrap_at],
            ['boot', ($now - $bootstrap_at) * 1e9, 'bootstrap.php', [], $now],
        ] : []);
    }

    /**
     * Include a file the framework itself generated, null when it is broken.
     *
     * One cut short - an upload that dropped, a disk that filled, a power cut - is a
     * ParseError, which `@` does not silence: a cache every caller could rebuild was
     * a 500 on every page until somebody deleted it by hand.
     *
     * @param string $path
     * @return mixed
     */
    public static function cached(string $path): mixed
    {
        try {
            return @include($path);
        } catch (\ParseError) {
            return null;
        }
    }

    /**
     * @param string|null $except Absolute path to skip (file or directory).
     */
    public static function includer($_path, $include_in_folder = true, $reverse_include = false, $ext = '.php', ?string $except = null)
    {
        $_path = str_replace('\\', '/', $_path);
        if (self::$build && array_key_exists($_path, self::$build['loaded'])) return self::$build['loaded'][$_path]?->__invoke();
        if ($except && $_path === str_replace('\\', '/', $except)) return null;

        if (is_file($_path)) {
            self::$included[] = $_path;
            return include($_path);
        }

        $path = [];
        if (is_dir($_path)) $path = array_values(array_diff(scandir($_path), ['.', '..']));
        if ($reverse_include) $path = array_reverse($path);

        foreach ($path as $inc) {
            $inc = "$_path/$inc";
            if ((is_dir($inc) && $include_in_folder)) self::includer($inc, true, false, $ext, $except);
            elseif (file_exists($inc) && strstr($inc, $ext)) {
                if ($except && $inc === str_replace('\\', '/', $except)) continue;
                include($inc);
                self::$included[] = $inc;
            };
        }
    }

    /**
     * Classes holding state that belongs to one request.
     *
     * Each one clears its own - the class knows which of its statics are boot
     * state and which are not, and a single list here is what keeps that
     * knowledge from being scattered across the framework.
     */
    private const REQUEST_STATE = [
        # First: its jobs run now, and they see the request the others are about to clear.
        \zFramework\Core\Facades\Defer::class,
        \zFramework\Core\Facades\Auth::class,
        \zFramework\Core\Facades\Cookie::class,
        \zFramework\Core\Facades\Session::class,
        \zFramework\Core\Facades\Lang::class,
        \zFramework\Core\Facades\Alerts::class,
        \zFramework\Core\Facades\Response::class,
        \zFramework\Core\Facades\Mail::class,
        \zFramework\Core\Facades\PushNotification\PushNotification::class,
        \zFramework\Core\Route::class,
        \zFramework\Core\View::class,
        \zFramework\Core\Facades\DB::class,
        \zFramework\Core\Facades\DB\Replica::class,
        \zFramework\Core\Facades\Redis::class,
        \zFramework\Core\Helpers\Http::class,
        \zFramework\Core\Facades\DB\Analyzer\Analyze::class,
        \zFramework\Core\Profiler::class,
        \zFramework\Core\RequestId::class,
    ];

    /**
     * Classes in App/ and modules/ with a flushRequestState() of their own, noted as
     * they are loaded. resetState() calls it after every request.
     */
    public static array $stateful = [];

    /**
     * How many entries $included held once boot finished.
     *
     * handle() keeps appending to $included as it includes route/dynamic and the
     * middleware autoloader, so resetState() trims back to this mark - otherwise
     * the array grows for as long as a worker lives. Only what boot collected is
     * read afterwards, by Route::sources() when writing the cache.
     */
    private static ?int $bootIncluded = null;

    /**
     * Return the process to a state where it can serve an unrelated request.
     *
     * Under PHP-FPM this is free - the process dies and takes everything with it.
     * Under a long-running server (php-application-server, a queue worker looping)
     * nothing dies, so anything left in a static is handed to the next request:
     * the previous visitor's identity, language, session or mail recipients.
     *
     * Boot state - the route table, view binds, config, database connections - is
     * deliberately kept. That is the whole point of booting once.
     *
     * Only runs under a CLI SAPI, which is where every long-running server lives.
     * Under FPM there is nothing to reset and a stray call - from a module, a
     * provider, application code - would only tear down state the request still
     * needs, so it returns without doing anything.
     *
     * @return void
     */
    public static function resetState(): void
    {
        if (PHP_SAPI !== 'cli') return;

        # class_exists($class, false) first: method_exists() autoloads, so asking
        # sixteen classes whether they can be reset loaded all sixteen - Mail, cURL,
        # PushNotification, Redis, Defer and Profiler came into every worker whether
        # the application used them or not. A class that was never loaded holds no
        # state to clear.
        foreach (self::REQUEST_STATE as $class)
            if (class_exists($class, false) && method_exists($class, 'flushRequestState')) $class::flushRequestState();

        # The application's own. One that throws must not keep the rest from running.
        foreach (self::$stateful as $class => $_) try {
            $class::flushRequestState();
        } catch (\Throwable $e) {
            error_log("$class::flushRequestState(): " . $e->getMessage());
        }

        # Not a class static, so `state check` cannot see it and the loop above cannot
        # reach it: the flag that stops the shutdown handler reporting an error
        # errorHandler() already reported. Left standing, one handled exception would
        # silence the fatal reporter for the rest of the worker's life.
        if (function_exists('errorHandlerReported')) errorHandlerReported(false);

        # Back to what boot collected; see $bootIncluded.
        if (self::$bootIncluded !== null && count(self::$included) > self::$bootIncluded)
            self::$included = array_slice(self::$included, 0, self::$bootIncluded);

        self::$dumpStyled   = false;
        self::$outerBuffers = 0;

        self::restoreGlobals();
        self::restoreEnvironment();
    }

    /**
     * What $GLOBALS held under the names a request may write, before it did.
     * globals() notes its own; `menu` is where module callbacks put their entries,
     * and an administrator's would show for the next visitor.
     */
    private static array $globals = [];

    /** Called before a request writes $GLOBALS[$name]; resetState() puts the old value back. */
    public static function noteGlobal(string $name): void
    {
        if (self::$environment === null || array_key_exists($name, self::$globals)) return;
        self::$globals[$name] = array_key_exists($name, $GLOBALS) ? [$GLOBALS[$name]] : [];
    }

    private static function restoreGlobals(): void
    {
        foreach (self::$globals as $name => $old) {
            if ($old) $GLOBALS[$name] = $old[0];
            else unset($GLOBALS[$name]);
        }
        self::$globals = [];
        self::noteGlobal('menu');
    }

    /**
     * PHP's own settings as boot left them. FPM puts these back after every request;
     * in a worker a time zone, an ini_set() or an error handler went on to the next
     * visitor. Null outside of a worker, where resetState() leaves them alone.
     */
    private static ?array $environment = null;

    /**
     * Take the settings of this moment as the ones every request starts with. The end
     * of boot() does this, and `queue work` before its first job.
     *
     * @return void
     */
    public static function rememberEnvironment(): void
    {
        if (PHP_SAPI !== 'cli') return;

        # Every setting ini_set() may change, not a list of the likely ones.
        $ini = [];
        foreach (ini_get_all() as $key => $setting) if ($setting['access'] & INI_USER) $ini[$key] = ini_get($key);

        self::$environment = [
            'ini'       => $ini,
            'env'       => getenv(),
            'timezone'  => date_default_timezone_get(),
            'locale'    => setlocale(LC_ALL, 0),
            'encoding'  => mb_internal_encoding(),
            'umask'     => umask(),
            'directory' => getcwd(),
            'error'     => self::handler('error'),
            'exception' => self::handler('exception'),
        ];
        self::$globals = [];
        self::noteGlobal('menu');
    }

    private static function restoreEnvironment(): void
    {
        if (!$was = self::$environment) return;

        foreach ($was['ini'] as $key => $value) if (ini_get($key) !== $value) @ini_set($key, (string) $value);

        $env = getenv();
        if ($env !== $was['env']) {
            foreach (array_diff_key($env, $was['env']) as $name => $_) putenv($name);
            foreach ($was['env'] as $name => $value) if (($env[$name] ?? null) !== $value) putenv("$name=$value");
        }

        if (date_default_timezone_get() !== $was['timezone']) date_default_timezone_set($was['timezone']);
        if (setlocale(LC_ALL, 0) !== $was['locale']) setlocale(LC_ALL, $was['locale']);
        if (mb_internal_encoding() !== $was['encoding']) mb_internal_encoding($was['encoding']);
        if (umask() !== $was['umask']) umask($was['umask']);
        if (getcwd() !== $was['directory']) @chdir($was['directory']);

        # Handlers are a stack: take off what the request put on, and no more than that.
        foreach (['error' => 'restore_error_handler', 'exception' => 'restore_exception_handler'] as $kind => $restore) {
            for ($i = 0; $i < 20 && self::handler($kind) !== $was[$kind]; $i++) $restore();
            if (self::handler($kind) !== $was[$kind]) ("set_{$kind}_handler")($was[$kind]);
        }
    }

    private static function handler(string $kind): mixed
    {
        if ($kind === 'error') {
            $handler = set_error_handler(null);
            restore_error_handler();
        } else {
            $handler = set_exception_handler(null);
            restore_exception_handler();
        }
        return $handler;
    }

    /**
     * Whether initProviders() has run in this process.
     */
    private static bool $providersLoaded = false;

    /**
     * Instantiate every App/Providers class, once per process.
     *
     * Once, because more than one path reaches it outside a request - a terminal
     * command building the route table, then a view rendered by the same command
     * - and a provider registering binds or listeners twice doubles them.
     *
     * @return self
     */
    public static function initProviders()
    {
        if (self::$providersLoaded) return new self();
        self::$providersLoaded = true;

        if (self::$build) {
            foreach (self::$build['providers'] as $provider) {
                new $provider;
                self::lap('boot', $provider);
            }
            return new self();
        }

        # Not glob(): it stats every file it finds, for twice the time.
        foreach (@scandir(BASE_PATH . '/App/Providers') ?: [] as $file)
            if ($file[0] !== '.' && str_ends_with($file, '.php')) {
                new ($provider = 'App\\Providers\\' . substr($file, 0, -4));
                self::lap('boot', $provider);
            }
        return new self();
    }

    /**
     * The view engine's settings: where templates and their compiled cache live,
     * then config/framework.php's `view` block.
     *
     * @return array
     */
    public static function viewSettings(): array
    {
        return [
            'caches' => FRAMEWORK_PATH . '/storage/views',
            'dir'    => BASE_PATH . '/resource/views',
            'suffix' => ''
        ] + (array) Config::framework('view');
    }

    /**
     * What view() needs outside a request: its settings and the providers that
     * register binds and directives.
     *
     * boot() does this for a request. A terminal command, a scheduled task, a
     * queue job or a cron script never boots, so a view() there rendered with no
     * template directory and none of the binds - a reminder mail from the
     * scheduler could not be rendered at all. View calls this itself the first
     * time it renders unconfigured; nothing needs to call it by hand.
     *
     * Directives registered from a middleware (App/Middlewares/ViewDirectives)
     * are not covered: middlewares belong to requests. Register those that a
     * mail template uses from a provider.
     *
     * @return void
     */
    public static function bootViews(): void
    {
        if (empty(\zFramework\Core\View::$config)) \zFramework\Core\View::setSettings(self::viewSettings());
        self::initProviders();
    }

    public static function findModules(string $path)
    {
        $built = self::$build && $path === base_path('/modules') ? self::$build['modules'] : null;
        if ($built === null && !is_dir($path)) return new self();
        foreach ($built === null ? scan_dir($path) : array_keys($built) as $module) {
            if ($built !== null) $info = $built[$module]();
            else {
                $info_path = "$path/$module/info.php";
                if (!is_file($info_path)) continue;
                $info = include($info_path);
            }
            if ($info['status']) self::$modules[$info['sort']] = (['module' => $module, 'path' => "$path/$module"] + $info);
        }
        ksort(self::$modules);
        self::lap('boot', 'modules found');
        return new self();
    }

    /**
     * Load module route files.
     *
     * @param bool $skipRoutes Routes are already in the cache.
     */
    public static function loadModules(bool $skipRoutes = false)
    {
        foreach (self::$modules as $module) {
            if (!$module['status']) continue;
            if ($skipRoutes) continue;
            self::includer($module['path'] . "/route");
            self::lap('boot', "routes of modules/$module[module]");
        }
        return new self();
    }

    /**
     * Run each module's callback.
     *
     * Called per request, not at boot. Module callbacks register menu entries,
     * view data and the like - things built from the current request, down to the
     * host in a url. Running them once at boot would freeze the first request's
     * values into every later response, which is exactly how a booted-once server
     * ends up serving links pointing at the wrong host.
     *
     * @return self
     */
    public static function runModuleCallbacks()
    {
        foreach (self::$modules as $module) {
            if (!$module['status']) continue;
            if (!isset($module['callback'])) continue;

            $menu = $GLOBALS['menu'] ?? [];
            $module['callback']();
            self::lap('boot', "callback of modules/$module[module]");
            # Whose entry it is, for a layout that wants to say so.
            foreach (array_diff_key($GLOBALS['menu'] ?? [], $menu) as $key => $item)
                if (is_array($item)) $GLOBALS['menu'][$key] += ['module' => basename($module['path'])];
        }
        return new self();
    }

    /**
     * Whether boot() has already run in this process.
     */
    private static bool $booted = false;

    /**
     * A response decided while booting, sent by the request that follows.
     *
     * The global middlewares in App/Middlewares/autoload.php run during boot, and
     * so does a route file that calls Middleware::middleware() itself rather than
     * through Route::middleware()->group(). An abort() or redirect() from either
     * is the request's answer, not a boot failure - caught as \Throwable it was
     * reported as a 500 carrying "ResponseSignal" for a class name.
     */
    private static ?\zFramework\Core\ResponseSignal $bootSignal = null;

    /**
     * Route table as it stood after boot, before any route/dynamic definitions.
     */
    private static array $bootRoutes = [];

    /**
     * The lookup index for $bootRoutes, when one is already known - the compiled
     * cache ships with it. Restored alongside the table so a request that adds no
     * dynamic routes never rebuilds it. Null means the first lookup builds one.
     */
    private static ?array $bootIndex = null;

    /**
     * Whether handle() has already served a request in this process.
     */
    private static bool $handled = false;

    /**
     * One request, start to finish: FPM's entry point.
     *
     * A long-running server calls boot() once and handle() per request instead -
     * see worker.php. Keeping both paths going through the same two methods is
     * what stops the two environments from drifting apart.
     *
     * @return void
     */
    public static function begin()
    {
        self::boot();
        self::handle();
    }

    /**
     * Everything that does not depend on the request: modules, providers, view
     * settings, the route table.
     *
     * Under FPM this runs per request because the process is new every time.
     * Under a long-running worker it runs once, which is where the speedup comes
     * from - and why nothing request-specific may happen here.
     *
     * @return void
     */

    public static function boot()
    {
        if (self::$booted) return;
        self::$booted = true;

        global $storage_path;
        try {
            self::includer(FRAMEWORK_PATH . '/modules', false);
            self::includer(FRAMEWORK_PATH . '/modules/error_handlers/loader.php');
            self::watch();

            \zFramework\Core\View::setSettings(self::viewSettings());
            self::lap('boot', 'view settings');

            # Before the route files, as it always was: a global middleware may set
            # up state the route definitions depend on - resolving a tenant and
            # registering its database connection, for one.
            self::includer(BASE_PATH . '/App/Middlewares/autoload.php');
            self::lap();

            # Compiled route table (php terminal route cache): skips parsing and
            # executing every route file, which on a large project is the single
            # most repeated piece of work in a request. Module callbacks still run -
            # only their route definitions come from the cache.
            $route_config = Config::framework('route');
            $route_config = is_array($route_config) ? $route_config : [];
            \zFramework\Core\Route::$caching = (bool) ($route_config['caching'] ?? true);

            $route_cache = "$storage_path/routes.cache.php";
            $cache_vardi = is_file($route_cache);
            $cached      = \zFramework\Core\Route::$caching && $cache_vardi;

            if ($cached) {
                # Broken, the route files are read instead; auto-check writes it again.
                $compiled = self::cached($route_cache);
                $cached   = is_array($compiled);

                # auto-check: a route file edited since the cache was built makes the
                # cache stale, and the route files are loaded normally instead. Costs
                # one stat() per source file; turn it off in production, where the
                # deploy script rebuilds the cache anyway.
                if ($cached && ($route_config['auto-check'] ?? false)) {
                    foreach ($compiled['files'] ?? [] as $source => $mtime) {
                        if (!file_exists($source) || filemtime($source) !== $mtime) {
                            $cached = false;
                            break;
                        }
                    }
                }

                # The cache carries the lookup index alongside the table, so a
                # cached boot skips building it too. Older cache files predate it
                # and simply have none; the first lookup builds one as before.
                if ($cached) \zFramework\Core\Route::useCompiled($compiled['routes'] ?? $compiled, $compiled['index'] ?? null);
            }

            self::lap('boot', $cached ? 'route table from its cache' : 'no route cache');

            $before = self::$included;
            self::initProviders()::findModules(base_path('/modules'))::loadModules($cached);

            # The files that define closures are the only ones parsed per request;
            # everything else is the table above. After the providers and modules,
            # where an uncached boot runs every route file - a live file that reads
            # what a provider set up saw nothing when this ran before them.
            if ($cached) {
                \zFramework\Core\Route::revive((array) ($compiled['live'] ?? []));
                self::lap('boot', 'route files with closures');
            }

            if (!$cached) {
                # Cacheable routes first, on their own, so the table written below
                # holds exactly what a CLI `route cache` would have produced.
                self::includer(BASE_PATH . '/route', true, false, '.php', BASE_PATH . '/route/dynamic');
                self::lap('boot', 'route files');

                # Refresh only a cache that already existed and went stale. Creating
                # one is `php terminal route cache` - otherwise an application with a
                # closure route (which can never be cached) would rebuild the whole
                # table, discover that, and throw it away on every single request.
                if ($cache_vardi && \zFramework\Core\Route::$caching && ($route_config['auto-check'] ?? false))
                    \zFramework\Core\Route::writeCache($route_cache, \zFramework\Core\Route::sources(array_values(array_diff(self::$included, $before))));
            }

            # The table as booted. handle() restores it before each request, so
            # route/dynamic definitions do not pile up across requests.
            #
            # The index is built here when no cache supplied one: it is derived
            # lazily by the first match(), which is after this snapshot - so an
            # uncached worker snapshotted null and rebuilt the index per request.
            \zFramework\Core\Route::warmIndex();
            self::$bootRoutes   = \zFramework\Core\Route::$routes;
            self::$bootIndex    = \zFramework\Core\Route::currentIndex();
            self::$bootIncluded = count(self::$included);

            # Only what boot loaded: under FPM this runs for every request, and a page
            # that asks nothing of the database does not load its class.
            foreach ([\zFramework\Core\View::class, \zFramework\Core\Facades\DB::class] as $class)
                if (class_exists($class, false)) $class::rememberBoot();
            self::rememberEnvironment();
            self::lap('boot', 'route index');
        } catch (\zFramework\Core\ResponseSignal $signal) {
            # A worker boots before any request exists: there is nobody to answer,
            # and the table left half-built would turn every later request into a
            # quiet 404. Stop the worker loudly instead - something at boot decided
            # per request, which a booted-once server cannot honour.
            if (defined('ZF_WORKER')) throw new \LogicException('abort()/redirect() while a worker was booting - a global middleware or a route file decides per request; move it into Route::middleware()->group().', 0, $signal);

            self::$bootSignal = $signal;
        } catch (\Throwable $errorHandle) {
            errorHandler($errorHandle);
        }
    }

    /**
     * Output buffers that were open when handle() was called and are not the
     * request's to close: a worker's own, and whatever is open
     * under it.
     */
    public static int $outerBuffers = 0;

    /**
     * Serve one request against the booted application.
     *
     * @return void
     */
    public static function handle()
    {
        self::$outerBuffers = ob_get_level();
        ob_start();
        $level = ob_get_level();

        # With force-https on, a plain http request is answered here for a worker
        # rather than in bootstrap: bootstrap's die(header()) is a silent exit under
        # the CLI SAPI a worker runs as, and killed the worker before it served once.
        if (defined('ZF_WORKER') && (\zFramework\Core\Facades\Config::framework('force-https') ?? \zFramework\Core\Facades\Config::get('app.force-https') ?? false) && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')) {
            \zFramework\Core\Facades\Response::status(301);
            \zFramework\Core\Facades\Response::header('Location', 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'));
            ob_end_flush();
            return;
        }

        # Under a worker this buffer is closed on the way out - whatever happened
        # inside, an early return on a cache hit, a signal, an exception - and its
        # contents handed up to the worker's own. Left open, the worker kept one
        # level per request: ob_get_clean() closes the innermost buffer, and this
        # was innermost, so the worker's stayed open and the next request opened
        # another on top - 16 KB a request, for as long as the worker lived.
        #
        # Under FPM it is deliberately left open. Session writes at shutdown, and
        # needs the headers still unsent to hand the browser its cookie; closing
        # the buffer here sent the page first, session_start() then failed with
        # "headers already sent", the csrf token was never stored and every form
        # answered 406. PHP flushes the buffer itself after the shutdown functions.
        try {
            self::serveRequest();
        } finally {
            if (defined('ZF_WORKER')) while (ob_get_level() >= $level) ob_end_flush();
        }
    }

    /**
     * The files of route/dynamic, once a worker has been through them.
     */
    private static ?array $dynamic = null;

    /**
     * Run route/dynamic. A worker lists the directory once: a new file there waits for
     * the reload every other route file waits for, unless debug is on.
     */
    private static function dynamicRoutes(): void
    {
        if (self::$dynamic !== null) {
            foreach (self::$dynamic as $file) include $file;
            return;
        }

        $path = str_replace('\\', '/', BASE_PATH . '/route/dynamic');
        $from = count(self::$included);
        self::includer($path);

        if (defined('ZF_WORKER') && !Config::debug())
            self::$dynamic = array_values(array_filter(array_slice(self::$included, $from), fn($file) => str_starts_with($file, "$path/")));
    }

    /**
     * Send a signal's response and consume what it displayed.
     *
     * Alerts and JustOneTime data outlive a redirect: the page it leads to is
     * where they are shown. Clearing them here as well - which every
     * redirect()/back() did since they became signals - left the "saved" or
     * validation message of every form submission in a session nobody read.
     *
     * @param \zFramework\Core\ResponseSignal $signal
     * @return void
     */
    private static function sendSignal(\zFramework\Core\ResponseSignal $signal): void
    {
        # Its session goes out with the first part.
        if ($signal->stream) self::forgetOneTimeData();

        $signal->send();
        if ($signal->stream || $signal->navigates()) return;

        self::forgetOneTimeData();
    }

    /**
     * Alerts and JustOneTime data nobody read. Without a session there is neither.
     */
    private static function forgetOneTimeData(): void
    {
        if (!\zFramework\Core\Facades\Session::exists()) return;

        \zFramework\Core\Facades\Alerts::unset();
        \zFramework\Core\Facades\JustOneTime::unset();
    }

    /**
     * The request itself, inside the buffer handle() opened.
     *
     * @return void
     */
    private static function serveRequest(): void
    {
        # Full-page cache. Nothing is stored unless a page called Page::cache(),
        # so this config is a kill switch rather than a second opt-in.
        #
        # is_dir() before the class: until something has actually been cached the
        # directory does not exist, so a site that never declares a cacheable
        # page pays one stat and never loads Page.php. A hit ends the request
        # here - no middlewares, no route matching, no session.
        # Auth::init() - the remember-me cookie, among other things - runs from the
        # autoloader, once per process. Under FPM that is once per request; under
        # a worker it was once per lifetime, so a visitor holding only auth-stay-in
        # was never logged back in after the first request the worker served.
        if (defined('ZF_WORKER') && class_exists(\zFramework\Core\Facades\Auth::class, false)) \zFramework\Core\Facades\Auth::init();

        # Answered during boot; see $bootSignal. Nothing after it ran - the route
        # table is incomplete - so there is nothing to match against either.
        if (self::$bootSignal) {
            $signal = self::$bootSignal;
            self::$bootSignal = null;
            self::sendSignal($signal);
            return;
        }

        global $storage_path;
        $pageCache = (bool) (\zFramework\Core\Facades\Config::framework('response.page-cache') ?? true);
        if ($pageCache && is_dir("$storage_path/pages") && \zFramework\Core\Facades\Page::serve()) return;

        $failed = false;

        try {
            # autoload.php executes the global middlewares rather than declaring
            # them, so under a booted-once server they would run exactly once - the
            # language middleware would resolve the first visitor's locale and every
            # later request would inherit it. boot() already ran them for this
            # request, so this only covers the ones after it.
            if (self::$handled) self::includer(BASE_PATH . '/App/Middlewares/autoload.php');
            self::$handled = true;

            # Same reasoning: module callbacks build menus and view data from the
            # current request.
            self::runModuleCallbacks();

            # Back to the booted table, then route/dynamic on top: those definitions
            # depend on request state, so they are re-evaluated every time and never
            # accumulate. A cached table could not hold them at all.
            \zFramework\Core\Route::restoreTable(self::$bootRoutes, self::$bootIndex);
            self::dynamicRoutes();
            self::lap('boot', 'route/dynamic');

            # Every route is registered by now: resolve the request once, then run it.
            \zFramework\Core\Route::match();
            self::lap('route', 'matched');
            \zFramework\Core\Route::run();
            self::forgetOneTimeData();
        } catch (\zFramework\Core\ResponseSignal $signal) {
            # abort(), redirect(), refresh(), a file download: the response is
            # ready and nothing else should run. Unlike die(), this leaves a
            # long-running worker alive to serve the next request.
            self::sendSignal($signal);
        } catch (\Throwable $errorHandle) {
            $failed = true;

            # With debug off the handler ends in abort(500), a ResponseSignal thrown
            # from inside this catch. Under FPM the global exception handler sent
            # it; under a worker it escaped handle() and the server answered with
            # its own error page instead of the application's.
            try {
                errorHandler($errorHandle);
            } catch (\zFramework\Core\ResponseSignal $signal) {
                self::sendSignal($signal);
            }
        }

        self::lap('finish', $failed ? 'the error page' : null);

        # Release the response, then run whatever was handed to Defer::after().
        # Outside the try/catch on purpose: deferred jobs handle their own errors,
        # and an error page has already been rendered by this point anyway.
        #
        # Only when the class is already loaded, which it is exactly when
        # Defer::after() was called - autoload is deliberately not triggered.
        # Unconditionally meant compiling Defer.php on every request for
        # nothing.
        # A page that declared itself cacheable but did not end in 200 must not be
        # cached anywhere - not stored, and not by the browser either. The usual
        # way in is a controller constructor calling Page::cache() before the
        # method aborts, so the declaration is made before the outcome is known.
        #
        # Checked outside the page-cache guard because the headers went out
        # regardless of whether the store is enabled. Costs one method call on a
        # request that never declared anything.
        $ttl = \zFramework\Core\Facades\Response::cacheTtl();

        if ($ttl && \zFramework\Core\Facades\Response::status() !== 200) {
            \zFramework\Core\Facades\Response::header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            \zFramework\Core\Facades\Response::header('Pragma', 'no-cache');
            \zFramework\Core\Facades\Response::header('Expires', 'Thu, 01 Jan 1970 00:00:00 GMT');
            $ttl = 0;
        }

        # Store what was rendered. Before Defer, so deferred work cannot change
        # what gets stored.
        if ($pageCache && $ttl)
            \zFramework\Core\Facades\Page::store((string) ob_get_contents(), $ttl);

        if (class_exists(\zFramework\Core\Facades\Defer::class, false)) \zFramework\Core\Facades\Defer::flush($failed || \zFramework\Core\Facades\Response::status() >= 500);
    }
}
