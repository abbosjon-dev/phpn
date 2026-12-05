# Text input

![Text area with its context menu](../screenshots/gallery-text.png)

Single-line fields are `{input}` ([Widgets](widgets.md#controls), [Forms](forms.md)). This page covers the
multi-line `{textarea}`, context menus, and input methods (IME). It also lists how much of each works on each platform.

## Text area

```smarty
{state $notes = '', $f = form(feedback: 'required|min:10|max:280')}

{textarea bind=$notes rows=3 max_rows=6 hint="Notes"}
{textarea form=$f name=feedback label="Feedback" rows=2 max_rows=5 maxlength=280 submit={$f->submit(send)}}
```

| Attribute | Meaning |
|---|---|
| `bind` | two-way binding (or `form=$f name=…`, like `{input}`: the value, the error under the box, `$f->submit()`) |
| `rows` | visible lines when empty (default 3) |
| `max_rows` | the box grows with its text up to this many lines, then scrolls (default: `rows`, a fixed height) |
| `maxlength` | at most this many characters (typing, paste and IME commits are cut); a `12/280` counter is shown |
| `hint`, `label` | placeholder (drawn while empty) and the label above the box |
| `submit` | Ctrl+Enter (Cmd+Enter on macOS/iOS) runs it, with `$value` |
| `change` | after every edit, with `$value` |
| `disabled`, `readonly` | as for `{input}` |

Editing:

- **Wrapping.** Lines wrap at word boundaries; a word wider than the box is broken.
- **Enter** inserts a line break; Ctrl/Cmd+Enter submits.
- **Up/Down** move by visual line and keep the column (the x position) across short lines.
- **Home/End** go to the start or end of the visual line; with Ctrl/Cmd they go to the start or end of the text.
- **PageUp/PageDown** move by one visible screen.
- **Selection.** Shift with any of these keys selects across lines, as does dragging with the mouse. A double click
  selects a word.
- **Scrolling.** The box scrolls with the mouse wheel and while drag-selecting past its edge. The caret is always
  kept visible.
- Ctrl+A/C/X/V work as in `{input}`.

The low-level `Phpn\Ui\TextArea` widget (for apps without `.tpl` views) uses the same `Phpn\Ui\TextEdit` engine
with `multiline = true`.

## Context menus

A right click (desktop and web), or a long press of 0.5 s (Android, iOS, and touch on the web), on a text field opens
**Cut / Copy / Paste / Select all**. Items that cannot apply are disabled: Cut and Copy need a selection, password
fields never copy, and read-only fields cannot be cut or pasted into. The shortcuts are shown beside the items (⌘ on
macOS/iOS). On a touch screen, the long press first selects the word under the finger.

To translate the items, add `menu.cut`, `menu.copy`, `menu.paste` and `menu.select_all` to `lang/*.json`.

Any node can have its own menu:

```smarty
{card padding=14}
    {text}A card with its own menu{/text}
    {menu}
        {item icon=copy tap={copyNote()}}Copy{/item}
        {item icon=star shortcut="Ctrl+S" tap={star()}}Star{/item}
        {divider}
        {item icon=trash disabled}Delete{/item}
    {/menu}
{/card}
```

The menu opens at the pointer and is kept inside the window: near the right or bottom edge it opens to the left or
upwards. To use it from the keyboard:

- Up/Down move the highlight and skip disabled items.
- Home/End jump to the first or last item.
- Enter or Space activates the highlighted item.
- Escape, or a click outside the menu, closes it.

A node with its own `hold=` action keeps its long press, so on touch screens its menu does not open.

## Input methods (IME)

Chinese, Japanese and Korean input methods, dead keys and phone keyboards compose text before committing it. While
text is being composed, the field shows it at the caret, **underlined**, and it is not part of the value: `change`
does not fire and `bind` is not updated. When the input method commits, the text is typed normally, replacing the
selection and respecting `maxlength`. A cancelled composition leaves the field as it was.

The focused field reports its caret rectangle to the platform, so the candidate window opens next to the text.

| Platform | Composition | Caret rect |
|---|---|---|
| X11 | XIM/XIC: `XIMPreeditCallbacks` (preedit drawn by the app), else over-the-spot or root-window style; committed text via `Xutf8LookupString` | `XNSpotLocation` |
| Windows | `WM_IME_STARTCOMPOSITION` / `WM_IME_COMPOSITION` (`GCS_COMPSTR` + cursor, `GCS_RESULTSTR`) / `WM_IME_ENDCOMPOSITION` | `ImmSetCompositionWindow`, `ImmSetCandidateWindow` |
| macOS | `NSTextInputClient` (`setMarkedText`, `insertText`, `unmarkText`, `firstRectForCharacterRange`) | `firstRectForCharacterRange` |
| Web | `compositionstart` / `compositionupdate` / `compositionend` on the hidden input | the hidden input is moved to the caret |
| Android | the composing span of the `InputConnection` (`BaseInputConnection.getComposingSpanStart/End`) | — |
| iOS | not supported: the view implements `UIKeyInput` only (no marked text); committed text works | — |

### Scripted input

`PHPN_UI_SCRIPT` ([Gestures](gestures.md), `runtime/ui_script.c`) can drive all of this:

| Command | Effect |
|---|---|
| `rclick X Y` | right mouse button click (opens a context menu) |
| `longpress X Y [MS]` | a finger held for MS ms (default 600), then released |
| `compose TEXT [CARET]` | IME preedit TEXT, caret at character CARET (default: the end); `compose ""` cancels |
| `commit TEXT` | ends the composition and types TEXT |
| `dump ime` | prints `ime: X Y W H`, the caret rect last reported to the input method |
| `key ctrl+Enter` | submits a text area |

```text
tap 180 98
text ab
compose に
compose 日本 1
dump ime
commit 日本
```

See `tests/cases/69_textarea_menu` and `tests/cases/70_dnd_ime`.

## What was verified

| Platform | Text area, menus | Right click / long press | IME |
|---|---|---|---|
| Headless (tests) | yes | yes (`rclick`, `longpress`) | yes (`compose`, `commit`) |
| X11 | yes (Xvfb) | yes | XIM is opened and committed text works. The preedit callbacks were not exercised, because no input method server was available. |
| Windows | yes (wine) | yes (a real right click, then keyboard navigation) | builds and runs. The IME messages were not exercised under wine. |
| Web | yes | yes (Playwright: the right click is a button-3 pointer event; the browser's own menu is suppressed) | yes (Playwright: composition events reach the field, and the hidden input sits at the caret) |
| macOS | written to the AppKit API, not compiled here (no macOS toolchain) | `rightMouseDown` | `NSTextInputClient`, not compiled here |
| Android | yes, via long press | long press | the composing span is shown. Written to the NDK API, not compiled here. |
| iOS | yes, via long press | long press | committed text only |
