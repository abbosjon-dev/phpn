<?php
// phpn View — the declarative UI layer (.tpl components are compiled down to this).
// Like Flutter: after every event the screen is rebuilt from state; widgets and components
// are reused by key (their position in the template), so focus, scrolling and
// animations are preserved. Lower layer: Phpn\Ui (Theme, App, __ui_* primitives).

namespace Phpn\View;

use Phpn\Ui\App;
use Phpn\Ui\Bidi;
use Phpn\Ui\Dir;
use Phpn\Ui\Theme;
use Phpn\Ui\Widget;

// ===================================================================== registry

/** Component/widget instances by key: if found in the previous frame, they are reused */
final class View
{
    /** @var array<string, \Closure> page registry: 'pages/Home' => fn (array $params, string $key): Widget (filled by bootstrap) */
    public static array $pages = [];
    /** @var array<string, object> */
    public static array $prev = [];
    /** @var array<string, object> */
    public static array $next = [];
    /** @var array<string, array{0: string, 1: mixed, 2: ?\Throwable, 3: ?\Closure}> await states */
    public static array $awaits = [];
    public static array $awaitsNext = [];
    public static bool $building = false;

    public static function begin(): void
    {
        self::$next = [];
        self::$awaitsNext = [];
        self::$building = true;
    }

    /** keys of pages on the stack (not visible): their state is preserved */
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

    /** list item key: its id if present (so state stays on the right row on insert/delete), otherwise the index */
    public static function keyOf(mixed $item, int|string $index): string
    {
        if (is_array($item) && isset($item['id'])) {
            return '#' . $item['id'];
        }
        if (is_object($item) && isset($item->id)) {
            return '#' . $item->id;
        }
        return (string)$index;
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

    /** widget: type — class name, p — properties, kids — children */
    public static function w(string $cls, string $key, array $p, array $kids = []): Widget
    {
        $w = self::inst($cls, $key);
        $w->set($p, $kids);
        $w->tag = Style::TAGS[$cls] ?? '';
        $w->inl = $w->currentProps();
        return $w;
    }

    /** {await}: [state, value, error] — 'loading' | 'done' | 'error' */
    public static function await(string $key, \Closure $task): array
    {
        $a = self::$awaits[$key] ?? ['loading', null, null, $task];
        self::$awaitsNext[$key] = $a;
        if ($a[0] === 'loading') {
            Host::$cur?->queue($key);
        }
        return $a;
    }

    /** run the next pending await task */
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

    /** restart an {await} (e.g. a "Retry" button) */
    public static function reload(string $prefix = ''): void
    {
        foreach (self::$awaits as $k => $a) {
            if ($prefix === '' || str_starts_with($k, $prefix)) {
                self::$awaits[$k] = ['loading', null, null, $a[3]];
            }
        }
    }
}

/** Base of .tpl components. The compiler generates a subclass from props/state/use/script. */
abstract class Component
{
    public string $__key = '';
    public array $__slot = [];
    public bool $__mounted = false;

    /** on first display: initial {state} values, {use} stores */
    public function __mount(): void {}

    abstract public function __build(): Widget;

    public function __render(): Widget
    {
        if (!$this->__mounted) {
            $this->__mounted = true;
            $this->__mount();
            if (Dev::$restore) {
                Dev::component($this);
            }
        }
        return $this->__build();
    }

    public static function __child(string $cls, string $key): Component
    {
        $c = View::inst($cls, $key);
        $c->__key = $key;
        return $c;
    }

    /** several widgets (e.g. a slot or root) — a single one is returned as is, otherwise wrapped in a column */
    public static function __one(array $kids, string $key): Widget
    {
        if (count($kids) === 1) {
            return $kids[0];
        }
        $w = View::w(Column::class, $key . '#root', ['gap' => 0], $kids);
        $w->tag = ''; // not a template element: selectors do not see it
        return $w;
    }
}

// ===================================================================== hot reload

/**
 * phpn dev: app state is written to the PHPN_DEV_STATE file and restored after a rebuild —
 * open pages, dark mode, public store properties, component {state} and forms.
 */
final class Dev
{
    public static ?string $file = null;
    public static array $restore = [];
    private static string $last = '';
    private static float $next = 0;

    public static function init(): void
    {
        $f = getenv('PHPN_DEV_STATE');
        if ($f === false || $f === '') {
            return;
        }
        self::$file = $f;
        if (is_file($f)) {
            $j = json_decode((string)file_get_contents($f), true);
            self::$restore = is_array($j) ? $j : [];
        }
    }

    /** value without objects (a form — as its values) */
    public static function plain(mixed $v, int $depth = 0): mixed
    {
        if ($v instanceof Form) {
            return ['__form' => $v->values];
        }
        if (is_object($v) || $v instanceof \Closure || $depth > 8) {
            return null;
        }
        if (is_array($v)) {
            $o = [];
            foreach ($v as $k => $x) {
                if (is_object($x) && !($x instanceof Form)) {
                    return null; // array of objects (models) — not saved
                }
                $o[$k] = self::plain($x, $depth + 1);
            }
            return $o;
        }
        return $v;
    }

    public static function props(object $o): array
    {
        $out = [];
        foreach ($o as $k => $v) {
            if (str_starts_with((string)$k, '__') || (is_object($v) && !($v instanceof Form))) {
                continue;
            }
            $p = self::plain($v);
            if ($p !== null || $v === null) {
                $out[$k] = $p;
            }
        }
        return $out;
    }

    public static function apply(object $o, array $vals): void
    {
        foreach ($vals as $k => $v) {
            if (!property_exists($o, $k)) {
                continue;
            }
            try {
                if (is_array($v) && isset($v['__form']) && $o->$k instanceof Form) {
                    $o->$k->values = (array)$v['__form'];
                } else {
                    $o->$k = $v;
                }
            } catch (\Throwable $e) {
                // property whose type changed — skipped
            }
        }
    }

    /** when a component is built for the first time */
    public static function component(Component $c): void
    {
        $s = self::$restore['comps'][$c->__key] ?? null;
        if ($s !== null && $s['cls'] === get_class($c)) {
            self::apply($c, $s['v']);
        }
        unset(self::$restore['comps'][$c->__key]); // only once
    }

    public static function store(object $s): void
    {
        if (isset(self::$restore['stores'][get_class($s)])) {
            self::apply($s, self::$restore['stores'][get_class($s)]);
        }
    }

    /** $force: also within 0.3 s of the last write (the program is about to end — e.g. replaced by a new build) */
    public static function dump(Host $h, array $stores, bool $force = false): void
    {
        if (self::$file === null || (!$force && microtime(true) < self::$next)) {
            return;
        }
        self::$next = microtime(true) + 0.3;
        $comps = [];
        foreach (View::$prev as $k => $o) {
            if ($o instanceof Component) {
                $comps[$k] = ['cls' => get_class($o), 'v' => self::props($o)];
            }
        }
        $st = [];
        foreach ($stores as $k => $s) {
            if ($k === get_class($s)) {
                $st[$k] = self::props($s);
            }
        }
        $j = (string)json_encode([
            'stack' => array_map(fn ($e) => $e[0], $h->stack),
            'dark' => $h->dark,
            'locale' => $h->locale,
            'stores' => $st,
            'comps' => $comps,
        ], JSON_UNESCAPED_UNICODE);
        if ($j !== self::$last) {
            self::$last = $j;
            @file_put_contents(self::$file, $j);
        }
    }
}

// ===================================================================== form

/**
 * Form state: values, rules, errors. {state $f = form(text: 'required|max:200')}
 * Widgets: {input form=$f name=text label="Text"} — value, binding and error are automatic.
 * Submit: click={$f->submit(fn ($d) => $ts->add($d))}
 */
final class Form
{
    public array $values = [];
    public array $errors = [];
    private array $touched = [];
    public bool $submitted = false;

    public function __construct(public array $rules = [], array $initial = [])
    {
        $this->values = $initial;
    }

    public function __get(string $name): mixed
    {
        return $this->values[$name] ?? '';
    }

    public function get(string $name): mixed
    {
        return $this->values[$name] ?? null;
    }

    public function set(string $name, mixed $v): void
    {
        $this->values[$name] = $v;
        if (isset($this->touched[$name]) || $this->submitted) {
            $this->check($name);
        }
    }

    /** field was left (blurred) — its error is shown from now on */
    public function touch(string $name): void
    {
        $this->touched[$name] = true;
        $this->check($name);
    }

    private function check(string $name): void
    {
        if (!isset($this->rules[$name])) {
            return;
        }
        [, $err] = validate_rules($this->values, [$name => $this->rules[$name]]);
        if (isset($err[$name])) {
            $this->errors[$name] = $err[$name];
        } else {
            unset($this->errors[$name]);
        }
    }

    public function error(string $name): ?string
    {
        return $this->errors[$name] ?? null;
    }

    /** validate everything (errors are shown) */
    public function valid(): bool
    {
        $this->submitted = true;
        [, $this->errors] = validate_rules($this->values, $this->rules);
        return !$this->errors;
    }

    /** cleaned (type-cast) values */
    public function data(): array
    {
        return validate_rules($this->values, $this->rules)[0] + $this->values;
    }

    /** validates; if valid, calls $fn(data) and clears the form (not cleared if $fn returns false) */
    public function submit(\Closure $fn, bool $reset = true): bool
    {
        if (!$this->valid()) {
            return false;
        }
        if ($fn($this->data()) !== false && $reset) {
            $this->reset();
        }
        return true;
    }

    /** errors from a server 422 response: $f->serverErrors($response['fields']) */
    public function serverErrors(array $errors): void
    {
        $this->submitted = true;
        $this->errors = $errors + $this->errors;
    }

    public function reset(array $values = []): void
    {
        $this->values = $values;
        $this->errors = [];
        $this->touched = [];
        $this->submitted = false;
    }

    public function dirty(): bool
    {
        return $this->values !== [];
    }

    /** initial values: form(...)->fill(['date' => '2026-05-10']) */
    public function fill(array $values): Form
    {
        $this->values = $values + $this->values;
        return $this;
    }
}

// ===================================================================== theme

/** App theme: a few base colors are given, the rest (hover, soft background...) are derived */
final class ThemeData
{
    /** @var array<string, int> custom color tokens: name => palette index (16 ...) */
    public static array $names = [];
    /** @var array<string, array{0: int, 1: ?int}> default light and dark values of custom tokens (styles.php '@tokens') */
    public static array $defaults = [];
    const BUILTIN = ['bg', 'surface', 'text', 'muted', 'border', 'primary', 'danger', 'success', 'on_primary'];

    /** a custom color token (also usable as color=name, bg-name ...): its palette slot and default values */
    public static function token(string $name, mixed $light, mixed $dark = null): void
    {
        self::$names[$name] ??= 16 + count(self::$names);
        self::$defaults[$name] = [color($light), $dark !== null ? color($dark) : null];
    }

    /** dark value of a custom color that has none: pale tints become tinted dark surfaces, other colors get a little lighter */
    private static function darken(int $c): int
    {
        return self::luminance($c) > 0.6 ? Theme::mix(0x161B2E, $c, 0.18) : Theme::mix($c, 0xFFFFFF, 0.22);
    }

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
        foreach (self::$defaults as $name => [$light, $darkC]) {
            $this->c[$name] = $dark ? ($darkC ?? self::darken($light)) : $light;
        }
        $this->apply($v);
        if (!isset($v['on_primary'])) {
            $this->c['on_primary'] = self::onColor($this->c['primary']);
        }
    }

    /** relative luminance (WCAG) of 0xRRGGBB */
    private static function luminance(int $c): float
    {
        $l = 0.0;
        foreach ([[16, 0.2126], [8, 0.7152], [0, 0.0722]] as [$sh, $k]) {
            $v = (($c >> $sh) & 255) / 255;
            $l += $k * ($v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4);
        }
        return $l;
    }

    /** text color on a filled background: white, or near-black when that reads better (light primaries, dark mode) */
    public static function onColor(int $bg): int
    {
        $l = self::luminance($bg);
        return (1.05 / ($l + 0.05)) >= ($l + 0.05) / (self::luminance(0x111827) + 0.05) ? 0xFFFFFF : 0x111827;
    }

    private const ALIASES = ['background' => 'bg'];

    private function apply(array $v): void
    {
        foreach ($v as $k => $val) {
            $k = self::ALIASES[$k] ?? $k;
            if ($k === 'radius') {
                $this->radius = (float)$val;
            } elseif ($k === 'font') {
                $this->font = (string)$val;
            } else {
                if (!in_array($k, self::BUILTIN, true) && !isset(self::$names[$k])) {
                    self::$names[$k] = 16 + count(self::$names); // a custom token: Theme(brand: '#0EA5E9')
                }
                $this->c[$k] = color($val);
            }
        }
    }

    /** a copy with some colors changed: Theme()->with(bg: '#000') */
    public function with(...$v): ThemeData
    {
        $t = clone $this;
        $t->apply($v);
        return $t;
    }

    /** dark variant of this theme: primary color is kept (slightly brighter), background and text come from the dark palette */
    public function darkVariant(): ThemeData
    {
        $t = new ThemeData([], true);
        $t->c['primary'] = Theme::mix($this->c['primary'], 0xFFFFFF, 0.22);
        $t->c['on_primary'] = self::onColor($t->c['primary']);
        foreach (self::$names as $name => $i) {
            if (isset($this->c[$name]) && !isset(self::$defaults[$name][1])) {
                $t->c[$name] = self::darken($this->c[$name]);
            }
        }
        $t->radius = $this->radius;
        $t->font = $this->font;
        return $t;
    }

    public function isDark(): bool
    {
        $bg = $this->c['bg'];
        return (0.299 * (($bg >> 16) & 255) + 0.587 * (($bg >> 8) & 255) + 0.114 * ($bg & 255)) < 128;
    }

    /** in Phpn\Ui palette order (16 colors) */
    public function palette(): array
    {
        $c = $this->c;
        $dark = $this->isDark();
        $mix = fn (int $a, int $b, float $t) => Theme::mix($a, $b, $t);
        $out = [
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
        foreach (self::$names as $name => $i) {
            $out[$i] = $c[$name] ?? 0xFF00FF;
        }
        return $out;
    }
}

/** '#RRGGBB', '#RGB', 0xRRGGBB or a theme color name ('primary', 'muted', 'danger'...) -> color */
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
        'primary' => Theme::PRIMARY,
        'muted' => Theme::MUTED,
        'danger' => Theme::DANGER,
        'success' => Theme::SUCCESS,
        'surface' => Theme::SURFACE,
        'bg', 'background' => Theme::BG,
        'border' => Theme::BORDER,
        'primary_hover' => Theme::PRIMARY_HOVER,
        'primary_soft' => Theme::PRIMARY_SOFT,
        'on_primary' => Theme::ON_PRIMARY,
        'hover' => Theme::HOVER,
        'danger_soft' => Theme::DANGER_SOFT,
        'danger_border' => Theme::DANGER_BORDER,
        'placeholder' => Theme::PLACEHOLDER,
        'scrollbar' => Theme::SCROLLBAR,
        'white' => 0xFFFFFF,
        'black' => 0x000000,
        'transparent' => -1,
        default => isset(ThemeData::$names[$s]) ? -100 - ThemeData::$names[$s] : Theme::TEXT,
    };
}

// ===================================================================== app

/** App: routes, navigation stack, stores, theme, toasts. Exposed to users as Phpn\App. */
class Host
{
    public static ?Host $cur = null;
    public App $ui;
    /** @var list<array{0: string, 1: list<string>, 2: \Closure}> */
    private array $routes = [];
    /** @var list<array{0: string, 1: array, 2: int}> [path, params, route] */
    public array $stack = [];
    /** @var array<string, object> */
    private array $stores = [];
    public bool $dark = false;
    private ?bool $appliedDark = null;
    /** @var list<array{0: string, 1: float}> */
    public array $toasts = [];
    /** @var array<string, true> */
    private array $tasks = [];
    private string $syncedLocale = '';
    /** navigation animation: 1 — forward, -1 — back (used by Root) */
    public int $pending = 0;
    /** @var array<string, list<array{0: string, 1: array, 2: int}>> page stacks of the other bottom_nav tabs, by their first path */
    public array $tabStacks = [];

    public function __construct(
        public string $title = 'phpn',
        public int $width = 420,
        public int $height = 760,
        public ?ThemeData $theme = null,
        public ?ThemeData $darkTheme = null,
        public string $version = '1.0',
        public string $locale = 'en',
        /** page transition: slide | fade | none */
        public string $transition = 'slide',
        /** layout direction: ltr | rtl | auto (right to left for ar, he, fa, ur ... locales) */
        public string $dir = 'auto',
    ) {
        self::$cur = $this;
        \Phpn\I18n::$locale = $this->syncedLocale = $locale;
        Dev::init();
        $this->theme ??= new ThemeData();
        $this->darkTheme ??= $this->theme->darkVariant();
        $this->ui = new App($title, $width, $height);
        $this->ui->onBack = function (): bool {
            // Android "back" / window close: go to the previous page first
            if (($o = Root::top()) !== null) {
                $o->dismiss();
                $this->ui->invalidate();
                return false;
            }
            if (count($this->stack) > 1) {
                $this->back();
                return false;
            }
            return true;
        };
    }

    /** files dropped on the window from the OS, where no node has files={...}: fn (array $paths, array $event) */
    public ?\Closure $onFiles = null;

    /** $app->onDrop(fn (array $paths) => ...) — files dragged from the OS (file manager, desktop) onto the window */
    public function onDrop(\Closure $fn): void
    {
        $this->onFiles = $fn;
    }

    /** the window is laid out right to left (dir=rtl, or dir=auto and a right-to-left locale) */
    public function isRtl(): bool
    {
        return $this->dir === 'rtl' || ($this->dir === 'auto' && Dir::isRtlLocale($this->locale));
    }

    public function provide(object $store): void
    {
        $this->stores[get_class($store)] = $store;
        $this->stores[strtolower(get_class($store))] = $store;
        if (Dev::$restore) {
            Dev::store($store);
        }
    }

    public function store(string $cls): object
    {
        $s = $this->stores[$cls] ?? $this->stores[strtolower($cls)] ?? null;
        if ($s === null) {
            throw new \RuntimeException("Store not found: $cls — add \$app->provide(new $cls()) in main.php");
        }
        return $s;
    }

    /**
     * $app->route('/task/{id}', 'pages/Detail') — views/pages/Detail.tpl, {id} -> $id in props
     * or $build(array $params, string $key): Widget
     */
    public function route(string $pattern, \Closure|string $build): void
    {
        if (is_string($build)) {
            $name = $build;
            if (!isset(View::$pages[$name])) {
                throw new \RuntimeException("Page not found: $name (does views/$name.tpl exist?)");
            }
            $build = View::$pages[$name];
        }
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
                if ($this->stack) {
                    $this->pending = 1;
                }
                $this->stack[] = [$path, $params, $i];
                $this->ui->invalidate();
                return;
            }
        }
        $this->toast("Page not found: $path");
    }

    public function back(): void
    {
        if (count($this->stack) > 1) {
            array_pop($this->stack);
            $this->pending = -1;
            $this->ui->invalidate();
        }
    }

    /**
     * switch to a tab of a bottom_nav (nav_item to="/path"): every tab keeps its own page stack and the
     * state of its pages; tapping the current tab again returns to its first page
     */
    public function tab(string $path): void
    {
        $root = $this->stack[0][0] ?? null;
        if ($root === $path) {
            if (count($this->stack) > 1) {
                $this->stack = [$this->stack[0]];
                $this->pending = -1;
                $this->ui->invalidate();
            }
            return;
        }
        if ($root !== null) {
            $this->tabStacks[$root] = $this->stack;
        }
        $saved = $this->tabStacks[$path] ?? null;
        unset($this->tabStacks[$path]);
        if ($saved) {
            $this->stack = $saved;
        } else {
            $this->stack = [];
            $this->go($path);
        }
        $this->pending = 0; // tabs switch instantly, without a page transition
        $this->ui->invalidate();
    }

    /** replace the current page (cannot go back) */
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
        $this->toasts = [[$msg, __ui_now() + $seconds]]; // the new one replaces the old one
        $this->ui->invalidate();
    }

    public function queue(string $awaitKey): void
    {
        $this->tasks[$awaitKey] = true;
    }

    /** after a frame: await tasks and expired toasts; true — needs a redraw */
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
        Dev::dump($this, $this->stores);
        if (Hold::tick()) { // background tasks (\PhpnLoop) are run by Ui::tick()
            $changed = true;
        }
        if (Root::tickPress()) { // a long press with a finger opens the context menu
            $changed = true;
        }
        $now = __ui_now();
        $n = count($this->toasts);
        $this->toasts = array_values(array_filter($this->toasts, fn ($t) => $t[1] > $now));
        return $changed || $n !== count($this->toasts);
    }

    public function applyTheme(): void
    {
        // language: $app->locale (bind) or locale('en') — whichever has changed
        if (\Phpn\I18n::$locale !== $this->syncedLocale) {
            $this->locale = \Phpn\I18n::$locale;
        }
        \Phpn\I18n::$locale = $this->syncedLocale = $this->locale;
        $this->ui->rtl = $this->isRtl();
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
            return View::w(Center::class, 'empty', [], [View::w(Text::class, 'empty.t', ['text' => 'No routes', 'muted' => true])]);
        }
        $top = count($this->stack) - 1;
        View::$keep = [];
        for ($d = 0; $d < $top; $d++) {
            View::$keep[] = 'p' . $d . ':' . $this->stack[$d][0];
        }
        foreach ($this->tabStacks as $st) { // pages of the other tabs keep their state too
            foreach ($st as $d => $pg) {
                View::$keep[] = 'p' . $d . ':' . $pg[0];
            }
        }
        [$path, $params, $i] = $this->stack[$top];
        return ($this->routes[$i][2])($params, 'p' . $top . ':' . $path);
    }

    public function run(string $start = '/'): void
    {
        if (!$this->stack && !empty(Dev::$restore['stack'])) {
            // hot reload: stack of previous pages
            foreach (Dev::$restore['stack'] as $p) {
                $this->go((string)$p);
            }
            $this->pending = 0;
            $this->dark = (bool)(Dev::$restore['dark'] ?? false);
            if (isset(Dev::$restore['locale'])) {
                $this->locale = (string)Dev::$restore['locale'];
            }
        }
        if (!$this->stack) {
            $this->go($start);
        }
        $this->applyTheme();
        $this->ui->every(16, fn () => $this->tick());
        $this->ui->bg = Theme::BG;
        App::$dumpers['styles'] = fn (Widget $root): string => Style::dump($root);
        $this->ui->run(new Root($this));
        Dev::dump($this, $this->stores, true);
    }
}

/** Root: rebuilds the current page every frame, draws toasts */
final class Root extends Widget
{
    private ?Widget $page = null;
    /** old page during a transition (not rebuilt in subsequent frames) */
    private ?Widget $old = null;
    private int $dir = 0;
    private float $t = 1.0;
    private int $anim = 0;
    /** open overlays (dialog, sheet, dropdown) — drawn above the page */
    public static array $overlays = [];
    /** keyboard focus (Tab / Shift+Tab) on a button-like widget (text fields keep their own "focused") */
    public static ?Node $focus = null;
    /** last pointer position (cursor shape inside overlays) */
    private ?array $pointer = null;
    /** the open context menu (right click, long press): drawn above everything */
    public static ?ContextMenu $context = null;
    /** a finger held down (long press -> context menu): [x, y, time, scrolls] */
    private static ?array $press = null;
    /** the release of a long press that opened a menu is not a tap */
    private static bool $swallowUp = false;
    private static ?Root $cur = null;
    /** phones and tablets: a long press is how a context menu opens */
    private static ?bool $mobile = null;

    public function __construct(private Host $host)
    {
        self::$cur = $this;
    }

    public function measure(float $maxW): array { return [$maxW, 0]; }

    public function children(): array
    {
        $c = self::$overlays;
        return $c ?: ($this->page ? [$this->page] : []);
    }

    /** the page and the open overlays above it ("dump styles") */
    public function layers(): array
    {
        return array_merge($this->page ? [$this->page] : [], self::$overlays);
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $this->host->applyTheme();
        Dir::$rtl = $this->rtl = $this->host->isRtl();
        if ($this->host->pending !== 0 && $this->page !== null && $this->host->transition !== 'none') {
            // new transition: the current tree becomes the "old page"
            $this->old = $this->page;
            $this->dir = $this->host->pending;
            $this->t = 0.0;
            $this->host->ui->stop($this->anim);
            $this->anim = $this->host->ui->animate(300, function (float $t) {
                $this->t = $t;
            }, 'out', function () {
                $this->old = null;
                $this->t = 1.0;
            });
        }
        $this->host->pending = 0;
        View::begin();
        self::$overlays = [];
        $this->page = $this->host->build();
        // styles (styles.php, utility classes, inherited text properties) before anything is measured
        Style::run($this->page, self::$context !== null ? array_merge(self::$overlays, [self::$context]) : self::$overlays, $w, $this->host->dark);
        $slide = $this->old !== null && $this->host->transition === 'slide';
        $off = $slide ? ($this->dir > 0 ? $w * (1 - $this->t) : -$w * 0.3 * (1 - $this->t)) : 0;
        $this->page->layout($x + $off, $y, $w, $h);
        // menu/calendar (nested popup) — laid out after its own dialog/sheet and drawn above it
        $base = [];
        $pops = [];
        foreach (self::$overlays as $o) {
            $o instanceof Menu || $o instanceof Calendar ? $pops[] = $o : $base[] = $o;
        }
        self::$overlays = array_merge($base, $pops);
        if (self::$context !== null) {
            self::$overlays[] = self::$context;
        }
        foreach (self::$overlays as $o) {
            $o->olayout($x, $y, $w, $h);
        }
        View::end();
        if ($this->old !== null) {
            $ooff = $slide ? ($this->dir > 0 ? -$w * 0.3 * $this->t : $w * $this->t) : 0;
            $this->old->layout($x + $ooff, $y, $w, $h);
        }
    }

