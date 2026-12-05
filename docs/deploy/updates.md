# Automatic updates

`Phpn\Update` lets a desktop app or a server binary update itself from a JSON feed you publish next to the files
(GitHub Releases, any static hosting). Every download is checked against an **Ed25519 signature** made with your
release key and the file's **SHA-256** before it replaces anything.

## In the program

```php
use Phpn\Update;

const VERSION = '1.4.2';

Update::$publicKey = 'q3L1x...base64...=';           // release.key.pub (phpn release:keygen)
Update::cleanup();                                   // removes what a Windows update left behind

$r = Update::check('https://example.com/tasks/feed.json', VERSION);
if ($r !== null) {                                   // newer than VERSION, built for this platform
    echo "Version {$r->version}: {$r->notes}\n";
    $file = Update::download($r);                    // next to the executable, verified
    Update::apply($file);                            // atomic replace of the running executable
    Update::restart();                               // start the new version with the same arguments
}
```

| Method | |
|---|---|
| `check($feedUrl, $current, ?$publicKey)` | `Release` (version, platform, url, sha256, size, signature, notes, date) or `null` when up to date or no build exists for this platform; the signature is checked here already |
| `download($release, ?$target)` | downloads (following redirects) into a temporary file in the target's directory, checks size, signature and SHA-256, returns the path; throws `UpdateError` otherwise |
| `apply($file, ?$target, backup: false)` | puts the file in place of `$target` (default: the running executable); `backup: true` keeps `<name>.old` (POSIX) |
| `restart(?$args, wait: false)` | POSIX: `exec` — same pid, so systemd keeps tracking the process; Windows: starts the new `.exe` and exits (`wait: true` waits for it and exits with its code) |
| `cleanup()` | deletes `<name>.old*` and interrupted downloads |
| `run($feedUrl, $current)` | `check` + `download` + `apply`; `true` when an update was installed |
| `platform()` | `linux-x86_64`, `linux-arm64`, `windows-x64`, `macos-arm64`, `macos-x86_64`, `android-arm64`, … |
| `compare($a, $b)`, `newer($a, $b)` | semantic versions: `1.10.0 > 1.9.2`, `1.0.0 > 1.0.0-beta.2`, a leading `v` is ignored |

Replacing the running executable:

- **Linux, macOS:** one `rename()` over the old file. The running process keeps its (now unlinked) old file; the
  next start, or `restart()`, runs the new one.
- **Windows:** a running `.exe` cannot be overwritten, but it can be renamed. `apply()` moves it to `<name>.exe.old`,
  moves the new file into place (`MoveFileEx`) and puts the old one back if that fails. The `.old` file is still in
  use until the process exits; `cleanup()` at the next start deletes it.

A server under systemd can also just exit after `apply()` and let `Restart=` start the new binary — or, with
`phpn deploy`, ship updates by deploying instead. On Android and iOS apps are updated by their stores, not by
`Phpn\Update`. A macOS `.app` that is signed and notarized must not have its binary swapped (the signature would
break): use a signed `.dmg`/installer flow for those.

## Publishing a release

```bash
phpn release:keygen                          # once: release.key (secret, 0600) + release.key.pub
phpn release:feed dist/ --version 1.4.2 --base-url https://example.com/tasks --key release.key -o dist/feed.json
```

`release:feed` takes files or directories; the platform comes from the file name (`tasks-linux-x86_64`,
`Tasks-windows-x64.exe`, `tasks-macos-arm64` …) or is given as `linux-x86_64=build/tasks`. Archives and installers
(`.tar.gz`, `.zip`, `.dmg`, `.AppImage`) are skipped: the feed points at the bare executables. Without
`--base-url` the asset URLs are relative to the feed. The key can also come from the `PHPN_UPDATE_KEY` environment
variable (a CI secret).

```json
{
    "name": "tasks",
    "version": "1.4.2",
    "date": "2026-12-05T10:00:00Z",
    "notes": "Faster start-up",
    "signed": true,
    "assets": {
        "linux-x86_64": {
            "url": "https://example.com/tasks/tasks-linux-x86_64",
            "sha256": "9f2c…",
            "size": 2634240,
            "signature": "base64 Ed25519 signature"
        }
    }
}
```

The signature covers `phpn-update-v1\n<version>\n<platform>\n<sha256>\n`, so a signed file cannot be served as
another version (downgrade) or for another platform. The secret key is only needed where the feed is made; the
public key is compiled into the app.

## Security notes

- Keep `release.key` out of the repository (store it as a CI secret). Whoever has it can ship code to your users.
- Without `Update::$publicKey` only the SHA-256 from the feed is checked; that protects against corrupted downloads,
  not against a changed feed — serve the feed over HTTPS at least. Signing is recommended.
- The runtime verifies Ed25519 itself (`runtime/sys.c`, after TweetNaCl, with SHA-512); the keys and signatures are
  made with PHP's sodium extension by `phpn release:keygen` / `release:feed`.
- `check()` only offers versions newer than the one you pass, and only for the running platform.

Tested by `tests/cases/62_update` against a local HTTP server (signature and checksum failures, redirects, replacing
the running executable, restart with arguments), on Linux and on Windows (mingw + wine).
