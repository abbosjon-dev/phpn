<?php

declare(strict_types=1);

/**
 * End-to-end test of examples/blog: builds the binary, migrates and seeds a temporary SQLite database, starts the
 * server on a free port and checks the site (comments and their moderation, search, the RSS and Atom feeds, tags,
 * author pages, the sitemap, robots.txt, meta tags, Open Graph, JSON-LD, slug redirects), the admin (image uploads,
 * autosave, two-factor authentication, the author profile and avatar), the
 * API, the RSS feed and the health check over HTTP; also the application key (APP_KEY: encrypted 2FA secrets, signed
 * session cookies, key rotation, no start in production without it).
 *
 *   php tests/blog.php                       # SQLite (builds the binary: about a minute)
 *   php tests/blog.php --bin /path/to/blog   # an existing binary
 *   php tests/blog.php --pgsql postgres://phpn:phpn@127.0.0.1:5432/phpn_test
 *                                            # also migrate + seed + check on PostgreSQL (the blog's tables in that
 *                                            # database are dropped first)
 */

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$opt = static function (string $name) use ($args): ?string {
    $i = array_search("--$name", $args, true);
    return $i === false ? null : ($args[$i + 1] ?? null);
};
$tmp = sys_get_temp_dir() . '/phpn-blog-test-' . getmypid();
@mkdir($tmp, 0777, true);
$server = null;
register_shutdown_function(static function () use ($tmp, &$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (!getenv('PHPN_KEEP_TMP')) {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
});

$pass = $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . substr($detail, 0, 600)) . "\n";
    $ok ? $pass++ : $fail++;
}

function has(string $hay, string ...$needles): bool
{
    foreach ($needles as $n) {
        if (!str_contains($hay, $n)) {
            echo "     missing: $n\n";
            return false;
        }
    }
    return true;
}

/** runs the blog binary with $env added to the environment, in $GLOBALS['cwd'] (default: the temporary directory): [exit code, output] */
function blog(string $bin, array $env, string ...$args): array
{
    $p = proc_open([$bin, ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
        $GLOBALS['cwd'] ?? $GLOBALS['tmp'], $env + getenv());
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($p), $out];
}

// ---- build
$bin = $opt('bin');
if ($bin === null) {
    $bin = "$tmp/blog";
    $t = microtime(true);
    exec(PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn") . ' build ' . escapeshellarg("$root/examples/blog/blog.php")
        . ' -o ' . escapeshellarg($bin) . ' 2>&1', $out, $code);
    check(sprintf('build examples/blog (%.0f s, %.1f MB)', microtime(true) - $t, is_file($bin) ? filesize($bin) / 1e6 : 0), $code === 0 && is_file($bin), implode("\n", $out));
    if ($code !== 0) {
        exit(1);
    }
}

$adminEmail = 'editor@example.com';
$adminPassword = 'correct horse battery';
$apiToken = 'test-token-' . bin2hex(random_bytes(8));
$appKey = 'base64:' . base64_encode(random_bytes(32));
$env = [
    'APP_KEY' => $appKey,
    'APP_PREVIOUS_KEYS' => '',
    'APP_ENV' => 'development',
    'DATABASE_URL' => "sqlite:$tmp/blog.db",
    'ADMIN_EMAIL' => $adminEmail,
    'ADMIN_PASSWORD' => $adminPassword,
    'API_TOKEN' => $apiToken,
    'COMMENT_LIMIT' => '3/60',
    'POSTS_PER_PAGE' => '5',
    'LOG_REQUESTS' => '0',
    'BLOG_TITLE' => 'Test blog',
    'UPLOAD_DIR' => "$tmp/uploads",
    'UPLOAD_MAX_MB' => '1',
    'IMPORT_MAX_MB' => '2',
    'COMMENT_MODERATION' => '1',
    'MAIL_DRIVER' => 'log', // notifications: .eml files in MAIL_DIR
    'MAIL_DIR' => "$tmp/storage/mail",
    'MAIL_FROM' => 'Test blog <blog@example.com>',
    'VIEW_FLUSH_SECONDS' => '0', // views written at once (the default batches them for 10 seconds)
];
@mkdir("$tmp/storage", 0777, true);

// ---- command line
[$code, $out] = blog($bin, $env, 'help');
check('blog help', $code === 0 && has($out, 'serve', 'migrate', 'seed', 'user:create'));
[$code, $out] = blog($bin, $env, 'frobnicate');
check('unknown command: exit 1', $code === 1 && has($out, 'Unknown command'));
[$code, $out] = blog($bin, $env, 'migrate');
check('migrate', $code === 0 && has($out, '001_create_users', '005_posts_full_text_search', '006_create_uploads', '007_create_drafts', '008_two_factor_auth',
    '009_encrypt_totp_secrets', '010_upload_variants', '011_comment_moderation', '012_author_profiles', '013_post_slug_history', '014_post_status_and_schedule', '015_post_cover_image', '016_post_views', '017_post_gallery', '018_moderation_and_notifications',
    '019_translations_roles_activity_log')
    && !str_contains($out, 'warning'), $out);
$fts = str_contains($out, 'FTS5');
[$code, $out] = blog($bin, $env, 'migrate');
check('migrate again: nothing to do', $code === 0 && has($out, 'Nothing to migrate'), $out);
[$code, $out] = blog($bin, $env, 'migrate:status');
check('migrate:status', $code === 0 && !str_contains($out, 'pending') && substr_count($out, "\n") === 19, $out);
[$code, $out] = blog($bin, $env, 'seed');
check('seed (with the Uzbek translations of three posts)', $code === 0 && has($out, 'Seeded 13 posts', 'Translations: 3 (uz).', $adminEmail) && !str_contains($out, $adminPassword), $out);
[$code, $out] = blog($bin, $env, 'seed');
check('seed again: nothing seeded', $code === 0 && has($out, 'already has posts'), $out);
[$code, $out] = blog($bin, $env + ['BLOG_PASSWORD' => 'short'], 'user:create', 'x@example.com');
check('user:create: password too short', $code === 1 && has($out, 'at least 8'), $out);

// ---- the application key
[$code, $out] = blog($bin, $env, 'key:generate', '--show');
check('key:generate --show: base64: + 32 bytes, nothing written', $code === 0 && preg_match('~^base64:[A-Za-z0-9+/]{43}=\n$~', $out) === 1
    && strlen(base64_decode(substr(trim($out), 7))) === 32 && !is_file("$tmp/.env"), $out);
$prodEnv = ['APP_ENV' => 'production', 'APP_KEY' => ''] + $env;
[$code, $out] = blog($bin, $prodEnv, 'serve', '--port', '1');
check('production without APP_KEY: serve refuses to start', $code === 1 && has($out, 'APP_KEY is not set', 'refusing to start') && !is_file("$tmp/.env"), $out);
@mkdir("$tmp/dev");
$cwd = "$tmp/dev";
[$code, $out] = blog($bin, ['APP_KEY' => '', 'DATABASE_URL' => "sqlite:$tmp/dev/dev.db"] + $env, 'migrate');
$devEnv = (string)@file_get_contents("$tmp/dev/.env");
check('development without APP_KEY: a key is generated into .env, with a warning', $code === 0 && has($out, 'warning: APP_KEY was not set', 'Migrated:')
    && preg_match('~^APP_KEY=base64:[A-Za-z0-9+/]{43}=$~m', $devEnv) === 1 && (fileperms("$tmp/dev/.env") & 0777) === 0600, $out . $devEnv);
[$code, $out] = blog($bin, ['APP_KEY' => '', 'DATABASE_URL' => "sqlite:$tmp/dev/dev.db"] + $env, 'migrate');
check('... and used from then on (no new key)', $code === 0 && !str_contains($out, 'warning') && file_get_contents("$tmp/dev/.env") === $devEnv, $out);
[$code, $out] = blog($bin, ['APP_KEY' => ''] + $env, 'key:generate');
check('key:generate keeps an existing key', $code === 1 && has($out, 'already has an APP_KEY') && file_get_contents("$tmp/dev/.env") === $devEnv, $out);
[$code, $out] = blog($bin, ['APP_KEY' => ''] + $env, 'key:generate', '--rotate');
$rotated = (string)file_get_contents("$tmp/dev/.env");
preg_match('~^APP_KEY=(.*)$~m', $devEnv, $m1);
preg_match('~^APP_KEY=(.*)$~m', $rotated, $m2);
check('key:generate --rotate: new key, the old one in APP_PREVIOUS_KEYS', $code === 0 && has($out, 'secrets:reencrypt')
    && ($m2[1] ?? '') !== ($m1[1] ?? '') && str_contains($rotated, 'APP_PREVIOUS_KEYS=' . ($m1[1] ?? '-')), $out . $rotated);
$cwd = null;

// ---- TOTP: RFC 6238 appendix B test vectors (SHA-1, the 20-byte ASCII key "12345678901234567890", 8 digits),
// computed by the compiled Blog\Totp (`blog 2fa:code`) and by totp() of this test, which logs in with it below
$rfcSecret = base32_encode('12345678901234567890');
$vectors = [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924',
    2000000000 => '69279037', 20000000000 => '65353130'];
$got = [];
foreach ($vectors as $t => $want) {
    [, $out] = blog($bin, $env, '2fa:code', $rfcSecret, '--time', (string)$t, '--digits', '8');
    $got[$t] = trim($out);
}
check('TOTP: RFC 6238 test vectors (blog 2fa:code)', $got === array_map('strval', $vectors), json_encode($got));
check('TOTP: RFC 6238 test vectors (this test\'s totp())', array_map(fn ($t) => totp($rfcSecret, $t, 8), array_keys($vectors)) === array_values($vectors));
[, $out] = blog($bin, $env, '2fa:code', $rfcSecret, '--time', '59');
check('TOTP: 6 digits by default (RFC 4226 truncation)', trim($out) === '287082', $out);

// ---- server
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)stream_socket_get_name($probe, false), strrpos((string)stream_socket_get_name($probe, false), ':') + 1);
fclose($probe);
$server = proc_open([$bin, 'serve', '--port', (string)$port, '--workers', '2'], [0 => ['file', '/dev/null', 'r'],
    1 => ['file', "$tmp/server.log", 'w'], 2 => ['file', "$tmp/server.log", 'a']], $pipes, $tmp, $env + getenv());
$up = false;
for ($i = 0; $i < 200 && !$up; $i++) {
    usleep(50000);
    $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2);
    if ($c) {
        fclose($c);
        $up = true;
    }
}
check("server listens on port $port (2 workers)", $up, (string)@file_get_contents("$tmp/server.log"));
if (!$up) {
    exit(1);
}

/** @var array<string, string> $jar cookies */
$jar = [];

/**
 * One HTTP request. $body: string (form-encoded or JSON) or array (form fields).
 * @return array{status: int, headers: array<string, list<string>>, body: string}
 */
function http(string $method, string $path, string|array|null $body = null, array $headers = [], bool $cookies = true): array
{
    global $port, $jar;
    if (is_array($body)) {
        $body = http_build_query($body);
        $headers['Content-Type'] ??= 'application/x-www-form-urlencoded';
    }
    $headers += ['Host' => "127.0.0.1:$port", 'Connection' => 'close', 'Accept-Language' => 'en'];
    if ($cookies && $jar) {
        $headers['Cookie'] = implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($jar), $jar));
    }
    if ($body !== null) {
        $headers['Content-Length'] = (string)strlen($body);
    }
    $req = "$method $path HTTP/1.1\r\n";
    foreach ($headers as $k => $v) {
        $req .= "$k: $v\r\n";
    }
    $s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
    stream_set_timeout($s, 10);
    fwrite($s, $req . "\r\n" . ($body ?? ''));
    $raw = stream_get_contents($s);
    fclose($s);
    [$head, $content] = explode("\r\n\r\n", $raw, 2) + [1 => ''];
    $lines = explode("\r\n", $head);
    $status = (int)(explode(' ', $lines[0])[1] ?? 0);
    $h = [];
    foreach (array_slice($lines, 1) as $l) {
        [$k, $v] = array_map('trim', explode(':', $l, 2)) + [1 => ''];
        $h[strtolower($k)][] = $v;
    }
    if ($cookies) {
        foreach ($h['set-cookie'] ?? [] as $c) {
            [$pair] = explode(';', $c);
            [$k, $v] = explode('=', $pair, 2);
            if ($v === '' || str_contains($c, 'Max-Age=0')) {
                unset($jar[$k]);
            } else {
                $jar[$k] = $v;
            }
        }
    }
    return ['status' => $status, 'headers' => $h, 'body' => $content];
}

function header_of(array $r, string $name): string
{
    return $r['headers'][strtolower($name)][0] ?? '';
}

/** the CSRF token in a page's form */
function csrf(string $html): string
{
    return preg_match('/name="_token" value="([0-9a-f]{64})"/', $html, $m) ? $m[1] : '';
}

/**
 * A multipart/form-data body: [body, Content-Type]. $files: field => [file name, content type, bytes].
 * @return array{0: string, 1: string}
 */
function multipart(array $fields, array $files): array
{
    $b = 'test' . bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $k => $v) {
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
    }
    foreach ($files as $k => [$name, $type, $data]) {
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"; filename=\"$name\"\r\nContent-Type: $type\r\n\r\n$data\r\n";
    }
    return [$body . "--$b--\r\n", "multipart/form-data; boundary=$b"];
}

/** a real (decodable) RGB PNG of $w x $h: a diagonal gradient */
function png(int $w, int $h): string
{
    $raw = '';
    for ($y = 0; $y < $h; $y++) {
        $raw .= "\0";
        for ($x = 0; $x < $w; $x++) {
            $raw .= chr(194) . chr((int)(65 + 120 * $x / max(1, $w - 1))) . chr((int)(12 + 200 * $y / max(1, $h - 1)));
        }
    }
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');
}

/**
 * The messages the log driver wrote (MAIL_DRIVER=log: one .eml file each in MAIL_DIR), oldest first: To, the decoded
 * subject, the headers, the decoded text and HTML parts and the file.
 * @return list<array{to: string, subject: string, headers: string, text: string, html: string, file: string}>
 */
function mails(string $dir): array
{
    $files = glob("$dir/*.eml") ?: [];
    sort($files);
    return array_map(static fn (string $f): array => parse_eml((string)file_get_contents($f)) + ['file' => $f], $files);
}

/** @return array{to: string, subject: string, headers: string, text: string, html: string} */
function parse_eml(string $mime): array
{
    [$headers, $body] = explode("\r\n\r\n", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $mime)), 2) + [1 => ''];
    $headers = str_replace("\r\n", "\n", $headers);
    $header = static fn (string $name): string => preg_match('/^' . $name . ': (.*)$/mi', $headers, $m) ? trim($m[1]) : '';
    $decode = static fn (string $part): string => (string)base64_decode(str_replace(["\r", "\n"], '', $part));
    $text = $html = '';
    if (preg_match('/boundary="([^"]+)"/', $headers, $bm)) {
        foreach (explode('--' . $bm[1], $body) as $part) {
            [$ph, $pb] = explode("\r\n\r\n", $part, 2) + [1 => ''];
            if (str_contains($ph, 'text/plain')) {
                $text = $decode($pb);
            } elseif (str_contains($ph, 'text/html')) {
                $html = $decode($pb);
            }
        }
    } else {
        $text = str_contains($headers, 'base64') ? $decode($body) : $body;
    }
    return ['to' => $header('To'), 'subject' => (string)iconv_mime_decode($header('Subject'), 0, 'UTF-8'), 'headers' => $headers, 'text' => $text, 'html' => $html];
}

function base32_encode(string $bytes): string
{
    $bits = '';
    foreach (str_split($bytes) as $c) {
        $bits .= sprintf('%08b', ord($c));
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

/** RFC 6238 TOTP (HMAC-SHA-1, 30 s), independent of the blog's implementation */
function totp(string $base32, int $time, int $digits = 6): string
{
    $bits = '';
    foreach (str_split(strtoupper($base32)) as $c) {
        $bits .= sprintf('%05b', strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $c));
    }
    $key = implode('', array_map(fn ($b) => chr(bindec($b)), array_filter(str_split($bits, 8), fn ($b) => strlen($b) === 8)));
    $h = hash_hmac('sha1', pack('J', intdiv($time, 30)), $key, true);
    $o = ord($h[19]) & 15;
    $v = (unpack('N', substr($h, $o, 4))[1] & 0x7FFFFFFF) % 10 ** $digits;
    return str_pad((string)$v, $digits, '0', STR_PAD_LEFT);
}

// ---- public pages
$r = http('GET', '/');
check('home: 200, HTML, 5 posts', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'text/html')
    && substr_count($r['body'], '<article class="card">') === 5 && has($r['body'], 'One binary, zero dependencies', 'Test blog'));
check('home: pager (page 1 of 3, link to ?page=2)', has($r['body'], 'Page 1 of 3', 'href="/?page=2"'));
check('home: tag cloud', has($r['body'], 'href="/tags/deployment"'));
check('home: no session cookie for visitors', !isset($r['headers']['set-cookie']) && $jar === []);
check('security headers', has(header_of($r, 'content-security-policy'), "default-src 'self'") && header_of($r, 'x-frame-options') === 'DENY'
    && header_of($r, 'x-content-type-options') === 'nosniff');
check('draft not listed', !str_contains($r['body'], 'Ideas for the next posts'));
$r2 = http('GET', '/?page=2');
check('page 2: other posts', $r2['status'] === 200 && substr_count($r2['body'], '<article class="card">') === 5
    && !str_contains($r2['body'], 'One binary, zero dependencies') && has($r2['body'], 'Page 2 of 3', 'href="/"', 'href="/?page=3"'));
$r3 = http('GET', '/?page=999');
check('page 999 -> the last page (2 posts)', $r3['status'] === 200 && substr_count($r3['body'], '<article class="card">') === 2 && has($r3['body'], 'Page 3 of 3'));
$r = http('GET', '/?page=abc');
check('page=abc -> page 1', $r['status'] === 200 && has($r['body'], 'Page 1 of 3'));

$r = http('GET', '/posts/writing-posts-in-markdown');
check('post page: Markdown rendered', $r['status'] === 200 && has($r['body'], '<h3 id="supported-syntax">Supported syntax</h3>',
    '<pre><code class="language-php">', '<strong>Bold</strong>', '<del>strike-through</del>', '<code>&lt;script&gt;</code>',
    'href="https://github.com/abbosjon-dev/phpn" rel="nofollow noopener"', '<title>Writing posts in Markdown · Test blog</title>'));
check('post page: comments (plain text, URLs linked) and the form', has($r['body'], 'Ravi',
    'links work: <a href="https://github.com/abbosjon-dev/phpn" rel="nofollow ugc noopener">https://github.com/abbosjon-dev/phpn</a>.</p>',
    '<p>And *stars* stay stars.</p>', 'name="author"', 'name="website"', 'name="_token"'));
check('feeds: RSS and Atom announced in the layout (absolute URLs)', has($r['body'],
    "<link rel=\"alternate\" type=\"application/rss+xml\" title=\"Test blog (RSS)\" href=\"http://127.0.0.1:$port/feed.xml\">",
    "<link rel=\"alternate\" type=\"application/atom+xml\" title=\"Test blog (Atom)\" href=\"http://127.0.0.1:$port/atom.xml\">"));
check('post page: only approved comments (the seeded pending and spam ones are hidden)', !str_contains(http('GET', '/posts/comments-validation-and-rate-limits')['body'], 'Cheap Pills')
    && !str_contains(http('GET', '/posts/comments-validation-and-rate-limits')['body'], 'Mira'));
$r = http('GET', '/posts/no-such-post');
check('unknown post: 404 HTML page', $r['status'] === 404 && str_starts_with(header_of($r, 'content-type'), 'text/html') && has($r['body'], 'does not exist'));
$r = http('GET', '/posts/ideas-for-the-next-posts');
check('draft: 404 for visitors', $r['status'] === 404);
$r = http('GET', '/tags/security');
check('tag page', $r['status'] === 200 && has($r['body'], 'Posts tagged “security”', 'Sessions without a framework') && !str_contains($r['body'], 'RSS still matters'));
$r = http('GET', '/tags/nope');
check('unknown tag: 404', $r['status'] === 404);
$r = http('DELETE', '/');
check('wrong method: 405 with Allow', $r['status'] === 405 && header_of($r, 'allow') === 'GET');
$r = http('GET', '/search/');
check('trailing slash: 301', $r['status'] === 301 && header_of($r, 'location') === '/search');

// ---- search
$r = http('GET', '/search?q=compil');
check('search: prefix match ("compil" finds compiled/compiler)' . ($fts ? ' with FTS5' : ' with LIKE'),
    $r['status'] === 200 && has($r['body'], 'One binary, zero dependencies', 'Full-text search with SQLite FTS5'));
$r = http('GET', '/search?q=' . rawurlencode('sqlite bm25'));
check('search: every word must match', $r['status'] === 200 && has($r['body'], '1 result for', 'href="/posts/full-text-search-with-sqlite-fts5"'));
$r = http('GET', '/search?q=xylophone');
check('search: no results', $r['status'] === 200 && has($r['body'], 'Nothing found for “xylophone”'));
$r = http('GET', '/search?q=' . rawurlencode('"NEAR( ^*'));
check('search: FTS syntax in the query is harmless', $r['status'] === 200);
$r = http('GET', '/search?q=web');
check('search: draft never found', $r['status'] === 200 && !str_contains($r['body'], 'Ideas for the next posts'));
$r = http('GET', '/search?q=a');
check('search: pagination keeps the query', $r['status'] === 200 && (str_contains($r['body'], 'href="/search?q=a&amp;page=2"') || !str_contains($r['body'], 'Page 1 of')));
$r = http('GET', '/search?q=%3Cscript%3E');
check('search: query escaped', !str_contains($r['body'], '<script>') && str_contains($r['body'], '&lt;script&gt;'));
$r = http('GET', '/search?q=compil');
check('search: the words found are marked in an escaped snippet (whole words: "compil" marks "compiler")', has($r['body'],
    '<p class="snippet">… triggers, results are ranked with bm25() and', '<mark>compil</mark> finds <mark>compiler</mark> and <mark>compiled</mark>',
    'source was <mark>compiled</mark> to C') && !str_contains($r['body'], '**'));
$r = http('GET', '/search?q=' . rawurlencode('SQLITE fts5'));
check('search: marks in the title and tags, any letter case', has($r['body'], 'Full-text search with <mark>SQLite</mark> <mark>FTS5</mark></a></h2>', '#<mark>sqlite</mark>'));
$r = http('GET', '/search?q=the');
$total = preg_match('~(\d+) results for “the”~', $r['body'], $tm) ? (int)$tm[1] : 0;
$pages = (int)ceil($total / 5);
$r2 = http('GET', "/search?q=the&page=$pages");
check('search: pagination (5 a page, the query kept, the last page has the rest)', $total > 5 && has($r['body'], "Page 1 of $pages", 'href="/search?q=the&amp;page=2"')
    && substr_count($r['body'], '<article class="card result">') === 5 && substr_count($r2['body'], '<article class="card result">') === $total - 5 * ($pages - 1)
    && has($r2['body'], "Page $pages of $pages"), "$total results");

// ---- comments: CSRF, validation, escaping, moderation, e-mail, rate limit
$post = '/posts/rss-still-matters';
$jar = [];
$r = http('GET', $post);
$ctoken = csrf($r['body']);
check('comment form: CSRF token of a signed visitor cookie (HttpOnly, SameSite=Lax), no session', $ctoken !== '' && isset($jar['blog_visitor'])
    && !isset($jar['blog_session']) && has(header_of($r, 'set-cookie'), 'blog_visitor=' . $ctoken . '.', 'HttpOnly', 'SameSite=Lax'), json_encode($r['headers']));
check('comment form: the same token while the cookie lasts', csrf(http('GET', $post)['body']) === $ctoken && !isset(http('GET', $post)['headers']['set-cookie']));
$comment = static fn (array $fields, array $headers = [], bool $cookies = true): array => http('POST', "$post/comments", $fields + ['_token' => $ctoken], $headers, $cookies);
$r = http('POST', "$post/comments", ['author' => 'Al', 'body' => 'No token here']);
check('comment without the CSRF token -> 419', $r['status'] === 419 && has($r['body'], 'The form has expired'));
$r = $comment(['author' => 'Al', 'body' => 'Token, no cookie'], [], false);
check('comment with the token but without the cookie -> 419', $r['status'] === 419);
$r = $comment(['author' => 'Al', 'body' => 'Wrong token', '_token' => str_repeat('0', 64)]);
check('comment with a wrong token -> 419', $r['status'] === 419);
$forged = str_repeat('ab', 32);
$r = http('POST', "$post/comments", ['_token' => $forged, 'author' => 'Al', 'body' => 'Forged cookie'], ['Cookie' => "blog_visitor=$forged.AAAA"], false);
check('comment with a forged (unsigned) visitor cookie -> 419', $r['status'] === 419);
$r = $comment(['author' => '', 'email' => 'not-an-email', 'body' => 'A comment that must be kept']);
check('comment: invalid -> 422 with messages, input kept', $r['status'] === 422 && has($r['body'], 'Name is required.',
    'E-mail is not a valid e-mail address.', 'A comment that must be kept', 'aria-invalid="true"'));
$r = $comment(['author' => 'Al', 'body' => 'x']);
check('comment: too short -> 422', $r['status'] === 422 && has($r['body'], 'Comment needs at least 2 characters.'));
check('comment: no session needed', !isset($jar['blog_session']));
$mailLog = "$tmp/storage/mail";
$r = $comment(['author' => 'Mallory <script>', 'email' => 'mallory@example.com',
    'body' => "Hello <script>alert(1)</script> **there** [x](javascript:alert(1))\nsee https://example.com/a?b=1&c=<2>. and javascript:alert(2)\n\nhttp://"]);
check('comment: held for moderation -> 303 to the form with a notice', $r['status'] === 303 && header_of($r, 'location') === "$post?comment=held#comment-form", json_encode($r));
$r = http('GET', "$post?comment=held");
check('comment: "awaiting approval" notice, the comment not shown yet', has($r['body'], 'Your comment will appear here once it has been approved')
    && !str_contains($r['body'], 'Mallory') && !str_contains(http('GET', $post)['body'], 'will appear here'));
$mails = mails($mailLog);
$m = $mails[0] ?? ['to' => '', 'subject' => '', 'headers' => '', 'text' => ''];
check('comment: e-mail to the post\'s author (MAIL_DRIVER=log)', count($mails) === 1 && str_contains($m['to'], $adminEmail)
    && $m['subject'] === 'New comment to moderate on “RSS still matters” (Test blog)'
    && has($m['headers'], 'Reply-To: "Mallory <script>" <mallory@example.com>', 'From: "Test blog" <blog@example.com>')
    && has($m['text'], 'Mallory <script> <mallory@example.com> commented on “RSS still matters”:', '> Hello <script>alert(1)</script>',
        'The comment waits for your approval.', "Approve or delete it: http://127.0.0.1:$port/admin/comments?status=pending"), json_encode($mails));
$r = $comment(['author' => 'Bot', 'body' => 'spam spam', 'website' => 'http://spam.example']);
check('comment: honeypot filled -> dropped quietly (no e-mail)', $r['status'] === 303 && header_of($r, 'location') === "$post#comments" && count(mails($mailLog)) === 1);
$comment(['author' => 'Second', 'body' => 'Second comment']);
$r = $comment(['author' => 'Third', 'body' => 'Third comment']);
check('comment: 3 valid comments a minute allowed (failed validation does not count)', $r['status'] === 303 && count(mails($mailLog)) === 3);
$r = $comment(['author' => 'Fourth', 'body' => 'Fourth comment']);
check('comment: 4th within the minute -> 429 with Retry-After', $r['status'] === 429 && (int)header_of($r, 'retry-after') > 0
    && has($r['body'], 'You are commenting too fast', 'Fourth comment') && count(mails($mailLog)) === 3);
$r = http('POST', '/posts/no-such-post/comments', ['author' => 'Al', 'body' => 'Hello', '_token' => $ctoken]);
check('comment on a missing post: 404', $r['status'] === 404);
$r = http('POST', '/posts/ideas-for-the-next-posts/comments', ['author' => 'Al', 'body' => 'Hello', '_token' => $ctoken]);
check('comment on a draft: 404', $r['status'] === 404);

// ---- login, CSRF
$r = http('GET', '/admin');
check('admin without login -> redirect to /login', $r['status'] === 303 && header_of($r, 'location') === '/login?next=%2Fadmin');
$r = http('POST', '/admin/posts', ['title' => 'Sneaky', 'body' => 'x']);
check('admin POST without login -> 401', $r['status'] === 401);
$r = http('POST', '/login', ['email' => $adminEmail, 'password' => $adminPassword]);
check('login without a session/CSRF token -> 419', $r['status'] === 419 && has($r['body'], 'The form has expired'));
$r = http('GET', '/login?next=%2Fadmin');
$token = csrf($r['body']);
$guestSession = $jar['blog_session'] ?? '';
check('login form: session cookie (HttpOnly, SameSite=Lax) and CSRF token', $r['status'] === 200 && $token !== '' && $guestSession !== ''
    && has(header_of($r, 'set-cookie'), 'HttpOnly', 'SameSite=Lax') && header_of($r, 'cache-control') === 'private, no-store');
$r = http('POST', '/login', ['_token' => str_repeat('0', 64), 'email' => $adminEmail, 'password' => $adminPassword]);
check('login with a wrong CSRF token -> 419', $r['status'] === 419);
$r = http('POST', '/login', ['_token' => $token, 'email' => $adminEmail, 'password' => 'wrong password']);
check('login with a wrong password -> 422', $r['status'] === 422 && has($r['body'], 'Wrong e-mail or password.'));
$r = http('POST', '/login', ['_token' => $token, 'email' => $adminEmail, 'password' => $adminPassword, 'next' => '/admin']);
check('login -> 303 /admin, new session id (no fixation)', $r['status'] === 303 && header_of($r, 'location') === '/admin'
    && ($jar['blog_session'] ?? '') !== '' && $jar['blog_session'] !== $guestSession);
$r = http('GET', '/admin');
check('admin: lists drafts too, welcome message', $r['status'] === 200 && has($r['body'], 'Ideas for the next posts', 'Draft', 'Welcome back, Admin!', 'Recent comments'));
$signed = $jar['blog_session'] ?? '';
check('session cookie: the token, signed with APP_KEY', preg_match('~^[a-f0-9]{64}\.[A-Za-z0-9_-]{43}$~', $signed) === 1, $signed);
$tampered = substr($signed, 0, 64) . '.' . strrev(substr($signed, 65));
$raw = substr($signed, 0, 64);
check('session cookie: a wrong signature or the bare token is no session', http('GET', '/admin', null, ['Cookie' => "blog_session=$tampered"], false)['status'] === 303
    && http('GET', '/admin', null, ['Cookie' => "blog_session=$raw"], false)['status'] === 303
    && http('GET', '/admin', null, ['Cookie' => "blog_session=$signed"], false)['status'] === 200);
$token = csrf($r['body']);
check('admin: CSRF token rotated at login', $token !== '' && $token !== csrf(http('GET', '/login', null, [], false)['body']));
$r = http('GET', '/posts/ideas-for-the-next-posts');
check('draft: visible to the admin', $r['status'] === 200 && has($r['body'], 'badge draft'));

// ---- admin: comment moderation
$r = http('GET', '/admin');
check('admin: link to the moderation queue with the number waiting', has($r['body'], 'href="/admin/comments">Comments <span class="badge pending">4</span>',
    '4 comments waiting for moderation', '<a class="badge pending" href="/admin/comments"'), substr($r['body'], 0, 3000));
$r = http('GET', '/admin/comments');
$commentId = static function (string $html, string $author): int {
    return preg_match('~<li id="comment-(\d+)">\s*<input class="pick"[^>]*>\s*<p class="who">\s*<strong>' . preg_quote($author, '~') . '~', $html, $m) ? (int)$m[1] : 0;
};
$mallory = $commentId($r['body'], 'Mallory &lt;script&gt;');
$second = $commentId($r['body'], 'Second');
$third = $commentId($r['body'], 'Third');
check('moderation: the waiting comments, newest first, escaped, with e-mail, address and post', $r['status'] === 200
    && has($r['body'], 'Waiting <small>4</small>', 'Approved <small>6</small>', 'Spam <small>1</small>', 'mailto:mallory@example.com', '127.0.0.1',
        'Hello &lt;script&gt;alert(1)&lt;/script&gt; **there**', 'RSS still matters', 'Mira')
    && $mallory > 0 && $second > 0 && $third > 0 && strpos($r['body'], 'Third comment') < strpos($r['body'], 'Second comment')
    && !str_contains($r['body'], '<script>alert') && !str_contains($r['body'], 'Cheap Pills'));
$r = http('GET', '/admin/comments?status=spam');
check('moderation: the spam list', $r['status'] === 200 && has($r['body'], 'Cheap Pills', 'Not spam: approve') && !str_contains($r['body'], 'Mallory'));
$r = http('GET', '/admin/comments?status=nonsense');
check('moderation: an unknown status shows the waiting list', $r['status'] === 200 && has($r['body'], 'Mallory'));
$r = http('POST', "/admin/comments/$mallory/approve", []);
check('moderation: approve without the CSRF token -> 419', $r['status'] === 419);
$r = http('POST', "/admin/comments/$mallory/approve", ['_token' => $token, 'back' => 'pending']);
check('moderation: approve -> 303 back to the list', $r['status'] === 303 && header_of($r, 'location') === '/admin/comments?status=pending'
    && has(http('GET', '/admin/comments')['body'], 'Comment approved', 'Waiting <small>3</small>', 'Approved <small>7</small>'));
$r = http('GET', $post, null, [], false);
check('approved comment: shown, everything escaped, http(s) URLs linked, nothing else', has($r['body'], "id=\"comment-$mallory\"",
    'Mallory &lt;script&gt;', 'Hello &lt;script&gt;alert(1)&lt;/script&gt; **there** [x](javascript:alert(1))<br>',
    'see <a href="https://example.com/a?b=1&amp;c=" rel="nofollow ugc noopener">https://example.com/a?b=1&amp;c=</a>&lt;2&gt;. and javascript:alert(2)</p>',
    '<p>http://</p>', 'Comments <small>1</small>')
    && !str_contains($r['body'], '<script>alert') && !str_contains($r['body'], 'href="javascript') && !str_contains($r['body'], '<strong>there'));
$j = json_decode(http('GET', '/api/posts/rss-still-matters')['body'], true)['data'] ?? [];
$card = http('GET', '/search?q=' . rawurlencode('rss still matters'))['body'];
check('comment count: approved comments only (post list, API)', ($j['comment_count'] ?? null) === 1 && count($j['comments'] ?? []) === 1
    && preg_match('~rss-still-matters">RSS still matters</a></h2>.*?1 comment\b~s', str_replace(['<mark>', '</mark>'], '', $card)) === 1, json_encode($j));
