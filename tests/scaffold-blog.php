<?php

declare(strict_types=1);

/**
 * `phpn new blog <dir>` end to end: scaffolds the starter blog (templates/blog/) into a temporary directory,
 * builds it with `phpn build`, starts the binary on a free port and checks the pages, the login, creating / editing /
 * deleting a post and the language switch over HTTP; runs the project's `phpn test`; then applies the steps of
 * docs/tutorials/first-blog.md ("add tags", "add a page") exactly as the tutorial shows them, rebuilds, and checks
 * the migration, the new field and the new page on the same database. Also the application key: .env with a new
 * APP_KEY, the signed session cookie, and no start in production without the key.
 *
 *   php tests/scaffold-blog.php              # about a minute (three builds)
 *   php tests/scaffold-blog.php --docker     # also `docker build` the generated Dockerfile and check the container
 *                                            # (needs a Docker engine; phpn comes from this checkout)
 *   PHPN_KEEP_TMP=1 php tests/scaffold-blog.php   # keep the generated project
 */

$root = dirname(__DIR__);
$phpn = $root . '/bin/phpn';
$args = array_slice($argv, 1);
$tmp = sys_get_temp_dir() . '/phpn-scaffold-blog-' . getmypid();
@mkdir($tmp, 0777, true);
$server = null;
$containers = [];
register_shutdown_function(static function () use ($tmp, &$server, &$containers): void {
    stopServer();
    foreach ($containers as $c) {
        exec('docker rm -f ' . escapeshellarg($c) . ' > /dev/null 2>&1');
        exec('docker volume rm -f ' . escapeshellarg("$c-data") . ' > /dev/null 2>&1');
    }
    if (!getenv('PHPN_KEEP_TMP')) {
        exec('rm -rf ' . escapeshellarg($tmp));
    } else {
        echo "kept: $tmp\n";
    }
});

$pass = $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . substr($detail, 0, 1500)) . "\n";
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

/** runs a command in $cwd: [exit code, stdout + stderr] */
function run(array $cmd, string $cwd, array $env = []): array
{
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env + getenv());
    $out = stream_get_contents($pipes[1]);
    return [proc_close($p), $out];
}

function phpn(string $cwd, string ...$args): array
{
    global $phpn;
    return run([PHP_BINARY, $phpn, ...$args], $cwd);
}

function freePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($probe, false);
    fclose($probe);
    return (int)substr($name, strrpos($name, ':') + 1);
}

/** starts the blog binary (serve) on a free port; returns its log once it listens, or null */
function startServer(string $bin, string $cwd, array $env): ?string
{
    global $server, $port, $tmp;
    stopServer();
    $port = freePort();
    $log = "$tmp/server-" . uniqid() . '.log';
    $server = proc_open([$bin], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
        $pipes, $cwd, $env + ['PORT' => (string)$port, 'LOG_REQUESTS' => '0'] + getenv());
    for ($i = 0; $i < 200; $i++) {
        usleep(50000);
        $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2);
        if ($c) {
            fclose($c);
            return (string)file_get_contents($log);
        }
    }
    echo (string)@file_get_contents($log);
    return null;
}

function stopServer(): void
{
    global $server;
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $server = null;
}

/** @var array<string, string> $jar cookies */
$jar = [];

/**
 * One HTTP request. $body: array (form fields) or null.
 * @return array{status: int, headers: array<string, list<string>>, body: string}
 */
function http(string $method, string $path, ?array $body = null, array $headers = []): array
{
    global $port, $jar;
    $data = $body !== null ? http_build_query($body) : null;
    $headers += ['Host' => "127.0.0.1:$port", 'Connection' => 'close', 'Accept-Language' => 'en'];
    if ($data !== null) {
        $headers += ['Content-Type' => 'application/x-www-form-urlencoded', 'Content-Length' => (string)strlen($data)];
    }
    if ($jar) {
        $headers['Cookie'] = implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($jar), $jar));
    }
    $req = "$method $path HTTP/1.1\r\n";
    foreach ($headers as $k => $v) {
        $req .= "$k: $v\r\n";
    }
    $s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
    stream_set_timeout($s, 10);
    fwrite($s, $req . "\r\n" . ($data ?? ''));
    $raw = (string)stream_get_contents($s);
    fclose($s);
    [$head, $content] = explode("\r\n\r\n", $raw, 2) + [1 => ''];
    $lines = explode("\r\n", $head);
    $h = [];
    foreach (array_slice($lines, 1) as $l) {
        [$k, $v] = array_map('trim', explode(':', $l, 2)) + [1 => ''];
        $h[strtolower($k)][] = $v;
    }
    foreach ($h['set-cookie'] ?? [] as $c) {
        [$k, $v] = explode('=', explode(';', $c)[0], 2);
        if ($v === '' || str_contains($c, 'Max-Age=0')) {
            unset($jar[$k]);
        } else {
            $jar[$k] = $v;
        }
    }
    return ['status' => (int)(explode(' ', $lines[0])[1] ?? 0), 'headers' => $h, 'body' => $content];
}

