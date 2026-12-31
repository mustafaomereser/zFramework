<?php

namespace zFramework\Core\Facades\DB;

use zFramework\Core\Facades\Log;

/**
 * The read-only copies of a database, for DB::replica().
 *
 *   'local' => ['mysql:host=10.0.0.1;dbname=shop', 'user', 'pass',
 *       'read'    => ['10.0.0.2', '10.0.0.3:3307'],
 *       'max-lag' => 10,
 *   ],
 *
 * Loaded by the first replica() of a request, connected by its first query. What
 * can not be used - down, too far behind, not a replica any more - is passed over
 * for a few seconds by every process, and with none left the primary answers.
 */
class Replica
{
    /**
     * Seconds a replica that failed is left alone.
     */
    private const REST = 10;

    /**
     * Open handles, by dsn and user: two connections that name the same replica of
     * the same database share it, two tenants never do.
     */
    private static array $open = [];

    /**
     * The replica this request reads from, by the primary's dsn: [key in $open or
     * null, until when]. One for the whole request: a second one may be further
     * behind, and time would run backwards. A process that runs for hours looks again.
     */
    private static array $chosen = [];

    public static function flushRequestState(): void
    {
        self::$chosen = [];
    }

    /**
     * @param array  $entry The connection as written in database/connections.php.
     * @param string $dir   Where to note the ones that are resting.
     * @return \PDO|null Null: read from the primary.
     */
    public static function connect(array $entry, string $dir): ?\PDO
    {
        if (empty($entry['read'])) return null;

        $primary = $entry[0] . '|' . $entry[1];
        if (isset(self::$chosen[$primary]) && self::$chosen[$primary][1] > time()) {
            $key = self::$chosen[$primary][0];
            if ($key === null) return null;
            if (isset(self::$open[$key])) return self::$open[$key];
        }

        $replicas = self::listed($entry);
        shuffle($replicas);

        foreach ($replicas as [$dsn, $user, $pass]) {
            $key     = "$dsn|$user";
            $resting = $dir . '/replica-' . md5($key) . '.down';

            clearstatcache(true, $resting);
            if ((int) @filemtime($resting) > time() - self::REST) continue;

            try {
                $connection = self::$open[$key] ??= self::open($dsn, $user, $pass, $entry['options'] ?? []);
                if (isset($entry['max-lag'])) {
                    $lag = self::lag($connection);
                    if ($lag === null) throw new \RuntimeException('replication is not running, or this user may not ask');
                    if ($lag > $entry['max-lag']) throw new \RuntimeException("$lag seconds behind");
                }

                self::$chosen[$primary] = [$key, time() + self::REST];
                return $connection;
            } catch (\Throwable $e) {
                unset(self::$open[$key]);
                if (!is_dir($dir)) @mkdir($dir, 0777, true);
                @touch($resting);
                Log::warning('Database replica passed over, reading from the next one or the primary', ['dsn' => $dsn, 'reason' => $e->getMessage()]);
            }
        }

        self::$chosen[$primary] = [null, time() + self::REST];
        return null;
    }

    /**
     * Every replica of a connection as it is now, for `php terminal inspect ready`.
     *
     * @return array dsn => seconds behind, null when it would not say, or what went wrong
     */
    public static function check(array $entry): array
    {
        $found = [];
        foreach (self::listed($entry) as [$dsn, $user, $pass]) try {
            $found[$dsn] = self::lag(self::open($dsn, $user, $pass, $entry['options'] ?? []));
        } catch (\Throwable $e) {
            $found[$dsn] = mb_check_encoding($e->getMessage(), 'UTF-8') ? $e->getMessage() : 'no connection';
        }
        return $found;
    }

