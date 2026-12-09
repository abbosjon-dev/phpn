# Install from a release

Every [GitHub release](https://github.com/abbosjon-dev/phpn/releases) ships the phpn toolchain as
`phpn-<version>.tar.gz` and `phpn-<version>.zip`, with a `SHA256SUMS` file. The archive holds what `phpn` needs to
build programs: `bin/phpn`, the compiler (`src/`), the C runtime (`runtime/`), the PHP libraries (`lib/`), the
project templates of `phpn new`, the helper scripts of `tools/` that phpn commands run, and the VS Code extension
(`editors/vscode`). It is plain PHP and C source: the same archive works on Linux, macOS and Windows (WSL).

To work on phpn itself, run the test suite or host the [playground](deploy/playground.md), use a git clone instead
(see [Installation and first program](getting-started.md)).

## Requirements

PHP 8.1+ (with the `mbstring` extension) runs the compiler; a C compiler (GCC or Clang) builds the programs. The
libraries for `preg_*`, PDO, HTTPS and the Linux UI, and the toolchains of the other targets (Android NDK, mingw-w64,
Emscripten, Xcode), are the same as for a clone: see [Requirements](getting-started.md#requirements).

## Download and check

```bash
v=0.1.0
curl -LO https://github.com/abbosjon-dev/phpn/releases/download/v$v/phpn-$v.tar.gz
curl -LO https://github.com/abbosjon-dev/phpn/releases/download/v$v/SHA256SUMS
sha256sum --check --ignore-missing SHA256SUMS     # macOS: shasum -a 256 --check --ignore-missing SHA256SUMS
```

## Unpack and put `phpn` on the PATH

```bash
sudo tar -C /opt -xzf phpn-$v.tar.gz                 # /opt/phpn-0.1.0
sudo ln -sf /opt/phpn-$v/bin/phpn /usr/local/bin/phpn
phpn --version                                      # phpn 0.1.0 (PHP 8.6.0)
phpn doctor                                         # what is missing for each target, with the command to fix it
```

Any directory works (for example `~/.local/phpn-0.1.0` with a link in `~/.local/bin`). phpn finds its files next to
`bin/phpn`, through the link, and keeps its build cache in `~/.cache/phpn` (`PHPN_CACHE` moves it), so the
installation directory can be read-only.

The first build compiles the runtime for the target and caches it, which takes a few seconds; later builds reuse it:

```bash
phpn run /opt/phpn-$v/examples/hello.php
phpn new my-app && cd my-app && phpn run
```

## Upgrade

Unpack the new version next to the old one and point the link at it. The build cache is keyed by the runtime's
content, so the old and the new version do not mix their objects.

## What the archive leaves out

The tests, the documentation sources, the examples other than `examples/hello.php`, the benchmarks and the
playground service (`phpn playground`, `phpn deploy:playground`) are only in the git repository.

The release also attaches the Tasks example built for each target (`tasks-*`) and its update feed (`feed.json`);
they are not needed to use phpn.
