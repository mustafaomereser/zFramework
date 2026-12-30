# zFramework Views

Engine: `zFramework\Core\View` (a static class, **not** a facade — there is no
`Core/Facades/View.php`). It is a regex/string-replace compiler, not Blade. Anything
Blade does that is not listed here does not exist.

Copyable skeletons live in `templates/views/` next to this file. Read and copy them
instead of writing a layout or a page from memory.

## The directory contract

```
resource/views/
  <app>/                          one directory per interface layer: app, admin, panel
    main.php                      that layer's ONLY layout
    pages/<resource>/index.php    list
    pages/<resource>/edit-or-create.php
    pages/<resource>/show.php
    layouts/<name>/content.php    fragment, does not @extends
    modals/<name>.php
  errors/<app>/main.php
  errors/<app>/404.php
  layouts/pagination/default.php  overridable via framework.pagination.default-view
```

Real files following it: `resource/views/app/main.php`,
`modules/Blog/views/admin/pages/index.php`,
`modules/Blog/views/admin/pages/categories/{index,edit-or-create}.php`.

Rules, in order of how often they get broken:

1. **A page group is a directory with `index.php` in it.** `pages/welcome.php` is wrong,
   `pages/welcome/index.php` is right. This holds even when the group has exactly one page
   today — the second page arrives later and must not force a move.
2. **The directory under `pages/` matches the `Route::resource` URL.**
   `Route::resource('/posts', ...)` → `pages/posts/{index,edit-or-create,show}.php`.
3. **Create and edit share one file**, `edit-or-create.php`. The model variable is absent on
   create, so read it as `$post['title'] ?? ''`. Do not write `create.php` + `edit.php`.
4. **One layout per layer.** `app/main.php` is the app layer's layout; a second layer gets
   `admin/main.php`, not a variant of the first.
5. Fragments that do not `@extends` go under `layouts/` or `modals/`, never under `pages/`.

### Opening a second interface layer

An `admin` (or `panel`) layer is three things that ship together — none of them is optional:

```
resource/views/admin/main.php                  the layer's layout
resource/views/errors/admin/{main.php,404.php} the layer's error pages
Route::pre('/admin')->middleware([...])        the authorisation guard
```

The error view set is chosen by `Http::$error_view` (default `errors.app`).
`App/Middlewares/ViewDirectives.php` switches it to `errors.admin` when the request is in the
admin layer — copy that pattern for any new layer, otherwise a 404 inside `/admin` renders
the public layout.

The guard is a middleware group, not per-route:

```php
Route::pre('/admin')
    ->middleware([App\Middlewares\Auth::class], fn($declines) => abort(403))
    ->group(function () {
        Route::resource('/posts', App\Controllers\Admin\PostController::class);
    });
```

`Route::pre()` prefixes the **name** as well, so those routes are `admin.posts.index` and so on.

## Where a template's data comes from

**Templates render. They do not fetch and they do not calculate.**

No `new Post`, no `->where(...)->get()`, no aggregation, no sorting, no business rules inside
a view file. The controller queries and hands finished data to `view()`; the template loops
over it and prints it. Formatting is fine — `Date::format()`, `e()`, `number_format()`,
a ternary picking a CSS class. Deciding *what* the data is, is not.

The reason is not purity. A template that queries cannot be rendered from a second controller
without repeating the query, it cannot be tested or cached independently, and the query hides
in the one place nobody greps for one. Model calls scattered across views are also how a page
ends up issuing forty queries nobody can account for.

A genuinely niche exception exists and should be rare enough to justify in a comment.

### The layout is not an exception — bind it

`main.php` renders on every request, so it is the most tempting place to fetch. Do not.
Register the data in `App/Providers/ViewProvider.php`:

```php
use zFramework\Core\Facades\Lang;
use zFramework\Core\View;

class ViewProvider
{
    public function __construct()
    {
        View::bind('app.main', fn() => [
            'lang_list' => Lang::list(),
        ]);
    }
}
```

```php
{{-- resource/views/app/main.php --}}
@foreach($lang_list as $lang) … @endforeach   {{-- just consumes it --}}
```

