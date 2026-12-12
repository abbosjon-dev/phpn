<?php
// method calls: instance, static, private, final, interface, via $this, parent::, abstract template method
interface Op
{
    public function apply(int $a): int;
}

abstract class BaseOp implements Op
{
    abstract protected function step(int $a): int;

    public function run(int $a): int
    {
        return $this->step($a) + $this->tail($a);   // via $this: protected abstract + private
    }

    private function tail(int $a): int
    {
        return $a & 3;
    }

    public static function twice(int $a): int
    {
        return $a * 2;
    }
}

final class Add extends BaseOp
{
    public function __construct(private int $k)
    {
    }

    public function apply(int $a): int
    {
        return $a + $this->k;
    }

    protected function step(int $a): int
    {
        return $this->apply($a) - 1;
    }
}

class Mul extends BaseOp
{
    public function apply(int $a): int
    {
        return ($a * 3) & 0xffff;
    }

    protected function step(int $a): int
    {
        return static::twice($a) & 0xff;
    }

    final public function sealed(int $a): int
    {
        return $a ^ 5;
    }
}

class Mul2 extends Mul
{
    public function apply(int $a): int
    {
        return parent::apply($a) + 1;
    }
}

class Plain
{
    private int $calls = 0;

    public function inc(int $a): int
    {
        $this->calls++;
        return $this->helper($a);
    }

    private function helper(int $a): int
    {
        return $a + 1;
    }

    public function calls(): int
    {
        return $this->calls;
    }
}

$ops = [new Add(3), new Mul(), new Mul2(), new Add(7)];
$add = new Add(1);
$mul = new Mul();
$plain = new Plain();
$acc = 0;
for ($i = 0; $i < 2000000; $i++) {
    $acc = ($acc + $ops[$i & 3]->apply($i)) & 0xffffff;   // interface, polymorphic
    $acc += $add->apply($i & 15);                         // final class, monomorphic
    $acc += $mul->sealed($i & 7);                          // final method
    $acc += $plain->inc($i & 31);                          // plain class + private via $this
    $acc += BaseOp::twice($i & 3);                         // static
    $acc += $ops[$i & 1]->run($i & 63);                    // template method through $this
    $acc &= 0xffffff;
}
echo "calls: acc=$acc plain=" . $plain->calls() . "\n";
