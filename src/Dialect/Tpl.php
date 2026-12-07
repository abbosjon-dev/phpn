<?php

declare(strict_types=1);

namespace Phpn\Dialect;

use Phpn\CompileError;

/**
 * .tpl -> PHP. Templates live only in views/; entry files (main.php, server.php) are plain PHP.
 *
 * Template kinds (detected automatically):
 *  - HTML template:  in views/web/ or contains HTML tags — {extends}/{block}/{include}, auto-escaping
 *  - UI component:   everything else (views/pages, views/components) — {props}{state}{use}{script} + widget tree
 */
final class Tpl
{
    /** @var array<string, Project> */
    private static array $projects = [];

    public static function compileFile(string $path, string $root): string
    {
        $root = realpath($root) ?: $root;
        $proj = self::$projects[$root] ??= new Project($root);
        $src = (string)file_get_contents($path);
        return (new TplCompiler($proj, $path, $src))->compile();
    }

    /** clear the cache (for tests and emit-php) */
    public static function reset(): void
    {
        self::$projects = [];
    }
}

/**
 * Project index.
 *  - .tpl files in views/ (components and their props)
 *  - .php classes in app/ (with namespaces): short name -> fully-qualified name, methods and their parameters
 */
final class Project
{
    /** @var array<string, array{class: string, path: string, props: list<array{type: string, name: string, def: ?string}>}> relative path (without extension) -> info */
    public array $tpl = [];
    /** @var array<string, string> short class name -> fully-qualified name (App\Stores\TaskStore) */
    public array $classes = [];
    /** @var array<string, string> fully-qualified class name -> file */
    public array $classFiles = [];
    /** @var array<string, array<string, array{static: bool, public: bool, params: list<array{type: string, name: string, def: ?string}>}>> fully-qualified class -> method -> ... */
    public array $methods = [];
    /** @var array<string, array<string, string>> file -> short name -> fully-qualified name (use imports) */
    public array $imports = [];
    /** @var array<string, string> fully-qualified class -> fully-qualified parent class (extends) */
    public array $parents = [];

    /** $root — the views/ directory, $base — the project root (app/ lives here) */
    public function __construct(public string $root, public string $base = '')
    {
        $this->base = $base !== '' ? $base : dirname($root);
        foreach (self::scan($root, 'tpl') as $f) {
            $rel = substr($f, strlen($root) + 1);
            $key = substr($rel, 0, -4);
            $this->tpl[$key] = [
                'class' => self::className($key),
                'path' => $f,
                'props' => self::propsOf((string)file_get_contents($f)),
            ];
        }
        if (is_dir($this->base . '/app')) {
            foreach (self::scan($this->base . '/app', 'php') as $f) {
                $this->indexPhp((string)file_get_contents($f), $f);
            }
        }
    }

    public static function className(string $rel): string
    {
        return '__tpl_' . preg_replace('/\W/', '_', str_replace('/', '_', $rel));
    }

