<?php
// "eval": "interpreter" in phpn.json: functions and classes declared by eval()'d code are named directly in compiled
// code (looked up when the code runs), and the interpreter is linked in without a build warning.

interface Plugin { public function run(int $x): int; }

$code = str_repeat("\n", count($argv));  // not known at build time
eval($code . '
function plugin_double(int $x): int { return $x * 2; }
class TimesThree implements Plugin {
    public const NAME = "x3";
    public static int $runs = 0;
    public function run(int $x): int { self::$runs++; return $x * 3; }
    public static function make(): static { return new static(); }
}
');

echo plugin_double(21), "\n";
$p = new TimesThree();
echo $p->run(5), ' ', TimesThree::NAME, ' ', TimesThree::make()->run(1), ' ', TimesThree::$runs, "\n";
echo $p instanceof TimesThree ? 'instance' : 'no', ' ', $p instanceof Plugin ? 'plugin' : 'no', "\n";
echo implode(',', array_map('plugin_double', [1, 2, 3])), "\n";
try {
    not_declared_anywhere();
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
try {
    new NoSuchClass();
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
