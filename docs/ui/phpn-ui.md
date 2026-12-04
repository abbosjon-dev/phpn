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
| `down`, `up`, `move` | `x`, `y`, `button` | mouse, first finger on touch screens (dragging = `move` between `down` and `up`); `move` to `-1000, -1000` = the pointer left (finger lifted) |
| `scroll` | `x`, `y`, `dy` (lines, `+` = down) | mouse wheel, trackpad (macOS, iPad, web, Windows, X11) |
| `pinch` | `x`, `y` (center), `scale` (factor since the previous `pinch`, multiply to accumulate) | two fingers on iOS; before the first `pinch` the one-finger gesture ends with an `up` at `-1000, -1000` |
| `key` | `key` (`Enter`, `Backspace`, `Left`… or `null`), `text`, `ctrl` | keyboards |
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

## Backends

| Backend | Where | Based on |
|---|---|---|
| `x11` | Linux | X11 + cairo |
| `android` | APK | software renderer + NativeActivity |
| `win32` | Windows | software renderer + `SetDIBitsToDevice` |
| `cocoa` | macOS | software renderer + NSWindow/CGImage |
| `headless` | tests, server | software renderer, events from a script, output as PNG |

Software renderer (`runtime/ui_soft.c`): SDF anti-aliasing, `stb_truetype` fonts, glyph cache, DPI scaling.
