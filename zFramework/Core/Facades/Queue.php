<?php

namespace zFramework\Core\Facades;

use zFramework\Core\Facades\Queue\DatabaseDriver;
use zFramework\Core\Facades\Queue\RedisDriver;
use zFramework\Core\RequestId;

/**
 * Job queue, kept in Redis or in a database table.
 *
 * Work that must not be lost and must not be waited for - mail, payment
 * notifications, report generation - is pushed here and run by a separate
 * worker process:
 *
 *   Queue::push([SendWelcomeMail::class, 'handle'], ['user_id' => $user['id']]);
 *   php terminal queue work
 *
 * Unlike [Defer](Defer.php) this does free the web worker, and the job survives
 * the request that created it.
 *
 * A job is taken, run and only then removed. One whose worker died comes back
 * once its reservation runs out, so a job can start twice. What charges or ships
 * has three things against doing it twice: key(), the same on every attempt, for
 * the service it calls; once(), for a step that must not be repeated; and an
 * interrupted() method, which runs instead when an attempt was cut short.
 *
 * Jobs are a class and method plus a payload, never a closure - closures cannot
 * be serialised, so a queue that accepted them would only appear to work.
 *
 * With nowhere to keep jobs (framework.queue.driver is `sync`, or `redis` and
 * there is none) push() runs the job in this process: after the response in a
 * request, right away on the command line.
 */
class Queue
{
    public const DEFAULT_QUEUE = 'default';

    /**
     * What a job gets when neither its class nor framework.queue says otherwise.
     */
    private const DEFAULTS = ['tries' => 3, 'backoff' => [10, 60, 300], 'timeout' => 900, 'remember' => 86400];

    /**
     * The job being run, for key() and once(). Null outside of one.
     */
    private static ?array $running = null;

    /**
     * fake() only: what was pushed. Null when jobs are really queued.
     */
    private static ?array $fake = null;

    /**
     * For tests: a push is noted and nothing runs. pushed() says what there is;
     * run() with one of those does the job on the spot.
     *
     * @param bool $on False: back to the real queue.
     */
    public static function fake(bool $on = true): void
    {
        self::$fake = $on ? [] : null;
    }

    /**
     * The jobs pushed since fake(): job, payload, queue, delay, key.
     *
     * @param array|string|null $job Only these: a class, or [Class::class, 'method'].
     * @return array
     */
    public static function pushed(array|string|null $job = null): array
    {
        return array_values(array_filter(self::$fake ?? [], fn($entry) => $job === null || in_array(self::name($job), [self::name($entry['job']), self::jobClass($entry['job'])], true)));
    }

    /**
     * Where jobs are kept, or null when there is nowhere.
     *
     * @return DatabaseDriver|RedisDriver|null
     */
    private static function driver(): DatabaseDriver|RedisDriver|null
    {
        $driver = Config::framework('queue.driver');
        if (!is_string($driver)) $driver = 'redis';

        return match ($driver) {
            'redis'    => Redis::available('queue') ? new RedisDriver : null,
            'database' => new DatabaseDriver,
            'sync'     => null,
            default    => throw new \InvalidArgumentException("Queue: framework.queue.driver is `$driver`; use redis, database or sync."),
        };
    }

    /**
     * Is there somewhere to keep a job? Without it push() runs jobs itself.
     *
     * @return bool
     */
    public static function available(): bool
    {
        return self::$fake !== null || self::driver() !== null;
    }

