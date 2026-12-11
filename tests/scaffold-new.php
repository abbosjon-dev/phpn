<?php

declare(strict_types=1);

/**
 * `phpn new` end to end: the template list and names (blog, blog-reader, the old name blog-starter and the notices),
 * the options (--lang, --docker, --platform, --name), the questions asked on a terminal (answers piped in with
 * --interactive, and a real pseudo-terminal through `script` on Linux: `phpn new` with no arguments asks by itself),
 * --no-interaction and no terminal (nothing asked, as before); then every template from `phpn new --list` is created
 * and built with `phpn build` (servers and the blog are started on a free port and answer HTTP; app windows are only
 * built: they need a display).
 *
 *   php tests/scaffold-new.php                  # a few minutes (builds every template, -O0, in parallel)
 *   php tests/scaffold-new.php --no-build       # only the scaffolding and the questions (seconds)
 *   PHPN_KEEP_TMP=1 php tests/scaffold-new.php  # keep the generated projects
 */

$root = dirname(__DIR__);
$phpn = $root . '/bin/phpn';
$args = array_slice($argv, 1);
$tmp = sys_get_temp_dir() . '/phpn-scaffold-new-' . getmypid();
@mkdir($tmp, 0777, true);
$servers = [];
register_shutdown_function(static function () use ($tmp, &$servers): void {
    foreach ($servers as $s) {
        if (is_resource($s)) {
            proc_terminate($s);
            proc_close($s);
        }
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
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . substr($detail, 0, 2500)) . "\n";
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

/** the environment of every phpn run: no CI variable (CI=true means "never ask") */
function env(array $extra = []): array
{
    $e = $extra + getenv();
    unset($e['CI']);
    return $e;
}

/**
 * runs a command in $cwd with $input on stdin (a pipe, or /dev/null when null)
 * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
 */
function run(array|string $cmd, string $cwd, ?string $input = null, array $env = []): array
{
    $in = $input === null ? ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'] : ['pipe', 'r'];
    $p = proc_open($cmd, [0 => $in, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, env($env));
    if ($input !== null) {
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
}

function phpn(string $cwd, ?string $input, string ...$args): array
{
    global $phpn;
    return run([PHP_BINARY, $phpn, ...$args], $cwd, $input);
}

/** runs phpn on a pseudo-terminal (util-linux `script`), typing $input; null when there is no `script` */
function phpnTty(string $cwd, string $input, string ...$args): ?array
{
    global $phpn;
    static $script = null;
    $script ??= PHP_OS_FAMILY === 'Linux' && trim((string)shell_exec('command -v script 2>/dev/null')) !== '';
    if (!$script) {
        return null;
    }
    $cmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $phpn, ...$args]));
    // -q: no "Script started" lines, -e: the command's exit code, -c: the command; the log file is not needed
    return run(['script', '-qec', $cmd, '/dev/null'], $cwd, $input, ['TERM' => 'dumb']);
}

/** files under $dir (relative, sorted) */
function tree(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
    }
    sort($out);
    return $out;
}

function squash(string $s): string
{
    return (string)preg_replace('/\s+/', ' ', $s);
}

// ---------------------------------------------------------------- the list and the names

[$code, $list] = phpn($tmp, null, 'new', '--list');
$names = preg_match_all('/^  ([a-z][a-z0-9_-]*)  /m', $list, $m) ? $m[1] : [];
check('phpn new --list: blank, blog, blog-reader, api, chat, crud in this order', $code === 0
    && $names === ['blank', 'blog', 'blog-reader', 'api', 'chat', 'crud'], $list);
$descOk = true;
foreach (glob("$root/templates/*/template.json") as $f) {
    $desc = json_decode((string)file_get_contents($f), true)['description'] ?? '';
    $descOk = $descOk && $desc !== '' && str_contains(squash($list), squash($desc));
}
check('phpn new --list: each description from template.json, and the old name blog-starter',
    $descOk && has($list, 'blog-starter = blog'), $list);
check('templates/: blog is the starter, blog-reader the blog with a reader app, no blog-starter directory',
    is_file("$root/templates/blog/src/Http/App.php") && is_file("$root/templates/blog-reader/views/pages/Home.tpl")
    && !is_dir("$root/templates/blog-starter"));

[$code, $out] = phpn($tmp, null, 'new', '--help');
check('phpn new --help: the questions, --interactive, --no-interaction, --platform, --docker, phpn new blog <dir>',
    $code === 0 && has($out, 'phpn new blog <dir>', '--interactive', '--no-interaction', '--platform', '--docker', '--lang en,uz', 'blog-reader'), $out);

