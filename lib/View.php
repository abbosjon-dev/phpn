<?php
// phpn View — deklarativ UI qatlami (.tpl komponentlari shu yerga kompilyatsiya qilinadi).
// Flutter'dagidek: har hodisadan keyin ekran holatdan qayta quriladi; vidjet va komponentlar
// kalit (shablondagi joyi) bo'yicha qayta ishlatiladi — shuning uchun fokus, aylantirish va
// animatsiyalar saqlanib qoladi. Pastki qatlam: Phpn\Ui (Theme, App, __ui_* primitivlari).

namespace Phpn\View;

use Phpn\Ui\App;
use Phpn\Ui\Theme;
use Phpn\Ui\Widget;

// ===================================================================== registr

/** Kalit bo'yicha komponent/vidjet nusxalari: oldingi kadrdagi topilsa — qayta ishlatiladi */
final class View
{
    /** @var array<string, object> */
    public static array $prev = [];
    /** @var array<string, object> */
    public static array $next = [];
    /** @var array<string, array{0: string, 1: mixed, 2: ?\Throwable, 3: ?\Closure}> await holatlari */
    public static array $awaits = [];
    public static array $awaitsNext = [];
    public static bool $building = false;

    public static function begin(): void
    {
        self::$next = [];
        self::$awaitsNext = [];
        self::$building = true;
    }

    /** stekdagi (ko'rinmayotgan) sahifalar kalitlari: ularning holati saqlanadi */
    public static array $keep = [];

    public static function end(): void
    {
        if (self::$keep) {
            self::$next = self::carry(self::$prev, self::$next);
            self::$awaitsNext = self::carry(self::$awaits, self::$awaitsNext);
        }
        self::$prev = self::$next;
        self::$awaits = self::$awaitsNext;
        self::$building = false;
    }

    private static function carry(array $from, array $to): array
    {
        foreach ($from as $k => $o) {
            if (!isset($to[$k])) {
                foreach (self::$keep as $pk) {
                    if ($k === $pk || str_starts_with($k, $pk . ':')) {
                        $to[$k] = $o;
                        break;
                    }
                }
            }
        }
        return $to;
    }

    public static function inst(string $cls, string $key): object
    {
        $o = self::$prev[$key] ?? self::$next[$key] ?? null;
        if ($o === null || get_class($o) !== $cls) {
            $o = new $cls();
        }
        self::$next[$key] = $o;
        return $o;
    }

    /** vidjet: type — klass nomi, p — xossalar, kids — bolalar */
    public static function w(string $cls, string $key, array $p, array $kids = []): Widget
    {
        $w = self::inst($cls, $key);
        $w->set($p, $kids);
        return $w;
    }

    /** {await}: [holat, qiymat, xato] — 'loading' | 'done' | 'error' */
    public static function await(string $key, \Closure $task): array
    {
        $a = self::$awaits[$key] ?? ['loading', null, null, $task];
        self::$awaitsNext[$key] = $a;
        if ($a[0] === 'loading') {
            Host::$cur?->queue($key);
        }
        return $a;
    }

    /** navbatdagi await vazifasini bajarish */
    public static function runAwait(string $key): void
    {
        $a = self::$awaitsNext[$key] ?? self::$awaits[$key] ?? null;
        if ($a === null || $a[0] !== 'loading') {
            return;
        }
        try {
            $v = ($a[3])();
            $a = ['done', $v, null, $a[3]];
        } catch (\Throwable $e) {
            $a = ['error', null, $e, $a[3]];
        }
        self::$awaits[$key] = $a;
        self::$awaitsNext[$key] = $a;
    }

    /** {await} qayta ishga tushirish (masalan, "Qayta urinish" tugmasi) */
    public static function reload(string $prefix = ''): void
    {
        foreach (self::$awaits as $k => $a) {
            if ($prefix === '' || str_starts_with($k, $prefix)) {
                self::$awaits[$k] = ['loading', null, null, $a[3]];
            }
        }
    }
}

/** .tpl komponentlarining asosi. Kompilyator props/state/use/script'dan meros klass yaratadi. */
abstract class Component
{
    public string $__key = '';
    public array $__slot = [];
    public bool $__mounted = false;

    /** birinchi marta ko'rsatilganda: {state} boshlang'ich qiymatlari, {use} store'lar */
    public function __mount(): void {}

    abstract public function __build(): Widget;

    public function __render(): Widget
    {
        if (!$this->__mounted) {
            $this->__mounted = true;
            $this->__mount();
        }
        return $this->__build();
    }

    public static function __child(string $cls, string $key): Component
    {
        $c = View::inst($cls, $key);
        $c->__key = $key;
        return $c;
    }

    /** bir nechta vidjet (masalan, slot yoki ildiz) — bittasi bo'lsa o'zi, aks holda ustun */
    public static function __one(array $kids, string $key): Widget
    {
        if (count($kids) === 1) {
            return $kids[0];
        }
        return View::w(Column::class, $key . '#root', ['gap' => 0], $kids);
    }
}

// ===================================================================== mavzu

/** Ilova mavzusi: bir nechta asosiy rang beriladi, qolganlari (hover, yumshoq fon...) hisoblanadi */
final class ThemeData
{
    public array $c = [];
    public float $radius = 12;
    public string $font = '';

    /** @param array<string, string|int|float> $v */
    public function __construct(array $v = [], bool $dark = false)
    {
        $base = $dark ? Theme::DARK : Theme::LIGHT;
        $this->c = [
            'bg' => $base[0], 'surface' => $base[1], 'text' => $base[2], 'muted' => $base[3], 'border' => $base[4],
            'primary' => $base[5], 'danger' => $base[8], 'success' => $base[9], 'on_primary' => $base[10],
        ];
        $this->apply($v);
    }

    private const ALIASES = ['fon' => 'bg', 'background' => 'bg', 'sirt' => 'surface', 'matn' => 'text', 'xira' => 'muted',
        'chegara' => 'border', 'asosiy' => 'primary', 'xavf' => 'danger', 'muvaffaqiyat' => 'success'];

    private function apply(array $v): void
    {
        foreach ($v as $k => $val) {
            $k = self::ALIASES[$k] ?? $k;
            if ($k === 'radius') {
                $this->radius = (float)$val;
            } elseif ($k === 'font' || $k === 'shrift') {
                $this->font = (string)$val;
            } else {
                $this->c[$k] = color($val);
            }
        }
    }

    /** nusxa, ba'zi ranglari o'zgartirilgan: Mavzu::yorug()->with(fon: '#000') */
    public function with(...$v): ThemeData
    {
        $t = clone $this;
        $t->apply($v);
        return $t;
    }

    /** shu mavzuning tungi varianti: asosiy rang saqlanadi (biroz yorqinroq), fon va matn qorong'i palitradan */
    public function darkVariant(): ThemeData
    {
        $t = new ThemeData([], true);
        $t->c['primary'] = Theme::mix($this->c['primary'], 0xFFFFFF, 0.22);
        $t->radius = $this->radius;
        $t->font = $this->font;
        return $t;
    }