function location(array $r): string
{
    return $r['headers']['location'][0] ?? '';
}

function csrf(string $html): string
{
    return preg_match('/name="_token" value="([0-9a-f]{64})"/', $html, $m) ? $m[1] : '';
}

/**
 * The tutorial's code changes (docs/tutorials/first-blog.md): [file, text to find, text to insert, where: before /
 * after / new]. The inserted text is what the tutorial shows; check that the tutorial still shows it.
 */
const TUTORIAL_TAGS = [
    ['src/Migrator.php', "            ),\n        ];", "            '006_add_tags_to_posts' => static fn (Database \$db) => \$db->pdo->exec(\n                \"ALTER TABLE posts ADD COLUMN tags VARCHAR(200) NOT NULL DEFAULT ''\"\n            ),\n", 'before-last-line'],
    ['src/Post.php', "        public string \$updatedAt,\n", "        public string \$tags = '',\n", 'after'],
    ['src/Post.php', "            updatedAt: (string)\$row['updated_at'],\n", "            tags: (string)\$row['tags'],\n", 'after'],
    ['src/Post.php', "    /** the first \$length characters", "    /** \"php, docker\" -> ['php', 'docker'] */\n    public function tagList(): array\n    {\n        return array_values(array_filter(array_map('trim', explode(',', \$this->tags))));\n    }\n\n", 'before'],
    ['src/Posts.php', "        'body' => 'required|max:50000',\n", "        'tags' => 'max:200',\n", 'after'],
    ['templates/admin/form.php', "  <label><?= t('field.body') ?>", "  <label><?= t('field.tags') ?>\n    <input name=\"tags\" value=\"<?= \$this->e(\$values['tags']) ?>\" placeholder=\"php, docker\"<?= \$invalid('tags') ?>>\n    <?= \$error('tags') ?>\n  </label>\n", 'before'],
    ['templates/post.php', "  </div>\n</article>", "  <ul class=\"tags\">\n    <?php foreach (\$post->tagList() as \$tag): ?>\n      <li class=\"tag\">#<?= \$this->e(\$tag) ?></li>\n    <?php endforeach ?>\n  </ul>\n", 'before-last-line'],
    ['lang/en.json', "    \"body\": \"Text\"", ",\n    \"tags\": \"Tags\"", 'after'],
    ['lang/uz.json', "    \"body\": \"Matn\"", ",\n    \"tags\": \"Teglar\"", 'after'],
];

const TUTORIAL_PAGE = [
    ['templates/about.php', '', "<?php\n/** @var App\\View \$this */\n?>\n<article class=\"post\">\n  <h1><?= t('about.title') ?></h1>\n  <div class=\"prose\"><?= \$this->paragraphs(t('about.body')) ?></div>\n</article>\n", 'new'],
    ['src/Http/SiteController.php', "    public function asset(", "    public function about(Context \$c): Response\n    {\n        return \$this->view->page(\$c, 'about', ['title' => t('about.title')]);\n    }\n\n", 'before'],
    ['src/Http/App.php', "        \$r->get('/posts/{slug}', \$site->show(...));\n", "        \$r->get('/about', \$site->about(...));\n", 'after'],
    ['templates/layout.php', "><?= t('nav.home') ?></a>\n", "      <a href=\"/about\"<?= \$path === '/about' ? ' aria-current=\"page\"' : '' ?>><?= t('about.title') ?></a>\n", 'after'],
    ['lang/en.json', "  \"post\": {", "  \"about\": {\n    \"title\": \"About\",\n    \"body\": \"This blog is written in PHP and compiled into one native binary.\"\n  },\n", 'before'],
    ['lang/uz.json', "  \"post\": {", "  \"about\": {\n    \"title\": \"Blog haqida\",\n    \"body\": \"Bu blog PHP’da yozilgan va bitta native dasturga kompilyatsiya qilingan.\"\n  },\n", 'before'],
];

/** applies TUTORIAL_* edits to the project in $dir; returns the problems ([] = all applied) */
function applyEdits(string $dir, array $edits, string $doc): array
{
    $problems = [];
    foreach ($edits as [$file, $find, $insert, $where]) {
        $path = "$dir/$file";
        foreach (explode("\n", $insert) as $line) {
            if (trim($line) !== '' && trim($line) !== ',' && !str_contains($doc, rtrim($line))) {
                $problems[] = "the tutorial does not show this line of $file: " . trim($line);
            }
        }
        if ($where === 'new') {
            file_put_contents($path, $insert);
            continue;
        }
        $src = (string)@file_get_contents($path);
        if (substr_count($src, $find) !== 1) {
            $problems[] = "$file: expected exactly one \"" . strtok($find, "\n") . '"';
            continue;
        }
        $at = strpos($src, $find);
        $pos = match ($where) {
            'before' => $at,
            'after' => $at + strlen($find),
            'before-last-line' => $at + strrpos($find, "\n") + 1,
        };
        file_put_contents($path, substr($src, 0, $pos) . $insert . substr($src, $pos));
    }
    return $problems;
}