[$code, $out, $err] = phpn($tmp, null, 'new', 'b1', '--template', 'blog');
check('--template blog: the starter blog, with a one-line notice that the name changed meaning', $code === 0
    && is_file("$tmp/b1/src/Http/App.php") && has($out, 'Blog created: b1', 'phpn build')
    && has($err, 'note: ', '--template blog-reader') && substr_count(trim($err), "\n") === 0, $out . $err);
[$code, $out, $err] = phpn($tmp, null, 'new', 'b2', '-t', 'blog-starter');
check('--template blog-starter: still works (an alias of blog), with a notice', $code === 0
    && is_file("$tmp/b2/src/Http/App.php") && has($err, 'blog-starter is now called blog'), $out . $err);
[$code, $out, $err] = phpn($tmp, null, 'new', 'b3', '--template=blog-reader');
check('--template blog-reader: the blog with a reader app, no notice', $code === 0
    && is_file("$tmp/b3/main.php") && is_file("$tmp/b3/views/pages/Post.tpl") && is_file("$tmp/b3/app/Support/Markdown.php")
    && has($out, 'Project created: b3 (template: blog-reader)', 'phpn migrate --seed') && $err === '', $out . $err);
[$code, $out, $err] = phpn($tmp, null, 'new', 'blog', 'b4');
check('phpn new blog <dir>: the starter blog, no notice', $code === 0 && is_file("$tmp/b4/src/Http/App.php") && $err === '', $out . $err);
[$code, $out, $err] = phpn($tmp, null, 'new', 'b5', '--template', 'nope');
check('unknown template: an error that lists the templates', $code !== 0 && has($err, 'unknown template: nope', 'blog-reader')
    && !is_dir("$tmp/b5"), $err);
[$code, $out, $err] = phpn($tmp, null, 'new', 'blog');
check('phpn new blog (no terminal): a blank project in blog/, as before, with a hint', $code === 0
    && is_file("$tmp/blog/main.php") && is_file("$tmp/blog/server.php") && has($err, 'phpn new blog <dir>'), $out . $err);

// ---------------------------------------------------------------- options

[$code, $out] = phpn($tmp, null, 'new', 'o1', '--lang', 'uz', '--docker', '--platform', 'native,web');
check('blank --lang uz --docker --platform native,web: only lang/uz.json, a Dockerfile, the build commands', $code === 0
    && is_file("$tmp/o1/lang/uz.json") && !is_file("$tmp/o1/lang/en.json") && is_file("$tmp/o1/Dockerfile") && is_file("$tmp/o1/.dockerignore")
    && has($out, 'phpn build main.php', 'phpn serve-web', 'phpn doctor --target web', 'docker build -t o1 .'), $out);
check('blank: the generated Dockerfile builds server.php', str_contains((string)@file_get_contents("$tmp/o1/Dockerfile"), 'phpn build \'server.php\''));
[$code, $out, $err] = phpn($tmp, null, 'new', 'o2', '--template', 'api', '--lang', 'en');
check('--lang on a template without translations: an error, nothing created', $code !== 0 && has($err, 'no translations') && !is_dir("$tmp/o2"), $err);
[$code, $out, $err] = phpn($tmp, null, 'new', 'o3', '--template', 'api', '--platform', 'android');
check('--platform the template does not build for: an error', $code !== 0 && has($err, '--platform', 'native, windows'), $err);
[$code, $out, $err] = phpn($tmp, null, 'new', 'o4', '--template', 'chat', '--name', 'X');
check('--name on a template other than blog: an error', $code !== 0 && has($err, '--name'), $err);
[$code, $out] = phpn($tmp, null, 'new', 'blog', 'o5', '--no-docker', '--lang', 'uz', '--name', 'Mening blogim');
check('phpn new blog <dir> --no-docker --lang uz --name: as before', $code === 0 && !is_file("$tmp/o5/Dockerfile")
    && is_file("$tmp/o5/lang/uz.json") && !is_file("$tmp/o5/lang/en.json"), $out);

// ---------------------------------------------------------------- no terminal: nothing is asked

[$code, $out, $err] = phpn($tmp, null, 'new');
check('phpn new without a terminal: the usage error, no question', $code !== 0 && !str_contains($out, '[my-app]')
    && has($err, 'phpn new <dir>'), $out . $err);
[$code, $out, $err] = phpn($tmp, "x1\n", 'new');
check('phpn new with piped input but no --interactive: nothing read, nothing created', $code !== 0 && !is_dir("$tmp/x1"), $out . $err);

// ---------------------------------------------------------------- --interactive with piped answers