    public function isDark(): bool
    {
        $bg = $this->c['bg'];
        return (0.299 * (($bg >> 16) & 255) + 0.587 * (($bg >> 8) & 255) + 0.114 * ($bg & 255)) < 128;
    }

    /** Phpn\Ui palitrasi tartibida (16 ta rang) */
    public function palette(): array
    {
        $c = $this->c;
        $dark = $this->isDark();
        $mix = fn (int $a, int $b, float $t) => Theme::mix($a, $b, $t);
        return [
            $c['bg'], $c['surface'], $c['text'], $c['muted'], $c['border'], $c['primary'],
            $mix($c['primary'], $dark ? 0xFFFFFF : 0x000000, 0.15),
            $mix($c['surface'], $c['primary'], $dark ? 0.18 : 0.08),
            $c['danger'], $c['success'], $c['on_primary'],
            $mix($c['surface'], $c['text'], 0.06),
            $mix($c['surface'], $c['danger'], 0.12),
            $mix($c['surface'], $c['danger'], 0.45),
            $mix($c['surface'], $c['muted'], 0.75),
            $mix($c['surface'], $c['muted'], 0.5),
        ];
    }
}

/** '#RRGGBB', '#RGB', 0xRRGGBB yoki mavzu nomi ('primary', 'muted', 'danger'...) -> rang */
function color(mixed $v): int
{
    if (is_int($v)) {
        return $v;
    }
    $s = (string)$v;
    if ($s !== '' && $s[0] === '#') {
        $h = substr($s, 1);
        if (strlen($h) === 3) {
            $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
        }
        return (int)hexdec($h);
    }
    return match ($s) {
        'primary', 'asosiy' => Theme::PRIMARY,
        'muted', 'xira' => Theme::MUTED,
        'danger', 'xavf' => Theme::DANGER,
        'success', 'muvaffaqiyat' => Theme::SUCCESS,
        'surface', 'sirt' => Theme::SURFACE,
        'bg', 'fon' => Theme::BG,
        'border', 'chegara' => Theme::BORDER,
        'white', 'oq' => 0xFFFFFF,
        'black', 'qora' => 0x000000,
        default => Theme::TEXT,
    };
}

// ===================================================================== ilova

/** Ilova: marshrutlar, navigatsiya steki, store'lar, mavzu, toast'lar. {app} shu klassga kompilyatsiya qilinadi. */
final class Host
{
    public static ?Host $cur = null;
    public App $ui;
    /** @var list<array{0: string, 1: list<string>, 2: \Closure}> */
    private array $routes = [];
    /** @var list<array{0: string, 1: array, 2: int}> [yo'l, parametrlar, marshrut] */
    public array $stack = [];
    /** @var array<string, object> */
    private array $stores = [];
    public bool $dark = false;
    private ?bool $appliedDark = null;
    /** @var list<array{0: string, 1: float}> */
    public array $toasts = [];
    /** @var array<string, true> */
    private array $tasks = [];

    public function __construct(
        public string $title = 'phpn',
        public int $width = 420,
        public int $height = 760,
        public ?ThemeData $theme = null,
        public ?ThemeData $darkTheme = null,
        public string $version = '1.0',
        public string $locale = 'uz',
    ) {
        self::$cur = $this;
        $this->theme ??= new ThemeData();
        $this->darkTheme ??= $this->theme->darkVariant();
        $this->ui = new App($title, $width, $height);
        $this->ui->onBack = function (): bool {
            // Android "orqaga" / oynani yopish: avval oldingi sahifaga
            if (count($this->stack) > 1) {
                $this->back();
                return false;
            }
            return true;
        };
    }

    public function provide(object $store): void
    {
        $this->stores[get_class($store)] = $store;
        $this->stores[strtolower(get_class($store))] = $store;
    }

    public function store(string $cls): object
    {
        $s = $this->stores[$cls] ?? $this->stores[strtolower($cls)] ?? null;
        if ($s === null) {
            throw new \RuntimeException("Store topilmadi: $cls — main.tpl'da {provide $cls} yozing");
        }
        return $s;
    }

    /** $build(array $params, string $key): Widget */
    public function route(string $pattern, \Closure $build): void
    {
        preg_match_all('/\{(\w+)\}/', $pattern, $m);
        $re = preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', str_replace('#', '\#', $pattern));
        $this->routes[] = ['#^' . $re . '$#', $m[1], $build];
    }

    public function go(string $path): void
    {
        foreach ($this->routes as $i => $r) {
            if (preg_match($r[0], $path, $m)) {
                $params = [];
                foreach ($r[1] as $n) {
                    $params[$n] = rawurldecode($m[$n]);
                }
                $this->stack[] = [$path, $params, $i];
                $this->ui->invalidate();
                return;
            }
        }
        $this->toast("Sahifa topilmadi: $path");
    }

    public function back(): void
    {
        if (count($this->stack) > 1) {
            array_pop($this->stack);
            $this->ui->invalidate();
        }
    }

    /** sahifani almashtirish (orqaga qaytib bo'lmaydi) */
    public function replace(string $path): void
    {
        array_pop($this->stack);
        $this->go($path);
    }

    public function path(): string
    {
        return $this->stack ? $this->stack[count($this->stack) - 1][0] : '';
    }

    public function toast(string $msg, float $seconds = 2.4): void
    {
        $this->toasts = [[$msg, microtime(true) + $seconds]]; // yangisi eskisining o'rnini egallaydi
        $this->ui->invalidate();
    }

    public function queue(string $awaitKey): void
    {
        $this->tasks[$awaitKey] = true;
    }

    /** kadrdan keyin: await vazifalari va eskirgan toast'lar; true — qayta chizish kerak */
    public function tick(): bool
    {
        $changed = false;
        if ($this->tasks) {
            $tasks = $this->tasks;
            $this->tasks = [];
            foreach (array_keys($tasks) as $k) {
                View::runAwait($k);
            }
            $changed = true;
        }
        $now = microtime(true);
        $n = count($this->toasts);
        $this->toasts = array_values(array_filter($this->toasts, fn ($t) => $t[1] > $now));
        return $changed || $n !== count($this->toasts);
    }

    public function applyTheme(): void
    {
        if ($this->appliedDark !== $this->dark) {
            $this->appliedDark = $this->dark;
            Theme::custom(($this->dark ? $this->darkTheme : $this->theme)->palette());
            Theme::$isDark = $this->dark;
        }
    }

    public function currentTheme(): ThemeData
    {
        return $this->dark ? $this->darkTheme : $this->theme;
    }

    public function build(): Widget
    {
        if (!$this->stack) {
            return View::w(Center::class, 'empty', [], [View::w(Text::class, 'empty.t', ['text' => 'Marshrut yo\'q', 'muted' => true])]);
        }
        $top = count($this->stack) - 1;
        View::$keep = [];
        for ($d = 0; $d < $top; $d++) {
            View::$keep[] = 'p' . $d . ':' . $this->stack[$d][0];
        }
        [$path, $params, $i] = $this->stack[$top];
        return ($this->routes[$i][2])($params, 'p' . $top . ':' . $path);
    }

