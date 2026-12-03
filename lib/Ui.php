<?php
// phpn UI — vidjetlar kutubxonasi. To'liq PHP sintaksisida yozilgan va dastur bilan birga
// native kodga kompilyatsiya qilinadi. Pastki qatlam: __ui_* grafik primitivlari
// (Linux: runtime/ui_x11.c — X11 + cairo). Boshqa platformaga o'tish uchun faqat o'sha qatlam almashtiriladi.

namespace Phpn\Ui;

/**
 * Mavzu: rang tokenlari (manfiy sonlar) chizish paytida joriy palitradan olinadi — shuning uchun
 * Theme::dark() butun ilovani darhol qayta bo'yaydi. Oddiy 0xRRGGBB ranglar ham ishlatilaveradi.
 */
final class Theme
{
    const BG = -100;
    const SURFACE = -101;
    const TEXT = -102;
    const MUTED = -103;
    const BORDER = -104;
    const PRIMARY = -105;
    const PRIMARY_HOVER = -106;
    const PRIMARY_SOFT = -107;
    const DANGER = -108;
    const SUCCESS = -109;
    const ON_PRIMARY = -110;
    const HOVER = -111;
    const DANGER_SOFT = -112;
    const DANGER_BORDER = -113;
    const PLACEHOLDER = -114;
    const SCROLLBAR = -115;
    const FONT = 14;

    const LIGHT = [0xF3F4F8, 0xFFFFFF, 0x111827, 0x6B7280, 0xD9DDE5, 0x4F46E5, 0x4338CA, 0xEEF2FF, 0xDC2626, 0x16A34A,
        0xFFFFFF, 0xF3F4F6, 0xFEE2E2, 0xFCA5A5, 0x9CA3AF, 0xC4C9D4];
    const DARK = [0x0B1020, 0x161B2E, 0xE5E7EB, 0x9CA3AF, 0x2A3147, 0x818CF8, 0x6366F1, 0x1E2547, 0xF87171, 0x4ADE80,
        0x0B1020, 0x1F2640, 0x3B1D25, 0x7F1D1D, 0x6B7280, 0x3A4260];

    public static array $palette = self::LIGHT;
    public static bool $isDark = false;

    /** Tungi (true) yoki yorug' (false) mavzu */
    public static function dark(bool $on = true): void
    {
        self::$isDark = $on;
        self::$palette = $on ? self::DARK : self::LIGHT;
        __ui_palette(self::$palette);
    }

    /** O'z palitrangiz: [BG, SURFACE, TEXT, ...] tartibida (LIGHT bilan bir xil tartibda) */
    public static function custom(array $palette): void
    {
        self::$palette = $palette + self::LIGHT;
        __ui_palette(self::$palette);
    }

    /** joriy fon qorongʻimi (palitra bo'yicha) */
    public static function isDarkColor(): bool
    {
        $bg = self::$palette[0];
        return (0.299 * (($bg >> 16) & 255) + 0.587 * (($bg >> 8) & 255) + 0.114 * ($bg & 255)) < 128;
    }

    /** Token -> haqiqiy 0xRRGGBB */
    public static function rgb(int $c): int
    {
        return $c <= -100 ? (self::$palette[-100 - $c] ?? 0xFF00FF) : $c;
    }

    /** Ikki rang orasida chiziqli o'tish (animatsiyalar uchun), $t: 0..1 */
    public static function mix(int $a, int $b, float $t): int
    {
        $a = self::rgb($a);
        $b = self::rgb($b);
        $t = max(0.0, min(1.0, $t));
        $out = 0;
        foreach ([16, 8, 0] as $sh) {
            $ca = ($a >> $sh) & 255;
            $cb = ($b >> $sh) & 255;
            $out |= ((int)round($ca + ($cb - $ca) * $t)) << $sh;
        }
        return $out;
    }
}

/** Yumshatish funksiyalari: t (0..1) -> qiymat */
final class Ease
{
    public static function apply(string $name, float $t): float
    {
        $t = max(0.0, min(1.0, $t));
        return match ($name) {
            'linear' => $t,
            'in' => $t * $t * $t,
            'inOut' => $t < 0.5 ? 4 * $t * $t * $t : 1 - ((-2 * $t + 2) ** 3) / 2,
            'back' => 1 + 2.70158 * (($t - 1) ** 3) + 1.70158 * (($t - 1) ** 2),
            default => 1 - (1 - $t) ** 3, // 'out'
        };
    }
}

