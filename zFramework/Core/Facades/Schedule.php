<?php

namespace zFramework\Core\Facades;

/**
 * Scheduled tasks, driven by one crontab line.
 *
 *   * * * * * cd /path/to/app && php terminal schedule run >> /dev/null 2>&1
 *
 * Everything else lives under schedule/ at the project root, in code you can
 * read, instead of a crontab nobody remembers editing:
 *
 *   Schedule::daily('03:00', fn() => Backup::run(), 'nightly-backup');
 *   Schedule::everyMinutes(5, fn() => (new Stats)->rollUp(), 'stats');
 *   Schedule::cron('0 9 * * 1', fn() => Mail::send(...), 'monday-report');
 *
 * Nothing here is reachable from a web request - schedule/ is only included
 * by the terminal command, so those files cost a served request nothing.
 *
 * Two things it does that a raw crontab does not: it will not start a task that
 * is still running from last time, and it will not run one twice if cron fires
 * twice in the same minute.
 */
class Schedule
{
    /**
     * Registered tasks: [expression, job, name].
     */
    private static array $tasks = [];

    /**
     * Where locks and last-run marks live.
     */
    private static ?string $dir = null;

    /**
     * Register a task by cron expression.
     *
     * Five fields - minute hour day-of-month month day-of-week - supporting
     * `*`, `*​/n`, `a,b,c` and `a-b`. Day-of-week is 0-6 with 0 as Sunday, and
     * 7 also accepted for Sunday.
     *
     * @param string   $expression
     * @param \Closure $job
     * @param string   $name Used for the lock, the last-run mark and the log line.
     * @return void
     */
    public static function cron(string $expression, \Closure $job, string $name): void
    {
        self::$tasks[] = [$expression, $job, $name];
    }

    public static function everyMinute(\Closure $job, string $name): void
    {
        self::cron('* * * * *', $job, $name);
    }

    /**
     * @param int $minutes 5 → at :00, :05, :10 ...
     */
    public static function everyMinutes(int $minutes, \Closure $job, string $name): void
    {
        self::cron('*/' . max(1, $minutes) . ' * * * *', $job, $name);
    }

    public static function hourly(int $minute, \Closure $job, string $name): void
    {
        self::cron("$minute * * * *", $job, $name);
    }

    /**
     * @param string $at 'HH:MM'
     */
    public static function daily(string $at, \Closure $job, string $name): void
    {
        [$hour, $minute] = self::time($at);
        self::cron("$minute $hour * * *", $job, $name);
    }

    /**
     * @param int    $dayOfWeek 0 Sunday .. 6 Saturday
     * @param string $at        'HH:MM'
     */
    public static function weekly(int $dayOfWeek, string $at, \Closure $job, string $name): void
    {
        [$hour, $minute] = self::time($at);
        self::cron("$minute $hour * * $dayOfWeek", $job, $name);
    }

    /**
     * @param int    $dayOfMonth 1..31
     * @param string $at         'HH:MM'
     */
    public static function monthly(int $dayOfMonth, string $at, \Closure $job, string $name): void
    {
        [$hour, $minute] = self::time($at);
        self::cron("$minute $hour $dayOfMonth * *", $job, $name);
    }

    /**
     * Everything registered, for `schedule list`.
     *
     * @return array
     */
    public static function tasks(): array
    {
        return self::$tasks;
    }

