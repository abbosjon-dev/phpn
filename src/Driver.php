<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Ast as A;
use Phpn\Compiler\CodeGen;

/**
 * Compilation pipeline: source -> tokens -> AST -> C -> native binary.
 * Targets: native (current machine), android-arm64 / android-x86_64 (NDK: static binary, .so or .apk).
 */
final class Driver
{
    /** the phpn release (bin/phpn --version, the LSP serverInfo, the toolchain archive name) */
    public const VERSION = '0.1.0';

    public string $cc;
    public string $optLevel = '-O2';
    /** optimization level for the generated program C only (runtime objects keep optLevel and stay cached); phpn dev uses -O0 */
    public ?string $appOptLevel = null;
    /**
     * Starting values of ini settings (`phpn build -d name=value`), as php.ini sets them: zend.assertions (1 compiles
     * assert() in), zend.exception_ignore_args, zend.exception_string_param_max_len, precision, serialize_precision
     */
    public array $ini = [];
    /** phpn test: always link lib/Test.php (and the server test helpers when the program uses the server) */
    public bool $testMode = false;
    public array $extraCflags = [];
    /** phpn debug: the program's C gets `#line` directives and -g, and is kept next to the binary (<output>.c) */
    public bool $debug = false;
    public bool $verbose = false;
    public bool $useUi = false;
    /** web: PNG for the installable app's icons (default: phpn.json "icon", then icon.png in the project, then a generated one) */
    public ?string $webIcon = null;
    /** web (.html output): the shell page prepared for this build (title, theme color, PWA tags) */
    private ?string $webShell = null;
    /**
     * web, set per link by build(): how blocking calls (UI loop, http(), generators) suspend the wasm stack —
     * 'none' (the program cannot block: linked without ASYNCIFY, 1.1-1.3x faster), or for a program that can, two
     * links: 'jspi' (JavaScript Promise Integration: Chrome/Edge 137+, node 24+) and 'asyncify' (every other
     * engine), and a loader that starts the JSPI build where WebAssembly.Suspending exists (see webAsyncMode()).
     * Without ASYNCIFY the GC finds pointers held in wasm locals through Binaryen's --spill-pointers (webSpill()).
     */
    public ?string $webAsync = null;
    /** web: --jspi (or PHPN_WEB_ASYNC=jspi): the JSPI build only (a page still gets the ASYNCIFY fallback) */
    public bool $webJspi = false;
    /** the program draws {webview} (Windows: WebView2Loader.dll goes next to the .exe) */
    private bool $usesWebView = false;
    /** @var array<string, true> enabled modules */
    public array $modules = [];

    /**
     * Optional modules: added only if the program uses them.
     * detect — regex searched for in the source; lib — part written in PHP; c — runtime C files; libs — linker flags.
     */
    /**
     * Modules that give the program global helper functions (db(), abort(), collect(), config(), t(), http() ...):
     * detected in the program's own code only. A package that calls a function of the same name (Laravel's abort(),
     * collect(), config()) declares it itself, and phpn's would replace it (function_exists() checks are folded).
     */
    /** modules providing standard PHP classes and functions, whose names PHP matches case-insensitively (new Datetime, Count_Chars()) */
    private const PHP_NAME_MODULES = ['url', 'stream_wrapper', 'mbstring', 'compat', 'std_extra', 'tokenizer', 'datetime', 'std_new', 'random', 'bcmath', 'uri', 'duration', 'iopoll',
        'spl', 'spl_ds', 'spl_file', 'stream_filter', 'proc', 'weak', 'fiber', 'reflection', 'serialize', 'password', 'sodium', 'imageinfo',
        'attributes', 'ini'];

    private const APP_HELPER_MODULES = ['kit', 'web', 'config', 'i18n', 'bearer', 'fetch', 'notify', 'push_client', 'test'];

    private const MODULES = [
        // C files and libraries depend on the backend — uiParts()
        'ui' => ['title' => 'Phpn\\Ui GUI', 'detect' => '/Phpn\\\\Ui\\b/', 'lib' => ['lib/Ui.php'], 'requires' => ['loop']],
        // PhpnLoop: background tasks (WebSocket, async http()) run by the UI loop or PhpnLoop::run()/wait()
        'loop' => ['title' => 'background task loop', 'detect' => '/\\bPhpnLoop\\b/', 'lib' => ['lib/loop.php']],
        'net' => ['title' => 'sockets', 'detect' => '/\\b(stream_socket_\\w+|fsockopen|stream_select)\\s*\\(|Phpn\\\\Http\\b/', 'lib' => ['lib/net.php']],
        'url' => ['title' => 'URL functions', 'detect' => '/\\b(parse_str|parse_url|rawurl(en|de)code)\\s*\\(|PHP_URL_/', 'lib' => ['lib/url.php']],
        'http' => ['title' => 'HTTP server', 'detect' => '/Phpn\\\\Http\\b/', 'lib' => ['lib/Http.php'], 'requires' => ['net', 'url', 'kit']],
        'curl' => ['title' => 'curl (libcurl)', 'detect' => '/\\bcurl_\\w+\\s*\\(/', 'lib' => ['lib/curl.php'], 'c' => ['mod_curl.c'],
            'libs' => ['-lcurl'], 'native_only' => true],
        'pdo' => ['title' => 'PDO', 'detect' => '/\\bPDO(Statement|Exception)?\\b/', 'lib' => ['lib/pdo.php']],
        // PDO drivers: by DSN prefix; if PDO is used but no driver is found — sqlite
        'pdo_sqlite' => ['title' => 'PDO SQLite', 'detect' => '/[\'"]sqlite:/', 'lib' => ['lib/pdo_sqlite.php'], 'c' => ['mod_sqlite.c'], 'libs' => ['-lsqlite3'],
            'requires' => ['pdo'], 'native_only' => true,
            // Android: static library built with the NDK (tools/build-sqlite-android.sh)
            'android' => ['dir' => 'sqlite', 'a' => 'libsqlite3.a', 'script' => 'tools/build-sqlite-android.sh <sqlite-amalgamation>']],
        'pdo_pgsql' => ['title' => 'PDO PostgreSQL', 'detect' => '/[\'"]pgsql:/', 'lib' => ['lib/pdo_pgsql.php'], 'c' => ['mod_pgsql.c'],
            'libs' => ['-lpq'], 'cflags' => ['-I/usr/include/postgresql'], 'requires' => ['pdo'], 'native_only' => true],
        'pdo_mysql' => ['title' => 'PDO MySQL', 'detect' => '/[\'"]mysql:/', 'lib' => ['lib/pdo_mysql.php'], 'c' => ['mod_mysql.c'],
            'libs' => ['-lmariadb'], 'cflags' => ['-I/usr/include/mariadb'], 'requires' => ['pdo'], 'native_only' => true],
        // projects (main.php/server.php + views/*.tpl): common helpers, declarative UI, server + database
        'kit' => ['title' => 'phpn kit', 'detect' => '/\\b(filter|remove_where|group_by)\\s*\\(/', 'lib' => ['lib/kit.php'], 'requires' => ['loop']],
        'view' => ['title' => 'declarative UI (.tpl)', 'detect' => '/Phpn\\\\(View|App|Store)\\b|\\bextends\\s+Store\\b/', 'lib' => ['lib/View.php', 'lib/Style.php', 'lib/StyleRules.php', 'lib/App.php', 'lib/kit_view.php'],
            'requires' => ['ui', 'kit', 'url', 'i18n']],
        'web' => ['title' => 'db() and server helpers', 'detect' => '/Phpn\\\\(Web|Server|Model|Migration|FormRequest|Schema|Blueprint|Factory|Seeder|Auth|Mail|Route|Collection|JsonResource|ResourceCollection)\\b|\\b(db|abort)\\s*\\(/', 'lib' => ['lib/Web.php', 'lib/Model.php', 'lib/Collection.php', 'lib/Resource.php', 'lib/Schema.php', 'lib/Factory.php', 'lib/Server.php', 'lib/Auth.php', 'lib/kit_web.php', 'lib/Mail.php', 'lib/AuthExtra.php', 'lib/kit_auth.php'],
            'requires' => ['http', 'kit', 'pdo', 'pdo_sqlite', 'password', 'crypt']],
        // exec() / system() / passthru() with their by-reference parameters (the runtime part: __exec in runtime/stdlib.c)
        // bearer(): the Bearer token of the current request (lib/kit_bearer.php); skipped when the program has its own bearer()
        'bearer' => ['title' => 'bearer() helper', 'detect' => '/(?<![\\w$>:])(?<!function )bearer\\s*\\(/', 'lib' => ['lib/kit_bearer.php'], 'requires' => ['http', 'web']],
        'shell' => ['title' => 'shell commands', 'detect' => '/(?<![\\w$>:\\\\])(?<!function )(exec|system|passthru)\\s*\\(/', 'lib' => ['lib/shell.php']],
        // proc_open(), proc_close(), proc_get_status(), proc_terminate(), proc_nice(): lib/proc.php over runtime/mod_proc.c
        'stream_wrapper' => ['title' => 'user stream wrappers', 'detect' => '/\\b(stream_wrapper_register|stream_register_wrapper|stream_wrapper_unregister|stream_wrapper_restore|stream_get_wrappers)\\b/', 'lib' => ['lib/stream_wrapper.php']],
        'mbstring' => ['title' => 'mbstring regex, MIME and kana functions', 'detect' => '/\\b(mb_(e?regi?(_replace(_callback)?)?|ereg_match|ereg_search\\w*|regex_encoding|regex_set_options|split|convert_variables|encode_mimeheader|decode_mimeheader|convert_kana|language|http_input|http_output|parse_str|get_info|send_mail|output_handler))\\b/', 'lib' => ['lib/mbstring.php'], 'requires' => ['url']],
        // the large tables of the rarer mbstring encodings, each linked when the source names one of its encodings (or
        // lists the encodings): the mobile emoji (runtime/mod_mbext.c), CNS 11643 (EUC-TW, runtime/mod_mbcns.c),
        // JIS X 0213 (runtime/mod_mbjis2004.c) and GB18030 (runtime/mod_mbgb18030.c)
        'mbstring_ext' => ['title' => 'mbstring tables of the mobile encodings', 'detect' => '/\\bmb_list_encodings\\b|\\bmb_encoding_aliases\\b|(?<![\\w-])(SJIS-mac|MacJapanese|x-Mac-Japanese|SJIS-Mobile|SJIS-DOCOMO|SJIS-KDDI|SJIS-SOFTBANK|shift_jis-(imode|kddi|softbank)|x-sjis-emoji|UTF-?8-Mobile|UTF-?8-(DOCOMO|KDDI|SOFTBANK)|ISO-2022-JP-(MOBILE#)?KDDI)/i',
            'c' => ['mod_mbext.c']],
        'mbstring_cns' => ['title' => 'mbstring tables of EUC-TW', 'detect' => '/\\bmb_list_encodings\\b|\\bmb_encoding_aliases\\b|(?<![\\w-])(EUC[-_]?TW|x-euc-tw)/i',
            'c' => ['mod_mbcns.c']],
        'mbstring_jis2004' => ['title' => 'mbstring tables of JIS X 0213', 'detect' => '/\\bmb_list_encodings\\b|\\bmb_encoding_aliases\\b|(?<![\\w-])(EUC[-_]?JP[-_]2004|SJIS[-_]?2004|Shift_JIS-2004|ISO-2022-JP-2004)/i',
            'c' => ['mod_mbjis2004.c']],
        'mbstring_gb18030' => ['title' => 'mbstring tables of GB18030', 'detect' => '/\\bmb_list_encodings\\b|\\bmb_encoding_aliases\\b|(?<![\\w-])(GB18030|gb-18030)/i',
            'c' => ['mod_mbgb18030.c']],
        'proc' => ['title' => 'processes (proc_open)', 'detect' => '/\\bproc_(open|close|get_status|terminate|nice)\\b/', 'lib' => ['lib/proc.php'], 'c' => ['mod_proc.c']],
        // password_hash() / password_verify() (bcrypt; crypt() and hash_equals() are in the runtime)
        'password' => ['title' => 'password hashing', 'detect' => '/\\bpassword_(hash|verify|needs_rehash|get_info|algos)\\s*\\(/', 'lib' => ['lib/password.php']],
        // symmetric cryptography in portable C (runtime/mod_crypto.c: ChaCha20, XSalsa20, Poly1305, AES) for every target:
        // ext/sodium's secret-key functions (lib/sodium.php), openssl_encrypt() / openssl_decrypt() for AES (lib/openssl.php)
        // and Phpn\Crypt\Encrypter (lib/Crypt.php: APP_KEY, versioned payloads, key rotation, signed values) — docs/server/security.md
        'crypto' => ['title' => 'symmetric cryptography (C)', 'detect' => '/(?!)/', 'c' => ['mod_crypto.c']],
        'sodium' => ['title' => 'sodium (secret-key functions)', 'detect' => '/\\bsodium_\\w+\\s*\\(|\\bSodiumException\\b/', 'lib' => ['lib/sodium.php'], 'requires' => ['crypto']],
        'openssl' => ['title' => 'openssl_encrypt() / openssl_decrypt() (AES)', 'detect' => '/\\bopenssl_(encrypt|decrypt|cipher_iv_length|cipher_key_length|random_pseudo_bytes|get_cipher_methods|error_string|digest)\\s*\\(/',
            'lib' => ['lib/openssl.php'], 'requires' => ['crypto']],
        'crypt' => ['title' => 'encryption with the application key (Phpn\\Crypt)', 'detect' => '/Phpn\\\\(Crypt|Encrypter|AppKey)\\b|Phpn\\\\Crypt\\\\/', 'lib' => ['lib/Crypt.php'], 'requires' => ['sodium', 'url']],
        // https:// on Android/Windows (and on native with PHPN_TLS=mbedtls): tools/build-mbedtls.sh
        'tls' => ['title' => 'TLS (mbedTLS)', 'detect' => '/(?!)/', 'c' => ['mod_tls.c'], 'native_only' => true, 'requires' => ['fetch_thread'],
            'android' => ['dir' => 'mbedtls', 'a' => 'libmbedtls_all.a', 'script' => 'tools/build-mbedtls.sh <mbedtls-source>']],
        // web target: http() and ws() through the browser's fetch() and WebSocket (enabled with 'fetch')
        'fetch_web' => ['title' => 'browser fetch()/WebSocket', 'detect' => '/(?!)/', 'c' => ['mod_web_net.c']],
        // async http() on the socket/mbedTLS transports (Android, Windows, iOS): one worker thread per request
        'fetch_thread' => ['title' => 'async http() worker threads', 'detect' => '/(?!)/', 'c' => ['mod_fetch_thread.c']],
        'fetch' => ['title' => 'HTTP client (http())', 'detect' => '/(?<![\\w$>:])(http|ws)\\s*\\(\\s*[\'"$]|Phpn\\\\Net\\b/', 'lib' => ['lib/Fetch.php', 'lib/Ws.php', 'lib/kit_fetch.php'],
            'requires' => ['net', 'url', 'kit']],
        // the app side of broadcasting: EchoClient::private('orders.1')->listen('OrderShipped', fn ($e) => ...) (lib/EchoClient.php)
        'echo' => ['title' => 'broadcasting client (EchoClient)', 'detect' => '/Phpn\\\\Echo(Client|Connection|Channel)\\b/', 'lib' => ['lib/EchoClient.php'], 'requires' => ['fetch']],
        // OAuth 2 login (lib/OAuth.php): OAuth::redirect('github'), OAuth::callback('github')
        'oauth' => ['title' => 'OAuth 2 login', 'detect' => '/Phpn\\\\OAuth\\b/', 'lib' => ['lib/OAuth.php'], 'requires' => ['web', 'fetch']],
        // self-update from a signed JSON feed (lib/Update.php, runtime/sys.c; feed: phpn release:feed) — docs/deploy/updates.md
        'update' => ['title' => 'self-update', 'detect' => '/Phpn\\\\Update\\b/', 'lib' => ['lib/Update.php'], 'requires' => ['fetch']],
        // offline-first model sync (lib/Sync.php): Sync::serve() on the server, Sync::client() / Phpn\Sync\Client on devices
        'sync' => ['title' => 'model sync', 'detect' => '/Phpn\\\\Sync\\b/', 'lib' => ['lib/Sync.php'], 'requires' => ['web', 'fetch']],
        // env() and config(): .env loading and config/*.php (lib/Config.php); skipped when the program has its own functions
        'config' => ['title' => 'configuration (env(), config())', 'detect' => '/Phpn\\\\(Config|Env)\\b|(?<![\\w$>:\\\\])(?<!function )(config|env)\\s*\\(/',
            'lib' => ['lib/Config.php', 'lib/kit_config.php']],
        'i18n' => ['title' => "internationalization (t(), lang/*.json)", 'detect' => '/(?<![\\w$>:\\\\])t\\(\\s*[\'"]|Phpn\\\\I18n\\b|__tpl_m_(t|date|number)\\s*\\(/',
            'lib' => ['lib/i18n.php']],
        // phpn test: expect(), test() (lib/Test.php); with a server — in-process get()/post() ... (Site::$testing = true)
        'test' => ['title' => 'tests (expect())', 'detect' => '/(?<![\\w$>:\\\\])(expect|beforeEach)\\s*\\(|Phpn\\\\Test\\b/', 'lib' => ['lib/Test.php', 'lib/kit_test.php']],
        'test_web' => ['title' => 'server tests', 'detect' => '/(?!)/', 'lib' => ['lib/kit_test_web.php'], 'requires' => ['test', 'web']],
        // background jobs (Phpn\Queue, Phpn\Job) and the scheduler (Phpn\Schedule, Phpn\Cron): lib/Queue.php
        'queue' => ['title' => 'queue and scheduler', 'detect' => '/Phpn\\\\(Queue|Job|Schedule|Cron|Clock)\\b/', 'lib' => ['lib/Queue.php', 'lib/kit_queue.php'],
            'requires' => ['web']],
        // RS256/ES256 signatures (Phpn\Jwt): mbedTLS (prebuilt, like tls) or, natively without it, OpenSSL's libcrypto
        'sign' => ['title' => 'JWT signing (RSA/ECDSA)', 'detect' => '/Phpn\\\\Jwt\\b/', 'lib' => ['lib/Jwt.php'], 'c' => ['mod_sign.c'],
            'libs' => ['-lcrypto'], 'cflags' => ['-DPHPN_SIGN_OPENSSL'],
            'android' => ['dir' => 'mbedtls', 'a' => 'libmbedtls_all.a', 'script' => 'tools/build-mbedtls.sh <mbedtls-source>']],
        // server-side push notifications (FCM HTTP v1, APNs): lib/Push.php
        'push' => ['title' => 'push notifications (server)', 'detect' => '/Phpn\\\\Push\\b/', 'lib' => ['lib/Push.php'], 'requires' => ['web', 'fetch', 'sign', 'queue']],
        // notify(title, body): a local notification (Android, iOS, web, desktop) — runtime/mod_notify.c + the UI backends
        'notify' => ['title' => 'local notifications', 'detect' => '/(?<![\\w$>:\\\\])(?<!function )notify\\s*\\(/', 'c' => ['mod_notify.c']],
        // receiving remote pushes in an app: push_subscribe(), on_push() — runtime/mod_push.c (web Push API, Android
        // UnifiedPush receiver runtime/android/push/, iOS APNs in runtime/ios/main.m) + lib/kit_push.php
        'push_client' => ['title' => 'push notifications (app)', 'detect' => '/(?<![\\w$>:\\\\])(?<!function )(push_subscribe|push_token|push_platform|on_push)\\s*\\(/',
            'c' => ['mod_push.c'], 'lib' => ['lib/kit_push.php'], 'requires' => ['loop']],
        // {webview} / {video} / {map} (lib/View.php): no extra C or PHP (ui_pview.c, ui_tiles.c are part of every UI
        // backend); on Android the helper runtime/android/pview/PlatformViews.java goes into classes.dex (the map's tiles
        // come through its HttpURLConnection)
        'pview' => ['title' => 'native platform views', 'detect' => '/Phpn\\\\View\\\\(WebView|Video|Map)\\b/'],
        // eval() of code made at run time: phpn's own parser compiled into the program and an AST interpreter
        // (lib/interp.php, runtime/mod_interp.c; docs/language/eval-include.md). Enabled by phpn.json "eval": "interpreter",
        // or automatically (with a warning) when the program's own code needs it: Driver::evalInterpreter()
        'compat' => ['title' => 'less common standard functions', 'detect' => '/\\b(filter_var|filter_var_array)\\s*\\(/', 'lib' => ['lib/compat.php'], 'requires' => ['url']],
        'std_extra' => ['title' => 'standard functions written in PHP', 'detect' => '/(?<![\\w$>:\\\\])(?<!function )(count_chars|str_shuffle|convert_uu(en|de)code|preg_filter|dir|assert_options)\\s*\\(|\\bDirectory\\b/',
            'lib' => ['lib/std_extra.php']],
        'ini' => ['title' => 'parse_ini_string() / parse_ini_file()', 'detect' => '/\\bparse_ini_(string|file)\\b/', 'lib' => ['lib/ini.php']],
        'attributes' => ['title' => 'attribute classes', 'detect' => '/\\bSensitiveParameter\\b|\\bnew\\s+\\\\?(Attribute|ReturnTypeWillChange|AllowDynamicProperties|SensitiveParameter(?:Value)?|Override|Deprecated|NoDiscard|DelayedTargetValidation)\\b|\\b(Attribute|ReturnTypeWillChange|AllowDynamicProperties|SensitiveParameter(?:Value)?|Override|Deprecated|NoDiscard|DelayedTargetValidation)::|[\'"]\\\\?(Attribute|ReturnTypeWillChange|AllowDynamicProperties|SensitiveParameter(?:Value)?|Override|Deprecated|NoDiscard|DelayedTargetValidation)[\'"]|\\bReflection(Class|Object|Function|Method|Property|Parameter|ClassConstant|Constant|Enum|Attribute)\\b/',
            'lib' => ['lib/attributes.php']],
        'compact' => ['title' => 'compact()', 'detect' => '/\\b(?:compact|get_defined_vars)\\s*\\(/', 'c' => ['mod_compact.c']],
        'tokenizer' => ['title' => 'token_get_all()', 'detect' => '/\\b(token_get_all|token_name|highlight_string|highlight_file|show_source|php_strip_whitespace)\\s*\\(/', 'lib' => ['lib/tokenizer.php']],
        'interp' => ['title' => 'eval() interpreter', 'detect' => '/(?!)/', 'lib' => ['lib/interp.php'], 'c' => ['mod_interp.c']],
        // DateTime, DateTimeImmutable, DateTimeZone, DateInterval, DatePeriod, date_create() ... (lib/DateTime.php; C part: runtime/datetime.c)
        'datetime' => ['title' => 'DateTime classes', 'detect' => '/\\b(DateTime(Immutable|Zone|Interface)?|DateInterval|DatePeriod|Date\\w*Exception|date_(create\\w*|diff|add|sub|format|modify|interval_\\w+|timestamp_\\w+|timezone_\\w+|offset_get|date_set|time_set|isodate_set|get_last_errors)|timezone_\\w+)\\b/', 'lib' => ['lib/DateTime.php']],
        // enums and functions of PHP 8.3-8.6 written in PHP: RoundingMode, SortDirection, str_increment() ... (lib/std_new.php)
        'std_new' => ['title' => 'PHP 8.3-8.6 enums and functions', 'detect' => '/\\b(RoundingMode|SortDirection)\\b|\\b(str_increment|str_decrement|http_get_last_response_headers|http_clear_last_response_headers)\\s*\\(/',
            'lib' => ['lib/std_new.php']],
        // Random\Randomizer and its engines (ext/random): lib/random.php, runtime/mod_random.c
        'random' => ['title' => 'Random\\Randomizer', 'detect' => '/\\bRandom\\\\(Randomizer|Engine|IntervalBoundary|RandomError|BrokenRandomEngineError|RandomException|CryptoSafeEngine)\\b|\\b(Randomizer|IntervalBoundary|Mt19937|PcgOneseq128XslRr64|Xoshiro256StarStar)\\b/',
            'lib' => ['lib/random.php'], 'c' => ['mod_random.c']],
        // bcadd() ... bcround() and BcMath\Number (ext/bcmath): lib/bcmath.php, runtime/mod_bcmath.c
        'bcmath' => ['title' => 'bcmath', 'detect' => '/\\bbc(add|sub|mul|div|mod|divmod|pow|powmod|sqrt|comp|scale|floor|ceil|round)\\s*\\(|\\bBcMath\\\\/',
            'lib' => ['lib/bcmath.php'], 'c' => ['mod_bcmath.c'], 'requires' => ['std_new']],
        // getimagesize(), image_type_to_*(), exif_imagetype(), exif_read_data(): header parsing in PHP (lib/imageinfo.php)
        'imageinfo' => ['title' => 'image sizes and EXIF', 'detect' => '/(?<![\\w$>:\\\\])(?<!function )(getimagesize|getimagesizefromstring|image_type_to_mime_type|image_type_to_extension|exif_imagetype|exif_read_data)\\s*\\(/',
            'lib' => ['lib/imageinfo.php']],
        // the GD-compatible image functions (lib/gd.php; pixels and codecs in runtime/mod_gd.c: stb_image, stb_image_write)
        'gd' => ['title' => 'image processing (GD subset)',
            'detect' => '/(?<![\\w$>:\\\\])(?<!function )(image(?:create\\w*|sx|sy|istruecolor|palettetotruecolor|color\\w+|setpixel|filledrectangle|rectangle|line|fill|alphablending|savealpha|interlace|copy|copyresampled|copyresized|flip|rotate|crop|scale|filter|jpeg|png|gif|bmp|destroy|types)|gd_info)\\s*\\(|\\bGdImage\\b/',
            'lib' => ['lib/gd.php'], 'c' => ['mod_gd.c']],
        // Uri\Rfc3986\Uri, Uri\WhatWg\Url and their builders (ext/uri, PHP 8.5): lib/uri.php
        'uri' => ['title' => 'Uri\\Rfc3986 and Uri\\WhatWg', 'detect' => '/\\bUri\\\\(Rfc3986|WhatWg|UriComparisonMode|UriException|UriError|InvalidUriException)\\b/',
            'lib' => ['lib/uri.php'], 'requires' => ['url']],
        // Io\Poll (PHP 8.6): lib/io_poll.php
        'iopoll' => ['title' => 'Io\\Poll', 'detect' => '/\\bIo\\\\Poll\\\\|\\bStreamPollHandle\\b/', 'lib' => ['lib/io_poll.php']],
        // Time\Duration (PHP 8.6): lib/time_duration.php
        'duration' => ['title' => 'Time\\Duration', 'detect' => '/\\bTime\\\\(Duration|TimeException)\\b|\\b(Duration|TimeException)::/', 'lib' => ['lib/time_duration.php']],
        // PHP intl without ICU (docs/language/intl.md): compact CLDR-derived tables generated by tools/gen-intl.php;
        // intl_base: errors, locale ids; intl: Locale, NumberFormatter, IntlDateFormatter, MessageFormatter (+ the
        // linked locales: Driver::intlLocales()); intl_uni: Unicode tables; intl_text: Normalizer, grapheme_*, IntlChar,
        // idn_*; intl_coll: Collator; intl_translit: Transliterator; intl_brk: IntlBreakIterator; intl_spoof: Spoofchecker
        'intl_base' => ['title' => 'intl errors and locale ids', 'detect' => '/\\bintl_(get_error_code|get_error_message|is_failure|error_name)\\s*\\(|\\bIntlException\\b/',
            'lib' => ['lib/intl_base.php']],
        'intl' => ['title' => 'intl formatting (NumberFormatter, IntlDateFormatter, MessageFormatter, Locale)',
            'detect' => '/\\b(NumberFormatter|IntlDateFormatter|MessageFormatter|IntlCalendar|IntlGregorianCalendar|IntlTimeZone|Locale::)|\\b(numfmt|datefmt|msgfmt|intlcal|intlgregcal|intltz)_\\w+\\s*\\(|\\blocale_(get_\\w+|set_default|compose|parse|filter_matches|canonicalize|lookup|accept_from_http|is_right_to_left)\\s*\\(/',
            'lib' => ['lib/intl.php', 'lib/intl_date.php', 'lib/intl_msg.php'], 'c' => ['mod_intl.c'], 'requires' => ['intl_base', 'datetime']],
        'intl_uni' => ['title' => 'Unicode tables', 'detect' => '/(?!)/', 'c' => ['mod_intl_uni.c']],
        'intl_text' => ['title' => 'Normalizer, grapheme_*, IntlChar, idn_*', 'detect' => '/\\b(Normalizer|IntlChar)\\b|\\b(normalizer_\\w+|grapheme_\\w+|idn_to_(ascii|utf8))\\s*\\(/',
            'lib' => ['lib/intl_text.php'], 'requires' => ['intl_base', 'intl_uni']],
        'intl_coll' => ['title' => 'Collator', 'detect' => '/\\bCollator\\b|\\bcollator_\\w+\\s*\\(/', 'lib' => ['lib/intl_collator.php'],
            'c' => ['mod_intl_coll.c'], 'requires' => ['intl_base', 'intl_uni']],
        'intl_brk' => ['title' => 'IntlBreakIterator', 'detect' => '/\\bIntl(BreakIterator|RuleBasedBreakIterator|CodePointBreakIterator|PartsIterator)\\b/',
            'lib' => ['lib/intl_brk.php'], 'c' => ['mod_intl_brk.c'], 'requires' => ['intl_base']],
        'intl_spoof' => ['title' => 'Spoofchecker', 'detect' => '/\\bSpoofchecker\\b/', 'lib' => ['lib/intl_spoof.php'],
            'c' => ['mod_intl_spoof.c'], 'requires' => ['intl_base', 'intl_uni']],
        'intl_translit' => ['title' => 'Transliterator', 'detect' => '/\\bTransliterator\\b|\\btransliterator_\\w+\\s*\\(/',
            'lib' => ['lib/intl_translit.php'], 'c' => ['mod_intl_tr.c'], 'requires' => ['intl_base', 'intl_uni']],
        // unserialize(): objects of unknown (or not allowed) classes become __PHP_Incomplete_Class (lib/serialize.php)
        // SPL classes written in PHP (ArrayIterator, ArrayObject, SplObjectStorage, ...)
        'spl' => ['title' => 'SPL classes', 'detect' => '/\\b(ArrayIterator|EmptyIterator|IteratorIterator|ArrayObject|SplObjectStorage|OuterIterator|SeekableIterator)\\b/', 'lib' => ['lib/spl.php']],
        'spl_ds' => ['title' => 'SPL data structures and iterators', 'detect' => '/\\b(Spl(DoublyLinkedList|Queue|Stack|Heap|MinHeap|MaxHeap|PriorityQueue|FixedArray)|(Recursive)?(Callback)?FilterIterator|LimitIterator|InfiniteIterator|NoRewindIterator|AppendIterator|CachingIterator|MultipleIterator|ParentIterator|Recursive(Array)?Iterator(Iterator)?)\\b/',
            'lib' => ['lib/spl_ds.php'], 'requires' => ['spl']],
        'spl_file' => ['title' => 'SPL file classes', 'detect' => '/\\b(Spl(FileInfo|FileObject|TempFileObject)|DirectoryIterator|FilesystemIterator|RecursiveDirectoryIterator)\\b/',
            'lib' => ['lib/spl_file.php'], 'requires' => ['spl_ds']],
        'stream_filter' => ['title' => 'stream filters', 'detect' => '/\\b(stream_filter_\\w+|stream_bucket_\\w+|php_user_filter|stream_get_filters)\\b/',
            'lib' => ['lib/stream_filter.php']],
        'weak' => ['title' => 'WeakMap / WeakReference', 'detect' => '/\\bWeak(Map|Reference)\\b/', 'lib' => ['lib/weak.php']],
        'fiber' => ['title' => 'Fiber', 'detect' => '/\\bFiber(Error)?\\b/', 'lib' => ['lib/fiber.php']],
        'reflection' => ['title' => 'Reflection (subset)', 'detect' => '/\\bReflection(Class|Object|Property|Exception|Reference|Function|Parameter|Method|NamedType|UnionType|Type|Attribute|ClassConstant|Constant)\\b|\\bReflector\\b/', 'lib' => ['lib/reflection.php'], 'requires' => ['weak']],
        'serialize' => ['title' => 'unserialize()', 'detect' => '/\\bunserialize\\s*\\(/', 'lib' => ['lib/serialize.php']],
        'tpl' => ['title' => 'template modifiers', 'detect' => '/\\b__tpl_(m_\\w+|e)\\s*\\(/', 'lib' => ['lib/tpl.php'], 'requires' => ['url']],
    ];

