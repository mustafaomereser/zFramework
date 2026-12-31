<?php

namespace zFramework\Kernel\Modules;

use zFramework\Core\Facades\Config;
use zFramework\Core\Facades\Queue as QueueFacade;
use zFramework\Core\RequestId;
use zFramework\Kernel\Terminal;
use zFramework\Run;

class Queue
{
    /**
     * Set by SIGTERM or ctrl+c: finish the job at hand, then leave.
     */
    private static bool $stop = false;

    /**
     * The alarm went off during the job at hand.
     */
    private static bool $late = false;

    /**
     * The job at hand, for the shutdown handler.
     */
    private static ?array $current = null;

    public static function begin($methods)
    {
        if (!in_array(@Terminal::$commands[1], $methods)) return Terminal::text('[color=red]You must select in method list: ' . implode(', ', $methods) . '[/color]');
        self::{Terminal::$commands[1]}();
    }

    /**
     * Description: Process queued jobs until stopped
     * Usage: php terminal queue work {queue-name}
     * @param {queue-name} (second argument, optional)
     * @param --once       (optional) exit after one job
     * @param --drain      (optional) exit when no job is left - for a crontab line
     * @param --tries=N    (optional) attempts before a job is put among the failed ones
     * @param --sleep=N    (optional) seconds to wait for a job before looking again, default 5
     * @param --max-time=N (optional) exit after this many seconds, once the job at hand is done
     * @param --max-jobs=N (optional) exit after this many jobs
     * @param --memory=N   (optional) exit when the process holds more than N MB
     */
    public static function work()
    {
        # The callback config/app.php ships dies on CLI unless this is defined, and this
        # loop is the case it means: a process that outlives one unit of work. Without
        # it the first job to exhaust its tries takes the worker down with it.
        if (!defined('ZF_WORKER')) define('ZF_WORKER', true);

        $option = fn(string $name, int $default = 0) => (int) (Terminal::$parameters[$name] ?? $default);
        $queue  = @Terminal::$commands[2] ?: QueueFacade::DEFAULT_QUEUE;
        $once   = in_array('--once', Terminal::$parameters);
        $drain  = in_array('--drain', Terminal::$parameters);
        $tries  = $option('--tries') ?: null;
        $sleep  = max(1, $option('--sleep', 5));

        if (!QueueFacade::available()) return Terminal::text("[color=red]There is no queue to work: jobs run in the request that pushes them.\nSet queue.driver in config/framework.php to `database`, or enable redis there.[/color]");

        self::$stop = false;
        self::listen($tries);
        Run::rememberEnvironment();

        $started = time();
        $marker  = self::marker();
        $jobs    = 0;

        Terminal::text("[color=green]Working queue `$queue`[/color] [color=dark-gray](ctrl+c to stop)[/color]");

        while (true) {
            $reason = match (true) {
                self::$stop => 'Stopped.',
                self::marker() !== $marker => 'Restart requested.',
                $option('--max-time') && time() - $started >= $option('--max-time') => '--max-time reached.',
                $option('--max-jobs') && $jobs >= $option('--max-jobs') => '--max-jobs reached.',
                $option('--memory') && memory_get_usage(true) >= $option('--memory') * 1048576 => '--memory reached.',
                default => null,
            };
            if ($reason) return Terminal::text("[color=dark-gray]{$reason}[/color]");

            $entry = QueueFacade::pop($queue, $drain ? -1 : $sleep);

            if ($entry) {
                self::process($entry, $tries);
                $jobs++;
                if ($once) return;
                continue;
            }

            if ($drain) return Terminal::text("[color=dark-gray]No job left, exiting (--drain).[/color]");
            if ($once)  return Terminal::text("[color=dark-gray]No job within {$sleep}s, exiting (--once).[/color]");

            # An idle turn is where a lost redis is noticed. It is retried on the
            # next one: resetState() forgets that the connection failed.
            if (!QueueFacade::available()) {
                Terminal::text("[color=red]Redis unreachable, retrying in {$sleep}s[/color]", true);
                sleep($sleep);
            }
            Run::resetState();
        }
    }

