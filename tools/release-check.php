<?php

declare(strict_types=1);

/**
 * Builds the phpn toolchain archives of a release and checks that they work.
 *
 *   php tools/release-check.php                  # dist/phpn-<version>.tar.gz, .zip and SHA256SUMS, then the checks
 *   php tools/release-check.php -o out           # another output directory
 *   php tools/release-check.php --tag v0.1.0     # fail unless the tag matches Phpn\Driver::VERSION (release workflow)
 *   php tools/release-check.php --no-verify      # only build the archives
 *
 * The archives hold what `phpn` needs at run time (bin/, src/, runtime/, lib/, templates/, the build helper scripts
 * of tools/, editors/) plus LICENSE, README.md, CHANGELOG.md and examples/hello.php; never tests/, docs/, the other
 * examples or anything git does not track. The check extracts the .tar.gz into an empty directory and, with a fresh
 * build cache, runs `phpn --version` and builds and runs examples/hello.php from there. The .zip must list the same
 * files. The release workflow (.github/workflows/release.yml) runs this script, so the archives are made one way.
 */

require dirname(__DIR__) . '/src/autoload.php';

const INCLUDE_PATHS = [
    'bin', 'src', 'runtime', 'lib', 'templates', 'editors',
    // tools/ scripts that phpn commands run (dependency builds, routers of phpn dev / serve-web, the gdb helper)
    'tools/build-mbedtls.sh', 'tools/build-pcre2-android.sh', 'tools/build-sqlite-android.sh', 'tools/fetch-webview2.sh',
    'tools/subset-fonts.sh', 'tools/dev-android-router.php', 'tools/serve-web-router.php', 'tools/gdb',
    'LICENSE', 'README.md', 'CHANGELOG.md', 'examples/hello.php',
];

$root = dirname(__DIR__);
$version = Phpn\Driver::VERSION;
$out = $root . '/dist';
$tag = null;
$verify = true;
$args = array_slice($argv, 1);
while ($args) {
    $a = array_shift($args);
    match ($a) {
        '-o', '--out' => $out = (string)array_shift($args),
        '--tag' => $tag = (string)array_shift($args),
        '--no-verify' => $verify = false,
        default => fail("unknown option: $a (see the comment at the top of tools/release-check.php)"),
    };
}
if ($tag !== null && $tag !== "v$version") {
    fail("tag $tag does not match Phpn\\Driver::VERSION ($version): update src/Driver.php and CHANGELOG.md first");
}
if (!str_contains((string)@file_get_contents("$root/CHANGELOG.md"), "## [$version]")) {
    fail("CHANGELOG.md has no \"## [$version]\" section");
}

$name = "phpn-$version";
$files = trackedFiles($root);
if (!in_array('bin/phpn', $files, true) || !in_array('examples/hello.php', $files, true)) {
    fail('bin/phpn or examples/hello.php is missing from the file list');
}
foreach ($files as $f) {
    if (preg_match('#^(tests|docs|bench|\.git|\.github)/|^examples/(?!hello\.php$)|/\.claude/#', $f)) {
        fail("file outside the toolchain selected: $f");
    }
}

$work = sys_get_temp_dir() . '/phpn-release-' . getmypid();
run(['rm', '-rf', $work]);
$stage = "$work/stage/$name";
foreach ($files as $f) {
    $dst = "$stage/$f";
    @mkdir(dirname($dst), 0755, true);
    copy("$root/$f", $dst) || fail("cannot copy $f");
    chmod($dst, is_executable("$root/$f") ? 0755 : 0644);
}
@mkdir($out, 0755, true);
$out = realpath($out);
$tgz = "$out/$name.tar.gz";
$zip = "$out/$name.zip";
@unlink($tgz);
@unlink($zip);

// reproducible when GNU tar is available: sorted entries, fixed owner, the commit time as mtime
$mtime = trim(run(['git', '-C', $root, 'log', '-1', '--format=%ct'], false)) ?: (string)time();
$gnu = str_contains(run(['tar', '--version'], false), 'GNU tar');
run(array_merge(['tar', '-C', "$work/stage", '-czf', $tgz],
    $gnu ? ['--sort=name', '--owner=0', '--group=0', '--numeric-owner', "--mtime=@$mtime"] : [], [$name]));
