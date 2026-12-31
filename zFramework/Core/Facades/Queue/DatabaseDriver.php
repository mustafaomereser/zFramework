<?php

namespace zFramework\Core\Facades\Queue;

use zFramework\Core\Facades\Config;
use zFramework\Core\Facades\DB;
use zFramework\Core\Facades\Queue;

/**
 * Jobs in a table (framework.queue.table), on MySQL, MariaDB or PostgreSQL.
 *
 * `available_at` is the whole mechanism: when a job may be taken. A push sets it to
 * now or later, a worker taking the job moves it to where the reservation ends,
 * so a job whose worker died becomes due again without anything looking for it.
 *
 * Taken by comparing, not locking: the UPDATE names the values the SELECT saw and
 * only one worker's still matches. SKIP LOCKED would need MySQL 8 or MariaDB 10.6.
 *
 * `reserved_by` still set on a job that is due means its worker never settled it.
 * A keyed job that is done stays, emptied, until its key may be used again; that
 * moment is its `available_at` too.
 */
class DatabaseDriver
{
    /**
     * Seconds between looks at an empty table.
     */
    private const POLL = 1;

    /**
     * In `reserved_by` of a job that was cut short and handed back.
     */
    private const INTERRUPTED = 'interrupted';

    private DB $db;
    private string $table;

    public function __construct()
    {
        $this->table = Config::framework('queue.table') ?: 'queue_jobs';
        $this->db    = new DB(Config::framework('queue.db') ?: null);
        $this->db->ignoreAnalyze = true;
    }

    private function query(string $sql, array $data = []): \PDOStatement
    {
        try {
            return $this->db->prepare($sql, $data);
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42P01'], true)) throw $e;
            throw new \RuntimeException("Queue: there is no `{$this->table}` table. Run `php terminal queue table`, then `php terminal db migrate`.", 0, $e);
        }
    }

    public function push(array $entry, int $delay): bool
    {
        if ($entry['keyed']) $this->query("DELETE FROM {$this->table} WHERE job_key = ? AND done_at IS NOT NULL AND available_at <= ?", [$entry['key'], time()]);

        # Not an error to catch: on PostgreSQL that would end the caller's transaction.
        $taken = $this->db->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql' ? 'ON CONFLICT (job_key) DO NOTHING' : 'ON DUPLICATE KEY UPDATE id = id';

        # base64: serialize() writes NUL bytes for private properties, and a
        # PostgreSQL text column refuses them.
        return (bool) $this->query("INSERT INTO {$this->table} (queue, job_key, job, body, attempts, available_at, created_at) VALUES (?, ?, ?, ?, 0, ?, ?) $taken", [
            $entry['queue'], $entry['keyed'] ? $entry['key'] : null, substr(Queue::name($entry['job']), 0, 255), base64_encode(serialize($entry)), time() + $delay, $entry['pushed_at'],
        ])->rowCount();
    }

    public function pop(string $queue, int $timeout): ?array
    {
        $until = microtime(true) + $timeout;

        while (true) {
            if ($entry = $this->take($queue)) return $entry;
            if ($timeout && microtime(true) >= $until) return null;

            # A signal ends the sleep early; the worker wants to hear about it.
            if (sleep(self::POLL)) return null;
        }
    }

    private function take(string $queue): ?array
    {
        $now  = time();
        $rows = $this->query("SELECT id, job, attempts, available_at, reserved_by FROM {$this->table} WHERE queue = ? AND available_at <= ? AND failed_at IS NULL AND done_at IS NULL ORDER BY available_at, id LIMIT 10", [$queue, $now])->fetchAll(\PDO::FETCH_ASSOC);

        if (!$rows) $this->query("DELETE FROM {$this->table} WHERE queue = ? AND available_at <= ? AND done_at IS NOT NULL", [$queue, $now]);

        foreach ($rows as $row) {
            $token = bin2hex(random_bytes(8));
            $taken = $this->query("UPDATE {$this->table} SET reserved_by = ?, attempts = attempts + 1, available_at = ? WHERE id = ? AND attempts = ? AND available_at = ? AND failed_at IS NULL", [
                $token, $now + Queue::reservation($row['job']), $row['id'], $row['attempts'], $row['available_at'],
            ])->rowCount();
            if (!$taken) continue;

            $body = $this->query("SELECT body FROM {$this->table} WHERE id = ?", [$row['id']])->fetchColumn();
            return ['id' => (string) $row['id'], 'attempts' => (int) $row['attempts'], 'queue' => $queue, 'reserved' => $token, 'interrupted' => $row['reserved_by'] !== null] + unserialize(base64_decode((string) $body));
        }

        return null;
    }

