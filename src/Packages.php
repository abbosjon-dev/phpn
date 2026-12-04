<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Ast as A;

/**
 * Packages and compile-time autoload.
 *
 * Project root — the first directory, walking up from the program file, that contains phpn.json (or composer.json).
 *
 *   phpn.json:
 *   {
 *     "name": "acme/shop",
 *     "autoload": { "psr-4": { "App\\": "src/" }, "files": ["src/helpers.php"] },
 *     "require": {
 *       "acme/utils":  { "path": "../utils" },
 *       "vendor/lib":  { "git": "https://github.com/vendor/lib.git", "ref": "v1.2.0" }
 *     }
 *   }
 *
 * `phpn install` fetches dependencies into vendor/<name>/ (recursively) and writes phpn.lock.
 * At compile time: class names used in the code but not declared are mapped to files via PSR-4
 * and those files are added to the program (a static variant of PHP's autoload — no lookup at runtime).
 * A Composer-installed vendor/ (vendor/composer/autoload_psr4.php) is read as well.
 */
final class Packages
{
    /** @var array<string, string[]> namespace prefix => directories */
    public array $psr4 = [];
    /** @var string[] files that are always included (autoload.files) */
    public array $files = [];
    public ?string $root = null;

    public static function forFile(string $file): self
    {
        $p = new self();
        $dir = dirname(realpath($file) ?: $file);
        while (true) {
            if (is_file("$dir/phpn.json") || is_file("$dir/composer.json")) {
                $p->root = $dir;
                break;
            }
            $up = dirname($dir);
            if ($up === $dir) {
                return $p;
            }
            $dir = $up;
        }
        $p->loadPackage($p->root);
        // installed with phpn install
        foreach (glob($p->root . '/vendor/*/*', GLOB_ONLYDIR) ?: [] as $pkg) {
            if (is_file("$pkg/phpn.json") || is_file("$pkg/composer.json")) {
                $p->loadPackage($pkg);
            }
        }
        // installed with composer install
        $cmp = $p->root . '/vendor/composer/autoload_psr4.php';
        if (is_file($cmp)) {
            foreach ((static fn () => require $cmp)() as $prefix => $dirs) {
                foreach ((array)$dirs as $d) {
                    $p->addPsr4($prefix, $d);
                }
            }
            $cf = $p->root . '/vendor/composer/autoload_files.php';
            if (is_file($cf)) {
                foreach ((static fn () => require $cf)() as $f) {
                    $p->files[] = $f;
                }
            }
        }
        $p->files = array_values(array_unique($p->files));
        return $p;
    }

    public static function readManifest(string $dir): array
    {
        $f = is_file("$dir/phpn.json") ? "$dir/phpn.json" : "$dir/composer.json";
        $data = json_decode((string)@file_get_contents($f), true);
        if (!is_array($data)) {
            throw new CompileError('JSON error: ' . json_last_error_msg(), $f);
        }
        return $data;
    }

    private function loadPackage(string $dir): void
    {
        $m = self::readManifest($dir);
        foreach ($m['autoload']['psr-4'] ?? [] as $prefix => $dirs) {
            foreach ((array)$dirs as $d) {
                $this->addPsr4($prefix, $dir . '/' . $d);
            }
        }
        foreach ($m['autoload']['files'] ?? [] as $f) {
            $this->files[] = realpath("$dir/$f") ?: "$dir/$f";
        }
    }

    private function addPsr4(string $prefix, string $dir): void
    {
        $prefix = trim($prefix, '\\');
        $real = realpath($dir) ?: $dir;
        if (!in_array($real, $this->psr4[$prefix] ?? [], true)) {
            $this->psr4[$prefix][] = $real;
        }
    }

    /** PSR-4: App\Models\User -> <src>/Models/User.php */
    public function resolveClass(string $class): ?string
    {
        $class = ltrim($class, '\\');
        $best = null;
        foreach ($this->psr4 as $prefix => $dirs) {
            $isMatch = $prefix === '' || str_starts_with(strtolower($class), strtolower($prefix) . '\\');
            if (!$isMatch) {
                continue;
            }
            $rel = str_replace('\\', '/', $prefix === '' ? $class : substr($class, strlen($prefix) + 1)) . '.php';
            foreach ($dirs as $d) {
                if (is_file("$d/$rel") && ($best === null || strlen($prefix) > $best[0])) {
                    $best = [strlen($prefix), realpath("$d/$rel")];
                }
            }
        }
        return $best[1] ?? null;
    }

