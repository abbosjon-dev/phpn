<?php
// A function's static variable passed to a generator's by-reference parameter is shared, not copied

function inc(&$x)
{
    while (true) {
        $x++;
        yield $x;
    }
}

function counter()
{
    static $n = 0;
    static $g = null;
    $g ??= inc($n);
    $g->next();
    return $n;
}
echo counter(), counter(), counter(), "\n";

function tick()
{
    static $count = 10;
    $gen = inc($count);
    foreach ($gen as $v) {
        if ($v >= 12) {
            break;
        }
    }
    return $count;
}
echo tick(), " ", tick(), "\n";

class K
{
    public function m()
    {
        static $s = 0;
        foreach (inc($s) as $v) {
            if ($v > 2) {
                break;
            }
        }
        return $s;
    }

    public function gen(&$x)
    {
        $x .= '+';
        yield;
        $x .= '-';
    }

    public function useGen()
    {
        static $log = '';
        foreach ($this->gen($log) as $_) {
        }
        return $log;
    }
}
$k = new K();
echo $k->m(), $k->m(), "\n";
echo $k->useGen(), $k->useGen(), "\n";

$f = function () {
    static $c = 0;
    $g = inc($c);
    $g->current();
    $g->next();
    return $c;
};
echo $f(), $f(), "\n";

// references to static variables
function rebind()
{
    static $s = 1;
    $o = 5;
    $s = &$o;
    $s++;
    return $o;
}
echo rebind(), rebind(), "\n";

function ref2()
{
    static $s = 1;
    $r = &$s;
    $r++;
    return $s;
}
echo ref2(), ref2(), "\n";

function viaArray()
{
    static $s = 0;
    $a = [&$s];
    $a[0] += 10;
    return $s;
}
echo viaArray(), " ", viaArray(), "\n";

// a static variable kept by a generator after its function returned
function keep()
{
    static $v = 0;
    return inc($v);
}
function peek()
{
    static $v = 'unrelated';
    return $v;
}
$g = keep();
$g->current();
$g->next();
$g->next();
echo $g->current(), " ", peek(), "\n";
$g2 = keep();
echo $g2->current(), "\n";
