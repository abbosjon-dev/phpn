<?php
// PHP 8.6: readonly property defaults, __debugInfo() on enums, #[\Override] on class constants, writing properties
// of objects held in constants, clamp(), the SortDirection enum.
// Expected output: produced with PHP 8.6.

interface Rule
{
    public string $className { get; }
}

final class RuleA implements Rule
{
    public readonly string $className = 'Parser';
}

final readonly class RuleB implements Rule
{
    public string $className = 'Lexer';
    public array $steps = ['a', 'b'];

    public function __construct()
    {
        try {
            $this->className = 'Other';
        } catch (Error $e) {
            echo $e->getMessage(), "\n";
        }
    }
}

echo (new RuleA())->className, ' ', (new RuleB())->className, "\n";

final class Counter
{
    public readonly int $value = 1;

    public function __clone()
    {
        $this->value++;
    }

    public function withValue(int $v): static
    {
        return clone($this, ['value' => $v]);
    }
}

$c = new Counter();
echo $c->value, ' ', (clone $c)->value, ' ', $c->withValue(7)->value, "\n";
try {
    $c->value = 3;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    unset($c->value);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

abstract class ParentRule
{
    public readonly int $priority = 1;
}

final class ChildRule extends ParentRule
{
    public readonly int $priority = 2;
}

final class SameRule extends ParentRule {}

var_dump(new ChildRule()->priority, new SameRule()->priority);

// __debugInfo() on enums
enum Suit: string
{
    case Hearts = 'H';
    case Spades = 'S';

    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'red' => $this === self::Hearts];
    }
}

enum Plain
{
    case One;
}

var_dump(Suit::Hearts);
var_dump(Plain::One);
print_r(Suit::Spades);
echo "\n";
var_dump([Suit::Spades]);

// #[\Override] on constants
interface HasVersion
{
    const VERSION = 1;
}

class P
{
    const A = 1;
}

class Q extends P implements HasVersion
{
    #[\Override]
    const A = 2;
    #[\Override]
    const VERSION = 2;
}

echo Q::A, Q::VERSION, "\n";

// properties of objects in constants
const OBJ = new stdClass();
OBJ->prop = 123;
OBJ->counter = 0;
OBJ->counter++;
OBJ->str = 'hello';
OBJ->str .= ' world';
OBJ->arr = [];
OBJ->arr[] = 42;
OBJ->inner = new stdClass();
OBJ->inner->value = 999;
var_dump(OBJ->prop, OBJ->counter, OBJ->str, OBJ->arr, OBJ->inner->value, isset(OBJ->nope));
unset(OBJ->prop);
var_dump(isset(OBJ->prop));
const OBJS = [new stdClass()];
OBJS[0]->prop = 42;
var_dump(OBJS[0]->prop);

// clamp()
echo clamp(5, 1, 3), clamp(0, 1, 3), clamp(2, min: 1, max: 3), "\n";
var_dump(clamp(2.5, 1, 3), clamp(0, 1.3, 3.4), clamp('a', 'c', 'g'), clamp('d', 'c', 'g'), clamp(M_PI, -INF, INF));
var_dump(is_nan(clamp(NAN, 4, 6)));
foreach ([[4, 8, 6], [4, NAN, 6], [4, 6, NAN]] as [$v, $lo, $hi]) {
    try {
        clamp($v, $lo, $hi);
    } catch (ValueError $e) {
        echo $e->getMessage(), "\n";
    }
}

// SortDirection
function sortBy(array $a, SortDirection $dir): array
{
    usort($a, fn ($x, $y) => $dir === SortDirection::Ascending ? $x <=> $y : $y <=> $x);
    return $a;
}

echo implode(',', sortBy([3, 1, 2], SortDirection::Descending)), "\n";
var_dump(SortDirection::Ascending);
var_dump(SortDirection::cases());
var_dump(SortDirection::Ascending instanceof UnitEnum);
