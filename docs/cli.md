# Buyruqlar (CLI)

| Buyruq | Vazifasi |
|---|---|
| `phpn new <nom>` | Yangi loyiha: `main.php`, `server.php`, `app/`, `views/`, `lang/` → [Loyiha](loyiha.md) |
| `phpn make:page <Nom>` | `views/pages/Nom.tpl` |
| `phpn make:component <Nom>` | `views/components/Nom.tpl` |
| `phpn make:view <Nom>` | `views/web/Nom.tpl` (HTML) |
| `phpn make:store <Nom>` | `app/Stores/Nom.php` |
| `phpn make:controller <Nom>` | `app/Controllers/Nom.php` (`Admin/User` — ichki namespace) |
| `phpn make:model <Nom>` | `app/Models/Nom.php` |
| `phpn run [fayl.php] [args]` | Kompilyatsiya va ishga tushirish (fayl berilmasa — `main.php`) |
| `phpn build [fayl.php] -o <nom>` | Binary yaratish |
| `phpn dev [fayl.php]` | Fayl o'zgarsa qayta yig'ish, holatni saqlab qayta ishga tushirish → [Hot reload](vositalar/hot-reload.md) |
| `phpn apk <fayl> -o app.apk` | Imzolangan Android APK |
| `phpn aab <fayl> -o app.aab` | Google Play uchun App Bundle |
| `phpn check <fayl> [--format=json]` | Faqat tekshirish (muharrirlar uchun JSON) |
| `phpn emit-c <fayl>` | Generatsiya qilingan C kod |
| `phpn emit-php <shablon.tpl>` | Shablon qanday PHP'ga aylanishi |
| `phpn init [nom]` | `phpn.json` yaratish |
| `phpn install` | Bog'liqliklarni `vendor/`ga o'rnatish |

## `build` / `run` parametrlari

| Parametr | Qiymatlar |
|---|---|
| `--target` | `native` (standart), `android-arm64`, `windows-x64` |
| `--ui` | `x11`, `headless`, `win32`, `cocoa` |
| `-O0` … `-O3` | C optimizatsiya darajasi |
| `--cc` | C kompilyator |
| `-v` | Bajarilgan buyruqlarni ko'rsatish |

`run --target android-arm64` qemu-aarch64 orqali, `run --target windows-x64` wine orqali ishga tushiradi.

## `apk` / `aab` parametrlari

| Parametr | Misol |
|---|---|
| `--name` | `"Vazifalar"` |
| `--package` | `uz.misol.vazifalar` |
| `--icon` | `icon.png` |
| `--version-code`, `--version-name` | `3`, `1.2` |
| `--permission` | `CAMERA` (bir necha marta) |
| `--keystore`, `--alias` | `release.jks`, `upload` (parollar: `PHPN_KS_PASS`, `PHPN_KEY_PASS`) |

## Muhit o'zgaruvchilari

| O'zgaruvchi | Vazifasi |
|---|---|
| `CC`, `CFLAGS` | C kompilyator va flaglar |
| `PHPN_CACHE` | Runtime keshi (standart `~/.cache/phpn`) |
| `PHPN_KEEP_C=1` | Generatsiya qilingan `.c` faylni saqlash |
| `PHPN_TLS=mbedtls` | Native'da curl o'rniga mbedTLS → [TLS](tarmoq/tls.md) |
| `PHPN_CA_FILE` | CA sertifikatlar fayli |
| `PHPN_GC_STRESS=N`, `PHPN_GC_DEBUG=1` | GC sinov rejimi / statistika |
| `PHPN_UI_SCALE`, `PHPN_UI_SCRIPT`, `PHPN_UI_FONT` | UI masshtabi, headless skript, shrift |
| `PHPN_COLOR=1`, `NO_COLOR` | Xato chiqishi ranglari |
