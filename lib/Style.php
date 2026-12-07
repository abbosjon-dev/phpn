<?php
// phpn styles at run time: the stylesheet compiled from styles.php (src/Dialect/Styles.php checks it and emits a
// Style::load() call into the bootstrap) is applied to the widget tree before every layout — selectors, states
// (:hover, :pressed ...), @dark, breakpoints (@sm/@md/@lg), utility classes, inheritance of text properties and
// transitions between state colors. Documentation: docs/ui/styles.md.

namespace Phpn\View;

use Phpn\Ui\App;
use Phpn\Ui\Ease;
use Phpn\Ui\Theme;
use Phpn\Ui\Widget;

final class Style
{
    /** @var list<array{0: list<array{0: string, 1: list<string>, 2: string}>, 1: array, 2: array, 3: int}> [selector, conditions, declarations, rank] */
    public static array $rules = [];
    /** @var array<string, list<int>> rules by the tag of their subject */
    private static array $byTag = [];
    /** @var array<string, list<int>> rules by a class of their subject (utility classes are added on first use) */
    private static array $byClass = [];
    /** @var array<string, true> custom color names (for utility classes such as bg-brand) */
    public static array $tokens = [];
    /** some rule has more than one compound (a > b, a b): the ancestors of every node are tracked */
    private static bool $complex = false;
    /** some rule depends on :pressed — pointer down/up repaint */
    public static bool $pressRules = false;
    private static array $cache = [];
    /** ancestor chains: id => [parent id, tag, classes] */
    private static array $chain = [0 => [0, '', []]];
    private static array $chainIds = [];
    public static int $frame = 0;
    private static string $env = '';
    private static float $width = 0;
    private static bool $dark = false;
    /** where the pointer went down (the :pressed state), null — not pressed */
    public static ?array $down = null;
    /** opacity of the drawing in progress (nested style opacities multiply) */
    public static float $opacity = 1.0;

    /** widget class -> its template tag (the type selector) */
    const TAGS = [
        Scaffold::class => 'scaffold', AppBar::class => 'appbar', Body::class => 'body', Row::class => 'row', Column::class => 'column',
        Center::class => 'center', Card::class => 'card', Scroll::class => 'scroll', Text::class => 'text', Title::class => 'title',
        Button::class => 'button', IconButton::class => 'icon_button', Fab::class => 'fab', Input::class => 'input',
        Checkbox::class => 'checkbox', Toggle::class => 'toggle', Slider::class => 'slider', Segmented::class => 'segmented',
        Spacer::class => 'spacer', Divider::class => 'divider', Spinner::class => 'spinner', EmptyState::class => 'empty_state',
        Image::class => 'image', Progress::class => 'progress', Icon::class => 'icon', Tabs::class => 'tabs', Tab::class => 'tab',
        BottomNav::class => 'bottom_nav', NavItem::class => 'nav_item', Dialog::class => 'dialog', Sheet::class => 'sheet',
        Dropdown::class => 'dropdown', DatePicker::class => 'date_picker', Grid::class => 'grid', ImageCard::class => 'image_card',
        TextArea::class => 'textarea', MenuItem::class => 'item', DragHandle::class => 'handle', VList::class => 'list',
        WebView::class => 'webview', Video::class => 'video', Map::class => 'map',
    ];

    const BOX = ['margin', 'margin_x', 'margin_y', 'margin_top', 'margin_right', 'margin_bottom', 'margin_left',
        'min_width', 'max_width', 'min_height', 'max_height'];

    /** the compiled stylesheet (called by the bootstrap); $tokens: custom colors name => [light, dark] */
    public static function load(array $rules, array $tokens = []): void
    {
        self::$rules = $rules;
        self::$byTag = self::$byClass = self::$cache = [];
        self::$complex = self::$pressRules = false;
        foreach ($rules as $i => [$sel, $conds]) {
            [$tag, $classes] = $sel[count($sel) - 1];
            if ($classes) {
                self::$byClass[$classes[0]][] = $i;
            } else {
                self::$byTag[$tag][] = $i;
            }
            if (count($sel) > 1) {
                self::$complex = true;
            }
            if (isset($conds['pressed'])) {
                self::$pressRules = true;
            }
        }
        foreach ($tokens as $name => [$light, $dark]) {
            ThemeData::token($name, $light, $dark);
            self::$tokens[$name] = true;
        }
    }

