# zFramework v3.6.2

**Easiest, fastest PHP framework. (Simple)**

Everything a web application needs in one package: database, sign-in, queue, scheduler, mail, push notifications,
certificates. Two Composer dependencies, and it runs on shared hosting as well as on a server of your own.
[Benchmark, 1 January 2027](docs/benchmark.md)

![PHP](https://img.shields.io/badge/PHP-%3E%3D8.2-blue)
![Version](https://img.shields.io/badge/version-3.6.2-green)
![License](https://img.shields.io/badge/license-MIT-orange)

---

### Features

| | |
|---|---|
| ⚡ Route — GET/POST/PUT/PATCH/DELETE, groups, named routes, resource | 🛡️ CSRF protection built-in |
| 🗄️ DB / ORM — fluent query builder, full relation system, pivot ops | 🔐 Auth — session, api token, bcrypt / md5 / crypter |
| 📦 Module system | 📧 Mail — SMTP via PHPMailer |
| 🌍 Multi-language | 🔄 AutoSSL — Let's Encrypt http-01 & dns-01 |
| ✅ Validator | 🖥️ cPanel API — Domain, DNS, DB, Email, SSL |
| 🗃️ Cache — session, APCu (L1) + Redis (L2) | 🔍 Query Analyzer — EXPLAIN + EXPLAIN ANALYZE |
| 🎨 View / template engine (Blade-like directives) | 🔧 Terminal — Artisan-like CLI tool |
| 📮 Queue — Redis or database jobs + worker command | ⏭️ Defer — run work after the response is sent |
| 🔔 Push Notifications — web push, VAPID, per-app keys | 🤖 AI assistant skill — ships in `.claude/` |
| 🚀 Page cache — HTTP headers + server-side store, tag invalidation | 🚦 Rate limiting — opt-in per route group |
| ⏰ Scheduler — one crontab line, tasks in `schedule/` | 📝 Application log — daily files, levels, retention |
| 🗓️ Cron scripts — one file per job, `cron/cron.php` boots it | ⬆️ Self-update — core only, config merged not overwritten |
| 🚫 Throttle blocking — refuse a flood outright for N seconds | 🐘 PostgreSQL — same models, migrations in both dialects, one-round-trip inserts |
| 🍃 MongoDB — `MongoModel`, relations that cross into SQL, atomic verbs | 🧪 Tests — `php terminal tests`, plain-PHP files, one process each, no PHPUnit |
| 📡 Pusher Channels — live events to the open page, private/presence signing, no SDK | 🧩 Several Pusher apps side by side, self-hosted Soketi works, `assets/js/pusher.js` on the page |

---

### Quick Start

PHP 8.2 or higher with `pdo_mysql`, `mbstring`, `curl`, `openssl` and `fileinfo`, and [Composer](https://getcomposer.org).

```bash
git clone https://github.com/mustafaomereser/zFramework.git myapp
cd myapp
composer install
php terminal security key   # this installation's encryption key, once
php terminal run            # http://<your local ip>, or --host=127.0.0.1 --port=8080
```

**The database.** Create an empty one, write its name, user and password into `database/connections.php`, then:

```bash
php terminal db migrate --seed
```

Sign in at `/auth` with `admin@localhost.com` / `admin` (the seeder is an example: change it before you go live).

**A first page.** `php terminal make migration Notes --table=notes`, and `Y` when it offers the model. In
`database/migrations/Notes.php`:

```php
public static function columns()
{
    return [
        'id'    => ['primary'],
        'title' => ['varchar:200', 'required'],
        'timestamps',
    ];
}
```

`php terminal db migrate`, then the routes in `route/web.php`, **above its last line**: `Route::resource('/', …)` answers every
one-segment address, so what comes after it is a 404.

```php
use App\Models\Note;
use zFramework\Core\Validator;

Route::get('/notes', fn() => view('app.pages.notes.index', ['notes' => (new Note)->orderBy(['id' => 'DESC'])->get()]));
Route::post('/notes', function () {
    (new Note)->insert(Validator::validate($_POST, ['title' => ['required', 'max:200']]));
    return redirect('/notes');
});
```

and the page, `resource/views/app/pages/notes/index.php`:

```php
@extends('app.main')
@section('body')
<form method="post" action="/notes">
    <?= csrf() ?>
    <input name="title" required>
    <button>Add</button>
</form>
@foreach($notes as $note)
    <p>{{ $note['title'] }}</p>
@endforeach
@endsection
```

Before going live: the web server points at `public_html/`, and `php terminal inspect ready` lists what is left to do.

---

### Working with an AI assistant

This repository ships a Claude Code skill at **`.claude/skills/zframework/`**. Load it with
`/zframework` (it also loads on its own once you touch framework code) and the assistant gets the
whole framework up front — what already exists, the exact signatures, and the conventions — instead
of you re-explaining it every session, or watching it hand-write a feature that already ships here.

```
.claude/skills/zframework/
  SKILL.md                    inventory of what exists, the core API, the Laravel reflexes that break here
  references/api.md              exact signatures for every facade, helper, DB method and job
  references/recipes.md          end-to-end recipes: CRUD, protected area, API, module, upload, push, production
  references/config.md           every key in every config file, and what each PDO option costs
  references/infrastructure.md   AutoSSL, cPanel, query analyzer, long-running workers, backups, error handling
  references/conventions.md      settled decisions, known traps, performance notes
  references/routing.md          groups, parameters, ordering, the route cache
  references/models.md           models, migrations, observers, relations
  references/views.md            template engine, directives, resolution, errors
  references/validation.md       every rule, Request classes, custom rules
  references/auth.md             login flows, middleware, api tokens, redis sessions
  references/caching.md          Page/GlobalCache/Redis and what invalidates what
  templates/                     copy-paste skeletons the recipes refer to
```

It is written off the source, so treat it as a second index into this README rather than a
replacement for it.

When the assistant finds a bug in the framework it offers to open an
[issue](https://github.com/mustafaomereser/zFramework/issues): it shows you the text first, without anything from your
project in it, and opens nothing before you agree.

---

## Table of Contents

- [Working with an AI assistant](#working-with-an-ai-assistant)
- [1. Route](#1-route)
- [2. Model & DB](#2-model--db)
  - [2.1. Auth](#21-auth)
  - [2.2. Relations](#22-relations)
  - [2.3. Pivot Operations](#23-pivot-operations)
  - [2.4. Observers](#24-observers)
  - [2.5. Migrations](#25-migrations)
  - [2.6. Seeders](#26-seeders)
  - [2.7. Transactions](#27-transactions)
  - [2.8. PostgreSQL](#28-postgresql)
  - [2.9. MongoDB](#29-mongodb)
  - [2.10. Read Replicas](#210-read-replicas)
- [3. View](#3-view)
  - [3.1. Page Caching](#31-page-caching)
- [4. Controller](#4-controller)
- [5. Validator](#5-validator)
- [6. Middleware](#6-middleware)
  - [6.1. Rate Limiting](#61-rate-limiting)
- [7. Mail](#7-mail)
  - [7.1. Defer](#71-defer)
- [8. Cache](#8-cache)
  - [8.1. Redis](#81-redis)
  - [8.2. Queue](#82-queue)
  - [8.3. Application Log](#83-application-log)
- [9. Alerts](#9-alerts)
- [10. Csrf](#10-csrf)
- [11. Language](#11-language)
- [12. Crypter](#12-crypter)
- [13. Config](#13-config)
- [14. Terminal](#14-terminal)
  - [14.1. Scheduled Tasks](#141-scheduled-tasks)
  - [14.2. Cron Scripts](#142-cron-scripts)
  - [14.3. Updating the Framework](#143-updating-the-framework)
  - [14.4. Tests](#144-tests)
  - [14.5. Inspect](#145-inspect)
  - [14.6. Build](#146-build)
- [15. API](#15-api)
- [16. Helper Methods](#16-helper-methods)
- [17. AutoSSL](#17-autossl)
- [18. cPanel](#18-cpanel)
- [19. Going to Production](#19-going-to-production)
- [20. Long-running workers](#20-long-running-workers)
  - [20.1. php-application-server](#201-php-application-server)
- [21. Push Notifications](#21-push-notifications)
- [22. Pusher Channels](#22-pusher-channels)

---

## 1. Route

### HTTP Methods

```php
Route::get('/posts', [PostController::class, 'index']);
Route::post('/posts', [PostController::class, 'store']);
Route::put('/posts/{id}', [PostController::class, 'update']);
Route::patch('/posts/{id}', [PostController::class, 'update']);
Route::delete('/posts/{id}', [PostController::class, 'delete']);
Route::any('/ping', fn() => 'pong');   // matches any HTTP method
```

### Controller Syntax

Both forms are equivalent:

```php
Route::get('/', [WelcomeController::class, 'index']);
Route::get('/', 'WelcomeController@index');
```

The controller is resolved by `findFile()` — it searches recursively in `App/Controllers/`.

### URL Parameters

```php
Route::get('/posts/{id}', [PostController::class, 'show']);        // required
Route::get('/posts/{?id}', [PostController::class, 'show']);       // optional
Route::get('/posts/{id:int}', [PostController::class, 'show']);    // required, digits only
```

Handler parameters are matched **by name**, so `{id}` needs `$id`, not `$postId`.

A parameter may carry a type. **Omitting it is exactly the old behaviour** — `{id}` still
matches any segment.

| Type | Matches |
|---|---|
| `int` | `-?\d+` |
| `uint` | `\d+` |
| `float` | `-?\d+(.\d+)?` |
| `alpha` | letters |
| `alnum` | letters and digits |
| `slug` | letters, digits, `-` and `_` |
| `uuid` | a canonical uuid |

An unrecognised name constrains nothing, so a typo weakens a route rather than making it match
nothing at all. There is no `Route::where()` and no raw regex.

**A type that does not match is not a 404** — the route simply does not apply and the next one
gets its turn. That is the point:

```php
Route::get('/urun/{id:int}', [ProductController::class, 'show']);
Route::get('/urun/{slug}',   [ProductController::class, 'bySlug']);
// /urun/42 reaches the first, /urun/mavi-tisort falls through to the second
```

The type is split off the url when the route is registered, so `route('...', ['id' => 42])`
substitutes a plain `{id}` and the compiled route cache stays a table of strings.

There is **no route model binding**: rows are arrays, so `show(Post $post)` would hand an array
to a parameter typed as `Post` and TypeError before the body runs. Take the id and look the row
up.

### Dependency Injection

Class-typed parameters in route callbacks are automatically resolved via Reflection:

```php
Route::get('/posts', function (PostRepository $repo) {
    return $repo->all();
});
```

This is a bare `new $type`, not a container — the class must be constructible with no
arguments. It is how `Request` subclasses are injected and validated.

URL parameters arrive as **named** arguments, so the handler's parameter name must match the
placeholder: `/posts/{id}` needs `$id`, not `$postId`.

The controller itself is built as `new $class($method)` — the constructor receives the name of
the method about to run, as a string. Accept it or leave the parameter off.

### Redirect

```php
Route::redirect('/old-url', '/new-url');   // issues a 302
```

### Resource

```php
Route::resource('/posts', PostController::class);
```

Registers 8 routes automatically — 7 named, plus the unnamed PUT:

| URL | HTTP Method | Controller Method | Route Name |
|---|---|---|---|
| /posts | GET | index() | posts.index |
| /posts | POST | store() | posts.store |
| /posts/create | GET | create() | posts.create |
| /posts/{id} | GET | show($id) | posts.show |
| /posts/{id}/edit | GET | edit($id) | posts.edit |
| /posts/{id} | PATCH | update($id) | posts.update |
| /posts/{id} | PUT | update($id) | *(unnamed)* |
| /posts/{id} | DELETE | delete($id) | posts.delete |

A route name is the table's array key, so naming both PATCH and PUT would have one overwrite
the other — the PUT route is deliberately left unnamed. The destroy method is **`delete`**.

`resource()` takes exactly two arguments: there is no `->only()`, `->except()` or `->names()`.
For a subset, write those routes individually.

**Write the root and resource routes last.** `Route::resource('/', HomeController::class)`
registers `/{id}`, which matches every one-segment url and lets `show()` claim it — that is
the point of mounting a resource at the root, and it means anything more specific must be
defined above it. `route/dynamic/` is included after `route/web.php`, so a one-segment route
there can never win against a root resource.

```php
php terminal make controller PostController --resource   # emits exactly these seven methods
```

### Named Routes

```php
Route::get('/posts/{id}/edit', [PostController::class, 'edit'])->name('posts.edit');

route('posts.edit', ['id' => 5]);        // returns full URL: https://example.com/posts/5/edit
Route::find('posts.edit', ['id' => 5]);  // same
Route::find('posts.edit', [], true);     // returns bool — does this route exist?
```

### Groups

`pre()` sets a URL prefix **and** a route name prefix. Both accumulate when nested.

```php
Route::pre('/admin')
    ->middleware([Auth::class, IsAdmin::class], fn($declines) => abort(403))
    ->noCSRF()
    ->group(function () {

        // URL: /admin/dashboard  — name: admin.dashboard
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        // URLs: /admin/posts, /admin/posts/{id}, ...
        // Names: admin.posts.index, admin.posts.store, admin.posts.show, ...
        Route::resource('/posts', PostController::class);

        // Nested pre — prefix keeps accumulating
        Route::pre('/settings')->group(function () {
            // URL: /admin/settings/general  — name: admin.settings.general
            Route::get('/general', [SettingsController::class, 'general'])->name('general');
        });
    });
```

`route()` always expects the full name:

```php
route('admin.posts.show', ['id' => 5]);   // https://example.com/admin/posts/5
route('admin.settings.general');
```

```php
Route::has('/admin');   // true if the current URI contains '/admin'
```

**Splitting the name from the URL.** `pre()` takes a second argument that replaces the name
segment for that level, so a URL can change without touching a single `route()` call site:

```php
Route::pre('/devices', '/assets')->group(fn() => Route::get('/list', …)->name('list'));
// URL /devices/list  —  name assets.list

Route::pre('/panel', '')->group(...);   // URL prefix that adds nothing to the name
```

That is what makes a translated URL practical:

```php
Route::pre('/' . _l('routes.admin.route'), '/admin')->group(function () {
    Route::resource('/posts', Admin\PostController::class);   // always admin.posts.*
});
```

The global middlewares run before the route files, so `_l()` already knows the visitor's
locale. **This cannot be cached** — the route cache stores URLs as literal strings, so it
would freeze whatever language the CLI had. Put groups like this in `route/dynamic/`, or leave
`route.caching` off if most of the routing is dynamic.

### Forms

```html
<!-- POST -->
<form method="POST">
    <?= csrf() ?>
    ...
</form>

<!-- PUT / PATCH / DELETE via hidden field -->
<form action="/posts/1" method="POST">
    <?= csrf() . inputMethod('PATCH') ?>
    ...
</form>
```

`inputMethod()` renders `<input type="hidden" name="_method" value="PATCH" />`.

---

## 2. Model & DB

### Model Definition

```php
class Post extends Model
{
    use softDelete;

    public $table      = 'posts';
    public $db         = 'local';        // connection name from database/connections.php; defaults to first
    public $guard      = ['secret'];     // columns left out when the query names none itself
    public $primary    = 'id';           // auto-detected from schema if omitted
    public $deleted_at = 'deleted_at';   // used by softDelete trait; declared here it overrides config/model.php
    // public $deleted_at_type = 'bool'; // likewise; config default 'date' (also when the key is missing)
    // created_at / updated_at are not set by the model: the migration's `timestamps`
    // gives them DEFAULT CURRENT_TIMESTAMP / ON UPDATE. Their names are global,
    // in config/model.php (`consts`), not per model.
}
```

**`$guard` only applies while the query names no columns of its own.** It works by
expanding `SELECT *` into the column list minus the guarded ones, so an explicit
`select('*')` - or `select('id, password')` - is sent as written and the guarded
column comes back. Guard is a default, not an access rule: for anything that must never
leave the table, leave it out of the select.

### CRUD

```php
$p = new Post;

$p->get();                              // all rows, each one an array
$p->first();                            // first row or empty array
$p->firstOrFail();                      // first row or abort(404)
$p->firstOrFail('Custom message');      // first row or abort(404) with message
$p->find(1);                            // find by primary key
$p->findOrFail(1);                      // find or abort(404)
$p->count();                            // row count (int)
$p->where('slug', $slug)->updateOrInsert(['title' => 'Hi']);
// the where() decides both: is there a row (update it) or not (insert). Without
// one it finds the first row and the update runs unfiltered - every row rewritten

// insert() returns the full inserted row, or the affected row count
$row = $p->insert(['title' => 'Hello', 'user_id' => 1]);
$p->insert(['title' => 'Hello'], just_insert: true);   // skip re-fetch, returns int

$p->where('id', 1)->update(['title' => 'Hi']);   // returns affected rows (int)
$p->where('id', 1)->delete();                    // returns affected rows (int)
```

### WHERE

```php
// Equality
$p->where('status', 'published')->get();
$p->where('views', '>', 100)->get();           // any comparison operator

// OR connector
$p->where('status', 'published')->whereOr('status', 'featured')->get();

// Negation
$p->whereNot('status', 'deleted')->get();       // status != 'deleted'
$p->whereNot('name', 'LIKE', '%test%')->get();  // name NOT LIKE '%test%'
$p->whereOrNot('status', 'hidden')->get();      // OR status != 'hidden'

// IN / NOT IN
$p->whereIn('id', [1, 2, 3])->get();
$p->whereNotIn('id', [1, 2, 3])->get();
$p->whereIn('id', [1, 2, 3], 'OR')->get();   // OR id IN (...)
$p->whereIn('id', [])->get();               // empty list: matches nothing (whereNotIn([]): everything)

// BETWEEN / NOT BETWEEN
$p->whereBetween('views', 10, 100)->get();
$p->whereNotBetween('created_at', '2024-01-01', '2024-12-31')->get();

// Raw SQL — use named bindings
$p->whereRaw('(id = :a OR id = :b)', ['a' => 1, 'b' => 2])->get();
$p->whereRaw('YEAR(created_at) = :y', ['y' => 2024])->get();

// Search box — needs `fulltext` on the columns in the migration (§2.5)
$p->search(['title', 'body'], $_GET['q'] ?? '')->paginate(20);   // every word, in any column; blank: no condition

// Grouped WHERE — array of conditions wrapped in parentheses
$p->where([
    ['status', 'published'],
    ['views',  '>',  50, 'OR'],   // 4th element sets the connector inside the group
])->get();
// generates: WHERE (status = 'published' OR views > 50)
```

### Query Building

```php
// SELECT specific columns
$p->select('id, title, created_at')->get();
$p->select(['id', 'title'])->get();

// ORDER BY — pass an associative array
$p->orderBy(['created_at' => 'DESC'])->get();
$p->orderBy(['views' => 'DESC', 'id' => 'ASC'])->get();

// GROUP BY — pass an array
$p->groupBy(['user_id'])->get();

// HAVING — same syntax as where
$p->groupBy(['user_id'])->having('total', '>', 5)->get();
$p->groupBy(['user_id'])->havingOr('total', '<', 2)->get();
$p->groupBy(['user_id'])->havingNot('total', 0)->get();   // total != 0
$p->groupBy(['user_id'])->havingOrNot('total', 0)->get();

// LIMIT — limit(offset, count) or limit(count)
$p->limit(10)->get();               // take 10
$p->limit(20, 10)->get();           // skip 20, take 10

// JOIN — type: INNER / LEFT / RIGHT / FULL OUTER
$p->join('LEFT', Comment::class, 'comments.post_id = posts.id')->get();
$p->join('INNER', User::class, 'users.id = posts.user_id')->select('posts.*, users.name as author')->get();

// Fetch type
$p->fetchType('unique')->get();     // keyed by the FIRST selected column (PDO::FETCH_UNIQUE) - put the key first in select()
$p->fetchType('keypair')->get();    // PDO::FETCH_KEY_PAIR (first col => second col)

// Disable relation closures on result rows (performance)
$p->closureMode(false)->get();

// Debug — dumps executed SQL + EXPLAIN ANALYZE to /db-debug/ and stdout
$p->sqlDebug(true)->where('id', 1)->first();
```

### Pagination

```php
$result = (new Post)
    ->where('status', 'published')
    ->orderBy(['created_at' => 'DESC'])
    ->paginate(
        per_page: 20,
        page_id:  'page',      // query string param name (?page=2)
        cache_id: 'pub_posts'  // cache the total count in session (optional)
    );

// $result keys:
// 'items'        → the rows of the current page
// 'item_count'   → total row count
// 'shown'        → e.g. "21 / 40" (range shown on this page)
// 'start'        → start index of current page
// 'per_page'     → rows per page
// 'page_count'   → total number of pages
// 'current_page' → current page number
// 'links'        → Closure — call $result['links']() to render pagination view
```

**Real order** — once a list is sorted by the user, the per-page counter
(`$result['start']++`) no longer tells you where a row actually sits.
`withRealOrder()` adds the row's position in the table's default order as a
column:

```php
$result = (new Post)
    ->withRealOrder()                          // adds 'real_order'
    ->orderBy(['title' => 'ASC'])
    ->paginate(20);

// in the view
foreach ($result['items'] as $item) echo $item['real_order'];
```

```php
$p->withRealOrder();                  // 'real_order', newest row = 1 (id DESC)
$p->withRealOrder('rank');            // custom column name
$p->withRealOrder('rank', 'ASC');     // oldest row = 1
// on a softDelete model the rank counts only the visible rows
```

It compiles to an index-only correlated count over the primary key, so only
the index is read, never the table data:

```sql
(SELECT COUNT(*) FROM posts zf_ro WHERE zf_ro.id >= posts.id) AS real_order
```

Position in the chain does not matter, and it composes with `select()`.
`paginate()` strips it before running its COUNT query.

Note that the subquery repeats no `WHERE` clause on purpose: the number is the
row's position in the whole table, not within the active filter. Ranking inside
a filter would mean duplicating every condition into the subquery.

```php
// In the view:
echo $result['links']();                            // uses framework.pagination.default-view
echo $result['links']('partials.my-pagination');    // custom view
```

Up to 15 pages the shipped view lists them all; a longer list is cut to nine entries, `1 ... 48 49 [50] 51 52 ... 414`.
A view of your own gets every page in `$pages`, as before. A page that never shows the total (load on scroll) does
not need `paginate()`: `limit($start, $count)->get()` skips its COUNT, which on a large table is the slowest query on the page.

### Large Tables

`get()` holds the whole result in memory. A job that walks a table takes it in pieces:

```php
$done = (new Order)->where('paid', 0)->with('user')->chunk(1000, function (array $orders) {
    foreach ($orders as $order) remind($order);
    // return false; stops
});
```

Each piece starts after the last key of the one before (`id > ?`, not `OFFSET`), so the last piece costs what the
first did, and rows the callback updates or deletes do not make it skip others. 800,000 rows at 5,000 a
time hold about 5 MB. The rows are the ones `get()` returns, relations and closures included;
`closureMode(false)` is worth writing here.

The order is the primary key's and `orderBy()` is not read. `limit($n)` caps the total. A table without a primary
key names a column as the third argument: unique, indexed, never `NULL`. `groupBy()` / `having()` throw.
MongoDB models have the same `chunk($size, $callback)`, in `_id` order.

### Row Access

Every row returned by `get()`, `first()`, `find()`, and `insert()` is a plain PHP
array (`PDO::FETCH_ASSOC`). Relation methods and the row-level `update`/`delete`
are added to it as closures under their own keys.

```php
$post = (new Post)->find(1);

// Columns
$post['title'];
$post['user_id'];

// Relation closures defined on the model
$post['comments']();     // invokes Post::comments(array $row)
$post['author']();       // invokes Post::author(array $row)

// Row-level update / delete (scoped to the primary key of this row)
$post['update'](['title' => 'Updated']);
$post['delete']();
```

There is no object syntax: `$post->title` reads a property off an array and gives
you `null` with a warning. Use `closureMode(false)` for a query whose rows you only
want to read — it skips binding the closures entirely, on the rows `with()` loads too.

Watch out when serialising. `json_encode()` does not fail on the closures, it
encodes each one as `{}`, so an API response would carry `"update":{}` alongside
the real columns. Drop them first:

```php
json_encode(array_filter($post, fn($v) => !$v instanceof Closure));
```

### Column Introspection

```php
$p = new Post;
$p->columns();              // ['id', 'title', 'body', ...] — respects $guard
$p->columnsLength();        // ['title' => 200, 'body' => 65535, ...]
$p->compareColumnsLength(['title' => str_repeat('x', 300)]);
// returns ['title' => ['length' => 300, 'excess' => 100, 'max' => 200]]
```

---

### 2.1. Auth

```php
// Attempt login — checks credentials against the users table
Auth::attempt(['email' => 'user@example.com', 'password' => 'secret']);
Auth::attempt(['email' => 'user@example.com', 'password' => 'secret'], staymein: true);
// staymein: true sets a persistent cookie (auth-stay-in): the user's api_token plus a
// trace of the password hash, so the cookie stops working when the password changes
// Without it, the session ends after a day: auth-token carries a signed expiry (id|expires|hmac),
// so a copied cookie stops working then too. With it, auth-stay-in issues a fresh one each day.

// Login directly from a user row (e.g. after OAuth, or a password you verified yourself)
Auth::login($userRow);
Auth::login($userRow, staymein: true);   // same remember-me cookie attempt() writes; api_token fetched if the row lacks it

// Login via api_token value
Auth::token_login('api_token_string');

// Logout — clears session/cookie tokens
Auth::logout();

// Signing in and out (login(), attempt(), logout()) gives the session a new id and new CSRF
// tokens; its contents (alerts...) move along. Only ids the server issued are accepted
// (session.use_strict_mode). A page that posts again without reloading after an AJAX sign-in
// holds a stale token: main.js reloads on the 406.

Auth::check();   // bool — is a user currently authenticated?
Auth::user();    // the authenticated user's row, or false - without User::$guard columns (password)
Auth::id();      // int|null — authenticated user's id

// Hash a password using the configured method (bcrypt / md5 / crypter)
Auth::encodePassword('plain-password');

// Drop the cached user row after updating the current user (no-op without Redis)
Auth::forgetCache();
```

**Three things about `attempt()`:**

1. The key named by `special_columns['password']` is verified; **every other key becomes a
   `where()`** on the users table. So the array means "find the user by these columns, then
   check this password".
2. **With no password key there is no password check** — `Auth::attempt(['id' => 7])` logs that
   user in. That is the impersonation path, and it means you must never pass unfiltered input:
   `Auth::attempt(request())` with a body of `{"id":1}` logs the caller in as user 1. Name the
   fields explicitly.
3. **It returns `false` when someone is already logged in.** A false result is not always bad
   credentials; call `Auth::logout()` first if you mean to switch users.

Always write passwords through `Auth::encodePassword()` rather than `password_hash()` directly,
or changing `passwordencode` silently breaks every login.

**Password encode method** is configured via `App\Models\User::$special_columns['passwordencode']`:

```php
// bcrypt (recommended)
public $special_columns = ['email' => 'email', 'password' => 'password', 'passwordencode' => 'bcrypt'];

// md5
public $special_columns = [..., 'passwordencode' => 'md5'];

// Crypter (default)
public $special_columns = [..., 'passwordencode' => 'crypter'];
```

---

### 2.2. Relations

Relation methods are defined on the model and accept `array $row` (the current row). They are automatically bound as closures onto every row, callable as `$row['posts']()`.

```php
class User extends Model
{
    // One-to-many: user has many posts
    public function posts(array $row): array
    {
        return $this->hasMany(Post::class, $row['id'], 'user_id');
    }

    // One-to-one: user has one profile
    public function profile(array $row): ?array
    {
        return $this->hasOne(Profile::class, $row['id'], 'user_id');
    }

    // Count without loading
    public function postsCount(array $row): int
    {
        return $this->hasManyCount(Post::class, $row['id'], 'user_id');
    }

    // Check existence without loading
    public function hasPosts(array $row): bool
    {
        return $this->hasRelation(Post::class, $row['id'], 'user_id');
    }

    // Has-many through: Country -> User -> Post
    public function posts(array $row): array
    {
        return $this->hasManyThrough(Post::class, User::class, $row['id'], 'country_id', 'user_id');
    }
}

class Post extends Model
{
    // belongsTo: post belongs to a user
    public function author(array $row): ?array
    {
        return $this->belongsTo(User::class, $row['user_id']);
    }

    // Many-to-many through pivot table
    public function tags(array $row): array
    {
        return $this->belongsToMany(Tag::class, 'post_tag', $row['id'], 'post_id', 'tag_id');
    }

    // Many-to-many with pivot columns included in result
    public function tagsWithMeta(array $row): array
    {
        return $this->belongsToManyWithPivot(
            Tag::class, 'post_tag', $row['id'],
            'post_id', 'tag_id',
            ['assigned_at', 'weight']   // pivot columns returned as pivot_assigned_at, pivot_weight
        );
    }

    // Polymorphic: post has many comments (via commentable)
    public function comments(array $row): array
    {
        return $this->morphMany(Comment::class, 'commentable', $row['id']);
    }

    // Polymorphic many-to-many: post has many tags via taggables pivot
    public function polyTags(array $row): array
    {
        return $this->morphToMany(Tag::class, 'taggable', $row['id']);
    }
}

class Comment extends Model
{
    // Inverse of morphMany — resolves the parent model dynamically from _type / _id columns
    public function commentable(array $row): ?array
    {
        return $this->morphTo($row, 'commentable');
        // reads $row['commentable_type'] and $row['commentable_id']
    }
}
```

**Calling relations on rows:**

```php
$user = (new User)->find(1);
$posts   = $user->posts();       // calls User::posts(['id' => 1, ...])
$profile = $user->profile();

$post = (new Post)->find(1);
$tags = $post->tags();
$author = $post->author();
```

**Eager loading — `with()`**

Calling a relation closure per row is one query per row. On a 20-row listing
that is 20 extra queries; on a 100-row one, 100. `with()` collects what every
row would ask for and answers all of them in a single query:

```php
$users = (new User)->with('profile', 'posts')->paginate(20);

// in the view - a value, not a call
foreach ($users['items'] as $user) {
    echo $user['profile']['bio'];
    foreach ($user['posts'] as $post) echo $post['title'];
}
```

```
without with() : SELECT users … + 20 × profile + 20 × posts   = 41 queries
with()         : SELECT users … + WHERE user_id IN (…) × 2    =  3 queries
```

An eager loaded relation is replaced by its **value**, so `$user['posts']` is
the array itself — no `()`. Rows with no match get `[]` for a to-many relation
and `null` for a to-one. The closure answers a missing to-one with `[]`, so
`count($row['profile'])` or `$row['profile'] === []` has to change with it.
The rows are read once, up front: a loop that writes the related table reads
the old value.

Works with `hasOne`, `hasMany` and `belongsTo`. Pivot, morph and through
relations stay lazy and keep working through their closure exactly as before,
so `with()` on one of those is harmless — just not batched.

---

### 2.3. Pivot Operations

```php
// attach — insert a pivot record
$user->attach('user_roles', 'user_id', $userId, 'role_id', $roleId);
$user->attach('user_roles', 'user_id', $userId, 'role_id', $roleId, ['assigned_at' => date('Y-m-d')]);

// detach — remove a specific pivot record
$user->detach('user_roles', 'user_id', $userId, 'role_id', $roleId);

// detach all — remove all pivot records for this model
$user->detach('user_roles', 'user_id', $userId);

// sync — replace all existing pivot records with the given IDs (runs in a transaction)
$user->sync('user_roles', 'user_id', $userId, 'role_id', [1, 2, 3]);
$user->sync('user_roles', 'user_id', $userId, 'role_id', [1, 2, 3], ['assigned_at' => date('Y-m-d')]);

// toggleAttach — attach if missing, detach if present
$user->toggleAttach('user_roles', 'user_id', $userId, 'role_id', $roleId);
```

---

### 2.4. Observers

```php
// App/Models/Post.php
class Post extends Model
{
    public $observe = PostObserver::class;
}

// App/Observers/PostObserver.php
class PostObserver extends Observer
{
    // called before insert — return modified $args to change what gets inserted
    public function oninsert(array $args): array  { return $args; }

    // called after successful insert — $args is the inserted row
    public function oninserted(array $args): void { }

    // called before update — return modified $args to change what gets updated
    public function onupdate(array $args): array  { return $args; }

    // called after successful update
    public function onupdated(array $args): void  { }

    // called before delete. A soft delete fires this pair too - not the
    // update pair, although it writes through an UPDATE
    public function ondelete(array $args): void   { }

    // called after successful delete
    public function ondeleted(array $args): void  { }
}
```

```bash
php terminal make observer PostObserver
```

---

### 2.5. Migrations

A table that is not there yet is created whole, columns and indexes in one statement. If the
server refuses it, the columns are added one by one instead, so the output names the wrong one
and the rest are there. An existing table is changed column by column.

```php
// database/migrations/Posts.php
namespace Database\Migrations;

class Posts
{
    static $storageEngine = 'InnoDB';
    static $charset       = 'utf8mb4_general_ci';
    static $table         = 'posts';
    static $db            = 'local';

    public static function columns(): array
    {
        return [
            'id'         => ['primary'],
            'user_id'    => ['bigint', 'required'],
            'title'      => ['varchar:200', 'charset:utf8mb4_general_ci'],
            'body'       => ['text', 'nullable'],
            'status'     => ['varchar:20', 'default:draft'],
            'views'      => ['int', 'default:0'],
            'score'      => ['decimal', 'nullable'],
            'published_at' => ['datetime', 'nullable'],
            'timestamps',     // shorthand: adds created_at + updated_at
            'softDelete',     // shorthand: adds deleted_at
        ];
    }
}
```

**Column options:**

| Option | SQL equivalent |
|---|---|
| `primary` | INT AUTO_INCREMENT PRIMARY KEY |
| `primary:noincrement` | PRIMARY KEY without AUTO_INCREMENT (aliases: `noai`, `false`) |
| `bigint` | BIGINT |
| `int` | INT |
| `smallint` | SMALLINT |
| `tinyint` | TINYINT |
| `bool` | TINYINT(1) |
| `varchar` / `varchar:N` | VARCHAR(255) / VARCHAR(N) |
| `char` / `char:N` | CHAR(50) / CHAR(N) |
| `uuid` | CHAR(36) — textual uuid |
| `text` | TEXT |
| `longtext` | LONGTEXT |
| `json` | JSON |
| `decimal` / `float` / `real` | DECIMAL / FLOAT / REAL |
| `date` / `datetime` / `time` | DATE / DATETIME / TIME |
| `required` | NOT NULL |
| `nullable` | NULL |
| `default:VALUE` | DEFAULT VALUE (quoted unless numeric or CURRENT_TIMESTAMP) — bare `default` is DEFAULT NULL; `default:NULL` would be the 4-letter string |
| `default:(EXPRESSION)` | DEFAULT (EXPRESSION) verbatim — MySQL 8.0.13+ expression default, e.g. `default:(UUID())` |
| `onupdate` | appends ON UPDATE CURRENT_TIMESTAMP — place it **after** a `default:` option, it extends that clause |
| `unique` | UNIQUE KEY |
| `unique:group_name` | composite UNIQUE (groups columns with the same name) |
| `index` | INDEX |
| `index:group_name` | composite INDEX |
| `fulltext` / `fulltext:group_name` | FULLTEXT index for `search()` (PostgreSQL: GIN over `to_tsvector`) |
| `charset:utf8mb4_general_ci` | per-column CHARACTER SET + COLLATE |
| `timestamps` | adds `created_at DATETIME` + `updated_at DATETIME` |
| `softDelete` | adds `deleted_at DATETIME NULL` |

**Searching:** `LIKE '%word%'` reads the whole table, twice under `paginate()`. `search($columns, $term)`
uses the `fulltext` index instead; `$columns` are all the columns of one group, in any order. Words match
from their beginning (`serv` finds `servis`, `rvis` does not), and what the visitor types is never an
operator. On 10,000 rows a word found in one row took 0.2 ms instead of 5; a word found in *every* row
took 17 ms instead of 2, so keep `LIKE` for small tables and for matching inside a word.

**Suggested indexes:** `/profiling/queries` writes what it suggests beside `columns()`, by the real
column names, so `timestamps` and `softDelete` columns can be indexed too:

```php
# added from profiling suggestions
static $suggested_indexes = [
    'orders_status_created' => ['status', 'created_at'],
];
```

`db migrate` creates each as `idx_<name>` in exactly that column order, which `index:group_name` can
not do: it follows the order the columns are declared in. An index that is there as declared is left
alone, one that differs is built again, and one that is in neither place does not survive a migrate.

**Non auto-increment primary keys:**

```php
// uuid primary key, populated by MySQL itself
'id'  => ['uuid', 'primary:noincrement', 'required', 'default:(UUID())'],

// natural key (product code, iso code, slug ...)
'code' => ['varchar:32', 'primary:noincrement', 'required'],
```

`AUTO_INCREMENT` only applies to integer columns, so a bare `primary` on a
`uuid` / `char` / `varchar` column drops the increment automatically instead of
failing the migration with error 1063. Writing `primary:noincrement` is still
preferred — it states the intent. `insert()` on such a table returns the row by
the key you supplied, since there is no `lastInsertId()` to read.

Column names are compared case-insensitively, as MySQL does: renaming `email` to
`Email` in `columns()` modifies the column, it does not drop and re-add it.

```bash
php terminal db migrate                   # apply pending migrations
php terminal db migrate --fresh           # drop every MIGRATED table and re-run (tables with no migration file stay)
php terminal db migrate --fresh --seed    # drop + migrate + seed
php terminal db migrate --module=blog     # only migrate the 'blog' module
php terminal db migrate --all             # include all modules
php terminal db migrate --no-ask          # drop the columns the migration no longer has without asking
php terminal db migrate --convert-charset # bring existing text columns and the table default to $charset
php terminal db diff                      # what the database and the migrations disagree on; changes nothing
php terminal db diff --prune              # the same list, then asks and drops the tables and columns with no migration
```

What `db migrate` does with each table, in order:

```mermaid
flowchart TB
    subgraph Decide["1 · is there work?"]
        direction LR
        A["migration class<br/>on its connection"] --> B{"table exists,<br/>no --fresh?"}
        B -- "no" --> C["DROP TABLE IF EXISTS ·<br/>CREATE TABLE"]
        B -- "yes" --> D["collations compared<br/>with $charset"] --> E{"file changed · column<br/>missing · --force ·<br/>charset to convert?"}
        E -- "no" --> UP["up to date,<br/>skipped"]
    end

    subgraph Apply["2 · the table"]
        direction LR
        F["each column<br/>ADD, or MODIFY<br/>if it exists"] --> G["indexes that differ<br/>from the declared ones:<br/>unique · index ·<br/>$suggested_indexes"] --> H["columns not in<br/>the migration: asks,<br/>then drops"] --> I["table default<br/>collation, with<br/>--convert-charset"] --> J["storage engine ·<br/>PostgreSQL<br/>onupdate triggers"]
    end

    subgraph Finish["3 · afterwards"]
        direction LR
        K["schema cache<br/>cleared"] --> S["oncreateSeeder()<br/>if the table<br/>was created"] --> L["last-migrate.json"]
    end

    Decide -- "created, or work to do" --> Apply --> Finish
```

Without `--convert-charset` a collation that differs is only reported, and counted again at the end
of the run. An index that is neither on a column (`unique`, `index`) nor in `$suggested_indexes` does
not survive a migrate of its table.

**A column taken out of a migration is not dropped until somebody says so.** The migrate names the
columns and asks; anything but `Y` keeps them. Where nobody can answer (a deploy script, cron, CI, the
web terminal) they stay and are listed, on every run after that too. `--no-ask` drops them without the
question, data included, also from a table that is otherwise up to date; that is the flag for a deploy
that means it. A column that stays and is `NOT NULL` without a default is pointed out: the application
no longer fills it, so an insert fails. Renaming a column in a migration is an add and a leftover: copy
the data over before the old one goes. `--fresh` does not ask, it drops the whole table.

Two migrations may share a table. Neither treats the other's columns as leftovers.

**On a large table** a change is made without stopping reads and writes where the server can: MySQL is
asked for `ALGORITHM=INSTANT`, then for `LOCK=NONE`, and only then for the copy that holds writes, which
is announced from about 100,000 rows. A change of type is the usual one that needs it. PostgreSQL adds
and drops a column at once and builds an index of an existing table `CONCURRENTLY`; a change of type
that rewrites the table holds it. `ALTER TABLE ... ENGINE` runs only when the engine differs.

`db diff` reads every migration, modules included, and lists per connection: tables with no
migration (`db migrate` leaves them alone), columns with no migration (the next `db migrate` of
that table asks to drop them, and with `--no-ask` does), tables and columns the migrations have but the
database does not, and collations that differ from `$charset` / `charset:` - those `--convert-charset`
would convert apart from those it refuses. `--db=x` compares one connection, `--path=sub` one folder
of migrations.

`--prune` drops the first two of those lists, tables and columns with no migration, after the list
and a `Y` naming the database. There is no undo and no flag that skips the question, so take a
`db backup` first. It refuses to run where nobody can answer (the web terminal, no `readline`), and
when a migration could not be read, since its table would look unneeded. Views stay, and foreign key
checks stay on: a table something still points at stays, with the reason. A table is only called
unneeded if no migration on any connection reaching that database declares it, whatever the case of
its name. Under `--path` it drops columns only.

`$charset` applies to existing tables too. A column `ADD`ed or `MODIFY`ed gets the migration's
collation (`charset:` first, then `$charset`); with neither it keeps the one it has, instead of
falling to the table's default. `json` columns have none.

A table that already differs is listed, with a reminder at the end of the run, and waits for
`--convert-charset`, which
`MODIFY`s the columns that differ and then sets the table's default. It never goes through `CONVERT
TO`, so a column's own `charset:` is respected.

- **Same character set, other collation** (`utf8mb4_unicode_ci` -> `utf8mb4_general_ci`): the bytes
  do not change. Sorting and comparing do, so a `unique` column can collide (`ß` and `s`): that
  column fails with the error and keeps its data, and the table default waits for the next run.
- **`ascii` / `utf8mb3` -> `utf8mb4`**: also safe; a wider index can still be refused.
- **Any other change of character set** (`utf8mb4` -> `utf8mb3`, `latin1`): refused, with or without
  the flag. It can turn characters into `?` without an error. The column stays as it is; convert it
  by hand after a backup.

Take a backup first anyway (`php terminal db backup`): columns convert one by one, not atomically.

---

### 2.6. Seeders

```php
// database/seeders/PostsSeeder.php
namespace Database\Seeders;

class PostsSeeder
{
    public function destroy(): static
    {
        (new Post)->delete();
        return $this;
    }

    public function seed(): void
    {
        (new Post)->insert([
            'title'   => 'Hello World',
            'user_id' => 1,
            'status'  => 'published',
        ]);
    }
}
```

```bash
php terminal db seed
```

---

### 2.7. Transactions

On MySQL this requires InnoDB - MyISAM ignores a transaction silently, which is
exactly what the guard catches. On PostgreSQL every table is transactional and
the guard stays out of the way.

```php
$user = new User;
$user->beginTransaction();
try {
    $user->insert(['name' => 'Alice', 'email' => 'alice@example.com']);
    $user->where('id', 99)->update(['status' => 'inactive']);
    $user->commit();
} catch (\Throwable $e) {
    $user->rollback();
    throw $e;
}
```

If the server drops the connection in the middle, the query that notices throws, every
later one on that connection throws too, and `commit()` refuses: the first half is
already gone, and half a transaction must not be kept. `rollback()` closes it and the
connection opens again. The `try/catch` above is all it takes.

A connection key that was pointed at another database meanwhile (a cron walking its
tenants) is not followed: an instance kept from the previous one gets the error, not the
next tenant's data.

---


### 2.8. PostgreSQL

A `pgsql:` DSN in `database/connections.php` is the whole switch — the driver
is picked from the connection (`Drivers/pgsql.php`), and models, relations,
eager loading, soft delete, pagination, the validator and the scheme cache all
answer as they do on MySQL. Enable `extension=pdo_pgsql` in php.ini.

```php
'pg' => ['pgsql:host=127.0.0.1;port=5432;dbname=app', 'app_user', 'secret', 'options' => [
    [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
    [\PDO::ATTR_EMULATE_PREPARES, true],
    [\PDO::ATTR_PERSISTENT, true],
    [\PDO::ATTR_TIMEOUT, 2],
]],
```

Keep `ATTR_EMULATE_PREPARES` on: without it every query is prepared on the server and then run,
two round-trips for one. Measured on one core: 2148 → 2695 requests/s reading one row, 1602 → 2185
reading mostly lists.

What the driver translates so your code does not have to:

| you write | PostgreSQL gets |
|---|---|
| `limit(20, 10)` | `LIMIT 10 OFFSET 20` |
| `where('name', 'LIKE', '%ali%')` / `NOT LIKE` | `ILIKE` / `NOT ILIKE` — case-insensitive, as MySQL's collations make LIKE |
| `where('id', 'LIKE', '%1%')` on a number or a date | `CAST(id AS TEXT) ILIKE` |
| `insert([...])` | `INSERT ... RETURNING *` — the row comes back in **one** round-trip, serial key or not |
| `insert(['id' => 40, ...])` | the same, and the identity is moved past 40, as AUTO_INCREMENT does by itself |
| `->limit(1)->update()` / `->delete()` | the rows are picked by a `SELECT` inside; an `orderBy()` without a limit is left out |
| migration `json` | `JSONB` (the indexed form) |
| migration `datetime` / `longtext` / `tinyint` / `bool` / `float`, `real` | `TIMESTAMP` / `TEXT` / `SMALLINT` / `SMALLINT` / `DOUBLE PRECISION` |
| migration `primary` | `PRIMARY KEY GENERATED BY DEFAULT AS IDENTITY` |
| migration `onupdate` | a `BEFORE UPDATE` trigger keeping the column current (no ON UPDATE clause exists); it goes when the flag goes |
| migration `unique:email` / `index` | `<table>_unique_email` — index names are per schema there, not per table |

`db migrate` speaks both dialects — add, modify (as `ALTER COLUMN TYPE` / `SET|DROP NOT
NULL` / `SET|DROP DEFAULT`), drop, indexes (`DROP INDEX`, identifiers quoted with `"`) and
`--fresh` all work; `charset:` flags, `$storageEngine` and column position (`AFTER`/`FIRST`)
are MySQL concepts and are ignored. What stays MySQL-only:
`db backup` and `db restore` (use `pg_dump`/`psql` — both commands say so), and a `default:(EXPRESSION)`
passes through verbatim, so write the expression in the target's own SQL
(`(UUID())` is MySQL; PostgreSQL spells it `(gen_random_uuid())`).

What is not translated, because PostgreSQL is right to refuse it: `''` or `find('abc')` on a
number column is an error, not `0` (cast, or validate with `type:int`); `having()` does not
know an alias of `select()` — write `having('COUNT(*)', '>', 2)`; and once a statement fails
inside a transaction, every one after it does too until `rollback()`.

Name tables and columns in lower case (the convention throughout this
document): identifiers go to the server unquoted and PostgreSQL folds them.
`tests/pgsql.php` runs the whole surface against a live server and
`tests/migrate-create.php` the migrations — `php terminal tests run pgsql`, `php terminal tests run migrate-create`.


### 2.9. MongoDB

Not a DB driver — DB's contract is building SQL, and none of it has a Mongo
meaning. Instead the same *shape*: `Mongo` is to collections what `DB` is to
tables — static side owns the connections, instance side is one query — and
`MongoModel extends Mongo` is as thin as `Model extends DB`. Built straight on
the `mongodb` extension (php.ini: `extension=mongodb`), no composer package —
the driver already pools per process and hands documents back as arrays.

```php
// database/mongoconnections.php - the sibling of connections.php: first entry
// is the default, a model picks another with `public $connection = 'name';`,
// an empty array means Mongo is off.
return [
    'mongo' => ['uri' => 'mongodb://127.0.0.1:27017', 'database' => 'app'],
];
```

```php
class Post extends MongoModel
{
    public $collection = 'posts';
    // public $guard   = ['secret'];          // hidden from get()/first(), like the SQL guard
    // public $observe = PostObserver::class;  // same hooks: oninsert(ed)/onupdate(d)/ondelete(d)

    public function comments($row) { return $this->hasMany(Comment::class, $row['_id'], 'post_id'); }
    public function author($row)   { return $this->belongsTo(User::class, $row['user_id']); }  // User may be a MySQL model

    public function indexes(): array            // php terminal mongo indexes creates these
    {
        return [['key' => ['at' => -1]], ['key' => ['email' => 1], 'unique' => true]];
    }
}

```

```bash
php terminal make mongomodel Post           # writes the skeleton above
php terminal mongo status                   # ping + server version
php terminal mongo indexes                  # creates every model's indexes(), re-runnable
```

The verbs read like the SQL side, rows are arrays, `_id` round-trips as its
24-hex string:

```php
(new Post)->where('level', 'error')->whereOr('level', 'warn')   // OR over the chain, as in SQL
          ->orderBy(['at' => 'DESC'])->limit(20, 10)->get();   // limit(offset, count)
(new Post)->with('comments', 'author')->get();  // eager: one $in query per relation
(new Post)->where('gone_at', 'IS NULL', null)->get();   // null, or not there at all; also 'IS NOT NULL'
(new Post)->orderBy(['at' => 'DESC'])->paginate(20);   // the SQL paginate() array, links closure included
(new Post)->insert(['title' => 'x']);          // the row back, _id filled in — one round-trip
(new Post)->where('_id', $id)->updateOrInsert(['title' => 'y']);   // a real upsert, one round-trip
(new Post)->where('_id', $id)->increment('views');                 // atomic; push()/pull() for arrays
(new Post)->distinct('level');   (new Post)->where(...)->exists();
(new Post)->where('at', '<', $cutoff)->delete();     // real deletion; no softDelete here
(new Mongo)->collection('posts')->where(...)->get();  // model-less, like new DB()->table()
```

**Relations cross the store.** `hasMany` / `hasOne` / `belongsTo` take the
same arguments as on `Model`, and the related class may be a `MongoModel` or
an SQL `Model`: a Mongo post can own comments in MySQL and a MySQL user can
own posts in Mongo, lazily or through `with()`, because every relation only
ever calls `where()`/`whereIn()`/`get()` — and both sides answer.

`unique:`/`exists:` validation rules work against a MongoModel untouched for
the same reason. Escape hatches when the verbs stop: `filter([...])` merges a
raw match document, `aggregate([...])` runs a pipeline. There are no joins,
no `whereRaw`, no migrations (`mongo indexes` covers the one thing a
deployment must create) — asking for them here would only pretend.

**A request value is not always a string.** PHP turns `email[$ne]=x` into `['$ne' => 'x']`, and
`where('email', $_POST['email'])` hands that to MongoDB as an operator: `{email: {$ne: 'x'}}`
matches every user but one. The same goes for `find($_GET['id'])`. Pass validated values
(`length:` / `email` reject arrays) or cast: `where('email', (string) request('email'))`. On the
SQL side an array value is only an "Array" string; here it is query syntax.

`tests/mongo.php` runs all of it against a live server:
`php terminal tests run mongo`.

### 2.10. Read Replicas

A second database server that follows the first can take the heavy reads: lists, searches, reports.
Writes do not get faster - every replica repeats them - and a single server gains nothing from this.

```php
// database/connections.php
'local' => ['mysql:host=10.0.0.1;port=3306;dbname=shop;charset=utf8mb4', 'shop', 'secret',
    'read'    => ['10.0.0.2', '10.0.0.3:3307'],   // or one: '10.0.0.2'
    'max-lag' => 10,                              // optional, seconds
    'options' => [...],
],
```

The models keep their one `$db`, and nothing changes until a query says so:

```php
(new Post)->replica()->where('status', 1)->paginate(20);   // may be a little behind
(new Post)->find($id);                                     // the primary, as always
(new Post)->insert([...]);                                 // the primary
```

**Why it is said and not guessed.** A replica is usually milliseconds behind, and minutes behind during a large
`ALTER` or `DELETE`. Sent there automatically, "save, redirect, show" shows the old row, a queued job does not find
the order it was pushed for, and a stock read as 5 is sold when it is 0. Only the code knows which read can do with
older rows. So: `replica()` on what a visitor would not notice; not on a stock, a balance, a basket, a sign-in or
anything read to decide a write.

- It holds for one query: `get()`, `first()`, `find()`, `count()`, `paginate()`, `chunk()`, and the relations `with()` loads for
  it. Not for SQL given to `prepare()`, the per-row closures or pivot relations.
- **The primary answers** without `read`, inside a transaction, when no replica can be reached, and when the
  replica fails the query (a column a migration has just added). One that is down is passed over for 10 seconds
  by every process, so its connect timeout is not paid on every request; each time is a `WARNING` in the log (§8.3).
- A request stays with the replica it first picked. The replica's connection opens with the first query that asks.
- `max-lag` asks the replica how far behind it is, once per request, and passes over one that is further, that
  stopped replicating or will not say. On MySQL the user needs `GRANT REPLICATION CLIENT ON *.*` there. Without `max-lag`
  a replica that stopped replicating is read from for as long as it answers. `php terminal inspect ready` shows
  the lag of each. Managed clusters that do not report it (Aurora) are used without it.
- In `beginQuery()` it throws: the reads inside `insert()` and `updateOrInsert()` go through there too.
- An entry of `read` is `host`, `host:port`, a whole dsn, or `[any of these, user, password]`. Database name, charset and options
  are the primary's. `MySQLcreateDatabase()` takes no `read`; add it to the entry it returns.

Replication itself is the server's: `CHANGE REPLICATION SOURCE TO` on MySQL, `pg_basebackup -R` on PostgreSQL. Put
`super_read_only=ON` in the replica's `my.cnf`, not only `SET GLOBAL`, which a restart forgets. What happens when the
**primary** goes down is not solved here either: every request connects to it. Promoting a replica belongs to the
database (InnoDB Cluster, Galera, Patroni, a managed service) and leaves the address in `connections.php` as it is.

MongoDB does this by its uri: `?readPreference=secondaryPreferred`.

---

## 3. View

```php
// From a controller:
return view('app.pages.posts.index', compact('posts'));   // resource/views/app/pages/posts/index.php
return View::view('app.pages.posts.index', ['posts' => $posts]);
```

`resource/views/` has a shape worth keeping: one directory per interface layer with that
layer's only layout as `main.php`, and every page group a directory containing `index.php`.

```
resource/views/app/main.php                        the layout pages extend
resource/views/app/pages/posts/index.php           list
resource/views/app/pages/posts/edit-or-create.php  one file for both
resource/views/errors/app/{main,404}.php           per-layer error pages
```

A page and its layout compile into **one file with a single `extract()`**, so they share every
variable — a value set in the layout is visible inside the sections and the other way round,
and a layout assignment overwrites what the controller passed under the same key. Name view
data specifically (`$post`, not `$item`).

Anything outside a `@section` in a template that `@extends` is emitted **after** the layout's
output - the `@extends` token is replaced by the compiled layout and the rest of the file
follows it. A `<?php ?>` block above `@section('body')` therefore runs too late for the section
to see its variables, and stray markup lands after `</html>`. Per-page setup goes **inside**
the section.

### Directives

```
@if($condition)       @elseif($other)      @else      @endif
@foreach($items as $item)                             @endforeach
@forelse($items as $item)                  @empty     @endforelse
@isset($var)                                          @endisset
@empty($var)                                          @endempty
@php                                                  @endphp
@include('partials.nav')
@extends('app.main')
@section('body')                                      @endsection
@yield('body')
@json($var)              — outputs json_encode($var)
@dump($var)              — var_dump($var); does not die
@dd($var)                — print_r($var); does not die either
@@if                     — a literal `@if` in the output; `@@` is the escape
{{ $var }}               — escaped echo (compiles to <?= e($var) ?>)
{!! $var !!}             — raw echo, for markup
{{-- comment --}}        — stripped before anything else parses
{{/* comment */}}        — the same thing, other spelling
```

`{{ }}` escapes, so it is the one to reach for without thinking. Anything that **returns**
markup — `inputMethod()`, `$posts['links']()`, a rendered partial — has to say so with
`{!! !!}`. `csrf()` is not one of them: it echoes its input tag and returns void, so both
spellings emit the same thing and `<?= csrf() ?>` is what the shipped views write.

> **Changed in 3.1.2.** `{{ }}` used to be a bare `<?= ?>` that escaped nothing, and `{!! !!}`
> did not exist. Upgrading an older project: every `{{ }}` that prints markup needs to become
> `{!! !!}`, or it will render as visible text. Plain values need no change.

**These do not exist** and are printed into the page verbatim if you write them:
`@for` `@while` `@switch` `@csrf` `@method` `@auth` `@guest` `@push` `@stack`
`@component` `@each`. Use `<?php for (…): ?>`, `<?= csrf() ?>`, `<?= inputMethod('PATCH') ?>`.

A comment is removed before any other parsing, so it may safely contain a `{{ }}` echo or an
`@include` that you do not want to run.

### Custom Directives

The callback receives **one** argument — the single-quoted string inside the parentheses, or
`null` when the directive is written without any. Opening and closing tags are two separate
registrations.

```php
// App/Middlewares/ViewDirectives.php
View::directive('page', fn($page) => '<?php if (($_GET["page"] ?? null) === ' . var_export($page, true) . '): ?>');
View::directive('endpage', fn() => '<?php endif; ?>');

// Usage in a view:
// @page('2') ... @endpage
```

Matching is by prefix, so registering `pag` would also swallow `@page`.

### View::bind — ViewProvider

Inject variables automatically into specific views without passing them from every controller.
Bind the **layout** and every page that `@extends` it is covered — the bind runs when the
parent is compiled, and again on a cache hit, so the data is never stale.

```php
// App/Providers/ViewProvider.php
View::bind('app.main', fn() => [
    'lang_list' => Lang::list(),
    'user'      => Auth::user(),
]);
```

This is where data the layout needs belongs. A layout that queries or computes cannot be
rendered from a second controller without repeating the work.

A bind added later reaches pages that are already cached: the compiled view's manifest lists
every view in its chain, and a cache hit applies whatever binds those names have now — no
`cache clear views` needed.

---

### 3.1. Page Caching

`Page::cache()` declares a page cacheable. Two layers behind the one call: the HTTP headers,
which the browser and any CDN honour, and a server-side store that replays the rendered output
without running the route at all.

```php
use zFramework\Core\Facades\Page;

Page::cache();                      // response.cache-ttl seconds (default 600), shared
Page::cache(600);                   // 10 minutes
Page::cache(600, shared: false);    // this visitor's browser only, never a CDN
Page::cache(600, name: 'post-5');   // tagged, so it can be dropped by name
Page::vary('Cookie');               // the response depends on the request's cookies
Page::noCache();                    // back to live
```

**A response nobody declared is live.** `no-store` goes out at bootstrap, before anything else
runs, so it still applies when something fatals later. Guessing the other way serves one
visitor's page to the next.

Usually declared in a controller constructor, which covers every method on it:

```php
class BlogController extends Controller
{
    public function __construct()
    {
        Page::cache(600, name: 'blog-index');
    }
}
```

**What is never stored**, whatever the page declared. For the first four rows the
cache headers still go out; a non-200 and a body carrying a csrf token also have
their headers reset to no-store, so the browser does not keep them either:

| | Why |
|---|---|
| anything but GET | never the same for the next visitor |
| a request with an auth cookie | a logged-in page must not be handed to someone else |
| a response that is not 200 | `Page::cache()` in a constructor runs before the method aborts |
| a body containing a csrf token | per-session; the copy breaks every form that receives it |
| `shared: false` | "for this visitor" and "one copy for everyone" are opposites |
| after `Page::vary(...)` | the store's key is fixed and cannot hold variants |

The csrf case is caught by the framework and, with `debug` on, logged with the url — the
failure is otherwise remote from its cause: the page renders fine and only the *next*
visitor's POST breaks.

**Per-visitor fragments** — a header showing who is logged in, a cart count:

```php
Page::cache(300, shared: false);
Page::vary('Cookie');
```

The browser keeps it and nothing else does. You cannot reach into a browser and delete what it
stored, and with `Vary: Cookie` you do not need to: signing in or out changes the cookie, the
cookie is part of the cache key, so the old entry stops matching by itself.

**Invalidation:**

```php
Page::forget('post-5');            // every url tagged 'post-5'; returns how many
Page::forgetUrl('/blog/hello');    // by url, when it was never tagged
Page::clear();                     // everything
php terminal cache clear pages     // the same, from the CLI (views|sessions|pages|ratelimit|logs)
```

The key is `method | url | language cookie | Accept-Language[0:2]` — the language is in there
because a hit is served before the middlewares resolve the locale, and without it an English
visitor would get the Turkish copy. Anything else that varies per visitor and is not in the
url — a tenant, a currency — has to use `Page::vary()`, which keeps the response out of the
shared store.

Prefer the tag — rebuilding the url with its query string where a model is saved is the part
nobody gets right, and one tag can cover several urls. An observer is the tidy place:

```php
public function onupdated(array $row)
{
    Page::forget('post-' . $row['id']);
}
```

```php
// config/framework.php
'response' => [
    'cache-ttl'  => 600,
    'page-cache' => true,   // a kill switch; nothing is stored unless a page declares it
],
```

`X-Page-Cache: HIT` is sent on a served entry only while `debug` is on. A hit ends the
request before middlewares, matching and the session — measured at 21.7 ms → 16.2 ms on the
welcome page. With nothing cached, the cost is one `is_dir()` per request and the class is
never loaded.

---

## 4. Controller

Generate one with `php terminal make controller PostController --resource`. The only base class
is `zFramework\Core\Abstracts\Controller` and it is deliberately empty — there is no CRUD
parent to build and no interface to implement.

```php
use zFramework\Core\Abstracts\Controller;

#[\AllowDynamicProperties]
class PostController extends Controller
{
    public function __construct()
    {
        $this->post = new Post;
    }

    public function index(): mixed
    {
        $posts = $this->post
            ->where('status', 'published')
            ->orderBy(['created_at' => 'DESC'])
            ->paginate(20, 'page');

        return view('app.pages.posts.index', compact('posts'));
    }

    public function show(int $id): mixed
    {
        return view('app.pages.posts.show', [
            'post' => $this->post->findOrFail($id),
        ]);
    }

    public function store(): mixed
    {
        $this->post->insert([
            'title'   => request('title'),
            'body'    => request('body'),
            'user_id' => Auth::id(),
        ]);
        Alerts::success('Post created.');
        return redirect(route('posts.index'));
    }

    public function update(int $id): mixed
    {
        $this->post->where('id', $id)->update([
            'title' => request('title'),
            'body'  => request('body'),
        ]);
        return back();
    }

    public function delete(int $id): mixed
    {
        $this->post->where('id', $id)->delete();
        return redirect(route('posts.index'));
    }
}
```

### Validating the input

Two ways, both fine — pick per case rather than generating a Request class for every action.

**A Request class** when the rules are endpoint-specific. Type-hint it and it is built and
injected; calling `validated()` is what runs the rules, and it returns only the listed keys,
so passing it straight to `insert()` is safe from mass assignment.

```php
php terminal make request Post/StoreRequest
```
```php
public function store(StoreRequest $request)
{
    $post = $this->post->insert($request->validated());
    Alerts::success('Post created.');
    return redirect(route('posts.index'));
}
```

**A `setAll()` method** when store and update validate the same columns and share derived
fields. `$except` is the point — on update the row being edited would otherwise collide with
its own value on a `unique` rule:

```php
public function setAll($except = null)
{
    $v = Validator::validate($_REQUEST, [
        'title' => ['required'],
        'slug'  => ['nullable', 'unique:App\Models\Post' . ($except ? ";ex:$except" : '')],
    ]);

    $v['slug']    = Str::slug($v['title']);
    $v['user_id'] = Auth::id();
    return $v;
}

public function store()          { $this->post->insert($this->setAll()); … }
public function update($id)      { $this->post->where('id', $id)->update($this->setAll($id)); … }
```

Either way, keep the derived fields in one place — never duplicate them across `store()` and
`update()`.

---

## 5. Validator

```php
Validator::validate($_REQUEST, [
    'email'    => ['required', 'email', 'unique:' . User::class . ';key:email'],
    'password' => ['required', 'length:8,72'],
    'confirm'  => ['required', 'same:password'],
    'age'      => ['nullable', 'type:int', 'min:18', 'max:120'],
    'role_id'  => ['required', 'exists:' . Role::class . ';key:id'],
]);

// Custom attribute names in error messages
Validator::validate($_REQUEST, ['email' => ['required', 'email']], ['email' => 'E-mail Address']);
// Messages: resource/lang/<locale>/validator.php - edit freely, it always wins. A rule with no
// message there (a project older than the rule) uses the core's English default from
// zFramework/Core/lang/validator.php; errors.php (csrf, file, mail) falls back the same way.

// With a callback — custom logic when validation fails.
// It receives ($errors, $passed). Its return value is discarded and execution
// CONTINUES, so send a response from the calling code, not from in here.
Validator::validate($_REQUEST, ['title' => ['required']], [], function (array $errors, array $passed) {
    Alerts::danger('Could not save.');
});
```

On failure an `Alerts::danger()` is raised where the rule failed, then one of three things
happens:

| Situation | What happens |
|---|---|
| AJAX request | `abort(400, Response::json($errors))` — `{"message": "<json>", "code": 400, "alerts": {...}}`: `message` is a JSON *string* of the errors with the alerts inside it too (what `main.js` parses), and the same alerts again at the top level from `abort()` |
| Normal request | `back()` — redirect to the referer, alerts waiting |
| A callback was passed | the callback runs and **execution continues** |

Without a callback the request is already over, which is why controllers do not check the
result. **With one, check `$errors` yourself** — the returned array collects a field as soon as
*any* rule on it passes, so a value that failed a later rule is still in there:

```php
$r = Validator::validate(['age' => '150'], ['age' => ['required', 'max:100']], [], fn($e, $s) => null);
// $r === ['age' => '150'] — 'required' passed and wrote it, 'max' failed afterwards
```

**Rules:**

| Rule | Description |
|---|---|
| `required` | Field must be present and non-empty |
| `nullable` | Field may be empty or absent. Most rules pass on an empty value anyway; `same`, `confirmed` and `unique` still evaluate it |
| `type:string` / `type:int` / `type:float` / `type:bool` / `type:array` | Declares the type, and asserts the value can be read as it |
| `min:N` | Minimum value for a number, minimum length (characters, `mb_strlen`) for a string, count for an array |
| `max:N` | Maximum value for a number, maximum length (characters, `mb_strlen`) for a string, count for an array |
| `same:other_field` | Must exactly match the value of `other_field` |
| `email` | Must be a valid e-mail address |
| `unique:Model;key:column` | Value must not already exist in the model's column |
| `exists:Model;key:column` | Value must exist in the model's column |
| `in:a,b,c` | Must be one of these, compared as strings |
| `not-in:a,b` | Must not be one of these |
| `regex:"^[a-z0-9_]+$"` | Quoted, and without delimiters - they are added for you |
| `url` | A valid **http or https** address |
| `date` / `date:Y-m-d` | Parseable, or that exact format and a real date in it |
| `between:18,65` | The same measure min/max use, both ends inclusive |
| `length:11` / `length:8,72` | Exactly N, or N to M, **characters** (`mb_strlen`) — never the value, whatever the type; elements for an array |
| `confirmed` / `confirmed:field` | Equal to `<field>_confirmation`, or the named field |

A few that are not obvious:

- **`url` rejects anything but http and https.** `FILTER_VALIDATE_URL` on its own accepts
  `javascript:` and `data:`, which is how a "website" field becomes an XSS hole.
- **`date:Y-m-d` re-formats what it parsed and compares**, or `2026-02-31` parses happily and
  becomes the 3rd of March.
- **`confirmed` goes on the field itself** and defaults to `<field>_confirmation`, where `same`
  goes on the second field and names the first - so the error lands where the user is looking.
- **`regex` needs the pattern quoted**: unquoted, the rule parser stops at the first space.

`unique` and `exists` also take `ex:` to exclude a row — `unique:App\Models\User;key:email;ex:5`
is the update-form spelling, without which editing a row collides with its own value.

**`type:` decides how `min`/`max` read the value.** Everything arriving from a form is a
string, so `'150'` is detected as a number and `max:100` rejects it; `type:string` makes the
same rule mean "at most 100 characters" and it passes. `int`, `str`, `bool` and `double` are
accepted spellings.

So **a field whose length matters says so.** Untyped, `'password' => ['min:8']` accepts
`"12345"` (12345 ≥ 8) and `'title' => ['max:30']` refuses `"2024"`. The other way round is what
keeps `'qty' => ['min:1', 'max:10']` working without a type. For text, `length` is the plain
spelling — `'password' => ['required', 'length:8,72']`, `'tc' => ['required', 'length:11']` — it
always counts characters; `type:string` + `min`/`max` does the same.

**`required` and `nullable` together throw** — an exception, not a validation failure. Pick one.

---

## 6. Middleware

```php
// App/Middlewares/Auth.php
class Auth
{
    public function attempt()
    {
        if (\Auth::check()) return true;
        // return false / nothing → middleware declined
    }

    public function error(): void
    {
        abort(401);
    }
}
```

**Standalone middleware check:**

```php
// Pass — all middlewares must return true
Middleware::middleware([Auth::class, IsAdmin::class]);

// With callback — $declined is the list of failed middleware classes
Middleware::middleware([Auth::class, IsAdmin::class], function (array $declined) {
    if (count($declined)) abort(403, implode(', ', $declined));
});
```

**On routes** (via group middleware):

```php
Route::pre('/admin')
    ->middleware([Auth::class, IsAdmin::class], fn($declines) => abort(403))
    ->group(function () { ... });
```

Two things to know before relying on this:

- **Pass the fallback closure.** On a route group, `error()` is never called — the router
  supplies its own callback, and `error()` only runs in the no-callback branch, i.e. when you
  call `Middleware::middleware()` yourself. A decline with no fallback simply leaves the route
  unmatched, so the request ends as a plain **404**.
- **Every middleware in the list runs**, even after one declines. There is no short-circuit;
  the ones that failed arrive together in `$declines`.
- **Called at the top of a route file** (the 2.x way of gating the routes below it), a
  standalone check runs while booting, like the global middlewares in
  `App/Middlewares/autoload.php`. An `abort()`/`redirect()` there is sent as that request's
  response. It only holds under FPM without a route cache — a cached table never re-reads the
  file, and a worker boots before any request exists, so there it stops with a `LogicException`
  — prefer the group form above, which runs per request.

Group settings only apply through `->group()`, and they accumulate inward: a nested group
inherits the outer prefix and middleware list, and the outer settings are restored afterwards.
A `pre()` or `middleware()` written without a `->group()` stays pending and is picked up by the
next group. Two `middleware()` calls chained at the same level accumulate their class lists;
only the last call's fallback closure is kept.

### Request lifecycle

Where each kind of middleware runs, and what happens around it:

```mermaid
flowchart TB
    subgraph Boot["1 · Run::boot()"]
        direction LR
        B["bootstrap.php<br/>config · session · connections"] --> M1["global middlewares<br/>App/Middlewares/autoload.php"] --> P["providers · modules"] --> R{"route cache?"}
        R -- "yes" --> R1["cached table<br/>live files again"]
        R -- "no" --> R2["route/*.php<br/>executed"]
    end

    subgraph Handle["2 · Run::handle() · ob_start()"]
        direction LR
        PC{"page cache hit?"} -- "no" --> MC["module callbacks<br/>Profiling starts"] --> DY["route/dynamic/"] --> RUN["Route::match · run<br/>group middlewares ·<br/>controller · view"] --> ST["Page::store()<br/>if cacheable"]
        PC -- "yes" --> HIT["served from the cache"]
    end

    subgraph After["3 · after the response"]
        direction LR
        DF{"Defer::after()<br/>called?"} -- "yes" --> DJ["session written ·<br/>response released ·<br/>jobs run"] --> OUT["shutdown<br/>session written ·<br/>buffer sent"]
        DF -- "no" --> OUT
    end

    Boot --> Handle --> After
```

An `abort()` or `redirect()` from the module callbacks on sends that response straight away; an
exception goes to `errorHandler()`. Under FPM the buffer `handle()` opened stays open until shutdown:
the session cookie needs the headers unsent. Under a long-running worker (§20) `boot()` runs once for the
process and the global middlewares run again on every request.

---

### 6.1. Rate Limiting

Opt-in per route group. **Which routes are limited is where you attach the middleware; how
hard, in config.**

```php
Route::throttle(?int $limit = null, ?int $window = null, ?string $by = null, ?int $block = null)
```

```php
Route::pre('/api')->throttle(120)->middleware([API::class])->noCSRF()->group(...);
Route::throttle(5, 300)->group(fn() => Route::post('/sign-in', ...));
Route::pre('/search')->throttle(100, 10, block: 600)->group(...);
```

Every argument is optional — anything left out comes from the config defaults, so a bare
`->throttle()` means "limit this group the usual amount".

`throttle()` attaches the middleware as well, so it is the only call needed, and the number
sits next to the routes it governs. There is deliberately **no url-prefix table in config** —
that is a second copy of the routing, and it stops matching the moment a url changes, which
with a translated prefix is every request.

**`block` is the answer to a flood.** Without it, passing the limit means "wait for the next
window", so someone hammering an endpoint gets a fresh allowance every window forever. With
it, passing the limit means refused for that long — answered on a single read, counter left
alone, before the controller runs (throttle is a group middleware: the route is matched
first, then the block answers).

```php
// config/framework.php - only the fallback, for a group that names no number
'throttle' => [
    'enabled' => true,       // false turns every limit off, wherever it was declared
    'limit'   => 60,
    'window'  => 60,         // seconds
    'by'      => 'ip',       // ip | token - `token` counts a logged-in caller by identity,
                             // `ip` is REMOTE_ADDR unless framework.trusted-proxies names
                             // the address the request arrived from,
                             // so one account cannot spread its quota across addresses
    'block'   => 0,
],
```

**Ordering matters, and it is the one real decision here.**

| `by` | Where Throttle goes | Why |
|---|---|---|
| `ip` (default) | **first** | the 429 unwinds out of the middleware loop, so a refused caller never reaches what follows — on the API group that skips the `Auth-Token` lookup entirely |
| `token` | **after whatever authenticates** | otherwise `Auth` has resolved nobody yet and every caller is counted by ip |

The `token` mis-ordering **degrades silently** — the limit still works, it is just not
per-account. Measured: Throttle first gives the key `ip:::1|/x`, Throttle after the API
middleware gives `user:8|/x`. So `by: 'token'` also costs the identity lookup for a caller you
are about to refuse. Use it when one account must not spread its quota across addresses;
otherwise `ip` is cheaper and harder to get wrong.

`Throttle` **answers 429 itself** rather than declining, because a declined middleware with no
fallback closure ends as a 404 and that is the wrong answer to "you are going too fast". The
body is JSON — there is no `errors/*/429` view, and a 429 is read by retry logic more often
than by a person:

```json
{"status": 429, "message": "Too many requests. Try again in 59 seconds.", "try_again_in": 59}
```

`X-RateLimit-Limit`, `X-RateLimit-Remaining` and `Retry-After` go with it.

Measured: with the limit at 2 and four requests sent, `API::attempt()` ran exactly twice.

The counter underneath is usable directly:

```php
$hit = RateLimit::hit('login:' . ip(), 5, 300);
if (!$hit['allowed']) abort(429);          // $hit: allowed, blocked, count, remaining, retry_after

RateLimit::clear('login:' . ip());   // after a successful login
```

Backed by redis `INCR` when redis is configured, otherwise one `flock`'d file per key under
`storage/ratelimit`. Fixed window, not sliding: a caller can send up to twice the limit across
a boundary, which is the standard trade.

---

## 7. Mail

```php
Mail::to('user@example.com')
    ->cc('manager@example.com')
    ->bcc('archive@example.com')
    ->send([
        'subject'      => 'Welcome!',
        'message'      => view('emails.welcome', compact('user')),
        'altbody'      => 'Plain-text fallback for email clients that do not support HTML.',
        'attachements' => ['storage/uploads/invoice.pdf'],
    ]);

// Clear recipient lists between sends
Mail::clearTo();
Mail::clearCc();
Mail::clearBcc();
```

SMTP settings are configured in `config/mail.php`.

**Do not make the user wait for it.** An SMTP handshake plus delivery is
typically 100–1000 ms, and `send()` runs inside the request, holding a PHP
worker for all of it.

The fix is one config line:

```php
// config/mail.php
'queue' => true,
```

`Mail::send()` then pushes the mail to the [queue](#82-queue) and returns; a
worker delivers it:

```bash
php terminal queue work
```

Nothing else in your code changes. What does change is the return value —
`true` now means *queued*, not *delivered*, so a failed delivery surfaces in
the worker's output (and, out of attempts, in `queue failed` and the error log) rather
than as a `false` in the request.

Needs a [queue driver](#82-queue): Redis, or a database table where there is no
Redis. Without one mails are
sent inline exactly as before, so the same code runs in both places. To send
inline while the queue is on, call `Mail::sendNow()` instead.

If neither is an option, [`Defer`](#71-defer) at least gets the wait out of
the user's way:

```php
Defer::after(fn() => Mail::to($user['email'])->send([...]), 'welcome-mail');
```

---

### 7.1. Defer

Runs a closure **after the response has been sent**. The user gets the page
immediately; the work happens with the connection already closed.

```php
Defer::after(fn() => Mail::to($user['email'])->send([...]), 'welcome-mail');
Defer::after(fn() => (new Stats)->insert($row), 'stats');

Defer::after(fn() => Log::info('hit'), 'log', always: true);

Defer::pending();   // is anything queued?
```

**A request that ends in an error drops its jobs**: an uncaught exception, or a 5xx status. The
order that blew up does not mail its confirmation. `always: true` runs a job however the request
ended. `abort(404)`, `redirect()` and the like are not errors.

Jobs run in registration order once the route is done. Each is isolated: one
throwing does not stop the others, it is passed to the error handler. Anything
slower than a second is logged by label — that log is the signal it belongs in
a real queue.

**Know what this is not.** It is not a queue:

- **The worker stays busy.** The wait is hidden from the user, not removed —
  server capacity is unchanged, and the saturation is now harder to see.
- **Nothing is persisted.** If the process dies after responding (deploy, FPM
  recycle via `pm.max_requests`, a fatal, `request_terminate_timeout` — which
  counts this time too) the job is gone. No retry, no trace.
- **PHP-FPM, LiteSpeed (LSAPI) or a worker.** The connection is closed with
  `fastcgi_finish_request()` or `litespeed_finish_request()`, whichever the SAPI has. A worker
  (php-application-server) runs the jobs once its response is sent; an uploaded file is gone by then, move it
  before. Under `php terminal run` the jobs still run, the user just waits for them.

So it fits work whose loss is survivable: stats, logs, cache warming. For work
that must not be lost — mail, payment notifications — what you defer should
eventually be a queue push rather than the task itself.

---

## 8. Cache

### Session Cache (per-user)

```php
// Returns cached value if not expired, otherwise runs the closure and caches the result
$posts = Cache::cache('recent_posts', fn() => (new Post)->limit(10)->get(), timeout: 300);

Cache::remove('recent_posts');   // invalidate one key
Cache::clear();                  // clear all session cache
```

### Global Cache (APCu — shared across all requests)

```php
$stats = GlobalCache::cache('site_stats', fn() => computeStats(), timeout: 3600);

GlobalCache::remove('site_stats');
GlobalCache::clear();
```

**Which one to use.** `Cache` stores the value in the current user's session, so
it is for data that belongs to *that* user. Using it for something shared —
"top 20 products", a site-wide counter — means the query runs once per visitor
and a copy is kept in every session file. Shared data belongs in `GlobalCache`.

**How `GlobalCache` stores things.** Two layers, cheapest first:

| Layer | Store | Scope |
|---|---|---|
| L1 | APCu | this server, `redis.l1_ttl` seconds (default 5) |
| L2 | Redis | every server, the TTL you passed |

With neither installed the closure simply runs every time — correct, uncached.
With only APCu it behaves as before. With Redis configured, `remove()` reaches
every server through L2; other servers' L1 copies age out within `l1_ttl`, which
is the window in which they may briefly disagree.

---

### 8.1. Redis

Redis is what lets more than one application server share state. It is off by
default — everything works without it, on one machine.

```php
// config/framework.php, under the 'redis' key
'enabled'  => true,
'host'     => '127.0.0.1',
'database' => ['cache' => 0, 'session' => 1, 'queue' => 2],
```

Requires the `redis` (phpredis) extension. Enabling it changes four things:

| | Without Redis | With Redis |
|---|---|---|
| `GlobalCache` | APCu, per server | APCu (L1) + Redis (L2) |
| Sessions | files on local disk | shared, when `session.driver` is `redis` |
| `Auth` | id + password hash in the cookie | opaque token, revocable server-side |
| `Queue::push()` | the `database` driver, or after the response | queued for a worker |

**Keep sessions and cache on separate instances.** A cache instance evicts keys
when it fills; if sessions live there too, a full cache logs everyone out.

```ini
# session instance          # cache instance
maxmemory-policy noeviction  maxmemory-policy allkeys-lru
appendonly yes               appendonly no
```

Redis being unreachable does not take a request down: `GlobalCache` falls back to
APCu, `Queue::push()` runs the job after the response, `Auth` keeps using cookie mode. The
exception is sessions — those are handled by PHP itself, and a Redis outage there
is an outage.

**What `Auth` does differently with Redis.** The cookie stops carrying the user's
id and password hash and carries only a random token; the id and hash live in
Redis, and the user row is cached for a minute:

```
cookie mode : one SELECT on users per request, session cannot be revoked
token mode  : one SELECT per user per minute, logout kills the session server-side
```

Changing the password still ends other sessions — the hash is compared on every
request, just server-side now. After updating the logged in user, call
`Auth::forgetCache()` so the change is visible before the minute is up.

---

### 8.2. Queue

For work that must not be lost and must not be waited for. Unlike
[`Defer`](#71-defer) the web worker is freed and the job outlives the request.

```php
Queue::push([SendWelcomeMail::class, 'handle'], ['user_id' => $user['id']]);
Queue::push([RemindCart::class, 'handle'], ['cart' => 7], delay: 3600);   // not before an hour
Queue::size();          // jobs waiting, delayed ones included
```

```php
class SendWelcomeMail
{
    public int   $tries   = 5;            // these three are optional, and override
    public array $backoff = [30, 300];    // framework.queue for this job: seconds
    public int   $timeout = 60;           // before each retry, seconds it may run

    public function handle(array $payload) { /* ... */ }
}
```

**Where jobs are kept** is `queue.driver` in `config/framework.php`:

| | |
|---|---|
| `redis` (default) | needs `redis.enabled` |
| `database` | a table on MySQL, MariaDB or PostgreSQL - for a host with no Redis |
| `sync` | nowhere |

With `sync`, or `redis` and no Redis, the job runs in the process that pushed it: after the
response in a request, right away on the command line. No retry; an error goes to the error log.

The database driver needs its table once:

```bash
php terminal queue table           # writes database/migrations/QueueJobs.php
php terminal db migrate
```

A push made inside a transaction on that connection commits, or rolls back, with it. Redis knows
nothing of the transaction: a worker may start on a row you have not committed yet.

**The worker:**

```bash
php terminal queue work            # process until stopped
php terminal queue work emails     # a named queue
php terminal queue work --once     # one job, then exit
php terminal queue work --drain    # until no job is left, then exit
php terminal queue work --tries=5  # for jobs that do not declare $tries
php terminal queue work --max-time=3600 --max-jobs=1000 --memory=128   # exit at any of these
php terminal queue restart         # after a deploy: workers exit after their current job
php terminal queue size

php terminal queue failed          # out of attempts, with the last error
php terminal queue retry 42        # put back one, or `all`
php terminal queue forget 42       # delete one, or `all`
```

Run workers under `supervisor` (or systemd) so they come back after a crash, a limit or a
restart. A worker holds the code it started with, so every deploy ends with `queue restart`.

On shared hosting, where nothing keeps a process alive, one crontab line does it. Two of them
overlapping is fine, a job goes to one worker:

```
* * * * * cd /path/to/app && php terminal queue work --drain --max-time=300 >> /dev/null 2>&1
```

**A job can start twice.** It is removed after it ran, not when it is taken, so one whose worker was
killed is not lost: it comes back a minute after its `timeout` has passed, with that attempt
counted. It may have done its work already, so what charges a card or ships an order is written
for that:

```php
Queue::push([ChargeOrder::class, 'handle'], ['order' => 7], key: 'charge-7');   // false when the key is taken

class ChargeOrder
{
    public int $tries = 1;

    public function handle(array $payload)
    {
        # The key is the same on every attempt; a payment service that takes an
        # idempotency key does not charge twice for it.
        $charge = Queue::once('charge', fn() => $this->bank->charge($payload['order'], Queue::key()));
        Queue::once('mail', fn() => Mail::to(...)->send([...]));
    }

    # Runs instead of handle() when an attempt was cut short.
    public function interrupted(array $payload)
    {
        if (!$this->bank->find(Queue::key())) $this->handle($payload);
    }
}
```

- **`key:`** takes a job once. While the first one waits, runs or sits in `queue failed`, and for
  `queue.remember` seconds (a day) after it is done, a second push with the key does nothing and
  returns `false`.
- **`Queue::key()`** inside a job: the key it was pushed with, or one of its own.
- **`Queue::once($step, $work)`** remembers what a finished step returned; the next attempt gets
  that instead of doing it again. A worker killed between the step ending and the result being
  written leaves it to run again, which is what the key is for. On the database driver, work on
  the queue's own connection can close that gap: inside a transaction, `once()` commits with it.
- **`interrupted()`** is optional. It runs when the previous attempt never finished (a killed
  worker, a fatal error, `exit()`, the timeout), not when `handle()` threw. It gets one attempt
  more than `tries`, and returning from it finishes the job.

Without a driver there is no second attempt, and `key:` is not checked.

Between jobs the worker clears what a request would leave behind (user, language, mail
recipients). A job that ends with a transaction still open is rolled back and counts as failed.

`timeout` is enforced where the `pcntl` extension is loaded (Linux). It interrupts PHP, not a
call that is stuck inside an extension: give curl and SMTP their own timeouts.

Jobs are a class and a method, never a closure: closures cannot be serialised. The payload must
survive `serialize()`.

---

### 8.3. Application Log

```php
use zFramework\Core\Facades\Log;

Log::debug('...');
Log::info('Order paid', ['order' => $id]);
Log::warning('Webhook arrived twice', ['id' => $webhookId]);
Log::error('Gateway refused', ['code' => $e->getCode()]);
```

One file per day at `storage/logs/Y-m-d.log`, appended with `LOCK_EX` so concurrent requests
do not interleave a line. Context is written as JSON, and the line ends in the id of the request:

```
[2026-08-15 07:02:22] WARNING: Webhook arrived twice {"id":"evt_129"} request=4f2a91c07be3d815
```

**The request id** ties together what one request set off. The same one is in its log lines, in its
error report and the `error.stream` line, in the jobs it pushed (whatever those log, on whichever server
they run) and in the `X-Request-Id` header of its `cURL::` calls, so another zFramework application that
is called logs under it too. An error answers with it: as an `X-Request-Id` header, in the JSON body
and in the message handed to the error page, so a visitor can quote it.

It is the `X-Request-Id` that came with the request (8 to 64 letters, digits, `.`, `_`, `:`, `-`), or one
made up when something first asks. Anybody can send that header, so it finds log lines and proves
nothing. To have one in the web server's log as well, let it make the id:

```nginx
fastcgi_param HTTP_X_REQUEST_ID $request_id;       # php-fpm
proxy_set_header X-Request-Id $request_id;         # in front of a worker or another server
```

`RequestId::get()` (`zFramework\Core\RequestId`) reads it.

**This is not the error handler.** Uncaught throwables still go through `errorHandler()` and
its error page. `Log` is for what you want to read at 03:00 that was never an exception.

```php
// config/framework.php
'log' => [
    'enabled' => true,
    'level'   => 'debug',   // debug | info | warning | error - below it is dropped before
                            // the message is formatted
    'days'    => 14,        // day files kept; pruned on the first write of a process,
                            // 0 keeps everything
],
```

A request that never logs pays nothing: the class is referenced from nowhere in the request
path, so it is never loaded.

---

## 9. Alerts

Flash messages stored in session. Cleared at the end of the request that consumed them —
render, `Response::json()`, an `abort()` page — and they survive `redirect()`, `back()` and
`refresh()` to be shown on the page those lead to. `abort()` answering JSON carries them in its
body (`{message, code, alerts}`), as `Response::json()` does, unless
`response.ajax.include-alerts` is off.

```php
Alerts::success('Record saved.');
Alerts::danger('An error occurred.');
Alerts::warning('This action cannot be undone.');
Alerts::info('Your session expires in 5 minutes.');
```

```html
<?php foreach (Alerts::get() as [$type, $message]): ?>
    <div class="alert alert-<?= $type ?>">
        <?= htmlspecialchars($message) ?>
    </div>
<?php endforeach ?>
```

---

## 10. CSRF

CSRF tokens are automatically verified on every non-GET route (unless `noCSRF()` is used).

```php
csrf()                   // echoes: <input type="hidden" name="_token" value="..."> (returns void)
Csrf::get()              // returns current token string
Csrf::set()              // generates and stores a new token
Csrf::unset()            // destroys all tokens
Csrf::remainTimeOut()    // seconds remaining until token rotation
```

---

## 11. Language

```
resource/lang/
  en/
    lang.php      // ['greeting' => 'Hello, {name}!']
    auth.php
  tr/
    lang.php      // ['greeting' => 'Merhaba, {name}!']
    auth.php
```

The placeholder is `{name}` in braces — `Lang::get()` does a plain `str_replace` on
`"{" . $key . "}"`. A `:name` is left in the string exactly as written.

```php
Lang::locale('tr');                              // set active locale and remember it in a cookie
Lang::locale('tr', false);                       // for this request only
Lang::get('lang.greeting', ['name' => 'Ali']);   // "Merhaba, Ali!"
_l('lang.greeting', ['name' => 'Ali']);          // shortcut
Lang::list();                                    // the locales themselves: ['en', 'tr']

// Default locale set in config/app.php:
'lang' => 'en'
```

`Lang::list()` reads the directory names under `resource/lang`, so it answers which
locales exist — it is what a language switcher iterates over. A missing file makes
`Lang::get()` return null rather than raising anything.

`App/Middlewares/Language.php` chooses per request: the cookie, else the browser's language, else
`app.lang`. The cookie is written only when a visitor picks a language (`/language/{lang}`), and
lasts as long as the browser keeps one (400 days in Chrome). Before 3.6.0 every response sent it again.
`update` does not touch `App/`; in an older project, pass `false` there yourself:

```php
Lang::locale(Cookie::get('lang') ?? null, false);
```

Ask `Lang::currentLocale()` for the language, not the cookie: a visitor who never picked has none.

---

## 12. Crypter

Reversible encoding for tokens and cookies. **Not intended for passwords** — use bcrypt for passwords.

```php
$encoded = Crypter::encode('value');
$decoded = Crypter::decode($encoded);

$encodedArr = Crypter::encodeArray(['a', 'b', 'c']);
$decodedArr = Crypter::decodeArray($encodedArr);
```

Key and salt live in their own file, `config/crypt.php`. `php terminal security key` creates it on a new
installation, `--regen` replaces an existing one:

```php
// config/crypt.php
return ['key' => 'your-key', 'salt' => 'your-salt'];
```

Changing either invalidates every value already encoded with the old one — cookies
included, since `Cookie::set()` encrypts the name as well as the value.

Regenerate:

```bash
php terminal security key --regen
```

---

## 13. Config

```php
Config::get('app');              // returns entire config/app.php array
Config::get('app.title');        // returns a single key (dot notation)
Config::debug();                 // framework.debug, or app.debug if not moved - the one debug switch
Config::set('app', [...]);       // overwrite the entire file
config('app.title');             // shortcut for Config::get()
```

**config/app.php**

```php
return [
    'lang'         => 'en',
    'public'       => '/public',
];
```

**config/framework.php** — how the framework itself behaves

```php
return [
    'debug'        => true,    // the one switch: error page, query log, analyzer, unminified compile
    'error'        => ['logging' => true, 'keep_days' => 14, 'stream' => false, 'mask' => [], 'previous' => 10, 'callback' => [App\Services\ErrorLog::class, 'handle']],   // ErrorLog::handle($path, $html) after the report is written - Slack/Sentry/mail go there
    'force-https'  => false,   // redirect http → https
    'x-powered-by' => true,    // false hides the header
    'pagination'   => ['default-view' => 'layouts.pagination.default'],
    'view'     => ['caching' => true, 'minify' => true, 'auto-check' => true],
    'route'    => ['caching' => true, 'auto-check' => false],
    'log'      => ['enabled' => true, 'level' => 'debug', 'days' => 14],
    'throttle' => ['enabled' => true, 'limit' => 60, 'window' => 60, 'by' => 'ip', 'block' => 0],
    'trusted-proxies' => ['127.0.0.1', '::1'],   // ip()/host() read forwarded headers only from these; the machine itself by default (ngrok, a local nginx) - the real proxy in production
                                                 // addresses, CIDR ('10.0.0.0/8') or 'cloudflare'; X-Forwarded-For is read from the right, Client-IP never
    'session'  => ['driver' => 'file', 'gc_probability' => 1],
    'response' => ['ajax' => ['include-alerts' => true], 'cache-ttl' => 600, 'page-cache' => true],
    'cache'    => ['apcu' => true],
    'redis'    => ['enabled' => false, 'host' => '127.0.0.1', /* ... */],

    'profiling' => [
        'enabled'      => false,   // write a record per request to analysis/profiling/
        'rate'         => 1,       // or a fraction: 0.05 records one request in twenty
        'keep'         => 200,     // stop writing once this many records exist
        'queryAnalyze' => false,   // EXPLAIN every SELECT (needs debug; re-runs the query)
        'queryStore'   => 'file',  // analysis/queries/<id>.jsonl, one line per query
    ],
];
```

These were once six files — `view.php`, `route.php`, `session.php`,
`response.php`, `cache.php`, `redis.php` — plus `analyze` in `app.php`. They are
read together and changed together, so they live together. The old files are
still read for anything `framework.php` does not carry, so an application can
move across when it suits.

**database/connections.php**

```php
$databases = [
    'local' => ['mysql:host=localhost;dbname=mydb;charset=utf8mb4', 'root', ''],
    // Multiple connections:
    'logs'  => ['mysql:host=localhost;dbname=logs;charset=utf8mb4', 'root', ''],
];

// Or create programmatically:
MySQLcreateDatabase('localhost', 'mydb', 'root', 'pass', 'local');
```

---

## 14. Terminal

```bash
# Scaffolding
php terminal make controller PostController
php terminal make controller PostController --resource    # generates all 7 resource methods
php terminal make controller PostController --module=blog
php terminal make model Post --table=posts
php terminal make mongomodel Log --table=logs   # a MongoModel, see 2.9
php terminal make migration CreatePostsTable
php terminal make seeder PostsSeeder
php terminal make observer PostObserver
php terminal make middleware AuthMiddleware
php terminal make request StorePostRequest

# Database
php terminal db migrate
php terminal db migrate --fresh
php terminal db migrate --fresh --seed
php terminal db migrate --module=blog
php terminal db migrate --all             # include all modules
php terminal db migrate --no-ask          # drop columns the migrations no longer have without asking
php terminal db diff [--prune]            # tables/columns the migrations and the database disagree on; --prune asks, then drops the extras
php terminal db seed
php terminal db backup
php terminal db backup --compress
php terminal db restore

# What is wrong right now (14.5)
php terminal inspect status               # errors of the last day, waiting migrations, queries in a loop
php terminal inspect ready                # what to look at before going live

# MongoDB (2.9)
php terminal mongo status
php terminal mongo indexes

# Tests (14.4)
php terminal tests
php terminal tests run db --db=local --filter=csrf
php terminal tests list
php terminal tests make posts

# Modules
php terminal module create blog          # creates modules/Blog - the directory is capitalised, the
                                          # /blog url is not; views are view('Blog.views.…')

# Cache
php terminal cache clear views
php terminal cache clear sessions
php terminal cache clear pages            # any directory that already exists under
                                          # zFramework/storage/ — on a clean install
                                          # `pages` does not, and the command says so

# Scheduled tasks
php terminal schedule run                 # everything due this minute
php terminal schedule list

# Updating the framework
php terminal update --check               # list the branches; is there a newer version
php terminal update                       # choose a branch, install it; reports config drift
php terminal update --branch=main         # or --branch=v3.0.0-release; --branch=3.0.0 works too
php terminal update --config              # also write the merged config files
php terminal update --rollback            # restore the last backup

# Security
php terminal security key                 # create crypt key + salt, if there is none
php terminal security key --regen         # replace them

# Push notifications
php terminal push-notification keys app   # generate a VAPID key pair
php terminal push-notification test       # check encryption against the RFC vectors

# Pusher Channels
php terminal pusher status                # config/pusher.php + does the API answer; `status admin` for another app
php terminal pusher test                  # send `ping` to `zf-test` now; `test - orders created` picks channel/event

# Build (14.6)
php terminal build                        # optional: the files every request loads, in one
php terminal build where 1234             # the source of a line in it
php terminal build clear

# Release
php terminal release make --name=v1.2 --minify

# Dev server
php terminal run                          # local ip, port 80; 8080 on Linux and macOS without root
php terminal run --host=127.0.0.1 --port=8080

# Help
php terminal help
```

---

### 14.1. Scheduled Tasks

One crontab line drives everything:

```
* * * * * /usr/bin/php /path/to/app/terminal schedule run >> /dev/null 2>&1
```

Tasks live under `schedule/` at the project root, in code you can read. Every `.php` file
there is loaded, so split them by subject or by module the way `route/` is split:

```php
use zFramework\Core\Facades\Schedule;

Schedule::everyMinute(fn() => ..., 'heartbeat');
Schedule::everyMinutes(5, fn() => ..., 'stats');
Schedule::hourly(15, fn() => ..., 'sync');            // every hour at :15
Schedule::daily('03:00', fn() => ..., 'backup');
Schedule::weekly(1, '09:00', fn() => ..., 'report');  // Mondays; 0 = Sunday
Schedule::monthly(1, '00:30', fn() => ..., 'invoice');
Schedule::cron('*/5 9-17 * * 1-5', fn() => ..., 'business-hours');
```

Five standard cron fields with `*`, `*/n`, `a,b`, `a-b` and names (`jan`-`dec`, `sun`-`sat`);
day-of-week 0-6 with 0 as Sunday, and 7 also accepted. Day-of-month and day-of-week combine as
in crontab(5): when both are restricted the task runs when **either** matches.

```bash
php terminal schedule run     # everything due this minute - also how you test a task
php terminal schedule list    # what is registered, and when each next runs
```

Two things a raw crontab does not do: a task still running from the previous tick is **skipped
rather than started again** — two copies of a backup are worse than a late one — and a task
**will not run twice in the same minute**, however many times `schedule run` is invoked. A task
that throws is logged through `Log::error` and does not stop the others.

`schedule/` is included by the terminal command and by nothing else, so a served request
pays nothing for it.

---

### 14.2. Cron Scripts

The other way to run something on a schedule, and the older one: a standalone PHP file that
boots the framework and does one job. `cron/cron.php` is the header that boots it:

```php
// cron/nightly-report.php
<?php
include(__DIR__ . '/cron.php');

use App\Models\Order;
use zFramework\Core\Facades\Mail;

$rows = (new Order)->where('created_at', '>', date('Y-m-d', strtotime('-1 day')))->get();
Mail::to('boss@example.com')->send(['subject' => 'Yesterday', 'message' => view('mails.report', compact('rows'))]);
```

Then one crontab entry per script, in cPanel or wherever the host keeps them:

```
0 6 * * * /usr/bin/php /home/user/app/cron/nightly-report.php
```

**What `cron.php` gives you**, verified by running one:

| | |
|---|---|
| config | `config('app.title')` works |
| helpers | `base_path()`, `view()`, `_l()` … |
| views | the first `view()` sets up the engine and runs `App/Providers` once, so binds apply |
| language | `_l()` reads `app.lang` — no middleware chose a locale |
| session | in memory for the process: `Alerts`, `Response::json()` work, nothing is started or written |
| autoloading | `App\Models\User` resolves |
| database | queries run |
| facades | `Log`, `Mail`, `Auth`, `Cache` … |

**What it deliberately leaves out:** it sets `$cron_mode`, which makes `bootstrap.php` skip the
session setup and the `force-https` redirect — neither means anything without a browser. It
also never loads routes or modules, so the route table is empty. Providers load only when a
`view()` needs them. A directive registered from a middleware (`ViewDirectives`) is not
there; one a mail template uses belongs in a provider.

**Errors follow `config/framework.php` like everywhere else.** `cron.php` installs the same handler
`terminal` does, so an uncaught throwable in a cron script is written to `error_logs/` when
`error.logging` is on. Without that it went to stderr only — and a crontab line ending in
`>> /dev/null 2>&1`, which is how they are usually written, threw that away too.

**Which of the two to use**

| | `cron/` | `schedule/` (§14.1) |
|---|---|---|
| crontab entries | one per job | one, total |
| where the timing lives | the host's panel | in code, versioned |
| overlap protection | none | a still-running task is skipped |
| double fire in a minute | not handled | not repeated |
| a job that throws | kills that script | logged; the others still run |
| seeing what is scheduled | read the crontab | `php terminal schedule list` |
| isolation | its own process per job | one process per tick |

`schedule/` is the better default when the host lets you run cron every minute. **Many shared
hosts do not** — a five, fifteen or thirty minute minimum is common, and then `everyMinute()`
and `everyMinutes(5)` quietly never fire on time, because they only run when the host's tick
happens to land on them. On such a host, either set the crontab to what the host allows and
schedule nothing finer, or use `cron/` and let the panel own the timing.

`cron/` also stays the right answer when a job needs its own process — something long, or
something you do not want sharing a tick with anything else.

---

### 14.3. Updating the Framework

```bash
php terminal update --check                  # list the branches; is a newer version out
php terminal update                          # list the branches, ask which, install it; report config drift
php terminal update --branch=main            # install main as it stands (development)
php terminal update --branch=v3.0.0-release  # install a release; --branch=3.0.0 is the same
php terminal update --config                 # also write the merged config files
php terminal update --rollback               # restore the last backup
php terminal update --force                  # install the same version again, or an older one
```

Every release is a branch, `vX.Y.Z-release`, and `main` is what is being worked on. Without
`--branch` the branches are listed - newest first, the installed one marked - and asked
for; from the welcome page's terminal there is nobody to ask, so `--branch` is required
there. Going to an older release is allowed, since that is what the branches are for, but
only with `--force`.

**What is replaced, and what is not.** The repository archive carries a whole project — `App/`,
`config/`, `route/`, `resource/`, `public_html/` — and all of that is your application. Only
the core is touched:

| Replaced | Never touched |
|---|---|
| `zFramework/bootstrap.php` | `zFramework/vendor/` — composer's, not in the repository |
| `zFramework/run.php` | `zFramework/storage/` — sessions, caches, logs, locks |
| `zFramework/Core/` | `App/`, `config/`, `route/`, `resource/`, `public_html/` |
| `zFramework/Kernel/` | `modules/`, `cron/`, `schedule/` |
| `zFramework/modules/` | |

`vendor/` and `storage/` matter especially: neither is in the repository, so replacing
`zFramework/` wholesale would delete composer's packages and every session and cache with them.

**The steps**, in order, each one able to stop before anything is lost:

Every request to GitHub - the branch list, the version, the archive - is tried three times
when the connection drops, times out or gets a 5xx/429; a 403 (the API's hourly limit for your
address) or a 404 is reported at once, and every failure says which of these it was.

1. read the version from one remote file, rather than downloading an archive to find out
2. download, and check the first two bytes are `PK` — a failed request arrives as an HTML page
3. extract to `storage/update`, and refuse to continue unless it really contains a framework
4. back up the five core paths to `storage/update-backup/<version>-<timestamp>`
5. replace the core
6. report the config differences, or apply them with `--config`
7. report what belongs to the application and so is never written (below)
8. say so if the core's `require` in `composer.json` is not what yours has (your own packages are not compared)
9. clear the compiled views, the route cache and the build (§14.6) — all were made from the old core

**What the update reports but never writes.** Two kinds of file live in the application yet
come from the framework:

- **Entry points** — `terminal`, `cron/cron.php`, `public_html/index.php`. When one differs from
  the release's, the release's copy is left in `storage/update-shipped/` to diff against; a
  customised `index.php` is why nothing is overwritten. An unedited one: copy it over.
- **Language keys the core reads** — `errors.php` whole and `validator.php`'s `errors`, checked
  against `zFramework/Core/lang/` for every locale the application has. Missing keys are listed
  by name; meanwhile they are not blank - `Lang::get()` falls back to the core's English.

Steps 6-8 are reported by the core just installed, in a fresh process (`update --report=…`), so a
release that learned to report something new says it on the update that brings it - not on the
next one. (The update that first brings this change still runs the old updater; every one after it reports from the new core.)

**`debug` and `force-https` are not carried between config files.** They differ per machine,
and `app.php` is often kept per environment while `framework.php` is deployed - moving a local
`debug => true` into `framework.php` would ship it. When the update moves one of them, it stays
in the file it was in, and the new file gets `null`, which defers to it.

**Config is merged, never overwritten.** `config/app.php` gains keys between versions, and your
settings live in the same file. The merge takes the file the new version ships and splices only
the values you had changed, located with PHP's tokenizer rather than a regex — so comments,
indentation and `[]` all survive, and `var_export`'s `array (` never appears.

Per section:

| | |
|---|---|
| you changed a value | your value is kept |
| you changed a list (`trusted-proxies`, `error.mask`, mail's `from`) | kept whole, like a value |
| the update added a key | it arrives with its default |
| you added keys to a section | that whole section is taken from your file |
| you filled in a section the update ships empty (`'redis' => []`) | taken from your file |
| you both added keys to the same section | the update's version is kept and yours is **reported** to re-add by hand |
| a key is a keyed section in the update and a value in your file | the update's version is kept and it is **reported** |

The reported rows are the honest ones: no merge can resolve them, so it says so rather than guessing.
Nothing is written without `--config`, and the file it replaces is kept as
`<name>.php.before-update`.

**A setting that moved to another file follows.** When a key stops being shipped in one
file and starts in another — `error`, `debug` and the rest went from `app.php` to
`framework.php` in 3.2 — the value the application had is written into the new place
(`moved error.stream from app.php, kept your 'syslog'`) rather than the shipped default.
That covers a customised closure too: a value is the whole expression between the arrow
and the comma, so `-1`, `60 * 60 * 24`, `BASE_PATH . '/x'` and a closure body all come
through whole. Verified on a 3.1.2 checkout updated to 3.2.0 with `error.logging`,
`error.stream` and a custom `error.callback` set: all three landed in `framework.php`
unchanged, and `--rollback` put 3.1.2 back.

**After updating**, run `composer install` if it said so, and re-check anything the config
report flagged. If something is wrong, `php terminal update --rollback` puts the previous core
back.

### Upgrading to 3.6.1

- **RoadRunner no longer comes with the framework**: `php terminal run roadrunner`, `.rr.yaml`, its worker and
  `File::fromPsr()` are gone. You can still run it with a worker of your own around `Run::boot()`, `Run::handle()` and
  `Run::resetState()`; `update` replaces the old `zFramework/Kernel/worker.php`, so copy it elsewhere first. It was no faster
  than FPM; php-application-server (§20.1) does the same job 2-5 times faster.
- **`zFramework/Kernel/app-server.php` is now `zFramework/Kernel/worker.php`.** `update` does not write to `server.json`: change its
  `app` line to `"zFramework/Kernel/worker.php"` and restart the server, or it does not start.
- **On Linux `make migration` and `make seeder` write to `database/migrations` and `database/seeders`.** They wrote to
  `Database/Migrations`, which `db migrate` does not read there; the same for `--module`. Move files you find in such a folder.
- **A menu entry a module adds (`$GLOBALS['menu']`) carries `'module'`**, the folder it came from, so a layout can show it.
  `app.main` does: those links are green and name the folder when pointed at.
- **Under php-application-server `Defer::after()` runs once the response is sent** (§7.1), and so does `Queue::push()`
  without a queue driver. The visitor waited for both. An uploaded file is gone by then: move it before.
- **The `/demo` pages are a module, `modules/Examples`**, with five new ones around a small shop: a slow search and its
  missing index, a table that changes, what one order did, a live response, a rate limit. Delete the directory and
  they are gone. A project that has the old ones keeps them.
- **`/profiling` and `/hookshot` are redrawn.** New there: **Replay** (§19), which runs a page again and
  says where every millisecond went, what each query did and what came back. Clearing the records is a `POST` now, and
  the report no longer records its own pages. Hookshot's history and variables in the browser are kept. It failed
  from the second visit on under a worker.
- `php terminal security key` creates the key of a new installation; it said there was one. `php terminal run` needs no
  `sockets` extension any more and takes port 8080 where 80 needs root.

### Upgrading to 3.6.0

What behaves differently in a project that changes nothing:

- **`db migrate` asks before it drops a column** (§2.5). It used to drop what the migration no longer had, data
  included. Where nobody can answer, as in a deploy script, the column stays; `--no-ask` is the old behaviour.
- **A queued job is removed after it ran**, not when it is taken (§8.2), so one whose worker was killed runs again. A
  job that charges or ships has to be ready for that: `key:`, `Queue::once()`, `interrupted()`. Out of attempts it
  is kept in `queue failed`; retries wait 10, 60 and 300 seconds. End every deploy with `php terminal queue restart`.
- **Without a queue driver `push()` runs the job after the response**, not before it. Its errors go to the error log.
- **`Defer::after()` jobs are dropped when the request ends in an error** (§7.1), unless `always: true`.
- **Log lines end in `request=<id>`** (§8.3). Something that parses them has to expect it.

- **Under a long-running worker cookies carry the name they have under FPM** (§20). It was encoded there, so a site that
  changed from one to the other left two sign-in cookies in the browser. Under RoadRunner visitors sign in once more.
- **Under a long-running worker a request leaves no settings behind** (§20): the time zone, ini settings, error handlers,
  view binds, the menu, and what a `SET` or a temporary table left on the database connection went on to the next
  visitor. `php terminal state check` reads `App/` and `modules/` too now, and may name statics of yours.

Yours to do:

- `App/Middlewares/Language.php`: pass `false` as the second argument of `Lang::locale()`, and the language cookie is
  no longer sent with every page (§11). `update` never writes to `App/`.
- `config/framework.php`: the `queue` block (`update --config` adds it), for `'driver' => 'database'` on a host without
  Redis. Without the block it is Redis, as before.

New: `php terminal run server` (§20.1; an older project creates `server.json` itself), `chunk()` for tables of any size (§2), `->replica()` and `read` for read replicas (§2.10), `cURL::fake()`,
`Mail::fake()` and `Queue::fake()` in tests (§14.4), the request id (§8.3), `inspect ready --url=` (§14.5).

### Upgrading to 3.5.0

- **Error pages under RoadRunner are no longer empty.** The report was written into a buffer RoadRunner's package keeps for
  itself: the visitor got a 500 with no body. Under FPM nothing changes.
- **`insert()` honours `closureMode(false)` on PostgreSQL.** The returned row carried its closures anyway, and an API that
  sent it out as JSON showed empty `update`, `delete` and relation keys. MySQL was not affected.
- **PostgreSQL: add `[\PDO::ATTR_EMULATE_PREPARES, true]` to the connection.** The shipped example used to say to skip it;
  with it reads are 25-36 % faster (§2.8). Your own `database/connections.php` is not changed for you.
- **A view that does not exist is reported.** `view()` and `@extends` still give an empty page with a 200, but now leave a
  `...-Warning.html` in `error_logs/`, with the page that asked. `@view(...)` stays silent.
- **New: `php terminal build`** (§14.6), optional: the files every request loads in one, compared before it is kept.
- **`php terminal release` packed no file with `rr` in its path.** `.gitignore` lines matched any path containing them, and
  `rr` (the RoadRunner binary) is in `error_handlers`, `errors` and `ErrorLog`. Those files have not been in a release since
  3.2; make one with `--date=2026-07-01` to send them. Patterns are now read the way git reads them.
- **Pagination links no longer list every page.** The shipped view shows them all up to 15 pages and
  `1 ... 48 49 [50] 51 52 ... 414` beyond; a million rows used to print 7 MB of links. Views of your own, and a
  `layouts/pagination/default.php` without the `'dot'` branch, still get the whole list.
- **`_Array::paginate()['links']()` draws its arrows.** It never passed the view `$current_page`, `$page_count` and `$url`.
- **A generated file cut short no longer takes the site down.** A route table, compiled view or table scheme left half-written
  by a dropped upload or a full disk was a 500 on every page until it was deleted; it is now ignored and written again.
- **`whereIn()` and `with()` no longer slow down with the square of the list.** Each value looked for its placeholder's name
  from the first one: 5,000 ids took 440 ms, of which the query was 4. Lists of a hundred never showed it.
- **A signed-in page costs less.** The login cookies are verified once per request instead of at every `Auth::check()` /
  `Auth::user()`; changed cookies, a sign-out and the next request are verified again. `Crypter` writes the same bytes, faster.

### Upgrading to 3.4.0

- **`system_db_collector` has `url`, `connection`, `request` and `source` columns.** With `queryStore` set to `table`, run `php terminal db migrate`
  before turning the analyzer back on. Same for `request` and `source`: without them the Queries tab
  cannot say which line repeats a query. Copy the four into your own copy of the migration.
- **The query analyzer records on MySQL 8.** It asked for a JSON form of `EXPLAIN ANALYZE` that
  MySQL 8.0 and 8.4 do not have, failed silently, and wrote nothing. On MariaDB a join now reports
  every table, not the last. `fingerprint` ignores placeholder names and the length of `IN` lists,
  so rows already in `system_db_collector` will not group with new ones. MySQL versions whose JSON plan
  defaults to the newer shape (`explain_json_format_version` 2) are asked for the one it reads.
- **`db migrate` respects `$charset` on existing tables** (§2.5). A `MODIFY` no longer moves a column
  to the table's default collation, and a table that differs is reported; `--convert-charset`
  converts it. Check that a `$charset = 'utf8_general_ci'` copied from older docs is what you mean:
  it is utf8mb3, and it will not be applied over utf8mb4 columns.
- **PHP 8.2 or newer.** 8.1 is out of security support, and the vulnerability that prompted this
  is open on everything before 8.2. Composer refuses the install on 8.1 - update PHP first, then the
  framework.
- **cPanel verifies the certificate** (`API::$verifySSL`, now public, defaults to `true`). A host
  answering with a self-signed one fails until you set it to `false`. `API::$port` is new (2083).
- **A connection lost inside a transaction fails the transaction** (§2.7). The query used to be sent
  again on a new connection, outside the transaction, and was kept while everything before it was
  rolled back. Now nothing is written until `rollback()`, and `commit()` throws.
- **An instance does not follow its connection key to another database.** Kept from one tenant and
  reconnecting after the key was pointed at the next, it ran its query there; now it throws (§2.7).
- **A write is not repeated when its answer was lost** (MySQL 2013) - it may already have run. Reads,
  and writes that never left (2006, 4031), are still sent again.
- **Session writes only the keys a request changed**, so two requests of one visitor no longer undo
  each other. The same key written twice: the last one wins, as before. New: `Session::exists()`
  tells whether the visitor has a session without opening one.
- **Two models on one table keep their own relations**, and `closureMode(false)` reaches the rows
  `with()` brings.
- **The database name is read from the dsn**, one query less per request. A dsn without a plain lower
  case `dbname` is still settled by asking the server. If you switch databases with `USE` on a
  persistent connection, give that database its own entry instead.
- **`paginate()` opens no session** for a visitor who has none; it used to leave a session file and
  a cookie behind on every anonymous listing.
- **RoadRunner: `File::upload()` and the `API` middleware work.** `$_FILES` has PHP's own shape, and
  `getallheaders()` exists there. The shipped middleware reads `$_SERVER['HTTP_AUTH_TOKEN']`.
- **The table scheme is served from opcache** (§19), which matters from a few dozen tables up, and
  routes with parameters are indexed by their first segment. Nothing to do for either.
- **New: `php terminal bench web --url=`** tells whether the site itself runs with opcache and enough processes.
- **New: `php terminal inspect`** (§14.5): recent errors, waiting migrations and a check before going live.
- **`db migrate` adds a declared column that is not in the table**, even if it was migrated once: taken out
  of a migration and put back, it used to be "not changed" or "up to date" and never came.
- **A transparent image converted to GIF stays transparent on Linux**, where the system's libgd drew the
  background green.
- **With `debug` off, a database that is down answers 503** with `Retry-After`, as it did with debug on; it was
  a 500, which a load balancer does not read as "come back later".
- **The same error again is counted on the report it has** instead of writing another one: a page failing
  for everyone wrote 160 MB in four seconds. `error.callback` still runs every time, with that report.
- **New: `search()` and the `fulltext` migration flag** (§2, §2.5) for search boxes on large tables.
- **A new visitor's session is opened once per request**, not twice, and stays open until the end of it.
  Code that calls `session_start()` itself after using `Session` gets PHP's "already active" notice there;
  use `Session` instead. Visitors who already have a session are never locked, as before.
- **A cached view's manifest is a PHP file**, kept by opcache; views are compiled once more after the
  update. `view.auto-check => false` also skips looking at the templates.
- **`cPanel\Cron` works** - it called UAPI, which has no cron, and failed every time. It is API 2
  now: `edit()` takes the `linekey` from `list()`, `delete()` the line number (`count`).

### Upgrading to 3.3.0

Mostly fixes from the 2026-10-28 security review, plus AutoSSL. What an existing project notices:

- **`AutoSSL::PROD` / `AutoSSL::STAGING` are gone** - write `AutoSSL::LE_PROD` / `AutoSSL::LE_STAGING`
  (same URLs). New: `GTS_PROD` / `GTS_STAGING` for Google Trust Services, with an EAB key (§17).
  Renewals no longer need `storage/AutoSSL` deleted: every issuance gets a fresh key and CSR,
  `renewAll()` keeps every name, and an account the CA stopped accepting is retired and replaced.
- **`auth-token` is `id|expires|hmac` in cookie mode** - a bare id is no longer accepted, so visitors
  signed in without remember-me sign in once after updating; remember-me visitors do not notice.
  Redis token mode is unchanged.
- **Sign-in and sign-out give the session a new id and new CSRF tokens.** A page that posts again
  after an AJAX sign-in without reloading gets a 406 once (`main.js` reloads on it).
- **`ip()` reads X-Forwarded-For from the right, and `Client-IP` never**; only behind an address in
  `framework.trusted-proxies` (now also CIDR ranges and `'cloudflare'`). Page cache keys on `host()`.
- **`cURL` is one request per instance** - `cURL::set($url)->...->send()` reads the same, but
  `cURL::post()` and the rest can no longer be called statically without `set()`. New: `method()`,
  response headers in `$info['headers']`, default timeouts (§16).
- A `_token` that is not a string is a 406, not a 500. `Auth::user()` leaves out the model's
  `$guard` columns; the skeleton `User` guards `password`. `Defer` closes the connection under
  LiteSpeed too. `update` retries GitHub and reports from the new core.

### What `v3.2.0-release` carries beyond the first 3.2.0

Additive, nothing to migrate: PostgreSQL support (2.8 - a `pgsql:` DSN is the switch), MongoDB
(2.9 - `database/mongoconnections.php` + `MongoModel`), the test harness (14.4 - `tests/` and
`php terminal tests`), the `length:N` / `length:A,B` validator rule (always a character count),
`Auth::login($user, staymein: true)`, and an `update` that reports the entry points and language
keys it cannot write.

Behaviour changes worth a glance:
- `min`/`max`/`between` count characters (`mb_strlen`), not bytes - a Turkish value measures shorter
  than before.
- A key missing from `resource/lang/<locale>/errors.php` or `validator.php` falls back to the
  core's English (`zFramework/Core/lang/`) instead of being blank; your file still wins.
- A model's own `$deleted_at` / `$deleted_at_type` now override `config/model.php`.
- Outside a request (terminal, schedule, cron) the session is memory only - no `session_start()`.
- Under a worker, an `abort()`/`redirect()` while booting stops the worker with a `LogicException`.
- `withRealOrder()` ranks only visible rows on a softDelete model; `beginTransaction()` refuses
  non-InnoDB on MySQL only; `abort()` answers JSON to `Accept: application/json` as well.

Fixed (found upgrading a 2.8 project): alerts set before `redirect()`/`back()` reach the next
page again; an `abort()`/`redirect()` from a middleware that runs at boot is a response, not a
500; `abort()` JSON carries `alerts`; `File::resizeImage()`/`convertImage()` no longer throw on
PHP 8, blacken transparency (GIF included) or rewrite directory names; a later `View::bind()`
reaches cached pages; `view()` and `_l()` work from `schedule/`, `cron/`, queue jobs and
terminal commands; a `config/model.php` without `deleted_at_type` soft-deletes by date instead
of writing NULL; a missing `app.lang` directory no longer recurses forever.

### Upgrading to 3.2.0

Nothing needs rewriting; these are the changes an existing project will notice.

- **`where('col', null)` throws `InvalidArgumentException`** unless the operator is `IS NULL` /
  `IS NOT NULL` - `where('col', 'IS NULL', null)`. 2.x built `col = NULL`, which matched nothing
  in silence; the usual way in is `where('user_id', Auth::id())` on a guest, now a 500 that
  names the column instead of an empty result.

- **`debug`, `error`, `force-https`, `x-powered-by` and `pagination` moved from `config/app.php`
  to `config/framework.php`** - `app.php` is now only what the application is (title, version,
  lang, public); `error` gained `mask` and `previous`. The old place is still read for each of
  them, so an untouched `app.php` keeps working; move them when you next open the file. Read
  the switch with `Config::debug()` rather than `config('app.debug')`.
- **The error page is new** (§19). It shows everything - request values included - unless
  `error.mask` names keys to hide. Reports are named after the exception class; a client that
  asks for JSON gets JSON; a fatal (out of memory, time limit) is reported too.
- **Templates compile without minify while `debug` is on**, so an error can name the
  template line. Compiled views carry `/*#zf:file:line*/` markers. Clear the view cache once
  (`php terminal cache clear views`) so nothing compiled by 3.1 lingers.
- **`route cache` no longer refuses a table with closures**: their files stay live and the rest
  is cached. Run it again after upgrading.
- **API mode no longer touches the session** - a header-authenticated request leaves no session
  file behind. Nothing to do unless something of yours read `Session` inside an API request.
- **`DB::$queryLog`** records every query while `debug` is on; production pays nothing.
- **AutoSSL accounts live in `storage/AutoSSL/accounts/<id>/`**; an existing `account.key` at
  the root is moved there on first use, same account. `PUBLIC_DIR` is defined from cron now, so
  `renewAll()` runs from a cron script at all.
- **The module directory is capitalised** - `modules/Blog`, namespace `modules\Blog`, views
  `Blog.views.…`. Windows never noticed; Linux did. Rename yours if you made one under 3.1.
- `Terminal::begin()` takes a line as well as an argv; `File::upload()` returns a list for a
  `multiple` input whatever survived; `updateOrInsert()` updates every matching row.

### 14.4. Tests

No PHPUnit. A test file is plain PHP in `tests/` at the project root, and the
harness is two small pieces: `test()` plus a handful of assertions
(`Kernel/Helpers/TestKit.php`), and a runner that executes **one file per
process** (`Kernel/test-runner.php`) — a test may define `ZF_WORKER`, flip
config or die fatally, and the next file starts clean.

```bash
php terminal tests                       # run everything in tests/
php terminal tests run db                # one file
php terminal tests run --filter=csrf     # only tests whose name contains it
php terminal tests run --db=local        # which connection DB tests build on
php terminal tests list                  # files and their test counts
php terminal tests make posts            # writes a tests/posts.php skeleton
```

A file reads top to bottom, like a route file:

```php
test('empty IN lists mean none / all', function () {
    same(0, count((new Post)->whereIn('id', [])->get()));
    truthy((new Post)->whereNotIn('id', [])->get());
});
```

Assertions: `same($expect, $got)` (strict), `truthy()` / `falsy()`,
`contains($needle, $haystack)`, `throws(Class::class, fn)` — each takes an
optional note that prefixes the failure message. `skip('reason')` ends the
test as skipped when a service it needs is not there. A failed assertion stops
that test and the next one still runs; the failure names the `tests/file:line`
it happened on, and whatever the test printed comes back with it.

**DB tests are safe on a real database** by convention: build on the
connection `Test::db()` names (the `--db=` key, else the first in
`connections.php`), call every table `Test::table('posts')` → `zf_test_posts`,
and drop them in a `Test::cleanup()` — cleanups run after failures and fatals
alike. `Test::pdo()` hands you the raw handle for setup SQL. A model pins both
in its constructor:

```php
class TPost extends Model
{
    public function __construct()
    {
        $this->db    = Test::db();
        $this->table = Test::table('posts');
        parent::__construct();
    }
}
```

**Nothing has to leave the process.** Code that calls a bank, sends a mail or pushes a job is tested by
faking the three; the code itself stays as it is:

```php
test('an order is charged once and the customer is told', function () {
    cURL::fake([
        'api.bank.com/charge' => ['id' => 7],                    // 200, as JSON
        'api.bank.com/*'      => cURL::answer('nope', 422),      // body, status, headers
        'slow.example.com/*'  => cURL::failure(),                // a timeout: body false
        '*'                   => fn(array $request) => 503,      // decided per request
    ]);
    Mail::fake();
    Queue::fake();

    (new OrderController)->store(...);

    same(1, count(cURL::sent('api.bank.com/charge')));           // method, url, headers, body
    same('Your order', Mail::sent('ali@example.com')[0]['subject']);
    same(['order' => 12], Queue::pushed(ShipOrder::class)[0]['payload']);
});
```

The first pattern that matches the url answers (scheme and query string may be left out); a url nothing
matches throws, so a test never reaches the network by accident. `cURL::fake()` alone answers everything
with an empty 200. `Mail::fake()` works with `mail.sending` off. A faked push runs nothing;
`Queue::run(Queue::pushed()[0])` does that one job. `cURL::fake(null)`, `Mail::fake(false)` and
`Queue::fake(false)` turn them off, and every test file is its own process anyway. They hold in this
process only: a server started with `php -S` for the test sends for real.

The exit code is 1 when anything failed, so `php terminal tests` is a CI step
as it stands. Only `--db` and `--filter` reach the per-file process; other flags
are dropped. The shipped files (`db`, `validator`, `view`, `helpers`, `http`,
`pgsql`, `mongo` — the last two skip cleanly when no server is configured)
double as examples — `tests/http.php` boots `php -S` on a free port and
drives the real sign-in flow, cookies and csrf included, through curl.

---

### 14.5. Inspect

```bash
php terminal inspect status        # errors of the last day, waiting migrations, queries in a loop
php terminal inspect error {id}    # one error report as text; `status` prints the ids
php terminal inspect ready         # what to look at before this goes live
php terminal inspect map           # the tables, how big they are, what points at what
```

None of them changes anything. `status` says what the next `db migrate` would do, and names the
columns it would ask to **drop** apart from the rest. A type or default that differs is only seen for a
table this machine has migrated before. The queries come from the Profiling module (§19).

`ready` marks each line `ok`, `warn` or `fail`: debug still on, no crypt key, a folder that is not
writable, migrations not run, the seeded `admin@localhost.com` still signing in with `admin`, the
welcome page's terminal still routed, `/demo` still routed, routes not cached, profiling recording
every request, recent errors. With `--url=https://example.com` it also says whether the site runs with
opcache; without it every request compiles all its files again, and nothing else tells you. The terminal's php has
its own settings, so the site is asked: a file with a random name is put in `public_html`, asked once and removed.

`status`, `ready` and `map` take `--json`: one line that starts with `json:`.

### 14.6. Build

```bash
php terminal build                 # write zFramework/build/<version>.php
php terminal build /blog /about    # compare these pages too, besides / and a missing one
php terminal build where 1234      # the source file and line of a line in it
php terminal build clear           # remove it
```

**Build or app server?** Both save the boot of the framework, so a project uses one of them. Where it runs decides:

| Where | Use |
|---|---|
| Shared hosting, or any server that stays with PHP-FPM | `php terminal build` |
| A VPS, VDS or server of your own with Linux | [php-application-server](#201-php-application-server) (§20.1), and no build |

The application server loads the framework once and never reads the build; taking one there changes nothing. Version
3.6.0 on four cores that nginx and MySQL share, requests/s:

| | PHP-FPM | PHP-FPM + build | php-application-server |
|---|---|---|---|
| Empty page | 14,200 | 17,400 | 53,300 |
| Lists and single rows from MySQL | 4,900 | 5,200 | 7,500 |

Optional. It puts the framework files every request loads into one file: the core of a page,
`modules/*/info.php` and the list of `App/Providers`. Nothing else changes: `App/`, routes, config
and the database classes are read as before, and deleting the file takes you back. The framework's
part of a request drops by about a sixth; a page that waits for the database gains little.

After writing it, the command asks the pages with and without the build and compares the answers.
If one differs, the build is removed.

- **Take it again** after changing the framework, a module's `info.php`, or adding or removing a
  module or a provider. With debug on a stale build is noticed and passed over. **With debug off
  nothing checks**: the old code goes on running. `inspect ready` and `release make` say when it is stale.
- Take it as the last step of a deploy, before FPM is reloaded.
- `.gitignore` keeps it out of git; `release make` packs it. A project from before 3.5.0 adds
  `zFramework/build` to its `.gitignore`.
- `update` removes it, and says to take a new one.
- An error inside it is reported with the source file and line. PHP's own warnings name the build;
  `build where` translates those.
- The terminal, cron scripts and long-running workers (php-application-server) do not use it.

---

## 15. API



```php
// route/api.php
Route::pre('/api')->middleware([App\Middlewares\API::class])->noCSRF()->group(function () {
    Route::pre('/v1')->group(function () {
        Route::get('/user', [Api\UserController::class, 'show'])->name('api.user.show');
        Route::post('/posts', [Api\PostController::class, 'store'])->name('api.posts.store');
    });
});
```

Authenticate via request header:

```
Auth-Token: {api_token}
```

The token is matched against the `api_token` column in the `users` table — but **only because
`App\Middlewares\API` is on the group.** That middleware puts `Auth` in api mode, drops any
inherited login, and calls `Auth::token_login()` with the header. Without it the header is
ignored and `Auth::check()` is false. Do not hand-roll a token check.

It always passes, because it authenticates rather than authorises. To require a logged-in
caller, add the auth middleware after it and give the group a fallback:

```php
Route::pre('/api')->middleware([API::class, App\Middlewares\Auth::class], fn($d) => Response::status(401))
     ->noCSRF()->group(...);
```

`noCSRF()` and `middleware()` are **group** settings — they take effect through `->group()`.
Chaining `noCSRF()` onto a single route definition does nothing to that route, and leaves the
setting pending for the next group that runs.

### A page in parts

`Response::stream()` sends each part as soon as it is there: progress of a long job, an export too big for the memory.

```php
Response::stream(function () use ($orders) {
    foreach ($orders as $i => $order) {
        $this->bill($order);
        yield "$i\n";                  # with the browser now
    }
}, 'text/plain');                      # the page ends here, like with redirect()
```

- Up to the first `yield` it is an ordinary page: `abort()`, `redirect()`, an exception, cookies and the session work.
  After it they are too late; an error is logged and ends the response.
- If the visitor leaves, the work stops at the next part. `ignore_user_abort(true)` as its first line lets it finish.
- It works under FPM, `php -S` and php-application-server. `Page::cache()` does not
  store it, and the process is taken until the last part.
- nginx passes the parts on at once, the header `X-Accel-Buffering: no` is set. Apache and a CDN may still collect them.

`File::download()` uses it too, so the size of a file does not matter for the memory.

---

## 16. Helper Methods

```php
// Paths
base_path('/config/app.php');   // absolute path from project root
public_path('/images');         // absolute path to public directory
public_dir('/images');          // same — returns real filesystem path
asset('/assets/app.css');       // full URL with ?v= cache-busting (filemtime)

// HTTP / Navigation
redirect('/login');             // Location header, via ResponseSignal (no die)
back();                         // redirect to HTTP_REFERER - only when it is on this host, else '/'
back('?saved=1');               // redirect to REFERER with suffix
refresh();                      // Refresh:0 header, via ResponseSignal (no die)
abort(404);                     // abort with HTTP status code
abort(403, 'Forbidden');        // JSON when the client wants it (X-Requested-With, or Accept: application/json), HTML page otherwise

// Request
uri();                          // current URI path (strips script name)
method();                       // HTTP method (reads _method override from POST)
ip();                           // REMOTE_ADDR; behind a framework.trusted-proxies address, the right-most untrusted X-Forwarded-For hop
request('field');               // $_REQUEST['field'] ?? false
request();                      // full $_REQUEST array
request('field', 'value');      // set $_REQUEST['field'] = 'value'
getQuery(['page' => 2]);        // current query string merged with additions — returns string
getQuery(['page' => 2], ['sort']); // merge additions, remove 'sort' key
getQuery([], [], false);        // returns array instead of string

// Response
return Response::json(['key' => 'value']);   // sets Content-Type and RETURNS the encoded string; the route runner outputs it

// View / Route shortcuts
view('app.pages.posts.index', compact('posts'));
route('posts.show', ['id' => 1]);
csrf();
_l('lang.key', ['name' => 'Ali']);
Config::debug();

// HTML helpers
e($value);             // htmlspecialchars; returns '-' if empty (with $emptycheck = true)
inputMethod('PATCH');  // <input type="hidden" name="_method" value="PATCH">

// Globals
globals('myKey');              // read $GLOBALS['myKey']
globals('myKey', $value);      // write $GLOBALS['myKey']

// Browser detection
$b = getBrowser();
// ['name' => 'Google Chrome', 'version' => '...', 'platform' => 'windows', ...]

// Date
Date::now();                           // current datetime string
Date::timestamp();                     // MySQL datetime string, now; Date::timestamp('-1 day') - use time() for a unix timestamp
Date::format(time(), 'd.m.Y H:i');
Date::setLocale('Europe/Istanbul');

// File
File::upload('/uploads', $_FILES['photo'], [
    'accept' => ['jpg', 'png', 'webp'],
    'size'   => 5 * 1024 * 1024,       // max bytes
]);
File::upload('/uploads', $_FILES['photos']);      // multiple file input → array of paths
// with or without `accept`, a name the server would run (php, phtml, phar, cgi, sh,
// .htaccess, html, svg …) is refused; every dotted segment counts, so x.php.jpg too
File::save('/uploads', 'https://example.com/image.jpg');  // download remote file
File::resizeImage('photo.jpg', ['width' => 800, 'height' => 600, 'desired_sizes' => true], 'out');  // -> out.jpg beside it
File::convertImage('photo.jpg', 'webp');
// Both read the real format from the file (a PNG named .webp opens), keep transparency
// (GIF: one transparent colour; white behind it for jpg/bmp), and return false for an
// unreadable file or unknown target. desired_sizes false fits inside the box, keeping the aspect.
File::delete('uploads/photo.jpg');               // inside public_dir only: '../' resolves outside and is refused

// HTTP client - every set() is its own request (the framework's AutoSSL, cPanel, Pusher,
// push notifications and the updater all go through it)
$body = cURL::set('https://api.example.com/items')->send();       // string, or false on failure

$result = cURL::set('https://api.example.com/items/5')
    ->method('PUT')                          // default GET, POST once post()/file() is called; HEAD waits for no body
    ->headers(['Authorization' => "Bearer $token"])   // or ['Authorization: Bearer ...']; calls add up, a repeated name replaces
    ->post(json_encode(['name' => 'x']))     // array = form fields, string = raw body
    ->options([CURLOPT_TIMEOUT => 60])       // defaults: connect 10 s, total 30 s
    ->send(fn($body, $info, $error) => [
        'status'  => $info['http_code'],
        'etag'    => $info['headers']['etag'] ?? null,   // response headers, lower-cased, final response only
        'error'   => $error['error_message'],          // also $error['error_no']; a failure is never thrown
    ]);

cURL::set($url)->file('doc', 'report.csv', $csvString, 'text/csv')->send();   // content in memory
cURL::set($url)->file('doc', 'report.csv', '/tmp/report.csv')->send();        // or a path on disk
```

---

## 17. AutoSSL

Implements the ACME v2 protocol - Let's Encrypt and Google Trust Services (or any ACME CA by its
directory url). Supports `http-01` and `dns-01` challenges.

```php
use zFramework\Core\Helpers\AutoSSL;

$ssl = new AutoSSL(AutoSSL::LE_PROD);
// On Windows with custom OpenSSL binary:
$ssl = new AutoSSL(AutoSSL::LE_PROD, 'D:\xampp\apache\conf\openssl.cnf');

// Staging (for testing):
$ssl = new AutoSSL(AutoSSL::LE_STAGING);
```

`AutoSSL::PROD` / `AutoSSL::STAGING` were removed in 3.3: write `LE_PROD` / `LE_STAGING` (same Let's
Encrypt directories), next to `GTS_PROD` / `GTS_STAGING`.

On Windows without `OPENSSL_CONF` the minimal `openssl.cnf` the framework ships is used, so the
second argument is only needed for a config of your own.

### Google Trust Services

```php
// First time: register with an External Account Binding key from Google Cloud
//   gcloud publicca external-account-keys create        (staging needs a key of its own)
$ssl = new AutoSSL(AutoSSL::GTS_PROD, null, null, ['kid' => 'KEY_ID', 'hmac' => 'B64URL_HMAC_KEY']);

// From then on the registered account is used - no EAB needed:
$ssl = new AutoSSL(AutoSSL::GTS_PROD);
$ssl->issue(['example.com', 'www.example.com']);
```

GTS refuses a registration without EAB (`requiresEab()`); without a key and without a registered
account the constructor throws before writing anything. The key is used once and never stored. A
domain with a CAA record must list `pki.goog`. Accounts per CA are kept apart, so Let's Encrypt
and GTS accounts sit side by side.

### Accounts

Each ACME account lives in its own directory, `zFramework/storage/AutoSSL/accounts/<id>/`,
holding `account.key` and `account.kid`. The id is a number — the date and time it was
created plus three random digits — so a listing sorts by age.

```php
$ssl = new AutoSSL(AutoSSL::LE_PROD);                       // the oldest account registered with THIS CA that the CA
                                                         // still accepts (checked on construction), or a new one
$ssl = new AutoSSL(AutoSSL::LE_PROD, null, '20260902195802774');   // a specific one - throws if the CA rejects it

$ssl->account();          // id of the account this instance signs with
$ssl->accounts();         // every account on disk, oldest first:
                          //   [id => ['id', 'kid', 'registered', 'ca', 'retired', 'usable', 'created', 'current']]
                          //   ca = host of the kid; retired = why the CA stopped accepting it (or false);
                          //   usable = not retired and registered with this instance's directory (or not yet registered)
$id = $ssl->createAccount();   // registers a new account and switches to it; returns its id
$id = $ssl->createAccount(['kid' => ..., 'hmac' => ...]);   // the same with External Account Binding (GTS)
$ssl->requiresEab();      // does this CA refuse a registration without EAB?
$ssl->useAccount($id);    // switch to an existing one
$ssl->unlinkAccount();    // forget the current account (or unlinkAccount($id)) - local files only
$ssl->verifyAccount();    // ['valid' => bool, 'reason' => ...] - asks the CA
```

**A stale account heals itself.** The constructor asks the CA whether the account it picked is
still valid. One the CA rejects - deactivated, or the `JWS verification error` of a kid that no
longer matches its key - is retired (`account.retired` records why, nothing is deleted) and the
next account, or a new registration, takes over. Deleting `storage/AutoSSL` is never the fix: it
takes the certificates with it.

Certificates are stored per domain, not per account, so switching accounts does not
move or hide them. An installation that had the single `account.key` at the root is
moved into `accounts/<id>/` on first use — same key, same registration, nothing re-issued.

`AutoSSL` works from a cron script and the terminal too: `PUBLIC_DIR` is derived from
`app.public` when the entry point has not defined it.

### Listing & Auto-renew

```php
$ssl->list();                    // list all locally tracked certificates
$ssl->checkSSL('example.com');   // check days remaining on a certificate
$ssl->renewAll();                // renew all certs with less than 20 days remaining - with every name
                                 // they cover and at the CA that issued them (each folder's meta.json)
```

### http-01 (automatic, no wildcard)

The framework places the challenge file into `.well-known/acme-challenge/` automatically.

```php
$cert = $ssl->issue(['example.com', 'www.example.com'], 'http-01');
// $cert → ['cert' => '...', 'ca_bundle' => '...', 'private' => '...']
```

### dns-01 (supports wildcards)

Requires manually adding TXT records to your DNS before finalizing.

```php
$order   = $ssl->newOrder(['example.com', '*.example.com']);
$records = $ssl->challenge($order['authorizations'], 'dns-01');

// $records is an array of challenges to create in DNS:
// [['domain' => '*.example.com', 'record' => '_acme-challenge.example.com', 'value' => '...', 'url', 'token', 'authUrl'], ...]
// the TXT record goes under `record`; `domain` is the name on the order
// a name the CA still holds as validated (Let's Encrypt keeps them up to 30 days) is not in the
// list - on a renewal it is often empty, and nothing has to be published

// 1. Add each record as a TXT entry in your DNS
// 2. Wait for propagation
// 3. Notify ACME

foreach ($records as $challenge)          $ssl->notifyChallenge($challenge);
foreach ($order['authorizations'] as $a)  $ssl->challengeAuth($a['url']);

$finalized = $ssl->finalize($order, ['example.com', '*.example.com']);
$cert      = $ssl->getCertificate($order, $finalized['domainKey']);
// $cert → ['certificate' => '...', 'ca_bundle' => '...', 'private' => '...']
```

---

## 18. cPanel

Wraps the cPanel UAPI (`Authorization: cpanel user:token` — an API token, not Bearer), and
API 2 for cron, which UAPI does not have. The certificate is verified: before 3.4 it was not,
and the token went to whoever answered for the hostname.

```php
use zFramework\Core\Helpers\cPanel\{API, Domain, Cron, Database, DatabaseUser, Email, Fileman, SSL};

// Configure once (e.g. in a service provider or bootstrap file)
API::$domain   = 'example.com';      // cPanel hostname
API::$username = 'cpanel_user';      // cPanel account username
API::$apiToken = 'TOKEN_STRING';     // cPanel → Security → Manage API Tokens
API::$port      = 2083;              // default; 443 when a proxy serves cPanel there
API::$verifySSL = true;              // default; false only for a self-signed certificate

API::request('DomainInfo/list_domains');    // any UAPI call: module/function
API::api2('Cron', 'listcron');               // any API 2 call, the reply in UAPI's shape:
                                             // ['status' => 1|0, 'data' => [...], 'errors' => [...]|null]
```

### Domain & Subdomains

```php
Domain::list();                      // list all domains on the account
Domain::addSubdomain('blog');        // creates blog.example.com
Domain::deleteSubdomain('blog');
```

### DNS Records

```php
Domain::listDNSRecords('example.com');

Domain::addDNSRecord('example.com', 'A',     '@',    '1.2.3.4');
Domain::addDNSRecord('example.com', 'CNAME', 'www',  'example.com');
Domain::addDNSRecord('example.com', 'MX',    '@',    'mail.example.com');
Domain::addDNSRecord('example.com', 'TXT',   '@',    'v=spf1 include:_spf.google.com ~all');
Domain::addDNSRecord('example.com', 'TXT',   '_acme-challenge', 'acme-token-here', ttl: 300);

// $line is the line number returned by listDNSRecords
Domain::editDNSRecord('example.com', $line, 'A', '@', '5.6.7.8');
Domain::deleteDNSRecord('example.com', $line);
```

### Cron Jobs

```php
Cron::list();       // data: [['linekey', 'command', 'minute', 'hour', 'day', 'month', 'weekday', 'count'], ...]
Cron::create('0 * * * *', '/usr/bin/php /home/user/public_html/terminal schedule');
Cron::edit($job['linekey'], '0 */6 * * *', '/usr/bin/php /home/user/public_html/terminal schedule');
Cron::delete($job['count']);   // API 2 deletes by line number only; numbers shift after a delete
// The schedule is "m h d M wd" - five fields, or InvalidArgumentException before any request.
// A job cPanel refuses comes back as status 0 with its reason in errors.
```

### Databases

```php
Database::list();
Database::create('mydb');                       // creates user_mydb
Database::rename('user_mydb', 'newname');
Database::repair('user_mydb');
Database::delete('user_mydb');
Database::update_privileges();
```

### Database Users

```php
DatabaseUser::list();
DatabaseUser::create('dbuser', 'password');     // creates user_dbuser
DatabaseUser::setPassword('user_dbuser', 'newpassword');
DatabaseUser::grantPrivileges('user_dbuser', 'user_mydb');                      // ALL PRIVILEGES
DatabaseUser::grantPrivileges('user_dbuser', 'user_mydb', ['SELECT', 'INSERT']); // specific
DatabaseUser::revokePrivileges('user_dbuser', 'user_mydb');
DatabaseUser::delete('user_dbuser');
```

### Email Accounts

```php
Email::list();
Email::create('info@example.com', 'password', quota: 500);   // quota in MB; 0 = unlimited
Email::changePassword('info@example.com', 'newpassword');
Email::delete('info@example.com');

// Forwarders
Email::listForwarders();
Email::addForwarder('contact@example.com', 'info@example.com');
Email::deleteForwarder('contact@example.com', 'info@example.com');
```

### File Manager

```php
Fileman::list('/public_html');
Fileman::create_folder('/public_html/uploads');
Fileman::upload('/public_html/uploads', [
    'photo.jpg' => ['path' => '/tmp/uploaded.jpg', 'mime' => 'image/jpeg'],
]);
Fileman::delete_file('/public_html/old.php');
```

### SSL

```php
SSL::AutoSSLStatus();       // check if AutoSSL check is in progress
SSL::StartAutoSSLCheck();   // trigger an immediate AutoSSL check
SSL::install('example.com', $cert, $key, $caBundle);
```

---

## 19. Going to Production

### config/framework.php

```php
// framework.php
'debug'        => false,   // REQUIRED. Also gates the query analyzer, the query log and stack-trace args.
'x-powered-by' => false,   // stop leaking the framework version
'force-https'  => true,
```

`debug => false` is the single most important switch. Besides hiding the error
page, it turns off three things that are expensive or unsafe on production:

- the **query analyzer**, which re-executes every analysed SELECT through
  `EXPLAIN ANALYZE`,
- the **query log** the error page reads (`DB::$queryLog`, one array entry per query),
- **`zend.exception_ignore_args`**, which otherwise keeps every call argument
  attached to exceptions.

### The error page

With `debug` on, an uncaught throwable renders a page: the exception class and its
`getPrevious()` chain, every frame with the function running in it and that function's
arguments (name, type and value, named by reflection - and all of them together on an
Arguments tab, grouped by area), the code around each frame coloured by PHP's own lexer,
request / headers / cookies / session / matched route / middlewares, every query the
request ran with bindings and timing (the failed one marked), memory and elapsed time, and
links to the previous reports. A frame inside a template names the template file and line
it came from, not the compiled cache, and "Open in editor" opens that. Framework frames
start hidden ("app only"); `j`/`k` move between frames, `o` opens the editor, `f` shows or
hides the framework's, `t` flips the theme.

A client that asks for JSON (`X-Requested-With`, or `Accept: application/json`) gets the
same report as JSON; the terminal gets it as text. **With `debug` off** every shape is a
500 (503 when the database is down) with one sentence, and the report still goes to `error_logs/` for you.

**A view that does not exist** does not stop the page: it renders empty, and `error_logs/` gets a
`...-Warning.html` saying which view and who asked, counted like any other report. It goes to
`error.stream` too, but not to `error.callback`. Write `@view(...)` where missing is fine.

**Nothing is hidden by default.** A password field or a cookie is as likely as anything
to be where the problem is - an injection attempt arrives in exactly those fields - and
whoever can read `error_logs/` can read the database too. If a policy asks for it,
`framework.error.mask` names keys to show as `••••••`, and one list covers the request,
session, cookies, headers, `$_SERVER` and frame arguments alike. Long strings are cut
with their length noted; the user block is id and email from what `Auth` already loaded -
the page never runs a query of its own.

`config/framework.php` → `error`: `logging`, `keep_days` (reports older than this are
swept, at most once an hour, only on a request that already failed), `stream` for a
one-line summary to `error_log` / `stderr` / `syslog`, `mask`, `previous` and `callback`.
Reports are named `Y-m-d-H-i-s-<hex>-<ExceptionClass>.html` and open on their own — no
fonts or scripts fetched from anywhere.

**The same error is one report.** Thrown on the same line, reached the same way and saying the
same, it is counted on the page it has ("happened 214 times, last ..."), which keeps the request,
the arguments and the user of the first time. Another message is another report, up to 100 for one
place in the code; after that the newest is counted. `error.callback` and `error.stream` still run
for every one, so a callback that sends mail sends one per failed request.

### config/framework.php — the `view` key

```php
'view' => [
    'caching'    => true,   // compile templates once
    'minify'     => true,
    'auto-check' => true,   // notice an edited template: one stat per file per render
],
```

View, session, redis, route caching and profiling all live in this one file. There is no
`config/view.php`, `config/session.php` or `config/redis.php` — a `Config::get('view.…')`
looks for that file, warns and returns `false`. Read them with `Config::framework('view.caching')`,
which returns the value and `null` when unset.

Compiled views live in `zFramework/storage/views`. The manifest tracks every
file a template depends on — layouts and nested includes as well — so a changed
partial invalidates the cache on its own. Clear it on deploy anyway:
`php terminal cache clear views`. With `auto-check` off nothing is compared and an
edit shows only after that command, so turn it off only where every deploy runs it.

### PHP settings

```ini
opcache.enable = 1
opcache.memory_consumption = 512
opcache.max_accelerated_files = 50000
opcache.validate_timestamps = 0   ; reload FPM on deploy for this to be safe

realpath_cache_size = 4M
expose_php = Off
display_errors = Off
```

opcache is not optional: without it PHP recompiles every included file on every
request. Measured on the skeleton — same machine, same requests, 25-request
medians:

| | opcache off | opcache on |
|---|---|---|
| `/` | 19.5 ms | 7.4 ms |
| 404 | 15.2 ms | 8.1 ms |

The framework loads ~55 files and ~190 KB of code per request; compiling that is
most of the difference. It also changes what is worth optimising — file count
matters with opcache off, round-trips (connections, queries) with it on.

`validate_timestamps = 0` means PHP stops checking files for changes — reload
PHP-FPM as part of your deploy, or code changes will not be picked up.

### Thousands of simultaneous connections

Requests that find every PHP-FPM worker busy wait in the socket's queue. Linux caps that queue
at `net.core.somaxconn` (4096 by default) whatever FPM asks for, and nginx answers 502 to what
does not fit. Raise both when more than about 4000 clients can wait at once:

```ini
; the FPM pool
listen.backlog = 16384
```
```bash
# /etc/sysctl.d/99-somaxconn.conf, then: sysctl --system && systemctl restart php-fpm
net.core.somaxconn = 16384
```

Measured with 10,000 connections: 502s by the thousand at 4096, none at 16384. The queue makes
nobody faster - the last client in it waits for seconds - it only stops refusing them.

### Database connection

```php
// database/connections.php
[\PDO::ATTR_TIMEOUT, 2],   // seconds to wait for the server to answer
```

Set a connect timeout, and write the host as an address. Without a timeout the
driver's default applies, and a database that is down costs **every request** its
full wait before the 503 goes out — measured at 2s per request with the server
stopped, and up to the server's own `connect_timeout` (ten seconds and more) for
a host that is unreachable rather than refusing. A host written as `localhost`
doubles it: the name is tried over IPv6 first, then again over IPv4.

This is a ceiling on connecting, not on queries. Lower it to `1` when the
database is on the same machine or the same rack.

### Compiled routes

```bash
php terminal route cache    # compile the route table
php terminal route clear    # drop it - run after changing a route file
php terminal route list     # list the registered routes — see the caveat below
```

Route files are parsed **and executed** on every request: with 1000 routes that
is 1000 `Route::get()` calls before the one being served is even found. Caching
the table replaces all of it with a single `include`.

```php
// config/framework.php
'route' => [
    'caching'    => true,   // false: ignore the cache file even if one exists
    'auto-check' => true,   // ignore it when a route file changed
],
```

`auto-check` records the route files the cache was built from and compares their
modification times on each request. Edit a route and the next request rebuilds
the table by itself — no `route clear`, no stale routes, no first-request-only
surprise. Directories are watched too, so adding or deleting a route file counts
as a change. `route/dynamic/` is not watched, since it never enters the cache.

The rebuild writes to a temporary file and renames it into place, so a request
reading the cache never sees a partial one and two requests racing to refresh it
converge on the same table. opcache is invalidated for that file, which matters
under the recommended `opcache.validate_timestamps = 0`.

**`route list` is not the whole table.** Routes registered conditionally — behind a module's
`status`, inside `route/dynamic/`, or behind any runtime condition — may not appear. To know
what is really registered, read `route/web.php`, `route/api.php`, `route/dynamic/*` and each
enabled module's `route/web.php`.

**URLs are stored as literal strings**, so a prefix built from request state — a locale, a
tenant — is frozen at build time. Those groups belong in `route/dynamic/`; if most of the
routing is dynamic, leave `caching` off rather than maintaining the split.

**The assumption this makes:** a route is declared unconditionally, or under a
condition identical for every request. A route wrapped in something
request-dependent — `if (Auth::check())`, a tenant flag — would be captured as it
looked for whichever request happened to trigger the rebuild, then served to
everyone. Put those in `route/dynamic/`, or better, express them as middleware.

Routes handled by a closure are never written, whether from the CLI or a
refresh — the request still works, there is simply no cache until they are
replaced with `[Controller::class, 'method']`.

Cost is one `stat()` per route file per request. In production the deploy script
rebuilds the cache, so it can be `false` there.

**A cached table is a snapshot.** Anything declared inside a condition that
varies per request is frozen as it was when the cache was built — and no CLI
process is logged in:

```php
if (Auth::check()) Route::get('/panel', [PanelController::class, 'index']);
// cached as: not registered at all -> 404 for everyone, forever
```

Two ways out, in order of preference:

**1. Move the decision to middleware.** The route always exists; access is
decided per request. Works with caching and with any long-running setup:

```php
Route::middleware([Auth::class])->group(fn() => Route::get('/panel', [PanelController::class, 'index']));
```

**2. `route/dynamic/`** — never cached, always executed. For definitions that
genuinely cannot be static (per-tenant feature flags, licence-dependent
modules):

```php
// route/dynamic/tenant.php
if (tenant()->hasFeature('reports')) Route::resource('/raporlar', ReportController::class);
```

The cached table and this directory are merged on every request, so the two mix
freely.

A closure cannot be written to the cache — `var_export()` has no way to. It used
to keep the whole table out; now it keeps only its own file live. The table is
cached with a note in the closure's place (`['live' => file, 'at' => 'line/n']`), and
at boot that file alone is included again — after the providers and modules, as on
an uncached boot — and the closure at that line put back where the note is; same
position, same key, so route order is untouched. `route cache`
lists the live files. With six closures in two files that is ~0.24 ms per
request against ~0.95 ms for parsing every route file; move the closures to
`[Controller::class, 'method']` and it is ~0.

A live file that no longer defines what the cache expects — a closure route added
or removed without `route cache` being run again — is reported as a stale cache
on the next request rather than served as a 404.

How a boot gets its route table:

```mermaid
flowchart TB
    subgraph Build["1 · building the cache"]
        direction LR
        CMD["php terminal route cache"] --> FILE[("routes.cache.php<br/>the table · a live note<br/>where a closure was")]
    end

    subgraph Boot["2 · Run::boot()"]
        direction LR
        B{"cache file there,<br/>caching on?"} -- "yes" --> C{"auto-check:<br/>a route file<br/>changed?"}
        C -- "no" --> T["table loaded<br/>with one include"] --> L["Route::revive()<br/>live files again,<br/>closures put back"]
        B -- "no" --> F["every route/*.php<br/>executed"]
        C -- "yes" --> F
        F --> RB{"auto-check on,<br/>cache file there?"} -- "yes" --> W["cache rebuilt<br/>from this run"]
    end

    subgraph Request["3 · every request"]
        direction LR
        D["route/dynamic/<br/>executed, merged in"]
    end

    Build --> Boot --> Request
```

### The table scheme, and APCu

A web request reads the table scheme through a PHP copy of
`storage/db/<db>/scheme.json`, so it comes out of opcache instead of being JSON-decoded
every time. The copy is found through `scheme.<mtime>-<size>.php` next to the JSON, whose
name changes with the scheme: a migration is seen at once even with
`opcache.validate_timestamps=0`. The scheme itself is in `storage/db/_schemes/`, one file
per distinct scheme, so a hundred tenants with the same tables take one copy of opcache
memory (about 350 KB for 100 tables). Should opcache be full, the JSON is read as before.
Nothing to configure.

Without opcache the `apcu` extension holds the scheme in shared memory instead, and
without either the file is read. APCu is still worth installing: it backs
[`GlobalCache`](#8-cache).

### Measuring, on the machine that serves

```bash
php terminal bench run
```

Reports what a request actually pays for on *this* server: opening a database
connection and reopening it from the pool, building the table scheme against
reading it from cache, config lookups, the route table and what matching one
costs — then your own global middlewares, which is usually where the rest of the
time is. It ends with the two totals side by side.

Everything the framework does is measured without being changed: nothing is
written and no cache is cleared. The middlewares are the exception, because a
middleware cannot be timed without being run — so whatever yours do, they do. It
warns before it starts. Under the terminal there is no session, so anything
behind `Auth::check()` is neither reached nor measured, and the figure comes back
as a floor rather than the whole cost.

```bash
php terminal bench web --url=https://example.com
```

The terminal's php reads its own ini, so it cannot tell whether the *site* has opcache. This asks the
site: opcache on or off and how full, `validate_timestamps`, and under FPM how many processes there are
and how often they ran out. Without opcache a page was about four times slower here. It puts a file
with an unguessable name in the document root, requests it once and removes it.

Run it there rather than locally, because the numbers do not travel. `host=localhost`
is a unix socket on Linux and a TCP connection on Windows, and those differ by an
order of magnitude; opcache changes what boot costs and nothing about what a
connection costs. Optimising against local figures is how an afternoon goes into
the wrong 0.2 ms.

The connection lines are the ones to read first. If *reopen* is no faster than
*first open*, connection pooling is not working and everything else is noise
beside it. And if *your global middlewares* dwarfs *framework overhead*, the
framework is not what the request is waiting for.

### Recording real requests

`bench run` measures one moment on demand. The **Profiling** module under
`modules/` records what actual requests cost, one file per request under
`analysis/profiling/`, and `/profiling` compares them (in the menu whenever the module is on;
with `enabled` false it shows the old runs and says recording is off).

```php
// config/framework.php
'profiling' => [
    'enabled' => true,
    'rate'    => 0.05,   // one request in twenty
    'keep'    => 200,
],
```

**Replay** (`/profiling/replay`, debug only) runs a page again and accounts for every millisecond of it:

- **Who took it**: starting up, middlewares, controller, database, templates, session, cache, calls to other
  servers, mail, deferred work. Each is counted once, without what ran inside it, so together they are the whole
  request; what no step covers is shown as *not measured*. Run the page again after a change and each line says what it gained.
- **Steps**: all of them on one timeline, boot opened up to each provider, module and middleware.
- **Database**: when it connected, and for each query when it was sent, when it came back, the rows, and the line
  of your code that asked. The same text run several times is pointed out.
- **Answer**: the page or the JSON it returned, its headers, where a redirect goes.

It needs no switch: the page sends the request with an `X-Profile-Run` header and only that one is
recorded, apart from the rest. Once, unless you ask for five or twenty; GET only, as the visitor
looking at it. A recorded request opens from its row without running anything. Queries are shown without
their values and cookies without theirs. A long-running worker records nothing, so there is nothing to
replay under one.

An application reports a step of its own the same way the framework does:

```php
$timing = Run::timing();          // 0 unless this request is being profiled
$report = $this->build($rows);
if ($timing) Profiler::mark('report', hrtime(true) - $timing, 'monthly report');
```

`/profiling/queries` shows what the query analyzer (`queryAnalyze`, debug only) recorded: each
query shape with its runs, total and average time, rows scanned and returned, its indexes and the
urls calling it, most total time first, and every suggested index once, without the ones the table
already has or a longer suggestion covers. Tick them and either **Write to migration** (`static
$suggested_indexes`, created by the next `db migrate` in the suggested order) or **Run now** (created on the spot; a table with a
migration loses it at its next `db migrate` unless it is written there too). Only what the records
suggest right now is accepted. It needs `debug` on, because `/profiling` has no login, and it shows
the statement without its bound values. With the analyzer on, a request's
record says `analyzer`: its queries ran twice.

**Repeated in one request** lists the queries one line of code ran five times or more in a single
request, with that line (`resource/views/…/list.php:42`; for a relation, where it was called on the
row, not the model), how many of them differed and what they cost together. Set `queryAnalyze` to
`true` for it: a sampled analyzer counts only what it sampled.

```mermaid
flowchart TB
    subgraph Analyzer["1 · DbCollector"]
        direction LR
        Q["a SELECT through<br/>DB::prepare()"] --> C{"debug · sampled ·<br/>no ignoreAnalyze?"}
        C -- "no" --> X["not analysed"]
        C -- "yes" --> S{"would running it<br/>again act?<br/>@var := · GET_LOCK()"}
        S -- "yes" --> E1["EXPLAIN only"] --> REC[("analysis/queries/*.jsonl<br/>or system_db_collector")]
        S -- "no" --> E2["EXPLAIN + measured run<br/>MariaDB ANALYZE ·<br/>MySQL EXPLAIN ANALYZE"] --> REC
    end

    subgraph Tab["2 · Queries tab of /profiling"]
        direction LR
        P["grouped by fingerprint ·<br/>index suggestions"]
        P --> W["Write to migration<br/>static $suggested_indexes"] --> M["next db migrate<br/>creates it, keeps it"]
        P --> N["Run now<br/>CREATE INDEX"] --> M2["next db migrate of a<br/>table with a migration<br/>drops it"]
    end

    Analyzer --> Tab
```

`SQL_CALC_FOUND_ROWS` is not analysed at all: the analyzer's statement would become the one
`FOUND_ROWS()` answers for.

Two switches on purpose: the module can be disabled in its `info.php` and then
nothing is recorded whatever the config says, and the config can be off while the
module stays installed.

Each record holds boot, handle and total, peak memory, files loaded, and whether
opcache and apcu were on — because what a number means depends on those. The
report groups by url and leads with the **median**: one request that waited on a
busy disk drags a mean somewhere no request actually went. The gap between best
and worst is how much the machine is interfering rather than the code.

*boot* is everything before the route was matched; *handle* is matching, the
controller and rendering. Those two are not split further, which would mean
timing code inside `Route::run()` and `View::view()` — read by everyone, useful
to almost nobody.

### Checklist

- [ ] `framework.php`: `debug => false`, `x-powered-by => false`, `force-https => true`
- [ ] `view.caching => true`, view cache cleared on deploy
- [ ] opcache on, FPM reloaded by the deploy script
- [ ] `zFramework/storage/` and `error_logs/` writable by the web user, and not
      reachable over HTTP — only `public_html/` should be served
- [ ] no `sqlDebug(true)` left in the code (it writes to `/db-debug/` on every query)
- [ ] `database/connections.php` credentials outside version control
- [ ] `error.stream` set once there is more than one app server, so errors land
      somewhere central instead of on each machine's disk
- [ ] `php terminal route cache` run by the deploy script, after the new code is
      in place
- [ ] on your own Linux server: php-application-server (§20.1), `php terminal run server reload` after a deploy
- [ ] with PHP-FPM, as on shared hosting: `php terminal build` (§14.6), if you use it, before FPM is reloaded
- [ ] `php terminal db migrate` run before the new code goes live

---

## 20. Long-running workers

**Optional.** zFramework runs on PHP-FPM, shared hosting and the built-in dev
server as it is — `public_html/index.php` is the entry point and nothing on this page is required.

Under FPM every request rebuilds the application: include the framework, load the providers, register the
routes, then answer. A long-running worker boots once and keeps the process alive, so a request only costs
the request. The server for that is php-application-server (§20.1); `php terminal queue work` is such a process too.

```
FPM      : boot + handle, per request
Worker   : boot once, then handle only
```

Workers hold the old code in memory until they are told otherwise: a deploy that does not end in
`php terminal run server reload` serves the previous version.

### What changes for your code

**State does not reset by itself.** Under FPM the process dies and takes
everything with it; here it does not. `Run::resetState()` clears what belongs to
a request — the logged in user, session, language, mail recipients, the matched
route — after every one. Framework classes handle their own through
`flushRequestState()`; **static properties in your own code are yours to clear.**
Write the same method, static, in a class under `App/` or `modules/`, and it is
called after every request:

```php
class Cart
{
    private static array $items = [];

    public static function flushRequestState(): void
    {
        self::$items = [];
    }
}
```

These go back to what they were when the worker booted, as they do under FPM:

- `ini_set()`, `error_reporting()`, `set_time_limit()`, `putenv()`, the time zone,
  `setlocale()`, `mb_internal_encoding()`, `umask()`, `chdir()`
- error and exception handlers
- `View::bind()` and `View::directive()` called during a request, `$GLOBALS['menu']`,
  and what `globals('name', $value)` wrote
- the database connection: an open transaction is rolled back, and after a query that
  leaves something on the server (`SET`, `@variable`, `CREATE TEMPORARY TABLE`,
  `GET_LOCK()`, `LOCK TABLES`, `USE`, `CALL`) the next request gets a clean connection

Not covered: a variable you write into `$GLOBALS` yourself, an autoloader added
during a request, and such a query sent through the PDO object (`$db->connection()->exec()`)
instead of `$db->prepare()`.

A static that survives a request is not a slow leak, it is one visitor being
served another's data.

```bash
php terminal state check    # statics that would leak between requests
```

Every leak found in this framework so far was the same mistake: somebody added a
static and nobody remembered to clear it. So it is checked rather than watched
for. The command walks `zFramework/Core`, reads each `flushRequestState()` to see
what it actually assigns, and reports anything that is neither cleared nor
declared as deliberate boot state in `Kernel/Modules/State.php`. It reads the files
of `App/` and `modules/` too, `static $x` inside a function included. One that may
stay says so at the end of its line: `# stays: a lookup table`.

Nothing it reports is automatically a bug — the route table and database handles
survive on purpose, and that is the whole point of booting once. What it gives
you is the difference between a decision and an oversight. Worth running before a
release, and after adding a static to a framework class.

**`die()` and `exit` kill the worker, not the request.** The framework no longer
uses them: `abort()`, `redirect()`, `refresh()` and file downloads throw a
`ResponseSignal` that `Run::handle()` turns into the response. Behaviour under
FPM is unchanged. Avoid `die()`/`exit` in application code for the same reason.

**`header()` and `setcookie()` do nothing under CLI**, which is what a worker
runs as. `Response::header()` and `Cookie::set()` collect them instead and the
worker attaches them to the response. Calling PHP's `header()` directly works
under FPM and silently disappears under a worker.

**Uploads and headers read as under FPM.** `$_FILES` is filled in PHP's own shape and
`File::upload()` stores from it; `move_uploaded_file()` itself refuses everything under
CLI, so do not call it directly. `getallheaders()` is defined for the worker.

**Routes are registered at boot.** `route/web.php`, `route/api.php` and the module
route files are read once, when the worker starts. `route/dynamic/` is the exception:
`Run::handle()` restores the booted table and re-reads that directory on every
request, under a worker as under FPM — so a definition there can depend on request
state. Anything in the other files cannot; conditions that vary per request belong
in middleware, not in a route file. With debug off a worker lists the directory once:
a file added to it is seen after a reload, like every other route file.

**Errors and `force-https` under a worker.** The error page is rendered into the
worker's response with a real 500 status, exactly as under FPM. `force-https` is
enforced per request in `Run::handle()` (bootstrap's redirect only runs under a web
SAPI), so a plain http request gets a 301 to the https url from the worker too.

**Database connections live for hours.** MySQL closes an idle one after
`wait_timeout`; the first query afterwards fails with "server has gone away".
The framework reconnects and retries that query once - outside a transaction only
(§2.7), and not a write whose answer was lost on the way. A real SQL error is not
retried.

### Before switching

- [ ] Own static properties audited, cleared where they hold request state
- [ ] No `die()` / `exit` in application code
- [ ] `header()` / `setcookie()` calls replaced with `Response::header()` / `Cookie::set()`
- [ ] Conditional routes moved to middleware
- [ ] `max-requests` set in `server.json` — a worker recycled periodically bounds any leak you missed
- [ ] Deploy script runs `php terminal run server reload`
- [ ] Watched in staging: a rising worker restart rate means a leak or a fatal loop

A useful test: send two requests as different users through the same worker and
assert the second response contains nothing of the first.

### 20.1. php-application-server

[php-application-server](https://github.com/mustafaomereser/php-application-server) keeps the application
in memory and is PHP itself: nginx talks to the worker directly. On the same four cores, 4 workers, FPM with `php terminal build`:

| requests/s | PHP-FPM | php-application-server |
|---|---|---|
| Empty page | 14,900 | 56,300 |
| 20 rows from MySQL | 7,100 | 16,400 |
| Start page, a new session for every request | 5,400 | 5,800 |

The gain is the boot and the class loading, about 0.2-0.3 ms of a request. A page that spends 50 ms in queries
stays a 50 ms page. It needs a Linux server of your own with `pcntl`, `posix` and `sockets`; on shared hosting
stay with FPM and `php terminal build` (§14.6), which has no part in this: workers read the files themselves.

```bash
composer require mustafaomereser/php-application-server:^1.4
php terminal run server           # serve, in the foreground
php terminal run server --watch   # while developing: a saved file is in use a moment later
php terminal run server status    # each worker: its request and for how long, memory
php terminal run server reload    # after a deploy: new workers, no request lost
php terminal run server stop
```

Settings are in `server.json` in the project root:

```json
{
    "app": "zFramework/Kernel/worker.php",
    "listen": "127.0.0.1:8080",
    "workers": 4,
    "max-workers": 32,
    "max-requests": 10000,
    "request-timeout": 300,
    "max-body": "16M",
    "max-upload": "128M",
    "slow-log": 3,
    "pid-file": "zFramework/storage/app-server.pid",
    "php": {
        "opcache.enable": 1,
        "opcache.enable_cli": 1,
        "opcache.validate_timestamps": 0,
        "opcache.jit": "tracing",
        "opcache.jit_buffer_size": "64M"
    }
}
```

`workers` is how many requests run at the same time: 1-2 per core for pages that compute, more for pages that wait
for a database (16 did best on 4 cores). Every worker keeps a database connection. While all of them wait, for a
slow query or another service, more are started, up to `max-workers`. It stops earlier by itself: at 80 %
of the database's `max_connections`, which the worker asks for, and when the memory gets short. A worker with nothing
to do gives the memory of its requests back. A page that takes longer than `request-timeout` seconds is ended and
named in the log; a job that needs longer belongs in the queue, or says so itself: `AppServer::timeout(0)` (version 1.3). These need version 1.2 of the server, an older one
refuses to start with them; a reload brings in a new version of it too. `listen` takes `unix:/path` too,
which is about 40 % faster than TCP. The other options are in the server's README.

**Everything under "What changes for your code" above applies**: statics, `die()`, `header()`, routes at boot. Without
`--watch` an edit shows after a reload only.

`max-upload` is the limit for forms with files. They go to the disk while they arrive, so it costs no memory; `max-body` is
for everything else. Requests longer than `slow-log` seconds are in the log, with how much of the time was computing and
not waiting. The queue and the schedule need no service and no crontab of their own, the server keeps them running, starts
them again, and gives them the new code on a reload:

```json
    "programs": {
        "queue": "php terminal queue work",
        "mails": { "command": "php terminal queue work mails", "processes": 2 },
        "schedule": { "command": "php terminal schedule run", "every": 60 }
    },
```

nginx serves the files and passes the rest on:

```nginx
upstream app { server unix:/run/myapp/app.sock; }   # no keepalive here, see the server's README

server {
    listen 443 ssl;
    server_name example.com;
    root /var/www/myapp/public_html;
    client_max_body_size 128m;                      # as max-upload

    location / { try_files $uri @app; }
    location ~ \.php$ { try_files /dev/null @app; }  # never as a file: that would show the source
    location ~ /\.(?!well-known/) { return 404; }

    location @app {
        proxy_pass http://app;
        proxy_http_version 1.1;
        proxy_set_header Connection close;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;  # without it every request counts as http
    }
}
```

As a service, `/etc/systemd/system/myapp.service`:

```ini
[Service]
# How many connections may wait for a worker: the kernel's 4096 are gone when thousands of visitors come at once. The + is for root.
ExecStartPre=-+/bin/sh -c 'read n < /proc/sys/net/core/somaxconn; [ "$$n" -ge 16384 ] || echo 16384 > /proc/sys/net/core/somaxconn'
ExecStart=/usr/bin/php /var/www/myapp/zFramework/vendor/bin/app-server /var/www/myapp/server.json --listen=unix:/run/myapp/app.sock
ExecReload=/bin/kill -HUP $MAINPID
RuntimeDirectory=myapp
User=www-data
Restart=always
KillMode=mixed
OOMPolicy=continue
LimitNOFILE=65536
TimeoutStopSec=40

[Install]
WantedBy=multi-user.target
```

then `systemctl reload myapp` ends a deploy. `php terminal tests run app-server` runs the sign-in, form and session
tests on it.

---

## 21. Push Notifications

Reaching a user who is not on the site — with the site closed, the tab gone,
the phone in a pocket. Web push is a browser standard: no account with a
vendor, no SDK, no native app. Chrome, Firefox, Edge and Safari 16.4+.

```php
PushNotification::toUser($user['id'])->send([
    'title' => 'Order shipped',
    'body'  => 'Tracking number 123456789',
    'url'   => '/orders/812',
]);
```

**See it running:** `/demo/push-notification` - subscribe the browser, then send to it, to
yourself, to a topic or to everyone, and read the calls under each card.

### Setting it up

**1. Generate a key pair** — once per application, and keep it out of the
repository:

```bash
php terminal push-notification keys app
```

Paste both keys into `config/push-notification.php` and set `subject` to a `mailto:` url a
push service can reach you at. Replacing a key pair invalidates every
subscription taken with the old one.

**2. Create the table:**

```bash
php terminal db migrate
```

**3. Subscribe from the browser:**

```html
<script src="/assets/js/push-notification.js"></script>
<button id="notify">Notify me</button>

<script>
document.getElementById('notify').onclick = async () => {
    const result = await PushNotification.subscribe({ topics: ['orders'] });
    if (!result.status) console.log('not subscribed:', result.reason);
};
</script>
```

`push-notification.js` registers `/service-worker.js`, asks for permission, subscribes and posts the
result to `/push-notification/subscribe` with the page's csrf token. The public key comes
from `/push-notification/config`, so it is never pasted into javascript by hand.

**Ask at the right moment.** A browser gives a site one good chance at the
permission prompt — a user who says no is not asked again by anything until
they change it in settings. Call `subscribe()` from a click on something that
says what will be sent, never on page load.

### Choosing who to notify

The `to*` methods are filters and combine:

```php
PushNotification::toUser($id)->send('Your report is ready');   // one user's devices
PushNotification::toUser([3, 9])->toTopic('billing')->send([...]); // both must match
PushNotification::toTopic('news')->send([...]);                // whoever asked for it
PushNotification::toAll()->send([...]);                        // every subscriber
PushNotification::toSubscription($row)->send([...]);           // one known device
```

Topics are what the device subscribed with, not what the message is about — a
device that asked for nothing is not reached by a topic send. That is what
makes "only tell me about billing" work without a preferences table.

### The payload

```php
PushNotification::toAll()
    ->urgency('high')       // very-low | low | normal | high
    ->ttl(3600)             // how long the push service holds it for an offline device
    ->collapse('basket')    // a newer message with this topic replaces the undelivered one
    ->send([
        'title'  => 'Back in stock',
        'body'   => 'The thing you wanted is available again',
        'icon'   => '/assets/img/icon.png',
        'url'    => '/products/12',
        'tag'    => 'stock-12',            // replaces a notification already on screen
        'data'   => ['product_id' => 12],  // reaches the service worker untouched
    ]);
```

`icon`, `badge` and `url` come from the application's `defaults` in
`config/push-notification.php` when not given. A string payload is a title:
`PushNotification::toAll()->send('Deploy finished')`.

**Payloads are small.** The limit is 4078 bytes after encryption headers —
send an identifier and let the service worker fetch the rest.

### Several applications

An installation can serve several products, each with its own key pair and its
own subscribers, and none of them able to notify another's users — a browser
only accepts a message signed by the key it subscribed with.

```php
// config/push-notification.php
'apps' => [
    'app'   => ['channel' => 'webpush', 'subject' => 'mailto:...', 'public_key' => '...', 'private_key' => '...'],
    'admin' => ['channel' => 'webpush', 'subject' => 'mailto:...', 'public_key' => '...', 'private_key' => '...'],
],
```

```php
PushNotification::app('admin')->toTopic('errors')->send([...]);
```

```js
PushNotification.subscribe({ app: 'admin', topics: ['errors'] });
```

### Sending in the background

A push is one HTTPS request per subscriber, 100–400 ms each — a broadcast to
50.000 devices is not something a visitor waits for. With `push-notification.queue` on and
a [queue driver](#82-queue) there, `send()` hands the work over in chunks and returns:

```bash
php terminal queue work push-notification
```

The return value says what happened either way:

```php
['queued' => 0, 'sent' => 128, 'failed' => 3, 'removed' => 2, 'errors' => [...]]
```

`removed` is subscriptions the push service reported as gone — an uninstalled
browser, cleared site data — deleted on the spot. Ones that merely keep failing
are dropped after `push-notification.max_failures` attempts. Without that a subscriber table
is eventually mostly browsers that no longer exist.

### Terminal

```bash
php terminal push-notification keys {app}          # generate a VAPID key pair
php terminal push-notification test                # check encryption against the RFC vectors
php terminal push-notification send {app} --all --title=Hello --body=Text
php terminal push-notification subscribers {app}   # who is subscribed
php terminal push-notification prune {app}         # delete subscriptions that keep failing
```

`test` is the one to run first on a new server: it encrypts the RFC 8291 §5
worked example and compares it byte for byte, which is the only way to find out
that openssl is wrong before a browser silently discards a message it could not
decrypt.

### What can go wrong

- **https is required**, except on `localhost`. A service worker will not
  register otherwise, so nothing subscribes.
- **iOS only pushes to installed web apps.** Safari 16.4+ supports web push,
  but the user has to Add to Home Screen first; a page in a Safari tab cannot
  subscribe.
- **`/service-worker.js` has to be at the document root.** A service worker only controls
  pages at or below its own path, and one served from `/assets/js/` controls
  nothing.
- **The endpoint is a credential.** Anyone holding it can push to that device
  through your key. It is stored, never rendered.
- **The endpoint's host must be a DNS name or a canonical IP that resolves to a
  public address.** Numeric spellings (`2130706433`, `0x7f000001`, `127.1`), NAT64
  wrappers and names that resolve nowhere are refused - the server POSTs to that
  url, so the guard is what keeps a subscription from becoming an SSRF probe.

### Another channel

Web push is one implementation of
[`Channel`](zFramework/Core/Facades/PushNotification/Channel.php) — deliver one
message, validate one subscription, tell the client what it needs. An
application that later wants FCM for its android build extends that class and
names it in config; nothing in the call sites changes.

## 22. Pusher Channels

The page is open and something happened elsewhere — a new message, an order,
a progress bar that should move. [Pusher Channels](https://pusher.com/channels)
keeps a websocket from the browser to Pusher, and the server publishes into it.
This is the other half of §21: push notifications reach a user who has left,
Channels reach the one who is here. They sit side by side.

```php
Pusher::trigger('orders', 'created', ['id' => 812, 'total' => '49.90']);
```

```html
<script src="/assets/js/pusher.js"></script>
<script>
LivePusher.on('orders', 'created', order => addRow(order));
</script>
```

**See it running:** `/demo/pusher` on a fresh install - chat, ping, a server-fed
progress bar, private and presence channels, each with its code. `/demo` lists the
examples; all of them live in `modules/Examples`, which is yours to delete. (The path is `/demo`, not `/examples`, because XAMPP proxies
`/examples` to Tomcat.)

No SDK on either side of the framework: the server talks to Pusher's REST API
with a signed POST (that is all the official library does), and the page loads
Pusher's own `pusher-js` from their CDN when it is not already there.

### Setting it up

**1. Create a Channels app** at dashboard.pusher.com and paste its four values
into `config/pusher.php`:

```php
'apps' => [
    'app' => ['app_id' => '1234567', 'key' => '…', 'secret' => '…', 'cluster' => 'eu'],
],
```

`secret` never reaches a page; `key` is public by design. Keep the file out of
a public repository the way `config/crypt.php` is.

**2. Check it:**

```bash
php terminal pusher status      # the API answers, or which of the four is wrong
php terminal pusher test        # sends `ping` to `zf-test`; watch it arrive in the dashboard's Debug Console
```

**3. On the page** — `pusher.js` reads the key and cluster from
`/pusher/config`, so nothing is pasted into javascript by hand:

```js
LivePusher.on('orders', 'created', order => ...);
LivePusher.on('orders', { created: fn, cancelled: fn });   // several events at once
LivePusher.off('orders');                                    // leave the channel
```

### Private and presence channels

A channel named `private-…` or `presence-…` asks the server whether this
socket may join. `/pusher/auth` answers, behind the Auth middleware, and the
policy is in `App/Controllers/PusherController.php` — the default lets any
signed-in user into any private channel, and the comment there shows where to
narrow it:

```php
if (str_starts_with($channel, 'private-orders-') && !str_ends_with($channel, '-' . $user['id'])) abort(403);
```

Presence channels also carry who is in them. The controller sends `user_id`
and a `user_info` with the user's name; the page gets the members:

```js
LivePusher.on('presence-room-4', {
    'pusher:subscription_succeeded': members => members.each(m => show(m.info.name)),
    'pusher:member_added':           m => show(m.info.name),
    'pusher:member_removed':         m => hide(m.id),
});
```

`pusher.js` posts the page's csrf token with the auth request; a page with no
form on it gets the token from `/pusher/config` instead.

### When the call is made

`trigger()` never makes the visitor wait. `config/pusher.php` `dispatch`:

| | | |
|---|---|---|
| `defer` (default) | after the response is sent, same process | nothing to run; lost if the process dies first |
| `queue` | `Queue::push`, a worker sends it | survives the request; `php terminal queue work pusher` |
| `inline` | right now | `trigger()` returns whether Pusher took it |

`Pusher::triggerNow()` is always inline and returns `['ok', 'status', 'body', 'error']`.

### Not echoing back to the sender

The page that caused the event usually updated itself already. Pass its socket
id and that connection is skipped:

```js
const socketId = await LivePusher.socketId();   // send it with the form
```
```php
Pusher::trigger('orders', 'created', $order, request('socket_id'));
```

### Several apps

One entry per product in `apps`; `Pusher::app('admin')->trigger(…)` picks one,
the static call is the `default`. On the page `LivePusher.app('admin').on(…)`
does the same, and both endpoints take `?app=admin`.

### Self-hosted

[Soketi](https://docs.soketi.app) and other pusher-compatible servers speak the
same protocol. Put the server in the app's `host`, `port` and `scheme`; the
cluster is then ignored, and `/pusher/config` tells `pusher-js` where to
connect.

### Webhooks

Pusher can POST to you when a channel becomes occupied or a member joins.
Verify the body before trusting it:

```php
if (!Pusher::webhook(file_get_contents('php://input'), $_SERVER['HTTP_X_PUSHER_KEY'], $_SERVER['HTTP_X_PUSHER_SIGNATURE'])) abort(403);
```

### What can go wrong

- **`trigger()` returns false and nothing arrives**: the app has no
  credentials. It is a quiet false on purpose, so the call site is the same on
  a machine without an account; `pusher status` says which value is empty.
- **HTTP 401 from the API** is the key or secret; **404** is the app_id or the
  cluster. `pusher status` prints both.
- **The page connects but `private-…` fails with 403**: the controller's policy
  refused it, or the request had no csrf token — the auth endpoint is a POST
  like every other one.
- **Limits**: 100 channels per trigger, 10 KB of data per event, channel names
  from `A-Za-z0-9_-=@,.;`. All refused before the request goes out, with the
  reason, as an `InvalidArgumentException`.

---

<a href="https://buymeacoffee.com/mustafaomereser" target="_blank"><img src="https://www.buymeacoffee.com/assets/img/custom_images/orange_img.png" alt="Buy Me A Coffee" style="height: 41px !important;width: 174px !important;" ></a>
