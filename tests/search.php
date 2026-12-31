<?php

/**
 * php terminal tests run search [--db=local]
 *
 * `fulltext` in a migration and DB::search() on it, through the real migrate
 * command. Runs on MySQL, MariaDB and PostgreSQL: --db picks the connection.
 */

use zFramework\Core\Facades\DB;

$testDb = Test::db();

try {
    $pdo = Test::pdo();
} catch (\Throwable $e) {
    test('database connection', fn() => skip("no database on `$testDb`: " . $e->getMessage()));
    return;
}

$pg     = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql';
$table  = Test::table('search');
$folder = 'zftestsearch';
$dir    = BASE_PATH . "/database/migrations/$folder";
@mkdir($dir, 0777, true);

# Keeps the project's own migrate record free of the probe table.
$forget = function () use ($pdo, $pg, $table, $testDb) {
    $db    = new DB($testDb);
    $name  = $pdo->query('SELECT ' . ($pg ? 'current_database()' : 'database()'))->fetchColumn();
    $file  = $db->cache_dir . "/$name/last-migrate.json";
    $state = json_decode((string) @file_get_contents($file), true);
    if (isset($state['tables'][$table])) {
        unset($state['tables'][$table]);
        file_put_contents($file, json_encode($state, JSON_UNESCAPED_UNICODE));
    }
    $db->forgetScheme();
};

Test::cleanup(function () use ($pdo, $table, $dir, $forget) {
    $pdo->exec("DROP TABLE IF EXISTS $table");
    rrmdir($dir);
    $forget();
});

$pdo->exec("DROP TABLE IF EXISTS $table");
$forget();

$migrate = function () use ($dir, $folder, $table, $testDb) {
    file_put_contents("$dir/Probe.php", "<?php\nnamespace Database\\Migrations\\$folder;\n\nclass Probe\n{\n    static \$charset = 'utf8mb4_general_ci';\n    static \$table = '$table';\n    static \$db = '$testDb';\n\n    public static function columns()\n    {\n        return ['id' => ['primary'], 'title' => ['varchar:200', 'fulltext:text'], 'body' => ['text', 'nullable', 'fulltext:text'], 'note' => ['varchar:50', 'nullable', 'fulltext']];\n    }\n}\n");
    touch("$dir/Probe.php", time() + 60);
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/terminal') . " db migrate --path=$folder --db=$testDb 2>&1";
    return preg_replace('/\e\[[\d;]*m/', '', (string) shell_exec($command));
};

$indexes = fn() => $pg
    ? $pdo->query("SELECT indexname FROM pg_indexes WHERE tablename = '$table' AND indexdef LIKE '%USING gin%' ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN)
    : $pdo->query("SELECT DISTINCT INDEX_NAME FROM information_schema.statistics WHERE table_schema = database() AND table_name = '$table' AND INDEX_TYPE = 'FULLTEXT' ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN);

$output = $migrate();
if ($indexes() === []) {
    test('migrate creates the fulltext indexes', fn() => truthy(false, $output));
    return;
}

$rows = [
    1 => ['Klima servis kaydı', 'Ali Yılmaz dış ünite gaz dolumu', null],
    2 => ['Kombi bakım', 'servis tamamlandı, Ayşe Öztürk', null],
    3 => ['Fatura 2026', 'ali@ornek.com adresine gönderildi', 'x1'],
    4 => ['The kettle', 'is on', null],
    5 => ['Buzdolabı', null, 'servis'],
];
$insert = $pdo->prepare("INSERT INTO $table (title, body, note) VALUES (?, ?, ?)");
foreach ($rows as $row) $insert->execute($row);

$found = function (?string $term, string|array $columns = ['title', 'body']) use ($testDb, $table) {
    return array_map(fn($row) => (int) $row['id'], (new DB($testDb))->table($table)->search($columns, $term)->orderBy(['id' => 'ASC'])->get());
};

test('migrate creates the fulltext indexes, and keeps them on a second run', function () use ($indexes, $migrate, $table) {
    # PostgreSQL names an index per schema, so the table's name is in it.
    $names = fn() => array_map(fn($name) => str_replace("{$table}_", '', $name), $indexes());
    same(['fulltext_note', 'fulltext_text'], $names());
    $output = $migrate();
    same(['fulltext_note', 'fulltext_text'], $names(), $output);
});

test('every word has to be there, in any column and any order', function () use ($found) {
    same([1, 2], $found('servis'));
    same([1], $found('yılmaz klima'));
    same([], $found('klima kombi'));
    same([5], $found('servis', 'note'), 'one column with its own index');
});

test('a word matches from its beginning', function () use ($found) {
    same([1, 2], $found('serv'));
    same([], $found('ervis'));
    same([2], $found('Öztü'), 'letters outside ascii');
});

test('short and common words do not hide the row', function () use ($found) {
    same([3], $found('ali@ornek.com'));
    same([4], $found('the kettle'));
    same([4], $found('kettle is on'));
});

test('what the visitor typed is never an operator', function () use ($found) {
    same([1, 2], $found('+servis* -('));
    same([1], $found('klima -servis'), 'a minus excludes nothing');
    foreach (['"', '(((', '@5', "'; --", '<>~*', '& | !', ':*'] as $term) truthy(is_array($found($term)), $term);
});

test('blank adds no condition, only symbols match nothing', function () use ($found) {
    same([1, 2, 3, 4, 5], $found('  '));
    same([1, 2, 3, 4, 5], $found(null));
    same([], $found('?!'));
});

test('it goes with where(), an OR and paginate()', function () use ($testDb, $table) {
    $db = fn() => (new DB($testDb))->table($table);
    same(1, count($db()->where('id', '>', 1)->search(['title', 'body'], 'servis')->get()));
    same(3, count($db()->where('id', 5)->search(['title', 'body'], 'servis', 'OR')->get()));

    $page = $db()->search(['title', 'body'], 'servis')->paginate(1);
    same(2, (int) $page['item_count']);
    same(1, count($page['items']));
});
