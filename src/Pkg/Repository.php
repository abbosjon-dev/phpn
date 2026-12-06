<?php

declare(strict_types=1);

namespace Phpn\Pkg;

use Phpn\CompileError;

/**
 * Package sources. A repository answers "which versions of vendor/name exist" with Composer-style version records:
 *   ['name', 'version', 'version_normalized', 'require', 'replace', 'provide', 'conflict', 'autoload',
 *    'dist' => ['type', 'url', 'reference', 'shasum'], 'source' => ['type', 'url', 'reference'], ...]
 *
 * Types (phpn.json "repositories", Composer syntax):
 *   {"type": "composer", "url": "https://repo.packagist.org"}  metadata-url (p2) or inline "packages"; the url may be a
 *                                                               local directory or file:// (packages.json inside)
 *   {"type": "package", "package": {...} | [{...}, ...]}       inline package definitions
 *   {"type": "path", "url": "../libs/*", "options": {"symlink": true}}   local directories with composer.json
 *   {"type": "vcs" | "git", "url": "https://github.com/x/y"}   tags and branches of a git repository
 *   {"packagist.org": false}                                    turn off the default Packagist repository
 */
abstract class Repository
{
    /** @return list<array> version records for $name (lowercase vendor/name); [] when the repository does not have it */
    abstract public function versions(string $name, bool $withDev): array;

    abstract public function describe(): string;

    /** @param array $cfg one "repositories" entry; $base: directory relative paths and urls are resolved against */
    public static function fromConfig(array $cfg, string $base, Http $http): self
    {
        $type = strtolower((string)($cfg['type'] ?? ''));
        return match ($type) {
            'composer' => new ComposerRepository(self::location((string)($cfg['url'] ?? ''), $base), $http),
            'package' => new PackageRepository(isset($cfg['package']['name']) ? [$cfg['package']] : (array)($cfg['package'] ?? [])),
            'path' => new PathRepository((string)($cfg['url'] ?? ''), $base, (array)($cfg['options'] ?? [])),
            'vcs', 'git', 'github', 'gitlab', 'bitbucket' => new VcsRepository(self::location((string)($cfg['url'] ?? ''), $base), $http),
            default => throw new CompileError("repositories: unsupported type \"$type\" (supported: composer, package, path, vcs)"),
        };
    }

    /** relative paths are local directories next to phpn.json; urls (https://, file://) stay as they are */
    private static function location(string $url, string $base): string
    {
        if ($url === '') {
            throw new CompileError('repositories: "url" is required');
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) || preg_match('#^[^/]+@[^:]+:#', $url)) {
            return $url;
        }
        return str_starts_with($url, '/') ? $url : $base . '/' . $url;
    }

    /**
     * Fill in defaults, add branch aliases (extra.branch-alias: dev-main => 1.x-dev) as extra records.
     * @return list<array>
     */
    public static function prepare(array $records): array
    {
        $out = [];
        foreach ($records as $r) {
            if (!isset($r['version'])) {
                continue;
            }
            try {
                $r['version_normalized'] ??= Semver::normalize((string)$r['version']);
            } catch (CompileError) {
                continue; // a version Composer would not accept either
            }
            $r['name'] = strtolower((string)($r['name'] ?? ''));
            $out[] = $r;
            foreach ((array)($r['extra']['branch-alias'] ?? []) as $branch => $alias) {
                if (strtolower((string)$branch) !== strtolower((string)$r['version'])) {
                    continue;
                }
                try {
                    $norm = Semver::normalize((string)$alias);
                } catch (CompileError) {
                    continue;
                }
                $a = $r;
                $a['version'] = (string)$alias;
                $a['version_normalized'] = $norm;
                $a['alias-of'] = $r['version'];
                $out[] = $a;
            }
        }
        return $out;
    }
}

/** Composer repository (Packagist and compatible): metadata-url (p2), or a packages.json with inline packages */
final class ComposerRepository extends Repository
{
    private ?array $root = null;
    /** @var array<string, list<array>> */
    private array $memo = [];

