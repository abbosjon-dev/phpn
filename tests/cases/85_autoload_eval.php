<?php
// an autoloader that eval()s classes: also reached by static references to classes the program does not declare
spl_autoload_register(function (string $c) {
    echo "autoload($c)\n";
    if (str_starts_with($c, 'Gen')) {
        eval("class $c { public function hi() { return 'hi from ' . static::class; } }");
    }
});
$n = 'GenOne';
echo (new $n)->hi(), "\n";
echo (new GenTwo)->hi(), "\n";
echo GenThree::class, "\n";
var_dump(class_exists('GenFour'));
eval('$x = new GenFive; echo $x->hi(), "\n"; var_dump(class_exists("Nope"));');
var_dump($x instanceof GenFive);
try { new NotGen(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