    public function run(string $start = '/'): void
    {
        if (!$this->stack) {
            $this->go($start);
        }
        $this->applyTheme();
        $this->ui->every(16, fn () => $this->tick());
        $this->ui->bg = Theme::BG;
        $this->ui->run(new Root($this));
    }
}

/** Ildiz: har kadrda joriy sahifani qayta quradi, toast'larni chizadi */
final class Root extends Widget
{
    private ?Widget $page = null;

    public function __construct(private Host $host) {}

    public function measure(float $maxW): array { return [$maxW, 0]; }

    public function children(): array { return $this->page ? [$this->page] : []; }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $this->host->applyTheme();
        View::begin();
        $this->page = $this->host->build();
        $this->page->layout($x, $y, $w, $h);
        View::end();
    }

    public function draw(): void
    {
        $this->page?->draw();
        $y = $this->y + $this->h - 90;
        foreach (array_reverse($this->host->toasts) as [$msg]) {
            $tw = __ui_text_width($msg, 14) + 32;
            $tx = $this->x + ($this->w - $tw) / 2;
            __ui_rect($tx, $y, $tw, 40, Theme::isDarkColor() ? 0xE5E7EB : 0x1F2937, 20);
            __ui_text($tx + 16, $y + 11, $msg, 14, Theme::isDarkColor() ? 0x111827 : 0xFFFFFF);
            $y -= 48;
        }
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'key' && ($e['key'] ?? '') === 'Escape' && count($this->host->stack) > 1) {
            $this->host->back();
            return true;
        }
        return $this->page !== null && $this->page->event($e, $app);
    }
}

// ===================================================================== vidjet asosi

/** Barcha deklarativ vidjetlarning asosi: xossalar ($p) va bolalar ($kids) har kadrda yangilanadi */
abstract class Node extends Widget
{
    public array $p = [];
    /** @var Widget[] */
    public array $kids = [];

    public function set(array $p, array $kids): void
    {
        $this->p = $p;
        $this->kids = $kids;
        $this->grow = !empty($p['grow']);
    }

    public function children(): array { return $this->kids; }

    protected function pv(string $k, mixed $def = null): mixed
    {
        return $this->p[$k] ?? $def;
    }

    protected function flag(string $k): bool
    {
        return !empty($this->p[$k]);
    }

    protected function fire(string $k, mixed ...$args): bool
    {
        $f = $this->p[$k] ?? null;
        if ($f === null || $this->flag('disabled')) {
            return false;
        }
        $f(...$args);
        return true;
    }

    public function draw(): void
    {
        foreach ($this->kids as $k) {
            $k->draw();
        }
    }

    public function event(array $e, App $app): bool
    {
        $changed = false;
        foreach ($this->kids as $k) {
            if ($k->event($e, $app)) {
                $changed = true;
            }
        }
        return $changed;
    }

    protected function clicked(array $e): bool
    {
        return $e['type'] === 'up' && $this->contains($e['x'], $e['y']);
    }

    /** matn: o'lchamga sig'masa "…" bilan qisqartiriladi */
    protected static function fit(string $s, float $size, bool $bold, float $w): string
    {
        if ($w <= 0 || __ui_text_width($s, $size, $bold) <= $w) {
            return $s;
        }
        $n = mb_strlen($s);
        while ($n > 0 && __ui_text_width(mb_substr($s, 0, $n) . '…', $size, $bold) > $w) {
            $n--;
        }
        return mb_substr($s, 0, $n) . '…';
    }
}

/** ustun yoki qator: gap, pad, align, bg, radius, border */
abstract class Flex extends Node
{
    abstract protected function vertical(): bool;

    protected function gap(): float { return (float)$this->pv('gap', 8); }
    protected function pad(): float { return (float)$this->pv('pad', 0); }

    public function measure(float $maxW): array
    {
        $pad = $this->pad();
        $gap = $this->gap();
        $w = 0.0;
        $h = 0.0;
        $n = 0;
        foreach ($this->kids as $k) {
            [$cw, $ch] = $k->measure($maxW - 2 * $pad);
            if ($this->vertical()) {
                $w = max($w, $cw);
                $h += $ch + ($n > 0 ? $gap : 0);
            } else {
                $w += $cw + ($n > 0 ? $gap : 0);
                $h = max($h, $ch);
            }
            $n++;
        }
        $fw = (float)$this->pv('width', 0);
        $fh = (float)$this->pv('height', 0);
        return [$fw ?: $w + 2 * $pad, $fh ?: $h + 2 * $pad];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $pad = $this->pad();
        $gap = $this->gap();
        $iw = $w - 2 * $pad;
        $ih = $h - 2 * $pad;
        $sizes = [];
        $fixed = 0.0;
        $growers = 0;
        foreach ($this->kids as $i => $k) {
            $sizes[$i] = $k->measure($iw);
            if ($k->grow) {
                $growers++;
            } else {
                $fixed += $this->vertical() ? $sizes[$i][1] : $sizes[$i][0];
            }
        }
        $total = $this->vertical() ? $ih : $iw;
        $free = max(0.0, $total - $fixed - $gap * max(0, count($this->kids) - 1));
        $align = (string)$this->pv('align', $this->vertical() ? 'stretch' : 'center');
        $justify = (string)$this->pv('justify', 'start');
        $pos = $this->vertical() ? $y + $pad : $x + $pad;
        if ($growers === 0 && $justify !== 'start') {
            $pos += $justify === 'center' ? $free / 2 : $free;
        }
        foreach ($this->kids as $i => $k) {
            [$cw, $ch] = $sizes[$i];
            if ($this->vertical()) {
                $ch = $k->grow ? $free / $growers : $ch;
                $cw2 = $align === 'stretch' ? $iw : min($cw, $iw);
                $cx = $x + $pad + match ($align) { 'center' => ($iw - $cw2) / 2, 'end' => $iw - $cw2, default => 0 };
                $k->layout($cx, $pos, $cw2, $ch);
                $pos += $ch + $gap;
            } else {
                $cw = $k->grow ? $free / $growers : $cw;
                $ch2 = $align === 'stretch' ? $ih : min($ch, $ih);
                $cy = $y + $pad + match ($align) { 'start' => 0, 'end' => $ih - $ch2, default => ($ih - $ch2) / 2 };
                $k->layout($pos, $cy, $cw, $ch2);
                $pos += $cw + $gap;
            }
        }
    }

    public function draw(): void
    {
        $bg = $this->pv('bg');
        $border = $this->pv('border');
        if ($bg !== null || $border !== null) {
            __ui_rect($this->x, $this->y, $this->w, $this->h, $bg !== null ? color($bg) : -1,
                (float)$this->pv('radius', 0), $border !== null ? color($border === true ? 'border' : $border) : -1, 1);
        }
        parent::draw();
    }
}

