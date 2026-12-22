<?php
// The PHP side of phpn's eval() interpreter (module 'interp' in src/Driver.php, docs/language/eval-include.md):
// phpn's own lexer, parser and name resolver, compiled into the program by phpn, turn the code eval() gets at run
// time into the same AST the compiler uses. runtime/mod_interp.c walks that AST: it runs the code in the scope of the
// eval() call and calls the program's compiled functions, methods and classes directly.

require_once __DIR__ . '/../src/Lexer.php';
require_once __DIR__ . '/../src/Ast.php';
require_once __DIR__ . '/../src/Parser.php';
require_once __DIR__ . '/../src/NameResolver.php';
require_once __DIR__ . '/../src/Compiler/AstExport.php';

/** the message of a failed assert() without a description in eval()'d code: "assert($a > 0)" */
function __phpn_interp_assert_text(\Phpn\Ast\Expr $e): string
{
    return 'assert(' . \Phpn\Compiler\AstExport::expr($e) . ')';
}

/**
 * Parses code given to eval() (it starts in PHP mode) and resolves its names (eval()'d code starts in the global
 * namespace). A syntax error becomes a ParseError, as in PHP.
 * @return \Phpn\Ast\Stmt[]
 */
function __phpn_interp_parse(string $code): array
{
    try {
        $tokens = (new \Phpn\Lexer('<?php ' . $code, "eval()'d code"))->tokenize();
        $stmts = (new \Phpn\Parser($tokens, "eval()'d code"))->parseProgram();
        return (new \Phpn\NameResolver("eval()'d code"))->resolve($stmts);
    } catch (\Phpn\CompileError $e) {
        // the modifier checks of PHP's parser throw a CompileError, the other errors a ParseError
        $msg = $e->getMessage();
        $err = str_contains($msg, 'modifier') && !str_starts_with($msg, 'syntax error') ? new \CompileError($msg) : new \ParseError($msg);
        $line = $e->srcLine;
        if ($line > 0) {
            (function () use ($line) { $this->line = $line; })->call($err);
        }
        throw $err;
    }
}