abstract class Widget
{
    public float $x = 0;
    public float $y = 0;
    public float $w = 0;
    public float $h = 0;
    public bool $grow = false;
    public bool $hover = false;

    /** Kerakli o'lcham: [eni, bo'yi] */
    abstract public function measure(float $maxW): array;

    abstract public function draw(): void;

    public function layout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x;
        $this->y = $y;
        $this->w = $w;
        $this->h = $h;
    }

    /** Hodisani qayta ishlash; true — oynani qayta chizish kerak */
    public function event(array $e, App $app): bool { return false; }

    public function children(): array { return []; }

    public function contains(float $px, float $py): bool
    {
        return $px >= $this->x && $px < $this->x + $this->w && $py >= $this->y && $py < $this->y + $this->h;
    }

    /** HBox ichida qolgan bo'sh joyni egallasin */
    public function grow(): static
    {
        $this->grow = true;
        return $this;
    }
}

class Label extends Widget
{
    public function __construct(
        public string $text,
        public float $size = Theme::FONT,
        public int $color = Theme::TEXT,
        public bool $bold = false,
    ) {}

    public function measure(float $maxW): array
    {
        return [__ui_text_width($this->text, $this->size, $this->bold), $this->size * 1.5];
    }

    public function draw(): void
    {
        __ui_text($this->x, $this->y + ($this->h - $this->size * 1.25) / 2, $this->text, $this->size, $this->color, $this->bold);
    }
}

class Button extends Widget
{
    public function __construct(
        public string $text,
        public ?\Closure $onClick = null,
        public string $style = 'primary',
    ) {}

    public function measure(float $maxW): array
    {
        return [__ui_text_width($this->text, Theme::FONT, true) + 32, 38];
    }

    public function draw(): void
    {
        [$bg, $fg, $border] = match ($this->style) {
            'primary' => [$this->hover ? Theme::PRIMARY_HOVER : Theme::PRIMARY, Theme::ON_PRIMARY, -1],
            'danger' => [$this->hover ? Theme::DANGER_SOFT : Theme::SURFACE, Theme::DANGER, Theme::DANGER_BORDER],
            'ghost' => [$this->hover ? Theme::HOVER : Theme::BG, Theme::MUTED, -1],
            default => [$this->hover ? Theme::HOVER : Theme::SURFACE, Theme::TEXT, Theme::BORDER],
        };
        __ui_rect($this->x, $this->y, $this->w, $this->h, $bg, 9, $border, 1);
        $tw = __ui_text_width($this->text, Theme::FONT, true);
        __ui_text($this->x + ($this->w - $tw) / 2, $this->y + ($this->h - Theme::FONT * 1.25) / 2, $this->text, Theme::FONT, $fg, true);
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'up' && $this->contains($e['x'], $e['y']) && $this->onClick !== null) {
            ($this->onClick)();
            return true;
        }
        return false;
    }
}

class TextInput extends Widget
{
    public string $value = '';
    public bool $focused = false;

    public function __construct(public string $placeholder = '', public ?\Closure $onSubmit = null) {}

    public function measure(float $maxW): array { return [220, 40]; }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::SURFACE, 9, $this->focused ? Theme::PRIMARY : Theme::BORDER, $this->focused ? 2 : 1);
        $ty = $this->y + ($this->h - Theme::FONT * 1.25) / 2;
        if ($this->value === '' && !$this->focused) {
            __ui_text($this->x + 12, $ty, $this->placeholder, Theme::FONT, Theme::PLACEHOLDER);
        } else {
            __ui_text($this->x + 12, $ty, $this->value, Theme::FONT, Theme::TEXT);
        }
        if ($this->focused) {
            $cx = $this->x + 13 + __ui_text_width($this->value, Theme::FONT);
            __ui_line($cx, $this->y + 10, $cx, $this->y + $this->h - 10, Theme::PRIMARY, 1.5);
        }
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'down') {
            $was = $this->focused;
            $this->focused = $this->contains($e['x'], $e['y']);
            if ($was !== $this->focused) {
                __ui_keyboard($this->focused); // mobil: ekran klaviaturasi
            }
            return $was !== $this->focused;
        }
        if ($e['type'] !== 'key' || !$this->focused) {
            return false;
        }
        if (isset($e['text'])) {
            $this->value .= $e['text'];
        } elseif ($e['key'] === 'Backspace') {
            $this->value = mb_substr($this->value, 0, -1);
        } elseif ($e['key'] === 'Enter' && $this->onSubmit !== null) {
            ($this->onSubmit)($this->value);
        } elseif ($e['key'] === 'Escape') {
            $this->focused = false;
            __ui_keyboard(false);
        }
        return true;
    }
}

