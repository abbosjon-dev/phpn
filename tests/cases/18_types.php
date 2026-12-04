<?php
require_once __DIR__ . '/inc/strict_lib.php';

function i(int $x) { var_dump($x); }
function f(float $x) { var_dump($x); }
function s(string $x) { var_dump($x); }
function b(bool $x) { var_dump($x); }
function u(int|string|null $x) { var_dump($x); }
function u2(array|bool|float|Countable|null $x) { var_dump($x); }
function u3(?int $x) { var_dump($x); }
function u4(int|float $x) { var_dump($x); }
function defnull(int $x = null) { var_dump($x); }
function cls(Countable|iterable $x): iterable { return $x; }
function obj(object $o): string { return get_class($o); }
function cb(callable $c): mixed { return $c(3); }
function r(): int { return "5"; }
function rn(): ?int { }
function rv(): void { return; }
function nv(): never { throw new RuntimeException("never"); }
class Point { public function __construct(public int $x = 0, public ?float $y = null) {} public function __toString(): string { return "($this->x)"; } }
class Q { public int $n = 0; public ?string $s = null; public array|bool $ab = false; public Point $p; public function set($v) { $this->n = $v; return $this->n; } }

$tests = [
    fn() => i("5"), fn() => i(5.0), fn() => i(true), fn() => i("abc"), fn() => i(null), fn() => i(" 7"), fn() => i([]),
    fn() => f(5), fn() => f("2.5"), fn() => s(12), fn() => s(1.5), fn() => s(true), fn() => s(new Point(3)), fn() => b(0), fn() => b("x"),
    fn() => u([]), fn() => u(1.5), fn() => u2("x"), fn() => print(get_class(new ArrayObjectLike()) . "\n"), fn() => u3("a"), fn() => u3(null),
    fn() => u4("5"), fn() => u4("5.5"), fn() => u4("1e3"), fn() => defnull(), fn() => defnull(null),
    fn() => var_dump(cls([1])), fn() => cls("x"), fn() => var_dump(obj(new Point)), fn() => obj("Point"), fn() => var_dump(cb('abs')), fn() => cb('missing_function'),
    fn() => var_dump(r()), fn() => rn(), fn() => var_dump(rv()), fn() => nv(),
    fn() => var_dump(strict_int(5)), fn() => strict_int("5"), fn() => var_dump(strict_float(5)), fn() => strict_ret(),
    function () { $q = new Q; $q->n = "7"; var_dump($q->n); $q->n = "x"; },
    function () { $q = new Q; $q->s = 5; var_dump($q->s); $q->ab = "z"; var_dump($q->ab); $q->ab = 1.5; var_dump($q->ab); },
    function () { $q = new Q; var_dump($q->set("12")); $q->set([]); },
    function () { $q = new Q; $q->p = new Point(1); echo $q->p, "\n"; $q->p = "point"; },
    fn() => new Point("3", "4.5"), fn() => var_dump(get_object_vars(new Point("3", "4.5"))), fn() => new Point("three"),
    fn() => var_dump((fn(int ...$n): int => array_sum($n))(1, "2", 3.0)), fn() => (fn(int ...$n) => 0)(1, "x"),
    fn() => var_dump(array_map(fn(int $x): string => $x * 2, ["1", "2"])),
];
class ArrayObjectLike implements Countable { public function count(): int { return 0; } }
foreach ($tests as $k => $t) {
    try { $t(); } catch (TypeError $e) { echo "$k: ", get_class($e), ": ", $e->getMessage(), "\n"; } catch (Exception $e) { echo "$k: ", get_class($e), ": ", $e->getMessage(), "\n"; }
}
