<?php

// check a host has SSl
function is_https_supported(string $host): bool
{
    return !!@fclose(@fsockopen('ssl://' . $host, 443, 0, '', .5));
}

// Create new database connection string
function MySQLcreateDatabase($host = "localhost", $dbname = "dbname", $user = "root", $pass = null, $name = null)
{
    return $GLOBALS['databases']['connections'][$name ? $name : $dbname] = ["mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass];
}

function e($value, $emptycheck = false)
{
    # Cast first: {{ }} compiles to this, so it is handed whatever a template
    # happens to hold, and strlen(null) is deprecated as of 8.1.
    $value = (string) $value;
    return strlen($value) ? htmlspecialchars($value) : ($emptycheck ? '-' : null);
}

function path_fix($path)
{
    return rtrim(str_replace(['\\\\', '//', '\\'], '/', $path), "/");
}

// Get project base path.
function base_path($add = null)
{
    return path_fix(BASE_PATH . "/$add");
}

// Get project real public dir.
function public_dir($add = null)
{
    return path_fix(PUBLIC_DIR . "/$add");
}

// Get project's public path
function public_path($add = null)
{
    return base_path(zFramework\Core\Facades\Config::get('app.public') . $add);
}

// Get Run's server's host.
function host()
{
    $host  = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    # The forwarded host and scheme are read only from a proxy named in
    # framework.trusted-proxies - the same gate ip() uses, and for the same reason:
    # anyone can send X-Forwarded-Host. Read unconditionally, one request naming
    # `evil.example` made every route() and asset() url in the response point
    # there, and a page cached on that request served those links to everyone.
    #
    # The last value, not the first: a proxy that appends writes after whatever
    # the client sent, so the first entry is the client's own. A proxy that does
    # not set these headers at all passes the client's through - configure it to
    # overwrite them (nginx: proxy_set_header X-Forwarded-Host $host).
    if (trusted_proxy()) {
        $last = fn(string $header) => trim((string) array_slice(explode(',', $_SERVER[$header]), -1)[0]);

        if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) $host = $last('HTTP_X_FORWARDED_HOST');

        if ((!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($last('HTTP_X_FORWARDED_PROTO')) === 'https')
            || (!empty($_SERVER['HTTP_CF_VISITOR']) && str_contains($_SERVER['HTTP_CF_VISITOR'], 'https'))) $https = true;
    }

    return ($https ? 'https' : 'http') . '://' . $host;
}

