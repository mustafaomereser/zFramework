<?php

namespace zFramework\Core\Helpers;

use zFramework\Core\Facades\Config;

class _Array
{
    /**
     * Paginate for array.
     * @param array $data
     * @param int $per_page
     * @return array
     */
    public static function paginate(array $data, int $per_page = 20, string $page_id = 'page')
    {
        $uniqueID     = uniqid();
        $items_count  = count($data);
        $page_count   = ceil($items_count / $per_page);
        $current_page = request($page_id) ?? 1;
        $last_page    = false;

        if ($current_page <= 0) $current_page = 1;
        elseif ($current_page > $page_count) $current_page = $page_count;
        if ($current_page == $page_count) $last_page = true;

        $stop        = ($per_page * $current_page);
        $start       = $stop - $per_page;
        $items       = array_slice($data, $start, $per_page, true);
        $actual_stop = (!$last_page ? $stop : $start + count($items));

        parse_str(@$_SERVER['QUERY_STRING'], $queryString);
        $queryString[$page_id] = "change_page_$uniqueID";
        $url = "?" . http_build_query($queryString);

        return [
            'items'        => $items,
            'is_last_page' => $last_page,
            'current_page' => $current_page,
            'per_page'     => $per_page,
            'page_count'   => $page_count,

            'start'        => $start,
            'stop'         => $stop,
            'actual_stop'  => $actual_stop,

            'shown'        => "$actual_stop of $items_count",

            'links'        => function (?string $view = null) use ($page_count, $current_page, $url, $uniqueID) {
                if (!$view) $view = Config::framework('pagination.default-view') ?? config('app.pagination.default-view');

                $pages = self::pages((int) $page_count, (int) $current_page, $url, "change_page_$uniqueID", $view);

                return view($view, compact('pages', 'page_count', 'current_page', 'url', 'uniqueID'));
            }
        ];
    }

    /**
     * Up to this many pages the strip shows them all.
     */
    private const PAGES_ALL = 15;

    /**
     * What a pagination view gets as $pages, for every paginate() there is.
     *
     * A long strip is cut to nine entries - 1 ... 48 49 [50] 51 52 ... 414 - since
     * a million rows wrote 7 MB of links. Nine wherever the current page is, so the
     * strip does not jump about, and a gap never stands for a single page.
     *
     * Only for the shipped view, and only while it draws gaps: any other view was
     * written against the whole list and may be picking its own pages out of it.
     *
     * @param int    $count   How many pages there are.
     * @param int    $current
     * @param string $url     With $mark where the page number goes.
     * @param string $mark
     * @param string $view    The view that will draw them.
     * @return array Pages keyed by their number, gaps by the first page they hide.
     */
    public static function pages(int $count, int $current, string $url, string $mark, string $view): array
    {
        $page = fn(int $x) => ['type' => 'page', 'page' => $x, 'current' => $x === $current, 'url' => str_replace($mark, (string) $x, $url)];
        $from = 1;
        $to   = $count;

        if ($count > self::PAGES_ALL && self::drawsGaps($view)) {
            if ($current <= 5) $to = 7;
            elseif ($current >= $count - 4) $from = $count - 6;
            else [$from, $to] = [$current - 2, $current + 2];
        }

        $pages = [];
        if ($from > 1) $pages = [1 => $page(1), 2 => ['type' => 'dot']];
        for ($x = $from; $x <= $to; $x++) $pages[$x] = $page($x);
        if ($to < $count) $pages += [$to + 1 => ['type' => 'dot'], $count => $page($count)];

        return $pages;
    }

    /**
     * Whether a view is the shipped one and still handles a 'dot' entry - the file
     * belongs to the application, which may have rewritten it.
     */
    private static function drawsGaps(string $view): bool
    {
        if ($view !== 'layouts.pagination.default') return false;

        return str_contains((string) @file_get_contents(BASE_PATH . '/resource/views/layouts/pagination/default.php'), "'dot'");
    }

    /**
     * Array Compare. 
     * desctiption: Array keys must ineteger
     * @param array $array1
     * @param array $array2
     * @param \Closure $callback
     * @return array
     */
    public static function compare(array $array1, array $array2, \Closure $callback): array
    {
        $output = [];
        foreach ($array1 as $key => $value) if ($callback($value, $array2[$key])) $output[$key] = $value;
        return $output;
    }
}