    /** class="a b", class={['a', 'b']} or class={['done' => $task->done]} -> ['a', 'b'] */
    public static function classes(mixed $v): array
    {
        if (is_string($v)) {
            return $v === '' ? [] : preg_split('/\s+/', trim($v), -1, PREG_SPLIT_NO_EMPTY);
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $k => $on) {
            if (is_int($k)) {
                foreach (self::classes($on) as $c) {
                    $out[] = $c;
                }
            } elseif ($on) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /** {Component class="x"}: the classes go on the component's root widget */
    public static function addClass(Widget $w, mixed $cls): Widget
    {
        if ($w->inl !== null) {
            $have = self::classes($w->inl['class'] ?? '');
            $w->inl['class'] = implode(' ', array_merge($have, self::classes($cls)));
        }
        return $w;
    }

    /** styles the tree before a layout: window width (breakpoints) and dark mode */
    public static function run(Widget $root, array $more, float $width, bool $dark): void
    {
        self::$frame++;
        self::$width = $width;
        self::$dark = $dark;
        $bp = '';
        foreach (StyleRules::BREAKPOINTS as $n => $min) {
            $bp .= $width >= $min ? $n : '';
        }
        self::$env = ($dark ? 'd' : 'l') . $bp;
        if (count(self::$cache) > 4000) {
            self::$cache = [];
        }
        if (count(self::$chainIds) > 8000) {
            self::$chainIds = [];
            self::$chain = [0 => [0, '', []]];
        }
        self::walk($root, 0, []);
        foreach ($more as $o) {
            self::walk($o, 0, []);
        }
    }

    /** rows a list builds during its layout get the list's context */
    public static function late(Widget $w, ?array $ctx): void
    {
        if ($ctx !== null && self::$frame > 0) {
            self::walk($w, $ctx[0], $ctx[1]);
        }
    }

    private static function walk(Widget $w, int $anc, array $inh): void
    {
        if ($w->tag !== '' && $w->sframe !== self::$frame) {
            $w->sframe = self::$frame;
            [$anc, $inh] = self::apply($w, $anc, $inh);
        }
        if ($w instanceof VList) {
            $w->sctx = [$anc, $inh];
        }
        $drop = false;
        // an open dialog or sheet lays out its template children in a panel of its own: they are its children here
        foreach ($w instanceof Overlay ? $w->kids : $w->children() as $k) {
            self::walk($k, $anc, $inh);
            if ($k->gone) {
                $drop = true;
            }
        }
        if ($drop && $w instanceof Node) {
            $kids = [];
            foreach ($w->kids as $k) {
                if (!$k->gone) {
                    $kids[] = $k;
                }
            }
            $w->kids = $kids;
        }
    }

    /** a node's state bits for :hover, :pressed, :focus, :disabled, :selected, :checked */
    private static function state(Widget $w, array $p): array
    {
        $st = [];
        $dis = !empty($p['disabled']);
        if ($w->hover && !$dis) {
            $st['hover'] = true;
        }
        if (self::$down !== null && !$dis && $w->contains(self::$down[0], self::$down[1])) {
            $st['pressed'] = true;
        }
        if (Root::$focus === $w || ($w instanceof TextField && $w->focused)) {
            $st['focus'] = true;
        }
        if ($dis) {
            $st['disabled'] = true;
        }
        $checked = !empty($p['checked']) || (($w instanceof Checkbox || $w instanceof Toggle) && !empty($p['value']));
        if ($checked) {
            $st['checked'] = true;
        }
        if ($checked || !empty($p['selected']) || !empty($p['active'])) {
            $st['selected'] = true;
        }
        return $st;
    }

    private static function isContainer(Widget $w): bool
    {
        return $w instanceof Flex || $w instanceof ScrollColumn || $w instanceof Scroll || $w instanceof Center || $w instanceof VList
            || $w instanceof Grid || $w instanceof Scaffold || $w instanceof Tabs || $w instanceof Overlay;
    }

    /** @return array{0: int, 1: array} the context for the children: ancestor id, inherited text properties */
    private static function apply(Widget $w, int $anc, array $inh): array
    {
        $base = $w->inl;
        if ($base === null) {
            return [$anc, $inh];
        }
        $cls = isset($base['class']) ? self::classes($base['class']) : [];
        $tag = $w->tag;
        $decl = [];
        $stateful = false;
        if (self::$rules || $cls) {
            $st = self::state($w, $base);
            [$decl, $stateful] = self::match($tag, $cls, $anc, $st);
        }
        $p = $base;
        foreach ($decl as $k => $v) {
            if (!isset($p[$k])) {
                $p[$k] = $v;
            }
        }
        $text = $w instanceof Text || $w instanceof Icon;
        if ($inh && $text) {
            foreach ($inh as $k => $v) {
                if (isset($p[$k]) || ($w instanceof Icon && $k !== 'color') || ($w instanceof Title && $k === 'size')
                    || ($k === 'color' && !empty($p['muted']))) {
                    continue;
                }
                $p[$k] = $v;
            }
        }
        // transitions between state colors
        $dur = (float)($p['transition'] ?? ($stateful ? 150 : 0));
        if ($dur > 0 || $w->sanim !== null) {
            $p = self::animate($w, $p, $dur);
        }
        $box = null;
        foreach (self::BOX as $k) {
            if (isset($p[$k])) {
                $box = self::box($p);
                break;
            }
        }
        $w->sbox = $box;
        $w->sopacity = isset($p['opacity']) ? (float)$p['opacity'] : 1.0;
        $w->gone = !empty($p['hidden']);
        $w->stateful = $stateful;
        if ($p !== $w->currentProps()) {
            $w->restyle($p);
        }
        if (self::$complex) {
            $key = $anc . '/' . $tag . '.' . implode('.', $cls);
            $id = self::$chainIds[$key] ??= count(self::$chain);
            self::$chain[$id] = [$anc, $tag, $cls];
            $anc = $id;
        }
        if (self::isContainer($w)) {
            foreach (StyleRules::INHERITED as $k) {
                if (isset($p[$k])) {
                    $inh[$k] = $p[$k];
                }
            }
        }
        return [$anc, $inh];
    }

    /** [top, right, bottom, left margins, min w, max w, min h, max h] */
    private static function box(array $p): array
    {
        $m = (float)($p['margin'] ?? 0);
        $mx = (float)($p['margin_x'] ?? $m);
        $my = (float)($p['margin_y'] ?? $m);
        return [(float)($p['margin_top'] ?? $my), (float)($p['margin_right'] ?? $mx), (float)($p['margin_bottom'] ?? $my),
            (float)($p['margin_left'] ?? $mx), (float)($p['min_width'] ?? 0), (float)($p['max_width'] ?? INF),
            (float)($p['min_height'] ?? 0), (float)($p['max_height'] ?? INF)];
    }

    /** colors and opacity that changed since the last frame move to their new value over $dur ms */
    private static function animate(Widget $w, array $p, float $dur): array
    {
        $now = __ui_now();
        $anims = $w->sanim ?? [];
        foreach (['bg', 'color', 'border_color', 'opacity'] as $k) {
            $target = $p[$k] ?? null;
            $a = $anims[$k] ?? null;
            if ($a === null || $a[0] === $target) {
                if ($a === null) {
                    $anims[$k] = [$target, null, 0.0, 0.0];
                } elseif ($a[1] !== null) {
                    $t = ($now - $a[2]) / $a[3];
                    if ($t >= 1) {
                        $anims[$k] = [$target, null, 0.0, 0.0];
                    } elseif ($target !== null) {
                        $p[$k] = self::mix($k, $a[1], $target, Ease::apply('out', $t));
                    }
                }
                continue;
            }
            // a new target: start from what is on screen now
            $from = $a[0];
            if ($a[1] !== null) {
                $t = ($now - $a[2]) / $a[3];
                $from = $t < 1 && $a[0] !== null ? self::mix($k, $a[1], $a[0], Ease::apply('out', $t)) : $a[0];
            }
            if ($dur <= 0 || $from === null || $target === null || $from === true || $target === true) {
                $anims[$k] = [$target, null, 0.0, 0.0];
                continue;
            }
            $anims[$k] = [$target, $from, $now, $dur / 1000];
            $p[$k] = $from;
            App::$current?->animate($dur, fn (float $t) => null);
        }
        $w->sanim = $anims;
        return $p;
    }

    private static function mix(string $k, mixed $a, mixed $b, float $t): mixed
    {
        if ($k === 'opacity') {
            return (float)$a + ((float)$b - (float)$a) * $t;
        }
        return Theme::mix(Theme::rgb(color($a)), Theme::rgb(color($b)), $t);
    }

    /** declarations of the rules that match, in cascade order; [declarations, has state rules] */
    private static function match(string $tag, array $cls, int $anc, array $st): array
    {
        $key = $tag . '|' . implode(' ', $cls) . '|' . implode(',', array_keys($st)) . '|' . self::$env . (self::$complex ? '|' . $anc : '');
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $cands = self::$byTag[$tag] ?? [];
        foreach ($cls as $c) {
            if (!isset(self::$byClass[$c])) {
                self::utility($c);
            }
            foreach (self::$byClass[$c] as $i) {
                $cands[] = $i;
            }
        }
        $hit = [];
        $stateful = false;
        foreach (array_unique($cands) as $i) {
            [$sel, $conds, $decls, $rank] = self::$rules[$i];
            $n = count($sel) - 1;
            [$t, $need] = $sel[$n];
            if (($t !== '' && $t !== $tag) || array_diff($need, $cls)) {
                continue;
            }
            if ($n > 0 && !self::up($sel, $n - 1, $anc)) {
                continue;
            }
            $ok = true;
            foreach ($conds as $c => $v) {
                if ($c === 'bp') {
                    $ok = $ok && self::$width >= StyleRules::BREAKPOINTS[$v];
                } elseif ($c === 'dark') {
                    $ok = $ok && self::$dark;
                } else {
                    $stateful = true;
                    $ok = $ok && isset($st[$c]);
                }
            }
            if ($ok) {
                $hit[$rank] = $decls;
            }
        }
        ksort($hit);
        $out = [];
        foreach ($hit as $d) {
            foreach ($d as $k => $v) {
                $out[$k] = $v;
            }
        }
        return self::$cache[$key] = [$out, $stateful];
    }

    /** compound $i of $sel matches an ancestor of the node whose parent is $anc */
    private static function up(array $sel, int $i, int $anc): bool
    {
        [$tag, $need] = $sel[$i];
        $child = $sel[$i + 1][2] === '>';
        for ($a = $anc; $a !== 0; $a = self::$chain[$a][0]) {
            [$pa, $t, $have] = self::$chain[$a];
            if (($tag === '' || $tag === $t) && !array_diff($need, $have) && ($i === 0 || self::up($sel, $i - 1, $pa))) {
                return true;
            }
            if ($child) {
                return false;
            }
        }
        return false;
    }

    /** a utility class (p-4, md:hidden ...) becomes a rule on first use; utilities beat stylesheet rules, inline attributes beat them */
    private static function utility(string $c): void
    {
        self::$byClass[$c] = [];
        $u = StyleRules::utility($c, self::$tokens + array_fill_keys(array_keys(ThemeData::$names), true));
        if ($u === null) {
            return;
        }
        [$conds, $decls] = $u;
        $i = count(self::$rules);
        self::$rules[] = [[['', [$c], '']], $conds, $decls, 1000000000 + count($conds) * 10000000 + $i];
        self::$byClass[$c][] = $i;
        if (isset($conds['pressed'])) {
            self::$pressRules = true;
        }
    }

    /** "dump styles": the styled nodes and their resolved style properties */
    public static function dump(Widget $w, int $depth = 0): string
    {
        $out = '';
        $p = $w->currentProps();
        if ($p !== null) {
            if ($w->tag !== '') {
                $line = str_repeat('  ', $depth) . $w->tag;
                foreach (self::classes($p['class'] ?? '') as $c) {
                    $line .= '.' . $c;
                }
                if (isset($p['text']) && is_scalar($p['text'])) {
                    $line .= ' ' . json_encode((string)$p['text'], JSON_UNESCAPED_UNICODE);
                }
                $props = [];
                foreach ($p as $k => $v) {
                    if (isset(StyleRules::PROPS[$k]) && !in_array($k, ['text'], true) && $v !== null && (is_scalar($v))) {
                        $props[$k] = $k . '=' . (is_bool($v) ? ($v ? 'true' : 'false') : (is_int($v) && in_array($k, ['bg', 'color', 'border_color'], true) && $v >= 0 ? sprintf('#%06X', $v) : (string)$v));
                    }
                }
                ksort($props);
                $out .= $line . ($props ? ' ' . implode(' ', $props) : '') . sprintf(' @%d,%d %dx%d', (int)round($w->x), (int)round($w->y), (int)round($w->w), (int)round($w->h)) . "\n";
                $depth++;
            }
        }
        foreach ($w instanceof Root ? $w->layers() : ($w instanceof Overlay ? $w->content() : $w->children()) as $k) {
            $out .= self::dump($k, $depth);
        }
        return $out;
    }
}
