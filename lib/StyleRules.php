<?php
// phpn styles — the vocabulary of the style system: properties and their value types, state and breakpoint
// variants, theme color names and the utility classes (p-4, bg-surface, md:hidden ...). Pure PHP with no runtime
// dependencies: the compiler loads it to validate styles.php and the class names in .tpl files, and the app is
// compiled with it to turn utility classes into rules (lib/Style.php). Documentation: docs/ui/styles.md.

namespace Phpn\View;

final class StyleRules
{
    /** responsive breakpoints: minimum window width in dp (mobile first — @md applies from 768 dp up) */
    const BREAKPOINTS = ['sm' => 640, 'md' => 768, 'lg' => 1024];

    /** state variants (:hover ...) */
    const STATES = ['hover', 'pressed', 'focus', 'disabled', 'selected', 'checked'];

    /** built-in theme color names (Theme palette tokens) and plain colors */
    const COLORS = ['bg', 'background', 'surface', 'text', 'muted', 'border', 'primary', 'primary_hover', 'primary_soft',
        'danger', 'success', 'on_primary', 'hover', 'danger_soft', 'danger_border', 'placeholder', 'scrollbar',
        'white', 'black', 'transparent'];

    /**
     * style properties => value type:
     *   num — a number (dp), num+ — a number >= 0, color — a color, bool — true/false, 0..1 / 0..5 — a number in range,
     *   a|b|c — one of the words
     */
    const PROPS = [
        // layout of a container's children (row, column, card, body, scroll ...)
        'gap' => 'num+', 'direction' => 'row|column', 'align' => 'start|center|end|stretch|stack',
        'justify' => 'start|center|end|between',
        // padding (inside) and margin (outside, in rows, columns, cards and page bodies)
        'pad' => 'num+', 'pad_x' => 'num+', 'pad_y' => 'num+', 'pad_top' => 'num+', 'pad_right' => 'num+', 'pad_bottom' => 'num+', 'pad_left' => 'num+',
        'margin' => 'num', 'margin_x' => 'num', 'margin_y' => 'num', 'margin_top' => 'num', 'margin_right' => 'num', 'margin_bottom' => 'num', 'margin_left' => 'num',
        // size
        'width' => 'num+', 'height' => 'num+', 'min_width' => 'num+', 'max_width' => 'num+', 'min_height' => 'num+', 'max_height' => 'num+',
        'grow' => 'bool', 'hidden' => 'bool',
        // box paint
        'bg' => 'color', 'border' => 'border', 'border_color' => 'color', 'border_width' => 'num+', 'radius' => 'num+',
        'shadow' => '0..5', 'opacity' => '0..1', 'transition' => 'num+',
        // text (color, size, font_weight, line_height and letter_spacing are inherited from containers, like CSS)
        'color' => 'color', 'size' => 'num+', 'font_weight' => 'weight', 'bold' => 'bool', 'line_height' => 'num+',
        'letter_spacing' => 'num', 'text_align' => 'start|center|end',
        // widget variants that are plain flags
        'primary' => 'bool', 'danger' => 'bool', 'ghost' => 'bool', 'small' => 'bool', 'full' => 'bool', 'muted' => 'bool',
        'wrap' => 'bool', 'upper' => 'bool', 'strike' => 'bool', 'row' => 'bool',
    ];

    /** text properties a container passes on to the text inside it */
    const INHERITED = ['color', 'size', 'font_weight', 'line_height', 'letter_spacing', 'text_align'];

    const WEIGHTS = ['normal' => 400, 'medium' => 500, 'semibold' => 600, 'bold' => 700];

    /** spacing scale of the utilities: p-4 = 4 * 4 = 16 dp */
    const UNIT = 4;
    const RADII = ['none' => 0, 'sm' => 4, '' => 8, 'md' => 8, 'lg' => 12, 'xl' => 16, '2xl' => 24, 'full' => 9999];
    const TEXT_SIZES = ['xs' => 12, 'sm' => 13, 'base' => 14, 'lg' => 16, 'xl' => 20, '2xl' => 24, '3xl' => 30];
    const SHADOWS = ['none' => 0, 'sm' => 1, '' => 2, 'md' => 3, 'lg' => 4, 'xl' => 5];
    const LEADING = ['tight' => 1.25, 'snug' => 1.35, 'normal' => 1.45, 'relaxed' => 1.65, 'loose' => 2.0];
    const TRACKING = ['tighter' => -1.0, 'tight' => -0.5, 'normal' => 0.0, 'wide' => 0.5, 'wider' => 1.0, 'widest' => 2.0];

