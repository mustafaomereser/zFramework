<?php

namespace zFramework\Kernel\Modules;

use zFramework\Core\Build as Built;
use zFramework\Kernel\Terminal;

class Build
{
    /**
     * What every request loads, whatever it asks for. Not here on purpose: classes some
     * requests do without (loading one is what says it is needed - see the
     * class_exists(..., false) checks), Crypter, whose init() refuses to run without a
     * key, settings and routes, which are read while the request runs, and App/.
     */
    private const FILES = [
        'zFramework/run.php',
        'zFramework/Core/Facades/Config.php',
        'zFramework/Core/View.php',
        'zFramework/Core/Middleware.php',
        'zFramework/Core/Facades/Lang.php',
        'zFramework/Core/Facades/Cookie.php',
        'zFramework/Core/Route.php',
        'zFramework/Core/Facades/Session.php',
        'zFramework/Core/Facades/Alerts.php',
        'zFramework/Core/Facades/JustOneTime.php',
        'zFramework/Core/Facades/Response.php',
    ];

    private const LOADER = 'zFramework/modules/error_handlers/loader.php';

    /**
     * Global functions a call inside a namespace may name outright.
     */
    private static array $functions = [];

    public static function begin($methods)
    {
        $sub = (string) (Terminal::$commands[1] ?? '');

        if ($sub === 'where') return self::where();
        if ($sub === 'clear') return self::clear();
        if ($sub !== '' && $sub !== 'make' && $sub[0] !== '/') return Terminal::text('[color=red]php terminal build [/url ...] | where <line> | clear[/color]');

        self::make();
    }

    /**
     * Description: Put the files every request loads into one. Optional; delete it and nothing changes.
     * Usage: php terminal build [/url ...]
     * @param /url (optional) pages to compare with and without the build, besides `/` and a missing one
     */
    public static function make()
    {
        $urls = array_values(array_unique(['/', '/zf-build-' . bin2hex(random_bytes(4)), ...array_filter(Terminal::$commands, fn($command) => $command !== '' && $command[0] === '/')]));

        try {
            [$code, $map] = self::compose();
        } catch (\Throwable $error) {
            return Terminal::text('[color=red]Nothing was built: ' . $error->getMessage() . '[/color]');
        }

        self::remove();
        $before = self::ask($urls);
        self::write($code, $map);

        if (!self::parses()) {
            self::remove();
            return Terminal::text('[color=red]Nothing was built: PHP could not read the result.[/color]');
        }

        $after = $before === null ? null : self::ask($urls);
        if ($before === null || $after === null) Terminal::text('[color=yellow]Built, but not compared: PHP\'s own web server could not be started here. Open a few pages before you rely on it.[/color]');
        else foreach ($urls as $url) {
            $same = $before[$url] === $after[$url];
            Terminal::text(($same ? '[color=green]same[/color]      ' : '[color=red]different[/color] ') . "{$before[$url]['status']} $url");
            if ($same) continue;

            self::remove();
            foreach ($before[$url] as $part => $value) if ($value !== $after[$url][$part]) Terminal::text("  $part\n  - " . self::around($value, $after[$url][$part]) . "\n  + " . self::around($after[$url][$part], $value));
            return Terminal::text('[color=red]The build was removed: a page did not answer the same with it.[/color]');
        }

        Terminal::text('[color=green]Built:[/color] ' . count($map['sources']) . ' sources, ' . round(strlen($code) / 1024) . ' KB -> ' . Built::path());
        Terminal::text('[color=dark-gray]Take it again after changing the framework, a module\'s info.php or App/Providers. While debug is on a stale one is passed over; with debug off nothing checks.[/color]');
    }

    /**
     * Description: The source file and line of a line in the build.
     * Usage: php terminal build where 1234
     */
    public static function where()
    {
        $line = (int) (Terminal::$commands[2] ?? 0);
        [$file, $at] = Built::source(Built::path(), $line);

        $file === Built::path() || $line < 1
            ? Terminal::text('[color=red]No build here, or no such line in it.[/color]')
            : Terminal::text(str_replace('\\', '/', $file) . ":$at");
    }

    /**
     * Description: Remove the build. Requests load the files themselves again.
     * Usage: php terminal build clear
     */
    public static function clear()
    {
        Terminal::text(self::remove() ? '[color=green]Removed.[/color]' : '[color=yellow]There was no build.[/color]');
    }

    /**
     * What there is to say about the build here, null when there is nothing.
     *
     * @return string|null
     */
    public static function warning(): ?string
    {
        if (!is_file(Built::path())) return null;
        return Built::fresh() ? null : 'the build is older than its sources: `php terminal build` takes it again';
    }

    /**
     * Delete every build, of this version and of others.
     *
     * @return bool Whether there was one.
     */
    public static function remove(): bool
    {
        $files = glob(FRAMEWORK_PATH . '/build/*.php') ?: [];
        foreach ($files as $file) {
            @unlink($file);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
        }

        return (bool) $files;
    }

