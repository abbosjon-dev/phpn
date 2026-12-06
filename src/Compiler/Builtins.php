<?php

declare(strict_types=1);

namespace Phpn\Compiler;

/**
 * List of functions implemented in the runtime (runtime/builtins.c).
 * To add a new function: write PHPN_BUILTIN(name) in C and add it here.
 */
final class Builtins
{
    /** name => [min arguments, max arguments (-1 = unlimited)] */
    public const FUNCS = [
        // strings
        'strlen' => [1, 1], 'strtoupper' => [1, 1], 'strtolower' => [1, 1], 'ucfirst' => [1, 1], 'lcfirst' => [1, 1],
        'ucwords' => [1, 1], 'trim' => [1, 2], 'ltrim' => [1, 2], 'rtrim' => [1, 2], 'str_repeat' => [2, 2],
        'substr' => [2, 3], 'strpos' => [2, 3], 'stripos' => [2, 3], 'strrpos' => [2, 3], 'str_contains' => [2, 2],
        'str_starts_with' => [2, 2], 'str_ends_with' => [2, 2], 'str_replace' => [3, 3], 'strrev' => [1, 1],
        'str_split' => [1, 2], 'explode' => [2, 3], 'implode' => [1, 2], 'ord' => [1, 1], 'chr' => [1, 1],
        'str_pad' => [2, 4], 'strcmp' => [2, 2], 'sprintf' => [1, -1], 'printf' => [1, -1], 'number_format' => [1, 4],
        // math
        'round' => [1, 2], 'floor' => [1, 1], 'ceil' => [1, 1], 'sqrt' => [1, 1], 'sin' => [1, 1], 'cos' => [1, 1],
        'tan' => [1, 1], 'log' => [1, 2], 'exp' => [1, 1], 'pi' => [0, 0], 'fmod' => [2, 2], 'is_nan' => [1, 1],
        'is_infinite' => [1, 1], 'is_finite' => [1, 1], 'abs' => [1, 1], 'intdiv' => [2, 2], 'pow' => [2, 2],
        'max' => [1, -1], 'min' => [1, -1], 'rand' => [0, 2], 'random_int' => [2, 2],
        'microtime' => [0, 1], 'time' => [0, 0], 'hrtime' => [0, 1], 'usleep' => [1, 1],
        // types
        'intval' => [1, 2], 'floatval' => [1, 1], 'strval' => [1, 1], 'boolval' => [1, 1], 'is_int' => [1, 1],
        'is_float' => [1, 1], 'is_string' => [1, 1], 'is_bool' => [1, 1], 'is_array' => [1, 1], 'is_null' => [1, 1],
        'is_callable' => [1, 1], 'is_numeric' => [1, 1], 'gettype' => [1, 1], 'get_debug_type' => [1, 1],
        'var_dump' => [1, -1], 'print_r' => [1, 2], 'var_export' => [1, 2],
        // arrays
        'count' => [1, 2], 'array_keys' => [1, 1], 'array_values' => [1, 1], 'in_array' => [2, 3],
        'array_search' => [2, 3], 'array_key_exists' => [2, 2], 'array_key_first' => [1, 1], 'array_key_last' => [1, 1],
        'array_is_list' => [1, 1], 'array_sum' => [1, 1], 'array_product' => [1, 1], 'array_reverse' => [1, 2],
        'array_merge' => [0, -1], 'array_slice' => [2, 4], 'range' => [2, 3], 'array_map' => [2, -1],
        'array_filter' => [1, 3], 'array_reduce' => [2, 3], 'array_flip' => [1, 1], 'array_unique' => [1, 2],
        'array_fill' => [3, 3], 'array_fill_keys' => [2, 2], 'array_combine' => [2, 2], 'array_chunk' => [2, 3],
        'array_column' => [2, 3],
        // functions
        'call_user_func' => [1, -1], 'call_user_func_array' => [2, 2], 'function_exists' => [1, 1],
        // json
        'json_encode' => [1, 3],
        // objects
        'is_object' => [1, 1], 'get_class' => [1, 1], 'get_parent_class' => [1, 1], 'method_exists' => [2, 2],
        'property_exists' => [2, 2], 'class_exists' => [1, 2], 'interface_exists' => [1, 2], 'is_a' => [2, 3],
        'is_subclass_of' => [2, 3], 'spl_object_id' => [1, 1], 'iterator_to_array' => [1, 2], 'iterator_count' => [1, 1], 'iterator_apply' => [2, 3], 'get_class_vars' => [1, 1],
        'opendir' => [1, 2], 'readdir' => [0, 1], 'rewinddir' => [0, 1], 'closedir' => [0, 1], 'preg_last_error' => [0, 0], 'preg_last_error_msg' => [0, 0],
        'iconv' => [3, 3], 'iconv_strlen' => [1, 2], 'iconv_substr' => [2, 4], 'iconv_strpos' => [2, 4], 'iconv_strrpos' => [2, 3],
        'iconv_get_encoding' => [0, 1], 'iconv_set_encoding' => [2, 2],
        'basename' => [1, 2], 'dirname' => [1, 2],
        // files and streams
        'fopen' => [2, 4], 'fclose' => [1, 1], 'fgets' => [1, 2], 'fgetc' => [1, 1], 'fread' => [2, 2], 'fwrite' => [2, 3],
        'feof' => [1, 1], 'fflush' => [1, 1], 'rewind' => [1, 1], 'ftell' => [1, 1], 'fseek' => [2, 3],
        'stream_get_contents' => [1, 3],
        // sockets (runtime/net.c; PHP part in lib/net.php)
        'getmypid' => [0, 0], 'ctype_digit' => [1, 1], 'ctype_alpha' => [1, 1], 'ctype_alnum' => [1, 1], 'ctype_space' => [1, 1], 'ctype_upper' => [1, 1], 'ctype_lower' => [1, 1], 'ctype_xdigit' => [1, 1], 'ctype_punct' => [1, 1], 'ctype_cntrl' => [1, 1], 'ctype_print' => [1, 1], 'ctype_graph' => [1, 1], 'is_resource' => [1, 1], 'get_resource_type' => [1, 1], 'trigger_error' => [1, 2], 'user_error' => [1, 2], '__warn_caller' => [1, 1],
        // processes (runtime/proc.c; pcntl_waitpid — lib/prelude)
        'pcntl_fork' => [0, 0], '__waitpid' => [2, 2], 'pcntl_wifexited' => [1, 1], 'pcntl_wexitstatus' => [1, 1],
        'pcntl_wifsignaled' => [1, 1], 'pcntl_wtermsig' => [1, 1], 'posix_kill' => [2, 2], 'posix_getpid' => [0, 0],
        'posix_getppid' => [0, 0], '__prefork' => [1, 2], '__ws_unmask' => [2, 2], '__named_bag' => [1, 1],
        '__sock_server' => [2, 3], '__sock_accept' => [2, 2], '__sock_client' => [2, 2], '__sock_error' => [0, 0],
        '__sock_poll' => [3, 3], 'stream_socket_get_name' => [2, 2], 'stream_set_timeout' => [2, 3],
        'stream_set_blocking' => [2, 2], 'stream_socket_shutdown' => [2, 2], 'readline' => [0, 1], 'file_get_contents' => [1, 5], 'file_put_contents' => [2, 4],
        'file' => [1, 3], 'file_exists' => [1, 1], 'is_file' => [1, 1], 'is_dir' => [1, 1], 'is_readable' => [1, 1],
        'is_writable' => [1, 1], 'filesize' => [1, 1], 'filemtime' => [1, 1], 'mkdir' => [1, 4], 'rmdir' => [1, 2],
        'unlink' => [1, 2], 'rename' => [2, 3], 'copy' => [2, 3], 'touch' => [1, 3], 'scandir' => [1, 3], 'glob' => [1, 2],
        'realpath' => [1, 1], 'getcwd' => [0, 0], 'chdir' => [1, 1], 'sys_get_temp_dir' => [0, 0], 'tempnam' => [2, 2],
        'pathinfo' => [1, 2], 'getenv' => [0, 2], 'putenv' => [1, 1], 'sleep' => [1, 1],
        // deployment and self-update (runtime/sys.c; Phpn\Update in lib/Update.php)
        '__phpn_platform' => [0, 0], '__phpn_args' => [0, 0], '__phpn_exe' => [0, 0], '__phpn_exec' => [1, 3], '__phpn_replace' => [2, 2], 'chmod' => [2, 2],
        '__sig_watch' => [0, 0], '__sig_take' => [0, 0], '__listen_fd' => [0, 0], '__listen_reexec' => [1, 1], '__ed25519_verify' => [3, 3], '__sha512' => [1, 1],
        // regex
        'preg_replace' => [3, 5], 'preg_replace_callback' => [3, 6], 'preg_replace_callback_array' => [2, 5], 'preg_split' => [2, 4], 'preg_quote' => [1, 2],
        'preg_grep' => [2, 3],
        // strings (extra)
        'substr_count' => [2, 4], 'strstr' => [2, 3], 'stristr' => [2, 3], 'strrchr' => [2, 3], 'strtr' => [2, 3],
        'str_ireplace' => [3, 4], 'wordwrap' => [1, 4], 'nl2br' => [1, 2], 'htmlspecialchars' => [1, 4], 'strip_tags' => [1, 2],
        'addslashes' => [1, 1], 'vsprintf' => [2, 2], 'strcasecmp' => [2, 2], 'strncasecmp' => [3, 3], 'strncmp' => [3, 3],
        'strnatcmp' => [2, 2], 'strnatcasecmp' => [2, 2], 'str_word_count' => [1, 3], 'levenshtein' => [2, 5],
        'similar_text' => [2, 2], 'base64_encode' => [1, 1], 'base64_decode' => [1, 2], 'bin2hex' => [1, 1], 'hex2bin' => [1, 1],
        'urlencode' => [1, 1], 'rawurlencode' => [1, 1], 'urldecode' => [1, 1], 'http_build_query' => [1, 4],
        'md5' => [1, 2], 'sha1' => [1, 2], 'crc32' => [1, 1], 'hash' => [2, 4], 'random_bytes' => [1, 1],
        'hash_hmac' => [3, 4], 'hash_equals' => [2, 2], 'crypt' => [2, 2], 'uniqid' => [0, 2],
        // arrays (extra)
        'array_diff' => [1, -1], 'array_diff_key' => [1, -1], 'array_intersect' => [1, -1], 'array_intersect_key' => [1, -1],
        'array_pad' => [3, 3], 'array_count_values' => [1, 1], 'array_rand' => [1, 2],
        // math (extra)
        'atan' => [1, 1], 'atan2' => [2, 2], 'asin' => [1, 1], 'acos' => [1, 1], 'log10' => [1, 1], 'log2' => [1, 1],
        'hypot' => [2, 2], 'deg2rad' => [1, 1], 'rad2deg' => [1, 1], 'mt_srand' => [0, 2], 'mt_getrandmax' => [0, 0],
        'bindec' => [1, 1], 'hexdec' => [1, 1], 'octdec' => [1, 1], 'decbin' => [1, 1], 'dechex' => [1, 1], 'decoct' => [1, 1],
        'base_convert' => [3, 3],
        // json, date, UTF-8
        'json_decode' => [1, 4], 'json_last_error' => [0, 0], 'json_last_error_msg' => [0, 0],
        'date' => [1, 2], 'gmdate' => [1, 2], 'mktime' => [0, 6], 'checkdate' => [3, 3], 'strtotime' => [1, 2],
        'date_default_timezone_set' => [1, 1], 'date_default_timezone_get' => [0, 0],
        'mb_strlen' => [1, 2], 'mb_substr' => [2, 4], 'mb_str_split' => [1, 3], 'mb_strtoupper' => [1, 2],
        'mb_strtolower' => [1, 2], 'mb_convert_case' => [2, 3], 'mb_strpos' => [2, 4], 'mb_substr_count' => [2, 3],
        'mb_str_pad' => [2, 5], 'mb_internal_encoding' => [0, 1],
        // strings, arrays, math, UTF-8, classes, dates, files (runtime/stdlib.c, second part)
        'htmlentities' => [1, 4], 'html_entity_decode' => [1, 3], 'htmlspecialchars_decode' => [1, 2],
        'strspn' => [2, 4], 'strcspn' => [2, 4], 'strpbrk' => [2, 2], 'strripos' => [2, 3], 'substr_replace' => [3, 4],
        'substr_compare' => [3, 5], 'stripslashes' => [1, 1], 'addcslashes' => [2, 2], 'stripcslashes' => [1, 1],
        'quotemeta' => [1, 1], 'chunk_split' => [1, 3], 'strtok' => [1, 2], 'soundex' => [1, 1], 'vprintf' => [2, 2],
        'fprintf' => [2, -1], 'vfprintf' => [3, 3], 'utf8_encode' => [1, 1], 'utf8_decode' => [1, 1],
        'version_compare' => [2, 3], 'escapeshellarg' => [1, 1], 'escapeshellcmd' => [1, 1], 'str_getcsv' => [1, 4],
        'fgetcsv' => [1, 5], 'fputcsv' => [2, 6],
        'array_replace' => [1, -1], 'array_replace_recursive' => [1, -1], 'array_merge_recursive' => [0, -1],
        'array_change_key_case' => [1, 2], 'array_diff_assoc' => [1, -1], 'array_intersect_assoc' => [1, -1],
        'array_udiff' => [3, -1], 'array_uintersect' => [3, -1], 'array_diff_ukey' => [3, -1], 'array_intersect_ukey' => [3, -1],
        'array_find' => [2, 2], 'array_find_key' => [2, 2], 'array_any' => [2, 2], 'array_all' => [2, 2],
        'current' => [1, 1], 'key' => [1, 1], 'is_countable' => [1, 1], 'is_iterable' => [1, 1], 'is_scalar' => [1, 1],
        'sinh' => [1, 1], 'cosh' => [1, 1], 'tanh' => [1, 1], 'asinh' => [1, 1], 'acosh' => [1, 1], 'atanh' => [1, 1],
        'log1p' => [1, 1], 'expm1' => [1, 1], 'fdiv' => [2, 2], 'lcg_value' => [0, 0],
        'mb_stripos' => [2, 4], 'mb_strrpos' => [2, 4], 'mb_strripos' => [2, 4], 'mb_strstr' => [2, 4], 'mb_ord' => [1, 2],
        'mb_chr' => [1, 2], 'mb_strwidth' => [1, 2], 'mb_strimwidth' => [3, 5], 'mb_ucfirst' => [1, 2], 'mb_lcfirst' => [1, 2],
        'mb_trim' => [1, 3], 'mb_ltrim' => [1, 3], 'mb_rtrim' => [1, 3], 'mb_check_encoding' => [0, 2],
        'mb_detect_encoding' => [1, 3], 'mb_convert_encoding' => [2, 3],
        'get_class_methods' => [1, 1], 'class_implements' => [1, 2], 'class_parents' => [1, 2], 'enum_exists' => [1, 2],
        'trait_exists' => [1, 2], 'spl_object_hash' => [1, 1],
        'cal_days_in_month' => [3, 3], 'gmmktime' => [0, 6], 'getdate' => [0, 1], 'localtime' => [0, 2], 'idate' => [1, 2],
        'md5_file' => [1, 2], 'sha1_file' => [1, 2], 'hash_file' => [2, 4], 'hash_algos' => [0, 0], 'readfile' => [1, 3],
        'tmpfile' => [0, 0], 'stat' => [1, 1], 'fstat' => [1, 1], 'fileperms' => [1, 1], 'is_link' => [1, 1],
        'clearstatcache' => [0, 2], 'flock' => [2, 3], 'shell_exec' => [1, 1], '__exec' => [2, 2],
        'php_sapi_name' => [0, 0], 'phpversion' => [0, 1], 'php_uname' => [0, 1], 'gethostname' => [0, 0],
        'error_log' => [1, 4], 'error_reporting' => [0, 1], 'json_validate' => [1, 3],
        // internal: generator operations (for the Generator class in the prelude)
        '__phpn_gen' => [2, 3],
        // date/time extras, DateTime classes (runtime/datetime.c; classes in lib/DateTime.php)
        'strftime' => [1, 2], 'gmstrftime' => [1, 2], 'date_parse' => [1, 1],
        '__dt_init' => [3, 3], '__dt_error' => [0, 0], '__dt_last_errors' => [0, 0], '__dt_format' => [2, 2], '__dt_modify' => [2, 2],
        '__dt_get' => [2, 2], '__dt_set_ts' => [2, 3], '__dt_set_tz' => [2, 2], '__dt_set_fields' => [5, 6], '__dt_add' => [3, 3],
        '__dt_diff' => [2, 2], '__dt_from_format' => [4, 4], '__dt_tz_init' => [2, 2], '__dt_tz_offset' => [2, 2],
        '__dt_tz_transitions' => [3, 3], '__dt_tz_list' => [1, 1], '__dt_interval_parse' => [1, 1], '__dt_interval_from_string' => [1, 1],
        // output buffering, error/exception handlers, shutdown functions, ini (runtime/ob.c)
        'ob_start' => [0, 3], 'ob_get_contents' => [0, 0], 'ob_get_length' => [0, 0], 'ob_get_level' => [0, 0], 'ob_end_clean' => [0, 0],
        'ob_end_flush' => [0, 0], 'ob_get_clean' => [0, 0], 'ob_get_flush' => [0, 0], 'ob_flush' => [0, 0], 'ob_clean' => [0, 0],
        'ob_implicit_flush' => [0, 1], 'ob_list_handlers' => [0, 0], 'ob_get_status' => [0, 1], 'flush' => [0, 0],
        'output_add_rewrite_var' => [2, 2], 'set_error_handler' => [1, 2], 'restore_error_handler' => [0, 0],
        'set_exception_handler' => [1, 1], 'restore_exception_handler' => [0, 0], 'register_shutdown_function' => [1, -1],
        'ini_get' => [1, 1], 'ini_set' => [2, 2], 'ini_restore' => [1, 1], 'set_time_limit' => [1, 1],
        // serialize, pack (runtime/serial.c)
        'serialize' => [1, 1], 'unserialize' => [1, 2], 'pack' => [1, -1], 'unpack' => [2, 3],
        // memory
        'memory_get_usage' => [0, 1], 'memory_get_peak_usage' => [0, 1], 'gc_collect_cycles' => [0, 0],
        'gc_enable' => [0, 0], 'gc_disable' => [0, 0], 'gc_enabled' => [0, 0],
    ];

