<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/**
 * Type declarations: int, ?string, int|float, Foo, self, iterable, callable, mixed ...
 * Each type becomes a `static const PType ty_N` in C and is checked at runtime.
 */
trait TypeGen
{
    /** @var string[] */
    private array $typeDefs = [];
    /** @var array<string, string> key => C expression */
    private array $typeCache = [];
    /** @var array<int, true> indexes of files with strict_types=1 */
    public array $strictFiles = [];

    private const TY_BITS = [
        'null' => 'TY_NULL', 'bool' => 'TY_BOOL', 'int' => 'TY_INT', 'float' => 'TY_FLOAT', 'string' => 'TY_STRING',
        'array' => 'TY_ARRAY', 'false' => 'TY_FALSE', 'true' => 'TY_TRUE', 'callable' => 'TY_CALLABLE', 'mixed' => 'TY_MIXED',
        'object' => 'TY_OBJECT | TY_CLOSURE',
    ];

    /** Frame for the stack trace: at function entry (the cleanup attribute pops it on return) */
    /** $args: the function takes argc/argv, recorded in the frame when stack traces may show arguments */
    /** $params: the declared parameters, whose #[\SensitiveParameter] ones traces show as SensitiveParameterValue;
     *  $internal: a method of a class PHP implements in C (Generator): the code it runs shows as "[internal function]" */
    private function emitFrame(string $fn, ?string $cls = null, string $type = '->', ?string $obj = null, bool $args = false, array $params = [], bool $internal = false): void
    {
        $n = count($this->typeDefs);
        $mask = '0';
        foreach ($params as $i => $p) {
            if ($p->sensitive) {
                $mask .= ' | ' . ($p->variadic || $i >= 63 ? '(~0ull << ' . min($i, 63) . ')' : '(1ull << ' . $i . ')');
            }
        }
        $this->typeDefs[] = "static const PFnInfo fi_$n = {" . $this->cStr($fn) . ', ' . ($cls === null ? 'NULL' : $this->cStr($cls))
            . ', ' . $this->cStr($type) . ($mask === '0' && !$internal ? '' : ', ' . ($internal ? 1 : 0) . ", $mask") . '};';
        $this->emit($obj !== null ? "PHPN_FRAME_OBJ(&fi_$n, $obj);" : "PHPN_FRAME(&fi_$n);");
        if ($args && $this->traceArgs) {
            $this->emit('PHPN_FRAME_ARGS(argc, argv);');
        }
    }

    /** #[\Deprecated] on a function or method: E_USER_DEPRECATED on each call */
    private function emitDeprecated(array $attrs, string $what): void
    {
        $msg = $this->deprecatedMsg($attrs, $what);
        if ($msg !== null) {
            $this->emit('phpn_user_deprecated(' . $this->cStr($msg) . ');');
        } elseif (isset($attrs['deprecated'])) {
            // a message or version that is a constant expression: evaluated (and checked) on each call
            $arg = function (string $name, int $pos) use ($attrs): string {
                foreach ($attrs['deprecated'] as $i => $a) {
                    if ($a->name === $name || ($a->name === null && $i === $pos)) {
                        return $this->expr($a->value);
                    }
                }
                return 'PHPN_NULL';
            };
            $this->emit('phpn_user_deprecated(phpn_attr_message(' . $this->cStr($what) . ', "Deprecated", ' . $arg('message', 0)
                . ', ' . $arg('since', 1) . ', ' . ($attrs['deprecated'] && isset($this->strictFiles[$attrs['deprecated'][0]->fileIdx]) ? 'true' : 'false') . '));');
        }
    }

    private function isStrict(A\Node $n): bool
    {
        return isset($this->strictFiles[$n->fileIdx]);
    }

    /**
     * PType (C expression) from a type string. $nullDefault: `int $x = null` -> ?int.
     * @return ?string null — no type
     */
    private function typeC(?string $type, bool $nullDefault = false): ?string
    {
        if ($type === null) {
            return null;
        }
        $cls = $this->scope->cls;
        $key = $type . '|' . ($nullDefault ? 'n' : '') . '|' . ($cls?->lc() ?? '');
        if (isset($this->typeCache[$key])) {
            return $this->typeCache[$key];
        }
        $nullable = str_starts_with($type, '?');
        $parts = explode('|', ltrim($type, '?'));
        $bits = [];
        $classes = []; // C expressions
        $classNames = [];
        $kw = [];
        foreach ($parts as $p) {
            $lc = strtolower(ltrim($p, '\\'));
            if ($lc === 'void' || $lc === 'never') {
                $kw[$lc] = true;
                continue;
            }
            if ($lc === 'iterable') {
                $kw['array'] = true;
                $classNames[] = 'Traversable';
                $classes[] = '&cls_Traversable';
                continue;
            }
            if (isset(self::TY_BITS[$lc])) {
                $kw[$lc] = true;
                continue;
            }
            if ($lc === 'closure') {
                $kw['closure'] = true;
                $classNames[] = 'Closure';
                continue;
            }
            if (in_array($lc, ['self', 'static', 'parent'], true)) {
                $info = $lc === 'parent' ? $cls?->parent : $cls;
                if ($lc === 'static') {
                    $kw['static'] = true;
                } else {
                    $classNames[] = $info?->name() ?? $p;
                }
                $classes[] = $info ? '&' . $info->cname : 'NULL';
                continue;
            }
            $name = ltrim($p, '\\');
            $classNames[] = $name;
            $info = $this->classes[strtolower($name)] ?? null;
            $classes[] = $info ? '&' . $info->cname : 'NULL';
        }
        if ($nullable || $nullDefault) {
            $kw['null'] = true;
        }
        foreach ($kw as $k => $_) {
            if (isset(self::TY_BITS[$k])) {
                $bits[] = self::TY_BITS[$k];
            }
            if ($k === 'closure') {
                $bits[] = 'TY_CLOSURE';
            }
            if ($k === 'mixed') {
                $bits[] = 'TY_NULL';
            }
        }
        $display = $this->typeDisplay($classNames, $kw);
        $n = count($this->typeDefs);
        $c = "ty_$n";
        $mask = $bits ? implode(' | ', array_unique($bits)) : '0';
        $clsArr = $classes ? '(PClass *const[]){' . implode(', ', $classes) . '}' : 'NULL';
        $this->typeDefs[] = "static const PType $c = {" . $mask . ', ' . count($classes) . ", $clsArr, " . $this->cStr($display) . '};';
        return $this->typeCache[$key] = "&$c";
    }

