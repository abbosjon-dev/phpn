# Limitations

## Differences from PHP

| Case | Note |
|---|---|
| `__destruct` | not immediate: called during GC or at program exit |
| object `#id` | the numbers in `var_dump` may differ from PHP |
| `eval`, `$$x` | not supported |
| dynamic `include` | the path must be known at compile time (`__DIR__ . '/x.php'`) |
| stack trace | no `[internal function]` frame for calls made from builtin callbacks |
| type inference | local `int`/`float` only; everything else is a generic `Value` |

## Platform and library

| Case | Note |
|---|---|
| iOS | no backend |
| text input | no IME (composition) and no text selection |
| WebSocket client | `ws://` only; no `wss://` |
| curl | not available on Android/Windows (HTTPS uses mbedTLS there); a `CURLOPT_POSTFIELDS` array is not sent as multipart |
| PostgreSQL/MySQL | native only; SQLite on Android/Windows |
| server `broadcast()` | reaches only clients of the same worker process |
| Windows server | no `fork` — single process |
| macOS | tested in CI only |
| Android | tested with qemu and APK inspection; a static binary under qemu cannot resolve DNS (use an IP) |
| hot reload | the process restarts (the window reopens) |
