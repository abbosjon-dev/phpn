# iOS

!!! warning "Experimental — not yet tested on a real iPhone/iPad"
    CI (macOS runner) exports `examples/tasks`, builds it with Xcode for the iOS simulator, installs and
    launches it, then drives it with scripted input (`PHPN_UI_SCRIPT=tools/ios-ui-demo.txt`: three tasks
    added through the sheet, one ticked) and takes the screenshot below. Real finger touches and real
    devices have not been tested yet.
    Reports and fixes are welcome.

![Tasks app in the iOS simulator (CI)](../screenshots/tasks-ios.png){ width="300" }

`phpn ios` does not build the app itself (that needs Apple's toolchain). It writes a ready-to-open Xcode project
folder; this works on any OS, so the export can run on Linux and the build on a Mac.

```bash
bin/phpn ios main.php -o TasksIOS --name "Tasks" --bundle-id com.example.tasks \
    --pcre2-src pcre2-10.44            # recommended: preg_* support (see below)
```

Then, on a Mac:

```bash
cd TasksIOS
brew install xcodegen
xcodegen                     # creates Tasks.xcodeproj from project.yml
open Tasks.xcodeproj         # choose a simulator or device, set your Team under Signing & Capabilities, Run
# or, from the command line:
xcodebuild -project Tasks.xcodeproj -scheme Tasks -sdk iphonesimulator -configuration Debug build
```

## Requirements

| What | Value |
|---|---|
| Export | any OS with PHP 8.1+ (only writes files) |
| Build | macOS, Xcode 15 or newer |
| Project generator | [XcodeGen](https://github.com/yonaskolb/XcodeGen) (`brew install xcodegen`) |
| Deployment target | iOS 15.0, arm64 devices (simulator: Apple Silicon Mac) |
| Signing | your Apple developer team (free personal team works for your own device) |

## Options

| Option | Default | Meaning |
|---|---|---|
| `-o Dir` | `<project>-ios` | output folder |
| `--name "App"` | project directory name | home-screen name; the Xcode target name is derived from it (letters and digits only) |
| `--bundle-id com.example.app` | `com.example.<name>` | `PRODUCT_BUNDLE_IDENTIFIER` |
| `--icon icon.png` | the phpn icon | PNG; resized to the 1024×1024 opaque App Store icon |
| `--version-name 1.1`, `--version-code 2` | `1.0`, `1` | `MARKETING_VERSION`, `CURRENT_PROJECT_VERSION` |
| `--pcre2-src DIR` | `PHPN_PCRE2_SRC` | PCRE2 source tree, compiled by Xcode (no JIT) |

Running `phpn ios` again replaces `Sources/`, `Resources/` and `Vendor/`; run `xcodegen` again afterwards.
Do not edit the exported files by hand — change the PHP code and export again. The export is deterministic.

## What is in the folder

| Path | Contents |
|---|---|
| `Sources/App/app.c` | the PHP program compiled to C, with `-DPHPN_LIB` (entry point `phpn_app_main` instead of `main`) |
| `Sources/phpn/` | the runtime C files the program needs (same module detection as `phpn build`), `main.m` (UIKit app host), `ui_soft.c` + `ui_ios.m` (UI) |
| `Resources/` | DejaVu Sans fonts (UI programs), `Assets.xcassets` (icon), `cacert.pem` (when https is available) |
| `Vendor/` | PCRE2 sources (`--pcre2-src`) or prebuilt static libraries per SDK |
| `Info.plist`, `project.yml`, `README.md` | app metadata (scene manifest, orientations), XcodeGen spec, build instructions |

Build settings mirror `phpn build`: `-std=gnu11` (`GCC_C_LANGUAGE_STANDARD`), `-O2` in Release, generated code
without warnings, ARC for the Objective-C files, `libsqlite3.tbd` (system SQLite) for `db()`/PDO, UIKit and
QuartzCore frameworks.

## How it works

- `main.m` contains the real `main()`: `UIApplicationMain` with a scene delegate. The PHP program runs on a
  background thread (16 MB stack), like on Android; its event loop blocks in `poll()` on a mutex/condition-variable
  queue that the main thread fills with touches, keyboard input and size changes.
- UI: the software renderer (`ui_soft.c`, the same one Android, Windows, macOS and the web use) draws into a
  pixel buffer; `present()` turns it into a `CGImage` and hands it to the main thread, which shows it as the
  layer contents of a `UIView`. Logical pixels are iOS points (`ui_scale` = screen scale).
- The view covers the safe area (notch, home indicator) and shrinks above the on-screen keyboard; rotation and
  keyboard changes send `resize` events. The margins are filled with the colors of the frame's top and bottom rows.
- Touch: the first finger becomes `down` / `move` / `up` in physical pixels (as on Android).
- Keyboard: a hidden `UIKeyInput` view; `__ui_keyboard(true/false)` shows/hides it. Text, `Enter` and
  `Backspace` come from the on-screen keyboard; arrows, Tab, Escape, Delete, Home/End and Cmd/Ctrl shortcuts from a
  hardware keyboard.
- Working directory: the app's `Documents` folder, so `app.db` (SQLite) and other files persist between launches.
  `TMPDIR` is the app's temporary folder.
- Fonts: iOS system fonts are not TTF files at known paths, so DejaVu Sans is bundled and `PHPN_UI_FONT` /
  `PHPN_UI_FONT_BOLD` point at it.
- Console programs (no UI) show their output in a read-only text view; it also goes to the Xcode console.
  `echo` output of UI programs goes to the Xcode console.
- When a UI program's loop ends (for example the root page's back action), the app exits.

## Libraries

| Library | iOS source |
|---|---|
| SQLite (`db()`, PDO SQLite) | system `libsqlite3` |
| PCRE2 (`preg_*`) | `--pcre2-src` (recommended) or `PHPN_TARGET=ios[-simulator] tools/build-pcre2-android.sh` |
| mbedTLS (https in `http()`) | `PHPN_TARGET=ios` and `PHPN_TARGET=ios-simulator tools/build-mbedtls.sh mbedtls-3.6.2` |

Without PCRE2, `preg_*` throws at run time — and the database layer uses it, so apps with `db()` need it.
PCRE2 from source is the simplest route: Xcode compiles it for device and simulator alike (without JIT, which iOS
does not allow):

```bash
curl -LO https://github.com/PCRE2Project/pcre2/releases/download/pcre2-10.44/pcre2-10.44.tar.bz2
tar xf pcre2-10.44.tar.bz2
bin/phpn ios main.php --pcre2-src pcre2-10.44
```

Prebuilt static libraries are read from `~/.cache/phpn/ios/` (device) and `~/.cache/phpn/ios-simulator/`
(simulator) and copied into `Vendor/`. The `ios` branches of the build scripts need a Mac (`xcrun`) and are untested.

### HTTP client

`http()` uses phpn's own socket transport, not `NSURLSession`:

- without mbedTLS for iOS (the default): `http://` only, `https://` throws `FetchError`;
- with `~/.cache/phpn/ios/mbedtls` present at export time: `https://` through mbedTLS; the exporter bundles a CA
  certificate file (`PHPN_CA_FILE`, `/etc/ssl/certs/ca-certificates.crt` or `/etc/ssl/cert.pem` of the exporting
  machine) as `cacert.pem`, because iOS has no CA bundle file. Build mbedTLS for the simulator SDK as well, or the
  simulator build fails to link.

Plain BSD sockets are not subject to App Transport Security, so `http://` works without ATS exceptions. The
`NSLocalNetworkUsageDescription` key is added when the program uses the network (iOS asks before LAN access).

## Limitations

- **Not yet tested on a device or simulator** (see the warning above).
- No back gesture: navigation uses the app's own back buttons (an edge swipe could quit the app at the root page).
- Single touch only; no pinch/scroll-wheel events (scrolling works by dragging, as on Android).
- No `curl_*`, PostgreSQL or MySQL; `pcntl_fork` / multi-process servers are not available on iOS.
- The app runs while in the foreground; iOS may suspend it in the background (no background tasks).
- One window/scene (`UIApplicationSupportsMultipleScenes` is off).
