<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, "phpn requires PHP 8.1+ to run the compiler\n");
    exit(1);
}

require_once __DIR__ . '/Lexer.php';
require_once __DIR__ . '/Ast.php';
require_once __DIR__ . '/Parser.php';
require_once __DIR__ . '/NameResolver.php';
require_once __DIR__ . '/Resolver.php';
require_once __DIR__ . '/AttrLower.php';
require_once __DIR__ . '/Compiler/Builtins.php';
require_once __DIR__ . '/Compiler/AstExport.php';
require_once __DIR__ . '/Compiler/ClassInfo.php';
require_once __DIR__ . '/Compiler/ClassGen.php';
require_once __DIR__ . '/Compiler/TypeGen.php';
require_once __DIR__ . '/Compiler/PropCheck.php';
require_once __DIR__ . '/Compiler/TypeInfer.php';
require_once __DIR__ . '/Compiler/NumGen.php';
require_once __DIR__ . '/Compiler/OwnVars.php';
require_once __DIR__ . '/Compiler/CodeGen.php';
require_once __DIR__ . '/Dialect/Bootstrap.php';
require_once __DIR__ . '/Dialect/Tpl.php';
require_once __DIR__ . '/Dialect/Styles.php';
require_once __DIR__ . '/Packages.php';
require_once __DIR__ . '/BuildHooks.php';
require_once __DIR__ . '/Pkg/Semver.php';
require_once __DIR__ . '/Pkg/Repository.php';
require_once __DIR__ . '/Pkg/Solver.php';
require_once __DIR__ . '/Pkg/Manager.php';
require_once __DIR__ . '/WasmSpill.php';
require_once __DIR__ . '/Driver.php';
require_once __DIR__ . '/Scaffold.php';
