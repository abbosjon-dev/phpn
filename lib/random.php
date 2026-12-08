<?php
// ext/random (PHP 8.2+): Random\Randomizer and its engines. The engines' state and the algorithms are in C
// (runtime/mod_random.c), so a seeded engine gives the numbers PHP gives. Module 'random' in src/Driver.php.

namespace Random\Engine
{
    final class Mt19937 implements \Random\Engine
    {
        /** state (runtime/mod_random.c): [1, mode, count, 624 words] */
        private array $s = [];

        public function __construct(int|null $seed = null, int $mode = MT_RAND_MT19937)
        {
            if ($mode !== MT_RAND_MT19937 && $mode !== MT_RAND_PHP) {
                throw new \ValueError('Random\\Engine\\Mt19937::__construct(): Argument #2 ($mode) must be either MT_RAND_MT19937 or MT_RAND_PHP');
            }
            \__rnd_seed($this, $seed ?? random_int(PHP_INT_MIN, PHP_INT_MAX), $mode);
        }

        public function generate(): string
        {
            return \__rnd_generate($this);
        }

        public function __serialize(): array
        {
            return [[], \Random\__states($this->s)];
        }

        public function __unserialize(array $data): void
        {
            $st = $data[1] ?? null;
            if (count($data) !== 2 || !is_array($data[0] ?? null) || !is_array($st) || count($st) !== 626
                || !is_int($st[624] ?? null) || $st[624] > 624 || !in_array($st[625] ?? null, [0, 1], true)) {
                throw new \Exception('Invalid serialization data for Random\\Engine\\Mt19937 object');
            }
            $s = [1, $st[625], $st[624]];
            for ($i = 0; $i < 624; $i++) {
                $s[] = \Random\__hex_word($st[$i] ?? null, 4, 'Mt19937');
            }
            $this->s = $s;
        }

        public function __debugInfo(): array
        {
            return ['__states' => \Random\__states($this->s)];
        }
    }

    final class PcgOneseq128XslRr64 implements \Random\Engine
    {
        /** state: [2, hi, lo] */
        private array $s = [];

        public function __construct(string|int|null $seed = null)
        {
            if (is_string($seed) && strlen($seed) !== 16) {
                throw new \ValueError('Random\\Engine\\PcgOneseq128XslRr64::__construct(): Argument #1 ($seed) must be a 16 byte (128 bit) string');
            }
            \__rnd_seed($this, $seed, 0);
        }

        public function generate(): string
        {
            return \__rnd_generate($this);
        }

        public function jump(int $advance): void
        {
            if ($advance < 0) {
                throw new \ValueError('Random\\Engine\\PcgOneseq128XslRr64::jump(): Argument #1 ($advance) must be greater than or equal to 0');
            }
            \__rnd_jump($this, 0, $advance);
        }

        public function __serialize(): array
        {
            return [[], \Random\__states($this->s)];
        }

        public function __unserialize(array $data): void
        {
            $st = $data[1] ?? null;
            if (count($data) !== 2 || !is_array($data[0] ?? null) || !is_array($st) || count($st) !== 2) {
                throw new \Exception('Invalid serialization data for Random\\Engine\\PcgOneseq128XslRr64 object');
            }
            $this->s = [2, \Random\__hex_word($st[0] ?? null, 8, 'PcgOneseq128XslRr64'), \Random\__hex_word($st[1] ?? null, 8, 'PcgOneseq128XslRr64')];
        }

        public function __debugInfo(): array
        {
            return ['__states' => \Random\__states($this->s)];
        }
    }

    final class Xoshiro256StarStar implements \Random\Engine
    {
        /** state: [3, s0, s1, s2, s3] */
        private array $s = [];

        public function __construct(string|int|null $seed = null)
        {
            if (is_string($seed)) {
                if (strlen($seed) !== 32) {
                    throw new \ValueError('Random\\Engine\\Xoshiro256StarStar::__construct(): Argument #1 ($seed) must be a 32 byte (256 bit) string');
                }
                if ($seed === str_repeat("\0", 32)) {
                    throw new \ValueError('Random\\Engine\\Xoshiro256StarStar::__construct(): Argument #1 ($seed) must not consist entirely of NUL bytes');
                }
            }
            \__rnd_seed($this, $seed, 0);
        }

        public function generate(): string
        {
            return \__rnd_generate($this);
        }

        public function jump(): void
        {
            \__rnd_jump($this, 1, 0);
        }

        public function jumpLong(): void
        {
            \__rnd_jump($this, 2, 0);
        }

        public function __serialize(): array
        {
            return [[], \Random\__states($this->s)];
        }

        public function __unserialize(array $data): void
        {
            $st = $data[1] ?? null;
            if (count($data) !== 2 || !is_array($data[0] ?? null) || !is_array($st) || count($st) !== 4) {
                throw new \Exception('Invalid serialization data for Random\\Engine\\Xoshiro256StarStar object');
            }
            $s = [3];
            for ($i = 0; $i < 4; $i++) {
                $s[] = \Random\__hex_word($st[$i] ?? null, 8, 'Xoshiro256StarStar');
            }
            if ($s[1] === 0 && $s[2] === 0 && $s[3] === 0 && $s[4] === 0) {
                throw new \Exception('Invalid serialization data for Random\\Engine\\Xoshiro256StarStar object');
            }
            $this->s = $s;
        }

        public function __debugInfo(): array
        {
            return ['__states' => \Random\__states($this->s)];
        }
    }

