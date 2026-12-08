<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Ast as A;

/**
 * Compile-time autoload for a project and its packages (the package manager itself: src/Pkg/Manager.php).
 *
 * Project root — the first directory, walking up from the program file, that contains phpn.json (or composer.json).
 *
 *   phpn.json:
 *   {
 *     "name": "acme/shop",
 *     "autoload": { "psr-4": { "App\\": "src/" }, "files": ["src/helpers.php"] },
 *     "require": {
 *       "brick/math":  "^0.12",
 *       "acme/utils":  { "path": "../utils" },
 *       "vendor/lib":  { "git": "https://github.com/vendor/lib.git", "ref": "v1.2.0" }
 *     }
 *   }
 *
 * `phpn install` / `phpn add` put dependencies into vendor/<name>/ and write phpn.lock (docs/tools/packages.md).
 * At compile time every package's autoload rules (psr-4, psr-0, classmap, files) are read from its composer.json /
 * phpn.json; class names used in the code but not declared are mapped to files and those files are added to the
 * program — a static variant of PHP's autoload, no lookup at run time. A Composer-installed vendor/ works the same way.
 */
final class Packages
{
    /** @var array<string, string[]> namespace prefix => directories */
    public array $psr4 = [];
    /** @var array<string, string[]> PSR-0 prefix => directories ('' = fallback) */
    public array $psr0 = [];
    /** @var array<string, string> lowercase class name => file (autoload.classmap) */
    public array $classmap = [];
    /** @var string[] files that are always included (autoload.files), dependencies first */
    public array $files = [];
    public ?string $root = null;
    /** @var array<string, string> the project's own PSR-4 classes (lowercase name => name), all compiled */
    public array $projectClasses = [];
    /** @var string[] real paths of installed package directories */
    public array $packageDirs = [];
    /** @var array<string, array{0: string, 1: array}> package name => [directory, composer.json] */
    public array $packages = [];
    /** the project's phpn.json / composer.json */
    public array $manifest = [];

