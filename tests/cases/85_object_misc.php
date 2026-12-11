<?php
// object details the lazy object work touched: #[AllowDynamicProperties], get_mangled_object_vars(), __sleep() with
// uninitialized or missing properties, comparing objects with uninitialized typed properties

#[AllowDynamicProperties]
class Bag
{
    public int $n = 1;
}
class SubBag extends Bag
{
}
class Plain
{
}
set_error_handler(function (int $no, string $msg) {
    echo "error $no: $msg\n";
    return true;
});
$b = new SubBag();
$b->extra = 'ok';
$p = new Plain();
$p->extra = 'deprecated';
var_dump($b->extra, $p->extra);

class Mangled
{
    public $a = 1;
    protected $b = 2;
    private $c = 3;
    public int $typed;
}
$m = new Mangled();
$m->dyn = 4;
foreach (get_mangled_object_vars($m) as $k => $v) {
    echo str_replace("\0", '\0', $k), ' => ', $v, "\n";
}

class Sleepy
{
    public int $set = 1;
    public int $unset;
    public function __sleep(): array
    {
        return ['set', 'unset', 'missing'];
    }
}
echo serialize(new Sleepy()), "\n";

class Pt
{
    public int $x;
    public int $y = 0;
}
$a = new Pt();
$c = new Pt();
var_dump($a == $c);
$a->x = 1;
var_dump($a == $c, $c == $a, $a <=> $c);
