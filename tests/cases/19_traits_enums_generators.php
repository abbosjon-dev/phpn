<?php
// ===== TRAITS =====
trait Greets
{
    public string $lang = 'en';
    public function hello(): string { return static::PREFIX . " hello, I am " . $this->name() . " (" . __CLASS__ . "/" . self::class . ")"; }
    abstract public function name(): string;
    public static function create(...$a): static { return new static(...$a); }
}
trait Counts
{
    private static int $tally = 0;
    public function increment(): int { return ++self::$tally; }
    public function hello(): string { return "Counts::hello"; }
}
trait Log { protected array $log = []; public function write(string $s): static { $this->log[] = strtoupper($s); return $this; } public function logs(): string { return implode(',', $this->log); } }
trait Composite { use Log, Counts { Counts::hello as countsHello; } }

class Person
{
    use Greets, Composite {
        Greets::hello insteadof Composite;
        increment as protected innerIncrement;
        logs as public allLogs;
    }
    const PREFIX = 'Person:';
    public function __construct(private string $n) {}
    public function name(): string { return $this->n; }
    public function tick(): int { return $this->innerIncrement(); }
}
class Robot { use Greets, Counts { Greets::hello insteadof Counts; } const PREFIX = 'Robot:'; public function name(): string { return 'R2'; } }

$o = Person::create('Ali');
echo $o->hello(), "\n", $o->countsHello(), "\n", (new Robot)->hello(), "\n";
echo $o->tick(), $o->tick(), " ", (new Robot)->increment(), " ", $o->write('a')->write('b')->allLogs(), " ", $o->lang, "\n";
var_dump(method_exists($o, 'innerIncrement'), $o instanceof Person);
try { $o->innerIncrement(); } catch (Error $e) { echo $e->getMessage(), "\n"; }

// ===== ENUMS =====
interface Colored { public function color(): string; }
enum Suit: string implements Colored
{
    case Hearts = 'H';
    case Diamonds = 'D';
    case Clubs = 'C';
    case Spades = 'S';
    const Joker = self::Spades;

    public function color(): string
    {
        return match ($this) {
            self::Hearts, self::Diamonds => 'Red',
            self::Clubs, self::Spades => 'Black',
        };
    }
    public function symbol(): string { return ['H' => '♥', 'D' => '♦', 'C' => '♣', 'S' => '♠'][$this->value]; }
    public static function reds(): array { return array_values(array_filter(self::cases(), fn($m) => $m->color() === 'Red')); }
}
enum Status { case Active; case Blocked; public function label(): string { return ucfirst(strtolower($this->name)); } }
enum Level: int { case Low = 1; case Medium = 5; case High = 10; }

