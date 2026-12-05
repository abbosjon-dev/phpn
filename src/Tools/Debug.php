<?php

declare(strict_types=1);

namespace Phpn\Tools;

use Phpn\Driver;

/**
 * phpn debug: line mapping for the generated C.
 *
 * CodeGen (lineDirectives) puts `#line N "file.php"` before every PHP statement. finishC() then
 *  - repeats a function's first directive right after its opening brace, so the prologue (frame push, parameter
 *    checks) belongs to the function's first PHP line: a breakpoint or "step in" lands in PHP, not in C;
 *  - after every top-level closing brace points the lines back at the generated C file itself, so helpers
 *    without PHP statements (argument wrappers, tables, init code) do not borrow the previous PHP line.
 */
final class Debug
{
    public static function finishC(string $c, string $cFile): string
    {
        $lines = explode("\n", $c);
        $out = [];
        $quoted = '"' . addcslashes($cFile, "\"\\") . '"';
        $n = count($lines);
        $cur = null; // the PHP line the following C lines belong to (`#line N` numbers the NEXT line only for us)
        for ($i = 0; $i < $n; $i++) {
            $l = $lines[$i];
            if (str_starts_with($l, '#line ')) {
                $cur = $l;
                $out[] = $l;
                continue;
            }
            if ($l !== '' && $l[0] !== ' ' && $l[0] !== '#' && str_ends_with($l, '{') && str_contains($l, '(') && !str_contains($l, '=')) {
                $out[] = $l;
                // function definition: its prologue belongs to its first PHP statement (if it has any)
                for ($j = $i + 1; $j < $n && !str_starts_with($lines[$j], '}'); $j++) {
                    if (str_starts_with($lines[$j], '#line ')) {
                        $cur = $lines[$j];
                        break;
                    }
                }
                continue;
            }
            if ($l !== '' && $l[0] === '}') {
                $out[] = $l;
                $out[] = '#line ' . (count($out) + 2) . ' ' . $quoted;
                $cur = null;
                continue;
            }
            if ($cur !== null && $l !== '') {
                $out[] = $cur; // every C line of a statement maps to the same PHP line
            }
            $out[] = $l;
        }
        return implode("\n", $out);
    }

    /**
     * phpn debug [file.php] [-o out] [--build-only] [--lldb] [args...]: build with -O0 -g and `#line` mapping, then start
     * gdb with the phpn pretty-printers (tools/gdb/phpn.py) — `break file.php:12`, `next`, `phpn-step`, `p v_name`.
     */
    public static function cli(Driver $driver, array $args): int
    {
        $file = null;
        $out = null;
        $buildOnly = false;
        $lldb = false;
        $pass = [];
        while ($args) {
            $a = array_shift($args);
            if ($a === '-o') {
                $out = array_shift($args);
            } elseif ($a === '--build-only') {
                $buildOnly = true;
            } elseif ($a === '--lldb') {
                $lldb = true;
            } elseif ($file === null && $pass === [] && (is_dir($a) || str_ends_with($a, '.php'))) {
                $file = $a;
            } else {
                $pass[] = $a;
            }
        }
        $file ??= 'main.php';
        if (is_dir($file)) {
            $file = rtrim($file, '/') . '/main.php';
        }
        if (!is_file($file)) {
            fwrite(STDERR, "phpn debug: $file not found\n");
            return 1;
        }
        if ($out === null) {
            $dir = sys_get_temp_dir() . '/phpn-debug-' . md5(realpath($file));
            @mkdir($dir, 0777, true);
            $out = $dir . '/' . preg_replace('/\.php$/', '', basename($file));
        }
        $bin = self::build($driver, $file, $out);
        fwrite(STDERR, "phpn debug: built $bin (C with #line mapping: $bin.c)\n");
        if ($buildOnly) {
            return 0;
        }
        $root = dirname(__DIR__, 2);
        if ($lldb) {
            $cmd = array_merge(['lldb', '--', $bin], $pass);
        } else {
            $cmd = array_merge(['gdb', '-q', '-x', "$root/tools/gdb/phpn.py", '-ex', 'set breakpoint pending on',
                '-ex', 'skip -gfi ' . $root . '/runtime/*', '--args', $bin], $pass);
        }
        $p = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes);
        return $p === false ? 1 : proc_close($p);
    }

    /** debug build: -O0 for the program, -g, `#line` directives; returns the binary path */
    public static function build(Driver $driver, string $file, string $out): string
    {
        $driver->debug = true;
        $driver->appOptLevel = '-O0';
        return $driver->build($file, $out);
    }

    /** C name of a generated function -> PHP name (f_foo, m_Cls_method, closures) for stack frames */
    public static function phpName(string $cfn): string
    {
        if ($cfn === 'phpn_main') {
            return '{main}';
        }
        if (preg_match('/^(f|fw|m|gb)_(.+)$/', $cfn, $m)) {
            $parts = self::demangleParts($m[2]);
            if ($m[1] === 'm' && count($parts) >= 2) {
                return $parts[0] . '->' . $parts[1];
            }
            return implode('::', $parts) . ($m[1] === 'gb' ? ' (generator)' : '');
        }
        if (preg_match('/closure|^cf_|^cl_/', $cfn)) {
            return '{closure}';
        }
        return $cfn;
    }

    /** CodeGen::mangle() reversed: `__` -> `_`, `_xHH` -> byte; a single `_` separates parts */
    public static function demangleParts(string $s): array
    {
        $parts = [''];
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($ch !== '_') {
                $parts[count($parts) - 1] .= $ch;
            } elseif (($s[$i + 1] ?? '') === '_') {
                $parts[count($parts) - 1] .= '_';
                $i++;
            } elseif (($s[$i + 1] ?? '') === 'x' && preg_match('/^[0-9a-f]{2}$/', substr($s, $i + 2, 2))) {
                $parts[count($parts) - 1] .= chr(hexdec(substr($s, $i + 2, 2)));
                $i += 3;
            } else {
                $parts[] = '';
            }
        }
        return $parts;
    }

    /** C variable name of a PHP local/global -> `$name` (v_x, g_x), or null for internal temporaries */
    public static function phpVar(string $c): ?string
    {
        if (preg_match('/^[vg]_(.+)$/', $c, $m)) {
            $p = self::demangleParts($m[1]);
            return count($p) === 1 ? '$' . $p[0] : null;
        }
        return $c === 'this_' ? '$this' : null;
    }
}
