<?php

declare(strict_types=1);

namespace Phpn\Lsp;

/**
 * Workspace symbol index: classes and functions of the project (*.php, views/*.tpl {script} excluded), phpn's
 * own PHP libraries (lib/*.php: Phpn\App, Phpn\Model, Phpn\Server, helpers) and the prelude (Exception & co.).
 * Files open in the editor are re-indexed from the buffer on every change.
 */
final class Index
{
    /** @var array<string, Scanner> path -> scanned file */
    public array $files = [];
    /** @var array<string, array> lowercase FQN -> class */
    public array $classes = [];
    /** @var array<string, array> lowercase FQN -> function */
    public array $functions = [];
    /** @var array<string, list<string>> lowercase short class name -> FQNs */
    public array $short = [];
    /** @var array<string, true> paths that belong to phpn itself (lib/, prelude) */
    public array $library = [];
    public ?string $root = null;

    public function __construct(public readonly string $phpnRoot)
    {
    }

    public function indexLibrary(): void
    {
        $files = array_merge([$this->phpnRoot . '/src/prelude.php'], glob($this->phpnRoot . '/lib/*.php') ?: []);
        foreach ($files as $f) {
            $this->library[$f] = true;
            $this->update($f, (string)file_get_contents($f));
        }
    }

    public function indexWorkspace(string $root, int $max = 4000): void
    {
        $this->root = $root;
        $n = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            fn (\SplFileInfo $f) => !($f->isDir() && in_array($f->getFilename(), ['.git', 'node_modules', 'dist', 'build', '.cache'], true))
        ));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php' || ++$n > $max) {
                continue;
            }
            $path = $f->getPathname();
            if (str_starts_with($path, $this->phpnRoot . '/lib/') || $path === $this->phpnRoot . '/src/prelude.php') {
                continue;
            }
            $text = @file_get_contents($path);
            if ($text !== false && strlen($text) < 2_000_000) {
                $this->update($path, $text);
            }
        }
    }

    public function update(string $path, string $text): Scanner
    {
        $this->remove($path);
        $s = new Scanner($path, $text);
        $this->files[$path] = $s;
        foreach ($s->classes as $c) {
            $this->classes[strtolower($c['name'])] = $c;
            $this->short[strtolower($c['short'])][] = $c['name'];
        }
        foreach ($s->functions as $f) {
            $this->functions[strtolower($f['name'])] ??= $f;
        }
        return $s;
    }

    public function remove(string $path): void
    {
        $old = $this->files[$path] ?? null;
        if ($old === null) {
            return;
        }
        foreach ($old->classes as $c) {
            $lc = strtolower($c['name']);
            if (($this->classes[$lc]['file'] ?? null) === $path) {
                unset($this->classes[$lc]);
            }
            $sk = strtolower($c['short']);
            $this->short[$sk] = array_values(array_diff($this->short[$sk] ?? [], [$c['name']]));
        }
        foreach ($old->functions as $f) {
            if (($this->functions[strtolower($f['name'])]['file'] ?? null) === $path) {
                unset($this->functions[strtolower($f['name'])]);
            }
        }
        unset($this->files[$path]);
    }

    public function cls(?string $fqn): ?array
    {
        if ($fqn === null || $fqn === '') {
            return null;
        }
        return $this->classes[strtolower(ltrim($fqn, '\\'))] ?? null;
    }

    /** class by short name (templates use short names: `{use TaskStore as $s}`, `{props Task $t}`) */
    public function byShort(string $name): ?array
    {
        if (str_contains($name, '\\')) {
            return $this->cls($name);
        }
        $c = $this->short[strtolower($name)] ?? [];
        // prefer project classes over phpn's library
        usort($c, fn ($a, $b) => (int)isset($this->library[$this->cls($a)['file'] ?? '']) <=> (int)isset($this->library[$this->cls($b)['file'] ?? '']));
        return $c ? $this->cls($c[0]) : null;
    }

    /** the class and its ancestors (parents, traits, interfaces), nearest first */
    public function lineage(string $fqn, int $depth = 0): array
    {
        $c = $this->cls($fqn);
        if ($c === null || $depth > 20) {
            return [];
        }
        $out = [$c];
        foreach ($c['traits'] as $t) {
            $out = array_merge($out, $this->lineage($t, $depth + 1));
        }
        if ($c['parent'] !== null) {
            $out = array_merge($out, $this->lineage($c['parent'], $depth + 1));
        }
        foreach ($c['interfaces'] as $i) {
            $out = array_merge($out, $this->lineage($i, $depth + 1));
        }
        return $out;
    }

    public function method(string $class, string $name): ?array
    {
        foreach ($this->lineage($class) as $c) {
            if (isset($c['methods'][strtolower($name)])) {
                return $c['methods'][strtolower($name)];
            }
        }
        return null;
    }

    public function prop(string $class, string $name): ?array
    {
        foreach ($this->lineage($class) as $c) {
            if (isset($c['props'][$name])) {
                return $c['props'][$name];
            }
        }
        return null;
    }

    public function constant(string $class, string $name): ?array
    {
        foreach ($this->lineage($class) as $c) {
            if (isset($c['consts'][$name])) {
                return $c['consts'][$name];
            }
        }
        return null;
    }

    /** all members visible on the class: [methods, props, consts] keyed by name (nearest declaration wins) */
    public function members(string $class): array
    {
        $m = $p = $k = [];
        foreach ($this->lineage($class) as $c) {
            $m += $c['methods'];
            $p += $c['props'];
            $k += $c['consts'];
        }
        return [$m, $p, $k];
    }

    /** function by name as written in a namespace (namespaced first, then global) */
    public function func(string $name, string $ns = '', array $useFns = []): ?array
    {
        $name = ltrim($name, '\\');
        $lc = strtolower($name);
        if (isset($useFns[$lc])) {
            return $this->functions[strtolower($useFns[$lc])] ?? null;
        }
        if ($ns !== '' && isset($this->functions[strtolower("$ns\\$name")])) {
            return $this->functions[strtolower("$ns\\$name")];
        }
        return $this->functions[$lc] ?? null;
    }
}
