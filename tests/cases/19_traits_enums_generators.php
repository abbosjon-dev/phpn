<?php
// ===== TRAIT'LAR =====
trait Salomlashadi
{
    public string $til = 'uz';
    public function salom(): string { return static::PREFIX . " salom, men " . $this->ism() . " (" . __CLASS__ . "/" . self::class . ")"; }
    abstract public function ism(): string;
    public static function yarat(...$a): static { return new static(...$a); }
}
trait Hisoblaydi
{
    private static int $sanoq = 0;
    public function oshir(): int { return ++self::$sanoq; }
    public function salom(): string { return "Hisoblaydi::salom"; }
}
trait Log { protected array $log = []; public function yoz(string $s): static { $this->log[] = strtoupper($s); return $this; } public function loglar(): string { return implode(',', $this->log); } }
trait Kompozit { use Log, Hisoblaydi { Hisoblaydi::salom as hisobSalom; } }

class Odam
{
    use Salomlashadi, Kompozit {
        Salomlashadi::salom insteadof Kompozit;
        oshir as protected ichkiOshir;
        loglar as public barchaLog;
    }
    const PREFIX = 'Odam:';
    public function __construct(private string $n) {}
    public function ism(): string { return $this->n; }
    public function sana(): int { return $this->ichkiOshir(); }
}
class Robot { use Salomlashadi, Hisoblaydi { Salomlashadi::salom insteadof Hisoblaydi; } const PREFIX = 'Robot:'; public function ism(): string { return 'R2'; } }

$o = Odam::yarat('Ali');
echo $o->salom(), "\n", $o->hisobSalom(), "\n", (new Robot)->salom(), "\n";
echo $o->sana(), $o->sana(), " ", (new Robot)->oshir(), " ", $o->yoz('a')->yoz('b')->barchaLog(), " ", $o->til, "\n";
var_dump(method_exists($o, 'ichkiOshir'), $o instanceof Odam);
try { $o->ichkiOshir(); } catch (Error $e) { echo $e->getMessage(), "\n"; }

// ===== ENUM'LAR =====
interface Rangli { public function rang(): string; }
enum Mast: string implements Rangli
{
    case Yurak = 'H';
    case Gisht = 'D';
    case Chillak = 'C';
    case Qarga = 'S';
    const Joker = self::Qarga;

    public function rang(): string
    {
        return match ($this) {
            self::Yurak, self::Gisht => 'Qizil',
            self::Chillak, self::Qarga => 'Qora',
        };
    }
    public function belgi(): string { return ['H' => '♥', 'D' => '♦', 'C' => '♣', 'S' => '♠'][$this->value]; }
    public static function qizillar(): array { return array_values(array_filter(self::cases(), fn($m) => $m->rang() === 'Qizil')); }
}
enum Holat { case Faol; case Bloklangan; public function label(): string { return ucfirst(strtolower($this->name)); } }
enum Daraja: int { case Past = 1; case Orta = 5; case Yuqori = 10; }