// directory, template (5 = chat), docker (default no), platforms (1,web,4 = native, web, android), confirm (default)
[$code, $out, $err] = phpn($tmp, "i1\n5\n\n1,web,4\n\n", 'new', '--interactive');
check('--interactive (piped): directory, template list with descriptions, docker, platforms, summary', $code === 0
    && has($out, 'Project directory [my-app]: i1', ' 1) blank', ' 3) blog-reader', 'Blog with a reader app', ' 5) chat',
        'Add a Dockerfile', 'Target platforms:', '4) android', 'template   chat', 'platforms  native,web,android', 'Create the project? [Y/n]',
        'Project created: i1 (template: chat)', 'phpn serve-web', 'phpn apk main.php')
    && is_file("$tmp/i1/routes/channels.php") && !is_file("$tmp/i1/Dockerfile"), $out . $err);
// blank: languages asked; a wrong answer is asked again
[$code, $out, $err] = phpn($tmp, "i2\nblank\nfr\nuz,en\ny\nnative\ny\n", 'new', '-i');
check('--interactive: languages for a template with lang/, a wrong answer asked again', $code === 0
    && has($out, 'Languages (en, uz', 'Please enter some of: en, uz', 'languages  uz,en', 'docker     yes')
    && is_file("$tmp/i2/lang/uz.json") && is_file("$tmp/i2/lang/en.json") && is_file("$tmp/i2/Dockerfile"), $out . $err);
[$code, $out, $err] = phpn($tmp, "i3\n2\nuz\n\n\nn\n", 'new', '-i');
check('--interactive: "n" at the end creates nothing', $code !== 0 && has($out, 'template   blog', 'Cancelled') && !is_dir("$tmp/i3"), $out . $err);
[$code, $out, $err] = phpn($tmp, "i4\n", 'new', '-i');
check('--interactive: end of input cancels', $code !== 0 && has($out, 'Cancelled') && !is_dir("$tmp/i4"), $out . $err);
[$code, $out, $err] = phpn($tmp, "\n\n\n", 'new', 'i5', '-i', '--template', 'blog', '--platform', 'native');
check('--interactive with a directory and --template: only the rest is asked', $code === 0
    && !str_contains($out, 'Project directory') && !str_contains($out, 'Templates:') && has($out, 'Languages', 'Add a Dockerfile', 'Blog created: i5')
    && is_file("$tmp/i5/Dockerfile"), $out . $err);
[$code, $out, $err] = phpn($tmp, "b1\ni6\n\n\n\n\n\n", 'new', '-i');
check('--interactive: a directory that is not empty is asked again', $code === 0 && has($out, 'a new or empty directory') && is_dir("$tmp/i6"), $out . $err);

// ---------------------------------------------------------------- a real terminal (pseudo-terminal)

$r = phpnTty($tmp, "t1\n6\nn\n1\n\n", 'new');
if ($r === null) {
    echo "skip pseudo-terminal checks (needs Linux and util-linux script)\n";
} else {
    [$code, $out] = $r;
    check('terminal: phpn new with no arguments asks (crud, no docker, native)', $code === 0
        && has($out, 'Project directory [my-app]:', 'Templates:', '6) crud', 'Project created: t1 (template: crud)')
        && is_file("$tmp/t1/app/Models/Product.php") && !is_file("$tmp/t1/Dockerfile"), $out);
    [$code, $out] = phpnTty($tmp, "\nen\n\n2\n\n", 'new', 'blog');
    check('terminal: phpn new blog asks for the blog (directory my-blog, languages, docker, platforms)', $code === 0
        && has($out, 'Project directory [my-blog]:', 'template   blog', 'phpn build --target android-arm64')
        && !str_contains($out, 'Templates:') && is_file("$tmp/my-blog/lang/en.json") && !is_file("$tmp/my-blog/lang/uz.json"), $out);
    [$code, $out] = phpnTty($tmp, "t2\n", 'new', '--no-interaction');
    check('terminal: --no-interaction asks nothing (the usage error)', $code !== 0 && !str_contains($out, '[my-app]') && has($out, 'phpn new <dir>'), $out);
    [$code, $out] = phpnTty($tmp, "", 'new', 't3');
    check('terminal: phpn new <dir> asks nothing', $code === 0 && !str_contains($out, 'Templates:') && is_file("$tmp/t3/main.php"), $out);
}

// ---------------------------------------------------------------- every template: phpn build, run

if (in_array('--no-build', $args, true)) {
    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}

