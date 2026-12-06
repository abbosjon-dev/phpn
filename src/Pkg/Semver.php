<?php

declare(strict_types=1);

namespace Phpn\Pkg;

use Phpn\CompileError;

/**
 * Composer-compatible versions and constraints.
 *
 * Normalized versions have four numeric parts and an optional stability suffix: "1.2.0.0", "2.0.0.0-beta2",
 * "1.9999999.9999999.9999999-dev" (branch alias "1.x-dev"); branches stay "dev-main".
 * Constraints: exact (1.2.3, =1.2.3), comparisons (>=1.0 <2.0, !=1.5), ranges with comma or space (AND) and
 * || or | (OR), caret (^1.2), tilde (~1.2, ~1.2.3), wildcards (1.2.*, *), hyphen ranges (1.0 - 2.0),
 * branches (dev-main), stability flags (^1.0@beta) and inline aliases (dev-main as 1.0.x-dev, the alias is ignored).
 */
final class Semver
{
    public const STABILITIES = ['stable' => 0, 'rc' => 5, 'beta' => 10, 'alpha' => 15, 'dev' => 20];

    private const MODIFIER = '[._-]?(?:(stable|beta|b|rc|alpha|a|patch|pl|p)((?:[.-]?\d+)*+)?)?([.-]?dev)?';

    /** "v1.2" -> "1.2.0.0", "1.0.0-RC1" -> "1.0.0.0-RC1", "dev-main" -> "dev-main", "2.x-dev" -> "2.9999999.9999999.9999999-dev" */
    public static function normalize(string $version): string
    {
        $v = trim($version);
        if (preg_match('/^([^,\s]++) ++as ++([^,\s]++)$/', $v, $m)) {
            $v = $m[1];
        }
        $v = preg_replace('/@(?:stable|rc|beta|alpha|dev)$/i', '', $v);
        if (preg_match('/^(?:dev-)?(?:master|trunk|default)$/i', $v)) {
            return 'dev-' . preg_replace('/^dev-/i', '', $v);
        }
        if (stripos($v, 'dev-') === 0) {
            return 'dev-' . substr($v, 4);
        }
        $v = preg_replace('/\+.*$/', '', $v); // build metadata
        if (preg_match('/^v?(\d{1,5})(\.\d++)?(\.\d++)?(\.\d++)?' . self::MODIFIER . '$/i', $v, $m)) {
            $out = $m[1] . (($m[2] ?? '') ?: '.0') . (($m[3] ?? '') ?: '.0') . (($m[4] ?? '') ?: '.0');
            return $out . self::suffix($m, 5);
        }
        if (preg_match('/^v?(\d{4}(?:[.:-]?\d{2}){1,6}(?:[.:-]?\d{1,3}){0,2})' . self::MODIFIER . '$/i', $v, $m)) {
            return preg_replace('/\D/', '.', $m[1]) . self::suffix($m, 2);
        }
        // branch alias: 1.x-dev / 1.2.x-dev
        if (preg_match('/^v?(\d++)(\.(?:\d++|[xX*]))?(\.(?:\d++|[xX*]))?(\.(?:\d++|[xX*]))?[.-]?dev$/i', $v, $m)) {
            $parts = [];
            for ($i = 1; $i <= 4; $i++) {
                $p = ltrim($m[$i] ?? '', '.');
                $parts[] = $p === '' || in_array($p, ['x', 'X', '*'], true) ? '9999999' : $p;
            }
            return implode('.', $parts) . '-dev';
        }
        throw new CompileError("invalid version string \"$version\"");
    }

    private static function suffix(array $m, int $i): string
    {
        if (empty($m[$i]) && empty($m[$i + 2])) {
            return '';
        }
        $out = '';
        if (!empty($m[$i])) {
            if ($m[$i] === 'stable' || strtolower($m[$i]) === 'stable') {
                return '';
            }
            $mod = match (strtolower($m[$i])) {
                'a', 'alpha' => 'alpha', 'b', 'beta' => 'beta', 'rc' => 'RC', default => 'patch',
            };
            $out .= '-' . $mod . (!empty($m[$i + 1]) ? ltrim($m[$i + 1], '.-') : '');
        }
        if (!empty($m[$i + 2])) {
            $out .= '-dev';
        }
        return $out;
    }

    public static function isBranch(string $normalized): bool
    {
        return str_starts_with($normalized, 'dev-');
    }

    /** stable, RC, beta, alpha or dev */
    public static function stability(string $version): string
    {
        $v = strtolower(preg_replace('/#.+$/', '', $version));
        if (str_starts_with($v, 'dev-') || str_ends_with($v, '-dev')) {
            return 'dev';
        }
        if (preg_match('/' . self::MODIFIER . '$/i', $v, $m)) {
            if (!empty($m[3])) {
                return 'dev';
            }
            return match ($m[1] ?? '') {
                'beta', 'b' => 'beta', 'alpha', 'a' => 'alpha', 'rc' => 'rc', default => 'stable',
            };
        }
        return 'stable';
    }

