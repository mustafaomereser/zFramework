# zFramework Models, Relations, Migrations, Observers

Signatures are in `references/api.md`. This file is the behaviour that trips people up.

## Rows are arrays

`get()` and `first()` return plain arrays. `$post->title` does not work — it yields `null` and
a warning. It is `$post['title']` everywhere: controllers, views, observers.

`first()` returns `[]` when nothing matched, not `null`, so `?:` works but `??` does not:

```php
$post = $this->posts->where('id', $id)->first() ?: abort(404);
$post = $this->posts->where('id', $id)->firstOrFail('No such post.');   // clearer
```

## Every row carries closures

`setClosures()` attaches callables to each row before you get it:

- **one per relation method on the model**, named after the method
- **`update`** and **`delete`**, when the row has its primary key

```php
$post = (new Posts)->where('id', 5)->first();

$post['author']()                      // runs the relation query
$post['author']()['username']

$post['update'](['title' => 'New']);   // updates THIS row, no where() needed
$post['delete']();
```

A relation is only a query when you call it, so listing 50 rows does not run 50 relation
queries — but calling `$row['author']()` inside a loop does. Use `with()` when you need the
relation for every row.

### A query that repeats in a loop: ask, then prove

`/profiling/queries` lists them under **Repeated in one request**, with the line. You may also
notice one while reading code. Fixing it (`with()`, `whereIn()`, asking once before the loop) is
an optimisation of code that works, and a mistake in it shows **wrong data, silently**. So:

1. **Ask first.** Say where it is, how many queries it is now and would be, and what changes in
   the code; ask whether to apply it. Do not slip it into another task. A yes covers that project
   and that kind of change, wherever you find it needed; it is not a yes for a place that fails
   step 2.
2. **Apply only where every line below holds.** If one does not, or you cannot tell, leave the
   loop as it is and report it. Leaving it costs milliseconds.
   - Nothing in the loop, or in what it calls, writes the related table: `with()` and `whereIn()`
     read once, before the loop. Never on stock, balance, payment, numbering or locking code.
   - The relation is a plain `return $this->hasOne/hasMany/belongsTo(...)`. One written by hand,
     or that returns a builder, is not batched by `with()` - it still runs per row.
   - It is called for (nearly) every row. Behind an `if` that few rows pass, `with()` reads more
     than it saves.
   - You have found **every** reader of those rows. After `with('author')` it is `$row['author']`,
     a value: any `$row['author']()` left over is a fatal error. Search the views, partials and
     exports the rows reach; a partial fed by several controllers needs all of them changed.
   - Missing rows: the closure answers a missing `hasOne`/`belongsTo` with `[]`, `with()` with
     `null`. `count($row['x'])`, `=== []`, `foreach` and a typed `array` parameter break;
     `$row['x']['name'] ?? ''` and `empty()` do not.
   - The key has the same type and spelling on both sides. `with()` matches in PHP: `'02'` does
     not find `2`, nor `'abc'` `'ABC'`, where the SQL of a single row does.
   - `hasOne` over several matches takes the first the server returns, which need not be the same
     row in both. Only where the column is unique, or the model orders them.
   - By hand with `whereIn()`: index by key, keep the order the loop had, and a `limit()` per row
     cannot be carried over.
3. **Prove it, one place at a time.** Save the output before (the page, the JSON, the export),
   change, compare: identical apart from tokens and times. Include a row without the relation and
   an empty list. Check the query count went down. Different and you cannot explain it: revert.
   No data to compare with: say so, do not claim it is safe.

### The two consequences

**1. `json_encode($row)` writes every closure as `{}`.** An API endpoint that returns a row
straight out of the model emits `"update":{},"delete":{},"author":{}` alongside the real
columns. Suppress the closures for anything you serialise or cache:

```php
$rows = (new Posts)->closureMode(false)->get();          // no closures at all, with() rows included;
                                                         // the row insert() returns follows it too
```