$r = http('POST', "/admin/comments/$second/spam", ['_token' => $token, 'back' => 'pending']);
check('moderation: mark as spam', $r['status'] === 303 && has(http('GET', '/admin/comments?status=spam')['body'], 'Second comment', 'Comment marked as spam')
    && !str_contains(http('GET', $post)['body'], 'Second comment'));
$r = http('POST', "/admin/comments/$second/approve", ['_token' => $token, 'back' => 'spam']);
check('moderation: not spam after all -> approved, back to the spam list', $r['status'] === 303 && header_of($r, 'location') === '/admin/comments?status=spam'
    && str_contains(http('GET', $post)['body'], 'Second comment'));
$r = http('POST', "/admin/comments/$third/delete", ['_token' => $token, 'back' => 'pending']);
check('moderation: delete', $r['status'] === 303 && !str_contains(http('GET', '/admin/comments')['body'], 'Third comment')
    && !str_contains(http('GET', '/admin/comments?status=spam')['body'], 'Third comment'));
check('moderation: unknown comment -> 404', http('POST', '/admin/comments/999999/approve', ['_token' => $token])['status'] === 404
    && http('POST', '/admin/comments/abc/spam', ['_token' => $token])['status'] === 404 && http('POST', "/admin/comments/$third/delete", ['_token' => $token])['status'] === 404);
$before = count(mails($mailLog));
$r = http('GET', $post);
$r = http('POST', "$post/comments", ['_token' => csrf($r['body']), 'author' => 'Admin', 'body' => 'From the author, no waiting.']);
check('a signed-in admin\'s comment: no moderation, no rate limit, no e-mail to oneself', $r['status'] === 303
    && preg_match('~#comment-\d+$~', header_of($r, 'location')) === 1 && str_contains(http('GET', $post)['body'], 'From the author, no waiting.')
    && count(mails($mailLog)) === $before, json_encode($r));

// ---- moderation settings, the queue's bulk actions, the word blocklist, e-mail notifications, unsubscribing
$pdoM = new PDO("sqlite:$tmp/blog.db");
$resetLimits = static fn () => $pdoM->exec('DELETE FROM rate_limits'); // visitors may send 3 comments a minute
$commentIdBy = static fn (string $body): int => (int)$pdoM->query('SELECT id FROM comments WHERE body = ' . $pdoM->quote($body))->fetchColumn();
$statusOf = static fn (int $id): string => (string)$pdoM->query("SELECT status FROM comments WHERE id = $id")->fetchColumn();
$lastMail = static fn (): array => array_slice(mails($mailLog), -1)[0] ?? ['to' => '', 'subject' => '', 'headers' => '', 'text' => '', 'html' => '', 'file' => ''];
$pendingNow = (int)$pdoM->query("SELECT COUNT(*) FROM comments WHERE status = 'pending'")->fetchColumn();
$r = http('GET', '/admin/stats');
check('admin header: "Comments" with the number waiting as a badge, on every admin page', $pendingNow > 0
    && preg_match('~<a class="nav-comments" href="/admin/comments">Comments <span class="badge pending" title="' . $pendingNow . ' comments? waiting for moderation">' . $pendingNow . '</span></a>~', $r['body']) === 1
    && !str_contains(http('GET', '/', null, [], false)['body'], 'nav-comments'), (string)$pendingNow);
$r = http('GET', '/admin/comments/settings');
check('moderation settings: the four modes (COMMENT_MODERATION=1: "hold all"), the link limit, the blocklist, noindex', $r['status'] === 200
    && has($r['body'], 'name="mode" value="all" checked', 'name="mode" value="first">', 'name="mode" value="links">', 'name="mode" value="off">',
        'name="links" min="0" max="50" value="2"', 'name="blocklist"', 'Hold first-time commenters', '<meta name="robots" content="noindex, nofollow">'), substr($r['body'], 0, 3000));
check('moderation settings without the CSRF token -> 419', http('POST', '/admin/comments/settings', ['mode' => 'off', 'links' => '2', 'blocklist' => ''])['status'] === 419);
$r = http('POST', '/admin/comments/settings', ['_token' => $token, 'mode' => 'sometimes', 'links' => 'x', 'blocklist' => 'kept <input>']);
check('moderation settings: invalid -> 422 with messages, input kept and escaped', $r['status'] === 422
    && has($r['body'], 'Choose one of the options.', 'Enter a number from 0 to 50.', '>kept &lt;input&gt;</textarea>'));
$r = http('POST', '/admin/comments/settings', ['_token' => $token, 'mode' => 'first', 'links' => '2', 'blocklist' => "casino\n  Cheap   pills \n\nCASINO\n<b>bad</b>"]);
$r2 = http('GET', '/admin/comments/settings');
check('moderation settings saved: blocklist trimmed, inner spaces folded, repeats (any case) dropped, escaped', $r['status'] === 303
    && has($r2['body'], 'Moderation settings saved.', 'name="mode" value="first" checked', "casino\nCheap pills\n&lt;b&gt;bad&lt;/b&gt;</textarea>"));

/** a visitor's comment (no session: the token of the visitor cookie), the rate limit reset first */
$visitor = static function (array $fields, array $headers = [], string $slug = 'rss-still-matters') use ($resetLimits): array {
    $resetLimits();
    $page = http('GET', "/posts/$slug", null, $headers, false);
    $cookie = '';
    foreach ($page['headers']['set-cookie'] ?? [] as $c) {
        if (str_starts_with($c, 'blog_visitor=')) {
            $cookie = explode(';', $c)[0];
        }
    }
    return http('POST', "/posts/$slug/comments", $fields + ['_token' => csrf($page['body'])], $headers + ['Cookie' => $cookie], false);
};
$shown = static fn (array $r): bool => $r['status'] === 303 && preg_match('~^/posts/rss-still-matters#comment-\d+$~', header_of($r, 'location')) === 1;
$heldAnswer = static fn (array $r): bool => $r['status'] === 303 && header_of($r, 'location') === '/posts/rss-still-matters?comment=held#comment-form';
check('comment form: "e-mail me when it is approved" (MAIL_DRIVER is set)', has(http('GET', '/posts/rss-still-matters', null, [], false)['body'],
    '<input type="checkbox" name="notify" value="1">', 'E-mail me when my comment is approved'));

$r = $visitor(['author' => 'Mallory again', 'email' => 'MALLORY@example.com', 'body' => 'Known address, shown at once.']);
check('mode "first": an address with an approved comment (any letter case) is shown at once', $shown($r)
    && str_contains(http('GET', '/posts/rss-still-matters', null, [], false)['body'], 'Known address, shown at once.'), json_encode($r));
$mailsBefore = count(mails($mailLog));
$r = $visitor(['author' => 'Newcomer', 'email' => 'new@example.com', 'body' => 'First time here.', 'notify' => '1']);
$newcomer = $commentIdBy('First time here.');
check('mode "first": a new address waits; the queue shows why; the author is told', $heldAnswer($r) && $statusOf($newcomer) === 'pending'
    && has(http('GET', '/admin/comments')['body'], "id=\"comment-$newcomer\"", 'held: first comment from this address')
    && count(mails($mailLog)) === $mailsBefore + 1 && str_contains($lastMail()['subject'], 'New comment to moderate'), json_encode($r));
$visitor(['author' => 'Anonymous', 'body' => 'No address at all.']);
$anonymous = $commentIdBy('No address at all.');
check('mode "first": a comment without an address always waits', $statusOf($anonymous) === 'pending');

http('POST', '/admin/comments/settings', ['_token' => $token, 'mode' => 'links', 'links' => '2', 'blocklist' => "casino\nCheap pills"]);
$r = $visitor(['author' => 'Linker', 'body' => 'Two links: https://a.example and www.b.example are fine.']);
$r2 = $visitor(['author' => 'Linker', 'body' => 'Three: https://a.example, http://b.example/x and www.c.example']);
$threeLinks = $commentIdBy('Three: https://a.example, http://b.example/x and www.c.example');
check('mode "links" (more than 2): two addresses are shown at once, three wait', $shown($r) && $heldAnswer($r2) && $statusOf($threeLinks) === 'pending'
    && str_contains(http('GET', '/admin/comments')['body'], 'held: too many links'));

$mailsBefore = count(mails($mailLog));
$r = $visitor(['author' => 'Spammer', 'email' => 'spam@example.com', 'body' => 'Best CASINO bonus!']);
$spammer = $commentIdBy('Best CASINO bonus!');
$r2 = $visitor(['author' => 'Cheap pills inc', 'body' => 'Hello from a blocked name.']);
$spamMails = count(mails($mailLog)) - $mailsBefore;
$r3 = $visitor(['author' => 'Gambler', 'body' => 'I like casinos and cheap pillsbury dough.']);
check('blocklist: a blocked word (any case; in the text or the name) -> spam, answered like a held comment, nobody e-mailed', $heldAnswer($r) && $heldAnswer($r2)
    && $statusOf($spammer) === 'spam' && $statusOf($commentIdBy('Hello from a blocked name.')) === 'spam' && $spamMails === 0
    && has(http('GET', '/admin/comments?status=spam')['body'], 'Best CASINO bonus!', 'spam: a blocked word'),
    json_encode([$statusOf($spammer), $statusOf($commentIdBy('Hello from a blocked name.')), $spamMails]));
check('blocklist: whole words only ("casinos", "pillsbury" pass)', $shown($r3), json_encode($r3));
http('POST', '/admin/comments/settings', ['_token' => $token, 'mode' => 'off', 'links' => '2', 'blocklist' => "casino\nCheap pills"]);
$r = $visitor(['author' => 'Free', 'body' => 'Moderation is off.']);
$r2 = $visitor(['author' => 'Free', 'body' => 'Still no casino here.']);
check('mode "off": shown at once; blocked words still go to spam', $shown($r) && $heldAnswer($r2) && $statusOf($commentIdBy('Still no casino here.')) === 'spam');
http('POST', '/admin/comments/settings', ['_token' => $token, 'mode' => 'all', 'links' => '2', 'blocklist' => "casino\nCheap pills"]);

// the queue: a checkbox per comment, the bulk bar, "Reject" for waiting comments; bulk approve / spam / reject with a confirmation step
$r = http('GET', '/admin/comments');
check('queue: a checkbox per comment, the bulk bar (approve, reject, spam), "Reject", the mode and its settings link', has($r['body'],
    "name=\"ids[]\" value=\"$newcomer\" form=\"bulk-comments\"", '<form class="bulk-bar" id="bulk-comments" method="post" action="/admin/comments/bulk"',
    '<option value="approve">Approve</option>', '<option value="reject">Reject (delete)</option>', '<option value="spam">Mark as spam</option>',
    "action=\"/admin/comments/$newcomer/reject\"", 'Every new comment waits for approval.', 'href="/admin/comments/settings"'));
check('bulk comments without the CSRF token -> 419; an unknown action -> 422', http('POST', '/admin/comments/bulk', ['action' => 'approve', 'ids' => [(string)$newcomer]])['status'] === 419
    && http('POST', '/admin/comments/bulk', ['_token' => $token, 'action' => 'publish', 'ids' => [(string)$newcomer]])['status'] === 422);
$mailsBefore = count(mails($mailLog));
$fields = ['_token' => $token, 'action' => 'approve', 'ids' => [(string)$newcomer, (string)$anonymous, 'x', '99999999'], 'back' => 'pending'];
$r = http('POST', '/admin/comments/bulk', $fields);
check('bulk approve: a confirmation page first (the comments listed, escaped; nothing changed yet)', $r['status'] === 200
    && has($r['body'], 'Approve 2 comments? They are shown under their posts.', '<strong>Newcomer</strong> First time here.', '<strong>Anonymous</strong>',
        'name="confirm" value="1"', "name=\"ids[]\" value=\"$newcomer\"", "name=\"ids[]\" value=\"$anonymous\"", 'name="_token"', 'Approve 2 comments</button>')
    && $statusOf($newcomer) === 'pending' && count(mails($mailLog)) === $mailsBefore, substr(strip_tags($r['body']), 0, 1500));
$r = http('POST', '/admin/comments/bulk', $fields + ['confirm' => '1']);
$m = $lastMail();
check('bulk approve confirmed: both shown, back to the queue', $r['status'] === 303 && header_of($r, 'location') === '/admin/comments?status=pending'
    && $statusOf($newcomer) === 'approved' && $statusOf($anonymous) === 'approved' && str_contains(http('GET', '/admin/comments')['body'], '2 comments approved.'));
check('approved: the commenter who asked gets an e-mail (text + HTML, the link, List-Unsubscribe one-click); the one without an address none',
    count(mails($mailLog)) === $mailsBefore + 1 && str_contains($m['to'], 'new@example.com')
    && $m['subject'] === 'Your comment on “RSS still matters” is published (Test blog)'
    && has($m['text'], 'Hello Newcomer, your comment on “RSS still matters” was approved:', '> First time here.',
        "It is shown under the post: http://127.0.0.1:$port/posts/rss-still-matters#comment-$newcomer", "Unsubscribe: http://127.0.0.1:$port/unsubscribe?token=")
    && has($m['headers'], "List-Unsubscribe: <http://127.0.0.1:$port/unsubscribe?token=", 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', 'Auto-Submitted: auto-generated')
    && has($m['html'], '<blockquote', 'First time here.', 'Read the comment', "href=\"http://127.0.0.1:$port/posts/rss-still-matters#comment-$newcomer\"")
    && !str_contains($m['text'], 'Notification settings'), json_encode($m));
$r = http('POST', '/admin/comments/bulk', ['_token' => $token, 'action' => 'spam', 'confirm' => '1', 'ids' => [(string)$threeLinks, (string)$newcomer], 'back' => 'pending']);
$r2 = http('POST', "/admin/comments/$newcomer/approve", ['_token' => $token, 'back' => 'spam']);
check('bulk spam; approving the same comment again sends no second e-mail', $r['status'] === 303 && $statusOf($threeLinks) === 'spam' && $r2['status'] === 303
    && $statusOf($newcomer) === 'approved' && count(mails($mailLog)) === $mailsBefore + 1);
$r = http('POST', '/admin/comments/bulk', ['_token' => $token, 'action' => 'reject', 'ids' => [(string)$spammer, (string)$threeLinks], 'back' => 'spam']);
$confirmReject = $r['status'] === 200 && has($r['body'], 'Reject and delete 2 comments?', 'This cannot be undone.', 'class="primary danger"');
$r = http('POST', '/admin/comments/bulk', ['_token' => $token, 'action' => 'reject', 'confirm' => '1', 'ids' => [(string)$spammer, (string)$threeLinks], 'back' => 'spam']);
check('bulk reject: asks (cannot be undone), then deletes; back to the spam list', $confirmReject && $r['status'] === 303 && header_of($r, 'location') === '/admin/comments?status=spam'
    && $statusOf($spammer) === '' && $statusOf($threeLinks) === '');
$r = http('POST', '/admin/comments/bulk', ['_token' => $token, 'action' => 'approve', 'ids' => ['99999999']]);
check('bulk with no existing comment: a message, nothing done', $r['status'] === 303 && str_contains(http('GET', header_of($r, 'location'))['body'], 'Select one or more comments first.'));
$visitor(['author' => 'Rejected', 'body' => 'Reject me.']);
$rejected = $commentIdBy('Reject me.');
$r = http('POST', "/admin/comments/$rejected/reject", ['_token' => $token, 'back' => 'pending']);
check('reject one comment -> deleted', $r['status'] === 303 && $statusOf($rejected) === '' && str_contains(http('GET', '/admin/comments')['body'], 'Comment rejected and deleted.'));

// the commenter's e-mail in the language of the comment; unsubscribing with the signed link
$visitor(['author' => 'Dilnoza', 'email' => 'dilnoza@example.com', 'body' => 'Zo‘r maqola!', 'notify' => '1'], ['Accept-Language' => 'uz']);
$dilnoza = $commentIdBy('Zo‘r maqola!');
http('POST', "/admin/comments/$dilnoza/approve", ['_token' => $token, 'back' => 'pending']);
$m = $lastMail();
check('approval e-mail in the language the comment was written in (uz)', str_contains($m['to'], 'dilnoza@example.com')
    && $m['subject'] === '“RSS still matters” postidagi izohingiz e’lon qilindi (Test blog)' && has($m['text'], 'Salom, Dilnoza!', 'Obunani bekor qilish: '), json_encode($m));
$unsub = preg_match('~/unsubscribe\?token=([^\s>"]+)~', $m['text'], $um) ? '/unsubscribe?token=' . $um[1] : '/unsubscribe';
$r = http('GET', $unsub, null, [], false);
check('unsubscribe link: asks first (a GET changes nothing), noindex', $r['status'] === 200
    && has($r['body'], 'Stop e-mails about your approved comments to dilnoza@example.com?', '<button class="primary">Unsubscribe</button>', 'noindex')
    && (int)$pdoM->query("SELECT COUNT(*) FROM mail_unsubscribes WHERE email = 'dilnoza@example.com'")->fetchColumn() === 0);
$forged = substr($unsub, 0, -2) . (str_ends_with($unsub, 'AA') ? 'BB' : 'AA');
$forgedKind = '/unsubscribe?token=' . rawurlencode('comments:dilnoza@example.com.' . substr((string)strrchr(urldecode($um[1] ?? 'x.y'), '.'), 1));
check('unsubscribe: a wrong signature, or another kind with the same signature -> 400', http('GET', $forged, null, [], false)['status'] === 400
    && http('POST', $forged, 'List-Unsubscribe=One-Click', ['Content-Type' => 'application/x-www-form-urlencoded'], false)['status'] === 400
    && http('GET', $forgedKind, null, [], false)['status'] === 400);
$r = http('POST', $unsub, 'List-Unsubscribe=One-Click', ['Content-Type' => 'application/x-www-form-urlencoded'], false);
check('unsubscribe: one-click POST (RFC 8058, no CSRF token, no session)', $r['status'] === 200
    && has($r['body'], 'Done: no more e-mails about your approved comments to dilnoza@example.com.')
    && (int)$pdoM->query("SELECT COUNT(*) FROM mail_unsubscribes WHERE email = 'dilnoza@example.com' AND kind = 'approved'")->fetchColumn() === 1, $r['body']);
$mailsBefore = count(mails($mailLog));
$visitor(['author' => 'Dilnoza', 'email' => 'Dilnoza@example.com', 'body' => 'Yana bir izoh.', 'notify' => '1'], ['Accept-Language' => 'uz']);
$mailsBefore = count(mails($mailLog));
http('POST', '/admin/comments/' . $commentIdBy('Yana bir izoh.') . '/approve', ['_token' => $token, 'back' => 'pending']);
check('unsubscribed: no approval e-mail any more', count(mails($mailLog)) === $mailsBefore);

// per-user notification settings; admins are told about held comments
$r = http('GET', '/admin/notifications');
check('notification settings: both kinds on by default, where mail goes', $r['status'] === 200 && has($r['body'], 'name="comments" value="1" checked',
    'name="moderation" value="1" checked', "E-mails go to $adminEmail (log).", 'href="/admin/comments/settings"'));
check('notification settings without the CSRF token -> 419', http('POST', '/admin/notifications', ['comments' => '1'])['status'] === 419);
[$code, $out] = blog($bin, $env + ['BLOG_PASSWORD' => 'moderator password'], 'user:create', 'mod@example.com', 'Moderator');
$mailsBefore = count(mails($mailLog));
$visitor(['author' => 'Held', 'email' => 'held@example.com', 'body' => 'Please moderate me.']);
$new = array_slice(mails($mailLog), $mailsBefore);
$toMod = array_values(array_filter($new, fn ($m) => str_contains($m['to'], 'mod@example.com')))[0] ?? ['subject' => '', 'text' => '', 'html' => '', 'headers' => ''];
check('held comment: the post\'s author and every other admin get an e-mail (with the reason and their settings link)', $code === 0 && count($new) === 2
    && count(array_filter($new, fn ($m) => str_contains($m['to'], $adminEmail))) === 1
    && $toMod['subject'] === 'Comment waiting for moderation on “RSS still matters” (Test blog)'
    && has($toMod['text'], 'Held <held@example.com> commented on “RSS still matters”. Every new comment waits for approval.', '> Please moderate me.',
        "Approve or delete it: http://127.0.0.1:$port/admin/comments?status=pending", 'You get this e-mail because you moderate comments on Test blog.',
        "Notification settings: http://127.0.0.1:$port/admin/notifications")
    && has($toMod['headers'], 'Reply-To: "Held" <held@example.com>') && has($toMod['html'], 'Open the moderation queue', 'Notification settings'), json_encode($new));
$r = http('POST', '/admin/notifications', ['_token' => $token]);
$r2 = http('GET', '/admin/notifications');
$mailsBefore = count(mails($mailLog));
$visitor(['author' => 'Held', 'email' => 'held@example.com', 'body' => 'Moderate me too.']);
$new = array_slice(mails($mailLog), $mailsBefore);
check('both kinds turned off: saved, unticked; then only the other admin hears of a held comment', $r['status'] === 303 && has($r2['body'], 'Notification settings saved.',
    'name="comments" value="1">', 'name="moderation" value="1">') && count($new) === 1 && str_contains($new[0]['to'] ?? '', 'mod@example.com'), json_encode(array_column($new, 'to')));
$modUnsub = preg_match('~/unsubscribe\?token=([^\s>"]+)~', $new[0]['text'] ?? '', $um) ? '/unsubscribe?token=' . $um[1] : '/unsubscribe';
$r = http('POST', $modUnsub, [], [], false);
$mailsBefore = count(mails($mailLog));
$visitor(['author' => 'Held', 'email' => 'held@example.com', 'body' => 'Nobody hears me.']);
check('an admin\'s unsubscribe link turns their setting off: nobody is e-mailed now', $r['status'] === 200
    && has($r['body'], 'Done: no more e-mails about comments waiting for moderation to mod@example.com.')
    && (int)$pdoM->query("SELECT notify_moderation FROM users WHERE email = 'mod@example.com'")->fetchColumn() === 0 && count(mails($mailLog)) === $mailsBefore);
$r = http('POST', '/admin/notifications', ['_token' => $token, 'comments' => '1', 'moderation' => '1']);
check('turned on again (an earlier unsubscribe of the address is forgotten)', $r['status'] === 303 && has(http('GET', '/admin/notifications')['body'],
    'name="comments" value="1" checked', 'name="moderation" value="1" checked')
    && (int)$pdoM->query("SELECT COUNT(*) FROM mail_unsubscribes WHERE email = '$adminEmail'")->fetchColumn() === 0);

// SMTP: a fake server of this test (tests/blog-fake-smtp.php, on 127.0.0.1; no real mail server, no real credentials)
$smtpProcs = [];
register_shutdown_function(static function () use (&$smtpProcs): void {
    foreach ($smtpProcs as $p) {
        proc_terminate($p);
        proc_close($p);
    }
});
$fakeSmtp = static function (string $name, array $flags) use ($tmp, $root, &$smtpProcs): int {
    $dir = "$tmp/smtp-$name";
    @mkdir($dir);
    $smtpProcs[] = proc_open([PHP_BINARY, "$root/tests/blog-fake-smtp.php", $dir, ...$flags], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/log", 'w'],
        2 => ['file', "$dir/log", 'a']], $pipes);
    for ($i = 0; $i < 100 && !is_file("$dir/port"); $i++) {
        usleep(50000);
    }
    return (int)@file_get_contents("$dir/port");
};
exec('openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost -addext subjectAltName=DNS:localhost,IP:127.0.0.1 -keyout '
    . escapeshellarg("$tmp/smtp-key.pem") . ' -out ' . escapeshellarg("$tmp/smtp-cert.pem") . ' 2>&1', $o, $sslCode);
$plainPort = $fakeSmtp('plain', []);
$tlsPort = $fakeSmtp('tls', ['--tls', "$tmp/smtp-cert.pem", "$tmp/smtp-key.pem", '--auth', 'test-user:test-pass']);
$smtpEnv = static fn (int $p, string $enc, array $more = []): array => $more + ['MAIL_DRIVER' => 'smtp', 'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string)$p,
    'MAIL_ENCRYPTION' => $enc, 'MAIL_USERNAME' => '', 'MAIL_PASSWORD' => '', 'PHPN_CA_FILE' => "$tmp/smtp-cert.pem", 'PHPN_TLS_INSECURE' => ''] + $env;
$session = static fn (string $name, int $n): array => json_decode((string)@file_get_contents("$tmp/smtp-$name/$n.json"), true) ?: [];
[$code, $out] = blog($bin, $smtpEnv($plainPort, 'none'), 'mail:test', 'ann@example.com');
$eml = parse_eml((string)@file_get_contents("$tmp/smtp-plain/1.eml"));
check('mail:test over plain SMTP (MAIL_ENCRYPTION=none): delivered with the envelope and headers', $sslCode === 0 && $plainPort > 0 && $code === 0
    && has($out, "Sent to ann@example.com: smtp://127.0.0.1:$plainPort") && ($session('plain', 1)['rcpt'] ?? []) === ['ann@example.com']
    && ($session('plain', 1)['from'] ?? '') === 'blog@example.com' && $eml['subject'] === 'Test e-mail from Test blog' && str_contains($eml['text'], 'MAIL_DRIVER=smtp'), $out);
$tlsEnv = $smtpEnv($tlsPort, 'tls', ['MAIL_USERNAME' => 'test-user', 'MAIL_PASSWORD' => 'test-pass']);
[$code, $out] = blog($bin, $tlsEnv, 'mail:test', 'ann@example.com');
$s = $session('tls', 1);
check('SMTP with STARTTLS (the certificate verified against PHPN_CA_FILE) and AUTH: EHLO, STARTTLS, EHLO again, AUTH, then the message', $code === 0
    && ($s['tls'] ?? false) === true && ($s['auth'] ?? '') === 'test-user' && array_slice($s['commands'] ?? [], 0, 5) === ['EHLO localhost', 'STARTTLS', 'EHLO localhost', 'AUTH PLAIN', 'MAIL FROM:<blog@example.com>']
    && parse_eml((string)@file_get_contents("$tmp/smtp-tls/1.eml"))['subject'] === 'Test e-mail from Test blog', $out . json_encode($s) . @file_get_contents("$tmp/smtp-tls/log"));
[$code, $out] = blog($bin, ['MAIL_PASSWORD' => 'wrong-pass'] + $tlsEnv, 'mail:test', 'ann@example.com');
check('SMTP: wrong credentials -> error (535), exit 1', $code === 1 && str_contains($out, '535') && !is_file("$tmp/smtp-tls/2.eml"), $out);
[$code, $out] = blog($bin, ['PHPN_CA_FILE' => "$tmp/smtp-plain/log"] + $tlsEnv, 'mail:test', 'ann@example.com');
check('SMTP: a certificate that is not trusted -> refused before anything is sent', $code === 1 && !is_file("$tmp/smtp-tls/2.eml"), $out);
[$code, $out] = blog($bin, $smtpEnv($tlsPort, 'none'), 'mail:test', 'ann@example.com');
check('SMTP: a server that requires STARTTLS refuses plain text (530): the client does not fall back silently', $code === 1 && str_contains($out, '530') && !is_file("$tmp/smtp-tls/2.eml"), $out);

// the mail queue (MAIL_QUEUE=database): a second server on the same database stores the mail; queue:work delivers it
$port0 = $port;
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)stream_socket_get_name($probe, false), strrpos((string)stream_socket_get_name($probe, false), ':') + 1);
fclose($probe);
$queueEnv = ['MAIL_QUEUE' => 'database'] + $tlsEnv;
$queueServer = proc_open([$bin, 'serve', '--port', (string)$port], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$tmp/queue.log", 'w'],
    2 => ['file', "$tmp/queue.log", 'a']], $pipes, $tmp, $queueEnv + getenv());
for ($i = 0; $i < 200 && !($c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2)); $i++) {
    usleep(50000);
}
$r = $visitor(['author' => 'Queued', 'email' => 'queued@example.com', 'body' => 'Through the queue.']);
$queued = $pdoM->query('SELECT id, sent_at, attempts FROM mail_queue ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
check('MAIL_QUEUE=database: the request only stores the message, nothing is sent yet', $heldAnswer($r) && count($queued) === 1
    && $queued[0]['sent_at'] === null && !is_file("$tmp/smtp-tls/2.eml"), json_encode($queued));
[$code, $out] = blog($bin, $queueEnv, 'queue:work', '--once');
$s = $session('tls', 2);
check('queue:work --once: delivers it over SMTP + STARTTLS and marks it sent', $code === 0 && has($out, 'Sent 1, failed 0; waiting 0', "mail #{$queued[0]['id']} to $adminEmail")
    && parse_eml((string)@file_get_contents("$tmp/smtp-tls/2.eml"))['subject'] === 'New comment to moderate on “RSS still matters” (Test blog)' && ($s['tls'] ?? false) === true
    && (int)$pdoM->query('SELECT COUNT(*) FROM mail_queue WHERE sent_at IS NULL')->fetchColumn() === 0, $out);
$flakyPort = $fakeSmtp('flaky', ['--fail', '1']);
$visitor(['author' => 'Queued', 'email' => 'queued@example.com', 'body' => 'Through the queue again.']);
$flakyEnv = $smtpEnv($flakyPort, 'none', ['MAIL_QUEUE' => 'database']);
[$code, $out] = blog($bin, $flakyEnv, 'queue:work', '--once');
$row = $pdoM->query('SELECT attempts, error, available_at FROM mail_queue WHERE sent_at IS NULL ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
[$code2, $out2] = blog($bin, $flakyEnv, 'queue:work', '--once');
$pdoM->exec('UPDATE mail_queue SET available_at = 0 WHERE sent_at IS NULL');
[$code3, $out3] = blog($bin, $flakyEnv, 'queue:work', '--once');
check('queue: a temporary failure (451) is kept with its error and tried again later; then delivered', $code === 1 && str_contains($out, 'failed (attempt 1 of 5)')
    && (int)($row['attempts'] ?? 0) === 1 && str_contains((string)($row['error'] ?? ''), '451') && (int)($row['available_at'] ?? 0) > time()
    && $code2 === 0 && str_contains($out2, 'Sent 0, failed 0') && $code3 === 0 && str_contains($out3, 'Sent 1, failed 0') && is_file("$tmp/smtp-flaky/1.eml"), $out . $out2 . $out3);
check('queue: the notification settings page shows it', str_contains(http('GET', '/admin/notifications')['body'], 'Queue: 0 waiting, 0 failed, 2 sent.'));
proc_terminate($queueServer);
proc_close($queueServer);
$port = $port0;

// ---- admin: create, edit, delete
$r = http('GET', '/admin/posts/new');
check('editor page', $r['status'] === 200 && has($r['body'], 'name="title"', 'name="body"', 'id="preview"', '/assets/admin.js'));
$r = http('POST', '/admin/posts', ['title' => 'No token', 'body' => 'Body']);
check('admin create without CSRF token -> 419', $r['status'] === 419);
$r = http('POST', '/admin/posts', ['title' => 'No token', 'body' => 'Body'], ['X-CSRF-Token' => 'nope']);
check('admin create with a wrong X-CSRF-Token -> 419', $r['status'] === 419);
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => '', 'slug' => 'Bad Slug!', 'body' => '', 'tags' => '']);
check('admin create: invalid -> 422 with messages', $r['status'] === 422 && has($r['body'], 'Title is required.', 'Text is required.', 'URL name may only contain'));
$body = "Intro with **bold**.\n\n## Section\n\n- one\n- two\n\n> quoted";
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Hello from the test', 'slug' => '', 'body' => $body,
    'tags' => 'Testing, phpn, testing', 'published' => '1']);
$edit = header_of($r, 'location');
check('admin create -> 303 to the editor', $r['status'] === 303 && preg_match('~^/admin/posts/(\d+)/edit$~', $edit, $m) === 1, json_encode($r));
$id = (int)($m[1] ?? 0);
$r = http('GET', $edit);
check('editor shows the saved post', $r['status'] === 200 && has($r['body'], 'Published “Hello from the test”.', 'value="hello-from-the-test"', 'value="phpn, Testing"'));
$r = http('GET', '/posts/hello-from-the-test');
check('new post is public, Markdown rendered, tags deduplicated', $r['status'] === 200 && has($r['body'], '<h2 id="section">Section</h2>',
    '<li>one</li>', '<blockquote>', 'href="/tags/testing"') && substr_count($r['body'], 'href="/tags/testing"') === 1);
check('new post first on the home page', str_contains(http('GET', '/')['body'], 'Hello from the test'));
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Another', 'slug' => 'hello-from-the-test', 'body' => 'x']);
check('admin create: slug taken -> 422', $r['status'] === 422 && has($r['body'], 'already used by another post'));
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Hello from the test', 'body' => 'Same title']);
check('same title -> unique slug', $r['status'] === 303 && http('GET', '/posts/hello-from-the-test-2')['status'] === 200);
$r = http('POST', "/admin/posts/$id", ['_token' => $token, 'title' => 'Hello again', 'slug' => 'hello-again', 'body' => $body, 'tags' => 'phpn']);
check('admin update (unpublish, new slug)', $r['status'] === 303 && http('GET', '/posts/hello-again')['status'] === 200
    && http('GET', '/posts/hello-again', null, [], false)['status'] === 404);
$r = http('POST', '/admin/preview', ['body' => '# Preview *it*'], ['X-CSRF-Token' => $token]);
check('admin preview (X-CSRF-Token header)', $r['status'] === 200 && trim($r['body']) === '<h1 id="preview-it">Preview <em>it</em></h1>');
$r = http('POST', "/admin/posts/$id/delete", ['_token' => $token]);
check('admin delete', $r['status'] === 303 && http('GET', '/posts/hello-again')['status'] === 404);
$r = http('POST', '/admin/posts/99999/delete', ['_token' => $token]);
check('admin delete of a missing post -> 404', $r['status'] === 404);
$r = http('GET', '/admin/posts/abc/edit');
check('admin edit with a bad id -> 404', $r['status'] === 404);

// ---- language
$r = http('GET', '/?lang=uz');
check('?lang=uz: Uzbek UI, remembered in a cookie', $r['status'] === 200 && has($r['body'], '<html lang="uz">', 'Chiqish', 'Mavzular') && ($jar['blog_lang'] ?? '') === 'uz');
$r = http('GET', '/posts/writing-posts-in-markdown');
check('language cookie applies to the next page', has($r['body'], 'daqiqa o‘qish', 'Izohlar'));
http('GET', '/?lang=en');

