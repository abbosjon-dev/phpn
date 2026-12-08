# Profiling and doctor

## `phpn profile`

```bash
phpn profile main.php                  # build, run, write main.profile.folded + main.profile.html, print the top table
phpn profile main.php -- --input big.json   # program arguments after --
phpn profile main.php -o /tmp/run1 --hz 1999 --top 30
```

`phpn profile` builds the program normally (`-O2`, no debug info) and runs it with `PHPN_PROFILE` set. It then
writes:

- **`<prefix>.html`**: a self-contained page with no external files. It holds a flame graph (inline SVG; click a
  frame to zoom, hover for the sample count), the top functions by self time, and the hottest source lines.
  It follows the system's dark mode.
- **`<prefix>.folded`**: folded stacks (`{main};handle;Parser->parse 23`), the input format of
  [flamegraph.pl](https://github.com/brendangregg/FlameGraph), [speedscope](https://www.speedscope.app/) and
  [inferno](https://github.com/jonhoo/inferno).
- **a table on stderr**:

```text
phpn profile: blog.php, 0.50s wall
117 samples

  self   total   function
   41.9%  41.9%  Lexer::tokens
   25.6%  25.6%  Markdown->escape
   13.7%  81.2%  Markdown->toHtml
    6.0%   6.0%  checksum
    4.3%  94.0%  generate

  self    line
   25.6%  blog.php:8  (Lexer::tokens)
   24.8%  blog.php:34  (Markdown->escape)
   16.2%  blog.php:9  (Lexer::tokens)
```

![Flame graph](../screenshots/profile-flamegraph.png)

## `PHPN_PROFILE`: any binary

Every native phpn binary (Linux, macOS, Android) contains the sampler. It is off unless the variable is set, and
then costs nothing: one `getenv()` at startup.

```bash
phpn build server.php -o server
PHPN_PROFILE=/tmp/server.folded ./server      # ... send traffic, then stop it (Ctrl+C or a normal exit)
```

When the variable is set, the program:

1. installs a `SIGPROF` handler and a `setitimer(ITIMER_PROF)` timer;
2. on each tick, walks phpn's frame stack (the same one that produces PHP stack traces) and counts the stack in a
   preallocated call tree, along with the current PHP line;
3. at exit, writes `/tmp/server.folded` and `/tmp/server.folded.lines` (`count  function  file:line`).

The signal handler does not allocate memory or take locks. `PHPN_PROFILE_HZ` sets the timer rate (default 997).
The kernel's timer tick (often 250 Hz) caps the effective rate, so run the program for at least a second.

To turn the files into the flame graph page and the table, run `phpn profile --from /tmp/server.folded`. That writes
`/tmp/server.html`, or the path you give with `-o prefix`. You can also open the `.folded` file in speedscope.

## GC statistics

```bash
PHPN_GC_STATS=1 ./app
[gc] runs=14 time=3.2ms max_pause=0.61ms avg_pause=0.23ms live=812KB peak=2304KB pages=40 large=2 p50=0.19ms p99=0.61ms mark=3.0ms
```

At exit the program prints one line to stderr: the number of collections, their total time, the longest and
average pauses, the live and peak heap, the heap pages and the large allocations, then the median and 99th
percentile pause and the part of the total time spent marking (the rest is sweeping). `PHPN_GC_THREADS=N` sets the
number of threads that mark big heaps (see [Runtime: memory](../internals/runtime.md#memory)). `PHPN_GC_DEBUG=1` prints the same
line.

With `PHPN_GC=incremental` ([Runtime: incremental mode](../internals/runtime.md#incremental-mode)) every marking step
and final pause counts as a pause, and a second line follows:

```
[gc] incremental: collections=9 steps=412 max_step=1.10ms max_final=2.85ms traps=15130
```

the number of incremental cycles, of marking steps, the longest step and the longest final pause, and the number of
write-barrier traps (first stores into a write-protected 16 KB grain). `PHPN_GC_STATS=2` also prints each pause as it
happens (`[gc] pause step 0.840ms heap=61234KB`), which shows where in the run the long ones come from.

With `PHPN_GC=generational` or `generational+incremental` ([Runtime: generational mode](../internals/runtime.md#generational-mode))
minor collections count as pauses too, and another line follows:

```
[gc] generational: minor=82 major=5 max_minor=1.35ms promoted=14051KB traps=10082
```

the number of minor and major collections, the longest minor pause, the bytes the minor collections promoted to the
old generation, and the write-barrier traps (`[gc] pause minor` with `PHPN_GC_STATS=2`).

## Limits

- Samples are attributed to PHP functions. Time spent in the C runtime, such as `preg_*`, `json_encode` or the
  GC, counts toward the PHP function that called it.
- Closures appear as `{closure}` (`Template->{closure}` inside a method).
- Windows and web builds do not contain the sampler. Profile the native build of the same code instead.

## `phpn doctor`

`phpn doctor` checks everything the build targets need. Each problem is printed with the exact command that
fixes it on this machine (apt, dnf, pacman, apk, zypper or brew):

```text
$ phpn doctor
TARGET   CHECK                     DETAIL
all      php                 ok    8.3.6 (/usr/bin/php8.3)
all      php extensions      ok    tokenizer, json, mbstring

native   C compiler          ok    /usr/bin/cc 13.3.0
native   pcre2               ok    -lpcre2-8 — preg_* (always linked)
native   sqlite3             ok    -lsqlite3 — PDO 'sqlite:' and db()
native   libcurl             warn  cannot compile/link with -lcurl — needed for curl_*() and https:// in http()
                                   fix: sudo apt-get install -y libcurl4-openssl-dev
native   debugger            ok    gdb (/usr/bin/gdb) — phpn debug / phpn dap

web      emscripten (emcc)   ok    /opt/emsdk/upstream/emscripten/emcc 4.0.1
...
android  NDK                 FAIL  default /root/android/android-ndk-r27c not found
                                   fix: curl -LO https://dl.google.com/android/repository/android-ndk-r27c-linux.zip && unzip -q ...
android  pcre2 (android-arm64)  warn  missing ~/.cache/phpn/android-arm64/pcre2/libpcre2-8.a — preg_*
                                   fix: curl -LO .../pcre2-10.44.tar.bz2 && tar xf pcre2-10.44.tar.bz2 && PHPN_TARGET=android-arm64 tools/build-pcre2-android.sh pcre2-10.44
```

| Target | Checks |
|---|---|
| all | PHP version (8.1+), the `tokenizer`, `json` and `mbstring` extensions |
| `native` | C compiler (`$CC`, cc, gcc, clang); pcre2, sqlite3, libcurl and OpenSSL (it compiles and links a test program against each); prebuilt mbedTLS; gdb or lldb |
| `web` | emcc (`$EMCC`, `PATH`, `$EMSDK`, `/opt/emsdk`, `~/emsdk`) with its version, wasm-opt, prebuilt pcre2 and sqlite |
| `android` | NDK (`ANDROID_NDK_HOME`): path, version (r25+) and its clang; SDK (`ANDROID_HOME`): build-tools (aapt2, d8, zipalign, apksigner) and a platform; JDK 17+; adb; bundletool; prebuilt pcre2, sqlite and mbedTLS for arm64 and x86_64 |
| `windows` | mingw-w64 (`$MINGW_CC`), wine, prebuilt pcre2, sqlite and mbedTLS |
| `ios` | on macOS: Xcode and xcodegen, prebuilt pcre2 and mbedTLS for device and simulator |
| `--network` | github.com, www.sqlite.org and dl.google.com can be reached |

Prebuilt libraries are looked up where the build looks for them: `$PHPN_CACHE/<target>/<lib>/`, by default
`~/.cache/phpn/android-arm64/pcre2/libpcre2-8.a` and so on.

Options: `--target T` checks one target (`native`, `web`, `android`, `windows`, `ios`; `android-arm64`,
`windows-x64` and similar also work). `--json` prints machine-readable output. `--network` adds the
reachability checks. `--no-color` turns off colors.

Exit code: 0 if nothing required is missing, 1 if something is, 2 for a usage error. Without `--target`, only
problems in `native` (and PHP itself) change the exit code. The other targets are optional, so their problems are
shown but do not fail the command. A missing prebuilt library is a warning: the build still works, but without
that feature (for example, preg_* is unavailable without PCRE2).
