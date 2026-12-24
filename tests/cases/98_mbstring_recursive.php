<?php
// recursive (self-referencing) arrays in mb_convert_variables(), mb_convert_encoding() and mb_check_encoding()

// an array that holds itself through a reference
$self = ['x', 'y'];
$self['me'] = &$self;
var_dump(mb_check_encoding($self, 'UTF-8'));
var_dump(mb_convert_encoding($self, 'UTF-8', 'UTF-8'));
var_dump(mb_convert_variables('UTF-8', 'UTF-8', $self));
var_dump(mb_convert_variables('UTF-8', ['ASCII', 'UTF-8'], $self));

// two arrays that hold each other
$a = ['a'];
$b = ['b'];
$a[] = &$b;
$b[] = &$a;
var_dump(mb_convert_variables('UTF-8', 'ISO-8859-1', $a));
var_dump(mb_check_encoding($b));

// $arr[] = $ref, where $ref is a reference to $arr: the array gets itself
$arr = ['k' => "caf\xC3\xA9", 1, 2.5, true, null];
$tmp = &$arr;
$arr[] = $tmp;
var_dump(mb_check_encoding($arr));
$conv = mb_convert_encoding($arr, 'ISO-8859-1', 'UTF-8');
var_dump(bin2hex($conv['k']), count($conv), $conv[2]);
unset($tmp);

// an invalid string found before the recursion: false without a warning
$bad = ["ok", "\xFF"];
$bad[] = &$bad;
var_dump(mb_check_encoding($bad, 'UTF-8'));

// the same array twice (not recursive)
$shared = ["\xE9t\xE9"];
$two = [$shared, $shared, 'n' => [$shared]];
var_dump(mb_convert_variables('UTF-8', 'ISO-8859-1', $two));
var_dump(bin2hex($two[0][0]), bin2hex($two[1][0]), bin2hex($two['n'][0][0]), bin2hex($shared[0]));
var_dump(mb_check_encoding($two));

// deep, but not recursive
$deep = "\xE9";
for ($i = 0; $i < 200; $i++) {
    $deep = [$deep];
}
var_dump(mb_convert_variables('UTF-8', 'ISO-8859-1', $deep));
$p = $deep;
for ($i = 0; $i < 200; $i++) {
    $p = $p[0];
}
var_dump(bin2hex($p));

// a reference to a string inside the array is replaced, not written through (bug #26639)
$s = "\xE9";
$list = [&$s];
$copy = $list;
mb_convert_variables('UTF-8', 'ISO-8859-1', $copy);
var_dump(bin2hex($s), bin2hex($list[0]), bin2hex($copy[0]));
$list2 = [&$s];
$alias = &$list2;
mb_convert_variables('UTF-8', 'ISO-8859-1', $alias);
var_dump(bin2hex($s), bin2hex($list2[0]));
var_dump($list2);

// the variable itself is written through its reference
$t = "\xE9";
$r = &$t;
mb_convert_variables('UTF-8', 'ISO-8859-1', $r);
var_dump(bin2hex($t));

// an array behind a reference is converted in place (the others holding the reference see it)
$inner = ["\xE9"];
$outer = [&$inner];
mb_convert_variables('UTF-8', 'ISO-8859-1', $outer);
var_dump(bin2hex($inner[0]), $outer);

// objects: a property that is a reference to a string loses the reference
class Holder { public string $x = ''; public array $z = []; }
$h = new Holder;
$hx = "\xE9";
$hz = ["\xE9"];
$h->x = &$hx;
$h->z = &$hz;
var_dump(@mb_convert_variables('UTF-8', 'ISO-8859-1', $h));
var_dump(bin2hex($hx), bin2hex($h->x), bin2hex($hz[0]));
$h->x = 'changed';
var_dump(bin2hex($hx));

// an object that holds itself
$o = new stdClass;
$o->name = 'o';
$o->self = $o;
var_dump(@mb_convert_variables('UTF-8', 'UTF-8', $o));
var_dump(@mb_convert_variables('UTF-8', 'UTF-8,ASCII', $o));

// values of other types warn, and the walk goes on
$mixed = ['a', 1, ["b", 2.5], null];
var_dump(mb_convert_variables('UTF-8', 'UTF-8', $mixed));