class Checkbox extends Widget
{
    public function __construct(
        public string $text,
        public bool $checked = false,
        public ?\Closure $onChange = null,
        public bool $strikeWhenChecked = true,
    ) {}

    public function measure(float $maxW): array
    {
        return [30 + __ui_text_width($this->text, Theme::FONT), 28];
    }

    public function draw(): void
    {
        $by = $this->y + ($this->h - 20) / 2;
        if ($this->checked) {
            __ui_rect($this->x, $by, 20, 20, Theme::PRIMARY, 6);
            __ui_line($this->x + 5, $by + 10.5, $this->x + 8.5, $by + 14, Theme::ON_PRIMARY, 2);
            __ui_line($this->x + 8.5, $by + 14, $this->x + 15, $by + 6.5, Theme::ON_PRIMARY, 2);
        } else {
            __ui_rect($this->x, $by, 20, 20, Theme::SURFACE, 6, $this->hover ? Theme::PRIMARY : Theme::BORDER, 1.5);
        }
        $color = $this->checked && $this->strikeWhenChecked ? Theme::MUTED : Theme::TEXT;
        $ty = $this->y + ($this->h - Theme::FONT * 1.25) / 2;
        __ui_text($this->x + 30, $ty, $this->text, Theme::FONT, $color);
        if ($this->checked && $this->strikeWhenChecked) {
            $tw = __ui_text_width($this->text, Theme::FONT);
            __ui_line($this->x + 30, $this->y + $this->h / 2 + 1, $this->x + 30 + $tw, $this->y + $this->h / 2 + 1, Theme::MUTED, 1.2);
        }
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'up' && $this->contains($e['x'], $e['y'])) {
            $this->checked = !$this->checked;
            if ($this->onChange !== null) {
                ($this->onChange)($this->checked);
            }
            return true;
        }
        return false;
    }
}

class Spacer extends Widget
{
    public function __construct(public float $size = 8) {}
    public function measure(float $maxW): array { return [$this->size, $this->size]; }
    public function draw(): void {}
}

/** Gorizontal chiziq (ajratgich) */
class Divider extends Widget
{
    public function measure(float $maxW): array { return [1, 9]; }
    public function draw(): void { __ui_line($this->x, $this->y + 4.5, $this->x + $this->w, $this->y + 4.5, Theme::BORDER, 1); }
}

/** Konteynerlar uchun umumiy asos */
abstract class Box extends Widget
{
    public function __construct(
        public array $items = [],
        public float $gap = 8,
        public float $pad = 0,
        public int $bg = -1,
        public float $radius = 0,
        public int $border = -1,
    ) {}

    public function children(): array { return $this->items; }

    public function draw(): void
    {
        if ($this->bg >= 0 || $this->border >= 0) {
            __ui_rect($this->x, $this->y, $this->w, $this->h, $this->bg, $this->radius, $this->border, 1);
        }
        foreach ($this->items as $it) {
            $it->draw();
        }
    }

    public function event(array $e, App $app): bool
    {
        $changed = false;
        foreach ($this->items as $it) {
            if ($it->event($e, $app)) {
                $changed = true;
            }
        }
        return $changed;
    }
}

