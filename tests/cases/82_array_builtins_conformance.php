<?php
// Array builtins as php-src's ext/standard/tests/array checks them: the callback forms of diff/intersect, warnings
// instead of TypeErrors in array_sum/array_product, PHP 8.3's range(), natural order, array_multisort's flag errors,
// invalid callbacks, by-reference arguments that are not variables, heredoc bodies and the b"" prefix.
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    echo "[$no] $msg (line $line)\n";
    return true;
});
function show(string $label, mixed $v): void { echo $label, ': ', json_encode($v), "\n"; }
function attempt(callable $f): void {
    try {
        var_dump($f());
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

// heredoc bodies keep their blank lines; only the newline before the closing label goes
$two = <<<EOT


EOT;
$one = <<<EOT

EOT;
$indented = <<<EOT
    a

    EOT;
show('heredoc', [$two, $one, $indented]);
show('binary prefix', [b"x\ty", b'raw\n', B"up"]);

// the callback forms of array_diff / array_intersect
$cmp = fn($a, $b) => $a <=> $b;
$kcmp = fn($a, $b) => strcasecmp((string)$a, (string)$b);
$a = ['a' => 'green', 'b' => 'brown', 'c' => 'blue', 'red'];
$b = ['A' => 'green', 'yellow', 'red', 'b' => 'brown'];
show('diff_uassoc', array_diff_uassoc($a, $b, $kcmp));
show('intersect_uassoc', array_intersect_uassoc($a, $b, $kcmp));
show('udiff_assoc', array_udiff_assoc($a, $b, $cmp));
show('uintersect_assoc', array_uintersect_assoc($a, $b, $cmp));
show('udiff_uassoc', array_udiff_uassoc($a, $b, $cmp, $kcmp));
show('uintersect_uassoc', array_uintersect_uassoc($a, $b, $cmp, $kcmp));
show('udiff', array_udiff([1, 5, 3], [3, 4], $cmp));
show('diff_ukey', array_diff_ukey(['a' => 1, 'B' => 2], ['b' => 0], $kcmp));
show('one array', [array_diff_ukey(['a' => 42], $cmp), array_udiff_uassoc(['a' => 42], $cmp, $cmp)]);

// array_sum / array_product skip what cannot be added, with a warning
class Box82 { public $v = 1; }
var_dump(array_sum([1, 'apple', [1], new Box82(), 2.5, '3', true, null]));
var_dump(array_product([2, 'x', [], 3]));

// range(): PHP 8.3's rules for strings, floats and steps
show('range digits', range('1', '4'));
show('range chars', range('a', 'e', 2));
show('range digit+char', range('9', 'A'));
show('range float step', range(1, 2, 0.25));
show('range down', range(5, 1, 2));
show('range numeric strings', range('10', '12'));
show('range empty', range('', 2));
show('range long string', range('aa', 'c'));
show('range mixed', range('a', 5));
attempt(fn() => range(1, 5, 0));
attempt(fn() => range(1, 5, -1));
attempt(fn() => range(1, 2, 3));
attempt(fn() => range(INF, 2));
attempt(fn() => range('a', 'c', 1.5));

// natural order: leading zeros compare as fractions, whitespace is ignored
foreach ([['a01', 'a1'], ['x01', 'x001'], [' 1', '1'], ['img12', 'img2'], ['A1', 'a1'], ['1.010', '1.01']] as [$x, $y]) {
    echo "$x <=> $y: ", strnatcmp($x, $y), ' ', strnatcasecmp($x, $y), "\n";
}
$n = ['A01', 'a1', 'b10', 'a01', 'b01'];
natcasesort($n);
show('natcasesort', $n);

// array_multisort's flag errors
$m1 = [3, 1, 2];
$m2 = [1, 2, 3];
attempt(fn() => array_multisort($m1, SORT_ASC, SORT_DESC));
attempt(fn() => array_multisort($m1, SORT_STRING, SORT_NUMERIC));
attempt(fn() => array_multisort($m1, 99));
attempt(fn() => array_multisort('x'));
var_dump(array_multisort($m1, SORT_DESC, SORT_NUMERIC, $m2));
show('multisort', [$m1, $m2]);

// invalid callbacks are a TypeError naming the parameter
attempt(fn() => array_map('no_such_fn', [1]));
attempt(fn() => array_filter([1], 'echo'));
attempt(fn() => usort($m1, ['Box82', 'nope']));
attempt(fn() => array_map(['NoClass82', 'm'], [1]));
attempt(fn() => array_walk($m1, 42));
attempt(fn() => array_map([1, 2, 3], [1]));

// a callback called by a builtin with too few arguments: no call site in the message
function two82($a, $b) { return $a; }
attempt(fn() => array_map('two82', [1]));
attempt(fn() => array_map(fn($a, $b) => $a, [1]));
attempt(fn() => array_filter([1], fn($a, $b, $c) => true));

// by-reference arguments that are not variables
function list82() { return [1, 2, 3]; }
var_dump(next(list82()));
var_dump(end(list82()));
attempt(fn() => array_shift(array_shift([[1, 2], 3])));

// array_combine converts keys that are not ints to strings
show('combine', array_combine([1.5, true, null, '7'], [1, 2, 3, 4]));
attempt(fn() => array_fill(0, 2147483648, 1));

// array_column reads object rows from outside the class, and __get when __isset says so
class Row82 {
    public $id;
    public $name = null;
    private $secret = 's';
    public function __construct($id) { $this->id = $id; }
}
class Magic82 {
    private $hidden = 'h';
    public function __isset($n) { return $n === 'virtual'; }
    public function __get($n) { return "got $n"; }
}
$rows = [new Row82(1), new Row82(2), ['id' => 3, 'name' => 'arr'], new Magic82()];
show('column id', array_column($rows, 'id'));
show('column name', array_column($rows, 'name', 'id'));
show('column secret', array_column($rows, 'secret'));
show('column virtual', array_column($rows, 'virtual'));
show('column hidden', array_column($rows, 'hidden'));
