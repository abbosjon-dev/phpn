# Android

```bash
bin/phpn apk main.php -o tasks.apk --name "Tasks"
bin/phpn aab main.php -o tasks.aab --name "Tasks" --package com.example.tasks --icon icon.png \
    --version-code 3 --version-name 1.2 --keystore release.jks --alias upload
bin/phpn build --target android-arm64 app.php -o app   # static ARM64 binary
bin/phpn run --target android-arm64 app.php            # through qemu-aarch64
```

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

Output goes to `~/.cache/phpn/android-arm64/` and is linked automatically.

## APK layout

| Program type | APK |
|---|---|
| UI (`.tpl` or `Phpn\Ui`) | NativeActivity: `libphpnapp.so` + manifest, no Java/dex |
| Console | Java Activity + JNI, output shown on screen |

UI backend: software renderer + ANativeWindow, touch, on-screen keyboard, dpi, back button, stdout → logcat.
Font: Roboto. The `INTERNET` permission is added automatically when the network is used. Extra permissions: `--permission CAMERA`.

`tools/apk-info.sh app.apk` shows APK contents and signature.

## Not available

`curl_*`, PostgreSQL, MySQL. HTTPS works through `http()` (mbedTLS).

!!! note "Test status"
    The full test suite passes on ARM64 under qemu; APKs are checked with `aapt2`. Not tested on a real
    device. A static binary under qemu cannot resolve DNS — use an IP address when testing.
