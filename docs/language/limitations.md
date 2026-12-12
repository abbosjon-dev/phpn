# Limitations

## Differences from PHP

| Case | Note |
|---|---|
| `__destruct` | not immediate: called during GC or at program exit. Exception: an object of a class with a destructor that is created or returned by an expression statement whose value is discarded (`new Pending(...);`, `$fail('message');`, `Route::resource(...)->only(...);`) is destroyed at the end of that statement when nothing else references it (a garbage collection checks this, only for such classes); this needs an optimized build (`-O1` or more), at `-O0` the temporary stays on the C stack until later |
| `get_defined_vars()` | in compiled code, a variable of the scope that was never assigned on the path taken is listed with the value `null` (PHP leaves it out) |
| references to array elements | `$r = &$a['k']`, `&$a[]`, nested and property paths, `[&$x]`, `foreach (... as &$v)` share the element as in PHP, copy-on-write keeps the references (a copy of an array shares an element that is still referenced elsewhere, `var_dump` shows the `&` of PHP's refcount rule). Differences: array functions that build a new array (`array_merge`, `array_values`, `array_slice`, ...) return plain copies without the references (the sort functions, `shuffle`, `array_multisort`, `array_shift`, `array_unshift` and `array_splice` keep them, as in PHP); an array the garbage collector frees does not give up its references at once, so another array can keep sharing an element a little longer than in PHP; the eval() interpreter binds `$r = &$a['k']` and `foreach ($arr as &$v)` to the element directly (a copy of the array taken meanwhile does not share it) |
| references to properties | `$r = &$obj->p`, `$obj->p = &$x`, `$x = &Cls::$s` (also `self::` / `static::` / `parent::`), `Cls::$s = &$x`, `$r = &$obj->arr['k']`, `foreach ($obj->arr as &$v)`, `foreach ($obj as &$v)`, `foreach (... as &$obj->p)`, `[&$a, 'k' => &$obj->p] = ...` and properties passed to by-reference parameters share the storage as in PHP, also in eval(); `clone` and `(array)` keep the properties that are still referenced elsewhere shared; a typed property checks the writes through its references (`TypeError` "Cannot assign ... to reference held by property ...", ++/-- past the int range), for up to two typed properties bound to the same reference. Differences: a property bound inside a function to a by-reference parameter (`function f(&$x) { $this->p = &$x; }`) stays linked to the caller's variable only when that variable is also used with `&` in its scope (the same holds for array elements); builtins that write to a by-reference argument (`preg_match`, `sort`, ...) do not check the type of a typed property; an object the garbage collector frees does not give up the type of its properties on the references it shared at once; `foreach` by reference over an `Iterator` / `IteratorAggregate` object iterates by value |
| generators with by-reference parameters | a generator function, method or closure with `&$x` parameters keeps the caller's variable (array element, property, `static` variable) by reference while it runs, as in PHP; an argument of a call through `call_user_func()` or a by-value dynamic call is copied; a variadic by-reference parameter (`&...$xs`) of a generator is not supported (a compile error). Generators that yield by reference (`function &g()`) work in compiled code; in `eval()`'d code they yield values |
| anonymous classes | named as in PHP (`class@anonymous`, NUL, then the file, line and a counter after `$`): `get_class()`, `::class`, `var_dump()` and error messages show the whole name, `print_r()` the part before NUL; the file is the path the compiler was given, and the counter counts the anonymous classes of each file |
| `debug_backtrace()` | frames have `file`, `line`, `function`, `class`, `type`, `object` and `args`; a frame of a function that took fewer arguments than it declares lists only the arguments passed |
| object `#id` | the numbers in `var_dump` may differ from PHP |
| `eval` | runs constant code and code compiled in at build time (twig templates, `extra.phpn.eval`); other code runs in the [eval() interpreter](eval-include.md#the-eval-interpreter) when it is linked in, and throws `Error` otherwise |
| builtin called by a made-up name | `$f = 'str' . 'len'; $f($s)` throws `Error` (*not linked in*) unless the program sets `"functions": "all"` in phpn.json or the eval() interpreter is linked in: a builtin function is linked only when its name appears somewhere in the program, as code or in a string ([Binary size](../internals/performance.md#binary-size)) |
| dynamic `include` | the files a computed path can name are found at build time (path pattern, `extra.phpn.include`); a file that was not compiled in is interpreted when the eval() interpreter is linked in, and fails as a missing file otherwise ([eval() and dynamic include](eval-include.md)) |
| `$$x` / `${expr}` | works only in scopes without typed (inferred `int`/`float`) locals it could reach |
| `assert()` | `zend.assertions` is read at build time (`phpn build -d zend.assertions=1`; the default is `-1`, as in PHP's production php.ini); with `-1` assertions are compiled out, with `0` or `1` they can be switched at run time with `ini_set()` as in PHP. A failed assertion throws `AssertionError` with the description or the expression's text as PHP prints it (`assert($a > 5)`); the text of complex expressions can differ from PHP's in spacing or parentheses |
| Reflection | a subset written in PHP: `ReflectionClass` / `ReflectionObject` (names, class relations, `getMethod`, `getConstructor`, `newInstance(Args)`, `newInstanceWithoutConstructor`), `ReflectionProperty`, `ReflectionMethod`, `ReflectionFunction`, `ReflectionParameter` (with constant default values: `null`, booleans, numbers, strings, `[]` and PHP's core constants; other default expressions read as `null`), `ReflectionNamedType` / `ReflectionUnionType` (types as declared, in declaration order), `ReflectionReference`, `ReflectionClass::isInstantiable/isAbstract/isFinal`, `getProperties()` (in declaration order), `getStaticProperties()`, `get/setStaticPropertyValue()`, `getDefaultProperties()`, `ReflectionProperty::isInitialized()` / `getType()` / `getDefaultValue()`, the dynamic properties of a `ReflectionObject`; no attributes (`getAttributes()` returns `[]`), `ReflectionEnum`, closure scope (`getClosureScopeClass()` returns `null`) or doc comments |
| return by reference | `function &f()`, `$x = &f()`, `&__get` and `foreach (f() as &$v)` work as in PHP; `$x = &$obj->m()` where `m()` returns by value and one of its arguments called a function that returns by reference, with the same value, can bind to that function's storage |
| `goto` | no jump out of a `finally` block or into a loop/`try` |
| `Fiber` | fibers run on their own stacks (start, suspend, resume, throw, getReturn); the destructors of objects held by a fiber that never finishes are not run; a fiber's stack is `fiber.stack_size` (the ini setting, as in PHP: by default 8 MB of reserved address space on native targets, 1 MB on the web; `-d fiber.stack_size=16M` at build time or `ini_set()` before the fiber starts), a generator's 256 KB, and PHP calls run on it, so recursion that uses it up throws a catchable `Error` ("Maximum call stack size of N bytes reached. Infinite recursion?", as PHP throws when a fiber's stack is used up) and the fiber goes on; on the web target a fiber is an emscripten fiber (ASYNCIFY) or a JSPI suspendable call, as a generator is, and it can suspend at any depth its stack and the JavaScript engine's own stack allow (the engine's stack bounds every recursion in the browser, inside a fiber or not: about 7800 simple PHP calls in Chrome or node by default; deeper, a PHP call throws a catchable stack overflow `Error`, and where the engine's `RangeError` comes all the same — a builtin recursing, or JSPI — a fiber or generator ends with that `Error` thrown in its resumer and the main program ends as with an uncaught `Error`) — see [Web: fiber depth](../platforms/web.md#fiber-and-generator-depth); `WeakMap` / `WeakReference` hold strong references |
| stack trace | the `args` of the frames are recorded when the program can show them (`zend.exception_ignore_args` is off at build time, or the program names that setting, `debug_backtrace()` or `debug_print_backtrace()`); a builtin's argument check that fails before it calls a callback has no frame of its own |
| type inference | local `int`/`float` only; everything else is a generic `Value` |
| `unserialize` | an object of a class that is unknown or not in `allowed_classes` becomes `__PHP_Incomplete_Class`, but its private/protected properties lose the `:"Class":private` decoration in `var_dump`; the old `Serializable` interface (`C:` format) is read only through `__unserialize` |
| `strtotime` | the rarely used `back of` / `front of` forms are not parsed (`false`) |
| error handler | warnings, notices, deprecations and `trigger_error` reach `set_error_handler`; the deprecations PHP raises while compiling (implicitly nullable parameters, `"${var}"` interpolation, `return` in `finally`, ...) are raised when the program starts, before a handler can be set |
| `DateTimeZone::getLocation` | returns `false` (no zone.tab coordinates) |
| `BcMath\Number` | an ordinary object for `(bool)` (always `true`, PHP: nonzero) and for `++`/`--`; reflection shows the helper method `__op` |
| `Uri\Rfc3986\Uri` | the parser is written after RFC 3986 and checked against PHP's results (uriparser); rare normalizations of uriparser may differ (dot segments of relative references, percent-encodings in hosts) |
| `Uri\WhatWg\Url` | domains go through lower-casing and Punycode only, without the UTS #46 mapping tables (fullwidth and compatibility characters, `xn--` labels that decode to mapped characters are accepted as they are); the `context` of a validation error can differ from PHP's (lexbor) for IPv4 and whitespace errors; the withers follow the URL Standard's setters but are not checked for every case; `UrlPercentEncodingMode` exists without functions that use it |
| lazy objects | ghosts and proxies (`newLazyGhost()`, `newLazyProxy()`, `resetAsLazy*()`, `initializeLazyObject()`, `markLazyObjectAsInitialized()`, `ReflectionProperty::skipLazyInitialization()` / `setRawValueWithoutLazyInitialization()`) work; a program that uses them reads `$this->x` through the runtime instead of a direct slot access; the magic method guards of a proxy and its real instance are shared, as in PHP. Differences: destructors run at garbage collection (see `__destruct`), so tests of when a lazy object is destroyed differ; `debug_zval_dump()` is not available; `ReflectionClass::__toString()` does not show lazy state |
| `#[\NoDiscard]` | the warning is given for calls of functions, static methods and methods on a receiver whose class is known at compile time (`$this`, a typed parameter, `new C`); a call through a variable or an untyped receiver gives none |
| partial application | the closure's parameters are named `$__pfa_p0`, ... for positional placeholders (Reflection shows these names, and the closure cannot be called with named arguments for them) |
| attributes | only `#[\Deprecated]`, `#[\NoDiscard]` and `#[\Override]` (on methods and constants) have an effect; `#[\Deprecated]` takes literal strings; `#[\Override]` on properties is not checked |
| `eval()` interpreter | runs property hooks, asymmetric visibility of instance properties, clone with, pipes and partial application; `parent::$x::get()`, static asymmetric visibility, `#[\Deprecated]` and `#[\NoDiscard]` are not checked in interpreted code |
| `__debugInfo()` | used by `var_dump()` and `print_r()` (objects and, as in PHP 8.6, enums) |
| named arguments | supported for functions, methods (mapped by the signature of the method actually called, also on untyped receivers) and static calls; built-in functions; `new $cls(...)` with a dynamic class name is mapped at run time; string keys spread with `...$args` and `call_user_func_array()` are mapped at run time; not for closures called through a variable with `name: value` syntax |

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

## Time zones

`DateTimeZone`, `date()` and friends read real tz data, in this order:

1. the TZif files of the system (`$TZDIR`, `/usr/share/zoneinfo`, `/usr/lib/zoneinfo`, `/usr/share/lib/zoneinfo`, `/etc/zoneinfo`) — Linux, macOS, BSD;
2. Android's packed `tzdata` file (`/apex/com.android.tzdata/etc/tz/tzdata`, `/system/usr/share/zoneinfo/tzdata`, `/data/misc/zoneinfo/current/tzdata`) — tried first on Android;
3. a table compiled into the binary (`runtime/tz_table.h`, generated by `tools/gen-tz-table.php`): every identifier PHP knows with its current POSIX rule (offset, abbreviation, DST start/end). Windows and WebAssembly use it, as does any system without zoneinfo.

With the table (3), the current rule applies to every date: times before the last rule change of a zone (e.g. US DST before 2007, Europe/Moscow before 2014) get today's offset, and `getTransitions()` lists only the transitions the rule produces. Dates since 2016 are right for nearly every zone. Regenerate the table after a tzdata release (and touch `runtime/datetime.c`, which includes it). `PHPN_TZ_EMBEDDED=1` in the environment makes a binary use only the table, to check this path on Linux (under wine, a Windows binary still finds the host's `/usr/share/zoneinfo` through the `Z:` drive).

## Standard library functions not available

Found by sweeping the repository and a list of about 500 common functions; everything else in that list is implemented
(→ [Standard library](stdlib.md)). A call to one of these is a compile error ("Call to undefined function").

| Functions | Note |
|---|---|
| `header`, `http_response_code`, `headers_sent`, `setcookie`, `session_start` | no CGI/FPM SAPI: the server API uses `Response` objects → [Server](../server/server.md) |
| `iconv`, `mb_convert_encoding` beyond UTF-8/UTF-16/UTF-32/ISO-8859-1/ISO-8859-15/Windows-1252/ASCII | no conversion tables for other encodings; `//TRANSLIT` knows a small table (quotes, dashes, `EUR`, ligatures) and writes `?` otherwise |
| `nl_langinfo`, `money_format`, `setlocale`-dependent formatting | use `date()` / `number_format()`; `strftime`/`gmstrftime` always use the C locale |
| `proc_open`, `proc_close`, `proc_get_status`, `proc_terminate` | use `exec`, `shell_exec`, `popen` or `pcntl_fork` |
| `metaphone` | not implemented |
| `opcache_*` | no php.ini; `ini_get`/`ini_set` know a small table (`display_errors`, `error_reporting`, `date.timezone`, `precision`, `memory_limit`, ...) and return `false` for other names |
| `each` | not implemented |
| `spl_autoload_register` | classes the program declares are resolved at compile time, so loaders run only for names that are unknown at run time (`new $name`, `class_exists()`, `spl_autoload_call()`, eval'd code, or a static reference to a class the program does not declare, which the loader must `eval()` or `class_alias()`); `spl_autoload()` itself loads no files |
| `class_alias` | constant arguments are resolved at compile time; the warning for a name that is already declared does not include the previous declaration's file and line |
| `imagettftext`, `imagewebp` and the other GD functions outside [the subset](image.md), `gmp_*`, `mail`, `pcntl_signal`, `disk_free_space`, `link` | extensions not available |
| `sodium_crypto_box*`, `sodium_crypto_sign*`, `sodium_crypto_kx*`, `sodium_crypto_pwhash*`, `sodium_crypto_generichash*`, `openssl_pkey_*`, `openssl_sign`, `openssl_x509_*` | only the secret-key functions of sodium and AES of OpenSSL are implemented → [Encryption](../server/security.md) |
| `UConverter`, `ResourceBundle` | not implemented; the rest of intl (including `IntlBreakIterator` without dictionaries and `Spoofchecker`) works without ICU, with generated tables and a few documented differences → [intl](intl.md#differences-from-icu) |
| `get_class_methods` | returns public methods only (the calling scope is not taken into account) |
