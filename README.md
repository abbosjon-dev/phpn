# phpn — PHP sintaksisidagi kodni native dasturga aylantiruvchi kompilyator

phpn PHP sintaksisida yozilgan kodni **C kodga**, so'ng **native binary**ga aylantiradi.
Natijada PHP interpretatori kerak bo'lmaydi. Bitta manbadan **Linux** (X11), **Windows** (Win32, `.exe`),
**macOS** (Cocoa) desktop dasturi, **Android** ilovasi (ARM64, APK/AAB) va **server** (HTTP, WebSocket, PDO) yig'iladi.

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

| Target | Buyruq | Natija | Sinov |
|---|---|---|---|
| Linux x86_64 | `phpn build app.php` | ELF binary | 33/33 test (+ GC stress) |
| Android ARM64 | `--target android-arm64`, `phpn apk/aab` | statik binary, `.so`, APK, AAB | 30/30 qemu'da (3 tasi faqat native) |
| Windows x64 | `--target windows-x64` (mingw-w64) | statik `.exe` | 30/30 wine'da (3 tasi fork/tarmoq talab qiladi) |
| macOS | `phpn build app.php` (Clang, Homebrew pcre2) | Mach-O binary | faqat CI'da (macos-latest), qo'lda sinalmagan |

## phpn uslubi: Smarty sintaksisi + Flutter arxitekturasi (`.tpl` / `.phpn`)

