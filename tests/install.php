<?php

/**
 * php terminal tests run install
 *
 * The commands of a new installation, in a project of its own: the framework, the
 * shipped config and nothing else, so config/crypt.php is not there.
 */

$project = str_replace('\\', '/', sys_get_temp_dir()) . '/zf_test_install_' . getmypid();
Test::cleanup(fn() => rrmdir($project));

$copy = function (string $from, string $to) use (&$copy) {
    if (!is_dir($from)) return copy($from, $to);
    mkdir($to, 0777, true);
    foreach (array_diff(scandir($from), ['.', '..', 'vendor', 'storage', 'build', 'crypt.php']) as $item) $copy("$from/$item", "$to/$item");
};
foreach (['zFramework', 'config', 'terminal'] as $item) {
    if (!is_dir($project)) mkdir($project);
    $copy(BASE_PATH . "/$item", "$project/$item");
}
mkdir("$project/zFramework/vendor");
file_put_contents("$project/zFramework/vendor/autoload.php", '<?php return require ' . var_export(FRAMEWORK_PATH . '/vendor/autoload.php', true) . ';');

# Port 1: nothing listens there, and no command below can reach a real database.
mkdir("$project/database");
file_put_contents("$project/database/connections.php", "<?php return ['local' => ['mysql:host=127.0.0.1;port=1;dbname=zf_test', 'root', '', 'options' => [[PDO::ATTR_TIMEOUT, 1]]]];");

# The script by its full path and the folder given to proc_open(): `cd` does not change the
# drive on Windows, and the commands below then ran in this project, on its database.
$run = function (string $command) use ($project): string {
    $process = proc_open(array_merge([PHP_BINARY, "$project/terminal"], explode(' ', $command)), [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $project);
    fclose($pipes[0]);
    $answer = stream_get_contents($pipes[1]);
    proc_close($process);
    return $answer;
};

test('make writes migrations and seeders where db migrate and db seed look', function () use ($run, $project) {
    $run('make migration Notes --table=notes');
    $run('make migration Notes --table=notes --module=shop');
    $run('make seeder NoteSeeder');

    # scandir() and not is_file(): Windows would find Database/Migrations too.
    truthy(in_array('database', scandir($project), true));
    same(['.', '..', 'connections.php', 'migrations', 'seeders'], scandir("$project/database"));
    truthy(in_array('migrations', scandir("$project/modules/Shop"), true));
    contains('namespace Database\Migrations;', file_get_contents("$project/database/migrations/Notes.php"));
    contains('namespace modules\Shop\Migrations;', file_get_contents("$project/modules/Shop/migrations/Notes.php"));
    truthy(is_file("$project/database/seeders/NoteSeeder.php"));
});

test('security key creates the key of a new installation, and leaves it alone after that', function () use ($run, $project) {
    contains('created', $run('security key'));
    $key = include "$project/config/crypt.php";
    same([30, 30], [strlen($key['key']), strlen($key['salt'])]);

    contains('already', $run('security key'));
    same($key, include "$project/config/crypt.php");
});

test('a database that is not there is named without warnings around it', function () use ($run) {
    $answer = $run('db migrate');
    contains('SQLSTATE[HY000] [2002]', $answer);
    falsy(str_contains($answer, 'Warning'), $answer);
});
