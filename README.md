# phpn

PHP sintaksisidagi kodni C orqali **native binary**ga aylantiruvchi kompilyator. Interpretator kerak emas.
Bitta manbadan Linux, Windows, macOS desktop dasturi, Android ilovasi (APK/AAB) va server yig'iladi.

**[Hujjatlar →](docs/index.md)**

![Vazifalar ilovasi](docs/screenshots/vazifalar-v2.png)

## Tez boshlash

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn run examples/salom.php              # konsol dastur
bin/phpn run examples/vazifalar/main.tpl     # UI ilova
bin/phpn run examples/vazifalar/server.tpl   # server (http://localhost:8080)
bin/phpn apk examples/vazifalar/main.tpl     # Android APK
```

Talablar: PHP 8.1+, GCC yoki Clang. Batafsil: [O'rnatish](docs/boshlash.md).

## Misol

```smarty
{* pages/Bosh.tpl *}
{use VazifaStore as $vs}
{state $yangi = ''}

{scaffold}
    {appbar title=t('ilova')}
    {body}
        {input bind=$yangi hint=t('nima') enter=qosh}
        {list $vs->vazifalar as $v refresh={$vs->yukla()}}
            {card swipe={$vs->ochir($v.id)}}{text}{$v.matn}{/text}{/card}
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

```php
// stores/VazifaStore.phpn
class VazifaStore extends Store {
    state array $vazifalar = []

    fn __construct() {
        db()->table('vazifa', id: 'pk', matn: 'text', tayyor: 'bool = false')
        $this->yukla()
    }
    fn yukla() => $this->vazifalar = db()->vazifa->latest()->all()
    fn qosh(string $matn) => db()->vazifa->create(matn: $matn) && $this->yukla()
    fn ochir(int $id) => db()->vazifa->delete($id) && $this->yukla()
}
```

Kirish fayli `main.tpl`: `{app}{provide VazifaStore}{route "/" page=Bosh}{/app}`, tarjimalar — `lang/uz.json`.
To'liq loyiha: [`examples/vazifalar`](examples/vazifalar).

## Target'lar

| Target | Buyruq | Natija | Testlar |
|---|---|---|---|
| Linux x86_64 | `phpn build app.php` | ELF | 36/36 (+ GC stress) |
| Android ARM64 | `phpn apk`, `phpn aab` | APK, AAB, statik binary | 32/32 (qemu) |
| Windows x64 | `--target windows-x64` | statik `.exe` | 32/32 (wine) |
| macOS | `phpn build app.php` | Mach-O | CI |

ARM64/Windows'da 4 ta test faqat native (PostgreSQL/MySQL, `fork`).

## Hujjatlar

| Bo'lim | Sahifalar |
|---|---|
| Boshlash | [O'rnatish](docs/boshlash.md) · [Buyruqlar](docs/cli.md) · [Loyiha tuzilishi](docs/loyiha.md) |
| Til | [PHP qo'llab-quvvatlashi](docs/til/php.md) · [.phpn dialekti](docs/til/phpn.md) · [Standart kutubxona](docs/til/stdlib.md) · [Cheklovlar](docs/til/cheklovlar.md) |
| UI | [Shablonlar](docs/ui/tpl.md) · [Vidjetlar](docs/ui/vidjetlar.md) · [Holat](docs/ui/holat.md) · [Formalar](docs/ui/formalar.md) · [Navigatsiya](docs/ui/navigatsiya.md) · [Imo-ishoralar](docs/ui/imo-ishoralar.md) · [i18n](docs/ui/i18n.md) · [Phpn\Ui](docs/ui/phpn-ui.md) |
| Tarmoq | [HTTP klient](docs/tarmoq/http.md) · [Offline navbat](docs/tarmoq/navbat.md) · [WebSocket](docs/tarmoq/websocket.md) · [HTTPS](docs/tarmoq/tls.md) |
| Server | [server.tpl](docs/server/server-tpl.md) · [HTTP server](docs/server/http-server.md) · [Ma'lumotlar bazasi](docs/server/db.md) |
| Platformalar | [Linux](docs/platformalar/linux.md) · [Android](docs/platformalar/android.md) · [Windows](docs/platformalar/windows.md) · [macOS](docs/platformalar/macos.md) |
| Vositalar | [Hot reload](docs/vositalar/hot-reload.md) · [Testlar](docs/vositalar/testlar.md) · [Xatolar](docs/vositalar/xatolar.md) · [Paketlar](docs/vositalar/paketlar.md) · [VS Code va CI](docs/vositalar/muharrir.md) |
| Ichki | [Arxitektura](docs/ichki/arxitektura.md) · [Runtime](docs/ichki/runtime.md) · [Modullar](docs/ichki/modullar.md) |

Sayt sifatida: `pip install mkdocs-material && mkdocs serve`.

## Litsenziya

[Apache 2.0](LICENSE). Uchinchi tomon: `stb_truetype.h`, `stb_image.h`, `stb_image_write.h` (Sean Barrett, public domain / MIT).
