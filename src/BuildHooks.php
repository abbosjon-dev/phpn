<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Build hooks: code that a program will hand to eval() at run time, produced at build time by running the project's
 * own packages under the PHP that runs phpn. phpn compiles that code in as eval units; eval() finds a unit by its code
 * (docs/tools/packages.md#eval).
 *
 *  - Twig: every template is compiled to PHP with twig's own compiler (the vendor/ copy, so the same version) and the
 *    template classes are compiled into the binary. At run time Twig finds the class already declared and never
 *    calls eval(); when the class name differs (another twig option or working directory), the eval() of the code
 *    twig generates matches a unit except for the class names, and those names become aliases of the compiled classes.
 *      "extra": {"phpn": {"twig": {"paths": ["templates"], "options": {"autoescape": "html"}}}}
 *      "extra": {"phpn": {"twig": {"environment": "config/twig.php"}}}   (a file that returns the Twig\Environment)
 *    Without configuration: when twig/twig is installed and the project has a templates/ directory.
 *  - Any eval code: "extra": {"phpn": {"eval": "build/eval.php"}} — a file that returns a list of code strings.
 */
final class BuildHooks
{
    /** @return list<array{0: string, 1: string}> [label, code] */
    public static function evalSources(Packages $pk, bool $verbose = false): array
    {
        if ($pk->root === null) {
            return [];
        }
        $cfg = $pk->manifest['extra']['phpn'] ?? [];
        $job = [];
        if (isset($pk->packages['twig/twig'])) {
            if (isset($cfg['twig']) && $cfg['twig'] !== false) {
                $job['twig'] = is_array($cfg['twig']) ? $cfg['twig'] : [];
            } elseif (!isset($cfg['twig']) && is_dir($pk->root . '/templates')) {
                $job['twig'] = ['paths' => ['templates']];
            }
        }
        if (isset($cfg['eval']) && is_string($cfg['eval'])) {
            $job['eval'] = $cfg['eval'];
        }
        if (!is_file($pk->root . '/vendor/autoload.php')) {
            unset($job['twig']);
        }
        if ($job === []) {
            return [];
        }
        $dir = sys_get_temp_dir() . '/phpn-hooks-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0700, true);
        try {
            file_put_contents("$dir/job.json", json_encode($job));
            file_put_contents("$dir/hook.php", self::SCRIPT);
            $cmd = [PHP_BINARY, '-d', 'display_errors=stderr', "$dir/hook.php", $pk->root, "$dir/job.json", "$dir/out.json"];
            $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $pk->root);
            if (!is_resource($proc)) {
                fwrite(STDERR, "warning: build hooks: cannot run PHP\n");
                return [];
            }
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($stderr !== '' && ($verbose || $code !== 0)) {
                fwrite(STDERR, $stderr);
            } elseif (preg_match_all('/^warning: .*\n/m', $stderr, $m)) {
                fwrite(STDERR, implode('', $m[0])); // templates that are not compiled in
            }
            $out = json_decode((string)@file_get_contents("$dir/out.json"), true);
            if ($code !== 0 || !is_array($out)) {
                fwrite(STDERR, "warning: build hooks failed (eval() code for twig templates is not compiled in)\n"
                    . ($verbose ? '' : trim($stdout . "\n" . $stderr) . "\n"));
                return [];
            }
            if ($verbose) {
                foreach ($out as [$label]) {
                    fwrite(STDERR, "eval unit: $label\n");
                }
            }
            return array_values(array_filter($out, fn ($u) => is_array($u) && is_string($u[0] ?? null) && is_string($u[1] ?? null)));
        } finally {
            foreach (['job.json', 'hook.php', 'out.json'] as $f) {
                @unlink("$dir/$f");
            }
            @rmdir($dir);
        }
    }

    /**
     * The classes, interfaces and traits eval() code declares (`class Name`, outside strings and comments, in order)
     * and the code with each of those names, as a whole identifier, replaced by "\1<index>\1". At run time
     * phpn_eval_dyn (runtime/stdlib.c) computes the same for code that matches no eval unit exactly.
     * @return array{0: string, 1: list<string>}
     */
    public static function evalSkeleton(string $s): array
    {
        $n = strlen($s);
        $ident = static fn (string $c): bool => ctype_alnum($c) || $c === '_' || ord($c) >= 0x80;
        $names = [];
        $php = true;
        $i = 0;
        while ($i < $n) {
            if (!$php) {
                $j = strpos($s, '<?', $i);
                if ($j === false) {
                    break;
                }
                $i = $j + 2;
                if (strncasecmp(substr($s, $i, 3), 'php', 3) === 0) {
                    $i += 3;
                } elseif (($s[$i] ?? '') === '=') {
                    $i++;
                }
                $php = true;
                continue;
            }
            $c = $s[$i];
            $next = $s[$i + 1] ?? '';
            if ($c === "'" || $c === '"' || $c === '`') {
                for ($i++; $i < $n && $s[$i] !== $c; $i++) {
                    if ($s[$i] === '\\') {
                        $i++;
                    }
                }
                $i++;
            } elseif ($c === '?' && $next === '>') {
                $php = false;
                $i += 2;
            } elseif (($c === '#' && $next !== '[') || ($c === '/' && $next === '/')) {
                while ($i < $n && $s[$i] !== "\n" && !($s[$i] === '?' && ($s[$i + 1] ?? '') === '>')) {
                    $i++;
                }
            } elseif ($c === '/' && $next === '*') {
                for ($i += 2; $i + 1 < $n && !($s[$i] === '*' && $s[$i + 1] === '/'); $i++);
                $i += 2;
            } elseif ($ident($c)) {
                $st = $i;
                while ($i < $n && $ident($s[$i])) {
                    $i++;
                }
                $word = strtolower(substr($s, $st, $i - $st));
                $b = $st;
                while ($b > 0 && ctype_space($s[$b - 1])) {
                    $b--;
                }
                $member = $b > 0 && in_array($s[$b - 1], [':', '>', '$'], true);
                if (in_array($word, ['class', 'interface', 'trait'], true) && !$member && $i < $n && ctype_space($s[$i])) {
                    $j = $i;
                    while ($j < $n && ctype_space($s[$j])) {
                        $j++;
                    }
                    $ns = $j;
                    while ($j < $n && $ident($s[$j])) {
                        $j++;
                    }
                    $name = substr($s, $ns, $j - $ns);
                    if ($name !== '' && !ctype_digit($name[0]) && !in_array(strtolower($name), ['extends', 'implements'], true)
                        && !in_array($name, $names, true) && count($names) < 32) {
                        $names[] = $name;
                    }
                    $i = $j;
                }
            } else {
                $i++;
            }
        }
        if ($names === []) {
            return [$s, []];
        }
        $index = array_flip($names);
        $skel = preg_replace_callback('/[A-Za-z0-9_\x80-\xff]+/', fn ($m) => !ctype_digit($m[0][0]) && isset($index[$m[0]])
            ? "\1" . $index[$m[0]] . "\1" : $m[0], $s);
        return [$skel, $names];
    }

    /** run by the host PHP in the project root: argv = root, job file, output file */
    private const SCRIPT = <<<'PHP'
<?php
[, $root, $jobFile, $outFile] = $argv;
chdir($root);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
}
$job = json_decode(file_get_contents($jobFile), true);
$out = [];