    /** Graphics primitives (runtime/ui_x11.c) — only when Phpn\Ui is used */
    public const UI_FUNCS = [
        '__ui_open' => [3, 3], '__ui_clear' => [1, 1], '__ui_opacity' => [1, 1], '__ui_rect' => [5, 8], '__ui_line' => [5, 6], '__ui_circle' => [4, 4],
        '__ui_text' => [5, 6], '__ui_text_width' => [2, 3], '__ui_present' => [0, 0], '__ui_save_png' => [1, 1],
        '__ui_size' => [0, 0], '__ui_poll' => [1, 1], '__ui_close' => [0, 0], '__ui_keyboard' => [1, 1],
        '__ui_clip' => [4, 4], '__ui_unclip' => [0, 0], '__ui_image' => [5, 8], '__ui_image_load' => [1, 1], '__ui_image_from' => [1, 1], '__ui_palette' => [1, 1],
        '__ui_now' => [0, 0], '__ui_clipboard_get' => [0, 0], '__ui_clipboard_set' => [1, 1], '__ui_cursor' => [1, 1], '__ui_live' => [1, 1],
        '__ui_ime' => [4, 4], '__ui_a11y' => [1, 1],
    ];

    /** Functions whose first argument is passed by reference (&) */
    /** Module functions (runtime/mod_*.c, ui_*.c) — available only when the module is enabled */
    public const MODULE_FUNCS = [
        'ui' => self::UI_FUNCS,
        'curl' => ['__curl_perform' => [1, 1], 'curl_version' => [0, 0],
            '__curl_async_start' => [5, 5], '__curl_async_poll' => [1, 1], '__curl_async_cancel' => [1, 1], '__curl_async_wait' => [1, 1]],
        'fetch_web' => ['__fetch_web' => [5, 5], '__ws_web_op' => [3, 3],
            '__fetch_web_start' => [5, 5], '__fetch_web_poll' => [1, 1], '__fetch_web_cancel' => [1, 1]],
        'fetch_thread' => ['__fetch_thread_start' => [5, 5], '__fetch_thread_poll' => [1, 1], '__fetch_thread_cancel' => [1, 1]],
        'sign' => ['__phpn_sign' => [3, 3], '__phpn_verify' => [4, 4], '__phpn_p256' => [0, 1], '__phpn_ecdh' => [2, 2], '__phpn_aes_gcm' => [4, 4]],
        'notify' => ['notify' => [1, 3]],
        'push_client' => ['push_subscribe' => [0, 1], 'push_token' => [0, 0], 'push_platform' => [0, 0], '__push_poll' => [0, 0]],
        'tls' => ['__tls_connect' => [3, 4], '__tls_write' => [2, 2], '__tls_read' => [2, 2], '__tls_close' => [1, 1]],
        'pdo_sqlite' => [
            '__sqlite_open' => [2, 2], '__sqlite_close' => [1, 1], '__sqlite_exec' => [2, 2], '__sqlite_prepare' => [2, 2],
            '__sqlite_bind' => [3, 3], '__sqlite_step' => [1, 1], '__sqlite_row' => [1, 1], '__sqlite_columns' => [1, 1],
            '__sqlite_reset' => [1, 1], '__sqlite_finalize' => [1, 1], '__sqlite_error' => [1, 1], '__sqlite_last_id' => [1, 1],
            '__sqlite_changes' => [1, 1], '__sqlite_version' => [0, 0],
        ],
        'pdo_pgsql' => [
            '__pg_connect' => [1, 1], '__pg_close' => [1, 1], '__pg_query' => [2, 3], '__pg_error' => [1, 1],
            '__pg_escape' => [2, 2], '__pg_version' => [1, 1], '__pg_client_version' => [0, 0],
        ],
        'pdo_mysql' => [
            '__my_connect' => [7, 7], '__my_close' => [1, 1], '__my_query' => [2, 2], '__my_error' => [1, 1],
            '__my_escape' => [2, 2], '__my_version' => [1, 1], '__my_client_version' => [0, 0],
        ],
    ];

