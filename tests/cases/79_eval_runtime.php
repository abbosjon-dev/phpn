<?php
// eval() of code made at run time: the interpreter linked into the program (docs/language/eval-include.md).
// The code is built from values the compiler cannot know, so none of it can be compiled ahead of time.

$n = count($argv) + 1; // 2 under the test runner and under php
$op = $n > 1 ? '*' : '+';
$nl = str_repeat("\n", $n); // appended to every code string: nothing here is known at compile time

// expressions, the caller's variables (read and written), new variables
$x = 6;
var_dump(eval($nl . "return \$x $op 7;"));
eval($nl . "\$x += $n; \$fresh = 'made in eval';");
echo $x, ' ', $fresh, "\n";

// functions declared by eval code, called from compiled code (by name, as a callable, through function_exists)
eval($nl . "function ev_add$n(int \$a, int \$b = 10): int { return \$a + \$b; }");
$fn = "ev_add$n";
echo $fn(1), ' ', $fn(1, 2), ' ', call_user_func($fn, 5), ' ', function_exists($fn) ? 'exists' : 'missing', "\n";
echo implode(',', array_map($fn, [1, 2, 3])), "\n";

// compiled functions called from eval code, by-reference parameters both ways
function compiled_twice(int $v): int { return $v * 2; }
function compiled_push(array &$arr, $v): void { $arr[] = $v; }
$list = [3, 1, 2];
eval($nl . 'sort($list); compiled_push($list, compiled_twice(' . $n . ')); preg_match("/(\d+)/", "ab42", $m);');
echo implode(',', $list), ' ', $m[1], "\n";

// control flow, loops, string interpolation, match, closures, static vars, references
$code = <<<'PHP'
$out = [];
for ($i = 0; $i < 5; $i++) {
    if ($i === 1) { continue; }
    if ($i === 4) { break; }
    $out[] = "i=$i";
}
$j = 0;
while (true) { if (++$j >= 3) break; }
do { $j--; } while ($j > 0);
foreach (['a' => 1, 'b' => 2] as $k => $v) { $out[] = "{$k}{$v}"; }
$arr = [1, 2, 3];
foreach ($arr as &$v) { $v *= 10; }
unset($v);
$out[] = implode('-', $arr);
$out[] = match (true) { $j === 0 => 'zero', default => 'other' };
$mul = fn ($a) => $a * $n;
$acc = 0;
$add = function ($a) use (&$acc) { $acc += $a; return $acc; };
$add(5); $add(6);
$out[] = $mul(21) . '/' . $acc;
function ev_counter() { static $c = 0; return ++$c; }
ev_counter(); ev_counter();
$out[] = 'counter ' . ev_counter();
switch ($n) { case 1: $out[] = 'one'; break; case 2: $out[] = 'two'; default: $out[] = 'fall'; }
[$p, [$q, $r]] = [1, [2, 3]];
['k' => $kk] = ['k' => 'kv'];
$out[] = "$p$q$r$kk";
$s = 'abc';
$s .= 'def';
$out[] = $s[1] . strlen($s) . (isset($nope) ? 'set' : 'unset') . (empty($out) ? 'E' : 'N') . ($undefined ?? 'dflt');
return $out;
PHP;
echo implode(' | ', eval($nl . $code)), "\n";

// classes: declared by eval code, used by compiled code; extending compiled classes and interfaces
interface Shape { public function area(): float; }
abstract class Base implements Shape {
    public string $label = 'base';
    protected int $sides = 0;
    public function __construct(string $label) { $this->label = $label; }
    public function describe(): string { return sprintf('%s with %d sides, area %.2f', $this->label, $this->sides, $this->area()); }
    public static function make(...$args): static { return new static(...$args); }
    abstract public function scale(float $f): Shape;
}
eval($nl . <<<PHP
class Square$n extends Base {
    const KIND = 'square';
    public static int \$made = 0;
    protected int \$sides = 4;
    public function __construct(private float \$side = 1.0) { parent::__construct(self::KIND); static::\$made++; }
    public function area(): float { return \$this->side ** 2; }
    public function scale(float \$f): Shape { return new self(\$this->side * \$f); }
    public function __toString(): string { return "Square(" . \$this->side . ")"; }
}
PHP);
$cls = "Square$n";
$sq = new $cls(3);
echo $sq->describe(), "\n";
echo $sq->scale(2)->area(), ' ', $sq instanceof Shape ? 'is Shape' : 'not Shape', ' ', $sq instanceof Base ? 'is Base' : '', "\n";
echo $sq, ' ', $cls::KIND, ' ', $cls::$made, ' ', get_class($sq), ' ', get_parent_class($sq), "\n";
$made = $cls::make(5);
echo $made->area(), ' ', $made->label, ' ', count(get_object_vars($sq)), "\n";
echo json_encode(['sq' => (string)$sq, 'shapes' => array_map(fn (Shape $s) => $s->area(), [$sq, $made])]), "\n";

// a compiled object used inside eval code: properties, methods, $this when eval runs in a method
class Counter {
    private int $count = 0;
    public array $log = [];
    public function run(string $code) { return eval($code); }
    public function bump(int $by = 1): static { $this->count += $by; return $this; }
    public function count(): int { return $this->count; }
}
$c = new Counter();
echo $c->run('$this->bump()->bump(' . $n . '); $this->count += 100; $this->log[] = __CLASS__; return $this->count();'), ' ', $c->log[0], "\n";

