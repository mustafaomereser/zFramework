<?php

namespace zFramework\Core\Facades;

use App\Models\User;
use zFramework\Core\Crypter;

class Auth
{
    /**
     * When you use ::user() method you must fill that and if you again use ::user() get from this parameter.
     */
    static $user     = null;
    static $model;
    /**
     * API mode for api requests. (Cookie not work with apis)
     */
    static $api_mode = false;

    static $database_exists = false;
    /**
     * Column names to match on, when the user model names none.
     */
    private const COLUMNS = ['email' => 'email', 'password' => 'password', 'passwordencode' => 'bcrypt'];

    /**
     * What the model actually named, resolved on first use.
     */
    static private ?array $columns = null;

    /**
     * Where auth state lives while an API request is being served.
     *
     * API mode used to route through Session, and a session is a file on disk. A
     * client that authenticates by header sends no session cookie back, so it never
     * gets the same file twice: one write per request, kept until php's gc happens to
     * sweep it. Nothing was ever read from those files - within the one request
     * token_login() writes what check() reads, and after it nobody can ask again.
     */
    private static array $request = [];

    /**
     * The credentials user() last accepted, exactly as they arrived. A request asks
     * who is signed in several times over - init(), check(), user() - and the same
     * cookies against the same row have the same answer.
     */
    private static ?string $accepted = null;

    /**
     * What the visitor sent to be recognised by, undecoded.
     *
     * @return string
     */
    private static function presented(): string
    {
        [$token, $password] = self::$api_mode
            ? [self::$request['auth-token'] ?? '', self::$request['auth-password'] ?? '']
            : [$_COOKIE[Cookie::keyparse('auth-token')] ?? '', $_COOKIE[Cookie::keyparse('auth-password')] ?? ''];

        return (is_string($token) ? $token : '') . "\n" . (is_string($password) ? $password : '');
    }

    /**
     * Write a value where this request keeps it.
     *
     * @param string   $key
     * @param string   $value
     * @param int|null $expires Cookie lifetime in seconds; meaningless in API mode.
     * @return void
     */
    private static function store(string $key, string $value, ?int $expires = null): void
    {
        if (self::$api_mode) {
            self::$request[$key] = $value;
            return;
        }

        Cookie::set($key, $value, $expires);
    }

    /**
     * Read one back.
     *
     * @param string $key
     * @return mixed
     */
    private static function stored(string $key): mixed
    {
        return self::$api_mode ? (self::$request[$key] ?? null) : Cookie::get($key);
    }

    /**
     * Drop one.
     *
     * @param string $key
     * @return void
     */
    private static function forget(string $key): void
    {
        if (self::$api_mode) unset(self::$request[$key]);
        else Cookie::delete($key);
    }

    /**
     * Drop everything tied to the request being served.
     *
     * The single most dangerous leak in a long-running worker: $user surviving
     * into the next request means one visitor is served as another.
     *
     * $api_mode belongs to the request too, and was missed here at first. The API
     * middleware sets it, store() and stored() read it, and left standing it makes
     * every later request on that worker read its auth state out of $request instead
     * of the cookie - so one /api call was enough to stop "remember me" working for
     * every web visitor the worker served afterwards.
     *
     * $request goes with it: it holds one API client's identity, and it is exactly
     * the thing that must not still be there when the next request arrives.
     *
     * $model, $columns and $database_exists are boot state and stay.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::$user     = null;
        self::$accepted = null;
        self::$api_mode = false;
        self::$request  = [];

        # A query somebody began on it and did not finish would be part of the next
        # visitor's: where() throws on a null, with the conditions before it in place.
        self::$model    = null;
    }

    public static function init()
    {
        # Which connection the user model declares, read from the class rather
        # than an instance: constructing the model opens that connection, and
        # init() runs on every request - paid by every visitor who never asks who
        # they are. Model::__construct() reads $db off the property too, so a
        # model that sets it anywhere later would not work in the first place.
        $database = (new \ReflectionClass(User::class))->getDefaultProperties()['db']
            ?? array_keys($GLOBALS['databases']['connections'] ?? [])[0]
            ?? null;

        self::$database_exists = isset($GLOBALS['databases']['connections'][$database]);

        if (self::$database_exists && !self::check() && $stayIn = self::stored('auth-stay-in')) self::restore((string) $stayIn);
    }

    /**
     * Log back in from the remember-me cookie.
     *
     * The cookie carries a trace of the password hash beside the token, because
     * auth-password - what ends other sessions when the password changes - expires
     * with auth-token after a day. Past that this cookie is the only thing left, and
     * without the trace it would let a device straight back in that the password
     * change was meant to lock out. api_token is not rotated: it authenticates the
     * API, and turning it over here would log out every API client.
     *
     * @param string $stayIn
     * @return bool
     */
    private static function restore(string $stayIn): bool
    {
        [$token, $trace] = array_pad(explode('|', $stayIn, 2), 2, '');
        if ($token === '' || $trace === '') return false;

        $user = self::model()->select('id, ' . self::columns()['password'])->where('api_token', $token)->first();
        if (!@$user['id']) return false;

        if (!hash_equals(self::passwordTrace($user[self::columns()['password']] ?? ''), $trace)) return false;

        return self::login($user);
    }

