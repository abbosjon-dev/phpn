<?php
class M {
    public static function __callStatic($n, $a) { return "static:$n"; }
    public function __call($n, $a) { return "inst:$n"; }
}
class U extends M {}
function queries($fn) { return $fn(); }
echo queries(function () { return U::withCount('x'); }), "\n";
echo queries(fn () => U::withCount('x')), "\n";
echo U::withCount('x'), "\n";
class C { function t() { return (function () { return U::foo(); })(); } }
echo (new C)->t(), "\n";