    private static function write(string $code, array $map): void
    {
        # The map first: a build without one is served, only not explained.
        foreach (['.map.php' => "<?php\nreturn " . var_export($map, true) . ";\n", '.php' => $code] as $suffix => $content) {
            $path = Built::path($suffix);
            file_put_contents2("$path.tmp", $content);
            rename("$path.tmp", $path);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
        }
    }

    /**
     * The build's text and its map.
     *
     * @return array{0: string, 1: array}
     */
    private static function compose(): array
    {
        $functions = array_map(fn($file) => 'zFramework/modules/' . basename($file), glob(FRAMEWORK_PATH . '/modules/*.php'));

        # The framework's own global functions, and PHP's.
        self::$functions = array_flip(get_defined_functions()['internal']);
        foreach ([...$functions, self::LOADER] as $file)
            if (preg_match_all('/^function\s+(\w+)/m', self::read($file), $names)) self::$functions += array_flip(array_map('strtolower', $names[1]));

        $blocks = [];
        foreach ([...self::FILES, ...$functions] as $file) $blocks[] = [$file, self::block($file)];
        $blocks[] = [self::LOADER, self::block(self::LOADER, 'zf_build_loader')];

        $modules = $providers = [];
        foreach (is_dir(BASE_PATH . '/modules') ? scandir(BASE_PATH . '/modules') : [] as $module) {
            if ($module[0] === '.' || !is_file(BASE_PATH . "/modules/$module/info.php")) continue;
            $modules[$module] = 'zf_build_module_' . count($modules);
            $blocks[] = ["modules/$module/info.php", self::block("modules/$module/info.php", $modules[$module])];
        }

        # As Run::initProviders() finds them.
        foreach (@scandir(BASE_PATH . '/App/Providers') ?: [] as $file)
            if ($file[0] !== '.' && str_ends_with($file, '.php')) $providers[] = 'App\\Providers\\' . substr($file, 0, -4);

        $id   = bin2hex(random_bytes(6));
        $code = "<?php # build $id of zFramework " . FRAMEWORK_VERSION . " - written by `php terminal build`, delete it freely\n";
        $map  = ['id' => $id, 'lines' => [], 'sources' => []];
        $line = 2;

        foreach ($blocks as [$file, $text]) {
            $map['lines'][$line]    = $file;
            $map['sources'][$file] = Built::fingerprint(self::path($file));
            $line += substr_count($text, "\n");
            $code .= $text;
        }

        # A module or a provider added since is a change too.
        foreach (['modules', 'App/Providers', 'zFramework/modules'] as $directory)
            if (is_dir(self::path($directory))) $map['sources'][$directory] = Built::fingerprint(self::path($directory));

        # What the autoloader does after loading a class.
        $code .= "namespace {\n";
        foreach (self::FILES as $file) {
            $class = str_replace(['.php', '/'], ['', '\\'], $file);
            if ($file !== 'zFramework/run.php' && method_exists($class, 'init')) $code .= "\\$class::init();\n";
        }
        $code .= "\$root = strtr(FRAMEWORK_PATH, '\\\\', '/');\n"
            . "\\zFramework\\Run::\$build = ['loaded' => [\"\$root/modules\" => null, \"\$root/modules/error_handlers/loader.php\" => zf_build_loader(...)], 'modules' => "
            . var_export($modules, true) . ", 'providers' => " . var_export($providers, true) . "];\n}\n";

        return [$code, $map];
    }

    /**
     * One file as a namespace block with as many lines as it had, so a line of the
     * build is a line of the file.
     *
     * @param string      $file
     * @param string|null $function Wrap the code in this global function, to run when
     *                              the file would have been included.
     * @return string
     */
    private static function block(string $file, ?string $function = null): string
    {
        $tokens    = \PhpToken::tokenize(self::read($file));
        $namespace = $uses = $body = '';
        $depth     = 0;
        $own       = [];

        foreach ($tokens as $i => $token) if ($token->id === T_FUNCTION && ($tokens[$i + 2] ?? null)?->id === T_STRING) $own[strtolower($tokens[$i + 2]->text)] = true;

        for ($i = 0; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            $lines = str_repeat("\n", substr_count($token->text, "\n"));

            if ($token->id === T_INLINE_HTML || $token->id === T_OPEN_TAG_WITH_ECHO || $token->id === T_DECLARE || $token->id === T_HALT_COMPILER) throw new \RuntimeException("$file has something a build can not hold on line $token->line");
            if ($token->is([T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT])) $body .= $lines ?: ' ';
            elseif ($token->id === T_CLOSE_TAG) $body .= ';' . $lines;
            elseif ($token->id === T_DIR) $body .= self::constant(dirname($file));
            elseif ($token->id === T_FILE) $body .= self::constant($file);
            elseif ($token->id === T_NAMESPACE || ($token->id === T_USE && $function && !$depth && !self::inClosure($tokens, $i))) {
                $statement = '';
                for (; $tokens[$i]->text !== ';'; $i++) {
                    if ($tokens[$i]->text === '{' && $token->id === T_NAMESPACE) throw new \RuntimeException("$file has a namespace in braces");
                    $statement .= $tokens[$i]->text;
                }
                $body .= str_repeat("\n", substr_count($statement, "\n"));
                if ($token->id === T_NAMESPACE) $namespace = trim(substr($statement, 9));
                else $uses .= preg_replace('/\s+/', ' ', $statement) . '; ';
            } else {
                if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) $depth++;
                if ($token->text === '}') $depth--;
                $body .= (self::isGlobalCall($tokens, $i) && !isset($own[strtolower($token->text)]) && $file !== 'zFramework/modules/Functions.php' ? '\\' : '') . $token->text;
            }
        }

