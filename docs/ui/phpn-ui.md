# Past daraja: Phpn\Ui

`.tpl` vidjetlari shu kutubxona ustida qurilgan. Oddiy PHP'da imperativ UI yozish uchun.

```php
use Phpn\Ui\{App, VBox, Label, Button};

$app = new App('Hisoblagich', 360, 200);
$n = 0;
$label = new Label('0', 32);
$app->run(new VBox([
    $label,
    new Button('+1', function () use (&$n, $label) { $label->text = (string)++$n; }),
]));
```

| Vidjet | |
|---|---|
| `VBox`, `HBox` | `new VBox([...], gap: 8, pad: 0)`; `->grow()` qolgan joyni oladi |
| `Label`, `Button`, `TextInput`, `Checkbox`, `Toggle`, `ProgressBar`, `Image` | asosiy |
| `ScrollView`, `ListView` | aylantirish: g'ildirak, sudrash, inersiya, scrollbar, `scrollTo()`; `ListView` virtual |
| `Spacer`, `Divider` | |

O'z vidjetingiz: `Widget`dan meros olib `measure()`, `draw()`, `event()` yozing.
Misollar: `examples/kalkulyator.php`, `examples/kontaktlar.php`, `examples/vazifalar_gui.php`.

| Imkoniyat | API |
|---|---|
| Mavzu | `Theme::PRIMARY`, `Theme::BG`…; `$app->setDark(true)`, `Theme::custom([...])` |
| Animatsiya | `$app->animate(300, fn ($t) => …, 'out')`; `Ease`: linear, in, out, inOut, back |
| Taymer | `$app->every(ms, fn)` |
| Rasm | PNG/JPEG (`stb_image`), `cover/contain/fill`, yumaloq burchak |

## Backend'lar

| Backend | Qayerda | Asos |
|---|---|---|
| `x11` | Linux | X11 + cairo |
| `android` | APK | dasturiy renderer + NativeActivity |
| `win32` | Windows | dasturiy renderer + `SetDIBitsToDevice` |
| `cocoa` | macOS | dasturiy renderer + NSWindow/CGImage |
| `headless` | test, server | dasturiy renderer, hodisalar skriptdan, natija PNG |

Dasturiy renderer (`runtime/ui_soft.c`): SDF anti-aliasing, `stb_truetype` shriftlar, glif keshi, DPI masshtabi.