    /**
     * The auth-token value: the user id, when it stops being valid, and an HMAC
     * over both with the application's crypt key.
     *
     * The cookie expired in the browser after a day, but the server took a copy
     * of it for as long as the password stayed the same - signing out did not
     * end a stolen one. The expiry now travels inside, signed, so a copy is
     * worthless after the same day. Remember-me is unaffected: auth-stay-in signs
     * the visitor back in and a fresh stamp is issued (restore()).
     *
     * @param string   $id
     * @param string   $hash    The password hash - a new password voids every stamp.
     * @param int|null $expires Null: now plus the cookie lifetime.
     * @return string
     */
    private static function stamp(string $id, string $hash, ?int $expires = null): string
    {
        $expires ??= time() + (Cookie::$options['expires'] ?: 86400);
        $key       = (string) Config::get('crypt.key') . (string) Config::get('crypt.salt');

        return "$id|$expires|" . hash_hmac('sha256', "$id|$expires|" . self::passwordTrace($hash), $key);
    }

    /**
     * The part of a password hash the remember-me cookie carries.
     *
     * @param null|string $hash
     * @return string
     */
    private static function passwordTrace(null|string $hash): string
    {
        return substr((string) $hash, -12);
    }

    /**
     * Column names the user model authenticates with.
     *
     * Read off the model, so a model that builds them in its constructor works
     * the same as one that declares them - but only when something actually
     * authenticates, which is the only time they are needed.
     *
     * @return array
     */
    private static function columns(): array
    {
        return self::$columns ??= (array) (self::model()->special_columns ?? self::COLUMNS);
    }

    /**
     * The user model, built the first time something needs the database - a
     * request that never authenticates never connects.
     *
     * @return User
     */
    public static function model(): User
    {
        return self::$model ??= new User;
    }

    /**
     * How long a session token stays valid (seconds).
     */
    private const TOKEN_TTL = 1209600;   # 2 weeks

    /**
     * How long a user row may be served from cache before being re-read (seconds).
     * A role or permission change takes at most this long to be noticed.
     */
    private const USER_TTL = 60;

    /**
     * Token mode replaces the cookie contents once Redis is available.
     *
     * Cookie mode (no Redis): the user's id and password hash are both in the
     * cookie, and every request re-reads the user row to compare them.
     *
     * Token mode: the cookie holds nothing but an unguessable token. The id and
     * the hash live in Redis, the user row is cached for USER_TTL, and logging
     * out - or a stolen session - can be revoked server-side, which cookie mode
     * cannot do.
     *
     * @return bool
     */
    private static function tokenMode(): bool
    {
        return self::redisEnabled() && Redis::available('session');
    }

    /**
     * Whether config asks for Redis at all.
     */
    private static ?bool $redisEnabled = null;

    /**
     * Answered from config, without naming the Redis class: referring to it
     * autoloads Facades/Redis.php on every request that touches Auth, only to
     * be told "disabled". Boot state - config does not change per request.
     *
     * @return bool
     */
    private static function redisEnabled(): bool
    {
        if (self::$redisEnabled !== null) return self::$redisEnabled;

        $config = Config::framework('redis');

        return self::$redisEnabled = is_array($config) && ($config['enabled'] ?? false);
    }

