<?php

declare(strict_types=1);

namespace Phpn\Dialect;

use Phpn\CompileError;

/**
 * .tpl -> PHP. Smarty sintaksisi, Flutter arxitekturasi.
 *
 * Fayl turlari (avtomatik aniqlanadi):
 *  - ilova kirishi:  {app ...}{provide Store}{route "/" page=Bosh}{/app}
 *  - server kirishi: {server port=8080}{get "/api/x" do=Api::x}{/server}
 *  - HTML shablon:   web/ papkasida yoki HTML teglari bor — {extends}/{block}/{include}, avto-escape
 *  - UI komponent:   qolganlari (pages/, components/) — {props}{state}{use}{script} + vidjetlar daraxti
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

    /** test va emit-php uchun keshni tozalash */
    public static function reset(): void
    {
        self::$projects = [];
    }
}

/** Loyiha indeksi: komponentlar (props), .phpn klasslari va metodlari (handler parametrlari uchun) */
final class Project
{
    /** @var array<string, array{class: string, path: string, props: list<array{type: string, name: string, def: ?string}>, entry: bool}> rel yo'l (kengaytmasiz) -> ma'lumot */
    public array $tpl = [];
    /** @var list<string> barcha .phpn fayllar */
    public array $phpn = [];
    /** @var array<string, array<string, array{static: bool, params: list<array{type: string, name: string, def: ?string}>}>> klass -> metod -> ... */
    public array $methods = [];
    /** @var array<string, list<array{type: string, name: string, def: ?string}>> funksiya -> parametrlar */
    public array $functions = [];

    public function __construct(public string $root)
    {
        foreach ($this->scan($root) as $f) {
            $rel = substr($f, strlen($root) + 1);
            if (str_ends_with($f, '.phpn')) {
                $this->phpn[] = $f;
                $this->indexPhp(PhpnSyntax::toPhp((string)file_get_contents($f), $f));
            } else {
                $src = (string)file_get_contents($f);
                $key = substr($rel, 0, -4);
                $this->tpl[$key] = [
                    'class' => self::className($key),
                    'path' => $f,
                    'props' => self::propsOf($src),
                    'entry' => (bool)preg_match('/^\s*(\{\*.*?\*\}\s*)*\{(app|server)\b/s', $src),
                ];
            }
        }
    }

    public static function className(string $rel): string
    {
        return '__tpl_' . preg_replace('/\W/', '_', str_replace('/', '_', $rel));
    }

    /** @return list<string> */
    private function scan(string $dir): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $e) {
            if ($e[0] === '.' || in_array($e, ['build', 'vendor', 'node_modules'], true)) {
                continue;
            }
            $p = "$dir/$e";
            if (is_dir($p)) {
                array_push($out, ...$this->scan($p));
            } elseif (preg_match('/\.(tpl|phpn)$/', $e)) {
                $out[] = $p;
            }
        }
        sort($out);
        return $out;
    }

    /** {props Vazifa $v, ?callable $on_save = null} */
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

    private function indexPhp(string $php): void
    {
        $toks = token_get_all($php);
        $depth = 0;
        $class = null;
        $classDepth = 0;
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($t === '}') {
                $depth--;
                if ($class !== null && $depth < $classDepth) {
                    $class = null;
                }
            } elseif (is_array($t) && $t[0] === T_CLASS) {
                $j = $i + 1;
                while (is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                if (is_array($toks[$j]) && $toks[$j][0] === T_STRING) {
                    $class = $toks[$j][1];
                    $classDepth = $depth + 1;
                    $this->methods[$class] ??= [];
                }
            } elseif (is_array($t) && $t[0] === T_FUNCTION) {
                $j = $i + 1;
                while (is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                if (!is_array($toks[$j]) || $toks[$j][0] !== T_STRING) {
                    continue; // closure
                }
                $name = $toks[$j][1];
                // static?
                $static = false;
                for ($k = $i - 1; $k >= 0 && $k > $i - 8; $k--) {
                    if (is_array($toks[$k]) && $toks[$k][0] === T_STATIC) {
                        $static = true;
                    }
                    if (!is_array($toks[$k]) || !in_array($toks[$k][0], [T_WHITESPACE, T_STATIC, T_PUBLIC, T_PRIVATE, T_PROTECTED, T_FINAL, T_ABSTRACT], true)) {
                        break;
                    }
                }
                // parametrlar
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
                $params = self::params($ps);
                if ($class !== null && $depth === $classDepth) {
                    $this->methods[$class][$name] = ['static' => $static, 'params' => $params];
                } elseif ($class === null) {
                    $this->functions[$name] = $params;
                }
            }
        }
    }

    /** komponent nomini topish: "VazifaKarta" -> components/VazifaKarta, "web/Bosh" -> web/Bosh */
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

    /**
     * Kirish fayli uchun kerakli loyiha fayllari (require_once).
     * Ilova: hammasi, api/ va web/ dan tashqari. Server: api/, models/, web/ va boshqa umumiy fayllar
     * (pages/, components/, stores/ va mavzu fayllari — yo'q: ular UI uchun).
     */
    public function sources(string $except, string $kind = 'app'): array
    {
        $out = [];
        $uiDirs = ['pages', 'components', 'stores'];
        foreach ($this->phpn as $f) {
            $top = $this->topDir($f);
            if ($kind === 'app' ? $top !== 'api' : (!in_array($top, $uiDirs, true) && !preg_match('/\bTheme\s*\(|\bextends\s+Store\b/', (string)file_get_contents($f)))) {
                $out[] = $f;
            }
        }
        foreach ($this->tpl as $info) {
            if ($info['entry'] || $info['path'] === $except) {
                continue;
            }
            $top = $this->topDir($info['path']);
            if ($kind === 'app' ? $top !== 'web' : !in_array($top, $uiDirs, true)) {
                $out[] = $info['path'];
            }
        }
        return $out;
    }

    private function topDir(string $f): string
    {
        $rel = substr($f, strlen($this->root) + 1);
        return str_contains($rel, '/') ? substr($rel, 0, strpos($rel, '/')) : '';
    }
}