/** template names a twig loader can load */
function phpn_twig_names($loader, string $root): array
{
    $names = [];
    if ($loader instanceof \Twig\Loader\FilesystemLoader) {
        $rootPath = (new \ReflectionProperty($loader, 'rootPath'))->getValue($loader);
        foreach ($loader->getNamespaces() as $ns) {
            foreach ($loader->getPaths($ns) as $p) {
                $abs = preg_match('#^(/|[A-Za-z]:[\\\\/])#', $p) ? $p : $rootPath . $p;
                if (!is_dir($abs)) {
                    continue;
                }
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(rtrim($abs, '/\\')) + 1));
                    if ($f->isFile() && !preg_match('#(^|/)\.#', $rel)) {
                        $names[] = ($ns === \Twig\Loader\FilesystemLoader::MAIN_NAMESPACE ? '' : "@$ns/") . $rel;
                    }
                }
            }
        }
    } elseif ($loader instanceof \Twig\Loader\ArrayLoader) {
        $names = array_keys((new \ReflectionProperty($loader, 'templates'))->getValue($loader));
    } elseif ($loader instanceof \Twig\Loader\ChainLoader) {
        foreach ($loader->getLoaders() as $l) {
            $names = array_merge($names, phpn_twig_names($l, $root));
        }
    }
    sort($names);
    return array_values(array_unique($names));
}

if (isset($job['twig'])) {
    $t = $job['twig'];
    if (!empty($t['environment'])) {
        $env = require $root . '/' . $t['environment'];
        if (!$env instanceof \Twig\Environment) {
            fwrite(STDERR, "phpn: {$t['environment']} must return a Twig\\Environment\n");
            exit(1);
        }
    } else {
        $loader = new \Twig\Loader\FilesystemLoader([], $root);
        foreach ((array)($t['paths'] ?? ['templates']) as $ns => $paths) {
            foreach ((array)$paths as $p) {
                if (is_dir(preg_match('#^(/|[A-Za-z]:[\\\\/])#', $p) ? $p : "$root/$p")) {
                    is_int($ns) ? $loader->addPath($p) : $loader->addPath($p, $ns);
                }
            }
        }
        $env = new \Twig\Environment($loader, $t['options'] ?? []);
    }
    foreach ($t['templates'] ?? phpn_twig_names($env->getLoader(), $root) as $name) {
        try {
            $out[] = ["twig template $name", '?>' . $env->compileSource($env->getLoader()->getSourceContext($name))];
        } catch (\Throwable $e) {
            $hint = preg_match('/^Unknown "/', $e->getMessage()) && !isset($t['environment'])
                ? ' (filters, functions and tests must be known when templates compile: point extra.phpn.twig.environment'
                    . ' to a file that returns the Twig\Environment with its extensions, see docs/language/eval-include.md)'
                : '';
            fwrite(STDERR, "warning: twig template $name is not compiled in: " . $e->getMessage() . "$hint\n");
        }
    }
}
if (isset($job['eval'])) {
    $codes = require $root . '/' . $job['eval'];
    foreach ((array)$codes as $k => $c) {
        if (is_string($c)) {
            $out[] = [is_string($k) ? $k : "{$job['eval']} #$k", $c];
        }
    }
}
file_put_contents($outFile, json_encode($out));
PHP;
}
