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
    /** laid out right to left (Dir::$rtl when it was laid out): mirrored rows, right-aligned text */
    public bool $rtl = false;
    // ---- styles (Phpn\View\Style): set for widgets built from templates
    /** template tag (the type selector), '' — not styled */
    public string $tag = '';
    /** the attributes the template gave (before styles) */
    public ?array $inl = null;
    /** frame number of the last style pass that styled it */
    public int $sframe = 0;
    /** running color transitions: property => [target, from, start, seconds] */
    public ?array $sanim = null;
    /** margins and size limits: [top, right, bottom, left, min w, max w, min h, max h], null — none */
    public ?array $sbox = null;
    /** opacity (style "opacity") */
    public float $sopacity = 1.0;
    /** hidden by a style: left out of its parent's children */
    public bool $gone = false;
    /** some :hover / :pressed ... rule applies to it (widgets then leave their own hover tint out) */
    public bool $stateful = false;
    /** style context of the lazily built children (lists): [ancestor id, inherited properties] */
    public ?array $sctx = null;

    /** the current attributes (null — not a template widget) */
    public function currentProps(): ?array { return null; }

    /** the attributes after styles were applied */
    public function restyle(array $p): void {}

    /** Desired size: [width, height] */
    abstract public function measure(float $maxW): array;

    abstract public function draw(): void;

    public function layout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x;
        $this->y = $y;
        $this->w = $w;
        $this->h = $h;
        $this->rtl = Dir::$rtl;
    }

    /**
     * Accessibility: ['role' => ..., 'label' => ..., 'value' => ..., 'states' => [...], 'actions' => [...]] of this
     * widget (label null: named by the text inside it; 'leaf' => true: its children are not separate nodes),
     * null — a plain container (only its children are in the tree)
     */
    public function a11y(): ?array { return null; }

    /** children in the accessibility tree */
    public function a11yChildren(): array { return $this->children(); }

    /** has the keyboard focus (Tab) — the "focused" state */
    public function a11yFocused(): bool { return false; }

    /** an action from assistive technology: 'tap' (default: a click in the middle), 'focus', 'set' ... */
    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        return $action === 'tap' ? A11y::click($this, $app) : false;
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
        $t = Bidi::visual($this->text, $this->rtl);
        $x = $this->rtl ? $this->x + $this->w - __ui_text_width($t, $this->size, $this->bold) : $this->x;
        __ui_text($x, $this->y + ($this->h - $this->size * 1.25) / 2, $t, $this->size, $this->color, $this->bold);
    }

    public function a11y(): ?array { return ['role' => 'text', 'label' => $this->text]; }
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

    public function a11y(): ?array { return ['role' => 'button', 'label' => $this->text, 'actions' => ['tap']]; }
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
        if ($e['type'] === 'compose') {
            return $this->focused && $this->edit->compose($this->value, (string)($e['text'] ?? ''), (int)($e['caret'] ?? -1)) !== TextEdit::NONE;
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

    public function a11y(): ?array
    {
        return ['role' => 'textbox', 'label' => $this->placeholder, 'value' => $this->value,
            'states' => $this->focused ? ['focused'] : [], 'actions' => ['focus', 'set']];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action === 'set') {
            $this->value = (string)$value;
            $this->edit->reset();
            return true;
        }
        if ($action === 'focus') {
            $this->focused = true;
            return true;
        }
        return parent::a11yAction($action, $value, $app);
    }
}

/**
 * Multi-line text field: wraps, grows from $rows to $maxRows lines (then scrolls), Enter inserts a line break,
 * Ctrl/Cmd+Enter submits ($onSubmit). Editing: Phpn\Ui\TextEdit in multi-line mode.
 */
class TextArea extends Widget
{
    public string $value = '';
    public bool $focused = false;
    public TextEdit $edit;

    public function __construct(public string $placeholder = '', public ?\Closure $onSubmit = null, public int $rows = 3, public int $maxRows = 0)
    {
        $this->edit = new TextEdit();
        $this->edit->multiline = true;
    }

    public function measure(float $maxW): array
    {
        $lines = count($this->edit->wrap($this->value, max(10.0, min($maxW, 320.0) - 24), Theme::FONT));
        $n = max($this->rows, $this->maxRows > 0 ? min($lines, $this->maxRows) : $this->rows);
        return [320, $n * $this->edit->lineH + 20];
    }

    public function cursor(): string { return 'text'; }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::SURFACE, 9, $this->focused ? Theme::PRIMARY : Theme::BORDER, $this->focused ? 2 : 1);
        if ($this->value === '' && !$this->focused) {
            __ui_text($this->x + 12, $this->y + 10 + ($this->edit->lineH - Theme::FONT * 1.25) / 2, $this->placeholder, Theme::FONT, Theme::PLACEHOLDER);
            return;
        }
        $this->edit->rtl = $this->rtl;
        $this->edit->paintArea($this->value, $this->x + 12, $this->y + 10, $this->w - 24, $this->h - 20, Theme::FONT, $this->focused);
    }

    public function event(array $e, App $app): bool
    {
        $this->edit->wrap($this->value, $this->w - 24, Theme::FONT);
        $t = $e['type'];
        if ($t === 'down') {
            $was = $this->focused;
            $this->focused = $this->contains($e['x'], $e['y']);
            if ($was !== $this->focused || $this->focused) {
                __ui_keyboard($this->focused);
            }
            return $this->focused ? $this->edit->pointer($e, $this->value, $this->x + 12, Theme::FONT) || !$was : $was;
        }
        if ($t === 'move' || $t === 'up') {
            return $this->focused && $this->edit->pointer($e, $this->value, $this->x + 12, Theme::FONT);
        }
        if ($t === 'scroll' && $this->contains($e['x'], $e['y'])) {
            return $this->edit->scrollBy((float)($e['dy'] ?? 0) * (!empty($e['smooth']) ? 56 : $this->edit->lineH * 3));
        }
        if ($t === 'compose') {
            return $this->focused && $this->edit->compose($this->value, (string)($e['text'] ?? ''), (int)($e['caret'] ?? -1)) !== TextEdit::NONE;
        }
        if ($t !== 'key' || !$this->focused) {
            return false;
        }
        if ($this->edit->key($e, $this->value) !== TextEdit::NONE) {
            return true;
        }
        if (($e['key'] ?? null) === 'Enter') {
            if (!empty($e['ctrl'])) {
                if ($this->onSubmit !== null) {
                    ($this->onSubmit)($this->value);
                }
            } else {
                $this->edit->insert($this->value, "\n");
            }
        } elseif (($e['key'] ?? null) === 'Escape') {
            $this->focused = false;
            __ui_keyboard(false);
        }
        return true;
    }

    public function a11y(): ?array
    {
        return ['role' => 'textbox', 'label' => $this->placeholder, 'value' => $this->value,
            'states' => $this->focused ? ['focused', 'multiline'] : ['multiline'], 'actions' => ['focus', 'set']];
    }
}