    /** @return list<string> */
    public static function scan(string $dir, string $ext): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $e) {
            if ($e[0] === '.' || in_array($e, ['build', 'vendor', 'node_modules'], true)) {
                continue;
            }
            $p = "$dir/$e";
            if (is_dir($p)) {
                array_push($out, ...self::scan($p, $ext));
            } elseif (str_ends_with($e, ".$ext")) {
                $out[] = $p;
            }
        }
        sort($out);
        return $out;
    }

    /** {props Task $t, ?callable $on_save = null} */
    private static function propsOf(string $src): array
    {
        if (!preg_match('/\{props\s+(.*?)\}\s*\n/s', $src, $m) && !preg_match('/\{props\s+([^{}]*)\}/s', $src, $m)) {
            return [];
        }
        return self::params($m[1]);
    }

    /** "int $id, string $s = 'x'" -> [[type, name, def]] */
    public static function params(string $list): array
    {
        $out = [];
        foreach (Expr::splitTop($list, ',') as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if (!preg_match('/^(?:(?:public|private|protected|readonly)\s+)*([?\\\\\w|]+\s+)?(&?\.\.\.)?\$(\w+)\s*(?:=\s*(.*))?$/s', $p, $m)) {
                continue;
            }
            $out[] = ['type' => trim($m[1] ?? ''), 'name' => $m[3], 'def' => isset($m[4]) && $m[4] !== '' ? trim($m[4]) : null];
        }
        return $out;
    }

    /** collect classes, methods and use imports (from tokens, without running PHP) */
    public function indexPhp(string $php, string $file): void
    {
        $toks = token_get_all($php);
        $depth = 0;
        $ns = '';
        $class = null;
        $classDepth = 0;
        $n = count($toks);
        $skip = function (int $j) use ($toks, $n): int {
            while ($j < $n && is_array($toks[$j]) && in_array($toks[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
            }
            return $j;
        };
        $this->imports[$file] = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($t === '}') {
                $depth--;
                if ($class !== null && $depth < $classDepth) {
                    $class = null;
                }
            } elseif (is_array($t) && $t[0] === T_NAMESPACE && $depth === 0) {
                $j = $skip($i + 1);
                if (is_array($toks[$j]) && in_array($toks[$j][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                    $ns = $toks[$j][1];
                }
            } elseif (is_array($t) && $t[0] === T_USE && $depth === 0) {
                $j = $skip($i + 1);
                if (is_array($toks[$j]) && in_array($toks[$j][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $full = ltrim($toks[$j][1], '\\');
                    $k = $skip($j + 1);
                    $alias = is_array($toks[$k]) && $toks[$k][0] === T_AS ? $toks[$skip($k + 1)][1] : basename(str_replace('\\', '/', $full));
                    $this->imports[$file][$alias] = $full;
                }
            } elseif (is_array($t) && in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                $prev = $i - 1;
                while ($prev >= 0 && is_array($toks[$prev]) && $toks[$prev][0] === T_WHITESPACE) {
                    $prev--;
                }
                if ($prev >= 0 && is_array($toks[$prev]) && in_array($toks[$prev][0], [T_DOUBLE_COLON, T_NEW], true)) {
                    continue; // X::class, new class
                }
                $j = $skip($i + 1);
                if (is_array($toks[$j]) && $toks[$j][0] === T_STRING) {
                    $class = ($ns !== '' ? "$ns\\" : '') . $toks[$j][1];
                    $classDepth = $depth + 1;
                    $this->methods[$class] ??= [];
                    $this->classes[$toks[$j][1]] ??= $class;
                    $this->classFiles[$class] = $file;
                    $k = $skip($j + 1);
                    if (is_array($toks[$k]) && $toks[$k][0] === T_EXTENDS) {
                        $k = $skip($k + 1);
                        if (is_array($toks[$k]) && in_array($toks[$k][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                            $this->parents[$class] = $this->resolveIn($toks[$k][1], $ns, $this->imports[$file]);
                        }
                    }
                }
            } elseif (is_array($t) && $t[0] === T_FUNCTION && $class !== null && $depth === $classDepth) {
                $j = $skip($i + 1);
                if (!is_array($toks[$j]) || $toks[$j][0] !== T_STRING) {
                    continue;
                }
                $name = $toks[$j][1];
                $static = false;
                $public = true;
                for ($k = $i - 1; $k >= 0 && $k > $i - 10; $k--) {
                    if (!is_array($toks[$k]) || !in_array($toks[$k][0], [T_WHITESPACE, T_STATIC, T_PUBLIC, T_PRIVATE, T_PROTECTED, T_FINAL, T_ABSTRACT], true)) {
                        break;
                    }
                    $static = $static || $toks[$k][0] === T_STATIC;
                    $public = $public && !in_array($toks[$k][0], [T_PRIVATE, T_PROTECTED], true);
                }
                while ($toks[$j] !== '(') {
                    $j++;
                }
                $d = 0;
                $ps = '';
                for ($j++; $j < $n; $j++) {
                    $tt = $toks[$j];
                    if ($tt === '(' || $tt === '[') {
                        $d++;
                    } elseif ($tt === ')' || $tt === ']') {
                        if ($d === 0) {
                            break;
                        }
                        $d--;
                    }
                    $ps .= is_array($tt) ? $tt[1] : $tt;
                }
                $this->methods[$class][$name] = ['static' => $static, 'public' => $public, 'params' => self::params($ps)];
            }
        }
    }

    /** a class name as written in namespace $ns with these use imports -> fully-qualified name */
    private function resolveIn(string $name, string $ns, array $imports): string
    {
        if ($name[0] === '\\') {
            return ltrim($name, '\\');
        }
        $head = explode('\\', $name, 2)[0];
        if (isset($imports[$head])) {
            return $imports[$head] . substr($name, strlen($head));
        }
        return ($ns !== '' ? "$ns\\" : '') . $name;
    }

    /** whether $class is $base or extends it (through the project classes indexed from app/) */
    public function isA(string $class, string $base): bool
    {
        for ($i = 0; $i < 32 && $class !== ''; $i++) {
            if (strcasecmp($class, $base) === 0) {
                return true;
            }
            $class = $this->parents[$class] ?? '';
        }
        return false;
    }

    /** short or fully-qualified name -> fully-qualified name (if not found — unchanged) */
    public function fqcn(string $name, array $imports = []): string
    {
        $name = ltrim($name, '\\');
        if (str_contains($name, '\\')) {
            [$head, $rest] = explode('\\', $name, 2);
            return isset($imports[$head]) ? $imports[$head] . '\\' . $rest : $name;
        }
        return $imports[$name] ?? $this->classes[$name] ?? $name;
    }

    /** resolve a component name: "TaskCard" -> components/TaskCard, "web/Home" -> web/Home */
    public function component(string $name): ?array
    {
        foreach ([$name, "components/$name", "pages/$name", "web/$name"] as $k) {
            if (isset($this->tpl[$k])) {
                return $this->tpl[$k];
            }
        }
        foreach ($this->tpl as $k => $info) {
            if (basename($k) === $name) {
                return $info;
            }
        }
        return null;
    }
}

/** Translate template expressions to PHP: $x.key, $v@index, |modifiers, fields -> $this-> */
final class Expr
{
    /** Smarty modifiers (__tpl_m_<name> in lib/tpl.php) */
    public const MODIFIERS = ['escape', 'upper', 'lower', 'capitalize', 'truncate', 'default', 'date_format', 'ago', 'money',
        'plural', 'nl2br', 'strip_tags', 'replace', 'cat', 'string_format', 'number_format', 'json', 'trim', 'count', 'length',
        'join', 'raw', 'first', 'last', 'round', 'spacify', 'wordwrap', 'indent', 'regex_replace', 'count_words', 'percent', 't', 'date', 'number'];

    /** split a string on a top-level separator (not inside brackets or strings) */
    public static function splitTop(string $s, string $sep): array
    {
        $out = [];
        $cur = '';
        $depth = 0;
        $q = null;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($q !== null) {
                $cur .= $c;
                if ($c === '\\' && $i + 1 < $n) {
                    $cur .= $s[++$i];
                } elseif ($c === $q) {
                    $q = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
            } elseif (strpbrk($c, '([{') !== false) {
                $depth++;
            } elseif (strpbrk($c, ')]}') !== false) {
                $depth--;
            } elseif ($depth === 0 && ($sep === ' ' ? ctype_space($c) : $c === $sep)) {
                $out[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $c;
        }
        $out[] = $cur;
        return $sep === ' ' ? array_values(array_filter($out, fn ($x) => trim($x) !== '')) : $out;
    }

    /** @return list<array{0: int|string, 1: string}> */
    public static function tokens(string $code): array
    {
        $out = [];
        foreach (array_slice(token_get_all('<?php ' . $code), 1) as $t) {
            $out[] = is_array($t) ? [$t[0], $t[1]] : [$t, $t];
        }
        return $out;
    }

    public static function join(array $toks): string
    {
        $s = '';
        foreach ($toks as $t) {
            $s .= $t[1];
        }
        return $s;
    }

    /**
     * Expression (with modifiers). $ctx: fields, fns, locals, loops (variable -> loop id), html.
     */
    public static function php(string $code, array $ctx): string
    {
        $toks = self::tokens(trim($code));
        // top-level |mod:arg:arg
        $segs = [[]];
        $depth = 0;
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if (in_array($t[0], ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif (in_array($t[0], [')', ']', '}'], true)) {
                $depth--;
            }
            // modifier name: identifier or keyword (default, json ...)
            if ($depth === 0 && $t[0] === '|' && isset($toks[$i + 1]) && is_int($toks[$i + 1][0]) && preg_match('/^[a-z_]\w*$/i', $toks[$i + 1][1])) {
                $segs[] = [];
                continue;
            }
            $segs[count($segs) - 1][] = $t;
        }
        $out = self::translate($segs[0], $ctx);
        for ($s = 1; $s < count($segs); $s++) {
            $mt = $segs[$s];
            $name = $mt[0][1];
            $args = [];
            $cur = [];
            $d = 0;
            for ($i = 1; $i < count($mt); $i++) {
                $t = $mt[$i];
                if (in_array($t[0], ['(', '['], true)) {
                    $d++;
                } elseif (in_array($t[0], [')', ']'], true)) {
                    $d--;
                }
                if ($d === 0 && $t[0] === ':' && !(isset($mt[$i + 1]) && $mt[$i + 1][0] === ':')) {
                    if ($cur) {
                        $args[] = self::translate($cur, $ctx);
                    }
                    $cur = [];
                    continue;
                }
                $cur[] = $t;
            }
            if ($cur && trim(self::join($cur)) !== '') {
                $args[] = self::translate($cur, $ctx);
            }
            $fn = in_array($name, self::MODIFIERS, true) ? "__tpl_m_$name" : $name;
            $out = $fn . '(' . implode(', ', array_merge([$out], $args)) . ')';
        }
        return $out;
    }

    private static function isWs(array $t): bool
    {
        return in_array($t[0], [T_WHITESPACE, T_COMMENT], true);
    }

    /** translate a token sequence (without modifiers) */
    public static function translate(array $toks, array $ctx): string
    {
        $fields = $ctx['fields'] ?? [];
        $fns = $ctx['fns'] ?? [];
        $locals = $ctx['locals'] ?? [];
        $loops = $ctx['loops'] ?? [];
        $out = '';
        $n = count($toks);
        $inStr = false;
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if ($t[0] === '"') {
                $inStr = !$inStr;
            }
            $prev = null;
            for ($j = $i - 1; $j >= 0; $j--) {
                if (!self::isWs($toks[$j])) {
                    $prev = $toks[$j];
                    break;
                }
            }
            if ($t[0] === T_VARIABLE) {
                $name = substr($t[1], 1);
                // $v@index
                if (isset($toks[$i + 2]) && $toks[$i + 1][0] === '@' && $toks[$i + 2][0] === T_STRING && isset($loops[$name])) {
                    $id = $loops[$name];
                    $out .= match ($toks[$i + 2][1]) {
                        'index' => "\$__i$id",
                        'iteration' => "(\$__i$id + 1)",
                        'first' => "(\$__i$id === 0)",
                        'last' => "(\$__i$id === \$__n$id - 1)",
                        'total' => "\$__n$id",
                        'key' => "\$__key$id",
                        default => throw new CompileError("unknown loop property: @{$toks[$i + 2][1]}"),
                    };
                    $i += 2;
                    continue;
                }
                $isProp = $prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true);
                if ($isProp || isset($locals[$name]) || $name === 'this') {
                    $base = $t[1];
                } elseif ($name === 'app') {
                    $base = $inStr ? '{$__app}' : '\\app()';
                } elseif (!empty($ctx['html']) && !$isProp) {
                    // HTML template: variables come from the render([...]) array
                    $curly = $prev !== null && $prev[0] === T_CURLY_OPEN;
                    $base = $inStr ? ($curly ? "\$__v['$name']" : "{\$__v['$name']}") : "(\$__v['$name'] ?? null)";
                } elseif (isset($fields[$name])) {
                    $base = '$this->' . $name;
                    // prop-closure call: $on_save($x) -> ($this->on_save)($x)
                    if (isset($toks[$i + 1]) && $toks[$i + 1][0] === '(' && !$inStr) {
                        $base = "($base)";
                    }
                } else {
                    $base = $t[1];
                }
                $out .= $base;
                // $x.key.0 -> $x['key'][0]
                while (!$inStr && isset($toks[$i + 2]) && $toks[$i + 1][0] === '.'
                    && in_array($toks[$i + 2][0], [T_STRING, T_LNUMBER, T_VARIABLE], true)) {
                    $k = $toks[$i + 2];
                    $out .= match ($k[0]) {
                        T_STRING => "['{$k[1]}']",
                        T_LNUMBER => "[{$k[1]}]",
                        default => '[' . self::translate([$k], $ctx) . ']',
                    };
                    $i += 2;
                }
                // $x.0 — the PHP tokenizer turns ".0" into T_DNUMBER
                while (!$inStr && isset($toks[$i + 1]) && $toks[$i + 1][0] === T_DNUMBER && $toks[$i + 1][1][0] === '.'
                    && ctype_digit(substr($toks[$i + 1][1], 1))) {
                    $out .= '[' . substr($toks[$i + 1][1], 1) . ']';
                    $i++;
                }
                continue;
            }
            if ($t[0] === T_STRING && isset($fns[$t[1]]) && isset($toks[$i + 1]) && $toks[$i + 1][0] === '('
                && !($prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true))) {
                $out .= '$this->' . $t[1];
                continue;
            }
            if ($t[0] === T_STRING && isset($fns[$t[1]])
                && !($prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST], true))) {
                $nx = $i + 1;
                while (isset($toks[$nx]) && $toks[$nx][0] === T_WHITESPACE) {
                    $nx++;
                }
                if (!isset($toks[$nx]) || !in_array($toks[$nx][0], ['(', ':', T_DOUBLE_COLON], true)) {
                    // script function as a value: submit(save) -> $this->save(...)
                    $out .= '$this->' . $t[1] . '(...)';
                    continue;
                }
            }
            $out .= $t[1];
        }
        return $out;
    }

    /** variable names in an expression */
    public static function vars(string $code): array
    {
        $out = [];
        foreach (self::tokens($code) as $t) {
            if ($t[0] === T_VARIABLE) {
                $out[substr($t[1], 1)] = true;
            }
        }
        return $out;
    }
}

/** Compile a single .tpl file */
final class TplCompiler
{
    private int $line = 1;
    private int $uid = 0;
    private string $cls;
    private string $rel;
    /** UI component context */
    private array $fields = [];
    private array $fns = [];
    private array $locals = [];
    private array $loops = [];
    private bool $html = false;

    private const WIDGETS = [
        'scaffold' => 'Scaffold', 'appbar' => 'AppBar', 'body' => 'Body', 'row' => 'Row', 'column' => 'Column', 'col' => 'Column',
        'center' => 'Center', 'card' => 'Card', 'scroll' => 'Scroll', 'text' => 'Text', 'title' => 'Title', 'button' => 'Button',
        'icon_button' => 'IconButton', 'fab' => 'Fab', 'input' => 'Input', 'checkbox' => 'Checkbox', 'toggle' => 'Toggle',
        'slider' => 'Slider',
        'segmented' => 'Segmented', 'spacer' => 'Spacer', 'divider' => 'Divider', 'spinner' => 'Spinner',
        'empty_state' => 'EmptyState', 'image' => 'Image', 'progress' => 'Progress', 'icon' => 'Icon',
        'tabs' => 'Tabs', 'tab' => 'Tab', 'bottom_nav' => 'BottomNav', 'nav_item' => 'NavItem', 'dialog' => 'Dialog',
        'sheet' => 'Sheet', 'dropdown' => 'Dropdown', 'date_picker' => 'DatePicker', 'grid' => 'Grid', 'image_card' => 'ImageCard',
        'textarea' => 'TextArea', 'item' => 'MenuItem', 'handle' => 'DragHandle',
        'webview' => 'WebView', 'video' => 'Video', 'map' => 'Map',
    ];
    /** widgets whose text is written inside them: {text}Hello {$name}{/text} */
    private const TEXTUAL = ['text', 'title', 'button', 'item'];
    /** tags that are never closed */
    private const VOID = ['props', 'state', 'use', 'provide', 'route', 'middleware', 'get', 'post', 'put', 'patch', 'delete',
        'ws', 'include', 'extends', 'else', 'elseif', 'foreachelse', 'empty', 'slot', 'every', 'csrf'];

    public function __construct(private Project $proj, private string $path, private string $src)
    {
        $rel = substr($path, strlen($proj->root) + 1);
        $this->rel = substr($rel, 0, -4);
        $this->cls = Project::className($this->rel);
    }

    private function err(string $msg, int $line = 0): CompileError
    {
        return new CompileError("{$this->path}:" . ($line ?: $this->line) . ": $msg");
    }

    // ------------------------------------------------------------------ lexer and tree

    /** @return list<array> nodes: [type=>text|out|tag|assign|close, ...] */
    private function lex(): array
    {
        $s = $this->src;
        $n = strlen($s);
        $out = [];
        $buf = '';
        $line = 1;
        $i = 0;
        while ($i < $n) {
            $c = $s[$i];
            if ($c !== '{' || $i + 1 >= $n || ctype_space($s[$i + 1]) || $s[$i + 1] === '}') {
                $buf .= $c;
                if ($c === "\n") {
                    $line++;
                }
                $i++;
                continue;
            }
            if ($s[$i + 1] === '*') { // {* comment *}
                $end = strpos($s, '*}', $i + 2);
                if ($end === false) {
                    throw $this->err('unclosed comment {* ... *}', $line);
                }
                $line += substr_count($s, "\n", $i, $end - $i);
                $i = $end + 2;
                continue;
            }
            // end of the tag: taking brackets and strings into account
            $depth = 0;
            $q = null;
            $j = $i;
            for (; $j < $n; $j++) {
                $ch = $s[$j];
                if ($q !== null) {
                    if ($ch === '\\') {
                        $j++;
                    } elseif ($ch === $q) {
                        $q = null;
                    }
                    continue;
                }
                if ($ch === '"' || $ch === "'") {
                    $q = $ch;
                } elseif ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
            }
            if ($j >= $n) {
                throw $this->err('unclosed tag: ' . substr($s, $i, 30), $line);
            }
            $inner = substr($s, $i + 1, $j - $i - 1);
            if ($buf !== '') {
                $out[] = ['type' => 'text', 's' => $buf, 'line' => $line];
                $buf = '';
            }
            $tagLine = $line;
            $line += substr_count($inner, "\n");
            $i = $j + 1;
            // {literal}...{/literal} and {script}...{/script} — contents are not parsed
            if (preg_match('/^(literal|script)\b\s*(.*)$/s', $inner, $m)) {
                $close = '{/' . $m[1] . '}';
                $end = strpos($s, $close, $i);
                if ($end === false) {
                    throw $this->err("unclosed {{$m[1]}}", $tagLine);
                }
                $body = substr($s, $i, $end - $i);
                $out[] = ['type' => $m[1], 's' => $body, 'line' => $tagLine];
                $line += substr_count($body, "\n");
                $i = $end + strlen($close);
                continue;
            }
            $out[] = $this->classify($inner, $tagLine);
        }
        if ($buf !== '') {
            $out[] = ['type' => 'text', 's' => $buf, 'line' => $line];
        }
        return $out;
    }

    private function classify(string $inner, int $line): array
    {
        $t = trim($inner);
        if ($t[0] === '/') {
            return ['type' => 'close', 'name' => trim(substr($t, 1)), 'line' => $line];
        }
        if (preg_match('/^\$\w+(?:(?:\.\w+)|(?:->\w+)|(?:\[[^\]]*\]))*\s*(=(?!=)|\+=|-=|\.=|\*=|\+\+|--)/', $t)) {
            return ['type' => 'assign', 'code' => $t, 'line' => $line];
        }
        if (preg_match('/^[A-Za-z_][\w]*(?=\s|$)/', $t, $m) && !preg_match('/^(true|false|null)$/i', $m[0])) {
            return ['type' => 'tag', 'name' => $m[0], 'args' => trim(substr($t, strlen($m[0]))), 'line' => $line, 'kids' => []];
        }
        // expression: {$x|upper}, {count($a)}, {"hello"}, {$x nofilter}
        $raw = false;
        if (preg_match('/\s+nofilter$/', $t)) {
            $raw = true;
            $t = preg_replace('/\s+nofilter$/', '', $t);
        }
        return ['type' => 'out', 'code' => $t, 'raw' => $raw, 'line' => $line];
    }

    /** tree from flat nodes; unclosed tags close themselves (their children move to the parent) */
    private function tree(array $nodes): array
    {
        $root = ['type' => 'tag', 'name' => '#root', 'args' => '', 'kids' => [], 'line' => 1];
        $stack = [$root];
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'close') {
                $found = false;
                for ($k = count($stack) - 1; $k > 0; $k--) {
                    if ($stack[$k]['name'] === $nd['name']) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    throw $this->err("closing a tag that was never opened: {/{$nd['name']}}", $nd['line']);
                }
                while (count($stack) - 1 > $k) {
                    $this->popFlatten($stack);
                }
                $done = array_pop($stack);
                $done['closed'] = true;
                $stack[count($stack) - 1]['kids'][] = $done;
                continue;
            }
            if ($nd['type'] === 'tag' && !in_array($nd['name'], self::VOID, true)) {
                $stack[] = $nd;
                continue;
            }
            $stack[count($stack) - 1]['kids'][] = $nd;
        }
        while (count($stack) > 1) {
            $this->popFlatten($stack);
        }
        return $stack[0]['kids'];
    }

    private function popFlatten(array &$stack): void
    {
        $nd = array_pop($stack);
        if (in_array($nd['name'], ['if', 'foreach', 'list', 'await', 'block', 'loading', 'error'], true)) {
            throw $this->err("{{$nd['name']}} is not closed — {/{$nd['name']}} expected", $nd['line']);
        }
        $kids = $nd['kids'];
        $nd['kids'] = [];
        $nd['closed'] = false;
        $p = count($stack) - 1;
        $stack[$p]['kids'][] = $nd;
        foreach ($kids as $k) {
            $stack[$p]['kids'][] = $k;
        }
    }

    // ------------------------------------------------------------------ attributes

    /**
     * Parse attributes.
     * @return array{0: array<string, array{0: string, 1: string}>, 1: list<string>} [named => [kind, code], positional]
     *   kind: expr | action ({code}) | word (bare word) | flag
     */
    private function attrs(string $args): array
    {
        $named = [];
        $pos = [];
        foreach (Expr::splitTop($args, ' ') as $part) {
            if (preg_match('/^([A-Za-z_][\w\-]*)=(?!=)(.*)$/s', $part, $m)) {
                $v = $m[2];
                $named[str_replace('-', '_', $m[1])] = $this->value($v);
            } else {
                $pos[] = $part;
            }
        }
        return [$named, $pos];
    }

    /** @return array{0: string, 1: string} */
    private function value(string $v): array
    {
        if ($v !== '' && $v[0] === '{' && str_ends_with($v, '}')) {
            return ['action', substr($v, 1, -1)];
        }
        if (preg_match('/^[A-Za-z_][\w\-\/]*$/', $v) && !preg_match('/^(true|false|null)$/i', $v)) {
            return ['word', $v];
        }
        return ['expr', $v];
    }

    private function ctx(): array
    {
        return ['fields' => $this->fields, 'fns' => $this->fns, 'locals' => $this->locals, 'loops' => $this->loops, 'html' => $this->html];
    }

    private function e(string $code): string
    {
        return Expr::php($code, $this->ctx());
    }

    /**
     * Widget attributes that take a function (events). Only here — and in component props typed `callable`/`Closure` —
     * does a bare word that names a {script} function mean that function: `click=save`. Everywhere else a bare word
     * is a string: `icon=search`, `name=title`, even when the script has a function with that name.
     */
    private const EVENTS = ['tap' => 1, 'hold' => 1, 'swipe' => 1, 'refresh' => 1, 'click' => 1, 'change' => 1, 'enter' => 1,
        'blur' => 1, 'close' => 1, 'submit' => 1, 'drop' => 1, 'files' => 1, 'reorder' => 1];
    /** callback attributes whose {action} gets named parameters instead of $value */
    private const ACTION_PARAMS = ['reorder' => ['from', 'to']];

    /** does attribute $k (of a widget, or a component prop of type $type) take a function? */
    private static function isCallbackAttr(string $k, ?string $type = null): bool
    {
        if ($type !== null && $type !== '' && strtolower(ltrim($type, '?')) !== 'mixed') {
            return (bool)preg_match('/\b(callable|Closure)\b/i', $type);
        }
        return isset(self::EVENTS[$k]) || str_starts_with($k, 'on_');
    }

    /**
     * attribute value -> PHP expression.
     * Rules: `$var`, `call()`, `(expr)`, literals and `"strings"` are expressions; `{code}` is an action (closure);
     * a bare word is a string — except in a callback attribute ($callback), where the name of a {script} function
     * is that function.
     */
    private function attrPhp(array $v, bool $callback = false, string $attr = ''): string
    {
        [$kind, $code] = $v;
        if ($kind === 'action' && isset(self::ACTION_PARAMS[$attr])) {
            return $this->action($code, self::ACTION_PARAMS[$attr]);
        }
        if ($kind === 'flag') {
            return 'true';
        }
        if ($kind === 'word') {
            if ($callback && isset($this->fns[$code])) {
                return "\$this->$code(...)";
            }
            return var_export($code, true);
        }
        if ($kind === 'action') {
            return $this->action($code);
        }
        return $this->e($code);
    }

    /** {code} -> closure; $value — the value passed by the widget (input text, checkbox state); $params: other names */
    private function action(string $code, array $params = ['value']): string
    {
        $saved = $this->locals;
        foreach ($params as $pn) {
            $this->locals[$pn] = true;
        }
        $stmts = array_values(array_filter(array_map('trim', Expr::splitTop($code, ';')), fn ($x) => $x !== ''));
        $php = array_map(fn ($s) => $this->e($s), $stmts);
        $this->locals = $saved;
        $sig = implode(', ', array_map(fn ($pn) => "\$$pn = null", $params));
        if (count($php) === 1 && !preg_match('/^(echo|print|if|foreach|for|while|unset|return|global|static)\b/', $stmts[0])) {
            return "fn ($sig) => {$php[0]}";
        }
        $use = $this->uses($code, [], $params);
        return "function ($sig)" . $use . ' { ' . implode('; ', $php) . '; }';
    }

    /** use(...) for the closure — the local variables it uses */
    private function uses(string $code, array $extra = [], array $params = ['value']): string
    {
        $vars = array_keys(array_intersect_key(Expr::vars($code), $this->locals));
        $vars = array_values(array_unique(array_merge($vars, $extra)));
        $vars = array_filter($vars, fn ($v) => !in_array($v, $params, true) && $v !== 'value' && $v !== 'this');
        return $vars ? ' use ($' . implode(', $', $vars) . ')' : '';
    }

    // ------------------------------------------------------------------ compilation

    public function compile(): string
    {
        $nodes = $this->tree($this->lex());
        $first = null;
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'tag') {
                $first = $nd;
                break;
            }
            if ($nd['type'] === 'text' && trim($nd['s']) !== '' || $nd['type'] === 'out') {
                break;
            }
        }
        if (str_starts_with($this->rel, 'web/') || self::hasMarkup($nodes) || $first !== null && $first['name'] === 'extends') {
            return $this->compileHtml($nodes);
        }
        return $this->compileComponent($nodes);
    }

    /** HTML outside the {tags} makes an HTML template (markup inside an attribute, e.g. {webview html="<h1>..."}, does not) */
    private static function hasMarkup(array $nodes): bool
    {
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'text' && preg_match('/<[a-zA-Z!\/]/', $nd['s'])) {
                return true;
            }
            if (!empty($nd['kids']) && self::hasMarkup($nd['kids'])) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ UI component

    private function compileComponent(array $nodes): string
    {
        $props = [];
        $state = [];
        $uses = [];
        $script = '';
        $body = [];
        // pass 1: declarations
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'tag' && $nd['name'] === 'props') {
                $props = Project::params($nd['args']);
            } elseif ($nd['type'] === 'tag' && $nd['name'] === 'state') {
                foreach (Expr::splitTop($nd['args'], ',') as $s) {
                    if (preg_match('/^\s*(?:[?\\\\\w]+\s+)?\$(\w+)\s*(?:=\s*(.*))?$/s', $s, $m)) {
                        $def = trim($m[2] ?? '');
                        $state[$m[1]] = $def !== '' ? $def : 'null'; // `= 0` is a value too
                    }
                }
            } elseif ($nd['type'] === 'tag' && $nd['name'] === 'use') {
                if (!preg_match('/^([\\\\\w]+)(?:\s+as\s+\$(\w+))?$/', trim($nd['args']), $m)) {
                    throw $this->err('{use StoreName as $name}', $nd['line']);
                }
                $uses[$m[2] ?? lcfirst(basename(str_replace('\\', '/', $m[1])))] = $m[1];
            } elseif ($nd['type'] === 'script') {
                $script .= $nd['s'] . "\n";
            } else {
                $body[] = $nd;
            }
        }
        foreach ($props as $p) {
            $this->fields[$p['name']] = true;
        }
        foreach ($state as $k => $_) {
            $this->fields[$k] = true;
        }
        foreach ($uses as $k => $_) {
            $this->fields[$k] = true;
        }
        if (preg_match_all('/\bfunction\s+(\w+)\s*\(/', $script, $mm)) {
            foreach ($mm[1] as $n) {
                $this->fns[$n] = true;
            }
        }

        $c = "<?php\n" . $this->imports() . "final class {$this->cls} extends \\Phpn\\View\\Component\n{\n";
        foreach ($this->fields as $f => $_) {
            $c .= "    public \$$f = null;\n";
        }
        // factory: named arguments are bound at compile time
        $sig = ['string $__k', 'array $__slot'];
        $assign = '';
        foreach ($props as $p) {
            $type = preg_replace('/\??callable/', '', $p['type']);
            $sig[] = trim($type . ' $' . $p['name'] . ($p['def'] !== null ? ' = ' . $p['def'] : ''));
            $assign .= "        \$__c->{$p['name']} = \${$p['name']};\n";
        }
        $c .= '    public static function __c(' . implode(', ', $sig) . "): \\Phpn\\Ui\\Widget\n    {\n"
            . "        \$__c = \\Phpn\\View\\View::inst(self::class, \$__k);\n"
            . "        \$__c->__key = \$__k;\n        \$__c->__slot = \$__slot;\n" . $assign
            . "        return \$__c->__render();\n    }\n\n";
        $c .= "    public function __mount(): void\n    {\n";
        // stores first: a {state} initializer may read one ({state $f = form(...)->fill($store->row($id))})
        foreach ($state ? $uses : [] as $k => $cls) {
            $c .= "        \$this->$k = \\Phpn\\View\\Host::\$cur->store(\\" . $this->proj->fqcn($cls) . "::class);\n";
        }
        foreach ($state as $k => $v) {
            $c .= "        \$this->$k = " . $this->e($v) . ";\n";
        }
        $c .= "    }\n\n    public function __build(): \\Phpn\\Ui\\Widget\n    {\n";
        foreach ($uses as $k => $cls) {
            $c .= "        \$this->$k = \\Phpn\\View\\Host::\$cur->store(\\" . $this->proj->fqcn($cls) . "::class);\n";
        }
        $c .= "        \$__k = \$this->__key;\n        \$__s = '';\n        \$__r = [];\n";
        $this->locals = ['__k' => true, '__s' => true];
        $c .= $this->ui($body, '$__r', '$__s', 2);
        $c .= "        return \\Phpn\\View\\Component::__one(\$__r, \$__k);\n    }\n";
        if (trim($script) !== '') {
            $c .= $this->script($script);
        }
        return $c . "}\n";
    }

    /**
     * {script} — plain PHP: methods (and properties) of the component class.
     * For convenience, props/state/use fields are accessed as $name and other methods as name().
     */
    private function script(string $script): string
    {
        $toks = Expr::tokens($script);
        $out = '';
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            $prev = null;
            for ($j = $i - 1; $j >= 0; $j--) {
                if (!in_array($toks[$j][0], [T_WHITESPACE, T_COMMENT], true)) {
                    $prev = $toks[$j];
                    break;
                }
            }
            $afterArrow = $prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true);
            if ($t[0] === T_VARIABLE && !$afterArrow && isset($this->fields[substr($t[1], 1)])) {
                $out .= '$this->' . substr($t[1], 1);
            } elseif ($t[0] === T_STRING && !$afterArrow && isset($this->fns[$t[1]]) && isset($toks[$i + 1]) && $toks[$i + 1][0] === '('
                && !($prev !== null && in_array($prev[0], [T_FUNCTION, T_NEW], true))) {
                $out .= '$this->' . $t[1];
            } else {
                $out .= $t[1];
            }
        }
        return "\n    // {script}\n" . preg_replace('/^/m', '    ', trim($out, "\n")) . "\n";
    }

    private function key(string $sfx): string
    {
        $id = ++$this->uid;
        return "\$__k . ':$id'" . ($sfx === "''" ? '' : " . $sfx");
    }

    /** UI nodes -> `$arr[] = widget;` lines */
    private function ui(array $nodes, string $arr, string $sfx, int $ind): string
    {
        $pad = str_repeat('    ', $ind);
        $code = '';
        $n = count($nodes);
        for ($i = 0; $i < $n; $i++) {
            $nd = $nodes[$i];
            $this->line = $nd['line'];
            switch ($nd['type']) {
                case 'text':
                    $t = trim(preg_replace('/\s+/', ' ', $nd['s']));
                    if ($t !== '') {
                        $code .= "$pad{$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\Text::class, " . $this->key($sfx) . ', [\'text\' => ' . var_export($t, true) . "]);\n";
                    }
                    break;
                case 'out':
                    $code .= "$pad{$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\Text::class, " . $this->key($sfx) . ", ['text' => (string)(" . $this->e($nd['code']) . ")]);\n";
                    break;
                case 'assign':
                    $code .= $pad . $this->assign($nd['code']) . ";\n";
                    break;
                case 'literal':
                    $code .= "$pad{$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\Text::class, " . $this->key($sfx) . ", ['text' => " . var_export(trim($nd['s']), true) . ", 'wrap' => true]);\n";
                    break;
                case 'script':
                    throw $this->err('{script} is only allowed at the top level of a component');
                case 'tag':
                    $code .= $this->uiTag($nd, $arr, $sfx, $ind);
                    break;
            }
        }
        return $code;
    }

    private function assign(string $code): string
    {
        if (preg_match('/^\$(\w+)\s*=(?!=)/', $code, $m) && !isset($this->fields[$m[1]])) {
            $this->locals[$m[1]] = true;
        }
        return $this->e($code);
    }

    private function uiTag(array $nd, string $arr, string $sfx, int $ind): string
    {
        $pad = str_repeat('    ', $ind);
        $name = $nd['name'];
        switch ($name) {
            case 'if':
                return $this->ifChain($nd, fn ($kids, $ind2) => $this->ui($kids, $arr, $sfx, $ind2), $ind);
            case 'foreach':
                return $this->foreachLoop($nd, $sfx, $ind, fn ($kids, $sfx2, $ind2) => $this->ui($kids, $arr, $sfx2, $ind2));
            case 'list':
                return $this->listTag($nd, $arr, $sfx, $ind);
            case 'await':
                return $this->awaitTag($nd, $arr, $sfx, $ind);
            case 'slot':
                return "{$pad}foreach (\$this->__slot as \$__w) {\n$pad    {$arr}[] = \$__w;\n$pad}\n";
            case 'else':
            case 'elseif':
            case 'foreachelse':
            case 'empty':
            case 'loading':
            case 'error':
                throw $this->err("{{$name}} is not allowed here");
        }
        [$named, $pos] = $this->attrs($nd['args']);
        // component (PascalCase)
        if (ctype_upper($name[0])) {
            $info = $this->proj->component($name) ?? throw $this->err("component not found: $name (components/$name.tpl or pages/$name.tpl)");
            $propNames = array_column($info['props'], 'name');
            $propTypes = array_column($info['props'], 'type', 'name');
            $args = [];
            foreach ($pos as $p) {
                if (preg_match('/^[A-Za-z_]\w*$/', $p) && in_array($p, $propNames, true)) {
                    $named[$p] = ['flag', ''];
                } else {
                    throw $this->err("$name: positional argument '$p' is not understood — write name=value");
                }
            }
            $compClass = null;
            if (isset($named['class']) && !in_array('class', $propNames, true)) {
                // class="..." on a component: the classes go on its root widget
                $this->checkClass($named['class']);
                $compClass = $this->attrPhp(self::classAttr($named['class']));
                unset($named['class']);
            }
            foreach ($named as $k => $v) {
                if (!in_array($k, $propNames, true)) {
                    throw $this->err("$name: unknown prop '$k'" . ($propNames ? ' (available: ' . implode(', ', $propNames) . ')' : ''));
                }
                $args[] = "$k: " . $this->attrPhp($v, self::isCallbackAttr($k, (string)($propTypes[$k] ?? '')));
            }
            $key = $this->key($sfx);
            $code = '';
            $slot = '[]';
            $kids = array_filter($nd['kids'], fn ($k) => !($k['type'] === 'text' && trim($k['s']) === ''));
            if ($kids) {
                $sv = '$__slot' . (++$this->uid);
                $code .= "$pad$sv = [];\n" . $this->ui(array_values($kids), $sv, $sfx, $ind);
                $slot = $sv;
            }
            $call = "\\{$info['class']}::__c($key, $slot" . ($args ? ', ' . implode(', ', $args) : '') . ')';
            if ($compClass !== null) {
                $call = "\\Phpn\\View\\Style::addClass($call, $compClass)";
            }
            return $code . "$pad{$arr}[] = $call;\n";
        }
        $cls = self::WIDGETS[$name] ?? throw $this->err("unknown tag: {{$name}}" . $this->suggest($name));
        $props = [];
        foreach ($pos as $p) {
            if (preg_match('/^[a-z_]\w*$/', $p)) { // a bare lowercase word is always a flag ({text grow}), never a script function
                $props[$p] = 'true';
            } elseif (in_array($name, ['icon', 'icon_button', 'fab'], true)) {
                $props[$name === 'icon' ? 'name' : 'icon'] = $this->e($p);
            } elseif ($name === 'image' || $name === 'video') {
                $props['src'] = $this->e($p);
            } elseif ($name === 'webview') {
                $props['url'] = $this->e($p);
            } elseif (in_array($name, ['image_card', 'dialog', 'sheet'], true)) {
                $props['title'] = $this->e($p);
            } else {
                $props['text'] = $this->e($p);
            }
        }
        foreach ($named as $k => $v) {
            if ($k === 'bind') {
                if ($v[0] !== 'expr') {
                    throw $this->err('bind=$variable expected');
                }
                $target = $this->e($v[1]);
                $props['value'] = $target;
                $props['bind'] = 'function ($value)' . $this->uses($v[1]) . " { $target = \$value; }";
                continue;
            }
            if ($k === 'class') {
                $this->checkClass($v);
                $v = self::classAttr($v);
            }
            $props[$k] = $this->attrPhp($v, self::isCallbackAttr($k), $k);
        }
        $code = '';
        $kidsVar = '[]';
        // {menu}{item ...}{/menu} inside a widget: its context menu (right click / long press), not a child
        $menu = null;
        $rest = [];
        foreach ($nd['kids'] as $kd) {
            if ($kd['type'] === 'tag' && $kd['name'] === 'menu') {
                $menu = array_merge($menu ?? [], $kd['kids']);
            } else {
                $rest[] = $kd;
            }
        }
        if ($menu !== null) {
            $mv = '$__menu' . (++$this->uid);
            $items = array_values(array_filter($menu, fn ($k) => !($k['type'] === 'text' && trim($k['s']) === '')));
            $code .= "$pad$mv = [];\n" . $this->ui($items, $mv, $sfx, $ind);
            $props['menu'] = $mv;
            $nd['kids'] = $rest;
        }
        $kids = array_values(array_filter($nd['kids'], fn ($k) => !($k['type'] === 'text' && trim($k['s']) === '')));
        if (in_array($name, self::TEXTUAL, true) && $kids && !isset($props['text'])) {
            $tv = '$__txt' . (++$this->uid);
            $code .= "$pad$tv = '';\n" . $this->textBuild($nd['kids'], $tv, $ind, $name);
            $props['text'] = "trim(preg_replace('/\\s+/', ' ', $tv))";
        } elseif ($kids) {
            $kidsVar = '$__w' . (++$this->uid);
            $code .= "$pad$kidsVar = [];\n" . $this->ui($kids, $kidsVar, $sfx, $ind);
        }
        $pa = [];
        foreach ($props as $k => $v) {
            $pa[] = var_export($k, true) . " => $v";
        }
        return $code . "$pad{$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\$cls::class, " . $this->key($sfx) . ', [' . implode(', ', $pa) . "], $kidsVar);\n";
    }

    /** class="a b" written out in the template: every class must be in the stylesheet or be a utility class */
    /** class={expr} is a value (the classes), not an action: class={$done ? 'done' : ''}, class={['done' => $done]} */
    private static function classAttr(array $v): array
    {
        return $v[0] === 'action' ? ['expr', $v[1]] : $v;
    }

    private function checkClass(array $v): void
    {
        [$kind, $code] = $v;
        $list = null;
        if ($kind === 'word') {
            $list = $code;
        } elseif ($kind === 'expr' && preg_match('/^(["\'])([\w\s:.\-]*)\1$/', $code, $m)) {
            $list = $m[2];
        }
        if ($list !== null && ($err = Styles::checkClasses($this->proj->base, $list)) !== null) {
            throw $this->err($err);
        }
    }

    /** text inside {text}...{/text}: text, {$expr}, {if}, {foreach} */
    private function textBuild(array $kids, string $var, int $ind, string $tag): string
    {
        $pad = str_repeat('    ', $ind);
        $code = '';
        foreach ($kids as $k) {
            if ($k['type'] === 'text') {
                $code .= "$pad$var .= " . var_export($k['s'], true) . ";\n";
            } elseif ($k['type'] === 'out') {
                $code .= "$pad$var .= (string)(" . $this->e($k['code']) . ");\n";
            } elseif ($k['type'] === 'assign') {
                $code .= $pad . $this->assign($k['code']) . ";\n";
            } elseif ($k['type'] === 'tag' && $k['name'] === 'if') {
                $code .= $this->ifChain($k, fn ($kk, $i2) => $this->textBuild($kk, $var, $i2, $tag), $ind);
            } elseif ($k['type'] === 'tag' && $k['name'] === 'foreach') {
                $code .= $this->foreachLoop($k, "''", $ind, fn ($kk, $s2, $i2) => $this->textBuild($kk, $var, $i2, $tag));
            } else {
                throw $this->err("only text, {\$expr}, {if} and {foreach} are allowed inside {{$tag}}", $k['line']);
            }
        }
        return $code;
    }

    private function suggest(string $name): string
    {
        $best = null;
        $bd = 99;
        foreach (array_keys(self::WIDGETS) as $w) {
            $d = levenshtein($name, $w);
            if ($d < $bd) {
                [$best, $bd] = [$w, $d];
            }
        }
        return $bd <= 2 ? " — did you mean {{$best}}?" : '';
    }

    /** {if}{elseif}{else}{/if}; $gen(kids, ind) */
    private function ifChain(array $nd, \Closure $gen, int $ind): string
    {
        $pad = str_repeat('    ', $ind);
        $branches = [[$nd['args'], []]];
        foreach ($nd['kids'] as $k) {
            if ($k['type'] === 'tag' && $k['name'] === 'elseif') {
                $branches[] = [$k['args'], []];
            } elseif ($k['type'] === 'tag' && $k['name'] === 'else') {
                $branches[] = [null, []];
            } else {
                $branches[count($branches) - 1][1][] = $k;
            }
        }
        $code = '';
        foreach ($branches as $i => [$cond, $kids]) {
            $head = $cond === null ? ' else' : ($i === 0 ? "{$pad}if (" : ' elseif (') . ($cond === null ? '' : $this->e($cond) . ')');
            $code .= $head . " {\n" . $gen($kids, $ind + 1) . "$pad}";
        }
        return $code . "\n";
    }

    /** "EXPR as $k => $v" -> [expr, k, v] */
    private function asClause(string $args, string $tag): array
    {
        $toks = Expr::tokens($args);
        $depth = 0;
        foreach ($toks as $i => $t) {
            if (in_array($t[0], ['(', '['], true)) {
                $depth++;
            } elseif (in_array($t[0], [')', ']'], true)) {
                $depth--;
            } elseif ($depth === 0 && $t[0] === T_AS) {
                $expr = Expr::join(array_slice($toks, 0, $i));
                $rest = trim(Expr::join(array_slice($toks, $i + 1)));
                if (!preg_match('/^\$(\w+)(?:\s*=>\s*\$(\w+))?(.*)$/s', $rest, $m)) {
                    throw $this->err("{{$tag} \$list as \$item}");
                }
                return isset($m[2]) && $m[2] !== '' ? [$expr, $m[1], $m[2], trim($m[3])] : [$expr, null, $m[1], trim($m[3])];
            }
        }
        throw $this->err("{{$tag} \$list as \$item} — 'as' not found");
    }

    /** {foreach}..{foreachelse}..{/foreach}; $gen(kids, sfx, ind) */
    private function foreachLoop(array $nd, string $sfx, int $ind, \Closure $gen): string
    {
        $pad = str_repeat('    ', $ind);
        [$expr, $k, $v, $rest] = $this->asClause($nd['args'], 'foreach');
        $id = ++$this->uid;
        $body = [];
        $else = null;
        foreach ($nd['kids'] as $kd) {
            if ($kd['type'] === 'tag' && $kd['name'] === 'foreachelse') {
                $else = [];
            } elseif ($else !== null) {
                $else[] = $kd;
            } else {
                $body[] = $kd;
            }
        }
        [$named] = $this->attrs($rest);
        $code = "$pad\$__t$id = " . $this->e($expr) . ";\n$pad\$__n$id = count(\$__t$id);\n$pad\$__i$id = 0;\n";
        $kv = $k !== null ? "\$$k => \$$v" : "\$__key$id => \$$v";
        $code .= "{$pad}foreach (\$__t$id as $kv) {\n";
        $savedL = $this->locals;
        $savedLp = $this->loops;
        $this->locals[$v] = true;
        $this->locals["__t$id"] = $this->locals["__n$id"] = $this->locals["__i$id"] = true;
        if ($k !== null) {
            $this->locals[$k] = true;
            $code .= "$pad    \$__key$id = \$$k;\n";
        }
        $this->locals["__key$id"] = true;
        $this->loops[$v] = $id;
        $sfx2 = "\$__s$id";
        $this->locals["__s$id"] = true;
        $keyExpr = isset($named['key']) ? '(string)(' . $this->attrPhp($named['key']) . ')' : ($this->html ? "\$__key$id" : "\\Phpn\\View\\View::keyOf(\$$v, \$__key$id)");
        $code .= "$pad    \$__s$id = " . ($sfx === "''" ? '' : "$sfx . ") . "'@' . $keyExpr;\n";
        $code .= $gen($body, $sfx2, $ind + 1);
        $code .= "$pad    \$__i$id++;\n$pad}\n";
        $this->locals = $savedL;
        $this->loops = $savedLp;
        if ($else !== null) {
            $code .= "{$pad}if (\$__n$id === 0) {\n" . $gen($else, $sfx, $ind + 1) . "$pad}\n";
        }
        return $code;
    }

    /** {list EXPR as $v gap=10}row{empty}empty state{/list} — virtual list */
    private function listTag(array $nd, string $arr, string $sfx, int $ind): string
    {
        $pad = str_repeat('    ', $ind);
        [$expr, $k, $v, $rest] = $this->asClause($nd['args'], 'list');
        $id = ++$this->uid;
        $body = [];
        $empty = null;
        foreach ($nd['kids'] as $kd) {
            if ($kd['type'] === 'tag' && $kd['name'] === 'empty') {
                $empty = [];
            } elseif ($empty !== null) {
                $empty[] = $kd;
            } else {
                $body[] = $kd;
            }
        }
        [$named, $pos] = $this->attrs($rest);
        $props = [];
        foreach ($pos as $p) {
            $props[$p] = 'true';
        }
        foreach ($named as $kk => $vv) {
            if ($kk !== 'key') {
                $props[$kk] = $this->attrPhp($vv, self::isCallbackAttr($kk), $kk);
            }
        }
        $code = "$pad\$__t$id = " . $this->e($expr) . ";\n$pad\$__keys$id = array_keys(\$__t$id);\n$pad\$__t$id = array_values(\$__t$id);\n";
        $code .= "$pad\$__n$id = count(\$__t$id);\n";
        // row builder
        $savedL = $this->locals;
        $savedLp = $this->loops;
        $captured = array_keys($this->locals);
        $captured[] = "__t$id";
        $captured[] = "__keys$id";
        $captured[] = "__n$id";
        $this->locals[$v] = true;
        $this->locals["__i$id"] = $this->locals["__key$id"] = $this->locals["__s$id"] = $this->locals["__row$id"] = true;
        foreach (["__t$id", "__keys$id", "__n$id"] as $x) {
            $this->locals[$x] = true;
        }
        if ($k !== null) {
            $this->locals[$k] = true;
        }
        $this->loops[$v] = $id;
        $keyExpr = isset($named['key']) ? '(string)(' . $this->attrPhp($named['key']) . ')' : "\\Phpn\\View\\View::keyOf(\$$v, \$__key$id)";
        $b = "$pad    \$$v = \$__t{$id}[\$__i$id];\n$pad    \$__key$id = \$__keys{$id}[\$__i$id];\n";
        if ($k !== null) {
            $b .= "$pad    \$$k = \$__key$id;\n";
        }
        $b .= "$pad    \$__s$id = " . ($sfx === "''" ? '' : "$sfx . ") . "'@' . $keyExpr;\n";
        $b .= "$pad    \$__row$id = [];\n" . $this->ui($body, "\$__row$id", "\$__s$id", $ind + 1);
        $b .= "$pad    return \\Phpn\\View\\Component::__one(\$__row$id, \$__k . ':r$id' . \$__s$id);\n";
        $this->locals = $savedL;
        $this->loops = $savedLp;
        $use = array_values(array_unique(array_filter($captured, fn ($x) => $x !== 'this')));
        $props['count'] = "\$__n$id";
        $props['builder'] = "function (int \$__i$id) use (\$" . implode(', $', $use) . ") {\n$b$pad}";
        $kidsVar = '[]';
        if ($empty) {
            $kidsVar = "\$__e$id";
            $code .= "$pad$kidsVar = [];\n" . $this->ui($empty, $kidsVar, $sfx, $ind);
        }
        $pa = [];
        foreach ($props as $kk => $vv) {
            $pa[] = var_export($kk, true) . " => $vv";
        }
        return $code . "$pad{$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\VList::class, " . $this->key($sfx) . ', [' . implode(', ', $pa) . "], $kidsVar);\n";
    }

    /** {await EXPR as $result}{loading}..{/loading}{error as $e}..{/error} result {/await} */
    private function awaitTag(array $nd, string $arr, string $sfx, int $ind): string
    {
        $pad = str_repeat('    ', $ind);
        $args = trim($nd['args']);
        $var = null;
        if (preg_match('/^(.*)\s+as\s+\$(\w+)$/s', $args, $m)) {
            [$args, $var] = [$m[1], $m[2]];
        }
        $id = ++$this->uid;
        $loading = null;
        $error = null;
        $errVar = 'e';
        $body = [];
        foreach ($nd['kids'] as $kd) {
            if ($kd['type'] === 'tag' && $kd['name'] === 'loading') {
                $loading = $kd['kids'];
            } elseif ($kd['type'] === 'tag' && $kd['name'] === 'error') {
                $error = $kd['kids'];
                if (preg_match('/as\s+\$(\w+)/', $kd['args'], $m)) {
                    $errVar = $m[1];
                }
            } else {
                $body[] = $kd;
            }
        }
        $use = $this->uses($args);
        $code = "{$pad}[\$__st$id, \$__v$id, \$__x$id] = \\Phpn\\View\\View::await(\$__k . ':a$id'" . ($sfx === "''" ? '' : " . $sfx")
            . ", function ()$use { return " . $this->e($args) . "; });\n";
        $code .= "{$pad}if (\$__st$id === 'loading') {\n";
        if ($loading !== null) {
            $code .= $this->ui($loading, $arr, $sfx, $ind + 1);
        } else {
            $code .= "$pad    {$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\Center::class, " . $this->key($sfx) . ", ['grow' => true], [\\Phpn\\View\\View::w(\\Phpn\\View\\Spinner::class, " . $this->key($sfx) . ", [])]);\n";
        }
        $code .= "$pad} elseif (\$__st$id === 'error') {\n";
        $saved = $this->locals;
        $this->locals[$errVar] = true;
        $code .= "$pad    \$$errVar = \$__x$id;\n";
        if ($error !== null) {
            $code .= $this->ui($error, $arr, $sfx, $ind + 1);
        } else {
            $code .= "$pad    {$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\EmptyState::class, " . $this->key($sfx) . ", ['icon' => 'info', 'title' => 'Error', 'subtitle' => \$" . $errVar . "->getMessage()]);\n";
        }
        $this->locals = $saved;
        $code .= "$pad} else {\n";
        if ($var !== null) {
            $this->locals[$var] = true;
            $code .= "$pad    \$$var = \$__v$id;\n";
        }
        $code .= $this->ui($body, $arr, $sfx, $ind + 1) . "$pad}\n";
        if ($var !== null) {
            $this->locals = $saved;
        }
        return $code;
    }

    // ------------------------------------------------------------------ HTML templates

    /** `use` statements for app/ classes and phpn classes referenced by short name in the template */
    private function imports(): string
    {
        $known = $this->proj->classes + [
            'FetchError' => 'Phpn\\Net\\FetchError', 'Request' => 'Phpn\\Http\\Request', 'Response' => 'Phpn\\Http\\Response',
            'HttpError' => 'Phpn\\Http\\HttpError',
        ];
        $out = '';
        foreach ($known as $short => $full) {
            if (preg_match('/(?<![\\\\\w$>])' . $short . '\b(?!\s*=)/', $this->src)) {
                $out .= "use $full;\n";
            }
        }
        return $out;
    }

    private function compileHtml(array $nodes): string
    {
        $this->html = true;
        $parent = null;
        $parentPath = null;
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'tag' && $nd['name'] === 'extends') {
                $p = trim($nd['args']);
                $p = preg_replace('/^file=/', '', $p);
                $p = preg_replace('/\.tpl$/', '', trim($p, '"\''));
                $info = $this->proj->component($p) ?? throw $this->err("{extends}: template not found: $p", $nd['line']);
                $parent = $info['class'];
                $parentPath = $info['path'];
            }
        }
        $blocks = [];
        $this->locals = [];
        $c = "<?php\n" . ($parentPath ? 'require_once ' . var_export($parentPath, true) . ";\n" : '') . $this->imports()
            . "class {$this->cls}" . ($parent ? " extends \\$parent" : '') . "\n{\n";
        if ($parent === null) {
            $body = $this->html($nodes, 2, $blocks);
            $c .= "    public function render(array \$__v = []): string\n    {\n        \$__o = '';\n"
                . $body . "        return \$__o;\n    }\n";
        } else {
            // child template: only the {block}s matter
            $this->collectBlocks($nodes, $blocks);
        }
        foreach ($blocks as $name => $m) {
            $c .= $m;
        }
        return $c . "}\n";
    }

    private function collectBlocks(array $nodes, array &$blocks): void
    {
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'tag' && $nd['name'] === 'block') {
                $this->html([$nd], 2, $blocks);
            }
        }
    }

    private function blockMethod(string $name, array $kids, array &$blocks): void
    {
        $saved = $this->locals;
        $this->locals = [];
        $body = $this->html($kids, 2, $blocks);
        $this->locals = $saved;
        $blocks[$name] = "\n    public function block_$name(array \$__v): string\n    {\n        \$__o = '';\n"
            . $body . "        return \$__o;\n    }\n";
    }

    private function html(array $nodes, int $ind, array &$blocks): string
    {
        $pad = str_repeat('    ', $ind);
        $code = '';
        foreach ($nodes as $nd) {
            $this->line = $nd['line'];
            switch ($nd['type']) {
                case 'text':
                case 'literal':
                    $code .= "$pad\$__o .= " . var_export($nd['s'], true) . ";\n";
                    break;
                case 'script':
                    $code .= "$pad\$__o .= " . var_export('<script>' . $nd['s'] . '</script>', true) . ";\n";
                    break;
                case 'out':
                    $e = $this->e($nd['code']);
                    $raw = $nd['raw'] || preg_match('/\|\s*raw\b/', $nd['code']);
                    $code .= "$pad\$__o .= " . ($raw ? "(string)($e)" : "__tpl_e($e)") . ";\n";
                    break;
                case 'assign':
                    $code .= $pad . $this->assign($nd['code']) . ";\n";
                    break;
                case 'tag':
                    $code .= $this->htmlTag($nd, $ind, $blocks);
                    break;
            }
        }
        return $code;
    }

    private function htmlTag(array $nd, int $ind, array &$blocks): string
    {
        $pad = str_repeat('    ', $ind);
        switch ($nd['name']) {
            case 'extends':
                return '';
            case 'block':
                $name = trim($nd['args'], " \"'");
                $name = preg_replace('/\W/', '_', preg_replace('/^name=/', '', $name));
                $this->blockMethod($name, $nd['kids'], $blocks);
                return "$pad\$__o .= \$this->block_$name(\$__v);\n";
            case 'if':
                return $this->ifChain($nd, fn ($kids, $i2) => $this->html($kids, $i2, $blocks), $ind);
            case 'foreach':
                return $this->foreachLoop($nd, "''", $ind, fn ($kids, $s, $i2) => $this->html($kids, $i2, $blocks));
            case 'csrf': // <form method="post">{csrf} ... — the session's CSRF token (lib/Auth.php)
                return "$pad\$__o .= \\csrf_field();\n";
            case 'include':
                [$named, $pos] = $this->attrs($nd['args']);
                $file = $named['file'][1] ?? ($pos[0] ?? throw $this->err('{include "file"}'));
                $file = preg_replace('/\.tpl$/', '', trim($file, '"\''));
                $info = $this->proj->component($file) ?? throw $this->err("{include}: template not found: $file");
                $vars = [];
                foreach ($named as $k => $v) {
                    if ($k !== 'file') {
                        $vars[] = var_export($k, true) . ' => ' . $this->attrPhp($v);
                    }
                }
                return "$pad\$__o .= (new \\{$info['class']}())->render([" . implode(', ', $vars) . "] + \$__v);\n";
            default:
                throw $this->err("unknown tag in HTML template: {{$nd['name']}}");
        }
    }
}
