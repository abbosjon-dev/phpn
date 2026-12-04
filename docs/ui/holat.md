# Holat va store

## Komponent holati

```smarty
{state $n = 0}
{button click={$n++}}{$n}{/button}
```

`{state}` komponentga tegishli; sahifadan chiqib qaytilganda (stekda turgan bo'lsa) saqlanadi.

## Store

Bir necha sahifa bo'lishadigan holat — oddiy PHP klass, `Phpn\Store` dan meros.

```php
<?php
// app/Stores/SavatStore.php

namespace App\Stores;

use Phpn\Store;

class SavatStore extends Store
{
    public array $mahsulotlar = [];

    public function qosh(array $m): void
    {
        $this->mahsulotlar[] = $m;
    }

    public function jami(): float
    {
        return array_sum(array_column($this->mahsulotlar, 'narx'));
    }
}
```

```php
// main.php
$app->provide(new SavatStore());
```

```smarty
{* views/pages/Bosh.tpl *}
{use SavatStore as $savat}
{text}{$savat->jami()|money}{/text}
```

Store public xossalari — kuzatiladigan holat: `phpn dev` qayta yuklanganda ham saqlanadi.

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