/** Shablon ifodalarini PHP'ga o'girish: $x.key, $v@index, |modifikatorlar, maydonlar -> $this-> */
final class Expr
{
    /** Smarty modifikatorlari (lib/tpl.php'da __tpl_m_<nom>) */
    public const MODIFIERS = ['escape', 'upper', 'lower', 'capitalize', 'truncate', 'default', 'date_format', 'ago', 'money',
        'plural', 'nl2br', 'strip_tags', 'replace', 'cat', 'string_format', 'number_format', 'json', 'trim', 'count', 'length',
        'join', 'raw', 'first', 'last', 'round', 'spacify', 'wordwrap', 'indent', 'regex_replace', 'count_words', 'percent', 't', 'date', 'number'];

    /** satrni yuqori darajadagi ajratuvchi bo'yicha bo'lish (qavslar va satrlar ichida emas) */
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
     * Ifoda (modifikatorlar bilan). $ctx: fields, fns, locals, loops (o'zgaruvchi -> loop id), html.
     */
    public static function php(string $code, array $ctx): string
    {
        $toks = self::tokens(trim($code));
        // yuqori darajadagi |mod:arg:arg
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
            if ($depth === 0 && $t[0] === '|' && isset($toks[$i + 1]) && $toks[$i + 1][0] === T_STRING) {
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

    /** tokenlar ketma-ketligini o'girish (modifikatorsiz) */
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
                        default => throw new CompileError("noma'lum sikl xossasi: @{$toks[$i + 2][1]}"),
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
                    // HTML shablon: o'zgaruvchilar render([...]) massividan
                    $curly = $prev !== null && $prev[0] === T_CURLY_OPEN;
                    $base = $inStr ? ($curly ? "\$__v['$name']" : "{\$__v['$name']}") : "(\$__v['$name'] ?? null)";
                } elseif (isset($fields[$name])) {
                    $base = '$this->' . $name;
                    // prop-closure chaqiruvi: $on_save($x) -> ($this->on_save)($x)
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
                // $x.0 — PHP tokenizer ".0" ni T_DNUMBER qiladi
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
                    // skript funksiyasi qiymat sifatida: submit(saqla) -> $this->saqla(...)
                    $out .= '$this->' . $t[1] . '(...)';
                    continue;
                }
            }
            $out .= $t[1];
        }
        return $out;
    }

    /** ifodadagi o'zgaruvchi nomlari */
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

/** Bitta .tpl faylini kompilyatsiya qilish */
final class TplCompiler
{
    private int $line = 1;
    private int $uid = 0;
    private string $cls;
    private string $rel;
    /** UI komponent konteksti */
    private array $fields = [];
    private array $fns = [];
    private array $locals = [];
    private array $loops = [];
    private bool $html = false;

