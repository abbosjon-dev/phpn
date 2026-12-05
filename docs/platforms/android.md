# Android

```bash
bin/phpn apk main.php -o tasks.apk --name "Tasks"
bin/phpn aab main.php -o tasks.aab --name "Tasks" --package com.example.tasks --icon icon.png \
    --version-code 3 --version-name 1.2 --keystore release.jks --alias upload
bin/phpn build --target android-arm64 app.php -o app   # static ARM64 binary
bin/phpn run --target android-arm64 app.php            # through qemu-aarch64
bin/phpn apk main.php --target android-x86_64 -o tasks-x86_64.apk   # x86_64 APK: emulators, Chromebooks
```

## ABIs

| Target | APK `lib/` | For |
|---|---|---|
| `android-arm64` (default) | `arm64-v8a` | phones and tablets |
| `android-x86_64` | `x86_64` | the x86_64 emulator images (fast with KVM/HVF), Chromebooks |

An APK carries one ABI. The x86_64 emulator images of API 30+ can also run the ARM64 APK through binary
translation, but slower; build with `--target android-x86_64` for the emulator. `phpn dev --target android-x86_64`
does the same for hot reload. A static `android-x86_64` binary (`phpn build --target android-x86_64`) runs directly
on x86_64 Linux (`phpn run --target android-x86_64`, `php tests/run.php --target android-x86_64`).

## Requirements

| What | Value |
|---|---|
| `ANDROID_NDK_HOME` | NDK r27 |
| `ANDROID_HOME` | `platforms;android-34`, `build-tools;34` |
| JDK | for `apksigner` |
| `bundletool` | AAB only |

Release signing passwords: `PHPN_KS_PASS`, `PHPN_KEY_PASS` (never on the command line). Without a keystore, `apk` signs with a debug key.

## Libraries (built once)

```bash
tools/build-sqlite-android.sh sqlite-amalgamation-3460100   # PDO SQLite, db()
tools/build-pcre2-android.sh pcre2-10.44                    # preg_*
PHPN_TARGET=android-arm64 tools/build-mbedtls.sh mbedtls-3.6.2   # https://
```

Output goes to `~/.cache/phpn/android-arm64/` and is linked automatically. For the x86_64 ABI, run the same
scripts with `PHPN_TARGET=android-x86_64` (output: `~/.cache/phpn/android-x86_64/`).

## APK layout

| Program type | APK |
|---|---|
| UI (`.tpl` or `Phpn\Ui`) | NativeActivity: `libphpnapp.so` + manifest, no Java/dex (with `push_subscribe()`: a small `classes.dex` with the UnifiedPush receiver — [remote push](../ui/notifications.md#remote-push)) |
| Console | Java Activity + JNI, output shown on screen |

UI backend: software renderer + ANativeWindow, touch, on-screen keyboard, dpi, back button, stdout → logcat.
A frame locks the window with the bounding box of its damaged rectangles and fills the box the lock returns
(the whole buffer when the previous frame could not be kept).
The UI is laid out in the activity's content rect (the screen without the status and navigation bars, and without
the on-screen keyboard); the bars' areas repeat the UI's edge pixels. Each change is logged
(`UI: WxH pixels at X,Y, density D`, tag `phpn`). The bars' icons follow those areas: dark icons over a light
app bar/background, light icons in dark mode (`system bars: …` in logcat).
On-screen keyboard: tapping an input shows it (the UI shrinks above it), Enter or tapping elsewhere hides it, Back
hides it first; a tap on the focused input brings it back. Text comes from the keyboard's input connection, so any
language works (Cyrillic, accents, word suggestions); keys from a hardware keyboard or `adb shell input`
work too.
Font: Roboto. The `INTERNET` permission is added automatically when the network is used. Extra permissions: `--permission CAMERA`.

`tools/apk-info.sh app.apk` shows APK contents and signature.

## Not available

`curl_*`, PostgreSQL, MySQL. HTTPS works through `http()` (mbedTLS).

## Emulator test (CI)

The `android-emulator` job in `.github/workflows/ci.yml` boots an x86_64 emulator (API 30, `pixel_5` profile, KVM)
with `reactivecircus/android-emulator-runner` and runs `tools/ci-android-emulator.sh`:

1. installs and launches the Tasks example (`--target android-x86_64`), adds a task with `adb shell input`
   (tap/text) and checks the screenshot, that the process is alive and that logcat has no crash;
2. turns the soft keyboard back on: checks the system bars' icons (dark in the light theme), that tapping the
   task field shows the keyboard and shrinks the UI, that typed text reaches the field and that Back/Enter hide
   the keyboard; sends `o'zbek привет` through ADBKeyBoard (an IME that commits text received with
   `am broadcast`), then switches to dark mode on the Settings page and checks the bars' icons are light;
3. starts `phpn dev --target android-x86_64` (it installs the dev APK and sets up `adb reverse`), changes
   `views/pages/Home.tpl`, waits for `hot reload: build …` in logcat and checks that the app bar changed while
   the state (the selected filter) and the process were kept.

Screenshots, logcat and the dev server log are uploaded as the `android-emulator` artifact. Taps are in the app's
logical pixels (dp) and mapped with the density and position the app logs (`UI: WxH pixels at X,Y, density D`);
the layout was measured with the headless backend. The script works against any device or emulator:

```bash
php bin/phpn apk examples/tasks --target android-x86_64 -o tasks.apk --package com.example.tasks
tools/ci-android-emulator.sh tasks.apk out/        # ADB=..., PHPN_TARGET=android-arm64 for an ARM device
```

!!! note "Test status"
    The full test suite passes on ARM64 under qemu and on x86_64 (static binaries run directly); APKs are checked
    with `aapt2`. The emulator job is new (`continue-on-error` until it has run green); not yet tested on a real
    device. A static binary under qemu cannot resolve DNS — use an IP address when testing.
