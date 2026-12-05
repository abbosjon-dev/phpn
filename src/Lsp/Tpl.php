<?php

declare(strict_types=1);

namespace Phpn\Lsp;

use Phpn\Dialect\Expr;
use Phpn\Dialect\Project;

/**
 * Editor support for .tpl templates: declarations ({props}, {state}, {use}, {script} functions), the tag/attribute
 * context at the cursor, widget attributes (read from lib/View.php: the props each widget class reads) and
 * components (views/**.tpl with their {props}).
 */
final class Tpl
{
    public const CONTROL = ['if', 'elseif', 'else', 'foreach', 'foreachelse', 'list', 'empty', 'await', 'loading', 'error',
        'props', 'state', 'use', 'slot', 'script', 'include', 'extends', 'block', 'csrf'];
    public const BLOCK = ['if', 'foreach', 'list', 'await', 'loading', 'error', 'script', 'block'];
    public const EVENTS = ['click', 'tap', 'hold', 'swipe', 'change', 'enter', 'blur', 'close', 'refresh'];

    /** @var array<string, string>|null tag -> widget class (Phpn\View\...) */
    private static ?array $widgets = null;
    /** @var array<string, list<string>>|null widget class -> attributes */
    private static ?array $attrs = null;

    /** @var array<string, array{type: ?string, line: int, col: int, kind: string, expr?: string}> */
    public array $vars = [];
    public ?Scanner $script = null;
    public int $scriptStart = -1;
    public int $scriptEnd = -1;
    /** @var list<int> */
    public array $lineStarts = [0];

