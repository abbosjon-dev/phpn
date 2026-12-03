# Holat va store

## Komponent holati

```smarty
{state $n = 0}
{button click={$n++}}{$n}{/button}
```

`{state}` komponentga tegishli; sahifadan chiqib qaytilganda (stekda turgan bo'lsa) saqlanadi.

## Store

Bir necha sahifa bo'lishadigan holat. Flutter'dagi `ChangeNotifier` + `Provider` kabi.

```php
// stores/SavatStore.phpn
class SavatStore extends Store {
    state array $mahsulotlar = []

    fn qosh(array $m) => $this->mahsulotlar[] = $m
    fn jami(): float => array_sum(array_column($this->mahsulotlar, 'narx'))
}
```

```smarty
{* main.tpl *}
{app}
    {provide SavatStore}
    {route "/" page=Bosh}
{/app}

{* pages/Bosh.tpl *}
{use SavatStore as $savat}
{text}{$savat->jami()|money}{/text}
```

Har hodisa (bosish, matn kiritish) dan keyin ekran qayta quriladi — `notify()` shart emas. Faqat taymer, tarmoq yoki
WebSocket javobidan keyin `$this->notify()` chaqiriladi.

## Asinxron ma'lumot

```smarty
{await $api->mahsulotlar() as $list}
    {loading}{spinner}{/loading}
    {error as $e}
        {text}{$e->getMessage()}{/text}
        {button click={reload()}}Qayta urinish{/button}
    {/error}
    {foreach $list as $m}{text}{$m.nom}{/text}{/foreach}
{/await}
```

Vazifa birinchi kadr chizilgandan keyin bajariladi; `reload()` barcha `{await}`larni qayta ishga tushiradi.

## Global holat

| Xossa | Vazifasi |
|---|---|
| `$app->dark` | tungi rejim (`{toggle bind=$app->dark}`) |
| `$app->locale` | til (`{segmented bind=$app->locale ...}`) → [i18n](i18n.md) |
