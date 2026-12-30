<?php

namespace zFramework\Core;

/**
 * What a request needs to know about the file `php terminal build` wrote.
 *
 * The build is the framework's own files every request loads, in one: beside it, in
 * `<version>.map.php`, is what it was made from. The map is read while debug is on and
 * when something has to be reported, never on a production request that works.
 */
class Build
{
    /**
     * Where the build of this version is. The version is in the name, so one left
     * over from another version is never picked up.
     *
     * @param string $suffix
     * @return string
     */
    public static function path(string $suffix = '.php'): string
    {
        return FRAMEWORK_PATH . '/build/' . FRAMEWORK_VERSION . $suffix;
    }

    /**
     * What identifies a source file: its text, whatever the line endings a deploy
     * gave it. A directory is the list of what is in it.
     *
     * @param string $path
     * @return string|null
     */
    public static function fingerprint(string $path): ?string
    {
        if (is_dir($path)) return md5(implode("\n", scandir($path)));

        $content = @file_get_contents($path);
        return $content === false ? null : md5(str_replace("\r", '', $content));
    }

    /**
     * Whether the build still says what its sources say.
     *
     * @return bool
     */
    public static function fresh(): bool
    {
        foreach (self::map()['sources'] ?? [] as $source => $fingerprint)
            if (self::fingerprint(self::locate($source)) !== $fingerprint) return false;

        return isset($fingerprint);
    }

    /**
     * The file and line a place in the build came from; any other place unchanged.
     *
     * @param string $file
     * @param int    $line
     * @return array{0: string, 1: int}
     */
    public static function source(string $file, int $line): array
    {
        if (str_replace('\\', '/', $file) !== str_replace('\\', '/', self::path())) return [$file, $line];

        $from = null;
        foreach (self::map()['lines'] ?? [] as $start => $source) {
            if ($start > $line) break;
            $from = [self::locate($source), $line - $start + 1];
        }

        return $from ?? [$file, $line];
    }

    /**
     * The map, when it belongs to the build beside it: the two are uploaded as two
     * files, and lines looked up in the map of another build would name wrong places.
     *
     * @return array
     */
    private static function map(): array
    {
        $map = @include self::path('.map.php');
        if (!is_array($map)) return [];

        $head = (string) @file_get_contents(self::path(), false, null, 0, 80);
        return str_contains($head, "build $map[id] ") ? $map : [];
    }

    /**
     * Sources are kept relative: the framework may be anywhere, and so may the copy
     * of the project this was built in.
     */
    private static function locate(string $source): string
    {
        return str_starts_with($source, 'zFramework/') ? FRAMEWORK_PATH . substr($source, 10) : BASE_PATH . "/$source";
    }
}
