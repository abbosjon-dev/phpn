# Laravel components

phpn builds a set of Laravel's standalone components (the `illuminate/*` packages that work without the framework)
into a native program. This page says which components work, how they were checked, and what does not work yet.
It is a compatibility milestone, not support for the Laravel framework: there is no `laravel/framework`, HTTP kernel,
Eloquent, queue or Artisan.

Every row marked as working is checked by `php tests/packages.php`, which installs the components, builds the program
in `tests/packages/laravel/` with phpn and compares its output with the reference PHP's (PHP 8.6 in CI).

## Support matrix

| Component | Status | What is checked |
|---|---|---|
| `illuminate/collections` | works | `collect()`, `pluck`, `where`, `groupBy`, higher-order messages (`->map->count()`), `sortByDesc`, `keyBy`, `chunk`, `flatten`, `partition`, `zip`, `mapWithKeys`, `pipe`, `times`, `LazyCollection` over a generator |
| `illuminate/support` — `Str`, `Stringable` | works | `slug`, `camel`, `snake`, `studly`, `kebab`, `plural`, `singular`, `limit`, `mask`, `between`, `Str::of()` chains |
| `illuminate/support` — `Arr`, helpers | works | `Arr::get/set/has/dot/only/pluck/flatten/wrap`, `data_get`, `value` |
| `illuminate/support` — `Carbon` | works | `Illuminate\Support\Carbon` (nesbot/carbon 3): `create`, `addMonthNoOverflow`, `startOfWeek`, `diffInDays` |
| `illuminate/container` | works | autowiring through constructor types, `bind`, `singleton`, `call()` with a closure and default values, contextual binding (`when()->needs('$x')->give()`) |
| `illuminate/events` | works | class events, closure listeners typed by event class, wildcard listeners, `hasListeners` |
| `illuminate/validation` | works, with one gap | string and array rules (`required`, `string`, `min`, `max`, `integer`, `in`, `array`, `tags.*`, `confirmed`, `regex`, `nullable`, `numeric`, `between`, `date`, `boolean`, `alpha_num`, `email`, `sometimes`), `Rule::in`, custom messages, `validated()`, `ValidationException`. Not working: messages from closure rules and `ValidationRule` objects (see below) |
| `illuminate/translation` | works | `ArrayLoader`, `Translator` (as used by validation) |
| `illuminate/view` (Blade) | works at run time, with the eval() interpreter; class components (`<x-...>` backed by a class) do not | `@extends`, `@section`/`@yield`, `@include` with data, `@if`/`@elseif`/`@unless`/`@isset`, `@foreach`/`@forelse` with `$loop`, `@switch`, `@php`, `@push`/`@stack`, `@class`, `{{ }}` escaping, `{!! !!}`, `{{-- --}}` |
| `illuminate/database` (Eloquent), `illuminate/http`, `illuminate/routing`, `illuminate/queue`, `laravel/framework` | not attempted | — |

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
- **Build time and size.** These packages are large: a build of the test program takes about 6 minutes on one core
  and the binary is 18–25 MB (x86-64 Linux, `-O2`). The program starts and runs in a few milliseconds (PHP 8.3: 40–70
  ms for the same scripts, most of it loading the code).
- **Optional dependencies.** Classes that extend or implement a class of a package that is not installed (for example
  the queue integration of `illuminate/events` without `illuminate/queue`) are left out of the build; code that uses
  them throws `Error` ("Class ... not found"), as PHP would when it autoloads them.
- **Methods that do not compile.** A package method that uses something phpn does not support becomes a stub that throws
  `Error` when it is called (the build prints how many; `phpn build -v` lists them). In the test program there are 17,
  none of them on the paths above: six classes of optional packages (queue, bus, mail and process integrations and
  testing fakes), `Illuminate\Support\defer()`, Carbon's `loadMixinTrait()` (mixins given as traits) and
  `CarbonPeriod` serialization, `Illuminate\View\Component::extractPublicProperties()` (Blade class components:
  `ReflectionClass::getProperties()` is missing), voku/portable-ascii's `charsArrayWithSingleLanguageValues()` and the
  unused `Normalizer` polyfill.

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

## Known gaps

- **Messages of closure rules and `ValidationRule` objects.** Laravel collects them in the destructor of the
  `PotentiallyTranslatedString` returned by `$fail(...)`. phpn has a tracing garbage collector, not reference
  counting: `__destruct` runs at the next collection or at exit, not when the last reference goes away, so the message
  is not there when the validator reads the errors. Rules given as strings, arrays and `Rule::*` objects are not
  affected.
- **Stack traces** of exceptions thrown inside package code name the right functions, but the file and line of some
  frames are those of a nearby frame.
- **`getClosureScopeClass()`** returns `null`: the container's contextual bindings keyed by the class of a closure
  (`$container->when(Foo::class)` for a closure defined in `Foo`) do not apply to closures.
- **Union type order:** `ReflectionUnionType` lists the types in declaration order (PHP normalizes the order).
- **Not attempted:** Eloquent (`illuminate/database`), HTTP, routing, sessions, queues, Artisan and the framework
  itself. phpn's own [database layer](../server/database.md) and [HTTP server](../server/http-server.md) cover those needs
  in a phpn program.
