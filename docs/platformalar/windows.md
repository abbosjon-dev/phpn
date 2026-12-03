# Windows

Linux'dan cross-kompilyatsiya. Natija — statik `.exe` (DLL'siz); UI — Win32.

```bash
apt install gcc-mingw-w64-x86-64 wine64
bin/phpn build --target windows-x64 main.tpl -o ilova   # -> ilova.exe
bin/phpn run --target windows-x64 app.php               # wine orqali
```

## Kutubxonalar (ixtiyoriy)

```bash
PHPN_TARGET=windows-x64 tools/build-pcre2-android.sh pcre2-10.44
PHPN_TARGET=windows-x64 tools/build-sqlite-android.sh sqlite-amalgamation-3460100
PHPN_TARGET=windows-x64 tools/build-mbedtls.sh mbedtls-3.6.2
```

## Port tafsilotlari

| Soha | Yechim |
|---|---|
| Generatorlar | Win64 ABI kontekst almashtirish (rdi/rsi, xmm6–15 saqlanadi) |
| Socketlar | winsock (overlapped'siz, CRT `FILE` bilan ishlaydi) |
| POSIX | `compat_win.h`: realpath, fnmatch, memmem, setenv, gmtime_r |
| SQLite | `FILE_SHARE_DELETE` — ochiq faylni o'chirish mumkin |
| HTTPS | mbedTLS + Windows `ROOT` sertifikatlar ombori |
| Temp | `sys_get_temp_dir()` → `%TEMP%` |

## Mavjud emas

`pcntl_fork` (`-1` qaytaradi) — server bitta jarayonda. `curl_*`, PostgreSQL, MySQL.
