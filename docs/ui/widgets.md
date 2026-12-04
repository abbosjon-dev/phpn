# Widgets

![Widgets](../screenshots/widgets.png)

Flags are written without a value: `{button primary full}`. Every widget accepts `key`, `grow`, `width`, `height`.

## Layout

| Widget | Attributes |
|---|---|
| `scaffold` | page frame: slots for `appbar`, `body`, `fab`, `bottom_nav` |
| `appbar` | `title`, `back`; may contain `icon_button`s |
| `body` | `pad`, `gap`; scrollable |
| `row`, `column` | `gap`, `pad`, `align`, `justify`, `bg`, `border`, `radius` |
| `center`, `spacer` (`size`), `divider` (`space`) | positioning |
| `card` | `tap`, `hold`, `swipe`, `row`, `pad`, `radius`, `bg` |
| `scroll` | `gap`, `pad`, `height`, `refresh` |
| `grid` | `min` (column width) or `cols`, `gap`, `pad` |

## Text and images

| Widget | Attributes |
|---|---|
| `text` | `size`, `bold`, `muted`, `upper`, `strike`, `wrap`, `align`, `color`, `tap` |
| `title` | `size` |
| `icon` | `name`, `size`, `color`, `muted` |
| `image` | `src`, `width`, `height`, `radius`, `fit` (`cover|contain|fill`) |
| `image_card` | `"Title"`, `src`, `subtitle`, `ratio`, `badge`, `radius`, `tap` |
| `empty_state` | `icon`, `title`, `text` |
| `progress` (`value` 0..1), `spinner` (`size`) | status |

## Controls

| Widget | Attributes |
|---|---|
| `button` | `icon`, `primary`, `danger`, `ghost`, `small`, `full`, `disabled`, `click` |
| `icon_button` | `icon`, `primary`, `ghost`, `size`, `click` |
| `fab` | `icon`, `click` |
| `input` | `bind`, `label`, `hint`, `password`, `full`, `enter`, `change`, `blur`, `disabled`, `form`/`name` |
| `checkbox`, `toggle` | `bind`, `label`, `change`, `disabled` |
| `segmented` | `bind`, `options` (`['k' => 'Text']`), `change` |
| `dropdown` | `bind`, `options`, `label`, `hint`, `form`/`name` |
| `date_picker` | `bind`, `label`, `form`/`name` (value is `Y-m-d`) |

## Lists

```smarty
{list $store->visible() as $t gap=10 animate refresh=reload}
    {TaskCard task=$t}
{empty}
    {empty_state icon=check title="All done!"}
{/list}
```

Virtual: only visible rows are built (10,000 rows are no problem). `animate` slides new rows in,
`refresh` enables pull-to-refresh ([Gestures](gestures.md)), `row_height` sets a fixed row height.

## Overlays and sections

| Widget | Attributes |
|---|---|
| `dialog` | `"Title"`/`title`, `bind` (open/closed), `width`, `persistent`, `close` |
| `sheet` | bottom sheet: `title`, `bind` |
| `tabs` + `tab` | `bind`; `tab "Name" icon=… badge=3` |
| `bottom_nav` + `nav_item` | `bind`; `nav_item "Name" icon=home value=home` or `to="/path"` |

Overlays close on an outside tap, Escape or the Android back button (unless `persistent`).

## Icons

Drawn from vector strokes: `plus close check back chevron-left chevron-right chevron-up chevron-down menu search
trash settings edit moon sun user list info home calendar grid star heart more`.

## Theme

```php
// main.php
$app = new App(title: 'Tasks', theme: Theme(primary: '#7C3AED', radius: 14));
```

Dark mode: `{toggle bind=$app->dark}`. Colors are taken from the current palette at draw time.
