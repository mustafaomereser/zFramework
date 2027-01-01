<?php

namespace zFramework\Core\Facades;

use zFramework\Core\GlobalCache;
use zFramework\Core\Facades\DB\Analyzer\DbCollector;
use zFramework\Core\Facades\DB\Replica;
use zFramework\Core\Helpers\Date;
use zFramework\Core\Traits\DB\OrMethods;
use zFramework\Core\Traits\DB\RelationShips;

#[\AllowDynamicProperties]
class DB
{
    use RelationShips;
    use OrMethods;

    public $db;

    /**
     * Connection name the caller asked for, defined or not. Only used for errors.
     */
    private ?string $requestedDb = null;
    public $dbname;
    public $connection = null;
    private $driver;
    private $builder;
    private $sqlDebug  = false;
    private $wherePrev = 'AND';

    /**
     * The next prepare() may go to a replica. Set by run() for a select that was
     * built with replica(), and gone once read: SQL written by hand never does.
     */
    private bool $readReplica = false;

    /**
     * Whether the rows being dressed came by replica(), for their relations.
     */
    protected bool $eagerReplica = false;
    public $ignoreAnalyze = false;
    public $cache_dir;

    /**
     * Operators that carry their own null semantics, so they take no bound value.
     */
    private const NULL_OPERATORS = ['IS NULL', 'IS NOT NULL'];

    /**
     * scheme.json mtime behind each in-process scheme copy, keyed by database name.
     * Kept out of $GLOBALS['DB'] because that array is read directly elsewhere.
     */
    private static array $schemeMtimes = [];

    /**
     * Connections whose scheme has already been validated during this request.
     * Cleared by Run::resetState() so a worker re-checks on the next one.
     */
    public static array $schemeChecked = [];

    /**
     * Every query this request ran, with its bindings and how long it took.
     *
     * Kept only while debug is on - it is what the error page shows under
     * "Queries", and what a request that did not fail never needs. Production
     * pays one boolean read per query for it. Capped, because a loop that runs
     * ten thousand queries is exactly the kind of request that fails.
     */
    public static array $queryLog = [];

    private const QUERY_LOG_LIMIT = 500;

    /**
     * Connections that dropped inside a transaction, until rollback() or a new
     * beginTransaction(). Nothing may be written through them before that: the server has
     * already undone the first half.
     */
    private static array $lostTransactions = [];

    /**
     * Clear what belongs to a single request. Called between requests by a
     * long-running worker; under FPM the process ends instead.
     *
     * Clearing $schemeChecked makes the next request re-validate the table
     * scheme, so a migration is noticed by a worker that is already running.
     *
     * The rollback covers a request that ended between beginTransaction() and
     * commit(). Connections outlive the request in a worker, so the transaction
     * would too, and the next request would carry on writing inside it.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$schemeChecked = [];
        self::$queryLog      = [];
        self::$lostTransactions = [];

        foreach ($GLOBALS['databases']['connections'] ?? [] as $db => $connection) {
            if (!($connection instanceof \PDO)) continue;

            # A connection the server has already dropped throws here rather than
            # answering, and that is not this request's problem to report.
            try {
                if ($connection->inTransaction()) $connection->rollBack();
            } catch (\Throwable) {
            }
            if (isset(self::$altered[$db])) self::discard($db, $connection);
        }
        self::$altered = [];
    }

    /**
     * Connections with a query in this request that leaves something behind on the
     * server: a SET, a variable, a temporary table, a lock.
     */
    private static array $altered = [];

    private const ALTERS = '~^\s*(?:SET|LOCK|USE|CALL|PREPARE|CREATE\s+(?:OR\s+REPLACE\s+)?(?:GLOBAL\s+|LOCAL\s+)?TEMP\w*)\b|\b(?:GET_LOCK|pg_\w*advisory_lock\w*|set_config)\s*\(|:=|\bINTO\s+@~i';

    /** What providers ran at boot is meant to stay. */
    public static function rememberBoot(): void
    {
        self::$altered = [];
    }

    /**
     * End a connection, so the next request opens one with nothing on it.
     *
     * Letting go of it is not enough: PDO hands out a persistent one again, and an
     * instance somebody kept holds on to any other. MySQL is told to close it, which the
     * next query notices; PostgreSQL has a command that clears it.
     */
    private static function discard(string $db, \PDO $connection): void
    {
        try {
            match ($connection->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
                'mysql' => $connection->exec('KILL CONNECTION_ID()'),
                'pgsql' => $connection->exec('DISCARD ALL'),
                default => null,
            };
        } catch (\Throwable) {
            # MySQL answers its own end with an error.
        }

        # The builder and its last owner hold each other, and the owner the connection: left
        # to the garbage collector, a busy worker had a thousand open before it came round.
        ($GLOBALS['databases']['builders'][$db] ?? null)?->setParent(null);

        unset($GLOBALS['databases']['connected'][$db], $GLOBALS['databases']['builders'][$db]);
        $GLOBALS['databases']['connections'][$db] = $GLOBALS['databases']['dsn'][$db];
    }

    /**
     * Options parameters
     */
    public $table;
    public $originalTable;
    public $buildQuery      = [];
    public $cache           = [];
    public $setClosures     = true;


    /**
     * Initial, Select Database.
     * @param ?string @db
     */
    public function __construct(?string $db = null)
    {
        global $storage_path;
        $this->cache_dir = $storage_path . "/db";

        if (!$db) $db = array_keys($GLOBALS['databases']['connections'])[0] ?? null;

        # Kept even when the name is unknown, so the error can name what was asked for.
        $this->requestedDb = $db;
        if (isset($GLOBALS['databases']['connections'][$db])) $this->db = $db;

        $this->connection();
        $this->reset();
    }

    /**
     * Create database connection or return already current connection.
     * @return object|bool
     */
    public function connection(): object|bool
    {
        if ($this->connection !== null) return $this->connection;

        # The `$this->table &&` guard is deliberate and must stay: an instance may
        # be constructed before its connection exists - multi-tenant setups resolve
        # the tenant and register its connection after the model is created. Such an
        # instance has no table yet, and bailing out here would leave it permanently
        # unusable even once the connection is registered.
        if ($this->table && !isset($GLOBALS['databases']['connections'][$this->db])) return false;
        if (!isset($GLOBALS['databases']['connected'][$this->db])) {
            try {
                $parameters = $GLOBALS['databases']['connections'][$this->db];

                # connections[] is overwritten with the live PDO below, so the dsn and
                # credentials are kept aside - reconnect() needs them to build a new
                # handle after the server drops one. The entry as it is now: the key may
                # have been another tenant's before.
                $GLOBALS['databases']['dsn'][$this->db] = $parameters;

                # Options go to the constructor, not setAttribute(). ATTR_PERSISTENT
                # is decided while the handle is built and setAttribute() returns
                # false for it without saying so.
                $options = [];
                foreach ($parameters['options'] ?? [] as $option) $options[$option[0]] = $option[1];

                # A worker keeps the handle itself. PHP would keep the socket of every one
                # discard() ends as well, until the worker has no files left.
                if (defined('ZF_WORKER')) unset($options[\PDO::ATTR_PERSISTENT]);

                $timing     = \zFramework\Run::timing();
                $connection = new \PDO($parameters[0], $parameters[1], ($parameters[2] ?? null), $options);
                if ($timing) \zFramework\Core\Profiler::mark('connect', hrtime(true) - $timing, $this->db);
            } catch (\Throwable $err) {
                # 503 + Retry-After rather than an error page, so a load balancer's
                # health check pulls this node out and puts it back once the
                # database answers again.
                \zFramework\Core\Facades\Response::status(503);
                \zFramework\Core\Facades\Response::header('Retry-After', '5');

                # errorHandler() prints the page and returns it, so die() must
                # not be given the return value - that printed it twice.
                errorHandler($err);

                # A worker goes on to the next request, and what was printed is the answer to this one.
                if (defined('ZF_WORKER')) throw new \zFramework\Core\ResponseSignal;
                die;
            }

            $new_connection = true;
            $GLOBALS['databases']['connected'][$this->db]['driver'] = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $GLOBALS['databases']['connections'][$this->db]         = $connection;

            # Left out when the dsn does not settle it; the driver then asks the server.
            if ($name = self::dsnDatabase($parameters[0])) $GLOBALS['databases']['connected'][$this->db]['name'] = $name;
        }

        $this->driver = $GLOBALS['databases']['connected'][$this->db]['driver'];

        # One builder per connection, shared by every model using it. The builder
        # holds no state but its owner, and setParent() re-points it just before
        # use - constructing one per model would ask the server for the database
        # name each time.
        $this->builder = $GLOBALS['databases']['builders'][$this->db] ??= (new ("\zFramework\Core\Facades\DB\Drivers\\$this->driver")($this));
        $name          = $GLOBALS['databases']['connected'][$this->db]['name'];

        # Only a dropped connection brings an instance here a second time. The key may
        # have been pointed at another tenant since, and its queries are not for that one.
        if (isset($this->dbname) && $this->dbname !== $name) throw new \RuntimeException("DB: this instance was connected to `{$this->dbname}`, `{$this->db}` is now `$name`. Create a new one.");
        $this->dbname = $name;

        if (isset($new_connection)) {
            $timing = \zFramework\Run::timing();
            $this->tables();
            if ($timing) \zFramework\Core\Profiler::mark('schema', hrtime(true) - $timing, $this->db);
        }
        return $this->connection = $GLOBALS['databases']['connections'][$this->db];
    }

