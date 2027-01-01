<?php

namespace zFramework\Core;

/**
 * Where the framework reports how long a stage took, if anything is listening.
 *
 * Nothing listens by default: $collector is null, mark() returns immediately,
 * and the call sites cost one comparison. The Profiling module sets a collector
 * during boot when framework.profiling is enabled.
 *
 *   Profiler::listen(fn($stage, $ns) => ...);
 *
 * The framework knows nothing about who is collecting, so removing the module
 * removes the profiling with it.
 */
class Profiler
{
    /**
     * Called with (string $stage, float $nanoseconds, ?string $detail) for each measured stage.
     */
    private static ?\Closure $collector = null;

    /**
     * Start collecting. Pass null to stop.
     *
     * @param \Closure|null $collector
     * @return void
     */
    public static function listen(?\Closure $collector): void
    {
        self::$collector = $collector;
    }

    /**
     * Is anything collecting? Check this before timing, so a stage costs nothing
     * to leave instrumented while profiling is off.
     *
     * @return bool
     */
    public static function active(): bool
    {
        return self::$collector !== null;
    }

    /**
     * Report a stage that has just ended: 'controller', 'view', and with debug on
     * 'query' for each statement.
     *
     * @param string      $stage
     * @param float       $nanoseconds
     * @param string|null $detail      What ran: the statement of a query, without its values.
     * @return void
     */
    public static function mark(string $stage, float $nanoseconds, ?string $detail = null): void
    {
        if (self::$collector === null) return;

        (self::$collector)($stage, $nanoseconds, $detail);
    }

    /**
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$collector = null;
    }
}