    public function draw(): void
    {
        \Phpn\Ui\PlatformViews::$covered = self::top() !== null;
        if ($this->old !== null) {
            // page on top: forward — the new one, back — the old one
            [$below, $above, $k] = $this->dir > 0 ? [$this->old, $this->page, $this->t] : [$this->page, $this->old, 1 - $this->t];
            __ui_clip($this->x, $this->y, $this->w, $this->h);
            $below->draw();
            if ($this->host->transition === 'fade') {
                __ui_opacity($k);
                $above->draw();
                __ui_opacity(1);
            } else {
                __ui_rect($this->x, $this->y, $this->w, $this->h, self::argb(0x000000, 0.22 * $k));
                for ($i = 1; $i <= 6; $i++) { // edge shadow
                    __ui_rect($above->x - $i * 2, $this->y, 2, $this->h, self::argb(0x000000, 0.05 * (7 - $i) / 6 * $k));
                }
                $above->draw();
            }
            __ui_unclip();
        } else {
            $this->page?->draw();
        }
        // platform views (web view, video) under an open overlay are hidden: a native view would cover it
        $top = self::top();
        $above = $top === null;
        foreach (self::$overlays as $o) {
            if ($o === $top) {
                $above = true; // the top overlay and those closing above it are not covered
            }
            \Phpn\Ui\PlatformViews::$covered = !$above;
            $o->odraw();
        }
        \Phpn\Ui\PlatformViews::$covered = false;
        Drag::draw();
        if (($f = self::$focus) !== null) {
            if (in_array($f, $this->focusables(), true)) {
                // keyboard focus ring (Tab)
                __ui_rect($f->x - 3, $f->y - 3, $f->w + 6, $f->h + 6, -1, min(($f->h + 6) / 2, 13), Theme::PRIMARY, 2);
            } else {
                self::$focus = null; // gone from the screen
            }
        }
        $bottom = $this->y + $this->h - 50;
        foreach (array_reverse($this->host->toasts) as [$msg]) {
            // long messages wrap so the toast never gets wider than the screen
            $maxText = max(80, $this->w - 32 - 32);
            $lines = [];
            $line = '';
            foreach (explode(' ', $msg) as $word) {
                $try = $line === '' ? $word : "$line $word";
                if ($line !== '' && Bidi::width($try, 14) > $maxText) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $lines[] = $line;
            $textW = 0;
            foreach ($lines as $l) {
                $textW = max($textW, min($maxText, Bidi::width($l, 14)));
            }
            $tw = $textW + 32;
            $th = 20 * count($lines) + 20;
            $tx = $this->x + ($this->w - $tw) / 2;
            $y = $bottom - $th;
            __ui_rect($tx, $y, $tw, $th, Theme::isDarkColor() ? 0xE5E7EB : 0x1F2937, min(20, $th / 2));
            foreach ($lines as $i => $l) {
                Bidi::text($tx + 16, $y + 11 + 20 * $i, $l, 14, Theme::isDarkColor() ? 0x111827 : 0xFFFFFF);
            }
            $bottom = $y - 8;
        }
    }

    /** topmost overlay that is open (not animating out) */
    public static function top(): ?Overlay
    {
        for ($i = count(self::$overlays) - 1; $i >= 0; $i--) {
            if (!self::$overlays[$i]->closing) {
                return self::$overlays[$i];
            }
        }
        return null;
    }

    /** color + opacity (0..1) -> 0xAARRGGBB */
    public static function argb(int $rgb, float $a): int
    {
        $al = max(1, min(255, (int)round($a * 255)));
        return ($al << 24) | ($rgb & 0xFFFFFF);
    }

    /** Tab order: text fields, buttons, checkboxes, toggles, pickers of the top overlay (or the page), in tree order */
    private function focusables(): array
    {
        $o = self::top();
        $out = [];
        self::collect($o !== null ? $o->kids : ($this->page !== null ? [$this->page] : []), $out);
        return $out;
    }

    private static function collect(array $ws, array &$out): void
    {
        foreach ($ws as $w) {
            if ($w instanceof Overlay) {
                continue; // a separate layer
            }
            if ($w instanceof TextField || $w instanceof Button || $w instanceof IconButton || $w instanceof Fab
                || $w instanceof Checkbox || $w instanceof Toggle || $w instanceof Field) {
                if (empty($w->p['disabled']) && $w->w > 0) {
                    $out[] = $w;
                }
                continue;
            }
            self::collect($w->children(), $out);
        }
    }

    /** Tab / Shift+Tab: the next / previous focusable widget */
    private function tab(bool $back): bool
    {
        $list = $this->focusables();
        if ($list === []) {
            return false;
        }
        $cur = -1;
        foreach ($list as $i => $w) {
            if ($w === self::$focus || ($w instanceof TextField && $w->focused)) {
                $cur = $i;
                break;
            }
        }
        $n = count($list);
        $next = $cur < 0 ? ($back ? $n - 1 : 0) : ($cur + ($back ? -1 : 1) + $n) % $n;
        if ($cur >= 0 && $list[$cur] instanceof TextField) {
            $list[$cur]->focus(false);
        }
        $t = $list[$next];
        if ($t instanceof TextField) {
            self::$focus = null;
            $t->focus(true);
        } else {
            self::$focus = $t;
        }
        return true;
    }

    public function cursor(): string
    {
        $o = self::top();
        return $o !== null && $this->pointer !== null ? self::cursorIn($o->kids, $this->pointer[0], $this->pointer[1]) : '';
    }

    private static function cursorIn(array $ws, float $x, float $y): string
    {
        foreach ($ws as $w) {
            if (!$w instanceof Overlay && $w->contains($x, $y)) {
                $c = self::cursorIn($w->children(), $x, $y);
                if (($c !== '' ? $c : $w->cursor()) !== '') {
                    return $c !== '' ? $c : $w->cursor();
                }
            }
        }
        return '';
    }

    /** accessibility: the page, or only the open overlays (they are modal) */
    public function a11yChildren(): array
    {
        return self::$overlays ?: ($this->page ? [$this->page] : []);
    }

    /** widgets that receive pointer events now: the top overlay's content, or the page */
    private function layer(): array
    {
        $o = self::top();
        if ($o !== null) {
            return $o instanceof ContextMenu ? [] : $o->content();
        }
        return $this->page !== null ? [$this->page] : [];
    }

    /** the deepest widget under (x, y) that $ok accepts (of siblings, the one drawn later wins) */
    public static function deepest(array $ws, float $x, float $y, \Closure $ok): ?Widget
    {
        for ($i = count($ws) - 1; $i >= 0; $i--) {
            $w = $ws[$i];
            if ($w instanceof Overlay || !$w->contains($x, $y)) {
                continue;
            }
            $d = self::deepest($w->children(), $x, $y, $ok);
            if ($d !== null) {
                return $d;
            }
            if ($ok($w)) {
                return $w;
            }
        }
        return null;
    }

    /** a text field (cut / copy / paste menu) or a node with {menu} under the point */
    private function menuTarget(float $x, float $y): ?Widget
    {
        return self::deepest($this->layer(), $x, $y, fn (Widget $w) => ($w instanceof TextField && !$w->flag('disabled'))
            || ($w instanceof Node && !empty($w->p['menu'])));
    }

    /** opens the context menu of what is under (x, y); false: nothing there has one */
    private function openContext(float $x, float $y, bool $touch): bool
    {
        $t = $this->menuTarget($x, $y);
        if ($t === null) {
            return false;
        }
        if ($t instanceof TextField) {
            $t->contextAt($x, $y, $touch);
            $items = $t->editItems();
        } else {
            $items = array_values(array_filter((array)$t->p['menu'], fn ($i) => $i instanceof Widget));
        }
        if ($items === []) {
            return false;
        }
        self::$context = new ContextMenu($items, $x, $y);
        Host::$cur?->ui->invalidate();
        return true;
    }

    private static function mobile(): bool
    {
        if (self::$mobile === null) {
            $p = __phpn_platform();
            self::$mobile = str_starts_with($p, 'android') || str_starts_with($p, 'ios');
        }
        return self::$mobile;
    }

    /** called every frame: a finger held still for 0.5 s on a text field or a {menu} node opens its menu */
    public static function tickPress(): bool
    {
        $p = self::$press;
        if ($p === null || self::$cur === null) {
            return false;
        }
        if ($p[3] !== \Phpn\Ui\Gesture::$scrolls || \Phpn\Ui\Gesture::$owner !== null || Drag::$source !== null || (Hold::$node !== null)) {
            self::$press = null; // scrolled, swiped, dragged, or the node has its own hold= action
            return false;
        }
        if (__ui_now() - $p[2] < 0.5) {
            return false;
        }
        self::$press = null;
        if (self::$cur->openContext($p[0], $p[1], true)) {
            self::$swallowUp = true;
            return true;
        }
        return false;
    }

    /** files dragged from the OS: dragover (highlight the target), dragleave, drop (paths) */
    private function osDrop(array $e): bool
    {
        $t = $e['type'];
        if ($t === 'dragleave') {
            Drag::$osTarget = null;
            return true;
        }
        $target = isset($e['x']) ? self::deepest($this->layer(), (float)$e['x'], (float)$e['y'], fn (Widget $w) => $w instanceof Node && isset($w->p['files'])) : null;
        if ($t === 'dragover') {
            Drag::$osTarget = $target;
            return true;
        }
        Drag::$osTarget = null;
        $paths = [];
        foreach ((array)($e['paths'] ?? []) as $pth) {
            $paths[] = (string)$pth;
        }
        if ($target instanceof Node) {
            $target->trigger('files', $paths);
        } elseif ($this->host->onFiles !== null) {
            ($this->host->onFiles)($paths, $e);
        }
        return true;
    }

    public function event(array $e, App $app): bool
    {
        if ($this->old !== null && in_array($e['type'], ['down', 'up', 'key'], true)) {
            return false; // clicks are ignored during a transition
        }
        if (isset($e['x']) && $e['type'] === 'move') {
            $this->pointer = [$e['x'], $e['y']];
        }
        $type = $e['type'];
        if ($type === 'drop' || $type === 'dragover' || $type === 'dragleave') {
            return $this->osDrop($e);
        }
        // the :pressed state of styles: where the pointer went down, until it goes up
        $styled = false;
        if ($type === 'down' && (int)($e['button'] ?? 1) === 1) {
            Style::$down = [$e['x'], $e['y']];
            $styled = Style::$pressRules;
        } elseif ($type === 'up' || $type === 'cancel') {
            $styled = Style::$down !== null && Style::$pressRules;
            Style::$down = null;
        }
        if ($styled) {
            $this->host->ui->invalidate();
        }
        // a drag of a draggable node (drag=...) owns the moves and the release
        $d = Drag::event($e, $this->layer());
        if ($d !== null) {
            return $d;
        }
        $button = (int)($e['button'] ?? 1);
        if (($type === 'down' || $type === 'up') && $button !== 1) {
            // right click: the context menu (other buttons do nothing)
            if ($type === 'down' && $button === 3) {
                if (self::$context !== null && !self::$context->inside($e['x'], $e['y'])) {
                    self::$context->dismiss();
                }
                return $this->openContext($e['x'], $e['y'], false) || self::$context !== null;
            }
            return false;
        }
        if ($type === 'down' && self::$context !== null && !self::$context->inside($e['x'], $e['y'])) {
            self::$context->dismiss(); // a click elsewhere closes the menu and goes on to what is there
        }
        if ($type === 'down') {
            self::$swallowUp = false;
            self::$press = !empty($e['touch']) || self::mobile() ? [$e['x'], $e['y'], __ui_now(), \Phpn\Ui\Gesture::$scrolls] : null;
        } elseif ($type === 'move' && self::$press !== null && (abs($e['x'] - self::$press[0]) > 8 || abs($e['y'] - self::$press[1]) > 8)) {
            self::$press = null;
        } elseif ($type === 'up') {
            self::$press = null;
            if (self::$swallowUp) {
                self::$swallowUp = false;
                return true; // the release after a long press that opened a menu
            }
        }
        if ($e['type'] === 'down') {
            self::$focus = null; // the mouse takes over from the keyboard
        } elseif ($e['type'] === 'key') {
            $key = $e['key'] ?? '';
            if ($key === 'Tab') {
                return $this->tab(!empty($e['shift']));
            }
            if (($f = self::$focus) !== null && ($key === 'Enter' || ($e['text'] ?? '') === ' ')) {
                // Enter / Space activates the focused button: a click in its middle
                $c = ['x' => $f->x + $f->w / 2, 'y' => $f->y + $f->h / 2, 'button' => 1];
                $f->event(['type' => 'down'] + $c, $app);
                $f->event(['type' => 'up'] + $c, $app);
                return true;
            }
        }
        if (($o = self::top()) !== null) {
            // modal: only the topmost overlay receives events
            return $o->oevent($e, $app) || $e['type'] === 'move';
        }
        if ($e['type'] === 'key' && ($e['key'] ?? '') === 'Escape' && count($this->host->stack) > 1) {
            $this->host->back();
            return true;
        }
        return $this->page !== null && $this->page->event($e, $app);
    }
}

// ===================================================================== widget base

/** Base of all declarative widgets: properties ($p) and children ($kids) are updated every frame */
abstract class Node extends Widget
{
    public array $p = [];
    /** @var Widget[] */
    public array $kids = [];

    public function set(array $p, array $kids): void
    {
        if (isset($p['form'], $p['name']) && $p['form'] instanceof Form) {
            // form field: value, binding, error and "touched" — taken from the form
            $f = $p['form'];
            $n = (string)$p['name'];
            $p['value'] = $f->get($n) ?? ($p['value'] ?? null);
            $user = $p['bind'] ?? null;
            $p['bind'] = function ($v) use ($f, $n, $user) {
                $f->set($n, $v);
                if ($user !== null) {
                    $user($v);
                }
            };
            $p['blur'] = fn () => $f->touch($n);
            $p['error'] ??= $f->error($n);
        }
        $this->p = $p;
        $this->kids = $kids;
        $this->grow = !empty($p['grow']);
    }

    public function children(): array { return $this->kids; }

    public function currentProps(): ?array { return $this->p; }

    public function restyle(array $p): void
    {
        $this->p = $p;
        if (array_key_exists('grow', $p)) {
            $this->grow = (bool)$p['grow'];
        }
    }

    /** draws a child with its style opacity */
    public static function paintKid(Widget $k): void
    {
        if ($k->sopacity < 1.0) {
            $prev = Style::$opacity;
            Style::$opacity = $prev * max(0.0, $k->sopacity);
            __ui_opacity(Style::$opacity);
            $k->draw();
            Style::$opacity = $prev;
            __ui_opacity($prev);
            return;
        }
        $k->draw();
    }

    /** style box paint: shadow (elevation 0..5), background, border — false when there is nothing to paint */
    protected function drawBox(float $x, float $y, float $w, float $h, float $r, mixed $bg, mixed $border, int $shadow): void
    {
        if ($shadow > 0) {
            for ($i = $shadow; $i >= 1; $i--) {
                $sp = $i * 1.5;
                __ui_rect($x - $sp / 2, $y + $i * 0.8, $w + $sp, $h + $sp / 2, Root::argb(0x000000, 0.035 + 0.012 * (5 - $shadow)), $r + $sp / 2);
            }
        }
        $bw = (float)$this->pv('border_width', 1);
        $bc = -1;
        if ($border !== null && $border !== false && $bw > 0) {
            $bc = isset($this->p['border_color']) ? color($this->p['border_color']) : color($border === true ? 'border' : $border);
        }
        if ($bg !== null || $bc !== -1) {
            __ui_rect($x, $y, $w, $h, $bg !== null ? color($bg) : -1, $r, $bc, $bw);
        }
    }

    /** padding: [top, right, bottom, left] from pad, pad_x / pad_y and pad_top ... pad_left */
    public function padding(float $def): array
    {
        $p = $this->p;
        $b = (float)($p['pad'] ?? $def);
        $x = (float)($p['pad_x'] ?? $b);
        $y = (float)($p['pad_y'] ?? $b);
        return [(float)($p['pad_top'] ?? $y), (float)($p['pad_right'] ?? $x), (float)($p['pad_bottom'] ?? $y), (float)($p['pad_left'] ?? $x)];
    }

    /** mouse cursor: a hand over clickable widgets */
    public function cursor(): string
    {
        if (!empty($this->p['disabled'])) {
            return '';
        }
        return isset($this->p['click']) || $this instanceof Checkbox || $this instanceof Toggle || $this instanceof Field
            || $this instanceof Segmented || $this instanceof Slider || $this instanceof BottomNav ? 'pointer' : '';
    }

    /** error text below a field (input, checkbox, dropdown...) */
    protected function errorH(): float
    {
        return !empty($this->p['error']) ? 20 : 0;
    }

    protected function drawError(): void
    {
        if (!empty($this->p['error'])) {
            Bidi::text($this->x + 2, $this->y + $this->h - 16, (string)$this->p['error'], 12, Theme::DANGER);
        }
    }

    public function pv(string $k, mixed $def = null): mixed
    {
        return $this->p[$k] ?? $def;
    }

    public function flag(string $k): bool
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

    public function a11yFocused(): bool { return Root::$focus === $this; }

    /** dir="rtl" / "ltr" / "auto" on a node: its own direction (Flex and Scaffold pass it on to their children) */
    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        if (isset($this->p['dir'])) {
            $this->rtl = Dir::resolve($this->p['dir'], $this->rtl);
        }
    }

    /** runs a callback attribute from outside the node (drops, context menus, accessibility actions) */
    public function trigger(string $k, mixed ...$args): bool
    {
        return $this->fire($k, ...$args);
    }

    /** accessibility: a node with tap= / click= is a button named by the text inside it (or label=) */
    public function a11y(): ?array
    {
        if (isset($this->p['tap']) || isset($this->p['click'])) {
            return ['role' => 'button', 'label' => isset($this->p['label']) ? (string)$this->p['label'] : null, 'leaf' => true,
                'states' => $this->flag('disabled') ? ['disabled'] : [], 'actions' => ['tap']];
        }
        if (isset($this->p['drop']) || isset($this->p['files'])) {
            return ['role' => 'group', 'label' => isset($this->p['label']) ? (string)$this->p['label'] : null, 'states' => ['droptarget']];
        }
        return null;
    }

