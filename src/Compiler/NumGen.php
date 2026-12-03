<?php

declare(strict_types=1);

namespace Phpn\Compiler;

use Phpn\Ast as A;

/** Tiplangan o'zgaruvchi manzili kerak bo'lib qoldi: shu soha bu o'zgaruvchisiz qayta generatsiya qilinadi */
final class TypedEscape extends \RuntimeException
{
    public function __construct(public readonly string $key, public readonly string $name)
    {
        parent::__construct("typed variable escape: $key \$$name");
    }
}

/**
 * Tur chiqarish natijasidan foydalanib o'ralmagan (unboxed) C kod generatsiyasi.
 *   'i' o'zgaruvchi -> int64_t, 'f' -> double, 'n' -> manzili olinmaydigan Value.
 * numI()/numF() — C int64_t / double ifoda qaytaradi; typedExpr() — Value ifoda (yoki null: odatiy yo'l).
 */
trait NumGen
{
    /** @var array<string, array<string, true>> soha kaliti => tiplanmaydigan o'zgaruvchilar (qayta urinishlar) */
    private array $typeExcl = [];
    /** @var list<string>|null o'zgaruvchan xossalar nomlari (snapshot uchun) */
    private static ?array $mutableProps = null;

    /** Soha uchun tur chiqarish; tiplangan lokallar Scope::$kinds ga yoziladi */
    private function inferTypes(array $params, array $body, string $key, array $extraExcl = [], bool $globals = false): void
    {
        $this->scope->typeKey = $key;
        $this->scope->kinds = [];
        $this->scope->ti = null;
        if (getenv('PHPN_NO_INFER')) {
            return;
        }
        $excl = ($this->typeExcl[$key] ?? []) + array_fill_keys($extraExcl, true);
        foreach ($this->scope->vars as $n => $v) {
            if ((!$globals && !($v['local'] ?? false)) || ($v['boxed'] ?? false) || str_starts_with($v['lv'], 's_')) {
                $excl[$n] = true;
            }
        }
        $ti = new TypeInfer(fn (A\Call $c) => $this->userCallKind($c));
        $kinds = $ti->analyze($params, $body, $excl);
        foreach ($kinds as $n => $_) {
            if (!isset($this->scope->vars[$n]) || (!$globals && !($this->scope->vars[$n]['local'] ?? false))) {
                unset($kinds[$n]);
            }
        }
        $ti->setKinds($kinds);
        $this->scope->kinds = $kinds;
        $this->scope->ti = $ti;
    }