// Did this request arrive from an address listed in framework.trusted-proxies?
function trusted_proxy(?string $address = null): bool
{
    static $trusted = null;

    # Entries are addresses, ranges ('10.0.0.0/8') or 'cloudflare', which stands
    # for the ranges Cloudflare publishes - see cloudflare_ranges().
    if ($trusted === null) {
        $trusted = [];
        foreach ((array) (\zFramework\Core\Facades\Config::framework('trusted-proxies') ?? []) as $entry)
            $trusted = array_merge($trusted, strtolower((string) $entry) === 'cloudflare' ? cloudflare_ranges() : [(string) $entry]);
    }

    $address ??= (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    foreach ($trusted as $entry) if ($entry === $address || ip_in_range($address, $entry)) return true;

    return false;
}

// Is $ip inside $cidr ('192.168.0.0/16', '2400:cb00::/32')? A bare address is not a range.
function ip_in_range(string $ip, string $cidr): bool
{
    if (!str_contains($cidr, '/')) return false;
    [$subnet, $bits] = explode('/', $cidr, 2);

    $ip     = @inet_pton($ip);
    $subnet = @inet_pton($subnet);
    if ($ip === false || $subnet === false || strlen($ip) !== strlen($subnet)) return false;

    $bits = (int) $bits;
    $mask = str_repeat("\xff", intdiv($bits, 8)) . ($bits % 8 ? chr(0xff << (8 - $bits % 8) & 0xff) : '');
    $mask = str_pad($mask, strlen($ip), "\0");

    return ($ip & $mask) === ($subnet & $mask);
}

// The ranges Cloudflare connects from (https://www.cloudflare.com/ips/, 2026-10-28).
function cloudflare_ranges(): array
{
    return [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];
}

// no cache public asset
function asset($file)
{
    $file = path_fix($file);
    return host() . $file . "?v=" . filemtime(public_dir($file));
}

// file_put_content force make dirs.
function file_put_contents2($file_name, $content, $flags = 0)
{
    @mkdir(dirname($file_name), 0777, true);
    return file_put_contents($file_name, $content, $flags);
}


// Refresh page.
function refresh()
{
    throw new zFramework\Core\ResponseSignal(0, ['Refresh' => '0']);
}

// Redirect to url what are you want.
function redirect($url = "/")
{
    throw new zFramework\Core\ResponseSignal(302, ['Location' => $url]);
}

// Back from current to previous page.
function back($add = null)
{
    # The referer is the visitor's to set. Sent verbatim, a request arriving from
    # https://attacker.example/phish was answered with a redirect straight back
    # to it, and so was `//attacker.example` - an open redirect on every back().
    # A referer on another host, or with no path of its own, goes home instead.
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host    = strtolower((string) parse_url($referer, PHP_URL_HOST));
    $own     = strtolower(strtok((string) ($_SERVER['HTTP_HOST'] ?? ''), ':'));

    $safe = $referer !== '' && !str_starts_with($referer, '//') && ($host === '' ? str_starts_with($referer, '/') : $host === $own);

    return redirect(($safe ? $referer : '/') . $add);
}

// Where run it project's dirname.
function script_name()
{
    $script_name = dirname($_SERVER['SCRIPT_NAME']);
    if ($script_name == '\\' || $script_name == '/') return null;
    return strlen($script_name) ? $script_name : null;
}

// Get Current URI
function uri()
{
    $uri = str_replace((script_name() ?? ''), '', $_SERVER['REQUEST_URI'] ?? '/');
    if (!strlen($uri)) $add = '/';
    return ($uri . @$add);
}

function globals($name, $value = NULL)
{
    if ($value === NULL) return @$GLOBALS[$name];
    \zFramework\Run::noteGlobal($name);
    return @$GLOBALS[$name] = $value;
}

// Get Current Request Method.
function method()
{
    $override = $_POST['_method'] ?? null;

    # Refused rather than ignored. _method decides which route runs, so falling
    # back to the real POST would send a form meant for update() to store() and
    # write a new row instead of changing one. `_method[]=x` makes it an array,
    # and strtoupper() on one is a TypeError that @ does not suppress - this ran
    # before the csrf check, so any caller could answer 500 and fill error_logs.
    if ($override !== null && !is_string($override)) abort(400, 'Invalid _method.');

    return strtoupper($override ?? $_SERVER['REQUEST_METHOD'] ?? 'GET');
}

// Show method with ready input
function inputMethod($method = "GET")
{
    return '<input type="hidden" name="_method" value="' . strtoupper($method) . '" />';
}

// Helper methods: start
// Get Csrf with ready input
function csrf()
{
    return zFramework\Core\Csrf::csrf();
}

// Shortcut view method
function view()
{
    return call_user_func_array([zFramework\Core\View::class, 'view'], func_get_args());
}

// Shortcut Route::find method
function route()
{
    return call_user_func_array([zFramework\Core\Route::class, 'find'], func_get_args());
}

// Shortcut Config::get method
function config()
{
    return call_user_func_array([zFramework\Core\Facades\Config::class, 'get'], func_get_args());
}

// Shortcut Lang::get method
function _l()
{
    return call_user_func_array([zFramework\Core\Facades\Lang::class, 'get'], func_get_args());
}
// Helper methods: end

// Get Client IP address
function ip()
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    # A forwarded header is set by whoever sent the request, so it is read only when
    # the request actually arrived from an address named as a proxy. Trusting it
    # unconditionally let a caller take a fresh rate-limit bucket on every request,
    # or spend somebody else's address until that one was blocked.
    if (!trusted_proxy()) return $remote;

    # Cloudflare connecting straight to PHP: its own header names the visitor.
    # Read only then - from anywhere else it is just a header the caller wrote.
    $fromCloudflare = (bool) array_filter(cloudflare_ranges(), fn($range) => ip_in_range($remote, $range));
    if ($fromCloudflare && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '', FILTER_VALIDATE_IP)) return $_SERVER['HTTP_CF_CONNECTING_IP'];

    # X-Forwarded-For is client, proxy, proxy - but every proxy APPENDS, so only
    # the right end is written by machines we trust; the left end is whatever the
    # client put there. Taking the first entry let any caller name any address and
    # walk past the sign-in throttle with a new one per request. Walk from the
    # right instead, past the proxies we trust: the first address that is not one
    # is the client. Client-IP is not read at all - no proxy overwrites it.
    $chain = array_values(array_filter(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))), fn($a) => filter_var($a, FILTER_VALIDATE_IP)));
    $chain[] = $remote;

    for ($i = count($chain) - 1; $i > 0; $i--) if (!trusted_proxy($chain[$i])) return $chain[$i];

    return $chain[0];
}

