<?php
// exceptions and finally across the boundary between compiled code and code made at run time

$nl = str_repeat("\n", count($argv) + 1); // nothing below is known at compile time

class AppError extends RuntimeException {}

function compiled_thrower(string $msg): never { throw new AppError($msg, 7); }
function compiled_calls(callable $f, ...$args) {
    try {
        return $f(...$args);
    } finally {
        echo "compiled finally\n";
    }
}

// compiled code throws, interpreted code catches (and the reverse)
eval($nl . <<<'PHP'
try {
    compiled_thrower('from compiled');
} catch (AppError $e) {
    echo get_class($e), ': ', $e->getMessage(), ' code=', $e->getCode(), "\n";
}
function interp_thrower($why) { throw new InvalidArgumentException("bad $why"); }
PHP);
try {
    $thrower = 'interp_thrower'; // declared at run time: called by name
    $thrower('input');
} catch (InvalidArgumentException $e) {
    echo 'caught in compiled code: ', $e->getMessage(), "\n";
}

// an exception that passes through compiled frames, interpreted frames, and both kinds of finally
eval($nl . <<<'PHP'
function layer(int $depth) {
    try {
        if ($depth === 0) {
            compiled_calls(function () { throw new LogicException('deep'); });
        }
        return compiled_calls('layer', $depth - 1);
    } finally {
        echo "interp finally $depth\n";
    }
}
try {
    layer(2);
} catch (LogicException $e) {
    echo 'caught ', $e->getMessage(), "\n";
}
PHP);

// finally that overrides a return, return inside try with finally, nested rethrow, previous exceptions
eval($nl . <<<'PHP'
function fin_override() { try { return 'try'; } finally { return 'finally'; } }
echo fin_override(), "\n";
function fin_order(array &$log) {
    try { $log[] = 'try'; return count($log); } finally { $log[] = 'finally'; }
}
$log = [];
echo fin_order($log), ' ', implode(',', $log), "\n";

function wrap() {
    try {
        try {
            throw new DomainException('inner');
        } catch (DomainException $e) {
            throw new RuntimeException('outer', 0, $e);
        } finally {
            echo "inner finally\n";
        }
    } catch (RuntimeException $e) {
        return $e->getMessage() . ' <- ' . $e->getPrevious()->getMessage();
    }
}
echo wrap(), "\n";

// multi-catch, catch without a variable, Throwable catches Errors
try { intdiv(1, 0); } catch (DivisionByZeroError | ArithmeticError $e) { echo get_class($e), "\n"; }
try { throw new TypeError('t'); } catch (TypeError) { echo "caught without a variable\n"; }
try { null_fn(); } catch (Throwable $t) { echo get_class($t), ': ', $t->getMessage(), "\n"; }

// break and continue out of try/finally inside loops
$out = [];
foreach ([1, 2, 3, 4] as $i) {
    try {
        if ($i === 2) continue;
        if ($i === 4) break;
        $out[] = "body$i";
    } finally {
        $out[] = "fin$i";
    }
}
echo implode(' ', $out), "\n";

// exceptions from builtins and from interpreted methods called by builtins
class Cmp { public function __invoke($a, $b) { if ($a === 3 || $b === 3) throw new UnexpectedValueException('three'); return $a <=> $b; } }
try { $arr = [5, 3, 1]; usort($arr, new Cmp()); } catch (UnexpectedValueException $e) { echo 'from usort: ', $e->getMessage(), "\n"; }
try { json_decode('{', false, 512, JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo 'json: ', $e->getCode(), "\n"; }

// a custom exception class declared in eval code
class ValidationError extends Exception {
    public function __construct(public readonly string $field) { parent::__construct("invalid $field"); }
}
PHP);
try {
    eval($nl . 'throw new ValidationError("email");');
} catch (Exception $e) { // the class is declared at run time: compiled code catches a parent it knows
    echo get_class($e), ' ', $e->getMessage(), ' field=', $e->field, "\n";
}

// a generator in eval code that throws, and one that catches an exception thrown into it
eval($nl . <<<'PHP'
function gen_fail() { yield 1; throw new OverflowException('gen'); }
try { foreach (gen_fail() as $v) { echo "v=$v\n"; } } catch (OverflowException $e) { echo 'gen threw ', $e->getMessage(), "\n"; }
function gen_catch() { try { yield 1; } catch (Exception $e) { yield 'handled ' . $e->getMessage(); } }
$g = gen_catch();
$g->current();
echo $g->throw(new Exception('x')), "\n";
PHP);

// exceptions raised in an eval'd closure called from compiled code
$risky = eval($nl . 'return function (int $n) { if ($n > 2) throw new LengthException("n=$n"); return $n * 10; };');
foreach ([1, 3] as $n) {
    try {
        echo $risky($n), "\n";
    } catch (LengthException $e) {
        echo 'length: ', $e->getMessage(), "\n";
    }
}

// a parse error in eval code is a ParseError the caller can catch
try {
    eval($nl . 'return 1 +;');
} catch (ParseError $e) {
    echo "ParseError caught\n";
}
echo "end\n";
