# Architecture

```
.tpl ─► Tpl ─┐
              ├─► PHP ──► Lexer ──► Parser ──► AST ──► Resolver ──► CodeGen ──► C ──► cc ──► binary
.php ─────────┘                                                                + runtime (libphpn.a)
```

| Layer | File | Purpose |
|---|---|---|
| Templates | `src/Dialect/Tpl.php` | `.tpl` → PHP class (component or HTML render) |
| Bootstrap | `src/Dialect/Bootstrap.php` | project mode: wires `views/`, page/template/controller/middleware registries, `routes/web.php` + `routes/api.php`, `config/*.php` + `.env` loading, `lang/*.json` |
| Generators | `src/Scaffold.php` | `phpn new`, `make:*` |
| Lexer | `src/Lexer.php` | tokens: `<?php`/`?>`, interpolation, heredoc |
| Parser | `src/Parser.php` | Pratt parser, PHP 8 precedence |
| AST | `src/Ast.php` | nodes |
| Resolver | `src/Resolver.php` | namespace names, inlining `include/require` |
| CodeGen | `src/Compiler/CodeGen.php` | AST → C; scopes, closures, type inference |
| ClassGen | `src/Compiler/ClassGen.php`, `ClassInfo.php` | class model, methods, `try/catch` |
| Builtins | `src/Compiler/Builtins.php` | table of standard functions |
| Prelude | `src/prelude.php` | `Exception` and other classes, written in PHP |
| Driver | `src/Driver.php` | pipeline, modules, targets, runtime cache |
| Packages | `src/Packages.php` | PSR-4, `phpn install` |
| Runtime | `runtime/*.c` | values, GC, objects, stdlib, UI backends |
| Libraries | `lib/*.php` | UI, View, HTTP, Fetch, Web, i18n — written in PHP |

To inspect generated code: `phpn emit-php views/pages/Home.tpl`, `phpn emit-c app.php`.