    /** -1, 0, 1 for normalized versions; branches are equal only to themselves and sort below every numbered version */
    public static function compare(string $a, string $b): int
    {
        if ($a === $b) {
            return 0;
        }
        $ba = self::isBranch($a);
        $bb = self::isBranch($b);
        if ($ba || $bb) {
            return $ba && $bb ? strcmp($a, $b) <=> 0 : ($ba ? -1 : 1);
        }
        [$na, $sa] = self::split($a);
        [$nb, $sb] = self::split($b);
        $n = max(count($na), count($nb));
        for ($i = 0; $i < $n; $i++) {
            $c = ((int)($na[$i] ?? 0)) <=> ((int)($nb[$i] ?? 0));
            if ($c !== 0) {
                return $c;
            }
        }
        return $sa <=> $sb;
    }

    /** @return array{0: string[], 1: array{int, int, int}} numeric parts and a sortable suffix rank */
    private static function split(string $v): array
    {
        $pos = strpos($v, '-');
        $num = $pos === false ? $v : substr($v, 0, $pos);
        $suf = $pos === false ? '' : strtolower(substr($v, $pos + 1));
        // dev < alpha < beta < RC < (release) < patch; "-beta2-dev" sorts just below "-beta2"
        $rank = [5, 0, 1];
        if ($suf !== '') {
            $dev = str_ends_with($suf, 'dev');
            $suf = preg_replace('/-?dev$/', '', $suf);
            if (preg_match('/^(alpha|beta|rc|patch)(\d*)/', $suf, $m)) {
                $rank = [['alpha' => 2, 'beta' => 3, 'rc' => 4, 'patch' => 6][$m[1]], (int)$m[2], $dev ? 0 : 1];
            } elseif ($dev) {
                $rank = [1, 0, 0];
            }
        }
        return [explode('.', $num), $rank];
    }

    /* ======================= constraints ======================= */

    /**
     * Parsed constraint: OR-list of AND-lists of [operator, normalized version]; operator '*' matches anything.
     * @return list<list<array{string, string}>>
     */
    public static function parse(string $constraint): array
    {
        $c = trim($constraint);
        if (preg_match('/^([^,\s|]++) ++as ++[^,\s|]++$/', $c, $m)) {
            $c = $m[1];
        }
        $or = [];
        foreach (preg_split('/\s*\|\|?\s*/', $c) as $alt) {
            $alt = trim($alt);
            if ($alt === '') {
                throw new CompileError("invalid constraint \"$constraint\"");
            }
            // hyphen range
            if (preg_match('/^(\S+)\s+-\s+(\S+)$/', $alt, $m)) {
                $or[] = array_merge(self::atom('>=' . $m[1], $constraint), self::hyphenUpper($m[2]));
                continue;
            }
            $and = [];
            $alt = preg_replace('/(<>|>=|<=|!=|==|>|<|=|\^|~>?)\s+/', '$1', $alt);
            foreach (preg_split('/\s*,\s*|\s+/', $alt) as $part) {
                $part = trim($part, " \t,");
                if ($part !== '') {
                    $and = array_merge($and, self::atom($part, $constraint));
                }
            }
            $or[] = $and;
        }
        return $or;
    }

    private static function hyphenUpper(string $v): array
    {
        $parts = explode('.', preg_replace('/^v/', '', $v));
        if (count($parts) >= 3 || preg_match('/[a-z]/i', $v)) {
            return [['<=', self::normalize($v)]];
        }
        $parts[count($parts) - 1]++;
        return [['<', self::normalize(implode('.', $parts)) . '-dev']];
    }