$doc = (string)file_get_contents("$root/docs/tutorials/first-blog.md");

// ---- phpn new --help, errors
[$code, $out] = phpn($tmp, 'new', '--help');
check('phpn new --help lists "phpn new blog <dir>" and its options', $code === 0 && has($out, 'phpn new blog <dir>', '--no-docker', '--name', '--lang en,uz'), $out);
[$code, $out] = phpn($tmp, 'new', 'blog', 'bad-lang', '--lang', 'en,fr');
check('--lang with a language the starter has no texts for: an error', $code !== 0 && has($out, '--lang') && !is_dir("$tmp/bad-lang"), $out);

// ---- variant: --no-docker --lang uz --name
[$code, $out] = phpn($tmp, 'new', 'blog', 'uzblog', '--no-docker', '--lang', 'uz', '--name', "Ali's \"notes\"");
check('new blog --no-docker --lang uz --name: no Dockerfile, only lang/uz.json',
    $code === 0 && !file_exists("$tmp/uzblog/Dockerfile") && !file_exists("$tmp/uzblog/.dockerignore")
    && is_file("$tmp/uzblog/lang/uz.json") && !file_exists("$tmp/uzblog/lang/en.json") && !str_contains($out, 'docker build'), $out);
$config = (string)@file_get_contents("$tmp/uzblog/src/Config.php");
check('--name: the title, escaped, in Config.php / phpn.json / README', has($config, "title = 'Ali\\'s \"notes\"'")
    && json_decode((string)file_get_contents("$tmp/uzblog/phpn.json"), true)['description'] === "Ali's \"notes\": a blog in one native binary"
    && has((string)file_get_contents("$tmp/uzblog/README.md"), "# Ali's \"notes\""), $config);
check('--lang uz: the default language', has((string)file_get_contents("$tmp/uzblog/src/Http/App.php"), "DEFAULT_LOCALE = 'uz'"));
$left = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$tmp/uzblog", FilesystemIterator::SKIP_DOTS)) as $f) {
    if (preg_match('/__APP_[A-Z_]+__/', (string)file_get_contents($f->getPathname()), $m)) {
        $left[] = $f->getPathname() . ": $m[0]";
    }
}
check('no placeholders left', !$left, implode("\n", $left));

// ---- the default project
[$code, $out] = phpn($tmp, 'new', 'blog', 'myblog');
$dir = "$tmp/myblog";
check('phpn new blog myblog', $code === 0 && has($out, 'Blog created: myblog', 'src/Http/App.php', 'templates/layout.php', 'lang/uz.json',
    'Dockerfile', 'tests/BlogTest.php', 'Next steps:', 'phpn build', './myblog', 'docs/tutorials/first-blog.md'), $out);
check('the output matches the tutorial', has($doc, ...array_map('rtrim', array_filter(explode("\n", $out), fn ($l) => trim($l) !== ''))), $out);
$envFile = (string)@file_get_contents("$dir/.env");
$uzEnv = (string)@file_get_contents("$tmp/uzblog/.env");
check('.env with a new APP_KEY (owner-only), ignored by git', preg_match('~^APP_KEY=(base64:[A-Za-z0-9+/]{43}=)$~m', $envFile, $km) === 1
    && strlen(base64_decode(substr($km[1], 7))) === 32 && (fileperms("$dir/.env") & 0777) === 0600
    && preg_match('~^\.env$~m', (string)file_get_contents("$dir/.gitignore")) === 1 && preg_match('~^\.env$~m', (string)file_get_contents("$dir/.dockerignore")) === 1
    && preg_match('~^APP_KEY=$~m', (string)file_get_contents("$dir/.env.example")) === 1, $envFile);
check('every project gets its own key', preg_match('~^APP_KEY=(\S+)$~m', $uzEnv, $um) === 1 && $um[1] !== ($km[1] ?? ''), $uzEnv);
[$code, $out] = phpn($tmp, 'new', 'blog', 'myblog');
check('a second time: not empty, refused', $code !== 0 && has($out, 'not empty'), $out);

$t = microtime(true);
[$code, $out] = phpn($dir, 'build');
check(sprintf('phpn build (%.0f s) -> ./myblog', microtime(true) - $t), $code === 0 && is_file("$dir/myblog"), $out);
if (!is_file("$dir/myblog")) {
    exit(1);
}
[$code, $out] = run(["$dir/myblog", 'help'], $dir);
check('./myblog help', $code === 0 && has($out, 'serve', 'migrate', 'user:create', 'schedule:run', 'health'), $out);

