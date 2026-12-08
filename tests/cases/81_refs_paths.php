<?php
class Arr
{
    public static function set(&$array, $key, $value)
    {
        $keys = explode('.', $key);
        foreach ($keys as $i => $key) {
            if (count($keys) === 1) {
                break;
            }
            unset($keys[$i]);
            if (!isset($array[$key]) || !is_array($array[$key])) {
                $array[$key] = [];
            }
            $array = &$array[$key];
        }
        $array[array_shift($keys)] = $value;
        return $array;
    }

    public function fill(array &$target, array $values): void
    {
        foreach ($values as $k => $v) {
            $slot = &$target[$k];
            $slot = $v;
        }
    }
}
$c = ['a' => ['b' => 1]];
Arr::set($c, 'a.c.d', 2);
Arr::set($c, 'x', 3);
$c2 = $c;
$c2['a']['c']['d'] = 'two';
var_dump($c, $c2);
$t = [];
(new Arr())->fill($t, ['p' => 1, 'q' => 2]);
$t2 = $t;
$t2['p'] = 'P';
var_dump($t, $t2);


$gen = (function () {
    $data = ['n' => 0];
    $r = &$data['n'];
    for ($i = 0; $i < 3; $i++) {
        $r++;
        yield $data;
    }
})();
foreach ($gen as $d) {
    echo $d['n'], ' ';
}
echo "\n";

// building a tree by reference
$rows = [['id' => 1, 'parent' => 0], ['id' => 2, 'parent' => 1], ['id' => 3, 'parent' => 1], ['id' => 4, 'parent' => 2]];
$byId = [];
$tree = [];
foreach ($rows as $row) {
    $byId[$row['id']] = $row + ['children' => []];
}
foreach ($byId as $id => &$node) {
    if ($node['parent'] === 0) {
        $tree[] = &$node;
    } else {
        $byId[$node['parent']]['children'][] = &$node;
    }
}
unset($node);
echo json_encode($tree), "\n";

// references in a static array of a function and in nested loops
function counter(string $name): int
{
    static $counts = [];
    $c = &$counts[$name];
    $c = ($c ?? 0) + 1;
    return $c;
}
counter('a');
counter('b');
echo counter('a'), counter('a'), counter('b'), "\n";

$grid = array_fill(0, 3, array_fill(0, 3, 0));
for ($i = 0; $i < 3; $i++) {
    $row = &$grid[$i];
    for ($j = 0; $j < 3; $j++) {
        $cell = &$row[$j];
        $cell = $i * 3 + $j;
    }
}
unset($row, $cell);
echo json_encode($grid), "\n";
$g2 = $grid;
$g2[1][1] = 'x';
echo json_encode($grid), json_encode($g2), "\n";

// a reference to an element that is unset from the array keeps its value
$arr = ['a' => 1];
$ra = &$arr['a'];
unset($arr['a']);
$ra = 5;
var_dump($arr, $ra);
$arr['a'] = 9;
var_dump($ra);
$big = [];
$first = &$big[];
for ($i = 0; $i < 100; $i++) {
    $big[] = $i;
}
$first = 'first';
echo $big[0], ' ', count($big), "\n";
