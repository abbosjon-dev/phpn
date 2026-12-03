<?php
// ===== havolalar =====
$a = 1;
$b = &$a;
$b = 5;
echo "$a $b\n";
$b++;
$a .= "!";
echo "$a $b\n";

function swap(&$x, &$y) { [$x, $y] = [$y, $x]; }
$p = 'birinchi'; $q = 'ikkinchi';
swap($p, $q);
echo "$p $q\n";

$sonlar = [1, 2, 3, 4];
foreach ($sonlar as $i => &$v) {
    $v = $v * 10 + $i;
}
unset($v);
echo implode(",", $sonlar), "\n";
$m = ['a' => ['x' => 1], 'b' => ['x' => 2]];
foreach ($m as $k => &$row) { $row['y'] = strtoupper($k); }
unset($row);
echo json_encode($m), "\n";

$hisob = 0;
$qosh = function (int $n) use (&$hisob) { $hisob += $n; return $hisob; };
$qosh(5); $qosh(10);
echo "hisob=$hisob\n";
$log = [];
$yoz = function ($s) use (&$log) { $log[] = $s; };
$yoz('a'); $yoz('b');
echo implode('|', $log), "\n";

function counter() { $c = 0; return [function () use (&$c) { return ++$c; }, function () use (&$c) { return $c; }]; }
[$inc, $get] = counter();
$inc(); $inc(); $inc();
echo "counter=", $get(), "\n";

class Stack
{
    private array $items = [];
    public function popInto(&$out): bool { if (!$this->items) return false; $out = array_pop($this->items); return true; }
    public function push(...$x): static { foreach ($x as $i) $this->items[] = $i; return $this; }
    public static function normalize(array &$arr, callable $f): void { foreach ($arr as &$x) $x = $f($x); }
}
$st = (new Stack)->push(1, 2, 3);
while ($st->popInto($val)) echo "pop=$val ";
echo "\n";
$data = [' a ', ' b'];
Stack::normalize($data, 'trim');
echo json_encode($data), "\n";
$obj = new stdClass; $obj->n = 1;
$r = &$obj->n;
$r = 99;
echo $obj->n, "\n";
$mod = function (array &$arr) { $arr[] = 'yangi'; };
$list = ['eski'];
$mod($list);
echo implode(',', $list), "\n";

// ===== named arguments =====
function yarat(string $ism, int $yosh = 18, string $shahar = 'Toshkent', bool $faol = true): string
{
    return "$ism/$yosh/$shahar/" . ($faol ? 'faol' : 'nofaol');
}
echo yarat('Ali'), " | ", yarat(ism: 'Vali', shahar: 'Samarqand'), " | ", yarat('Gul', faol: false), " | ", yarat(yosh: 30, ism: 'Bek'), "\n";
final class Nuqta
{
    public function __construct(public float $x = 0, public float $y = 0, public string $nom = 'P') {}
    public function siljit(float $dx = 0, float $dy = 0): static { return new static($this->x + $dx, $this->y + $dy, $this->nom); }
    public static function of(float $x = 0, float $y = 0): self { return new self(y: $y, x: $x); }
}
$n = new Nuqta(y: 5, nom: 'A');
echo json_encode($n), " ", json_encode($n->siljit(dy: 2)), " ", json_encode(Nuqta::of(y: 7)), "\n";

// ===== anonim klasslar =====
interface Salomchi { public function salom(): string; }
$s = new class('Dunyo') implements Salomchi {
    public function __construct(private string $kim) {}
    public function salom(): string { return "Salom, {$this->kim}!"; }
};
echo $s->salom(), " ", $s instanceof Salomchi ? 'Salomchi' : '', " ", explode("\0", get_class($s))[0], "\n";
abstract class Hayvon { abstract public function ovoz(): string; public function gapir(): string { return static::class === self::class ? '' : $this->ovoz(); } }
$hayvonlar = [new class extends Hayvon { public function ovoz(): string { return 'Miyov'; } }, new class extends Hayvon { public function ovoz(): string { return 'Vov'; } }];
echo implode(' ', array_map(fn($h) => $h->ovoz() . '/' . explode("\0", get_class($h))[0], $hayvonlar)), "\n";

// ===== first-class callable =====
$len = strlen(...);
$upper = strtoupper(...);
echo $len('salom'), " ", $upper('abc'), " ", implode(',', array_map(trim(...), [' x ', ' y'])), "\n";
class Hisob { public function __construct(private int $k) {} public function kopaytir(int $x): int { return $x * $this->k; } public static function ikki(int $x): int { return $x * 2; } }
$h = new Hisob(3);
$f = $h->kopaytir(...);
$g = Hisob::ikki(...);
$c = Closure::fromCallable('strrev');
echo $f(5), " ", $g(5), " ", implode(',', array_map($h->kopaytir(...), [1, 2])), " ", $c('abc'), "\n";
$fn = fn($x) => $x + 1;
$fn2 = $fn(...);
echo $fn2(41), "\n";

// ===== ArrayAccess =====
class Konfig implements ArrayAccess, Countable
{
    private array $d = [];
    public function offsetExists(mixed $k): bool { return isset($this->d[$k]); }
    public function offsetGet(mixed $k): mixed { return $this->d[$k] ?? "yo'q"; }
    public function offsetSet(mixed $k, mixed $v): void { if ($k === null) $this->d[] = $v; else $this->d[$k] = $v; }
    public function offsetUnset(mixed $k): void { unset($this->d[$k]); }
    public function count(): int { return count($this->d); }
}
$k = new Konfig;
$k['db'] = 'sqlite';
$k['port'] = 8080;
$k[] = 'birinchi';
$k[] = 'ikkinchi';
echo $k['db'], " ", $k['port'], " ", $k[0], " ", $k['yoq'], " ", count($k), "\n";
var_dump(isset($k['db']), isset($k['nope']), empty($k['port']), $k['db'] ?? 'def', $k['zzz'] ?? 'def');
unset($k['db']);
var_dump(isset($k['db']), count($k));
