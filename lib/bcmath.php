<?php
// ext/bcmath: bcadd() ... bcround() and BcMath\Number (PHP 8.4) with its operators. The arithmetic is in C
// (runtime/mod_bcmath.c, __bc()); this file checks the arguments like PHP. Module 'bcmath' in src/Driver.php.

namespace BcMath
{
    /** @internal the scale set by bcscale() (ini bcmath.scale) */
    final class Scale
    {
        public static int $scale = 0;
    }

    /** @internal ValueError for a bad scale argument */
    function __scale(?int $scale, string $fn, int $arg): int
    {
        if ($scale === null) {
            return Scale::$scale;
        }
        if ($scale < 0 || $scale > 2147483647) {
            throw new \ValueError("$fn(): Argument #$arg (\$scale) must be between 0 and 2147483647");
        }
        return $scale;
    }

    /** @internal ValueError for a number that is not well-formed */
    function __num(string $num, string $fn, int $arg, string $name): string
    {
        if (!\__bc(0, $num)) {
            throw new \ValueError("$fn(): Argument #$arg (\$$name) is not well-formed");
        }
        return $num;
    }

    /** @internal a well-formed integer string as int; null when it does not fit */
    function __long(string $num): ?int
    {
        if (\__bc(8, $num, '9223372036854775807', -1) > 0 || \__bc(8, $num, '-9223372036854775807', -1) < 0) {
            return null;
        }
        return (int)\__bc(1, $num, '0', 0);
    }

    /** @internal the digits after the point without trailing zeros */
    function __nscale(string $num): int
    {
        return \__bc(13, $num)[1];
    }

    /** @internal $num (with $scale digits) shortened to $to digits after the point (the cut digits are zeros) */
    function __cut(string $num, int $scale, int $to): string
    {
        if ($to >= $scale) {
            return $num;
        }
        return substr($num, 0, strlen($num) - ($scale - $to) - ($to === 0 ? 1 : 0));
    }

    /** @internal the RoundingMode case as the index __bc() takes */
    function __mode(\RoundingMode $mode): int
    {
        return match ($mode) {
            \RoundingMode::HalfAwayFromZero => 0,
            \RoundingMode::HalfTowardsZero => 1,
            \RoundingMode::HalfEven => 2,
            \RoundingMode::HalfOdd => 3,
            \RoundingMode::TowardsZero => 4,
            \RoundingMode::AwayFromZero => 5,
            \RoundingMode::NegativeInfinity => 6,
            \RoundingMode::PositiveInfinity => 7,
        };
    }

