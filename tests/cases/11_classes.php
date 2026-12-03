<?php
// obyekt id'lari (#N) PHP'da GC'ga bog'liq, shuning uchun solishtirilmaydi
function ob_dump($o) { var_dump((array)$o); }
class Nuqta
{
    public const ORIGIN = 'markaz';
    public static int $soni = 0;

    public function __construct(public float $x = 0, public float $y = 0)
    {
        self::$soni++;
        static::$soni += 0;
    }

    public function masofa(Nuqta $b): float
    {
        return sqrt(($this->x - $b->x) ** 2 + ($this->y - $b->y) ** 2);
    }

    public function siljit(float $dx, float $dy): static
    {
        $this->x += $dx;
        $this->y += $dy;
        return $this;
    }

    public function __toString(): string
    {
        return "($this->x, {$this->y})";
    }

    public static function nol(): self
    {
        return new self();
    }
}

$a = new Nuqta(3, 4);
$b = Nuqta::nol();
echo $a, " ", $b, " ", $a->masofa($b), " ", Nuqta::ORIGIN, " ", Nuqta::$soni, "\n";
echo $a->siljit(1, 1)->siljit(-4, -5), "\n";
$c = $a;          // obyektlar handle orqali uzatiladi
$c->x = 100;
echo $a->x, "\n";
$d = clone $a;
$d->x = 1;
echo $a->x, " ", $d->x, "\n";
var_dump($a instanceof Nuqta, $a == $d, $a === $c, $a == clone $a);

abstract class Shakl
{
    protected static array $royxat = [];
    abstract public function yuza(): float;

    public function __construct(protected string $nom)
    {
        static::$royxat[] = $nom;
    }

    public function tavsif(): string
    {
        return sprintf("%s: %.2f", $this->nom, $this->yuza());
    }

    public static function royxat(): array { return self::$royxat; }

    public static function yarat(...$args): static { return new static(...$args); }
}

interface Rangli { const STANDART = 'qora'; public function rang(): string; }

class Doira extends Shakl implements Rangli
{
    public function __construct(private float $r)
    {
        parent::__construct('doira');
    }

    public function yuza(): float { return M_PI * $this->r ** 2; }
    public function rang(): string { return self::STANDART; }
}

final class Tortburchak extends Shakl
{
    public function __construct(private float $w, private float $h, private string $rang = 'yashil')
    {
        parent::__construct($w == $h ? 'kvadrat' : 'tortburchak');
    }

    public function yuza(): float { return $this->w * $this->h; }

    public function tavsif(): string
    {
        return strtoupper(parent::tavsif()) . " [$this->rang]";
    }
}

$shakllar = [new Doira(1), new Tortburchak(2, 3), new Tortburchak(2, 2, 'qizil')];
foreach ($shakllar as $s) {
    echo $s->tavsif(), "\n";
}
usort($shakllar, fn(Shakl $a, Shakl $b) => $a->yuza() <=> $b->yuza());
echo implode(", ", array_map(fn($s) => get_class($s), $shakllar)), "\n";
echo implode(",", Shakl::royxat()), "\n";
var_dump($shakllar[0] instanceof Rangli, $shakllar[1] instanceof Rangli, $shakllar[1] instanceof Shakl, Doira::STANDART);
echo get_parent_class($shakllar[0]), " ", Doira::class, " ", $shakllar[0]::class, "\n";
var_dump(method_exists('Doira', 'yuza'), property_exists('Tortburchak', 'w'), class_exists('Doira'), interface_exists('Rangli'));

class Hisoblagich implements Countable
{
    private array $items = [];
    private static ?Hisoblagich $instance = null;
    public static function get(): static { return self::$instance ??= new static(); }
    public function add(string $k): static { $this->items[$k] = ($this->items[$k] ?? 0) + 1; return $this; }
    public function count(): int { return count($this->items); }
    public function top(): array { arsort($this->items); return array_slice($this->items, 0, 2, true); }
}
Hisoblagich::get()->add('a')->add('b')->add('a');
Hisoblagich::get()->add('c')->add('a');
echo count(Hisoblagich::get()), " ", json_encode(Hisoblagich::get()->top()), " ", Hisoblagich::get() === Hisoblagich::get() ? 'singleton' : 'no', "\n";

class Ota { public $a = 1; protected $b = 2; private $c = 3; public ?int $tip; public function getC() { return $this->c; } }
class Bola extends Ota { private $c = 'bola'; public $d = [1, 2]; public function bolaC() { return $this->c; } }
$o = new Bola;
print_r($o);
ob_dump($o);
print_r($o);
echo "\n", $o->getC(), " ", $o->bolaC(), "\n";
var_dump(get_object_vars($o));
echo json_encode($o), "\n";
foreach ($o as $k => $v) echo "$k=", json_encode($v), " ";
echo "\n";
$std = new stdClass;
$std->ism = 'Ali';
$std->yosh = 30;
$std->teglar[] = 'php';
echo json_encode($std), " ", $std->ism, " ", isset($std->yosh) ? 'bor' : 'yoq', " ", isset($std->manzil) ? 'bor' : 'yoq', "\n";
unset($std->yosh);
ob_dump($std);

class Konfig
{
    private array $data = [];
    public function __get($name) { return $this->data[$name] ?? "yo'q:$name"; }
    public function __set($name, $value) { $this->data[$name] = $value; }
    public function __call($name, $args) { return "$name(" . implode(",", $args) . ")"; }
    public static function __callStatic($name, $args) { return "static $name"; }
}
$k = new Konfig;
echo $k->foo(1, 2), " ", Konfig::bar(), "\n";

class Fluent
{
    private array $parts = [];
    public function __invoke($x) { return $x * 2; }
    public function add(string $p): self { $this->parts[] = $p; return $this; }
    public function build(): string { return implode(' ', $this->parts); }
}
$f = new Fluent;
echo $f(21), " ", (new Fluent)->add('salom')->add('dunyo')->build(), " ", implode(",", array_map(new Fluent, [1, 2])), "\n";
echo implode(",", array_map([new Fluent, '__invoke'], [5])), " ", call_user_func([Nuqta::class, 'nol']), " ", call_user_func('Nuqta::nol'), "\n";

class Pul
{
    public function __construct(public readonly int $miqdor, public readonly string $valyuta = 'UZS') {}
    public function qosh(Pul $b): static { return new static($this->miqdor + $b->miqdor, $this->valyuta); }
    public function withMiqdor(int $m): static { return new static($m, $this->valyuta); }
}
$p = (new Pul(1000))->qosh(new Pul(500));
echo $p->miqdor, " ", $p->valyuta, " ", $p->withMiqdor(5)->miqdor, "\n";

class Ichki
{
    private int $n = 0;
    public function counter(): Closure
    {
        return function () { return ++$this->n; };
    }
    public function mapper(): array
    {
        return array_map(fn($x) => $x * $this->n, [1, 2, 3]);
    }
    public static function create(): static { return new static; }
}
$i = Ichki::create();
$cnt = $i->counter();
$cnt(); $cnt();
echo $cnt(), " ", implode(",", $i->mapper()), "\n";
echo __LINE__, " ", basename(__FILE__), "\n";
class Meta { public function info() { return __CLASS__ . "|" . __FUNCTION__ . "|" . __METHOD__; } }
echo (new Meta)->info(), "\n";

