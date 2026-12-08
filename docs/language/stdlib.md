# Standard library

About 520 functions, written in C (`runtime/builtins.c`) or in PHP (`src/prelude.php`, `lib/`).

| Group | Examples |
|---|---|
| Strings | `strlen`, `str_*`, `substr`, `sprintf/printf`, `vprintf/fprintf`, `number_format`, `wordwrap`, `similar_text`, `levenshtein`, `sscanf`, `strspn/strcspn`, `strpbrk`, `strtok`, `substr_replace`, `substr_compare`, `addcslashes/stripcslashes`, `chunk_split`, `soundex`, `version_compare`, `str_getcsv` |
| Arrays | `array_*` (incl. `array_walk_recursive`, `array_replace(_recursive)`, `array_merge_recursive`, `array_find/find_key/any/all`, `array_first/last`), `sort/usort/ksort/...` (with `SORT_*` flags), `natsort`, `array_multisort`, `range`, `compact/extract`, `in_array`, `current/key/next/prev/reset/end` |
| Math | `abs`, `round` (PHP 8.4's algorithm, with `RoundingMode`), `clamp`, `fpow`, `intdiv`, `fmod`, `fdiv`, hyperbolic functions, `log1p/expm1`, `random_int`, `random_bytes` (both from the OS CSPRNG), `mt_rand` |
| Regex | `preg_match(_all)`, `preg_replace(_callback)`, `preg_replace_callback_array`, `preg_split`, `preg_quote`, `preg_last_error(_msg)` (PCRE2) |
| JSON | `json_encode`, `json_decode` (with flags; error messages with the line and column as in PHP 8.6) |
| Newer PHP | `str_increment/str_decrement`, `get_error_handler/get_exception_handler`, `DateTime::createFromTimestamp`, `Time\Duration`, `SortDirection`, `locale_is_right_to_left`, `grapheme_levenshtein`, `grapheme_strrev`, `SplObjectStorage::seek`, `http_get_last_response_headers` (always `null`: no HTTP stream wrapper) — the functions and classes of PHP 8.4–8.6 in the extensions phpn implements |
| Date | `DateTime`, `DateTimeImmutable`, `DateTimeZone`, `DateInterval`, `DatePeriod` (`format` with every format character, `modify`, `createFromFormat`, `diff`, `add/sub`, comparison operators, `var_dump`/`print_r`/`json_encode`/`serialize` shapes as in PHP), `date_*`/`timezone_*` functions, `date`, `gmdate`, `time`, `mktime/gmmktime`, `strtotime` (relative formats: `next monday`, `first day of next month`, `last friday of`, `+3 weekdays`, `ago`, ...), `date_parse`, `strftime/gmstrftime`, `date_default_timezone_set/get`, `microtime`, `hrtime`, `getdate`, `localtime`, `idate`, `cal_days_in_month` — real tz data → [Limitations](limitations.md#time-zones) |
| Serialization | `serialize`/`unserialize` (PHP format: private/protected name mangling, `r:`/`R:` references, `__serialize`/`__unserialize`, `__sleep`/`__wakeup`, enums, `allowed_classes`, `max_depth`), `var_export` of objects (`\Foo::__set_state`), `pack`/`unpack` (all codes, repeaters, `*`, named keys) |
| Output and errors | `ob_start` (callbacks, chunk size), `ob_get_clean/contents/length/level/status`, `ob_end_*`, `ob_flush/clean`, `ob_list_handlers`, `flush` — `echo`, `print`, `printf`, `var_dump`, `print_r` all go through the buffers; `set_error_handler` (with a mask; `false` falls back to the default), `restore_error_handler`, `set_exception_handler`, `restore_exception_handler`, `trigger_error/user_error`, `error_reporting`, `@`, `ErrorException`, `register_shutdown_function`, `ini_get/ini_set` (basic) |
| UTF-8 | `mb_strlen`, `mb_substr`, `mb_strtoupper/lower` (Cyrillic included), `mb_str_split`, `mb_strpos/stripos/strrpos`, `mb_ord/chr`, `mb_strwidth/strimwidth`, `mb_trim`, `mb_convert_encoding` (UTF-8, ISO-8859-1, ASCII), `iconv`, `iconv_strlen/substr/strpos/strrpos` (UTF-8, UTF-16/32, ISO-8859-1/15, Windows-1252, ASCII, `//TRANSLIT`, `//IGNORE`) |
| Files | `fopen/fgets/fwrite`, `file_get/put_contents`, `STDIN`, `glob`, `mkdir`, `unlink`, `scandir`, `opendir/readdir/rewinddir/closedir`, `fgetcsv/fputcsv`, `stat`, `readfile`, `tmpfile`, `flock` |
| Hashing/encoding | `md5`, `sha1`, `hash('sha256')`, `hash_hmac` (md5, sha1, sha256), `hash_equals` (constant time), `md5_file/sha1_file/hash_file`, `crc32`, `base64_*`, `urlencode`, `bin2hex` |
| Passwords | `password_hash`, `password_verify`, `password_needs_rehash`, `password_get_info` (bcrypt `$2y$`, compatible with PHP; no Argon2), `crypt` (bcrypt only) |
| URL | `parse_url`, `parse_str`, `http_build_query` |
| filter | `filter_var`, `filter_var_array`: the validate filters (`FILTER_VALIDATE_INT/FLOAT/BOOL/EMAIL/URL/IP/MAC/DOMAIN/REGEXP`, with their options and flags), `FILTER_DEFAULT`, `FILTER_CALLBACK` and the common sanitize filters; no `filter_input` |
| Tokenizer | `token_get_all`, `token_name` and the `T_*` constants: PHP 8.3's tokens (checked against PHP on 670 files); no `PhpToken` |
| Processes | `pcntl_fork`, `posix_kill`, `getenv`, `putenv`, `usleep`, `exec/system/passthru`, `shell_exec`, `popen`, `escapeshellarg` |
| Network | `stream_socket_*`, `fsockopen`, `stream_select`, `curl_*` |
| HTML | `htmlspecialchars`, `htmlentities`, `html_entity_decode`, `htmlspecialchars_decode` — all `ENT_*` flags (`ENT_HTML401/XML1/XHTML/HTML5`, `ENT_SUBSTITUTE`, `ENT_IGNORE`, `ENT_DISALLOWED`), full HTML 4.01 and HTML5 entity tables |
| intl | `NumberFormatter`, `IntlDateFormatter`, `MessageFormatter`, `Collator`, `Normalizer`, `Transliterator`, `Locale`, `IntlChar`, `grapheme_*`, `idn_*` — without ICU → [intl](intl.md) |
| Other | `ctype_*`, `trigger_error`, `var_dump`, `print_r`, `var_export`, `settype`, `is_scalar/is_countable/is_iterable`, `get_class_methods`, `get_class_vars`, `class_implements`, `iterator_to_array/count/apply`, `php_uname`, `json_validate` |

Modules (network, PDO, UI) are linked automatically depending on what the source uses → [Modules](../internals/modules.md).
