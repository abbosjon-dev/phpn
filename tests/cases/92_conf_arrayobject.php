<?php
// ArrayObject / ArrayIterator: PHP's messages, flags, serialization and debug output
$ao = new ArrayObject(['b' => 2, 'a' => 1]);
var_dump($ao, count($ao), isset($ao['a']), $ao['zz'] ?? 'dflt');
echo $ao['missing'] ?? '', "\n";
$x = @$ao['missing'];
var_dump($x);
$ao->ksort();
var_dump($ao->getArrayCopy());
try { $ao->asort('x'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $ao->uasort('no_such_fn'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $ao->natsort(1); } catch (ArgumentCountError $e) { echo $e->getMessage(), "\n"; }
try { new ArrayObject([], 0, 'Exception'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $ao[[]] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$ao[] = 'appended';
$ao[1.7] = 'float';
$ao[true] = 'bool';
var_dump($ao->getArrayCopy());

$p = new ArrayObject(['x' => 1], ArrayObject::ARRAY_AS_PROPS);
$p->y = 2;
var_dump($p->x, isset($p->y), $p->getArrayCopy(), $p->getFlags());
$s = serialize($p);
echo $s, "\n";
var_dump(unserialize($s) == $p);
var_dump((array)$p, json_encode($p), get_object_vars($p));
print_r($p);
echo "\n";
var_export(new ArrayObject([1]));
echo "\n";

$it = new ArrayIterator([10, 20, 30, 40]);
$it->seek(2);
var_dump($it->current(), $it->key());
try { $it->seek(9); } catch (OutOfBoundsException $e) { echo $e->getMessage(), "\n"; }
foreach ($it as $k => $v) {
    if ($k === 1) {
        $it->offsetUnset(2);
    }
    echo "$k=>$v ";
}
echo "\n";
class MyIt extends ArrayIterator {}
$o = new ArrayObject([1, 2], 0, MyIt::class);
var_dump(get_class($o->getIterator()), $o->getIteratorClass());

class Holder { public $pub = 1; protected $pro = 2; private $pri = 3; }
$h = new ArrayObject(new Holder());
var_dump(count($h), $h->getArrayCopy());