    /**
     * `read` written out: [dsn, user, password] each. Without a user of its own a
     * replica takes the primary's.
     */
    private static function listed(array $entry): array
    {
        $listed = [];
        foreach ((array) ($entry['read'] ?? []) as $replica) {
            $replica  = (array) $replica;
            $listed[] = [self::dsn($entry[0], (string) $replica[0]), $replica[1] ?? $entry[1], isset($replica[1]) ? ($replica[2] ?? null) : ($entry[2] ?? null)];
        }
        return $listed;
    }

    /**
     * A handle that stopped answering: the next connect() opens another.
     */
    public static function forget(\PDO $connection): void
    {
        foreach (self::$open as $key => $open) if ($open === $connection) {
            unset(self::$open[$key]);
            self::$chosen = array_filter(self::$chosen, fn($chosen) => $chosen[0] !== $key);
        }
    }

    /**
     * The primary's dsn with the replica's address in it. Only the address: the
     * database, the charset and the rest stay, so a tenant's replica is the tenant's.
     *
     * @param string $primary
     * @param string $address `host`, `host:port` or a whole dsn.
     * @return string
     */
    public static function dsn(string $primary, string $address): string
    {
        if (preg_match('/^(mysql|pgsql|sqlsrv):/', $address)) return $address;

        [$driver, $rest] = explode(':', $primary, 2);
        if ($driver === 'sqlsrv') return "$driver:" . preg_replace('/Server\s*=[^;]*/i', 'Server=' . strtr($address, ':', ','), $rest);

        # More than one colon and no brackets is a bare IPv6 address.
        $port = null;
        if (preg_match('/^(\[.+\]|[^:]+):(\d+)$/', $address, $match)) [, $address, $port] = $match;

        $parts = array_filter(preg_split($driver === 'pgsql' ? '/[;\s]+/' : '/;/', $rest), fn($part) => trim($part) !== '' && !preg_match('/^\s*(host|hostaddr|unix_socket' . ($port ? '|port' : '') . ')\s*=/i', $part));
        return "$driver:host=$address;" . ($port ? "port=$port;" : '') . implode(';', $parts);
    }

    private static function open(string $dsn, ?string $user, ?string $pass, array $given): \PDO
    {
        # A replica that is gone must not hold the page: the primary is there.
        $options = [\PDO::ATTR_TIMEOUT => 2, \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
        foreach ($given as $option) $options[$option[0]] = $option[1];
        $options[\PDO::ATTR_ERRMODE] = \PDO::ERRMODE_EXCEPTION; # falling back needs to be told

        return new \PDO($dsn, $user, $pass, $options);
    }

    /**
     * How many seconds behind the primary, as the server itself says.
     *
     * @return float|null Null: replication is stopped, or it would not say.
     */
    public static function lag(\PDO $connection): ?float
    {
        if ($connection->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            # An idle primary sends nothing, so the last transaction's age only counts
            # while there is something received and not applied yet. Without a receiver
            # nothing arrives, and "all applied" would be true for ever.
            $lag = $connection->query("SELECT CASE
                WHEN NOT pg_is_in_recovery() OR NOT EXISTS (SELECT 1 FROM pg_stat_wal_receiver) THEN NULL
                WHEN pg_last_wal_receive_lsn() = pg_last_wal_replay_lsn() THEN 0
                ELSE EXTRACT(EPOCH FROM now() - pg_last_xact_replay_timestamp()) END")->fetchColumn();
            return $lag === null || $lag === false ? null : (float) $lag;
        }

        # The words changed in MySQL 8.0.22; MariaDB and older servers know the first.
        foreach (['SHOW REPLICA STATUS', 'SHOW SLAVE STATUS'] as $sql) try {
            $rows = $connection->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
            break;
        } catch (\PDOException) {
            $rows = [];
        }

        $worst = null;
        foreach ($rows as $row) { # one per source
            $lag = $row['Seconds_Behind_Source'] ?? $row['Seconds_Behind_Master'] ?? null;
            if ($lag === null) return null;
            $worst = max((float) $lag, $worst ?? 0.0);
        }
        return $worst;
    }
}
