<?php
// ArrayObject / ArrayIterator over an object with private and protected properties
class Box
{
    public $a = 1;
    protected $b = 2;
    private $c = 3;
    public $d = 4;

    public function inside(): void
    {
        $ao = new ArrayObject($this);
        var_dump(count($ao), isset($ao['b']), $ao['a']);
        foreach ($ao as $k => $v) {
            echo "$k=$v\n";
        }
    }
}
$o = new Box();
$ao = new ArrayObject($o);
var_dump(count($ao));
foreach ($ao as $k => $v) {
    echo "$k=$v\n";
}
var_dump(isset($ao['b']), isset($ao['a']), $ao->offsetExists('c'));
$ao['e'] = 5;
var_dump($o->e);
var_dump(array_map('strlen', array_keys($ao->getArrayCopy())));
$o->inside();
var_dump(iterator_to_array($ao->getIterator()));
unset($ao['a']);
var_dump(isset($o->a), count($ao));
$it = new ArrayIterator($o);
var_dump(iterator_count($it), $it->count());
var_dump(@$ao['c']);
