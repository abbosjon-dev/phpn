<?php
// ReflectionMethod, Closure::bind() / bindTo() / call()

interface Tr
{
    public function trans(string $id, array $params = []): string;
}
abstract class Base implements Tr
{
    abstract protected function make(int &$x, string ...$rest): ?array;

    public static function hello(string $who = 'you'): string
    {
        return "hello $who";
    }
}
class Impl extends Base
{
    public function trans(string $id, array $params = []): string
    {
        return strtoupper($id);
    }

    protected function make(int &$x, string ...$rest): ?array
    {
        return null;
    }

    private function noType($a)
    {
    }
}
$m = new ReflectionMethod(Tr::class, 'trans');
var_dump($m->hasReturnType(), (string)$m->getReturnType(), $m->getName(), $m->class, $m->isAbstract(), $m->getNumberOfRequiredParameters());
$m = new ReflectionMethod('Impl::make');
var_dump($m->isProtected(), $m->isVariadic(), $m->getReturnType()->allowsNull(), $m->getReturnType()->getName(), $m->class);
foreach ($m->getParameters() as $p) {
    echo $p->getPosition(), ' ', $p->getName(), ' ', var_export($p->isPassedByReference(), true), ' ', var_export($p->isVariadic(), true), "\n";
}
$m = (new ReflectionClass(Impl::class))->getMethod('hello');
var_dump($m->isStatic(), $m->invoke(null, 'there'), $m->class);
var_dump((new ReflectionMethod(new Impl(), 'trans'))->invoke(new Impl(), 'abc'));
var_dump((new ReflectionMethod('Impl', 'noType'))->hasReturnType(), (new ReflectionMethod('Impl', 'noType'))->isPrivate());
try {
    new ReflectionMethod('Impl', 'missing');
} catch (ReflectionException $e) {
    echo $e->getMessage(), "\n";
}
$file = (new ReflectionMethod(Tr::class, 'trans'))->hasReturnType() ? __DIR__ . '/h14_a.inc' : __DIR__ . '/h14_b.inc';
var_dump(basename($file));

class BindCounter
{
    private int $count = 5;
    protected static string $label = 'counter';

    public function get(): int
    {
        return $this->count;
    }
}
$peek = function () {
    return $this->count;
};
$c = new BindCounter();
$bound = Closure::bind($peek, $c, BindCounter::class);
var_dump($bound());
var_dump($peek->bindTo($c, $c)());
var_dump($peek->call($c));
$inc = function (int $by) {
    $this->count += $by;
    return $this->count;
};
var_dump($inc->call($c, 10), $c->get());
try {
    $peek();
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$unbound = function () {
    return isset($this) ? 'bound' : 'unbound';
};
$plain = fn ($x) => $x * 2;
var_dump($plain(4));
var_dump(Closure::bind(fn () => 42, null, null)());