final class Column extends Flex
{
    protected function vertical(): bool { return true; }
}

final class Row extends Flex
{
    protected function vertical(): bool { return false; }
}

/** butun sahifa tanasi: ustun, standart pad=16, gap=12, bo'sh joyni egallaydi */
final class Body extends Flex
{
    protected function vertical(): bool { return true; }
    protected function pad(): float { return (float)$this->pv('pad', 16); }
    protected function gap(): float { return (float)$this->pv('gap', 12); }

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $this->grow = true;
    }
}

/** bolani markazga joylaydi */
final class Center extends Node
{
    public function measure(float $maxW): array
    {
        $w = 0.0;
        $h = 0.0;
        foreach ($this->kids as $k) {
            [$cw, $ch] = $k->measure($maxW);
            $w = max($w, $cw);
            $h = max($h, $ch);
        }
        return [$w, $h];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        foreach ($this->kids as $k) {
            [$cw, $ch] = $k->measure($w);
            $cw = min($cw, $w);
            $k->layout($x + ($w - $cw) / 2, $y + ($h - $ch) / 2, $cw, $ch);
        }
    }
}

/** bo'sh joy: size berilsa — qat'iy, aks holda qolgan joyni egallaydi */
final class Spacer extends Node
{
    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $this->grow = !isset($p['size']);
    }

    public function measure(float $maxW): array
    {
        $s = (float)$this->pv('size', 0);
        return [$s, $s];
    }
}

final class Divider extends Node
{
    public function measure(float $maxW): array { return [1, 1 + 2 * (float)$this->pv('space', 4)]; }

    public function draw(): void
    {
        $cy = $this->y + $this->h / 2;
        __ui_line($this->x, $cy, $this->x + $this->w, $cy, Theme::BORDER, 1);
    }
}

// ===================================================================== matn

class Text extends Node
{
    protected function size(): float { return (float)$this->pv('size', 14); }
    protected function bold(): bool { return $this->flag('bold'); }

    protected function str(): string
    {
        $s = (string)$this->pv('text', '');
        return $this->flag('upper') ? mb_strtoupper($s) : $s;
    }

    protected function col(): int
    {
        if ($this->p['color'] ?? null) {
            return color($this->p['color']);
        }
        return $this->flag('muted') ? Theme::MUTED : Theme::TEXT;
    }