class VBox extends Box
{
    public function measure(float $maxW): array
    {
        $w = 0;
        $h = 0;
        foreach ($this->items as $i => $it) {
            [$cw, $ch] = $it->measure($maxW - 2 * $this->pad);
            $w = max($w, $cw);
            $h += $ch + ($i > 0 ? $this->gap : 0);
        }
        return [$w + 2 * $this->pad, $h + 2 * $this->pad];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $inner = $w - 2 * $this->pad;
        // grow() bo'lgan elementlar qolgan balandlikni bo'lishadi (masalan, ScrollView)
        $sizes = [];
        $fixed = 0;
        $growers = 0;
        foreach ($this->items as $i => $it) {
            $sizes[$i] = $it->grow ? 0 : $it->measure($inner)[1];
            if ($it->grow) {
                $growers++;
            } else {
                $fixed += $sizes[$i];
            }
        }
        $free = max(0, $h - 2 * $this->pad - $fixed - $this->gap * max(0, count($this->items) - 1));
        $cy = $y + $this->pad;
        foreach ($this->items as $i => $it) {
            $ch = $it->grow ? $free / $growers : $sizes[$i];
            $it->layout($x + $this->pad, $cy, $inner, $ch);
            $cy += $ch + $this->gap;
        }
    }
}

class HBox extends Box
{
    public function measure(float $maxW): array
    {
        $w = 0;
        $h = 0;
        foreach ($this->items as $i => $it) {
            [$cw, $ch] = $it->measure($maxW);
            $w += $cw + ($i > 0 ? $this->gap : 0);
            $h = max($h, $ch);
        }
        return [$w + 2 * $this->pad, $h + 2 * $this->pad];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $inner = $w - 2 * $this->pad;
        $sizes = [];
        $fixed = 0;
        $growers = 0;
        foreach ($this->items as $i => $it) {
            $sizes[$i] = $it->measure($inner);
            if ($it->grow) {
                $growers++;
            } else {
                $fixed += $sizes[$i][0];
            }
        }
        $free = max(0, $inner - $fixed - $this->gap * (count($this->items) - 1));
        $cx = $x + $this->pad;
        foreach ($this->items as $i => $it) {
            $cw = $it->grow ? $free / $growers : $sizes[$i][0];
            $ch = $sizes[$i][1];
            $it->layout($cx, $y + ($h - $ch) / 2, $cw, $ch);
            $cx += $cw + $this->gap;
        }
    }
}

/** Ilova: oyna, hodisalar sikli, animatsiyalar va chizish */
final class App
{
    public ?Widget $root = null;
    private bool $dirty = true;
    /** @var array<int, array{0: float, 1: float, 2: \Closure, 3: string, 4: ?\Closure}> boshlanish, davomiylik(s), qadam, easing, tugash */
    private array $anims = [];
    /** @var array<int, array{0: float, 1: float, 2: \Closure}> keyingi vaqt, oraliq(s), fn */
    private array $timers = [];
    private int $nextId = 1;
    public static ?App $current = null;
    /** Android "orqaga" tugmasi: false qaytarsa — ilova yopilmaydi */
    public ?\Closure $onBack = null;

    public function __construct(
        public string $title = 'phpn',
        public int $width = 480,
        public int $height = 640,
        public int $bg = Theme::BG,
    ) {
        self::$current = $this;
    }

    /**
     * Animatsiya: $ms davomida $step(float $t) chaqiriladi (t: 0..1, easing qo'llangan), oxirida $done().
     * @return int identifikator (stop() uchun)
     */
    public function animate(float $ms, \Closure $step, string $ease = 'out', ?\Closure $done = null): int
    {
        $id = $this->nextId++;
        $this->anims[$id] = [microtime(true), max(0.001, $ms / 1000), $step, $ease, $done];
        $this->dirty = true;
        return $id;
    }

    /** Davriy taymer: har $ms millisekundda $fn(); true qaytarsa — oyna qayta chiziladi */
    public function every(float $ms, \Closure $fn): int
    {
        $id = $this->nextId++;
        $this->timers[$id] = [microtime(true) + $ms / 1000, $ms / 1000, $fn];
        return $id;
    }

    public function stop(int $id): void
    {
        unset($this->anims[$id], $this->timers[$id]);
    }

    public function animating(): bool
    {
        return $this->anims !== [];
    }

    /** Tungi/yorug' mavzu (butun ilova darhol qayta bo'yaladi) */
    public function setDark(bool $dark): void
    {
        Theme::dark($dark);
        $this->dirty = true;
    }

