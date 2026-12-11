<?php

declare(strict_types=1);

/**
 * End-to-end test of examples/blog: builds the binary, migrates and seeds a temporary SQLite database, starts the
 * server on a free port and checks the site (comments and their moderation, search, the RSS and Atom feeds), the
 * admin (image uploads, autosave, two-factor authentication), the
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
    'COMMENT_MODERATION' => '1',
    'MAIL_DRIVER' => 'log', // comment notifications: storage/logs/mail.log in the working directory
    'MAIL_FROM' => 'Test blog <blog@example.com>',
];
@mkdir("$tmp/storage", 0777, true);

// ---- command line
[$code, $out] = blog($bin, $env, 'help');
check('blog help', $code === 0 && has($out, 'serve', 'migrate', 'seed', 'user:create'));
[$code, $out] = blog($bin, $env, 'frobnicate');
check('unknown command: exit 1', $code === 1 && has($out, 'Unknown command'));
[$code, $out] = blog($bin, $env, 'migrate');
check('migrate', $code === 0 && has($out, '001_create_users', '005_posts_full_text_search', '006_create_uploads', '007_create_drafts', '008_two_factor_auth',
    '009_encrypt_totp_secrets', '010_upload_variants', '011_comment_moderation') && !str_contains($out, 'warning'), $out);
$fts = str_contains($out, 'FTS5');
[$code, $out] = blog($bin, $env, 'migrate');
check('migrate again: nothing to do', $code === 0 && has($out, 'Nothing to migrate'), $out);
[$code, $out] = blog($bin, $env, 'migrate:status');
check('migrate:status', $code === 0 && !str_contains($out, 'pending') && substr_count($out, "\n") === 11, $out);
[$code, $out] = blog($bin, $env, 'seed');
check('seed', $code === 0 && has($out, 'Seeded 13 posts', $adminEmail) && !str_contains($out, $adminPassword), $out);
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
 * The messages of the mail log (MAIL_DRIVER=log): to, the decoded subject, the headers and the decoded text.
 * @return list<array{to: string, subject: string, headers: string, text: string}>
 */
function mails(string $log): array
{
    $out = [];
    foreach (preg_split('/^\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\] mail to /m', (string)@file_get_contents($log), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
        [$to, $mime] = explode("\n", $entry, 2) + [1 => ''];
        [$headers, $body] = explode("\r\n\r\n", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $mime)), 2) + [1 => ''];
        $headers = str_replace("\r\n", "\n", $headers);
        $subject = preg_match('/^Subject: (.*)$/m', $headers, $sm) ? iconv_mime_decode($sm[1], 0, 'UTF-8') : '';
        $out[] = ['to' => $to, 'subject' => (string)$subject, 'headers' => $headers,
            'text' => str_contains($headers, 'base64') ? (string)base64_decode(str_replace(["\r", "\n"], '', $body)) : $body];
    }
    return $out;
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
$mailLog = "$tmp/storage/logs/mail.log";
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
    return preg_match('~<li id="comment-(\d+)">\s*<p class="who">\s*<strong>' . preg_quote($author, '~') . '~', $html, $m) ? (int)$m[1] : 0;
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
check('API list: post fields', array_keys($j['data'][0] ?? []) === ['id', 'slug', 'title', 'excerpt', 'published', 'published_at', 'updated_at',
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
    $pdo->exec('DROP TABLE IF EXISTS uploads, drafts, recovery_codes, post_tag, tags, comments, sessions, rate_limits, posts, users, migrations CASCADE');
    $pgEnv = ['DATABASE_URL' => $pg, 'COMMENT_MODERATION' => '0'] + $env;
    [$code, $out] = blog($bin, $pgEnv, 'migrate');
    check('PostgreSQL: migrate', $code === 0 && has($out, '005_posts_full_text_search', 'LIKE'), $out);
    [$code, $out] = blog($bin, $pgEnv, 'seed');
    check('PostgreSQL: seed', $code === 0 && has($out, 'Seeded 13 posts'), $out);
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
    $r = http('POST', '/api/posts', '{"title": "PG API", "body": "x", "tags": ["pg"]}', $auth);
    check('PostgreSQL: API create', $r['status'] === 201, $r['body']);
    check('PostgreSQL: server log clean', !preg_match('/Warning|Fatal|Error:/', (string)file_get_contents("$tmp/pg.log")), (string)file_get_contents("$tmp/pg.log"));
    proc_terminate($server);
    proc_close($server);
    $server = null;
    $pdo->exec('DROP TABLE IF EXISTS uploads, drafts, recovery_codes, post_tag, tags, comments, sessions, rate_limits, posts, users, migrations CASCADE');
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
