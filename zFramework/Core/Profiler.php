<?php

namespace zFramework\Core;

/**
 * Where the framework reports how long a stage took, if anything is listening.
 *
 * Nothing listens by default and the class is not even loaded; the call sites ask
 * Run::timing() and get 0. The Profiling module sets a collector from its callback.
 *
 *   Profiler::listen(fn($stage, $ns) => ...);
 *
 * A stage is reported when it ends, so what ran inside one is reported before it.
 *
 * The framework knows nothing about who is collecting, so removing the module
 * removes the profiling with it.
 */
class Profiler
{
    /**
     * Called with (string $stage, float $nanoseconds, ?string $detail, array $more, float $ended)
     * for each measured stage; $ended is microtime(true).
     */
    private static ?\Closure $collector = null;

    /**
     * What was reported before anyone listened, or null when nobody is going to.
     */
    private static ?array $early = null;

    /**
     * hrtime() where the next lap() starts.
     */
    private static int $lap = 0;

    /**
     * Keep what is reported until listen() is called, which is not before boot is over:
     * without this boot is one number. Run::boot() calls it, with debug on only.
     *
     * @param array $before What is over already, as the collector is going to get it.
     * @return void
     */
    public static function watch(array $before = []): void
    {
        self::$early = $before;
        self::$lap   = hrtime(true);
    }

    /**
     * Start collecting, beginning with what watch() kept. Pass null to stop.
     *
     * @param \Closure|null $collector
     * @return void
     */
    public static function listen(?\Closure $collector): void
    {
        $early = self::$early ?? [];

        self::$collector = $collector;
        self::$early     = null;
        if ($collector) foreach ($early as $mark) $collector(...$mark);
    }

    /**
     * Is anything collecting? Check this before timing, so a stage costs nothing
     * to leave instrumented while profiling is off.
     *
     * @return bool
     */
    public static function active(): bool
    {
        return self::$collector !== null || self::$early !== null;
    }

    /**
     * Report a stage that has just ended.
     *
     * @param string              $stage
     * @param float               $nanoseconds
     * @param string|null         $detail      What ran: the statement of a query, without its values.
     * @param array|\Closure|null $more        Anything else worth knowing. A closure is called after the clock is read.
     * @return void
     */
    public static function mark(string $stage, float $nanoseconds, ?string $detail = null, array|\Closure|null $more = null): void
    {
        if (!self::active()) return;

        $mark = [$stage, $nanoseconds, $detail, [], microtime(true)];
        if ($more) $mark[3] = is_array($more) ? $more : $more();

        if (self::$collector) (self::$collector)(...$mark);
        else self::$early[] = $mark;
    }

    /**
     * Report everything since the last lap as one stage. Without a stage it only
     * starts the next one here.
     *
     * @param string|null $stage
     * @param string|null $detail
     * @return void
     */
    public static function lap(?string $stage = null, ?string $detail = null): void
    {
        if ($stage !== null) self::mark($stage, hrtime(true) - self::$lap, $detail);
        self::$lap = hrtime(true);
    }

    /**
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$collector = self::$early = null;
        self::$lap       = 0;
    }
}
