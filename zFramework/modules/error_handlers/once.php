<?php

/**
 * The same error again is the same report, counted.
 *
 * A page that fails for everyone wrote a page of its own per request: two thousand
 * reports and 160 MB in four seconds, and a full disk takes the sessions, and with
 * them the pages that were fine, down too.
 */

/**
 * Write a report the first time, count it every time after.
 *
 * What is known about a place is one small file under error_logs/.seen, locked while
 * it is read and written: a page failing under load asks from every process at once,
 * and only one of them gets to write the report.
 *
 * @param string   $place   Where it came from: the same line reached the same way.
 * @param string   $message What it said. Another message is another report, up to
 *                          $limit of them for one place - a value from the visitor in
 *                          the message would make every request a new one. After that
 *                          the newest is counted.
 * @param \Closure $write   Writes the report and returns its path.
 * @param int      $limit
 * @return string The report's path.
 */
function errorReportOnce(string $place, string $message, \Closure $write, int $limit = 100): string
{
    $seen = ERROR_LOG_DIR . '/.seen';
    if (!is_dir($seen)) @mkdir($seen, 0777, true);

    # Nowhere to remember it: a report too many is better than none.
    if (!$memory = @fopen("$seen/" . md5($place), 'c+')) return $write();
    flock($memory, LOCK_EX);

    # Swept or deleted by hand: the next one is a first one again.
    $known = json_decode((string) stream_get_contents($memory), true) ?: [];
    $known = array_filter($known, fn($report) => is_file(ERROR_LOG_DIR . '/' . $report[0]));

    $key = md5($message);
    if (!isset($known[$key]) && count($known) >= $limit) $key = array_key_last($known);

    if (isset($known[$key])) {
        $path = ERROR_LOG_DIR . '/' . $known[$key][0];
        errorReportMark($path, ++$known[$key][1]);
    } else {
        $path = $write();
        $known[$key] = [basename($path), 1];
    }

    rewind($memory);
    ftruncate($memory, 0);
    fwrite($memory, json_encode($known));
    fclose($memory);

    return $path;
}

/**
 * The line a report keeps its count on. Always as long, so it is written over in
 * place: the page around it stays as it is.
 */
function errorReportCounter(int $count): string
{
    return sprintf('<!--zfn:%010d %s-->', $count, date('Y-m-d H:i:s'));
}

/**
 * Write the count into a report: its second line.
 */
function errorReportMark(string $path, int $count): void
{
    if (!$report = @fopen($path, 'r+')) return;

    fgets($report);
    $at = ftell($report);
    if (str_starts_with((string) fgets($report), '<!--zfn:')) {
        fseek($report, $at);
        fwrite($report, errorReportCounter($count));
    }
    fclose($report);
}

/**
 * How often a report happened, and when last.
 *
 * @return array{0: int, 1: ?string}
 */
function errorReportCount(string $path): array
{
    if (!$report = @fopen($path, 'r')) return [1, null];
    fgets($report);
    $line = (string) fgets($report);
    fclose($report);

    return preg_match('/^<!--zfn:(\d+) ([\d: -]+)-->/', $line, $m) ? [(int) $m[1], $m[2]] : [1, null];
}