// a directory whose .env has no key (proc_open drops empty variables, and without a .env here the binary would read
// the project's): production refuses to start, before it touches the database
@mkdir("$tmp/nokey");
file_put_contents("$tmp/nokey/.env", "APP_ENV=production\n");
[$code, $out] = run(["$dir/myblog", 'serve', '--port', '1'], "$tmp/nokey");
check('APP_ENV=production without APP_KEY: refuses to start', $code === 1 && has($out, 'APP_KEY is not set (APP_ENV=production)') && !is_file("$tmp/nokey/blog.db"), $out);
[$code, $out] = run(["$dir/myblog", 'key:generate', '--show'], $dir);
check('./myblog key:generate --show', $code === 0 && preg_match('~^base64:[A-Za-z0-9+/]{43}=$~', trim($out)) === 1 && trim($out) !== ($km[1] ?? ''), $out);
$log = startServer("$dir/myblog", $dir, ['ADMIN_PASSWORD' => '']);
check('./myblog: migrates, creates the admin (generated password), listens', $log !== null
    && has($log, 'Migrated: 001_create_users, 002_create_posts, 003_create_sessions, 004_post_status_and_schedule, 005_post_views', 'Admin account: admin@example.com / password: ', 'Listening on http://127.0.0.1:'), (string)$log);
$password = preg_match('/password: (\S+)/', (string)$log, $m) ? $m[1] : '';

$r = http('GET', '/');
check('home: the welcome post, language switch, no cookie', $r['status'] === 200 && has($r['body'], 'Hello, world', 'href="/posts/hello-world"', '?lang=uz', 'Myblog')
    && !isset($r['headers']['set-cookie']));
check('home: security headers', has($r['headers']['content-security-policy'][0] ?? '', "default-src 'self'") && ($r['headers']['x-frame-options'][0] ?? '') === 'DENY');
$r = http('GET', '/posts/hello-world');
check('post page', $r['status'] === 200 && has($r['body'], '<h1>Hello, world', '<title>Hello, world · Myblog</title>', '<p>This is the first post'));
$r = http('GET', '/assets/style.css?v=1');
check('CSS from the binary', $r['status'] === 200 && str_starts_with($r['headers']['content-type'][0] ?? '', 'text/css') && has($r['body'], '--accent'));
$r = http('GET', '/health');
check('/health', $r['status'] === 200 && has($r['body'], '"status":"ok"'));
$r = http('GET', '/posts/nope');
check('unknown post: 404 page', $r['status'] === 404 && has($r['body'], 'does not exist'));
$r = http('GET', '/', null, ['Accept-Language' => 'uz-UZ,uz;q=0.9']);
check('Accept-Language: uz -> the Uzbek texts', $r['status'] === 200 && has($r['body'], '<html lang="uz">', 'Bosh sahifa'));
$r = http('GET', '/?lang=uz');
check('?lang=uz: remembered in a cookie', ($jar['lang'] ?? '') === 'uz' && http('GET', '/')['body'] !== '' && has(http('GET', '/')['body'], '<html lang="uz">'));
$jar = [];

$r = http('GET', '/admin');
check('/admin without login -> /login', $r['status'] === 303 && location($r) === '/login');
$r = http('GET', '/login');
$token = csrf($r['body']);
check('login form with a CSRF token and a session cookie', $r['status'] === 200 && $token !== '' && isset($jar['session']));
$r = http('POST', '/login', ['_token' => $token, 'email' => 'admin@example.com', 'password' => 'wrong-password']);
check('wrong password: 422', $r['status'] === 422 && has($r['body'], 'Wrong e-mail or password'));
$r = http('POST', '/login', ['email' => 'admin@example.com', 'password' => $password]);
check('login without the CSRF token: 419', $r['status'] === 419);
$r = http('POST', '/login', ['_token' => $token, 'email' => 'admin@example.com', 'password' => $password]);
check('login -> /admin', $r['status'] === 303 && location($r) === '/admin', $r['body']);
$signed = $jar['session'] ?? '';
check('the session cookie is signed with APP_KEY', preg_match('~^[a-f0-9]{64}\.[A-Za-z0-9_-]{43}$~', $signed) === 1, $signed);
$jar['session'] = substr($signed, 0, 65) . strrev(substr($signed, 65));
$tampered = http('GET', '/admin')['status'];
$jar['session'] = substr($signed, 0, 64);
$bare = http('GET', '/admin')['status'];
$jar['session'] = $signed;
check('a wrong signature or the bare token: not signed in', $tampered === 303 && $bare === 303, "$tampered $bare");
$r = http('GET', '/admin');
$token = csrf($r['body']);
check('admin: the posts table, welcome flash', $r['status'] === 200 && has($r['body'], 'Welcome back, Admin!', 'Hello, world', 'href="/admin/posts/new"') && $token !== '');

