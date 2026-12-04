# Shablonlar (.tpl)

`.tpl` — ekran tuzilishi: vidjetlar daraxti. Shablonlar `views/` papkasida turadi:
`views/pages` (sahifalar), `views/components` (komponentlar), `views/web` (HTML, server uchun → [Server](../server/server.md#html-shablonlar)).
Mantiq — oddiy PHP: `{script}` ichida yoki `app/` dagi klasslarda.

Har hodisadan keyin daraxt holatdan qayta quriladi, vidjetlar joyi (yoki `key`) bo'yicha qayta ishlatiladi — fokus,
aylantirish va animatsiya saqlanadi. Shablon qanday PHP'ga aylanishini ko'rish: `phpn emit-php views/pages/Bosh.tpl`.

Sahifa marshrutga `main.php` da ulanadi: `$app->route('/vazifa/{id}', 'pages/Tafsilot')` → [Loyiha](../loyiha.md#mainphp).

## Sintaksis

| Shablon | Ma'nosi |
|---|---|
| `{tag attr=qiymat bayroq}…{/tag}` | kichik harf — vidjet, `PascalCase` — komponent |
| `attr=$x`, `attr="matn {$x}"`, `attr=so'z` | ifoda / satr; `{script}` funksiyasi nomi → chaqiriladi |
| `click={go('/x')}`, `change={$s->ol($value)}` | harakat (lazy); `$value` — vidjet uzatgan qiymat |
| `bind=$x` | ikki tomonlama bog'lash |
| `{$x}`, `{$x\|upper}`, `{$n\|plural:'ta'}` | chiqarish va modifikatorlar |
| `$x.kalit`, `$v@index`, `@first`, `@last`, `@total` | massiv elementi, sikl ma'lumoti |
| `{if}{elseif}{else}{/if}` | shart |
| `{foreach $a as $v}…{foreachelse}…{/foreach}` | sikl |
| `{list $a as $v}…{empty}…{/list}` | virtual ro'yxat |
| `{await $s->yukla() as $r}{loading}…{/loading}{error as $e}…{/error}…{/await}` | asinxron ma'lumot |
| `{$x = …}` | o'zgaruvchi |
| `{* izoh *}` | izoh |

## Komponent

`views/components/VazifaKarta.tpl`:

```smarty
{props Vazifa $v, ?callable $bosildi = null}
{use VazifaStore as $vs}
{state $ochiq = false}

{card tap={go("/vazifa/{$v->id}")}}
    {checkbox value=$v->tayyor change={$vs->belgila($v->id, $value)}}
    {text grow strike=$v->tayyor}{$v->matn}{/text}
    {slot}
{/card}
```

| E'lon | Vazifasi |
|---|---|
| `{props Tur $x, ?callable $f = null}` | tashqaridan keladigan qiymatlar (tipli) |
| `{state $a = ''}` | komponentning o'z holati |
| `{use Store as $s}` | `main.php` da `$app->provide(new Store())` qilingan store |
| `{slot}` | chaqiruvchi ichiga yozgan kontent |
| `{script}…{/script}` | PHP metodlar; props, state va store'lar `$nom` bilan, boshqa metodlar `nom()` bilan chaqiriladi |

Chaqirish: `{VazifaKarta v=$v}…{/VazifaKarta}`.

Shablonda `app/` klasslari qisqa nomi bilan ishlatiladi (`Vazifa`, `Vazifa::USTUVORLIK`) — `use` avtomatik qo'shiladi.

## {script}

Oddiy PHP: komponent klassining metodlari.

```smarty
{use VazifaStore as $vs}
{state $matn = '', $xato = ''}

{input bind=$matn enter=qosh}
{if $xato}{text color=danger}{$xato}{/text}{/if}

{script}
function qosh(): void
{
    if (mb_strlen($matn) < 2) {
        $xato = 'Juda qisqa';
        return;
    }
    $vs->qosh($matn);
    $matn = $xato = '';
}
{/script}
```

`$matn` → `$this->matn`, `$vs` → `$this->vs`, `qosh()` → `$this->qosh()` avtomatik. Kattaroq mantiq store yoki
`app/` klassiga chiqariladi.

## Modifikatorlar

Standart: `escape upper lower capitalize truncate default date_format nl2br strip_tags replace cat
string_format number_format json trim count length join raw first last round spacify wordwrap indent
regex_replace count_words`.

phpn qo'shimchalari:

| Modifikator | Misol | Natija |
|---|---|---|
| `ago` | `{$v->vaqt\|ago}` | `5 daqiqa oldin` |
| `money` | `{$narx\|money}` | `12 500 so'm` |
| `plural` | `{$n\|plural:'ta vazifa'}` | `3 ta vazifa` |
| `percent` | `{$x\|percent}` | `45%` |
| `t` | `{'menu.bosh'\|t}` | tarjima → [i18n](i18n.md) |
| `date` | `{$ts\|date:'long'}` | joriy tilda sana |
| `number` | `{$x\|number:2}` | joriy tilda son |

Noma'lum modifikator PHP funksiyasi sifatida chaqiriladi: `{$s|md5}`.

## Global funksiyalar

| Funksiya | Vazifasi |
|---|---|
| `go('/yol')`, `back()` | navigatsiya → [Navigatsiya](navigatsiya.md) |
| `toast('…')` | qisqa xabar |
| `$app->dark`, `$app->locale` | tungi rejim, til (bog'lash mumkin) |
| `reload()` | qayta chizish |
| `form(...)` | forma → [Formalar](formalar.md) |
| `t()`, `locale()` | tarjima → [i18n](i18n.md) |
| `http()`, `ws()` | tarmoq → [HTTP](../tarmoq/http.md) |
| `db()` | SQLite → [Ma'lumotlar bazasi](../server/db.md) |
