<?php
// Kichik do'kon tizimi: klasslar, interfeyslar, meros, exception'lar
interface Chegirma { public function hisobla(float $summa): float; }

final class FoizChegirma implements Chegirma
{
    public function __construct(private float $foiz) {}
    public function hisobla(float $summa): float { return $summa * $this->foiz / 100; }
}

class OmborYetarliEmas extends RuntimeException
{
    public function __construct(public readonly string $mahsulot, int $bor)
    {
        parent::__construct("'$mahsulot' omborda yetarli emas (bor: $bor)");
    }
}

abstract class Mahsulot
{
    private static int $keyingiId = 1;
    public readonly int $id;

    public function __construct(public readonly string $nom, protected float $narx, protected int $soni)
    {
        $this->id = self::$keyingiId++;
    }

    abstract public function turi(): string;
    public function narx(): float { return $this->narx; }

    public function ol(int $n): void
    {
        if ($n > $this->soni) throw new OmborYetarliEmas($this->nom, $this->soni);
        $this->soni -= $n;
    }
}

class Oziq extends Mahsulot { public function turi(): string { return "oziq-ovqat"; } }
class Texnika extends Mahsulot
{
    public function __construct(string $nom, float $narx, int $soni, private int $kafolat) { parent::__construct($nom, $narx, $soni); }
    public function turi(): string { return "texnika ({$this->kafolat} oy kafolat)"; }
}

class Savat implements Countable
{
    private array $qatorlar = [];
    private ?Chegirma $chegirma = null;

    public function qosh(Mahsulot $m, int $n = 1): static
    {
        $m->ol($n);
        $this->qatorlar[$m->id] = [$m, ($this->qatorlar[$m->id][1] ?? 0) + $n];
        return $this;
    }

    public function chegirma(Chegirma $c): static { $this->chegirma = $c; return $this; }
    public function count(): int { return array_sum(array_column($this->qatorlar, 1)); }

    public function chek(): string
    {
        $jami = 0;
        $out = [];
        foreach ($this->qatorlar as [$m, $n]) {
            $summa = $m->narx() * $n;
            $jami += $summa;
            $out[] = sprintf("%-10s %-28s %2d x %9s", $m->nom, $m->turi(), $n, number_format($summa, 0, '.', ' '));
        }
        $ch = $this->chegirma?->hisobla($jami) ?? 0;
        $out[] = str_repeat('-', 56);
        $out[] = sprintf("%-44s %11s", "Chegirma:", number_format(-$ch, 0, '.', ' '));
        $out[] = sprintf("%-44s %11s", "Jami ({$this->count()} dona):", number_format($jami - $ch, 0, '.', ' '));
        return implode("\n", $out);
    }
}

$non = new Oziq("Non", 4000, 50);
$telefon = new Texnika("Telefon", 3500000, 2, 12);
$savat = (new Savat)->qosh($non, 3)->qosh($telefon)->qosh($non)->chegirma(new FoizChegirma(10));
echo $savat->chek(), "\n";

try {
    $savat->qosh($telefon, 5);
} catch (OmborYetarliEmas $e) {
    echo "Xato: {$e->getMessage()} [{$e->mahsulot}]\n";
}
