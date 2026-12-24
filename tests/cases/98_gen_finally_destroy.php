<?php
// phpn-test: web-jspi-only (ASYNCIFY: dead wasm locals keep a dropped generator; its finally blocks run later)
// a generator dropped while it is suspended inside try/finally runs its pending finally blocks (not its catch blocks)
// at once: unset, overwrite, the end of the function that held it, a generator method of an object

function gen(string $name) {
    try {
        try {
            echo "$name: before yield\n";
            yield 1;
            echo "$name: after yield\n";
        } catch (Throwable $e) {
            echo "$name: catch (not run)\n";
        } finally {
            echo "$name: inner finally\n";
        }
        echo "$name: after inner try (not run)\n";
    } finally {
        echo "$name: outer finally\n";
    }
}

$g = gen('unset');
$g->current();
unset($g);
echo "after unset\n";

$g = gen('overwrite');
$g->current();
$g = null;
echo "after overwrite\n";

function holder(): void {
    $g = gen('local');
    $g->current();
    echo "holder returns\n";
}
holder();
echo "after holder\n";

// not started, or finished: nothing runs
$g = gen('never started');
unset($g);
$g = gen('finished');
foreach ($g as $v) {
}
unset($g);
echo "after finished\n";

// suspended outside the try: nothing runs
function outside() {
    yield 0;
    try {
        yield 1;
    } finally {
        echo "outside: finally (not run)\n";
    }
}
$g = outside();
$g->current();
unset($g);
echo "after outside\n";

// a generator method: $this is still there in the finally block
class Task
{
    public function __construct(private string $name) {}
    public function run() {
        try {
            yield 1;
            yield 2;
        } finally {
            echo "Task {$this->name}: cleanup\n";
        }
    }
}
$t = new Task('a');
$r = $t->run();
$r->next();
echo "current: ", $r->current(), "\n";
$r = null;
echo "after task\n";

// a generator closure
$c = function () {
    try {
        yield 'x';
    } finally {
        echo "closure: finally\n";
    }
};
$g = $c();
$g->current();
unset($g);

// the finally block reads the generator's locals and arguments
function sum(array $xs) {
    $total = 0;
    try {
        foreach ($xs as $x) {
            $total += $x;
            yield $total;
        }
    } finally {
        echo "sum: stopped at total $total of ", count($xs), " values\n";
    }
}
foreach (sum([1, 2, 3, 4]) as $t) {
    if ($t > 2) {
        break;
    }
}
echo "after break\n";

// still suspended at the end of the script: the finally block runs at shutdown
$left = gen('shutdown');
$left->current();
echo "end of script\n";
