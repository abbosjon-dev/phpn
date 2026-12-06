<?php

declare(strict_types=1);

namespace Phpn\Dialect;

use Phpn\CompileError;
use Phpn\View\StyleRules;

require_once dirname(__DIR__, 2) . '/lib/StyleRules.php';

/**
 * Stylesheets of a UI project, checked and compiled at build time: styles.php and styles/*.php each return an array
 * of selector => declarations. The result is emitted into the bootstrap as one Phpn\View\Style::load() call.
 *
 *   return [
 *       '@tokens' => ['brand' => '#7C3AED', 'brand_soft' => ['#F3E8FF', '#2E1065']],   // custom colors: light, dark
 *       'card.task' => ['pad' => 16, 'radius' => 14, ':hover' => ['bg' => 'primary_soft'], '@md' => ['pad' => 24]],
 *       'row.toolbar > button' => ['small' => true],
 *       '.danger, .error' => ['color' => 'danger'],
 *   ];
 *
 * Selectors: tag, .class, tag.class.other, :state on the last part, "a > b" (child), "a b" (descendant), "a, b".
 * Variant keys inside declarations: :hover :pressed :focus :disabled :selected :checked, @dark, @sm @md @lg
 * (nested once more: '@dark' => [':hover' => [...]]). Errors name the file and line. docs/ui/styles.md.
 */
final class Styles
{
    /** @var array<string, ?array> project root => compiled stylesheet (null: none) */
    private static array $cache = [];

    /** the stylesheet files of a project, in load order */
    public static function files(string $base): array
    {
        $files = is_file("$base/styles.php") ? ["$base/styles.php"] : [];
        $more = glob("$base/styles/*.php") ?: [];
        sort($more);
        return array_merge($files, $more);
    }

    public static function reset(): void
    {
        self::$cache = [];
    }

    /** bootstrap code: Style::load(...) ('' — the project has no stylesheet) */
    public static function bootstrap(string $base): string
    {
        $s = self::compile($base);
        if ($s === null) {
            return '';
        }
        return '\\Phpn\\View\\Style::load(' . var_export($s['rules'], true) . ', ' . var_export($s['tokens'], true) . ");\n";
    }

    /** template tags (type selectors): {card} -> card */
    public static function tags(): array
    {
        $c = new \ReflectionClassConstant(TplCompiler::class, 'WIDGETS');
        $tags = array_keys($c->getValue());
        $tags[] = 'list';
        return $tags;
    }

