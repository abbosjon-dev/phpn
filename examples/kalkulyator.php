<?php
declare(strict_types=1);
// Mobil kalkulyator: o'z vidjetlarimiz (Tugma, Ekran) — Widget'dan meros, chizish __ui_* orqali.
// Desktop:   phpn run examples/kalkulyator.php
// Android:   phpn apk examples/kalkulyator.php -o kalkulyator.apk --name Kalkulyator

use Phpn\Ui\{App, VBox, HBox, Label, Widget, Theme};

/** Katta, dumaloq burchakli tugma: uch xil ko'rinish */
final class Tugma extends Widget
{
    private bool $bosilgan = false;

    public function __construct(public string $matn, private \Closure $bosish, private string $tur = 'raqam')
    {
        $this->grow = true;
    }

    public function measure(float $maxW): array { return [64, 64]; }

    public function draw(): void
    {
        [$fon, $rang] = match ($this->tur) {
            'amal' => [0xF59E0B, 0xFFFFFF],
            'tizim' => [0xD4D4D8, 0x18181B],
            'teng' => [Theme::PRIMARY, 0xFFFFFF],
            default => [0xFFFFFF, 0x18181B],
        };
        if ($this->bosilgan) {
            $fon = self::xira($fon);
        }
        __ui_rect($this->x, $this->y, $this->w, $this->h, $fon, 18, $this->tur === 'raqam' ? 0xE4E4E7 : -1, 1);
        $o = 26;
        $tw = __ui_text_width($this->matn, $o, false);
        __ui_text($this->x + ($this->w - $tw) / 2, $this->y + ($this->h - $o * 1.25) / 2, $this->matn, $o, $rang, false);
    }

    public function event(array $e, App $app): bool
    {
        $ichida = $this->contains($e['x'], $e['y']);
        if ($e['type'] === 'down' && $ichida) {
            return $this->bosilgan = true;
        }
        if ($e['type'] === 'up' && $this->bosilgan) {
            $this->bosilgan = false;
            if ($ichida) {
                ($this->bosish)($this->matn);
            }
            return true;
        }
        return false;
    }

    private static function xira(int $c): int
    {
        $k = fn(int $s) => (int)(((($c >> $s) & 0xFF)) * 0.85) << $s;
        return $k(16) | $k(8) | $k(0);
    }
}

/** Natija ekrani: ifoda (kichik) va qiymat (katta, o'ngga tekislangan) */
final class Ekran extends Widget
{
    public string $ifoda = '';
    public string $qiymat = '0';

    public function measure(float $maxW): array { return [$maxW, 150]; }

    public function draw(): void
    {
        $o = 56;
        while ($o > 24 && __ui_text_width($this->qiymat, $o, false) > $this->w - 16) {
            $o -= 4;
        }
        $iw = __ui_text_width($this->ifoda, 20, false);
        __ui_text($this->x + $this->w - $iw - 8, $this->y + 30, $this->ifoda, 20, Theme::MUTED, false);
        $qw = __ui_text_width($this->qiymat, $o, false);
        __ui_text($this->x + $this->w - $qw - 8, $this->y + $this->h - $o * 1.3, $this->qiymat, $o, 0x18181B, false);
    }
}

final class Kalkulyator
{
    private Ekran $ekran;
    private ?float $oldingi = null;
    private ?string $amal = null;
    private bool $yangiSon = true;
    private array $tarix = [];

    public function __construct()
    {
        $this->ekran = new Ekran();
    }

    public function bos(string $t): void
    {
        match (true) {
            ctype_digit($t) => $this->raqam($t),
            $t === ',' => $this->vergul(),
            $t === 'C' => $this->tozala(),
            $t === '±' => $this->belgi(),
            $t === '%' => $this->foiz(),
            $t === '=' => $this->hisobla(),
            default => $this->amalTanla($t),
        };
    }

