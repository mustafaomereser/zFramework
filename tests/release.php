<?php

/**
 * php terminal tests run release
 *
 * What a release leaves out: exactly what .gitignore names, and not a file more.
 */

$class   = new ReflectionClass(\zFramework\Kernel\Modules\Release::class);
$ignored = $class->getProperty('ignored');
$asked   = $class->getMethod('isIgnored');
$before  = $ignored->getValue();
Test::cleanup(fn() => $ignored->setValue(null, $before));

$out = fn(string $path): bool => $asked->invoke(null, BASE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));

test('a pattern is a name or a path, never a piece of one', function () use ($ignored, $out) {
    $ignored->setValue(null, ['rr', 'rr.exe', 'error_logs', 'zFramework/storage', '/config/crypt.php', 'cache/', 'plan-*.md', 'public_html/**/tmp', '!keep.md']);

    foreach (['rr', 'rr.exe', 'error_logs/a.html', 'zFramework/storage/views/a.php', 'config/crypt.php', 'App/cache/x.php', 'plan-a.md', 'public_html/a/tmp/x.jpg'] as $path)
        truthy($out($path), "$path is ignored");

    foreach (['zFramework/modules/error_handlers/handle.php', 'resource/views/errors/app/404.php', 'App/Services/ErrorLog.php', 'App/storage/a.php', 'modules/x/config/crypt.php', 'keep.md', 'App/cached.php'] as $path)
        falsy($out($path), "$path belongs in the release");
});