// generators, exceptions, finally
eval($nl . <<<'PHP'
function ev_gen($limit) {
    for ($i = 1; $i <= $limit; $i++) { $got = yield $i => $i * $i; if ($got) echo "got $got\n"; }
    yield from ['x' => 'y'];
    return 'done';
}
PHP);
$genFn = 'ev_gen'; // a function declared by eval() is called by name
$gen = $genFn($n + 1);
foreach ($gen as $k => $v) { echo "$k=>$v "; }
echo $gen->getReturn(), "\n";
$g2 = $genFn(2);
$g2->current();
$g2->send('hello');

$r = eval($nl . <<<'PHP'
$log = [];
try {
    try {
        throw new InvalidArgumentException('inner');
    } finally {
        $log[] = 'finally';
    }
} catch (LogicException $e) {
    $log[] = get_class($e) . ':' . $e->getMessage();
}
try {
    intdiv(1, 0);
} catch (DivisionByZeroError $e) {
    $log[] = 'div';
}
function ev_ret() { try { return 'try'; } finally { echo "cleanup\n"; } }
$log[] = ev_ret();
return implode(',', $log);
PHP);
echo $r, "\n";

// exceptions cross the boundary both ways
try {
    eval($nl . 'throw new RuntimeException("from eval " . ' . $n . ');');
} catch (RuntimeException $e) {
    echo 'caught: ', $e->getMessage(), "\n";
}
function compiled_thrower() { throw new LogicException('from compiled'); }
echo eval($nl . 'try { compiled_thrower(); } catch (LogicException $e) { return "eval caught " . $e->getMessage(); }'), "\n";

// parse errors are ParseError, as in PHP
try {
    eval($nl . 'return 1 +' . str_repeat(' ', $n) . ';');
} catch (ParseError $e) {
    echo get_class($e), "\n";
}

// closures made by eval code, called by compiled code; named arguments; spread; nullsafe; static closures
$make = eval($nl . 'return function (string $greeting, string $name = "world", string ...$rest) { return "$greeting, $name" . ($rest ? " +" . count($rest) : "") . "!"; };');
echo $make('Hello'), ' ', eval($nl . 'return $make(name: "phpn", greeting: "Hi");'), ' ', $make(...['Hey', 'you', 'a', 'b']), "\n";
echo eval($nl . 'return str_pad(string: "x", length: 3 + ' . $n . ', pad_string: "-", pad_type: STR_PAD_LEFT);'), "\n";
echo eval($nl . '$o = null; return $o?->foo ?? "nullsafe";'), "\n";
usort($list, eval($nl . 'return static fn ($a, $b) => $b <=> $a;'));
echo implode(',', $list), "\n";

// globals, constants, compact/extract, variable variables, magic constants
$gv = 'global value';
function reads_global(string $nl) { return eval($nl . 'global $gv; return $gv . "!";'); }
echo reads_global($nl), "\n";
const COMPILED_CONST = 'cc';
eval($nl . 'const EV_CONST' . $n . ' = COMPILED_CONST . "+ev"; define("EV_DEFINED", 41 + 1);');
echo constant("EV_CONST$n"), ' ', EV_DEFINED, ' ', PHP_INT_SIZE, ' ', M_PI > 3 ? 'pi' : '', "\n";
echo eval($nl . '$name = "dyn"; $$name = "varvar"; extract(["ex" => "tracted"]); return implode(",", compact("dyn", "ex"));'), "\n";
echo $dyn, ' ', $ex, "\n";
echo eval($nl . 'return __LINE__ . " " . __FUNCTION__ . "|";'), "\n";

// nested eval and eval inside eval'd functions
echo eval($nl . 'return eval($nl . "return " . ' . $n . ' . " * 21;");'), "\n";
eval($nl . 'function ev_inner($c) { return eval($c); }');
echo call_user_func('ev_inner', 'return "inner " . ' . $n . ';'), "\n";

// the same code twice is parsed once (cached); errors in interpreted code
for ($i = 0; $i < 3; $i++) { $t = eval($nl . 'return ($t ?? 0) + ' . $n . ';'); }
echo $t, "\n";
try {
    eval($nl . 'undefined_fn_' . $n . '();');
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    eval($nl . 'new Square' . $n . '("x");');
} catch (TypeError $e) {
    echo 'TypeError', "\n";
}

// files made at run time: include runs them in the interpreter (a cached template, such as a Blade view);
// extract() makes variables the compiled function does not declare, and the included code sees them
function render_file(string $path, array $data): string
{
    ob_start();
    extract($data);
    include $path;
    return ob_get_clean() . ' ' . ($made ?? 'none');
}
$tmp = sys_get_temp_dir() . '/phpn-79-' . getmypid();
@mkdir($tmp);
file_put_contents("$tmp/view.php", '<b><?= htmlspecialchars($title) ?></b><?php foreach ($items as $i): ?>[<?= $i * 2 ?>]<?php endforeach; $made = "made"; ?>');
echo render_file("$tmp/view.php", ['title' => 'A & B', 'items' => [1, 2, 3]]), "\n";
file_put_contents("$tmp/ret.php", '<?php return ["v" => strtoupper("ret")];');
echo json_encode(include "$tmp/ret.php"), ' ', json_encode(include_once "$tmp/ret.php"), ' ', json_encode(include_once "$tmp/ret.php"), "\n";
unlink("$tmp/view.php");
unlink("$tmp/ret.php");
rmdir($tmp);
echo "done\n";