    public function __construct(private readonly string $url, private readonly Http $http)
    {
    }

    public function describe(): string
    {
        return $this->url;
    }

    public function isPackagist(): bool
    {
        return (bool)preg_match('#^https?://(repo\.)?packagist\.org/?$#', $this->url);
    }

    private function base(): string
    {
        $u = rtrim($this->url, '/');
        return preg_match('#/packages\.json$#', $u) ? dirname($u) : $u;
    }

    private function rootDoc(): array
    {
        if ($this->root !== null) {
            return $this->root;
        }
        if ($this->isPackagist()) {
            // known layout: skip the packages.json round trip
            return $this->root = ['metadata-url' => '/p2/%package%.json'];
        }
        $body = $this->http->fetchCached($this->base() . '/packages.json', 'meta');
        $doc = $body === null ? null : json_decode($body, true);
        if (!is_array($doc)) {
            throw new CompileError('repository ' . $this->url . ': packages.json not found or not valid JSON');
        }
        return $this->root = $doc;
    }

    public function versions(string $name, bool $withDev): array
    {
        $key = $name . ($withDev ? '~dev' : '');
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $doc = $this->rootDoc();
        $records = [];
        if (isset($doc['metadata-url'])) {
            foreach ($withDev ? [$name, "$name~dev"] : [$name] as $file) {
                $url = $this->resolveUrl(str_replace('%package%', $file, (string)$doc['metadata-url']));
                $body = $this->http->fetchCached($url, 'meta');
                if ($body === null) {
                    continue;
                }
                $json = json_decode($body, true);
                $list = $json['packages'][$name] ?? [];
                if (($json['minified'] ?? '') === 'composer/2.0') {
                    $list = self::expand($list);
                }
                $records = array_merge($records, $list);
            }
        }
        foreach ($doc['packages'] ?? [] as $pkgName => $versions) {
            // {"vendor/name": {"1.0.0": {...}}} or a list of records
            if (is_string($pkgName) && strtolower($pkgName) === $name) {
                foreach ($versions as $v => $r) {
                    $r['name'] ??= $name;
                    $r['version'] ??= $v;
                    $records[] = $r;
                }
            } elseif (is_int($pkgName) && is_array($versions) && strtolower((string)($versions['name'] ?? '')) === $name) {
                $records[] = $versions;
            }
        }
        $records = self::prepare($records);
        if (!$withDev) {
            $records = array_values(array_filter($records, fn ($r) => !Semver::isBranch($r['version_normalized'])));
        }
        return $this->memo[$key] = $records;
    }

    private function resolveUrl(string $u): string
    {
        if (preg_match('#^[a-z]+://#i', $u)) {
            return $u;
        }
        $base = $this->base();
        if (str_starts_with($u, '/') && preg_match('#^([a-z]+://[^/]+)#i', $base, $m) && !str_starts_with($base, 'file://')) {
            return $m[1] . $u;
        }
        return rtrim($base, '/') . '/' . ltrim($u, '/');
    }

    /** composer/2.0 minified metadata: each record only lists what changed since the previous one */
    public static function expand(array $list): array
    {
        $out = [];
        $prev = null;
        foreach ($list as $r) {
            if ($prev !== null) {
                foreach ($r as $k => $v) {
                    if ($v === '__unset') {
                        unset($prev[$k]);
                    } else {
                        $prev[$k] = $v;
                    }
                }
                $r = $prev;
            }
            $out[] = $r;
            $prev = $r;
        }
        return $out;
    }
}

/** {"type": "package"}: versions written out in phpn.json */
final class PackageRepository extends Repository
{
    public function __construct(private readonly array $packages)
    {
    }

    public function describe(): string
    {
        return 'package repository';
    }

    public function versions(string $name, bool $withDev): array
    {
        $own = array_filter($this->packages, fn ($p) => is_array($p) && strtolower((string)($p['name'] ?? '')) === $name);
        return self::prepare(array_values($own));
    }
}

