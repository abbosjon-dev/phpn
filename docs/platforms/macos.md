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
`screencapture`, and runs `tests/cases/54_desktop_input` on the Cocoa backend.

!!! warning
    The macOS port is only compiled and tested in CI (`macos-latest`); it has not been tested by hand on a real Mac.