    /**
     * Queue a job.
     *
     * On the database driver the row is written on the queue's own connection, so
     * a push inside a transaction there is only seen once it commits, and goes
     * with it when it rolls back.
     *
     * @param array|string $job     [Class::class, 'method'] or 'Class@method'
     * @param array        $payload Passed to the method. Must be serialisable.
     * @param string       $queue   Queue name; workers pick one.
     * @param int          $delay   Seconds before it may run. Ignored without a driver.
     * @param string|null  $key     Take this job once: a second push with the key does
     *                              nothing while the first waits, runs or sits among the
     *                              failed, and for framework.queue.remember seconds after
     *                              it is done. Ignored without a driver.
     * @return bool False only when the key was already taken.
     */
    public static function push(array|string $job, array $payload = [], string $queue = self::DEFAULT_QUEUE, int $delay = 0, ?string $key = null): bool
    {
        if ($key !== null && ($key === '' || strlen($key) > 190)) throw new \InvalidArgumentException('Queue: a key is 1 to 190 bytes.');

        $entry = [
            'id'        => $id = bin2hex(random_bytes(8)),
            'key'       => $key ?? $id,
            'keyed'     => $key !== null,
            'job'       => $job,
            'payload'   => $payload,
            'queue'     => $queue,
            'pushed_at' => date('Y-m-d H:i:s'),
            'attempts'  => 0,
            'request'   => RequestId::get(),
        ];

        if (self::$fake !== null) {
            if ($key !== null && in_array($key, array_column(self::$fake, 'key'), true)) return false;
            self::$fake[] = $entry + ['delay' => max(0, $delay)];
            return true;
        }

        $pushed = self::driver()?->push($entry, max(0, $delay));
        if ($pushed !== null) return $pushed;

        # Nowhere to keep it, or redis went away under the push: run it here rather
        # than dropping it. In a request that is after the response, so the visitor
        # does not wait; the command line has no response to wait for. `always`,
        # because a queued job would not have cared how the page ended either.
        if (PHP_SAPI === 'cli' && !defined('ZF_WORKER')) self::run($entry);
        else Defer::after(fn() => self::run($entry), self::name($job), always: true);

        return true;
    }

    /**
     * Take the next job. It stays reserved for this caller until done() or
     * retry(); left alone, it goes back to the queue when the reservation ends.
     *
     * @param string $queue
     * @param int    $timeout Seconds to wait for one; 0 waits forever, -1 not at all.
     * @return array|null
     */
    public static function pop(string $queue = self::DEFAULT_QUEUE, int $timeout = 5): ?array
    {
        return self::driver()?->pop($queue, $timeout);
    }

    /**
     * The job ran: remove it.
     *
     * @param array $entry
     * @return void
     */
    public static function done(array $entry): void
    {
        self::driver()?->done($entry);
    }

    /**
     * The job failed: put it back after its backoff, or, when that was the last
     * attempt, among the failed ones.
     *
     * @param array           $entry
     * @param int|null        $maxAttempts When the job class does not declare $tries.
     * @param \Throwable|null $error       Kept with the job.
     * @return bool True if it will be tried again.
     */
    public static function retry(array $entry, ?int $maxAttempts = null, ?\Throwable $error = null): bool
    {
        $backoff = array_values((array) self::setting($entry['job'], 'backoff'));
        $delay   = (int) ($backoff[min($entry['attempts'] ?? 0, count($backoff) - 1)] ?? 0);
        $entry['attempts'] = ($entry['attempts'] ?? 0) + 1;
        $message = $error ? get_class($error) . ': ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine() : '';

        if ($entry['attempts'] >= self::tries($entry, $maxAttempts)) {
            self::driver()?->fail($entry, $message);
            return false;
        }

        self::driver()?->release($entry, max(0, $delay));
        return true;
    }

    /**
     * How many attempts a job gets: its own $tries, then the caller's, then config.
     * One more for interrupted(), or a job with one attempt would never reach it.
     *
     * @param array    $entry
     * @param int|null $default
     * @return int
     */
    public static function tries(array $entry, ?int $default = null): int
    {
        return max(1, (int) (self::declared($entry['job'], 'tries') ?? $default ?? self::setting($entry['job'], 'tries')))
            + (!empty($entry['interrupted']) && method_exists(self::jobClass($entry['job']), 'interrupted') ? 1 : 0);
    }

    /**
     * `tries`, `backoff` or `timeout` for a job: the class's own public property,
     * then framework.queue, then the default.
     *
     * @param array|string $job
     * @param string       $key
     * @return mixed
     */
    public static function setting(array|string $job, string $key): mixed
    {
        return self::declared($job, $key) ?? Config::framework("queue.$key") ?? self::DEFAULTS[$key];
    }

    /**
     * Read from the class, not an instance: a constructor may open connections.
     */
    private static function declared(array|string $job, string $key): mixed
    {
        $class = self::jobClass($job);
        return class_exists($class) ? ((new \ReflectionClass($class))->getDefaultProperties()[$key] ?? null) : null;
    }

    private static function jobClass(array|string $job): string
    {
        $class = is_array($job) ? ($job[0] ?? '') : strtok($job, '@');
        return is_object($class) ? get_class($class) : (string) $class;
    }

    /**
     * Seconds a taken job stays with its worker. Past the timeout, so a job that is
     * still allowed to run is not handed to a second worker. A job without a
     * timeout gets a day.
     *
     * @param array|string $job
     * @return int
     */
    public static function reservation(array|string $job): int
    {
        $timeout = (int) self::setting($job, 'timeout');
        return $timeout > 0 ? $timeout + 60 : 86400;
    }

