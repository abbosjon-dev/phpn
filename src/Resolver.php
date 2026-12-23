<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Ast as A;

/**
 * Expands include/require at compile time: the file's code is inlined at the call site.
 * This way the whole program becomes a single native binary.
 */
final class IncludeExpander
{
    /** @var string[] file index => full path */
    public array $files = [];
    /** @var array<string, A\Stmt[]> */
    private array $cache = [];
    /** @var array<string, int> */
    private array $onceIds = [];

    /** files where an include whose path is not known at compile time throws Error at run time instead (package code) */
    public ?\Closure $lenient = null;

    /** @var array<array{0: string, 1: int}> eval() calls whose code is not known at compile time: [file, line] */
    public array $dynEvals = [];

    public function __construct(private readonly \Closure $parse)
    {
    }

    public function fileIndex(string $path): int
    {
        $i = array_search($path, $this->files, true);
        if ($i === false) {
            $this->files[] = $path;
            $i = count($this->files) - 1;
        }
        return $i;
    }

    /** Read a file, resolve names and expand includes */
    public function load(string $path, array $stack = []): array
    {
        $real = realpath($path) ?: $path;
        if (isset($this->cache[$real])) {
            return $this->cache[$real];
        }
        $idx = $this->fileIndex($real);
        $stmts = ($this->parse)($path);
        $stmts = (new NameResolver($path))->resolve($stmts);
        self::setFileIdx($stmts, $idx);
        $stack[] = $real;
        $saved = $this->knownVars;
        $this->knownVars = self::knownVars($stmts);
        try {
            $stmts = $this->expand($stmts, dirname($real), $path, $stack);
        } finally {
            $this->knownVars = $saved;
        }
        return $this->cache[$real] = $stmts;
    }

    /** @var array<string, A\Expr> variables of the file's top-level code assigned once (see knownVars()) */
    private array $knownVars = [];

    /**
     * The variables the top-level code of a file assigns exactly once, with a plain `=`, to an expression evalPath()
     * can compute (`$dir = __DIR__;`). A dynamic include whose path uses one (`require $dir . '/lib.inc'`) compiles
     * in the files of that directory: the value only guides which files are built in, the include still uses the value
     * the variable has at run time.
     * @return array<string, A\Expr>
     */
    private static function knownVars(array $stmts): array
    {
        $assigns = [];
        $walk = function (mixed $n) use (&$walk, &$assigns): void {
            if (is_array($n)) {
                array_map($walk, $n);
                return;
            }
            if (!$n instanceof A\Node || $n instanceof A\FunctionDecl || $n instanceof A\ClassDecl
                || $n instanceof A\Closure) {
                return;
            }
            if (($n instanceof A\Assign || $n instanceof A\AssignRef) && $n->target instanceof A\Variable) {
                $assigns[$n->target->name][] = $n instanceof A\Assign && $n->op === null ? $n->value : null;
            }
            foreach (get_object_vars($n) as $v) {
                if (is_array($v) || $v instanceof A\Node) {
                    $walk($v);
                }
            }
        };
        $walk($stmts);
        $out = [];
        foreach ($assigns as $name => $values) {
            if (count($values) === 1 && $values[0] !== null) {
                $out[$name] = $values[0];
            }
        }
        return $out;
    }