    /**
     * Login from a User model result array.
     *
     * $staymein issues the remember-me cookie, as attempt() does. An application
     * that verifies the password itself - a legacy hash format, an external
     * check - had no way to ask for it other than copying the cookie's private
     * format, which would break silently the day the format changed.
     *
     * @param array $user     id and the password column; api_token is looked up when missing.
     * @param bool  $staymein
     * @return bool
     */
    public static function login(array $user, bool $staymein = false): bool
    {
        if (!isset($user['id'])) return false;

        self::rotateSession();

        if ($staymein) $user = self::remember($user);

        if (self::tokenMode()) {
            $token = bin2hex(random_bytes(32));

            # The hash is kept next to the token, server-side. Comparing it on each
            # request preserves "changing the password ends other sessions" without
            # ever handing the hash to the browser.
            Redis::set("auth:$token", [
                'uid' => $user['id'],
                'pwd' => $user[self::columns()['password']] ?? '',
            ], self::TOKEN_TTL, 'session');

            self::store('auth-session', $token);
            return true;
        }

        self::store('auth-password', $user[self::columns()['password']]);
        self::store('auth-token', self::stamp((string) $user['id'], (string) ($user[self::columns()['password']] ?? '')));
        return true;
    }

    /**
     * Write the remember-me cookie for a user.
     *
     * @param array $user id, password column, api_token (fetched by id when absent)
     * @return array $user with what had to be fetched filled in
     */
    private static function remember(array $user): array
    {
        $password = self::columns()['password'];
        if (!isset($user['api_token'], $user[$password])) $user += (array) self::model()->select('api_token, ' . $password)->where('id', $user['id'])->first();
        if (!empty($user['api_token'])) self::store('auth-stay-in', $user['api_token'] . '|' . self::passwordTrace($user[$password] ?? ''), time() * 2);

        return $user;
    }

    /**
     * Login with user's api_token
     * @param string $token
     * @return bool
     */
    public static function token_login(string $token): bool
    {
        return self::login(self::model()->select('id, ' . self::columns()['password'])->where('api_token', $token)->first());
    }

    /**
     * Logout User
     * @return bool
     */
    public static function logout(): bool
    {
        # Killing the token server-side is what makes the session actually end -
        # in cookie mode the browser simply stops presenting its cookie.
        if ($token = self::stored('auth-session')) Redis::delete("auth:$token", 'session');

        self::$user = null;
        self::forget('auth-stay-in');
        self::forget('auth-session');
        self::forget('auth-token');
        self::forget('auth-password');
        self::rotateSession();
        return true;
    }

    /**
     * A new session id and new CSRF tokens when the identity changes.
     *
     * Without it the session outlived sign-in and sign-out under the same id, and
     * the session accepted any id the browser offered: a session planted in the
     * visitor's browser before they signed in - with a CSRF token the planter had
     * read - was still theirs afterwards. The tokens go too, since the id alone
     * would leave the planted token valid. Not in API mode, which has no session.
     *
     * @return void
     */
    private static function rotateSession(): void
    {
        if (self::$api_mode) return;

        Session::regenerate();
        \zFramework\Core\Csrf::unset();
    }

    /**
     * Check User logged in
     * @return bool
     */
    public static function check(): bool
    {
        if (self::$database_exists && isset(self::user()['id'])) return true;
        return false;
    }

    /**
     * Get current logged user informations
     * @return array|self|bool
     */
    public static function user()
    {
        if (self::tokenMode()) return self::userFromToken();

        $presented = self::presented();
        if (self::$user && self::$accepted === $presented) return self::visible(self::$user);

        if (!$token = self::stored('auth-token')) return false;

        # id|expires|signature - see stamp(). Anything else, an expired stamp or a
        # signature that does not match is no session: it is ended below.
        [$user_id, $expires, $signature] = array_pad(explode('|', (string) $token, 3), 3, '');

        # select('*'): the password column is what the check below compares, and a
        # model that guards it (User::$guard) would leave it out of a plain query.
        if (self::$user == null && $user_id !== '') self::$user = self::model()->select('*')->where('id', $user_id)->first();
        $hash = (string) (self::$user[self::columns()['password']] ?? '');

        # Not `return self::logout()`: that handed back logout()'s true, and the
        # caller indexing it got a warning where it expected a row or false.
        if (
            !@self::$user['id']
            || !hash_equals($hash, (string) self::stored('auth-password'))
            || (int) $expires < time()
            || !hash_equals(self::stamp($user_id, $hash, (int) $expires), (string) $token)
        ) {
            self::logout();
            return false;
        }

        self::$accepted = $presented;
        return self::visible(self::$user);
    }