    /** animatsiya va taymerlarni bir qadam surish */
    private function tick(): void
    {
        $now = microtime(true);
        foreach ($this->anims as $id => [$t0, $dur, $step, $ease, $done]) {
            $t = min(1.0, ($now - $t0) / $dur);
            $step(Ease::apply($ease, $t));
            if ($t >= 1.0) {
                unset($this->anims[$id]);
                if ($done !== null) {
                    $done();
                }
            }
            $this->dirty = true;
        }
        foreach ($this->timers as $id => [$at, $every, $fn]) {
            if ($now >= $at && isset($this->timers[$id])) {
                $this->timers[$id][0] = $now + $every;
                if ($fn() === true) {
                    $this->dirty = true;
                }
            }
        }
    }

    private function pollTimeout(): int
    {
        if ($this->anims !== []) {
            return 16; // ~60 kadr/s
        }
        $wait = 100.0;
        $now = microtime(true);
        foreach ($this->timers as [$at]) {
            $wait = min($wait, max(0.0, ($at - $now) * 1000));
        }
        return (int)ceil($wait);
    }

    public function run(Widget $root): void
    {
        $this->root = $root;
        __ui_palette(Theme::$palette);
        __ui_open($this->title, $this->width, $this->height);
        $this->render();
        while (true) {
            $e = __ui_poll($this->pollTimeout());
            $this->tick();
            if ($e !== null) {
                $type = $e['type'];
                if ($type === 'close') {
                    break;
                }
                if ($type === 'back') {
                    // Android "orqaga" tugmasi: onBack false qaytarsa — ilova ichida ushlandi
                    if ($this->onBack === null || ($this->onBack)() !== false) {
                        break;
                    }
                    $this->dirty = true;
                } elseif ($type === 'resize') {
                    $this->width = $e['w'];
                    $this->height = $e['h'];
                    $this->dirty = true;
                } elseif ($type === 'expose') {
                    $this->dirty = true;
                } else {
                    if ($type === 'move' && $this->updateHover($this->root, $e['x'], $e['y'])) {
                        $this->dirty = true;
                    }
                    if ($this->root->event($e, $this)) {
                        $this->dirty = true;
                    }
                }
            }
            if ($this->dirty) {
                $this->render();
            }
        }
        __ui_close();
    }

    public function invalidate(): void { $this->dirty = true; }

    public function render(): void
    {
        __ui_clear($this->bg);
        $this->root->layout(0, 0, $this->width, $this->height);
        $this->root->draw();
        __ui_present();
        $this->dirty = false;
    }

    /** Oynaning joriy holatini PNG faylga saqlash */
    public function screenshot(string $path): bool { return __ui_save_png($path); }

    private function updateHover(Widget $w, float $x, float $y): bool
    {
        $changed = false;
        $h = $w->contains($x, $y);
        if ($h !== $w->hover) {
            $w->hover = $h;
            $changed = true;
        }
        foreach ($w->children() as $c) {
            if ($this->updateHover($c, $x, $y)) {
                $changed = true;
            }
        }
        return $changed;
    }
}

/**
 * Aylantiriladigan soha asosi: g'ildirak, barmoq bilan surish (inersiya bilan), aylantirish chizig'i.
 * ScrollView va ListView shundan meros oladi.
 */
/** imo-ishora egasi: gorizontal surish boshlangan vidjet (aylantirish to'xtaydi) */
final class Gesture
{
    public static ?object $owner = null;
    /** aylantirish boshlangan sari oshadi (uzoq bosishni bekor qilish uchun) */
    public static int $scrolls = 0;
}

abstract class Scrollable extends Widget
{
    public float $offset = 0;
    /** tortib yangilash: tortilgan masofa va yangilanish holati */
    public float $pull = 0;
    public bool $refreshing = false;
    protected ?\Closure $onRefresh = null;
    protected float $contentH = 0;
    private ?float $dragY = null;
    private float $dragStart = 0;
    private bool $dragging = false;
    private float $velocity = 0;
    private float $lastT = 0;
    private int $fling = 0;

    public function __construct(public float $height = 0)
    {
        $this->grow = $height <= 0; // balandlik berilmasa — VBox'dagi bo'sh joyni egallaydi
    }

    public function maxOffset(): float
    {
        return max(0.0, $this->contentH - $this->h);
    }

