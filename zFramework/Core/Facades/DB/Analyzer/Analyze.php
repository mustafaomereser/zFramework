<?php

namespace zFramework\Core\Facades\DB\Analyzer;

use zFramework\Core\Facades\Session;
use zFramework\Core\Helpers\Http;

class Analyze
{
    static $process_id;

    /**
     * This request alone. $process_id is shared by a page and its AJAX calls.
     */
    private static ?string $request_id = null;

    /**
     * Only ever holds the request currently being analysed.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$process_id = self::$request_id = null;
    }

    public static function init()
    {
        $id = (PHP_SAPI === 'cli' || !Http::isAjax()) ? uniqid('analyze-') : (Session::get('analyze-id') ?? uniqid('analyze-'));
        if (PHP_SAPI != 'cli') Session::set('analyze-id', $id);
        self::$process_id = $id;
    }

    /**
     * This request's id. init() runs when the class loads, which in a worker is once
     * for the life of the process, while the flush above comes after every request.
     *
     * @return string
     */
    public static function id(): string
    {
        if (self::$process_id === null) self::init();
        return self::$process_id;
    }

    /**
     * An id no other request has, not even an AJAX call of the same page.
     *
     * @return string
     */
    public static function request(): string
    {
        return self::$request_id ??= uniqid('request-', true);
    }
}
