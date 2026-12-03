# Shablonlar (.tpl)

`.tpl` — UI, server marshrutlari va HTML sahifalar uchun belgilash (markup) fayli. Mantiq `{script}` ichida PHP'da
yoziladi. Har hodisadan keyin daraxt holatdan qayta quriladi, vidjetlar joyi (yoki `key`) bo'yicha qayta ishlatiladi — fokus, aylantirish va
animatsiya saqlanadi. Natijani ko'rish: `phpn emit-php fayl.tpl`.

## Ilova kirishi

```smarty
{app title="Vazifalar" theme=mavzu() transition=slide}
    {provide VazifaStore}
    {route "/"            page=Bosh}
    {route "/vazifa/{id}" page=Tafsilot}   {* {props int $id} ga uzatiladi *}
{/app}
```

`{app}` atributlari: `title`, `width`, `height`, `theme`, `version`, `locale`, `transition` (`slide|fade|none`).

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

`components/VazifaKarta.tpl`:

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
| `{use Store as $s}` | `{provide}` qilingan store |
| `{slot}` | chaqiruvchi ichiga yozgan kontent |
| `{script}…{/script}` | `.phpn` funksiyalari; `$state` va `$props` o'zgaruvchi sifatida ko'rinadi |

Chaqirish: `{VazifaKarta v=$v}…{/VazifaKarta}`.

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