Verified behaviour, both of which are what make this work:

- **A bind on the layout fires even when the request rendered a page that `@extends` it.**
  `parseExtends` compiles the parent through `compile()`, which applies the parent's binds and
  merges them back into the child's data. You do not bind per page.
- **Binds re-run on a cache hit.** The manifest records every view name in the chain and
  `View::view()` applies whatever binds those names have *now* before including the compiled
  file, so bound data is never stale and a `View::bind()` added later reaches an already-cached
  page without `cache clear views`.

Providers are auto-loaded — everything in `App/Providers/*.php` is instantiated at boot, so
the constructor is where registration goes. Bind the layout by the name pages extend
(`app.main`), not by the page name.

### One scope for the whole page — name variables accordingly

A page and its layout compile into **one file**, and `extract($data)` runs once over it. There
is no per-view scope: the layout, every section, and every partial spliced in with `@include`
all read and write the same variables. Order is textual — the layout's top, then each section
where its `@yield` was, then the rest of the layout.

Measured, all in one render:

```php
{{-- probe/main.php --}}
<?php $item = 'FROM-LAYOUT'; ?>
@yield('body')
after yield: <?= $fromSection ?>   {{-- FROM-SECTION --}}
             <?= $item ?>          {{-- SECTION-OVERWROTE  --}}
```

```php
{{-- the page --}}
@extends('probe.main')
@section('body')
    <?php $fromSection = 'FROM-SECTION'; ?>
    <?= $item ?>      {{-- FROM-LAYOUT — the layout's assignment is visible here --}}
    <?php $item = 'SECTION-OVERWROTE'; ?>
@endsection
```

Both directions leak. A variable set in the layout reaches the section; a variable set in a
section reaches the rest of the layout after the yield point, and reaches **later sections**
too.

The consequence that costs the most time:

> **The controller passed `['item' => 'CONTROLLER-ITEM']`, and the section still printed
> `FROM-LAYOUT`.** The layout's `<?php $item = … ?>` runs after `extract()`, so it silently
> overwrote the controller's data.

So:

- **Name view data specifically.** `$item`, `$data`, `$list`, `$user`, `$row`, `$count` are
  collisions waiting to happen. `$post`, `$postComments`, `$activeUser` are not.
- **Prefix anything the layout owns** — `$layoutMenu`, `$navUser` — since it is in scope for
  every page in that layer.
- This is another reason the layout should not compute (see above): a `View::bind` merges as
  `bind() + $data`, so **a bound key wins over the same key from the controller**. Keeping
  layout data bound and specifically named makes the precedence irrelevant, because nothing
  collides.
- `@include` splices text into the same scope, so a partial can quietly clobber a caller's
  variable. Prefer `<?= view('app.layouts.card', ['card' => $post]) ?>` when a partial needs
  its own data — that is a separate `extract()`.

## Directives

### Required — always use these

`@extends('app.main')`, `@section('body') … @endsection`, `@yield('body')`, `@include('a.b')`

A page without `@extends` + `@section` is wrong even if it renders. The layout is how the
layer stays one layer.

### Does not exist — writing these prints them literally into the HTML

`@for` · `@while` · `@switch` · `@auth` · `@guest` · `@csrf` · `@method` ·
`@push` · `@stack` · `@component` · `@each` · `@endphp` inside a nested `@php` ·
`@section` nested in another `@section`

Counting loop → `<?php for ($i = 0; $i < $n; $i++): ?>`. CSRF field → `<?= csrf() ?>`.
Method spoof → `<?= inputMethod('PATCH') ?>`.

### Exists, but plain PHP is the default

| Instead of | Write |
|---|---|
| `@foreach($x as $y) … @endforeach` | `<?php foreach ($x as $y): ?> … <?php endforeach ?>` |
| `@if(…) … @endif` | `<?php if (…): ?> … <?php endif ?>` |
| `{{ $x }}` | `<?= e($x) ?>` — what it compiles to |
| `{!! $x !!}` | `<?= $x ?>` — what it compiles to |