// Http::abort shorcut
function abort()
{
    return call_user_func_array([zFramework\Core\Helpers\Http::class, 'abort'], func_get_args());
}

// Get current uri but with parse
function getQuery($adds = [], $except = [], bool $string = true)
{
    @parse_str($_SERVER['QUERY_STRING'], $output);

    //
    foreach ($except as $key => $unset)
        if (is_array($unset)) foreach ($unset as $f) unset($output[$key][$f]);
        else unset($output[$unset]);

    foreach ($adds as $key => $add) $output[$key] = $add;
    //

    if ($string) return count($output) ? "?" . http_build_query($output) : null;

    return $output;
}

// Current Request query.
function request($name = null, $val = NULL)
{
    if ($val === NULL) return $name ? ($_REQUEST[$name] ?? false) : $_REQUEST;
    return $_REQUEST[$name] = $val;
}

// Find file.
function findFile($file, $ext = null, $path = null)
{
    if ($path) $path .= "/";
    try {
        @$dirTree = scan_dir(base_path($path));
    } catch (\Throwable $e) {
    }

    $dirs = [];
    foreach ($dirTree ?? [] as $name) {
        $full_path = $path . $name;
        if (is_file(base_path($full_path)) && strstr($name, "$file.$ext")) return $full_path;
        else $dirs[] = $full_path;
    }

    foreach ($dirs as $dir) {
        $result = findFile($file, $ext, $dir);
        if (is_string($result)) return $result;
    }
}

// Get Client's browser details.
function getBrowser()
{
    $u_agent  = $_SERVER['HTTP_USER_AGENT'];
    $bname    = 'Unknown';
    $platform = 'Unknown';
    $version  = "";

    if (preg_match('/linux/i', $u_agent)) $platform = 'linux';
    elseif (preg_match('/macintosh|mac os x/i', $u_agent)) $platform = 'mac';
    elseif (preg_match('/windows|win32/i', $u_agent)) $platform = 'windows';

    if (preg_match('/MSIE/i', $u_agent) && !preg_match('/OPR/i', $u_agent)) {
        $bname = 'Internet Explorer';
        $ub = "MSIE";
    } elseif (preg_match('/Firefox/i', $u_agent)) {
        $bname = 'Mozilla Firefox';
        $ub = "Firefox";
    } elseif (preg_match('/OPR/i', $u_agent)) {
        $bname = 'Opera';
        $ub = "Opera";
    } elseif (preg_match('/Netscape/i', $u_agent)) {
        $bname = 'Netscape';
        $ub = "Netscape";
    } elseif (preg_match('/Edg/i', $u_agent)) {
        $bname = 'Edge';
        $ub = "Edge";
    } elseif (preg_match('/Trident/i', $u_agent)) {
        $bname = 'Internet Explorer';
        $ub = "MSIE";
    } elseif (preg_match('/Chrome/i', $u_agent) && !preg_match('/Edg/i', $u_agent)) {
        $bname = 'Google Chrome';
        $ub = "Chrome";
    } elseif (preg_match('/Safari/i', $u_agent) && !preg_match('/Edg/i', $u_agent)) {
        $bname = 'Apple Safari';
        $ub = "Safari";
    }

    // finally get the correct version number
    $known   = array('Version', $ub, 'other');
    $pattern = '#(?<browser>' . join('|', $known) . ')[/ ]+(?<version>[0-9.|a-zA-Z.]*)#';
    preg_match_all($pattern, $u_agent, $matches);

    $i = count($matches['browser']);
    if ($i != 1) {
        if (strripos($u_agent, "Version") < strripos($u_agent, $ub)) $version = $matches['version'][0];
        else $version = @$matches['version'][1];
    } else {
        $version = $matches['version'][0];
    }

    return [
        'userAgent' => $u_agent,
        'name'      => $bname,
        'ub'        => $ub,
        'version'   => $version ?? '?',
        'platform'  => $platform,
        'pattern'   => $pattern
    ];
}

