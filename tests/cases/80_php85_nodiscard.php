<?php
// PHP 8.5 #[\NoDiscard] and the (void) cast: E_USER_WARNING when a call's result is thrown away.
// Expected output: produced with PHP 8.6.

set_error_handler(function (int $no, string $str) {
    echo "[$no] $str\n";
    return true;
});

#[\NoDiscard]
function c()
{
    echo "c runs\n";
    return 3;
}

#[\NoDiscard("the result matters")]
function d()
{
    return 4;
}

class K
{
    #[\NoDiscard]
    public static function s()
    {
        return 8;
    }

    #[\NoDiscard(message: 'use the new instance')]
    public function with()
    {
        return clone $this;
    }

    public function t()
    {
        $this->with();
        (void)$this->with();
    }
}

c();
d();
(void)c();
(void) d();
$x = c();
echo $x + d(), "\n";
K::s();
(new K())->t();
if (c()) {
    echo "used\n";
}
echo "done\n";
