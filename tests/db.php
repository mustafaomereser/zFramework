<?php

/**
 * php terminal tests run db [--db=local]
 *
 * The query builder against a real database: placeholders, empty IN lists,
 * booleans under STRICT mode, null foreign keys, non-increment primary keys,
 * soft delete + observers, unique/exists.
 */

use zFramework\Core\Abstracts\Model;
use zFramework\Core\Abstracts\Observer;
use zFramework\Core\Facades\DB;

try {
    $pdo = Test::pdo();
} catch (\Throwable $e) {
    // Every test below needs the database; report one skip instead of a wall of failures.
    test('database connection', fn() => skip('no database on `' . Test::db() . '`: ' . $e->getMessage()));
    return;
}

// This file speaks MySQL DDL. Pointed at another driver (--db=, or a non-MySQL
// first connection) it skips; tests/pgsql.php covers the same ground there.
if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
    test('database connection', fn() => skip('`' . Test::db() . '` is ' . $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) . ', this file tests MySQL - see tests/pgsql.php'));
    return;
}

$users = Test::table('users');
$items = Test::table('items');
$uuid  = Test::table('uuid');

Test::cleanup(function () use ($pdo, $users, $items, $uuid) {
    foreach ([$items, $users, $uuid] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
    (new DB(Test::db()))->forgetScheme();
});

foreach ([$items, $users, $uuid] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$pdo->exec("CREATE TABLE $users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20), email VARCHAR(50))");
$pdo->exec("CREATE TABLE $items (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, title VARCHAR(20), active TINYINT NOT NULL DEFAULT 1, deleted_at DATETIME NULL)");
$pdo->exec("CREATE TABLE $uuid (id CHAR(36) PRIMARY KEY, name VARCHAR(20))");
$pdo->exec("INSERT INTO $users (name, email) VALUES ('ali', 'ali@x.y'), ('veli', 'veli@x.y')");
$pdo->exec("INSERT INTO $items (user_id, title) VALUES (1, 'a'), (1, 'b'), (NULL, 'orphan'), (2, 'c')");
(new DB(Test::db()))->forgetScheme();

$GLOBALS['zf_test_observer'] = [];

class ZfTestObserver extends Observer
{
    public function onupdate(array $sets)
    {
        $GLOBALS['zf_test_observer'][] = 'onupdate';
        return $sets + ['title' => 'REWRITTEN'];
    }
    public function onupdated(array $a = [])
    {
        $GLOBALS['zf_test_observer'][] = 'onupdated';
    }
    public function ondelete(array $a = [])
    {
        $GLOBALS['zf_test_observer'][] = 'ondelete';
    }
    public function ondeleted(array $a = [])
    {
        $GLOBALS['zf_test_observer'][] = 'ondeleted';
    }
}

class ZfTestItem extends Model
{
    use \zFramework\Core\Traits\DB\softDelete;
    public $observe = ZfTestObserver::class;
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('items');
        parent::__construct();
    }
    public function user($row)
    {
        return $this->belongsTo(ZfTestUser::class, $row['user_id']);
    }
}

// Its own soft-delete column and sense, declared on the model rather than in config/model.php.
class ZfTestActive extends Model
{
    use \zFramework\Core\Traits\DB\softDelete;
    public $deleted_at      = 'active';
    public $deleted_at_type = 'bool';
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('items');
        parent::__construct();
    }
}

class ZfTestUser extends Model
{
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('users');
        parent::__construct();
    }
    public function items($row)
    {
        return $this->hasMany(ZfTestItem::class, $row['id'], 'user_id');
    }
}

class ZfTestUuid extends Model
{
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('uuid');
        parent::__construct();
    }
}

// Two models on one table. "Models" in the name is what makes their methods relations.
class ZfTestModelsItem extends Model
{
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('items');
        parent::__construct();
    }
    public function owner($row)
    {
        return $this->belongsTo(ZfTestModelsUser::class, $row['user_id']);
    }
}

class ZfTestModelsItemToo extends Model
{
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('items');
        parent::__construct();
    }
    public function writer($row)
    {
        return $this->belongsTo(ZfTestModelsUser::class, $row['user_id']);
    }
    public function broken($row)
    {
        if ($row['id'] == 2) throw new \LogicException('broken on row 2');
        return $this->belongsTo(ZfTestModelsUser::class, $row['user_id']);
    }
}

class ZfTestModelsUser extends Model
{
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('users');
        parent::__construct();
    }
}

