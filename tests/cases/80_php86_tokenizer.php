<?php
// token_get_all() with the PHP 8.4-8.6 tokens and PHP 8.6's token ids.
// Expected output: produced with PHP 8.6.

$src = '<?php
class A {
    public private(set) int $x { get => __PROPERTY__; }
    protected(set) string $y;
}
$v = 1 |> f(...);
(void) g();
(int) $z;
$o?->p;
A::B;
#[Deprecated] function h(?string $s = null) {}
';
foreach (token_get_all($src) as $t) {
    if (is_array($t) && $t[0] === T_WHITESPACE) {
        continue;
    }
    echo is_array($t) ? token_name($t[0]) . ' ' . json_encode($t[1]) . ' @' . $t[2] : json_encode($t), "\n";
}
var_dump(T_PIPE, T_VOID_CAST, T_PUBLIC_SET, T_PROTECTED_SET, T_PRIVATE_SET, T_PROPERTY_C, T_DOUBLE_COLON === T_PAAMAYIM_NEKUDOTAYIM);
var_dump(token_name(T_STRING), token_name(T_PIPE));
