<?php
// Language and library features that Composer packages commonly rely on

// string offset writes
$s = 'hello';
$s[0] = 'J';
$s[-1] = 'y';
echo $s, "\n";
$s[7] = '!';
var_dump($s);
$copy = $s;
$copy[1] = 'E';
echo $s, ' ', $copy, "\n";
$bytes = str_repeat("\xff", 4);
$bytes[2] = chr(ord($bytes[2]) & 0x0f | 0x40);
echo bin2hex($bytes), "\n";
$arr = ['k' => 'abc'];
$arr['k'][2] = 'D';
echo $arr['k'], "\n";
try {
    $s[0] = '';
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}

// ArrayAccess on $this
class Bag implements ArrayAccess, Countable, IteratorAggregate
{
    private array $items = [];

    public function offsetExists(mixed $o): bool { return isset($this->items[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->items[$o] ?? null; }
    public function offsetSet(mixed $o, mixed $v): void
    {
        if ($o === null) {
            $this->items[] = $v;
        } else {
            $this->items[$o] = $v;
        }
    }
    public function offsetUnset(mixed $o): void { unset($this->items[$o]); }
    public function count(): int { return count($this->items); }
    public function getIterator(): Iterator { return new ArrayIterator($this->items); }

    public function fill(): static
    {
        $this[] = 'a';
        $this['k'] = 'b';
        $this[] = 'c';
        unset($this[0]);
        return $this;
    }
}
$bag = (new Bag())->fill();
foreach ($bag as $k => $v) {
    echo "$k=$v ";
}
echo count($bag), isset($bag['k']) ? ' has k' : '', "\n";

// a constructor may narrow visibility (named constructors)
final class Problem extends RuntimeException
{
    private function __construct(string $m)
    {
        parent::__construct($m);
    }

    public static function because(string $why): self
    {
        return new self("problem: $why");
    }
}
echo Problem::because('x')->getMessage(), "\n";

// assert() (production mode) and extension_loaded()
var_dump(assert(1 + 1 === 2));
var_dump(extension_loaded('json'), extension_loaded('mbstring'));

// SPL
$it = new ArrayIterator(['b' => 2, 'a' => 1, 'c' => 3]);
$it->ksort();
echo implode(',', array_keys(iterator_to_array($it))), ' ', count($it), "\n";
$it['d'] = 4;
echo json_encode($it->getArrayCopy()), "\n";
$ao = new ArrayObject([3, 1, 2]);
$ao[] = 0;
echo count($ao), ' ', implode(',', iterator_to_array($ao)), "\n";
foreach (new EmptyIterator() as $x) {
    echo "never\n";
}
foreach (new IteratorIterator(new ArrayObject(['x' => 1])) as $k => $v) {
    echo "$k:$v\n";
}
$store = new SplObjectStorage();
$o1 = new stdClass();
$o2 = new stdClass();
$store->attach($o1, 'one');
$store[$o2] = 'two';
$store->attach($o1, 'uno');
echo count($store), ' ', $store[$o1], ' ', $store->contains($o2) ? 'yes' : 'no', "\n";
$store->detach($o2);
echo count($store), "\n";

// Reflection subset
interface Shape {}
abstract class Base implements Shape {}
final class Circle extends Base
{
    public float $r = 1.0;
    private string $secret = 's';

    public function __construct(float $r = 1.0)
    {
        $this->r = $r;
    }
}
$rc = new ReflectionClass(Circle::class);
var_dump($rc->getShortName(), $rc->implementsInterface(Shape::class), $rc->isSubclassOf(Base::class), $rc->getParentClass()->getName());
echo $rc->newInstance(2.5)->r, ' ', $rc->newInstanceArgs([4.0])->r, "\n";
$c = new Circle(3.0);
var_dump((new ReflectionProperty($c, 'r'))->isPublic(), (new ReflectionProperty($c, 'secret'))->isPublic());
try {
    new ReflectionClass('NoSuchClass');
} catch (ReflectionException $e) {
    echo $e->getMessage(), "\n";
}
var_dump(new ArrayObject() instanceof Countable, interface_exists('Serializable'));