    public function draw(): void
    {
        foreach ($this->kids as $k) {
            self::paintKid($k);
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

    // ---- gestures: swipe= (swipe-left action), hold= (long press)
    public float $sw = 0;
    public float $ox = 0;
    public bool $pressing = false;
    private ?array $press = null;
    private bool $swiping = false;
    private int $swAnim = 0;
    private int $pressScrolls = 0;

    public function callHold(): void
    {
        $this->fire('hold');
    }

    /** null — the event is not part of a gesture; bool — handled */
    protected function gesture(array $e, App $app): ?bool
    {
        $sw = isset($this->p['swipe']);
        $hold = isset($this->p['hold']);
        if (!$sw && !$hold) {
            return null;
        }
        $t = $e['type'];
        if ($t === 'down' && !$this->contains($e['x'], $e['y'])) {
            $this->press = null; // a press that a scrolling list took over never got its "up"
            $this->swiping = false;
            return null;
        }
        if ($t === 'move' && $this->press !== null && !$this->swiping && \Phpn\Ui\Gesture::$scrolls !== $this->pressScrolls) {
            $this->press = null; // the list started scrolling: no swipe, no long press
            $this->pressing = false;
            if (Hold::$node === $this) {
                Hold::$node = null;
            }
            return null;
        }
        if ($t === 'down' && $this->contains($e['x'], $e['y'])) {
            $this->press = [$e['x'], $e['y']];
            $this->pressScrolls = \Phpn\Ui\Gesture::$scrolls;
            $this->swiping = false;
            if ($hold) {
                $this->pressing = true;
                Hold::$node = $this;
                Hold::$t0 = __ui_now();
                Hold::$fired = false;
                Hold::$scrolls = \Phpn\Ui\Gesture::$scrolls;
            }
            return null;
        }
        if ($t === 'move' && $this->press !== null) {
            $dx = $e['x'] - $this->press[0];
            $dy = $e['y'] - $this->press[1];
            if ($this->pressing && ($dx * $dx + $dy * $dy) > 64) {
                $this->pressing = false;
                Hold::$node = null;
            }
            if ($sw && !$this->swiping && abs($dx) > 10 && abs($dx) > abs($dy) * 1.5) {
                $this->swiping = true;
                \Phpn\Ui\Gesture::$owner = $this;
                $app->stop($this->swAnim);
            }
            if ($this->swiping) {
                $this->sw = min(0.0, $dx) + max(0.0, $dx) * 0.15; // to the right — with resistance
                return true;
            }
            return null;
        }
        if ($t === 'up' && $this->press !== null) {
            $this->press = null;
            $wasHold = Hold::$node === $this && Hold::$fired;
            if (Hold::$node === $this) {
                Hold::$node = null;
            }
            $this->pressing = false;
            if ($this->swiping) {
                $this->swiping = false;
                \Phpn\Ui\Gesture::$owner = null;
                $from = $this->sw;
                if (-$from > $this->w * 0.35) {
                    $this->swAnim = $app->animate(180, function (float $k) use ($from) {
                        $this->sw = $from + (-$this->w - 20 - $from) * $k;
                    }, 'out', function () {
                        $this->fire('swipe');
                        $this->sw = 0;
                    });
                } else {
                    $this->swAnim = $app->animate(220, function (float $k) use ($from) {
                        $this->sw = $from * (1 - $k);
                    }, 'out');
                }
                return true;
            }
            if ($wasHold) {
                return true; // no "tap" after a long press
            }
        }
        return null;
    }

    /** red background revealed underneath when swiped (icon + label) */
    protected function drawSwipeBg(float $r): void
    {
        if ($this->sw >= -0.5) {
            return;
        }
        $x = $this->ox;
        __ui_rect($x, $this->y, $this->w, $this->h, isset($this->p['swipe_color']) ? color($this->p['swipe_color']) : Theme::DANGER, $r);
        $label = (string)$this->pv('swipe_label', '');
        $ix = $x + $this->w - 34;
        $a = min(1.0, -$this->sw / 60);
        __ui_opacity($a);
        Icons::draw((string)$this->pv('swipe_icon', 'trash'), $ix, $this->y + $this->h / 2 - ($label !== '' ? 8 : 0), 22, 0xFFFFFF);
        if ($label !== '') {
            $lw = Bidi::width($label, 11, true);
            Bidi::text($ix - $lw / 2, $this->y + $this->h / 2 + 8, $label, 11, 0xFFFFFF, true);
        }
        __ui_opacity(1);
    }

    /** fit() for other classes */
    public static function clip(string $s, float $size, float $w, bool $bold = false): string
    {
        return self::fit($s, $size, $bold, $w);
    }

    /** text: truncated with "…" if it does not fit */
    protected static function fit(string $s, float $size, bool $bold, float $w): string
    {
        if ($w <= 0 || Bidi::width($s, $size, $bold) <= $w) {
            return $s;
        }
        $n = mb_strlen($s);
        while ($n > 0 && Bidi::width(mb_substr($s, 0, $n) . '…', $size, $bold) > $w) {
            $n--;
        }
        return mb_substr($s, 0, $n) . '…';
    }
}

/** column or row: gap, pad, align, bg, radius, border */
abstract class Flex extends Node
{
    abstract protected function vertical(): bool;

    protected function gap(): float { return (float)$this->pv('gap', 8); }
    protected function pad(): float { return (float)$this->pv('pad', 0); }

    /** the main axis is vertical: direction=column|row (styles, breakpoints) or the widget's own */
    protected function isVertical(): bool
    {
        $d = $this->p['direction'] ?? null;
        return $d === null ? $this->vertical() : $d === 'column';
    }

    /**
     * a child's size with its style limits (min_/max_width, min_/max_height) and its margins:
     * [w, h, top, right, bottom, left]
     */
    private static function sized(Widget $k, float $avail): array
    {
        $b = $k->sbox;
        if ($b === null) {
            [$w, $h] = $k->measure($avail);
            return [$w, $h, 0.0, 0.0, 0.0, 0.0];
        }
        $inner = min($avail - $b[1] - $b[3], $b[5]);
        [$w, $h] = $k->measure($inner);
        return [min(max($w, $b[4]), $b[5]), min(max($h, $b[6]), $b[7]), $b[0], $b[1], $b[2], $b[3]];
    }

    public function measure(float $maxW): array
    {
        [$pt, $pr, $pb, $pl] = $this->padding($this->pad());
        $gap = $this->gap();
        $vert = $this->isVertical();
        $w = 0.0;
        $h = 0.0;
        $n = 0;
        foreach ($this->kids as $k) {
            [$cw, $ch, $mt, $mr, $mb, $ml] = self::sized($k, $maxW - $pl - $pr);
            $cw += $ml + $mr;
            $ch += $mt + $mb;
            if ($vert) {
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
        return [$fw ?: $w + $pl + $pr, $fh ?: $h + $pt + $pb];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $saved = Dir::$rtl;
        if (isset($this->p['dir'])) {
            Dir::$rtl = $this->rtl = Dir::resolve($this->p['dir'], $saved);
        }
        $this->place($x, $y, $w, $h);
        Dir::$rtl = $saved;
    }

    /** lays out the children (mirrored when right to left: rows run from the right, start/end swap) */
    private function place(float $x, float $y, float $w, float $h): void
    {
        [$pt, $pr, $pb, $pl] = $this->padding($this->pad());
        $gap = $this->gap();
        $vert = $this->isVertical();
        $iw = $w - $pl - $pr;
        $ih = $h - $pt - $pb;
        $sizes = [];
        $fixed = 0.0;
        $growers = 0;
        // align=stack (sheet / dialog content): only lists, scrolls and tabs grow in height
        $stack = $vert && $this->pv('align') === 'stack';
        $grows = [];
        foreach ($this->kids as $i => $k) {
            $sizes[$i] = self::sized($k, $iw);
            $grows[$i] = $k->grow && (!$stack || ScrollColumn::shrinkable($k));
            $sz = $sizes[$i];
            if ($grows[$i]) {
                $growers++;
                $fixed += $vert ? $sz[2] + $sz[4] : $sz[3] + $sz[5];
            } else {
                $fixed += $vert ? $sz[1] + $sz[2] + $sz[4] : $sz[0] + $sz[3] + $sz[5];
            }
        }
        $total = $vert ? $ih : $iw;
        $n = count($this->kids);
        $free = max(0.0, $total - $fixed - $gap * max(0, $n - 1));
        $align = (string)$this->pv('align', $vert ? 'stretch' : 'center');
        $justify = (string)$this->pv('justify', 'start');
        $pos = $vert ? $y + $pt : $x + $pl;
        if ($growers === 0 && $justify !== 'start') {
            if ($justify === 'between') {
                $gap += $n > 1 ? $free / ($n - 1) : 0;
            } else {
                $pos += $justify === 'center' ? $free / 2 : $free;
            }
        }
        foreach ($this->kids as $i => $k) {
            [$cw, $ch, $mt, $mr, $mb, $ml] = $sizes[$i];
            $b = $k->sbox;
            if ($vert) {
                $ch = $grows[$i] ? $free / $growers : $ch;
                $room = $iw - $ml - $mr;
                $cw2 = $align === 'stretch' || ($stack && ($k instanceof Row || $k->grow)) ? $room : min($cw, $room);
                if ($b !== null) {
                    $cw2 = min(max($cw2, $b[4]), $b[5]);
                    $ch = min(max($ch, $b[6]), $b[7]);
                }
                $off = match ($align) { 'center' => ($room - $cw2) / 2, 'end' => $room - $cw2, default => 0 };
                $cx = $x + $pl + ($this->rtl ? $iw - $cw2 - $off - $ml : $off + $ml);
                $k->layout($cx, $pos + $mt, $cw2, $ch);
                $pos += $ch + $mt + $mb + $gap;
            } else {
                $cw = $grows[$i] ? $free / $growers : $cw;
                $room = $ih - $mt - $mb;
                $ch2 = $align === 'stretch' ? $room : min($ch, $room);
                if ($b !== null) {
                    $cw = min(max($cw, $b[4]), $b[5]);
                    $ch2 = min(max($ch2, $b[6]), $b[7]);
                }
                $cy = $y + $pt + $mt + match ($align) { 'start' => 0, 'end' => $room - $ch2, default => ($room - $ch2) / 2 };
                $start = $pos + $ml;
                $k->layout($this->rtl ? $x + $w - ($start - $x) - $cw : $start, $cy, $cw, $ch2);
                $pos += $cw + $ml + $mr + $gap;
            }
        }
    }

    public function draw(): void
    {
        $bg = $this->pv('bg');
        $border = $this->pv('border');
        $shadow = (int)$this->pv('shadow', 0);
        if ($bg !== null || ($border !== null && $border !== false) || $shadow > 0) {
            $this->drawBox($this->x, $this->y, $this->w, $this->h, (float)$this->pv('radius', 0), $bg, $border, $shadow);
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

/**
 * A column that scrolls by itself once its content is taller than the space it gets (page body, tab, the inside
 * of a sheet or dialog). While everything fits it is a plain column: grow children share the free space. A list,
 * {scroll} or {tabs} that grows shrinks first (down to 120px) before the column starts to scroll, so a virtual
 * list keeps its own scrolling. A nested scrollable under the finger keeps the drag for itself.
 */
abstract class ScrollColumn extends \Phpn\Ui\Scrollable
{
    public array $p = [];
    /** @var Widget[] */
    public array $kids = [];
    protected Column $col;
    /** right-hand room for the scrollbar outside the content (px) */
    protected float $gutter = 0;
    /** the drag in progress belongs to a nested scrollable */
    private bool $innerDrag = false;

    public function __construct()
    {
        parent::__construct(0);
        $this->col = new Column();
    }

    /** [pad, gap, align] defaults */
    abstract protected function defaults(): array;

    public function set(array $p, array $kids): void
    {
        $this->p = $p;
        $this->kids = $kids;
        $this->onRefresh = isset($p['refresh']) ? \Closure::fromCallable($p['refresh']) : null;
        [$pad, $gap, $align] = $this->defaults();
        $cp = $p;
        unset($cp['width'], $cp['height'], $cp['grow'], $cp['refresh']);
        $cp['pad'] = $p['pad'] ?? $pad;
        $cp['gap'] = $p['gap'] ?? $gap;
        $cp['align'] = $p['align'] ?? $align;
        $this->col->set($cp, $kids);
        $this->grow = true;
    }

    public function children(): array { return [$this->col]; }

    public function currentProps(): ?array { return $this->p; }

    public function restyle(array $p): void { $this->set($p, $this->kids); }

    public function measure(float $maxW): array
    {
        return $this->col->measure($maxW - $this->gutter);
    }

    /** a list / scroll / tabs: may get less height than it asks for, it scrolls inside */
    public static function shrinkable(Widget $k): bool
    {
        return $k->grow && ($k instanceof \Phpn\Ui\Scrollable || $k instanceof Tabs);
    }

    /** the smallest content height: shrinkable children count with at most 120px */
    private function minHeight(float $w): float
    {
        $pad = (float)$this->col->p['pad'];
        $gap = (float)$this->col->p['gap'];
        $h = 2 * $pad;
        $n = 0;
        foreach ($this->col->kids as $k) { // the column's children: those hidden by a style are gone
            $ch = $k->measure($w - 2 * $pad)[1];
            $h += (self::shrinkable($k) ? min(120.0, $ch) : $ch) + ($n++ > 0 ? $gap : 0);
        }
        return $h;
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $cw = $w - $this->gutter;
        if ($this->minHeight($cw) <= $h + 0.5) {
            $this->contentH = $h;
            $this->offset = 0;
            $this->col->layout($x, $y, $cw, $h);
            return;
        }
        $this->contentH = $this->col->measure($cw)[1];
        $this->offset = max(0.0, min($this->maxOffset(), $this->offset));
        $this->col->layout($x, $y - $this->offset, $cw, $this->contentH);
    }

    public function draw(): void
    {
        $over = $this->contentH > $this->h + 0.5;
        if ($over) {
            __ui_clip($this->x, $this->y, $this->w, $this->h);
        }
        $this->col->draw();
        if ($over) {
            __ui_unclip();
            $this->drawScrollbar();
        }
        Pull::draw($this);
    }

    /** a scrollable inside (list, scroll, tabs content) under the point that can scroll */
    private static function innerAt(Widget $w, float $x, float $y): bool
    {
        foreach ($w->children() as $c) {
            if (!$c->contains($x, $y)) {
                continue;
            }
            if ($c instanceof \Phpn\Ui\Scrollable && $c->maxOffset() > 0.5) {
                return true;
            }
            if (self::innerAt($c, $x, $y)) {
                return true;
            }
        }
        return false;
    }

    public function event(array $e, App $app): bool
    {
        $t = $e['type'];
        if ($this->maxOffset() <= 0.5 && $this->onRefresh === null && $this->pull <= 0) {
            return $this->col->event($e, $app); // everything fits: a plain column
        }
        if ($t === 'down' && isset($e['x']) && $this->contains($e['x'], $e['y'])) {
            $this->innerDrag = self::innerAt($this->col, $e['x'], $e['y']);
        }
        if ($t === 'scroll' && isset($e['x']) && self::innerAt($this->col, $e['x'], $e['y'])) {
            return $this->col->event($e, $app);
        }
        if ($this->innerDrag && ($t === 'move' || $t === 'up' || $t === 'down')) {
            if ($t === 'up') {
                $this->innerDrag = false;
            }
            return $this->col->event($e, $app);
        }
        return parent::event($e, $app);
    }

    protected function childEvent(array $e, App $app): bool
    {
        return $this->col->event($e, $app);
    }
}

/** full page body: a column, default pad=16, gap=12, fills the free space and scrolls when its content is taller */
final class Body extends ScrollColumn
{
    protected function defaults(): array { return [16, 12, 'stretch']; }
}

/** the inside of a sheet or dialog: children keep their width (rows and grow ones stretch), scrolls when too tall */
final class Pane extends ScrollColumn
{
    public function __construct()
    {
        parent::__construct();
        $this->gutter = 14;
    }

    protected function defaults(): array { return [0, 12, 'stack']; }
}

/** centers its child */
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

/** spacer: fixed if size is given, otherwise fills the remaining space */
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

// ===================================================================== text

class Text extends Node
{
    protected function size(): float { return (float)$this->pv('size', 14); }

    /** bold: the bold flag or font_weight semibold and heavier (the renderer has a regular and a bold face) */
    protected function bold(): bool
    {
        if ($this->flag('bold')) {
            return true;
        }
        $wt = $this->p['font_weight'] ?? null;
        return $wt !== null && (is_int($wt) ? $wt : (\Phpn\View\StyleRules::WEIGHTS[$wt] ?? 400)) >= 600;
    }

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

    /** line height: line_height (a multiple of the font size) */
    private function lineH(): float
    {
        return $this->size() * (float)($this->p['line_height'] ?? 1.45);
    }

    /** letter_spacing (dp between characters) */
    private function spacing(): float
    {
        return (float)($this->p['letter_spacing'] ?? 0);
    }

    /** text width, letter spacing included */
    private function width(string $s): float
    {
        $w = Bidi::width($s, $this->size(), $this->bold());
        $ls = $this->spacing();
        return $ls != 0 ? $w + $ls * max(0, mb_strlen($s) - 1) : $w;
    }

    /** wrap: split into lines at word boundaries */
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
                if ($line !== '' && $this->width($try) > $w) {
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
        [$pt, $pr, $pb, $pl] = isset($this->p['pad']) || isset($this->p['pad_x']) || isset($this->p['pad_y']) || isset($this->p['pad_left'])
            || isset($this->p['pad_right']) || isset($this->p['pad_top']) || isset($this->p['pad_bottom']) ? $this->padding(0) : [0.0, 0.0, 0.0, 0.0];
        $inner = $maxW - $pl - $pr;
        $lines = $this->lines($inner);
        $w = 0.0;
        foreach ($lines as $l) {
            $w = max($w, $this->width($l));
        }
        $w = ($this->flag('wrap') ? min($w, $inner) : $w) + $pl + $pr;
        $h = $this->lineH() * count($lines) + $pt + $pb;
        return [(float)($this->p['width'] ?? $w), (float)($this->p['height'] ?? $h)];
    }

    public function draw(): void
    {
        $p = $this->p;
        $bg = $p['bg'] ?? null;
        $border = $p['border'] ?? null;
        $shadow = (int)($p['shadow'] ?? 0);
        if ($bg !== null || ($border !== null && $border !== false) || $shadow > 0) {
            $this->drawBox($this->x, $this->y, $this->w, $this->h, (float)($p['radius'] ?? 0), $bg, $border, $shadow);
        }
        [$pt, $pr, $pb, $pl] = isset($p['pad']) || isset($p['pad_x']) || isset($p['pad_y']) || isset($p['pad_left'])
            || isset($p['pad_right']) || isset($p['pad_top']) || isset($p['pad_bottom']) ? $this->padding(0) : [0.0, 0.0, 0.0, 0.0];
        $bw = $this->w - $pl - $pr;
        $size = $this->size();
        $lh = $this->lineH();
        $lines = $this->lines($bw);
        $y = $this->y + $pt + ($this->h - $pt - $pb - $lh * count($lines)) / 2;
        $c = $this->col();
        $bold = $this->bold();
        $ls = $this->spacing();
        $align = (string)($p['text_align'] ?? $this->pv('align', 'start'));
        if ($this->rtl && $align !== 'center') { // right to left: start is the right edge
            $align = $align === 'end' ? 'start' : 'end';
        }
        foreach ($lines as $l) {
            $l = self::fit($l, $size, $bold, $bw);
            $tw = $this->width($l);
            $x = $this->x + $pl + match ($align) { 'center' => ($bw - $tw) / 2, 'end' => $bw - $tw, default => 0 };
            $ty = $y + ($lh - $size * 1.25) / 2;
            if ($ls != 0 && !Bidi::has($l)) { // letter spacing: one character at a time (left to right text)
                $cx = $x;
                foreach (mb_str_split($l) as $ch) {
                    __ui_text($cx, $ty, $ch, $size, $c, $bold);
                    $cx += Bidi::width($ch, $size, $bold) + $ls;
                }
            } else {
                Bidi::text($x, $ty, $l, $size, $c, $bold, $this->rtl);
            }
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

    public function a11y(): ?array
    {
        $label = isset($this->p['label']) ? (string)$this->p['label'] : (string)$this->pv('text', '');
        if (isset($this->p['tap'])) {
            return ['role' => 'link', 'label' => $label, 'actions' => ['tap']];
        }
        return $label === '' ? null : ['role' => 'text', 'label' => $label];
    }
}

final class Title extends Text
{
    protected function size(): float { return (float)$this->pv('size', 24); }
    protected function bold(): bool { return true; }

    public function a11y(): ?array
    {
        return ['role' => 'heading', 'label' => isset($this->p['label']) ? (string)$this->p['label'] : (string)$this->pv('text', '')];
    }
}

// ===================================================================== icons

/** Icons are drawn from lines (no font needed) */
final class Icons
{
    /** icons that point somewhere are mirrored in right-to-left layouts (back, chevrons) */
    public static function dir(string $name, bool $rtl): string
    {
        if (!$rtl) {
            return $name;
        }
        return match ($name) {
            'back', 'arrow-left' => 'forward',
            'forward', 'arrow-right' => 'back',
            'chevron-left' => 'chevron-right',
            'chevron-right' => 'chevron-left',
            default => $name,
        };
    }

    public static function draw(string $name, float $cx, float $cy, float $s, int $c): void
    {
        $u = $s / 24; // 24-unit grid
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
            case 'forward':
            case 'arrow-right':
                $l(5, 12, 19, 12);
                $l(19, 12, 13, 6);
                $l(19, 12, 13, 18);
                break;
            case 'grip': // drag handle: two columns of dots
                foreach ([-3, 3] as $gx) {
                    foreach ([-6, 0, 6] as $gy) {
                        __ui_circle($cx + $gx * $u, $cy + $gy * $u, 1.7 * $u, $c);
                    }
                }
                break;
            case 'copy':
                __ui_rect($cx - 7 * $u, $cy - 7 * $u, 10 * $u, 12 * $u, -1, 2 * $u, $c, 1.8 * $u);
                __ui_rect($cx - 3 * $u, $cy - 3 * $u, 10 * $u, 12 * $u, Theme::SURFACE, 2 * $u, $c, 1.8 * $u);
                break;
            case 'cut':
                __ui_circle($cx - 4 * $u, $cy + 6 * $u, 3 * $u, $c);
                __ui_circle($cx - 4 * $u, $cy + 6 * $u, 1.6 * $u, Theme::SURFACE);
                __ui_circle($cx + 4 * $u, $cy + 6 * $u, 3 * $u, $c);
                __ui_circle($cx + 4 * $u, $cy + 6 * $u, 1.6 * $u, Theme::SURFACE);
                $l(9.5, 15.5, 16, 4);
                $l(14.5, 15.5, 8, 4);
                break;
            case 'paste':
                __ui_rect($cx - 7 * $u, $cy - 6 * $u, 14 * $u, 15 * $u, -1, 2 * $u, $c, 1.8 * $u);
                __ui_rect($cx - 3.5 * $u, $cy - 8.5 * $u, 7 * $u, 4 * $u, $c, 1.5 * $u);
                $l(9, 12, 15, 12, 1.6);
                $l(9, 15.5, 15, 15.5, 1.6);
                break;
            case 'select':
                __ui_rect($cx - 8 * $u, $cy - 7 * $u, 16 * $u, 14 * $u, -1, 2 * $u, $c, 1.6 * $u);
                $l(8, 10, 16, 10, 1.6);
                $l(8, 14, 13, 14, 1.6);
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
            case 'home':
                $l(4, 11.5, 12, 4.5);
                $l(12, 4.5, 20, 11.5);
                $l(6.5, 10, 6.5, 19.5);
                $l(17.5, 10, 17.5, 19.5);
                $l(6.5, 19.5, 17.5, 19.5);
                $l(10.5, 19.5, 10.5, 14.5);
                $l(13.5, 19.5, 13.5, 14.5);
                $l(10.5, 14.5, 13.5, 14.5);
                break;
            case 'calendar':
                __ui_rect($cx - 8 * $u, $cy - 7 * $u, 16 * $u, 15 * $u, -1, 2.5 * $u, $c, 2 * $u);
                $l(4, 9.5, 20, 9.5);
                $l(8.5, 3, 8.5, 6.5);
                $l(15.5, 3, 15.5, 6.5);
                break;
            case 'chevron-down':
                $l(6, 9, 12, 15);
                $l(12, 15, 18, 9);
                break;
            case 'chevron-up':
                $l(6, 15, 12, 9);
                $l(12, 9, 18, 15);
                break;
            case 'grid':
                foreach ([[4.5, 4.5], [13, 4.5], [4.5, 13], [13, 13]] as [$gx, $gy]) {
                    __ui_rect($cx + ($gx - 12) * $u, $cy + ($gy - 12) * $u, 6.5 * $u, 6.5 * $u, -1, 1.5 * $u, $c, 2 * $u);
                }
                break;
            case 'star':
                $pts = [];
                for ($i = 0; $i < 10; $i++) {
                    $a = -M_PI / 2 + $i * M_PI / 5;
                    $r = $i % 2 ? 3.8 : 8.5;
                    $pts[] = [12 + cos($a) * $r, 12.5 + sin($a) * $r];
                }
                for ($i = 0; $i < 10; $i++) {
                    $q = $pts[($i + 1) % 10];
                    $l($pts[$i][0], $pts[$i][1], $q[0], $q[1], 1.8);
                }
                break;
            case 'heart':
                __ui_circle($cx - 3.6 * $u, $cy - 2.5 * $u, 4.4 * $u, $c);
                __ui_circle($cx + 3.6 * $u, $cy - 2.5 * $u, 4.4 * $u, $c);
                for ($i = 0; $i <= 8; $i++) {
                    $l(12 - 7.8 + $i * 0.97, 10.5 + $i * 0.4, 12, 19, 2.2);
                    $l(12 + 7.8 - $i * 0.97, 10.5 + $i * 0.4, 12, 19, 2.2);
                }
                break;
            case 'minus':
            case 'remove':
                $l(5, 12, 19, 12);
                break;
            case 'globe':
                __ui_rect($cx - 9 * $u, $cy - 9 * $u, 18 * $u, 18 * $u, -1, 9 * $u, $c, 1.8 * $u);
                __ui_rect($cx - 4 * $u, $cy - 9 * $u, 8 * $u, 18 * $u, -1, 4 * $u, $c, 1.6 * $u);
                $l(3, 12, 21, 12, 1.6);
                $l(5, 7.5, 19, 7.5, 1.4);
                $l(5, 16.5, 19, 16.5, 1.4);
                break;
            case 'play': // a filled triangle pointing right
                for ($i = 0; $i <= 12; $i++) {
                    $l(8, 5.5 + $i, 18.5, 12, 1.6);
                }
                break;
            case 'external': // open in a new window: a box and an arrow out of its corner
                $l(10, 5, 5, 5);
                $l(5, 5, 5, 19);
                $l(5, 19, 19, 19);
                $l(19, 19, 19, 14);
                $l(11, 13, 19.5, 4.5);
                $l(13.5, 4.5, 19.5, 4.5);
                $l(19.5, 4.5, 19.5, 10.5);
                break;
            case 'video':
                __ui_rect($cx - 9 * $u, $cy - 6 * $u, 13 * $u, 12 * $u, -1, 2 * $u, $c, 2 * $u);
                $l(16, 10, 21, 7);
                $l(21, 7, 21, 17);
                $l(21, 17, 16, 14);
                break;
            case 'map':
            case 'pin':
                __ui_circle($cx, $cy - 3 * $u, 6.5 * $u, $c);
                for ($i = 0; $i <= 6; $i++) {
                    $l(6.8 + $i * 1.73, 11.5, 12, 21, 1.6);
                }
                __ui_circle($cx, $cy - 3 * $u, 2.4 * $u, Theme::SURFACE);
                break;
            case 'more':
                foreach ([-6, 0, 6] as $d) {
                    __ui_circle($cx + $d * $u, $cy, 1.8 * $u, $c);
                }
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
        Icons::draw(Icons::dir((string)$this->pv('name', $this->pv('icon', '')), $this->rtl), $this->x + $this->w / 2, $this->y + $this->h / 2, min($this->w, $this->h), $c);
    }
}

// ===================================================================== buttons

final class Button extends Node
{
    public function a11y(): ?array
    {
        return ['role' => 'button', 'label' => isset($this->p['label']) ? (string)$this->p['label'] : $this->label(), 'leaf' => true,
            'states' => $this->flag('disabled') ? ['disabled'] : [], 'actions' => ['tap']];
    }

    private function label(): string { return (string)$this->pv('text', ''); }

    private function fontSize(): float { return (float)($this->p['size'] ?? ($this->flag('small') ? 13 : 14)); }

    /** labels are bold unless a style asks for a lighter font_weight */
    private function bold(): bool
    {
        $wt = $this->p['font_weight'] ?? null;
        return $wt === null || (is_int($wt) ? $wt : (StyleRules::WEIGHTS[$wt] ?? 400)) >= 600;
    }

    public function measure(float $maxW): array
    {
        $small = $this->flag('small');
        $padX = isset($this->p['pad_x']) || isset($this->p['pad']) || isset($this->p['pad_left']) || isset($this->p['pad_right'])
            ? $this->padding(0)[1] + $this->padding(0)[3] : ($small ? 22 : 32);
        $w = Bidi::width($this->label(), $this->fontSize(), $this->bold()) + $padX + ($this->pv('icon') ? 26 : 0);
        return [$this->flag('full') ? $maxW : (float)($this->p['width'] ?? $w), (float)($this->p['height'] ?? ($small ? 32 : 42))];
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
        // styles: bg, color, border, border_color, border_width, radius, shadow (a :hover rule sets its own colors;
        // without one a styled background darkens a little under the mouse)
        $p = $this->p;
        if (isset($p['bg']) && !$dis) {
            $bg = color($p['bg']);
            if ($hv && !$this->stateful) {
                $bg = Theme::mix($bg, Theme::isDarkColor() ? 0xFFFFFF : 0x000000, 0.08);
            }
        }
        if (isset($p['color']) && !$dis) {
            $fg = color($p['color']);
        }
        if (array_key_exists('border', $p) || isset($p['border_color'])) {
            $b = $p['border'] ?? true;
            $border = $b === false ? -1 : color($p['border_color'] ?? ($b === true ? 'border' : $b));
        }
        $r = (float)($p['radius'] ?? min($this->h / 2, 10));
        if (isset($p['shadow'])) {
            $this->drawBox($this->x, $this->y, $this->w, $this->h, $r, null, null, (int)$p['shadow']);
        }
        __ui_rect($this->x, $this->y, $this->w, $this->h, $bg, $r, $border, (float)($p['border_width'] ?? 1));
        $size = $this->fontSize();
        $bold = $this->bold();
        $label = $this->label();
        $tw = Bidi::width($label, $size, $bold);
        $icon = (string)$this->pv('icon', '');
        $total = $tw + ($icon !== '' ? ($label !== '' ? 26 : 18) : 0);
        $x = $this->x + ($this->w - $total) / 2;
        if ($icon !== '' && $this->rtl) { // right to left: the icon after (right of) the label
            Icons::draw(Icons::dir($icon, true), $x + $total - 9, $this->y + $this->h / 2, 18, $fg);
            Bidi::text($x, $this->y + ($this->h - $size * 1.25) / 2, $label, $size, $fg, $bold, true);
            return;
        }
        if ($icon !== '') {
            Icons::draw(Icons::dir($icon, $this->rtl), $x + 9, $this->y + $this->h / 2, 18, $fg);
            $x += 26;
        }
        Bidi::text($x, $this->y + ($this->h - $size * 1.25) / 2, $label, $size, $fg, $bold, $this->rtl);
    }

    public function event(array $e, App $app): bool
    {
        return $this->clicked($e) && $this->fire('click');
    }
}

final class IconButton extends Node
{
    public function a11y(): ?array
    {
        // the label= (or the icon name, as a last resort: an icon button should have a label)
        return ['role' => 'button', 'label' => (string)($this->p['label'] ?? $this->p['alt'] ?? $this->pv('icon', '')), 'leaf' => true,
            'states' => $this->flag('disabled') ? ['disabled'] : [], 'actions' => ['tap']];
    }

    public function measure(float $maxW): array
    {
        $s = (float)$this->pv('size', 40);
        return [$s, $s];
    }

    public function draw(): void
    {
        $r = $this->w / 2;
        $primary = $this->flag('primary');
        if (isset($this->p['bg'])) {
            __ui_circle($this->x + $r, $this->y + $r, $r, color($this->p['bg']));
        } elseif ($primary) {
            __ui_circle($this->x + $r, $this->y + $r, $r, $this->hover ? Theme::PRIMARY_HOVER : Theme::PRIMARY);
        } elseif ($this->hover) {
            __ui_circle($this->x + $r, $this->y + $r, $r, Theme::HOVER);
        }
        $c = isset($this->p['color']) ? color($this->p['color']) : ($primary ? Theme::ON_PRIMARY : ($this->flag('ghost') ? Theme::MUTED : Theme::TEXT));
        Icons::draw(Icons::dir((string)$this->pv('icon', ''), $this->rtl), $this->x + $r, $this->y + $r, $this->w * 0.5, $c);
    }

    public function event(array $e, App $app): bool
    {
        return $this->clicked($e) && $this->fire('click');
    }
}

/** floating action button: scaffold places it in the bottom-right corner */
final class Fab extends Node
{
    public function a11y(): ?array
    {
        return ['role' => 'button', 'label' => (string)($this->p['label'] ?? $this->pv('icon', 'plus')), 'leaf' => true, 'actions' => ['tap']];
    }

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

// ===================================================================== input

/**
 * Base of {input} and {textarea}: the value (bind, form), focus, editing (Phpn\Ui\TextEdit), maxlength, readonly,
 * IME composition, the cut / copy / paste context menu and the accessibility node.
 */
abstract class TextField extends Node
{
    public string $value = '';
    public bool $focused = false;
    /** caret, selection, clipboard (Phpn\Ui\TextEdit) */
    public \Phpn\Ui\TextEdit $edit;

    /** value last sent through bind */
    protected ?string $sent = null;

    public function __construct()
    {
        $this->edit = new \Phpn\Ui\TextEdit();
    }

    public function cursor(): string { return $this->flag('disabled') ? '' : 'text'; }

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $p = $this->p; // properties after form binding
        if (array_key_exists('value', $p)) {
            $v = (string)$p['value'];
            // value changed from outside (e.g. cleared after submit)
            if (!$this->focused || ($this->sent !== null && $v !== $this->sent)) {
                if ($v !== $this->value) {
                    $this->edit->reset();
                }
                $this->value = $v;
                $this->sent = $v;
            }
        }
        $this->edit->maxLength = (int)($p['maxlength'] ?? 0);
    }

    protected function labelH(): float { return $this->pv('label') !== null ? 22 : 0; }

    /** where the text starts on screen (pointer -> character) */
    abstract protected function textX(): float;

    protected function readonly(): bool
    {
        return $this->flag('readonly') || $this->flag('disabled');
    }

    protected function changed(): void
    {
        $this->sent = $this->value;
        $this->fire('bind', $this->value);
        $this->fire('change', $this->value);
    }

    /** keyboard focus from Tab traversal (true) or taken away (false) */
    public function focus(bool $on): void
    {
        if ($on === $this->focused) {
            return;
        }
        $this->focused = $on;
        __ui_keyboard($on);
        if ($on) {
            $this->edit->selectAll($this->value);
        } else {
            $this->edit->preedit = '';
            $this->fire('blur', $this->value);
        }
    }

    /** a key through TextEdit; a read-only field keeps its value (selection and copy still work) */
    protected function editKey(array $e): int
    {
        $v = $this->value;
        $r = $this->edit->key($e, $v);
        if ($r === \Phpn\Ui\TextEdit::CHANGED && $this->readonly()) {
            return \Phpn\Ui\TextEdit::MOVED;
        }
        $this->value = $v;
        return $r;
    }

    /** IME composition (preedit) from the platform's input method */
    protected function composeEvent(array $e): bool
    {
        if (!$this->focused || $this->readonly()) {
            return false;
        }
        if ($this->edit->compose($this->value, (string)($e['text'] ?? ''), (int)($e['caret'] ?? -1)) === \Phpn\Ui\TextEdit::CHANGED) {
            $this->changed();
        }
        return true;
    }

    /** right click / long press: focus; the caret moves under the pointer unless it is inside the selection (a finger selects the word) */
    public function contextAt(float $x, float $y, bool $touch): void
    {
        if (!$this->focused) {
            $this->focused = true;
            __ui_keyboard(true);
        }
        $shown = $this->flag('password') ? str_repeat('•', mb_strlen($this->value)) : $this->value;
        $i = $this->edit->hit($shown, $x, $y, $this->textX(), 14);
        [$a, $b] = $this->edit->range($this->value);
        if ($touch) {
            if ($a === $b || $i < $a || $i > $b) {
                $this->edit->selectWord($this->value, $i);
            }
        } elseif ($a === $b || $i < $a || $i > $b) {
            $this->edit->moveTo($this->value, $i);
        }
    }

    /** the edit menu: Cut, Copy, Paste, Select all (unavailable ones are disabled) */
    public function editItems(): array
    {
        [$a, $b] = $this->edit->range($this->value);
        $sel = $a < $b;
        $secret = $this->flag('password');
        $ro = $this->readonly();
        $mac = str_starts_with(__phpn_platform(), 'macos') || str_starts_with(__phpn_platform(), 'ios');
        $sc = fn (string $k) => ($mac ? '⌘' : 'Ctrl+') . $k;
        return [
            MenuItem::make(self::tr('menu.cut', 'Cut'), 'cut', function () {
                if ($this->edit->cut($this->value)) {
                    $this->changed();
                }
            }, !$sel || $secret || $ro, $sc('X')),
            MenuItem::make(self::tr('menu.copy', 'Copy'), 'copy', fn () => $this->edit->copy($this->value), !$sel || $secret, $sc('C')),
            MenuItem::make(self::tr('menu.paste', 'Paste'), 'paste', function () {
                if ($this->edit->paste($this->value)) {
                    $this->changed();
                }
            }, $ro, $sc('V')),
            MenuItem::make(self::tr('menu.select_all', 'Select all'), 'select', fn () => $this->edit->selectAll($this->value), $this->value === '', $sc('A')),
        ];
    }

    /** a translation if the app has one (lang/*.json), else the English text */
    protected static function tr(string $key, string $en): string
    {
        return \Phpn\I18n::has($key) ? \Phpn\I18n::get($key) : $en;
    }

    public function a11y(): ?array
    {
        $states = [];
        foreach (['focused' => $this->focused, 'disabled' => $this->flag('disabled'), 'readonly' => $this->flag('readonly'),
            'invalid' => !empty($this->p['error']), 'protected' => $this->flag('password'), 'multiline' => $this instanceof TextArea] as $k => $on) {
            if ($on) {
                $states[] = $k;
            }
        }
        $label = (string)($this->p['label'] ?? $this->p['hint'] ?? '');
        return ['role' => 'textbox', 'label' => $label, 'value' => $this->flag('password') ? str_repeat('•', mb_strlen($this->value)) : $this->value,
            'states' => $states, 'actions' => ['focus', 'set']];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action === 'focus') {
            Root::$focus = null;
            $this->focus(true);
            return true;
        }
        if ($action === 'set' && !$this->readonly()) {
            $this->value = (string)$value;
            $this->edit->reset();
            $this->changed();
            return true;
        }
        return parent::a11yAction($action, $value, $app);
    }
}

/** text field: bind (two-way), hint, label, enter, change, password, maxlength, readonly */
final class Input extends TextField
{
    protected function textX(): float { return $this->x + 14; }

    public function measure(float $maxW): array
    {
        return [$this->flag('full') ? $maxW : 220, 44 + $this->labelH() + $this->errorH()];
    }

    public function draw(): void
    {
        $y = $this->y;
        if (($label = $this->pv('label')) !== null) {
            $lx = $this->rtl ? $this->x + $this->w - 2 - Bidi::width((string)$label, 13, true) : $this->x + 2;
            Bidi::text($lx, $y, (string)$label, 13, Theme::MUTED, true);
            $y += $this->labelH();
        }
        $h = $this->h - $this->labelH() - $this->errorH();
        $err = !empty($this->p['error']);
        __ui_rect($this->x, $y, $this->w, $h, Theme::SURFACE, 10, $err ? Theme::DANGER : ($this->focused ? Theme::PRIMARY : Theme::BORDER), $this->focused || $err ? 2 : 1);
        $ty = $y + ($h - 14 * 1.25) / 2;
        $shown = $this->flag('password') ? str_repeat('•', mb_strlen($this->value)) : $this->value;
        __ui_clip($this->x + 8, $y, $this->w - 16, $h);
        if ($this->value === '' && !$this->focused) {
            $hint = (string)$this->pv('hint', '');
            $hx = $this->rtl ? $this->x + $this->w - 14 - Bidi::width($hint, 14) : $this->x + 14;
            Bidi::text($hx, $ty, $hint, 14, Theme::PLACEHOLDER);
        } else {
            // long text scrolls so the caret stays visible; selection highlighted
            $this->edit->rtl = $this->rtl;
            $this->edit->paint($shown, $this->x + 14, $ty, $this->w - 30, $y + 11, $h - 22, 14, $this->focused);
        }
        __ui_unclip();
        $this->drawError();
    }

    public function event(array $e, App $app): bool
    {
        $this->edit->secret = $this->flag('password');
        $shown = $this->flag('password') ? str_repeat('•', mb_strlen($this->value)) : '';
        if ($e['type'] === 'down') {
            $was = $this->focused;
            $this->focused = $this->contains($e['x'], $e['y']) && !$this->flag('disabled');
            if ($was !== $this->focused || $this->focused) {
                // mobile: the on-screen keyboard; a tap on the focused field brings it back (hidden with Back)
                __ui_keyboard($this->focused);
                if ($was && !$this->focused) {
                    $this->edit->preedit = '';
                    $this->fire('blur', $this->value);
                }
            }
            if ($this->focused) {
                // the caret goes where the field was clicked; a drag selects
                return $this->edit->pointer($e, $this->value, $this->x + 14, 14, $shown) || !$was;
            }
            return $was !== $this->focused;
        }
        if ($e['type'] === 'move' || $e['type'] === 'up') {
            return $this->focused && $this->edit->pointer($e, $this->value, $this->x + 14, 14, $shown);
        }
        if ($e['type'] === 'compose') {
            return $this->composeEvent($e);
        }
        if ($e['type'] !== 'key' || !$this->focused) {
            return false;
        }
        $key = $e['key'] ?? null;
        $r = $this->editKey($e);
        if ($r === \Phpn\Ui\TextEdit::CHANGED) {
            $this->changed();
        } elseif ($r === \Phpn\Ui\TextEdit::MOVED) {
            return true;
        } elseif ($key === 'Enter') {
            // submit: the field loses the focus, the on-screen keyboard goes down
            $this->focused = false;
            __ui_keyboard(false);
            $this->fire('blur', $this->value);
            $this->fire('enter', $this->value);
        } elseif ($key === 'Escape') {
            $this->focused = false;
            __ui_keyboard(false);
        }
        return true;
    }
}

/**
 * Multi-line text field: {textarea bind=$notes label="Notes" hint="..." rows=3 max_rows=8 maxlength=500 submit=send}
 * Wraps at word boundaries; rows — the visible lines (default 3); max_rows — grows with its text up to that many lines,
 * then scrolls (mouse wheel, drag-select, the caret is kept visible). Enter inserts a line break, Ctrl/Cmd+Enter
 * calls submit. maxlength shows a counter. Works with form=$f name=... like {input}.
 */
final class TextArea extends TextField
{
    public function __construct()
    {
        parent::__construct();
        $this->edit->multiline = true;
    }

    private const PAD = 11;
    private const SIZE = 14;

    protected function textX(): float { return $this->x + 14; }

    /** the error / counter line under the box */
    private function footH(): float
    {
        return !empty($this->p['error']) || (int)($this->p['maxlength'] ?? 0) > 0 ? 20 : 0;
    }

    /** visible lines for the current text: rows, growing up to max_rows */
    private function rowsFor(float $w): int
    {
        $rows = max(1, (int)$this->pv('rows', 3));
        $max = max($rows, (int)$this->pv('max_rows', $rows));
        $n = count($this->edit->wrap($this->value, max(10.0, $w - 28), self::SIZE));
        return max($rows, min($max, $n));
    }

    public function measure(float $maxW): array
    {
        $w = isset($this->p['width']) ? min($maxW, (float)$this->p['width']) : $maxW;
        $this->edit->wrap('', 10, self::SIZE); // line height
        return [$w, $this->rowsFor($w) * $this->edit->lineH + 2 * self::PAD + $this->labelH() + $this->footH()];
    }

    public function draw(): void
    {
        $y = $this->y;
        if (($label = $this->pv('label')) !== null) {
            $lx = $this->rtl ? $this->x + $this->w - 2 - Bidi::width((string)$label, 13, true) : $this->x + 2;
            Bidi::text($lx, $y, (string)$label, 13, Theme::MUTED, true);
            $y += $this->labelH();
        }
        $h = $this->h - $this->labelH() - $this->footH();
        $err = !empty($this->p['error']);
        __ui_rect($this->x, $y, $this->w, $h, Theme::SURFACE, 10, $err ? Theme::DANGER : ($this->focused ? Theme::PRIMARY : Theme::BORDER), $this->focused || $err ? 2 : 1);
        $iw = $this->w - 28;
        $ih = $h - 2 * self::PAD;
        if ($this->value === '' && !$this->focused) {
            $hint = (string)$this->pv('hint', '');
            $hx = $this->rtl ? $this->x + $this->w - 14 - Bidi::width($hint, self::SIZE) : $this->x + 14;
            $this->edit->wrap('', $iw, self::SIZE);
            Bidi::text($hx, $y + self::PAD + ($this->edit->lineH - self::SIZE * 1.25) / 2, $hint, self::SIZE, Theme::PLACEHOLDER);
        } else {
            $this->edit->rtl = $this->rtl;
            $this->edit->paintArea($this->value, $this->x + 14, $y + self::PAD, $iw, $ih, self::SIZE, $this->focused);
            if ($this->edit->scrolls($ih)) { // a thin scrollbar
                $total = count($this->edit->lines) * $this->edit->lineH;
                $th = max(18.0, $ih * $ih / $total);
                $off = $this->edit->scrollTop();
                __ui_rect($this->x + $this->w - 6, $y + self::PAD + ($ih - $th) * $off / max(1.0, $total - $ih), 3, $th, Theme::SCROLLBAR, 1.5);
            }
        }
        if ($err) {
            Bidi::text($this->x + 2, $this->y + $this->h - 16, (string)$this->p['error'], 12, Theme::DANGER);
        }
        if (($max = (int)($this->p['maxlength'] ?? 0)) > 0) {
            $c = mb_strlen($this->value) . '/' . $max;
            $cw = Bidi::width($c, 12);
            Bidi::text($this->rtl ? $this->x + 2 : $this->x + $this->w - 2 - $cw, $this->y + $this->h - 16, $c, 12, mb_strlen($this->value) >= $max ? Theme::DANGER : Theme::MUTED);
        }
    }

    /** the text area box (without the label and the footer line) */
    private function inBox(float $px, float $py): bool
    {
        $y = $this->y + $this->labelH();
        return $px >= $this->x && $px < $this->x + $this->w && $py >= $y && $py < $this->y + $this->h - $this->footH();
    }

    public function event(array $e, App $app): bool
    {
        $t = $e['type'];
        $this->edit->wrap($this->value, $this->w - 28, self::SIZE); // the lines the keys move through
        if ($t === 'down') {
            $was = $this->focused;
            $this->focused = $this->inBox($e['x'], $e['y']) && !$this->flag('disabled');
            if ($was !== $this->focused || $this->focused) {
                __ui_keyboard($this->focused);
                if ($was && !$this->focused) {
                    $this->edit->preedit = '';
                    $this->fire('blur', $this->value);
                }
            }
            if ($this->focused) {
                return $this->edit->pointer($e, $this->value, $this->x + 14, self::SIZE) || !$was;
            }
            return $was !== $this->focused;
        }
        if ($t === 'move' || $t === 'up') {
            return $this->focused && $this->edit->pointer($e, $this->value, $this->x + 14, self::SIZE);
        }
        if ($t === 'scroll' && isset($e['x']) && $this->inBox($e['x'], $e['y'])) {
            return $this->edit->scrollBy((float)($e['dy'] ?? 0) * (!empty($e['smooth']) ? 56 : $this->edit->lineH * 3));
        }
        if ($t === 'compose') {
            return $this->composeEvent($e);
        }
        if ($t !== 'key' || !$this->focused) {
            return false;
        }
        $key = $e['key'] ?? null;
        $r = $this->editKey($e);
        if ($r === \Phpn\Ui\TextEdit::CHANGED) {
            $this->changed();
        } elseif ($r === \Phpn\Ui\TextEdit::MOVED) {
            return true;
        } elseif ($key === 'Enter') {
            if (!empty($e['ctrl'])) {
                $this->fire('submit', $this->value); // Ctrl/Cmd+Enter
            } elseif (!$this->readonly()) {
                $this->edit->insert($this->value, "\n");
                $this->changed();
            }
        } elseif ($key === 'Escape') {
            $this->focused = false;
            $this->edit->preedit = '';
            __ui_keyboard(false);
            $this->fire('blur', $this->value);
        }
        return true;
    }
}

final class Checkbox extends Node
{
    public function a11y(): ?array
    {
        $st = (bool)$this->pv('value', false) ? ['checked'] : [];
        if ($this->flag('disabled')) {
            $st[] = 'disabled';
        }
        return ['role' => 'checkbox', 'label' => (string)$this->pv('label', ''), 'states' => $st, 'actions' => ['tap'], 'leaf' => true];
    }

    public function measure(float $maxW): array
    {
        $t = (string)$this->pv('label', '');
        return [22 + ($t !== '' ? 10 + Bidi::width($t, 14) : 0), 28];
    }

    public function draw(): void
    {
        $off = $this->flag('disabled');
        if ($off) {
            __ui_opacity(0.45);
        }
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
            Bidi::text($this->x + 32, $this->y + ($this->h - 17.5) / 2, $t, 14, Theme::TEXT);
        }
        if ($off) {
            __ui_opacity(1);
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
    public function a11y(): ?array
    {
        $st = (bool)$this->pv('value', false) ? ['checked'] : [];
        if ($this->flag('disabled')) {
            $st[] = 'disabled';
        }
        return ['role' => 'switch', 'label' => (string)$this->pv('label', ''), 'states' => $st, 'actions' => ['tap'], 'leaf' => true];
    }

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
            Bidi::text($this->x, $this->y + ($this->h - 17.5) / 2, $t, 14, Theme::TEXT);
        }
        $tx = $this->x + $this->w - 46;
        $ty = $this->y + ($this->h - 26) / 2;
        if ($this->flag('disabled')) {
            __ui_opacity(0.45);
        }
        __ui_rect($tx, $ty, 46, 26, Theme::mix(Theme::BORDER, Theme::PRIMARY, $this->pos), 13);
        __ui_circle($tx + 13 + 20 * $this->pos, $ty + 13, 10, 0xFFFFFF);
        __ui_opacity(1);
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

/**
 * {slider bind=$volume min=0 max=100 step=5 label="Volume"} — drag the thumb or tap the track.
 * bind follows the drag, change fires once on release. Without min/max the range is 0..1.
 */
final class Slider extends Node
{
    public function a11y(): ?array
    {
        return ['role' => 'slider', 'label' => (string)$this->pv('label', ''), 'value' => $this->shown(),
            'states' => $this->flag('disabled') ? ['disabled'] : [], 'actions' => ['increment', 'decrement', 'set'], 'leaf' => true];
    }

    /** increment / decrement: one step (or a tenth of the range); set: a value */
    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($this->flag('disabled')) {
            return false;
        }
        [$min, $max] = $this->range();
        $step = (float)$this->pv('step', 0) ?: ($max - $min) / 10;
        $v = (float)$this->pv('value', $min);
        if ($action === 'increment' || $action === 'decrement') {
            $v += $action === 'increment' ? $step : -$step;
        } elseif ($action === 'set' && is_numeric($value)) {
            $v = (float)$value;
        } else {
            return false;
        }
        $v = max($min, min($max, $v));
        $this->p['value'] = $v;
        $this->fire('bind', $this->intish($v));
        $this->fire('change', $this->intish($v));
        return true;
    }

    private bool $drag = false;

    private function range(): array
    {
        $min = (float)$this->pv('min', 0);
        $max = (float)$this->pv('max', 1);
        return [$min, $max > $min ? $max : $min + 1];
    }

    private function labelH(): float { return $this->pv('label') !== null ? 22 : 0; }

    public function measure(float $maxW): array
    {
        return [isset($this->p['width']) ? (float)$this->p['width'] : $maxW, 30 + $this->labelH()];
    }

    private function frac(): float
    {
        [$min, $max] = $this->range();
        return max(0.0, min(1.0, ((float)$this->pv('value', $min) - $min) / ($max - $min)));
    }

    /** the value shown next to the label */
    private function shown(): string
    {
        $v = (float)$this->pv('value', 0);
        $step = (float)$this->pv('step', 0);
        if ($step > 0 && floor($step) == $step && floor($v) == $v) {
            return (string)(int)$v;
        }
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    public function draw(): void
    {
        $off = $this->flag('disabled');
        if ($off) {
            __ui_opacity(0.45);
        }
        $y = $this->y;
        if (($label = $this->pv('label')) !== null) {
            Bidi::text($this->x + 2, $y, (string)$label, 13, Theme::MUTED, true);
            $v = $this->shown();
            Bidi::text($this->x + $this->w - 2 - Bidi::width($v, 13, true), $y, $v, 13, Theme::TEXT, true);
            $y += $this->labelH();
        }
        $cy = $y + 15;
        $x0 = $this->x + 11;
        $tw = $this->w - 22;
        $tx = $x0 + $tw * $this->frac();
        __ui_rect($x0, $cy - 2.5, $tw, 5, Theme::BORDER, 2.5);
        __ui_rect($x0, $cy - 2.5, $tx - $x0, 5, Theme::PRIMARY, 2.5);
        if ($this->drag) {
            __ui_circle($tx, $cy, 17, Theme::mix(Theme::SURFACE, Theme::PRIMARY, 0.18));
        }
        __ui_circle($tx, $cy + 1, 11, Theme::mix(Theme::BG, 0x000000, 0.18));
        __ui_circle($tx, $cy, 11, Theme::PRIMARY);
        __ui_circle($tx, $cy, 5, Theme::ON_PRIMARY);
        if ($off) {
            __ui_opacity(1);
        }
    }

    private function valueAt(float $px): float
    {
        [$min, $max] = $this->range();
        $f = max(0.0, min(1.0, ($px - $this->x - 11) / max(1.0, $this->w - 22)));
        $v = $min + $f * ($max - $min);
        $step = (float)$this->pv('step', 0);
        if ($step > 0) {
            $v = $min + round(($v - $min) / $step) * $step;
            $v = max($min, min($max, $v));
        }
        return $step > 0 && floor($step) == $step && floor($min) == $min ? (float)(int)round($v) : $v;
    }

    private function moveTo(float $px): void
    {
        $v = $this->valueAt($px);
        if ((float)$this->pv('value', -INF) !== $v) {
            $this->p['value'] = $v;
            $this->fire('bind', $this->intish($v));
        }
    }

    /** integer steps give int values */
    private function intish(float $v): int|float
    {
        $step = (float)$this->pv('step', 0);
        [$min] = $this->range();
        return $step > 0 && floor($step) == $step && floor($min) == $min ? (int)$v : $v;
    }

    public function event(array $e, App $app): bool
    {
        $t = $e['type'];
        if ($t === 'down' && !$this->flag('disabled') && $this->contains($e['x'], $e['y']) && $e['y'] >= $this->y + $this->labelH() - 6) {
            $this->drag = true;
            $this->moveTo($e['x']);
            return true;
        }
        if (!$this->drag) {
            return false;
        }
        if ($t === 'move') {
            \Phpn\Ui\Gesture::$owner = $this; // a scrolling parent leaves the drag to the slider
            $this->moveTo($e['x']);
            return true;
        }
        if ($t === 'up') {
            $this->drag = false;
            if (\Phpn\Ui\Gesture::$owner === $this) {
                \Phpn\Ui\Gesture::$owner = null;
            }
            $this->moveTo($e['x']);
            $this->fire('change', $this->intish((float)$this->pv('value', 0)));
            return true;
        }
        return false;
    }
}

/** one of several options: options = [value => label] */
final class Segmented extends Node
{
    public function a11y(): ?array
    {
        return ['role' => 'radiogroup', 'label' => (string)$this->pv('label', ''), 'value' => (string)($this->opts()[(string)$this->pv('value')] ?? $this->pv('value', ''))];
    }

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
            $tw = Bidi::width($label, 13, true);
            Bidi::text($sx + ($sw - $tw) / 2, $this->y + ($this->h - 16.25) / 2, $label, 13, $sel ? Theme::TEXT : Theme::MUTED, true);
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

// ===================================================================== indicators

final class Progress extends Node
{
    public function a11y(): ?array
    {
        $v = max(0.0, min(1.0, (float)$this->pv('value', 0)));
        return ['role' => 'progressbar', 'label' => (string)$this->pv('label', ''), 'value' => round($v * 100) . '%'];
    }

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

/** spinning loading indicator */
final class Spinner extends Node
{
    public function a11y(): ?array
    {
        return ['role' => 'progressbar', 'label' => (string)$this->pv('label', ''), 'states' => ['busy']];
    }

    private int $timer = 0;
    private float $drawn = 0;

    public function measure(float $maxW): array
    {
        $s = (float)$this->pv('size', 32);
        return [$s, $s];
    }

    public function draw(): void
    {
        $this->drawn = __ui_now();
        $app = App::$current;
        if ($this->timer === 0 && $app !== null) {
            $this->timer = $app->every(50, function () use ($app) {
                if (__ui_now() - $this->drawn > 0.3) { // removed from the screen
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
        $phase = (int)(__ui_now() * 10) % 10;
        for ($i = 0; $i < 10; $i++) {
            $a = $i * M_PI / 5;
            $k = (($i - $phase + 10) % 10) / 10;
            __ui_circle($cx + cos($a) * $r, $cy + sin($a) * $r, 2.2 + 1.2 * $k, Theme::mix(Theme::PRIMARY_SOFT, Theme::PRIMARY, $k));
        }
    }
}

/** project assets/ images embedded at compile time (filled by the bootstrap) */
final class Assets
{
    /** @var array<string, string> 'assets/photo.jpg' => file bytes */
    public static array $files = [];

    /** an embedded asset if there is one (also for './assets/...'), otherwise the file */
    public static function image(string $src): \Phpn\Ui\Image
    {
        $k = str_starts_with($src, './') ? substr($src, 2) : $src;
        return isset(self::$files[$k]) ? \Phpn\Ui\Image::fromBytes(self::$files[$k]) : new \Phpn\Ui\Image($src);
    }
}

final class Image extends Node
{
    /** alt= names the image for screen readers; alt="" marks it decorative (left out of the tree) */
    public function a11y(): ?array
    {
        if (isset($this->p['alt']) && (string)$this->p['alt'] === '') {
            return null;
        }
        return ['role' => 'image', 'label' => (string)($this->p['alt'] ?? $this->p['label'] ?? ''), 'leaf' => true, 'src' => $this->src,
            'actions' => isset($this->p['tap']) || isset($this->p['click']) ? ['tap'] : []];
    }

    private ?\Phpn\Ui\Image $img = null;
    private string $src = '';

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $src = (string)($p['src'] ?? '');
        if ($src !== $this->src) {
            $this->src = $src;
            $this->img = Assets::image($src);
        }
        if ($this->img !== null) {
            $this->img->width = (float)($p['width'] ?? 0);
            $this->img->height = (float)($p['height'] ?? 0);
            $this->img->radius = (float)($p['radius'] ?? 0);
            $this->img->fit = (string)($p['fit'] ?? 'cover');
        }
    }

    public function restyle(array $p): void { $this->set($p, $this->kids); }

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

/** empty state: icon, title, description */
final class EmptyState extends Node
{
    public function measure(float $maxW): array { return [$maxW, 150]; }

    public function draw(): void
    {
        $cx = $this->x + $this->w / 2;
        $y = $this->y + 14;
        __ui_circle($cx, $y + 30, 30, Theme::PRIMARY_SOFT);
        Icons::draw((string)$this->pv('icon', 'info'), $cx, $y + 30, 28, Theme::PRIMARY);
        $t = self::fit((string)$this->pv('title', $this->pv('text', '')), 16, true, $this->w - 16);
        $tw = Bidi::width($t, 16, true);
        Bidi::text($cx - $tw / 2, $y + 74, $t, 16, Theme::TEXT, true);
        // the line below the title: subtitle=, or text= when title= is given too
        $s = (string)$this->pv('subtitle', $this->pv('title') !== null ? $this->pv('text', '') : '');
        if ($s !== '') {
            $s = self::fit($s, 13, false, $this->w - 16);
            $sw = Bidi::width($s, 13);
            Bidi::text($cx - $sw / 2, $y + 100, $s, 13, Theme::MUTED);
        }
    }
}

// ===================================================================== gestures

/** pull-to-refresh indicator ({list refresh=...}, {scroll refresh=...}) */
final class Pull
{
    public static function draw(\Phpn\Ui\Scrollable $s): void
    {
        if ($s->pull <= 0.5) {
            return;
        }
        $k = min(1.0, $s->pull / 64);
        $cx = $s->x + $s->w / 2;
        $cy = $s->y + $s->pull - 22;
        __ui_opacity(min(1.0, $s->pull / 30));
        __ui_circle($cx, $cy + 1.5, 19, Theme::mix(Theme::BG, 0x000000, 0.12));
        __ui_circle($cx, $cy, 19, Theme::SURFACE);
        $rot = $s->refreshing ? fmod(__ui_now() * 6, 2 * M_PI) : $k * M_PI * 1.5;
        $n = 10;
        for ($i = 0; $i < $n; $i++) {
            if ($i / $n > $k && !$s->refreshing) {
                break;
            }
            $a = $rot + $i * 2 * M_PI / $n;
            __ui_circle($cx + cos($a) * 10, $cy + sin($a) * 10, 2.1, Theme::mix(Theme::SURFACE, Theme::PRIMARY, 0.3 + 0.7 * $i / $n));
        }
        __ui_opacity(1);
        if ($s->refreshing) {
            Host::$cur?->ui->invalidate(); // keep spinning
        }
    }
}

/** long-press tracking: Host::tick fires the hold= action after 0.5 seconds */
final class Hold
{
    public static ?Node $node = null;
    public static float $t0 = 0;
    public static bool $fired = false;
    public static int $scrolls = 0;

    public static function tick(): bool
    {
        if (self::$node !== null && self::$scrolls !== \Phpn\Ui\Gesture::$scrolls) {
            self::$node->pressing = false;
            self::$node = null; // the list was scrolled — not a long press
        }
        if (self::$node === null || self::$fired || __ui_now() - self::$t0 < 0.5) {
            return false;
        }
        self::$fired = true;
        $n = self::$node;
        $n->pressing = false;
        $n->callHold();
        return true;
    }
}

// ===================================================================== containers

/** card: surface color, rounded corners, border; tap — on click */
final class Card extends Flex
{
    protected function vertical(): bool { return !$this->flag('row'); }
    protected function pad(): float { return (float)$this->pv('pad', 14); }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        $this->ox = $x;
        parent::layout($x + $this->sw, $y, $w, $h);
    }

    public function draw(): void
    {
        $r = (float)$this->pv('radius', Host::$cur?->currentTheme()->radius ?? 12);
        $this->drawSwipeBg($r);
        $bg = isset($this->p['bg']) ? color($this->p['bg']) : (isset($this->p['tap']) && $this->hover ? Theme::HOVER : Theme::SURFACE);
        if (isset($this->p['bg'], $this->p['tap']) && $this->hover && !$this->stateful) {
            $bg = Theme::mix($bg, Theme::TEXT, 0.06); // a styled background without a :hover rule still reacts
        }
        if ($this->pressing && isset($this->p['hold'])) {
            $bg = Theme::mix($bg, Theme::PRIMARY, min(0.12, (__ui_now() - Hold::$t0) * 0.3));
            Host::$cur?->ui->invalidate();
        }
        if (isset($this->p['shadow'])) { // style elevation 0..5 instead of the default soft edge
            $this->drawBox($this->x, $this->y, $this->w, $this->h, $r, null, null, (int)$this->p['shadow']);
        } else {
            __ui_rect($this->x, $this->y + 1.5, $this->w, $this->h, Theme::mix(Theme::BG, 0x000000, 0.05), $r);
        }
        $border = $this->p['border'] ?? true;
        $bw = (float)$this->pv('border_width', 1);
        $bc = $border === false || $bw <= 0 ? -1 : color($this->p['border_color'] ?? ($border === true ? 'border' : $border));
        __ui_rect($this->x, $this->y, $this->w, $this->h, $bg, $r, $bc, $bw);
        foreach ($this->kids as $k) {
            self::paintKid($k);
        }
    }

    public function event(array $e, App $app): bool
    {
        $g = $this->gesture($e, $app);
        if ($g !== null) {
            return $g;
        }
        if (parent::event($e, $app)) {
            return true; // an inner button/checkbox was clicked — not the card
        }
        return isset($this->p['tap']) && $this->clicked($e) && $this->fire('tap');
    }
}

/** scrollable column */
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
        $this->onRefresh = isset($p['refresh']) ? \Closure::fromCallable($p['refresh']) : null;
        $this->p = $p;
        $this->kids = $kids;
        $this->col->set(['gap' => $p['gap'] ?? 12, 'pad' => $p['pad'] ?? 0], $kids);
        $this->grow = true;
        $this->height = (float)($p['height'] ?? 0);
    }

    public function children(): array { return [$this->col]; }

    public function currentProps(): ?array { return $this->p; }

    public function restyle(array $p): void { $this->set($p, $this->kids); }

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
        Pull::draw($this);
    }

    protected function childEvent(array $e, App $app): bool
    {
        return $this->col->event($e, $app);
    }
}

/**
 * Virtual list: only visible rows are built ({list $items as $v} ... {empty} ... {/list}).
 * Row height is measured from the first row (or row_height=...).
 */
final class VList extends \Phpn\Ui\Scrollable
{
    public array $p = [];
    public array $kids = [];
    /** @var array<int, Widget> */
    private array $rows = [];
    private float $rowH = 0;
    private ?Column $emptyCol = null;
    /** {list animate}: newly appeared rows (object id -> 0..1) */
    private array $appear = [];
    private array $seen = [];
    private bool $first = true;

    public function __construct()
    {
        parent::__construct(0);
    }

    public function set(array $p, array $kids): void
    {
        $this->p = $p;
        $this->onRefresh = isset($p['refresh']) ? \Closure::fromCallable($p['refresh']) : null;
        $this->kids = $kids; // {empty} children
        $this->grow = !empty($p['grow']) || !isset($p['height']);
        $this->height = (float)($p['height'] ?? 0);
        $this->rows = [];
    }

    public function currentProps(): ?array { return $this->p; }

    public function restyle(array $p): void { $this->set($p, $this->kids); }

    private function count(): int { return (int)($this->p['count'] ?? 0); }
    private function gap(): float { return (float)($this->p['gap'] ?? 10); }

    private function fire(string $k, mixed ...$args): void
    {
        $f = $this->p[$k] ?? null;
        if ($f !== null && empty($this->p['disabled'])) {
            $f(...$args);
        }
    }

    private function row(int $i): Widget
    {
        if (!isset($this->rows[$i])) {
            $this->rows[$i] = ($this->p['builder'])($i);
            Style::late($this->rows[$i], $this->sctx); // rows built during layout get the styles of the list's place
        }
        return $this->rows[$i];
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
            $this->first = false;
            return;
        }
        $this->rowH = (float)($this->p['row_height'] ?? 0) ?: $this->row(0)->measure($w - 8)[1];
        $step = $this->rowH + $this->gap();
        $this->contentH = $n * $step - $this->gap();
        $this->offset = max(0.0, min($this->maxOffset(), $this->offset));
        $first = max(0, (int)floor($this->offset / $step));
        $last = min($n - 1, (int)floor(($this->offset + $h) / $step));
        $keep = [];
        $anim = !empty($this->p['animate']);
        for ($i = $first; $i <= $last; $i++) {
            $r = $this->row($i);
            $dx = 0.0;
            if ($anim) {
                $id = spl_object_id($r);
                if (!$this->first && !isset($this->seen[$id]) && !isset($this->appear[$id])) {
                    $this->appear[$id] = 0.0;
                    App::$current?->animate(350, function (float $t) use ($id) {
                        $this->appear[$id] = $t;
                    }, 'out', function () use ($id) {
                        unset($this->appear[$id]);
                    });
                }
                $this->seen[$id] = true;
                $dx = isset($this->appear[$id]) ? 40 * (1 - $this->appear[$id]) : 0.0;
            }
            $r->layout($x + $dx, $this->rowY($r, $i, $step), $w - 8, $this->rowH);
            $keep[$i] = $r;
        }
        if ($this->dragFrom >= 0 && $this->dragFrom < $n && !isset($keep[$this->dragFrom])) {
            $r = $this->row($this->dragFrom); // the dragged row stays even when it is scrolled out
            $r->layout($x, $this->rowY($r, $this->dragFrom, $step), $w - 8, $this->rowH);
            $keep[$this->dragFrom] = $r;
        }
        $this->rows = $keep;
        $this->first = false;
        if (isset($this->p['reorder'])) {
            if (count(self::$lists) > 32) {
                self::$lists = [];
            }
            self::$lists[spl_object_id($this)] = $this;
            foreach ($this->rows as $r) {
                $hd = self::handleOf($r);
                if ($hd !== null) {
                    $hd->rowText = Drag::textOf($r);
                }
            }
        }
    }

    // ---- {list reorder=...}: a row is dragged by its {handle} (or, without one, after a long press) to a new place

    private int $dragFrom = -1;
    private int $dragTo = -1;
    /** pointer y, and its distance from the dragged row's top */
    private float $dragY = 0;
    private float $grabDy = 0;
    private ?Widget $dragRow = null;
    /** a press on a row without a handle: [row, x, y, time] (held 0.45 s: the drag starts) */
    private ?array $press = null;
    private int $timer = 0;
    /** row => displacement (px) while the other rows make room, eased toward its target every frame */
    private array $shift = [];
    /** the dropped row slides from where it was let go into its slot */
    private ?Widget $settleRow = null;
    private float $settleFrom = 0;
    private float $settleT = 1.0;
    /** lists with reorder= of the last frames (accessibility: a handle moves its row) */
    private static array $lists = [];

    /** where row $i is drawn: its slot, displaced while another row is dragged over it */
    private function rowY(Widget $r, int $i, float $step): float
    {
        $slot = $this->y + $i * $step - $this->offset;
        if ($i === $this->dragFrom) {
            return max($this->y - $this->rowH / 2, min($this->y + $this->h - $this->rowH / 2, $this->dragY - $this->grabDy));
        }
        $slot += $this->shift[$i] ?? 0.0;
        if ($r === $this->settleRow) {
            return $this->settleFrom + ($slot - $this->settleFrom) * $this->settleT;
        }
        return $slot;
    }

    private function stepH(): float { return $this->rowH + $this->gap(); }

    /** the row a dragged row over pointer y would land on */
    private function updateTarget(): void
    {
        $n = $this->count();
        $this->dragTo = max(0, min($n - 1, (int)round(($this->dragY - $this->grabDy - $this->y + $this->offset) / $this->stepH())));
    }

    /** the displacement row $i moves to so the dragged row fits at its target */
    private function targetShift(int $i): float
    {
        [$f, $t] = [$this->dragFrom, $this->dragTo];
        if ($i === $f) {
            return 0.0;
        }
        if ($f < $t && $i > $f && $i <= $t) {
            return -$this->stepH();
        }
        if ($f > $t && $i >= $t && $i < $f) {
            return $this->stepH();
        }
        return 0.0;
    }

    private static function handleOf(Widget $w): ?DragHandle
    {
        if ($w instanceof DragHandle) {
            return $w;
        }
        foreach ($w->children() as $k) {
            $h = self::handleOf($k);
            if ($h !== null) {
                return $h;
            }
        }
        return null;
    }

    private static function hasHandle(Widget $w): bool
    {
        if ($w instanceof DragHandle) {
            return true;
        }
        foreach ($w->children() as $k) {
            if (self::hasHandle($k)) {
                return true;
            }
        }
        return false;
    }

    private static function holds(Widget $w, Widget $t): bool
    {
        if ($w === $t) {
            return true;
        }
        foreach ($w->children() as $k) {
            if (self::holds($k, $t)) {
                return true;
            }
        }
        return false;
    }

    private function startDrag(int $i, float $py, App $app): void
    {
        $this->dragFrom = $this->dragTo = $i;
        $this->grabDy = $py - ($this->y + $i * $this->stepH() - $this->offset);
        $this->dragY = $py;
        $this->dragRow = $this->rows[$i] ?? null;
        $this->press = null;
        $this->shift = [];
        $this->cancelDrag();
        \Phpn\Ui\Gesture::$owner = $this;
        \Phpn\Ui\Gesture::$scrolls++; // a pending tap or long press on the row is cancelled
        $this->ensureTimer($app);
    }

    private function ensureTimer(App $app): void
    {
        if ($this->timer === 0) {
            $this->timer = $app->every(16, fn () => $this->tickDrag($app));
        }
    }

    private function stopTimer(App $app): void
    {
        $app->stop($this->timer);
        $this->timer = 0;
    }

    /** every frame while a row is pressed or dragged: the long press, auto-scroll near the edges, rows making room */
    private function tickDrag(App $app): bool
    {
        if ($this->dragFrom < 0) {
            if ($this->press !== null && __ui_now() - $this->press[3] >= 0.45 && \Phpn\Ui\Gesture::$owner === null && Hold::$node === null) {
                $this->startDrag($this->press[0], $this->press[2], $app);
                return true;
            }
            if ($this->press === null) {
                $this->stopTimer($app);
            }
            return false;
        }
        $edge = 48.0;
        $v = 0.0;
        if ($this->dragY < $this->y + $edge) {
            $v = -min(1.0, ($this->y + $edge - $this->dragY) / $edge) * 14;
        } elseif ($this->dragY > $this->y + $this->h - $edge) {
            $v = min(1.0, ($this->dragY - ($this->y + $this->h - $edge)) / $edge) * 14;
        }
        if ($v != 0) {
            $this->offset = max(0.0, min($this->maxOffset(), $this->offset + $v));
        }
        $this->updateTarget();
        $step = $this->stepH();
        $first = max(0, (int)floor($this->offset / $step) - 1);
        $last = min($this->count() - 1, (int)floor(($this->offset + $this->h) / $step) + 1);
        for ($i = $first; $i <= $last; $i++) {
            $target = $this->targetShift($i);
            $cur = $this->shift[$i] ?? 0.0;
            $this->shift[$i] = abs($target - $cur) < 0.5 ? $target : $cur + ($target - $cur) * 0.35;
        }
        return true;
    }

    private function drop(App $app): void
    {
        [$from, $to] = [$this->dragFrom, $this->dragTo];
        $this->settleRow = $this->dragRow;
        $this->settleFrom = max($this->y - $this->rowH / 2, min($this->y + $this->h - $this->rowH / 2, $this->dragY - $this->grabDy));
        $this->dragFrom = $this->dragTo = -1;
        $this->dragRow = null;
        $this->shift = [];
        $this->stopTimer($app);
        if (\Phpn\Ui\Gesture::$owner === $this) {
            \Phpn\Ui\Gesture::$owner = null;
        }
        if ($this->settleRow !== null) {
            $this->settleT = 0.0;
            $app->animate(180, function (float $t) {
                $this->settleT = $t;
            }, 'out', function () {
                $this->settleRow = null;
                $this->settleT = 1.0;
            });
        }
        if ($from !== $to) {
            $this->fire('reorder', $from, $to);
        }
    }

    public function event(array $e, App $app): bool
    {
        if (isset($this->p['reorder']) && empty($this->p['disabled'])) {
            $r = $this->reorderEvent($e, $app);
            if ($r !== null) {
                return $r;
            }
        }
        return parent::event($e, $app);
    }

    /** null: not a reorder gesture (the list scrolls, the rows get the event) */
    private function reorderEvent(array $e, App $app): ?bool
    {
        $t = $e['type'];
        if ($this->dragFrom >= 0) {
            if (isset($e['y']) && $t !== 'scroll') {
                $this->dragY = (float)$e['y'];
                $this->updateTarget();
            }
            if ($t === 'up') {
                $this->drop($app);
            } elseif ($t === 'key' && ($e['key'] ?? '') === 'Escape') {
                $this->dragTo = $this->dragFrom; // cancelled: back to its place
                $this->drop($app);
            }
            return true;
        }
        if ($t === 'down' && isset($e['x']) && $this->contains($e['x'], $e['y']) && (int)($e['button'] ?? 1) === 1) {
            $i = (int)floor(($e['y'] - $this->y + $this->offset) / $this->stepH());
            $row = $this->rows[$i] ?? null;
            if ($row === null || !$row->contains($e['x'], $e['y'])) {
                return null;
            }
            if (Root::deepest([$row], $e['x'], $e['y'], fn (Widget $w) => $w instanceof DragHandle) !== null) {
                $this->startDrag($i, $e['y'], $app);
                return true;
            }
            if (!self::hasHandle($row)) {
                $this->press = [$i, $e['x'], $e['y'], __ui_now()];
                $this->ensureTimer($app);
            }
            return null;
        }
        if ($this->press !== null && ($t === 'up' || ($t === 'move' && (abs($e['x'] - $this->press[1]) > 8 || abs($e['y'] - $this->press[2]) > 8)))) {
            $this->press = null;
        }
        return null;
    }

    /** accessibility: the row holding handle $h moves by $dir (-1 up, 1 down) */
    public static function moveByHandle(DragHandle $h, int $dir): bool
    {
        foreach (self::$lists as $l) {
            foreach ($l->rows as $i => $r) {
                if (self::holds($r, $h)) {
                    $to = max(0, min($l->count() - 1, $i + $dir));
                    if ($to !== $i) {
                        $l->fire('reorder', $i, $to);
                    }
                    return true;
                }
            }
        }
        return false;
    }

    public function a11y(): ?array
    {
        return ['role' => 'list', 'label' => (string)($this->p['label'] ?? ''), 'value' => $this->count() . ' items',
            'states' => isset($this->p['reorder']) ? ['reorderable'] : []];
    }

    public function draw(): void
    {
        if ($this->count() === 0) {
            $this->emptyCol?->draw();
            return;
        }
        __ui_clip($this->x, $this->y, $this->w, $this->h);
        $lifted = null;
        foreach ($this->rows as $i => $r) {
            if ($i === $this->dragFrom || ($this->dragFrom < 0 && $r === $this->settleRow)) {
                $lifted = $r; // drawn last, above the others
                continue;
            }
            $a = $this->appear[spl_object_id($r)] ?? null;
            if ($a !== null) {
                __ui_opacity($a);
            }
            $r->draw();
            if ($a !== null) {
                __ui_opacity(1);
            }
        }
        if ($lifted !== null) {
            $k = $this->dragFrom >= 0 ? 1.0 : 1 - $this->settleT;
            __ui_rect($lifted->x + 2, $lifted->y + 5, $lifted->w - 4, $lifted->h, Root::argb(0x000000, 0.16 * $k), 14);
            __ui_rect($lifted->x, $lifted->y, $lifted->w, $lifted->h, Root::argb(Theme::rgb(Theme::SURFACE), $k), 12);
            $lifted->draw();
        }
        __ui_unclip();
        $this->drawScrollbar();
        Pull::draw($this);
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

// ===================================================================== overlays

/**
 * A layer shown above the page (dialog, sheet, menu). Takes 0x0 space in the tree;
 * when open it is registered in Root::$overlays and Root draws it above the page.
 */
abstract class Overlay extends Node
{
    /** appear animation 0..1 (also runs backwards when the overlay closes) */
    public float $k = 1.0;
    private bool $shown = false;
    /** closed, but still on screen while the exit animation runs (receives no events) */
    public bool $closing = false;
    protected int $anim = 0;

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $open = $this->isOpen();
        $ui = Host::$cur?->ui;
        if ($open) {
            Root::$overlays[] = $this;
            if (!$this->shown || $this->closing) {
                if (!$this->closing) {
                    $this->k = 0.0;
                }
                $this->closing = false;
                $this->opened();
                $this->animateTo(1.0);
            }
        } elseif ($this->shown) {
            self::closePopups($kids); // an open menu/calendar inside a closed panel is closed too
            if ($ui !== null && $this->k > 0) {
                $this->closing = true;
                $this->animateTo(0.0, function () {
                    $this->closing = false;
                    // gone now: until the next layout it must not act as the open (modal) top overlay,
                    // or an event in this same frame is swallowed
                    Root::$overlays = array_values(array_filter(Root::$overlays, fn ($o) => $o !== $this));
                    Host::$cur?->ui->invalidate();
                });
            } else {
                $this->k = 0.0;
            }
        }
        if (!$open && $this->closing) {
            Root::$overlays[] = $this;
        }
        $this->shown = $open;
    }

    /** called when the overlay starts to open */
    protected function opened(): void {}

    /** animate $k from its current value to $to */
    protected function animateTo(float $to, ?\Closure $done = null): void
    {
        $ui = Host::$cur?->ui;
        if ($ui === null) {
            $this->k = $to;
            return;
        }
        $from = $this->k;
        $ui->stop($this->anim);
        $this->anim = $ui->animate($this->animMs() * max(0.3, abs($to - $from)), function (float $t) use ($from, $to) {
            $this->k = $from + ($to - $from) * $t;
        }, 'out', $done);
    }

    private static function closePopups(array $kids): void
    {
        foreach ($kids as $k) {
            if (($k instanceof Dropdown || $k instanceof DatePicker) && $k->open) {
                $k->open = false;
            }
            if ($k instanceof Node || $k instanceof ScrollColumn) {
                self::closePopups($k->kids);
            }
        }
    }

    protected function animMs(): float { return 220; }

    protected function isOpen(): bool { return (bool)$this->pv('value', $this->pv('open', false)); }

    /** close: bind(false) / close */
    public function dismiss(): void
    {
        $this->fire('bind', false);
        $this->fire('close');
    }

    public function measure(float $maxW): array { return [0, 0]; }
    public function layout(float $x, float $y, float $w, float $h): void { parent::layout($x, $y, 0, 0); }
    public function draw(): void {}
    public function event(array $e, App $app): bool { return false; }
    public function children(): array { return []; }

    abstract public function olayout(float $x, float $y, float $w, float $h): void;
    abstract public function odraw(): void;

    /** panel (white area) bounds: clicking outside closes it */
    protected array $box = [0, 0, 0, 0];
    private bool $downOut = false;

    public function oevent(array $e, App $app): bool
    {
        if ($e['type'] === 'key' && ($e['key'] ?? '') === 'Escape') {
            $this->dismiss();
            return true;
        }
        [$bx, $by, $bw, $bh] = $this->box;
        $in = isset($e['x']) && $e['x'] >= $bx && $e['x'] < $bx + $bw && $e['y'] >= $by && $e['y'] < $by + $bh;
        if ($e['type'] === 'down') {
            $this->downOut = !$in;
        }
        if ($e['type'] === 'up' && !$in && $this->downOut) {
            $this->downOut = false;
            if (!$this->flag('persistent')) {
                $this->dismiss();
            }
            return true;
        }
        $changed = false;
        foreach ($this->content() as $k) {
            if ($k->event($e, $app)) {
                $changed = true;
            }
        }
        if ($e['type'] === 'move') {
            foreach ($this->content() as $k) {
                $this->hoverTree($k, $e['x'], $e['y']);
            }
            return true;
        }
        return $changed;
    }

    private function hoverTree(Widget $w, float $x, float $y): void
    {
        $w->hover = $w->contains($x, $y);
        foreach ($w->children() as $c) {
            $this->hoverTree($c, $x, $y);
        }
    }

    protected function scrim(float $x, float $y, float $w, float $h): void
    {
        __ui_rect($x, $y, $w, $h, Root::argb(0x000000, 0.4 * $this->k));
    }

    /** dialog / sheet content: a column that scrolls when it is taller than the panel */
    protected ?Pane $pane = null;

    protected function pane(): Pane
    {
        $this->pane ??= new Pane();
        $this->pane->set([], $this->kids);
        return $this->pane;
    }

    /** children that receive events (the pane, if there is one) */
    public function content(): array
    {
        return $this->pane !== null ? [$this->pane] : $this->kids;
    }

    protected function drawKids(): void
    {
        foreach ($this->content() as $k) {
            $k->draw();
        }
    }
}

/** {dialog bind=$open title="Delete?"}...{row}{button}...{/row}{/dialog} */
final class Dialog extends Overlay
{
    public function a11y(): ?array
    {
        return ['role' => 'dialog', 'label' => (string)$this->pv('title', ''), 'actions' => ['dismiss'], 'bounds' => $this->box];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action !== 'dismiss') {
            return false;
        }
        $this->dismiss();
        return true;
    }

    private float $th = 0;

    public function olayout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x; $this->y = $y; $this->w = $w; $this->h = $h;
        $dw = min($w - 48, (float)$this->pv('width', 360));
        $this->th = ($this->pv('title') !== null ? 34 : 0);
        $pane = $this->pane();
        $ch = $pane->measure($dw - 48 + 14)[1];
        $dh = min($h - 48, $ch + $this->th + 48); // a taller dialog scrolls its content
        $dx = $x + ($w - $dw) / 2;
        $dy = $y + ($h - $dh) / 2 + 16 * (1 - $this->k);
        $this->box = [$dx, $dy, $dw, $dh];
        $pane->layout($dx + 24, $dy + 24 + $this->th, $dw - 48 + 14, max(0, $dh - $this->th - 48));
    }

    public function odraw(): void
    {
        $this->scrim($this->x, $this->y, $this->w, $this->h);
        [$dx, $dy, $dw, $dh] = $this->box;
        __ui_opacity($this->k);
        __ui_rect($dx, $dy + 4, $dw, $dh, Root::argb(0x000000, 0.12), 18);
        __ui_rect($dx, $dy, $dw, $dh, Theme::SURFACE, 18);
        if (($t = $this->pv('title')) !== null) {
            Bidi::text($dx + 24, $dy + 22, self::fit((string)$t, 18, true, $dw - 48), 18, Theme::TEXT, true);
        }
        $this->drawKids();
        __ui_opacity(1);
    }
}

/**
 * Modal bottom sheet: {sheet bind=$open title="Sort"}...{/sheet}
 * Slides up over a dimmed backdrop; closes on a backdrop tap, Escape, the back button or by dragging
 * it down (unless `persistent`). `height` — fixed height (px, or a fraction of the screen if <= 1).
 */
final class Sheet extends Overlay
{
    public function a11y(): ?array
    {
        return ['role' => 'dialog', 'label' => (string)$this->pv('title', ''), 'actions' => ['dismiss'], 'bounds' => $this->box];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action !== 'dismiss') {
            return false;
        }
        $this->dismiss();
        return true;
    }

    /** drag offset (px down) */
    private float $drag = 0;
    private ?array $press = null;
    private bool $dragging = false;
    private float $vel = 0;
    private float $lastY = 0;
    private float $lastT = 0;

    protected function animMs(): float { return 300; }

    protected function opened(): void
    {
        $this->drag = 0;
        $this->dragging = false;
        $this->press = null;
    }

    public function olayout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x; $this->y = $y; $this->w = $w; $this->h = $h;
        $th = $this->pv('title') !== null ? 36 : 0;
        $pane = $this->pane();
        $ch = $pane->measure($w - 40 + 14)[1];
        if (isset($this->p['height'])) {
            $hv = (float)$this->p['height'];
            $sh = min($h - 24, $hv <= 1 ? $h * $hv : $hv);
        } else {
            // sized to the content, at most 90% of the screen: taller content scrolls inside
            $sh = min($h * 0.9, $ch + $th + 34 + 28);
        }
        $sy = $y + $h - $sh * $this->k + $this->drag;
        $this->box = [$x, $sy, $w, $sh];
        $ph = $sh - $th - 62;
        if ($ch > $ph + 0.5) {
            $ph += 24; // scrolling content runs closer to the bottom edge
        }
        $pane->layout($x + 20, $sy + 30 + $th, $w - 40 + 14, max(0, $ph));
    }

    /** how far the sheet is shown: 0..1 (the backdrop fades with it while dragging) */
    private function shownK(): float
    {
        $sh = max(1.0, $this->box[3]);
        return max(0.0, min(1.0, $this->k * (1 - $this->drag / $sh)));
    }

    protected function scrim(float $x, float $y, float $w, float $h): void
    {
        __ui_rect($x, $y, $w, $h, Root::argb(0x000000, 0.4 * $this->shownK()));
    }

    public function odraw(): void
    {
        $this->scrim($this->x, $this->y, $this->w, $this->h);
        [$sx, $sy, $sw, $sh] = $this->box;
        __ui_rect($sx, $sy - 3, $sw, $sh + 27, Root::argb(0x000000, 0.06 * $this->shownK()), 24);
        __ui_rect($sx, $sy, $sw, $sh + 24, Theme::SURFACE, 22);
        __ui_rect($sx + $sw / 2 - 20, $sy + 10, 40, 5, $this->dragging ? Theme::MUTED : Theme::BORDER, 3);
        if (($t = $this->pv('title')) !== null) {
            Bidi::text($sx + 20, $sy + 28, self::fit((string)$t, 18, true, $sw - 40), 18, Theme::TEXT, true);
        }
        __ui_clip($sx, $sy, $sw, max(0, min($sh, $this->y + $this->h - $sy)));
        $this->drawKids();
        __ui_unclip();
    }

    /** scrollables inside forget the drag the sheet took over */
    private static function cancelDrags(array $kids): void
    {
        foreach ($kids as $k) {
            if ($k instanceof \Phpn\Ui\Scrollable) {
                $k->cancelDrag();
            }
            self::cancelDrags($k->children());
        }
    }

    /** a scrolled list under the finger keeps the drag for itself */
    private static function scrolledAt(array $kids, float $x, float $y): bool
    {
        foreach ($kids as $k) {
            if (!$k->contains($x, $y)) {
                continue;
            }
            if ($k instanceof \Phpn\Ui\Scrollable && $k->offset > 0.5) {
                return true;
            }
            if (self::scrolledAt($k->children(), $x, $y)) {
                return true;
            }
        }
        return false;
    }

    public function oevent(array $e, App $app): bool
    {
        $t = $e['type'];
        [$bx, $by, $bw, $bh] = $this->box;
        $persistent = $this->flag('persistent');
        if ($t === 'down' && !$persistent && $e['y'] >= $by && $e['x'] >= $bx && $e['x'] < $bx + $bw) {
            $this->press = [$e['x'], $e['y'], self::scrolledAt($this->content(), $e['x'], $e['y'])];
            $this->lastY = $e['y'];
            $this->lastT = __ui_now();
            $this->vel = 0;
        } elseif ($t === 'move' && $this->press !== null) {
            $dx = $e['x'] - $this->press[0];
            $dy = $e['y'] - $this->press[1];
            if (!$this->dragging && !$this->press[2] && $dy > 8 && $dy > abs($dx) * 1.5) {
                $this->dragging = true; // the sheet follows the finger; children get no click
                \Phpn\Ui\Gesture::$owner = $this;
                self::cancelDrags($this->content());
                \Phpn\Ui\Gesture::$scrolls++;
                $app->stop($this->anim);
                $this->k = 1.0;
            }
            if ($this->dragging) {
                $this->drag = $dy > 0 ? $dy : $dy * 0.2; // upwards — with resistance
                $now = __ui_now();
                $this->vel = 0.6 * $this->vel + 0.4 * (($e['y'] - $this->lastY) / max(0.001, $now - $this->lastT));
                $this->lastY = $e['y'];
                $this->lastT = $now;
                return true;
            }
        } elseif ($t === 'up' && $this->press !== null) {
            $this->press = null;
            if ($this->dragging) {
                $this->dragging = false;
                \Phpn\Ui\Gesture::$owner = null;
                $from = $this->drag;
                $fling = $this->vel > 900 && __ui_now() - $this->lastT < 0.12;
                if ($from > $bh * 0.3 || ($fling && $from > 48)) {
                    // continue down from where the finger left it: fold the drag into $k
                    $this->k = $this->shownK();
                    $this->drag = 0;
                    $this->dismiss();
                } else {
                    $app->stop($this->anim);
                    $this->anim = $app->animate(220, function (float $k) use ($from) {
                        $this->drag = $from * (1 - $k);
                    }, 'out');
                }
                return true;
            }
        }
        return parent::oevent($e, $app);
    }
}

/** options list (dropdown menu) — created by Dropdown itself */
final class Menu extends Overlay
{
    public ?Dropdown $owner = null;
    private int $hi = -1;

    protected function animMs(): float { return 160; }
    protected function isOpen(): bool { return true; }

    public function dismiss(): void
    {
        $this->owner?->close();
    }

    public function olayout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x; $this->y = $y; $this->w = $w; $this->h = $h;
        $o = $this->owner;
        $n = count($o->opts());
        $mh = min($n * 44 + 8, 44 * 6 + 8);
        $fy = $o->y + $o->fieldTop() + 46;
        $my = $fy + $mh > $y + $h - 8 ? $o->y + $o->fieldTop() - $mh - 4 : $fy;
        $this->box = [$o->x, $my, $o->w, $mh];
    }

    public function odraw(): void
    {
        [$mx, $my, $mw, $mh] = $this->box;
        $mh *= 0.6 + 0.4 * $this->k;
        __ui_opacity($this->k);
        __ui_rect($mx, $my + 3, $mw, $mh, Root::argb(0x000000, 0.10), 12);
        __ui_rect($mx, $my, $mw, $mh, Theme::SURFACE, 12, Theme::BORDER, 1);
        __ui_clip($mx, $my, $mw, $mh);
        $i = 0;
        $cur = (string)$this->owner->pv('value', '');
        foreach ($this->owner->opts() as $val => $label) {
            $ry = $my + 4 + $i * 44;
            $sel = (string)$val === $cur;
            if ($i === $this->hi || $sel) {
                __ui_rect($mx + 4, $ry, $mw - 8, 44, $sel ? Theme::mix(Theme::SURFACE, Theme::PRIMARY, 0.12) : Theme::HOVER, 8);
            }
            Bidi::text($mx + 16, $ry + 13, self::fit((string)$label, 14, $sel, $mw - 56), 14, $sel ? Theme::PRIMARY : Theme::TEXT, $sel);
            if ($sel) {
                Icons::draw('check', $mx + $mw - 26, $ry + 22, 18, Theme::PRIMARY);
            }
            $i++;
        }
        __ui_unclip();
        __ui_opacity(1);
    }

    public function oevent(array $e, App $app): bool
    {
        [$mx, $my, $mw, $mh] = $this->box;
        $in = isset($e['x']) && $e['x'] >= $mx && $e['x'] < $mx + $mw && $e['y'] >= $my && $e['y'] < $my + $mh;
        if ($e['type'] === 'move') {
            $this->hi = $in ? (int)floor(($e['y'] - $my - 4) / 44) : -1;
            return true;
        }
        if ($e['type'] === 'up' && $in) {
            $keys = array_keys($this->owner->opts());
            $i = (int)floor(($e['y'] - $my - 4) / 44);
            if (isset($keys[$i])) {
                $this->owner->choose($keys[$i]);
            }
            return true;
        }
        if ($e['type'] === 'up' && !$in) {
            $this->dismiss();
            return true;
        }
        if ($e['type'] === 'key' && ($e['key'] ?? '') === 'Escape') {
            $this->dismiss();
            return true;
        }
        return false;
    }
}

/**
 * {item text="Rename" icon=edit tap={rename()} shortcut="F2" disabled=$locked} — an entry of a {menu} (a context menu
 * opened by a right click or a long press on its parent node). {divider} separates groups.
 */
final class MenuItem extends Node
{
    /** set by the menu when another item has an icon: the text lines up with theirs */
    public bool $indent = false;

    /** an item built in code (the text fields' Cut / Copy / Paste menu) */
    public static function make(string $text, string $icon, \Closure $tap, bool $disabled = false, string $shortcut = ''): MenuItem
    {
        $m = new MenuItem();
        $m->set(['text' => $text, 'icon' => $icon, 'tap' => $tap, 'disabled' => $disabled, 'shortcut' => $shortcut], []);
        return $m;
    }

    public function measure(float $maxW): array
    {
        $sc = (string)$this->pv('shortcut', '');
        return [Bidi::width((string)$this->pv('text', ''), 14) + 32 + ($this->pv('icon') ? 30 : 0) + ($sc !== '' ? Bidi::width($sc, 12) + 24 : 0), 40];
    }

    public function enabled(): bool { return !$this->flag('disabled') && isset($this->p['tap']); }

    /** drawn by the menu: $hi — highlighted (pointer or keyboard) */
    public function paint(bool $hi): void
    {
        if ($hi) {
            __ui_rect($this->x + 4, $this->y, $this->w - 8, $this->h, Theme::HOVER, 8);
        }
        $c = $this->enabled() ? Theme::TEXT : Theme::PLACEHOLDER;
        $icon = (string)$this->pv('icon', '');
        $text = (string)$this->pv('text', '');
        $sc = (string)$this->pv('shortcut', '');
        $tw = Bidi::width($text, 14);
        $ty = $this->y + ($this->h - 17.5) / 2;
        if ($this->rtl) {
            $x = $this->x + $this->w - 16;
            if ($icon !== '') {
                Icons::draw($icon, $x - 9, $this->y + $this->h / 2, 18, $this->enabled() ? Theme::MUTED : Theme::PLACEHOLDER);
            }
            if ($icon !== '' || $this->indent) {
                $x -= 30;
            }
            Bidi::text($x - $tw, $ty, $text, 14, $c, false, true);
            if ($sc !== '') {
                Bidi::text($this->x + 16, $ty + 1, $sc, 12, Theme::PLACEHOLDER);
            }
            return;
        }
        $x = $this->x + 16;
        if ($icon !== '') {
            Icons::draw($icon, $x + 9, $this->y + $this->h / 2, 18, $this->enabled() ? Theme::MUTED : Theme::PLACEHOLDER);
        }
        if ($icon !== '' || $this->indent) {
            $x += 30;
        }
        Bidi::text($x, $ty, $text, 14, $c);
        if ($sc !== '') {
            Bidi::text($this->x + $this->w - 16 - Bidi::width($sc, 12), $ty + 1, $sc, 12, Theme::PLACEHOLDER);
        }
    }

    public function draw(): void {}
    public function event(array $e, App $app): bool { return false; }

    public function a11y(): ?array
    {
        return ['role' => 'menuitem', 'label' => (string)$this->pv('text', ''), 'value' => $this->pv('shortcut'),
            'states' => $this->enabled() ? [] : ['disabled'], 'actions' => ['tap']];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action !== 'tap' || !$this->enabled()) {
            return false;
        }
        Root::$context?->dismiss();
        $this->trigger('tap');
        return true;
    }
}

/**
 * A context menu: opened by Root at the pointer (right click on desktop, long press on touch screens) for a text field
 * (Cut / Copy / Paste / Select all) or a node with a {menu}. Kept inside the window (it opens to the left / upwards
 * near the edges). Keyboard: Up / Down, Home / End, Enter or Space activates, Escape closes; a click elsewhere closes it.
 */
final class ContextMenu extends Overlay
{
    private int $hi = -1;

    /** @param list<Widget> $items MenuItem (or Divider) nodes */
    public function __construct(public array $items = [], public float $px = 0, public float $py = 0)
    {
        $this->k = 0.0;
        $this->animateTo(1.0);
    }

    protected function animMs(): float { return 120; }
    protected function isOpen(): bool { return true; }

    public function dismiss(): void
    {
        if (Root::$context === $this) {
            Root::$context = null;
        }
        Root::$overlays = array_values(array_filter(Root::$overlays, fn ($o) => $o !== $this));
        Host::$cur?->ui->invalidate();
    }

    public function inside(float $x, float $y): bool
    {
        [$bx, $by, $bw, $bh] = $this->box;
        return $x >= $bx && $x < $bx + $bw && $y >= $by && $y < $by + $bh;
    }

    public function olayout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x; $this->y = $y; $this->w = $w; $this->h = $h;
        $this->rtl = Dir::$rtl;
        $mw = 180.0;
        $mh = 8.0;
        $icons = false;
        foreach ($this->items as $it) {
            $icons = $icons || ($it instanceof MenuItem && (string)$it->pv('icon', '') !== '');
        }
        foreach ($this->items as $it) {
            if ($it instanceof MenuItem) {
                $it->indent = $icons;
            }
            $mw = max($mw, $it->measure($w)[0] + ($icons && $it instanceof MenuItem && !$it->pv('icon') ? 30 : 0));
            $mh += $it instanceof MenuItem ? 40 : 9;
        }
        $mw = min($mw, $w - 16);
        // open at the pointer (to its left in a right-to-left layout), flipped to stay inside the window
        $mx = $this->rtl ? $this->px - $mw : $this->px;
        if ($mx + $mw > $x + $w - 8) {
            $mx = $this->px - $mw;
        }
        if ($mx < $x + 8) {
            $mx = min($this->px, $x + $w - 8 - $mw);
        }
        $mx = max($x + 8, $mx);
        $my = $this->py + $mh > $y + $h - 8 ? $this->py - $mh : $this->py;
        $my = max($y + 8, min($my, $y + $h - 8 - $mh));
        $this->box = [$mx, $my, $mw, $mh];
        $iy = $my + 4;
        foreach ($this->items as $it) {
            $ih = $it instanceof MenuItem ? 40.0 : 9.0;
            $it->layout($mx, $iy, $mw, $ih);
            $iy += $ih;
        }
    }

    public function odraw(): void
    {
        [$mx, $my, $mw, $mh] = $this->box;
        __ui_opacity($this->k);
        __ui_rect($mx, $my + 4, $mw, $mh, Root::argb(0x000000, 0.12), 12);
        __ui_rect($mx, $my, $mw, $mh, Theme::SURFACE, 12, Theme::BORDER, 1);
        foreach ($this->items as $i => $it) {
            if ($it instanceof MenuItem) {
                $it->paint($i === $this->hi && $it->enabled());
            } else {
                __ui_line($mx + 10, $it->y + 4.5, $mx + $mw - 10, $it->y + 4.5, Theme::BORDER, 1);
            }
        }
        __ui_opacity(1);
    }

    public function a11y(): ?array { return ['role' => 'menu', 'label' => '', 'bounds' => $this->box]; }
    public function a11yChildren(): array { return array_values(array_filter($this->items, fn ($i) => $i instanceof MenuItem)); }

    /** the item index under the point (-1: none) */
    private function at(float $x, float $y): int
    {
        foreach ($this->items as $i => $it) {
            if ($it instanceof MenuItem && $it->contains($x, $y)) {
                return $i;
            }
        }
        return -1;
    }

    /** the next enabled item from $from in direction $dir */
    private function step(int $from, int $dir): int
    {
        $n = count($this->items);
        for ($k = 1; $k <= $n; $k++) {
            $i = (($from + $dir * $k) % $n + $n) % $n;
            if ($this->items[$i] instanceof MenuItem && $this->items[$i]->enabled()) {
                return $i;
            }
        }
        return -1;
    }

    private function activate(int $i): void
    {
        $it = $this->items[$i] ?? null;
        if (!$it instanceof MenuItem || !$it->enabled()) {
            return;
        }
        $this->dismiss();
        $it->trigger('tap');
    }

    public function oevent(array $e, App $app): bool
    {
        $t = $e['type'];
        if ($t === 'key') {
            $key = $e['key'] ?? (($e['text'] ?? '') === ' ' ? 'Space' : null);
            if ($key === 'Escape') {
                $this->dismiss();
            } elseif ($key === 'Up') {
                $this->hi = $this->step($this->hi < 0 ? 0 : $this->hi, -1);
            } elseif ($key === 'Down' || $key === 'Tab') {
                $this->hi = $this->step($this->hi < 0 ? -1 : $this->hi, 1);
            } elseif ($key === 'Home') {
                $this->hi = $this->step(-1, 1);
            } elseif ($key === 'End') {
                $this->hi = $this->step(0, -1);
            } elseif (($key === 'Enter' || $key === 'Space') && $this->hi >= 0) {
                $this->activate($this->hi);
            }
            return true;
        }
        if (!isset($e['x'])) {
            return false;
        }
        if ($t === 'move') {
            $i = $this->at($e['x'], $e['y']);
            $this->hi = $i >= 0 && $this->items[$i]->enabled() ? $i : -1;
            return true;
        }
        if ($t === 'up' && $this->inside($e['x'], $e['y'])) {
            $i = $this->at($e['x'], $e['y']);
            if ($i >= 0) {
                $this->activate($i);
            }
            return true;
        }
        return $t === 'down' || $t === 'up';
    }
}

/** {handle} — the grip of a row in a {list reorder}: dragging it moves the row */
final class DragHandle extends Node
{
    /** the text of its row (set by the list): the accessibility label "Reorder <text>" */
    public string $rowText = '';

    public function measure(float $maxW): array
    {
        $s = (float)$this->pv('size', 24);
        return [$s, $s];
    }

    public function cursor(): string { return 'pointer'; }

    public function draw(): void
    {
        Icons::draw('grip', $this->x + $this->w / 2, $this->y + $this->h / 2, min($this->w, $this->h), $this->hover ? Theme::TEXT : Theme::MUTED);
    }

    public function a11y(): ?array
    {
        $row = $this->rowText !== '' ? ' ' . $this->rowText : '';
        return ['role' => 'button', 'label' => (string)$this->pv('label', 'Reorder' . $row), 'actions' => ['increment', 'decrement']];
    }

    /** a screen reader moves the row up (decrement) or down (increment) */
    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        return ($action === 'increment' || $action === 'decrement') && VList::moveByHandle($this, $action === 'increment' ? 1 : -1);
    }
}

/**
 * Drag and drop between nodes: {card drag=$task} is draggable (press and move), {column drop={moveTo($value, 'done')}}
 * accepts it ($value is the dragged node's drag= value). While dragging a chip with the label follows the pointer
 * (drag_label=, else the node's text) and the drop target under it is outlined. Files dragged from the OS onto the
 * window go to the node under the pointer that has files={...} ($value: list of paths), else to $app->onDrop().
 */
final class Drag
{
    /** pressed on a draggable node; becomes a drag once the pointer moves 8 px */
    public static ?Node $armed = null;
    public static ?Node $source = null;
    public static mixed $payload = null;
    public static float $x = 0;
    public static float $y = 0;
    private static float $sx = 0;
    private static float $sy = 0;
    /** the drop target under the pointer */
    public static ?Node $over = null;
    /** a node with files= under files dragged from the OS */
    public static ?Widget $osTarget = null;
    private static string $label = '';

    /** Root: null — not part of a drag (the event goes on), bool — handled */
    public static function event(array $e, array $layer): ?bool
    {
        $t = $e['type'];
        if ($t === 'down' && (int)($e['button'] ?? 1) === 1 && isset($e['x'])) {
            $d = Root::deepest($layer, $e['x'], $e['y'], fn (Widget $w) => $w instanceof Node && array_key_exists('drag', $w->p) && !$w->flag('disabled'));
            self::$armed = $d instanceof Node ? $d : null;
            self::$sx = $e['x'];
            self::$sy = $e['y'];
            return null;
        }
        if (self::$source === null) {
            if ($t === 'move' && self::$armed !== null && (abs($e['x'] - self::$sx) > 8 || abs($e['y'] - self::$sy) > 8)
                && \Phpn\Ui\Gesture::$owner === null) {
                self::$source = self::$armed;
                self::$armed = null;
                self::$payload = self::$source->p['drag'];
                self::$label = isset(self::$source->p['drag_label']) ? (string)self::$source->p['drag_label'] : self::textOf(self::$source);
                \Phpn\Ui\Gesture::$owner = self::$source; // scrolling parents let go
                \Phpn\Ui\Gesture::$scrolls++;               // pending long presses and taps are cancelled
            } elseif ($t === 'up') {
                self::$armed = null;
                return null;
            } else {
                return null;
            }
        }
        if (isset($e['x'])) {
            self::$x = $e['x'];
            self::$y = $e['y'];
            $src = self::$source;
            $o = Root::deepest($layer, $e['x'], $e['y'], fn (Widget $w) => $w instanceof Node && isset($w->p['drop']) && $w !== $src);
            self::$over = $o instanceof Node ? $o : null;
        }
        if ($t === 'up') {
            $target = self::$over;
            $payload = self::$payload;
            self::end();
            $target?->trigger('drop', $payload);
            return true;
        }
        if ($t === 'key' && ($e['key'] ?? '') === 'Escape') {
            self::end();
            return true;
        }
        return $t === 'move' || $t === 'down';
    }

    public static function end(): void
    {
        if (\Phpn\Ui\Gesture::$owner === self::$source) {
            \Phpn\Ui\Gesture::$owner = null;
        }
        self::$source = self::$over = self::$armed = null;
        self::$payload = null;
        Host::$cur?->ui->invalidate();
    }

    /** the text inside a node (the drag chip's label) */
    public static function textOf(Widget $w): string
    {
        if ($w instanceof Text) {
            return (string)($w->p['text'] ?? '');
        }
        $out = [];
        foreach ($w->children() as $k) {
            $t = self::textOf($k);
            if ($t !== '') {
                $out[] = $t;
            }
        }
        return implode(' ', $out);
    }

    /** Root::draw: the target outline and the chip under the pointer */
    public static function draw(): void
    {
        foreach ([self::$over, self::$osTarget] as $o) {
            if ($o !== null) {
                __ui_rect($o->x - 2, $o->y - 2, $o->w + 4, $o->h + 4, Root::argb(Theme::rgb(Theme::PRIMARY), 0.08), 12, Theme::PRIMARY, 2);
            }
        }
        if (self::$source === null) {
            return;
        }
        $label = self::$label !== '' ? self::$label : '…';
        $tw = min(220.0, Bidi::width($label, 14));
        $w = $tw + 28;
        $x = self::$x + 12;
        $y = self::$y + 8;
        __ui_rect($x, $y + 3, $w, 34, Root::argb(0x000000, 0.18), 17);
        __ui_rect($x, $y, $w, 34, Theme::SURFACE, 17, Theme::PRIMARY, 1.5);
        Bidi::text($x + 14, $y + 8, Node::clip($label, 14, $tw), 14, Theme::TEXT);
    }
}

/** base for field-style pickers (dropdown, date_picker): label, hint, error */
abstract class Field extends Node
{
    public function measure(float $maxW): array
    {
        return [$this->flag('full') || !isset($this->p['width']) ? $maxW : (float)$this->p['width'], 46 + $this->fieldTop() + $this->errorH()];
    }

    public function fieldTop(): float { return isset($this->p['label']) ? 22 : 0; }

    abstract protected function shown(): string;
    abstract protected function icon(): string;
    abstract protected function active(): bool;

    public function a11y(): ?array
    {
        $st = $this->active() ? ['expanded'] : [];
        if (!empty($this->p['error'])) {
            $st[] = 'invalid';
        }
        if ($this->flag('disabled')) {
            $st[] = 'disabled';
        }
        return ['role' => 'combobox', 'label' => (string)($this->p['label'] ?? $this->p['hint'] ?? ''), 'value' => $this->shown(),
            'states' => $st, 'actions' => ['tap'], 'leaf' => true];
    }

    public function draw(): void
    {
        if (isset($this->p['label'])) {
            Bidi::text($this->x + 2, $this->y, (string)$this->p['label'], 13, Theme::MUTED, true);
        }
        $y = $this->y + $this->fieldTop();
        $err = !empty($this->p['error']);
        $on = $this->active();
        __ui_rect($this->x, $y, $this->w, 46, $this->hover && !$on ? Theme::HOVER : Theme::SURFACE, 10, $err ? Theme::DANGER : ($on ? Theme::PRIMARY : Theme::BORDER), $on || $err ? 2 : 1);
        $txt = $this->shown();
        $ph = $txt === '';
        $txt = $ph ? (string)$this->pv('hint', 'Select') : $txt;
        Bidi::text($this->x + 14, $y + 14, self::fit($txt, 15, false, $this->w - 54), 15, $ph ? Theme::PLACEHOLDER : Theme::TEXT);
        Icons::draw($this->icon(), $this->x + $this->w - 24, $y + 23, 18, Theme::MUTED);
        $this->drawError();
    }

    protected function fieldHit(array $e): bool
    {
        $y = $this->y + $this->fieldTop();
        return $e['type'] === 'up' && $e['x'] >= $this->x && $e['x'] < $this->x + $this->w && $e['y'] >= $y && $e['y'] < $y + 46;
    }
}

/** {dropdown bind=$city options=$cities label="City" hint="Select"} */
final class Dropdown extends Field
{
    public bool $open = false;
    private ?Menu $menu = null;

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        if ($this->open) {
            $this->menu ??= new Menu();
            $this->menu->owner = $this;
            $this->menu->set(['value' => true], []);
        }
    }

    public function opts(): array
    {
        $o = (array)$this->pv('options', []);
        return array_is_list($o) ? array_combine(array_map('strval', $o), $o) : $o;
    }

    protected function shown(): string
    {
        $v = $this->pv('value');
        if ($v === null || $v === '') {
            return '';
        }
        return (string)($this->opts()[(string)$v] ?? $v);
    }

    protected function icon(): string { return $this->open ? 'chevron-up' : 'chevron-down'; }
    protected function active(): bool { return $this->open; }

    public function close(): void
    {
        $this->open = false;
        $this->menu = null;
        $this->fire('blur');
        Host::$cur?->ui->invalidate();
    }

    public function choose(mixed $v): void
    {
        $this->p['value'] = $v;
        $this->fire('bind', $v);
        $this->fire('change', $v);
        $this->close();
    }

    public function event(array $e, App $app): bool
    {
        if ($this->flag('disabled') || !$this->fieldHit($e)) {
            return false;
        }
        $this->open = true;
        return true;
    }
}

/**
 * {date_picker bind=$due label="Due date" min=today max="2027-12-31" clearable} — value is a 'Y-m-d' string.
 * A field that opens a calendar dialog; with `inline` the month grid itself is drawn in place
 * (e.g. inside a {sheet}). Works with form=$f name=due like any other field.
 */
final class DatePicker extends Field
{
    public bool $open = false;
    private ?Calendar $cal = null;
    /** inline mode: the visible month */
    private ?Month $month = null;
    private string $seen = '';

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $v = (string)($this->p['value'] ?? '');
        if ($this->flag('inline')) {
            if ($this->month === null || ($v !== $this->seen && Month::valid($v))) {
                $this->month = new Month($v); // jump to a value set from outside
                $this->month->limits($this->p);
                $this->month->clamp();
            }
            $this->month->limits($this->p);
        }
        $this->seen = $v;
        if ($this->open) {
            if ($this->cal === null) {
                $this->cal = new Calendar($v);
                $this->cal->month->limits($this->p);
                $this->cal->month->clamp();
            }
            $this->cal->owner = $this;
            $this->cal->month->limits($this->p);
            $this->cal->set(['value' => true], []);
        }
    }

    public function measure(float $maxW): array
    {
        if (!$this->flag('inline')) {
            return parent::measure($maxW);
        }
        $w = isset($this->p['width']) ? min($maxW, (float)$this->p['width']) : $maxW;
        return [$w, $this->fieldTop() + Month::H + 8 + $this->errorH()];
    }

    protected function shown(): string
    {
        $v = (string)($this->pv('value') ?? '');
        return Month::valid($v) ? \Phpn\I18n::date((int)strtotime(substr($v, 0, 10)), 'long') : $v;
    }

    protected function icon(): string { return 'calendar'; }
    protected function active(): bool { return $this->open; }

    public function draw(): void
    {
        if (!$this->flag('inline')) {
            parent::draw();
            return;
        }
        if (isset($this->p['label'])) {
            Bidi::text($this->x + 2, $this->y, (string)$this->p['label'], 13, Theme::MUTED, true);
        }
        $y = $this->y + $this->fieldTop();
        __ui_rect($this->x, $y, $this->w, Month::H + 8, Theme::SURFACE, 14, !empty($this->p['error']) ? Theme::DANGER : Theme::BORDER, 1);
        $this->month?->draw($this->x + 4, $y + 4, $this->w - 8, (string)($this->pv('value') ?? ''), $this->flag('disabled'));
        $this->drawError();
    }

    public function close(): void
    {
        $this->open = false;
        $this->cal = null;
        $this->fire('blur');
        Host::$cur?->ui->invalidate();
    }

    public function choose(?string $v, bool $close = true): void
    {
        $this->p['value'] = $v;
        $this->seen = (string)$v;
        $this->fire('bind', $v);
        $this->fire('change', $v);
        if ($close) {
            $this->close();
        } else {
            $this->fire('blur');
        }
    }

    public function event(array $e, App $app): bool
    {
        if ($this->flag('disabled')) {
            return false;
        }
        if ($this->flag('inline')) {
            if ($e['type'] !== 'up' || $this->month === null || !$this->contains($e['x'], $e['y'])) {
                return false;
            }
            $hit = $this->month->hit($e['x'], $e['y'], $this->x + 4, $this->y + $this->fieldTop() + 4, $this->w - 8);
            if ($hit !== null && $hit[0] === 'day') {
                $this->choose($hit[1], false);
            }
            return $hit !== null;
        }
        if (!$this->fieldHit($e)) {
            return false;
        }
        $this->open = true;
        return true;
    }
}

/** month grid shared by the calendar dialog and the inline date_picker: header, weekdays, 6 rows of days */
final class Month
{
    /** grid height: header + weekdays + 6 rows */
    public const H = 48 + 26 + 6 * 40;
    public int $y;
    public int $m;
    public string $min = '';
    public string $max = '';