    /**
     * How many jobs are waiting, delayed ones included.
     *
     * @param string $queue
     * @return int
     */
    public static function size(string $queue = self::DEFAULT_QUEUE): int
    {
        return self::driver()?->size($queue) ?? 0;
    }

    /**
     * Jobs that used up their attempts, on every queue: the entry plus `error` and
     * `failed_at`.
     *
     * @return array
     */
    public static function failed(): array
    {
        return self::driver()?->failed() ?? [];
    }

    /**
     * Put failed jobs back on their queue with their attempts reset.
     *
     * @param string|null $id One job, or null for all of them.
     * @return int How many went back.
     */
    public static function retryFailed(?string $id = null): int
    {
        return self::driver()?->retryFailed($id) ?? 0;
    }

    /**
     * Delete failed jobs.
     *
     * @param string|null $id One job, or null for all of them.
     * @return int How many were deleted.
     */
    public static function forget(?string $id = null): int
    {
        return self::driver()?->forget($id) ?? 0;
    }

    /**
     * A job as it is shown: Class@method.
     *
     * @param array|string $job
     * @return string
     */
    public static function name(array|string $job): string
    {
        return is_array($job) ? implode('@', array_map(fn($part) => is_object($part) ? get_class($part) : (string) $part, $job)) : $job;
    }

    /**
     * The running job's key: the one it was pushed with, or its own. The same on
     * every attempt, so it is what a payment service wants as its idempotency key.
     *
     * @return string|null Null outside of a job.
     */
    public static function key(): ?string
    {
        return self::$running['key'] ?? null;
    }

    /**
     * Do a step of the running job once: an attempt after the one that finished it
     * gets the remembered result instead.
     *
     *   $charge = Queue::once('charge', fn() => $bank->charge($payload, Queue::key()));
     *
     * A worker killed between the step ending and the result being written leaves it
     * to run again, which is what the key is for. Work on the queue's own connection
     * can close that gap: once() inside a transaction there commits with it.
     *
     * Without a driver there is no second attempt, and the step simply runs.
     *
     * @param string   $step Unique within the job.
     * @param \Closure $work
     * @return mixed What $work returned. Closures are left out of a remembered array, and
     *               what cannot be serialised is remembered as null.
     */
    public static function once(string $step, \Closure $work): mixed
    {
        $entry = self::$running;
        if (!isset($entry['reserved'])) return $work();

        # Not knowing is not the same as not done: without an answer the job stops
        # here and is tried again.
        $driver = self::driver() ?? throw new \RuntimeException('Queue: the queue is unreachable, so what this job already did is unknown.');
        $steps  = $driver->steps($entry);
        if (array_key_exists($step, $steps)) return $steps[$step];

        $result = $work();

        try {
            serialize($keep = self::withoutClosures($result));
        } catch (\Throwable) {
            $keep = null;
        }
        $driver->remember($entry, [$step => $keep] + $steps);

        return $result;
    }

    /**
     * Rows carry their relations as closures.
     */
    private static function withoutClosures(mixed $value): mixed
    {
        return is_array($value) ? array_map(self::withoutClosures(...), array_filter($value, fn($item) => !$item instanceof \Closure)) : $value;
    }

    /**
     * Execute one job entry. One that was cut short before runs its class's
     * interrupted() instead, when there is one.
     *
     * @param array $entry
     * @return void
     * @throws \Throwable Whatever the job throws; the worker decides what to do.
     */
    public static function run(array $entry): void
    {
        $job = $entry['job'] ?? null;

        if (is_string($job) && str_contains($job, '@')) $job = explode('@', $job, 2);
        if (!is_array($job) || count($job) !== 2) throw new \InvalidArgumentException('Queue: a job must be [Class::class, \'method\'] or \'Class@method\'.');

        [$class, $method] = $job;
        if (!class_exists($class)) throw new \RuntimeException("Queue: job class `$class` not found.");

        $instance = new $class;
        if (!method_exists($instance, $method)) throw new \RuntimeException("Queue: `$class` has no method `$method`.");

        if (!empty($entry['interrupted']) && method_exists($instance, 'interrupted')) $method = 'interrupted';

        $outer         = self::$running;
        self::$running = $entry;
        try {
            $instance->{$method}($entry['payload'] ?? []);
        } finally {
            self::$running = $outer;
        }
    }
}
