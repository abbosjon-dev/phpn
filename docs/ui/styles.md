# Styles

![The Styles page of the gallery on a wide window](../screenshots/gallery-styles-desktop-light.png)

A UI project can keep the look of its widgets in a **stylesheet**: `styles.php` (and/or any `styles/*.php`) at the
project root returns a map of *selectors* to *declarations*, much like CSS. Templates then name classes instead of
repeating attributes:

```php
<?php
// styles.php
return [
    'card.task' => [
        'pad' => 16,
        'radius' => 14,
        'bg' => 'surface',
        'shadow' => 2,
        ':hover' => ['bg' => 'primary_soft'],
        ':pressed' => ['bg' => 'hover'],
        '@dark' => ['shadow' => 0],
        '@md' => ['pad' => 24],
    ],
    '.meta' => ['size' => 12, 'color' => 'muted'],
    'row.toolbar > button' => ['small' => true],
];
```

```smarty
{card class="task" tap={go("/task/{$task->id}")}}
    {text bold}{$task->title}{/text}
    {text class="meta"}{$task->created|ago}{/text}
{/card}
```

Everything is checked **when the app is built**: an unknown property, selector, state, breakpoint or color — and an
unknown class written in a template — is a compile error that names the file and the line:

```
error: styles.php:7: unknown property 'colr' (did you mean 'color'?)
error: views/pages/Home.tpl:12: unknown class 'tsk' (not in styles.php, and not a utility class) (did you mean 'task'?)
```

At run time the stylesheet is applied to the widget tree before every layout, so states, dark mode and the window
width are always current. A project without `styles.php` pays nothing for it.