var_dump(Suit::Hearts, Suit::from('S'), Suit::tryFrom('X'), Suit::Joker === Suit::Spades, Suit::Hearts instanceof Colored, Suit::Hearts instanceof BackedEnum, Status::Active instanceof BackedEnum, Status::Active instanceof UnitEnum);
echo Suit::Diamonds->name, "=", Suit::Diamonds->value, " ", Suit::Diamonds->color(), " ", Suit::Diamonds->symbol(), " ", count(Suit::cases()), " ", implode(",", array_map(fn($m) => $m->name, Suit::reds())), "\n";
echo Status::Blocked->label(), " ", json_encode(['m' => Suit::Hearts, 'd' => Level::Medium, 'list' => Level::cases()]), " ", Level::from("5")->name, " ", Level::tryFrom(7) === null ? 'null' : 'found', "\n";
print_r(Suit::Clubs); echo "\n"; print_r(Status::Active); echo "\n";
var_dump(Status::cases());
$h = Status::Active;
echo match ($h) { Status::Active => "active!", Status::Blocked => "blocked" }, " ", $h === Status::Active ? 'equal' : 'not equal', " ", $h == Status::Blocked ? 'equal' : 'not equal', "\n";
foreach ([fn() => Suit::from('Z'), fn() => Level::from(3), function () { $h = Status::Active; $h->name = 'x'; }, fn() => clone Status::Active, fn() => json_encode(Status::Active, JSON_THROW_ON_ERROR)] as $f) {
    try { $f(); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
}

// ===== GENERATORS =====
function numbers(int $n) { for ($i = 1; $i <= $n; $i++) { yield $i; } return "done($n)"; }
$g = numbers(3);
foreach ($g as $k => $v) echo "$k:$v ";
echo $g->getReturn(), "\n";

function fib() { [$a, $b] = [0, 1]; while (true) { yield $a; [$a, $b] = [$b, $a + $b]; } }
foreach (fib() as $i => $f) { if ($i >= 15) break; echo $f, " "; }
echo "\n";

function keyed() { yield 'a' => 1; yield 'b' => 2; yield 10 => 'x'; yield 'y'; yield 'z'; }
echo json_encode(iterator_to_array_gen(keyed())), "\n";
function iterator_to_array_gen($g) { $r = []; foreach ($g as $k => $v) $r[$k] = $v; return $r; }

function dialog() {
    echo "[started] ";
    $x = yield 'question1';
    echo "[answer: $x] ";
    $y = yield 'question2';
    echo "[answer: $y] ";
    return $x . '+' . $y;
}
$s = dialog();
echo $s->current(), " ";
echo $s->send('A'), " ";
$s->send('B');
var_dump($s->valid());
echo $s->getReturn(), "\n";

function inner() { yield 1; yield 2; return 3; }
function outer() { $r = yield from inner(); yield $r; yield from [10 => 'a', 11 => 'b']; yield from new ArrayIterLike(['p', 'q']); }
class ArrayIterLike implements IteratorAggregate { public function __construct(private array $a) {} public function getIterator(): Iterator { return (function () { yield from $this->a; })(); } }
foreach (outer() as $k => $v) echo "$k=$v ";
echo "\n";

function failing() { try { yield 1; yield 2; } catch (Exception $e) { echo "[caught inside: ", $e->getMessage(), "] "; yield 99; } finally { echo "[finally] "; } }
$x = failing();
echo $x->current(), " ", $x->throw(new Exception("from outside")), " ";
$x->next();
var_dump($x->valid());
function thrower() { yield 1; throw new RuntimeException("from inside generator"); }
try { foreach (thrower() as $v) echo "v=$v "; } catch (RuntimeException $e) { echo "caught: ", $e->getMessage(), "\n"; }

class ItemList implements IteratorAggregate
{
    private array $items = [];
    public function add(string ...$x): static { array_push($this->items, ...$x); return $this; }
    public function getIterator(): Generator { foreach ($this->items as $i => $it) yield "#$i" => strtoupper($it); }
    public function evens(): Generator { foreach ($this as $k => $v) if (substr($k, 1) % 2 == 0) yield $k => $v; }
}
$r = (new ItemList)->add('apple', 'pear', 'grape', 'cherry');
foreach ($r as $k => $v) echo "$k=$v ";
echo "| ", json_encode(iterator_to_array_gen($r->evens())), "\n";

$square = function (iterable $it) { foreach ($it as $v) yield $v * $v; };
$even = fn(iterable $it) => (function () use ($it) { foreach ($it as $v) if ($v % 2 == 0) yield $v; })();
echo implode(",", iterator_to_array_gen($square($even(numbers(10))))), "\n";

$gen = numbers(2);
foreach ($gen as $v) {}
try { foreach ($gen as $v) {} } catch (Exception $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
var_dump($gen instanceof Traversable, $gen instanceof Iterator, get_class(numbers(1)));

// large generator (with memory and GC)
function big() { for ($i = 0; $i < 300000; $i++) yield $i => str_repeat('x', 50) . $i; }
$sum = 0; foreach (big() as $k => $v) { $sum += strlen($v); }
echo $sum, "\n";
$gens = []; for ($i = 0; $i < 200; $i++) { $gens[] = numbers($i); }
$t = 0; foreach ($gens as $gg) foreach ($gg as $v) $t += $v;
echo $t, "\n";
