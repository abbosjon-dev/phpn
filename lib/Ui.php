<?php
// phpn UI — the widget library. Written in plain PHP and compiled to native code
// together with the program. Lower layer: the __ui_* graphics primitives
// (Linux: runtime/ui_x11.c — X11 + cairo). Porting to another platform only requires replacing that layer.

namespace Phpn\Ui;

/**
 * Theme: color tokens (negative numbers) are resolved from the current palette at draw time — so
 * Theme::dark() repaints the whole app instantly. Plain 0xRRGGBB colors work as well.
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

    /** Dark (true) or light (false) theme */
    public static function dark(bool $on = true): void
    {
        self::$isDark = $on;
        self::$palette = $on ? self::DARK : self::LIGHT;
        __ui_palette(self::$palette);
    }

    /** Custom palette: in [BG, SURFACE, TEXT, ...] order (same order as LIGHT) */
    public static function custom(array $palette): void
    {
        self::$palette = $palette + self::LIGHT;
        __ui_palette(self::$palette);
    }

    /** whether the current background is dark (per the palette) */
    public static function isDarkColor(): bool
    {
        $bg = self::$palette[0];
        return (0.299 * (($bg >> 16) & 255) + 0.587 * (($bg >> 8) & 255) + 0.114 * ($bg & 255)) < 128;
    }

    /** Token -> actual 0xRRGGBB */
    public static function rgb(int $c): int
    {
        return $c <= -100 ? (self::$palette[-100 - $c] ?? 0xFF00FF) : $c;
    }

    /** Linear interpolation between two colors (for animations), $t: 0..1 */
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

/** Easing functions: t (0..1) -> value */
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

    /** Desired size: [width, height] */
    abstract public function measure(float $maxW): array;

    abstract public function draw(): void;

    public function layout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x;
        $this->y = $y;
        $this->w = $w;
        $this->h = $h;
    }

    /** Handle an event; true — the window needs a redraw */
    public function event(array $e, App $app): bool { return false; }

    public function children(): array { return []; }

    /** mouse cursor over this widget: "text" (I-beam), "pointer" (hand), "" — the parent's / default */
    public function cursor(): string { return ''; }

    public function contains(float $px, float $py): bool
    {
        return $px >= $this->x && $px < $this->x + $this->w && $py >= $this->y && $py < $this->y + $this->h;
    }

    /** Fill the remaining free space inside an HBox */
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
    public TextEdit $edit;

    public function __construct(public string $placeholder = '', public ?\Closure $onSubmit = null)
    {
        $this->edit = new TextEdit();
    }

    public function measure(float $maxW): array { return [220, 40]; }

    public function cursor(): string { return 'text'; }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::SURFACE, 9, $this->focused ? Theme::PRIMARY : Theme::BORDER, $this->focused ? 2 : 1);
        $ty = $this->y + ($this->h - Theme::FONT * 1.25) / 2;
        if ($this->value === '' && !$this->focused) {
            __ui_text($this->x + 12, $ty, $this->placeholder, Theme::FONT, Theme::PLACEHOLDER);
            return;
        }
        __ui_clip($this->x + 6, $this->y, $this->w - 12, $this->h);
        $this->edit->paint($this->value, $this->x + 12, $ty, $this->w - 24, $this->y + 10, $this->h - 20, Theme::FONT, $this->focused);
        __ui_unclip();
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'down') {
            $was = $this->focused;
            $this->focused = $this->contains($e['x'], $e['y']);
            if ($was !== $this->focused || $this->focused) {
                __ui_keyboard($this->focused); // mobile: on-screen keyboard (a tap on the focused field brings it back)
            }
            if ($this->focused) {
                $this->edit->pointer($e, $this->value, $this->x + 12, Theme::FONT);
                return true;
            }
            return $was;
        }
        if ($e['type'] === 'move' || $e['type'] === 'up') {
            return $this->focused && $this->edit->pointer($e, $this->value, $this->x + 12, Theme::FONT);
        }
        if ($e['type'] !== 'key' || !$this->focused) {
            return false;
        }
        if ($this->edit->key($e, $this->value) !== TextEdit::NONE) {
            return true;
        }
        if ($e['key'] === 'Enter' && $this->onSubmit !== null) {
            ($this->onSubmit)($this->value);
        } elseif ($e['key'] === 'Escape') {
            $this->focused = false;
            __ui_keyboard(false);
        }
        return true;
    }
}

