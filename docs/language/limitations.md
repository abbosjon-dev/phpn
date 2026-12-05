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
| named arguments | supported for functions, methods (mapped by the signature of the method actually called, also on untyped receivers) and static calls; not for `new $cls(...)` with a dynamic class name or for closures called through a variable |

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

## Standard library functions not available

Found by sweeping the repository and a list of about 500 common functions; everything else in that list is implemented
(→ [Standard library](stdlib.md)). A call to one of these is a compile error ("Call to undefined function").

| Functions | Note |
|---|---|
| `serialize`, `unserialize` | use `json_encode`/`json_decode` |
| `pack`, `unpack` | not implemented |
| `ob_start`, `ob_get_clean`, `ob_get_contents`, `ob_end_*`, `flush` | no output buffering |
| `set_error_handler`, `restore_error_handler`, `set_exception_handler`, `register_shutdown_function` | not implemented; use `try`/`catch` |
| `header`, `http_response_code`, `headers_sent`, `setcookie`, `session_start` | no CGI/FPM SAPI: the server API uses `Response` objects → [Server](../server/server.md) |
| `sscanf` | not implemented |
| `iconv`, `mb_convert_encoding` beyond UTF-8/ISO-8859-1/ASCII | no conversion tables for other encodings |
| `strftime`, `nl_langinfo`, `money_format`, `setlocale`-dependent formatting | use `date()` / `number_format()` |
| `DateTime`, `date_create`, `date_diff`, `date_parse` | use `time`/`date`/`mktime`/`strtotime` |
| `opendir`, `readdir`, `closedir` | use `scandir` or `glob` |
| `proc_open`, `proc_close`, `proc_get_status`, `proc_terminate` | use `exec`, `shell_exec`, `popen` or `pcntl_fork` |
| `array_multisort` | use `usort`/`uasort` |
| `metaphone` | not implemented |
| `ini_get`, `ini_set`, `assert`, `opcache_*` | no php.ini |
| `get_class_vars`, `iterator_count`, `iterator_apply`, `spl_autoload_register`, `each` | not implemented (`spl_autoload_register` is unnecessary: classes are resolved at compile time); `iterator_to_array` accepts arrays only |
| `preg_last_error`, `preg_last_error_msg` | not implemented; a failing pattern emits a warning and returns `false`/`null` |
| `image*` (GD), `bc*`, `gmp_*`, `sodium_*`, `mail`, `pcntl_signal`, `disk_free_space`, `link` | extensions not available |
| `get_class_methods` | returns public methods only (the calling scope is not taken into account) |