    private const WIDGETS = [
        'scaffold' => 'Scaffold', 'appbar' => 'AppBar', 'body' => 'Body', 'row' => 'Row', 'column' => 'Column', 'col' => 'Column',
        'center' => 'Center', 'card' => 'Card', 'scroll' => 'Scroll', 'text' => 'Text', 'title' => 'Title', 'button' => 'Button',
        'icon_button' => 'IconButton', 'fab' => 'Fab', 'input' => 'Input', 'checkbox' => 'Checkbox', 'toggle' => 'Toggle',
        'segmented' => 'Segmented', 'spacer' => 'Spacer', 'divider' => 'Divider', 'spinner' => 'Spinner',
        'empty_state' => 'EmptyState', 'image' => 'Image', 'progress' => 'Progress', 'icon' => 'Icon',
        'tabs' => 'Tabs', 'tab' => 'Tab', 'bottom_nav' => 'BottomNav', 'nav_item' => 'NavItem', 'dialog' => 'Dialog',
        'sheet' => 'Sheet', 'dropdown' => 'Dropdown', 'date_picker' => 'DatePicker', 'grid' => 'Grid', 'image_card' => 'ImageCard',
    ];
    /** matni ichida yoziladigan vidjetlar: {text}Salom {$ism}{/text} */
    private const TEXTUAL = ['text', 'title', 'button'];
    /** hech qachon yopilmaydigan teglar */
    private const VOID = ['props', 'state', 'use', 'provide', 'route', 'middleware', 'get', 'post', 'put', 'patch', 'delete',
        'ws', 'include', 'extends', 'else', 'elseif', 'foreachelse', 'empty', 'slot', 'every'];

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

    // ------------------------------------------------------------------ lekser va daraxt