    /** short property names of the spacing utilities */
    const SPACING = [
        'p' => ['pad'], 'px' => ['pad_x'], 'py' => ['pad_y'], 'pt' => ['pad_top'], 'pr' => ['pad_right'], 'pb' => ['pad_bottom'], 'pl' => ['pad_left'],
        'm' => ['margin'], 'mx' => ['margin_x'], 'my' => ['margin_y'], 'mt' => ['margin_top'], 'mr' => ['margin_right'], 'mb' => ['margin_bottom'], 'ml' => ['margin_left'],
        'gap' => ['gap'], 'w' => ['width'], 'h' => ['height'], 'min-w' => ['min_width'], 'max-w' => ['max_width'],
        'min-h' => ['min_height'], 'max-h' => ['max_height'],
    ];

    /** whether $v is a color: 0xRRGGBB, '#RGB', '#RRGGBB', a theme color name or a custom token ($tokens: name => true) */
    public static function isColor(mixed $v, array $tokens = []): bool
    {
        if (is_int($v)) {
            return $v >= 0 && $v <= 0xFFFFFF;
        }
        if (!is_string($v)) {
            return false;
        }
        if ($v !== '' && $v[0] === '#') {
            return (bool)preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $v);
        }
        return in_array($v, self::COLORS, true) || isset($tokens[$v]);
    }

    /**
     * checks a property value; returns null when it is valid, else what is wrong.
     * @param array<string, true> $tokens custom color names
     */
    public static function check(string $prop, mixed $v, array $tokens = []): ?string
    {
        $type = self::PROPS[$prop] ?? null;
        if ($type === null) {
            return "unknown property '$prop'" . self::didYouMean($prop, array_keys(self::PROPS));
        }
        $num = is_int($v) || is_float($v);
        switch ($type) {
            case 'num':
                return $num ? null : "$prop: a number expected";
            case 'num+':
                return $num && $v >= 0 ? null : "$prop: a number >= 0 expected";
            case 'bool':
                return is_bool($v) ? null : "$prop: true or false expected";
            case 'color':
                return self::isColor($v, $tokens) ? null : "$prop: unknown color " . var_export($v, true) . ' (#RRGGBB, #RGB or a theme color: '
                    . implode(', ', array_merge(array_diff(self::COLORS, ['background']), array_keys($tokens))) . ')';
            case 'border':
                return is_bool($v) || self::isColor($v, $tokens) ? null : "$prop: true, false or a color expected";
            case 'weight':
                return isset(self::WEIGHTS[$v]) || (is_int($v) && $v >= 100 && $v <= 900) ? null
                    : "$prop: normal, medium, semibold, bold or 100..900 expected";
            case '0..1':
                return $num && $v >= 0 && $v <= 1 ? null : "$prop: a number from 0 to 1 expected";
            case '0..5':
                return is_int($v) && $v >= 0 && $v <= 5 ? null : "$prop: an integer from 0 to 5 expected";
            default:
                $words = explode('|', $type);
                return is_string($v) && in_array($v, $words, true) ? null : "$prop: one of " . implode(', ', $words) . ' expected';
        }
    }

    /** ' (did you mean x?)' for a misspelled name */
    public static function didYouMean(string $s, array $names): string
    {
        $best = null;
        $bd = 3;
        foreach ($names as $n) {
            $d = levenshtein($s, (string)$n);
            if ($d < $bd) {
                $bd = $d;
                $best = $n;
            }
        }
        return $best !== null ? " (did you mean '$best'?)" : '';
    }

    /**
     * a utility class -> [conditions, declarations], or null when $cls is not one.
     * Conditions: ['bp' => 'md', 'dark' => true, 'hover' => true ...] from prefixes (md:, dark:, hover: ...).
     * @param array<string, true> $tokens custom color names
     */
    public static function utility(string $cls, array $tokens = []): ?array
    {
        $conds = [];
        $parts = explode(':', $cls);
        $base = array_pop($parts);
        foreach ($parts as $pre) {
            if (isset(self::BREAKPOINTS[$pre])) {
                if (isset($conds['bp'])) {
                    return null;
                }
                $conds['bp'] = $pre;
            } elseif ($pre === 'dark' || in_array($pre, self::STATES, true)) {
                $conds[$pre] = true;
            } else {
                return null;
            }
        }
        $d = self::utilityDecls($base, $tokens);
        return $d === null ? null : [$conds, $d];
    }

    private static function color(string $name, array $tokens): ?string
    {
        foreach ([$name, str_replace('-', '_', $name)] as $n) {
            if ($n !== 'background' && self::isColor($n, $tokens) && $n[0] !== '#') {
                return $n;
            }
        }
        return null;
    }

    private static function utilityDecls(string $u, array $tokens): ?array
    {
        switch ($u) {
            case 'hidden': return ['hidden' => true];
            case 'flex': case 'block': case 'visible': return ['hidden' => false];
            case 'flex-row': return ['direction' => 'row'];
            case 'flex-col': return ['direction' => 'column'];
            case 'grow': return ['grow' => true];
            case 'grow-0': return ['grow' => false];
            case 'border': return ['border' => true];
            case 'text-left': case 'text-start': return ['text_align' => 'start'];
            case 'text-center': return ['text_align' => 'center'];
            case 'text-right': case 'text-end': return ['text_align' => 'end'];
            case 'uppercase': return ['upper' => true];
            case 'line-through': return ['strike' => true];
        }
        if (preg_match('/^(-?)(p|px|py|pt|pr|pb|pl|m|mx|my|mt|mr|mb|ml|gap|w|h|min-w|max-w|min-h|max-h)-(\d+(?:\.5)?)$/', $u, $m)) {
            $neg = $m[1] === '-';
            if ($neg && $m[2][0] !== 'm') {
                return null; // only margins can be negative
            }
            $v = (float)$m[3] * self::UNIT;
            $v = $neg ? -$v : $v;
            $v = $v == (int)$v ? (int)$v : $v;
            $out = [];
            foreach (self::SPACING[$m[2]] as $prop) {
                $out[$prop] = $v;
            }
            return $out;
        }
        if (preg_match('/^rounded(?:-(\w+))?$/', $u, $m)) {
            $k = $m[1] ?? '';
            return isset(self::RADII[$k]) ? ['radius' => self::RADII[$k]] : null;
        }
        if (preg_match('/^shadow(?:-(\w+))?$/', $u, $m)) {
            $k = $m[1] ?? '';
            return isset(self::SHADOWS[$k]) ? ['shadow' => self::SHADOWS[$k]] : null;
        }
        if (preg_match('/^border-(\d+)$/', $u, $m)) {
            return (int)$m[1] === 0 ? ['border' => false] : ['border' => true, 'border_width' => (int)$m[1]];
        }
        if (preg_match('/^opacity-(\d+)$/', $u, $m)) {
            return (int)$m[1] <= 100 ? ['opacity' => (int)$m[1] / 100] : null;
        }
        if (preg_match('/^font-(\w+)$/', $u, $m)) {
            return isset(self::WEIGHTS[$m[1]]) ? ['font_weight' => $m[1]] : null;
        }
        if (preg_match('/^leading-(\w+)$/', $u, $m)) {
            return isset(self::LEADING[$m[1]]) ? ['line_height' => self::LEADING[$m[1]]] : null;
        }
        if (preg_match('/^tracking-(\w+)$/', $u, $m)) {
            return isset(self::TRACKING[$m[1]]) ? ['letter_spacing' => self::TRACKING[$m[1]]] : null;
        }
        if (preg_match('/^items-(start|center|end|stretch)$/', $u, $m)) {
            return ['align' => $m[1]];
        }
        if (preg_match('/^justify-(start|center|end|between)$/', $u, $m)) {
            return ['justify' => $m[1]];
        }
        if (preg_match('/^text-([\w-]+)$/', $u, $m)) {
            if (isset(self::TEXT_SIZES[$m[1]])) {
                return ['size' => self::TEXT_SIZES[$m[1]]];
            }
            $c = self::color($m[1], $tokens);
            return $c !== null ? ['color' => $c] : null;
        }
        if (preg_match('/^(bg|border)-([\w-]+)$/', $u, $m)) {
            $c = self::color($m[2], $tokens);
            if ($c === null) {
                return null;
            }
            return $m[1] === 'bg' ? ['bg' => $c] : ['border' => true, 'border_color' => $c];
        }
        return null;
    }
}
