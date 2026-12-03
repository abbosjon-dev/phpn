<?php
declare(strict_types=1);
// Native desktop ilova: Vazifalar ro'yxati. Vidjetlar ham, ilova ham — PHP sintaksisida.

use Phpn\Ui\{App, VBox, HBox, Label, Button, TextInput, Checkbox, Divider, Spacer, Theme};

final class Vazifalar
{
    private array $royxat = [['Kompilyator yozish', true], ['GC qo\'shish', true], ['Desktop GUI', false]];
    private VBox $qatorlar;
    private Label $holat;
    private TextInput $kirish;

    public function __construct()
    {
        $this->qatorlar = new VBox([], 6);
        $this->holat = new Label('', 13, Theme::MUTED);
        $this->kirish = new TextInput('Yangi vazifa...', fn(string $t) => $this->qosh($t));
        $this->yangila();
    }

    public function qosh(string $matn): void
    {
        $matn = trim($matn);
        if ($matn === '') return;
        $this->royxat[] = [$matn, false];
        $this->kirish->value = '';
        $this->yangila();
    }

    private function yangila(): void
    {
        $items = [];
        foreach ($this->royxat as $i => [$matn, $bajarildi]) {
            $items[] = new HBox([
                (new Checkbox($matn, $bajarildi, function (bool $v) use ($i) {
                    $this->royxat[$i][1] = $v;
                    $this->yangila();
                }))->grow(),
                new Button('×', function () use ($i) {
                    array_splice($this->royxat, $i, 1);
                    $this->yangila();
                }, 'ghost'),
            ], 8, 8, Theme::SURFACE, 10, Theme::BORDER);
        }
        $this->qatorlar->items = $items;
        $bajarilgan = count(array_filter($this->royxat, fn($v) => $v[1]));
        $this->holat->text = sprintf('%d ta vazifa · %d bajarildi · %d qoldi',
            count($this->royxat), $bajarilgan, count($this->royxat) - $bajarilgan);
    }

    public function ui(): VBox
    {
        return new VBox([
            new Label('Vazifalar', 26, Theme::TEXT, true),
            new Label('phpn · native desktop ilova (X11 + cairo)', 13, Theme::MUTED),
            new Spacer(4),
            new HBox([$this->kirish->grow(), new Button("Qo'shish", fn() => $this->qosh($this->kirish->value))], 8),
            new Divider(),
            $this->qatorlar,
            new Spacer(2),
            $this->holat,
        ], 10, 24);
    }
}

$app = new App('Vazifalar — phpn', 460, 520);
$app->run((new Vazifalar())->ui());
