<?php

declare(strict_types=1);

namespace Phpn\Dialect;

/**
 * phpn dialekti (.phpn) -> oddiy PHP. Token darajasida ishlaydi va qator raqamlarini saqlaydi
 * (xato xabarlari asl faylga to'g'ri ishora qiladi).
 *
 *  - `<?php` shart emas
 *  - nuqta-vergul ixtiyoriy: qator oxirida ifoda tugasa `;` qo'yiladi
 *  - nomli funksiya/metod: `fn nom(...) { ... }` va `fn nom(...) => ifoda`
 *  - qisqa konstruktor: `class Nuqta(public float $x, public float $y) [extends ...]`
 *  - klassda `state array $x = []` -> `public array $x = []` (Store'larda kuzatiladigan holat)
 *  - fayl darajasida `state $x = 0` — barcha funksiya va closure'larda umumiy o'zgaruvchi
 */
final class PhpnSyntax
{
    /** @var list<array{0: int|string, 1: string, 2: int}> */
    private array $t = [];
    /** bu tokendan keyin ';' qo'yilmaydi (o'zimiz yopganmiz) */
    private array $noSemi = [];
    /** tanasiz qisqa konstruktorli klass sarlavhasining oxirgi tokeni */
    private array $classEnd = [];
    private int $n = 0;

    public static function toPhp(string $src, string $file = ''): string
    {
        return (new self())->convert($src, $file);
    }

    public function convert(string $src, string $file): string
    {
        $hadTag = (bool)preg_match('/^\s*<\?php/', $src);
        $code = $hadTag ? $src : '<?php ' . $src;
        $raw = token_get_all($code);
        $this->t = [];
        $line = 1;
        foreach ($raw as $tok) {
            if (is_array($tok)) {
                $this->t[] = [$tok[0], $tok[1], $tok[2]];
                $line = $tok[2] + substr_count($tok[1], "\n");
            } else {
                $this->t[] = [$tok, $tok, $line];
            }
        }
        $this->n = count($this->t);
        $this->namedFunctions();
        $this->primaryConstructors();
        $states = $this->stateDecls($file);
        $this->semicolons();
        $out = '';
        foreach ($this->t as $tok) {
            $out .= $tok[1];
        }
        if ($states !== '') {
            // birinchi qatorga (qator raqamlari siljimasin)
            $out = preg_replace('/^<\?php\s?/', '<?php ' . $states . ' ', $out, 1);
        }
        return $out;
    }

    // ---------------------------------------------------------------- yordamchilar

    private static function isWs(array $tok): bool
    {
        return $tok[0] === T_WHITESPACE || $tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT;
    }

    private function next(int $i): int
    {
        for ($j = $i + 1; $j < $this->n; $j++) {
            if (!self::isWs($this->t[$j])) {
                return $j;
            }
        }
        return $this->n;
    }

