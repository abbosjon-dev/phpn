# PHP support

phpn keeps PHP 8 semantics and targets the **PHP 8.6** language level: every `.php` file in the test suite is run
with real PHP and with phpn, and the outputs are compared byte for byte (the tests of syntax newer than the PHP that
runs the suite compare with an `.expected` file made by PHP 8.6).

Built programs report themselves as PHP 8.6: `PHP_VERSION` and `phpversion()` are `"8.6.0"`, `PHP_MAJOR_VERSION` /
`PHP_MINOR_VERSION` / `PHP_RELEASE_VERSION` are 8 / 6 / 0 and `PHP_VERSION_ID` is `80600`, so version checks in
libraries (`PHP_VERSION_ID >= 80400`, `version_compare(PHP_VERSION, '8.4', '>=')`) take the newest branch. The string
has no suffix (`PHP_EXTRA_VERSION` is empty), because `version_compare()` orders `"8.6.0-phpn"` before `"8.6.0"`.
`phpn --version` prints the same version after the phpn release: `phpn 0.1.0 (PHP 8.6.0)`.

## PHP versions

| Version | Language features | In phpn |
|---|---|---|
| 8.0 – 8.3 | named arguments, `match`, nullsafe `?->`, constructor promotion, union types, enums, `readonly`, first-class callables `f(...)`, `new` in initializers, typed class constants, ... | yes |
| 8.4 | property hooks (`get`/`set`, short forms, virtual properties, `abstract` and interface properties, `parent::$x::get()`) | yes |
| 8.4 | asymmetric visibility `public private(set)`, `protected(set)`; `public readonly` is `protected(set)` | yes |
| 8.4 | `new Foo()->bar()` without parentheses, `#[\Deprecated]`, `array_find()` & co. | yes |
| 8.4 | lazy objects (`ReflectionClass::newLazyGhost()` / `newLazyProxy()`) | no |
| 8.5 | pipe operator `\|>` | yes |
| 8.5 | `clone($obj, ['prop' => $v])` (clone with), `clone(...)` | yes |
| 8.5 | `#[\NoDiscard]` and the `(void)` cast | yes (warning for calls whose target is known at compile time) |
| 8.5 | static closures and first-class callables in constant expressions, `final` promoted properties, static asymmetric visibility, attributes on constants, `__PROPERTY__`, `array_first()` / `array_last()` | yes |
| 8.6 | partial function application `f(1, ?, 3)`, `f(?, ...)`, named placeholders | yes |
| 8.6 | readonly property defaults, `__debugInfo()` on enums, `#[\Override]` on constants, `CONST->prop = $v` | yes |
| 8.6 | `clamp()`, `enum SortDirection` | yes |

`token_get_all()` returns PHP 8.6's tokens and ids (`T_PIPE`, `T_VOID_CAST`, `T_PUBLIC_SET`, ...).

## Syntax

| Area | Supported |
|---|---|
| Operators | all: `**`, `<=>`, `??`, `??=`, `?:`, bitwise, `and/or/xor`, casts, `@` |
| Control flow | `if/elseif/else`, `while`, `do-while`, `for`, `foreach` (key, `[$a, $b]`, `&$v`), `switch`, `match`, `break N`/`continue N`, alternative syntax (`endif`...) |
| Functions | default values, `&$ref`, `...$variadic`, named arguments, `static`, `global`, recursion |
| Closures | `function() use ($x)`, `fn($x) => ...`, first-class callable `f(...)`, partial application `f(1, ?)`, `[$obj, 'method']`, pipe `$x \|> f(...)` |
| Arrays | literals, `[...$a]`, destructuring, `list()`, references `$a = &$b` |
| Strings | interpolation `"{$a['k']}"`, heredoc/nowdoc, `\n \x41 \u{1F600}`, offset writes `$s[3] = 'x'` |
| Classes | `abstract`, `final`, `interface`, `readonly`, typed properties, constructor promotion, `self/parent/static::`, anonymous classes, `clone`/`__clone`, `?->`, `Foo::class`, property hooks, asymmetric visibility |
| Attributes | parsed everywhere; phpn acts on `#[\Deprecated]`, `#[\NoDiscard]`, `#[\Override]` (methods and constants) |
| Magic methods | `__toString`, `__get/__set/__isset/__unset`, `__call/__callStatic`, `__invoke`, `__destruct` |
| Interfaces | `Iterator`, `IteratorAggregate`, `ArrayAccess` (also `$this[] = ...` inside the class), `Countable`, `JsonSerializable` |
| SPL classes | `ArrayIterator`, `ArrayObject`, `IteratorIterator`, `EmptyIterator`, `SplObjectStorage` |
| Namespaces | `namespace A\B;` and the `{ }` form, `use`, `use function/const`, grouped `use A\{B, C}` |
| Exceptions | `try/catch/finally`, `catch (A \| B $e)`, `throw` as an expression, `getPrevious()`, SPL hierarchy |
| Traits | `use A, B { A::f insteadof B; B::f as g; }`, abstract/static methods |
| Enums | pure and backed, `cases()`, `from()`, `tryFrom()`, methods, interfaces |
| Generators | `yield`, `yield k => v`, `yield from`, `send()`, `throw()`, `getReturn()` |
| Files | `include/require(_once)` are resolved at compile time; the `return` value works; computed paths and `eval()` work for code compiled in at build time ([eval() and dynamic include](eval-include.md)) |

## Type checks

Parameter, return and typed property types are checked at runtime: `int`, `?string`, `int|float`, classes,
`iterable`, `callable`, `mixed`, `void`, `never`, `self/static`. `declare(strict_types=1)` depends on the calling file
(as in PHP). Error messages match PHP.

## Compile-time errors

Unknown functions/classes/constants, wrong argument counts, unimplemented abstract methods, extending a `final` class,
narrowing visibility and instantiating an abstract class are all reported before the program runs.
What they look like: [Errors](../tools/errors.md).

Differences: [Limitations](limitations.md).
