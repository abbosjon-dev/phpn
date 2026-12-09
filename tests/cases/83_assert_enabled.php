<?php // phpn-test: ini zend.assertions=1
class MyErr extends Exception {}
class A { const B = "5\n"; public static $bar = 1; }
function rundyn() { global $dyn; return eval($dyn); }
function side() { echo "side effect\n"; return false; }
$a = 3; $o = new stdClass; $o->p = [1];
$dyn = 'assert($q === [1, "a" => 2.0, -1 => .5], );' . str_repeat(' ', strlen((string)$a) - 1);
$tests = [
    fn() => assert($a > 5),
    fn() => assert(side()),
    fn() => assert(false, 'custom message'),
    fn() => assert($a === 1.0 && !$o->p[0] || strlen("x$a\n\"") == 2 * (1 + 2), ),
    fn() => assert(new MyErr('obj') instanceof A, new MyErr('thrown instead')),
    fn() => assert(in_array($a, [1, 2, 'k' => -3.5], true) ?: null),
    fn() => assert(isset($o->q) or empty($o->p), null),
    fn() => assert((int)'5' . PHP_EOL === A::B ?? A::$bar),
    fn() => assert($o->p[0]++ > 4 + -2 ** 2 - (1e100 <=> 7E-10)),
    fn() => assert(eval('return false;')),
    fn() => assert(true),
    fn() => eval('assert(1 > 2);'),
    fn() => eval('assert($x = 0, "in eval");'),
    'rundyn',
    fn() => assert(fn($x) => $x, 'closures are true'),
    fn() => assert(!array_map(fn($v) => $v * 2, [1])),
];
foreach ($tests as $i => $t) {
    try {
        var_dump($t());
    } catch (Throwable $e) {
        echo get_class($e), ' (', $e->getCode(), '): ', $e->getMessage(), "\n";
    }
}
var_dump(ini_get('zend.assertions'));
var_dump(ini_set('zend.assertions', 0));
try { var_dump(assert(side())); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
var_dump(ini_set('zend.assertions', 1));
var_dump(ini_set('zend.assertions', -1));
try { assert(1 == 2); } catch (AssertionError $e) { echo $e->getTraceAsString(), "\n"; }
assert(false && "uncaught");
