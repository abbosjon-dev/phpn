<?php
// Lazy proxies (PHP 8.4): ReflectionClass::newLazyProxy(); after initialization every property access goes to the
// real instance the factory returned

/** var_dump() without object ids (they differ between PHP and phpn) */
function dump(mixed ...$vs): void
{
    ob_start();
    var_dump(...$vs);
    echo preg_replace('/#\d+/', '#N', ob_get_clean());
}

class Service
{
    public array $calls = [];
    private int $count = 0;

    public function __construct(public readonly string $name)
    {
        echo "Service::__construct($name)\n";
    }

    public function call(string $what): int
    {
        $this->calls[] = $what;
        return ++$this->count;
    }

    public function count(): int
    {
        return $this->count;
    }
}

$r = new ReflectionClass(Service::class);
$made = [];
$proxy = $r->newLazyProxy(function (Service $p) use (&$made) {
    echo "factory\n";
    return $made[] = new Service('real');
});

echo "-- uninitialized\n";
dump($proxy);
var_dump($r->isUninitializedLazyObject($proxy), $proxy instanceof Service);

echo "-- a property read initializes it\n";
echo $proxy->name, "\n";
var_dump($r->isUninitializedLazyObject($proxy));
dump($proxy);

echo "-- methods run on the proxy, properties are the instance's\n";
echo $proxy->call('a'), $proxy->call('b'), "\n";
$real = $made[0];
var_dump($real->calls, $real->count(), $proxy->count());
$proxy->calls[] = 'c';
var_dump(count($real->calls), isset($proxy->calls));
unset($proxy->calls);
var_dump(isset($real->calls));
var_dump($r->initializeLazyObject($proxy) === $real, $r->initializeLazyObject($proxy) === $proxy);

echo "-- what goes to the instance\n";
$p2 = $r->newLazyProxy(fn () => new Service('second'));
var_dump(get_object_vars($p2));
echo json_encode($p2), "\n";
echo serialize($p2), "\n";
var_export($p2);
echo "\n";
var_dump((array)$p2 == (array)$r->initializeLazyObject($p2));
foreach ($p2 as $k => $v) {
    echo "$k: ", json_encode($v), "\n";
}
print_r($p2);
echo "\n";

echo "-- clone: a new proxy for a clone of the instance\n";
$c = clone $p2;
$c->calls = ['cloned'];
var_dump($p2->calls, $c->calls, $r->isUninitializedLazyObject($c));
dump($c);

echo "-- comparison initializes\n";
$x = $r->newLazyProxy(fn () => new Service('same'));
$y = $r->newLazyProxy(fn () => new Service('same'));
var_dump($x == $y, $x == new Service('other'));

echo "-- the factory's result is checked\n";
class Other
{
}
class SubService extends Service
{
}
class WiderService extends Service
{
    public int $more = 0;
}
foreach ([
    fn () => 'not an object',
    fn () => new Other(),
    fn () => $r->newLazyGhost(fn () => null),
] as $factory) {
    $p = $r->newLazyProxy($factory);
    try {
        $p->name;
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    var_dump($r->isUninitializedLazyObject($p));
}
$sub = (new ReflectionClass(SubService::class))->newLazyProxy(fn () => new Service('parent class'));
echo $sub->name, ' ', get_class($sub), "\n";
$wide = (new ReflectionClass(WiderService::class))->newLazyProxy(fn () => new Service('narrower'));
try {
    $wide->name;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}

echo "-- a failed factory leaves the proxy lazy\n";
$tries = 0;
$p = $r->newLazyProxy(function () use (&$tries) {
    if (++$tries === 1) {
        throw new RuntimeException('try again');
    }
    return new Service("try $tries");
});
try {
    $p->call('x');
    echo $p->name;
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
var_dump($r->isUninitializedLazyObject($p));
echo $p->name, "\n";

echo "-- resetAsLazyProxy, proxy of a proxy\n";
$inner = new Service('inner');
$outer = $r->newLazyProxy(fn () => $inner);
$r->initializeLazyObject($outer);
$r->resetAsLazyProxy($inner, fn () => new Service('innermost'));
var_dump($r->isUninitializedLazyObject($inner));
echo $outer->name, "\n";
dump($outer);

echo "-- serialize with SKIP_INITIALIZATION_ON_SERIALIZE\n";
class Cfg
{
    public string $env = 'prod';
    public ?int $port = null;
}
$cr = new ReflectionClass(Cfg::class);
$cfg = $cr->newLazyGhost(function (Cfg $c) {
    echo "init cfg\n";
    $c->port = 80;
}, ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE);
$cr->getProperty('env')->skipLazyInitialization($cfg);
echo serialize($cfg), "\n";
var_dump($cr->isUninitializedLazyObject($cfg));
$cfg2 = $cr->newLazyProxy(fn () => new Cfg());
echo serialize($cfg2), "\n";
echo "end\n";
