# Standart kutubxona

~350 funksiya C'da (`runtime/builtins.c`) yoki PHP'da (`src/prelude.php`, `lib/`) yozilgan.

| Guruh | Misollar |
|---|---|
| Satrlar | `strlen`, `str_*`, `substr`, `sprintf/printf`, `number_format`, `wordwrap`, `similar_text`, `levenshtein` |
| Massivlar | `array_*`, `sort/usort/ksort/...`, `range`, `compact/extract`, `in_array` |
| Matematika | `abs`, `round`, `intdiv`, `fmod`, `random_int`, `random_bytes`, `mt_rand` |
| Regex | `preg_match(_all)`, `preg_replace(_callback)`, `preg_split`, `preg_quote` (PCRE2) |
| JSON | `json_encode`, `json_decode` (flaglar bilan) |
| Sana | `date`, `time`, `mktime`, `strtotime`, `microtime`, `hrtime` |
| UTF-8 | `mb_strlen`, `mb_substr`, `mb_strtoupper/lower` (kirill ham), `mb_str_split` |
| Fayllar | `fopen/fgets/fwrite`, `file_get/put_contents`, `STDIN`, `glob`, `mkdir`, `unlink`, `scandir` |
| Xesh/kodlash | `md5`, `sha1`, `hash('sha256')`, `crc32`, `base64_*`, `urlencode`, `bin2hex` |
| URL | `parse_url`, `parse_str`, `http_build_query` |
| Jarayon | `pcntl_fork`, `posix_kill`, `getenv`, `usleep` |
| Tarmoq | `stream_socket_*`, `fsockopen`, `stream_select`, `curl_*` |
| Boshqa | `ctype_*`, `trigger_error`, `var_dump`, `print_r`, `var_export` |

Modullar (tarmoq, PDO, UI) manbada ishlatilganiga qarab avtomatik ulanadi → [Modullar](../ichki/modullar.md).