    /** UI backend: x11 (desktop, cairo), headless (software renderer + PNG), android (NativeActivity) */
    public ?string $uiBackend = null;

    public function uiBackendName(): string
    {
        return $this->uiBackend ?? match (true) {
            $this->isAndroid() => $this->shared ? 'android' : 'headless',
            $this->target === 'windows-x64' => 'win32',
            $this->target === 'web' => 'web',
            $this->target === 'ios' => 'ios', // phpn ios (Xcode project export)
            PHP_OS_FAMILY === 'Darwin' => 'cocoa',
            default => 'x11',
        };
    }

    /** @return array{0: string[], 1: string[]} [C files, linker flags] */
    private function uiParts(): array
    {
        return match ($this->uiBackendName()) {
            'x11' => [['ui_x11.c', 'ui_image.c', 'ui_pview.c', 'ui_tiles.c', 'ui_script.c'], ['-lX11', '-lcairo', '-ldl', '-lpthread']],
            'headless' => [['ui_soft.c', 'ui_image.c', 'ui_pview.c', 'ui_tiles.c', 'ui_script.c', 'ui_headless.c'], $this->target === 'native' && PHP_OS_FAMILY !== 'Darwin' ? ['-ldl', '-lpthread'] : []],
            'android' => [['ui_soft.c', 'ui_image.c', 'ui_pview.c', 'ui_tiles.c', 'ui_android.c'], ['-landroid']],
            'win32' => [['ui_soft.c', 'ui_image.c', 'ui_pview.c', 'ui_tiles.c', 'ui_script.c', 'ui_win32.c', 'ui_webview2.c'], ['-lgdi32', '-luser32', '-limm32', '-lshell32', '-lole32', '-mwindows', '-mconsole']],
            'cocoa' => [['ui_soft.c', 'ui_image.c', 'ui_pview.c', 'ui_tiles.c', 'ui_script.c', 'ui_cocoa.m', 'ui_mapkit.m'],
                ['-framework', 'Cocoa', '-framework', 'WebKit', '-framework', 'AVKit', '-framework', 'AVFoundation', '-framework', 'CoreMedia', '-framework', 'MapKit', '-framework', 'CoreLocation']],
            'web' => [['ui_soft.c', 'ui_image.c', 'ui_pview.c', 'ui_tiles.c', 'ui_web.c'], []],
            'ios' => [['ui_soft.c', 'ui_image.c', 'ui_pview.c', 'ui_tiles.c', 'ui_ios.m', 'ui_mapkit.m'],
                ['-framework', 'UIKit', '-framework', 'QuartzCore', '-framework', 'UserNotifications', '-framework', 'WebKit', '-framework', 'AVKit', '-framework', 'AVFoundation', '-framework', 'CoreMedia', '-framework', 'MapKit', '-framework', 'CoreLocation']],
            default => throw new CompileError("unknown UI backend: {$this->uiBackend} (x11, headless, android, win32, cocoa, web, ios)"),
        };
    }

    private function moduleC(string $m): array
    {
        return $m === 'ui' ? $this->uiParts()[0] : (self::MODULES[$m]['c'] ?? []);
    }

    private function moduleLibs(string $m): array
    {
        if ($m === 'ui') {
            return $this->uiParts()[1];
        }
        if ($m === 'sign') {
            $mode = $this->signMode();
            return $mode === 'mbedtls' ? [$this->androidModuleDir('sign') . '/libmbedtls_all.a'] : ($mode === 'openssl' ? array_merge(($o = $this->opensslPrefix()) ? ["-L$o/lib"] : [], ['-lcrypto']) : []);
        }
        if (($this->target !== 'native' || $m === 'tls') && ($dir = $this->androidModuleDir($m)) !== null) {
            return ["$dir/" . self::MODULES[$m]['android']['a']];
        }
        return self::MODULES[$m]['libs'] ?? [];
    }

    /** Directory of prebuilt module libraries for cross targets (android-arm64, android-x86_64, windows-x64) (null if missing) */
    private function androidModuleDir(string $m): ?string
    {
        $a = self::MODULES[$m]['android'] ?? null;
        if ($a === null) {
            return null;
        }
        $d = $this->cacheDir() . '/' . $this->target . '/' . $a['dir'];
        return is_file("$d/{$a['a']}") ? $d : null;
    }

    /**
     * JWT signing backend (module sign): the prebuilt mbedTLS when there is one for the target (native too:
     * ~/.cache/phpn/native/mbedtls), natively otherwise OpenSSL's libcrypto (PHPN_SIGN=openssl forces it),
     * elsewhere none (Phpn\Jwt::sign() then throws, explaining how to build mbedTLS)
     */
    private function signMode(): string
    {
        if ($this->target === 'native' && (getenv('PHPN_SIGN') === 'openssl' || $this->androidModuleDir('sign') === null)) {
            return $this->opensslPrefix() !== null ? 'openssl' : 'none';
        }
        return $this->target !== 'web' && $this->androidModuleDir('sign') !== null ? 'mbedtls' : 'none';
    }