test('two models on one table keep their own relations', function () {
    $first  = (new ZfTestModelsItem)->where('id', 1)->first();
    $second = (new ZfTestModelsItemToo)->where('id', 1)->first();

    same('ali', $first['owner']()['name']);
    falsy(isset($second['owner']), 'the other model\'s relation is not on the row');
    same('ali', $second['writer']()['name']);
});

test('a row carries the methods of its model, update and delete', function () {
    $closures = array_keys(array_filter((new ZfTestModelsItem)->where('id', 1)->first(), fn($value) => $value instanceof Closure));
    same(['__construct', 'owner', 'update', 'delete'], $closures);
});

test('with() leaves the model usable when a relation throws', function () {
    $model = new ZfTestModelsItemToo;
    try {
        $model->with('broken')->whereIn('id', [1, 2])->get();
        throw new \RuntimeException('not reached');
    } catch (\LogicException) {
    }
    same('ali', $model->writer(['user_id' => 1])['name'], 'a relation called afterwards runs, it is not probed');
});

test('with() after closureMode(false) brings related rows without closures', function () {
    $rows = (new ZfTestModelsItem)->closureMode(false)->with('owner')->whereIn('id', [1, 2, 4])->get();

    same(['ali', 'ali', 'veli'], array_map(fn($row) => $row['owner']['name'], $rows));
    foreach ($rows as $row) foreach ($row['owner'] as $key => $value) falsy($value instanceof Closure, "closure left under $key");
    truthy((new ZfTestModelsItem)->with('owner')->where('id', 1)->first()['owner']['update'] instanceof Closure, 'and with them by default');
});

test('having on an expression binds cleanly', function () {
    same(1, count((new ZfTestItem)->select('user_id, COUNT(*) as c')->groupBy(['user_id'])->having('COUNT(*)', '>', 1)->get()));
});

test('whereIn stays small and correct at 400 values', function () {
    $q = (new ZfTestItem)->whereIn('id', range(1, 400));
    truthy(strlen($q->buildSQL('select')) < 20000, 'SQL size');
    same(4, count((new ZfTestItem)->whereIn('id', range(1, 400))->get()));
});

test('whereIn does not slow down with every value it is given', function () {
    $started = microtime(true);
    $rows    = (new ZfTestModelsItem)->closureMode(false)->whereIn('id', range(1, 20000))->where('id', 1)->get();

    same([1], array_map('intval', array_column($rows, 'id')));
    truthy(microtime(true) - $started < 2, 'each value searched for its name from the first one: seconds, not milliseconds');
});

test('empty IN lists mean none / all', function () {
    same(0, count((new ZfTestItem)->whereIn('id', [])->get()));
    same(4, count((new ZfTestItem)->whereNotIn('id', [])->get()));
});

test('booleans bind as ints under STRICT mode', function () use ($pdo, $items) {
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    try {
        same('0', (string) ((new ZfTestItem)->insert(['title' => 'f', 'active' => false])['active'] ?? 'missing'));
        same(1, (new ZfTestItem)->where('title', 'f')->update(['active' => true]));
    } finally {
        $pdo->exec("SET SESSION sql_mode = ''");
        # Hard delete: the observer rewrote the title on update, and a soft
        # delete would leave the REWRITTEN row for the observer test to find.
        $pdo->exec("DELETE FROM $items WHERE title IN ('f', 'REWRITTEN')");
    }
});

test('a null foreign key is no relation, not a TypeError', function () {
    same(null, (new ZfTestItem)->user((new ZfTestItem)->where('title', 'orphan')->first()));
    $rows   = (new ZfTestItem)->with('user')->get();
    $orphan = array_values(array_filter($rows, fn($r) => $r['title'] === 'orphan'))[0];
    same(null, $orphan['user']);
    same('ali', $rows[0]['user']['name'] ?? null, 'eager load still resolves real keys');
});

test('insert returns the row on a non-increment primary key', function () {
    same('u', (new ZfTestUuid)->insert(['id' => '00000000-0000-0000-0000-000000000001', 'name' => 'u'])['name'] ?? null);
});

test('soft delete fires the delete pair, never the update pair', function () use ($pdo, $items) {
    $GLOBALS['zf_test_observer'] = [];
    (new ZfTestItem)->where('title', 'c')->delete();
    same(['ondelete', 'ondeleted'], $GLOBALS['zf_test_observer']);
    same(false, $pdo->query("SELECT id FROM $items WHERE title = 'REWRITTEN'")->fetch(), 'onupdate must not have rewritten the title');
});

