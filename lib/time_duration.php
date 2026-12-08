<?php
// Time\Duration (PHP 8.6, ext/date): an exact span of time — whole seconds, nanoseconds and a sign — with
// arithmetic and comparison. Follows timelib's duration.c: at most 9_223_372_035 seconds; zero is never negative.
// Module 'duration' in src/Driver.php.

namespace Time;

class TimeException extends \Exception {}

// PHP declares it "final readonly class": its properties are readonly here, the class is not (it keeps a static cache)
final class Duration
{
    public readonly int $seconds;
    public readonly int $nanoseconds;
    public readonly bool $negative;

    private const MAX = 9223372035;

    /** PHP caches the last non-negative duration made by a from*() method and returns it again for equal values */
    private static ?Duration $cache = null;

    private function __construct()
    {
        throw new \Error('Cannot directly construct Time\\Duration, use Time\\Duration::from*() methods instead');
    }

    private static function make(int $seconds, int $nanoseconds, bool $negative): Duration
    {
        if ($seconds > self::MAX || $seconds < 0) {
            throw new TimeException('The maximum representable range is 9_223_372_035 seconds (roughly 292 years)');
        }
        $d = __new_without_ctor(Duration::class);
        $d->seconds = $seconds;
        $d->nanoseconds = $nanoseconds;
        $d->negative = $negative && ($seconds !== 0 || $nanoseconds !== 0);
        return $d;
    }

    private static function create(int $seconds, int $nanoseconds): Duration
    {
        $c = self::$cache;
        if ($c !== null && $c->seconds === $seconds && $c->nanoseconds === $nanoseconds) {
            return $c;
        }
        return self::$cache = self::make($seconds, $nanoseconds, false);
    }

    private static function unsigned(int $v, string $method, int $n, string $name): void
    {
        if ($v < 0) {
            throw new \ValueError("Time\\Duration::$method(): Argument #$n (\$$name) must be greater than or equal to 0");
        }
    }

    public function __unserialize(array $data): void
    {
        $s = $data['seconds'] ?? null;
        $ns = $data['nanoseconds'] ?? null;
        $neg = $data['negative'] ?? null;
        if (!is_int($s) || !is_int($ns) || !is_bool($neg) || $s < 0 || $ns < 0 || $ns >= 1000000000 || $s > self::MAX
            || ($neg && $s === 0 && $ns === 0)) {
            throw new \Exception('Invalid serialization data for Time\\Duration object');
        }
        $this->seconds = $s;
        $this->nanoseconds = $ns;
        $this->negative = $neg;
    }

    public static function fromSeconds(int $seconds, int $nanoseconds = 0): Duration
    {
        self::unsigned($seconds, 'fromSeconds', 1, 'seconds');
        self::unsigned($nanoseconds, 'fromSeconds', 2, 'nanoseconds');
        if ($nanoseconds >= 1000000000) {
            throw new \ValueError('Time\\Duration::fromSeconds(): Argument #2 ($nanoseconds) must be less than 1_000_000_000');
        }
        return self::create($seconds, $nanoseconds);
    }

    public static function fromNanoseconds(int $nanoseconds): Duration
    {
        self::unsigned($nanoseconds, 'fromNanoseconds', 1, 'nanoseconds');
        return self::create(intdiv($nanoseconds, 1000000000), $nanoseconds % 1000000000);
    }

    public static function fromMicroseconds(int $microseconds): Duration
    {
        self::unsigned($microseconds, 'fromMicroseconds', 1, 'microseconds');
        return self::create(intdiv($microseconds, 1000000), $microseconds % 1000000 * 1000);
    }

    public static function fromMilliseconds(int $milliseconds): Duration
    {
        self::unsigned($milliseconds, 'fromMilliseconds', 1, 'milliseconds');
        return self::create(intdiv($milliseconds, 1000), $milliseconds % 1000 * 1000000);
    }

    public static function fromMinutes(int $minutes): Duration
    {
        self::unsigned($minutes, 'fromMinutes', 1, 'minutes');
        return self::create($minutes > self::MAX ? -1 : $minutes * 60, 0);
    }

    public static function fromHours(int $hours): Duration
    {
        self::unsigned($hours, 'fromHours', 1, 'hours');
        return self::create($hours > self::MAX ? -1 : $hours * 3600, 0);
    }

