<?php

namespace zFramework\Core\Facades;

class Response
{
    /**
     * Response type list
     */
    const list = [
        'json' => 'application/json'
    ];

    /**
     * For each response
     */
    static $addinationals = [];

    /**
     * Headers collected when PHP cannot send them itself (CLI SAPI).
     */
    private static array $headers = [];

    /**
     * Whether this request said anything about caching. Left false, the response
     * is treated as live and told not to be stored anywhere.
     */
    private static bool $cacheDeclared = false;

    /**
     * Seconds the page asked to be cached for, 0 when it did not ask. Set by
     * Page::cache(), read by Page after the route has run.
     */
    private static int $cacheTtl = 0;

    /**
     * The name Page::cache() tagged this page with, so it can be dropped by
     * something other than its url.
     */
    private static ?string $cacheName = null;

    /**
     * A body in parts that a worker still has to send, see stream().
     */
    private static ?\Generator $stream = null;

    /**
     * Send a response header, or collect it when there is nothing to send to.
     *
     * Under FPM this is header(). Under the CLI SAPI - which is what a
     * long-running worker runs as - header() is silently ignored, so the value is
     * kept here and the worker attaches it to the response instead.
     *
     * Framework code should go through this rather than header() directly, or
     * the header will vanish in a long-running worker.
     *
     * @param string $name
     * @param string $value
     * @param bool   $replace
     * @return void
     */
    public static function header(string $name, string $value, bool $replace = true): void
    {
        # Setting it by hand counts as declaring it, so the live-by-default
        # value is not put back over the top of it.
        if (strcasecmp($name, 'Cache-Control') === 0) self::$cacheDeclared = true;

        if (PHP_SAPI !== 'cli') {
            if (!headers_sent()) header("$name: $value", $replace);
            return;
        }

        if ($replace) self::$headers = array_values(array_filter(self::$headers, fn($header) => strcasecmp($header[0], $name) !== 0));
        self::$headers[] = [$name, $value];
    }

    /**
     * Headers collected during this request, as [name, value] pairs.
     * @return array
     */
    public static function headers(): array
    {
        # Under FPM bootstrap.php already sent the live-by-default headers with
        # header(); under the CLI SAPI that call does nothing, so the same
        # default is supplied here, where the worker reads them.
        if (!self::$cacheDeclared) return array_merge([
            ['Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0'],
            ['Pragma', 'no-cache'],
        ], self::$headers);

        return self::$headers;
    }

    /**
     * The name this response was tagged with, or null.
     *
     * @param string|null $set
     * @return string|null
     */
    public static function cacheName(?string $set = null): ?string
    {
        if ($set !== null) self::$cacheName = $set;
        return self::$cacheName;
    }

    /**
     * Forget a collected header. Only meaningful under the CLI SAPI, where
     * headers are a list rather than something PHP holds; header_remove() is
     * the equivalent everywhere else.
     *
     * @param string $name
     * @return void
     */
    public static function dropHeader(string $name): void
    {
        self::$headers = array_values(array_filter(self::$headers, fn($header) => strcasecmp($header[0], $name) !== 0));
    }

    /**
     * Seconds this response declared, or 0.
     *
     * Page::cache() sets it through here rather than keeping its own static:
     * this class is already cleared between requests, and a ttl left standing
     * in a worker would cache the next page for the wrong length - or at all.
     *
     * @param int|null $set
     * @return int
     */
    public static function cacheTtl(?int $set = null): int
    {
        if ($set !== null) self::$cacheTtl = max(0, $set);
        return self::$cacheTtl;
    }

    /**
     * Set the response status.
     *
     * http_response_code() works under CLI as a plain getter/setter, so it is
     * used as the store either way - no separate bookkeeping needed.
     *
     * @param int|null $code
     * @return int
     */
    public static function status(?int $code = null): int
    {
        # A command that has printed something has no response to set it on.
        if ($code !== null && !(PHP_SAPI === 'cli' && headers_sent())) http_response_code($code);
        return (int) (http_response_code() ?: 200);
    }

