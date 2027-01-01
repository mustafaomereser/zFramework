<?php

namespace modules\Examples\Controllers;

use modules\Examples\Jobs\PackOrder;
use modules\Examples\Models\Orders;
use modules\Examples\Text;
use modules\Examples\Trace;
use zFramework\Core\Abstracts\Controller;
use zFramework\Core\Facades\Config;
use zFramework\Core\Facades\DB;
use zFramework\Core\Facades\DB\Analyzer\DbCollector;
use zFramework\Core\Facades\Defer;
use zFramework\Core\Facades\Log;
use zFramework\Core\Facades\Queue;
use zFramework\Core\Facades\Response;
use zFramework\Core\RequestId;
use zFramework\Kernel\Terminal;

/**
 * Five days in the life of a small shop: a search that got slow, a table that has to
 * change, an order, the invoices of the month, somebody guessing coupons.
 */
class ShopController extends Controller
{
    /**
     * What /demo/table may write into the migration, by the name the page sends.
     */
    const COLUMNS = [
        'stock'  => "'stock' => ['int', 'required', 'default:0'],",
        'color'  => "'color' => ['varchar:20', 'nullable'],",
        'weight' => "'weight' => ['int', 'nullable'],",
    ];

    public function __construct($method)
    {
        # They create tables and write a file: not on a live site.
        if (!Config::debug()) abort(404);
    }

    #region: a search that got slow

    /** GET /demo/slow-query */
    public function slowQuery()
    {
        return view('Examples.views.slow-query', Text::view());
    }

