<?php

declare(strict_types=1);

namespace Phpn\Pkg;

use Phpn\CompileError;

/** The repositories of a project in priority order; the first repository that has a package is canonical for it */
final class Pool
{
    /** @var array<string, list<array>> */
    private array $memo = [];

    /** @param Repository[] $repos */
    public function __construct(public readonly array $repos)
    {
    }

    /** @return list<array> */
    public function versions(string $name, bool $withDev): array
    {
        $key = $name . ($withDev ? '~dev' : '');
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        foreach ($this->repos as $repo) {
            $v = $repo->versions($name, $withDev);
            if ($v === [] && !$withDev && $repo->versions($name, true) !== []) {
                // the repository has the package, only as branches: still canonical
                return $this->memo[$key] = [];
            }
            if ($v !== []) {
                return $this->memo[$key] = $v;
            }
        }
        return $this->memo[$key] = [];
    }
}

/**
 * Dependency resolver: depth-first search with chronological backtracking. Requirements are processed in order;
 * for each package the candidates are tried newest first (the locked version first when there is a lock), and a
 * choice is undone when a later requirement cannot be met. Good enough for application-sized graphs.
 *
 * Platform packages (php, ext-*, lib-*, composer-*) are not resolved; "php" is checked against $platformPhp when it
 * is given (Manager passes config.platform.php, or else the PHP version phpn implements).
 */
final class Solver
{
    public const MAX_STEPS = 200000;

    private int $steps = 0;
    private int $bestDepth = -1;
    private string $error = '';

    /**
     * @param array<string, string> $stabilityFlags package => stability allowed by a root constraint flag
     * @param array<string, string> $preferred package => normalized version to try first (lock)
     * @param array<string, array> $fixed package => the only allowed record (path/git requirements)
     */
    public function __construct(
        private readonly Pool $pool,
        private readonly string $minimumStability = 'stable',
        private readonly bool $preferStable = false,
        private readonly array $stabilityFlags = [],
        private readonly array $preferred = [],
        private readonly array $fixed = [],
        private readonly ?string $platformPhp = null,
        private readonly string $platformPhpSource = 'config.platform.php is',
    ) {
    }

    public static function isPlatform(string $name): bool
    {
        return (bool)preg_match('/^(php(-64bit|-ipv6|-zts|-debug)?|hhvm|ext-.+|lib-.+|composer(-plugin-api|-runtime-api)?)$/i', $name);
    }

    /**
     * @param array<string, string> $requires root requirements: lowercase name => constraint
     * @return array<string, array> package name => chosen version record
     */
    public function solve(array $requires): array
    {
        $queue = [];
        foreach ($requires as $name => $c) {
            $queue[] = [strtolower($name), (string)$c, '__root__'];
        }
        $res = $this->search([], [], $queue, 0);
        if ($res === null) {
            throw new CompileError("could not resolve the dependencies:\n  " . ($this->error ?: 'no solution'));
        }
        ksort($res);
        return $res;
    }

    private function fail(int $depth, string $msg): null
    {
        if ($depth >= $this->bestDepth) {
            $this->bestDepth = $depth;
            $this->error = $msg;
        }
        return null;
    }

    private static function by(string $by): string
    {
        return $by === '__root__' ? 'your phpn.json' : $by;
    }