    public function done(array $entry): void
    {
        if (empty($entry['keyed'])) {
            $this->query("DELETE FROM {$this->table} WHERE id = ? AND reserved_by = ?", [$entry['id'], $entry['reserved']]);
            return;
        }

        $this->query("UPDATE {$this->table} SET reserved_by = NULL, done_at = ?, available_at = ?, body = '', steps = NULL WHERE id = ? AND reserved_by = ?", [date('Y-m-d H:i:s'), time() + (int) Queue::setting($entry['job'], 'remember'), $entry['id'], $entry['reserved']]);
    }

    /**
     * Results of the steps Queue::once() finished in this job.
     */
    public function steps(array $entry): array
    {
        $steps = $this->query("SELECT steps FROM {$this->table} WHERE id = ? AND reserved_by = ?", [$entry['id'], $entry['reserved']])->fetchColumn();
        if ($steps === false) throw new \RuntimeException('Queue: this job\'s reservation ended, another worker may have it.');

        return $steps ? unserialize(base64_decode($steps)) : [];
    }

    public function remember(array $entry, array $steps): void
    {
        $this->query("UPDATE {$this->table} SET steps = ? WHERE id = ? AND reserved_by = ?", [base64_encode(serialize($steps)), $entry['id'], $entry['reserved']]);
    }

    public function release(array $entry, int $delay): void
    {
        $this->query("UPDATE {$this->table} SET reserved_by = ?, available_at = ? WHERE id = ? AND reserved_by = ?", [empty($entry['interrupted']) ? null : self::INTERRUPTED, time() + $delay, $entry['id'], $entry['reserved']]);
    }

    public function fail(array $entry, string $error): void
    {
        # A message can carry bytes the column would refuse, and the job must not
        # be lost over its own error text.
        $error = str_replace("\0", '', mb_scrub(mb_strcut($error, 0, 4000)));
        $this->query("UPDATE {$this->table} SET reserved_by = ?, attempts = ?, failed_at = ?, error = ? WHERE id = ? AND reserved_by = ?", [empty($entry['interrupted']) ? null : self::INTERRUPTED, $entry['attempts'], date('Y-m-d H:i:s'), $error, $entry['id'], $entry['reserved']]);
    }

    public function size(string $queue): int
    {
        return (int) $this->query("SELECT COUNT(*) FROM {$this->table} WHERE queue = ? AND failed_at IS NULL AND done_at IS NULL AND (reserved_by IS NULL OR reserved_by = ? OR available_at <= ?)", [$queue, self::INTERRUPTED, time()])->fetchColumn();
    }

    public function failed(): array
    {
        return array_map(
            fn($row) => ['id' => (string) $row['id'], 'attempts' => (int) $row['attempts'], 'error' => $row['error'], 'failed_at' => $row['failed_at']] + unserialize(base64_decode($row['body'])),
            $this->query("SELECT id, body, attempts, error, failed_at FROM {$this->table} WHERE failed_at IS NOT NULL ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    public function retryFailed(?string $id): int
    {
        return $this->query("UPDATE {$this->table} SET failed_at = NULL, error = NULL, attempts = 0, available_at = ? WHERE failed_at IS NOT NULL" . ($id === null ? '' : ' AND id = ?'), $id === null ? [time()] : [time(), (int) $id])->rowCount();
    }

    public function forget(?string $id): int
    {
        return $this->query("DELETE FROM {$this->table} WHERE failed_at IS NOT NULL" . ($id === null ? '' : ' AND id = ?'), $id === null ? [] : [(int) $id])->rowCount();
    }
}
