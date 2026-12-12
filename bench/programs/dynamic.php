<?php
// closures bound to objects, instanceof, magic __get/__set, __call, dynamic and stdClass properties
interface Visitor
{
}

class Model
{
    private array $attrs = [];

    public function __get(string $name): mixed
    {
        return $this->attrs[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->attrs[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->attrs[$name]);
    }

    public function __call(string $name, array $args): mixed
    {
        return $name . count($args);
    }
}

class Counter implements Visitor
{
    private int $n = 0;

    public function adder(): Closure
    {
        return function (int $k): int {
            $this->n += $k;
            return $this->n;
        };
    }
}

class Sub extends Counter
{
}

$m = new Model();
$m->id = 1;
$m->name = 'abc';
$c = new Sub();
$add = $c->adder();
$peek = Closure::bind(fn () => $this->n, $c, Counter::class);
$arrow = fn (int $x) => $x + $m->id;
$objs = [$c, $m, new Counter(), new stdClass()];
$acc = 0;
$len = 0;
for ($i = 0; $i < 1500000; $i++) {
    $acc += $add($i & 3);                  // closure bound to $this
    $acc += $arrow($i & 1);                // arrow fn capturing an object
    $m->id = $i;                           // __set
    $acc += $m->id;                        // __get
    $o = $objs[$i & 3];
    if ($o instanceof Visitor) {           // instanceof interface
        $acc++;
    }
    if ($o instanceof Counter) {
        $acc += 2;
    }
    if ($i % 64 === 0) {
        $len += strlen($m->doThing($i)); // __call
        $acc += $peek();
    }
    $acc &= 0xfffffff;
}
echo "dynamic: acc=$acc len=$len isset=" . (int)isset($m->name) . "\n";
