<?php

declare(strict_types=1);

/**
 * End-to-end test of examples/blog: builds the binary, migrates and seeds a temporary SQLite database, starts the
 * server on a free port and checks the site, the admin, the API, the RSS feed and the health check over HTTP.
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

/** runs the blog binary with $env added to the environment: [exit code, output] */
function blog(string $bin, array $env, string ...$args): array
{
    $p = proc_open([$bin, ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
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
$env = [
    'DATABASE_URL' => "sqlite:$tmp/blog.db",
    'ADMIN_EMAIL' => $adminEmail,
    'ADMIN_PASSWORD' => $adminPassword,
    'API_TOKEN' => $apiToken,
    'COMMENT_LIMIT' => '3/60',
    'POSTS_PER_PAGE' => '5',
    'LOG_REQUESTS' => '0',
    'BLOG_TITLE' => 'Test blog',
];

// ---- command line
[$code, $out] = blog($bin, $env, 'help');
check('blog help', $code === 0 && has($out, 'serve', 'migrate', 'seed', 'user:create'));
[$code, $out] = blog($bin, $env, 'frobnicate');
check('unknown command: exit 1', $code === 1 && has($out, 'Unknown command'));
[$code, $out] = blog($bin, $env, 'migrate');
check('migrate', $code === 0 && has($out, '001_create_users', '005_posts_full_text_search'), $out);
$fts = str_contains($out, 'FTS5');
[$code, $out] = blog($bin, $env, 'migrate');
check('migrate again: nothing to do', $code === 0 && has($out, 'Nothing to migrate'), $out);
[$code, $out] = blog($bin, $env, 'migrate:status');
check('migrate:status', $code === 0 && !str_contains($out, 'pending') && substr_count($out, "\n") === 5, $out);
[$code, $out] = blog($bin, $env, 'seed');
check('seed', $code === 0 && has($out, 'Seeded 13 posts', $adminEmail) && !str_contains($out, $adminPassword), $out);
[$code, $out] = blog($bin, $env, 'seed');
check('seed again: nothing seeded', $code === 0 && has($out, 'already has posts'), $out);
[$code, $out] = blog($bin, $env + ['BLOG_PASSWORD' => 'short'], 'user:create', 'x@example.com');
check('user:create: password too short', $code === 1 && has($out, 'at least 8'), $out);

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
check('post page: comments and the form', has($r['body'], 'Ravi', '<em>Italic</em>', 'name="author"', 'name="website"'));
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
check('search: every word must match', $r['status'] === 200 && has($r['body'], '1 result for', 'Full-text search with SQLite FTS5'));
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

// ---- comments: validation, escaping, rate limit
$post = '/posts/rss-still-matters';
$r = http('POST', "$post/comments", ['author' => '', 'email' => 'not-an-email', 'body' => 'A comment that must be kept']);
check('comment: invalid -> 422 with messages, input kept', $r['status'] === 422 && has($r['body'], 'Name is required.',
    'E-mail is not a valid e-mail address.', 'A comment that must be kept', 'aria-invalid="true"'));
$r = http('POST', "$post/comments", ['author' => 'Al', 'body' => 'x']);
check('comment: too short -> 422', $r['status'] === 422 && has($r['body'], 'Comment needs at least 2 characters.'));
check('comment: no session needed', $jar === []);
$r = http('POST', "$post/comments", ['author' => 'Mallory <script>', 'body' => "Hello <script>alert(1)</script> **there** [x](javascript:alert(1))"]);
$location = header_of($r, 'location');
check('comment: stored -> 303 to the comment', $r['status'] === 303 && preg_match('~^/posts/rss-still-matters#comment-\d+$~', $location) === 1, json_encode($r));
$r = http('GET', $post);
check('comment: shown, HTML escaped, unsafe link removed', has($r['body'], 'Mallory &lt;script&gt;', 'Hello &lt;script&gt;alert(1)&lt;/script&gt;',
    '<strong>there</strong>', '<a href="#">x</a>') && !str_contains($r['body'], '<script>alert'));
$r = http('POST', "$post/comments", ['author' => 'Bot', 'body' => 'spam spam', 'website' => 'http://spam.example']);
check('comment: honeypot filled -> dropped quietly', $r['status'] === 303 && !str_contains(http('GET', $post)['body'], 'spam spam'));
http('POST', "$post/comments", ['author' => 'Second', 'body' => 'Second comment']);
$r = http('POST', "$post/comments", ['author' => 'Third', 'body' => 'Third comment']);
check('comment: 3 valid comments a minute allowed (failed validation does not count)', $r['status'] === 303);
$r = http('POST', "$post/comments", ['author' => 'Fourth', 'body' => 'Fourth comment']);
check('comment: 4th within the minute -> 429 with Retry-After', $r['status'] === 429 && (int)header_of($r, 'retry-after') > 0
    && has($r['body'], 'You are commenting too fast', 'Fourth comment'));
$r = http('POST', '/posts/no-such-post/comments', ['author' => 'Al', 'body' => 'Hello']);
check('comment on a missing post: 404', $r['status'] === 404);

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
$token = csrf($r['body']);
check('admin: CSRF token rotated at login', $token !== '' && $token !== csrf(http('GET', '/login', null, [], false)['body']));
$r = http('GET', '/posts/ideas-for-the-next-posts');
check('draft: visible to the admin', $r['status'] === 200 && has($r['body'], 'badge draft'));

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
$new = json_encode(['title' => 'Posted via the API', 'body' => "From **curl**.", 'tags' => ['api', 'automation'], 'published' => true]);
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
$r = http('PUT', '/api/posts/posted-via-the-api', '{"title": "Updated via the API", "published": false}', $auth);
$j = json_decode($r['body'], true)['data'] ?? [];
check('API update (partial)', $r['status'] === 200 && $j['title'] === 'Updated via the API' && $j['published'] === false && $j['tags'] === ['api', 'automation']
    && $j['slug'] === 'posted-via-the-api');
$r = http('PATCH', '/api/posts/posted-via-the-api', '{"published": true}', $auth);
check('API PATCH', $r['status'] === 200 && (json_decode($r['body'], true)['data']['published'] ?? null) === true);
$r = http('DELETE', '/api/posts/posted-via-the-api', null, ['Authorization' => "Bearer $apiToken"]);
check('API delete -> 204', $r['status'] === 204 && http('GET', '/api/posts/posted-via-the-api')['status'] === 404);
$r = http('OPTIONS', '/api/posts', null, ['Origin' => 'https://example.com', 'Access-Control-Request-Method' => 'POST']);
check('API CORS preflight', $r['status'] === 204 && has(header_of($r, 'access-control-allow-headers'), 'Authorization'));
$r = http('GET', '/api/nope');
check('API unknown route: 404 JSON', $r['status'] === 404 && json_decode($r['body'], true) !== null);

// ---- RSS
$r = http('GET', '/feed.xml');
$xml = @simplexml_load_string($r['body']);
check('RSS: valid RSS 2.0 with the published posts', $r['status'] === 200 && str_starts_with(header_of($r, 'content-type'), 'application/rss+xml')
    && $xml !== false && (string)$xml['version'] === '2.0' && count($xml->channel->item) === 12
    && (string)$xml->channel->title === 'Test blog', substr($r['body'], 0, 400));
$titles = $xml !== false ? array_map('strval', iterator_to_array($xml->channel->xpath('item/title'), false)) : [];
check('RSS: newest first, no drafts, absolute links, HTML description', ($titles[0] ?? '') === 'One binary, zero dependencies'
    && !in_array('Ideas for the next posts', $titles, true) && str_starts_with((string)($xml->channel->item[0]->link ?? ''), "http://127.0.0.1:$port/posts/")
    && str_contains((string)($xml->channel->item[0]->description ?? ''), '<strong>single native binary</strong>'));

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

// ---- PostgreSQL (optional)
if (($pg = $opt('pgsql')) !== null) {
    $u = parse_url($pg);
    $pdo = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'], $u['port'] ?? 5432, ltrim($u['path'], '/')), $u['user'] ?? null, $u['pass'] ?? null);
    $pdo->exec('DROP TABLE IF EXISTS post_tag, tags, comments, sessions, rate_limits, posts, users, migrations CASCADE');
    $pgEnv = ['DATABASE_URL' => $pg] + $env;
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
    check('PostgreSQL: search (ILIKE)', has($r['body'], 'One binary, zero dependencies'));
    $r = http('POST', '/posts/rss-still-matters/comments', ['author' => 'Pat', 'body' => 'From PostgreSQL']);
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
    $pdo->exec('DROP TABLE IF EXISTS post_tag, tags, comments, sessions, rate_limits, posts, users, migrations CASCADE');
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