// scan dir remove dots.
function scan_dir($dir)
{
    return array_values(array_diff(scandir($dir), ['.', '..']));
}

function rrmdir($dir)
{
    if (!is_dir($dir)) return;

    $delete = 0;

    $objects = scan_dir($dir);
    foreach ($objects as $object) {
        $path = $dir . DIRECTORY_SEPARATOR . $object;
        if (is_dir($path)) $delete += rrmdir($path);
        else {
            unlink($path);
            $delete++;
        }
    }

    rmdir($dir);

    return $delete;
}

// seconds to hours.
function secondsToHours($seconds)
{
    $t = explode("/", sprintf('%02d/%02d/%02d', ($seconds / 3600), ($seconds / 60 % 60), $seconds % 60));
    return ['h' => $t[0], 'm' => $t[1], 's' => $t[2]];
}

// dump
function dump(...$vars): void
{
    # Not a `static` local: that lives as long as the process, so under a
    # long-running worker the styles went out with the first request's dump and
    # every later one came back unstyled. Run::resetState() clears this.
    $stylesPrinted = \zFramework\Run::$dumpStyled;

    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
    $file  = ($trace['file'] ?? '?') . ':' . ($trace['line'] ?? '?');

    if (!$stylesPrinted) {
        echo <<<HTML
        <style>
            * { box-sizing: border-box }
            body { background: #0f0f1a; color: #cdd6f4; font-family: 'Fira Code', monospace; padding: 24px; margin: 0; font-size: 13px; line-height: 1.6 }
            .dd-wrap { background: #1e1e2e; border: 1px solid #313244; border-left: 4px solid #f38ba8; padding: 16px; margin: 0 0 12px; border-radius: 6px }
            .dd-meta { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; padding-bottom: 8px; border-bottom: 1px solid #313244 }
            .dd-file { color: #6c7086; font-size: 11px }
            .dd-file span { color: #89b4fa }
            .dd-type { background: #f38ba8; color: #1e1e2e; font-size: 10px; font-weight: bold; padding: 2px 7px; border-radius: 10px; letter-spacing: .5px }
            .dd-body { padding: 4px 0 }
            .row { padding: 2px 0 2px 16px; border-left: 1px solid #313244; margin-left: 4px }
            .row:hover { background: #2a2a3e }
            .k { color: #89b4fa }
            .s { color: #a6e3a1 }
            .n { color: #fab387 }
            .b { color: #f38ba8 }
            .null { color: #6c7086; font-style: italic }
            .arr-label { color: #cba6f7; font-weight: bold }
            .toggle { cursor: pointer; user-select: none }
            .toggle::before { content: "▾ "; color: #6c7086; font-size: 11px }
            .toggle.closed::before { content: "▸ " }
            .collapsible.closed { display: none }
            .btn-xs { background: #313244; color: #cdd6f4; border: none; padding: 1px 7px; border-radius: 3px; cursor: pointer; font-size: 10px; font-family: inherit; margin-left: 4px }
            .btn-xs:hover { background: #45475a }
            .toolbar { margin-bottom: 14px }
            .btn { background: #313244; color: #cdd6f4; border: 1px solid #45475a; padding: 5px 14px; border-radius: 5px; cursor: pointer; font-size: 12px; font-family: inherit; margin-right: 6px }
            .btn:hover { background: #45475a }
        </style>
        <div class="toolbar">
            <button class="btn" onclick="document.querySelectorAll('.collapsible').forEach(e=>e.classList.remove('closed'));document.querySelectorAll('.toggle').forEach(e=>e.classList.remove('closed'))">▾ Expand All</button>
            <button class="btn" onclick="document.querySelectorAll('.collapsible').forEach(e=>e.classList.add('closed'));document.querySelectorAll('.toggle').forEach(e=>e.classList.add('closed'))">▸ Collapse All</button>
        </div>
        HTML;
        \zFramework\Run::$dumpStyled = true;
    }

    foreach ($vars as $var) {
        $type = strtoupper(gettype($var));
        $body = hl($var);
        echo <<<HTML
        <div class="dd-wrap">
            <div class="dd-meta">
                <span class="dd-type">{$type}</span>
                <span class="dd-file">📍 <span>{$file}</span></span>
            </div>
            <div class="dd-body">{$body}</div>
        </div>
        HTML;
    }
}
//highlight
function hl(mixed $v, int $d = 0): string
{
    if (is_null($v))                return '<span class="null">null</span>';
    if (is_bool($v))                return '<span class="b">' . ($v ? 'true' : 'false') . '</span>';
    if (is_int($v) || is_float($v)) return '<span class="n">' . $v . '</span>';
    if (is_string($v))              return '<span class="s">"' . htmlspecialchars($v) . '"</span>';
    if ($v instanceof \Closure)     return '<span class="null">Closure</span>';

    if (is_array($v) || is_object($v)) {
        $id    = uniqid('dd');
        $items = is_array($v) ? $v : (array) $v;
        $items = array_filter($items, fn($val) => !($val instanceof \Closure));
        $count = count($items);

        if ($d >= 10) return '<span class="arr-label">' . (is_array($v) ? "array({$count})" : get_class($v) . "{{$count}}") . '</span> <span class="null">[depth limit]</span>';
        $label = is_array($v) ? "array({$count})" : get_class($v) . "{{$count}}";

        if (empty($items)) return '<span class="arr-label">' . $label . '</span> <span class="null">[]</span>';

        $expand   = "var c=document.getElementById('{$id}');c.classList.remove('closed');c.querySelectorAll('.collapsible').forEach(e=>e.classList.remove('closed'));c.querySelectorAll('.toggle').forEach(e=>e.classList.remove('closed'))";
        $collapse = "var c=document.getElementById('{$id}');c.classList.add('closed');c.querySelectorAll('.collapsible').forEach(e=>e.classList.add('closed'));c.querySelectorAll('.toggle').forEach(e=>e.classList.add('closed'))";

        $out  = '<span class="toggle arr-label" onclick="this.classList.toggle(\'closed\');document.getElementById(\'' . $id . '\').classList.toggle(\'closed\')">' . $label . '</span>';
        $out .= '<button class="btn-xs" onclick="' . $expand   . '">+</button>';
        $out .= '<button class="btn-xs" onclick="' . $collapse . '">−</button>';
        $out .= '<div class="collapsible closed" id="' . $id . '">';

        foreach ($items as $k => $val) $out .= '<div class="row"><span class="k">' . htmlspecialchars((string) $k) . '</span>'
            . ' <span style="color:#6c7086">=></span> '
            . hl($val, $d + 1) . '</div>';

        $out .= '</div>';
        return $out;
    }

    return htmlspecialchars(print_r($v, true));
}