    /** "PT1H30M": only the time part of an ISO 8601 duration (no years, months, weeks or days) */
    public static function fromIso8601DurationString(string $specification): Duration
    {
        if (str_contains($specification, '/')) {
            $parts = explode('/', $specification);
            $periods = array_filter($parts, fn ($p) => str_starts_with($p, 'P'));
            if ($periods === []) {
                throw new TimeException('The ISO 8601 duration string is missing the period (P) aspect');
            }
            throw new TimeException('The ISO 8601 duration string may only contain the period (P) aspect');
        }
        if (!preg_match('/^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $specification, $m)
            || $specification === 'P' || str_ends_with($specification, 'T')) {
            throw new TimeException('The ISO 8601 duration string could not be parsed');
        }
        if ((int)($m[1] ?? 0) > 0 || (int)($m[2] ?? 0) > 0 || (int)($m[3] ?? 0) > 0 || (int)($m[4] ?? 0) > 0) {
            throw new TimeException('The ISO 8601 duration string may only contain the time (T) aspect');
        }
        $s = (int)($m[5] ?? 0) * 3600 + (int)($m[6] ?? 0) * 60 + (int)($m[7] ?? 0);
        return self::make($s, 0, false);
    }

    public function negate(): Duration
    {
        return self::make($this->seconds, $this->nanoseconds, !$this->negative);
    }

    public function absolute(): Duration
    {
        return $this->negative ? self::create($this->seconds, $this->nanoseconds) : $this;
    }

    private static function absCompare(Duration $a, Duration $b): int
    {
        return [$a->seconds, $a->nanoseconds] <=> [$b->seconds, $b->nanoseconds];
    }

    private static function addAbs(Duration $a, Duration $b): Duration
    {
        $s = $a->seconds + $b->seconds;
        $ns = $a->nanoseconds + $b->nanoseconds;
        if ($ns >= 1000000000) {
            $s++;
            $ns -= 1000000000;
        }
        return self::make($s, $ns, $a->negative);
    }

    private static function subAbs(Duration $a, Duration $b): Duration
    {
        $s = $a->seconds - $b->seconds;
        $ns = $a->nanoseconds - $b->nanoseconds;
        if ($ns < 0) {
            $s--;
            $ns += 1000000000;
        }
        return self::make($s, $ns, $a->negative);
    }

    public function add(Duration $duration): Duration
    {
        if ($this->negative === $duration->negative) {
            return self::addAbs($this, $duration);
        }
        return match (self::absCompare($this, $duration)) {
            -1 => self::subAbs($duration, $this),
            0 => self::make(0, 0, false),
            default => self::subAbs($this, $duration),
        };
    }

    public function sub(Duration $duration): Duration
    {
        if ($this->negative !== $duration->negative) {
            return self::addAbs($this, $duration);
        }
        return match (self::absCompare($this, $duration)) {
            -1 => self::subAbs($duration, $this)->negate(),
            0 => self::make(0, 0, false),
            default => self::subAbs($this, $duration),
        };
    }

    public function multiplyBy(int $factor): Duration
    {
        self::unsigned($factor, 'multiplyBy', 1, 'factor');
        if ($factor === 0) {
            return self::make(0, 0, false);
        }
        if ($this->seconds > intdiv(PHP_INT_MAX, $factor)) {
            throw new TimeException('The maximum representable range is 9_223_372_035 seconds (roughly 292 years)');
        }
        $s = $this->seconds * $factor;
        $extra = $this->nanoseconds * intdiv($factor, 1000000000);
        $ns = $this->nanoseconds * ($factor % 1000000000);
        $extra += intdiv($ns, 1000000000);
        $ns %= 1000000000;
        if (PHP_INT_MAX - $extra < $s) {
            throw new TimeException('The maximum representable range is 9_223_372_035 seconds (roughly 292 years)');
        }
        return self::make($s + $extra, $ns, $this->negative);
    }

    public function divideBy(int $divisor): Duration
    {
        self::unsigned($divisor, 'divideBy', 1, 'divisor');
        if ($divisor === 0) {
            throw new \DivisionByZeroError('Division by zero');
        }
        $s = intdiv($this->seconds, $divisor);
        // the remainder in nanoseconds: < $divisor * 1e9, which fits in 64 bits for any $divisor up to ~9.2e9
        $rem = $this->seconds % $divisor;
        if ($rem <= intdiv(PHP_INT_MAX - $this->nanoseconds, 1000000000)) {
            $ns = intdiv($this->nanoseconds + $rem * 1000000000, $divisor);
        } else {
            $ns = (int)floor(($this->nanoseconds + $rem * 1e9) / $divisor);
        }
        return self::make($s, $ns, $this->negative);
    }

    public static function compare(Duration $a, Duration $b): int
    {
        if ($a->negative !== $b->negative) {
            return $a->negative ? -1 : 1;
        }
        return $a->negative ? self::absCompare($b, $a) : self::absCompare($a, $b);
    }
}
