# Laravel components

phpn builds Laravel's components (the `illuminate/*` packages) into a native program: the standalone ones
(collections, container, validation, Blade ...) and, since phase 2, enough of the rest to run a small Laravel
application with routing, an HTTP kernel, controllers, Blade views and Eloquent on SQLite. This page says what works,
how it was checked, and what does not work yet. It is not support for `laravel/framework` itself (its
`Illuminate\Foundation\Application`, service providers, Artisan, queues and sessions are not built).

Every row marked as working is checked by `php tests/packages.php`, which installs the components, builds the programs
in `tests/packages/laravel/` and `tests/packages/laravel-app/` with phpn and compares their output with the reference
PHP's (PHP 8.6 in CI).

## Support matrix

| Component | Status | What is checked |
|---|---|---|
| `illuminate/collections` | works | `collect()`, `pluck`, `where`, `groupBy`, higher-order messages (`->map->count()`), `sortByDesc`, `keyBy`, `chunk`, `flatten`, `partition`, `zip`, `mapWithKeys`, `pipe`, `times`, `LazyCollection` over a generator |
| `illuminate/support` — `Str`, `Stringable` | works | `slug`, `camel`, `snake`, `studly`, `kebab`, `plural`, `singular`, `limit`, `mask`, `between`, `Str::of()` chains |
| `illuminate/support` — `Arr`, helpers | works | `Arr::get/set/has/dot/only/pluck/flatten/wrap`, `data_get`, `value` |
| `illuminate/support` — `Carbon` | works | `Illuminate\Support\Carbon` (nesbot/carbon 3): `create`, `addMonthNoOverflow`, `startOfWeek`, `diffInDays` |
| `illuminate/container` | works | autowiring through constructor types, `bind`, `singleton`, `call()` with a closure and default values, contextual binding (`when()->needs('$x')->give()`) |
| `illuminate/events` | works | class events, closure listeners typed by event class, wildcard listeners, `hasListeners` |
| `illuminate/validation` | works | string and array rules (`required`, `string`, `min`, `max`, `integer`, `in`, `array`, `tags.*`, `confirmed`, `regex`, `nullable`, `numeric`, `between`, `date`, `boolean`, `alpha_num`, `email`, `sometimes`, `distinct`), closure rules, `ValidationRule` objects, `Rule::in`, `Rule::requiredIf`, custom messages, `validated()`, `ValidationException` (the messages of closure rules and rule objects need an optimized build, see [Known gaps](#known-gaps)) |
| `illuminate/translation` | works | `ArrayLoader`, `Translator` (as used by validation) |
| `illuminate/view` (Blade) | works at run time, with the eval() interpreter | `@extends`, `@section`/`@yield`, `@include` with data, `@if`/`@elseif`/`@unless`/`@isset`, `@foreach`/`@forelse` with `$loop`, `@switch`, `@php`, `@push`/`@stack`, `@class`, `{{ }}` escaping, `{!! !!}`, `{{-- --}}`; class components (`<x-alert>` backed by `App\View\Components\Alert`, public methods as `{{ $icon() }}`), inline components, anonymous components with `@props`, `@aware`, default and named slots, the attribute bag (`merge`, `class`), `Blade::directive()` |
| `illuminate/routing`, `illuminate/http`, `illuminate/pipeline` | works | the application below: route groups, names, constraints, optional parameters, redirects, resource routes, middleware (global, aliases with parameters, groups, controller middleware through `HasMiddleware`), implicit and explicit route model binding, JSON / view / redirect / 204 responses, 404 and 405 |
| `illuminate/database` (Eloquent, query and schema builder) | works on SQLite | the application below: `Capsule` with an in-memory SQLite database, schema builder migrations, models, casts, accessors, scopes, `hasMany` / `belongsTo`, eager loading, `withCount` / `withSum`, query builder |
| `laravel/framework`, `illuminate/queue`, sessions, Artisan | not attempted | — |

## How to build a project with these components

```json
{
    "require": {
        "illuminate/collections": "^11.0",
        "illuminate/support": "^11.0",
        "illuminate/container": "^11.0",
        "illuminate/events": "^11.0",
        "illuminate/validation": "^11.0",
        "illuminate/view": "^11.0",
        "symfony/clock": "^7.0",
        "symfony/translation": "^7.0"
    },
    "eval": "interpreter"
}
```

- **Version pins.** `symfony/clock` and `symfony/translation` 8.x require PHP 8.4, and phpn's package solver resolves
  against the PHP that runs it; on PHP 8.3 pin them to `^7.0` as above (Composer does the same with
  `config.platform.php`).
- **`"eval": "interpreter"`** is needed only for Blade views (next section). Without Blade, leave it out: the program
  is about 1.5 MB smaller.
- **Build time and size.** These packages are large: a build of the component test program takes about 6 minutes on
  one core and the binary is 18–25 MB (x86-64 Linux, `-O2`); the application below takes about 14 minutes and is 43 MB. The program starts and runs in a few milliseconds (PHP 8.3: 40–70
  ms for the same scripts, most of it loading the code).
- **Optional dependencies.** Classes that extend or implement a class of a package that is not installed (for example
  the queue integration of `illuminate/events` without `illuminate/queue`) are left out of the build; code that uses
  them throws `Error` ("Class ... not found"), as PHP would when it autoloads them.
- **Methods that do not compile.** A package method that uses something phpn does not support becomes a stub that throws
  `Error` when it is called (the build prints how many; `phpn build -v` lists them). In the application there are
  31, none of them on the paths the tests take: classes of optional packages
  (queue, bus, mail and process integrations, testing fakes), `Illuminate\Support\defer()`, Carbon's
  `loadMixinTrait()` and `CarbonPeriod` serialization, methods that return by reference or take references in
  ways phpn does not compile, voku/portable-ascii's `charsArrayWithSingleLanguageValues()` and the unused `Normalizer`
  polyfill.
- **The project's own classes** (the PSR-4 directories of `phpn.json`'s `autoload`, here `App\` in `app/`) are all
  compiled, also those that are only named in strings at run time (Blade finds `App\View\Components\Alert` from
  `<x-alert>`).

## Blade

Blade compiles a view to PHP the first time it is rendered, writes the result to its cache directory and includes
that file. phpn cannot compile that file ahead of time, so Blade works through the
[eval() interpreter](eval-include.md#the-eval-interpreter): with `"eval": "interpreter"` in `phpn.json`, an include of
a file that was not compiled into the program reads the file and interprets it in the including scope. Blade's own
code (the compiler, the view factory, the engines) is compiled; only the compiled templates are interpreted, and they
mostly call compiled code (`e()`, the view factory, the program's functions).

```php
$files = new Filesystem();
$blade = new BladeCompiler($files, sys_get_temp_dir() . '/views-cache');
$resolver = new EngineResolver();
$resolver->register('blade', fn () => new CompilerEngine($blade, $files));
$views = new Factory($resolver, new FileViewFinder($files, [__DIR__ . '/views']), new Dispatcher(new Container()));
echo $views->make('home', ['title' => 'Team', 'users' => $users])->render();
```

The views and the cache directory must exist at run time (they are not embedded in the binary). Compiling views at
build time (so that no interpreter is needed) is not implemented.

## A Laravel application

`tests/packages/laravel-app/` is a small but complete Laravel 11 application built from the components (no
`laravel/framework`): a container that implements the parts of the framework's `Application` that the components ask
for, a minimal HTTP kernel (global middleware through `Illuminate\Routing\Pipeline`, then the router), and the usual
directories (`app/`, `routes/`, `resources/views/`, `database/`). `php tests/packages.php` installs it from its
`phpn.lock`, builds it, sends it 27 requests in-process (`$kernel->handle(Request::create(...))`) and compares every
status line, header and body with PHP's.

Built by hand: `phpn install && phpn build main.php -o blog` (not `-o app`, which is the application's `app/`
directory), then `./blog`, `./blog serve 8080` or `./blog bench`.

What it uses, all compared with PHP:

- **Routing:** `Route` facade, groups with `prefix` / `name` / `middleware`, `whereNumber`, optional parameters,
  `Route::redirect`, `apiResource(...)->only(...)`, controller middleware (`$this->middleware('token:secret')->except(...)`),
  middleware aliases with parameters and groups, 404 / 405 handling, an exception handler that renders
  `ValidationException`, `ModelNotFoundException` and `HttpException`.
- **Exceptions and stack traces:** the 500 response of `/boom` shows the class, the file and line where it was thrown
  inside `illuminate/collections` and the first frames of `getTrace()` (functions, classes, vendor files and lines),
  the same as PHP's.
- **Route model binding:** implicit (`User $user`, resolved by `SubstituteBindings`) and explicit
  (`Route::bind('admin', fn ($v) => ...)`).
- **Responses:** arrays and collections as JSON, `JsonResponse` with a status, `Response` 204, redirects, views.
- **Blade:** layouts (`@extends` / `@section` / `@yield`), `@include`, `@foreach` with `$loop`, a class component
  (`<x-alert type="..." :dismissible="true">` backed by `App\View\Components\Alert`, with public methods used as
  `{{ $icon() }}` / `$isLoud('warning')`), an inline class component registered with `Blade::component()`, anonymous
  components (`resources/views/components/card.blade.php`) with `@props`, a nested anonymous component with `@aware`,
  default and named slots (`<x-slot:subtitle>`, `<x-slot name="footer">`), the attribute bag (`$attributes->merge()`, `->class()`), a custom
  directive (`Blade::directive('money', ...)`).
- **Validation:** string and array rules, a closure rule, a `ValidationRule` object (`App\Rules\Uppercase`), `Rule::in`,
  `Rule::requiredIf`, `distinct` on `tags.*`, custom messages, the 422 JSON error bag.
- **Eloquent on SQLite** (`:memory:` through phpn's PDO): schema builder migrations (`Schema::create` with foreign keys,
  defaults, JSON and timestamp columns), models with `$fillable`, `casts()` (`integer`, `boolean`, `datetime`,
  `collection`, `array`), an `Attribute` accessor, a `get...Attribute` accessor, `$appends`, a local scope,
  `hasMany` / `belongsTo`, eager loading (`with('user:id,name')`, `withCount`), `create` through a relation,
  `increment`, `fresh`, `firstOrFail`, the query builder (`when`, `orderByDesc`, `limit`, aggregates).

### Size and speed

Measured on x86-64 Linux (a shared 4-core machine with other builds running, so the numbers are approximate),
`phpn build` with the default `-O2`, against PHP 8.3 running the same code:

| | phpn binary | PHP 8.3 |
|---|---|---|
| build | 14 min of CPU (one core; 16–28 min wall time here) | — |
| binary | 43 MB (38.5 MB stripped), plus `resources/views` at run time | — |
| boot (autoload, container, SQLite migrations and seed, routes) | 16–33 ms | 44 ms (no opcache), 97 ms (opcache, cold) |
| test run: boot + 27 requests | 80–115 ms | 150–230 ms |

Requests handled in-process after boot (`./blog bench 300` / `php main.php bench 300`, ms per request):

| route | phpn | PHP 8.3 |
|---|---|---|
| `GET /` (layout, 8 components, eager-loaded query) | 2.7 | 2.7 |
| `GET /posts/1` (view, relations) | 1.9 | 1.7 |
| `GET /api/users/1` (model binding, JSON with relations) | 1.0 | 0.8 |
| `GET /api/posts` (query builder, `withCount`, casts) | 1.3 | 1.0 |
| `GET /hello/x` (closure route) | 0.09 | 0.14 |

Over HTTP (`ab -n 300 -c 1`, requests per second), `./blog serve` against the same single-process server run by PHP
(`php main.php serve`, opcache on) and against `php -S` with a front controller that boots the application on every
request, as `artisan serve` and PHP-FPM do (opcache on):

| route | `./blog serve` | `php main.php serve` | `php -S` (boot per request) |
|---|---|---|---|
| `GET /` | 286 | 329 | 43 |
| `GET /api/users/1` | 768 | 889 | 52 |
| `GET /hello/x` | 4973 | 4089 | 50 |

Once booted, the binary serves requests about as fast as PHP running the same long-lived process: compiled code is
faster on plain PHP paths (the closure route), while Eloquent and Blade are dominated by work phpn does no faster
(the compiled templates run in the eval() interpreter; dynamic method lookups and arrays). The binary boots 3–6x
faster than PHP loads the framework, which is what a boot-per-request deployment pays on every request.

![The home page of the application, served by the phpn binary](../screenshots/laravel-app.png)

## What was added to phpn for this

- **Reflection** used by the container: constant default values of parameters (`getDefaultValue()`,
  `isDefaultValueAvailable()`), `ReflectionParameter::getDeclaringClass()`, `ReflectionClass::isInstantiable()` /
  `isAbstract()` / `isFinal()`, `ReflectionUnionType`, `ReflectionAttribute` (attributes themselves are not kept, so
  `getAttributes()` is always empty), `ReflectionFunction::isAnonymous()`.
- **Standard library:** `filter_var()` / `filter_var_array()` (validation's `integer`, `email`, `boolean` rules),
  `token_get_all()` / `token_name()` (Blade's compiler), `mb_split()`, `compact()` in compiled code,
  `spl_object_hash()` / `spl_object_id()` of closures, `mb_detect_encoding(..., 'auto')`, `ucwords()` with delimiters,
  the `PDO::CASE_*` / `PDO::NULL_*` constants.
- **Compiler:** anonymous classes declared inside methods and trait methods; by-reference parameters re-pointed with
  `$x = &$x[$k]` (as in `Arr::set()`); a package's polyfill of a class phpn provides itself (Symfony's `Normalizer`
  stub) is skipped; package classes whose parent, interface or trait is missing are left out; phpn's own app helpers
  (`collect()`, `config()`, `view()` ...) are linked only when the program's own code uses them, so Laravel's helpers of
  the same name are the ones that run.
- **Phase 2 (the application):** `debug_backtrace()` (with the frame objects; the container and `Model::boot` use it),
  `get_defined_vars()` in compiled code, `class_uses()` / `ReflectionClass::getTraitNames()`,
  `ReflectionClass::getProperties()` / `getMethods()` with filters, `ReflectionFunction::getClosureUsedVariables()`,
  `forward_static_call()`, `PDO::connect()`; named arguments spread from string keys (`new static(...$data)`,
  `$obj->m(...$args)`, `call_user_func_array()` with string keys); a protected method called through a facade falls
  back to `__call` / `__callStatic` as in PHP; `$obj['a']['b'] = $v` on an `ArrayAccess` object; `new static::$prop(...)`;
  destructors of discarded temporaries (below); exception and trace locations with up to 16383 source files (they
  were wrong past 255 files) and after an `include`; a dynamic `include` looks the path up in a table normalized
  once (it renormalized every compiled path on each include, 70% of a page render); class and method lookups by
  name go through a small cache (they scanned the class table, about 2000 classes here).

## Known gaps

- **Destructors of discarded temporaries.** phpn has a tracing garbage collector, not reference counting. Laravel
  relies on `__destruct` running as soon as a temporary is dropped in two places: the message of a closure rule or
  `ValidationRule` object (the `PotentiallyTranslatedString` returned by `$fail(...)`) and resource routes
  (`Route::apiResource(...)->only(...);` registers its routes in the destructor of `PendingResourceRegistration`).
  phpn now checks, at the end of an expression statement whose value is an object of a class with a destructor,
  whether anything still references it, and destroys it if not. The check scans the C stack conservatively, so it
  works in optimized builds (the default `-O2`; the application's output matches PHP's), but at `-O0` and
  sometimes at `-O1` a copy of the temporary stays in a stack slot and the destructor runs later. Calling
  `->register()` on a pending resource registration avoids depending on it.
- **References inside arrays** (`['options' => &$options]`) compile in package code as copies. Controller middleware
  registered with `$this->middleware('x')->except([...])` relies on such a reference, so its `only` / `except`
  options are lost; use the `HasMiddleware` interface (Laravel 11's way, as the application does).
- **`get_defined_vars()`** lists a variable that was never assigned on the path taken with the value `null`.
- **Speed:** after boot the application is about as fast as PHP running the same long-lived process (tables above),
  not faster: Blade templates run in the eval() interpreter, and Eloquent's dynamic calls (`__call`, `method_exists`,
  string-keyed arrays) go through phpn's run-time lookups.
- **`getClosureScopeClass()`** returns `null`: the container's contextual bindings keyed by the class of a closure
  (`$container->when(Foo::class)` for a closure defined in `Foo`) do not apply to closures.
- **Union type order:** `ReflectionUnionType` lists the types in declaration order (PHP normalizes the order).
- **PHP versions:** the tests run on PHP 8.3. The lock file was resolved with `config.platform.php` 8.3, so the same
  package versions install on newer PHP (8.4 and later); `symfony/*` 8.x would need PHP 8.4.
- **Not attempted:** `laravel/framework` (service providers, `Illuminate\Foundation`), sessions, queues, Artisan,
  databases other than SQLite through Eloquent. phpn's own [database layer](../server/database.md) and
  [HTTP server](../server/http-server.md) cover those needs in a phpn program.
