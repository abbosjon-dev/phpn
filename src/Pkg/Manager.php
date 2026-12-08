<?php

declare(strict_types=1);

namespace Phpn\Pkg;

use Phpn\CompileError;
use Phpn\Compiler\Builtins;

/**
 * The package manager behind `phpn add | remove | update | install | outdated` (docs/tools/packages.md).
 *
 * phpn.json (or composer.json) "require" / "require-dev" hold constraints ("^1.2") or the older {"path": ...} /
 * {"git": ..., "ref": ...} forms; "repositories" adds sources in front of Packagist. phpn.lock has the composer.lock
 * layout: the exact versions, dist/source references, dist shasum and content-sha256 (a hash of the installed files)
 * of every package. Packages go to vendor/<vendor>/<name>/ and are recorded in vendor/phpn-installed.json.
 */
final class Manager
{
    public const LOCK = 'phpn.lock';
    public const INSTALLED = 'vendor/phpn-installed.json';

    /** @var string[] output lines */
    public array $log = [];
    private Http $http;
    private ?Pool $pool = null;
    private string $manifestFile;
    private string $lockName = self::LOCK;

    public function __construct(public readonly string $root, private readonly bool $quiet = false)
    {
        $this->http = new Http();
        $this->manifestFile = is_file("$root/phpn.json") || !is_file("$root/composer.json") ? "$root/phpn.json" : "$root/composer.json";
    }

    private function say(string $line): void
    {
        $this->log[] = $line;
        if (!$this->quiet) {
            echo $line, "\n";
        }
    }

    private function warn(string $line): void
    {
        $this->log[] = "warning: $line";
        if (!$this->quiet) {
            fwrite(STDERR, (stream_isatty(STDERR) && getenv('NO_COLOR') === false ? "\033[33mwarning:\033[0m" : 'warning:') . " $line\n");
        }
    }

    /* ======================= manifest and lock ======================= */

    public function manifest(): array
    {
        if (!is_file($this->manifestFile)) {
            return [];
        }
        $m = json_decode((string)file_get_contents($this->manifestFile), true);
        if (!is_array($m)) {
            throw new CompileError('JSON error: ' . json_last_error_msg(), $this->manifestFile);
        }
        return $m;
    }

    private function writeManifest(array $m): void
    {
        foreach (['require', 'require-dev'] as $k) {
            if (isset($m[$k]) && $m[$k] === []) {
                unset($m[$k]);
            }
        }
        file_put_contents($this->manifestFile, self::json($m));
    }

    public static function json(mixed $data): string
    {
        $data = self::objects($data);
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** empty maps stay {} (require, autoload, ...) */
    private static function objects(mixed $v, string $key = ''): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        $maps = ['require', 'require-dev', 'autoload', 'psr-4', 'psr-0', 'provide', 'replace', 'conflict', 'stability-flags',
            'platform', 'platform-dev', 'extra', 'config', 'suggest'];
        if ($v === [] && in_array($key, $maps, true)) {
            return new \stdClass();
        }
        foreach ($v as $k => $x) {
            $v[$k] = self::objects($x, is_string($k) ? $k : $key . '[]');
        }
        return $v;
    }

    public function lock(): ?array
    {
        $f = "$this->root/" . self::LOCK;
        if (!is_file($f)) {
            // a Composer project: composer.lock has the same layout
            $f = "$this->root/composer.lock";
            $this->lockName = 'composer.lock';
            if (!is_file($f)) {
                return null;
            }
        }
        $l = json_decode((string)file_get_contents($f), true);
        if (!is_array($l) || !array_is_list($l['packages'] ?? null)) {
            return null; // the lock format of older phpn versions: resolve again
        }
        return $l;
    }

    /** md5 of everything in the manifest that changes the resolution */
    public function contentHash(array $m): string
    {
        $rel = [];
        foreach (['require', 'require-dev', 'repositories', 'minimum-stability', 'prefer-stable', 'conflict', 'replace', 'provide'] as $k) {
            if (isset($m[$k])) {
                $rel[$k] = $m[$k];
            }
        }
        if (isset($m['config']['platform'])) {
            $rel['config'] = ['platform' => $m['config']['platform']];
        }
        self::ksortDeep($rel);
        return md5(json_encode($rel, JSON_UNESCAPED_SLASHES));
    }

    private static function ksortDeep(array &$a): void
    {
        if (!array_is_list($a)) {
            ksort($a);
        }
        foreach ($a as &$v) {
            if (is_array($v)) {
                self::ksortDeep($v);
            }
        }
    }