$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => '', 'body' => '']);
check('create: validation errors (422)', $r['status'] === 422 && has($r['body'], 'Title is required.', 'Text is required.', 'aria-invalid="true"'));
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Second post', 'body' => "Line one.\n\nLine <two>.", 'published' => '1']);
check('create a post -> /admin', $r['status'] === 303 && location($r) === '/admin');
$r = http('GET', '/admin');
check('admin: "saved" flash, the new post', has($r['body'], '“Second post” saved.', 'href="/posts/second-post"'));
preg_match('#/admin/posts/(\d+)/edit">Second post#', $r['body'], $m);
$id = $m[1] ?? '0';
$r = http('GET', '/');
check('home lists the new post', has($r['body'], 'Second post'));
$r = http('GET', '/posts/second-post');
check('new post page: paragraphs, escaped', has($r['body'], '<p>Line one.</p>', '<p>Line &lt;two&gt;.</p>'));
check('layout: RSS and Atom feeds announced', has($r['body'], '<link rel="alternate" type="application/rss+xml"', 'href="/feed.xml"',
    '<link rel="alternate" type="application/atom+xml"', 'href="/atom.xml"'));
check('post page: description, canonical link, Open Graph, indexed', has($r['body'], '<meta name="description" content="Line one. Line &lt;two&gt;.">',
    "<link rel=\"canonical\" href=\"http://127.0.0.1:$port/posts/second-post\">", '<meta property="og:type" content="article">',
    '<meta property="og:title" content="Second post">', '<meta name="twitter:card" content="summary">') && !str_contains($r['body'], 'noindex'));
check('admin pages: noindex', str_contains(http('GET', '/admin')['body'], '<meta name="robots" content="noindex, nofollow">'));
$r = http('GET', '/robots.txt');
check('/robots.txt: /admin disallowed, the sitemap named', $r['status'] === 200 && has($r['body'], "Disallow: /admin\n", "Sitemap: http://127.0.0.1:$port/sitemap.xml"));
$r = http('GET', '/sitemap.xml');
$prev = libxml_use_internal_errors(true);
$smDoc = new DOMDocument();
$smOk = $smDoc->loadXML($r['body'], LIBXML_NONET) && !libxml_get_errors();
libxml_clear_errors();
libxml_use_internal_errors($prev);
$locs = $smOk ? array_map(static fn ($n) => $n->textContent, iterator_to_array($smDoc->getElementsByTagName('loc'))) : [];
check('/sitemap.xml: well-formed, the home page and the posts with <lastmod>', $r['status'] === 200 && $smOk
    && $smDoc->documentElement->namespaceURI === 'http://www.sitemaps.org/schemas/sitemap/0.9'
    && $locs === ["http://127.0.0.1:$port/", "http://127.0.0.1:$port/posts/second-post", "http://127.0.0.1:$port/posts/hello-world"]
    && $smDoc->getElementsByTagName('lastmod')->length === 3, substr($r['body'], 0, 800));
