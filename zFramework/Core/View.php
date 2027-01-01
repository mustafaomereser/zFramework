<?php

namespace zFramework\Core;

class View
{
    /**
     * How deep the current render is. Only used to tell the outermost view from
     * the ones it renders inside itself.
     */
    private static int $depth = 0;

    static $binds             = [];
    static $config            = [];
    static $view;
    static $view_name;
    static $data;
    static $sections          = [];
    static $directives        = [];
    static $compiledFiles     = [];
    static $hasDynamicExtends = false;

    /**
     * Every view name compiled into the page - the page, what it extends, what
     * it includes - so a cache hit can apply whatever binds those names have now.
     */
    static $usedBinds         = [];

    /**
     * Where the file being compiled lives on disk - what the source markers name.
     */
    private static ?string $view_path = null;

    /**
     * Source file and line of each captured @section, keyed like $sections.
     * A yield copies the content elsewhere; this says where it came from.
     */
    private static array $sectionSources = [];

    /**
     * Compiled templates currently inside eval(), innermost last.
     *
     * An error thrown from a template reports its file as `View.php(N) :
     * eval()'d code`, and nothing else identifies which template. The text that
     * was handed to eval() is the only way back to a source file and line - see
     * sourceOf() - so it is kept here for as long as it is running. A nested
     * view() pushes its own; an error leaves the whole stack standing for the
     * error page to read, in the same order as its eval frames.
     */
    public static array $evaluating = [];

    /**
     * Prepare config.
     *
     * Config keys:
     *   dir      - primary views directory
     *   views    - views directory for includes
     *   suffix   - file suffix (e.g. 'blade')
     *   caching  - enable/disable caching (recommended: false in dev, true in prod)
     *   caches   - cache directory path
     *   minify   - enable/disable HTML minification
     *   auto-check - compare template mtimes on every render (default); off, a
     *              cached view is served until the cache is cleared
     */
    public static function setSettings(array $config = []): void
    {
        self::reset();
        self::$config = $config;
    }

    /**
     * Drop everything left over from rendering.
     *
     * $binds, $directives and $config go back to what providers registered at boot.
     * One a request added is a closure holding that visitor's data.
     *
     * @return void
     */
    public static function flushRequestState(): void
    {
        self::reset();

        # Balanced by view() itself; zeroed here in case a render was abandoned
        # mid-way and left the count standing.
        self::$depth      = 0;
        self::$evaluating = [];

        if (self::$atBoot) {
            self::$binds      = self::$atBoot[0];
            self::$directives = self::$atBoot[1];
            self::$config     = self::$atBoot[2];
        }
    }

    /** $binds, $directives and $config at the end of boot; null outside of a worker. */
    private static ?array $atBoot = null;

    public static function rememberBoot(): void
    {
        if (PHP_SAPI === 'cli') self::$atBoot = [self::$binds, self::$directives, self::$config];
    }

    /**
     * Reset all variables.
     */
    private static function reset(): void
    {
        self::$view               = null;
        self::$view_name          = null;
        self::$data               = null;
        self::$sections           = [];
        self::$compiledFiles      = [];
        self::$hasDynamicExtends  = false;
        self::$usedBinds          = [];
        self::$view_path          = null;
        self::$sectionSources     = [];
    }

    /**
     * Apply binds for a view name and merge into data.
     * Tracks used binds so they can be stored in manifest.
     */
    private static function applyBinds(string $view_name, array $data): array
    {
        # Recorded whether or not it has a bind yet. Only the bound ones used to be,
        # so a View::bind() added to a provider after the page was cached never
        # reached it - the manifest's list was what a cache hit applied, and the
        # template files it checks had not changed.
        if (!in_array($view_name, self::$usedBinds)) self::$usedBinds[] = $view_name;
        if (isset(self::$binds[$view_name])) $data = self::$binds[$view_name]() + $data;
        return $data;
    }

    /**
     * Compile a view without executing it.
     * Resolves extends, sections, yields and all directives
     * but leaves PHP tags (<?= ?>, <?php ?>) intact.
     *
     * Static state is saved and restored around recursive calls
     * (from @extends) so nested compilations don't clobber the parent.
     */
    private static function compile(string $view_name, array $data = [], bool $isExtend = false): array
    {
        $prevView     = self::$view;
        $prevViewName = self::$view_name;
        $prevViewPath = self::$view_path;
        $prevData     = self::$data;
        $prevSections = self::$sections;

        $data = self::applyBinds($view_name, $data);

        self::$view_name = $view_name;

        $view_path = self::resolveViewPath($view_name);

        # Still an empty page, as it always was - projects may count on it - but one
        # somebody hears about: with display_errors off nothing else said a word. Not
        # under `@`, which is how abort() asks for an error page that may not exist.
        if (!is_file($view_path) && error_reporting() & E_WARNING && function_exists('errorWarning'))
            errorWarning(new Warning("View: " . ($isExtend ? "@extends('$view_name') in `$prevViewName`" : "`$view_name`") . " - no such view ($view_path). The page was sent without it."));

        self::$compiledFiles[] = $view_path;
        self::$view_path       = $view_path;
        self::$view            = self::marker($view_path, 1) . file_get_contents($view_path);
        self::$data            = $data;

        if ($isExtend) self::$sections = $prevSections;

        self::parse($isExtend);

        $result = self::$view;

        // Merge bind data back into parent so view() gets the full dataset
        $mergedData = self::$data;

        self::$view      = $prevView;
        self::$view_name = $prevViewName;
        self::$view_path = $prevViewPath;
        self::$data      = $prevData;

        return ['compiled' => $result, 'data' => $mergedData];
    }