Oddiy PHP bilan bir qatorda phpn o'zining **qisqa uslubiga** ega: UI va HTML — Smarty'ga o'xshash `.tpl` shablonlarda,
mantiq — PHP'ning soddalashtirilgan dialekti `.phpn`da. Ikkalasi ham kompilyatsiya vaqtida oddiy PHP'ga, keyin C'ga
aylanadi (`phpn emit-php fayl.tpl` — natijani ko'rish). To'liq misol: [`examples/vazifalar`](examples/vazifalar).

![Vazifalar ilovasi](docs/screenshots/vazifalar-app.png)
![Kod va natija](docs/screenshots/vazifalar-code.png)
![Server](docs/screenshots/vazifalar-server.png)

```
vazifalar/
├── main.tpl            ilova kirishi: {app}{provide}{route}       phpn run main.tpl  /  phpn apk main.tpl
├── server.tpl          server kirishi: {server}{group}{get}...    phpn run server.tpl
├── theme.phpn          mavzu: Theme(primary: '#7C3AED', radius: 14)
├── models/*.phpn       ma'lumot klasslari
├── stores/*.phpn       holat omborlari: class X extends Store { state ... }
├── pages/*.tpl         sahifalar (marshrutlar)
├── components/*.tpl    qayta ishlatiladigan komponentlar (<PascalCase> teg bo'lib chaqiriladi)
├── api/*.phpn          server handler'lari
└── web/*.tpl           HTML shablonlar ({extends}, {block}, {include}, avto-escape)
```

**Ilova kirishi** (`main.tpl`):

```smarty
{app title="Vazifalar" theme=mavzu()}
    {provide VazifaStore}
    {route "/"            page=Bosh}
    {route "/vazifa/{id}" page=Tafsilot}      {* {props int $id} ga avtomatik uzatiladi *}
{/app}
```

**Sahifa** (`pages/Bosh.tpl`) — vidjetlar daraxti; har hodisadan keyin holatdan qayta quriladi (Flutter kabi),
vidjet va komponentlar shablondagi joyi bo'yicha qayta ishlatiladi (fokus, aylantirish, animatsiya saqlanadi):

```smarty
{use VazifaStore as $vs}
{state $yangi = ''}

{scaffold}
    {appbar title="Vazifalar"}{icon_button icon=settings click={go('/sozlamalar')}}{/appbar}
    {body}
        {row}
            {input bind=$yangi hint="Yangi vazifa..." enter=qosh grow full}
            {button icon=plus primary click=qosh disabled=!$yangi}
        {/row}
        {text muted}{$vs->qolgan()|plural:'ta vazifa qoldi'}{/text}
        {list $vs->korinadigan() as $v gap=10}        {* virtual ro'yxat *}
            {VazifaKarta v=$v}
        {empty}
            {empty_state icon=check title="Hammasi bajarildi!"}
        {/list}
    {/body}
{/scaffold}

{script}
fn qosh() {
    $vs->qosh($yangi)
    $yangi = ''
}
{/script}
```

**Store** (`stores/VazifaStore.phpn`) — `.phpn` dialekti: `<?php` va `;` shart emas, `fn nom() => ifoda`,
qisqa konstruktor `class Nuqta(public int $x)`, `state` maydonlar; `db()` — SQLite, sxema avtomatik:

```php
class VazifaStore extends Store {
    state array $vazifalar = []

    fn __construct() {
        db()->table('vazifa', id: 'pk', matn: 'text', tayyor: 'bool = false', yaratilgan: 'now')
        $this->yukla()
    }
    fn yukla() => $this->vazifalar = db()->vazifa->latest()->all()
    fn qolgan(): int => count(filter($this->vazifalar, fn ($v) => !$v['tayyor']))
}
```

**Server** (`server.tpl`) — handler parametrlari nomi bo'yicha keladi (`int $id` — yo'ldan, qolgani query/JSON'dan,
`Request $r` — so'rov). Massiv → JSON, POST → 201, `null` → 404, `true` → 204, `validate` xatosi → 422, `abort(403)`:

```smarty
{server port=8080 db="vazifalar.db"}
    {middleware Cors}
    {group "/api" middleware=Auth}
        {get    "/vazifalar"      do=VazifaApi::royxat}
        {post   "/vazifalar"      do=VazifaApi::qosh}
        {delete "/vazifalar/{id}" do=VazifaApi::ochir}
    {/group}
    {get "/" page=web/Bosh with=VazifaApi::sahifa}
    {ws "/jonli" message=Chat::xabar}
{/server}
```

```php
class VazifaApi {
    fn royxat(int $sahifa = 1, string $q = ''): array => db()->vazifa->search('matn', $q)->latest()->page($sahifa)->all()
    fn qosh(Request $r): array => db()->vazifa->create($r->validate(matn: 'required|max:200'))
    fn ochir(int $id): bool => db()->vazifa->delete($id) > 0 || abort(404)
}
```

| Shablon | Ma'nosi |
|---|---|
| `{tag attr=qiymat bayroq}…{/tag}` | kichik harf — vidjet, `PascalCase` — komponent (`components/`, `pages/`) |
| `attr=$x`, `attr="matn {$x}"`, `attr=so'z` | ifoda / satr; skript funksiyasi nomi → chaqiriladigan |
| `click={go('/x')}`, `change={$vs->ol($value)}` | harakat (lazy); `$value` — vidjet uzatgan qiymat |
| `bind=$x` | ikki tomonlama bog'lash (input, checkbox, toggle, segmented) |
| `{$x\|upper}`, `{$t\|ago}`, `{$n\|money}`, `{$n\|plural:'ta'}` | modifikatorlar (Smarty to'plami + `ago`, `money`, `plural`; noma'lumi — PHP funksiyasi) |
| `$x.kalit`, `$v@index/@iteration/@first/@last/@total` | massiv elementi, sikl ma'lumotlari |
| `{if}{elseif}{else}`, `{foreach}{foreachelse}`, `{$x = …}` | boshqaruv |
| `{list $a as $v}…{empty}…{/list}` | virtual ro'yxat (faqat ko'rinadigan qatorlar quriladi) |
| `{await $s->yukla() as $r}{loading}…{/loading}{error as $e}…{/error}…{/await}` | asinxron ma'lumot |
| `{props Tur $x, ?callable $f = null}`, `{state $a = ''}`, `{use Store as $s}`, `{slot}`, `{script}` | komponent e'lonlari |
| `go('/yol')`, `back()`, `toast('…')`, `$app->dark`, `reload()` | navigatsiya va global holat (Android "orqaga" — avtomatik) |
| `{extends}`, `{block}`, `{include "web/x" a=1}`, `{literal}`, `{$html nofilter}` | HTML shablonlar (avto-escape) |

