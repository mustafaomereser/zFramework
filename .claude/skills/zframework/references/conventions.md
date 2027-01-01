# zFramework — Decisions, Traps, Performance

## Settled design decisions

These are deliberate. Do not "fix" them, do not propose refactors, do not report them as security
findings.

| Topic | Decision |
|---|---|
| `Crypter` | For API tokens and cookie obfuscation. Not for passwords — passwords use bcrypt. |
| `auth-password` cookie | Logs the session out when the password changes. Intentional. |
| SQL identifier interpolation | Column names come from developer code and cannot be manipulated from outside. |
| `uniqid()` in `whereBetween` | No collisions in request-scoped PHP. |
| `$GLOBALS` DB/schema cache | A performance decision, worth ~200 ms. |
| `DB.php` god object | Deliberately one file; it will not be split. |
| `eval()` and `extract()` in View | Templates are written by the developer, never user input. |
| `Str::rand()` / `rand()` | Good enough given the CSRF timeout and the form-based token flow; api_token is 60 chars and is not stored. |
| `@` operators | Deliberate. Do not clean them up. |
| `checkSSL()` domain in AutoSSL | The domain does not come from outside; the SSRF risk is accepted. |
| Validator `Unique`/`Exists` instantiation | `equivalent` is supplied by the developer. |
| PHPUnit | None, and none planned - the framework ships its own harness (`php terminal tests`, plain-PHP files in `tests/`). |
| `scheme.json` | Deleted by the Kernel after migrations — that is normal. The `scheme.*.php` beside it points at its opcache copy in `storage/db/_schemes/`, shared by tenants with the same tables. |

## Known traps

- **Never echo what `errorHandler()` returns.** `handle.php` already prints it, so
  `die(errorHandler($e))` renders the page twice. Correct form: `errorHandler($err); die;`
- **Alerts survive a redirect, and that is load-bearing.** `Run::sendSignal()` clears
  `Alerts` and `JustOneTime` after a `ResponseSignal`, but skips the clear when the
  signal carries a `Location` or `Refresh` header (`$signal->navigates()`; `tests/http.php`
  covers it over a real socket). Without that skip the whole
  flash-then-redirect pattern is dead: `Alerts::danger(…); return back();` writes the
  alert, the 302 goes out, and the alert is deleted before the browser has fetched the
  page that would have shown it — every validation message, every "saved", silently
  gone, on every screen. A response with a body (an `abort()` page, a download) is
  cleared as before, because it did get its chance to render them.
- **Rows are arrays.** `$row->col` does not work — it yields `null` plus a warning.
- **A query consumes the builder.** `prepare()` ends in `reset()`, so every `where`, `limit` and
  `orderBy` is gone the moment a query runs — by design, so one model instance can be reused.
  What bites is asking the same builder a second time:

  ```php
  $q     = (new Post)->where('user_id', Auth::id());
  $total = $q->count();               // runs, and clears the where
  $items = $q->limit(0, 20)->get();   // every user's posts
  ```

  Nothing errors and the count is right, so the wrong list looks correct. `paginate()` is safe —
  it snapshots `buildQuery` and puts it back, and so does `updateOrInsert()`. Everywhere else,
  either build the second query from scratch - `toggleAttach()` does - or take the row and use
  the closures it carries: `$row['update']($sets)`, `$row['delete']()`, which re-establish
  `where(primary, id)` themselves. Those closures exist only when the row holds the primary key,
  so they are not an option on a pivot without one or after a `select()` that left the id out.
- **`@include` is inlined, so `return` in a partial kills the rest of the page.** The compiler
  merges every partial into one compiled file, so a guard clause like
  `if (!$show) return;` at the top of an included view aborts the *parent* view too — the table
  below it, the buttons, everything, silently and with a 200. Wrap the partial body in
  `<?php if ($show) : ?> … <?php endif ?>` instead. Measured: a list screen rendered empty while
  the query behind it returned 15 rows.