    /* ======================= repositories ======================= */

    public function pool(?array $m = null): Pool
    {
        if ($this->pool !== null) {
            return $this->pool;
        }
        $m ??= $this->manifest();
        $repos = [];
        $packagist = !getenv('PHPN_NO_PACKAGIST');
        foreach ((array)($m['repositories'] ?? []) as $key => $cfg) {
            if (!is_array($cfg)) {
                if ($cfg === false && in_array($key, ['packagist', 'packagist.org'], true)) {
                    $packagist = false;
                }
                continue;
            }
            if (count($cfg) === 1 && (($cfg['packagist.org'] ?? null) === false || ($cfg['packagist'] ?? null) === false)) {
                $packagist = false;
                continue;
            }
            $repos[] = Repository::fromConfig($cfg, $this->root, $this->http);
        }
        if ($packagist) {
            $repos[] = new ComposerRepository(getenv('PHPN_PACKAGIST_URL') ?: 'https://repo.packagist.org', $this->http);
        }
        return $this->pool = new Pool($repos);
    }

    /* ======================= resolution ======================= */

    /**
     * @param array<string, string>|null $preferred locked versions to keep when possible
     * @param array<string, array{string, bool}> $extra requirements not (yet) in the manifest: name => [constraint, dev]
     * @return array{packages: list<array>, packages-dev: list<array>, all: array<string, array>}
     */
    private function resolve(array $m, array $preferred, bool $dev = true, array $extra = []): array
    {
        $requires = [];
        $fixed = [];
        $flags = [];
        $direct = [];
        foreach (['require', 'require-dev'] as $section) {
            if ($section === 'require-dev' && !$dev) {
                continue;
            }
            foreach ((array)($m[$section] ?? []) as $name => $spec) {
                $lc = strtolower((string)$name);
                if ($section === 'require') {
                    $direct[$lc] = true;
                }
                if (is_array($spec)) {
                    $fixed[$lc] = $this->fixedRecord($lc, $spec);
                    $requires[$lc] = '*';
                    continue;
                }
                $requires[$lc] = isset($requires[$lc]) ? $requires[$lc] . ', ' . $spec : (string)$spec;
                if (($s = Semver::constraintStability((string)$spec)) !== null) {
                    $flags[$lc] = $s;
                }
            }
        }
        foreach ($extra as $name => [$c, $isDev]) {
            $requires[$name] = $c;
            if (!$isDev) {
                $direct[$name] = true;
            }
            if (($s = Semver::constraintStability($c)) !== null) {
                $flags[$name] = $s;
            }
        }
        $min = strtolower((string)($m['minimum-stability'] ?? 'stable'));
        if (!isset(Semver::STABILITIES[$min])) {
            throw new CompileError("minimum-stability: unknown value \"$min\" (stable, RC, beta, alpha, dev)");
        }
        // "php" requirements are checked against config.platform.php, or else against the PHP version phpn-built
        // programs report (PHP_VERSION), not the PHP that runs phpn
        $platformPhp = isset($m['config']['platform']['php']) ? (string)$m['config']['platform']['php'] : null;
        $solver = new Solver($this->pool($m), $min, (bool)($m['prefer-stable'] ?? false), $flags, $preferred, $fixed,
            $platformPhp ?? Builtins::CONSTANTS['PHP_VERSION'][1], $platformPhp === null ? 'phpn implements PHP' : 'config.platform.php is');
        $all = $solver->solve($requires);
        // runtime packages: reachable from "require"; the rest only from "require-dev"
        $runtime = [];
        $stack = array_keys($direct);
        while ($stack) {
            $n = array_pop($stack);
            if (isset($runtime[$n]) || !isset($all[$n])) {
                continue;
            }
            $runtime[$n] = true;
            foreach (array_keys((array)($all[$n]['require'] ?? [])) as $d) {
                $stack[] = strtolower((string)$d);
            }
        }
        $this->checkPlatform($m, $all);
        $packages = $packagesDev = [];
        foreach ($all as $n => $r) {
            if (isset($runtime[$n])) {
                $packages[] = $r;
            } else {
                $packagesDev[] = $r;
            }
        }
        return ['packages' => $packages, 'packages-dev' => $packagesDev, 'all' => $all];
    }

