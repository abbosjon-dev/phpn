<?php
// Fast paths from the orm/service round: array literals with constant string keys (one shared hash index),
// constant-key lookups, parse_str, number_format, fixed-point formatting, closure parameters typed by class.

// --- literals with constant string keys
$x = 5;
$a = ['id' => $x, 'name' => "n$x", 'z' => [1, 2], 'q' => ['a' => 1, 'b' => $x]];
var_dump($a);
$a['new'] = 1;
unset($a['id']);
$a['id'] = 9;
print_r($a);
$rows = [];
for ($i = 0; $i < 50; $i++) {
    $r = ['k1' => $i, 'k2' => $i * 2, 'k3' => null, 'k4' => 1.5, 'k5' => "s$i"];
    if ($i % 2) $r['k6'] = 6;
    if ($i % 3 == 0) unset($r['k1']);
    $rows[] = $r;
}
var_dump($rows[3], $rows[4], isset($rows[5]['k3']), array_key_exists('k3', $rows[5]), $rows[7]['k5']);
var_dump(array_keys($rows[9]), count($rows), array_sum(array_column($rows, 'k2')));
$b = ['a' => 1, 'a' => 2, 'b' => 3];          // duplicate key: not a shape
var_dump($b);
$c = ['1' => 'x', 'y' => 2, '-3' => 'z'];     // integer-like keys: not a shape
var_dump($c);
$big = [];
foreach (range(1, 70) as $n) $big["key$n"] = $n;
var_dump(count($big), $big['key70']);
// literals in a loop share their template; each copy is independent
$list = [];
for ($i = 0; $i < 5; $i++) {
    $e = ['name' => "item$i", 'price' => $i * 10, 'tags' => []];
    $e['tags'][] = "t$i";
    $list[] = $e;
}
$list[0]['name'] = 'changed';
var_dump($list[0], $list[4]);
// references keep the generic path
$v = 1;
$d = ['r' => &$v, 's' => 2];
$v = 7;
var_dump($d);
// lookups on a key the array does not hold, on a packed array, on a reference element
$p = [10, 20];
var_dump($p['x'] ?? 'dflt', $a['missing'] ?? 'none', isset($a['name']), isset($p['name']));
$w = 3;
$refd = ['k' => 1];
$refd['k'] = &$w;
$w = 4;
var_dump($refd['k'], isset($refd['k']));
$s = 'abc';
var_dump(isset($s['k']), $s[1]);
echo @$a['nope'], "|\n";

// --- parse_str
parse_str('sid=s12&page=3&q=abc&a.b=1&c[]=2&c[x]=3&d%5B%5D=4&e+f=5&=7&g&h=%41%20b&i[a][b]=1&j]=2& k=3&l[=4', $out);
var_dump($out);
parse_str('x=1&y%00z=2&x=3&n%00[a]=1', $out2);
var_dump($out2);
try {
    parse_str("x=1&y\0z=2", $out3);
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}

// --- number_format and fixed-point formatting
echo number_format(1234567.891, 2), ' ', number_format(0.5), ' ', number_format(-0.004, 2), ' ',
    number_format(-1234.5678, 3, ',', '.'), ' ', number_format(1e20, 2), ' ', number_format(123, 2, '', ''), ' ',
    number_format(1234.5, 2, '.', ''), ' ', number_format(999.995, 2), ' ', number_format(-0.0), ' ',
    number_format(1.005, 2), ' ', number_format(12345678, 0, '', ' '), "\n";
printf("%.2f %.3f %.15f %.0f %f %.2f %.1f %.4f\n", 1.005, 2.0005, 0.1, 2.5, 1 / 3, 1e12 + 0.125, -0.05, 123456.78905);
echo round(2.675, 2), ' ', sprintf('%.2f', 2.675), ' ', sprintf('%.2f', 0.125), ' ', sprintf('%08.3f', -3.14159), "\n";

// --- closures with class-typed parameters, also after rebinding to another scope
class Item
{
    public function __construct(public string $name, private int $qty) {}
    public function qty(): int { return $this->qty; }
    public static function maker(): Closure
    {
        return fn(Item $i) => $i->name . ':' . $i->qty;   // private: needs the Item scope
    }
}
class Other
{
    private int $qty = 99;
}
$items = [new Item('b', 2), new Item('a', 1), new Item('c', 3)];
usort($items, fn(Item $x, Item $y) => $x->qty() <=> $y->qty());
echo implode(',', array_map(Item::maker(), $items)), "\n";
$f = Item::maker();
try {
    $g = Closure::bind($f, null, Other::class);
    echo $g($items[0]), "\n";
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$byName = function (Item $i) { return $i->name; };
echo implode(',', array_map($byName, $items)), "\n";