foreach (['/feed.xml' => ['application/rss+xml', 'item', 'description'], '/atom.xml' => ['application/atom+xml', 'entry', 'content']] as $url => [$type, $tag, $field]) {
    $r = http('GET', $url);
    $prev = libxml_use_internal_errors(true);
    $feedDoc = new DOMDocument();
    $ok = $feedDoc->loadXML($r['body'], LIBXML_NONET) && !libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $items = $ok ? $feedDoc->getElementsByTagName($tag) : null;
    $first = $items?->item(0);
    $links = $r['body'];
    check("$url: well-formed $type, newest first, absolute links, escaped HTML", $r['status'] === 200 && str_starts_with($r['headers']['content-type'][0] ?? '', $type)
        && $ok && $items->length === 2 && $first->getElementsByTagName('title')->item(0)?->textContent === 'Second post'
        && $first->getElementsByTagName($field)->item(0)?->textContent === "<p>Line one.</p>\n<p>Line &lt;two&gt;.</p>\n"
        && str_contains($links, "http://127.0.0.1:$port/posts/second-post"), substr($r['body'], 0, 800));
}
// HTTP caching of the feeds and the sitemap: ETag (a hash of the document) + Last-Modified, 304 (for visitors: a
// signed-in admin's responses are private, no-store)
$cache = $okCache = $cacheInfo = [];
$savedJar = $jar;
$jar = [];
foreach (['/feed.xml', '/atom.xml', '/sitemap.xml'] as $url) {
    $r = http('GET', $url);
    $etag = $r['headers']['etag'][0] ?? '';
    $lm = $r['headers']['last-modified'][0] ?? '';
    $cache[$url] = [$etag, $lm];
    $nm = http('GET', $url, null, ['If-None-Match' => $etag]);
    $cacheInfo[$url] = [$r['status'], $etag, $lm, $r['headers']['cache-control'][0] ?? '', $nm['status'], http('GET', $url, null, ['If-None-Match' => "W/$etag"])['status'],
        http('GET', $url, null, ['If-Modified-Since' => $lm])['status'], http('GET', $url, null, ['If-None-Match' => '"x"', 'If-Modified-Since' => $lm])['status']];
    $okCache[$url] = preg_match('~^"[0-9a-f]{32}"$~', $etag) === 1 && $lm !== '' && ($r['headers']['cache-control'][0] ?? '') === 'public, no-cache'
        && $nm['status'] === 304 && $nm['body'] === '' && http('GET', $url, null, ['If-None-Match' => "W/$etag"])['status'] === 304
        && http('GET', $url, null, ['If-Modified-Since' => $lm])['status'] === 304 && http('GET', $url, null, ['If-None-Match' => '"x"', 'If-Modified-Since' => $lm])['status'] === 200;
}
$jar = $savedJar;
check('feeds and sitemap: ETag + Last-Modified; If-None-Match / If-Modified-Since -> 304 without a body', !in_array(false, $okCache, true), json_encode($cacheInfo));
check('feeds for a signed-in admin: private, no-store', ($r = http('GET', '/feed.xml'))['status'] === 200 && ($r['headers']['cache-control'][0] ?? '') === 'private, no-store');
$r = http('GET', "/admin/posts/$id/edit");
check('edit form with the values', $r['status'] === 200 && has($r['body'], 'value="Second post"', 'Line one.', 'checked'));
$r = http('POST', "/admin/posts/$id", ['_token' => $token, 'title' => 'Second post, edited', 'body' => 'Now a draft.']);
check('update (unpublish)', $r['status'] === 303);
$r = http('GET', '/');
check('a draft is not on the home page', $r['status'] === 200 && !str_contains($r['body'], 'href="/posts/second-post"'));
$r = http('GET', '/posts/second-post');
check('...but the admin sees it, marked as a draft', $r['status'] === 200 && has($r['body'], 'Second post, edited', 'badge draft'));
$r = http('GET', "/admin/posts/$id/preview");
check('draft preview (signed in): a banner, not indexed', $r['status'] === 200 && has($r['body'], 'this draft is only visible to signed-in users', 'noindex'));
$r = http('POST', "/admin/posts/$id", ['_token' => $token, 'title' => 'Second post, edited', 'body' => 'Now a draft.', 'status' => 'scheduled', 'publish_at' => '2020-01-01T10:00']);
check('schedule in the past: 422', $r['status'] === 422 && has($r['body'], 'The publication time must be in the future.'));
$goLive = time() + 3;
$r = http('POST', "/admin/posts/$id", ['_token' => $token, 'title' => 'Second post, edited', 'body' => 'Now a draft.', 'status' => 'scheduled',
    'publish_at' => gmdate('Y-m-d\TH:i:s', $goLive)]);
$admin = http('GET', '/admin')['body'];
check('schedule it a few seconds ahead', $r['status'] === 303 && has($admin, '“Second post, edited” is scheduled for ' . gmdate('Y-m-d H:i', $goLive) . ' UTC.',
    'badge scheduled', "href=\"/admin/posts/$id/preview\"", 'href="/admin/stats"'));
$saved = $jar;
$jar = [];
check('scheduled: not public yet (page, home, feed)', http('GET', '/posts/second-post')['status'] === 404 && !str_contains(http('GET', '/')['body'], 'second-post')
    && !str_contains(http('GET', '/feed.xml')['body'], 'second-post'));
while (time() <= $goLive) {
    usleep(200000);
}
check('its time has come: public without a cron job (page, home, feed, sitemap)', http('GET', '/posts/second-post', null, ['User-Agent' => 'Mozilla/5.0 (reader)'])['status'] === 200
    && str_contains(http('GET', '/')['body'], 'href="/posts/second-post"') && str_contains(http('GET', '/feed.xml')['body'], '/posts/second-post')
    && str_contains(http('GET', '/sitemap.xml')['body'], '/posts/second-post'));