    /** wrap: so'zlar bo'yicha qatorlarga bo'lish */
    protected function lines(float $w): array
    {
        $s = $this->str();
        if (!$this->flag('wrap') || $w <= 0) {
            return [$s];
        }
        $out = [];
        foreach (explode("\n", $s) as $para) {
            $line = '';
            foreach (preg_split('/ +/', $para) as $word) {
                $try = $line === '' ? $word : "$line $word";
                if ($line !== '' && __ui_text_width($try, $this->size(), $this->bold()) > $w) {
                    $out[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $out[] = $line;
        }
        return $out;
    }

    public function measure(float $maxW): array
    {
        $lines = $this->lines($maxW);
        $w = 0.0;
        foreach ($lines as $l) {
            $w = max($w, __ui_text_width($l, $this->size(), $this->bold()));
        }
        return [$this->flag('wrap') ? min($w, $maxW) : $w, $this->size() * 1.45 * count($lines)];
    }

    public function draw(): void
    {
        $size = $this->size();
        $lh = $size * 1.45;
        $lines = $this->lines($this->w);
        $y = $this->y + ($this->h - $lh * count($lines)) / 2;
        $c = $this->col();
        foreach ($lines as $l) {
            $l = self::fit($l, $size, $this->bold(), $this->w);
            $tw = __ui_text_width($l, $size, $this->bold());
            $x = $this->x + match ((string)$this->pv('align', 'start')) { 'center' => ($this->w - $tw) / 2, 'end' => $this->w - $tw, default => 0 };
            __ui_text($x, $y + ($lh - $size * 1.25) / 2, $l, $size, $c, $this->bold());
            if ($this->flag('strike')) {
                $ly = $y + $lh / 2 + 1;
                __ui_line($x, $ly, $x + $tw, $ly, $c, 1.3);
            }
            $y += $lh;
        }
    }

    public function event(array $e, App $app): bool
    {
        return isset($this->p['tap']) && $this->clicked($e) && $this->fire('tap');
    }
}

final class Title extends Text
{
    protected function size(): float { return (float)$this->pv('size', 24); }
    protected function bold(): bool { return true; }
}

// ===================================================================== ikonkalar

/** Ikonkalar chiziqlardan chiziladi (shrift kerak emas) */
final class Icons
{
    public static function draw(string $name, float $cx, float $cy, float $s, int $c): void
    {
        $u = $s / 24; // 24 birlikli to'r
        $l = function (float $x1, float $y1, float $x2, float $y2, float $w = 2) use ($cx, $cy, $u, $c) {
            __ui_line($cx + ($x1 - 12) * $u, $cy + ($y1 - 12) * $u, $cx + ($x2 - 12) * $u, $cy + ($y2 - 12) * $u, $c, $w * $u);
        };
        switch ($name) {
            case 'plus':
            case 'add':
                $l(12, 5, 12, 19);
                $l(5, 12, 19, 12);
                break;
            case 'close':
            case 'x':
                $l(6, 6, 18, 18);
                $l(18, 6, 6, 18);
                break;
            case 'check':
                $l(5, 12.5, 10, 17.5);
                $l(10, 17.5, 19, 7);
                break;
            case 'back':
            case 'arrow-left':
                $l(19, 12, 5, 12);
                $l(5, 12, 11, 6);
                $l(5, 12, 11, 18);
                break;
            case 'chevron-right':
                $l(9, 6, 15, 12);
                $l(15, 12, 9, 18);
                break;
            case 'chevron-left':
                $l(15, 6, 9, 12);
                $l(9, 12, 15, 18);
                break;
            case 'menu':
                $l(4, 7, 20, 7);
                $l(4, 12, 20, 12);
                $l(4, 17, 20, 17);
                break;
            case 'search':
                __ui_circle($cx - 1.5 * $u, $cy - 1.5 * $u, 6.5 * $u, $c);
                __ui_circle($cx - 1.5 * $u, $cy - 1.5 * $u, 4.6 * $u, Theme::SURFACE);
                $l(15, 15, 20, 20, 2.4);
                break;
            case 'trash':
            case 'delete':
                $l(4, 6.5, 20, 6.5);
                $l(9.5, 6.5, 9.5, 4);
                $l(9.5, 4, 14.5, 4);
                $l(14.5, 4, 14.5, 6.5);
                $l(6.5, 6.5, 7.5, 20);
                $l(17.5, 6.5, 16.5, 20);
                $l(7.5, 20, 16.5, 20);
                $l(10.5, 10, 10.5, 16.5, 1.6);
                $l(13.5, 10, 13.5, 16.5, 1.6);
                break;
            case 'settings':
            case 'gear':
                for ($i = 0; $i < 8; $i++) {
                    $a = $i * M_PI / 4;
                    $l(12 + cos($a) * 6, 12 + sin($a) * 6, 12 + cos($a) * 9.5, 12 + sin($a) * 9.5, 3.2);
                }
                __ui_circle($cx, $cy, 7 * $u, $c);
                __ui_circle($cx, $cy, 3 * $u, Theme::SURFACE);
                break;
            case 'edit':
            case 'pencil':
                $l(5, 19, 6, 15);
                $l(6, 15, 16, 5, 2.4);
                $l(16, 5, 19, 8, 2.4);
                $l(19, 8, 9, 18, 2.4);
                $l(9, 18, 5, 19);
                break;
            case 'moon':
                __ui_circle($cx, $cy, 8 * $u, $c);
                __ui_circle($cx + 4 * $u, $cy - 3 * $u, 7 * $u, Theme::SURFACE);
                break;
            case 'sun':
                __ui_circle($cx, $cy, 4.5 * $u, $c);
                for ($i = 0; $i < 8; $i++) {
                    $a = $i * M_PI / 4;
                    $l(12 + cos($a) * 7.5, 12 + sin($a) * 7.5, 12 + cos($a) * 10, 12 + sin($a) * 10);
                }
                break;
            case 'user':
                __ui_circle($cx, $cy - 4 * $u, 4 * $u, $c);
                __ui_rect($cx - 7 * $u, $cy + 2.5 * $u, 14 * $u, 8 * $u, $c, 4 * $u);
                break;
            case 'list':
                foreach ([7, 12, 17] as $yy) {
                    __ui_circle($cx - 7 * $u, $cy + ($yy - 12) * $u, 1.4 * $u, $c);
                    $l(9, $yy, 20, $yy);
                }
                break;
            case 'info':
                __ui_circle($cx, $cy, 9 * $u, $c);
                __ui_circle($cx, $cy, 7.3 * $u, Theme::SURFACE);
                __ui_circle($cx, $cy - 4 * $u, 1.3 * $u, $c);
                $l(12, 10.5, 12, 16.5, 2.2);
                break;
            default:
                __ui_circle($cx, $cy, 3 * $u, $c);
        }
    }
}

final class Icon extends Node
{
    public function measure(float $maxW): array
    {
        $s = (float)$this->pv('size', 22);
        return [$s, $s];
    }

    public function draw(): void
    {
        $c = isset($this->p['color']) ? color($this->p['color']) : ($this->flag('muted') ? Theme::MUTED : Theme::TEXT);
        Icons::draw((string)$this->pv('name', $this->pv('icon', '')), $this->x + $this->w / 2, $this->y + $this->h / 2, min($this->w, $this->h), $c);
    }
}

// ===================================================================== tugmalar

final class Button extends Node
{
    private function label(): string { return (string)$this->pv('text', ''); }

    public function measure(float $maxW): array
    {
        $small = $this->flag('small');
        $w = __ui_text_width($this->label(), $small ? 13 : 14, true) + ($small ? 22 : 32) + ($this->pv('icon') ? 26 : 0);
        return [$this->flag('full') ? $maxW : $w, $small ? 32 : 42];
    }

    public function draw(): void
    {
        $dis = $this->flag('disabled');
        $hv = $this->hover && !$dis;
        [$bg, $fg, $border] = match (true) {
            $this->flag('primary') => [$hv ? Theme::PRIMARY_HOVER : Theme::PRIMARY, Theme::ON_PRIMARY, -1],
            $this->flag('danger') => [$hv ? Theme::DANGER_SOFT : Theme::SURFACE, Theme::DANGER, Theme::DANGER_BORDER],
            $this->flag('ghost') => [$hv ? Theme::HOVER : -1, Theme::PRIMARY, -1],
            default => [$hv ? Theme::HOVER : Theme::SURFACE, Theme::TEXT, Theme::BORDER],
        };
        if ($dis) {
            [$bg, $fg, $border] = [Theme::HOVER, Theme::PLACEHOLDER, -1];
        }
        __ui_rect($this->x, $this->y, $this->w, $this->h, $bg, min($this->h / 2, 10), $border, 1);
        $size = $this->flag('small') ? 13 : 14;
        $label = $this->label();
        $tw = __ui_text_width($label, $size, true);
        $icon = (string)$this->pv('icon', '');
        $total = $tw + ($icon !== '' ? ($label !== '' ? 26 : 18) : 0);
        $x = $this->x + ($this->w - $total) / 2;
        if ($icon !== '') {
            Icons::draw($icon, $x + 9, $this->y + $this->h / 2, 18, $fg);
            $x += 26;
        }
        __ui_text($x, $this->y + ($this->h - $size * 1.25) / 2, $label, $size, $fg, true);
    }

    public function event(array $e, App $app): bool
    {
        return $this->clicked($e) && $this->fire('click');
    }
}

final class IconButton extends Node
{
    public function measure(float $maxW): array
    {
        $s = (float)$this->pv('size', 40);
        return [$s, $s];
    }

    public function draw(): void
    {
        $r = $this->w / 2;
        $primary = $this->flag('primary');
        if ($primary) {
            __ui_circle($this->x + $r, $this->y + $r, $r, $this->hover ? Theme::PRIMARY_HOVER : Theme::PRIMARY);
        } elseif ($this->hover) {
            __ui_circle($this->x + $r, $this->y + $r, $r, Theme::HOVER);
        }
        $c = $primary ? Theme::ON_PRIMARY : (isset($this->p['color']) ? color($this->p['color']) : ($this->flag('ghost') ? Theme::MUTED : Theme::TEXT));
        Icons::draw((string)$this->pv('icon', ''), $this->x + $r, $this->y + $r, $this->w * 0.5, $c);
    }

    public function event(array $e, App $app): bool
    {
        return $this->clicked($e) && $this->fire('click');
    }
}

/** suzuvchi tugma: scaffold o'ng pastki burchakka joylaydi */
final class Fab extends Node
{
    public function measure(float $maxW): array { return [56, 56]; }

    public function draw(): void
    {
        __ui_circle($this->x + 28, $this->y + 30, 28, Theme::mix(Theme::BG, 0x000000, 0.18));
        __ui_circle($this->x + 28, $this->y + 28, 28, $this->hover ? Theme::PRIMARY_HOVER : Theme::PRIMARY);
        Icons::draw((string)$this->pv('icon', 'plus'), $this->x + 28, $this->y + 28, 26, Theme::ON_PRIMARY);
    }

    public function event(array $e, App $app): bool
    {
        return $this->clicked($e) && $this->fire('click');
    }
}

// ===================================================================== kiritish

/** matn maydoni: bind (ikki tomonlama), hint, label, enter, change, password */
final class Input extends Node
{
    public string $value = '';
    public bool $focused = false;

    /** oxirgi marta bind orqali yuborilgan qiymat */
    private ?string $sent = null;

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        if (array_key_exists('value', $p)) {
            $v = (string)$p['value'];
            // tashqaridan o'zgargan (masalan, yuborilgandan keyin tozalangan) qiymat
            if (!$this->focused || ($this->sent !== null && $v !== $this->sent)) {
                $this->value = $v;
                $this->sent = $v;
            }
        }
    }

    private function labelH(): float { return $this->pv('label') !== null ? 22 : 0; }

    public function measure(float $maxW): array
    {
        return [$this->flag('full') ? $maxW : 220, 44 + $this->labelH()];
    }

    public function draw(): void
    {
        $y = $this->y;
        if (($label = $this->pv('label')) !== null) {
            __ui_text($this->x + 2, $y, (string)$label, 13, Theme::MUTED, true);
            $y += $this->labelH();
        }
        $h = $this->h - $this->labelH();
        __ui_rect($this->x, $y, $this->w, $h, Theme::SURFACE, 10, $this->focused ? Theme::PRIMARY : Theme::BORDER, $this->focused ? 2 : 1);
        $ty = $y + ($h - 14 * 1.25) / 2;
        $shown = $this->flag('password') ? str_repeat('•', mb_strlen($this->value)) : $this->value;
        __ui_clip($this->x + 8, $y, $this->w - 16, $h);
        if ($this->value === '' && !$this->focused) {
            __ui_text($this->x + 14, $ty, (string)$this->pv('hint', ''), 14, Theme::PLACEHOLDER);
        } else {
            $tw = __ui_text_width($shown, 14);
            $shift = max(0.0, $tw - ($this->w - 30)); // uzun matn: oxiri ko'rinsin
            __ui_text($this->x + 14 - $shift, $ty, $shown, 14, Theme::TEXT);
            if ($this->focused) {
                $cx = $this->x + 15 + $tw - $shift;
                __ui_line($cx, $y + 11, $cx, $y + $h - 11, Theme::PRIMARY, 1.6);
            }
        }
        __ui_unclip();
    }

    private function changed(): void
    {
        $this->sent = $this->value;
        $this->fire('bind', $this->value);
        $this->fire('change', $this->value);
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'down') {
            $was = $this->focused;
            $this->focused = $this->contains($e['x'], $e['y']) && !$this->flag('disabled');
            if ($was !== $this->focused) {
                __ui_keyboard($this->focused);
            }
            return $was !== $this->focused;
        }
        if ($e['type'] !== 'key' || !$this->focused) {
            return false;
        }
        $key = $e['key'] ?? null;
        if (isset($e['text'])) {
            $this->value .= $e['text'];
            $this->changed();
        } elseif ($key === 'Backspace') {
            $this->value = mb_substr($this->value, 0, -1);
            $this->changed();
        } elseif ($key === 'Enter') {
            $this->fire('enter', $this->value);
        } elseif ($key === 'Escape') {
            $this->focused = false;
            __ui_keyboard(false);
        }
        return true;
    }
}

final class Checkbox extends Node
{
    public function measure(float $maxW): array
    {
        $t = (string)$this->pv('label', '');
        return [22 + ($t !== '' ? 10 + __ui_text_width($t, 14) : 0), 28];
    }

