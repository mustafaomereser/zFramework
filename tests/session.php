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
