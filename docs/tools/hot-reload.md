# Hot reload

```bash
bin/phpn dev            # main.php
```

When a project file (`.php`, `.tpl`, `lang/*.json`) changes, the app is rebuilt and restarted with its state preserved.

| Preserved | |
|---|---|
| Page stack | open routes |
| Dark mode, locale | `$app->dark`, `$app->locale` |
| Stores | `public` properties |
| Components | `{state}` values |
| Forms | entered values |

Rebuilds are fast: the program's C is compiled with `-O0` (the runtime is compiled once with `-O2` and cached).
`phpn dev -O2` gives an optimized build, e.g. to check performance.

A compile error is printed in the terminal; once the file is fixed, the app reopens with the last saved state.

State is passed through the `PHPN_DEV_STATE` file. The process restarts (the window reopens) — code is not
swapped in memory.

## Android: `phpn dev --target android`

```bash
cd my-app
phpn dev --target android                       # adb: install, start, reload on change
phpn dev --target android --port 9000 --package com.example.app
phpn dev --target android --lan                 # a phone on the same Wi-Fi, without adb
phpn dev --target android-x86_64                # the x86_64 emulator images (native, no translation)
```

The first build is a **dev APK**. With `adb` (from `$ADB`, `$ANDROID_HOME/platform-tools` or `PATH`) and a device
or emulator connected, it is installed and started, `adb reverse tcp:PORT tcp:PORT` lets the app reach the dev
server on its own `127.0.0.1`, and the app's output (`logcat`, tag `phpn`) is shown in the terminal. With several
devices, choose one with `ANDROID_SERIAL`. Without adb (or with `--no-adb`), install the APK yourself — its path
is printed.

When a `.php`, `.tpl` or `.json` file changes, only the app library is rebuilt (`-O0`) and served; the
running app downloads it and swaps it in **without reinstalling or restarting the process**. The state is kept as on
the desktop (pages, dark mode, locale, stores, component state, forms) and so is the app's data (database, files):
it is the same installed app. A build error is printed in the terminal; the app keeps running the last good build.

How it works: the dev APK starts `libphpndev.so` (`runtime/android/dev_loader.c`) instead of the app. It loads the
app library (`libphpnapp.so`, the same file as in a release APK) and passes the activity's callbacks on to it.
Every 0.5 s it asks the dev server (`GET /__phpn/build`) for the build id; when that changes it downloads
`/__phpn/app-<build>.so` into the app's `files/phpn-dev/`, the old build gets a `close` event (its program saves
the state and returns), and the new library — a fresh copy of the runtime — is started on the same window.
The state file is `files/phpn-dev/state-<session>.json`; if the app is closed and opened again during the same
`phpn dev` session, it starts from the newest downloaded build with that state, and a new session starts clean.

| Option | |
|---|---|
| `--port 8100` | Dev server port (on this machine and, through `adb reverse`, on the device) |
| `--lan` | Listen on all interfaces and let the app try this machine's LAN address too: a phone on the same network, no cable. Open `http://<address>:<port>/` on the phone to download the dev APK. Anyone on the network can download your builds |
| `--reinstall` | Rebuild and reinstall the whole APK on every change (the app restarts, the state is still restored) — a fallback if swapping builds misbehaves |
| `--no-adb` | Do not use adb even if it is installed |
| `-o dev.apk` | Where to write the dev APK |
| `--package`, `--name`, `--icon`, `--permission` | As for `phpn apk`. `INTERNET` is always added |
| `-O1` … | Optimization level of the app code |

The app tries the dev server at `127.0.0.1` (adb reverse), `10.0.2.2` (the emulator's address of this machine)
and, with `--lan`, this machine's LAN address. The dev APK is signed with the same debug key as `phpn apk`, so it
installs over (and keeps the data of) an app built with `phpn apk` — but not over one signed with your release key
(`adb uninstall` it first; that deletes its data).

Limitations:

- UI apps only (`Phpn\App`); console programs: `phpn run --target android-arm64`.
- One ABI per dev APK: `--target android` is ARM64 (phones; x86_64 emulator images of API 30+ translate it),
  `--target android-x86_64` builds for the x86_64 emulator images natively (faster).
- New permissions or a new icon/name need the APK reinstalled: restart `phpn dev` (or use `--reinstall`).
- Old builds stay loaded in the process (a program's thread may still be finishing when the next one starts), so
  memory grows a little with every reload; reopening the app resets it.
- A crash (PHP fatal error) ends the app process as on a release build; open the app again — it starts from the
  newest build.
- The dev APK is for development only: it downloads and runs code from the dev server. Build releases with `phpn apk`.

`php tests/android_dev/run.php` tests this without a device: the loader on Linux (mock NDK headers, stand-in app
libraries) against the real dev server router, its HTTP client as a static android-arm64 binary under qemu (and as
an android-x86_64 binary, run directly), and `phpn dev --target android --no-adb` (and `--target android-x86_64`) on
a sample project. On a real emulator, the CI job `android-emulator` (`tools/ci-android-emulator.sh`, see
[Android](../platforms/android.md#emulator-test-ci)) runs `phpn dev --target android-x86_64` on the Tasks example,
edits a template and checks from logcat and screenshots that the new build was swapped in with the state kept.

## Browser: `phpn serve-web`

```bash
cd my-app
phpn serve-web                 # http://localhost:8000
phpn serve-web --port 3000 -o dist
```

The app is built for the WebAssembly target (`-O1` by default, `-O0`…`-O3` to change) and served
with `php -S`. When a `.php`, `.tpl` or `.json` file changes, it is rebuilt and the open page
reloads itself. The database lives in IndexedDB, so data survives the reload. If the build fails,
the error is shown at the bottom of the page and the last good build keeps running.

While developing, the service worker is disabled so a cached build is never served.

![serve-web: start, live reload, build error](../screenshots/serve-web.png)
