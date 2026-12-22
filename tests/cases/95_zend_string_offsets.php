<?php
// string offsets: what PHP allows and the errors it throws for the rest
function show(callable $f): void
{
    try {
        $f();
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

$s = 'abc';
$s[1] = 'X';
var_dump($s);
$e = '';
var_dump($e[3] = 'z', $e);

show(function () { $s = 'abc'; $s['wrong'] = 'f'; });
show(function () { $s = 'abc'; $s[0][0] = 'f'; });
show(function () { $s = 'abc'; $s[] = 'f'; });
show(function () { $s = 'abc'; $s[0] .= 'f'; });
show(function () { $s = 'abc'; $s[0]++; });
show(function () { $s = 'abc'; $r = &$s[0]; });
show(function () { $s = 'abc'; unset($s[0]); });
show(function () { $i = 5; unset($i[0]); echo "no error for unset on an int\n"; });
show(function () { $s = 'abc'; $s[0]->p = 1; });

function &counter(): array
{
    static $a = [];
    return $a;
}
counter()['n'] = 1;
counter()['m'] = 2;
var_dump(counter());