/** {"type": "path"}: local package directories (glob patterns allowed); installed as symlinks by default */
final class PathRepository extends Repository
{
    /** @var array<string, array>|null */
    private ?array $found = null;

    public function __construct(private readonly string $pattern, private readonly string $base, private readonly array $options)
    {
    }

    public function describe(): string
    {
        return 'path ' . $this->pattern;
    }

    public function versions(string $name, bool $withDev): array
    {
        if ($this->found === null) {
            $this->found = [];
            $pat = str_starts_with($this->pattern, '/') ? $this->pattern : $this->base . '/' . $this->pattern;
            foreach (glob($pat, GLOB_ONLYDIR | GLOB_BRACE) ?: [] as $dir) {
                $file = is_file("$dir/composer.json") ? "$dir/composer.json" : (is_file("$dir/phpn.json") ? "$dir/phpn.json" : null);
                $m = $file === null ? null : json_decode((string)file_get_contents($file), true);
                if (!is_array($m) || !isset($m['name'])) {
                    continue;
                }
                $real = realpath($dir) ?: $dir;
                $m['name'] = strtolower((string)$m['name']);
                $m['version'] = (string)($m['version'] ?? 'dev-main');
                $m['dist'] = ['type' => 'path', 'url' => str_starts_with($this->pattern, '/') ? $real : substr($dir, strlen($this->base) + 1), 'reference' => null];
                $m['transport-options'] = ['symlink' => $this->options['symlink'] ?? true];
                // a path package is what is on disk: its stability never filters it out
                $m['phpn-any-stability'] = true;
                $this->found[$m['name']] = $m;
            }
        }
        return isset($this->found[$name]) ? self::prepare([$this->found[$name]]) : [];
    }
}

/** {"type": "vcs"}: a git repository — tags become versions, branches dev-<branch> (composer.json read with git show) */
final class VcsRepository extends Repository
{
    private ?array $records = null;
    private ?string $pkgName = null;

    public function __construct(private readonly string $url, private readonly Http $http)
    {
    }

    public function describe(): string
    {
        return 'vcs ' . $this->url;
    }

    public function versions(string $name, bool $withDev): array
    {
        $this->load();
        if ($this->pkgName !== $name) {
            return [];
        }
        return $withDev ? $this->records : array_values(array_filter($this->records, fn ($r) => !Semver::isBranch($r['version_normalized'])));
    }

    private function load(): void
    {
        if ($this->records !== null) {
            return;
        }
        $this->records = [];
        $mirror = Git::mirror($this->url);
        $refs = Git::run(['-C', $mirror, 'for-each-ref', '--format=%(objectname) %(refname)', 'refs/tags', 'refs/heads']);
        $list = [];
        foreach (explode("\n", trim($refs)) as $line) {
            if (!preg_match('#^([0-9a-f]{40}) refs/(tags|heads)/(.+)$#', $line, $m)) {
                continue;
            }
            [$_, $sha, $kind, $ref] = $m;
            $commit = trim(Git::run(['-C', $mirror, 'rev-parse', "$sha^{commit}"], false));
            $json = Git::run(['-C', $mirror, 'show', "$commit:composer.json"], false);
            $c = json_decode($json, true);
            if (!is_array($c) || !isset($c['name'])) {
                continue;
            }
            if ($kind === 'tags') {
                try {
                    Semver::normalize($ref);
                } catch (CompileError) {
                    continue;
                }
                $c['version'] = $ref;
            } else {
                $c['version'] = preg_match('/^\d+(\.\d+)*\.x$/', $ref) ? "$ref-dev" : "dev-$ref";
            }
            $c['source'] = ['type' => 'git', 'url' => $this->url, 'reference' => $commit];
            unset($c['version_normalized']);
            $this->pkgName ??= strtolower((string)$c['name']);
            $list[] = $c;
        }
        $this->records = self::prepare($list);
    }
}