    /** Silliq aylantirish (animatsiya bilan) */
    public function scrollTo(float $offset, ?App $app = null): void
    {
        $target = max(0.0, min($this->maxOffset(), $offset));
        $app ??= App::$current;
        if ($app === null) {
            $this->offset = $target;
            return;
        }
        $from = $this->offset;
        $app->stop($this->fling);
        $this->fling = $app->animate(220, function (float $t) use ($from, $target) {
            $this->offset = $from + ($target - $from) * $t;
        });
    }

    /** bolalarga uzatiladigan hodisa */
    abstract protected function childEvent(array $e, App $app): bool;

    public function event(array $e, App $app): bool
    {
        $type = $e['type'];
        $inside = isset($e['x']) && $this->contains($e['x'], $e['y']);
        if ($type === 'scroll') {
            if (!$inside) {
                return $this->childEvent($e, $app);
            }
            $this->scrollTo(($this->fling ? $this->offset : $this->offset) + $e['dy'] * 56, $app);
            return true;
        }
        if ($type === 'down' && $inside) {
            $app->stop($this->fling);
            $this->dragY = $e['y'];
            $this->dragStart = $this->offset;
            $this->dragging = false;
            $this->velocity = 0;
            $this->lastT = microtime(true);
        } elseif ($type === 'move' && $this->dragY !== null && Gesture::$owner !== null) {
            $this->dragY = null; // bola gorizontal surishni egalladi
        } elseif ($type === 'move' && $this->dragY !== null) {
            $dy = $this->dragY - $e['y'];
            if (!$this->dragging && abs($dy) > 6) {
                $this->dragging = true; // endi bu bosish emas, surish
                Gesture::$scrolls++;
            }
            if ($this->dragging) {
                $prev = $this->offset;
                $raw = $this->dragStart + $dy;
                if ($this->onRefresh !== null && !$this->refreshing) {
                    $this->pull = $raw < 0 ? min(110.0, -$raw * 0.55) : 0.0;
                }
                $this->offset = max(0.0, min($this->maxOffset(), $raw));
                $now = microtime(true);
                $dt = max(0.001, $now - $this->lastT);
                $this->velocity = 0.6 * $this->velocity + 0.4 * (($this->offset - $prev) / $dt);
                $this->lastT = $now;
                return true;
            }
        } elseif ($type === 'up' && $this->dragY !== null) {
            $this->dragY = null;
            if ($this->dragging) {
                $this->dragging = false;
                if ($this->pull > 0) {
                    $this->releasePull($app);
                    return true;
                }
                $v = $this->velocity;
                if (abs($v) > 200 && microtime(true) - $this->lastT < 0.1) { // inersiya
                    $from = $this->offset;
                    $dist = max(-3000.0, min(3000.0, $v * 0.35));
                    $this->fling = $app->animate(650, function (float $t) use ($from, $dist) {
                        $this->offset = max(0.0, min($this->maxOffset(), $from + $dist * $t));
                    });
                }
                return true; // surishdan keyin "bosish" bolaga bormaydi
            }
        }
        // kesilgan (ko'rinmaydigan) joydagi bosishlar bolalarga bormaydi
        if (isset($e['x']) && !$inside && ($type === 'down' || $type === 'up')) {
            return false;
        }
        return $this->childEvent($e, $app);
    }

    private function releasePull(App $app): void
    {
        $from = $this->pull;
        if ($from < 64 || $this->onRefresh === null) {
            $app->animate(200, function (float $t) use ($from) {
                $this->pull = $from * (1 - $t);
            });
            return;
        }
        // yangilash: indikator 56px'da turadi, ish bajariladi, keyin yopiladi
        $this->refreshing = true;
        $app->animate(180, function (float $t) use ($from) {
            $this->pull = $from + (56 - $from) * $t;
        }, 'out', function () use ($app) {
            ($this->onRefresh)();
            $app->animate(260, function (float $t) {
                $this->pull = 56 * (1 - $t);
            }, 'out', function () {
                $this->refreshing = false;
                $this->pull = 0;
            });
        });
    }

    protected function drawScrollbar(): void
    {
        if ($this->contentH <= $this->h + 0.5) {
            return;
        }
        $th = max(28.0, $this->h * $this->h / $this->contentH);
        $ty = $this->y + ($this->h - $th) * ($this->offset / $this->maxOffset());
        __ui_rect($this->x + $this->w - 6, $ty + 2, 4, $th - 4, Theme::SCROLLBAR, 2);
    }
}