**The two echo forms are not interchangeable.** `{{ }}` escapes, `{!! !!}` does not, so
anything that emits markup must use the raw form or it renders as visible text:

```php
{!! csrf() !!}                  {{-- an <input> tag --}}
{!! inputMethod('PATCH') !!}
{!! $posts['links']() !!}       {{-- rendered pagination --}}
{{ $post['title'] }}            {{-- plain value: escaped, correct --}}
```

Plain PHP stays the default here for style, not safety — `<?= e($x) ?>` and `<?= csrf() ?>`
say exactly what they do without a regex in between, and the surrounding code is written that
way. `@include`, `@section` and `@yield` accept single quotes only; `{{ }}` takes any
expression, double quotes included.

**If the user asks for `{{ }}` or `@foreach`, use them.** This is a default, not a ban. The
ban is only on directives the engine does not implement.

The rest of what exists, for reading other people's templates: `@elseif`, `@else`,
`@empty($x) … @endempty`, `@isset($x) … @endisset`, `@forelse … @empty … @endforelse`,
`@php … @endphp`, `@json($x)`, `@dump($x)`, `@dd($x)`. `@@name` prints a literal `@name`.

A directive is only recognised as a whole word: `support@elsewhere.com` and `admin@endif.io`
are text, `@pagesdev` is not the `pages` directive. Only a name that is preceded and followed
by a non-word character compiles.

### Engine behaviour worth knowing

- **In a template that `@extends`, anything outside a `@section` comes out after the layout.**
  Sections are lifted into an array, the `@extends` token becomes the compiled parent, and
  whatever else the child holds is emitted after it - so a setup block above `@section('body')`:

  ```php
  @extends('app.main')
  <?php $editing = isset($post['id']); ?>   {{-- runs after the layout has rendered --}}
  @section('body') … <?= $editing ?> …      {{-- Undefined variable $editing --}}
  ```

  runs too late, and stray markup lands after `</html>`. Put per-page setup **inside** the section. A layout may have a `<?php ?>`
  block at the top (`app/main.php` does) because a layout is the parent, not the child; a
  standalone partial rendered with `view()` may too, because it extends nothing.
- **`@yield` is resolved at compile time, not at runtime** (`View::parseYields()`). Sections are
  collected before the parent is compiled, which is why the order works — but it also means a
  section cannot be produced by runtime code.
- **Section names must match the layout's `@yield` names.** `app/main.php` yields `header`,
  `body` and `footer`; a `@section('content')` is silently dropped and the page renders empty.
- **`@extends($variable)` works and disables the view cache** for that template
  (`View::parseExtends()` sets `$hasDynamicExtends`; `render()` skips the cache on it). Every
  request recompiles. Avoid unless the layout genuinely varies.
- The `@extends` regex is `[^)]+`, so a parenthesised expression breaks it:
  `@extends(layoutFor($x))` does not work.
- Inline section syntax: `@section('title', 'Value')` — single quotes, any whitespace
  around the comma.
- `@include` accepts **single quotes only**; `{{ }}` takes any expression.
- Comments come in two spellings, `{{-- comment --}}` and `{{/* comment */}}`, and behave
  identically. Both are stripped before anything else parses, so a comment may contain a
  `{{ }}` echo, an `@include`, or a half-written tag without any of it taking effect.
  Neither reaches the compiled file, so unlike an HTML comment they cost nothing at runtime
  and do not appear in the page source. Multi-line is fine.
- `@include` splices the file's text in and compiles it with the parent, max depth 32
  (`View::parseIncludes()`, `MAX_INCLUDE_DEPTH`). Nothing in this repo uses it; partials are called at runtime with
  `<?= view('app.layouts.auth.content') ?>`, which is also fine and keeps the partial's own
  scope.
- Custom directives are registered in `App/Middlewares/ViewDirectives.php` (a middleware, not
  the provider) via `View::directive('page', fn($page) => …)`; `@page`/`@endpage` live there.
  Opening and closing tags are two separate registrations. The match is prefix-based, so a
  new directive named `pag` would also swallow `@page`.
- `<style>` blocks are masked before parsing so CSS `@media`/`@keyframes` survive
  (`View::maskCssAtRules()`).