    /**
     * @param array<string, array> $sel chosen records
     * @param array<string, list<array{string, string}>> $cons constraints seen per package: [constraint, required by]
     * @param list<array{string, string, string}> $queue pending [name, constraint, required by]
     */
    private function search(array $sel, array $cons, array $queue, int $depth): ?array
    {
        if (++$this->steps > self::MAX_STEPS) {
            throw new CompileError('could not resolve the dependencies: the search took too long (' . self::MAX_STEPS . ' steps)'
                . ($this->error !== '' ? "\n  last problem: {$this->error}" : ''));
        }
        while ($queue) {
            [$name, $c, $by] = array_shift($queue);
            if (self::isPlatform($name)) {
                if ($this->platformPhp !== null && strtolower($name) === 'php' && !Semver::satisfies(Semver::normalize($this->platformPhp), $c)) {
                    return $this->fail($depth, self::by($by) . " requires php $c, but {$this->platformPhpSource} {$this->platformPhp}");
                }
                continue;
            }
            try {
                $parsed = Semver::parse($c);
            } catch (CompileError $e) {
                throw new CompileError(self::by($by) . " requires $name: " . $e->getMessage());
            }
            $cons[$name][] = [$c, $by];
            if (isset($sel[$name])) {
                if (!self::recordSatisfies($sel[$name], $parsed)) {
                    $first = $cons[$name][0];
                    return $this->fail($depth, self::by($by) . " requires $name $c, but $name {$sel[$name]['version']} was chosen"
                        . " (" . self::by($first[1]) . " requires $first[0])");
                }
                continue;
            }
            if ($this->providedBy($sel, $name, $parsed) !== null) {
                continue;
            }
            $candidates = $this->candidates($name, $cons[$name]);
            if ($candidates === []) {
                $all = isset($this->fixed[$name]) ? [$this->fixed[$name]] : $this->pool->versions($name, true);
                if ($all === []) {
                    return $this->fail($depth, "package $name (required by " . self::by($by) . ") was not found in any repository");
                }
                $want = implode(', ', array_map(fn ($x) => "$x[0] (" . self::by($x[1]) . ')', $cons[$name]));
                $avail = array_slice(array_map(fn ($r) => $r['version'], self::sortDesc($all)), 0, 8);
                $stab = $this->allowedStability($name);
                return $this->fail($depth, "$name: no version matches $want with minimum stability $stab"
                    . ' — available: ' . implode(', ', $avail) . (count($all) > 8 ? ', …' : ''));
            }
            foreach ($candidates as $r) {
                if (($why = $this->conflicts($sel, $r)) !== null) {
                    $this->fail($depth + 1, $why);
                    continue;
                }
                $sel2 = $sel;
                $sel2[$name] = $r;
                $q2 = $queue;
                foreach ((array)($r['require'] ?? []) as $dn => $dc) {
                    $q2[] = [strtolower((string)$dn), (string)$dc, $name];
                }
                // a package that replaces/provides something already required must satisfy those constraints too
                $res = $this->search($sel2, $cons, $q2, $depth + 1);
                if ($res !== null) {
                    return $res;
                }
            }
            return null;
        }
        return $sel;
    }

    private static function recordSatisfies(array $r, array $parsed): bool
    {
        if (!empty($r['phpn-fixed'])) {
            return true; // path / git requirement: whatever is there
        }
        if (Semver::satisfies($r['version_normalized'], $parsed)) {
            return true;
        }
        // a branch with an alias (dev-main as 1.x-dev) satisfies constraints on the alias
        return isset($r['phpn-alias']) && Semver::satisfies($r['phpn-alias'][1], $parsed);
    }

    /** a chosen package that replaces or provides $name (with a matching version) */
    private function providedBy(array $sel, string $name, array $parsed): ?string
    {
        foreach ($sel as $pn => $r) {
            foreach (['replace', 'provide'] as $k) {
                foreach ((array)($r[$k] ?? []) as $n => $c) {
                    if (strtolower((string)$n) !== $name) {
                        continue;
                    }
                    $c = (string)$c;
                    if ($c === 'self.version') {
                        $c = $r['version'];
                    }
                    try {
                        $ok = $c === '*' || self::constraintsIntersect($c, $parsed);
                    } catch (CompileError) {
                        $ok = true;
                    }
                    if ($ok) {
                        return $pn;
                    }
                }
            }
        }
        return null;
    }

