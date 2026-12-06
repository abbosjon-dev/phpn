<?php
// Testing helpers for `phpn test` (Pest-style, no reflection needed):
//
//   test('adds numbers', function () {
//       expect(1 + 1)->toBe(2);
//       expect([1, 2, 3])->toHaveCount(3)->toContain(2);
//       expect(fn () => intdiv(1, 0))->toThrow(DivisionByZeroError::class);
//   });
//
//   // server tests: Site::$testing is switched on automatically, require the entry file once
//   require __DIR__ . '/../server.php';
//   test('lists tasks', function () {
//       expect(get('/api/tasks'))->toHaveStatus(200)->toHaveJson(['data' => []]);
//   });
//
// Each test prints one line ("  ✓ name" / "  ✗ name" + reason); `phpn test` counts them.

namespace Phpn\Test;

final class Failure extends \Exception
{
}

final class Runner
{
    public static int $passed = 0;
    public static int $failed = 0;
    /** @var list<callable> */
    public static array $before = [];
}

final class Expectation
{
    private bool $negate = false;

    public function __construct(public mixed $value)
    {
    }

    /** the next assertion is negated: expect(1)->not()->toBe(2) */
    public function not(): Expectation
    {
        $e = new Expectation($this->value);
        $e->negate = true;
        return $e;
    }

    private function check(bool $ok, string $what): Expectation
    {
        if ($ok === $this->negate) {
            throw new Failure('expected ' . show($this->value) . ($this->negate ? ' not ' : ' ') . $what);
        }
        return $this->negate ? new Expectation($this->value) : $this;
    }

    public function toBe(mixed $v): Expectation
    {
        return $this->check($this->value === $v, 'to be ' . show($v));
    }

    public function toEqual(mixed $v): Expectation
    {
        return $this->check($this->value == $v, 'to equal ' . show($v));
    }

    public function toBeTrue(): Expectation
    {
        return $this->check($this->value === true, 'to be true');
    }

    public function toBeFalse(): Expectation
    {
        return $this->check($this->value === false, 'to be false');
    }

    public function toBeNull(): Expectation
    {
        return $this->check($this->value === null, 'to be null');
    }

    public function toBeEmpty(): Expectation
    {
        return $this->check($this->value instanceof \Countable ? count($this->value) === 0 : empty($this->value), 'to be empty');
    }

    public function toBeGreaterThan(int|float $v): Expectation
    {
        return $this->check($this->value > $v, "to be greater than $v");
    }

    public function toBeLessThan(int|float $v): Expectation
    {
        return $this->check($this->value < $v, "to be less than $v");
    }

    public function toBeInstanceOf(string $class): Expectation
    {
        return $this->check($this->value instanceof $class, "to be an instance of $class");
    }

    public function toHaveCount(int $n): Expectation
    {
        return $this->check((is_array($this->value) || $this->value instanceof \Countable) && count($this->value) === $n, "to have $n items");
    }

    public function toContain(mixed $v): Expectation
    {
        $ok = is_array($this->value) ? in_array($v, $this->value, true)
            : ($this->value instanceof \Traversable ? in_array($v, iterator_to_array($this->value, false), true)
            : (is_string($this->value) && is_string($v) && str_contains($this->value, $v)));
        return $this->check($ok, 'to contain ' . show($v));
    }

    public function toHaveKey(string|int $k): Expectation
    {
        return $this->check(is_array($this->value) && array_key_exists($k, $this->value), 'to have key ' . show($k));
    }

    public function toMatch(string $regex): Expectation
    {
        return $this->check(is_string($this->value) && preg_match($regex, $this->value) === 1, "to match $regex");
    }

    /** expect(fn () => ...)->toThrow(SomeError::class, 'part of the message') */
    public function toThrow(string $class = \Throwable::class, string $message = ''): Expectation
    {
        $thrown = null;
        try {
            ($this->value)();
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $ok = $thrown instanceof $class && ($message === '' || str_contains($thrown->getMessage(), $message));
        if ($ok === $this->negate) {
            throw new Failure('expected callable' . ($this->negate ? ' not' : '') . " to throw $class"
                . ($message !== '' ? " ('$message')" : '')
                . ($thrown !== null ? ', got ' . get_class($thrown) . ': ' . $thrown->getMessage() : ', nothing was thrown'));
        }
        return $this;
    }

    /** HTTP response status (Phpn\Http\Response) */
    public function toHaveStatus(int $status): Expectation
    {
        $r = $this->value;
        if (($r->status === $status) === $this->negate) {
            throw new Failure("expected status $status, got {$r->status}: " . rtrim($r->body));
        }
        return $this;
    }

    /** the response JSON (or an array) contains this subset */
    public function toHaveJson(array $subset): Expectation
    {
        $data = is_array($this->value) ? $this->value : json_decode($this->value->body, true);
        $ok = is_array($data) && subset($subset, $data);
        if ($ok === $this->negate) {
            throw new Failure('expected JSON ' . ($this->negate ? 'not ' : '') . 'to contain ' . json_encode($subset)
                . ', got ' . (is_array($data) ? json_encode($data) : show($data)));
        }
        return $this;
    }
}

function subset(array $want, array $have): bool
{
    foreach ($want as $k => $v) {
        if (!array_key_exists($k, $have)) {
            return false;
        }
        if (is_array($v) ? !(is_array($have[$k]) && subset($v, $have[$k])) : $have[$k] !== $v) {
            return false;
        }
    }
    return true;
}

function show(mixed $v): string
{
    if (is_string($v)) {
        return '"' . (strlen($v) > 80 ? substr($v, 0, 77) . '...' : $v) . '"';
    }
    if (is_object($v)) {
        return get_class($v);
    }
    if ($v === null) {
        return 'null';
    }
    if (is_bool($v)) {
        return $v ? 'true' : 'false';
    }
    if (is_array($v)) {
        $j = (string)json_encode($v);
        return strlen($j) > 80 ? substr($j, 0, 77) . '...' : $j;
    }
    return (string)$v;
}