    /** As in PHP: classes, then static callable object array string int float bool void never, null */
    private function typeDisplay(array $classNames, array $kw): string
    {
        if (isset($kw['mixed'])) {
            return 'mixed';
        }
        $out = array_values(array_unique(array_filter($classNames, fn ($c) => $c !== 'Closure' || isset($kw['closure']))));
        foreach (['static', 'callable', 'object', 'array', 'string', 'int', 'float'] as $k) {
            if (isset($kw[$k])) {
                $out[] = $k;
            }
        }
        if (isset($kw['bool']) || (isset($kw['false']) && isset($kw['true']))) {
            $out[] = 'bool';
        } elseif (isset($kw['false'])) {
            $out[] = 'false';
        } elseif (isset($kw['true'])) {
            $out[] = 'true';
        }
        foreach (['void', 'never'] as $k) {
            if (isset($kw[$k])) {
                $out[] = $k;
            }
        }
        if (isset($kw['null'])) {
            if (count($out) === 1) {
                return '?' . $out[0];
            }
            $out[] = 'null';
        }
        return implode('|', $out);
    }

    /**
     * Parameter checking code (at function/method/closure entry).
     * @param A\Param[] $params
     */
    private function emitParamChecks(array $params, string $fnDisplay, A\Node $node): void
    {
        $strict = $this->isStrict($node) ? 'true' : 'false';
        $fn = $this->cStr($fnDisplay);
        $decl = self::loc($node->fileIdx, $node->line);
        foreach ($params as $i => $p) {
            $ty = $this->typeC($p->type, $p->default instanceof A\NullLit);
            if ($ty === null) {
                continue;
            }
            $name = $this->cStr($p->name);
            if ($p->variadic) {
                $lv = $this->var($p->name);
                $k = $this->tmp();
                $this->emit("for (uint32_t $k = 0; $k < $lv.a->used; $k++) if ($lv.a->e[$k].key.t != T_UNDEF) "
                    . "$lv.a->e[$k].val = phpn_param($lv.a->e[$k].val, $ty, $strict, $fn, " . ($i + 1) . "+(int)$k, NULL, $decl);");
                continue;
            }
            $lv = $this->var($p->name);
            if ($this->isInternalFile($node->fileIdx) && $p->type !== null
                && preg_match('/^\??(int|float|string|bool|array)(\|(int|float|string|bool|array|null))*$/i', $p->type)) {
                // a method of a class PHP implements in C (lib/spl.php): its TypeError names no call site
                $this->emit("$lv = phpn_barg($lv, $ty, $strict, $fn, " . ($i + 1) . ", $name);");
                continue;
            }
            $this->emit("$lv = phpn_param($lv, $ty, $strict, $fn, " . ($i + 1) . ", $name, $decl);");
        }
    }

    /** Record the current function's return type info in the Scope */
    private function setReturnType(?string $type, string $fnDisplay, A\Node $node): void
    {
        $this->scope->retDisplay = $fnDisplay;
        $this->scope->retStrict = $this->isStrict($node);
        if ($type === null) {
            return;
        }
        $lc = strtolower(ltrim($type, '?'));
        if ($lc === 'void') {
            $this->scope->retVoid = true;
            return;
        }
        if ($lc === 'never') {
            $this->scope->retNever = true;
            return;
        }
        $this->scope->retType = $this->typeC($type);
        $this->scope->retNullable = $type[0] === '?' || preg_match('/\b(null|mixed)\b/i', $type) === 1;
    }

    /** check the return value */
    private function checkReturn(string $val, ?A\Node $expr): string
    {
        $s = $this->scope;
        if ($s->retVoid && $expr !== null) {
            $this->error('A void function must not return a value' . ($expr instanceof A\NullLit
                ? ' (did you mean "return;" instead of "return null;"?)' : ''), $expr);
        }
        if ($s->retType === null || $s->isGenerator) {
            return $val;
        }
        return "phpn_ret($val, {$s->retType}, " . ($s->retStrict ? 'true' : 'false') . ', ' . $this->cStr($s->retDisplay) . ')';
    }

    /** When the end of the function is reached (without return) */
    private function implicitReturn(): string
    {
        $s = $this->scope;
        if ($s->isGenerator) {
            return 'return PHPN_NULL;';
        }
        if ($s->retNever) {
            return 'phpn_never_returned(' . $this->cStr($s->retDisplay) . '); return PHPN_NULL;';
        }
        if ($s->retType !== null) {
            return 'phpn_ret_none(' . $s->retType . ', ' . $this->cStr($s->retDisplay) . '); return PHPN_NULL;';
        }
        return 'return PHPN_NULL;';
    }
}
