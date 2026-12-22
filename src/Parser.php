<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Ast as A;

/**
 * Pratt parser: builds the AST from tokens.
 * Operator precedence follows the PHP 8 table.
 */
final class Parser
{
    /** infix operators: [precedence, right-associative?] */
    private const BINARY = [
        'or' => [1, false], 'xor' => [2, false], 'and' => [3, false],
        '??' => [7, true],
        '||' => [8, false], '&&' => [9, false],
        '|' => [10, false], '^' => [11, false], '&' => [12, false],
        '==' => [13, false], '!=' => [13, false], '<>' => [13, false], '===' => [13, false], '!==' => [13, false], '<=>' => [13, false],
        '<' => [14, false], '<=' => [14, false], '>' => [14, false], '>=' => [14, false],
        '|>' => [15, false], // pipe (PHP 8.5): between comparison and concatenation
        '.' => [16, false],
        '<<' => [17, false], '>>' => [17, false],
        '+' => [18, false], '-' => [18, false],
        '*' => [19, false], '/' => [19, false], '%' => [19, false],
        // 20: '!' operand, 21: unary - + ~ cast, 22: **
        '**' => [22, true],
    ];
    private const TERNARY_BP = 6;
    private const ASSIGN_RHS_BP = 4;
    private const ASSIGN_OPS = ['=' => null, '+=' => '+', '-=' => '-', '*=' => '*', '/=' => '/', '.=' => '.', '%=' => '%',
        '**=' => '**', '??=' => '??', '&=' => '&', '|=' => '|', '^=' => '^', '<<=' => '<<', '>>=' => '>>'];
    private const CASTS = ['int' => 'int', 'integer' => 'int', 'float' => 'float', 'double' => 'float', 'real' => 'float',
        'string' => 'string', 'binary' => 'string', 'bool' => 'bool', 'boolean' => 'bool', 'array' => 'array', 'object' => 'object'];
    private const RESERVED_NOT_SUPPORTED = ['insteadof'];
    private const MODIFIERS = ['public', 'protected', 'private', 'static', 'abstract', 'final', 'readonly', 'var'];

    /** @var Token[] */
    private array $t;
    private int $p = 0;
    /** declare(strict_types=1) */
    public bool $strictTypes = false;
    /** the last parseArgs() saw `(...)` */
    private bool $fccPending = false;
    /** the last parseArgs() saw a `?` / `...` placeholder among other arguments (partial application, PHP 8.6) */
    private bool $pfaPending = false;
    private int $anonCount = 0;
    /** anonymous classes of all eval()'d code: every eval() parses "line 1" again, so the count goes on across parsers */
    private static int $evalAnonCount = 0;
    /** inside a property hook: the property's name (__PROPERTY__) */
    private ?string $hookProp = null;
    /** a namespace statement was seen (attribute names are then only recognized fully qualified) */
    private bool $inNamespace = false;
    /** name of the class being parsed (messages) and hooks of promoted constructor properties seen in it */
    private string $curClass = '';
    private array $promotedHooks = [];

    private function fcc(A\Expr $call): A\Expr
    {
        if ($this->pfaPending) {
            $this->pfaPending = false;
            return $this->partial($call);
        }
        if (!$this->fccPending) {
            return $call;
        }
        $this->fccPending = false;
        return $this->at(new A\FirstClassCallable($call), $call->line);
    }

    /**
     * Partial function application (PHP 8.6): `f(1, ?, x: ?, ...)` becomes a closure that calls f with the arguments
     * given now (evaluated now) and the ones passed to it later. The values given now are passed through an immediately
     * called closure, so they are evaluated once, when the partial is created:
     *   (function ($b0) { return function ($p1, $x, ...$rest) use ($b0) { return f($b0, $p1, x: $x, ...$rest); }; })(g())
     * The compiler names the closure's parameters after the callee's when it knows the signature (CodeGen).
     */
    private function partial(A\Expr $call): A\Expr
    {
        $line = $call->line;
        $mk = fn (A\Node $n) => $this->at($n, $line);
        $bParams = $bArgs = $uses = $params = $pos = $named = [];
        $variadic = false;
        $bind = function (A\Expr $e) use (&$bParams, &$bArgs, &$uses, $mk): A\Expr {
            if ($e instanceof A\IntLit || $e instanceof A\FloatLit || $e instanceof A\StrLit || $e instanceof A\BoolLit
                || $e instanceof A\NullLit || ($e instanceof A\ClassConstFetch && is_string($e->class))) {
                return $e;
            }
            $n = '__pfa_b' . count($bParams);
            $bParams[] = $mk(new A\Param($n));
            $bArgs[] = $mk(new A\Arg($e));
            $uses[] = $mk(new A\ClosureUse($n));
            return $mk(new A\Variable($n));
        };
        $seenNamed = false;
        foreach ($call->args as $i => $a) {
            if ($a->unpack) {
                $this->error('Cannot combine partial application and unpacking');
            }
            if ($a->value instanceof A\Placeholder && $a->value->variadic) {
                $variadic = true;
                continue;
            }
            if ($a->name === null && $seenNamed) {
                $this->error('Cannot use positional argument after named argument');
            }
            if ($a->value instanceof A\Placeholder) {
                $pn = $a->name ?? '__pfa_p' . $i;
                $params[] = $mk(new A\Param($pn));
                $v = $mk(new A\Variable($pn));
            } else {
                $v = $bind($a->value);
            }
            if ($a->name !== null) {
                $seenNamed = true;
                $named[] = [$a->name, $v];
            } else {
                $pos[] = $mk(new A\Arg($v));
            }
        }
        $args = $pos;
        if ($variadic) {
            $params[] = $mk(new A\Param('__pfa_rest', null, false, true));
            $rest = $mk(new A\Variable('__pfa_rest'));
            if ($named) {
                $items = [];
                foreach ($named as [$n, $v]) {
                    $items[] = $mk(new A\ArrayItem($mk(new A\StrLit($n)), $v));
                }
                $rest = $mk(new A\Call('array_merge', [$mk(new A\Arg($rest)), $mk(new A\Arg($mk(new A\ArrayLit($items))))]));
            }
            $args[] = $mk(new A\Arg($rest, true));
        } else {
            foreach ($named as [$n, $v]) {
                $args[] = $mk(new A\Arg($v, false, $n));
            }
        }
        $static = true;
        $target = clone $call;
        $target->args = $args;
        if ($target instanceof A\CallValue) {
            $target->callee = $bind($target->callee);
        } elseif ($target instanceof A\MethodCall) {
            $static = false;
            if (!($target->obj instanceof A\Variable && $target->obj->name === 'this')) {
                $target->obj = $bind($target->obj);
            }
            if ($target->name instanceof A\Expr) {
                $target->name = $bind($target->name);
            }
        } elseif ($target instanceof A\StaticCall) {
            $static = false;
            if ($target->class instanceof A\Expr) {
                $target->class = $bind($target->class);
            }
        } elseif (!$target instanceof A\Call) {
            $this->error('Cannot create Closure for this expression');
        }
        $inner = $mk(new A\Closure($params, $uses, [$mk(new A\Return_($target))], null, false, $static && !$bParams));
        $inner->pfa = $call;
        if (!$bParams) {
            return $inner;
        }
        $outer = $mk(new A\Closure($bParams, [], [$mk(new A\Return_($inner))], null, false, $static));
        $res = $mk(new A\CallValue($outer, $bArgs));
        $res->pfa = $call;
        return $res;
    }

    /** `$x |> f(...)` (PHP 8.5): a first-class callable or a partial application with one `?` becomes a direct call */
    private function pipe(A\Expr $lhs, A\Expr $rhs, int $line): A\Expr
    {
        if ($rhs instanceof A\FirstClassCallable) {
            $call = clone $rhs->call;
            $call->args = [$this->at(new A\Arg($lhs), $line)];
            return $call;
        }
        $pfa = ($rhs instanceof A\Closure || $rhs instanceof A\CallValue) ? $rhs->pfa : null;
        if ($pfa !== null) {
            $holes = 0;
            $direct = true;
            foreach ($pfa->args as $a) {
                if ($a->value instanceof A\Placeholder) {
                    $holes++;
                    $direct = $direct && !$a->value->variadic;
                }
            }
            if ($holes === 1 && $direct) {
                $call = clone $pfa;
                $call->args = array_map(fn (A\Arg $a) => $a->value instanceof A\Placeholder
                    ? $this->at(new A\Arg($lhs, false, $a->name), $a->line) : $a, $pfa->args);
                return $call;
            }
        }
        return $this->at(new A\CallValue($rhs, [$this->at(new A\Arg($lhs), $line)]), $line);
    }

    /**
     * The attributes phpn acts on (#[\Deprecated], #[\NoDiscard], #[\Override]) written before a declaration's first
     * token: lowercase short name => A\Arg[]
     */
    private function attrsOf(Token $tok): array
    {
        $out = [];
        foreach ($tok->attrs as $src) {
            try {
                $e = (new Parser((new Lexer('<?php [' . $src . '];', $this->file))->tokenize(), $this->file))->parseExpr();
            } catch (CompileError) {
                continue;
            }
            if (!$e instanceof A\ArrayLit) {
                continue;
            }
            foreach ($e->items as $it) {
                $v = $it?->value;
                $name = $v instanceof A\Call ? $v->name : ($v instanceof A\ConstFetch ? $v->name : null);
                if ($name === null || ($this->inNamespace && $name[0] !== '\\')) {
                    continue;
                }
                $short = strtolower(ltrim($name, '\\'));
                if (in_array($short, ['deprecated', 'nodiscard', 'override', 'allowdynamicproperties', 'sensitiveparameter'], true)) {
                    $out[$short] = $v instanceof A\Call ? $v->args : [];
                }
            }
        }
        return $out;
    }

    /**
     * All the attributes written before a declaration's first token, parsed (names are resolved later by the
     * NameResolver), or null when there are none
     */
    private function attrList(Token $tok): ?A\AttrList
    {
        if (!$tok->attrs) {
            return null;
        }
        $groups = [];
        foreach ($tok->attrs as $i => $src) {
            $line = $tok->attrLines[$i] ?? $tok->line;
            try {
                $e = (new Parser((new Lexer('<?php' . str_repeat("\n", max(0, $line - 1)) . ' [' . $src . '];', $this->file))->tokenize(), $this->file))->parseExpr();
            } catch (CompileError) {
                continue;
            }
            if (!$e instanceof A\ArrayLit) {
                continue;
            }
            $group = [];
            foreach ($e->items as $it) {
                $v = $it?->value;
                if ($v instanceof A\Call && is_string($v->name)) {
                    $group[] = $this->at(new A\Attribute($v->name, $v->args), $v->line);
                } elseif ($v instanceof A\ConstFetch) {
                    $group[] = $this->at(new A\Attribute($v->name, []), $v->line);
                }
            }
            if ($group) {
                $groups[] = $group;
            }
        }
        return $groups ? new A\AttrList($groups) : null;
    }

