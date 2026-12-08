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
        '.' => [15, false],
        '<<' => [16, false], '>>' => [16, false],
        '+' => [17, false], '-' => [17, false],
        '*' => [18, false], '/' => [18, false], '%' => [18, false],
        // 19: '!' operand, 20: unary - + ~ cast, 21: **
        '**' => [21, true],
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
    private int $anonCount = 0;

    private function fcc(A\Expr $call): A\Expr
    {
        if (!$this->fccPending) {
            return $call;
        }
        $this->fccPending = false;
        return $this->at(new A\FirstClassCallable($call), $call->line);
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
        $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting \";\"");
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

        if ($tok->type === 'ident') {
            $kw = strtolower($tok->value);
            if ($this->isOp(':', 1) && !in_array($kw, ['default', 'else', 'case'], true)) {
                // label for goto
                $this->p += 2;
                return $this->at(new A\Label($tok->value), $line);
            }
            switch ($kw) {
                case 'goto':
                    $this->p++;
                    $label = $this->next();
                    if ($label->type !== 'ident') {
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
                        return $this->parseFunctionDecl();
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
                        $name = $this->expectIdent();
                        $this->expectOp('=');
                        $consts[] = [$name, $this->parseExpr()];
                    } while ($this->acceptOp(','));
                    $this->endStatement();
                    return $this->at(new A\ConstDecl($consts), $line);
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
                case 'try':
                    return $this->parseTry();
                case 'declare':
                    $this->p++;
                    $this->expectOp('(');
                    while (!$this->isOp(')') && $this->peek()->type !== 'eof') {
                        if ($this->isKw('strict_types') && $this->isOp('=', 1) && $this->peek(2)->type === 'int') {
                            $this->strictTypes = $this->peek(2)->value === 1;
                        }
                        $this->p++;
                    }
                    $this->expectOp(')');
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

    /** @return A\Stmt[] */
    private function parseStatementsUntil(array $endOps, array $endKws = []): array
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
        $name = $this->expectIdent();
        $params = $this->parseParams();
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
            $promote = 0;
            $promoteRo = false;
            while (true) {
                if ($this->acceptKw('public')) {
                    $promote = A\Vis::PUBLIC;
                } elseif ($this->acceptKw('protected')) {
                    $promote = A\Vis::PROTECTED;
                } elseif ($this->acceptKw('private')) {
                    $promote = A\Vis::PRIVATE;
                } elseif ($this->acceptKw('readonly')) {
                    $promoteRo = true;
                    $promote = $promote ?: A\Vis::PUBLIC;
                } else {
                    break;
                }
            }
            $type = $this->parseOptionalType();
            $byRef = $this->acceptOp('&');
            $variadic = $this->acceptOp('...');
            $name = $this->expectVar();
            $default = $this->acceptOp('=') ? $this->parseExpr() : null;
            $params[] = $this->at(new A\Param($name, $default, $byRef, $variadic, $type, $promote, $promoteRo), $line);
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
                if (19 < $minBp) {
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
                    return $this->at(new A\Unary('!', $this->parseExpr(19)), $line);
                case '-':
                case '+':
                case '~':
                    $this->p++;
                    $operand = $this->parseExpr(20);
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
                    return $this->at(new A\Silence($this->parseExpr(20)), $line);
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
                        return $this->at(new A\Cast(self::CASTS[strtolower($t1->value)], $this->parseExpr(20)), $line);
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
                return $this->at(new A\Clone_($this->parseUnary()), $line);
            }
        }
        return $this->parsePostfix($this->parsePrimary());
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
                    || $e instanceof A\MethodCall || $e instanceof A\StaticCall)) {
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
        while (!$this->isOp(')')) {
            $line = $this->peek()->line;
            $argName = null;
            if ($this->peek()->type === 'ident' && $this->isOp(':', 1) && !$this->isOp('::', 1)) {
                $argName = $this->next()->value; // named argument: name: value
                $this->p++;
            }
            if ($this->acceptOp('...')) {
                if ($this->isOp(')') && $args === []) {
                    $this->expectOp(')');
                    $this->fccPending = true;
                    return [];
                }
                $args[] = $this->at(new A\Arg($this->parseExpr(), true), $line);
            } else {
                $args[] = $this->at(new A\Arg($this->parseExpr(), false, $argName), $line);
            }
            if (!$this->acceptOp(',')) {
                break;
            }
        }
        $this->expectOp(')');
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
                        $this->error('Cannot use isset() on the result of an expression');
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
                return $this->parseClosure($kw === 'fn', false, $line);
            case '__line__':
                return $this->at(new A\IntLit($line), $line);
            case '__file__':
                return $this->at(new A\StrLit((string)(realpath($this->file) ?: $this->file)), $line);
            case '__dir__':
                return $this->at(new A\StrLit(dirname((string)(realpath($this->file) ?: $this->file))), $line);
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
                    return $this->parseClosure($isArrow, true, $line);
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
        $this->error("syntax error, unexpected {$tok->describe()}, expecting identifier or variable");
    }

    /** The part after `Class::` */
    private function parseStaticMember(string|A\Expr $class, int $line): A\Expr
    {
        $tok = $this->peek();
        if ($tok->type === 'var') {
            $this->p++;
            if ($this->isOp('(')) {
                // Foo::$name(...): a static method whose name is in $name, called as the callable [Foo::class, $name]
                $cls = is_string($class) ? $this->at(new A\ClassConstFetch($class, 'class'), $line) : $class;
                $name = $this->at(new A\Variable($tok->value), $line);
                $callable = $this->at(new A\ArrayLit([new A\ArrayItem(null, $cls), new A\ArrayItem(null, $name)]), $line);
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
                $this->error('syntax error, unexpected token, expecting "("');
            }
            $cls = is_string($class) ? $this->at(new A\ClassConstFetch($class, 'class'), $line) : $class;
            $callable = $this->at(new A\ArrayLit([new A\ArrayItem(null, $cls), new A\ArrayItem(null, $name)]), $line);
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
        if ($this->acceptKw('class')) {
            // anonymous class: named "class@anonymous" (the part after NUL is only for internal disambiguation)
            $args = $this->isOp('(') ? $this->parseArgs() : [];
            $decl = $this->parseClass("class@anonymous\0" . $this->file . ':' . $line . '#' . (++$this->anonCount));
            // PHP: "ParentClass@anonymous" or "Interface@anonymous" or "class@anonymous"
            $base = $decl->parent ?? ($decl->interfaces[0] ?? 'class');
            $decl->name = ltrim($base, '\\') . '@anonymous' . substr($decl->name, strlen('class@anonymous'));
            $n = $this->at(new A\New_($decl->name, $args), $line);
            $n->anonClass = $decl;
            return $n;
        }
        $class = $this->parseClassRef();
        $args = $this->isOp('(') ? $this->parseArgs() : [];
        if ($this->fccPending) {
            $this->error('Cannot create Closure for new expression');
        }
        return $this->at(new A\New_($class, $args), $line);
    }

    private function parseClass(?string $anonName = null): A\ClassDecl
    {
        $line = $this->peek()->line;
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
                $flags |= A\ClassDecl::ABSTRACT;
            } elseif ($this->acceptKw('final')) {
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
        if ($isEnum && $this->acceptOp(':')) {
            $enumType = strtolower($this->expectIdent());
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
            if ($isEnum && $this->acceptKw('case')) {
                $cname = $this->expectIdent();
                $cval = $this->acceptOp('=') ? $this->parseExpr() : null;
                $cases[] = [$cname, $cval, $mline];
                $this->endStatement();
                continue;
            }
            $mods = [];
            while ($this->peek()->type === 'ident' && in_array(strtolower($this->peek()->value), self::MODIFIERS, true)
                && !($this->isOp('(', 1))) {
                $mods[] = strtolower($this->next()->value);
            }
            $vis = in_array('private', $mods, true) ? A\Vis::PRIVATE : (in_array('protected', $mods, true) ? A\Vis::PROTECTED : A\Vis::PUBLIC);
            $isStatic = in_array('static', $mods, true);
            if ($this->acceptKw('const')) {
                // optional type: const int X = 1;
                if ($this->peek()->type === 'ident' && $this->peek(1)->type === 'ident') {
                    $this->p++;
                }
                do {
                    $cname = $this->expectIdent();
                    $this->expectOp('=');
                    $consts[] = $this->at(new A\ClassConst($cname, $this->parseExpr(), $vis), $mline);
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
                $methods[] = $md;
                continue;
            }
            // property: [type] $name [= value], ...
            $type = null;
            if ($this->peek()->type !== 'var') {
                $type = $this->parseOptionalType();
                if ($type === null) {
                    $this->error("syntax error, unexpected {$this->peek()->describe()} in class body");
                }
            }
            if ($mods === []) {
                $this->error("syntax error, unexpected {$this->peek()->describe()}, expecting \"function\" or \"const\"");
            }
            $readonly = in_array('readonly', $mods, true) || ($flags & A\ClassDecl::READONLY);
            do {
                $pline = $this->peek()->line;
                $pname = $this->expectVar();
                $default = $this->acceptOp('=') ? $this->parseExpr() : null;
                $props[] = $this->at(new A\PropDecl($pname, $default, $vis, $isStatic, $readonly, $type), $pline);
            } while ($this->acceptOp(','));
            $this->endStatement();
        }
        $cd = $this->at(new A\ClassDecl($name, $parent, $interfaces, $flags, $consts, $props, $methods), $line);
        $cd->traits = $traits;
        $cd->traitRules = $traitRules;
        $cd->cases = $cases;
        $cd->enumType = $enumType;
        return $cd;
    }

    private function parseNamespace(): A\Stmt
    {
        $line = $this->next()->line;
        $name = '';
        if ($this->peek()->type === 'ident') {
            $name = ltrim($this->next()->value, '\\');
        }
        if ($this->acceptOp('{')) {
            $body = $this->parseStatementsUntil(['}']);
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
                while (!$this->isOp('}')) {
                    $k = $kind;
                    if ($this->isKw('function') || $this->isKw('const')) {
                        $k = strtolower($this->next()->value);
                    }
                    $sub = $this->expectIdent();
                    $alias = $this->acceptKw('as') ? $this->expectIdent() : null;
                    $full = $name . '\\' . $sub;
                    $items[] = [$full, $alias ?? self::lastSegment($full), $k];
                    if (!$this->acceptOp(',')) {
                        break;
                    }
                }
                $this->expectOp('}');
                continue;
            }
            $alias = $this->acceptKw('as') ? $this->expectIdent() : null;
            $items[] = [$name, $alias ?? self::lastSegment($name), $kind];
        } while ($this->acceptOp(','));
        $this->endStatement();
        return $this->at(new A\Use_($items), $line);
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
            $types = [$this->expectIdent()];
            while ($this->acceptOp('|')) {
                $types[] = $this->expectIdent();
            }
            $var = $this->peek()->type === 'var' ? $this->expectVar() : null;
            $this->expectOp(')');
            $this->expectOp('{');
            $cbody = $this->parseStatementsUntil(['}']);
            $this->expectOp('}');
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