    public function draw(): void
    {
        $on = (bool)$this->pv('value', false);
        $by = $this->y + ($this->h - 22) / 2;
        if ($on) {
            __ui_rect($this->x, $by, 22, 22, Theme::PRIMARY, 7);
            __ui_line($this->x + 5.5, $by + 11.5, $this->x + 9.5, $by + 15.5, Theme::ON_PRIMARY, 2.2);
            __ui_line($this->x + 9.5, $by + 15.5, $this->x + 16.5, $by + 7, Theme::ON_PRIMARY, 2.2);
        } else {
            __ui_rect($this->x, $by, 22, 22, Theme::SURFACE, 7, $this->hover ? Theme::PRIMARY : Theme::BORDER, 1.6);
        }
        if (($t = (string)$this->pv('label', '')) !== '') {
            __ui_text($this->x + 32, $this->y + ($this->h - 17.5) / 2, $t, 14, Theme::TEXT);
        }
    }

    public function event(array $e, App $app): bool
    {
        if (!$this->clicked($e) || $this->flag('disabled')) {
            return false;
        }
        $v = !(bool)$this->pv('value', false);
        $this->p['value'] = $v;
        $this->fire('bind', $v);
        $this->fire('change', $v);
        return true;
    }
}

final class Toggle extends Node
{
    private float $pos = -1;

    public function measure(float $maxW): array
    {
        $t = (string)$this->pv('label', '');
        return [$t !== '' ? $maxW : 46, 32];
    }

    public function draw(): void
    {
        $on = (bool)$this->pv('value', false);
        if ($this->pos < 0) {
            $this->pos = $on ? 1.0 : 0.0;
        }
        if (($t = (string)$this->pv('label', '')) !== '') {
            __ui_text($this->x, $this->y + ($this->h - 17.5) / 2, $t, 14, Theme::TEXT);
        }
        $tx = $this->x + $this->w - 46;
        $ty = $this->y + ($this->h - 26) / 2;
        __ui_rect($tx, $ty, 46, 26, Theme::mix(Theme::BORDER, Theme::PRIMARY, $this->pos), 13);
        __ui_circle($tx + 13 + 20 * $this->pos, $ty + 13, 10, 0xFFFFFF);
    }

    public function event(array $e, App $app): bool
    {
        if (!$this->clicked($e) || $this->flag('disabled')) {
            return false;
        }
        $v = !(bool)$this->pv('value', false);
        $from = $this->pos < 0 ? ($v ? 0.0 : 1.0) : $this->pos;
        $to = $v ? 1.0 : 0.0;
        $app->animate(240, function (float $t) use ($from, $to) {
            $this->pos = $from + ($to - $from) * $t;
        }, 'back');
        $this->p['value'] = $v;
        $this->fire('bind', $v);
        $this->fire('change', $v);
        return true;
    }
}

/** bir nechta variantdan biri: options = [qiymat => yozuv] */
final class Segmented extends Node
{
    public function measure(float $maxW): array { return [$maxW, 38]; }

    private function opts(): array
    {
        $o = (array)$this->pv('options', []);
        return array_is_list($o) ? array_combine($o, $o) : $o;
    }

    public function draw(): void
    {
        $opts = $this->opts();
        $n = max(1, count($opts));
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::HOVER, 10);
        $sw = ($this->w - 6) / $n;
        $i = 0;
        foreach ($opts as $val => $label) {
            $sel = (string)$val === (string)$this->pv('value');
            $sx = $this->x + 3 + $i * $sw;
            if ($sel) {
                __ui_rect($sx, $this->y + 3, $sw, $this->h - 6, Theme::SURFACE, 8, Theme::BORDER, 1);
            }
            $label = self::fit((string)$label, 13, true, $sw - 12);
            $tw = __ui_text_width($label, 13, true);
            __ui_text($sx + ($sw - $tw) / 2, $this->y + ($this->h - 16.25) / 2, $label, 13, $sel ? Theme::TEXT : Theme::MUTED, true);
            $i++;
        }
    }