    public function __construct(array $tokens, private readonly string $file)
    {
        $this->t = $tokens;
    }

    /** @return A\Stmt[] */
    public function parseProgram(): array
    {
        $stmts = [];
        while ($this->peek()->type !== 'eof') {
            $stmts[] = $this->parseStatement();
        }
        return $stmts;
    }

    /** For a code fragment inside string interpolation */
    public function parseStandaloneExpr(): A\Expr
    {
        $e = $this->parseExpr();
        if ($this->peek()->type !== 'eof') {
            $this->error('Unexpected ' . $this->peek()->describe() . ' in string interpolation');
        }
        return $e;
    }

    /* ---------------- helpers ---------------- */

    private function peek(int $o = 0): Token
    {
        return $this->t[min($this->p + $o, count($this->t) - 1)];
    }

    private function next(): Token
    {
        $tok = $this->peek();
        if ($tok->type !== 'eof') {
            $this->p++;
        }
        return $tok;
    }

    private function isOp(string $op, int $o = 0): bool
    {
        $tok = $this->peek($o);
        return $tok->type === 'op' && $tok->value === $op;
    }

    private function isKw(string $kw, int $o = 0): bool
    {
        $tok = $this->peek($o);
        return $tok->type === 'ident' && strtolower($tok->value) === $kw;
    }

    private function acceptOp(string $op): bool
    {
        if ($this->isOp($op)) {
            $this->p++;
            return true;
        }
        return false;
    }

    private function acceptKw(string $kw): bool
    {
        if ($this->isKw($kw)) {
            $this->p++;
            return true;
        }
        return false;
    }