    public function __construct(string $value = '')
    {
        $ts = self::valid($value) ? (int)strtotime(substr($value, 0, 10)) : time();
        $this->y = (int)date('Y', $ts);
        $this->m = (int)date('n', $ts);
    }

    public static function valid(string $v): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}/', $v);
    }

    private static function day(mixed $v): string
    {
        $v = (string)($v ?? '');
        return $v === 'today' ? date('Y-m-d') : (self::valid($v) ? substr($v, 0, 10) : '');
    }

    /** min= / max= ('Y-m-d' or 'today') */
    public function limits(array $p): void
    {
        $this->min = self::day($p['min'] ?? null);
        $this->max = self::day($p['max'] ?? null);
    }

    /** keep the shown month inside min/max (an empty value opens on today, which may be outside) */
    public function clamp(): void
    {
        if ($this->min !== '' && $this->iso($this->days()) < $this->min) {
            $this->show($this->min);
        } elseif ($this->max !== '' && $this->iso(1) > $this->max) {
            $this->show($this->max);
        }
    }

    public function allowed(string $iso): bool
    {
        return ($this->min === '' || $iso >= $this->min) && ($this->max === '' || $iso <= $this->max);
    }

    private function iso(int $d): string
    {
        return sprintf('%04d-%02d-%02d', $this->y, $this->m, $d);
    }

    private function days(): int
    {
        return (int)date('t', (int)strtotime($this->iso(1)));
    }

    public function canShift(int $d): bool
    {
        return $d < 0 ? $this->min === '' || $this->iso(1) > $this->min : $this->max === '' || $this->iso($this->days()) < $this->max;
    }

    public function shift(int $d): void
    {
        if (!$this->canShift($d)) {
            return;
        }
        $this->m += $d;
        if ($this->m < 1) {
            $this->m = 12;
            $this->y--;
        } elseif ($this->m > 12) {
            $this->m = 1;
            $this->y++;
        }
    }

    public function show(string $iso): void
    {
        $this->y = (int)substr($iso, 0, 4);
        $this->m = (int)substr($iso, 5, 2);
    }

    /** [day, x, y, cell width] */
    private function cells(float $bx, float $by, float $bw): array
    {
        $lead = (int)date('N', (int)strtotime($this->iso(1))) - 1; // weeks start on Monday
        $cw = $bw / 7;
        $out = [];
        for ($d = 1, $n = $this->days(); $d <= $n; $d++) {
            $i = $lead + $d - 1;
            $out[] = [$d, $bx + ($i % 7) * $cw, $by + 74 + intdiv($i, 7) * 40, $cw];
        }
        return $out;
    }

    public function draw(float $bx, float $by, float $bw, string $sel, bool $disabled = false): void
    {
        [$months, $week] = \Phpn\I18n::calendar();
        $title = $months[$this->m - 1] . ' ' . $this->y;
        $tw = Bidi::width($title, 17, true);
        Bidi::text($bx + ($bw - $tw) / 2, $by + 15, $title, 17, Theme::TEXT, true);
        foreach ([-1, 1] as $d) {
            $cx = $d < 0 ? $bx + 26 : $bx + $bw - 26;
            if ($this->canShift($d)) {
                __ui_circle($cx, $by + 25, 17, Theme::HOVER);
            }
            Icons::draw($d < 0 ? 'chevron-left' : 'chevron-right', $cx, $by + 25, 18, $this->canShift($d) ? Theme::TEXT : Theme::PLACEHOLDER);
        }
        $cw = $bw / 7;
        foreach ($week as $i => $wd) {
            $ww = Bidi::width($wd, 12, true);
            Bidi::text($bx + $i * $cw + ($cw - $ww) / 2, $by + 52, $wd, 12, $i >= 5 ? Theme::DANGER : Theme::MUTED, true);
        }
        $sel = substr($sel, 0, 10);
        $today = date('Y-m-d');
        $r = min(18.0, $cw / 2 - 2);
        foreach ($this->cells($bx, $by, $bw) as [$d, $cx, $cy, $cwid]) {
            $iso = $this->iso($d);
            $mx = $cx + $cwid / 2;
            $ok = !$disabled && $this->allowed($iso);
            $c = $ok ? Theme::TEXT : Theme::PLACEHOLDER;
            if ($iso === $sel) {
                __ui_circle($mx, $cy + 20, $r, $ok ? Theme::PRIMARY : Theme::BORDER);
                $c = $ok ? Theme::ON_PRIMARY : Theme::MUTED;
            } elseif ($iso === $today) {
                __ui_circle($mx, $cy + 20, $r, Theme::PRIMARY);
                __ui_circle($mx, $cy + 20, $r - 1.5, Theme::SURFACE);
                $c = $ok ? Theme::PRIMARY : $c;
            }
            $t = (string)$d;
            $tw = Bidi::width($t, 14, $iso === $today || $iso === $sel);
            Bidi::text($mx - $tw / 2, $cy + 11, $t, 14, $c, $iso === $today || $iso === $sel);
        }
    }

    /** ['prev'] / ['next'] / ['day', 'Y-m-d'] / ['none'] inside the grid; null — outside */
    public function hit(float $x, float $y, float $bx, float $by, float $bw): ?array
    {
        if ($x < $bx || $x >= $bx + $bw || $y < $by || $y >= $by + self::H) {
            return null;
        }
        if ($y < $by + 48) {
            if ($x < $bx + 52) {
                $this->shift(-1);
                return ['prev'];
            }
            if ($x > $bx + $bw - 52) {
                $this->shift(1);
                return ['next'];
            }
            return ['none'];
        }
        foreach ($this->cells($bx, $by, $bw) as [$d, $cx, $cy, $cw]) {
            if ($x >= $cx && $x < $cx + $cw && $y >= $cy && $y < $cy + 40) {
                return $this->allowed($this->iso($d)) ? ['day', $this->iso($d)] : ['none'];
            }
        }
        return ['none'];
    }
}