    /**
     * The database a dsn names, which saves asking the server on every request.
     *
     * Only where the server is sure to answer the same: it may fold `Shop` to
     * `shop`, and one database under two names would keep two schemes. So a plain
     * lower case name, written once - anything else is null.
     *
     * @param string $dsn
     * @return string|null
     */
    private static function dsnDatabase(string $dsn): ?string
    {
        $key = str_starts_with($dsn, 'sqlsrv:') ? '(?i:database)' : 'dbname';
        if (preg_match_all("/[:;\\s]$key\\s*=/", $dsn) !== 1) return null;

        # pgsql also separates with spaces; a doubled ; is an escaped one.
        return preg_match("/[:;\\s]$key\\s*=\\s*([a-z0-9_]+)\\s*(?=$|;(?!;)|\\s\\w+\\s*=)/", $dsn, $match) ? $match[1] : null;
    }

    /**
     * Record a query for the error page. Debug only; see $queryLog.
     *
     * @param string      $sql
     * @param array       $data
     * @param float       $started microtime(true) when it began, or the elapsed seconds.
     * @param string|null $error   The driver's message when it failed.
     * @param int|null    $rows    Rows it returned or changed, where the driver knows.
     * @return void
     */
    private function logQuery(string $sql, array $data, float $started, ?string $error = null, ?int $rows = null): void
    {
        if (!Config::debug() || count(self::$queryLog) >= self::QUERY_LOG_LIMIT) return;

        # A failure arrives with the start time, a success with the elapsed time.
        $seconds = $error !== null ? microtime(true) - $started : $started;

        self::$queryLog[] = ['sql' => $sql, 'bindings' => $data, 'ms' => round($seconds * 1000, 3), 'db' => $this->db, 'error' => $error];

        if (\zFramework\Run::timing()) \zFramework\Core\Profiler::mark('query', $seconds * 1e9, $sql, fn() => [
            'db'    => $this->db,
            'rows'  => $rows,
            'from'  => DbCollector::source(),
            'error' => $error,
        ]);
    }

    /**
     * Execute sql query.
     * @param string $sql
     * @param array $data
     * @return object
     */
    public function prepare(string $sql, array $data = []): object
    {
        $data = count($data) ? $data : $this->buildQuery['data'] ?? [];
        $queryTime = microtime(true);

        $replica = $this->readReplica;
        $this->readReplica = false;

        if (isset(self::$lostTransactions[$this->db])) throw new \RuntimeException("DB: the connection `{$this->db}` was lost inside a transaction and the server rolled it back. Call rollback() and start over.");

        $connection = $this->connection();
        if (PHP_SAPI === 'cli' && preg_match(self::ALTERS, $sql)) {
            self::$altered[$this->db] = true;
            $replica = false; # nothing cleans up after a request there
        }

        # A handle another instance has already replaced carries no transaction of
        # its own, whatever it still answers.
        $inTransaction = $connection instanceof \PDO && $connection === $GLOBALS['databases']['connections'][$this->db] && $connection->inTransaction();

        # A transaction reads what it wrote, and an instance whose key was pointed
        # elsewhere since has no entry left to find its replica by.
        $e = $replica && !$inTransaction && $connection === $GLOBALS['databases']['connections'][$this->db] ? $this->askReplica($sql, $data) : null;

        if (!$e) try {
            $e = $connection->prepare($sql);
            $e->execute($data);
        } catch (\PDOException $exception) {
            # Under FPM a dropped connection is somebody else's problem: the next
            # request opens a new one. A long-running worker keeps the same handle
            # for hours, and MySQL closes it after wait_timeout - so the first query
            # after an idle spell fails with "server has gone away". Reconnect and
            # run it once more; anything else is a real error and is re-thrown.
            #
            # Never inside a transaction: the retry would run outside of it and be
            # kept, while everything before it was rolled back.
            $lost = $this->connectionLost($exception);
            if ($lost && $inTransaction) self::$lostTransactions[$this->db] = true;

            if (!$lost || $inTransaction || !$this->retryable($exception, $sql)) {
                # The query that failed is the one the error page most needs to show.
                $this->logQuery($sql, $data, $queryTime, $exception->getMessage());
                if ($lost) $this->reconnect();
                throw $exception;
            }

            $this->reconnect();
            $e = $this->connection()->prepare($sql);
            $e->execute($data);
        }

        $queryTime = microtime(true) - $queryTime;

        $this->logQuery($sql, $data, $queryTime, null, $e->rowCount());

        # SELECT only - EXPLAIN on a write costs a round-trip and suggests
        # nothing - and never without debug, since analysing a query means
        # running it twice. framework.profiling.queryAnalyze is true, false, or a
        # sampling rate.
        if (!$this->ignoreAnalyze && Config::debug() && DbCollector::isSelect($sql)) {
            $configured = Config::framework('profiling.queryAnalyze');

            # Older applications keep this in app.php. Config::get() answers a
            # missing key with the level above it, so guard against the whole
            # app.php array arriving here and casting to 1.
            if ($configured === null) {
                $legacy     = config('app.analyze');
                $configured = is_scalar($legacy) ? $legacy : false;
            }

            $rate = (float) $configured;
            if ($rate > 0 && ($rate >= 1 || (mt_rand() / mt_getrandmax()) < $rate)) {
                $timing = \zFramework\Run::timing();
                DbCollector::analyze($this, $sql, $data, $queryTime, $e->rowCount());
                if ($timing) \zFramework\Core\Profiler::mark('analyzer', hrtime(true) - $timing, 'the query analyzer');
            }
        }
        $this->reset();
        return $e;
    }

    /**
     * Run a select on a replica.
     *
     * @return object|null Null when the primary has to answer: there is no replica to
     *                     ask, or it did not manage. It may be behind on the schema as
     *                     well, so a column it does not know is no error yet - one the
     *                     primary does not know either will be.
     */
    private function askReplica(string $sql, array $data): ?object
    {
        # Twice: a worker's handle may have idled out, and a new one is all it takes.
        for ($try = 0; $try < 2; $try++) {
            if (!$connection = Replica::connect($GLOBALS['databases']['dsn'][$this->db] ?? [], $this->cache_dir)) return null;

            try {
                $statement = $connection->prepare($sql);
                $statement->execute($data);
                return $statement;
            } catch (\PDOException $e) {
                # Stopped for taking too long: the primary is not to be given it next.
                if (in_array((int) ($e->errorInfo[1] ?? 0), [3024, 1969, 1317], true) || ($e->errorInfo[0] ?? '') === '57014') throw $e;
                if (!$this->connectionLost($e)) return null;
                Replica::forget($connection);
            }
        }

        return null;
    }

    /**
     * Select table.
     * @param string $table
     * @return self|bool
     */
    public function table(string $table): self|bool
    {
        if (!$this->dbname) return false;
        if (!isset($this->tables()['TABLE_COLUMNS'][$table])) throw new \Exception("`$table` is not there in database.", 1001);
        $this->table         = $table;
        $this->originalTable = $table;
        return $this;
    }

    /**
     * Cache key holding a connection's table scheme in APCu.
     * @return string
     */
    private function schemeCacheKey(): string
    {
        return "db.scheme.{$this->db}.{$this->dbname}";
    }

    /**
     * Is this exception a dropped connection rather than a bad query?
     *
     * @param \PDOException $exception
     * @return bool
     */
    private function connectionLost(\PDOException $exception): bool
    {
        # 2006 MySQL server has gone away, 2013 lost connection during query,
        # 4031 closed for inactivity (MySQL 8.0.24 and later).
        if (in_array((int) ($exception->errorInfo[1] ?? 0), [2006, 2013, 4031], true)) return true;

        $message = strtolower($exception->getMessage());
        foreach (['server has gone away', 'lost connection', 'broken pipe', 'no connection to the server', 'connection was killed', 'terminating connection', 'server closed the connection', 'could not receive data from server', 'could not send data to server', 'ssl connection has been closed', 'ssl syscall error'] as $needle)
            if (strstr($message, $needle)) return true;

        return false;
    }

