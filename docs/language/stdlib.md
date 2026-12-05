# Standard library

About 520 functions, written in C (`runtime/builtins.c`) or in PHP (`src/prelude.php`, `lib/`).

| Group | Examples |
|---|---|
| Strings | `strlen`, `str_*`, `substr`, `sprintf/printf`, `vprintf/fprintf`, `number_format`, `wordwrap`, `similar_text`, `levenshtein`, `strspn/strcspn`, `strpbrk`, `strtok`, `substr_replace`, `substr_compare`, `addcslashes/stripcslashes`, `chunk_split`, `soundex`, `version_compare`, `str_getcsv` |
| Arrays | `array_*` (incl. `array_walk_recursive`, `array_replace(_recursive)`, `array_merge_recursive`, `array_find/any/all`), `sort/usort/ksort/...` (with `SORT_*` flags), `natsort`, `range`, `compact/extract`, `in_array`, `current/key/next/prev/reset/end` |
| Math | `abs`, `round`, `intdiv`, `fmod`, `fdiv`, hyperbolic functions, `log1p/expm1`, `random_int`, `random_bytes` (both from the OS CSPRNG), `mt_rand` |
| Regex | `preg_match(_all)`, `preg_replace(_callback)`, `preg_replace_callback_array`, `preg_split`, `preg_quote` (PCRE2) |
| JSON | `json_encode`, `json_decode` (with flags) |
| Date | `date`, `time`, `mktime/gmmktime`, `strtotime`, `microtime`, `hrtime`, `getdate`, `localtime`, `idate`, `cal_days_in_month` |
| UTF-8 | `mb_strlen`, `mb_substr`, `mb_strtoupper/lower` (Cyrillic included), `mb_str_split`, `mb_strpos/stripos/strrpos`, `mb_ord/chr`, `mb_strwidth/strimwidth`, `mb_trim`, `mb_convert_encoding` (UTF-8, ISO-8859-1, ASCII) |
| Files | `fopen/fgets/fwrite`, `file_get/put_contents`, `STDIN`, `glob`, `mkdir`, `unlink`, `scandir`, `fgetcsv/fputcsv`, `stat`, `readfile`, `tmpfile`, `flock` |
| Hashing/encoding | `md5`, `sha1`, `hash('sha256')`, `hash_hmac` (md5, sha1, sha256), `hash_equals` (constant time), `md5_file/sha1_file/hash_file`, `crc32`, `base64_*`, `urlencode`, `bin2hex` |
| Passwords | `password_hash`, `password_verify`, `password_needs_rehash`, `password_get_info` (bcrypt `$2y$`, compatible with PHP; no Argon2), `crypt` (bcrypt only) |
| URL | `parse_url`, `parse_str`, `http_build_query` |
| Processes | `pcntl_fork`, `posix_kill`, `getenv`, `putenv`, `usleep`, `exec/system/passthru`, `shell_exec`, `popen`, `escapeshellarg` |
| Network | `stream_socket_*`, `fsockopen`, `stream_select`, `curl_*` |
| HTML | `htmlspecialchars`, `htmlentities`, `html_entity_decode`, `htmlspecialchars_decode` — all `ENT_*` flags (`ENT_HTML401/XML1/XHTML/HTML5`, `ENT_SUBSTITUTE`, `ENT_IGNORE`, `ENT_DISALLOWED`), full HTML 4.01 and HTML5 entity tables |
| Other | `ctype_*`, `trigger_error`, `var_dump`, `print_r`, `var_export`, `settype`, `is_scalar/is_countable/is_iterable`, `get_class_methods`, `class_implements`, `php_uname`, `json_validate` |

Modules (network, PDO, UI) are linked automatically depending on what the source uses → [Modules](../internals/modules.md).