/** Ichidagi bitta vidjetni (odatda VBox) aylantiradi */
class ScrollView extends Scrollable
{
    public function __construct(public Widget $child, float $height = 0)
    {
        parent::__construct($height);
    }

    public function children(): array { return [$this->child]; }

    public function measure(float $maxW): array
    {
        [$cw, $ch] = $this->child->measure($maxW);
        return [$cw, $this->height > 0 ? $this->height : min($ch, 400)];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $this->contentH = $this->child->measure($w - 8)[1];
        $this->offset = max(0.0, min($this->maxOffset(), $this->offset));
        $this->child->layout($x, $y - $this->offset, $w - 8, $this->contentH);
    }

    public function draw(): void
    {
        __ui_clip($this->x, $this->y, $this->w, $this->h);
        $this->child->draw();
        __ui_unclip();
        $this->drawScrollbar();
    }

    protected function childEvent(array $e, App $app): bool
    {
        return $this->child->event($e, $app);
    }
}

/**
 * Virtual ro'yxat: faqat ko'rinib turgan qatorlar yaratiladi va chiziladi — 100 000 qator ham tez.
 * $builder(int $i): Widget — i-qator vidjeti. Ma'lumot o'zgarsa: $list->refresh($yangiSoni).
 */
class ListView extends Scrollable
{
    /** @var array<int, Widget> */
    private array $rows = [];
    /** yaratilgan qator vidjetlari soni (statistika) */
    public int $built = 0;

    public function __construct(public int $count, public float $rowHeight, public \Closure $builder, float $height = 0, public float $gap = 0)
    {
        parent::__construct($height);
    }

    public function refresh(?int $count = null): void
    {
        if ($count !== null) {
            $this->count = $count;
        }
        $this->rows = [];
    }

    /** @return array{0: int, 1: int} ko'rinadigan qatorlar [birinchi, oxirgi] */
    public function visibleRange(): array
    {
        $step = $this->rowHeight + $this->gap;
        $first = max(0, (int)floor($this->offset / $step));
        $last = min($this->count - 1, (int)floor(($this->offset + $this->h) / $step));
        return [$first, $last];
    }

    public function children(): array { return array_values($this->rows); }

    public function measure(float $maxW): array
    {
        return [$maxW, $this->height > 0 ? $this->height : min(400.0, $this->count * ($this->rowHeight + $this->gap))];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $step = $this->rowHeight + $this->gap;
        $this->contentH = max(0.0, $this->count * $step - $this->gap);
        $this->offset = max(0.0, min($this->maxOffset(), $this->offset));
        [$first, $last] = $this->visibleRange();
        $keep = [];
        for ($i = $first; $i <= $last; $i++) {
            if (!isset($this->rows[$i])) {
                $this->rows[$i] = ($this->builder)($i);
                $this->built++;
            }
            $row = $this->rows[$i];
            $row->layout($x, $y + $i * $step - $this->offset, $w - 8, $this->rowHeight);
            $keep[$i] = $row;
        }
        $this->rows = $keep; // ko'rinmay qolganlari tashlanadi (GC yig'adi)
    }

    public function draw(): void
    {
        __ui_clip($this->x, $this->y, $this->w, $this->h);
        foreach ($this->rows as $row) {
            $row->draw();
        }
        __ui_unclip();
        $this->drawScrollbar();
    }

    protected function childEvent(array $e, App $app): bool
    {
        $changed = false;
        foreach ($this->rows as $row) {
            if ($row->event($e, $app)) {
                $changed = true;
            }
        }
        return $changed;
    }
}

/** Rasm: PNG/JPEG/BMP/GIF fayldan (yoki baytlardan: Image::fromBytes). fit: 'cover' | 'contain' | 'fill' */
class Image extends Widget
{
    private int $id = 0;
    public int $iw = 0;
    public int $ih = 0;
    public float $alpha = 1.0;

    public function __construct(
        public string $path = '',
        public float $width = 0,
        public float $height = 0,
        public float $radius = 0,
        public string $fit = 'cover',
    ) {
        if ($path !== '') {
            $r = __ui_image_load($path);
            if ($r !== false) {
                [$this->id, $this->iw, $this->ih] = $r;
            }
        }
    }