/** calendar dialog of a date_picker: month grid + "Today" / "Clear" */
final class Calendar extends Overlay
{
    public ?DatePicker $owner = null;
    public Month $month;

    public function __construct(string $value = '')
    {
        $this->month = new Month($value);
    }

    public function dismiss(): void { $this->owner?->close(); }

    public function olayout(float $x, float $y, float $w, float $h): void
    {
        $this->x = $x; $this->y = $y; $this->w = $w; $this->h = $h;
        $dw = min($w - 32, 340.0);
        $dh = 12 + Month::H + 52;
        $this->box = [$x + ($w - $dw) / 2, $y + ($h - $dh) / 2 + 16 * (1 - $this->k), $dw, $dh];
    }

    private function clearable(): bool
    {
        return $this->owner !== null && !empty($this->owner->p['clearable']) && (string)($this->owner->p['value'] ?? '') !== '';
    }

    /** footer buttons: [label, x, width] */
    private function footer(): array
    {
        [$bx, , $bw] = $this->box;
        [, , [$today, $clear]] = \Phpn\I18n::calendar();
        $out = [];
        $tw = Bidi::width($today, 14, true) + 28;
        $out['today'] = [$today, $bx + $bw - 12 - $tw, $tw];
        if ($this->clearable()) {
            $out['clear'] = [$clear, $bx + 12, Bidi::width($clear, 14, true) + 28];
        }
        return $out;
    }