/**
 * Single-line text editing for text fields: caret, selection (Shift+arrows, mouse drag, double click: a word),
 * clipboard (Ctrl/Cmd+C, X, V), select all (Ctrl/Cmd+A), word jumps (Ctrl/Alt+arrows). Positions are in characters.
 * The value itself stays in the widget (passed by reference); this keeps the caret, the selection and the scroll.
 */
final class TextEdit
{
    const NONE = 0;    // not an editing key
    const MOVED = 1;   // caret or selection changed (or copied)
    const CHANGED = 2; // the text changed
    public int $caret = -1; // -1: at the end
    public int $anchor = -1;
    /** password fields: no copy / cut */
    public bool $secret = false;
    private float $scroll = 0;
    private bool $dragging = false;
    private float $lastDown = -1;
    private int $lastAt = -1;

    /** caret to the end, no selection (value set from outside) */
    public function reset(): void
    {
        $this->caret = $this->anchor = -1;
        $this->dragging = false;
    }

    /** [start, end] of the selection (start === end: just the caret) */
    public function range(string $v): array
    {
        $n = mb_strlen($v);
        $c = $this->caret < 0 || $this->caret > $n ? $n : $this->caret;
        $a = $this->anchor < 0 || $this->anchor > $n ? $n : $this->anchor;
        return [min($a, $c), max($a, $c)];
    }

    private function pos(string $v): int
    {
        $n = mb_strlen($v);
        return $this->caret < 0 || $this->caret > $n ? $n : $this->caret;
    }

    public function selected(string $v): string
    {
        [$a, $b] = $this->range($v);
        return mb_substr($v, $a, $b - $a);
    }

    public function selectAll(string $v): void
    {
        $this->anchor = 0;
        $this->caret = mb_strlen($v);
    }

    /** replace the selection with $s (typing, paste, delete) */
    public function insert(string &$v, string $s): void
    {
        [$a, $b] = $this->range($v);
        $v = mb_substr($v, 0, $a) . $s . mb_substr($v, $b);
        $this->caret = $this->anchor = $a + mb_strlen($s);
    }

    /** next word boundary from $i in direction $dir (-1 / 1) */
    private static function word(string $v, int $i, int $dir): int
    {
        $n = mb_strlen($v);
        $isWord = fn (int $k) => $k >= 0 && $k < $n && trim(mb_substr($v, $k, 1)) !== '';
        if ($dir < 0) {
            while ($i > 0 && !$isWord($i - 1)) {
                $i--;
            }
            while ($i > 0 && $isWord($i - 1)) {
                $i--;
            }
        } else {
            while ($i < $n && !$isWord($i)) {
                $i++;
            }
            while ($i < $n && $isWord($i)) {
                $i++;
            }
        }
        return $i;
    }

    /** a key event: NONE (not handled — Enter, Escape, Tab ...), MOVED or CHANGED */
    public function key(array $e, string &$v): int
    {
        $key = $e['key'] ?? null;
        $mod = !empty($e['ctrl']);
        $shift = !empty($e['shift']);
        if ($mod && $key === null && isset($e['text']) && strlen((string)$e['text']) === 1) {
            $key = strtolower((string)$e['text']); // a backend that reports Ctrl+C as text "c" with ctrl
        }
        $n = mb_strlen($v);
        [$a, $b] = $this->range($v);
        if (isset($e['text']) && !$mod) {
            $this->insert($v, (string)$e['text']);
            return self::CHANGED;
        }
        if ($mod && is_string($key) && strlen($key) === 1) {
            switch (strtolower($key)) {
                case 'a':
                    $this->selectAll($v);
                    return self::MOVED;
                case 'c':
                    if ($a < $b && !$this->secret) {
                        __ui_clipboard_set($this->selected($v));
                    }
                    return self::MOVED;
                case 'x':
                    if ($a === $b || $this->secret) {
                        return self::MOVED;
                    }
                    __ui_clipboard_set($this->selected($v));
                    $this->insert($v, '');
                    return self::CHANGED;
                case 'v':
                    $t = str_replace(["\r\n", "\n", "\r", "\t"], [' ', ' ', ' ', ' '], (string)__ui_clipboard_get());
                    if ($t === '') {
                        return self::MOVED;
                    }
                    $this->insert($v, $t);
                    return self::CHANGED;
            }
            return self::NONE;
        }
        $word = $mod || !empty($e['alt']);
        $c = $this->pos($v);
        switch ($key) {
            case 'Left':
            case 'Right':
                $dir = $key === 'Left' ? -1 : 1;
                if ($a < $b && !$shift) {
                    $to = $dir < 0 ? $a : $b;
                } else {
                    $to = $word ? self::word($v, $c, $dir) : max(0, min($n, $c + $dir));
                }
                break;
            case 'Home':
            case 'Up':
            case 'PageUp':
                $to = 0;
                break;
            case 'End':
            case 'Down':
            case 'PageDown':
                $to = $n;
                break;
            case 'Backspace':
            case 'Delete':
                if ($a === $b) {
                    $dir = $key === 'Backspace' ? -1 : 1;
                    $to = $word ? self::word($v, $c, $dir) : max(0, min($n, $c + $dir));
                    if ($to === $c) {
                        return self::MOVED;
                    }
                    $this->anchor = $c;
                    $this->caret = $to;
                }
                $this->insert($v, '');
                return self::CHANGED;
            default:
                return self::NONE;
        }
        $this->caret = $to;
        if (!$shift) {
            $this->anchor = $to;
        } elseif ($this->anchor < 0 || $this->anchor > $n) {
            $this->anchor = $c;
        }
        return self::MOVED;
    }

