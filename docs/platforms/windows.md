# Windows

Cross-compiled from Linux. Output is a static `.exe` (no DLLs); the UI is Win32.

```bash
apt install gcc-mingw-w64-x86-64 wine64
bin/phpn build --target windows-x64 main.php -o my-app   # -> my-app.exe
bin/phpn run --target windows-x64 app.php                # through wine
```

## Libraries (optional)

```bash
PHPN_TARGET=windows-x64 tools/build-pcre2-android.sh pcre2-10.44
PHPN_TARGET=windows-x64 tools/build-sqlite-android.sh sqlite-amalgamation-3460100
PHPN_TARGET=windows-x64 tools/build-mbedtls.sh mbedtls-3.6.2
```

## Port details

| Area | Solution |
|---|---|
| Generators | Win64 ABI context switch (rdi/rsi, xmm6–15 preserved) |
| Sockets | winsock (non-overlapped, works with CRT `FILE`) |
| POSIX | `compat_win.h`: realpath, fnmatch, memmem, setenv, gmtime_r |
| SQLite | `FILE_SHARE_DELETE` — open files can be deleted |
| HTTPS | mbedTLS + Windows `ROOT` certificate store |
| Temp | `sys_get_temp_dir()` → `%TEMP%` |

## UI

Win32 window, software renderer. Per-monitor DPI aware (moving the window to a monitor with another scale
re-renders it sharp), live relayout while resizing, minimum size, F11 fullscreen, the Windows clipboard
(`CF_UNICODETEXT`), I-beam / hand cursors, wheel and horizontal wheel (precision touchpads scroll smoothly), Ctrl
shortcuts, Tab focus ([Desktop behaviour](../ui/phpn-ui.md#desktop-behaviour)). No menu bar. `PHPN_UI_SCRIPT` drives
the real window — CI runs the gallery under wine + Xvfb (`.github/workflows/screenshots.yml`, desktop jobs).
A frame copies only its damaged rectangles to the window (`StretchDIBits`); `WM_PAINT` copies the whole buffer.

## Not available

`pcntl_fork` (returns `-1`) — the server runs as a single process. `curl_*`, PostgreSQL, MySQL.