        # Named in the global namespace whatever the file's own is: `use` and names in
        # the body keep meaning what they meant there.
        if ($function && $namespace !== '') throw new \RuntimeException("$file has a namespace");

        return ($namespace === '' ? 'namespace' : "namespace $namespace") . ' { ' . $uses . ($function ? "function $function() {" : '') . rtrim($body, " \t") . ($function ? ' }' : '') . " }\n";
    }

    /**
     * `function () use ($x)`, as opposed to an import.
     */
    private static function inClosure(array $tokens, int $i): bool
    {
        while (isset($tokens[--$i])) if (!$tokens[$i]->isIgnorable()) return $tokens[$i]->text === ')';
        return false;
    }

    /**
     * Whether this name is a call to a global function. Written `\strlen()` PHP has
     * nothing to look for in the namespace first.
     */
    private static function isGlobalCall(array $tokens, int $i): bool
    {
        if ($tokens[$i]->id !== T_STRING || !isset(self::$functions[strtolower($tokens[$i]->text)])) return false;

        for ($next = $i + 1; isset($tokens[$next]) && $tokens[$next]->isIgnorable(); $next++);
        for ($previous = $i - 1; isset($tokens[$previous]) && $tokens[$previous]->isIgnorable(); $previous--);

        return ($tokens[$next]->text ?? '') === '(' && !in_array($tokens[$previous]->text ?? '', ['->', '?->', '::', 'function', 'new', '&', '#['], true);
    }

    /**
     * A path as code, so the build holds none of this machine's.
     */
    private static function constant(string $path): string
    {
        return str_starts_with("$path/", 'zFramework/')
            ? '(\\FRAMEWORK_PATH . ' . var_export(substr($path, 10), true) . ')'
            : '(\\BASE_PATH . ' . var_export("/$path", true) . ')';
    }

    private static function path(string $file): string
    {
        return str_starts_with("$file/", 'zFramework/') ? FRAMEWORK_PATH . substr($file, 10) : BASE_PATH . "/$file";
    }

    private static function read(string $file): string
    {
        $content = file_get_contents(self::path($file));
        if ($content === false) throw new \RuntimeException("$file could not be read");

        return str_replace("\r\n", "\n", $content);
    }

    private static function parses(): bool
    {
        try {
            token_get_all(file_get_contents(Built::path()), TOKEN_PARSE);
            return true;
        } catch (\ParseError) {
            return false;
        }
    }

    /**
     * What the pages answer, over a web server of PHP's own that lives as long as this.
     *
     * @param array $urls
     * @return array|null url => status, headers, body; null when no server could be started.
     */
    private static function ask(array $urls): ?array
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) return null;

        $null   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $port   = random_int(20000, 40000);
        $server = @proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', PUBLIC_DIR, PUBLIC_DIR . '/index.php'], [['pipe', 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes, BASE_PATH, null, ['bypass_shell' => true]);
        if (!is_resource($server)) return null;

        try {
            for ($try = 0; $try < 50 && !($up = @fsockopen('127.0.0.1', $port, $code, $message, 0.1)); $try++) usleep(50000);
            if (!$up) return null;
            fclose($up);

            $answers = [];
            foreach ($urls as $url) {
                # Twice: the first one compiles views, and only the second says how
                # the page answers from then on.
                foreach ([1, 2] as $time) {
                    $curl = curl_init("http://127.0.0.1:$port$url");
                    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30]);
                    $answer = (string) curl_exec($curl);
                    $size   = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
                    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                }

                # Names of headers, not values: dates and session ids differ every time.
                preg_match_all('/^([\w-]+):/m', substr($answer, 0, $size), $headers);
                $answers[$url] = ['status' => $status, 'headers' => implode(', ', $headers[1]), 'body' => self::steady(substr($answer, $size))];
            }

            return $answers;
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /**
     * A page without what is different every time it is asked for: tokens, ids, clocks.
     */
    private static function steady(string $body): string
    {
        return preg_replace(['/\b(?=\w*\d)\w{12,}\b/', '/(?<=value=[\'"])\w{20,}/', '/\d+([.,:]\d+)*/'], ['*', '*', '0'], $body) ?? $body;
    }

    /**
     * The part of a text where it stops being like another one.
     */
    private static function around(string|int $text, string|int $other): string
    {
        $same = strspn((string) $text ^ (string) $other, "\0");
        return trim(substr((string) $text, max(0, $same - 40), 160));
    }
}