    public static function fromBytes(string $data, float $width = 0, float $height = 0, float $radius = 0): Image
    {
        $img = new Image('', $width, $height, $radius);
        $r = __ui_image_from($data);
        if ($r !== false) {
            [$img->id, $img->iw, $img->ih] = $r;
        }
        return $img;
    }

    public function loaded(): bool
    {
        return $this->id > 0;
    }

    public function measure(float $maxW): array
    {
        $w = $this->width ?: min($maxW, (float)$this->iw);
        $h = $this->height ?: ($this->iw ? $w * $this->ih / $this->iw : 0);
        return [$w, $h];
    }

    public function draw(): void
    {
        if (!$this->id) { // yuklanmagan: bo'sh joy
            __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::HOVER, $this->radius, Theme::BORDER, 1);
            return;
        }
        $x = $this->x;
        $y = $this->y;
        $w = $this->w;
        $h = $this->h;
        if ($this->fit === 'contain' && $this->iw && $this->ih) {
            $s = min($w / $this->iw, $h / $this->ih);
            $x += ($w - $this->iw * $s) / 2;
            $y += ($h - $this->ih * $s) / 2;
            $w = $this->iw * $s;
            $h = $this->ih * $s;
        }
        __ui_image($this->id, $x, $y, $w, $h, $this->radius, $this->alpha, $this->fit === 'cover');
    }
}

/** Yoqish/o'chirish tugmasi (animatsiyali). PHP'da `switch` kalit so'z bo'lgani uchun nomi Toggle. */
class Toggle extends Widget
{
    private float $pos;

    public function __construct(public bool $on = false, public ?\Closure $onChange = null, public string $text = '')
    {
        $this->pos = $on ? 1.0 : 0.0;
    }

    public function measure(float $maxW): array
    {
        return [46 + ($this->text !== '' ? 12 + __ui_text_width($this->text, Theme::FONT) : 0), 30];
    }

    public function draw(): void
    {
        $ty = $this->y + ($this->h - 26) / 2;
        $tx = $this->x + $this->w - 46;
        if ($this->text !== '') {
            __ui_text($this->x, $this->y + ($this->h - Theme::FONT * 1.25) / 2, $this->text, Theme::FONT, Theme::TEXT);
        }
        __ui_rect($tx, $ty, 46, 26, Theme::mix(Theme::BORDER, Theme::PRIMARY, $this->pos), 13);
        __ui_circle($tx + 13 + 20 * $this->pos, $ty + 13, 10, 0xFFFFFF);
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'up' && $this->contains($e['x'], $e['y'])) {
            $this->on = !$this->on;
            $from = $this->pos;
            $to = $this->on ? 1.0 : 0.0;
            $app->animate(240, function (float $t) use ($from, $to) {
                $this->pos = $from + ($to - $from) * $t;
            }, 'back');
            if ($this->onChange !== null) {
                ($this->onChange)($this->on);
            }
            return true;
        }
        return false;
    }
}

/** Jarayon chizig'i: value 0..1 (null — cheksiz animatsiya) */
class ProgressBar extends Widget
{
    private float $phase = 0;
    private int $timer = 0;

    public function __construct(public ?float $value = 0.0, public float $thickness = 6) {}

    public function measure(float $maxW): array { return [$maxW, $this->thickness + 4]; }

    public function draw(): void
    {
        $y = $this->y + ($this->h - $this->thickness) / 2;
        $r = $this->thickness / 2;
        __ui_rect($this->x, $y, $this->w, $this->thickness, Theme::PRIMARY_SOFT, $r);
        if ($this->value === null) {
            if ($this->timer === 0 && App::$current !== null) {
                $this->timer = App::$current->every(16, function () {
                    $this->phase = fmod($this->phase + 0.012, 1.0);
                    return true;
                });
            }
            $seg = $this->w * 0.3;
            __ui_clip($this->x, $y, $this->w, $this->thickness);
            __ui_rect($this->x - $seg + ($this->w + $seg) * $this->phase, $y, $seg, $this->thickness, Theme::PRIMARY, $r);
            __ui_unclip();
            return;
        }
        $v = max(0.0, min(1.0, $this->value));
        if ($v > 0) {
            __ui_rect($this->x, $y, max($this->thickness, $this->w * $v), $this->thickness, Theme::PRIMARY, $r);
        }
    }
}
