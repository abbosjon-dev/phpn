<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/**
 * An expression as PHP source, the way PHP prints it back (zend_ast_export()): the message of a failed assert()
 * ("assert($a > 0)"). Operators get PHP's spacing and only the parentheses their priorities need.
 */
final class AstExport
{
    /** binary operator => [text, priority, left priority, right priority] (Zend/zend_ast.c) */
    private const BINARY = [
        '+' => [' + ', 200, 200, 201], '-' => [' - ', 200, 200, 201], '*' => [' * ', 210, 210, 211],
        '/' => [' / ', 210, 210, 211], '%' => [' % ', 210, 210, 211], '<<' => [' << ', 190, 190, 191],
        '>>' => [' >> ', 190, 190, 191], '.' => [' . ', 185, 185, 186], '|' => [' | ', 140, 140, 141],
        '&' => [' & ', 160, 160, 161], '^' => [' ^ ', 150, 150, 151], '===' => [' === ', 170, 171, 171],
        '!==' => [' !== ', 170, 171, 171], '==' => [' == ', 170, 171, 171], '!=' => [' != ', 170, 171, 171],
        '<>' => [' != ', 170, 171, 171], '<' => [' < ', 180, 181, 181], '<=' => [' <= ', 180, 181, 181],
        '>' => [' > ', 180, 181, 181], '>=' => [' >= ', 180, 181, 181], '<=>' => [' <=> ', 180, 181, 181],
        '**' => [' ** ', 250, 251, 250], 'xor' => [' xor ', 40, 40, 41], '&&' => [' && ', 130, 130, 131],
        'and' => [' && ', 130, 130, 131], '||' => [' || ', 120, 120, 121], 'or' => [' || ', 120, 120, 121],
        '??' => [' ?? ', 110, 111, 110], '|>' => [' |> ', 183, 183, 184],
    ];

    public static function expr(A\Expr $e, int $prio = 0): string
    {
        switch (true) {
            case $e instanceof A\IntLit:
                return (string)$e->value;
            case $e instanceof A\FloatLit:
                return self::float($e->value);
            case $e instanceof A\StrLit:
                return self::str($e->value);
            case $e instanceof A\BoolLit:
                return $e->value ? 'true' : 'false';
            case $e instanceof A\NullLit:
                return 'null';
            case $e instanceof A\Variable:
                return '$' . $e->name;
            case $e instanceof A\VarVar:
                return '${' . self::expr($e->name) . '}';
            case $e instanceof A\Interp:
                $s = '"';
                foreach ($e->parts as $p) {
                    $s .= $p instanceof A\StrLit ? self::qstr($p->value) : '{' . self::expr($p) . '}';
                }
                return $s . '"';
            case $e instanceof A\Index:
                return self::expr($e->base, 260) . '[' . ($e->key !== null ? self::expr($e->key) : '') . ']';
            case $e instanceof A\ArrayLit:
                $items = [];
                foreach ($e->items as $it) {
                    if ($it === null) {
                        $items[] = '';
                        continue;
                    }
                    $items[] = ($it->unpack ? '...' : '') . ($it->key !== null ? self::expr($it->key, 80) . ' => ' : '')
                        . ($it->byRef ? '&' : '') . self::expr($it->value, 80);
                }
                return '[' . implode(', ', $items) . ']';
            case $e instanceof A\Binary:
                [$op, $p, $pl, $pr] = self::BINARY[strtolower($e->op)] ?? [" {$e->op} ", 170, 171, 171];
                return self::paren($prio > $p, self::expr($e->left, $pl) . $op . self::expr($e->right, $pr));
            case $e instanceof A\Unary:
                return self::paren($prio > 240, $e->op . self::expr($e->expr, 241));
            case $e instanceof A\Cast:
                $t = ['int' => 'int', 'integer' => 'int', 'bool' => 'bool', 'boolean' => 'bool', 'float' => 'float',
                    'double' => 'float', 'real' => 'float', 'string' => 'string', 'binary' => 'string', 'array' => 'array',
                    'object' => 'object', 'unset' => 'unset', 'null' => 'unset', 'void' => 'void'][strtolower($e->type)] ?? $e->type;
                return self::paren($prio > 240, "($t)" . self::expr($e->expr, 241));
            case $e instanceof A\IncDec:
                $op = $e->inc ? '++' : '--';
                return self::paren($prio > 240, $e->prefix ? $op . self::expr($e->target, 241) : self::expr($e->target, 241) . $op);
            case $e instanceof A\Assign:
                $op = $e->op === null ? ' = ' : " {$e->op}= ";
                return self::paren($prio > 90, self::expr($e->target, 91) . $op . self::expr($e->value, 90));
            case $e instanceof A\AssignRef:
                return self::paren($prio > 90, self::expr($e->target, 91) . ' =& ' . self::expr($e->source, 90));
            case $e instanceof A\Ternary:
                return self::paren($prio > 100, self::expr($e->cond, 100)
                    . ($e->then !== null ? ' ? ' . self::expr($e->then, 101) . ' : ' : ' ?: ') . self::expr($e->else, 101));
            case $e instanceof A\Call:
                return self::name($e->fallback ?? $e->name) . '(' . self::args($e->args) . ')';
            case $e instanceof A\CallValue:
                return self::expr($e->callee, 260) . '(' . self::args($e->args) . ')';
            case $e instanceof A\FirstClassCallable:
                return substr(self::expr($e->call), 0, -2) . '(...)';
            case $e instanceof A\ConstFetch:
                return self::name($e->fallback ?? $e->name);
            case $e instanceof A\Isset_:
                return 'isset(' . implode(', ', array_map(fn ($v) => self::expr($v), $e->vars)) . ')';
            case $e instanceof A\Empty_:
                return 'empty(' . self::expr($e->expr) . ')';
            case $e instanceof A\Print_:
                return self::paren($prio > 60, 'print ' . self::expr($e->expr, 61));
            case $e instanceof A\New_:
                return 'new ' . (is_string($e->class) ? self::name($e->class) : self::expr($e->class)) . '(' . self::args($e->args) . ')';
            case $e instanceof A\PropFetch:
                return self::expr($e->obj, 260) . ($e->nullsafe ? '?->' : '->') . (is_string($e->name) ? $e->name : '{' . self::expr($e->name) . '}');
            case $e instanceof A\MethodCall:
                return self::expr($e->obj, 260) . ($e->nullsafe ? '?->' : '->') . (is_string($e->name) ? $e->name : '{' . self::expr($e->name) . '}')
                    . '(' . self::args($e->args) . ')';
            case $e instanceof A\StaticCall:
                return self::cls($e->class) . '::' . $e->name . '(' . self::args($e->args) . ')';
            case $e instanceof A\StaticPropFetch:
                return self::cls($e->class) . '::$' . $e->name;
            case $e instanceof A\ClassConstFetch:
                return self::cls($e->class) . '::' . $e->name;
            case $e instanceof A\DynClassConstFetch:
                return self::cls($e->class) . '::{' . self::expr($e->name) . '}';
            case $e instanceof A\Instanceof_:
                return self::expr($e->expr) . ' instanceof ' . self::cls($e->class);
            case $e instanceof A\Silence:
                return self::paren($prio > 240, '@' . self::expr($e->expr, 241));
            case $e instanceof A\Clone_:
                return self::paren($prio > 240, 'clone ' . self::expr($e->expr, 241));
            case $e instanceof A\Throw_:
                return 'throw ' . self::expr($e->expr);
            case $e instanceof A\MagicConst:
                return $e->name;
            case $e instanceof A\BuiltinArg:
                return self::expr($e->value, $prio);
            case $e instanceof A\IncludeBlock && $e->evalArg !== null:
                return 'eval(' . self::expr($e->evalArg) . ')';
            case $e instanceof A\DynEval:
                return 'eval(' . self::expr($e->code) . ')';
            case $e instanceof A\DynInclude:
            case $e instanceof A\Include_:
                return $e->kind . '(' . self::expr($e->path) . ')';
            case $e instanceof A\Match_:
                return 'match (' . self::expr($e->subject) . ') {...}';
            case $e instanceof A\Closure:
                return $e->isArrow ? 'fn(' . self::params($e->params) . ') => ' . self::expr($e->arrowExpr)
                    : 'function (' . self::params($e->params) . ") {\n}";
            default:
                return '...';
        }
    }

