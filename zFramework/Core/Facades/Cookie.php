<?php

namespace zFramework\Core\Facades;

use zFramework\Core\Crypter;

class Cookie
{
    static $options = [
        'expires'   => 0,     // expire time
        'path'      => '/',   // store path
        'domain'    => '',    // store domain
        'security'  => null,  // Secure flag: null = on when the request is https, true/false to force
        'http_only' => true,  // not readable from javascript - the framework's cookies carry the login
        'samesite'  => 'Lax', // Lax: blocks cross-site POST, allows same-site subdomains
    ];

    /**
     * Stored names already worked out, by the name they were asked for.
     */
    private static array $names = [];

    /**
     * Forget the names between requests: an application may put an id in one, and a
     * worker would collect them for as long as it lives.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$names = [];
    }

    /**
     * Set Defaults.
     */
    public static function init()
    {
        # A lifetime, not a moment. init() runs once per process, so a stored timestamp
        # froze at boot: under a worker still up a day later every cookie went out
        # already expired and nobody could stay logged in.
        self::$options['expires'] = 86400;
        // self::$options['domain']  = host();
    }


    /**
     * Crypt and parse for cookie key.
     *
     * Public because the name a cookie is stored under is not the name it was set
     * with, and Page::eligible() has to look for the stored one - it reads $_COOKIE
     * directly rather than calling get(), which would decrypt a value it never uses.
     *
     * @param string $key
     * @return string
     */
    public static function keyparse($key): string
    {
        return self::$names[$key] ??= str_replace(["=", ",", ";", " ", "\t", "\r", "\n", "\013", "\014", "+", "%"], '', Crypter::encode($key));
    }

    /**
     * The Secure flag: forced by the option, otherwise whatever the request is.
     *
     * The framework's own cookies carry the login, and went out over http and
     * https alike before - and readable from javascript, see http_only.
     *
     * @return bool
     */
    private static function secure(): bool
    {
        return self::$options['security'] ?? (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    }

    /**
     * Set a Cookie
     * @param string $key
     * @param mixed $value
     * @param ?int $expires
     * @return bool
     */
    public static function set(string $key, string $value, ?int $expires = null): bool
    {
        if (is_array($value) || is_object($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE);

        $name    = self::keyparse($key);
        $encoded = Crypter::encode($value);
        $options = [
            'expires'  => ($lifetime = $expires ?: self::$options['expires']) ? time() + $lifetime : 0,
            'path'     => self::$options['path'],
            'domain'   => self::$options['domain'],
            'secure'   => self::secure(),
            'httponly' => self::$options['http_only'],
            'samesite' => self::$options['samesite'],
        ];

        $_COOKIE[$name] = $encoded;

        # setcookie() does nothing under the CLI SAPI, which is what a long-running
        # worker runs as - the cookie would be set in $_COOKIE and never reach the
        # browser. Build the header ourselves there and let the worker attach it.
        if (PHP_SAPI === 'cli') {
            Response::header('Set-Cookie', self::buildHeader($name, $encoded, $options), false);
            return true;
        }

        return setcookie($name, $encoded, $options);
    }

    /**
     * Render a Set-Cookie header value.
     *
     * @param string $name
     * @param string $value
     * @param array  $options
     * @return string
     */
    private static function buildHeader(string $name, string $value, array $options): string
    {
        # The name as setcookie() sends it, unencoded; keyparse() left nothing in it that
        # may not be there. Encoded, a "/" made it a second cookie next to the one the same
        # site had set under FPM, and signing out removed only one of the two.
        #
        # rawurlencode for the value, matching how the worker decodes: urlencode would turn
        # a space into "+", which is indistinguishable from a real "+" in base64.
        $header = $name . '=' . rawurlencode($value);

        if ($options['expires']) $header .= '; Expires=' . gmdate('D, d M Y H:i:s T', $options['expires']) . '; Max-Age=' . max(0, $options['expires'] - time());
        if (strlen($options['path'] ?? ''))   $header .= '; Path=' . $options['path'];
        if (strlen($options['domain'] ?? '')) $header .= '; Domain=' . $options['domain'];
        if ($options['secure'])   $header .= '; Secure';
        if ($options['httponly']) $header .= '; HttpOnly';
        if (strlen($options['samesite'] ?? '')) $header .= '; SameSite=' . $options['samesite'];

        return $header;
    }

    /**
     * Get Cookie from key.
     * @param string $key
     * @return string|bool
     */
    public static function get(string $key)
    {
        if (!$_COOKIE) return null;

        $name = self::keyparse($key);
        return isset($_COOKIE[$name]) ? Crypter::decode($_COOKIE[$name]) : null;
    }

    /**
     * Get Cookie from key.
     * @param string $key
     * @return bool 
     */
    public static function delete(string $key): bool
    {
        $name    = self::keyparse($key);
        $options = [
            'expires'  => -1,
            'path'     => self::$options['path'],
            'domain'   => self::$options['domain'],
            'secure'   => self::secure(),
            'httponly' => self::$options['http_only'],
            'samesite' => self::$options['samesite'],
        ];

        unset($_COOKIE[$name]);

        # Same reason as set(): setcookie() is a no-op under the CLI SAPI, so the
        # expiry would never reach the browser and the cookie would survive - a
        # logout that does not log anyone out.
        if (PHP_SAPI === 'cli') {
            Response::header('Set-Cookie', self::buildHeader($name, '', $options), false);
            return true;
        }

        return setcookie($name, '', $options);
    }
}
