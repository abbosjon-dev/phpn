# iOS

!!! warning "Experimental — not yet tested on a real iPhone/iPad"
    CI (macOS runner) exports `examples/tasks`, builds it with Xcode for the iOS simulator, installs and
    launches it, then drives it with scripted input (`PHPN_UI_SCRIPT=tools/ios-ui-demo.txt`: three tasks
    added through the sheet, one ticked, a card held mid-swipe, one swiped away, pull to refresh) and takes
    screenshots (the CI artifact `ios-tasks`). Real finger touches, pinch, iPad trackpad/mouse input and real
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
| `--team TEAMID` | none (pick it in Xcode) | `DEVELOPMENT_TEAM` in `project.yml`, so signing survives `xcodegen` — see [Running on an iPhone](#running-on-an-iphone-or-ipad) |

Running `phpn ios` again replaces `Sources/`, `Resources/` and `Vendor/`; run `xcodegen` again afterwards.
Do not edit the exported files by hand — change the PHP code and export again. The export is deterministic.

## What is in the folder

| Path | Contents |
|---|---|
| `Sources/App/app.c` | the PHP program compiled to C, with `-DPHPN_LIB` (entry point `phpn_app_main` instead of `main`) |
| `Sources/phpn/` | the runtime C files the program needs (same module detection as `phpn build`), `main.m` (UIKit app host), `ui_soft.c` + `ui_ios.m` (UI) |
| `Resources/` | DejaVu Sans fonts (UI programs), `Assets.xcassets` (icon), `PrivacyInfo.xcprivacy` (privacy manifest), `cacert.pem` (when https is available) |
| `Vendor/` | PCRE2 sources (`--pcre2-src`) or prebuilt static libraries per SDK |
| `Info.plist`, `project.yml`, `README.md` | app metadata (scene manifest, orientations), XcodeGen spec, build instructions |
| `App.entitlements` | only when the app calls `push_subscribe()`: `aps-environment` (APNs) — see [remote push](../ui/notifications.md#remote-push) |

Build settings mirror `phpn build`: `-std=gnu11` (`GCC_C_LANGUAGE_STANDARD`), `-O2` in Release, generated code
without warnings, ARC for the Objective-C files, `libsqlite3.tbd` (system SQLite) for `db()`/PDO, UIKit and
QuartzCore frameworks.

## How it works

- `main.m` contains the real `main()`: `UIApplicationMain` with a scene delegate. The PHP program runs on a
  background thread (16 MB stack), like on Android; its event loop blocks in `poll()` on a mutex/condition-variable
  queue that the main thread fills with touches, keyboard input and size changes.
- UI: the software renderer (`ui_soft.c`, the same one Android, Windows, macOS and the web use) draws into a
  pixel buffer; `present()` turns it into a `CGImage` and hands it to the main thread, which shows it as the
  layer contents of a `UIView`. Logical pixels are iOS points (`ui_scale` = screen scale). Every frame is copied
  whole (the layer takes a complete immutable image), unlike the damage-only present of the other backends.
- The view covers the safe area (notch, home indicator) and shrinks above the on-screen keyboard; rotation and
  keyboard changes send `resize` events. The margins are filled with the colors of the frame's top and bottom rows.
- Touch: the first finger becomes `down` / `move` / `up` (as on Android), so lists scroll by dragging, with
  inertia, and swipe / long press / pull-to-refresh work the same way. A second finger ends that gesture (an `up`
  off-screen, so nothing is tapped) and sends `pinch` events `{x, y, scale}` until all fingers are lifted — none of
  the built-in widgets uses them yet; custom `Phpn\Ui` widgets can ([events](../ui/phpn-ui.md)).
- iPad trackpad and mouse: two-finger trackpad scrolling and the mouse wheel become `scroll` events (`dy` in lines,
  like on macOS, with a short coast after a flick); the pointer hovering without a click sends `move` (hover
  effects). A click is an ordinary touch.
- Scripted input for automated runs: `PHPN_UI_SCRIPT=file` (in the simulator:
  `SIMCTL_CHILD_PHPN_UI_SCRIPT=… xcrun simctl launch …`) — the same commands as the headless backend
  (`tap`, `down`/`move`/`up`, `swipe X1 Y1 X2 Y2 MS`, `scroll X Y DY`, `pinch X Y SCALE`, `text`, `key`, `wait`,
  `back`) in points relative to the safe area, plus `mark NAME`, which prints `[ui] mark NAME` to stderr so a driver
  can take a screenshot at that moment (see `tools/ios-ui-demo.txt` and the `ios` job in `.github/workflows/ci.yml`).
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

## Running on an iPhone or iPad

The simulator needs no signing. A real device needs the app signed by an Apple developer team; a free Apple ID is
enough for your own devices.

1. **Account.** Xcode → Settings → Accounts → `+` → Apple ID. A free Apple ID gets a *Personal Team*; the paid
   Apple Developer Program ($99/year) is required for TestFlight and the App Store.
2. **Bundle id.** It must be unique across Apple's whole system, so `com.example.*` is usually already taken:
   use a reverse-DNS name you own, e.g. `--bundle-id io.github.yourname.tasks`.
3. **Team id.** Paid accounts: developer.apple.com → Account → Membership details → *Team ID* (10 characters).
   Personal team: open the project once, choose the team under *Signing & Capabilities*, then read the value from
   *Build Settings → Development Team* (or `grep DEVELOPMENT_TEAM Tasks.xcodeproj/project.pbxproj`).
   Export with `--team` so the choice is not lost when `phpn ios` + `xcodegen` regenerate the project:

    ```bash
    bin/phpn ios main.php -o TasksIOS --name Tasks --bundle-id io.github.yourname.tasks \
        --team AB12CD34EF --pcre2-src pcre2-10.44
    cd TasksIOS && xcodegen && open Tasks.xcodeproj
    ```

4. **Device.** Connect it by USB (or the same Wi-Fi after the first pairing), tap *Trust This Computer*, and on
   iOS 16+ turn on Settings → Privacy & Security → *Developer Mode* (the phone restarts).
5. **Run.** Pick the device in Xcode's toolbar and press Run. Signing is automatic (`CODE_SIGN_STYLE=Automatic`):
   Xcode creates the certificate and a development provisioning profile. With a free account the first launch
   fails with *Untrusted Developer*: Settings → General → VPN & Device Management → your Apple ID → Trust.

From the command line (Xcode 15+):

```bash
xcodebuild -project Tasks.xcodeproj -scheme Tasks -configuration Debug \
    -destination 'generic/platform=iOS' -derivedDataPath dd -allowProvisioningUpdates build
xcrun devicectl list devices                                     # device identifier
xcrun devicectl device install app --device <id> dd/Build/Products/Debug-iphoneos/Tasks.app
xcrun devicectl device process launch --device <id> io.github.yourname.tasks
```

Free provisioning (personal team) limits:

- the provisioning profile expires after **7 days** — the app then no longer starts; run it from Xcode again;
- at most 3 apps installed this way per device, and only a few new bundle ids per week;
- no TestFlight, no App Store, no distribution to other people's devices.

`app.db` and other files live in the app's `Documents` folder; reinstalling keeps them, deleting the app removes
them. Xcode → Window → Devices and Simulators → the app → *Download Container* copies them to the Mac.

## TestFlight and the App Store

Requires a paid Apple Developer Program membership.

1. **App record.** In App Store Connect → Apps → `+` → *New App*: platform iOS, name, primary language, the
   bundle id (register it first under Certificates, Identifiers & Profiles → Identifiers, or let Xcode's automatic
   signing do it), and a SKU.
2. **Version.** `--version-name 1.2` is the version users see (`CFBundleShortVersionString`); `--version-code`
   (`CFBundleVersion`) must grow with **every** upload of that version: `--version-code 7`.
3. **Archive** (Release configuration, `-O2`, device architecture):

    ```bash
    bin/phpn ios main.php -o TasksIOS --name Tasks --bundle-id io.github.yourname.tasks --team AB12CD34EF \
        --version-name 1.2 --version-code 7 --pcre2-src pcre2-10.44
    cd TasksIOS && xcodegen
    xcodebuild -project Tasks.xcodeproj -scheme Tasks -configuration Release \
        -destination 'generic/platform=iOS' -archivePath build/Tasks.xcarchive -allowProvisioningUpdates archive
    ```

4. **Export and upload** with an `ExportOptions.plist`:

    ```xml
    <?xml version="1.0" encoding="UTF-8"?>
    <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
    <plist version="1.0">
    <dict>
        <key>method</key><string>app-store-connect</string>  <!-- Xcode before 15.3: app-store -->
        <key>destination</key><string>upload</string>        <!-- or "export": write an .ipa instead -->
        <key>teamID</key><string>AB12CD34EF</string>
        <key>signingStyle</key><string>automatic</string>
        <key>manageAppVersionAndBuildNumber</key><false/>  <!-- keep --version-name / --version-code -->
        <key>uploadSymbols</key><true/>
    </dict>
    </plist>
    ```

    ```bash
    xcodebuild -exportArchive -archivePath build/Tasks.xcarchive -exportOptionsPlist ExportOptions.plist \
        -exportPath build/export -allowProvisioningUpdates
    # without an Apple ID signed in to Xcode (CI): an App Store Connect API key (Users and Access → Integrations)
    #   -authenticationKeyPath AuthKey_KEYID.p8 -authenticationKeyID KEYID -authenticationKeyIssuerID ISSUER-UUID
    ```

    With `destination` = `export` you get `build/export/Tasks.ipa`; upload it with Apple's **Transporter** app
    (Mac App Store) or from Xcode → Window → Organizer → *Distribute App*. (`notarytool` is for macOS apps only and
    is not used for iOS; `altool` uploads are legacy — prefer the two routes above.)
5. **TestFlight.** After processing (usually 5–30 minutes) the build appears under the app's TestFlight tab.
   Internal testers (members of your team, up to 100) can install it right away with the TestFlight app; external
   testers (public link or email, up to 10,000) need a short Beta App Review first. Builds expire after 90 days.
6. **App Store.** Fill in the version page (screenshots for 6.9" iPhone and 13" iPad, since the app supports
   iPad — `TARGETED_DEVICE_FAMILY` is `1,2`), the description, a support URL, a privacy policy URL and the *App
   Privacy* questionnaire, select the build and submit for review.

### Icon, launch screen and Info.plist

- **Icon:** `--icon icon.png` — any PNG; the exporter makes the single 1024×1024 opaque icon (no transparency,
  which App Store Connect rejects) and Xcode derives the smaller sizes. iOS rounds the corners itself.
- **Launch screen:** `UILaunchScreen` is present but empty, so iOS shows the system background color (white or
  black) until the first frame — usually a fraction of a second.
- **Info.plist** is regenerated on every export. What phpn sets:
    - `ITSAppUsesNonExemptEncryption` = `false`, so TestFlight does not ask the export-compliance question for each
      build. That is right for apps without encryption and for ordinary HTTPS; if your app does more (its own
      encryption of user data, for example), check Apple's export compliance guidance and change it.
    - `NSLocalNetworkUsageDescription` when the program uses the network: iOS asks the user before the first
      connection to a device on the local network (a LAN server during development, for example).
    - Orientations: portrait and landscape on iPhone, all four on iPad.
  phpn has no API for the camera, photos, location, contacts or microphone, so no other usage strings are needed.
  To add keys anyway, patch the file after each export:
  `/usr/libexec/PlistBuddy -c "Add :UIRequiresFullScreen bool true" Info.plist`.
- **Privacy manifest:** `Resources/PrivacyInfo.xcprivacy` declares no tracking and no collected data, and the one
  "required reason" API the runtime links: file timestamps (`stat()` behind `file_exists()`, `filemtime()`…,
  reason `C617.1`, files inside the app container). If your app sends user data to a server, declare that in App
  Store Connect's *App Privacy* section.

### Signed builds on GitHub Actions

For uploads from CI, store these as repository secrets: an **Apple Distribution** certificate exported from
Keychain Access as `.p12` (`base64 -i cert.p12 | pbcopy`) → `IOS_P12_BASE64`, its password → `IOS_P12_PASSWORD`;
an **App Store** provisioning profile for the bundle id (developer.apple.com → Profiles) → `IOS_PROFILE_BASE64`;
any random `KEYCHAIN_PASSWORD`; and an App Store Connect API key (role *App Manager*) → `ASC_KEY_P8_BASE64`,
`ASC_KEY_ID`, `ASC_ISSUER_ID`.

```yaml
  ios-release:
    runs-on: macos-15
    steps:
      - uses: actions/checkout@v4
      - run: brew install php xcodegen
      - name: Install the certificate and profile (temporary keychain)
        env:
          IOS_P12_BASE64: ${{ secrets.IOS_P12_BASE64 }}
          IOS_P12_PASSWORD: ${{ secrets.IOS_P12_PASSWORD }}
          IOS_PROFILE_BASE64: ${{ secrets.IOS_PROFILE_BASE64 }}
          KEYCHAIN_PASSWORD: ${{ secrets.KEYCHAIN_PASSWORD }}
        run: |
          KC=$RUNNER_TEMP/signing.keychain-db
          echo -n "$IOS_P12_BASE64" | base64 --decode -o $RUNNER_TEMP/cert.p12
          echo -n "$IOS_PROFILE_BASE64" | base64 --decode -o $RUNNER_TEMP/app.mobileprovision
          security create-keychain -p "$KEYCHAIN_PASSWORD" $KC
          security set-keychain-settings -lut 21600 $KC
          security unlock-keychain -p "$KEYCHAIN_PASSWORD" $KC
          security import $RUNNER_TEMP/cert.p12 -P "$IOS_P12_PASSWORD" -A -t cert -f pkcs12 -k $KC
          security set-key-partition-list -S apple-tool:,apple: -k "$KEYCHAIN_PASSWORD" $KC
          security list-keychain -d user -s $KC
          # Xcode 16+ reads profiles from the first folder, older versions from the second
          for d in "$HOME/Library/Developer/Xcode/UserData/Provisioning Profiles" "$HOME/Library/MobileDevice/Provisioning Profiles"; do
            mkdir -p "$d" && cp $RUNNER_TEMP/app.mobileprovision "$d/"
          done
          # the profile's name, for manual signing below
          echo "PROFILE_NAME=$(security cms -D -i $RUNNER_TEMP/app.mobileprovision | plutil -extract Name raw -)" >> $GITHUB_ENV
      - name: Export, archive, upload to TestFlight
        env:
          ASC_KEY_P8_BASE64: ${{ secrets.ASC_KEY_P8_BASE64 }}
          ASC_KEY_ID: ${{ secrets.ASC_KEY_ID }}
          ASC_ISSUER_ID: ${{ secrets.ASC_ISSUER_ID }}
          TEAM: AB12CD34EF
          BUNDLE: io.github.yourname.tasks
        run: |
          curl -sSL https://github.com/PCRE2Project/pcre2/releases/download/pcre2-10.44/pcre2-10.44.tar.gz | tar xz
          php bin/phpn ios main.php -o build/ios --name Tasks --bundle-id $BUNDLE --team $TEAM \
            --version-name 1.2 --version-code ${{ github.run_number }} --pcre2-src pcre2-10.44
          cd build/ios && xcodegen
          xcodebuild -project Tasks.xcodeproj -scheme Tasks -configuration Release \
            -destination 'generic/platform=iOS' -archivePath $RUNNER_TEMP/Tasks.xcarchive archive \
            CODE_SIGN_STYLE=Manual CODE_SIGN_IDENTITY="Apple Distribution" PROVISIONING_PROFILE_SPECIFIER="$PROFILE_NAME"
          cat > $RUNNER_TEMP/ExportOptions.plist <<EOF
          <?xml version="1.0" encoding="UTF-8"?>
          <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
          <plist version="1.0"><dict>
            <key>method</key><string>app-store-connect</string>
            <key>destination</key><string>upload</string>
            <key>teamID</key><string>$TEAM</string>
            <key>signingStyle</key><string>manual</string>
            <key>signingCertificate</key><string>Apple Distribution</string>
            <key>provisioningProfiles</key><dict><key>$BUNDLE</key><string>$PROFILE_NAME</string></dict>
            <key>manageAppVersionAndBuildNumber</key><false/>
          </dict></plist>
          EOF
          echo -n "$ASC_KEY_P8_BASE64" | base64 --decode -o $RUNNER_TEMP/AuthKey.p8
          xcodebuild -exportArchive -archivePath $RUNNER_TEMP/Tasks.xcarchive \
            -exportOptionsPlist $RUNNER_TEMP/ExportOptions.plist -exportPath $RUNNER_TEMP/export \
            -authenticationKeyPath $RUNNER_TEMP/AuthKey.p8 -authenticationKeyID "$ASC_KEY_ID" \
            -authenticationKeyIssuerID "$ASC_ISSUER_ID"
      - name: Remove the keychain
        if: always()
        run: security delete-keychain $RUNNER_TEMP/signing.keychain-db || true
```

Simpler alternative: skip the certificate and profile secrets and let Xcode manage signing with the API key —
add `-allowProvisioningUpdates` and the three `-authentication…` options to the `archive` command too and keep
`signingStyle` `automatic` (the key then needs the *Admin* role, because Xcode creates a cloud-managed
distribution certificate).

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

`http()->async()` runs each request on its own worker thread (`mod_fetch_thread.c`, compiled into the Xcode
project whenever the program uses `http()`; pthreads are part of the iOS system library, nothing extra is linked);
the UI loop picks up the replies, so the screen keeps drawing and handling touches meanwhile. CI checks this in
the simulator: `tools/ios-async-demo` starts two concurrent requests against a local test server
(`tests/cases/42_fetch_async/server.php` on `127.0.0.1`, which the simulator shares with the Mac) while scripted
taps continue (`tools/ios-async-demo/ui.txt`; screenshots in the CI artifact `ios-async`). `https://` with
mbedTLS is not covered by CI.

Plain BSD sockets are not subject to App Transport Security, so `http://` works without ATS exceptions. The
`NSLocalNetworkUsageDescription` key is added when the program uses the network (iOS asks before LAN access).

## Limitations

- **Not yet tested on a device or simulator** (see the warning above).
- No back gesture: navigation uses the app's own back buttons (an edge swipe could quit the app at the root page).
- Multi-touch is limited to two-finger `pinch`; no rotation or three-finger gestures.
- The launch screen is the plain system background (`UILaunchScreen` without a color or image).
- No `curl_*`, PostgreSQL or MySQL; `pcntl_fork` / multi-process servers are not available on iOS.
- The app runs while in the foreground; iOS may suspend it in the background (no background tasks).
- One window/scene (`UIApplicationSupportsMultipleScenes` is off).