    final readonly class Number implements \Stringable
    {
        public string $value;
        public int $scale;

        public function __construct(string|int $num)
        {
            if (is_string($num) && !\__bc(0, $num)) {
                throw new \ValueError('BcMath\\Number::__construct(): Argument #1 ($num) is not well-formed');
            }
            $scale = is_int($num) ? 0 : \__bc(13, $num)[0];
            $this->value = \__bc(1, $num, '0', $scale);
            $this->scale = $scale;
        }

        /** @internal [value, full scale] of an argument; null: not well-formed */
        private static function arg(Number|string|int $num): ?array
        {
            if ($num instanceof Number) {
                return [$num->value, $num->scale];
            }
            if (is_int($num)) {
                return [(string)$num, 0];
            }
            if (!\__bc(0, $num)) {
                return null;
            }
            return [$num, \__bc(13, $num)[0]];
        }

        private static function argOrFail(Number|string|int $num, string $method, int $arg, string $name): array
        {
            $a = self::arg($num);
            if ($a === null) {
                throw new \ValueError("BcMath\\Number::$method(): Argument #$arg (\$$name) is not well-formed");
            }
            return $a;
        }

        /** a result with $from digits after the point, shortened to $scale digits (the dropped digits are zeros) */
        private static function make(string $value, int $scale, ?int $from = null): Number
        {
            return new Number(__cut($value, $from ?? $scale, $scale));
        }

        /** the shared part of add() ... pow() and the operators */
        private static function calc(string $op, array $a, array $b, ?int $scale, bool $isOp): Number
        {
            [$x, $xs] = $a;
            [$y, $ys] = $b;
            switch ($op) {
                case '+':
                case '-':
                    $scale ??= max($xs, $ys);
                    return self::make(\__bc($op === '+' ? 1 : 2, $x, $y, $scale), $scale);
                case '*':
                    $scale ??= $xs + $ys;
                    return self::make(\__bc(3, $x, $y, $scale), $scale);
                case '%':
                    $scale ??= max($xs, $ys);
                    $r = \__bc(5, $x, $y, $scale);
                    if ($r === false) {
                        throw new \DivisionByZeroError('Modulo by zero');
                    }
                    return self::make($r, $scale);
                case '/':
                    $auto = $scale === null;
                    $scale ??= $xs + 10;
                    $r = \__bc(4, $x, $y, $scale);
                    if ($r === false) {
                        throw new \DivisionByZeroError('Division by zero');
                    }
                    $from = $scale;
                    if ($auto) {
                        $scale -= min(10, $scale - __nscale($r));
                    }
                    return self::make($r, $scale, $from);
                default: // '**'
                    if (!\__bc(13, $y)[2]) {
                        throw new \ValueError($isOp ? 'exponent cannot have a fractional part'
                            : 'BcMath\\Number::pow(): Argument #1 ($exponent) exponent cannot have a fractional part');
                    }
                    $e = __long($y);
                    $auto = $scale === null;
                    $expand = false;
                    if ($auto) {
                        if ($e === null || $e === 0) {
                            $scale = 0;
                        } elseif ($e > 0) {
                            $scale = $xs * $e;
                            if ($scale > 2147483647) {
                                throw new \ValueError('scale of the result is too large');
                            }
                        } else {
                            $scale = $xs + 10;
                            $expand = true;
                        }
                    }
                    if ($e === null) {
                        throw new \ValueError($isOp ? 'exponent is too large' : 'BcMath\\Number::pow(): Argument #1 ($exponent) exponent is too large');
                    }
                    $r = \__bc(6, $x, '0', $scale, $e);
                    if ($r === false) {
                        throw new \DivisionByZeroError('Negative power of zero');
                    }
                    $from = $scale;
                    if ($expand) {
                        $scale -= min(10, $scale - __nscale($r));
                    }
                    return self::make($r, $scale, $from);
            }
        }

        public function add(Number|string|int $num, ?int $scale = null): Number
        {
            $b = self::argOrFail($num, 'add', 1, 'num');
            self::checkScale($scale, 'add', 2);
            return self::calc('+', [$this->value, $this->scale], $b, $scale, false);
        }

        public function sub(Number|string|int $num, ?int $scale = null): Number
        {
            $b = self::argOrFail($num, 'sub', 1, 'num');
            self::checkScale($scale, 'sub', 2);
            return self::calc('-', [$this->value, $this->scale], $b, $scale, false);
        }

        public function mul(Number|string|int $num, ?int $scale = null): Number
        {
            $b = self::argOrFail($num, 'mul', 1, 'num');
            self::checkScale($scale, 'mul', 2);
            return self::calc('*', [$this->value, $this->scale], $b, $scale, false);
        }

        public function div(Number|string|int $num, ?int $scale = null): Number
        {
            $b = self::argOrFail($num, 'div', 1, 'num');
            self::checkScale($scale, 'div', 2);
            return self::calc('/', [$this->value, $this->scale], $b, $scale, false);
        }

        public function mod(Number|string|int $num, ?int $scale = null): Number
        {
            $b = self::argOrFail($num, 'mod', 1, 'num');
            self::checkScale($scale, 'mod', 2);
            return self::calc('%', [$this->value, $this->scale], $b, $scale, false);
        }

        public function pow(Number|string|int $exponent, ?int $scale = null): Number
        {
            $b = self::argOrFail($exponent, 'pow', 1, 'exponent');
            self::checkScale($scale, 'pow', 2);
            return self::calc('**', [$this->value, $this->scale], $b, $scale, false);
        }

        /** @return Number[] */
        public function divmod(Number|string|int $num, ?int $scale = null): array
        {
            [$y, $ys] = self::argOrFail($num, 'divmod', 1, 'num');
            self::checkScale($scale, 'divmod', 2);
            $scale ??= max($this->scale, $ys);
            $q = \__bc(4, $this->value, $y, 0);
            if ($q === false) {
                throw new \DivisionByZeroError('Division by zero');
            }
            return [new Number($q), self::make(\__bc(5, $this->value, $y, $scale), $scale)];
        }

        public function powmod(Number|string|int $exponent, Number|string|int $modulus, ?int $scale = null): Number
        {
            [$e] = self::argOrFail($exponent, 'powmod', 1, 'exponent');
            [$m] = self::argOrFail($modulus, 'powmod', 2, 'modulus');
            self::checkScale($scale, 'powmod', 3);
            $scale ??= 0;
            if (!\__bc(13, $this->value)[2]) {
                throw new \ValueError('Base number cannot have a fractional part');
            }
            $ei = \__bc(13, $e);
            if (!$ei[2]) {
                throw new \ValueError('BcMath\\Number::powmod(): Argument #1 ($exponent) cannot have a fractional part');
            }
            if ($ei[4]) {
                throw new \ValueError('BcMath\\Number::powmod(): Argument #1 ($exponent) must be greater than or equal to 0');
            }
            $mi = \__bc(13, $m);
            if (!$mi[2]) {
                throw new \ValueError('BcMath\\Number::powmod(): Argument #2 ($modulus) cannot have a fractional part');
            }
            if ($mi[3]) {
                throw new \DivisionByZeroError('Modulo by zero');
            }
            return self::make(\__bc(12, $this->value, $e, $scale, 0, $m), $scale);
        }

        public function sqrt(?int $scale = null): Number
        {
            self::checkScale($scale, 'sqrt', 1);
            $auto = $scale === null;
            $scale ??= $this->scale + 10;
            $r = \__bc(7, $this->value, '0', $scale);
            if ($r === false) {
                throw new \ValueError('Base number must be greater than or equal to 0');
            }
            $from = $scale;
            if ($auto) {
                $scale -= min(10, $scale - __nscale($r));
            }
            return self::make($r, $scale, $from);
        }

        public function floor(): Number
        {
            return new Number(\__bc(10, $this->value));
        }

        public function ceil(): Number
        {
            return new Number(\__bc(11, $this->value));
        }

        public function round(int $precision = 0, \RoundingMode $mode = \RoundingMode::HalfAwayFromZero): Number
        {
            return new Number(\__bc(9, $this->value, '0', __mode($mode), $precision));
        }

        public function compare(Number|string|int $num, ?int $scale = null): int
        {
            [$y] = self::argOrFail($num, 'compare', 1, 'num');
            self::checkScale($scale, 'compare', 2);
            return \__bc(8, $this->value, $y, $scale ?? -1);
        }

        public function __toString(): string
        {
            return $this->value;
        }

        public function __serialize(): array
        {
            return ['value' => $this->value];
        }

        public function __unserialize(array $data): void
        {
            $v = $data['value'] ?? null;
            if (!is_string($v) || $v === '' || !\__bc(0, $v)) {
                throw new \Exception('Invalid serialization data for BcMath\\Number object');
            }
            $scale = \__bc(13, $v)[0];
            $this->value = \__bc(1, $v, '0', $scale);
            $this->scale = $scale;
        }

        private static function checkScale(?int $scale, string $method, int $arg): void
        {
            if ($scale !== null && ($scale < 0 || $scale > 2147483647)) {
                throw new \ValueError("BcMath\\Number::$method(): Argument #$arg (\$scale) must be between 0 and 2147483647");
            }
        }

        /** @internal an operator with a BcMath\Number operand (runtime/mod_bcmath.c): null when it does not apply */
        public function __op(string $op, mixed $a, mixed $b): mixed
        {
            if ($op === '<=>' || $op === '==') {
                $x = self::opnd($a, null);
                $y = self::opnd($b, null);
                if ($x === null || $y === null) {
                    return $op === '==' ? false : 1;
                }
                $c = \__bc(8, $x[0], $y[0], -1);
                return $op === '==' ? $c === 0 : $c;
            }
            $x = self::opnd($a, 'Left');
            $y = self::opnd($b, 'Right');
            if ($x === null || $y === null) {
                return null;
            }
            return self::calc($op, $x, $y, null, true);
        }

        private static function opnd(mixed $v, ?string $side): ?array
        {
            if (is_bool($v)) {
                $v = (int)$v;
            } elseif (is_float($v)) {
                if ($v != floor($v) || !is_finite($v)) {
                    return null;
                }
                $v = (int)$v;
            }
            if (!($v instanceof Number) && !is_int($v) && !is_string($v)) {
                return null;
            }
            $r = self::arg($v);
            if ($r === null && $side !== null) {
                throw new \ValueError("$side string operand cannot be converted to BcMath\\Number");
            }
            return $r;
        }
    }
}