test('a real update still fires the update pair', function () {
    $GLOBALS['zf_test_observer'] = [];
    (new ZfTestItem)->where('title', 'a')->update(['title' => 'a2']);
    same(['onupdate', 'onupdated'], array_slice($GLOBALS['zf_test_observer'], 0, 2));
});

test('soft-deleted rows are invisible, whereOr included', function () {
    $titles = array_column((new ZfTestItem)->get(), 'title');
    falsy(in_array('c', $titles, true), 'deleted row listed');
    same(0, count((new ZfTestItem)->where('title', 'c')->whereOr('title', 'c')->get()));
});

test('withRealOrder ranks only the visible rows', function () {
    $rows = (new ZfTestItem)->orderBy(['id' => 'ASC'])->withRealOrder()->get();
    same(count($rows), (int) $rows[0]['real_order'], 'soft-deleted rows must not inflate the rank');
});

test('a model declaring its own soft-delete column keeps it', function () use ($pdo, $items) {
    $model = new ZfTestActive;
    same(['active', 'bool'], [$model->deleted_at, $model->deleted_at_type], 'the constructor overwrote them from config/model.php');

    $pdo->exec("INSERT INTO $items (title) VALUES ('flag')");
    (new ZfTestActive)->where('title', 'flag')->delete();
    $row = $pdo->query("SELECT active, deleted_at FROM $items WHERE title = 'flag'")->fetch(\PDO::FETCH_ASSOC);
    same([0, null], [(int) $row['active'], $row['deleted_at']], 'the flag column flips, deleted_at is left alone');
    falsy(in_array('flag', array_column((new ZfTestActive)->get(), 'title'), true));
});

test('unique honours ex: by the primary key', function () {
    $try = function (int $ex) {
        try {
            \zFramework\Core\Validator::validate(['email' => 'ali@x.y'], ['email' => ['unique:ZfTestUser;key:email;ex:' . $ex]]);
            return 'passed';
        } catch (\zFramework\Core\ResponseSignal) {
            return 'failed';
        }
    };
    same('passed', $try(1), 'its own row');
    same('failed', $try(2), 'someone else already has it');
});

test('unique/exists pass on a blank and refuse an array', function () {
    $try = function (array $data, array $rules) {
        try {
            \zFramework\Core\Validator::validate($data, $rules);
            return 'passed';
        } catch (\zFramework\Core\ResponseSignal) {
            return 'failed';
        }
    };
    same('passed', $try([], ['email' => ['nullable', 'unique:ZfTestUser;key:email']]), 'absent optional field must not reach the database');
    same('passed', $try(['email' => ''], ['email' => ['nullable', 'unique:ZfTestUser;key:email']]));
    same('failed', $try(['email' => ['a@x.y']], ['email' => ['unique:ZfTestUser;key:email']]), 'an array cannot be unique in a column');
    same('passed', $try([], ['email' => ['nullable', 'exists:ZfTestUser;key:email']]));
    same('failed', $try(['email' => ['a@x.y']], ['email' => ['exists:ZfTestUser;key:email']]));
});

class ZfTestMany extends Model
{
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('many');
        parent::__construct();
    }

    public function kin(array $row)
    {
        return $this->belongsTo(self::class, $row['kind']);
    }
}

$pdo  = (new DB(Test::db()))->connection();
$many = Test::table('many');
$pdo->exec("DROP TABLE IF EXISTS $many");
$pdo->exec("CREATE TABLE $many (id INT AUTO_INCREMENT PRIMARY KEY, kind INT, label VARCHAR(20))");
Test::cleanup(fn() => (new DB(Test::db()))->connection()->exec("DROP TABLE IF EXISTS $many"));
$pdo->exec("INSERT INTO $many (kind, label) VALUES " . implode(', ', array_map(fn($n) => '(' . ($n <= 100 ? 1 : ($n <= 200 ? 2 : 3)) . ", 'n$n')", range(1, 250))));
(new DB(Test::db()))->forgetScheme();

test('chunk hands over every row once, in key order, whatever the callback does to them', function () {
    $many  = new ZfTestMany;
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

test('get() puts a relation into the rows without a second copy of them', function () {
    $get = fn() => (new ZfTestMany)->closureMode(false)->with('kin')->get();
    $get();
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $rows   = $get();
    $kept   = memory_get_usage() - $before;
    $peak   = memory_get_peak_usage() - $before;
    same($rows[0]['kind'], $rows[0]['kin']['id'] ?? null);
    truthy($peak < $kept * 1.5, "$peak bytes at the peak for $kept");
});

test('chunk: limit caps it, select and with() work, a join does not lose a row at the cut', function () {
    $many = new ZfTestMany;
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
