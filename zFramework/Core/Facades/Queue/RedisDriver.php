<?php

namespace zFramework\Core\Facades\Queue;

use zFramework\Core\Facades\Queue;
use zFramework\Core\Facades\Redis;

/**
 * Jobs in Redis. Per queue: a list of the ones that can run, a sorted set of the
 * delayed ones by when they are due, and one of the taken ones by when their
 * reservation ends. Failed jobs of every queue share a hash.
 *
 * A job is in exactly one of them: every move is a script, so a process dying
 * between two commands cannot leave it in neither.
 */
class RedisDriver
{
    private const PUSH = "if ARGV[3] ~= '' and not redis.call('set', KEYS[3], ARGV[3], 'NX') then return 0 end
        if ARGV[2] == '0' then redis.call('lpush', KEYS[1], ARGV[1]) else redis.call('zadd', KEYS[2], ARGV[2], ARGV[1]) end
        return 1";

    private const TAKE = "local raw = redis.call('rpop', KEYS[1])
        if not raw then return false end
        if redis.call('zadd', KEYS[2], ARGV[1], raw) == 0 then
            redis.call('lpush', KEYS[1], raw)
            return false
        end
        return raw";

    private const DUE = "local due = redis.call('zrangebyscore', KEYS[1], '-inf', ARGV[1], 'LIMIT', 0, 100)
        for _, raw in ipairs(due) do
            redis.call('zrem', KEYS[1], raw)
            redis.call('lpush', KEYS[2], raw)
        end
        return #due";

    # Out of the taken ones and into: the list, the delayed set, the failed hash.
    # Nothing moves when it is no longer there - its reservation ended and another
    # worker has it.
    private const TO_LIST    = "if redis.call('zrem', KEYS[1], ARGV[1]) == 0 then return 0 end redis.call('lpush', KEYS[2], ARGV[2]) return 1";
    private const TO_DELAYED = "if redis.call('zrem', KEYS[1], ARGV[1]) == 0 then return 0 end redis.call('zadd', KEYS[2], ARGV[3], ARGV[2]) return 1";
    private const TO_FAILED  = "if redis.call('zrem', KEYS[1], ARGV[1]) == 0 then return 0 end redis.call('hset', KEYS[2], ARGV[3], ARGV[2]) return 1";
    private const FROM_FAILED = "if redis.call('hdel', KEYS[1], ARGV[1]) == 0 then return 0 end redis.call('lpush', KEYS[2], ARGV[2]) return 1";

    private function key(string $queue, string $part = ''): string
    {
        return Redis::key("queue:$queue" . ($part ? ":$part" : ''));
    }

    private function script(\Redis $redis, string $script, array $keys, array $arguments): mixed
    {
        return $redis->eval($script, [...$keys, ...$arguments], count($keys));
    }

    /**
     * Run against the connection. One that dropped is opened again and the work
     * repeated once: to a worker, no answer would look like an empty queue. Everything
     * here can be repeated but a push, whose job would be there twice.
     */
    private function on(\Closure $work, mixed $otherwise, bool $repeat = true): mixed
    {
        if (!$redis = Redis::connection('queue')) return $otherwise;

        try {
            return $work($redis);
        } catch (\RedisException) {
            Redis::drop('queue');
            return $repeat ? $this->on($work, $otherwise, false) : $otherwise;
        }
    }

    /**
     * @return bool|null False when the key is taken, null when redis did not answer.
     */
    public function push(array $entry, int $delay): ?bool
    {
        $pushed = $this->on(fn($redis) => $this->script(
            $redis,
            self::PUSH,
            [$this->key($entry['queue']), $this->key($entry['queue'], 'delayed'), $this->claim($entry)],
            [serialize($entry), $delay ? time() + $delay : 0, $entry['keyed'] ? $entry['id'] : '']
        ), null, repeat: false);

        return is_int($pushed) ? (bool) $pushed : null;
    }

    /**
     * Where a job's key is held, and the results of its steps.
     */
    private function claim(array $entry): string
    {
        return Redis::key('queue-key:' . ($entry['key'] ?? $entry['id']));
    }

    private function stepsKey(array $entry): string
    {
        return Redis::key('queue-steps:' . $entry['id']);
    }

    public function pop(string $queue, int $timeout): ?array
    {
        return $this->on(function ($redis) use ($queue, $timeout) {
            $list    = $this->key($queue);
            $delayed = $this->key($queue, 'delayed');
            $taken   = $this->key($queue, 'reserved');
            $until   = microtime(true) + $timeout;

            while (true) {
                $this->script($redis, self::DUE, [$delayed, $list], [time()]);
                $this->reclaim($redis, $list, $taken);

                if ($raw = $this->script($redis, self::TAKE, [$list, $taken], [time() + 86400])) {
                    $entry = unserialize($raw);
                    $redis->zAdd($taken, ['XX'], time() + Queue::reservation($entry['job']), $raw);
                    return ['reserved' => $raw] + $entry + ['id' => bin2hex(random_bytes(8)), 'queue' => $queue];
                }

                if ($timeout && microtime(true) >= $until) return null;

                # Waits without taking: whatever arrives goes back on the same list,
                # and the script above takes it. A second at most, so a delayed job
                # is not kept waiting for a new one to arrive.
                $redis->brpoplpush($list, $list, 1);
            }
        }, null);
    }