    private function raqam(string $r): void
    {
        $q = $this->ekran->qiymat;
        if ($this->yangiSon || $q === '0') {
            $q = '';
        }
        if (strlen(str_replace(['-', ','], '', $q)) < 12) {
            $this->ekran->qiymat = $q . $r;
        }
        $this->yangiSon = false;
    }

    private function vergul(): void
    {
        if ($this->yangiSon) {
            $this->ekran->qiymat = '0';
            $this->yangiSon = false;
        }
        if (!str_contains($this->ekran->qiymat, ',')) {
            $this->ekran->qiymat .= ',';
        }
    }

    private function son(): float
    {
        return (float)str_replace(',', '.', $this->ekran->qiymat);
    }

    private static function format(float $x): string
    {
        if (is_nan($x) || is_infinite($x)) {
            return 'Xato';
        }
        if (abs($x) >= 1e12 || ($x != 0 && abs($x) < 1e-9)) {
            return str_replace('.', ',', sprintf('%.6e', $x));
        }
        $s = rtrim(rtrim(number_format($x, 9, ',', ' '), '0'), ',');
        return $s === '-0' ? '0' : $s;
    }

    private function tozala(): void
    {
        [$this->oldingi, $this->amal, $this->yangiSon] = [null, null, true];
        $this->ekran->qiymat = '0';
        $this->ekran->ifoda = '';
    }

    private function belgi(): void
    {
        $q = $this->ekran->qiymat;
        if ($q !== '0') {
            $this->ekran->qiymat = str_starts_with($q, '-') ? substr($q, 1) : "-$q";
        }
    }

    private function foiz(): void
    {
        $x = $this->son() / 100;
        if ($this->oldingi !== null && in_array($this->amal, ['+', '−'], true)) {
            $x *= $this->oldingi; // 200 + 10% = 220
        }
        $this->ekran->qiymat = str_replace(' ', '', self::format($x));
        $this->yangiSon = true;
    }

    private function amalTanla(string $a): void
    {
        if ($this->amal !== null && !$this->yangiSon) {
            $this->hisobla(false);
        }
        $this->oldingi = $this->son();
        $this->amal = $a;
        $this->ekran->ifoda = self::format($this->oldingi) . " $a";
        $this->yangiSon = true;
    }

    private function hisobla(bool $yakuniy = true): void
    {
        if ($this->amal === null || $this->oldingi === null) {
            return;
        }
        $b = $this->son();
        $natija = match ($this->amal) {
            '+' => $this->oldingi + $b,
            '−' => $this->oldingi - $b,
            '×' => $this->oldingi * $b,
            '÷' => $b == 0 ? NAN : $this->oldingi / $b,
        };
        $ifoda = self::format($this->oldingi) . " {$this->amal} " . self::format($b);
        $this->tarix[] = "$ifoda = " . self::format($natija);
        $this->ekran->ifoda = $yakuniy ? "$ifoda =" : '';
        $this->ekran->qiymat = str_replace(' ', '', self::format($natija));
        $this->oldingi = $yakuniy ? null : $natija;
        $this->amal = null;
        $this->yangiSon = true;
    }

    public function ui(): VBox
    {
        $bos = $this->bos(...);
        $qator = fn(array $tugmalar) => new HBox(array_map(
            fn(array $t) => new Tugma($t[0], $bos, $t[1] ?? 'raqam'), $tugmalar), 10);
        return new VBox([
            new Label('Kalkulyator', 22, Theme::TEXT, true),
            new Label('phpn · PHP → C → ARM64', 13, Theme::MUTED),
            $this->ekran,
            $qator([['C', 'tizim'], ['±', 'tizim'], ['%', 'tizim'], ['÷', 'amal']]),
            $qator([['7'], ['8'], ['9'], ['×', 'amal']]),
            $qator([['4'], ['5'], ['6'], ['−', 'amal']]),
            $qator([['1'], ['2'], ['3'], ['+', 'amal']]),
            $qator([['0'], [','], ['=', 'teng']]),
        ], 10, 20);
    }
}

$app = new App('Kalkulyator', 360, 640, 0xF4F4F5);
$app->run((new Kalkulyator())->ui());