    public const REF_FUNCS = [
        'sort' => [1, 2], 'rsort' => [1, 2], 'asort' => [1, 2], 'arsort' => [1, 2], 'ksort' => [1, 2], 'krsort' => [1, 2],
        'usort' => [2, 2], 'uasort' => [2, 2], 'uksort' => [2, 2], 'shuffle' => [1, 1],
        'array_push' => [1, -1], 'array_pop' => [1, 1], 'array_shift' => [1, 1], 'array_unshift' => [1, -1],
        'array_splice' => [2, 4], 'array_walk' => [2, 3], 'array_walk_recursive' => [2, 3], 'natsort' => [1, 1], 'natcasesort' => [1, 1],
        'next' => [1, 1], 'prev' => [1, 1], 'reset' => [1, 1], 'end' => [1, 1], 'settype' => [2, 2],
        // [min, max, position of the by-reference argument]
        'preg_match' => [2, 5, 2], 'preg_match_all' => [2, 5, 2],
        // -1: prefer-ref, every writable argument is passed as T_REF in argv (ref is NULL)
        'sscanf' => [2, -1, -1], 'array_multisort' => [1, -1, -1],
    ];

    public const ALIASES = [
        'join' => 'implode', 'is_integer' => 'is_int', 'is_long' => 'is_int', 'is_double' => 'is_float',
        'mt_rand' => 'rand', 'srand' => 'mt_srand', 'sizeof' => 'count', 'key_exists' => 'array_key_exists', 'chop' => 'rtrim',
        'doubleval' => 'floatval', 'is_writeable' => 'is_writable', 'fputs' => 'fwrite', 'pos' => 'current',
        'getrandmax' => 'mt_getrandmax', 'strchr' => 'strstr',
    ];

