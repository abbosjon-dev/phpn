<?php
// PHP 8.4: member access on `new` without parentheses.
// Expected output: produced with PHP 8.6.

class Foo
{
    const C = 3;
    public $p = 1;

    public function bar()
    {
        return 2;
    }

    public static function s()
    {
        return 4;
    }
}

echo new Foo()->bar(), new Foo()->p, new Foo()::C, new Foo()::s(), new Foo()?->p, "\n";
echo new class {
    public $x = 7;
}->x, "\n";
$f = new Foo()->bar(...);
echo $f(), "\n";
echo new ArrayObject([1, 2, 3])->count(), "\n";