- Compiled output goes to `zFramework/storage/views/*.compiled.php` with an mtime manifest (`*.manifest.php`;
  `view.auto-check => false` stops comparing the mtimes).
  Clear it with **`php terminal cache clear views`**. The command takes a fixed option list
  (`views|sessions|pages|ratelimit|logs`); a directory that does not exist yet clears 0.
- Caching and minify are both on by default (`framework.view`); turn caching off
  while writing templates. Minify keeps the line breaks inside `<script>` (it folds blanks),
  so javascript that relies on automatic semicolon insertion survives production.
- `abort()` / `redirect()` inside a template discard what the template had printed so far;
  the response is the signal's alone.

## Errors point at the template

A compiled template is one file - layout, page and partials folded together - and PHP reports
an error inside it as `View.php(N) : eval()'d code` or as the `*.compiled.php` cache file.
compile() leaves a marker wherever one file's text gives way to another's:

```php
<?php /*#zf:resource/views/app/main.php:1*/ ?>
```

A PHP comment, so it prints nothing and survives minify. `View::sourceOf($compiled, $line)`
walks back to the nearest marker and counts on from it, and the error page uses it to name
`resource/views/app/partials/nav.php:3` rather than line 66 of a cache file - through
`@extends`, `@include`, a partial inside a partial, and a `@section` yielded into a layout.

**A debug compile does not minify.** Folded lines cannot be mapped, so with `debug` on the
compiled text keeps the template's line breaks (`view.minify` is honoured only when debug is
off). A cache compiled in debug therefore serves unminified until it is rebuilt - clear it on
deploy as always. `{{-- --}}` comments spanning lines leave their line breaks behind for the
same reason.

`View::$evaluating` holds the text of every template currently inside `eval()`, innermost
last; the error page pairs it with the eval frames. Request state, cleared per request.

## `view()` resolution

```php
view(string $name, array $data = [])   // = View::view(), zFramework/modules/Functions.php:148
```

Dot notation, plain `.php` extension (no `.blade.php`, no suffix configured). Three candidates
are tried in order (`View::resolveViewPath()`):

1. `resource/views/<path>.php`
2. `modules/<path>.php`
3. `<path>.php` relative to the project root

So `view('app.pages.posts.index')` → `resource/views/app/pages/posts/index.php`, and
`view('Blog.views.admin.pages.index')` → `modules/Blog/views/admin/pages/index.php`. The module
segment is the directory name, capitalised: `blog.views…` resolves on Windows and on nothing else.

`view()` returns the rendered markup as a string — that is how mail bodies are built.

**Outside a request too.** A terminal command, a `schedule/` task, a queue job or a `cron/`
script never boots, so the first `view()` there calls `Run::bootViews()` itself: view settings
from `config/framework.php` + every `App/Providers` class (once per process, `initProviders()`
is idempotent). `Lang` falls back to `app.lang` when no middleware chose a locale, so `_l()`
works in a scheduled mail. Not covered: directives registered from a *middleware*
(`App/Middlewares/ViewDirectives`) — a directive a mail template uses belongs in a provider.

Data is `extract()`ed into the template. To inject data into a layout on every render without
threading it through every controller:

```php
View::bind('app.main', fn() => ['user' => Auth::user()]);   // App/Providers/ViewProvider.php
```

Binds re-run on every request even when the compiled cache hits (`View::applyBinds()`, called
from the cache-hit branch of `render()` too).

## Pagination

`paginate()` returns `['items' => [...], 'links' => callable, ...]`. In the template:

```php
<?= $posts['links']() ?>                        <!-- framework.php: pagination.default-view -->
<?= $posts['links']('app.layouts.pagination') ?> <!-- per-call override -->
```

The shipped view gets a short `$pages` past 15 pages: `1 ... 48 49 [50] 51 52 ... 414`, a gap being
`['type' => 'dot']` with no `url`. Any other view gets every page, so on a large table cut the list
there. Load-on-scroll needs no total: use `limit($start, $count)->get()`, not `paginate()` - it saves the COUNT.
