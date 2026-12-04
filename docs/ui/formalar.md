# Formalar

```smarty
{state $f = form(matn: 'required|min:2|max:200', ustuvorlik: 'in:past,orta,yuqori', muddat: 'date')}

{input form=$f name=matn label="Vazifa"}
{dropdown form=$f name=ustuvorlik options=['past' => 'Past', 'orta' => "O'rta", 'yuqori' => 'Yuqori']}
{date_picker form=$f name=muddat label="Muddat"}
{button primary full click={$f->submit(saqla)}}Qo'shish{/button}

{script}
function saqla(array $d): void
{
    $vs->qosh($d['matn'], $d['ustuvorlik'], $d['muddat']);
}
{/script}
```

`form=$f name=...` vidjetga qiymat, bog'lash va xato matnini beradi. Xato maydondan chiqilganda (blur) yoki
yuborishda ko'rinadi.

## Form API

| Metod | Vazifasi |
|---|---|
| `form(maydon: 'qoidalar', ...)` | yaratish |
| `->fill([...])` | boshlang'ich qiymatlar |
| `->submit(fn, reset: true)` | tekshirish; to'g'ri bo'lsa `fn(data)` va tozalash (`fn` `false` qaytarsa — tozalanmaydi) |
| `->valid()` | hammasini tekshirish, xatolarni ko'rsatish |
| `->data()` | turga keltirilgan qiymatlar |
| `->error('nom')` | maydon xatosi |
| `->serverErrors($e->fields())` | server 422 xatolarini ko'rsatish |
| `->reset()`, `->dirty()` | tozalash, o'zgarganmi |
| `$f->nom` | maydon qiymati |

## Qoidalar

Serverdagi `$r->validate()` bilan bir xil (`validate_rules()`): bitta qoida ikkala tomonda ishlaydi.

| Qoida | Tekshiruv |
|---|---|
| `required`, `accepted` | bo'sh emas / tasdiqlangan |
| `int`, `float`, `bool`, `string` | tur (natija shu turga keltiriladi) |
| `min:N`, `max:N` | uzunlik yoki son qiymati |
| `email`, `url`, `date` (`Y-m-d`) | format |
| `in:a,b,c` | ro'yxatdan |
| `regex:/…/` | naqsh |
| `same:boshqa` | boshqa maydon bilan teng |

## Serverdagi xatolar

```php
try {
    http($url)->post('/api/vazifalar', $d);
} catch (FetchError $e) {
    if ($e->status === 422) {
        $f->serverErrors($e->fields());
    }
}
```