    public function odraw(): void
    {
        $this->scrim($this->x, $this->y, $this->w, $this->h);
        [$bx, $by, $bw, $bh] = $this->box;
        __ui_opacity($this->k);
        __ui_rect($bx, $by + 4, $bw, $bh, Root::argb(0x000000, 0.12), 18);
        __ui_rect($bx, $by, $bw, $bh, Theme::SURFACE, 18);
        $this->month->draw($bx + 12, $by + 12, $bw - 24, (string)($this->owner?->p['value'] ?? ''));
        $fy = $by + $bh - 46;
        foreach ($this->footer() as $k => [$label, $fx, $fw]) {
            __ui_rect($fx, $fy, $fw, 36, $k === 'today' ? Theme::PRIMARY_SOFT : Theme::HOVER, 10);
            Bidi::text($fx + 14, $fy + 9, $label, 14, $k === 'today' ? Theme::PRIMARY : Theme::DANGER, true);
        }
        __ui_opacity(1);
    }

    public function oevent(array $e, App $app): bool
    {
        if ($e['type'] === 'key' && ($e['key'] ?? '') === 'Escape') {
            $this->dismiss();
            return true;
        }
        if ($e['type'] !== 'up') {
            return $e['type'] === 'move';
        }
        [$bx, $by, $bw, $bh] = $this->box;
        if ($e['x'] < $bx || $e['x'] >= $bx + $bw || $e['y'] < $by || $e['y'] >= $by + $bh) {
            $this->dismiss();
            return true;
        }
        $hit = $this->month->hit($e['x'], $e['y'], $bx + 12, $by + 12, $bw - 24);
        if ($hit !== null) {
            if ($hit[0] === 'day') {
                $this->owner?->choose($hit[1]);
            }
            return true;
        }
        if ($e['y'] >= $by + $bh - 46) {
            foreach ($this->footer() as $k => [, $fx, $fw]) {
                if ($e['x'] >= $fx && $e['x'] < $fx + $fw) {
                    if ($k === 'clear') {
                        $this->owner?->choose(null);
                    } else {
                        $today = date('Y-m-d');
                        $this->month->show($today);
                        if ($this->month->allowed($today)) {
                            $this->owner?->choose($today);
                        }
                    }
                }
            }
        }
        return true;
    }
}

// ===================================================================== tabs and navigation

/** {tab "Home" icon=home}...{/tab} — child of tabs/bottom_nav */
/** one tab's content: a column that keeps its own scroll position */
final class Tab extends ScrollColumn
{
    protected function defaults(): array { return [0, 8, 'stretch']; }
}

