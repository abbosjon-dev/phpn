# Widgets

![Widgets](../screenshots/widgets.png)

Every widget on one screen: the [widget gallery](#widget-gallery) example (`examples/gallery`).

Flags are written without a value: `{button primary full}`. Every widget accepts `key`, `grow`, `width`, `height`,
`label` (the name screen readers announce, see [Accessibility](accessibility.md)) and `dir` (`rtl` / `ltr`, see
[Right to left](rtl.md)).

Their look can also come from a stylesheet: `styles.php` maps selectors (`card.task`, `.meta`, `row > button`) to
properties, with `:hover`/`:pressed` states, `@dark`, `@md` breakpoints and Tailwind-like utility classes
(`class="p-4 rounded-lg"`). See [Styles](styles.md).

## Layout

| Widget | Attributes |
|---|---|
| `scaffold` | page frame: slots for `appbar`, `body`, `fab`, `bottom_nav` |
| `appbar` | `title`, `back`; may contain `icon_button`s |
| `body` | `pad`, `gap`, `refresh`; scrolls by itself once its content is taller than the screen |
| `row`, `column` | `gap`, `pad`, `align`, `justify`, `bg`, `border`, `radius` |
| `center`, `spacer` (`size`), `divider` (`space`) | positioning |
| `card` | `tap`, `hold`, `swipe`, `row`, `pad`, `radius`, `bg` |
| `scroll` | `gap`, `pad`, `height`, `refresh` (a scrolling box inside a larger page) |
| `grid` | `min` (column width) or `cols`, `gap`, `pad` |

## Text and images

| Widget | Attributes |
|---|---|
| `text` | `size`, `bold`, `muted`, `upper`, `strike`, `wrap`, `align`, `color`, `tap` |
| `title` | `size` |
| `icon` | `name`, `size`, `color`, `muted` |
| `image` | `src`, `width`, `height`, `radius`, `fit` (`cover|contain|fill`), `alt` (`alt=""`: decorative); `assets/…` images are embedded |
| `image_card` | `"Title"`, `src`, `subtitle`, `ratio`, `badge`, `radius`, `tap` |
| `empty_state` | `icon`, `title`, `text` (or `subtitle`) |
| `progress` (`value` 0..1), `spinner` (`size`) | status |

## Web, video and maps

| Widget | Attributes |
|---|---|
| `webview` | `url` or `html`, `height`, `on_load`, `on_message` (JavaScript `phpn.postMessage(text)`), `on_error` — a native web view where there is one |
| `video` | `src`, `controls`, `autoplay`, `loop`, `muted`, `poster`, `on_play`, `on_pause`, `on_ended`, `on_error` — a native player |
| `map` | `lat`, `lng`, `zoom`, `markers`, `tiles`, `on_marker`, `on_move` — drawn by phpn (OpenStreetMap-style tiles) |

Elsewhere these draw a placeholder that opens the page or file in the system browser or player:
[Platform views](platform-views.md).

## Controls

| Widget | Attributes |
|---|---|
| `button` | `icon`, `primary`, `danger`, `ghost`, `small`, `full`, `disabled`, `click` |
| `icon_button` | `icon`, `primary`, `ghost`, `size`, `click` |
| `fab` | `icon`, `click` |
| `input` | `bind`, `label`, `hint`, `password`, `full`, `enter`, `change`, `blur`, `disabled`, `readonly`, `maxlength`, `form`/`name` |
| `textarea` | multi-line: `bind`, `label`, `hint`, `rows` (3), `max_rows` (grows up to it, then scrolls), `maxlength` (with a counter), `submit` (Ctrl/Cmd+Enter), `change`, `disabled`, `readonly`, `form`/`name` — [Text input](text-input.md) |
| `checkbox`, `toggle` | `bind`, `label`, `change`, `disabled` |
| `segmented` | `bind`, `options` (`['k' => 'Text']`), `change` |
| `slider` | `bind`, `min` (0), `max` (1), `step`, `label`, `change` (on release), `disabled` |
| `dropdown` | `bind`, `options`, `label`, `hint`, `form`/`name` |
| `date_picker` | `bind`, `label`, `hint`, `min`, `max`, `clearable`, `inline`, `change`, `disabled`, `form`/`name` (value is `Y-m-d`) |

## Lists

```smarty
{list $store->visible() as $t gap=10 animate refresh=reload}
    {TaskCard task=$t}
{empty}
    {empty_state icon=check title="All done!"}
{/list}
```

Virtual: only visible rows are built (10,000 rows are no problem), also inside a tab or a sheet. `animate` slides new rows in,
`refresh` enables pull-to-refresh ([Gestures](gestures.md)), `row_height` sets a fixed row height.

### Reordering and drag and drop

![A row being dragged by its handle](../screenshots/gallery-reorder.png)

```smarty
{list $items as $it row_height=44 gap=0 reorder={move($from, $to)}}
    {row gap=10}{handle}{text}{$it}{/text}{/row}
{/list}

{card drag="red"}{text}Red{/text}{/card}
{card drop={$basket[] = $value} files={$paths = $value}}{text}Basket{/text}{/card}
```

`reorder` makes the rows draggable by their `{handle}` (without a handle: after a long press). While a row is
dragged the others slide out of its way, the list scrolls by itself near its top and bottom edges, Escape cancels,
and on release the callback gets `$from` and `$to` (indexes; the callback moves the item in its array). `drag=VALUE`
makes any node draggable (a chip labelled `drag_label=` or the node's text follows the pointer); `drop={...}` on a
node accepts it (`$value` is the dragged node's `drag` value). Files dragged from the OS onto the window go to the
node under the pointer with `files={...}` (`$value`: a list of paths), else to `$app->onDrop(fn (array $paths) => …)`.
Native file drops: X11 (XDND), Windows (`WM_DROPFILES`), macOS (`NSDraggingDestination`) and the web (the files are
written to `/drop/NAME` in the in-memory file system); Android and iOS have none. The script command
`drop X Y PATH...` simulates one.

### Context menus

```smarty
{card}
    {text}Right-click me{/text}
    {menu}
        {item icon=copy tap={copy()}}Copy{/item}
        {item icon=trash disabled}Delete{/item}
    {/menu}
{/card}
```

A `{menu}` inside any widget opens on a right click (desktop, web) or a long press (touch screens). Text fields
have their own (Cut, Copy, Paste, Select all). See [Text input](text-input.md#context-menus).

## Overlays and sections

![Bottom sheet, tab bar, date picker](../screenshots/widgets-sheet-tabs-date.png)

| Widget | Attributes |
|---|---|
| `dialog` | `"Title"`/`title`, `bind` (open/closed), `width`, `persistent`, `close`; taller content scrolls |
| `sheet` | modal bottom sheet: `"Title"`/`title`, `bind`, `height` (px, or a fraction of the screen if ≤ 1), `persistent`, `close` |
| `tabs` + `tab` | `bind`, `height` (a fixed box; otherwise it fills the free space); `tab "Name" icon=… badge=3 value=…` |
| `bottom_nav` + `nav_item` | tab bar: `bind`, `change`; `nav_item "Name" icon=home value=home badge=2` or `to="/path"` |

Overlays animate in and out and close on an outside tap, Escape or the Android back button (unless `persistent`);
`close` runs whenever the user dismisses one. While one is closing the page underneath already takes taps.

### Bottom sheet

```smarty
{state $open = false}
{button click={$open = true}}Sort{/button}
{sheet bind=$open title="Sort by" close={toast('Cancelled')}}
    {button full click={sortBy('name'); $open = false}}Name{/button}
    {button full click={sortBy('date'); $open = false}}Date{/button}
{/sheet}
```

The sheet slides up over a dimmed backdrop and sizes itself to its children (at most 90% of the screen;
`height=0.6` fixes it). It is dismissed by a backdrop tap, the back button, Escape, or by **dragging it down**:
past 30% of its height (or a quick flick) it closes, otherwise it springs back. A list inside the sheet that is
scrolled down keeps the drag for itself. The sheet is declarative: open and close it through its `bind` variable.

Content taller than the sheet scrolls inside it, without a `{scroll}` around it; the drag that closes the sheet
starts only when that content is scrolled to the top. A `{list}` in a sheet fills the free height (`height=0.7`)
and stays virtual:

```smarty
{sheet bind=$pick title="Country" height=0.7}
    {list $countries as $c gap=0 row_height=44}
        {text tap={choose($c)}}{$c}{/text}
    {/list}
{/sheet}
```

### Tab bar

`bottom_nav` is the tab bar at the bottom of a `scaffold`. Its items either switch a value on the same page
(`bind` + `value=`) or are routes (`to="/path"`). Route tabs have **their own page stack**: open a detail page in
one tab, switch to another and back, and the detail page is still there with its scroll position, `{state}` and
forms. Tapping the current tab again returns to its first page. Put the bar into a component and use it on every
tab page:

```smarty
{* views/components/TabBar.tpl *}
{bottom_nav}
    {nav_item "Home" icon=home to="/"}
    {nav_item "Calendar" icon=calendar to="/calendar"}
    {nav_item "Profile" icon=user to="/profile" badge=$unread}
{/bottom_nav}

{* views/pages/Home.tpl *}
{scaffold}
    {appbar title="Home"}
    {body}…{/body}
    {TabBar}
{/scaffold}
```

Each tab page keeps its scroll position as well: a page `body` scrolls by itself, and `{tabs}` sections remember
their own offset per tab. Switching tabs is instant (no page transition); `$app->tab('/calendar')` does the same from code. With `value=`
items only the visible section is built, so put state that must survive a switch into a store.

### Date picker

```smarty
{state $f = form(due: 'required|date')}
{date_picker form=$f name=due label="Due date" min=today max="2026-12-31" clearable}

{* the month grid in place, e.g. in a sheet *}
{sheet bind=$open title="Pick a day"}
    {date_picker inline bind=$day min=today}
    {button primary full click={$open = false}}Done{/button}
{/sheet}
```

The field opens a calendar dialog: month header with previous/next arrows, weekdays starting on Monday, today
circled, the selected day filled. Days outside `min`/`max` (`Y-m-d` or `today`) are greyed out and the arrows stop
at the limits; an empty value opens on the current month (moved into the range). The footer has **Today** and,
with `clearable`, **Clear** (sets `null`). `inline` draws the month grid itself; a tap selects a day without
closing anything. Month and weekday names follow the app locale (`en`, `uz`, `ru`); the field shows the date in
the `long` format of [i18n](i18n.md). `form=$f name=…` binds it like any other field: value, error text,
validation on blur.

### Slider

```smarty
{state $volume = 40}
{slider bind=$volume min=0 max=100 step=5 label="Volume" change={save($value)}}
```

Drag the thumb or tap the track; the label row shows the current value. `bind` follows the drag, `change` runs
once on release. An integer `step` gives `int` values.

## Images

`{image src="assets/photo.jpg"}` and `{image_card src=…}`: images in the project's `assets/` folder
(PNG, JPEG, GIF, BMP) are embedded into the app at compile time, so they show on the web, Android and iOS without
copying files. Other paths are read from the file system at run time.

## Icons

Drawn from vector strokes: `plus close check back forward arrow-left arrow-right chevron-left chevron-right chevron-up
chevron-down menu search trash settings edit moon sun user list info home calendar grid star heart more grip copy cut
paste select`. In a right-to-left layout the direction icons (`back`, `forward`, `arrow-*`, `chevron-left/right`) are
mirrored.

## Theme

```php
// main.php
$app = new App(title: 'Tasks', theme: Theme(primary: '#7C3AED', radius: 14));
```

Dark mode: `{toggle bind=$app->dark}`. Colors are taken from the current palette at draw time. The dark variant
lightens `primary`; text on filled primary surfaces (buttons, the checked checkbox) switches between white and
near-black, whichever contrasts more, unless `on_primary` is given.

## Widget gallery

![Widget gallery, light and dark](../screenshots/gallery.png)

[`examples/gallery`](https://github.com/abbosjon-dev/phpn/tree/main/examples/gallery) shows every widget on this
page on four route tabs: **Basics** (text, buttons, icons, progress, images, empty state, dark mode and language),
**Inputs** (fields, checkbox, toggle, segmented, dropdown, slider, date picker, a validated form), **Overlays**
(dialog, bottom sheets including a scrolling one and one with a 500-row list, toast, tabs) and **Lists** (1,000
virtual rows with pull to refresh, swipe to delete, a grid and a detail page). The **More** tab on the Overlays page
opens text areas with context menus, a reorderable list with drag and drop, a right-to-left page and a **Styles**
page (a stylesheet with states, breakpoints and utility classes, see [Styles](styles.md)).

```bash
phpn run examples/gallery
phpn build examples/gallery --target web -o gallery/index.html
cd examples/gallery && phpn test      # tests/StoreTest.php and tests/UiTest.php (the app driven by a UI script)
```

`tests/UiTest.php` sets `PHPN_UI_SCRIPT` with `putenv()` and requires `main.php`: the app runs headlessly through
the script (taps, swipes, typing), `$app->run()` returns at its end, and the test checks the stores and
`app()->path()`. `screenshots.txt` produced the picture above (`PHPN_UI_SCALE=2`).
