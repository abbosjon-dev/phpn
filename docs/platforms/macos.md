# macOS

```bash
brew install php pcre2 pkg-config
bin/phpn build main.php -o my-app
```

Clang, Mach-O. Generators work on ARM64 and x86_64. UI is Cocoa (NSWindow + CGImage, Retina, trackpad).

Desktop integration: a menu bar (app menu with About / Hide / Quit, Edit with Cut / Copy / Paste / Select All,
Window with Minimize / Zoom / Full Screen), Cmd shortcuts (Cmd+Left/Right = Home/End), `NSPasteboard`, I-beam /
hand cursors, smooth trackpad scrolling (also horizontal), live relayout while resizing, fullscreen, minimum size,
the backing scale followed across screens ([Desktop behaviour](../ui/phpn-ui.md#desktop-behaviour)). CI
(screenshots workflow, `desktop-macos`) runs the gallery with `PHPN_UI_SCRIPT` and captures it with
`screencapture`, and runs `tests/cases/54_desktop_input` on the Cocoa backend. With `PHPN_UI_SCRIPT` set, the window
keeps the size the app asked for even when it is taller than the screen (AppKit would shrink it, and the script's
coordinates — the gallery's bottom tabs at y=728 — would miss; on a small CI display the bottom of the window is then
off-screen in the screen captures, while the app's own `shot` frames are whole), and the real mouse is ignored. The
job checks the app's frames with `tools/check-desktop-shots.php` (the asked size; each tapped page differs from the
one before). A frame marks only its damaged rectangles for redrawing (`setNeedsDisplayInRect:`).

!!! warning
    The macOS port is only compiled and tested in CI (`macos-latest`); it has not been tested by hand on a real Mac.
