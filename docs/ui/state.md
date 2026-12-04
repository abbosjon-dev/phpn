# State and stores

## Component state

```smarty
{state $n = 0}
{button click={$n++}}{$n}{/button}
```

`{state}` belongs to the component; it survives navigating away and back (while the page is on the stack).

## Stores

State shared by several pages is a plain PHP class that extends `Phpn\Store`.

```php
<?php
// app/Stores/CartStore.php

namespace App\Stores;

use Phpn\Store;

class CartStore extends Store
{
    public array $products = [];

    public function add(array $p): void
    {
        $this->products[] = $p;
    }

    public function total(): float
    {
        return array_sum(array_column($this->products, 'price'));
    }
}
```

```php
// main.php
$app->provide(new CartStore());
```

```smarty
{* views/pages/Home.tpl *}
{use CartStore as $cart}
{text}{$cart->total()|money:'$'}{/text}
```

Public store properties are observed state: they are also preserved when `phpn dev` reloads.

The screen is rebuilt after every event (tap, text input), so `notify()` is not needed there. Call `$this->notify()` only after a
timer, network or WebSocket response.

Network calls from a store should not block the screen: use `http()->async()` and update the store in its callbacks
(they run from the UI loop, so the change is drawn right away):

```php
public function load(): void
{
    $this->loading = true;
    http()->async()->get('/api/tasks')
        ->then(fn (array $data) => $this->tasks = $data)
        ->finally(fn () => $this->loading = false);
}
```

→ [Async requests](../network/http.md#async-requests)

## Async data

```smarty
{await $api->products() as $list}
    {loading}{spinner}{/loading}
    {error as $e}
        {text}{$e->getMessage()}{/text}
        {button click={reload()}}Retry{/button}
    {/error}
    {foreach $list as $p}{text}{$p.name}{/text}{/foreach}
{/await}
```

The task runs after the first frame is drawn; `reload()` restarts all `{await}` blocks.

## Global state

| Property | Purpose |
|---|---|
| `$app->dark` | dark mode (`{toggle bind=$app->dark}`) |
| `$app->locale` | locale (`{segmented bind=$app->locale ...}`) → [i18n](i18n.md) |
