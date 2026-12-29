<?php

/**
 * php terminal tests run session
 *
 * Session as a request uses it: read once, unlocked, written once. Runs in a
 * child process, since a session can not start after output.
 */

$dir = sys_get_temp_dir() . '/zf_test_session_' . getmypid();
@mkdir($dir);
Test::cleanup(fn() => @rrmdir($dir));

$child = function (string $code) use ($dir): array {
    file_put_contents("$dir/child.php", '<?php
        define("ZF_WORKER", true);
        error_reporting(E_ALL);
        require ' . var_export(BASE_PATH . '/zFramework/Core/Facades/Session.php', true) . ';
        use zFramework\Core\Facades\Session;
        session_save_path(' . var_export($dir, true) . ');
        # What another request of the same visitor does meanwhile.
        $other = function (Closure $write) { session_start(); $write(); session_write_close(); };
        $stored = function () { session_start(); $data = $_SESSION; session_write_close(); return $data; };
        session_id($_COOKIE[session_name()] = "zftest" . bin2hex(random_bytes(8)));
        ' . $code);
    exec(escapeshellarg(PHP_BINARY) . ' -d session.use_cookies=0 -d session.use_strict_mode=0 -d session.cache_limiter= -d display_errors=1 ' . escapeshellarg("$dir/child.php") . ' 2>&1', $out);
    return json_decode($raw = implode("\n", $out), true) ?? throw new \RuntimeException("child said: $raw");
};

test('a key another request wrote meanwhile survives the flush', function () use ($child) {
    same(['old' => 1, 'theirs' => 2, 'mine' => 3], $child('
        $other(fn() => $_SESSION = ["old" => 1]);
        Session::get("old");
        $other(fn() => $_SESSION["theirs"] = 2);
        Session::set("mine", 3);
        Session::flush();
        echo json_encode($stored());'));
});

test('a deleted key stays deleted, and one signed out elsewhere does not come back', function () use ($child) {
    same(['mine' => 1], $child('
        $other(fn() => $_SESSION = ["drop" => 1, "user" => 7]);
        Session::delete("drop");
        $other(function () { unset($_SESSION["user"]); });
        Session::set("mine", 1);
        Session::flush();
        echo json_encode($stored());'));
});

test('callback() writes what the closure changed', function () use ($child) {
    same(['a' => ['x' => 2], 'theirs' => 1], $child('
        $other(fn() => $_SESSION = ["a" => ["x" => 1], "b" => 1]);
        Session::callback(function () { $_SESSION["a"]["x"] = 2; unset($_SESSION["b"]); });
        $other(fn() => $_SESSION["theirs"] = 1);
        Session::flush();
        echo json_encode($stored());'));
});

test('an object changed in place is written with the rest', function () use ($child) {
    same(['cart' => ['items' => 2], 'x' => 1], $child('
        $other(function () { $_SESSION["cart"] = (object) ["items" => 1]; });
        Session::get("cart")->items = 2;
        Session::set("x", 1);
        Session::flush();
        echo json_encode($stored());'));
});

test('a new id takes the changes along', function () use ($child) {
    same(['old' => 1, 'mine' => 2, 'after' => 3], $child('
        $other(fn() => $_SESSION = ["old" => 1]);
        Session::set("mine", 2);
        $before = session_id();
        Session::regenerate();
        if (session_id() === $before) die("the id did not change");
        Session::set("after", 3);
        Session::flushRequestState();
        echo json_encode($stored());'));
});

/**
 * Real requests, since a new visitor's session is only held open under a web
 * server. Every operation of the store is counted.
 */
$port = random_int(8700, 8799);
file_put_contents("$dir/web.php", '<?php
    require ' . var_export(BASE_PATH . '/zFramework/Core/Facades/Session.php', true) . ';
    use zFramework\Core\Facades\Session;
    class Counted extends SessionHandler {
        public static int $opens = 0;
        public function open(string $path, string $name): bool { self::$opens++; return parent::open($path, $name); }
    }
    session_save_path(' . var_export($dir, true) . ');
    session_set_save_handler(new Counted, false);
    ob_start();
    $out = null;
    switch (parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)) {
        case "/set":   Session::set("token", $_GET["v"]); break;
        case "/read":  $out = Session::get("token"); break;
        case "/raw":   Session::get("x"); $_SESSION["raw"] = 1; Session::set("token", "t"); break;
        case "/throw": try { Session::callback(function () { $_SESSION["half"] = 1; throw new Exception; }); } catch (Exception) {} break;
        case "/login": Session::set("token", "in"); $out = session_id(); Session::regenerate(); $out = $out !== session_id(); break;
        case "/all":   $out = Session::callback(fn() => $_SESSION); break;
    }
    $status = session_status();
    Session::flush();
    echo json_encode(["out" => $out, "held" => $status === PHP_SESSION_ACTIVE, "after" => session_status() === PHP_SESSION_ACTIVE, "opens" => Counted::$opens]);');

$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$srv  = @proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/web.php"], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $dir);
Test::cleanup(function () use ($srv) {
    if (!is_resource($srv)) return;
    proc_terminate($srv);
    proc_close($srv);
});

/** [answer, session cookie of the response or the one sent] */
$visit = function (string $path, ?string $cookie = null) use ($port): array {
    $context = stream_context_create(['http' => ['header' => $cookie ? "Cookie: $cookie" : '', 'timeout' => 5]]);
    $body    = @file_get_contents("http://127.0.0.1:$port$path", false, $context);
    foreach ($http_response_header ?? [] as $header) if (preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/i', $header, $match)) $cookie = $match[1];
    return [json_decode((string) $body, true), $cookie];
};

for ($i = 0; $i < 40 && !($up = $visit('/')[0]); $i++) usleep(100000);
if (!$up) {
    test('a new visitor', fn() => skip('php -S did not start'));
    return;
}

test('a new visitor\'s session is opened once and is there on the next request', function () use ($visit) {
    [$first, $cookie] = $visit('/set?v=abc');
    same(1, $first['opens'], 'opened to read and again to write');
    same(false, $first['after'], 'closed at the end');

    [$next] = $visit('/read', $cookie);
    same('abc', $next['out']);
    same(false, $next['held'], 'a known visitor\'s session is never kept locked');
});

test('only what went through Session is written, held open or not', function () use ($visit) {
    [, $cookie] = $visit('/raw');
    same(['token' => 't'], $visit('/all', $cookie)[0]['out']);

    [, $cookie] = $visit('/throw');
    same([], $visit('/all', $cookie)[0]['out'], 'a closure that threw left half its work');
});

test('a new visitor who signs in gets a new id with the session in it', function () use ($visit) {
    [$login, $cookie] = $visit('/login');
    same(true, $login['out']);
    same('in', $visit('/read', $cookie)[0]['out']);
});
