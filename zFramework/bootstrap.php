<?php
$bootstrap_at = microtime(true); # for a request somebody profiles
define('FRAMEWORK_PATH', __DIR__);
define('FRAMEWORK_VERSION', '3.6.2');
$app_config = include(BASE_PATH . "/config/app.php");

// Read once, here, because two of its keys decide headers that go out before
// anything else runs. Config::framework() is handed the same array below so the
// file is not included twice. With no file the array is empty and every read
// falls back to app.php, where these settings lived before 3.2.
$framework = @include(BASE_PATH . "/config/framework.php") ?: [];
$framework = is_array($framework) ? $framework : [];

if ($framework['x-powered-by'] ?? $app_config['x-powered-by'] ?? true) header("X-Powered-By: zFramework v" . FRAMEWORK_VERSION);

// A response is live unless the page says otherwise - guessing the other way
// serves one visitor's page to the next. Sent here rather than at the end of the
// request so it still applies when something fatals before that, and so
// Response::cache() can replace it from a controller.
//
// header() is a no-op under the CLI SAPI, which is what a long-running worker
// runs as; there Response::headers() supplies the same default.
if (PHP_SAPI !== 'cli') {
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Pragma: no-cache");
}

// Initalize settings
date_default_timezone_set('Europe/Istanbul');

// Keep call arguments in stack traces so the error page can show them.
// Debug only: with this on, every argument is retained on the exception and ends up
// in the error logs too - a failed login would write the plain password next to the
// trace, and 100 KB per string parameter is a lot of memory to hold on production.
if ($framework['debug'] ?? $app_config['debug'] ?? false) {
    ini_set('zend.exception_ignore_args', 0);
    ini_set('zend.exception_string_param_max_len', 100000);
}

// Session settings: Start
$storage_path = FRAMEWORK_PATH . "/storage";
if (!isset($cron_mode)) {
    // framework.php was read at the top. Falls back to the old standalone files
    // for applications that have not moved their settings into it.
    //
    // Redis only when the session driver asks for it - an include per request is
    // not free on a network filesystem.
    #
    # Config::framework() included this same file a second time for its own
    # cache; hand it what was just read. With no file the global is never set and
    # Config falls back to one config file per subject.
    if ($framework) $GLOBALS['framework_config'] = $framework;

    // Only ids this server issued. Without it a session id chosen by the visitor -
    // or planted in their browser by someone else - was accepted and created as-is.
    ini_set('session.use_strict_mode', '1');

    $session_config =$framework['session'] ?? (@include(BASE_PATH . "/config/session.php") ?: []);
    $redis_config   = ($session_config['driver'] ?? 'file') === 'redis'
        ? ($framework['redis'] ?? (@include(BASE_PATH . "/config/redis.php") ?: []))
        : [];

    if (($session_config['driver'] ?? 'file') === 'redis' && ($redis_config['enabled'] ?? false)) {
        // Sessions in Redis: every app server reads the same store, so a user is
        // recognised whichever one the load balancer picks. Session::load()'s
        // early-unlock behaviour is unaffected - only the storage changes.
        $auth = !empty($redis_config['password']) ? '?auth=' . urlencode($redis_config['password']) : '';
        $db   = $redis_config['database']['session'] ?? 0;
        $path = 'tcp://' . ($redis_config['host'] ?? '127.0.0.1') . ':' . ($redis_config['port'] ?? 6379) . $auth . ($auth ? '&' : '?') . 'database=' . $db;

        ini_set('session.save_handler', 'redis');
        ini_set('session.save_path', $path);
        // Redis expires keys itself; PHP's collector has nothing to scan.
        ini_set('session.gc_probability', 0);
    } else {
        $sessions_path = "$storage_path/sessions";

        # Checked before creating: a recursive mkdir() stats every segment of the
        # path on every request, whether or not the directory is already there.
        if (!is_dir($sessions_path)) @mkdir($sessions_path, 0777, true);

        session_save_path($sessions_path);
        ini_set('session.gc_probability', $session_config['gc_probability'] ?? 1);
    }
}
// Session settings: End

// Error log: start
define('ERROR_LOG_DIR', BASE_PATH . '/error_logs');
// Error log: end

// The web entry point defines this from its own location, and so does the
// worker. A cron script or a terminal command defined nothing, so public_dir()
// - and with it AutoSSL, whose http-01 challenge lives under the public root -
// was a fatal from exactly the place renewAll() is meant to run.
if (!defined('PUBLIC_DIR')) define('PUBLIC_DIR', BASE_PATH . '/' . trim($app_config['public'] ?? 'public_html', '/'));

$GLOBALS['databases'] = [
    'connected'   => [],
    'connections' => include(BASE_PATH . '/database/connections.php') #db connections strings
];

// Not under the CLI SAPI: header() does nothing there and die() would end a worker
// before it served its first request. The worker enforces this per request in
// Run::handle(), where it can answer with a real 301.
if (!isset($cron_mode) && PHP_SAPI !== 'cli' && ($framework['force-https'] ?? $app_config['force-https'] ?? false) && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === "off")) die(header('Location: https://' . ($_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'])));

include(FRAMEWORK_PATH . '/vendor/autoload.php');

spl_autoload_register(function ($class) {
    zFramework\Run::includer(BASE_PATH . "/$class.php");
    if (method_exists($class, 'init')) $class::init();
    if (PHP_SAPI === 'cli' && !str_starts_with($class, 'zFramework') && method_exists($class, 'flushRequestState')) zFramework\Run::$stateful[$class] = true;
});

// run.php, or the file `php terminal build` made of it and what every request loads
// beside it. With debug on a build older than its sources is passed over; with debug
// off nothing is compared. Never under the CLI: a command reads the files themselves,
// and a worker loads them once anyway.
(function (bool $debug) {
    $build = FRAMEWORK_PATH . '/build/' . FRAMEWORK_VERSION . '.php';

    if (PHP_SAPI !== 'cli' && is_file($build)) {
        if ($debug) include(FRAMEWORK_PATH . '/Core/Build.php');
        if (!$debug || zFramework\Core\Build::fresh()) try {
            include($build);
        } catch (\ParseError) {
            // Cut short on its way here. Not one line of it ran.
        }
    }

    if (!class_exists('zFramework\Run', false)) include(FRAMEWORK_PATH . '/run.php');
})((bool) ($framework['debug'] ?? $app_config['debug'] ?? false));