    /**
     * Drop payload additions and collected headers.
     *
     * json() clears the additions as it writes, so anything left here belongs to
     * a request that added some and never sent a json response.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$addinationals = [];
        self::$headers       = [];
        self::$cacheDeclared = false;
        self::$cacheTtl      = 0;
        self::$cacheName     = null;
        self::$stream        = null;

        # http_response_code() is process-wide, not request-wide. In a worker a 404
        # set by one request stays set, and every later response carries it - the
        # body is right, the status is somebody else's.
        if (PHP_SAPI === 'cli') http_response_code(200);
    }

    /**
     * Send the body in parts, each one as soon as it is there.
     *
     *   Response::stream(function () {
     *       foreach ($rows as $i => $row) {
     *           work($row);
     *           yield "$i\n";
     *       }
     *   }, 'text/plain');
     *
     * The page ends here, like with redirect(). Up to its first yield the closure is
     * ordinary code: an exception is an error page, abort() and redirect() work, and
     * headers, cookies and the session can be changed. After it they are with the
     * browser already, and an error can only cut the response short.
     *
     * @param \Closure $parts   Yields strings.
     * @param string   $type    Content-Type.
     * @param array    $headers name => value. nginx passes the parts on at once
     *                          because of X-Accel-Buffering: no; 'yes' lets it collect them.
     * @return never
     */
    public static function stream(\Closure $parts, string $type = 'text/html; charset=UTF-8', array $headers = []): never
    {
        $stream = self::parts($parts);
        $stream->valid(); # runs it up to the first yield

        # Page would store the empty body.
        self::$cacheTtl = 0;

        throw new \zFramework\Core\ResponseSignal(0, $headers + ['Content-Type' => $type, 'X-Accel-Buffering' => 'no'], '', $stream);
    }

    /**
     * @param \Closure $make
     * @return \Generator
     */
    private static function parts(\Closure $make): \Generator
    {
        $begun = false;
        try {
            $parts = $make();
            if (!is_iterable($parts)) throw new \InvalidArgumentException('Response::stream() wants a closure that yields the parts.');
            foreach ($parts as $part) {
                $begun = true;
                yield (string) $part;
            }
        } catch (\Throwable $e) {
            if (!$begun) throw $e;
            if ($e instanceof \zFramework\Core\ResponseSignal) return; # too late for another page

            # Logged as usual; its page has no place in the middle of this one.
            ob_start(fn() => '');
            try {
                errorHandler($e);
            } catch (\zFramework\Core\ResponseSignal) {
            } finally {
                ob_end_clean();
            }
            throw $e;
        }
    }

    /**
     * Send the parts, or keep them for the worker, which sends them itself.
     *
     * @param \Generator $stream
     * @return void
     */
    public static function send(\Generator $stream): void
    {
        if (defined('ZF_WORKER')) {
            self::$stream = $stream;
            return;
        }

        if (PHP_SAPI !== 'cli') {
            # The session cookie is a header, and they go out with the first part.
            if (class_exists(Session::class, false)) Session::flush();
            while (ob_get_level() && @ob_end_clean());
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') return;
        }

        try {
            foreach ($stream as $part) {
                echo $part;
                flush();
            }
        } catch (\Throwable) {
            # In the log already, see parts().
        }
    }

    /**
     * The parts a worker has to send for this request, null when the body is ordinary.
     *
     * @return \Generator|null
     */
    public static function takeStream(): ?\Generator
    {
        $stream       = self::$stream;
        self::$stream = null;
        return $stream;
    }

    /**
     * Addinational parameter
     * @param string $key
     * @param mixed $data
     * @return self
     */
    public static function addination(string $key, mixed $data)
    {
        self::$addinationals[$key] = $data;
        return new self();
    }

    /**
     * Result Method
     * @param string $type
     * @param array $data
     * @param ?string $flags
     * @return string|mixed
     */
    private static function do(string $type, array $data = [], ?string $flags = null)
    {
        # Through self::header(), not header(): under CLI the latter is dropped and
        # a json response would arrive without its content type - jQuery then hands
        # the caller a string, so `response.alerts` is undefined and the callback
        # dies on it.
        self::header('Content-Type', self::list[$type]);

        switch ($type) {
            case 'json':
                # Defaults to on, which is what config/response.php shipped with -
                # an installation carrying neither file should behave as it always
                # did rather than quietly stop sending alerts.
                if (Config::framework('response.ajax.include-alerts') ?? true) $data['alerts'] = Alerts::get();
                $data = json_encode($data + self::$addinationals, JSON_UNESCAPED_UNICODE | $flags);
                self::$addinationals = [];
                break;
        }

        return $data;
    }

    /**
     * Type Json
     * @param array $data
     * @param ?string $flags
     */
    public static function json(array $data, ?string $flags = null)
    {
        return self::do(__FUNCTION__, $data, $flags);
    }
}