    /**
     * Asosiy soha: global o'zgaruvchi hech bir funksiyada `global $x` bilan ishlatilmasa va $GLOBALS bo'lmasa,
     * u aslida phpn_main() ning lokal o'zgaruvchisi — tiplash mumkin (C'da global'ni soya qiluvchi lokal).
     */
    private function inferMain(array $program): void
    {
        $used = [];
        $hasGlobalsArr = false;
        $walk = function (mixed $node) use (&$walk, &$used, &$hasGlobalsArr): void {
            if (is_array($node)) {
                foreach ($node as $n) {
                    $walk($n);
                }
                return;
            }
            if (!$node instanceof A\Node) {
                return;
            }
            if ($node instanceof A\Global_) {
                foreach ($node->names as $n) {
                    $used[$n] = true;
                }
            } elseif ($node instanceof A\Variable && $node->name === 'GLOBALS') {
                $hasGlobalsArr = true;
            }
            foreach (get_object_vars($node) as $k => $v) {
                if ($k !== 'line' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v);
                }
            }
        };
        $walk($program);
        foreach ($this->functions as $fn) {
            $walk($fn->body);
        }
        foreach ($this->classes as $ci) {
            $walk($ci->decl->methods);
        }
        if ($hasGlobalsArr) {
            return;
        }
        $this->inferTypes([], $program, 'main', array_keys($used), true);
        foreach ($this->scope->kinds as $name => $k) {
            $this->emit($this->typedDecl($this->scope->vars[$name]['lv']));
        }
    }

    /** Foydalanuvchi funksiyasi chaqiruvi: e'lon qilingan qaytish turi ('i'/'f'/null); builtin bo'lsa false */
    private function userCallKind(A\Call $c): string|null|false
    {
        $lc = strtolower(ltrim($c->name, '\\'));
        if ($c->fallback !== null && !isset($this->functions[$lc])) {
            $lc = strtolower($c->fallback);
        }
        if (!isset($this->functions[$lc])) {
            return false;
        }
        $fn = $this->functions[$lc];
        if ($fn->byRefReturn || self::containsYield($fn->body)) {
            return null;
        }
        return match (strtolower(ltrim((string)$fn->returnType, '\\'))) {
            'int' => 'i',
            'float' => 'f',
            default => null,
        };
    }

    /** Tiplangan parametrlar: imzoda `Value pv_x`, tekshiruvdan keyin `int64_t v_x = pv_x.i` */
    private function typedParamsBegin(array $params, array &$sig): array
    {
        $out = [];
        foreach ($params as $i => $p) {
            $k = $this->scope->kinds[$p->name] ?? null;
            if ($k !== 'i' && $k !== 'f') {
                continue;
            }
            $c = $this->scope->vars[$p->name]['lv'];
            $pc = "p$c";
            $sig[$i] = "Value $pc";
            $this->scope->vars[$p->name]['lv'] = $pc;
            $this->scope->vars[$p->name]['ptr'] = "&$pc";
            unset($this->scope->kinds[$p->name]);
            $out[$p->name] = [$k, $c, $pc];
        }
        return $out;
    }

    private function typedParamsEnd(array $typed): void
    {
        foreach ($typed as $name => [$k, $c, $pc]) {
            $this->emit($k === 'i' ? "int64_t $c = $pc.i;" : "double $c = phpn_tof($pc);");
            $this->scope->vars[$name]['lv'] = $c;
            $this->scope->vars[$name]['ptr'] = "&$c";
            $this->scope->kinds[$name] = $k;
        }
    }

    /** Metod/closure: parametr allaqachon `Value v_x` — tekshiruvdan keyin tiplangan nusxa `int64_t tv_x` */
    private function typedParamsAlias(array $params): void
    {
        foreach ($params as $p) {
            $k = $this->scope->kinds[$p->name] ?? null;
            if ($k !== 'i' && $k !== 'f') {
                continue;
            }
            $c = $this->scope->vars[$p->name]['lv'];
            $tc = "t$c";
            $this->emit($k === 'i' ? "int64_t $tc = $c.i;" : "double $tc = phpn_tof($c);");
            $this->scope->vars[$p->name]['lv'] = $tc;
            $this->scope->vars[$p->name]['ptr'] = "&$tc";
        }
    }

    /** C e'lon qatori tiplangan lokal uchun (null — tiplanmagan) */
    private function typedDecl(string $c): ?string
    {
        foreach ($this->scope->kinds as $name => $k) {
            if (($this->scope->vars[$name]['lv'] ?? null) === $c) {
                return match ($k) {
                    'i' => "int64_t $c = 0;",
                    'f' => "double $c = 0;",
                    default => "Value $c = PHPN_NULL;",
                };
            }
        }
        return null;
    }

    /** Sohani generatsiya qilish; tiplangan o'zgaruvchi qochsa — holatni tiklab, usiz qayta */
    private function withTypeRetry(string $key, \Closure $gen): mixed
    {
        if (self::$mutableProps === null) {
            self::$mutableProps = [];
            foreach ((new \ReflectionClass($this))->getProperties() as $p) {
                if (!$p->isStatic() && !$p->isReadOnly()) {
                    self::$mutableProps[] = $p->getName();
                }
            }
        }
        $snap = [];
        foreach (self::$mutableProps as $n) {
            if (isset($this->$n) || (new \ReflectionProperty($this, $n))->isInitialized($this)) {
                $snap[$n] = $this->$n;
            }
        }
        for ($attempt = 0; ; $attempt++) {
            try {
                return $gen();
            } catch (TypedEscape $e) {
                if ($e->key !== $key || $attempt > 100) {
                    throw $e;
                }
                $excl = $this->typeExcl;
                foreach ($snap as $n => $v) {
                    $this->$n = $v;
                }
                $this->typeExcl = $excl;
                $this->typeExcl[$key][$e->name] = true;
            }
        }
    }

    private function kindOf(A\Expr $e): ?string
    {
        return $this->scope->ti?->typeOf($e);
    }

    private function rawVar(string $name): string
    {
        return $this->scope->vars[$name]['lv'];
    }

    private function isTypedVar(A\Expr $e, ?string $only = null): bool
    {
        if (!$e instanceof A\Variable) {
            return false;
        }
        $k = $this->scope->kinds[$e->name] ?? null;
        return $k !== null && ($only === null || str_contains($only, $k));
    }

    /** Ikki operand: hisoblash tartibi PHP'dagidek (chapdan o'ngga) saqlanadi */
    private function seq2(A\Expr $l, A\Expr $r, string $lc, string $rc, string $lt, string $rt, \Closure $f): string
    {
        if (self::isPure($l) && self::isPure($r)) {
            return $f($lc, $rc);
        }
        $a = $this->tmp();
        $b = $this->tmp();
        return "({ $lt $a = $lc; $rt $b = $rc; " . $f($a, $b) . '; })';
    }

    /** Value ifoda (o'ralgan) yoki null — odatiy generatsiya */
    private function typedExpr(A\Expr $e): ?string
    {
        if ($this->scope->ti === null) {
            return null;
        }
        $assignTyped = ($e instanceof A\Assign || $e instanceof A\IncDec) && $this->isTypedVar($e->target);
        $numeric = $assignTyped
            || ($e instanceof A\Binary && isset(self::ARITH[$e->op]))
            || ($e instanceof A\Unary && $e->op !== '!')
            || ($e instanceof A\Ternary && $e->then !== null);
        if (!$numeric) {
            return null;
        }
        $k = $this->kindOf($e);
        if ($assignTyped) {
            $vk = $this->scope->kinds[$e->target->name];
            if ($vk === 'i') {
                return 'phpn_int(' . $this->numI($e) . ')';
            }
            if ($vk === 'f') {
                return 'phpn_float(' . $this->numF($e) . ')';
            }
            // 'n': oddiy tayinlash — manzilsiz; qolganlari (op=, ++) odatiy yo'l bilan lv orqali
            if ($e instanceof A\Assign && $e->op === null) {
                return '(' . $this->rawVar($e->target->name) . ' = ' . $this->numValue($e->value) . ')';
            }
            return null;
        }
        if ($k === 'i') {
            return 'phpn_int(' . $this->numI($e) . ')';
        }
        if ($k === 'f') {
            return 'phpn_float(' . $this->numF($e) . ')';
        }
        if ($k === 'n' && $e instanceof A\Binary && in_array($e->op, ['+', '-', '*'], true)
            && $this->kindOf($e->left) === 'i' && $this->kindOf($e->right) === 'i') {
            $fn = ['+' => 'phpn_add_ii', '-' => 'phpn_sub_ii', '*' => 'phpn_mul_ii'][$e->op];
            return $this->seq2($e->left, $e->right, $this->numI($e->left), $this->numI($e->right), 'int64_t', 'int64_t',
                fn ($a, $b) => "$fn($a, $b)");
        }
        return null;
    }

    /** Sonli ifodaning Value ko'rinishi (nusxa kerak emas — sonlar) */
    private function numValue(A\Expr $e): string
    {
        return match ($this->kindOf($e)) {
            'i' => 'phpn_int(' . $this->numI($e) . ')',
            'f' => 'phpn_float(' . $this->numF($e) . ')',
            default => $this->expr($e),
        };
    }

    /** C int64_t ifoda; shart: kindOf($e) === 'i' */
    private function numI(A\Expr $e): string
    {
        switch (true) {
            case $e instanceof A\IntLit:
                return $e->value === PHP_INT_MIN ? 'INT64_MIN' : "{$e->value}LL";
            case $e instanceof A\Variable:
                return $this->rawVar($e->name);
            case $e instanceof A\Cast:
                return $this->kindOf($e->expr) === 'i' ? $this->numI($e->expr) : 'phpn_cast(' . $this->expr($e->expr) . ', T_INT).i';
            case $e instanceof A\Unary:
                return $e->op === '~' ? '(~' . $this->numI($e->expr) . ')' : $this->numI($e->expr);
            case $e instanceof A\Binary:
                $l = $this->numI($e->left);
                $r = $this->numI($e->right);
                return $this->seq2($e->left, $e->right, $l, $r, 'int64_t', 'int64_t', fn ($a, $b) => match ($e->op) {
                    '%' => "phpn_mod_ii($a, $b)",
                    '<<' => "phpn_shl_ii($a, $b)",
                    '>>' => "phpn_shr_ii($a, $b)",
                    default => "($a {$e->op} $b)",
                });
            case $e instanceof A\Ternary:
                return '(' . $this->cond($e->cond) . ' ? ' . $this->numI($e->then) . ' : ' . $this->numI($e->else) . ')';
            case $e instanceof A\Assign:
                $v = $this->rawVar($e->target->name);
                if ($e->op === null) {
                    return "($v = " . $this->numI($e->value) . ')';
                }
                if ($e->op === '+' || $e->op === '-') {
                    // faqat chegaralangan sikl qadami (tahlil 'i' deb topgan): to'lib ketmaydi
                    return "($v {$e->op}= " . $this->numI($e->value) . ')';
                }
                return "($v = " . $this->numI(new A\Binary($e->op, $e->target, $e->value)) . ')';
            case $e instanceof A\IncDec:
                $v = $this->rawVar($e->target->name);
                $op = $e->inc ? '++' : '--';
                return $e->prefix ? "($op$v)" : "($v$op)";
            case $e instanceof A\Call:
                return '(' . $this->expr($e) . ').i';
        }
        $this->error('Internal error: numI(' . get_class($e) . ')', $e);
    }

    /** C double ifoda; kindOf($e) — 'i', 'f' yoki 'n' */
    private function numF(A\Expr $e): string
    {
        $k = $this->kindOf($e);
        if ($k === 'i') {
            return '((double)' . $this->numI($e) . ')';
        }
        if ($k === 'n') {
            return 'phpn_tof(' . $this->expr($e) . ')';
        }
        switch (true) {
            case $e instanceof A\FloatLit:
                return $this->floatLit($e->value);
            case $e instanceof A\Variable:
                return $this->rawVar($e->name);
            case $e instanceof A\Cast:
                return 'phpn_tof(phpn_cast(' . $this->expr($e->expr) . ', T_FLOAT))';
            case $e instanceof A\Unary:
                return $e->op === '-' ? '(-' . $this->numF($e->expr) . ')' : $this->numF($e->expr);
            case $e instanceof A\Binary:
                if ($e->op === '**') {
                    return 'phpn_tof(' . self::wrapOrdered($this, $e) . ')';
                }
                return $this->seq2($e->left, $e->right, $this->numF($e->left), $this->numF($e->right), 'double', 'double',
                    fn ($a, $b) => $e->op === '/' ? "phpn_div_ff($a, $b)" : "($a {$e->op} $b)");
            case $e instanceof A\Ternary:
                return '(' . $this->cond($e->cond) . ' ? ' . $this->numF($e->then) . ' : ' . $this->numF($e->else) . ')';
            case $e instanceof A\Assign:
                $v = $this->rawVar($e->target->name);
                if ($e->op === null) {
                    return "($v = " . $this->numF($e->value) . ')';
                }
                $r = $this->tmp();
                if ($e->op === '**') {
                    return "({ Value $r = " . $this->expr($e->value) . "; $v = phpn_tof(phpn_pow(phpn_float($v), $r)); })";
                }
                $calc = $e->op === '/' ? "phpn_div_ff($v, $r)" : "$v {$e->op} $r";
                return "({ double $r = " . $this->numF($e->value) . "; $v = $calc; })";
            case $e instanceof A\IncDec:
                $v = $this->rawVar($e->target->name);
                $d = $e->inc ? '+' : '-';
                if ($e->prefix) {
                    return "($v $d= 1.0)";
                }
                $t = $this->tmp();
                return "({ double $t = $v; $v $d= 1.0; $t; })";
            case $e instanceof A\Call:
                return 'phpn_tof(' . $this->expr($e) . ')';
        }
        $this->error('Internal error: numF(' . get_class($e) . ')', $e);
    }

    private static function wrapOrdered(self $g, A\Binary $e): string
    {
        [$pre, [$l, $r]] = $g->ordered([$e->left, $e->right], [$g->expr($e->left), $g->expr($e->right)]);
        return self::wrap($pre, "phpn_pow($l, $r)");
    }

    /** Taqqoslash (C bool) yoki null — odatiy yo'l */
    private function typedCond(A\Expr $e): ?string
    {
        if ($this->scope->ti === null) {
            return null;
        }
        if (!($e instanceof A\Binary && in_array($e->op, self::COND_OPS, true)) && !($e instanceof A\Unary && $e->op === '!')) {
            $k = $this->kindOf($e);
            if ($k === 'i') {
                return '(' . $this->numI($e) . ' != 0)';
            }
            if ($k === 'f') {
                return '(' . $this->numF($e) . ' != 0.0)';
            }
        }
        if (!$e instanceof A\Binary || !in_array($e->op, ['<', '<=', '>', '>=', '==', '!=', '<>', '===', '!=='], true)) {
            return null;
        }
        $kl = $this->kindOf($e->left);
        $kr = $this->kindOf($e->right);
        if (($kl !== 'i' && $kl !== 'f') || ($kr !== 'i' && $kr !== 'f')) {
            return null;
        }
        $op = match ($e->op) {
            '===' => '==',
            '!==', '<>' => '!=',
            default => $e->op,
        };
        if ($kl === 'i' && $kr === 'i') {
            return $this->seq2($e->left, $e->right, $this->numI($e->left), $this->numI($e->right), 'int64_t', 'int64_t',
                fn ($a, $b) => "($a $op $b)");
        }
        if ($kl !== $kr && ($e->op === '===' || $e->op === '!==')) {
            return null; // int === float: har doim false — odatiy yo'l yon ta'sirlarni saqlaydi
        }
        return $this->seq2($e->left, $e->right, $this->numF($e->left), $this->numF($e->right), 'double', 'double',
            fn ($a, $b) => "($a $op $b)");
    }
}
