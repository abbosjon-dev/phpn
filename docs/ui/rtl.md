# Right to left

![A right-to-left page](../screenshots/gallery-rtl.png)

Arabic, Hebrew, Persian and Urdu apps are laid out right to left: rows start at the right, text is aligned to the
right, the back arrow points right and sits on the right, and so on.

## Turning it on

```php
// main.php
$app = new App(title: 'تطبيق', locale: 'ar');          // dir: 'auto' (the default) — right to left for ar, he, fa, ur …
$app = new App(title: 'Demo', dir: 'rtl');             // always right to left
$app = new App(title: 'Demo', locale: 'ar', dir: 'ltr'); // never
```

With `dir: 'auto'`, the direction follows the locale. These languages are right to left: `ar`, `he` (and the old
code `iw`), `fa`, `ur`, `yi`, `ps`, `sd`, `ug`, `ckb` and `dv`. The region part of the locale is ignored, so `ar_EG`
and `fa-IR` count too. When `$app->locale` changes at run time, the layout follows on the next frame.

A page or any part of one can set its own direction, and its children inherit it:

```smarty
{scaffold dir="rtl"}
    …
    {row dir="ltr"}{text}This row stays left to right{/text}{icon name=arrow-right}{/row}
{/scaffold}
```

## What is mirrored

- **Layout.** `row`s place their children from the right; `spacer`, `justify` and `align` work mirrored.
- **Text.** Text starts at the right edge (`align=center` stays centered). Field labels, placeholders and the text
  inside `input`/`textarea` are right-aligned.
- **App bar.** The back button moves to the right with its arrow pointing right. The title is right-aligned and the
  actions move to the left.
- **Scaffold.** The FAB sits at the bottom left.
- **Icons.** Direction icons are mirrored: `back` ⇄ `forward`, `arrow-left` ⇄ `arrow-right`, and
  `chevron-left` ⇄ `chevron-right`. Other icons, such as `search`, `trash` or `check`, are not. In a `button` with
  an icon, the icon goes after the label.

`Phpn\Ui\Widget::$rtl` holds the direction of each widget after layout, for custom widgets.

## Text: bidi and Arabic shaping

The renderers draw code points one at a time: stb_truetype in the software renderer, and cairo's toy text API on
X11. Neither has a shaping engine, so phpn does two things in PHP (`Phpn\Ui\Bidi`, `lib/Ui.php`) before drawing:

- **Bidi ordering.** This is a subset of the Unicode Bidirectional Algorithm (UAX #9). It resolves:
  - strong letter types;
  - European and Arabic-Indic numbers (`2026` stays left to right inside Arabic text);
  - neutrals between runs (they take the direction of their neighbours, else of the paragraph);
  - mirrored brackets.

  The paragraph direction is the widget's direction. A line such as `هذا نص عربي مع كلمة English ورقم 2026.`
  comes out in the right visual order.
- **Arabic contextual forms.** Each letter is replaced by its isolated, initial, medial or final form from the
  Arabic Presentation Forms blocks (U+FB50–U+FDFF and U+FE70–U+FEFF), joining by the letter's joining type. Lam
  followed by alef becomes the lam-alef ligature. Hebrew needs no shaping.

Editing works on the logical text:

- The caret and the selection are drawn at their visual positions.
- A click puts the caret at the nearest visual position.
- Left and Right move by logical character. They move through the text in memory order, which inside a
  right-to-left run is the opposite of the visual direction.

### Fonts

The software renderer takes any glyph from U+0590 up that the main UI font lacks from a fallback font:

- DejaVu Sans, Noto Sans/Naskh Arabic, Noto Sans Hebrew, Noto Sans CJK or FreeSans on Linux;
- the system Noto fonts on Android;
- Segoe UI, Tahoma or Microsoft YaHei on Windows;
- SF Arabic, Arial Unicode or Arial Hebrew on macOS.

`PHPN_UI_FONT_FALLBACK=/path/a.ttf;/path/b.ttc` replaces the system fallback list (useful for reproducible rendering). Each fallback font is scaled to the main
font's size, and there is no kerning between glyphs from different fonts.

## Limits

This is enough for interface text: labels, buttons, short messages, mixed Arabic/Hebrew and Latin with numbers. It
is not a full text engine:

- No explicit embeddings, overrides or isolates (the controls U+202A–U+202E and U+2066–U+2069 are not interpreted). There is no
  per-paragraph direction detection inside one widget: the widget's direction is the paragraph direction.
- No OpenType shaping. Arabic uses the presentation forms, so there are no font-specific ligatures beyond lam-alef,
  and no kashida. Combining marks (harakat) are drawn after their letter without positioning. Scripts that need
  real shaping (Devanagari, Thai, Myanmar …) are not supported.
- Line breaking in wrapped text happens at spaces in logical order, and each line is then reordered on its own.
- **X11.** Text goes through cairo's toy text API, which picks one font face per call and has no per-glyph fallback.
  Arabic or Hebrew show only if the selected font (DejaVu Sans by default) has those glyphs; it does for both.
- **Native text.** Native widgets (the web's hidden input, the phone keyboards) keep their own bidi handling. Only
  what phpn draws is affected.
- **Mirroring.** Custom widgets that draw directional graphics themselves must check `$this->rtl`.

See `tests/cases/71_a11y_rtl` (the `/rtl` page) and the gallery's right-to-left page (Overlays → Tabs → More).