    private function expectOp(string $op): Token
    {
        if (!$this->isOp($op)) {
            $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting \"$op\"");
        }
        return $this->next();
    }

    private function expectKw(string $kw): void
    {
        if (!$this->acceptKw($kw)) {
            $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting \"$kw\"");
        }
    }

    private function expectIdent(): string
    {
        $tok = $this->peek();
        if ($tok->type !== 'ident') {
            $this->error("syntax error, unexpected {$tok->describe()}, expecting identifier");
        }
        $this->p++;
        return $tok->value;
    }

    private function expectVar(): string
    {
        $tok = $this->peek();
        if ($tok->type !== 'var') {
            $this->error("syntax error, unexpected {$tok->describe()}, expecting variable");
        }
        $this->p++;
        return $tok->value;
    }

    private function endStatement(): void
    {
        if ($this->acceptOp(';')) {
            return;
        }
        if ($this->peek()->type === 'eof' || $this->peek()->type === 'inline_html') {
            return;
        }
        $this->error("syntax error, unexpected {$this->peek()->describe()}");
    }

    private function error(string $msg, ?Token $tok = null): never
    {
        $t = $tok ?? $this->peek();
        throw new CompileError($msg, $this->file, $t->line, $t->col);
    }

    /** @template T of A\Node @param T $n @return T */
    private function at(A\Node $n, int $line): A\Node
    {
        $n->line = $line;
        return $n;
    }

    /* ---------------- statements ---------------- */

    private function parseStatement(): A\Stmt
    {
        $tok = $this->peek();
        $line = $tok->line;

        if ($tok->type === 'inline_html') {
            $this->p++;
            return $this->at(new A\InlineHtml($tok->value), $line);
        }
        if ($this->isOp('{')) {
            $this->p++;
            $stmts = $this->parseStatementsUntil(['}']);
            $this->expectOp('}');
            return $this->at(new A\Block($stmts), $line);
        }
        if ($this->acceptOp(';')) {
            return $this->at(new A\Nop(), $line);
        }
        if ($this->isOp('(') && $this->isKw('void', 1) && $this->isOp(')', 2)) {
            // (void) $expr; (PHP 8.5): the result is discarded on purpose
            $this->p += 3;
            $st = $this->at(new A\ExprStmt($this->parseExpr()), $line);
            $st->voidCast = true;
            $this->endStatement();
            return $st;
        }

        if ($tok->type === 'ident') {
            $kw = strtolower($tok->value);
            if ($this->isOp(':', 1) && !Token::isKeyword($kw)) {
                // label for goto
                $this->p += 2;
                return $this->at(new A\Label($tok->value), $line);
            }
            switch ($kw) {
                case 'goto':
                    $this->p++;
                    $label = $this->next();
                    if ($label->type !== 'ident' || Token::isKeyword($label->value)) {
                        $this->error("syntax error, unexpected {$label->describe()}, expecting identifier");
                    }
                    $this->endStatement();
                    return $this->at(new A\Goto_($label->value), $line);
                case 'echo':
                    $this->p++;
                    $exprs = [$this->parseExpr()];
                    while ($this->acceptOp(',')) {
                        $exprs[] = $this->parseExpr();
                    }
                    $this->endStatement();
                    return $this->at(new A\Echo_($exprs), $line);
                case 'if':
                    return $this->parseIf();
                case 'while':
                    $this->p++;
                    $cond = $this->parseParenExpr();
                    $body = $this->parseBody('endwhile');
                    return $this->at(new A\While_($cond, $body), $line);
                case 'do':
                    $this->p++;
                    $body = $this->parseBlockOrStatement();
                    $this->expectKw('while');
                    $cond = $this->parseParenExpr();
                    $this->endStatement();
                    return $this->at(new A\DoWhile($body, $cond), $line);
                case 'for':
                    return $this->parseFor();
                case 'foreach':
                    return $this->parseForeach();
                case 'switch':
                    return $this->parseSwitch();
                case 'break':
                case 'continue':
                    $this->p++;
                    $levels = 1;
                    if ($this->peek()->type === 'int') {
                        $levels = $this->next()->value;
                        if ($levels < 1) {
                            $this->error("'$kw' operator accepts only positive integers");
                        }
                    }
                    $this->endStatement();
                    return $this->at($kw === 'break' ? new A\Break_($levels) : new A\Continue_($levels), $line);
                case 'return':
                    $this->p++;
                    $expr = null;
                    if (!$this->isOp(';') && $this->peek()->type !== 'eof') {
                        $expr = $this->parseExpr();
                    }
                    $this->endStatement();
                    return $this->at(new A\Return_($expr), $line);
                case 'function':
                    if ($this->peek(1)->type === 'ident' || ($this->isOp('&', 1) && $this->peek(2)->type === 'ident')) {
                        $fn = $this->parseFunctionDecl();
                        $fn->attrs = $this->attrsOf($tok);
                        $fn->attrList = $this->attrList($tok);
                        return $fn;
                    }
                    break;
                case 'global':
                    $this->p++;
                    $names = [$this->expectVar()];
                    while ($this->acceptOp(',')) {
                        $names[] = $this->expectVar();
                    }
                    $this->endStatement();
                    return $this->at(new A\Global_($names), $line);
                case 'static':
                    if ($this->peek(1)->type === 'var') {
                        $this->p++;
                        $vars = [];
                        do {
                            $name = $this->expectVar();
                            $init = $this->acceptOp('=') ? $this->parseExpr() : null;
                            $vars[] = [$name, $init];
                        } while ($this->acceptOp(','));
                        $this->endStatement();
                        return $this->at(new A\StaticVar($vars), $line);
                    }
                    break;
                case 'unset':
                    $this->p++;
                    $this->expectOp('(');
                    $targets = [];
                    if (!$this->isOp(')')) {
                        do {
                            if ($this->isOp(')')) {
                                break;
                            }
                            $targets[] = $this->parseExpr();
                        } while ($this->acceptOp(','));
                    }
                    $this->expectOp(')');
                    $this->endStatement();
                    return $this->at(new A\Unset_($targets), $line);
                case 'const':
                    $this->p++;
                    $consts = [];
                    do {
                        if ($this->peek()->type === 'ident' && Token::isKeyword($this->peek()->value)) {
                            $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting identifier");
                        }
                        $name = $this->expectIdent();
                        $this->expectOp('=');
                        $consts[] = [$name, $this->parseExpr()];
                    } while ($this->acceptOp(','));
                    $this->endStatement();
                    $cd = $this->at(new A\ConstDecl($consts), $line);
                    $cd->attrs = $this->attrsOf($tok);
                    $cd->attrList = $this->attrList($tok);
                    return $cd;
                case 'abstract':
                case 'final':
                case 'readonly':
                case 'class':
                    if ($kw !== 'class' || $this->peek(1)->type === 'ident') {
                        return $this->parseClass();
                    }
                    break;
                case 'interface':
                case 'trait':
                    return $this->parseClass();
                case 'enum':
                    if ($this->peek(1)->type === 'ident') {
                        return $this->parseClass();
                    }
                    break;
                case '__halt_compiler':
                    if ($this->isOp('(', 1) && $this->isOp(')', 2)) {
                        if ($this->nesting > 0) {
                            $this->error('__HALT_COMPILER() can only be used from the outermost scope');
                        }
                        $this->p += 3;
                        $this->endStatement();
                        return $this->at(new A\Nop(), $line);
                    }
                    break;
                case 'try':
                    return $this->parseTry();
                case 'declare':
                    $this->p++;
                    $this->expectOp('(');
                    while (!$this->isOp(')') && $this->peek()->type !== 'eof') {
                        if ($this->isKw('strict_types') && $this->isOp('=', 1) && $this->peek(2)->type === 'int') {
                            $this->strictTypes = $this->peek(2)->value === 1;
                        }
                        if ($this->isKw('ticks') && $this->isOp('=', 1) && !in_array($this->peek(2)->type, ['int', 'float', 'string'], true)) {
                            $this->error('declare(ticks) value must be a literal');
                        }
                        $this->p++;
                    }
                    $this->expectOp(')');
                    if ($this->isOp('{')) {
                        return $this->at(new A\Block($this->parseBlockOrStatement()), $line);
                    }
                    if ($this->acceptOp(':')) {
                        $stmts = $this->parseStatementsUntil([], ['enddeclare']);
                        $this->expectKw('enddeclare');
                        $this->endStatement();
                        return $this->at(new A\Block($stmts), $line);
                    }
                    $this->endStatement();
                    return $this->at(new A\Nop(), $line);
                case 'namespace':
                    if (!$this->isOp('\\', 1)) {
                        return $this->parseNamespace();
                    }
                    break;
                case 'use':
                    return $this->parseUse();
                default:
                    if (in_array($kw, self::RESERVED_NOT_SUPPORTED, true)) {
                        $this->error("\"$kw\" is not supported yet (planned for a later phase)");
                    }
            }
        }

        $expr = $this->parseExpr();
        $this->endStatement();
        return $this->at(new A\ExprStmt($expr), $line);
    }

    /** statement lists open around the current one (blocks, bodies): __halt_compiler() needs none */
    private int $nesting = 0;

    /** @return A\Stmt[] */
    private function parseStatementsUntil(array $endOps, array $endKws = []): array
    {
        $this->nesting++;
        try {
            return $this->parseStatementList($endOps, $endKws);
        } finally {
            $this->nesting--;
        }
    }

    private function parseStatementList(array $endOps, array $endKws): array
    {
        $stmts = [];
        while (true) {
            $tok = $this->peek();
            if ($tok->type === 'eof') {
                if ($endOps === [] && $endKws === []) {
                    break;
                }
                $this->error('syntax error, unexpected end of file');
            }
            if ($tok->type === 'op' && in_array($tok->value, $endOps, true)) {
                break;
            }
            if ($tok->type === 'ident' && in_array(strtolower($tok->value), $endKws, true)) {
                break;
            }
            $stmts[] = $this->parseStatement();
        }
        return $stmts;
    }

    /** @return A\Stmt[] */
    private function parseBlockOrStatement(): array
    {
        if ($this->acceptOp('{')) {
            $stmts = $this->parseStatementsUntil(['}']);
            $this->expectOp('}');
            return $stmts;
        }
        return [$this->parseStatement()];
    }

    /** Plain body or alternative syntax: `while (...): ... endwhile;` */
    private function parseBody(string $endKw): array
    {
        if ($this->acceptOp(':')) {
            $stmts = $this->parseStatementsUntil([], [$endKw]);
            $this->expectKw($endKw);
            $this->endStatement();
            return $stmts;
        }
        return $this->parseBlockOrStatement();
    }

    private function parseParenExpr(): A\Expr
    {
        $this->expectOp('(');
        $e = $this->parseExpr();
        $this->expectOp(')');
        return $e;
    }

    private function parseIf(): A\Stmt
    {
        $line = $this->next()->line;
        $cond = $this->parseParenExpr();
        if ($this->acceptOp(':')) {
            // alternative syntax
            $then = $this->parseStatementsUntil([], ['elseif', 'else', 'endif']);
            $elseifs = [];
            $else = null;
            while (true) {
                if ($this->acceptKw('elseif')) {
                    $c = $this->parseParenExpr();
                    $this->expectOp(':');
                    $elseifs[] = [$c, $this->parseStatementsUntil([], ['elseif', 'else', 'endif'])];
                } elseif ($this->acceptKw('else')) {
                    $this->expectOp(':');
                    $else = $this->parseStatementsUntil([], ['endif']);
                } else {
                    break;
                }
            }
            $this->expectKw('endif');
            $this->endStatement();
            return $this->at(new A\If_($cond, $then, $elseifs, $else), $line);
        }
        $then = $this->parseBlockOrStatement();
        $elseifs = [];
        $else = null;
        while (true) {
            if ($this->isKw('elseif') || ($this->isKw('else') && $this->isKw('if', 1))) {
                $this->p += $this->isKw('elseif') ? 1 : 2;
                $c = $this->parseParenExpr();
                $elseifs[] = [$c, $this->parseBlockOrStatement()];
            } elseif ($this->acceptKw('else')) {
                $else = $this->parseBlockOrStatement();
                break;
            } else {
                break;
            }
        }
        return $this->at(new A\If_($cond, $then, $elseifs, $else), $line);
    }

    /** @return A\Expr[] */
    private function parseExprList(string $end): array
    {
        $list = [];
        if ($this->isOp($end)) {
            return $list;
        }
        do {
            $list[] = $this->parseExpr();
        } while ($this->acceptOp(','));
        return $list;
    }

    private function parseFor(): A\Stmt
    {
        $line = $this->next()->line;
        $this->expectOp('(');
        $init = $this->parseExprList(';');
        $this->expectOp(';');
        $cond = $this->parseExprList(';');
        $this->expectOp(';');
        $step = $this->parseExprList(')');
        $this->expectOp(')');
        $body = $this->parseBody('endfor');
        return $this->at(new A\For_($init, $cond, $step, $body), $line);
    }

    private function parseForeach(): A\Stmt
    {
        $line = $this->next()->line;
        $this->expectOp('(');
        $subject = $this->parseExpr();
        $this->expectKw('as');
        $byRef = $this->acceptOp('&');
        $first = $this->parseForeachTarget();
        $key = null;
        $value = $first;
        if ($this->acceptOp('=>')) {
            if ($byRef) {
                $this->error('Key element cannot be a reference');
            }
            $key = $first;
            $byRef = $this->acceptOp('&');
            $value = $this->parseForeachTarget();
        }
        $this->expectOp(')');
        $body = $this->parseBody('endforeach');
        return $this->at(new A\Foreach_($subject, $key, $value, $byRef, $body), $line);
    }

    private function parseForeachTarget(): A\Expr
    {
        // Foreach target: variable, index or [list]
        return $this->parseUnary();
    }

    private function parseSwitch(): A\Stmt
    {
        $line = $this->next()->line;
        $subject = $this->parseParenExpr();
        $alt = false;
        if ($this->acceptOp(':')) {
            $alt = true;
        } else {
            $this->expectOp('{');
        }
        $cases = [];
        while (true) {
            if ($alt ? $this->isKw('endswitch') : $this->isOp('}')) {
                break;
            }
            $cline = $this->peek()->line;
            if ($this->acceptKw('case')) {
                $cond = $this->parseExpr();
            } elseif ($this->acceptKw('default')) {
                $cond = null;
            } else {
                $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting \"case\" or \"default\"");
            }
            if (!$this->acceptOp(':')) {
                $this->expectOp(';');
            }
            $body = $this->parseStatementsUntil($alt ? [] : ['}'], ['case', 'default', 'endswitch']);
            $cases[] = $this->at(new A\SwitchCase($cond, $body), $cline);
        }
        if ($alt) {
            $this->expectKw('endswitch');
            $this->endStatement();
        } else {
            $this->expectOp('}');
        }
        return $this->at(new A\Switch_($subject, $cases), $line);
    }

    private function parseFunctionDecl(): A\Stmt
    {
        $line = $this->next()->line;
        $byRef = $this->acceptOp('&');
        if ($this->peek()->type === 'ident' && Token::isKeyword($this->peek()->value) && strtolower($this->peek()->value) !== 'readonly') {
            $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting \"(\"");
        }
        $name = $this->expectIdent();
        $params = $this->parseParams();
        foreach ($params as $p) {
            if ($p->promote) {
                $this->error('Cannot declare promoted property outside a constructor');
            }
        }
        $ret = $this->parseOptionalReturnType();
        $this->expectOp('{');
        $body = $this->parseStatementsUntil(['}']);
        $this->expectOp('}');
        $fn = $this->at(new A\FunctionDecl($name, $params, $body, $byRef), $line);
        $fn->returnType = $ret;
        return $fn;
    }

    /** @return A\Param[] */
    private function parseParams(): array
    {
        $this->expectOp('(');
        $params = [];
        while (!$this->isOp(')')) {
            $line = $this->peek()->line;
            $firstTok = $this->peek();
            $promote = 0;
            $promoteRo = false;
            $promoteFinal = false;
            $setVis = 0;
            while ($this->peek()->type === 'ident') {
                $kw = strtolower($this->peek()->value);
                if (in_array($kw, ['public', 'protected', 'private'], true) && $this->isOp('(', 1) && $this->isKw('set', 2) && $this->isOp(')', 3)) {
                    $this->p += 4; // asymmetric visibility: private(set)
                    $setVis = ['public' => A\Vis::PUBLIC, 'protected' => A\Vis::PROTECTED, 'private' => A\Vis::PRIVATE][$kw];
                    $promote = $promote ?: A\Vis::PUBLIC;
                } elseif ($kw === 'public' || $kw === 'protected' || $kw === 'private') {
                    $this->p++;
                    $promote = ['public' => A\Vis::PUBLIC, 'protected' => A\Vis::PROTECTED, 'private' => A\Vis::PRIVATE][$kw];
                } elseif (($kw === 'static' || $kw === 'abstract') && ($this->peek(1)->type === 'var' || $this->peek(1)->type === 'ident' || $this->isOp('?', 1))) {
                    $this->error("Cannot use the $kw modifier on a parameter");
                } elseif ($kw === 'readonly' || $kw === 'final') {
                    $this->p++;
                    if ($kw === 'readonly') {
                        $promoteRo = true;
                    } else {
                        $promoteFinal = true;
                    }
                    $promote = $promote ?: A\Vis::PUBLIC;
                } else {
                    break;
                }
            }
            $type = $this->parseOptionalType();
            $byRef = $this->acceptOp('&');
            $variadic = $this->acceptOp('...');
            $name = $this->expectVar();
            if ($promote && $variadic) {
                $this->error('Cannot declare variadic promoted property');
            }
            $default = $this->acceptOp('=') ? $this->parseExpr() : null;
            $param = $this->at(new A\Param($name, $default, $byRef, $variadic, $type, $promote, $promoteRo), $line);
            $param->promoteSetVis = $setVis;
            $param->promoteFinal = $promoteFinal;
            $param->sensitive = isset($this->attrsOf($firstTok)['sensitiveparameter']);
            $param->attrList = $this->attrList($firstTok);
            if ($promote && $this->isOp('{')) {
                // hooks on a promoted property (PHP 8.4): methods of the class, collected by parseClass()
                $hooks = $this->parseHooks($this->curClass, $name, $type, $promote, false);
                if ($promoteRo) {
                    $this->error('Hooked properties cannot be readonly');
                }
                $this->applyHooks($param, $hooks, $this->curClass);
                foreach ($hooks as $hm) {
                    $this->promotedHooks[] = $hm;
                }
            }
            $params[] = $param;
            if (!$this->acceptOp(',')) {
                break;
            }
        }
        $this->expectOp(')');
        return $params;
    }

    private function parseOptionalType(): ?string
    {
        $start = $this->p;
        $nullable = $this->acceptOp('?');
        if ($this->peek()->type !== 'ident' && !$this->isOp('(')) {
            $this->p = $start;
            return null;
        }
        $parts = [];
        do {
            if ($this->acceptOp('(')) { // DNF types: (A&B)|null
                while (!$this->acceptOp(')')) {
                    $this->p++;
                }
                $parts[] = 'mixed';
                continue;
            }
            $parts[] = $this->expectIdent();
        } while ($this->acceptOp('|') || ($this->isOp('&') && $this->peek(1)->type === 'ident' && $this->acceptOp('&')));
        return ($nullable ? '?' : '') . implode('|', $parts);
    }

    private function parseOptionalReturnType(): ?string
    {
        if ($this->acceptOp(':')) {
            $t = $this->parseOptionalType();
            if ($t === null) {
                $this->error('syntax error, expecting return type');
            }
            return $t;
        }
        return null;
    }

    /* ---------------- expressions (Pratt) ---------------- */

    public function parseExpr(int $minBp = 0): A\Expr
    {
        $left = $this->parseUnary();

        while (true) {
            $tok = $this->peek();
            $line = $tok->line;
            $op = null;
            if ($tok->type === 'op') {
                $op = $tok->value;
            } elseif ($tok->type === 'ident' && in_array(strtolower($tok->value), ['and', 'or', 'xor'], true)) {
                $op = strtolower($tok->value);
            } elseif ($tok->type === 'ident' && strtolower($tok->value) === 'instanceof') {
                if (20 < $minBp) {
                    break;
                }
                $this->p++;
                $left = $this->at(new A\Instanceof_($left, $this->parseClassRef()), $line);
                continue;
            }
            if ($op === null) {
                break;
            }

            if ($op === '?') {
                if (self::TERNARY_BP < $minBp) {
                    break;
                }
                $this->p++;
                if ($this->acceptOp(':')) {
                    $else = $this->parseExpr(self::TERNARY_BP + 1);
                    $left = $this->at(new A\Ternary($left, null, $else), $line);
                } else {
                    $then = $this->parseExpr(self::ASSIGN_RHS_BP);
                    $this->expectOp(':');
                    $else = $this->parseExpr(self::TERNARY_BP + 1);
                    $left = $this->at(new A\Ternary($left, $then, $else), $line);
                }
                continue;
            }

            if (!isset(self::BINARY[$op])) {
                break;
            }
            [$bp, $rightAssoc] = self::BINARY[$op];
            if ($bp < $minBp) {
                break;
            }
            $this->p++;
            if ($op === '|>') {
                $arrow = $this->isKw('fn') || ($this->isKw('static') && $this->isKw('fn', 1));
                $right = $this->parseExpr($bp + 1);
                if ($arrow) {
                    $this->error('Arrow functions on the right hand side of |> must be parenthesized');
                }
                $left = $this->pipe($left, $right, $line);
                continue;
            }
            $right = $this->parseExpr($rightAssoc ? $bp : $bp + 1);
            $left = $this->at(new A\Binary($op, $left, $right), $line);
        }
        return $left;
    }

    private function parseUnary(): A\Expr
    {
        $tok = $this->peek();
        $line = $tok->line;
        if ($tok->type === 'op') {
            switch ($tok->value) {
                case '!':
                    $this->p++;
                    return $this->at(new A\Unary('!', $this->parseExpr(20)), $line);
                case '-':
                case '+':
                case '~':
                    $this->p++;
                    $operand = $this->parseExpr(21);
                    // fold negative literals right away
                    if ($tok->value === '-' && $operand instanceof A\IntLit) {
                        return $this->at(new A\IntLit(-$operand->value), $line);
                    }
                    if ($tok->value === '-' && $operand instanceof A\FloatLit) {
                        return $this->at(new A\FloatLit(-$operand->value), $line);
                    }
                    return $this->at(new A\Unary($tok->value, $operand), $line);
                case '@':
                    $this->p++;
                    return $this->at(new A\Silence($this->parseExpr(21)), $line);
                case '++':
                case '--':
                    $this->p++;
                    $target = $this->parseUnary();
                    $this->checkLvalue($target, $tok);
                    return $this->at(new A\IncDec($target, $tok->value === '++', true), $line);
                case '&':
                    $this->error('References (&) are not supported yet');
                case '(':
                    $t1 = $this->peek(1);
                    if ($t1->type === 'ident' && isset(self::CASTS[strtolower($t1->value)]) && $this->isOp(')', 2)) {
                        $this->p += 3;
                        return $this->at(new A\Cast(self::CASTS[strtolower($t1->value)], $this->parseExpr(21)), $line);
                    }
                    if ($t1->type === 'ident' && strtolower($t1->value) === 'unset' && $this->isOp(')', 2)) {
                        $this->error('The (unset) cast is no longer supported');
                    }
                    break;
            }
        }
        if ($tok->type === 'ident') {
            $kw = strtolower($tok->value);
            if (in_array($kw, ['include', 'require', 'include_once', 'require_once'], true)) {
                $this->p++;
                return $this->at(new A\Include_($this->parseExpr(self::ASSIGN_RHS_BP), $kw), $line);
            }
            if ($kw === 'print') {
                $this->p++;
                return $this->at(new A\Print_($this->parseExpr(self::ASSIGN_RHS_BP)), $line);
            }
            if ($kw === 'new') {
                $this->p++;
                return $this->parsePostfix($this->parseNew($line));
            }
            if ($kw === 'throw') {
                $this->p++;
                return $this->at(new A\Throw_($this->parseExpr(0)), $line);
            }
            if ($kw === 'yield') {
                $this->p++;
                if ($this->acceptKw('from')) {
                    return $this->at(new A\YieldFrom($this->parseExpr(self::ASSIGN_RHS_BP)), $line);
                }
                if ($this->isOp(';') || $this->isOp(')') || $this->isOp(',') || $this->isOp(']') || $this->peek()->type === 'eof') {
                    return $this->at(new A\Yield_(null, null), $line);
                }
                $v = $this->parseExpr(self::ASSIGN_RHS_BP);
                if ($this->acceptOp('=>')) {
                    return $this->at(new A\Yield_($v, $this->parseExpr(self::ASSIGN_RHS_BP)), $line);
                }
                return $this->at(new A\Yield_(null, $v), $line);
            }
            if ($kw === 'clone') {
                $this->p++;
                if ($this->isOp('(')) {
                    $clone = $this->parseCloneCall($line);
                    if ($clone !== null) {
                        return $this->parsePostfix($clone);
                    }
                }
                return $this->at(new A\Clone_($this->parseUnary()), $line);
            }
        }
        return $this->parsePostfix($this->parsePrimary());
    }

    /**
     * clone(...) with function syntax (PHP 8.5): clone($x, ['prop' => $v]), named arguments, clone(...) and partial
     * application. A single parenthesized argument returns null: the classic `clone ($x)` form.
     */
    private function parseCloneCall(int $line): ?A\Expr
    {
        $start = $this->p;
        $args = $this->parseArgs();
        if ($this->fccPending || $this->pfaPending) {
            $this->fccPending = $this->pfaPending = false;
            $obj = $this->at(new A\Param('object', null, false, false, 'object'), $line);
            $with = $this->at(new A\Param('withProperties', $this->at(new A\ArrayLit([]), $line), false, false, 'array'), $line);
            $body = [$this->at(new A\Return_($this->at(new A\Clone_($this->at(new A\Variable('object'), $line),
                $this->at(new A\Variable('withProperties'), $line)), $line)), $line)];
            $c = $this->at(new A\Closure([$obj, $with], [], $body, null, false, true), $line);
            $c->returnType = 'object';
            if ($args === []) {
                return $c;
            }
            return $this->partial($this->at(new A\CallValue($c, $args), $line));
        }
        if (count($args) === 1 && $args[0]->name === null && !$args[0]->unpack) {
            $this->p = $start;
            return null;
        }
        $obj = $with = null;
        foreach ($args as $i => $a) {
            if ($a->unpack) {
                $this->error('Cannot use argument unpacking with clone()');
            }
            $slot = $a->name === null ? $i : match ($a->name) {
                'object' => 0,
                'withProperties' => 1,
                default => $this->error("Unknown named parameter \${$a->name}"),
            };
            if ($slot === 0 && $obj === null) {
                $obj = $a->value;
            } elseif ($slot === 1 && $with === null) {
                $with = $a->value;
            } else {
                $this->error('clone() expects at most 2 arguments, ' . count($args) . ' given');
            }
        }
        if ($obj === null) {
            $this->error('clone(): Argument #1 ($object) not passed');
        }
        return $this->at(new A\Clone_($obj, $with), $line);
    }

    private static function isLvalue(A\Expr $e): bool
    {
        return $e instanceof A\Variable || $e instanceof A\Index || ($e instanceof A\PropFetch && !$e->nullsafe)
            || $e instanceof A\StaticPropFetch || $e instanceof A\VarVar;
    }

    private function checkLvalue(A\Expr $e, Token $tok): void
    {
        if (!self::isLvalue($e)) {
            $this->error('Cannot increment/decrement or assign to this expression', $tok);
        }
    }

    private function parsePostfix(A\Expr $e): A\Expr
    {
        while (true) {
            $tok = $this->peek();
            $line = $tok->line;
            if ($this->isOp('[')) {
                $this->p++;
                if ($this->acceptOp(']')) {
                    $e = $this->at(new A\Index($e, null), $line);
                    continue;
                }
                $key = $this->parseExpr();
                $this->expectOp(']');
                $e = $this->at(new A\Index($e, $key), $line);
                continue;
            }
            if ($this->isOp('(') && ($e instanceof A\Variable || $e instanceof A\Index || $e instanceof A\Closure
                    || $e instanceof A\ArrayLit || $e instanceof A\StrLit
                    || $e instanceof A\Call || $e instanceof A\CallValue || $e instanceof A\PropFetch || $e instanceof A\StaticPropFetch
                    || $e instanceof A\MethodCall || $e instanceof A\StaticCall || $e instanceof A\VarVar)) {
                $args = $this->parseArgs();
                $e = $this->fcc($this->at(new A\CallValue($e, $args), $line));
                continue;
            }
            if ($this->isOp('->') || $this->isOp('?->')) {
                $nullsafe = $this->next()->value === '?->';
                $name = $this->parseMemberName();
                if ($this->isOp('(')) {
                    $margs = $this->parseArgs();
                    $e = $this->fcc($this->at(new A\MethodCall($e, $name, $margs, $nullsafe), $line));
                } else {
                    $e = $this->at(new A\PropFetch($e, $name, $nullsafe), $line);
                }
                continue;
            }
            if ($this->isOp('::')) {
                $this->p++;
                $e = $this->parseStaticMember($e, $line);
                continue;
            }
            if ($this->isOp('++') || $this->isOp('--')) {
                $this->checkLvalue($e, $tok);
                $this->p++;
                $e = $this->at(new A\IncDec($e, $tok->value === '++', false), $line);
                continue;
            }
            break;
        }

        // Assignment: if the left side is an lvalue, parse the right side right away.
        $tok = $this->peek();
        if ($tok->type === 'op' && array_key_exists($tok->value, self::ASSIGN_OPS)) {
            $isList = $e instanceof A\ArrayLit;
            if (self::isLvalue($e) || ($isList && $tok->value === '=')) {
                $this->p++;
                if ($tok->value === '=' && $this->acceptOp('&')) {
                    $src = $this->parseUnary();
                    return $this->at(new A\AssignRef($e, $src), $tok->line);
                }
                if ($isList) {
                    $this->validateListTarget($e);
                }
                $value = $this->parseExpr(self::ASSIGN_RHS_BP);
                return $this->at(new A\Assign($e, $value, self::ASSIGN_OPS[$tok->value]), $tok->line);
            }
            if ($e instanceof A\Call || $e instanceof A\CallValue) {
                $this->error("Can't use function return value in write context", $tok);
            }
            if (($e instanceof A\MethodCall && !$e->nullsafe) || $e instanceof A\StaticCall) {
                $this->error("Can't use method return value in write context", $tok);
            }
        }
        return $e;
    }

    private function validateListTarget(A\ArrayLit $lit): void
    {
        foreach ($lit->items as $item) {
            if ($item === null) {
                continue;
            }
            if ($item->unpack) {
                $this->error('Spread operator is not supported in assignments');
            }
            $v = $item->value;
            if ($v instanceof A\ArrayLit) {
                $this->validateListTarget($v);
            } elseif (!self::isLvalue($v)) {
                $this->error('Assignments can only happen to writable values');
            }
        }
    }

    /** @return A\Arg[] */
    private function parseArgs(): array
    {
        $this->expectOp('(');
        $args = [];
        $pfa = false;
        while (!$this->isOp(')')) {
            $line = $this->peek()->line;
            $argName = null;
            if ($this->peek()->type === 'ident' && $this->isOp(':', 1) && !$this->isOp('::', 1)) {
                $argName = $this->next()->value; // named argument: name: value
                $this->p++;
            }
            $lastVariadic = $args !== [] && end($args)->value instanceof A\Placeholder && end($args)->value->variadic;
            if ($this->acceptOp('...')) {
                if ($this->isOp(')') && $args === []) {
                    $this->expectOp(')');
                    $this->fccPending = true;
                    return [];
                }
                if ($this->isOp(')') || ($this->isOp(',') && $this->isOp(')', 1))) {
                    if ($lastVariadic) {
                        $this->error('Variadic placeholder may only appear once');
                    }
                    $args[] = $this->at(new A\Arg($this->at(new A\Placeholder(true), $line)), $line);
                    $pfa = true;
                } else {
                    if ($lastVariadic) {
                        $this->error('Variadic placeholder must be last');
                    }
                    $args[] = $this->at(new A\Arg($this->parseExpr(), true), $line);
                }
            } elseif ($this->isOp('?') && ($this->isOp(',', 1) || $this->isOp(')', 1))) {
                $this->p++;
                if ($lastVariadic) {
                    $this->error('Variadic placeholder must be last');
                }
                $args[] = $this->at(new A\Arg($this->at(new A\Placeholder(), $line), false, $argName), $line);
                $pfa = true;
            } else {
                if ($lastVariadic) {
                    $this->error('Variadic placeholder must be last');
                }
                $args[] = $this->at(new A\Arg($this->parseExpr(), false, $argName), $line);
            }
            if (!$this->acceptOp(',')) {
                break;
            }
        }
        $this->expectOp(')');
        $this->pfaPending = $pfa;
        return $args;
    }

    private function parsePrimary(): A\Expr
    {
        $tok = $this->next();
        $line = $tok->line;
        switch ($tok->type) {
            case 'int':
                return $this->at(new A\IntLit($tok->value), $line);
            case 'float':
                return $this->at(new A\FloatLit((float)$tok->value), $line);
            case 'string':
                return $this->at(new A\StrLit($tok->value), $line);
            case 'interp':
                return $this->at(new A\Interp($this->parseInterpParts($tok->value)), $line);
            case 'var':
                return $this->at(new A\Variable($tok->value), $line);
            case 'op':
                if ($tok->value === '(') {
                    $e = $this->parseExpr();
                    $this->expectOp(')');
                    if ($this->isOp('(')) {
                        // ($a ?: $b)(...$args): call the value of a parenthesized expression
                        return $this->fcc($this->at(new A\CallValue($e, $this->parseArgs()), $line));
                    }
                    return $e;
                }
                if ($tok->value === '[') {
                    return $this->at(new A\ArrayLit($this->parseArrayItems(']')), $line);
                }
                if ($tok->value === '$') {
                    // $$name, ${expr}, $$$name
                    if ($this->acceptOp('{')) {
                        $name = $this->parseExpr();
                        $this->expectOp('}');
                    } else {
                        $name = $this->parsePrimary();
                    }
                    return $this->at(new A\VarVar($name), $line);
                }
                break;
            case 'ident':
                return $this->parseIdentExpr($tok);
        }
        $this->p--;
        $this->error("syntax error, unexpected {$tok->describe()}");
    }

    private function parseIdentExpr(Token $tok): A\Expr
    {
        $line = $tok->line;
        $name = $tok->value;
        $kw = strtolower($name);
        if (in_array($kw, ['\\true', '\\false', '\\null'], true)) {
            $kw = substr($kw, 1);
        }
        switch ($kw) {
            case 'true':
                return $this->at(new A\BoolLit(true), $line);
            case 'false':
                return $this->at(new A\BoolLit(false), $line);
            case 'null':
                return $this->at(new A\NullLit(), $line);
            case 'array':
                if ($this->acceptOp('(')) {
                    return $this->at(new A\ArrayLit($this->parseArrayItems(')')), $line);
                }
                break;
            case 'list':
                if ($this->acceptOp('(')) {
                    return $this->at(new A\ArrayLit($this->parseArrayItems(')'), true), $line);
                }
                break;
            case 'isset':
                $this->expectOp('(');
                $vars = [];
                do {
                    if ($this->isOp(')')) {
                        break;
                    }
                    $v = $this->parseExpr();
                    if (!(self::isLvalue($v) || ($v instanceof A\PropFetch))) {
                        $this->error('Cannot use isset() on the result of an expression (you can use "null !== expression" instead)');
                    }
                    $vars[] = $v;
                } while ($this->acceptOp(','));
                $this->expectOp(')');
                return $this->at(new A\Isset_($vars), $line);
            case 'empty':
                $this->expectOp('(');
                $e = $this->parseExpr();
                $this->expectOp(')');
                return $this->at(new A\Empty_($e), $line);
            case 'exit':
            case 'die':
                $arg = null;
                if ($this->acceptOp('(')) {
                    if (!$this->isOp(')')) {
                        $arg = $this->parseExpr();
                    }
                    $this->expectOp(')');
                }
                return $this->at(new A\Exit_($arg), $line);
            case 'function':
            case 'fn':
                $c = $this->parseClosure($kw === 'fn', false, $line);
                $c->attrList = $this->attrList($tok);
                return $c;
            case '__line__':
                return $this->at(new A\IntLit($line), $line);
            case '__file__':
                return $this->at(new A\StrLit((string)(realpath($this->file) ?: $this->file)), $line);
            case '__dir__':
                return $this->at(new A\StrLit(dirname((string)(realpath($this->file) ?: $this->file))), $line);
            case '__property__':
                if ($this->hookProp === null) {
                    $this->error('Cannot use __PROPERTY__ outside a property hook');
                }
                return $this->at(new A\StrLit($this->hookProp), $line);
            case '__class__':
            case '__function__':
            case '__method__':
                return $this->at(new A\MagicConst($kw), $line);
            case '__namespace__':
                return $this->at(new A\MagicConst('__namespace__'), $line);
            case 'static':
                if ($this->isOp('::')) {
                    $this->p++;
                    return $this->parseStaticMember('static', $line);
                }
                if ($this->isKw('function') || $this->isKw('fn')) {
                    $isArrow = strtolower($this->next()->value) === 'fn';
                    $c = $this->parseClosure($isArrow, true, $line);
                    $c->attrList = $this->attrList($tok);
                    return $c;
                }
                break;
            case 'match':
                if ($this->isOp('(')) {
                    return $this->parseMatch($line);
                }
                break;
        }
        if (in_array($kw, self::RESERVED_NOT_SUPPORTED, true)) {
            $this->error("\"$kw\" is not supported yet (planned for a later phase)");
        }
        if ($this->isOp('::')) {
            $this->p++;
            return $this->parseStaticMember($name, $line);
        }
        if ($kw === '\\clone' && $this->isOp('(')) {
            return $this->parseCloneCall($line) ?? $this->at(new A\Clone_($this->parseParenExpr()), $line);
        }
        if ($this->isOp('(')) {
            $args = $this->parseArgs();
            return $this->fcc($this->at(new A\Call($name, $args), $line));
        }
        return $this->at(new A\ConstFetch($name), $line);
    }

    /** @return (A\ArrayItem|null)[] */
    private function parseArrayItems(string $end): array
    {
        $items = [];
        while (!$this->isOp($end)) {
            $line = $this->peek()->line;
            if ($this->isOp(',')) { // [, $b] = ...
                $this->p++;
                $items[] = null;
                continue;
            }
            if ($this->acceptOp('...')) {
                $items[] = $this->at(new A\ArrayItem(null, $this->parseExpr(), true), $line);
            } else {
                // [&$x], ['k' => &$x]: the code generator compiles these only in package code (as a copy)
                $ref = $this->acceptOp('&');
                $v = $this->parseExpr();
                if (!$ref && $this->acceptOp('=>')) {
                    $ref = $this->acceptOp('&');
                    $items[] = $this->at(new A\ArrayItem($v, $this->parseExpr(), false, $ref), $line);
                } else {
                    $items[] = $this->at(new A\ArrayItem(null, $v, false, $ref), $line);
                }
            }
            if (!$this->acceptOp(',')) {
                break;
            }
        }
        $this->expectOp($end);
        return $items;
    }

    private function parseClosure(bool $isArrow, bool $isStatic, int $line): A\Expr
    {
        $byRefReturn = $this->acceptOp('&');
        $params = $this->parseParams();
        $uses = [];
        if (!$isArrow && $this->acceptKw('use')) {
            $this->expectOp('(');
            while (!$this->isOp(')')) {
                $byRef = $this->acceptOp('&');
                $uses[] = $this->at(new A\ClosureUse($this->expectVar(), $byRef), $line);
                if (!$this->acceptOp(',')) {
                    break;
                }
            }
            $this->expectOp(')');
        }
        $ret = $this->parseOptionalReturnType();
        if ($isArrow) {
            $this->expectOp('=>');
            $expr = $this->parseExpr(self::ASSIGN_RHS_BP);
            $c = $this->at(new A\Closure($params, [], null, $expr, true, $isStatic), $line);
        } else {
            $this->expectOp('{');
            $body = $this->parseStatementsUntil(['}']);
            $this->expectOp('}');
            $c = $this->at(new A\Closure($params, $uses, $body, null, false, $isStatic), $line);
        }
        $c->returnType = $ret;
        $c->byRefReturn = $byRefReturn;
        return $c;
    }

    private function parseMatch(int $line): A\Expr
    {
        $subject = $this->parseParenExpr();
        $this->expectOp('{');
        $arms = [];
        while (!$this->isOp('}')) {
            $aline = $this->peek()->line;
            $conds = null;
            if ($this->isKw('default') && ($this->isOp('=>', 1) || $this->isOp(',', 1))) {
                $this->p++;
                $this->acceptOp(',');
            } else {
                $conds = [];
                do {
                    if ($this->isOp('=>')) {
                        break;
                    }
                    $conds[] = $this->parseExpr();
                } while ($this->acceptOp(','));
            }
            $this->expectOp('=>');
            $arms[] = $this->at(new A\MatchArm($conds, $this->parseExpr()), $aline);
            if (!$this->acceptOp(',')) {
                break;
            }
        }
        $this->expectOp('}');
        return $this->at(new A\Match_($subject, $arms), $line);
    }

    /* ---------------- classes ---------------- */

    /** Name after `->`: identifier, $variable or {expression} */
    private function parseMemberName(): string|A\Expr
    {
        $tok = $this->peek();
        if ($tok->type === 'ident') {
            $this->p++;
            return $tok->value;
        }
        if ($tok->type === 'var') {
            $this->p++;
            return $this->at(new A\Variable($tok->value), $tok->line);
        }
        if ($this->acceptOp('{')) {
            $e = $this->parseExpr();
            $this->expectOp('}');
            return $e;
        }
        if ($this->isOp('$')) {
            return $this->parseVarVarName($tok->line); // $obj->$$name
        }
        $this->error("syntax error, unexpected {$tok->describe()}, expecting identifier or variable");
    }

    /** $$name, ${expr}, $$$name as a member name: the variable variable whose value is the name */
    private function parseVarVarName(int $line): A\Expr
    {
        $this->expectOp('$');
        if ($this->acceptOp('{')) {
            $name = $this->parseExpr();
            $this->expectOp('}');
        } elseif ($this->isOp('$')) {
            $name = $this->parseVarVarName($line);
        } else {
            $tok = $this->next();
            if ($tok->type !== 'var') {
                $this->error("syntax error, unexpected {$tok->describe()}");
            }
            $name = $this->at(new A\Variable($tok->value), $line);
        }
        return $this->at(new A\VarVar($name), $line);
    }

    /** The part after `Class::` */
    private function parseStaticMember(string|A\Expr $class, int $line): A\Expr
    {
        $tok = $this->peek();
        if ($tok->type === 'var' && is_string($class) && strtolower($class) === 'parent' && $this->isOp('::', 1)
            && ($this->isKw('get', 2) || $this->isKw('set', 2)) && $this->isOp('(', 3)) {
            // parent::$prop::get() / parent::$prop::set($v) in a property hook: the parent's hook (a method "$prop::get")
            $kind = strtolower($this->peek(2)->value);
            $this->p += 3;
            if ($this->hookProp === null) {
                $this->error("Must not use parent::\${$tok->value}::$kind() outside a property hook");
            }
            if ($tok->value !== $this->hookProp) {
                $this->error("Must not use parent::\${$tok->value}::$kind() in a different property (\${$this->hookProp})");
            }
            $args = $this->parseArgs();
            if ($this->fccPending || $this->pfaPending) {
                $this->error('Cannot create Closure for parent property hook call');
            }
            return $this->at(new A\StaticCall('parent', '$' . $tok->value . '::' . $kind, $args), $line);
        }
        if ($this->isOp('$')) {
            // Foo::$$name(...): the method whose name is in the variable variable
            $name = $this->parseVarVarName($line);
            if (!$this->isOp('(')) {
                $this->error('syntax error, unexpected token, expecting "("');
            }
            $cls = is_string($class) ? $this->at(new A\ClassConstFetch($class, 'class'), $line) : $class;
            $callable = $this->at(new A\ArrayLit([new A\ArrayItem(null, $cls), new A\ArrayItem(null, $name)]), $line);
            $callable->methodName = true;
            return $this->fcc($this->at(new A\CallValue($callable, $this->parseArgs()), $line));
        }
        if ($tok->type === 'var') {
            $this->p++;
            if ($this->isOp('(')) {
                // Foo::$name(...): a static method whose name is in $name, called as the callable [Foo::class, $name]
                $cls = is_string($class) ? $this->at(new A\ClassConstFetch($class, 'class'), $line) : $class;
                $name = $this->at(new A\Variable($tok->value), $line);
                $callable = $this->at(new A\ArrayLit([new A\ArrayItem(null, $cls), new A\ArrayItem(null, $name)]), $line);
                $callable->methodName = true;
                return $this->fcc($this->at(new A\CallValue($callable, $this->parseArgs()), $line));
            }
            $e = $this->at(new A\StaticPropFetch($class, $tok->value), $line);
            return $e;
        }
        if ($tok->type === 'ident') {
            $this->p++;
            if ($this->isOp('(')) {
                $sargs = $this->parseArgs();
                return $this->fcc($this->at(new A\StaticCall($class, $tok->value, $sargs), $line));
            }
            return $this->at(new A\ClassConstFetch($class, $tok->value), $line);
        }
        if ($this->isOp('{')) {
            // Foo::{'name' . $x}(...): called as the callable [Foo::class, name]
            $this->p++;
            $name = $this->parseExpr();
            $this->expectOp('}');
            if (!$this->isOp('(')) {
                return $this->at(new A\DynClassConstFetch($class, $name), $line);
            }
            if ($name instanceof A\IntLit || $name instanceof A\FloatLit || $name instanceof A\BoolLit || $name instanceof A\NullLit
                || ($name instanceof A\ConstFetch && in_array(strtolower($name->name), ['true', 'false', 'null'], true))) {
                $this->error('Method name must be a string');
            }
            $cls = is_string($class) ? $this->at(new A\ClassConstFetch($class, 'class'), $line) : $class;
            $callable = $this->at(new A\ArrayLit([new A\ArrayItem(null, $cls), new A\ArrayItem(null, $name)]), $line);
            $callable->methodName = true;
            return $this->fcc($this->at(new A\CallValue($callable, $this->parseArgs()), $line));
        }
        $this->error("syntax error, unexpected {$tok->describe()} after \"::\"");
    }

    /** Class name or expression for instanceof / catch */
    private function parseClassRef(): string|A\Expr
    {
        $tok = $this->peek();
        if ($tok->type === 'ident') {
            $this->p++;
            if ($this->isOp('::') && $this->peek(1)->type === 'var') {
                // new static::$builder($q): the class name is in a static property
                $this->p++;
                $v = $this->next();
                return $this->parsePostfixNoAssign($this->at(new A\StaticPropFetch($tok->value, $v->value), $tok->line));
            }
            return $tok->value;
        }
        if ($tok->type === 'var') {
            return $this->parsePostfixNoAssign($this->parsePrimary());
        }
        if ($this->acceptOp('(')) {
            $e = $this->parseExpr();
            $this->expectOp(')');
            return $e;
        }
        $this->error("syntax error, unexpected {$tok->describe()}, expecting class name");
    }

    private function parsePostfixNoAssign(A\Expr $e): A\Expr
    {
        while ($this->isOp('->') || $this->isOp('[') || ($this->isOp('::') && $this->peek(1)->type === 'var')) {
            $line = $this->peek()->line;
            if ($this->acceptOp('::')) {
                $e = $this->at(new A\StaticPropFetch($e, $this->next()->value), $line);
            } elseif ($this->acceptOp('[')) {
                $key = $this->parseExpr();
                $this->expectOp(']');
                $e = $this->at(new A\Index($e, $key), $line);
            } else {
                $this->p++;
                $e = $this->at(new A\PropFetch($e, $this->parseMemberName()), $line);
            }
        }
        return $e;
    }

    private function parseNew(int $line): A\Expr
    {
        $classTok = $this->peek();
        if ($this->acceptKw('class')) {
            // anonymous class: named "class@anonymous" (the part after NUL is only for internal disambiguation)
            $args = $this->isOp('(') ? $this->parseArgs() : [];
            $anonAttrs = $this->attrList($classTok);
            $decl = $this->parseClass("class@anonymous\0" . $this->file . ':' . $line . '$' . dechex($this->file === "eval()'d code" ? self::$evalAnonCount++ : $this->anonCount++));
            // PHP: "ParentClass@anonymous" or "Interface@anonymous" or "class@anonymous"
            $base = $decl->parent ?? ($decl->interfaces[0] ?? 'class');
            $decl->name = ltrim($base, '\\') . '@anonymous' . substr($decl->name, strlen('class@anonymous'));
            $decl->attrList = $anonAttrs;
            $n = $this->at(new A\New_($decl->name, $args), $line);
            $n->anonClass = $decl;
            return $n;
        }
        $class = $this->parseClassRef();
        $args = $this->isOp('(') ? $this->parseArgs() : [];
        if ($this->fccPending || $this->pfaPending) {
            $this->error('Cannot create Closure for new expression');
        }
        return $this->at(new A\New_($class, $args), $line);
    }

    private function parseClass(?string $anonName = null): A\ClassDecl
    {
        $line = $this->peek()->line;
        $firstTok = $this->peek();
        $flags = 0;
        if ($anonName !== null) {
            $isInterface = false;
            $isEnum = false;
            $enumType = null;
            $flags = A\ClassDecl::FINAL;
            $name = $anonName;
            goto header_done;
        }
        while (true) {
            if ($this->acceptKw('abstract')) {
                if ($flags & A\ClassDecl::ABSTRACT) {
                    $this->error('Multiple abstract modifiers are not allowed');
                }
                if ($flags & A\ClassDecl::FINAL) {
                    $this->error('Cannot use the final modifier on an abstract class');
                }
                $flags |= A\ClassDecl::ABSTRACT;
            } elseif ($this->acceptKw('final')) {
                if ($flags & A\ClassDecl::FINAL) {
                    $this->error('Multiple final modifiers are not allowed');
                }
                if ($flags & A\ClassDecl::ABSTRACT) {
                    $this->error('Cannot use the final modifier on an abstract class');
                }
                $flags |= A\ClassDecl::FINAL;
            } elseif ($this->acceptKw('readonly')) {
                $flags |= A\ClassDecl::READONLY;
            } else {
                break;
            }
        }
        $isInterface = false;
        $isEnum = false;
        $enumType = null;
        if ($this->acceptKw('interface')) {
            $isInterface = true;
            $flags |= A\ClassDecl::INTERFACE;
        } elseif ($this->acceptKw('trait')) {
            $flags |= A\ClassDecl::TRAIT;
        } elseif ($this->acceptKw('enum')) {
            $isEnum = true;
            $flags |= A\ClassDecl::ENUM | A\ClassDecl::FINAL;
        } else {
            $this->expectKw('class');
        }
        $name = $this->expectIdent();
        header_done:
        $savedClass = [$this->curClass, $this->promotedHooks];
        $this->curClass = $name;
        $this->promotedHooks = [];
        if ($isEnum && $this->acceptOp(':')) {
            $enumType = strtolower($this->expectIdent());
            if ($this->isOp('|')) {
                $parts = [$enumType];
                while ($this->acceptOp('|')) {
                    $parts[] = strtolower($this->expectIdent());
                }
                // in the order PHP prints a union type
                $order = ['object', 'array', 'string', 'int', 'float', 'iterable', 'bool', 'false', 'true', 'void', 'never', 'null'];
                usort($parts, fn ($a, $b) => (array_search($a, $order, true) === false ? -1 : array_search($a, $order, true))
                    <=> (array_search($b, $order, true) === false ? -1 : array_search($b, $order, true)));
                $enumType = implode('|', $parts);
            }
            if (!in_array($enumType, ['int', 'string'], true)) {
                $this->error("Enum backing type must be int or string, $enumType given");
            }
        }
        $parent = null;
        $interfaces = [];
        $traits = [];
        $traitRules = [];
        $cases = [];
        if ($this->acceptKw('extends')) {
            if ($isInterface) {
                do {
                    $interfaces[] = $this->expectIdent();
                } while ($this->acceptOp(','));
            } else {
                $parent = $this->expectIdent();
            }
        }
        if (!$isInterface && $this->acceptKw('implements')) {
            do {
                $interfaces[] = $this->expectIdent();
            } while ($this->acceptOp(','));
        }
        $this->expectOp('{');
        $consts = $props = $methods = [];
        while (!$this->acceptOp('}')) {
            $mline = $this->peek()->line;
            if ($this->acceptKw('use')) {
                do {
                    $traits[] = $this->expectIdent();
                } while ($this->acceptOp(','));
                if ($this->acceptOp('{')) {
                    while (!$this->acceptOp('}')) {
                        // [Trait::]method insteadof A, B;   or   [Trait::]method as [visibility] [new_name];
                        $first = $this->expectIdent();
                        $trait = null;
                        $method = $first;
                        if ($this->acceptOp('::')) {
                            $trait = $first;
                            $method = $this->expectIdent();
                        }
                        if ($this->acceptKw('insteadof')) {
                            $excluded = [];
                            do {
                                $excluded[] = $this->expectIdent();
                            } while ($this->acceptOp(','));
                            $traitRules[] = ['insteadof', $trait, $method, $excluded];
                        } else {
                            $this->expectKw('as');
                            $vis = null;
                            foreach (['public' => A\Vis::PUBLIC, 'protected' => A\Vis::PROTECTED, 'private' => A\Vis::PRIVATE] as $k => $v) {
                                if ($this->acceptKw($k)) {
                                    $vis = $v;
                                }
                            }
                            $alias = $this->peek()->type === 'ident' ? $this->expectIdent() : null;
                            $traitRules[] = ['as', $trait, $method, $alias, $vis];
                        }
                        $this->endStatement();
                    }
                } else {
                    $this->endStatement();
                }
                continue;
            }
            if ($isEnum && $this->isKw('case')) {
                $caseTok = $this->next();
                $cname = $this->expectIdent();
                $cval = $this->acceptOp('=') ? $this->parseExpr() : null;
                $cases[] = [$cname, $cval, $mline, $this->attrList($caseTok)];
                $this->endStatement();
                continue;
            }
            $memberTok = $this->peek();
            [$mods, $setVis] = $this->parseModifiers();
            $vis = in_array('private', $mods, true) ? A\Vis::PRIVATE : (in_array('protected', $mods, true) ? A\Vis::PROTECTED : A\Vis::PUBLIC);
            $isStatic = in_array('static', $mods, true);
            if ($this->acceptKw('const')) {
                // optional type: const int X = 1;
                if ($this->peek()->type === 'ident' && $this->peek(1)->type === 'ident') {
                    $this->p++;
                }
                $cattrs = $this->attrsOf($memberTok);
                do {
                    $cname = $this->expectIdent();
                    $this->expectOp('=');
                    $cc = $this->at(new A\ClassConst($cname, $this->parseExpr(), $vis), $mline);
                    $cc->attrs = $cattrs;
                    $cc->attrList = $this->attrList($memberTok);
                    $cc->final = in_array('final', $mods, true);
                    $consts[] = $cc;
                } while ($this->acceptOp(','));
                $this->endStatement();
                continue;
            }
            if ($this->acceptKw('function')) {
                $byRefReturn = $this->acceptOp('&');
                $tok = $this->next();
                if ($tok->type !== 'ident') {
                    $this->error("syntax error, unexpected {$tok->describe()}, expecting method name");
                }
                $params = $this->parseParams();
                $retType = $this->parseOptionalReturnType();
                if ($isInterface && (in_array('final', $mods, true) || in_array('abstract', $mods, true))) {
                    $this->error("Interface method $name::{$tok->value}() must not be " . (in_array('final', $mods, true) ? 'final' : 'abstract'));
                }
                $abstract = in_array('abstract', $mods, true) || $isInterface;
                $body = null;
                if ($this->isOp('{')) {
                    if ($isInterface) {
                        $this->error("Interface function $name::{$tok->value}() cannot contain body");
                    }
                    if (in_array('abstract', $mods, true)) {
                        $this->error("Abstract function $name::{$tok->value}() cannot contain body");
                    }
                    $this->p++;
                    $body = $this->parseStatementsUntil(['}']);
                    $this->expectOp('}');
                } else {
                    if (!$abstract) {
                        $this->error("Non-abstract method $name::{$tok->value}() must contain body");
                    }
                    $this->endStatement();
                }
                $md = $this->at(new A\MethodDecl($tok->value, $params, $body, $vis, $isStatic, $abstract,
                    in_array('final', $mods, true)), $mline);
                $md->returnType = $retType;
                $md->byRefReturn = $byRefReturn;
                $md->attrs = $this->attrsOf($memberTok);
                $md->attrList = $this->attrList($memberTok);
                $methods[] = $md;
                // hooks of promoted properties: methods of the class
                foreach ($this->promotedHooks as $hm) {
                    $methods[] = $hm;
                }
                $this->promotedHooks = [];
                continue;
            }
            if ($this->isKw('case') && $mods === [] && $setVis === 0 && $this->peek(1)->type === 'ident') {
                $this->error('Case can only be used in enums');
            }
            // property: [type] $name [= value], ...
            $type = null;
            if ($this->peek()->type !== 'var') {
                $type = $this->parseOptionalType();
                if ($type === null) {
                    $this->error("syntax error, unexpected {$this->peek()->describe()} in class body");
                }
            }
            if ($mods === [] && $setVis === 0) {
                $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting \"function\" or \"const\"");
            }
            $readonly = in_array('readonly', $mods, true) || ($flags & A\ClassDecl::READONLY);
            if ($setVis !== 0 && !in_array('public', $mods, true) && !in_array('protected', $mods, true) && !in_array('private', $mods, true)) {
                $vis = A\Vis::PUBLIC; // private(set) string $x: public read
            }
            if ($setVis !== 0 && $setVis < $vis) {
                $this->error('Visibility of property ' . $name . '::$' . $this->peek()->value . ' must not be weaker than set visibility');
            }
            $first = true;
            do {
                $pline = $this->peek()->line;
                $pname = $this->expectVar();
                $default = $this->acceptOp('=') ? $this->parseExpr() : null;
                $pd = $this->at(new A\PropDecl($pname, $default, $vis, $isStatic, $readonly, $type), $pline);
                $pd->setVis = $setVis;
                $pd->attrs = $this->attrsOf($memberTok);
                $pd->attrList = $this->attrList($memberTok);
                $pd->final = in_array('final', $mods, true);
                $pd->abstract = in_array('abstract', $mods, true) || $isInterface;
                $props[] = $pd;
                if ($first && $this->isOp('{')) {
                    // property hooks (PHP 8.4)
                    if ($isStatic) {
                        $this->error('Cannot declare hooks for static property');
                    }
                    $hooks = $this->parseHooks($name, $pname, $type, $vis, $isInterface);
                    $this->applyHooks($pd, $hooks, $name);
                    foreach ($hooks as $hm) {
                        $methods[] = $hm;
                    }
                    if ($readonly) {
                        $this->error('Hooked properties cannot be readonly');
                    }
                    continue 2;
                }
                $first = false;
            } while ($this->acceptOp(','));
            if ($isInterface) {
                $this->error('Interfaces may only include hooked properties');
            }
            if (in_array('abstract', $mods, true)) {
                $this->error('Only hooked properties may be declared abstract');
            }
            $this->endStatement();
        }
        [$this->curClass, $this->promotedHooks] = $savedClass;
        $cd = $this->at(new A\ClassDecl($name, $parent, $interfaces, $flags, $consts, $props, $methods), $line);
        $cd->attrs = $this->attrsOf($firstTok);
        $cd->attrList ??= $this->attrList($firstTok);
        $cd->traits = $traits;
        $cd->traitRules = $traitRules;
        $cd->cases = $cases;
        $cd->enumType = $enumType;
        return $cd;
    }

    /**
     * Member modifiers: public, static, readonly, ... and the set visibility of asymmetric visibility (PHP 8.4):
     * public private(set), protected(set).
     * @return array{0: string[], 1: int} [modifiers, set visibility (0 = none)]
     */
    private function parseModifiers(): array
    {
        $mods = [];
        $setVis = 0;
        while ($this->peek()->type === 'ident' && in_array(strtolower($this->peek()->value), self::MODIFIERS, true)) {
            $m = strtolower($this->peek()->value);
            if (in_array($m, ['public', 'protected', 'private'], true) && $this->isOp('(', 1) && $this->isKw('set', 2) && $this->isOp(')', 3)) {
                if ($setVis !== 0) {
                    $this->error('Multiple access type modifiers are not allowed');
                }
                $this->p += 4;
                $setVis = ['public' => A\Vis::PUBLIC, 'protected' => A\Vis::PROTECTED, 'private' => A\Vis::PRIVATE][$m];
                continue;
            }
            if ($this->isOp('(', 1)) {
                break;
            }
            $this->p++;
            if (in_array($m, ['public', 'protected', 'private'], true) && array_intersect($mods, ['public', 'protected', 'private'])) {
                $this->error('Multiple access type modifiers are not allowed');
            }
            if (in_array($m, $mods, true)) {
                $this->error("Multiple $m modifiers are not allowed");
            }
            $mods[] = $m;
        }
        return [$mods, $setVis];
    }

    /**
     * { get => ...; set(T $v) { ... } } after a property: each hook becomes a method named "$prop::get" / "$prop::set"
     * (abstract when it has no body). @return A\MethodDecl[] keyed by 'get' / 'set'
     */
    private function parseHooks(string $cls, string $prop, ?string $type, int $vis, bool $isInterface): array
    {
        $this->expectOp('{');
        $hooks = [];
        if ($this->isOp('}')) {
            $this->error('Property hook list must not be empty');
        }
        $savedHook = $this->hookProp;
        $this->hookProp = $prop;
        while (!$this->acceptOp('}')) {
            $hline = $this->peek()->line;
            $hookTok = $this->peek();
            $final = $abstract = false;
            while ($this->peek()->type === 'ident' && in_array(strtolower($this->peek()->value), self::MODIFIERS, true)) {
                $m = strtolower($this->next()->value);
                if ($m === 'final') {
                    $final = true;
                } elseif ($m === 'abstract') {
                    $abstract = true;
                } else {
                    $this->error("Cannot use the $m modifier on a property hook");
                }
            }
            $byRef = $this->acceptOp('&');
            $kind = strtolower($this->expectIdent());
            if ($kind !== 'get' && $kind !== 'set') {
                $this->error("Unknown hook \"$kind\" for property $cls::\$$prop, expected \"get\" or \"set\"");
            }
            if (isset($hooks[$kind])) {
                $this->error("Cannot redeclare property hook \"$kind\"");
            }
            $params = [];
            if ($this->isOp('(')) {
                if ($kind === 'get') {
                    $this->error("get hook of property $cls::\$$prop must not have a parameter list");
                }
                $params = $this->parseParams();
                if (count($params) !== 1) {
                    $this->error("set hook of property $cls::\$$prop must accept exactly one parameters");
                }
                $sp = $params[0];
                if ($sp->default !== null) {
                    $this->error("Parameter \${$sp->name} of set hook $cls::\$$prop must not have a default value");
                }
                if ($sp->variadic) {
                    $this->error("Parameter \${$sp->name} of set hook $cls::\$$prop must not be variadic");
                }
                if ($sp->byRef) {
                    $this->error("Parameter \${$sp->name} of set hook $cls::\$$prop must not be pass-by-reference");
                }
                if ($sp->type === null && $type !== null) {
                    $this->error("Type of parameter \${$sp->name} of hook $cls::\$$prop::set must be compatible with property type");
                }
            } elseif ($kind === 'set') {
                $params = [$this->at(new A\Param('value', null, false, false, $type), $hline)];
            }
            $body = null;
            if ($this->acceptOp('=>')) {
                $e = $this->parseExpr();
                $this->endStatement();
                if ($kind === 'get') {
                    $body = [$this->at(new A\Return_($e), $hline)];
                } else {
                    // short set: the value of the expression is stored in the backing value
                    $target = $this->at(new A\PropFetch($this->at(new A\Variable('this'), $hline), $prop), $hline);
                    $body = [$this->at(new A\ExprStmt($this->at(new A\Assign($target, $e), $hline)), $hline)];
                }
            } elseif ($this->acceptOp('{')) {
                $body = $this->parseStatementsUntil(['}']);
                $this->expectOp('}');
            } else {
                $this->endStatement();
            }
            if ($isInterface && $body !== null) {
                $this->error('Property hook in interface cannot have a body');
            }
            if ($body === null && !$isInterface) {
                $abstract = true;
            }
            if ($abstract && $final) {
                $this->error('Property hook cannot be both abstract and final');
            }
            if ($final && $vis === A\Vis::PRIVATE) {
                $this->error('Property hook cannot be both final and private');
            }
            $md = $this->at(new A\MethodDecl('$' . $prop . '::' . $kind, $params, $body, $vis, false, $abstract || $isInterface, $final), $hline);
            $md->hookProp = $prop;
            $md->byRefReturn = false; // &get: compiled as a by-value get (references to hooked properties are not supported)
            $md->attrs = $this->attrsOf($hookTok);
            if ($kind === 'get') {
                $md->returnType = $type;
            }
            $hooks[$kind] = $md;
        }
        $this->hookProp = $savedHook;
        return $hooks;
    }

    /** marks a property as hooked: which hooks, and whether it is virtual (no hook uses $this->prop) */
    private function applyHooks(A\PropDecl|A\Param $p, array $hooks, string $cls): void
    {
        $prop = $p->name;
        $backed = false;
        $walk = function (mixed $n) use (&$walk, &$backed, $prop): void {
            if ($backed) {
                return;
            }
            if (is_array($n)) {
                array_walk($n, $walk);
                return;
            }
            if (!$n instanceof A\Node || $n instanceof A\Closure && !$n->isArrow) {
                return;
            }
            if ($n instanceof A\PropFetch && $n->obj instanceof A\Variable && $n->obj->name === 'this' && $n->name === $prop) {
                $backed = true;
                return;
            }
            foreach (get_object_vars($n) as $k => $v) {
                if ($k !== 'line' && $k !== 'fileIdx' && (is_array($v) || $v instanceof A\Node)) {
                    $walk($v);
                }
            }
        };
        $abstract = false;
        foreach ($hooks as $kind => $m) {
            $p->hooks[$kind] = true;
            $abstract = $abstract || $m->abstract;
            if ($m->body !== null) {
                $walk($m->body);
            }
        }
        // an abstract hook says nothing about the implementation: the property is not virtual
        $p->virtual = !$backed && !$abstract;
        if ($p instanceof A\PropDecl) {
            if ($p->abstract && !$abstract) {
                $this->error("Abstract property $cls::\$$prop must specify at least one abstract hook");
            }
            if ($abstract && !$p->abstract && $p->vis !== A\Vis::PRIVATE) {
                // abstract hooks make the property abstract (the class must be abstract)
                $p->abstract = true;
            }
            if ($p->setVis !== 0 && $p->virtual && !isset($hooks['set'])) {
                $this->error("get-only virtual property $cls::\$$prop must not specify asymmetric visibility");
            }
            if ($p->setVis !== 0 && $p->virtual && !isset($hooks['get'])) {
                $this->error("set-only virtual property $cls::\$$prop must not specify asymmetric visibility");
            }
        }
    }

    private function parseNamespace(): A\Stmt
    {
        $line = $this->next()->line;
        $name = '';
        if ($this->peek()->type === 'ident') {
            $name = ltrim($this->next()->value, '\\');
        }
        $this->inNamespace = true;
        if ($this->acceptOp('{')) {
            $this->nesting--; // namespace X { ... } holds top-level statements
            $body = $this->parseStatementsUntil(['}']);
            $this->nesting++;
            $this->expectOp('}');
            return $this->at(new A\Namespace_($name, $body), $line);
        }
        if ($name === '') {
            $this->error('Namespace declaration statement has to be the very first statement or after any declare call in the script');
        }
        $this->endStatement();
        return $this->at(new A\Namespace_($name, null), $line);
    }

    private function parseUse(): A\Stmt
    {
        $line = $this->next()->line;
        $kind = 'class';
        if ($this->isKw('function') || $this->isKw('const')) {
            $kind = strtolower($this->next()->value);
        }
        $items = [];
        do {
            $name = ltrim($this->expectIdent(), '\\');
            if ($this->acceptOp('\\')) {
                // grouped: use A\{B, C as D, function f};
                $this->expectOp('{');
                $first = true;
                while (!$this->isOp('}')) {
                    if ($this->isOp(',')) {
                        $this->error('syntax error, unexpected token ",", expecting '
                            . (!$first ? '"}"' : 'identifier or namespaced name' . ($kind === 'class' ? ' or "function" or "const"' : '')));
                    }
                    $first = false;
                    $k = $kind;
                    if ($this->isKw('function') || $this->isKw('const')) {
                        $k = strtolower($this->next()->value);
                    }
                    $sub = $this->expectIdent();
                    $alias = $this->acceptKw('as') ? $this->useAlias() : null;
                    $full = $name . '\\' . $sub;
                    $items[] = [$full, $alias ?? self::lastSegment($full), $k];
                    $this->useNameDeprecation(end($items), $line);
                    if (!$this->acceptOp(',')) {
                        break;
                    }
                }
                $this->expectOp('}');
                continue;
            }
            $alias = $this->acceptKw('as') ? $this->useAlias() : null;
            $items[] = [$name, $alias ?? self::lastSegment($name), $kind];
            $this->useNameDeprecation(end($items), $line);
        } while ($this->acceptOp(','));
        $this->endStatement();
        return $this->at(new A\Use_($items), $line);
    }

    /** the alias after `use X as`: an identifier (readonly is a keyword there, as in PHP's grammar) */
    private function useAlias(): string
    {
        if ($this->isKw('readonly')) {
            $this->error('syntax error, unexpected token "readonly", expecting identifier');
        }
        return $this->expectIdent();
    }

    /** `use ... as _ / let / is`: the deprecation PHP reports while it compiles the use statement */
    private function useNameDeprecation(array $item, int $line): void
    {
        [, $alias, $kind] = $item;
        if ($alias !== '_' && strcasecmp($alias, 'let') !== 0 && strcasecmp($alias, 'is') !== 0) {
            return;
        }
        $msg = match ($kind) {
            'class' => "Using \"$alias\" as a class name is deprecated",
            'const' => "Using \"$alias\" as a constant name is deprecated since 8.6",
            default => $alias === '_' ? null : "Using \"$alias\" as a function name is deprecated since 8.6",
        };
        if ($msg !== null) {
            Lexer::$deprecations[] = [$this->file, $line, $msg];
        }
    }

    private static function lastSegment(string $name): string
    {
        $p = strrpos($name, '\\');
        return $p === false ? $name : substr($name, $p + 1);
    }

    private function parseTry(): A\Stmt
    {
        $line = $this->next()->line;
        $this->expectOp('{');
        $body = $this->parseStatementsUntil(['}']);
        $this->expectOp('}');
        $catches = [];
        $finally = null;
        while ($this->isKw('catch')) {
            $cline = $this->next()->line;
            $this->expectOp('(');
            $typeTok = $this->peek();
            $types = [$this->expectIdent()];
            while ($this->acceptOp('|')) {
                $types[] = $this->expectIdent();
            }
            $var = $this->peek()->type === 'var' ? $this->expectVar() : null;
            $this->expectOp(')');
            $this->expectOp('{');
            $cbody = $this->parseStatementsUntil(['}']);
            $this->expectOp('}');
            foreach ($types as $ct) {
                if (in_array(strtolower($ct), ['self', 'parent', 'static'], true)) {
                    $this->error('Bad class name in the catch statement', $typeTok);
                }
            }
            $catches[] = $this->at(new A\CatchClause($types, $var, $cbody), $cline);
        }
        if ($this->acceptKw('finally')) {
            $this->expectOp('{');
            $finally = $this->parseStatementsUntil(['}']);
            $this->expectOp('}');
        }
        if (!$catches && $finally === null) {
            $this->error('Cannot use try without catch or finally');
        }
        return $this->at(new A\Try_($body, $catches, $finally), $line);
    }

    /** @return A\Expr[] */
    private function parseInterpParts(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            if ($part[0] === 's') {
                $out[] = new A\StrLit($part[1]);
                continue;
            }
            $lexer = new Lexer($part[1], $this->file, true, $part[2]);
            $sub = new Parser($lexer->tokenize(), $this->file);
            $out[] = $sub->parseStandaloneExpr();
        }
        return $out;
    }
}