// ---- image uploads
$uploads = "$tmp/uploads";
$upload = static function (string $name, string $type, string $data, array $fields = [], bool $json = true, ?string $csrfHeader = null) use (&$token): array {
    [$body, $ctype] = multipart($fields + ['post' => 'new'], ['image' => [$name, $type, $data]]);
    $headers = ['Content-Type' => $ctype] + ($json ? ['Accept' => 'application/json'] : []);
    $headers['X-CSRF-Token'] = $csrfHeader ?? $token;
    if ($csrfHeader === '') {
        unset($headers['X-CSRF-Token']);
    }
    return http('POST', '/admin/uploads', $body, $headers);
};
$r = http('GET', '/admin/posts/new');
check('editor: image upload form (multipart, accepted types) and autosave hooks', has($r['body'], 'enctype="multipart/form-data"', 'action="/admin/uploads"',
    'accept="image/jpeg,image/png,image/webp,image/gif"', 'data-autosave="/admin/drafts"', 'id="autosave"', 'At most 1 MB'));
$image = png(64, 40);
$r = $upload('My photo [1].png', 'image/png', $image);
$j = json_decode($r['body'], true) ?? [];
check('upload PNG (fetch, X-CSRF-Token) -> 201 JSON with the Markdown', $r['status'] === 201 && preg_match('~^/uploads/[a-f0-9]{32}\.png$~', $j['url'] ?? '') === 1
    && $j['markdown'] === "![My photo 1]({$j['url']})" && $j['width'] === 64 && $j['height'] === 40 && $j['type'] === 'image/png'
    && header_of($r, 'location') === $j['url'], $r['body']);
$pngUrl = $j['url'] ?? '/uploads/none';
check('upload stored under its random name in UPLOAD_DIR', is_file("$uploads/" . basename($pngUrl)) && file_get_contents("$uploads/" . basename($pngUrl)) === $image
    && count(glob("$uploads/*")) === 1);
$r = http('GET', $pngUrl, null, [], false);
check('GET /uploads/<name>: the bytes, image/png, cached for a year, sandboxed', $r['status'] === 200 && $r['body'] === $image
    && header_of($r, 'content-type') === 'image/png' && header_of($r, 'cache-control') === 'public, max-age=31536000, immutable'
    && header_of($r, 'x-content-type-options') === 'nosniff' && str_contains(header_of($r, 'content-security-policy'), 'sandbox') && header_of($r, 'etag') !== '');
check('GET /uploads/<name> with its ETag -> 304', http('GET', $pngUrl, null, ['If-None-Match' => header_of($r, 'etag')], false)['status'] === 304);
foreach (['/uploads/' . str_repeat('a', 32) . '.png', '/uploads/blog.db', '/uploads/..%2Fblog.db', '/uploads/%2e%2e%2fblog.db', '/uploads/../blog.db',
    '/uploads/' . strtoupper(basename($pngUrl)), '/uploads/.' . basename($pngUrl) . '.part'] as $bad) {
    $code = http('GET', $bad, null, [], false)['status'];
    if (!in_array($code, [404, 301], true)) {
        break;
    }
}
check('/uploads/: unknown names, traversal and other files -> 404', in_array($code, [404, 301], true), "$bad -> $code");
$sizes = [];
$gif = 'GIF89a' . pack('vv', 17, 9) . "\x80\x00\x00" . str_repeat("\0", 6) . ',' . pack('vvvv', 0, 0, 17, 9) . "\0\x02\x02\x44\x01\0;";
$jpeg = "\xFF\xD8\xFF\xE0" . pack('n', 16) . "JFIF\0\x01\x01\0\0\x01\0\x01\0\0" . "\xFF\xC0" . pack('n', 17) . "\x08" . pack('nn', 30, 50) . "\x03\x01\x22\0\x02\x11\x01\x03\x11\x01" . "\xFF\xD9";
$webp = 'RIFF' . pack('V', 26) . 'WEBPVP8L' . pack('V', 14) . "\x2F" . pack('V', (120 - 1) | ((80 - 1) << 14)) . str_repeat("\0", 9);
foreach (['photo.jpeg' => [$jpeg, 'image/jpeg', 'jpg', 50, 30], 'anim.gif' => [$gif, 'image/gif', 'gif', 17, 9], 'pic.webp' => [$webp, 'image/webp', 'webp', 120, 80]] as $n => [$data, $mime, $ext, $w, $h]) {
    $j = json_decode($upload($n, 'application/octet-stream', $data)['body'], true) ?? [];
    $sizes[$n] = ($j['type'] ?? '') === $mime && str_ends_with($j['url'] ?? '', ".$ext") && $j['width'] === $w && $j['height'] === $h;
}
check('upload JPEG, GIF, WebP: type and size from the bytes (not the name or Content-Type)', !in_array(false, $sizes, true), json_encode($sizes));
$evil = [
    'SVG with a script' => ['evil.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>'],
    'SVG named .png' => ['logo.png', 'image/png', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>'],
    'HTML named .jpg' => ['page.jpg', 'image/jpeg', '<!doctype html><html><script>alert(document.cookie)</script></html>'],
    'GIF/HTML polyglot' => ['poly.gif', 'image/gif', 'GIF89a' . pack('vv', 1, 1) . '<html><script>alert(1)</script></html>'],
    'PHP script' => ['shell.php', 'application/x-php', '<?php system($_GET["c"]); ?>'],
    'truncated JPEG' => ['broken.jpg', 'image/jpeg', "\xFF\xD8\xFF\xE0\x00\x10JFIF"],
    'PNG without IHDR' => ['fake.png', 'image/png', "\x89PNG\r\n\x1a\n" . str_repeat('x', 40)],
    'PNG of 50000 x 50000 pixels' => ['bomb.png', 'image/png', "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', 50000, 50000, 8, 2, 0, 0, 0) . 'crc!'],
    'empty file' => ['empty.png', 'image/png', ''],
];
$refused = [];
foreach ($evil as $what => [$n, $type, $data]) {
    $r = $upload($n, $type, $data);
    $refused[$what] = $r['status'] === 422 && isset(json_decode($r['body'], true)['error']);
}
check('malicious uploads refused with 422: ' . implode(', ', array_keys($evil)), !in_array(false, $refused, true), json_encode($refused));
check('refused uploads leave no file behind', count(glob("$uploads/*")) === 4, implode(' ', glob("$uploads/*")));
$r = $upload('../../../etc/cron.d/x.png', 'image/png', png(2, 2));
$j = json_decode($r['body'], true) ?? [];
check('path traversal in the file name: stored under a random name, the name kept as plain text', $r['status'] === 201
    && preg_match('~^/uploads/[a-f0-9]{32}\.png$~', $j['url'] ?? '') === 1 && $j['alt'] === 'x' && !file_exists("$tmp/etc") && count(glob("$uploads/*")) === 5, $r['body']);
$r = $upload('big.png', 'image/png', png(4, 4) . str_repeat("\0", 1048576));
check('upload over UPLOAD_MAX_MB (1 MB) -> 413', $r['status'] === 413 && str_contains(json_decode($r['body'], true)['error'] ?? '', 'larger than 1 MB'), substr($r['body'], 0, 200));
$r = $upload('big.png', 'image/png', png(4, 4) . str_repeat("\0", 3 * 1048576));
check('request body far over the limit -> 413 before parsing', $r['status'] === 413);
check('upload without the CSRF token -> 419', $upload('a.png', 'image/png', png(2, 2), [], true, '')['status'] === 419);
[$body, $ctype] = multipart(['post' => 'new'], ['image' => ['a.png', 'image/png', png(2, 2)]]);
check('upload without login -> 401', http('POST', '/admin/uploads', $body, ['Content-Type' => $ctype], false)['status'] === 401);
check('upload for an unknown post -> 404', $upload('a.png', 'image/png', png(2, 2), ['post' => '999999'])['status'] === 404
    && $upload('a.png', 'image/png', png(2, 2), ['post' => '../1'])['status'] === 404);
$r = $upload('plain-form.png', 'image/png', png(3, 3), ['_token' => $token], false, '');
check('upload without JavaScript (plain form, _token field) -> 303 back to the editor', $r['status'] === 303 && header_of($r, 'location') === '/admin/posts/new#images');
$r = http('GET', '/admin/posts/new');
check('... the editor shows the Markdown to paste', preg_match('~Image uploaded\. Add it to the text with: !\[plain-form\]\(/uploads/([a-f0-9]{32}\.png)\)~', $r['body'], $m) === 1);
$plainName = $m[1] ?? '';
$r = $upload('evil.svg', 'image/svg+xml', '<svg/>', ['_token' => $token], false, '');
check('refused upload without JavaScript -> back to the editor with the message', $r['status'] === 303
    && str_contains(http('GET', '/admin/posts/new')['body'], 'Only JPEG, PNG, WebP and GIF images can be uploaded.'));

// a new post that uses two of the images: they become the post's, and go with it
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Post with pictures', 'body' => "Look:\n\n![My photo 1]($pngUrl)\n\n![plain](/uploads/$plainName)", 'published' => '1']);
$picEdit = header_of($r, 'location');
$picId = (int)(preg_match('~/admin/posts/(\d+)/edit~', $picEdit, $m) ? $m[1] : 0);
$r = http('GET', '/posts/post-with-pictures', null, [], false);
check('post with uploaded images: <img> on the public page, with its size', $r['status'] === 200 && has($r['body'], '<img src="' . $pngUrl . '" width="64" height="40" alt="My photo 1" loading="lazy">'));
$r = http('GET', $picEdit);
check('editor lists the post\'s images with their Markdown', substr_count($r['body'], 'class="link insert-image"') === 2 && has($r['body'], basename($pngUrl), $plainName, 'width="64" height="40"'));
$r = $upload('later.png', 'image/png', png(5, 5), ['post' => (string)$picId]);
$laterUrl = json_decode($r['body'], true)['url'] ?? '';
check('upload into an existing post', $r['status'] === 201 && substr_count(http('GET', $picEdit)['body'], 'class="link insert-image"') === 3);
$before = count(glob("$uploads/*"));
$r = http('POST', "/admin/posts/$picId/delete", ['_token' => $token]);
clearstatcache();
check('deleting the post deletes its images (rows and files)', $r['status'] === 303 && count(glob("$uploads/*")) === $before - 3
    && !is_file("$uploads/" . basename($pngUrl)) && http('GET', $pngUrl, null, [], false)['status'] === 404 && http('GET', $laterUrl, null, [], false)['status'] === 404);

// ---- resized copies (phpn's GD functions): upright from EXIF, no metadata, srcset, deleted with the post
if (!function_exists('imagecreatetruecolor')) {
    echo "skip resized copies (this PHP has no GD to make the test images)\n";
} else {
    require_once "$root/tests/cases/inc/exif_jpeg.php";
    // 2600 x 1400 as stored, left half red and right half blue; EXIF says "rotate 90 degrees clockwise" (6), plus
    // a camera make and model that must not reach the copies
    $photo = imagecreatetruecolor(2600, 1400);
    imagefilledrectangle($photo, 0, 0, 1299, 1399, imagecolorallocate($photo, 220, 30, 30));
    imagefilledrectangle($photo, 1300, 0, 2599, 1399, imagecolorallocate($photo, 30, 30, 220));
    ob_start();
    imagejpeg($photo, null, 80);
    $jpegData = exif_jpeg((string)ob_get_clean(), [0x112 => [3, 6], 0x10F => [2, 'TestCam'], 0x110 => [2, 'Model T']]);
    $r = $upload('Holiday.jpg', 'image/jpeg', $jpegData);
    $j = json_decode($r['body'], true) ?? [];
    $photoUrl = $j['url'] ?? '/uploads/none.jpg';
    $base = substr(basename($photoUrl), 0, 32);
    check('upload a 2600x1400 JPEG with EXIF Orientation 6: upright size 1400x2600, copies 400 and 1200 wide', $r['status'] === 201
        && $j['width'] === 1400 && $j['height'] === 2600 && ($j['variants'] ?? []) === ["/uploads/$base-400.jpg", "/uploads/$base-1200.jpg"], $r['body']);
    $copies = [];
    foreach ([400 => 743, 1200 => 2229] as $w => $h) {
        $r = http('GET', "/uploads/$base-$w.jpg", null, [], false);
        $size = @getimagesizefromstring($r['body']);
        $img = @imagecreatefromstring($r['body']);
        $top = $img ? imagecolorsforindex($img, imagecolorat($img, intdiv($w, 2), 20)) : [];
        $bottom = $img ? imagecolorsforindex($img, imagecolorat($img, intdiv($w, 2), $h - 20)) : [];
        $copies[$w] = $r['status'] === 200 && header_of($r, 'content-type') === 'image/jpeg' && str_contains((string)header_of($r, 'cache-control'), 'immutable')
            && $size !== false && $size[0] === $w && $size[1] === $h
            && !str_contains($r['body'], 'Exif') && !str_contains($r['body'], 'TestCam') // metadata stripped
            && ($top['red'] ?? 0) > 180 && ($top['blue'] ?? 255) < 80 && ($bottom['blue'] ?? 0) > 180 && ($bottom['red'] ?? 255) < 80; // turned clockwise
    }
    check('GET /uploads/<name>-400.jpg and -1200.jpg: upright, scaled, without EXIF', !in_array(false, $copies, true), json_encode($copies));
    check('the original is kept as uploaded (with its EXIF)', http('GET', $photoUrl, null, [], false)['body'] === $jpegData);
    // a PNG with transparency keeps it in its copy
    $logo = imagecreatetruecolor(900, 300);
    imagealphablending($logo, false);
    imagefilledrectangle($logo, 0, 0, 899, 299, imagecolorallocatealpha($logo, 0, 0, 0, 127));
    imagefilledrectangle($logo, 300, 100, 599, 199, imagecolorallocate($logo, 0, 160, 80));
    imagesavealpha($logo, true);
    ob_start();
    imagepng($logo);
    $r = $upload('logo.png', 'image/png', (string)ob_get_clean());
    $j = json_decode($r['body'], true) ?? [];
    $logoUrl = $j['url'] ?? '/uploads/none.png';
    $logoBase = substr(basename($logoUrl), 0, 32);
    $copy = http('GET', "/uploads/$logoBase-400.png", null, [], false);
    $img = @imagecreatefromstring($copy['body']);
    check('PNG: one copy (400 wide, 133 high), transparency kept', ($j['variants'] ?? []) === ["/uploads/$logoBase-400.png"] && $copy['status'] === 200
        && ord($copy['body'][25] ?? "\0") === 6 && $img && imagesx($img) === 400 && imagesy($img) === 133
        && imagecolorsforindex($img, imagecolorat($img, 5, 5))['alpha'] === 127 && imagecolorsforindex($img, imagecolorat($img, 200, 66))['green'] > 140, $r['body']);
    $bad = [];
    foreach (["$base-800.jpg", "$logoBase-1200.png", "$base-400.png", "$base-0400.jpg", "$base-400.jpg.part", str_repeat('b', 32) . '-400.jpg'] as $n) {
        $bad[$n] = http('GET', "/uploads/$n", null, [], false)['status'];
    }
    check('copies that do not exist -> 404', array_unique(array_values($bad)) === [404], json_encode($bad));

    // the post page: srcset with the copies, the 1200 copy as src, the upright size
    $r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Responsive pictures', 'body' => "![Holiday]($photoUrl)\n\n![Logo]($logoUrl)", 'published' => '1']);
    $respId = (int)(preg_match('~/admin/posts/(\d+)/edit~', header_of($r, 'location'), $m) ? $m[1] : 0);
    $r = http('GET', '/posts/responsive-pictures', null, [], false);
    check('post page: <img> with srcset, sizes, width and height', has($r['body'],
        "<img src=\"/uploads/$base-1200.jpg\" srcset=\"/uploads/$base-400.jpg 400w, /uploads/$base-1200.jpg 1200w\" sizes=\"",
        'width="1400" height="2600" alt="Holiday"',
        "<img src=\"/uploads/$logoBase-400.png\" srcset=\"/uploads/$logoBase-400.png 400w, $logoUrl 900w\""), $r['body']);
    check('editor lists the images by their smallest copy', has(http('GET', "/admin/posts/$respId/edit")['body'], "/uploads/$base-400.jpg", "/uploads/$logoBase-400.png"));
    $files = count(glob("$uploads/*"));
    http('POST', "/admin/posts/$respId/delete", ['_token' => $token]);
    clearstatcache();
    check('deleting the post deletes the images and their copies', count(glob("$uploads/*")) === $files - 5 && glob("$uploads/$base*") === [] && glob("$uploads/$logoBase*") === []
        && http('GET', "/uploads/$base-400.jpg", null, [], false)['status'] === 404);
}

// ---- autosave
$draft = ['title' => 'Half-written', 'slug' => '', 'tags' => 'wip', 'body' => "Autosaved **text** <b>", 'post' => 'new'];
check('autosave without the CSRF token -> 419', http('POST', '/admin/drafts', $draft, ['Accept' => 'application/json'])['status'] === 419);
check('autosave without login -> 401', http('POST', '/admin/drafts', $draft, ['X-CSRF-Token' => $token], false)['status'] === 401);
$r = http('POST', '/admin/drafts', $draft, ['X-CSRF-Token' => $token, 'Accept' => 'application/json']);
$j = json_decode($r['body'], true) ?? [];
check('autosave -> 200 JSON with the time', $r['status'] === 200 && ($j['saved'] ?? false) === true && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $j['saved_at'] ?? '') === 1, $r['body']);
$r = http('GET', '/admin/posts/new');
check('reopening the editor: restore prompt', has($r['body'], 'There is an autosaved version from', 'href="/admin/posts/new?draft=restore"', 'action="/admin/drafts/discard"')
    && !str_contains($r['body'], 'Autosaved **text**'));
$r = http('GET', '/admin/posts/new?draft=restore');
check('restore: the editor holds the autosaved text (escaped)', has($r['body'], 'This is the autosaved version from', 'value="Half-written"', 'Autosaved **text** &lt;b&gt;</textarea>', 'value="wip"'));
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Half-written', 'body' => 'Now finished.', 'tags' => 'wip']);
$draftEdit = header_of($r, 'location');
$draftId = (int)(preg_match('~/admin/posts/(\d+)/edit~', $draftEdit, $m) ? $m[1] : 0);
check('saving the post removes the autosaved version', $r['status'] === 303 && !str_contains(http('GET', '/admin/posts/new')['body'], 'autosaved version'));
sleep(1); // the autosave must be newer than the post's last change
$r = http('POST', '/admin/drafts', ['title' => 'Half-written', 'slug' => 'half-written', 'tags' => 'wip', 'body' => 'Changed in the editor', 'post' => (string)$draftId],
    ['X-CSRF-Token' => $token, 'Accept' => 'application/json']);
check('autosave of an existing post', $r['status'] === 200);
check('... offered when the post is opened again', str_contains(http('GET', $draftEdit)['body'], "href=\"/admin/posts/$draftId/edit?draft=restore\""));
$r = http('POST', '/admin/drafts', ['title' => 'Half-written', 'slug' => 'half-written', 'tags' => 'wip', 'body' => 'Now finished.', 'post' => (string)$draftId],
    ['X-CSRF-Token' => $token, 'Accept' => 'application/json']);
check('... not offered when it equals the saved post', $r['status'] === 200 && !str_contains(http('GET', $draftEdit)['body'], 'autosaved version'));
http('POST', '/admin/drafts', ['title' => 'X', 'body' => 'Other text', 'post' => (string)$draftId], ['X-CSRF-Token' => $token, 'Accept' => 'application/json']);
$r = http('POST', '/admin/drafts/discard', ['_token' => $token, 'post' => (string)$draftId]);
check('discard the autosaved version -> 303, prompt gone', $r['status'] === 303 && header_of($r, 'location') === $draftEdit
    && !str_contains(http('GET', $draftEdit)['body'], 'autosaved version from'));
$r = http('POST', '/admin/drafts', ['title' => 'X', 'body' => 'Y', 'post' => '999999'], ['X-CSRF-Token' => $token, 'Accept' => 'application/json']);
check('autosave for an unknown post -> 404 JSON', $r['status'] === 404 && isset(json_decode($r['body'], true)['error']));
http('POST', "/admin/posts/$draftId/delete", ['_token' => $token]);

// ---- two-factor authentication
$login = static function () use ($adminEmail, $adminPassword): array {
    $token = csrf(http('GET', '/login')['body']);
    return http('POST', '/login', ['_token' => $token, 'email' => $adminEmail, 'password' => $adminPassword, 'next' => '/admin']);
};
$code2fa = static fn (string $code): array => http('POST', '/login/2fa', ['_token' => csrf(http('GET', '/login/2fa')['body']), 'code' => $code]);
$logout = static function (): void {
    http('POST', '/logout', ['_token' => csrf(http('GET', '/admin')['body'])]);
};
$r = http('GET', '/admin/security');
check('security page: 2FA off, set-up button', $r['status'] === 200 && has($r['body'], '2FA off', 'action="/admin/security/2fa/setup"'));
check('admin: link to the security page', str_contains(http('GET', '/admin')['body'], 'href="/admin/security"'));
$r = http('POST', '/admin/security/2fa/setup', ['_token' => $token]);
$r2 = http('GET', '/admin/security');
preg_match('~otpauth://totp/Test%20blog:editor%40example\.com\?secret=([A-Z2-7]{32})&amp;issuer=Test%20blog&amp;algorithm=SHA1&amp;digits=6&amp;period=30~', $r2['body'], $m);
$secret = $m[1] ?? '';
check('set-up: QR code (SVG), the key and the otpauth:// URI', $r['status'] === 303 && $secret !== '' && has($r2['body'], '<svg xmlns="http://www.w3.org/2000/svg"',
    'class="qr"', '<path d="M4,4h1v1h-1z', trim(chunk_split($secret, 4, ' '))), substr($r2['body'], 0, 300));
check('set-up: the secret is not stored before it is confirmed', http('GET', '/admin/security')['status'] === 200
    && (new PDO("sqlite:$tmp/blog.db"))->query('SELECT COUNT(*) FROM users WHERE totp_secret IS NOT NULL')->fetchColumn() == 0);
$r = http('POST', '/admin/security/2fa/enable', ['_token' => $token, 'code' => '000000']);
check('set-up: a wrong code -> 422', $r['status'] === 422 && has($r['body'], 'That code is not right.'));
$r = http('POST', '/admin/security/2fa/enable', ['_token' => $token, 'code' => totp($secret, time())]);
preg_match_all('~<li><code>([a-z2-9]{5}-[a-z2-9]{5})</code></li>~', $r['body'], $m);
$codes = $m[1];
check('set-up: the right code turns 2FA on, 10 recovery codes shown', $r['status'] === 200 && count(array_unique($codes)) === 10
    && has($r['body'], 'Two-factor authentication is on.', '2FA on'), substr($r['body'], 0, 400));
$stored = (string)(new PDO("sqlite:$tmp/blog.db"))->query('SELECT totp_secret FROM users WHERE totp_secret IS NOT NULL')->fetchColumn();
check('the TOTP secret is stored encrypted (APP_KEY)', str_starts_with($stored, 'v2:') && !str_contains($stored, $secret)
    && !str_contains(file_get_contents("$tmp/blog.db") . @file_get_contents("$tmp/blog.db-wal"), $secret), $stored);
check('recovery codes are shown once (only in the answer)', !str_contains(http('GET', '/admin/security')['body'], $codes[0] ?? '-'));
$pdo = new PDO("sqlite:$tmp/blog.db");
$hashes = $pdo->query('SELECT code_hash FROM recovery_codes')->fetchAll(PDO::FETCH_COLUMN);
check('recovery codes are stored hashed', count($hashes) === 10 && !array_filter($hashes, fn ($h) => !preg_match('/^[0-9a-f]{64}$/', $h))
    && !str_contains(file_get_contents("$tmp/blog.db") . @file_get_contents("$tmp/blog.db-wal"), $codes[0] ?? '-'));
$r = http('POST', '/admin/security/recovery-codes', ['_token' => $token, 'password' => 'wrong password']);
check('new recovery codes: wrong password -> 422', $r['status'] === 422 && has($r['body'], 'Wrong password.'));
$old = $codes;
$r = http('POST', '/admin/security/recovery-codes', ['_token' => $token, 'password' => $adminPassword]);
preg_match_all('~<li><code>([a-z2-9]{5}-[a-z2-9]{5})</code></li>~', $r['body'], $m);
$codes = $m[1];
check('new recovery codes with the password', $r['status'] === 200 && count($codes) === 10 && !array_intersect($codes, $old)
    && has($r['body'], 'New recovery codes made'));

$logout();
$r = $login();
check('login with 2FA: the password leads to /login/2fa, not into the admin', $r['status'] === 303 && header_of($r, 'location') === '/login/2fa'
    && http('GET', '/admin')['status'] === 303);
$r = http('GET', '/login/2fa');
check('2FA step page', $r['status'] === 200 && has($r['body'], 'Two-factor authentication', 'name="code"', 'autocomplete="one-time-code"'));
check('2FA step without the CSRF token -> 419', http('POST', '/login/2fa', ['code' => '123456'])['status'] === 419);
$r = $code2fa('000000');
check('2FA step: wrong code -> 422', $r['status'] === 422 && has($r['body'], 'That code is not right.'));
$next = totp($secret, time() + 30); // the code of the next step: the one of this step was used to turn 2FA on
$r = $code2fa($next);
check('2FA step: the right code -> 303 /admin, signed in', $r['status'] === 303 && header_of($r, 'location') === '/admin' && http('GET', '/admin')['status'] === 200);
$logout();
$login();
check('2FA step: a used code cannot be used again (replay)', $code2fa($next)['status'] === 422);
check('2FA step: a recovery code from before they were replaced does not work', $code2fa($old[0])['status'] === 422);
$r = $code2fa(strtoupper($codes[0]));
check('2FA step: a recovery code (any case) -> signed in', $r['status'] === 303 && http('GET', '/admin')['status'] === 200);
check('security page: 9 recovery codes left', str_contains(http('GET', '/admin/security')['body'], '9 unused recovery codes.'));
$r = http('GET', '/admin/security?lang=uz');
check('security page in Uzbek', has($r['body'], 'Ikki bosqichli autentifikatsiya', '9 ta ishlatilmagan zaxira kod.'));
http('GET', '/?lang=en');
$logout();
$login();
$r = $code2fa($codes[0]);
check('2FA step: a recovery code works once', $r['status'] === 422);
foreach (range(1, 4) as $i) {
    $code2fa('11111' . $i);
}
$r = $code2fa($codes[1]);
check('2FA step: 5 wrong codes -> 429 with Retry-After, even for a right code', $r['status'] === 429 && (int)header_of($r, 'retry-after') > 0
    && has($r['body'], 'Too many attempts'));
check('... and the refused recovery code is not used up', (int)$pdo->query('SELECT COUNT(*) FROM recovery_codes WHERE used_at IS NULL')->fetchColumn() === 9);
[$c, $out] = blog($bin, $env, 'user:2fa-off', $adminEmail);
check('blog user:2fa-off (lost phone and codes)', $c === 0 && str_contains($out, 'is off'), $out);
$r = $login();
check('without 2FA the password signs in directly', $r['status'] === 303 && header_of($r, 'location') === '/admin' && http('GET', '/admin')['status'] === 200);
check('GET /login/2fa without a password step -> /login', header_of(http('GET', '/login/2fa'), 'location') === '/login');
$token = csrf(http('GET', '/admin')['body']);
http('POST', '/admin/security/2fa/setup', ['_token' => $token]);
preg_match('~secret=([A-Z2-7]{32})~', http('GET', '/admin/security')['body'], $m);
$r = http('POST', '/admin/security/2fa/enable', ['_token' => $token, 'code' => totp($m[1] ?? '', time())]);
check('2FA on again', $r['status'] === 200 && str_contains(http('GET', '/admin/security')['body'], '2FA on'));
$r = http('POST', '/admin/security/2fa/disable', ['_token' => $token, 'password' => 'not my password']);
check('turn off 2FA: wrong password -> 422, still on', $r['status'] === 422 && has($r['body'], 'Wrong password.', '2FA on'));
$r = http('POST', '/admin/security/2fa/disable', ['_token' => $token, 'password' => $adminPassword]);
check('turn off 2FA with the password', $r['status'] === 303 && has(http('GET', '/admin/security')['body'], 'Two-factor authentication is off.', '2FA off')
    && (int)$pdo->query('SELECT COUNT(*) FROM recovery_codes')->fetchColumn() === 0);

// ---- logout
$r = http('POST', '/logout', ['_token' => $token]);
check('logout -> 303, cookie cleared', $r['status'] === 303 && has(header_of($r, 'set-cookie'), 'Max-Age=0') && !isset($jar['blog_session']));
check('after logout: /admin redirects to login', http('GET', '/admin')['status'] === 303);

// ---- JSON API
$r = http('GET', '/api/posts?per_page=3');
$j = json_decode($r['body'], true);
check('API list: JSON, meta, CORS', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'application/json')
    && count($j['data'] ?? []) === 3 && ($j['meta']['total'] ?? 0) === 12 && ($j['meta']['last_page'] ?? 0) === 4
    && header_of($r, 'access-control-allow-origin') === '*', $r['body']);
check('API list: post fields', array_keys($j['data'][0] ?? []) === ['id', 'slug', 'title', 'excerpt', 'published', 'status', 'published_at', 'publish_at', 'cover', 'updated_at',
    'tags', 'comment_count', 'reading_minutes', 'url'] && str_starts_with($j['data'][0]['url'], "http://127.0.0.1:$port/posts/"), json_encode($j['data'][0] ?? null));
$j = json_decode(http('GET', '/api/posts?tag=security')['body'], true);
check('API list: ?tag=', ($j['meta']['total'] ?? 0) === 2 && count(array_filter($j['data'], fn ($p) => in_array('security', $p['tags'], true))) === 2);
$j = json_decode(http('GET', '/api/posts?q=postgresql')['body'], true);
check('API list: ?q= search', ($j['data'][0]['slug'] ?? '') === 'postgresql-when-you-outgrow-one-file');
$r = http('GET', '/api/posts/writing-posts-in-markdown');
$j = json_decode($r['body'], true)['data'] ?? [];
check('API show: body, html, comments', $r['status'] === 200 && str_contains($j['html'] ?? '', '<h3 id="supported-syntax">')
    && str_contains($j['body'] ?? '', '### Supported syntax') && count($j['comments'] ?? []) === 1 && ($j['author'] ?? '') === 'Admin');
$r = http('GET', '/api/posts/nope');
check('API show: 404 JSON', $r['status'] === 404 && (json_decode($r['body'], true)['error'] ?? '') === 'Post not found');
$r = http('GET', '/api/posts/ideas-for-the-next-posts');
check('API show: draft hidden without token', $r['status'] === 404);
$auth = ['Authorization' => "Bearer $apiToken", 'Content-Type' => 'application/json'];
$r = http('GET', '/api/posts/ideas-for-the-next-posts', null, $auth);
check('API show: draft visible with token', $r['status'] === 200);
$new = json_encode(['title' => 'Posted via the API', 'body' => "From **curl**. Zanzibarquux <script>alert(1)</script> was here.", 'tags' => ['api', 'automation'], 'published' => true]);
$found = static fn (string $q): int => preg_match('~(\d+) results? for~', http('GET', '/search?q=' . rawurlencode($q))['body'], $fm) ? (int)$fm[1] : 0;
$r = http('POST', '/api/posts', $new, ['Content-Type' => 'application/json']);
check('API create without token -> 401 + WWW-Authenticate', $r['status'] === 401 && header_of($r, 'www-authenticate') === 'Bearer');
$r = http('POST', '/api/posts', $new, ['Authorization' => 'Bearer wrong', 'Content-Type' => 'application/json']);
check('API create with a wrong token -> 401', $r['status'] === 401);
$r = http('POST', '/api/posts', '{"title": ""}', $auth);
$j = json_decode($r['body'], true);
check('API create invalid -> 422 with errors', $r['status'] === 422 && isset($j['errors']['title'], $j['errors']['body']), $r['body']);
$r = http('POST', '/api/posts', 'not json', $auth);
check('API create with a non-JSON body -> 400', $r['status'] === 400);
$r = http('POST', '/api/posts', $new, $auth);
$j = json_decode($r['body'], true)['data'] ?? [];
check('API create -> 201 + Location', $r['status'] === 201 && header_of($r, 'location') === '/api/posts/posted-via-the-api'
    && $j['tags'] === ['api', 'automation'] && $j['published'] === true && str_contains($j['html'], '<strong>curl</strong>'), $r['body']);
$r = http('GET', '/search?q=zanzibar');
check('search index: a new post is found at once, its snippet escaped', has($r['body'], '1 result for “zanzibar”',
    '<p class="snippet">From curl. <mark>Zanzibarquux</mark> &lt;script&gt;alert(1)&lt;/script&gt; was here.</p>') && !str_contains($r['body'], '<script>alert'));
$r = http('PUT', '/api/posts/posted-via-the-api', '{"title": "Updated via the API", "published": false}', $auth);
$j = json_decode($r['body'], true)['data'] ?? [];
check('API update (partial)', $r['status'] === 200 && $j['title'] === 'Updated via the API' && $j['published'] === false && $j['tags'] === ['api', 'automation']
    && $j['slug'] === 'posted-via-the-api');
$r = http('PATCH', '/api/posts/posted-via-the-api', '{"published": true}', $auth);
check('API PATCH', $r['status'] === 200 && (json_decode($r['body'], true)['data']['published'] ?? null) === true);
check('search index: unpublished posts are not found, published again they are (new title)', $found('zanzibarquux') === 1
    && str_contains(http('GET', '/search?q=zanzibarquux')['body'], '<mark>Zanzibarquux</mark>') && has(http('GET', '/search?q=updated+api')['body'], '<mark>Updated</mark> via the <mark>API</mark>'));
$r = http('PATCH', '/api/posts/posted-via-the-api', '{"body": "Now about Kilimanjaroquux."}', $auth);
check('search index follows an update: the old word is gone, the new one found', $r['status'] === 200 && $found('zanzibarquux') === 0 && $found('kilimanjaroquux') === 1);
$r = http('DELETE', '/api/posts/posted-via-the-api', null, ['Authorization' => "Bearer $apiToken"]);
check('API delete -> 204', $r['status'] === 204 && http('GET', '/api/posts/posted-via-the-api')['status'] === 404);
check('search index follows a delete', $found('kilimanjaroquux') === 0 && has(http('GET', '/search?q=kilimanjaroquux')['body'], 'Nothing found'));
$r = http('OPTIONS', '/api/posts', null, ['Origin' => 'https://example.com', 'Access-Control-Request-Method' => 'POST']);
check('API CORS preflight', $r['status'] === 204 && has(header_of($r, 'access-control-allow-headers'), 'Authorization'));
$r = http('GET', '/api/nope');
check('API unknown route: 404 JSON', $r['status'] === 404 && json_decode($r['body'], true) !== null);

