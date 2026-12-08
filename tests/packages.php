<?php

declare(strict_types=1);

/**
 * Package manager checks without network: versions and constraints, the resolver, and `phpn add | remove | update |
 * install | outdated` against local fake repositories (a Composer repository with inline packages and file:// zips,
 * a p2 metadata repository, "package" and "path" repositories), then an AOT build of a program that uses packages
 * (psr-4, psr-0, classmap, files) compared with PHP running the same code through the generated vendor/autoload.php.
 *
 * Then twig and carbon from Packagist (through the user's package cache; skipped when they cannot be installed) are
 * built and compared with PHP: templates compiled by the eval build hook, locale files of a dynamic include.
 *
 *   php tests/packages.php            # all
 *   php tests/packages.php --no-real  # without twig and carbon (no network, a few minutes faster)
 *   php tests/packages.php --quick    # without any build
 */

$root = dirname(__DIR__);
require $root . '/src/autoload.php';

use Phpn\CompileError;
use Phpn\Pkg\PackageRepository;
use Phpn\Pkg\Pool;
use Phpn\Pkg\Semver;
use Phpn\Pkg\Solver;
use Phpn\Pkg\ComposerRepository;

require __DIR__ . '/refphp.php';
$refPhp = escapeshellarg(phpnRefPhp()); // the real PHP the AOT builds are compared against
$quick = in_array('--quick', $argv, true);
$phpn = PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn");
$tmp = sys_get_temp_dir() . '/phpn-packages-test-' . getmypid();
@mkdir($tmp, 0777, true);
register_shutdown_function(function () use ($tmp) {
    if (!getenv('PHPN_KEEP_TMP')) {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
});
putenv("PHPN_PACKAGES_CACHE=$tmp/cache");
putenv('PHPN_NO_PACKAGIST=1');

$pass = $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . str_replace("\n", "\n     ", $detail)) . "\n";
    $ok ? $pass++ : $fail++;
}
function run(string $cmd, ?int &$code = null): string
{
    exec($cmd . ' 2>&1', $out, $code);
    return implode("\n", $out);
}
function readJson(string $f): array
{
    return json_decode((string)file_get_contents($f), true) ?? [];
}
function lockVersions(string $dir): array
{
    $l = readJson("$dir/phpn.lock");
    $out = [];
    foreach (array_merge($l['packages'] ?? [], $l['packages-dev'] ?? []) as $p) {
        $out[$p['name']] = $p['version'];
    }
    ksort($out);
    return $out;
}

/* ======================= versions and constraints ======================= */

$cases = [
    ['^1.2', '1.2.0', true], ['^1.2', '1.9.9', true], ['^1.2', '2.0.0', false], ['^1.2', '2.0.0-beta1', false],
    ['^0.12', '0.12.5', true], ['^0.12', '0.13.0', false], ['^0.0.3', '0.0.4', false],
    ['~1.2', '1.9', true], ['~1.2', '2.0', false], ['~1.2.3', '1.2.9', true], ['~1.2.3', '1.3.0', false],
    ['>=1.0 <2.0', '1.5', true], ['>=1.0,<2.0', '2.0', false], ['>= 1.0, < 2.0', '1.0', true],
    ['^1.0 || ^3.0', '3.1', true], ['^1.0|^3.0', '2.3', false], ['1.2.*', '1.2.7', true], ['1.2.*', '1.3.0', false],
    ['*', 'dev-main', true], ['dev-main', 'dev-main', true], ['dev-main', '1.0.0', false], ['1.0.3', 'v1.0.3', true],
    ['!=1.5', '1.5', false], ['1.0 - 2.0', '2.0.5', true], ['1.0 - 2.0', '2.1', false], ['^1.0@beta', '1.1.0-beta1', true],
    ['^2.0.0-beta1', '2.0.0-beta2', true], ['^2.0.0-beta1', '2.0.0-alpha1', false], ['^1.0', '1.0.0-RC1', true],
];
$bad = [];
foreach ($cases as [$c, $v, $want]) {
    if (Semver::satisfies(Semver::normalize($v), $c) !== $want) {
        $bad[] = "$c vs $v: expected " . var_export($want, true);
    }
}
check('constraints: ^ ~ >= || ranges wildcards hyphen branches flags (' . count($cases) . ' cases)', !$bad, implode("\n", $bad));
check('normalize', Semver::normalize('v1.2') === '1.2.0.0' && Semver::normalize('2.0.0-RC1') === '2.0.0.0-RC1'
    && Semver::normalize('1.x-dev') === '1.9999999.9999999.9999999-dev' && Semver::normalize('dev-main') === 'dev-main');
check('ordering: RC < stable, beta2 < beta10, branches lowest',
    Semver::compare('1.0.0.0-RC1', '1.0.0.0') < 0 && Semver::compare('1.0.0.0-beta2', '1.0.0.0-beta10') < 0 && Semver::compare('dev-main', '0.0.1.0') < 0);