    private function prev(int $i): int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if (!self::isWs($this->t[$j])) {
                return $j;
            }
        }
        return -1;
    }

    private function is(int $i, int|string ...$kinds): bool
    {
        return $i >= 0 && $i < $this->n && in_array($this->t[$i][0], $kinds, true);
    }

    /** ochuvchi qavsga mos yopuvchi indeks */
    private function match(int $i): int
    {
        $depth = 0;
        for ($j = $i; $j < $this->n; $j++) {
            $k = $this->t[$j][0];
            if ($k === '(' || $k === '[' || $k === '{' || $k === T_CURLY_OPEN || $k === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($k === ')' || $k === ']' || $k === '}') {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            }
        }
        return $this->n - 1;
    }

    private function set(int $i, string $text): void
    {
        $this->t[$i][1] = $text;
    }

    /** qatorlar sonini saqlab tokenlarni "o'chirish" */
    private function blank(int $from, int $to): string
    {
        $text = '';
        for ($j = $from; $j <= $to; $j++) {
            $text .= $this->t[$j][1];
            $this->t[$j][1] = str_repeat("\n", substr_count($this->t[$j][1], "\n"));
        }
        return $text;
    }

    // ---------------------------------------------------------------- fn nom(...)

    private function namedFunctions(): void
    {
        for ($i = 0; $i < $this->n; $i++) {
            if ($this->t[$i][0] !== T_FN) {
                continue;
            }
            $j = $this->next($i);
            if ($this->is($j, '&')) {
                $j = $this->next($j);
            }
            if (!$this->is($j, T_STRING) && !$this->isKeywordName($j)) {
                continue; // anonim arrow fn — PHP'dagidek
            }
            $this->set($i, 'function');
            $open = $this->next($j);
            if (!$this->is($open, '(')) {
                continue;
            }
            $close = $this->match($open);
            // qaytish turi: `: int`, `: ?Foo` ...
            $k = $this->next($close);
            if ($this->is($k, ':')) {
                $k = $this->next($k);
                while ($k < $this->n && !$this->is($k, '{', T_DOUBLE_ARROW, ';')) {
                    $k = $this->next($k);
                }
            }
            if ($this->is($k, T_DOUBLE_ARROW)) {
                $this->set($k, '{ return');
                $end = $this->exprEnd($this->next($k));
                $this->t[$end][1] .= '; }';
                $this->noSemi[$end] = true;
            }
        }
    }

    /** `fn list()` kabi kalit so'z nomli metodlar */
    private function isKeywordName(int $j): bool
    {
        if ($j >= $this->n || !is_int($this->t[$j][0])) {
            return false;
        }
        $nx = $this->next($j);
        return $this->is($nx, '(') && preg_match('/^[a-zA-Z_]\w*$/', $this->t[$j][1]) === 1;
    }

    /** ifodaning oxirgi tokeni (`;`, yangi qator yoki yopuvchi qavsgacha) */
    private function exprEnd(int $i): int
    {
        $last = $i;
        for ($j = $i; $j < $this->n; $j++) {
            $k = $this->t[$j][0];
            if ($k === ';') {
                return $this->prev($j);
            }
            if ($k === ')' || $k === ']' || $k === '}') {
                return $last; // tashqi blok yopildi
            }
            if ($k === '(' || $k === '[' || $k === '{' || $k === T_CURLY_OPEN || $k === T_DOLLAR_OPEN_CURLY_BRACES) {
                $j = $this->match($j);
                $last = $j;
                continue;
            }
            if (self::isWs($this->t[$j])) {
                $nx = $this->next($j);
                if (str_contains($this->t[$j][1], "\n") && ($this->canEnd($last) || $this->is($last, '}')) && !$this->continues($nx)) {
                    return $last;
                }
                continue;
            }
            $last = $j;
        }
        return $last;
    }

    // ---------------------------------------------------------------- class Nom(...)

    private function primaryConstructors(): void
    {
        for ($i = 0; $i < $this->n; $i++) {
            if (!$this->is($i, T_CLASS)) {
                continue;
            }
            $p = $this->prev($i);
            if ($this->is($p, T_NEW, T_DOUBLE_COLON)) {
                continue;
            }
            $name = $this->next($i);
            $open = $this->next($name);
            if (!$this->is($name, T_STRING) || !$this->is($open, '(')) {
                continue;
            }
            $close = $this->match($open);
            $params = $this->blank($open, $close);
            $params = trim(preg_replace('/\s+/', ' ', $params));
            $ctor = "public function __construct$params {}";
            // klass tanasi bormi?
            $k = $this->next($close);
            while ($k < $this->n && $this->is($k, T_EXTENDS, T_IMPLEMENTS, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, ',')) {
                $k = $this->next($k);
            }
            if ($this->is($k, '{')) {
                $this->t[$k][1] .= ' ' . $ctor;
            } else {
                $end = $this->prev($k);
                $this->t[$end][1] .= ' { ' . $ctor . ' }';
                $this->classEnd[$end] = true;
                $this->noSemi[$end] = true;
            }
        }
    }

    // ---------------------------------------------------------------- state

    private function stateDecls(string $file): string
    {
        $classDepth = [];   // klass tanalari chuqurligi
        $depth = 0;
        $globals = [];
        $cls = '__phpn_state_' . substr(md5($file ?: uniqid()), 0, 8);
        for ($i = 0; $i < $this->n; $i++) {
            $k = $this->t[$i][0];
            if ($k === '{' || $k === T_CURLY_OPEN || $k === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                continue;
            }
            if ($k === '}') {
                if ($classDepth && end($classDepth) === $depth) {
                    array_pop($classDepth);
                }
                $depth--;
                continue;
            }
            if ($this->is($i, T_CLASS, T_TRAIT, T_ENUM) && !$this->is($this->prev($i), T_DOUBLE_COLON)) {
                // keyingi '{' klass tanasi
                $j = $i;
                while ($j < $this->n && $this->t[$j][0] !== '{') {
                    $j++;
                }
                $classDepth[] = $depth + 1;
                continue;
            }
            if ($k !== T_STRING || $this->t[$i][1] !== 'state') {
                continue;
            }
            $nx = $this->next($i);
            $inClass = $classDepth && end($classDepth) === $depth;
            if ($inClass) {
                if ($this->is($nx, T_VARIABLE, T_STRING, T_ARRAY, '?', T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC)) {
                    $this->set($i, 'public');
                }
                continue;
            }
            if ($depth === 0 && $this->is($nx, T_VARIABLE)) {
                $name = substr($this->t[$nx][1], 1);
                $globals[$name] = true;
                $this->set($i, '');
                // `$x = v` -> `\Cls::$x = v`; `$x` (qiymatsiz) -> `\Cls::$x = null`
                $after = $this->next($nx);
                if (!$this->is($after, '=')) {
                    $this->t[$nx][1] .= ' = null';
                }
            }
        }
        if (!$globals) {
            return '';
        }
        // fayldagi barcha shu nomli o'zgaruvchilar -> statik xossa (funksiya va closure'larda ham bitta qiymat)
        $inStr = false;
        for ($i = 0; $i < $this->n; $i++) {
            $k = $this->t[$i][0];
            if ($k === '"' || $k === T_START_HEREDOC || $k === T_END_HEREDOC) {
                $inStr = $k === '"' ? !$inStr : $k === T_START_HEREDOC;
                continue;
            }
            if ($k !== T_VARIABLE || !isset($globals[substr($this->t[$i][1], 1)])) {
                continue;
            }
            if ($this->is($this->prev($i), T_DOUBLE_COLON, T_GLOBAL, T_STATIC)) {
                continue;
            }
            if ($inStr) {
                // "... $x ..." yoki "{$x[..]}" -> " . \Cls::$x . "
                $p = $i - 1;
                if ($p >= 0 && $this->t[$p][0] === T_CURLY_OPEN) {
                    $close = $this->match($p);
                    $this->set($p, '" . ');
                    $this->set($close, ' . "');
                } else {
                    $this->t[$i][1] = '" . \\' . $cls . '::' . $this->t[$i][1] . ' . "';
                    continue;
                }
            }
            $this->t[$i][1] = '\\' . $cls . '::' . $this->t[$i][1];
        }
        $props = implode(' ', array_map(fn ($n) => "public static \$$n = null;", array_keys($globals)));
        return "final class $cls { $props }";
    }

    // ---------------------------------------------------------------- nuqta-vergul

    /** shu token bilan ifoda tugashi mumkinmi */
    private function canEnd(int $i): bool
    {
        if ($i < 0) {
            return false;
        }
        $k = $this->t[$i][0];
        if (in_array($k, [T_VARIABLE, T_STRING, T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING, T_NAME_QUALIFIED,
            T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_INC, T_DEC, T_RETURN, T_BREAK, T_CONTINUE, T_END_HEREDOC,
            T_STATIC, T_ARRAY, T_LINE, T_FILE, T_DIR, T_CLASS_C, T_FUNC_C, T_METHOD_C, T_NS_C, ')', ']', '"', '`'], true)) {
            return true;
        }
        if ($k === '}') {
            return $this->braceKind[$i] ?? false;
        }
        // `->list` kabi kalit so'z xossa nomlari
        return is_int($k) && $this->is($this->prev($i), T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON);
    }

    /** keyingi qator davom ettiradigan token bilan boshlanadimi */
    private function continues(int $j): bool
    {
        if ($j >= $this->n) {
            return false;
        }
        $k = $this->t[$j][0];
        return in_array($k, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, '.', '?', ':', T_BOOLEAN_AND, T_BOOLEAN_OR,
            T_LOGICAL_AND, T_LOGICAL_OR, T_COALESCE, '+', '-', '*', '/', '%', '=', T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL,
            T_IS_NOT_IDENTICAL, '<', '>', T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_INSTANCEOF, T_DOUBLE_ARROW, '|', '^',
            T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_CONCAT_EQUAL, T_PLUS_EQUAL,
            T_MINUS_EQUAL, T_COALESCE_EQUAL, T_SPACESHIP, ',', ')', ']', '{', T_AS], true);
    }

    /** @var array<int, bool> '}' indeksi => ifoda qavsi (match, closure, anonim klass)mi */
    private array $braceKind = [];

    private function semicolons(): void
    {
        // qavslar steki: '(' / '[' / 'b' (blok) / 'e' (ifoda bloki: match, closure) / 'm' (match tanasi) / 's' (satr ichida)
        $stack = [];
        $headerParen = [];     // '(' indeksi => if/while/fn parametrlari kabi sarlavha
        $sigPending = false;   // funksiya sarlavhasi: ')' dan '{' gacha (qaytish turi)
        $classHeader = false;
        $insert = [];          // indeks => ';' shu tokendan keyin
        $lastSig = -1;
        for ($i = 0; $i < $this->n; $i++) {
            $tok = $this->t[$i];
            $k = $tok[0];
            if (self::isWs($tok)) {
                if (!str_contains($tok[1], "\n") && !($k === T_COMMENT && str_ends_with($tok[1], "\n"))) {
                    continue;
                }
                $top = $stack ? end($stack)[0] : 'b';
                if (($top === 'b' || $top === 'e') && !$sigPending && !$classHeader && $lastSig >= 0) {
                    $nx = $this->next($i);
                    if ($this->canEnd($lastSig) && !$this->continues($nx) && !$this->closesHeader($lastSig, $headerParen) && !$this->is($lastSig, ';')) {
                        $insert[$lastSig] = true;
                        $lastSig = -1;
                    }
                }
                continue;
            }
            if ($k === T_INLINE_HTML || $k === T_OPEN_TAG) {
                continue;
            }
            if ($k === T_CLASS || $k === T_INTERFACE || $k === T_TRAIT || $k === T_ENUM) {
                if (!$this->is($this->prev($i), T_DOUBLE_COLON, T_NEW) && !($k === T_ENUM && !$this->is($this->next($i), T_STRING))) {
                    $classHeader = true;
                }
            }
            if ($k === '(') {
                $p = $this->prev($i);
                $stack[] = ['(', $i];
                if ($this->is($p, T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_CATCH, T_DECLARE, T_FUNCTION, T_FN, T_USE, T_MATCH)) {
                    $headerParen[$i] = $this->t[$p][0];
                } elseif ($p >= 0 && is_int($this->t[$p][0]) && $this->is($this->prev($p), T_FUNCTION, T_FN, '&')
                    && preg_match('/^\w+$/', $this->t[$p][1])) {
                    $headerParen[$i] = 'fnname'; // nomli funksiya/metod parametrlari
                }
            } elseif ($k === '[') {
                $stack[] = ['[', $i];
            } elseif ($k === T_CURLY_OPEN || $k === T_DOLLAR_OPEN_CURLY_BRACES) {
                $stack[] = ['s', $i];
            } elseif ($k === '{') {
                $kind = 'b';
                $p = $this->prev($i);
                if ($this->is($p, ')')) {
                    $open = $this->openerOf($p);
                    $hk = $headerParen[$open] ?? null;
                    if ($hk === T_MATCH) {
                        $kind = 'm';
                    } elseif ($hk === T_FUNCTION || $hk === T_USE) {
                        // anonim funksiya tanasi (nomli funksiyaniki — oddiy blok)
                        $kind = $this->isClosureParen($open) ? 'e' : 'b';
                    }
                } elseif ($sigPending && $this->isClosureSig($i)) {
                    $kind = 'e';
                } elseif ($classHeader && $this->is($this->prev($this->classKeyword($i)), T_NEW)) {
                    $kind = 'e';
                }
                $sigPending = false;
                $classHeader = false;
                $stack[] = [$kind, $i];
            } elseif ($k === ')' || $k === ']' || $k === '}') {
                $top = array_pop($stack);
                if ($k === '}') {
                    $this->braceKind[$i] = $top !== null && ($top[0] === 'e' || $top[0] === 'm');
                }
                if ($k === ')' && $top !== null && isset($headerParen[$top[1]]) && in_array($headerParen[$top[1]], [T_FUNCTION, T_FN, 'fnname'], true)) {
                    $sigPending = true;
                }
            } elseif ($k === T_DOUBLE_ARROW || $k === ';') {
                $sigPending = false;
            }
            $lastSig = $i;
            if (isset($this->classEnd[$i])) {
                $classHeader = false;
            }
            // satr ichidagi tokenlar (")" bilan yopiladigan qismlar emas)
            if ($k === '"' || $k === T_START_HEREDOC) {
                $end = $this->stringEnd($i);
                $lastSig = $end;
                $i = $end;
            }
        }
        if ($lastSig >= 0 && $this->canEnd($lastSig) && !$this->is($lastSig, ';')) {
            $insert[$lastSig] = true;
        }
        foreach ($this->noSemi as $i => $_) {
            unset($insert[$i]);
        }
        foreach (array_keys($insert) as $i) {
            $this->t[$i][1] .= ';';
        }
    }

    private function stringEnd(int $i): int
    {
        $closer = $this->t[$i][0] === '"' ? '"' : T_END_HEREDOC;
        for ($j = $i + 1; $j < $this->n; $j++) {
            if ($this->t[$j][0] === $closer) {
                return $j;
            }
        }
        return $this->n - 1;
    }

    private function openerOf(int $close): int
    {
        $depth = 0;
        for ($j = $close; $j >= 0; $j--) {
            $k = $this->t[$j][0];
            if ($k === ')') {
                $depth++;
            } elseif ($k === '(') {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            }
        }
        return 0;
    }

    /** `function (...)` yoki `function (...) use (...)` — anonimmi */
    private function isClosureParen(int $open): bool
    {
        $p = $this->prev($open);
        if ($this->is($p, T_USE)) {
            $p = $this->prev($this->openerOf($this->prev($p)));
        }
        if ($this->is($p, '&')) {
            $p = $this->prev($p);
        }
        return $this->is($p, T_FUNCTION, T_FN);
    }

    /** `function () : int {` — qaytish turidan keyingi '{' anonim funksiyanikimi */
    private function isClosureSig(int $brace): bool
    {
        for ($j = $brace - 1; $j >= 0; $j--) {
            if ($this->t[$j][0] === ')') {
                $open = $this->openerOf($j);
                $p = $this->prev($open);
                if ($this->is($p, T_USE)) {
                    $open = $this->openerOf($this->prev($p));
                }
                return $this->isClosureParen($open);
            }
            if (in_array($this->t[$j][0], [';', '{', '}'], true)) {
                return false;
            }
        }
        return false;
    }

    private function classKeyword(int $brace): int
    {
        for ($j = $brace - 1; $j >= 0; $j--) {
            if ($this->is($j, T_CLASS)) {
                return $j;
            }
        }
        return 0;
    }

    /** `)` if/while/fn sarlavhasini yopadimi (keyingi qatordagi tana uchun ';' qo'yilmaydi) */
    private function closesHeader(int $i, array $headerParen): bool
    {
        if (!$this->is($i, ')')) {
            return $this->is($i, T_ELSE) || $this->is($i, T_DO);
        }
        $open = $this->openerOf($i);
        $hk = $headerParen[$open] ?? null;
        if ($hk === T_WHILE && $this->is($this->prev($this->prev($open)), '}')) {
            return false; // do { } while (...) — bu oxiri
        }
        return $hk !== null && $hk !== T_MATCH;
    }
}