    /** ext-* requirements phpn cannot satisfy: a warning, not an error (the code may never call into it) */
    private function checkPlatform(array $m, array $all): void
    {
        $provided = [];
        foreach ($all as $r) {
            foreach (['provide', 'replace'] as $k) {
                foreach (array_keys((array)($r[$k] ?? [])) as $n) {
                    $provided[strtolower((string)$n)] = true;
                }
            }
        }
        $sources = ['your phpn.json' => $m];
        foreach ($all as $n => $r) {
            $sources[$n] = $r;
        }
        foreach ($sources as $who => $r) {
            foreach (array_keys((array)($r['require'] ?? [])) as $n) {
                $n = strtolower((string)$n);
                if (str_starts_with($n, 'ext-') && !isset($provided[$n]) && !Builtins::hasExtension(substr($n, 4))) {
                    $this->warn("$who requires $n, which phpn does not support — code paths that use it will fail");
                }
            }
        }
    }

    /** {"path": "../lib"} or {"git": url, "ref": "v1.0"} requirement */
    private function fixedRecord(string $name, array $spec): array
    {
        if (isset($spec['path'])) {
            $dir = realpath(str_starts_with($spec['path'], '/') ? $spec['path'] : "$this->root/{$spec['path']}");
            if ($dir === false) {
                throw new CompileError("$name: directory not found: {$spec['path']}");
            }
            $mf = is_file("$dir/phpn.json") ? "$dir/phpn.json" : "$dir/composer.json";
            $pm = is_file($mf) ? (array)json_decode((string)file_get_contents($mf), true) : [];
            return ['name' => $name, 'version' => 'dev-path', 'version_normalized' => 'dev-path', 'phpn-fixed' => true,
                'dist' => ['type' => 'path', 'url' => str_starts_with($spec['path'], '/') ? $dir : rtrim($spec['path'], '/'), 'reference' => null], 'transport-options' => ['symlink' => true]]
                + array_intersect_key($pm, array_flip(['require', 'autoload', 'provide', 'replace', 'type', 'description']));
        }
        if (isset($spec['git'])) {
            $ref = $spec['ref'] ?? 'HEAD';
            $commit = Git::resolve((string)$spec['git'], (string)$ref);
            $mirror = Git::mirror((string)$spec['git'], false);
            $json = Git::run(['-C', $mirror, 'show', "$commit:composer.json"], false) ?: Git::run(['-C', $mirror, 'show', "$commit:phpn.json"], false);
            $pm = (array)json_decode($json, true);
            $version = $ref !== 'HEAD' && preg_match('/^v?\d+(\.\d+)*$/', (string)$ref) ? (string)$ref : 'dev-' . ($ref === 'HEAD' ? 'default' : $ref);
            return ['name' => $name, 'version' => $version, 'version_normalized' => Semver::normalize($version), 'phpn-fixed' => true,
                'source' => ['type' => 'git', 'url' => (string)$spec['git'], 'reference' => $commit]]
                + array_intersect_key($pm, array_flip(['require', 'autoload', 'provide', 'replace', 'type', 'description']));
        }
        throw new CompileError("$name: a requirement is a constraint string (\"^1.0\") or {\"path\": ...} / {\"git\": ..., \"ref\": ...}");
    }

