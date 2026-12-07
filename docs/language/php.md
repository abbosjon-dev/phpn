# PHP support

phpn keeps PHP 8 semantics: every `.php` file in the test suite is run with real PHP and with phpn,
and the outputs are compared byte for byte.

## Syntax

| Area | Supported |
|---|---|
| Operators | all: `**`, `<=>`, `??`, `??=`, `?:`, bitwise, `and/or/xor`, casts, `@` |
| Control flow | `if/elseif/else`, `while`, `do-while`, `for`, `foreach` (key, `[$a, $b]`, `&$v`), `switch`, `match`, `break N`/`continue N`, alternative syntax (`endif`...) |
| Functions | default values, `&$ref`, `...$variadic`, named arguments, `static`, `global`, recursion |
| Closures | `function() use ($x)`, `fn($x) => ...`, first-class callable `f(...)`, `[$obj, 'method']` |
| Arrays | literals, `[...$a]`, destructuring, `list()`, references `$a = &$b` |
| Strings | interpolation `"{$a['k']}"`, heredoc/nowdoc, `\n \x41 \u{1F600}`, offset writes `$s[3] = 'x'` |
| Classes | `abstract`, `final`, `interface`, `readonly`, typed properties, constructor promotion, `self/parent/static::`, anonymous classes, `clone`/`__clone`, `?->`, `Foo::class` |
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