    /**
     * Class references in the AST (new, ::, instanceof, extends, implements, use trait, catch, type declarations).
     * @return array<string, true> lowercase fully-qualified names
     */
    public static function classRefs(mixed $node, array &$out = []): array
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                self::classRefs($n, $out);
            }
            return $out;
        }
        if (!$node instanceof A\Node) {
            return $out;
        }
        foreach (get_object_vars($node) as $k => $v) {
            if (is_string($v) && in_array($k, ['class', 'parent', 'type', 'returnType', 'enumType'], true)) {
                foreach (preg_split('/[|&()?]/', $v) as $n) {
                    $n = ltrim($n, '\\');
                    if ($n !== '' && preg_match('/^[A-Za-z_][\w\\\\]*$/', $n)) {
                        $out[strtolower($n)] = $n;
                    }
                }
            } elseif (is_array($v) && in_array($k, ['interfaces', 'traits', 'types'], true)) {
                foreach ($v as $n) {
                    if (is_string($n)) {
                        $out[strtolower(ltrim($n, '\\'))] = ltrim($n, '\\');
                    }
                }
            }
            if (is_array($v) || $v instanceof A\Node) {
                self::classRefs($v, $out);
            }
        }
        return $out;
    }

    /** @return array<string, true> declared classes (lowercase) */
    public static function classDecls(mixed $node, array &$out = []): array
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                self::classDecls($n, $out);
            }
            return $out;
        }
        if ($node instanceof A\ClassDecl) {
            $out[strtolower($node->name)] = true;
        }
        if ($node instanceof A\Node) {
            foreach (get_object_vars($node) as $v) {
                if (is_array($v) || $v instanceof A\Node) {
                    self::classDecls($v, $out);
                }
            }
        }
        return $out;
    }

    /* ======================= phpn install ======================= */

    /** @return string[] log of actions performed */
    public static function install(string $root, bool $verbose = false): array
    {
        $log = [];
        $lock = [];
        $queue = [[$root, self::readManifest($root)]];
        $seen = [];
        while ($queue) {
            [$dir, $manifest] = array_shift($queue);
            foreach ($manifest['require'] ?? [] as $name => $spec) {
                if (isset($seen[$name]) || $name === 'php' || str_starts_with($name, 'ext-')) {
                    continue;
                }
                $seen[$name] = true;
                if (!preg_match('#^[a-z0-9_.-]+/[a-z0-9_.-]+$#i', $name)) {
                    throw new CompileError("invalid package name: $name (expected: vendor/name)");
                }
                if (!is_array($spec)) {
                    throw new CompileError("$name: only {\"path\": ...} or {\"git\": ..., \"ref\": ...} is supported (no Packagist yet)");
                }
                $target = "$root/vendor/$name";
                @mkdir(dirname($target), 0777, true);
                if (isset($spec['path'])) {
                    $src = realpath(str_starts_with($spec['path'], '/') ? $spec['path'] : "$dir/{$spec['path']}");
                    if ($src === false) {
                        throw new CompileError("$name: directory not found: {$spec['path']}");
                    }
                    if (is_link($target) || is_file($target)) {
                        unlink($target);
                    } elseif (is_dir($target)) {
                        exec('rm -rf ' . escapeshellarg($target));
                    }
                    symlink($src, $target);
                    $lock[$name] = ['path' => $src];
                    $log[] = "  + $name  (path: $src)";
                } elseif (isset($spec['git'])) {
                    $ref = $spec['ref'] ?? null;
                    if (!is_dir("$target/.git")) {
                        if (is_link($target)) {
                            unlink($target);
                        }
                        self::sh(array_merge(['git', 'clone', '--quiet'], $ref ? [] : ['--depth', '1'], [$spec['git'], $target]), "$name: git clone");
                    } else {
                        self::sh(['git', '-C', $target, 'fetch', '--quiet', '--tags', 'origin'], "$name: git fetch");
                    }
                    if ($ref) {
                        self::sh(['git', '-C', $target, '-c', 'advice.detachedHead=false', 'checkout', '--quiet', $ref], "$name: git checkout $ref");
                    }
                    $commit = trim((string)shell_exec('git -C ' . escapeshellarg($target) . ' rev-parse HEAD'));
                    $lock[$name] = ['git' => $spec['git'], 'ref' => $ref, 'commit' => $commit];
                    $log[] = "  + $name  ($spec[git]" . ($ref ? "@$ref" : '') . ', ' . substr($commit, 0, 8) . ')';
                } else {
                    throw new CompileError("$name: neither \"path\" nor \"git\" specified");
                }
                if (is_file("$target/phpn.json") || is_file("$target/composer.json")) {
                    $queue[] = [$target, self::readManifest($target)];
                }
            }
        }
        ksort($lock);
        file_put_contents("$root/phpn.lock", json_encode(['packages' => $lock], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return $log;
    }

    private static function sh(array $cmd, string $what): void
    {
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new CompileError("$what failed:\n" . implode("\n", $out));
        }
    }
}
