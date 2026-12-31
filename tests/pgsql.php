<?php

/**
 * php terminal tests run pgsql
 *
 * The whole query surface against a real PostgreSQL - the same ground
 * tests/db.php covers on MySQL, through Drivers/pgsql.php.
 *
 * Where the server comes from, in order:
 *   1. a connection in database/connections.php whose DSN starts with pgsql:
 *   2. the ZF_PGSQL_TEST env var - "pgsql:host=...;dbname=...|user|pass"
 * Neither present (or pdo_pgsql missing): one skip line, not failures.
 */

use zFramework\Core\Abstracts\Model;
use zFramework\Core\Facades\DB;

$key = null;
foreach ($GLOBALS['databases']['connections'] as $name => $connection)
    if (is_array($connection) && str_starts_with((string) $connection[0], 'pgsql:')) $key = $name;

if ($key === null && ($env = getenv('ZF_PGSQL_TEST'))) {
    [$dsn, $user, $pass] = array_pad(explode('|', $env, 3), 3, '');
    $GLOBALS['databases']['connections'][$key = 'zf_test_pgsql'] = [$dsn, $user, $pass];
}

if (!in_array('pgsql', \PDO::getAvailableDrivers(), true)) {
    test('postgresql', fn() => skip('pdo_pgsql is not loaded (php.ini: extension=pdo_pgsql)'));
    return;
}

if ($key === null) {
    test('postgresql', fn() => skip('no pgsql connection in connections.php and no ZF_PGSQL_TEST'));
    return;
}

try {
    $pdo = (new DB($key))->connection();
    if (!$pdo instanceof \PDO) throw new \Exception('connection() returned ' . var_export($pdo, true));
} catch (\Throwable $e) {
    test('postgresql', fn() => skip("`$key` did not connect: " . $e->getMessage()));
    return;
}

$GLOBALS['zf_pg_key'] = $key;

$users = Test::table('users');
$items = Test::table('items');
$uuid  = Test::table('uuid');

