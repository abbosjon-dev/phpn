<?php
function &getRef(array &$arr, $k) { return $arr[$k]; }
$a = ['x' => 1, 'y' => 2];
$r = &getRef($a, 'x');
$r = 100;
var_dump($a);
$n = &getRef($a, 'new');
$n = 'created';
var_dump($a);

class Box {
    private $data = ['a' => 1];
    public $items = [1, 2, 3];
    public static $st = 5;
    public function &__get($n) { return $this->data[$n]; }
    public function &items() { return $this->items; }
    public static function &st() { return self::$st; }
    public function dump() { var_dump($this->data); }
}
$b = new Box;
$x = &$b->a; $x = 42; var_dump($b->a);
$b->list[] = 'pushed'; $b->list[] = 'again';
$b->dump();
$it = &$b->items(); $it[] = 4; var_dump($b->items);
$s = &Box::st(); $s = 9; var_dump(Box::$st);
foreach ($b->items() as &$v) { $v *= 2; }
unset($v);
var_dump($b->items);
foreach ([1, 2] as &$v) { $v++; }
unset($v);

function &counter() { static $c = 0; $c++; return $c; }
$c = &counter(); $c += 10; var_dump(counter());

$f = function &(array &$a) { return $a[0]; };
$arr = [1, 2]; $z = &$f($arr); $z = 'z'; var_dump($arr);

function notref() { return 5; }
$q = notref(); var_dump($q);
$q2 = &notref(); $q2++; var_dump($q2);

function &retnonref() { $t = 5; return $t; }
$w = &retnonref(); $w++; var_dump($w);
function &rettemp() { return 1 + 2; }
$w2 = &rettemp(); var_dump($w2);
function &chain(array &$arr) { return getRef($arr, 'y'); }
$y = &chain($a); $y = 'via chain'; var_dump($a['y']);

class Plain { public function __get($n) { return [1]; } }
$p = new Plain;
$p->arr[] = 2;
var_dump($p->arr);

$GLOBALS['g'] = 1;
function &globref() { global $g; return $g; }
$gr = &globref(); $gr = 'global'; var_dump($g);

class Registry {
    private array $items = [];
    public function &get(string $k) {
        if (!isset($this->items[$k])) { $this->items[$k] = []; }
        return $this->items[$k];
    }
    public function all() { return $this->items; }
}
$reg = new Registry;
$list = &$reg->get('a'); $list[] = 1; $list[] = 2;
$reg->get('b');
var_dump($reg->all());
$v1 = $reg->get('a'); $v1[] = 'not linked'; var_dump(count($reg->all()['a']));

function &tryRet(array &$arr) { try { return $arr[0]; } finally { echo "finally\n"; } }
$t0 = &tryRet($arr); $t0 = 'from try'; var_dump($arr[0]);

class Node2 {
    private array $kids = [];
    public function &kids(): array { return $this->kids; }
    public function add($v) { $k = &$this->kids(); $k[] = $v; return $this; }
    public function count() { return count($this->kids); }
}
$nd = (new Node2)->add(1)->add(2);
var_dump($nd->count());
function plainCopy($v) { return $v; }
$src = ['k' => 'orig'];
$cp = &plainCopy(getRef($src, 'k'));
$cp = 'changed';
var_dump($src['k']);
class Cfg {
    private $vals = [];
    public function &__get($n) { if (!isset($this->vals[$n])) $this->vals[$n] = null; return $this->vals[$n]; }
    public function show() { print_r($this->vals); }
}
$cfg = new Cfg;
$cfg->db['host'] = 'localhost';
$cfg->db['port'] = 3306;
$cfg->name = 'direct';
$cfg->show();
var_dump(isset($cfg->db));
$big = [];
for ($i = 0; $i < 300; $i++) { $e = &getRef($big, "k$i"); $e = str_repeat('x', $i % 7); unset($e); }
var_dump(count($big), $big['k13']);