namespace
{
    function bcscale(?int $scale = null): int
    {
        $old = \BcMath\Scale::$scale;
        if ($scale !== null) {
            \BcMath\Scale::$scale = \BcMath\__scale($scale, 'bcscale', 1);
        }
        return $old;
    }

    function bcadd(string $num1, string $num2, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcadd', 3);
        return __bc(1, \BcMath\__num($num1, 'bcadd', 1, 'num1'), \BcMath\__num($num2, 'bcadd', 2, 'num2'), $scale);
    }

    function bcsub(string $num1, string $num2, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcsub', 3);
        return __bc(2, \BcMath\__num($num1, 'bcsub', 1, 'num1'), \BcMath\__num($num2, 'bcsub', 2, 'num2'), $scale);
    }

    function bcmul(string $num1, string $num2, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcmul', 3);
        return __bc(3, \BcMath\__num($num1, 'bcmul', 1, 'num1'), \BcMath\__num($num2, 'bcmul', 2, 'num2'), $scale);
    }

    function bcdiv(string $num1, string $num2, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcdiv', 3);
        $r = __bc(4, \BcMath\__num($num1, 'bcdiv', 1, 'num1'), \BcMath\__num($num2, 'bcdiv', 2, 'num2'), $scale);
        if ($r === false) {
            throw new DivisionByZeroError('Division by zero');
        }
        return $r;
    }

