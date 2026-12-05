<?php
// phpn View — the declarative UI layer (.tpl components are compiled down to this).
// Like Flutter: after every event the screen is rebuilt from state; widgets and components
// are reused by key (their position in the template), so focus, scrolling and
// animations are preserved. Lower layer: Phpn\Ui (Theme, App, __ui_* primitives).

namespace Phpn\View;

use Phpn\Ui\App;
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
        return View::w(Column::class, $key . '#root', ['gap' => 0], $kids);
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
        'white' => 0xFFFFFF,
        'black' => 0x000000,
        default => Theme::TEXT,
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

    public function __construct(private Host $host) {}

    public function measure(float $maxW): array { return [$maxW, 0]; }

    public function children(): array
    {
        $c = self::$overlays;
        return $c ?: ($this->page ? [$this->page] : []);
    }

    public function layout(float $x, float $y, float $w, float $h): void
    {
        parent::layout($x, $y, $w, $h);
        $this->host->applyTheme();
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
        foreach (self::$overlays as $o) {
            $o->odraw();
        }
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
                if ($line !== '' && __ui_text_width($try, 14) > $maxText) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $lines[] = $line;
            $textW = 0;
            foreach ($lines as $l) {
                $textW = max($textW, min($maxText, __ui_text_width($l, 14)));
            }
            $tw = $textW + 32;
            $th = 20 * count($lines) + 20;
            $tx = $this->x + ($this->w - $tw) / 2;
            $y = $bottom - $th;
            __ui_rect($tx, $y, $tw, $th, Theme::isDarkColor() ? 0xE5E7EB : 0x1F2937, min(20, $th / 2));
            foreach ($lines as $i => $l) {
                __ui_text($tx + 16, $y + 11 + 20 * $i, $l, 14, Theme::isDarkColor() ? 0x111827 : 0xFFFFFF);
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
            if ($w instanceof Input || $w instanceof Button || $w instanceof IconButton || $w instanceof Fab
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
            if ($w === self::$focus || ($w instanceof Input && $w->focused)) {
                $cur = $i;
                break;
            }
        }
        $n = count($list);
        $next = $cur < 0 ? ($back ? $n - 1 : 0) : ($cur + ($back ? -1 : 1) + $n) % $n;
        if ($cur >= 0 && $list[$cur] instanceof Input) {
            $list[$cur]->focus(false);
        }
        $t = $list[$next];
        if ($t instanceof Input) {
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

    public function event(array $e, App $app): bool
    {
        if ($this->old !== null && in_array($e['type'], ['down', 'up', 'key'], true)) {
            return false; // clicks are ignored during a transition
        }
        if (isset($e['x']) && $e['type'] === 'move') {
            $this->pointer = [$e['x'], $e['y']];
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
            __ui_text($this->x + 2, $this->y + $this->h - 16, (string)$this->p['error'], 12, Theme::DANGER);
        }
    }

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
            $lw = __ui_text_width($label, 11, true);
            __ui_text($ix - $lw / 2, $this->y + $this->h / 2 + 8, $label, 11, 0xFFFFFF, true);
        }
        __ui_opacity(1);
    }

    /** text: truncated with "…" if it does not fit */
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

/** column or row: gap, pad, align, bg, radius, border */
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
        // align=stack (sheet / dialog content): only lists, scrolls and tabs grow in height
        $stack = $this->vertical() && $this->pv('align') === 'stack';
        $grows = [];
        foreach ($this->kids as $i => $k) {
            $sizes[$i] = $k->measure($iw);
            $grows[$i] = $k->grow && (!$stack || ScrollColumn::shrinkable($k));
            if ($grows[$i]) {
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
                $ch = $grows[$i] ? $free / $growers : $ch;
                $cw2 = $align === 'stretch' || ($stack && ($k instanceof Row || $k->grow)) ? $iw : min($cw, $iw);
                $cx = $x + $pad + match ($align) { 'center' => ($iw - $cw2) / 2, 'end' => $iw - $cw2, default => 0 };
                $k->layout($cx, $pos, $cw2, $ch);
                $pos += $ch + $gap;
            } else {
                $cw = $grows[$i] ? $free / $growers : $cw;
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
        foreach ($this->kids as $k) {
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

// ===================================================================== icons

/** Icons are drawn from lines (no font needed) */
final class Icons
{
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
        Icons::draw((string)$this->pv('name', $this->pv('icon', '')), $this->x + $this->w / 2, $this->y + $this->h / 2, min($this->w, $this->h), $c);
    }
}

// ===================================================================== buttons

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

/** floating action button: scaffold places it in the bottom-right corner */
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

// ===================================================================== input

/** text field: bind (two-way), hint, label, enter, change, password */
final class Input extends Node
{
    public string $value = '';
    public bool $focused = false;
    /** caret, selection, clipboard (Phpn\Ui\TextEdit) */
    public \Phpn\Ui\TextEdit $edit;

    /** value last sent through bind */
    private ?string $sent = null;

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
    }

    private function labelH(): float { return $this->pv('label') !== null ? 22 : 0; }

    public function measure(float $maxW): array
    {
        return [$this->flag('full') ? $maxW : 220, 44 + $this->labelH() + $this->errorH()];
    }

    public function draw(): void
    {
        $y = $this->y;
        if (($label = $this->pv('label')) !== null) {
            __ui_text($this->x + 2, $y, (string)$label, 13, Theme::MUTED, true);
            $y += $this->labelH();
        }
        $h = $this->h - $this->labelH() - $this->errorH();
        $err = !empty($this->p['error']);
        __ui_rect($this->x, $y, $this->w, $h, Theme::SURFACE, 10, $err ? Theme::DANGER : ($this->focused ? Theme::PRIMARY : Theme::BORDER), $this->focused || $err ? 2 : 1);
        $ty = $y + ($h - 14 * 1.25) / 2;
        $shown = $this->flag('password') ? str_repeat('•', mb_strlen($this->value)) : $this->value;
        __ui_clip($this->x + 8, $y, $this->w - 16, $h);
        if ($this->value === '' && !$this->focused) {
            __ui_text($this->x + 14, $ty, (string)$this->pv('hint', ''), 14, Theme::PLACEHOLDER);
        } else {
            // long text scrolls so the caret stays visible; selection highlighted
            $this->edit->paint($shown, $this->x + 14, $ty, $this->w - 30, $y + 11, $h - 22, 14, $this->focused);
        }
        __ui_unclip();
        $this->drawError();
    }

    private function changed(): void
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
            $this->fire('blur', $this->value);
        }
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
        if ($e['type'] !== 'key' || !$this->focused) {
            return false;
        }
        $key = $e['key'] ?? null;
        $r = $this->edit->key($e, $this->value);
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

final class Checkbox extends Node
{
    public function measure(float $maxW): array
    {
        $t = (string)$this->pv('label', '');
        return [22 + ($t !== '' ? 10 + __ui_text_width($t, 14) : 0), 28];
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
            __ui_text($this->x + 32, $this->y + ($this->h - 17.5) / 2, $t, 14, Theme::TEXT);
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
            __ui_text($this->x + 2, $y, (string)$label, 13, Theme::MUTED, true);
            $v = $this->shown();
            __ui_text($this->x + $this->w - 2 - __ui_text_width($v, 13, true), $y, $v, 13, Theme::TEXT, true);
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

// ===================================================================== indicators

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

/** spinning loading indicator */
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
        $tw = __ui_text_width($t, 16, true);
        __ui_text($cx - $tw / 2, $y + 74, $t, 16, Theme::TEXT, true);
        // the line below the title: subtitle=, or text= when title= is given too
        $s = (string)$this->pv('subtitle', $this->pv('title') !== null ? $this->pv('text', '') : '');
        if ($s !== '') {
            $s = self::fit($s, 13, false, $this->w - 16);
            $sw = __ui_text_width($s, 13);
            __ui_text($cx - $sw / 2, $y + 100, $s, 13, Theme::MUTED);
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
        if ($this->pressing && isset($this->p['hold'])) {
            $bg = Theme::mix($bg, Theme::PRIMARY, min(0.12, (__ui_now() - Hold::$t0) * 0.3));
            Host::$cur?->ui->invalidate();
        }
        __ui_rect($this->x, $this->y + 1.5, $this->w, $this->h, Theme::mix(Theme::BG, 0x000000, 0.05), $r);
        __ui_rect($this->x, $this->y, $this->w, $this->h, $bg, $r, Theme::BORDER, 1);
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
            $r->layout($x + $dx, $y + $i * $step - $this->offset, $w - 8, $this->rowH);
            $keep[$i] = $r;
        }
        $this->rows = $keep;
        $this->first = false;
    }

    public function draw(): void
    {
        if ($this->count() === 0) {
            $this->emptyCol?->draw();
            return;
        }
        __ui_clip($this->x, $this->y, $this->w, $this->h);
        foreach ($this->rows as $r) {
            $a = $this->appear[spl_object_id($r)] ?? null;
            if ($a !== null) {
                __ui_opacity($a);
            }
            $r->draw();
            if ($a !== null) {
                __ui_opacity(1);
            }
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
    protected function content(): array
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
            __ui_text($dx + 24, $dy + 22, self::fit((string)$t, 18, true, $dw - 48), 18, Theme::TEXT, true);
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
            __ui_text($sx + 20, $sy + 28, self::fit((string)$t, 18, true, $sw - 40), 18, Theme::TEXT, true);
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
            __ui_text($mx + 16, $ry + 13, self::fit((string)$label, 14, $sel, $mw - 56), 14, $sel ? Theme::PRIMARY : Theme::TEXT, $sel);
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

    public function draw(): void
    {
        if (isset($this->p['label'])) {
            __ui_text($this->x + 2, $this->y, (string)$this->p['label'], 13, Theme::MUTED, true);
        }
        $y = $this->y + $this->fieldTop();
        $err = !empty($this->p['error']);
        $on = $this->active();
        __ui_rect($this->x, $y, $this->w, 46, $this->hover && !$on ? Theme::HOVER : Theme::SURFACE, 10, $err ? Theme::DANGER : ($on ? Theme::PRIMARY : Theme::BORDER), $on || $err ? 2 : 1);
        $txt = $this->shown();
        $ph = $txt === '';
        $txt = $ph ? (string)$this->pv('hint', 'Select') : $txt;
        __ui_text($this->x + 14, $y + 14, self::fit($txt, 15, false, $this->w - 54), 15, $ph ? Theme::PLACEHOLDER : Theme::TEXT);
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
            __ui_text($this->x + 2, $this->y, (string)$this->p['label'], 13, Theme::MUTED, true);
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
        $tw = __ui_text_width($title, 17, true);
        __ui_text($bx + ($bw - $tw) / 2, $by + 15, $title, 17, Theme::TEXT, true);
        foreach ([-1, 1] as $d) {
            $cx = $d < 0 ? $bx + 26 : $bx + $bw - 26;
            if ($this->canShift($d)) {
                __ui_circle($cx, $by + 25, 17, Theme::HOVER);
            }
            Icons::draw($d < 0 ? 'chevron-left' : 'chevron-right', $cx, $by + 25, 18, $this->canShift($d) ? Theme::TEXT : Theme::PLACEHOLDER);
        }
        $cw = $bw / 7;
        foreach ($week as $i => $wd) {
            $ww = __ui_text_width($wd, 12, true);
            __ui_text($bx + $i * $cw + ($cw - $ww) / 2, $by + 52, $wd, 12, $i >= 5 ? Theme::DANGER : Theme::MUTED, true);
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
            $tw = __ui_text_width($t, 14, $iso === $today || $iso === $sel);
            __ui_text($mx - $tw / 2, $cy + 11, $t, 14, $c, $iso === $today || $iso === $sel);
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
        $tw = __ui_text_width($today, 14, true) + 28;
        $out['today'] = [$today, $bx + $bw - 12 - $tw, $tw];
        if ($this->clearable()) {
            $out['clear'] = [$clear, $bx + 12, __ui_text_width($clear, 14, true) + 28];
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
            __ui_text($fx + 14, $fy + 9, $label, 14, $k === 'today' ? Theme::PRIMARY : Theme::DANGER, true);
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
            $lw = __ui_text_width($label, 14, true) + ($icon !== '' ? 24 : 0);
            $lx = $this->x + $i * $tw + ($tw - $lw) / 2;
            $c = $on ? Theme::PRIMARY : Theme::MUTED;
            if ($icon !== '') {
                Icons::draw($icon, $lx + 9, $this->y + 24, 18, $c);
                $lx += 24;
            }
            __ui_text($lx, $this->y + 15, $label, 14, $c, true);
            if (isset($k->p['badge'])) {
                $b = (string)$k->p['badge'];
                $bw = max(18, __ui_text_width($b, 11, true) + 10);
                __ui_rect($lx + __ui_text_width($label, 14, true) + 6, $this->y + 14, $bw, 18, $on ? Theme::PRIMARY : Theme::BORDER, 9);
                __ui_text($lx + __ui_text_width($label, 14, true) + 6 + ($bw - __ui_text_width($b, 11, true)) / 2, $this->y + 16, $b, 11, $on ? Theme::ON_PRIMARY : Theme::TEXT, true);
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
                $bw = max(16, __ui_text_width($b, 10, true) + 8);
                __ui_rect($mx + 6, $this->y + 6, $bw, 16, Theme::DANGER, 8);
                __ui_text($mx + 6 + ($bw - __ui_text_width($b, 10, true)) / 2, $this->y + 7.5, $b, 10, 0xFFFFFF, true);
            }
            $t = self::fit((string)($k->p['text'] ?? ''), 12, $on, $k->w - 8);
            $tw = __ui_text_width($t, 12, $on);
            __ui_text($mx - $tw / 2, $this->y + 42, $t, 12, $c, $on);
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
            $lw = __ui_text_width($l, 34, true);
            __ui_text($this->x + ($this->w - $lw) / 2, $this->y + $ih / 2 - 22, $l, 34, 0xFFFFFF, true);
        }
        __ui_unclip();
        if (($b = $this->pv('badge')) !== null && $b !== '') {
            $bw = __ui_text_width((string)$b, 11, true) + 14;
            __ui_rect($this->x + 10, $this->y + 10, $bw, 22, Root::argb(0x000000, 0.55), 11);
            __ui_text($this->x + 17, $this->y + 14, (string)$b, 11, 0xFFFFFF, true);
        }
        $ty = $this->y + $ih + 12;
        if (($t = $this->pv('title')) !== null) {
            __ui_text($this->x + 12, $ty, self::fit((string)$t, 15, true, $this->w - 24), 15, Theme::TEXT, true);
            $ty += 24;
        }
        if (($st = $this->pv('subtitle')) !== null) {
            __ui_text($this->x + 12, $ty, self::fit((string)$st, 13, false, $this->w - 24), 13, Theme::MUTED);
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
                $k->layout($x + $w - 56 - 20, $y + $h - 56 - 24 - $navH, 56, 56);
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