The [gallery](widgets.md#widget-gallery) has a **Styles** page (Overlays → Tabs → More → *Styles and themes*):
`examples/gallery/styles.php` and `views/pages/Styles.tpl`.

## Selectors

| Selector | Matches |
|---|---|
| `card` | every `{card}` — the widget's template tag (`col` is the same as `column`, `list` is `{list}`) |
| `.task` | widgets with `class="task"` |
| `card.task.done` | `{card}`s that have both classes |
| `row.toolbar > button` | a `{button}` whose parent is a `{row class="toolbar"}` (child) |
| `card text` | a `{text}` anywhere inside a `{card}` (descendant) |
| `button:hover` | a state on the last part — the same as `'button' => [':hover' => [...]]` |
| `.error, .warning` | a list: the declarations apply to each selector |

The parent of a widget is the template element around it: the scaffold, body, rows, columns and cards you write, and
the root widget of a component. Widgets a widget creates for itself (the column inside a `{body}`) are not seen by
selectors.

### Classes in templates

```smarty
{card class="task"}                          one class
{card class="task urgent"}                   several
{card class={$task->done ? 'task done' : 'task'}}   an expression
{card class={['task', 'done' => $task->done]}}      a list: plain names, and name => condition
{TaskCard task=$task class="compact"}         on a component: the classes go on its root widget
```

Class names written out in the template (`class="a b"`) are checked at build time; classes computed at run time are
not (an unknown one simply matches nothing).

## The cascade

When several rules set the same property, the most specific one wins; with equal specificity the later one wins
(later in the file, later file in `styles/`, sorted by name):

1. inherited text properties (from the containers around the widget, see below)
2. type selectors: `card`
3. class selectors: `.task`
4. a type with classes: `card.task` (each class, type and state adds to the weight, like CSS: `card.task.done` beats
   `card.task`, `row > button` beats `button`)
5. rules with variants (`:hover`, `@dark`, `@md`) beat the same selector without them
6. [utility classes](#utility-classes)
7. **attributes written in the template always win**: `{text class="meta" size=14}` is 14

```php
'card' => ['pad' => 10],          // every card
'.task' => ['pad' => 12],         // beats card
'card.task' => ['pad' => 16],     // beats .task
```

```smarty
{card class="task"}            pad 16
{card class="task" pad=20}     pad 20 — inline wins
```

### Inheritance

Like CSS, the text properties `color`, `size`, `font_weight`, `line_height`, `letter_spacing` and `text_align` set on a
container (`row`, `column`, `card`, `body`, `scroll`, `grid`, `tabs`, `dialog`, `sheet` ...) apply to the text inside
it, unless the text has its own value (from any rule or attribute):

```php
'column.banner' => ['bg' => 'primary', 'color' => 'on_primary', 'size' => 15],
```

```smarty
{column class="banner"}
    {title}Welcome{/title}          on_primary (a title keeps its own size)
    {text}Two new messages{/text}   on_primary, 15
    {text muted}Yesterday{/text}    muted — the widget's own attribute wins
{/column}
```

`{icon}` inherits `color` only. Buttons keep their own colors.

## States

| Variant | When |
|---|---|
| `:hover` | the mouse is over the widget (desktop, web) |
| `:pressed` | the pointer (mouse button, finger) went down on it and is still down |
| `:focus` | keyboard focus (Tab), or a text field being edited |
| `:disabled` | `disabled` is set |
| `:checked` | a checked `{checkbox}` / `{toggle}`, or `checked` is set |
| `:selected` | checked, or `selected` / `active` is set: `{card class="plan" selected=($plan === 'team')}` |

```php
'card.plan' => [
    'bg' => 'surface',
    ':hover' => ['bg' => 'hover'],
    ':pressed' => ['bg' => 'primary_soft'],
    ':selected' => ['bg' => 'primary_soft', 'border_color' => 'primary', 'border_width' => 2, 'color' => 'primary'],
],
```

**Transitions.** When a state changes `bg`, `color`, `border_color` or `opacity`, the new value fades in over
`transition` milliseconds — 150 by default for widgets with state rules (`'transition' => 0` switches it off). The
fade runs on the app's animation loop (`App::animate`), like page transitions. It animates between two values written
in the stylesheet; a widget's built-in look (a card without `bg`) changes at once.

Widgets that have their own hover look (buttons, cards with `tap`) keep it unless a state rule sets the color.

## Dark mode

`@dark` applies while the app is dark (`app()->dark = true`):

```php
'.banner' => ['bg' => 'primary', '@dark' => ['bg' => 'primary_soft', 'color' => 'primary']],
```

Theme colors (`surface`, `primary_soft` ...) already switch with the theme, so most rules need no `@dark` at all —
use it for the few places where the dark look should differ in more than color.

![The same page in dark mode](../screenshots/gallery-styles-desktop-dark.png)

## Breakpoints

Breakpoints are mobile first: a rule applies from its window width (in dp, the logical pixels layout uses) up.

On a phone the stat cards of the gallery's Styles page stack (`direction: row` inside each card); from `@md` they sit
side by side (light and dark phone screenshots: [light](../screenshots/gallery-styles-light.png),
[dark](../screenshots/gallery-styles-dark.png)).

| Variant | From |
|---|---|
| (none) | 0 dp — phones |
| `@sm` | 640 dp — large phones in landscape, small tablets |
| `@md` | 768 dp — tablets, narrow desktop windows |
| `@lg` | 1024 dp — desktop |

```php
'row.stats' => ['direction' => 'column', 'gap' => 8, '@md' => ['direction' => 'row', 'gap' => 12]],
'card.stat' => ['@md' => ['grow' => true]],
'.sidebar' => ['hidden' => true, '@lg' => ['hidden' => false]],
```

`direction` turns a row into a column and back; `hidden` takes the widget out of the layout (it is not drawn, gets no
events and is not in the accessibility tree). The layout follows the window as it is resized.

Variants nest once: `'@dark' => [':hover' => [...]]`, `'@md' => ['@dark' => [...]]` (one breakpoint per rule).

## Properties

| Property | Values | Read by |
|---|---|---|
| `gap` | dp | rows, columns, cards, body, scroll, grid |
| `direction` | `row`, `column` | rows, columns, cards |
| `align` | `start`, `center`, `end`, `stretch` (`stack`) | rows, columns, cards: the cross axis; text: alignment |
| `justify` | `start`, `center`, `end`, `between` | rows, columns, cards: the main axis |
| `pad`, `pad_x`, `pad_y`, `pad_top`, `pad_right`, `pad_bottom`, `pad_left` | dp | containers, text, buttons (`pad_x`) |
| `margin`, `margin_x`, `margin_y`, `margin_top` ... `margin_left` | dp (may be negative) | any widget inside a row, column, card or body |
| `width`, `height` | dp | containers, text, buttons, images |
| `min_width`, `max_width`, `min_height`, `max_height` | dp | any widget inside a row, column, card or body |
| `grow` | `true` / `false` | any widget: takes the free space of its row / column |
| `hidden` | `true` / `false` | any widget |
| `bg` | color | rows, columns, cards, text, buttons, icon buttons |
| `border` | `true`, `false` or a color | rows, columns, cards, text, buttons |
| `border_color`, `border_width` | color, dp | the same |
| `radius` | dp | the same |
| `shadow` | 0 … 5 (elevation) | the same |
| `opacity` | 0 … 1 | any widget (nested opacities multiply) |
| `transition` | ms | state colors (see [States](#states)) |
| `color` | color | text, title, icon, buttons, icon buttons; inherited |
| `size` | dp | text, title, icon, buttons, icon buttons; inherited by text |
| `font_weight` | `normal`, `medium`, `semibold`, `bold`, 100 … 900 | text, title, buttons; inherited |
| `bold` | `true` / `false` | text |
| `line_height` | a multiple of the size (1.45 by default) | text; inherited |
| `letter_spacing` | dp | text; inherited |
| `text_align` | `start`, `center`, `end` | text; inherited |
| `primary`, `danger`, `ghost`, `small`, `full`, `muted`, `wrap`, `upper`, `strike`, `row` | `true` / `false` | the widgets that have these flags (`button`, `text`, `card` ...) |

The renderer has one regular and one bold face (`PHPN_UI_FONT`, `PHPN_UI_FONT_BOLD`): `font_weight` 600 and heavier is
bold, lighter is regular, and there is no `font` (family) property. `letter_spacing` spaces left-to-right text; Arabic
and Hebrew lines are drawn without it, so joined letters stay joined.

Event and content attributes (`click`, `tap`, `bind`, `value`, `text`, `label`, `class`, `key`) are not style: the
compiler rejects them in a stylesheet.

## Colors and tokens

A color is `'#RRGGBB'`, `'#RGB'`, `0xRRGGBB` or a theme color name. Theme colors follow light and dark mode by
themselves:

`bg`, `surface`, `text`, `muted`, `border`, `primary`, `primary_hover`, `primary_soft`, `on_primary`, `danger`,
`danger_soft`, `danger_border`, `success`, `hover`, `placeholder`, `scrollbar`, `white`, `black`, `transparent`.

**Custom tokens** come from the stylesheet or from the theme:

```php
// styles.php
'@tokens' => [
    'brand' => '#7C3AED',                       // one value: dark mode derives one
    'brand_soft' => ['#F3E8FF', '#2A1B4A'],     // [light, dark]
],
'.badge' => ['bg' => 'brand_soft', 'color' => 'brand'],
```

```php
// main.php
$app = new App(theme: Theme(primary: '#0F766E', accent: '#F59E0B'));
```

A token is a color name everywhere: in styles, in utility classes (`bg-brand`, `text-accent`) and in templates
(`{text color=brand}`). Without a dark value, a pale tint becomes a tinted dark surface and a stronger color gets a
little lighter (like `primary`). `darkTheme: Theme(accent: '#FBBF24')` sets the dark value from main.php.

## Utility classes

A small set of Tailwind-like classes works without a stylesheet. They beat stylesheet rules (they are written on the
element) and lose to inline attributes. The spacing scale is **4 dp**: `p-4` is 16 dp, `gap-2` is 8 dp, `p-0.5` is 2.

| Class | Sets |
|---|---|
| `p-N`, `px-N`, `py-N`, `pt-N`, `pr-N`, `pb-N`, `pl-N` | padding, N × 4 dp |
| `m-N`, `mx-N`, `my-N`, `mt-N`, `mr-N`, `mb-N`, `ml-N`, `-mt-N` ... | margin (negative with `-`) |
| `gap-N` | gap |
| `w-N`, `h-N`, `min-w-N`, `max-w-N`, `min-h-N`, `max-h-N` | size |
| `rounded-none` / `-sm` / `rounded` / `-md` / `-lg` / `-xl` / `-2xl` / `-full` | radius 0, 4, 8, 8, 12, 16, 24, 9999 |
| `shadow-none` / `-sm` / `shadow` / `-md` / `-lg` / `-xl` | shadow 0 … 5 |
| `bg-{color}`, `text-{color}`, `border-{color}` | colors (`bg-primary-soft` = `bg-primary_soft`) |
| `border`, `border-0`, `border-2` | border on/off, width |
| `text-xs` / `-sm` / `-base` / `-lg` / `-xl` / `-2xl` / `-3xl` | size 12, 13, 14, 16, 20, 24, 30 |
| `text-left`, `text-center`, `text-right` | text alignment |
| `font-normal` / `-medium` / `-semibold` / `-bold` | font weight |
| `leading-tight` / `-snug` / `-normal` / `-relaxed` / `-loose` | line height 1.25 … 2 |
| `tracking-tighter` / `-tight` / `-normal` / `-wide` / `-wider` / `-widest` | letter spacing −1 … 2 dp |
| `opacity-N` | opacity N / 100 |
| `hidden`, `flex` (also `block`, `visible`) | hidden / shown |
| `flex-row`, `flex-col` | direction |
| `grow`, `grow-0` | grow |
| `items-start` / `-center` / `-end` / `-stretch` | align |
| `justify-start` / `-center` / `-end` / `-between` | justify |
| `uppercase`, `line-through` | upper, strike |

Prefixes add variants, in any order: `md:`, `sm:`, `lg:`, `dark:`, `hover:`, `pressed:`, `focus:`, `disabled:`,
`selected:`, `checked:`.

```smarty
{text class="hidden md:flex text-muted"}Shown from 768 dp{/text}
{column class="p-4 rounded-xl bg-primary shadow-md dark:bg-surface"}...{/column}
{text class="px-3 py-1 rounded-full bg-primary-soft text-primary text-xs font-bold"}NEW{/text}
```

## Tools

- **Hot reload**: `phpn dev` rebuilds when `styles.php` or `styles/*.php` changes, like any other project file, and
  the app comes back on the same page with its state.
- **Editors** (`phpn lsp`): completion of class names inside `class="..."` (stylesheet classes and utilities) and of
  properties, states and breakpoints in stylesheets; hover over a class shows its rules.
- **Tests**: the script command `dump styles` prints every styled widget with its resolved style properties and
  bounds (see `tests/cases/74_styles`).

## Migrating attributes to styles

Attributes that repeat across templates are good candidates: the tasks example (`examples/tasks/styles.php`) keeps
its card, caption and section looks there, and the templates name them:

```smarty
{* before *}
{text size=12 color=$task->color() bold}{t("priority.{$task->priority}")}{/text}
{text size=12 muted}· {$task->created|ago}{/text}

{* after *}
{text class="meta" color=$task->color() bold}{t("priority.{$task->priority}")}{/text}
{text class="meta" muted}· {$task->created|ago}{/text}
```

Values that depend on data (`color=$task->color()`) stay in the template — they win over the stylesheet anyway.
