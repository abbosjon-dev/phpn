<?php

declare(strict_types=1);

namespace Phpn\Tools;

use Phpn\Driver;

/**
 * phpn profile: build, run with the sampling profiler (runtime/profile.c, PHPN_PROFILE=...), then write
 * <prefix>.folded (folded stacks), <prefix>.html (self-contained flame graph: inline SVG, no external files)
 * and print the top functions and lines.
 */
final class Profile
{
    /** @return list<array{0: list<string>, 1: int}> */
    public static function parseFolded(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) as $line) {
            if (preg_match('/^(.*) (\d+)$/', trim($line), $m)) {
                $out[] = [explode(';', $m[1]), (int)$m[2]];
            }
        }
        return $out;
    }

    /** @return list<array{0: int, 1: string, 2: string}> [samples, function, file:line] from <folded>.lines */
    public static function parseLines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $p = explode("\t", $line);
            if (count($p) === 3 && ctype_digit($p[0])) {
                $out[] = [(int)$p[0], $p[1], $p[2]];
            }
        }
        usort($out, fn ($a, $b) => $b[0] <=> $a[0]);
        return $out;
    }

    /** @return array{total: int, self: array<string, int>, incl: array<string, int>} */
    public static function stats(array $stacks): array
    {
        $self = $incl = [];
        $total = 0;
        foreach ($stacks as [$frames, $n]) {
            $total += $n;
            $leaf = end($frames);
            $self[$leaf] = ($self[$leaf] ?? 0) + $n;
            foreach (array_unique($frames) as $f) {
                $incl[$f] = ($incl[$f] ?? 0) + $n;
            }
        }
        arsort($self);
        arsort($incl);
        return ['total' => $total, 'self' => $self, 'incl' => $incl];
    }

    public static function topTable(array $stacks, array $lines = [], int $n = 15): string
    {
        $s = self::stats($stacks);
        if ($s['total'] === 0) {
            return "no samples (the program ran for less than a millisecond of CPU time?)\n";
        }
        $pct = fn (int $v) => sprintf('%5.1f%%', 100 * $v / $s['total']);
        $out = sprintf("%d samples\n\n  %-6s %-6s  %s\n", $s['total'], 'self', 'total', 'function');
        foreach (array_slice($s['self'], 0, $n, true) as $fn => $v) {
            $out .= sprintf("  %s %s  %s\n", $pct($v), $pct($s['incl'][$fn]), $fn);
        }
        if ($lines) {
            $out .= sprintf("\n  %-6s  %s\n", 'self', 'line');
            foreach (array_slice($lines, 0, $n) as [$v, $fn, $where]) {
                $out .= sprintf("  %s  %s  (%s)\n", $pct($v), $where, $fn);
            }
        }
        return $out;
    }

    /** call tree: name => [n, children] */
    private static function tree(array $stacks): array
    {
        $root = ['n' => 0, 'c' => []];
        foreach ($stacks as [$frames, $n]) {
            $root['n'] += $n;
            $node = &$root;
            foreach ($frames as $i => $f) {
                if ($i === 0 && count($frames) > 0 && $f === '{main}') {
                    // all stacks share {main} as the root: it is the root node itself
                    continue;
                }
                $node['c'][$f] ??= ['n' => 0, 'c' => []];
                $node = &$node['c'][$f];
                $node['n'] += $n;
            }
            unset($node);
        }
        return $root;
    }

    private static function color(string $name): string
    {
        $h = crc32($name);
        if (str_starts_with($name, '{')) {
            return 'hsl(220,12%,72%)';
        }
        return sprintf('hsl(%d,%d%%,%d%%)', 8 + $h % 42, 70 + ($h >> 8) % 25, 55 + ($h >> 16) % 12);
    }

    /** Self-contained HTML page: flame graph (inline SVG, hover = details, click = zoom) + top tables */
    public static function flamegraphHtml(array $stacks, array $lines = [], string $title = 'phpn profile'): string
    {
        $tree = self::tree($stacks);
        $total = max(1, $tree['n']);
        $width = 1200;
        $rowH = 18;
        $rects = [];
        $maxDepth = 0;
        $walk = function (string $name, array $node, float $x, int $depth) use (&$walk, &$rects, &$maxDepth, $total, $width): void {
            $w = $node['n'] / $total * $width;
            if ($w < 0.3) {
                return;
            }
            $maxDepth = max($maxDepth, $depth);
            $rects[] = [$name, $x, $w, $depth, $node['n']];
            ksort($node['c']);
            foreach ($node['c'] as $cn => $child) {
                $walk((string)$cn, $child, $x, $depth + 1);
                $x += $child['n'] / $total * $width;
            }
        };
        $walk('{main}', $tree, 0.0, 0);
        $height = ($maxDepth + 1) * $rowH;
        $svg = '';
        foreach ($rects as $i => [$name, $x, $w, $depth, $n]) {
            $y = $height - ($depth + 1) * $rowH; // flame graph: root at the bottom
            $label = htmlspecialchars($name, ENT_QUOTES);
            $pct = sprintf('%.1f', 100 * $n / $total);
            $text = $w > 30 ? sprintf('<text x="%.1f" y="%d">%s</text>', $x + 3, $y + 13,
                htmlspecialchars(self::fit($name, (int)(($w - 6) / 7)), ENT_QUOTES)) : '';
            $svg .= sprintf('<g class="f" data-x="%.2f" data-w="%.2f" data-d="%d" data-n="%s"><title>%s — %d samples (%s%%)</title>'
                . '<rect x="%.2f" y="%d" width="%.2f" height="%d" fill="%s" rx="2"/>%s</g>' . "\n",
                $x, $w, $depth, $label, $label, $n, $pct, $x, $y, max(0.1, $w - 0.5), $rowH - 1, self::color($name), $text);
        }
        $s = self::stats($stacks);
        $rows = '';
        foreach (array_slice($s['self'], 0, 25, true) as $fn => $v) {
            $rows .= sprintf('<tr><td class="n">%.1f%%</td><td class="n">%.1f%%</td><td class="n">%d</td><td>%s</td></tr>',
                100 * $v / $total, 100 * $s['incl'][$fn] / $total, $v, htmlspecialchars($fn));
        }
        $lineRows = '';
        foreach (array_slice($lines, 0, 25) as [$v, $fn, $where]) {
            $lineRows .= sprintf('<tr><td class="n">%.1f%%</td><td class="n">%d</td><td>%s</td><td>%s</td></tr>',
                100 * $v / $total, $v, htmlspecialchars($where), htmlspecialchars($fn));
        }
        $lineTable = $lineRows === '' ? '' : '<h2>Top lines</h2><table><tr><th>self</th><th>samples</th><th>line</th><th>function</th></tr>' . $lineRows . '</table>';
        $t = htmlspecialchars($title);
        return <<<HTML
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>$t</title>
<style>
:root { --bg: #fff; --fg: #1d1d1f; --muted: #6e6e73; --line: #e5e5ea; }
@media (prefers-color-scheme: dark) { :root { --bg: #161618; --fg: #f2f2f7; --muted: #98989d; --line: #2c2c2e; } }
body { margin: 0; padding: 16px 24px; background: var(--bg); color: var(--fg); font: 14px/1.4 system-ui, sans-serif; font-variant-ligatures: none; }
h1 { font-size: 18px; margin: 0 0 4px; } h2 { font-size: 15px; margin: 28px 0 8px; }
.meta { color: var(--muted); margin-bottom: 12px; }
#wrap { overflow: hidden; border: 1px solid var(--line); border-radius: 6px; padding: 4px; }
svg { display: block; font: 12px ui-monospace, Menlo, Consolas, monospace; }
svg text { fill: #1d1d1f; pointer-events: none; }
g.f { cursor: pointer; } g.f:hover rect { stroke: var(--fg); stroke-width: .7; }
#info { height: 20px; margin: 8px 0; color: var(--muted); font-family: ui-monospace, monospace; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
table { border-collapse: collapse; min-width: 520px; } td, th { padding: 3px 10px; border-bottom: 1px solid var(--line); text-align: left; }
td.n { text-align: right; font-variant-numeric: tabular-nums; } th { color: var(--muted); font-weight: 500; }
button { font: inherit; padding: 2px 10px; }
</style></head><body>
<h1>$t</h1>
<div class="meta">{$s['total']} samples · click a frame to zoom, <button id="reset">reset zoom</button></div>
<div id="wrap"><svg id="fg" width="$width" height="$height" viewBox="0 0 $width $height">
$svg</svg></div>
<div id="info">hover a frame</div>
<h2>Top functions (self time)</h2>
<table><tr><th>self</th><th>total</th><th>samples</th><th>function</th></tr>$rows</table>
$lineTable
<script>
(function () {
  // data-x / data-w are in units of a $width-wide graph; the drawing follows the container's width
  var B = $width, H = $height, cur = [0, B, 0], svg = document.getElementById('fg'), wrap = document.getElementById('wrap');
  var frames = [].slice.call(document.querySelectorAll('g.f')), info = document.getElementById('info');
  function fit(s, n) { n = Math.floor(n); return n < 2 ? '' : (s.length <= n ? s : s.slice(0, n - 1) + '\u2026'); }
  function zoom(x0, w0, d0) {
    cur = [x0, w0, d0];
    var W = Math.max(200, wrap.clientWidth - 8);
    svg.setAttribute('width', W); svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
    frames.forEach(function (g) {
      var x = +g.dataset.x, w = +g.dataset.w, d = +g.dataset.d, r = g.querySelector('rect'), t = g.querySelector('text');
      var vis = d < d0 || (x + w > x0 + 1e-6 && x < x0 + w0 - 1e-6);
      g.style.display = vis ? '' : 'none';
      if (!vis) return;
      var nx = d < d0 ? 0 : (x - x0) / w0 * W, nw = d < d0 ? W : w / w0 * W;
      r.setAttribute('x', nx); r.setAttribute('width', Math.max(0.1, nw - 0.5));
      if (!t && nw > 30) {
        t = document.createElementNS('http://www.w3.org/2000/svg', 'text');
        t.setAttribute('y', +r.getAttribute('y') + 13);
        g.appendChild(t);
      }
      if (t) { t.setAttribute('x', nx + 3); t.textContent = fit(g.dataset.n, (nw - 6) / 7); t.style.display = nw > 30 ? '' : 'none'; }
    });
  }
  frames.forEach(function (g) {
    g.addEventListener('click', function () { zoom(+g.dataset.x, +g.dataset.w, +g.dataset.d); });
    g.addEventListener('mouseenter', function () { info.textContent = g.querySelector('title').textContent; });
  });
  document.getElementById('reset').addEventListener('click', function () { zoom(0, B, 0); });
  window.addEventListener('resize', function () { zoom(cur[0], cur[1], cur[2]); });
  zoom(0, B, 0);
})();
</script>
</body></html>
HTML;
    }

    private static function fit(string $s, int $chars): string
    {
        if ($chars < 2) {
            return '';
        }
        return strlen($s) <= $chars ? $s : substr($s, 0, max(1, $chars - 1)) . '…';
    }

    /** paths of the lines table relative to $base (the profiled program's directory) when they are inside it */
    public static function relativeLines(array $lines, string $base): array
    {
        $base = rtrim($base, '/') . '/';
        foreach ($lines as &$l) {
            if (str_starts_with($l[2], $base)) {
                $l[2] = substr($l[2], strlen($base));
            }
        }
        return $lines;
    }

    /** phpn profile [file.php] [-o prefix] [--hz N] [--top N] [args...] | phpn profile --from out.folded [-o prefix] */
    public static function cli(Driver $driver, array $args): int
    {
        $file = null;
        $from = null;
        $prefix = null;
        $hz = null;
        $top = 15;
        $pass = [];
        while ($args) {
            $a = array_shift($args);
            if ($a === '-o') {
                $prefix = array_shift($args);
            } elseif ($a === '--hz') {
                $hz = (int)array_shift($args);
            } elseif ($a === '--top') {
                $top = (int)array_shift($args);
            } elseif ($a === '--from') {
                $from = (string)array_shift($args);
            } elseif ($a === '-h' || $a === '--help') {
                echo "usage: phpn profile [file.php] [-o prefix] [--hz N] [--top N] [-- args...]\n"
                    . "       phpn profile --from out.folded [-o prefix] [--top N]   (HTML + table from a PHPN_PROFILE run)\n";
                return 0;
            } elseif ($a === '--') {
                $pass = array_merge($pass, $args);
                $args = [];
            } elseif ($file === null && (is_dir($a) || str_ends_with($a, '.php'))) {
                $file = $a;
            } else {
                $pass[] = $a;
            }
        }
        if ($from !== null) {
            if (!is_file($from)) {
                fwrite(STDERR, "phpn profile: $from not found\n");
                return 1;
            }
            $prefix ??= preg_replace('/\.folded$/', '', $from);
            $stacks = self::parseFolded((string)file_get_contents($from));
            $lines = is_file("$from.lines") ? self::relativeLines(self::parseLines((string)file_get_contents("$from.lines")), getcwd() ?: '/') : [];
            file_put_contents("$prefix.html", self::flamegraphHtml($stacks, $lines, 'phpn profile: ' . basename($from)));
            fwrite(STDERR, self::topTable($stacks, $lines, $top));
            fwrite(STDERR, "\n  flame graph: $prefix.html\n");
            return 0;
        }
        $file ??= 'main.php';
        if (is_dir($file)) {
            $file = rtrim($file, '/') . '/main.php';
        }
        if (!is_file($file)) {
            fwrite(STDERR, "phpn profile: $file not found\n");
            return 1;
        }
        $prefix ??= preg_replace('/\.php$/', '', basename($file)) . '.profile';
        $bin = sys_get_temp_dir() . '/phpn-profile-' . getmypid();
        $driver->build($file, $bin);
        $folded = $prefix . '.folded';
        @unlink($folded);
        $env = getenv() + [];
        $env['PHPN_PROFILE'] = $folded;
        if ($hz) {
            $env['PHPN_PROFILE_HZ'] = (string)$hz;
        }
        $t = microtime(true);
        $proc = proc_open(array_merge([$bin], $pass), [STDIN, STDOUT, STDERR], $pipes, null, $env);
        $code = proc_close($proc);
        $elapsed = microtime(true) - $t;
        @unlink($bin);
        if (!is_file($folded)) {
            fwrite(STDERR, "phpn profile: no profile was written (the program crashed or was killed?)\n");
            return $code ?: 1;
        }
        $stacks = self::parseFolded((string)file_get_contents($folded));
        $lines = is_file("$folded.lines") ? self::parseLines((string)file_get_contents("$folded.lines")) : [];
        $lines = self::relativeLines($lines, dirname((string)realpath($file)));
        file_put_contents("$prefix.html", self::flamegraphHtml($stacks, $lines, 'phpn profile: ' . basename($file)));
        fwrite(STDERR, sprintf("\nphpn profile: %s, %.2fs wall\n", basename($file), $elapsed));
        fwrite(STDERR, self::topTable($stacks, $lines, $top));
        fwrite(STDERR, "\n  flame graph: $prefix.html\n  folded stacks: $folded (flamegraph.pl, speedscope)\n");
        return $code;
    }
}
