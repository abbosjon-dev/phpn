# WebSocket

## Klient

```php
$ws = ws('ws://192.168.1.5:8080/jonli')
    ->onOpen(fn () => toast('Ulandi'))
    ->on(function ($xabar) {       // JSON bo'lsa massiv, aks holda satr
        toast($xabar['matn']);
        $this->notify();
    });
$ws->send(['tur' => 'salom']);      // massiv → JSON; ulanmagan bo'lsa navbatda turadi
$ws->close();
```

| Xossa / metod | Ma'nosi |
|---|---|
| `connected` | ulanganmi |
| `error` | oxirgi xato matni |
| `retry` | qayta ulanish oralig'i, soniya (standart 2; `0` — o'chirilgan) |
| `ws($url, json: false)` | JSON'ni avtomatik ochmaslik |
| `poll()`, `wait($sec)` | qo'lda tekshirish (UI'siz dasturlarda) |

Bloklamaydi: UI ilovada har kadrda tekshiriladi. Konsol/server dasturda `PhpnLoop::run()` yoki `$ws->wait(1)`.
Uzilsa avtomatik qayta ulanadi; ping'ga pong javob beriladi.

## Server tomoni

```php
// server.php
$server->ws('/jonli');
$server->post('/api/vazifalar', [VazifaController::class, 'store']);
```

```php
// app/Controllers/VazifaController.php
public function store(Request $r): array
{
    $v = db()->vazifa->create($r->validate(matn: 'required'));
    broadcast('/jonli', ['tur' => 'yangi', 'matn' => $v['matn']]);
    return $v;
}
```

`broadcast($path, $data)` — shu yo'lga ulangan barcha mijozlarga yuboradi (massiv → JSON), yuborilganlar sonini qaytaradi.

## Misol: jonli sinxronlash

`examples/vazifalar`: Sozlamalarda "Jonli yangilanish" yoqilsa store serverning `/jonli` kanaliga ulanadi;
boshqa qurilma vazifa qo'shsa — toast chiqadi va ro'yxat sinxronlanadi.

![Jonli yangilanish](../screenshots/jonli.png)

!!! note
    Faqat `ws://`. `wss://` hali yo'q.
