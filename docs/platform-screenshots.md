# Screenshots on every platform

The same two examples — the widget gallery (`examples/gallery`) and the Tasks app (`examples/tasks`) — captured
by CI on each platform from one PHP code base. The pictures are refreshed automatically whenever the examples, the
UI library (`lib/View.php`, `lib/Ui.php`) or a UI backend (`runtime/ui_*`) change on `main`.

| Platform | How it is captured |
|---|---|
| Android | x86_64 emulator (API 30, Pixel 5 profile), the APKs from `phpn apk`, driven with `adb` taps |
| iOS | iPhone simulator, the Xcode projects from `phpn ios`, scripted input (`PHPN_UI_SCRIPT`) |
| Web | the WebAssembly build (`phpn build --target web`) in headless Chromium, phone-sized viewport |
| Linux | the headless backend (`--ui headless`), the same script as iOS: the reference rendering |

The desktop backends are captured too (not composited here; workflow artifacts `desktop-linux`, `desktop-windows`,
`desktop-macos`): the gallery on X11 under Xvfb, on Win32 under wine + Xvfb and on Cocoa on a macOS runner, driven by
`tools/desktop-gallery-demo.txt` (text selection, Tab focus, wheel) and captured by `tools/desktop-screens.sh`.

## Side by side

![Gallery (light and dark) and Tasks on Android, iOS, the web and Linux](https://abbosjon-dev.github.io/phpn/screens/compare.png)

One screen on every platform:
[Basics](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-basics-light.png) ·
[Inputs](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-inputs-light.png) ·
[Overlays](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-overlays-light.png) ·
[Lists](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-lists-light.png) ·
dark: [Basics](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-basics-dark.png) ·
[Inputs](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-inputs-dark.png) ·
[Overlays](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-overlays-dark.png) ·
[Lists](https://abbosjon-dev.github.io/phpn/screens/compare-gallery-lists-dark.png) ·
[Tasks](https://abbosjon-dev.github.io/phpn/screens/compare-tasks.png)

## Android

![The gallery tabs (light and dark) and Tasks on Android](https://abbosjon-dev.github.io/phpn/screens/android.png)

## iOS

![The gallery tabs (light and dark) and Tasks on iOS](https://abbosjon-dev.github.io/phpn/screens/ios.png)

## Web

![The gallery tabs (light and dark) and Tasks in the browser](https://abbosjon-dev.github.io/phpn/screens/web.png)

## Linux (headless)

![The gallery tabs (light and dark) and Tasks, headless backend](https://abbosjon-dev.github.io/phpn/screens/linux.png)

A platform whose CI job failed shows "no screenshot" cells. The single screenshots are under
`screens/<platform>/<name>.png` (for example
[screens/android/gallery-lists-dark.png](https://abbosjon-dev.github.io/phpn/screens/android/gallery-lists-dark.png)),
and [screens/index.json](https://abbosjon-dev.github.io/phpn/screens/index.json) names the commit they were taken from.

## How it works

The workflow `.github/workflows/screenshots.yml` runs one job per platform; each drives the apps through the same
screens and uploads its screenshots:

- `tools/ios-gallery-demo.txt` — the gallery script for the iOS simulator and the headless Linux run
  (`tap`, `wait`, `mark NAME`: CI takes a simulator screenshot at each mark; `shot NAME.png` in headless);
  `tools/ios-tasks-demo.txt` the same for the Tasks screen.
- `tools/ci-android-screens.sh` — the same taps on Android, in dp, converted to screen pixels with the app's
  `UI: WxH pixels at X,Y, density D` logcat line.
- `tools/web-screens.js` — the same taps in Playwright.
- `tools/compose-screens.py` — the per-platform strips and the comparisons above.

The last job force-pushes the result as a single commit to the `screenshots` branch and copies it to `screens/` on
`gh-pages`. Because `mkdocs gh-deploy` replaces the whole `gh-pages` branch, the docs workflow puts the contents of
the `screenshots` branch back into the site on every deploy. Coordinates can be checked without a device:

```bash
php bin/phpn build examples/gallery --ui headless -o /tmp/x/gallery
(echo "resize 402 778"; cat tools/ios-gallery-demo.txt) > /tmp/x/s.txt
cd /tmp/x && PHPN_UI_SCALE=3 PHPN_UI_SCRIPT=s.txt ./gallery      # basics-light.png ... basics-dark.png
```