    function bcmod(string $num1, string $num2, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcmod', 3);
        $r = __bc(5, \BcMath\__num($num1, 'bcmod', 1, 'num1'), \BcMath\__num($num2, 'bcmod', 2, 'num2'), $scale);
        if ($r === false) {
            throw new DivisionByZeroError('Modulo by zero');
        }
        return $r;
    }

    /** @return string[] [quotient, remainder] */
    function bcdivmod(string $num1, string $num2, ?int $scale = null): array
    {
        $scale = \BcMath\__scale($scale, 'bcdivmod', 3);
        $q = __bc(4, \BcMath\__num($num1, 'bcdivmod', 1, 'num1'), \BcMath\__num($num2, 'bcdivmod', 2, 'num2'), 0);
        if ($q === false) {
            throw new DivisionByZeroError('Division by zero');
        }
        return [$q, __bc(5, $num1, $num2, $scale)];
    }

    function bcpow(string $num, string $exponent, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcpow', 3);
        \BcMath\__num($num, 'bcpow', 1, 'num');
        \BcMath\__num($exponent, 'bcpow', 2, 'exponent');
        if (!__bc(13, $exponent)[2]) {
            throw new ValueError('bcpow(): Argument #2 ($exponent) cannot have a fractional part');
        }
        $e = \BcMath\__long($exponent);
        if ($e === null) {
            throw new ValueError('bcpow(): Argument #2 ($exponent) is too large');
        }
        $r = __bc(6, $num, '0', $scale, $e);
        if ($r === false) {
            throw new DivisionByZeroError('Negative power of zero');
        }
        return $r;
    }

    function bcpowmod(string $num, string $exponent, string $modulus, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcpowmod', 4);
        \BcMath\__num($num, 'bcpowmod', 1, 'num');
        \BcMath\__num($exponent, 'bcpowmod', 2, 'exponent');
        \BcMath\__num($modulus, 'bcpowmod', 3, 'modulus');
        if (!__bc(13, $num)[2]) {
            throw new ValueError('bcpowmod(): Argument #1 ($num) cannot have a fractional part');
        }
        $ei = __bc(13, $exponent);
        if (!$ei[2]) {
            throw new ValueError('bcpowmod(): Argument #2 ($exponent) cannot have a fractional part');
        }
        if ($ei[4]) {
            throw new ValueError('bcpowmod(): Argument #2 ($exponent) must be greater than or equal to 0');
        }
        $mi = __bc(13, $modulus);
        if (!$mi[2]) {
            throw new ValueError('bcpowmod(): Argument #3 ($modulus) cannot have a fractional part');
        }
        if ($mi[3]) {
            throw new DivisionByZeroError('Modulo by zero');
        }
        return __bc(12, $num, $exponent, $scale, 0, $modulus);
    }

    function bcsqrt(string $num, ?int $scale = null): string
    {
        $scale = \BcMath\__scale($scale, 'bcsqrt', 2);
        $r = __bc(7, \BcMath\__num($num, 'bcsqrt', 1, 'num'), '0', $scale);
        if ($r === false) {
            throw new ValueError('bcsqrt(): Argument #1 ($num) must be greater than or equal to 0');
        }
        return $r;
    }

    function bccomp(string $num1, string $num2, ?int $scale = null): int
    {
        $scale = \BcMath\__scale($scale, 'bccomp', 3);
        return __bc(8, \BcMath\__num($num1, 'bccomp', 1, 'num1'), \BcMath\__num($num2, 'bccomp', 2, 'num2'), $scale);
    }

    function bcfloor(string $num): string
    {
        return __bc(10, \BcMath\__num($num, 'bcfloor', 1, 'num'));
    }

    function bcceil(string $num): string
    {
        return __bc(11, \BcMath\__num($num, 'bcceil', 1, 'num'));
    }

    function bcround(string $num, int $precision = 0, RoundingMode $mode = RoundingMode::HalfAwayFromZero): string
    {
        return __bc(9, \BcMath\__num($num, 'bcround', 1, 'num'), '0', \BcMath\__mode($mode), $precision);
    }
}
