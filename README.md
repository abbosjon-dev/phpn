# phpn — PHP sintaksisidagi kodni native dasturga aylantiruvchi kompilyator

phpn PHP sintaksisida yozilgan kodni **C kodga**, so'ng **native binary**ga aylantiradi.
Natijada PHP interpretatori kerak bo'lmaydi. Bitta manbadan Linux desktop dasturi (X11 GUI) va Android
ilovasi (ARM64, APK) yig'iladi.

Loyiha boshqa frameworklardan foydalanmay, noldan yozilgan.

```
 fayl.php ──► Lexer ──► Parser ──► AST ──► CodeGen ──► fayl.c ──► cc ──► native binary
             (tokenlar)        (daraxt)            (C kod)     + runtime (libphpn)
```

## Tez boshlash

```bash
bin/phpn run examples/salom.php Abbos            # kompilyatsiya + ishga tushirish
bin/phpn build examples/salom.php -o salom        # native binary yaratish
./salom
bin/phpn emit-c examples/salom.php                # generatsiya qilingan C kodni ko'rish
bin/phpn check fayl.php                           # faqat tekshirish (--format=json — muharrirlar uchun)
bin/phpn init mening-loyiham                      # phpn.json (PSR-4) yaratish
bin/phpn install                                  # path/git bog'liqliklarni vendor/ ga o'rnatish
php tests/run.php                                 # testlar (haqiqiy PHP bilan solishtiriladi)
```

Talablar: kompilyator uchun PHP 8.1+, C kompilyator sifatida GCC yoki Clang.

## Arxitektura

