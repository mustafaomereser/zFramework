<?php

/**
 * php terminal tests run migrate-create [--db=local]
 *
 * `db migrate` on MySQL and PostgreSQL, through the real command: a new table is one
 * statement, what cannot be created that way still says which column is wrong, and a
 * later change reaches the table without touching its rows. PostgreSQL joins when
 * connections.php has a pgsql: entry or ZF_PGSQL_TEST says where one is.
 *
 * A child process gets a connection list of its own, on a scratch database.
 */

$servers = [];
foreach ((include BASE_PATH . '/database/connections.php') as $name => $entry) {
    $driver = strtok((string) $entry[0], ':');
    if ($name === Test::db() || $driver === 'pgsql') $servers[$driver] ??= [$entry[0], $entry[1], $entry[2] ?? null];
}
if (!isset($servers['pgsql']) && ($env = getenv('ZF_PGSQL_TEST'))) $servers['pgsql'] = array_pad(explode('|', $env, 3), 3, '');

$scratch = 'zf_test_create_db';
$folder  = 'zftestcreate';
$dir     = BASE_PATH . "/database/migrations/$folder";
$runner  = tempnam(sys_get_temp_dir(), 'zfcreate');
@mkdir($dir, 0777, true);
Test::cleanup(function () use ($dir, $runner, $scratch) {
    rrmdir($dir);
    @unlink($runner);
    @unlink("$runner.in");
    foreach (glob(FRAMEWORK_PATH . "/storage/db/$scratch*") ?: [] as $cache) is_dir($cache) ? rrmdir($cache) : @unlink($cache);
});