if (trim(run(['sh', '-c', 'command -v zip'], false)) !== '') {
    run(['sh', '-c', 'cd ' . escapeshellarg("$work/stage") . ' && zip -qrX ' . escapeshellarg($zip) . ' ' . escapeshellarg($name)]);
} elseif (class_exists(ZipArchive::class)) {
    $z = new ZipArchive();
    $z->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || fail("cannot create $zip");
    foreach ($files as $f) {
        $z->addFile("$stage/$f", "$name/$f");
        $z->setExternalAttributesName("$name/$f", ZipArchive::OPSYS_UNIX, (fileperms("$stage/$f") & 0777 | 0100000) << 16);
    }
    $z->close();
} else {
    fail('neither the zip command nor the zip extension is available');
}
$sums = '';
foreach ([$tgz, $zip] as $f) {
    $sums .= hash_file('sha256', $f) . '  ' . basename($f) . "\n";
}
file_put_contents("$out/SHA256SUMS", $sums);
printf("%s (%d files, %.1f MB)\n%s (%.1f MB)\n%s/SHA256SUMS\n", $tgz, count($files), filesize($tgz) / 1e6, $zip, filesize($zip) / 1e6, $out);

if ($verify) {
    // the .zip lists the same files as the .tar.gz
    $inTar = array_values(array_filter(explode("\n", run(['tar', '-tzf', $tgz])), fn ($l) => $l !== '' && !str_ends_with($l, '/')));
    $inZip = [];
    if (class_exists(ZipArchive::class)) {
        $z = new ZipArchive();
        $z->open($zip) === true || fail("cannot open $zip");
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            str_ends_with($n, '/') || $inZip[] = $n;
        }
    } else {
        preg_match_all('#^\s*\d+\s+\S+\s+\S+\s+(\S.*)$#m', run(['unzip', '-l', $zip]), $m);
        $inZip = array_values(array_filter($m[1], fn ($n) => str_starts_with($n, "$name/") && !str_ends_with($n, '/')));
    }
    sort($inTar);
    sort($inZip);
    $inTar === $inZip || fail('the .zip and the .tar.gz hold different files');

    // a fresh directory and a fresh build cache: nothing from the checkout or an earlier build is used
    $x = "$work/extract";
    mkdir($x, 0755, true);
    run(['tar', '-C', $x, '-xzf', $tgz]);
    $phpn = [PHP_BINARY, "$x/$name/bin/phpn"];
    $env = ['PHPN_CACHE' => "$work/cache"] + getenv();
    $v = trim(run(array_merge($phpn, ['--version']), true, $env));
    $v === "phpn $version (PHP 8.6.0)" || fail("unexpected phpn --version output: $v");
    echo "extracted: $v\n";
    $t = microtime(true);
    run(array_merge($phpn, ['build', "$x/$name/examples/hello.php", '-o', "$work/hello"]), true, $env);
    $hello = run(["$work/hello", 'Release'], true, $env);
    $expect = run([PHP_BINARY, "$x/$name/examples/hello.php", 'Release']);
    $hello === $expect || fail("hello.php built from the archive prints:\n$hello\nPHP prints:\n$expect");
    printf("extracted: built and ran examples/hello.php (%.1f s, output matches PHP)\n", microtime(true) - $t);
}
run(['rm', '-rf', $work]);
echo "ok\n";

/** @return list<string> the files under INCLUDE_PATHS that git tracks and that exist in the working tree */
function trackedFiles(string $root): array
{
    $list = run(array_merge(['git', '-C', $root, 'ls-files', '-z', '--'], INCLUDE_PATHS));
    $files = array_values(array_filter(explode("\0", $list), fn ($f) => $f !== '' && is_file("$root/$f")));
    sort($files);
    return $files;
}

/** @param list<string> $cmd */
function run(array $cmd, bool $check = true, ?array $env = null): string
{
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($p)) {
        $check ? fail('cannot run ' . $cmd[0]) : null;
        return '';
    }
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    $code = proc_close($p);
    if ($check && $code !== 0) {
        fail(implode(' ', $cmd) . " exited with $code\n$stdout$stderr");
    }
    return $stdout;
}

function fail(string $msg): never
{
    fwrite(STDERR, "release-check: $msg\n");
    exit(1);
}