| Qatlam | Fayl | Vazifasi |
|---|---|---|
| Lexer | `src/Lexer.php` | Manbani tokenlarga ajratadi: `<?php`/`?>`, satr interpolatsiyasi, heredoc, raqamlar |
| Parser | `src/Parser.php` | Pratt-parser. PHP 8 operator ustuvorligi bo'yicha AST quradi |
| AST | `src/Ast.php` | Sintaksis daraxti tugunlari |
| CodeGen | `src/Compiler/CodeGen.php` | AST'dan C kod yaratadi; o'zgaruvchilar sohasi, closure'lar, sikllar |
| ClassGen | `src/Compiler/ClassGen.php`, `ClassInfo.php` | Klasslar modeli (meros, ko'rinish, abstract), metodlar, `try/catch` |
| Prelude | `src/prelude.php` | Standart klasslar (`Exception`, `TypeError`, ...) — PHP sintaksisida yozilgan |
| Builtins | `src/Compiler/Builtins.php` | Standart funksiyalar va doimiylar jadvali |
| Driver | `src/Driver.php` | Quvur: C kompilyatorini chaqiradi, runtime'ni keshlaydi |
| Runtime | `runtime/phpn.{h,c}` | `Value` turi, massivlar (hash-jadval), satrlar, PHP 8 semantikasi |
| Stdlib | `runtime/builtins.c` | ~140 ta funksiya: satr, massiv, matematika, sort, sprintf, json_encode, obyektlar |
| Resolver | `src/Resolver.php` | Namespace nomlarini aniqlash, `include/require`'ni kompilyatsiya paytida ochish |
| GC | `runtime/gc.c` | Xotira boshqaruvchisi: konservativ mark & sweep, `__destruct` |
| Obyektlar | `runtime/object.c` | Obyekt modeli, inline-kesh, sehrli metodlar, exception'lar (`setjmp`/`longjmp`) |

### Runtime modeli

- Har bir PHP qiymati C'da 16 baytli `Value` (tegli union): null, bool, int, float, string, array, closure.
- **Massivlar** tartiblangan hash-jadval va **copy-on-write**: `$b = $a` nusxa olmaydi, faqat
  yozish paytida `rc > 1` bo'lsa nusxa olinadi. PHP semantikasi to'liq saqlanadi.
- **Satrlar** o'zgarmas, `.=` esa amortizatsiyalangan O(1) (bufer oxiriga yoziladi).
- Arifmetika PHP 8 qoidalari bo'yicha ishlaydi: int to'lib ketsa float'ga o'tadi, `"5" + 5`,
  `"abc" + 1` bo'lsa TypeError, `==` bo'yicha taqqoslash PHP 8 jadvali asosida.
- Butun sonlar uchun tezkor yo'llar (`+ - * % < ++`) `static inline` qilib yozilgan.
- **Obyektlar** handle orqali uzatiladi (`$b = $a` bitta obyekt). Xossalar slot'larda saqlanadi:
  `$this->x` kompilyatsiya paytida slot raqamiga aylanadi, boshqa murojaatlar esa har bir chaqiruv
  joyidagi **inline-kesh** orqali tezlashtiriladi.
- **Xotira** — o'z allokatorimiz va **mark & sweep GC**: o'lcham sinflari bo'yicha 64 KB sahifalar (bitmap),
  katta bloklar alohida. Ildizlar: global o'zgaruvchilar (generatsiya qilingan kod ro'yxatdan o'tkazadi), C steki va
  registrlar (konservativ skanerlash). Aylanma havolalar (`$a->b = $b; $b->a = $a`) ham tozalanadi.
  `__destruct` GC topgan obyektlar uchun keyingi statement boshida, qolganlari dastur oxirida (PHP kabi teskari
  tartibda) chaqiriladi. Sinov rejimi: `PHPN_GC_STRESS=N` (har N ta ajratishda GC), `PHPN_GC_DEBUG=1` (statistika).
- **Exception'lar** `setjmp`/`longjmp` asosida ishlaydi. Runtime xatolar (`intdiv(1, 0)`, `null->metod()`)
  ham `catch` bilan ushlanadigan exception (`DivisionByZeroError`, `Error`, ...) bo'ladi.

### Sintaksisda qo'llab-quvvatlanadigan imkoniyatlar

- O'zgaruvchilar, barcha operatorlar (`**`, `<=>`, `??`, `??=`, `?:`, bitwise, `and/or/xor`), cast'lar
- `if/elseif/else`, `while`, `do-while`, `for`, `foreach` (kalit bilan va `[$a, $b]` ko'rinishida), `switch`, `match`,
  `break N`/`continue N`, muqobil sintaksis (`endif`, `endforeach`, ...)
- Funksiyalar: standart qiymatlar, `&$ref` parametrlar, `...$variadic`, rekursiya, `static`, `global`
- Closure'lar: `function() use ($x)`, `fn($x) => ...`, yuqori tartibli funksiyalar, `array_map('nom', ...)`
- Massivlar: literal, ichma-ich yozish, `[...$a]`, destrukturizatsiya `[$a, $b] = ...`, `list()`
- Satrlar: `"$x {$a['k']}"`, heredoc/nowdoc, escape'lar (`\n \x41 \u{1F600}`)
- `const`, `define()`, inline HTML va `<?= ?>`, `exit()`, `$argv`, `...$args` bilan chaqiruv
- **Klasslar:** `class`, `abstract`, `final`, `interface` (bir nechta), `extends`, `implements`, xossalar (typed,
  `static`, `readonly`), konstruktorda xossaga aylantirish, `const`, `self::`/`parent::`/`static::` (late static binding),
  `public/protected/private` (kompilyatsiya va ishlash vaqtida tekshiriladi), `new`, `clone`/`__clone`, `instanceof`,
  `?->`, `Foo::class`, `__toString`, `__get/__set/__isset/__unset`, `__call/__callStatic`, `__invoke`,
  `Iterator`/`IteratorAggregate` bilan `foreach`, `Countable`, `JsonSerializable`, `[$obj, 'metod']` callable'lar
- **Namespace'lar:** `namespace A\B;` va `namespace A { }`, `use`, `use ... as`, `use function`, `use const`,
  guruhli `use A\{B, C}`, funksiya/doimiylar uchun global fallback, `__NAMESPACE__`
- **`include/require(_once)`** — kompilyatsiya paytida ochiladi: butun loyiha bitta native binary bo'ladi.
  Kiritilgan fayl chaqiruvchi sohasini ko'radi, `return` qiymati (`$config = require 'config.php'`) ishlaydi,
  `_once` ishlash vaqtidagi bayroq bilan. Yo'l kompilyatsiya paytida hisoblanishi kerak (`__DIR__ . '/x.php'`)
- **Exception'lar:** `try/catch/finally`, `catch (A | B $e)`, `throw` ifoda sifatida, `getPrevious()`, SPL exception
  ierarxiyasi; `finally` ichidagi `return/break/continue` to'g'ri ishlaydi
- Kompilyatsiya paytidagi xatolar: noma'lum funksiya, klass yoki doimiy, argumentlar soni noto'g'ri, abstract metod
  amalga oshirilmagan, `final` klassdan meros, ko'rinish darajasini toraytirish, abstract klassdan obyekt yaratish
- Havolalar (`$a = &$b`, `foreach (... as &$v)`), named arguments, anonim klasslar, first-class callable (`f(...)`),
  `ArrayAccess`, `@` operatori, `(object)` cast

### Hozircha yo'q / PHP'dan farqlar

1. `__destruct` darhol emas (GC paytida yoki dastur oxirida) chaqiriladi; obyekt `#id` raqamlari PHP'dan farq qilishi mumkin
2. Dinamik `include` (yo'l faqat ishlash vaqtida ma'lum bo'lsa), `eval`, o'zgaruvchi-o'zgaruvchilar (`$$x`)
3. Builtin callback'lar ichidan chaqirilgan funksiyalar uchun stack trace'da `[internal function]` qatori yo'q
4. **Tur chiqarish (type inference)** yo'q: hamma qiymat `Value` orqali — tezlikning keyingi katta manbai
5. `Phpn\Ui`: Windows/macOS/iOS backend'lari yo'q; matn kiritishda IME (kompozitsiya) va matnni belgilash yo'q
6. PDO: faqat SQLite, `bindParam` (havola bilan) yo'q; curl: `CURLOPT_POSTFIELDS` massivi multipart emas,
   urlencoded yuboriladi; HTTP server bitta oqimli (bir vaqtda bitta so'rov)

## Standart kutubxona

~350 funksiya: satrlar, massivlar, matematika, `sprintf`, fayllar va oqimlar (`fopen`, `fgets`, `STDIN`...),
`preg_*` (PCRE2), `json_encode/json_decode`, `date/strtotime/mktime`, `mb_*` (UTF-8, o'zbekcha kirill ham),
`ctype_*`, `md5/sha1/sha256/crc32`, `base64`, `urlencode`, `parse_url/parse_str`, `trigger_error`...

## Tur tekshiruvi

Parametr, return va typed xossalar turlari ishlash vaqtida tekshiriladi: `int`, `?string`, `int|float`, klasslar,
`iterable`, `callable`, `mixed`, `void`, `never`, `self/static`. `declare(strict_types=1)` PHP'dagidek **chaqiruvchi**
faylga bog'liq; strict bo'lmagan rejimda `"5"` → `5` kabi avtomatik o'zgartirish. Xato matnlari PHP bilan bir xil.

## Trait, enum, generatorlar

- `trait` + `use A, B { A::f insteadof B; B::f as g; }`, abstract/static trait metodlari
- `enum` (pure va backed): `cases()`, `from()`, `tryFrom()`, metodlar, interfeyslar, doimiylar, `match`
- `yield`, `yield k => v`, `yield from`, `send()`, `throw()`, `getReturn()` — har generator o'z stekida
  (assemblerda kontekst almashtirish: x86_64 va ARM64), GC generator steklarini ham skanerlaydi

## Dasturchi vositalari

- **Stack trace:** soya chaqiruv steki (`PHPN_FRAME`) — `getTrace()`, `getTraceAsString()`, `getLine()`, ushlanmagan
  exception chiqishi PHP bilan baytma-bayt bir xil; cheksiz rekursiya `Maximum call stack size` xatosiga aylanadi
- **Kompilyatsiya xatolari** rustc uslubida: fayl:qator:ustun, manba qatori, `^~~~` belgisi va «yordam» (masalan
  noto'g'ri yozilgan funksiya/klass nomi uchun eng yaqin variant taklifi). `PHPN_COLOR=1` / `NO_COLOR`
- **Paketlar:** `phpn.json` yoki `composer.json` dagi PSR-4 xaritasi, `vendor/` paketlari va composer autoload
  fayllari; ishlatilgan klasslar kompilyatsiya paytida avtomatik qo'shiladi. `phpn install` — path va git bog'liqliklar,
  `phpn.lock`. Misollar: `examples/loyiha`, `examples/matn-kutubxona`
- **VS Code kengaytmasi** (`editors/vscode`; `.vsix`: `npx @vscode/vsce package`): saqlashda diagnostika, run/build/apk buyruqlari
- **CI:** `.github/workflows/ci.yml` — native testlar + ARM64 (NDK, qemu)

## Tarmoq va ma'lumotlar bazasi

Modullar manbada ishlatilganiga qarab avtomatik ulanadi (`Driver::MODULES`):

| Modul | Nima beradi | C qismi |
|---|---|---|
| `net` | `stream_socket_server/accept/client`, `fsockopen`, `stream_select`, `fread/fwrite` soketlarda | `runtime/net.c` |
| `http` | `Phpn\Http\Server` (marshrutlar `{id}`, middleware, JSON), `Request`, `Response`, `HttpError` — PHP'da (`lib/Http.php`) | net |
| `curl` | `curl_init/setopt/exec/getinfo/...` (HTTPS ham) | `runtime/mod_curl.c`, libcurl |
| `pdo` | `PDO`, `PDOStatement` (SQLite): prepare/bind, fetch rejimlari, tranzaksiyalar, ERRMODE | `runtime/mod_sqlite.c`, libsqlite3 |

Misol: `examples/vazifa_api.php` — REST API + SQLite + HTML sahifa, bitta native binary.

## GUI: `Phpn\Ui`

Vidjetlar kutubxonasi **PHP sintaksisida** (`lib/Ui.php`): `App`, `VBox`, `HBox`, `Label`, `Button`, `TextInput`,
`Checkbox`, `Divider`, `Spacer`; o'z vidjetingiz — `Widget`dan meros olib `measure/draw/event` yozish
(`examples/kalkulyator.php`). Pastki qatlam (`__ui_*`) uch backend'da:

| Backend | Qayerda | Tavsif |
|---|---|---|
| `x11` | Linux desktop (standart) | `runtime/ui_x11.c` — X11 oyna + cairo |
| `android` | `phpn apk` | `runtime/ui_soft.c` + `ui_android.c` — o'z NativeActivity qatlamimiz (Java'siz): ANativeWindow, sensor (touch), ekran klaviaturasi, zichlik (dpi/160), «orqaga» tugmasi, stdout → logcat |
| `headless` | sinov, server | `ui_soft.c` + `ui_headless.c` — oynasiz, hodisalar skriptdan, natija PNG |

Dasturiy renderer (`ui_soft.c`): SDF anti-aliasing bilan yumaloq to'rtburchak/chiziq/doira, `stb_truetype` shriftlari
(Android'da Roboto, Linux'da DejaVu; `PHPN_UI_FONT`), glif keshi, DPI masshtabi. Headless rejim:

```bash
bin/phpn build examples/kalkulyator.php --ui headless -o kalk
PHPN_UI_SCALE=2 PHPN_UI_SCRIPT=skript.txt ./kalk     # skript: tap X Y | down/up/move X Y | text "..." | key Enter | shot f.png | close
```

## Android

```bash
bin/phpn build --target android-arm64 app.php -o app      # statik ARM64 binary (NDK)
bin/phpn run --target android-arm64 app.php               # qemu-aarch64 orqali ishga tushirish
php tests/run.php --target android-arm64                  # butun test to'plami ARM64'da
bin/phpn apk app.php -o app.apk --name "Ilova"            # imzolangan APK
tools/apk-info.sh app.apk                                 # APK tarkibi va imzosi
tools/build-pcre2-android.sh pcre2-10.44                  # preg_* uchun PCRE2'ni NDK bilan yig'ish
```

`Phpn\Ui` ishlatgan dastur → **NativeActivity APK** (Java/dex yo'q, `libphpnapp.so` + manifest). Konsol dastur →
Java Activity + JNI (chiqish ekranda). Talablar: `ANDROID_NDK_HOME` (r27), `ANDROID_HOME` (platforms;android-34,
build-tools;34), JDK. Android'da hozircha `curl` va `pdo` modullari yo'q (kutubxonalar NDK uchun yig'ilmagan).
APK'lar `aapt2`/simvollar bilan tekshirilgan, renderer ARM64'da qemu ostida sinovdan o'tgan; haqiqiy qurilmada
hali ishga tushirib ko'rilmagan.

## Testlar

`tests/cases/*.php` dagi har bir fayl **haqiqiy PHP** va **phpn** bilan ishga tushiriladi, stdout va exit kod
baytma-bayt solishtiriladi. `PHPN_GC_STRESS=50 php tests/run.php` — GC sinov rejimi. `// phpn-test: native-only`
belgisi bor testlar boshqa target'larda o'tkazib yuboriladi.

## Litsenziya

[Apache License 2.0](LICENSE). Uchinchi tomon kodi: `runtime/third_party/stb_truetype.h`, `stb_image_write.h` —
Sean Barrett, public domain / MIT (fayllar ichida ko'rsatilgan).
