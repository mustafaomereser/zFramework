<?php

namespace modules\Examples;

use zFramework\Core\Facades\Lang;

/**
 * The pages are written in English; lang/<locale>.php holds what each text is in another
 * language, by the English one. In here and not in resource/lang, so that deleting the
 * module takes the texts along. A text that is not there stays English.
 */
class Text
{
    public static function get(string $text, array $put = []): string
    {
        $file = __DIR__ . '/lang/' . basename((string) Lang::currentLocale()) . '.php';
        $list = is_file($file) ? include($file) : [];
        $text = $list[$text] ?? $text;

        foreach ($put as $key => $value) $text = str_replace('{' . $key . '}', (string) $value, $text);
        return $text;
    }

    /**
     * For inside a <script>, quotes included.
     */
    public static function js(string $text): string
    {
        return json_encode(self::get($text), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    /**
     * What every page of the module gets.
     */
    public static function view(): array
    {
        return ['t' => self::get(...), 'js' => self::js(...)];
    }
}