    /**
     * May a query that met a dropped connection be sent again?
     *
     * Not a write that was already on its way (2013): the server may have run it
     * before the answer was lost, and a second INSERT would be a second row.
     *
     * @param \PDOException $exception
     * @param string        $sql
     * @return bool
     */
    private function retryable(\PDOException $exception, string $sql): bool
    {
        if (in_array((int) ($exception->errorInfo[1] ?? 0), [2006, 4031], true)) return true;
        # PostgreSQL says it is closing before it does, and what was running is undone.
        return DbCollector::isSelect($sql) || preg_match('/gone away|terminating connection/i', $exception->getMessage());
    }

    /**
     * Drop the connection so the next connection() call opens a fresh one.
     *
     * The builder is dropped with it: it was constructed against the dead handle
     * and cached per connection.
     *
     * @return void
     */
    private function reconnect(): void
    {
        # Another instance got here first: take its connection, and with it the
        # transaction that may be open there.
        $current = $GLOBALS['databases']['connections'][$this->db] ?? null;
        if ($current instanceof \PDO && $this->connection !== null && $current !== $this->connection) {
            $this->connection = null;
            return;
        }

        unset(
            $GLOBALS['databases']['connected'][$this->db],
            $GLOBALS['databases']['builders'][$this->db]
        );

        # connections[] holds the live PDO once connected; clearing it makes
        # connection() rebuild from the original dsn/credentials.
        if (isset($GLOBALS['databases']['connections'][$this->db]) && $GLOBALS['databases']['connections'][$this->db] instanceof \PDO)
            $GLOBALS['databases']['connections'][$this->db] = $GLOBALS['databases']['dsn'][$this->db] ?? $GLOBALS['databases']['connections'][$this->db];

        $this->connection = null;
        $this->builder    = null;
    }

    /**
     * Make sure a builder exists, or say why it does not.
     *
     * connection() returns false for a name that is not in
     * database/connections.php. Without this the missing builder would surface
     * three frames later as "Call to a member function build() on null".
     *
     * @return void
     */
    private function requireBuilder(): void
    {
        if (!$this->builder) $this->connection();
        if ($this->builder) return;

        $known = implode(', ', array_keys($GLOBALS['databases']['connections'] ?? [])) ?: 'none';
        throw new \RuntimeException("DB: connection `" . ($this->db ?? $this->requestedDb ?? 'null') . "` is not defined in database/connections.php (defined: $known).");
    }

    /**
     * Forget this connection's table scheme on every layer it is held.
     *
     * Call it after the schema itself changes - migrations do. Dropping only the
     * json file is not enough: within the same process $GLOBALS['DB'] would keep
     * serving the pre-migration scheme, which is exactly what a seeder running
     * right after a migration would read.
     *
     * @return void
     */
    public function forgetScheme(): void
    {
        unset($GLOBALS['DB'][$this->dbname], self::$schemeMtimes[$this->dbname], self::$schemeChecked[$this->dbname]);
        GlobalCache::remove($this->schemeCacheKey());
        @unlink($this->cache_dir . "/" . $this->dbname . "/scheme.json");
        $this->dropCompiledSchemes();
    }

    /**
     * Is there an opcache to serve the scheme from? Never on the command line: a
     * copy written there could not be invalidated in the web server's opcache.
     */
    private static function opcached(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('opcache_invalidate') && ini_get('opcache.enable');
    }

    /**
     * The scheme kept on disk. With opcache it is read through a PHP copy that
     * stays in shared memory; decoding the JSON on every request grows with the
     * number of tables.
     *
     * Two files. A small one beside the JSON, named after its mtime and size, so a
     * changed scheme is a new name and opcache.validate_timestamps=0 can not serve
     * the old one. It holds the hash of the other, the scheme itself: tenants with
     * the same tables share that one, or every tenant would take its own few
     * hundred KB of opcache.
     *
     * @param string $path
     * @param int    $mtime
     * @return array|false
     */
    private function readScheme(string $path, int $mtime): array|false
    {
        if (!$mtime) return false;

        $compiled = self::opcached() ? substr($path, 0, -4) . $mtime . '-' . @filesize($path) . '.php' : null;
        $shared   = $this->cache_dir . '/_schemes/';

        if ($compiled && is_file($compiled) && is_string($hash = \zFramework\Run::cached($compiled))) {
            # A full opcache would compile it on every request, dearer than the JSON.
            $file = $shared . $hash . '.php';
            if (!@opcache_is_script_cached($file) && (@opcache_get_status(false)['cache_full'] ?? false)) $compiled = null;
            elseif (is_array($data = \zFramework\Run::cached($file))) return $data;
            # Gone or broken; while it is there it is not written again.
            else @unlink($file);
        }

        $data = json_decode((string) @file_get_contents($path), true);
        if (!$data) return false;

        if ($compiled) {
            $this->dropCompiledSchemes();
            $content = "<?php\nreturn " . var_export($data, true) . ";";
            $hash    = md5($content);

            if (!is_file($shared . $hash . '.php')) {
                # Old ones nobody may be using; one that is still in use is written again.
                foreach (glob($shared . '*.php') ?: [] as $file) if (@filemtime($file) < time() - 2592000) @unlink($file);
                self::writeCompiled($shared . $hash . '.php', $content);
            }
            self::writeCompiled($compiled, "<?php\nreturn '$hash';");
        }

        return $data;
    }