    /** Constants: name => C expression (or ['str', value]) */
    public const CONSTANTS = [
        'PHP_EOL' => ['str', "\n"],
        'PHP_SAPI' => ['str', 'cli'],
        'PHP_INT_MAX' => 'phpn_int(INT64_MAX)',
        'PHP_INT_MIN' => 'phpn_int(INT64_MIN)',
        'PHP_INT_SIZE' => 'phpn_int(8)',
        'PHP_FLOAT_EPSILON' => 'phpn_float(2.220446049250313e-16)',
        'PHP_FLOAT_MAX' => 'phpn_float(1.7976931348623157e308)',
        'PHP_FLOAT_MIN' => 'phpn_float(2.2250738585072014e-308)',
        'PHP_VERSION' => ['str', '8.3.0-phpn'],
        'PHP_OS' => ['str', 'Linux'],
        'PHP_OS_FAMILY' => ['str', 'Linux'],
        'M_PI' => 'phpn_float(3.14159265358979323846)',
        'M_E' => 'phpn_float(2.7182818284590452354)',
        'M_SQRT2' => 'phpn_float(1.41421356237309504880)',
        'NAN' => 'phpn_float(NAN)',
        'INF' => 'phpn_float(INFINITY)',
        'STR_PAD_LEFT' => 'phpn_int(0)',
        'STR_PAD_RIGHT' => 'phpn_int(1)',
        'STR_PAD_BOTH' => 'phpn_int(2)',
        'SORT_REGULAR' => 'phpn_int(0)',
        'SORT_ASC' => 'phpn_int(4)', 'SORT_DESC' => 'phpn_int(3)',
        'SORT_NUMERIC' => 'phpn_int(1)',
        'SORT_STRING' => 'phpn_int(2)',
        'COUNT_RECURSIVE' => 'phpn_int(1)',
        'ARRAY_FILTER_USE_BOTH' => 'phpn_int(1)',
        'ARRAY_FILTER_USE_KEY' => 'phpn_int(2)',
        'JSON_PRETTY_PRINT' => 'phpn_int(128)',
        'PHP_OUTPUT_HANDLER_START' => 'phpn_int(1)', 'PHP_OUTPUT_HANDLER_WRITE' => 'phpn_int(0)', 'PHP_OUTPUT_HANDLER_FLUSH' => 'phpn_int(4)',
        'PHP_OUTPUT_HANDLER_CLEAN' => 'phpn_int(2)', 'PHP_OUTPUT_HANDLER_FINAL' => 'phpn_int(8)', 'PHP_OUTPUT_HANDLER_CONT' => 'phpn_int(0)',
        'PHP_OUTPUT_HANDLER_END' => 'phpn_int(8)', 'PHP_OUTPUT_HANDLER_CLEANABLE' => 'phpn_int(16)', 'PHP_OUTPUT_HANDLER_FLUSHABLE' => 'phpn_int(32)',
        'PHP_OUTPUT_HANDLER_REMOVABLE' => 'phpn_int(64)', 'PHP_OUTPUT_HANDLER_STDFLAGS' => 'phpn_int(112)',
        'DATE_COOKIE' => ['str', 'l, d-M-Y H:i:s T'], 'DATE_ISO8601' => ['str', 'Y-m-d\\TH:i:sO'], 'DATE_RFC822' => ['str', 'D, d M y H:i:s O'],
        'DATE_RFC850' => ['str', 'l, d-M-y H:i:s T'], 'DATE_RFC1036' => ['str', 'D, d M y H:i:s O'], 'DATE_RFC1123' => ['str', 'D, d M Y H:i:s O'],
        'DATE_RFC7231' => ['str', 'D, d M Y H:i:s \\G\\M\\T'], 'DATE_RFC2822' => ['str', 'D, d M Y H:i:s O'], 'DATE_RFC3339' => ['str', 'Y-m-d\\TH:i:sP'],
        'DATE_RFC3339_EXTENDED' => ['str', 'Y-m-d\\TH:i:s.vP'], 'DATE_RSS' => ['str', 'D, d M Y H:i:s O'], 'DATE_W3C' => ['str', 'Y-m-d\\TH:i:sP'],
        'ENT_QUOTES' => 'phpn_int(3)', 'ENT_COMPAT' => 'phpn_int(2)', 'ENT_HTML5' => 'phpn_int(48)', 'ENT_NOQUOTES' => 'phpn_int(0)',
        'ENT_HTML401' => 'phpn_int(0)', 'ENT_XML1' => 'phpn_int(16)', 'ENT_XHTML' => 'phpn_int(32)', 'ENT_IGNORE' => 'phpn_int(4)',
        'ENT_SUBSTITUTE' => 'phpn_int(8)', 'ENT_DISALLOWED' => 'phpn_int(128)',
        'CASE_LOWER' => 'phpn_int(0)', 'CASE_UPPER' => 'phpn_int(1)', 'CAL_GREGORIAN' => 'phpn_int(0)',
        'LOCK_SH' => 'phpn_int(1)', 'LOCK_UN' => 'phpn_int(3)', 'LOCK_NB' => 'phpn_int(4)',
        'M_PI_2' => 'phpn_float(1.57079632679489661923)', 'M_PI_4' => 'phpn_float(0.78539816339744830962)',
        'M_1_PI' => 'phpn_float(0.31830988618379067154)', 'M_2_PI' => 'phpn_float(0.63661977236758134308)',
        'M_SQRT1_2' => 'phpn_float(0.70710678118654752440)', 'M_LN2' => 'phpn_float(0.69314718055994530942)',
        'M_LN10' => 'phpn_float(2.30258509299404568402)', 'M_LOG2E' => 'phpn_float(1.4426950408889634074)',
        'M_LOG10E' => 'phpn_float(0.43429448190325182765)', 'M_EULER' => 'phpn_float(0.57721566490153286061)',
        'PHP_MAJOR_VERSION' => 'phpn_int(8)', 'PHP_MINOR_VERSION' => 'phpn_int(3)', 'PHP_RELEASE_VERSION' => 'phpn_int(0)',
        'PHP_VERSION_ID' => 'phpn_int(80300)', 'PHP_FLOAT_DIG' => 'phpn_int(15)', 'E_STRICT' => 'phpn_int(2048)',
        'E_PARSE' => 'phpn_int(4)', 'E_CORE_ERROR' => 'phpn_int(16)', 'E_CORE_WARNING' => 'phpn_int(32)',
        'E_COMPILE_ERROR' => 'phpn_int(64)', 'E_COMPILE_WARNING' => 'phpn_int(128)', 'E_RECOVERABLE_ERROR' => 'phpn_int(4096)',
        'COUNT_NORMAL' => 'phpn_int(0)', 'SORT_NATURAL' => 'phpn_int(6)',
        'SORT_FLAG_CASE' => 'phpn_int(8)', 'SORT_LOCALE_STRING' => 'phpn_int(5)',
        'JSON_UNESCAPED_SLASHES' => 'phpn_int(64)',
        'JSON_UNESCAPED_UNICODE' => 'phpn_int(256)',
        'JSON_THROW_ON_ERROR' => 'phpn_int(4194304)',
        'E_ALL' => 'phpn_int(32767)', 'E_ERROR' => 'phpn_int(1)', 'E_WARNING' => 'phpn_int(2)', 'E_NOTICE' => 'phpn_int(8)',
        'E_DEPRECATED' => 'phpn_int(8192)', 'E_USER_ERROR' => 'phpn_int(256)', 'E_USER_WARNING' => 'phpn_int(512)',
        'E_USER_NOTICE' => 'phpn_int(1024)', 'E_USER_DEPRECATED' => 'phpn_int(16384)',
        'WNOHANG' => 'phpn_int(1)', 'WUNTRACED' => 'phpn_int(2)', 'SIGHUP' => 'phpn_int(1)', 'SIGINT' => 'phpn_int(2)',
        'SIGKILL' => 'phpn_int(9)', 'SIGUSR1' => 'phpn_int(10)', 'SIGUSR2' => 'phpn_int(12)', 'SIGTERM' => 'phpn_int(15)',
        'STDIN' => 'phpn_res_stdin()',
        'STDOUT' => 'phpn_res_stdout()',
        'STDERR' => 'phpn_res_stderr()',
        'FILE_APPEND' => 'phpn_int(8)',
        'FILE_IGNORE_NEW_LINES' => 'phpn_int(2)',
        'FILE_SKIP_EMPTY_LINES' => 'phpn_int(4)',
        'LOCK_EX' => 'phpn_int(2)',
        'SEEK_SET' => 'phpn_int(0)',
        // curl (lib/curl.php)
        'CURLOPT_URL' => 'phpn_int(10002)', 'CURLOPT_RETURNTRANSFER' => 'phpn_int(19913)', 'CURLOPT_POST' => 'phpn_int(47)', 
        'CURLOPT_POSTFIELDS' => 'phpn_int(10015)', 'CURLOPT_HTTPHEADER' => 'phpn_int(10023)', 'CURLOPT_CUSTOMREQUEST' => 'phpn_int(10036)', 
        'CURLOPT_FOLLOWLOCATION' => 'phpn_int(52)', 'CURLOPT_MAXREDIRS' => 'phpn_int(68)', 'CURLOPT_TIMEOUT' => 'phpn_int(13)', 
        'CURLOPT_TIMEOUT_MS' => 'phpn_int(155)', 'CURLOPT_CONNECTTIMEOUT' => 'phpn_int(78)', 'CURLOPT_CONNECTTIMEOUT_MS' => 'phpn_int(156)', 
        'CURLOPT_USERAGENT' => 'phpn_int(10018)', 'CURLOPT_HEADER' => 'phpn_int(42)', 'CURLOPT_NOBODY' => 'phpn_int(44)', 
        'CURLOPT_SSL_VERIFYPEER' => 'phpn_int(64)', 'CURLOPT_SSL_VERIFYHOST' => 'phpn_int(81)', 'CURLOPT_USERPWD' => 'phpn_int(10005)', 
        'CURLOPT_ENCODING' => 'phpn_int(10102)', 'CURLOPT_HTTPGET' => 'phpn_int(80)', 'CURLOPT_CAINFO' => 'phpn_int(10065)', 
        'CURLOPT_VERBOSE' => 'phpn_int(41)', 'CURLOPT_REFERER' => 'phpn_int(10016)', 'CURLOPT_COOKIE' => 'phpn_int(10022)', 
        'CURLOPT_PROXY' => 'phpn_int(10004)', 'CURLOPT_HTTP_VERSION' => 'phpn_int(84)', 'CURLOPT_FAILONERROR' => 'phpn_int(45)', 
        'CURLOPT_PORT' => 'phpn_int(3)', 'CURLOPT_HTTPAUTH' => 'phpn_int(107)', 'CURLOPT_XOAUTH2_BEARER' => 'phpn_int(10220)', 
        'CURLINFO_HTTP_CODE' => 'phpn_int(2097154)', 'CURLINFO_RESPONSE_CODE' => 'phpn_int(2097154)', 'CURLINFO_EFFECTIVE_URL' => 'phpn_int(1048577)', 
        'CURLINFO_CONTENT_TYPE' => 'phpn_int(1048594)', 'CURLINFO_TOTAL_TIME' => 'phpn_int(3145731)', 'CURLINFO_HEADER_SIZE' => 'phpn_int(2097163)', 
        'CURLINFO_REDIRECT_COUNT' => 'phpn_int(2097172)', 'CURLINFO_SIZE_DOWNLOAD' => 'phpn_int(3145736)', 'CURLINFO_PRIMARY_IP' => 'phpn_int(1048608)', 
        'CURLINFO_PRIMARY_PORT' => 'phpn_int(2097192)', 'CURLINFO_CONNECT_TIME' => 'phpn_int(3145733)', 'CURLINFO_NAMELOOKUP_TIME' => 'phpn_int(3145732)', 
        'CURLINFO_REDIRECT_URL' => 'phpn_int(1048607)', 'CURLINFO_REQUEST_SIZE' => 'phpn_int(2097164)', 'CURLINFO_SIZE_UPLOAD' => 'phpn_int(3145735)', 
        'CURLE_OK' => 'phpn_int(0)', 'CURLE_COULDNT_RESOLVE_HOST' => 'phpn_int(6)', 'CURLE_COULDNT_CONNECT' => 'phpn_int(7)', 
        'CURLE_OPERATION_TIMEDOUT' => 'phpn_int(28)', 'CURLE_HTTP_RETURNED_ERROR' => 'phpn_int(22)', 'CURLE_SSL_CONNECT_ERROR' => 'phpn_int(35)', 
        'CURL_HTTP_VERSION_1_1' => 'phpn_int(2)', 'CURL_HTTP_VERSION_2_0' => 'phpn_int(3)', 'CURLAUTH_BASIC' => 'phpn_int(1)', 
        'CURLAUTH_BEARER' => 'phpn_int(64)',
        'PHP_URL_SCHEME' => 'phpn_int(0)', 'PHP_URL_HOST' => 'phpn_int(1)', 'PHP_URL_PORT' => 'phpn_int(2)', 'PHP_URL_USER' => 'phpn_int(3)',
        'PHP_URL_PASS' => 'phpn_int(4)', 'PHP_URL_PATH' => 'phpn_int(5)', 'PHP_URL_QUERY' => 'phpn_int(6)', 'PHP_URL_FRAGMENT' => 'phpn_int(7)',
        'STREAM_SHUT_RD' => 'phpn_int(0)', 'STREAM_SHUT_WR' => 'phpn_int(1)', 'STREAM_SHUT_RDWR' => 'phpn_int(2)',
        'STREAM_CLIENT_CONNECT' => 'phpn_int(4)', 'STREAM_SERVER_BIND' => 'phpn_int(4)', 'STREAM_SERVER_LISTEN' => 'phpn_int(8)',
        'SEEK_CUR' => 'phpn_int(1)',
        'SEEK_END' => 'phpn_int(2)',
        'DIRECTORY_SEPARATOR' => ['str', '/'],
        'PREG_PATTERN_ORDER' => 'phpn_int(1)',
        'PREG_SET_ORDER' => 'phpn_int(2)',
        'PREG_OFFSET_CAPTURE' => 'phpn_int(256)',
        'PREG_UNMATCHED_AS_NULL' => 'phpn_int(512)',
        'PREG_SPLIT_NO_EMPTY' => 'phpn_int(1)',
        'PREG_SPLIT_DELIM_CAPTURE' => 'phpn_int(2)',
        'PREG_SPLIT_OFFSET_CAPTURE' => 'phpn_int(4)',
        'PREG_GREP_INVERT' => 'phpn_int(1)',
        'PREG_NO_ERROR' => 'phpn_int(0)', 'PREG_INTERNAL_ERROR' => 'phpn_int(1)', 'PREG_BACKTRACK_LIMIT_ERROR' => 'phpn_int(2)',
        'PREG_RECURSION_LIMIT_ERROR' => 'phpn_int(3)', 'PREG_BAD_UTF8_ERROR' => 'phpn_int(4)', 'PREG_BAD_UTF8_OFFSET_ERROR' => 'phpn_int(5)',
        'PREG_JIT_STACKLIMIT_ERROR' => 'phpn_int(6)',
        'JSON_OBJECT_AS_ARRAY' => 'phpn_int(1)',
        'JSON_ERROR_NONE' => 'phpn_int(0)',
        'JSON_ERROR_DEPTH' => 'phpn_int(1)',
        'JSON_ERROR_SYNTAX' => 'phpn_int(4)',
        'JSON_HEX_TAG' => 'phpn_int(1)', 'JSON_HEX_AMP' => 'phpn_int(2)', 'JSON_HEX_APOS' => 'phpn_int(4)', 'JSON_HEX_QUOT' => 'phpn_int(8)',
        'JSON_FORCE_OBJECT' => 'phpn_int(16)', 'JSON_NUMERIC_CHECK' => 'phpn_int(32)', 'JSON_PARTIAL_OUTPUT_ON_ERROR' => 'phpn_int(512)',
        'JSON_PRESERVE_ZERO_FRACTION' => 'phpn_int(1024)', 'JSON_UNESCAPED_LINE_TERMINATORS' => 'phpn_int(2048)',
        'JSON_BIGINT_AS_STRING' => 'phpn_int(2)', 'JSON_INVALID_UTF8_IGNORE' => 'phpn_int(1048576)',
        'JSON_INVALID_UTF8_SUBSTITUTE' => 'phpn_int(2097152)',
        'JSON_ERROR_STATE_MISMATCH' => 'phpn_int(2)', 'JSON_ERROR_CTRL_CHAR' => 'phpn_int(3)', 'JSON_ERROR_UTF8' => 'phpn_int(5)',
        'JSON_ERROR_RECURSION' => 'phpn_int(6)', 'JSON_ERROR_INF_OR_NAN' => 'phpn_int(7)', 'JSON_ERROR_UNSUPPORTED_TYPE' => 'phpn_int(8)',
        'JSON_ERROR_INVALID_PROPERTY_NAME' => 'phpn_int(9)', 'JSON_ERROR_UTF16' => 'phpn_int(10)',
        'MB_CASE_UPPER' => 'phpn_int(0)',
        'MB_CASE_LOWER' => 'phpn_int(1)',
        'MB_CASE_TITLE' => 'phpn_int(2)',
        'SCANDIR_SORT_DESCENDING' => 'phpn_int(1)',
        'DATE_ATOM' => ['str', 'Y-m-d\\TH:i:sP'],
        // password_hash() (lib/password.php): bcrypt; Argon2 is not available (no libsodium/libargon2 in the runtime)
        'PASSWORD_DEFAULT' => ['str', '2y'], 'PASSWORD_BCRYPT' => ['str', '2y'], 'PASSWORD_BCRYPT_DEFAULT_COST' => 'phpn_int(10)',
        'PASSWORD_ARGON2I' => ['str', 'argon2i'], 'PASSWORD_ARGON2ID' => ['str', 'argon2id'],
    ];