**2. Closures cannot be serialised**, so a row destined for Redis or a session must be fetched
with `closureMode(false)` too. `Auth` does exactly this before caching the user row, then
re-attaches with `setClosures()`.

## The model class

```php
class Post extends Model
{
    use softDelete;                    // zFramework\Core\Traits\DB\softDelete

    public $table      = 'posts';
    public $primary    = 'id';
    public $guard      = ['secret'];   // stripped from get()/first() results
    public $observe    = PostObserver::class;
    public $_not_found = 'Post not found.';   // message for firstOrFail/findOrFail

    public function beginQuery()       // prepended to EVERY query on this model
    {
        // return $this->where('publish', 1);
    }

    public function author(array $data)                       // $data is the row
    {
        return $this->belongsTo(User::class, $data['user_id']);
    }
}
```

**A relation method's last parameter is the row**, injected by the closure. Extra parameters
come first, so `$post['comments']('approved')` reaches
`comments(string $state, array $data)`.

`beginQuery()` runs on every query — convenient for a global scope, and easy to forget when a
query mysteriously returns nothing.

## Writing

```php
$row   = $model->insert($sets);                      // returns the INSERTED ROW (array)
$count = $model->insert($sets, just_insert: true);   // returns the affected row count
$model->where('id', $id)->update($sets);             // returns affected rows
$model->where('id', $id)->delete();
```

`insert()` returning the whole row (not an id) is the surprise — `$post['id']` after it.

## Migrations

```php
namespace Database\Migrations;

class Posts
{
    static $charset = "utf8mb4_general_ci";
    static $table   = "posts";
    static $db      = "local";           // key from database/connections.php

    public static function columns()
    {
        return [
            'id'      => ['primary'],
            'title'   => ['varchar:255', 'index:find_user'],
            'user_id' => ['int', 'index:find_user'],
            'content' => ['text'],
            'status'  => ['varchar:20', 'default:draft'],

            'timestamps',      // created_at + updated_at, with ON UPDATE CURRENT_TIMESTAMP
            'softDelete',      // deleted_at, shape from config/model.php deleted_at_type
        ];
    }

    public static function oncreateSeeder(?string $db = null)
    {
        // runs once, when the table is first created
    }
}
```

Types: `primary` `int` `bigint` `smallint` `tinyint` `bool` `varchar:N` `char:N` `text`
`longtext` `json` `uuid` `decimal` `float` `real` `date` `datetime` `time`.
Modifiers: `required` `nullable` `unique:<name>` `index:<name>` `fulltext:<name>` `default:<value>`.
`fulltext` is what `$model->search(['title', 'body'], $term)` needs: same name on all the columns searched together.

`static $suggested_indexes = ['name' => ['status', 'created_at']];` is written by `/profiling/queries`, with the real column
names. `db migrate` creates each as `idx_name` in exactly that order (`index:name` follows declared order); `timestamps`/`softDelete` columns work too.
It drops every undeclared index of a table it migrates, and leaves one that is there as declared alone.

`unique:user` and `index:find_user` are **named** — two columns sharing a name form one
composite index. That is what `title` + `user_id` above do, and what `username` + `email` do
in the shipped `Users` migration.

`default:(UUID())` — parentheses make it an expression rather than a literal.

```bash
php terminal db migrate [--fresh] [--no-ask] [--seed] [--module=blog]
```

