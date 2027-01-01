<?php

namespace modules\Examples;

use zFramework\Core\Facades\Config;

/**
 * What happened to one order and when, for /demo/order. A file and not the session: the
 * last lines are written after the response, or by another process.
 */
class Trace
{
    public static function directory(): string
    {
        return FRAMEWORK_PATH . '/storage/demo';
    }

    public static function start(): string
    {
        if (!is_dir(self::directory())) @mkdir(self::directory(), 0755, true);
        foreach (glob(self::directory() . '/*.jsonl') ?: [] as $file) if (filemtime($file) < time() - 600) @unlink($file);

        return bin2hex(random_bytes(8));
    }

    /**
     * @param string $trace   From start().
     * @param string $kind    route | query | log | queue | answer | defer | job
     * @param string $text    English, said in the reader's language when it is read.
     * @param float  $started microtime(true) from before the work.
     */
    public static function add(string $trace, string $kind, string $text, float $started, array $put = []): void
    {
        $line = ['kind' => $kind, 'text' => $text, 'put' => $put, 'at' => $started, 'ms' => round((microtime(true) - $started) * 1000, 2)];
        @file_put_contents(self::directory() . "/$trace.jsonl", json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    }

    public static function read(string $trace): array
    {
        if (!preg_match('/^[a-f0-9]{16}\z/', $trace)) return [];
        return array_map(fn($line) => json_decode($line, true), @file(self::directory() . "/$trace.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }

    /**
     * Today's log lines written under this request id.
     */
    public static function logged(string $request): array
    {
        if (!(Config::framework('log.enabled') ?? true)) return [];

        $file = @fopen(FRAMEWORK_PATH . '/storage/logs/' . date('Y-m-d') . '.log', 'r');
        if (!$file) return [];
        fseek($file, max(0, (fstat($file)['size'] ?? 0) - 65536)); # the newest are at the end
        $lines = array_filter(explode("\n", (string) stream_get_contents($file)), fn($line) => str_ends_with(rtrim($line), "request=$request"));
        fclose($file);

        return array_values(array_map('rtrim', $lines));
    }
}
