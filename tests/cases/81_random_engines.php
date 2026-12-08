<?php
use Random\Randomizer;
use Random\Engine\Mt19937;
use Random\Engine\PcgOneseq128XslRr64;
use Random\Engine\Xoshiro256StarStar;
use Random\IntervalBoundary;

foreach ([new Mt19937(42), new PcgOneseq128XslRr64(42), new Xoshiro256StarStar(42),
          new PcgOneseq128XslRr64(str_repeat("\x01\x02", 8)), new Xoshiro256StarStar(str_repeat("abcd", 8))] as $engine) {
    echo get_class($engine), "\n";
    $r = new Randomizer($engine);
    echo bin2hex($engine->generate()), "\n";
    echo $r->nextInt(), ' ', $r->getInt(1, 100), ' ', $r->getInt(PHP_INT_MIN, PHP_INT_MAX), ' ', $r->getInt(-5, 5), ' ', $r->getInt(0, 1 << 40), "\n";
    echo bin2hex($r->getBytes(13)), "\n";
    var_dump($r->nextFloat(), $r->getFloat(0, 1), $r->getFloat(-10.5, 3.25, IntervalBoundary::ClosedClosed),
        $r->getFloat(1, 2, IntervalBoundary::OpenClosed), $r->getFloat(-1e10, -1e9, IntervalBoundary::OpenOpen));
    echo implode(',', $r->shuffleArray(range(1, 10))), "\n";
    print_r($r->shuffleArray(['a' => 1, 'b' => 2, 'c' => 3]));
    echo $r->shuffleBytes('Hello, World!'), "\n";
    print_r($r->pickArrayKeys(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5], 2));
    print_r($r->pickArrayKeys(range(10, 30), 15));
    print_r($r->pickArrayKeys(['x' => 1, 'y' => 2], 1));
    echo $r->getBytesFromString('abcdef', 20), ' ', $r->getBytesFromString('0123456789abcdefghijklmnopqrstuvwxyz', 16), ' ',
        strlen($r->getBytesFromString(str_repeat('xyz', 100), 10)), "\n";
}

// mt_rand compatibility
mt_srand(7);
$a = [mt_rand(), mt_rand(1, 6), mt_rand(1, 1000000)];
$r = new Randomizer(new Mt19937(7));
$b = [$r->nextInt(), $r->getInt(1, 6), $r->getInt(1, 1000000)];
var_dump($a === $b);

// jumps
$p = new PcgOneseq128XslRr64(1);
$p->jump(1000);
echo bin2hex($p->generate()), "\n";
$x = new Xoshiro256StarStar(1);
$x->jump();
echo bin2hex($x->generate()), "\n";
$x->jumpLong();
echo bin2hex($x->generate()), "\n";

// clone keeps an independent state
$m = new Mt19937(3);
$m->generate();
$c = clone $m;
echo bin2hex($m->generate()), ' ', bin2hex($c->generate()), "\n";

// serialization
$s = serialize(new Xoshiro256StarStar(5));
echo $s, "\n";
$u = unserialize($s);
echo bin2hex($u->generate()), "\n";
$s = serialize(new Randomizer(new PcgOneseq128XslRr64(9)));
echo $s, "\n";
echo unserialize($s)->getInt(1, 1000), "\n";
$mt = serialize(new Mt19937(1));
echo strlen($mt), ' ', md5($mt), "\n";
print_r(new PcgOneseq128XslRr64(77));

// a user engine
final class Counter implements Random\Engine
{
    private int $n = 0;
    public function generate(): string
    {
        return pack('V', ++$this->n * 2654435761);
    }
}
$r = new Randomizer(new Counter());
echo $r->getInt(1, 100), ' ', $r->nextInt(), ' ', bin2hex($r->getBytes(10)), ' ', implode(',', $r->shuffleArray([1, 2, 3, 4, 5])), "\n";
var_dump($r->nextFloat());

final class ThreeBytes implements Random\Engine
{
    private int $n = 0;
    public function generate(): string
    {
        return substr(md5((string)$this->n++, true), 0, 3);
    }
}
$r = new Randomizer(new ThreeBytes());
echo $r->getInt(0, 1 << 50), ' ', $r->getInt(1, 10), ' ', bin2hex($r->getBytes(7)), "\n";

// errors
$r = new Randomizer(new Mt19937(1));
foreach ([
    fn () => $r->getInt(5, 1),
    fn () => $r->getBytes(0),
    fn () => $r->getFloat(1, 1),
    fn () => $r->getFloat(NAN, 1),
    fn () => $r->getFloat(1, INF),
    fn () => $r->getFloat(2, 1, IntervalBoundary::ClosedClosed),
    fn () => $r->getFloat(1.0, 1.0000000000000002, IntervalBoundary::OpenOpen),
    fn () => $r->pickArrayKeys([], 1),
    fn () => $r->pickArrayKeys([1, 2], 3),
    fn () => $r->getBytesFromString('', 1),
    fn () => $r->getBytesFromString('a', 0),
    fn () => new PcgOneseq128XslRr64('short'),
    fn () => new Xoshiro256StarStar(str_repeat("\0", 32)),
    fn () => new Mt19937(1, 5),
    fn () => (new PcgOneseq128XslRr64(1))->jump(-1),
    fn () => (new Randomizer(new class implements Random\Engine { public function generate(): string { return ''; } }))->nextInt(),
] as $f) {
    try {
        $f();
        echo "no error\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
var_dump((new Randomizer(new Mt19937(1)))->getFloat(1.0, 1.0000000000000002, IntervalBoundary::ClosedClosed));
var_dump($r->engine instanceof Mt19937, new Randomizer() instanceof Randomizer); // random-ok
$r = new Randomizer(new Mt19937(5, MT_RAND_PHP));
echo $r->getInt(1, 100), ' ', $r->getInt(1, 1000), ' ', $r->nextInt(), ' ', bin2hex($r->engine->generate()), "\n";
print_r(new Mt19937(3));
