<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/**
 * Compile-time checks of property declarations that PHP reports as fatal errors: types a property cannot have
 * (void, never, callable), a default value that does not match the type, and redeclarations in a subclass that are
 * not compatible with the parent's property (static, readonly, type).
 */
trait PropCheck
{
    /** a property's own declaration: its type and its default value */
    private function checkPropDecl(A\PropDecl $p, ClassInfo $c): void
    {
        if ($p->type === null) {
            return;
        }
        $cls = $c->name();
        foreach (preg_split('/[|&()]/', ltrim($p->type, '?')) as $part) {
            if (in_array(strtolower(trim($part)), ['void', 'never', 'callable'], true)) {
                if (count(preg_split('/[|&]/', $p->type)) > 1 && strtolower(trim($part)) === 'void') {
                    $this->error('Void can only be used as a standalone type', $p);
                }
                $this->error("Property $cls::\${$p->name} cannot have type " . $this->propTypeDisplay($p->type, $c), $p);
            }
        }
        if ($p->default === null || str_contains($p->type, '&')) {
            return;
        }
        $known = $this->propStaticValue($p->default, $c, 0);
        if ($known === null) {
            return; // not known at compile time (an enum case, a constant of another file...): checked when it is used
        }
        $v = $known[0];
        [$classes, $kw] = $this->propTypeParts($p->type, $c);
        if (isset($kw['mixed'])) {
            return;
        }
        $display = $this->propTypeDisplay($p->type, $c);
        if ($v === null) {
            if (!isset($kw['null'])) {
                $this->error("Default value for property of type $display may not be null. Use the nullable type "
                    . $this->propTypeDisplay(str_starts_with($p->type, '?') ? $p->type : $p->type . '|null', $c, true)
                    . ' to allow null default value', $p);
            }
            return;
        }
        $ok = match (true) {
            is_int($v) => isset($kw['int']) || isset($kw['float']),
            is_float($v) => isset($kw['float']),
            is_string($v) => isset($kw['string']),
            is_bool($v) => isset($kw['bool']) || isset($kw[$v ? 'true' : 'false']),
            is_array($v) => isset($kw['array']),
            default => true,
        };
        if (!$ok) {
            $name = match (true) {
                is_int($v) => 'int', is_float($v) => 'float', is_string($v) => 'string', is_array($v) => 'array',
                default => $v ? 'true' : 'false',
            };
            $this->error("Cannot use $name as default value for property $cls::\${$p->name} of type $display", $p);
        }
    }

    /**
     * A property that redeclares one of the parent class ($ex: the parent's, `static` true for a static one): the
     * checks of PHP's inheritance (the error is reported on the line of the class, as PHP does)
     */
    private function checkPropRedecl(A\PropDecl $p, array $ex, bool $exStatic, ClassInfo $c, A\ClassDecl $d): void
    {
        $pc = $ex['decl']->name();
        $cls = $c->name();
        if ($exStatic !== $p->static) {
            $this->error('Cannot redeclare ' . ($exStatic ? 'static' : 'non static') . " $pc::\${$p->name} as "
                . ($p->static ? 'static' : 'non static') . " $cls::\${$p->name}", $d);
        }
        if (!$p->static && (bool)($ex['readonly'] ?? false) !== $p->readonly) {
            $this->error('Cannot redeclare ' . ($ex['readonly'] ? 'readonly' : 'non-readonly') . " property $pc::\${$p->name} as "
                . ($p->readonly ? 'readonly' : 'non-readonly') . " $cls::\${$p->name}", $d);
        }
    }

    /** the type of a redeclared property against the parent's (invariant, as PHP requires) */
    private function checkPropRedeclType(A\PropDecl $p, array $ex, ClassInfo $c, A\ClassDecl $d): void
    {
        $pt = $ex['type'] ?? null;
        if (!empty($ex['hooks']) || $p->hooks) {
            return; // hooked properties: covariant / contravariant rules (not checked here)
        }
        $pc = $ex['decl']->name();
        if ($pt === null) {
            if ($p->type !== null) {
                $this->error("Type of {$c->name()}::\${$p->name} must be omitted to match the parent definition in class $pc", $d);
            }
            return;
        }
        if ($p->type === null || $this->propTypeKey($p->type, $c) !== $this->propTypeKey($pt, $ex['decl'])) {
            $this->error("Type of {$c->name()}::\${$p->name} must be " . $this->propTypeDisplay($pt, $ex['decl']) . " (as in class $pc)", $d);
        }
    }

