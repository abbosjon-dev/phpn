# phpn

PHP kodini C orqali **native binary**ga aylantiruvchi kompilyator. Interpretator kerak emas.
Bitta manbadan Linux, Windows, macOS desktop dasturi, Android ilovasi (APK/AAB) va server yig'iladi.

**[Hujjatlar →](docs/index.md)**

![Vazifalar ilovasi](docs/screenshots/vazifalar-v2.png)

## Tez boshlash

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn run examples/salom.php                # konsol dastur
bin/phpn run examples/vazifalar                # UI ilova (main.php)
bin/phpn run examples/vazifalar/server.php     # server (http://localhost:8080)
bin/phpn apk examples/vazifalar/main.php       # Android APK
bin/phpn new mening-ilovam                     # yangi loyiha
```

Talablar: PHP 8.1+, GCC yoki Clang. Batafsil: [O'rnatish](docs/boshlash.md).

## Loyiha

Backend va mantiq — oddiy PHP. Ekranlar — `views/` dagi `.tpl` shablonlar.

```
mening-ilovam/
├── phpn.json          autoload: {"psr-4": {"App\\": "app/"}}
├── main.php           ilova: App, store'lar, marshrutlar
├── server.php         server: marshrutlar -> kontrollerlar
├── app/               Models/, Stores/, Controllers/ (PHP klasslar)
├── views/             pages/, components/ (UI), web/ (HTML)
└── lang/              uz.json, en.json
```

```php
<?php
// main.php

use App\Stores\VazifaStore;
use Phpn\App;

$app = new App(title: 'Vazifalar', theme: Theme(primary: '#7C3AED'));
$app->provide(new VazifaStore());
$app->route('/', 'pages/Bosh');
$app->route('/vazifa/{id}', 'pages/Tafsilot');
$app->run();
```

```php
<?php
// app/Stores/VazifaStore.php

namespace App\Stores;

use Phpn\Store;

class VazifaStore extends Store
{
    public array $vazifalar = [];

    public function __construct()
    {
        db()->table('vazifa', id: 'pk', matn: 'text', tayyor: 'bool = false');
        $this->yukla();
    }

    public function yukla(): void
    {
        $this->vazifalar = db()->vazifa->latest()->all();
    }

    public function qosh(string $matn): void
    {
        db()->vazifa->create(matn: $matn);
        $this->yukla();
    }

    public function ochir(int $id): void
    {
        db()->vazifa->delete($id);
        $this->yukla();
    }
}
```

```smarty
{* views/pages/Bosh.tpl *}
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
function qosh(): void
{
    $vs->qosh($yangi);
    $yangi = '';
}
{/script}
```

```php
<?php
// server.php — kontroller metodlari parametrlari nomi bo'yicha to'ldiriladi ({id}, query, JSON)

use App\Controllers\VazifaController;
use Phpn\Server;

$server = new Server(port: 8080, db: 'vazifalar.db');
$server->get('/api/vazifalar', [VazifaController::class, 'index']);
$server->post('/api/vazifalar', [VazifaController::class, 'store']);
$server->run();
```

Generatorlar: `phpn make:page`, `make:component`, `make:view`, `make:store`, `make:controller`, `make:model`.
To'liq loyiha: [`examples/vazifalar`](examples/vazifalar), tuzilish: [Loyiha](docs/loyiha.md).

![Kod va natija](docs/screenshots/vazifalar-code.png)

## Target'lar

| Target | Buyruq | Natija | Testlar |
|---|---|---|---|
| Linux x86_64 | `phpn build main.php` | ELF | 35/35 (+ GC stress) |
| Android ARM64 | `phpn apk`, `phpn aab` | APK, AAB, statik binary | 31/31 (qemu) |
| Windows x64 | `--target windows-x64` | statik `.exe` | 31/31 (wine) |
| macOS | `phpn build main.php` | Mach-O | CI |
| iOS | — | rejada (Mac va Xcode kerak) | — |
| Web | — | rejada (WebAssembly + canvas) | — |

ARM64/Windows'da 4 ta test faqat native (PostgreSQL/MySQL, `fork`).

## Hujjatlar

| Bo'lim | Sahifalar |
|---|---|
| Boshlash | [O'rnatish](docs/boshlash.md) · [Buyruqlar](docs/cli.md) · [Loyiha tuzilishi](docs/loyiha.md) |
| Til | [PHP qo'llab-quvvatlashi](docs/til/php.md) · [Standart kutubxona](docs/til/stdlib.md) · [Cheklovlar](docs/til/cheklovlar.md) |
| UI | [Shablonlar](docs/ui/tpl.md) · [Vidjetlar](docs/ui/vidjetlar.md) · [Holat](docs/ui/holat.md) · [Formalar](docs/ui/formalar.md) · [Navigatsiya](docs/ui/navigatsiya.md) · [Imo-ishoralar](docs/ui/imo-ishoralar.md) · [i18n](docs/ui/i18n.md) · [Phpn\Ui](docs/ui/phpn-ui.md) |
| Tarmoq | [HTTP klient](docs/tarmoq/http.md) · [Offline navbat](docs/tarmoq/navbat.md) · [WebSocket](docs/tarmoq/websocket.md) · [HTTPS](docs/tarmoq/tls.md) |
| Server | [server.php](docs/server/server.md) · [HTTP server](docs/server/http-server.md) · [Ma'lumotlar bazasi](docs/server/db.md) |
| Platformalar | [Linux](docs/platformalar/linux.md) · [Android](docs/platformalar/android.md) · [Windows](docs/platformalar/windows.md) · [macOS](docs/platformalar/macos.md) |
| Vositalar | [Hot reload](docs/vositalar/hot-reload.md) · [Testlar](docs/vositalar/testlar.md) · [Xatolar](docs/vositalar/xatolar.md) · [Paketlar](docs/vositalar/paketlar.md) · [VS Code va CI](docs/vositalar/muharrir.md) |
| Ichki | [Arxitektura](docs/ichki/arxitektura.md) · [Runtime](docs/ichki/runtime.md) · [Modullar](docs/ichki/modullar.md) |

Sayt sifatida: `pip install mkdocs-material && mkdocs serve`.

## Litsenziya

[Apache 2.0](LICENSE). Uchinchi tomon: `stb_truetype.h`, `stb_image.h`, `stb_image_write.h` (Sean Barrett, public domain / MIT).
