<?php
// UI 2.0 namunasi: 10 000 qatorli virtual ro'yxat, rasm, animatsiya, tungi mavzu.
//   php bin/phpn run examples/kontaktlar.php                 (desktop, X11)
//   php bin/phpn apk examples/kontaktlar.php --name Kontaktlar (Android)

use Phpn\Ui\App;
use Phpn\Ui\Spacer;
use Phpn\Ui\HBox;
use Phpn\Ui\Image;
use Phpn\Ui\Label;
use Phpn\Ui\ListView;
use Phpn\Ui\ProgressBar;
use Phpn\Ui\TextInput;
use Phpn\Ui\Theme;
use Phpn\Ui\Toggle;
use Phpn\Ui\VBox;
use Phpn\Ui\Widget;

const ISMLAR = ['Aziza', 'Bobur', 'Dilnoza', 'Eldor', 'Farrux', 'Gulnora', 'Hasan', 'Iroda', 'Jasur', 'Kamola',
    'Laylo', 'Malika', 'Nodir', 'Otabek', 'Parvina', 'Rustam', 'Sardor', 'Tohir', 'Umida', 'Valijon', 'Zarina', 'Shoxrux'];
const FAMILIYALAR = ['Karimov', 'Rahimova', 'Tursunov', 'Yusupova', 'Aliyev', 'Saidova', 'Nazarov', 'Qodirova', 'Ergashev'];
const RANGLAR = [0x6366F1, 0xEC4899, 0x14B8A6, 0xF59E0B, 0x8B5CF6, 0x10B981, 0xEF4444, 0x0EA5E9];

/** Bitta kontakt qatori (o'z chizish usuli bilan) */
final class Kontakt extends Widget
{
    public bool $tanlangan = false;

    public function __construct(public int $i, public string $ism, public string $tel, private \Closure $onTap) {}

    public function measure(float $maxW): array { return [$maxW, 64]; }

    public function draw(): void
    {
        $bg = $this->tanlangan ? Theme::PRIMARY_SOFT : ($this->hover ? Theme::HOVER : Theme::SURFACE);
        __ui_rect($this->x, $this->y + 2, $this->w, $this->h - 4, $bg, 12);
        $rang = RANGLAR[$this->i % count(RANGLAR)];
        __ui_circle($this->x + 30, $this->y + 32, 20, $rang);
        $bosh = mb_substr($this->ism, 0, 1) . mb_substr(explode(' ', $this->ism)[1] ?? '', 0, 1);
        $tw = __ui_text_width($bosh, 14, true);
        __ui_text($this->x + 30 - $tw / 2, $this->y + 23, $bosh, 14, 0xFFFFFF, true);
        __ui_text($this->x + 62, $this->y + 13, $this->ism, 15, Theme::TEXT, true);
        __ui_text($this->x + 62, $this->y + 35, $this->tel, 13, Theme::MUTED);
        $n = '#' . ($this->i + 1);
        __ui_text($this->x + $this->w - 14 - __ui_text_width($n, 12), $this->y + 24, $n, 12, Theme::MUTED);
    }

    public function event(array $e, \Phpn\Ui\App $app): bool
    {
        if ($e['type'] === 'up' && $this->contains($e['x'], $e['y'])) {
            ($this->onTap)($this);
            return true;
        }
        return false;
    }
}

function kontakt(int $i): array
{
    $ism = ISMLAR[($i * 7) % count(ISMLAR)] . ' ' . FAMILIYALAR[($i * 5 + intdiv($i, 3)) % count(FAMILIYALAR)];
    $tel = sprintf('+998 9%d %03d %02d %02d', $i % 10, ($i * 37) % 1000, ($i * 13) % 100, ($i * 71) % 100);
    return [$ism, $tel];
}

$app = new App('Kontaktlar', 390, 760);
$jami = 10000;
$tanlangan = null;
$holat = new Label("$jami ta kontakt", 13, Theme::MUTED);
$progress = new ProgressBar(0.0);

$list = new ListView($jami, 64, function (int $i) use (&$tanlangan, $holat, $app): Kontakt {
    [$ism, $tel] = kontakt($i);
    $k = new Kontakt($i, $ism, $tel, function (Kontakt $k) use (&$tanlangan, $holat) {
        if ($tanlangan !== null) {
            $tanlangan->tanlangan = false;
        }
        $k->tanlangan = true;
        $tanlangan = $k;
        $holat->text = "Tanlandi: {$k->ism}";
    });
    $k->tanlangan = $tanlangan?->i === $i;
    return $k;
});

// ro'yxat aylanganda yuqoridagi chiziq foizni ko'rsatadi
$app->every(50, function () use ($list, $progress) {
    $v = $list->maxOffset() > 0 ? $list->offset / $list->maxOffset() : 0.0;
    if (abs($v - $progress->value) < 0.0005) {
        return false;
    }
    $progress->value = $v;
    return true;
});

$rasm = new Image(__DIR__ . '/assets/manzara.jpg', 0, 120, 16);
$izlash = new TextInput('Qidirish (raqam: 1–10000)', function (string $q) use ($list, $jami) {
    $n = (int)$q;
    if ($n >= 1 && $n <= $jami) {
        $list->scrollTo(($n - 1) * 64); // silliq o'tish
    }
});

$app->run(new VBox([
    new HBox([
        new VBox([new Label('Kontaktlar', 24, Theme::TEXT, true), $holat], 0),
        (new Spacer(0))->grow(),
        new Toggle(false, fn (bool $on) => $app->setDark($on), 'Tun'),
    ]),
    $rasm,
    $izlash,
    $progress,
    $list,
], 10, 16));