    /**
     * The user row as the application sees it: without the columns the model
     * guards.
     *
     * Auth keeps the whole row - it needs the password hash for every check - but
     * what Auth::user() hands out follows User::$guard like any other query of
     * that model would. Otherwise guarding `password` on the model changed nothing
     * for the one row printed most often.
     *
     * @param array $row
     * @return array
     */
    private static function visible(array $row): array
    {
        foreach ((array) (self::model()->guard ?? []) as $column) unset($row[$column]);
        return $row;
    }

    /**
     * Resolve the current user from a session token.
     *
     * Redis is hit first and the database only when the cached row has expired,
     * so a user making 200 requests in a minute costs one SELECT rather than 200.
     *
     * @return array|bool
     */
    private static function userFromToken()
    {
        if (self::$user !== null) return self::visible(self::$user);
        if (!$token = self::stored('auth-session')) return false;

        $session = Redis::get("auth:$token", 'session');
        if (empty($session['uid'])) return false;

        $cacheKey = "auth:user:{$session['uid']}";
        $user     = Redis::get($cacheKey, 'session');

        if (!$user) {
            # closureMode(false): relation closures cannot be serialised, and this
            # row is about to be cached. They are re-attached below either way.
            $user = self::model()->closureMode(false)->select('*')->where('id', $session['uid'])->first();
            if (@$user['id']) Redis::set($cacheKey, $user, self::USER_TTL, 'session');
        }

        if (!@$user['id']) return self::logout() && false;

        # Password changed since this token was issued -> the session is over.
        if (!hash_equals((string) ($user[self::columns()['password']] ?? ''), (string) ($session['pwd'] ?? ''))) return self::logout() && false;

        self::$user = self::model()->setClosures([$user])[0];
        return self::visible(self::$user);
    }

    /**
     * Drop the cached user row, e.g. right after updating the current user.
     *
     * Without this a change waits out USER_TTL before it is visible. No-op in
     * cookie mode, where every request reads the row anyway.
     *
     * @param string|int|null $id Defaults to the logged in user.
     * @return void
     */
    public static function forgetCache(string|int|null $id = null): void
    {
        $id ??= self::id();
        if ($id) Redis::delete("auth:user:$id", 'session');
        self::$user = null;
    }

    /**
     * Hash a plain password using the configured encode method.
     * @param null|string $plain
     * @return string|bool
     */
    public static function encodePassword(null|string $plain): string|bool
    {
        if (is_null($plain)) return false;
        return match (self::columns()['passwordencode']) {
            'bcrypt' => password_hash($plain, PASSWORD_BCRYPT),
            'md5'    => md5($plain),
            default  => Crypter::encode($plain),
        };
    }

    /**
     * Attempt for login.
     * @param array $fields
     * @param bool $staymein
     * @return bool
     */
    public static function attempt(array $fields = [], bool $staymein = false): bool
    {
        if (self::check()) return false;

        $user  = self::model()->select('id, api_token, ' . self::columns()['password']);
        $plain = $fields[self::columns()['password']] ?? null;
        unset($fields[self::columns()['password']]);

        # `password[]=x` passes `required` as a non-empty array and reached
        # password_verify() as one - a TypeError, and a 500 for anyone to raise.
        if ($plain !== null && !is_string($plain)) return false;

        foreach ($fields as $key => $value) $user->where($key, $value);
        $user = $user->first();

        $hash  = $user[self::columns()['password']] ?? '';
        $valid = self::columns()['passwordencode'] === 'bcrypt' ? password_verify($plain, $hash) : self::encodePassword($plain) === $hash;
        if (!@$user['id'] || ($plain !== null && !$valid)) return false;

        if (@$user['id']) {
            self::login($user, $staymein);
            return true;
        }

        return false;
    }

    /**
     * Get Current logged in user's id
     * @return integer
     */
    public static function id(): int|null
    {
        return (self::user() ?: [])['id'] ?? null;
    }
}
