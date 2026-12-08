# Packages

phpn has a package manager that speaks Composer: it installs packages from [Packagist](https://packagist.org) (or your
own repositories), resolves their dependencies, locks the exact versions, and compiles the packages ahead of time into
your binary. There is no autoloader at run time: the classes your program uses are found at compile time.

```bash
phpn add brick/math                 # newest stable version, writes "brick/math": "^1.0"
phpn add vlucas/phpdotenv:^5.6      # with a constraint
phpn add phpunit/phpunit --dev      # require-dev
phpn remove brick/math
phpn update                         # newest versions the constraints allow
phpn update vlucas/phpdotenv        # only this package (wildcards: "symfony/*")
phpn install                        # exactly what phpn.lock says (CI, a fresh checkout)
phpn install --no-dev               # without require-dev packages
phpn outdated                       # locked packages that have newer versions
```

```php
<?php
require __DIR__ . '/vendor/autoload.php';   // optional: ignored by phpn, used when you run the file with PHP

use Brick\Math\BigInteger;

echo BigInteger::of(2)->power(100), "\n";
```

```bash
phpn build main.php     # brick/math is compiled into ./main
php main.php            # the same program with PHP, through the generated vendor/autoload.php
```

## phpn.json

`phpn.json` uses Composer's fields; a project with only a `composer.json` works too (phpn then edits `composer.json`).

```json
{
  "name": "me/app",
  "autoload": { "psr-4": { "App\\": "app/" } },
  "require": {
    "brick/math": "^1.0",
    "ramsey/uuid": "^4.7",
    "me/text": { "path": "../text-lib" },
    "me/util": { "git": "https://github.com/me/util", "ref": "v1.2" }
  },
  "require-dev": { "me/testkit": "^0.3" },
  "minimum-stability": "stable",
  "prefer-stable": true,
  "repositories": [
    { "type": "composer", "url": "https://packages.example.com" },
    { "type": "vcs", "url": "https://github.com/me/fork-of-lib" },
    { "type": "path", "url": "../libs/*" }
  ],
  "config": { "platform": { "php": "8.4" } }
}
```

### Constraints