    public function event(array $e, App $app): bool
    {
        if (!$this->clicked($e)) {
            return false;
        }
        $opts = array_keys($this->opts());
        $i = (int)floor(($e['x'] - $this->x) / ($this->w / max(1, count($opts))));
        $v = $opts[max(0, min(count($opts) - 1, $i))] ?? null;
        if ($v === null) {
            return false;
        }
        $this->p['value'] = $v;
        $this->fire('bind', $v);
        $this->fire('change', $v);
        return true;
    }
}

// ===================================================================== ko'rsatkichlar

final class Progress extends Node
{
    public function measure(float $maxW): array { return [$maxW, 10]; }

    public function draw(): void
    {
        $y = $this->y + 2;
        __ui_rect($this->x, $y, $this->w, 6, Theme::PRIMARY_SOFT, 3);
        $v = max(0.0, min(1.0, (float)$this->pv('value', 0)));
        if ($v > 0) {
            __ui_rect($this->x, $y, max(6.0, $this->w * $v), 6, Theme::PRIMARY, 3);
        }
    }
}

/** aylanayotgan yuklanish belgisi */
final class Spinner extends Node
{
    private int $timer = 0;
    private float $drawn = 0;

    public function measure(float $maxW): array
    {
        $s = (float)$this->pv('size', 32);
        return [$s, $s];
    }

    public function draw(): void
    {
        $this->drawn = microtime(true);
        $app = App::$current;
        if ($this->timer === 0 && $app !== null) {
            $this->timer = $app->every(50, function () use ($app) {
                if (microtime(true) - $this->drawn > 0.3) { // ekrandan olib tashlangan
                    $app->stop($this->timer);
                    $this->timer = 0;
                    return false;
                }
                return true;
            });
        }
        $r = $this->w / 2 - 3;
        $cx = $this->x + $this->w / 2;
        $cy = $this->y + $this->h / 2;
        $phase = (int)(microtime(true) * 10) % 10;
        for ($i = 0; $i < 10; $i++) {
            $a = $i * M_PI / 5;
            $k = (($i - $phase + 10) % 10) / 10;
            __ui_circle($cx + cos($a) * $r, $cy + sin($a) * $r, 2.2 + 1.2 * $k, Theme::mix(Theme::PRIMARY_SOFT, Theme::PRIMARY, $k));
        }
    }
}

final class Image extends Node
{
    private ?\Phpn\Ui\Image $img = null;
    private string $src = '';

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $src = (string)($p['src'] ?? '');
        if ($src !== $this->src) {
            $this->src = $src;
            $this->img = new \Phpn\Ui\Image($src);
        }
        if ($this->img !== null) {
            $this->img->width = (float)($p['width'] ?? 0);
            $this->img->height = (float)($p['height'] ?? 0);
            $this->img->radius = (float)($p['radius'] ?? 0);
            $this->img->fit = (string)($p['fit'] ?? 'cover');
        }
    }

    public function measure(float $maxW): array
    {
        return $this->img ? $this->img->measure($maxW) : [0, 0];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $this->img?->layout($x, $y, $w, $h);
    }

    public function draw(): void { $this->img?->draw(); }
}

/** bo'sh holat: ikonka, sarlavha, izoh */
final class EmptyState extends Node
{
    public function measure(float $maxW): array { return [$maxW, 150]; }

    public function draw(): void
    {
        $cx = $this->x + $this->w / 2;
        $y = $this->y + 14;
        __ui_circle($cx, $y + 30, 30, Theme::PRIMARY_SOFT);
        Icons::draw((string)$this->pv('icon', 'info'), $cx, $y + 30, 28, Theme::PRIMARY);
        $t = (string)$this->pv('title', $this->pv('text', ''));
        $tw = __ui_text_width($t, 16, true);
        __ui_text($cx - $tw / 2, $y + 74, $t, 16, Theme::TEXT, true);
        if (($s = (string)$this->pv('subtitle', '')) !== '') {
            $sw = __ui_text_width($s, 13);
            __ui_text($cx - $sw / 2, $y + 100, $s, 13, Theme::MUTED);
        }
    }
}

// ===================================================================== konteynerlar

/** karta: sirt rangi, yumaloq burchak, chegara; tap — bosilganda */
final class Card extends Flex
{
    protected function vertical(): bool { return !$this->flag('row'); }
    protected function pad(): float { return (float)$this->pv('pad', 14); }

    public function draw(): void
    {
        $r = (float)$this->pv('radius', Host::$cur?->currentTheme()->radius ?? 12);
        $bg = isset($this->p['bg']) ? color($this->p['bg']) : (isset($this->p['tap']) && $this->hover ? Theme::HOVER : Theme::SURFACE);
        __ui_rect($this->x, $this->y + 1.5, $this->w, $this->h, Theme::mix(Theme::BG, 0x000000, 0.05), $r);
        __ui_rect($this->x, $this->y, $this->w, $this->h, $bg, $r, Theme::BORDER, 1);
        foreach ($this->kids as $k) {
            $k->draw();
        }
    }

    public function event(array $e, App $app): bool
    {
        if (parent::event($e, $app)) {
            return true; // ichidagi tugma/checkbox bosildi — karta emas
        }
        return isset($this->p['tap']) && $this->clicked($e) && $this->fire('tap');
    }
}

/** aylantiriladigan ustun */
final class Scroll extends \Phpn\Ui\Scrollable
{
    public array $p = [];
    public array $kids = [];
    private Column $col;

    public function __construct()
    {
        parent::__construct(0);
        $this->col = new Column();
    }

    public function set(array $p, array $kids): void
    {
        $this->p = $p;
        $this->kids = $kids;
        $this->col->set(['gap' => $p['gap'] ?? 12, 'pad' => $p['pad'] ?? 0], $kids);
        $this->grow = true;
        $this->height = (float)($p['height'] ?? 0);
    }

    public function children(): array { return [$this->col]; }

    public function measure(float $maxW): array
    {
        [$w, $h] = $this->col->measure($maxW);
        return [$w, $this->height ?: min($h, 400.0)];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $this->contentH = $this->col->measure($w - 8)[1];
        $this->offset = max(0.0, min($this->maxOffset(), $this->offset));
        $this->col->layout($x, $y - $this->offset, $w - 8, $this->contentH);
    }

    public function draw(): void
    {
        __ui_clip($this->x, $this->y, $this->w, $this->h);
        $this->col->draw();
        __ui_unclip();
        $this->drawScrollbar();
    }

    protected function childEvent(array $e, App $app): bool
    {
        return $this->col->event($e, $app);
    }
}

/**
 * Virtual ro'yxat: faqat ko'rinib turgan qatorlar quriladi ({list $items as $v} ... {empty} ... {/list}).
 * Qator balandligi birinchi qatordan o'lchanadi (yoki row_height=...).
 */
final class VList extends \Phpn\Ui\Scrollable
{
    public array $p = [];
    public array $kids = [];
    /** @var array<int, Widget> */
    private array $rows = [];
    private float $rowH = 0;
    private ?Column $emptyCol = null;