    /** character index at x ($x0: where the text starts on screen) */
    public function indexAt(string $v, float $x, float $x0, float $size): int
    {
        $n = mb_strlen($v);
        $dx = $x - ($x0 - $this->scroll);
        $prev = 0.0;
        for ($i = 1; $i <= $n; $i++) {
            $w = __ui_text_width(mb_substr($v, 0, $i), $size);
            if ($dx < ($prev + $w) / 2) {
                return $i - 1;
            }
            $prev = $w;
        }
        return $n;
    }

    /** mouse: down places the caret (Shift+click extends, double click selects a word), dragging selects */
    public function pointer(array $e, string $v, float $x0, float $size, string $shown = ''): bool
    {
        $t = $e['type'];
        if ($t === 'up') {
            $was = $this->dragging;
            $this->dragging = false;
            return $was;
        }
        if ($t === 'move' && !$this->dragging) {
            return false;
        }
        $i = $this->indexAt($shown !== '' ? $shown : $v, (float)$e['x'], $x0, $size);
        if ($t === 'move') {
            $old = $this->caret;
            $this->caret = $i;
            return $old !== $i;
        }
        $now = __ui_now();
        if ($now - $this->lastDown < 0.4 && $i === $this->lastAt) {
            // double click: the word under the pointer
            $this->anchor = self::word($v, min(mb_strlen($v), $i + 1), -1);
            $this->caret = self::word($v, $this->anchor, 1);
            $this->lastDown = -1;
            return true;
        }
        $this->lastDown = $now;
        $this->lastAt = $i;
        if (empty($e['shift'])) {
            $this->anchor = $i;
        } elseif ($this->anchor < 0) {
            $this->anchor = $this->pos($v);
        }
        $this->caret = $i;
        $this->dragging = true;
        return true;
    }