    /**
     * where OpenSSL's headers are for a native build: '' — the compiler's default paths, a directory — a Homebrew
     * prefix (macOS ships no OpenSSL headers), null — not installed (signing then has no backend)
     */
    private function opensslPrefix(): ?string
    {
        static $found = false, $prefix = null;
        if ($found) {
            return $prefix;
        }
        $found = true;
        $dirs = PHP_OS_FAMILY === 'Darwin'
            ? [getenv('OPENSSL_PREFIX') ?: '', '/opt/homebrew/opt/openssl@3', '/usr/local/opt/openssl@3', '/opt/homebrew/opt/openssl', '/usr/local/opt/openssl']
            : [getenv('OPENSSL_PREFIX') ?: ''];
        foreach ($dirs as $d) {
            if ($d !== '' && is_file("$d/include/openssl/err.h")) {
                return $prefix = $d;
            }
        }
        if (PHP_OS_FAMILY !== 'Darwin' && (is_file('/usr/include/openssl/err.h') || is_file('/usr/local/include/openssl/err.h'))) {
            return $prefix = '';
        }
        return $prefix = null;
    }

    /** extra flags specific to a module's C file (e.g. -I/usr/include/postgresql) */
    private function srcCflags(string $src): array
    {
        if (basename($src) === 'ui_mapkit.m') {
            return ['-fobjc-arc']; // ui_cocoa.m is not ARC, the MapKit backend shared with iOS is
        }
        if (basename($src) === 'mod_sign.c') {
            return match ($this->signMode()) {
                'mbedtls' => ['-I', $this->androidModuleDir('sign') . '/include'],
                'openssl' => array_merge(['-DPHPN_SIGN_OPENSSL'], ($o = $this->opensslPrefix()) ? ['-I', "$o/include"] : []),
                default => ['-DPHPN_SIGN_NONE'],
            };
        }
        foreach (self::MODULES as $name => $m) {
            if (in_array(basename($src), $m['c'] ?? [], true)) {
                if (($this->target !== 'native' || $name === 'tls') && ($dir = $this->androidModuleDir($name)) !== null) {
                    return ['-I', "$dir/include"];
                }
                return $m['cflags'] ?? [];
            }
        }
        return [];
    }

    /**
     * intl: the locales whose data (runtime/intl/loc_<id>.h) is compiled into the program, from the first of:
     * PHPN_INTL_LOCALES=en,ru at build time, phpn.json "intl": {"locales": [...]}, the project's lang/*.json, every
     * generated locale. en and en_US_POSIX (ICU's default locale when LANG is not set) are always linked, and so is
     * the base locale each one is stored against (en_GB -> en).
     */
    public function intlLocales(string $file): array
    {
        $index = json_decode((string)file_get_contents($this->root . '/runtime/intl/locales.json'), true)['locales'];
        $want = array_filter(array_map('trim', explode(',', (string)getenv('PHPN_INTL_LOCALES'))));
        $proj = self::projectRootFor($file);
        if (!$want && is_file("$proj/phpn.json")) {
            $cfg = json_decode((string)file_get_contents("$proj/phpn.json"), true);
            $want = is_array($cfg) ? (array)($cfg['intl']['locales'] ?? []) : [];
        }
        if (!$want && is_dir("$proj/lang")) {
            $want = array_map(fn ($f) => basename($f, '.json'), glob("$proj/lang/*.json") ?: []);
        }
        if (!$want) {
            $want = array_keys($index);
        }
        $out = [];
        $add = function (string $id) use (&$add, &$out, $index): void {
            if (isset($out[$id])) {
                return;
            }
            $out[$id] = true;
            if (($b = $index[$id]['base'] ?? null) !== null) {
                $add($b);
            }
        };
        foreach (array_merge(['en', 'en_US_POSIX'], $want) as $w) {
            $id = str_replace('-', '_', (string)$w);
            $found = null;
            for ($p = explode('_', $id); $p; array_pop($p)) {
                if (isset($index[implode('_', $p)])) {
                    $found = implode('_', $p);
                    break;
                }
            }
            if ($found === null) {
                throw new CompileError("intl: no data for locale '$w' — generate it with: php tools/gen-intl.php --locales $w");
            }
            $add($found);
            // the small region variants (tr -> tr_TR: week start, currency, a few patterns)
            foreach ($index as $k => $info) {
                if (preg_match('/^' . preg_quote($found, '/') . '_([A-Z]{2}|\d{3})$/', $k)) {
                    $add($k);
                }
            }
        }
        return array_keys($out);
    }

    /** the C tables of the linked locales, appended to the program (runtime/mod_intl.c reads them) */
    private function intlLocaleTables(string $file): string
    {
        $ids = $this->intlLocales($file);
        $c = "\n/* intl: linked locales (Driver::intlLocales) */\n#include \"intl/global.h\"\n";
        foreach ($ids as $id) {
            $c .= "#include \"intl/loc_$id.h\"\n";
        }
        $c .= 'const char *const phpn_intl_loc_ids[] = {' . implode(', ', array_map(fn ($i) => "\"$i\"", $ids)) . ", 0};\n";
        $c .= 'const char *const phpn_intl_loc_data[] = {' . implode(', ', array_map(fn ($i) => 'phpn_intl_loc_' . strtolower($i), $ids)) . ", 0};\n";
        $c .= "const char *const phpn_intl_global_data = phpn_intl_global;\n";
        return $c;
    }

    /**
     * the locale-dependent data of the other intl modules, appended to the program for the linked locales
     * (Driver::intlLocales): the break rules of a locale that differ from the root (runtime/intl/brk.json,
     * runtime/mod_intl_brk.c) and the Han collation of zh / ja / ko (runtime/intl/coll_cjk.json, mod_intl_coll.c)
     */
    private function intlExtraTables(string $file): string
    {
        $c = '';
        foreach (['intl_brk' => 'brk', 'intl_coll' => 'coll_cjk'] as $mod => $kind) {
            if (!isset($this->modules[$mod])) {
                continue;
            }
            $index = json_decode((string)file_get_contents($this->root . "/runtime/intl/$kind.json"), true) ?: [];
            $ids = $this->intlLocales($file);
            $names = [];
            foreach ($index as $name => $locales) {
                if (array_intersect($locales, $ids)) {
                    $names[] = $name;
                }
            }
            $c .= "\n/* intl: $kind data of the linked locales (Driver::intlExtraTables) */\n";
            foreach ($names as $n) {
                $c .= "#include \"intl/{$kind}_$n.h\"\n";
            }
            $p = "phpn_{$kind}_";
            $c .= "const char *const {$p}extra_names[] = {" . implode('', array_map(fn ($n) => "\"$n\", ", $names)) . "0};\n";
            $c .= "const uint32_t *const {$p}extra_data[] = {" . implode('', array_map(fn ($n) => "$p$n, ", $names)) . "0};\n";
            $c .= "const uint32_t {$p}extra_lens[] = {" . implode('', array_map(fn ($n) => "$p{$n}_len, ", $names)) . "0};\n";
        }
        return $c;
    }

    /** PDO drivers to link besides the detected ones: PHPN_PDO=pgsql,mysql and phpn.json "pdo": ["pgsql"] */
    private function extraPdoDrivers(string $file): array
    {
        $out = array_filter(array_map('trim', explode(',', (string)getenv('PHPN_PDO'))));
        $json = self::projectRootFor($file) . '/phpn.json';
        if (is_file($json)) {
            $cfg = json_decode((string)file_get_contents($json), true);
            if (is_array($cfg) && isset($cfg['pdo'])) {
                $out = array_merge($out, (array)$cfg['pdo']);
            }
        }
        return array_values(array_unique(array_map('strval', $out)));
    }

    /**
     * Whether the program gets the eval() interpreter (module 'interp'): phpn.json "eval": "interpreter" links it,
     * "off" never does; by default it is linked, with a warning, when the program's own code (not a package's) calls
     * eval() with code not known at build time, or makes a twig template at run time (createTemplate()). Package code
     * alone does not link it (such evals usually have a build-time form: build hooks), nor does a project that lists its
     * eval() code for the build ("extra": {"phpn": {"eval": ...}}); the rest throw a clear Error.
     */
    /** "eval": "interpreter" in phpn.json: names the program does not declare are looked up at run time (CodeGen) */
    private bool $lateNames = false;

    private function evalInterpreter(string $file, IncludeExpander $exp): bool
    {
        $this->lateNames = false;
        $json = self::projectRootFor($file) . '/phpn.json';
        $cfg = is_file($json) ? json_decode((string)file_get_contents($json), true) : null;
        $mode = is_array($cfg) && is_string($cfg['eval'] ?? null) ? $cfg['eval'] : 'auto';
        if ($mode === 'interpreter') {
            $this->lateNames = true;
            return true;
        }
        if ($mode !== 'auto' || isset($cfg['extra']['phpn']['eval'])) {
            return false; // "off", or the project lists its eval() code for the build (a build hook)
        }
        $own = fn (string $f) => !isset($this->packageFiles[$f]) && !str_starts_with($f, $this->root . '/lib/')
            && !str_starts_with($f, $this->root . '/src/');
        $why = [];
        foreach ($exp->dynEvals as [$f, $line]) {
            if ($own($f)) {
                $why[] = 'eval() at ' . basename($f) . ":$line";
            }
        }
        foreach ($exp->files as $f) {
            if ($own($f) && preg_match('/->\s*createTemplate\s*\(/', $this->sources[$f] ?? (string)@file_get_contents($f))) {
                $why[] = 'createTemplate() in ' . basename($f);
            }
        }
        if (!$why) {
            return false;
        }
        fwrite(STDERR, 'warning: ' . implode(', ', array_slice(array_unique($why), 0, 3)) . ' runs code made at run time: the eval()'
            . " interpreter is linked into the program (about 1.7 MB). Set \"eval\": \"interpreter\" in phpn.json to keep it"
            . " without this warning, or \"eval\": \"off\" to leave it out (docs/language/eval-include.md)\n");
        return true;
    }

    /**
     * phpn.json "functions": "all" — every builtin stays callable by a name made at run time (call_user_func($prefix .
     * 'upper', ...)); by default only the builtins whose name appears in the program can be called by name, and the
     * code of the others is left out of the binary (CodeGen::$calledByName)
     */
    private function allFunctions(string $file): bool
    {
        $json = self::projectRootFor($file) . '/phpn.json';
        $cfg = is_file($json) ? json_decode((string)file_get_contents($json), true) : null;
        return (is_array($cfg) && ($cfg['functions'] ?? null) === 'all') || getenv('PHPN_ALL_FUNCTIONS') === '1';
    }

    /**
     * phpn.json "gc": "auto" | "stw" | "incremental" | "generational" | "generational+incremental" — the default garbage collector mode of the built program (the PHPN_GC
     * environment variable still overrides it at run time; docs/internals/runtime.md)
     */
    private function gcModeC(string $file): string
    {
        $json = self::projectRootFor($file) . '/phpn.json';
        if (!is_file($json)) {
            return '';
        }
        $cfg = json_decode((string)file_get_contents($json), true);
        if (!is_array($cfg) || !isset($cfg['gc'])) {
            return '';
        }
        $mode = strtolower((string)$cfg['gc']);
        $modes = ['auto', 'stw', 'incremental', 'generational', 'generational+incremental'];
        if (!in_array($mode, $modes, true)) {
            throw new CompileError('phpn.json: "gc" must be one of "' . implode('", "', $modes) . "\", got \"{$cfg['gc']}\"");
        }
        return "\nextern const char *phpn_gc_default_mode;\n"
            . "__attribute__((constructor)) static void phpn_gc_mode_init(void) { phpn_gc_default_mode = \"$mode\"; }\n";
    }

    private function enableModule(string $name): void
    {
        foreach (self::MODULES[$name]['requires'] ?? [] as $r) {
            $this->enableModule($r);
        }
        $this->modules[$name] = true;
    }
    public string $target = 'native';
    /** Android targets: NDK clang triple and APK ABI directory (android-x86_64: emulators and Chromebooks) */
    public const ANDROID_TARGETS = [
        'android-arm64' => ['triple' => 'aarch64-linux-android', 'abi' => 'arm64-v8a'],
        'android-x86_64' => ['triple' => 'x86_64-linux-android', 'abi' => 'x86_64'],
    ];

    public function isAndroid(): bool
    {
        return isset(self::ANDROID_TARGETS[$this->target]);
    }
    /** true: shared library (.so) instead of an executable — for Android apps */
    public bool $shared = false;
    /** @var array<string, true> files with declare(strict_types=1) */
    private array $strictFiles = [];
    /** @var array<string, true> package files added by the compile-time autoload (CodeGen::$lenientFiles) */
    private array $packageFiles = [];

    public function __construct(private readonly string $root)
    {
        $this->cc = getenv('CC') ?: 'cc';
        $extra = getenv('CFLAGS');
        if ($extra) {
            $this->extraCflags = preg_split('/\s+/', trim($extra));
        }
    }

    public function setTarget(string $target): void
    {
        if (!in_array($target, ['native', 'android-arm64', 'android-x86_64', 'windows-x64', 'web'], true)) {
            throw new CompileError("unknown target: $target (native, android-arm64, android-x86_64, windows-x64, web)");
        }
        if ($target === 'web') {
            // WebAssembly via emscripten: emcc from PATH, $EMSDK or /opt/emsdk
            $emcc = getenv('EMCC') ?: trim((string)shell_exec('command -v emcc 2>/dev/null'));
            foreach ([getenv('EMSDK') ?: '', '/opt/emsdk', (getenv('HOME') ?: '') . '/emsdk'] as $sdk) {
                if ($emcc === '' && $sdk !== '' && is_file("$sdk/upstream/emscripten/emcc")) {
                    $emcc = "$sdk/upstream/emscripten/emcc";
                }
            }
            if ($emcc === '') {
                throw new CompileError('emscripten not found (emcc): install emsdk — https://emscripten.org/docs/getting_started/downloads.html — or set EMCC');
            }
            $this->cc = $emcc;
            if ($this->optLevel === '-O2') {
                // -O3 (clang and wasm-opt) is ~1.35x faster than -Oz on bench/ (2-3x on numeric code: fib,
                // mandelbrot) for a ~13% bigger download (examples/tasks: 1.37 -> 1.55 MB brotli); -O2 is as
                // big and slower, -Os/-Oz only save size. `phpn build --target web -Oz` for the smallest .wasm
                $this->optLevel = '-O3';
            }
        }
        $this->target = $target;
        if ($target === 'windows-x64') {
            $this->cc = getenv('MINGW_CC') ?: 'x86_64-w64-mingw32-gcc';
            if (trim((string)shell_exec('command -v ' . escapeshellarg($this->cc))) === '') {
                throw new CompileError("mingw-w64 not found: {$this->cc} (apt install gcc-mingw-w64-x86-64)");
            }
        }
        if (isset(self::ANDROID_TARGETS[$target])) {
            $clang = $this->ndk() . '/toolchains/llvm/prebuilt/linux-x86_64/bin/' . self::ANDROID_TARGETS[$target]['triple'] . '24-clang';
            if (!is_file($clang)) {
                throw new CompileError("Android NDK not found: $clang (set ANDROID_NDK_HOME)");
            }
            $this->cc = $clang;
        }
    }

    private function ndk(): string
    {
        return getenv('ANDROID_NDK_HOME') ?: '/root/android/android-ndk-r27c';
    }

    private function sdk(): string
    {
        return getenv('ANDROID_HOME') ?: '/root/android/sdk';
    }

    /** adb: $ADB, the SDK's platform-tools, or PATH (null if not found) */
    public function adb(): ?string
    {
        foreach ([getenv('ADB') ?: '', $this->sdk() . '/platform-tools/adb', (getenv('ANDROID_SDK_ROOT') ?: '/nonexistent') . '/platform-tools/adb'] as $a) {
            if ($a !== '' && is_executable($a)) {
                return $a;
            }
        }
        $a = trim((string)shell_exec('command -v adb 2>/dev/null'));
        return $a !== '' ? $a : null;
    }

    public function parseFile(string $file): array
    {
        $src = $this->sourceOf($file);
        $tokens = (new Lexer($src, $file))->tokenize();
        $parser = new Parser($tokens, $file);
        $stmts = $parser->parseProgram();
        if ($parser->strictTypes) {
            $this->strictFiles[realpath($file) ?: $file] = true;
        }
        return $stmts;
    }

    /** @var array<string, string> file -> PHP source (for .tpl — the translated code) */
    private array $sources = [];