Vidjetlar: `scaffold appbar body row column center card scroll text title button icon_button fab input checkbox
toggle segmented spacer divider spinner progress image icon empty_state tabs tab bottom_nav nav_item dialog sheet
dropdown date_picker grid image_card`. Ikonkalar vektor chiziqlardan chiziladi: `plus close check back chevron-left/right/up/down
menu search trash settings edit moon sun user list info home calendar grid star heart more`.

![Yangi vidjetlar](docs/screenshots/vidjetlar.png)

### Formalar, overlay'lar, tarmoq, hot reload

```smarty
{state $f = form(matn: 'required|min:2|max:200', ustuvorlik: 'in:past,orta,yuqori', muddat: 'date')}
{state $ochiq = false}

{fab icon=plus click={$ochiq = true}}
{sheet bind=$ochiq title="Yangi vazifa"}
    {input form=$f name=matn label="Vazifa"}                 {* qiymat, bog'lash va xato — formadan *}
    {dropdown form=$f name=ustuvorlik options=Vazifa::USTUVORLIK}
    {date_picker form=$f name=muddat label="Muddat"}
    {button primary full click={$f->submit(saqla)}}Qo'shish{/button}
{/sheet}
{dialog bind=$sorov title="O'chirilsinmi?"}…{/dialog}
{bottom_nav bind=$bolim}{nav_item "Bosh" icon=home value=bosh}{nav_item "Profil" icon=user to="/profil"}{/bottom_nav}
{tabs bind=$tab}{tab "Barchasi"}…{/tab}{tab "Bajarilgan" badge=3}…{/tab}{/tabs}
{grid min=160 gap=12}{foreach $mahsulotlar as $m}{image_card src=$m.rasm title=$m.nom tap={go("/m/{$m.id}")}}{/foreach}{/grid}
```

- **Forma**: `form(...qoidalar)` serverdagi `$r->validate()` bilan bir xil qoidalar (`validate_rules()` — `lib/kit.php`).
  Xato maydondan chiqilganda (blur) yoki yuborishda ko'rinadi; server 422 javobi: `$f->serverErrors($e->fields())`.
- **Overlay'lar** (`dialog`, `sheet`, dropdown menyusi, kalendar) sahifa ustida modal chiziladi; tashqariga bosish,
  Escape yoki Android "orqaga" ularni yopadi.
- **Animatsiyalar**: sahifa o'tishlari (`{app transition=slide|fade|none}`), `{list … animate}` — yangi qatorlar
  surilib kiradi, overlay'lar paydo bo'ladi, tab chizig'i suriladi.
- **Tarmoq**: `http('http://server')->get('/api/x', cache: true)` / `post` / `patch` / `delete` — JSON avtomatik,
  xatolar `FetchError` (`status`, `fields()`, `offline()`); `cache: true` — tarmoq yo'q bo'lsa oxirgi javob qaytadi
  (`$api->offline === true`). `https://` — libcurl orqali, hozircha faqat native (Linux/macOS) target'da.
- **Hot reload**: `phpn dev main.tpl` qayta yig'ilganda ochiq sahifalar steki, tungi rejim, store'larning ochiq
  xossalari, komponentlar `{state}`i va forma qiymatlari tiklanadi (jarayon qayta ishga tushadi, oyna qayta ochiladi).

![Vazifalar: forma, dialog, sinxronlash](docs/screenshots/vazifalar-v2.png)