// ---- feeds: RSS 2.0 and Atom
/** a well-formed XML document (DOMDocument), or the parser's errors */
function xml_doc(string $xml): DOMDocument|string
{
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $doc = new DOMDocument();
    $ok = $doc->loadXML($xml, LIBXML_NONET);
    $errors = implode('; ', array_map(static fn ($e) => trim($e->message) . " (line $e->line)", libxml_get_errors()));
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $ok && $errors === '' ? $doc : ($errors ?: 'not XML');
}
$r = http('GET', '/feed.xml');
$doc = xml_doc($r['body']);
$xml = @simplexml_load_string($r['body']);
check('RSS: well-formed XML (DOMDocument), RSS 2.0 with the published posts', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'application/rss+xml')
    && $doc instanceof DOMDocument && $doc->documentElement->nodeName === 'rss' && $xml !== false && (string)$xml['version'] === '2.0' && count($xml->channel->item) === 12
    && (string)$xml->channel->title === 'Test blog', is_string($doc) ? $doc : substr($r['body'], 0, 400));
$titles = $xml !== false ? array_map('strval', iterator_to_array($xml->channel->xpath('item/title'), false)) : [];
check('RSS: newest first, no drafts, absolute links, HTML description', ($titles[0] ?? '') === 'One binary, zero dependencies'
    && !in_array('Ideas for the next posts', $titles, true) && str_starts_with((string)($xml->channel->item[0]->link ?? ''), "http://127.0.0.1:$port/posts/")
    && str_contains((string)($xml->channel->item[0]->description ?? ''), '<strong>single native binary</strong>'));
$r = http('GET', '/atom.xml');
$adoc = xml_doc($r['body']);
$atom = @simplexml_load_string($r['body']);
if ($atom !== false) {
    $atom->registerXPathNamespace('a', 'http://www.w3.org/2005/Atom');
}
$iso = '~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~';
$ids = $atom !== false ? array_map('strval', $atom->xpath('/a:feed/a:entry/a:id')) : [];
check('Atom: well-formed XML (DOMDocument), an Atom 1.0 feed of the same posts', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'application/atom+xml')
    && $adoc instanceof DOMDocument && $adoc->documentElement->namespaceURI === 'http://www.w3.org/2005/Atom' && $adoc->documentElement->localName === 'feed'
    && count($ids) === 12 && count(array_unique($ids)) === 12 && (string)$atom->title === 'Test blog'
    && (string)($atom->xpath('/a:feed/a:entry[1]/a:title')[0] ?? '') === 'One binary, zero dependencies', is_string($adoc) ? $adoc : substr($r['body'], 0, 400));
$self = $atom !== false ? (string)($atom->xpath('/a:feed/a:link[@rel="self"]/@href')[0] ?? '') : '';
$updatedOk = $atom !== false && preg_match($iso, (string)$atom->updated) === 1;
foreach ($atom !== false ? $atom->xpath('/a:feed/a:entry') : [] as $entry) {
    $updatedOk = $updatedOk && preg_match($iso, (string)$entry->updated) === 1 && preg_match($iso, (string)$entry->published) === 1
        && (string)$entry->updated <= (string)$atom->updated && str_starts_with((string)$entry->link['href'], "http://127.0.0.1:$port/posts/");
}
check('Atom: absolute self link, entry ids, RFC 3339 published / updated dates, HTML content, authors and categories', $self === "http://127.0.0.1:$port/atom.xml"
    && $updatedOk && str_starts_with($ids[0] ?? '', 'tag:127.0.0.1,') && str_contains((string)($atom->entry[0]->content ?? ''), '<strong>single native binary</strong>')
    && (string)($atom->entry[0]->content['type'] ?? '') === 'html' && (string)($atom->entry[0]->author->name ?? '') === 'Admin'
    && (string)($atom->entry[0]->category[0]['term'] ?? '') === 'deployment');

// escaping: markup, quotes, ampersands, characters XML forbids, non-ASCII; site-relative links made absolute
$evil = "Feeds & <b>escaping</b> \"quoted\" 'single' ]]> \x01\x1f ünïcödé ✶";
$r = http('POST', '/api/posts', json_encode(['title' => $evil, 'tags' => ['a&b <tag>'], 'published' => true,
    'body' => "Text with <script>alert(1)</script> & an image: ![pic](/uploads/0123456789abcdef0123456789abcdef.png) and [a post](/posts/hello-world) and [ext](https://example.com/x?a=1&b=2)."]), $auth);
$evilSlug = json_decode($r['body'], true)['data']['slug'] ?? '';
$clean = "Feeds & <b>escaping</b> \"quoted\" 'single' ]]>  ünïcödé ✶";
foreach (['/feed.xml' => 'item', '/atom.xml' => 'entry'] as $url => $tag) {
    $r = http('GET', $url);
    $d = xml_doc($r['body']);
    $first = $d instanceof DOMDocument ? $d->getElementsByTagName($tag)->item(0) : null;
    $title = $first?->getElementsByTagName('title')->item(0)?->textContent;
    $html = $first?->getElementsByTagName($tag === 'item' ? 'description' : 'content')->item(0)?->textContent ?? '';
    check("$url: still well-formed with markup, quotes, ]]> and control characters in a post; the title round-trips", $d instanceof DOMDocument && $title === $clean
        && has($html, 'Text with &lt;script&gt;alert(1)&lt;/script&gt; &amp; an image', "src=\"http://127.0.0.1:$port/uploads/0123456789abcdef0123456789abcdef.png\"",
            "href=\"http://127.0.0.1:$port/posts/hello-world\"", 'href="https://example.com/x?a=1&amp;b=2"') && !str_contains($r['body'], '<b>escaping'),
        is_string($d) ? $d : json_encode([$title, substr($html, 0, 300)]));
}

// at most the 20 newest posts
$extra = [];
for ($i = 1; $i <= 9; $i++) {
    $r = http('POST', '/api/posts', json_encode(['title' => "Feed filler $i", 'body' => "Filler $i.", 'published' => true]), $auth);
    $extra[] = json_decode($r['body'], true)['data']['slug'] ?? '';
}
$rss = @simplexml_load_string(http('GET', '/feed.xml')['body']);
$atom = @simplexml_load_string(http('GET', '/atom.xml')['body']);
check('feeds: the 20 newest of 22 published posts, newest first', $rss !== false && $atom !== false && count($rss->channel->item) === 20 && count($atom->entry) === 20
    && (string)$rss->channel->item[0]->title === 'Feed filler 9' && (string)$atom->entry[0]->title === 'Feed filler 9'
    && !str_contains(json_encode($rss), 'Hello, world'), json_encode(array_map('strval', iterator_to_array($rss->channel->xpath('item/title') ?: [], false))));

// updated dates: editing an older post changes its <updated> (and the feed's), not its <published>
$pdoT = new PDO("sqlite:$tmp/blog.db");
$pdoT->exec("UPDATE posts SET updated_at = '2020-01-01 00:00:00', published_at = '2020-01-01 00:00:00', created_at = '2020-01-01 00:00:00'");
$pdoT->exec("UPDATE posts SET published_at = '2020-01-02 00:00:00' WHERE slug = 'feed-filler-9'");
// the time of the last deletion (a floor for Last-Modified, see the HTTP caching checks below) is not wanted here
$pdoT->exec("DELETE FROM settings WHERE name = 'content_changed_at'");
$r = http('GET', '/atom.xml');
$lastModified = header_of($r, 'last-modified');
check('feeds: Last-Modified is the newest change; If-Modified-Since -> 304', $lastModified === 'Thu, 02 Jan 2020 00:00:00 GMT'
    && http('GET', '/atom.xml', null, ['If-Modified-Since' => $lastModified])['status'] === 304
    && http('GET', '/feed.xml', null, ['If-Modified-Since' => $lastModified])['status'] === 304
    && http('GET', '/feed.xml', null, ['If-Modified-Since' => 'Wed, 01 Jan 2020 00:00:00 GMT'])['status'] === 200, $lastModified);
sleep(1);
$r = http('PATCH', '/api/posts/feed-filler-3', '{"body": "Filler 3, edited."}', $auth);
$atom = @simplexml_load_string(http('GET', '/atom.xml')['body']);
$rss = @simplexml_load_string(http('GET', '/feed.xml')['body']);
$entry = $atom !== false ? array_values(array_filter(iterator_to_array($atom->entry, false), fn ($e) => (string)$e->title === 'Feed filler 3'))[0] ?? null : null;
$now = gmdate('Y-m-d\TH');
check('feeds: an edited post: new <updated>, same <published>; the feed\'s <updated> / lastBuildDate follow', $r['status'] === 200 && $entry !== null
    && (string)$entry->published === '2020-01-01T00:00:00Z' && str_starts_with((string)$entry->updated, $now) && (string)$atom->updated === (string)$entry->updated
    && strtotime((string)$rss->channel->lastBuildDate) === strtotime((string)$entry->updated)
    && str_contains((string)$entry->content, 'Filler 3, edited.'), json_encode($entry));
foreach ([...$extra, $evilSlug] as $slug) {
    http('DELETE', "/api/posts/$slug", null, ['Authorization' => "Bearer $apiToken"]);
}

// ---- HTTP caching of the feeds and the sitemap: ETag + Last-Modified, 304, made again when a post changes
$r = http('POST', '/api/posts', json_encode(['title' => 'Cache test post', 'body' => 'Cached body.', 'tags' => ['cachetag'], 'published' => true]), $auth);
$cacheDocs = ['/feed.xml', '/atom.xml', '/sitemap.xml', '/tag/cachetag/feed.xml', '/authors/admin/feed.xml'];
$validators = $cacheOk = [];
foreach ($cacheDocs as $doc) {
    $r = http('GET', $doc, null, [], false);
    $etag = header_of($r, 'etag');
    $lm = header_of($r, 'last-modified');
    $nm = http('GET', $doc, null, ['If-None-Match' => $etag], false);
    $cacheOk[$doc] = $r['status'] === 200 && preg_match('~^"[0-9a-f]{32}"$~', $etag) === 1 && $lm !== '' && header_of($r, 'cache-control') === 'public, no-cache'
        && $nm['status'] === 304 && $nm['body'] === '' && header_of($nm, 'etag') === $etag && header_of($nm, 'last-modified') === $lm
        && http('GET', $doc, null, ['If-None-Match' => "\"0123\", W/$etag"], false)['status'] === 304
        && http('GET', $doc, null, ['If-None-Match' => '*'], false)['status'] === 304
        && http('GET', $doc, null, ['If-None-Match' => '"0123"', 'If-Modified-Since' => $lm], false)['status'] === 200
        && http('GET', $doc, null, ['If-Modified-Since' => $lm], false)['status'] === 304
        && http('GET', $doc, null, ['If-Modified-Since' => gmdate('D, d M Y H:i:s', strtotime($lm) - 1) . ' GMT'], false)['status'] === 200;
    $validators[$doc] = [$etag, $lm];
}
check('feeds, tag and author feeds, sitemap: ETag + Last-Modified, Cache-Control: no-cache; If-None-Match (a list, weak, *) -> 304 without a body; it wins over If-Modified-Since',
    !in_array(false, $cacheOk, true), json_encode($cacheOk));
$uz = http('GET', '/feed.xml', null, ['Accept-Language' => 'uz'], false);
check('feeds: another language is another document (its own ETag)', $uz['status'] === 200 && header_of($uz, 'etag') !== $validators['/feed.xml'][0]
    && http('GET', '/feed.xml', null, ['Accept-Language' => 'uz', 'If-None-Match' => header_of($uz, 'etag')], false)['status'] === 304);
sleep(1); // a new second, so the changed post's <lastmod> differs too
$r = http('PATCH', '/api/posts/cache-test-post', json_encode(['title' => 'Cache test post, edited']), $auth);
$changed = [];
foreach (array_slice($cacheDocs, 0, 4) as $doc) {
    $again = http('GET', $doc, null, ['If-None-Match' => $validators[$doc][0]], false);
    $changed[$doc] = $again['status'] === 200 && header_of($again, 'etag') !== $validators[$doc][0] && strtotime(header_of($again, 'last-modified')) > strtotime($validators[$doc][1])
        && ($doc === '/sitemap.xml' || str_contains($again['body'], 'Cache test post, edited'));
}
check('a post changes: the cached documents are made again (the old ETag gets 200, a new ETag, a newer Last-Modified)', $r['status'] === 200 && !in_array(false, $changed, true), json_encode($changed));
$before = http('GET', '/feed.xml', null, [], false);
sleep(1);
http('DELETE', '/api/posts/cache-test-post', null, $auth);
$after = http('GET', '/feed.xml', null, ['If-None-Match' => header_of($before, 'etag'), 'If-Modified-Since' => header_of($before, 'last-modified')], false);
check('a post is deleted: a new ETag, and Last-Modified does not go back in time (If-Modified-Since alone gets the new feed too)', $after['status'] === 200
    && !str_contains($after['body'], 'cache-test-post') && strtotime(header_of($after, 'last-modified')) > strtotime(header_of($before, 'last-modified'))
    && http('GET', '/feed.xml', null, ['If-Modified-Since' => header_of($before, 'last-modified')], false)['status'] === 200
    && http('GET', '/tag/cachetag/feed.xml', null, [], false)['status'] === 404, header_of($before, 'last-modified') . ' / ' . header_of($after, 'last-modified'));
$r = http('GET', '/robots.txt', null, [], false);
check('robots.txt names the sitemap', has($r['body'], "Sitemap: http://127.0.0.1:$port/sitemap.xml"));

// ---- authors, tags and SEO: robots.txt, sitemap, canonical links, meta tags, Open Graph, JSON-LD, slug redirects
/**
 * The <head> of a page, parsed with DOMDocument: meta name/property => contents, link rel => hrefs, the JSON-LD
 * blocks (json_decode()d; null for invalid JSON) and the raw text.
 * @return array{meta: array<string, list<string>>, links: array<string, list<string>>, ld: list<mixed>, raw: string, title: string}
 */
function head_of(string $html): array
{
    $raw = preg_match('~<head>(.*?)</head>~s', $html, $m) ? $m[1] : '';
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?><html><head>' . $raw . '</head><body></body></html>', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $out = ['meta' => [], 'links' => [], 'ld' => [], 'raw' => $raw, 'title' => (string)$doc->getElementsByTagName('title')->item(0)?->textContent];
    foreach ($doc->getElementsByTagName('meta') as $el) {
        $key = $el->getAttribute('name') ?: $el->getAttribute('property');
        if ($key !== '') {
            $out['meta'][$key][] = $el->getAttribute('content');
        }
    }
    foreach ($doc->getElementsByTagName('link') as $el) {
        $out['links'][$el->getAttribute('rel')][] = $el->getAttribute('href');
    }
    foreach ($doc->getElementsByTagName('script') as $el) {
        if ($el->getAttribute('type') === 'application/ld+json') {
            $out['ld'][] = json_decode($el->textContent, true);
        }
    }
    return $out;
}

function meta_of(array $head, string $key): string
{
    return $head['meta'][$key][0] ?? '';
}

/** the sitemaps.org 0.9 schema (the parts the blog writes), to validate sitemaps with DOMDocument::schemaValidateSource() */
const SITEMAP_XSD = <<<'XSD'
<?xml version="1.0" encoding="UTF-8"?>
<xsd:schema xmlns:xsd="http://www.w3.org/2001/XMLSchema" targetNamespace="http://www.sitemaps.org/schemas/sitemap/0.9"
  xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" elementFormDefault="qualified">
  <xsd:simpleType name="loc"><xsd:restriction base="xsd:anyURI"><xsd:minLength value="12"/><xsd:maxLength value="2048"/></xsd:restriction></xsd:simpleType>
  <xsd:simpleType name="lastmod"><xsd:union memberTypes="xsd:date xsd:dateTime"/></xsd:simpleType>
  <xsd:element name="urlset"><xsd:complexType><xsd:sequence>
    <xsd:element name="url" minOccurs="0" maxOccurs="50000"><xsd:complexType><xsd:sequence>
      <xsd:element name="loc" type="loc"/><xsd:element name="lastmod" type="lastmod" minOccurs="0"/>
      <xsd:any namespace="##other" processContents="lax" minOccurs="0" maxOccurs="unbounded"/>
    </xsd:sequence></xsd:complexType></xsd:element>
  </xsd:sequence></xsd:complexType></xsd:element>
  <xsd:element name="sitemapindex"><xsd:complexType><xsd:sequence>
    <xsd:element name="sitemap" maxOccurs="50000"><xsd:complexType><xsd:sequence>
      <xsd:element name="loc" type="loc"/><xsd:element name="lastmod" type="lastmod" minOccurs="0"/>
    </xsd:sequence></xsd:complexType></xsd:element>
  </xsd:sequence></xsd:complexType></xsd:element>
</xsd:schema>
XSD;

/** a sitemap or sitemap index checked against SITEMAP_XSD: [the document or the errors, its <loc> => <lastmod>] */
function sitemap_doc(string $xml): array
{
    $doc = xml_doc($xml);
    if (!$doc instanceof DOMDocument) {
        return [$doc, []];
    }
    $prev = libxml_use_internal_errors(true);
    $valid = $doc->schemaValidateSource(SITEMAP_XSD);
    $errors = implode('; ', array_map(static fn ($e) => trim($e->message), libxml_get_errors()));
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $locs = [];
    foreach ($doc->getElementsByTagNameNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'loc') as $loc) {
        $locs[$loc->textContent] = (string)$loc->parentNode->getElementsByTagName('lastmod')->item(0)?->textContent;
    }
    return [$valid ? $doc : ($errors ?: 'invalid'), $locs];
}

$jar = [];
$login();
$token = csrf(http('GET', '/admin')['body']);
$base = "http://127.0.0.1:$port";
$w3c = '~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~';

$r = http('GET', '/robots.txt', null, [], false);
check('robots.txt: disallows /admin, names the sitemap (absolute URL)', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'text/plain')
    && has($r['body'], "User-agent: *\n", "Disallow: /admin\n", "Sitemap: $base/sitemap.xml\n"), $r['body']);

$published = (int)$pdoT->query('SELECT COUNT(*) FROM posts WHERE published = 1')->fetchColumn();
$tagCount = (int)$pdoT->query('SELECT COUNT(DISTINCT pt.tag_id) FROM post_tag pt JOIN posts p ON p.id = pt.post_id AND p.published = 1')->fetchColumn();
$translatedCount = (int)$pdoT->query('SELECT COUNT(*) FROM post_translations tr JOIN posts p ON p.id = tr.post_id AND p.published = 1')->fetchColumn();
$r = http('GET', '/sitemap.xml', null, [], false);
[$sdoc, $locs] = sitemap_doc($r['body']);
$lastmods = array_filter($locs, static fn (string $l): bool => preg_match($w3c, $l) === 1);
check('sitemap.xml: valid sitemaps.org 0.9 XML (DOMDocument + schema): home and /tags in both languages, every tag, the author, every published post and translation, each with <lastmod>',
    $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'application/xml') && $sdoc instanceof DOMDocument
    && $sdoc->documentElement->localName === 'urlset' && count($locs) === 4 + $tagCount + 1 + $published + $translatedCount && $translatedCount === 3 && count($lastmods) === count($locs)
    && isset($locs["$base/"], $locs["$base/tags"], $locs["$base/tags/security"], $locs["$base/authors/admin"], $locs["$base/posts/writing-posts-in-markdown"])
    && !isset($locs["$base/posts/ideas-for-the-next-posts"]) && !preg_grep('~^http://[^/]+/(admin|search|login)~', array_keys($locs)),
    is_string($sdoc) ? $sdoc : json_encode([count($locs), $tagCount, $published, $translatedCount]));
$postMods = array_filter($locs, static fn (string $l): bool => str_starts_with($l, "$base/posts/"), ARRAY_FILTER_USE_KEY); // the default language's
check('sitemap.xml: <lastmod> is the post\'s last change; the home page\'s the newest post\'s; the author\'s the profile\'s when newer', ($locs["$base/posts/hello-world"] ?? '') === '2020-01-01T00:00:00Z'
    && ($locs["$base/"] ?? '') === max($postMods) && ($locs["$base/authors/admin"] ?? '') > max($postMods), json_encode(array_slice($locs, 0, 5)));
$lm = header_of($r, 'last-modified');
check('sitemap.xml: Last-Modified; If-Modified-Since -> 304', $lm !== '' && http('GET', '/sitemap.xml', null, ['If-Modified-Since' => $lm], false)['status'] === 304);
check('sitemap parts only exist for a sitemap index -> 404', http('GET', '/sitemap-1.xml', null, [], false)['status'] === 404);

// tags: the index, pages with pagination, a feed per tag; slugs unique and stable
$tagPosts = [];
$api = static function (array $data) use ($auth): array {
    $r = http('POST', '/api/posts', json_encode($data + ['published' => true]), $auth);
    return json_decode($r['body'], true)['data'] ?? [];
};
for ($i = 1; $i <= 6; $i++) {
    $tagPosts[] = $api(['title' => "Paging $i", 'body' => "Paging post $i.", 'tags' => ['Paging test', $i % 2 ? 'C' : 'C++']])['slug'] ?? '';
}
$tagPosts[] = $api(['title' => 'Sharp', 'body' => 'C sharp.', 'tags' => ['c#', 'c++']])['slug'] ?? '';
$r = http('GET', '/tags', null, [], false);
$h = head_of($r['body']);
check('/tags: every tag with its number of posts, canonical', $r['status'] === 200 && has($r['body'], '<h1 class="page-title">Tags', 'href="/tags/paging-test">#Paging test</a>',
    '<span class="count">6 posts</span>', 'href="/tags/security">#security</a>') && ($h['links']['canonical'][0] ?? '') === "$base/tags"
    && meta_of($h, 'robots') === '', $r['body']);
check('tag slugs: unique ("C" c, "C++" c-2, "c#" c-3) and stable ("c++" is the tag "C++")', has($r['body'], 'href="/tags/c">#C</a>', 'href="/tags/c-2">#C++</a>',
    'href="/tags/c-3">#c#</a>') && substr_count($r['body'], 'href="/tags/c-2"') === 1 && str_contains(http('GET', '/tags/c-2')['body'], 'Sharp')
    && (int)$pdoT->query("SELECT COUNT(*) FROM tags WHERE slug IN ('c', 'c-2', 'c-3', 'c-4')")->fetchColumn() === 3);
$r = http('GET', '/tags/paging-test', null, [], false);
$h = head_of($r['body']);
$r2 = http('GET', '/tags/paging-test?page=2', null, [], false);
check('tag page: 5 posts a page, a pager, canonical per page, its feed announced', $r['status'] === 200 && substr_count($r['body'], '<article class="card">') === 5
    && has($r['body'], 'Page 1 of 2', 'href="/tags/paging-test?page=2"', 'href="/tag/paging-test/feed.xml"') && substr_count($r2['body'], '<article class="card">') === 1
    && ($h['links']['canonical'][0] ?? '') === "$base/tags/paging-test" && (head_of($r2['body'])['links']['canonical'][0] ?? '') === "$base/tags/paging-test?page=2"
    && in_array("$base/tag/paging-test/feed.xml", $h['links']['alternate'] ?? [], true) && meta_of($h, 'description') === '6 posts tagged “Paging test” on Test blog.');
$r = http('GET', '/tag/paging-test/feed.xml', null, [], false);
$d = xml_doc($r['body']);
$fx = @simplexml_load_string($r['body']);
$fx?->registerXPathNamespace('atom', 'http://www.w3.org/2005/Atom');
check('tag feed: well-formed RSS of the tag\'s posts only, its own self link and title', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'application/rss+xml')
    && $d instanceof DOMDocument && $fx !== false && count($fx->channel->item) === 6 && (string)$fx->channel->title === 'Test blog · #Paging test'
    && (string)($fx->xpath('//atom:link[@rel="self"]/@href')[0] ?? '') === "$base/tag/paging-test/feed.xml" && (string)$fx->channel->link === "$base/tags/paging-test"
    && !str_contains($r['body'], 'Sharp'), is_string($d) ? $d : substr($r['body'], 0, 500));
check('tag feed: the older address /tags/{slug}/feed.xml answers with the same feed', http('GET', '/tags/paging-test/feed.xml', null, [], false)['body'] === $r['body']);
check('tag feed of an unknown tag: 404', http('GET', '/tag/nope/feed.xml', null, [], false)['status'] === 404 && http('GET', '/tags/nope/feed.xml', null, [], false)['status'] === 404);

// a post with a hostile title and an uploaded image: meta tags escaped, og:image the image's large copy, JSON-LD
$hostile = 'Evil "quotes" & \'apos\' <script>alert(1)</script></script><b>bold</b>';
$photo = null;
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(1600, 900);
    imagefilledrectangle($im, 0, 0, 1599, 899, imagecolorallocate($im, 30, 120, 200));
    ob_start();
    imagejpeg($im, null, 70);
    [$mb, $mct] = multipart(['post' => 'new'], ['image' => ['cover.jpg', 'image/jpeg', (string)ob_get_clean()]]);
    $photo = json_decode(http('POST', '/admin/uploads', $mb, ['Content-Type' => $mct, 'Accept' => 'application/json', 'X-CSRF-Token' => $token])['body'], true);
}
$photoUrl = $photo['url'] ?? '';
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => $hostile, 'slug' => 'hostile', 'tags' => 'Paging test, <x>',
    'body' => "First \"line\" with <i>markup</i> & **bold**.\n\n![cover]($photoUrl)\n\nMore text.", 'published' => '1']);
$hostileId = (int)(preg_match('~/admin/posts/(\d+)/edit~', header_of($r, 'location'), $m) ? $m[1] : 0);
$r = http('GET', '/posts/hostile', null, [], false);
$h = head_of($r['body']);
$ld = $h['ld'][0] ?? null;
check('post page: <title>, description, og:* and twitter:* escaped (the hostile title round-trips, no markup gets out)', $r['status'] === 200
    && $h['title'] === "$hostile · Test blog" && meta_of($h, 'og:title') === $hostile && meta_of($h, 'twitter:title') === $hostile
    && meta_of($h, 'description') === 'First "line" with <i>markup</i> & bold.' && meta_of($h, 'og:description') === meta_of($h, 'description')
    && !str_contains($h['raw'], '<script>alert') && !str_contains($h['raw'], '<b>bold') && !str_contains($h['raw'], '<i>markup')
    && substr_count($h['raw'], '</script>') === 1 && has($h['raw'], '&lt;script&gt;alert(1)&lt;/script&gt;', '&quot;quotes&quot;'), $h['raw']);
check('post page: canonical, og:type article, og:url, article:* times, author and tags, twitter card', ($h['links']['canonical'][0] ?? '') === "$base/posts/hostile"
    && meta_of($h, 'og:url') === "$base/posts/hostile" && meta_of($h, 'og:type') === 'article' && meta_of($h, 'og:site_name') === 'Test blog'
    && preg_match($w3c, meta_of($h, 'article:published_time')) === 1 && meta_of($h, 'article:author') === "$base/authors/admin"
    && ($h['meta']['article:tag'] ?? []) === ['<x>', 'Paging test'] && meta_of($h, 'twitter:card') === 'summary_large_image' && meta_of($h, 'robots') === '', json_encode($h['meta']));
$photoBase = substr(basename($photoUrl), 0, 32);
check('og:image: the post\'s first image, its 1200 wide copy, absolute, with its size', $photo === null || (meta_of($h, 'og:image') === "$base/uploads/$photoBase-1200.jpg"
    && meta_of($h, 'og:image:width') === '1200' && meta_of($h, 'og:image:height') === '675' && meta_of($h, 'twitter:image') === meta_of($h, 'og:image')
    && http('GET', "/uploads/$photoBase-1200.jpg", null, [], false)['status'] === 200), json_encode($h['meta']));
check('JSON-LD BlogPosting: valid JSON with the required fields, the title unchanged, "<" written as \\u003C', is_array($ld) && $ld['@context'] === 'https://schema.org'
    && $ld['@type'] === 'BlogPosting' && $ld['headline'] === $hostile && $ld['url'] === "$base/posts/hostile" && $ld['mainEntityOfPage']['@id'] === "$base/posts/hostile"
    && preg_match($w3c, $ld['datePublished'] ?? '') === 1 && preg_match($w3c, $ld['dateModified'] ?? '') === 1 && $ld['author'] === ['@type' => 'Person', 'name' => 'Admin', 'url' => "$base/authors/admin"]
    && $ld['image'] === ($photo !== null ? "$base/uploads/$photoBase-1200.jpg" : "$base/og-image.png") && $ld['keywords'] === ['<x>', 'Paging test']
    && $ld['description'] === meta_of($h, 'description') && ($ld['publisher']['name'] ?? '') === 'Test blog' && str_contains($h['raw'], '\u003Cscript\u003E'), json_encode($ld));
$r = http('GET', '/posts/writing-posts-in-markdown', null, [], false);
$h = head_of($r['body']);
$og = http('GET', '/og-image.png', null, [], false);
$ogSize = @getimagesizefromstring($og['body']);
check('a post without images: the default og:image (/og-image.png, a 1200x630 PNG drawn with GD)', meta_of($h, 'og:image') === "$base/og-image.png"
    && meta_of($h, 'og:image:width') === '1200' && ($h['ld'][0]['image'] ?? '') === "$base/og-image.png" && $og['status'] === 200
    && header_of($og, 'content-type') === 'image/png' && $ogSize !== false && $ogSize[0] === 1200 && $ogSize[1] === 630
    && http('GET', '/og-image.png', null, ['If-None-Match' => header_of($og, 'etag')], false)['status'] === 304);
check('post page: the author\'s name links to the author page', has($r['body'], '· by <a rel="author" href="/authors/admin">Admin</a>'));

// noindex: drafts, search, admin pages, login, errors; not public pages
$noindex = static fn (string $path, bool $cookies = true): bool => meta_of(head_of(http('GET', $path, null, [], $cookies)['body']), 'robots') === 'noindex, nofollow';
check('noindex on drafts (admin view), search, admin pages, login and 404 pages; not on public pages', $noindex('/posts/ideas-for-the-next-posts') && $noindex('/search?q=php', false)
    && $noindex('/admin') && $noindex('/admin/profile') && $noindex('/admin/posts/new') && $noindex('/login', false) && $noindex('/posts/nope', false)
    && !$noindex('/', false) && !$noindex('/posts/hostile', false) && !$noindex('/tags', false) && !$noindex('/authors/admin', false));
check('no canonical link on search results and admin pages', !isset(head_of(http('GET', '/search?q=php', null, [], false)['body'])['links']['canonical'])
    && !isset(head_of(http('GET', '/admin')['body'])['links']['canonical']));
$h = head_of(http('GET', '/?page=2&lang=en', null, [], false)['body']);
check('home: canonical without ?lang (page 2 keeps ?page=2), JSON-LD Blog', ($h['links']['canonical'][0] ?? '') === "$base/?page=2"
    && ($h['ld'][0]['@type'] ?? '') === 'Blog' && ($h['ld'][0]['url'] ?? '') === "$base/");

// slug changes: the old address answers 301 with the new one, without chains; live posts win over old addresses
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Moving post', 'body' => 'It moves.', 'published' => '1']);
$movingId = (int)(preg_match('~/admin/posts/(\d+)/edit~', header_of($r, 'location'), $m) ? $m[1] : 0);
http('POST', "/admin/posts/$movingId", ['_token' => $token, 'title' => 'Moving post', 'slug' => 'moved-post', 'body' => 'It moves.', 'published' => '1']);
$r = http('GET', '/posts/moving-post', null, [], false);
check('slug changed: /posts/<old> -> 301 to /posts/<new>', $r['status'] === 301 && header_of($r, 'location') === '/posts/moved-post'
    && http('GET', '/posts/moved-post', null, [], false)['status'] === 200, json_encode($r['headers']));
http('POST', "/admin/posts/$movingId", ['_token' => $token, 'title' => 'Moving post', 'slug' => 'moved-again', 'body' => 'It moves.', 'published' => '1']);
$r1 = http('GET', '/posts/moving-post?lang=uz', null, [], false);
$r2 = http('GET', '/posts/moved-post', null, [], false);
check('changed again: every old slug -> 301 straight to the newest (no chain), the query kept', $r1['status'] === 301 && header_of($r1, 'location') === '/posts/moved-again?lang=uz'
    && $r2['status'] === 301 && header_of($r2, 'location') === '/posts/moved-again'
    && (int)$pdoT->query("SELECT COUNT(*) FROM post_slugs WHERE post_id = $movingId")->fetchColumn() === 2);
[$sdoc, $locs] = sitemap_doc(http('GET', '/sitemap.xml', null, [], false)['body']);
check('sitemap: only the current slug', $sdoc instanceof DOMDocument && isset($locs["$base/posts/moved-again"]) && !isset($locs["$base/posts/moving-post"]) && !isset($locs["$base/posts/moved-post"]));
$r = http('PATCH', '/api/posts/moved-again', '{"slug": "moved-by-api"}', $auth);
check('a slug changed through the API redirects too', $r['status'] === 200 && header_of(http('GET', '/posts/moved-again', null, [], false), 'location') === '/posts/moved-by-api'
    && header_of(http('GET', '/posts/moving-post', null, [], false), 'location') === '/posts/moved-by-api');
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Takes the old address', 'slug' => 'moving-post', 'body' => 'Mine now.', 'published' => '1']);
$takerId = (int)(preg_match('~/admin/posts/(\d+)/edit~', header_of($r, 'location'), $m) ? $m[1] : 0);
$r = http('GET', '/posts/moving-post', null, [], false);
check('a new post may take an old address: it is served, no redirect', $r['status'] === 200 && has($r['body'], 'Mine now.')
    && header_of(http('GET', '/posts/moved-post', null, [], false), 'location') === '/posts/moved-by-api');
http('POST', "/admin/posts/$movingId", ['_token' => $token, 'title' => 'Moving post', 'slug' => 'moved-by-api', 'body' => 'It moves.']);
check('the old address of a draft: 404 for visitors, 301 for the admin', http('GET', '/posts/moved-post', null, [], false)['status'] === 404
    && http('GET', '/posts/moved-post')['status'] === 301);
check('unknown slug: still 404', http('GET', '/posts/never-existed', null, [], false)['status'] === 404);

// author profiles: the public page, editing, avatars (square 64 and 256 pixel copies)
$r = http('GET', '/authors/admin', null, [], false);
$h = head_of($r['body']);
$person = $h['ld'][0] ?? null;
$adminPosts = (int)$pdoT->query("SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id WHERE u.slug = 'admin' AND p.published = 1")->fetchColumn();
check('author page: name, bio (Markdown), links, published posts with a pager, canonical, og:type profile', $r['status'] === 200
    && has($r['body'], '<h1>Admin</h1>', 'Writes about <strong>compiling PHP</strong>', 'href="https://github.com/abbosjon-dev/phpn" rel="me nofollow noopener">github.com/abbosjon-dev/phpn</a>',
        "$adminPosts posts", 'Page 1 of ' . (int)ceil($adminPosts / 5), 'href="/authors/admin?page=2"')
    && !str_contains($r['body'], 'Ideas for the next posts') && ($h['links']['canonical'][0] ?? '') === "$base/authors/admin" && meta_of($h, 'og:type') === 'profile'
    && str_starts_with(meta_of($h, 'description'), 'Writes about compiling PHP'), substr($r['body'], 0, 4000));