    /**
     * Draws the text at ($x, $ty) inside a $w wide area (the caller clips), with the selection and the caret
     * ($cy, $ch: the caret's top and height). Long text scrolls so the caret stays visible.
     */
    public function paint(string $shown, float $x, float $ty, float $w, float $cy, float $ch, float $size, bool $focused, int $color = Theme::TEXT): void
    {
        $n = mb_strlen($shown);
        $tw = __ui_text_width($shown, $size);
        $c = $this->pos($shown);
        $cx = $c >= $n ? $tw : __ui_text_width(mb_substr($shown, 0, $c), $size);
        if ($cx - $this->scroll > $w) {
            $this->scroll = $cx - $w;
        } elseif ($cx < $this->scroll) {
            $this->scroll = $cx;
        }
        $this->scroll = max(0.0, min($this->scroll, $tw - $w));
        $ox = $x - $this->scroll;
        [$a, $b] = $this->range($shown);
        if ($focused && $a < $b) {
            $sa = __ui_text_width(mb_substr($shown, 0, $a), $size);
            $sb = __ui_text_width(mb_substr($shown, 0, $b), $size);
            __ui_rect($ox + $sa, $cy, $sb - $sa, $ch, (0x48 << 24) | Theme::rgb(Theme::PRIMARY), 2); // translucent accent
        }
        __ui_text($ox, $ty, $shown, $size, $color);
        if ($focused && $a === $b) {
            __ui_line($ox + $cx + 1, $cy, $ox + $cx + 1, $cy + $ch, Theme::PRIMARY, 1.6);
        }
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

/** Horizontal line (divider) */
class Divider extends Widget
{
    public function measure(float $maxW): array { return [1, 9]; }
    public function draw(): void { __ui_line($this->x, $this->y + 4.5, $this->x + $this->w, $this->y + 4.5, Theme::BORDER, 1); }
}

/** Common base for containers */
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
        // grow() children share the remaining height (e.g. ScrollView)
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

/** App: window, event loop, animations and drawing */
final class App
{
    public ?Widget $root = null;
    private bool $dirty = true;
    /** @var array<int, array{0: float, 1: float, 2: \Closure, 3: string, 4: ?\Closure}> start, duration(s), step, easing, done */
    private array $anims = [];
    /** @var array<int, array{0: float, 1: float, 2: \Closure}> next time, interval(s), fn */
    private array $timers = [];
    private int $nextId = 1;
    public static ?App $current = null;
    /** Android "back" button: if it returns false, the app is not closed */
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
     * Animation: calls $step(float $t) for $ms (t: 0..1, with easing applied), then $done() at the end.
     * @return int identifier (for stop())
     */
    public function animate(float $ms, \Closure $step, string $ease = 'out', ?\Closure $done = null): int
    {
        $id = $this->nextId++;
        $this->anims[$id] = [__ui_now(), max(0.001, $ms / 1000), $step, $ease, $done];
        $this->dirty = true;
        return $id;
    }

    /** Periodic timer: $fn() every $ms milliseconds; if it returns true, the window is redrawn */
    public function every(float $ms, \Closure $fn): int
    {
        $id = $this->nextId++;
        $this->timers[$id] = [__ui_now() + $ms / 1000, $ms / 1000, $fn];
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

    /** Dark/light theme (the whole app is repainted instantly) */
    public function setDark(bool $dark): void
    {
        Theme::dark($dark);
        $this->dirty = true;
    }

    /** advance animations and timers by one step */
    private function tick(): void
    {
        // background tasks: WebSocket messages, async http() results (their callbacks update stores)
        if (\PhpnLoop::run()) {
            $this->dirty = true;
        }
        $now = __ui_now();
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
        if ($this->anims !== [] || \PhpnLoop::$busy > 0) {
            return 16; // ~60 fps; also while async requests are in flight, so their results show up at once
        }
        $wait = 100.0;
        $now = __ui_now();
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
        // phones and browsers may open at a different size than requested (iOS safe area, narrow web page)
        [$w, $h] = __ui_size();
        if ($w > 0 && $h > 0) {
            $this->width = $w;
            $this->height = $h;
        }
        // desktop live resize (Win32 sizing loop, Cocoa live resize): relayout and repaint while the edge is dragged
        __ui_live(function (array $e): void {
            $this->width = $e['w'];
            $this->height = $e['h'];
            $this->tick();
            $this->render();
        });
        $this->render();
        $cursor = '';
        while (true) {
            $e = __ui_poll($this->pollTimeout());
            $this->tick();
            if ($e !== null) {
                $type = $e['type'];
                if ($type === 'close') {
                    break;
                }
                if ($type === 'back') {
                    // Android "back" button: if onBack returns false, it was handled inside the app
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
                    if ($type === 'move' || $type === 'up') {
                        // mouse cursor: I-beam over text fields, a hand over buttons and links
                        $c = self::cursorOf($this->root);
                        if ($c !== $cursor) {
                            $cursor = $c;
                            __ui_cursor($c === '' ? 'default' : $c);
                        }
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

    /** Save the current window contents to a PNG file */
    public function screenshot(string $path): bool { return __ui_save_png($path); }

    /** cursor of the deepest hovered widget that has one */
    private static function cursorOf(Widget $w): string
    {
        $c = $w->cursor();
        foreach ($w->children() as $k) {
            if ($k->hover && ($kc = self::cursorOf($k)) !== '') {
                $c = $kc;
            }
        }
        return $c;
    }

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
 * Base for scrollable areas: mouse wheel, touch dragging (with inertia), scrollbar.
 * ScrollView and ListView extend it.
 */
/** gesture owner: the widget where a horizontal swipe started (scrolling stops) */
final class Gesture
{
    public static ?object $owner = null;
    /** incremented each time scrolling starts (used to cancel long presses) */
    public static int $scrolls = 0;
}

abstract class Scrollable extends Widget
{
    public float $offset = 0;
    /** pull-to-refresh: pulled distance and refresh state */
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
    /** target of the wheel animation in progress */
    private ?float $wheelTo = null;

    public function __construct(public float $height = 0)
    {
        $this->grow = $height <= 0; // no height given — fills the free space in the VBox
    }

    public function maxOffset(): float
    {
        return max(0.0, $this->contentH - $this->h);
    }

    /** Smooth scrolling (animated) */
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
        }, 'out', function () {
            $this->wheelTo = null;
        });
    }

    /** forget a drag that a parent took over (e.g. a sheet being dragged down) */
    public function cancelDrag(): void
    {
        $this->dragY = null;
        $this->dragging = false;
    }

    /** event passed on to children */
    abstract protected function childEvent(array $e, App $app): bool;

    public function event(array $e, App $app): bool
    {
        $type = $e['type'];
        $inside = isset($e['x']) && $this->contains($e['x'], $e['y']);
        if ($type === 'scroll') {
            $dy = (float)($e['dy'] ?? 0) * 56; // 56 px per wheel notch
            if (!$inside || $dy == 0) {
                return $this->childEvent($e, $app);
            }
            if (!empty($e['smooth'])) {
                // trackpad (precise deltas): follow the fingers, no animation
                $app->stop($this->fling);
                $this->fling = 0;
                $this->wheelTo = null;
                $this->offset = max(0.0, min($this->maxOffset(), $this->offset + $dy));
                return true;
            }
            // wheel notches in quick succession add up (the animation runs to the sum)
            $this->wheelTo = max(0.0, min($this->maxOffset(), ($this->wheelTo ?? $this->offset) + $dy));
            $this->scrollTo($this->wheelTo, $app);
            return true;
        }
        if ($type === 'down' && $inside) {
            $app->stop($this->fling);
            $this->wheelTo = null;
            $this->dragY = $e['y'];
            $this->dragStart = $this->offset;
            $this->dragging = false;
            $this->velocity = 0;
            $this->lastT = __ui_now();
        } elseif ($type === 'move' && $this->dragY !== null && Gesture::$owner !== null) {
            $this->dragY = null; // a child took over the horizontal swipe
        } elseif ($type === 'move' && $this->dragY !== null) {
            $dy = $this->dragY - $e['y'];
            if (!$this->dragging && abs($dy) > 6) {
                $this->dragging = true; // this is now a drag, not a click
                Gesture::$scrolls++;
            }
            if ($this->dragging) {
                $prev = $this->offset;
                $raw = $this->dragStart + $dy;
                if ($this->onRefresh !== null && !$this->refreshing) {
                    $this->pull = $raw < 0 ? min(110.0, -$raw * 0.55) : 0.0;
                }
                $this->offset = max(0.0, min($this->maxOffset(), $raw));
                $now = __ui_now();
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
                if (abs($v) > 200 && __ui_now() - $this->lastT < 0.1) { // inertia
                    $from = $this->offset;
                    $dist = max(-3000.0, min(3000.0, $v * 0.35));
                    $this->fling = $app->animate(650, function (float $t) use ($from, $dist) {
                        $this->offset = max(0.0, min($this->maxOffset(), $from + $dist * $t));
                    });
                }
                return true; // after a drag the "click" is not passed to children
            }
        }
        // clicks in the clipped (invisible) area are not passed to children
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
        // refresh: the indicator stays at 56px while the work runs, then collapses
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

/** Scrolls a single child widget (usually a VBox) */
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
 * Virtual list: only visible rows are created and drawn — fast even with 100 000 rows.
 * $builder(int $i): Widget — the widget for row i. When data changes: $list->refresh($newCount).
 */
class ListView extends Scrollable
{
    /** @var array<int, Widget> */
    private array $rows = [];
    /** number of row widgets created (statistics) */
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

    /** @return array{0: int, 1: int} visible rows [first, last] */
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
        $this->rows = $keep; // rows no longer visible are dropped (collected by GC)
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

/** Image: from a PNG/JPEG/BMP/GIF file (or from bytes: Image::fromBytes). fit: 'cover' | 'contain' | 'fill' */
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
        if (!$this->id) { // not loaded: empty space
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

/** On/off switch (animated). Named Toggle because `switch` is a keyword in PHP. */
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

/** Progress bar: value 0..1 (null — indeterminate animation) */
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
