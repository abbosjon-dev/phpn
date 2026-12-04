# Loyiha tuzilishi

`phpn new <nom>` quyidagini yaratadi. To'liq misol: [`examples/vazifalar`](https://github.com/abbosjon-dev/phpn/tree/main/examples/vazifalar).

```
vazifalar/
├── phpn.json                 nomi, autoload: {"psr-4": {"App\\": "app/"}}
├── main.php                  ilova: App, store'lar, marshrutlar
├── server.php                server: marshrutlar -> kontrollerlar
├── app/
│   ├── Models/Vazifa.php
│   ├── Stores/VazifaStore.php
│   └── Controllers/VazifaController.php
├── views/
│   ├── pages/Bosh.tpl        sahifalar (marshrutga ulanadi)
│   ├── components/VazifaKarta.tpl
│   └── web/Bosh.tpl          HTML (server)
└── lang/uz.json, en.json     tarjimalar
```

| Papka / fayl | Nima | Batafsil |
|---|---|---|
| `main.php` | Ilova kirishi — oddiy PHP | [pastda](#mainphp) |
| `server.php` | Server kirishi — oddiy PHP | [Server](server/server.md) |
| `app/` | Klasslar, `App\` namespace, PSR-4 bo'yicha avtomatik topiladi | [Holat](ui/holat.md) |
| `views/pages`, `views/components` | UI shablonlar | [Shablonlar](ui/tpl.md) |
| `views/web` | HTML shablonlar | [Server](server/server.md#html-shablonlar) |
| `lang/*.json` | Tarjimalar | [i18n](ui/i18n.md) |

## main.php

```php
<?php

use App\Stores\VazifaStore;
use Phpn\App;

$app = new App(title: 'Vazifalar', width: 420, height: 760, theme: Theme(primary: '#7C3AED', radius: 14));

$app->provide(new VazifaStore());              // shablonlarda: {use VazifaStore as $vs}

$app->route('/', 'pages/Bosh');                // views/pages/Bosh.tpl
$app->route('/vazifa/{id}', 'pages/Tafsilot'); // {id} -> sahifaning {props int $id}
$app->route('/sozlamalar', 'Sozlamalar');      // qisqa nom ham bo'ladi

$app->run();
```

| `new App(...)` parametri | Standart |
|---|---|
| `title` | `'phpn'` |
| `width`, `height` | `420`, `760` (desktop oyna; Android'da to'liq ekran) |
| `theme`, `darkTheme` | `Theme(...)`; tungi variant avtomatik |
| `locale` | `'uz'` |
| `transition` | `slide` \| `fade` \| `none` |
| `version` | `'1.0'` |

## Nom bo'yicha topish

| Yozilishi | Topiladi |
|---|---|
| `new VazifaStore()` (`use App\Stores\VazifaStore`) | `app/Stores/VazifaStore.php` (PSR-4) |
| `{use VazifaStore as $vs}` shablonda | `app/` dagi shu nomli klass |
| `Vazifa::USTUVORLIK` shablonda | `app/Models/Vazifa.php` — `use` yozish shart emas |
| `{VazifaKarta v=$v}` | `views/components/VazifaKarta.tpl` |
| `'pages/Bosh'` yoki `'Bosh'` marshrutda | `views/pages/Bosh.tpl` |
| `view('web/Bosh', [...])` kontrollerda | `views/web/Bosh.tpl` |

`require` kerak emas. Faqat ishlatilgan narsa binary'ga kiradi: server yig'ilganda UI kodi va X11 qo'shilmaydi.

## Generatorlar

```bash
phpn make:page Profil             # views/pages/Profil.tpl
phpn make:component Avatar        # views/components/Avatar.tpl
phpn make:view Narxlar            # views/web/Narxlar.tpl
phpn make:store Savat             # app/Stores/Savat.php
phpn make:controller Admin/User   # app/Controllers/Admin/User.php  (App\Controllers\Admin)
phpn make:model Mahsulot          # app/Models/Mahsulot.php
```

## Yig'ish

```bash
phpn run                 # main.php
phpn dev                 # hot reload
phpn run server.php      # server
phpn apk main.php        # Android
phpn build --target windows-x64 main.php
```

![Kod va natija](screenshots/vazifalar-code.png)