check('author page: JSON-LD Person with name, url, description, sameAs', is_array($person) && $person['@type'] === 'Person' && $person['name'] === 'Admin'
    && $person['url'] === "$base/authors/admin" && str_starts_with($person['description'] ?? '', 'Writes about compiling PHP')
    && $person['sameAs'] === ['https://github.com/abbosjon-dev/phpn'] && !isset($person['image']), json_encode($person));
check('author page 2; unknown author: 404', substr_count(http('GET', '/authors/admin?page=2', null, [], false)['body'], '<article class="card">') === min(5, $adminPosts - 5)
    && http('GET', '/authors/nobody', null, [], false)['status'] === 404);
$r = http('GET', '/admin/profile');
check('admin: profile form (multipart, avatar field), linked from the posts page', $r['status'] === 200 && has($r['body'], 'action="/admin/profile" enctype="multipart/form-data"',
    'name="avatar"', 'name="bio"', 'name="links"', 'value="admin"') && str_contains(http('GET', '/admin')['body'], 'href="/admin/profile"'));
check('profile: POST without the CSRF token -> 419', http('POST', '/admin/profile', ['name' => 'X'])['status'] === 419);
$profile = static function (array $fields, ?array $avatar = null) use (&$token): array {
    [$b, $ct] = multipart($fields + ['_token' => $token], $avatar !== null ? ['avatar' => $avatar] : []);
    return http('POST', '/admin/profile', $b, ['Content-Type' => $ct]);
};
$hostileBio = "I write **bold** things <script>alert(1)</script> and [a link](javascript:alert(1)) and [ok](https://example.com).";
$fields = ['name' => 'Ada <Lovelace>', 'slug' => 'ada', 'bio' => $hostileBio, 'links' => "https://example.com/me\r\nhttps://github.com/ada"];
$r = $profile(['links' => "javascript:alert(1)"] + $fields);
check('profile: a link that is not http(s) -> 422, the input kept', $r['status'] === 422 && has($r['body'], 'Not a web address', 'javascript:alert(1)</textarea>', 'value="ada"'));
$r = $profile(['links' => implode("\n", array_map(fn ($i) => "https://e$i.example", range(1, 6)))] + $fields);
check('profile: at most 5 links', $r['status'] === 422 && has($r['body'], 'At most 5 links.'));
$r = $profile(['name' => ''] + $fields);
check('profile: the name is required', $r['status'] === 422 && has($r['body'], 'Display name is required.'));
$r = $profile($fields, ['evil.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>']);
check('profile: an SVG avatar is refused (422), nothing saved', $r['status'] === 422 && has($r['body'], 'Only JPEG, PNG, WebP and GIF images can be uploaded.')
    && http('GET', '/authors/ada', null, [], false)['status'] === 404);
$avatarOk = false;
if (function_exists('imagecreatetruecolor')) {
    // 600 x 400, red left of the middle third, green in it, blue right of it: the square copy keeps the green middle
    $im = imagecreatetruecolor(600, 400);
    imagefilledrectangle($im, 0, 0, 199, 399, imagecolorallocate($im, 220, 30, 30));
    imagefilledrectangle($im, 200, 0, 399, 399, imagecolorallocate($im, 30, 180, 60));
    imagefilledrectangle($im, 400, 0, 599, 399, imagecolorallocate($im, 30, 30, 220));
    ob_start();
    imagejpeg($im, null, 85);
    $avatarJpeg = exif_jpeg((string)ob_get_clean(), [0x10F => [2, 'AvatarCam']]);
    $r = $profile($fields, ['me.jpg', 'image/jpeg', $avatarJpeg]);
    $avatar = (string)$pdoT->query("SELECT avatar FROM users WHERE slug = 'ada'")->fetchColumn();
    $ab = substr($avatar, 0, 32);
    $sizes = [];
    foreach ([64, 256] as $s) {
        $v = http('GET', "/uploads/$ab-$s.jpg", null, [], false);
        $img = @imagecreatefromstring($v['body']);
        $px = $img ? imagecolorsforindex($img, imagecolorat($img, intdiv($s, 2), intdiv($s, 2))) : [];
        $edge = $img ? imagecolorsforindex($img, imagecolorat($img, 2, intdiv($s, 2))) : [];
        $sizes[$s] = $v['status'] === 200 && header_of($v, 'content-type') === 'image/jpeg' && $img && imagesx($img) === $s && imagesy($img) === $s
            && ($px['green'] ?? 0) > 140 && ($edge['red'] ?? 0) > 150 && !str_contains($v['body'], 'AvatarCam') && !str_contains($v['body'], 'Exif');
    }
    $avatarOk = $r['status'] === 303 && header_of($r, 'location') === '/admin/profile' && preg_match('~^[a-f0-9]{32}\.jpg$~', $avatar) === 1 && !in_array(false, $sizes, true)
        && is_file("$uploads/$ab-64.jpg") && is_file("$uploads/$ab-256.jpg") && !is_file("$uploads/$avatar") && http('GET', "/uploads/$avatar", null, [], false)['status'] === 404;
    check('avatar: square 64 and 256 pixel JPEG copies cut from the middle, without EXIF; the upload itself not kept', $avatarOk, json_encode([$r['status'], $avatar, $sizes]));
}
$r = http('GET', '/authors/ada', null, [], false);
$h = head_of($r['body']);
$person = $h['ld'][0] ?? null;
check('profile saved: new address /authors/ada, the name escaped, the bio Markdown rendered with HTML as text and no javascript: link', $r['status'] === 200
    && has($r['body'], '<h1>Ada &lt;Lovelace&gt;</h1>', 'I write <strong>bold</strong> things &lt;script&gt;alert(1)&lt;/script&gt;', 'href="https://example.com" rel="nofollow noopener">ok</a>',
        'href="https://example.com/me" rel="me nofollow noopener"', 'href="https://github.com/ada" rel="me nofollow noopener"')
    && !str_contains($r['body'], '<script>alert') && !str_contains($r['body'], 'href="javascript') && http('GET', '/authors/admin', null, [], false)['status'] === 404, substr($r['body'], 0, 5000));
check('author page with an avatar: <img> of the 256 copy with srcset, og:image the avatar, twitter card "summary", JSON-LD image', !$avatarOk || (has($r['body'],
    "<img class=\"avatar\" src=\"/uploads/$ab-256.jpg\" srcset=\"/uploads/$ab-64.jpg 64w, /uploads/$ab-256.jpg 256w\"")
    && meta_of($h, 'og:image') === "$base/uploads/$ab-256.jpg" && meta_of($h, 'og:image:width') === '256' && meta_of($h, 'twitter:card') === 'summary'
    && ($person['image'] ?? '') === "$base/uploads/$ab-256.jpg" && $person['name'] === 'Ada <Lovelace>' && $person['sameAs'] === ['https://example.com/me', 'https://github.com/ada']), json_encode($h['meta']));
$r = http('GET', '/posts/hostile', null, [], false);
check('posts link the renamed author; JSON-LD and article:author follow', has($r['body'], '<a rel="author" href="/authors/ada">Ada &lt;Lovelace&gt;</a>')
    && (head_of($r['body'])['ld'][0]['author']['url'] ?? '') === "$base/authors/ada" && str_contains(http('GET', '/')['body'], 'href="/authors/ada">Ada &lt;Lovelace&gt;</a>'));
[$code, $out] = blog($bin, $env + ['BLOG_PASSWORD' => 'another password'], 'user:create', 'second@example.com', 'Ada');
$secondSlug = (string)$pdoT->query("SELECT slug FROM users WHERE email = 'second@example.com'")->fetchColumn();
$r = $profile(['slug' => $secondSlug] + $fields);
check('author slugs are unique: a new user "Ada" gets ada-2; taking it -> 422', $code === 0 && $secondSlug === 'ada-2' && $r['status'] === 422
    && has($r['body'], 'This URL name is already used by another author.'), $out . $secondSlug);
if ($avatarOk) {
    $png = imagecreatetruecolor(300, 300);
    imagealphablending($png, false);
    imagefilledrectangle($png, 0, 0, 299, 299, imagecolorallocatealpha($png, 0, 0, 0, 127));
    imagesavealpha($png, true);
    ob_start();
    imagepng($png);
    $r = $profile($fields, ['me.png', 'image/png', (string)ob_get_clean()]);
    $avatar2 = (string)$pdoT->query("SELECT avatar FROM users WHERE slug = 'ada'")->fetchColumn();
    $v = http('GET', '/uploads/' . substr($avatar2, 0, 32) . '-64.png', null, [], false);
    $img = @imagecreatefromstring($v['body']);
    clearstatcache();
    check('a new avatar (PNG, transparency kept) replaces the old one: its files are deleted', $r['status'] === 303 && str_ends_with($avatar2, '.png') && $avatar2 !== $avatar
        && $img && imagesx($img) === 64 && imagecolorsforindex($img, imagecolorat($img, 5, 5))['alpha'] === 127
        && !is_file("$uploads/$ab-64.jpg") && !is_file("$uploads/$ab-256.jpg") && http('GET', "/uploads/$ab-64.jpg", null, [], false)['status'] === 404);
    $r = $profile(['remove_avatar' => '1'] + $fields);
    clearstatcache();
    check('remove the avatar: files and row gone, the initial shown instead', $r['status'] === 303 && $pdoT->query("SELECT avatar FROM users WHERE slug = 'ada'")->fetchColumn() === null
        && glob("$uploads/" . substr($avatar2, 0, 32) . '*') === [] && str_contains(http('GET', '/authors/ada', null, [], false)['body'], '<span class="avatar initials" aria-hidden="true">A</span>'));
}
$r = $profile(['name' => 'Admin', 'slug' => '', 'bio' => '', 'links' => '']);
check('profile: an empty URL name is made from the name again', $r['status'] === 303 && http('GET', '/authors/admin', null, [], false)['status'] === 200);

// a large sitemap: more than 50,000 addresses -> a sitemap index of parts of 50,000 (the protocol's limit)
$pdoT->beginTransaction();
$ins = $pdoT->prepare("INSERT INTO posts (title, slug, body, published, published_at, created_at, updated_at) VALUES (?, ?, 'Bulk.', 1, ?, ?, ?)");
for ($i = 1; $i <= 50100; $i++) {
    $at = gmdate('Y-m-d H:i:s', 1700000000 + $i * 60);
    $ins->execute(["Bulk $i", "bulk-$i", $at, $at, $at]);
}
$pdoT->commit();
$r = http('GET', '/sitemap.xml', null, [], false);
[$idx, $parts] = sitemap_doc($r['body']);
$total = 0;
$partsOk = [];
foreach (array_keys($parts) as $n => $loc) {
    [$pd, $pl] = sitemap_doc(http('GET', str_replace($base, '', $loc), null, [], false)['body']);
    $partsOk[] = $pd instanceof DOMDocument && $pd->documentElement->localName === 'urlset' && count($pl) === ($n === 0 ? 50000 : count($pl)) && max($pl) === $parts[$loc];
    $total += count($pl);
}
$expected = 4 + $translatedCount + (int)$pdoT->query('SELECT COUNT(DISTINCT pt.tag_id) FROM post_tag pt JOIN posts p ON p.id = pt.post_id AND p.published = 1')->fetchColumn()
    + (int)$pdoT->query('SELECT COUNT(DISTINCT user_id) FROM posts WHERE published = 1 AND user_id IS NOT NULL')->fetchColumn()
    + (int)$pdoT->query('SELECT COUNT(*) FROM posts WHERE published = 1')->fetchColumn();
check('more than 50,000 addresses: /sitemap.xml is a valid <sitemapindex> of /sitemap-1.xml and -2.xml (valid, 50,000 + the rest, <lastmod> the newest of each)',
    $r['status'] === 200 && $idx instanceof DOMDocument && $idx->documentElement->localName === 'sitemapindex' && array_keys($parts) === ["$base/sitemap-1.xml", "$base/sitemap-2.xml"]
    && !in_array(false, $partsOk, true) && $total === $expected && $total > 50100, is_string($idx) ? $idx : json_encode([$parts, $partsOk, $total, $expected]));
check('sitemap parts out of range -> 404', http('GET', '/sitemap-3.xml', null, [], false)['status'] === 404 && http('GET', '/sitemap-0.xml', null, [], false)['status'] === 404
    && http('GET', '/sitemap-01.xml', null, [], false)['status'] === 404 && http('GET', '/sitemap-x.xml', null, [], false)['status'] === 404);
$pdoT->exec("DELETE FROM posts WHERE slug LIKE 'bulk-%'");
[$sdoc] = sitemap_doc(http('GET', '/sitemap.xml', null, [], false)['body']);
check('back under 50,000: a <urlset> again', $sdoc instanceof DOMDocument && $sdoc->documentElement->localName === 'urlset' && http('GET', '/sitemap-1.xml', null, [], false)['status'] === 404);

foreach ($tagPosts as $slug) {
    http('DELETE', "/api/posts/$slug", null, $auth);
}
foreach ([$hostileId, $movingId, $takerId] as $pid) {
    http('POST', "/admin/posts/$pid/delete", ['_token' => $token]);
}
check('test posts deleted: their tags and old slugs with them', (int)$pdoT->query("SELECT COUNT(*) FROM tags WHERE slug IN ('c', 'c-2', 'c-3', 'paging-test', 'x')")->fetchColumn() === 0
    && (int)$pdoT->query('SELECT COUNT(*) FROM post_slugs')->fetchColumn() === 0 && http('GET', '/tags/paging-test', null, [], false)['status'] === 404);

// ---- drafts, scheduled posts, cover images, views, statistics
$postId = static fn (array $r): int => (int)(preg_match('~/admin/posts/(\d+)/edit~', header_of($r, 'location'), $m) ? $m[1] : 0);
$visible = static function (string $slug, string $title, string $tag, string $word) use ($base): array {
    $feed = http('GET', '/feed.xml', null, [], false)['body'];
    [, $locs] = sitemap_doc(http('GET', '/sitemap.xml', null, [], false)['body']);
    return [
        'page' => http('GET', "/posts/$slug", null, ['User-Agent' => 'Googlebot/2.1'], false)['status'] === 200,
        'home' => str_contains(http('GET', '/', null, [], false)['body'], $title),
        'rss' => str_contains($feed, "/posts/$slug<"),
        'atom' => str_contains(http('GET', '/atom.xml', null, [], false)['body'], "/posts/$slug\""),
        'sitemap' => isset($locs["$base/posts/$slug"]),
        'search' => str_contains(http('GET', '/search?q=' . rawurlencode($word), null, [], false)['body'], "/posts/$slug\""),
        'tag' => str_contains(http('GET', "/tags/$tag", null, [], false)['body'], "/posts/$slug\""),
        'tag cloud' => str_contains(http('GET', '/tags', null, [], false)['body'], "/tags/$tag\""),
        'author' => str_contains(http('GET', '/authors/admin', null, [], false)['body'], "/posts/$slug\""),
        'api' => str_contains(http('GET', '/api/posts?per_page=50', null, [], false)['body'], "\"slug\":\"$slug\""),
        'api show' => http('GET', "/api/posts/$slug", null, [], false)['status'] === 200,
    ];
};
$none = static fn (array $v): bool => !in_array(true, $v, true);
$all = static fn (array $v): bool => !in_array(false, $v, true);

$r = http('GET', '/admin/posts/new');
check('editor: multipart form, cover image field, status (draft / scheduled / published) and the time (UTC)', has($r['body'], 'enctype="multipart/form-data"',
    'name="cover"', 'accept="image/jpeg,image/png,image/webp,image/gif"', 'name="status" value="draft" checked', 'name="status" value="scheduled"',
    'name="status" value="published"', 'type="datetime-local" name="publish_at"', 'Publish at (UTC)'));

// a draft with a cover image (1600 x 900 PNG: copies 400 and 1200 wide)
$coverPng = png(1600, 900);
[$b, $ct] = multipart(['_token' => $token, 'title' => 'Secret plans', 'slug' => '', 'tags' => 'plansxyz', 'body' => 'Quasarwombat is coming.', 'status' => 'draft',
    'publish_at' => ''], ['cover' => ['cover photo.png', 'image/png', $coverPng]]);
$r = http('POST', '/admin/posts', $b, ['Content-Type' => $ct]);
$secretId = $postId($r);
$cover = (string)$pdoT->query("SELECT cover FROM posts WHERE id = $secretId")->fetchColumn();
$cb = substr($cover, 0, 32);
check('create a draft with a cover image (multipart) -> 303; the cover stored with its copies', $r['status'] === 303 && preg_match('/^[a-f0-9]{32}\.png$/', $cover) === 1
    && is_file("$uploads/$cover") && is_file("$uploads/$cb-400.png") && is_file("$uploads/$cb-1200.png")
    && (int)$pdoT->query("SELECT post_id FROM uploads WHERE name = '$cover'")->fetchColumn() === $secretId
    && $pdoT->query("SELECT status FROM posts WHERE id = $secretId")->fetchColumn() === 'draft', json_encode($r));
$r = http('GET', "/admin/posts/$secretId/edit");
check('editor: saved as a draft, the cover thumbnail, remove / replace, a preview link', has($r['body'], 'Saved “Secret plans”.', '<span class="badge draft">Draft</span>',
    "src=\"/uploads/$cb-400.png\"", 'name="remove_cover"', 'Replace with', "href=\"/admin/posts/$secretId/preview\"", 'name="status" value="draft" checked')
    && !str_contains($r['body'], 'href="/posts/secret-plans"'));
check('a draft is in none of: post page, home, RSS, Atom, sitemap, search, tag page, tag index, author page, API', $none($v = $visible('secret-plans', 'Secret plans', 'plansxyz', 'quasarwombat')), json_encode($v));
$r = http('GET', "/admin/posts/$secretId/preview", null, [], false);
check('preview link without login -> the login page', $r['status'] === 303 && str_starts_with(header_of($r, 'location'), '/login'));
$r = http('GET', "/admin/posts/$secretId/preview");
check('preview: the post with a draft banner, the cover (srcset, size), noindex, no comment form', $r['status'] === 200
    && has($r['body'], 'class="preview-banner"', 'This post is a draft: only signed-in editors can see it.', '<h1>Secret plans <span class="badge draft">Draft</span></h1>',
        "<figure class=\"cover\">", "src=\"/uploads/$cb-1200.png\" srcset=\"/uploads/$cb-400.png 400w, /uploads/$cb-1200.png 1200w\"", 'width="1600" height="900"',
        '<meta name="robots" content="noindex, nofollow">', '<p>Quasarwombat is coming.</p>')
    && !str_contains($r['body'], 'id="comment-form"') && header_of($r, 'cache-control') === 'private, no-store');
check('preview of an unknown post -> 404', http('GET', '/admin/posts/999999/preview')['status'] === 404 && http('GET', '/admin/posts/x/preview')['status'] === 404);
check('commenting on a draft -> 404', http('POST', '/posts/secret-plans/comments', ['_token' => $token, 'author' => 'Eve', 'body' => 'Found it'])['status'] === 404);

// scheduling: validation, then a time a few seconds ahead
$sched = ['_token' => $token, 'title' => 'Secret plans', 'slug' => 'secret-plans', 'tags' => 'plansxyz', 'body' => 'Quasarwombat is coming.', 'status' => 'scheduled'];
$r = http('POST', "/admin/posts/$secretId", $sched + ['publish_at' => '']);
check('scheduled without a time -> 422', $r['status'] === 422 && has($r['body'], 'Choose when the post goes live.', 'aria-invalid="true" aria-describedby="err-publish_at"'));
$r = http('POST', "/admin/posts/$secretId", $sched + ['publish_at' => '2020-01-01T10:00']);
check('scheduled in the past -> 422', $r['status'] === 422 && has($r['body'], 'The publication time must be in the future.'));
$r = http('POST', "/admin/posts/$secretId", $sched + ['publish_at' => '2030-02-30T10:00']);
check('scheduled with an impossible date -> 422', $r['status'] === 422 && has($r['body'], 'The publication time is not a valid date and time.'));
$r = http('POST', "/admin/posts/$secretId", ['status' => 'live'] + $sched + ['publish_at' => '']);
check('unknown status -> 422', $r['status'] === 422 && has($r['body'], 'Choose draft, scheduled or published.'));
$goLive = time() + 4;
$r = http('POST', "/admin/posts/$secretId", $sched + ['publish_at' => gmdate('Y-m-d\TH:i:s', $goLive)]);
$r2 = http('GET', "/admin/posts/$secretId/edit");
check('schedule it -> 303; flash with the time; the badge; still a preview link', $r['status'] === 303
    && has($r2['body'], '“Secret plans” is scheduled for ' . gmdate('Y-m-d H:i', $goLive) . ' UTC.', 'class="badge scheduled"', 'name="status" value="scheduled" checked',
        'value="' . gmdate('Y-m-d\TH:i', $goLive) . '"', "href=\"/admin/posts/$secretId/preview\"")
    && $pdoT->query("SELECT publish_at FROM posts WHERE id = $secretId")->fetchColumn() === gmdate('Y-m-d H:i:s', $goLive), $r2['body']);
check('scheduled: still hidden everywhere', $none($v = $visible('secret-plans', 'Secret plans', 'plansxyz', 'quasarwombat')), json_encode($v));
check('scheduled: the preview says when', has(http('GET', "/admin/posts/$secretId/preview")['body'], 'This post is scheduled for ' . gmdate('Y-m-d H:i', $goLive) . ' UTC'));
$r = http('GET', '/admin');
check('admin list: the scheduled badge with the time, preview link, a views column', has($r['body'], '<span class="badge scheduled"', gmdate('H:i', $goLive) . ' UTC',
    "href=\"/admin/posts/$secretId/preview\"", '>Views</th>'));
// the API can schedule too
$r = http('POST', '/api/posts', json_encode(['title' => 'API scheduled', 'body' => 'Later.', 'status' => 'scheduled', 'publish_at' => gmdate('Y-m-d\TH:i:s\Z', $goLive)]), $auth);
$j = json_decode($r['body'], true)['data'] ?? [];
check('API: create a scheduled post (status, publish_at)', $r['status'] === 201 && $j['status'] === 'scheduled' && $j['published'] === false
    && $j['publish_at'] === gmdate('Y-m-d\TH:i:s\Z', $goLive) && http('GET', '/api/posts/api-scheduled', null, [], false)['status'] === 404, $r['body']);
$r = http('POST', '/api/posts', json_encode(['title' => 'API bad', 'body' => 'x', 'status' => 'scheduled', 'publish_at' => ['x']]), $auth);
check('API: scheduled with a bad time -> 422', $r['status'] === 422 && isset(json_decode($r['body'], true)['errors']['publish_at']), $r['body']);
while (time() <= $goLive) {
    usleep(200000);
}
// no cron: the next request publishes what is due
check('the time has come: published on the next request, everywhere', $all($v = $visible('secret-plans', 'Secret plans', 'plansxyz', 'quasarwombat')), json_encode($v));
$row = $pdoT->query("SELECT status, published, published_at, publish_at FROM posts WHERE id = $secretId")->fetch(PDO::FETCH_ASSOC);
check('... with the scheduled time as its publication date', $row === ['status' => 'published', 'published' => 1, 'published_at' => gmdate('Y-m-d H:i:s', $goLive), 'publish_at' => null], json_encode($row));
$j = json_decode(http('GET', '/api/posts/api-scheduled', null, [], false)['body'], true)['data'] ?? [];
check('... the API\'s scheduled post too', ($j['status'] ?? '') === 'published' && $j['published_at'] === gmdate('Y-m-d\TH:i:s\Z', $goLive));
http('DELETE', '/api/posts/api-scheduled', null, $auth);

// the published post: cover image on the page, in the lists and in link previews
$r = http('GET', '/posts/secret-plans', null, [], false);
$head = head_of($r['body']);
check('post page: the cover with srcset, no banner; og:image is the cover\'s large copy', $r['status'] === 200 && has($r['body'], '<figure class="cover">',
    "src=\"/uploads/$cb-1200.png\" srcset=\"/uploads/$cb-400.png 400w, /uploads/$cb-1200.png 1200w\"", 'id="comment-form"')
    && !str_contains($r['body'], 'preview-banner') && meta_of($head, 'og:image') === "$base/uploads/$cb-1200.png" && meta_of($head, 'og:image:width') === '1200'
    && meta_of($head, 'og:image:height') === '675' && str_contains($r['body'], "\"image\": \"$base/uploads/$cb-1200.png\""), json_encode($head));
$r = http('GET', '/', null, [], false);
check('home: the card shows the cover\'s small copy', has($r['body'], '<article class="card with-cover">', "<img src=\"/uploads/$cb-400.png\" alt=\"\" width=\"400\" height=\"225\" loading=\"lazy\">"));
$j = json_decode(http('GET', '/api/posts/secret-plans', null, [], false)['body'], true)['data'] ?? [];
check('API: the cover URL', ($j['cover'] ?? '') === "$base/uploads/$cb-1200.png", json_encode($j));
$r = http('GET', "/uploads/$cb-400.png", null, [], false);
check('cover copies served as images, cached for a year', $r['status'] === 200 && header_of($r, 'content-type') === 'image/png'
    && str_contains(header_of($r, 'cache-control'), 'max-age=31536000') && header_of($r, 'x-content-type-options') === 'nosniff');

