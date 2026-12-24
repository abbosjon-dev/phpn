# Changelog

All notable changes to phpn are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and phpn follows [Semantic Versioning](https://semver.org/)
(before 1.0, a minor version may change behaviour).

## [Unreleased]

### Added

- Blog example: bilingual posts (migration `019_translations_roles_activity_log`: per-language title, slug, text,
  excerpt and SEO fields; Uzbek pages under `/uz/...` with a language switcher, `hreflang` alternates and
  `x-default`, per-language RSS / Atom feeds and search, sitemap entries with `xhtml:link` alternates, editor tabs per
  language with missing / outdated indicators); a publishing calendar (`/admin/calendar`, month and week, drag and
  drop or Alt + arrows with CSRF, a no-JavaScript form) in the site's time zone (`/admin/settings`) and
  `blog schedule:run`; an activity log (`/admin/activity`: IP and browser, filters, pages, CSV export, retention,
  `blog activity:prune`) with admin and editor roles. The `phpn new blog` starter gets `schedule:run`.
- Blog example: per-tag RSS feeds at `/tag/{slug}/feed.xml` (linked from the tag page's head; `/tags/{slug}/feed.xml`
  still answers) and per-author feeds at `/authors/{slug}/feed.xml`, published posts only; a post gallery (several
  images per upload through the cover-image code: byte checks, random names, resized copies with `srcset`, deleted
  with the post; alt texts, reordering by drag and drop, arrows or numbers) shown with a small `<dialog>` lightbox
  without libraries; export of every post as a ZIP of Markdown files with JSON front matter, a `manifest.json` and
  the images, and an import of such archives (idempotent by slug, validated before anything is written, size limits
  with `IMPORT_MAX_MB`, safe entry names only — no zip slip —, zip bombs stopped at the declared size; a ZIP reader
  and writer in plain PHP, `src/Zip.php`, as the binary has no zlib); bulk actions in the admin's post list (publish,
  unpublish, delete, add a tag) with a confirmation page and CSRF checks. Migration `017_post_gallery` for SQLite and
  PostgreSQL; English and Uzbek texts.
- `phpn new blog` starter: bulk publish / unpublish / delete in the admin's post list, with a confirmation step.
- Blog example: cover images (multipart editor field, checked by their bytes, random names, resized copies with
  `srcset`, deleted with the post), post status draft / scheduled / published with `publish_at` (scheduled posts go
  live on the first request after their time, no cron job; unpublished posts stay out of every public page, feed,
  sitemap, search, tag and author page), a draft preview at `/admin/posts/{id}/preview`, a view counter (bots,
  prefetches and signed-in users not counted; batched writes, `VIEW_FLUSH_SECONDS`) and an admin statistics page
  (`/admin/stats`: posts per status, comments waiting, most-read posts, comments per day for 30 days as a
  server-drawn SVG chart). Migrations `014`–`016` for SQLite and PostgreSQL; English and Uzbek texts.
- `phpn new blog` starter: draft / scheduled / published posts with a publish time checked on each request, a preview
  link, a view counter and `/admin/stats` (migrations `004_post_status_and_schedule`, `005_post_views`).
- PHP conformance, sixth round ([results](docs/language/conformance.md#sixth-round-syntax-constant-expressions-and-runtime-errors);
  `Zend/tests` 57.1% to 62.3%, `ext/standard/tests` 58.3% to 61.1%):
  - Dynamic class constant fetch `Foo::{expr}` (PHP 8.3), with PHP's errors for non-string names and `self` /
    `parent` outside a class.
  - Heredoc and nowdoc: `\r` and `\r\n` line ends, PHP's errors for an unterminated heredoc, mixed tabs and spaces
    and a body indented less than the closing marker.
  - `declare(...) { }` and `declare(...): ... enddeclare;` blocks; `declare(ticks)` must be a literal.
  - Constant expressions reject `new` in class constants and property defaults, dynamic class names, `static`,
    `(object)` casts, empty array elements and dynamic first-class callables, with PHP's messages; closures reject an
    auto-global or the same variable twice in `use`.
  - PHP's compile errors for writing to a function or method return value, `case` outside an enum, enum backing
    union types, modifiers on promoted parameters outside a constructor, `catch (static)`, reserved class names,
    `final abstract` and classes implementing both `Iterator` and `IteratorAggregate`.
  - String offsets: PHP's errors for reading or writing `$str[...]` as an array, object or reference.
  - `__halt_compiler()` and `__COMPILER_HALT_OFFSET__`; `highlight_string()`, `highlight_file()`,
    `php_strip_whitespace()`; `get_declared_classes()` / `get_declared_interfaces()` / `get_declared_traits()`.
  - Attributes on all targets read by reflection (`getAttributes()` of functions, classes, methods, properties,
    parameters, class constants, enum cases and global constants).
  - Runtime errors: `new Closure`, `new Generator` and other internal-only classes, throwing a non-`Throwable`,
    `Generator::getReturn()` before the generator ran, by-reference parameters given a value by
    `call_user_func_array()` / `array_reduce()`, and TypeErrors of calls made by internal functions (no
    "called in"); stack traces through fibers show `[internal function]` frames as PHP's do.
  - `file_get_contents()` `$offset` and `$length`; `eval()` of a literal string with a syntax error throws `ParseError`
    or `CompileError` as PHP does.
  - `feof()` is false until a read, after opening a file and after `fseek()` / `rewind()`, as in PHP; `copy()` of a
    file onto itself returns false (it emptied the file before); `unserialize()` reports bad data with a Warning and
    keeps the value when extra data follows it (PHP 8.3); a class implementing `Serializable` without
    `__serialize()` / `__unserialize()` gives PHP's deprecation.
  - A dynamic include whose path uses a variable the file's top-level code assigns once (`$dir = __DIR__;
    require $dir . '/lib.inc';`) compiles that file in.
  - The phpt runner (`tools/phpt.php`) kept line numbers when it applied a test's INI settings (it shifted them by
    one line before).
- PHP conformance, fifth round ([results](docs/language/conformance.md#fifth-round-compile-time-checks-of-the-zend-engine);
  `Zend/tests` 53.6% to 57.1%):
  - PHP's compile-time checks of magic method signatures (argument counts and types, by-reference arguments,
    `static`, visibility, return types, `#[\NoDiscard]` on `void`), of enums (magic methods, trait properties,
    `cases` / `from` / `tryFrom`), of `Throwable` / `UnitEnum` / `BackedEnum` and interfaces implemented twice, of
    final, ambiguous and less visible class constants, and of `$this` as a `foreach` variable.
  - The PHP 8.4 / 8.6 deprecations of `_`, `let`, `is` and `readonly` as class, alias, function and constant names;
    keywords as labels and constant or function names give PHP's parse errors.
  - `var_dump()` / `print_r()` of closures show name, file, line, static variables, `$this` and parameters as PHP
    does; a closure property read warns and a write throws.
  - Compound assignments and `++` / `--` on a property served by `__get` / `__set` call both.
