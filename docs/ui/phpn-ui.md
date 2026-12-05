# Low level: Phpn\Ui

The `.tpl` widgets are built on top of this library. Use it to write imperative UI in plain PHP.

```php
use Phpn\Ui\{App, VBox, Label, Button};

$app = new App('Counter', 360, 200);
$n = 0;
$label = new Label('0', 32);
$app->run(new VBox([
    $label,
    new Button('+1', function () use (&$n, $label) { $label->text = (string)++$n; }),
]));
```

| Widget | |
|---|---|
| `VBox`, `HBox` | `new VBox([...], gap: 8, pad: 0)`; `->grow()` takes the remaining space |
| `Label`, `Button`, `TextInput`, `Checkbox`, `Toggle`, `ProgressBar`, `Image` | basic |
| `ScrollView`, `ListView` | scrolling: wheel, drag, inertia, scrollbar, `scrollTo()`; `ListView` is virtual |
| `Spacer`, `Divider` | |

Custom widgets: extend `Widget` and implement `measure()`, `draw()`, `event()`.

`event(array $e, App $app): bool` receives the platform events below (coordinates in logical pixels; return
`true` to redraw). Types a widget does not know should be ignored — new ones may be added.

| `type` | Fields | Sent by |
|---|---|---|
| `down`, `up`, `move` | `x`, `y`, `button`, `shift` (desktop, when held) | mouse, first finger on touch screens (dragging = `move` between `down` and `up`); `move` far outside (e.g. `-1000, -1000`) = the pointer left (finger lifted) |
| `scroll` | `x`, `y`, `dy`, `dx` (wheel notches, `+` = down / right; 1 notch = 56 px), `smooth` (trackpad: precise deltas, follow without animation) | mouse wheel, trackpad (macOS, iPad, web, Windows, X11) |
| `pinch` | `x`, `y` (center), `scale` (factor since the previous `pinch`, multiply to accumulate) | two fingers on iOS; before the first `pinch` the one-finger gesture ends with an `up` at `-1000, -1000` |
| `key` | `key` (`Enter`, `Backspace`, `Tab`, `Escape`, `Left`, `Home`, `PageUp`…, a letter `a`–`z` for Ctrl/Cmd shortcuts, or `null`), `text`, `ctrl` (Ctrl, or Cmd on macOS), `shift`, `alt` | keyboards |
| `resize`, `expose`, `back`, `close` | `w`, `h` (resize) | handled by `App` itself |

None of the built-in widgets uses `pinch` yet; it is there for apps (zoomable images, maps, charts):

```php
public function event(array $e, App $app): bool
{
    if ($e['type'] === 'pinch' && $this->contains($e['x'], $e['y'])) {
        $this->zoom = max(0.5, min(8.0, $this->zoom * $e['scale']));
        return true;
    }
    return false;
}
```
Examples: `examples/calculator.php`, `examples/contacts.php`, `examples/tasks_gui.php`.

| Feature | API |
|---|---|
| Theme | `Theme::PRIMARY`, `Theme::BG`…; `$app->setDark(true)`, `Theme::custom([...])` |
| Animation | `$app->animate(300, fn ($t) => …, 'out')`; `Ease`: linear, in, out, inOut, back |
| Timers | `$app->every(ms, fn)` |
| Images | PNG/JPEG (`stb_image`), `cover/contain/fill`, rounded corners |

## Desktop behaviour

Text fields (`TextInput`, `{input}`) edit through `Phpn\Ui\TextEdit`: a caret placed by clicking, selection with
Shift+arrows, Shift+click, a mouse drag or a double click (a word), Ctrl/Cmd+A selects all, Ctrl/Cmd+C, X, V copy,
cut and paste (not in password fields), Ctrl/Alt+arrows and Ctrl+Backspace work by words, Home/End. The clipboard is
the system one: `__ui_clipboard_get()` / `__ui_clipboard_set($text)` — X11 `CLIPBOARD` selection (UTF-8; the text
stays available while the app runs), the Win32 clipboard, `NSPasteboard`; headless, Android, iOS and the web keep it
in memory.

| | |
|---|---|
| Tab / Shift+Tab | moves the keyboard focus through text fields, buttons, checkboxes, toggles and pickers of the page (or of the open dialog / sheet); a focused button gets a ring, Enter or Space presses it; a click ends keyboard focus |
| Escape | closes the top overlay (dialog, sheet, menu, date picker), else goes back in the navigation stack |
| Mouse cursor | I-beam over text fields, a hand over clickable widgets (`click=`, buttons, checkboxes, pickers…): `Widget::cursor()` returns `"text"`, `"pointer"` or `""`; `App` calls `__ui_cursor()` when it changes |
| Wheel / trackpad | wheel notches animate (quick notches add up); trackpad deltas (`smooth`) scroll 1:1; `dx` is horizontal |
| Resize | the layout follows the window, also live while an edge is dragged (Win32 and Cocoa resize in a modal loop: the backend calls the `__ui_live` callback that `App` sets); minimum window size 320x240 (smaller if the app asked for less); maximize; fullscreen (F11 on Linux and Windows, the green button / Ctrl+Cmd+F on macOS) |
| HiDPI | logical pixels everywhere; Windows is per-monitor DPI aware (moving to another monitor rescales), macOS follows the screen's backing scale, X11 reads `Xft.dpi`; `PHPN_UI_SCALE` overrides |
| Menu bar | macOS: app menu (About, Hide, Quit = Cmd+Q), Edit (Cut, Copy, Paste, Select All — the standard shortcuts go through it), Window (Minimize, Zoom, Full Screen). Windows and Linux: no menu bar (apps draw their own toolbars) |

Not yet: IME composition (input methods show no preedit), right-click context menus, drag and drop, X11 smooth
(XInput2) scrolling, multi-line text fields.

## Backends

| Backend | Where | Based on |
|---|---|---|
| `x11` | Linux | X11 + cairo |
| `android` | APK | software renderer + NativeActivity |
| `win32` | Windows | software renderer + `SetDIBitsToDevice` |
| `cocoa` | macOS | software renderer + NSWindow/CGImage |
| `headless` | tests, server | software renderer, events from a script, output as PNG |

Software renderer (`runtime/ui_soft.c`): SDF anti-aliasing, `stb_truetype` fonts, glyph cache, DPI scaling.
