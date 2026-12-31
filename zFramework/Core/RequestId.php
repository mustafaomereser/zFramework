<?php

namespace zFramework\Core;

/**
 * One id for everything a request sets off: its log lines, its error report, the
 * jobs it queues and the calls it makes to other services.
 *
 * The one a proxy or a calling service sent in X-Request-Id, otherwise made up
 * here the first time something asks. A request that logs nothing has none.
 */
class RequestId
{
    private static ?string $id = null;

    public static function flushRequestState(): void
    {
        self::$id = null;
    }

    public static function get(): string
    {
        if (self::$id !== null) return self::$id;

        # It ends up in logs and in headers, so only what is safe in both. Anybody can
        # send one: it tells requests apart, it proves nothing.
        $sent = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        return self::$id = is_string($sent) && preg_match('/^[A-Za-z0-9._:\-]{8,64}\z/', $sent) ? $sent : bin2hex(random_bytes(8));
    }

    /**
     * Go on under another id, as the queue worker does with the one a job came with.
     *
     * @param string|null $id Null: a new one for the next to ask.
     */
    public static function set(?string $id): void
    {
        self::$id = $id;
    }
}