    /**
     * Sanitize a view name for safe use in file paths.
     * Prevents path traversal attacks (e.g. "../../etc/passwd").
     */
    private static function sanitizeViewName(string $view_name): string
    {
        return str_replace(['..', '/', '\\'], '', $view_name);
    }

    /**
     * Get manifest path for a view.
     */
    private static function getManifestPath(string $view_name): string
    {
        return self::$config['caches'] . '/' . self::sanitizeViewName($view_name) . '.manifest.php';
    }

    /**
     * Get compiled cache path for a view.
     */
    private static function getCachePath(string $view_name): string
    {
        return self::$config['caches'] . '/' . self::sanitizeViewName($view_name) . '.compiled.php';
    }

    /**
     * Try to serve from cache without compiling.
     *
     * Reads the manifest - a PHP file, so opcache keeps it - and compares the
     * mtimes in it with the files' current ones, unless auto-check is off.
     * Returns [cache_path, bind_keys] if fresh, null otherwise.
     */
    private static function tryCache(string $view_name): ?array
    {
        $manifestPath = self::getManifestPath($view_name);
        if (!is_file($manifestPath)) return null;

        $manifest = \zFramework\Run::cached($manifestPath);
        # 'views' rather than the older 'binds': that list named only the views
        # bound at compile time, so a manifest carrying it is recompiled once.
        if (!is_array($manifest) || !isset($manifest['files'], $manifest['views'])) return null;

        if (self::$config['auto-check'] ?? true) foreach ($manifest['files'] as $file => $mtime) if (!is_file($file) || filemtime($file) !== $mtime) return null;

        $cachePath = self::getCachePath($view_name);
        if (!@filesize($cachePath)) return null; # missing, or left empty by a disk that filled

        return [
            'path'  => $cachePath,
            'binds' => $manifest['views'],
        ];
    }

    /**
     * Save manifest and compiled cache for a view.
     *
     * Manifest stores:
     *   files - dependent file paths and their modification times
     *   views - every view name in the chain; their binds are applied on a hit
     */
    private static function saveCache(string $view_name, string $compiled): string
    {
        $manifest = ['files' => [], 'views' => self::$usedBinds];
        foreach (self::$compiledFiles as $file) $manifest['files'][$file] = filemtime($file);

        # Compiled file first, then the manifest that vouches for it, each written
        # to a temporary name and renamed into place: a request arriving mid-write
        # sees either the old pair or the new, never a truncated file to include.
        # file_put_contents() truncates before it writes, and a parallel request
        # that passed tryCache() in that window included half a template.
        $cachePath = self::getCachePath($view_name);
        self::writeAtomic($cachePath, $compiled);
        self::writeAtomic($manifestPath = self::getManifestPath($view_name), '<?php return ' . var_export($manifest, true) . ';');

        # With opcache.validate_timestamps off both would stay as first loaded.
        if (function_exists('opcache_invalidate')) foreach ([$cachePath, $manifestPath] as $file) @opcache_invalidate($file, true);

        # What older versions wrote.
        @unlink(substr($manifestPath, 0, -4) . '.json');

        return $cachePath;
    }