// cover validation, replacing and removing
$cover2 = static function (string $name, string $type, string $data, array $extra = []) use ($token, $secretId): array {
    [$b, $ct] = multipart($extra + ['_token' => $token, 'title' => 'Secret plans', 'slug' => 'secret-plans', 'tags' => 'plansxyz',
        'body' => 'Quasarwombat is coming.', 'status' => 'published'], $name === '' ? [] : ['cover' => [$name, $type, $data]]);
    return http('POST', "/admin/posts/$secretId", $b, ['Content-Type' => $ct]);
};
$r = $cover2('x.png', 'image/png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
check('cover: an SVG named .png -> 422 in the form, nothing changed', $r['status'] === 422 && has($r['body'], 'Only JPEG, PNG, WebP and GIF images can be uploaded.')
    && $pdoT->query("SELECT cover FROM posts WHERE id = $secretId")->fetchColumn() === $cover);
$r = $cover2('big.png', 'image/png', "\x89PNG\r\n\x1a\n" . str_repeat('x', 1048576 + 10));
check('cover: larger than UPLOAD_MAX_MB -> 413', $r['status'] === 413 && has($r['body'], 'larger than 1 MB'));
[$b, $ct] = multipart(['title' => 'Secret plans', 'body' => 'x', 'status' => 'published'], ['cover' => ['c.png', 'image/png', png(10, 10)]]);
check('cover: no CSRF token -> 419', http('POST', "/admin/posts/$secretId", $b, ['Content-Type' => $ct])['status'] === 419);
$r = $cover2('second.png', 'image/png', png(300, 200));
$second = (string)$pdoT->query("SELECT cover FROM posts WHERE id = $secretId")->fetchColumn();
clearstatcache();
check('replace the cover: the new one (small: no copies), the old files and row gone', $r['status'] === 303 && $second !== $cover && is_file("$uploads/$second")
    && glob("$uploads/$cb*") === [] && (int)$pdoT->query("SELECT COUNT(*) FROM uploads WHERE name = '$cover'")->fetchColumn() === 0
    && has(http('GET', '/posts/secret-plans', null, [], false)['body'], "src=\"/uploads/$second\" srcset=\"/uploads/$second 300w\"", 'width="300" height="200"'));
$r = $cover2('', '', '', ['remove_cover' => '1']);
clearstatcache();
check('remove the cover: file and row gone, no cover on the page', $r['status'] === 303 && $pdoT->query("SELECT cover FROM posts WHERE id = $secretId")->fetchColumn() === null
    && !is_file("$uploads/$second") && !str_contains(http('GET', '/posts/secret-plans', null, [], false)['body'], '<figure class="cover">'));
$r = $cover2('third.png', 'image/png', png(800, 450), ['title' => '']);
clearstatcache();
check('a cover sent with an invalid post: 422, the picture not kept', $r['status'] === 422 && has($r['body'], 'Title is required.', 'choose the cover image again')
    && $pdoT->query("SELECT cover FROM posts WHERE id = $secretId")->fetchColumn() === null
    && (int)$pdoT->query("SELECT COUNT(*) FROM uploads WHERE post_id = $secretId")->fetchColumn() === 0);
$cover2('fourth.png', 'image/png', png(800, 450));
$fourth = (string)$pdoT->query("SELECT cover FROM posts WHERE id = $secretId")->fetchColumn();

// views: people count, once per post and half hour; bots, previews and editors do not
$views = static fn (): int => (int)$pdoT->query("SELECT views FROM posts WHERE id = $secretId")->fetchColumn();
$read = static fn (string $ua, array $h = []): int => http('GET', '/posts/secret-plans', null, ['User-Agent' => $ua] + $h, false)['status'];
$v0 = $views();
$read('Mozilla/5.0 (X11; Linux x86_64) Reader/1');
$read('Mozilla/5.0 (X11; Linux x86_64) Reader/2');
$read('Mozilla/5.0 (iPhone) Reader/3');
check('views: three readers -> 3', $views() === $v0 + 3, (string)($views() - $v0));
for ($i = 0; $i < 6; $i++) {
    $read('Mozilla/5.0 (X11; Linux x86_64) Reader/1');
}
check('views: the same reader again: not counted (at most once per server process; 2 workers)', $views() - $v0 <= 3 + 1, (string)($views() - $v0));
$v1 = $views();
foreach (['Googlebot/2.1 (+http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; bingbot/2.0)', 'curl/8.5.0', 'facebookexternalhit/1.1',
    'Mozilla/5.0 (compatible; Discordbot/2.0)', 'python-requests/2.31', ''] as $ua) {
    $read($ua);
}
$read('Mozilla/5.0 Prefetcher/9', ['Sec-Purpose' => 'prefetch']);
http('GET', '/posts/secret-plans', null, ['User-Agent' => 'Mozilla/5.0 (X11) Editor/1']); // signed in: the author
http('HEAD', '/posts/secret-plans', null, ['User-Agent' => 'Mozilla/5.0 Head/1'], false);
http('GET', "/admin/posts/$secretId/preview", null, ['User-Agent' => 'Mozilla/5.0 Preview/1']);
check('views: bots, link previews, scripts, prefetches, HEAD, signed-in editors and previews are not counted', $views() === $v1, (string)($views() - $v1));
$r = http('GET', '/admin');
check('admin list: the views column', preg_match('~/admin/posts/' . $secretId . '/edit">Secret plans</a>.*?<td class="num">' . $views() . '</td>~s', $r['body']) === 1);

// statistics
$r = http('GET', '/admin/stats', null, [], false);
check('/admin/stats without login -> login', $r['status'] === 303 && str_starts_with(header_of($r, 'location'), '/login'));
$draftOnly = $postId(http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Stats draft', 'body' => 'x', 'status' => 'draft']));
$future = time() + 86400 * 3;
$laterId = $postId(http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Stats later', 'body' => 'x', 'status' => 'scheduled', 'publish_at' => gmdate('Y-m-d\TH:i', $future)]));
$counts = [];
foreach ($pdoT->query('SELECT status, COUNT(*) AS n FROM posts GROUP BY status') as $row) {
    $counts[$row['status']] = (int)$row['n'];
}
$pending = (int)$pdoT->query("SELECT COUNT(*) FROM comments WHERE status = 'pending'")->fetchColumn();
$today = (int)$pdoT->query("SELECT COUNT(*) FROM comments WHERE status <> 'spam' AND created_at >= '" . gmdate('Y-m-d') . " 00:00:00'")->fetchColumn();
$month = (int)$pdoT->query("SELECT COUNT(*) FROM comments WHERE status <> 'spam' AND created_at >= '" . gmdate('Y-m-d', time() - 29 * 86400) . " 00:00:00'")->fetchColumn();
$r = http('GET', '/admin/stats');
$tiles = preg_match_all('~<span class="tile-value">(\d+)</span><span class="tile-label">([^<]+)</span>~', $r['body'], $tm) ? array_combine($tm[2], array_map('intval', $tm[1])) : [];
check('statistics: posts per status, comments waiting and approved', $r['status'] === 200 && $tiles === ['Published posts' => $counts['published'] ?? 0,
    'Scheduled' => $counts['scheduled'] ?? 0, 'Drafts' => $counts['draft'] ?? 0, 'Comments waiting' => $pending,
    'Comments approved' => (int)$pdoT->query("SELECT COUNT(*) FROM comments WHERE status = 'approved'")->fetchColumn()]
    && ($counts['scheduled'] ?? 0) === 1 && ($counts['draft'] ?? 0) >= 2, json_encode([$tiles, $counts]));
check('statistics: the most read posts (with views), the scheduled post with its time', preg_match('~<ol class="top-posts">\s*<li>\s*<a href="/posts/secret-plans">Secret plans</a>\s*<span class="views">'
    . $views() . ' views</span>~', $r['body']) === 1 && has($r['body'], "href=\"/admin/posts/$laterId/edit\">Stats later</a>", gmdate('H:i', $future) . ' UTC'), $r['body']);
$svg = preg_match('~<svg class="chart".*?</svg>~s', $r['body'], $sm) ? $sm[0] : '';
$chart = xml_doc('<?xml version="1.0"?>' . $svg);
$bars = $chart instanceof DOMDocument ? $chart->getElementsByTagName('rect') : null;
$last = $bars?->item($bars->length - 1)?->textContent ?? '';
check('statistics: comments a day as an SVG chart (well-formed XML, 30 bars, today\'s count in the last bar\'s title), no script but the admin\'s',
    $chart instanceof DOMDocument && $bars->length === 30 && str_contains($svg, 'role="img"') && str_contains($svg, "aria-label=\"Comments a day in the last 30 days, $month in all\"")
    && $last === (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('M j, Y') . ': ' . $today . ($today === 1 ? ' comment' : ' comments')
    && substr_count($r['body'], '<script') === 1 && str_contains($r['body'], '<script src="/assets/admin.js?v=') && $today > 0, is_string($chart) ? $chart : "$last / $today / $month / " . ($bars?->length ?? -1));
check('statistics: the numbers as a table too', has($r['body'], '<details class="chart-data">', '<td class="num">' . $today . '</td>'));
check('statistics in Uzbek', has(http('GET', '/admin/stats?lang=uz')['body'], 'Statistika', 'Kunlik izohlar', 'Eng ko‘p o‘qilgan maqolalar') && http('GET', '/?lang=en')['status'] === 200);
check('admin: a link to the statistics', str_contains(http('GET', '/admin')['body'], 'href="/admin/stats"'));

// deleting the post deletes its cover
http('POST', "/admin/posts/$secretId/delete", ['_token' => $token]);
http('POST', "/admin/posts/$draftOnly/delete", ['_token' => $token]);
http('POST', "/admin/posts/$laterId/delete", ['_token' => $token]);
clearstatcache();
check('deleting the post deletes its cover image (file, copies, row)', $fourth !== '' && glob("$uploads/" . substr($fourth, 0, 32) . '*') === []
    && (int)$pdoT->query("SELECT COUNT(*) FROM uploads WHERE name = '$fourth'")->fetchColumn() === 0);
$logout();
$jar = [];

// ---- per-tag and per-author feeds, the post gallery, export / import, bulk actions
/**
 * A multipart/form-data body with several files under one field name: $files is a list of [field, file name, type, bytes].
 * @return array{0: string, 1: string}
 */
function multipart_list(array $fields, array $files): array
{
    $b = 'test' . bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $k => $v) {
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
    }
    foreach ($files as [$k, $name, $type, $data]) {
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"; filename=\"$name\"\r\nContent-Type: $type\r\n\r\n$data\r\n";
    }
    return [$body . "--$b--\r\n", "multipart/form-data; boundary=$b"];
}

/** a ZIP archive of stored entries with any names (unsafe ones too), written here so the blog's reader is tested against another writer */
function zip_stored(array $files): string
{
    $out = $central = '';
    foreach ($files as $name => $data) {
        $head = pack('vvvvvVVVvv', 20, 0, 0, 0, 0x21, crc32($data), strlen($data), strlen($data), strlen((string)$name), 0);
        $central .= "PK\x01\x02" . pack('v', 20) . $head . pack('vvvVV', 0, 0, 0, 0, strlen($out)) . $name;
        $out .= "PK\x03\x04" . $head . $name . $data;
    }
    return $out . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
}

/** a ZIP archive written by libzip (ext/zip), entries deflated: name => bytes */
function zip_deflated(array $files): string
{
    $f = tempnam($GLOBALS['tmp'], 'zip');
    @unlink($f);
    $z = new ZipArchive();
    $z->open($f, ZipArchive::CREATE);
    foreach ($files as $name => $data) {
        $z->addFromString((string)$name, $data);
        $z->setCompressionName((string)$name, ZipArchive::CM_DEFLATE);
    }
    $z->close();
    $data = (string)file_get_contents($f);
    unlink($f);
    return $data;
}

/** the entries of a ZIP archive read by ext/zip: name => bytes (null: not a ZIP archive) */
function unzip(string $zip): ?array
{
    $f = tempnam($GLOBALS['tmp'], 'zip');
    file_put_contents($f, $zip);
    $z = new ZipArchive();
    if ($z->open($f) !== true) {
        unlink($f);
        return null;
    }
    $out = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $out[(string)$z->getNameIndex($i)] = (string)$z->getFromIndex($i);
    }
    $z->close();
    unlink($f);
    return $out;
}

$login();
$token = csrf(http('GET', '/admin')['body']);
$newPost = static function (string $title, string $tags, string $status, string $body = 'Text.', string $publishAt = '') use (&$token, $postId): int {
    return $postId(http('POST', '/admin/posts', ['_token' => $token, 'title' => $title, 'slug' => '', 'tags' => $tags, 'body' => $body,
        'status' => $status, 'publish_at' => $publishAt]));
};
$postsBefore = (int)$pdoT->query('SELECT COUNT(*) FROM posts')->fetchColumn();
$pubId = $newPost('Feed public post', 'feedtagxyz', 'published', 'Visible to all.');
$draftF = $newPost('Feed hidden draft', 'feedtagxyz', 'draft', 'Not yet.');
$schedF = $newPost('Feed later post', 'feedtagxyz', 'scheduled', 'Later.', '2031-06-01T09:00');
$onlyDraft = $newPost('Only a draft', 'onlydraftxyz', 'draft');
$feedIds = [$pubId, $draftF, $schedF, $onlyDraft];
check('feeds: four test posts (published, draft, scheduled, draft)', !in_array(0, $feedIds, true), json_encode($feedIds));

$r = http('GET', '/tag/feedtagxyz/feed.xml', null, [], false);
$d = xml_doc($r['body']);
$fx = @simplexml_load_string($r['body']);
check('tag feed /tag/{slug}/feed.xml: well-formed RSS 2.0 with the published post only (no draft, no scheduled post)', $r['status'] === 200
    && str_starts_with(header_of($r, 'content-type'), 'application/rss+xml') && $d instanceof DOMDocument && $fx !== false && count($fx->channel->item) === 1
    && (string)$fx->channel->item[0]->link === "$base/posts/feed-public-post" && !str_contains($r['body'], 'Feed hidden draft')
    && !str_contains($r['body'], 'feed-later-post') && (string)$fx->channel->title === 'Test blog · #feedtagxyz', is_string($d) ? $d : $r['body']);
check('tag feed: Last-Modified, If-Modified-Since -> 304', http('GET', '/tag/feedtagxyz/feed.xml', null, ['If-Modified-Since' => header_of($r, 'last-modified')], false)['status'] === 304);
$h = head_of(http('GET', '/tags/feedtagxyz', null, [], false)['body']);
check('tag page: the tag feed in the head (link rel=alternate)', in_array("$base/tag/feedtagxyz/feed.xml", $h['links']['alternate'] ?? [], true), json_encode($h['links']['alternate'] ?? []));
check('tag feed of a tag with drafts only, or of no tag: 404', http('GET', '/tag/onlydraftxyz/feed.xml', null, [], false)['status'] === 404
    && http('GET', '/tags/onlydraftxyz/feed.xml', null, [], false)['status'] === 404 && http('GET', '/tag/no-such-tag/feed.xml', null, [], false)['status'] === 404);
$r = http('GET', '/authors/admin/feed.xml', null, [], false);
$d = xml_doc($r['body']);
$fx = @simplexml_load_string($r['body']);
$fx?->registerXPathNamespace('atom', 'http://www.w3.org/2005/Atom');
$authorPosts = (int)$pdoT->query("SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id WHERE u.slug = 'admin' AND p.published = 1")->fetchColumn();
check('author feed /authors/{slug}/feed.xml: the author\'s published posts only, self link, the author in the title', $r['status'] === 200 && $d instanceof DOMDocument
    && $fx !== false && count($fx->channel->item) === min(20, $authorPosts) && str_contains($r['body'], "$base/posts/feed-public-post<")
    && !str_contains($r['body'], 'Feed hidden draft') && !str_contains($r['body'], 'feed-later-post')
    && (string)($fx->xpath('//atom:link[@rel="self"]/@href')[0] ?? '') === "$base/authors/admin/feed.xml" && (string)$fx->channel->link === "$base/authors/admin",
    is_string($d) ? $d : substr($r['body'], 0, 400));
$ar = http('GET', '/authors/admin', null, [], false);
check('author page: its feed in the head and as a link', in_array("$base/authors/admin/feed.xml", head_of($ar['body'])['links']['alternate'] ?? [], true)
    && str_contains($ar['body'], 'href="/authors/admin/feed.xml">RSS feed of this author</a>'));
check('author feed of an unknown author: 404', http('GET', '/authors/nobody-here/feed.xml', null, [], false)['status'] === 404);

// ---- gallery
$r = http('GET', '/admin/posts/new');
check('editor of a new post: the gallery asks to save first', has($r['body'], 'id="gallery"', 'Save the post first') && !str_contains($r['body'], 'name="images[]"'));
$r = http('GET', "/admin/posts/$pubId/edit");
check('editor: gallery upload form (several files, multipart)', has($r['body'], "action=\"/admin/posts/$pubId/gallery\"", 'enctype="multipart/form-data"',
    'name="images[]" multiple accept="image/jpeg,image/png,image/webp,image/gif"', 'No pictures in the gallery yet.'));
$g1 = png(1600, 900);
$g2 = png(640, 480);
$g3 = png(300, 200);
[$b, $ct] = multipart_list(['_token' => $token], [['images[]', 'Sunset beach.png', 'image/png', $g1], ['images[]', 'Harbour.png', 'image/png', $g2],
    ['images[]', 'evil.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    ['images[]', 'huge.png', 'image/png', "\x89PNG\r\n\x1a\n" . random_bytes(1100000)], ['images[]', 'Old town.png', 'image/png', $g3]]);
$r = http('POST', "/admin/posts/$pubId/gallery", $b, ['Content-Type' => $ct]);
$rows = $pdoT->query("SELECT id, name, alt, gallery_position, variants FROM uploads WHERE post_id = $pubId AND gallery_position IS NOT NULL ORDER BY gallery_position")->fetchAll(PDO::FETCH_ASSOC);
$flash = http('GET', "/admin/posts/$pubId/edit")['body'];
check('gallery upload: several images at once -> 303; the SVG and the oversized file refused, the others stored in order with their names as alt text',
    $r['status'] === 303 && header_of($r, 'location') === "/admin/posts/$pubId/edit#gallery" && count($rows) === 3
    && array_column($rows, 'alt') === ['Sunset beach', 'Harbour', 'Old town'] && array_map('intval', array_column($rows, 'gallery_position')) === [1, 2, 3]
    && has($flash, '3 pictures added to the gallery.', 'evil.svg: Only JPEG, PNG, WebP and GIF', 'huge.png: The image is larger than 1 MB'), json_encode([$r['status'], $rows]) . $flash);
$gb = array_map(static fn (array $row): string => substr($row['name'], 0, 32), $rows);
clearstatcache();
check('gallery images: random names, resized copies (400 and 1200 wide for the 1600 px image), no copy wider than the image',
    is_file("$uploads/{$rows[0]['name']}") && is_file("$uploads/{$gb[0]}-400.png") && is_file("$uploads/{$gb[0]}-1200.png") && $rows[0]['variants'] === '400,1200'
    && $rows[1]['variants'] === '400' && $rows[2]['variants'] === '' && file_get_contents("$uploads/{$rows[2]['name']}") === $g3);
check('gallery images are not listed with the images of the text', !str_contains(substr($flash, (int)strpos($flash, 'id="image-list"'), (int)strpos($flash, 'id="gallery"') - (int)strpos($flash, 'id="image-list"')), $gb[0])
    && has($flash, 'id="gallery-list"', "name=\"alt[{$rows[0]['id']}]\" value=\"Sunset beach\"", "name=\"position[{$rows[2]['id']}]\" value=\"3\"", "name=\"remove[]\" value=\"{$rows[1]['id']}\""));
$r = http('GET', '/posts/feed-public-post', null, [], false);
preg_match_all('~<a href="(/uploads/[^"]+)" data-lightbox data-index="(\d)"~', $r['body'], $lm);
check('post page: the gallery in order, the large copy linked for the lightbox, srcset and sizes on the thumbnails, alt texts', $r['status'] === 200
    && has($r['body'], '<section class="gallery" id="gallery"', 'Gallery <small>3</small>', "src=\"/uploads/{$gb[0]}-400.png\" srcset=\"/uploads/{$gb[0]}-400.png 400w, /uploads/{$gb[0]}-1200.png 1200w\"",
        'sizes="(max-width: 560px) 50vw, 240px"', 'width="1600" height="900" alt="Sunset beach" loading="lazy"', 'alt="Old town"', 'aria-label="Open picture 1 of 3"')
    && $lm[1] === ["/uploads/{$gb[0]}-1200.png", "/uploads/{$rows[1]['name']}", "/uploads/{$rows[2]['name']}"] && $lm[2] === ['0', '1', '2'], $r['body']);
check('post page: the lightbox script (no library), only where there is a gallery', preg_match('~<script src="/assets/gallery\.js\?v=[0-9a-f]{10}" defer></script>~', $r['body']) === 1
    && substr_count($r['body'], '<script src=') === 1 && !str_contains(http('GET', '/posts/hello-world', null, [], false)['body'], 'gallery.js'));
$js = http('GET', '/assets/gallery.js', null, [], false);
check('gallery.js: served from the binary; a <dialog> with previous / next / close and the arrow keys', $js['status'] === 200 && str_starts_with(header_of($js, 'content-type'), 'text/javascript')
    && has($js['body'], "createElement('dialog')", 'showModal()', 'ArrowLeft', 'ArrowRight') && !str_contains($js['body'], 'import '));
// reorder (the old third first), alt texts (one hostile), remove the second
$r = http('POST', "/admin/posts/$pubId/gallery/save", ['_token' => $token, 'alt' => [$rows[0]['id'] => 'Sun <script>alert(1)</script> "&" sea', $rows[2]['id'] => "Old\ntown\x01 square"],
    'position' => [$rows[0]['id'] => '2', $rows[1]['id'] => '3', $rows[2]['id'] => '1'], 'remove' => [(string)$rows[1]['id']]]);
$after = $pdoT->query("SELECT name, alt FROM uploads WHERE post_id = $pubId AND gallery_position IS NOT NULL ORDER BY gallery_position")->fetchAll(PDO::FETCH_KEY_PAIR);
clearstatcache();
check('gallery save: new order, alt texts (one line, no control characters), the removed image deleted (row, file, copy)', $r['status'] === 303
    && $after === [$rows[2]['name'] => 'Old town square', $rows[0]['name'] => 'Sun <script>alert(1)</script> "&" sea']
    && glob("$uploads/{$gb[1]}*") === [] && (int)$pdoT->query("SELECT COUNT(*) FROM uploads WHERE name = '{$rows[1]['name']}'")->fetchColumn() === 0
    && has(http('GET', "/admin/posts/$pubId/edit")['body'], 'Gallery saved. 1 picture removed.'), json_encode($after));
$r = http('GET', '/posts/feed-public-post', null, [], false);
check('post page after saving: the new order, the hostile alt text escaped', strpos($r['body'], "/uploads/{$rows[2]['name']}") < strpos($r['body'], "/uploads/{$gb[0]}-1200.png")
    && has($r['body'], 'alt="Sun &lt;script&gt;alert(1)&lt;/script&gt; &quot;&amp;&quot; sea"', 'Gallery <small>2</small>') && !str_contains($r['body'], '<script>alert(1)'));
check('gallery save of another post\'s image ids: ignored', http('POST', "/admin/posts/$draftF/gallery/save", ['_token' => $token, 'remove' => [(string)$rows[0]['id']]])['status'] === 303
    && (int)$pdoT->query("SELECT COUNT(*) FROM uploads WHERE id = {$rows[0]['id']}")->fetchColumn() === 1);
[$b, $ct] = multipart_list(['_token' => $token], array_fill(0, 11, ['images[]', 'x.png', 'image/png', png(8, 8)]));
$r = http('POST', "/admin/posts/$pubId/gallery", $b, ['Content-Type' => $ct]);
check('gallery upload: more than 10 files at once -> 422, nothing stored', $r['status'] === 422 && has($r['body'], 'At most 10 more pictures')
    && (int)$pdoT->query("SELECT COUNT(*) FROM uploads WHERE post_id = $pubId")->fetchColumn() === 2);
[$b, $ct] = multipart_list([], [['images[]', 'x.png', 'image/png', png(8, 8)]]);
check('gallery upload without the CSRF token -> 419; signed out -> 401', http('POST', "/admin/posts/$pubId/gallery", $b, ['Content-Type' => $ct])['status'] === 419
    && http('POST', "/admin/posts/$pubId/gallery", $b, ['Content-Type' => $ct], false)['status'] === 401
    && http('POST', "/admin/posts/$pubId/gallery/save", ['remove' => [(string)$rows[0]['id']]])['status'] === 419);
check('gallery of an unknown post -> 404', http('POST', '/admin/posts/999999/gallery', $b, ['Content-Type' => $ct, 'X-CSRF-Token' => $token])['status'] === 404);
check('gallery in Uzbek', has(http('GET', '/posts/feed-public-post?lang=uz', null, [], false)['body'], 'Galereya', 'ta rasmdan 1-sini ochish') && http('GET', '/?lang=en', null, [], false)['status'] === 200);

// ---- export
check('export / import page', has(http('GET', '/admin/transfer')['body'], 'action="/admin/export"', 'action="/admin/import"', 'name="archive"', 'At most 2 MB, images at most 1 MB each')
    && str_contains(http('GET', '/admin')['body'], 'href="/admin/transfer"'));
check('export without the CSRF token -> 419; signed out -> 401', http('POST', '/admin/export', [])['status'] === 419 && http('POST', '/admin/export', ['_token' => $token], [], false)['status'] === 401);
$r = http('POST', '/admin/export', ['_token' => $token]);
$zip = unzip($r['body']) ?? [];
$manifest = json_decode($zip['manifest.json'] ?? '', true) ?? [];
$total = (int)$pdoT->query('SELECT COUNT(*) FROM posts')->fetchColumn();
check('export: a ZIP download (stored entries ext/zip reads) with manifest.json, a Markdown file per post and the images', $r['status'] === 200
    && header_of($r, 'content-type') === 'application/zip' && preg_match('~^attachment; filename="blog-export-\d{8}-\d{6}\.zip"$~', header_of($r, 'content-disposition')) === 1
    && header_of($r, 'cache-control') === 'private, no-store' && ($manifest['format'] ?? '') === 'phpn-blog' && ($manifest['version'] ?? 0) === 1
    && count($manifest['posts'] ?? []) === $total && count(array_filter(array_keys($zip), static fn ($n) => str_starts_with($n, 'posts/'))) === $total
    && isset($zip['posts/feed-public-post.md'], $zip['posts/feed-hidden-draft.md'], $zip['posts/feed-later-post.md'], $zip['posts/hello-world.md']), json_encode(array_keys($zip)));
$md = $zip['posts/feed-public-post.md'] ?? '';
check('export: front matter (JSON values: title, status, dates, tags, the gallery with alt texts) and the text', str_starts_with($md, "---\ntitle: \"Feed public post\"\nslug: \"feed-public-post\"\nstatus: \"published\"\n")
    && has($md, 'tags: ["feedtagxyz"]', "gallery: [{\"file\":\"images/{$rows[2]['name']}\",\"alt\":\"Old town square\"},{\"file\":\"images/{$rows[0]['name']}\",\"alt\":\"Sun <script>alert(1)</script> \\\"&\\\" sea\"}]", "---\n\nVisible to all.\n")
    && ($zip["images/{$rows[0]['name']}"] ?? '') === $g1 && ($zip["images/{$rows[2]['name']}"] ?? '') === $g3
    && str_contains($zip['posts/feed-later-post.md'] ?? '', "status: \"scheduled\"\npublished_at: null\npublish_at: \"2031-06-01 09:00:00\""), $md);
$sha = array_column($manifest['images'] ?? [], 'sha256', 'file');
check('export: the manifest lists every image with its SHA-256', count($sha) === count(array_filter(array_keys($zip), static fn ($n) => str_starts_with($n, 'images/')))
    && ($sha["images/{$rows[0]['name']}"] ?? '') === hash('sha256', $g1));

// ---- import
$state = static fn (): string => md5(json_encode([$pdoT->query('SELECT id, slug, title, body, status, published, published_at, publish_at, updated_at, cover FROM posts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    $pdoT->query('SELECT name, post_id, gallery_position, alt FROM uploads ORDER BY name')->fetchAll(PDO::FETCH_ASSOC),
    $pdoT->query('SELECT post_id, tag_id FROM post_tag ORDER BY post_id, tag_id')->fetchAll(PDO::FETCH_ASSOC)]));
$import = static function (string $zip, bool $withToken = true, string $name = 'export.zip') use (&$token): array {
    [$b, $ct] = multipart($withToken ? ['_token' => $token] : [], ['archive' => [$name, 'application/zip', $zip]]);
    return http('POST', '/admin/import', $b, ['Content-Type' => $ct]);
};
$before = $state();
$files = count(glob("$uploads/*"));
$r = $import($r['body']);
clearstatcache();
check('import of the export: idempotent (every post "updated", no image stored again, the database and the files unchanged)', $r['status'] === 200
    && has($r['body'], "Imported: 0 new, $total updated, 0 images stored.") && $state() === $before && count(glob("$uploads/*")) === $files, strip_tags($r['body']));
// another blog's archive (deflated by libzip): a new post whose image name is taken here, a cover, a gallery, tags
$taken = $rows[0]['name'];
$newImg = png(900, 600);
$mdNew = "---\ntitle: \"Imported «post»\"\nslug: imported-post\nstatus: published\npublished_at: \"2025-03-04 05:06:07\"\ntags: [\"Imported\", \"feedtagxyz\"]\ncover: \"images/$taken\"\ngallery: [{\"file\": \"images/$taken\", \"alt\": \"Their sunset\"}]\n---\n\nHello from elsewhere ![x](/uploads/$taken).\n";
$archive = zip_deflated(['manifest.json' => json_encode(['format' => 'phpn-blog', 'version' => 1, 'posts' => [['file' => 'posts/imported-post.md']]]),
    'posts/imported-post.md' => $mdNew, "images/$taken" => $newImg, 'posts/' => '']);
$r = $import($archive);
$imp = $pdoT->query("SELECT * FROM posts WHERE slug = 'imported-post'")->fetch(PDO::FETCH_ASSOC) ?: [];
$impUploads = $pdoT->query('SELECT name, gallery_position, alt FROM uploads WHERE post_id = ' . (int)($imp['id'] ?? 0))->fetchAll(PDO::FETCH_ASSOC);
$renamed = $impUploads[0]['name'] ?? '';
clearstatcache();
check('import (deflated entries): a new post; the taken image name gets a new one and the text, cover and gallery follow', $r['status'] === 200
    && has($r['body'], 'Imported: 1 new, 0 updated, 1 images stored.', 'href="/posts/imported-post"') && ($imp['title'] ?? '') === 'Imported «post»'
    && ($imp['published_at'] ?? '') === '2025-03-04 05:06:07' && (int)($imp['published'] ?? 0) === 1 && count($impUploads) === 1 && $renamed !== $taken
    && preg_match('/^[a-f0-9]{32}\.png$/', $renamed) === 1 && ($imp['cover'] ?? '') === $renamed && str_contains($imp['body'] ?? '', "/uploads/$renamed)")
    && ($impUploads[0]['alt'] ?? '') === 'Their sunset' && file_get_contents("$uploads/$renamed") === $newImg && file_get_contents("$uploads/$taken") === $g1
    && is_file("$uploads/" . substr($renamed, 0, 32) . '-400.png'), strip_tags($r['body']) . json_encode([$imp, $impUploads]));
check('imported post: public, in the tag feed, with its gallery', http('GET', '/posts/imported-post', null, [], false)['status'] === 200
    && str_contains(http('GET', '/tag/feedtagxyz/feed.xml', null, [], false)['body'], '/posts/imported-post<')
    && str_contains(http('GET', '/posts/imported-post', null, [], false)['body'], 'alt="Their sunset"'));
$before = $state();
$r = $import($archive);
check('the same archive again: "updated", nothing changed, no image stored again', has($r['body'], 'Imported: 0 new, 1 updated, 0 images stored.') && $state() === $before);
$impId = (int)($imp['id'] ?? 0);

// refused archives: nothing is imported
$good = "---\ntitle: \"Fine\"\nstatus: \"draft\"\n---\nok\n";
$man = static fn (string ...$files): string => json_encode(['format' => 'phpn-blog', 'version' => 1, 'posts' => array_map(static fn ($f) => ['file' => $f], $files)]);
$bad = static function (string $zip, string $message, int $status = 422, string $name = 'export.zip') use ($import, $state, $tmp): bool {
    $before = $state();
    $r = $import($zip, true, $name);
    clearstatcache();
    $ok = $r['status'] === $status && str_contains(html_entity_decode($r['body'], ENT_QUOTES | ENT_HTML5), $message) && $state() === $before && !is_file("$tmp/evil.md") && !is_file('/tmp/evil.md');
    if (!$ok) {
        echo '     got ' . $r['status'] . ': ' . substr(preg_replace('/\s+/', ' ', strip_tags($r['body'])), 0, 400) . "\n";
    }
    return $ok;
};
$evilNames = ['../../evil.md', '/tmp/evil.md', 'posts/../../evil.md', 'images\\..\\evil.md', 'C:/evil.md', "posts/ev\x00il.md", './posts/x.md'];
$slip = true;
foreach ($evilNames as $evil) {
    $slip = $bad(zip_stored(['manifest.json' => $man('posts/fine.md'), 'posts/fine.md' => $good, $evil => 'pwned']), 'Unsafe file name in the archive') && $slip;
}
check('import: zip-slip names (../, absolute, backslashes, drive letters, NUL, ./) -> 422, nothing written anywhere', $slip);
check('import: an unexpected file (evil.php, also a name with markup: shown escaped) -> 422', $bad(zip_stored(['manifest.json' => $man('posts/fine.md'), 'posts/fine.md' => $good, 'evil.php' => '<?php']), 'Unexpected file in the archive: evil.php')
    && str_contains($import(zip_stored(['manifest.json' => $man(), 'posts/<b>x</b>.md' => $good]))['body'], 'Unexpected file in the archive: posts/&lt;b&gt;x&lt;/b&gt;.md'));
check('import: not a ZIP archive -> 422', $bad('just some text, not a zip', 'not a ZIP archive or it is damaged'));
check('import: a damaged entry (wrong CRC-32) -> 422', $bad(substr_replace($z = zip_stored(['manifest.json' => $man('posts/fine.md'), 'posts/fine.md' => $good]), 'X', strpos($z, 'title'), 1), 'wrong checksum'));
check('import: an image larger than UPLOAD_MAX_MB -> 422', $bad(zip_stored(['manifest.json' => $man('posts/fine.md'), 'posts/fine.md' => $good, 'images/' . str_repeat('a', 32) . '.png' => str_repeat('x', 1100000)]), 'is larger than allowed'));
$bomb = zip_deflated(['manifest.json' => $man('posts/fine.md'), 'posts/fine.md' => $good . str_repeat("\n", 1500000)]);
check('import: a deflated post file over its limit -> 422 (not inflated)', $bad($bomb, 'posts/fine.md is larger than allowed'));
// a "zip bomb" that lies about its size: the central directory says 100 bytes
$cd = strrpos($bomb, "PK\x01\x02");
$lying = substr_replace($bomb, pack('V', 100), $cd + 24, 4);
$lying = substr_replace($lying, pack('V', 100), strpos($lying, "PK\x03\x04", 4) + 22, 4);
check('import: a zip bomb (deflates to more than it declares) -> 422, stopped at the declared size', $bad($lying, 'unpacks to more than it says'));
check('import: an archive over IMPORT_MAX_MB -> 413', $bad(str_repeat('z', 2 * 1048576 + 1000), 'larger than 2 MB', 413) && $bad(str_repeat('z', 3 * 1048576), 'larger than 2 MB', 413));
check('import: no manifest / another format -> 422', $bad(zip_stored(['posts/fine.md' => $good]), 'manifest.json is missing') && $bad(zip_stored(['manifest.json' => '{"format":"wordpress"}']), 'manifest.json is missing'));
check('import: one bad post refuses the whole archive (the good one is not created either)', $bad(zip_stored(['manifest.json' => $man('posts/fine.md', 'posts/broken.md'), 'posts/fine.md' => $good,
    'posts/broken.md' => "---\ntitle: \"\"\nstatus: \"live\"\npublish_at: \"yesterday\"\ntags: \"a\"\ncover: \"images/" . str_repeat('b', 32) . ".png\"\n---\n\n"]),
    'posts/broken.md: the title is missing') && (int)$pdoT->query("SELECT COUNT(*) FROM posts WHERE slug = 'fine'")->fetchColumn() === 0);
$r = $import(zip_stored(['manifest.json' => $man('posts/broken.md'), 'posts/broken.md' => "---\ntitle: \"\"\nstatus: \"live\"\npublish_at: \"yesterday\"\ncover: \"images/" . str_repeat('b', 32) . ".png\"\n---\n\n"]));
check('import: every problem listed (title, status, time, text, image)', $r['status'] === 422 && has(html_entity_decode($r['body'], ENT_QUOTES | ENT_HTML5), 'the title is missing', 'unknown status “live”',
    'publish_at is not a valid date and time', 'the text is empty', 'the image images/' . str_repeat('b', 32) . '.png is not in the archive'));
check('import: an SVG named .png -> 422', $bad(zip_stored(['manifest.json' => $man('posts/fine.md'), 'posts/fine.md' => "---\ntitle: Fine\ncover: images/" . str_repeat('c', 32) . ".png\n---\nok",
    'images/' . str_repeat('c', 32) . '.png' => '<svg xmlns="http://www.w3.org/2000/svg"/>']), 'is not a JPEG, PNG, WebP or GIF image'));
check('import: a slug that does not match its file name -> 422', $bad(zip_stored(['manifest.json' => $man('posts/fine.md'), 'posts/fine.md' => "---\ntitle: Fine\nslug: other\n---\nok"]), 'does not match the file name'));
check('import without a file -> 422; without the CSRF token -> 419; signed out -> 401', $import('', true, '')['status'] === 422
    && $import(zip_stored(['manifest.json' => $man()]), false)['status'] === 419 && (static function () use ($man): int {
        [$b, $ct] = multipart([], ['archive' => ['e.zip', 'application/zip', zip_stored(['manifest.json' => $man()])]]);
        return http('POST', '/admin/import', $b, ['Content-Type' => $ct], false)['status'];
    })() === 401);
check('export / import in Uzbek', has(http('GET', '/admin/transfer?lang=uz')['body'], 'Eksport / import', 'ZIP arxivni yuklab olish') && http('GET', '/?lang=en')['status'] === 200);

// ---- bulk actions
$r = http('GET', '/admin');
check('admin: the bulk-action bar (a form the row checkboxes belong to) with publish / unpublish / delete / add a tag', has($r['body'], '<form class="bulk-bar" id="bulk" method="post" action="/admin/posts/bulk"',
    '<option value="publish">Publish</option>', '<option value="unpublish">', '<option value="delete">Delete</option>', '<option value="tag">Add a tag</option>', 'name="tag"',
    "name=\"ids[]\" value=\"$draftF\" form=\"bulk\"", 'id="bulk-all"') && csrf(substr($r['body'], (int)strpos($r['body'], 'id="bulk"'))) === $token);
$bulk = static fn (array $fields, bool $withToken = true): array => http('POST', '/admin/posts/bulk', ($withToken ? ['_token' => $token] : []) + $fields);
$status = static fn (int $id): string => (string)$pdoT->query("SELECT status FROM posts WHERE id = $id")->fetchColumn();
$r = $bulk(['action' => 'publish', 'ids' => [(string)$draftF, (string)$schedF]], false);
check('bulk action without the CSRF token -> 419, nothing changed', $r['status'] === 419 && $status($draftF) === 'draft' && $status($schedF) === 'scheduled');
check('bulk action signed out -> 401', http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'delete', 'ids' => [(string)$pubId]], [], false)['status'] === 401 && $status($pubId) === 'published');
$r = $bulk(['action' => 'publish', 'ids' => [(string)$draftF, (string)$schedF, '999999', 'x']]);
check('bulk publish, first step: a confirmation page listing the posts (with a CSRF token), nothing changed yet', $r['status'] === 200
    && has($r['body'], 'Confirm the action', 'Publish 2 posts now?', 'Feed hidden draft', 'Feed later post', '<input type="hidden" name="confirm" value="1">',
        "<input type=\"hidden\" name=\"ids[]\" value=\"$draftF\">", '>Publish 2 posts</button>') && csrf($r['body']) === $token && !str_contains($r['body'], '999999')
    && $status($draftF) === 'draft' && $status($schedF) === 'scheduled');
$r = $bulk(['action' => 'publish', 'confirm' => '1', 'ids' => [(string)$draftF, (string)$schedF]]);
check('bulk publish, confirmed: both published now (the scheduled one too), the tag feed has them', $r['status'] === 303 && header_of($r, 'location') === '/admin'
    && str_contains(http('GET', '/admin')['body'], '2 posts published.') && $status($draftF) === 'published' && $status($schedF) === 'published'
    && $pdoT->query("SELECT publish_at FROM posts WHERE id = $schedF")->fetchColumn() === null
    && has(http('GET', '/tag/feedtagxyz/feed.xml', null, [], false)['body'], '/posts/feed-hidden-draft<', '/posts/feed-later-post<'));
$r = $bulk(['action' => 'unpublish', 'ids' => [(string)$pubId, (string)$draftF]]);
$r = $bulk(['action' => 'unpublish', 'confirm' => '1', 'ids' => [(string)$pubId, (string)$draftF]]);
$tf = http('GET', '/tag/feedtagxyz/feed.xml', null, [], false)['body'];
check('bulk unpublish: drafts again; an unpublished post is in no tag or author feed', $r['status'] === 303 && $status($pubId) === 'draft' && $status($draftF) === 'draft'
    && !str_contains($tf, 'feed-public-post') && !str_contains($tf, 'feed-hidden-draft') && str_contains($tf, '/posts/feed-later-post<')
    && !str_contains(http('GET', '/authors/admin/feed.xml', null, [], false)['body'], 'feed-public-post')
    && http('GET', '/posts/feed-public-post', null, [], false)['status'] === 404 && $pdoT->query("SELECT published_at FROM posts WHERE id = $pubId")->fetchColumn() !== null);
$r = $bulk(['action' => 'tag', 'tag' => 'Bulk <Tag>', 'ids' => [(string)$schedF, (string)$impId]]);
check('bulk add a tag, first step: the tag in the question, escaped', $r['status'] === 200 && has($r['body'], 'Add the tag “Bulk &lt;Tag&gt;” to 2 posts?', 'name="tag" value="Bulk &lt;Tag&gt;"'));
$r = $bulk(['action' => 'tag', 'tag' => 'Bulk <Tag>', 'confirm' => '1', 'ids' => [(string)$schedF, (string)$impId]]);
$tagged = $pdoT->query("SELECT p.slug FROM post_tag pt JOIN tags t ON t.id = pt.tag_id JOIN posts p ON p.id = pt.post_id WHERE t.name = 'Bulk <Tag>' ORDER BY p.slug")->fetchAll(PDO::FETCH_COLUMN);
check('bulk add a tag, confirmed: both posts have it, their other tags kept', $r['status'] === 303 && $tagged === ['feed-later-post', 'imported-post']
    && str_contains(http('GET', '/admin')['body'], 'Tag “Bulk &lt;Tag&gt;” added to 2 posts.')
    && (int)$pdoT->query("SELECT COUNT(*) FROM post_tag pt JOIN tags t ON t.id = pt.tag_id WHERE pt.post_id = $impId")->fetchColumn() === 3);
$r = $bulk(['action' => 'tag', 'tag' => '  ', 'confirm' => '1', 'ids' => [(string)$schedF]]);
check('bulk add a tag without a tag: refused with a message', $r['status'] === 303 && str_contains(http('GET', '/admin')['body'], 'Enter the tag to add'));
check('bulk: an unknown action -> 422; no posts selected -> a message; more than 200 -> 422', $bulk(['action' => 'drop', 'ids' => [(string)$pubId]])['status'] === 422
    && $bulk(['action' => 'delete', 'confirm' => '1'])['status'] === 303 && str_contains(http('GET', '/admin')['body'], 'Select one or more posts first.')
    && $bulk(['action' => 'delete', 'ids' => array_map('strval', range(1, 201))])['status'] === 422 && $status($pubId) === 'draft');
$galleryFiles = array_merge(glob("$uploads/{$gb[0]}*"), glob("$uploads/{$gb[2]}*"), glob("$uploads/" . substr($renamed, 0, 32) . '*'));
$r = $bulk(['action' => 'delete', 'ids' => array_map('strval', [...$feedIds, $impId])]);
check('bulk delete, first step: a warning', $r['status'] === 200 && has($r['body'], 'Delete 5 posts with their comments and images?', 'This cannot be undone.', 'class="primary danger"'));
$r = $bulk(['action' => 'delete', 'confirm' => '1', 'ids' => array_map('strval', [...$feedIds, $impId])]);
clearstatcache();
check('bulk delete, confirmed: the posts, their gallery images (rows, files, copies) and tags are gone', $r['status'] === 303 && str_contains(http('GET', '/admin')['body'], '5 posts deleted.')
    && (int)$pdoT->query('SELECT COUNT(*) FROM posts')->fetchColumn() === $postsBefore && count($galleryFiles) >= 5
    && array_filter($galleryFiles, 'is_file') === [] && (int)$pdoT->query("SELECT COUNT(*) FROM uploads WHERE post_id IN ($pubId, $impId)")->fetchColumn() === 0
    && (int)$pdoT->query("SELECT COUNT(*) FROM tags WHERE name IN ('feedtagxyz', 'onlydraftxyz', 'Bulk <Tag>', 'Imported')")->fetchColumn() === 0
    && http('GET', '/tag/feedtagxyz/feed.xml', null, [], false)['status'] === 404);
check('bulk actions in Uzbek', has(http('GET', '/admin?lang=uz')['body'], 'Tanlangan maqolalar bilan', 'Teg qo‘shish') && http('GET', '/?lang=en')['status'] === 200);
$logout();
$jar = [];

// ---- translations: /uz/... pages, hreflang, the language switcher, per-language feeds, sitemap and search; the editor's tabs
$jar = [];
$trRows = $pdoT->query("SELECT p.id, p.slug AS en, tr.slug AS uz, tr.title FROM post_translations tr JOIN posts p ON p.id = tr.post_id WHERE tr.locale = 'uz' AND p.published = 1 ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
$tr0 = $trRows[0] ?? ['id' => 0, 'en' => '-', 'uz' => '-', 'title' => '-'];
check('seeded translations: three published posts have an Uzbek version', count($trRows) === 3, json_encode($trRows));
$r = http('GET', '/uz', null, [], false);
preg_match_all('~<article class="card[^"]*"[^>]*>~', $r['body'], $cards);
check('/uz: the Uzbek home page (html lang, Uzbek UI), only the translated posts, linked under /uz/posts/', $r['status'] === 200
    && has($r['body'], '<html lang="uz">', 'href="/uz/posts/' . $tr0['uz'] . '"', htmlspecialchars($tr0['title'], ENT_QUOTES))
    && count($cards[0]) === 3 && !str_contains($r['body'], 'href="/posts/' . $tr0['en'] . '"'), substr($r['body'], 0, 400));
check('/uz: hreflang alternates of the home page (en, uz, x-default) and og:locale uz_UZ', has($r['body'], "<link rel=\"alternate\" hreflang=\"en\" href=\"$base/\">",
    "<link rel=\"alternate\" hreflang=\"uz\" href=\"$base/uz\">", "<link rel=\"alternate\" hreflang=\"x-default\" href=\"$base/\">", '<meta property="og:locale" content="uz_UZ">'));
$r = http('GET', '/uz/?page=1', null, [], false);
check('/uz/ -> 301 /uz (one address per page)', $r['status'] === 301 && header_of($r, 'location') === '/uz?page=1', json_encode($r['headers']));
$r = http('GET', '/uz/posts/' . $tr0['uz'], null, [], false);
$ldUz = preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $r['body'], $m) ? json_decode($m[1], true) : [];
check('Uzbek post page: lang="uz", the translated title, canonical /uz/..., hreflang en + uz + x-default, the switcher to English',
    $r['status'] === 200 && has($r['body'], '<html lang="uz">', '<article class="post" lang="uz">', "<link rel=\"canonical\" href=\"$base/uz/posts/{$tr0['uz']}\">",
        "<link rel=\"alternate\" hreflang=\"en\" href=\"$base/posts/{$tr0['en']}\">", "<link rel=\"alternate\" hreflang=\"uz\" href=\"$base/uz/posts/{$tr0['uz']}\">",
        "<link rel=\"alternate\" hreflang=\"x-default\" href=\"$base/posts/{$tr0['en']}\">", '<nav class="post-languages" aria-label="Maqolaning tillari">',
        "<a href=\"/posts/{$tr0['en']}\" hreflang=\"en\" lang=\"en\" rel=\"alternate\">Inglizcha</a>", '<span class="current" aria-current="true" lang="uz">O‘zbekcha</span>')
    && ($ldUz['inLanguage'] ?? '') === 'uz' && ($ldUz['translationOfWork']['@id'] ?? '') === "$base/posts/{$tr0['en']}", substr($r['body'], 0, 600));
$r = http('GET', '/posts/' . $tr0['en'], null, [], false);
$ldEn = preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $r['body'], $m) ? json_decode($m[1], true) : [];
check('English post page: hreflang to the Uzbek version, the switcher, workTranslation in JSON-LD', has($r['body'], "<link rel=\"alternate\" hreflang=\"uz\" href=\"$base/uz/posts/{$tr0['uz']}\">",
    "<a href=\"/uz/posts/{$tr0['uz']}\" hreflang=\"uz\" lang=\"uz\" rel=\"alternate\">Uzbek</a>") && ($ldEn['inLanguage'] ?? '') === 'en'
    && ($ldEn['workTranslation'][0]['@id'] ?? '') === "$base/uz/posts/{$tr0['uz']}", json_encode($ldEn));
$untranslated = (string)$pdoT->query("SELECT slug FROM posts p WHERE published = 1 AND NOT EXISTS (SELECT 1 FROM post_translations tr WHERE tr.post_id = p.id) ORDER BY id LIMIT 1")->fetchColumn();
$r = http('GET', "/posts/$untranslated", null, [], false);
check('a post without a translation: no hreflang alternates, no switcher', $r['status'] === 200 && !str_contains($r['body'], '<link rel="alternate" hreflang=') && !str_contains($r['body'], 'post-languages'));
$r = http('GET', '/uz/posts/' . $tr0['en'], null, [], false);
check('/uz/posts/<English slug> -> 301 to the Uzbek slug', $r['status'] === 301 && header_of($r, 'location') === '/uz/posts/' . $tr0['uz']);
check('/uz/posts/<untranslated> -> 404; /uz/admin, /uz/login, /uz/api/health -> 404', http('GET', "/uz/posts/$untranslated", null, [], false)['status'] === 404
    && http('GET', '/uz/admin', null, [], false)['status'] === 404 && http('GET', '/uz/login', null, [], false)['status'] === 404
    && http('GET', '/uz/api/health', null, [], false)['status'] === 404);
$r = http('GET', '/uz/feed.xml', null, [], false);
$rss = xml_doc($r['body']);
$items = $rss instanceof DOMDocument ? $rss->getElementsByTagName('item') : null;
check('/uz/feed.xml: RSS in Uzbek (language uz), only the translations, links under /uz/posts/, self link', $r['status'] === 200 && $items !== null && $items->length === 3
    && $rss->getElementsByTagName('language')->item(0)?->textContent === 'uz' && has($r['body'], "<link>$base/uz/posts/{$tr0['uz']}</link>", "href=\"$base/uz/feed.xml\"")
    && !str_contains($r['body'], "/posts/{$tr0['en']}<"), substr($r['body'], 0, 500));
$r = http('GET', '/uz/atom.xml', null, [], false);
$atom = xml_doc($r['body']);
check('/uz/atom.xml: Atom (xml:lang uz), 3 entries, each linking to the English version (hreflang="en")', $r['status'] === 200 && $atom instanceof DOMDocument
    && $atom->documentElement->getAttribute('xml:lang') === 'uz' && $atom->getElementsByTagName('entry')->length === 3
    && has($r['body'], "href=\"$base/uz/posts/{$tr0['uz']}\"", "hreflang=\"en\" href=\"$base/posts/{$tr0['en']}\""), substr($r['body'], 0, 500));
check('/atom.xml: translated entries link to their Uzbek version', has(http('GET', '/atom.xml', null, [], false)['body'], "hreflang=\"uz\" href=\"$base/uz/posts/{$tr0['uz']}\""));
[$sdoc] = sitemap_doc(http('GET', '/sitemap.xml', null, [], false)['body']);
$alts = [];
if ($sdoc instanceof DOMDocument) {
    foreach ($sdoc->getElementsByTagNameNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'url') as $u) {
        $loc = $u->getElementsByTagName('loc')->item(0)->textContent;
        foreach ($u->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'link') as $l) {
            $alts[$loc][$l->getAttribute('hreflang')] = $l->getAttribute('href');
        }
    }
}
$want = ['en' => "$base/posts/{$tr0['en']}", 'uz' => "$base/uz/posts/{$tr0['uz']}", 'x-default' => "$base/posts/{$tr0['en']}"];
check('sitemap.xml: both versions of a translated post, each with xhtml:link alternates (en, uz, x-default); untranslated posts without',
    $sdoc instanceof DOMDocument && ($alts["$base/posts/{$tr0['en']}"] ?? []) === $want && ($alts["$base/uz/posts/{$tr0['uz']}"] ?? []) === $want
    && !isset($alts["$base/posts/$untranslated"]) && ($alts["$base/uz"]['x-default'] ?? '') === "$base/", is_string($sdoc) ? $sdoc : json_encode(array_slice($alts, 0, 3)));
$r = http('GET', '/uz/search?q=fayl', null, [], false);
check('/uz/search: searches the Uzbek texts (marked), says which language', $r['status'] === 200 && has($r['body'], 'action="/uz/search"', 'O‘zbekcha tilidagi maqolalar orasidan qidirilmoqda.',
    '<mark>fayl</mark>', 'href="/uz/posts/' . $tr0['uz'] . '"'));
check('... and only them: /search finds no Uzbek word, /uz/search no English one', str_contains(http('GET', '/search?q=fayl', null, [], false)['body'], 'Nothing found for “fayl”.')
    && !str_contains(http('GET', '/uz/search?q=dependencies', null, [], false)['body'], '<article class="card result">'));
$r = http('GET', '/uz/tags', null, [], false);
check('/uz/tags: tags of the translated posts, linking to /uz/tags/...', $r['status'] === 200 && has($r['body'], 'href="/uz/tags/phpn"') && !str_contains($r['body'], 'href="/uz/tags/api"'));
$r = http('GET', '/uz/tags/phpn', null, [], false);
check('/uz/tags/phpn: the Uzbek posts of the tag', $r['status'] === 200 && has($r['body'], 'href="/uz/posts/' . $tr0['uz'] . '"'));
$r = http('GET', '/', null, [], false);
check('header language switcher on an English page: UZ links to /uz', has($r['body'], 'href="/uz" hreflang="uz"'));

// the editor: a tab per language, validation, states (missing / current / outdated), confirming, removing
$login();
$token = csrf(http('GET', '/admin')['body']);
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Bilingual test post', 'slug' => 'bilingual-test-post', 'tags' => 'bilingualxyz',
    'body' => 'The English text about wombats.', 'status' => 'published', 'excerpt' => 'A short English summary.', 'seo_title' => 'Bilingual SEO title']);