/** {tabs bind=$i}{tab "All"}...{/tab}{tab "Done"}...{/tab}{/tabs} — value: tab index or value= */
final class Tabs extends Node
{
    public function a11y(): ?array
    {
        $labels = [];
        foreach ($this->kids as $i => $k) {
            $labels[] = (string)($k->p['text'] ?? ('Tab ' . ($i + 1)));
        }
        // value: the selected tab; select=N picks another one
        return ['role' => 'tablist', 'label' => implode(', ', $labels), 'value' => $labels[$this->sel] ?? '', 'actions' => ['select']];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action !== 'select' || !is_numeric($value) || !isset($this->kids[(int)$value])) {
            return false;
        }
        $this->select((int)$value, $app);
        return true;
    }

    private int $sel = 0;
    private float $ind = -1;
    private int $anim = 0;

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $this->grow = !empty($p['grow']) || !isset($p['height']); // height=: a fixed box, each tab scrolls inside
        if (array_key_exists('value', $p)) {
            $this->sel = $this->indexOf($p['value']);
        }
        $this->sel = max(0, min(count($kids) - 1, $this->sel));
    }

    private function indexOf(mixed $v): int
    {
        foreach ($this->kids as $i => $k) {
            if (($k instanceof Node || $k instanceof Tab) && array_key_exists('value', $k->p) && (string)$k->p['value'] === (string)$v) {
                return $i;
            }
        }
        return is_int($v) ? $v : 0;
    }

    public function children(): array
    {
        return isset($this->kids[$this->sel]) ? [$this->kids[$this->sel]] : [];
    }

    public function measure(float $maxW): array
    {
        if (isset($this->p['height'])) {
            return [$maxW, (float)$this->p['height']];
        }
        $c = $this->kids[$this->sel] ?? null;
        return [$maxW, 48 + ($c ? $c->measure($maxW)[1] : 0)];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        if ($c = $this->kids[$this->sel] ?? null) {
            $c->layout($x, $y + 48, $w, max(0, $h - 48));
        }
    }

    public function draw(): void
    {
        $n = max(1, count($this->kids));
        $tw = $this->w / $n;
        __ui_rect($this->x, $this->y, $this->w, 48, Theme::SURFACE);
        __ui_line($this->x, $this->y + 47.5, $this->x + $this->w, $this->y + 47.5, Theme::BORDER, 1);
        if ($this->ind < 0) {
            $this->ind = $this->sel;
        }
        foreach ($this->kids as $i => $k) {
            $label = (string)($k->p['text'] ?? ('Tab ' . ($i + 1)));
            $on = $i === $this->sel;
            $icon = (string)($k->p['icon'] ?? '');
            $label = self::fit($label, 14, true, $tw - ($icon !== '' ? 40 : 16));
            $lw = Bidi::width($label, 14, true) + ($icon !== '' ? 24 : 0);
            $lx = $this->x + $i * $tw + ($tw - $lw) / 2;
            $c = $on ? Theme::PRIMARY : Theme::MUTED;
            if ($icon !== '') {
                Icons::draw($icon, $lx + 9, $this->y + 24, 18, $c);
                $lx += 24;
            }
            Bidi::text($lx, $this->y + 15, $label, 14, $c, true);
            if (isset($k->p['badge'])) {
                $b = (string)$k->p['badge'];
                $bw = max(18, Bidi::width($b, 11, true) + 10);
                __ui_rect($lx + Bidi::width($label, 14, true) + 6, $this->y + 14, $bw, 18, $on ? Theme::PRIMARY : Theme::BORDER, 9);
                Bidi::text($lx + Bidi::width($label, 14, true) + 6 + ($bw - Bidi::width($b, 11, true)) / 2, $this->y + 16, $b, 11, $on ? Theme::ON_PRIMARY : Theme::TEXT, true);
            }
        }
        __ui_rect($this->x + $this->ind * $tw + 12, $this->y + 45, $tw - 24, 3, Theme::PRIMARY, 1.5);
        if ($c = $this->kids[$this->sel] ?? null) {
            __ui_clip($this->x, $this->y + 48, $this->w, max(0, $this->h - 48));
            $c->draw();
            __ui_unclip();
        }
    }

    public function event(array $e, App $app): bool
    {
        if ($e['type'] === 'up' && $e['y'] >= $this->y && $e['y'] < $this->y + 48 && $e['x'] >= $this->x && $e['x'] < $this->x + $this->w) {
            $i = (int)floor(($e['x'] - $this->x) / ($this->w / max(1, count($this->kids))));
            $this->select($i, $app);
            return true;
        }
        $c = $this->kids[$this->sel] ?? null;
        return $c !== null && $c->event($e, $app);
    }

    private function select(int $i, App $app): void
    {
        $i = max(0, min(count($this->kids) - 1, $i));
        $from = $this->ind < 0 ? $this->sel : $this->ind;
        $this->sel = $i;
        $app->stop($this->anim);
        $this->anim = $app->animate(220, function (float $t) use ($from, $i) {
            $this->ind = $from + ($i - $from) * $t;
        }, 'out');
        $k = $this->kids[$i];
        $v = ($k instanceof Node || $k instanceof Tab) && array_key_exists('value', $k->p) ? $k->p['value'] : $i;
        $this->p['value'] = $v;
        $this->fire('bind', $v);
        $this->fire('change', $v);
    }
}

/**
 * Bottom navigation (tab bar): {bottom_nav bind=$section}{nav_item "Home" icon=home value=home}...{/bottom_nav}
 * With nav_item to="/path" the items are routes: each one keeps its own page stack (Host::tab()).
 * Scaffold places it at the very bottom.
 */
final class BottomNav extends Node
{
    private int $last = -1;
    private static int $lastRouted = -1;
    /** selection animation 0..1 (the pill under the icon grows) */
    private float $pill = 1.0;
    private int $anim = 0;

    public function measure(float $maxW): array { return [$maxW, 64]; }

    private function current(): int
    {
        $h = Host::$cur;
        $path = $h?->path() ?? '';
        $root = $h?->stack[0][0] ?? '';
        $byRoot = -1;
        foreach ($this->kids as $i => $k) {
            if (array_key_exists('value', $this->p) && array_key_exists('value', $k->p)) {
                if ((string)$k->p['value'] === (string)$this->p['value']) {
                    return $i;
                }
            } elseif (isset($k->p['to'])) {
                if ($k->p['to'] === $path) {
                    return $i;
                }
                if ($k->p['to'] === $root && $byRoot < 0) {
                    $byRoot = $i;
                }
            }
        }
        if ($byRoot >= 0) {
            return $byRoot;
        }
        return is_int($this->p['value'] ?? null) ? $this->p['value'] : 0;
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $n = max(1, count($this->kids));
        foreach ($this->kids as $i => $k) {
            $k->layout($x + $i * $w / $n, $y, $w / $n, $h);
        }
        $cur = $this->current();
        // routed tabs: every tab page has its own bottom_nav, so the previous selection is shared
        $routed = isset($this->kids[0]) && isset($this->kids[0]->p['to']);
        $last = $routed ? self::$lastRouted : $this->last;
        if ($last >= 0 && $cur !== $last && ($ui = Host::$cur?->ui) !== null) {
            $ui->stop($this->anim);
            $this->pill = 0.0;
            $this->anim = $ui->animate(260, function (float $t) {
                $this->pill = $t;
            }, 'out');
        }
        if ($routed) {
            self::$lastRouted = $cur;
        } else {
            $this->last = $cur;
        }
    }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::SURFACE);
        __ui_line($this->x, $this->y + 0.5, $this->x + $this->w, $this->y + 0.5, Theme::BORDER, 1);
        $cur = $this->current();
        foreach ($this->kids as $i => $k) {
            $on = $i === $cur;
            $c = $on ? Theme::mix(Theme::MUTED, Theme::PRIMARY, $this->pill) : Theme::MUTED;
            $mx = $k->x + $k->w / 2;
            if ($on) {
                $pw = 24 + 32 * $this->pill;
                __ui_rect($mx - $pw / 2, $this->y + 8, $pw, 30, Theme::mix(Theme::SURFACE, Theme::PRIMARY, 0.14 * $this->pill), 15);
            }
            Icons::draw((string)($k->p['icon'] ?? 'more'), $mx, $this->y + 23, 22, $c);
            if (isset($k->p['badge']) && $k->p['badge'] !== '' && $k->p['badge'] !== 0) {
                $b = (string)$k->p['badge'];
                $bw = max(16, Bidi::width($b, 10, true) + 8);
                __ui_rect($mx + 6, $this->y + 6, $bw, 16, Theme::DANGER, 8);
                Bidi::text($mx + 6 + ($bw - Bidi::width($b, 10, true)) / 2, $this->y + 7.5, $b, 10, 0xFFFFFF, true);
            }
            $t = self::fit((string)($k->p['text'] ?? ''), 12, $on, $k->w - 8);
            $tw = Bidi::width($t, 12, $on);
            Bidi::text($mx - $tw / 2, $this->y + 42, $t, 12, $c, $on);
        }
    }

    public function event(array $e, App $app): bool
    {
        foreach ($this->kids as $i => $k) {
            if ($e['type'] === 'up' && $k->contains($e['x'], $e['y'])) {
                if (isset($k->p['to'])) {
                    Host::$cur?->tab((string)$k->p['to']);
                } else {
                    $v = array_key_exists('value', $k->p) ? $k->p['value'] : $i;
                    $this->p['value'] = $v;
                    $this->fire('bind', $v);
                    $this->fire('change', $v);
                }
                if (isset($k->p['click'])) {
                    ($k->p['click'])();
                }
                return true;
            }
        }
        return false;
    }
}

/** bottom_nav item (not drawn itself) */
final class NavItem extends Node
{
    public function measure(float $maxW): array { return [0, 0]; }
    public function draw(): void {}
}

// ===================================================================== grid and image card

/** {grid cols=2 gap=12}...{/grid} or {grid min=160} — column count depends on the width */
final class Grid extends Node
{
    private function cols(float $w): int
    {
        if (isset($this->p['min'])) {
            return max(1, (int)floor(($w + $this->gap()) / ((float)$this->p['min'] + $this->gap())));
        }
        return max(1, (int)$this->pv('cols', 2));
    }

    private function gap(): float { return (float)$this->pv('gap', 12); }

    /** height of each row */
    private function rows(float $w): array
    {
        $n = $this->cols($w);
        $cw = ($w - $this->gap() * ($n - 1)) / $n;
        $rows = [];
        foreach ($this->kids as $i => $k) {
            $r = intdiv($i, $n);
            $rows[$r] = max($rows[$r] ?? 0, $k->measure($cw)[1]);
        }
        return [$rows, $n, $cw];
    }

    public function measure(float $maxW): array
    {
        $pad = (float)$this->pv('pad', 0);
        [$rows] = $this->rows($maxW - 2 * $pad);
        return [$maxW, array_sum($rows) + max(0, count($rows) - 1) * $this->gap() + 2 * $pad];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $pad = (float)$this->pv('pad', 0);
        [$rows, $n, $cw] = $this->rows($w - 2 * $pad);
        $ry = $y + $pad;
        $r0 = 0;
        foreach ($this->kids as $i => $k) {
            $r = intdiv($i, $n);
            if ($r !== $r0) {
                $ry += $rows[$r0] + $this->gap();
                $r0 = $r;
            }
            $k->layout($x + $pad + ($i % $n) * ($cw + $this->gap()), $ry, $cw, $rows[$r]);
        }
    }
}

/** {image_card src="..." title="..." subtitle="..." badge="New" tap=...} — image on top, text below */
final class ImageCard extends Node
{
    private ?\Phpn\Ui\Image $img = null;
    private string $src = '';
    private float $press = 0;

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $src = (string)($p['src'] ?? '');
        if ($src !== $this->src) {
            $this->src = $src;
            $this->img = $src !== '' ? Assets::image($src) : null;
        }
    }

    private function imgH(float $w): float
    {
        return isset($this->p['height']) ? (float)$this->p['height'] : round($w * (float)$this->pv('ratio', 0.62));
    }

    public function measure(float $maxW): array
    {
        $w = isset($this->p['width']) ? (float)$this->p['width'] : $maxW;
        $tx = 0;
        $tx += $this->pv('title') !== null ? 24 : 0;
        $tx += $this->pv('subtitle') !== null ? 20 : 0;
        $kh = 0;
        foreach ($this->kids as $k) {
            $kh += $k->measure($w - 24)[1] + 6;
        }
        return [$w, $this->imgH($w) + $tx + $kh + 22];
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        $this->ox = $x;
        $x += $this->sw;
        parent::layout($x, $y, $w, $h);
        $ih = $this->imgH($w);
        if ($this->img !== null) {
            $this->img->fit = 'cover';
            $this->img->radius = 0;
            $this->img->layout($x, $y, $w, $ih);
        }
        $ky = $y + $ih + 12 + ($this->pv('title') !== null ? 24 : 0) + ($this->pv('subtitle') !== null ? 20 : 0);
        foreach ($this->kids as $k) {
            [$cw, $ch] = $k->measure($w - 24);
            $k->layout($x + 12, $ky, $k instanceof Row ? $w - 24 : $cw, $ch);
            $ky += $ch + 6;
        }
    }

    public function draw(): void
    {
        $r = (float)$this->pv('radius', Host::$cur?->currentTheme()->radius ?? 14);
        $ih = $this->imgH($this->w);
        $this->drawSwipeBg($r);
        __ui_rect($this->x, $this->y + 2, $this->w, $this->h, Theme::mix(Theme::BG, 0x000000, 0.06), $r);
        __ui_rect($this->x, $this->y, $this->w, $this->h, isset($this->p['tap']) && $this->hover ? Theme::HOVER : Theme::SURFACE, $r, Theme::BORDER, 1);
        __ui_clip($this->x, $this->y, $this->w, $ih);
        if ($this->img !== null) {
            __ui_rect($this->x, $this->y, $this->w, $ih + $r, Theme::HOVER, $r);
            $this->img->draw();
        } else {
            // no image: colored background + initial letter
            $seed = crc32((string)$this->pv('title', ''));
            $hue = [0x6366F1, 0x0EA5E9, 0x10B981, 0xF59E0B, 0xEF4444, 0x8B5CF6][$seed % 6];
            __ui_rect($this->x, $this->y, $this->w, $ih + $r, isset($this->p['color']) ? color($this->p['color']) : $hue, $r);
            $l = mb_strtoupper(mb_substr((string)$this->pv('title', '?'), 0, 1));
            $lw = Bidi::width($l, 34, true);
            Bidi::text($this->x + ($this->w - $lw) / 2, $this->y + $ih / 2 - 22, $l, 34, 0xFFFFFF, true);
        }
        __ui_unclip();
        if (($b = $this->pv('badge')) !== null && $b !== '') {
            $bw = Bidi::width((string)$b, 11, true) + 14;
            __ui_rect($this->x + 10, $this->y + 10, $bw, 22, Root::argb(0x000000, 0.55), 11);
            Bidi::text($this->x + 17, $this->y + 14, (string)$b, 11, 0xFFFFFF, true);
        }
        $ty = $this->y + $ih + 12;
        if (($t = $this->pv('title')) !== null) {
            Bidi::text($this->x + 12, $ty, self::fit((string)$t, 15, true, $this->w - 24), 15, Theme::TEXT, true);
            $ty += 24;
        }
        if (($st = $this->pv('subtitle')) !== null) {
            Bidi::text($this->x + 12, $ty, self::fit((string)$st, 13, false, $this->w - 24), 13, Theme::MUTED);
        }
        foreach ($this->kids as $k) {
            $k->draw();
        }
    }

    public function event(array $e, App $app): bool
    {
        $g = $this->gesture($e, $app);
        if ($g !== null) {
            return $g;
        }
        if (parent::event($e, $app)) {
            return true;
        }
        return isset($this->p['tap']) && $this->clicked($e) && $this->fire('tap');
    }
}

/** page header: title, back (back button), children — actions on the right */
final class AppBar extends Node
{
    public function measure(float $maxW): array { return [$maxW, 60]; }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        if ($this->rtl) { // right to left: the back button on the right, the actions on the left
            $cx = $x + 10;
            foreach (array_reverse($this->kids) as $k) {
                [$cw, $ch] = $k->measure($w);
                $k->layout($cx, $y + ($h - $ch) / 2, $cw, $ch);
                $cx += $cw + 4;
            }
            return;
        }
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
        if (!isset($e['x']) || $e['y'] < $this->y || $e['y'] >= $this->y + $this->h) {
            return false;
        }
        return $this->rtl ? $e['x'] >= $this->x + $this->w - 52 : $e['x'] < $this->x + 52;
    }

    public function a11y(): ?array
    {
        return ['role' => 'toolbar', 'label' => (string)$this->pv('title', ''), 'actions' => $this->flag('back') ? ['back'] : []];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action !== 'back' || !$this->flag('back')) {
            return false;
        }
        Host::$cur?->back();
        return true;
    }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::SURFACE);
        __ui_line($this->x, $this->y + $this->h - 0.5, $this->x + $this->w, $this->y + $this->h - 0.5, Theme::BORDER, 1);
        $tx = $this->x + 18;
        if ($this->flag('back')) {
            $bx = $this->rtl ? $this->x + $this->w - 28 : $this->x + 28;
            if ($this->hover && ($this->rtl ? ($this->hx ?? 0) >= $this->w - 52 : ($this->hx ?? 99) < 52)) {
                __ui_circle($bx, $this->y + $this->h / 2, 18, Theme::HOVER);
            }
            Icons::draw(Icons::dir('back', $this->rtl), $bx, $this->y + $this->h / 2, 22, Theme::TEXT);
            $tx = $this->x + 56;
        }
        $title = (string)$this->pv('title', '');
        $actionsW = 0.0;
        foreach ($this->kids as $k) {
            $actionsW += $k->w + 4;
        }
        $title = self::fit($title, 19, true, $this->w - ($tx - $this->x) - $actionsW - 16);
        if ($this->rtl) { // mirrored: tx is measured from the right edge
            $tx = $this->x + $this->w - ($tx - $this->x) - Bidi::width($title, 19, true);
        }
        Bidi::text($tx, $this->y + ($this->h - 19 * 1.25) / 2, $title, 19, Theme::TEXT, true, $this->rtl);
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

/** page scaffold: appbar on top, the rest fills the space, fab at bottom right */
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
        $saved = Dir::$rtl;
        if (isset($this->p['dir'])) { // dir="rtl" on a page: everything on it runs right to left
            Dir::$rtl = Dir::resolve($this->p['dir'], $saved);
        }
        $this->place($x, $y, $w, $h);
        Dir::$rtl = $saved;
    }

    private function place(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $top = $y;
        $rest = [];
        $navH = 0;
        foreach ($this->kids as $k) {
            if ($k instanceof BottomNav) {
                $navH = 64;
            }
        }
        foreach ($this->kids as $k) {
            if ($k instanceof AppBar) {
                $k->layout($x, $top, $w, 60);
                $top += 60;
            } elseif ($k instanceof Fab) {
                $k->layout($this->rtl ? $x + 20 : $x + $w - 56 - 20, $y + $h - 56 - 24 - $navH, 56, 56);
            } elseif ($k instanceof BottomNav) {
                $k->layout($x, $y + $h - 64, $w, 64);
            } elseif ($k instanceof Overlay) {
                $k->layout($x, $y, 0, 0);
            } else {
                $rest[] = $k;
            }
        }
        // the rest is laid out as a column
        $col = View::$building ? null : null;
        $fixed = 0.0;
        $growers = 0;
        $sizes = [];
        foreach ($rest as $i => $k) {
            $sizes[$i] = $k->grow ? 0 : $k->measure($w)[1];
            $k->grow ? $growers++ : $fixed += $sizes[$i];
        }
        $free = max(0.0, $y + $h - $navH - $top - $fixed);
        foreach ($rest as $i => $k) {
            $ch = $k->grow ? $free / max(1, $growers) : $sizes[$i];
            $k->layout($x, $top, $w, $ch);
            $top += $ch;
        }
    }

    public function draw(): void
    {
        __ui_rect($this->x, $this->y, $this->w, $this->h, Theme::BG);
        // fab is drawn last (on top)
        foreach ($this->kids as $k) {
            if (!($k instanceof Fab) && !($k instanceof AppBar) && !($k instanceof BottomNav)) {
                $k->draw();
            }
        }
        foreach ($this->kids as $k) {
            if ($k instanceof AppBar || $k instanceof Fab || $k instanceof BottomNav) {
                $k->draw();
            }
        }
    }

    public function event(array $e, App $app): bool
    {
        // topmost first (fab, appbar)
        foreach ($this->kids as $k) {
            if (($k instanceof Fab || $k instanceof AppBar || $k instanceof BottomNav) && $k->event($e, $app)) {
                if ($e['type'] !== 'move') {
                    return true;
                }
            }
        }
        $changed = false;
        foreach ($this->kids as $k) {
            if (!($k instanceof Fab) && !($k instanceof AppBar) && !($k instanceof BottomNav) && $k->event($e, $app)) {
                $changed = true;
            }
        }
        return $changed || $e['type'] === 'move';
    }
}

// ------------------------------------------------------------------ platform views

/**
 * {webview}, {video}, {map}: widgets backed by a native platform view where the backend has one (runtime/ui_pview.c:
 * the web: DOM elements over the canvas, Android: WebView / VideoView, iOS and macOS: WKWebView / AVPlayer / MKMapView), else
 * drawn by the renderer: a card with an "Open in browser" action (Linux, Windows), a poster with a play button.
 * The native view follows the widget's box every frame (layout, scrolling, the clip of scroll areas); under an open
 * dialog or sheet it is hidden, and it is destroyed when the widget is no longer drawn.
 */
abstract class PlatformNode extends Node implements \Phpn\Ui\PlatformViewOwner
{
    /** the platform view id (0: not drawn yet) */
    public int $pvId = 0;
    /** the backend showed it natively in the last frame */
    public bool $native = false;
    /** the fallback's action area [x, y, w, h], null: none */
    protected ?array $action = null;
    protected bool $pressed = false;

    abstract public function kind(): string;

    /** the attributes the native view gets (JSON) */
    abstract public function nativeProps(): array;

    abstract protected function defaultHeight(float $w): float;

    /** drawn where there is no native view */
    abstract protected function drawFallback(): void;

    abstract protected function a11yLabel(): string;

    /** the fallback's action (open in the browser / the system player) */
    protected function act(): void {}

    /** the native view's report: load, message, ended ... -> the on_* callback */
    public function platformEvent(string $event, string $data): bool
    {
        return $this->fire('on_' . $event, $data);
    }

    protected static function tr(string $key, string $en): string
    {
        return \Phpn\I18n::has($key) ? \Phpn\I18n::get($key) : $en;
    }

    public function measure(float $maxW): array
    {
        $w = isset($this->p['width']) ? min($maxW, (float)$this->p['width']) : $maxW;
        return [$w, (float)($this->p['height'] ?? $this->defaultHeight($w))];
    }

    public function draw(): void
    {
        if ($this->pvId === 0) {
            $this->pvId = \Phpn\Ui\PlatformViews::id();
        }
        $this->native = \Phpn\Ui\PlatformViews::place($this->pvId, $this, $this->kind(), $this->x, $this->y, $this->w, $this->h, $this->nativeProps());
        $this->action = null;
        if ($this->native) {
            // the backdrop under the native view (seen while it loads and while an overlay hides it)
            __ui_rect($this->x, $this->y, $this->w, $this->h, $this->kind() === 'video' ? 0x000000 : Theme::SURFACE, $this->radius());
            return;
        }
        $this->drawFallback();
    }

    protected function radius(): float
    {
        return (float)$this->pv('radius', 12);
    }

    public function cursor(): string
    {
        return $this->action !== null ? 'pointer' : '';
    }

    public function a11y(): ?array
    {
        return ['role' => 'group', 'label' => (string)($this->p['label'] ?? $this->a11yLabel()), 'leaf' => true,
            'states' => $this->native ? [] : ['fallback'], 'actions' => !$this->native && $this->action !== null ? ['tap'] : []];
    }

    public function a11yAction(string $action, mixed $value, App $app): bool
    {
        if ($action === 'tap' && !$this->native) {
            $this->act();
            return true;
        }
        return false;
    }

    public function event(array $e, App $app): bool
    {
        if ($this->native || $this->action === null || !isset($e['x'])) {
            return false;
        }
        [$ax, $ay, $aw, $ah] = $this->action;
        $in = $e['x'] >= $ax && $e['x'] < $ax + $aw && $e['y'] >= $ay && $e['y'] < $ay + $ah;
        if ($e['type'] === 'down') {
            $this->pressed = $in;
            return $in;
        }
        if ($e['type'] === 'up' && $this->pressed) {
            $this->pressed = false;
            if ($in) {
                $this->act();
            }
            return true;
        }
        return false;
    }

    /** a pill button with an icon (the fallback's action), remembered for event() */
    protected function actionButton(float $cx, float $y, string $icon, string $label, int $bg, int $fg): void
    {
        $tw = Bidi::width($label, 13, true);
        $w = $tw + 26 + 28;
        $x = $cx - $w / 2;
        $h = 34;
        $this->action = [$x, $y, $w, $h];
        __ui_rect($x, $y, $w, $h, $this->pressed ? Theme::mix($bg, 0x000000, 0.15) : $bg, $h / 2);
        Icons::draw($icon, $x + 14 + 8, $y + $h / 2, 16, $fg);
        Bidi::text($x + 14 + 22, $y + ($h - 13 * 1.25) / 2, $label, 13, $fg, true);
    }
}

/**
 * {webview url="https://..."} or {webview html=$page}: a web page. on_load ($value: the URL), on_message ($value: the
 * text the page's JavaScript sent with phpn.postMessage(text)), on_error ($value: the reason), on_open (the fallback
 * opened the page in the browser). eval="js": a script run in the page after each load and whenever the value
 * changes; on_result ($value: its result as JSON) — a native web view only (the fallback has no page).
 */
final class WebView extends PlatformNode
{
    public function kind(): string { return 'webview'; }

    public function nativeProps(): array
    {
        $p = [];
        foreach (['url', 'html', 'eval'] as $k) {
            if (isset($this->p[$k]) && (string)$this->p[$k] !== '') {
                $p[$k] = (string)$this->p[$k];
            }
        }
        return $p;
    }

    protected function defaultHeight(float $w): float { return 320; }

    protected function a11yLabel(): string
    {
        $url = (string)($this->p['url'] ?? '');
        return $url !== '' ? $url : self::tr('pview.web_content', 'Web content');
    }

    protected function act(): void
    {
        $url = (string)($this->p['url'] ?? '');
        if ($url === '' && isset($this->p['html'])) {
            // inline HTML: a temporary file the browser can open
            $f = sys_get_temp_dir() . '/phpn-webview-' . getmypid() . '-' . $this->pvId . '.html';
            file_put_contents($f, (string)$this->p['html']);
            $url = 'file://' . $f;
        }
        if ($url !== '') {
            __ui_open_url($url);
            $this->fire('on_open', $url);
        }
    }

    protected function drawFallback(): void
    {
        $x = $this->x;
        $y = $this->y;
        $w = $this->w;
        $h = $this->h;
        $r = $this->radius();
        __ui_clip($x, $y, $w, $h);
        __ui_rect($x, $y, $w, $h, Theme::SURFACE, $r, Theme::BORDER, 1);
        $url = (string)($this->p['url'] ?? '');
        if ($url !== '') {
            $title = (string)(parse_url($url, PHP_URL_HOST) ?: $url);
            $sub = $url;
        } else {
            $title = self::tr('pview.web_content', 'Web content');
            $text = trim((string)preg_replace('/\s+/', ' ', strip_tags((string)preg_replace('/<[^>]*>/', ' $0 ', (string)($this->p['html'] ?? '')))));
            $sub = mb_strlen($text) > 60 ? mb_substr($text, 0, 60) . '…' : $text;
        }
        // a browser-like address bar on top
        $bar = min(40.0, $h / 4);
        __ui_rect($x + 1, $y + 1, $w - 2, $bar, Theme::HOVER, max(0.0, $r - 1));
        __ui_rect($x + 1, $y + $bar - $r, $w - 2, $r, Theme::HOVER);
        __ui_line($x + 1, $y + $bar, $x + $w - 1, $y + $bar, Theme::BORDER, 1);
        foreach ([0xEF4444, 0xF59E0B, 0x22C55E] as $i => $dot) {
            __ui_circle($x + 16 + $i * 14, $y + $bar / 2, 4.5, $dot);
        }
        $ax = $x + 64;
        $aw = max(0.0, $w - 76);
        __ui_rect($ax, $y + 7, $aw, $bar - 14, Theme::SURFACE, ($bar - 14) / 2);
        Bidi::text($ax + 10, $y + ($bar - 12 * 1.25) / 2, Node::clip($url !== '' ? $url : $title, 12, max(0.0, $aw - 20)), 12, Theme::MUTED);
        $cx = $x + $w / 2;
        $cy = $y + $bar + ($h - $bar) / 2;
        $room = $h - $bar;
        $open = self::tr('pview.open_browser', 'Open in browser');
        if ($room >= 150) {
            Icons::draw('globe', $cx, $cy - 50, 36, Theme::PRIMARY);
            $t = Node::clip($title, 16, $w - 32, true);
            Bidi::text($cx - Bidi::width($t, 16, true) / 2, $cy - 24, $t, 16, Theme::TEXT, true);
            if ($sub !== '') {
                $s = Node::clip($sub, 12, $w - 32);
                Bidi::text($cx - Bidi::width($s, 12) / 2, $cy - 1, $s, 12, Theme::MUTED);
            }
            $this->actionButton($cx, $cy + 24, 'external', $open, Theme::PRIMARY, Theme::ON_PRIMARY);
        } elseif ($room >= 100 && ($line = $url !== '' ? $title : $sub) !== '') {
            $s = Node::clip($line, 13, $w - 32);
            Bidi::text($cx - Bidi::width($s, 13) / 2, $cy - 32, $s, 13, Theme::TEXT);
            $this->actionButton($cx, $cy - 4, 'external', $open, Theme::PRIMARY, Theme::ON_PRIMARY);
        } elseif ($room >= 50) {
            $this->actionButton($cx, $cy - 17, 'external', $open, Theme::PRIMARY, Theme::ON_PRIMARY);
        }
        __ui_unclip();
    }
}

