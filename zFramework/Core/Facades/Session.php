<?php

namespace zFramework\Core\Facades;

class Session
{
    private static ?array $cache = null;
    private static bool $dirty   = false;

    /**
     * Keys this request set or deleted: the only ones flush() writes.
     */
    private static array $changed = [];

    /**
     * What was stored when a new visitor's session was opened and left open; null
     * once it is closed. See load().
     */
    private static ?array $held = null;

    /**
     * Whether the shutdown flush is already registered. PHP keeps every
     * registration, and load() runs once per request: under a worker that was
     * one retained callback per request, ~115 bytes each, for the life of the
     * process. Once per process is enough - flush() is a no-op when clean.
     */
    private static bool $flushRegistered = false;

    /**
     * Load session into memory once, release the lock immediately.
     * Registers a shutdown flush so the lock is never held during request execution.
     *
     * A visitor without a session cookie is the exception: nobody else knows the
     * new id, so there is no one to lock out, and the session stays open until
     * flush() instead of being written, opened and read a second time.
     */
    private static function load(): void
    {
        if (self::$cache !== null) return;

        # A terminal command, a scheduled task, a cron script: no visitor, no
        # cookie, and output already on the console - session_start() only
        # warned "headers already sent" into the cron mail. Kept in memory for
        # the process instead, so Alerts and the like still work. A worker runs
        # under the CLI SAPI too but serves real visitors; it keeps the session.
        if (PHP_SAPI === 'cli' && !defined('ZF_WORKER')) {
            self::$cache = $_SESSION ?? [];
            return;
        }

        $timing = self::timing();
        $new    = session_status() === PHP_SESSION_NONE && !isset($_COOKIE[session_name()]) && !defined('ZF_WORKER');

        if (session_status() === PHP_SESSION_NONE) {
            # PHP's session module sends its own Cache-Control and a 1981 Expires
            # unless the limiter is empty. Those landed on top of whatever the
            # page had declared, so a cacheable page that happened to touch the
            # session silently became uncacheable. Caching is the framework's
            # call now - see Response::cache().
            session_cache_limiter('');
            self::cookieParams();
            session_start();
        }
        self::$cache = $_SESSION ?? [];
        if ($new && session_status() === PHP_SESSION_ACTIVE) self::$held = self::$cache;
        else session_write_close();
        if ($timing) \zFramework\Core\Profiler::mark('session', hrtime(true) - $timing, 'read');

        if (!self::$flushRegistered) {
            self::$flushRegistered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /**
     * Run::timing() for a class that is also used without the framework around it.
     */
    private static function timing(): int
    {
        return class_exists(\zFramework\Core\Profiler::class, false) && \zFramework\Core\Profiler::active() ? hrtime(true) : 0;
    }

    /**
     * PHPSESSID with the same flags as the framework's own cookies: HttpOnly,
     * SameSite=Lax, Secure when the request is https. PHP's defaults send it
     * readable from javascript and over either scheme.
     *
     * @return void
     */
    private static function cookieParams(): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') return;
        $current = session_get_cookie_params();
        session_set_cookie_params([
            'lifetime' => $current['lifetime'],
            'path'     => $current['path'] ?: '/',
            'domain'   => $current['domain'],
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Write dirty cache back to session storage.
     * Called once at request end via shutdown function.
     * @return void
     */
    public static function flush(): void
    {
        if (self::$cache === null) return;
        $timing = self::timing();
        if (!self::$dirty) {
            if (self::$held !== null) {
                self::reopen();
                session_write_close();
                if ($timing) \zFramework\Core\Profiler::mark('session', hrtime(true) - $timing, 'written');
            }
            return;
        }

        # Memory only outside a request; see load().
        if (PHP_SAPI === 'cli' && !defined('ZF_WORKER')) {
            self::$dirty = false;
            return;
        }

        self::reopen();
        self::merge();
        self::$dirty = false;
        session_write_close();
        if ($timing) \zFramework\Core\Profiler::mark('session', hrtime(true) - $timing, 'written');
    }

    /**
     * Have the session open with what is stored in it. One held open since load()
     * goes back to what it held: $_SESSION written past this class never counted.
     *
     * @return void
     */
    private static function reopen(): void
    {
        if (session_status() === PHP_SESSION_NONE) session_start();
        elseif (self::$held !== null) $_SESSION = self::$held;

        self::$held = null;
    }

    /**
     * Put this request's changes on top of the session as it is now.
     *
     * The lock is released right after reading, so another request of the same
     * visitor may have written in between. Writing the whole copy back would undo
     * that; only the keys changed here are written. Same key twice: the last wins.
     *
     * @return void
     */
    private static function merge(): void
    {
        foreach (self::$changed as $key => $true) {
            if (array_key_exists($key, self::$cache)) $_SESSION[$key] = self::$cache[$key];
            else unset($_SESSION[$key]);
        }

        # An object may have been changed in place, without a set().
        foreach (self::$cache as $key => $value) if (is_object($value)) $_SESSION[$key] = $value;

        self::$cache   = $_SESSION;
        self::$changed = [];
    }

    /**
     * Give the session a new id, keeping what is in it.
     *
     * Called on sign-in and sign-out. An id that was known before - planted in
     * the visitor's browser, or read off a shared machine - stops meaning
     * anything: the old record is deleted, and the new id is not one anyone has
     * seen. Alerts and the like move along with it.
     *
     * @return void
     */
    public static function regenerate(): void
    {
        # Memory only outside a request; see load(). Nothing to renumber.
        if (PHP_SAPI === 'cli' && !defined('ZF_WORKER')) return;

        # The new id has to reach the browser as a cookie. Under FPM the request
        # buffer keeps headers unsent until shutdown (Run::handle()); a worker
        # sends the cookie itself whenever session_id() moved.
        if (headers_sent()) return;

        self::load();

        if (session_status() === PHP_SESSION_NONE) {
            session_cache_limiter('');
            self::cookieParams();
        }
        self::reopen();

        # What this request has changed so far goes along to the new id.
        self::merge();
        session_regenerate_id(true);
        session_write_close();
        self::$dirty = false;
    }

    /**
     * Drop the in-memory session so the next request loads its own.
     *
     * flush() is called first: a long-running worker has no script shutdown, so
     * the shutdown function registered by load() would never fire and pending
     * changes would be lost rather than written.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::flush();

        self::$cache   = null;
        self::$changed = [];
        self::$dirty   = false;
    }

    /**
     * Does this visitor have a session? Answered without opening one.
     *
     * @return bool
     */
    public static function exists(): bool
    {
        return self::$cache !== null || session_status() !== PHP_SESSION_NONE || isset($_COOKIE[session_name()]);
    }

    /**
     * Run a closure with direct $_SESSION access (for nested array manipulation).
     * Syncs cache ↔ $_SESSION around the callback.
     * @param \Closure $callback
     * @return mixed
     */
    public static function callback(\Closure $callback): mixed
    {
        self::load();
        $_SESSION    = self::$cache;
        $result      = $callback();

        # Dirty only when the closure changed something. Marked unconditionally,
        # a read - JustOneTime::get() with nothing stored, the error page reading
        # the session - forced a session_start() and a write at shutdown, handing
        # an anonymous visitor a session file and a cookie for looking.
        if ($_SESSION !== self::$cache) {
            foreach ($_SESSION + self::$cache as $key => $value)
                if (!array_key_exists($key, $_SESSION) || !array_key_exists($key, self::$cache) || $_SESSION[$key] !== self::$cache[$key]) self::$changed[$key] = true;

            self::$cache = $_SESSION;
            self::$dirty = true;
        }

        return $result;
    }

    /**
     * Set a session value.
     * @param string $key
     * @param mixed  $value
     * @return self
     */
    public static function set(string $key, mixed $value): self
    {
        self::load();
        self::$cache[$key]   = $value;
        self::$changed[$key] = true;
        self::$dirty         = true;
        return new self();
    }

    /**
     * Get a session value.
     * @param string $key
     * @return mixed
     */
    public static function get(string $key): mixed
    {
        self::load();
        return self::$cache[$key] ?? null;
    }

    /**
     * Delete a session key.
     * @param string $key
     * @return self
     */
    public static function delete(string $key): self
    {
        # A visitor with no session cookie has nothing stored under any key, so
        # there is nothing here to delete - and finding that out through load()
        # would cost the whole session: a file on disk, a Set-Cookie, and the
        # no-store/no-cache headers PHP's cache limiter sends with every
        # session_start(). That matters because Run::handle() clears alerts and
        # one-time data after every request, including requests that never
        # touched the session at all - a landing page ends up uncacheable, and
        # every anonymous visitor leaves a session file behind.
        #
        # The status check covers a session opened by something other than
        # load(), where $cache is null but the data is real.
        if (!self::exists()) return new self();

        self::load();

        # Deleting a key that is not there changes nothing, so the session is not
        # marked dirty and no write happens at shutdown. Worth the check: the
        # framework clears alerts and one-time data after every request, and
        # without it a request that never used the session would still write one
        # - taking the session lock, which serialises that visitor's other
        # requests while it is held.
        if (!array_key_exists($key, self::$cache)) return new self();

        unset(self::$cache[$key]);
        self::$changed[$key] = true;
        self::$dirty         = true;
        return new self();
    }
}