    public function __construct(public readonly string $path, public readonly string $text)
    {
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            if ($text[$i] === "\n") {
                $this->lineStarts[] = $i + 1;
            }
        }
        $this->parse();
    }

    public function lc(int $pos): array
    {
        $lo = 0;
        $hi = count($this->lineStarts) - 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;
            if ($this->lineStarts[$mid] <= $pos) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return [$lo, $pos - $this->lineStarts[$lo]];
    }

    /** views/ directory and project root of this template */
    public function viewsDir(): string
    {
        for ($d = dirname($this->path); $d !== dirname($d); $d = dirname($d)) {
            if (basename($d) === 'views') {
                return $d;
            }
        }
        return dirname($this->path);
    }

    private function parse(): void
    {
        $t = $this->text;
        if (preg_match('/\{script\}/', $t, $m, PREG_OFFSET_CAPTURE)) {
            $this->scriptStart = $m[0][1] + strlen('{script}');
            $end = strpos($t, '{/script}', $this->scriptStart);
            $this->scriptEnd = $end === false ? strlen($t) : $end;
            $this->script = new Scanner($this->path, str_repeat(' ', 0) . substr($t, $this->scriptStart, $this->scriptEnd - $this->scriptStart), true);
        }
        foreach ($this->tags() as [$name, $args, $pos]) {
            $argPos = $pos + 1 + strlen($name);
            if ($name === 'props') {
                foreach (Project::params($args) as $p) {
                    $at = strpos($t, '$' . $p['name'], $argPos);
                    $this->declare($p['name'], $p['type'] !== '' ? $p['type'] : null, $at === false ? $pos : $at, 'prop', $p['def'] ?? null);
                }
            } elseif ($name === 'state') {
                foreach (Expr::splitTop($args, ',') as $part) {
                    if (preg_match('/^\s*\$(\w+)\s*(?:=\s*(.*))?$/s', $part, $m)) {
                        $at = strpos($t, '$' . $m[1], $argPos);
                        $this->declare($m[1], null, $at === false ? $pos : $at, 'state', isset($m[2]) ? trim($m[2]) : null);
                    }
                }
            } elseif ($name === 'use' && preg_match('/^\s*([\\\\\w]+)\s+as\s+\$(\w+)/', $args, $m)) {
                $at = strpos($t, '$' . $m[2], $argPos);
                $this->declare($m[2], $m[1], $at === false ? $pos : $at, 'store');
            } elseif (in_array($name, ['foreach', 'list'], true) && preg_match('/\bas\s+(?:\$(\w+)\s*=>\s*)?\$(\w+)/', $args, $m)) {
                $at = strpos($t, '$' . $m[2], $argPos);
                preg_match('/^(.*?)\s+as\s+/s', $args, $src);
                $this->declare($m[2], null, $at === false ? $pos : $at, 'loop', null, trim($src[1] ?? ''));
            } elseif ($name === 'await' && preg_match('/\bas\s+\$(\w+)/', $args, $m)) {
                $at = strpos($t, '$' . $m[1], $argPos);
                $this->declare($m[1], null, $at === false ? $pos : $at, 'loop');
            }
        }
        // {$x = ...} assignments
        if (preg_match_all('/\{\$(\w+)\s*=(?!=)\s*([^}]*)\}/', $t, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                if (!isset($this->vars[$m[1][0]])) {
                    $this->declare($m[1][0], null, $m[1][1] - 1, 'local', trim($m[2][0]));
                }
            }
        }
    }

    private function declare(string $name, ?string $type, int $pos, string $kind, ?string $expr = null, ?string $loopOver = null): void
    {
        [$line, $col] = $this->lc($pos);
        $this->vars[$name] ??= ['type' => $type, 'line' => $line, 'col' => $col, 'kind' => $kind, 'expr' => $expr, 'over' => $loopOver];
    }

    /** every `{name args}` tag outside {script}: [name, args, offset of '{'] */
    public function tags(?int $until = null): array
    {
        $out = [];
        $t = $this->text;
        $n = $until ?? strlen($t);
        $i = 0;
        while ($i < $n) {
            $p = strpos($t, '{', $i);
            if ($p === false || $p >= $n) {
                break;
            }
            if ($this->scriptStart >= 0 && $p >= $this->scriptStart && $p < $this->scriptEnd) {
                $i = $this->scriptEnd;
                continue;
            }
            if (substr($t, $p, 2) === '{*') {
                $e = strpos($t, '*}', $p + 2);
                $i = $e === false ? $n : $e + 2;
                continue;
            }
            if (preg_match('/\G\{(\/?)([A-Za-z_]\w*)/', $t, $m, 0, $p)) {
                $end = $this->tagEnd($p);
                $out[] = [$m[1] . $m[2], trim(substr($t, $p + strlen($m[0]), max(0, $end - $p - strlen($m[0])))), $p];
            }
            $i = $p + 1;
        }
        return $out;
    }

    /** offset of the '}' that closes the tag starting at $p (brackets and strings skipped) */
    public function tagEnd(int $p): int
    {
        $t = $this->text;
        $n = strlen($t);
        $d = 0;
        $q = null;
        for ($j = $p; $j < $n; $j++) {
            $c = $t[$j];
            if ($q !== null) {
                if ($c === '\\') {
                    $j++;
                } elseif ($c === $q) {
                    $q = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
            } elseif ($c === '{' || $c === '(' || $c === '[') {
                $d++;
            } elseif ($c === '}' || $c === ')' || $c === ']') {
                if (--$d === 0) {
                    return $j;
                }
            }
        }
        return $n;
    }

    public function inScript(int $pos): bool
    {
        return $this->scriptStart >= 0 && $pos >= $this->scriptStart && $pos <= $this->scriptEnd;
    }

    /**
     * What is being typed at $pos: ['kind' => tag|close|attr|expr|text, 'tag' => name, 'prefix' => partial word, 'start' => offset of
     * the innermost open '{', 'code' => expression text up to the cursor]
     */
    public function context(int $pos): array
    {
        $t = $this->text;
        $stack = [];
        $q = null;
        $start = 0;
        // start scanning at the line of the last top-level tag start to keep this cheap
        for ($j = 0; $j < $pos; $j++) {
            $c = $t[$j];
            if ($q !== null) {
                if ($c === '\\') {
                    $j++;
                } elseif ($c === $q) {
                    $q = null;
                }
                continue;
            }
            if ($stack && ($c === '"' || $c === "'")) {
                $q = $c;
            } elseif ($c === '{') {
                if (substr($t, $j, 2) === '{*') {
                    $e = strpos($t, '*}', $j);
                    if ($e === false || $e >= $pos) {
                        return ['kind' => 'text', 'prefix' => '', 'start' => $j];
                    }
                    $j = $e + 1;
                    continue;
                }
                $stack[] = [$j, '{'];
            } elseif ($c === '(' || $c === '[') {
                if ($stack) {
                    $stack[] = [$j, $c];
                }
            } elseif ($c === '}' || $c === ')' || $c === ']') {
                array_pop($stack);
            }
        }
        preg_match('/[\w]*$/', substr($t, max(0, $pos - 200), min(200, $pos)), $pm);
        $prefix = $pm[0] ?? '';
        // innermost '{'
        $open = null;
        for ($k = count($stack) - 1; $k >= 0; $k--) {
            if ($stack[$k][1] === '{') {
                $open = $stack[$k][0];
                break;
            }
        }
        if ($open === null) {
            return ['kind' => 'text', 'prefix' => $prefix, 'start' => $pos];
        }
        $inner = substr($t, $open + 1, $pos - $open - 1);
        if (preg_match('/^\/(\w*)$/', $inner, $m)) {
            return ['kind' => 'close', 'prefix' => $m[1], 'start' => $open];
        }
        if (preg_match('/^\w*$/', $inner)) {
            return ['kind' => 'tag', 'prefix' => $inner, 'start' => $open];
        }
        $nested = end($stack)[0] !== $open || count(array_filter($stack, fn ($s) => $s[1] === '{')) > 1;
        if (!$nested && preg_match('/^([A-Za-z_]\w*)(\s.*)?$/s', $inner, $m)) {
            $tag = $m[1];
            $rest = $m[2] ?? '';
            $parts = Expr::splitTop($rest, ' ');
            $last = (string)end($parts);
            $endsSpace = $rest !== '' && ctype_space(substr($rest, -1));
            if (!in_array($tag, ['if', 'elseif', 'foreach', 'list', 'await', 'state', 'props', 'use', 'include', 'extends'], true)
                && ($endsSpace || ($last !== '' && preg_match('/^\w+$/', $last)))) {
                return ['kind' => 'attr', 'tag' => $tag, 'prefix' => $endsSpace ? '' : $last, 'start' => $open];
            }
            // attribute value / control tag expression
            $code = $last;
            if (($eq = strpos($last, '=')) !== false && preg_match('/^\w+=/', $last)) {
                $code = substr($last, $eq + 1);
            }
            if (in_array($tag, ['if', 'elseif', 'foreach', 'list', 'await', 'state'], true)) {
                $code = $rest;
            }
            return ['kind' => 'expr', 'tag' => $tag, 'prefix' => $prefix, 'start' => $open, 'code' => $code];
        }
        return ['kind' => 'expr', 'prefix' => $prefix, 'start' => $open, 'code' => $inner];
    }

    /** open tags at $pos, innermost first (for `{/` completion) */
    public function openTags(int $pos): array
    {
        $stack = [];
        $void = ['props', 'state', 'use', 'else', 'elseif', 'foreachelse', 'empty', 'slot', 'include', 'extends', 'csrf'];
        foreach ($this->tags($pos) as [$name]) {
            if ($name[0] === '/') {
                $close = substr($name, 1);
                while ($stack && array_pop($stack) !== $close) {
                }
            } elseif (!in_array($name, $void, true)) {
                $stack[] = $name;
            }
        }
        return array_values(array_unique(array_reverse($stack)));
    }

    // ------------------------------------------------------------------ widgets and components

    /** @return array<string, string> tag -> Phpn\View\Class */
    public static function widgets(): array
    {
        if (self::$widgets === null) {
            try {
                $c = new \ReflectionClassConstant(\Phpn\Dialect\TplCompiler::class, 'WIDGETS');
                $w = $c->getValue();
            } catch (\Throwable) {
                $w = [];
            }
            self::$widgets = array_map(fn ($cls) => 'Phpn\\View\\' . $cls, $w);
        }
        return self::$widgets;
    }

    /** attributes a widget class reads ($this->p['x'], pv('x'), flag('x')), inherited ones included */
    public static function widgetAttrs(Index $index, string $class): array
    {
        if (self::$attrs === null) {
            self::$attrs = [];
            $file = $index->phpnRoot . '/lib/View.php';
            $s = $index->files[$file] ?? null;
            $lines = is_file($file) ? file($file) : [];
            if ($s !== null) {
                foreach ($s->classes as $c) {
                    $body = implode('', array_slice($lines, $c['line'], max(0, ($c['endLine'] ?? $c['line']) - $c['line'] + 1)));
                    preg_match_all('/(?:->p\[\'|\bpv\(\'|\bflag\(\'|\$p\[\')(\w+)\'/', $body, $m);
                    self::$attrs[strtolower($c['name'])] = array_values(array_unique($m[1]));
                }
            }
        }
        $out = [];
        foreach ($index->lineage($class) as $c) {
            $out = array_merge($out, self::$attrs[strtolower($c['name'])] ?? []);
        }
        $out = array_merge($out, ['key', 'grow', 'bind', 'click', 'form', 'name']);
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** components: name => [path, props] from views/**.tpl */
    public static function components(string $views): array
    {
        $out = [];
        foreach (is_dir($views) ? Project::scan($views, 'tpl') : [] as $f) {
            $name = basename($f, '.tpl');
            if (!ctype_upper($name[0] ?? 'a')) {
                continue;
            }
            $src = (string)@file_get_contents($f);
            $props = preg_match('/\{props\s+([^{}]*)\}/s', $src, $m) ? Project::params($m[1]) : [];
            $rel = substr($f, strlen($views) + 1, -4);
            // components/ before pages/ for the same name
            if (!isset($out[$name]) || str_starts_with($rel, 'components/')) {
                $out[$name] = ['path' => $f, 'props' => $props, 'rel' => $rel];
            }
        }
        return $out;
    }

    /** a template referenced by name: 'pages/Home', 'Home', 'web/Login' */
    public static function resolveView(string $views, string $name): ?string
    {
        $name = trim($name, '/');
        foreach (["$name.tpl", "components/$name.tpl", "pages/$name.tpl", "web/$name.tpl"] as $rel) {
            if (is_file("$views/$rel")) {
                return "$views/$rel";
            }
        }
        return null;
    }
}
