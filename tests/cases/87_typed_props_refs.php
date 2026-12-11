<?php
// Typed properties (++/--, compound assignments, defaults, uninitialized statics), by-reference generator
// parameters and anonymous class names, compared with PHP

class A {
    public int $i = PHP_INT_MAX;
    public int $j = PHP_INT_MIN;
    public ?int $n = PHP_INT_MAX;
    public int|float $f = PHP_INT_MAX;
    public float $fl = 2;
    public ?float $nf = -3;
    public string $s = '100';
    public static int $t = PHP_INT_MAX;
    public static float $sf = 1;
    public static ?int $u;
    public static int $v;

    public function bump(): void
    {
        try {
            $this->i++;
        } catch (TypeError $e) {
            echo 'method: ', $e->getMessage(), "\n";
        }
        try {
            $this->i += 1.5;
        } catch (TypeError $e) {
            echo 'method: ', $e->getMessage(), "\n";
        }
    }
}

function show(callable $f): void
{
    try {
        $f();
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

$a = new A();
show(fn () => $a->i++);
show(fn () => ++$a->i);
show(fn () => $a->j--);
show(fn () => --$a->j);
show(fn () => $a->n++);
show(fn () => A::$t++);
show(fn () => $a->i += 1);
show(fn () => $a->i *= 2.5);
$a->f++;
var_dump($a->i, $a->j, $a->f, $a->fl, $a->nf, A::$sf);
$a->bump();
$p = 'i';
show(fn () => $a->$p++);
$a->s++;
var_dump($a->s);
$a->s .= 'x';
var_dump($a->s);

// uninitialized typed static properties
show(fn () => var_dump(A::$u));
show(fn () => A::$v++);
var_dump(isset(A::$u), A::$u ?? 'default', empty(A::$v));
show(function () { $r = &A::$v; });
$r = &A::$u;
var_dump($r);
A::$v = 5;
A::$v++;
var_dump(A::$v);
$c = 'A';
var_dump($c::$v);

// by-reference parameters of generators
function fill(array &$into, int $n)
{
    for ($i = 0; $i < $n; $i++) {
        $into[] = $i;
        yield $i => count($into);
    }
    $into = 'done';
}
function counter(&$c)
{
    while (true) {
        $c++;
        yield $c;
    }
}
function make()
{
    $local = [];
    foreach (fill($local, 3) as $k => $v) {
        echo "$k:$v ", json_encode($local), "\n";
    }
    return $local;
}
var_dump(make());
$arr = ['x' => 1];
$g = counter($arr['x']);
$g->current();
$g->next();
var_dump($arr);
$o = new stdClass();
$o->n = 10;
$g = counter($o->n);
$g->current();
var_dump($o->n);
function later()
{
    $x = 100;
    return counter($x); // the generator keeps the variable after the call returns
}
$g = later();
foreach ($g as $v) {
    echo $v, ' ';
    if ($v >= 103) {
        break;
    }
}
echo "\n";

// static variables with any initializer (PHP 8.3)
function next_id() { echo "next_id\n"; return 100; }
function ids() {
    static $n = next_id();
    return $n++;
}
echo ids(), ' ', ids(), "\n";

// anonymous classes: "class@anonymous", NUL, then where it was declared
$anon = new class {
    public int $x = PHP_INT_MAX;
};
$name = get_class($anon);
var_dump(strstr($name, "\0", true), strlen($name) > 16, $name === $anon::class, class_exists($name));
try {
    $anon->x++;
} catch (TypeError $e) {
    var_dump(strstr($e->getMessage(), "\0", true), str_ends_with($e->getMessage(), '::$x of type int past its maximal value'));
}
$sub = new class extends ArrayObject {};
var_dump(strstr(get_class($sub), "\0", true));
print_r($anon);
echo "\n";
