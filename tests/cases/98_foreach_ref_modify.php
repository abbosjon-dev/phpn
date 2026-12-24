<?php
// foreach by reference while the loop body modifies the array: the iterator follows PHP's HashTable iterator

function show($label, $a) { echo $label, ': ', json_encode($a), "\n"; }

// appending while iterating: the loop sees the new elements (and writes through $v after a reallocation land)
$a = [1, 2, 3];
foreach ($a as $k => &$v) {
    if ($k < 3) { for ($i = 0; $i < 9; $i++) $a[] = $k * 10 + $i; }
    $v = is_int($v) ? $v * 2 : $v;
}
show('append', $a);
unset($v);

// unset of the current element, then appending (packed -> hash, GH-13178)
$a = ['foo'];
foreach ($a as $key => &$value) {
    echo $key, ' ';
    unset($a[$key]);
    $a[] = 'foo';
    if ($key === 10) break;
}
echo "\n";
unset($value);

$a = [100 => 'foo'];
foreach ($a as $key => &$value) {
    echo $key, ' ';
    unset($a[$key]);
    $a[] = 'foo';
    if ($key === 105) break;
}
echo "\n";
unset($value);

// unset of the next element: skipped
$a = [0, 1, 2, 3, 4, 5];
foreach ($a as $k => &$v) {
    echo $v, ' ';
    if ($k % 2 == 0) unset($a[$k + 1]);
}
echo "\n";
unset($v);

// unset of the current element: $v keeps its value, writes to it do not reach the array
$a = [1, 2, 3];
foreach ($a as $k => &$v) {
    unset($a[$k]);
    $v = 'x';
}
var_dump($a, $v);
unset($v);

// string keys, deleting and adding while iterating
$data = ['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'];
foreach ($data as $key => &$value) {
    echo $value, ' ';
    if ($value === 'baz') {
        unset($data['bar'], $data['baz']);
        $data['qux'] = 'qux';
        $data['quux'] = 'quux';
    }
}
echo "\n";
unset($value);

// a hole-y array compacted when it grows during the loop
$a = range(0, 15);
for ($i = 0; $i < 12; $i++) unset($a[$i]);
foreach ($a as $k => &$v) {
    echo "$k=$v ";
    if ($k == 13) { for ($i = 0; $i < 20; $i++) $a[] = 100 + $i; }
    if ($k > 20) break;
}
echo "\n";
unset($v);

// nested foreach by reference over the same array, with an append
$a = [0, 1, 2, 3, 4, 5, 6, 7];
unset($a[0], $a[1], $a[2], $a[3]);
foreach ($a as &$ref) {
    foreach ($a as &$ref2) {
        echo "$ref-$ref2 ";
        if ($ref == 5 && $ref2 == 6) $a[42] = 8;
    }
}
echo "\n";
unset($ref, $ref2);

// $v after the loop is still a reference to the last element
$a = ['a', 'b', 'c'];
foreach ($a as &$v) {}
$v = 'z';
var_dump($a);
$b = $a;      // the copy shares the referenced element, as in PHP
$v = 'y';
echo $a[2], $b[2], "\n";
unset($v);
$b[2] = 'w';
echo $a[2], $b[2], "\n";

// after break too
$a = [1, 2, 3, 4];
foreach ($a as $k => &$v) { if ($k == 1) break; }
$v = 99;
echo json_encode($a), "\n";
unset($v);

// a copy made inside the loop, then the array is written: the loop goes on over the variable's array
$a = [1, 2, 3, 4];
$copies = [];
foreach ($a as $k => &$v) {
    $copies[] = $a;
    $a[] = 0;
    $v = $v * 10;
    if ($k >= 5) break;
}
echo json_encode($a), ' ', json_encode($copies[1]), "\n";
unset($v);

// the variable gets another array: iteration continues from that array's internal pointer
$a = [1, 2, 3];
$n = 0;
foreach ($a as &$v) {
    echo $v, ' ';
    if ($n++ == 0) $a = [10, 20, 30, 40];
}
echo "\n";
unset($v);

// writes through $v after the array was reallocated by appends (no lost writes)
$a = [];
for ($i = 0; $i < 4; $i++) $a[] = $i;
foreach ($a as $k => &$v) {
    if ($k == 0) for ($i = 0; $i < 100; $i++) $a[] = -1;
    $v = "w$k";
    if ($k == 5) break;
}
echo $a[0], $a[1], $a[5], count($a), "\n";
unset($v);