    /** @return array<string, string> name => normalized version, from the lock */
    private static function lockedVersions(?array $lock, array $except = []): array
    {
        $out = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) {
            $n = strtolower((string)$p['name']);
            foreach ($except as $pat) {
                if (fnmatch(strtolower($pat), $n)) {
                    continue 2;
                }
            }
            $out[$n] = $p['version_normalized'] ?? Semver::normalize((string)$p['version']);
        }
        return $out;
    }

    /* ======================= commands ======================= */

    /** phpn install: exactly what phpn.lock says (resolves first when there is no lock or phpn.json changed) */
    public function install(bool $dev = true): array
    {
        $m = $this->manifest();
        $lock = $this->lock();
        if ($lock !== null && ($lock['content-hash'] ?? '') === $this->contentHash($m)) {
            $this->say('Installing from ' . self::LOCK);
            $this->installLocked($lock, $dev, false);
            return $this->log;
        }
        if ($lock !== null) {
            $this->warn($this->lockName . ' is out of date with ' . basename($this->manifestFile) . ' — resolving again (locked versions are kept where possible)');
        } else {
            $this->say('No ' . self::LOCK . ' — resolving dependencies');
        }
        $this->resolveAndInstall($m, self::lockedVersions($lock), $dev, $lock);
        return $this->log;
    }

    /** phpn update [names]: newest allowed versions (only of the named packages when given; wildcards allowed) */
    public function update(array $names = [], bool $dev = true): array
    {
        $m = $this->manifest();
        $lock = $this->lock();
        $preferred = $names === [] ? [] : self::lockedVersions($lock, $names);
        if ($names !== []) {
            $known = array_keys(self::lockedVersions($lock));
            foreach ($names as $n) {
                if (!array_filter($known, fn ($k) => fnmatch(strtolower($n), $k))) {
                    $this->warn("$n is not installed");
                }
            }
        }
        $this->resolveAndInstall($m, $preferred, $dev, $lock);
        return $this->log;
    }

    /** phpn add vendor/pkg[:constraint] ... [--dev] */
    public function add(array $specs, bool $dev = false): array
    {
        $m = $this->manifest();
        $lock = $this->lock();
        $extra = [];
        $explicit = [];
        foreach ($specs as $spec) {
            [$name, $c] = self::parseSpec($spec);
            Semver::parse($c ?? '*');
            $extra[$name] = [$c ?? '*', $dev];
            $explicit[$name] = $c;
        }
        $section = $dev ? 'require-dev' : 'require';
        $other = $dev ? 'require' : 'require-dev';
        // drop the packages being added from the manifest copy used for resolution: their new constraint replaces it
        $mr = $m;
        foreach (array_keys($extra) as $name) {
            foreach ([$section, $other] as $s) {
                foreach (array_keys((array)($mr[$s] ?? [])) as $k) {
                    if (strtolower((string)$k) === $name) {
                        unset($mr[$s][$k]);
                    }
                }
            }
        }
        $preferred = self::lockedVersions($lock, array_keys($extra));
        $res = $this->resolve($mr, $preferred, true, $extra);
        foreach ($explicit as $name => $c) {
            $r = $res['all'][$name] ?? null;
            if ($r === null) {
                continue; // provided by another package
            }
            $constraint = $c ?? Semver::defaultConstraint((string)$r['version'], $r['version_normalized']);
            foreach ([$section, $other] as $s) {
                foreach (array_keys((array)($m[$s] ?? [])) as $k) {
                    if (strtolower((string)$k) === $name) {
                        unset($m[$s][$k]);
                    }
                }
            }
            $m[$section][$r['name'] ?? $name] = $constraint;
            $this->say("Using version $constraint for $name");
        }
        $this->finish($m, $res, true, $lock);
        $this->writeManifest($m);
        $this->writeLock($m, $res);
        return $this->log;
    }

    /** phpn remove vendor/pkg ... */
    public function remove(array $names): array
    {
        $m = $this->manifest();
        $lock = $this->lock();
        foreach ($names as $name) {
            $lc = strtolower($name);
            $found = false;
            foreach (['require', 'require-dev'] as $s) {
                foreach (array_keys((array)($m[$s] ?? [])) as $k) {
                    if (strtolower((string)$k) === $lc) {
                        unset($m[$s][$k]);
                        $found = true;
                    }
                }
            }
            if (!$found) {
                throw new CompileError("$name is not required in " . basename($this->manifestFile));
            }
        }
        $res = $this->resolve($m, self::lockedVersions($lock), true);
        $this->finish($m, $res, true, $lock);
        $this->writeManifest($m);
        $this->writeLock($m, $res);
        return $this->log;
    }

    /**
     * phpn outdated: locked versions against the newest ones.
     * @return list<array{name: string, current: string, compatible: ?string, latest: string, direct: bool}>
     */
    public function outdated(bool $directOnly = false): array
    {
        $m = $this->manifest();
        $lock = $this->lock() ?? throw new CompileError('no ' . self::LOCK . ' — run phpn install first');
        $direct = [];
        foreach (['require', 'require-dev'] as $s) {
            foreach ((array)($m[$s] ?? []) as $k => $c) {
                $direct[strtolower((string)$k)] = is_string($c) ? $c : null;
            }
        }
        $min = strtolower((string)($m['minimum-stability'] ?? 'stable'));
        $rows = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) {
            $name = strtolower((string)$p['name']);
            $isDirect = array_key_exists($name, $direct);
            if (($directOnly && !$isDirect) || ($p['dist']['type'] ?? '') === 'path' || !empty($p['phpn-fixed'])) {
                continue;
            }
            $cur = $p['version_normalized'] ?? Semver::normalize((string)$p['version']);
            $stab = Semver::STABILITIES[Semver::stability($cur)] > Semver::STABILITIES[$min] ? Semver::stability($cur) : $min;
            $versions = array_filter(
                $this->pool($m)->versions($name, Semver::isBranch($cur)),
                fn ($r) => !isset($r['alias-of']) && Semver::STABILITIES[Semver::stability($r['version_normalized'])] <= Semver::STABILITIES[$stab],
            );
            $versions = Solver::sortDesc(array_values($versions));
            if ($versions === []) {
                continue;
            }
            $latest = $versions[0];
            $compatible = null;
            if ($isDirect && $direct[$name] !== null) {
                foreach ($versions as $r) {
                    if (Semver::satisfies($r['version_normalized'], $direct[$name])) {
                        $compatible = $r['version'];
                        break;
                    }
                }
            }
            if (Semver::isBranch($cur)) {
                $newer = ($latest['source']['reference'] ?? $latest['dist']['reference'] ?? null) !== ($p['source']['reference'] ?? $p['dist']['reference'] ?? null);
            } else {
                $newer = Semver::compare($latest['version_normalized'], $cur) > 0;
            }
            if ($newer) {
                $rows[] = ['name' => (string)$p['name'], 'current' => (string)$p['version'], 'compatible' => $compatible,
                    'latest' => (string)$latest['version'], 'direct' => $isDirect];
            }
        }
        return $rows;
    }

    public static function parseSpec(string $spec): array
    {
        if (!preg_match('#^([a-z0-9_.-]+/[a-z0-9_.-]+)(?:[:=@ ](.+))?$#i', trim($spec), $mm)) {
            throw new CompileError("invalid package \"$spec\" (expected vendor/name or vendor/name:constraint)");
        }
        $c = isset($mm[2]) ? trim($mm[2]) : null;
        return [strtolower($mm[1]), $c === '' ? null : $c];
    }

    /* ======================= installing ======================= */

    private function resolveAndInstall(array $m, array $preferred, bool $dev, ?array $lock): void
    {
        $res = $this->resolve($m, $preferred, true);
        $this->finish($m, $res, $dev, $lock);
        $this->writeLock($m, $res);
    }

    /** print the changes against the old lock, install, keep content hashes in $res */
    private function finish(array $m, array &$res, bool $dev, ?array $lock): void
    {
        $old = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) {
            $old[strtolower((string)$p['name'])] = $p;
        }
        $ops = [];
        foreach ($res['all'] as $n => $r) {
            $o = $old[$n] ?? null;
            if ($o === null) {
                $ops[] = "  - Locking $r[name] ($r[version])";
            } elseif (($o['version'] ?? '') !== $r['version'] || self::ref($o) !== self::ref($r)) {
                $from = $o['version_normalized'] ?? Semver::normalize((string)$o['version']);
                $verb = Semver::compare($r['version_normalized'], $from) < 0 ? 'Downgrading' : 'Upgrading';
                $ops[] = "  - $verb $r[name] ($o[version] => $r[version])";
            } elseif (isset($o['content-sha256'])) {
                // same version: keep the recorded content hash
                $res['all'][$n]['content-sha256'] = $o['content-sha256'];
            }
        }
        foreach ($old as $n => $o) {
            if (!isset($res['all'][$n])) {
                $ops[] = "  - Removing $o[name] ($o[version])";
            }
        }
        if ($ops) {
            $this->say('Lock file operations:');
            array_map($this->say(...), $ops);
        } else {
            $this->say('Nothing to modify in the lock file');
        }
        $lockData = $this->lockData($m, $res);
        $hashes = $this->installLocked($lockData, $dev, true);
        foreach ($hashes as $n => $h) {
            $res['all'][$n]['content-sha256'] = $h;
        }
    }

    private static function ref(array $r): ?string
    {
        return $r['dist']['reference'] ?? $r['source']['reference'] ?? null;
    }

    private const LOCK_KEYS = ['name', 'version', 'version_normalized', 'source', 'dist', 'require', 'provide', 'replace', 'conflict',
        'suggest', 'type', 'autoload', 'extra', 'license', 'description', 'time', 'transport-options', 'phpn-alias', 'phpn-fixed',
        'content-sha256'];

    private function lockData(array $m, array $res): array
    {
        $pick = function (array $r) use ($res): array {
            $r = $res['all'][strtolower((string)$r['name'])] ?? $r;
            $out = [];
            foreach (self::LOCK_KEYS as $k) {
                if (array_key_exists($k, $r) && $r[$k] !== null) {
                    $out[$k] = $r[$k];
                }
            }
            if (isset($out['extra'])) {
                $out['extra'] = array_intersect_key((array)$out['extra'], ['branch-alias' => 1]);
                if ($out['extra'] === []) {
                    unset($out['extra']);
                }
            }
            return $out;
        };
        $flags = [];
        foreach (['require', 'require-dev'] as $s) {
            foreach ((array)($m[$s] ?? []) as $n => $c) {
                if (is_string($c) && ($st = Semver::constraintStability($c)) !== null) {
                    $flags[strtolower((string)$n)] = $st;
                }
            }
        }
        return [
            '_readme' => ['This file locks the dependencies of your project to a known state',
                'Read more about it at docs/tools/packages.md', 'This file is @generated by phpn'],
            'content-hash' => $this->contentHash($m),
            'packages' => array_map($pick, $res['packages']),
            'packages-dev' => array_map($pick, $res['packages-dev']),
            'minimum-stability' => strtolower((string)($m['minimum-stability'] ?? 'stable')),
            'stability-flags' => $flags,
            'prefer-stable' => (bool)($m['prefer-stable'] ?? false),
            'platform' => array_filter((array)($m['require'] ?? []), fn ($k) => Solver::isPlatform((string)$k), ARRAY_FILTER_USE_KEY),
            'platform-dev' => array_filter((array)($m['require-dev'] ?? []), fn ($k) => Solver::isPlatform((string)$k), ARRAY_FILTER_USE_KEY),
        ];
    }

    private function writeLock(array $m, array $res): void
    {
        file_put_contents("$this->root/" . self::LOCK, self::json($this->lockData($m, $res)));
        $this->say('Writing lock file');
    }

    /**
     * Make vendor/ match $lock: install missing or changed packages, remove the ones no longer locked.
     * @return array<string, string> content hashes of newly installed (non-path) packages
     */
    private function installLocked(array $lock, bool $dev, bool $quietUnchanged): array
    {
        $vendor = "$this->root/vendor";
        @mkdir($vendor, 0777, true);
        $regFile = "$this->root/" . self::INSTALLED;
        $reg = is_file($regFile) ? (array)json_decode((string)file_get_contents($regFile), true) : [];
        $want = $lock['packages'] ?? [];
        if ($dev) {
            $want = array_merge($want, $lock['packages-dev'] ?? []);
        }
        $hashes = [];
        $names = [];
        $n = 0;
        foreach ($want as $p) {
            $name = strtolower((string)$p['name']);
            $names[$name] = true;
            $target = "$vendor/$name";
            $key = ($p['version'] ?? '') . '#' . (self::ref($p) ?? ($p['dist']['url'] ?? ''));
            if (($reg[$name]['key'] ?? null) === $key && (is_dir($target) || is_link($target))) {
                if (!isset($p['content-sha256']) && !is_link($target) && ($p['dist']['type'] ?? '') !== 'path') {
                    $hashes[$name] = self::treeHash($target);
                }
                continue;
            }
            $n++ || $this->say('Package operations:');
            $this->say("  - Installing $p[name] ($p[version])");
            $h = $this->installPackage($p, $target);
            if ($h !== null) {
                if (isset($p['content-sha256']) && $p['content-sha256'] !== $h) {
                    self::rmrf($target);
                    throw new CompileError("$p[name] $p[version]: the downloaded files do not match the content-sha256 in " . self::LOCK
                        . "\n  expected {$p['content-sha256']}\n  got      $h\n  (run phpn update $p[name] if the package was re-tagged)");
                }
                $hashes[$name] = $h;
            }
            $reg[$name] = ['version' => $p['version'], 'key' => $key];
        }
        foreach (array_keys($reg) as $name) {
            if (!isset($names[$name])) {
                $n++ || $this->say('Package operations:');
                $this->say("  - Removing $name");
                self::rmrf("$vendor/$name");
                @rmdir(dirname("$vendor/$name"));
                unset($reg[$name]);
            }
        }
        ksort($reg);
        file_put_contents($regFile, self::json($reg));
        $this->writeRuntimeAutoload();
        if ($n === 0 && !$quietUnchanged) {
            $this->say('Nothing to install, update or remove');
        }
        return $hashes;
    }

    /**
     * vendor/autoload.php for running the same program with PHP (`php main.php`): reads the autoload rules of the
     * installed packages and the project at run time. A phpn build ignores `require 'vendor/autoload.php'` and
     * resolves classes at compile time. An autoload.php written by Composer is left alone.
     */
    private function writeRuntimeAutoload(): void
    {
        $f = "$this->root/vendor/autoload.php";
        if (is_file($f) && !str_contains((string)file_get_contents($f), '@generated by phpn')) {
            return;
        }
        file_put_contents($f, <<<'PHP'
<?php
// @generated by phpn — autoloader for running this project with PHP; a phpn build resolves classes at compile time.
(static function (): void {
    $root = dirname(__DIR__);
    $psr4 = $psr0 = $classmap = $files = [];
    $manifests = [];
    foreach (glob(__DIR__ . '/*/*/{composer,phpn}.json', GLOB_BRACE) ?: [] as $mf) {
        $m = json_decode((string)file_get_contents($mf), true);
        if (is_array($m)) {
            $manifests[strtolower($m['name'] ?? basename(dirname($mf, 2)) . '/' . basename(dirname($mf)))] ??= [dirname($mf), $m];
        }
    }
    ksort($manifests);
    $rootMf = is_file("$root/phpn.json") ? "$root/phpn.json" : "$root/composer.json";
    $order = [];
    $visit = function (string $n) use (&$visit, &$order, $manifests): void {
        if (isset($order[$n]) || !isset($manifests[$n])) {
            return;
        }
        $order[$n] = false;
        foreach (array_keys($manifests[$n][1]['require'] ?? []) as $d) {
            $visit(strtolower((string)$d));
        }
        $order[$n] = $manifests[$n];
    };
    foreach (array_keys($manifests) as $n) {
        $visit($n);
    }
    $order = array_values(array_filter($order));
    if (is_file($rootMf)) {
        $order[] = [$root, (array)json_decode((string)file_get_contents($rootMf), true)];
    }
    foreach ($order as [$dir, $m]) {
        $a = $m['autoload'] ?? [];
        foreach ($a['psr-4'] ?? [] as $p => $ds) {
            foreach ((array)$ds as $d) {
                $psr4[] = [trim((string)$p, '\\'), "$dir/" . rtrim($d, '/')];
            }
        }
        foreach ($a['psr-0'] ?? [] as $p => $ds) {
            foreach ((array)$ds as $d) {
                $psr0[] = [trim((string)$p, '\\'), "$dir/" . rtrim($d, '/')];
            }
        }
        foreach ($a['classmap'] ?? [] as $path) {
            $paths = is_dir("$dir/$path") ? iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$dir/$path", FilesystemIterator::SKIP_DOTS))) : ["$dir/$path"];
            foreach ($paths as $file) {
                $file = (string)$file;
                if (preg_match('/\.(php|inc)$/', $file) && preg_match_all('/^\s*(?:namespace\s+([\w\\\\]+)|(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+))/mi', (string)file_get_contents($file), $mm, PREG_SET_ORDER)) {
                    $ns = '';
                    foreach ($mm as $x) {
                        if (($x[1] ?? '') !== '') {
                            $ns = $x[1] . '\\';
                        } elseif (($x[2] ?? '') !== '') {
                            $classmap[strtolower($ns . $x[2])] ??= $file;
                        }
                    }
                }
            }
        }
        foreach ($a['files'] ?? [] as $file) {
            $files[] = "$dir/$file";
        }
    }
    usort($psr4, fn ($x, $y) => strlen($y[0]) <=> strlen($x[0]));
    spl_autoload_register(static function (string $class) use ($psr4, $psr0, $classmap): void {
        if (isset($classmap[strtolower($class)])) {
            require $classmap[strtolower($class)];
            return;
        }
        foreach ($psr4 as [$p, $d]) {
            if ($p === '' || strncasecmp($class, "$p\\", strlen($p) + 1) === 0) {
                $f = $d . '/' . str_replace('\\', '/', $p === '' ? $class : substr($class, strlen($p) + 1)) . '.php';
                if (is_file($f)) {
                    require $f;
                    return;
                }
            }
        }
        $pos = strrpos($class, '\\');
        $rel = ($pos === false ? str_replace('_', '/', $class)
            : str_replace('\\', '/', substr($class, 0, $pos)) . '/' . str_replace('_', '/', substr($class, $pos + 1))) . '.php';
        foreach ($psr0 as [$p, $d]) {
            if (($p === '' || str_starts_with($class, $p)) && is_file("$d/$rel")) {
                require "$d/$rel";
                return;
            }
        }
    });
    foreach (array_unique($files) as $file) {
        require_once $file;
    }
})();

PHP);
    }

    /** @return ?string content hash (null for path packages, which are whatever is on disk) */
    private function installPackage(array $p, string $target): ?string
    {
        self::rmrf($target);
        @mkdir(dirname($target), 0777, true);
        $dist = $p['dist'] ?? null;
        if (($dist['type'] ?? '') === 'path') {
            $src = (string)$dist['url'];
            $src = str_starts_with($src, '/') ? $src : "$this->root/$src";
            if (!is_dir($src)) {
                throw new CompileError("$p[name]: path $src not found");
            }
            if ($p['transport-options']['symlink'] ?? true) {
                symlink(realpath($src) ?: $src, $target);
            } else {
                self::copyDir($src, $target);
            }
            return null;
        }
        $zip = $this->fetchArchive($p);
        self::extract($zip, $target);
        return self::treeHash($target);
    }

    /** dist archive from the cache, the dist url, or (when that fails) an archive of the git source */
    private function fetchArchive(array $p): string
    {
        $name = strtolower((string)$p['name']);
        $dist = $p['dist'] ?? null;
        $source = $p['source'] ?? null;
        $ref = self::ref($p) ?? md5((string)($dist['url'] ?? $source['url'] ?? $p['version']));
        $file = Cache::dir("dist/$name") . '/' . preg_replace('/[^a-z0-9._-]+/i', '-', (string)$ref) . '.zip';
        $shasum = (string)($dist['shasum'] ?? '');
        if (is_file($file) && filesize($file) > 0) {
            return $file;
        }
        $why = 'no dist archive';
        if ($dist !== null && in_array($dist['type'] ?? 'zip', ['zip'], true) && !empty($dist['url'])) {
            $url = (string)$dist['url'];
            if (!preg_match('#^[a-z]+://#i', $url) && !str_starts_with($url, '/')) {
                $url = "$this->root/$url";
            }
            [$status, $body] = $this->http->get($url, [], $file);
            if ($status === 200 && is_file($file)) {
                if ($shasum !== '' && sha1_file($file) !== $shasum) {
                    @unlink($file);
                    throw new CompileError("$p[name] $p[version]: dist archive shasum mismatch ($url)");
                }
                return $file;
            }
            $why = "dist download failed (" . ($status ? "HTTP $status" : trim($body)) . ')';
            @unlink($file);
        } elseif ($dist !== null && !empty($dist['type'])) {
            $why = "dist type \"$dist[type]\" is not supported";
        }
        if (($source['type'] ?? '') === 'git' && !empty($source['url'])) {
            $this->say("    $why — using the git source");
            Git::archive((string)$source['url'], (string)($source['reference'] ?? 'HEAD'), $file);
            return $file;
        }
        throw new CompileError("$p[name] $p[version]: $why and no git source");
    }

    /** unpack a zip into $target; a single top-level directory (GitHub archives) is stripped */
    public static function extract(string $zip, string $target): void
    {
        $tmp = dirname($target) . '/.phpn-extract-' . getmypid() . '-' . mt_rand();
        @mkdir($tmp, 0777, true);
        try {
            if (class_exists(\ZipArchive::class)) {
                $z = new \ZipArchive();
                if ($z->open($zip) !== true || !$z->extractTo($tmp)) {
                    throw new CompileError("cannot unpack $zip");
                }
                $z->close();
            } else {
                exec('unzip -q -o ' . escapeshellarg($zip) . ' -d ' . escapeshellarg($tmp) . ' 2>&1', $out, $code);
                if ($code !== 0) {
                    throw new CompileError("cannot unpack $zip (unzip):\n" . implode("\n", $out));
                }
            }
            $entries = array_values(array_diff(scandir($tmp) ?: [], ['.', '..']));
            $top = count($entries) === 1 && is_dir("$tmp/$entries[0]") ? "$tmp/$entries[0]" : $tmp;
            rename($top, $target);
        } finally {
            self::rmrf($tmp);
        }
    }

    /** sha256 over the sorted relative paths and file contents (the same for a dist zip and a git archive) */
    public static function treeHash(string $dir): string
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $files[] = substr($f->getPathname(), strlen($dir) + 1);
        }
        sort($files, SORT_STRING);
        $ctx = hash_init('sha256');
        foreach ($files as $rel) {
            $path = "$dir/$rel";
            hash_update($ctx, $rel . "\0" . (is_link($path) ? 'link:' . readlink($path) : hash_file('sha256', $path)) . "\n");
        }
        return hash_final($ctx);
    }

    public static function rmrf(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($path);
    }

    private static function copyDir(string $src, string $dst): void
    {
        @mkdir($dst, 0777, true);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($src) + 1);
            if (str_starts_with($rel, '.git/') || $rel === '.git' || str_starts_with($rel, 'vendor/')) {
                continue;
            }
            $f->isDir() ? @mkdir("$dst/$rel", 0777, true) : copy($f->getPathname(), "$dst/$rel");
        }
    }
}
