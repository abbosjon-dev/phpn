<?php
// flexible heredoc / nowdoc bodies, declare blocks, duplicate constants, eval() errors
var_dump(<<<END
    a

   END);
var_dump(<<<'END'
      x
     y
    END);
var_dump(eval("return <<<END\n \n  END;"));
var_dump(eval("return <<<END\r    a\r\r    b\r    END;") === "a\r\rb");

declare(ticks=1) {
    echo "in a declare block\n";
}
declare(ticks=1):
    echo "in an enddeclare block\n";
enddeclare;

const ONE = 1;
const ONE = 2;
var_dump(ONE);

try {
    eval("\n\nFOO BAR");
} catch (ParseError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
try {
    eval("final final class Z {}");
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
try {
    eval('return "$a[\'x\']";');
} catch (ParseError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}

class Ex extends Exception {}
foreach ([fn () => new Exception([]), fn () => new Exception('m', 'x'), fn () => new Error('m', 0, 5),
    fn () => new ErrorException('m', 0, 1, 'f', 1, 'bad'), fn () => new Ex(new class { function __toString() { return 'str'; } })] as $f) {
    try {
        $x = $f();
        echo get_class($x), ' ', $x->getMessage(), "\n";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
}
try {
    throw new class {};
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
