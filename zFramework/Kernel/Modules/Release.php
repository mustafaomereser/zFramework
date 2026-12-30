<?php

namespace zFramework\Kernel\Modules;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use zFramework\Core\Helpers\Assets;
use zFramework\Kernel\Terminal;
use ZipArchive;

class Release
{
    static $cache;
    static $ignored = ['.git/', 'README.md', '.gitignore', '.gitkeep'];

    public static function begin($methods)
    {
        global $storage_path;
        self::$cache = $storage_path . "/releases";

        if (!in_array(@Terminal::$commands[1], $methods)) return Terminal::text('[color=red]You must select in method list: ' . implode(', ', $methods) . '[/color]');
        self::ignoreList();
        self::{Terminal::$commands[1]}();
    }

    /**
     * Description: Make a release zip of changed files.
     * Usage: php terminal release make [--name=default] [--date=2024-01-01] [--minify]
     * @param --name={profile} (optional) release profile name, default: default
     * @param --date={Y-m-d}   (optional) include files modified after this date
     * @param --minify         (optional) minify css and js files in the zip
     */
    public static function make()
    {
        $start_time   = time();
        $release_name = Terminal::$parameters['--name'] ?? 'default';

        if (isset(Terminal::$parameters['--date'])) $release_date = strtotime(Terminal::$parameters['--date']);
        else $release_date = @json_decode(file_get_contents(self::$cache . "/$release_name.json") ?? '[]', true)['last'] ?? 0;

        if (!$release_date) {
            $key = array_key_first(array_filter(array_map(fn($ignore) => strstr($ignore, 'vendor') ? $ignore : false, self::$ignored)));
            unset(self::$ignored[$key]);
        }

        $files = [];
        foreach ((new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS))) as $file) {
            if (!$file->isFile()) continue;
            $path = $file->getPathname();
            if (self::isIgnored($path) || (($release_date == 0 ? false : $release_date > filemtime($path)))) continue;
            $files[] = $path;
        }

        $count = count($files);
        if (!$count) return Terminal::text("[color=red]Release: $release_name has nothing changes.[/color]");

        Terminal::text("[color=yellow]Release: $release_name has `$count` changes.[/color]\n");

        $zip = new ZipArchive();
        @mkdir(BASE_PATH . "/Releases/$release_name", 0777, true);
        if ($zip->open(BASE_PATH . "/Releases/$release_name/" . (!$release_date ? 'initial' : date('Y-m-d-H-i-s')) . ".zip", ZipArchive::CREATE) !== TRUE) die("Zip cannot open!");

        $minified = [];
        foreach ($files as $key => $path) {
            Terminal::bar($count, $key + 1);
            $file = str_replace([BASE_PATH . DIRECTORY_SEPARATOR, '/'], ['', DIRECTORY_SEPARATOR], $path);

            $addFromString = null;
            if (in_array('--minify', Terminal::$parameters) && !strstr($file, '.min.')) {
                $ext = @end(explode('.', $file));
                if (in_array($ext, ['css', 'js'])) {
                    $addFromString = Assets::{$ext . "Minify"}(file_get_contents($path));
                    $minified[]    = $file;
                }
            }

            $add = $addFromString ? $zip->addFromString($file, $addFromString) : $zip->addFile($path, $file);
            if (!$add) throw new \Exception("$file cannot add to zip.");
        }
        $zip->close();

        Terminal::text("\r[color=green]Released: $release_name.[/color]\033[K");
        if (count($minified)) Terminal::text("\n[color=yellow]Minified: \n" . implode("\n", $minified) . "[/color]");

        $elapsed_time = array_filter(secondsToHours(time() - $start_time), fn($val) => $val > 0);
        Terminal::text("[color=blue]Elapsed time: " . (!count($elapsed_time) ? "finished instantly" : implode(', ', array_map(fn($val, $key) => $val . $key, $elapsed_time, array_keys($elapsed_time)))) . "[/color]");

        if ($warning = Build::warning()) Terminal::text("[color=red]Take this release again: $warning. With debug off the server would go on running the old code.[/color]");

        file_put_contents2(self::$cache . "/$release_name.json", json_encode(['last' => time()], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Whether a file stays out of the release, read the way git reads .gitignore: a
     * pattern with a slash is a path from the root, one without is the name of a file
     * or a directory anywhere. A pattern used to match any path containing it - `rr`
     * kept every `error_handlers` and `errors` file out, and nothing said so.
     */
    private static function isIgnored($path)
    {
        $path  = substr(str_replace('\\', '/', $path), strlen(rtrim(str_replace('\\', '/', BASE_PATH), '/')) + 1);
        $names = explode('/', $path);

        foreach (self::$ignored as $pattern) {
            if ($pattern[0] === '!') continue;

            $rooted  = str_contains(rtrim($pattern, '/'), '/');
            $pattern = str_replace('**', '*', trim($pattern, '/'));
            $reached = '';
            foreach ($names as $name) {
                $reached .= ($reached === '' ? '' : '/') . $name;
                if (fnmatch($pattern, $rooted ? $reached : $name)) return true;
            }
        }

        return false;
    }

    private static function ignoreList()
    {
        $gitignore = BASE_PATH . '/.gitignore';
        if (!file_exists($gitignore)) return;

        foreach (file($gitignore, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            # Kept out of git, not out of a release: it is made here to be served there.
            if (trim($line, '/') === 'zFramework/build') continue;
            self::$ignored[] = $line;
        }
    }
}