/** git helpers: bare mirrors in the package cache, archives of a commit */
final class Git
{
    public static function run(array $args, bool $throw = true): string
    {
        $cmd = 'git ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec($cmd, $out, $code);
        if ($code !== 0) {
            if ($throw) {
                throw new CompileError("git {$args[0]}" . (isset($args[2]) ? " {$args[2]}" : '') . " failed:\n" . implode("\n", $out));
            }
            return '';
        }
        return implode("\n", $out);
    }

    /** bare mirror of $url in the cache (cloned once, fetched when $refresh) */
    public static function mirror(string $url, bool $refresh = true): string
    {
        $dir = Cache::dir('vcs') . '/' . preg_replace('/[^a-z0-9]+/i', '-', preg_replace('#^[a-z]+://#i', '', $url)) . '-' . substr(md5($url), 0, 8) . '.git';
        if (!is_dir($dir)) {
            if (Cache::offline()) {
                throw new CompileError("offline: $url is not in the cache");
            }
            self::run(['clone', '--quiet', '--mirror', $url, $dir]);
        } elseif ($refresh && !Cache::offline()) {
            self::run(['-C', $dir, 'fetch', '--quiet', '--prune', '--tags', 'origin'], false);
        }
        return $dir;
    }

    /** a zip of $ref (honors export-ignore, like a GitHub dist archive) */
    public static function archive(string $url, string $ref, string $zip): void
    {
        $mirror = self::mirror($url, false);
        if (self::commitMissing($mirror, $ref)) {
            self::mirror($url, true);
        }
        @mkdir(dirname($zip), 0777, true);
        self::run(['-C', $mirror, 'archive', '--format=zip', '--prefix=package/', '-o', $zip, $ref]);
    }

    private static function commitMissing(string $mirror, string $ref): bool
    {
        exec('git -C ' . escapeshellarg($mirror) . ' cat-file -e ' . escapeshellarg("$ref^{commit}") . ' 2>/dev/null', $o, $code);
        return $code !== 0;
    }

    public static function resolve(string $url, string $ref): string
    {
        $mirror = self::mirror($url, true);
        return trim(self::run(['-C', $mirror, 'rev-parse', "$ref^{commit}"]));
    }
}

/** ~/.cache/phpn/packages (PHPN_PACKAGES_CACHE, XDG_CACHE_HOME): metadata, dist archives, git mirrors */
final class Cache
{
    public static function root(): string
    {
        $d = getenv('PHPN_PACKAGES_CACHE');
        if (!$d) {
            $xdg = getenv('XDG_CACHE_HOME') ?: ((getenv('HOME') ?: sys_get_temp_dir()) . '/.cache');
            $d = "$xdg/phpn/packages";
        }
        return rtrim($d, '/');
    }

    public static function dir(string $sub): string
    {
        $d = self::root() . '/' . $sub;
        if (!is_dir($d)) {
            @mkdir($d, 0777, true);
        }
        return $d;
    }

    /** PHPN_OFFLINE=1: only what is cached */
    public static function offline(): bool
    {
        return (bool)getenv('PHPN_OFFLINE');
    }
}

/** HTTP(S) and file:// downloads (curl extension, else the curl command, else PHP streams); respects HTTPS_PROXY */
final class Http
{
    /** @var array<string, ?string> */
    private array $memo = [];