Buyruqlar: `phpn run|build|apk main.tpl`, `phpn run server.tpl`, `phpn dev` (fayl o'zgarsa — qayta yig'ib, holatni
saqlab qayta ishga tushiradi), `phpn emit-php fayl.tpl`. Testlarda server tarmoqsiz: `Site::$testing = true; require 'server.tpl';
Site::request('POST', '/api/x', ['a' => 1])`.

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
- **Tur chiqarish (type inference):** funksiya ichida faqat `int` yoki faqat `float` bo'lib qoladigan lokal
  o'zgaruvchilar (`$i`, `$sum`, sikl hisoblagichlari) C'da `int64_t`/`double` bo'ladi — `Value` va teg tekshiruvisiz.
  Tahlil konservativ: havola, `global`, closure `use`, `compact/extract` va to'lib ketishi mumkin bo'lgan
  amallar o'zgaruvchini oddiy `Value`ga qaytaradi, shuning uchun PHP semantikasi o'zgarmaydi (`emit-c` bilan ko'ring).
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
4. Tur chiqarish faqat lokal `int`/`float` uchun; massiv, satr va obyekt turlari hali `Value` orqali
5. `Phpn\Ui`: iOS backend'i yo'q; matn kiritishda IME (kompozitsiya) va matnni belgilash yo'q
6. curl: `CURLOPT_POSTFIELDS` massivi multipart emas, urlencoded yuboriladi; Android va Windows'da curl yo'q
7. HTTP server: WebSocket `broadcast()` faqat o'sha worker jarayonidagi mijozlarga yetadi;
   Windows'da `fork` yo'q — server bitta jarayonda (event loop) ishlaydi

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
- **CI:** `.github/workflows/ci.yml` — native testlar (PostgreSQL/MariaDB servislari bilan), GC stress,
  ARM64 (NDK, qemu), Windows (mingw + wine), macOS

## Tarmoq va ma'lumotlar bazasi

Modullar manbada ishlatilganiga qarab avtomatik ulanadi (`Driver::MODULES`):

| Modul | Nima beradi | C qismi |
|---|---|---|
| `net` | `stream_socket_server/accept/client`, `fsockopen`, `stream_select`, `fread/fwrite` soketlarda | `runtime/net.c` |
| `http` | `Phpn\Http\Server` (marshrutlar `{id}`, middleware, JSON), `Request`, `Response`, `HttpError`, WebSocket — PHP'da (`lib/Http.php`) | net, proc |
| `curl` | `curl_init/setopt/exec/getinfo/...` (HTTPS ham) | `runtime/mod_curl.c`, libcurl |
| `pdo` | `PDO`, `PDOStatement`: prepare/bind/`bindParam`, fetch rejimlari, tranzaksiyalar, ERRMODE, SQLSTATE kodlari | `lib/pdo.php` |
| `pdo_sqlite` | `sqlite:` DSN | `runtime/mod_sqlite.c`, libsqlite3 |
| `pdo_pgsql` | `pgsql:` DSN — haqiqiy prepared statement (`$1`), `lastInsertId` | `runtime/mod_pgsql.c`, libpq |
| `pdo_mysql` | `mysql:` DSN — utf8mb4, emulyatsiya qilingan prepare, `MYSQL_ATTR_INIT_COMMAND` | `runtime/mod_mysql.c`, libmariadb |

PDO drayveri DSN prefiksidan aniqlanadi va faqat kerakli kutubxona ulanadi. Natijalar haqiqiy PHP bilan baytma-bayt
solishtirilgan (`tests/cases/26_pdo_pg_mysql.php` — haqiqiy PostgreSQL 16 va MariaDB serverlariga qarshi).

**HTTP server** — `stream_select` asosidagi event loop: keep-alive, bir vaqtda ko'p ulanish, WebSocket (RFC 6455),
taymerlar va ko'p jarayonli rejim:

```php
$app = new Phpn\Http\Server();
$app->get('/api/salom/{ism}', fn (Request $r) => ['salom' => $r->params['ism']]);
$app->ws('/chat', onMessage: fn (WebSocket $ws, string $m) => $app->broadcast('/chat', $m));
$app->every(30, fn () => $app->broadcast('/chat', 'ping'));
$app->listen('0.0.0.0', 8080, workers: 4);   // 4 jarayon (SO_REUSEPORT), yiqilgani qayta ishga tushadi
```

Misollar: `examples/vazifa_api.php` (REST API + SQLite + HTML), `examples/chat.php` (WebSocket chat).

## GUI: `Phpn\Ui`

Vidjetlar kutubxonasi **PHP sintaksisida** (`lib/Ui.php`): `App`, `VBox`, `HBox`, `Label`, `Button`, `TextInput`,
`Checkbox`, `Toggle`, `ProgressBar`, `Image`, `ScrollView`, `ListView`, `Divider`, `Spacer`; o'z vidjetingiz —
`Widget`dan meros olib `measure/draw/event` yozish (`examples/kalkulyator.php`, `examples/kontaktlar.php`).

- **Mavzu:** `Theme::BG`, `Theme::TEXT`, `Theme::PRIMARY`... — rang tokenlari chizish paytida joriy palitradan olinadi,
  shuning uchun `$app->setDark(true)` / `Theme::custom([...])` butun ilovani darhol qayta bo'yaydi
- **Animatsiya:** `$app->animate(300, fn ($t) => ..., 'out')`, `$app->every(ms, fn)`; `Ease`: linear, in, out, inOut, back
- **Aylantirish:** `ScrollView` va virtual `ListView` (10 000 qator — faqat ko'rinadiganlari quriladi): g'ildirak,
  sudrash, inersiya, scrollbar, `scrollTo()` silliq o'tish; `VBox` ichida `->grow()` qolgan balandlikni oladi
- **Rasmlar:** `Image` — PNG/JPEG (`stb_image`), `cover/contain/fill`, yumaloq burchaklar

Pastki qatlam (`__ui_*`) besh backend'da:

| Backend | Qayerda | Tavsif |
|---|---|---|
| `x11` | Linux desktop (standart) | `runtime/ui_x11.c` — X11 oyna + cairo |
| `android` | `phpn apk` | `runtime/ui_soft.c` + `ui_android.c` — o'z NativeActivity qatlamimiz (Java'siz): ANativeWindow, sensor (touch), ekran klaviaturasi, zichlik (dpi/160), «orqaga» tugmasi, stdout → logcat |
| `win32` | `--target windows-x64` | `ui_soft.c` + `ui_win32.c` — Win32 oyna, `SetDIBitsToDevice`, sichqoncha/g'ildirak/klaviatura (UTF-16 → UTF-8), DPI |
| `cocoa` | macOS (standart) | `ui_soft.c` + `ui_cocoa.m` — NSWindow + CGImage, Retina, trackpad (CI'da kompilyatsiya qilinadi, qo'lda sinalmagan) |
| `headless` | sinov, server | `ui_soft.c` + `ui_headless.c` — oynasiz, hodisalar skriptdan, natija PNG |

Dasturiy renderer (`ui_soft.c`): SDF anti-aliasing bilan yumaloq to'rtburchak/chiziq/doira, `stb_truetype` shriftlari
(Android'da Roboto, Linux'da DejaVu; `PHPN_UI_FONT`), glif keshi, DPI masshtabi. Headless rejim:

```bash
bin/phpn build examples/kalkulyator.php --ui headless -o kalk
PHPN_UI_SCALE=2 PHPN_UI_SCRIPT=skript.txt ./kalk     # skript: tap X Y | down/up/move X Y | scroll X Y DY | wait MS | text ... | key Enter | shot f.png | close
```

## Windows

```bash
apt install gcc-mingw-w64-x86-64 wine64                       # Linux'dan cross-kompilyatsiya
PHPN_TARGET=windows-x64 tools/build-pcre2-android.sh pcre2-10.44        # preg_* uchun (ixtiyoriy)
PHPN_TARGET=windows-x64 tools/build-sqlite-android.sh sqlite-amalgamation-3460100   # PDO SQLite uchun
bin/phpn build --target windows-x64 app.php -o app            # -> app.exe (statik, DLL'siz)
bin/phpn run --target windows-x64 app.php                     # wine orqali
php tests/run.php --target windows-x64
```

Port tafsilotlari: Win64 ABI uchun generatorlar kontekst almashtirishi (rdi/rsi va xmm6–15 saqlanadi), winsock
(socketlar CRT `FILE` bilan ishlashi uchun overlapped'siz), `compat_win.h` (realpath, fnmatch, memmem, setenv,
gmtime_r...), `sys_get_temp_dir` → `%TEMP%`. SQLite Windows uchun `FILE_SHARE_DELETE` bilan yig'iladi — ochiq
baza faylini PHP/POSIX'dagidek o'chirish mumkin. `pcntl_fork` yo'q (`-1` qaytaradi).

## macOS

`brew install php pcre2 pkg-config`, so'ng odatdagidek `bin/phpn build app.php`. Generatorlar ARM64/x86_64 uchun
Mach-O simvol nomlari bilan, socketlar `accept4`/`SOCK_CLOEXEC`siz yo'l bilan ishlaydi; UI — Cocoa backend.
**Halol eslatma:** macOS porti faqat CI (macos-latest) orqali tekshiriladi, haqiqiy Mac'da qo'lda sinalmagan.

## Android

```bash
bin/phpn build --target android-arm64 app.php -o app      # statik ARM64 binary (NDK)
bin/phpn run --target android-arm64 app.php               # qemu-aarch64 orqali ishga tushirish
php tests/run.php --target android-arm64                  # butun test to'plami ARM64'da
bin/phpn apk app.php -o app.apk --name "Ilova"            # imzolangan APK (debug kalit)
bin/phpn aab app.php -o app.aab --name "Ilova" --package uz.misol.ilova --icon icon.png \
    --version-code 3 --version-name 1.2 --keystore release.jks --alias upload   # Google Play uchun AAB
#   parollar: PHPN_KS_PASS / PHPN_KEY_PASS (buyruq qatorida emas); --permission CAMERA — qo'shimcha ruxsatlar
tools/build-sqlite-android.sh sqlite-amalgamation-3460100 # PDO SQLite uchun (NDK)
tools/apk-info.sh app.apk                                 # APK tarkibi va imzosi
tools/build-pcre2-android.sh pcre2-10.44                  # preg_* uchun PCRE2'ni NDK bilan yig'ish
```

`Phpn\Ui` ishlatgan dastur → **NativeActivity APK** (Java/dex yo'q, `libphpnapp.so` + manifest). Konsol dastur →
Java Activity + JNI (chiqish ekranda). Talablar: `ANDROID_NDK_HOME` (r27), `ANDROID_HOME` (platforms;android-34,
build-tools;34), JDK; AAB uchun `bundletool`. Tarmoq ishlatilsa `INTERNET` ruxsati avtomatik qo'shiladi.
Android'da PDO SQLite bor; `curl`, PostgreSQL va MySQL hozircha yo'q.
APK'lar `aapt2`/simvollar bilan tekshirilgan, renderer ARM64'da qemu ostida sinovdan o'tgan; haqiqiy qurilmada
hali ishga tushirib ko'rilmagan.

## Testlar

`tests/cases/*.php` dagi har bir fayl **haqiqiy PHP** va **phpn** bilan ishga tushiriladi, stdout va exit kod
baytma-bayt solishtiriladi (phpn'ga xos API uchun — `NAME.expected` fayli). `*.phpn` fayllar va loyiha papkalari
(`NAME/test.phpn`, yoki `NAME/main.tpl` + `ui.txt` — headless UI skripti; `dev.txt` bo'lsa — hot reload'dan keyingi
ikkinchi ishga tushirish) `NAME.expected` bilan solishtiriladi. `PHPN_GC_STRESS=5 php tests/run.php` —
GC sinov rejimi. `// phpn-test: native-only` belgisi bor testlar boshqa target'larda o'tkazib yuboriladi;
`--skip a,b` — ro'yxatdagilarni o'tkazib yuborish.

## Litsenziya

[Apache License 2.0](LICENSE). Uchinchi tomon kodi: `runtime/third_party/stb_truetype.h`, `stb_image.h`, `stb_image_write.h` —
Sean Barrett, public domain / MIT (fayllar ichida ko'rsatilgan).
