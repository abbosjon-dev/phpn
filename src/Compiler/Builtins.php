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
        'ucwords' => [1, 2], 'trim' => [1, 2], 'ltrim' => [1, 2], 'rtrim' => [1, 2], 'str_repeat' => [2, 2],
        'substr' => [2, 3], 'strpos' => [2, 3], 'stripos' => [2, 3], 'strrpos' => [2, 3], 'str_contains' => [2, 2],
        'str_starts_with' => [2, 2], 'str_ends_with' => [2, 2], 'str_replace' => [3, 3], 'strrev' => [1, 1],
        'str_split' => [1, 2], 'explode' => [2, 3], 'implode' => [1, 2], 'ord' => [1, 1], 'chr' => [1, 1],
        'str_pad' => [2, 4], 'strcmp' => [2, 2], 'sprintf' => [1, -1], 'printf' => [1, -1], 'number_format' => [1, 4],
        // math
        'round' => [1, 3], 'floor' => [1, 1], 'ceil' => [1, 1], 'sqrt' => [1, 1], 'sin' => [1, 1], 'cos' => [1, 1],
        'tan' => [1, 1], 'log' => [1, 2], 'exp' => [1, 1], 'pi' => [0, 0], 'fmod' => [2, 2], 'is_nan' => [1, 1],
        'is_infinite' => [1, 1], 'is_finite' => [1, 1], 'abs' => [1, 1], 'intdiv' => [2, 2], 'pow' => [2, 2],
        'max' => [1, -1], 'min' => [1, -1], 'rand' => [0, 2], 'random_int' => [2, 2],
        'microtime' => [0, 1], 'time' => [0, 0], 'hrtime' => [0, 1], 'usleep' => [1, 1],
        // types
        'intval' => [1, 2], 'floatval' => [1, 1], 'strval' => [1, 1], 'boolval' => [1, 1], 'is_int' => [1, 1],
        'is_float' => [1, 1], 'is_string' => [1, 1], 'is_bool' => [1, 1], 'is_array' => [1, 1], 'is_null' => [1, 1],
        'is_callable' => [1, 3], 'is_numeric' => [1, 1], 'gettype' => [1, 1], 'get_debug_type' => [1, 1],
        'var_dump' => [1, -1], 'print_r' => [1, 2], 'var_export' => [1, 2],
        // arrays
        'count' => [1, 2], 'array_keys' => [1, 3], 'array_values' => [1, 1], 'in_array' => [2, 3],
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
        'property_exists' => [2, 2], 'class_exists' => [1, 2], 'interface_exists' => [1, 2], 'spl_autoload_register' => [0, 3], 'spl_autoload_unregister' => [1, 1], 'spl_autoload_functions' => [0, 0], 'spl_autoload_call' => [1, 1], 'spl_autoload' => [1, 2], 'spl_autoload_extensions' => [0, 1], 'class_alias' => [2, 3], 'is_a' => [2, 3],
        'is_subclass_of' => [2, 3], 'spl_object_id' => [1, 1], 'get_mangled_object_vars' => [1, 1], 'iterator_to_array' => [1, 2], 'iterator_count' => [1, 1], 'iterator_apply' => [2, 3], 'get_class_vars' => [1, 1],
        'opendir' => [1, 2], 'readdir' => [0, 1], 'rewinddir' => [0, 1], 'closedir' => [0, 1], 'preg_last_error' => [0, 0], 'preg_last_error_msg' => [0, 0],
        'iconv' => [3, 3], 'iconv_strlen' => [1, 2], 'iconv_substr' => [2, 4], 'iconv_strpos' => [2, 4], 'iconv_strrpos' => [2, 3],
        'iconv_get_encoding' => [0, 1], 'iconv_set_encoding' => [2, 2],
        'basename' => [1, 2], 'dirname' => [1, 2],
        // files and streams
        'fopen' => [2, 4], 'fclose' => [1, 1], 'fgets' => [1, 2], 'fgetc' => [1, 1], 'fread' => [2, 2], 'fwrite' => [2, 3],
        'feof' => [1, 1], 'fflush' => [1, 1], 'rewind' => [1, 1], 'ftell' => [1, 1], 'fseek' => [2, 3],
        'stream_get_contents' => [1, 3],
        // sockets (runtime/net.c; PHP part in lib/net.php)
        'getmypid' => [0, 0], 'ctype_digit' => [1, 1], 'ctype_alpha' => [1, 1], 'ctype_alnum' => [1, 1], 'ctype_space' => [1, 1], 'ctype_upper' => [1, 1], 'ctype_lower' => [1, 1], 'ctype_xdigit' => [1, 1], 'ctype_punct' => [1, 1], 'ctype_cntrl' => [1, 1], 'ctype_print' => [1, 1], 'ctype_graph' => [1, 1], 'is_resource' => [1, 1], 'get_resource_type' => [1, 1], 'get_resource_id' => [1, 1], 'trigger_error' => [1, 2], 'user_error' => [1, 2], '__warn_caller' => [1, 1],
        // processes (runtime/proc.c; pcntl_waitpid — lib/prelude)
        'pcntl_fork' => [0, 0], '__waitpid' => [2, 2], 'pcntl_wifexited' => [1, 1], 'pcntl_wexitstatus' => [1, 1],
        'pcntl_wifsignaled' => [1, 1], 'pcntl_wtermsig' => [1, 1], 'posix_kill' => [2, 2], 'posix_getpid' => [0, 0],
        'posix_getppid' => [0, 0], '__prefork' => [1, 2], '__ws_unmask' => [2, 2], '__named_bag' => [1, 1],
        '__sock_server' => [2, 3], '__sock_accept' => [2, 2], '__sock_client' => [2, 2], '__sock_error' => [0, 0],
        '__sock_poll' => [3, 3], '__udg_bind' => [1, 1], '__udg_recv' => [1, 1], '__udg_send' => [2, 2], 'stream_socket_get_name' => [2, 2], 'stream_set_timeout' => [2, 3],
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
        'preg_replace' => [3, 5], '__preg_count' => [0, 0], 'preg_replace_callback' => [3, 6], 'preg_replace_callback_array' => [2, 5], 'preg_split' => [2, 4], 'preg_quote' => [1, 2],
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
        'array_udiff' => [2, -1], 'array_uintersect' => [2, -1], 'array_diff_ukey' => [2, -1], 'array_intersect_ukey' => [2, -1],
        'array_diff_uassoc' => [2, -1], 'array_intersect_uassoc' => [2, -1], 'array_udiff_assoc' => [2, -1], 'array_uintersect_assoc' => [2, -1],
        'array_udiff_uassoc' => [3, -1], 'array_uintersect_uassoc' => [3, -1],
        'array_find' => [2, 2], 'array_find_key' => [2, 2], 'array_any' => [2, 2], 'array_all' => [2, 2],
        'array_first' => [1, 1], 'array_last' => [1, 1], 'fpow' => [2, 2], 'clamp' => [3, 3], 'get_error_handler' => [0, 0], 'get_exception_handler' => [0, 0],
        'current' => [1, 1], 'key' => [1, 1], 'is_countable' => [1, 1], 'is_iterable' => [1, 1], 'is_scalar' => [1, 1],
        'sinh' => [1, 1], 'cosh' => [1, 1], 'tanh' => [1, 1], 'asinh' => [1, 1], 'acosh' => [1, 1], 'atanh' => [1, 1],
        'log1p' => [1, 1], 'expm1' => [1, 1], 'fdiv' => [2, 2], 'lcg_value' => [0, 0],
        'mb_stripos' => [2, 4], 'mb_strrpos' => [2, 4], 'mb_strripos' => [2, 4], 'mb_strstr' => [2, 4], 'mb_stristr' => [2, 4], 'mb_strrchr' => [2, 4], 'mb_strrichr' => [2, 4], 'mb_ord' => [1, 2],
        'mb_chr' => [1, 2], 'mb_strwidth' => [1, 2], 'mb_strimwidth' => [3, 5], 'mb_ucfirst' => [1, 2], 'mb_lcfirst' => [1, 2],
        'mb_trim' => [1, 3], 'mb_ltrim' => [1, 3], 'mb_rtrim' => [1, 3], 'mb_check_encoding' => [0, 2],
        'mb_detect_encoding' => [1, 3], 'mb_convert_encoding' => [2, 3],
        'get_class_methods' => [1, 1], 'class_implements' => [1, 2], 'class_parents' => [1, 2], 'class_uses' => [1, 2], 'enum_exists' => [1, 2],
        'trait_exists' => [1, 2], 'spl_object_hash' => [1, 1],
        'cal_days_in_month' => [3, 3], 'gmmktime' => [0, 6], 'getdate' => [0, 1], 'localtime' => [0, 2], 'idate' => [1, 2],
        'md5_file' => [1, 2], 'sha1_file' => [1, 2], 'hash_file' => [2, 4], 'hash_algos' => [0, 0], 'readfile' => [1, 3],
        'tmpfile' => [0, 0], 'stat' => [1, 1], 'fstat' => [1, 1], 'fileperms' => [1, 1], 'is_link' => [1, 1],
        'clearstatcache' => [0, 2], 'flock' => [2, 3], 'shell_exec' => [1, 1], '__exec' => [2, 2],
        'str_rot13' => [1, 1], 'quoted_printable_encode' => [1, 1], 'quoted_printable_decode' => [1, 1],
        '__stream_filters' => [3, 3], '__stream_replace' => [2, 2], '__filter_resource' => [0, 0], '__stream_rw' => [1, 1], '__fn_params' => [1, 1], '__closure_uses' => [1, 1], '__method_info' => [2, 2], '__class_flags' => [1, 1], '__class_name' => [1, 1], '__class_members' => [1, 1], 'debug_backtrace' => [0, 2], '__new_without_ctor' => [1, 1], '__lazy_state' => [1, 1], '__lazy_make' => [5, 5], '__lazy_init' => [2, 2], '__lazy_initializer' => [1, 1], '__lazy_prop' => [5, 5], 'stream_get_meta_data' => [1, 1], 'stream_set_chunk_size' => [2, 2], 'stream_set_write_buffer' => [2, 2], 'stream_set_read_buffer' => [2, 2], 'stream_is_local' => [1, 1], 'stream_supports_lock' => [1, 1], 'stream_isatty' => [1, 1], 'fsync' => [1, 1], 'stream_copy_to_stream' => [2, 4], 'stream_get_line' => [2, 3],
        'fileinode' => [1, 1], 'fileowner' => [1, 1], 'filegroup' => [1, 1], 'fileatime' => [1, 1], 'filectime' => [1, 1],
        'filetype' => [1, 1], 'lstat' => [1, 1], 'readlink' => [1, 1], 'is_executable' => [1, 1], 'ftruncate' => [2, 2], 'fpassthru' => [1, 1],
        'php_sapi_name' => [0, 0], 'phpversion' => [0, 1], 'php_uname' => [0, 1], 'gethostname' => [0, 0],
        'error_log' => [1, 4], 'error_reporting' => [0, 1], 'json_validate' => [1, 3],
        // internal: generator operations (for the Generator class in the prelude)
        '__phpn_gen' => [2, 3], '__phpn_fiber' => [1, 3],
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
        '__ui_clip' => [4, 4], '__ui_unclip' => [0, 0], '__ui_image' => [5, 8], '__ui_image_load' => [1, 1], '__ui_image_from' => [1, 1], '__ui_image_free' => [1, 1], '__ui_palette' => [1, 1],
        '__ui_now' => [0, 0], '__ui_clipboard_get' => [0, 0], '__ui_clipboard_set' => [1, 1], '__ui_cursor' => [1, 1], '__ui_live' => [1, 1],
        '__ui_ime' => [4, 4], '__ui_a11y' => [1, 1],
        // platform views (runtime/ui_pview.c)
        '__ui_pview' => [8, 8], '__ui_pview_end' => [0, 0], '__ui_pview_native' => [1, 1], '__ui_pviews' => [0, 0], '__ui_open_url' => [1, 1],
        // map tiles over HTTP (runtime/ui_tiles.c)
        '__ui_tile_fetch' => [2, 2], '__ui_tile_done' => [0, 0], '__ui_density' => [0, 0],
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
        'random' => ['__rnd_seed' => [3, 3], '__rnd_generate' => [1, 1], '__rnd_jump' => [3, 3], '__rnd' => [2, 5]],
        'bcmath' => ['__bc' => [2, 6]],
        'gd' => ['__gd_new' => [2, 2], '__gd_decode' => [1, 1], '__gd_encode' => [3, 3], '__gd' => [2, 12]],
        'intl' => ['__intl_loc' => [1, 1], '__intl_locs' => [0, 0], '__intl_global' => [0, 0]],
        'intl_uni' => ['__uni_norm' => [2, 2], '__uni_rawdec' => [2, 2], '__uni_prop' => [1, 1], '__uni_map' => [2, 2],
            '__uni_case' => [2, 2], '__uni_breaks' => [1, 1]],
        'intl_coll' => ['__coll_key' => [3, 3], '__coll_tailoring' => [1, 1]],
        'intl_translit' => ['__tr_data' => [1, 1], '__tr_han' => [1, 1]],
        'intl_brk' => ['__brk_run' => [2, 2], '__brk_rules' => [2, 2]],
        'intl_spoof' => ['__spoof_rss' => [2, 2], '__spoof_script' => [1, 1], '__spoof_map' => [1, 1], '__spoof_fix' => [1, 1],
            '__spoof_dotlead' => [1, 1], '__spoof_zero' => [1, 1], '__spoof_locale_scripts' => [1, 1]],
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
        'forward_static_call' => 'call_user_func', 'forward_static_call_array' => 'call_user_func_array',
        'join' => 'implode', 'is_integer' => 'is_int', 'is_long' => 'is_int', 'is_double' => 'is_float',
        'mt_rand' => 'rand', 'srand' => 'mt_srand', 'sizeof' => 'count', 'key_exists' => 'array_key_exists', 'chop' => 'rtrim',
        'doubleval' => 'floatval', 'is_writeable' => 'is_writable', 'fputs' => 'fwrite', 'pos' => 'current',
        'getrandmax' => 'mt_getrandmax', 'strchr' => 'strstr', 'fdatasync' => 'fsync',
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
        'PHP_VERSION' => ['str', '8.6.0'],     // the PHP version phpn implements (also phpversion(), PHP_*_VERSION, PHP_VERSION_ID)
        'PHP_OS' => 'phpn_str(PHPN_OS, sizeof PHPN_OS - 1)',
        'PHP_OS_FAMILY' => 'phpn_str(PHPN_OS_FAMILY, sizeof PHPN_OS_FAMILY - 1)',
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
        'ARRAY_FILTER_USE_BOTH' => 'phpn_int(1)', 'ARRAY_FILTER_USE_VALUE' => 'phpn_int(0)',
        'PHP_BUILD_DATE' => 'phpn_str_cstr(__DATE__ " " __TIME__)',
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
        'PHP_MAJOR_VERSION' => 'phpn_int(8)', 'PHP_MINOR_VERSION' => 'phpn_int(6)', 'PHP_RELEASE_VERSION' => 'phpn_int(0)',
        'PHP_VERSION_ID' => 'phpn_int(80600)', 'PHP_FLOAT_DIG' => 'phpn_int(15)', 'E_STRICT' => 'phpn_int(2048)',
        'E_PARSE' => 'phpn_int(4)', 'E_CORE_ERROR' => 'phpn_int(16)', 'E_CORE_WARNING' => 'phpn_int(32)',
        'E_COMPILE_ERROR' => 'phpn_int(64)', 'E_COMPILE_WARNING' => 'phpn_int(128)', 'E_RECOVERABLE_ERROR' => 'phpn_int(4096)',
        'COUNT_NORMAL' => 'phpn_int(0)', 'SORT_NATURAL' => 'phpn_int(6)',
        'SORT_FLAG_CASE' => 'phpn_int(8)', 'SORT_LOCALE_STRING' => 'phpn_int(5)',
        'JSON_UNESCAPED_SLASHES' => 'phpn_int(64)',
        'JSON_UNESCAPED_UNICODE' => 'phpn_int(256)',
        'JSON_THROW_ON_ERROR' => 'phpn_int(4194304)',
        'E_ALL' => 'phpn_int(30719)', 'E_ERROR' => 'phpn_int(1)', 'E_WARNING' => 'phpn_int(2)', 'E_NOTICE' => 'phpn_int(8)',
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
        'JSON_ERROR_NON_BACKED_ENUM' => 'phpn_int(11)',
        'MB_CASE_UPPER' => 'phpn_int(0)',
        'MB_CASE_LOWER' => 'phpn_int(1)',
        'MB_CASE_TITLE' => 'phpn_int(2)',
        'SCANDIR_SORT_DESCENDING' => 'phpn_int(1)',
        // intl (lib/intl_base.php): grapheme_extract, IDNA, ULOC and U_* error codes
        'INTL_MAX_LOCALE_LEN' => 'phpn_int(156)', 'GRAPHEME_EXTR_COUNT' => 'phpn_int(0)', 'GRAPHEME_EXTR_MAXBYTES' => 'phpn_int(1)', 'GRAPHEME_EXTR_MAXCHARS' => 'phpn_int(2)',
        'IDNA_DEFAULT' => 'phpn_int(0)', 'IDNA_ALLOW_UNASSIGNED' => 'phpn_int(1)', 'IDNA_USE_STD3_RULES' => 'phpn_int(2)', 'IDNA_CHECK_BIDI' => 'phpn_int(4)',
        'IDNA_CHECK_CONTEXTJ' => 'phpn_int(8)', 'IDNA_NONTRANSITIONAL_TO_ASCII' => 'phpn_int(16)', 'IDNA_NONTRANSITIONAL_TO_UNICODE' => 'phpn_int(32)', 'INTL_IDNA_VARIANT_UTS46' => 'phpn_int(1)',
        'IDNA_ERROR_EMPTY_LABEL' => 'phpn_int(1)', 'IDNA_ERROR_LABEL_TOO_LONG' => 'phpn_int(2)', 'IDNA_ERROR_DOMAIN_NAME_TOO_LONG' => 'phpn_int(4)', 'IDNA_ERROR_LEADING_HYPHEN' => 'phpn_int(8)',
        'IDNA_ERROR_TRAILING_HYPHEN' => 'phpn_int(16)', 'IDNA_ERROR_HYPHEN_3_4' => 'phpn_int(32)', 'IDNA_ERROR_LEADING_COMBINING_MARK' => 'phpn_int(64)', 'IDNA_ERROR_DISALLOWED' => 'phpn_int(128)',
        'IDNA_ERROR_PUNYCODE' => 'phpn_int(256)', 'IDNA_ERROR_LABEL_HAS_DOT' => 'phpn_int(512)', 'IDNA_ERROR_INVALID_ACE_LABEL' => 'phpn_int(1024)', 'IDNA_ERROR_BIDI' => 'phpn_int(2048)',
        'IDNA_ERROR_CONTEXTJ' => 'phpn_int(4096)', 'ULOC_ACTUAL_LOCALE' => 'phpn_int(0)', 'ULOC_VALID_LOCALE' => 'phpn_int(1)', 'U_USING_FALLBACK_WARNING' => 'phpn_int(-128)',
        'U_ERROR_WARNING_START' => 'phpn_int(-128)', 'U_USING_DEFAULT_WARNING' => 'phpn_int(-127)', 'U_SAFECLONE_ALLOCATED_WARNING' => 'phpn_int(-126)', 'U_STATE_OLD_WARNING' => 'phpn_int(-125)',
        'U_STRING_NOT_TERMINATED_WARNING' => 'phpn_int(-124)', 'U_SORT_KEY_TOO_SHORT_WARNING' => 'phpn_int(-123)', 'U_AMBIGUOUS_ALIAS_WARNING' => 'phpn_int(-122)', 'U_DIFFERENT_UCA_VERSION' => 'phpn_int(-121)',
        'U_ERROR_WARNING_LIMIT' => 'phpn_int(-119)', 'U_ZERO_ERROR' => 'phpn_int(0)', 'U_ILLEGAL_ARGUMENT_ERROR' => 'phpn_int(1)', 'U_MISSING_RESOURCE_ERROR' => 'phpn_int(2)',
        'U_INVALID_FORMAT_ERROR' => 'phpn_int(3)', 'U_FILE_ACCESS_ERROR' => 'phpn_int(4)', 'U_INTERNAL_PROGRAM_ERROR' => 'phpn_int(5)', 'U_MESSAGE_PARSE_ERROR' => 'phpn_int(6)',
        'U_MEMORY_ALLOCATION_ERROR' => 'phpn_int(7)', 'U_INDEX_OUTOFBOUNDS_ERROR' => 'phpn_int(8)', 'U_PARSE_ERROR' => 'phpn_int(9)', 'U_INVALID_CHAR_FOUND' => 'phpn_int(10)',
        'U_TRUNCATED_CHAR_FOUND' => 'phpn_int(11)', 'U_ILLEGAL_CHAR_FOUND' => 'phpn_int(12)', 'U_INVALID_TABLE_FORMAT' => 'phpn_int(13)', 'U_INVALID_TABLE_FILE' => 'phpn_int(14)',
        'U_BUFFER_OVERFLOW_ERROR' => 'phpn_int(15)', 'U_UNSUPPORTED_ERROR' => 'phpn_int(16)', 'U_RESOURCE_TYPE_MISMATCH' => 'phpn_int(17)', 'U_ILLEGAL_ESCAPE_SEQUENCE' => 'phpn_int(18)',
        'U_UNSUPPORTED_ESCAPE_SEQUENCE' => 'phpn_int(19)', 'U_NO_SPACE_AVAILABLE' => 'phpn_int(20)', 'U_CE_NOT_FOUND_ERROR' => 'phpn_int(21)', 'U_PRIMARY_TOO_LONG_ERROR' => 'phpn_int(22)',
        'U_STATE_TOO_OLD_ERROR' => 'phpn_int(23)', 'U_TOO_MANY_ALIASES_ERROR' => 'phpn_int(24)', 'U_ENUM_OUT_OF_SYNC_ERROR' => 'phpn_int(25)', 'U_INVARIANT_CONVERSION_ERROR' => 'phpn_int(26)',
        'U_INVALID_STATE_ERROR' => 'phpn_int(27)', 'U_COLLATOR_VERSION_MISMATCH' => 'phpn_int(28)', 'U_USELESS_COLLATOR_ERROR' => 'phpn_int(29)', 'U_NO_WRITE_PERMISSION' => 'phpn_int(30)',
        'U_STANDARD_ERROR_LIMIT' => 'phpn_int(32)', 'U_BAD_VARIABLE_DEFINITION' => 'phpn_int(65536)', 'U_PARSE_ERROR_START' => 'phpn_int(65536)', 'U_MALFORMED_RULE' => 'phpn_int(65537)',
        'U_MALFORMED_SET' => 'phpn_int(65538)', 'U_MALFORMED_SYMBOL_REFERENCE' => 'phpn_int(65539)', 'U_MALFORMED_UNICODE_ESCAPE' => 'phpn_int(65540)', 'U_MALFORMED_VARIABLE_DEFINITION' => 'phpn_int(65541)',
        'U_MALFORMED_VARIABLE_REFERENCE' => 'phpn_int(65542)', 'U_MISMATCHED_SEGMENT_DELIMITERS' => 'phpn_int(65543)', 'U_MISPLACED_ANCHOR_START' => 'phpn_int(65544)', 'U_MISPLACED_CURSOR_OFFSET' => 'phpn_int(65545)',
        'U_MISPLACED_QUANTIFIER' => 'phpn_int(65546)', 'U_MISSING_OPERATOR' => 'phpn_int(65547)', 'U_MISSING_SEGMENT_CLOSE' => 'phpn_int(65548)', 'U_MULTIPLE_ANTE_CONTEXTS' => 'phpn_int(65549)',
        'U_MULTIPLE_CURSORS' => 'phpn_int(65550)', 'U_MULTIPLE_POST_CONTEXTS' => 'phpn_int(65551)', 'U_TRAILING_BACKSLASH' => 'phpn_int(65552)', 'U_UNDEFINED_SEGMENT_REFERENCE' => 'phpn_int(65553)',
        'U_UNDEFINED_VARIABLE' => 'phpn_int(65554)', 'U_UNQUOTED_SPECIAL' => 'phpn_int(65555)', 'U_UNTERMINATED_QUOTE' => 'phpn_int(65556)', 'U_RULE_MASK_ERROR' => 'phpn_int(65557)',
        'U_MISPLACED_COMPOUND_FILTER' => 'phpn_int(65558)', 'U_MULTIPLE_COMPOUND_FILTERS' => 'phpn_int(65559)', 'U_INVALID_RBT_SYNTAX' => 'phpn_int(65560)', 'U_INVALID_PROPERTY_PATTERN' => 'phpn_int(65561)',
        'U_MALFORMED_PRAGMA' => 'phpn_int(65562)', 'U_UNCLOSED_SEGMENT' => 'phpn_int(65563)', 'U_ILLEGAL_CHAR_IN_SEGMENT' => 'phpn_int(65564)', 'U_VARIABLE_RANGE_EXHAUSTED' => 'phpn_int(65565)',
        'U_VARIABLE_RANGE_OVERLAP' => 'phpn_int(65566)', 'U_ILLEGAL_CHARACTER' => 'phpn_int(65567)', 'U_INTERNAL_TRANSLITERATOR_ERROR' => 'phpn_int(65568)', 'U_INVALID_ID' => 'phpn_int(65569)',
        'U_INVALID_FUNCTION' => 'phpn_int(65570)', 'U_PARSE_ERROR_LIMIT' => 'phpn_int(65571)', 'U_UNEXPECTED_TOKEN' => 'phpn_int(65792)', 'U_FMT_PARSE_ERROR_START' => 'phpn_int(65792)',
        'U_MULTIPLE_DECIMAL_SEPARATORS' => 'phpn_int(65793)', 'U_MULTIPLE_DECIMAL_SEPERATORS' => 'phpn_int(65793)', 'U_MULTIPLE_EXPONENTIAL_SYMBOLS' => 'phpn_int(65794)', 'U_MALFORMED_EXPONENTIAL_PATTERN' => 'phpn_int(65795)',
        'U_MULTIPLE_PERCENT_SYMBOLS' => 'phpn_int(65796)', 'U_MULTIPLE_PERMILL_SYMBOLS' => 'phpn_int(65797)', 'U_MULTIPLE_PAD_SPECIFIERS' => 'phpn_int(65798)', 'U_PATTERN_SYNTAX_ERROR' => 'phpn_int(65799)',
        'U_ILLEGAL_PAD_POSITION' => 'phpn_int(65800)', 'U_UNMATCHED_BRACES' => 'phpn_int(65801)', 'U_UNSUPPORTED_PROPERTY' => 'phpn_int(65802)', 'U_UNSUPPORTED_ATTRIBUTE' => 'phpn_int(65803)',
        'U_FMT_PARSE_ERROR_LIMIT' => 'phpn_int(65812)', 'U_BRK_INTERNAL_ERROR' => 'phpn_int(66048)', 'U_BRK_ERROR_START' => 'phpn_int(66048)', 'U_BRK_HEX_DIGITS_EXPECTED' => 'phpn_int(66049)',
        'U_BRK_SEMICOLON_EXPECTED' => 'phpn_int(66050)', 'U_BRK_RULE_SYNTAX' => 'phpn_int(66051)', 'U_BRK_UNCLOSED_SET' => 'phpn_int(66052)', 'U_BRK_ASSIGN_ERROR' => 'phpn_int(66053)',
        'U_BRK_VARIABLE_REDFINITION' => 'phpn_int(66054)', 'U_BRK_MISMATCHED_PAREN' => 'phpn_int(66055)', 'U_BRK_NEW_LINE_IN_QUOTED_STRING' => 'phpn_int(66056)', 'U_BRK_UNDEFINED_VARIABLE' => 'phpn_int(66057)',
        'U_BRK_INIT_ERROR' => 'phpn_int(66058)', 'U_BRK_RULE_EMPTY_SET' => 'phpn_int(66059)', 'U_BRK_UNRECOGNIZED_OPTION' => 'phpn_int(66060)', 'U_BRK_MALFORMED_RULE_TAG' => 'phpn_int(66061)',
        'U_BRK_ERROR_LIMIT' => 'phpn_int(66062)', 'U_REGEX_INTERNAL_ERROR' => 'phpn_int(66304)', 'U_REGEX_ERROR_START' => 'phpn_int(66304)', 'U_REGEX_RULE_SYNTAX' => 'phpn_int(66305)',
        'U_REGEX_INVALID_STATE' => 'phpn_int(66306)', 'U_REGEX_BAD_ESCAPE_SEQUENCE' => 'phpn_int(66307)', 'U_REGEX_PROPERTY_SYNTAX' => 'phpn_int(66308)', 'U_REGEX_UNIMPLEMENTED' => 'phpn_int(66309)',
        'U_REGEX_MISMATCHED_PAREN' => 'phpn_int(66310)', 'U_REGEX_NUMBER_TOO_BIG' => 'phpn_int(66311)', 'U_REGEX_BAD_INTERVAL' => 'phpn_int(66312)', 'U_REGEX_MAX_LT_MIN' => 'phpn_int(66313)',
        'U_REGEX_INVALID_BACK_REF' => 'phpn_int(66314)', 'U_REGEX_INVALID_FLAG' => 'phpn_int(66315)', 'U_REGEX_LOOK_BEHIND_LIMIT' => 'phpn_int(66316)', 'U_REGEX_SET_CONTAINS_STRING' => 'phpn_int(66317)',
        'U_REGEX_ERROR_LIMIT' => 'phpn_int(66326)', 'U_IDNA_PROHIBITED_ERROR' => 'phpn_int(66560)', 'U_IDNA_ERROR_START' => 'phpn_int(66560)', 'U_IDNA_UNASSIGNED_ERROR' => 'phpn_int(66561)',
        'U_IDNA_CHECK_BIDI_ERROR' => 'phpn_int(66562)', 'U_IDNA_STD3_ASCII_RULES_ERROR' => 'phpn_int(66563)', 'U_IDNA_ACE_PREFIX_ERROR' => 'phpn_int(66564)', 'U_IDNA_VERIFICATION_ERROR' => 'phpn_int(66565)',
        'U_IDNA_LABEL_TOO_LONG_ERROR' => 'phpn_int(66566)', 'U_IDNA_ZERO_LENGTH_LABEL_ERROR' => 'phpn_int(66567)', 'U_IDNA_DOMAIN_NAME_TOO_LONG_ERROR' => 'phpn_int(66568)', 'U_IDNA_ERROR_LIMIT' => 'phpn_int(66569)',
        'U_STRINGPREP_PROHIBITED_ERROR' => 'phpn_int(66560)', 'U_STRINGPREP_UNASSIGNED_ERROR' => 'phpn_int(66561)', 'U_STRINGPREP_CHECK_BIDI_ERROR' => 'phpn_int(66562)', 'U_ERROR_LIMIT' => 'phpn_int(66818)',
        'INTL_ICU_VERSION' => ['str', '74.2'], 'INTL_ICU_DATA_VERSION' => ['str', '74.2'],
        'DATE_ATOM' => ['str', 'Y-m-d\\TH:i:sP'],
        // password_hash() (lib/password.php): bcrypt; Argon2 is not available (no libsodium/libargon2 in the runtime)
        'PASSWORD_DEFAULT' => ['str', '2y'], 'PASSWORD_BCRYPT' => ['str', '2y'], 'PASSWORD_BCRYPT_DEFAULT_COST' => 'phpn_int(12)',
        'PASSWORD_ARGON2I' => ['str', 'argon2i'], 'PASSWORD_ARGON2ID' => ['str', 'argon2id'],
        // generated from the constants of PHP 8.3 (extensions phpn implements)
        // Core
        'DEBUG_BACKTRACE_PROVIDE_OBJECT' => 'phpn_int(1)', 'DEBUG_BACKTRACE_IGNORE_ARGS' => 'phpn_int(2)', 'PHP_EXTRA_VERSION' => ['str', ''],
        'PHP_ZTS' => 'phpn_int(0)', 'PHP_DEBUG' => 'phpn_int(0)', 'PHP_SHLIB_SUFFIX' => ['str', 'so'], 'PHP_MAXPATHLEN' => 'phpn_int(4096)',
        'PHP_FD_SETSIZE' => 'phpn_int(1024)', 'PHP_OUTPUT_HANDLER_STARTED' => 'phpn_int(4096)', 'PHP_OUTPUT_HANDLER_DISABLED' => 'phpn_int(8192)',
        'UPLOAD_ERR_OK' => 'phpn_int(0)', 'UPLOAD_ERR_INI_SIZE' => 'phpn_int(1)', 'UPLOAD_ERR_FORM_SIZE' => 'phpn_int(2)',
        'UPLOAD_ERR_PARTIAL' => 'phpn_int(3)', 'UPLOAD_ERR_NO_FILE' => 'phpn_int(4)', 'UPLOAD_ERR_NO_TMP_DIR' => 'phpn_int(6)',
        'UPLOAD_ERR_CANT_WRITE' => 'phpn_int(7)', 'UPLOAD_ERR_EXTENSION' => 'phpn_int(8)',
        // date
        'DATE_ISO8601_EXPANDED' => ['str', 'X-m-d\\TH:i:sP'], 'SUNFUNCS_RET_TIMESTAMP' => 'phpn_int(0)', 'SUNFUNCS_RET_STRING' => 'phpn_int(1)',
        'SUNFUNCS_RET_DOUBLE' => 'phpn_int(2)',
        // pcre
        'PCRE_VERSION' => ['str', '10.42 2022-12-11'], 'PCRE_VERSION_MAJOR' => 'phpn_int(10)', 'PCRE_VERSION_MINOR' => 'phpn_int(42)',
        // filter
        'FILTER_FLAG_NONE' => 'phpn_int(0)', 'FILTER_REQUIRE_SCALAR' => 'phpn_int(33554432)', 'FILTER_REQUIRE_ARRAY' =>
        'phpn_int(16777216)', 'FILTER_FORCE_ARRAY' => 'phpn_int(67108864)', 'FILTER_NULL_ON_FAILURE' => 'phpn_int(134217728)',
        'FILTER_VALIDATE_INT' => 'phpn_int(257)', 'FILTER_VALIDATE_BOOLEAN' => 'phpn_int(258)', 'FILTER_VALIDATE_BOOL' =>
        'phpn_int(258)', 'FILTER_VALIDATE_FLOAT' => 'phpn_int(259)', 'FILTER_VALIDATE_REGEXP' => 'phpn_int(272)',
        'FILTER_VALIDATE_DOMAIN' => 'phpn_int(277)', 'FILTER_VALIDATE_URL' => 'phpn_int(273)', 'FILTER_VALIDATE_EMAIL' =>
        'phpn_int(274)', 'FILTER_VALIDATE_IP' => 'phpn_int(275)', 'FILTER_VALIDATE_MAC' => 'phpn_int(276)', 'FILTER_DEFAULT' =>
        'phpn_int(516)', 'FILTER_UNSAFE_RAW' => 'phpn_int(516)', 'FILTER_SANITIZE_STRING' => 'phpn_int(513)', 'FILTER_SANITIZE_STRIPPED'
        => 'phpn_int(513)', 'FILTER_SANITIZE_ENCODED' => 'phpn_int(514)', 'FILTER_SANITIZE_SPECIAL_CHARS' => 'phpn_int(515)',
        'FILTER_SANITIZE_FULL_SPECIAL_CHARS' => 'phpn_int(522)', 'FILTER_SANITIZE_EMAIL' => 'phpn_int(517)', 'FILTER_SANITIZE_URL' =>
        'phpn_int(518)', 'FILTER_SANITIZE_NUMBER_INT' => 'phpn_int(519)', 'FILTER_SANITIZE_NUMBER_FLOAT' => 'phpn_int(520)',
        'FILTER_SANITIZE_ADD_SLASHES' => 'phpn_int(523)', 'FILTER_CALLBACK' => 'phpn_int(1024)', 'FILTER_FLAG_ALLOW_OCTAL' =>
        'phpn_int(1)', 'FILTER_FLAG_ALLOW_HEX' => 'phpn_int(2)', 'FILTER_FLAG_STRIP_LOW' => 'phpn_int(4)', 'FILTER_FLAG_STRIP_HIGH' =>
        'phpn_int(8)', 'FILTER_FLAG_STRIP_BACKTICK' => 'phpn_int(512)', 'FILTER_FLAG_ENCODE_LOW' => 'phpn_int(16)',
        'FILTER_FLAG_ENCODE_HIGH' => 'phpn_int(32)', 'FILTER_FLAG_ENCODE_AMP' => 'phpn_int(64)', 'FILTER_FLAG_NO_ENCODE_QUOTES' =>
        'phpn_int(128)', 'FILTER_FLAG_EMPTY_STRING_NULL' => 'phpn_int(256)', 'FILTER_FLAG_ALLOW_FRACTION' => 'phpn_int(4096)',
        'FILTER_FLAG_ALLOW_THOUSAND' => 'phpn_int(8192)', 'FILTER_FLAG_ALLOW_SCIENTIFIC' => 'phpn_int(16384)',
        'FILTER_FLAG_PATH_REQUIRED' => 'phpn_int(262144)', 'FILTER_FLAG_QUERY_REQUIRED' => 'phpn_int(524288)', 'FILTER_FLAG_IPV4' =>
        'phpn_int(1048576)', 'FILTER_FLAG_IPV6' => 'phpn_int(2097152)', 'FILTER_FLAG_NO_RES_RANGE' => 'phpn_int(4194304)',
        'FILTER_FLAG_NO_PRIV_RANGE' => 'phpn_int(8388608)', 'FILTER_FLAG_GLOBAL_RANGE' => 'phpn_int(268435456)', 'FILTER_FLAG_HOSTNAME'
        => 'phpn_int(1048576)', 'FILTER_FLAG_EMAIL_UNICODE' => 'phpn_int(1048576)',
        // tokenizer
        'T_LNUMBER' => 'phpn_int(260)', 'T_DNUMBER' => 'phpn_int(261)', 'T_STRING' => 'phpn_int(262)',
        'T_NAME_FULLY_QUALIFIED' => 'phpn_int(263)', 'T_NAME_RELATIVE' => 'phpn_int(264)',
        'T_NAME_QUALIFIED' => 'phpn_int(265)', 'T_VARIABLE' => 'phpn_int(266)', 'T_INLINE_HTML' => 'phpn_int(267)',
        'T_ENCAPSED_AND_WHITESPACE' => 'phpn_int(268)', 'T_CONSTANT_ENCAPSED_STRING' => 'phpn_int(269)',
        'T_STRING_VARNAME' => 'phpn_int(270)', 'T_NUM_STRING' => 'phpn_int(271)', 'T_INCLUDE' => 'phpn_int(272)',
        'T_INCLUDE_ONCE' => 'phpn_int(273)', 'T_EVAL' => 'phpn_int(274)', 'T_REQUIRE' => 'phpn_int(275)',
        'T_REQUIRE_ONCE' => 'phpn_int(276)', 'T_LOGICAL_OR' => 'phpn_int(277)', 'T_LOGICAL_XOR' => 'phpn_int(278)',
        'T_LOGICAL_AND' => 'phpn_int(279)', 'T_PRINT' => 'phpn_int(280)', 'T_YIELD' => 'phpn_int(281)',
        'T_YIELD_FROM' => 'phpn_int(282)', 'T_INSTANCEOF' => 'phpn_int(283)', 'T_NEW' => 'phpn_int(284)',
        'T_CLONE' => 'phpn_int(285)', 'T_EXIT' => 'phpn_int(286)', 'T_IF' => 'phpn_int(287)',
        'T_ELSEIF' => 'phpn_int(288)', 'T_ELSE' => 'phpn_int(289)', 'T_ENDIF' => 'phpn_int(290)',
        'T_ECHO' => 'phpn_int(291)', 'T_DO' => 'phpn_int(292)', 'T_WHILE' => 'phpn_int(293)',
        'T_ENDWHILE' => 'phpn_int(294)', 'T_FOR' => 'phpn_int(295)', 'T_ENDFOR' => 'phpn_int(296)',
        'T_FOREACH' => 'phpn_int(297)', 'T_ENDFOREACH' => 'phpn_int(298)', 'T_DECLARE' => 'phpn_int(299)',
        'T_ENDDECLARE' => 'phpn_int(300)', 'T_AS' => 'phpn_int(301)', 'T_SWITCH' => 'phpn_int(302)',
        'T_ENDSWITCH' => 'phpn_int(303)', 'T_CASE' => 'phpn_int(304)', 'T_DEFAULT' => 'phpn_int(305)',
        'T_MATCH' => 'phpn_int(306)', 'T_BREAK' => 'phpn_int(307)', 'T_CONTINUE' => 'phpn_int(308)',
        'T_GOTO' => 'phpn_int(309)', 'T_FUNCTION' => 'phpn_int(310)', 'T_FN' => 'phpn_int(311)',
        'T_CONST' => 'phpn_int(312)', 'T_RETURN' => 'phpn_int(313)', 'T_TRY' => 'phpn_int(314)',
        'T_CATCH' => 'phpn_int(315)', 'T_FINALLY' => 'phpn_int(316)', 'T_THROW' => 'phpn_int(317)',
        'T_USE' => 'phpn_int(318)', 'T_INSTEADOF' => 'phpn_int(319)', 'T_GLOBAL' => 'phpn_int(320)',
        'T_STATIC' => 'phpn_int(321)', 'T_ABSTRACT' => 'phpn_int(322)', 'T_FINAL' => 'phpn_int(323)',
        'T_PRIVATE' => 'phpn_int(324)', 'T_PROTECTED' => 'phpn_int(325)', 'T_PUBLIC' => 'phpn_int(326)',
        'T_PRIVATE_SET' => 'phpn_int(327)', 'T_PROTECTED_SET' => 'phpn_int(328)', 'T_PUBLIC_SET' => 'phpn_int(329)',
        'T_READONLY' => 'phpn_int(330)', 'T_VAR' => 'phpn_int(331)', 'T_UNSET' => 'phpn_int(332)',
        'T_ISSET' => 'phpn_int(333)', 'T_EMPTY' => 'phpn_int(334)', 'T_HALT_COMPILER' => 'phpn_int(335)',
        'T_CLASS' => 'phpn_int(336)', 'T_TRAIT' => 'phpn_int(337)', 'T_INTERFACE' => 'phpn_int(338)',
        'T_ENUM' => 'phpn_int(339)', 'T_EXTENDS' => 'phpn_int(340)', 'T_IMPLEMENTS' => 'phpn_int(341)',
        'T_NAMESPACE' => 'phpn_int(342)', 'T_LIST' => 'phpn_int(343)', 'T_ARRAY' => 'phpn_int(344)',
        'T_CALLABLE' => 'phpn_int(345)', 'T_LINE' => 'phpn_int(346)', 'T_FILE' => 'phpn_int(347)',
        'T_DIR' => 'phpn_int(348)', 'T_CLASS_C' => 'phpn_int(349)', 'T_TRAIT_C' => 'phpn_int(350)',
        'T_METHOD_C' => 'phpn_int(351)', 'T_FUNC_C' => 'phpn_int(352)', 'T_PROPERTY_C' => 'phpn_int(353)',
        'T_NS_C' => 'phpn_int(354)', 'T_ATTRIBUTE' => 'phpn_int(355)', 'T_PLUS_EQUAL' => 'phpn_int(356)',
        'T_MINUS_EQUAL' => 'phpn_int(357)', 'T_MUL_EQUAL' => 'phpn_int(358)', 'T_DIV_EQUAL' => 'phpn_int(359)',
        'T_CONCAT_EQUAL' => 'phpn_int(360)', 'T_MOD_EQUAL' => 'phpn_int(361)', 'T_AND_EQUAL' => 'phpn_int(362)',
        'T_OR_EQUAL' => 'phpn_int(363)', 'T_XOR_EQUAL' => 'phpn_int(364)', 'T_SL_EQUAL' => 'phpn_int(365)',
        'T_SR_EQUAL' => 'phpn_int(366)', 'T_COALESCE_EQUAL' => 'phpn_int(367)', 'T_BOOLEAN_OR' => 'phpn_int(368)',
        'T_BOOLEAN_AND' => 'phpn_int(369)', 'T_IS_EQUAL' => 'phpn_int(370)', 'T_IS_NOT_EQUAL' => 'phpn_int(371)',
        'T_IS_IDENTICAL' => 'phpn_int(372)', 'T_IS_NOT_IDENTICAL' => 'phpn_int(373)',
        'T_IS_SMALLER_OR_EQUAL' => 'phpn_int(374)', 'T_IS_GREATER_OR_EQUAL' => 'phpn_int(375)',
        'T_SPACESHIP' => 'phpn_int(376)', 'T_SL' => 'phpn_int(377)', 'T_SR' => 'phpn_int(378)',
        'T_INC' => 'phpn_int(379)', 'T_DEC' => 'phpn_int(380)', 'T_INT_CAST' => 'phpn_int(381)',
        'T_DOUBLE_CAST' => 'phpn_int(382)', 'T_STRING_CAST' => 'phpn_int(383)', 'T_ARRAY_CAST' => 'phpn_int(384)',
        'T_OBJECT_CAST' => 'phpn_int(385)', 'T_BOOL_CAST' => 'phpn_int(386)', 'T_UNSET_CAST' => 'phpn_int(387)',
        'T_VOID_CAST' => 'phpn_int(388)', 'T_OBJECT_OPERATOR' => 'phpn_int(389)',
        'T_NULLSAFE_OBJECT_OPERATOR' => 'phpn_int(390)', 'T_DOUBLE_ARROW' => 'phpn_int(391)',
        'T_COMMENT' => 'phpn_int(392)', 'T_DOC_COMMENT' => 'phpn_int(393)', 'T_OPEN_TAG' => 'phpn_int(394)',
        'T_OPEN_TAG_WITH_ECHO' => 'phpn_int(395)', 'T_CLOSE_TAG' => 'phpn_int(396)', 'T_WHITESPACE' => 'phpn_int(397)',
        'T_START_HEREDOC' => 'phpn_int(398)', 'T_END_HEREDOC' => 'phpn_int(399)',
        'T_DOLLAR_OPEN_CURLY_BRACES' => 'phpn_int(400)', 'T_CURLY_OPEN' => 'phpn_int(401)',
        'T_DOUBLE_COLON' => 'phpn_int(402)', 'T_NS_SEPARATOR' => 'phpn_int(403)', 'T_ELLIPSIS' => 'phpn_int(404)',
        'T_COALESCE' => 'phpn_int(405)', 'T_POW' => 'phpn_int(406)', 'T_POW_EQUAL' => 'phpn_int(407)',
        'T_PIPE' => 'phpn_int(408)', 'T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG' => 'phpn_int(409)',
        'T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG' => 'phpn_int(410)', 'T_BAD_CHARACTER' => 'phpn_int(411)',
        'T_PAAMAYIM_NEKUDOTAYIM' => 'phpn_int(402)', 'TOKEN_PARSE' => 'phpn_int(1)',
        // standard
        'EXTR_OVERWRITE' => 'phpn_int(0)', 'EXTR_SKIP' => 'phpn_int(1)', 'EXTR_PREFIX_SAME' => 'phpn_int(2)', 'EXTR_PREFIX_ALL' => 'phpn_int(3)',
        'EXTR_PREFIX_INVALID' => 'phpn_int(4)', 'EXTR_PREFIX_IF_EXISTS' => 'phpn_int(5)', 'EXTR_IF_EXISTS' => 'phpn_int(6)',
        'EXTR_REFS' => 'phpn_int(256)', 'ASSERT_ACTIVE' => 'phpn_int(1)', 'ASSERT_CALLBACK' => 'phpn_int(2)', 'ASSERT_BAIL' => 'phpn_int(3)',
        'ASSERT_WARNING' => 'phpn_int(4)', 'ASSERT_EXCEPTION' => 'phpn_int(5)', 'CONNECTION_ABORTED' => 'phpn_int(1)',
        'CONNECTION_NORMAL' => 'phpn_int(0)', 'CONNECTION_TIMEOUT' => 'phpn_int(2)', 'INI_USER' => 'phpn_int(1)', 'INI_PERDIR' => 'phpn_int(2)',
        'INI_SYSTEM' => 'phpn_int(4)', 'INI_ALL' => 'phpn_int(7)', 'INI_SCANNER_NORMAL' => 'phpn_int(0)', 'INI_SCANNER_RAW' => 'phpn_int(1)',
        'INI_SCANNER_TYPED' => 'phpn_int(2)', 'PHP_QUERY_RFC1738' => 'phpn_int(1)', 'PHP_QUERY_RFC3986' => 'phpn_int(2)',
        'M_SQRTPI' => 'phpn_float(1.772453850905516)', 'M_2_SQRTPI' => 'phpn_float(1.1283791670955126)', 'M_LNPI' => 'phpn_float(1.1447298858494002)',
        'M_SQRT3' => 'phpn_float(1.7320508075688772)', 'PHP_ROUND_HALF_UP' => 'phpn_int(1)', 'PHP_ROUND_HALF_DOWN' => 'phpn_int(2)',
        'PHP_ROUND_HALF_EVEN' => 'phpn_int(3)', 'PHP_ROUND_HALF_ODD' => 'phpn_int(4)', 'CRYPT_SALT_LENGTH' => 'phpn_int(123)',
        'CRYPT_STD_DES' => 'phpn_int(1)', 'CRYPT_EXT_DES' => 'phpn_int(1)', 'CRYPT_MD5' => 'phpn_int(1)', 'CRYPT_BLOWFISH' => 'phpn_int(1)',
        'CRYPT_SHA256' => 'phpn_int(1)', 'CRYPT_SHA512' => 'phpn_int(1)', 'HTML_SPECIALCHARS' => 'phpn_int(0)', 'HTML_ENTITIES' => 'phpn_int(1)',
        'IMAGETYPE_GIF' => 'phpn_int(1)', 'IMAGETYPE_JPEG' => 'phpn_int(2)', 'IMAGETYPE_PNG' => 'phpn_int(3)', 'IMAGETYPE_SWF' => 'phpn_int(4)',
        'IMAGETYPE_PSD' => 'phpn_int(5)', 'IMAGETYPE_BMP' => 'phpn_int(6)', 'IMAGETYPE_TIFF_II' => 'phpn_int(7)',
        'IMAGETYPE_TIFF_MM' => 'phpn_int(8)', 'IMAGETYPE_JPC' => 'phpn_int(9)', 'IMAGETYPE_JP2' => 'phpn_int(10)', 'IMAGETYPE_JPX' => 'phpn_int(11)',
        'IMAGETYPE_JB2' => 'phpn_int(12)', 'IMAGETYPE_SWC' => 'phpn_int(13)', 'IMAGETYPE_IFF' => 'phpn_int(14)', 'IMAGETYPE_WBMP' => 'phpn_int(15)',
        'IMAGETYPE_JPEG2000' => 'phpn_int(9)', 'IMAGETYPE_XBM' => 'phpn_int(16)', 'IMAGETYPE_ICO' => 'phpn_int(17)',
        'IMAGETYPE_WEBP' => 'phpn_int(18)', 'IMAGETYPE_AVIF' => 'phpn_int(19)', 'IMAGETYPE_UNKNOWN' => 'phpn_int(0)',
        'IMAGETYPE_COUNT' => 'phpn_int(20)',
        // ext/gd (lib/gd.php)
        'IMG_GIF' => 'phpn_int(1)', 'IMG_JPG' => 'phpn_int(2)', 'IMG_JPEG' => 'phpn_int(2)', 'IMG_PNG' => 'phpn_int(4)', 'IMG_WBMP' => 'phpn_int(8)',
        'IMG_XPM' => 'phpn_int(16)', 'IMG_WEBP' => 'phpn_int(32)', 'IMG_BMP' => 'phpn_int(64)', 'IMG_TGA' => 'phpn_int(128)', 'IMG_AVIF' => 'phpn_int(256)',
        'IMG_FLIP_HORIZONTAL' => 'phpn_int(1)', 'IMG_FLIP_VERTICAL' => 'phpn_int(2)', 'IMG_FLIP_BOTH' => 'phpn_int(3)',
        'IMG_BILINEAR_FIXED' => 'phpn_int(3)', 'IMG_BICUBIC' => 'phpn_int(4)', 'IMG_BICUBIC_FIXED' => 'phpn_int(5)', 'IMG_NEAREST_NEIGHBOUR' => 'phpn_int(16)',
        'IMG_COLOR_TRANSPARENT' => 'phpn_int(-6)', 'IMG_CROP_DEFAULT' => 'phpn_int(0)', 'PNG_NO_FILTER' => 'phpn_int(0)', 'PNG_ALL_FILTERS' => 'phpn_int(248)',
        'IMG_FILTER_NEGATE' => 'phpn_int(0)', 'IMG_FILTER_GRAYSCALE' => 'phpn_int(1)', 'IMG_FILTER_BRIGHTNESS' => 'phpn_int(2)', 'IMG_FILTER_CONTRAST' => 'phpn_int(3)',
        'IMG_FILTER_COLORIZE' => 'phpn_int(4)', 'IMG_FILTER_EDGEDETECT' => 'phpn_int(5)', 'IMG_FILTER_EMBOSS' => 'phpn_int(6)', 'IMG_FILTER_GAUSSIAN_BLUR' => 'phpn_int(7)',
        'IMG_FILTER_SELECTIVE_BLUR' => 'phpn_int(8)', 'IMG_FILTER_MEAN_REMOVAL' => 'phpn_int(9)', 'IMG_FILTER_SMOOTH' => 'phpn_int(10)', 'IMG_FILTER_PIXELATE' => 'phpn_int(11)',
        'IMG_FILTER_SCATTER' => 'phpn_int(12)', 'INFO_GENERAL' => 'phpn_int(1)', 'INFO_CREDITS' => 'phpn_int(2)', 'INFO_CONFIGURATION' => 'phpn_int(4)',
        'INFO_MODULES' => 'phpn_int(8)', 'INFO_ENVIRONMENT' => 'phpn_int(16)', 'INFO_VARIABLES' => 'phpn_int(32)', 'INFO_LICENSE' => 'phpn_int(64)',
        'INFO_ALL' => 'phpn_int(4294967295)', 'CREDITS_GROUP' => 'phpn_int(1)', 'CREDITS_GENERAL' => 'phpn_int(2)', 'CREDITS_SAPI' => 'phpn_int(4)',
        'CREDITS_MODULES' => 'phpn_int(8)', 'CREDITS_DOCS' => 'phpn_int(16)', 'CREDITS_FULLPAGE' => 'phpn_int(32)', 'CREDITS_QA' => 'phpn_int(64)',
        'CREDITS_ALL' => 'phpn_int(4294967295)', 'LOG_EMERG' => 'phpn_int(0)', 'LOG_ALERT' => 'phpn_int(1)', 'LOG_CRIT' => 'phpn_int(2)',
        'LOG_ERR' => 'phpn_int(3)', 'LOG_WARNING' => 'phpn_int(4)', 'LOG_NOTICE' => 'phpn_int(5)', 'LOG_INFO' => 'phpn_int(6)',
        'LOG_DEBUG' => 'phpn_int(7)', 'LOG_KERN' => 'phpn_int(0)', 'LOG_USER' => 'phpn_int(8)', 'LOG_MAIL' => 'phpn_int(16)',
        'LOG_DAEMON' => 'phpn_int(24)', 'LOG_AUTH' => 'phpn_int(32)', 'LOG_SYSLOG' => 'phpn_int(40)', 'LOG_LPR' => 'phpn_int(48)',
        'LOG_NEWS' => 'phpn_int(56)', 'LOG_UUCP' => 'phpn_int(64)', 'LOG_CRON' => 'phpn_int(72)', 'LOG_AUTHPRIV' => 'phpn_int(80)',
        'LOG_LOCAL0' => 'phpn_int(128)', 'LOG_LOCAL1' => 'phpn_int(136)', 'LOG_LOCAL2' => 'phpn_int(144)', 'LOG_LOCAL3' => 'phpn_int(152)',
        'LOG_LOCAL4' => 'phpn_int(160)', 'LOG_LOCAL5' => 'phpn_int(168)', 'LOG_LOCAL6' => 'phpn_int(176)', 'LOG_LOCAL7' => 'phpn_int(184)',
        'LOG_PID' => 'phpn_int(1)', 'LOG_CONS' => 'phpn_int(2)', 'LOG_ODELAY' => 'phpn_int(4)', 'LOG_NDELAY' => 'phpn_int(8)',
        'LOG_NOWAIT' => 'phpn_int(16)', 'LOG_PERROR' => 'phpn_int(32)', 'PATHINFO_DIRNAME' => 'phpn_int(1)', 'PATHINFO_BASENAME' => 'phpn_int(2)',
        'PATHINFO_EXTENSION' => 'phpn_int(4)', 'PATHINFO_FILENAME' => 'phpn_int(8)', 'PATHINFO_ALL' => 'phpn_int(15)', 'CHAR_MAX' => 'phpn_int(127)',
        'LC_CTYPE' => 'phpn_int(0)', 'LC_NUMERIC' => 'phpn_int(1)', 'LC_TIME' => 'phpn_int(2)', 'LC_COLLATE' => 'phpn_int(3)',
        'LC_MONETARY' => 'phpn_int(4)', 'LC_ALL' => 'phpn_int(6)', 'LC_MESSAGES' => 'phpn_int(5)', 'STREAM_NOTIFY_CONNECT' => 'phpn_int(2)',
        'STREAM_NOTIFY_AUTH_REQUIRED' => 'phpn_int(3)', 'STREAM_NOTIFY_AUTH_RESULT' => 'phpn_int(10)', 'STREAM_NOTIFY_MIME_TYPE_IS' => 'phpn_int(4)',
        'STREAM_NOTIFY_FILE_SIZE_IS' => 'phpn_int(5)', 'STREAM_NOTIFY_REDIRECTED' => 'phpn_int(6)', 'STREAM_NOTIFY_PROGRESS' => 'phpn_int(7)',
        'STREAM_NOTIFY_FAILURE' => 'phpn_int(9)', 'STREAM_NOTIFY_COMPLETED' => 'phpn_int(8)', 'STREAM_NOTIFY_RESOLVE' => 'phpn_int(1)',
        'STREAM_NOTIFY_SEVERITY_INFO' => 'phpn_int(0)', 'STREAM_NOTIFY_SEVERITY_WARN' => 'phpn_int(1)', 'STREAM_NOTIFY_SEVERITY_ERR' => 'phpn_int(2)',
        'STREAM_FILTER_READ' => 'phpn_int(1)', 'STREAM_FILTER_WRITE' => 'phpn_int(2)', 'STREAM_FILTER_ALL' => 'phpn_int(3)',
        'STREAM_CLIENT_PERSISTENT' => 'phpn_int(1)', 'STREAM_CLIENT_ASYNC_CONNECT' => 'phpn_int(2)',
        'STREAM_CRYPTO_METHOD_ANY_CLIENT' => 'phpn_int(127)', 'STREAM_CRYPTO_METHOD_SSLv2_CLIENT' => 'phpn_int(3)',
        'STREAM_CRYPTO_METHOD_SSLv3_CLIENT' => 'phpn_int(5)', 'STREAM_CRYPTO_METHOD_SSLv23_CLIENT' => 'phpn_int(57)',
        'STREAM_CRYPTO_METHOD_TLS_CLIENT' => 'phpn_int(121)', 'STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT' => 'phpn_int(9)',
        'STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT' => 'phpn_int(17)', 'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT' => 'phpn_int(33)',
        'STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT' => 'phpn_int(65)', 'STREAM_CRYPTO_METHOD_ANY_SERVER' => 'phpn_int(126)',
        'STREAM_CRYPTO_METHOD_SSLv2_SERVER' => 'phpn_int(2)', 'STREAM_CRYPTO_METHOD_SSLv3_SERVER' => 'phpn_int(4)',
        'STREAM_CRYPTO_METHOD_SSLv23_SERVER' => 'phpn_int(120)', 'STREAM_CRYPTO_METHOD_TLS_SERVER' => 'phpn_int(120)',
        'STREAM_CRYPTO_METHOD_TLSv1_0_SERVER' => 'phpn_int(8)', 'STREAM_CRYPTO_METHOD_TLSv1_1_SERVER' => 'phpn_int(16)',
        'STREAM_CRYPTO_METHOD_TLSv1_2_SERVER' => 'phpn_int(32)', 'STREAM_CRYPTO_METHOD_TLSv1_3_SERVER' => 'phpn_int(64)',
        'STREAM_CRYPTO_PROTO_SSLv3' => 'phpn_int(4)', 'STREAM_CRYPTO_PROTO_TLSv1_0' => 'phpn_int(8)', 'STREAM_CRYPTO_PROTO_TLSv1_1' => 'phpn_int(16)',
        'STREAM_CRYPTO_PROTO_TLSv1_2' => 'phpn_int(32)', 'STREAM_CRYPTO_PROTO_TLSv1_3' => 'phpn_int(64)', 'STREAM_PF_INET' => 'phpn_int(2)',
        'STREAM_PF_INET6' => 'phpn_int(10)', 'STREAM_PF_UNIX' => 'phpn_int(1)', 'STREAM_IPPROTO_IP' => 'phpn_int(0)',
        'STREAM_IPPROTO_TCP' => 'phpn_int(6)', 'STREAM_IPPROTO_UDP' => 'phpn_int(17)', 'STREAM_IPPROTO_ICMP' => 'phpn_int(1)',
        'STREAM_IPPROTO_RAW' => 'phpn_int(255)', 'STREAM_SOCK_STREAM' => 'phpn_int(1)', 'STREAM_SOCK_DGRAM' => 'phpn_int(2)',
        'STREAM_SOCK_RAW' => 'phpn_int(3)', 'STREAM_SOCK_SEQPACKET' => 'phpn_int(5)', 'STREAM_SOCK_RDM' => 'phpn_int(4)',
        'STREAM_PEEK' => 'phpn_int(2)', 'STREAM_OOB' => 'phpn_int(1)', 'FILE_USE_INCLUDE_PATH' => 'phpn_int(1)',
        'FILE_NO_DEFAULT_CONTEXT' => 'phpn_int(16)', 'FILE_TEXT' => 'phpn_int(0)', 'FILE_BINARY' => 'phpn_int(0)', 'FNM_NOESCAPE' => 'phpn_int(2)',
        'FNM_PATHNAME' => 'phpn_int(1)', 'FNM_PERIOD' => 'phpn_int(4)', 'FNM_CASEFOLD' => 'phpn_int(16)', 'PSFS_PASS_ON' => 'phpn_int(2)',
        'PSFS_FEED_ME' => 'phpn_int(1)', 'PSFS_ERR_FATAL' => 'phpn_int(0)', 'PSFS_FLAG_NORMAL' => 'phpn_int(0)',
        'PSFS_FLAG_FLUSH_INC' => 'phpn_int(1)', 'PSFS_FLAG_FLUSH_CLOSE' => 'phpn_int(2)', 'PASSWORD_ARGON2_DEFAULT_MEMORY_COST' => 'phpn_int(65536)',
        'PASSWORD_ARGON2_DEFAULT_TIME_COST' => 'phpn_int(4)', 'PASSWORD_ARGON2_DEFAULT_THREADS' => 'phpn_int(1)',
        'PASSWORD_ARGON2_PROVIDER' => ['str', 'standard'], 'PATH_SEPARATOR' => ['str', ':'], 'SCANDIR_SORT_ASCENDING' => 'phpn_int(0)',
        'SCANDIR_SORT_NONE' => 'phpn_int(2)', 'GLOB_BRACE' => 'phpn_int(1024)', 'GLOB_MARK' => 'phpn_int(2)', 'GLOB_NOSORT' => 'phpn_int(4)',
        'GLOB_NOCHECK' => 'phpn_int(16)', 'GLOB_NOESCAPE' => 'phpn_int(64)', 'GLOB_ERR' => 'phpn_int(1)', 'GLOB_ONLYDIR' => 'phpn_int(8192)',
        'GLOB_AVAILABLE_FLAGS' => 'phpn_int(9303)', 'STREAM_USE_PATH' => 'phpn_int(1)', 'STREAM_IGNORE_URL' => 'phpn_int(2)',
        'STREAM_REPORT_ERRORS' => 'phpn_int(8)', 'STREAM_MUST_SEEK' => 'phpn_int(16)', 'STREAM_URL_STAT_LINK' => 'phpn_int(1)',
        'STREAM_URL_STAT_QUIET' => 'phpn_int(2)', 'STREAM_MKDIR_RECURSIVE' => 'phpn_int(1)', 'STREAM_IS_URL' => 'phpn_int(1)',
        'STREAM_OPTION_BLOCKING' => 'phpn_int(1)', 'STREAM_OPTION_READ_TIMEOUT' => 'phpn_int(4)', 'STREAM_OPTION_READ_BUFFER' => 'phpn_int(2)',
        'STREAM_OPTION_WRITE_BUFFER' => 'phpn_int(3)', 'STREAM_BUFFER_NONE' => 'phpn_int(0)', 'STREAM_BUFFER_LINE' => 'phpn_int(1)',
        'STREAM_BUFFER_FULL' => 'phpn_int(2)', 'STREAM_CAST_AS_STREAM' => 'phpn_int(0)', 'STREAM_CAST_FOR_SELECT' => 'phpn_int(3)',
        'STREAM_META_TOUCH' => 'phpn_int(1)', 'STREAM_META_OWNER' => 'phpn_int(3)', 'STREAM_META_OWNER_NAME' => 'phpn_int(2)',
        'STREAM_META_GROUP' => 'phpn_int(5)', 'STREAM_META_GROUP_NAME' => 'phpn_int(4)', 'STREAM_META_ACCESS' => 'phpn_int(6)',
        // mbstring
        'MB_CASE_FOLD' => 'phpn_int(3)', 'MB_CASE_UPPER_SIMPLE' => 'phpn_int(4)', 'MB_CASE_LOWER_SIMPLE' => 'phpn_int(5)',
        'MB_CASE_TITLE_SIMPLE' => 'phpn_int(6)', 'MB_CASE_FOLD_SIMPLE' => 'phpn_int(7)',
        // random
        'MT_RAND_MT19937' => 'phpn_int(0)', 'MT_RAND_PHP' => 'phpn_int(1)',
        // hash
        'HASH_HMAC' => 'phpn_int(1)',
        // pcntl
        'WCONTINUED' => 'phpn_int(8)', 'SIG_IGN' => 'phpn_int(1)', 'SIG_DFL' => 'phpn_int(0)', 'SIG_ERR' => 'phpn_int(-1)',
        'SIGQUIT' => 'phpn_int(3)', 'SIGILL' => 'phpn_int(4)', 'SIGTRAP' => 'phpn_int(5)', 'SIGABRT' => 'phpn_int(6)', 'SIGIOT' => 'phpn_int(6)',
        'SIGBUS' => 'phpn_int(7)', 'SIGFPE' => 'phpn_int(8)', 'SIGSEGV' => 'phpn_int(11)', 'SIGPIPE' => 'phpn_int(13)', 'SIGALRM' => 'phpn_int(14)',
        'SIGSTKFLT' => 'phpn_int(16)', 'SIGCLD' => 'phpn_int(17)', 'SIGCHLD' => 'phpn_int(17)', 'SIGCONT' => 'phpn_int(18)',
        'SIGSTOP' => 'phpn_int(19)', 'SIGTSTP' => 'phpn_int(20)', 'SIGTTIN' => 'phpn_int(21)', 'SIGTTOU' => 'phpn_int(22)',
        'SIGURG' => 'phpn_int(23)', 'SIGXCPU' => 'phpn_int(24)', 'SIGXFSZ' => 'phpn_int(25)', 'SIGVTALRM' => 'phpn_int(26)',
        'SIGPROF' => 'phpn_int(27)', 'SIGWINCH' => 'phpn_int(28)', 'SIGPOLL' => 'phpn_int(29)', 'SIGIO' => 'phpn_int(29)', 'SIGPWR' => 'phpn_int(30)',
        'SIGSYS' => 'phpn_int(31)', 'SIGBABY' => 'phpn_int(31)', 'SIGRTMIN' => 'phpn_int(34)', 'SIGRTMAX' => 'phpn_int(64)',
        'PRIO_PGRP' => 'phpn_int(1)', 'PRIO_USER' => 'phpn_int(2)', 'PRIO_PROCESS' => 'phpn_int(0)', 'SIG_BLOCK' => 'phpn_int(0)',
        'SIG_UNBLOCK' => 'phpn_int(1)', 'SIG_SETMASK' => 'phpn_int(2)', 'SI_USER' => 'phpn_int(0)', 'SI_KERNEL' => 'phpn_int(128)',
        'SI_QUEUE' => 'phpn_int(-1)', 'SI_TIMER' => 'phpn_int(-2)', 'SI_MESGQ' => 'phpn_int(-3)', 'SI_ASYNCIO' => 'phpn_int(-4)',
        'SI_SIGIO' => 'phpn_int(-5)', 'SI_TKILL' => 'phpn_int(-6)', 'CLD_EXITED' => 'phpn_int(1)', 'CLD_KILLED' => 'phpn_int(2)',
        'CLD_DUMPED' => 'phpn_int(3)', 'CLD_TRAPPED' => 'phpn_int(4)', 'CLD_STOPPED' => 'phpn_int(5)', 'CLD_CONTINUED' => 'phpn_int(6)',
        'TRAP_BRKPT' => 'phpn_int(1)', 'TRAP_TRACE' => 'phpn_int(2)', 'POLL_IN' => 'phpn_int(1)', 'POLL_OUT' => 'phpn_int(2)',
        'POLL_MSG' => 'phpn_int(3)', 'POLL_ERR' => 'phpn_int(4)', 'POLL_PRI' => 'phpn_int(5)', 'POLL_HUP' => 'phpn_int(6)',
        'ILL_ILLOPC' => 'phpn_int(1)', 'ILL_ILLOPN' => 'phpn_int(2)', 'ILL_ILLADR' => 'phpn_int(3)', 'ILL_ILLTRP' => 'phpn_int(4)',
        'ILL_PRVOPC' => 'phpn_int(5)', 'ILL_PRVREG' => 'phpn_int(6)', 'ILL_COPROC' => 'phpn_int(7)', 'ILL_BADSTK' => 'phpn_int(8)',
        'FPE_INTDIV' => 'phpn_int(1)', 'FPE_INTOVF' => 'phpn_int(2)', 'FPE_FLTDIV' => 'phpn_int(3)', 'FPE_FLTOVF' => 'phpn_int(4)',
        'FPE_FLTUND' => 'phpn_int(5)', 'FPE_FLTRES' => 'phpn_int(6)', 'FPE_FLTINV' => 'phpn_int(7)', 'FPE_FLTSUB' => 'phpn_int(8)',
        'SEGV_MAPERR' => 'phpn_int(1)', 'SEGV_ACCERR' => 'phpn_int(2)', 'BUS_ADRALN' => 'phpn_int(1)', 'BUS_ADRERR' => 'phpn_int(2)',
        'BUS_OBJERR' => 'phpn_int(3)', 'PCNTL_EINTR' => 'phpn_int(4)', 'PCNTL_ECHILD' => 'phpn_int(10)', 'PCNTL_EINVAL' => 'phpn_int(22)',
        'PCNTL_EAGAIN' => 'phpn_int(11)', 'PCNTL_ESRCH' => 'phpn_int(3)', 'PCNTL_EACCES' => 'phpn_int(13)', 'PCNTL_EPERM' => 'phpn_int(1)',
        'PCNTL_ENOMEM' => 'phpn_int(12)', 'PCNTL_E2BIG' => 'phpn_int(7)', 'PCNTL_EFAULT' => 'phpn_int(14)', 'PCNTL_EIO' => 'phpn_int(5)',
        'PCNTL_EISDIR' => 'phpn_int(21)', 'PCNTL_ELIBBAD' => 'phpn_int(80)', 'PCNTL_ELOOP' => 'phpn_int(40)', 'PCNTL_EMFILE' => 'phpn_int(24)',
        'PCNTL_ENAMETOOLONG' => 'phpn_int(36)', 'PCNTL_ENFILE' => 'phpn_int(23)', 'PCNTL_ENOENT' => 'phpn_int(2)', 'PCNTL_ENOEXEC' => 'phpn_int(8)',
        'PCNTL_ENOTDIR' => 'phpn_int(20)', 'PCNTL_ETXTBSY' => 'phpn_int(26)', 'PCNTL_ENOSPC' => 'phpn_int(28)', 'PCNTL_EUSERS' => 'phpn_int(87)',
        // posix
        'POSIX_F_OK' => 'phpn_int(0)', 'POSIX_X_OK' => 'phpn_int(1)', 'POSIX_W_OK' => 'phpn_int(2)', 'POSIX_R_OK' => 'phpn_int(4)',
        'POSIX_S_IFREG' => 'phpn_int(32768)', 'POSIX_S_IFCHR' => 'phpn_int(8192)', 'POSIX_S_IFBLK' => 'phpn_int(24576)',
        'POSIX_S_IFIFO' => 'phpn_int(4096)', 'POSIX_S_IFSOCK' => 'phpn_int(49152)', 'POSIX_RLIMIT_AS' => 'phpn_int(9)',
        'POSIX_RLIMIT_CORE' => 'phpn_int(4)', 'POSIX_RLIMIT_CPU' => 'phpn_int(0)', 'POSIX_RLIMIT_DATA' => 'phpn_int(2)',
        'POSIX_RLIMIT_FSIZE' => 'phpn_int(1)', 'POSIX_RLIMIT_LOCKS' => 'phpn_int(10)', 'POSIX_RLIMIT_MEMLOCK' => 'phpn_int(8)',
        'POSIX_RLIMIT_MSGQUEUE' => 'phpn_int(12)', 'POSIX_RLIMIT_NICE' => 'phpn_int(13)', 'POSIX_RLIMIT_NOFILE' => 'phpn_int(7)',
        'POSIX_RLIMIT_NPROC' => 'phpn_int(6)', 'POSIX_RLIMIT_RSS' => 'phpn_int(5)', 'POSIX_RLIMIT_RTPRIO' => 'phpn_int(14)',
        'POSIX_RLIMIT_RTTIME' => 'phpn_int(15)', 'POSIX_RLIMIT_SIGPENDING' => 'phpn_int(11)', 'POSIX_RLIMIT_STACK' => 'phpn_int(3)',
        'POSIX_RLIMIT_INFINITY' => 'phpn_int(-1)', 'POSIX_SC_ARG_MAX' => 'phpn_int(0)', 'POSIX_SC_PAGESIZE' => 'phpn_int(30)',
        'POSIX_SC_NPROCESSORS_CONF' => 'phpn_int(83)', 'POSIX_SC_NPROCESSORS_ONLN' => 'phpn_int(84)', 'POSIX_PC_LINK_MAX' => 'phpn_int(0)',
        'POSIX_PC_MAX_CANON' => 'phpn_int(1)', 'POSIX_PC_MAX_INPUT' => 'phpn_int(2)', 'POSIX_PC_NAME_MAX' => 'phpn_int(3)',
        'POSIX_PC_PATH_MAX' => 'phpn_int(4)', 'POSIX_PC_PIPE_BUF' => 'phpn_int(5)', 'POSIX_PC_CHOWN_RESTRICTED' => 'phpn_int(6)',
        'POSIX_PC_NO_TRUNC' => 'phpn_int(7)', 'POSIX_PC_ALLOC_SIZE_MIN' => 'phpn_int(18)', 'POSIX_PC_SYMLINK_MAX' => 'phpn_int(19)',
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
        'fileinfo' => 'finfo_open', 'gd' => 'imagecreatetruecolor', 'exif' => 'exif_read_data', 'session' => 'session_start',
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