/**
 * Text editing for text fields and text areas: caret, selection (Shift+arrows, mouse drag, double click: a word),
 * clipboard (Ctrl/Cmd+C, X, V), select all (Ctrl/Cmd+A), word jumps (Ctrl/Alt+arrows), a length limit, IME
 * composition (the preedit text is shown underlined at the caret until the input method commits it).
 * Multi-line ($multiline, text areas): the text is wrapped at word boundaries (wrap()), Up/Down move by line and keep
 * the column, Home/End go to the line start/end (with Ctrl/Cmd: the whole text), PageUp/PageDown move by a screen,
 * the area scrolls vertically to keep the caret visible. Right-to-left text (Hebrew, Arabic) is drawn in visual order
 * (Bidi) and the caret follows it. Positions are in characters.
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
    /** text area: several lines, Enter is left to the widget (it inserts "\n") */
    public bool $multiline = false;
    /** at most this many characters (0: no limit) — typing and paste stop there */
    public int $maxLength = 0;
    /** IME composition in progress (preedit): drawn at the caret, underlined; '' — none */
    public string $preedit = '';
    /** caret inside the preedit (-1: at its end) */
    public int $preeditCaret = -1;
    /** right-to-left field (dir=rtl): the text is aligned right and its base direction is RTL */
    public bool $rtl = false;
    /** the caret rectangle [x, y, w, h] of the last paint (logical pixels) */
    public array $caretRect = [0, 0, 0, 0];
    /** the caret rectangle last reported to the platform's input method (candidate window placement) */
    public static array $ime = [0, 0, 0, 0];
    private float $scroll = 0;
    private float $scrollY = 0;
    private bool $dragging = false;
    private float $lastDown = -1;
    private int $lastAt = -1;
    /** Up/Down: the x the caret keeps while it moves through shorter lines (-1: none) */
    private float $goalX = -1;
    /** multi-line: visual lines [start, end) of the last wrap() (end: the next line's start, or the "\n") */
    public array $lines = [[0, 0]];
    private string $wrapKey = '';
    private float $wrapW = 0;
    public float $lineH = 20;
    /** multi-line: how many lines fit in the visible area (PageUp / PageDown) */
    public int $pageLines = 5;
    /** multi-line: where the text area starts on screen (pointer -> character) */
    private float $ox = 0;
    private float $oy = 0;
    private float $size = 14;
    /** the caret/text the last paint kept visible: the area scrolls to the caret only when it moved */
    private string $seen = '';

    /** caret to the end, no selection (value set from outside) */
    public function reset(): void
    {
        $this->caret = $this->anchor = -1;
        $this->dragging = false;
        $this->preedit = '';
        $this->goalX = -1;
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

    /** the word around character $i (double click, long press) */
    public function selectWord(string $v, int $i): void
    {
        $this->anchor = self::word($v, min(mb_strlen($v), $i + 1), -1);
        $this->caret = self::word($v, $this->anchor, 1);
    }

    /** caret at $i, no selection */
    public function moveTo(string $v, int $i): void
    {
        $this->caret = $this->anchor = max(0, min(mb_strlen($v), $i));
    }

    /** replace the selection with $s (typing, paste, delete); the length limit cuts what does not fit */
    public function insert(string &$v, string $s): void
    {
        [$a, $b] = $this->range($v);
        if ($this->maxLength > 0 && $s !== '') {
            $room = max(0, $this->maxLength - (mb_strlen($v) - ($b - $a)));
            if (mb_strlen($s) > $room) {
                $s = mb_substr($s, 0, $room);
            }
        }
        $v = mb_substr($v, 0, $a) . $s . mb_substr($v, $b);
        $this->caret = $this->anchor = $a + mb_strlen($s);
        $this->goalX = -1;
    }

    /** Ctrl/Cmd+C (and the context menu): true if something was copied */
    public function copy(string $v): bool
    {
        [$a, $b] = $this->range($v);
        if ($a === $b || $this->secret) {
            return false;
        }
        __ui_clipboard_set($this->selected($v));
        return true;
    }

    /** Ctrl/Cmd+X: true if the text changed */
    public function cut(string &$v): bool
    {
        if (!$this->copy($v)) {
            return false;
        }
        $this->insert($v, '');
        return true;
    }

    /** Ctrl/Cmd+V: true if the text changed (single-line fields get the line breaks as spaces) */
    public function paste(string &$v): bool
    {
        $t = (string)__ui_clipboard_get();
        $t = $this->multiline
            ? str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $t)
            : str_replace(["\r\n", "\n", "\r", "\t"], [' ', ' ', ' ', ' '], $t);
        if ($t === '') {
            return false;
        }
        $this->insert($v, $t);
        return true;
    }

    /** IME composition: $text is the preedit (shown at the caret, underlined), '' ends or cancels it */
    public function compose(string &$v, string $text, int $caret = -1): int
    {
        if ($this->secret) {
            return self::NONE;
        }
        $r = self::MOVED;
        [$a, $b] = $this->range($v);
        if ($text !== '' && $this->preedit === '' && $a < $b) {
            $this->insert($v, ''); // the composition replaces the selection
            $r = self::CHANGED;
        }
        $this->preedit = $text;
        $this->preeditCaret = $caret;
        return $r;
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
            $this->preedit = ''; // committed by the input method
            $this->insert($v, (string)$e['text']);
            return self::CHANGED;
        }
        if ($mod && is_string($key) && strlen($key) === 1) {
            switch (strtolower($key)) {
                case 'a':
                    $this->selectAll($v);
                    return self::MOVED;
                case 'c':
                    $this->copy($v);
                    return self::MOVED;
                case 'x':
                    return $this->cut($v) ? self::CHANGED : self::MOVED;
                case 'v':
                    return $this->paste($v) ? self::CHANGED : self::MOVED;
            }
            return self::NONE;
        }
        $word = $mod || !empty($e['alt']);
        $c = $this->pos($v);
        if ($this->multiline && in_array($key, ['Up', 'Down', 'PageUp', 'PageDown', 'Home', 'End'], true)) {
            return $this->lineKey($key, $v, $c, $n, $mod, $shift);
        }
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
        $this->goalX = -1;
        $this->moveCaret($to, $c, $n, $shift);
        return self::MOVED;
    }

    private function moveCaret(int $to, int $c, int $n, bool $shift): void
    {
        $this->caret = $to;
        if (!$shift) {
            $this->anchor = $to;
        } elseif ($this->anchor < 0 || $this->anchor > $n) {
            $this->anchor = $c;
        }
    }

    /** multi-line: Up/Down (keeping the column), PageUp/PageDown, Home/End of the line (Ctrl: of the text) */
    private function lineKey(string $key, string $v, int $c, int $n, bool $mod, bool $shift): int
    {
        $nl = count($this->lines);
        $li = $this->lineOf($c);
        if ($key === 'Home' || $key === 'End') {
            $this->goalX = -1;
            if ($mod) {
                $to = $key === 'Home' ? 0 : $n;
            } else {
                [$s, $e] = $this->lines[$li];
                $to = $key === 'Home' ? $s : ($this->soft($li) ? $e - 1 : $e);
            }
            $this->moveCaret(max(0, min($n, $to)), $c, $n, $shift);
            return self::MOVED;
        }
        $gx = $this->goalX >= 0 ? $this->goalX : $this->lineX($v, $li, $c);
        $step = match ($key) { 'Up' => -1, 'Down' => 1, 'PageUp' => -$this->pageLines, default => $this->pageLines };
        $t = $li + $step;
        $to = $t < 0 ? 0 : ($t >= $nl ? $n : $this->lineIndex($v, $t, $gx));
        $this->moveCaret($to, $c, $n, $shift);
        $this->goalX = $gx;
        return self::MOVED;
    }

    // ---------------------------------------------------------------- multi-line layout

    /** wrap $v into lines at most $w wide (word boundaries; a longer word is broken); cached */
    public function wrap(string $v, float $w, float $size): array
    {
        $key = $w . '|' . $size . '|' . $v;
        if ($key === $this->wrapKey) {
            return $this->lines;
        }
        $this->wrapKey = $key;
        $this->wrapW = $w;
        $this->size = $size;
        $this->lineH = $size * 1.45;
        $lines = [];
        $off = 0;
        foreach (explode("\n", $v) as $para) {
            $chars = $para === '' ? [] : mb_str_split($para);
            $n = count($chars);
            if ($n === 0) {
                $lines[] = [$off, $off];
                $off++;
                continue;
            }
            $s = 0;
            while ($s < $n) {
                $e = self::fitEnd($chars, $s, $n, $w, $size);
                if ($e < $n) {
                    // break after the last space of the line (the space stays at its end)
                    $k = $e;
                    while ($k > $s && $chars[$k - 1] !== ' ') {
                        $k--;
                    }
                    if ($k > $s) {
                        $e = $k;
                    }
                }
                $lines[] = [$off + $s, $off + $e];
                $s = $e;
            }
            $off += $n + 1;
        }
        return $this->lines = $lines;
    }

    /** the largest $e (> $s) such that characters $s..$e fit in $w (at least one character) */
    private static function fitEnd(array $chars, int $s, int $n, float $w, float $size): int
    {
        if (__ui_text_width(implode('', array_slice($chars, $s)), $size) <= $w) {
            return $n;
        }
        $lo = $s + 1;
        $hi = $n;
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            if (__ui_text_width(implode('', array_slice($chars, $s, $mid - $s)), $size) <= $w) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        return $lo;
    }

    /** the line wraps into the next one (its end is the next line's start, not a "\n") */
    private function soft(int $li): bool
    {
        return $li + 1 < count($this->lines) && $this->lines[$li + 1][0] === $this->lines[$li][1];
    }

    /** the line that holds character position $i */
    public function lineOf(int $i): int
    {
        $lo = 0;
        $hi = count($this->lines) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->lines[$mid][0] <= $i) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo;
    }

    /** text of line $li */
    private function lineText(string $v, int $li): string
    {
        [$s, $e] = $this->lines[$li];
        return mb_substr($v, $s, $e - $s);
    }

    /** where line $li starts relative to the area (right-aligned in an RTL area) */
    private function lineStart(string $text): float
    {
        if (!$this->rtl) {
            return 0.0;
        }
        $tw = Bidi::has($text) ? Bidi::carets($text, true, $this->size)['width'] : __ui_text_width(rtrim($text, ' '), $this->size);
        return max(0.0, $this->wrapW - $tw);
    }

    /** x of caret position $i (on line $li) relative to the area */
    private function lineX(string $v, int $li, int $i): float
    {
        $text = $this->lineText($v, $li);
        $k = max(0, min(mb_strlen($text), $i - $this->lines[$li][0]));
        $x0 = $this->lineStart($text);
        if (Bidi::has($text)) {
            return $x0 + Bidi::carets($text, $this->rtl, $this->size)['x'][$k];
        }
        return $x0 + ($k === 0 ? 0.0 : __ui_text_width(mb_substr($text, 0, $k), $this->size));
    }

    /** the caret position on line $li nearest to x $dx (relative to the area) */
    private function lineIndex(string $v, int $li, float $dx): int
    {
        [$s, $e] = $this->lines[$li];
        $text = $this->lineText($v, $li);
        $last = $this->soft($li) ? max(0, $e - $s - 1) : $e - $s; // the end of a wrapped line is the next line's start
        $dx -= $this->lineStart($text);
        return $s + min($last, self::nearest($text, $dx, $this->size, $this->rtl));
    }

    /** caret position (0..length) of $text nearest to x $dx (from where the text starts) */
    private static function nearest(string $text, float $dx, float $size, bool $rtl): int
    {
        $n = mb_strlen($text);
        if (Bidi::has($text)) {
            $xs = Bidi::carets($text, $rtl, $size)['x'];
            $best = 0;
            foreach ($xs as $i => $x) {
                if (abs($x - $dx) < abs($xs[$best] - $dx)) {
                    $best = $i;
                }
            }
            return $best;
        }
        $prev = 0.0;
        for ($i = 1; $i <= $n; $i++) {
            $w = __ui_text_width(mb_substr($text, 0, $i), $size);
            if ($dx < ($prev + $w) / 2) {
                return $i - 1;
            }
            $prev = $w;
        }
        return $n;
    }

    /** multi-line: scroll by $dy pixels (mouse wheel); false if already at the end */
    public function scrollBy(float $dy): bool
    {
        $max = max(0.0, count($this->lines) * $this->lineH - $this->pageLines * $this->lineH);
        $old = $this->scrollY;
        $this->scrollY = max(0.0, min($max, $this->scrollY + $dy));
        return $old !== $this->scrollY;
    }

    /** multi-line: how far the area is scrolled (px) */
    public function scrollTop(): float
    {
        return $this->scrollY;
    }

    /** multi-line: the content is taller than the visible area */
    public function scrolls(float $h): bool
    {
        return count($this->lines) * $this->lineH > $h + 0.5;
    }

    // ---------------------------------------------------------------- pointer

    /** character index at x ($x0: where the text starts on screen) */
    public function indexAt(string $v, float $x, float $x0, float $size): int
    {
        return self::nearest($v, $x - ($x0 - $this->scroll), $size, $this->rtl);
    }

    /** multi-line: character index at the point (x, y) */
    public function indexAtXY(string $v, float $x, float $y): int
    {
        $li = max(0, min(count($this->lines) - 1, (int)floor(($y - $this->oy + $this->scrollY) / $this->lineH)));
        return $this->lineIndex($v, $li, $x - $this->ox);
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
        $i = $this->multiline ? $this->indexAtXY($v, (float)$e['x'], (float)$e['y'])
            : $this->indexAt($shown !== '' ? $shown : $v, (float)$e['x'], $x0, $size);
        if ($t === 'move') {
            $old = $this->caret;
            $this->caret = $i;
            return $old !== $i;
        }
        $this->goalX = -1;
        $now = __ui_now();
        if ($now - $this->lastDown < 0.4 && $i === $this->lastAt) {
            // double click: the word under the pointer
            $this->selectWord($v, $i);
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

    /** character index under a point (context menu: a right click outside the selection moves the caret there) */
    public function hit(string $v, float $x, float $y, float $x0, float $size): int
    {
        return $this->multiline ? $this->indexAtXY($v, $x, $y) : $this->indexAt($v, $x, $x0, $size);
    }

    // ---------------------------------------------------------------- drawing

    /** the text with the preedit inserted at the caret: [shown, caret, preedit start, preedit end] */
    private function withPreedit(string $shown, bool $focused): array
    {
        $c = $this->pos($shown);
        if (!$focused || $this->preedit === '' || $this->secret) {
            return [$shown, $c, -1, -1];
        }
        $pn = mb_strlen($this->preedit);
        $s = mb_substr($shown, 0, $c) . $this->preedit . mb_substr($shown, $c);
        return [$s, $c + ($this->preeditCaret < 0 ? $pn : min($pn, $this->preeditCaret)), $c, $c + $pn];
    }

    /** tell the platform's input method where the caret is (its candidate window opens there) */
    private function reportCaret(float $x, float $y, float $w, float $h): void
    {
        $this->caretRect = [$x, $y, $w, $h];
        $r = [round($x), round($y), round($w), round($h)];
        if ($r !== self::$ime) {
            self::$ime = $r;
            __ui_ime($r[0], $r[1], $r[2], $r[3]);
        }
    }

    /**
     * Draws the text at ($x, $ty) inside a $w wide area (the caller clips), with the selection and the caret
     * ($cy, $ch: the caret's top and height). Long text scrolls so the caret stays visible.
     */
    public function paint(string $shown, float $x, float $ty, float $w, float $cy, float $ch, float $size, bool $focused, int $color = Theme::TEXT): void
    {
        [$a, $b] = $this->range($shown);
        [$shown, $c, $pa, $pb] = $this->withPreedit($shown, $focused);
        if ($pa >= 0) {
            $a = $b = $c;
        }
        $n = mb_strlen($shown);
        $bidi = Bidi::has($shown) ? Bidi::carets($shown, $this->rtl, $size) : null;
        $tw = $bidi !== null ? $bidi['width'] : __ui_text_width($shown, $size);
        $cx = $bidi !== null ? $bidi['x'][$c] : ($c >= $n ? $tw : __ui_text_width(mb_substr($shown, 0, $c), $size));
        if ($cx - $this->scroll > $w) {
            $this->scroll = $cx - $w;
        } elseif ($cx < $this->scroll) {
            $this->scroll = $cx;
        }
        $this->scroll = max(0.0, min($this->scroll, $tw - $w));
        $ox = $x - $this->scroll;
        if ($this->rtl && $tw < $w) {
            $ox = $x + $w - $tw; // right-aligned
        }
        if ($focused && $a < $b) {
            if ($bidi === null) {
                $sa = __ui_text_width(mb_substr($shown, 0, $a), $size);
                $sb = __ui_text_width(mb_substr($shown, 0, $b), $size);
                __ui_rect($ox + $sa, $cy, $sb - $sa, $ch, (0x48 << 24) | Theme::rgb(Theme::PRIMARY), 2); // translucent accent
            } else {
                self::boxes($bidi['box'], $a, $b, $ox, $cy, $ch, (0x48 << 24) | Theme::rgb(Theme::PRIMARY));
            }
        }
        __ui_text($ox, $ty, $bidi !== null ? $bidi['visual'] : $shown, $size, $color);
        if ($pa >= 0) {
            $this->underline($shown, $bidi, $pa, $pb, $ox, $ty + $size * 1.2, $size, $color);
        }
        if ($focused && $a === $b) {
            __ui_line($ox + $cx + 1, $cy, $ox + $cx + 1, $cy + $ch, Theme::PRIMARY, 1.6);
        }
        if ($focused) {
            $this->reportCaret($ox + $cx, $cy, 2, $ch);
        }
    }

    /** selection rectangles over characters [$a, $b) of a bidi text (visual boxes, merged when adjacent) */
    private static function boxes(array $box, int $a, int $b, float $ox, float $y, float $h, int $color): void
    {
        $spans = [];
        for ($i = $a; $i < $b && isset($box[$i]); $i++) {
            $spans[] = $box[$i];
        }
        usort($spans, fn ($p, $q) => $p[0] <=> $q[0]);
        $cur = null;
        foreach ($spans as $sp) {
            if ($cur !== null && $sp[0] <= $cur[1] + 0.5) {
                $cur[1] = max($cur[1], $sp[1]);
                continue;
            }
            if ($cur !== null) {
                __ui_rect($ox + $cur[0], $y, $cur[1] - $cur[0], $h, $color, 2);
            }
            $cur = $sp;
        }
        if ($cur !== null) {
            __ui_rect($ox + $cur[0], $y, $cur[1] - $cur[0], $h, $color, 2);
        }
    }

    /** the composition underline under characters [$pa, $pb) */
    private function underline(string $shown, ?array $bidi, int $pa, int $pb, float $ox, float $uy, float $size, int $color): void
    {
        if ($bidi !== null) {
            for ($i = $pa; $i < $pb && isset($bidi['box'][$i]); $i++) {
                [$x0, $x1] = $bidi['box'][$i];
                __ui_line($ox + $x0, $uy, $ox + $x1, $uy, $color, 1.2);
            }
            return;
        }
        $ua = __ui_text_width(mb_substr($shown, 0, $pa), $size);
        $ub = __ui_text_width(mb_substr($shown, 0, $pb), $size);
        __ui_line($ox + $ua, $uy, $ox + $ub, $uy, $color, 1.2);
    }

    /**
     * Multi-line: draws the wrapped text inside the area ($x, $y, $w, $h) — clipped, scrolled so the caret stays
     * visible — with the selection (across lines), the composition and the caret.
     */
    public function paintArea(string $v, float $x, float $y, float $w, float $h, float $size, bool $focused, int $color = Theme::TEXT): void
    {
        [$a, $b] = $this->range($v);
        [$shown, $c, $pa, $pb] = $this->withPreedit($v, $focused);
        if ($pa >= 0) {
            $a = $b = $c;
        }
        $lines = $this->wrap($shown, $w, $size);
        $lh = $this->lineH;
        $this->ox = $x;
        $this->oy = $y;
        $this->pageLines = max(1, (int)floor($h / $lh));
        $cl = $this->lineOf($c);
        $seen = $c . '|' . $shown . '|' . $w . '|' . $h;
        if ($seen !== $this->seen) { // the caret moved or the text changed: keep the caret line visible
            $this->seen = $seen;
            $top = $cl * $lh;
            if ($top < $this->scrollY) {
                $this->scrollY = $top;
            } elseif ($top + $lh > $this->scrollY + $h) {
                $this->scrollY = $top + $lh - $h;
            }
        }
        $this->scrollY = max(0.0, min($this->scrollY, count($lines) * $lh - $h));
        $first = max(0, (int)floor($this->scrollY / $lh));
        $last = min(count($lines) - 1, (int)floor(($this->scrollY + $h) / $lh));
        $sel = (0x48 << 24) | Theme::rgb(Theme::PRIMARY);
        $ty = ($lh - $size * 1.25) / 2;
        __ui_clip($x - 2, $y, $w + 4, $h);
        for ($li = $first; $li <= $last; $li++) {
            [$s, $e] = $lines[$li];
            $ly = $y + $li * $lh - $this->scrollY;
            $text = mb_substr($shown, $s, $e - $s);
            $bidi = Bidi::has($text) ? Bidi::carets($text, $this->rtl, $size) : null;
            $lx = $x + $this->lineStart($text);
            $xAt = function (int $i) use ($text, $bidi, $s, $size): float {
                $k = $i - $s;
                return $bidi !== null ? $bidi['x'][$k] : ($k <= 0 ? 0.0 : __ui_text_width(mb_substr($text, 0, $k), $size));
            };
            if ($focused && $a < $b && $a <= $e && $b > $s) {
                $sa = max($a, $s);
                $sb = min($b, $e);
                if ($bidi !== null) {
                    self::boxes($bidi['box'], $sa - $s, $sb - $s, $lx, $ly + 1, $lh - 2, $sel);
                } else {
                    $x0 = $xAt($sa);
                    $x1 = $xAt($sb) + ($b > $e && !$this->soft($li) ? $size * 0.4 : 0); // the selected line break
                    if ($x1 > $x0) {
                        __ui_rect($lx + $x0, $ly + 1, $x1 - $x0, $lh - 2, $sel, 2);
                    }
                }
            }
            if ($text !== '') {
                __ui_text($lx, $ly + $ty, $bidi !== null ? $bidi['visual'] : $text, $size, $color);
            }
            if ($pa >= 0 && $pa < $e && $pb > $s) {
                $ua = max($pa, $s);
                $ub = min($pb, $e);
                $this->underline($text, $bidi, $ua - $s, $ub - $s, $lx, $ly + $ty + $size * 1.2, $size, $color);
            }
        }
        __ui_unclip();
        if ($focused) {
            $cly = $y + $cl * $lh - $this->scrollY;
            $ccx = $x + $this->lineX($shown, $cl, $c);
            if ($a === $b && $cly + $lh > $y && $cly < $y + $h) {
                __ui_line($ccx + 1, max($y, $cly + 3), $ccx + 1, min($y + $h, $cly + $lh - 3), Theme::PRIMARY, 1.6);
            }
            $this->reportCaret($ccx, $cly + 3, 2, $lh - 6);
        }
    }
}

/**
 * Right-to-left text: a small bidi algorithm (after Unicode UAX #9: strong types, European and Arabic numbers,
 * neutrals between runs, mirrored brackets; no explicit embeddings or isolates) and Arabic contextual shaping
 * through the presentation forms (U+FB50–U+FEFF: isolated, initial, medial and final forms, lam-alef ligatures).
 * The renderer has no shaping engine (stb_truetype / cairo's toy text API draw code points one by one), so this is
 * what makes Hebrew and Arabic readable; marks are drawn after their letter, without positioning.
 */
final class Bidi
{
    private static array $cache = [];
    /** Arabic letters: code point => [isolated, final, initial, medial] (0: no such form) */
    private static array $forms = [];

    /** the text has right-to-left letters (Hebrew, Arabic, ...) */
    public static function has(string $s): bool
    {
        if ($s === '' || strpbrk($s, "\xD6\xD7\xD8\xD9\xDA\xDB\xDC\xDD\xDE\xDF\xE0\xEF") === false) {
            return false;
        }
        foreach (mb_str_split($s) as $ch) {
            $t = self::type(mb_ord($ch));
            if ($t === 'R' || $t === 'AL') {
                return true;
            }
        }
        return false;
    }

    /** __ui_text with right-to-left text in visual order (other text is passed on unchanged) */
    public static function text(float $x, float $y, string $s, float $size, int $color, bool $bold = false, bool $rtl = false): void
    {
        __ui_text($x, $y, self::has($s) ? self::layout($s, $rtl)['visual'] : $s, $size, $color, $bold);
    }

    /** __ui_text_width of what Bidi::text draws (Arabic contextual forms have their own widths) */
    public static function width(string $s, float $size, bool $bold = false): float
    {
        return __ui_text_width(self::has($s) ? self::layout($s, false)['visual'] : $s, $size, $bold);
    }

    /** the text in visual (display) order, Arabic shaped; $rtl: the paragraph is right-to-left */
    public static function visual(string $s, bool $rtl = false): string
    {
        return self::has($s) ? self::layout($s, $rtl)['visual'] : $s;
    }

    /** the paragraph direction of $s by its first strong letter (true: right-to-left) */
    public static function rtlText(string $s): bool
    {
        foreach (mb_str_split($s) as $ch) {
            $t = self::type(mb_ord($ch));
            if ($t === 'L') {
                return false;
            }
            if ($t === 'R' || $t === 'AL') {
                return true;
            }
        }
        return false;
    }

    /**
     * Caret positions of a text with RTL letters: visual string, x of every caret position 0..n (logical), the
     * visual box [x0, x1] of every character and the total width, at font size $size
     */
    public static function carets(string $s, bool $rtl, float $size): array
    {
        $k = $size . '|' . ($rtl ? 'r' : 'l') . '|' . $s;
        if (isset(self::$cache['c' . $k])) {
            return self::$cache['c' . $k];
        }
        $L = self::layout($s, $rtl);
        $vx = [0.0];
        $acc = '';
        foreach ($L['vglyphs'] as $g) {
            $acc .= $g;
            $vx[] = $g === '' ? $vx[count($vx) - 1] : __ui_text_width($acc, $size);
        }
        $n = count($L['order']);
        $box = [];
        for ($i = 0; $i < $n; $i++) {
            $p = $L['pos'][$i];
            $box[$i] = [$vx[$p], $vx[$p + 1]];
        }
        $x = [];
        for ($i = 0; $i <= $n; $i++) {
            if ($n === 0) {
                $x[] = 0.0;
            } elseif ($i < $n) {
                $x[] = $L['levels'][$i] % 2 ? $box[$i][1] : $box[$i][0];
            } else {
                $x[] = $L['levels'][$n - 1] % 2 ? $box[$n - 1][0] : $box[$n - 1][1];
            }
        }
        return self::$cache['c' . $k] = ['visual' => $L['visual'], 'x' => $x, 'box' => $box, 'width' => $vx[count($vx) - 1]];
    }

    /** [visual, order (visual slot -> logical index), pos (logical -> visual slot), levels, vglyphs] */
    public static function layout(string $s, bool $rtl): array
    {
        $k = ($rtl ? 'r' : 'l') . $s;
        if (isset(self::$cache[$k])) {
            return self::$cache[$k];
        }
        if (count(self::$cache) > 512) {
            self::$cache = [];
        }
        $cps = [];
        foreach ($s === '' ? [] : mb_str_split($s) as $ch) {
            $cps[] = mb_ord($ch);
        }
        $n = count($cps);
        $glyph = self::shape($cps);
        $types = [];
        foreach ($cps as $c) {
            $types[] = self::type($c);
        }
        $base = $rtl ? 1 : 0;
        if (!$rtl) {
            foreach ($types as $t) {
                if ($t === 'L') {
                    break;
                }
                if ($t === 'R' || $t === 'AL') {
                    $base = 1;
                    break;
                }
            }
        }
        $levels = self::levels($types, $base);
        // L2: from the highest level to the lowest odd one, reverse every run at that level or higher
        $order = $n > 0 ? range(0, $n - 1) : [];
        $vl = $levels;
        $max = $n > 0 ? max($levels) : 0;
        $minOdd = 99;
        foreach ($levels as $l) {
            if ($l % 2 === 1 && $l < $minOdd) {
                $minOdd = $l;
            }
        }
        for ($lev = $max; $lev >= $minOdd && $lev > 0; $lev--) {
            for ($i = 0; $i < $n; $i++) {
                if ($vl[$i] < $lev) {
                    continue;
                }
                $j = $i;
                while ($j < $n && $vl[$j] >= $lev) {
                    $j++;
                }
                $order = array_merge(array_slice($order, 0, $i), array_reverse(array_slice($order, $i, $j - $i)), array_slice($order, $j));
                $vl = array_merge(array_slice($vl, 0, $i), array_reverse(array_slice($vl, $i, $j - $i)), array_slice($vl, $j));
                $i = $j;
            }
        }
        $pos = [];
        $vglyphs = [];
        foreach ($order as $p => $li) {
            $pos[$li] = $p;
            $g = $glyph[$li];
            if ($levels[$li] % 2 === 1) { // L4: mirrored brackets in right-to-left runs
                $g = match ($g) { '(' => ')', ')' => '(', '[' => ']', ']' => '[', '{' => '}', '}' => '{', '<' => '>', '>' => '<',
                    '«' => '»', '»' => '«', '‹' => '›', '›' => '‹', default => $g };
            }
            $vglyphs[] = $g;
        }
        return self::$cache[$k] = ['visual' => implode('', $vglyphs), 'order' => $order, 'pos' => $pos, 'levels' => $levels, 'vglyphs' => $vglyphs];
    }

    /** embedding levels (W1–W7, N1–N2, I1–I2, L1) for a paragraph of base level $base */
    private static function levels(array $types, int $base): array
    {
        $n = count($types);
        $orig = $types;
        $sos = $base ? 'R' : 'L';
        for ($i = 0; $i < $n; $i++) { // W1: a mark takes the type of the character before it
            if ($types[$i] === 'NSM') {
                $types[$i] = $i > 0 ? $types[$i - 1] : $sos;
            }
        }
        $last = $sos;
        for ($i = 0; $i < $n; $i++) { // W2: a European number after Arabic letters is an Arabic number; W3: AL -> R
            $t = $types[$i];
            if ($t === 'L' || $t === 'R' || $t === 'AL') {
                $last = $t;
            } elseif ($t === 'EN' && $last === 'AL') {
                $types[$i] = 'AN';
            }
        }
        for ($i = 0; $i < $n; $i++) {
            if ($types[$i] === 'AL') {
                $types[$i] = 'R';
            }
        }
        for ($i = 1; $i < $n - 1; $i++) { // W4: 1+2, 1,000
            if ($types[$i] === 'ES' && $types[$i - 1] === 'EN' && $types[$i + 1] === 'EN') {
                $types[$i] = 'EN';
            } elseif ($types[$i] === 'CS' && ($types[$i - 1] === 'EN' || $types[$i - 1] === 'AN') && $types[$i + 1] === $types[$i - 1]) {
                $types[$i] = $types[$i - 1];
            }
        }
        for ($i = 0; $i < $n; $i++) { // W5: currency and percent signs next to a number; W6: other separators are neutral
            if ($types[$i] !== 'ET') {
                continue;
            }
            $j = $i;
            while ($j < $n && $types[$j] === 'ET') {
                $j++;
            }
            $en = ($i > 0 && $types[$i - 1] === 'EN') || ($j < $n && $types[$j] === 'EN');
            for ($q = $i; $q < $j; $q++) {
                $types[$q] = $en ? 'EN' : 'ON';
            }
            $i = $j - 1;
        }
        for ($i = 0; $i < $n; $i++) {
            if ($types[$i] === 'ES' || $types[$i] === 'CS' || $types[$i] === 'ET') {
                $types[$i] = 'ON';
            }
        }
        $last = $sos;
        for ($i = 0; $i < $n; $i++) { // W7: a European number in left-to-right text is left-to-right
            $t = $types[$i];
            if ($t === 'L' || $t === 'R') {
                $last = $t;
            } elseif ($t === 'EN' && $last === 'L') {
                $types[$i] = 'L';
            }
        }
        for ($i = 0; $i < $n; $i++) { // N1/N2: neutrals between runs of one direction take it, else the paragraph's
            if ($types[$i] !== 'WS' && $types[$i] !== 'ON') {
                continue;
            }
            $j = $i;
            while ($j < $n && ($types[$j] === 'WS' || $types[$j] === 'ON')) {
                $j++;
            }
            $before = $i > 0 ? ($types[$i - 1] === 'L' ? 'L' : 'R') : $sos;
            $after = $j < $n ? ($types[$j] === 'L' ? 'L' : 'R') : $sos;
            $d = $before === $after ? $before : $sos;
            for ($q = $i; $q < $j; $q++) {
                $types[$q] = $d;
            }
            $i = $j - 1;
        }
        $lv = [];
        foreach ($types as $i => $t) { // I1/I2
            if ($base === 0) {
                $lv[$i] = $t === 'R' ? 1 : ($t === 'AN' || $t === 'EN' ? 2 : 0);
            } else {
                $lv[$i] = $t === 'L' || $t === 'EN' || $t === 'AN' ? 2 : 1;
            }
        }
        for ($i = $n - 1; $i >= 0 && $orig[$i] === 'WS'; $i--) { // L1: trailing spaces at the paragraph level
            $lv[$i] = $base;
        }
        return $lv;
    }

    /** bidi character type (a simplified Unicode table: the scripts phpn's fonts cover) */
    private static function type(int $c): string
    {
        if ($c < 0x80) {
            if ($c >= 0x30 && $c <= 0x39) {
                return 'EN';
            }
            if (($c >= 0x41 && $c <= 0x5A) || ($c >= 0x61 && $c <= 0x7A)) {
                return 'L';
            }
            return match ($c) {
                0x20, 0x09 => 'WS',
                0x2B, 0x2D => 'ES',
                0x23, 0x24, 0x25 => 'ET',
                0x2C, 0x2E, 0x2F, 0x3A => 'CS',
                default => 'ON',
            };
        }
        if ($c >= 0x0590 && $c <= 0x05FF) {
            return ($c >= 0x0591 && $c <= 0x05BD) || in_array($c, [0x05BF, 0x05C1, 0x05C2, 0x05C4, 0x05C5, 0x05C7], true) ? 'NSM' : 'R';
        }
        if ($c >= 0x0600 && $c <= 0x06FF) {
            if (($c >= 0x0660 && $c <= 0x0669) || $c === 0x066B || $c === 0x066C || ($c >= 0x0600 && $c <= 0x0605)) {
                return 'AN';
            }
            if ($c >= 0x06F0 && $c <= 0x06F9) {
                return 'EN';
            }
            if (($c >= 0x064B && $c <= 0x065F) || $c === 0x0670 || ($c >= 0x06D6 && $c <= 0x06DC) || ($c >= 0x06DF && $c <= 0x06E4)
                || $c === 0x06E7 || $c === 0x06E8 || ($c >= 0x06EA && $c <= 0x06ED)) {
                return 'NSM';
            }
            return $c === 0x060C ? 'CS' : 'AL';
        }
        if ($c >= 0x0700 && $c <= 0x08FF) {
            return 'AL';
        }
        if ($c >= 0xFB1D && $c <= 0xFB4F) {
            return 'R';
        }
        if ($c >= 0xFB50 && $c <= 0xFDFF) {
            return 'AL';
        }
        if ($c >= 0xFE70 && $c <= 0xFEFE) {
            return 'AL';
        }
        if ($c >= 0x0300 && $c <= 0x036F) {
            return 'NSM';
        }
        if ($c === 0x200E) {
            return 'L';
        }
        if ($c === 0x200F) {
            return 'R';
        }
        if ($c === 0xA0 || ($c >= 0x2000 && $c <= 0x200A) || $c === 0x3000) {
            return 'WS';
        }
        if ($c === 0xB0 || $c === 0xB1 || $c === 0x2030 || ($c >= 0x20A0 && $c <= 0x20CF) || ($c >= 0xA2 && $c <= 0xA5)) {
            return 'ET';
        }
        if (($c >= 0xA1 && $c <= 0xBF && $c !== 0xAA && $c !== 0xB5 && $c !== 0xBA) || ($c >= 0x2010 && $c <= 0x2027)
            || ($c >= 0x2030 && $c <= 0x205E) || ($c >= 0x2190 && $c <= 0x2BFF) || $c === 0xFEFF) {
            return 'ON';
        }
        return 'L';
    }

    private static function init(): void
    {
        if (self::$forms) {
            return;
        }
        // code point, first presentation form, D (joins on both sides: 4 forms) or R (joins to the previous only: 2)
        $t = [[0x0622, 0xFE81, 'R'], [0x0623, 0xFE83, 'R'], [0x0624, 0xFE85, 'R'], [0x0625, 0xFE87, 'R'], [0x0626, 0xFE89, 'D'],
            [0x0627, 0xFE8D, 'R'], [0x0628, 0xFE8F, 'D'], [0x0629, 0xFE93, 'R'], [0x062A, 0xFE95, 'D'], [0x062B, 0xFE99, 'D'],
            [0x062C, 0xFE9D, 'D'], [0x062D, 0xFEA1, 'D'], [0x062E, 0xFEA5, 'D'], [0x062F, 0xFEA9, 'R'], [0x0630, 0xFEAB, 'R'],
            [0x0631, 0xFEAD, 'R'], [0x0632, 0xFEAF, 'R'], [0x0633, 0xFEB1, 'D'], [0x0634, 0xFEB5, 'D'], [0x0635, 0xFEB9, 'D'],
            [0x0636, 0xFEBD, 'D'], [0x0637, 0xFEC1, 'D'], [0x0638, 0xFEC5, 'D'], [0x0639, 0xFEC9, 'D'], [0x063A, 0xFECD, 'D'],
            [0x0641, 0xFED1, 'D'], [0x0642, 0xFED5, 'D'], [0x0643, 0xFED9, 'D'], [0x0644, 0xFEDD, 'D'], [0x0645, 0xFEE1, 'D'],
            [0x0646, 0xFEE5, 'D'], [0x0647, 0xFEE9, 'D'], [0x0648, 0xFEED, 'R'], [0x0649, 0xFEEF, 'R'], [0x064A, 0xFEF1, 'D'],
            // Persian, Urdu, Uyghur letters (Arabic Presentation Forms-A)
            [0x0671, 0xFB50, 'R'], [0x0679, 0xFB66, 'D'], [0x067E, 0xFB56, 'D'], [0x0686, 0xFB7A, 'D'], [0x0688, 0xFB88, 'R'],
            [0x0691, 0xFB8C, 'R'], [0x0698, 0xFB8A, 'R'], [0x06A4, 0xFB6A, 'D'], [0x06A9, 0xFB8E, 'D'], [0x06AD, 0xFBD3, 'D'],
            [0x06AF, 0xFB92, 'D'], [0x06BE, 0xFBAA, 'D'], [0x06C1, 0xFBA6, 'D'], [0x06C7, 0xFBD7, 'R'], [0x06C8, 0xFBDB, 'R'],
            [0x06CB, 0xFBDE, 'R'], [0x06CC, 0xFBFC, 'D'], [0x06D0, 0xFBE4, 'D'], [0x06D2, 0xFBAE, 'R']];
        foreach ($t as [$c, $f, $j]) {
            self::$forms[$c] = $j === 'D' ? [$f, $f + 1, $f + 2, $f + 3] : [$f, $f + 1, 0, 0];
        }
        self::$forms[0x0621] = [0xFE80, 0, 0, 0];
    }

    /** joining type: D (dual), R (right), C (join causing: tatweel, ZWJ), T (transparent mark), U (none) */
    private static function joining(int $c): string
    {
        if (isset(self::$forms[$c])) {
            return $c === 0x0621 ? 'U' : (self::$forms[$c][2] ? 'D' : 'R');
        }
        if ($c === 0x0640 || $c === 0x200D) {
            return 'C';
        }
        return self::type($c) === 'NSM' ? 'T' : 'U';
    }

    /** Arabic contextual forms: the glyph (UTF-8) for every character ('' — merged into a lam-alef ligature) */
    private static function shape(array $cps): array
    {
        self::init();
        $n = count($cps);
        $out = [];
        $merged = [];
        for ($i = 0; $i < $n; $i++) {
            $c = $cps[$i];
            if (isset($merged[$i])) {
                $out[$i] = '';
                continue;
            }
            $f = self::$forms[$c] ?? null;
            if ($f === null) {
                $out[$i] = mb_chr($c);
                continue;
            }
            $p = $i - 1;
            while ($p >= 0 && self::joining($cps[$p]) === 'T') {
                $p--;
            }
            $q = $i + 1;
            while ($q < $n && self::joining($cps[$q]) === 'T') {
                $q++;
            }
            $jt = self::joining($c);
            $prev = $jt !== 'U' && $p >= 0 && in_array(self::joining($cps[$p]), ['D', 'C'], true);
            if ($c === 0x0644 && $q < $n && in_array($cps[$q], [0x0622, 0x0623, 0x0625, 0x0627], true)) {
                $lig = [0x0622 => 0xFEF5, 0x0623 => 0xFEF7, 0x0625 => 0xFEF9, 0x0627 => 0xFEFB][$cps[$q]];
                $out[$i] = mb_chr($lig + ($prev ? 1 : 0));
                $merged[$q] = true;
                continue;
            }
            $next = $jt === 'D' && $q < $n && in_array(self::joining($cps[$q]), ['D', 'R', 'C'], true);
            $form = $prev && $next ? 3 : ($prev ? 1 : ($next ? 2 : 0));
            if ($f[$form] === 0) {
                $form = $form === 3 ? 1 : 0;
            }
            $out[$i] = mb_chr($f[$form] ?: $c);
        }
        return $out;
    }
}

/** Layout direction: right-to-left apps (dir=rtl, or a locale such as ar, he, fa, ur) mirror their layout */
final class Dir
{
    /** direction of the subtree being laid out (Widget::layout copies it into the widget's $rtl) */
    public static bool $rtl = false;
    const RTL_LANGS = ['ar', 'he', 'iw', 'fa', 'ur', 'yi', 'ps', 'sd', 'ug', 'ckb', 'dv'];

    /** a locale written right to left ("ar", "he_IL", "fa-IR" ...) */
    public static function isRtlLocale(string $locale): bool
    {
        $l = strtolower(explode('_', str_replace('-', '_', $locale))[0]);
        return in_array($l, self::RTL_LANGS, true);
    }

    /** "rtl" / "ltr" / anything else: inherited ($inherit) */
    public static function resolve(mixed $dir, bool $inherit): bool
    {
        return $dir === 'rtl' ? true : ($dir === 'ltr' ? false : $inherit);
    }
}

/**
 * Accessibility: a semantic tree built from the widgets (role, label, value, states, bounds, actions). The web
 * backend mirrors it as hidden DOM elements with ARIA roles (screen readers read and activate them);
 * PHPN_UI_A11Y=1 prints it whenever it changes, the script command "dump a11y" once (tests).
 */
final class A11y
{
    /** @var array<int, Widget> widgets of the last tree by node id */
    public static array $map = [];
    /** @var array<string, Widget> the first widget with a label */
    private static array $byLabel = [];
    /** images without alt text already reported */
    private static array $warned = [];

    public static function tree(Widget $root, string $title, float $w, float $h): array
    {
        self::$map = [];
        self::$byLabel = [];
        return ['id' => 0, 'role' => 'window', 'label' => $title, 'value' => null, 'states' => [], 'actions' => [],
            'b' => [0, 0, (int)round($w), (int)round($h)], 'c' => self::kids($root)];
    }

    private static function kids(Widget $w): array
    {
        $out = [];
        foreach ($w->a11yChildren() as $k) {
            foreach (self::node($k) as $n) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** @return list<array> the node of $w, or its children's nodes when $w is a plain container */
    private static function node(Widget $w): array
    {
        $info = $w->a11y();
        $kids = self::kids($w);
        if ($info === null) {
            return $kids;
        }
        $label = $info['label'] ?? null;
        if ($label === null) { // a clickable container: named by the text inside it
            $label = trim(implode(' ', self::texts($kids)));
        }
        $label = (string)$label;
        $states = $info['states'] ?? [];
        if ($w->a11yFocused() && !in_array('focused', $states, true)) {
            $states[] = 'focused';
        }
        if (($info['role'] ?? '') === 'image' && $label === '') {
            $states[] = 'unlabeled';
            $src = (string)($info['src'] ?? '');
            if (!isset(self::$warned[$src])) {
                self::$warned[$src] = true;
                fwrite(STDERR, "[a11y] image without alt text: $src\n");
            }
        }
        $id = spl_object_id($w);
        self::$map[$id] = $w;
        if ($label !== '') {
            self::$byLabel[$label] ??= $w;
        }
        return [['id' => $id, 'role' => (string)$info['role'], 'label' => $label, 'value' => $info['value'] ?? null,
            'states' => $states, 'actions' => $info['actions'] ?? [],
            'b' => array_map(fn ($v) => (int)round((float)$v), $info['bounds'] ?? [$w->x, $w->y, $w->w, $w->h]),
            'c' => !empty($info['leaf']) ? [] : $kids]];
    }

    /** labels of a subtree (names a clickable container) */
    private static function texts(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if ($n['label'] !== '') {
                $out[] = $n['label'];
            } else {
                foreach (self::texts($n['c']) as $t) {
                    $out[] = $t;
                }
            }
        }
        return $out;
    }

    /** the tree as indented text: role "label" value="..." states @x,y wxh */
    public static function dump(array $n, int $depth = 0): string
    {
        $s = str_repeat('  ', $depth) . $n['role'];
        if ($n['label'] !== '') {
            $s .= ' "' . str_replace("\n", '\n', $n['label']) . '"';
        }
        if ($n['value'] !== null && $n['value'] !== '') {
            $s .= ' value="' . str_replace("\n", '\n', (string)$n['value']) . '"';
        }
        foreach ($n['states'] as $st) {
            $s .= ' ' . $st;
        }
        [$x, $y, $w, $h] = $n['b'];
        $s .= " @$x,$y {$w}x$h\n";
        foreach ($n['c'] as $k) {
            $s .= self::dump($k, $depth + 1);
        }
        return $s;
    }

    /** an action from a screen reader (web mirror) or a script ("a11y tap Save"): by node id or label */
    public static function act(App $app, array $e): bool
    {
        $app->a11yTree(); // the current widgets
        $w = isset($e['id']) ? (self::$map[(int)$e['id']] ?? null) : (self::$byLabel[(string)($e['label'] ?? '')] ?? null);
        if ($w === null) {
            fwrite(STDERR, '[a11y] no such node: ' . ($e['label'] ?? $e['id'] ?? '?') . "\n");
            return false;
        }
        return $w->a11yAction((string)($e['action'] ?? 'tap'), $e['value'] ?? null, $app);
    }

    /** a click in the middle of a widget (the default action) */
    public static function click(Widget $w, App $app): bool
    {
        $c = ['x' => $w->x + $w->w / 2, 'y' => $w->y + $w->h / 2, 'button' => 1];
        $app->dispatch(['type' => 'down'] + $c);
        $app->dispatch(['type' => 'up'] + $c);
        return true;
    }
}

/** a widget that owns a platform view: receives what its native view reports (load, message, ended ...) */
interface PlatformViewOwner
{
    /** an event from the native view ($data: a URL, a message, an error text); true — redraw */
    public function platformEvent(string $event, string $data): bool;
}

/**
 * Platform views: native child views (a web view, a video player) shown over the rendered surface where a backend
 * has them (runtime/ui_pview.c). A widget reports its box every frame it is drawn (place()); App::render ends the
 * frame (end()), and the views that were not drawn are destroyed. The visible part follows the clip in force
 * (scroll areas), views under an open overlay are hidden ($covered). Where the backend has no native view the
 * widget draws a fallback instead, and the view is still recorded: "dump pviews" prints the table (tests).
 */
final class PlatformViews
{
    private static int $next = 0;
    /** @var array<int, PlatformViewOwner> owners of the views drawn in the current / last frame, by view id */
    private static array $owners = [];
    /** @var array<int, PlatformViewOwner> */
    private static array $frame = [];
    /** @var array<string, bool> kind => the backend shows it natively */
    private static array $native = [];
    /** set while drawing below an open overlay: views placed now are hidden (a native view would cover it) */
    public static bool $covered = false;

    /** a new view id (ids grow in creation order) */
    public static function id(): int
    {
        return ++self::$next;
    }

    public static function native(string $kind): bool
    {
        return self::$native[$kind] ??= (bool)__ui_pview_native($kind);
    }

    /** reports a view drawn in this frame; true when the backend shows it natively */
    public static function place(int $id, PlatformViewOwner $owner, string $kind, float $x, float $y, float $w, float $h, array $props): bool
    {
        self::$frame[$id] = $owner;
        return __ui_pview($id, $kind, $x, $y, $w, $h, (string)json_encode($props, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), self::$covered);
    }

    /** the frame is drawn: views that were not placed in it go away */
    public static function end(): void
    {
        self::$covered = false;
        if (self::$frame === [] && self::$owners === []) {
            return;
        }
        __ui_pview_end();
        self::$owners = self::$frame;
        self::$frame = [];
    }

    /** a {type: "pview"} event: to the widget that owns the view */
    public static function event(array $e): bool
    {
        $o = self::$owners[(int)($e['id'] ?? 0)] ?? null;
        return $o !== null && $o->platformEvent((string)($e['event'] ?? ''), (string)($e['data'] ?? ''));
    }

    /** "dump pviews": the views the platform layer recorded, with their boxes and visible parts */
    public static function dump(): string
    {
        $s = '';
        foreach (__ui_pviews() as $v) {
            $r = fn (string $k) => (int)round((float)$v[$k]);
            $s .= "pview #{$v['id']} {$v['kind']} @{$r('x')},{$r('y')} {$r('w')}x{$r('h')}";
            $s .= $v['vw'] > 0 ? " visible @{$r('vx')},{$r('vy')} {$r('vw')}x{$r('vh')}" : ' clipped';
            $s .= ($v['hidden'] ? ' hidden' : '') . ($v['native'] ? ' native' : '') . " {$v['props']}\n";
        }
        return $s === '' ? "pviews: none\n" : $s;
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

    public function a11y(): ?array
    {
        return ['role' => 'checkbox', 'label' => $this->text, 'states' => $this->checked ? ['checked'] : [], 'actions' => ['tap']];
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
    /** more "dump WHAT" script commands: what => fn (Widget $root): string */
    public static array $dumpers = [];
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
        // accessibility: the platform takes the tree (web: a DOM mirror), or PHPN_UI_A11Y=1 prints it
        $this->a11yPlatform = (bool)__ui_a11y('');
        $this->a11yPrint = (string)getenv('PHPN_UI_A11Y') !== '' && (string)getenv('PHPN_UI_A11Y') !== '0';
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
                } elseif ($type === 'dump') {
                    $this->dump((string)($e['what'] ?? 'a11y'));
                } elseif ($type === 'pview') {
                    // a native platform view reported something (web view loaded, message from JavaScript ...)
                    if (PlatformViews::event($e)) {
                        $this->dirty = true;
                    }
                } elseif ($type === 'a11y') {
                    // a screen reader (web mirror) or a script activated a node of the accessibility tree
                    if (A11y::act($this, $e)) {
                        $this->dirty = true;
                    }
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

    private bool $a11yPlatform = false;
    private bool $a11yPrint = false;
    private string $a11yLast = '';

    public function render(): void
    {
        __ui_clear($this->bg);
        Dir::$rtl = $this->rtl;
        $this->root->layout(0, 0, $this->width, $this->height);
        $this->root->draw();
        __ui_present();
        PlatformViews::end(); // native views that were not drawn in this frame are removed
        $this->dirty = false;
        if ($this->a11yPlatform || $this->a11yPrint) {
            $this->publishA11y();
        }
    }

    /** right-to-left layout of the whole window (Phpn\App sets it from dir= or the locale) */
    public bool $rtl = false;

    /** an event from outside the platform queue (accessibility actions, keyboard activation) */
    public function dispatch(array $e): bool
    {
        if ($this->root !== null && $this->root->event($e, $this)) {
            $this->dirty = true;
            return true;
        }
        return false;
    }

    /** the accessibility tree of the current frame */
    public function a11yTree(): array
    {
        return A11y::tree($this->root, $this->title, $this->width, $this->height);
    }

    private function publishA11y(): void
    {
        $t = $this->a11yTree();
        if ($this->a11yPrint) {
            $s = A11y::dump($t);
            if ($s !== $this->a11yLast) {
                $this->a11yLast = $s;
                echo $s;
            }
        }
        if ($this->a11yPlatform) {
            __ui_a11y((string)json_encode($t, JSON_UNESCAPED_UNICODE));
        }
    }

    /** the script command "dump WHAT": a11y (the accessibility tree), ime (the caret rectangle given to the IME) */
    private function dump(string $what): void
    {
        if ($what === 'ime') {
            echo 'ime: ' . implode(' ', TextEdit::$ime) . "\n";
            return;
        }
        if (isset(self::$dumpers[$what])) { // e.g. "dump styles" (Phpn\View\Style)
            echo (self::$dumpers[$what])($this->root);
            return;
        }
        if ($what === 'pviews') { // platform views: kind, box, visible part, attributes
            echo PlatformViews::dump();
            return;
        }
        if ($what === 'a11y-json') { // what a platform accessibility bridge receives (__ui_a11y)
            echo json_encode($this->a11yTree(), JSON_UNESCAPED_UNICODE) . "\n";
            return;
        }
        echo A11y::dump($this->a11yTree());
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

    /** releases the pixels (the image draws nothing afterwards) */
    public function free(): void
    {
        if ($this->id > 0) {
            __ui_image_free($this->id);
            $this->id = 0;
        }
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

    /** accessible description (screen readers); an image without one is reported as unlabeled */
    public string $alt = '';

    public function a11y(): ?array { return ['role' => 'image', 'label' => $this->alt, 'src' => $this->path]; }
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

    public function a11y(): ?array
    {
        return ['role' => 'switch', 'label' => $this->text, 'states' => $this->on ? ['checked'] : [], 'actions' => ['tap']];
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

    public function a11y(): ?array
    {
        return ['role' => 'progressbar', 'label' => '', 'value' => $this->value === null ? null : (int)round($this->value * 100) . '%',
            'states' => $this->value === null ? ['busy'] : []];
    }
}