    /**
     * Write through a temporary file and rename() over the target.
     *
     * @param string $path
     * @param string $content
     * @return void
     */
    private static function writeAtomic(string $path, string $content): void
    {
        @mkdir(dirname($path), 0755, true);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        # Nowhere to write: leave what is there alone. The page is rendered from
        # memory, and writing $path directly would only cut the good copy short.
        if (@file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            return;
        }

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            file_put_contents2($path, $content);
        }
    }

    /**
     * Clear all cached views and manifests.
     * Call this on deploy or when views are updated in production.
     *
     * Example: View::clearCache()
     */
    public static function clearCache(): void
    {
        $dir = self::$config['caches'] ?? '';
        if (!$dir || !is_dir($dir)) return;

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($iterator as $file) if ($file->isFile() && in_array($file->getExtension(), ['php', 'json'])) @unlink($file->getRealPath());
    }

    /**
     * Dispatch view.
     *
     * When caching is enabled:
     *   1. Check manifest for file modification times
     *   2. If all files unchanged -> re-apply stored binds, include cache directly
     *   3. If any file changed -> compile, minify, save cache + manifest (with bind list)
     *
     * Binds always run (cache hit or miss) because they return runtime data
     * (DB queries, auth state etc.) that cannot be cached.
     */
    public static function view(string $view_name, array $data = [])
    {
        # Outside a request nothing has configured the engine yet; see Run::bootViews().
        if (!self::$config) \zFramework\Run::bootViews();

        # Views nest - a layout renders a page, pagination renders its own view - so
        # only the outermost is a 'view'. The ones inside are 'partial': added up with
        # it they would report the same milliseconds several times over.
        $timing = \zFramework\Run::timing();
        self::$depth++;

        try {
            return self::render($view_name, $data, $timing);
        } finally {
            self::$depth--;
        }
    }

    /**
     * @param string $view_name
     * @param array  $data
     * @param float  $timing hrtime() when the outermost render started, or 0.
     * @return string
     */
    private static function render(string $view_name, array $data, float $timing = 0)
    {
        $caching = (self::$config['caching'] ?? false) && !empty(self::$config['caches']);

        # Each render starts from nothing and gives back what it found. A view()
        # called from inside a template - or from a bind closure while the outer
        # template is still compiling - shares these statics with the render around
        # it. Started dirty, the inner one saw the outer page's sections and yielded
        # them into a partial that has its own; cleared without giving back, it
        # wiped the outer compile's file list and bind list, and the manifest written
        # afterwards named none of the files the page depends on. The recursion
        # inside compile(), where @extends and @include belong, still accumulates.
        $outer = [self::$view, self::$view_name, self::$view_path, self::$data, self::$sections, self::$sectionSources, self::$compiledFiles, self::$usedBinds, self::$hasDynamicExtends];
        self::reset();

        try {
            return self::renderClean($view_name, $data, $timing, $caching);
        } finally {
            [self::$view, self::$view_name, self::$view_path, self::$data, self::$sections, self::$sectionSources, self::$compiledFiles, self::$usedBinds, self::$hasDynamicExtends] = $outer;
        }
    }

    /**
     * render() with the statics already clean. Only reached from render().
     *
     * @param string $view_name
     * @param array  $data
     * @param float  $timing
     * @param bool   $caching
     * @return string
     */
    private static function renderClean(string $view_name, array $data, float $timing, bool $caching): string
    {
        $cache  = null;
        $result = null;

        if ($caching) $result = self::tryCache($view_name);

        if ($result) {
            // Cache hit: re-apply all binds from the full chain
            $bound = $data;
            foreach ($result['binds'] as $bindKey) $bound = self::applyBinds($bindKey, $bound);

            $cache = $result['path'];
            try {
                $output = self::capture(function () use ($bound, $cache) {
                    extract($bound);
                    include($cache);
                });
            } catch (\ParseError $error) {
                # Not one line of it ran. Compiled again below: a file cut short is
                # replaced, and a mistake in the template itself is reported from there.
                if (basename($error->getFile()) !== basename($cache)) throw $error;
                $result = null;
            }
        }

        if (!$result) {
            $started  = $timing ? hrtime(true) : 0;
            $result   = self::compile($view_name, $data);
            $compiled = $result['compiled'];
            $data     = $result['data'];

            # Not while debugging: minify folds a template into a line or two, and
            # an error in it can then say nothing more precise than "line 2". With
            # the line breaks kept the markers compile() leaves point at the exact
            # template line - see sourceOf(). Production minifies as before.
            if ((self::$config['minify'] ?? false) && !\zFramework\Core\Facades\Config::debug()) $compiled = self::minifyTemplate($compiled);
            # What would never count as a hit is not written either: an empty result, or a view
            # that is not there. abort() asks for an error page many projects do not have, and
            # two files written for every 404 of a bot fill the opcache with their old copies.
            if ($caching && !self::$hasDynamicExtends && $compiled !== '' && !array_filter(self::$compiledFiles, fn($file) => !is_file($file))) $cache = self::saveCache($view_name, $compiled);

            if ($started) Profiler::mark('compile', hrtime(true) - $started, $view_name);

            # Pushed before and popped only after a clean return: a throw leaves it
            # standing for the error page to read, and the request state clears it.
            self::$evaluating[] = $compiled;

            $output = self::capture(function () use ($data, $compiled) {
                extract($data);
                echo eval('?>' . $compiled);
            });

            array_pop(self::$evaluating);
        }

        if ($timing) Profiler::mark(self::$depth > 1 ? 'partial' : 'view', hrtime(true) - $timing, $view_name);

        return $output;
    }

    /**
     * Bind extra parameters to a view.
     * @param string $view
     * @param object $callback
     * @return \Closure
     */
    public static function bind(string $view, \Closure $callback): \Closure
    {
        return self::$binds[$view] = $callback;
    }

    /**
     * Convert dot-notation view name to file path.
     * Example: "admin.users.index" => "admin/users/index.blade.php"
     */
    private static function parseViewName(string $name): string
    {
        $name = str_replace('.', '/', $name);
        return $name . (!empty(self::$config['suffix']) ? '.' . self::$config['suffix'] : '') . '.php';
    }

    /**
     * CSS at-rules that may appear inside a <style> block.
     * These are stylesheet syntax, not view directives.
     */
    private const CSS_AT_RULES = [
        'charset',
        'color-profile',
        'container',
        'counter-style',
        'document',
        'font-face',
        'font-feature-values',
        'font-palette-values',
        'import',
        'keyframes',
        'layer',
        'media',
        'namespace',
        'page',
        'property',
        'scope',
        'starting-style',
        'supports',
        'viewport',
        '-webkit-keyframes',
        '-moz-keyframes',
        '-ms-keyframes',
        '-o-keyframes',
    ];

    /**
     * Placeholder that stands in for the "@" of a CSS at-rule during parsing.
     */
    private const CSS_AT_PLACEHOLDER = '___ZF_CSS_AT___';

    /**
     * Mask the "@" of every CSS at-rule inside <style> blocks.
     *
     * Without this, "@media (max-width: 600px)" or "@page { margin: 0 }" is fair
     * game for any pass matching "@word" - most notably customDirectives(), whose
     * pattern makes the argument list optional, so a directive registered as
     * "media" or "page" would rewrite the stylesheet.
     *
     * Only the "@" is replaced, so {{ $var }} and real directives keep working
     * inside <style>.
     */
    private static function maskCssAtRules(): void
    {
        $rules = implode('|', array_map(fn($rule) => preg_quote($rule, '/'), self::CSS_AT_RULES));

        self::$view = preg_replace_callback(
            '/<style\b[^>]*>[\s\S]*?<\/style>/i',
            fn($block) => preg_replace('/@(?=(?:' . $rules . ')\b)/i', self::CSS_AT_PLACEHOLDER, $block[0]),
            self::$view
        );
    }

    /**
     * Restore the "@" of masked CSS at-rules once all passes are done.
     */
    private static function unmaskCssAtRules(): void
    {
        self::$view = str_replace(self::CSS_AT_PLACEHOLDER, '@', self::$view);
    }

    /**
     * Run all parse passes on the current view.
     */
    private static function parse(bool $isExtend = false): void
    {
        self::parseComments();
        self::parseIncludes();
        self::maskEscapedAt();
        self::maskCssAtRules();
        self::parsePHP();
        self::parseVariables();
        self::parseForEach();
        self::parseSections($isExtend);
        self::parseExtends();
        self::parseYields();
        self::customDirectives();
        self::parseIfBlocks();
        self::parseEmpty();
        self::parseIsset();
        self::parseForElse();
        self::parseJSON();
        self::parseDump();
        self::parseDd();

        # Only the outermost compilation unmasks. A layout used to lift its own mask
        # at the end of its pass, and the text was then embedded in the child and
        # walked again by the child's directives - so a plain `@page { margin: 1cm }`
        # in the layout's <style> met the `page` directive ViewDirectives registers,
        # became an `if` with no `endif`, and the eval threw a ParseError. The child's
        # own <style> was never affected, only the layout's.
        if (!$isExtend) {
            self::unmaskCssAtRules();
            self::$view = str_replace(self::AT_PLACEHOLDER, '@', self::$view);
        }
    }

    /**
     * A literal `@` in front of a directive name: write `@@`.
     *
     * `@@if` prints `@if`. Masked before any directive looks at the text and
     * restored by the outermost compilation, like the CSS at-rules.
     */
    private const AT_PLACEHOLDER = "\x02AT\x02";

    private static function maskEscapedAt(): void
    {
        self::$view = str_replace('@@', self::AT_PLACEHOLDER, self::$view);
    }

    /**
     * Run a template and return what it printed.
     *
     * On a throw - abort() or redirect() from inside the template, an exception
     * in it - the buffer is discarded, not left open: it held the half of the
     * page rendered so far, the signal's response was then echoed into that
     * same buffer, and PHP flushed both at shutdown - a 404 body arriving
     * after `<html><b>...` of the page that aborted.
     *
     * @param callable $template
     * @return string
     */
    private static function capture(callable $template): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $template();
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) ob_end_clean();
            throw $e;
        }
    }

    /**
     * Minify the compiled template while preserving PHP tags,
     * textarea, pre and script blocks.
     *
     * PHP tags are kept intact so they still work when included from cache.
     * Only the static HTML/whitespace portions are minified.
     */
    /**
     * Collapse whitespace in a plain-HTML part, quoted attribute values kept.
     *
     * The balanced-quote lookahead this replaces rescanned to the end of the
     * part for every whitespace run - quadratic, 117 KB of HTML took over a
     * second per compile. The values are masked out first, so both passes
     * stay linear and nothing inside quotes is touched.
     *
     * @param string $html
     * @return string
     */
    private static function squeezeHtml(string $html): string
    {
        $kept = [];
        $html = preg_replace_callback(
            '/"[^"]*"|\'[^\']*\'|`[^`]*`/',
            function ($m) use (&$kept) {
                $kept[] = $m[0];
                return "\x00" . (count($kept) - 1) . "\x00";
            },
            $html
        );

        $html = preg_replace(['/\s+/', '/>\s+</'], [' ', '><'], $html);

        return preg_replace_callback('/\x00(\d+)\x00/', fn($m) => $kept[(int) $m[1]], $html);
    }

    private static function minifyTemplate(string $template): string
    {
        $parts = preg_split('/(<\?(?:php|=)[\s\S]*?\?>|<textarea.*?>.*?<\/textarea>|<pre.*?>.*?<\/pre>|<script.*?>.*?<\/script>|<input.*?>)/si', $template, -1, PREG_SPLIT_DELIM_CAPTURE);

        for ($i = 0; $i < count($parts); $i++) {
            if ($i % 2 == 0) $parts[$i] = self::squeezeHtml($parts[$i]);
            else if (strpos($parts[$i], '<script') !== false) {
                # A script with a src has no body, so there was never anything here to
                # minify - only its attributes to chew on, which is how src="//cdn..."
                # lost everything from the slashes to </script> and took the rest of the
                # page into the script with it.
                if (preg_match('/<script[^>]*\\ssrc\\s*=/i', $parts[$i])) {
                    $parts[$i] = trim($parts[$i]);
                    continue;
                }

                # Strings and comments in one left-to-right pass: a string is kept behind
                # a NUL marker and a comment is dropped, and whichever opens first owns
                # what follows. Two passes could not do that - stripping comments first
                # read '//example.com' as a comment, and masking strings first let the
                # apostrophe in `// don't` open a "string" that swallowed the code below
                # it. A quoted string stops at a newline, as it does in JS, so an unpaired
                # quote can only ever take its own line. NUL marks a string because no
                # template holds one and none of the passes below match it.
                $strings = [];
                $script  = preg_replace_callback(
                    '/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`|(?<!:)\/\/[^\n]*|\/\*(?!!)[\s\S]*?\*\//',
                    function ($m) use (&$strings) {
                        # By the opening character: an empty literal '' is a string too,
                        # and has to come back.
                        if (!str_contains("'\"`", $m[0][0])) return '';
                        $strings[] = $m[0];
                        return "\x00" . (count($strings) - 1) . "\x00";
                    },
                    $parts[$i]
                );

                # A line break is kept as a line break. Folded to a space, `let a = 1`
                # and `let b = 2` became one statement and the script died with a
                # syntax error - in production only, since debug does not minify.
                # Around punctuation the break goes, as the parser would read it;
                # around an operator only blanks go, so `a` / `++b` stays two lines.
                $script = preg_replace(['/[ \t]*\n\s*/', '/[ \t]+/'], ["\n", ' '], $script);
                $script = preg_replace('/\s*([{}:;,])\s*/', '$1', $script);
                $script = preg_replace('/\s*(\(|\)|\[|\])\s*/', '$1', $script);
                $script = preg_replace('/([=+\-*\/<>])[ \t]+/', '$1', $script);
                $script = preg_replace('/[ \t]+([=+\-*\/<>])/', '$1', $script);

                $script    = preg_replace(['/(<script[^>]*>)\s+/i', '/\s+(<\/script>)/i'], '$1', $script);
                $parts[$i] = trim(preg_replace_callback('/\x00(\d+)\x00/', fn($m) => $strings[(int) $m[1]], $script));
            }
        }

        return implode('', $parts);
    }

    /**
     * Match a directive with balanced parentheses support.
     * Handles nested parentheses in closures and function calls.
     *
     * Example: @foreach(array_filter($items, fn($i) => $i > 5) as $item)
     * The old regex (.*?) would break at the first ")" but this method
     * counts depth so nested parens are handled correctly.
     */
    private static function matchBalancedParentheses(string $directive, string $view): array
    {
        $matches = [];
        $pattern = '/@' . preg_quote($directive, '/') . '\(/';
        $offset  = 0;

        while (preg_match($pattern, $view, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $startPos   = $m[0][1];
            $parenStart = $startPos + strlen($m[0][0]);
            $depth      = 1;
            $i          = $parenStart;
            $len        = strlen($view);

            while ($i < $len && $depth > 0) {
                $char = $view[$i];
                if ($char === "'" || $char === '"') {
                    $quote = $char;
                    $i++;
                    while ($i < $len && $view[$i] !== $quote) {
                        if ($view[$i] === '\\') $i++;
                        $i++;
                    }
                } elseif ($char === '(')  $depth++;
                elseif ($char === ')') $depth--;

                $i++;
            }

            if ($depth === 0) $matches[] = [
                'inner' => substr($view, $parenStart, $i - $parenStart - 1),
                'start' => $startPos,
                'end'   => $i,
            ];

            $offset = $i;
        }

        return $matches;
    }

    /**
     * Parse @php ... @endphp blocks.
     *
     * @php
     *   $name = 'John';
     * @endphp
     */
    public static function parsePHP(): void
    {
        self::$view = preg_replace_callback(
            '/@php(.*?)@endphp/s',
            fn($code) => '<?php ' . $code[1] . ' ?>',
            self::$view
        );
    }

    # Strip comment blocks. Two spellings, same behaviour:
    #
    #   {{-- comment --}}
    #   {{/* comment */}}
    #
    # Runs before everything else, so a comment can hold anything the compiler
    # would otherwise act on - a {{ }} echo, an @include, a half-written tag.
    # Nothing reaches the compiled file, so comments cost nothing at runtime and
    # never show up in the page source.
    #
    # Hash comments rather than a docblock: the second spelling ends in the same
    # two characters that would close one.
    #
    # @param string $template
    # @return string
    private static function stripComments(string $template): string
    {
        # A comment spanning lines leaves its line breaks behind, so everything
        # below it stays on the line the developer sees in the editor.
        return preg_replace_callback('/\{\{(?:--.*?--|\/\*.*?\*\/)\}\}/s', fn($m) => str_repeat("\n", substr_count($m[0], "\n")), $template);
    }

    /**
     * Parse comment blocks out of the template.
     * Example: {{-- this line is gone before anything else runs --}}
     * Example: {{ / * so is this one, without the spaces * / }}
     */
    public static function parseComments(): void
    {
        self::$view = self::stripComments(self::$view);
    }

    /**
     * Parse the two echo forms into PHP short tags.
     *
     *   {{ $title }}    escaped  => <?=e($title)?>
     *   {!! $html !!}   raw      => <?=$html?>
     *
     * Raw is handled first so its delimiters are gone before the {{ }} pattern
     * runs; the two cannot overlap, but the order makes that obvious.
     *
     * {{ }} escapes because that is the safe default to reach for without
     * thinking. Anything that emits markup - csrf(), inputMethod(), a rendered
     * partial - has to say so with {!! !!}.
     */
    public static function parseVariables(): void
    {
        self::$view = preg_replace_callback(
            '/\{!!(.*?)!!\}/s',
            fn($variable) => '<?=' . trim($variable[1]) . '?>',
            self::$view
        );

        self::$view = preg_replace_callback(
            '/\{\{(.*?)\}\}/',
            fn($variable) => '<?=e(' . trim($variable[1]) . ')?>',
            self::$view
        );
    }

    /**
     * Parse @foreach ... @endforeach with balanced parentheses.
     *
     * Example:
     *   @foreach($items as $item)
     *   @foreach(array_filter($items, fn($i) => $i > 5) as $item)
     */
    public static function parseForEach(): void
    {
        $matches = self::matchBalancedParentheses('foreach', self::$view);
        foreach (array_reverse($matches) as $match) self::$view  = substr_replace(self::$view, '<?php foreach(' . $match['inner'] . '): ?>', $match['start'], $match['end'] - $match['start']);
        self::$view = preg_replace('/(?<![A-Za-z0-9_])@endforeach(?![A-Za-z0-9_])/', '<?php endforeach; ?>', self::$view);
    }

    /**
     * How deep @include may nest before it is treated as a circular include.
     */
    private const MAX_INCLUDE_DEPTH = 32;

    /**
     * Parse @include('view.name') directives.
     * Example: @include('partials.header')
     *
     * Runs until no @include is left, because preg_replace_callback never
     * re-scans what a callback returned: a partial pulled in by @include could
     * not @include anything itself. Its directive stayed in the output as plain
     * text and - worse - its file never reached the manifest, so editing it
     * never invalidated the cache.
     */
    /**
     * A note in the compiled text saying "from here, file F line L".
     *
     * A PHP comment, so it prints nothing and survives minify - and sits exactly
     * where one file's text gives way to another's: the start of a compiled file,
     * either side of an @include, either side of a yielded section. sourceOf()
     * walks back to the nearest one to turn a line of compiled code into a line
     * of the template the developer wrote.
     *
     * @param string $path Absolute; stored relative to BASE_PATH.
     * @param int    $line
     * @return string
     */
    private static function marker(string $path, int $line): string
    {
        $base = str_replace('\\', '/', BASE_PATH) . '/';
        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, $base)) $path = substr($path, strlen($base));

        return '<?php /*#zf:' . $path . ':' . $line . '*/ ?>';
    }

    /**
     * The line a byte offset in the text being compiled falls on.
     *
     * @param int $offset
     * @return int
     */
    private static function lineAt(int $offset): int
    {
        return substr_count(self::$view, "\n", 0, $offset) + 1;
    }

    /**
     * Which template file and line a byte offset in the text being compiled is.
     *
     * Resolved through the markers already in the text rather than assumed to be
     * the file being compiled: by the time a nested @include or a @section inside
     * a partial is seen, the offset sits in text that another file contributed.
     *
     * @param int $offset
     * @return array{0: string, 1: int}
     */
    private static function positionOf(int $offset): array
    {
        $line  = self::lineAt($offset);
        $found = self::sourceOf(substr(self::$view, 0, $offset), $line);

        return $found ? [$found['file'], $found['line']] : [self::$view_path, $line];
    }

    /**
     * A marker handing the text back to whatever file an offset belongs to.
     *
     * @param int $offset
     * @return string
     */
    private static function markerAt(int $offset): string
    {
        [$file, $line] = self::positionOf($offset);

        return self::marker($file, $line);
    }

    /**
     * Which template file and line a line of compiled code came from.
     *
     * The nearest marker at or above the line names the file and the line its
     * own text started on; the lines between are counted on. Only exact while the
     * compiled text keeps the template's line breaks - which is why a debug
     * compile skips minify.
     *
     * @param string $compiled The text handed to eval(), or a cache file's contents.
     * @param int    $line     1-based line within it.
     * @return array{file: string, line: int}|null
     */
    public static function sourceOf(string $compiled, int $line): ?array
    {
        if (!preg_match_all('#<\?php /\*\#zf:(.+?):(\d+)\*/ \?>#', $compiled, $markers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return null;

        $found = null;

        foreach ($markers as $marker) {
            $offset = $marker[0][1];
            $at     = substr_count($compiled, "\n", 0, $offset) + 1;
            if ($at > $line) break;

            # A marker on the asked-for line only counts when nothing but other
            # markers precede it there: text before it belongs to the previous file,
            # and a line number cannot say which side of the marker the error was.
            if ($at === $line) {
                $lineStart = (int) strrpos(substr($compiled, 0, $offset), "\n") + 1;
                $before    = preg_replace('#<\?php /\*\#zf:.+?\*/ \?>#', '', substr($compiled, $lineStart, $offset - $lineStart));
                if (trim($before) !== '') continue;
            }

            # `at` is the compiled line the governing marker sits on - where this file's
            # text began - so a caller can ask what came just before it.
            $found = ['file' => $marker[1][0], 'line' => (int) $marker[2][0] + ($line - $at), 'at' => $at];
        }

        if ($found && !str_starts_with($found['file'], '/') && !preg_match('#^[A-Za-z]:/#', $found['file']))
            $found['file'] = str_replace('\\', '/', BASE_PATH) . '/' . $found['file'];

        return $found;
    }

    /**
     * Where a view name lives on disk.
     *
     * Three candidates, in order: the configured view directory, a module, then
     * the project root - which is how module views (blog.views.client.pages.index)
     * and absolute names resolve. The last candidate is returned even when it does
     * not exist, so the caller reports the path it was actually looking for.
     *
     * @param string $view_name
     * @return string
     */
    private static function resolveViewPath(string $view_name): string
    {
        $path = self::$config['dir'] . '/' . self::parseViewName($view_name);
        if (!is_file($path)) $path = base_path('modules/' . self::parseViewName($view_name));
        if (!is_file($path)) $path = base_path(self::parseViewName($view_name));

        return $path;
    }

    public static function parseIncludes(): void
    {
        for ($depth = 0; $depth < self::MAX_INCLUDE_DEPTH; $depth++) {
            $before = self::$view;

            self::$view = preg_replace_callback('/@include\(\'(.*?)\'\)/', function ($viewName) {
                # Same resolution as any other view, so @include('partials.header')
                # finds the file wherever view('partials.header') would.
                $path                  = self::resolveViewPath($viewName[1][0]);
                self::$compiledFiles[] = $path;

                if (!is_file($path)) throw new \RuntimeException('View: @include(\'' . $viewName[1][0] . '\') in `' . self::$view_name . '` - no such view (' . $path . ').');

                # Strip the partial's own comments as it comes in: parse() already
                # ran parseComments over the parent, and this text arrives after.
                # Bracketed by markers: the partial's text starts at its line 1, and
                # what follows is the parent again, on the line the directive sat on.
                return self::marker($path, 1) . self::stripComments(file_get_contents($path)) . self::markerAt($viewName[0][1]);
            }, self::$view, -1, $count, PREG_OFFSET_CAPTURE);

            if (self::$view === $before) return;
        }

        throw new \RuntimeException('View: @include nested deeper than ' . self::MAX_INCLUDE_DEPTH . ' levels in `' . self::$view_name . '` - most likely a circular include.');
    }

    /**
     * Parse @extends directive with dynamic expression support.
     * Calls compile() so the parent layout is resolved without execution.
     *
     * Static extends are cacheable. Dynamic extends (@extends($var))
     * mark the view as uncacheable since the layout depends on runtime data.
     *
     * Examples:
     *   @extends('app.main')          - static name (cacheable)
     *   @extends('app.' . $layout)    - dynamic expression (not cacheable)
     *   @extends($layoutName)         - fully dynamic (not cacheable)
     */
    public static function parseExtends(): void
    {
        self::$view = preg_replace_callback('/@extends\(([^)]+)\)/', function ($match) {
            $expression = trim($match[1][0]);

            # The layout arrives with its own markers; this one hands the text back
            # to the child for whatever follows the directive.
            $resume = self::markerAt($match[0][1]);

            if (preg_match("/^'([^']+)'$/", $expression, $literal)) {
                $result     = self::compile($literal[1], self::$data, true);
                self::$data = $result['data'];
                return self::trimEnd($result['compiled']) . $resume;
            }

            self::$hasDynamicExtends = true;

            $resolvedName = (function () use ($expression) {
                extract(self::$data);
                return eval('return ' . $expression . ';');
            })();

            $result     = self::compile($resolvedName, self::$data, true);
            self::$data = $result['data'];
            return self::trimEnd($result['compiled']) . $resume;
        }, self::$view, -1, $count, PREG_OFFSET_CAPTURE);

        # What the page's file has around its sections, down to its last line break,
        # came out below </html>.
        if ($count) self::$view = self::trimEnd(self::$view);
    }

    /**
     * Without the line breaks at the end, and the markers between them that stood for
     * text which is gone.
     */
    private static function trimEnd(string $compiled): string
    {
        return preg_replace('~(?:\s++|<\?php /\*#zf:[^*]*+\*/ \?>)++$~D', '', $compiled) ?? $compiled;
    }

    /**
     * Parse @yield('name') and replace with stored section content.
     * Example: @yield('content')
     * With fallback: @yield('title', 'Default title')
     */
    public static function parseYields(): void
    {
        self::$view = preg_replace_callback(
            '/@yield\(\s*\'([^\']*)\'\s*(?:,\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*)?\)/s',
            function ($yield) {
                $name = $yield[1][0];

                if (isset(self::$sections[$name])) {
                    # The section's text came from another file; say so on the way in,
                    # and hand the text back to this file on the way out.
                    $from   = self::$sectionSources[$name] ?? null;
                    $resume = self::markerAt($yield[0][1]);

                    return ($from ? self::marker($from[0], $from[1]) : '') . self::$sections[$name] . $resume;
                }

                return isset($yield[2]) ? str_replace(["\\'", '\\\\'], ["'", '\\'], $yield[2][0]) : '';
            },
            self::$view,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );
    }

    /**
     * Parse @section directives (inline and block variants).
     *
     * Inline:  @section('title', 'My Page Title')
     * Block:   @section('content') ... @endsection
     */
    public static function parseSections(bool $isExtend = false): void
    {
        # A layout declares defaults; the page that extends it decides. Both were
        # written into the same array in order, and the layout is compiled second, so
        # `@section('title', 'Site')` in the layout overwrote the page's own title -
        # the wrong way round, and silently.
        $keep = fn(string $name) => $isExtend && isset(self::$sections[$name]);

        self::$view = preg_replace_callback(
            '/@section\(\s*\'([^\']*)\'\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*\)/',
            function ($sectionDetail) use ($keep) {
                if (!$keep($sectionDetail[1][0])) {
                    self::$sections[$sectionDetail[1][0]]       = str_replace(["\\'", '\\\\'], ["'", '\\'], $sectionDetail[2][0]);
                    self::$sectionSources[$sectionDetail[1][0]] = self::positionOf($sectionDetail[0][1]);
                }
                return '';
            },
            self::$view,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );

        self::$view = preg_replace_callback('/@section\(\'(.*?)\'\)(.*?)@endsection/s', function ($sectionName) use ($keep) {
            if (!$keep($sectionName[1][0])) {
                self::$sections[$sectionName[1][0]]       = $sectionName[2][0];
                self::$sectionSources[$sectionName[1][0]] = self::positionOf($sectionName[0][1]);
            }

            # The block is lifted out, so the lines after it move up; a marker puts the
            # rest of the file back on the line @endsection sat on.
            return self::markerAt($sectionName[0][1] + strlen($sectionName[0][0]) - 1);
        }, self::$view, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * Register a custom directive.
     * @param string $key
     * @param object $callback
     */
    public static function directive(string $key, $callback): void
    {
        self::$directives[$key] = $callback;
    }

    /**
     * Apply all registered custom directives.
     */
    public static function customDirectives(): void
    {
        foreach (self::$directives as $key => $callback) {
            self::$view = preg_replace_callback(
                # (?!\w): `@pages` is not the start of `@pagesdev`; (?<!\w): the `@pages` in
                # `x@pages.io` is an address, not a directive. Without the guards a
                # word that merely contained a directive name became that directive.
                '/(?<![A-Za-z0-9_])@' . $key . '(?![A-Za-z0-9_])(\(\'(.*?)\'\)|)/',
                fn($expression) => call_user_func($callback, $expression[2] ?? null),
                self::$view
            );
        }
    }

    /**
     * Parse @if / @elseif / @else / @endif with balanced parentheses.
     *
     * Example:
     *   @if($user)
     *   @elseif(count($items) > 0)
     *   @else
     *   @endif
     */
    public static function parseIfBlocks(): void
    {
        $matches = self::matchBalancedParentheses('if', self::$view);
        foreach (array_reverse($matches) as $match) self::$view = substr_replace(self::$view, '<?php if (' . $match['inner'] . '): ?>', $match['start'], $match['end'] - $match['start']);

        $matches = self::matchBalancedParentheses('elseif', self::$view);
        foreach (array_reverse($matches) as $match) self::$view = substr_replace(self::$view, '<?php elseif (' . $match['inner'] . '): ?>', $match['start'], $match['end'] - $match['start']);

        self::$view = preg_replace('/(?<![A-Za-z0-9_])@else(?![A-Za-z0-9_])/', '<?php else: ?>', self::$view);
        self::$view = preg_replace('/(?<![A-Za-z0-9_])@endif(?![A-Za-z0-9_])/', '<?php endif; ?>', self::$view);
    }

    /**
     * Parse @empty($var) ... @endempty.
     * Example: @empty($list) <p>No items.</p> @endempty
     */
    public static function parseEmpty(): void
    {
        self::$view = preg_replace_callback(
            '/@empty\((.*?)\)/',
            fn($expression) => '<?php if (empty(' . $expression[1] . ')): ?>',
            self::$view
        );
        self::$view = preg_replace('/(?<![A-Za-z0-9_])@endempty(?![A-Za-z0-9_])/', '<?php endif; ?>', self::$view);
    }

    /**
     * Parse @isset($var) ... @endisset.
     * Example: @isset($user) <p>{{ $user->name }}</p> @endisset
     */
    public static function parseIsset(): void
    {
        self::$view = preg_replace_callback(
            '/@isset\((.*?)\)/',
            fn($expression) => '<?php if (isset(' . $expression[1] . ')): ?>',
            self::$view
        );
        self::$view = preg_replace('/(?<![A-Za-z0-9_])@endisset(?![A-Za-z0-9_])/', '<?php endif; ?>', self::$view);
    }

    /**
     * Parse @forelse ... @empty ... @endforelse with balanced parentheses.
     *
     * Example:
     *   @forelse($users as $user)
     *     <p>{{ $user->name }}</p>
     *   @empty
     *     <p>No users found.</p>
     *   @endforelse
     */
    public static function parseForElse(): void
    {
        $matches = self::matchBalancedParentheses('forelse', self::$view);
        foreach (array_reverse($matches) as $match) {
            $data        = explode('as', $match['inner']);
            $array       = trim($data[0]);
            $replacement = '<?php if (isset(' . $array . ') && !empty(' . $array . ')): foreach(' . $match['inner'] . '): ?>';
            self::$view  = substr_replace(self::$view, $replacement, $match['start'], $match['end'] - $match['start']);
        }

        self::$view = preg_replace('/(?<![A-Za-z0-9_])@empty(?![A-Za-z0-9_])/', '<?php endforeach; else: ?>', self::$view);
        self::$view = preg_replace('/(?<![A-Za-z0-9_])@endforelse(?![A-Za-z0-9_])/', '<?php endif; ?>', self::$view);
    }

    /**
     * Parse @json($data) into json_encode output.
     * Example: @json($config) => {"key":"value"}
     */
    public static function parseJSON(): void
    {
        self::$view = preg_replace('/@json\((.*?)\)/', '<?=json_encode($1)?>', self::$view);
    }

    /**
     * Parse @dump($data) into var_dump output.
     * Example: @dump($user)
     */
    public static function parseDump(): void
    {
        self::$view = preg_replace('/@dump\((.*?)\)/', '<?php var_dump($1); ?>', self::$view);
    }

    /**
     * Parse @dd($data) into print_r output.
     * Example: @dd($config)
     */
    public static function parseDd(): void
    {
        self::$view = preg_replace('/@dd\((.*?)\)/', '<?php print_r($1); ?>', self::$view);
    }
}