| Constraint | Means |
|---|---|
| `^1.2` | `>=1.2.0 <2.0.0` (for `0.x`: `^0.3` is `>=0.3.0 <0.4.0`) |
| `~1.2` / `~1.2.3` | `>=1.2 <2.0` / `>=1.2.3 <1.3.0` |
| `1.2.*`, `*` | wildcards |
| `>=1.0 <2.0`, `>=1.0, <2.0`, `!=1.5` | comparisons; space or comma = and |
| `^1.0 \|\| ^2.0` | or |
| `1.0 - 2.0` | hyphen range (`>=1.0.0 <2.1`) |
| `1.2.3` | exact |
| `dev-main` | a branch (from a `vcs` repository, or Packagist's `~dev` metadata) |
| `^2.0@beta`, `dev-main as 1.0.x-dev` | stability flag; inline alias (the alias is ignored) |

Only stable versions are chosen unless `minimum-stability` or a flag (`@beta`, `@dev`, an explicit `-RC1` in the
constraint) allows more. Branch aliases (`extra.branch-alias`) are understood, so `^3.0@dev` can pick `dev-main` when it
is aliased to `3.x-dev`. `phpn add` without a constraint writes `^major.minor` of the version it chose.

### Platform requirements

`php`, `ext-*`, `lib-*` and `composer-*` requirements are not installed. When a package needs an extension phpn does
not implement (for example `ext-gmp`, `ext-intl`, `ext-filter`), `phpn add`/`update` print a warning: the package
installs, and only the code paths that call into the extension fail. `php` requirements are checked against the PHP
version phpn-built programs report, 8.6.0 (`PHP_VERSION`), not against the PHP that runs phpn: a package release that
needs a newer PHP is skipped for an older one that fits. Set `"config": {"platform": {"php": "8.3"}}` to resolve for
another version instead, for example to keep package versions that also run on an older PHP (as Composer does).

## Repositories

Repositories are searched in the order written, before Packagist; the first repository that has a package is used for
all its versions (as Composer's canonical repositories).

| Type | Example | Notes |
|---|---|---|
| `composer` | `{"type": "composer", "url": "https://repo.example.com"}` | `packages.json` with a `metadata-url` (the p2 API, as Packagist) or with the packages inline. The `url` can be a local directory or `file://` |
| `package` | `{"type": "package", "package": {"name": "a/b", "version": "1.0.0", "dist": {...}}}` | versions written out in `phpn.json` |
| `path` | `{"type": "path", "url": "../libs/*", "options": {"symlink": true}}` | local directories with a `composer.json`; symlinked into `vendor/` (copied with `"symlink": false`); the version is `version` from its `composer.json`, else `dev-main` |
| `vcs` / `git` | `{"type": "vcs", "url": "https://github.com/me/lib"}` | tags become versions, branches `dev-<branch>` |
| — | `{"packagist.org": false}` | turn Packagist off |

The older per-package forms still work: `{"path": "../lib"}` and `{"git": "https://...", "ref": "v1.2"}` in `require`.

## phpn.lock

`phpn.lock` has the layout of `composer.lock`: every package with its exact `version`, `source` and `dist`
(`reference`, `shasum`), `require`, `autoload`, plus `content-sha256` — a SHA-256 over the installed files. `phpn install`
checks it, so a re-tagged or tampered release is an error instead of a silent change. The `content-hash` at the top
covers the requirements in `phpn.json`; when you edit `phpn.json` by hand, `phpn install` resolves again, keeping the
locked versions where they still fit. Commit `phpn.lock`. A project with a `composer.lock` and no `phpn.lock` is installed with the versions from `composer.lock`.

Packages are recorded in `vendor/phpn-installed.json`; `install`, `update` and `remove` also delete the packages that are
no longer locked.

## Downloads

Dist archives (zip) are used when they can be downloaded; otherwise phpn takes the package's git `source` and makes the
same archive with `git archive` (the export-ignore rules apply, so the files — and `content-sha256` — are the same as in
the GitHub zip). A `dist.shasum` is verified when the repository provides one.

### Cache and offline use

Metadata, archives and git mirrors are kept in `~/.cache/phpn/packages` (`PHPN_PACKAGES_CACHE`, or
`$XDG_CACHE_HOME/phpn/packages`). Metadata is revalidated with `If-Modified-Since`; when the network is down the cached
copy is used. `PHPN_OFFLINE=1` uses only the cache. `GITHUB_TOKEN` is sent to `api.github.com` for higher rate limits.
HTTPS goes through `HTTPS_PROXY` when it is set.

## How packages are compiled

At compile time phpn reads the autoload rules of the project and of every package in `vendor/` (`psr-4`, `psr-0`,
`classmap`, `files`; also the maps a `composer install` writes in `vendor/composer/`). Class names the program uses but
does not declare are mapped to files, and those files are compiled in; `files` entries are always included, in
dependency order, each like a `require_once`. `require 'vendor/autoload.php'` is ignored by a phpn build.

Package code is compiled with a few allowances, because libraries carry code for other PHP versions and extensions:

- Feature checks are folded at compile time: `function_exists('mb_strlen')` (true for the functions phpn implements),
  `extension_loaded('gmp')`, `defined('PHP_EOL')`, `PHP_VERSION_ID >= 80400` (phpn reports PHP 8.6, `PHP_VERSION_ID` 80600). The branches that
  cannot run are dropped, so for example `symfony/polyfill-*` define only the functions phpn lacks.
- A method or function that phpn cannot compile — it names a class or function that does not exist, or uses something
  the compiler does not support — is replaced by one that throws `Error` with the reason when called. The build prints
  `note: N package method(s) could not be compiled`; `phpn build -v` lists them.
- A call to an undefined function throws `Error` when reached.
- An `include` with a path computed at run time compiles in the files the path can name, found from the path
  pattern and from `extra.phpn.include` globs (in the project's `phpn.json` or a package's `composer.json`); `eval()`
  runs code compiled in at build time, such as twig templates. See
  [eval() and dynamic include](../language/eval-include.md).

### Tested packages

These build and print the same as PHP (8.6) for a test program: `brick/math`, `ramsey/uuid` (with `brick/math` and
`ramsey/collection`), `ramsey/collection`, `vlucas/phpdotenv` (with `phpoption/phpoption`,
`graham-campbell/result-type` and `symfony/polyfill-ctype`, `-mbstring`, `-php80`), `league/csv` (reader, writer,
statements, stream filters), `monolog/monolog` (loggers, handlers, formatters, processors), `nikic/fast-route`,
`symfony/string`, `symfony/yaml`, `nesbot/carbon` (with `symfony/translation`: `diffForHumans`, `isoFormat`,
`translatedFormat` in other locales; its `Lang/*.php` files are compiled in) and `twig/twig` (templates from
`templates/` are compiled at build time: inheritance, blocks, macros, includes, loops, filters, autoescape).

Known gaps:

- `nesbot/carbon` compiles in all of its 800+ locale files by default, which adds minutes to the build; list the
  locales you use in `extra.phpn.include` (`"vendor/nesbot/carbon/src/Carbon/Lang/{en,de}.php"`). Its mixins
  (`Carbon::mixin()`) are not available.
- `twig/twig`: templates created at run time (`createTemplate()`, loaders that read a database) cannot be rendered.
- Not available: attributes through Reflection (`ReflectionAttribute`, `ReflectionEnum`), `Transliterator`,
  `Normalizer`, `Random\Randomizer`; methods using them become stubs that throw `Error`.

Examples: `examples/project`, `examples/text-lib`.