check('default constraint for phpn add', Semver::defaultConstraint('1.2.3', '1.2.3.0') === '^1.2' && Semver::defaultConstraint('0.12.3', '0.12.3.0') === '^0.12');
check('stability flags', Semver::constraintStability('^1.0@beta') === 'beta' && Semver::constraintStability('dev-main') === 'dev' && Semver::constraintStability('^1.0') === null);
$expanded = ComposerRepository::expand([['name' => 'a/b', 'version' => '2.0', 'require' => ['x/y' => '^1']], ['version' => '1.0', 'require' => '__unset']]);
check('composer/2.0 minified metadata expands', $expanded[1]['name'] === 'a/b' && !isset($expanded[1]['require']) && $expanded[0]['require'] === ['x/y' => '^1']);

/* ======================= resolver ======================= */

$p = fn (string $n, string $v, array $req = [], array $extra = []) => ['name' => $n, 'version' => $v, 'require' => $req] + $extra;
$pool = new Pool([new PackageRepository([
    $p('t/a', '2.0.0', ['t/c' => '^2.0']), $p('t/a', '1.0.0', ['t/c' => '^1.0']),
    $p('t/b', '1.0.0', ['t/c' => '^1.0', 'php' => '>=7.4', 'ext-json' => '*']),
    $p('t/c', '1.0.0'), $p('t/c', '1.5.0'), $p('t/c', '2.0.0'), $p('t/c', '2.1.0-beta1'),
    $p('t/d', '1.0.0', ['t/missing' => '^1.0']),
    $p('t/e', '1.0.0', [], ['conflict' => ['t/c' => '>=1.5']]), $p('t/e', '0.9.0'),
    $p('t/poly', '1.0.0', [], ['provide' => ['t/iface' => '1.0.0']]), $p('t/needs', '1.0.0', ['t/iface' => '^1.0']),
    $p('t/br', 'dev-main', [], ['extra' => ['branch-alias' => ['dev-main' => '3.x-dev']]]), $p('t/br', '2.0.0'),
])]);
$names = fn (array $sel) => implode(' ', array_map(fn ($r) => $r['name'] . '@' . $r['version'], $sel));
try {
    $sel = (new Solver($pool))->solve(['t/a' => '*', 't/b' => '*']);
    check('backtracking: t/a falls back to 1.0.0 so that t/c fits t/b', $names($sel) === 't/a@1.0.0 t/b@1.0.0 t/c@1.5.0', $names($sel));
} catch (CompileError $e) {
    check('backtracking', false, $e->getMessage());
}
$sel = (new Solver($pool))->solve(['t/c' => '*']);
check('newest stable by default (betas skipped)', $sel['t/c']['version'] === '2.0.0');
$sel = (new Solver($pool, 'stable', false, ['t/c' => 'beta']))->solve(['t/c' => '^2.1@beta']);
check('@beta flag allows a beta', $sel['t/c']['version'] === '2.1.0-beta1');
$sel = (new Solver($pool, 'stable', false, [], ['t/c' => '1.0.0.0']))->solve(['t/c' => '^1.0']);
check('locked version preferred', $sel['t/c']['version'] === '1.0.0');
try {
    (new Solver($pool))->solve(['t/d' => '*']);
    check('missing package is an error', false);
} catch (CompileError $e) {
    check('missing package is an error', str_contains($e->getMessage(), 't/missing') && str_contains($e->getMessage(), 'not found'), $e->getMessage());
}
try {
    (new Solver($pool))->solve(['t/a' => '^2.0', 't/c' => '^1.0']);
    check('unsatisfiable constraints are an error', false);
} catch (CompileError $e) {
    check('unsatisfiable constraints are an error naming the package', str_contains($e->getMessage(), 't/c'), $e->getMessage());
}
$sel = (new Solver($pool))->solve(['t/c' => '^1.0', 't/e' => '*']);
check('conflict: t/e 1.0.0 conflicts with t/c >=1.5, so 0.9.0 or t/c 1.0.0', ($sel['t/e']['version'] === '0.9.0') xor ($sel['t/c']['version'] === '1.0.0'), $names($sel));
$sel = (new Solver($pool))->solve(['t/poly' => '*', 't/needs' => '*']);
check('provide satisfies a requirement', $names($sel) === 't/needs@1.0.0 t/poly@1.0.0', $names($sel));
$sel = (new Solver($pool, 'dev'))->solve(['t/br' => '^3.0@dev']);
check('branch alias: ^3.0@dev picks dev-main (3.x-dev)', $sel['t/br']['version'] === 'dev-main', $names($sel));
$sel = (new Solver($pool))->solve(['t/br' => 'dev-main']);
check('explicit dev-main requirement', $sel['t/br']['version'] === 'dev-main');
try {
    (new Solver($pool, 'stable', false, [], [], [], '7.2'))->solve(['t/b' => '*']);
    check('config.platform.php is enforced', false);
} catch (CompileError $e) {
    check('config.platform.php is enforced', str_contains($e->getMessage(), 'php'), $e->getMessage());
}

