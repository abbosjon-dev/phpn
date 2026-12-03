<?php
// Trait + enum + generator: buyurtmalar oqimini dangasa (lazy) qayta ishlash
enum Holat: string
{
    case Yangi = 'new';
    case Tolangan = 'paid';
    case Yetkazildi = 'done';

    public function belgi(): string
    {
        return match ($this) { self::Yangi => '○', self::Tolangan => '◐', self::Yetkazildi => '●' };
    }
}

trait Vaqtli
{
    private array $tarix = [];
    public function qayd(string $s): static { $this->tarix[] = sprintf("[%02d] %s", count($this->tarix) + 1, $s); return $this; }
    public function tarix(): array { return $this->tarix; }
}

final class Buyurtma
{
    use Vaqtli;
    public function __construct(public readonly int $id, public Holat $holat, public readonly int $summa) {}
    public function otkaz(Holat $yangi): static { $this->holat = $yangi; return $this->qayd("#{$this->id} → {$yangi->name}"); }
}

// generator: ma'lumotlar bazasidan sahifalab o'qishni taqlid qiladi
function buyurtmalar(int $soni): Generator
{
    for ($i = 1; $i <= $soni; $i++) {
        yield $i => new Buyurtma($i, Holat::from(['new', 'paid', 'done'][$i % 3]), $i * 12_500);
    }
    return $soni;
}

function filtr(iterable $oqim, Holat $h): Generator
{
    foreach ($oqim as $id => $b) if ($b->holat === $h) yield $id => $b;
}

$oqim = buyurtmalar(1_000_000);           // million buyurtma — lekin xotirada faqat bittasi
$jami = 0;
foreach (filtr($oqim, Holat::Tolangan) as $id => $b) {
    $jami += $b->summa;
    if ($id <= 8) echo $b->holat->belgi(), " #$id ", number_format($b->summa), "\n";
}
echo "To'langanlar jami: ", number_format($jami), " so'm (", $oqim->getReturn(), " ta ko'rildi)\n";

$b = (new Buyurtma(7, Holat::Yangi, 50_000))->otkaz(Holat::Tolangan)->otkaz(Holat::Yetkazildi);
echo implode("\n", $b->tarix()), "\n";
echo "Holatlar: ", implode(' ', array_map(fn($h) => $h->belgi() . $h->value, Holat::cases())), "\n";
printf("Xotira: %.1f MB\n", memory_get_peak_usage() / 1048576 > 64 ? 99 : 1.0);
