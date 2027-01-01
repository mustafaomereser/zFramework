<?php

/**
 * php terminal tests run queue
 *
 * Queue::push() to the worker, on every driver that is here: the table on --db, and
 * redis when its extension and a server are. Then what push() does with neither.
 */

use zFramework\Core\Facades\Config;
use zFramework\Core\Facades\DB;
use zFramework\Core\Facades\Defer;
use zFramework\Core\Facades\Lang;
use zFramework\Core\Facades\Queue;
use zFramework\Core\Facades\Redis;
use zFramework\Core\RequestId;
use zFramework\Kernel\Modules\Queue as Worker;
use zFramework\Kernel\Terminal;

class ZfTestJob
{
    public static array $ran = [];

    public function ok(array $payload): void { self::$ran[] = $payload['n'] ?? 'ok'; }
    public function fails(array $payload): void { self::$ran[] = 'fails'; throw new RuntimeException('zf-test-refused'); }
    public function opens(array $payload): void { self::$ran[] = 'opens'; Test::pdo()->beginTransaction(); }
    public function inside(array $payload): void { self::$ran[] = Test::pdo()->inTransaction() ? 'inside' : 'clean'; }
    public function defers(array $payload): void
    {
        Defer::after(fn() => self::$ran[] = 'deferred');
        self::$ran[] = 'job';
    }
    public function traced(array $payload): void { self::$ran[] = RequestId::get(); }
    public function hangs(array $payload): void { sleep(5); self::$ran[] = 'finished'; }
    public function restarts(array $payload): void { Worker::restart(); self::$ran[] = 'restarted'; }
    public function stops(array $payload): void { posix_kill(getmypid(), SIGTERM); self::$ran[] = 'whole'; }
}
class ZfTestPayment
{
    public int $tries = 1;
    public function handle(array $payload): void { ZfTestJob::$ran[] = 'charge'; }
    public function interrupted(array $payload): void
    {
        ZfTestJob::$ran[] = 'asked ' . Queue::key() . ' ' . $payload['n'];
        if (!empty($payload['refuse'])) throw new RuntimeException('zf-test-bank-down');
    }
}
class ZfTestTransaction
{
    public static bool $roll = false;
    public static int $done  = 0;
    public function handle(array $payload): void
    {
        Test::pdo()->beginTransaction();
        Queue::once('row', fn() => ++self::$done);
        self::$roll ? Test::pdo()->rollBack() : Test::pdo()->commit();
    }
}
class ZfTestSteps
{
    public function handle(array $payload): void
    {
        ZfTestJob::$ran[] = Queue::once('charge', function () { ZfTestJob::$ran[] = 'charging ' . Queue::key(); return ['id' => 7, 'row' => fn() => 1]; })['id'];
        if (count(ZfTestJob::$ran) < 3) throw new RuntimeException('after the charge');
    }
}
class ZfTestOnce extends ZfTestJob { public int $tries = 1; }
class ZfTestSlow extends ZfTestJob { public int $tries = 1; public int $timeout = 1; }

define('ZF_WORKER', true);

$table  = Test::table('queue_jobs');
$config = function (array $queue, array $redis = []) {
    $framework = include BASE_PATH . '/config/framework.php';
    $GLOBALS['framework_config'] = ['queue' => $queue + $framework['queue'], 'redis' => $redis + $framework['redis'], 'error' => ['logging' => false, 'stream' => false]] + $framework;
    Config::clearCache();
};
$work = function (array $parameters = ['--drain'], string $queue = 'zf_test'): string {
    Terminal::$commands   = ['queue', 'work', $queue];
    Terminal::$parameters = $parameters;
    ob_start();
    try {
        Worker::work();
    } finally {
        $out = ob_get_clean();
    }
    return $out;
};