/* ======================= fake repositories ======================= */

$repo = "$tmp/repo";
@mkdir("$repo/dists", 0777, true);
/** a dist zip with a top-level directory (like a GitHub archive) */
function mkzip(string $file, array $files): void
{
    $z = new ZipArchive();
    $z->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $rel => $content) {
        $z->addFromString('pkg-top/' . $rel, $content);
    }
    $z->close();
}
$packages = [];
function addPkg(string $name, string $version, array $composer, array $files): void
{
    global $repo, $packages;
    $composer = ['name' => $name] + $composer;
    $zip = "$repo/dists/" . str_replace('/', '-', $name) . "-$version.zip";
    mkzip($zip, ['composer.json' => json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)] + $files);
    $packages[$name][$version] = $composer + ['version' => $version,
        'dist' => ['type' => 'zip', 'url' => "file://$zip", 'reference' => sha1("$name@$version"), 'shasum' => sha1_file($zip)]];
}
function writeRepo(): void
{
    global $repo, $packages;
    file_put_contents("$repo/packages.json", json_encode(['packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}
$logSrc = fn (string $v) => ['src/Logger.php' => "<?php\nnamespace Acme\\Log;\n\nclass Logger\n{\n    public function log(string \$m): string\n    {\n        return '[log $v] ' . \$m;\n    }\n}\n"];
addPkg('acme/log', '1.0.0', ['autoload' => ['psr-4' => ['Acme\\Log\\' => 'src/']]], $logSrc('1.0.0'));
addPkg('acme/log', '1.1.0', ['autoload' => ['psr-4' => ['Acme\\Log\\' => 'src/']]], $logSrc('1.1.0'));
addPkg('acme/log', '2.0.0', ['autoload' => ['psr-4' => ['Acme\\Log\\' => 'src/']]], $logSrc('2.0.0'));
addPkg('acme/http', '1.0.0', ['require' => ['acme/log' => '^1.0']], []);
addPkg('acme/http', '1.2.0', ['require' => ['php' => '>=8.1', 'acme/log' => '^1.1', 'ext-gmp' => '*', 'ext-json' => '*'],
    'autoload' => ['psr-4' => ['Acme\\Http\\' => 'src/']]],
    ['src/Client.php' => "<?php\nnamespace Acme\\Http;\n\nuse Acme\\Log\\Logger;\n\nfinal class Client\n{\n    public function get(string \$url): string\n    {\n        return (new Logger())->log(\"GET \$url\");\n    }\n}\n"]);
addPkg('acme/util', '1.0.0', [], ['README' => 'util 1']);
addPkg('acme/util', '2.0.0-beta1', [], ['README' => 'util 2 beta']);
// all autoload kinds: psr-4, psr-0, classmap, files (with a feature check the compiler folds)
addPkg('acme/fmt', '1.0.0', ['autoload' => [
    'psr-4' => ['Acme\\Fmt\\' => 'src/'],
    'psr-0' => ['Legacy_' => 'lib/'],
    'classmap' => ['classes/'],
    'files' => ['helpers.php'],
]], [
    'src/Money.php' => "<?php\nnamespace Acme\\Fmt;\n\nfinal class Money\n{\n    public function __construct(private int \$cents)\n    {\n    }\n\n    public function __toString(): string\n    {\n        return fmt_money(\$this->cents);\n    }\n}\n",
    'lib/Legacy/Upper.php' => "<?php\nclass Legacy_Upper\n{\n    public static function apply(string \$s): string\n    {\n        return strtoupper(\$s);\n    }\n}\n",
    'classes/odd_name.php' => "<?php\nnamespace Acme\\Fmt\\Mapped;\n\nclass Table\n{\n    public static function row(array \$cells): string\n    {\n        return '| ' . implode(' | ', \$cells) . ' |';\n    }\n}\n",
    // the symfony/polyfill layout: the file for the running PHP version is chosen at run time
    'helpers.php' => "<?php\nif (\\PHP_VERSION_ID >= 80000) {\n    return require __DIR__ . '/helpers80.php';\n}\n\nreturn require __DIR__ . '/helpers72.php';\n",
    'helpers72.php' => "<?php\nfunction fmt_money(int \$c): string { return 'old'; }\n",
    'helpers80.php' => "<?php\nif (!function_exists('strlen')) {\n    function strlen(\$s) { return 0; }\n}\nif (!function_exists('fmt_money')) {\n    function fmt_money(int \$c): string\n    {\n        return sprintf('$%d.%02d', intdiv(\$c, 100), \$c % 100);\n    }\n}\n",
]);
writeRepo();
// a p2 (metadata-url) repository with minified metadata
@mkdir("$tmp/repo2/p2/acme", 0777, true);
mkzip("$tmp/repo2/meta-1.0.0.zip", ['composer.json' => '{"name":"acme/meta"}', 'x.txt' => 'one']);
mkzip("$tmp/repo2/meta-1.1.0.zip", ['composer.json' => '{"name":"acme/meta"}', 'x.txt' => 'two']);
file_put_contents("$tmp/repo2/packages.json", json_encode(['packages' => [], 'metadata-url' => '/p2/%package%.json']));
file_put_contents("$tmp/repo2/p2/acme/meta.json", json_encode(['minified' => 'composer/2.0', 'packages' => ['acme/meta' => [
    ['name' => 'acme/meta', 'version' => '1.1.0', 'dist' => ['type' => 'zip', 'url' => "file://$tmp/repo2/meta-1.1.0.zip", 'reference' => 'm110']],
    ['version' => '1.0.0', 'dist' => ['type' => 'zip', 'url' => "file://$tmp/repo2/meta-1.0.0.zip", 'reference' => 'm100']],
]]]));
// a path package
@mkdir("$tmp/libs/local/src", 0777, true);
file_put_contents("$tmp/libs/local/composer.json", json_encode(['name' => 'acme/local', 'autoload' => ['psr-4' => ['Acme\\Local\\' => 'src/']]]));
file_put_contents("$tmp/libs/local/src/Hello.php", "<?php\nnamespace Acme\\Local;\n\nfinal class Hello\n{\n    public static function hi(): string\n    {\n        return 'hi from a path package';\n    }\n}\n");

$app = "$tmp/app";
@mkdir($app, 0777, true);
file_put_contents("$app/phpn.json", json_encode([
    'name' => 'test/app',
    'repositories' => [
        ['packagist.org' => false],
        ['type' => 'composer', 'url' => '../repo'],
        ['type' => 'composer', 'url' => "file://$tmp/repo2"],
        ['type' => 'path', 'url' => '../libs/*'],
        ['type' => 'package', 'package' => ['name' => 'acme/inline', 'version' => '0.3.0',
            'dist' => ['type' => 'zip', 'url' => "file://$repo/dists/acme-util-1.0.0.zip", 'reference' => 'inline030']]],
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$in = 'cd ' . escapeshellarg($app) . " && $phpn";

/* ======================= phpn add / install / update / outdated / remove ======================= */

$out = run("$in add acme/http", $code);
$m = readJson("$app/phpn.json");
check('add: resolves transitive dependencies (acme/http 1.2.0 + acme/log 1.1.0)',
    $code === 0 && lockVersions($app) === ['acme/http' => '1.2.0', 'acme/log' => '1.1.0'], $out . "\n" . json_encode(lockVersions($app)));
check('add: writes the default constraint ^1.2 to phpn.json', ($m['require']['acme/http'] ?? null) === '^1.2', json_encode($m['require'] ?? null));
check('add: warns about ext-gmp, not about ext-json or php', str_contains($out, 'requires ext-gmp') && !str_contains($out, 'ext-json') && !str_contains($out, ' php '), $out);
check('add: packages unpacked into vendor/ (top directory stripped)', is_file("$app/vendor/acme/log/src/Logger.php") && is_file("$app/vendor/acme/http/composer.json"));
$lock = readJson("$app/phpn.lock");
$hashes = array_column($lock['packages'], 'content-sha256', 'name');
check('lock: content-hash, dist shasum and content-sha256 of each package',
    strlen($lock['content-hash'] ?? '') === 32 && count(array_filter($hashes, fn ($h) => strlen((string)$h) === 64)) === 2
    && ($lock['packages'][0]['dist']['shasum'] ?? '') !== '', json_encode($lock));
check('download cache in PHPN_PACKAGES_CACHE', count(glob("$tmp/cache/dist/acme/*/*.zip")) === 2);
check('vendor/autoload.php generated for running with PHP', str_contains((string)@file_get_contents("$app/vendor/autoload.php"), '@generated by phpn'));

$out = run("$in add acme/util", $code);
check('add: stable only by default (acme/util 1.0.0, not 2.0.0-beta1)', (lockVersions($app)['acme/util'] ?? '') === '1.0.0', $out);
$out = run("$in add acme/util:^2.0@beta", $code);
check('add vendor/pkg:constraint keeps the constraint and honors @beta',
    (lockVersions($app)['acme/util'] ?? '') === '2.0.0-beta1' && readJson("$app/phpn.json")['require']['acme/util'] === '^2.0@beta', $out);
$out = run("$in add acme/meta:~1.0 acme/local acme/inline --dev", $code);
$v = lockVersions($app);
check('add several, --dev: p2 metadata repository, path and package repositories',
    $code === 0 && ($v['acme/meta'] ?? '') === '1.1.0' && ($v['acme/local'] ?? '') === 'dev-main' && ($v['acme/inline'] ?? '') === '0.3.0'
    && isset(readJson("$app/phpn.json")['require-dev']['acme/meta']), $out . "\n" . json_encode($v));
check('path package is a symlink', is_link("$app/vendor/acme/local"));
$lock = readJson("$app/phpn.lock");
check('dev-only packages are in packages-dev', in_array('acme/meta', array_column($lock['packages-dev'], 'name'), true)
    && !in_array('acme/meta', array_column($lock['packages'], 'name'), true));

// a newer acme/log appears: install keeps the lock, outdated reports it, update takes it
addPkg('acme/log', '1.2.0', ['autoload' => ['psr-4' => ['Acme\\Log\\' => 'src/']]], $logSrc('1.2.0'));
writeRepo();
exec('rm -rf ' . escapeshellarg("$app/vendor"));
$out = run("$in install", $code);
check('install: exactly the locked versions (acme/log stays 1.1.0)', $code === 0 && str_contains((string)@file_get_contents("$app/vendor/acme/log/src/Logger.php"), 'log 1.1.0')
    && str_contains($out, 'Installing from phpn.lock'), $out);
$out = run("$in install", $code);
check('install again: nothing to do', str_contains($out, 'Nothing to install'), $out);
$out = run("$in outdated", $code);
check('outdated lists acme/log 1.1.0 -> 2.0.0', $code === 0 && preg_match('#acme/log\s+1\.1\.0\s+->\s+2\.0\.0#', $out) === 1, $out);
$out = run("$in update acme/log", $code);
$v = lockVersions($app);
check('update vendor/pkg: acme/log 1.2.0 (newest that acme/http ^1.1 allows), others unchanged',
    ($v['acme/log'] ?? '') === '1.2.0' && ($v['acme/http'] ?? '') === '1.2.0' && ($v['acme/meta'] ?? '') === '1.1.0'
    && str_contains((string)@file_get_contents("$app/vendor/acme/log/src/Logger.php"), 'log 1.2.0'), $out);

// conflicting requirement: nothing changes
$before = file_get_contents("$app/phpn.json");
$out = run("$in add acme/log:^2.0", $code);
check('add with a conflict fails and leaves phpn.json alone', $code !== 0 && str_contains($out, 'acme/log') && file_get_contents("$app/phpn.json") === $before, $out);

// tampered lock
$lockFile = "$app/phpn.lock";
$saved = file_get_contents($lockFile);
$l = json_decode($saved, true);
foreach ($l['packages'] as &$pk) {
    if ($pk['name'] === 'acme/log') {
        $pk['content-sha256'] = str_repeat('0', 64);
    }
}
unset($pk);
file_put_contents($lockFile, json_encode($l, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
exec('rm -rf ' . escapeshellarg("$app/vendor/acme/log"));
$out = run("$in install", $code);
check('install verifies content-sha256', $code !== 0 && str_contains($out, 'content-sha256'), $out);
file_put_contents($lockFile, $saved);
run("$in install");

// a stale lock (phpn.json edited by hand) is resolved again, keeping locked versions
$m = readJson("$app/phpn.json");
$m['require']['acme/log'] = '^1.0';
file_put_contents("$app/phpn.json", json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$out = run("$in install", $code);
check('install with a stale lock re-resolves and keeps locked versions', $code === 0 && str_contains($out, 'out of date') && (lockVersions($app)['acme/log'] ?? '') === '1.2.0', $out);

$out = run("$in remove acme/http acme/log", $code);
$v = lockVersions($app);
check('remove: package and its now unused dependency leave the lock and vendor/',
    $code === 0 && !isset($v['acme/http']) && !isset($v['acme/log']) && !is_dir("$app/vendor/acme/http") && !is_dir("$app/vendor/acme/log")
    && !isset(readJson("$app/phpn.json")['require']['acme/http']), $out . "\n" . json_encode($v));
$out = run("$in remove acme/nope", $code);
check('remove of a package that is not required is an error', $code !== 0, $out);

// the older {"path": ...} form still works
$legacy = "$tmp/legacy";
@mkdir($legacy, 0777, true);
file_put_contents("$legacy/phpn.json", json_encode(['repositories' => [['packagist.org' => false]], 'require' => ['acme/local' => ['path' => '../libs/local']]]));
$out = run('cd ' . escapeshellarg($legacy) . " && $phpn install", $code);
check('{"path": ...} requirement', $code === 0 && is_link("$legacy/vendor/acme/local"), $out);

// a git repository: {"type": "vcs"} (tags and branches) and the older {"git": ..., "ref": ...} form
$gitlib = "$tmp/gitlib";
@mkdir("$gitlib/src", 0777, true);
$git = fn (string $args) => run('git -C ' . escapeshellarg($gitlib) . ' -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false ' . $args);
run('git init -q -b main ' . escapeshellarg($gitlib));
file_put_contents("$gitlib/composer.json", json_encode(['name' => 'acme/gitlib', 'autoload' => ['psr-4' => ['Acme\\Git\\' => 'src/']]]));
file_put_contents("$gitlib/.gitattributes", "/tests export-ignore\n");
@mkdir("$gitlib/tests");
file_put_contents("$gitlib/tests/T.php", '<?php');
foreach (['1.0.0', '1.1.0', 'unreleased'] as $ver) {
    file_put_contents("$gitlib/src/V.php", "<?php\nnamespace Acme\\Git;\nconst V = '$ver';\n");
    $git('add -A');
    $git("commit -q -m $ver");
    if ($ver !== 'unreleased') {
        $git("tag v$ver");
    }
}
$vcsApp = "$tmp/vcsapp";
@mkdir($vcsApp, 0777, true);
file_put_contents("$vcsApp/phpn.json", json_encode(['repositories' => [['packagist.org' => false], ['type' => 'vcs', 'url' => $gitlib]]]));
$inVcs = 'cd ' . escapeshellarg($vcsApp) . " && $phpn";
$out = run("$inVcs add acme/gitlib", $code);
check('vcs repository: newest tag (v1.1.0), files from git archive (export-ignore honored)',
    $code === 0 && (lockVersions($vcsApp)['acme/gitlib'] ?? '') === 'v1.1.0' && str_contains((string)@file_get_contents("$vcsApp/vendor/acme/gitlib/src/V.php"), "'1.1.0'")
    && !is_dir("$vcsApp/vendor/acme/gitlib/tests"), $out);
$out = run("$inVcs add acme/gitlib:dev-main", $code);
check('vcs repository: dev-main branch', $code === 0 && (lockVersions($vcsApp)['acme/gitlib'] ?? '') === 'dev-main'
    && str_contains((string)@file_get_contents("$vcsApp/vendor/acme/gitlib/src/V.php"), 'unreleased'), $out);
$gitApp = "$tmp/gitapp";
@mkdir($gitApp, 0777, true);
file_put_contents("$gitApp/phpn.json", json_encode(['repositories' => [['packagist.org' => false]], 'require' => ['acme/gitlib' => ['git' => $gitlib, 'ref' => 'v1.0.0']]]));
$out = run('cd ' . escapeshellarg($gitApp) . " && $phpn install", $code);
check('{"git": ..., "ref": ...} requirement', $code === 0 && str_contains((string)@file_get_contents("$gitApp/vendor/acme/gitlib/src/V.php"), "'1.0.0'"), $out);

/* ======================= AOT build of a program using packages ======================= */

if (!$quick) {
    $proj = "$tmp/proj";
    @mkdir($proj, 0777, true);
    file_put_contents("$proj/phpn.json", json_encode(['repositories' => [['packagist.org' => false], ['type' => 'composer', 'url' => '../repo'], ['type' => 'path', 'url' => '../libs/*']]]));
    $out = run('cd ' . escapeshellarg($proj) . " && $phpn add acme/http acme/fmt acme/local", $code);
    check('project for the build installed', $code === 0, $out);
    file_put_contents("$proj/main.php", <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';

use Acme\Fmt\Money;
use Acme\Fmt\Mapped\Table;
use Acme\Http\Client;
use Acme\Local\Hello;

echo (new Client())->get('/users'), "\n";
echo new Money(123456), "\n";
echo Legacy_Upper::apply('psr-0 works'), "\n";
echo Table::row(['classmap', 'works']), "\n";
echo Hello::hi(), "\n";
echo strlen('files autoload kept the builtin'), "\n";
PHP);
    $expected = run("$refPhp " . escapeshellarg("$proj/main.php"));
    $out = run("$phpn build " . escapeshellarg("$proj/main.php") . ' -o ' . escapeshellarg("$proj/app"), $code);
    $got = $code === 0 ? run(escapeshellarg("$proj/app")) : $out;
    check('AOT build matches PHP (psr-4, psr-0, classmap, files, path package, vendor/autoload.php)', $code === 0 && $got === $expected,
        "expected:\n$expected\ngot:\n$got");
}

/* ============ real packages: twig (eval) and carbon (dynamic include) — needs Packagist or the package cache ============ */

if (!$quick && !in_array('--no-real', $argv, true)) {
    $realCache = getenv('PHPN_REAL_PACKAGES_CACHE') ?: ((getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/phpn/packages');
    $env = 'PHPN_NO_PACKAGIST= PHPN_PACKAGES_CACHE=' . escapeshellarg($realCache) . ' ';
    // $manifest null: $files has the project's own phpn.json (and phpn.lock)
    $real = function (string $name, ?array $manifest, array $files, string $label, ?callable $adjust = null) use ($tmp, $phpn, $env, $refPhp) {
        $dir = "$tmp/real-$name";
        foreach ($files as $f => $src) {
            @mkdir(dirname("$dir/$f"), 0777, true);
            file_put_contents("$dir/$f", $src);
        }
        if ($manifest !== null) {
            $manifest['config']['platform']['php'] = '8.3';
            file_put_contents("$dir/phpn.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        $out = run('cd ' . escapeshellarg($dir) . " && $env$phpn install", $code);
        if ($code !== 0) {
            echo "skip $label (packages not available offline)\n";
            return;
        }
        $expected = run('cd ' . escapeshellarg($dir) . " && $refPhp main.php");
        $bin = is_dir("$dir/app") ? 'app-bin' : 'app';   // a Laravel project has an app/ directory
        $out = run('cd ' . escapeshellarg($dir) . " && $phpn build main.php -o $bin", $code);
        $got = $code === 0 ? run('cd ' . escapeshellarg($dir) . " && ./$bin") : $out;
        if ($adjust !== null) {
            [$expected, $got] = $adjust($expected, $got);
        }
        check($label, $code === 0 && $got === $expected, "expected:\n$expected\ngot:\n$got");
    };

    $real('twig', ['require' => ['twig/twig' => '^3.20'], 'extra' => ['phpn' => ['twig' => ['environment' => 'twig.php']]]], [
        'templates/base.html.twig' => <<<'TWIG'
<!doctype html>
<html><head><title>{% block title %}Default{% endblock %}</title></head>
<body>
{% block nav %}<nav>home</nav>{% endblock %}
{% block body %}{% endblock %}
<footer>{{ footer|default('(c) phpn') }}</footer>
</body></html>

TWIG,
        'templates/page.html.twig' => <<<'TWIG'
{% extends 'base.html.twig' %}
{% import 'partials/macros.html.twig' as m %}
{% block title %}{{ title|upper }} - {{ parent() }}{% endblock %}
{% block body %}
<ul>
{% for u in users %}
  <li class="{{ loop.index is odd ? 'odd' : 'even' }}">{{ loop.index }}/{{ loop.length }}. {{ u.name|title }} ({{ u.age }}) {{ u.bio }}{% if loop.last %} [last]{% endif %}</li>
{% else %}
  <li>none</li>
{% endfor %}
</ul>
{% set total = users|map(u => u.age)|reduce((a, b) => a + b, 0) %}
total age: {{ total }}, avg {{ (total / users|length)|round(1) }}
{{ items|join(', ') }} | {{ items|length }} | {{ items|reverse|first }} | {{ items|slice(1, 2)|join('+') }}
{{ raw|raw }} {{ raw }} {{ price|number_format(2, '.', ',') }} {{ 'a & b'|e }} {{ name|lower|capitalize }}
{{ "%s has %d items"|format(name, items|length) }} {{ text|striptags|trim }} {{ text|length > 5 ? 'long' : 'short' }}
{% for k, v in map %}{{ k }}={{ v }}{{ not loop.last ? ';' }}{% endfor %}
{% for i in 1..3 %}{{ i }}{% endfor %} {{ range(0, 10, 5)|join(',') }} {{ users|column('name')|sort|join(',') }}
{{ m.badge('new', 'green') }}
{% include 'partials/card.html.twig' with {heading: 'Card <1>', body: 'B&B'} %}
{% autoescape false %}{{ raw }}{% endautoescape %}
{{ data|json_encode|raw }} {{ 'hello world'|split(' ')|last }} {{ max(3, 9, 2) }} {{ 'x'|repeat_it }}
{% endblock %}

TWIG,
        'templates/partials/macros.html.twig' => "{% macro badge(label, color = 'grey') %}<span class=\"badge badge-{{ color }}\">{{ label|upper }}</span>{% endmacro %}\n",
        'templates/partials/card.html.twig' => "<div class=\"card\"><h2>{{ heading }}</h2><p>{{ body }}</p></div>\n",
        'twig.php' => <<<'PHP'
<?php
require_once __DIR__ . '/vendor/autoload.php';

$twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/templates'), ['autoescape' => 'html']);
$twig->addFilter(new \Twig\TwigFilter('repeat_it', fn (string $s) => str_repeat($s, 3)));
return $twig;
PHP,
        'main.php' => <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';

$twig = require __DIR__ . '/twig.php';
echo $twig->render('page.html.twig', [
    'title' => 'users list',
    'users' => [['name' => 'ann lee', 'age' => 31, 'bio' => '<b>hi</b>'], ['name' => 'bob', 'age' => 42, 'bio' => 'a & b']],
    'items' => ['x', 'y', 'z'],
    'raw' => '<i>raw</i>',
    'price' => 1234.5,
    'name' => 'WORLD',
    'text' => '  <p>Hello</p> ',
    'map' => ['a' => 1, 'b' => 2],
    'data' => ['k' => [1, 2]],
]);
echo $twig->render('partials/card.html.twig', ['heading' => 'Solo', 'body' => '<x>']);
// templates made at run time: twig compiles them to PHP, which runs in the eval() interpreter linked into the program
echo $twig->createTemplate('Hello {{ name }}!')->render(['name' => 'World']), "\n";
$tpl = $twig->createTemplate(<<<'TWIG'
{% for u in users %}{{ loop.index }}:{{ u.name|title|repeat_it }}{% if not loop.last %}, {% endif %}{% endfor %}
{% set total = users|map(u => u.age)|reduce((a, b) => a + b, 0) %}{{ total }} {{ bio }} {{ bio|raw }} {{ 1234.5|number_format(1) }}
{% macro tag(x) %}<{{ x }}>{% endmacro %}{{ _self.tag('m') }} {% block b %}{{ users|length }}{% endblock %}
TWIG);
foreach (['ann', 'bob'] as $who) {
    echo $tpl->render(['users' => [['name' => $who, 'age' => 30], ['name' => 'eve', 'age' => 12]], 'bio' => '<b>&</b>']), "\n";
}
PHP,
    ], 'twig: templates compiled at build time render as in PHP (extends, blocks, macros, include, loops, filters, autoescape); templates made at run time (createTemplate) run in the eval() interpreter');

    $real('carbon', [
        'require' => ['nesbot/carbon' => '^3.8'],
        'extra' => ['phpn' => ['include' => ['vendor/nesbot/carbon/src/Carbon/Lang/{en,uz,ru,de}.php']]],
    ], ['main.php' => <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';

use Carbon\Carbon;
use Carbon\CarbonInterval;

$now = Carbon::create(2024, 3, 15, 12, 0, 0, 'UTC');
Carbon::setTestNow($now);
$past = $now->copy()->subDays(3);
$future = $now->copy()->addHours(5);
foreach (['en', 'uz', 'ru', 'de'] as $loc) {
    $d = $past->copy()->locale($loc);
    echo "$loc: ", $d->diffForHumans(), ' | ', $d->isoFormat('dddd, D MMMM YYYY'), ' | ',
        $future->copy()->locale($loc)->diffForHumans(), ' | ',
        $now->copy()->locale($loc)->subMonths(2)->diffForHumans(['parts' => 2]), ' | ',
        $d->translatedFormat('l j F'), ' | ', $d->isoFormat('LLLL'), ' | ',
        CarbonInterval::create(0, 0, 0, 1, 2, 30)->locale($loc)->forHumans(), ' | ',
        $d->locale($loc)->minDayName, "\n";
}
echo Carbon::parse('2024-02-29 10:00', 'UTC')->addYear()->toDateTimeString(), "\n";
PHP], 'carbon: translated diffForHumans / isoFormat / translatedFormat / forHumans (en, uz, ru, de) as in PHP');

    // Laravel components (docs/language/laravel-compat.md); the program is in tests/packages/laravel. symfony/clock and
    // symfony/translation are pinned to 7.x because 8.x needs PHP 8.4. Building it takes several minutes.
    $fixture = __DIR__ . '/packages/laravel';
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $files[substr($f->getPathname(), strlen($fixture) + 1)] = file_get_contents($f->getPathname());
    }
    $real('laravel', [
        'require' => [
            'illuminate/collections' => '^11.0', 'illuminate/support' => '^11.0', 'illuminate/container' => '^11.0',
            'illuminate/events' => '^11.0', 'illuminate/validation' => '^11.0', 'illuminate/translation' => '^11.0',
            'illuminate/view' => '^11.0', 'symfony/clock' => '^7.0', 'symfony/translation' => '^7.0',
            'symfony/http-foundation' => '^7.0', 'symfony/mime' => '^7.0', 'symfony/finder' => '^7.0',
        ],
        'eval' => 'interpreter',
    ], $files, 'laravel: collections, Str/Arr/Carbon, container (autowiring, contextual binding), events, validation, Blade views (run time, eval() interpreter) as in PHP');

    // A small Laravel application (tests/packages/laravel-app): routing + HTTP kernel with middleware, controllers, route
    // model binding, JSON responses, Blade layouts and class/anonymous components, validation, Eloquent on in-memory
    // SQLite. phpn.lock pins every package (resolved for PHP 8.3, so the same versions install on newer PHP too).
    $fixture = __DIR__ . '/packages/laravel-app';
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($fixture) + 1);
        if (!str_starts_with($rel, 'vendor/') && !str_starts_with($rel, 'storage/') && $rel !== 'dbg.php') {
            $files[$rel] = file_get_contents($f->getPathname());
        }
    }
    $real('laravel-app', null, $files, 'laravel-app: a Laravel application (routes, middleware, controllers, model binding, Blade components, validation, Eloquent/SQLite) answers 27 requests as in PHP');
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
