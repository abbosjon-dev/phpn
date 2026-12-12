<?php
// phpn-test: web-release-opt
// __destruct timing that depends on what the frames hold: objects passed to functions and returned from them,
// temporaries in arguments, gc_collect_cycles() inside functions (the stale copies the C compiler leaves in a frame
// must not keep them: Windows x64 passes and returns these values through memory, WebAssembly through its stack)

class R
{
    public $peer = null;
    public function __construct(public string $n) { echo "open {$this->n}\n"; }
    public function __destruct() { echo "close {$this->n}\n"; }
    public function name(): string { return $this->n; }
}

function make(string $n): R { return new R($n); }
function nameOf(R $r): string { return $r->name(); }
function pass(R $r): R { return $r; }

// a returned object used once, then dropped
echo nameOf(make('t1')), "\n";
echo "after t1\n";
// an argument temporary
echo strlen(nameOf(new R('t2'))), "\n";
echo "after t2\n";
// through two calls, kept in a variable, then overwritten
$k = pass(pass(make('kept')));
echo "kept {$k->n}\n";
$k = make('kept2');
echo "after overwrite\n";
$k = null;
echo "after null\n";

// cycles collected inside a function, while the caller's frames hold other objects
function cycles(int $n): int
{
    for ($i = 0; $i < $n; $i++) {
        $a = new R("c$i-a");
        $b = new R("c$i-b");
        $a->peer = $b;
        $b->peer = $a;
    }
    $a = $b = null;
    return gc_collect_cycles();
}
$outer = new R('outer');
echo "freed ", cycles(1), "\n";
echo "outer still {$outer->n}\n";

// a method on a temporary, in a nested call
class Factory
{
    public static function build(string $n): R { $r = new R($n); return $r; }
}
echo Factory::build('f1')->name(), "\n";
echo "after f1\n";

// recursion: each level's argument dropped when the level returns
function chain(int $d, R $r): string
{
    return $d === 0 ? $r->name() : chain($d - 1, new R("lvl$d")) . '<' . $r->name();
}
echo chain(2, new R('root')), "\n";
echo "after chain\n";
$outer = null;
echo "end\n";