    /** POST /demo/slow-query/fill */
    public function fill()
    {
        if ($problem = $this->notMySQL()) return Response::json(['status' => 0, 'reason' => $problem]);

        $output = $this->terminal('db migrate --module=Examples --path=orders');
        $orders = new Orders;
        $orders->prepare('TRUNCATE demo_orders');
        foreach ($this->indexes() as $index) $orders->prepare("ALTER TABLE demo_orders DROP INDEX `$index`");

        # One statement: 2 x 10^5 rows out of a cross join of the ten digits.
        $digits = '(SELECT ' . implode(' UNION ALL SELECT ', range(0, 9)) . ')';
        $orders->prepare("INSERT INTO demo_orders (email, status, total, created_at)
            SELECT CONCAT('customer', 1 + FLOOR(RAND() * 20000), '@example.com'), ELT(1 + FLOOR(RAND() * 3), 'new', 'paid', 'sent'),
                   5 + FLOOR(RAND() * 500), NOW() - INTERVAL FLOOR(RAND() * 31536000) SECOND
            FROM $digits a, $digits b, $digits c, $digits d, $digits e, (SELECT 1 UNION ALL SELECT 2) f");
        $orders->prepare('ANALYZE TABLE demo_orders')->fetchAll();

        return Response::json(['status' => 1, 'rows' => (new Orders)->count(), 'output' => $output]);
    }

    /** POST /demo/slow-query/search */
    public function search()
    {
        if ($problem = $this->notMySQL() ?? $this->noOrders()) return Response::json(['status' => 0, 'reason' => $problem]);
        return Response::json(['status' => 1] + $this->find((string) request('email')));
    }

    /** POST /demo/slow-query/index - create the index the analyzer suggests, or drop it */
    public function index()
    {
        if ($problem = $this->notMySQL() ?? $this->noOrders()) return Response::json(['status' => 0, 'reason' => $problem]);

        $orders = new Orders;
        if (request('do') === 'drop') {
            foreach ($this->indexes() as $index) $orders->prepare("ALTER TABLE demo_orders DROP INDEX `$index`");
            return Response::json(['status' => 1]);
        }

        # Asked again here rather than taken from the page: what runs is ours.
        $suggestion = $this->find('customer1@example.com')['suggestion'];
        if (!$suggestion) return Response::json(['status' => 0, 'reason' => Text::get('nothing to suggest, the query has its index')]);

        $orders->prepare($suggestion);
        return Response::json(['status' => 1]);
    }

    /**
     * The search itself, and what the query analyzer says about it.
     */
    private function find(string $email): array
    {
        $orders = new Orders;
        $line   = __LINE__ + 1;
        $found  = $orders->closureMode(false)->where('email', $email)->orderBy(['created_at' => 'DESC'])->limit(20)->get();

        # profiling.queryAnalyze does this to every query; here one is asked about.
        $asked  = DB::$queryLog[array_key_last(DB::$queryLog)];
        $report = DbCollector::analyze($orders, $asked['sql'], $asked['bindings'], $asked['ms'] / 1000, count($found));

        return [
            'orders'     => $found,
            'ms'         => $asked['ms'],
            'scanned'    => $report['row_stats']['demo_orders']['scanned'] ?? null,
            'returned'   => count($found),
            'source'     => 'modules/Examples/Controllers/ShopController.php:' . $line,
            'suggestion' => $report['index_suggestions']['demo_orders']['stable'][0] ?? null,
            'indexes'    => $this->indexes(),
        ];
    }

    private function indexes(): array
    {
        return array_values(array_diff(array_unique(array_column((new DB('local'))->prepare('SHOW INDEX FROM demo_orders')->fetchAll(\PDO::FETCH_ASSOC), 'Key_name')), ['PRIMARY']));
    }

    private function noOrders(): ?string
    {
        return $this->exists('demo_orders') && (new Orders)->count() > 1000 ? null : Text::get('the shop has no orders yet - step 1');
    }

    #endregion

    #region: a table that has to change

    /** GET /demo/table */
    public function table()
    {
        return view('Examples.views.table', Text::view() + ['columns' => self::COLUMNS, 'chosen' => $this->chosen(), 'code' => $this->code()]);
    }

    /** POST /demo/table/{step}: write | diff | migrate | drop | reset */
    public function tableStep($step)
    {
        $output = '';

        switch ($step) {
            case 'write':
                if (!$this->write(array_values(array_intersect(array_keys(self::COLUMNS), array_filter((array) request('columns'), 'is_string'))))) return Response::json(['status' => 0, 'reason' => Text::get('modules/Examples/migrations/products/Products.php is not writable')]);
                break;

            case 'diff':
                $output = $this->terminal('db diff --path=products');
                break;

            case 'migrate':
                $output = $this->terminal('db migrate --module=Examples --path=products');
                break;

            case 'drop':
                $output = $this->terminal('db migrate --module=Examples --path=products --no-ask');
                break;

            case 'reset':
                $this->write([]);
                (new DB('local'))->prepare('DROP TABLE IF EXISTS demo_products');
                break;

            default:
                abort(404);
        }

        # Read past the scheme cache: this page is about what the table really has.
        $rows = $this->exists('demo_products') ? (new DB('local'))->prepare('SELECT * FROM demo_products ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC) : null;

        return Response::json(['status' => 1, 'output' => $output, 'chosen' => $this->chosen(), 'code' => $this->code(), 'rows' => $rows]);
    }

    private function migration(): string
    {
        return BASE_PATH . '/modules/Examples/migrations/products/Products.php';
    }

    /**
     * @param array $columns Keys of COLUMNS, nothing else gets here.
     */
    private function write(array $columns): bool
    {
        $lines = implode('', array_map(fn($column) => str_repeat(' ', 12) . self::COLUMNS[$column] . "\n", $columns));
        $code  = preg_replace_callback('/(between these two lines\r?\n).*?(\h*# end)/s', fn($m) => $m[1] . $lines . $m[2], (string) file_get_contents($this->migration()), 1);

        if (!$code || @file_put_contents($this->migration(), $code, LOCK_EX) === false) return false;
        if (function_exists('opcache_invalidate')) @opcache_invalidate($this->migration(), true);
        return true;
    }

    private function chosen(): array
    {
        $code = (string) file_get_contents($this->migration());
        return array_values(array_filter(array_keys(self::COLUMNS), fn($column) => str_contains($code, self::COLUMNS[$column])));
    }

    /**
     * columns() as the file has it now.
     */
    private function code(): string
    {
        preg_match('/return \[.*?\];/s', (string) file_get_contents($this->migration()), $m);
        return preg_replace('/^ {8}/m', '', $m[0] ?? '');
    }

    #endregion

    #region: an order, start to finish

    /** GET /demo/order */
    public function order()
    {
        return view('Examples.views.order', Text::view() + ['queue' => Queue::available()]);
    }

    /** POST /demo/order */
    public function place()
    {
        if (!$this->exists('demo_orders')) $this->terminal('db migrate --module=Examples --path=orders');

        $trace = Trace::start();
        Trace::add($trace, 'route', 'POST /demo/order reached ShopController::place()', microtime(true));

        $started = microtime(true);
        $order   = (new Orders)->insert(['email' => 'ada@example.com', 'total' => 52]);
        Trace::add($trace, 'query', 'the order is saved, number {number}', $started, ['number' => $order['id']]);

        $started = microtime(true);
        $earlier = (new Orders)->where('email', 'ada@example.com')->count();
        Trace::add($trace, 'query', 'this customer has {count} order(s)', $started, ['count' => $earlier]);

        $started = microtime(true);
        Log::info('Order placed', ['order' => $order['id']]);
        Trace::add($trace, 'log', 'Log::info() wrote a line', $started);

        Defer::after(function () use ($trace, $order) {
            $started = microtime(true);
            usleep(600_000); # stands for the mail server
            Log::info('Receipt sent', ['order' => $order['id']]);
            Trace::add($trace, 'defer', 'Defer::after() sent the receipt', $started);
        }, 'demo-receipt');

        $started = microtime(true);
        Queue::push([PackOrder::class, 'handle'], ['order' => $order['id'], 'trace' => $trace]);
        Trace::add($trace, 'queue', 'Queue::push() handed over the packing', $started);

        Trace::add($trace, 'answer', 'the controller returned', microtime(true));
        return Response::json(['status' => 1, 'trace' => $trace, 'request' => RequestId::get()]);
    }

    /** GET /demo/order/{trace}?request= */
    public function trace($trace)
    {
        $events = Trace::read((string) $trace);
        $logs   = Trace::logged((string) request('request'));
        usort($events, fn($a, $b) => $a['at'] <=> $b['at']);

        $first = $events[0]['at'] ?? 0;
        foreach ($events as $key => $event) $events[$key] = ['at' => round(($event['at'] - $first) * 1000, 2), 'text' => Text::get($event['text'], $event['put'])] + $event;

        $kinds = array_column($events, 'kind');
        return Response::json(['status' => 1, 'events' => $events, 'logs' => $logs, 'done' => in_array('defer', $kinds) && in_array('job', $kinds)]);
    }

    #endregion

    #region: the invoices of the month

    /** GET /demo/invoices */
    public function invoices()
    {
        return view('Examples.views.invoices', Text::view());
    }

    /** POST /demo/invoices */
    public function invoicesRun()
    {
        Response::stream(function () {
            $sum = 0;
            for ($number = 1; $number <= 30; $number++) {
                usleep(random_int(60_000, 220_000)); # stands for making the pdf
                $sum += $total = random_int(5, 500);
                yield json_encode(['number' => $number, 'of' => 30, 'total' => $total, 'sum' => $sum, 'memory' => round(memory_get_usage() / 1048576, 1)]) . "\n";
            }
        }, 'application/x-ndjson');
    }

    #endregion

    #region: somebody guessing coupons

    /** GET /demo/coupon */
    public function coupon()
    {
        return view('Examples.views.coupon', Text::view());
    }

    /** POST /demo/coupon - the throttle on the route has already let this one through */
    public function couponTry()
    {
        $right = hash_equals('WELCOME10', strtoupper(trim((string) request('code'))));
        return Response::json(['status' => 1, 'right' => $right]);
    }

    #endregion

    /** POST /demo/clean - the tables, the file and the traces these pages made */
    public function clean()
    {
        $this->write([]);
        $db = new DB('local');
        foreach (['demo_orders', 'demo_products'] as $table) $db->prepare("DROP TABLE IF EXISTS $table");
        $db->forgetScheme();
        if (is_dir(Trace::directory())) rrmdir(Trace::directory());

        return Response::json(['status' => 1]);
    }

    private function exists(string $table): bool
    {
        $schema = (new DB('local'))->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'DATABASE()' : 'current_schema()';
        return (bool) (new DB('local'))->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = $schema AND table_name = :name", ['name' => $table])->fetchColumn();
    }

    private function notMySQL(): ?string
    {
        return (new DB('local'))->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? null : Text::get('the query analyzer reads the plans of MySQL and MariaDB only');
    }

    /**
     * Run a terminal command and keep what it prints, as html.
     */
    private function terminal(string $command): string
    {
        # A worker has read the migration once and keeps that copy: a process of its own.
        if (defined('ZF_WORKER')) {
            $process = proc_open([PHP_BINARY, BASE_PATH . '/terminal', ...explode(' ', $command), '--web'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, BASE_PATH, null, ['bypass_shell' => true]);
            $output  = stream_get_contents($pipes[1]);
            proc_close($process);
            (new DB('local'))->forgetScheme();
            return trim($output);
        }

        ob_start();
        try {
            Terminal::begin("$command --web");
            return trim((string) ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }
}
