<?php
// serialize/unserialize (mangled names, references, hooks, allowed_classes), var_export of objects, pack/unpack
class Base { private $secret = 's'; protected $prot = 'p'; public $pub = 'u'; }
class Child extends Base { private $secret = 'child'; public ?Child $next = null; public int $typed; }
class Sleepy { public $a = 1; public $b = 2; private $c = 3; public $conn = 'resource';
    public function __sleep() { return ['a', 'c']; }
    public function __wakeup() { $this->conn = 'reconnected'; } }
class Modern { public function __construct(public array $data = [], private string $k = 'x') {}
    public function __serialize(): array { return ['d' => $this->data, 'k' => $this->k]; }
    public function __unserialize(array $a): void { $this->data = $a['d']; $this->k = strtoupper($a['k']); } }
function dump($v) { ob_start(); var_dump($v); echo preg_replace('/\)#\d+ \(/', ')#- (', ob_get_clean()); } // object ids are not compared
enum Status: int { case Active = 1; case Off = 0; }
$vals = [null, true, false, 0, -42, PHP_INT_MAX, 1.5, 0.1, -0.0, 1e100, 3.0, INF, -INF, '', 'héllo "q"', [1, 2, 3], ['a' => 1, 5 => [true]], new stdClass];
foreach ($vals as $v) { $s = serialize($v); echo $s, "\n"; dump(unserialize($s)); }
$c = new Child; $c->next = new Child;
echo str_replace("\0", '~', serialize($c)), "\n";
dump(unserialize(serialize($c)));
$o = new stdClass; $o->self = $o; $o->list = [$o, 1];
echo serialize($o), "\n";
$u = unserialize(serialize($o)); var_dump($u->self === $u, $u->list[0] === $u);
$shared = new stdClass; $shared->n = 1; $arr = [$shared, $shared, 'x' => $shared];
echo serialize($arr), "\n"; $back = unserialize(serialize($arr)); $back[0]->n = 99; var_dump($back[1]->n, $back['x']->n);
echo str_replace("\0", '~', serialize(new Sleepy)), "\n"; dump(unserialize(serialize(new Sleepy)));
$m = new Modern(['x' => [1, 2]], 'key'); echo serialize($m), "\n"; dump(unserialize(serialize($m)));
echo serialize(Status::Active), "\n"; var_dump(unserialize(serialize([Status::Off, Status::Active])) === [Status::Off, Status::Active]);
var_dump(@unserialize('garbage'), @unserialize('a:1:{i:0;'), @unserialize(''));
dump(unserialize('O:7:"Missing":1:{s:1:"a";i:1;}'));
dump(unserialize(serialize(new Modern([1])), ['allowed_classes' => false]));
dump(unserialize(serialize([new Modern(['m']), new stdClass]), ['allowed_classes' => ['stdClass']]));
var_dump(unserialize('b:0;'), unserialize('i:-5;'), unserialize('d:0.5;'), unserialize('s:3:"a"b";'));
// var_export
var_export(new Child); echo "\n"; var_export(['k' => Status::Active, 'o' => (object)['a' => [1]]]); echo "\n";
// pack / unpack
$p = pack('nvc*', 0x1234, 0x5678, 65, 66, -1);
echo bin2hex($p), "\n"; print_r(unpack('nbig/vlittle/c3chars', $p));
echo bin2hex(pack('NVJPqQ', 1, 2, 3, 4, -5, 6)), "\n";
echo bin2hex(pack('a5A5Z5a*Z*', 'ab', 'cd', 'efghijk', 'xy', 'zz')), "\n";
print_r(unpack('a5one/A5two/Z5three', pack('a5A5Z5', "ab", "cd", "ef")));
echo bin2hex(pack('H*h*H3', 'deadbeef', '1234', 'abc')), "\n";
print_r(unpack('H*hex', "\xde\xad\xbe\xef")); print_r(unpack('h4', "\x12\x34"));
echo bin2hex(pack('gGeE', 1.5, -2.25, 3.125, 0.1)), "\n";
print_r(unpack('gx/Gy/ez/Ew', pack('gGeE', 1.5, -2.25, 3.125, 0.1)));
echo bin2hex(pack('fd', 1.5, 2.5)), " ", strlen(pack('x3X@6')), " ", bin2hex(pack('Cx2C@6C', 1, 2, 3)), "\n";
print_r(unpack('C*', "\x01\x02\xff")); print_r(unpack('c2signed/Cu', "\xff\x80\x7f"));
print_r(unpack('Nlen/a*data', pack('N', 5) . 'hello')); print_r(unpack('S2/L/q', pack('SSLq', 1, 65535, 4294967295, -2)));
print_r(unpack('@2/Cthird/X2/Cback', "\x0a\x0b\x0c\x0d"));
print_r(unpack('C', "\x05\x06", 1));
var_dump(@unpack('N', "ab"));
echo bin2hex(pack('J', -1)), ' ', unpack('J', pack('J', PHP_INT_MAX))[1], ' ', unpack('P', pack('P', -7))[1], "\n";
// var_export
class VFoo { public $a = 1; protected $b = [1, 'x' => null]; private $c = 1.5; public $o; }
enum VSuit: string { case Hearts = 'H'; }
enum VU { case A; }
$f = new VFoo; $f->o = new VFoo;
var_export($f); echo "\n";
var_export([1, new VFoo, (object)['x' => 1, 'y' => [2]], VSuit::Hearts, VU::A]); echo "\n";
var_export(new stdClass); echo "\n";
echo var_export((object)[], true), "\n";
