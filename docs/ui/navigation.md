# Navigation and animation

## Routes

```php
// main.php
$app = new App(title: 'Tasks', transition: 'slide');
$app->route('/', 'pages/Home');
$app->route('/task/{id}', 'pages/Detail');
$app->route('/settings', 'pages/Settings');
$app->run();
```

`{id}` is passed to the page's `{props int $id}` (converted according to its type).

| Function | Purpose |
|---|---|
| `go('/task/5')` | open a new page (push onto the stack) |
| `back()` | go back; the Android back button does this automatically |
| `$app->replace('/login')` | replace the current page (no way back) |
| `$app->tab('/profile')` | switch tab: every tab keeps its own page stack (what `nav_item to=` does) |
| `toast('Saved')` | 2.4-second message |

State of pages on the stack (scroll position, `{state}`, forms) is preserved.

## Bottom navigation and tabs

```smarty
{state $section = 'home'}
{scaffold}
    {body}
        {if $section == 'home'}…{else}…{/if}
    {/body}
    {bottom_nav bind=$section}
        {nav_item "Home" icon=home value=home}
        {nav_item "Profile" icon=user to="/profile"}
    {/bottom_nav}
{/scaffold}

{tabs bind=$tab}
    {tab "All"}…{/tab}
    {tab "Done" badge=3}…{/tab}
{/tabs}
```

A `nav_item` with `to="/path"` is a route tab: each such tab keeps its own page stack and page state, and tapping
the current tab again returns to its first page (see [Tab bar](widgets.md#tab-bar)).

## Overlays

```smarty
{state $open = false}
{fab icon=plus click={$open = true}}
{sheet bind=$open title="New task"}…{/sheet}
{dialog bind=$confirm title="Delete?"}…{/dialog}
```

## Animations

| Where | How |
|---|---|
| Page transitions | `new App(transition: 'slide'\|'fade'\|'none')` (300 ms) |
| Lists | `{list … animate}` — new rows slide in |
| Overlays | dialogs and menus fade in and out; sheets slide up and down and follow a drag |
| Tabs | the indicator line slides; the bottom_nav pill grows under the selected icon |
| Switch, checkbox | state transition |
