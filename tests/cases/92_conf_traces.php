<?php
// debug_print_backtrace(), #[\SensitiveParameter] and generator frames in traces
function inner($a, #[\SensitiveParameter] $secret, $b) {
    debug_print_backtrace();
    return (new Exception('x'))->getTrace()[0]['args'];
}
function outer() { return inner(1, 'hunter2', [3]); }
$args = outer();
var_dump($args[1] instanceof SensitiveParameterValue, $args[1]->getValue());
var_dump($args[1]);
try { serialize($args[1]); } catch (Exception $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }

function gen($x) {
    yield 1;
    echo (new Exception())->getTraceAsString(), "\n";
    yield 2;
}
$g = gen('arg');
foreach ($g as $v) {
    echo $v, "\n";
}
function deleg() {
    yield from gen('d');
}
foreach (deleg() as $v) {
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class Marker { public function __construct(public string $v = '') {} }
var_dump(Attribute::TARGET_ALL, Attribute::IS_REPEATABLE, (new Attribute())->flags);
$r = new ReflectionClass(Marker::class);
var_dump($r->getAttributes()[0]->getName(), $r->getAttributes()[0]->newInstance()->flags);
var_dump((new Deprecated('m', '1.0'))->since, (new NoDiscard('why'))->message);
