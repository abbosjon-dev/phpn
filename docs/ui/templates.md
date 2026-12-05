# Templates (.tpl)

A `.tpl` file describes screen structure as a widget tree. Templates live in `views/`:
`views/pages` (pages), `views/components` (components), `views/web` (HTML for the server → [Server](../server/server.md#html-templates)).
Logic is plain PHP: inside `{script}` or in classes under `app/`.

After every event the tree is rebuilt from state; widgets are reused by position (or by `key`), so focus,
scroll position and animations are preserved. To see the PHP a template compiles to: `phpn emit-php views/pages/Home.tpl`.

A page is bound to a route in `main.php`: `$app->route('/task/{id}', 'pages/Detail')` → [Project](../project.md#mainphp).

## Syntax

| Template | Meaning |
|---|---|
| `{tag attr=value flag}…{/tag}` | lowercase — widget, `PascalCase` — component |
| `attr=$x`, `attr="text {$x}"`, `attr=word` | expression / string; in an event attribute, the name of a `{script}` function → that function ([rules](#attribute-values)) |
| `click={go('/x')}`, `change={$s->set($value)}` | action (lazy); `$value` is the value passed by the widget |
| `bind=$x` | two-way binding |
| `{$x}`, `{$x\|upper}`, `{$n\|plural:'item':'items'}` | output and modifiers |
| `$x.key`, `$v@index`, `@first`, `@last`, `@total` | array element, loop info |
| `{if}{elseif}{else}{/if}` | condition |
| `{foreach $a as $v}…{foreachelse}…{/foreach}` | loop |
| `{list $a as $v}…{empty}…{/list}` | virtual list |
| `{await $s->load() as $r}{loading}…{/loading}{error as $e}…{/error}…{/await}` | async data |
| `{$x = …}` | variable |
| `{* comment *}` | comment |

### Attribute values

| Value | Meaning |
|---|---|
| `$x`, `$x->y`, `f()`, `Cls::X`, `(…)`, `"…"`, `12`, `true` | PHP expression |
| `{…}` | action: a closure, run when the widget fires (`$value` — the value it passes) |
| bare word: `icon=search`, `name=title`, `color=primary` | the string `"search"` — even when the `{script}` has a function `search()` |
| bare word in an event attribute (`click`, `tap`, `hold`, `swipe`, `change`, `enter`, `blur`, `close`, `refresh`, `on_*`) or in a component prop typed `callable` / `Closure` | the `{script}` function of that name: `enter=add`, `refresh=reload` (a string if there is none) |
| bare word without `=`: `{text grow}` | a flag (`true`) |

## Components

`views/components/TaskCard.tpl`:

```smarty
{props Task $task, bool $compact = false}
{use TaskStore as $store}
{state $open = false}

{card row gap=12 tap={go("/task/{$task->id}")} swipe={$store->remove($task->id)}}
    {checkbox value=$task->done change={$store->toggle($task->id)}}
    {text grow strike=$task->done}{$task->title}{/text}
    {slot}
{/card}
```

| Declaration | Purpose |
|---|---|
| `{props Type $x, bool $flag = false}` | values passed in from outside (typed) |
| `{state $a = ''}` | the component's own state |
| `{use Store as $s}` | a store registered in `main.php` with `$app->provide(new Store())` |
| `{slot}` | content the caller wrote inside the tag |
| `{script}…{/script}` | PHP methods; props, state and stores are accessed as `$name`, other methods are called as `name()` |

Usage: `{TaskCard task=$t}…{/TaskCard}`.

Classes from `app/` are used in templates by their short name (`Task`, `Task::PRIORITIES`) — the `use` is added automatically.

## {script}

Plain PHP: methods of the component class.

```smarty
{use TaskStore as $store}
{state $title = '', $error = ''}

{input bind=$title enter=add}
{if $error}{text color=danger}{$error}{/text}{/if}

{script}
function add(): void
{
    if (mb_strlen($title) < 2) {
        $error = 'Too short';
        return;
    }
    $store->add(['title' => $title]);
    $title = $error = '';
}
{/script}
```

`$title` → `$this->title`, `$store` → `$this->store`, `add()` → `$this->add()` automatically. Larger logic belongs in a store or
a class in `app/`.

## Modifiers

Standard: `escape upper lower capitalize truncate default date_format nl2br strip_tags replace cat
string_format number_format json trim count length join raw first last round spacify wordwrap indent
regex_replace count_words`.

phpn additions:

| Modifier | Example | Result |
|---|---|---|
| `ago` | `{$task->created\|ago}` | `5 minutes ago` |
| `money` | `{$price\|money:'$'}` | `$12 500` |
| `plural` | `{$n\|plural:'task':'tasks'}` | `3 tasks` |
| `percent` | `{$x\|percent}` | `45%` |
| `t` | `{'menu.home'\|t}` | translation → [i18n](i18n.md) |
| `date` | `{$ts\|date:'long'}` | date in the current locale |
| `number` | `{$x\|number:2}` | number in the current locale |

An unknown modifier is called as a PHP function: `{$s|md5}`.

## Global functions

| Function | Purpose |
|---|---|
| `go('/path')`, `back()` | navigation → [Navigation](navigation.md) |
| `toast('…')` | short message |
| `$app->dark`, `$app->locale` | dark mode, locale (bindable) |
| `reload()` | redraw |
| `form(...)` | form → [Forms](forms.md) |
| `t()`, `locale()` | translation → [i18n](i18n.md) |
| `http()`, `ws()` | network → [HTTP](../network/http.md) |
| `db()` | SQLite → [Database](../server/database.md) |