# A connection of the moment, not $pdo: a test below has the server close that one.
Test::cleanup(function () use ($key, $users, $items, $uuid) {
    $pdo = (new DB($key))->connection();
    foreach ([$items, $users, $uuid] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
    (new DB($GLOBALS['zf_pg_key']))->forgetScheme();
});

foreach ([$items, $users, $uuid] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$pdo->exec("CREATE TABLE $users (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, name VARCHAR(20), email VARCHAR(50))");
$pdo->exec("CREATE TABLE $items (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, user_id INT NULL, title VARCHAR(20), active SMALLINT NOT NULL DEFAULT 1, deleted_at TIMESTAMP NULL)");
$pdo->exec("CREATE TABLE $uuid (id CHAR(36) PRIMARY KEY, name VARCHAR(20))");
$pdo->exec("INSERT INTO $users (name, email) VALUES ('ali', 'ali@x.y'), ('veli', 'veli@x.y')");
$pdo->exec("INSERT INTO $items (user_id, title) VALUES (1, 'a'), (1, 'b'), (NULL, 'orphan'), (2, 'c')");
(new DB($key))->forgetScheme();

class ZfPgItem extends Model
{
    use \zFramework\Core\Traits\DB\softDelete;
    public function __construct()
    {
        $this->db    = $GLOBALS['zf_pg_key'];
        $this->table = Test::table('items');
        parent::__construct();
    }
    public function user($row)
    {
        return $this->belongsTo(ZfPgUser::class, $row['user_id']);
    }
}

class ZfPgUser extends Model
{
    public function __construct()
    {
        $this->db    = $GLOBALS['zf_pg_key'];
        $this->table = Test::table('users');
        parent::__construct();
    }
    public function items($row)
    {
        return $this->hasMany(ZfPgItem::class, $row['id'], 'user_id');
    }
}

class ZfPgUuid extends Model
{
    public function __construct()
    {
        $this->db    = $GLOBALS['zf_pg_key'];
        $this->table = Test::table('uuid');
        parent::__construct();
    }
}

test('the scheme cache reads tables, columns and primaries', function () use ($users) {
    $model = new ZfPgUser;
    contains('id', $model->columns());
    contains('email', $model->columns());
    same('id', $model->getPrimary());
});

test('select, where and count answer as on MySQL', function () {
    same(4, (new ZfPgItem)->count());
    same('a', (new ZfPgItem)->where('title', 'a')->first()['title'] ?? null);
    same(2, count((new ZfPgItem)->where('user_id', 1)->get()));
});

test('limit keeps its MySQL signature over OFFSET', function () {
    $rows = (new ZfPgItem)->orderBy(['id' => 'ASC'])->limit(2)->get();
    same(2, count($rows), 'limit(2) is two rows');
    same('a', $rows[0]['title']);

    $rows = (new ZfPgItem)->orderBy(['id' => 'ASC'])->limit(1, 2)->get();
    same(['b', 'orphan'], array_column($rows, 'title'), 'limit(1, 2) is offset 1, two rows');
});

test('insert returns the row in one round-trip (RETURNING)', function () {
    $row = (new ZfPgItem)->insert(['title' => 'ins', 'user_id' => 2]);
    same('ins', $row['title'] ?? null);
    truthy(($row['id'] ?? 0) > 4, 'the identity key came back');
    (new ZfPgItem)->where('title', 'ins')->delete();
});

test('insert returns the row on a non-serial primary key', function () {
    same('u', (new ZfPgUuid)->insert(['id' => '00000000-0000-0000-0000-000000000001', 'name' => 'u'])['name'] ?? null);
});

test('empty IN lists mean none / all', function () {
    same(0, count((new ZfPgItem)->whereIn('id', [])->get()));
    truthy(count((new ZfPgItem)->whereNotIn('id', [])->get()) >= 4);
});

test('whereIn at 400 values, having on an expression', function () {
    same(4, count((new ZfPgItem)->whereIn('id', range(1, 400))->get()));
    same(1, count((new ZfPgItem)->select('user_id, COUNT(*) as c')->groupBy(['user_id'])->having('COUNT(*)', '>', 1)->get()));
});

test('a null foreign key is no relation, eager included', function () {
    $rows   = (new ZfPgItem)->orderBy(['id' => 'ASC'])->with('user')->get();
    $orphan = array_values(array_filter($rows, fn($r) => $r['title'] === 'orphan'))[0];
    same(null, $orphan['user']);
    same('ali', $rows[0]['user']['name'] ?? null);
});

test('soft delete hides rows, update and paginate still work', function () {
    (new ZfPgItem)->where('title', 'c')->delete();
    falsy(in_array('c', array_column((new ZfPgItem)->get(), 'title'), true));

    same(1, (new ZfPgItem)->where('title', 'a')->update(['title' => 'a2']));

    $page = (new ZfPgItem)->orderBy(['id' => 'ASC'])->paginate(2);
    same(2, count($page['items']));
});

test('unique/exists run through a pgsql model', function () {
    $try = function (string $email) {
        try {
            \zFramework\Core\Validator::validate(['email' => $email], ['email' => ['unique:ZfPgUser;key:email']]);
            return 'passed';
        } catch (\zFramework\Core\ResponseSignal) {
            return 'failed';
        }
    };
    same('failed', $try('ali@x.y'));
    same('passed', $try('new@x.y'));
});

class ZfPgRole extends Model
{
    public function __construct()
    {
        $this->db    = $GLOBALS["zf_pg_key"];
        $this->table = Test::table("roles");
        parent::__construct();
    }
}

class ZfPgUserRel extends Model
{
    public function __construct()
    {
        $this->db    = $GLOBALS["zf_pg_key"];
        $this->table = Test::table("users");
        parent::__construct();
    }
    public function roles($row)
    {
        return $this->belongsToMany(ZfPgRole::class, Test::table("user_roles"), $row["id"], "user_id", "role_id");
    }
}

test("whereBetween, whereNot, fetchType behave", function () {
    same(2, count((new ZfPgItem)->whereBetween("user_id", 1, 2)->get()));
    truthy(count((new ZfPgItem)->whereNot("title", "a2")->get()) >= 2);

    $unique = (new ZfPgItem)->select("title, id")->fetchType("unique")->get();
    truthy(isset($unique["a2"]), "FETCH_UNIQUE keys by the first selected column");
});

test("withRealOrder ranks on PostgreSQL too", function () {
    $rows = (new ZfPgItem)->orderBy(["id" => "ASC"])->withRealOrder()->get();
    truthy(isset($rows[0]["real_order"]), "the ranking column came back");
    same(count($rows), (int) $rows[0]["real_order"], "first by id = highest rank DESC");
});

test("updateOrInsert scoped by where()", function () {
    (new ZfPgItem)->where("title", "uoi")->updateOrInsert(["title" => "uoi", "user_id" => 9]);
    same(1, (new ZfPgItem)->where("title", "uoi")->count(), "inserted when missing");
    (new ZfPgItem)->where("title", "uoi")->updateOrInsert(["user_id" => 10]);
    same("10", (string) (new ZfPgItem)->where("title", "uoi")->first()["user_id"], "updated when found");
    (new ZfPgItem)->where("title", "uoi")->delete();
});

test("pivot relation joins through the pivot table", function () use ($pdo) {
    $roles = Test::table("roles");
    $pivot = Test::table("user_roles");
    foreach ([$pivot, $roles] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
    $pdo->exec("CREATE TABLE $roles (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, name VARCHAR(20))");
    $pdo->exec("CREATE TABLE $pivot (user_id INT, role_id INT)");
    Test::cleanup(function () use ($pivot, $roles) {
        $pdo = (new DB($GLOBALS['zf_pg_key']))->connection();
        foreach ([$pivot, $roles] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
    });
    $pdo->exec("INSERT INTO $roles (name) VALUES ('admin'), ('editor')");
    $pdo->exec("INSERT INTO $pivot VALUES (1, 1), (1, 2), (2, 2)");
    (new \zFramework\Core\Facades\DB($GLOBALS["zf_pg_key"]))->forgetScheme();

    $ali = (new ZfPgUserRel)->find(1);
    same(["admin", "editor"], array_column((new ZfPgUserRel)->roles($ali), "name"));
});

test("transactions commit and roll back", function () {
    $m = new ZfPgItem;
    $m->beginTransaction();
    $m->insert(["title" => "tx", "user_id" => 1]);
    $m->rollback();
    same(0, (new ZfPgItem)->where("title", "tx")->count(), "rolled back");

    $m = new ZfPgItem;
    $m->beginTransaction();
    $m->insert(["title" => "tx", "user_id" => 1]);
    $m->commit();
    same(1, (new ZfPgItem)->where("title", "tx")->count(), "committed");
    (new ZfPgItem)->where("title", "tx")->delete();
});

test('LIKE is case-insensitive here too (ILIKE)', function () {
    same(1, (new ZfPgUser)->where('name', 'LIKE', '%ALI%')->count(), 'MySQL collations ignore case; the driver keeps that promise');
    same(1, (new ZfPgUser)->where('name', 'NOT LIKE', '%ali%')->count());
});

class ZfPgGuarded extends Model
{
    public $guard = ['email'];
    public function __construct()
    {
        $this->db    = $GLOBALS['zf_pg_key'];
        $this->table = Test::table('users');
        parent::__construct();
    }
}

test('insert() returns the row shaped as first() shapes it (guard, closures)', function () {
    $row = (new ZfPgGuarded)->insert(['name' => 'guarded', 'email' => 'secret@x.y']);
    falsy(array_key_exists('email', $row), 'a guarded column leaked out of the RETURNING row');
    truthy(($row['delete'] ?? null) instanceof \Closure, 'the per-row closures are on');
    $row['delete']();
    same(0, (new ZfPgGuarded)->where('name', 'guarded')->count());
});

test('insert() after closureMode(false) returns a row without closures', function () {
    $row = (new ZfPgItem)->closureMode(false)->insert(['title' => 'plain', 'user_id' => 1]);
    same('plain', $row['title'] ?? null);
    same([], array_keys(array_filter($row, fn($value) => $value instanceof \Closure)), 'closures would go out in the JSON as {}');
    (new ZfPgItem)->where('id', $row['id'])->delete();
});

# ─────────────────────────────────────────────
# Where the two servers differ and the application should not notice
# ─────────────────────────────────────────────

$wide = Test::table('wide');
Test::cleanup(function () use ($key, $wide) {
    (new DB($key))->connection()->exec("DROP TABLE IF EXISTS $wide");
});
$pdo->exec("DROP TABLE IF EXISTS $wide");
$pdo->exec("CREATE TABLE $wide (id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, name VARCHAR(50), n INT NULL, ok SMALLINT NULL, j JSONB NULL, t TIMESTAMP NULL)");
(new DB($key))->forgetScheme();

class ZfPgWide extends Model
{
    public function __construct()
    {
        $this->db    = $GLOBALS['zf_pg_key'];
        $this->table = Test::table('wide');
        parent::__construct();
    }
}

test('a key written by hand does not stand in the way of the next insert', function () {
    same(1, (int) (new ZfPgWide)->insert(['id' => 1, 'name' => 'one'])['id']);
    same(2, (int) (new ZfPgWide)->insert(['name' => 'two'])['id']);
    (new ZfPgWide)->insert(['id' => 40, 'name' => 'forty']);
    (new ZfPgWide)->insert(['id' => 7, 'name' => 'seven']);
    same(41, (int) (new ZfPgWide)->insert(['name' => 'after'])['id'], 'moved forward by 40, not back by 7');
});

test('booleans, json and quotes survive the trip', function () {
    $row = (new ZfPgWide)->insert(['name' => "O'Reilly \\ \"x\" ? :y", 'ok' => false, 'n' => true, 'j' => json_encode(['a' => ["ç'", 1]])]);
    $row = (new ZfPgWide)->find($row['id']);
    same(["O'Reilly \\ \"x\" ? :y", 0, 1], [$row['name'], (int) $row['ok'], (int) $row['n']]);
    same(['a' => ["ç'", 1]], json_decode($row['j'], true));
    (new ZfPgWide)->where('id', $row['id'])->delete();
});

test('LIKE on a number and on a date', function () {
    (new ZfPgWide)->where('id', 1)->update(['n' => 1234, 't' => '2026-05-06 07:08:09']);
    same(1, (new ZfPgWide)->where('n', 'LIKE', '%23%')->count());
    same(1, (new ZfPgWide)->where('t', 'LIKE', '2026-05%')->count());
    same(1, (new ZfPgWide)->where(Test::table('wide') . '.n', 'LIKE', '12%')->count(), 'with the table named');
});

test('update() and delete() with a limit touch that many rows', function () {
    foreach (['x1', 'x2', 'x3'] as $i => $name) (new ZfPgWide)->insert(['name' => $name, 'n' => 9000 + $i]);
    same(1, (new ZfPgWide)->where('n', '>=', 9000)->orderBy(['n' => 'DESC'])->limit(1)->update(['ok' => 5]));
    same('x3', (new ZfPgWide)->where('ok', 5)->first()['name'], 'the order picks which');
    same(3, (new ZfPgWide)->where('n', '>=', 9000)->orderBy(['n' => 'ASC'])->update(['ok' => 6]), 'an order without a limit is no error');
    same(2, (new ZfPgWide)->where('n', '>=', 9000)->orderBy(['n' => 'ASC'])->limit(2)->delete());
    same('x3', (new ZfPgWide)->where('n', '>=', 9000)->first()['name']);
    (new ZfPgWide)->where('n', '>=', 9000)->delete();
});

test('paginate: a second page, a search and a group', function () {
    foreach (range(1, 5) as $i) (new ZfPgWide)->insert(['name' => 'page' . $i, 'n' => $i % 2, 'ok' => 9]);
    $_REQUEST['page'] = '2';
    $page = (new ZfPgWide)->where('ok', 9)->where('name', 'LIKE', '%PAGE%')->orderBy(['name' => 'ASC'])->paginate(2);
    unset($_REQUEST['page']);
    same([5, 3, 2, ['page3', 'page4']], [(int) $page['item_count'], (int) $page['page_count'], (int) $page['current_page'], array_column($page['items'], 'name')]);

    $grouped = (new ZfPgWide)->select('n, COUNT(*) as total')->where('ok', 9)->groupBy(['n'])->having('COUNT(*)', '>', 2)->get();
    same([[1, 3]], array_map(fn($row) => [(int) $row['n'], (int) $row['total']], $grouped));
    same(3, (new ZfPgWide)->whereIn('name', ['page1', 'page2', 'page5'])->whereBetween('ok', 9, 9)->count());
    (new ZfPgWide)->where('ok', 9)->delete();
});

class ZfPgMember extends \App\Models\User
{
    public function __construct()
    {
        $this->db    = $GLOBALS['zf_pg_key'];
        $this->table = Test::table('members');
        parent::__construct();
    }
}

test('sign in: the wrong password, the right one, out again', function () use ($key) {
    $table = Test::table('members');
    $drop  = fn() => (new DB($key))->connection()->exec("DROP TABLE IF EXISTS $table");
    Test::cleanup($drop);
    $drop();
    (new DB($key))->connection()->exec("CREATE TABLE $table (id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, email VARCHAR(50), password VARCHAR(100), api_token VARCHAR(100), deleted_at TIMESTAMP NULL)");
    (new DB($key))->forgetScheme();

    $auth  = \zFramework\Core\Facades\Auth::class;
    $model = new \ReflectionProperty($auth, 'model');
    $was   = $model->getValue();
    Test::cleanup(function () use ($auth, $model, $was) {
        $auth::logout();
        $model->setValue(null, $was);
    });
    $model->setValue(null, new ZfPgMember);

    (new ZfPgMember)->insert(['email' => 'ali@x.y', 'password' => $auth::encodePassword('right'), 'api_token' => 'token-1']);
    same(false, $auth::attempt(['email' => 'ali@x.y', 'password' => 'wrong']));
    same(true, $auth::attempt(['email' => 'ali@x.y', 'password' => 'right']));
});

test('the message of a failed query is the server\'s own, with its SQLSTATE', function () use ($key) {
    try {
        (new DB($key))->prepare('SELECT nothing_like_it FROM ' . Test::table('wide'));
        truthy(false, 'no exception');
    } catch (\PDOException $e) {
        contains('42703', $e->getMessage());
        contains('nothing_like_it', $e->getMessage());
    }
});

test('a transaction that met an error is over: rollback, and the connection is as before', function () {
    $before = (new ZfPgWide)->count();
    $model  = new ZfPgWide;
    $model->beginTransaction();
    (new ZfPgWide)->insert(['name' => 'undone']);
    throws(\PDOException::class, fn() => (new ZfPgWide)->insert(['id' => 1, 'name' => 'twice']));
    $model->rollback();
    same($before, (new ZfPgWide)->count());
});

test('a connection the server closed is replaced', function () use ($key) {
    $second = $GLOBALS['databases']['dsn'][$key] ?? null;
    if (!is_array($second)) skip('the dsn is not kept');

    $kill = function () use ($key, $second) {
        $admin = new \PDO($second[0], $second[1], $second[2] ?? null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $admin->query('SELECT pg_terminate_backend(' . (int) (new DB($key))->connection()->query('SELECT pg_backend_pid()')->fetchColumn() . ')');
        usleep(200000);
    };

    $before = (new ZfPgWide)->count();
    $model  = new ZfPgWide;
    $kill();
    same($before, $model->count(), 'a read is sent again');

    $kill();
    $model->beginTransaction();
    $model->insert(['name' => 'tx']);
    $kill();
    throws(\PDOException::class, fn() => $model->insert(['name' => 'lost']));
    throws(\RuntimeException::class, fn() => (new ZfPgWide)->count());
    $model->rollback();
    same($before, (new ZfPgWide)->count(), 'and what was open is gone');
});

class ZfPgMany extends Model
{
    public function __construct()
    {
        $this->db    = $GLOBALS['zf_pg_key'];
        $this->table = Test::table('many');
        parent::__construct();
    }
}

$pdo  = (new DB($key))->connection();
$many = Test::table('many');
$pdo->exec("DROP TABLE IF EXISTS $many");
$pdo->exec("CREATE TABLE $many (id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, kind INT, label VARCHAR(20))");
Test::cleanup(fn() => (new DB($key))->connection()->exec("DROP TABLE IF EXISTS $many"));
$pdo->exec("INSERT INTO $many (kind, label) VALUES " . implode(', ', array_map(fn($n) => '(' . ($n <= 100 ? 1 : ($n <= 200 ? 2 : 3)) . ", 'n$n')", range(1, 250))));
(new DB($key))->forgetScheme();

test('chunk hands over every row once, in key order, whatever the callback does to them', function () {
    $many  = new ZfPgMany;
    $first = $many->chunk(100, function () { return false; });
    same(100, $first, 'false stops it');

    $seen = [];
    $done = $many->where('kind', 1)->whereOr('kind', 2)->orderBy(['label' => 'DESC'])->chunk(7, function (array $rows) use (&$seen, $many) {
        foreach ($rows as $row) {
            falsy(isset($row['zf_chunk']), 'the key it goes by is not in the row');
            $seen[] = (int) $row['id'];
        }
        # The same object, in the middle of it: other conditions, and rows that no longer match.
        $many->where('id', $rows[0]['id'])->update(['kind' => 9]);
        same(1, count($many->where('id', $rows[0]['id'])->get()));
    });
    same(200, $done);
    same(range(1, 200), $seen);
    same(250, $many->count(), 'and nothing of it is left on the object');
});

test('chunk: limit caps it, select and with() work, a join does not lose a row at the cut', function () {
    $many = new ZfPgMany;
    same(25, $many->limit(25)->chunk(10, function (array $rows) use (&$sizes) { $sizes[] = count($rows); }));
    same([10, 10, 5], $sizes);

    $many->select('label')->limit(3)->chunk(2, function (array $rows) use (&$labels) { foreach ($rows as $row) $labels[] = $row['label']; });
    same(['n1', 'n2', 'n3'], $labels);

    # Three rows of each of the first four keys, two at a time: every cut falls inside a key.
    $table = $many->table;
    $pairs = 0;
    $rows  = $many->join('LEFT', "$table other", "other.id <= 3")->where("$table.id", '<=', 4)->chunk(2, function (array $rows) use (&$pairs) { $pairs += count($rows); });
    same([12, 12], [$rows, $pairs]);

    throws(\InvalidArgumentException::class, fn() => $many->groupBy(['kind'])->chunk(10, fn() => null));
    $many->reset();
    throws(\InvalidArgumentException::class, fn() => $many->limit(10, 10)->chunk(10, fn() => null));
});
