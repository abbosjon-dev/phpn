<?php
// UI 2.0 sample: a 10,000-row virtual list, image, animation, dark theme.
//   php bin/phpn run examples/contacts.php                 (desktop, X11)
//   php bin/phpn apk examples/contacts.php --name Contacts (Android)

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

const FIRST_NAMES = ['Aziza', 'Bobur', 'Dilnoza', 'Eldor', 'Farrux', 'Gulnora', 'Hasan', 'Iroda', 'Jasur', 'Kamola',
    'Laylo', 'Malika', 'Nodir', 'Otabek', 'Parvina', 'Rustam', 'Sardor', 'Tohir', 'Umida', 'Valijon', 'Zarina', 'Shoxrux'];
const LAST_NAMES = ['Karimov', 'Rahimova', 'Tursunov', 'Yusupova', 'Aliyev', 'Saidova', 'Nazarov', 'Qodirova', 'Ergashev'];
const COLORS = [0x6366F1, 0xEC4899, 0x14B8A6, 0xF59E0B, 0x8B5CF6, 0x10B981, 0xEF4444, 0x0EA5E9];

/** A single contact row (with its own draw method) */
final class Contact extends Widget
{
    public bool $selected = false;

    public function __construct(public int $i, public string $name, public string $phone, private \Closure $onTap) {}

    public function measure(float $maxW): array { return [$maxW, 64]; }

    public function draw(): void
    {
        $bg = $this->selected ? Theme::PRIMARY_SOFT : ($this->hover ? Theme::HOVER : Theme::SURFACE);
        __ui_rect($this->x, $this->y + 2, $this->w, $this->h - 4, $bg, 12);
        $color = COLORS[$this->i % count(COLORS)];
        __ui_circle($this->x + 30, $this->y + 32, 20, $color);
        $initials = mb_substr($this->name, 0, 1) . mb_substr(explode(' ', $this->name)[1] ?? '', 0, 1);
        $tw = __ui_text_width($initials, 14, true);
        __ui_text($this->x + 30 - $tw / 2, $this->y + 23, $initials, 14, 0xFFFFFF, true);
        __ui_text($this->x + 62, $this->y + 13, $this->name, 15, Theme::TEXT, true);
        __ui_text($this->x + 62, $this->y + 35, $this->phone, 13, Theme::MUTED);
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

function contact(int $i): array
{
    $name = FIRST_NAMES[($i * 7) % count(FIRST_NAMES)] . ' ' . LAST_NAMES[($i * 5 + intdiv($i, 3)) % count(LAST_NAMES)];
    $phone = sprintf('+998 9%d %03d %02d %02d', $i % 10, ($i * 37) % 1000, ($i * 13) % 100, ($i * 71) % 100);
    return [$name, $phone];
}

$app = new App('Contacts', 390, 760);
$total = 10000;
$selected = null;
$status = new Label("$total contacts", 13, Theme::MUTED);
$progress = new ProgressBar(0.0);

$list = new ListView($total, 64, function (int $i) use (&$selected, $status, $app): Contact {
    [$name, $phone] = contact($i);
    $c = new Contact($i, $name, $phone, function (Contact $c) use (&$selected, $status) {
        if ($selected !== null) {
            $selected->selected = false;
        }
        $c->selected = true;
        $selected = $c;
        $status->text = "Selected: {$c->name}";
    });
    $c->selected = $selected?->i === $i;
    return $c;
});

// as the list scrolls, the bar at the top shows the scroll percentage
$app->every(50, function () use ($list, $progress) {
    $v = $list->maxOffset() > 0 ? $list->offset / $list->maxOffset() : 0.0;
    if (abs($v - $progress->value) < 0.0005) {
        return false;
    }
    $progress->value = $v;
    return true;
});

$image = new Image(__DIR__ . '/assets/landscape.jpg', 0, 120, 16);
$search = new TextInput('Search (number: 1–10000)', function (string $q) use ($list, $total) {
    $n = (int)$q;
    if ($n >= 1 && $n <= $total) {
        $list->scrollTo(($n - 1) * 64); // smooth scroll
    }
});

$app->run(new VBox([
    new HBox([
        new VBox([new Label('Contacts', 24, Theme::TEXT, true), $status], 0),
        (new Spacer(0))->grow(),
        new Toggle(false, fn (bool $on) => $app->setDark($on), 'Dark'),
    ]),
    $image,
    $search,
    $progress,
    $list,
], 10, 16));