    public function __construct()
    {
        parent::__construct(0);
    }

    public function set(array $p, array $kids): void
    {
        $this->p = $p;
        $this->kids = $kids; // {empty} bolalari
        $this->grow = !empty($p['grow']) || !isset($p['height']);
        $this->height = (float)($p['height'] ?? 0);
        $this->rows = [];
    }

    private function count(): int { return (int)($this->p['count'] ?? 0); }
    private function gap(): float { return (float)($this->p['gap'] ?? 10); }

    private function row(int $i): Widget
    {
        return $this->rows[$i] ??= ($this->p['builder'])($i);
    }

    public function children(): array { return $this->count() ? array_values($this->rows) : ($this->emptyCol ? [$this->emptyCol] : []); }

    public function measure(float $maxW): array
    {
        if ($this->count() === 0) {
            return [$maxW, $this->height ?: 160];
        }
        $rh = $this->rowH ?: $this->row(0)->measure($maxW - 8)[1];
        return [$maxW, $this->height ?: min(400.0, $this->count() * ($rh + $this->gap()))];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $n = $this->count();
        if ($n === 0) {
            $this->emptyCol ??= new Column();
            $this->emptyCol->set(['align' => 'center', 'justify' => 'center', 'gap' => 8], $this->kids);
            $this->emptyCol->layout($x, $y, $w, $h);
            $this->contentH = 0;
            return;
        }
        $this->rowH = (float)($this->p['row_height'] ?? 0) ?: $this->row(0)->measure($w - 8)[1];
        $step = $this->rowH + $this->gap();
        $this->contentH = $n * $step - $this->gap();
        $this->offset = max(0.0, min($this->maxOffset(), $this->offset));
        $first = max(0, (int)floor($this->offset / $step));
        $last = min($n - 1, (int)floor(($this->offset + $h) / $step));
        $keep = [];
        for ($i = $first; $i <= $last; $i++) {
            $r = $this->row($i);
            $r->layout($x, $y + $i * $step - $this->offset, $w - 8, $this->rowH);
            $keep[$i] = $r;
        }
        $this->rows = $keep;
    }

    public function draw(): void
    {
        if ($this->count() === 0) {
            $this->emptyCol?->draw();
            return;
        }
        __ui_clip($this->x, $this->y, $this->w, $this->h);
        foreach ($this->rows as $r) {
            $r->draw();
        }
        __ui_unclip();
        $this->drawScrollbar();
    }

    protected function childEvent(array $e, App $app): bool
    {
        $changed = false;
        foreach ($this->count() ? $this->rows : ($this->emptyCol ? [$this->emptyCol] : []) as $r) {
            if ($r->event($e, $app)) {
                $changed = true;
            }
        }
        return $changed;
    }
}

/** sahifa sarlavhasi: title, back (orqaga tugmasi), bolalar — o'ngdagi amallar */
final class AppBar extends Node
{
    public function measure(float $maxW): array { return [$maxW, 60]; }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $cx = $x + $w - 10;
        foreach (array_reverse($this->kids) as $k) {
            [$cw, $ch] = $k->measure($w);
            $cx -= $cw;
            $k->layout($cx, $y + ($h - $ch) / 2, $cw, $ch);
            $cx -= 4;
        }
    }

    private function backHit(array $e): bool
    {
        return isset($e['x']) && $e['x'] < $this->x + 52 && $e['y'] >= $this->y && $e['y'] < $this->y + $this->h;
    }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::SURFACE);
        __ui_line($this->x, $this->y + $this->h - 0.5, $this->x + $this->w, $this->y + $this->h - 0.5, Theme::BORDER, 1);
        $tx = $this->x + 18;
        if ($this->flag('back')) {
            if ($this->hover && ($this->hx ?? 99) < 52) {
                __ui_circle($this->x + 28, $this->y + $this->h / 2, 18, Theme::HOVER);
            }
            Icons::draw('back', $this->x + 28, $this->y + $this->h / 2, 22, Theme::TEXT);
            $tx = $this->x + 56;
        }
        $title = (string)$this->pv('title', '');
        $actionsW = 0.0;
        foreach ($this->kids as $k) {
            $actionsW += $k->w + 4;
        }
        $title = self::fit($title, 19, true, $this->w - ($tx - $this->x) - $actionsW - 16);
        __ui_text($tx, $this->y + ($this->h - 19 * 1.25) / 2, $title, 19, Theme::TEXT, true);
        parent::draw();
    }

    public ?float $hx = null;

    public function event(array $e, App $app): bool
    {
        if (isset($e['x'])) {
            $this->hx = $e['x'] - $this->x;
        }
        if ($this->flag('back') && $e['type'] === 'up' && $this->backHit($e)) {
            Host::$cur?->back();
            return true;
        }
        return parent::event($e, $app) || ($e['type'] === 'move' && $this->flag('back'));
    }
}

/** sahifa karkasi: appbar tepada, qolgani to'ldiradi, fab o'ng pastda */
final class Scaffold extends Node
{
    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $this->grow = true;
    }

    public function measure(float $maxW): array { return [$maxW, 0]; }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $top = $y;
        $rest = [];
        foreach ($this->kids as $k) {
            if ($k instanceof AppBar) {
                $k->layout($x, $top, $w, 60);
                $top += 60;
            } elseif ($k instanceof Fab) {
                $k->layout($x + $w - 56 - 20, $y + $h - 56 - 24, 56, 56);
            } else {
                $rest[] = $k;
            }
        }
        // qolganlari ustun bo'lib joylashadi
        $col = View::$building ? null : null;
        $fixed = 0.0;
        $growers = 0;
        $sizes = [];
        foreach ($rest as $i => $k) {
            $sizes[$i] = $k->grow ? 0 : $k->measure($w)[1];
            $k->grow ? $growers++ : $fixed += $sizes[$i];
        }
        $free = max(0.0, $y + $h - $top - $fixed);
        foreach ($rest as $i => $k) {
            $ch = $k->grow ? $free / max(1, $growers) : $sizes[$i];
            $k->layout($x, $top, $w, $ch);
            $top += $ch;
        }
    }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::BG);
        // fab oxirida (ustida) chiziladi
        foreach ($this->kids as $k) {
            if (!($k instanceof Fab) && !($k instanceof AppBar)) {
                $k->draw();
            }
        }
        foreach ($this->kids as $k) {
            if ($k instanceof AppBar || $k instanceof Fab) {
                $k->draw();
            }
        }
    }

    public function event(array $e, App $app): bool
    {
        // ustidagi (fab, appbar) avval
        foreach ($this->kids as $k) {
            if (($k instanceof Fab || $k instanceof AppBar) && $k->event($e, $app)) {
                if ($e['type'] !== 'move') {
                    return true;
                }
            }
        }
        $changed = false;
        foreach ($this->kids as $k) {
            if (!($k instanceof Fab) && !($k instanceof AppBar) && $k->event($e, $app)) {
                $changed = true;
            }
        }
        return $changed || $e['type'] === 'move';
    }
}