    final class Secure implements \Random\CryptoSafeEngine
    {
        public function generate(): string
        {
            return random_bytes(8);
        }

        public function __serialize(): array
        {
            throw new \Exception("Serialization of 'Random\\Engine\\Secure' is not allowed");
        }
    }
}

namespace Random
{
    interface Engine
    {
        public function generate(): string;
    }

    interface CryptoSafeEngine extends Engine
    {
    }

    class RandomError extends \Error
    {
    }

    class BrokenRandomEngineError extends RandomError
    {
    }

    class RandomException extends \Exception
    {
    }

    enum IntervalBoundary
    {
        case ClosedOpen;
        case ClosedClosed;
        case OpenClosed;
        case OpenOpen;
    }

    /** the state words of an engine as PHP serializes them: little-endian hex (Mt19937: 32-bit words, count, mode) */
    function __states(array $s): array
    {
        $out = [];
        if ($s[0] === 1) {
            for ($i = 3; $i < 627; $i++) {
                $out[] = bin2hex(pack('V', $s[$i]));
            }
            $out[] = $s[2];
            $out[] = $s[1];
            return $out;
        }
        for ($i = 1, $n = count($s); $i < $n; $i++) {
            $out[] = bin2hex(pack('P', $s[$i]));
        }
        return $out;
    }

    function __hex_word(mixed $h, int $bytes, string $cls): int
    {
        if (!is_string($h) || strlen($h) !== 2 * $bytes || !ctype_xdigit($h)) {
            throw new \Exception("Invalid serialization data for Random\\Engine\\$cls object");
        }
        return unpack($bytes === 4 ? 'V' : 'P', hex2bin($h))[1];
    }

    final class Randomizer
    {
        public readonly Engine $engine;

        public function __construct(?Engine $engine = null)
        {
            $this->engine = $engine ?? new Engine\Secure();
        }

        public function nextInt(): int
        {
            return \__rnd($this->engine, 1);
        }

        public function getInt(int $min, int $max): int
        {
            if ($max < $min) {
                throw new \ValueError('Random\\Randomizer::getInt(): Argument #2 ($max) must be greater than or equal to argument #1 ($min)');
            }
            return \__rnd($this->engine, 2, $min, $max);
        }

        public function nextFloat(): float
        {
            return \__rnd($this->engine, 3);
        }

        public function getFloat(float $min, float $max, IntervalBoundary $boundary = IntervalBoundary::ClosedOpen): float
        {
            if (!is_finite($min)) {
                throw new \ValueError('Random\\Randomizer::getFloat(): Argument #1 ($min) must be finite');
            }
            if (!is_finite($max)) {
                throw new \ValueError('Random\\Randomizer::getFloat(): Argument #2 ($max) must be finite');
            }
            if ($boundary === IntervalBoundary::ClosedClosed) {
                if ($max < $min) {
                    throw new \ValueError('Random\\Randomizer::getFloat(): Argument #2 ($max) must be greater than or equal to argument #1 ($min)');
                }
            } elseif ($max <= $min) {
                throw new \ValueError('Random\\Randomizer::getFloat(): Argument #2 ($max) must be greater than argument #1 ($min)');
            }
            $mode = match ($boundary) {
                IntervalBoundary::ClosedOpen => 0,
                IntervalBoundary::ClosedClosed => 1,
                IntervalBoundary::OpenClosed => 2,
                IntervalBoundary::OpenOpen => 3,
            };
            $r = \__rnd($this->engine, 4, $min, $max, $mode);
            if (is_nan($r) && $mode === 3) {
                throw new \ValueError('The given interval is empty, there are no floats between argument #1 ($min) and argument #2 ($max)');
            }
            return $r;
        }

        public function getBytes(int $length): string
        {
            if ($length < 1) {
                throw new \ValueError('Random\\Randomizer::getBytes(): Argument #1 ($length) must be greater than 0');
            }
            return \__rnd($this->engine, 5, $length);
        }

        public function shuffleArray(array $array): array
        {
            return \__rnd($this->engine, 6, $array);
        }

        public function shuffleBytes(string $bytes): string
        {
            return \__rnd($this->engine, 7, $bytes);
        }

        public function pickArrayKeys(array $array, int $num): array
        {
            if ($array === []) {
                throw new \ValueError('Random\\Randomizer::pickArrayKeys(): Argument #1 ($array) must not be empty');
            }
            if ($num !== 1 && ($num <= 0 || $num > count($array))) {
                throw new \ValueError('Random\\Randomizer::pickArrayKeys(): Argument #2 ($num) must be between 1 and the number of elements in argument #1 ($array)');
            }
            return \__rnd($this->engine, 8, $array, $num);
        }

        public function getBytesFromString(string $string, int $length): string
        {
            if ($string === '') {
                throw new \ValueError('Random\\Randomizer::getBytesFromString(): Argument #1 ($string) must not be empty');
            }
            if ($length < 1) {
                throw new \ValueError('Random\\Randomizer::getBytesFromString(): Argument #2 ($length) must be greater than 0');
            }
            return \__rnd($this->engine, 9, $string, $length);
        }

        public function __serialize(): array
        {
            return [['engine' => $this->engine]];
        }

        public function __unserialize(array $data): void
        {
            if (count($data) !== 1 || !is_array($data[0] ?? null) || !(($data[0]['engine'] ?? null) instanceof Engine)) {
                throw new \Exception('Invalid serialization data for Random\\Randomizer object');
            }
            $this->engine = $data[0]['engine'];
        }
    }
}