$builds = []; // [template, dir, args, label]
foreach ($names as $t) {
    $dir = "$tmp/build-$t";
    [$code, $out, $err] = phpn($tmp, null, 'new', $dir, '--template', $t);
    check("template $t: created", $code === 0 && is_dir($dir), $out . $err);
    if (is_file("$dir/server.php")) {
        $builds[] = [$t, $dir, ['build', 'server.php', '-o', 'server-bin', '-O0'], 'server'];
        if (is_file("$dir/main.php")) {
            $builds[] = [$t, $dir, ['build', 'main.php', '-o', 'app-bin', '-O0'], 'app'];
        }
    } else {
        // the blog: `phpn build` as its next steps say (main.php, a binary named after the directory)
        $builds[] = [$t, $dir, ['build', '-O0'], 'binary'];
    }
}

// parallel builds (one per CPU, at most 4)
$jobs = max(1, min(4, (int)(trim((string)@shell_exec('nproc 2>/dev/null')) ?: 2)));
$running = [];
$results = [];
$queue = $builds;
$t0 = microtime(true);
while ($queue || $running) {
    while ($queue && count($running) < $jobs) {
        $b = array_shift($queue);
        $log = "$tmp/build-{$b[0]}-{$b[3]}.log";
        $p = proc_open([PHP_BINARY, $phpn, ...$b[2]], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes, $b[1], env());
        $running[] = [$p, $b, $log];
    }
    usleep(200000);
    foreach ($running as $i => [$p, $b, $log]) {
        $st = proc_get_status($p);
        if (!$st['running']) {
            proc_close($p);
            $results[] = [$b, $st['exitcode'], (string)file_get_contents($log)];
            unset($running[$i]);
        }
    }
}
printf("     (%d builds in %.0fs, %d at a time)\n", count($builds), microtime(true) - $t0, $jobs);

function freePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($probe, false);
    fclose($probe);
    return (int)substr($name, strrpos($name, ':') + 1);
}

/** starts $cmd in $cwd on a free port; [port, log] once it listens, or null */
function serve(array $cmd, string $cwd): ?array
{
    global $servers, $tmp;
    $port = freePort();
    $log = "$tmp/serve-" . uniqid() . '.log';
    $servers[] = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $cwd,
        env(['PORT' => (string)$port, 'HOST' => '127.0.0.1', 'LOG_REQUESTS' => '0', 'ADMIN_PASSWORD' => 'smoke-test-pass']));
    for ($i = 0; $i < 200; $i++) {
        usleep(50000);
        $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.2);
        if ($c) {
            fclose($c);
            return [$port, $log];
        }
    }
    return null;
}

function stopAll(): void
{
    global $servers;
    foreach ($servers as $s) {
        if (is_resource($s)) {
            proc_terminate($s);
            proc_close($s);
        }
    }
    $servers = [];
}

/** GET http://127.0.0.1:$port$path: [status, body] */
function get(int $port, string $path): array
{
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
    $body = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $status = isset($http_response_header[0]) && preg_match('/ (\d{3})/', $http_response_header[0], $m) ? (int)$m[1] : 0;
    return [$status, (string)$body];
}

foreach ($results as [[$t, $dir, $buildArgs, $kind], $code, $log]) {
    $bin = match ($kind) { 'server' => "$dir/server-bin", 'app' => "$dir/app-bin", default => $dir . '/' . basename($dir) };
    check("template $t: phpn " . implode(' ', $buildArgs), $code === 0 && is_file($bin) && is_executable($bin), $log);
    if ($code !== 0 || !is_file($bin)) {
        continue;
    }
    if ($kind === 'app') {
        continue; // an app window: needs a display (built, not started)
    }
    if ($kind === 'binary') {
        [$c, $out, $err] = run([$bin, 'help'], $dir);
        check("template $t: ./" . basename($bin) . ' help (the command line)', $c === 0 && has($out . $err, 'serve', 'migrate'), $out . $err);
        $s = serve([$bin, 'serve'], $dir);
        [$status, $body] = $s ? get($s[0], '/') : [0, ''];
        check("template $t: ./" . basename($bin) . ' serve: GET / is the home page', $s !== null && $status === 200
            && str_contains($body, '<html'), $s ? (string)file_get_contents($s[1]) . $body : 'did not listen');
    } else {
        $s = serve([$bin], $dir);
        [$status, $body] = $s ? get($s[0], '/up') : [0, ''];
        check("template $t: server: GET /up", $s !== null && $status === 200 && str_contains($body, '"ok"'),
            $s ? (string)file_get_contents($s[1]) . $body : 'did not listen');
        if ($t === 'blank' && $s) {
            [$status, $body] = get($s[0], '/api/hello/Ali?lang=uz');
            check('template blank: server: GET /api/hello/Ali?lang=uz', $status === 200 && str_contains($body, 'Salom, Ali!'), $body);
        }
    }
    stopAll();
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
