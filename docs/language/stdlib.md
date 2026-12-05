# Standard library

About 350 functions, written in C (`runtime/builtins.c`) or in PHP (`src/prelude.php`, `lib/`).

| Group | Examples |
|---|---|
| Strings | `strlen`, `str_*`, `substr`, `sprintf/printf`, `number_format`, `wordwrap`, `similar_text`, `levenshtein` |
| Arrays | `array_*`, `sort/usort/ksort/...`, `range`, `compact/extract`, `in_array` |
| Math | `abs`, `round`, `intdiv`, `fmod`, `random_int`, `random_bytes` (both from the OS CSPRNG), `mt_rand` |
| Regex | `preg_match(_all)`, `preg_replace(_callback)`, `preg_split`, `preg_quote` (PCRE2) |
| JSON | `json_encode`, `json_decode` (with flags) |
| Date | `date`, `time`, `mktime`, `strtotime`, `microtime`, `hrtime` |
| UTF-8 | `mb_strlen`, `mb_substr`, `mb_strtoupper/lower` (Cyrillic included), `mb_str_split` |
| Files | `fopen/fgets/fwrite`, `file_get/put_contents`, `STDIN`, `glob`, `mkdir`, `unlink`, `scandir` |
| Hashing/encoding | `md5`, `sha1`, `hash('sha256')`, `hash_hmac` (md5, sha1, sha256), `hash_equals`, `crc32`, `base64_*`, `urlencode`, `bin2hex` |
| Passwords | `password_hash`, `password_verify`, `password_needs_rehash`, `password_get_info` (bcrypt `$2y$`, compatible with PHP; no Argon2), `crypt` (bcrypt only) |
| URL | `parse_url`, `parse_str`, `http_build_query` |
| Processes | `pcntl_fork`, `posix_kill`, `getenv`, `putenv`, `usleep` |
| Network | `stream_socket_*`, `fsockopen`, `stream_select`, `curl_*` |
| Other | `ctype_*`, `trigger_error`, `var_dump`, `print_r`, `var_export` |

Modules (network, PDO, UI) are linked automatically depending on what the source uses → [Modules](../internals/modules.md).
