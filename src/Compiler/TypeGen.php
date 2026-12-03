<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/**
 * Tur deklaratsiyalari: int, ?string, int|float, Foo, self, iterable, callable, mixed ...
 * Har bir turdan C'da `static const PType ty_N` yasaladi va ishlash vaqtida tekshiriladi.
 */
trait TypeGen
{
    /** @var string[] */
    private array $typeDefs = [];
    /** @var array<string, string> kalit => C ifoda */
    private array $typeCache = [];
    /** @var array<int, true> strict_types=1 bo'lgan fayllar indeksi */
    public array $strictFiles = [];

    private const TY_BITS = [
        'null' => 'TY_NULL', 'bool' => 'TY_BOOL', 'int' => 'TY_INT', 'float' => 'TY_FLOAT', 'string' => 'TY_STRING',
        'array' => 'TY_ARRAY', 'false' => 'TY_FALSE', 'true' => 'TY_TRUE', 'callable' => 'TY_CALLABLE', 'mixed' => 'TY_MIXED',
        'object' => 'TY_OBJECT | TY_CLOSURE',
    ];

    /** Stack trace uchun frame: funksiya boshida (cleanup atributi qaytishda olib tashlaydi) */
    private function emitFrame(string $fn, ?string $cls = null, string $type = '->'): void
    {
        $n = count($this->typeDefs);
        $this->typeDefs[] = "static const PFnInfo fi_$n = {" . $this->cStr($fn) . ', ' . ($cls === null ? 'NULL' : $this->cStr($cls))
            . ', ' . $this->cStr($type) . '};';
        $this->emit("PHPN_FRAME(&fi_$n);");
    }

    private function isStrict(A\Node $n): bool
    {
        return isset($this->strictFiles[$n->fileIdx]);
    }

    /**
     * Tur satridan PType (C ifoda). $nullDefault: `int $x = null` -> ?int.
     * @return ?string null — tur yo'q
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
        $classes = []; // C ifodalar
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

    /** PHP'dagi kabi: klasslar, so'ng static callable object array string int float bool void never, null */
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
     * Parametrlarni tekshirish kodi (funksiya/metod/closure boshida).
     * @param A\Param[] $params
     */
    private function emitParamChecks(array $params, string $fnDisplay, A\Node $node): void
    {
        $strict = $this->isStrict($node) ? 'true' : 'false';
        $fn = $this->cStr($fnDisplay);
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
                    . "$lv.a->e[$k].val = phpn_param($lv.a->e[$k].val, $ty, $strict, $fn, " . ($i + 1) . "+(int)$k, NULL);");
                continue;
            }
            $lv = $this->var($p->name);
            $this->emit("$lv = phpn_param($lv, $ty, $strict, $fn, " . ($i + 1) . ", $name);");
        }
    }

    /** Joriy funksiyaning return turi haqida ma'lumotni Scope'ga yozish */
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
    }

    /** return qiymatini tekshirish */
    private function checkReturn(string $val, ?A\Node $expr): string
    {
        $s = $this->scope;
        if ($s->retVoid && $expr !== null) {
            $this->error('A void function must not return a value', $expr);
        }
        if ($s->retType === null || $s->isGenerator) {
            return $val;
        }
        return "phpn_ret($val, {$s->retType}, " . ($s->retStrict ? 'true' : 'false') . ', ' . $this->cStr($s->retDisplay) . ')';
    }

    /** Funksiya oxiriga yetib kelganda (return'siz) */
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