/** {video src="https://.../clip.mp4" controls autoplay loop muted poster="assets/poster.jpg"}: on_play, on_pause,
 * on_ended, on_error, on_open (the fallback handed the file to the system player) */
final class Video extends PlatformNode
{
    private ?\Phpn\Ui\Image $poster = null;
    private string $posterSrc = '';

    public function kind(): string { return 'video'; }

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        $src = (string)($p['poster'] ?? '');
        if ($src !== $this->posterSrc) {
            $this->posterSrc = $src;
            $this->poster = $src !== '' ? Assets::image($src) : null;
        }
    }

    public function restyle(array $p): void { $this->set($p, $this->kids); }

    public function nativeProps(): array
    {
        $p = ['src' => (string)($this->p['src'] ?? '')];
        foreach (['controls', 'autoplay', 'loop', 'muted'] as $f) {
            $p[$f] = $this->flag($f);
        }
        if ($this->posterSrc !== '' && preg_match('#^https?://#', $this->posterSrc)) {
            $p['poster'] = $this->posterSrc;
        }
        return $p;
    }

    protected function defaultHeight(float $w): float { return round($w * 9 / 16); }

    private function name(): string
    {
        $src = (string)($this->p['src'] ?? '');
        return $src !== '' ? basename((string)(parse_url($src, PHP_URL_PATH) ?: $src)) : '';
    }

    protected function a11yLabel(): string
    {
        $n = $this->name();
        return self::tr('pview.video', 'Video') . ($n !== '' ? ": $n" : '');
    }

    protected function act(): void
    {
        $src = (string)($this->p['src'] ?? '');
        if ($src === '') {
            return;
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $src)) {
            $real = realpath($src);
            $src = 'file://' . ($real !== false ? $real : $src);
        }
        __ui_open_url($src);
        $this->fire('on_open', $src);
    }

    protected function drawFallback(): void
    {
        $x = $this->x;
        $y = $this->y;
        $w = $this->w;
        $h = $this->h;
        $r = $this->radius();
        __ui_rect($x, $y, $w, $h, 0x0B0F19, $r);
        if ($this->poster !== null && $this->poster->loaded()) {
            $this->poster->radius = $r;
            $this->poster->fit = 'cover';
            $this->poster->alpha = 0.7;
            $this->poster->layout($x, $y, $w, $h);
            $this->poster->draw();
        }
        $cx = $x + $w / 2;
        $cy = $y + $h / 2;
        $pr = max(8.0, min(30.0, $h / 4));
        $this->action = [$cx - $pr, $cy - $pr, 2 * $pr, 2 * $pr];
        __ui_circle($cx, $cy, $pr, Root::argb(0xFFFFFF, $this->pressed ? 1.0 : 0.88));
        Icons::draw('play', $cx + $pr * 0.08, $cy, $pr * 1.1, 0x111827);
        // the file name at the bottom
        $name = $this->name();
        if ($name !== '' && $h >= 90) {
            __ui_clip($x, $y, $w, $h);
            __ui_rect($x, $y + $h - 34, $w, 34, Root::argb(0x000000, 0.5), min($r, 17));
            __ui_rect($x, $y + $h - 34, $w, 17, Root::argb(0x000000, 0.5));
            __ui_unclip();
            Icons::draw('video', $x + 22, $y + $h - 17, 16, 0xFFFFFF);
            Bidi::text($x + 38, $y + $h - 17 - 13 * 1.25 / 2, Node::clip($name, 13, $w - 52), 13, 0xFFFFFF);
        }
    }
}

/**
 * {map lat=41.31 lng=69.28 zoom=12 markers=$pins}: a slippy map drawn by the renderer (on iOS and macOS a
 * native MapKit map: ui_mapkit.m, unless tiles= is given). Tiles come from tiles= (a URL template; default: phpn.json
 * "map": {"tiles": ...}, else the OpenStreetMap tile server). Remote tiles are fetched in the background by the
 * runtime (runtime/ui_tiles.c: libcurl, WinHTTP, HttpURLConnection, NSURLSession, fetch()), at most 4 at a time,
 * with a User-Agent naming phpn (after the app's own, phpn.json "map": {"user_agent": ...}), kept in memory and on
 * disk for as long as the server's Cache-Control / Expires allow (at least an hour; 7 days without them); a tile
 * still loading is drawn from a lower zoom level in memory, and dense screens get the next zoom level's tiles.
 * Map::$tiles, a loader the app sets (fn (string $url, \Closure $done) => ..., $done(?string $png)), replaces the
 * runtime's; a local template ("assets/tiles/{z}/{x}/{y}.png") is read directly. Without tiles the map shows its
 * grid, the markers and the coordinates. The attribution (phpn.json "map": {"attribution": ...}; OpenStreetMap's for
 * its tiles) is drawn in the corner while tiles are shown.
 * Drag pans, the + / − buttons and a pinch zoom; markers: [['lat' =>, 'lng' =>, 'label' =>, 'color' =>], ...].
 * on_marker ($value: the tapped marker), on_move ($value: ['lat' =>, 'lng' =>, 'zoom' =>]) after a pan or a zoom,
 * on_load ($value: the number of tiles) the first time every tile of the view is shown.
 */
final class Map extends PlatformNode
{
    /** tile loader: fn (string $url, \Closure $done): void — calls $done(PNG bytes) or $done(null) */
    public static ?\Closure $tiles = null;
    public const OSM = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    public const OSM_ATTRIBUTION = '© OpenStreetMap contributors';
    /** how the tile requests identify themselves (OpenStreetMap's tile usage policy asks for it) */
    public const USER_AGENT = 'phpn-map/1.0 (+https://github.com/abbosjon-dev/phpn)';
    /** phpn.json "map": tiles (URL template), attribution, user_agent (the app's, put before phpn's), cache (a directory; false: none) */
    public static array $config = [];
    /** most fetched tiles kept decoded in memory; most requests at a time */
    private const MEMORY = 192;
    private const PARALLEL = 4;
    /** @var array<string, \Phpn\Ui\Image|false|null> url => tile of a local template or the app's loader (false: loading, null: none) */
    private static array $cache = [];
    /** @var array<string, \Phpn\Ui\Image> url => fetched tile, the least recently drawn first */
    private static array $mem = [];
    /** @var array<string, int> url => the loop pass it was last wanted in (waiting for a free request slot) */
    private static array $want = [];
    /** @var array<int, string> request id => url */
    private static array $flying = [];
    /** @var array<string, float> url => no new request before this time (no answer: later; 404: never) */
    private static array $failed = [];
    /** @var array<string, true> url => expired on disk: shown, and fetched again */
    private static array $stale = [];
    private static int $pass = 0;
    private static bool $busy = false;
    private static ?bool $online = null;
    private static ?string $dir = null;

    private bool $loaded = false;

    private float $lat = 0;
    private float $lng = 0;
    private float $zoom = 2;
    private string $applied = '';
    private ?array $drag = null;

    /** a map with tiles= of its own is always drawn by phpn (the native maps use their own map data) */
    public function kind(): string { return isset($this->p['tiles']) ? 'tilemap' : 'map'; }

    public function set(array $p, array $kids): void
    {
        parent::set($p, $kids);
        // the attributes set the view; a pan or a zoom by the user holds until they change
        $want = [(float)($p['lat'] ?? 0), (float)($p['lng'] ?? 0), (float)($p['zoom'] ?? 2)];
        $key = implode(',', $want);
        if ($key !== $this->applied) {
            $this->applied = $key;
            $this->lat = $want[0];
            $this->lng = $want[1];
            $this->zoom = max(0.0, min(19.0, $want[2]));
        }
    }

    public function restyle(array $p): void
    {
        $this->p = $p;
    }

    public function nativeProps(): array
    {
        $pins = [];
        foreach ($this->markers() as $m) {
            if (is_array($m) && isset($m['lat'], $m['lng'])) {
                $pin = ['lat' => round((float)$m['lat'], 6), 'lng' => round((float)$m['lng'], 6)];
                if (isset($m['label']) && (string)$m['label'] !== '') {
                    $pin['label'] = (string)$m['label'];
                }
                if (isset($m['color'])) {
                    $pin['color'] = color($m['color']);
                }
                $pins[] = $pin;
            } else {
                $pins[] = null; // keeps the indexes of on_marker reports
            }
        }
        return ['lat' => round($this->lat, 6), 'lng' => round($this->lng, 6), 'zoom' => round($this->zoom, 2), 'markers' => $pins];
    }

    /**
     * a native map's reports: move (JSON {lat, lng, zoom} after the user panned or zoomed it), marker (the index of
     * the tapped marker in markers=)
     */
    public function platformEvent(string $event, string $data): bool
    {
        if ($event === 'move') {
            $v = json_decode($data, true);
            if (!is_array($v) || !isset($v['lat'], $v['lng'], $v['zoom'])) {
                return false;
            }
            $this->lat = (float)$v['lat'];
            $this->lng = (float)$v['lng'];
            $this->zoom = max(0.0, min(19.0, (float)$v['zoom']));
            $this->moved();
            return true;
        }
        if ($event === 'marker') {
            $m = $this->markers()[(int)$data] ?? null;
            return is_array($m) && $this->fire('on_marker', $m);
        }
        return parent::platformEvent($event, $data);
    }

    protected function defaultHeight(float $w): float { return 260; }

    protected function a11yLabel(): string { return self::tr('pview.map', 'Map'); }

    public function a11y(): ?array
    {
        return ['role' => 'group', 'label' => (string)($this->p['label'] ?? $this->a11yLabel()), 'leaf' => true,
            'value' => sprintf('%.4f, %.4f, zoom %s', $this->lat, $this->lng, (string)round($this->zoom, 1)), 'actions' => []];
    }

    private function markers(): array
    {
        $m = $this->p['markers'] ?? [];
        return is_array($m) ? array_values($m) : [];
    }

    /** latitude, longitude -> world pixels at zoom $z (Web Mercator, 256 px tiles) */
    public static function project(float $lat, float $lng, float $z): array
    {
        $n = 256 * pow(2, $z);
        $lat = max(-85.05112878, min(85.05112878, $lat));
        $s = sin($lat * M_PI / 180);
        return [($lng + 180) / 360 * $n, (0.5 - log((1 + $s) / (1 - $s)) / (4 * M_PI)) * $n];
    }

    /** world pixels at zoom $z -> [latitude, longitude] */
    public static function unproject(float $x, float $y, float $z): array
    {
        $n = 256 * pow(2, $z);
        $lng = $x / $n * 360 - 180;
        $lat = atan(sinh(M_PI * (1 - 2 * $y / $n))) * 180 / M_PI;
        return [$lat, $lng];
    }

    /** the tile template in use: tiles=, phpn.json "map": {"tiles"}, OpenStreetMap */
    private function template(): string
    {
        return (string)($this->p['tiles'] ?? self::$config['tiles'] ?? self::OSM);
    }

    /** the attribution drawn over the tiles of $tpl ('' none) */
    private static function attribution(string $tpl): string
    {
        if (isset(self::$config['attribution']) && (!isset(self::$config['tiles']) || $tpl === self::$config['tiles'])) {
            return (string)self::$config['attribution'];
        }
        return str_contains($tpl, 'openstreetmap.org') ? self::OSM_ATTRIBUTION : '';
    }

    /** the tile image at $url, null while there is none (a remote one is requested: pump()) */
    private function tile(string $url): ?\Phpn\Ui\Image
    {
        if (isset(self::$mem[$url])) {
            $img = self::$mem[$url];
            unset(self::$mem[$url]); // the most recently drawn: to the end
            self::$mem[$url] = $img;
            if (isset(self::$stale[$url])) {
                self::request($url);
            }
            return $img;
        }
        if (array_key_exists($url, self::$cache)) {
            $t = self::$cache[$url];
            return $t instanceof \Phpn\Ui\Image ? $t : null;
        }
        if (!preg_match('#^https?://#', $url)) {
            $img = Assets::image($url);
            $ok = $img->loaded() ? $img : null;
            self::$cache[$url] = $ok;
            return $ok;
        }
        if (self::$tiles !== null) { // the app's own loader
            self::$cache[$url] = false;
            (self::$tiles)($url, function (?string $png = null) use ($url): void {
                $img = $png !== null && $png !== '' ? \Phpn\Ui\Image::fromBytes($png) : null;
                self::$cache[$url] = $img !== null && $img->loaded() ? $img : null;
                \Phpn\Ui\App::$current?->invalidate();
            });
            return null;
        }
        // the disk cache (a file's mtime is when it expires), then the network
        $file = self::cacheFile($url);
        if ($file !== null && is_file($file)) {
            $img = \Phpn\Ui\Image::fromBytes((string)@file_get_contents($file));
            if ($img->loaded()) {
                self::keep($url, $img);
                if ((int)@filemtime($file) < time()) {
                    self::$stale[$url] = true;
                    self::request($url);
                }
                return $img;
            }
            @unlink($file);
        }
        self::request($url);
        return null;
    }

    /** a tile already in memory (no request): the lower zoom levels drawn while a tile loads */
    private static function cached(string $url): ?\Phpn\Ui\Image
    {
        $t = self::$mem[$url] ?? self::$cache[$url] ?? null;
        return $t instanceof \Phpn\Ui\Image ? $t : null;
    }

    /** a decoded tile into the memory cache; the least recently drawn ones beyond MEMORY are freed */
    private static function keep(string $url, \Phpn\Ui\Image $img): void
    {
        self::$mem[$url] = $img;
        while (count(self::$mem) > self::MEMORY) {
            $old = (string)array_key_first(self::$mem);
            self::$mem[$old]->free();
            unset(self::$mem[$old]);
        }
    }

    /** the tile is wanted now: it waits for a request slot (a wanted tile that is not drawn again is dropped) */
    private static function request(string $url): void
    {
        if (self::$online === false || in_array($url, self::$flying, true) || (self::$failed[$url] ?? 0.0) > microtime(true)) {
            return;
        }
        self::$want[$url] = self::$pass;
        self::wake();
    }

    /** the User-Agent of the tile requests */
    public static function userAgent(): string
    {
        $app = trim((string)(self::$config['user_agent'] ?? ''));
        return $app !== '' ? "$app " . self::USER_AGENT : self::USER_AGENT;
    }

    /** the directory of the disk cache: phpn.json "map": {"cache"}, else the user's cache directory; null: none */
    public static function cacheDir(): ?string
    {
        if (self::$dir !== null) {
            return self::$dir !== '' ? self::$dir : null;
        }
        self::$dir = '';
        $c = self::$config['cache'] ?? null;
        $p = __phpn_platform();
        if ($c === false || $c === '' || ($c === null && str_starts_with($p, 'web'))) {
            return null; // none (the web: the browser's HTTP cache keeps them)
        }
        if (is_string($c)) {
            $dir = $c;
        } else {
            $home = (string)getenv('HOME');
            $base = match (true) {
                str_starts_with($p, 'windows') => (string)getenv('LOCALAPPDATA'),
                str_starts_with($p, 'android'), str_starts_with($p, 'ios') => '', // the app's own temporary directory
                str_starts_with($p, 'macos') => $home !== '' ? "$home/Library/Caches" : '',
                default => (string)getenv('XDG_CACHE_HOME') ?: ($home !== '' ? "$home/.cache" : ''),
            };
            $dir = ($base !== '' ? $base : sys_get_temp_dir()) . '/phpn-tiles';
        }
        if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
            return null;
        }
        self::$dir = $dir;
        self::prune($dir);
        return $dir;
    }

    /** a full cache (more than 4000 tiles, some 60 MB of OpenStreetMap's) loses the half that expires first */
    private static function prune(string $dir): void
    {
        $files = glob("$dir/*.tile") ?: [];
        if (count($files) <= 4000) {
            return;
        }
        $age = [];
        foreach ($files as $f) {
            $age[$f] = (int)@filemtime($f);
        }
        asort($age);
        foreach (array_slice(array_keys($age), 0, intdiv(count($age), 2)) as $f) {
            @unlink($f);
        }
    }

    private static function cacheFile(string $url): ?string
    {
        $dir = self::cacheDir();
        return $dir !== null ? "$dir/" . sha1($url) . '.tile' : null;
    }

    /** the loop task: finished requests are decoded and stored, waiting tiles get the free request slots */
    private static function pump(): bool
    {
        $changed = false;
        foreach (self::$loads as [$map, $count]) {
            $map->fire('on_load', $count);
            $changed = true;
        }
        self::$loads = [];
        foreach (__ui_tile_done() as [$id, $status, $body, $maxAge, $err]) {
            $url = self::$flying[$id] ?? null;
            unset(self::$flying[$id]);
            if ($url === null) {
                continue;
            }
            $img = $status === 200 && $body !== '' ? \Phpn\Ui\Image::fromBytes($body) : null;
            if ($img !== null && $img->loaded()) {
                if (isset(self::$mem[$url])) {
                    self::$mem[$url]->free();
                    unset(self::$mem[$url]);
                }
                self::keep($url, $img);
                unset(self::$stale[$url], self::$failed[$url]);
                $file = self::cacheFile($url);
                if ($file !== null && @file_put_contents("$file.part", $body) !== false && @rename("$file.part", $file)) {
                    @touch($file, time() + ($maxAge >= 0 ? max(3600, $maxAge) : 7 * 86400));
                }
                $changed = true;
            } else {
                // not a tile (404, an error page): never again; no answer or busy: again in 15 s
                self::$failed[$url] = $status >= 400 && $status < 500 && $status !== 429 ? INF : microtime(true) + 15;
                unset(self::$stale[$url]);
                if (getenv('PHPN_UI_TRACE')) {
                    fwrite(STDERR, "[ui] map tile $url: " . ($status > 0 ? "HTTP $status" : $err) . "\n");
                }
            }
        }
        // a tile not drawn in the last pass is no longer on the screen (panned or zoomed away)
        $pass = self::$pass++;
        foreach (self::$want as $url => $p) {
            if ($p < $pass - 1) {
                unset(self::$want[$url]);
            }
        }
        // the newest wishes first
        while (count(self::$flying) < self::PARALLEL && self::$want !== []) {
            $url = (string)array_key_last(self::$want);
            unset(self::$want[$url]);
            $id = __ui_tile_fetch($url, self::userAgent());
            if ($id <= 0) { // no HTTP client (headless tests, PHPN_UI_TILES=0, no libcurl)
                self::$online = false;
                self::$want = [];
                break;
            }
            self::$online = true;
            self::$flying[$id] = $url;
        }
        if (self::$busy && self::$flying === [] && self::$want === [] && self::$loads === []) {
            self::$busy = false;
            \PhpnLoop::$busy--;
        }
        return $changed;
    }

    /** zoom level of the tiles, screen px per world px, the world px of the box's top left corner */
    private function view(): array
    {
        $zi = (int)floor($this->zoom + 1e-9);
        $k = pow(2, $this->zoom - $zi);
        [$cxw, $cyw] = self::project($this->lat, $this->lng, $zi);
        return [$zi, $k, $cxw - $this->w / 2 / $k, $cyw - $this->h / 2 / $k];
    }

    protected function drawFallback(): void
    {
        $x = $this->x;
        $y = $this->y;
        $w = $this->w;
        $h = $this->h;
        $dark = Theme::isDarkColor();
        $r = $this->radius();
        __ui_rect($x, $y, $w, $h, $dark ? 0x1A2130 : 0xE8EDE4, $r);
        __ui_clip($x, $y, $w, $h);
        [$zi, $k, $left, $top] = $this->view();
        $tpl = $this->template();
        $remote = (bool)preg_match('#^https?://#', $tpl);
        // tiles of the next zoom level (half the world px each) on a dense screen: sharp, not upscaled
        $tz = $remote && $zi < 19 && __ui_density() >= 1.5 ? $zi + 1 : $zi;
        $f = 1 << ($tz - $zi);
        $tw = 256 / $f; // a tile in world px of level $zi
        $ts = $tw * $k; // ... in screen px
        $n = 1 << $tz;
        $line = $dark ? 0x2B354B : 0xCDD5C8;
        $minor = $dark ? 0x222B3D : 0xDCE3D6;
        $shown = $total = 0;
        for ($ty = (int)floor($top / $tw); $ty * $tw < $top + $h / $k; $ty++) {
            for ($tx = (int)floor($left / $tw); $tx * $tw < $left + $w / $k; $tx++) {
                $sx = $x + ($tx * $tw - $left) * $k;
                $sy = $y + ($ty * $tw - $top) * $k;
                if ($ty < 0 || $ty >= $n) {
                    __ui_rect($sx, $sy, $ts, $ts, $dark ? 0x141A26 : 0xDCE3EA);
                    continue;
                }
                $wx = (($tx % $n) + $n) % $n;
                $total++;
                $img = $tpl !== '' ? $this->tile(str_replace(['{z}', '{x}', '{y}'], [(string)$tz, (string)$wx, (string)$ty], $tpl)) : null;
                if ($img !== null) {
                    $this->drawTile($img, $sx, $sy, $ts, $ts);
                    $shown++;
                    continue;
                }
                // still loading: a lower zoom level's tile from memory, enlarged (its part is clipped to this tile)
                for ($d = 1; $d <= 5 && $tz - $d >= 0 && $tpl !== ''; $d++) {
                    $up = self::cached(str_replace(['{z}', '{x}', '{y}'], [(string)($tz - $d), (string)($wx >> $d), (string)($ty >> $d)], $tpl));
                    if ($up !== null) {
                        $m = (1 << $d) - 1;
                        __ui_clip($sx, $sy, $ts, $ts);
                        $this->drawTile($up, $sx - ($wx & $m) * $ts, $sy - ($ty & $m) * $ts, $ts * ($m + 1), $ts * ($m + 1));
                        __ui_unclip();
                        continue 2;
                    }
                }
                // no tile: the tile grid, with lines every quarter of a level-$zi tile
                for ($i = 1; $i < 4 / $f; $i++) {
                    __ui_line($sx + 64 * $k * $i, $sy, $sx + 64 * $k * $i, $sy + $ts, $minor, 1);
                    __ui_line($sx, $sy + 64 * $k * $i, $sx + $ts, $sy + 64 * $k * $i, $minor, 1);
                }
                __ui_rect($sx, $sy, $ts, $ts, -1, 0, $line, 1.2);
            }
        }
        if (!$this->loaded && $total > 0 && $shown === $total) {
            $this->loaded = true; // on_load, from the loop (not while drawing)
            self::$loads[] = [$this, $total];
            self::wake();
        }
        $any = $shown > 0;
        // markers: a pin with its tip on the point, the label beside it
        foreach ($this->markers() as $m) {
            if (!is_array($m) || !isset($m['lat'], $m['lng'])) {
                continue;
            }
            [$mx, $my] = self::project((float)$m['lat'], (float)$m['lng'], $zi);
            $px = $x + ($mx - $left) * $k;
            $py = $y + ($my - $top) * $k;
            $c = isset($m['color']) ? color($m['color']) : Theme::DANGER;
            for ($i = 0; $i <= 6; $i++) {
                __ui_line($px - 6.3 + $i * 2.1, $py - 15 + abs($i - 3) * 0.6, $px, $py, $c, 2.2);
            }
            __ui_circle($px, $py - 17, 8.5, $c);
            __ui_circle($px, $py - 17, 3.2, 0xFFFFFF);
            $label = (string)($m['label'] ?? '');
            if ($label !== '') {
                $lw = Bidi::width($label, 12, true) + 16;
                __ui_rect($px + 12, $py - 28, $lw, 22, Root::argb($dark ? 0x111827 : 0xFFFFFF, 0.94), 11, Theme::BORDER, 1);
                Bidi::text($px + 20, $py - 28 + (22 - 12 * 1.25) / 2, $label, 12, Theme::TEXT, true);
            }
        }
        // zoom buttons (top right), the attribution or the coordinates (bottom right)
        $bx = $x + $w - 44;
        foreach ([['plus', $y + 10], ['minus', $y + 46]] as [$icon, $by]) {
            __ui_rect($bx, $by, 34, 34, Theme::SURFACE, 8, Theme::BORDER, 1);
            Icons::draw($icon, $bx + 17, $by + 17, 18, Theme::TEXT);
        }
        $credit = $any ? self::attribution($tpl) : '';
        $note = $credit !== '' ? $credit : sprintf('%.4f, %.4f · z%s', $this->lat, $this->lng, (string)round($this->zoom, 1));
        $nw = min($w, Bidi::width($note, 11) + 14);
        __ui_rect($x + $w - $nw, $y + $h - 20, $nw, 20, Root::argb($dark ? 0x111827 : 0xFFFFFF, 0.8), 0);
        Bidi::text($x + $w - $nw + 7, $y + $h - 20 + (20 - 11 * 1.25) / 2, Node::clip($note, 11, $nw - 14), 11, Theme::MUTED);
        __ui_unclip();
        __ui_rect($x, $y, $w, $h, -1, $r, Theme::BORDER, 1);
    }

    private function drawTile(\Phpn\Ui\Image $img, float $x, float $y, float $w, float $h): void
    {
        $img->radius = 0;
        $img->fit = 'fill';
        $img->alpha = 1.0;
        $img->layout($x, $y, $w, $h);
        $img->draw();
    }

    /** @var list<array{0: Map, 1: int}> maps whose view is complete: on_load, fired by pump() */
    private static array $loads = [];

    /** the loop task runs (and the UI loop polls) until the requests and the on_load calls are done */
    private static function wake(): void
    {
        if (!self::$busy) {
            self::$busy = true;
            \PhpnLoop::$busy++;
            \PhpnLoop::$tasks['phpn.map'] ??= fn (): bool => self::pump();
        }
    }

    private function zoomBy(float $d): void
    {
        $this->zoom = max(0.0, min(19.0, round($this->zoom + $d, 3)));
        $this->moved();
    }

    private function moved(): void
    {
        $this->fire('on_move', ['lat' => round($this->lat, 6), 'lng' => round($this->lng, 6), 'zoom' => round($this->zoom, 2)]);
    }

    public function cursor(): string { return 'pointer'; }

    public function event(array $e, App $app): bool
    {
        $t = $e['type'];
        if ($this->native || !isset($e['x'])) {
            return false; // a native map handles its own gestures
        }
        if ($t === 'pinch' && $this->contains($e['x'], $e['y'])) {
            $s = (float)($e['scale'] ?? 1);
            if ($s > 0) {
                $this->zoomBy(log($s) / log(2));
            }
            return true;
        }
        if ($t === 'down' && $this->contains($e['x'], $e['y'])) {
            $this->drag = [$e['x'], $e['y'], $this->lat, $this->lng, false];
            return true;
        }
        if ($this->drag === null) {
            return false;
        }
        [$x0, $y0, $lat0, $lng0, $moving] = $this->drag;
        if ($t === 'move') {
            $dx = $e['x'] - $x0;
            $dy = $e['y'] - $y0;
            if (!$moving && $dx * $dx + $dy * $dy > 16) {
                $moving = true;
                $this->drag[4] = true;
                \Phpn\Ui\Gesture::$owner = $this; // a scrolling parent leaves the drag to the map
            }
            if ($moving) {
                [$wx, $wy] = self::project($lat0, $lng0, $this->zoom);
                [$lat, $lng] = self::unproject($wx - $dx, $wy - $dy, $this->zoom);
                $this->lat = $lat;
                $this->lng = fmod(fmod($lng + 180, 360) + 360, 360) - 180;
            }
            return $moving;
        }
        if ($t !== 'up') {
            return false;
        }
        $this->drag = null;
        if (\Phpn\Ui\Gesture::$owner === $this) {
            \Phpn\Ui\Gesture::$owner = null;
        }
        if ($moving) {
            $this->moved();
            return true;
        }
        $bx = $this->x + $this->w - 44;
        if ($e['x'] >= $bx && $e['x'] < $bx + 34 && $e['y'] >= $this->y + 10 && $e['y'] < $this->y + 80) {
            $this->zoomBy($e['y'] < $this->y + 44 ? 1 : -1);
            return true;
        }
        // a marker: the nearest pin head within reach
        [$zi, $k, $left, $top] = $this->view();
        $best = null;
        $bestD = 22.0 * 22.0;
        foreach ($this->markers() as $m) {
            if (!is_array($m) || !isset($m['lat'], $m['lng'])) {
                continue;
            }
            [$mx, $my] = self::project((float)$m['lat'], (float)$m['lng'], $zi);
            $px = $this->x + ($mx - $left) * $k;
            $py = $this->y + ($my - $top) * $k - 15;
            $d = ($px - $e['x']) * ($px - $e['x']) + ($py - $e['y']) * ($py - $e['y']);
            if ($d < $bestD) {
                $bestD = $d;
                $best = $m;
            }
        }
        if ($best !== null) {
            $this->fire('on_marker', $best);
        }
        return true;
    }
}
