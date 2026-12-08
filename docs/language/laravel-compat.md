# Laravel components

phpn builds Laravel's components (the `illuminate/*` packages) into a native program: the standalone ones
(collections, container, validation, Blade ...). This page says what works,
how it was checked, and what does not work yet. It is not support for `laravel/framework` itself (its
`Illuminate\Foundation\Application`, service providers, Artisan, queues and sessions are not built).

Every row marked as working is checked by `php tests/packages.php`, which installs the components, builds the programs
in `tests/packages/laravel/` with phpn and compares their output with the reference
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

- **Version pins.** `symfony/clock` and `symfony/translation` 8.x require PHP 8.4. phpn's package solver resolves
  against the PHP version phpn reports (8.6), so it picks 8.x; pin them to `^7.0` as above, or set
  `config.platform.php`, to keep versions that also run on PHP 8.3 (Composer resolves against the PHP that runs it).
- **`"eval": "interpreter"`** is needed only for Blade views (next section). Without Blade, leave it out: the program
  is about 1.5 MB smaller.
- **Build time and size.** These packages are large: a build of the component test program takes about 6 minutes on
  one core and the binary is 18–25 MB (x86-64 Linux, `-O2`). The program starts and runs in a few milliseconds (PHP: 40–70
  ms for the same scripts, most of it loading the code).
- **Optional dependencies.** Classes that extend or implement a class of a package that is not installed (for example
  the queue integration of `illuminate/events` without `illuminate/queue`) are left out of the build; code that uses
  them throws `Error` ("Class ... not found"), as PHP would when it autoloads them.
- **Methods that do not compile.** A package method that uses something phpn does not support becomes a stub that throws
  `Error` when it is called (the build prints how many; `phpn build -v` lists them). In the component program there are
  several, none of them on the paths the tests take: classes of optional packages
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
- **Also:** `debug_backtrace()` (with the frame objects; the container and `Model::boot` use it),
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
  works in optimized builds (the default `-O2`), but at `-O0` and
  sometimes at `-O1` a copy of the temporary stays in a stack slot and the destructor runs later. Calling
  `->register()` on a pending resource registration avoids depending on it.
- **References inside arrays** (`['options' => &$options]`) compile in package code as copies. Controller middleware
  registered with `$this->middleware('x')->except([...])` relies on such a reference, so its `only` / `except`
  options are lost; use the `HasMiddleware` interface (Laravel 11's way).
- **`get_defined_vars()`** lists a variable that was never assigned on the path taken with the value `null`.
- **`getClosureScopeClass()`** returns `null`: the container's contextual bindings keyed by the class of a closure
  (`$container->when(Foo::class)` for a closure defined in `Foo`) do not apply to closures.
- **Union type order:** `ReflectionUnionType` lists the types in declaration order (PHP normalizes the order).
- **PHP versions:** the tests run on PHP 8.6. The lock file was resolved with `config.platform.php` 8.3, so the same
  package versions install on PHP 8.3 and later; `symfony/*` 8.x would need PHP 8.4.
- **Not attempted:** `laravel/framework` (service providers, `Illuminate\Foundation`), sessions, queues, Artisan,
  routing, Eloquent. phpn's own [database layer](../server/database.md) and
  [HTTP server](../server/http-server.md) cover those needs in a phpn program.