    /**
     * Run one job, leave the process as it was found, and only then settle the job.
     *
     * @param array    $entry
     * @param int|null $tries
     * @return void
     */
    private static function process(array $entry, ?int $tries): void
    {
        self::$current = $entry;
        self::$late    = false;
        RequestId::set($entry['request'] ?? null);

        $label   = QueueFacade::name($entry['job'] ?? '?');
        $started = microtime(true);
        $error   = null;

        Terminal::text("[color=yellow]-> {$label}[/color]", true);

        try {
            # Its workers kept dying: running it again would take this one too.
            if (($entry['attempts'] ?? 0) >= QueueFacade::tries($entry, $tries)) throw new \RuntimeException('The worker died while running this job, every time.');

            self::alarm((int) QueueFacade::setting($entry['job'], 'timeout'));
            QueueFacade::run($entry);
            self::alarm(0);

            # Rolled back below, so what it wrote is gone: that is not a job done.
            if (self::openTransaction()) throw new \RuntimeException('The job left a transaction open; it was rolled back.');
        } catch (\Throwable $e) {
            $error = $e;
        }

        self::alarm(0);

        # Before the job is settled: a transaction it left open would take the
        # queue's own DELETE down with it. And before the next one starts, which must
        # not find this one's user, language or mail recipients.
        if (class_exists(\zFramework\Core\Facades\Defer::class, false)) \zFramework\Core\Facades\Defer::flush((bool) $error);
        Run::resetState();

        $seconds = round((microtime(true) - $started) * 1000);

        if (!$error) {
            QueueFacade::done($entry);
            self::$current = null;
            Terminal::text("[color=green]-> $label done[/color] [color=dark-gray]({$seconds}ms)[/color]", true);
            return;
        }

        # Stopped wherever it happened to be, like one whose worker died.
        if (self::$late) $entry['interrupted'] = true;

        $again         = QueueFacade::retry($entry, $tries, $error);
        self::$current = null;

        Terminal::text("[color=red]-> $label failed: " . $error->getMessage() . '[/color] ' . ($again ? '[color=yellow](will be tried again)[/color]' : '[color=red](out of attempts, see `queue failed`)[/color]'), true);

        # errorHandler() logs and then aborts, and the abort throws. There is no
        # request to end here, so the signal would only unwind out of the loop and
        # leave the queue unattended. The log is written before it arrives.
        if (!$again && function_exists('errorHandler')) {
            RequestId::set($entry['request'] ?? null); # resetState() above took it
            try {
                errorHandler($error);
            } catch (\zFramework\Core\ResponseSignal) {
            }
        }
    }