    /** @return list<array{string, string}> */
    private static function atom(string $c, string $whole): array
    {
        $c = preg_replace('/@(?:stable|rc|beta|alpha|dev)$/i', '', trim($c));
        if ($c === '' || $c === '*' || preg_match('/^v?[xX*](\.[xX*])*$/', $c)) {
            return [['*', '']];
        }
        if (stripos($c, 'dev-') === 0) {
            return [['==', self::normalize($c)]];
        }
        try {
            if (preg_match('/^\^v?(\d++)(?:\.(\d++))?(?:\.(\d++))?(?:\.(\d++))?(' . self::MODIFIER . ')?$/i', $c, $m)) {
                $low = self::normalize(substr($c, 1));
                $nums = [(int)$m[1], (int)($m[2] ?? 0), (int)($m[3] ?? 0)];
                $given = count(array_filter([$m[1], $m[2] ?? '', $m[3] ?? ''], fn ($x) => $x !== ''));
                if ($nums[0] !== 0 || $given === 1) {
                    $high = ($nums[0] + 1) . '.0.0.0';
                } elseif ($nums[1] !== 0 || $given === 2) {
                    $high = '0.' . ($nums[1] + 1) . '.0.0';
                } else {
                    $high = '0.0.' . ($nums[2] + 1) . '.0';
                }
                return [['>=', self::withDev($low, $m[5] ?? '')], ['<', $high . '-dev']];
            }
            if (preg_match('/^~>?v?(\d++)(?:\.(\d++))?(?:\.(\d++))?(?:\.(\d++))?(' . self::MODIFIER . ')?$/i', $c, $m)) {
                $low = self::normalize(preg_replace('/^~>?/', '', $c));
                $parts = array_values(array_filter([$m[1], $m[2] ?? '', $m[3] ?? '', $m[4] ?? ''], fn ($x) => $x !== ''));
                $n = count($parts);
                if ($n === 1) {
                    $high = ($parts[0] + 1) . '.0.0.0';
                } else {
                    $up = array_slice($parts, 0, $n - 1);
                    $up[$n - 2]++;
                    $high = implode('.', array_pad($up, 4, '0'));
                }
                return [['>=', self::withDev($low, $m[5] ?? '')], ['<', $high . '-dev']];
            }
            if (preg_match('/^v?(\d++)(?:\.(\d++))?(?:\.(\d++))?\.[xX*]$/', $c, $m)) {
                $parts = array_values(array_filter([$m[1], $m[2] ?? '', $m[3] ?? ''], fn ($x) => $x !== ''));
                $low = implode('.', array_pad($parts, 4, '0')) . '-dev';
                $parts[count($parts) - 1]++;
                return [['>=', $low], ['<', implode('.', array_pad($parts, 4, '0')) . '-dev']];
            }
            if (preg_match('/^(<>|!=|>=?|<=?|==?)?\s*(.+)$/', $c, $m)) {
                $op = match ($m[1]) { '' , '=' => '==', '<>' => '!=', default => $m[1] };
                $v = self::normalize($m[2]);
                if (($op === '>=' || $op === '<') && !self::isBranch($v) && !str_contains($v, '-')) {
                    $v .= '-dev'; // >=1.0 includes 1.0 pre-releases, <2.0 excludes 2.0 pre-releases (as Composer)
                }
                return [[$op, $v]];
            }
        } catch (CompileError) {
        }
        throw new CompileError("invalid constraint \"$whole\"");
    }

    private static function withDev(string $low, string $modifier): string
    {
        return $modifier === '' && !str_contains($low, '-') ? $low . '-dev' : $low;
    }

    /** Whether normalized version $v satisfies $constraint (string or parsed) */
    public static function satisfies(string $v, string|array $constraint): bool
    {
        $parsed = is_string($constraint) ? self::parse($constraint) : $constraint;
        foreach ($parsed as $and) {
            $ok = true;
            foreach ($and as [$op, $want]) {
                if (!self::test($v, $op, $want)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    private static function test(string $v, string $op, string $want): bool
    {
        if ($op === '*') {
            return true;
        }
        if (self::isBranch($v) || self::isBranch($want)) {
            // branches only match themselves (or != another version)
            return match ($op) { '==' => $v === $want, '!=' => $v !== $want, default => false };
        }
        $c = self::compare($v, $want);
        return match ($op) {
            '==' => $c === 0, '!=' => $c !== 0, '>' => $c > 0, '>=' => $c >= 0, '<' => $c < 0, '<=' => $c <= 0,
        };
    }

    /** Explicit stability flag in a constraint ("^1.0@beta" -> beta, "dev-main" -> dev, "1.0.0-RC1" -> rc), or null */
    public static function constraintStability(string $constraint): ?string
    {
        if (preg_match('/@(stable|rc|beta|alpha|dev)\b/i', $constraint, $m)) {
            return strtolower($m[1]);
        }
        if (preg_match('/(^|[\s,|])dev-/i', $constraint) || preg_match('/-dev\b/i', $constraint)) {
            return 'dev';
        }
        foreach (['alpha', 'beta', 'rc'] as $s) {
            if (preg_match('/\d[._-]?' . $s . '\d*/i', $constraint)) {
                return $s === 'rc' ? 'rc' : $s;
            }
        }
        return null;
    }

    /** Default constraint written by `phpn add` for a chosen version: 1.2.3 -> ^1.2, 0.12.3 -> ^0.12, dev-main -> dev-main */
    public static function defaultConstraint(string $pretty, string $normalized): string
    {
        if (self::isBranch($normalized)) {
            return $pretty;
        }
        $p = explode('.', explode('-', $normalized)[0]);
        $stab = self::stability($normalized);
        $base = $p[0] === '0' ? "^0.$p[1]" : "^$p[0].$p[1]";
        if ($stab !== 'stable') {
            // keep the pre-release as the lower bound: ^2.0@beta would also allow older betas
            return '^' . ltrim(preg_replace('/^v/', '', $pretty), '^');
        }
        return $base;
    }
}
