# Accessibility

phpn draws its UI itself (on a canvas, or into a pixel buffer), so a screen reader cannot see the widgets on its
own. Every frame where something changed, the framework builds a **semantic tree** from the widgets. Platforms hand
this tree to their accessibility API. Tests print it.

## The tree

Each node has a role, a label, a value, states, bounds (logical pixels) and the actions it supports:

```text
window "A11y and RTL" @0,0 360x640
  toolbar "Settings" @0,0 360x60
  heading "Profile" @16,76 328x35
  textbox "Name" value="Ada" @16,119 328x66
  checkbox "Agree" checked @16,193 328x28
  switch "Wi-Fi" @16,229 328x32
  button "Save" @16,272 70x42
  button "Delete" @94,273 40x40
  progressbar value="25%" @16,325 328x10
  image "Company logo" @16,343 24x24
  image unlabeled @48,343 24x24
  list "Order" value="3 items" reorderable @16,375 328x132
    button "Reorder One" @16,385 24x24
    text "One" @48,387 29x20
```

| Widget | Role | Value, states | Actions |
|---|---|---|---|
| `text`, `title` | `text`, `heading` (`link` with `tap`) | — | `tap` (links) |
| `button`, `icon_button`, `fab`, a `card`/`text` with `tap` | `button` | `disabled` | `tap` |
| `input`, `textarea` | `textbox` | the text (passwords as `•`); `focused`, `disabled`, `readonly`, `invalid`, `protected`, `multiline` | `focus`, `set` |
| `checkbox`, `toggle` | `checkbox`, `switch` | `checked`, `disabled` | `tap` |
| `slider` | `slider` | the value shown | `increment`, `decrement`, `set` |
| `segmented` | `radiogroup` | the selected option | — |
| `dropdown`, `date_picker` | `combobox` | the selected value; `expanded` | `tap` |
| `progress`, `spinner` | `progressbar` | `25%`; `busy` | — |
| `image` | `image` | `unlabeled` when it has no `alt` | — |
| `list` | `list` | `N items`; `reorderable` | — |
| `handle` | `button` "Reorder ROW TEXT" | — | `increment` (moves the row down), `decrement` (up) |
| `tabs`, `appbar` | `tablist`, `toolbar` | the selected tab | `select`; `back` (app bar) |
| `dialog`, `sheet`, context menu | `dialog`, `menu` + `menuitem` | `disabled` items | `dismiss`; `tap` (items) |
| a node with `drop=` | `group` | `droptarget` | — |

Labels:

- **From text.** A widget is named by its own text: a button by its caption, a field by its `label` (else its
  `hint`). A clickable container without a label of its own is named by the text inside it, so a
  `{card tap=…}{text}Open details{/text}{/card}` reads "Open details".
- **`label=`.** Any widget can override its name: `{icon_button icon=trash label="Delete"}`, or
  `{text label="Status: online"}●{/text}`.
- **Images.** `{image src=… alt="Company logo"}` names an image, and `alt=""` marks it as decorative, which leaves
  it out of the tree. An image with neither is marked `unlabeled`, and its `src` is reported once on stderr:
  `[a11y] image without alt text: assets/logo.png`.
- **Containers.** Plain containers (`row`, `column`, `body` …) are not nodes: their children are listed directly.

## Seeing the tree

- `PHPN_UI_A11Y=1 ./app` prints the tree to stdout every time it changes. This works with any backend. On
  Android, where an app gets no environment variables, `adb shell setprop debug.phpn.ui_a11y 1` before the launch
  does the same, and the tree goes to logcat (tag `phpn`); `tools/ci-android-emulator.sh` waits for UI states
  with it.
- The script command `dump a11y` prints it once, which is what tests compare. `dump a11y-json` prints it as JSON on
  one line, in the form a platform bridge receives:
  `{"id":0,"role":"window","label":"…","value":null,"states":[],"actions":[],"b":[x,y,w,h],"c":[…]}`.
- The script command `a11y ACTION[=VALUE] LABEL|#ID` performs an action the way a screen reader would, for example
  `a11y tap Save`, `a11y set=Ada Name`, `a11y increment Reorder One` or `a11y dismiss #1234`. The label is the
  rest of the line, without quotes.

See `tests/cases/71_a11y_rtl`.

## Platforms

### Web (implemented)

The web backend mirrors the tree as invisible DOM elements over the canvas (`#phpn-a11y`,
`runtime/web/ui_extras.js`), so screen readers (VoiceOver, NVDA, TalkBack in Chrome) read and operate the app:

- **Roles and states.** Nodes get ARIA roles (`button`, `checkbox`, `switch`, `slider`, `heading`, `img`,
  `progressbar`, `menu`/`menuitem`, `dialog` …), `aria-label`, `aria-checked`, `aria-disabled`, `aria-expanded`,
  `aria-invalid` and `aria-valuetext`. Each element is placed at its widget's bounds, so touch exploration finds
  it.
- **Activation.** Activating a mirrored button runs the widget's action.
- **Text fields** are real `<input>` elements, and what the user types into one sets the app's value.
- **Steps.** Arrow keys on sliders and reorder handles send `increment` and `decrement`.
- **Focus sync.** Tab and Escape on a mirror element go to the app. While the DOM focus is inside the mirror, it
  follows the app's focused widget.
- **Stable elements.** Elements keep their identity across updates, so the reading position survives
  re-rendering.

The app sends the tree only when it changes, and only when a bridge exists, so there is no cost without one.
`tools/web-a11y-test.js` checks this in headless Chrome, in two modes:

- `node tools/web-a11y-test.js TREES.jsonl` replays trees produced by `dump a11y-json`.
- `node tools/web-a11y-test.js --app DIR` runs a real web build of `tests/cases/71_a11y_rtl` end to end:
  activation, typing, focus sync, reordering with the arrow keys, and IME.

### Other platforms

| Platform | Status |
|---|---|
| Android | **Not implemented.** The full bridge would be an `AccessibilityNodeProvider` on the view. It would need a Java/Kotlin class in the APK, because a NativeActivity cannot subclass from C. That class would turn the JSON tree into `AccessibilityNodeInfo`s and map `performAction` to the `a11y` actions. The tree and the `__ui_a11y` hook are ready for it. |
| iOS | Not implemented (it would be `UIAccessibilityElement`s built from the tree). |
| macOS | Not implemented (it would be `NSAccessibilityElement`s). |
| Windows | Not implemented (it would be UI Automation providers). |
| X11 | Not implemented (it would be AT-SPI over D-Bus). |
| Headless | `dump a11y`, `PHPN_UI_A11Y=1`. |

A native bridge sets `ui_a11y_hook` in `runtime/ui_image.c`. The app then calls it with the JSON tree whenever the
tree changes, and the bridge sends actions back as `a11y` events (`action`, `id`, and `value` when there is one), as `runtime/ui_web.c` does.

## Keyboard

Every widget with an action can be reached with Tab and Shift+Tab, and activated with Enter or Space. Escape closes
dialogs, sheets and menus. In context menus, Up/Down, Home and End move the highlight.
