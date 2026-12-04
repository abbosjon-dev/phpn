<?php
class ValidationError extends InvalidArgumentException
{
    public function __construct(string $message, private string $field)
    {
        parent::__construct($message, 422);
    }
    public function getField(): string { return $this->field; }
}

function validate(array $user): void
{
    if (!isset($user['name'])) throw new ValidationError("Name is required", 'name');
    if ($user['age'] < 18) throw new RangeException("Too young: {$user['age']}");
    echo "OK: {$user['name']}\n";
}

foreach ([['name' => 'Ali', 'age' => 20], ['age' => 30], ['name' => 'Vali', 'age' => 10]] as $u) {
    try {
        validate($u);
    } catch (ValidationError $e) {
        echo get_class($e), ": ", $e->getMessage(), " (", $e->getField(), ", ", $e->getCode(), ")\n";
    } catch (LogicException | RuntimeException $e) {
        echo "Other: ", get_class($e), " - ", $e->getMessage(), "\n";
    } finally {
        echo "finally\n";
    }
}

function f($n) {
    try {
        if ($n == 0) return "zero";
        if ($n == 1) throw new Exception("one");
        return "other";
    } catch (Exception $e) {
        return "caught: " . $e->getMessage();
    } finally {
        echo "[f($n) finally] ";
    }
}
echo f(0), "\n", f(1), "\n", f(2), "\n";

// nested and rethrow
try {
    try {
        throw new RuntimeException("inner", 5);
    } catch (RuntimeException $e) {
        echo "inner caught\n";
        throw new LogicException("outer", 0, $e);
    } finally {
        echo "inner finally\n";
    }
} catch (Exception $e) {
    echo $e->getMessage(), " <- ", $e->getPrevious()->getMessage(), " ", $e->getPrevious()->getCode(), "\n";
}

// runtime errors are exceptions too
try { echo intdiv(1, 0); } catch (DivisionByZeroError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo 1 % 0; } catch (DivisionByZeroError $e) { echo $e->getMessage(), "\n"; }
try { $x = null; $x->method(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { echo "abc" * 2; } catch (TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo match(99) { 1 => 'a' }; } catch (\UnhandledMatchError $e) { echo $e->getMessage(), "\n"; }
try { $cls = "DateTimeMissing"; new $cls(); } catch (Error $e) { echo "Error: ", $e->getMessage(), "\n"; } catch (Throwable $t) { echo "throwable\n"; }

// finally with break/continue inside a loop
for ($i = 0; $i < 4; $i++) {
    try {
        if ($i == 1) continue;
        if ($i == 3) break;
        echo "i=$i ";
    } finally {
        echo "(fin $i) ";
    }
}
echo "\n";

// throw as an expression
function name(?string $s): string { return $s ?? throw new InvalidArgumentException("null"); }
try { echo name("Ali"), " "; echo name(null); } catch (InvalidArgumentException $e) { echo "error: ", $e->getMessage(), "\n"; }

// exception object
$e = new Exception("message", 42);
echo $e->getMessage(), " ", $e->getCode(), " ", $e->getLine(), " ", basename($e->getFile()), " ", $e instanceof Throwable ? "throwable" : "", "\n";
$lines = explode("\n", (string)$e);
echo str_replace(__FILE__, 'FILE', $lines[0]), "\n";

class Resource
{
    public static array $log = [];
    public function __construct(private string $name) { self::$log[] = "opened:$name"; }
    public function use(bool $fail) { if ($fail) throw new RuntimeException("$this->name failed"); return "$this->name worked"; }
}
function process(bool $fail) {
    $r = new Resource($fail ? 'B' : 'A');
    try {
        return $r->use($fail);
    } finally {
        Resource::$log[] = "closed";
    }
}
echo process(false), "\n";
try { process(true); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
echo implode(",", Resource::$log), "\n";

$count = 0;
function recurse($n) { global $count; $count++; if ($n == 0) throw new OverflowException("bottom"); try { recurse($n - 1); } finally { } }
try { recurse(50); } catch (OverflowException $e) { echo "depth $count\n"; }
echo "end\n";
throw new LogicException("uncaught");