    /**
     * Jobs whose worker never came back. The attempt it died in counts, or a job
     * that kills its worker would do so forever.
     */
    private function reclaim(\Redis $redis, string $list, string $taken): void
    {
        foreach ($redis->zRangeByScore($taken, '-inf', (string) time(), ['limit' => [0, 100]]) ?: [] as $raw) {
            $entry = unserialize($raw);
            $entry['attempts']    = ($entry['attempts'] ?? 0) + 1;
            $entry['interrupted'] = true;
            $this->script($redis, self::TO_LIST, [$taken, $list], [$raw, serialize($entry)]);
        }
    }

    public function done(array $entry): void
    {
        $this->on(function ($redis) use ($entry) {
            if (!$redis->zRem($this->key($entry['queue'], 'reserved'), $entry['reserved'])) return;
            $redis->del($this->stepsKey($entry));
            if (!empty($entry['keyed'])) $redis->expire($this->claim($entry), max(1, (int) Queue::setting($entry['job'], 'remember')));
        }, null);
    }

    /**
     * Results of the steps Queue::once() finished in this job.
     */
    public function steps(array $entry): array
    {
        $steps = $this->on(fn($redis) => [$redis->zScore($this->key($entry['queue'], 'reserved'), $entry['reserved']), $redis->get($this->stepsKey($entry))], null);
        if (!$steps) throw new \RuntimeException('Queue: redis did not answer, so what this job already did is unknown.');
        if ($steps[0] === false) throw new \RuntimeException('Queue: this job\'s reservation ended, another worker may have it.');

        return $steps[1] ? unserialize($steps[1]) : [];
    }

    /**
     * Kept a month past the last step, for a failed job someone puts back.
     */
    public function remember(array $entry, array $steps): void
    {
        if (!$this->on(fn($redis) => $redis->setex($this->stepsKey($entry), 2592000, serialize($steps)), false))
            throw new \RuntimeException('Queue: redis did not answer, so a finished step could not be remembered.');
    }

    public function release(array $entry, int $delay): void
    {
        $raw = $entry['reserved'];
        unset($entry['reserved']);

        $this->on(fn($redis) => $this->script($redis, self::TO_DELAYED, [$this->key($entry['queue'], 'reserved'), $this->key($entry['queue'], 'delayed')], [$raw, serialize($entry), time() + $delay]), null);
    }

    public function fail(array $entry, string $error): void
    {
        $raw = $entry['reserved'];
        unset($entry['reserved']);
        $entry += ['error' => $error, 'failed_at' => date('Y-m-d H:i:s')];

        $this->on(fn($redis) => $this->script($redis, self::TO_FAILED, [$this->key($entry['queue'], 'reserved'), Redis::key('queue-failed')], [$raw, serialize($entry), $entry['id']]), null);
    }

    public function size(string $queue): int
    {
        return (int) $this->on(fn($redis) => $redis->lLen($this->key($queue)) + $redis->zCard($this->key($queue, 'delayed')), 0);
    }

    public function failed(): array
    {
        $entries = array_map('unserialize', array_values($this->on(fn($redis) => $redis->hGetAll(Redis::key('queue-failed')), []) ?: []));
        usort($entries, fn($a, $b) => $a['failed_at'] <=> $b['failed_at']);
        return $entries;
    }

    public function retryFailed(?string $id): int
    {
        $moved = 0;

        foreach ($this->failed() as $entry) {
            if ($id !== null && $entry['id'] !== $id) continue;
            unset($entry['error'], $entry['failed_at']);
            $entry['attempts'] = 0;
            $moved += (int) $this->on(fn($redis) => $this->script($redis, self::FROM_FAILED, [Redis::key('queue-failed'), $this->key($entry['queue'])], [$entry['id'], serialize($entry)]), 0);
        }

        return $moved;
    }

    public function forget(?string $id): int
    {
        $gone = 0;

        foreach ($this->failed() as $entry) {
            if ($id !== null && $entry['id'] !== $id) continue;
            $gone += (int) $this->on(function ($redis) use ($entry) {
                $redis->del($this->stepsKey($entry));
                if (!empty($entry['keyed'])) $redis->del($this->claim($entry));
                return $redis->hDel(Redis::key('queue-failed'), $entry['id']);
            }, 0);
        }

        return $gone;
    }
}