    /** @return array{int, string, array<string, string>} status, body, lowercase headers */
    public function get(string $url, array $headers = [], ?string $saveTo = null): array
    {
        if (str_starts_with($url, 'file://') || str_starts_with($url, '/')) {
            $path = str_starts_with($url, 'file://') ? substr($url, 7) : $url;
            if (!is_file($path)) {
                return [404, '', []];
            }
            if ($saveTo !== null) {
                copy($path, $saveTo);
                return [200, '', []];
            }
            return [200, (string)file_get_contents($path), []];
        }
        if (Cache::offline()) {
            return [0, 'offline (PHPN_OFFLINE)', []];
        }
        $headers[] = 'User-Agent: phpn (+https://github.com/abbosjon-dev/phpn)';
        if (preg_match('#^https://(api\.)?github\.com/#', $url) && ($tok = getenv('GITHUB_TOKEN'))) {
            $headers[] = "Authorization: Bearer $tok";
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $resp = [];
            $fh = $saveTo !== null ? fopen("$saveTo.part", 'wb') : null;
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 10, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 300,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$resp) {
                    if (preg_match('/^HTTP\//', $line)) {
                        $resp = [];
                    } elseif (str_contains($line, ':')) {
                        [$k, $v] = explode(':', $line, 2);
                        $resp[strtolower(trim($k))] = trim($v);
                    }
                    return strlen($line);
                },
            ]);
            if ($fh !== null) {
                curl_setopt($ch, CURLOPT_FILE, $fh);
            } else {
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            }
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($fh !== null) {
                fclose($fh);
                if ($status === 200 && $body !== false) {
                    rename("$saveTo.part", $saveTo);
                } else {
                    @unlink("$saveTo.part");
                }
                $body = '';
            }
            if ($body === false) {
                return [0, $err, []];
            }
            return [$status, (string)$body, $resp];
        }
        // the curl command
        $hfile = tempnam(sys_get_temp_dir(), 'phpnh');
        $cmd = ['curl', '-sSL', '--max-time', '300', '-D', $hfile, '-o', $saveTo !== null ? "$saveTo.part" : '-', '-w', '\n%{http_code}'];
        foreach ($headers as $h) {
            $cmd[] = '-H';
            $cmd[] = $h;
        }
        $cmd[] = $url;
        $out = (string)shell_exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null');
        $pos = strrpos($out, "\n");
        $status = (int)substr($out, $pos + 1);
        $body = substr($out, 0, $pos === false ? 0 : $pos);
        $resp = [];
        foreach (explode("\n", (string)@file_get_contents($hfile)) as $line) {
            if (preg_match('/^HTTP\//', $line)) {
                $resp = [];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $resp[strtolower(trim($k))] = trim($v);
            }
        }
        @unlink($hfile);
        if ($saveTo !== null) {
            $status === 200 ? rename("$saveTo.part", $saveTo) : @unlink("$saveTo.part");
            $body = '';
        }
        return [$status, $body, $resp];
    }

    /**
     * Body of $url, cached under the package cache (revalidated with If-Modified-Since; the cached copy is used
     * when the network is not available). null: 404 / not found.
     */
    public function fetchCached(string $url, string $kind): ?string
    {
        if (array_key_exists($url, $this->memo)) {
            return $this->memo[$url];
        }
        if (str_starts_with($url, 'file://') || str_starts_with($url, '/')) {
            [$status, $body] = $this->get($url);
            return $this->memo[$url] = $status === 200 ? $body : null;
        }
        $file = Cache::dir($kind) . '/' . preg_replace('/[^a-z0-9.~_-]+/i', '_', preg_replace('#^https?://#', '', $url));
        $headers = [];
        if (is_file($file) && is_file("$file.lm")) {
            $headers[] = 'If-Modified-Since: ' . trim((string)file_get_contents("$file.lm"));
        }
        [$status, $body, $resp] = $this->get($url, $headers);
        if ($status === 304 && is_file($file)) {
            return $this->memo[$url] = (string)file_get_contents($file);
        }
        if ($status === 200) {
            file_put_contents($file, $body);
            if (isset($resp['last-modified'])) {
                file_put_contents("$file.lm", $resp['last-modified']);
            }
            return $this->memo[$url] = $body;
        }
        if ($status === 404) {
            return $this->memo[$url] = null;
        }
        if (is_file($file)) {
            fwrite(STDERR, "warning: $url: " . ($status ?: $body) . " — using the cached copy\n");
            return $this->memo[$url] = (string)file_get_contents($file);
        }
        throw new CompileError("cannot download $url: " . ($status ? "HTTP $status" : $body));
    }
}