var_dump(Mast::Yurak, Mast::from('S'), Mast::tryFrom('X'), Mast::Joker === Mast::Qarga, Mast::Yurak instanceof Rangli, Mast::Yurak instanceof BackedEnum, Holat::Faol instanceof BackedEnum, Holat::Faol instanceof UnitEnum);
echo Mast::Gisht->name, "=", Mast::Gisht->value, " ", Mast::Gisht->rang(), " ", Mast::Gisht->belgi(), " ", count(Mast::cases()), " ", implode(",", array_map(fn($m) => $m->name, Mast::qizillar())), "\n";
echo Holat::Bloklangan->label(), " ", json_encode(['m' => Mast::Yurak, 'd' => Daraja::Orta, 'list' => Daraja::cases()]), " ", Daraja::from("5")->name, " ", Daraja::tryFrom(7) === null ? 'null' : 'bor', "\n";
print_r(Mast::Chillak); echo "\n"; print_r(Holat::Faol); echo "\n";
var_dump(Holat::cases());
$h = Holat::Faol;
echo match ($h) { Holat::Faol => "faol!", Holat::Bloklangan => "blok" }, " ", $h === Holat::Faol ? 'teng' : 'emas', " ", $h == Holat::Bloklangan ? 'teng' : 'emas', "\n";
foreach ([fn() => Mast::from('Z'), fn() => Daraja::from(3), function () { $h = Holat::Faol; $h->name = 'x'; }, fn() => clone Holat::Faol, fn() => json_encode(Holat::Faol, JSON_THROW_ON_ERROR)] as $f) {
    try { $f(); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
}

// ===== GENERATORLAR =====
function sonlar(int $n) { for ($i = 1; $i <= $n; $i++) { yield $i; } return "tugadi($n)"; }
$g = sonlar(3);
foreach ($g as $k => $v) echo "$k:$v ";
echo $g->getReturn(), "\n";

function fib() { [$a, $b] = [0, 1]; while (true) { yield $a; [$a, $b] = [$b, $a + $b]; } }
foreach (fib() as $i => $f) { if ($i >= 15) break; echo $f, " "; }
echo "\n";

function kalitli() { yield 'a' => 1; yield 'b' => 2; yield 10 => 'x'; yield 'y'; yield 'z'; }
echo json_encode(iterator_to_array_gen(kalitli())), "\n";
function iterator_to_array_gen($g) { $r = []; foreach ($g as $k => $v) $r[$k] = $v; return $r; }

function suhbat() {
    echo "[boshlandi] ";
    $x = yield 'savol1';
    echo "[javob: $x] ";
    $y = yield 'savol2';
    echo "[javob: $y] ";
    return $x . '+' . $y;
}
$s = suhbat();
echo $s->current(), " ";
echo $s->send('A'), " ";
$s->send('B');
var_dump($s->valid());
echo $s->getReturn(), "\n";

function ichki() { yield 1; yield 2; return 3; }
function tashqi() { $r = yield from ichki(); yield $r; yield from [10 => 'a', 11 => 'b']; yield from new ArrayIterLike(['p', 'q']); }
class ArrayIterLike implements IteratorAggregate { public function __construct(private array $a) {} public function getIterator(): Iterator { return (function () { yield from $this->a; })(); } }
foreach (tashqi() as $k => $v) echo "$k=$v ";
echo "\n";

function xatoli() { try { yield 1; yield 2; } catch (Exception $e) { echo "[ichkarida ushlandi: ", $e->getMessage(), "] "; yield 99; } finally { echo "[finally] "; } }
$x = xatoli();
echo $x->current(), " ", $x->throw(new Exception("tashqaridan")), " ";
$x->next();
var_dump($x->valid());
function otadi() { yield 1; throw new RuntimeException("generator ichidan"); }
try { foreach (otadi() as $v) echo "v=$v "; } catch (RuntimeException $e) { echo "ushlandi: ", $e->getMessage(), "\n"; }

class Royxat implements IteratorAggregate
{
    private array $items = [];
    public function add(string ...$x): static { array_push($this->items, ...$x); return $this; }
    public function getIterator(): Generator { foreach ($this->items as $i => $it) yield "#$i" => strtoupper($it); }
    public function juftlar(): Generator { foreach ($this as $k => $v) if (substr($k, 1) % 2 == 0) yield $k => $v; }
}
$r = (new Royxat)->add('olma', 'nok', 'uzum', 'gilos');
foreach ($r as $k => $v) echo "$k=$v ";
echo "| ", json_encode(iterator_to_array_gen($r->juftlar())), "\n";

$kvadrat = function (iterable $it) { foreach ($it as $v) yield $v * $v; };
$juft = fn(iterable $it) => (function () use ($it) { foreach ($it as $v) if ($v % 2 == 0) yield $v; })();
echo implode(",", iterator_to_array_gen($kvadrat($juft(sonlar(10))))), "\n";

$gen = sonlar(2);
foreach ($gen as $v) {}
try { foreach ($gen as $v) {} } catch (Exception $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
var_dump($gen instanceof Traversable, $gen instanceof Iterator, get_class(sonlar(1)));

// katta generator (xotira va GC bilan)
function katta() { for ($i = 0; $i < 300000; $i++) yield $i => str_repeat('x', 50) . $i; }
$sum = 0; foreach (katta() as $k => $v) { $sum += strlen($v); }
echo $sum, "\n";
$gens = []; for ($i = 0; $i < 200; $i++) { $gens[] = sonlar($i); }
$t = 0; foreach ($gens as $gg) foreach ($gg as $v) $t += $v;
echo $t, "\n";
