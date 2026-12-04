# Testlar

```bash
php tests/run.php                          # native
php tests/run.php 32_fetch                 # nomi bo'yicha filtr
PHPN_GC_STRESS=5 php tests/run.php         # har 5-ajratishda GC
php tests/run.php --target android-arm64   # qemu-aarch64
php tests/run.php --target windows-x64     # wine
php tests/run.php --skip 26,27
```

## Test turlari (`tests/cases/`)

| Shakl | Solishtiriladi |
|---|---|
| `NAME.php` | haqiqiy PHP chiqishi va exit kodi bilan, baytma-bayt |
| `NAME.php` + `NAME.expected` | phpn'ga xos API — `.expected` bilan |
| `NAME/test.php` | loyiha papkasidagi test, `.expected` bilan |
| `NAME/main.php` + `ui.txt` | loyiha (`phpn.json`, `app/`, `views/`), headless UI skripti, `.expected` bilan |
| `+ dev.txt` | hot reload: holat saqlanib ikkinchi marta ishga tushiriladi |

Fayl boshidagi `// phpn-test: native-only` — boshqa target'larda o'tkazib yuboriladi.

## UI skripti

```
wait 300          ms kutish
tap 180 120       bosish (x y, dp)
down/move/up X Y  sudrash
scroll X Y DY     g'ildirak
text Salom        matn kiritish
key Enter         tugma
back              Android "orqaga"
shot ekran.png    skrinshot
close             chiqish
```

Qo'lda ishga tushirish: `phpn build main.php --ui headless -o app && PHPN_UI_SCRIPT=s.txt PHPN_UI_SCALE=2 ./app`.

## Server testi

```php
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';
$r = Site::request('POST', '/api/vazifalar', ['matn' => 'a']);   // tarmoqsiz
```

## Holat

| Target | Natija |
|---|---|
| Linux x86_64 | 36/36 (+ GC stress 36/36) |
| Android ARM64 (qemu) | 32/32, 4 tasi faqat native (PostgreSQL/MySQL, fork) |
| Windows x64 (wine) | 32/32, 4 tasi faqat native |
| macOS | CI (`macos-latest`) |
