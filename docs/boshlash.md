# O'rnatish va birinchi dastur

## Talablar

| Nima | Versiya | Qachon kerak |
|---|---|---|
| PHP | 8.1+ | kompilyatorning o'zi uchun |
| GCC yoki Clang | — | har doim |
| libpcre2, libsqlite3, libcurl, cairo/X11 | dev paketlari | `preg_*`, PDO, HTTPS, Linux UI |
| Android NDK r27, SDK 34, JDK | — | Android ([batafsil](platformalar/android.md)) |
| mingw-w64, wine | — | Windows ([batafsil](platformalar/windows.md)) |

Debian/Ubuntu:

```bash
apt install php-cli gcc libpcre2-dev libsqlite3-dev libcurl4-openssl-dev libcairo2-dev libx11-dev
```

## Konsol dastur

```php
<?php
$ism = $argv[1] ?? 'dunyo';
echo "Salom, $ism!\n";
```

```bash
bin/phpn run salom.php Ali        # kompilyatsiya + ishga tushirish
bin/phpn build salom.php -o salom # binary
./salom Ali
```

## UI ilova

`main.tpl`:

```smarty
{app title="Hisoblagich"}
    {route "/" page=Bosh}
{/app}
```

`pages/Bosh.tpl`:

```smarty
{state $n = 0}
{scaffold}
    {appbar title="Hisoblagich"}
    {body}
        {center}{title}{$n}{/title}{/center}
        {button primary full click={$n++}}+1{/button}
    {/body}
{/scaffold}
```

```bash
bin/phpn run main.tpl       # desktop oyna
bin/phpn dev main.tpl       # hot reload bilan
bin/phpn apk main.tpl       # Android APK
```

## Keyingi

- [Loyiha tuzilishi](loyiha.md) — to'liq ilova qanday tashkil qilinadi
- [Shablonlar](ui/tpl.md) — `.tpl` sintaksisi
- [Buyruqlar](cli.md)