foreach (['mysql', 'pgsql'] as $driver) {
    if (!isset($servers[$driver]) || !in_array($driver, \PDO::getAvailableDrivers(), true)) {
        test("[$driver] db migrate", fn() => skip("no $driver connection"));
        continue;
    }

    [$dsn, $user, $pass] = $servers[$driver];
    $pg    = $driver === 'pgsql';
    $at    = fn(string $database) => preg_replace('/dbname=[^;]*/', "dbname=$database", $dsn);
    $admin = null;

    try {
        $admin = new \PDO($pg ? $at('postgres') : $dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 2]);
        $admin->exec("DROP DATABASE IF EXISTS $scratch");
        $admin->exec("CREATE DATABASE $scratch");
    } catch (\Throwable $e) {
        test("[$driver] db migrate", fn() => skip('no server: ' . $e->getMessage()));
        continue;
    }

    $connection = var_export([$at($scratch), $user, $pass], true);
    $open       = fn() => new \PDO($at($scratch), $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);

    $terminal = function (string $command, string $answers = '') use ($runner, $connection) {
        file_put_contents($runner, "<?php\ndefine('BASE_PATH', " . var_export(BASE_PATH, true) . ");\ninclude BASE_PATH . '/zFramework/bootstrap.php';\n\$GLOBALS['databases']['connections'] = ['zf_create' => $connection];\nzFramework\\Run::includer(FRAMEWORK_PATH . '/modules', false);\nzFramework\\Run::includer(FRAMEWORK_PATH . '/modules/error_handlers/loader.php');\nzFramework\\Kernel\\Terminal::begin(\$argv);\n");
        file_put_contents("$runner.in", $answers);
        return preg_replace('/\e\[[\d;]*m/', '', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . " $command < " . escapeshellarg("$runner.in") . ' 2>&1'));
    };
    $migrate = fn(string $flags = '', string $answers = '') => $terminal("db migrate --path=$folder $flags", $answers);

    $declare = function (string $class, string $table, string $columns, string $more = '') use ($dir, $folder) {
        file_put_contents("$dir/$class.php", "<?php\nnamespace Database\\Migrations\\$folder;\n\nclass $class\n{\n    static \$table = '$table';\n    static \$db = 'zf_create';\n    $more\n    public static function columns()\n    {\n        return $columns;\n    }\n}\n");
        touch("$dir/$class.php", time() + 5); # newer than the run before, whatever the clock's resolution
    };

    $clear = function () use ($dir, $admin, $scratch) {
        foreach (glob("$dir/*.php") as $file) unlink($file);
        foreach (glob(FRAMEWORK_PATH . "/storage/db/$scratch*") ?: [] as $cache) is_dir($cache) ? rrmdir($cache) : @unlink($cache);
        $admin->exec("DROP DATABASE IF EXISTS $scratch");
        $admin->exec("CREATE DATABASE $scratch");
    };

    # column => [type, nullable, default] and index => columns, said alike for both.
    $columns = fn($db, string $table) => array_column($db->query($pg
        ? "SELECT column_name AS n, data_type AS t, is_nullable AS e, column_default AS d FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = '$table' ORDER BY ordinal_position"
        : "SELECT COLUMN_NAME AS n, COLUMN_TYPE AS t, IS_NULLABLE AS e, COLUMN_DEFAULT AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' ORDER BY ORDINAL_POSITION")->fetchAll(), null, 'n');
    $indexes = function ($db, string $table) use ($pg) {
        $found = [];
        if ($pg) foreach ($db->query("SELECT indexname, indexdef FROM pg_indexes WHERE tablename = '$table' AND indexname NOT LIKE '%_pkey'")->fetchAll() as $row)
            $found[$row['indexname']] = (str_contains($row['indexdef'], 'UNIQUE') ? 'unique ' : '') . preg_replace('/^.*USING \w+ /', '', $row['indexdef']);
        else foreach ($db->query("SHOW INDEX FROM $table")->fetchAll() as $row) if ($row['Key_name'] !== 'PRIMARY')
            $found[$row['Key_name']] = isset($found[$row['Key_name']]) ? rtrim($found[$row['Key_name']], ')') . ", {$row['Column_name']})" : ($row['Non_unique'] ? '' : 'unique ') . "({$row['Column_name']})";
        ksort($found);
        return $found;
    };
    $index = fn(string $table, string $name) => $pg ? "{$table}_$name" : $name;

    $every = "[
        'id' => ['primary'], 'a_varchar' => ['varchar:80', 'required'], 'a_char' => ['char:5', 'nullable'], 'a_text' => ['text', 'nullable'],
        'a_longtext' => ['longtext', 'nullable'], 'a_json' => ['json', 'nullable'], 'a_uuid' => ['uuid', 'nullable'], 'a_int' => ['int', 'default:7'],
        'a_bigint' => ['bigint', 'nullable'], 'a_smallint' => ['smallint', 'nullable'], 'a_tinyint' => ['tinyint', 'nullable'], 'a_bool' => ['bool', 'default:1', 'required'],
        'a_decimal' => ['decimal', 'nullable'], 'a_float' => ['float', 'nullable'], 'a_real' => ['real', 'nullable'], 'a_date' => ['date', 'nullable'],
        'a_datetime' => ['datetime', 'nullable'], 'a_time' => ['time', 'nullable'], 'a_quote' => ['varchar:20', \"default:O'Reilly\"],
        'email' => ['varchar:50', 'nullable', 'unique:email'], 'x' => ['int', 'nullable', 'index:pair'], 'y' => ['int', 'nullable', 'index:pair'],
        'timestamps', 'softDelete']";

    test("[$driver] every type, flag and index, in one go; then up to date", function () use ($clear, $declare, $migrate, $open, $columns, $indexes, $index, $every, $pg) {
        $clear();
        $declare('Every', 'every_type', $every);
        $out = $migrate();
        falsy((bool) preg_match('/error|FAILED|ERR:/i', $out), $out);
        falsy(str_contains($out, 'table_initilazing'), 'one CREATE TABLE, not a column at a time');

        $db   = $open();
        $have = $columns($db, 'every_type');
        same(25, count($have));
        same('NO', $have['a_varchar']['e']);
        same('YES', $have['a_text']['e']);
        same([$index('every_type', 'idx_pair') => '(x, y)', $index('every_type', 'unique_email') => 'unique (email)'], $indexes($db, 'every_type'));

        $db->exec("INSERT INTO every_type (a_varchar, a_real, a_json) VALUES ('v', 123456.789, '{\"a\":1}')");
        $row = $db->query('SELECT * FROM every_type')->fetch();
        same([1, 7, 1, "O'Reilly"], [(int) $row['id'], (int) $row['a_int'], (int) $row['a_bool'], $row['a_quote']]);
        same(123456.789, (float) $row['a_real'], 'a real keeps its digits');
        truthy($row['created_at'] !== null && $row['deleted_at'] === null);

        touch(glob(BASE_PATH . '/database/migrations/zftestcreate/*.php')[0], time() - 60);
        contains('up to date', $migrate());
    });

    test("[$driver] onupdate keeps the column current", function () use ($open) {
        $db = $open();
        $db->exec("UPDATE every_type SET updated_at = '2001-01-01 00:00:00', created_at = '2001-01-01 00:00:00'");
        $db->exec("UPDATE every_type SET a_int = 8");
        $row = $db->query('SELECT * FROM every_type')->fetch();
        falsy(str_starts_with($row['updated_at'], '2001'), $row['updated_at']);
        truthy(str_starts_with($row['created_at'], '2001'));
    });

    test("[$driver] a changed migration changes the table and keeps its rows", function () use ($clear, $declare, $migrate, $open, $columns, $indexes, $index, $pg) {
        $clear();
        $declare('Change', 'changing', "['id' => ['primary'], 'name' => ['varchar:20', 'required', 'default:x', 'index'], 'n' => ['int', 'default:3'], 'gone' => ['int', 'nullable'], 'seen' => ['datetime', 'default:CURRENT_TIMESTAMP', 'onupdate']]");
        $migrate();
        $db = $open();
        $db->exec("INSERT INTO changing (name, n) VALUES ('kept', 5)");
        unset($db);

        $declare('Change', 'changing', "['id' => ['bigint', 'primary'], 'name' => ['varchar:90', 'unique'], 'n' => ['varchar:10', 'default:9'], 'fresh' => ['int', 'default:4'], 'seen' => ['datetime', 'nullable']]");
        $out = $migrate('--no-ask');
        falsy((bool) preg_match('/error|FAILED|ERR:/i', $out), $out);

        $db   = $open();
        $have = $columns($db, 'changing');
        same(['id', 'name', 'n', 'seen', 'fresh'], array_values(array_intersect(['id', 'name', 'n', 'seen', 'fresh', 'gone'], array_keys($have))));
        contains($pg ? 'bigint' : 'bigint', $have['id']['t']);
        same('YES', $have['name']['e'], 'no longer required');
        truthy(in_array($have['name']['d'], [null, 'NULL'], true), 'and no longer with a default: ' . var_export($have['name']['d'], true));
        same([$index('changing', 'unique_name') => 'unique (name)'], $indexes($db, 'changing'));

        $row = $db->query('SELECT * FROM changing')->fetch();
        same([1, 'kept', '5', 4], [(int) $row['id'], $row['name'], (string) $row['n'], (int) $row['fresh']]);
        $db->exec("UPDATE changing SET seen = '2001-01-01 00:00:00'");
        $db->exec('UPDATE changing SET fresh = 5');
        truthy(str_starts_with($db->query('SELECT seen FROM changing')->fetchColumn(), '2001'), 'onupdate is gone with its flag');
        $db->exec("INSERT INTO changing (name) VALUES ('second')");
        same(2, (int) $db->query('SELECT MAX(id) FROM changing')->fetchColumn(), 'the key still counts');
    });

    test("[$driver] a column taken out is dropped on a yes, and kept without one", function () use ($clear, $declare, $migrate, $open, $columns, $dir) {
        $clear();
        $declare('Ask', 'asking', "['id' => ['primary'], 'name' => ['varchar:20'], 'optional' => ['int', 'nullable'], 'needed' => ['varchar:20', 'required']]");
        $migrate();
        $open()->exec("INSERT INTO asking (name, needed) VALUES ('kept', 'data')");
        $all = ['id', 'name', 'optional', 'needed'];

        # Nothing typed, then a no: the column stays, and so does what is in it.
        foreach (['', "N\n"] as $answer) {
            $declare('Ask', 'asking', "['id' => ['primary'], 'name' => ['varchar:20']]");
            $out = $migrate('', $answer);
            same($all, array_keys($columns($open(), 'asking')), $out);
            contains('`optional`, `needed`', $out);
            contains('`needed`: NOT NULL without a default', $out);
            same('data', $open()->query('SELECT needed FROM asking')->fetchColumn());
        }

        # Up to date by now: it is said again, not asked again.
        touch("$dir/Ask.php", time() - 60);
        $out = $migrate('', "Y\n");
        contains('is up to date', $out);
        contains('--no-ask', $out);
        same($all, array_keys($columns($open(), 'asking')), $out);

        $declare('Ask', 'asking', "['id' => ['primary'], 'name' => ['varchar:20'], 'needed' => ['varchar:20', 'required']]");
        $out = $migrate('', "Y\n");
        same(['id', 'name', 'needed'], array_keys($columns($open(), 'asking')), $out);

        $declare('Ask', 'asking', "['id' => ['primary'], 'name' => ['varchar:20']]");
        $migrate();
        touch("$dir/Ask.php", time() - 60);
        $out = $migrate('--no-ask');
        contains('is up to date', $out);
        same(['id', 'name'], array_keys($columns($open(), 'asking')), $out);
        same('kept', $open()->query('SELECT name FROM asking')->fetchColumn());
    });

    test("[$driver] a pipe nobody writes to is not waited for", function () use ($clear, $declare, $migrate, $open, $columns, $runner, $folder) {
        $clear();
        $declare('Pipe', 'piped', "['id' => ['primary'], 'old' => ['int', 'nullable']]");
        $migrate();
        $declare('Pipe', 'piped', "['id' => ['primary']]");

        $started = microtime(true);
        $process = proc_open([PHP_BINARY, $runner, 'db', 'migrate', "--path=$folder"], [['pipe', 'r'], ['file', "$runner.out", 'w'], ['file', "$runner.out", 'a']], $pipes);
        while (proc_get_status($process)['running'] && microtime(true) - $started < 20) usleep(50000);
        $waited = proc_get_status($process)['running'];
        if ($waited) proc_terminate($process);
        fclose($pipes[0]);
        proc_close($process);
        $out = (string) file_get_contents("$runner.out");
        @unlink("$runner.out");

        falsy($waited, $out);
        contains('kept', $out);
        same(['id', 'old'], array_keys($columns($open(), 'piped')), $out);
    });

    test("[$driver] two migrations of one table do not call each other's columns their own to drop", function () use ($clear, $declare, $migrate, $open, $columns) {
        $clear();
        $declare('ShareA', 'shared', "['id' => ['primary'], 'a' => ['int', 'nullable']]");
        $declare('ShareB', 'shared', "['b' => ['int', 'nullable']]");
        $migrate();
        $out = $migrate('--force --no-ask');
        $have = array_keys($columns($open(), 'shared'));
        sort($have);
        same(['a', 'b', 'id'], $have, $out);
    });

    test("[$driver] an index that is there as declared is left alone", function () use ($clear, $declare, $migrate, $open, $indexes, $index) {
        $clear();
        $table = fn(string $more) => "['id' => ['primary'], 'a' => ['int', 'index:pair'], 'b' => ['int', 'index:pair'], 'c' => ['varchar:20', 'unique'], 'd' => ['text', 'fulltext:words'], 'e' => ['int', 'index']$more]";
        $declare('Same', 'same_index', $table(''));
        $migrate();
        $before = $indexes($open(), 'same_index');

        $out = $migrate('--force');
        same($before, $indexes($open(), 'same_index'), $out);
        falsy(str_contains($out, 'index key'), $out);

        # One of them changes: it alone is built again.
        $declare('Same', 'same_index', str_replace("'e' => ['int', 'index']", "'e' => ['int', 'index:pair']", $table(", 'f' => ['int', 'index']")));
        $out  = $migrate();
        $have = $indexes($open(), 'same_index');
        same('(a, b, e)', $have[$index('same_index', 'idx_pair')] ?? null, $out . json_encode($have));
        same('(f)', $have[$index('same_index', 'idx_f')] ?? null, json_encode($have));
        falsy(isset($have[$index('same_index', 'idx_e')]), json_encode($have));
        falsy(str_contains($out, 'unique_c') || str_contains($out, 'fulltext_words'), $out);
    });

    test("[$driver] the same index name on two tables is two indexes", function () use ($clear, $declare, $migrate, $open, $indexes) {
        $clear();
        $declare('One', 'first_table', "['id' => ['primary'], 'email' => ['varchar:50', 'unique'], 'user_id' => ['int', 'index']]");
        $declare('Two', 'second_table', "['id' => ['primary'], 'email' => ['varchar:50', 'unique'], 'user_id' => ['int', 'index']]");
        $out = $migrate();
        falsy(str_contains($out, 'ERR'), $out);
        $db = $open();
        same(['(user_id)', 'unique (email)'], array_values($indexes($db, 'first_table')));
        same(['(user_id)', 'unique (email)'], array_values($indexes($db, 'second_table')));
    });

    test("[$driver] a table declared with capitals keeps its rows on the next migrate", function () use ($clear, $declare, $migrate, $open) {
        $clear();
        $declare('Caps', 'MixedCase', "['id' => ['primary'], 'Name' => ['varchar:20', 'index']]");
        $out = $migrate();
        falsy((bool) preg_match('/FAILED|ERR:/', $out), $out);
        $db = $open();
        $db->exec("INSERT INTO MixedCase (Name) VALUES ('kept')");
        unset($db);
        $declare('Caps', 'MixedCase', "['id' => ['primary'], 'Name' => ['varchar:30', 'index']]");
        $out = $migrate();
        same('kept', $open()->query('SELECT Name FROM MixedCase')->fetchColumn(), $out);
    });

    test("[$driver] a definition the server refuses names its column, and the rest are there", function () use ($clear, $declare, $migrate, $open, $columns) {
        $clear();
        $declare('Wrong', 'has_wrong', "['id' => ['primary'], 'good' => ['int'], 'bad' => ['int', 'default:abc'], 'later' => ['varchar:10', 'index']]");
        $out = $migrate();
        contains('Unkown Error', $out);
        same(['good', 'id', 'later'], (function ($names) {
            sort($names);
            return $names;
        })(array_keys($columns($open(), 'has_wrong'))));
    });

    test("[$driver] --fresh starts over, and the seeder of a new table runs", function () use ($clear, $declare, $migrate, $open) {
        $clear();
        $seeder = "public static function oncreateSeeder(\$db = null) { (new \\zFramework\\Core\\Facades\\DB(\$db))->table('seeded')->insert(['name' => 'seed']); }";
        $declare('Seeded', 'seeded', "['id' => ['primary'], 'name' => ['varchar:20']]", $seeder);
        $migrate();
        $open()->exec("INSERT INTO seeded (name) VALUES ('mine')");
        same(2, (int) $open()->query('SELECT COUNT(*) FROM seeded')->fetchColumn());
        $migrate();
        same(2, (int) $open()->query('SELECT COUNT(*) FROM seeded')->fetchColumn());
        $migrate('--fresh');
        same(['seed'], $open()->query('SELECT name FROM seeded')->fetchAll(\PDO::FETCH_COLUMN));
    });

    test("[$driver] fulltext and suggested indexes", function () use ($clear, $declare, $migrate, $open, $indexes, $index) {
        $clear();
        $declare('Text', 'texts', "['id' => ['primary'], 'title' => ['varchar:50', 'fulltext:both'], 'body' => ['text', 'fulltext:both'], 'a' => ['int'], 'b' => ['int']]", "static \$suggested_indexes = ['texts_b_a' => ['b', 'a']];");
        $out = $migrate();
        falsy(str_contains($out, 'ERR'), $out);
        $have = $indexes($open(), 'texts');
        same('(b, a)', $have[$index('texts', 'idx_texts_b_a')] ?? null, json_encode($have));
        truthy(isset($have[$index('texts', 'fulltext_both')]), json_encode($have));
    });

    if ($pg) test('[pgsql] db diff --prune drops what has no migration; backup says whose job it is', function () use ($clear, $declare, $migrate, $terminal, $open, $columns) {
        $clear();
        $declare('Keep', 'keep_me', "['id' => ['primary'], 'name' => ['varchar:20']]");
        $migrate();
        $db = $open();
        foreach ([
            'ALTER TABLE keep_me ADD "Legacy" INT',
            "INSERT INTO keep_me (name) VALUES ('stays')",
            'CREATE TABLE gone (id INT PRIMARY KEY)',
            'CREATE TABLE a_parent (id INT PRIMARY KEY)',
            'CREATE TABLE b_child (id INT PRIMARY KEY, parent_id INT REFERENCES a_parent (id))',
            'CREATE VIEW a_view AS SELECT id FROM keep_me',
        ] as $sql) $db->exec($sql);

        $out = $terminal('db diff --prune', "Y\nY\n");
        same(['a_view', 'keep_me'], $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN), $out);
        same(['id', 'name'], array_keys($columns($db, 'keep_me')), $out);
        same('stays', $db->query('SELECT name FROM keep_me')->fetchColumn());

        contains('pg_dump', $terminal('db backup'));
    });

    Test::cleanup(function () use ($admin, $scratch) {
        $admin->exec("DROP DATABASE IF EXISTS $scratch");
    });
}