    /** two declarations of a property a trait brings into a class: the same modifiers, type and default value */
    private function propsCompatible(A\PropDecl $a, A\PropDecl $b, ClassInfo $c): bool
    {
        if ($a->static !== $b->static || $a->vis !== $b->vis || $a->readonly !== $b->readonly || ($a->type === null) !== ($b->type === null)
            || ($a->type !== null && $this->propTypeKey($a->type, $c) !== $this->propTypeKey($b->type, $c))) {
            return false;
        }
        $da = $a->default ?? ($a->type === null ? new A\NullLit() : null);
        $db = $b->default ?? ($b->type === null ? new A\NullLit() : null);
        if ($da === null || $db === null) {
            return $da === $db;
        }
        $va = $this->propStaticValue($da, $c, 0);
        $vb = $this->propStaticValue($db, $c, 0);
        return $va === null || $vb === null || $va === $vb;
    }

    /** [class names, keywords] of a type (self / parent resolved, iterable as Traversable|array, ?T as T|null) */
    private function propTypeParts(string $type, ClassInfo $c): array
    {
        $classes = [];
        $kw = [];
        if (str_starts_with($type, '?')) {
            $kw['null'] = true;
            $type = substr($type, 1);
        }
        foreach (explode('|', $type) as $part) {
            $lc = strtolower(ltrim(trim($part), '\\'));
            if ($lc === 'iterable') {
                $classes['traversable'] = 'Traversable';
                $kw['array'] = true;
            } elseif (in_array($lc, ['null', 'bool', 'int', 'float', 'string', 'array', 'false', 'true', 'callable', 'mixed',
                'object', 'void', 'never', 'static'], true)) {
                $kw[$lc] = true;
            } elseif ($lc === 'self' || $lc === 'parent') {
                $n = ($lc === 'self' ? $c : $c->parent)?->name() ?? $part;
                $classes[strtolower($n)] = $n;
            } else {
                $n = ltrim(trim($part), '\\');
                $info = $this->classes[strtolower($n)] ?? null;
                $n = $info?->name() ?? $n;
                $classes[strtolower($n)] = $n;
            }
        }
        if (isset($kw['true'], $kw['false'])) {
            unset($kw['true'], $kw['false']);
            $kw['bool'] = true;
        }
        return [$classes, $kw];
    }

    /** a type as PHP shows it in messages ($asWritten: a type as the user would write it, for the nullable hint) */
    private function propTypeDisplay(string $type, ClassInfo $c, bool $asWritten = false): string
    {
        if (str_contains($type, '&')) {
            return $type;
        }
        [$classes, $kw] = $this->propTypeParts($type, $c);
        if (isset($kw['null']) && count($classes) + count($kw) > 2 && $asWritten) {
            unset($kw['null']);
            return $this->typeDisplay(array_values($classes), $kw) . '|null';
        }
        return $this->typeDisplay(array_values($classes), $kw);
    }

    /** a type in a form that compares equal for equal types */
    private function propTypeKey(string $type, ClassInfo $c): string
    {
        if (str_contains($type, '&')) {
            $groups = array_map(function (string $g): string {
                $parts = array_map(fn ($x) => strtolower(ltrim(trim($x, " ()"), '\\')), explode('&', $g));
                sort($parts);
                return implode('&', $parts);
            }, explode('|', $type));
            sort($groups);
            return implode('|', $groups);
        }
        [$classes, $kw] = $this->propTypeParts($type, $c);
        $keys = array_merge(array_keys($classes), array_map(fn ($k) => "#$k", array_keys($kw)));
        sort($keys);
        return implode('|', $keys);
    }