$biId = (int)$pdoT->query("SELECT id FROM posts WHERE slug = 'bilingual-test-post'")->fetchColumn();
$edit = "/admin/posts/$biId/edit";
$r = http('GET', $edit);
check('editor: language tabs (WAI-ARIA tablist, hidden until JS), the Uzbek panel "Translation missing", its fields', $r['status'] === 200 && has($r['body'],
    'role="tablist" aria-label="Languages" data-tabs hidden', 'role="tab" id="tab-uz-label" aria-controls="tab-uz"', 'id="tab-uz" role="tabpanel"',
    '<span class="badge tr-missing">Translation missing</span>', 'name="tr_uz_title"', 'name="tr_uz_slug"', 'name="tr_uz_body"', 'name="excerpt"', 'name="seo_title"', 'name="tr_uz_seo_description"'));
check('admin list: the translations column (UZ missing)', has(http('GET', '/admin')['body'], "<a class=\"badge tr-missing\" href=\"/admin/posts/$biId/edit#tab-uz\""));
$base2 = ['_token' => $token, 'title' => 'Bilingual test post', 'slug' => 'bilingual-test-post', 'tags' => 'bilingualxyz', 'body' => 'The English text about wombats.',
    'status' => 'published', 'excerpt' => 'A short English summary.', 'seo_title' => 'Bilingual SEO title'];
$r = http('POST', "/admin/posts/$biId", $base2 + ['tr_uz_title' => 'Ikki tilli maqola', 'tr_uz_body' => '']);
check('a translation with a title but no text -> 422, the Uzbek tab open with the error', $r['status'] === 422
    && has($r['body'], 'aria-describedby="err-tr_uz_body"', 'aria-selected="true"') && (int)$pdoT->query("SELECT COUNT(*) FROM post_translations WHERE post_id = $biId")->fetchColumn() === 0);
$r = http('POST', "/admin/posts/$biId", $base2 + ['tr_uz_title' => 'Ikki tilli maqola', 'tr_uz_slug' => $tr0['uz'], 'tr_uz_body' => 'Vombatlar haqida o‘zbekcha matn.']);
check('a translation slug taken by another Uzbek post -> 422', $r['status'] === 422 && has($r['body'], 'err-tr_uz_slug'));
$r = http('POST', "/admin/posts/$biId", $base2 + ['tr_uz_title' => 'Ikki tilli maqola', 'tr_uz_slug' => '', 'tr_uz_body' => 'Vombatlar haqida o‘zbekcha matn.',
    'tr_uz_excerpt' => 'O‘zbekcha qisqacha mazmun.', 'tr_uz_seo_title' => 'Ikki tilli SEO']);
$trRow = $pdoT->query("SELECT * FROM post_translations WHERE post_id = $biId AND locale = 'uz'")->fetch(PDO::FETCH_ASSOC) ?: [];
check('saving the translation: a slug from the title, the source hash of the original', $r['status'] === 303 && ($trRow['slug'] ?? '') === 'ikki-tilli-maqola'
    && strlen($trRow['source_hash'] ?? '') === 64 && ($trRow['excerpt'] ?? '') === 'O‘zbekcha qisqacha mazmun.', json_encode($trRow));
$r = http('GET', '/uz/posts/ikki-tilli-maqola', null, [], false);
check('the new translation is online: SEO title and excerpt as the description, hreflang both ways', $r['status'] === 200
    && has($r['body'], '<title>Ikki tilli SEO · Test blog</title>', '<meta name="description" content="O‘zbekcha qisqacha mazmun.">', 'Vombatlar haqida o‘zbekcha matn.')
    && has(http('GET', '/posts/bilingual-test-post', null, [], false)['body'], "hreflang=\"uz\" href=\"$base/uz/posts/ikki-tilli-maqola\"", '<title>Bilingual SEO title · Test blog</title>'));
$r = http('GET', $edit);
check('editor: "Translated" once saved; admin list: UZ current', has($r['body'], '<span class="badge tr-current">Translated</span>', 'value="Ikki tilli maqola"')
    && has(http('GET', '/admin')['body'], "<a class=\"badge tr-current\" href=\"/admin/posts/$biId/edit#tab-uz\""));
$r = http('POST', "/admin/posts/$biId", ['body' => 'The English text about wombats, now longer.'] + $base2
    + ['tr_uz_title' => 'Ikki tilli maqola', 'tr_uz_slug' => 'ikki-tilli-maqola', 'tr_uz_body' => 'Vombatlar haqida o‘zbekcha matn.', 'tr_uz_excerpt' => 'O‘zbekcha qisqacha mazmun.', 'tr_uz_seo_title' => 'Ikki tilli SEO']);
$r = http('GET', $edit);
check('changing the original makes the translation "outdated" (editor and list), with a button to confirm it', has($r['body'], '<span class="badge tr-outdated">Translation outdated</span>',
    "formaction=\"/admin/posts/$biId/translations/uz/confirm\"") && has(http('GET', '/admin')['body'], "<a class=\"badge tr-outdated\" href=\"/admin/posts/$biId/edit#tab-uz\""));
check('confirming without the CSRF token -> 419', http('POST', "/admin/posts/$biId/translations/uz/confirm", [])['status'] === 419);
$r = http('POST', "/admin/posts/$biId/translations/uz/confirm", ['_token' => $token]);
check('"Mark as up to date": current again', $r['status'] === 303 && header_of($r, 'location') === "/admin/posts/$biId/edit#tab-uz"
    && has(http('GET', $edit)['body'], '<span class="badge tr-current">Translated</span>', 'The Uzbek translation is marked as up to date.'));
check('confirming an unknown language or a missing translation -> 404', http('POST', "/admin/posts/$biId/translations/fr/confirm", ['_token' => $token])['status'] === 404
    && http('POST', "/admin/posts/$tr0[id]/translations/uz/confirm", ['_token' => $token])['status'] === 303
    && http('POST', "/admin/posts/$biId/translations/en/confirm", ['_token' => $token])['status'] === 404);
$r = http('POST', "/admin/posts/$biId", ['body' => 'The English text about wombats, now longer.'] + $base2 + ['tr_uz_title' => '', 'tr_uz_slug' => '', 'tr_uz_body' => '']);
check('emptying every field of a language removes the translation', $r['status'] === 303 && (int)$pdoT->query("SELECT COUNT(*) FROM post_translations WHERE post_id = $biId")->fetchColumn() === 0
    && http('GET', '/uz/posts/ikki-tilli-maqola', null, [], false)['status'] === 404);
$acts = $pdoT->query("SELECT action FROM activity_log WHERE subject_type = 'post' AND subject_id = $biId ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
check('activity log of the post: created, published, translation saved, edited, translation confirmed, translation removed',
    $acts === ['post.created', 'post.published', 'post.translation_saved', 'post.updated', 'post.translation_saved', 'post.translation_deleted'], json_encode($acts));
check('editor in Uzbek: the tab strings come from lang/uz.json', has(http('GET', "$edit?lang=uz")['body'], 'aria-label="Tillar"', 'Tarjima yo‘q') && http('GET', '/?lang=en')['status'] === 200);
http('POST', "/admin/posts/$biId/delete", ['_token' => $token]);

// ---- the publishing calendar: month and week views, drag and drop (JSON + CSRF), the keyboard-free form, the site time zone
$future = gmdate('Y-m-d', time() + 3 * 86400);
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Calendar test post', 'slug' => 'calendar-test-post', 'tags' => '', 'body' => 'Scheduled.',
    'status' => 'scheduled', 'publish_at' => "{$future}T10:30"]);
$calId = (int)$pdoT->query("SELECT id FROM posts WHERE slug = 'calendar-test-post'")->fetchColumn();
$pubAt = static fn (): string => (string)$pdoT->query("SELECT publish_at FROM posts WHERE id = $calId")->fetchColumn();
check('a scheduled post for the calendar', $calId > 0 && $pubAt() === "$future 10:30:00", $pubAt());
$r = http('GET', "/admin/calendar?date=$future");
check('calendar (month): the grid with weekdays, the scheduled post draggable on its day, its reschedule form, the zone', $r['status'] === 200
    && has($r['body'], '<table class="calendar month" id="calendar"', 'data-csrf="' . $token . '"', '<th scope="col">Mon</th>', "<td class=\"day",
        "data-date=\"$future\"", "draggable=\"true\" data-post=\"$calId\" data-time=\"10:30\" tabindex=\"0\"", 'action="/admin/calendar/reschedule"',
        "name=\"date\" value=\"$future\"", 'Times in UTC', 'role="status" aria-live="polite"')
    && preg_match('~data-date="' . $future . '">.*?Calendar test post~s', $r['body']) === 1, substr($r['body'], 0, 300));
$r = http('GET', "/admin/calendar?view=week&date=$future");
preg_match_all('~<td class="day[^"]*" data-date="~', $r['body'], $tds);
check('calendar (week): seven days with the post; published posts are not draggable', $r['status'] === 200 && count($tds[0]) === 7 && has($r['body'], '<table class="calendar week"', "data-post=\"$calId\""));
check('calendar: a bad view or date falls back; the admin links to it', http('GET', '/admin/calendar?view=year&date=x')['status'] === 200
    && has(http('GET', '/admin')['body'], 'href="/admin/calendar"'));
$moveTo = gmdate('Y-m-d', time() + 5 * 86400);
$json = ['Accept' => 'application/json'];
$r = http('POST', '/admin/calendar/reschedule', ['post' => (string)$calId, 'date' => $moveTo], $json);
check('drag and drop without the CSRF token -> 419, nothing moved', $r['status'] === 419 && $pubAt() === "$future 10:30:00");
$r = http('POST', '/admin/calendar/reschedule', ['post' => (string)$calId, 'date' => $moveTo], $json + ['X-CSRF-Token' => $token]);
$j = json_decode($r['body'], true);
check('drag and drop (X-CSRF-Token, JSON): moved to the new day, the time of day kept', $r['status'] === 200 && ($j['date'] ?? '') === $moveTo && ($j['time'] ?? '') === '10:30'
    && ($j['publish_at'] ?? '') === "{$moveTo}T10:30:00Z" && str_contains($j['message'] ?? '', 'now goes live on') && $pubAt() === "$moveTo 10:30:00", $r['body']);
$r = http('POST', '/admin/calendar/reschedule', ['post' => (string)$calId, 'date' => gmdate('Y-m-d', time() - 86400)], $json + ['X-CSRF-Token' => $token]);
check('to a past day -> 422 JSON error', $r['status'] === 422 && (json_decode($r['body'], true)['error'] ?? '') === 'The publication time must be in the future.' && $pubAt() === "$moveTo 10:30:00", $r['body']);
$r = http('POST', '/admin/calendar/reschedule', ['post' => (string)$calId, 'date' => '2031-02-30'], $json + ['X-CSRF-Token' => $token]);
check('an impossible date -> 422', $r['status'] === 422);
$r = http('POST', '/admin/calendar/reschedule', ['post' => (string)$tr0['id'], 'date' => $moveTo], $json + ['X-CSRF-Token' => $token]);
check('a published post cannot be moved -> 422', $r['status'] === 422 && str_contains($r['body'], 'Only scheduled posts can be moved.'));
check('an unknown post -> 404', http('POST', '/admin/calendar/reschedule', ['post' => '999999', 'date' => $moveTo], $json + ['X-CSRF-Token' => $token])['status'] === 404);
$r = http('POST', '/admin/calendar/reschedule', ['_token' => $token, 'post' => (string)$calId, 'date' => $future, 'time' => '08:15', 'view' => 'week', 'back' => $moveTo]);
check('without JavaScript: the reschedule form (date and time) -> 303 back to the view, flash', $r['status'] === 303 && header_of($r, 'location') === "/admin/calendar?view=week&date=$moveTo"
    && $pubAt() === "$future 08:15:00" && str_contains(http('GET', header_of($r, 'location'))['body'], '“Calendar test post” now goes live on'));
$moves = (int)$pdoT->query("SELECT COUNT(*) FROM activity_log WHERE action = 'post.rescheduled' AND subject_id = $calId")->fetchColumn();
check('activity log: each move is post.rescheduled (from / to)', $moves === 2);
// the site's time zone: the editor, the calendar and the activity log use it
$r = http('POST', '/admin/settings', ['_token' => $token, 'timezone' => 'Mars/Olympus', 'retention' => '30']);
check('settings: an unknown time zone -> 422', $r['status'] === 422 && has($r['body'], 'Choose a time zone of the list.'));
$r = http('POST', '/admin/settings', ['_token' => $token, 'timezone' => 'Asia/Tashkent', 'retention' => 'x']);
check('settings: a bad retention -> 422', $r['status'] === 422 && has($r['body'], 'Enter a number of days from 0 to 3650.'));
$etagBefore = header_of(http('GET', '/feed.xml', null, [], false), 'etag');
$r = http('POST', '/admin/settings', ['_token' => $token, 'timezone' => 'Asia/Tashkent', 'retention' => '30']);
check('settings: Asia/Tashkent and 30 days saved, logged with the changes', $r['status'] === 303 && has(http('GET', '/admin/settings')['body'], '<option selected>Asia/Tashkent</option>', 'value="30"', 'Settings saved.')
    && str_contains((string)$pdoT->query("SELECT details FROM activity_log WHERE action = 'settings.updated' ORDER BY id DESC LIMIT 1")->fetchColumn(), '"to":"Asia/Tashkent"'));
$r = http('GET', "/admin/calendar?date=$future");
check('calendar in Asia/Tashkent: the post at 13:15 local (08:15 UTC)', has($r['body'], 'Times in Asia/Tashkent (UTC+05:00)', "data-post=\"$calId\" data-time=\"13:15\""));
$r = http('GET', "/admin/posts/$calId/edit");
check('editor in Asia/Tashkent: publish time shown in local time with the zone', has($r['body'], "value=\"{$future}T13:15\"", 'Publish at (+05)'));
$r = http('POST', '/admin/calendar/reschedule', ['_token' => $token, 'post' => (string)$calId, 'date' => $moveTo, 'time' => '09:00']);
check('rescheduling in local time: 09:00 Tashkent is 04:00 UTC', $pubAt() === "$moveTo 04:00:00", $pubAt());
$r = http('POST', "/admin/posts/$calId", ['_token' => $token, 'title' => 'Calendar test post', 'slug' => 'calendar-test-post', 'tags' => '', 'body' => 'Scheduled.',
    'status' => 'scheduled', 'publish_at' => "{$future}T20:00"]);
check('the editor takes local time too: 20:00 Tashkent is 15:00 UTC', $r['status'] === 303 && $pubAt() === "$future 15:00:00", $pubAt());

// ---- blog schedule:run: publishes the due posts once, the feeds and the sitemap follow
$pdoT->exec("UPDATE posts SET publish_at = '" . gmdate('Y-m-d H:i:s', time() - 60) . "' WHERE id = $calId");
[$code, $out] = blog($bin, $env, 'schedule:run');
check('schedule:run publishes the due post', $code === 0 && has($out, "Published #$calId: Calendar test post", 'Scheduled posts published: 1;')
    && (int)$pdoT->query("SELECT published FROM posts WHERE id = $calId")->fetchColumn() === 1, $out);
[$code, $out] = blog($bin, $env, 'schedule:run');
check('schedule:run again: nothing to do (idempotent)', $code === 0 && has($out, 'Scheduled posts published: 0;'), $out);
$r = http('GET', '/feed.xml', null, [], false);
check('the feed was made again (new ETag) and has the post; so has the sitemap', header_of($r, 'etag') !== $etagBefore && str_contains($r['body'], '/posts/calendar-test-post<')
    && str_contains(http('GET', '/sitemap.xml', null, [], false)['body'], '/posts/calendar-test-post<'));
check('activity log: published by the scheduler, once', (int)$pdoT->query("SELECT COUNT(*) FROM activity_log WHERE action = 'post.published' AND actor = 'scheduler' AND subject_id = $calId")->fetchColumn() === 1);
check('calendar: the published post on its day, not draggable', preg_match('~<li class="cal-post published">\s*<span class="cal-time">[^<]*</span>\s*<a href="/admin/posts/' . $calId . '/edit"~',
    http('GET', '/admin/calendar?date=' . gmdate('Y-m-d'))['body']) === 1);
http('POST', "/admin/posts/$calId/delete", ['_token' => $token]);

// ---- the activity log: entries with IP and browser, filters, pages, CSV, retention and pruning; roles
$jar2 = $jar;
$jar = [];
$r = http('GET', '/login');
http('POST', '/login', ['_token' => csrf($r['body']), 'email' => '=1+1@example.com', 'password' => 'wrong password'], ['User-Agent' => 'TestAgent/1.0 (activity)']);
$jar = $jar2;
$r = http('GET', '/admin/activity');
check('activity page: who, what, when, IP and browser; the failed login highlighted', $r['status'] === 200 && has($r['body'], '<table class="activity-table">',
    'Login failed', '=1+1@example.com', 'TestAgent/1.0 (activity)', '<code>127.0.0.1</code>', 'Logged in', 'Post rescheduled', 'Settings changed', 'Times in Asia/Tashkent (UTC+05:00)'));
foreach (['post.created', 'post.deleted', 'comment.approved', 'moderation.updated', 'login.succeeded', 'login.failed', 'logout', 'user.2fa_enabled', 'user.2fa_disabled', 'posts.exported', 'posts.imported'] as $a) {
    $n = (int)$pdoT->query("SELECT COUNT(*) FROM activity_log WHERE action = '$a'")->fetchColumn();
    check("activity log: earlier steps were logged ($a: $n)", $n > 0);
}
$r = http('GET', '/admin/activity?action=login.failed');
preg_match_all('~<tr class="act-~', $r['body'], $rows);
$failed = (int)$pdoT->query("SELECT COUNT(*) FROM activity_log WHERE action = 'login.failed'")->fetchColumn();
check('filter by action: only failed logins', count($rows[0]) === min(50, $failed) && !str_contains($r['body'], 'act login-succeeded'), count($rows[0]) . " of $failed");
$r = http('GET', '/admin/activity?action=post');
check('filter by group (posts)', has($r['body'], 'act post-created', '<option value="post" selected>') && !str_contains($r['body'], 'act login-failed'));
$r = http('GET', '/admin/activity?user=system');
check('filter: system entries (scheduler, command line, API)', has($r['body'], 'scheduler') && !str_contains($r['body'], '<strong>Admin</strong>'));
$r = http('GET', '/admin/activity?q=TestAgent');
preg_match_all('~<tr class="act-~', $r['body'], $rows);
check('text filter (browser, address, title)', count($rows[0]) === 1 && has($r['body'], 'TestAgent/1.0'));
$today = gmdate('Y-m-d');
check('date filter: nothing before 2001, entries today', str_contains(http('GET', '/admin/activity?to=2000-12-31')['body'], 'No entries match these filters.')
    && str_contains(http('GET', "/admin/activity?from=$today")['body'], '<table class="activity-table">'));
$pdoT->beginTransaction();
$insA = $pdoT->prepare("INSERT INTO activity_log (user_id, actor, action, summary, details, ip, user_agent, created_at) VALUES (NULL, 'cli', 'post.updated', ?, '', '', '', ?)");
for ($i = 1; $i <= 60; $i++) {
    $insA->execute(["Bulk entry $i", gmdate('Y-m-d H:i:s', time() - 3600 + $i)]);
}
$insA->execute(['Ancient entry', '2020-01-01 00:00:00']);
$pdoT->commit();
$r = http('GET', '/admin/activity?page=2');
check('pages of 50', $r['status'] === 200 && has($r['body'], 'Page 2 of', 'rel="prev"'));
$r = http('GET', '/admin/activity.csv?action=login.failed');
$lines = array_values(array_filter(explode("\n", $r['body'])));
check('CSV export of the filtered entries: a download with a header row, formulas neutralised', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'text/csv')
    && str_contains(header_of($r, 'content-disposition'), 'attachment; filename="activity-') && str_starts_with($lines[0] ?? '', "\u{FEFF}id,time,time_utc,user_id,actor,action")
    && count($lines) === 1 + $failed && str_contains($r['body'], "'=1+1@example.com") && !preg_match('~,=1\+1~', $r['body']), $r['body']);
check('the export itself is logged', (int)$pdoT->query("SELECT COUNT(*) FROM activity_log WHERE action = 'activity.exported'")->fetchColumn() === 1);
$r = http('POST', '/admin/settings/prune', ['_token' => $token]);
check('prune now (30 days): the old entry is gone, the prune logged', $r['status'] === 303 && str_contains(http('GET', '/admin/settings')['body'], '1 old entry removed.')
    && (int)$pdoT->query("SELECT COUNT(*) FROM activity_log WHERE summary = 'Ancient entry'")->fetchColumn() === 0
    && (int)$pdoT->query("SELECT COUNT(*) FROM activity_log WHERE action = 'activity.pruned'")->fetchColumn() === 1);
$pdoT->exec("UPDATE activity_log SET created_at = '2020-01-01 00:00:00' WHERE summary LIKE 'Bulk entry %'");
[$code, $out] = blog($bin, $env, 'activity:prune', '--days', '365');
check('blog activity:prune --days 365', $code === 0 && has($out, 'Pruned 60 activity log entries older than 365 days.'), $out);
[$code, $out] = blog($bin, $env, 'activity:prune', '--days', 'x');
check('blog activity:prune --days x -> exit 1', $code === 1);
// roles: editors write and schedule, but the settings, users and activity log are for admins
[$code, $out] = blog($bin, $env + ['BLOG_PASSWORD' => 'editor password'], 'user:create', 'writer@example.com', 'Writer', '--role', 'editor');
check('user:create --role editor', $code === 0 && has($out, 'writer@example.com, editor') && (string)$pdoT->query("SELECT role FROM users WHERE email = 'writer@example.com'")->fetchColumn() === 'editor', $out);
[$code, $out] = blog($bin, $env + ['BLOG_PASSWORD' => 'editor password'], 'user:create', 'x2@example.com', '--role', 'owner');
check('user:create --role owner -> exit 1', $code === 1 && has($out, '--role is admin or editor'), $out);
$writerId = (int)$pdoT->query("SELECT id FROM users WHERE email = 'writer@example.com'")->fetchColumn();
$r = http('GET', '/admin/users');
check('users page: every account, its role, a form to change it', $r['status'] === 200 && has($r['body'], 'writer@example.com', "action=\"/admin/users/$writerId/role\"", '<option value="editor" selected>Editor</option>'));
$jar2 = $jar;
$jar = [];
$t = csrf(http('GET', '/login')['body']);
http('POST', '/login', ['_token' => $t, 'email' => 'writer@example.com', 'password' => 'editor password']);
$r = http('GET', '/admin');
check('an editor: the posts and the calendar, no links to settings, users or activity', $r['status'] === 200 && http('GET', '/admin/calendar')['status'] === 200
    && !str_contains($r['body'], 'href="/admin/activity"') && !str_contains($r['body'], 'href="/admin/settings"'));