[$code, $out] = run(["$dir/myblog", 'schedule:run'], $dir);
check('./myblog schedule:run (for cron): nothing left to publish, the server already did', $code === 0 && has($out, 'Scheduled posts published: 0'), $out);
http('GET', '/posts/second-post', null, ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']);
$jar = $saved;
http('GET', '/posts/second-post', null, ['User-Agent' => 'Mozilla/5.0 (the author)']);
$r = http('GET', '/admin/stats');
check('/admin/stats: posts per status, the most read posts (one reader; not the bot, not the author)', $r['status'] === 200
    && has($r['body'], '<a href="/posts/second-post">Second post, edited</a></td><td class="num">1</td>', '<strong>0</strong> <span class="muted">Scheduled</span>'), $r['body']);
$r = http('POST', "/admin/posts/$id/delete", ['_token' => $token]);
check('delete', $r['status'] === 303 && has(http('GET', '/admin')['body'], '“Second post, edited” deleted.'));
// bulk actions: select posts in the list, confirm on a second page, then publish / unpublish / delete
// a reader's request: without the session cookie (a signed-in admin also sees drafts)
$anon = function (string $path, array $headers = []): array {
    global $jar;
    $saved = $jar;
    $jar = [];
    try {
        return http('GET', $path, null, $headers);
    } finally {
        $jar = $saved;
    }
};
$ids = [];
foreach (['Bulk one', 'Bulk two'] as $title) {
    $r = http('POST', '/admin/posts', ['_token' => $token, 'title' => $title, 'body' => 'Bulk.', 'status' => 'draft']);
    preg_match('#/admin/posts/(\d+)/edit">' . $title . '<#', http('GET', '/admin')['body'], $m);
    $ids[] = $m[1] ?? '0';
}
$r = http('GET', '/admin');
check('admin: the bulk-action form, a checkbox per post', has($r['body'], 'action="/admin/posts/bulk"', '<option value="publish">Publish</option>', '<option value="delete">Delete</option>',
    "name=\"ids[]\" value=\"{$ids[0]}\" form=\"bulk\""));
check('bulk action without the CSRF token: 419', http('POST', '/admin/posts/bulk', ['action' => 'publish', 'ids' => $ids])['status'] === 419);
$r = http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'publish', 'ids' => $ids]);
check('bulk publish: a confirmation page first, nothing published yet', $r['status'] === 200 && has($r['body'], 'Publish 2 posts now?', 'Bulk one', 'Bulk two', 'name="confirm" value="1"')
    && $anon('/posts/bulk-one')['status'] === 404);
$r = http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'publish', 'confirm' => '1', 'ids' => $ids]);
check('bulk publish confirmed: both public', $r['status'] === 303 && has(http('GET', '/admin')['body'], '2 posts published.')
    && $anon('/posts/bulk-one')['status'] === 200 && $anon('/posts/bulk-two')['status'] === 200);
http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'unpublish', 'confirm' => '1', 'ids' => [$ids[0]]]);
check('bulk unpublish: a draft again, not in the feed', $anon('/posts/bulk-one')['status'] === 404 && !str_contains($anon('/feed.xml')['body'], 'bulk-one'));
$changed = [];
foreach ($cache as $url => [$etag]) {
    $r = $anon($url, ['If-None-Match' => $etag]);
    $changed[$url] = $r['status'] === 200 && ($r['headers']['etag'][0] ?? '') !== $etag;
}
check('posts changed: the old ETags of the feeds and the sitemap get 200 and a new ETag', !in_array(false, $changed, true), json_encode($changed));
check('bulk: unknown action 422, nothing selected a message', http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'drop', 'ids' => $ids])['status'] === 422
    && http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'delete', 'confirm' => '1'])['status'] === 303 && has(http('GET', '/admin')['body'], 'Select one or more posts first.'));
$r = http('POST', '/admin/posts/bulk', ['_token' => $token, 'action' => 'delete', 'confirm' => '1', 'ids' => $ids]);
check('bulk delete confirmed', $r['status'] === 303 && has(http('GET', '/admin')['body'], '2 posts deleted.') && !str_contains(http('GET', '/admin')['body'], 'Bulk two'));
$r = http('GET', '/admin/posts/999/edit');
check('unknown post in the editor: 404', $r['status'] === 404);
// more than 50,000 published posts: /sitemap.xml becomes an index of /sitemap-1.xml, /sitemap-2.xml
$bulkDb = new PDO("sqlite:$dir/blog.db");
$bulkDb->beginTransaction();
$ins = $bulkDb->prepare("INSERT INTO posts (title, slug, body, published, created_at, updated_at, status) VALUES (?, ?, 'x', 1, ?, ?, 'published')");
for ($i = 1; $i <= 50005; $i++) {
    $at = gmdate('Y-m-d H:i:s', 1700000000 + $i);
    $ins->execute(["Many $i", "many-$i", $at, $at]);
}
$bulkDb->commit();
$published = (int)$bulkDb->query('SELECT COUNT(*) FROM posts WHERE published = 1')->fetchColumn();
$r = http('GET', '/sitemap.xml');
$p1 = http('GET', '/sitemap-1.xml');
$p2 = http('GET', '/sitemap-2.xml');
check('more than 50,000 posts: a <sitemapindex> of two parts (50,000 addresses + the rest), part 3 -> 404', $r['status'] === 200
    && str_contains($r['body'], '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">')
    && substr_count($r['body'], '<sitemap><loc>') === 2 && str_contains($r['body'], "<loc>http://127.0.0.1:$port/sitemap-2.xml</loc>")
    && substr_count($p1['body'], '<url><loc>') === 50001 && substr_count($p2['body'], '<url><loc>') === $published - 50000
    && str_contains($p1['body'], "<loc>http://127.0.0.1:$port/</loc>") && http('GET', '/sitemap-3.xml')['status'] === 404, substr($r['body'], 0, 600));