    /**
     * the compiled stylesheet of a project: ['rules' => list, 'tokens' => name => [light, dark], 'classes' => name => true,
     * 'colors' => custom color names => true]; null when it has none
     */
    public static function compile(string $base): ?array
    {
        $base = rtrim($base, '/');
        $key = $base . '|' . implode('|', array_map(fn ($f) => $f . '@' . @filemtime($f), self::files($base)));
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        $files = self::files($base);
        $colors = self::themeColors($base);
        if (!$files) {
            return self::$cache[$key] = $colors ? ['rules' => [], 'tokens' => [], 'classes' => [], 'colors' => $colors] : null;
        }
        $sheets = [];
        foreach ($files as $f) {
            try {
                $v = (static fn (string $__f) => require $__f)($f);
            } catch (\Throwable $e) {
                throw new CompileError("$f:" . $e->getLine() . ': ' . $e->getMessage());
            }
            if (!is_array($v)) {
                throw new CompileError("$f:1: a stylesheet must return an array: return ['card.task' => ['pad' => 16], ...];");
            }
            $sheets[$f] = $v;
        }
        // custom colors first: the declarations may use them
        $tokens = [];
        foreach ($sheets as $f => $sheet) {
            foreach ((array)($sheet['@tokens'] ?? []) as $name => $val) {
                $line = self::line($f, ['@tokens', (string)$name]);
                if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
                    throw new CompileError("$f:$line: token name must be a lowercase word: " . var_export($name, true));
                }
                if (in_array($name, StyleRules::COLORS, true)) {
                    throw new CompileError("$f:$line: '$name' is a built-in theme color — set it with Theme($name: ...) in main.php");
                }
                $pair = is_array($val) ? array_values($val) : [$val, null];
                if (is_array($val) && isset($val['light'])) {
                    $pair = [$val['light'], $val['dark'] ?? null];
                }
                foreach ($pair as $i => $c) {
                    if (($i === 0 || $c !== null) && !(is_string($c) && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $c)) && !(is_int($c) && $c >= 0)) {
                        throw new CompileError("$f:$line: token '$name': a color '#RRGGBB' (or [light, dark]) expected");
                    }
                }
                $tokens[$name] = [$pair[0], $pair[1] ?? null];
                $colors[$name] = true;
            }
        }
        $tags = array_flip(self::tags());
        $rules = [];
        $classes = [];
        $order = 0;
        foreach ($sheets as $f => $sheet) {
            foreach ($sheet as $selector => $decls) {
                if ($selector === '@tokens') {
                    continue;
                }
                $line = self::line($f, [(string)$selector]);
                if (!is_string($selector)) {
                    throw new CompileError("$f:$line: a selector (string) expected as the key, got " . var_export($selector, true));
                }
                if (!is_array($decls)) {
                    throw new CompileError("$f:$line: '$selector': an array of declarations expected");
                }
                foreach (array_map('trim', explode(',', $selector)) as $one) {
                    [$sel, $states] = self::selector($one, $tags, "$f:$line");
                    foreach ($sel as [, $cls]) {
                        foreach ($cls as $c) {
                            $classes[$c] = true;
                        }
                    }
                    foreach (self::blocks($decls, $states, $f, [(string)$selector], $colors, 0) as [$conds, $d]) {
                        $spec = 0;
                        foreach ($sel as [$t, $cls]) {
                            $spec += ($t !== '' ? 1 : 0) + 10 * count($cls);
                        }
                        $nstate = count(array_diff_key($conds, ['bp' => 1, 'dark' => 1]));
                        $spec += 10 * $nstate;
                        $bpRank = isset($conds['bp']) ? array_search($conds['bp'], array_keys(StyleRules::BREAKPOINTS), true) + 1 : 0;
                        $rank = (($spec * 16 + count($conds)) * 4 + $bpRank) * 100000 + $order++;
                        $rules[] = [$sel, $conds, $d, $rank];
                    }
                }
            }
        }
        return self::$cache[$key] = ['rules' => $rules, 'tokens' => $tokens, 'classes' => $classes, 'colors' => $colors];
    }

    /**
     * "row.toolbar > button:hover" -> [[[tag, classes, combinator before it]...], states]
     * @return array{0: list<array{0: string, 1: list<string>, 2: string}>, 1: array<string, true>}
     */
    private static function selector(string $s, array $tags, string $where): array
    {
        if ($s === '') {
            throw new CompileError("$where: empty selector");
        }
        $parts = preg_split('/\s*(>)\s*|\s+/', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $out = [];
        $comb = '';
        $states = [];
        $n = count($parts);
        foreach ($parts as $i => $part) {
            if ($part === '>') {
                if ($comb !== '' || !$out) {
                    throw new CompileError("$where: '$s': misplaced '>'");
                }
                $comb = '>';
                continue;
            }
            if (!preg_match('/^([a-z_]+)?((?:\.[A-Za-z_][\w-]*)*)((?::[a-z]+)*)$/', $part, $m) || ($m[1] ?? '') . ($m[2] ?? '') === '') {
                throw new CompileError("$where: invalid selector '$s' — write tag, .class, tag.class, a > b, a b or tag:hover");
            }
            $tag = $m[1] ?? '';
            if ($tag === 'col') {
                $tag = 'column';
            }
            if ($tag !== '' && !isset($tags[$tag])) {
                throw new CompileError("$where: unknown widget '$tag' in selector '$s'" . StyleRules::didYouMean($tag, array_keys($tags)));
            }
            $cls = ($m[2] ?? '') === '' ? [] : explode('.', substr($m[2], 1));
            if (($m[3] ?? '') !== '') {
                if ($i !== $n - 1) {
                    throw new CompileError("$where: '$s': a state (:hover ...) only goes on the last part of a selector");
                }
                foreach (explode(':', substr($m[3], 1)) as $st) {
                    if (!in_array($st, StyleRules::STATES, true)) {
                        throw new CompileError("$where: unknown state ':$st' in '$s' (states: :" . implode(', :', StyleRules::STATES) . ')');
                    }
                    $states[$st] = true;
                }
            }
            $out[] = [$tag, $cls, $out ? ($comb === '>' ? '>' : ' ') : ''];
            $comb = '';
        }
        if ($comb !== '') {
            throw new CompileError("$where: '$s' ends with '>'");
        }
        return [$out, $states];
    }

    /**
     * declarations with their variants -> [[conditions, declarations], ...] (the plain block first)
     * @param array<string, true> $conds conditions so far
     */
    private static function blocks(array $decls, array $conds, string $f, array $path, array $colors, int $depth): array
    {
        $plain = [];
        $out = [];
        foreach ($decls as $k => $v) {
            $k = (string)$k;
            $p = array_merge($path, [$k]);
            if ($k !== '' && ($k[0] === ':' || $k[0] === '@')) {
                $line = self::line($f, $p);
                if ($depth >= 2) {
                    throw new CompileError("$f:$line: '$k': variants nest at most two levels deep");
                }
                if (!is_array($v)) {
                    throw new CompileError("$f:$line: '$k': an array of declarations expected");
                }
                $c = $conds;
                $name = substr($k, 1);
                if ($k[0] === ':') {
                    if (!in_array($name, StyleRules::STATES, true)) {
                        throw new CompileError("$f:$line: unknown state '$k' (states: :" . implode(', :', StyleRules::STATES) . ')');
                    }
                    $c[$name] = true;
                } elseif ($name === 'dark') {
                    $c['dark'] = true;
                } elseif (isset(StyleRules::BREAKPOINTS[$name])) {
                    if (isset($c['bp'])) {
                        throw new CompileError("$f:$line: '$k' inside '@{$c['bp']}': one breakpoint per rule");
                    }
                    $c['bp'] = $name;
                } else {
                    throw new CompileError("$f:$line: unknown variant '$k' (use :hover, :pressed, :focus, :disabled, :selected, :checked, @dark, @"
                        . implode(', @', array_keys(StyleRules::BREAKPOINTS)) . ')');
                }
                foreach (self::blocks($v, $c, $f, $p, $colors, $depth + 1) as $b) {
                    $out[] = $b;
                }
                continue;
            }
            if (in_array($k, ['click', 'tap', 'bind', 'value', 'text', 'change', 'class', 'key', 'label'], true)) {
                throw new CompileError("$f:" . self::line($f, $p) . ": '$k' is content or behaviour, not style — set it in the template");
            }
            if ($k === 'font') {
                throw new CompileError("$f:" . self::line($f, $p) . ": 'font': the renderer has one font family (PHPN_UI_FONT) — use font_weight, size, letter_spacing");
            }
            $err = StyleRules::check($k, $v, $colors);
            if ($err !== null) {
                throw new CompileError("$f:" . self::line($f, $p) . ": $err");
            }
            $plain[$k] = $v;
        }
        return $plain ? array_merge([[$conds, $plain]], $out) : $out;
    }

    /** the line of the last key of $path in file $f (keys searched in order as string literals) */
    public static function line(string $f, array $path): int
    {
        static $toks = [];
        $toks[$f] ??= array_values(array_filter(token_get_all((string)@file_get_contents($f)), fn ($t) => is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING));
        $i = 0;
        $line = 1;
        $list = $toks[$f];
        foreach ($path as $key) {
            for (; $i < count($list); $i++) {
                $s = $list[$i][1];
                if (strlen($s) >= 2 && stripcslashes(substr($s, 1, -1)) === $key) {
                    $line = $list[$i][2];
                    $i++;
                    break;
                }
            }
        }
        return $line;
    }

    /** custom colors given to Theme(...) / ->with(...) in main.php: Theme(brand: '#0EA5E9') */
    private static function themeColors(string $base): array
    {
        $out = [];
        foreach (["$base/main.php"] as $f) {
            if (!is_file($f)) {
                continue;
            }
            $src = (string)file_get_contents($f);
            if (preg_match_all('/\b(?:Theme|ThemeData|with)\s*\(([^()]*)\)/', $src, $m)) {
                foreach ($m[1] as $args) {
                    preg_match_all('/\b([a-z][a-z0-9_]*)\s*:(?!:)/', $args, $n);
                    foreach ($n[1] as $name) {
                        if (!in_array($name, ['radius', 'font', 'background'], true) && !in_array($name, StyleRules::COLORS, true)) {
                            $out[$name] = true;
                        }
                    }
                }
            }
        }
        return $out;
    }

    /**
     * checks the class names of a template attribute (class="a b"); null when all are known, else the message.
     * Known: classes of the stylesheet and utility classes.
     */
    public static function checkClasses(string $base, string $list): ?string
    {
        $s = self::compile($base);
        foreach (preg_split('/\s+/', trim($list), -1, PREG_SPLIT_NO_EMPTY) as $c) {
            if (isset($s['classes'][$c]) || StyleRules::utility($c, $s['colors'] ?? []) !== null) {
                continue;
            }
            $where = $s !== null && self::files($base) ? 'not in ' . implode(', ', array_map('basename', self::files($base))) : 'the project has no styles.php';
            return "unknown class '$c' ($where, and not a utility class)" . StyleRules::didYouMean($c, array_keys($s['classes'] ?? []));
        }
        return null;
    }
}