Migrations run on MySQL and PostgreSQL alike (the connection's driver decides the dialect):
on pgsql, `json`->JSONB, `datetime`->TIMESTAMP, `tinyint`/`bool`->SMALLINT, `primary`->IDENTITY,
`onupdate`-> a BEFORE UPDATE trigger; `charset:` and `$storageEngine` are ignored; `db backup`
and `db restore` are MySQL-only (pg_dump/psql). A `default:(EXPR)` is verbatim - write it in the target's SQL.
Index names there are `<table>_unique_email`, `<table>_idx_name` (per schema, not per table). Not translated:
`''` or `find('abc')` on a number column is an error (cast or `type:int`), `having()` knows no `select()` alias
(`having('COUNT(*)', '>', 2)`), and a failed statement in a transaction fails the rest until `rollback()`.

A new table is one `CREATE TABLE` with its indexes; only when that is refused does it go column by column,
to name the one at fault.

`$charset` (MySQL): ADD/MODIFY of a text column writes `charset:` or `$charset`; with neither it keeps the
column's current collation (never the table default). A table that differs is only reported until
`db migrate --convert-charset`, which MODIFYs the differing columns, then the table default (no `CONVERT TO`).
Same character set = same bytes, but a `unique` column can collide and that column then fails with its data
intact. ascii/utf8mb3 -> utf8mb4 is allowed; any other change of character set is refused, flag or not.

Migrations are **idempotent, not additive**: re-running adds the columns that are missing and **asks to
drop the ones no longer in `columns()`**, data included. Without a `Y` they stay and are listed: also in a
deploy script, cron, CI, a pipe (`echo Y |` is not an answer) and the web terminal. `--no-ask` drops them without
the question - pass it only when the user said the data may go. A kept column that is NOT NULL without a
default makes inserts fail; the migrate says so. `--fresh` rebuilds every table without asking and loses all
the data.

Changes to an existing table go through `ALGORITHM=INSTANT`, then `LOCK=NONE`, then a copy that holds writes
(announced on a large table; a type change usually needs it). PostgreSQL builds its indexes `CONCURRENTLY`.

## MongoDB models

`App/Models`, `extends MongoModel` instead of `Model` - that is the whole difference in
placement, and the class is as thin as Model: properties only, every verb lives in
`Facades\Mongo` the way Model's live in `Facades\DB`. `public $collection` required; rows are
arrays, `_id` a 24-hex string both ways. `where/whereOr/whereIn/orderBy/limit/get/first/find/
count/paginate/insert/update/updateOrInsert/delete` read as on the SQL side (whereOr ORs the
whole chain; insert returns the row in one round-trip; paginate returns the SQL array with its
links closure). Mongo-only verbs: `increment/decrement`, `push/pull`, `distinct`, `exists`,
`filter()` (raw match), `aggregate()`.

**Relations**: `hasMany / hasOne / belongsTo` with the SQL signatures, plus `with()` eager
loading - and the related class may be a MongoModel or an SQL Model in either direction
(`Traits\Mongo\RelationShips`). No joins, no whereRaw, no softDelete, no migrations -
`php terminal mongo indexes` creates what the model's `indexes()` declares, `make mongomodel
Name` writes the skeleton. Observers use the same class and hooks as SQL models. Full
signatures in api.md.
## Observers

```bash
php terminal make observer PostObserver
```

Attach with `public $observe = PostObserver::class;` on the model. Hooks:
`oninsert` / `oninserted` / `onupdate` / `onupdated` / `ondelete` / `ondeleted` — anything not
defined is simply not called. A soft delete fires the delete pair only, never the update pair,
even though it writes through an UPDATE.

```php
public function oninsert(array $sets): array
{
    $sets['slug'] = Str::slug($sets['title']);
    return $sets;             // the returned array replaces $sets
}

public function oninserted(array $row)
{
    // $row is the row as written, primary key included
}
```

Measured behaviour:

- **A returned array replaces the sets.** Returning `[]` (or anything falsy) leaves the
  original data intact — it is *not* lost. The framework does
  `if ($new_sets = $this->trigger(…)) $sets = $new_sets;`.
- **The generated stub declares `: array`**, so a body that returns nothing at all is a
  TypeError. Fill it in or drop the hook.
- **Only three hooks are handed anything.** `oninsert` and `onupdate` get the sets,
  `oninserted` gets the written row. `onupdated`, `ondelete` and `ondeleted` are called
  with no arguments (see `DB::update()/delete()`), so their `array $args` is always `[]` -
  they can say that something happened, not what. To act on the row, read it in
  `onupdate`/`ondelete`, or do the work where the model is saved.
- `oninserted` receives the row after it was written, which is why it can see the new id;
  it needs a primary key on the table to fire at all.
