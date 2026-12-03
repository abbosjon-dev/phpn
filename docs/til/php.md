# PHP qo'llab-quvvatlashi

phpn PHP 8 semantikasini saqlaydi: test to'plamidagi har bir `.php` fayl haqiqiy PHP va phpn bilan ishga tushirilib,
chiqishi baytma-bayt solishtiriladi.

## Sintaksis

| Soha | Qo'llab-quvvatlanadi |
|---|---|
| Operatorlar | barchasi: `**`, `<=>`, `??`, `??=`, `?:`, bitwise, `and/or/xor`, cast'lar, `@` |
| Boshqaruv | `if/elseif/else`, `while`, `do-while`, `for`, `foreach` (kalit, `[$a, $b]`, `&$v`), `switch`, `match`, `break N`/`continue N`, muqobil sintaksis (`endif`...) |
| Funksiyalar | standart qiymatlar, `&$ref`, `...$variadic`, named arguments, `static`, `global`, rekursiya |
| Closure | `function() use ($x)`, `fn($x) => ...`, first-class callable `f(...)`, `[$obj, 'metod']` |
| Massivlar | literal, `[...$a]`, destrukturizatsiya, `list()`, havolalar `$a = &$b` |
| Satrlar | interpolatsiya `"{$a['k']}"`, heredoc/nowdoc, `\n \x41 \u{1F600}` |
| Klasslar | `abstract`, `final`, `interface`, `readonly`, typed xossalar, konstruktorda xossa, `self/parent/static::`, anonim klass, `clone`/`__clone`, `?->`, `Foo::class` |
| Sehrli metodlar | `__toString`, `__get/__set/__isset/__unset`, `__call/__callStatic`, `__invoke`, `__destruct` |
| Interfeyslar | `Iterator`, `IteratorAggregate`, `ArrayAccess`, `Countable`, `JsonSerializable` |
| Namespace | `namespace A\B;` va `{ }` shakli, `use`, `use function/const`, guruhli `use A\{B, C}` |
| Exception | `try/catch/finally`, `catch (A \| B $e)`, `throw` ifoda, `getPrevious()`, SPL ierarxiyasi |
| Trait | `use A, B { A::f insteadof B; B::f as g; }`, abstract/static metodlar |
| Enum | pure va backed, `cases()`, `from()`, `tryFrom()`, metodlar, interfeyslar |
| Generator | `yield`, `yield k => v`, `yield from`, `send()`, `throw()`, `getReturn()` |
| Fayllar | `include/require(_once)` kompilyatsiya paytida ochiladi; `return` qiymati ishlaydi |

## Tur tekshiruvi

Parametr, return va typed xossalar ishlash vaqtida tekshiriladi: `int`, `?string`, `int|float`, klasslar,
`iterable`, `callable`, `mixed`, `void`, `never`, `self/static`. `declare(strict_types=1)` chaqiruvchi faylga bog'liq
(PHP kabi). Xato matnlari PHP bilan bir xil.

## Kompilyatsiya paytidagi xatolar

Noma'lum funksiya/klass/doimiy, argumentlar soni, amalga oshirilmagan abstract metod, `final` klassdan meros,
ko'rinishni toraytirish, abstract klassdan obyekt yaratish — ishga tushirishdan oldin topiladi.
Ko'rinishi: [Xatolar](../vositalar/xatolar.md).

Farqlar: [Cheklovlar](cheklovlar.md).
