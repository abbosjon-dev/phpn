# Arxitektura

```
.tpl ─► Tpl ─┐
              ├─► PHP ──► Lexer ──► Parser ──► AST ──► Resolver ──► CodeGen ──► C ──► cc ──► binary
.php ─────────┘                                                                + runtime (libphpn.a)
```

| Qatlam | Fayl | Vazifasi |
|---|---|---|
| Shablonlar | `src/Dialect/Tpl.php` | `.tpl` → PHP klass (komponent yoki HTML render) |
| Bootstrap | `src/Dialect/Bootstrap.php` | loyiha rejimi: `views/` ni ulash, sahifa/shablon/kontroller reyestrlari, `lang/*.json` |
| Generatorlar | `src/Scaffold.php` | `phpn new`, `make:*` |
| Lexer | `src/Lexer.php` | tokenlar: `<?php`/`?>`, interpolatsiya, heredoc |
| Parser | `src/Parser.php` | Pratt-parser, PHP 8 ustuvorligi |
| AST | `src/Ast.php` | tugunlar |
| Resolver | `src/Resolver.php` | namespace nomlari, `include/require` ni ochish |
| CodeGen | `src/Compiler/CodeGen.php` | AST → C; sohalar, closure'lar, tur chiqarish |
| ClassGen | `src/Compiler/ClassGen.php`, `ClassInfo.php` | klass modeli, metodlar, `try/catch` |
| Builtins | `src/Compiler/Builtins.php` | standart funksiyalar jadvali |
| Prelude | `src/prelude.php` | `Exception` va boshqa klasslar — PHP'da |
| Driver | `src/Driver.php` | quvur, modullar, target'lar, runtime keshi |
| Paketlar | `src/Packages.php` | PSR-4, `phpn install` |
| Runtime | `runtime/*.c` | qiymatlar, GC, obyektlar, stdlib, UI backend'lar |
| Kutubxonalar | `lib/*.php` | UI, View, HTTP, Fetch, Web, i18n — PHP'da yozilgan |

Kod generatsiyasini ko'rish: `phpn emit-php views/pages/Bosh.tpl`, `phpn emit-c app.php`.