    /** rough intersection test: does the lower bound or an exact version of $c satisfy $parsed */
    private static function constraintsIntersect(string $c, array $parsed): bool
    {
        foreach (Semver::parse($c) as $and) {
            foreach ($and as [$op, $v]) {
                if ($op === '*' || (in_array($op, ['==', '>=', '<='], true) && Semver::satisfies($v, $parsed))) {
                    return true;
                }
            }
        }
        return false;
    }

    private function conflicts(array $sel, array $r): ?string
    {
        foreach ((array)($r['conflict'] ?? []) as $n => $c) {
            $n = strtolower((string)$n);
            if (isset($sel[$n]) && empty($sel[$n]['phpn-fixed']) && Semver::satisfies($sel[$n]['version_normalized'], (string)$c)) {
                return "{$r['name']} {$r['version']} conflicts with $n $c ({$sel[$n]['version']} was chosen)";
            }
        }
        foreach ($sel as $sn => $s) {
            foreach ((array)($s['conflict'] ?? []) as $n => $c) {
                if (strtolower((string)$n) === $r['name'] && Semver::satisfies($r['version_normalized'], (string)$c)) {
                    return "$sn {$s['version']} conflicts with {$r['name']} $c";
                }
            }
        }
        return null;
    }

    public function allowedStability(string $name): string
    {
        $min = $this->minimumStability;
        $flag = $this->stabilityFlags[$name] ?? null;
        if ($flag !== null && Semver::STABILITIES[$flag] > Semver::STABILITIES[$min]) {
            return $flag;
        }
        return $min;
    }

    /** @return list<array> */
    private function candidates(string $name, array $cons): array
    {
        if (isset($this->fixed[$name])) {
            return [$this->fixed[$name]];
        }
        $stab = $this->allowedStability($name);
        $maxRank = Semver::STABILITIES[$stab];
        $parsed = array_map(fn ($x) => Semver::parse($x[0]), $cons);
        $out = [];
        foreach ($this->pool->versions($name, $maxRank >= Semver::STABILITIES['dev'] || self::wantsBranch($cons)) as $r) {
            $rs = Semver::stability($r['version_normalized']);
            if (Semver::STABILITIES[$rs] > $maxRank && empty($r['phpn-any-stability'])
                && !(Semver::isBranch($r['version_normalized']) && self::wantsBranch($cons))) {
                continue;
            }
            if (isset($r['alias-of'])) {
                // a branch alias record: install the branch, remember the alias
                $real = $r;
                $real['phpn-alias'] = [$r['version'], $r['version_normalized']];
                $real['version'] = $r['alias-of'];
                $real['version_normalized'] = Semver::normalize($r['alias-of']);
                unset($real['alias-of']);
                $r = $real;
            }
            $ok = true;
            foreach ($parsed as $p) {
                if (!self::recordSatisfies($r, $p)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $out[] = $r;
            }
        }
        $out = self::sortDesc($out);
        if ($this->preferStable) {
            usort($out, fn ($a, $b) => (Semver::stability($a['version_normalized']) === 'stable' ? 0 : 1)
                <=> (Semver::stability($b['version_normalized']) === 'stable' ? 0 : 1));
        }
        if (isset($this->preferred[$name])) {
            $want = $this->preferred[$name];
            usort($out, fn ($a, $b) => ($a['version_normalized'] === $want ? 0 : 1) <=> ($b['version_normalized'] === $want ? 0 : 1));
        }
        // the same version may appear twice (a branch and its alias): keep the first
        $seen = [];
        return array_values(array_filter($out, function ($r) use (&$seen) {
            $k = $r['version_normalized'] . '|' . ($r['phpn-alias'][1] ?? '');
            return !isset($seen[$k]) && ($seen[$k] = true);
        }));
    }

    private static function wantsBranch(array $cons): bool
    {
        foreach ($cons as [$c]) {
            if (preg_match('/(^|[\s,|])dev-/i', $c)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array> newest first (stable order for equal versions) */
    public static function sortDesc(array $records): array
    {
        usort($records, fn ($a, $b) => Semver::compare($b['version_normalized'], $a['version_normalized']));
        return $records;
    }
}