    /**
     * PHP extensions phpn implements, each with a function whose presence (runtime builtin or a function in lib/)
     * proves it; null: always there. Used by extension_loaded() at compile time and by the package manager
     * to warn about ext-* requirements.
     */
    public const EXTENSIONS = [
        'core' => null, 'standard' => null, 'spl' => null, 'date' => null, 'pcre' => 'preg_match', 'json' => 'json_decode',
        'ctype' => 'ctype_alpha', 'mbstring' => 'mb_strlen', 'iconv' => 'iconv', 'hash' => 'hash_hmac', 'random' => 'random_bytes',
        'curl' => 'curl_init', 'pdo' => null, 'pdo_sqlite' => null, 'pdo_pgsql' => null, 'pdo_mysql' => null,
        'posix' => 'posix_getpid', 'pcntl' => 'pcntl_fork', 'sockets' => null, 'filter' => 'filter_var',
        'tokenizer' => 'token_get_all', 'bcmath' => 'bcadd', 'gmp' => 'gmp_add', 'intl' => 'intl_get_error_code',
        'openssl' => 'openssl_encrypt', 'sodium' => 'sodium_crypto_box', 'zlib' => 'gzcompress', 'xml' => 'xml_parser_create',
        'simplexml' => 'simplexml_load_string', 'dom' => 'dom_import_simplexml', 'libxml' => 'libxml_use_internal_errors',
        'fileinfo' => 'finfo_open', 'gd' => 'imagecreate', 'exif' => 'exif_read_data', 'session' => 'session_start',
        'reflection' => '__phpn_reflection', 'mysqli' => 'mysqli_connect', 'zip' => 'zip_open', 'xmlwriter' => 'xmlwriter_open_memory',
    ];

