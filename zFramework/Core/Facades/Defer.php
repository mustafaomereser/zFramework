<?php

namespace zFramework\Core\Facades;

/**
 * Run work after the response has been sent.
 *
 * Anything the user does not need to wait for - sending mail, writing stats,
 * warming a cache, calling a third party - can be handed to Defer::after().
 * Once the route is done, the response is flushed to the browser and the
 * queued jobs run with the connection already closed.
 *
 *   Defer::after(fn() => Mail::send($user), 'welcome-mail');
 *
 * A request that ends in an error drops what it deferred: the order that blew up
 * must not mail its confirmation. Pass `always: true` for work that has to run
 * however the page ended.
 *
 * What this is NOT: a queue. The worker stays busy until the jobs finish, so
 * the server's capacity is unchanged - the wait is hidden from the user, not
 * removed. And nothing is persisted: if the process dies after responding
 * (deploy, pm.max_requests recycle, fatal, request_terminate_timeout - which
 * counts this time too) the job is gone with no retry and no trace.
 *
 * So: fine for work whose loss is survivable (logs, counters, cache warming).
 * For work that must not be lost - mail, payment notifications - the job here
 * should be a queue push, not the task itself.
 */
class Defer
{
    /**
     * Queued jobs as [closure, label, always].
     */
    private static array $jobs = [];

    /**
     * Set once flush() starts, so late registrations do not get lost.
     */
    private static bool $closed = false;

    /**
     * A worker has its response sent and is resetting: what waited runs now.
     */
    private static bool $resetting = false;

    /**
     * $_SERVER and the rest as the request had them. A worker empties them before it
     * resets, and a job asks for ip() as it would under PHP-FPM.
     */
    private static ?array $request = null;

    /**
     * Jobs slower than this (ms) are logged - they are candidates for a queue.
     */
    private const SLOW_JOB_MS = 1000;

    /**
     * Time budget for everything queued, in seconds. PHP counts its own running
     * time on Linux, not time spent waiting on a socket: a service that never
     * answers is stopped by the timeout of the call, not by this.
     */
    private const TIME_LIMIT = 20;

    /**
     * Queue a job to run after the response is sent.
     *
     * @param \Closure $job
     * @param string   $label  Shown in slow/failed job logs.
     * @param bool     $always Run it even when the request ends in an error.
     * @return void
     */
    public static function after(\Closure $job, string $label = '', bool $always = false): void
    {
        # Registered from within a deferred job, or after flush already ran:
        # run it now rather than dropping it on the floor.
        if (self::$closed) {
            $job();
            return;
        }

        self::$jobs[] = [$job, $label, $always];
    }

    /**
     * Reopen for the next request.
     *
     * flush() leaves $closed true so late registrations run inline rather than
     * being queued for a flush that already happened. In a long-running worker
     * that flag has to be cleared, or every later request would run its deferred
     * work inline - defeating the point.
     *
     * Also where a worker runs its jobs: the response is with the visitor by now.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$resetting = true;
        try {
            self::flush();
        } finally {
            self::$jobs      = [];
            self::$closed    = self::$resetting = false;
            self::$request   = null;
        }
    }

    /**
     * Are there jobs waiting?
     * @return bool
     */
    public static function pending(): bool
    {
        return (bool) count(self::$jobs);
    }

    /**
     * Send the response, then run everything queued.
     *
     * Called once from Run::begin() after the route has finished. Safe to call
     * with nothing queued.
     *
     * @param bool $failed The request ended in an error: only `always` jobs run.
     * @return void
     */
    public static function flush(bool $failed = false): void
    {
        if (self::$closed) return;

        if ($failed) self::$jobs = array_filter(self::$jobs, fn($job) => $job[2]);

        # The body still has to leave, and it does when this returns. They run in
        # flushRequestState(), which comes after that.
        $worker = defined('ZF_WORKER');
        if ($worker && !self::$resetting) {
            if (!self::$jobs) return;
            Session::flush(); # the visitor's next request may meet another worker
            self::$request = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, $_REQUEST];
            return;
        }

        self::$closed = true;
        if (!count(self::$jobs)) return;

        # Write the session before the response is released: a job that takes a
        # second must not delay what the user's next request reads.
        Session::flush();

        self::release();

        # index.php disables the collector for request speed; background work can
        # run long enough to need it.
        gc_enable();

        # Not on the CLI: the limit would outlive the jobs and end a worker after
        # that much work, whoever's it was.
        if (PHP_SAPI !== 'cli') set_time_limit(self::TIME_LIMIT);

        if ($worker) {
            $now = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, $_REQUEST];
            if (self::$request) [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, $_REQUEST] = self::$request;
            ob_start(); # nobody is there to read what a job prints
        }

        foreach (self::$jobs as [$job, $label]) {
            $started = microtime(true);
            $timing  = \zFramework\Run::timing();
            try {
                $job();
            } catch (\Throwable $e) {
                # One bad job must not take the rest of the queue with it.
                self::report($e);
            } finally {
                if ($timing) \zFramework\Core\Profiler::mark('deferred', hrtime(true) - $timing, $label ?: 'unnamed job');
                $ms = round((microtime(true) - $started) * 1000);
                if ($ms > self::SLOW_JOB_MS)
                    self::report(new \Exception("Defer job `" . ($label ?: 'unnamed') . "` took {$ms}ms - consider a queue."));
            }
        }

        if ($worker) {
            ob_end_clean();
            [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, $_REQUEST] = $now;
        }

        self::$jobs = [];
    }

    /**
     * Hand the response to the client and close the connection, so the jobs run
     * without anyone waiting on them.
     *
     * Each SAPI has its own call. PHP-FPM: fastcgi_finish_request(). LiteSpeed's
     * own SAPI (LSAPI, the default on LiteSpeed and most cPanel hosts with it):
     * litespeed_finish_request() - fastcgi_finish_request() does not exist there,
     * and checking for it alone made every visitor wait out the deferred work.
     * Neither under the CLI dev server: the jobs still run, the user just waits for
     * them - same behaviour, different timing. A worker has nothing to release, its
     * response left before the jobs started.
     *
     * @return bool Whether the connection was closed.
     */
    private static function release(): bool
    {
        if (function_exists('litespeed_finish_request')) return (bool) litespeed_finish_request();
        if (function_exists('fastcgi_finish_request'))   return (bool) fastcgi_finish_request();
        return false;
    }

    /**
     * Record a failed or slow job without ending the loop.
     *
     * errorHandler() writes the log and then aborts, and the abort throws. That is
     * right in a request and meaningless here - the response left at
     * release(), so the signal has nothing to turn into a 500 and
     * would only skip every job still queued. From the finally block it would take
     * the job's own exception with it.
     *
     * @param \Throwable $e
     * @return void
     */
    private static function report(\Throwable $e): void
    {
        if (!function_exists('errorHandler')) return;

        # The log is written before the abort, so nothing is lost by dropping it.
        try {
            errorHandler($e);
        } catch (\zFramework\Core\ResponseSignal) {
        }
    }
}
