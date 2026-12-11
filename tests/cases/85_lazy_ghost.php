<?php
// Lazy ghosts (PHP 8.4): ReflectionClass::newLazyGhost() and what initializes them

/** var_dump() without object ids (they differ between PHP and phpn) */
function dump(mixed ...$vs): void
{
    ob_start();
    var_dump(...$vs);
    echo preg_replace('/#\d+/', '#N', ob_get_clean());
}

class User
{
    public int $id;
    public string $name = 'nobody';
    protected array $roles = [];
    private ?string $secret = null;

    public function __construct(int $id, string $name)
    {
        echo "User::__construct($id)\n";
        $this->id = $id;
        $this->name = $name;
        $this->roles = ['admin'];
        $this->secret = 's3cret';
    }

    public function label(): string
    {
        return "#{$this->id} {$this->name} (" . implode(',', $this->roles) . ')';
    }

    public function hasSecret(): bool
    {
        return $this->secret !== null;
    }
}

$r = new ReflectionClass(User::class);
$make = fn (int $id) => $r->newLazyGhost(function (User $u) use ($id) {
    echo "init $id\n";
    $u->__construct($id, "user$id");
});

echo "-- creation does not initialize\n";
$u = $make(1);
dump($u);
var_dump($r->isUninitializedLazyObject($u), $u instanceof User, get_class($u));
echo "method call: ";
echo $u->label(), "\n";
var_dump($r->isUninitializedLazyObject($u), $u->hasSecret());
dump($u);
var_dump($r->getLazyInitializer($u));

echo "-- each kind of access initializes\n";
$u = $make(2);
echo $u->name, "\n";
$u = $make(3);
$u->name = 'renamed';
echo $u->label(), "\n";
$u = $make(4);
var_dump(isset($u->id));
$u = $make(5);
unset($u->name);
var_dump(isset($u->name), $u->id);
$u = $make(6);
foreach ($u as $k => $v) {
    echo "$k => ", json_encode($v), "\n";
}
$u = $make(7);
var_dump(get_object_vars($u));
$u = $make(8);
echo json_encode($u), "\n";
$u = $make(9);
echo str_replace("\0", '~', serialize($u)), "\n";
$u = $make(10);
var_export($u);
echo "\n";
$u = $make(11);
$c = clone $u;
var_dump($r->isUninitializedLazyObject($u), $r->isUninitializedLazyObject($c), $c->id);
$a = $make(12);
$b = $make(12);
var_dump($a == $b);
$u = $make(13);
echo "(array) does not: ", count((array)$u), "\n";
var_dump($r->isUninitializedLazyObject($u));
print_r($u);
echo "\n";

echo "-- properties set without initializing\n";
$u = $make(20);
$r->getProperty('name')->skipLazyInitialization($u);
echo $u->name, "\n";
$r->getProperty('id')->setRawValueWithoutLazyInitialization($u, 99);
echo $u->id, "\n";
var_dump($r->isUninitializedLazyObject($u), $r->getProperty('id')->isLazy($u), $r->getProperty('roles')->isLazy($u));
dump($u);
try {
    $r->getProperty('id')->setRawValueWithoutLazyInitialization($u, []);
} catch (TypeError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
echo $u->label(), "\n";

echo "-- every property set: no longer lazy\n";
class Point
{
    public function __construct(public int $x = 0, public int $y = 0)
    {
    }
}
$pr = new ReflectionClass(Point::class);
$p = $pr->newLazyGhost(function () {
    echo "never\n";
});
$pr->getProperty('x')->setRawValueWithoutLazyInitialization($p, 3);
var_dump($pr->isUninitializedLazyObject($p));
$pr->getProperty('y')->skipLazyInitialization($p);
var_dump($pr->isUninitializedLazyObject($p));
dump($p);

echo "-- markLazyObjectAsInitialized, initializeLazyObject\n";
class Pair
{
    public int $x = 10;
    public ?int $y;
}
$qr = new ReflectionClass(Pair::class);
$q = $qr->newLazyGhost(function () {
    echo "never\n";
});
var_dump($qr->markLazyObjectAsInitialized($q) === $q, $qr->isUninitializedLazyObject($q), $q->x, isset($q->y));
$p = $pr->newLazyGhost(function (Point $p) {
    echo "init point\n";
    $p->__construct(1, 2);
});
var_dump($pr->initializeLazyObject($p) === $p, $p->y);
var_dump($pr->initializeLazyObject($p) === $p);
var_dump($pr->getLazyInitializer($p));

echo "-- a failed initializer leaves the object lazy and unchanged\n";
$fail = true;
$p = $pr->newLazyGhost(function (Point $p) use (&$fail) {
    $p->x = 42;
    if ($fail) {
        throw new RuntimeException('not yet');
    }
    $p->y = 7;
});
try {
    echo $p->x;
} catch (RuntimeException $e) {
    echo 'caught: ', $e->getMessage(), "\n";
}
var_dump($pr->isUninitializedLazyObject($p));
dump($p);
$fail = false;
echo $p->x + $p->y, "\n";

$p = $pr->newLazyGhost(fn () => 'oops');
try {
    $p->x;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
var_dump($pr->isUninitializedLazyObject($p));

echo "-- resetAsLazyGhost\n";
class Conn
{
    public string $dsn = '';
    public int $uses = 0;

    public function __construct(string $dsn)
    {
        $this->dsn = $dsn;
    }

    public function __destruct()
    {
        echo "Conn::__destruct({$this->dsn})\n";
    }
}
$cr = new ReflectionClass(Conn::class);
$conn = new Conn('db1');
$conn->uses = 5;
$cr->resetAsLazyGhost($conn, function (Conn $c) {
    echo "reconnect\n";
    $c->__construct('db2');
});
var_dump($cr->isUninitializedLazyObject($conn));
echo $conn->dsn, ' ', $conn->uses, "\n";
$cr->resetAsLazyGhost($conn, function (Conn $c) {
    $c->__construct('db3');
}, ReflectionClass::SKIP_DESTRUCTOR);
echo $conn->dsn, "\n";
try {
    $cr->resetAsLazyGhost($conn, fn () => null, ReflectionClass::SKIP_DESTRUCTOR);
    $cr->resetAsLazyGhost($conn, fn () => null, ReflectionClass::SKIP_DESTRUCTOR);
} catch (ReflectionException $e) {
    echo $e->getMessage(), "\n";
}
$cr->markLazyObjectAsInitialized($conn);
$conn->dsn = 'done';

echo "-- errors\n";
foreach ([
    fn () => $pr->newLazyGhost(fn () => null, 64),
    fn () => $pr->newLazyGhost(fn () => null, ReflectionClass::SKIP_DESTRUCTOR),
    fn () => $pr->resetAsLazyGhost(new stdClass(), fn () => null),
    fn () => (new ReflectionClass(ArrayObject::class))->newLazyGhost(fn () => null),
    fn () => (new ReflectionProperty(Point::class, 'x'))->skipLazyInitialization(new Point()),
] as $f) {
    try {
        $f();
        echo "no error\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
echo "end\n";