$drivers = [
    'database' => function () use ($config, $table) {
        static $made = false;
        $config(['driver' => 'database', 'db' => Test::db(), 'table' => $table, 'backoff' => [0]]);
        if (!$made) {
            $pg  = Test::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
            $sql = 'id ' . ($pg ? 'BIGSERIAL PRIMARY KEY' : 'BIGINT AUTO_INCREMENT PRIMARY KEY') . ', queue VARCHAR(100), job_key VARCHAR(190) UNIQUE, steps TEXT, job VARCHAR(255), body ' . ($pg ? 'TEXT' : 'LONGTEXT') . ', attempts INT DEFAULT 0, available_at BIGINT, reserved_by VARCHAR(32), created_at ' . ($pg ? 'TIMESTAMP' : 'DATETIME') . ' NULL, failed_at ' . ($pg ? 'TIMESTAMP' : 'DATETIME') . ' NULL, done_at ' . ($pg ? 'TIMESTAMP' : 'DATETIME') . ' NULL, error TEXT';
            Test::pdo()->exec("DROP TABLE IF EXISTS $table");
            Test::pdo()->exec("CREATE TABLE $table ($sql)");
            Test::cleanup(fn() => Test::pdo()->exec("DROP TABLE IF EXISTS $table"));
            $made = true;
        }
        Test::pdo()->exec("DELETE FROM $table");
    },
    'redis' => function () use ($config) {
        if (!extension_loaded('redis')) skip('the redis extension is not loaded');
        $config(['driver' => 'redis', 'backoff' => [0]], ['enabled' => true, 'prefix' => 'zf_test:', 'log_failures' => false]);
        (new ReflectionProperty(Redis::class, 'config'))->setValue(null, null);
        Redis::flushRequestState();
        if (!Redis::available('queue')) skip('no redis server');
        $clean = function () { foreach (Redis::connection('queue')->keys('zf_test:*') as $key) Redis::connection('queue')->del($key); };
        $clean();
        Test::cleanup($clean);
    },
];

# Ends the reservation of everything taken, as time would.
$expire = [
    'database' => fn() => Test::pdo()->exec("UPDATE $table SET available_at = " . (time() - 1) . ' WHERE reserved_by IS NOT NULL'),
    'redis'    => function () {
        $redis = Redis::connection('queue');
        foreach ($redis->zRange('zf_test:queue:zf_test:reserved', 0, -1) as $raw) $redis->zAdd('zf_test:queue:zf_test:reserved', time() - 1, $raw);
    },
];

