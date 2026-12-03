<?php
declare(strict_types=1);

// Tur tekshiruvi: parametr, return, typed xossalar, union va nullable turlar
final class Hisob
{
    private array $tarix = [];

    public function __construct(
        public readonly string $egasi,
        private int|float $balans = 0,
        public ?string $izoh = null,
    ) {}

    public function kirim(int|float $summa): static
    {
        if ($summa <= 0) throw new InvalidArgumentException("Summa musbat bo'lishi kerak");
        $this->balans += $summa;
        $this->tarix[] = "+$summa";
        return $this;
    }

    public function balans(): float { return $this->balans; }   // int -> float avtomatik

    public function tarix(): string { return implode(' ', $this->tarix); }
}

function otkazma(Hisob $dan, Hisob $ga, int $summa): bool { return true; }

$h = (new Hisob('Abbos'))->kirim(150_000)->kirim(2.5);
printf("%s: %.1f so'm [%s]\n", $h->egasi, $h->balans(), $h->tarix());
var_dump($h->balans());

$xatolar = [
    'string berildi'   => fn() => $h->kirim("1000"),
    'null berildi'     => fn() => otkazma($h, null, 5),
    'readonly'         => fn() => $h->egasi = 'Boshqa',
    'xossa turi'       => fn() => $h->izoh = 123,
    'noto\'g\'ri klass' => fn() => otkazma($h, new stdClass, 5),
];
foreach ($xatolar as $nomi => $f) {
    try {
        $f();
    } catch (TypeError | Error $e) {
        echo str_pad($nomi, 18), "→ ", get_class($e), ": ", preg_replace('/, called in .*/', '', $e->getMessage()), "\n";
    }
}