    private static function paren(bool $need, string $s): string
    {
        return $need ? "($s)" : $s;
    }

    /** a name as written: an unqualified name in a namespace is shown without the namespace it was resolved in */
    private static function name(string $n): string
    {
        return ltrim($n, '\\');
    }

    private static function cls(string|A\Expr $c): string
    {
        return is_string($c) ? self::name($c) : self::expr($c);
    }

    /** @param A\Arg[] $args */
    private static function args(array $args): string
    {
        $out = [];
        foreach ($args as $a) {
            if ($a->value instanceof A\DefaultArg) {
                continue;
            }
            $out[] = ($a->name !== null ? $a->name . ': ' : '') . ($a->unpack ? '...' : '') . self::expr($a->value);
        }
        return implode(', ', $out);
    }

    /** @param A\Param[] $params */
    private static function params(array $params): string
    {
        return implode(', ', array_map(fn ($p) => ($p->byRef ? '&' : '') . ($p->variadic ? '...' : '') . '$' . $p->name, $params));
    }

    private static function str(string $s): string
    {
        return "'" . addcslashes($s, "'\\") . "'";
    }

    /** the text of a double-quoted string (zend_ast_export_qstr()) */
    private static function qstr(string $s): string
    {
        $out = '';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            $o = ord($c);
            if ($o < 32) {
                $out .= match ($o) { 10 => '\n', 13 => '\r', 9 => '\t', 12 => '\f', 11 => '\v', 27 => '\e',
                    default => '\0' . intdiv($o, 8) . ($o % 8) };
            } else {
                $out .= ($c === '"' || $c === '$' || $c === '\\' ? '\\' : '') . $c;
            }
        }
        return $out;
    }

    /** a float as PHP prints a literal (precision 14, with ".0" when it has no fraction) */
    private static function float(float $f): string
    {
        if (is_nan($f)) {
            return 'NAN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'INF' : '-INF';
        }
        $s = sprintf('%.14G', $f);
        if (str_contains($s, 'E')) {
            [$m, $x] = explode('E', $s);
            $m = str_contains($m, '.') ? rtrim(rtrim($m, '0'), '.') : $m;
            $m = str_contains($m, '.') ? $m : $m . '.0';
            return $m . 'E' . ($x[0] === '-' ? '-' : '+') . ltrim(substr($x, 1), '0');
        }
        $s = str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
        return str_contains($s, '.') ? $s : $s . '.0';
    }
}