- **A model's static method shadows a column of the same name.** Row-level closures are bound
  for every public static method, so `Content::data()`, `::type()` and `::lang()` overwrote the
  `data`, `type` and `lang` keys of every row read *with* closure mode — `$row['data']` came back
  as a Closure and `json_decode` on it silently produced `[]`, i.e. all JSON fields vanished.
  Name helpers so they cannot collide (`field()`, `config()`, `langCode()`), or read with
  `closureMode(false)`.
- **`Str::slug()` keeps Latin only.** An Arabic or Cyrillic title reduces to an empty string, so
  `Str::slug($t) ?: 'fallback'` does catch it. Add `\p{L}` to the character class if you want
  non-Latin slugs. Every run of non-alphanumerics collapses to one divider and the divider is
  trimmed off both ends, so `"naber - selam"` is `naber-selam` and `"  Merhaba!  "` is `merhaba`.
- **`Route` matches the raw `REQUEST_URI`.** Route parameters arrive percent-encoded, so a
  non-ASCII slug has to be `rawurldecode()`d before it is compared with a database value.
- **`json_encode($row)`** writes relation closures as `{}`. Use `closureMode(false)` or
  `array_filter(..., fn($v) => !$v instanceof Closure)`.
- **`route($name, $data)` drops keys that are not URL placeholders.** `Route::find` only
  runs `str_replace('{key}', …)` over the route's url; leftover keys are silently
  discarded and **no query string is appended**. So
  `route('admin.seferler.create', ['tur' => 5])` returns `/admin/seferler/create` and the
  parameter never arrives — measured, ten links in one panel were quietly broken this
  way. Append the query yourself or wrap `route()` in a helper that does.
- **A model subclass cannot declare a static `$cache`.** `DB` already has a non-static
  `$cache` and the model inherits it, so `private static array $cache = []` inside a
  model dies at parse time: *"Cannot redeclare non static DB::$cache as static"*. Name
  per-request caches on models something else.
- **`?>` inside a `#` or `//` comment closes PHP mode.** A comment such as
  `# example: <?php foreach … ?>` ends the script right there; everything after it is
  emitted as HTML and the parse errors point at unrelated lines. Never write a closing
  tag inside a comment, not even as an example.
- **Soft-deleted rows are reachable by unsetting the flag.** The `deleted_at IS NULL`
  condition is added whenever `isset($model->softDelete)`
  (`DB/Drivers/mysql.php::getWhereOrHaving`). `unset($model->softDelete)` on an instance
  makes queries — `update()` included — see deleted rows; that is how a trash screen and
  a restore action are built without touching the framework. There is no `forceDelete`.
- **Closure routes** keep their file live under `php terminal route cache` (parsed per request).
  Use the controller-array form where the parse cost matters.
- **Root and resource routes are written last, deliberately.** `Route::resource('/', …)`
  registers `/{id}`, which matches every one-segment url and lets `show()` claim it. That is
  the intended behaviour, not a bug — so the rule is ordering: every other route is defined
  **above** the root resource. A one-segment static route placed after it (or in
  `route/dynamic/`, which is included last) is out-ranked and served by `show($id)`.
- **`oninsert`/`onupdate` observers return the sets they want written.** A returned array
  replaces `$sets`; an empty or falsy return leaves the original data intact — it is *not*
  lost (`if ($new_sets = $this->trigger(…)) $sets = $new_sets;`). The generated stub declares
  `: array` though, so a body that returns nothing at all is a TypeError. Both measured.
- **`Auth::model()` is lazy.** Do not construct the model inside `Auth::init()` — the model
  constructor opens a DB connection and loads the schema, and every visitor pays for it including
  those who are never asked for an identity. `db` is read via
  `ReflectionClass::getDefaultProperties()` at init without instantiating; `special_columns`
  comes off the lazily built model the first time something authenticates. Keep this arrangement.
- **Writing to `$_SESSION` directly.** `Session` does one read and one write per request.
- **The host in `database/connections.php`.** Write an IP, not a name. Against a dead MySQL,
  `127.0.0.1` costs 2 s, `localhost` 4 s (IPv6 then IPv4), an unreachable IP 21 s.
- **Migrations are idempotent**, but dropping a column is destructive, and `--fresh` rebuilds
  every table.