foreach ($drivers as $driver => $use) {
    $case = fn(string $name, Closure $fn) => test("$driver: $name", function () use ($use, $fn) {
        $use();
        ZfTestJob::$ran = [];
        $fn();
    });
    $case('a job goes on under the id of the request that pushed it', function () use ($work) {
        RequestId::set('zf-test-request');
        Queue::push([ZfTestJob::class, 'traced'], [], 'zf_test');
        RequestId::set('something-else');
        $work();
        same(['zf-test-request'], ZfTestJob::$ran);
        truthy(RequestId::get() !== 'zf-test-request', 'and the next one does not');
    });
    $push = fn(string $method, string $class = ZfTestJob::class, array $payload = [], int $delay = 0) => Queue::push([$class, $method], $payload, 'zf_test', $delay);

    $case('jobs run in the order they were pushed, and only their own queue', function () use ($push, $work) {
        foreach ([1, 2, 3] as $n) $push('ok', payload: ['n' => $n, 'tr' => "ğüş'\0"]);
        Queue::push([ZfTestJob::class, 'ok'], ['n' => 'other'], 'zf_test_other');
        same(3, Queue::size('zf_test'));
        $work();
        same([1, 2, 3], ZfTestJob::$ran);
        same([0, 1], [Queue::size('zf_test'), Queue::size('zf_test_other')]);
    });

    $case('a job is one worker\'s until its reservation ends, then comes back', function () use ($push, $expire, $driver) {
        $push('ok');
        $first = Queue::pop('zf_test', -1);
        truthy($first);
        same(null, Queue::pop('zf_test', -1));
        same([], Queue::failed());

        $expire[$driver]();
        $second = Queue::pop('zf_test', -1);
        same(1, $second['attempts'] ?? null, 'the lost attempt counts');

        Queue::done($first); # the first worker turns up late: not its job any more
        $expire[$driver]();
        truthy($third = Queue::pop('zf_test', -1));
        Queue::done($third);
        $expire[$driver]();
        same(null, Queue::pop('zf_test', -1));
    });

    $case('a job that keeps killing its worker is not run again', function () use ($push, $expire, $driver, $work) {
        $push('ok');
        for ($i = 0; $i < 3; $i++) {
            truthy(Queue::pop('zf_test', -1));
            $expire[$driver]();
        }
        $work();
        same([], ZfTestJob::$ran);
        contains('worker died', Queue::failed()[0]['error']);
    });

    $case('out of attempts it is kept with its error, and can be put back or deleted', function () use ($push, $work) {
        $push('fails', payload: ['n' => 5]);
        $work();
        same(['fails', 'fails', 'fails'], ZfTestJob::$ran);
        [$failed] = Queue::failed();
        contains('zf-test-refused', $failed['error']);
        same([3, 'zf_test', 5], [$failed['attempts'], $failed['queue'], $failed['payload']['n']]);
        same(0, Queue::size('zf_test'));

        same([0, 1], [Queue::retryFailed('999999'), Queue::retryFailed($failed['id'])]);
        same([1, []], [Queue::size('zf_test'), Queue::failed()]);
        $work();
        same(6, count(ZfTestJob::$ran), 'with its attempts back');
        same([1, []], [Queue::forget(), Queue::failed()]);
    });

    $case('the class decides its own attempts', function () use ($push, $work) {
        $push('fails', ZfTestOnce::class);
        $work(['--drain', '--tries' => '5']);
        same(['fails'], ZfTestJob::$ran);
    });

    $case('cut short, interrupted() runs instead, with the same key', function () use ($expire, $driver, $work) {
        foreach ([[], ['refuse' => true]] as $i => $extra) {
            Queue::push([ZfTestPayment::class, 'handle'], ['n' => $i] + $extra, 'zf_test', key: "order-$i");
            $entry = Queue::pop('zf_test', -1);
            same(false, !empty($entry['interrupted']));
            $expire[$driver]();
            $work();
        }
        same(['asked order-0 0', 'asked order-1 1'], ZfTestJob::$ran);
        contains('bank-down', Queue::failed()[0]['error']);

        same(1, Queue::retryFailed()); # put back by hand, it is still a job that was cut short
        $work();
        same(['asked order-1 1'], array_values(array_unique(array_slice(ZfTestJob::$ran, 2))), 'handle() is never run');
    });

    $case('an ordinary failure runs handle() again, and a finished step is not repeated', function () use ($work) {
        Queue::push([ZfTestSteps::class, 'handle'], [], 'zf_test', key: 'steps');
        $work();
        same(['charging steps', 7, 7], ZfTestJob::$ran);
        same([[], 0], [Queue::failed(), Queue::size('zf_test')]);
    });

    $case('a key is taken once: waiting, failed, and for a while after it is done', function () use ($work) {
        $push = fn(string $method = 'ok') => Queue::push([ZfTestOnce::class, $method], [], 'zf_test', key: 'one');
        same([true, false, 1], [$push(), $push(), Queue::size('zf_test')]);
        $work();
        same([false, 0], [$push(), Queue::size('zf_test')]);
        same(['ok'], ZfTestJob::$ran);

        $GLOBALS['framework_config']['queue']['remember'] = 1;
        Config::clearCache();
        same(true, Queue::push([ZfTestOnce::class, 'fails'], [], 'zf_test', key: 'two'));
        $work();
        same(false, Queue::push([ZfTestOnce::class, 'ok'], [], 'zf_test', key: 'two'), 'it is among the failed');
        same(1, Queue::forget());
        same(true, Queue::push([ZfTestOnce::class, 'ok'], [], 'zf_test', key: 'two'));
        $work();
        sleep(2);
        same(true, Queue::push([ZfTestOnce::class, 'ok'], [], 'zf_test', key: 'two'), 'remembered long enough');
    });

    $case('a delayed job and one in backoff wait', function () use ($push, $work) {
        $push('ok', payload: ['n' => 'later'], delay: 2);
        same(1, Queue::size('zf_test'));
        $work();
        same([], ZfTestJob::$ran);
        $entry = Queue::pop('zf_test', 4);
        same('later', $entry['payload']['n'] ?? null);

        $GLOBALS['framework_config']['queue']['backoff'] = [60];
        Config::clearCache();
        same(true, Queue::retry($entry));
        same(null, Queue::pop('zf_test', -1));
        same(1, Queue::size('zf_test'));
    });

    $case('a transaction left open fails its job and does not reach the next', function () use ($push, $work) {
        $push('opens', ZfTestOnce::class);
        $push('inside');
        $work();
        same(['opens', 'clean'], ZfTestJob::$ran);
        contains('transaction open', Queue::failed()[0]['error']);
        same(0, Queue::size('zf_test'));
    });

    $case('what a job deferred runs before the next one', function () use ($push, $work) {
        $push('defers');
        $push('ok');
        $work();
        same(['job', 'deferred', 'ok'], ZfTestJob::$ran);
    });

    $case('--max-jobs and queue restart each end the worker', function () use ($push, $work) {
        foreach ([1, 2, 3] as $n) $push('ok', payload: ['n' => $n]);
        contains('--max-jobs', $work(['--max-jobs' => '2']));
        same([1, 2], ZfTestJob::$ran);

        $marker = FRAMEWORK_PATH . '/storage/queue-restart';
        if (!is_file($marker)) Test::cleanup(fn() => @unlink($marker));
        $push('restarts');
        $push('ok', payload: ['n' => 'left']);
        contains('Restart requested', $work());
        same([1, 2, 3, 'restarted'], ZfTestJob::$ran);
    });

    $case('SIGTERM lets the job finish and leaves the rest', function () use ($push, $work) {
        if (!function_exists('pcntl_alarm')) skip('no pcntl here');
        $push('stops');
        $push('ok');
        contains('Stopped', $work());
        same(['whole'], ZfTestJob::$ran);
        same(1, Queue::size('zf_test'));
    });

    $case('a job past its timeout is stopped', function () use ($push, $work) {
        if (!function_exists('pcntl_alarm')) skip('no pcntl here');
        $push('hangs', ZfTestSlow::class);
        $work();
        same([], ZfTestJob::$ran);
        contains('timeout', Queue::failed()[0]['error']);
        same(true, !empty(Queue::pop('zf_test', -1)) || Queue::retryFailed() && Queue::pop('zf_test', -1)['interrupted']);
    });
}