    /**
     * Signals, and what to do when a job takes the process with it.
     *
     * @param int|null $tries
     * @return void
     */
    private static function listen(?int $tries): void
    {
        # exit() in a job, a fatal, the memory limit: the job goes back now instead
        # of when its reservation ends. SIGKILL and a power cut do not come by here.
        $room = str_repeat('x', 262144);
        register_shutdown_function(function () use (&$room, $tries) {
            $room = null;
            if (!$entry = self::$current) return;

            try {
                Run::resetState();
                QueueFacade::retry(['interrupted' => true] + $entry, $tries, new \RuntimeException('The worker stopped during the job: a fatal error, which is in the error log, or exit().'));
            } catch (\Throwable) {
            }
        });

        if (!function_exists('pcntl_async_signals')) return;

        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) pcntl_signal($signal, function () use ($signal) {
            self::$stop = true;
            pcntl_signal($signal, SIG_DFL); # a second one does not wait for the job
        });
        pcntl_signal(SIGALRM, function () {
            self::$late = true;
            throw new \RuntimeException('The job ran past its timeout.');
        });
    }

    private static function alarm(int $seconds): void
    {
        if (function_exists('pcntl_alarm')) pcntl_alarm(max(0, $seconds));
    }

    private static function openTransaction(): bool
    {
        foreach ($GLOBALS['databases']['connections'] ?? [] as $connection) {
            try {
                if ($connection instanceof \PDO && $connection->inTransaction()) return true;
            } catch (\Throwable) {
            }
        }

        return false;
    }

    private static function markerFile(): string
    {
        return FRAMEWORK_PATH . '/storage/queue-restart';
    }

    private static function marker(): string
    {
        return (string) @file_get_contents(self::markerFile());
    }

    /**
     * Description: Ask running workers to exit after the job at hand - run it after a deploy
     * Usage: php terminal queue restart
     *
     * They hold the code they started with. Something has to start them again:
     * supervisor, systemd or the crontab line.
     */
    public static function restart()
    {
        file_put_contents(self::markerFile(), uniqid('', true));
        Terminal::text('[color=green]Workers on this machine exit once their current job is done.[/color]');
    }

    /**
     * Description: Show how many jobs are waiting
     * Usage: php terminal queue size {queue-name}
     * @param {queue-name} (second argument, optional)
     */
    public static function size()
    {
        if (!self::driver()) return;

        $queue = @Terminal::$commands[2] ?: QueueFacade::DEFAULT_QUEUE;
        Terminal::text("[color=green]`$queue`:[/color] " . QueueFacade::size($queue) . ' job(s) waiting');
    }

    /**
     * Description: List jobs that used up their attempts
     * Usage: php terminal queue failed
     */
    public static function failed()
    {
        if (!self::driver()) return;
        if (!$failed = QueueFacade::failed()) return Terminal::text('[color=green]No failed jobs.[/color]');

        foreach ($failed as $entry) {
            Terminal::text("[color=yellow]{$entry['id']}[/color] " . QueueFacade::name($entry['job']) . " [color=dark-gray]{$entry['queue']}, {$entry['failed_at']}, {$entry['attempts']} attempt(s)[/color]");
            Terminal::text("   [color=red]{$entry['error']}[/color]");
        }
        Terminal::text('[color=dark-gray]queue retry {id|all} puts them back, queue forget {id|all} deletes them.[/color]');
    }

    /**
     * Description: Put failed jobs back on their queue
     * Usage: php terminal queue retry {id|all}
     * @param {id|all} (second argument) an id from `queue failed`, or all
     */
    public static function retry()
    {
        self::settle(fn($id) => QueueFacade::retryFailed($id), 'put back');
    }

    /**
     * Description: Delete failed jobs
     * Usage: php terminal queue forget {id|all}
     * @param {id|all} (second argument) an id from `queue failed`, or all
     */
    public static function forget()
    {
        self::settle(fn($id) => QueueFacade::forget($id), 'deleted');
    }

    private static function settle(\Closure $work, string $done): void
    {
        if (!self::driver()) return;

        $id = (string) @Terminal::$commands[2];
        if ($id === '') {
            Terminal::text('[color=red]Which one? Give an id from `queue failed`, or all.[/color]');
            return;
        }

        $count = $work($id === 'all' ? null : $id);
        Terminal::text($count ? "[color=green]$count job(s) {$done}.[/color]" : '[color=yellow]No such failed job.[/color]');
    }

    private static function driver(): bool
    {
        if (QueueFacade::available()) return true;
        Terminal::text('[color=red]There is no queue: set queue.driver in config/framework.php, or enable redis there.[/color]');
        return false;
    }

    /**
     * Description: Write the migration of the table the database driver uses
     * Usage: php terminal queue table
     */
    public static function table()
    {
        $path = BASE_PATH . '/database/migrations/QueueJobs.php';
        if (is_file($path)) return Terminal::text('[color=yellow]database/migrations/QueueJobs.php is already there.[/color]');

        $table = Config::framework('queue.table') ?: 'queue_jobs';
        $db    = Config::framework('queue.db') ?: array_key_first($GLOBALS['databases']['connections'] ?? []) ?? 'local';

        if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, true);
        file_put_contents($path, <<<PHP
<?php

namespace Database\Migrations;

/**
 * Jobs of Queue::push() when framework.queue.driver is `database`.
 */
class QueueJobs
{
    static \$storageEngine = "InnoDB";
    static \$charset       = "utf8mb4_general_ci";
    static \$table         = "$table";
    static \$db            = "$db";

    public static function columns()
    {
        return [
            'id'           => ['primary'],
            'queue'        => ['varchar:100', 'required', 'index:queue_ready'],
            'job_key'      => ['varchar:190', 'nullable', 'unique'],
            'job'          => ['varchar:255', 'required'],
            'body'         => ['longtext', 'required'],
            'steps'        => ['longtext', 'nullable'],
            'attempts'     => ['int', 'required', 'default:0'],

            # Unix time from which the job may be taken; while a worker has it, when
            # that worker's reservation ends.
            'available_at' => ['bigint', 'required', 'index:queue_ready'],
            'reserved_by'  => ['varchar:32', 'nullable'],

            'created_at'   => ['datetime', 'nullable'],
            'failed_at'    => ['datetime', 'nullable'],
            'done_at'      => ['datetime', 'nullable'],
            'error'        => ['text', 'nullable'],
        ];
    }
}

PHP);
        Terminal::text('[color=green]database/migrations/QueueJobs.php written.[/color] [color=dark-gray]Next: php terminal db migrate[/color]');
    }
}