check('an editor: /admin/settings, /admin/users, /admin/activity(.csv) -> 403', http('GET', '/admin/settings')['status'] === 403 && http('GET', '/admin/users')['status'] === 403
    && http('GET', '/admin/activity')['status'] === 403 && http('GET', '/admin/activity.csv')['status'] === 403
    && http('POST', "/admin/users/$writerId/role", ['_token' => csrf(http('GET', '/admin')['body']), 'role' => 'admin'])['status'] === 403
    && str_contains(http('GET', '/admin/settings')['body'], 'Only admins can open this page.'));
$jar = $jar2;
$r = http('POST', "/admin/users/$writerId/role", ['_token' => $token, 'role' => 'admin']);
check('an admin makes the editor an admin: saved and logged', $r['status'] === 303 && (string)$pdoT->query("SELECT role FROM users WHERE id = $writerId")->fetchColumn() === 'admin'
    && str_contains(http('GET', '/admin/users')['body'], 'Writer is now: Admin.')
    && str_contains((string)$pdoT->query("SELECT details FROM activity_log WHERE action = 'user.role_changed' ORDER BY id DESC LIMIT 1")->fetchColumn(), '"to":"admin"'));
check('an unknown role -> 422', http('POST', "/admin/users/$writerId/role", ['_token' => $token, 'role' => 'owner'])['status'] === 422);
$me = (int)$pdoT->query("SELECT id FROM users WHERE email = '$adminEmail'")->fetchColumn();
$admins = $pdoT->query("SELECT id FROM users WHERE role = 'admin' AND id <> $me")->fetchAll(PDO::FETCH_COLUMN);
$pdoT->exec("UPDATE users SET role = 'editor' WHERE id <> $me");
$r = http('POST', "/admin/users/$me/role", ['_token' => $token, 'role' => 'editor']);
check('the last admin cannot become an editor', $r['status'] === 303 && str_contains(http('GET', '/admin/users')['body'], 'The last admin cannot become an editor.')
    && (string)$pdoT->query("SELECT role FROM users WHERE id = $me")->fetchColumn() === 'admin');
$pdoT->exec('UPDATE users SET role = \'admin\' WHERE id IN (' . implode(',', array_map('intval', [...$admins, 0])) . ')');
check('the admin pages in Uzbek (lang/uz.json)', has(http('GET', '/admin/activity?lang=uz')['body'], 'Faoliyat jurnali', 'Kirish muvaffaqiyatsiz')
    && has(http('GET', '/admin/calendar?lang=uz')['body'], 'Taqvim', '<th scope="col">Du</th>') && has(http('GET', '/admin/settings?lang=uz')['body'], 'Saytning vaqt mintaqasi')
    && http('GET', '/?lang=en')['status'] === 200);
$r = http('POST', '/admin/settings', ['_token' => $token, 'timezone' => 'UTC', 'retention' => '90']);
$logout();
$jar = [];

// ---- health, assets
$r = http('GET', '/api/health');
$j = json_decode($r['body'], true);
check('health', $r['status'] === 200 && ($j['status'] ?? '') === 'ok' && $j['database'] === 'sqlite' && $j['search'] === ($fts ? 'fts5' : 'like') && $j['posts'] === 14, $r['body']);
[$code, $out] = blog($bin, $env + ['PORT' => (string)$port], 'health');
check('blog health (container check)', $code === 0 && str_contains($out, '"status":"ok"'), $out);
$r = http('GET', '/assets/style.css?v=1');
check('asset: CSS from the binary, cached', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'text/css')
    && str_contains($r['body'], '--accent') && str_contains(header_of($r, 'cache-control'), 'immutable'));
$r = http('GET', '/assets/style.css', null, ['If-None-Match' => header_of($r, 'etag')]);
check('asset: ETag -> 304', $r['status'] === 304);
check('asset: unknown -> 404', http('GET', '/assets/../blog.db')['status'] === 404 && http('GET', '/assets/nope.js')['status'] === 404);
$log = (string)file_get_contents("$tmp/server.log");
check('server log: no PHP warnings or errors', !preg_match('/Warning|Fatal|Error:/', $log), $log);

proc_terminate($server);
proc_close($server);
$server = null;

// ---- 2FA secrets from before migration 009 (plain) are encrypted; key rotation
$legacyEnv = ['DATABASE_URL' => "sqlite:$tmp/legacy.db"] + $env;
blog($bin, $legacyEnv, 'migrate');
blog($bin, $legacyEnv, 'seed');
$legacySecret = base32_encode(random_bytes(20));
$lpdo = new PDO("sqlite:$tmp/legacy.db");
$lpdo->exec("UPDATE users SET totp_secret = '$legacySecret' WHERE email = '$adminEmail'");
$lpdo->exec("DELETE FROM migrations WHERE name = '009_encrypt_totp_secrets'");
[$code, $out] = blog($bin, ['APP_ENV' => 'production', 'APP_KEY' => ''] + $legacyEnv, 'migrate');
check('migration 009 without APP_KEY (production): fails, nothing changed', $code === 1 && has($out, 'APP_KEY is not set', '2FA secrets of 1 account')
    && $lpdo->query('SELECT totp_secret FROM users WHERE totp_secret IS NOT NULL')->fetchColumn() === $legacySecret, $out);
[$code, $out] = blog($bin, $legacyEnv, 'migrate');
$enc = (string)$lpdo->query('SELECT totp_secret FROM users WHERE totp_secret IS NOT NULL')->fetchColumn();
check('migration 009 encrypts the plain secrets', $code === 0 && has($out, '009_encrypt_totp_secrets') && str_starts_with($enc, 'v2:') && !str_contains($enc, $legacySecret), $out . $enc);
$newKey = 'base64:' . base64_encode(random_bytes(32));
[$code, $out] = blog($bin, ['APP_KEY' => $newKey] + $legacyEnv, 'secrets:reencrypt');
check('secrets:reencrypt with a new key but without the old one: error, nothing changed', $code === 1 && has($out, 'does not decrypt')
    && $lpdo->query('SELECT totp_secret FROM users WHERE totp_secret IS NOT NULL')->fetchColumn() === $enc, $out);
$rotEnv = ['APP_KEY' => $newKey, 'APP_PREVIOUS_KEYS' => $appKey] + $legacyEnv;
[$code, $out] = blog($bin, $rotEnv, 'secrets:reencrypt');
$enc2 = (string)$lpdo->query('SELECT totp_secret FROM users WHERE totp_secret IS NOT NULL')->fetchColumn();
check('key rotation: secrets:reencrypt with APP_PREVIOUS_KEYS', $code === 0 && has($out, '1 re-encrypted', 'APP_PREVIOUS_KEYS can be removed')
    && str_starts_with($enc2, 'v2:') && $enc2 !== $enc, $out);
[$code, $out] = blog($bin, $rotEnv, 'secrets:reencrypt');
check('... a second run has nothing to do', $code === 0 && has($out, '0 re-encrypted'), $out);
// a database from before migration 012: every user gets a unique URL name for the author page
$lpdo->exec('DROP INDEX users_slug');
foreach (['slug', 'bio', 'links', 'avatar', 'updated_at'] as $col) {
    $lpdo->exec("ALTER TABLE users DROP COLUMN $col");
}
$lpdo->exec('DROP TABLE post_slugs');
$lpdo->exec("DELETE FROM migrations WHERE name IN ('012_author_profiles', '013_post_slug_history')");
$lpdo->exec("INSERT INTO users (email, name, password_hash, created_at) VALUES ('ann@example.com', 'Admin', 'x', '2026-01-01 00:00:00'), ('zed@example.com', '', 'x', '2026-01-01 00:00:00')");
[$code, $out] = blog($bin, $rotEnv, 'migrate');
$slugs = $lpdo->query('SELECT email, slug FROM users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
check('migrations 012 and 013 on an older database: unique author slugs from the names (or the e-mail)', $code === 0 && has($out, '012_author_profiles', '013_post_slug_history')
    && $slugs === [$adminEmail => 'admin', 'ann@example.com' => 'admin-2', 'zed@example.com' => 'zed'], $out . json_encode($slugs));
// this database also stands in for an SQLite without FTS5: no index, so search falls back to LIKE
foreach (['DROP TRIGGER posts_ai', 'DROP TRIGGER posts_au', 'DROP TRIGGER posts_ad', 'DROP TABLE posts_fts'] as $sql) {
    $lpdo->exec($sql);
}
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)stream_socket_get_name($probe, false), strrpos((string)stream_socket_get_name($probe, false), ':') + 1);
fclose($probe);
// and a blog without moderation and without e-mail
$server = proc_open([$bin, 'serve', '--port', (string)$port], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$tmp/legacy.log", 'w'],
    2 => ['file', "$tmp/legacy.log", 'a']], $pipes, $tmp, ['APP_KEY' => $newKey, 'COMMENT_MODERATION' => '0', 'MAIL_DRIVER' => ''] + $legacyEnv + getenv());
for ($i = 0; $i < 200 && !($c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2)); $i++) {
    usleep(50000);
}
$jar = [];
$r = $login();
$r2 = $code2fa(totp($legacySecret, time()));
check('after the rotation (new key only): the migrated secret signs in with 2FA', header_of($r, 'location') === '/login/2fa'
    && $r2['status'] === 303 && http('GET', '/admin')['status'] === 200, (string)@file_get_contents("$tmp/legacy.log"));
$jar = [];
$j = json_decode(http('GET', '/api/health')['body'], true);
$r = http('GET', '/search?q=compil');
check('without FTS5: LIKE search, prefix match, the same marks and snippets', ($j['search'] ?? '') === 'like' && has($r['body'], 'results for “compil”',
    '<mark>compil</mark> finds <mark>compiler</mark> and <mark>compiled</mark>', 'One binary, zero dependencies'), json_encode($j));
$r = http('GET', '/search?q=the&page=2');
check('without FTS5: pagination', has($r['body'], 'Page 2 of', 'href="/search?q=the"', '<article class="card result">'));
$mailsBefore = count(mails($mailLog));
$r = http('GET', '/posts/hello-world');
$r = http('POST', '/posts/hello-world/comments', ['_token' => csrf($r['body']), 'author' => 'Quick', 'body' => 'Shown at once: https://example.org']);
check('COMMENT_MODERATION=0: a comment is shown at once; no MAIL_DRIVER: no e-mail', $r['status'] === 303 && preg_match('~^/posts/hello-world#comment-\d+$~', header_of($r, 'location')) === 1
    && has(http('GET', '/posts/hello-world')['body'], 'Shown at once: <a href="https://example.org" rel="nofollow ugc noopener">https://example.org</a>')
    && count(mails($mailLog)) === $mailsBefore, json_encode($r));
proc_terminate($server);
proc_close($server);
$server = null;

// ---- PostgreSQL (optional)
if (($pg = $opt('pgsql')) !== null) {
    $u = parse_url($pg);
    $pdo = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'] ?? 5432, ltrim($u['path'], '/')), $u['user'] ?? null, $u['pass'] ?? null);
    $pdo->exec('DROP TABLE IF EXISTS activity_log, post_translations, mail_queue, mail_unsubscribes, settings, post_slugs, uploads, drafts, recovery_codes, post_tag, tags, comments, sessions, rate_limits, posts, users, migrations CASCADE');
    $pgEnv = ['DATABASE_URL' => $pg, 'COMMENT_MODERATION' => '0'] + $env;
    [$code, $out] = blog($bin, $pgEnv, 'migrate');
    check('PostgreSQL: migrate', $code === 0 && has($out, '005_posts_full_text_search', 'LIKE'), $out);
    [$code, $out] = blog($bin, $pgEnv, 'seed');
    check('PostgreSQL: seed (with the translations)', $code === 0 && has($out, 'Seeded 13 posts', 'Translations: 3 (uz).'), $out);
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr((string)stream_socket_get_name($probe, false), strrpos((string)stream_socket_get_name($probe, false), ':') + 1);
    fclose($probe);
    $server = proc_open([$bin, 'serve', '--port', (string)$port], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$tmp/pg.log", 'w'],
        2 => ['file', "$tmp/pg.log", 'a']], $pipes, $tmp, $pgEnv + getenv());
    for ($i = 0; $i < 200 && !($c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2)); $i++) {
        usleep(50000);
    }
    $jar = [];
    $j = json_decode(http('GET', '/api/health')['body'], true);
    check('PostgreSQL: health', ($j['database'] ?? '') === 'pgsql' && $j['search'] === 'like' && $j['posts'] === 13, json_encode($j));
    $r = http('GET', '/?page=2');
    check('PostgreSQL: pagination', $r['status'] === 200 && has($r['body'], 'Page 2 of 3'));
    $r = http('GET', '/search?q=COMPIL');
    check('PostgreSQL: search (ILIKE), marked', has($r['body'], 'One binary, zero dependencies', '<mark>compiled</mark>'));
    $r = http('GET', '/posts/rss-still-matters');
    $r = http('POST', '/posts/rss-still-matters/comments', ['_token' => csrf($r['body']), 'author' => 'Pat', 'body' => 'From PostgreSQL']);
    check('PostgreSQL: comment', $r['status'] === 303 && str_contains(http('GET', '/posts/rss-still-matters')['body'], 'From PostgreSQL'));
    $token = csrf(http('GET', '/login')['body']);
    http('POST', '/login', ['_token' => $token, 'email' => $adminEmail, 'password' => $adminPassword]);
    $token = csrf(http('GET', '/admin')['body']);
    $r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Postgres post', 'body' => 'Hi', 'tags' => 'pg', 'published' => '1']);
    check('PostgreSQL: login + admin create', $r['status'] === 303 && http('GET', '/posts/postgres-post')['status'] === 200);
    $pgId = (int)(preg_match('~/admin/posts/(\d+)/edit~', header_of($r, 'location'), $m) ? $m[1] : 0);
    http('POST', "/admin/posts/$pgId", ['_token' => $token, 'title' => 'Postgres post', 'slug' => 'pg-post', 'body' => 'Hi', 'tags' => 'pg, PG, Pg+', 'published' => '1']);
    $r = http('GET', '/posts/postgres-post', null, [], false);
    [$sdoc, $locs] = sitemap_doc(http('GET', '/sitemap.xml', null, [], false)['body']);
    check('PostgreSQL: slug redirect, tags (unique slugs), author page, sitemap', $r['status'] === 301 && header_of($r, 'location') === '/posts/pg-post'
        && has(http('GET', '/tags', null, [], false)['body'], 'href="/tags/pg">#pg</a>', 'href="/tags/pg-2">#Pg+</a>')
        && has(http('GET', '/authors/admin', null, [], false)['body'], 'Postgres post', 'Writes about <strong>compiling PHP</strong>')
        && $sdoc instanceof DOMDocument && isset($locs["http://127.0.0.1:$port/posts/pg-post"], $locs["http://127.0.0.1:$port/authors/admin"], $locs["http://127.0.0.1:$port/tags/pg-2"]),
        is_string($sdoc) ? $sdoc : json_encode(array_keys($locs)));
    $r = http('GET', '/admin/profile');
    [$b, $ct] = multipart(['_token' => $token, 'name' => 'Pat', 'slug' => '', 'bio' => 'From *PostgreSQL*.', 'links' => 'https://example.org'], []);
    $r = http('POST', '/admin/profile', $b, ['Content-Type' => $ct]);
    check('PostgreSQL: profile saved', $r['status'] === 303 && has(http('GET', '/authors/pat', null, [], false)['body'], 'From <em>PostgreSQL</em>.', 'Postgres post'));
    $r = http('POST', '/api/posts', '{"title": "PG API", "body": "x", "tags": ["pg"]}', $auth);
    check('PostgreSQL: API create', $r['status'] === 201, $r['body']);
    $goLive = time() + 3;
    $r = http('POST', '/api/posts', json_encode(['title' => 'PG scheduled', 'body' => 'Soon.', 'status' => 'scheduled', 'publish_at' => gmdate('Y-m-d\TH:i:s\Z', $goLive)]), $auth);
    $hidden = http('GET', '/posts/pg-scheduled', null, [], false)['status'];
    [$b, $ct] = multipart(['_token' => $token, 'title' => 'PG cover', 'body' => 'With a cover.', 'status' => 'published'], ['cover' => ['c.png', 'image/png', png(900, 500)]]);
    $r2 = http('POST', '/admin/posts', $b, ['Content-Type' => $ct]);
    $page = http('GET', '/posts/pg-cover', null, ['User-Agent' => 'Mozilla/5.0 PG reader'], false)['body'];
    while (time() <= $goLive) {
        usleep(200000);
    }
    $pgFeed = http('GET', '/feed.xml', null, [], false)['body'];
    check('PostgreSQL: a scheduled post goes live by itself; a cover image', $r['status'] === 201 && $hidden === 404
        && http('GET', '/posts/pg-scheduled', null, [], false)['status'] === 200 && str_contains($pgFeed, '/posts/pg-scheduled<')
        && $r2['status'] === 303 && preg_match('~<figure class="cover">\s*<img src="/uploads/([a-f0-9]{32})\.png" srcset="/uploads/\1-400\.png 400w, /uploads/\1\.png 900w"~', $page) === 1, $r['body'] . $page);
    $r = http('GET', '/admin/stats');
    check('PostgreSQL: statistics (status counts, views, comments a day)', $r['status'] === 200 && substr_count($r['body'], '<rect class="bar') === 30
        && has($r['body'], '<span class="tile-value">' . (int)$pdo->query("SELECT COUNT(*) FROM comments WHERE status = 'approved'")->fetchColumn() . '</span><span class="tile-label">Comments approved</span>', 'href="/posts/pg-cover">PG cover</a>', '1 view</span>'), $r['body']);
    // feeds, gallery, export / import and bulk actions on PostgreSQL
    $r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'PG hidden', 'body' => 'Draft.', 'tags' => 'pg', 'status' => 'draft']);
    $pgDraft = (int)(preg_match('~/admin/posts/(\d+)/edit~', header_of($r, 'location'), $m) ? $m[1] : 0);
    $tf = http('GET', '/tag/pg/feed.xml', null, [], false)['body'];
    check('PostgreSQL: tag feed and author feed without the draft', str_contains($tf, '/posts/pg-post<') && !str_contains($tf, 'pg-hidden')
        && str_contains(http('GET', '/authors/pat/feed.xml', null, [], false)['body'], '/posts/pg-post<') && !str_contains(http('GET', '/authors/pat/feed.xml', null, [], false)['body'], 'pg-hidden'));
    [$b, $ct] = multipart_list(['_token' => $token], [['images[]', 'First.png', 'image/png', png(1300, 700)], ['images[]', 'Second.png', 'image/png', png(200, 100)]]);
    $r = http('POST', "/admin/posts/$pgId/gallery", $b, ['Content-Type' => $ct]);
    $pgGallery = $pdo->query("SELECT id, name, alt FROM uploads WHERE post_id = $pgId AND gallery_position IS NOT NULL ORDER BY gallery_position")->fetchAll(PDO::FETCH_ASSOC);
    http('POST', "/admin/posts/$pgId/gallery/save", ['_token' => $token, 'position' => [$pgGallery[0]['id'] => '2', $pgGallery[1]['id'] => '1'], 'alt' => [$pgGallery[1]['id'] => 'Zweite']]);
    $page = http('GET', '/posts/pg-post', null, [], false)['body'];
    check('PostgreSQL: gallery upload, order and alt text, the lightbox on the post page', $r['status'] === 303 && count($pgGallery) === 2
        && strpos($page, "/uploads/{$pgGallery[1]['name']}") < strpos($page, '/uploads/' . substr($pgGallery[0]['name'], 0, 32) . '-1200.png')
        && has($page, 'alt="Zweite"', 'alt="First"', '/assets/gallery.js?v='), json_encode($pgGallery));
    $pgState = static fn (): string => md5(json_encode([$pdo->query('SELECT id, slug, title, body, status, published_at, publish_at, updated_at, cover FROM posts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT name, post_id, gallery_position, alt FROM uploads ORDER BY name')->fetchAll(PDO::FETCH_ASSOC)]));
    $export = http('POST', '/admin/export', ['_token' => $token]);
    $before = $pgState();
    [$b, $ct] = multipart(['_token' => $token], ['archive' => ['e.zip', 'application/zip', $export['body']]]);
    $r = http('POST', '/admin/import', $b, ['Content-Type' => $ct]);
    $n = (int)$pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn();
    check('PostgreSQL: export, then import of it changes nothing', $export['status'] === 200 && isset(unzip($export['body'])['posts/pg-post.md'])
        && has($r['body'], "Imported: 0 new, $n updated, 0 images stored.") && $pgState() === $before, strip_tags($r['body']));
    $zipNew = zip_deflated(['manifest.json' => json_encode(['format' => 'phpn-blog', 'version' => 1, 'posts' => [['file' => 'posts/pg-imported.md']]]),
        'posts/pg-imported.md' => "---\ntitle: PG imported\nstatus: published\ntags: [\"pg\", \"imported\"]\ngallery: [\"images/" . str_repeat('d', 32) . ".png\"]\n---\nFrom a ZIP.",
        'images/' . str_repeat('d', 32) . '.png' => png(500, 300)]);
    [$b, $ct] = multipart(['_token' => $token], ['archive' => ['n.zip', 'application/zip', $zipNew]]);
    $r = http('POST', '/admin/import', $b, ['Content-Type' => $ct]);
    $pgImp = (int)$pdo->query("SELECT id FROM posts WHERE slug = 'pg-imported'")->fetchColumn();
    check('PostgreSQL: import of a new post with a gallery image', has($r['body'], 'Imported: 1 new, 0 updated, 1 images stored.')
        && str_contains(http('GET', '/posts/pg-imported', null, [], false)['body'], 'From a ZIP.') && (int)$pdo->query("SELECT gallery_position FROM uploads WHERE post_id = $pgImp")->fetchColumn() === 1);
    $r = http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'publish', 'ids' => [(string)$pgDraft]]);
    $r2 = http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'publish', 'confirm' => '1', 'ids' => [(string)$pgDraft]]);
    $live = str_contains(http('GET', '/tag/pg/feed.xml', null, [], false)['body'], '/posts/pg-hidden<');
    http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'unpublish', 'confirm' => '1', 'ids' => [(string)$pgDraft, (string)$pgImp]]);
    $tf = http('GET', '/tag/pg/feed.xml', null, [], false)['body'];
    http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'tag', 'tag' => 'bulk-pg', 'confirm' => '1', 'ids' => [(string)$pgId]]);
    $tagged = has(http('GET', '/tags/bulk-pg', null, [], false)['body'], 'Postgres post');
    http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'delete', 'confirm' => '1', 'ids' => [(string)$pgDraft, (string)$pgImp]]);
    check('PostgreSQL: bulk publish (confirmation first), unpublish (out of the tag feed), add a tag, delete', $r['status'] === 200 && str_contains($r['body'], 'Publish 1 post now?')
        && $r2['status'] === 303 && $live && !str_contains($tf, 'pg-hidden') && !str_contains($tf, 'pg-imported') && $tagged
        && (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE id IN ($pgDraft, $pgImp)")->fetchColumn() === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM uploads WHERE post_id = $pgImp")->fetchColumn() === 0);
    // moderation settings, the blocklist, bulk approval, notifications, unsubscribing, the mail queue and HTTP caching on PostgreSQL
    $pgVisitor = static function (array $fields) use ($pdo): array {
        $pdo->exec('DELETE FROM rate_limits');
        $page = http('GET', '/posts/rss-still-matters', null, [], false);
        $cookie = '';
        foreach ($page['headers']['set-cookie'] ?? [] as $c) {
            if (str_starts_with($c, 'blog_visitor=')) {
                $cookie = explode(';', $c)[0];
            }
        }
        return http('POST', '/posts/rss-still-matters/comments', $fields + ['_token' => csrf($page['body'])], ['Cookie' => $cookie], false);
    };
    $pgStatus = static fn (string $body): string => (string)$pdo->query('SELECT status FROM comments WHERE body = ' . $pdo->quote($body))->fetchColumn();
    $r = http('POST', '/admin/comments/settings', ['_token' => $token, 'mode' => 'first', 'links' => '2', 'blocklist' => "casino\nCASINO"]);
    $pgVisitor(['author' => 'Pg newcomer', 'email' => 'pgnew@example.com', 'body' => 'Waiting on PostgreSQL.', 'notify' => '1']);
    $pgVisitor(['author' => 'Pg spam', 'body' => 'Casino on PostgreSQL.']);
    $pgVisitor(['author' => 'Pg newcomer', 'email' => 'PGNEW@example.com', 'body' => 'Second try on PostgreSQL.']);
    check('PostgreSQL: moderation settings ("first"), a new address waits, a blocked word is spam', $r['status'] === 303
        && has(http('GET', '/admin/comments/settings')['body'], 'name="mode" value="first" checked', "casino</textarea>")
        && $pgStatus('Waiting on PostgreSQL.') === 'pending' && $pgStatus('Casino on PostgreSQL.') === 'spam' && $pgStatus('Second try on PostgreSQL.') === 'pending'
        && str_contains(http('GET', '/admin/comments')['body'], 'held: first comment from this address'));
    $pgIds = array_map('strval', $pdo->query("SELECT id FROM comments WHERE status = 'pending' AND email ILIKE 'pgnew@example.com' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $pgMails = count(mails($mailLog));
    $r = http('POST', '/admin/comments/bulk', ['_token' => $token, 'action' => 'approve', 'ids' => $pgIds]);
    $r2 = http('POST', '/admin/comments/bulk', ['_token' => $token, 'action' => 'approve', 'ids' => $pgIds, 'confirm' => '1']);
    $m = array_slice(mails($mailLog), -1)[0] ?? ['to' => '', 'subject' => '', 'text' => ''];
    check('PostgreSQL: bulk approve (confirmation first); the commenter who asked is e-mailed once', $r['status'] === 200 && str_contains($r['body'], 'Approve 2 comments?')
        && $r2['status'] === 303 && $pgStatus('Waiting on PostgreSQL.') === 'approved' && $pgStatus('Second try on PostgreSQL.') === 'approved'
        && count(mails($mailLog)) === $pgMails + 1 && str_contains($m['to'], 'pgnew@example.com') && $m['subject'] === 'Your comment on “RSS still matters” is published (Test blog)', json_encode($m));
    $pgUnsub = preg_match('~/unsubscribe\?token=([^\s>"]+)~', $m['text'], $um) ? '/unsubscribe?token=' . $um[1] : '/unsubscribe';
    $r = http('POST', $pgUnsub, 'List-Unsubscribe=One-Click', ['Content-Type' => 'application/x-www-form-urlencoded'], false);
    $r2 = http('POST', $pgUnsub, 'List-Unsubscribe=One-Click', ['Content-Type' => 'application/x-www-form-urlencoded'], false);
    $r3 = http('POST', '/admin/notifications', ['_token' => $token, 'comments' => '1']);
    check('PostgreSQL: unsubscribe (twice: no error), notification settings', $r['status'] === 200 && $r2['status'] === 200
        && (int)$pdo->query("SELECT COUNT(*) FROM mail_unsubscribes WHERE email = 'pgnew@example.com' AND kind = 'approved'")->fetchColumn() === 1
        && $r3['status'] === 303 && has(http('GET', '/admin/notifications')['body'], 'name="comments" value="1" checked', 'name="moderation" value="1">'));
    $pdo->prepare('INSERT INTO mail_queue (message, attempts, available_at, created_at) VALUES (?, 0, 0, ?)')->execute([json_encode(['to' => [['queue@example.com', 'Queue']],
        'cc' => [], 'bcc' => [], 'from' => null, 'reply_to' => null, 'subject' => 'Queued on PostgreSQL', 'text' => 'From the queue.', 'html' => null, 'headers' => []]), gmdate('Y-m-d H:i:s')]);
    $pgMails = count(mails($mailLog));
    [$code, $out] = blog($bin, $pgEnv + ['MAIL_QUEUE' => 'database'], 'queue:work', '--once');
    check('PostgreSQL: queue:work delivers a queued message (log driver: an .eml file)', $code === 0 && str_contains($out, 'Sent 1, failed 0')
        && count(mails($mailLog)) === $pgMails + 1 && (array_slice(mails($mailLog), -1)[0]['subject'] ?? '') === 'Queued on PostgreSQL'
        && (int)$pdo->query('SELECT COUNT(*) FROM mail_queue WHERE sent_at IS NULL')->fetchColumn() === 0, $out);
    $f = http('GET', '/feed.xml', null, [], false);
    $f304 = http('GET', '/feed.xml', null, ['If-None-Match' => header_of($f, 'etag')], false)['status'];
    sleep(1);
    http('PATCH', '/api/posts/pg-post', json_encode(['title' => 'Postgres post, edited']), $auth);
    $f2 = http('GET', '/feed.xml', null, ['If-None-Match' => header_of($f, 'etag')], false);
    $sm = http('GET', '/sitemap.xml', null, [], false);
    check('PostgreSQL: feed and sitemap ETags, 304, a new document after a post changes', $f['status'] === 200 && $f304 === 304 && $f2['status'] === 200
        && str_contains($f2['body'], 'Postgres post, edited') && http('GET', '/sitemap.xml', null, ['If-None-Match' => header_of($sm, 'etag')], false)['status'] === 304);
    // translations, the calendar, schedule:run and the activity log on PostgreSQL
    $pgTr = $pdo->query("SELECT p.slug AS en, tr.slug AS uz FROM post_translations tr JOIN posts p ON p.id = tr.post_id WHERE tr.locale = 'uz' ORDER BY p.id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: ['en' => '-', 'uz' => '-'];
    $r = http('GET', "/uz/posts/{$pgTr['uz']}", null, [], false);
    check('PostgreSQL: the seeded Uzbek translation online, hreflang, /uz/feed.xml, sitemap alternates', $r['status'] === 200
        && has($r['body'], '<html lang="uz">', "hreflang=\"en\" href=\"http://127.0.0.1:$port/posts/{$pgTr['en']}\"")
        && http('GET', "/uz/posts/{$pgTr['en']}", null, [], false)['status'] === 301
        && str_contains(http('GET', '/uz/feed.xml', null, [], false)['body'], "/uz/posts/{$pgTr['uz']}</link>")
        && str_contains(http('GET', '/sitemap.xml', null, [], false)['body'], "<xhtml:link rel=\"alternate\" hreflang=\"uz\" href=\"http://127.0.0.1:$port/uz/posts/{$pgTr['uz']}\"/>"));
    check('PostgreSQL: search in the current language (ILIKE on the translations)', str_contains(http('GET', '/uz/search?q=FAYL', null, [], false)['body'], '<mark>fayl</mark>')
        && str_contains(http('GET', '/search?q=fayl', null, [], false)['body'], 'Nothing found'));
    $r = http('POST', "/admin/posts/$pgId", ['_token' => $token, 'title' => 'Postgres post, edited', 'slug' => 'pg-post', 'body' => 'Hi', 'tags' => 'pg, PG, Pg+', 'status' => 'published',
        'tr_uz_title' => 'Postgres maqolasi', 'tr_uz_body' => 'Salom PostgreSQL’dan.']);
    $r2 = http('GET', '/uz/posts/postgres-maqolasi', null, [], false);
    http('POST', "/admin/posts/$pgId", ['_token' => $token, 'title' => 'Postgres post, edited', 'slug' => 'pg-post', 'body' => 'Hi again', 'tags' => 'pg, PG, Pg+', 'status' => 'published',
        'tr_uz_title' => 'Postgres maqolasi', 'tr_uz_slug' => 'postgres-maqolasi', 'tr_uz_body' => 'Salom PostgreSQL’dan.']);
    check('PostgreSQL: a translation from the editor, outdated after the original changes', $r['status'] === 303 && $r2['status'] === 200
        && str_contains(http('GET', "/admin/posts/$pgId/edit")['body'], '<span class="badge tr-outdated">Translation outdated</span>'));
    $day = gmdate('Y-m-d', time() + 2 * 86400);
    $r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'PG calendar', 'body' => 'Later.', 'status' => 'scheduled', 'publish_at' => "{$day}T09:45"]);
    $pgCal = (int)$pdo->query("SELECT id FROM posts WHERE slug = 'pg-calendar'")->fetchColumn();
    $moveTo = gmdate('Y-m-d', time() + 4 * 86400);
    $r = http('POST', '/admin/calendar/reschedule', ['post' => (string)$pgCal, 'date' => $moveTo], ['Accept' => 'application/json', 'X-CSRF-Token' => $token]);
    check('PostgreSQL: the calendar shows the post, drag and drop reschedules it', str_contains(http('GET', "/admin/calendar?date=$day")['body'], "data-post=\"$pgCal\"")
        && $r['status'] === 200 && (string)$pdo->query("SELECT publish_at FROM posts WHERE id = $pgCal")->fetchColumn() === "$moveTo 09:45:00", $r['body']);
    $pdo->exec("UPDATE posts SET publish_at = '" . gmdate('Y-m-d H:i:s', time() - 30) . "' WHERE id = $pgCal");
    [$code, $out] = blog($bin, $pgEnv, 'schedule:run');
    [$code2, $out2] = blog($bin, $pgEnv, 'schedule:run');
    check('PostgreSQL: schedule:run publishes the due post once', $code === 0 && str_contains($out, 'Scheduled posts published: 1;') && $code2 === 0 && str_contains($out2, 'Scheduled posts published: 0;')
        && http('GET', '/posts/pg-calendar', null, [], false)['status'] === 200, $out . $out2);
    http('POST', '/admin/settings', ['_token' => $token, 'timezone' => 'America/New_York', 'retention' => '7']);
    $pdo->exec("INSERT INTO activity_log (actor, action, summary, created_at) VALUES ('cli', 'post.updated', 'PG ancient', '2020-01-01 00:00:00')");
    $r = http('GET', '/admin/activity?action=post');
    $csv = http('GET', '/admin/activity.csv?q=postgres');
    [$code, $out] = blog($bin, $pgEnv, 'activity:prune');
    check('PostgreSQL: activity log page (filters), CSV, settings (time zone, retention), prune', $r['status'] === 200 && has($r['body'], 'act post-rescheduled', 'act post-published', 'America/New_York')
        && $csv['status'] === 200 && str_contains($csv['body'], 'post.translation_saved') && $code === 0 && str_contains($out, 'Pruned 1 activity log entries older than 7 days.')
        && (int)$pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'settings.updated'")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'login.succeeded'")->fetchColumn() >= 1, $out . substr($csv['body'], 0, 300));
    check('PostgreSQL: server log clean', !preg_match('/Warning|Fatal|Error:/', (string)file_get_contents("$tmp/pg.log")), (string)file_get_contents("$tmp/pg.log"));
    proc_terminate($server);
    proc_close($server);
    $server = null;
    $pdo->exec('DROP TABLE IF EXISTS activity_log, post_translations, mail_queue, mail_unsubscribes, settings, post_slugs, uploads, drafts, recovery_codes, post_tag, tags, comments, sessions, rate_limits, posts, users, migrations CASCADE');
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