test('redis: a dropped connection is not an empty queue', function () use ($drivers, $work) {
    $drivers['redis']();
    ZfTestJob::$ran = [];
    Queue::push([ZfTestJob::class, 'ok'], [], 'zf_test');
    Redis::connection('queue')->close();
    Redis::connection('queue')->setOption(\Redis::OPT_MAX_RETRIES, 0);
    $killer = new \Redis;
    $killer->connect(Config::framework('redis.host'), Config::framework('redis.port'));
    Redis::connection('queue')->select(Config::framework('redis.database.queue'));
    $killer->rawCommand('client', 'kill', 'id', (string) Redis::connection('queue')->rawCommand('client', 'id'));
    $work();
    same(['ok'], ZfTestJob::$ran);
});

test('database: a push goes with the transaction it was made in', function () use ($drivers) {
    $drivers['database']();
    Test::pdo()->beginTransaction();
    Queue::push([ZfTestJob::class, 'ok'], [], 'zf_test');
    Test::pdo()->rollBack();
    same(0, Queue::size('zf_test'));
});

test('database: without its table the push says what to run', function () use ($config) {
    $config(['driver' => 'database', 'db' => Test::db(), 'table' => Test::table('nowhere')]);
    contains('queue table', throws(RuntimeException::class, fn() => Queue::push([ZfTestJob::class, 'ok']))->getMessage());
});

test('with nowhere to keep it the job runs here, after the response', function () use ($config) {
    ZfTestJob::$ran = [];
    $config(['driver' => 'sync']);
    same(false, Queue::available());
    same(true, Queue::push([ZfTestJob::class, 'ok']));
    same([], ZfTestJob::$ran, 'not yet: this file plays a worker');

    Queue::push([ZfTestPayment::class, 'handle'], [], key: 'x');
    \zFramework\Core\Facades\Defer::flushRequestState();
    same(['ok', 'charge'], ZfTestJob::$ran);
    same([5, null], [Queue::once('outside', fn() => 5), Queue::key()]);
});

test('database: once() commits with the transaction it is in', function () use ($drivers) {
    $drivers['database']();
    Queue::push([ZfTestTransaction::class, 'handle'], [], 'zf_test');
    foreach ([true, false] as $roll) {
        ZfTestTransaction::$roll = $roll;
        Queue::run($entry = $entry ?? Queue::pop('zf_test', -1));
    }
    same(2, ZfTestTransaction::$done);
    Queue::run($entry);
    same(2, ZfTestTransaction::$done);
});