    /**
     * Whether a task's expression matches a moment.
     *
     * @param string   $expression
     * @param int|null $at Unix time; now when null.
     * @return bool
     */
    public static function due(string $expression, ?int $at = null): bool
    {
        $at     = $at ?? time();
        $fields = preg_split('/\s+/', trim($expression));

        if (count($fields) !== 5) return false;

        $now = [
            (int) date('i', $at),   # minute
            (int) date('G', $at),   # hour
            (int) date('j', $at),   # day of month
            (int) date('n', $at),   # month
            (int) date('w', $at),   # day of week, 0 = Sunday
        ];

        # Where each field starts counting. `*/2` steps from the field's own minimum,
        # so on day-of-month it means 1,3,5 - not the even days a plain modulo gives.
        $minimums = [0, 0, 1, 1, 0];

        # Names as crontab writes them: jan-dec, sun-sat.
        $fields[3] = strtr(strtolower($fields[3]), array_combine(['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], range(1, 12)));
        $fields[4] = strtr(strtolower($fields[4]), array_combine(['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'], range(0, 6)));

        foreach ([0, 1, 3] as $index)
            if (!self::fieldMatches($fields[$index], $now[$index], $minimums[$index])) return false;

        # Day-of-month and day-of-week as crontab(5) reads them: when both are
        # restricted the task runs on EITHER, not on the rare day that is both.
        # `0 0 1 * 1` is the first of the month and every Monday; AND-ed, it ran
        # on the first only when that was a Monday.
        $dom = self::fieldMatches($fields[2], $now[2], $minimums[2]);
        $dow = self::fieldMatches($fields[4], $now[4], $minimums[4], true);

        if ($fields[2][0] !== '*' && $fields[4][0] !== '*') return $dom || $dow;

        return $dom && $dow;
    }

    /**
     * Run everything due now.
     *
     * @param callable|null $report Called with (name, status, message) per task.
     * @return int How many ran.
     */
    public static function run(?callable $report = null): int
    {
        $ran = 0;

        # One reading of the clock for the whole tick. due() was left to call time()
        # itself, so a task that took two minutes moved the clock under everything
        # queued behind it - a daily('03:00') sitting after a slow backup was asked
        # whether it was due at 03:02, said no, and did not run that day at all.
        $at     = time();
        $minute = date('YmdHi', $at);

        foreach (self::$tasks as [$expression, $job, $name]) {
            if (!self::due($expression, $at)) continue;

            # Cron firing twice in the same minute, or `schedule run` invoked by
            # hand while the crontab entry is also running.
            $mark = self::dir() . '/' . sha1($name) . '.last';
            if (@file_get_contents($mark) === $minute) {
                $report && $report($name, 'skipped', 'already ran this minute');
                continue;
            }

            $lock = @fopen(self::dir() . '/' . sha1($name) . '.lock', 'c');

            # Still running from a previous tick. Skipping is the right answer -
            # two copies of a backup are worse than a late one.
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                if ($lock) fclose($lock);
                $report && $report($name, 'locked', 'previous run still going');
                continue;
            }

            @file_put_contents($mark, $minute);

            $started = microtime(true);

            try {
                $job();
                $status  = 'ok';
                $message = round((microtime(true) - $started) * 1000) . ' ms';
            } catch (\Throwable $e) {
                $status  = 'failed';
                $message = $e->getMessage();

                # One failing task must not take the rest of the tick with it.
                Log::error("Scheduled task `$name` failed.", ['error' => $e->getMessage()]);
            }

            flock($lock, LOCK_UN);
            fclose($lock);

            $ran++;
            $report && $report($name, $status, $message);
        }

        return $ran;
    }

    /**
     * @param string $at 'HH:MM'
     * @return array{0: int, 1: int}
     */
    private static function time(string $at): array
    {
        [$hour, $minute] = array_pad(explode(':', $at), 2, '0');

        return [(int) $hour, (int) $minute];
    }

    /**
     * One cron field against one value.
     *
     * @param string $field
     * @param int    $value
     * @param bool   $isDayOfWeek 7 means Sunday there, as it does in crontab.
     * @return bool
     */
    private static function fieldMatches(string $field, int $value, int $minimum = 0, bool $isDayOfWeek = false): bool
    {
        foreach (explode(',', $field) as $part) {
            $step = 1;

            if (str_contains($part, '/')) {
                [$part, $stepText] = explode('/', $part, 2);
                $step = max(1, (int) $stepText);
            }

            if ($part === '*' || $part === '') {
                if (($value - $minimum) % $step === 0) return true;
                continue;
            }

            if (str_contains($part, '-')) {
                [$from, $to] = array_map('intval', explode('-', $part, 2));
            } else {
                $from = $to = (int) $part;
            }

            if ($from > $to) continue;

            # 0 and 7 both mean Sunday, but rewriting the bound turned 5-7 into 5..0,
            # a range that matches nothing - so the days are walked and only the value
            # compared is folded. The widest field here is 0-59, so this is cheap.
            for ($candidate = $from; $candidate <= $to; $candidate += $step)
                if (($isDayOfWeek && $candidate === 7 ? 0 : $candidate) === $value) return true;
        }

        return false;
    }

    /**
     * @return string
     */
    private static function dir(): string
    {
        if (self::$dir !== null) return self::$dir;

        global $storage_path;
        self::$dir = ($storage_path ?: FRAMEWORK_PATH . '/storage') . '/schedule';

        if (!is_dir(self::$dir)) @mkdir(self::$dir, 0755, true);

        return self::$dir;
    }
}
