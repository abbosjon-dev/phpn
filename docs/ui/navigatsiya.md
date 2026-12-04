# Navigatsiya va animatsiya

## Marshrutlar

```php
// main.php
$app = new App(title: 'Vazifalar', transition: 'slide');
$app->route('/', 'pages/Bosh');
$app->route('/vazifa/{id}', 'pages/Tafsilot');
$app->route('/sozlamalar', 'pages/Sozlamalar');
$app->run();
```

`{id}` sahifaning `{props int $id}` ga uzatiladi (tur bo'yicha o'giriladi).

| Funksiya | Vazifasi |
|---|---|
| `go('/vazifa/5')` | yangi sahifa (stekka) |
| `back()` | orqaga; Android "orqaga" tugmasi avtomatik |
| `$app->replace('/kirish')` | almashtirish (orqaga qaytilmaydi) |
| `toast('Saqlandi')` | 2.4 soniyalik xabar |

Stekdagi sahifalarning holati (aylantirish, `{state}`, forma) saqlanadi.

## Pastki menyu va tablar

```smarty
{state $bolim = 'bosh'}
{scaffold}
    {body}
        {if $bolim == 'bosh'}…{else}…{/if}
    {/body}
    {bottom_nav bind=$bolim}
        {nav_item "Bosh" icon=home value=bosh}
        {nav_item "Profil" icon=user to="/profil"}
    {/bottom_nav}
{/scaffold}

{tabs bind=$tab}
    {tab "Barchasi"}…{/tab}
    {tab "Bajarilgan" badge=3}…{/tab}
{/tabs}
```

## Overlay'lar

```smarty
{state $ochiq = false}
{fab icon=plus click={$ochiq = true}}
{sheet bind=$ochiq title="Yangi vazifa"}…{/sheet}
{dialog bind=$sorov title="O'chirilsinmi?"}…{/dialog}
```

## Animatsiyalar

| Qayerda | Qanday |
|---|---|
| Sahifa o'tishi | `new App(transition: 'slide'\|'fade'\|'none')` (300 ms) |
| Ro'yxat | `{list … animate}` — yangi qatorlar surilib kiradi |
| Overlay | dialog/sheet/menyu paydo bo'ladi va yo'qoladi |
| Tablar | ko'rsatkich chizig'i suriladi |
| Switch, checkbox | holat o'tishi |
