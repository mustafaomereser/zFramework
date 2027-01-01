<?php

namespace zFramework\Core;

use zFramework\Core\Facades\Config;

class Crypter
{
    static $key;
    static $salt;

    /**
     * Set key and salt.
     */
    public static function init()
    {
        if (!$crypt = @Config::get('crypt')) throw new \Exception('This installation has no encryption key yet. Create it: php terminal security key', 1000);
        self::$key  = $crypt['key'] ?? null;
        self::$salt = $crypt['salt'] ?? null;
    }

    /**
     * Encode a string
     * @param string $xml
     * @return string
     */
    public static function encode(string $xml): string
    {
        # The leading \ is not decoration: from inside a namespace it is what lets PHP
        # run these without a lookup, and this is per byte of every cookie.
        $keys = self::$key;
        $size = \strlen($keys);
        $length = \strlen($xml);
        $encrypted = '';
        for ($i = 0; $i < $length; $i++) $encrypted .= \chr(\ord($xml[$i]) + \ord($keys[($i + 1) % $size]));
        return base64_encode($encrypted) . self::$salt;
    }

    /**
     * Decode what are you encoded.
     * @param string $xml
     * @return string
     */
    public static function decode(string $xml): string
    {
        $xml = base64_decode(str_replace([self::$salt], '', $xml));
        $keys = self::$key;
        $size = \strlen($keys);
        $length = \strlen($xml);
        $decrypted = '';
        for ($i = 0; $i < $length; $i++) $decrypted .= \chr(\ord($xml[$i]) - \ord($keys[($i + 1) % $size]));
        return $decrypted;
    }

    /**
     * Encode a array in strings. 
     * Except parameter continues except's index
     * @param array $array
     * @param array $except 
     * @return array
     */
    public static function encodeArray(array $array = [], array $except = []): array
    {
        foreach ($array as $key => $val) if (!strstr($val, self::$salt) && !in_array($key, $except)) $array[$key] = self::encode($val);
        return $array;
    }

    /**
     * Decode all of in array strings
     * @param array $array
     * @return array
     */
    public static function decodeArray(array $array = []): array
    {
        foreach ($array as $key => $val) if (strstr($val, self::$salt)) $array[$key] = self::decode($val);
        return $array;
    }
}