    /** @var array<string, true>|null functions declared in lib/*.php and src/prelude.php */
    private static ?array $libFuncs = null;

    /** Whether phpn implements PHP extension $ext (lowercase, without "ext-") */
    public static function hasExtension(string $ext): bool
    {
        $ext = strtolower($ext);
        if (!array_key_exists($ext, self::EXTENSIONS)) {
            return false;
        }
        $probe = self::EXTENSIONS[$ext];
        if ($probe === null || isset(self::FUNCS[$probe]) || isset(self::REF_FUNCS[$probe])) {
            return true;
        }
        if (self::$libFuncs === null) {
            self::$libFuncs = [];
            $root = dirname(__DIR__, 2);
            foreach (array_merge(glob("$root/lib/*.php") ?: [], ["$root/src/prelude.php"]) as $f) {
                preg_match_all('/^\s*function\s+&?\s*([A-Za-z_]\w*)\s*\(/m', (string)file_get_contents($f), $m);
                foreach ($m[1] as $fn) {
                    self::$libFuncs[strtolower($fn)] = true;
                }
            }
        }
        return isset(self::$libFuncs[$probe]);
    }

    public static function resolve(string $lcname): string
    {
        if (array_key_exists($lcname, self::ALIASES)) {
            return self::ALIASES[$lcname];
        }
        return $lcname;
    }
}