- PHP conformance, fourth round ([results](docs/language/conformance.md#fourth-round-processes-streams-mbstring-csv)):
  - `proc_open()` with pipes, files, `cwd`, `env`, the array command form, `proc_get_status()`, `proc_close()`,
    `proc_terminate()` (POSIX and Windows; the web target reports that processes are not supported);
    `stream_socket_pair()`.
  - User stream wrappers: `stream_wrapper_register()` / `unregister()` / `restore()`, `stream_get_wrappers()`,
    and the file, directory, stat, rename and unlink functions on wrapper URLs, with PHP's stream-layer buffering and
    diagnostics.
  - mbstring rewritten as a table-driven engine (`runtime/mbstring.c`, tables generated from PHP 8.6 by
    `tools/gen-mbstring.php`): every encoding of `mb_list_encodings()` for conversion and detection, PHP's handling
    of invalid input, `mb_substitute_character()` (char / none / long / entity), `mb_get_info()`, `mb_scrub()`,
    `mb_strcut()`, numeric entities, full and simple case mapping with PHP's final-sigma rule, and PHP's byte-level
    search, cut and split. New: `mb_ereg*` / `mb_split()` / `mb_regex_*` (Oniguruma syntax run as PCRE),
    `mb_convert_variables()`, `mb_encode_mimeheader()` / `mb_decode_mimeheader()`, `mb_convert_kana()`,
    `mb_language()`, `mb_http_input()` / `mb_http_output()`, `mb_parse_str()`.
  - mbstring, stateful and rarer encodings: the ISO-2022-JP family (ISO-2022-JP, JIS, ISO-2022-JP-MS, CP50220/1/2,
    ISO-2022-JP-KDDI), ISO-2022-KR, HZ, UTF-7 and UTF7-IMAP decode, encode and check as PHP does, invalid escapes,
    truncated sequences and substitutes included; the mobile emoji encodings (SJIS-Mobile#DOCOMO/KDDI/SOFTBANK,
    UTF-8-Mobile#*, ISO-2022-JP-MOBILE#KDDI, keycap and flag pairs, SoftBank escapes) and SJIS-mac's multi-code-point
    characters; `mb_strcut()` on stateful encodings re-encodes the cut as PHP does; `mb_encode_mimeheader()` folds
    lines as PHP does; the warnings of `mb_convert_encoding()` (objects) and `mb_convert_variables()` (other types,
    objects). The emoji tables are linked only into programs that name one of those encodings (module
    `mbstring_ext`).
  - mbstring, the last encodings ([results](docs/language/conformance.md#fourth-round-processes-streams-mbstring-csv);
    `ext/mbstring/tests` 77.6% to 88.8%): GB18030 with its four-byte codes and GB18030-2022, EUC-TW (CNS 11643 planes
    1, 2 and 14) and the JIS X 0213 family (EUC-JP-2004, SJIS-2004, ISO-2022-JP-2004, combining pairs included)
    decode, encode, check and cut as PHP does. Their tables come from php-src's libmbfl data
    (`tools/gen-mbstring.php --cjk`) and are linked only into programs that name the encoding (modules
    `mbstring_gb18030`, `mbstring_cns`, `mbstring_jis2004`); the encoders invert the decode tables at run time.
    Also: `mb_detect_encoding()` scores candidates with PHP's exact table of rare code points; `mb_convert_kana()`
    ports libmbfl's conversion; `mb_decode_mimeheader()` handles whitespace and broken encoded words as PHP does;
    `mb_encode_numericentity()` / `mb_decode_numericentity()` use PHP's 32-bit map arithmetic and errors; UCS-4
    passes any value and the UTF-16/32, UCS-2, UTF-7 and mobile UTF-8 encoders write surrogate code points as PHP
    does; SJIS-win's YEN SIGN and OVERLINE; UUENCODE output without a trailer; Turkish case mapping; `mb_ereg*`
    duplicate group names, POSIX basic syntax and PHP's regex cache rule (bug #72399); `mb_*` type errors and
    warnings report the caller as for a built-in function. `preg_*` accepts the `J`, `S` and `X` modifiers;
    `stripos()` names itself in its offset error.
  - CSV: `fgetcsv()` / `fputcsv()` / `str_getcsv()` port php_fgetcsv / php_fputcsv, with the PHP 8.6 deprecation
    when `$escape` is not given; `SplFileObject` / `SplTempFileObject` CSV methods match PHP.
  - `ArrayObject` / `ArrayIterator` over an object with private or protected properties see only what PHP sees.

- Image processing, a GD-compatible subset linked only when used ([docs](docs/language/image.md)):
  `imagecreatefromstring/jpeg/png/gif/bmp/tga`, `imagecreatetruecolor`, `imagecreate`, `imagesx/imagesy`,
  `imagecopyresampled` (libgd's resampler, pixel-identical to PHP's GD), `imagecopyresized`, `imagecopy`, `imagecrop`,
  `imagescale`, `imagerotate`, `imageflip`, `imagefilter` (negate, grayscale, brightness, contrast),
  `imagecolorallocate(alpha)` and the other color functions, `imagecolorat`, `imagesetpixel`, `imagefill`,
  `imagefilledrectangle`, `imagerectangle`, `imageline`, `imagealphablending`, `imagesavealpha`,
  `imagecolortransparent`, `imagejpeg/png/gif/bmp` to a file, a stream or the output. Codecs: the vendored stb_image /
  stb_image_write and a GIF writer, so it builds on Linux, macOS, Windows, Android and WebAssembly. No WebP or AVIF
  (`imagewebp()` does not exist, as in a PHP build whose GD has no libwebp).
- `getimagesize()`, `getimagesizefromstring()` (JPEG, PNG, GIF, BMP, WebP), `image_type_to_mime_type()`,
  `image_type_to_extension()`, `exif_imagetype()` and a minimal `exif_read_data()` (JPEG: IFD0, Exif and GPS tags such
  as `Orientation`).
- examples/blog: author profiles (migration `012_author_profiles`): `/authors/{slug}` with a Markdown bio, links, an
  avatar (square 64 and 256 px copies made with the image functions, no metadata) and the author's posts, paginated;
  `/admin/profile` edits them; post pages link the author. Tags: a `/tags` index with counts, paginated tag pages, a
  feed per tag (`/tags/{slug}/feed.xml`), unique and stable tag slugs (`C` and `C++`: `c`, `c-2`; `PHP` = `php`).
  SEO: `/sitemap.xml` (a sitemap index of 5000-address parts when larger), `Sitemap:` in `/robots.txt`, canonical
  links, descriptions from the excerpt, Open Graph and Twitter cards (`og:image`: the post's first image, the avatar,
  or a generated `/og-image.png`), JSON-LD `BlogPosting` / `Person` / `Blog`, `noindex` on the admin, login, search,
  errors and drafts, and `301` from a post's old slugs (migration `013_post_slug_history`).
- templates/blog (`phpn new blog`): `/sitemap.xml`, `/robots.txt`, a description, canonical link and Open Graph tags
  on every page, `noindex` on the admin, the login and drafts.
- examples/blog: comment moderation (migration `011_comment_moderation`, `COMMENT_MODERATION`, default on): new
  comments wait in `/admin/comments` (waiting / approved / spam tabs; approve, mark as spam, delete), only approved
  ones are shown and counted; the comment form now carries a CSRF token (from a signed visitor cookie, no session);
  comments are plain text with linked `http(s)` URLs instead of Markdown; the post's author is e-mailed about new
  comments through `Phpn\Mail` when `MAIL_DRIVER` is set.
- examples/blog: an Atom feed at `/atom.xml` next to RSS (`/feed.xml`), both with absolute links inside the post
  HTML, the post's last-edit date, `Last-Modified` / `304`, and characters XML forbids removed; both announced with
  `<link rel="alternate">`.
- examples/blog: search results mark the words found (`<mark>`) in the title, the tags and an escaped snippet of the
  text, for FTS5 and the `LIKE` / `ILIKE` fallback alike.
- `phpn new blog`: the starter has RSS 2.0 and Atom feeds (`/feed.xml`, `/atom.xml`, `src/Feed.php`).
- examples/blog: uploaded JPEG and PNG images get 400 and 1200 pixel wide copies, turned upright from the EXIF
  orientation and without metadata, served through `srcset` with `width` / `height` on post pages and deleted with
  the post (migration `010_upload_variants`).
- References to object properties and static properties: `$r = &$obj->p`, `$obj->p = &$x`, `$x = &Cls::$s`,
  `Cls::$s = &$x` (`self::`, `static::`, `parent::`), references to elements of array properties
  (`$r = &$obj->arr['k']`), `foreach ($obj->arr as &$v)`, `foreach ($obj as &$v)` over an object's properties,
  `foreach (... as &$obj->p)` and properties or static properties passed to by-reference parameters (user functions,
  `sort()`, `preg_match()`, ...). The references survive `clone`, copy-on-write and `unset()` as in PHP.
- `list()` / `[...]` destructuring by reference (`[&$a, 'k' => &$obj->p] = $arr`, nested lists, `foreach ($rows as
  [&$x, $y])`).
- Typed properties bound to references check the writes made through the reference (`TypeError` "Cannot assign string
  to reference held by property A::$p of type int", increments past the int range), with coercion in non-strict files.
- The same reference forms inside eval() (the interpreter).
- Lazy objects (PHP 8.4): `ReflectionClass::newLazyGhost()`, `newLazyProxy()`, `resetAsLazyGhost()`,
  `resetAsLazyProxy()`, `initializeLazyObject()`, `markLazyObjectAsInitialized()`, `isUninitializedLazyObject()` and
  `getLazyInitializer()`, `ReflectionProperty::skipLazyInitialization()`, `setRawValueWithoutLazyInitialization()` and
  `isLazy()`, with the `SKIP_INITIALIZATION_ON_SERIALIZE` and `SKIP_DESTRUCTOR` options. Proxies forward to their real
  instance; `var_dump()`, `serialize()`, `json_encode()`, comparisons and clones follow PHP.
- `spl_autoload_register()`, `spl_autoload_unregister()`, `spl_autoload_functions()`, `spl_autoload_call()`, and the
  `$autoload` argument of `class_exists()`, `interface_exists()`, `trait_exists()` and `enum_exists()`: loaders run in
  order for class names that are unknown at compile time (`new $name`, eval'd code, classes an autoloader `eval()`s).
- `class_alias()`, resolved at compile time for constant arguments (aliases work for `new`, `instanceof`, static calls,
  type declarations and `extends`), at run time otherwise.
- `get_mangled_object_vars()`; `#[\AllowDynamicProperties]` turns off the dynamic property deprecation.

- `phpn new blog <dir> [--name "Title"] [--lang en,uz] [--no-docker]`: a small starter blog based on `examples/blog`
  (template in `templates/blog/`) — posts list and pages, admin login, create / edit / delete posts, SQLite
  with migrations, sessions and CSRF checks, layout templates, English and Uzbek texts, a Dockerfile (distroless,
  non-root), a README and `tests/BlogTest.php`. `phpn build && ./<dir>` runs it; the first start creates the
  database, an admin account (password printed) and a welcome post. `phpn new --help` lists the options.
- Tutorial [Your first blog](docs/tutorials/first-blog.md): install, `phpn new blog`, run, add a field, add a page,
  ship the binary, Docker image, Android (ARM64) build. `tests/scaffold-blog.php` checks the generated project over
  HTTP and applies the tutorial's steps (`--docker`: also builds and checks the image).
- Interactive `phpn new`: on a terminal, without a directory, it asks for the project directory, the template (a
  numbered list with descriptions), the languages (templates with `lang/`), a Dockerfile and the target platforms,
  shows a summary and asks before creating anything. Plain line input (numbers or names, Enter for the default), so
  it works in any console, Windows included. Nothing is asked when stdin is not a terminal, when `CI` is set or with
  `--no-interaction` / `-n`; `--interactive` / `-i` asks anyway (answers piped in).
- `phpn new` options for every template: `--lang en,uz` (blank, blog), `--docker` (the `phpn deploy:docker`
  Dockerfile for the templates without their own), `--platform native,web,android,...` (build commands in the next
  steps; each `template.json` lists its platforms).
- `phpn new --list` prints every template with its description (wrapped) and the old names that still work.
- `tests/scaffold-new.php`: template names and notices, the options, the questions (piped and on a pseudo-terminal),
  and every template created, built with `phpn build` and started (servers answer `GET /up`, the blog serves its
  home page).

- `tests/web-browser.php` (`php tests/run.php --target web --browser`): the generator, fiber and engine-stack tests
  in headless Chromium through Playwright, with JSPI and with ASYNCIFY; in the CI web job, with a JSPI run of the
  generator and fiber tests under node 24. `tests/run.php --web-async asyncify|jspi|auto`, and the test markers
  `web-only`, `web-asyncify` and `web-env NAME=value`.

- Symmetric cryptography on every target (native, Windows, Android, web) without libsodium or OpenSSL, in portable C
  (`runtime/mod_crypto.c`: ChaCha20, XChaCha20, XSalsa20, Poly1305, AES with AES-NI or a constant-time table scan,
  GHASH): ext/sodium's secret-key functions — `sodium_crypto_secretbox()` / `_open()`,
  `sodium_crypto_aead_xchacha20poly1305_ietf_*`, `sodium_crypto_aead_chacha20poly1305(_ietf)_*`,
  `sodium_crypto_aead_aes256gcm_*`, `sodium_crypto_auth()` / `_verify()`, `sodium_crypto_stream(_xchacha20)*`,
  `sodium_memcmp()`, `sodium_compare()`, `sodium_increment()`, `sodium_add()`, `sodium_memzero()`,
  `sodium_bin2hex()` / `hex2bin()`, `sodium_bin2base64()` / `base642bin()`, `sodium_pad()` / `unpad()`, the
  `*_keygen()` functions, `SodiumException` and the `SODIUM_*` constants — and `openssl_encrypt()` /
  `openssl_decrypt()` for AES-128/192/256 in GCM (tag, AAD, tag length), CBC, CTR and ECB, with
  `openssl_cipher_iv_length()`, `openssl_cipher_key_length()`, `openssl_get_cipher_methods()`, `openssl_digest()`,
  `openssl_random_pseudo_bytes()` and the `OPENSSL_*` flags. Results, exceptions and warnings match PHP byte for
  byte, checked with the official test vectors (`tests/cases/89_crypto_*`).
- `hash()` and `hash_hmac()` with `sha384` and `sha512`.
- The application key: `phpn key:generate [--show] [--force] [--rotate] [--env FILE]` writes `APP_KEY=base64:...`
  into the project's `.env`; `phpn new` gives every new project (all templates and `phpn new blog`) a `.env` with a
  new key. `Phpn\Encrypter` (versioned `v2:` payloads: XChaCha20-Poly1305 with a key id and an authenticated
  context), key rotation through `APP_PREVIOUS_KEYS` (`needsRotation()`, `rotate()`), signed values (`sign()` /
  `unsign()`) and signed URLs (`signUrl()` / `verifyUrl()`); `Phpn\AppKey`; `Cookie::attachSigned()` /
  `getSigned()` and `attachEncrypted()` / `getEncrypted()`. Docs: [Encryption and the application key](docs/server/security.md).

#### Example app: blog (`examples/blog`)

- Image uploads in the post editor: `POST /admin/uploads` (multipart/form-data, CSRF protected), with the Markdown
  inserted at the cursor by the editor's script (or shown to paste without JavaScript). Only JPEG, PNG, WebP and
  GIF are accepted, recognised by their bytes with width and height read from the headers; SVG, HTML, scripts and
  image/HTML polyglots are refused, files over `UPLOAD_MAX_MB` (default 5) get 413. Files get random names in
  `UPLOAD_DIR` (`/data/uploads` on the container's volume), are served from `/uploads/<name>` with their type, a
  year of immutable caching, `nosniff` and a sandboxing CSP, and are deleted with their post. No thumbnails: phpn
  has no image library, so images are scaled with CSS.
- Autosaved drafts: the editor saves its fields to `POST /admin/drafts` every 5 seconds and on blur, shows
  "Draft saved at ...", and reopening the editor offers to restore or discard a newer autosaved version (also
  without JavaScript).
- Two-factor authentication (`/admin/security`): TOTP (RFC 6238, SHA-1, 30 s, 6 digits) with an `otpauth://` URI
  and a QR code drawn as SVG by a small QR encoder in PHP (`src/QrCode.php`), a code step at login (`/login/2fa`)
  with replay protection and a limit of 5 attempts per 5 minutes, ten one-time recovery codes stored as SHA-256
  hashes, password confirmation to turn it off or replace the codes; `blog user:2fa-off <email>` and
  `blog 2fa:code <secret>` on the command line. Migrations `006_create_uploads`, `007_create_drafts`,
  `008_two_factor_auth`.
- `tests/blog.php` covers the three features, including the RFC 6238 test vectors and malicious uploads;
  `tests/blog-docker.sh` uploads an image in the container and checks that it survives a restart and a new
  container on the same volume.
- The example blog encrypts `users.totp_secret` with `APP_KEY` (bound to the user; migration
  `009_encrypt_totp_secrets` encrypts the plain secrets of earlier versions), signs the session cookie, has
  `./blog key:generate` and `./blog secrets:reencrypt` (key rotation), refuses to start with `APP_ENV=production`
  (the container image) without `APP_KEY` and generates one into `.env` in development. The starter blog of
  `phpn new blog` signs its session cookie the same way.
- Generators that yield by reference (`function &gen()`, also methods and closures): `yield $x`, `yield $k => $arr[$i]`,
  `yield $this->p` and `yield self::$s` give references, so `foreach (gen() as &$v)` changes the variable, element or
  property (and `$v` stays a reference to the last one after the loop); a value that is not a variable gives PHP's
  notice "Only variable references should be yielded by reference"; `foreach` by reference over a generator that
  yields by value throws PHP's `Exception`; `yield from` in such a generator is PHP's compile error.
- Generator methods and closures with by-reference parameters: the caller's variable, array element or property is
  kept by reference while the generator runs (also after the function that called it returned).
- `ReflectionClass::getStaticProperties()`, `getStaticPropertyValue()`, `setStaticPropertyValue()` (with the type
  check of a typed static property) and `getDefaultProperties()`, `ReflectionProperty::isInitialized()`, `getType()`,
  `hasType()`, `hasDefaultValue()`, `getDefaultValue()`, `isReadOnly()` and `isDefault()`; `ReflectionObject` lists
  and finds the object's dynamic properties.
- Compile-time checks of property declarations with PHP's fatal errors: traits that bring incompatible
  declarations of a property into a class, a default value that does not match the property's type ("Cannot use string as default value for property A::$x of type int", "Default value for property
  of type int may not be null. Use the nullable type ?int to allow null default value"), types a property cannot
  have (`void`, `never`, `callable`) and redeclarations in a subclass that change static, readonly or the type
  ("Type of B::$x must be int (as in class A)", "Type of B::$x must be omitted to match the parent definition in
  class A", "Cannot redeclare static A::$x as non static B::$x", ...).
- `tests/run.php`: "phpn-test: compile-error" marks a test that PHP rejects with a compile-time fatal error; it
  passes when phpn's build fails with the same message and line.

- `__destruct` runs when the last reference goes away, as in PHP: `unset()`, reassignment, a local going out of
  scope (return or exception), removing an array element or a property, temporaries (`new Foo;`,
  `(new Foo)->m()`, `f(new Foo)`), in PHP's order (an object, then what it referenced, depth first). Garbage cycles
  are destructed by `gc_collect_cycles()`, which returns PHP's count; at the end of the program the global variables
  release their objects from the last to the first, then the rest go in creation order (also after an uncaught
  exception). Only classes that declare a destructor pay for it; no reference counts were added. The timing is the
  same on native targets, Windows x64 and the web (ASYNCIFY and JSPI). A variable that holds the only reference to an
  object it created (or an array of them) releases it without a collection: a loop dropping 220000 objects runs in
  about 0.02 s (as PHP), instead of about 1 s.

### Changed

- Fatal errors are printed as PHP 8.5+ prints them, on stderr and with `PHPN_DISPLAY_ERRORS=1` alike: `in <file> on
  line <n>` and, while `fatal_error_backtraces` is on (the default; `ini_set()` / `ini_get()`, `phpn build -d
  fatal_error_backtraces=0`), the stack trace (`Stack trace:`, `#0 app.php(3): str_repeat()`, ..., `#N {main}`).
  This covers the memory limit, `trigger_error(..., E_USER_ERROR)` and every runtime fatal error; the builtin that
  raised the error is the trace's first frame (the generated code records the builtin it calls), arguments are shown
  when `zend.exception_ignore_args` is off. The trace is written from the call stack without allocating, so the
  memory limit error can print it from inside the allocator; as in PHP 8.6 that error shows only the innermost frame
  and discards the output buffers. `error_get_last()` in a shutdown function now returns the fatal error (with its
  `trace`, except for the memory limit). `tests/run.php`: "phpn-test: stderr" compares stderr too. php-src
  `Zend/tests`: 3540 to 3542 tests pass, `ext/standard/tests`: 2224 to 2225 (with the stream filter fix below).
- `json` gets most of its speed from before the `auto` collector mode back
  ([details](docs/internals/performance.md#json-and-the-default-collector-december-2026)), and `service` and `orm`
  keep their gains: the default mode goes back to stop-the-world at a major collection that frees more than half of
  what the minor collections promoted since the previous one (data that outlives a nursery but not the program,
  such as the trees of `json_decode()` in a loop), and tries again only after 4, 16, then 64 full collections; the
  generational modes keep transparent huge pages for the heap chunks (one page fault per 2 MB instead of 512); and
  the one-block small arrays have a block kind of their own, so the marking reads only the pointer payloads of
  their entries and skips their index.
  `json` 395 → 326 ms CPU time (1.73× PHP), `service` and `orm` unchanged (1.5× and 1.9× PHP, `service` peak RSS
  139 MB against PHP's 160 MB). Fixed: under `PHPN_GC_STRESS` the default mode could turn generational without the
  write-barrier fault handler (a crash).
- The default collector mode is now `auto` on Linux
  ([details](docs/internals/performance.md#service-memory-generational-default-and-small-arrays-december-2026)): it
  starts stop-the-world and becomes generational after a full collection that leaves at least 64 MB live
  (`PHPN_GC_AUTO_MIN`), so a server-like program keeps its heap near what is live instead of growing it by the
  threshold between collections. Nurseries that mostly survive are promoted whole without marking, and a program
  whose minor collections would rescan more than twice the nursery of old heap goes back to stop-the-world.
  `PHPN_GC=stw` keeps the previous behaviour. Arrays of up to 4 elements are one 256-byte block (header, entries and
  hash index). `service` peak RSS 311 → 137 MB (PHP 159 MB) and 1.53× faster than PHP; `orm` 2.0×; `json` uses about
  23% more CPU time than before (its decoded heap passes 64 MB and it runs generational).
- Programs with a big live heap are faster ([details](docs/internals/performance.md#orm-and-service-collector-heap-policy-and-array-lookups-december-2026)):
  the collector lets the heap grow up to 1.5× between collections while collecting takes much of the time
  (`PHPN_GC_GROWTH=N` fixes it), and the stop-the-world heap uses transparent huge pages on Linux (`PHPN_GC_HUGE=0`
  turns this off). Array literals with constant string keys are built from a precomputed hash index. Constant-key
  reads probe the index inline. Closures with class-typed parameters get direct property slots and bound calls.
  `parse_str()`, `number_format()` and `%.Nf` formatting are faster. CPU time vs before: `orm` −15%, `service` −14%,
  `format` −25%, `json` −21%.

- Object-oriented code is faster ([details](docs/internals/performance.md#object-oriented-code-december-2026)):
  property writes that hit the inline cache with a value of the right type are a store; type checks of parameters,
  return values and properties test the class inline; calls on `$this`, on parameters with a class type and on
  properties with a class type are bound at compile time when every compiled receiver class shares the method
  (checked at run time against classes declared by `eval()`); `static::` and `$class::` calls have an inline cache;
  arguments of exactly the declared scalar type are taken without a check; `[]` is a shared empty array; magic
  `__get`/`__set` lookups, dynamic property lookups and closure calls are cheaper. CPU time vs before: `props`
  −52%, `newobj` −33%, `dynamic` −35%, `oop` −26%, `calls` −19%, `binary_trees` −6%. Four micro-benchmarks
  (`props`, `calls`, `newobj`, `dynamic`) were added to `bench/`, and `bench/run.php` checks the output against
  `programs/<name>.expected` when there is one.
- `Phpn\Crypt` encrypts with XChaCha20-Poly1305 (`v2:` payloads) instead of HMAC-SHA-256 in counter mode; `v1.`
  payloads still decrypt and report `needsRotation()`. Two-factor secrets of `Phpn\TwoFactor` are bound to their
  column. Session cookies and signed URLs verify against `APP_PREVIOUS_KEYS` too.
- Deploying `examples/blog` needs `APP_KEY` (`fly secrets set APP_KEY=...`, or the `BLOG_APP_KEY` secret of the
  deploy workflow; without it the workflow generates one for an app that has none).

- Template names: `blog` is now the blog in one native binary (the starter that `phpn new blog <dir>` makes, which
  was also `--template blog-starter`; that name still works). The framework-style blog with the reader app (Markdown,
  tags, comments, RSS, a JSON API and a native app) is now `--template blog-reader`. `--template blog` and
  `--template blog-starter` print a one-line note about the change.

- Web: a program that can block (UI, `http()`, generators, fibers) is built twice, with JSPI and with ASYNCIFY,
  and runs the JSPI build (~1.28× faster) wherever the engine has it (Chrome/Edge 137+, node 24+), the ASYNCIFY
  build elsewhere; `--jspi` is no longer needed. A `.js` output becomes a loader for `<name>.jspi.js` and
  `<name>.asyncify.js` (a page already had one). Only one build is downloaded. `PHPN_WEB_JSPI=0` or
  `PHPN_WEB_ASYNC=asyncify` builds ASYNCIFY alone.


- Fibers can recurse and suspend much deeper. Web target (ASYNCIFY): a fiber switch unwinds the wasm locals into a
  scratch buffer sized for the stack beforehand, and a suspended fiber or generator keeps them in a buffer of their
  own size, instead of two fixed 256 KB (fiber) / 64 KB (generator) buffers; the GC's register scan uses the same
  scratch buffer instead of `emscripten_scan_registers` and its 64 KB. A fiber that collected garbage at depth used
  to abort at about 1100 PHP calls; it now goes as deep as its stack and the JavaScript engine's stack allow (about
  4300 with the default 1 MB, about 7000 with a larger `fiber.stack_size` in node's default engine stack, 28000 with
  `node --stack-size=4000`). Chains of `yield from` generators no longer abort past about 1600 (now bounded by
  memory: about 7000). Native targets: a fiber's stack is 8 MB of reserved address space (was 1 MB from the GC heap,
  which crashed at about 9300 calls; now about 72000 calls, then a catchable `Error`), mapped when the fiber starts
  and given back (to a pool of 8, else unmapped) when it finishes or is collected: making a fiber is about 4x faster
  natively and 6x on the web.
- `fiber.stack_size` ini setting (as in PHP): the size of a fiber's stack, set at build time
  (`phpn build -d fiber.stack_size=16M`) or with `ini_set()` before the fiber starts; default 8 MB on native
  targets, 1 MB on the web.

### Fixed

- macOS and iOS (arm64): a fiber with a small `fiber.stack_size` (256 KB) crashed instead of throwing "Maximum
  call stack size ... reached": its overflow reserve lay inside the guard page, which is 16 KB there; the reserve now
  starts above the guard page on every target.
- macOS: `ctype_alpha()` and the other `ctype_*()` functions answered true for bytes 0x80-0xFF (the runtime fell back
  to the `en_US.UTF-8` locale, where macOS classifies them as Latin-1 letters), which also broke
  `mb_encode_mimeheader()`'s Q encoding. The runtime now falls back to `C` as PHP does, a byte >= 0x80 is no character
  in a multibyte locale, and the Q encoder tests ASCII letters itself.
- `__destruct` after a caught exception: the frames the exception unwound are cleared (native x86-64 and AArch64),
  so the stale copies of the objects their destructors released no longer delay a later destructor when new frames
  are made there.
- iOS simulator builds (x86_64 slice): `mod_crypto.c` includes `<emmintrin.h>` itself, which clang modules require.
- Tests: `PHPN_GC_STRESS=5 php tests/run.php` (as CI runs it) honours `phpn-test: skip-mode`; `88_image_resample`
  accepts the pixels of a GD built with fused multiply-adds (Homebrew's libgd on arm64 macOS).
- Stream read filters go through the stream in 8 KB pieces (PHP's buckets) instead of loading the rest of it at
  once, so memory stays bounded (php-src `bug78902.phpt` failed with the 2 MB `memory_limit` it sets); a user filter
  sees 8192-byte pieces, then the closing call, as in PHP.
- `__destruct` inside functions on Linux and Android (x86-64 and AArch64): a stale copy of an object pointer that the C
  compiler left in a function's frame (a spill slot, an argument copy) could delay its destructor to a later
  statement, to the function's return or to the end (`gc_collect_cycles()` inside the function that made a cycle
  returned 0 on Android x86_64; a temporary dropped in a `try` block was destructed at the function's end). The check
  now finds the function's frame and the slots where it saved its caller's registers from the DWARF call frame
  information (`.eh_frame`), as it does on Windows with the unwind information, and counts only what the frame holds
  alive; the result is cached per call site, so checks cost about the same. Objects of several frames unwound by one
  exception are destructed innermost frame first, as in PHP. On the web, `gc_collect_cycles()` in a function now
  collects a cycle that goes through an object without a destructor (a stale copy of that object kept it).
  Regression test `95_destruct_native_frames`.
- `__destruct` inside functions on macOS (and iOS; x86-64 and arm64) gets the same exact frames: the check reads the
  function's compact unwind encoding from `__TEXT,__unwind_info` (`_dyld_find_unwind_sections()`) and decodes the
  frame-pointer frames that clang describes there without an FDE, and runs the DWARF interpreter on `__TEXT,__eh_frame`
  for the functions whose encoding points to an FDE. A stale pointer copy that the C compiler left in a function's
  frame no longer delays a destructor there; frames it cannot decode stay conservative. Checked off-target against
  Mach-O builds linked with `ld64.lld`; the macOS CI job runs the destructor tests on hardware
  ([details](docs/internals/runtime.md)).
- `parse_str()` throws `ValueError` for a string containing a NUL byte, as PHP 8.6 does.
- `array_pop()` copied the whole array on every call (O(n) per pop); it now removes the element in place.
- A closure created in a method and rebound to another class (`Closure::bind($fn, $obj, Other::class)`) read
  `$this->prop` at the slot of the original class.
- Writing to an untyped declared property after `unset()` did not call `__set()`.
- An arrow function at the top level of a file that uses `$this` (to be bound later with `Closure::bind()`) failed to
  compile with "Using $this when not in object context".
- `Phpn\Http\Server::listen(workers: N)` lost connections that arrived while it started: the supervisor's
  SO_REUSEPORT socket was closed once the workers were forked, resetting the connections the kernel had already queued
  on it. All the worker sockets are now opened before forking and each stays open in the worker that accepts from it.
  The tests `27_http_ws` (a pid-derived port that could be taken or shared; now port 0) and `41_ws_server` (arrow
  functions waited on a copy of `$log`, so every wait ran out its 5 s deadline and a slow first connection on a loaded
  machine failed the run) are reliable.
- php-src conformance, third round: 52.1% to 56.6% of a 3131-test sample of `Zend`, `tests/lang`, `ext/standard`,
  `ext/spl`, `ext/json`, `ext/date`, `ext/pcre`, `ext/mbstring` and `ext/ctype` (differential tests in
  `tests/cases/92_*.php`; numbers in [conformance](docs/language/conformance.md)):
  - `ctype_*()` follow PHP for integers (-128..255 as characters, others as digit strings, with the 8.1
    deprecation) and the C locale; `setlocale()` and `localeconv()` exist.
  - File and stream functions: stream contexts are resources with PHP's ids (`stream_context_create()`,
    `stream_context_set_option()`, `stream_context_get_params()`), `error_get_last()` / `error_clear_last()`,
    `include_path`, `fscanf()`, `dir()` / `Directory`, `chmod()` warnings, `ini_parse_quantity()`,
    `memory_reset_peak_usage()`.
  - `parse_ini_string()` / `parse_ini_file()`: a port of the Zend INI scanner and parser (sections, `x[] =`,
    `${VAR:-fallback}`, constants and `| & ^ ~ !` expressions, `INI_SCANNER_RAW` / `INI_SCANNER_TYPED`, PHP's syntax
    error messages).
  - String functions: `strip_tags()` (a port of PHP's state machine, allowed tags as a string or an array),
    `similar_text()`, `strrchr()`, `substr_count()` offset and length, `str_split('')`, `count_chars()` modes,
    `str_shuffle()`, `convert_uuencode()` / `convert_uudecode()`, `get_html_translation_table()`, `parse_str()`
    (PHP's key mangling), `preg_filter()`.
  - Deprecations PHP 8.6 raises for functions and constants (`E_STRICT`, `DATE_RFC7231`, `SUNFUNCS_*`,
    `assert_options()`, the `mb_ereg*` family, ...), labelled "Deprecated" when a library function reports them.
  - Library classes and functions written in another case (`new Datetime`) load their module; `Foo::class` keeps
    the spelling as written,
    `namespace\Foo` resolves against the current namespace.
  - `debug_print_backtrace()`; `#[\SensitiveParameter]` (`SensitiveParameterValue` in traces); the attribute
    classes `Attribute`, `ReturnTypeWillChange`, `AllowDynamicProperties`, `Override`, `Deprecated`, `NoDiscard`;
    generator frames in stack traces carry their arguments and the line they are suspended on.
  - `ArrayObject` / `ArrayIterator`: PHP's messages and deprecations (object backing storage, invalid offsets,
    modification during sorting, iterator class checks, callback errors, argument counts), `ARRAY_AS_PROPS`,
    serialization formats, `var_dump()` / `print_r()` / `var_export()` / `(array)` / `json_encode()` output.
  - Reading a declared untyped property after `unset()` calls `__get` / `__isset`, or warns "Undefined property"
    (it threw the typed-property "must not be accessed before initialization" error; a compound assignment such as
    `$this->p .= 'x'` read garbage).
- `ReflectionClass::getProperties()` lists static and instance properties in declaration order (they were listed
  instance properties first), and static properties report their declared default value.
- A function's `static` variable passed to a generator's by-reference parameter is shared with the generator (it was
  copied); `$r = &$static`, `$static = &$x` (for the rest of the call, as in PHP) and `[&$static]` work.
- The access level and final property errors of a redeclared property are reported on the line of the class, as PHP
  does.
- `Phpn\Crypt` with a key generated into the database (no `APP_KEY`): when the raw key began or ended with a space,
  tab, newline or NUL byte (about one key in twenty), the encrypter trimmed it and used another key, so `v1.` payloads
  and values signed with `Security` did not verify.
- `tests/run.php`: the marker `phpn-test: skip-mode VAR` skips the `--modes` that set VAR for one test
  (`86_web_fiber_depth` under `PHPN_GC_STRESS`, which no longer fits the 600 s run timeout).
- Arrays that contain themselves through a reference: `serialize()` recursed without end (a crash) and now writes
  PHP's `R:` back-references, which `unserialize()` turns back into references; `array_walk_recursive()` and
  comparisons of such arrays throw PHP's errors instead of crashing; sorting (`sort()`, `natcasesort()`, `usort()`,
  ...), `shuffle()`, `array_multisort()`, `array_shift()`, `array_unshift()` and `array_splice()` keep the references
  of the array's elements.
- A by-reference builtin or function called by name (`$f = 'sort'; $f($a);`) got a copy of its argument.
- Dumps of a reference cycle longer than the recursion guard table are cut with `*RECURSION*` instead of running on.
- `tests/run.php` and `tools/phpt.php` stop a test program that writes more than 16 MB of output (`--max-output`) or
  runs too long (`--timeout`), report it as "output limit" / "timeout", cap the size of files a .phpt test writes
  (`--max-file`) and remove their temporary directories when they end.
- Typed properties: `++`/`--` past the int range and compound assignments (`$o->i += 1.5`) on a typed property that
  is not a reference now throw PHP's `TypeError` (also for static properties); an int default of a `float` property
  is a float; a typed static property without a default is uninitialized ("must not be accessed before
  initialization") instead of null.
- Generator functions with by-reference parameters compile (they were a compile error) and keep the caller's
  variable by reference.
- `static $x = expr;` with a non-constant initializer (PHP 8.3) compiles and runs the initializer once.
- Anonymous classes have PHP's whole name (`class@anonymous`, NUL, file, line) in `get_class()`, `::class`,
  `var_dump()` and error messages.
- Property reads in one expression (`$a->x + $b->y`) run their `__get` calls left to right; `isset()` / `??` /
  `empty()` call `__isset` before `__get`; lazy proxies share the magic method guards with their real instance and
  run their own `__get`/`__set` for properties the real instance lacks; `foreach` by reference and `array_walk()`
  initialize a lazy object; `array_walk()` over an object gives PHP's deprecation and passes the properties by
  reference; `array_splice()` takes an object replacement as its properties; `ReflectionProperty::__toString()`.
  php-src `Zend/tests/lazy_objects`: 177 -> 195 of 228 tests pass.
- A `for` loop whose function body is generated twice (numeric specialization) lost its condition the second time;
  an argument passed by reference to a variadic by-value parameter stayed a reference in the array; the eval()
  interpreter read an AST property that compiled code had made a reference as null.

- Comparing objects with uninitialized typed properties; `__sleep()` naming an uninitialized property (skipped) or a
  missing one (warning).
- Recursion that uses up the stack of a fiber or a generator throws a catchable `Error` ("Maximum call stack size
  of N bytes reached. Infinite recursion?", as PHP does in a fiber) instead of crashing (native) or overwriting
  memory (web); the fiber or generator goes on.
- Web: recursion deeper than the JavaScript engine's stack (about 7800 PHP calls in Chrome and node) ended the
  program with a `RangeError`. A deep PHP call now asks the engine for room first and throws PHP's catchable
  `Error` ("Maximum call stack size of the JavaScript engine reached. Infinite recursion?"); where the `RangeError`
  comes all the same (a builtin recursing, or JSPI), a fiber or generator ends with that `Error` thrown in the code
  that resumed it, and the main program ends as with an uncaught `Error` (exit status 255). The main C stack of a
  web build is checked too (deep recursion through `try` blocks overwrote memory below it).
- Web: fibers dropped while suspended were never collected (their saved wasm locals were scanned as GC roots), so
  a program that abandoned suspended fibers ran out of memory.

## [0.1.0] - 2026-12-09

The first release. `phpn --version` prints `phpn 0.1.0 (PHP 8.6.0)`: the phpn release, then the PHP version that
compiled programs report.

### Added

#### Compiler

- Ahead-of-time compiler from PHP to C to a native binary; no PHP interpreter at run time. The compiler itself runs on
  PHP 8.1+ and needs GCC or Clang (plus the NDK, mingw-w64, emcc or Xcode for the other targets).
- Type inference: `int`/`float` locals and parameters compile to `int64_t`/`double`; compile errors with line and
  column before anything runs (`phpn check`, also as JSON for editors).
- Commands: `build`, `run`, `check`, `dev` (hot reload, `-O0` program code), `test`, `doctor` (checks the toolchains of
  each target), `profile` (sampling profiler with flame graphs), `lsp` and `dap` (language server and gdb-based debug
  adapter; VS Code extension in `editors/vscode`).

#### PHP compatibility

- Targets PHP 8.6: built programs report `PHP_VERSION` `8.6.0` and `PHP_VERSION_ID` `80600`.
- Language features through 8.6: enums, readonly, match, named arguments, first-class callables, property hooks and
  asymmetric visibility (8.4), the pipe operator, clone-with and `#[\NoDiscard]` (8.5), partial function application
  (8.6), generators, fibers, closures, traits, namespaces, references (including array element references),
  exceptions, `$$var` and `goto`. Lazy objects are not supported.
- Standard library: strings, arrays, math, JSON, PCRE (`preg_*` via PCRE2), DateTime and time zones, serialize,
  output buffering, streams and files, sockets, processes, bcmath, `Random\Randomizer`, ext/uri, and intl
  (NumberFormatter, IntlDateFormatter, MessageFormatter, Collator, Normalizer, Transliterator, IntlBreakIterator,
  Spoofchecker, IntlChar) from generated tables, without ICU.
- Differential test suite: each `tests/cases/*.php` program runs under PHP 8.6 and under phpn and the outputs are
  compared, on every target.
- `eval()` and dynamic `include`: paths and code known at build time are compiled in; an optional run-time interpreter
  (bytecode VM) handles code that exists only at run time. Twig templates and Carbon translations work.

#### Targets

- Linux x86_64 (ELF), macOS (Mach-O, `.app` and `.dmg`), Windows x64 (static `.exe` via mingw-w64, Inno
  Setup script).
- Android ARM64 and x86_64: APK and AAB with release signing, icons, permissions and versions; static binaries; hot
  reload on a device or emulator.
- iOS (experimental): `phpn ios` exports an Xcode project (XcodeGen), built and signed on a Mac.
- Web: WebAssembly via Emscripten, `.html` + `.js` + `.wasm`, canvas UI, IndexedDB storage, installable PWA with an
  offline service worker; `phpn serve-web` with live reload; ASYNCIFY only when the program can block, optional JSPI.

#### UI toolkit

- Screens written as `.tpl` templates (`views/`) with stores, state, routing, forms, gestures, animations, dialogs,
  bottom sheets, tabs, virtual lists, images, date pickers, maps, and native platform views (`{webview}`, `{video}`).
- Backends: X11/cairo (Linux), Win32 and WebView2 (Windows), Cocoa and MapKit (macOS/iOS), Android, canvas (web), and a
  headless renderer for tests.
- Stylesheets (`styles.php`) with classes, states, breakpoints, dark mode and utility classes; themes; i18n;
  right-to-left layouts; accessibility labels; text input with IME support; notifications.

#### Server and data

- `Phpn\Server`: event-loop HTTP server with keep-alive, multi-process workers, WebSocket, routing with named routes,
  middleware groups, throttling, `routes/web.php` and `routes/api.php`, `config/` with `.env`.
- PDO for SQLite, PostgreSQL and MySQL; `Phpn\Model` ORM with relations (including through and polymorphic),
  eager loading, scopes, soft deletes, timestamps, pagination, collections, API resources, factories and seeders;
  schema builder and migrations (`phpn migrate`, `migrate:rollback`, `migrate:status`, `migrate:fresh`, `db:seed`).
- Auth (bcrypt, sessions, CSRF, tokens, OAuth, two-factor), mail, queued jobs and a scheduler, push notifications,
  real-time broadcasting (Pusher-protocol server, Echo clients).
- HTTP client (`http()`, also async), HTTPS through mbedTLS, WebSocket client, offline request queue and sync.
- Scaffolding: `phpn new` with templates (blank, blog, chat, crud, api), `make:*` generators, `make:crud`,
  `route:list`.

#### Packages

- Composer-compatible package manager: `phpn add`, `remove`, `install`, `update`, `outdated` with Packagist, Composer
  and VCS repositories, a lock file, and PSR-4 autoloading compiled ahead of time.

#### Runtime

- Garbage collector: stop-the-world marking with parallel marker threads, an incremental mode with a page-protection
  write barrier (`PHPN_GC=incremental`) and a generational mode; `PHPN_GC_STRESS` and statistics for testing.
- Binary size: a hello world is about 227 KB on x86-64 Linux (dead builtins dropped with `--gc-sections`, stripped by
  default; `"functions": "all"` keeps every builtin callable by name).
- Performance: faster than the PHP 8.6 CLI on most of `bench/` (for example fib 4.6x, mandelbrot 4.9x, binary_trees
  3.1x natively); see `docs/internals/performance.md`.

#### Release and deployment

- `phpn package` (Linux `.desktop`/AppDir, Windows Inno Setup, macOS `.dmg`), server deployment (`phpn deploy:docker`,
  `deploy:systemd`, `deploy:fly`, `phpn deploy` over SSH), signed automatic updates (`Phpn\Update`, `phpn release:feed`).
- A self-hostable playground service and a documentation site with an examples gallery.
- Release archives `phpn-0.1.0.tar.gz` and `phpn-0.1.0.zip` with the toolchain, and `SHA256SUMS`
  (see `docs/install.md`).

[Unreleased]: https://github.com/abbosjon-dev/phpn/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/abbosjon-dev/phpn/releases/tag/v0.1.0