    private static function writeCompiled(string $file, string $content): void
    {
        @mkdir(dirname($file), 0755, true);
        $temporary = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporary, $content) !== false && !@rename($temporary, $file)) @unlink($temporary);
        @opcache_invalidate($file, true);
    }

    private function dropCompiledSchemes(): void
    {
        foreach (glob($this->cache_dir . "/" . $this->dbname . "/scheme.*.php") ?: [] as $file) {
            @unlink($file);
            if (self::opcached()) @opcache_invalidate($file, true);
        }
    }

    /**
     * Set all tables informations in database.
     *
     * Three layers, cheapest first:
     *   1. $GLOBALS['DB'] - within this request. table() calls tables() on every
     *      call, so without this the scheme was re-read from disk each time.
     *   2. opcache, through a PHP copy of the file (readScheme()); without
     *      opcache, APCu (GlobalCache). Neither decodes JSON.
     *   3. scheme.json on disk, and finally the server itself.
     *
     * The APCu entry carries the scheme file's mtime. Migrations delete that file
     * (see Kernel/Modules/Db.php), and a CLI migration cannot clear the FPM
     * process's APCu, so comparing mtime is what keeps a stale scheme from
     * surviving a migration. filemtime() is a stat call - orders of magnitude
     * cheaper than reading and decoding the file.
     *
     * @return array
     */
    private function tables(): array
    {
        # table() calls tables() on every call, so this runs dozens of times per
        # request. Once the scheme has been validated for this connection, serve it
        # without touching the filesystem again - a stat is cheap locally but not on
        # the network filesystems shared hosting runs on.
        #
        # The check is per request, not per call: $schemeChecked is cleared by
        # resetState(), so a long-running worker re-validates on the next request
        # and a migration is still noticed.
        if (isset($GLOBALS['DB'][$this->dbname], self::$schemeChecked[$this->dbname])) return $GLOBALS['DB'][$this->dbname];

        $path  = $this->cache_dir . "/" . $this->dbname . "/scheme.json";
        $mtime = @filemtime($path) ?: 0;

        # The scheme file's mtime validates every layer, so nothing has to announce
        # that the schema changed: a migration dropping the file, or anyone clearing
        # it by hand, invalidates the in-process copy and the APCu copy alike.
        if (isset($GLOBALS['DB'][$this->dbname]) && (self::$schemeMtimes[$this->dbname] ?? -1) === $mtime) {
            self::$schemeChecked[$this->dbname] = true;
            return $GLOBALS['DB'][$this->dbname];
        }

        $build = function () use ($path, $mtime) {
            $data = $this->readScheme($path, $mtime);
            if (!$data) {
                $this->requireBuilder();
                $data = $this->builder->setParent($this)->tables();
                file_put_contents2($path, json_encode($data, JSON_UNESCAPED_UNICODE));
                clearstatcache(true, $path);
            }
            return ['mtime' => @filemtime($path) ?: 0, 'data' => $data];
        };

        # opcache hands the array over as it is; APCu would copy it out each time.
        if (self::opcached()) $entry = $build();
        else {
            $key   = $this->schemeCacheKey();
            $entry = GlobalCache::cache($key, $build);

            if (($entry['mtime'] ?? -1) !== $mtime) {
                GlobalCache::remove($key);
                $entry = GlobalCache::cache($key, $build);
            }
        }

        self::$schemeMtimes[$this->dbname]  = $entry['mtime'] ?? 0;
        self::$schemeChecked[$this->dbname] = true;
        $GLOBALS['DB'][$this->dbname]      = $entry['data'];

        return $entry['data'];
    }

    /**
     * Get primary key.
     * @return string|null
     */
    public function getPrimary(): string|null
    {
        if (!$this->table) throw new \Exception('firstly you must select a table for get primary key.');
        return $this->primary ?? @$GLOBALS["DB"][$this->dbname]["TABLE_COLUMNS"][$this->table]['primary'] ?? null;
    }

    #region Columns Controls

    /**
     * Get table columns
     * @return array
     */
    public function columns(): array
    {
        $columns = array_column($GLOBALS["DB"][$this->dbname]["TABLE_COLUMNS"][$this->table]['columns'], 'COLUMN_NAME');
        if (count($this->guard ?? [])) $columns = array_diff($columns, $this->guard);
        return $columns;
    }

    /**
     * Get table column's lengths 
     * @return array
     */
    public function columnsLength(): array
    {
        $columns = [];
        foreach ($GLOBALS["DB"][$this->dbname]["TABLE_COLUMNS"][$this->table]['columns'] as $column) $columns[$column['COLUMN_NAME']] = $column['CHARACTER_MAXIMUM_LENGTH'] ?? 65535;
        return $columns;
    }

    /**
     * compare data and Columns max length
     * @param array $data
     * @return array
     */
    public function compareColumnsLength(array $data): array
    {
        $errors    = [];
        $lengthies = $this->columnsLength();
        foreach ($data as $key => $value) {
            $length = strlen($value);
            if ($length > $lengthies[$key]) $errors[$key] = [
                'length' => $length,
                'excess' => $length - $lengthies[$key],
                'max'    => $lengthies[$key],
            ];
        }

        return $errors;
    }

    #endregion


    #region Preparing
    /**
     * Observer trigger on CRUD methods.
     * @param string $name
     * @param array $args
     * @return mixed
     */
    private function trigger(string $name, mixed $args = []): mixed
    {
        if (!isset($this->observe)) return false;
        return call_user_func_array([new ($this->observe), 'router'], [$name, $args]);
    }

    /**
     * Reset build.
     * @return self
     */
    private function resetBuild(): self
    {
        $this->cache['buildQuery'] = $this->buildQuery;
        $this->buildQuery = [
            'select'       => [],
            'join'         => [],
            'where'        => [],
            'orderBy'      => [],
            'groupBy'      => [],
            'limit'        => [],
            'having'       => [],
            'sets'         => "",
            'realOrder'    => null,
            'replica'      => false,
            'fetchType'    => \PDO::FETCH_ASSOC
        ];
        return $this;
    }

    /**
     * Model's relatives.
     * @return self
     */
    private function closures(): self
    {
        # Per class, not per table: two models may share one table.
        if (isset($GLOBALS['model-closures'][static::class])) return $this;

        $closures = [];
        foreach ((new \ReflectionClass($this))->getMethods() as $closure) if (strstr($closure->class, 'Models') && !in_array($closure->name, $this->not_closures)) $closures[] = $closure->name;
        $GLOBALS['model-closures'][static::class] = $closures;
        return $this;
    }

    /**
     * Add Closure on/off.
     * @return self
     */
    public function closureMode(bool $mode = true): self
    {
        $this->setClosures = $mode;
        return $this;
    }

    /**
     * Set Closures for rows.
     * @return array
     */
    public function setClosures(array $rows): array
    {
        # Asked for here, not in reset(): it walks every method of the class, and a
        # query with closureMode(false) or a count has no use for the answer.
        $this->closures();
        $primary_key = $this->getPrimary();
        foreach ($rows as $key => $row) {
            # Collected first: added to the row one by one, each new key grew a copy of it.
            $closures = [];
            foreach ($GLOBALS['model-closures'][static::class] as $closure) $closures[$closure] = fn(...$args) => $this->{$closure}(...array_merge($args, [$row]));

            if (isset($row[$primary_key])) {
                $closures['update'] = fn($sets) => $this->where($primary_key, $row[$primary_key])->update($sets);
                $closures['delete'] = fn() => $this->where($primary_key, $row[$primary_key])->delete();
            }

            if ($closures) $rows[$key] = array_replace($row, $closures);
        }
        return $rows;
    }

    /**
     * PDO Fetch Type.
     * @param null|string $type
     * @return self
     */
    public function fetchType(null|string $type = null): self
    {
        # 'lazy' is gone: get() is the only reader of this and fetchAll() rejects
        # PDO::FETCH_LAZY outright, so asking for it could only ever have thrown.
        $this->buildQuery['fetchType'] = ['unique' => \PDO::FETCH_UNIQUE, 'keypair' => \PDO::FETCH_KEY_PAIR][$type] ?? \PDO::FETCH_ASSOC;
        return $this;
    }

    /**
     * Begin query for models.
     * this is empty
     * @return mixed
     */
    public function beginQuery()
    {
        return $this;
    }

    /**
     * Reset all data.
     * @return self
     */
    public function reset(): self
    {
        $this->resetBuild();
        if (method_exists($this, 'beginQuery')) $this->beginQuery();
        # It would reach the reads a write is decided by, and the one insert() ends with.
        if ($this->buildQuery['replica']) throw new \LogicException(static::class . ': replica() is for the query that can do with older rows, not for beginQuery().');
        return $this;
    }

    /**
     * Read from a replica: what comes back may be a little behind.
     *
     *   (new Post)->replica()->where('status', 1)->paginate(20);
     *
     * For lists, searches and reports - not for a stock, a balance, a sign-in or a row
     * that was just saved. Goes for get(), first(), count(), paginate(), chunk() and
     * the relations with() loads. Without `read` on the connection, with every replica
     * down, or inside a transaction, the primary answers.
     *
     * @param bool $mode
     * @return self
     */
    public function replica(bool $mode = true): self
    {
        $this->buildQuery['replica'] = $mode;
        return $this;
    }

    /**
     * Emre UZUN was here.
     * Added hash for unique key.
     * @param string $key
     * @param null|int $level
     * @return string
     */
    public function hashedKey(string $key, null|int $level = null): string
    {
        # A placeholder is [A-Za-z0-9_] and nothing else. Eight characters were
        # swapped before; `COUNT(*)` kept its star and PDO answered "parameter
        # was not defined" at execute. Everything else is folded to underscore.
        $base = preg_replace('/[^A-Za-z0-9_]/', '_', $key);
        if ($base === '' || ctype_digit($base[0])) $base = "k_$base";

        $key = $base . ($level ?: '');
        if (!isset($this->buildQuery['data'][$key])) return $key;

        # A counter on the base, not recursion on the extended key: that gave
        # id1, id12, id123 ... - names growing by one digit per value, 200 KB of
        # SQL for a whereIn() of four hundred. It goes on from the last number this
        # base was given: counted from 1 for every value, five thousand ids took
        # twelve million looks and 440 ms.
        $n = max(1, (int) $level, $this->buildQuery['counters'][$base] ?? 1);
        while (isset($this->buildQuery['data'][$base . $n])) $n++;
        $this->buildQuery['counters'][$base] = $n;
        return $base . $n;
    }
    #endregion

    #region BUILD QUERIES
    /**
     * Set Select
     * @param array|string $select
     * @return self
     */
    public function select($select): self
    {
        $this->buildQuery['select'] = $select;
        return $this;
    }

    /**
     * add a join
     * @param string $type
     * @param string $model
     * @param string $on
     * @return self
     */
    public function join(string $type, string $model, string $on = ""): self
    {
        $this->buildQuery['join'][] = [$type, $model, $on];
        return $this;
    }

    /**
     * add a "AND" where
     * @return self
     */
    public function where(): self
    {
        $this->wherePrev = 'AND';
        return self::addWhereOrHaving(func_get_args());
    }

    /**
     * add a "OR" where
     * @return self
     */
    public function whereOr(): self
    {
        $this->wherePrev = 'OR';
        return self::addWhereOrHaving(func_get_args());
    }

    /**
     * add a "AND NOT" where â€” negates the condition.
     * whereNot('status', 'active')          â†’ WHERE status != 'active'
     * whereNot('name', 'LIKE', '%test%')    â†’ WHERE name NOT LIKE '%test%'
     * @return self
     */
    public function whereNot(): self
    {
        $this->wherePrev = 'AND';
        return self::addWhereOrHaving(self::negateArgs(func_get_args()));
    }

    /**
     * add a "OR NOT" where â€” negates the condition with OR connector.
     * @return self
     */
    public function whereOrNot(): self
    {
        $this->wherePrev = 'OR';
        return self::addWhereOrHaving(self::negateArgs(func_get_args()));
    }

    /**
     * Negate where/having arguments.
     * 2-arg: ['key', value]          â†’ ['key', '!=', value]
     * 3-arg: ['key', 'op', value]    â†’ ['key', 'NOT op', value]
     * @param array $args
     * @return array
     */
    private static function negateArgs(array $args): array
    {
        if (count($args) === 2) return [$args[0], '!=', $args[1]];
        if (count($args) >= 3) return [$args[0], 'NOT ' . $args[1], $args[2]];
        return $args;
    }

    /**
     * Add where or having.
     * @param array $parameters
     * @return self
     */
    private function addWhereOrHaving(array $parameters, string $addtype = 'where'): self
    {
        if (gettype($parameters[0]) == 'array') {
            # A filter array that came out empty is the normal way of saying "nothing to
            # add", and there is nothing to wrap. Recorded anyway, the driver still
            # wrote its parentheses: `WHERE publish = :publish ()`.
            if (!count($parameters[0])) return $this;

            $type    = 'group';
            $queries = [];
            foreach ($parameters[0] as $query) {
                $prepare = $this->prepareWhere($query);
                $queries[] = [
                    'key'      => $prepare['key'],
                    'operator' => $prepare['operator'],
                    'value'    => $prepare['value'],
                    'prev'     => $prepare['prev']
                ];
            }
        } else {
            $type    = 'row';
            $prepare = $this->prepareWhere($parameters);
            $queries = [
                [
                    'key'      => $prepare['key'],
                    'operator' => $prepare['operator'],
                    'value'    => $prepare['value'],
                    'prev'     => $prepare['prev']
                ]
            ];
        }

        $this->buildQuery[$addtype][] = [
            'type'     => $type,
            'queries'  => $queries
        ];

        return $this;
    }

    /**
     * Append data to buildQuery.
     * @param string $key
     * @param mixed $value
     */
    private function appendData(string $key, mixed $value): void
    {
        switch (gettype($value)) {
            case 'object':
                $value = json_encode((array) $value, JSON_UNESCAPED_UNICODE);
                break;
            case 'array':
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
                break;

            # PDO binds false as '' - MariaDB coerces that to 0 with a warning,
            # MySQL under STRICT_TRANS_TABLES refuses the row (1366).
            case 'boolean':
                $value = (int) $value;
                break;
        }

        $this->buildQuery['data'][$key] = $value;
    }

    /**
     * Where In sql build.
     * @param string $column
     * @param array $in
     * @param string $prev
     * @return self
     */
    public function whereIn(string $column, array $in = [], string $prev = "AND"): self
    {
        # `IN ()` is not SQL; an empty list means no row can match.
        if (!$in) return $this->whereRawList('1 = 0', $prev);

        $hashed_keys = [];
        foreach ($in as $value) {
            $hashed_key    = $this->hashedKey($column);
            $hashed_keys[] = $hashed_key;
            $this->appendData($hashed_key, $value);
        }

        $this->buildQuery['where'][] = [
            'type'     => 'row',
            'queries'  => [
                [
                    'raw'      => true,
                    'key'      => $column,
                    'operator' => 'IN',
                    'value'    => '(:' . implode(', :', $hashed_keys) . ')',
                    'prev'     => $prev
                ]
            ]
        ];

        return $this;
    }

    /**
     * Where MOT In sql build.
     * @param string $column
     * @param array $in
     * @param string $prev
     * @return self
     */
    public function whereNotIn(string $column, array $in = [], string $prev = "AND"): self
    {
        # Nothing to exclude: every row matches.
        if (!$in) return $this->whereRawList('1 = 1', $prev);

        $hashed_keys = [];
        foreach ($in as $value) {
            $hashed_key    = $this->hashedKey($column);
            $hashed_keys[] = $hashed_key;
            $this->appendData($hashed_key, $value);
        }

        $this->buildQuery['where'][] = [
            'type'     => 'row',
            'queries'  => [
                [
                    'raw'      => true,
                    'key'      => $column,
                    'operator' => 'NOT IN',
                    'value'    => '(:' . implode(', :', $hashed_keys) . ')',
                    'prev'     => $prev
                ]
            ]
        ];

        return $this;
    }

    /**
     * A constant condition in place of an IN list that has no members.
     *
     * @param string $condition
     * @param string $prev
     * @return self
     */
    private function whereRawList(string $condition, string $prev): self
    {
        [$key, $value] = explode(' = ', $condition);
        $this->buildQuery['where'][] = [
            'type'    => 'row',
            'queries' => [['raw' => true, 'key' => $key, 'operator' => '=', 'value' => $value, 'prev' => $prev]],
        ];

        return $this;
    }

    /**
     * Where between sql build.
     * @param string $column
     * @param mixed $start
     * @param mixed $stop
     * @param string $prev
     * @return self
     */
    public function whereBetween(string $column, $start, $stop, string $prev = 'AND'): self
    {
        $uniqid = uniqid();

        $this->buildQuery['where'][] = [
            'type'     => 'row',
            'queries'  => [
                [
                    'raw'      => true,
                    'key'      => $column,
                    'operator' => 'BETWEEN',
                    'value'    => ":start_$uniqid AND :stop_$uniqid",
                    'prev'     => $prev
                ]
            ]
        ];

        $this->buildQuery['data']["start_$uniqid"] = $start;
        $this->buildQuery['data']["stop_$uniqid"]  = $stop;

        return $this;
    }

    /**
     * Where NOT between sql build.
     * @param string $column
     * @param mixed $start
     * @param mixed $stop
     * @param string $prev
     * @return self
     */
    public function whereNotBetween(string $column, $start, $stop, string $prev = 'AND'): self
    {
        return $this->whereBetween("$column NOT", $start, $stop, $prev);
    }

    /**
     * Raw where query sql build.
     * @param string $sql
     * @param array $data
     * @param string $prev
     * @return self
     */
    public function whereRaw(string $sql, array $data = [], string $prev = "AND"): self
    {
        $this->buildQuery['where'][] = [
            'type'     => 'row',
            'queries'  => [
                [
                    'raw'      => true,
                    'key'      => null,
                    'operator' => $sql,
                    'value'    => null,
                    'prev'     => $prev
                ]
            ]
        ];

        foreach ($data as $key => $value) $this->appendData($key, $value);

        return $this;
    }

    /**
     * Rows holding every word of the term, through the columns' `fulltext` index.
     *
     * Words match from their beginning: `serv` finds `servis`, `rvis` does not -
     * that is LIKE's job, and a full scan. The columns are the ones of one index,
     * all of them. A blank term adds no condition.
     *
     * @param string|array $columns
     * @param ?string $term What the visitor typed; operators in it mean nothing.
     * @param string $prev
     * @return self
     */
    public function search(string|array $columns, ?string $term, string $prev = "AND"): self
    {
        if (trim((string) $term) === '') return $this;

        $words = preg_split('/[^\p{L}\p{N}_]+/u', (string) $term, -1, PREG_SPLIT_NO_EMPTY);
        if (!$words) return $this->whereRawList('1 = 0', $prev);

        $key = $this->hashedKey('search');
        if ($this->driver === 'pgsql') {
            $match = self::searchVector((array) $columns) . " @@ to_tsquery('simple', :$key)";
            $value = implode(' & ', array_map(fn($word) => "$word:*", $words));
        } else {
            # InnoDB does not index these, nor words under three letters: requiring
            # one that stands beside other words would hide the row it is in.
            $skipped = ['about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'und', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www'];
            $indexed = fn($word) => mb_strlen($word) > 2 && !in_array(mb_strtolower($word), $skipped, true);
            $any     = (bool) array_filter($words, $indexed);
            $match = 'MATCH (' . implode(', ', (array) $columns) . ") AGAINST (:$key IN BOOLEAN MODE)";
            $value = implode(' ', array_map(fn($word) => ($any && !$indexed($word) ? '' : '+') . "$word*", $words));
        }

        return $this->whereRaw($match, [$key => $value], $prev);
    }

    /**
     * What PostgreSQL searches in. The index and the query have to say it alike,
     * so `db migrate` builds the index from this too.
     *
     * @param array $columns
     * @return string
     */
    public static function searchVector(array $columns): string
    {
        $text = implode(" || ' ' || ", array_map(fn($column) => "coalesce($column, '')", $columns));
        return "to_tsvector('simple', regexp_replace($text, '[^[:alnum:]_]+', ' ', 'g'))";
    }

    /**
     * Prepare where
     * @param array $data
     * @return array
     */
    private function prepareWhere(array $data): array
    {
        $key      = $data[0];
        $prev     = $this->wherePrev;
        $operator = "=";
        $value    = null;

        $count    = count($data);

        if ($count == 2) {
            $value = $data[1];
        } elseif ($count >= 3) {
            $operator = $data[1];
            $value    = $data[2];
        }

        # A fourth element is the connector, and the only way to write an OR between
        # two conditions of the same group: the method name sets the group's own
        # connector, not the one inside it. It was read nowhere, so the documented
        # [['status','published'], ['views','>',50,'OR']] quietly came out as AND and
        # dropped every row the OR was there to include. Three elements cannot carry
        # one - that form is already [column, operator, value].
        if (isset($data[3])) {
            $prev = strtoupper(trim((string) $data[3]));
            if (!in_array($prev, ['AND', 'OR'], true))
                throw new \InvalidArgumentException("DB: `$key` was given `{$data[3]}` as a connector; it can only be AND or OR.");
        }

        # A null value is only meaningful next to a null-aware operator. Everywhere else
        # the builder skips both the bind and the placeholder, emitting "WHERE key = LIMIT 1"
        # (SQLSTATE 42000 / 1064) far away from the code that leaked the null.
        if ($value === null && !in_array(strtoupper(trim($operator)), self::NULL_OPERATORS, true))
            throw new \InvalidArgumentException("DB: `$key` was given a null value with the `$operator` operator. For a null check write where('$key', 'IS NULL', null); otherwise fix the null leaking into the query.");

        return compact('key', 'operator', 'value', 'prev');
    }

    /**
     * add a "AND" having
     * @return self
     */
    public function having(): self
    {
        $this->wherePrev = 'AND';
        return self::addWhereOrHaving(func_get_args(), 'having');
    }

    /**
     * add a "OR" having
     * @return self
     */
    public function havingOr(): self
    {
        $this->wherePrev = 'OR';
        return self::addWhereOrHaving(func_get_args(), 'having');
    }

    /**
     * add a "AND NOT" having
     * havingNot('count', 5)              â†’ HAVING count != 5
     * havingNot('name', 'LIKE', '%x%')   â†’ HAVING name NOT LIKE '%x%'
     * @return self
     */
    public function havingNot(): self
    {
        $this->wherePrev = 'AND';
        return self::addWhereOrHaving(self::negateArgs(func_get_args()), 'having');
    }

    /**
     * add a "OR NOT" having
     * @return self
     */
    public function havingOrNot(): self
    {
        $this->wherePrev = 'OR';
        return self::addWhereOrHaving(self::negateArgs(func_get_args()), 'having');
    }

    /**
     * Set Order By
     * @param array $data
     * @return self
     */
    public function orderBy(array $data = []): self
    {
        $this->buildQuery['orderBy'] = $data;
        return $this;
    }

    /**
     * Set Group By
     * @param array $data
     * @return self
     */
    public function groupBy(array $data = []): self
    {
        $this->buildQuery['groupBy'] = $data;
        return $this;
    }

    /**
     * Set limit
     * @param int $startPoint
     * @param mixed $getCount
     * @return self
     */
    public function limit(int $startPoint = 0, $getCount = null): self
    {
        $this->buildQuery['limit'] = [$startPoint, $getCount];
        return $this;
    }

    /**
     * Select the row's position in the table's default order as an extra column.
     *
     * Once a list is sorted by the user, the per-page counter ($list['start']++)
     * says nothing about where a row actually sits. This adds an index-only
     * correlated count over the primary key:
     *
     *   (SELECT COUNT(*) FROM posts zf_ro WHERE zf_ro.id >= posts.id) AS real_order
     *
     * Only the primary key index is read, never the table data, so on a page of
     * 20 rows the cost stays in the millisecond range.
     *
     * The subquery repeats no WHERE clause on purpose: the number is the row's
     * position in the whole table, not within the current filter. Ranking inside
     * a filter would mean duplicating every condition into the subquery.
     *
     * Example:
     *   $list = (new Posts)->withRealOrder()->paginate(20);
     *   // in the view: $item['real_order']
     *
     * @param string $as         column name to read in the view
     * @param string $direction  DESC (default, matching "newest first") or ASC
     * @return self
     */
    public function withRealOrder(string $as = 'real_order', string $direction = 'DESC'): self
    {
        if (!$primary = $this->getPrimary()) throw new \Exception("withRealOrder() needs a primary key on `{$this->table}`.");

        $comparison = strtoupper(trim($direction)) === 'ASC' ? '<=' : '>=';

        # Ranked among the rows the model can see: on a soft-delete model the
        # subquery counted trashed rows too, so the visible list started at a
        # rank above its own length.
        $soft = '';
        if (isset($this->softDelete)) $soft = $this->deleted_at_type === 'bool' ? " AND zf_ro.{$this->deleted_at} = 1" : " AND zf_ro.{$this->deleted_at} IS NULL";

        $this->buildQuery['realOrder'] = "(SELECT COUNT(*) FROM {$this->table} zf_ro WHERE zf_ro.{$primary} {$comparison} {$this->table}.{$primary}{$soft}) AS {$as}";

        return $this;
    }

    #endregion

    #region CRUD Proccesses

    /**
     * get rows with query string
     * @return array
     */
    public function get(): array
    {
        # Read before the call, not inside it: run() ends in reset(), which puts
        # fetchType back to its default, and PHP evaluates $this->run() before the
        # argument next to it.
        $fetchType = $this->buildQuery['fetchType'];
        $this->eagerReplica = $this->buildQuery['replica'];
        $rows      = $this->run()->fetchAll($fetchType);

        # Closures and eager loading key onto a row by column name, which only
        # works for FETCH_ASSOC. FETCH_KEY_PAIR returns scalars, and FETCH_UNIQUE
        # moves the primary key out of the row into the array key.
        return $this->dress($rows, $fetchType === \PDO::FETCH_ASSOC);
    }

    /**
     * Rows as get() hands them out: closures on, relations loaded. By reference: with
     * the caller holding them as well, changing a row would copy each one.
     */
    private function dress(array &$rows, bool $keyed = true): array
    {
        if ($this->setClosures && $keyed) $rows = $this->setClosures($rows);

        # After setClosures, so an eager loaded relation replaces its closure with
        # the value itself - $item['posts'] instead of $item['posts']().
        if ($this->eagerLoad) {
            if ($keyed) $this->loadRelations($rows);
            $this->eagerLoad = [];
        }

        return $rows;
    }

    /**
     * Read a table of any size a piece at a time, in constant memory.
     *
     *   (new Order)->where('paid', 0)->with('user')->chunk(1000, function (array $orders) {
     *       foreach ($orders as $order) ...
     *   });
     *
     * Each piece starts after the last key of the one before, so the hundredth costs
     * what the first did, and rows the callback updates or deletes do not shift the
     * rest. The order is the key's; orderBy() is not read.
     *
     * @param int         $size   Rows at a time.
     * @param \Closure    $work   fn(array $rows). Returning false stops.
     * @param string|null $column Go by this column instead of the primary key. It has to
     *                            be unique, indexed and never NULL.
     * @return int Rows handed over. limit($n) caps it.
     */
    public function chunk(int $size, \Closure $work, ?string $column = null): int
    {
        if ($size < 1) throw new \InvalidArgumentException('chunk(): the size is at least 1.');

        $build = $this->buildQuery;
        $eager = $this->eagerLoad;
        $mode  = $this->setClosures;

        if ($build['groupBy'] || $build['having']) throw new \InvalidArgumentException('chunk(): a grouped result has no key to go on from.');
        if (!empty($build['limit'][1])) throw new \InvalidArgumentException('chunk(): limit($count) caps it, limit($start, $count) has no meaning here.');

        $column ??= $this->getPrimary() ?? throw new \InvalidArgumentException("chunk(): `{$this->table}` has no primary key; name a unique column.");
        if (!str_contains($column, '.')) $column = "{$this->table}.$column";

        $left = $build['limit'] ? (int) $build['limit'][0] : PHP_INT_MAX;
        $done = 0;
        $last = null;
        $page = $size;

        while ($left > 0) {
            # Everything as it was: the callback may have used this very object.
            $this->buildQuery  = $build;
            $this->eagerLoad   = $eager;
            $this->setClosures = $mode;

            $after = null;
            if ($last !== null) $this->appendData($after = $this->hashedKey('zf_after'), $last);
            $this->buildQuery['chunk']     = compact('column', 'after');
            $this->buildQuery['orderBy']   = [$column => 'ASC'];
            $this->buildQuery['fetchType'] = \PDO::FETCH_ASSOC;
            $this->limit($take = min($page, $left));

            $rows = $this->run()->fetchAll(\PDO::FETCH_ASSOC);
            $more = count($rows) === $take;

            # A join repeats a row, and the cut may fall between two of the same key.
            # The last key waits for the next piece, whole; one that fills the piece by
            # itself is asked for again with more room.
            if ($more && $build['join'] && $take < $left) {
                $whole = array_filter($rows, fn($row) => $row['zf_chunk'] !== $rows[$take - 1]['zf_chunk']);
                if (!$whole) {
                    $page *= 2;
                    continue;
                }
                $rows = $whole;
            }

            if (!$rows) break;

            $page  = $size;
            $last  = end($rows)['zf_chunk'];
            $left -= count($rows);
            $done += count($rows);
            foreach ($rows as &$row) unset($row['zf_chunk']);
            unset($row);

            $this->eagerReplica = $build['replica'];
            if ($work($this->dress($rows)) === false || !$more) break;
        }

        return $done;
    }

    /**
     * Row count
     * @return int
     */
    public function count(): int
    {
        # Counted by the server. Reading rowCount() off a SELECT would mean
        # fetching every row into PHP first, which is what buffered queries do -
        # expensive on a large table, and worse inside a loop.
        $this->buildQuery['realOrder'] = null;
        $this->buildQuery['orderBy']   = [];

        # A grouped result has to be counted from the outside - COUNT() inside the
        # query would count each group's members rather than the groups.
        if (!empty($this->buildQuery['groupBy']) || !empty($this->buildQuery['having'])) {
            $this->buildQuery['limit'] = [];

            $inner = $this->buildSQL('select');
            $data  = $this->buildQuery['data'] ?? [];
            $this->readReplica = $this->buildQuery['replica'];
            $this->resetBuild();

            return (int) ($this->prepare("SELECT COUNT(*) as count FROM ({$inner}) as sub", $data)->fetch(\PDO::FETCH_ASSOC)['count'] ?? 0);
        }

        $this->buildQuery['groupBy'] = [];

        # A join can repeat the same row, hence DISTINCT. Without a primary key
        # there is nothing to be distinct about, so count rows instead.
        $primary = $this->getPrimary();
        $column  = $primary ? (!empty($this->buildQuery['join']) ? 'DISTINCT ' : '') . "{$this->table}.{$primary}" : '*';

        # The count row is not a model row: get() would hand it to loadRelations(),
        # which reads its primary key and passes null to the relation. The eager list
        # is set aside for this one query and put back - paginate() needs it after.
        $eager = $this->eagerLoad;
        $this->eagerLoad = [];
        $count = (int) ($this->select("COUNT({$column}) as count")->first()['count'] ?? 0);
        $this->eagerLoad = $eager;

        return $count;
    }

    /**
     * get one row in rows
     * @return array
     */
    public function first(): array
    {
        return $this->limit(1)->get()[0] ?? [];
    }

    /**
     * Find row by primary key
     * @param string $value
     * @return array
     */
    public function find(string $value): array
    {
        return $this->where($this->getPrimary(), $value)->first();
    }

    /**
     * Seek
     * @param array $lastrow
     * @return bool
     */
    protected function seek(?array $lastrow = null): bool
    {
        if (!$lastrow) return false;

        $orderBy = count($this->buildQuery['orderBy'])
            ? $this->buildQuery['orderBy']
            : [$this->getPrimary() => 'ASC'];

        $conditions  = [];
        $data        = [];
        $prevColumns = [];

        foreach ($orderBy as $column => $dir) {
            $hashed_key = $this->hashedKey($column);
            $param      = strtoupper($dir) === 'DESC' ? '<' : '>';

            // Lexicographical
            $lexConditions = [];
            foreach ($prevColumns as $prev) {
                $lexConditions[] = "$prev = :$prev";
                $data[$prev]     = $lastrow[$prev];
            }

            $lexConditions[]   = "$column $param :$hashed_key";
            $data[$hashed_key] = $lastrow[$column];

            $conditions[]  = '(' . implode(' AND ', $lexConditions) . ')';
            $prevColumns[] = $hashed_key;
        }

        $seekWhere = implode(' OR ', $conditions);

        $this->whereRaw($seekWhere, $data);

        return true;
    }


    /**
     * paginate
     * @param int $per_page
     * @param string $page_id
     * @return array
     */
    public function paginate(int $per_page = 20, string $page_id = 'page', null|string $cache_id = null): array
    {
        if (!$cache_id) {
            # Nothing to forget for a visitor without a session, and asking would open one.
            if (Session::exists()) Session::callback(function () {
                unset($_SESSION[$this->db][$this->dbname]['paginate']['cache']);
            });
        } else {
            $cache = Session::callback(fn() => $_SESSION[$this->db][$this->dbname]['paginate']['cache'][$cache_id] ?? false);
            if ($cache) $row_count = $cache;
        }

        if (!isset($row_count)) {
            $snapshot = $this->buildQuery;

            # The ranking subquery would run once per counted row for nothing.
            $this->buildQuery['realOrder'] = null;

            if (!empty($this->buildQuery['groupBy']) || !empty($this->buildQuery['having'])) {
                // exists GROUP BY or HAVING subquery
                $this->buildQuery['orderBy'] = [];
                $this->buildQuery['limit']   = [];
                $innerSQL  = $this->buildSQL('select');
                $innerData = $this->buildQuery['data'] ?? [];
                $this->readReplica = $snapshot['replica'];
                $this->resetBuild();
                $row_count = $this->prepare("SELECT COUNT(*) as count FROM ({$innerSQL}) as sub", $innerData)->fetch(\PDO::FETCH_ASSOC)['count'];
            } else {
                // Normal count
                $this->buildQuery['orderBy'] = [];
                $this->buildQuery['groupBy'] = [];
                # See count(): the count row must not be eager loaded.
                $eager = $this->eagerLoad;
                $this->eagerLoad = [];
                $row_count = $this->select("COUNT(" . (!empty($this->buildQuery['join']) ? 'DISTINCT ' : null) . "{$this->table}.{$this->getPrimary()}) as count")->first()['count'];
                $this->eagerLoad = $eager;
            }

            $this->buildQuery = $snapshot;

            if ($cache_id) Session::callback(fn() => $_SESSION[$this->db][$this->dbname]['paginate']['cache'][$cache_id] = $row_count);
        }

        $uniqueID         = uniqid();

        # The page number is the visitor's to send: ?page=1.7 produced start 2.4
        # and "2.4 / 3.4" in the strip; ?page[] was an array. An int, at least 1.
        $current_page     = max(1, (int) (is_scalar($page = request($page_id)) ? $page : 1));
        $page_count       = ceil($row_count / $per_page);

        if ($current_page > $page_count) $current_page = $page_count;
        elseif ($current_page <= 0) $current_page = 1;

        $start_count = ($per_page * ($current_page - 1));
        if (!$row_count) $start_count = -1;

        @parse_str(@$_SERVER['QUERY_STRING'], $queryString);
        $queryString[$page_id] = "change_page_$uniqueID";
        $url = "?" . http_build_query($queryString);

        # seek test.
        // $items = !$this->seek(Session::get('last-item-test')) ? self::limit($start_count, $per_page)->get() : self::limit($per_page)->get();
        // Session::set('last-item-test', @end(json_decode(json_encode($items, JSON_UNESCAPED_UNICODE), true)));
        #

        $items = self::limit(!($start_count < 0) ? $start_count : 0, $per_page)->get();
        return [
            'items'          => $row_count ? $items : [],
            'item_count'     => $row_count,
            'shown'          => ($start_count + 1) . " / " . (($per_page * $current_page) >= $row_count ? $row_count : ($per_page * $current_page)),
            'start'          => ($start_count + 1),

            'per_page'       => $per_page,
            'page_count'     => $page_count,
            'current_page'   => $current_page,

            'links'          => function ($view = null) use ($page_count, $current_page, $url, $uniqueID) {
                if (!$view) $view = Config::framework('pagination.default-view') ?? config('app.pagination.default-view');

                $pages = \zFramework\Core\Helpers\_Array::pages((int) $page_count, (int) $current_page, $url, "change_page_$uniqueID", $view);

                return view($view, compact('pages', 'page_count', 'current_page', 'url', 'uniqueID'));
            }
        ];
    }

    /**
     * Insert a row to database
     * @param array $sets
     * @return array|int
     */
    public function insert(array $sets = [], bool $just_insert = false): array|int
    {
        $this->resetBuild();

        if ($new_sets = $this->trigger('insert', $sets)) $sets = $new_sets;

        $hashed_keys = [];
        foreach ($sets as $key => $value) {
            $hashed_key    = $this->hashedKey($key);
            $hashed_keys[] = $hashed_key;
            $this->appendData($hashed_key, $value);
        }

        $this->buildQuery['sets'] = " (" . implode(', ', array_keys($sets)) . ") VALUES (:" . implode(', :', $hashed_keys) . ") ";
        $statement = $this->run(__FUNCTION__);
        $insert    = $statement->rowCount();
        if ($insert && ($key = $this->getPrimary()) && isset($sets[$key])) $this->builder->keyInserted($key, $sets[$key]);

        if (!$just_insert && $insert && $primary = $this->getPrimary()) {
            # A driver whose INSERT carries the row back (PostgreSQL's RETURNING *,
            # appended in its build()) answers here in the same round-trip. MySQL's
            # statement has nothing to fetch and quietly hands back false.
            try {
                $returned = $statement->fetch(\PDO::FETCH_ASSOC);
            } catch (\Throwable) {
                $returned = false;
            }

            if (is_array($returned)) {
                # Shaped as first() would shape it: guarded columns out - the
                # framework's own User guards password - and the per-row
                # update()/delete() closures on unless closureMode(false) turned
                # them off, so the row reads the same on
                # every driver.
                foreach ((array) ($this->guard ?? []) as $hidden) unset($returned[$hidden]);
                $inserted_row = $this->setClosures ? $this->setClosures([$returned])[0] : $returned;
                $this->resetBuild();
                $this->trigger('inserted', $inserted_row);
            } else {
                # lastInsertId() is "0" on a table whose key is not AUTO_INCREMENT
                # (`primary:noincrement`, uuid) - and throws on a driver with no
                # session sequence to read: the key is whatever the caller set.
                try {
                    $id = $this->connection()->lastInsertId();
                } catch (\Throwable) {
                    $id = null;
                }
                if (!$id || $id === '0') $id = $sets[$primary] ?? null;

                if ($id !== null) {
                    $inserted_row = $this->resetBuild()->where($primary, $id)->first() ?? [];
                    $this->trigger('inserted', $inserted_row);
                }
            }
        }

        return isset($inserted_row) ? $inserted_row : $insert;
    }

    /**
     * Update row(s) in database
     * @param array $sets
     * @return int
     */
    public function update(array $sets = []): int
    {
        if ($new_sets = $this->trigger('update', $sets)) $sets = $new_sets;

        $update = $this->writeSets($sets);
        if ($update) $this->trigger('updated');

        return $update;
    }

    /**
     * The UPDATE itself, without the update observers.
     *
     * Soft delete goes through an UPDATE, and running it via update() fired
     * onupdate()/onupdated() with ['deleted_at' => ...] - a hook rewriting
     * sets (timestamps, hashing) ran on a delete. delete() fires its own
     * ondelete()/ondeleted() pair and writes through this.
     *
     * @param array $sets
     * @return int
     */
    private function writeSets(array $sets): int
    {
        $this->buildQuery['sets'] = " SET ";

        foreach ($sets as $key => $value) {
            $hashed_key = $this->hashedKey($key);
            $this->appendData($hashed_key, $value);
            $this->buildQuery['sets'] .= "$key = :$hashed_key, ";
        }

        $this->buildQuery['sets'] = rtrim($this->buildQuery['sets'], ', ');
        return $this->run('update')->rowCount();
    }

    /**
     * Delete row(s) in database
     * @return int
     */
    public function delete(): int
    {
        $this->trigger('delete');

        if (!isset($this->softDelete)) $delete = $this->run(__FUNCTION__)->rowCount();
        else $delete = $this->writeSets([$this->deleted_at => [
            'date' => Date::timestamp(),
            'bool' => 0
        ][$this->deleted_at_type]]);

        $this->trigger('deleted');
        return $delete;
    }
    #endregion

    #region BUILD & Execute

    /**
     * Debug mode for sql queries
     * @param bool $mode
     * @return self
     */
    public function sqlDebug(bool $mode): self
    {
        $this->sqlDebug = $mode;
        return $this;
    }

    /**
     * Create debug sql
     * @param string $sql
     * @param array $data
     * @return string
     */
    public function debugSQL(string $sql, array $data = []): string
    {
        # Bindings passed in win over the ones on the current query, so a caller
        # can render a statement that is no longer being built.
        $data = count($data) ? $data : $this->buildQuery['data'] ?? [];

        # One pass over the placeholders rather than one str_replace per binding.
        # Replacing `:name` first also ate the head of `:name_2` and left `'veli'_2`
        # behind, and which of the two went first was down to the order of the array.
        #
        # Numbers go in unquoted: this string is handed to EXPLAIN ANALYZE further
        # down, and a quoted integer changes how the server reads an index - the
        # analysis would describe a query nobody ran.
        return preg_replace_callback('/:([a-zA-Z_][a-zA-Z0-9_]*)/', function ($m) use ($data) {
            if (!array_key_exists($m[1], $data)) return $m[0];

            $value = $data[$m[1]];

            # Only null is null. `!$value` also caught 0, '' and '0', so a row matched
            # on status = 0 was reported as status = null.
            if ($value === null) return 'NULL';
            if (is_bool($value)) return $value ? '1' : '0';
            if (is_int($value) || is_float($value)) return (string) $value;

            return $this->connection()->quote((string) $value);
        }, $sql);
    }

    /**
     * Build a sql query for execute.
     * @param string $type
     * @param bool $debug_output
     * @return string
     */
    public function buildSQL(string $type = 'select'): string
    {
        $this->requireBuilder();
        $sql = $this->builder->setParent($this)->build($type);

        if ($this->sqlDebug) {
            $debug_sql   = $this->debugSQL($sql);
            $fingerprint = DbCollector::fingerprint($debug_sql);
            ob_start();
            echo "# $fingerprint " . $this->dbname . " Begin SQL Query:\n";
            var_dump($debug_sql);
            echo "\nAnalyze query: ";
            try {
                # A SELECT only: measuring a statement runs it, and both servers would
                # run an UPDATE here too, before the real one.
                if (!DbCollector::isSelect($debug_sql)) echo "*NOT A SELECT, NOT RUN*";
                else var_dump($this->connection()->query(DbCollector::measureStatement($this->connection(), $debug_sql))->fetchAll(\PDO::FETCH_ASSOC));
            } catch (\Throwable) {
                echo "*UNSUPPORTED EXPLAIN ANALYZE*";
            }

            echo "\n#End of SQL Query\n";
            $debug = ob_get_clean();
            file_put_contents2(base_path("/db-debug/" . time()), $debug, FILE_APPEND);
        }

        return $sql;
    }

    /**
     * Run created sql query.
     * @param string $type
     * @return mixed
     */
    public function run(string $type = 'select'): mixed
    {
        $sql = $this->buildSQL($type);
        $this->readReplica = $type === 'select' && $this->buildQuery['replica'];
        return $this->prepare($sql);
    }
    #endregion

    #region Transaction

    /**
     * Check table is using InnoDB engine.
     * @return bool
     */
    private function checkisInnoDB(): bool
    {
        if (empty($this->table)) throw new \Exception('This table is not defined.');

        # Storage engines are a MySQL concept: MyISAM silently ignores a
        # transaction, which is what this guard exists to catch. PostgreSQL and
        # the like are transactional whatever the table is - their engine slot
        # holds null and the guard would have refused every one of them.
        if ($this->driver !== 'mysql') return true;

        if ($GLOBALS["DB"][$this->dbname]["TABLE_ENGINES"][$this->table] == 'InnoDB') return true;
        throw new \Exception('This table is not InnoDB. If you want to use transaction system change store engine to InnoDB.');
    }

    /**
     * Begin transaction.
     * @return self
     */
    public function beginTransaction(): self
    {
        $this->checkisInnoDB();
        unset(self::$lostTransactions[$this->db]);

        # Nothing has been written yet, so a connection that idled out is simply
        # replaced, as prepare() does.
        try {
            $this->connection()->beginTransaction();
        } catch (\PDOException $exception) {
            if (!$this->connectionLost($exception)) throw $exception;
            $this->reconnect();
            $this->connection()->beginTransaction();
        }
        return $this;
    }

    /**
     * Rollback changes.
     * @return self
     */
    public function rollback(): self
    {
        # A lost connection was rolled back by the server.
        if (isset(self::$lostTransactions[$this->db])) {
            unset(self::$lostTransactions[$this->db]);
            return $this;
        }

        try {
            $this->connection()->rollBack();
        } catch (\PDOException $exception) {
            if (!$this->connectionLost($exception)) throw $exception;
            $this->reconnect();
        }
        return $this;
    }

    /**
     * Save all changes.
     * @return self
     */
    public function commit(): self
    {
        if (isset(self::$lostTransactions[$this->db])) throw new \RuntimeException("DB: nothing was committed, the connection `{$this->db}` was lost inside the transaction.");

        $this->connection()->commit();
        return $this;
    }
    #endregion
}
