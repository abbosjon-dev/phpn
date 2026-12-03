<?php
// phpn UI — vidjetlar kutubxonasi. To'liq PHP sintaksisida yozilgan va dastur bilan birga
// native kodga kompilyatsiya qilinadi. Pastki qatlam: __ui_* grafik primitivlari
// (Linux: runtime/ui_x11.c — X11 + cairo). Boshqa platformaga o'tish uchun faqat o'sha qatlam almashtiriladi.

namespace Phpn\Ui;

final class Theme
{
    const BG = 0xF3F4F8;
    const SURFACE = 0xFFFFFF;
    const TEXT = 0x111827;
    const MUTED = 0x6B7280;
    const BORDER = 0xD9DDE5;
    const PRIMARY = 0x4F46E5;
    const PRIMARY_HOVER = 0x4338CA;
    const PRIMARY_SOFT = 0xEEF2FF;
    const DANGER = 0xDC2626;
    const SUCCESS = 0x16A34A;
    const FONT = 14;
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
            'primary' => [$this->hover ? Theme::PRIMARY_HOVER : Theme::PRIMARY, 0xFFFFFF, -1],
            'danger' => [$this->hover ? 0xFEE2E2 : Theme::SURFACE, Theme::DANGER, 0xFCA5A5],
            'ghost' => [$this->hover ? 0xE5E7EB : Theme::BG, Theme::MUTED, -1],
            default => [$this->hover ? 0xF3F4F6 : Theme::SURFACE, Theme::TEXT, Theme::BORDER],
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
            __ui_text($this->x + 12, $ty, $this->placeholder, Theme::FONT, 0x9CA3AF);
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
            __ui_line($this->x + 5, $by + 10.5, $this->x + 8.5, $by + 14, 0xFFFFFF, 2);
            __ui_line($this->x + 8.5, $by + 14, $this->x + 15, $by + 6.5, 0xFFFFFF, 2);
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
        $cy = $y + $this->pad;
        foreach ($this->items as $it) {
            [, $ch] = $it->measure($w - 2 * $this->pad);
            $it->layout($x + $this->pad, $cy, $w - 2 * $this->pad, $ch);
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

/** Ilova: oyna, hodisalar sikli va chizish */
final class App
{
    public ?Widget $root = null;
    private bool $dirty = true;

    public function __construct(
        public string $title = 'phpn',
        public int $width = 480,
        public int $height = 640,
        public int $bg = Theme::BG,
    ) {}

    public function run(Widget $root): void
    {
        $this->root = $root;
        __ui_open($this->title, $this->width, $this->height);
        $this->render();
        while (true) {
            $e = __ui_poll(100);
            if ($e === null) {
                continue;
            }
            $type = $e['type'];
            if ($type === 'close') {
                break;
            }
            if ($type === 'resize') {
                $this->width = $e['w'];
                $this->height = $e['h'];
                $this->dirty = true;
            } elseif ($type === 'expose') {
                $this->dirty = true;
            } elseif ($type === 'move') {
                if ($this->updateHover($this->root, $e['x'], $e['y'])) {
                    $this->dirty = true;
                }
            } elseif ($this->root->event($e, $this)) {
                $this->dirty = true;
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
