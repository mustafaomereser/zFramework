<?php

namespace zFramework\Kernel\Helpers;

use zFramework\Kernel\Terminal;

class Ask
{
    /**
     * Is there somebody to ask? A terminal, or answers handed over in a file.
     *
     * Not a pipe: a deploy over ssh or a CI step leaves one open with nothing in it,
     * and the question would wait there for good.
     */
    public static function possible(): bool
    {
        if (PHP_SAPI !== 'cli' || in_array('--web', Terminal::$parameters) || !function_exists('readline') || !defined('STDIN')) return false;

        return stream_isatty(STDIN) || ((@fstat(STDIN)['mode'] ?? 0) & 0170000) === 0100000;
    }

    public static function do(string $question, object $callback)
    {
        Terminal::text("$question (Y, N)");
        $answer = readline(">");
        if (strtoupper($answer) != 'Y') return Terminal::text('[color=blue]Ask declined.[/color]');
        return $callback();
    }
}