    /** File source as PHP: a .tpl (template) is translated to PHP first */
    public function sourceOf(string $file): string
    {
        $real = realpath($file) ?: $file;
        if (isset($this->sources[$real])) {
            return $this->sources[$real];
        }
        $src = @file_get_contents($file);
        if ($src === false) {
            throw new CompileError("cannot read file: $file");
        }
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'tpl') {
            $root = $this->projectRoot ??= self::projectRootFor($real);
            $src = \Phpn\Dialect\Tpl::compileFile($real, is_dir("$root/views") ? "$root/views" : $root);
        }
        return $this->sources[$real] = $src;
    }

    /** project root (where phpn.json or the views/ directory is) */
    public ?string $projectRoot = null;

    /** project root: nearest parent directory with phpn.json or views/ (otherwise — the file's directory) */
    public static function projectRootFor(string $file): string
    {
        $start = is_dir($file) ? (realpath($file) ?: $file) : dirname(realpath($file) ?: $file);
        for ($d = $start; $d !== dirname($d); $d = dirname($d)) {
            if (is_file("$d/phpn.json") || is_dir("$d/views")) {
                return $d;
            }
        }
        return $start;
    }

    /** bootstrap for the project entry file (main.php/server.php): templates, registries, translations */
    private function bootstrap(IncludeExpander $exp, string $file): array
    {
        $root = self::projectRootFor($file);
        if (!is_file("$root/phpn.json") && !is_dir("$root/views")) {
            return [];
        }
        $code = \Phpn\Dialect\Bootstrap::generate($file, $root);
        if ($code === null) {
            return [];
        }
        $this->projectRoot = $root;
        $dir = $this->cacheDir() . '/boot';
        @mkdir($dir, 0777, true);
        $path = "$dir/" . md5($root . "\0" . $file) . '.php';
        file_put_contents($path, $code);
        return $exp->load($path);
    }

    public function compileToC(string $file): string
    {
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'tpl') {
            throw new CompileError("$file: .tpl is a template, not an entry file. App: main.php (new Phpn\\App), server: server.php (new Phpn\\Server)");
        }
        $exp = new IncludeExpander(fn (string $f) => $this->parseFile($f));
        $exp->parseString = fn (string $src) => (new Parser((new Lexer($src, "eval()'d code"))->tokenize(), "eval()'d code"))->parseProgram();
        $boot = $this->bootstrap($exp, $file);
        $ast = array_merge($boot, $exp->load($file));
        $prelude = $exp->load($this->root . '/src/prelude.php');
        $ast = $this->autoload($exp, $file, $ast, $prelude);
        $ast = $this->includeUnits($exp, $file, $ast, $prelude);
        // Modules: if used in the source, the PHP library is added and the C part/libraries are linked
        $this->modules = [];
        $text = $ownText = '';
        foreach ($exp->files as $f) {
            $src = ($this->sources[$f] ?? (string)@file_get_contents($f)) . "\n";
            $text .= $src;
            if (!isset($this->packageFiles[$f])) {
                $ownText .= $src;
            }
        }
        foreach (self::MODULES as $name => $m) {
            if (in_array($name, self::APP_HELPER_MODULES, true) && !preg_match($m['detect'], $ownText)) {
                continue; // a package calling its own abort(), collect(), config(), t() ... does not get phpn's helpers
            }
            if ($name === 'fetch' && preg_match('/\\bfunction\\s+http\\s*\\(/i', $text) && !preg_match('/Phpn\\\\Net\\b/', $text)) {
                continue; // the user has their own http() function
            }
            if ($name === 'i18n' && preg_match('/\\bfunction\\s+(t|locale)\\s*\\(/i', $text) && !preg_match('/Phpn\\\\I18n\\b/', $text)) {
                continue;
            }
            if ($name === 'config' && preg_match('/^\\s*function\\s+(config|env)\\s*\\(/mi', $text) && !preg_match('/Phpn\\\\(Config|Env)\\b/', $text)) {
                continue; // the program has its own config() / env()
            }
            if ($name === 'bearer' && preg_match('/\\bfunction\\s+bearer\\s*\\(/i', $text)) {
                continue; // the program has its own bearer()
            }
            if ($name === 'notify' && preg_match('/^\\s*function\\s+notify\\s*\\(/mi', $text)) {
                continue; // the program has its own notify()
            }
            if (preg_match($m['detect'], $text)
                || (in_array($name, self::PHP_NAME_MODULES, true) && preg_match($m['detect'] . 'i', $text))) {
                $this->enableModule($name);
            }
        }
        if ($this->testMode) {
            $this->enableModule(isset($this->modules['web']) ? 'test_web' : 'test');
        }
        if ($this->evalInterpreter($file, $exp)) {
            $this->enableModule('interp');
        }
        // PDO drivers whose DSN is not in the source (PHPN_DB / DB_URL from the environment): phpn.json "pdo": ["pgsql", "mysql"]
        // or PHPN_PDO=pgsql,mysql at build time — linked on native builds only (other targets have SQLite)
        if (isset($this->modules['pdo']) && $this->target === 'native') {
            foreach ($this->extraPdoDrivers($file) as $drv) {
                if (in_array($drv, ['sqlite', 'pgsql', 'mysql'], true)) {
                    $this->enableModule('pdo_' . $drv);
                }
            }
        }
        if (isset($this->modules['pdo']) && !isset($this->modules['pdo_pgsql']) && !isset($this->modules['pdo_mysql'])) {
            $this->enableModule('pdo_sqlite'); // keeps the old behavior even when the DSN is in a variable
        }
        $this->useUi = isset($this->modules['ui']);
        $this->usesWebView = $this->useUi && (bool)preg_match('/Phpn\\\\View\\\\WebView\\b/', $text);
        if (isset($this->modules['fetch'])) {
            // https:// transport: native — libcurl; web — the browser's fetch()/WebSocket (mod_web_net.c);
            // other targets (or PHPN_TLS=mbedtls) — mbedTLS; otherwise http:// only
            $mbed = $this->target !== 'native' || getenv('PHPN_TLS') === 'mbedtls';
            $kind = $this->target === 'web' ? 'web' : ($mbed ? ($this->androidModuleDir('tls') !== null ? 'tls' : 'sock') : 'curl');
            $this->enableModule(['tls' => 'tls', 'curl' => 'curl', 'web' => 'fetch_web', 'sock' => 'fetch_thread'][$kind]);
            $prelude = array_merge($prelude, $exp->load($this->root . '/lib/fetch_' . $kind . '.php'));
        }
        if (isset($this->modules['web'])) {
            // Phpn\Mail smtp driver: TLS through mbedTLS when it is built for the target (and the program uses Mail or
            // already links TLS), otherwise unencrypted SMTP only (lib/mail_sock.php) — docs/server/mail.md
            $mailTls = $this->target !== 'web' && $this->androidModuleDir('tls') !== null
                && (isset($this->modules['tls']) || preg_match('/\\bMail::|Phpn\\\\Mail\\b/', $text));
            if ($mailTls) {
                $this->enableModule('tls');
            }
            $prelude = array_merge($prelude, $exp->load($this->root . '/lib/mail_' . ($mailTls ? 'tls' : 'sock') . '.php'));
            // real-time broadcasting (lib/Broadcast.php: events, channels, the Pusher-protocol endpoint) when the program
            // uses it (routes/channels.php, Phpn\Broadcast, ShouldBroadcast, broadcast(new ...)); otherwise only the
            // plain broadcast('/path', $data) helper
            if (preg_match('/Phpn\\\\(Broadcast|Broadcasting|Event)\\b|(?<![\\w$>:\\\\])(broadcast|event)\\s*\\(\\s*new\\b/', $text)) {
                $prelude = array_merge($prelude, $exp->load($this->root . '/lib/Broadcast.php'), $exp->load($this->root . '/lib/kit_broadcast.php'));
            } else {
                $prelude = array_merge($prelude, $exp->load($this->root . '/lib/broadcast_off.php'));
            }
        }
        foreach (array_keys($this->modules) as $name) {
            $m = self::MODULES[$name];
            if (!empty($m['native_only']) && $this->target !== 'native' && $name !== 'tls' && $this->androidModuleDir($name) === null
                && !($this->target === 'ios' && isset(self::IOS_SYSTEM_LIBS[$name]))) {
                $hint = isset($m['android']) ? " — build it first: PHPN_TARGET={$this->target} {$m['android']['script']}" : '';
                throw new CompileError("module '$name' ({$m['title']}) is not yet available for {$this->target}$hint");
            }
            foreach ($m['lib'] ?? [] as $lib) {
                $prelude = array_merge($prelude, $exp->load($this->root . '/' . $lib));
            }
        }
        // attributes: the compile-time checks of the built-in ones; kept for Reflection's getAttributes() (src/AttrLower.php)
        $attrs = new AttrLower($exp->files, isset($this->modules['reflection']));
        $ast = $attrs->run($ast);
        $gen = new CodeGen($file);
        $gen->closureWhere = $attrs->closures;
        $gen->files = $exp->files;
        $gen->modules = array_keys($this->modules);
        $gen->lateNames = $this->lateNames;
        if (!$this->allFunctions($file)) {
            $names = [];
            foreach ($exp->files as $f) {
                $names += CodeGen::namesUsedByName($this->sources[$f] ?? (string)@file_get_contents($f));
            }
            $gen->calledByName = $names;
        }
        $gen->lineDirectives = $this->debug;
        $gen->ini = $this->ini;
        $gen->lateErrors = (bool)getenv('PHPN_LATE_ERRORS');
        foreach ($exp->files as $i => $f) {
            if (isset($this->strictFiles[$f])) {
                $gen->strictFiles[$i] = true;
            }
            if (isset($this->packageFiles[$f])) {
                $gen->lenientFiles[$i] = true;
            }
        }
        $c = $gen->generate($ast, $prelude);
        if (isset($this->modules['intl'])) {
            $c .= $this->intlLocaleTables($file);
        }
        $c .= $this->intlExtraTables($file);
        $c .= $this->gcModeC($file);
        if ($gen->stubbed) {
            if ($this->verbose) {
                foreach ($gen->stubbed as $s) {
                    fwrite(STDERR, "package method not compiled (throws Error when called): $s\n");
                }
            } else {
                fwrite(STDERR, 'note: ' . count($gen->stubbed) . ' package method(s) could not be compiled and throw Error when called'
                    . " (-v lists them)\n");
            }
        }
        return $c;
    }

    /**
     * Files that dynamic includes may load and code that eval() may run, compiled in as IncludeUnits (separate
     * functions that share the caller's variables; looked up by path / by code at run time):
     *  - files matching the pattern of a dynamic include path (IncludeExpander::dynamicInclude)
     *  - globs from phpn.json / composer.json "extra": {"phpn": {"include": [...]}} and the built-in package hints
     *  - eval code from the build hooks (twig templates compiled at build time, "extra": {"phpn": {"eval": "file.php"}})
     * Loading a unit can autoload more classes and find more dynamic includes, so this repeats until nothing is new.
     */
    private function includeUnits(IncludeExpander $exp, string $file, array $ast, array $prelude): array
    {
        $pk = Packages::forFile($file);
        foreach ($pk->includeGlobs() as $g) {
            foreach (IncludeExpander::globFiles($g) as $f) {
                $exp->dynFiles[$f] = true;
            }
        }
        $declared = [];
        $collect = function (mixed $node) use (&$collect, &$declared): void {
            if (is_array($node)) {
                array_walk($node, $collect);
                return;
            }
            if ($node instanceof A\ClassDecl) {
                $declared[strtolower($node->name)][spl_object_id($node)] = true;
            }
            if ($node instanceof A\Node) {
                foreach (get_object_vars($node) as $v) {
                    if (is_array($v) || $v instanceof A\Node) {
                        $collect($v);
                    }
                }
            }
        };
        $collect($prelude);
        $collect($ast);
        // a unit that declares a class the program already declares elsewhere cannot be loaded: it throws instead
        $conflict = function (array $stmts) use (&$declared): ?string {
            $mine = Packages::classDecls($stmts);
            foreach ($mine as $lc => $_) {
                $ids = $declared[$lc] ?? [];
                $own = [];
                $walk = function (mixed $n) use (&$walk, &$own, $lc): void {
                    if (is_array($n)) {
                        array_walk($n, $walk);
                    } elseif ($n instanceof A\ClassDecl && strtolower($n->name) === $lc) {
                        $own[spl_object_id($n)] = true;
                    } elseif ($n instanceof A\Node) {
                        foreach (get_object_vars($n) as $v) {
                            if (is_array($v) || $v instanceof A\Node) {
                                $walk($v);
                            }
                        }
                    }
                };
                $walk($stmts);
                if (array_diff_key($ids, $own)) {
                    return "it declares class $lc, which the program already declares";
                }
            }
            return null;
        };
        $units = [];
        foreach (BuildHooks::evalSources($pk, $this->verbose) as $i => [$label, $code]) {
            $idx = $exp->fileIndex($label);
            $this->packageFiles[$label] = true; // generated code: what phpn cannot compile throws Error when run
            try {
                $stmts = $exp->parseEvalCode($code);
                IncludeExpander::setFileIdx($stmts, $idx);
                $err = $conflict($stmts);
            } catch (CompileError $e) {
                $stmts = [];
                $err = $e->getMessage();
            }
            $u = new A\IncludeUnit($label, $err === null ? $stmts : [], null, $code, $err);
            $u->fileIdx = $idx;
            $units[] = $u;
            $collect($u->stmts);
        }
        $entry = realpath($file) ?: $file;
        $done = [$entry => true];
        while (true) {
            $new = [];
            foreach (array_keys(array_diff_key($exp->dynFiles, $done)) as $f) {
                $done[$f] = true;
                try {
                    $stmts = Packages::prune($exp->load($f));
                    $err = $conflict($stmts);
                } catch (CompileError $e) {
                    $stmts = [];
                    $err = $e->getMessage();
                }
                $u = new A\IncludeUnit($f, $err === null ? $stmts : [], $exp->onceId($f), null, $err);
                $u->fileIdx = $exp->fileIndex($f);
                $new[] = $u;
                $collect($u->stmts);
            }
            if (!$new && !$units) {
                break;
            }
            $ast = $this->autoload($exp, $file, array_merge($ast, $units, $new), $prelude);
            $units = [];
            if (!$new) {
                break;
            }
        }
        // a site whose own pattern matched nothing can still load files other sites or phpn.json listed
        if ($exp->notes && ($this->verbose || count($done) === 1)) {
            foreach (array_unique($exp->notes) as $n) {
                fwrite(STDERR, "note: $n\n");
            }
        }
        return $ast;
    }

    /**
     * Compile-time autoload: "files" from phpn.json/composer.json and
     * PSR-4 files for classes used in the code but not declared.
     */
    private function autoload(IncludeExpander $exp, string $file, array $ast, array $prelude): array
    {
        $pk = Packages::forFile($file);
        if (!$pk->psr4 && !$pk->psr0 && !$pk->classmap && !$pk->files) {
            return $ast;
        }
        $exp->lenient = $pk->isPackageFile(...);
        $extra = [];
        foreach ($pk->files as $f) {
            if (!in_array(realpath($f) ?: $f, $exp->files, true)) {
                // like require_once: a `return` in the file ends only the file
                $b = new A\IncludeBlock(Packages::prune($exp->load($f)), null, realpath($f) ?: $f);
                $extra[] = new A\ExprStmt($b);
            }
        }
        $declared = Packages::classDecls(array_merge($prelude, $ast, $extra));
        $pending = Packages::classRefs(array_merge($ast, $extra)) + $pk->projectClasses;
        $tried = [];
        while ($pending) {
            $next = [];
            foreach ($pending as $lc => $name) {
                if (isset($declared[$lc]) || isset($tried[$lc])) {
                    continue;
                }
                $tried[$lc] = true;
                $f = $pk->resolveClass($name);
                if ($f === null || in_array($f, $exp->files, true)) {
                    continue;
                }
                if ($this->verbose) {
                    fwrite(STDERR, "autoload: $name -> $f\n");
                }
                $stmts = Packages::prune($exp->load($f));
                $extra = array_merge($extra, $stmts);
                Packages::classDecls($stmts, $declared);
                Packages::classRefs($stmts, $next);
            }
            $pending = $next;
        }
        foreach ($exp->files as $f) {
            if ($pk->isPackageFile($f)) {
                $this->packageFiles[$f] = true;
            }
        }
        return array_merge($extra, $ast);
    }

    /** @return string actual output file (.exe is appended for windows-x64) */
    public function build(string $file, string $output): string
    {
        if ($this->target === 'windows-x64' && !$this->shared && !str_ends_with(strtolower($output), '.exe')) {
            $output .= '.exe';
        }
        if ($this->target === 'web' && !preg_match('/\.(html|js)$/i', $output)) {
            $output .= '.html'; // + .js and .wasm next to it
        }
        if ($this->target === 'web') {
            @mkdir(dirname($output), 0777, true);
        }
        $c = $this->compileToC($file);
        $buildDir = getenv('PHPN_BUILD_DIR') ?: $this->cacheDir() . '/build';   // phpn playground: a per-job directory
        @mkdir($buildDir, 0777, true);
        $cFile = $buildDir . '/' . md5($file . microtime()) . '.c';
        if ($this->debug) {
            require_once __DIR__ . '/Tools/Debug.php';
            $cFile = (realpath(dirname($output)) ?: dirname($output)) . '/' . basename($output) . '.c';
            $c = \Phpn\Tools\Debug::finishC($c, $cFile);
        }
        $app = null;
        if ($this->target === 'web' && str_ends_with(strtolower($output), '.html') && !getenv('PHPN_WEB_NODE')) {
            $app = $this->webAppInfo($file);
            $this->webShell = $buildDir . '/' . md5($cFile) . '.shell.html';
            file_put_contents($this->webShell, $this->webShellHtml($app, $this->useUi));
        }
        // web: one link per stack-switching variant. A program that blocks gets a JSPI build and an ASYNCIFY one
        // ('auto'), and starts the JSPI one where the engine has it: a page (<name>.jspi.js/.wasm beside the
        // ASYNCIFY <name>.js/.wasm, a loader in the page) and a .js output (<name>.jspi.js and <name>.asyncify.js,
        // <name>.js is the loader). --jspi: JSPI only for a .js output, a page still falls back to ASYNCIFY
        $variants = [[null, $output]];
        $jsLoader = false;
        if ($this->target === 'web') {
            $mode = $this->webAsyncMode($c);
            $fallback = $mode === 'jspi' || $mode === 'auto' ? $this->webAsyncMode($c, false) : $mode;
            $variants = match (true) {
                ($mode !== 'jspi' && $mode !== 'auto') || $fallback === 'none' => [[$fallback, $output]],
                $app !== null => [['jspi', preg_replace('/\.html$/i', '.jspi.js', $output)], [$fallback, $output]],
                $mode === 'auto' && preg_match('/\.js$/i', $output) === 1 => [['jspi', preg_replace('/\.js$/i', '.jspi.js', $output)],
                    [$fallback, preg_replace('/\.js$/i', '.asyncify.js', $output)]],
                default => [['jspi', $output]],
            };
            $jsLoader = $app === null && count($variants) === 2;
        }
        try {
            foreach ($variants as [$mode, $out]) {
                $this->webAsync = $mode;
                $src = $c;
                // a program with destructors that never suspends (an ASYNCIFY build forced by PHPN_WEB_ASYNC): it gets
                // --spill-pointers as well, so that the GC sees the live wasm locals in the frames on the C stack (the
                // stale ones a __destruct check does not count, runtime/gc.c) instead of unwinding every local of every
                // frame, dead ones included. Not when it suspends: the spill code runs after the ASYNCIFY transform,
                // so a rewind runs each frame's stack allocation again and the stack would leak at every switch
                $spill = $mode !== null && ($mode !== 'asyncify'
                    || (str_contains($c, "phpn_main_top = PHPN_SP_NOW();") && !$this->webBlocks($c)));
                if ($spill) {
                    $src .= "\n/* the .wasm gets --spill-pointers (runtime/gc.c) */\nconst int phpn_web_spilled = 1;\n";
                }
                $objs = $this->runtimeObjects();
                $flags = $this->baseFlags();
                if (($appOpt = $this->webAppOptEnv() ?? $this->appOptLevel) !== null) {
                    $flags[1] = $appOpt;
                }
                if ($mode !== null) {
                    // the engine stack a PHP call of this program takes, with a margin (runtime/gen.c
                    // phpn_js_stack_check(); the largest measured: ~700 bytes at -O1 and above, a function with a
                    // try block and closures in V8's optimizing compiler, ~4 KB at -O0 in its baseline compiler)
                    $src .= "\nconst int phpn_web_call_bytes = " . ($flags[1] === '-O0' ? 6144 : 768) . ";\n";
                }
                file_put_contents($cFile, $src);
                if ($this->debug) {
                    $flags[] = '-g';
                }
                if (!is_dir(dirname($out))) {
                    @mkdir(dirname($out), 0777, true);   // -o dir/app.exe: create dir/ as the linker will not
                }
                $linkOpt = $this->webLinkOptEnv();
                if ($linkOpt !== null) {
                    // PHPN_WEB_LINK_OPT: the program's C and the link (wasm-opt) at different levels — two steps
                    $obj = "$cFile.o";
                    try {
                        $this->run(array_merge([$this->cc], $flags, ['-w', '-I', $this->root . '/runtime', '-c', $cFile, '-o', $obj]),
                            'C compilation failed (this is a phpn bug — please report it with the source file)');
                        $lflags = $flags;
                        $lflags[1] = $linkOpt;
                        $this->run(array_merge([$this->cc], $lflags, [$obj], $objs, ['-o', $out], $this->linkFlags()), 'link failed');
                    } finally {
                        @unlink($obj);
                    }
                } else {
                    $cmd = array_merge([$this->cc], $flags, ['-w', '-I', $this->root . '/runtime', $cFile], $objs,
                        ['-o', $out], $this->linkFlags());
                    $this->run($cmd, 'C compilation failed (this is a phpn bug — please report it with the source file)');
                }
                if ($spill) {
                    $this->webSpill(preg_replace('/\.(html|js)$/i', '.wasm', $out));
                }
            }
            if ($jsLoader) {
                $this->webJsLoader($output);
            } elseif (count($variants) === 2) {
                $this->webJspiLoader($output);
            }
            if ($app !== null && $this->useUi) {
                $this->writeWebApp($output, $app);
            }
            $this->copyWebView2Loader($output);
        } finally {
            if ($this->webShell !== null) {
                @unlink($this->webShell);
                $this->webShell = null;
            }
            if ($this->debug) {
                // kept for the debugger (generated helpers between PHP statements point at it)
            } elseif (!getenv('PHPN_KEEP_C')) {
                @unlink($cFile);
            } else {
                fwrite(STDERR, "phpn: C file kept: $cFile\n");
            }
        }
        return $output;
    }

    /**
     * Windows: a UI app with {webview} gets WebView2Loader.dll next to its .exe when there is one to copy
     * (PHPN_WEBVIEW2_LOADER_DLL, else <cache>/windows-x64/webview2/WebView2Loader.dll from tools/fetch-webview2.sh).
     * The app loads it at run time (runtime/ui_webview2.c); without it, web views are drawn as fallbacks.
     */
    private function copyWebView2Loader(string $output): void
    {
        if ($this->target !== 'windows-x64' || !$this->usesWebView) {
            return;
        }
        $dll = getenv('PHPN_WEBVIEW2_LOADER_DLL') ?: $this->cacheDir() . '/windows-x64/webview2/WebView2Loader.dll';
        if (is_file($dll)) {
            @copy($dll, dirname($output) . '/WebView2Loader.dll');
        } elseif (getenv('PHPN_VERBOSE')) {
            fwrite(STDERR, "phpn: no WebView2Loader.dll ($dll): {webview} is drawn as a fallback (tools/fetch-webview2.sh)\n");
        }
    }

    private function pcreDir(): ?string
    {
        if ($this->target === 'native') {
            return null;
        }
        $d = $this->cacheDir() . '/' . $this->target . '/pcre2';
        return is_file("$d/libpcre2-8.a") ? $d : null;
    }

    private function baseFlags(): array
    {
        $f = ['-std=gnu11', $this->optLevel];
        if ($this->isAndroid()) {
            $pcre = $this->pcreDir();
            $f = array_merge($f, ['-fno-emulated-tls'], $pcre ? ['-I', "$pcre/include", '-DPCRE2_STATIC'] : ['-DPHPN_NO_PCRE']);
            if ($this->shared) {
                $f = array_merge($f, ['-fPIC', '-DPHPN_LIB']);
            }
        } elseif ($this->target === 'web') {
            $pcre = $this->pcreDir();
            $f = array_merge($f, $pcre ? ['-I', "$pcre/include", '-DPCRE2_STATIC'] : ['-DPHPN_NO_PCRE']);
            if (getenv('PHPN_WEB_LONGJMP') !== 'js') {
                // setjmp/longjmp (PHP exceptions) with WebAssembly exception handling instead of emscripten's
                // JavaScript invoke_* trampolines: 3-10% faster without ASYNCIFY, ~20% with it in code that calls
                // through try blocks (every such call went through JavaScript), and JSPI cannot suspend through
                // JavaScript frames. PHPN_WEB_LONGJMP=js: the former trampolines for ASYNCIFY builds (browsers
                // without WebAssembly exception handling)
                $f[] = '-sSUPPORT_LONGJMP=wasm';
            }
            if ($this->webAsync === 'jspi') {
                $f[] = '-DPHPN_WEB_JSPI';
            }
        } elseif ($this->target === 'windows-x64') {
            $pcre = $this->pcreDir();
            $f = array_merge($f, $pcre ? ['-I', "$pcre/include", '-DPCRE2_STATIC'] : ['-DPHPN_NO_PCRE'], self::SECTION_FLAGS);
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $f = array_merge($f, $this->pkgConfig('--cflags'), self::SECTION_FLAGS);
        } else {
            $f = array_merge($f, self::SECTION_FLAGS);
        }
        return array_merge($f, $this->extraCflags);
    }

    /**
     * Native, Windows: every function and variable in its own section, so that the linker drops what the program cannot
     * reach (--gc-sections / -dead_strip). With phpn_func_table holding only the builtins a program can call by name
     * (CodeGen::$calledByName), a hello world is ~220 KB instead of ~1 MB.
     */
    private const SECTION_FLAGS = ['-ffunction-sections', '-fdata-sections'];

    /**
     * Native and Windows link flags that make the binary small: drop unreachable sections; strip the symbol table
     * (not for phpn debug, or with PHPN_STRIP=0, e.g. for perf); Linux: a position-dependent executable (-no-pie):
     * no run-time relocations for the runtime's pointer tables (~200 KB in a PIE) and direct addressing in the code
     */
    private function sizeLinkFlags(): array
    {
        $strip = !$this->debug && getenv('PHPN_STRIP') !== '0' ? ['-s'] : [];
        if ($this->target === 'windows-x64') {
            return array_merge(['-Wl,--gc-sections'], $strip);
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            return ['-Wl,-dead_strip'];
        }
        return array_merge(['-no-pie', '-Wl,--gc-sections'], $strip);
    }

    private function linkFlags(): array
    {
        if ($this->isAndroid()) {
            $pcre = $this->pcreDir();
            $libs = $pcre ? ["$pcre/libpcre2-8.a"] : [];
            foreach (array_keys($this->modules) as $m) {
                $libs = array_merge($libs, $this->moduleLibs($m));
            }
            if ($this->shared) {
                return array_merge(['-shared', '-Wl,-soname,libphpnapp.so'], $libs, ['-lm', '-llog']);
            }
            return array_merge(['-static'], $libs, ['-lm']);
        }
        if ($this->target === 'web') {
            $pcre = $this->pcreDir();
            $libs = $pcre ? ["$pcre/libpcre2-8.a"] : [];
            foreach (array_keys($this->modules) as $m) {
                $libs = array_merge($libs, $this->moduleLibs($m));
            }
            return array_merge($libs, $this->webLinkFlags());
        }
        if ($this->target === 'windows-x64') {
            $pcre = $this->pcreDir();
            $libs = $pcre ? ["$pcre/libpcre2-8.a"] : [];
            foreach (array_keys($this->modules) as $m) {
                $libs = array_merge($libs, $this->moduleLibs($m));
            }
            $sys = isset($this->modules['tls']) ? ['-lcrypt32', '-lbcrypt'] : [];
            return array_merge(['-static'], $this->sizeLinkFlags(), $libs, $sys, ['-lws2_32', '-lpthread', '-lm']);
        }
        $libs = array_merge(['-lm'], PHP_OS_FAMILY === 'Darwin' ? $this->pkgConfig('--libs') : ['-lpcre2-8']);
        foreach (array_keys($this->modules) as $m) {
            $libs = array_merge($libs, $this->moduleLibs($m));
        }
        return array_merge($this->sizeLinkFlags(), $libs);
    }

    /**
     * WebAssembly: the blocking PHP event loop is kept as is (ASYNCIFY: poll() sleeps with
     * emscripten_sleep, unwinding the wasm stack so the browser can run; generators are emscripten fibers;
     * the GC scans the wasm locals via emscripten_scan_registers). Programs that never block are linked without
     * ASYNCIFY, and --jspi uses JSPI instead (see $webAsync); both rely on webSpill() for the GC;
     * fonts are embedded, files live in memory (MEMFS), the database persists in IndexedDB (/data).
     */
    private function webLinkFlags(): array
    {
        $async = match ($this->webAsync ?? 'asyncify') {
            // (-sASYNCIFY_REMOVE=["sqlite3*"] would make SQLite 1.5x faster in ASYNCIFY builds, but an app with its
            // database in a file (examples/tasks) then traps at startup with "unreachable"; the bench's in-memory
            // database works)
            'asyncify' => array_merge(['-sASYNCIFY', '-sASYNCIFY_STACK_SIZE=65536'],
                getenv('PHPN_WEB_LONGJMP') === 'js' ? [] : ['-sSUPPORT_LONGJMP=wasm']),
            'jspi' => ['-sJSPI', '-sJSPI_EXPORTS=phpn_gen_jspi_start', '-sSUPPORT_LONGJMP=wasm'],
            default => ['-sSUPPORT_LONGJMP=wasm'],
        };
        $f = [...$async, '-sALLOW_MEMORY_GROWTH=1', '-sSTACK_SIZE=4194304',
            '-sEXIT_RUNTIME=1', '-sENVIRONMENT=web,node',
            '-sEXPORTED_RUNTIME_METHODS=FS', '-lidbfs.js', '--js-library', $this->root . '/runtime/web/stack.js',
            '--shell-file', $this->webShell ?? $this->root . '/runtime/web/shell.html', '--pre-js', $this->root . '/runtime/web/pre.js',
            '--pre-js', $this->root . '/runtime/web/ui_extras.js'];
        if ($this->webShell !== null && !getenv('PHPN_WEB_DEBUG') && ($this->webLinkOptEnv() ?? $this->webAppOptEnv() ?? $this->appOptLevel ?? $this->optLevel) !== '-O0') {
            // the page (.html) runs only in the browser: drop the node support code and minify the JS with
            // Closure Compiler (index.js 114 -> ~60 KB); not for phpn dev (-O0), where the link has to be fast
            $f[array_search('-sENVIRONMENT=web,node', $f, true)] = '-sENVIRONMENT=web';
            $f = array_merge($f, ['--closure', '1']);
        }
        if ($this->useUi) {
            foreach ($this->webFonts() as $font => $path) {
                $f = array_merge($f, ['--embed-file', "$path@/usr/share/fonts/truetype/dejavu/$font"]);
            }
        }
        if (getenv('PHPN_WEB_NODE')) {
            // tests: run under node with the host file system (no shell page, no IndexedDB)
            $f = array_merge(array_slice($f, 0, array_search('--shell-file', $f, true)), ['-sNODERAWFS=1', '-sENVIRONMENT=node']);
            $f = array_values(array_filter($f, fn ($x) => $x !== '-sENVIRONMENT=web,node' && $x !== '-lidbfs.js'));
        }
        if (getenv('PHPN_WEB_DEBUG')) {
            $f = array_merge($f, ['-g2', '-sASSERTIONS=2']);
        }
        return $f;
    }

    /**
     * web: when the program can block (UI loop, http()/WebSocket, generators and Fiber, and the eval() interpreter,
     * which can run generators) 'auto': a JSPI build and an ASYNCIFY one (emscripten fibers), the engine picks;
     * 'asyncify' alone with PHPN_WEB_JSPI=0 (or $jspi false: the fallback); otherwise 'none'.
     * --jspi / PHPN_WEB_ASYNC=jspi selects JSPI alone (a page still gets the fallback), PHPN_WEB_ASYNC=asyncify
     * forces ASYNCIFY.
     */
    private function webAsyncMode(string $c, bool $jspi = true): string
    {
        $env = strtolower((string)getenv('PHPN_WEB_ASYNC'));
        if ($jspi && ($this->webJspi || $env === 'jspi')) {
            return 'jspi';
        }
        if ($env === 'asyncify') {
            return 'asyncify';
        }
        if (!$this->webBlocks($c)) {
            return 'none';
        }
        return $jspi && getenv('PHPN_WEB_JSPI') !== '0' ? 'auto' : 'asyncify';
    }

    /** does the program switch stacks (a generator, a fiber, a blocking web call): it needs JSPI or ASYNCIFY */
    private function webBlocks(string $c): bool
    {
        // (the eval() interpreter runs generators made at run time)
        return $this->useUi || isset($this->modules['fetch_web']) || isset($this->modules['push_client']) || str_contains($c, 'phpn_gen_new(')
            || isset($this->modules['interp']) || isset($this->modules['fiber']);
    }

    /**
     * .js output with a JSPI and an ASYNCIFY build: <name>.js starts <name>.jspi.js where the engine has JSPI
     * (WebAssembly.Suspending: Chrome/Edge 137+, node 24+) and <name>.asyncify.js elsewhere — in node with
     * require(), in a page with a script tag next to its own, in a worker with importScripts().
     */
    private function webJsLoader(string $js): void
    {
        $base = preg_replace('/\.js$/i', '', basename($js));
        $jspi = json_encode("$base.jspi.js");
        $async = json_encode("$base.asyncify.js");
        file_put_contents($js, <<<JS
            // phpn: the JSPI build where the engine has JSPI, the ASYNCIFY build elsewhere
            (function () {
              var file = typeof WebAssembly === 'object' && typeof WebAssembly.Suspending === 'function'
                && typeof WebAssembly.promising === 'function' ? $jspi : $async;
              if (typeof process === 'object' && process.versions && process.versions.node && typeof require === 'function') {
                require(require('path').join(__dirname, file));
              } else if (typeof document === 'object' && document.currentScript) {
                var me = document.currentScript, s = document.createElement('script');
                s.src = new URL(file, me.src || location.href).href;
                me.parentNode.insertBefore(s, me.nextSibling);
              } else if (typeof importScripts === 'function') {
                importScripts(file);
              }
            })();

            JS);
    }

    /**
     * --jspi page: the emscripten script tag is replaced by a loader that starts <name>.jspi.js when the browser
     * has JSPI (WebAssembly.Suspending: Chrome/Edge 137+) and the ASYNCIFY build <name>.js otherwise.
     */
    private function webJspiLoader(string $page): void
    {
        $base = preg_replace('/\.html$/i', '', basename($page));
        $html = (string)file_get_contents($page);
        $re = '#<script\b[^>]*\bsrc=["\']?' . preg_quote($base, '#') . '\.js["\']?[^>]*>\s*</script>#i';
        $js = json_encode("$base.js");
        $jspi = json_encode("$base.jspi.js");
        $loader = "<script>(function () { var s = document.createElement('script');\n"
            . "  s.src = typeof WebAssembly === 'object' && typeof WebAssembly.Suspending === 'function' ? $jspi : $js;\n"
            . "  s.async = true; document.body.appendChild(s); })();</script>";
        $n = 0;
        $html = preg_replace_callback($re, fn () => $loader, $html, 1, $n);
        if ($n !== 1) {
            throw new CompileError("$page: the script tag of $base.js was not found (--jspi)");
        }
        file_put_contents($page, $html);
    }

    /**
     * web without ASYNCIFY: makes pointers held in wasm locals visible to the GC's conservative C stack scan.
     * WasmSpill adds i32 shadows of i64 locals (phpn values keep pointers in a 64-bit union) and names the stack
     * pointer, then Binaryen's --spill-pointers stores every i32 local that is live across a call into the
     * function's C stack frame before the call; the module is optimized again afterwards.
     */
    private function webSpill(string $wasm): void
    {
        $wasmOpt = dirname(realpath($this->cc) ?: $this->cc, 2) . '/bin/wasm-opt';
        if (!is_file($wasmOpt)) {
            $wasmOpt = trim((string)shell_exec('command -v wasm-opt 2>/dev/null')) ?: throw new CompileError('wasm-opt (Binaryen) not found next to emcc');
        }
        $tmp = $wasm . '.spill.wasm';
        try {
            file_put_contents($tmp, WasmSpill::prepare((string)file_get_contents($wasm)));
        } catch (\RuntimeException $e) {
            throw new CompileError("$wasm: " . $e->getMessage() . ' (set PHPN_WEB_ASYNC=asyncify to build without --spill-pointers)');
        }
        $opt = $this->webLinkOptEnv() ?? $this->webAppOptEnv() ?? $this->appOptLevel ?? $this->optLevel;
        $features = ['--mvp-features', '--enable-bulk-memory', '--enable-bulk-memory-opt', '--enable-call-indirect-overlong',
            '--enable-multivalue', '--enable-mutable-globals', '--enable-nontrapping-float-to-int', '--enable-reference-types',
            '--enable-sign-ext', '--enable-exception-handling'];
        $cmd = array_merge([$wasmOpt, $tmp, '--spill-pointers'], $opt === '-O0' ? [] : [$opt === '-O1' ? '-O1' : $opt],
            getenv('PHPN_WEB_DEBUG') ? ['-g'] : [], $features, ['-o', $wasm]);
        try {
            $this->run($cmd, 'wasm-opt --spill-pointers failed');
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Fonts embedded into a web UI app (name in /usr/share/fonts/truetype/dejavu => file). The DejaVu subsets
     * (runtime/web/*-subset.ttf, made by tools/subset-fonts.sh: Latin, Greek, Cyrillic, punctuation, currency,
     * arrows, math, shapes — about 410 KB instead of 1.47 MB) unless the program, its templates or the project's
     * files (lang/*.json…) use a character that only the full fonts have; PHPN_WEB_FONTS=full forces the full ones.
     * @return array<string, string>
     */
    private function webFonts(): array
    {
        $web = $this->root . '/runtime/web';
        $names = ['DejaVuSans.ttf', 'DejaVuSans-Bold.ttf'];
        $fullFonts = [];
        foreach ($names as $font) {
            $fullFonts[$font] = is_file("/usr/share/fonts/truetype/dejavu/$font") ? "/usr/share/fonts/truetype/dejavu/$font" : "$web/$font";
        }
        $subset = [];
        foreach ($names as $font) {
            $subset[$font] = $web . '/' . str_replace('.ttf', '-subset.ttf', $font);
        }
        if (getenv('PHPN_WEB_FONTS') === 'full' || in_array(false, array_map('is_file', $subset), true)) {
            return $fullFonts;
        }
        $text = implode("\n", $this->sources);
        $root = $this->projectRoot;
        if ($root !== null && (is_file("$root/phpn.json") || is_dir("$root/views"))) {
            $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                fn (\SplFileInfo $f) => !str_starts_with($f->getFilename(), '.') && $f->getFilename() !== 'node_modules'
                    && ($f->isDir() || (preg_match('/\.(php|tpl|json|ini|txt|csv)$/i', $f->getFilename()) && $f->getSize() < 4 << 20))));
            foreach ($it as $file) {
                $text .= "\n" . (string)@file_get_contents($file->getPathname());
            }
        }
        $used = [];
        if (preg_match_all('/[^\x00-\x7F]/u', $text, $m)) {
            foreach (array_unique($m[0]) as $ch) {
                $used[mb_ord($ch)] = true;
            }
        }
        if (preg_match_all('/\\\\u\{([0-9a-fA-F]{1,6})\}/', $text, $m)) { // "\u{2713}"
            foreach ($m[1] as $hex) {
                $used[hexdec($hex)] = true;
            }
        }
        if ($used === []) {
            return $subset;
        }
        $have = self::fontCodepoints($subset[$names[0]]);
        $all = self::fontCodepoints($fullFonts[$names[0]]);
        $missing = array_keys(array_diff_key(array_intersect_key($used, $all), $have));
        if ($missing === []) {
            return $subset;
        }
        sort($missing);
        $list = implode(' ', array_map(fn (int $c) => sprintf('U+%04X %s', $c, mb_chr($c)), array_slice($missing, 0, 8)));
        fwrite(STDERR, "phpn: web: embedding the full fonts (+1.1 MB), these characters are not in the subset: $list"
            . (count($missing) > 8 ? ' …' : '') . "\n");
        return $fullFonts;
    }

    /**
     * Code points mapped by a TrueType font (its Unicode cmap: format 4 or 12)
     * @return array<int, true>
     */
    public static function fontCodepoints(string $file): array
    {
        $d = (string)@file_get_contents($file);
        $u16 = fn (int $o) => strlen($d) >= $o + 2 ? unpack('n', $d, $o)[1] : 0;
        $u32 = fn (int $o) => strlen($d) >= $o + 4 ? unpack('N', $d, $o)[1] : 0;
        $cmap = null;
        for ($i = 0, $n = $u16(4); $i < $n; $i++) {
            if (substr($d, 12 + 16 * $i, 4) === 'cmap') {
                $cmap = $u32(12 + 16 * $i + 8);
            }
        }
        $best = null;
        for ($i = 0, $n = $cmap === null ? 0 : $u16($cmap + 2); $i < $n; $i++) {
            $rec = $cmap + 4 + 8 * $i;
            [$platform, $enc, $off] = [$u16($rec), $u16($rec + 2), $cmap + $u32($rec + 4)];
            $format = $u16($off);
            if (($platform === 0 || ($platform === 3 && ($enc === 1 || $enc === 10))) && ($format === 4 || $format === 12)
                && ($best === null || ($format === 12 && $u16($best) === 4))) {
                $best = $off;
            }
        }
        $cps = [];
        if ($best !== null && $u16($best) === 12) {
            for ($i = 0, $n = $u32($best + 12); $i < $n; $i++) {
                $g = $best + 16 + 12 * $i;
                for ($c = $u32($g), $end = min($u32($g + 4), 0x10FFFF), $gid = $u32($g + 8); $c <= $end; $c++, $gid++) {
                    if ($gid !== 0) {
                        $cps[$c] = true;
                    }
                }
            }
        } elseif ($best !== null) {
            $segs = intdiv($u16($best + 6), 2);
            $ends = $best + 14;
            $starts = $ends + 2 * $segs + 2;
            $deltas = $starts + 2 * $segs;
            $ranges = $deltas + 2 * $segs;
            for ($s = 0; $s < $segs; $s++) {
                [$start, $end, $delta, $ro] = [$u16($starts + 2 * $s), $u16($ends + 2 * $s), $u16($deltas + 2 * $s), $u16($ranges + 2 * $s)];
                for ($c = $start; $c <= $end && $c !== 0xFFFF; $c++) {
                    $gid = $ro === 0 ? $c + $delta : $u16($ranges + 2 * $s + $ro + 2 * ($c - $start));
                    if ($ro !== 0 && $gid !== 0) {
                        $gid += $delta;
                    }
                    if (($gid & 0xFFFF) !== 0) {
                        $cps[$c] = true;
                    }
                }
            }
        }
        return $cps;
    }

    /**
     * Web app metadata, read from the sources without compiling: the window title (new App('Tasks') /
     * new App(title: 'Tasks')), the theme colors (Theme(primary: '#7C3AED', bg: …)) and the icon.
     * @return array{title: string, short: string, theme: string, bg: string, icon: ?string}
     */
    private function webAppInfo(string $file): array
    {
        $src = (string)@file_get_contents($file);
        $dir = dirname(realpath($file) ?: $file);
        $project = $dir;
        while (!is_file("$project/phpn.json") && dirname($project) !== $project) {
            $project = dirname($project);
        }
        if (!is_file("$project/phpn.json")) {
            $project = $dir;
        }
        if (preg_match('/\bnew\s+[\w\\\\]*\bApp\s*\(\s*(?:title\s*:\s*)?([\'"])((?:\\\\.|(?!\1).)+)\1/s', $src, $m)) {
            $title = stripslashes($m[2]);
        } else {
            $base = basename($file) === 'main.php' ? basename($project) : preg_replace('/\.php$/', '', basename($file));
            $title = ucfirst(str_replace(['-', '_'], ' ', $base));
        }
        $color = function (string $key, string $default) use ($src): string {
            if (!preg_match('/[\'"]?\b' . $key . '\b[\'"]?\s*(?::|=>)\s*[\'"]#([0-9a-f]{6}|[0-9a-f]{3})[\'"]/i', $src, $m)) {
                return $default;
            }
            $h = strlen($m[1]) === 3 ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : $m[1];
            return '#' . strtoupper($h);
        };
        $json = is_file("$project/phpn.json") ? json_decode((string)file_get_contents("$project/phpn.json"), true) : null;
        $icon = $this->webIcon;
        if ($icon === null && is_array($json) && is_string($json['icon'] ?? null)) {
            $icon = str_starts_with($json['icon'], '/') ? $json['icon'] : "$project/{$json['icon']}";
        }
        if ($icon === null && is_file("$project/icon.png")) {
            $icon = "$project/icon.png";
        }
        if ($icon !== null && !is_file($icon)) {
            throw new CompileError("icon not found: $icon");
        }
        return [
            'title' => $title,
            'short' => mb_strlen($title) <= 12 ? $title : mb_substr(preg_split('/[\s—–-]+/u', $title)[0], 0, 12),
            'theme' => $color('primary', '#4F46E5'), // Theme::LIGHT defaults
            'bg' => $color('bg', '#F3F4F8'),
            'icon' => $icon,
        ];
    }

    /** runtime/web/shell.html for this app: its title and, for UI apps, the PWA tags (manifest, icons, service worker) */
    private function webShellHtml(array $app, bool $pwa): string
    {
        $html = (string)file_get_contents($this->root . '/runtime/web/shell.html');
        if (!$pwa) {
            $html = preg_replace('/[ \t]*<!-- phpn:pwa -->.*?<!-- \/phpn:pwa -->\n?/s', '', $html);
        }
        $esc = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return strtr($html, ['%PHPN_TITLE%' => $esc($app['title']), '%PHPN_THEME%' => $esc($app['theme'])]);
    }

    /**
     * Installable web app (PWA) next to the page: manifest.webmanifest, icons and sw.js — a service worker that
     * caches the page, .js, .wasm, manifest and icons (cache-first), so the app starts offline. The cache name
     * contains a hash of those files: a new build installs a new cache and the old one is deleted.
     */
    private function writeWebApp(string $output, array $app): void
    {
        $dir = dirname($output);
        $page = basename($output);
        $base = preg_replace('/\.html$/i', '', $page);
        $icons = $this->webIcons($dir, $app);
        $manifest = [
            'name' => $app['title'],
            'short_name' => $app['short'],
            'start_url' => $page === 'index.html' ? './' : "./$page",
            'scope' => './',
            'display' => 'standalone',
            'background_color' => $app['bg'],
            'theme_color' => $app['theme'],
            'icons' => $icons,
        ];
        file_put_contents("$dir/manifest.webmanifest", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $files = [$page, "$base.js", "$base.wasm", "$base.data", "$base.jspi.js", "$base.jspi.wasm", 'manifest.webmanifest', 'apple-touch-icon.png'];
        foreach ($icons as $i) {
            $files[] = $i['src'];
        }
        $files = array_values(array_filter(array_unique($files), fn ($f) => is_file("$dir/$f")));
        $hash = md5(implode('', array_map(fn ($f) => $f . md5_file("$dir/$f"), $files)));
        if ($page === 'index.html') {
            $files[] = './';
        }
        $sw = strtr((string)file_get_contents($this->root . '/runtime/web/sw.js'), [
            '%PHPN_VERSION%' => substr($hash, 0, 12),
            '%PHPN_FILES%' => json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            '%PHPN_NAME%' => json_encode($app['title'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), // notification title fallback
        ]);
        file_put_contents("$dir/sw.js", $sw);
    }

    /**
     * icon-192.png, icon-512.png (+ icon-maskable-512.png when generated) for the manifest, apple-touch-icon.png (180).
     * From the app's icon (scaled, center-cropped to a square) or, without one, generated: the first letter of
     * the title on the theme color. Without GD the icon (or phpn's default) is copied as it is.
     * @return list<array{src: string, sizes: string, type: string, purpose?: string}>
     */
    private function webIcons(string $dir, array $app): array
    {
        $src = $app['icon'];
        if (!function_exists('imagecreatetruecolor')) {
            $src ??= $this->root . '/runtime/android/icon.png';
            [$w, $h, $type] = @getimagesize($src) ?: [0, 0, 0];
            if ($type !== IMAGETYPE_PNG) {
                throw new CompileError("icon must be a PNG file (no GD to convert it): $src");
            }
            copy($src, "$dir/icon-192.png");
            copy($src, "$dir/apple-touch-icon.png");
            return [['src' => 'icon-192.png', 'sizes' => "{$w}x{$h}", 'type' => 'image/png']];
        }
        $save = function ($img, int $size, string $name) use ($dir): void {
            $out = imagecreatetruecolor($size, $size);
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            $sw = imagesx($img);
            $sh = imagesy($img);
            $side = min($sw, $sh);
            imagecopyresampled($out, $img, 0, 0, intdiv($sw - $side, 2), intdiv($sh - $side, 2), $size, $size, $side, $side);
            imagepng($out, "$dir/$name", 9);
        };
        $icons = [];
        if ($src !== null) {
            $img = @imagecreatefromstring((string)file_get_contents($src));
            if ($img === false) {
                throw new CompileError("icon is not an image (PNG, JPEG, WebP): $src");
            }
            imagealphablending($img, false);
            imagesavealpha($img, true);
            foreach ([192, 512] as $s) {
                $save($img, $s, "icon-$s.png");
                $icons[] = ['src' => "icon-$s.png", 'sizes' => "{$s}x$s", 'type' => 'image/png'];
            }
            $save($img, 180, 'apple-touch-icon.png');
            return $icons;
        }
        $font = $this->root . '/runtime/web/DejaVuSans-Bold.ttf';
        $letter = mb_strtoupper(mb_substr(trim($app['title']) ?: 'P', 0, 1));
        $rgb = sscanf($app['theme'], '#%02x%02x%02x');
        $make = function (bool $rounded) use ($font, $letter, $rgb) {
            $n = 2048; // drawn 4x and scaled down: smooth corners
            $img = imagecreatetruecolor($n, $n);
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
            $bg = imagecolorallocate($img, ...$rgb);
            imagefilledrectangle($img, 0, 0, $n - 1, $n - 1, $rounded ? $clear : $bg);
            if ($rounded) {
                $r = (int)($n * 0.22);
                imagefilledrectangle($img, $r, 0, $n - 1 - $r, $n - 1, $bg);
                imagefilledrectangle($img, 0, $r, $n - 1, $n - 1 - $r, $bg);
                foreach ([[$r, $r], [$n - 1 - $r, $r], [$r, $n - 1 - $r], [$n - 1 - $r, $n - 1 - $r]] as [$cx, $cy]) {
                    imagefilledellipse($img, $cx, $cy, 2 * $r, 2 * $r, $bg);
                }
            }
            imagealphablending($img, true);
            $size = $n * ($rounded ? 0.40 : 0.32); // maskable: inside the 80% safe zone
            $b = imagettfbbox($size, 0, $font, $letter);
            $x = (int)(($n - ($b[2] - $b[0])) / 2 - $b[0]);
            $y = (int)(($n - ($b[1] - $b[7])) / 2 - $b[7]);
            imagettftext($img, $size, 0, $x, $y, imagecolorallocate($img, 255, 255, 255), $font, $letter);
            return $img;
        };
        $img = $make(true);
        foreach ([192, 512] as $s) {
            $save($img, $s, "icon-$s.png");
            $icons[] = ['src' => "icon-$s.png", 'sizes' => "{$s}x$s", 'type' => 'image/png'];
        }
        $full = $make(false); // iOS rounds the corners itself and fills transparent ones with black
        $save($full, 512, 'icon-maskable-512.png');
        $save($full, 180, 'apple-touch-icon.png');
        $icons[] = ['src' => 'icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
        return $icons;
    }

    /** macOS (Homebrew): PCRE2 paths via pkg-config */
    private function pkgConfig(string $what): array
    {
        $out = trim((string)@shell_exec('pkg-config ' . $what . ' libpcre2-8 2>/dev/null'));
        if ($out !== '') {
            return preg_split('/\s+/', $out);
        }
        return $what === '--libs' ? ['-lpcre2-8'] : [];
    }

    /**
     * web, for test runs (tests/run.php sets them): PHPN_WEB_APP_OPT — the optimization level of the program's
     * generated C (the cached runtime objects keep their level), PHPN_WEB_LINK_OPT — the level of the link step
     * (Binaryen's wasm-opt, also for --spill-pointers). Unset: both follow -O (release builds: -O3).
     */
    private function webAppOptEnv(): ?string
    {
        return $this->webOptEnv('PHPN_WEB_APP_OPT');
    }

    private function webLinkOptEnv(): ?string
    {
        return $this->webOptEnv('PHPN_WEB_LINK_OPT');
    }

    private function webOptEnv(string $name): ?string
    {
        $v = getenv($name);
        if ($this->target !== 'web' || $v === false || $v === '') {
            return null;
        }
        if (!preg_match('/^-O[0-3sz]$/', $v)) {
            throw new CompileError("$name: expected -O0, -O1, -O2, -O3, -Os or -Oz, got $v");
        }
        return $v;
    }

    private function cacheDir(): string
    {
        return getenv('PHPN_CACHE') ?: (getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache') . '/phpn';
    }

    /**
     * Compiles the runtime files once and caches them: every object on its own (<cache>/runtime-<hash>/<name>.o),
     * keyed by its source, the runtime headers, the compiler, the target and the flags — so programs with different
     * modules share the objects they have in common. Parallel builds (tests/run.php -j) wait for each other on a
     * lock instead of compiling the same object twice.
     */
    private function runtimeObjects(): array
    {
        $sources = array_values(array_filter(glob($this->root . '/runtime/*.c'),
            fn ($f) => !str_starts_with(basename($f), 'ui_') && !str_starts_with(basename($f), 'mod_')));
        foreach (array_keys($this->modules) as $m) {
            foreach ($this->moduleC($m) as $c) {
                $sources[] = $this->root . '/runtime/' . $c;
            }
        }
        if ($this->shared && $this->isAndroid() && !(isset($this->modules['ui']) && $this->uiBackendName() === 'android')) {
            $sources[] = $this->root . '/runtime/android/jni_glue.c';
        }
        sort($sources);
        $headers = glob($this->root . '/runtime/*.h');
        sort($headers);
        $common = array_merge(array_map('md5_file', $headers), [$this->cc, $this->target], $this->baseFlags());
        $objs = [];
        foreach ($sources as $src) {
            $key = array_merge([md5_file($src)], $common, $this->srcCflags($src));
            // generated data headers (runtime/intl/*.h) are part of the object they are included in
            if (str_contains($src, '/mod_intl') && preg_match_all('/#include "(intl\/\w+\.h)"/', (string)file_get_contents($src), $hm)) {
                foreach ($hm[1] as $h) {
                    $key[] = md5_file($this->root . '/runtime/' . $h);
                }
            }
            $dir = $this->cacheDir() . '/runtime-' . md5(implode('|', $key));
            $obj = $dir . '/' . pathinfo($src, PATHINFO_FILENAME) . '.o';
            $objs[] = $obj;
            if (is_file($obj)) {
                @touch($obj); // in use (CI keeps only the objects its builds touched)
                continue;
            }
            @mkdir($dir, 0777, true);
            $lock = fopen("$obj.lock", 'c');
            if ($lock !== false) {
                flock($lock, LOCK_EX);
            }
            try {
                if (!is_file($obj)) { // another build may have made it while this one waited
                    $tmp = $obj . '.' . getmypid() . '.tmp';
                    $this->run(array_merge([$this->cc], $this->baseFlags(), $this->srcCflags($src), ['-Wall', '-I', $this->root . '/runtime', '-c', $src, '-o', $tmp]),
                        'runtime compilation failed');
                    rename($tmp, $obj);
                }
            } finally {
                if ($lock !== false) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }
        return $objs;
    }

    /**
     * Android app: .apk (ready to install) or .aab (App Bundle for Google Play).
     * ABI: the current target if it is an Android one (setTarget('android-x86_64') -> lib/x86_64, for emulators),
     * otherwise android-arm64 (lib/arm64-v8a).
     * $opt: package, icon (PNG), versionCode, versionName, permissions (string[]),
     *       keystore, alias (release signing; passwords in the PHPN_KS_PASS / PHPN_KEY_PASS environment variables),
     *       dev (phpn dev --target android: ['build' => id, 'port' => int, 'hosts' => string[], 'payload' => copy of the
     *            app library] — the APK starts the app through runtime/android/dev_loader.c, which swaps in new builds)
     */
    public function buildApk(string $file, string $output, string $appName, array $opt = []): void
    {
        $package = $opt['package'] ?? 'uz.phpn.app';
        if (!preg_match('/^[a-zA-Z][\w]*(\.[a-zA-Z][\w]*)+$/', $package)) {
            throw new CompileError("invalid package name: $package (e.g. com.example.myapp)");
        }
        $aab = str_ends_with(strtolower($output), '.aab');
        $dev = $opt['dev'] ?? null;
        if ($dev !== null && $aab) {
            throw new CompileError('a dev build is an .apk');
        }
        $this->setTarget($this->isAndroid() ? $this->target : 'android-arm64');
        $this->shared = true;
        $abi = self::ANDROID_TARGETS[$this->target]['abi'];
        $sdk = $this->sdk();
        $bt = glob("$sdk/build-tools/*");
        rsort($bt);
        $bt = $bt[0] ?? throw new CompileError("Android SDK build-tools not found ($sdk)");
        $plat = glob("$sdk/platforms/android-*/android.jar");
        rsort($plat);
        $androidJar = $plat[0] ?? throw new CompileError("Android SDK platform not found ($sdk)");
        $icon = $opt['icon'] ?? $this->root . '/runtime/android/icon.png';
        if (!is_file($icon) || @getimagesize($icon)[2] !== IMAGETYPE_PNG) {
            throw new CompileError("icon must be a PNG file: $icon");
        }

        $work = $this->cacheDir() . '/apk-' . md5($file . microtime());
        @mkdir("$work/lib/$abi", 0777, true);
        @mkdir("$work/classes", 0777, true);
        @mkdir("$work/java", 0777, true);
        @mkdir("$work/res/mipmap-xxxhdpi", 0777, true);
        @mkdir("$work/flat", 0777, true);
        try {
            $this->build($file, "$work/lib/$abi/libphpnapp.so");

            $tpl = $this->root . '/runtime/android';
            // UI app: NativeActivity without Java code (ui_android.c); otherwise a Java Activity + JNI for console
            $native = isset($this->modules['ui']) && $this->uiBackendName() === 'android';
            // push_subscribe() in a UI app: the UnifiedPush receiver (runtime/android/push/*.java) goes into classes.dex
            $push = $native && isset($this->modules['push_client']);
            // {webview} / {video}: the platform view helper (runtime/android/pview/*.java) goes into classes.dex
            $pview = $native && isset($this->modules['pview']);
            $hasDex = !$native || $push || $pview;
            // permissions: INTERNET is added automatically if network modules are used
            $perms = $opt['permissions'] ?? [];
            if ($dev !== null) {
                if (!$native) {
                    throw new CompileError('phpn dev --target android: hot reload needs a UI app (Phpn\\App); '
                        . "run console programs with: phpn run --target {$this->target} " . basename($file));
                }
                $this->buildDevLoader($dev, "$work/lib/$abi/libphpndev.so");
                if (isset($dev['payload'])) {
                    copy("$work/lib/$abi/libphpnapp.so", $dev['payload']);
                }
                $perms[] = 'INTERNET'; // the loader polls the dev server
            }
            if ($pview || array_intersect(array_keys($this->modules), ['net', 'http', 'curl', 'pdo_pgsql', 'pdo_mysql'])) {
                array_push($perms, 'INTERNET', 'ACCESS_NETWORK_STATE');
            }
            if (isset($this->modules['notify']) || $push) {
                $perms[] = 'POST_NOTIFICATIONS'; // notify(), push notifications: asked for at runtime on Android 13+
            }
            $permXml = '';
            foreach (array_unique($perms) as $perm) {
                $perm = str_contains($perm, '.') ? $perm : "android.permission.$perm";
                $permXml .= '    <uses-permission android:name="' . htmlspecialchars($perm, ENT_QUOTES) . "\" />\n";
            }
            $manifest = str_replace(['{{PACKAGE}}', '{{LABEL}}', '{{VCODE}}', '{{VNAME}}', "{{PERMS}}\n"],
                [$package, htmlspecialchars($appName, ENT_QUOTES), (string)(int)($opt['versionCode'] ?? 1),
                    htmlspecialchars((string)($opt['versionName'] ?? '1.0'), ENT_QUOTES), $permXml],
                file_get_contents($native ? "$tpl/AndroidManifest-native.xml" : "$tpl/AndroidManifest.xml"));
            if ($dev !== null) {
                $manifest = str_replace('android:value="phpnapp"', 'android:value="phpndev"', $manifest);
            }
            if ($push) {
                $manifest = self::pushManifest($manifest);
            }
            if ($pview) {
                $manifest = str_replace('android:hasCode="false"', 'android:hasCode="true"', $manifest);
            }
            file_put_contents("$work/AndroidManifest.xml", $manifest);
            copy($icon, "$work/res/mipmap-xxxhdpi/ic_launcher.png");
            $this->run(["$bt/aapt2", 'compile', '-o', "$work/flat", "$work/res/mipmap-xxxhdpi/ic_launcher.png"], 'aapt2 compile failed');
            $this->run(array_merge(["$bt/aapt2", 'link', '-o', "$work/base.apk", '-I', $androidJar, '--manifest', "$work/AndroidManifest.xml",
                '--min-sdk-version', '24', '--target-sdk-version', (string)(int)($opt['targetSdk'] ?? 34)], $aab ? ['--proto-format'] : [], glob("$work/flat/*.flat")),
                'aapt2 link failed');
            if ($hasDex) {
                $java = array_merge($push ? glob("$tpl/push/*.java") : [], $pview ? glob("$tpl/pview/*.java") : []);
                if (!$native) {
                    $javaDir = "$work/java/" . str_replace('.', '/', $package);
                    @mkdir($javaDir, 0777, true);
                    file_put_contents("$javaDir/MainActivity.java", str_replace('{{PACKAGE}}', $package, file_get_contents("$tpl/MainActivity.java")));
                    $java[] = "$javaDir/MainActivity.java";
                }
                $this->run(array_merge(['javac', '--release', '8', '-nowarn', '-classpath', $androidJar, '-d', "$work/classes"], $java), 'javac failed');
                $classes = [];
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$work/classes", \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if (str_ends_with($f->getPathname(), '.class')) {
                        $classes[] = $f->getPathname();
                    }
                }
                sort($classes);
                $this->run(array_merge(["$bt/d8", '--min-api', '24', '--lib', $androidJar, '--output', $work], $classes), 'd8 failed');
            }
            [$ks, $alias, $ksPass, $keyPass] = $this->signingKey($opt);
            if ($aab) {
                // App Bundle module: manifest/, dex/, lib/, res/, resources.pb
                $mod = "$work/module";
                @mkdir("$mod/manifest", 0777, true);
                $this->run(['unzip', '-q', '-o', "$work/base.apk", '-d', $mod], 'unzip failed');
                rename("$mod/AndroidManifest.xml", "$mod/manifest/AndroidManifest.xml");
                if ($hasDex) {
                    @mkdir("$mod/dex");
                    rename("$work/classes.dex", "$mod/dex/classes.dex");
                }
                @mkdir("$mod/lib/$abi", 0777, true);
                copy("$work/lib/$abi/libphpnapp.so", "$mod/lib/$abi/libphpnapp.so");
                $this->run(['bash', '-c', 'cd ' . escapeshellarg($mod) . ' && zip -q -r ../base.zip .'], 'zip failed');
                @unlink($output);
                $this->run(['java', '-jar', $this->bundletool(), 'build-bundle', '--modules=' . "$work/base.zip", '--output=' . $output],
                    'bundletool build-bundle failed');
                $this->run(['jarsigner', '-keystore', $ks, '-storepass:env', 'PHPN_KS_PASS', '-keypass:env', 'PHPN_KEY_PASS',
                    '-sigalg', 'SHA256withRSA', '-digestalg', 'SHA-256', $output, $alias], 'jarsigner failed', $ksPass, $keyPass);
                return;
            }
            if ($hasDex) {
                $this->run(['bash', '-c', 'cd ' . escapeshellarg($work) . ' && zip -q base.apk classes.dex'], 'zip failed');
            }
            $this->run(['bash', '-c', 'cd ' . escapeshellarg($work) . " && zip -q -0 base.apk lib/$abi/libphpnapp.so"
                . ($dev !== null ? " lib/$abi/libphpndev.so" : '')], 'zip failed');
            $this->run(["$bt/zipalign", '-f', '-p', '4', "$work/base.apk", "$work/aligned.apk"], 'zipalign failed');
            $this->run(["$bt/apksigner", 'sign', '--ks', $ks, '--ks-key-alias', $alias, '--ks-pass', 'env:PHPN_KS_PASS',
                '--key-pass', 'env:PHPN_KEY_PASS', '--out', $output, "$work/aligned.apk"], 'apksigner failed', $ksPass, $keyPass);
        } finally {
            if (!getenv('PHPN_KEEP_C')) {
                exec('rm -rf ' . escapeshellarg($work));
            }
        }
    }

    /**
     * NativeActivity manifest of an app that receives pushes: code (classes.dex with phpn.push.PushReceiver), the
     * UnifiedPush connector broadcasts it receives, and the distributor query (package visibility, Android 11+)
     */
    private static function pushManifest(string $manifest): string
    {
        $receiver = "\n        <!-- push_subscribe(): UnifiedPush (runtime/android/push/PushReceiver.java) -->\n"
            . "        <receiver android:name=\"phpn.push.PushReceiver\" android:exported=\"true\" android:enabled=\"true\">\n"
            . "            <intent-filter>\n";
        foreach (['MESSAGE', 'UNREGISTERED', 'NEW_ENDPOINT', 'REGISTRATION_FAILED'] as $a) {
            $receiver .= "                <action android:name=\"org.unifiedpush.android.connector.$a\" />\n";
        }
        $receiver .= "            </intent-filter>\n        </receiver>";
        $manifest = preg_replace('/android:hasCode="false">/', 'android:hasCode="true">' . $receiver, $manifest, 1);
        return preg_replace('/(\n\s*<application\b)/', "\n    <queries>\n        <intent><action android:name=\"org.unifiedpush.android.distributor.REGISTER\" /></intent>\n    </queries>$1", $manifest, 1);
    }

    /** phpn dev --target android: the hot reload host library (runtime/android/dev_loader.c) */
    private function buildDevLoader(array $dev, string $out): void
    {
        $build = (string)($dev['build'] ?? 'dev-1');
        if (!preg_match('/^[A-Za-z0-9]+-[A-Za-z0-9]+$/', $build)) {
            throw new CompileError("invalid dev build id: $build");
        }
        $hosts = implode(',', array_map(fn ($h) => preg_replace('/[^A-Za-z0-9.:\-]/', '', (string)$h), $dev['hosts'] ?? ['127.0.0.1', '10.0.2.2']));
        $this->run([$this->cc, '-std=gnu11', '-O2', '-fPIC', '-shared', '-Wall', '-Werror',
            '-DPHPN_DEV_PORT=' . (int)($dev['port'] ?? 8100), '-DPHPN_DEV_HOSTS="' . $hosts . '"', '-DPHPN_DEV_BUILD="' . $build . '"',
            $this->root . '/runtime/android/dev_loader.c', '-o', $out, '-Wl,-soname,libphpndev.so', '-landroid', '-llog', '-ldl'],
            'dev loader compilation failed');
    }

    /** iOS: modules whose library ships with the iOS SDK (linked as -l<name>, no prebuilt library needed) */
    private const IOS_SYSTEM_LIBS = ['pdo_sqlite' => 'sqlite3'];

    /** iOS SDK -> cache directory of prebuilt libraries (PHPN_TARGET=ios|ios-simulator tools/build-*.sh) */
    private const IOS_SDKS = ['iphoneos' => 'ios', 'iphonesimulator' => 'ios-simulator'];

    /**
     * iOS app (EXPERIMENTAL, not yet tested on a real device or simulator): writes an Xcode-ready folder —
     * the generated C (compiled with -DPHPN_LIB: entry point phpn_app_main), the runtime sources, the UIKit host
     * (runtime/ios/main.m) and UI layer (runtime/ui_ios.m), fonts, the app icon, Info.plist and an XcodeGen spec
     * (project.yml). It only writes files, so it runs on any OS; building needs macOS + Xcode (+ xcodegen).
     * $opt: name (display name), bundleId, icon (PNG), versionName, versionCode
     * @return string[] written files (relative to $outDir, sorted)
     */
    public function exportIos(string $file, string $outDir, array $opt = []): array
    {
        $display = trim((string)($opt['name'] ?? '')) ?: 'App';
        $target = preg_replace('/[^A-Za-z0-9]/', '', $display);
        if ($target === '' || ctype_digit($target[0])) {
            $target = 'App' . $target;
        }
        $bundleId = $opt['bundleId'] ?? 'com.example.' . strtolower($target);
        if (!preg_match('/^[A-Za-z][A-Za-z0-9-]*(\.[A-Za-z0-9-]+)+$/', $bundleId)) {
            throw new CompileError("invalid bundle id: $bundleId (e.g. com.example.myapp)");
        }
        $icon = $opt['icon'] ?? $this->root . '/runtime/android/icon.png';
        if (!is_file($icon) || @getimagesize($icon)[2] !== IMAGETYPE_PNG) {
            throw new CompileError("icon must be a PNG file: $icon");
        }
        $versionName = (string)($opt['versionName'] ?? '1.0');
        $versionCode = (string)(int)($opt['versionCode'] ?? 1);
        // Apple Developer team (10 characters, e.g. from Xcode > Settings > Accounts) for code signing on devices
        $team = isset($opt['team']) ? strtoupper(trim((string)$opt['team'])) : null;
        if ($team !== null && !preg_match('/^[A-Z0-9]{10}$/', $team)) {
            throw new CompileError("invalid team id: {$opt['team']} (10 letters/digits, e.g. AB12CD34EF)");
        }

        $this->target = 'ios';
        $this->shared = false;
        $c = $this->compileToC($file);
        $ui = isset($this->modules['ui']);
        $rt = $this->root . '/runtime';

        /** @var array<string, string|array{copy: string}> $files relative path -> content or a file to copy */
        $files = ['Sources/App/app.c' => $c];
        $sources = array_values(array_filter(glob("$rt/*.c"),
            fn ($f) => !str_starts_with(basename($f), 'ui_') && !str_starts_with(basename($f), 'mod_')));
        foreach (array_keys($this->modules) as $m) {
            foreach ($this->moduleC($m) as $src) {
                $sources[] = "$rt/$src";
            }
        }
        $sources[] = "$rt/ios/main.m";
        foreach (array_merge($sources, glob("$rt/*.h")) as $src) {
            $files['Sources/phpn/' . basename($src)] = ['copy' => $src];
        }
        foreach (glob("$rt/third_party/*.h") as $src) {
            $files['Sources/phpn/third_party/' . basename($src)] = ['copy' => $src];
        }
        if ($ui) {
            foreach (['DejaVuSans.ttf', 'DejaVuSans-Bold.ttf', 'DejaVu-LICENSE.txt'] as $font) {
                $files["Resources/$font"] = ['copy' => "$rt/web/$font"];
            }
        }
        $files['Resources/Assets.xcassets/Contents.json'] = self::json(['info' => ['author' => 'xcode', 'version' => 1]]);
        $files['Resources/Assets.xcassets/AppIcon.appiconset/Contents.json'] = self::json([
            'images' => [['filename' => 'icon-1024.png', 'idiom' => 'universal', 'platform' => 'ios', 'size' => '1024x1024']],
            'info' => ['author' => 'xcode', 'version' => 1],
        ]);
        $files['Resources/Assets.xcassets/AppIcon.appiconset/icon-1024.png'] = self::iosIcon($icon);

        // PCRE2 (preg_*): compiled from source inside the Xcode project (--pcre2-src / PHPN_PCRE2_SRC, works for
        // device and simulator alike) or prebuilt static libraries per SDK; mbedTLS (https:// in http()): prebuilt only
        $vendor = [];
        // push_subscribe(): APNs registration in ios/main.m, the aps-environment entitlement, background mode
        $push = isset($this->modules['push_client']);
        $defs = array_merge(['$(inherited)', 'PHPN_LIB=1', 'PHPN_IOS=1'], $ui ? ['PHPN_IOS_UI=1'] : [], $push ? ['PHPN_PUSH=1'] : []);
        $inc = ['$(inherited)', '$(SRCROOT)/Sources/phpn'];
        $extraSources = [];
        $pcreSrc = $opt['pcre2Src'] ?? (getenv('PHPN_PCRE2_SRC') ?: null);
        if ($pcreSrc !== null) {
            $files = array_merge($files, self::iosPcre2Sources($pcreSrc));
            $defs[] = 'PCRE2_STATIC=1';
            $inc[] = '$(SRCROOT)/Vendor/pcre2/include';
            $extraSources[] = ['path' => 'Vendor/pcre2/src', 'compilerFlags' => ['-w', '-DHAVE_CONFIG_H', '-DPCRE2_CODE_UNIT_WIDTH=8', '-DSUPPORT_UNICODE']];
        } else {
            $vendor['pcre2'] = 'libpcre2-8.a';
        }
        if (isset($this->modules['tls'])) {
            $vendor['mbedtls'] = self::MODULES['tls']['android']['a'];
            // iOS has no CA bundle file: ship one (main.m points PHPN_CA_FILE at it)
            foreach ([getenv('PHPN_CA_FILE') ?: '', '/etc/ssl/certs/ca-certificates.crt', '/etc/ssl/cert.pem'] as $ca) {
                if ($ca !== '' && is_file($ca)) {
                    $files['Resources/cacert.pem'] = ['copy' => $ca];
                    break;
                }
            }
        }
        $sdkSettings = [];
        $missing = isset($this->modules['fetch']) && !isset($this->modules['tls']) ? ['mbedtls (https:// in http())'] : [];
        foreach (self::IOS_SDKS as $sdk => $cacheName) {
            $sDefs = $defs;
            $sLibs = ['$(inherited)'];
            $sInc = $inc;
            foreach ($vendor as $lib => $a) {
                $d = $this->cacheDir() . "/$cacheName/$lib";
                if (!is_file("$d/$a")) {
                    $missing[] = "$lib ($sdk)";
                    if ($lib === 'pcre2') {
                        $sDefs[] = 'PHPN_NO_PCRE=1';
                    }
                    continue;
                }
                $files["Vendor/$sdk/$lib/$a"] = ['copy' => "$d/$a"];
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$d/include", \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $h) {
                    $files["Vendor/$sdk/$lib/include/" . substr($h->getPathname(), strlen("$d/include/"))] = ['copy' => $h->getPathname()];
                }
                $sInc[] = "\$(SRCROOT)/Vendor/$sdk/$lib/include";
                $sLibs[] = "\$(SRCROOT)/Vendor/$sdk/$lib/$a";
                if ($lib === 'pcre2') {
                    $sDefs[] = 'PCRE2_STATIC=1';
                }
            }
            $sdkSettings["GCC_PREPROCESSOR_DEFINITIONS[sdk=$sdk*]"] = $sDefs;
            $sdkSettings["HEADER_SEARCH_PATHS[sdk=$sdk*]"] = $sInc;
            $sdkSettings["OTHER_LDFLAGS[sdk=$sdk*]"] = $sLibs;
        }

        $frameworks = $ui ? ['UIKit', 'QuartzCore', 'UserNotifications', 'WebKit', 'AVKit', 'AVFoundation', 'CoreMedia', 'MapKit', 'CoreLocation'] : ($push ? ['UIKit', 'UserNotifications'] : ['UIKit']); // notify(), push
        $deps = array_map(fn ($f) => ['sdk' => "$f.framework"], $frameworks);
        foreach (array_keys($this->modules) as $m) {
            if (isset(self::IOS_SYSTEM_LIBS[$m])) {
                $deps[] = ['sdk' => 'lib' . self::IOS_SYSTEM_LIBS[$m] . '.tbd'];
            }
        }
        $spec = [
            'name' => $target,
            'options' => ['bundleIdPrefix' => preg_replace('/\.[^.]+$/', '', $bundleId), 'deploymentTarget' => ['iOS' => '15.0'],
                'createIntermediateGroups' => true],
            'targets' => [$target => [
                'type' => 'application',
                'platform' => 'iOS',
                'deploymentTarget' => '15.0',
                'sources' => [
                    ['path' => 'Sources/App', 'compilerFlags' => ['-w']], // generated code: no warnings
                    ['path' => 'Sources/phpn'],
                    ['path' => 'Resources'],
                    ...$extraSources,
                ],
                'dependencies' => $deps,
                'settings' => [
                    'base' => array_merge([
                        'PRODUCT_NAME' => $target,
                        'PRODUCT_BUNDLE_IDENTIFIER' => $bundleId,
                        'INFOPLIST_FILE' => 'Info.plist',
                        'GENERATE_INFOPLIST_FILE' => 'NO',
                        'MARKETING_VERSION' => $versionName,
                        'CURRENT_PROJECT_VERSION' => $versionCode,
                        'TARGETED_DEVICE_FAMILY' => '1,2',
                        'ARCHS[sdk=iphoneos*]' => 'arm64',
                        'GCC_C_LANGUAGE_STANDARD' => 'gnu11',
                        'CLANG_ENABLE_OBJC_ARC' => 'YES',
                        'ASSETCATALOG_COMPILER_APPICON_NAME' => 'AppIcon',
                        'CODE_SIGN_STYLE' => 'Automatic',
                        'ENABLE_BITCODE' => 'NO',
                    ], $team !== null ? ['DEVELOPMENT_TEAM' => $team] : [], $push ? ['CODE_SIGN_ENTITLEMENTS' => 'App.entitlements'] : [], $sdkSettings),
                    'configs' => ['Release' => ['GCC_OPTIMIZATION_LEVEL' => '2']], // like phpn build -O2
                ],
            ]],
            'schemes' => [$target => ['build' => ['targets' => [$target => 'all']], 'run' => ['config' => 'Debug'],
                'archive' => ['config' => 'Release']]],
        ];
        $files['project.yml'] = "# XcodeGen spec written by `phpn ios` — regenerate the project with: xcodegen\n"
            . self::yaml($spec);
        $files['Info.plist'] = self::iosInfoPlist($display, (bool)array_intersect(array_keys($this->modules), ['net', 'http', 'fetch']));
        if ($push) {
            // Push Notifications capability: development APNs while debugging; an App Store / TestFlight export signs
            // with the distribution profile, whose aps-environment (production) replaces this value
            $files['App.entitlements'] = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
                . "<plist version=\"1.0\">\n<dict>\n\t<key>aps-environment</key>\n\t<string>development</string>\n</dict>\n</plist>\n";
            // silent (content-available) notifications wake the app
            $files['Info.plist'] = preg_replace('#</dict>\s*</plist>\s*$#', "\t<key>UIBackgroundModes</key>\n\t<array>\n\t\t<string>remote-notification</string>\n\t</array>\n</dict>\n</plist>\n", $files['Info.plist']);
        }
        // privacy manifest (App Store): the runtime calls stat() (file_exists, filemtime...) -> "file timestamp" API,
        // only for files inside the app container; no tracking, no collected data
        $files['Resources/PrivacyInfo.xcprivacy'] = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
            . "<plist version=\"1.0\">\n<dict>\n"
            . "\t<key>NSPrivacyTracking</key>\n\t<false/>\n"
            . "\t<key>NSPrivacyTrackingDomains</key>\n\t<array/>\n"
            . "\t<key>NSPrivacyCollectedDataTypes</key>\n\t<array/>\n"
            . "\t<key>NSPrivacyAccessedAPITypes</key>\n\t<array>\n\t\t<dict>\n"
            . "\t\t\t<key>NSPrivacyAccessedAPIType</key>\n\t\t\t<string>NSPrivacyAccessedAPICategoryFileTimestamp</string>\n"
            . "\t\t\t<key>NSPrivacyAccessedAPITypeReasons</key>\n\t\t\t<array>\n\t\t\t\t<string>C617.1</string>\n\t\t\t</array>\n"
            . "\t\t</dict>\n\t</array>\n</dict>\n</plist>\n";
        $files['README.md'] = self::iosReadme($target, $display, $bundleId, basename($file), array_keys($this->modules), $missing);

        // write (only the folders this exporter owns are replaced; an existing .xcodeproj is regenerated by xcodegen)
        if (!is_dir($outDir) && !@mkdir($outDir, 0777, true)) {
            throw new CompileError("cannot create directory: $outDir");
        }
        foreach (['Sources', 'Resources', 'Vendor'] as $d) {
            if (is_dir("$outDir/$d")) {
                exec('rm -rf ' . escapeshellarg("$outDir/$d"));
            }
        }
        ksort($files);
        foreach ($files as $rel => $content) {
            @mkdir(dirname("$outDir/$rel"), 0777, true);
            $ok = is_array($content) ? copy($content['copy'], "$outDir/$rel") : file_put_contents("$outDir/$rel", $content) !== false;
            if (!$ok) {
                throw new CompileError("cannot write $outDir/$rel");
            }
        }
        return array_keys($files);
    }

    /** PCRE2 sources for an Xcode build without JIT (JIT is not allowed on iOS): src/ is compiled, include/ is only included */
    private static function iosPcre2Sources(string $dir): array
    {
        $s = rtrim($dir, '/') . '/src';
        if (!is_file("$s/pcre2_compile.c") || !is_file("$s/config.h.generic")) {
            throw new CompileError("PCRE2 source not found: $dir (expected src/pcre2_compile.c, e.g. pcre2-10.44)");
        }
        $files = [
            'Vendor/pcre2/include/config.h' => ['copy' => "$s/config.h.generic"],
            'Vendor/pcre2/include/pcre2.h' => ['copy' => "$s/pcre2.h.generic"],
            'Vendor/pcre2/src/pcre2_chartables.c' => ['copy' => "$s/pcre2_chartables.c.dist"],
        ];
        foreach (glob("$s/pcre2_*.h") as $h) {
            $files['Vendor/pcre2/include/' . basename($h)] = ['copy' => $h];
        }
        // #included by other units (not compiled on their own)
        foreach (['ucptables', 'printint', 'jit_match', 'jit_misc'] as $f) {
            if (is_file("$s/pcre2_$f.c")) {
                $files["Vendor/pcre2/include/pcre2_$f.c"] = ['copy' => "$s/pcre2_$f.c"];
            }
        }
        // same list as tools/build-pcre2-android.sh
        foreach (['auto_possess', 'chkdint', 'compile', 'config', 'context', 'convert', 'dfa_match', 'error', 'extuni',
            'find_bracket', 'jit_compile', 'maketables', 'match', 'match_data', 'newline', 'ord2utf', 'pattern_info',
            'script_run', 'serialize', 'string_utils', 'study', 'substitute', 'substring', 'tables', 'ucd', 'valid_utf',
            'xclass'] as $f) {
            if (is_file("$s/pcre2_$f.c")) {
                $files["Vendor/pcre2/src/pcre2_$f.c"] = ['copy' => "$s/pcre2_$f.c"];
            }
        }
        foreach (['LICENCE', 'LICENCE.md'] as $l) {
            if (is_file("$dir/$l")) {
                $files["Vendor/pcre2/$l"] = ['copy' => "$dir/$l"];
            }
        }
        return $files;
    }

    private static function json(array $v): string
    {
        return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** minimal YAML writer (block maps/lists, JSON-quoted scalars — valid YAML) */
    private static function yaml(array $v, int $indent = 0): string
    {
        $pad = str_repeat('  ', $indent);
        $out = '';
        $list = array_is_list($v);
        foreach ($v as $k => $item) {
            $head = $list ? "$pad-" : $pad . (preg_match('/^[A-Za-z0-9_.-]+$/', (string)$k) ? $k : json_encode((string)$k)) . ':';
            if (is_array($item) && $item !== []) {
                if ($list && !array_is_list($item)) {
                    // "- key: value" with the following keys aligned under the first one
                    $inner = self::yaml($item, $indent + 1);
                    $out .= "$pad- " . ltrim($inner);
                } else {
                    $out .= "$head\n" . self::yaml($item, $indent + 1);
                }
            } else {
                $s = is_array($item) ? '[]' : (is_bool($item) ? ($item ? 'true' : 'false') : json_encode((string)$item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $out .= "$head $s\n";
            }
        }
        return $out;
    }

    /** 1024x1024 opaque PNG for the asset catalog (App Store icons must not have alpha); without GD — copied as is */
    private static function iosIcon(string $png): string
    {
        if (!function_exists('imagecreatefrompng') || !($src = @imagecreatefrompng($png))) {
            return (string)file_get_contents($png);
        }
        $dst = imagecreatetruecolor(1024, 1024);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, 1024, 1024, imagesx($src), imagesy($src));
        ob_start();
        imagepng($dst, null, 9);
        return (string)ob_get_clean();
    }

    private static function iosInfoPlist(string $display, bool $net): string
    {
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES);
        $orient = "\t<array>\n\t\t<string>UIInterfaceOrientationPortrait</string>\n\t\t<string>UIInterfaceOrientationLandscapeLeft</string>\n"
            . "\t\t<string>UIInterfaceOrientationLandscapeRight</string>\n\t</array>\n";
        $orientPad = "\t<array>\n\t\t<string>UIInterfaceOrientationPortrait</string>\n\t\t<string>UIInterfaceOrientationPortraitUpsideDown</string>\n"
            . "\t\t<string>UIInterfaceOrientationLandscapeLeft</string>\n\t\t<string>UIInterfaceOrientationLandscapeRight</string>\n\t</array>\n";
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
            . "<plist version=\"1.0\">\n<dict>\n"
            . "\t<key>CFBundleDevelopmentRegion</key>\n\t<string>en</string>\n"
            . "\t<key>CFBundleDisplayName</key>\n\t<string>{$e($display)}</string>\n"
            . "\t<key>CFBundleExecutable</key>\n\t<string>\$(EXECUTABLE_NAME)</string>\n"
            . "\t<key>CFBundleIdentifier</key>\n\t<string>\$(PRODUCT_BUNDLE_IDENTIFIER)</string>\n"
            . "\t<key>CFBundleInfoDictionaryVersion</key>\n\t<string>6.0</string>\n"
            . "\t<key>CFBundleName</key>\n\t<string>\$(PRODUCT_NAME)</string>\n"
            . "\t<key>CFBundlePackageType</key>\n\t<string>APPL</string>\n"
            . "\t<key>CFBundleShortVersionString</key>\n\t<string>\$(MARKETING_VERSION)</string>\n"
            . "\t<key>CFBundleVersion</key>\n\t<string>\$(CURRENT_PROJECT_VERSION)</string>\n"
            . "\t<key>ITSAppUsesNonExemptEncryption</key>\n\t<false/>\n"
            . "\t<key>LSRequiresIPhoneOS</key>\n\t<true/>\n"
            . ($net ? "\t<key>NSLocalNetworkUsageDescription</key>\n\t<string>{$e($display)} connects to servers on your local network.</string>\n" : '')
            . "\t<key>UIApplicationSceneManifest</key>\n\t<dict>\n"
            . "\t\t<key>UIApplicationSupportsMultipleScenes</key>\n\t\t<false/>\n"
            . "\t\t<key>UISceneConfigurations</key>\n\t\t<dict>\n"
            . "\t\t\t<key>UIWindowSceneSessionRoleApplication</key>\n\t\t\t<array>\n\t\t\t\t<dict>\n"
            . "\t\t\t\t\t<key>UISceneConfigurationName</key>\n\t\t\t\t\t<string>Default</string>\n"
            . "\t\t\t\t\t<key>UISceneDelegateClassName</key>\n\t\t\t\t\t<string>PhpnSceneDelegate</string>\n"
            . "\t\t\t\t</dict>\n\t\t\t</array>\n\t\t</dict>\n\t</dict>\n"
            . "\t<key>UILaunchScreen</key>\n\t<dict/>\n"
            . "\t<key>UIRequiredDeviceCapabilities</key>\n\t<array>\n\t\t<string>arm64</string>\n\t</array>\n"
            . "\t<key>UIStatusBarStyle</key>\n\t<string>UIStatusBarStyleDefault</string>\n"
            . "\t<key>UISupportedInterfaceOrientations</key>\n" . $orient
            . "\t<key>UISupportedInterfaceOrientations~ipad</key>\n" . $orientPad
            . "</dict>\n</plist>\n";
    }

    private static function iosReadme(string $target, string $display, string $bundleId, string $entry, array $modules, array $missing): string
    {
        sort($modules);
        $mods = $modules ? implode(', ', $modules) : 'none';
        $miss = '';
        if ($missing) {
            $miss = "\n## Missing libraries\n\nNot found when this folder was exported: " . implode(', ', $missing) . ".\n"
                . "Without PCRE2 the `preg_*` functions throw at run time (the database layer and many apps use them);\n"
                . "without mbedTLS `http()` only supports `http://` (plain BSD sockets, so App Transport Security does not apply).\n\n"
                . "PCRE2 is easiest to add from source — it is then compiled by Xcode for device and simulator alike:\n\n"
                . "```bash\ncurl -LO https://github.com/PCRE2Project/pcre2/releases/download/pcre2-10.44/pcre2-10.44.tar.bz2 && tar xf pcre2-10.44.tar.bz2\n"
                . "phpn ios $entry --pcre2-src pcre2-10.44 ...   # or PHPN_PCRE2_SRC=pcre2-10.44\n```\n\n"
                . "Or build static libraries on a Mac (output goes to `~/.cache/phpn/ios` and `~/.cache/phpn/ios-simulator`) and export again:\n\n"
                . "```bash\nPHPN_TARGET=ios tools/build-pcre2-android.sh pcre2-10.44\n"
                . "PHPN_TARGET=ios-simulator tools/build-pcre2-android.sh pcre2-10.44\n"
                . "PHPN_TARGET=ios tools/build-mbedtls.sh mbedtls-3.6.2\n"
                . "PHPN_TARGET=ios-simulator tools/build-mbedtls.sh mbedtls-3.6.2\n```\n";
        }
        return <<<MD
        # $display — iOS project (generated by `phpn ios`)

        > **Experimental.** The iOS backend of phpn has not been tested on a real device or simulator yet.
        > Please report what works and what does not.

        Entry file: `$entry` · bundle id: `$bundleId` · phpn modules: $mods

        ## Build

        Requirements: macOS with Xcode 15 or newer, and [XcodeGen](https://github.com/yonaskolb/XcodeGen).

        ```bash
        brew install xcodegen
        xcodegen                     # creates $target.xcodeproj from project.yml
        open $target.xcodeproj       # pick a simulator or a device, set your Team under Signing, Run
        ```

        Command line (simulator):

        ```bash
        xcodegen
        xcodebuild -project $target.xcodeproj -scheme $target -sdk iphonesimulator -configuration Debug build
        ```

        For a device, choose your development team in Xcode (Signing & Capabilities) or pass
        `DEVELOPMENT_TEAM=XXXXXXXXXX` to `xcodebuild -sdk iphoneos`.

        ## Layout

        | Path | Contents |
        |---|---|
        | `Sources/App/app.c` | the PHP program compiled to C (entry point `phpn_app_main`, `-DPHPN_LIB`) |
        | `Sources/phpn/` | phpn runtime (C), `main.m` (UIKit app host), `ui_ios.m` (UI layer) |
        | `Resources/` | fonts (DejaVu Sans), `Assets.xcassets` (app icon) |
        | `Vendor/` | PCRE2 sources (`--pcre2-src`) or prebuilt static libraries per SDK (PCRE2, mbedTLS), if available |
        | `Info.plist`, `project.yml` | app metadata, XcodeGen spec |

        Do not edit these files by hand: change the PHP code, run `phpn ios` again (it replaces
        `Sources/`, `Resources/` and `Vendor/`), then run `xcodegen` again.

        ## Runtime notes

        - The PHP program runs on a background thread; UIKit stays on the main thread.
        - Working directory: the app's Documents folder (`app.db` and other files persist).
        - Output of `echo` goes to the Xcode console (console programs also show it on screen).
        $miss
        MD;
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} keystore, alias, keystore password, key password */
    private function signingKey(array $opt): array
    {
        if (isset($opt['keystore'])) {
            if (!is_file($opt['keystore'])) {
                throw new CompileError("keystore not found: {$opt['keystore']}");
            }
            $pass = getenv('PHPN_KS_PASS');
            if ($pass === false || $pass === '') {
                throw new CompileError('set the PHPN_KS_PASS (and if needed PHPN_KEY_PASS) environment variable for release signing');
            }
            return [$opt['keystore'], $opt['alias'] ?? 'release', $pass, getenv('PHPN_KEY_PASS') ?: $pass];
        }
        $ks = $this->cacheDir() . '/debug.keystore';
        if (!is_file($ks)) {
            $this->run(['keytool', '-genkeypair', '-keystore', $ks, '-storepass', 'android', '-keypass', 'android', '-alias', 'phpn',
                '-keyalg', 'RSA', '-keysize', '2048', '-validity', '10000', '-dname', 'CN=phpn debug'], 'keytool failed');
        }
        return [$ks, 'phpn', 'android', 'android'];
    }

    private function bundletool(): string
    {
        foreach ([getenv('PHPN_BUNDLETOOL') ?: '', $this->cacheDir() . '/bundletool.jar', $this->sdk() . '/bundletool.jar'] as $j) {
            if ($j !== '' && is_file($j)) {
                return $j;
            }
        }
        throw new CompileError("bundletool not found. Download it from https://github.com/google/bundletool/releases and\n"
            . '  put it at ' . $this->cacheDir() . '/bundletool.jar (or set PHPN_BUNDLETOOL=...)');
    }

    /** $ksPass/$keyPass — signing passwords are passed via the environment so they don't show up on the command line */
    private function run(array $cmd, string $errorMsg, ?string $ksPass = null, ?string $keyPass = null): void
    {
        $line = implode(' ', array_map('escapeshellarg', $cmd));
        if ($this->verbose) {
            fwrite(STDERR, "+ $line\n");
        }
        if ($ksPass !== null) {
            $line = 'PHPN_KS_PASS=' . escapeshellarg($ksPass) . ' PHPN_KEY_PASS=' . escapeshellarg($keyPass ?? $ksPass) . ' ' . $line;
        }
        exec($line . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new CompileError("$errorMsg:\n" . implode("\n", array_slice($out, 0, 40)));
        }
    }
}
