<?php

/**
 * The application for php-application-server, see server.json.
 *
 * Boots once per worker and then answers requests in the same process. The server
 * has filled the superglobals and cleans them up afterwards; what is left to do
 * here is the framework's part.
 *
 * Nothing loads this file unless that server is started: `php terminal run server`.
 */

use zFramework\Core\Facades\Response;
use zFramework\Run;

define('BASE_PATH', dirname(__DIR__, 2));
define('PUBLIC_DIR', BASE_PATH . '/public_html');

# Tells the framework this CLI process serves HTTP and must survive: the error callback
# in config/framework.php checks it before it calls die().
define('ZF_WORKER', true);

# Read during boot, before there is a request.
$_SERVER = array_merge($_SERVER, App::SERVER, [
    'REQUEST_URI'     => '/',
    'REQUEST_METHOD'  => 'GET',
    'SERVER_NAME'     => 'localhost',
    'HTTP_HOST'       => 'localhost',
    'SERVER_PROTOCOL' => 'HTTP/1.1',
    'QUERY_STRING'    => '',
    'HTTPS'           => 'off',
]);

# The CLI SAPI has no getallheaders(), and application code written for FPM calls it.
if (!function_exists('getallheaders')) {
    function getallheaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value)
            if (str_starts_with($key, 'HTTP_')) $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))))] = $value;
        return $headers;
    }
}

# Here and not in the constructor: it defines globals the framework reads.
include BASE_PATH . '/zFramework/bootstrap.php';

class App
{
    public const SERVER = [
        'SCRIPT_NAME'     => '/index.php',
        'PHP_SELF'        => '/index.php',
        'SCRIPT_FILENAME' => PUBLIC_DIR . '/index.php',
        'DOCUMENT_ROOT'   => PUBLIC_DIR,
    ];

    public function __construct()
    {
        Run::boot();
    }

    public function handle(object $request, bool $keepAlive): string|iterable
    {
        $_SERVER = self::SERVER + $_SERVER + ['HTTPS' => 'off'];
        $secure  = $_SERVER['HTTPS'] === 'off' ? '' : '; Secure';

        $sent = $_COOKIE[session_name()] ?? '';
        session_id(is_string($sent) && preg_match('/^[-,a-zA-Z0-9]{1,256}$/D', $sent) ? $sent : '');

        # As public_html/index.php does on every response.
        Response::header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        Response::header('Pragma', 'no-cache');

        ob_start();
        Run::handle();
        $body   = (string) ob_get_clean();
        $stream = Response::takeStream();

        $head = 'HTTP/1.1 ' . Response::status() . " \r\n";
        $type = false;
        foreach (Response::headers() as [$name, $value]) {
            # header() refuses these too: a line break in a value would start a header of the visitor's choice.
            if (strpbrk("$name$value", "\r\n\0") !== false) {
                error_log("The header $name has a line break in it and was not sent.");
                continue;
            }
            if (!$stream && strcasecmp($name, 'Content-Length') === 0) continue;
            if (strcasecmp($name, 'Content-Type') === 0) $type = true;
            $head .= "$name: $value\r\n";
        }
        if (!$type) $head .= "Content-Type: text/html; charset=UTF-8\r\n";

        # PHP can not send its session cookie from here.
        if (($id = (string) session_id()) !== '' && $id !== $sent)
            $head .= 'Set-Cookie: ' . session_name() . "=$id; Path=/$secure; HttpOnly; SameSite=Lax\r\n";

        if ($stream) return $this->parts($head . 'Connection: ' . ($keepAlive ? 'keep-alive' : 'close') . "\r\n\r\n", $stream);

        return $head . 'Connection: ' . ($keepAlive ? 'keep-alive' : 'close') . "\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body";
    }

    /** The server sends each part before it asks for the next. */
    private function parts(string $head, Generator $stream): Generator
    {
        yield $head;
        foreach ($stream as $part) yield $part;
    }

    /** Hand nothing to the next request, see Run::resetState(). */
    public function reset(): void
    {
        Run::resetState();
    }

    /**
     * How many workers the database has connections for, null as long as there is none to ask.
     * A fifth stays free for the terminal, the queue and a reload, which has two sets for a moment.
     */
    public function maxWorkers(): ?int
    {
        $limits = $hosts = [];
        $host   = fn(string $dsn) => preg_replace('/(^|[:;])(dbname|charset)=[^;]*;?/i', '$1', $dsn);
        foreach ($GLOBALS['databases']['connections'] ?? [] as $name => $connection)
            $hosts[$name] = $host(($connection instanceof PDO ? $GLOBALS['databases']['dsn'][$name] ?? $connection : $connection)[0] ?? '');

        foreach ($GLOBALS['databases']['connections'] ?? [] as $name => $connection) {
            if (!$connection instanceof PDO) continue;
            try {
                $allowed = match ($connection->getAttribute(PDO::ATTR_DRIVER_NAME)) {
                    'mysql' => min(array_filter($connection->query('SELECT @@max_connections, @@max_user_connections')->fetch(PDO::FETCH_NUM))),
                    'pgsql' => $connection->query("SELECT current_setting('max_connections')")->fetchColumn(),
                };
                # Entries on the same server share its connections, and a worker may open one for each.
                $limits[] = (int) ($allowed * 0.8 / count(array_keys($hosts, $hosts[$name], true)));
            } catch (Throwable) {
                # Not a reason to lose the worker: max-workers applies.
            }
        }
        return $limits ? max(1, min($limits)) : null;
    }
}