    public static function setFileIdx(mixed $node, int $idx): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                self::setFileIdx($n, $idx);
            }
            return;
        }
        if ($node instanceof A\Node) {
            $node->fileIdx = $idx;
            if ($node->attrList !== null) {
                self::setFileIdx($node->attrList->groups, $idx);
            }
            foreach (get_object_vars($node) as $k => $v) {
                if (is_array($v) || $v instanceof A\Node) {
                    self::setFileIdx($v, $idx);
                }
            }
        }
    }

    private function expand(mixed $node, string $dir, string $file, array $stack): mixed
    {
        if (is_array($node)) {
            foreach ($node as $k => $n) {
                $node[$k] = $this->expand($n, $dir, $file, $stack);
            }
            return $node;
        }
        if (!$node instanceof A\Node) {
            return $node;
        }
        foreach (get_object_vars($node) as $k => $v) {
            if (is_array($v) || $v instanceof A\Node) {
                $node->$k = $this->expand($v, $dir, $file, $stack);
            }
        }
        if ($node instanceof A\Call && strtolower($node->fallback ?? $node->name) === 'eval' && count($node->args) === 1
            && !$node->args[0]->unpack) {
            return $this->expandEval($node, $file);
        }
        if (!$node instanceof A\Include_) {
            return $node;
        }
        if ($node->path instanceof A\Ternary && $node->path->then !== null) {
            // require $cond ? __DIR__.'/a.php' : __DIR__.'/b.php': the condition decides at compile time when it can
            // (PHP_VERSION_ID, function_exists, ...), otherwise both files are compiled and it picks one at run time
            $branch = function (A\Expr $path) use ($node): A\Include_ {
                $inc = new A\Include_($path, $node->kind);
                $inc->line = $node->line;
                $inc->fileIdx = $node->fileIdx;
                return $inc;
            };
            $known = \Phpn\Packages::foldCondition($node->path->cond);
            if ($known !== null) {
                return $this->expand($branch($known ? $node->path->then : $node->path->else), $dir, $file, $stack);
            }
            $t = new A\Ternary($node->path->cond, $this->expand($branch($node->path->then), $dir, $file, $stack),
                $this->expand($branch($node->path->else), $dir, $file, $stack));
            $t->line = $node->line;
            $t->fileIdx = $node->fileIdx;
            return $t;
        }
        try {
            $rel = $this->evalPath($node->path, $file);
        } catch (CompileError) {
            return $this->dynamicInclude($node, $dir, $file);
        }
        if (preg_match('#(^|/)vendor/autoload\.php$#', $rel)) {
            // Composer's runtime autoloader: phpn resolves package classes at compile time instead (Packages)
            $b = new A\IncludeBlock([], null, $rel, true);
            $b->line = $node->line;
            $b->fileIdx = $node->fileIdx;
            return $b;
        }
        $candidates = $rel !== '' && $rel[0] === '/' ? [$rel] : [$dir . '/' . $rel, getcwd() . '/' . $rel];
        $found = null;
        foreach ($candidates as $c) {
            if (is_file($c)) {
                $found = realpath($c);
                break;
            }
        }
        if ($found === null) {
            $fn = $node->kind;
            throw new CompileError("$fn(): Failed opening '$rel' for inclusion (file not found at compile time)", $file, $node->line);
        }
        $once = str_ends_with($node->kind, '_once');
        $onceId = $this->onceIds[$found] ??= count($this->onceIds) + 1; // (a plain include sets the flag too)
        if (in_array($found, $stack, true)) {
            if (!$once) {
                throw new CompileError("Recursive {$node->kind} of '$rel'", $file, $node->line);
            }
            $b = new A\IncludeBlock([], $onceId, $found, true);
        } else {
            $b = new A\IncludeBlock($this->load($found, $stack), $onceId, $found);
            $b->setsOnceOnly = !$once;
        }
        $b->line = $node->line;
        $b->fileIdx = $node->fileIdx;
        return $b;
    }

    /** @var array<string, true> files a dynamic include may load at run time (real paths), compiled as IncludeUnits */
    public array $dynFiles = [];
    /** @var string[] build notes: dynamic includes in the program's own code that matched no file */
    public array $notes = [];
    /** directories a search never descends into (besides hidden ones) */
    private const SKIP_DIRS = ['vendor', 'node_modules'];

    /** parses PHP source text (set by the Driver; used for eval code) */
    public ?\Closure $parseString = null;

    /** the once-flag number of a file (shared by include_once/require_once sites and the file's IncludeUnit) */
    public function onceId(string $real): int
    {
        return $this->onceIds[$real] ??= count($this->onceIds) + 1;
    }

    /**
     * include/require with a path computed at run time. The files it can load are found at compile time: the path
     * expression becomes a pattern (`__DIR__ . "/lang/$x.php"` → <dir>/lang/*.php, where * may span directories) and
     * the files matching it are compiled in as IncludeUnits; files listed in phpn.json (extra.phpn.include) are added
     * by the Driver. At run time the path is looked up among them.
     */
    private function dynamicInclude(A\Include_ $node, string $dir, string $file): A\Expr
    {
        $parts = $this->pathPattern($node->path);
        $found = $parts !== null ? $this->patternFiles($parts, $dir) : [];
        foreach ($found as $f) {
            $this->dynFiles[$f] = true;
        }
        if ($found === [] && ($this->lenient === null || !($this->lenient)(realpath($file) ?: $file))) {
            $this->notes[] = "$file:{$node->line}: {$node->kind} with a path computed at run time matched no file at build time"
                . ' (list the files in phpn.json "extra": {"phpn": {"include": [...]}})';
        }
        $d = new A\DynInclude($node->path, $node->kind);
        $d->line = $node->line;
        $d->fileIdx = $node->fileIdx;
        return $d;
    }

    /**
     * eval($code): a string known at compile time is compiled in place (like an include of that code, sharing the
     * variables); any other code is looked up at run time among the eval units the build compiled in (DynEval).
     */
    private function expandEval(A\Call $node, string $file): A\Expr
    {
        try {
            $code = $this->evalPath($node->args[0]->value, $file);
        } catch (CompileError) {
            $d = new A\DynEval($node->args[0]->value);
            $this->dynEvals[] = [$file, $node->line];
            $d->line = $node->line;
            $d->fileIdx = $node->fileIdx;
            return $d;
        }
        try {
            $stmts = $this->parseEvalCode($code);
            self::setFileIdx($stmts, $node->fileIdx);
            self::setLine($stmts, $node->line);
            $stmts = $this->expand($stmts, dirname(realpath($file) ?: $file), $file, []);
            $b = new A\IncludeBlock($stmts, null, $file, false, true);
            $b->evalArg = $node->args[0]->value;
        } catch (CompileError $e) {
            // PHP throws ParseError when the eval runs
            // (a CompileError for the modifier checks of PHP's parser)
            $msg = $e->getMessage();
            $cls = str_contains($msg, 'modifier') && !str_starts_with($msg, 'syntax error') ? 'CompileError' : 'ParseError';
            $b = new A\Throw_(new A\New_($cls, [new A\Arg(new A\StrLit($msg))]));
            self::setFileIdx($b, $node->fileIdx);
        }
        $b->line = $node->line;
        $b->fileIdx = $node->fileIdx;
        return $b;
    }

    /** parses PHP code given to eval() (it starts in PHP mode) and resolves its names (the global namespace) */
    public function parseEvalCode(string $code): array
    {
        if ($this->parseString === null) {
            throw new CompileError('eval(): the code cannot be parsed here');
        }
        return (new NameResolver("eval()'d code"))->resolve(($this->parseString)('<?php ' . $code));
    }

    private static function setLine(mixed $node, int $line): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                self::setLine($n, $line);
            }
            return;
        }
        if ($node instanceof A\Node) {
            // eval()'d code counts its own lines; inside the program the line of the eval() call is the useful one
            $node->line = $line;
            foreach (get_object_vars($node) as $v) {
                if (is_array($v) || $v instanceof A\Node) {
                    self::setLine($v, $line);
                }
            }
        }
    }

    /**
     * the include path as a pattern: literal strings, null for a part computed at run time
     * @return ?list<?string> null when nothing is known
     */
    private function pathPattern(A\Expr $e): ?array
    {
        if ($e instanceof A\StrLit) {
            return [$e->value];
        }
        if ($e instanceof A\Variable && isset($this->knownVars[$e->name])) {
            try {
                return [$this->evalPath($this->knownVars[$e->name], '')];
            } catch (CompileError) {
                return null;
            }
        }
        if ($e instanceof A\Binary && $e->op === '.') {
            return array_merge($this->pathPattern($e->left) ?? [null], $this->pathPattern($e->right) ?? [null]);
        }
        if ($e instanceof A\Interp) {
            $out = [];
            foreach ($e->parts as $p) {
                $out = array_merge($out, $this->pathPattern($p) ?? [null]);
            }
            return $out;
        }
        if ($e instanceof A\Call && $e->args && in_array(strtolower($e->fallback ?? $e->name), ['dirname', 'sprintf'], true)) {
            try {
                return [$this->evalPath($e, '')];
            } catch (CompileError) {
            }
            if (strtolower($e->fallback ?? $e->name) === 'sprintf' && $e->args[0]->value instanceof A\StrLit) {
                // sprintf('%s/lang/%s.php', ...): the literal parts of the format
                $out = [];
                foreach (preg_split('/%(?:\d+\$)?[-+ 0\'#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/', $e->args[0]->value->value) as $i => $lit) {
                    if ($i > 0) {
                        $out[] = null;
                    }
                    $out[] = str_replace('%%', '%', $lit);
                }
                return $out;
            }
        }
        return null;
    }

    /**
     * files matching a path pattern: the literal text up to the first unknown part names the directory to search
     * (relative to the including file's directory); an unknown part matches any text, "/" included
     * @param list<?string> $parts
     * @return string[] real paths
     */
    private function patternFiles(array $parts, string $dir): array
    {
        $prefix = '';
        foreach ($parts as $p) {
            if ($p === null) {
                break;
            }
            $prefix .= $p;
        }
        if (!in_array(null, $parts, true)) {
            // the whole path is known (a variable assigned once, see knownVars())
            $path = $prefix !== '' && ($prefix[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $prefix)) ? $prefix : $dir . '/' . $prefix;
            return is_file($path) ? [realpath($path)] : [];
        }
        if (!str_contains($prefix, '/')) {
            return []; // nothing known about the directory
        }
        if ($prefix[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $prefix)) {
            $prefix = $dir . '/' . $prefix;
            $parts = array_merge([$dir . '/'], $parts);
        }
        $base = substr($prefix, 0, (int)strrpos($prefix, '/'));
        $real = realpath($base);
        if ($real === false || !is_dir($real) || substr_count(trim($real, '/'), '/') < 1) {
            return []; // a missing directory, or the file system root
        }
        $re = '';
        foreach ($parts as $p) {
            $re .= $p === null ? '.*' : preg_quote($p, '#');
        }
        $last = end($parts);
        $anyExt = $last === null || !preg_match('/\.\w+$/', $last);
        $out = [];
        foreach (self::walk($real, $base) as [$path, $shown]) {
            if (preg_match("#^$re\$#s", $shown) && (!$anyExt || preg_match('/\.(php|inc|phtml)$/', $path))) {
                $out[] = $path;
            }
        }
        return $out;
    }

    /**
     * files under $dir, recursively (hidden, vendor/ and node_modules/ directories skipped; at most 5000)
     * @return list<array{0: string, 1: string}> [real path, the path with $shownBase in place of $dir]
     */
    public static function walk(string $dir, ?string $shownBase = null, int $depth = 0, int &$count = 0): array
    {
        $entries = $depth > 12 ? false : @scandir($dir);
        if ($entries === false) {
            return [];
        }
        $out = [];
        foreach ($entries as $e) {
            if ($e[0] === '.' || $count >= 5000) {
                continue;
            }
            $path = "$dir/$e";
            $shown = ($shownBase ?? $dir) . "/$e";
            if (is_dir($path)) {
                if (!in_array($e, self::SKIP_DIRS, true)) {
                    array_push($out, ...self::walk($path, $shown, $depth + 1, $count));
                }
            } elseif (is_file($path)) {
                $count++;
                $out[] = [realpath($path) ?: $path, $shown];
            }
        }
        return $out;
    }

    /**
     * files matching an absolute glob: * and ? stay within a directory, a "**" directory spans any depth,
     * {a,b} are alternatives
     * @return string[] real paths
     */
    public static function globFiles(string $pattern): array
    {
        $first = strcspn($pattern, '*?{');
        if ($first === strlen($pattern)) {
            return is_file($pattern) ? [realpath($pattern) ?: $pattern] : [];
        }
        $base = substr($pattern, 0, (int)strrpos(substr($pattern, 0, $first), '/'));
        if (!is_dir($base)) {
            return [];
        }
        $re = '';
        $depth = 0;
        $n = strlen($pattern);
        for ($i = 0; $i < $n; $i++) {
            $c = $pattern[$i];
            if (substr($pattern, $i, 3) === '**/') {
                $re .= '(?:.*/)?';
                $i += 2;
            } elseif ($c === '*') {
                $re .= '[^/]*';
            } elseif ($c === '?') {
                $re .= '[^/]';
            } elseif ($c === '{') {
                $re .= '(?:';
                $depth++;
            } elseif ($c === '}' && $depth > 0) {
                $re .= ')';
                $depth--;
            } elseif ($c === ',' && $depth > 0) {
                $re .= '|';
            } else {
                $re .= preg_quote($c, '#');
            }
        }
        $out = [];
        foreach (self::walk($base) as [$path, $shown]) {
            if (preg_match("#^$re\$#", $shown)) {
                $out[] = $path;
            }
        }
        return $out;
    }

    /** the include path must be computable at compile time */
    private function evalPath(A\Expr $e, string $file): string
    {
        if ($e instanceof A\StrLit) {
            return $e->value;
        }
        if ($e instanceof A\Binary && $e->op === '.') {
            return $this->evalPath($e->left, $file) . $this->evalPath($e->right, $file);
        }
        if ($e instanceof A\Interp) {
            return implode('', array_map(fn ($p) => $this->evalPath($p, $file), $e->parts));
        }
        if ($e instanceof A\Call && in_array(strtolower($e->fallback ?? $e->name), ['dirname', '\\dirname'], true)) {
            $levels = isset($e->args[1]) && $e->args[1]->value instanceof A\IntLit ? $e->args[1]->value->value : 1;
            return dirname($this->evalPath($e->args[0]->value, $file), $levels);
        }
        throw new CompileError('include/require path must be a compile-time constant (string, __DIR__, dirname(), concatenation)', $file, $e->line);
    }
}