    /**
     * Files a package loads with an include whose path is computed at run time, for packages that do not list them
     * in their composer.json ("extra": {"phpn": {"include": [...]}}): globs relative to the package directory
     */
    public const INCLUDE_HINTS = [
        'nesbot/carbon' => ['src/Carbon/Lang/*.php'],   // translations: AbstractTranslator::loadFile(include $file)
    ];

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
        // installed packages (phpn install / composer install), dependencies before their dependents so that
        // autoload.files run in the same order as with Composer
        $pkgs = [];
        foreach (glob($p->root . '/vendor/*/*', GLOB_ONLYDIR) ?: [] as $pkg) {
            if (is_file("$pkg/phpn.json") || is_file("$pkg/composer.json")) {
                try {
                    $m = self::readManifest($pkg);
                } catch (CompileError) {
                    continue;
                }
                $name = strtolower((string)($m['name'] ?? basename(dirname($pkg)) . '/' . basename($pkg)));
                $pkgs[$name] = [$pkg, $m];
            }
        }
        ksort($pkgs);
        $done = [];
        $visit = function (string $name) use (&$visit, &$done, $pkgs, $p): void {
            if (isset($done[$name]) || !isset($pkgs[$name])) {
                return;
            }
            $done[$name] = true;
            foreach (array_keys($pkgs[$name][1]['require'] ?? []) as $dep) {
                $visit(strtolower((string)$dep));
            }
            [$dir, $m] = $pkgs[$name];
            $p->packageDirs[] = realpath($dir) ?: $dir;
            $p->packages[$name] = [realpath($dir) ?: $dir, $m];
            $p->loadAutoload($dir, $m);
        };
        foreach (array_keys($pkgs) as $name) {
            $visit($name);
        }
        // composer install also writes the merged maps (covers packages without a composer.json)
        $vendor = $p->root . '/vendor/composer';
        $load = static fn (string $f): array => is_file($f) ? (array)(static fn () => require $f)() : [];
        foreach ($load("$vendor/autoload_psr4.php") as $prefix => $dirs) {
            foreach ((array)$dirs as $d) {
                $p->addDir($p->psr4, (string)$prefix, $d);
            }
        }
        foreach ($load("$vendor/autoload_namespaces.php") as $prefix => $dirs) {
            foreach ((array)$dirs as $d) {
                $p->addDir($p->psr0, (string)$prefix, $d);
            }
        }
        foreach ($load("$vendor/autoload_classmap.php") as $class => $f) {
            $p->classmap[strtolower(ltrim((string)$class, '\\'))] ??= realpath($f) ?: $f;
        }
        foreach ($load("$vendor/autoload_files.php") as $f) {
            $p->files[] = realpath($f) ?: $f;
        }
        $p->manifest = self::readManifest($p->root);
        $p->loadAutoload($p->root, $p->manifest);
        // with installed packages, the project's own PSR-4 classes are all compiled, also those only named in strings
        // at run time (frameworks find classes by convention: Blade components, controllers named in route files, ...)
        foreach ($p->packages ? $p->manifest['autoload']['psr-4'] ?? [] : [] as $prefix => $dirs) {
            foreach ((array)$dirs as $d) {
                $path = $p->root . '/' . $d;
                if ($d === '' || $d === '.' || $d === './' || !is_dir($path) || str_contains($path, '/vendor/')) {
                    continue;
                }
                foreach (self::scanClasses($path) as $lc => $f) {
                    if (str_starts_with($lc, strtolower((string)$prefix))) {
                        $p->classmap[$lc] ??= $f;
                        $p->projectClasses[$lc] = $lc;
                    }
                }
            }
        }
        $p->files = array_values(array_unique($p->files));
        return $p;
    }

    /**
     * Globs (absolute) of the files that dynamic includes may load: "extra": {"phpn": {"include": [...]}} of the
     * project (relative to the project root) and of each package (relative to the package), and the built-in hints
     * (INCLUDE_HINTS) for a package the project lists no glob of its own for
     * @return string[]
     */
    public function includeGlobs(): array
    {
        if ($this->root === null) {
            return [];
        }
        $abs = fn (string $base, string $g): string => $g !== '' && $g[0] === '/' ? $g : rtrim($base, '/') . '/' . ltrim($g, './');
        $out = [];
        foreach ((array)($this->manifest['extra']['phpn']['include'] ?? []) as $g) {
            $out[] = $abs($this->root, (string)$g);
        }
        $root = realpath($this->root) ?: $this->root;
        foreach ($this->packages as $name => [$dir, $m]) {
            foreach ((array)($m['extra']['phpn']['include'] ?? []) as $g) {
                $out[] = $abs($dir, (string)$g);
            }
            $own = false;
            foreach ($out as $g) {
                foreach (array_unique([$dir, "$root/vendor/$name"]) as $d) {
                    $own = $own || str_starts_with($g, $d . '/');
                }
            }
            if (!$own) {
                foreach (self::INCLUDE_HINTS[$name] ?? [] as $g) {
                    $out[] = $abs($dir, $g);
                }
            }
        }
        return array_values(array_unique($out));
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

    private function loadAutoload(string $dir, array $m): void
    {
        $a = $m['autoload'] ?? [];
        foreach ($a['psr-4'] ?? [] as $prefix => $dirs) {
            foreach ((array)$dirs as $d) {
                $this->addDir($this->psr4, (string)$prefix, $dir . '/' . $d);
            }
        }
        foreach ($a['psr-0'] ?? [] as $prefix => $dirs) {
            foreach ((array)$dirs as $d) {
                $this->addDir($this->psr0, (string)$prefix, $dir . '/' . $d);
            }
        }
        foreach ($a['classmap'] ?? [] as $path) {
            foreach (self::scanClasses("$dir/$path") as $class => $f) {
                $this->classmap[$class] ??= $f;
            }
        }
        foreach ($a['files'] ?? [] as $f) {
            $this->files[] = realpath("$dir/$f") ?: "$dir/$f";
        }
    }

    private function addDir(array &$map, string $prefix, string $dir): void
    {
        $prefix = trim($prefix, '\\');
        $real = realpath($dir) ?: rtrim($dir, '/');
        if (!in_array($real, $map[$prefix] ?? [], true)) {
            $map[$prefix][] = $real;
        }
    }

    /**
     * Classes, interfaces, traits and enums declared in a file or (recursively) in the .php/.inc files of a directory.
     * @return array<string, string> lowercase fully-qualified name => real path
     */
    public static function scanClasses(string $path): array
    {
        $files = [];
        if (is_file($path)) {
            $files[] = $path;
        } elseif (is_dir($path)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (preg_match('/\.(php|inc)$/', $f->getFilename())) {
                    $files[] = $f->getPathname();
                }
            }
            sort($files);
        }
        $out = [];
        foreach ($files as $f) {
            $real = realpath($f) ?: $f;
            $tokens = array_values(array_filter(
                token_get_all((string)file_get_contents($f)),
                fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            $ns = '';
            $n = count($tokens);
            for ($i = 0; $i < $n; $i++) {
                $t = $tokens[$i];
                if (!is_array($t)) {
                    continue;
                }
                if ($t[0] === T_NAMESPACE) {
                    $next = $tokens[$i + 1] ?? null;
                    $ns = is_array($next) && in_array($next[0], [T_STRING, T_NAME_QUALIFIED], true) ? $next[1] : '';
                } elseif (in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                    $prev = $tokens[$i - 1] ?? null;
                    $next = $tokens[$i + 1] ?? null;
                    // not ::class or new class
                    if (is_array($prev) && in_array($prev[0], [T_DOUBLE_COLON, T_NEW], true)) {
                        continue;
                    }
                    if (is_array($next) && $next[0] === T_STRING) {
                        $out[strtolower(($ns !== '' ? $ns . '\\' : '') . $next[1])] ??= $real;
                    }
                }
            }
        }
        return $out;
    }

    /** Whether a source file belongs to an installed package (vendor/ or a path dependency), not to the project */
    public function isPackageFile(string $file): bool
    {
        if ($this->root !== null && str_starts_with($file, $this->root . '/vendor/')) {
            return true;
        }
        foreach ($this->packageDirs as $d) {
            if (str_starts_with($file, $d . '/')) {
                return true;
            }
        }
        return false;
    }

    /** classmap, then PSR-4 (longest prefix wins), then PSR-0 */
    public function resolveClass(string $class): ?string
    {
        $class = ltrim($class, '\\');
        $lc = strtolower($class);
        if (isset($this->classmap[$lc]) && is_file($this->classmap[$lc])) {
            return $this->classmap[$lc];
        }
        $best = null;
        foreach ($this->psr4 as $prefix => $dirs) {
            $prefix = (string)$prefix;
            if ($prefix !== '' && !str_starts_with($lc, strtolower($prefix) . '\\')) {
                continue;
            }
            $rel = str_replace('\\', '/', $prefix === '' ? $class : substr($class, strlen($prefix) + 1)) . '.php';
            foreach ($dirs as $d) {
                if (is_file("$d/$rel") && ($best === null || strlen($prefix) > $best[0])) {
                    $best = [strlen($prefix), realpath("$d/$rel")];
                }
            }
        }
        if ($best !== null) {
            return $best[1];
        }
        // PSR-0: Vendor\Pkg\Class_Name -> Vendor/Pkg/Class/Name.php, Vendor_Pkg_Class -> Vendor/Pkg/Class.php
        $pos = strrpos($class, '\\');
        $rel = ($pos === false
            ? str_replace('_', '/', $class)
            : str_replace('\\', '/', substr($class, 0, $pos)) . '/' . str_replace('_', '/', substr($class, $pos + 1))) . '.php';
        foreach ($this->psr0 as $prefix => $dirs) {
            if ((string)$prefix !== '' && !str_starts_with($class, (string)$prefix)) {
                continue;
            }
            foreach ($dirs as $d) {
                if (is_file("$d/$rel")) {
                    return realpath("$d/$rel");
                }
            }
        }
        return null;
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
        if ($node instanceof A\StrLit && preg_match('/^\\\\?[A-Za-z_]\w*(\\\\[A-Za-z_]\w*)+$/', $node->value)) {
            // a namespaced class name in a string ('Vendor\\Pkg\\Impl' in an options array, new $class):
            // loaded too when the package autoloader maps it to a file
            $n = ltrim($node->value, '\\');
            $out[strtolower($n)] = $n;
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


    /**
     * Compile-time folding of the feature checks libraries wrap around optional code, so the code for a PHP version
     * or extension that is not there is neither compiled nor followed by the autoload:
     *   if (!function_exists('mb_strlen')) { function mb_strlen(...) {...} }     (removed: phpn has mb_strlen)
     *   if (\PHP_VERSION_ID >= 80000) { return require __DIR__.'/bootstrap80.php'; }
     *   if (extension_loaded('gmp')) {...} else {...}
     * function_exists() folds only for functions phpn implements (true); everything else stays a run-time check.
     * The results equal what the checks return at run time in the built program.
     * @param A\Stmt[] $stmts
     * @return A\Stmt[]
     */
    public static function prune(array $stmts): array
    {
        $out = [];
        $returned = false;
        foreach ($stmts as $s) {
            if ($returned) {
                // unreachable after a return; top-level declarations are still hoisted, as in PHP
                if ($s instanceof A\FunctionDecl || $s instanceof A\ClassDecl) {
                    self::pruneInside($s);
                    $out[] = $s;
                }
                continue;
            }
            if ($s instanceof A\If_) {
                $v = self::fold($s->cond);
                if ($v === true) {
                    array_push($out, ...self::prune($s->then));
                    $returned = $out !== [] && end($out) instanceof A\Return_;
                    continue;
                }
                if ($v === false) {
                    if ($s->elseifs) {
                        [$cond, $body] = array_shift($s->elseifs);
                        $n = new A\If_($cond, $body, $s->elseifs, $s->else);
                        $n->line = $s->line;
                        $n->fileIdx = $s->fileIdx;
                        array_push($out, ...self::prune([$n]));
                    } elseif ($s->else !== null) {
                        array_push($out, ...self::prune($s->else));
                    }
                    $returned = $out !== [] && end($out) instanceof A\Return_;
                    continue;
                }
            }
            self::pruneInside($s);
            $out[] = $s;
            $returned = $s instanceof A\Return_;
        }
        return $out;
    }

    private static function pruneInside(A\Node $node): void
    {
        foreach (get_object_vars($node) as $k => $v) {
            if ($v instanceof A\Node) {
                self::pruneInside($v);
            } elseif (is_array($v) && $v !== []) {
                if (array_is_list($v) && $v[0] instanceof A\Stmt) {
                    $node->$k = self::prune($v);
                } else {
                    foreach ($v as $i => $x) {
                        if ($x instanceof A\Node) {
                            self::pruneInside($x);
                        } elseif (is_array($x)) {
                            // elseifs: [cond, stmts]
                            foreach ($x as $j => $y) {
                                if (is_array($y) && $y !== [] && array_is_list($y) && $y[0] instanceof A\Stmt) {
                                    $v[$i][$j] = self::prune($y);
                                } elseif ($y instanceof A\Node) {
                                    self::pruneInside($y);
                                }
                            }
                            $node->$k = $v;
                        }
                    }
                }
            }
        }
    }

    /** A condition known at compile time (true / false), or null — see prune() */
    public static function foldCondition(A\Expr $e): ?bool
    {
        return self::fold($e);
    }

    /** true / false when $e is known at compile time, null otherwise */
    private static function fold(A\Expr $e): ?bool
    {
        if ($e instanceof A\BoolLit) {
            return $e->value;
        }
        if ($e instanceof A\Unary && $e->op === '!') {
            $v = self::fold($e->expr);
            return $v === null ? null : !$v;
        }
        if ($e instanceof A\Binary && in_array(strtolower($e->op), ['&&', '||', 'and', 'or'], true)) {
            $l = self::fold($e->left);
            $r = self::fold($e->right);
            $and = in_array(strtolower($e->op), ['&&', 'and'], true);
            if ($and) {
                return $l === false || $r === false ? false : ($l === true && $r === true ? true : null);
            }
            return $l === true || $r === true ? true : ($l === false && $r === false ? false : null);
        }
        if ($e instanceof A\Binary && in_array($e->op, ['>=', '>', '<', '<=', '==', '!='], true)
            && $e->left instanceof A\ConstFetch && ltrim($e->left->fallback ?? $e->left->name, '\\') === 'PHP_VERSION'
            && ($e->right instanceof A\FloatLit || $e->right instanceof A\StrLit || $e->right instanceof A\IntLit)) {
            // PHP_VERSION < 8.2: compared as PHP compares the version string with the literal
            $l = Compiler\Builtins::CONSTANTS['PHP_VERSION'][1];
            $r = $e->right->value;
            return match ($e->op) {
                '>=' => $l >= $r, '>' => $l > $r, '<' => $l < $r, '<=' => $l <= $r, '==' => $l == $r, default => $l != $r,
            };
        }
        if ($e instanceof A\Binary && in_array($e->op, ['>=', '>', '<', '<=', '==', '===', '!=', '!=='], true)) {
            $l = self::intConst($e->left);
            $r = self::intConst($e->right);
            if ($l === null || $r === null) {
                return null;
            }
            return match ($e->op) {
                '>=' => $l >= $r, '>' => $l > $r, '<' => $l < $r, '<=' => $l <= $r, '==', '===' => $l === $r, default => $l !== $r,
            };
        }
        if ($e instanceof A\Call && count($e->args) === 1 && $e->args[0]->value instanceof A\StrLit) {
            $fn = strtolower(ltrim($e->fallback ?? $e->name, '\\'));
            $arg = strtolower(ltrim($e->args[0]->value->value, '\\'));
            if ($fn === 'defined') {
                return isset(Compiler\Builtins::CONSTANTS[ltrim($e->args[0]->value->value, '\\')]) ? true : null;
            }
            if ($fn === 'extension_loaded') {
                return Compiler\Builtins::hasExtension($arg);
            }
            if ($fn === 'function_exists') {
                $b = Compiler\Builtins::resolve($arg);
                return isset(Compiler\Builtins::FUNCS[$b]) || isset(Compiler\Builtins::REF_FUNCS[$b]) || in_array($b, ['assert', 'extension_loaded'], true)
                    ? true : null;
            }
        }
        return null;
    }

    private static function intConst(A\Expr $e): ?int
    {
        if ($e instanceof A\IntLit) {
            return $e->value;
        }
        if ($e instanceof A\ConstFetch) {
            $n = ltrim($e->fallback ?? $e->name, '\\');
            if ($n === 'PHP_VERSION_ID' || ltrim($e->name, '\\') === 'PHP_VERSION_ID') {
                return 80300;
            }
            if ($n === 'PHP_MAJOR_VERSION') {
                return 8;
            }
            if ($n === 'PHP_MINOR_VERSION') {
                return 3;
            }
        }
        return null;
    }

    /** `phpn install` (kept for callers of the old API): see Pkg\Manager */
    public static function install(string $root): array
    {
        return (new Pkg\Manager($root))->install();
    }
}