    /** @return list<array> tugunlar: [type=>text|out|tag|assign|close, ...] */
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
            if ($s[$i + 1] === '*') { // {* izoh *}
                $end = strpos($s, '*}', $i + 2);
                if ($end === false) {
                    throw $this->err('yopilmagan izoh {* ... *}', $line);
                }
                $line += substr_count($s, "\n", $i, $end - $i);
                $i = $end + 2;
                continue;
            }
            // tegning oxiri: qavslar va satrlarni hisobga olib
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
                throw $this->err('yopilmagan teg: ' . substr($s, $i, 30), $line);
            }
            $inner = substr($s, $i + 1, $j - $i - 1);
            if ($buf !== '') {
                $out[] = ['type' => 'text', 's' => $buf, 'line' => $line];
                $buf = '';
            }
            $tagLine = $line;
            $line += substr_count($inner, "\n");
            $i = $j + 1;
            // {literal}...{/literal} va {script}...{/script} — ichi o'qilmaydi
            if (preg_match('/^(literal|script)\b\s*(.*)$/s', $inner, $m)) {
                $close = '{/' . $m[1] . '}';
                $end = strpos($s, $close, $i);
                if ($end === false) {
                    throw $this->err("yopilmagan {{$m[1]}}", $tagLine);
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
        // ifoda: {$x|upper}, {count($a)}, {"salom"}, {$x nofilter}
        $raw = false;
        if (preg_match('/\s+nofilter$/', $t)) {
            $raw = true;
            $t = preg_replace('/\s+nofilter$/', '', $t);
        }
        return ['type' => 'out', 'code' => $t, 'raw' => $raw, 'line' => $line];
    }

    /** tekis tugunlardan daraxt; yopilmagan teglar o'z-o'zidan yopiladi (bolalari otasiga o'tadi) */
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
                    throw $this->err("ochilmagan tegni yopish: {/{$nd['name']}}", $nd['line']);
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
        if (in_array($nd['name'], ['if', 'foreach', 'list', 'await', 'block', 'app', 'server', 'group', 'loading', 'error'], true)) {
            throw $this->err("{{$nd['name']}} yopilmagan — {/{$nd['name']}} kerak", $nd['line']);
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

    // ------------------------------------------------------------------ atributlar

    /**
     * Atributlarni ajratish.
     * @return array{0: array<string, array{0: string, 1: string}>, 1: list<string>} [nomli => [tur, kod], pozitsion]
     *   tur: expr | action ({kod}) | word (yalang'och so'z) | flag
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

    /** atribut qiymati -> PHP ifoda */
    private function attrPhp(array $v): string
    {
        [$kind, $code] = $v;
        if ($kind === 'flag') {
            return 'true';
        }
        if ($kind === 'word') {
            if (isset($this->fns[$code])) {
                return "\$this->$code(...)";
            }
            return var_export($code, true);
        }
        if ($kind === 'action') {
            return $this->action($code);
        }
        return $this->e($code);
    }

    /** {kod} -> closure; $value — vidjet uzatgan qiymat (input matni, checkbox holati) */
    private function action(string $code): string
    {
        $saved = $this->locals;
        $this->locals['value'] = true;
        $stmts = array_values(array_filter(array_map('trim', Expr::splitTop($code, ';')), fn ($x) => $x !== ''));
        $php = array_map(fn ($s) => $this->e($s), $stmts);
        $this->locals = $saved;
        if (count($php) === 1 && !preg_match('/^(echo|print|if|foreach|for|while|unset|return|global|static)\b/', $stmts[0])) {
            return "fn (\$value = null) => {$php[0]}";
        }
        $use = $this->uses($code);
        return 'function ($value = null)' . $use . ' { ' . implode('; ', $php) . '; }';
    }

    /** closure uchun use(...) — ishlatilgan lokal o'zgaruvchilar */
    private function uses(string $code, array $extra = []): string
    {
        $vars = array_keys(array_intersect_key(Expr::vars($code), $this->locals));
        $vars = array_values(array_unique(array_merge($vars, $extra)));
        $vars = array_filter($vars, fn ($v) => $v !== 'value' && $v !== 'this');
        return $vars ? ' use ($' . implode(', $', $vars) . ')' : '';
    }

    // ------------------------------------------------------------------ kompilyatsiya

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
        if ($first !== null && $first['name'] === 'app') {
            return $this->compileApp($first);
        }
        if ($first !== null && $first['name'] === 'server') {
            return $this->compileServer($first);
        }
        if (str_starts_with($this->rel, 'web/') || preg_match('/<[a-zA-Z!\/]/', $this->src) || $first !== null && $first['name'] === 'extends') {
            return $this->compileHtml($nodes);
        }
        return $this->compileComponent($nodes);
    }

    private function requires(string $kind): string
    {
        $out = '';
        foreach ($this->proj->sources($this->path, $kind) as $f) {
            $out .= 'require_once ' . var_export($f, true) . ";\n";
        }
        return $out;
    }

    // ------------------------------------------------------------------ {app}

    private function compileApp(array $app): string
    {
        [$named] = $this->attrs($app['args']);
        $args = [];
        $after = '';
        $start = "'/'";
        foreach ($named as $k => $v) {
            $php = $this->attrPhp($v);
            match ($k) {
                'title', 'width', 'height', 'theme', 'version', 'locale', 'transition' => $args[] = "$k: $php",
                'dark_theme' => $args[] = "darkTheme: $php",
                'dark' => $after .= "\$__app->dark = (bool)($php);\n",
                'start' => $start = $php,
                default => throw $this->err("{app}: noma'lum atribut '$k' (title, width, height, theme, dark, dark_theme, version, locale, start)", $app['line']),
            };
        }
        $code = "<?php\n" . $this->requires('app') . "\n" . $this->langs() . "\$__app = new \\Phpn\\View\\Host(" . implode(', ', $args) . ");\n" . $after;
        foreach ($app['kids'] as $nd) {
            if ($nd['type'] === 'text' && trim($nd['s']) === '') {
                continue;
            }
            if ($nd['type'] !== 'tag') {
                throw $this->err('{app} ichida faqat {provide} va {route} bo\'ladi', $nd['line']);
            }
            [$na, $pos] = $this->attrs($nd['args']);
            if ($nd['name'] === 'provide') {
                $cls = array_shift($pos) ?? throw $this->err('{provide StoreNomi}', $nd['line']);
                $cargs = array_map(fn ($p) => $this->e($p), $pos);
                foreach ($na as $k => $v) {
                    $cargs[] = "$k: " . $this->attrPhp($v);
                }
                $code .= "\$__app->provide(new $cls(" . implode(', ', $cargs) . "));\n";
            } elseif ($nd['name'] === 'route') {
                $pattern = $pos[0] ?? throw $this->err('{route "/yo\'l" page=Sahifa}', $nd['line']);
                $page = $na['page'][1] ?? throw $this->err('{route}: page= kerak', $nd['line']);
                $info = $this->proj->component($page) ?? throw $this->err("sahifa topilmadi: $page", $nd['line']);
                preg_match_all('/\{(\w+)\}/', trim($pattern, '"\''), $pm);
                $pargs = [];
                foreach ($info['props'] as $p) {
                    if (in_array($p['name'], $pm[1], true)) {
                        $pargs[] = $p['name'] . ': ' . self::cast($p['type'], "\$__p['{$p['name']}']");
                    }
                }
                $code .= "\$__app->route($pattern, fn (array \$__p, string \$__k) => \\{$info['class']}::__c(\$__k, []"
                    . ($pargs ? ', ' . implode(', ', $pargs) : '') . "));\n";
            } else {
                throw $this->err("{app} ichida noma'lum teg: {{$nd['name']}}", $nd['line']);
            }
        }
        return $code . "\$__app->run($start);\n";
    }

    private static function cast(string $type, string $e): string
    {
        return match (ltrim($type, '?')) {
            'int' => "(int)$e",
            'float' => "(float)$e",
            'bool' => "(bool)$e",
            'string' => "(string)$e",
            default => $e,
        };
    }

    // ------------------------------------------------------------------ {server}

    /** lang/<til>.json tarjimalari dasturga joylanadi (ichma-ich kalitlar nuqta bilan: menu.bosh) */
    private function langs(): string
    {
        $files = glob($this->proj->root . '/lang/*.json') ?: [];
        if (!$files) {
            return '';
        }
        $all = [];
        foreach ($files as $f) {
            $j = json_decode((string)file_get_contents($f), true);
            if (!is_array($j)) {
                throw new CompileError("lang: JSON xato — $f: " . json_last_error_msg());
            }
            $flat = [];
            $walk = function (array $a, string $pre) use (&$walk, &$flat) {
                foreach ($a as $k => $v) {
                    is_array($v) ? $walk($v, "$pre$k.") : $flat["$pre$k"] = (string)$v;
                }
            };
            $walk($j, '');
            $all[basename($f, '.json')] = $flat;
        }
        $fb = isset($all['uz']) ? 'uz' : (string)array_key_first($all);
        return '\\Phpn\\I18n::load(' . var_export($all, true) . ', ' . var_export($fb, true) . ");\n";
    }

    private function compileServer(array $srv): string
    {
        [$named] = $this->attrs($srv['args']);
        $host = isset($named['host']) ? $this->attrPhp($named['host']) : "'0.0.0.0'";
        $port = isset($named['port']) ? '(int)(getenv(\'PORT\') ?: ' . $this->attrPhp($named['port']) . ')' : "(int)(getenv('PORT') ?: 8080)";
        $workers = isset($named['workers']) ? $this->attrPhp($named['workers']) : '1';
        $max = isset($named['max']) ? $this->attrPhp($named['max']) : 'null';
        $code = "<?php\n" . $this->requires('server') . "\n" . $this->langs() . "\$__srv = new \\Phpn\\Http\\Server();\n";
        if (isset($named['db'])) {
            $code .= '\\Phpn\\Web\\Db::connect(' . $this->attrPhp($named['db']) . ");\n";
        }
        if (isset($named['log'])) {
            $code .= '$__srv->log = (bool)(' . $this->attrPhp($named['log']) . ");\n";
        }
        $code .= $this->serverBody($srv['kids'], '', []);
        return $code . "\\Phpn\\Web\\Site::\$server = \$__srv;\nif (!\\Phpn\\Web\\Site::\$testing) {\n    \$__srv->listen($host, $port, $max, null, $workers);\n}\n";
    }

    private function middlewareRef(string $name): string
    {
        return isset($this->proj->methods[$name]) ? "\\$name::handle" : (in_array($name, ['Cors', 'Log'], true) ? "\\Phpn\\Web\\$name::handle" : "\\$name::handle");
    }

    /** @param list<string> $mws guruh oraliq qatlamlari */
    private function serverBody(array $kids, string $prefix, array $mws): string
    {
        $code = '';
        foreach ($kids as $nd) {
            if ($nd['type'] === 'text' && trim($nd['s']) === '') {
                continue;
            }
            if ($nd['type'] !== 'tag') {
                throw $this->err('{server} ichida faqat marshrut teglari bo\'ladi', $nd['line']);
            }
            [$na, $pos] = $this->attrs($nd['args']);
            $this->line = $nd['line'];
            switch ($nd['name']) {
                case 'middleware':
                    foreach ($pos as $m) {
                        $code .= "\$__srv->use(fn (\\Phpn\\Http\\Request \$r, callable \$n) => " . $this->middlewareRef($m) . "(\$r, \$n));\n";
                    }
                    break;
                case 'group':
                    $p = trim($pos[0] ?? "''", '"\'');
                    $gm = $mws;
                    if (isset($na['middleware'])) {
                        foreach (preg_split('/[\s,]+/', trim($na['middleware'][1], '"\'')) as $m) {
                            $gm[] = $m;
                        }
                    }
                    $code .= $this->serverBody($nd['kids'], $prefix . $p, $gm);
                    break;
                case 'get':
                case 'post':
                case 'put':
                case 'patch':
                case 'delete':
                    $pattern = $prefix . trim($pos[0] ?? throw $this->err("{{$nd['name']} \"/yo'l\" do=Klass::metod}"), '"\'');
                    preg_match_all('/\{(\w+)\}/', $pattern, $pm);
                    $call = $this->handlerCall($na, $pm[1]);
                    $h = "fn (\\Phpn\\Http\\Request \$r) => \\Phpn\\Web\\respond(\$r, $call)";
                    foreach (array_reverse($mws) as $m) {
                        $h = "fn (\\Phpn\\Http\\Request \$r) => " . $this->middlewareRef($m) . "(\$r, fn (\\Phpn\\Http\\Request \$r) => \\Phpn\\Http\\Server::toResponse(($h)(\$r)))";
                    }
                    $code .= "\$__srv->{$nd['name']}(" . var_export($pattern, true) . ", $h);\n";
                    break;
                case 'ws':
                    $path = $prefix . trim($pos[0] ?? "'/ws'", '"\'');
                    $cb = fn (string $k) => isset($na[$k]) ? $this->callableRef($na[$k]) : 'null';
                    $code .= "\$__srv->ws(" . var_export($path, true) . ', ' . $cb('message') . ', ' . $cb('open') . ', ' . $cb('close') . ");\n";
                    break;
                case 'every':
                    $sec = $this->e($pos[0] ?? '60');
                    $code .= "\$__srv->every($sec, " . $this->callableRef($na['do'] ?? throw $this->err('{every 60 do=...}')) . ");\n";
                    break;
                default:
                    throw $this->err("{server} ichida noma'lum teg: {{$nd['name']}}");
            }
        }
        return $code;
    }

    /** do=Klass::metod | do=funksiya | do={ifoda} -> callable */
    private function callableRef(array $v): string
    {
        [$kind, $code] = $v;
        if ($kind === 'action') {
            return "fn (...\$a) => ($code)";
        }
        $code = trim($code, '"\'');
        if (str_contains($code, '::')) {
            [$c, $m] = explode('::', $code, 2);
            $static = $this->proj->methods[$c][$m]['static'] ?? true;
            return $static ? "\\$c::$m(...)" : "(new \\$c())->$m(...)";
        }
        return "$code(...)";
    }

    /** handler chaqiruvi: parametrlar nomi bo'yicha (int $id, Request $r, array $data) */
    private function handlerCall(array $na, array $pathParams): string
    {
        if (isset($na['page'])) {
            $page = $na['page'][1];
            $info = $this->proj->component($page) ?? throw $this->err("shablon topilmadi: $page");
            $with = isset($na['with']) ? $this->withExpr($na['with']) : '[]';
            return "\\Phpn\\Http\\Response::html((new \\{$info['class']}())->render($with + ['r' => \$r] + \$r->params))";
        }
        $do = $na['do'] ?? throw $this->err('marshrutga do=Klass::metod yoki page=shablon kerak');
        if ($do[0] === 'action') {
            return '(' . $do[1] . ')';
        }
        $ref = trim($do[1], '"\'');
        if (str_contains($ref, '::')) {
            [$c, $m] = explode('::', $ref, 2);
            if (!isset($this->proj->methods[$c][$m])) {
                throw $this->err("handler topilmadi: $ref (api/*.phpn fayllarida $c klassi va $m metodi bormi?)");
            }
            $info = $this->proj->methods[$c][$m];
            $args = $this->inject($info['params'], $pathParams);
            return ($info['static'] ? "\\$c::$m" : "(new \\$c())->$m") . '(' . $args . ')';
        }
        $params = $this->proj->functions[$ref] ?? throw $this->err("handler funksiyasi topilmadi: $ref");
        return "$ref(" . $this->inject($params, $pathParams) . ')';
    }

    private function withExpr(array $v): string
    {
        [$kind, $code] = $v;
        if ($kind !== 'action' && preg_match('/^\\\\?[\\w\\\\]+::\\w+$/', $code)) {
            return $this->handlerCallFor($code);
        }
        return $kind === 'action' ? "($code)" : $code;
    }

    private function handlerCallFor(string $ref): string
    {
        return $this->handlerCall(['do' => ['word', $ref]], []);
    }

    private function inject(array $params, array $pathParams): string
    {
        $args = [];
        foreach ($params as $p) {
            $t = ltrim($p['type'], '?\\');
            $name = $p['name'];
            if (in_array($t, ['Request', 'Phpn\\Http\\Request'], true)) {
                $args[] = '$r';
                continue;
            }
            if ($t === 'array' && !in_array($name, $pathParams, true)) {
                $args[] = '$r->all()';
                continue;
            }
            $src = in_array($name, $pathParams, true)
                ? "\$r->params['$name']"
                : "\$r->input('$name'" . ($p['def'] !== null ? ', ' . $p['def'] : '') . ')';
            $args[] = self::cast($t, $src);
        }
        return implode(', ', $args);
    }

    // ------------------------------------------------------------------ UI komponent

    private function compileComponent(array $nodes): string
    {
        $props = [];
        $state = [];
        $uses = [];
        $script = '';
        $body = [];
        // 1-o'tish: e'lonlar
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'tag' && $nd['name'] === 'props') {
                $props = Project::params($nd['args']);
            } elseif ($nd['type'] === 'tag' && $nd['name'] === 'state') {
                foreach (Expr::splitTop($nd['args'], ',') as $s) {
                    if (preg_match('/^\s*(?:[?\\\\\w]+\s+)?\$(\w+)\s*(?:=\s*(.*))?$/s', $s, $m)) {
                        $state[$m[1]] = trim($m[2] ?? '') ?: 'null';
                    }
                }
            } elseif ($nd['type'] === 'tag' && $nd['name'] === 'use') {
                if (!preg_match('/^([\\\\\w]+)(?:\s+as\s+\$(\w+))?$/', trim($nd['args']), $m)) {
                    throw $this->err('{use StoreNomi as $nom}', $nd['line']);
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
        if (preg_match_all('/\bfn\s+(\w+)\s*\(|\bfunction\s+(\w+)\s*\(/', $script, $mm)) {
            foreach ($mm[1] as $i => $n) {
                $this->fns[$n ?: $mm[2][$i]] = true;
            }
        }

        $c = "<?php\nfinal class {$this->cls} extends \\Phpn\\View\\Component\n{\n";
        foreach ($this->fields as $f => $_) {
            $c .= "    public \$$f = null;\n";
        }
        // fabrika: nomli argumentlar kompilyatsiya vaqtida bog'lanadi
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
        foreach ($state as $k => $v) {
            $c .= "        \$this->$k = " . $this->e($v) . ";\n";
        }
        $c .= "    }\n\n    public function __build(): \\Phpn\\Ui\\Widget\n    {\n";
        foreach ($uses as $k => $cls) {
            $c .= "        \$this->$k = \\Phpn\\View\\Host::\$cur->store('" . ltrim($cls, '\\') . "');\n";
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

    /** {script} — phpn dialektidagi metodlar; maydonlar $nom bilan, boshqa metodlar nom() bilan chaqiriladi */
    private function script(string $script): string
    {
        $php = PhpnSyntax::toPhp("class __S {\n" . $script . "\n}", $this->path);
        $start = strpos($php, '{') + 1;
        $end = strrpos($php, '}');
        $body = substr($php, $start, $end - $start);
        $toks = Expr::tokens($body);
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

    /** UI tugunlari -> $arr[] = vidjet; qatorlari */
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
                    throw $this->err('{script} faqat komponentning yuqori darajasida bo\'ladi');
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
                throw $this->err("{{$name}} bu yerda bo'lishi mumkin emas");
        }
        [$named, $pos] = $this->attrs($nd['args']);
        // komponent (PascalCase)
        if (ctype_upper($name[0])) {
            $info = $this->proj->component($name) ?? throw $this->err("komponent topilmadi: $name (components/$name.tpl yoki pages/$name.tpl)");
            $propNames = array_column($info['props'], 'name');
            $args = [];
            foreach ($pos as $p) {
                if (preg_match('/^[A-Za-z_]\w*$/', $p) && in_array($p, $propNames, true)) {
                    $named[$p] = ['flag', ''];
                } else {
                    throw $this->err("$name: pozitsion argument '$p' tushunarsiz — nom=qiymat yozing");
                }
            }
            foreach ($named as $k => $v) {
                if (!in_array($k, $propNames, true)) {
                    throw $this->err("$name: noma'lum prop '$k'" . ($propNames ? ' (bor: ' . implode(', ', $propNames) . ')' : ''));
                }
                $args[] = "$k: " . $this->attrPhp($v);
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
            return $code . "$pad{$arr}[] = \\{$info['class']}::__c($key, $slot" . ($args ? ', ' . implode(', ', $args) : '') . ");\n";
        }
        $cls = self::WIDGETS[$name] ?? throw $this->err("noma'lum teg: {{$name}}" . $this->suggest($name));
        $props = [];
        foreach ($pos as $p) {
            if (preg_match('/^[a-z_]\w*$/', $p) && !isset($this->fns[$p])) {
                $props[$p] = 'true';
            } elseif (in_array($name, ['icon', 'icon_button', 'fab'], true)) {
                $props[$name === 'icon' ? 'name' : 'icon'] = $this->e($p);
            } elseif ($name === 'image') {
                $props['src'] = $this->e($p);
            } elseif (in_array($name, ['image_card', 'dialog', 'sheet'], true)) {
                $props['title'] = $this->e($p);
            } else {
                $props['text'] = $this->e($p);
            }
        }
        foreach ($named as $k => $v) {
            if ($k === 'bind') {
                if ($v[0] !== 'expr') {
                    throw $this->err('bind=$o\'zgaruvchi kerak');
                }
                $target = $this->e($v[1]);
                $props['value'] = $target;
                $props['bind'] = 'function ($value)' . $this->uses($v[1]) . " { $target = \$value; }";
                continue;
            }
            $props[$k] = $this->attrPhp($v);
        }
        $code = '';
        $kidsVar = '[]';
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

    /** {text}...{/text} ichidagi matn: matn, {$ifoda}, {if}, {foreach} */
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
                throw $this->err("{{$tag}} ichida faqat matn, {\$ifoda}, {if} va {foreach} bo'ladi", $k['line']);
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
        return $bd <= 2 ? " — balki {{$best}}?" : '';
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
                    throw $this->err("{{$tag} \$ro'yxat as \$element}");
                }
                return isset($m[2]) && $m[2] !== '' ? [$expr, $m[1], $m[2], trim($m[3])] : [$expr, null, $m[1], trim($m[3])];
            }
        }
        throw $this->err("{{$tag} \$ro'yxat as \$element} — 'as' topilmadi");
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

    /** {list EXPR as $v gap=10}qator{empty}bo'sh holat{/list} — virtual ro'yxat */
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
                $props[$kk] = $this->attrPhp($vv);
            }
        }
        $code = "$pad\$__t$id = " . $this->e($expr) . ";\n$pad\$__keys$id = array_keys(\$__t$id);\n$pad\$__t$id = array_values(\$__t$id);\n";
        $code .= "$pad\$__n$id = count(\$__t$id);\n";
        // qator quruvchi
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

    /** {await EXPR as $natija}{loading}..{/loading}{error as $e}..{/error} natija {/await} */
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
            $code .= "$pad    {$arr}[] = \\Phpn\\View\\View::w(\\Phpn\\View\\EmptyState::class, " . $this->key($sfx) . ", ['icon' => 'info', 'title' => 'Xato', 'subtitle' => \$" . $errVar . "->getMessage()]);\n";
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

    // ------------------------------------------------------------------ HTML shablonlar

    private function compileHtml(array $nodes): string
    {
        $this->html = true;
        $parent = null;
        foreach ($nodes as $nd) {
            if ($nd['type'] === 'tag' && $nd['name'] === 'extends') {
                $p = trim($nd['args']);
                $p = preg_replace('/^file=/', '', $p);
                $p = preg_replace('/\.tpl$/', '', trim($p, '"\''));
                $info = $this->proj->component($p) ?? throw $this->err("{extends}: shablon topilmadi: $p", $nd['line']);
                $parent = $info['class'];
            }
        }
        $blocks = [];
        $this->locals = [];
        $c = "<?php\nclass {$this->cls}" . ($parent ? " extends \\$parent" : '') . "\n{\n";
        if ($parent === null) {
            $body = $this->html($nodes, 2, $blocks);
            $c .= "    public function render(array \$__v = []): string\n    {\n        \$__o = '';\n"
                . $body . "        return \$__o;\n    }\n";
        } else {
            // voris: faqat {block}lar muhim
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
            case 'include':
                [$named, $pos] = $this->attrs($nd['args']);
                $file = $named['file'][1] ?? ($pos[0] ?? throw $this->err('{include "fayl"}'));
                $file = preg_replace('/\.tpl$/', '', trim($file, '"\''));
                $info = $this->proj->component($file) ?? throw $this->err("{include}: shablon topilmadi: $file");
                $vars = [];
                foreach ($named as $k => $v) {
                    if ($k !== 'file') {
                        $vars[] = var_export($k, true) . ' => ' . $this->attrPhp($v);
                    }
                }
                return "$pad\$__o .= (new \\{$info['class']}())->render([" . implode(', ', $vars) . "] + \$__v);\n";
            default:
                throw $this->err("HTML shablonda noma'lum teg: {{$nd['name']}}");
        }
    }
}
