<?php
// define()/defined()/constant() with run-time names, polyfills: if (!function_exists('f')) { function f() {} }

$n = 'PHP_EOL'; var_dump(defined($n), constant($n) === "\n");
define('FOO_' . 'BAR', 5); $c = 'FOO_BAR'; var_dump(constant($c), FOO_BAR, defined('FOO_BAR'));
var_dump(define('FOO_BAR', 6));
const LIT = 'lit';
define('DEF', [1, 2]);
foreach (['LIT', 'DEF', 'E_ALL', 'NOPE', 'M_PI', 'true'] as $k) {
    echo $k, ': ';
    var_dump(defined($k));
}
var_dump(constant('LIT'), constant('DEF'));
class Cfg { const A = 'a'; public const B = [1]; }
class Sub extends Cfg {}
var_dump(constant('Cfg::A'), constant('Sub::B'), defined('Cfg::A'), defined('Cfg::Z'), defined('Nope::A'));
try { constant('NOPE'); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { constant('Cfg::Z'); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
if (!defined('LATE')) { define('LATE', 'late'); }
if (!defined('LATE')) { define('LATE', 'again'); }
echo LATE, "\n";
var_dump(@define('PHP_EOL', 'x'));
var_dump(GLOB_NOSORT > 0 || GLOB_NOSORT === 0);
if (!function_exists('myf')) { function myf() { return 1; } }
var_dump(myf());

if (!function_exists('greet')) {
    function greet() { return 'polyfill'; }
}
function greet() { return 'real'; }
if (!function_exists('greet')) {
    function greet() { return 'polyfill2'; }
}
echo greet(), "\n";
if (!function_exists('str_contains')) {
    function str_contains($h, $n) { return false; }
}
var_dump(str_contains('abc', 'b'));
if (!function_exists('only_cond')) {
    function only_cond() { return 'cond'; }
}
echo only_cond(), "\n";
var_dump(function_exists('greet'), function_exists('nope'));
