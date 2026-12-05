# App stores and desktop packages

## Versions in `phpn.json`

```json
{
    "name": "acme/tasks",
    "version": "1.4.2",
    "build": 10402,
    "app": {"name": "Tasks", "id": "com.example.tasks", "icon": "icon.png"},
    "android": {"package": "com.example.tasks", "keystore": "release.jks", "alias": "upload", "targetSdk": 35},
    "ios": {"bundleId": "com.example.tasks", "team": "AB12CD34EF"}
}
```

| Key | Android | iOS | Desktop / updates |
|---|---|---|---|
| `version` | `versionName` | `CFBundleShortVersionString` | file names, `CFBundleShortVersionString`, update feed |
| `build` | `versionCode` | `CFBundleVersion` | `CFBundleVersion` (macOS) |

Without `build`, `1.4.2` becomes `10402` (major·10000 + minor·100 + patch), which grows with every release as the
stores require. `--version-name` / `--version-code` on the command line win over `phpn.json`; `android.versionCode`
and `ios.build` override `build` per platform.

## Google Play (Android App Bundle)

1. **Upload key** (once):

    ```bash
    read -rs PHPN_KS_PASS && export PHPN_KS_PASS        # the password, not on the command line
    phpn android:keystore release.jks                    # --alias upload --dname "CN=Your Name, O=Company"
    ```

    It runs `keytool -genkeypair` (RSA 4096, 10000 days). Back the file up and keep it out of git. With Play App
    Signing (the default for new apps) this is only the *upload* key: Google signs what users download and can
    reset a lost upload key.

2. **Bundle**:

    ```bash
    PHPN_KS_PASS=... phpn aab main.php --release -o tasks.aab
    ```

    `--release` requires a real keystore (`--keystore`, `PHPN_KEYSTORE` or `android.keystore`) and your own
    application id (not `uz.phpn.app`); versions come from `phpn.json`. Without `--release`, `aab` still signs with
    the debug key, which Play rejects.

3. **Target API level.** Google Play requires a recent `targetSdkVersion` for new apps and updates. phpn uses 34
   unless `--target-sdk 35` (or `"android": {"targetSdk": 35}`) is given; install that platform first
   (`sdkmanager "platforms;android-35"`) and test the app on it — newer target levels change system behavior
   (edge-to-edge drawing on 35, for example).

4. **Play Console**: create the app, fill in the store listing, content rating and data safety forms, then
   *Testing → Internal testing → Create release* and upload `tasks.aab`. Promote it to closed/open testing and
   production from there. New personal developer accounts must run a closed test with testers for 14 days before
   production access.

Uploading from scripts (the Play Developer API, fastlane `supply`) needs a Google Cloud service account and is not
built into phpn.

## Apple App Store and TestFlight (iOS)

`phpn ios` writes an Xcode project; the build itself needs a Mac with Xcode ([iOS](../platforms/ios.md)).

```bash
phpn ios main.php -o TasksIOS --release                              # + exportOptions.plist, archive.sh
phpn ios main.php -o TasksIOS --release --export-method release-testing   # ad hoc (registered devices)
# on the Mac:
sh TasksIOS/archive.sh            # xcodegen, xcodebuild archive, -exportArchive -> build/export/Tasks.ipa
UNSIGNED=1 sh TasksIOS/archive.sh # unsigned archive only: checks the device build without any signing setup
```

| `--export-method` | Use |
|---|---|
| `app-store-connect` (default; `app-store`) | TestFlight and the App Store |
| `release-testing` (`ad-hoc`) | install on registered devices |
| `enterprise` | Apple Developer Enterprise Program |
| `debugging` (`development`) | development-signed builds |

Signing is automatic: the team id (`--team` or `ios.team`, 10 characters) goes into `project.yml` and
`exportOptions.plist`, and Xcode needs an Apple ID of that team (Xcode → Settings → Accounts), or in CI an App Store
Connect API key passed to `xcodebuild` with `-authenticationKeyPath/-authenticationKeyID/-authenticationKeyIssuerID`.
Upload the `.ipa` with Apple's Transporter app or Xcode's Organizer, or set `destination` to `upload` in
`exportOptions.plist`. App records, TestFlight, review and CI signing with certificates are described step by step
in [iOS → TestFlight and the App Store](../platforms/ios.md#testflight-and-the-app-store).

The *iOS release (unsigned archive)* workflow (`.github/workflows/ios-release.yml`, run by hand from the Actions tab)
exports the Tasks example with `--release` and runs `UNSIGNED=1 archive.sh` on a macOS runner: it proves the
Release device build and archive work, with no secrets. Producing a signed `.ipa` needs your certificates or API key.

## Desktop packages

```bash
phpn package [main.php] [--target linux|windows|macos] [-o dist] [--bin prebuilt] [--icon icon.png]
```

| Target | Output |
|---|---|
| `linux` | `dist/<name>-<version>-linux-x86_64.tar.gz` (binary, `.desktop` file, icon, `install.sh` for `~/.local`) and `dist/<name>.AppDir`; an `.AppImage` when `appimagetool` is on the `PATH` (or `PHPN_APPIMAGETOOL`) |
| `windows` | `dist/<name>-<version>-windows-x64.zip` (`<Title>.exe`, README) and `dist/<name>.iss`, an [Inno Setup](https://jrsoftware.org/isinfo.php) script: `iscc <name>.iss` makes a per-user installer |
| `macos` | `dist/<Title>.app` (`Info.plist`, `.icns` made from the PNG icon) and, on macOS, a `.dmg` (`hdiutil`) |

`--target windows` cross-compiles with mingw (like `phpn build --target windows-x64`). The macOS bundle is built on a
Mac (`--bin` packages a binary built elsewhere). The Linux binary links the system's X11 and cairo libraries, which
desktop distributions have; the AppImage does not bundle them.

The `.app` gets an ad-hoc signature, enough to run on your own Mac. For other people's Macs, sign it with a
*Developer ID Application* certificate and notarize it, or Gatekeeper blocks it:

```bash
codesign --force --options runtime --timestamp -s "Developer ID Application: Your Name (TEAMID)" "dist/Tasks.app"
ditto -c -k --keepParent "dist/Tasks.app" Tasks.zip
xcrun notarytool submit Tasks.zip --apple-id you@example.com --team-id TEAMID --password APP_SPECIFIC_PASSWORD --wait
xcrun stapler staple "dist/Tasks.app"
```

Windows: unsigned executables show a SmartScreen warning until they gain reputation; sign them (`signtool` with a
code-signing certificate) to avoid it.

The release workflow builds these for the Tasks example: the Linux tar.gz, the Windows zip and `.iss`, the macOS
`.app` in a `.dmg` (macOS runner) — next to the APK, the web build and the iOS project.