    /**
     * The value of a constant expression when it is known at compile time: [value], or null when it is not (an enum
     * case, an object, a constant defined elsewhere...)
     */
    private function propStaticValue(A\Expr $e, ClassInfo $c, int $depth): ?array
    {
        if ($depth > 8) {
            return null;
        }
        switch (true) {
            case $e instanceof A\IntLit:
            case $e instanceof A\FloatLit:
            case $e instanceof A\StrLit:
            case $e instanceof A\BoolLit:
                return [$e->value];
            case $e instanceof A\NullLit:
                return [null];
            case $e instanceof A\MagicConst:
                return $e->name === '__class__' ? [$c->name()] : null;
            case $e instanceof A\ConstFetch:
                $n = strtolower(ltrim($e->fallback ?? $e->name, '\\'));
                return match ($n) {
                    'true' => [true], 'false' => [false], 'null' => [null],
                    'php_int_max' => [PHP_INT_MAX], 'php_int_min' => [PHP_INT_MIN], 'php_int_size' => [PHP_INT_SIZE],
                    'php_float_max' => [PHP_FLOAT_MAX], 'php_float_min' => [PHP_FLOAT_MIN], 'php_float_epsilon' => [PHP_FLOAT_EPSILON],
                    'php_float_dig' => [PHP_FLOAT_DIG], 'php_eol' => ["\n"], 'm_pi' => [M_PI], 'nan' => [NAN], 'inf' => [INF],
                    default => null,
                };
            case $e instanceof A\ClassConstFetch:
                if (!is_string($e->class) || strtolower($e->name) === 'class') {
                    return is_string($e->class) && strtolower($e->name) === 'class' && !in_array(strtolower($e->class), ['static'], true)
                        ? [strtolower($e->class) === 'self' ? $c->name() : ltrim($e->class, '\\')] : null;
                }
                $lc = strtolower($e->class);
                $owner = $lc === 'self' ? $c : ($lc === 'parent' ? $c->parent : ($this->classes[strtolower(ltrim($e->class, '\\'))] ?? null));
                $k = $owner?->consts[$e->name] ?? null;
                if ($k === null || isset($k['case']) || !isset($k['node']->value)) {
                    return null;
                }
                return $this->propStaticValue($k['node']->value, $k['decl'], $depth + 1);
            case $e instanceof A\Unary:
                $v = $this->propStaticValue($e->expr, $c, $depth + 1);
                if ($v === null || (!is_int($v[0]) && !is_float($v[0]) && !is_bool($v[0]))) {
                    return null;
                }
                return match ($e->op) {
                    '-' => is_bool($v[0]) ? null : [-$v[0]],
                    '+' => is_bool($v[0]) ? null : [+$v[0]],
                    '!' => [!$v[0]],
                    '~' => is_int($v[0]) ? [~$v[0]] : null,
                    default => null,
                };
            case $e instanceof A\ArrayLit:
                $out = [];
                foreach ($e->items as $item) {
                    if ($item === null || $item->byRef || $item->unpack) {
                        return null;
                    }
                    $v = $this->propStaticValue($item->value, $c, $depth + 1);
                    if ($v === null) {
                        return null;
                    }
                    if ($item->key === null) {
                        $out[] = $v[0];
                        continue;
                    }
                    $k = $this->propStaticValue($item->key, $c, $depth + 1);
                    if ($k === null || !(is_int($k[0]) || is_string($k[0]))) {
                        return null;
                    }
                    $out[$k[0]] = $v[0];
                }
                return [$out];
            case $e instanceof A\Binary:
                $l = $this->propStaticValue($e->left, $c, $depth + 1);
                $r = $l === null ? null : $this->propStaticValue($e->right, $c, $depth + 1);
                if ($r === null || is_array($l[0]) !== is_array($r[0])) {
                    return null;
                }
                [$a, $b] = [$l[0], $r[0]];
                $scalar = fn ($x) => is_int($x) || is_float($x) || is_string($x) || is_bool($x) || $x === null;
                if (!$scalar($a) || !$scalar($b)) {
                    return null;
                }
                $num = fn ($x) => is_int($x) || is_float($x);
                try {
                    return match ($e->op) {
                        '.' => [$a . $b],
                        '+' => $num($a) && $num($b) ? [$a + $b] : null,
                        '-' => $num($a) && $num($b) ? [$a - $b] : null,
                        '*' => $num($a) && $num($b) ? [$a * $b] : null,
                        '/' => $num($a) && $num($b) ? [$a / $b] : null,
                        '%' => is_int($a) && is_int($b) ? [$a % $b] : null,
                        '**' => $num($a) && $num($b) ? [$a ** $b] : null,
                        '<<' => is_int($a) && is_int($b) ? [$a << $b] : null,
                        '>>' => is_int($a) && is_int($b) ? [$a >> $b] : null,
                        '|' => is_int($a) && is_int($b) ? [$a | $b] : null,
                        '&' => is_int($a) && is_int($b) ? [$a & $b] : null,
                        '^' => is_int($a) && is_int($b) ? [$a ^ $b] : null,
                        '&&', 'and' => [$a && $b],
                        '||', 'or' => [$a || $b],
                        '===' => [$a === $b], '!==' => [$a !== $b],
                        default => null,
                    };
                } catch (\Throwable) {
                    return null;
                }
        }
        return null;
    }
}