## Performance notes

- **Boot cost** is 6–8 ms with opcache on (`/` and 404). Roughly 14 ms in a dev environment with
  opcache off.
- `class_exists(..., false)` guards keep `Profiler` and `Defer` from loading on requests that do
  not use them. Do not remove those guards.
- `error_handlers/loader.php` is a thin shell; `handle.php`, `Report.php`, `Highlighter.php` and
  `render/*` load only when an error actually happens.
- The Redis autoload short-circuit (`GlobalCache`, `Auth`): the `Redis::available()` check keeps
  `Facades/Redis.php` from loading at all. When adding new statics, update the allowlist in
  `State.php`.
- `$GLOBALS['framework_config']` is read once during bootstrap; `Config::framework()` inherits it.
- If long-running workers (php-application-server) are a target: `php terminal state check` reports statics
  that leak across requests — give every class that adds a static a `flushRequestState()`.

## Keeping this skill current

These files are hand-written prose, not generated. Nothing regenerates them, so a change to the
framework's public surface that does not reach them leaves the skill quietly wrong — and a wrong
signature is worse than a missing one, because it gets used without checking.

**When a change touches the framework's public surface, update the matching reference in the same
commit.** That means: a new or renamed facade/helper/model method, a changed signature or default,
a new terminal command or flag, a new config key, a new view directive, a new validator rule.

**Do not write framework version numbers into this skill.** It documents the code as it stands
in the working tree — whatever is checked out is current. A version in the text only goes stale
and invites "is this still true for 3.2?", which is never the right question here.

| Changed | Update |
|---|---|
| A method on a facade, helper, or the DB layer | `references/api.md` |
| A terminal command or its flags | `references/api.md` (Terminal section); `tests` commands also in `infrastructure.md` (Tests) |
| The Mongo facade, MongoModel, Traits\Mongo relations | `references/api.md` (MongoDB block) and `references/models.md` (MongoDB models) |
| A DB driver (pgsql/sqlsrv) or a migrate dialect difference | `references/models.md` (migrations) and `references/config.md` (connections) |
| What `build` puts in one file, or a core file every request now loads | `Kernel/Modules/Build.php` `FILES`, `references/infrastructure.md` (Build) |
| What `inspect` prints as `--json` | `references/infrastructure.md` (Inspect) |
| The test harness: TestKit vocabulary, runner, `tests/` conventions | `references/infrastructure.md` (Tests) |
| A config key, or a `connections.php` option | `references/config.md` |
| AutoSSL, cPanel, analyzer, worker runtime | `references/infrastructure.md` |
| Route registration, group/prefix/middleware behaviour, the middleware contract | `references/routing.md` |
| Auth, `special_columns`, session modes, the API middleware | `references/auth.md` |
| A validator rule, or how validation fails and returns | `references/validation.md` |
| Model behaviour, relations, migration column syntax, observers | `references/models.md` |
| Page caching, cache headers, invalidation | `references/caching.md` |
| Log, Schedule, `cron/`, RateLimit, `terminal update`, AutoSSL, cPanel, workers | `references/infrastructure.md` |
| A view directive, or anything about how `resource/views` is laid out | `references/views.md`, and `templates/` if the skeletons change |
| A new subsystem worth knowing exists at all | the inventory table in `SKILL.md` |
| A decision that should not be "fixed" later, or a trap worth warning about | this file |

Application code — a new controller, model, migration, view — changes nothing here. This is about
`zFramework/` only.

Two habits that keep it honest: read the signature off the source when writing it down rather than
from memory, and delete an entry when the thing it describes goes away. A stale entry outlives the
code it documented and there is nothing to catch it.

## Code style

- Application code lives in `App/` and `modules/`; `zFramework/` is the core, touched only to fix
  a framework bug.
- PascalCase class names, filename matches the class, namespace mirrors the directory.
- Comments do not restate the code — they say **why**, not what.
- Commits are per-topic and separate; work happens on `main`.
- Explanations are peer-level: the developer has 14 years of experience and does not want a
  lecturing tone.