$bulkDb->exec("DELETE FROM posts WHERE slug LIKE 'many-%'");
check('back under 50,000: one <urlset>, no parts', str_contains(http('GET', '/sitemap.xml')['body'], '<urlset') && http('GET', '/sitemap-1.xml')['status'] === 404);
$r = http('POST', '/logout', ['_token' => $token]);
check('logout', $r['status'] === 303 && !isset($jar['session']) && http('GET', '/admin')['status'] === 303);
stopServer();

[$code, $out] = phpn($dir, 'test');
check('phpn test (tests/BlogTest.php)', $code === 0 && has($out, '8 passed, 0 failed'), $out);

// ---- the tutorial: add tags
$problems = applyEdits($dir, TUTORIAL_TAGS, $doc);
check('tutorial "add tags": every edit applies and is in the tutorial', !$problems, implode("\n", $problems));
[$code, $out] = phpn($dir, 'build');
check('rebuild with tags', $code === 0, $out);
$log = startServer("$dir/myblog", $dir, []);
check('restart: runs only the new migration, keeps the admin', $log !== null && has($log, 'Migrated: 006_add_tags_to_posts')
    && !str_contains($log, 'Admin account') && has($doc, 'Migrated: 006_add_tags_to_posts'), (string)$log);
$jar = [];
$token = csrf(http('GET', '/login')['body']);
http('POST', '/login', ['_token' => $token, 'email' => 'admin@example.com', 'password' => $password]);
$r = http('GET', '/admin/posts/new');
$token = csrf($r['body']);
check('the editor has a Tags field', has($r['body'], 'name="tags"', '>Tags'));
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Tagged', 'body' => 'With tags.', 'tags' => 'php, docker ,', 'published' => '1']);
check('create a post with tags', $r['status'] === 303);
$r = http('GET', '/posts/tagged');
check('the post page shows the tags', has($r['body'], '<li class="tag">#php</li>', '<li class="tag">#docker</li>'));
$r = http('POST', '/admin/posts', ['_token' => $token, 'title' => 'Too many tags', 'body' => 'x', 'tags' => str_repeat('t', 201)]);
check('tags: max:200 validated', $r['status'] === 422 && has($r['body'], 'Tags may have at most 200 characters.'));
$r = http('GET', '/posts/hello-world');
check('older posts: no tags, no error', $r['status'] === 200 && !str_contains($r['body'], 'class="tag"'));
stopServer();

// ---- the tutorial: add a page
$problems = applyEdits($dir, TUTORIAL_PAGE, $doc);
check('tutorial "add a page": every edit applies and is in the tutorial', !$problems, implode("\n", $problems));
[$code, $out] = phpn($dir, 'build');
check('rebuild with /about', $code === 0, $out);
$log = startServer("$dir/myblog", $dir, []);
$r = http('GET', '/about');
check('/about', $log !== null && $r['status'] === 200 && has($r['body'], '<h1>About</h1>', 'compiled into one native binary', '<title>About · Myblog</title>', 'href="/about" aria-current="page"'));
$r = http('GET', '/about?lang=uz');
check('/about?lang=uz', has($r['body'], '<h1>Blog haqida</h1>'));
stopServer();
[$code, $out] = phpn($dir, 'test');
check('phpn test after the tutorial', $code === 0 && has($out, '8 passed'), $out);

// ---- docker (optional)
if (in_array('--docker', $args, true)) {
    $image = 'phpn-scaffold-blog-test:' . getmypid();
    [$code, $out] = run(['docker', 'build', '--network', 'host', '--build-context', "phpn=$root", '-t', $image, '.'], $dir);
    check('docker build', $code === 0, substr($out, -3000));
    if ($code === 0) {
        $c = 'phpn-scaffold-blog-' . getmypid();
        $containers[] = $c;
        $port = freePort();
        [$code, $out] = run(['docker', 'run', '-d', '--name', $c, '-p', "127.0.0.1:$port:8080", '-v', "$c-data:/data", '-e', 'APP_KEY=' . ($km[1] ?? ''), $image], $dir);
        $ok = false;
        for ($i = 0; $i < 100 && !$ok; $i++) {
            usleep(100000);
            $s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2);
            if ($s) {
                fclose($s);
                $ok = http('GET', '/health')['status'] === 200;
            }
        }
        [, $logs] = run(['docker', 'logs', $c], $dir);
        check('container: serves, the admin password in docker logs', $ok && has($logs, 'Admin account: admin@example.com / password:', 'Listening on http://0.0.0.0:8080'), $logs);
        $r = http('GET', '/about');
        check('container: the tutorial\'s /about page', $r['status'] === 200);
        [$code, $out] = run(['docker', 'exec', $c, '/app/myblog', 'health'], $dir);
        check('container: health command', $code === 0 && has($out, 'ok'), $out);
        exec('docker image rm -f ' . escapeshellarg($image) . ' > /dev/null 2>&1');
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
