#define _GNU_SOURCE
/* phpn runtime core: memory, strings, arrays, conversion, operations */
#include "phpn.h"

#include <ctype.h>
#include <errno.h>
#include <math.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <strings.h>
#ifdef __EMSCRIPTEN__
#include <emscripten.h>
#endif

/* ================= memory ================= */

/* memory allocation: runtime/gc.c */

#if defined(__ANDROID__) && defined(__aarch64__)
/* in an ARM64 bionic static binary the TLS segment must be aligned to at least 64 bytes */
__attribute__((used, aligned(64))) __thread char phpn_tls_align[64];
#endif

/* ================= I/O and errors ================= */

static char phpn_outbuf[1 << 16];
Value phpn_empty_arr_v;
static int phpn_argc;
static char **phpn_argv;

void phpn_init(int argc, char **argv) {
    phpn_argc = argc;
    phpn_argv = argv;
    phpn_gc_init();
    phpn_gc_add_root(&phpn_empty_arr_v, sizeof(Value));
    phpn_const_arr(&phpn_empty_arr_v, phpn_arr(4));
#ifdef __EMSCRIPTEN__
    extern void phpn_web_main_stack(void);
    phpn_web_main_stack();
#endif
    extern void phpn_stdlib_init(void);
    phpn_stdlib_init();
    /* Android apps: stdout is a pipe to logcat (ui_android.c redirect_stdio) — line by line, so output shows up live */
    setvbuf(stdout, phpn_outbuf, getenv("PHPN_STDIO_LOGCAT") ? _IOLBF : _IOFBF, sizeof phpn_outbuf);
}

Value phpn_argv_value(void) {
    Value r = phpn_arr((uint32_t)phpn_argc);
    for (int i = 0; i < phpn_argc; i++) phpn_arr_push(r.a, phpn_str_cstr(phpn_argv[i]));
    return r;
}

/* PHP 8.6 names only the type of the unmatched value (earlier versions printed scalars) */
void phpn_match_error(Value v) {
    phpn_throwf(&cls_UnhandledMatchError, "Unhandled match case of type %s", phpn_type_name(v));
}

void phpn_shutdown(void) {
    phpn_run_shutdown();
    phpn_gc_shutdown();
    phpn_ob_end_all();
    fflush(stdout);
#ifdef __EMSCRIPTEN__
    /* tells a page that main() has finished (the docs playground, docs/assets/playground/phpn-run.js): with ASYNCIFY
     * a generator fiber that was never resumed keeps the runtime alive, so Module.onExit may never be called */
    EM_ASM({ if (Module['phpnDone']) Module['phpnDone']($0); }, 0);
#endif
}

void phpn_write(const char *s, size_t n) {
    if (!n) return;
    if (phpn_ob_level) phpn_ob_write(s, n); /* ob_start() */
    else fwrite(s, 1, n, stdout);
}

jmp_buf *phpn_exit_jmp = NULL;
int phpn_exit_code = 0;

void phpn_terminate(int code) {
    phpn_run_shutdown();
    phpn_ob_end_all();
    fflush(stdout);
    fflush(stderr);
    if (phpn_exit_jmp) {
        phpn_exit_code = code;
        longjmp(*phpn_exit_jmp, 1);
    }
#ifdef __EMSCRIPTEN__
    /* after a fiber swap (generators) ASYNCIFY later overwrites exit()'s status with main's 0 in node;
     * output is written synchronously there, so leave right away */
    EM_ASM({ if (typeof process !== 'undefined' && process.exit) process.exit($0); }, code);
    EM_ASM({ if (Module['phpnDone']) Module['phpnDone']($0); }, code);
#endif
    exit(code);
}

static int display_errors_stdout = -1;

static bool display_stdout(void) {
    if (display_errors_stdout < 0) {
        const char *e = getenv("PHPN_DISPLAY_ERRORS");
        display_errors_stdout = e && *e && strcmp(e, "0") != 0;
    }
    return display_errors_stdout;
}

void phpn_print_error(const char *kind, const char *msg, size_t len, const char *file, long line) {
    if (display_stdout()) {
        size_t cap = len + strlen(kind) + strlen(file) + 64;
        char *b = malloc(cap);
        if (!b) return;
        int n = snprintf(b, cap, "\n%s: %.*s in %s on line %ld\n", kind, (int)len, msg, file, line);
        if (n > 0) phpn_write(b, (size_t)n < cap ? (size_t)n : cap - 1);
        free(b);
        return;
    }
    fflush(stdout);
    fprintf(stderr, "PHP %s:  %.*s in %s on line %ld\n", kind, (int)len, msg, file, line);
}

void phpn_print_error_loc(const char *kind, const char *msg, size_t len, int loc) {
    phpn_print_error(kind, msg, len, phpn_files[PHPN_LOC_FILE(loc)], PHPN_LOC_LINE(loc));
}

/* The name of an anonymous class is "class@anonymous" NUL "file:line$n" (as in PHP); C code sees the part before NUL.
 * If p is such a name (the name of a class), the length of the whole name; otherwise 0 */
size_t phpn_anon_name_len(const char *p) {
    size_t n = strlen(p);
    if (n < 10 || memcmp(p + n - 10, "@anonymous", 10) != 0) return 0;
    for (int k = 0; k < phpn_class_table_len; k++)
        if (phpn_class_table[k].cls && phpn_class_table[k].cls->name == p) return n + 1 + strlen(p + n + 1);
    return 0;
}

/* vsnprintf() that writes the whole name of an anonymous class given to %s (it has a NUL inside); returns the length
 * written (at most cap - 1) */
int phpn_vfmt(char *buf, size_t cap, const char *fmt, va_list ap) {
    size_t o = 0;
    char spec[32];
    for (const char *f = fmt; *f && o + 1 < cap; ) {
        if (*f != '%') { buf[o++] = *f++; continue; }
        const char *st = f++;
        if (*f == '%') { buf[o++] = '%'; f++; continue; }
        int star[2], ns = 0;
        while (strchr("-+ #0'", *f) && *f) f++;
        if (*f == '*') { star[ns++] = va_arg(ap, int); f++; } else while (*f >= '0' && *f <= '9') f++;
        if (*f == '.') { f++; if (*f == '*') { star[ns++] = va_arg(ap, int); f++; } else while (*f >= '0' && *f <= '9') f++; }
        int lng = 0; /* 1 l, 2 ll / j / z / t, 3 L, -1 h / hh */
        for (;;) {
            if (*f == 'l') lng = lng ? 2 : 1;
            else if (*f == 'j' || *f == 'z' || *f == 't') lng = 2;
            else if (*f == 'L') lng = 3;
            else if (*f == 'h') lng = -1;
            else break;
            f++;
        }
        char conv = *f ? *f++ : 0;
        size_t sl = (size_t)(f - st);
        if (sl >= sizeof spec || !conv) break;
        memcpy(spec, st, sl);
        spec[sl] = 0;
        size_t room = cap - o;
        int w = 0;
#define FMT_(V) (ns == 2 ? snprintf(buf + o, room, spec, star[0], star[1], V) : ns == 1 ? snprintf(buf + o, room, spec, star[0], V) \
                 : snprintf(buf + o, room, spec, V))
        switch (conv) {
        case 'd': case 'i': case 'u': case 'x': case 'X': case 'o': case 'c':
            if (lng == 2) w = FMT_(va_arg(ap, long long));
            else if (lng == 1) w = FMT_(va_arg(ap, long));
            else w = FMT_(va_arg(ap, int));
            break;
        case 'f': case 'F': case 'g': case 'G': case 'e': case 'E': case 'a': case 'A':
            if (lng == 3) w = FMT_(va_arg(ap, long double));
            else w = FMT_(va_arg(ap, double));
            break;
        case 'p': w = FMT_(va_arg(ap, void *)); break;
        case 's': {
            const char *a = va_arg(ap, const char *);
            size_t full = a && ns == 0 && sl == 2 ? phpn_anon_name_len(a) : 0;
            if (full) {
                if (full > room - 1) full = room - 1;
                memcpy(buf + o, a, full);
                w = (int)full;
            } else {
                w = FMT_(a);
            }
            break;
        }
        default: w = 0; break;
        }
#undef FMT_
        if (w < 0) w = 0;
        o += (size_t)w < room ? (size_t)w : room - 1;
    }
    buf[o < cap ? o : cap - 1] = 0;
    return (int)(o < cap ? o : cap - 1);
}

/* ---- fatal errors: "in <file> on line <n>" and, with fatal_error_backtraces (PHP 8.5+, on by default), the stack
 * trace as PHP prints it ("Stack trace:\n#0 file(line): fn()\n...\n#N {main}"). The trace is written straight from
 * the call stack through a small fixed buffer: no allocation (a fatal error can come from the allocator itself) */

bool phpn_fatal_backtraces = true;
const char *phpn_cur_builtin;
int phpn_cur_builtin_depth;
const Value *phpn_cur_builtin_argv;
int phpn_cur_builtin_argc;
bool phpn_fatal_oom;

typedef struct { bool out; size_t n; char b[1024]; } FatalSink;

static void fs_flush(FatalSink *s) {
    if (!s->n) return;
    if (s->out) phpn_write(s->b, s->n);
    else fwrite(s->b, 1, s->n, stderr);
    s->n = 0;
}
static void fs_put(FatalSink *s, const char *p, size_t n) {
    while (n) {
        if (s->n == sizeof s->b) fs_flush(s);
        size_t k = sizeof s->b - s->n < n ? sizeof s->b - s->n : n;
        memcpy(s->b + s->n, p, k);
        s->n += k;
        p += k;
        n -= k;
    }
}
static void fs_puts(FatalSink *s, const char *p) { fs_put(s, p, strlen(p)); }
static void fs_int(FatalSink *s, long long v) {
    char b[32];
    fs_put(s, b, (size_t)snprintf(b, sizeof b, "%lld", v));
}

/* an argument of a frame as zend_trace_to_string() shows it */
static void fs_arg(FatalSink *s, Value v) {
    v = phpn_deref(v);
    switch (v.t) {
    case T_NULL: fs_puts(s, "NULL"); break;
    case T_BOOL: fs_puts(s, v.i ? "true" : "false"); break;
    case T_INT: fs_int(s, (long long)v.i); break;
    case T_FLOAT: {
        char b[64];
        size_t n = phpn_fmt_double(b, v.f, phpn_precision);
        fs_put(s, b, n);
        if (isfinite(v.f) && !memchr(b, '.', n) && !memchr(b, 'E', n) && !memchr(b, 'e', n)) fs_puts(s, ".0");
        break;
    }
    case T_STRING: {
        size_t max = phpn_exception_string_param_max_len > 0 ? (size_t)phpn_exception_string_param_max_len : 0;
        size_t n = v.len > max ? max : v.len;
        fs_put(s, "'", 1);
        for (size_t j = 0; j < n; j++) {
            unsigned char c = (unsigned char)v.s->data[j];
            if (c >= 32 && c != 92 && c <= 126) { fs_put(s, (const char *)&c, 1); continue; }
            char e[8];
            switch (c) {
            case 10: strcpy(e, "\\n"); break;
            case 13: strcpy(e, "\\r"); break;
            case 9: strcpy(e, "\\t"); break;
            case 12: strcpy(e, "\\f"); break;
            case 11: strcpy(e, "\\v"); break;
            case 92: strcpy(e, "\\\\"); break;
            case 27: strcpy(e, "\\e"); break;
            default: snprintf(e, sizeof e, "\\x%02X", c); break;
            }
            fs_puts(s, e);
        }
        fs_puts(s, v.len > max ? "...'" : "'");
        break;
    }
    case T_ARRAY: fs_puts(s, "Array"); break;
    case T_CLOSURE: fs_puts(s, "Object(Closure)"); break;
    case T_OBJECT:
        if (v.o->cls->flags & CLS_ENUM) {
            Value nm = phpn_prop_get_quiet(v, "name", 4, NULL, NULL);
            fs_puts(s, v.o->cls->name);
            fs_puts(s, "::");
            if (nm.t == T_STRING) fs_put(s, nm.s->data, nm.len);
        } else {
            fs_puts(s, "Object(");
            fs_puts(s, v.o->cls->name);
            fs_puts(s, ")");
        }
        break;
    case T_RESOURCE: fs_puts(s, "Resource id #"); fs_int(s, (long long)v.r->id); break;
    default: break;
    }
}

static void fs_args(FatalSink *s, const Value *argv, int argc) {
    if (phpn_exception_ignore_args) return;
    for (int i = 0, k = 0; i < argc; i++) {
        if (phpn_deref(argv[i]).t == T_UNDEF) continue;
        if (k++) fs_puts(s, ", ");
        fs_arg(s, argv[i]);
    }
}

/* the builtin running when the error came (its call was compiled from the program's code): PHP shows it as the
 * innermost frame of the trace */
static bool fatal_in_builtin(void) {
    return phpn_cur_builtin && phpn_cur_builtin_depth == phpn_depth;
}

/* "Stack trace:\n#0 ...\n#N {main}"; max_frames: the frames before {main} (0: all) */
static void fs_trace(FatalSink *s, int max_frames) {
    fs_puts(s, "\nStack trace:\n");
    int num = 0;
    if (fatal_in_builtin()) {
        unsigned loc = (unsigned)phpn_line;
        fs_put(s, "#0 ", 3);
        fs_puts(s, phpn_files[PHPN_LOC_FILE(loc)]);
        fs_put(s, "(", 1);
        fs_int(s, PHPN_LOC_LINE(loc));
        fs_puts(s, "): ");
        fs_puts(s, phpn_cur_builtin);
        fs_put(s, "(", 1);
        if (phpn_cur_builtin_argv) fs_args(s, phpn_cur_builtin_argv, phpn_cur_builtin_argc);
        fs_puts(s, ")\n");
        num++;
    }
    for (int i = phpn_depth - 1; i >= 0 && (max_frames <= 0 || num < max_frames); i--, num++) {
        const PFrame *f = &phpn_frames[i];
        unsigned loc = (unsigned)f->line;
        fs_put(s, "#", 1);
        fs_int(s, num);
        fs_put(s, " ", 1);
        if (i > 0 && phpn_frames[i - 1].fi->internal) {
            fs_puts(s, "[internal function]: ");
        } else {
            fs_puts(s, phpn_files[PHPN_LOC_FILE(loc)]);
            fs_put(s, "(", 1);
            fs_int(s, PHPN_LOC_LINE(loc));
            fs_puts(s, "): ");
        }
        if (f->fi->cls) {
            fs_puts(s, f->fi->cls);
            fs_puts(s, f->fi->type);
        }
        fs_puts(s, f->fi->fn);
        fs_put(s, "(", 1);
        if (f->argc > 0 && f->argv) fs_args(s, f->argv, f->argc);
        fs_puts(s, ")\n");
    }
    fs_put(s, "#", 1);
    fs_int(s, num);
    fs_puts(s, " {main}");
}

/* the trace of a fatal error as an array (error_get_last()["trace"]), in getTrace() format */
static Value fatal_trace_array(void) {
    PArr *r = phpn_arr_new(8);
    if (fatal_in_builtin()) {
        PArr *e = phpn_arr_new(4);
        unsigned loc = (unsigned)phpn_line;
        phpn_arr_set(e, phpn_str_cstr("file"), phpn_str_cstr(phpn_files[PHPN_LOC_FILE(loc)]));
        phpn_arr_set(e, phpn_str_cstr("line"), phpn_int(PHPN_LOC_LINE(loc)));
        phpn_arr_set(e, phpn_str_cstr("function"), phpn_str_cstr(phpn_cur_builtin));
        if (!phpn_exception_ignore_args && phpn_cur_builtin_argv) {
            PArr *args = phpn_arr_new((uint32_t)(phpn_cur_builtin_argc > 0 ? phpn_cur_builtin_argc : 1));
            for (int i = 0; i < phpn_cur_builtin_argc; i++) {
                Value v = phpn_deref(phpn_cur_builtin_argv[i]);
                if (v.t != T_UNDEF) phpn_arr_push(args, phpn_copy(v));
            }
            phpn_arr_set(e, phpn_str_cstr("args"), phpn_arr_value(args));
        }
        phpn_arr_push(r, phpn_arr_value(e));
    }
    PArr *t = phpn_build_trace().a;
    for (uint32_t j = 0; j < t->used; j++)
        if (t->packed || t->e[j].key.t != T_UNDEF) phpn_arr_push(r, t->e[j].val);
    return phpn_arr_value(r);
}

/* prints a fatal error (level: E_ERROR, E_USER_ERROR, ...) with its location and, if
 * fatal_error_backtraces is on, the stack trace; records it for error_get_last() */
void phpn_print_fatal(int level, const char *msg, size_t len, int loc) {
    const char *kind = "Fatal error";
    static bool busy;
    if (busy) { /* a fatal error while one is being reported (allocation failure): only the message */
        fflush(stdout);
        fprintf(stderr, "PHP %s:  %.*s\n", kind, (int)len, msg);
        return;
    }
    busy = true;
    /* the memory limit (as PHP 8.6 reports it): the output buffers are discarded, the trace stops after the
     * innermost frame and error_get_last() has none */
    bool oom = phpn_fatal_oom;
    phpn_fatal_oom = false;
    int max_frames = oom ? 1 : 0;
    if (oom) phpn_ob_discard_all();
    FatalSink s;
    s.out = display_stdout();
    s.n = 0;
    if (s.out) {
        fs_put(&s, "\n", 1);
        fs_puts(&s, kind);
        fs_put(&s, ": ", 2);
    } else {
        fflush(stdout);
        fs_puts(&s, "PHP ");
        fs_puts(&s, kind);
        fs_put(&s, ":  ", 3);
    }
    fs_put(&s, msg, len);
    fs_puts(&s, " in ");
    fs_puts(&s, phpn_files[PHPN_LOC_FILE((unsigned)loc)]);
    fs_puts(&s, " on line ");
    fs_int(&s, PHPN_LOC_LINE((unsigned)loc));
    if (phpn_fatal_backtraces) fs_trace(&s, max_frames);
    fs_put(&s, "\n", 1);
    fs_flush(&s);
    if (!s.out) fflush(stderr);
    phpn_error_last_set(level, msg, len, loc,
                        phpn_fatal_backtraces && !oom ? fatal_trace_array() : PHPN_NULL);
    busy = false;
}

void phpn_fatal(const char *fmt, ...) {
    char msg[2048];
    va_list ap;
    va_start(ap, fmt);
    int n = phpn_vfmt(msg, sizeof msg, fmt, ap);
    va_end(ap);
    phpn_print_fatal(1, msg, (size_t)n, phpn_line);
    phpn_terminate(255);
}

void phpn_warn(const char *fmt, ...) {
    char msg[2048];
    va_list ap;
    va_start(ap, fmt);
    int n = phpn_vfmt(msg, sizeof msg, fmt, ap);
    va_end(ap);
    if (phpn_error_dispatch(2, msg, (size_t)n, phpn_line)) return; /* set_error_handler(), @, error_reporting() */
    phpn_print_error_loc("Warning", msg, (size_t)n, phpn_line);
}

Value phpn_undef_var(const char *name) {
    phpn_warn("Undefined variable $%s", name);
    return PHPN_NULL;
}

void phpn_exit(Value v) {
    int code = 0;
    if (v.t == T_STRING) phpn_echo(v);
    else if (v.t == T_INT) code = (int)v.i;
    phpn_run_shutdown();
    phpn_gc_shutdown();
    phpn_ob_end_all();
    phpn_terminate(code);
}

/* ================= strings ================= */

static PBuf phpn_empty_buf = {0, 0};

Value phpn_str_alloc(size_t n, char **out) {
    Value v;
    v.t = T_STRING;
    v.len = (uint32_t)n;
    if (n > UINT32_MAX) phpn_fatal("String size overflow");
    PBuf *b = phpn_alloc_string(sizeof(PBuf) + n + 1);
    b->cap = (uint32_t)n;
    b->used = n;
    b->data[n] = 0;
    v.s = b;
    *out = b->data;
    return v;
}

/* single-character strings are created up front (for chr(), $s[$i] etc.) */
static struct { PBuf b; char d[2]; } phpn_char_bufs[256];
static bool phpn_char_init = false;

static void init_char_bufs(void) {
    for (int i = 0; i < 256; i++) {
        phpn_char_bufs[i].b.cap = 1;
        phpn_char_bufs[i].b.used = 1;
        phpn_char_bufs[i].b.data[0] = (char)i;
        phpn_char_bufs[i].b.data[1] = 0;
    }
    phpn_char_init = true;
}

Value phpn_str(const char *s, size_t n) {
    if (n == 0) { Value v; v.t = T_STRING; v.len = 0; v.s = &phpn_empty_buf; return v; }
    if (n == 1) {
        if (!phpn_char_init) init_char_bufs();
        Value v; v.t = T_STRING; v.len = 1; v.s = &phpn_char_bufs[(unsigned char)s[0]].b; return v;
    }
    char *d;
    Value v = phpn_str_alloc(n, &d);
    memcpy(d, s, n);
    return v;
}

Value phpn_str_cstr(const char *s) { return phpn_str(s, strlen(s)); }

/* ================= arrays ================= */

/* string key hash: 8 bytes per step (the former FNV-1a took one multiply per byte), then a final avalanche so the
 * low bits used for the index slot depend on every byte. Only used inside this process: iteration order is the
 * insertion order and never depends on it. */
static inline uint64_t hash_bytes(const char *s, size_t n) {
    const uint64_t K = 0x9E3779B97F4A7C15ULL;
    uint64_t h = 0x243F6A8885A308D3ULL ^ ((uint64_t)n * K);
    size_t len = n;
    while (len >= 8) {
        uint64_t w;
        memcpy(&w, s, 8);
        h = (h ^ w) * K;
        h ^= h >> 29;
        s += 8;
        len -= 8;
    }
    if (len >= 4) {
        uint32_t a, b;
        memcpy(&a, s, 4);
        memcpy(&b, s + len - 4, 4);
        h = (h ^ ((uint64_t)a << 32 | b)) * K;
    } else if (len) {
        uint64_t w = (uint64_t)(unsigned char)s[0] << 16 | (uint64_t)(unsigned char)s[len >> 1] << 8 | (unsigned char)s[len - 1];
        h = (h ^ w) * K;
    }
    h ^= h >> 31;
    h *= 0xBF58476D1CE4E5B9ULL;
    h ^= h >> 27;
    return h | 1; /* no need to distinguish from int hashes, but must not be 0 */
}

uint64_t phpn_hash_str(const char *s, size_t n) { return hash_bytes(s, n); }

static inline uint64_t hash_int(int64_t i) {
    uint64_t x = (uint64_t)i;
    x ^= x >> 33; x *= 0xff51afd7ed558ccdULL; x ^= x >> 33;
    return x;
}

static inline uint64_t key_hash(Value k) {
    return k.t == T_INT ? hash_int(k.i) : hash_bytes(k.s->data, k.len);
}

static inline bool key_eq(Value a, Value b) {
    if (a.t != b.t) return false;
    if (a.t == T_INT) return a.i == b.i;
    return a.len == b.len && (a.s == b.s || memcmp(a.s->data, b.s->data, a.len) == 0);
}

/* converts canonical integer strings like "123" -> 123 into an int key */
static bool str_is_int_key(const char *s, size_t n, int64_t *out) {
    if (n == 0 || n > 20) return false;
    size_t i = 0;
    bool neg = false;
    if (s[0] == '-') { neg = true; i = 1; if (n == 1) return false; }
    if (s[i] == '0' && n > i + 1) return false;
    if (neg && s[i] == '0') return false; /* "-0" */
    uint64_t v = 0;
    for (; i < n; i++) {
        if (s[i] < '0' || s[i] > '9') return false;
        uint64_t d = (uint64_t)(s[i] - '0');
        if (v > (UINT64_MAX - d) / 10) return false;
        v = v * 10 + d;
    }
    if (neg) {
        if (v > (uint64_t)INT64_MAX + 1) return false;
        *out = (int64_t)(0 - v);
    } else {
        if (v > (uint64_t)INT64_MAX) return false;
        *out = (int64_t)v;
    }
    return true;
}

Value phpn_key_norm(Value k) {
    switch (k.t) {
    case T_INT: return k;
    case T_STRING: {
        int64_t iv;
        if (str_is_int_key(k.s->data, k.len, &iv)) return phpn_int(iv);
        return k;
    }
    case T_BOOL: return phpn_int(k.i);
    case T_NULL: return phpn_str("", 0);
    case T_FLOAT:
        if (!isfinite(k.f)) return phpn_int(0);
        if (k.f != floor(k.f) && fabs(k.f) < 9.2e18) {
            char m[96], f[40];
            phpn_fmt_double(f, k.f, 17);
            snprintf(m, sizeof m, "Implicit conversion from float %s to int loses precision", f);
            phpn_error(8192, m);
        }
        return phpn_int((int64_t)k.f);
    case T_RESOURCE: {
        char m[96];
        snprintf(m, sizeof m, "Resource ID#%lld used as offset, casting to integer (%lld)", (long long)k.r->id, (long long)k.r->id);
        phpn_error(2, m);
        return phpn_int(k.r->id);
    }
    default:
        phpn_throwf(&cls_TypeError, "Cannot access offset of type %s on array", phpn_type_name(k));
    }
}

/* a key of $a[k]: PHP 8.5 deprecates null there (array functions keep converting it silently) */
static Value dim_key(Value k) {
    if (k.t == T_NULL) {
        phpn_error(8192, "Using null as an array offset is deprecated, use an empty string instead");
        return phpn_str("", 0);
    }
    return phpn_key_norm(k);
}

/*
 * Arrays have two modes:
 *  - packed: keys 0..used-1 in order, no deleted entries -> no hash table needed, e[k] directly
 *  - hash:   ordered hash table (open addressing), arbitrary keys
 * A packed array switches to hash mode on a string key, a "hole" or a deletion.
 */
bool phpn_arr_no_small;

PArr *phpn_arr_new(uint32_t cap) {
    if (cap < PHPN_ARR_SMALL) cap = PHPN_ARR_SMALL;
    PArr *a;
    if (cap == PHPN_ARR_SMALL && !phpn_arr_no_small) { /* one block (zeroed): header, entries, index */
        a = phpn_alloc_small_arr(sizeof(PArr) + PHPN_ARR_SMALL * sizeof(PEntry) + PHPN_ARR_SMALL_IDX * sizeof(uint32_t));
        a->small = true;
        a->e = phpn_arr_small_e(a);
    } else {
        a = phpn_alloc(sizeof(PArr));
        a->e = phpn_alloc_entries(sizeof(PEntry) * cap);
    }
    a->rc = 1;
    a->used = 0;
    a->count = 0;
    a->cap = cap;
    a->packed = true;
    a->idx = NULL;
    a->mask = 0;
    a->next_index = INT64_MIN;
    a->iters = 0;
    return a;
}

/* the entries leave the header's block: what stays there is cleared, so the collector, which scans the block as a
 * whole, does not keep the old values alive through it */
static void arr_small_drop_e(PArr *a) {
    if (a->e == phpn_arr_small_e(a)) memset(a->e, 0, PHPN_ARR_SMALL * sizeof(PEntry));
    else phpn_free(a->e);
}

/* an index table of isz slots (not cleared): the header's block when it has room */
static uint32_t *arr_idx_alloc(PArr *a, uint32_t isz) {
    if (a->small && isz == PHPN_ARR_SMALL_IDX) return phpn_arr_small_idx(a);
    return phpn_alloc_atomic(isz * sizeof(uint32_t));
}

Value phpn_arr(uint32_t cap) { return phpn_arr_value(phpn_arr_new(cap)); }

static void arr_pin(PArr *a) {
    a->rc = PHPN_RC_PINNED;
    for (uint32_t i = 0; i < a->used; i++)
        if (a->e[i].key.t != T_UNDEF && a->e[i].val.t == T_ARRAY) arr_pin(a->e[i].val.a);
}

Value phpn_const_arr(Value *slot, Value v) {
    if (v.t == T_ARRAY) arr_pin(v.a);
    *slot = v;
    return v;
}

static void build_index(PArr *a, uint32_t cap);
/* an array that will get string keys (json_decode objects, ...): in hash mode from the start, so the first string key
 * does not convert a packed array and build the index a second time */
PArr *phpn_arr_new_hash(uint32_t cap) {
    PArr *a = phpn_arr_new(cap);
    a->packed = false;
    build_index(a, a->cap);
    return a;
}

static void build_index(PArr *a, uint32_t cap) {
    uint32_t isz = 8;
    while (isz < cap * 2) isz <<= 1;
    if (a->idx && !(a->small && a->idx == phpn_arr_small_idx(a))) phpn_free(a->idx);
    a->idx = arr_idx_alloc(a, isz);
    memset(a->idx, 0, isz * sizeof(uint32_t));
    a->mask = isz - 1;
    for (uint32_t i = 0; i < a->used; i++) {
        uint32_t p = (uint32_t)a->e[i].h & a->mask;
        while (a->idx[p]) p = (p + 1) & a->mask;
        a->idx[p] = i + 1;
    }
}

/* packed -> hash */
static void unpack(PArr *a) {
    if (!a->packed) return;
    for (uint32_t i = 0; i < a->used; i++) a->e[i].h = key_hash(a->e[i].key);
    a->packed = false;
    build_index(a, a->cap);
}

static void iters_compact(PArr *a);
static void iters_unbind(PArr *a, PEntry *e);
static void iters_hold_bound(PArr *a, int d);
static void iters_dup(PArr *a, PArr *c, bool compacted);
static void arr_grow(PArr *a, uint32_t newcap) {
    if (__builtin_expect(a->iters != 0, 0)) {
        phpn_ht_iters_box_bound(a); /* the entries move: $v of a foreach by reference must not point at the old ones */
        if (!a->packed) iters_compact(a);
    }
    if (a->packed) {
        if (a->e == phpn_arr_small_e(a)) {
            PEntry *ne = phpn_alloc_entries(sizeof(PEntry) * newcap);
            memcpy(ne, a->e, sizeof(PEntry) * a->used);
            arr_small_drop_e(a);
            a->e = ne;
        } else {
            a->e = phpn_realloc(a->e, sizeof(PEntry) * newcap);
        }
        a->cap = newcap;
        return;
    }
    PEntry *ne = phpn_alloc_entries(sizeof(PEntry) * newcap);
    uint32_t j = 0, pos = a->used;
    for (uint32_t i = 0; i < a->used; i++) {
        if (i == a->pos) pos = j; /* the internal pointer follows its element */
        if ((a->e[i].key.t != T_UNDEF)) ne[j++] = a->e[i];
    }
    a->pos = a->pos >= a->used ? j : pos;
    arr_small_drop_e(a);
    a->e = ne;
    a->used = j;
    a->cap = newcap;
    build_index(a, newcap);
}

/* an element reference that no variable holds any more is copied as its value (PHP: a reference of refcount 1) */
static void dup_refs(PArr *b) {
    bool refs = false;
    for (uint32_t i = 0; i < b->used; i++) {
        Value *v = &b->e[i].val;
        if (v->t != T_REF || b->e[i].key.t == T_UNDEF) continue;
        PBox *bx = phpn_box_of(v->p);
        if (bx && bx->rc <= 1) *v = phpn_copy(*v->p);
        else { if (bx) bx->rc++; refs = true; }
    }
    b->refs = refs;
}

static PArr *arr_dup(PArr *a);
PArr *phpn_arr_dup(PArr *a) {
    if (__builtin_expect(a->iters == 0, 1)) return arr_dup(a);
    /* copied while a foreach by reference iterates it: the element $v is bound to becomes a reference both share, and
     * the iterators get copies on the copy (the loop goes on with whichever the variable ends up holding) */
    phpn_ht_iters_box_bound(a);
    iters_hold_bound(a, 1); /* (while copying: $v holds it too, so the copy shares it) */
    PArr *c = arr_dup(a);
    iters_hold_bound(a, -1);
    iters_dup(a, c, !a->packed && a->used != a->count);
    return c;
}

static PArr *arr_dup(PArr *a) {
    if (!a->packed && a->used == a->count && a->idx) {
        /* no deleted entries: the entries keep their positions, so the index is copied as it is (no rehash) */
        PArr *c = phpn_arr_new(a->cap);
        c->packed = false;
        memcpy(c->e, a->e, sizeof(PEntry) * a->used);
        for (uint32_t i = 0; i < a->used; i++) phpn_copy(c->e[i].val);
        c->used = c->count = a->used;
        c->next_index = a->next_index;
        c->pos = a->pos;
        c->idx = arr_idx_alloc(c, a->mask + 1);
        memcpy(c->idx, a->idx, ((size_t)a->mask + 1) * sizeof(uint32_t));
        c->mask = a->mask;
        if (a->refs) dup_refs(c);
        return c;
    }
    PArr *b = phpn_arr_new(a->count ? a->count : 4);
    if (a->packed) {
        memcpy(b->e, a->e, sizeof(PEntry) * a->used);
        for (uint32_t i = 0; i < a->used; i++) phpn_copy(b->e[i].val);
        b->used = b->count = a->used;
        b->next_index = a->next_index;
        b->pos = a->pos;
        if (a->refs) dup_refs(b);
        return b;
    }
    b->packed = false;
    b->pos = a->used;
    for (uint32_t i = 0; i < a->used; i++) {
        PEntry *e = &a->e[i];
        if (i == a->pos) b->pos = b->used; /* the internal pointer follows its element */
        if ((e->key.t == T_UNDEF)) continue;
        b->e[b->used] = *e;
        phpn_copy(b->e[b->used].val);
        b->used++;
    }
    b->count = b->used;
    b->next_index = a->next_index;
    build_index(b, b->cap);
    if (a->refs) dup_refs(b);
    return b;
}

PArr *phpn_arr_deref_dup(PArr *a) {
    PArr *b = phpn_arr_dup(a);
    for (uint32_t i = 0; i < b->used; i++) {
        Value *v = &b->e[i].val;
        if (v->t == T_REF && b->e[i].key.t != T_UNDEF) *v = phpn_copy(*v->p);
    }
    b->refs = false;
    return b;
}

static PEntry *arr_find(PArr *a, Value k, uint64_t h) {
    if (a->packed) {
        if (k.t == T_INT && (uint64_t)k.i < a->used) return &a->e[k.i];
        return NULL;
    }
    uint32_t p = (uint32_t)h & a->mask;
    for (;;) {
        uint32_t s = a->idx[p];
        if (!s) return NULL;
        PEntry *e = &a->e[s - 1];
        if ((e->key.t != T_UNDEF) && e->h == h && key_eq(e->key, k)) return e;
        p = (p + 1) & a->mask;
    }
}

static PEntry *arr_insert(PArr *a, Value k, uint64_t h, Value val) {
    if (a->packed && !(k.t == T_INT && k.i == (int64_t)a->used)) unpack(a);
    if (a->used == a->cap) {
        uint32_t nc = a->count * 2;
        if (nc < 8) nc = 8;
        arr_grow(a, nc);
    }
    PEntry *e = &a->e[a->used];
    e->key = k;
    e->val = val;
    e->h = h;
    if (!a->packed) {
        uint32_t p = (uint32_t)h & a->mask;
        while (a->idx[p]) p = (p + 1) & a->mask;
        a->idx[p] = a->used + 1;
    }
    a->used++;
    a->count++;
    if (k.t == T_INT && (a->next_index == INT64_MIN || k.i >= a->next_index))
        a->next_index = k.i < INT64_MAX ? k.i + 1 : INT64_MAX; /* PHP: the next free key stays at PHP_INT_MAX */
    return e;
}

static inline uint64_t key_hash_lazy(PArr *a, Value k) { return a->packed ? 0 : key_hash(k); }

/* an element that stops holding a reference */
static inline void slot_drop(Value *v) {
    if (__builtin_expect(v->t == T_REF, 0)) { PBox *b = phpn_box_of(v->p); if (b) b->rc--; }
}

/* the storage of an element: the box of an element that is a reference */
Value *phpn_arr_lookup(PArr *a, Value key) {
    PEntry *e = arr_find(a, key, key_hash_lazy(a, key));
    if (!e) return NULL;
    return e->val.t == T_REF ? e->val.p : &e->val;
}

/* the element with the key that the string s names ("12" is the int key 12), without making a key string */
Value *phpn_arr_lookup_cstr(PArr *a, const char *s, size_t n) {
    int64_t iv;
    if (str_is_int_key(s, n, &iv)) return phpn_arr_lookup(a, phpn_int(iv));
    if (a->packed || !a->count) return NULL;
    uint64_t h = hash_bytes(s, n);
    uint32_t p = (uint32_t)h & a->mask;
    for (;;) {
        uint32_t i = a->idx[p];
        if (!i) return NULL;
        PEntry *e = &a->e[i - 1];
        if (e->h == h && e->key.t == T_STRING && e->key.len == n && memcmp(e->key.s->data, s, n) == 0)
            return e->val.t == T_REF ? e->val.p : &e->val;
        p = (p + 1) & a->mask;
    }
}

static Value *arr_slot_raw(PArr *a, Value key) {
    PEntry *e = arr_find(a, key, key_hash_lazy(a, key));
    if (!e) e = arr_insert(a, key, key_hash(key), PHPN_NULL);
    return &e->val;
}

Value *phpn_arr_slot(PArr *a, Value key) {
    Value *v = arr_slot_raw(a, key);
    return v->t == T_REF ? v->p : v;
}

/* replaces the element (a reference element stops being one) */
void phpn_arr_set(PArr *a, Value key, Value val) {
    key = phpn_key_norm(key);
    Value *slot = arr_slot_raw(a, key);
    slot_drop(slot);
    *slot = val;
}

void phpn_arr_push(PArr *a, Value val) {
    int64_t k = a->next_index == INT64_MIN ? 0 : a->next_index;
    if (k == INT64_MAX && phpn_arr_lookup(a, phpn_int(k)))
        phpn_throwf(&cls_Error, "Cannot add element to the array as the next element is already occupied");
    Value kv = phpn_int(k);
    arr_insert(a, kv, a->packed && k == (int64_t)a->used ? 0 : hash_int(k), val);
}

bool phpn_arr_del(PArr *a, Value key) {
    if (a->packed) {
        if (!(key.t == T_INT && (uint64_t)key.i < a->used)) return false;
        if ((uint64_t)key.i == a->used - 1) { /* last element: stays packed */
            if (__builtin_expect(a->iters != 0, 0)) iters_unbind(a, &a->e[key.i]);
            slot_drop(&a->e[key.i].val);
            a->e[key.i].val = PHPN_NULL; /* no stale reference for the collector */
            a->used--;
            a->count--;
            /* as PHP's nNumUsed: the internal pointer and the iterators past the end come back to it (an element
             * appended next is seen by a foreach by reference) */
            if (a->pos > a->used) a->pos = a->used;
            if (__builtin_expect(a->iters != 0, 0)) phpn_ht_iters_clamp(a, a->used);
            return true;
        }
        unpack(a);
    }
    PEntry *e = arr_find(a, key, key_hash(key));
    if (!e) return false;
    if (__builtin_expect(a->iters != 0, 0)) iters_unbind(a, e); /* $v bound to it keeps its value */
    slot_drop(&e->val);
    e->val = PHPN_NULL;
    e->key.t = T_UNDEF;
    a->count--;
    return true;
}

void phpn_lit_set(Value *arr, Value key, Value val) { phpn_arr_set(arr->a, dim_key(key), val); }
void phpn_lit_push(Value *arr, Value val) { phpn_arr_push(arr->a, val); }
/* ['name' => v]: a constant string key with its precomputed hash (see phpn_dim_get_k) */
void phpn_lit_set_k(Value *arr, Value key, uint64_t h, Value val) {
    PArr *a = arr->a;
    PEntry *e = a->packed ? NULL : arr_find(a, key, h);
    if (e) e->val = val;
    else arr_insert(a, key, h, val);
}
Value phpn_dim_get_k_slow(Value base, Value key, uint64_t h) {
    if (base.t == T_ARRAY) {
        Value *v = phpn_arr_lookup_k(base.a, key, h);
        if (v) return *v;
    }
    return phpn_dim_get_slow(base, key);
}
Value phpn_dim_get_quiet_k_slow(Value base, Value key, uint64_t h) {
    if (base.t == T_ARRAY) {
        Value *v = phpn_arr_lookup_k(base.a, key, h);
        if (v) return *v;
    }
    return phpn_dim_get_quiet(base, key);
}
bool phpn_isset_dim_k_slow(Value base, Value key, uint64_t h) {
    if (base.t == T_ARRAY) {
        Value *v = phpn_arr_lookup_k(base.a, key, h);
        if (v) return v->t != T_NULL;
    }
    return phpn_isset_dim(base, key);
}

Value phpn_arr_shape(PShape *sh, const Value *K, const uint64_t *KH, Value *vals) {
    uint32_t n = sh->n, cap = n < 4 ? 4 : n;
    if (!sh->idx) { /* what build_index() and arr_insert() make of these keys in this order */
        uint32_t isz = 8;
        while (isz < cap * 2) isz <<= 1;
        uint32_t *t = calloc(isz, sizeof(uint32_t));
        if (!t) phpn_fatal("Out of memory");
        for (uint32_t i = 0; i < n; i++) {
            uint32_t p = (uint32_t)KH[sh->k[i]] & (isz - 1);
            while (t[p]) p = (p + 1) & (isz - 1);
            t[p] = i + 1;
        }
        sh->isz = isz;
        sh->idx = t;
    }
    PArr *a = phpn_arr_new(cap);
    uint32_t *idx = arr_idx_alloc(a, sh->isz);
    memcpy(idx, sh->idx, sh->isz * sizeof(uint32_t));
    PEntry *e = a->e;
    for (uint32_t i = 0; i < n; i++) {
        e[i].key = K[sh->k[i]];
        e[i].val = vals[i];
        e[i].h = KH[sh->k[i]];
    }
    a->used = a->count = n;
    a->packed = false;
    a->idx = idx;
    a->mask = sh->isz - 1;
    memset(vals, 0, sizeof(Value) * n); /* (no copy left in the caller's frame: see phpn_tmp_take) */
    return phpn_arr_value(a);
}

/* [...$traversable] and f(...$traversable): the elements of an Iterator / IteratorAggregate */
static void spread_traversable(Value *arr, Value src, bool args, Value *bag) {
    PClass *tr = phpn_class_find("Traversable", 11);
    if (src.t == T_OBJECT && tr && !phpn_instanceof_cls(src.o->cls, tr))
        phpn_throwf(&cls_TypeError, "Only arrays and Traversables can be unpacked, %s given", src.o->cls->name);
    PIter pi;
    phpn_iter_begin(&pi, src, NULL);
    Value k, v;
    bool named = false;
    while (phpn_iter_next(&pi, &k, &v)) {
        if (args && k.t != T_INT && k.t != T_STRING)
            phpn_throwf(&cls_Error, "Keys must be of type int|string during argument unpacking");
        if (args && k.t == T_INT && named)
            phpn_throwf(&cls_Error, "Cannot use positional argument after named argument during unpacking");
        if (k.t == T_STRING) {
            if (args && bag) { if (!named) *bag = phpn_arr(4); named = true; phpn_arr_set(bag->a, k, phpn_copy(v)); continue; }
            if (args) { named = true; continue; }
            phpn_arr_set(arr->a, k, phpn_copy(v));
        } else if (k.t == T_INT || args) {
            phpn_arr_push(arr->a, phpn_copy(v));
        } else {
            phpn_throwf(&cls_Error, "Keys must be of type int|string during array unpacking");
        }
    }
    phpn_iter_end(&pi);
    if (named && !bag) phpn_throwf(&cls_Error, "Named arguments are not supported yet");
}

void phpn_lit_spread(Value *arr, Value src) {
    if (src.t == T_OBJECT) { spread_traversable(arr, src, false, NULL); return; }
    if (src.t != T_ARRAY) phpn_throwf(&cls_Error, "Only arrays and Traversables can be unpacked, %s given", phpn_value_name(src));
    PArr *s = src.a;
    for (uint32_t i = 0; i < s->used; i++) {
        PEntry *e = &s->e[i];
        if ((e->key.t == T_UNDEF)) continue;
        if (e->key.t == T_INT) phpn_arr_push(arr->a, phpn_copy(phpn_deref(e->val)));
        else phpn_arr_set(arr->a, e->key, phpn_copy(phpn_deref(e->val)));
    }
}

/* ---------- references ---------- */

Value *phpn_box(void) {
    PBox *b = phpn_alloc(sizeof(PBox));
    b->magic = PHPN_BOX_MAGIC;
    b->rc = 1;
    b->ty = b->ty2 = NULL;
    b->v = PHPN_NULL;
    return &b->v;
}

/* a box for an element that becomes a reference: takes over the element's value, no variable holds it yet */
static Value *elem_box(Value *slot, PArr *a) {
    if (slot->t == T_REF) return slot->p;
    PBox *b = phpn_alloc(sizeof(PBox));
    b->magic = PHPN_BOX_MAGIC;
    b->rc = 1; /* the element */
    b->ty = b->ty2 = NULL;
    b->v = *slot;
    *slot = phpn_mkref(&b->v);
    a->refs = true;
    return &b->v;
}

/* ---------- iterators of foreach by reference (PHP's HashTableIterator, see PHtIter) ---------- */
PHtIter **phpn_ht_iters;
uint32_t phpn_ht_iters_used;
uint64_t phpn_ht_iter_serial;
uint32_t phpn_ht_iters_cap;

static inline void iters_inc(PArr *a) { if (a->iters < 255) a->iters++; }
static inline void iters_dec(PArr *a) { if (a->iters && a->iters < 255) a->iters--; }

/* the registered iterators of a */
#define FOR_ITERS(A_, T_) for (uint32_t T_##i = 0; T_##i < phpn_ht_iters_used; T_##i++) \
    for (PHtIter *T_ = phpn_ht_iters[T_##i]; T_ && T_->a == (A_); T_ = NULL)

static void iter_register(PHtIter *t, PArr *a) {
    uint32_t i = 0;
    while (i < phpn_ht_iters_used && phpn_ht_iters[i]) i++;
    if (i == phpn_ht_iters_cap) {
        uint32_t nc = phpn_ht_iters_cap ? phpn_ht_iters_cap * 2 : 16;
        PHtIter **n = realloc(phpn_ht_iters, sizeof(PHtIter *) * nc);
        if (!n) { fputs("out of memory\n", stderr); abort(); }
        phpn_ht_iters = n;
        phpn_ht_iters_cap = nc;
    }
    if (i == phpn_ht_iters_used) phpn_ht_iters_used++;
    phpn_ht_iters[i] = t;
    t->slot = i;
    t->a = a;
    t->pos = 0;
    t->next_copy = t;
    iters_inc(a);
}

void phpn_ht_iter_add_slow(PHtIter *t, PArr *a, Value **bound) {
    iter_register(t, a);
    t->serial = ++phpn_ht_iter_serial;
    t->owner = phpn_cur_gen;
    t->bound = bound;
    t->copy = false;
}

static void iter_del(PHtIter *t);
/* drops the copies of iterator t */
static void iter_remove_copies(PHtIter *t) {
    PHtIter *n = t->next_copy;
    while (n != t) {
        PHtIter *cur = n;
        n = cur->next_copy;
        cur->next_copy = cur;
        iter_del(cur);
    }
    t->next_copy = t;
}

static void iter_del(PHtIter *t) {
    if (t->slot == UINT32_MAX) return;
    if (t->a) iters_dec(t->a);
    phpn_ht_iters[t->slot] = NULL;
    t->slot = UINT32_MAX;
    if (t->next_copy != t) iter_remove_copies(t);
    while (phpn_ht_iters_used && !phpn_ht_iters[phpn_ht_iters_used - 1]) phpn_ht_iters_used--;
    if (t->copy) phpn_free(t);
}

/* (NULL: only drop the free slots at the top) */
void phpn_ht_iter_del_slow(PHtIter *t) {
    if (t) iter_del(t);
    while (phpn_ht_iters_used && !phpn_ht_iters[phpn_ht_iters_used - 1]) phpn_ht_iters_used--;
}

/* the iterated variable holds another array than the iterator: the copy of the array made while iterating (its
 * iterator copy has the position), or any other array: then from its internal pointer, as PHP does */
void phpn_ht_iter_switch(PHtIter *t, Value *arr) {
    PArr *a = arr->a;
    if (t->slot == UINT32_MAX) { t->a = a; t->pos = UINT32_MAX; return; } /* not registered: the loop ends */
    for (PHtIter *c = t->next_copy; c != t; c = c->next_copy) {
        if (c->a == a) {
            iters_dec(t->a);
            iters_inc(a);
            t->a = a;
            t->pos = c->pos;
            iter_remove_copies(t);
            return;
        }
    }
    if (t->next_copy != t) iter_remove_copies(t);
    iters_dec(t->a);
    phpn_sep(arr);
    a = arr->a;
    iters_inc(a);
    t->a = a;
    t->pos = a->pos;
}

void phpn_ht_iters_unwind(uint64_t serial) {
    for (uint32_t i = phpn_ht_iters_used; i-- > 0;) {
        PHtIter *t = i < phpn_ht_iters_used ? phpn_ht_iters[i] : NULL;
        if (t && !t->copy && t->serial > serial && t->owner == phpn_cur_gen) iter_del(t);
    }
}

void phpn_ht_iters_drop_owner(void *owner) {
    for (uint32_t i = phpn_ht_iters_used; i-- > 0;) {
        PHtIter *t = i < phpn_ht_iters_used ? phpn_ht_iters[i] : NULL;
        if (t && !t->copy && t->owner == owner) iter_del(t);
    }
}

/* the element v points to (a value slot of a->e), or NULL */
static PEntry *arr_slot_entry(PArr *a, Value *v) {
    char *p = (char *)v, *e = (char *)a->e;
    if (p < e || p >= (char *)(a->e + a->used)) return NULL;
    if ((size_t)(p - e) % sizeof(PEntry) != offsetof(PEntry, val)) return NULL;
    PEntry *en = (PEntry *)(void *)(p - offsetof(PEntry, val));
    return en->key.t == T_UNDEF ? NULL : en;
}

void phpn_ht_iters_box_bound(PArr *a) {
    FOR_ITERS(a, t) {
        if (!t->bound) continue;
        PEntry *en = arr_slot_entry(a, *t->bound);
        if (en) *t->bound = elem_box(&en->val, a);
    }
}

/* a reference is taken to p ($x = &$v, [&$v], $o->p = &$v): when p is the element a foreach by reference has bound
 * $v to, the element becomes a reference first (a raw pointer to the element would not follow it when the array
 * moves its entries, nor once the element is boxed at the end of the loop) */
Value *phpn_ht_iters_capture(Value *p) {
    Value *r = p;
    for (uint32_t i = 0; i < phpn_ht_iters_used; i++) {
        PHtIter *t = phpn_ht_iters[i];
        if (!t || !t->bound || *t->bound != p) continue;
        if (r == p) {
            PEntry *en = arr_slot_entry(t->a, p);
            if (!en) continue;
            r = elem_box(&en->val, t->a);
        }
        *t->bound = r;
    }
    return r;
}

/* the boxes of the elements a's loops have bound: rc += d */
static void iters_hold_bound(PArr *a, int d) {
    FOR_ITERS(a, t) {
        if (!t->bound) continue;
        PBox *b = phpn_box_of(*t->bound);
        if (b) b->rc += d;
    }
}

/* element e goes: $v bound to it keeps its value, in a box of its own */
static void iters_unbind(PArr *a, PEntry *e) {
    FOR_ITERS(a, t) {
        if (t->bound && *t->bound == &e->val) {
            Value *nb = phpn_box();
            *nb = phpn_copy(e->val);
            *t->bound = nb;
        }
    }
}

void phpn_ht_iters_clamp(PArr *a, uint32_t max) {
    FOR_ITERS(a, t) if (t->pos > max) t->pos = max;
}

void phpn_ht_iters_update(PArr *a, uint32_t from, uint32_t to) {
    FOR_ITERS(a, t) if (t->pos == from) t->pos = to;
}

uint32_t phpn_ht_iters_lower_pos(PArr *a, uint32_t start) {
    uint32_t r = a->used;
    FOR_ITERS(a, t) if (t->pos >= start && t->pos < r) r = t->pos;
    return r;
}

void phpn_ht_iters_advance(PArr *a, uint32_t step) {
    FOR_ITERS(a, t) t->pos += step;
}

void phpn_ht_iters_move(PArr *from, PArr *to) {
    if (from == to) return;
    FOR_ITERS(from, t) { t->a = to; iters_inc(to); }
    from->iters = 0;
}

/* the live slots of a before slot p */
static uint32_t live_before(PArr *a, uint32_t p) {
    uint32_t n = 0;
    for (uint32_t i = 0; i < p; i++) if (a->e[i].key.t != T_UNDEF) n++;
    return n;
}

/* the positions of a's iterators when its entries are compacted (the deleted ones dropped), as PHP's rehash moves
 * them: one at a deleted slot goes to the next element, one at the end to the new end */
static void iters_compact(PArr *a) {
    uint32_t first = 0, last = 0, used = a->used;
    while (first < used && a->e[first].key.t != T_UNDEF) first++;
    if (first == used) return;
    for (uint32_t i = used; i-- > 0;) if (a->e[i].key.t != T_UNDEF) { last = i; break; }
    uint32_t live = a->count;
    FOR_ITERS(a, t) {
        if (t->pos == used) t->pos = live;
        else if (t->pos >= first && t->pos <= last) t->pos = live_before(a, t->pos);
    }
}

/* a copy c of `a` was made (dup): a's iterators get copies on c (positions as c's slots) */
static void iters_dup(PArr *a, PArr *c, bool compacted) {
    uint32_t end = phpn_ht_iters_used;
    for (uint32_t k = 0; k < end; k++) {
        PHtIter *t = phpn_ht_iters[k];
        if (!t || t->a != a) continue;
        uint32_t pos = t->pos;
        if (compacted) pos = pos >= a->used ? c->used : live_before(a, pos);
        /* (on the collected heap, linked from the loop's own iterator on its stack: while the loop runs, the copy and
         * the array it is on stay alive) */
        PHtIter *ct = phpn_alloc(sizeof(PHtIter));
        iter_register(ct, c);
        ct->pos = pos;
        ct->bound = NULL;
        ct->copy = true;
        ct->serial = t->serial;
        ct->owner = t->owner;
        ct->next_copy = t->next_copy;
        t->next_copy = ct;
    }
}

bool phpn_arr_php_packed(PArr *a) {
    if (a->packed) return true;
    for (uint32_t i = 0; i < a->used; i++)
        if (a->e[i].key.t != T_UNDEF && !(a->e[i].key.t == T_INT && a->e[i].key.i == (int64_t)i)) return false;
    return true;
}

void phpn_ht_iters_remap(PArr *a, const bool *live, uint32_t php_used, PArr *r) {
    uint32_t last = 0, n = 0;
    bool any = false;
    for (uint32_t i = 0; i < a->used; i++) if (live[i]) { last = i; any = true; n++; }
    FOR_ITERS(a, t) {
        uint32_t p = t->pos;
        if (any && p <= last) { uint32_t c = 0; for (uint32_t i = 0; i < p; i++) if (live[i]) c++; p = c; }
        else p = n + (p > php_used ? p - php_used : 0);
        t->pos = p;
    }
    phpn_ht_iters_move(a, r);
}

Value *phpn_fe_rw_last(Value *arr, Value *vp) {
    if (arr->t == T_ARRAY && arr->a->used) {
        PEntry *en = arr_slot_entry(arr->a, vp);
        if (en) return phpn_ref_hold(elem_box(&en->val, arr->a));
    }
    if (phpn_box_of(vp)) return phpn_ref_hold(vp);
    Value *nb = phpn_box();
    *nb = phpn_copy(*vp);
    return nb;
}

static void make_writable_array(Value *base);

void phpn_arr_took_refs(PArr *r, PArr *from) {
    if (!from->refs) return;
    r->refs = true;
    if (from->rc > 1) for (uint32_t i = 0; i < r->used; i++) {
        if (r->e[i].key.t != T_UNDEF && r->e[i].val.t == T_REF) { PBox *b = phpn_box_of(r->e[i].val.p); if (b) b->rc++; }
    }
}

Value *phpn_arr_elem_box(PArr *a, Value key) { return elem_box(arr_slot_raw(a, phpn_key_norm(key)), a); }

Value *phpn_dim_ref(Value *base, Value key) {
    if (base->t == T_STRING) phpn_throwf(&cls_Error, "Cannot create references to/from string offsets");
    if (base->t == T_OBJECT) return phpn_dim_w(base, key); /* ArrayAccess: no reference */
    make_writable_array(base);
    return elem_box(arr_slot_raw(base->a, dim_key(key)), base->a);
}

Value *phpn_dim_append_ref(Value *base) {
    if (base->t == T_STRING) phpn_throwf(&cls_Error, "[] operator not supported for strings");
    if (base->t == T_OBJECT) return phpn_dim_append_w(base);
    make_writable_array(base);
    phpn_arr_push(base->a, PHPN_NULL);
    return elem_box(&base->a->e[base->a->used - 1].val, base->a);
}

/* storage that an element may point to: a box or other heap memory (a property); a pointer to the C stack (a
 * by-reference parameter bound to a local of the caller) is not kept: the element gets a box of its own */
static Value *ref_target(Value *src) {
    src = phpn_ref_src(src);
    if (phpn_box_of(src) || phpn_gc_contains(src)) return src;
    Value *b = phpn_box();
    *b = phpn_copy(*src);
    return b;
}

Value phpn_dim_bind(Value *base, Value key, bool has_key, Value *src) {
    if (base->t == T_STRING) phpn_throwf(&cls_Error, "Cannot create references to/from string offsets");
    src = ref_target(src);
    phpn_ref_hold(src); /* the element */
    if (base->t == T_OBJECT) {
        Value v = phpn_copy(*src);
        return has_key ? phpn_dim_assign(base, key, v) : phpn_dim_append_assign(base, v);
    }
    make_writable_array(base);
    if (has_key) {
        Value *slot = arr_slot_raw(base->a, dim_key(key));
        if (slot->t == T_ARRAY && slot->a->rc > 1) slot->a->rc--;
        slot_drop(slot);
        *slot = phpn_mkref(src);
    } else {
        phpn_arr_push(base->a, phpn_mkref(src));
    }
    base->a->refs = true;
    return *src;
}

/* ---------- references in property and static property slots ---------- */

/* the type sources of a box: up to two typed properties (PHP keeps them all) */
void phpn_box_add_ty(PBox *b, const PPropInfo *p) {
    if (!p || !p->ty || b->ty == p || b->ty2 == p) return;
    if (!b->ty) b->ty = p;
    else if (!b->ty2) b->ty2 = p;
}

void phpn_box_del_ty(PBox *b, const PPropInfo *p) {
    if (!p) return;
    if (b->ty2 == p) b->ty2 = NULL;
    if (b->ty == p) { b->ty = b->ty2; b->ty2 = NULL; }
}

Value *phpn_slot_ref(Value *slot, const PPropInfo *ty) {
    if (slot->t == T_REF) {
        PBox *b = phpn_box_of(slot->p);
        if (b) phpn_box_add_ty(b, ty);
        return slot->p;
    }
    Value out;
    if (slot->t == T_UNDEF && ty && ty->ty && !phpn_type_accepts(PHPN_NULL, ty->ty, true, &out))
        phpn_throwf(&cls_Error, "Cannot access uninitialized non-nullable property %s::$%s by reference", ty->decl->name, ty->name);
    PBox *b = phpn_alloc(sizeof(PBox));
    b->magic = PHPN_BOX_MAGIC;
    b->rc = 1; /* the slot */
    b->v = slot->t == T_UNDEF ? PHPN_NULL : *slot;
    phpn_box_add_ty(b, ty);
    *slot = phpn_mkref(&b->v);
    return &b->v;
}

void phpn_slot_bind(Value *slot, Value *src, const PPropInfo *ty, bool strict) {
    if (ty && ty->ty) {
        PBox *sb = phpn_box_of(src);
        Value nv = phpn_prop_check(*src, ty->ty, strict, ty->decl->name, ty->name);
        /* the value is coerced in place; the other type sources of the reference must accept it too */
        if (sb && sb->ty && (sb->ty != ty || sb->ty2)) nv = phpn_ref_check(sb, nv, strict, 0);
        *src = nv;
    }
    src = ref_target(src);
    if (slot->t == T_REF && slot->p == src) return;
    phpn_ref_hold(src); /* the slot */
    PBox *b = phpn_box_of(src);
    if (b) phpn_box_add_ty(b, ty);
    if (slot->t == T_ARRAY && slot->a->rc > 1) slot->a->rc--;
    if (slot->t == T_REF) { PBox *ob = phpn_box_of(slot->p); if (ob) phpn_box_del_ty(ob, ty); }
    slot_drop(slot);
    *slot = phpn_mkref(src);
}

Value phpn_slot_copy(Value v, bool hold) {
    if (v.t != T_REF) return phpn_copy(v);
    PBox *b = phpn_box_of(v.p);
    if (!b || b->rc <= 1) return phpn_copy(*v.p);
    if (hold) b->rc++;
    return v;
}

static Value ref_check1(const PPropInfo *p, Value cur, Value v, bool strict, int op) {
    Value out;
    /* ++/-- of an int past its range gives a float, an error unless the type takes floats */
    if (op && cur.t == T_INT && v.t == T_FLOAT && !phpn_type_accepts(v, p->ty, true, &out)) {
        bool inc = op == 1;
        phpn_throwf(&cls_TypeError, "Cannot %s a reference held by property %s::$%s of type %s past its %s value",
                    inc ? "increment" : "decrement", p->decl->name, p->name, p->ty->name, inc ? "maximal" : "minimal");
    }
    if (phpn_type_accepts(v, p->ty, strict, &out)) return out;
    phpn_throwf(&cls_TypeError, "Cannot assign %s to reference held by property %s::$%s of type %s", phpn_value_name(v),
                p->decl->name, p->name, p->ty->name);
}

Value phpn_prop_incdec_chk(Value *p, Value old, Value v, int strict, int op, const PPropInfo *info) {
    if (!info) { /* a static property: the class that has this slot */
        for (int k = 0; k < phpn_class_table_len && !info; k++) {
            PClass *c = phpn_class_table[k].cls;
            for (int i = 0; c && i < c->n_statics; i++) {
                Value *s = c->statics[i].slot;
                if (s && (s == p || (s->t == T_REF && s->p == p))) { info = c->statics[i].info; break; }
            }
        }
    }
    if (!info || !info->ty) return v;
    Value out;
    if (old.t == T_INT && v.t == T_FLOAT && !phpn_type_accepts(v, info->ty, true, &out)) {
        bool inc = op == 1;
        phpn_throwf(&cls_TypeError, "Cannot %s property %s::$%s of type %s past its %s value", inc ? "increment" : "decrement",
                    info->decl->name, info->name, info->ty->name, inc ? "maximal" : "minimal");
    }
    if (strict == PHPN_STRICT_CUR) strict = phpn_files_strict[PHPN_LOC_FILE(phpn_line)];
    return phpn_prop_check(v, info->ty, strict != 0, info->decl->name, info->name);
}

Value phpn_ref_check(PBox *b, Value v, int strict, int op) {
    if (strict == PHPN_STRICT_CUR) strict = phpn_files_strict[PHPN_LOC_FILE(phpn_line)];
    if (b->ty && b->ty->ty) v = ref_check1(b->ty, b->v, v, strict != 0, op);
    if (b->ty2 && b->ty2->ty) v = ref_check1(b->ty2, b->v, v, strict != 0, op);
    return v;
}

void phpn_lit_ref(Value *arr, Value key, bool has_key, Value *src) {
    src = ref_target(src);
    phpn_ref_hold(src); /* the element */
    if (has_key) phpn_arr_set(arr->a, key, phpn_mkref(src));
    else phpn_arr_push(arr->a, phpn_mkref(src));
    arr->a->refs = true;
}

/* a by-reference parameter of a function an internal function calls (array_reduce(), call_user_func_array()) with a
   value: PHP warns and passes the value */
int phpn_cufa_depth = -1;

Value *phpn_ref_arg_w(int argc, Value *argv, int i, const char *fn, const char *pname, int framed) {
    int d = phpn_depth - framed;
    /* array_walk() / array_walk_recursive() pass the element by reference (phpn passes it as a value and writes it
     * back); their $arg is a value, and warns */
    if (i < argc && argv[i].t != T_REF && argv[i].t != T_UNDEF
        && (phpn_cufa_depth == d || (d > 0 && phpn_frames[d - 1].fi->internal
                                     && (i != 0 || strncmp(phpn_frames[d - 1].fi->fn, "array_walk", 10) != 0))))
        phpn_warn("%s(): Argument #%d ($%s) must be passed by reference, value given", fn, i + 1, pname);
    return phpn_ref_arg(argc, argv, i);
}

Value *phpn_ref_arg(int argc, Value *argv, int i) {
    if (i < argc) {
        if (argv[i].t == T_REF) return argv[i].p;
        return &argv[i];
    }
    return phpn_box();
}

/* first-class callable: strlen(...), $obj->m(...) — a Closure from any callable */
static Value fcc_trampoline(PClosure *self, int argc, Value *argv) { return phpn_call_value(self->cap[0], argc, argv); }

/* one parameter as lib/reflection.php reads it: [name, optional, variadic, byref, type]; with PARAM_DEFAULT the type
 * string goes on after a NUL with the encoded default value (runtime/phpn.h) */
Value phpn_param_row(const PParamInfo *p) {
    Value r = phpn_arr(5);
    phpn_arr_push(r.a, phpn_str_cstr(p->name));
    phpn_arr_push(r.a, phpn_bool(p->flags & PARAM_OPTIONAL));
    phpn_arr_push(r.a, phpn_bool(p->flags & PARAM_VARIADIC));
    phpn_arr_push(r.a, phpn_bool(p->flags & PARAM_BYREF));
    const char *def = phpn_param_def(p);
    phpn_arr_push(r.a, p->type ? phpn_str(p->type, def ? (size_t)(def - p->type) + strlen(def) : strlen(p->type)) : PHPN_NULL);
    return r;
}

/* __fn_params($callable): ['name' => ..., 'params' => [phpn_param_row(), ...]] or null */
PHPN_BUILTIN(__fn_params) {
    (void)self_; (void)argc;
    Value v = argv[0];
    PCallFn fn = NULL;
    while (v.t == T_CLOSURE && v.c->fn == fcc_trampoline) v = v.c->cap[0];
    if (v.t == T_CLOSURE) fn = v.c->fn;
    else if (v.t == T_STRING) {
        const char *s = v.s->data;
        size_t n = v.len;
        if (n && s[0] == '\\') { s++; n--; }
        for (int i = 0; i < phpn_func_table_len; i++)
            if (strlen(phpn_func_table[i].name) == n && strncasecmp(phpn_func_table[i].name, s, n) == 0) { fn = phpn_func_table[i].fn; break; }
    }
    for (int i = 0; fn && i < phpn_fn_infos_len; i++) {
        const PUserFnInfo *f = &phpn_fn_infos[i];
        if (f->fn != fn) continue;
        Value ps = phpn_arr(f->n_params);
        for (int k = 0; k < f->n_params; k++) phpn_arr_push(ps.a, phpn_param_row(&f->params[k]));
        Value r = phpn_arr(2);
        phpn_arr_set(r.a, phpn_str_cstr("name"), phpn_str_cstr(f->name));
        phpn_arr_set(r.a, phpn_str_cstr("params"), ps);
        if (f->file) { /* (kept when the program dumps closures or reflects the attributes of one) */
            phpn_arr_set(r.a, phpn_str_cstr("file"), phpn_str_cstr(f->file));
            phpn_arr_set(r.a, phpn_str_cstr("line"), phpn_int(f->line));
        }
        return r;
    }
    return PHPN_NULL;
}

static void cdi_set(PArr *a, const char *k, Value v) { phpn_arr_set(a, phpn_str_cstr(k), v); }

/* the parameters PHP shows: "$name" / "&$name" => "<required>" / "<optional>" */
static void cdi_params(PArr *a, const PParamInfo *ps, int n) {
    if (n == 0) return;
    int required = 0;
    for (int i = 0; i < n; i++) if (!(ps[i].flags & (PARAM_OPTIONAL | PARAM_VARIADIC))) required = i + 1;
    Value r = phpn_arr(n);
    for (int i = 0; i < n; i++) {
        char k[256];
        snprintf(k, sizeof k, "%s$%s", (ps[i].flags & PARAM_BYREF) ? "&" : "", ps[i].name);
        phpn_arr_set(r.a, phpn_str_cstr(k), phpn_str_cstr(i >= required ? "<optional>" : "<required>"));
    }
    cdi_set(a, "parameter", r);
}

PArr *phpn_closure_debug_info(Value cl) {
    Value r = phpn_arr(4);
    PClosure *c = cl.c;
    if (c->fn == fcc_trampoline) { /* $obj->m(...), Foo::m(...), $f(...) */
        Value cb = c->cap[0];
        PCallable pc = phpn_resolve_callable(cb);
        if (pc.self && pc.self != c) return phpn_closure_debug_info((Value){.t = T_CLOSURE, .c = pc.self});
        if (pc.m) {
            char b[512];
            snprintf(b, sizeof b, "%s::%s", pc.m->decl ? pc.m->decl->name : "", pc.m->name);
            cdi_set(r.a, "function", phpn_str_cstr(b));
            if (!pc.m->is_static && pc.this_.t == T_OBJECT) cdi_set(r.a, "this", phpn_copy(pc.this_));
            cdi_params(r.a, pc.m->params, pc.m->n_params);
            return r.a;
        }
        if (cb.t == T_STRING) cdi_set(r.a, "function", phpn_copy(cb));
        return r.a;
    }
    const PUserFnInfo *f = NULL;
    for (int i = 0; i < phpn_fn_infos_len; i++) if (phpn_fn_infos[i].fn == c->fn) { f = &phpn_fn_infos[i]; break; }
    const char *name = f ? f->name : c->name;
    if (f && f->file && strncmp(name, "{closure", 8) == 0) {
        cdi_set(r.a, "name", phpn_str_cstr(name));
        cdi_set(r.a, "file", phpn_str_cstr(f->file));
        cdi_set(r.a, "line", phpn_int(f->line));
    } else cdi_set(r.a, strncmp(name, "{closure", 8) == 0 ? "name" : "function", phpn_str_cstr(name));
    if (f && (f->n_uses || f->n_statics)) {
        Value st = phpn_arr(f->n_uses + f->n_statics);
        for (int k = 0; k < f->n_uses && k < c->n; k++) {
            const char *n = f->uses[k];
            Value val = c->cap[k];
            if (n[0] == '&') { n++; val = *(Value *)(intptr_t)val.i; }
            phpn_arr_set(st.a, phpn_str_cstr(n), phpn_copy(phpn_deref(val)));
        }
        for (int k = 0; k < f->n_statics; k++)
            phpn_arr_set(st.a, phpn_str_cstr(f->statics[k]), phpn_copy(phpn_deref(*f->static_slots[k])));
        cdi_set(r.a, "static", st);
    }
    if (c->this_.t == T_OBJECT) cdi_set(r.a, "this", phpn_copy(c->this_));
    if (f) cdi_params(r.a, f->params, f->n_params);
    return r.a;
}

/* __closure_uses($closure): the variables a closure captured (name => value), for getClosureUsedVariables() */
PHPN_BUILTIN(__closure_uses) {
    (void)self_; (void)argc;
    Value v = argv[0];
    Value r = phpn_arr(4);
    if (v.t != T_CLOSURE) return r;
    for (int i = 0; i < phpn_fn_infos_len; i++) {
        const PUserFnInfo *f = &phpn_fn_infos[i];
        if (f->fn != v.c->fn) continue;
        for (int k = 0; k < f->n_uses && k < v.c->n; k++) {
            const char *n = f->uses[k];
            Value val = v.c->cap[k];
            if (n[0] == '&') { n++; val = *(Value *)(intptr_t)val.i; }
            phpn_arr_set(r.a, phpn_str_cstr(n), phpn_copy(val));
        }
        break;
    }
    return r;
}

Value phpn_closure_from_callable(Value callable) {
    if (callable.t == T_CLOSURE) return callable;
    phpn_resolve_callable(callable); /* check now and report an error immediately */
    return phpn_closure_new(fcc_trampoline, "{closure}", 1, &callable);
}

/* ...$args: spread arguments from an array */
void phpn_args_spread(Value *arr, Value src) {
    if (src.t == T_OBJECT) { spread_traversable(arr, src, true, NULL); return; }
    if (src.t != T_ARRAY) phpn_throwf(&cls_TypeError, "Only arrays and Traversables can be unpacked, %s given", phpn_value_name(src));
    PArr *s = src.a;
    for (uint32_t i = 0; i < s->used; i++) {
        PEntry *e = &s->e[i];
        if ((e->key.t == T_UNDEF)) continue;
        if (e->key.t == T_STRING) {
            for (uint32_t j = i + 1; j < s->used; j++)
                if (s->e[j].key.t == T_INT) phpn_throwf(&cls_Error, "Cannot use positional argument after named argument during unpacking");
            phpn_throwf(&cls_Error, "Named arguments are not supported yet");
        }
        phpn_arr_push(arr->a, phpn_copy(phpn_deref(e->val)));
    }
}

void phpn_args_spread_named(Value *arr, Value src) {
    if (src.t == T_OBJECT) {
        /* string keys of a Traversable: named arguments, after its positional ones */
        Value bag = phpn_null();
        spread_traversable(arr, src, true, &bag);
        if (bag.t == T_ARRAY) phpn_args_spread_named(arr, bag);
        return;
    }
    if (src.t != T_ARRAY) { phpn_args_spread(arr, src); return; }
    PArr *s = src.a;
    for (uint32_t i = 0; i < s->used; i++) {
        PEntry *e = &s->e[i];
        if (e->key.t == T_UNDEF) continue;
        if (e->key.t != T_STRING) { phpn_arr_push(arr->a, phpn_copy(phpn_deref(e->val))); continue; }
        PArr *d = arr->a;
        Value *last = d->count ? &d->e[d->used - 1].val : NULL;
        if (!last || last->t != T_ARRAY || last->len != PHPN_NAMED_BAG) {
            Value bag = phpn_arr(4);
            bag.len = PHPN_NAMED_BAG;
            phpn_arr_push(d, bag);
            last = &d->e[d->used - 1].val;
        }
        phpn_arr_set(last->a, e->key, phpn_copy(phpn_deref(e->val)));
    }
}

void phpn_variadic_push(Value *arr, Value v) {
    if (v.t == T_ARRAY && v.len == PHPN_NAMED_BAG) {
        PArr *s = v.a;
        for (uint32_t i = 0; i < s->used; i++) {
            PEntry *e = &s->e[i];
            if (e->key.t == T_UNDEF) continue;
            phpn_arr_set(arr->a, e->key, phpn_copy(phpn_deref(e->val)));
        }
        return;
    }
    phpn_arr_push(arr->a, phpn_copy(phpn_deref(v))); /* an argument passed by reference to a by-value parameter */
}

PHPN_BUILTIN(__named_bag) {
    (void)self_; (void)argc;
    Value a = phpn_copy(argv[0]);
    a.len = PHPN_NAMED_BAG;
    return a;
}

/* $$name: the variable of the scope with that name (the compiler passes them all) */
Value phpn_method_name(Value v) {
    v = phpn_deref(v);
    if (v.t != T_STRING) phpn_throwf(&cls_Error, "Method name must be a string");
    return v;
}

Value *phpn_no_this(void) { phpn_throwf(&cls_Error, "Using $this when not in object context"); }

Value *phpn_varvar(Value name, int n, const char *const *names, Value **ptrs, bool write) {
    name = phpn_to_str(name);
    for (int i = 0; i < n; i++) {
        if (strlen(names[i]) == name.len && memcmp(names[i], name.s->data, name.len) == 0) return ptrs[i];
    }
    if (!write) phpn_warn("Undefined variable $%.*s", (int)name.len, name.s->data);
    return phpn_box();
}

void phpn_varrefs_writeback(PhpnVarRefs *r) {
    if (r->arr->t != T_ARRAY) return;
    PArr *a = r->arr->a;
    int i = r->from;
    for (uint32_t j = 0; j < a->used && i < r->argc; j++) {
        if (a->e[j].key.t == T_UNDEF) continue;
        if (r->argv[i].t == T_REF) *r->argv[i].p = phpn_copy(phpn_deref(a->e[j].val));
        i++;
    }
}

Value phpn_func_get_arg(Value args, Value n) {
    int64_t i = phpn_to_int(n);
    if (i < 0) phpn_throwf(&cls_ValueError, "func_get_arg(): Argument #1 ($position) must be greater than or equal to 0");
    if (i >= (int64_t)args.a->count)
        phpn_throwf(&cls_ValueError, "func_get_arg(): Argument #1 ($position) must be less than the number of the arguments passed to the currently executed function");
    Value *v = phpn_arr_lookup(args.a, phpn_int(i));
    return v ? phpn_copy(*v) : PHPN_NULL;
}

/* ---------- constants by run-time name ---------- */

Value (*phpn_builtin_const_fn)(const char *name, size_t len);
static Value dyn_consts; /* define() with a computed name that is not a constant of the program */

/* the constant's storage, a built-in constant's value (in *bv), or NULL */
static Value *const_find(const char *s, size_t n, Value *bv) {
    if (n && s[0] == '\\') { s++; n--; }
    for (int i = 0; i < phpn_const_slots_len; i++) {
        const char *cn = phpn_const_slots[i].name;
        if (strlen(cn) == n && memcmp(cn, s, n) == 0) return phpn_const_slots[i].slot->t != T_UNDEF ? phpn_const_slots[i].slot : NULL;
    }
    if (dyn_consts.t == T_ARRAY) {
        Value *v = phpn_arr_lookup(dyn_consts.a, phpn_str(s, n));
        if (v) return v;
    }
    if (phpn_builtin_const_fn && bv) {
        Value b = phpn_builtin_const_fn(s, n);
        if (b.t != T_UNDEF) { *bv = b; return bv; }
    }
    if (n == 4 && strncasecmp(s, "true", 4) == 0 && bv) { *bv = phpn_bool(true); return bv; }
    if (n == 5 && strncasecmp(s, "false", 5) == 0 && bv) { *bv = phpn_bool(false); return bv; }
    if (n == 4 && strncasecmp(s, "null", 4) == 0 && bv) { *bv = PHPN_NULL; return bv; }
    return NULL;
}

/* "Class::NAME": the class constant (and whether it exists) */
static bool class_const_split(Value name, PClass **cls, char **cname) {
    const char *s = name.s->data;
    const char *sep = memmem(s, name.len, "::", 2);
    if (!sep) return false;
    *cls = phpn_class_lookup(s[0] == '\\' ? s + 1 : s, (size_t)(sep - s) - (s[0] == '\\'), false);
    size_t cl = name.len - (size_t)(sep + 2 - s);
    *cname = phpn_alloc_atomic(cl + 1);
    memcpy(*cname, sep + 2, cl);
    (*cname)[cl] = 0;
    return true;
}

Value phpn_const_dyn_get(Value name) {
    name = phpn_to_str(name);
    PClass *cls;
    char *cname;
    if (class_const_split(name, &cls, &cname)) {
        if (!cls) phpn_throwf(&cls_Error, "Class \"%.*s\" not found", (int)((const char *)memmem(name.s->data, name.len, "::", 2) - name.s->data), name.s->data);
        return phpn_class_const(cls, cname);
    }
    Value b;
    Value *v = const_find(name.s->data, name.len, &b);
    if (!v) phpn_throwf(&cls_Error, "Undefined constant \"%.*s\"", (int)name.len, name.s->data);
    return phpn_copy(*v);
}

Value phpn_const_dyn_get2(Value name, Value fallback) {
    Value b;
    return const_find(name.s->data, name.len, &b) ? phpn_const_dyn_get(name) : phpn_const_dyn_get(fallback);
}

bool phpn_const_dyn_defined(Value name) {
    name = phpn_to_str(name);
    PClass *cls;
    char *cname;
    if (class_const_split(name, &cls, &cname)) {
        if (!cls) return false;
        for (PClass *c = cls; c; c = c->parent)
            for (int i = 0; i < c->n_consts; i++)
                if (strcmp(c->consts[i].name, cname) == 0) return true;
        return false;
    }
    Value b;
    return const_find(name.s->data, name.len, &b) != NULL;
}

/* "_" (8.4 for classes), "let" and "is" (8.6) as a name, also as the last part of a namespaced one: PHP's deprecation
 * when a constant is registered (class_type NULL) or a class name is checked (class_type "a class alias", ...) */
void phpn_reserved_name_deprecation(const char *s, size_t n, const char *class_type) {
    static const char *const words[] = {"_", "let", "is"};
    for (int i = 0; i < 3; i++) {
        const char *w = words[i];
        size_t wl = strlen(w);
        bool hit = (n == wl && (i == 0 ? memcmp(s, w, wl) == 0 : strncasecmp(s, w, wl) == 0))
            || (n > wl && s[n - wl - 1] == '\\'
                && (class_type ? strncasecmp(s + n - wl, w, wl) : memcmp(s + n - wl, w, wl)) == 0);
        if (!hit) continue;
        char msg[128];
        if (class_type) snprintf(msg, sizeof msg, "Using \"%s\" as %s is deprecated since %s", w, class_type, i == 0 ? "8.4" : "8.6");
        else snprintf(msg, sizeof msg, "Calling a constant \"%s\" is deprecated since 8.6", w);
        phpn_error(8192, msg);
        return;
    }
}

Value phpn_const_dyn_define(Value name, Value v, bool warn) {
    name = phpn_to_str(name);
    const char *s = name.s->data;
    size_t n = name.len;
    if (n && s[0] == '\\') { s++; n--; }
    phpn_reserved_name_deprecation(s, n, NULL);
    Value b;
    if (const_find(s, n, &b) || memmem(s, n, "::", 2)) {
        if (warn) phpn_warn("Constant %.*s already defined, this will be an error in PHP 9", (int)n, s);
        return phpn_bool(false);
    }
    for (int i = 0; i < phpn_const_slots_len; i++) {
        const char *cn = phpn_const_slots[i].name;
        if (strlen(cn) == n && memcmp(cn, s, n) == 0) { *phpn_const_slots[i].slot = phpn_copy(v); return phpn_bool(true); }
    }
    if (dyn_consts.t != T_ARRAY) {
        phpn_gc_add_root(&dyn_consts, sizeof(Value));
        dyn_consts = phpn_arr(8);
    }
    phpn_arr_set(dyn_consts.a, phpn_str(s, n), phpn_copy(v));
    return phpn_bool(true);
}

Value *phpn_args_buf(Value arr) {
    PArr *a = arr.a;
    if (a->count == 0) return NULL;
    Value *buf = phpn_alloc(sizeof(Value) * a->count);
    uint32_t j = 0;
    for (uint32_t i = 0; i < a->used; i++) if ((a->e[i].key.t != T_UNDEF)) buf[j++] = phpn_deref(a->e[i].val);
    return buf;
}

/* ---------- index read/write ---------- */

static void warn_undef_key(Value k) {
    if (k.t == T_INT) phpn_warn("Undefined array key %lld", (long long)k.i);
    else phpn_warn("Undefined array key \"%.*s\"", (int)k.len, k.s->data);
}

static Value aa_call(Value obj, const char *m, int argc, Value *argv) {
    const PMethodInfo *mi = phpn_find_method(obj.o->cls, m, strlen(m));
    if (!mi) phpn_throwf(&cls_Error, "Cannot use object of type %s as array", obj.o->cls->name);
    return mi->fn(obj, obj.o->cls, argc, argv);
}

static Value dim_get(Value base, Value key, bool quiet) {
    if (base.t == T_OBJECT) {
        if (quiet && !phpn_truthy(aa_call(base, "offsetExists", 1, &key))) return PHPN_NULL;
        return aa_call(base, "offsetGet", 1, &key);
    }
    if (base.t == T_ARRAY) {
        Value k = dim_key(key);
        Value *v = phpn_arr_lookup(base.a, k);
        if (v) return *v;
        if (!quiet) warn_undef_key(k);
        return PHPN_NULL;
    }
    if (base.t == T_STRING) {
        if (key.t != T_INT) {
            int64_t iv; double dv; bool tr;
            if (key.t == T_STRING && phpn_numeric(key.s->data, key.len, &iv, &dv, &tr) == T_INT && (!tr || !quiet)) {
                if (tr) phpn_warn("Illegal string offset \"%.*s\"", (int)key.len, key.s->data); /* leading-numeric "1x" */
                key = phpn_int(iv);
            } else if (key.t == T_FLOAT || key.t == T_BOOL || key.t == T_NULL) {
                if (!quiet) phpn_warn("String offset cast occurred");
                key = phpn_int(key.t == T_FLOAT ? (isfinite(key.f) && fabs(key.f) < 9.2e18 ? (int64_t)key.f : 0) : phpn_to_int(key));
            } else {
                if (quiet) return PHPN_NULL;
                phpn_throwf(&cls_TypeError, "Cannot access offset of type %s on string", phpn_type_name(key));
            }
        }
        int64_t i = key.i;
        if (i < 0) i += base.len;
        if (i < 0 || i >= (int64_t)base.len) {
            if (!quiet) phpn_warn("Uninitialized string offset %lld", (long long)key.i);
            return quiet ? PHPN_NULL : phpn_str("", 0);
        }
        return phpn_str(base.s->data + i, 1);
    }
    if (!quiet) phpn_warn("Trying to access array offset on %s", phpn_value_name(base));
    return PHPN_NULL;
}

Value phpn_dim_get_slow(Value base, Value key) { return dim_get(base, key, false); }
Value phpn_dim_get_quiet(Value base, Value key) { return dim_get(base, key, true); }

void phpn_stroff_error(int op) {
    phpn_throwf(&cls_Error, op == 1 ? "Cannot increment/decrement string offsets"
        : op == 3 ? "Cannot create references to/from string offsets" : "Cannot use string offset as an object");
}

static void make_writable_array(Value *base) {
    if (base->t == T_OBJECT) /* $obj[k][j] = ... or $obj[k] += ...: the ArrayAccess result is temporary */
        phpn_throwf(&cls_Error, "Indirect modification of overloaded element of %s has no effect", base->o->cls->name);
    if (base->t == T_NULL) { *base = phpn_arr(8); return; }
    if (base->t == T_ARRAY) { phpn_sep(base); return; }
    if (base->t == T_STRING) phpn_throwf(&cls_Error, "Cannot use string offset as an array"); /* $s[0][1] = v */
    if (base->t == T_BOOL && !base->i) { *base = phpn_arr(8); return; }
    phpn_throwf(&cls_Error, "Cannot use a scalar value as an array");
}

/* $x[k] = v; ArrayAccess::offsetSet if $x is an object */
Value phpn_dim_assign_slow(Value *base, Value key, Value v, bool append) {
    if (base->t == T_OBJECT) {
        Value args[2] = {append ? PHPN_NULL : key, v};
        aa_call(*base, "offsetSet", 2, args);
        return v;
    }
    if (base->t == T_STRING) {
        /* $s[i] = 'x': a copy with byte i replaced (padded with spaces past the end), as in PHP */
        if (append) phpn_throwf(&cls_Error, "[] operator not supported for strings");
        int64_t i;
        if (key.t == T_INT) i = key.i;
        else {
            int64_t iv; double dv; bool tr;
            if (key.t == T_STRING && phpn_numeric(key.s->data, key.len, &iv, &dv, &tr) == T_INT) {
                if (tr) phpn_warn("Illegal string offset \"%.*s\"", (int)key.len, key.s->data);
                i = iv;
            } else if (key.t == T_FLOAT || key.t == T_BOOL || key.t == T_NULL) {
                phpn_warn("String offset cast occurred");
                i = key.t == T_FLOAT ? (isfinite(key.f) && fabs(key.f) < 9.2e18 ? (int64_t)key.f : 0) : phpn_to_int(key);
            } else phpn_throwf(&cls_TypeError, "Cannot access offset of type %s on string", phpn_type_name(key));
        }
        size_t len = base->len;
        if (i < 0) {
            if (i + (int64_t)len < 0) { phpn_warn("Illegal string offset %lld", (long long)i); return PHPN_NULL; }
            i += (int64_t)len;
        }
        Value sv = v.t == T_STRING ? v : phpn_to_str(v);
        if (sv.len == 0) phpn_throwf(&cls_Error, "Cannot assign an empty string to a string offset");
        if (sv.len > 1) phpn_warn("Only the first byte will be assigned to the string offset");
        size_t nl = (size_t)i >= len ? (size_t)i + 1 : len;
        char *p;
        Value ns = phpn_str_alloc(nl, &p);
        if (len) memcpy(p, base->s->data, len);
        if ((size_t)i > len) memset(p + len, ' ', (size_t)i - len);
        p[i] = sv.s->data[0];
        *base = ns;
        return phpn_str(p + i, 1);
    }
    return phpn_assign(append ? phpn_dim_append_w(base) : phpn_dim_w(base, key), v);
}

/* $weakMap[$obj][] = v, $weakMap[$obj]['k'] = v: PHP's WeakMap hands out the slot of the value (lib/weak.php keeps
   the values in its private $values array, by object id). PHP 8.6: a missing key is added first (null), as in an array */
static Value *weakmap_slot(Value *base, Value key) {
    if (base->t != T_OBJECT || strcmp(base->o->cls->name, "WeakMap") != 0 || key.t != T_OBJECT) return NULL;
    Value *vals = phpn_prop_w(*base, "values", 6, NULL, base->o->cls);
    if (vals->t != T_ARRAY || !phpn_arr_lookup(vals->a, phpn_int(key.o->id))) {
        Value args[2] = {key, PHPN_NULL};
        aa_call(*base, "offsetSet", 2, args);
        vals = phpn_prop_w(*base, "values", 6, NULL, base->o->cls);
    }
    phpn_sep(vals);
    return phpn_arr_slot(vals->a, phpn_int(key.o->id));
}

/* $obj[k][j] = v, $obj[] [j] = v, &$obj[k]: offsetGet(k) (null for []). An offsetGet() that returns by reference
   gives the storage it returned; an object is written to as it is; any other value is a temporary, with PHP's notice */
static Value *aa_get_w(Value *base, Value key) {
    int d = phpn_depth;
    Value inner = aa_call(*base, "offsetGet", 1, &key);
    Value *p = phpn_retref_match(inner, d);
    if (p) return p;
    if (inner.t != T_OBJECT) {
        char m[512];
        snprintf(m, sizeof m, "Indirect modification of overloaded element of %s has no effect", base->o->cls->name);
        phpn_error(8, m);
    }
    Value *box = phpn_box();
    *box = inner;
    return box;
}

Value phpn_dim_assign_cv(Value *base, Value key, bool has_key, Value *src) {
    if (base->t == T_ARRAY) {
        Value *slot = has_key ? phpn_dim_w(base, key) : phpn_dim_append_w(base);
        return phpn_rassign(slot, phpn_copy(*src), false); /* (no separation now: the array may hold itself) */
    }
    Value v = phpn_copy(*src);
    return has_key ? phpn_dim_assign(base, key, v) : phpn_dim_append_assign(base, v);
}

Value *phpn_dim_w_slow(Value *base, Value key) {
    Value *wm = weakmap_slot(base, key);
    if (wm) return wm;
    if (base->t == T_OBJECT) {
        /* $obj[k][j] = v: offsetGet(k); when it returns an object, the write goes to that object
           ($container['config']['key'] = v with an ArrayAccess config) */
        return aa_get_w(base, key);
    }
    make_writable_array(base);
    return phpn_arr_slot(base->a, dim_key(key));
}

/* $a[k] += v, $a[k]++: a read and a write; a missing key warns as a read does and is then added */
Value *phpn_dim_rw_slow(Value *base, Value key) {
    if (base->t != T_ARRAY && base->t != T_NULL) return phpn_dim_w(base, key);
    Value k = dim_key(key);
    if (base->t == T_NULL || !phpn_arr_lookup(base->a, k)) warn_undef_key(k);
    return phpn_dim_w(base, k);
}

Value *phpn_dim_append_w_slow(Value *base) {
    if (base->t == T_OBJECT) return aa_get_w(base, PHPN_NULL);
    if (base->t == T_STRING) phpn_throwf(&cls_Error, "[] operator not supported for strings");
    make_writable_array(base);
    phpn_arr_push(base->a, PHPN_NULL);
    return &base->a->e[base->a->used - 1].val;
}

bool phpn_isset_dim(Value base, Value key) {
    if (base.t == T_OBJECT) {
        /* ArrayObject / ArrayIterator (written in PHP): isset() looks at the element's value, as PHP's handler does */
        const PMethodInfo *h = phpn_find_method(base.o->cls, "__phpn_isset_dim", 16);
        if (h && !h->is_static) return phpn_truthy(h->fn(base, base.o->cls, 1, &key));
        return phpn_truthy(aa_call(base, "offsetExists", 1, &key)); /* PHP: offsetExists only */
    }
    Value v = dim_get(base, key, true);
    return v.t != T_NULL;
}

void phpn_unset_dim(Value *base, Value key) {
    if (base->t == T_OBJECT) { aa_call(*base, "offsetUnset", 1, &key); return; }
    if (base->t == T_STRING) phpn_throwf(&cls_Error, "Cannot unset string offsets");
    if (base->t == T_INT || base->t == T_FLOAT || (base->t == T_BOOL && base->i))
        phpn_throwf(&cls_Error, "Cannot unset offset in a non-array variable");
    if (base->t != T_ARRAY) return;
    phpn_sep(base);
    key = phpn_key_norm(key);
    Value old = PHPN_NULL;
    if (phpn_eager_live) {
        Value *p = phpn_arr_lookup(base->a, key);
        if (p) old = *p;
    }
    phpn_arr_del(base->a, key);
    phpn_dtor_drop(old, true);
}

/* owning array variables (src/Compiler/OwnVars.php): each object in the array is the only reference to it */
void phpn_own_release_arr(Value v) {
    if (v.t != T_ARRAY || v.a->rc != 1) { phpn_dtor_drop(v, true); return; }
    PArr *a = v.a;
    for (uint32_t i = 0; i < a->used; i++) /* (PHP destroys an array's elements in order) */
        if (a->e[i].key.t != T_UNDEF && a->e[i].val.t == T_OBJECT) phpn_own_release(a->e[i].val);
}
Value phpn_own_assign_arr(Value *dst, Value v) {
    Value old = *dst;
    *dst = v;
    phpn_own_release_arr(old);
    return v;
}
Value phpn_own_dim_set(Value *base, Value key, Value v) {
    if (base->t != T_ARRAY) return phpn_dim_assign(base, key, v);
    Value *p = phpn_dim_w(base, key);
    Value old = *p;
    *p = v;
    phpn_own_release(old);
    return v;
}
Value phpn_own_dim_append(Value *base, Value v) {
    if (base->t != T_ARRAY) return phpn_dim_append_assign(base, v);
    *phpn_dim_append_w(base) = v;
    return v;
}
void phpn_own_unset_dim(Value *base, Value key) {
    if (base->t != T_ARRAY) { phpn_unset_dim(base, key); return; }
    phpn_sep(base);
    key = phpn_key_norm(key);
    Value *p = phpn_arr_lookup(base->a, key);
    Value old = p ? *p : PHPN_NULL;
    phpn_arr_del(base->a, key);
    phpn_own_release(old);
}

/* phpn_assign() over an array, object or closure while objects with __destruct exist: the old value is dropped */
Value phpn_assign_drop(Value *dst, Value v) {
    Value old = *dst;
    if (old.t == T_ARRAY && old.a->rc > 1) old.a->rc--;
    *dst = v;
    phpn_dtor_drop_slow(old, v.t == T_NULL);
    return v;
}

/* ================= conversions ================= */

const char *phpn_type_name(Value v) {
    switch (v.t) {
    case T_NULL: return "null";
    case T_BOOL: return "bool";
    case T_INT: return "int";
    case T_FLOAT: return "float";
    case T_STRING: return "string";
    case T_ARRAY: return "array";
    case T_OBJECT: return v.o->cls->name;
    case T_RESOURCE: return v.r->closed ? "resource (closed)" : "resource";
    default: return "Closure";
    }
}

/* PHP's zend_zval_value_name: like phpn_type_name, but true/false for booleans ("..., true given") */
const char *phpn_value_name(Value v) {
    if (v.t == T_BOOL) return v.i ? "true" : "false";
    return phpn_type_name(v);
}

bool phpn_truthy_slow(Value v) {
    switch (v.t) {
    case T_STRING: return !(v.len == 0 || (v.len == 1 && v.s->data[0] == '0'));
    case T_ARRAY: return v.a->count > 0;
    default: return true;
    }
}

static inline bool is_ws(char c) { return c == ' ' || c == '\t' || c == '\n' || c == '\r' || c == '\v' || c == '\f'; }

/* PHP 8 numeric string rules. Returns: 0 (not numeric), T_INT or T_FLOAT.
 * trailing=true: a string with only a numeric prefix, like "12abc". */
int phpn_numeric(const char *s, size_t n, int64_t *iv, double *dv, bool *trailing) {
    size_t i = 0;
    *trailing = false;
    while (i < n && is_ws(s[i])) i++;
    size_t start = i;
    if (i < n && (s[i] == '+' || s[i] == '-')) i++;
    size_t digits = 0;
    while (i < n && s[i] >= '0' && s[i] <= '9') { i++; digits++; }
    bool isfloat = false;
    if (i < n && s[i] == '.') {
        size_t j = i + 1, fd = 0;
        while (j < n && s[j] >= '0' && s[j] <= '9') { j++; fd++; }
        if (digits + fd > 0) { isfloat = true; i = j; digits += fd; }
    }
    if (digits == 0) return 0;
    if (i < n && (s[i] == 'e' || s[i] == 'E')) {
        size_t j = i + 1;
        if (j < n && (s[j] == '+' || s[j] == '-')) j++;
        if (j < n && s[j] >= '0' && s[j] <= '9') {
            while (j < n && s[j] >= '0' && s[j] <= '9') j++;
            isfloat = true;
            i = j;
        }
    }
    size_t end = i;
    while (i < n && is_ws(s[i])) i++;
    if (i < n) *trailing = true;
    if (!isfloat && digits <= 18) { /* fits in int64: no copy, no strtoll */
        const char *q = s + start;
        bool neg = *q == '-';
        if (*q == '-' || *q == '+') q++;
        int64_t v = 0;
        for (const char *qe = s + end; q < qe; q++) v = v * 10 + (*q - '0');
        *iv = neg ? -v : v;
        return T_INT;
    }

    char tmp[128];
    char *buf = tmp;
    size_t len = end - start;
    if (len >= sizeof tmp) buf = phpn_alloc_atomic(len + 1);
    memcpy(buf, s + start, len);
    buf[len] = 0;
    int type;
    if (!isfloat) {
        errno = 0;
        long long v = strtoll(buf, NULL, 10);
        if (errno == ERANGE) { *dv = strtod(buf, NULL); type = T_FLOAT; }
        else { *iv = v; type = T_INT; }
    } else {
        *dv = strtod(buf, NULL);
        type = T_FLOAT;
    }
    if (buf != tmp) phpn_free(buf);
    return type;
}

/* float -> int: out of range, modular (2^64) arithmetic like PHP */
static int64_t dval_to_lval(double d) {
    if (!isfinite(d)) return 0;
    if (d < 9223372036854775808.0 && d >= -9223372036854775808.0) return (int64_t)d;
    double two64 = 18446744073709551616.0;
    double dmod = fmod(d, two64);
    if (dmod < 0) dmod += two64;
    if (dmod >= 9223372036854775808.0) dmod -= two64;
    return (int64_t)dmod;
}

/* numeric string -> int: out of range, "clamps" to the limit */
static int64_t dval_to_lval_cap(double d) {
    if (isnan(d)) return 0;
    if (d >= 9223372036854775808.0) return INT64_MAX;
    if (d < -9223372036854775808.0) return INT64_MIN;
    return (int64_t)d;
}

/* (int) / (float) of an object (warning), or an object compared with a number (notice): it counts as 1 */
static void obj_conv_error(int level, Value v, const char *to) {
    char m[300];
    snprintf(m, sizeof m, "Object of class %s could not be converted to %s", v.t == T_CLOSURE ? "Closure" : v.o->cls->name, to);
    phpn_error(level, m);
}

int64_t phpn_to_int(Value v) {
    switch (v.t) {
    case T_NULL: return 0;
    case T_BOOL: case T_INT: return v.i;
    case T_FLOAT: return dval_to_lval(v.f);
    case T_STRING: {
        int64_t iv; double dv; bool tr;
        int t = phpn_numeric(v.s->data, v.len, &iv, &dv, &tr);
        if (t == T_INT) return iv;
        if (t == T_FLOAT) return dval_to_lval_cap(dv);
        return 0;
    }
    case T_ARRAY: return v.a->count ? 1 : 0;
    case T_RESOURCE: return v.r->id;
    case T_OBJECT: case T_CLOSURE: obj_conv_error(2, v, "int"); return 1;
    default: return 1;
    }
}

double phpn_to_float(Value v) {
    switch (v.t) {
    case T_NULL: return 0;
    case T_BOOL: case T_INT: return (double)v.i;
    case T_FLOAT: return v.f;
    case T_STRING: {
        int64_t iv; double dv; bool tr;
        int t = phpn_numeric(v.s->data, v.len, &iv, &dv, &tr);
        if (t == T_INT) return (double)iv;
        if (t == T_FLOAT) return dv;
        return 0;
    }
    case T_ARRAY: return v.a->count ? 1 : 0;
    case T_OBJECT: case T_CLOSURE: obj_conv_error(2, v, "float"); return 1;
    default: return 1;
    }
}

/* ---- exact decimal rounding of doubles (no snprintf/strtod) ----
 * printf's "%.*f" / "%.*e" round the exact binary value of a double to the requested decimal digits (ties to even);
 * strtod rounds a decimal correctly. Both are slow in glibc (multi-precision arithmetic for every call). For the
 * common magnitudes the same results come from 128-bit integer arithmetic: a double is m * 2^q with m < 2^53, so
 * x * 10^s = m * 5^s * 2^(q+s) is an exact integer product followed by an exact shift. The functions return false
 * when the value is out of their range, and the callers then use snprintf/strtod as before. */
#ifdef __SIZEOF_INT128__
static const uint64_t pow5_u64[28] = {1ULL, 5ULL, 25ULL, 125ULL, 625ULL, 3125ULL, 15625ULL, 78125ULL, 390625ULL, 1953125ULL,
    9765625ULL, 48828125ULL, 244140625ULL, 1220703125ULL, 6103515625ULL, 30517578125ULL, 152587890625ULL, 762939453125ULL,
    3814697265625ULL, 19073486328125ULL, 95367431640625ULL, 476837158203125ULL, 2384185791015625ULL,
    11920928955078125ULL, 59604644775390625ULL, 298023223876953125ULL, 1490116119384765625ULL, 7450580596923828125ULL};
#endif
static const double pow10_exact[23] = {1e0, 1e1, 1e2, 1e3, 1e4, 1e5, 1e6, 1e7, 1e8, 1e9, 1e10, 1e11,
    1e12, 1e13, 1e14, 1e15, 1e16, 1e17, 1e18, 1e19, 1e20, 1e21, 1e22};

/* *out = x * 10^s rounded to an integer, ties to even, and *flr = the same value rounded down (x > 0 finite);
 * false if |s| > 27 or the result is >= 2^64 */
static bool dec_scale(double x, int s, uint64_t *out, uint64_t *flr) {
#ifdef __SIZEOF_INT128__
    typedef unsigned __int128 u128;
    if (s > 27 || s < -27 || !(x > 0) || isinf(x)) return false;
    int e;
    double fr = frexp(x, &e);
    uint64_t m = (uint64_t)ldexp(fr, 53); /* exact: x = m * 2^(e-53) */
    int q = e - 53;
    if (s >= 0) {
        u128 p = (u128)m * pow5_u64[s];
        int sh = q + s;
        if (sh >= 0) {
            if (sh >= 64 || (p >> (64 - sh)) != 0) return false;
            p <<= sh;
            if (p >> 64) return false;
            *out = *flr = (uint64_t)p;
            return true;
        }
        int r = -sh;
        if (r >= 120) { *out = *flr = 0; return true; } /* p < 2^117: the value is below 0.5 */
        u128 n = p >> r, rem = p - (n << r), half = (u128)1 << (r - 1);
        if (n >> 64) return false;
        *flr = (uint64_t)n;
        if (rem > half || (rem == half && (n & 1))) n++;
        if (n >> 64) return false;
        *out = (uint64_t)n;
        return true;
    }
    int t = -s;
    if (q > 70) return false;
    u128 a = q >= 0 ? (u128)m << q : (u128)m;
    int dsh = t + (q < 0 ? -q : 0);
    if (dsh > 62) {
        /* the value is m / 2^dsh / 5^t with dsh > 62: below 2^53 / 2^63 < 0.5 unless q >= 0 (then dsh = t <= 27) */
        *out = *flr = 0;
        return true;
    }
    u128 d = (u128)pow5_u64[t] << dsh;
    u128 n = a / d, rem = a - n * d;
    if (n >> 64) return false;
    *flr = (uint64_t)n;
    if (2 * rem > d || (2 * rem == d && (n & 1))) n++;
    if (n >> 64) return false;
    *out = (uint64_t)n;
    return true;
#else
    (void)x; (void)s; (void)out; (void)flr;
    return false;
#endif
}

bool phpn_dec_scale_round(double x, int s, uint64_t *out) {
    uint64_t f;
    return dec_scale(x, s, out, &f);
}

/* the double nearest to n * 10^k (what strtod gives for that decimal); false if not computable exactly here */
bool phpn_dec_to_double(uint64_t n, int k, double *out) {
    if (n > (1ULL << 53) || k > 22 || k < -22) return false;
    double v = (double)n; /* exact */
    *out = k >= 0 ? v * pow10_exact[k] : v / pow10_exact[-k]; /* one correctly rounded IEEE operation */
    return true;
}

/* the digits of "%.*e" with `prec` decimals (x > 0 finite): x ~ *n * 10^(*e10 - prec), 10^prec <= *n < 10^(prec+1) */
bool phpn_dec_digits(double x, int prec, uint64_t *n, int *e10) {
    if (prec < 0 || prec > 18 || !(x > 0) || isinf(x)) return false;
    int e = (int)floor(log10(x));
    uint64_t lo = 1;
    for (int i = 0; i < prec; i++) lo *= 10;
    uint64_t hi = lo * 10;
    /* log10() can be off by one next to a power of ten: the exponent is the one where the exact value (rounded
     * down) has prec+1 digits; rounding may then carry into a new digit, as in printf ("9.996" -> "1.00e+01") */
    for (int tries = 0; tries < 4; tries++) {
        uint64_t v, f;
        if (!dec_scale(x, prec - e, &v, &f)) return false;
        if (f < lo) { e--; continue; }
        if (f >= hi) { e++; continue; }
        if (v == hi) { v = lo; e++; }
        *n = v;
        *e10 = e;
        return true;
    }
    return false;
}

/* snprintf(buf, cap, "%.*f", prec, v) without printf for the common range (cap >= 48); returns the length written */
size_t phpn_fmt_fixed(char *buf, size_t cap, double v, int prec) {
    uint64_t n;
    double a = fabs(v);
    bool near = false;
    /* fast path: a * 10^prec (one rounding of a product of exact operands, so within 2^-13 of the exact value when it
     * is below 2^40) clearly next to an integer N: the exact value rounds to N as well */
    if (prec >= 0 && prec <= 15 && a < 1099511627776.0 / pow10_exact[prec]) {
        double x = a * pow10_exact[prec];
        n = (uint64_t)(x + 0.5);
        near = fabs(x - (double)n) < 1e-3;
    }
    if (near || (prec >= 0 && prec <= 19 && isfinite(v) && (a == 0 || phpn_dec_scale_round(a, prec, &n)))) {
        if (a == 0) n = 0;
        char tmp[24];
        int nd = 0;
        do { tmp[nd++] = (char)('0' + n % 10); n /= 10; } while (n);
        while (nd <= prec) tmp[nd++] = '0'; /* at least one digit before the point */
        char *o = buf;
        if (signbit(v)) *o++ = '-';
        for (int i = nd - 1; i >= prec; i--) *o++ = tmp[i];
        if (prec > 0) {
            *o++ = '.';
            for (int i = prec - 1; i >= 0; i--) *o++ = tmp[i];
        }
        *o = 0;
        return (size_t)(o - buf);
    }
    int r = snprintf(buf, cap, "%.*f", prec, v);
    return r < 0 ? 0 : (size_t)r >= cap ? cap - 1 : (size_t)r;
}

/* the ini settings "precision" (string conversion, echo, print_r) and "serialize_precision" (var_dump, var_export,
 * json_encode, serialize); -1 is the shortest form that converts back to the same float */
int phpn_precision = 14;
int phpn_serialize_precision = -1;

static size_t fmt_double(char *out, double d, int precision, bool shortest);
/* PHP float formatting: precision=14 (echo) or 17 (var_dump, shortest exact representation) */
size_t phpn_fmt_double(char *out, double d, int precision) { return fmt_double(out, d, precision, precision == 17); }
/* zend_gcvt() with an ini precision: -1 (or less) the shortest form, 0 one digit, otherwise that many digits */
size_t phpn_fmt_double_prec(char *out, double d, int precision) {
    if (precision < 0) return fmt_double(out, d, 17, true);
    if (precision == 0) precision = 1;
    if (precision > 40) precision = 40;
    return fmt_double(out, d, precision, false);
}

static size_t fmt_double(char *out, double d, int precision, bool shortest) {
    if (isnan(d)) { strcpy(out, "NAN"); return 3; }
    if (isinf(d)) { strcpy(out, d < 0 ? "-INF" : "INF"); return strlen(out); }
    char *o = out;
    if (signbit(d)) { *o++ = '-'; d = -d; }
    if (d == 0) { *o++ = '0'; *o = 0; return (size_t)(o - out); }

    char digits[48];
    int nd = 0, decpt;
    /* fast path, no snprintf/strtod: the shortest decimal m / 10^k (m < 10^15, k <= 8) that converts back to d.
     * m and 10^k are exact doubles and IEEE division rounds correctly, so m / 10^k == d is exactly "strtod gives d".
     * A form with at most 15 (or `precision`) digits is also what rounding d to that many digits gives,
     * so the output is the same as the general path below. */
    static const double p10[] = {1, 1e1, 1e2, 1e3, 1e4, 1e5, 1e6, 1e7, 1e8};
    double lim = precision >= 15 ? 1e15 : 1e14;
    if ((precision == 14 || precision == 15 || shortest) && d >= 1e-5 && d < lim) {
        for (int k = 0; k <= 8; k++) {
            double t = d * p10[k];
            if (t >= lim) break;
            double m = (double)(int64_t)(t + 0.5);
            if (m / p10[k] != d) continue;
            char tmpd[24];
            int64_t mi = (int64_t)m;
            int n = 0;
            while (mi) { tmpd[n++] = (char)('0' + mi % 10); mi /= 10; }
            decpt = n - k;
            int skip = 0;
            while (skip < n - 1 && tmpd[skip] == '0') skip++; /* trailing zeros (tmpd is reversed) */
            for (int i = n - 1; i >= skip; i--) digits[nd++] = tmpd[i];
            goto format;
        }
    }
    /* the same digits as the snprintf/strtod path below, with exact integer arithmetic (see phpn_dec_digits) */
    if (d >= 2.2250738585072014e-308 && precision >= 1 && precision <= 17) {
        uint64_t n = 0;
        int e10 = 0, p = shortest ? 15 : precision;
        bool ok = true;
        for (;; p++) {
            if (!phpn_dec_digits(d, p - 1, &n, &e10)) { ok = false; break; }
            if (!shortest || p == 17) break;
            double back;
            if (!phpn_dec_to_double(n, e10 - (p - 1), &back)) {
                char t2[40];
                snprintf(t2, sizeof t2, "%llue%d", (unsigned long long)n, e10 - (p - 1));
                back = strtod(t2, NULL);
            }
            if (back == d) break;
        }
        if (ok) {
            char tmpd[24];
            int n2 = 0;
            while (n) { tmpd[n2++] = (char)('0' + n % 10); n /= 10; }
            int skip = 0;
            while (skip < n2 - 1 && tmpd[skip] == '0') skip++;
            for (int i = n2 - 1; i >= skip; i--) digits[nd++] = tmpd[i];
            decpt = e10 + 1;
            goto format;
        }
        nd = 0;
    }
    char tmp[80];
    if (shortest) {
        /* shortest round-trip representation. If 15 significant digits round-trip, the shortest
         * form is those digits without trailing zeros (a double is within 2^-53 relative of its
         * shortest decimal, far below half a unit in the 15th digit), so only 15, 16, 17 are tried */
        for (int p = d < 2.2250738585072014e-308 ? 1 : 15; p <= 17; p++) { /* subnormals: fewer digits */
            snprintf(tmp, sizeof tmp, "%.*e", p - 1, d);
            if (strtod(tmp, NULL) == d) break;
        }
    } else {
        snprintf(tmp, sizeof tmp, "%.*e", precision - 1, d);
    }
    /* tmp: "d.ddddde[+-]XX" -> digits and exponent */
    {
        char *p = tmp;
        while (*p && *p != 'e') { if (*p != '.') digits[nd++] = *p; p++; }
        decpt = atoi(p + 1) + 1;
        while (nd > 1 && digits[nd - 1] == '0') nd--;
    }
format:;
    int exp10 = decpt - 1;

    if (decpt < -3 || decpt > precision) {
        *o++ = digits[0];
        *o++ = '.';
        if (nd > 1) { memcpy(o, digits + 1, nd - 1); o += nd - 1; }
        else *o++ = '0';
        o += sprintf(o, "E%c%d", exp10 < 0 ? '-' : '+', exp10 < 0 ? -exp10 : exp10);
    } else if (decpt <= 0) {
        *o++ = '0';
        *o++ = '.';
        for (int i = 0; i < -decpt; i++) *o++ = '0';
        memcpy(o, digits, nd);
        o += nd;
    } else {
        for (int i = 0; i < decpt; i++) *o++ = i < nd ? digits[i] : '0';
        if (nd > decpt) {
            *o++ = '.';
            memcpy(o, digits + decpt, nd - decpt);
            o += nd - decpt;
        }
    }
    *o = 0;
    return (size_t)(o - out);
}

size_t phpn_fmt_int(char *buf, int64_t v);
/* int -> string (without snprintf, fast) */
size_t phpn_fmt_int(char *buf, int64_t v) {
    static const char pairs[201] = "00010203040506070809101112131415161718192021222324252627282930313233343536373839"
                                   "40414243444546474849505152535455565758596061626364656667686970717273747576777879"
                                   "8081828384858687888990919293949596979899";
    char tmp[24];
    char *t = tmp + sizeof tmp;
    uint64_t u = v < 0 ? (uint64_t)0 - (uint64_t)v : (uint64_t)v;
    while (u >= 100) { /* two digits per division */
        unsigned r = (unsigned)(u % 100);
        u /= 100;
        t -= 2;
        t[0] = pairs[2 * r];
        t[1] = pairs[2 * r + 1];
    }
    if (u >= 10) { t -= 2; t[0] = pairs[2 * u]; t[1] = pairs[2 * u + 1]; }
    else *--t = (char)('0' + u);
    size_t len = 0;
    if (v < 0) buf[len++] = '-';
    size_t nd = (size_t)(tmp + sizeof tmp - t);
    memcpy(buf + len, t, nd);
    len += nd;
    buf[len] = 0;
    return len;
}

Value phpn_to_str(Value v) {
    char buf[64];
    switch (v.t) {
    case T_STRING: return v;
    case T_NULL: return phpn_str("", 0);
    case T_BOOL: return v.i ? phpn_str("1", 1) : phpn_str("", 0);
    case T_INT: return phpn_str(buf, phpn_fmt_int(buf, v.i));
    case T_FLOAT: return phpn_str(buf, __builtin_expect(phpn_precision == 14, 1) ? phpn_fmt_double(buf, v.f, 14) : phpn_fmt_double_prec(buf, v.f, phpn_precision));
    case T_ARRAY:
        phpn_warn("Array to string conversion");
        return phpn_str("Array", 5);
    case T_OBJECT:
        return phpn_obj_to_str(v);
    case T_RESOURCE:
        return phpn_str(buf, (size_t)snprintf(buf, sizeof buf, "Resource id #%u", v.r->id));
    default:
        phpn_throwf(&cls_Error, "Object of class Closure could not be converted to string");
    }
}

static const char *op_name(const char *op) { return op; }

/* Convert an operand to a number for arithmetic (PHP 8 rules) */
Value phpn_to_number(Value v, const char *op, Value other, bool left) {
    switch (v.t) {
    case T_INT: case T_FLOAT: return v;
    case T_NULL: return phpn_int(0);
    case T_BOOL: return phpn_int(v.i);
    case T_STRING: {
        int64_t iv; double dv; bool tr;
        int t = phpn_numeric(v.s->data, v.len, &iv, &dv, &tr);
        if (t == 0) {
            Value l = left ? v : other, r = left ? other : v;
            phpn_throwf(&cls_TypeError, "Unsupported operand types: %s %s %s",
                       phpn_type_name(l), op_name(op), phpn_type_name(r));
        }
        if (tr) phpn_warn("A non-numeric value encountered");
        return t == T_INT ? phpn_int(iv) : phpn_float(dv);
    }
    default: {
        Value l = left ? v : other, r = left ? other : v;
        phpn_throwf(&cls_TypeError, "Unsupported operand types: %s %s %s",
                   phpn_type_name(l), op_name(op), phpn_type_name(r));
    }
    }
}

bool (*phpn_obj_op_hook)(const char *op, Value a, Value b, Value *res);

#define NUM_OPERANDS(opstr)                       \
    if ((a.t == T_OBJECT || b.t == T_OBJECT) && phpn_obj_op_hook) { \
        Value r_; \
        if (phpn_obj_op_hook(opstr, a, b, &r_)) return r_; \
    } \
    Value x = phpn_to_number(a, opstr, b, true);  \
    Value y = phpn_to_number(b, opstr, a, false);

Value phpn_add_slow(Value a, Value b) {
    if (a.t == T_ARRAY && b.t == T_ARRAY) {
        Value r = phpn_arr_value(phpn_arr_dup(a.a));
        PArr *s = b.a;
        for (uint32_t i = 0; i < s->used; i++) {
            PEntry *e = &s->e[i];
            if ((e->key.t == T_UNDEF)) continue;
            if (!phpn_arr_lookup(r.a, e->key)) phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
        }
        return r;
    }
    NUM_OPERANDS("+");
    if (x.t == T_INT && y.t == T_INT) {
        int64_t r;
        if (!__builtin_add_overflow(x.i, y.i, &r)) return phpn_int(r);
        return phpn_float((double)x.i + (double)y.i);
    }
    return phpn_float(phpn_to_float(x) + phpn_to_float(y));
}

Value phpn_sub_slow(Value a, Value b) {
    NUM_OPERANDS("-");
    if (x.t == T_INT && y.t == T_INT) {
        int64_t r;
        if (!__builtin_sub_overflow(x.i, y.i, &r)) return phpn_int(r);
        return phpn_float((double)x.i - (double)y.i);
    }
    return phpn_float(phpn_to_float(x) - phpn_to_float(y));
}

Value phpn_mul_slow(Value a, Value b) {
    NUM_OPERANDS("*");
    if (x.t == T_INT && y.t == T_INT) {
        int64_t r;
        if (!__builtin_mul_overflow(x.i, y.i, &r)) return phpn_int(r);
        return phpn_float((double)x.i * (double)y.i);
    }
    return phpn_float(phpn_to_float(x) * phpn_to_float(y));
}

Value phpn_div_slow(Value a, Value b) {
    NUM_OPERANDS("/");
    if ((y.t == T_INT && y.i == 0) || (y.t == T_FLOAT && y.f == 0))
        phpn_throwf(&cls_DivisionByZeroError, "Division by zero");
    if (x.t == T_INT && y.t == T_INT) {
        if (!(x.i == INT64_MIN && y.i == -1) && x.i % y.i == 0) return phpn_int(x.i / y.i);
        return phpn_float((double)x.i / (double)y.i);
    }
    return phpn_float(phpn_to_float(x) / phpn_to_float(y));
}

static int64_t int_operand(Value v, const char *op, Value other, bool left);
Value phpn_mod_slow(Value a, Value b) {
    if ((a.t == T_OBJECT || b.t == T_OBJECT) && phpn_obj_op_hook) {
        Value r_;
        if (phpn_obj_op_hook("%", a, b, &r_)) return r_;
    }
    int64_t i = int_operand(a, "%", b, true), j = int_operand(b, "%", a, false);
    if (j == 0) phpn_throwf(&cls_DivisionByZeroError, "Modulo by zero");
    if (j == -1) return phpn_int(0);
    return phpn_int(i % j);
}

Value phpn_pow(Value a, Value b) {
    NUM_OPERANDS("**");
    if (x.t == T_INT && y.t == T_INT && y.i >= 0) {
        /* PHP's pow_function_base step by step: on overflow the rest is done in double from that point, so
         * 10 ** 21 is 1.0000000000000000E+21 computed as PHP does (not pow(10, 21)) */
        int64_t l1 = 1, l2 = x.i, i = y.i, r;
        if (i == 0) return phpn_int(1);
        if (l2 == 0) return phpn_int(0);
        while (i >= 1) {
            if (i % 2) {
                --i;
                if (__builtin_mul_overflow(l1, l2, &r)) return phpn_float((double)l1 * (double)l2 * pow((double)l2, (double)i));
                l1 = r;
            } else {
                i /= 2;
                if (__builtin_mul_overflow(l2, l2, &r)) return phpn_float((double)l1 * pow((double)l2 * (double)l2, (double)i));
                l2 = r;
            }
        }
        return phpn_int(l1);
    }
    return phpn_float(pow(phpn_to_float(x), phpn_to_float(y)));
}

Value phpn_neg(Value a) { return phpn_mul(a, phpn_int(-1)); }
Value phpn_plus(Value a) { return phpn_mul(a, phpn_int(1)); }

/* a float with a fractional part used as an int (an operand of %, |, <<, ...): PHP 8.1's deprecation; orig is the
   operand as written (a numeric string is named as a float-string) */
void phpn_lossy_int(Value orig, double f) {
    if (!isfinite(f) || f == floor(f) || fabs(f) >= 9.2233720368547758e18) return;
    char m[200], d[40];
    if (orig.t == T_STRING)
        snprintf(m, sizeof m, "Implicit conversion from float-string \"%.*s\" to int loses precision", (int)(orig.len > 64 ? 64 : orig.len), orig.s->data);
    else {
        phpn_fmt_double(d, f, 17);
        snprintf(m, sizeof m, "Implicit conversion from float %s to int loses precision", d);
    }
    phpn_error(8192, m);
}

static int64_t int_operand(Value v, const char *op, Value other, bool left) {
    Value n = phpn_to_number(v, op, other, left);
    if (n.t == T_INT) return n.i;
    phpn_lossy_int(v, n.f);
    return dval_to_lval(n.f);
}
#define INT_OPERANDS(opstr) int64_t x = int_operand(a, opstr, b, true), y = int_operand(b, opstr, a, false);

/* string OP string works on the bytes: & and ^ as long as the shorter string, | as long as the longer one */
static Value str_bitop(Value a, Value b, char op) {
    size_t la = a.len, lb = b.len, n = op == '|' ? (la > lb ? la : lb) : (la < lb ? la : lb);
    char *d;
    Value r = phpn_str_alloc(n, &d);
    const unsigned char *p = (const unsigned char *)a.s->data, *q = (const unsigned char *)b.s->data;
    for (size_t i = 0; i < n; i++) {
        if (op == '|') d[i] = (char)(i >= la ? q[i] : i >= lb ? p[i] : p[i] | q[i]);
        else d[i] = (char)(op == '&' ? p[i] & q[i] : p[i] ^ q[i]);
    }
    return r;
}

Value phpn_band_slow(Value a, Value b) {
    if (a.t == T_STRING && b.t == T_STRING) return str_bitop(a, b, '&');
    INT_OPERANDS("&");
    return phpn_int(x & y);
}
Value phpn_bor_slow(Value a, Value b) {
    if (a.t == T_STRING && b.t == T_STRING) return str_bitop(a, b, '|');
    INT_OPERANDS("|");
    return phpn_int(x | y);
}
Value phpn_bxor_slow(Value a, Value b) {
    if (a.t == T_STRING && b.t == T_STRING) return str_bitop(a, b, '^');
    INT_OPERANDS("^");
    return phpn_int(x ^ y);
}
Value phpn_bnot(Value a) {
    if (a.t == T_FLOAT) { phpn_lossy_int(a, a.f); return phpn_int(~dval_to_lval(a.f)); }
    if (a.t == T_STRING) {
        char *d;
        Value r = phpn_str_alloc(a.len, &d);
        for (size_t i = 0; i < a.len; i++) d[i] = (char)~a.s->data[i];
        return r;
    }
    if (a.t != T_INT) phpn_throwf(&cls_TypeError, "Cannot perform bitwise not on %s", phpn_value_name(a));
    return phpn_int(~a.i);
}
Value phpn_shl_slow(Value a, Value b) {
    INT_OPERANDS("<<");
    if (y < 0) phpn_throwf(&cls_ArithmeticError, "Bit shift by negative number");
    if (y >= 64) return phpn_int(0);
    return phpn_int((int64_t)((uint64_t)x << y));
}
Value phpn_shr_slow(Value a, Value b) {
    INT_OPERANDS(">>");
    if (y < 0) phpn_throwf(&cls_ArithmeticError, "Bit shift by negative number");
    if (y >= 64) return phpn_int(x < 0 ? -1 : 0);
    return phpn_int(x >> y);
}

/* Perl-style string increment: "a" -> "b", "Az" -> "Ba", "zz" -> "aaa" */
static Value str_inc(Value v) {
    if (v.len == 0) {
        phpn_error(8192, "Increment on non-numeric string is deprecated, use str_increment() instead");
        return phpn_str("1", 1);
    }
    int64_t iv; double dv; bool tr;
    int t = phpn_numeric(v.s->data, v.len, &iv, &dv, &tr);
    if (t && !tr) return phpn_add(t == T_INT ? phpn_int(iv) : phpn_float(dv), phpn_int(1));
    phpn_error(8192, "Increment on non-numeric string is deprecated, use str_increment() instead");
    size_t n = v.len;
    char *d;
    Value r = phpn_str_alloc(n, &d);
    memcpy(d, v.s->data, n);
    char carry = 0;
    for (int64_t i = (int64_t)n - 1; i >= 0; i--) {
        char c = d[i];
        if ((c >= 'a' && c < 'z') || (c >= 'A' && c < 'Z') || (c >= '0' && c < '9')) { d[i]++; return r; }
        if (c == 'z') { d[i] = 'a'; carry = 'a'; }
        else if (c == 'Z') { d[i] = 'A'; carry = 'A'; }
        else if (c == '9') { d[i] = '0'; carry = '1'; }
        else return r;
    }
    char *d2;
    Value r2 = phpn_str_alloc(n + 1, &d2);
    d2[0] = carry;
    memcpy(d2 + 1, d, n);
    return r2;
}

Value phpn_inc_slow(Value a) {
    switch (a.t) {
    case T_INT: return a.i == INT64_MAX ? phpn_float((double)a.i + 1.0) : phpn_int(a.i + 1);
    case T_FLOAT: return phpn_float(a.f + 1);
    case T_NULL: return phpn_int(1);
    case T_STRING: return str_inc(a);
    case T_BOOL: phpn_warn("Increment on type bool has no effect, this will change in the next major version of PHP"); return a;
    case T_ARRAY: case T_RESOURCE: phpn_throwf(&cls_TypeError, "Cannot increment %s", phpn_value_name(a));
    default: return a;
    }
}

Value phpn_dec_slow(Value a) {
    switch (a.t) {
    case T_INT: return a.i == INT64_MIN ? phpn_float((double)a.i - 1.0) : phpn_int(a.i - 1);
    case T_FLOAT: return phpn_float(a.f - 1);
    case T_STRING: {
        if (a.len == 0) {
            phpn_error(8192, "Decrement on empty string is deprecated as non-numeric");
            return phpn_int(-1);
        }
        int64_t iv; double dv; bool tr;
        int t = phpn_numeric(a.s->data, a.len, &iv, &dv, &tr);
        if (t && !tr) return phpn_sub(t == T_INT ? phpn_int(iv) : phpn_float(dv), phpn_int(1));
        phpn_error(8192, "Decrement on non-numeric string has no effect and is deprecated");
        return a;
    }
    case T_NULL: phpn_warn("Decrement on type null has no effect, this will change in the next major version of PHP"); return a;
    case T_BOOL: phpn_warn("Decrement on type bool has no effect, this will change in the next major version of PHP"); return a;
    case T_ARRAY: case T_RESOURCE: phpn_throwf(&cls_TypeError, "Cannot decrement %s", phpn_value_name(a));
    default: return a;
    }
}

/* ---------- string concatenation ---------- */

Value phpn_concat(Value a, Value b) {
    Value parts[2] = {a, b};
    return phpn_concat_n(2, parts);
}

Value phpn_concat_n(int n, Value *parts) {
    /* integers are written directly without creating an intermediate string */
    char ibuf[8][24];
    uint8_t ilen[8];
    size_t total = 0;
    for (int i = 0; i < n; i++) {
        if (parts[i].t == T_INT && i < 8) { ilen[i] = (uint8_t)phpn_fmt_int(ibuf[i], parts[i].i); total += ilen[i]; continue; }
        if (parts[i].t != T_STRING) parts[i] = phpn_to_str(parts[i]);
        total += parts[i].len;
    }
    char *d;
    Value r = phpn_str_alloc(total, &d);
    for (int i = 0; i < n; i++) {
        if (parts[i].t == T_INT && i < 8) { memcpy(d, ibuf[i], ilen[i]); d += ilen[i]; continue; }
        memcpy(d, parts[i].s->data, parts[i].len);
        d += parts[i].len;
    }
    return r;
}

/* appends n raw bytes to the string in *dst (in place when the buffer has room): the core of .= */
void phpn_str_append(Value *dst, const char *s, size_t n) {
    if (dst->t != T_STRING) *dst = phpn_to_str(*dst);
    if (n == 0) return;
    size_t need = (size_t)dst->len + n;
    if (need > UINT32_MAX) phpn_fatal("String size overflow");
    PBuf *buf = dst->s;
    if (buf != &phpn_empty_buf && buf->used == dst->len && buf->cap >= need) {
        memcpy(buf->data + dst->len, s, n);
        buf->used = (uint32_t)need;
        dst->len = (uint32_t)need;
        return;
    }
    size_t cap = need * 2 < 32 ? 32 : need * 2;
    if (cap > UINT32_MAX) cap = UINT32_MAX;
    PBuf *nb = phpn_alloc_string(sizeof(PBuf) + cap + 1);
    nb->cap = (uint32_t)cap;
    memcpy(nb->data, dst->s->data, dst->len);
    memcpy(nb->data + dst->len, s, n);
    nb->used = (uint32_t)need;
    dst->s = nb;
    dst->len = (uint32_t)need;
}

static inline bool is_static_buf(const PBuf *b) {
    return b == &phpn_empty_buf || ((const char *)b >= (const char *)phpn_char_bufs && (const char *)b < (const char *)(phpn_char_bufs + 256));
}

void phpn_str_append_own_slow(Value *dst, const char *s, size_t n) {
    if (dst->t != T_STRING) *dst = phpn_to_str(*dst);
    if (n == 0) return;
    size_t need = (size_t)dst->len + n;
    if (need > UINT32_MAX) phpn_fatal("String size overflow");
    PBuf *buf = dst->s;
    if (!is_static_buf(buf) && buf->used == dst->len && buf->cap >= need) {
        memcpy(buf->data + dst->len, s, n);
        buf->used = (uint32_t)need;
        dst->len = (uint32_t)need;
        return;
    }
    size_t cap = need * 2 < 32 ? 32 : need * 2;
    if (cap > UINT32_MAX) cap = UINT32_MAX;
    PBuf *nb;
    if (dst->len && !is_static_buf(buf) && buf->used == dst->len) {
        /* our own buffer: grow it (large blocks: libc realloc, small ones: the old block is freed now) */
        if (s >= buf->data && s < buf->data + buf->cap) { /* appending a piece of itself */
            char *tmp = phpn_alloc_atomic(n);
            memcpy(tmp, s, n);
            s = tmp;
        }
        nb = phpn_realloc(buf, sizeof(PBuf) + cap + 1);
    } else {
        nb = phpn_alloc_string(sizeof(PBuf) + cap + 1);
        memcpy(nb->data, buf->data, dst->len);
    }
    nb->cap = (uint32_t)cap;
    memcpy(nb->data + dst->len, s, n);
    nb->used = (uint32_t)need;
    nb->data[need] = 0;
    dst->s = nb;
    dst->len = (uint32_t)need;
}

Value phpn_str_own_finish(Value v) {
    if (v.t != T_STRING || is_static_buf(v.s) || v.len > 1024 || v.s->cap - v.len < 16 || v.s->used != v.len) return v;
    if (v.len <= 1) { Value r = phpn_str(v.s->data, v.len); phpn_free(v.s); return r; }
    char *d;
    Value r = phpn_str_alloc(v.len, &d);
    memcpy(d, v.s->data, v.len);
    phpn_free(v.s);
    return r;
}

/* makes room for add more bytes at the end of the string in *dst (a string) and returns where they go; the length is
 * updated, the caller fills the bytes. Same growth rule as phpn_str_append: in place when the buffer is ours and has
 * room, otherwise a new buffer of twice the size (the old one may be shared, so it is left to the GC) */
static char *str_reserve(Value *dst, size_t add) {
    size_t len = dst->len, need = len + add;
    if (need > UINT32_MAX) phpn_fatal("String size overflow");
    PBuf *buf = dst->s;
    if (!(buf != &phpn_empty_buf && buf->used == len && buf->cap >= need)) {
        size_t cap = need * 2 < 32 ? 32 : need * 2;
        if (cap > UINT32_MAX) cap = UINT32_MAX;
        PBuf *nb = phpn_alloc_string(sizeof(PBuf) + cap + 1);
        nb->cap = (uint32_t)cap;
        memcpy(nb->data, buf->data, len);
        dst->s = buf = nb;
    }
    buf->used = (uint32_t)need;
    dst->len = (uint32_t)need;
    return buf->data + len;
}

Value phpn_concat_assign_n(Value *dst, int n, Value *parts) {
    /* convert first (__toString may run PHP code), then append: the same order as building the right side first.
     * Integers are formatted on the stack; the room for all parts is reserved once */
    char ib[8][24];
    uint8_t il[8];
    size_t add = 0;
    for (int i = 0; i < n; i++) {
        if (parts[i].t == T_INT && i < 8) { il[i] = (uint8_t)phpn_fmt_int(ib[i], parts[i].i); add += il[i]; continue; }
        if (parts[i].t != T_STRING) parts[i] = phpn_to_str(parts[i]);
        add += parts[i].len;
    }
    if (dst->t != T_STRING) *dst = phpn_to_str(*dst);
    if (add == 0) return *dst;
    /* parts that point into dst's buffer stay valid: in place only bytes past the old length are written, and a
     * grown buffer is a new block (the old one is not freed) */
    char *d = str_reserve(dst, add);
    for (int i = 0; i < n; i++) {
        if (parts[i].t == T_INT && i < 8) { memcpy(d, ib[i], il[i]); d += il[i]; continue; }
        memcpy(d, parts[i].s->data, parts[i].len);
        d += parts[i].len;
    }
    return *dst;
}

Value phpn_concat_assign(Value *dst, Value b) {
    if (dst->t != T_STRING) {
        /* the left side is converted first, but changed only once the right side converted too (__toString may throw) */
        Value a = phpn_to_str(*dst);
        if (b.t != T_STRING) b = phpn_to_str(b);
        *dst = a;
    }
    if (b.t != T_STRING) b = phpn_to_str(b);
    phpn_str_append(dst, b.s->data, b.len);
    return *dst;
}

/* ================= comparison (PHP 8) ================= */

static int sgn(int64_t x) { return (x > 0) - (x < 0); }
static int cmp_double(double a, double b) { return a == b ? 0 : (a < b ? -1 : 1); } /* NAN: 1, like PHP */

static int cmp_strings(Value a, Value b) {
    size_t n = a.len < b.len ? a.len : b.len;
    int r = memcmp(a.s->data, b.s->data, n);
    if (r) return r > 0 ? 1 : -1;
    return sgn((int64_t)a.len - (int64_t)b.len);
}

/* if both are numeric strings compare as numbers, otherwise as strings */
static int cmp_str_str(Value a, Value b) {
    int64_t ia, ib; double da, db; bool ta, tb;
    int ka = phpn_numeric(a.s->data, a.len, &ia, &da, &ta);
    int kb = ka && !ta ? phpn_numeric(b.s->data, b.len, &ib, &db, &tb) : 0;
    if (ka && !ta && kb && !tb) {
        if (ka == T_INT && kb == T_INT) return sgn(ia > ib ? 1 : (ia < ib ? -1 : 0));
        return cmp_double(ka == T_INT ? (double)ia : da, kb == T_INT ? (double)ib : db);
    }
    return cmp_strings(a, b);
}

static int cmp_num_num(Value a, Value b) {
    if (a.t == T_INT && b.t == T_INT) return (a.i > b.i) - (a.i < b.i);
    return cmp_double(a.t == T_INT ? (double)a.i : a.f, b.t == T_INT ? (double)b.i : b.f);
}

/* number and string: if the string is numeric compare as numbers, otherwise the number is converted to a string */
static int cmp_num_str(Value n, Value s) {
    int64_t iv; double dv; bool tr;
    int k = phpn_numeric(s.s->data, s.len, &iv, &dv, &tr);
    if (k && !tr) return cmp_num_num(n, k == T_INT ? phpn_int(iv) : phpn_float(dv));
    return cmp_strings(phpn_to_str(n), s);
}

/* comparing an array that contains itself (through a reference): PHP's error instead of an endless recursion */
static void cmp_rec_enter(PArr *a) {
    if (!phpn_rec_enter(a)) phpn_throwf(&cls_Error, "Nesting level too deep - recursive dependency?");
}

static int cmp_arrays(PArr *a, PArr *b) {
    if (a == b) return 0;
    if (a->count != b->count) return a->count < b->count ? -1 : 1;
    if (a->refs) cmp_rec_enter(a);
    int r = 0;
    for (uint32_t i = 0; i < a->used; i++) {
        PEntry *e = &a->e[i];
        if ((e->key.t == T_UNDEF)) continue;
        Value *o = phpn_arr_lookup(b, e->key);
        if (!o) { r = 1; break; }
        r = phpn_cmp(phpn_deref(e->val), *o);
        if (r) break;
    }
    if (a->refs) phpn_rec_leave(a);
    return r;
}

int phpn_cmp_slow(Value a, Value b) {
    if (a.t == T_BOOL || b.t == T_BOOL || a.t == T_NULL || b.t == T_NULL) {
        if (a.t == T_NULL && b.t == T_STRING) return b.len ? -1 : 0;
        if (b.t == T_NULL && a.t == T_STRING) return a.len ? 1 : 0;
        if (a.t == T_NULL && b.t == T_NULL) return 0;
        bool x = phpn_truthy(a), y = phpn_truthy(b);
        return (int)x - (int)y;
    }
    bool an = a.t == T_INT || a.t == T_FLOAT, bn = b.t == T_INT || b.t == T_FLOAT;
    if (an && bn) return cmp_num_num(a, b);
    if (a.t == T_STRING && b.t == T_STRING) return cmp_str_str(a, b);
    if (an && b.t == T_STRING) return cmp_num_str(a, b);
    if (a.t == T_STRING && bn) return -cmp_num_str(b, a);
    if (a.t == T_ARRAY && b.t == T_ARRAY) return cmp_arrays(a.a, b.a);
    if (a.t == T_ARRAY) return 1;
    if (b.t == T_ARRAY) return -1;
    if (a.t == T_CLOSURE && b.t == T_CLOSURE) return a.c == b.c ? 0 : 1;
    if ((a.t == T_OBJECT || b.t == T_OBJECT) && phpn_obj_op_hook) {
        Value r_;
        if (phpn_obj_op_hook("<=>", a, b, &r_)) return (int)r_.i;
    }
    if (a.t == T_OBJECT && b.t == T_OBJECT) {
        if (a.o == b.o) return 0;
        if (a.o->lazy || b.o->lazy) { a.o = phpn_lazy_full(a.o); b.o = phpn_lazy_full(b.o); if (a.o == b.o) return 0; }
        int dr;
        if (a.o->cls->n_ifaces && phpn_dt_compare(a, b, &dr)) return dr; /* DateTimeInterface: by instant */
        if (a.o->cls != b.o->cls) return 1;
        for (int i = 0; i < a.o->cls->n_props; i++) {
            /* uninitialized typed properties: equal when both are, uncomparable (1) otherwise, as in PHP */
            if (a.o->props[i].t == T_UNDEF || b.o->props[i].t == T_UNDEF) {
                if (a.o->props[i].t != b.o->props[i].t) return 1;
                continue;
            }
            int r = phpn_cmp(phpn_pval(a.o->props[i]), phpn_pval(b.o->props[i]));
            if (r) return r;
        }
        return 0;
    }
    if (a.t == T_OBJECT && b.t == T_STRING && a.o->cls->tostring) return phpn_cmp(phpn_obj_to_str(a), b);
    if (b.t == T_OBJECT && a.t == T_STRING && b.o->cls->tostring) return phpn_cmp(a, phpn_obj_to_str(b));
    if (a.t == T_OBJECT && bn && !(a.o->cls->flags & CLS_ENUM)) { obj_conv_error(8, a, b.t == T_INT ? "int" : "float"); return cmp_num_num(phpn_int(1), b); }
    if (b.t == T_OBJECT && an && !(b.o->cls->flags & CLS_ENUM)) { obj_conv_error(8, b, a.t == T_INT ? "int" : "float"); return cmp_num_num(a, phpn_int(1)); }
    if (a.t == T_OBJECT) return 1;
    if (b.t == T_OBJECT) return -1;
    return a.t == T_CLOSURE ? 1 : -1;
}

static bool arrays_loose_eq(PArr *a, PArr *b) {
    if (a == b) return true;
    if (a->count != b->count) return false;
    if (a->refs) cmp_rec_enter(a);
    bool eq = true;
    for (uint32_t i = 0; i < a->used; i++) {
        PEntry *e = &a->e[i];
        if ((e->key.t == T_UNDEF)) continue;
        Value *o = phpn_arr_lookup(b, e->key);
        if (!o || !phpn_loose_eq(phpn_deref(e->val), *o)) { eq = false; break; }
    }
    if (a->refs) phpn_rec_leave(a);
    return eq;
}

bool phpn_loose_eq_slow(Value a, Value b) {
    if (a.t == T_STRING && b.t == T_STRING) {
        if (a.len == b.len && memcmp(a.s->data, b.s->data, a.len) == 0) return true;
        return cmp_str_str(a, b) == 0;
    }
    if (a.t == T_ARRAY && b.t == T_ARRAY) return arrays_loose_eq(a.a, b.a);
    if ((a.t == T_OBJECT || b.t == T_OBJECT) && phpn_obj_op_hook) {
        Value r_;
        if (phpn_obj_op_hook("==", a, b, &r_)) return phpn_truthy(r_);
    }
    if (a.t == T_OBJECT && b.t == T_OBJECT) {
        if (a.o == b.o) return true;
        if (a.o->lazy || b.o->lazy) { a.o = phpn_lazy_full(a.o); b.o = phpn_lazy_full(b.o); if (a.o == b.o) return true; }
        int dr;
        if (a.o->cls->n_ifaces && phpn_dt_compare(a, b, &dr)) return dr == 0; /* DateTimeInterface: by instant */
        if (a.o->cls != b.o->cls) return false;
        for (int i = 0; i < a.o->cls->n_props; i++) {
            if (a.o->props[i].t == T_UNDEF || b.o->props[i].t == T_UNDEF) {
                if (a.o->props[i].t != b.o->props[i].t) return false;
                continue;
            }
            if (!phpn_loose_eq(phpn_pval(a.o->props[i]), phpn_pval(b.o->props[i]))) return false;
        }
        if (a.o->dyn || b.o->dyn) {
            if (!a.o->dyn || !b.o->dyn) return false;
            return arrays_loose_eq(a.o->dyn, b.o->dyn);
        }
        return true;
    }
    if ((a.t == T_OBJECT) != (b.t == T_OBJECT)) {
        Value o = a.t == T_OBJECT ? a : b, x = a.t == T_OBJECT ? b : a;
        if (x.t == T_NULL || x.t == T_BOOL) return phpn_truthy(x) == true;
        if (x.t == T_STRING && o.o->cls->tostring) return phpn_loose_eq(phpn_obj_to_str(o), x);
        if ((x.t == T_INT || x.t == T_FLOAT) && !(o.o->cls->flags & CLS_ENUM)) {
            obj_conv_error(8, o, x.t == T_INT ? "int" : "float");
            return x.t == T_INT ? x.i == 1 : x.f == 1.0;
        }
        return false;
    }
    if (a.t == T_ARRAY || b.t == T_ARRAY) {
        Value o = a.t == T_ARRAY ? b : a;
        if (o.t == T_NULL || o.t == T_BOOL) return phpn_truthy(a) == phpn_truthy(b);
        return false;
    }
    if (a.t == T_FLOAT || b.t == T_FLOAT) {
        if ((a.t == T_FLOAT && isnan(a.f)) || (b.t == T_FLOAT && isnan(b.f))) return false;
    }
    return phpn_cmp_slow(a, b) == 0;
}

bool phpn_strict_eq_slow(Value a, Value b) {
    if (a.t != b.t) return false;
    switch (a.t) {
    case T_NULL: return true;
    case T_BOOL: case T_INT: return a.i == b.i;
    case T_FLOAT: return a.f == b.f;
    case T_STRING: return a.len == b.len && memcmp(a.s->data, b.s->data, a.len) == 0;
    case T_ARRAY: {
        PArr *x = a.a, *y = b.a;
        if (x == y) return true;
        if (x->count != y->count) return false;
        if (x->refs) cmp_rec_enter(x);
        uint32_t i = 0, j = 0;
        bool eq;
        for (;;) {
            while (i < x->used && (x->e[i].key.t == T_UNDEF)) i++;
            while (j < y->used && (y->e[j].key.t == T_UNDEF)) j++;
            if (i >= x->used || j >= y->used) { eq = i >= x->used && j >= y->used; break; }
            if (!key_eq(x->e[i].key, y->e[j].key) || !phpn_strict_eq(phpn_deref(x->e[i].val), phpn_deref(y->e[j].val))) { eq = false; break; }
            i++; j++;
        }
        if (x->refs) phpn_rec_leave(x);
        return eq;
    }
    case T_OBJECT: return a.o == b.o;
    case T_RESOURCE: return a.r == b.r;
    default: return a.c == b.c;
    }
}

/* A library class that keeps its elements apart from its properties (ArrayObject, ArrayIterator) defines
 * __phpn_props_for(): the array (array), var_export() and json_encode() see instead of its properties (PHP's
 * get_properties_for handler), or null for its properties */
bool phpn_props_for(PObj *o, PArr **out) {
    const PMethodInfo *m = phpn_find_method(o->cls, "__phpn_props_for", 16);
    if (!m || m->is_static) return false;
    Value r = m->fn(phpn_obj_value(o), o->cls, 0, NULL);
    if (r.t != T_ARRAY) return false;
    *out = r.a;
    return true;
}

Value phpn_cast(Value v, int type) {
    switch (type) {
    case T_INT: return phpn_int(phpn_to_int(v));
    case T_FLOAT: return phpn_float(phpn_to_float(v));
    case T_STRING: return phpn_to_str(v);
    case T_BOOL: return phpn_bool(phpn_truthy(v));
    case T_ARRAY: {
        if (v.t == T_ARRAY) return v;
        PArr *pf;
        if (v.t == T_OBJECT && !v.o->lazy && phpn_props_for(v.o, &pf)) return phpn_arr_value(phpn_arr_dup(pf));
        return phpn_props_array(v);
    }
    case T_OBJECT: {
        if (v.t == T_OBJECT || v.t == T_CLOSURE) return v;
        Value o = phpn_new(&cls_stdClass);
        if (v.t == T_ARRAY) {
            if (v.a->count) o.o->dyn = phpn_arr_dup(v.a);
        } else if (v.t != T_NULL) {
            o.o->dyn = phpn_arr_new(1);
            phpn_arr_set(o.o->dyn, phpn_str("scalar", 6), v);
        }
        return o;
    }
    default: return PHPN_NULL;
    }
}

/* (array) of a value that is not an array: an object's properties by their mangled names (get_mangled_object_vars()) */
Value phpn_props_array(Value v) {
    {
        Value r = phpn_arr(8);
        if (v.t == T_OBJECT) {
            PObj *o = v.o->lazy ? phpn_lazy_peek(v.o) : v.o; /* not initialized; a proxy's real instance */
            for (int i = 0; i < o->cls->n_props; i++) {
                const PPropInfo *p = &o->cls->props[i];
                if (o->props[i].t == T_UNDEF) continue;
                Value k = phpn_str(p->name, p->len);
                if (p->vis == VIS_PROTECTED) k = phpn_concat(phpn_str("\0*\0", 3), k);
                else if (p->vis == VIS_PRIVATE) k = phpn_concat_n(4, (Value[]){phpn_str("\0", 1), phpn_str_cstr(p->decl->name), phpn_str("\0", 1), k});
                Value c = phpn_slot_copy(o->props[i], false); /* a reference shared elsewhere stays one */
                if (c.t == T_REF) r.a->refs = true;
                phpn_arr_set(r.a, k, c);
            }
            if (o->dyn) for (uint32_t i = 0; i < o->dyn->used; i++) if ((o->dyn->e[i].key.t != T_UNDEF)) {
                Value c = phpn_slot_copy(o->dyn->e[i].val, false);
                if (c.t == T_REF) r.a->refs = true;
                phpn_arr_set(r.a, o->dyn->e[i].key, c);
            }
            return r;
        }
        if (v.t != T_NULL) phpn_arr_push(r.a, v);
        return r;
    }
}

/* ================= closures and calls ================= */

extern uint32_t phpn_next_obj_id;

Value phpn_closure_bound(PCallFn fn, Value this_, PClass *scope, PClass *called, int n, Value *caps) {
    Value v = phpn_closure_new(fn, "{closure}", n, caps);
    v.c->this_ = this_;
    v.c->scope = scope;
    v.c->called = called;
    return v;
}

/* Closure::bind() / bindTo() / call(): a copy with another $this and class scope (newScope: an object, a class
   name, or "static" / absent to keep the current scope) */
Value phpn_closure_rebind(Value cl, Value newThis, Value newScope, bool hasScope) {
    if (cl.t != T_CLOSURE) phpn_throwf(&cls_TypeError, "Closure::bind(): Argument #1 ($closure) must be of type Closure, %s given", phpn_value_name(cl));
    PClosure *src = cl.c;
    PClosure *c = phpn_alloc(sizeof(PClosure) + sizeof(Value) * (size_t)src->n);
    memcpy(c, src, sizeof(PClosure) + sizeof(Value) * (size_t)src->n);
    c->id = phpn_next_obj_id++; /* a new Closure object */
    phpn_next_obj_id++;
    if (newThis.t != T_NULL && newThis.t != T_OBJECT)
        phpn_throwf(&cls_TypeError, "Closure::bindTo(): Argument #1 ($newThis) must be of type ?object, %s given", phpn_value_name(newThis));
    c->this_ = newThis;
    if (hasScope) {
        if (newScope.t == T_OBJECT) c->scope = newScope.o->cls;
        else if (newScope.t == T_STRING && !(newScope.len == 6 && strncasecmp(newScope.s->data, "static", 6) == 0))
            c->scope = phpn_class_lookup(newScope.s->data, newScope.len, true);
    }
    c->called = newThis.t == T_OBJECT ? newThis.o->cls : c->scope;
    Value v;
    v.t = T_CLOSURE;
    v.len = 0;
    v.c = c;
    return v;
}

/* $this in a closure created outside a class (it has one once bound with bindTo() / Closure::bind()) */
Value phpn_closure_this(PClosure *self) {
    if (self->this_.t != T_OBJECT) phpn_throwf(&cls_Error, "Using $this when not in object context");
    return self->this_;
}

Value phpn_closure_new(PCallFn fn, const char *name, int n, Value *caps) {
    PClosure *c = phpn_alloc(sizeof(PClosure) + sizeof(Value) * (size_t)n);
    c->id = phpn_next_obj_id++; /* in PHP a closure is an object too — keeps ids in sync */
    c->fn = fn;
    c->name = name;
    c->this_ = PHPN_NULL;
    c->scope = NULL;
    c->called = NULL;
    c->n = n;
    /* the captures move into the closure: the caller's array is a temporary (a compound literal in a frame that
     * lives on), whose stale copy would keep a captured object alive for the conservative scan (__destruct) */
    for (int i = 0; i < n; i++) { c->cap[i] = caps[i]; ((volatile Value *)caps)[i].p = NULL; }
    Value v;
    v.t = T_CLOSURE;
    v.len = 0;
    v.c = c;
    return v;
}

/* a callable that names a method the class does not have (or the caller may not call): __call / __callStatic with
 * the name and the arguments (cap: the object or null, the name; called: the class) */
static Value magic_trampoline(PClosure *self, int argc, Value *argv) {
    Value obj = self->cap[0];
    const PMethodInfo *magic = obj.t == T_OBJECT ? phpn_find_method(self->called, "__call", 6) : NULL;
    if (!magic) magic = phpn_find_method(self->called, "__callStatic", 12);
    Value args = phpn_arr((uint32_t)(argc > 0 ? argc : 1));
    for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(phpn_deref(argv[i])));
    Value margs[2] = {self->cap[1], args};
    return magic->fn(magic->is_static ? PHPN_NULL : obj, self->called, 2, margs);
}

static PClass *caller_class(PObj **obj);

static PCallable method_callable(PClass *cls, Value this_, const char *name, size_t len) {
    PCallable r = {0, 0, 0, PHPN_NULL, 0};
    const PMethodInfo *m = phpn_find_method(cls, name, len);
    bool denied = false;
    if (m && m->vis != VIS_PUBLIC) {
        PObj *co;
        PClass *scope = caller_class(&co);
        denied = !scope || (m->vis == VIS_PRIVATE ? scope != m->decl
                                                  : !phpn_instanceof_cls(scope, m->decl) && !phpn_instanceof_cls(m->decl, scope));
    }
    if (!m || denied) {
        if (this_.t != T_OBJECT) { /* Foo::m from a method of a Foo object: __call on that object, as in PHP */
            PObj *co;
            caller_class(&co);
            if (co && phpn_instanceof_cls(co->cls, cls) && phpn_find_method(cls, "__call", 6)) this_ = phpn_obj_value(co);
        }
        bool obj = this_.t == T_OBJECT;
        if ((obj && phpn_find_method(cls, "__call", 6)) || phpn_find_method(cls, "__callStatic", 12)) {
            char *n = phpn_alloc(len + 1);
            memcpy(n, name, len);
            n[len] = 0;
            Value caps[2] = {obj ? this_ : PHPN_NULL, phpn_str(name, len)};
            Value c = phpn_closure_new(magic_trampoline, n, 2, caps);
            c.c->called = cls;
            c.c->scope = cls;
            r.fn = c.c->fn;
            r.self = c.c;
            return r;
        }
    }
    if (!m) phpn_throwf(&cls_Error, "Call to undefined method %s::%.*s()", cls->name, (int)len, name);
    if (!m->is_static && this_.t != T_OBJECT) {
        /* ["Foo", "m"] from a method of a Foo object: called on that object, as in PHP */
        PObj *co;
        caller_class(&co);
        if (co && phpn_instanceof_cls(co->cls, cls)) this_ = phpn_obj_value(co);
        else phpn_throwf(&cls_Error, "Non-static method %s::%s() cannot be called statically", m->decl->name, m->name);
    }
    r.m = m;
    r.this_ = m->is_static ? PHPN_NULL : this_;
    r.called = cls;
    return r;
}

/* "self" / "parent" / "static" as the class of a callable: relative to the class of the calling function (PHP
   deprecates this since 8.2); 0 when the name is none of them */
static int rel_kind(const char *s, size_t n) {
    if (n == 4 && strncasecmp(s, "self", 4) == 0) return 1;
    if (n == 6 && strncasecmp(s, "parent", 6) == 0) return 2;
    if (n == 6 && strncasecmp(s, "static", 6) == 0) return 3;
    return 0;
}
static PClass *rel_class(int kind, PClass *self, PObj *obj) {
    if (!self) return NULL;
    if (kind == 2) return self->parent;
    if (kind == 3 && obj) return obj->cls;
    return self;
}
static PClass *caller_class(PObj **obj) {
    const PFrame *f = phpn_depth > 0 ? &phpn_frames[phpn_depth - 1] : NULL;
    *obj = f ? f->obj : NULL;
    return f && f->fi && f->fi->cls ? phpn_class_find(f->fi->cls, strlen(f->fi->cls)) : NULL;
}
/* whether the running code may call method m (its visibility): is_callable() */
bool phpn_method_visible(const PMethodInfo *m) {
    if (m->vis == VIS_PUBLIC) return true;
    PObj *co;
    PClass *scope = caller_class(&co);
    return scope && (m->vis == VIS_PRIVATE ? scope == m->decl : phpn_instanceof_cls(scope, m->decl) || phpn_instanceof_cls(m->decl, scope));
}

/*
 * The deprecated callable forms "self::m", "parent::m", "static::m", ["self", "m"] (also parent / static) and
 * [X, "Y::m"]: false for any other value. *cls is the class whose method is called (NULL: none), *this_ the object
 * (an instance method called from a method of that object). warn: report PHP's deprecation.
 */
bool phpn_callable_special(Value v, bool warn, PClass **cls, Value *this_, const char **m, size_t *mn) {
    static const char *kw[] = {"", "self", "parent", "static"};
    char msg[512];
    PObj *obj = NULL;
    *this_ = PHPN_NULL;
    if (v.t == T_STRING) {
        const char *dc = memmem(v.s->data, v.len, "::", 2);
        int k = dc ? rel_kind(v.s->data, (size_t)(dc - v.s->data)) : 0;
        if (!k) return false;
        if (warn) {
            snprintf(msg, sizeof msg, "Use of \"%s\" in callables is deprecated", kw[k]);
            phpn_error(8192, msg);
        }
        PClass *self = caller_class(&obj);
        *cls = rel_class(k, self, obj);
        if (obj) *this_ = phpn_obj_value(obj);
        *m = dc + 2;
        *mn = v.len - (size_t)(dc - v.s->data) - 2;
        return true;
    }
    if (v.t != T_ARRAY || v.a->count != 2) return false;
    Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
    if (!a || !b || b->t != T_STRING || (a->t != T_STRING && a->t != T_OBJECT)) return false;
    const char *dc = memmem(b->s->data, b->len, "::", 2);
    int k = a->t == T_STRING ? rel_kind(a->s->data, a->len) : 0;
    if (!dc && !k) return false;
    PClass *base;
    if (k) {
        if (warn) {
            snprintf(msg, sizeof msg, "Use of \"%s\" in callables is deprecated", kw[k]);
            phpn_error(8192, msg);
        }
        PClass *self = caller_class(&obj);
        base = rel_class(k, self, obj);
        if (obj) *this_ = phpn_obj_value(obj);
    } else if (a->t == T_OBJECT) {
        base = a->o->cls;
        obj = a->o;
        *this_ = *a;
    } else {
        base = phpn_class_lookup(a->s->data, a->len, false);
        PObj *co = NULL;
        caller_class(&co);
        if (co && base && phpn_instanceof_cls(co->cls, base)) { obj = co; *this_ = phpn_obj_value(co); } /* $this of the caller */
    }
    *m = b->s->data;
    *mn = b->len;
    if (dc) {
        if (warn && base) {
            snprintf(msg, sizeof msg, "Callables of the form [\"%s\", \"%.*s\"] are deprecated", base->name, (int)b->len, b->s->data);
            phpn_error(8192, msg);
        }
        size_t cn = (size_t)(dc - b->s->data);
        int k2 = rel_kind(b->s->data, cn);
        if (k2) base = rel_class(k2, base, obj);
        else {
            PClass *named = phpn_class_lookup(b->s->data, cn, false);
            PClass *p = base;
            while (p && p != named) p = p->parent;
            base = p; /* Y must be X or a parent class of it */
        }
        *m = dc + 2;
        *mn = b->len - cn - 2;
    }
    *cls = base;
    return true;
}

/* the functions that work on the scope of their caller: PHP forbids calling them through a callable */
bool phpn_no_dynamic_call(const char *s, size_t n) {
    static const char *const names[] = {"extract", "compact", "get_defined_vars", "func_get_args", "func_get_arg", "func_num_args"};
    for (size_t i = 0; i < sizeof names / sizeof *names; i++)
        if (strlen(names[i]) == n && strncasecmp(names[i], s, n) == 0) return true;
    return false;
}

PCallable phpn_resolve_callable(Value v) {
    PCallable r = {0, 0, 0, PHPN_NULL, 0};
    if (v.t == T_CLOSURE) { r.fn = v.c->fn; r.self = v.c; return r; }
    {
        PClass *sc; Value st; const char *sm; size_t smn;
        if (v.t != T_CLOSURE && v.t != T_OBJECT && phpn_callable_special(v, true, &sc, &st, &sm, &smn)) {
            if (!sc) phpn_throwf(&cls_Error, "Value not callable");
            const PMethodInfo *mi = phpn_find_method(sc, sm, smn);
            if (mi && mi->is_static) st = PHPN_NULL;
            return method_callable(sc, st, sm, smn);
        }
    }
    if (v.t == T_CLOSURE) { r.fn = v.c->fn; r.self = v.c; return r; }
    if (v.t == T_OBJECT) return method_callable(v.o->cls, v, "__invoke", 8);
    if (v.t == T_ARRAY && v.a->count == 2) {
        Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
        if (a && b && b->t == T_STRING) {
            if (a->t == T_CLOSURE && b->len == 8 && strncasecmp(b->s->data, "__invoke", 8) == 0) { r.fn = a->c->fn; r.self = a->c; return r; }
            if (a->t == T_OBJECT) return method_callable(a->o->cls, *a, b->s->data, b->len);
            if (a->t == T_STRING) return method_callable(phpn_class_lookup(a->s->data, a->len, true), PHPN_NULL, b->s->data, b->len);
        }
    }
    if (v.t == T_ARRAY) { /* zend_init_dynamic_call_array() */
        if (v.a->count != 2) phpn_throwf(&cls_Error, "Array callback must have exactly two elements");
        Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
        if (!a || !b) phpn_throwf(&cls_Error, "Array callback has to contain indices 0 and 1");
        if (phpn_deref(*a).t != T_STRING && phpn_deref(*a).t != T_OBJECT && phpn_deref(*a).t != T_CLOSURE)
            phpn_throwf(&cls_Error, "First array member is not a valid class name or object");
        phpn_throwf(&cls_Error, "Second array member is not a valid method");
    }
    if (v.t == T_STRING) {
        const char *s = v.s->data;
        size_t n = v.len;
        if (n && s[0] == '\\') { s++; n--; }
        const char *dc = memmem(s, n, "::", 2);
        if (dc) return method_callable(phpn_class_lookup(s, (size_t)(dc - s), true), PHPN_NULL, dc + 2, n - (size_t)(dc - s) - 2);
        if (phpn_no_dynamic_call(s, n)) phpn_throwf(&cls_Error, "Cannot call %.*s() dynamically", (int)n, s);
        for (int i = 0; i < phpn_func_table_len; i++) {
            const char *name = phpn_func_table[i].name;
            if (strlen(name) == n && strncasecmp(name, s, n) == 0) { r.fn = phpn_func_table[i].fn; r.refs = phpn_func_table[i].refs; return r; }
        }
        PClosure *ic = phpn_func_hook ? phpn_func_hook(s, n) : NULL;
        if (ic) { r.fn = ic->fn; r.self = ic; return r; }
        if (phpn_func_pruned && n && n < 64 && !memchr(s, ' ', n)) {
            char key[68];
            key[0] = ' ';
            for (size_t i = 0; i < n; i++) key[i + 1] = (char)tolower((unsigned char)s[i]);
            key[n + 1] = ' ';
            key[n + 2] = 0;
            if (strstr(phpn_func_pruned, key))
                phpn_throwf(&cls_Error, "Call to undefined function %.*s(): the program calls it by a name made at run time,"
                    " so it was not linked in; set \"functions\": \"all\" in phpn.json", (int)n, s);
        }
        phpn_throwf(&cls_Error, "Call to undefined function %.*s()", (int)n, s);
    }
    phpn_throwf(&cls_Error, "Value of type %s is not callable", phpn_type_name(v));
}

Value phpn_call_value(Value callee, int argc, Value *argv) {
    if (callee.t == T_CLOSURE) { /* $fn(...): the closure's own function */
        phpn_icall_depth = -1;
        return callee.c->fn(callee.c, argc, argv);
    }
    PCallable c = phpn_resolve_callable(callee);
    if (callee.t != T_CLOSURE && !c.m && !c.refs) {
        /* builtin or function by name: dereference references into values */
        for (int i = 0; i < argc; i++) if (argv[i].t == T_REF) argv[i] = phpn_copy(*argv[i].p);
    }
    phpn_icall_depth = -1; /* a call from PHP code */
    return c.m ? c.m->fn(c.this_, c.called, argc, argv) : c.fn(c.self, argc, argv);
}

/* a user function: PHP names the call site (phpn_line still points at the caller's statement), unless the runtime
 * made the call. max -2: no upper limit, but every parameter is required ("exactly"). */
void phpn_argc_fail(const char *fname, int argc, int min, int max) {
    const char *how = min == max || max == -2 ? "exactly" : "at least";
    if (argc < min && phpn_icall_depth >= 0 && (phpn_icall_depth == phpn_depth || phpn_icall_depth == phpn_depth - 1)) /* a closure has pushed its frame */
        phpn_throwf(&cls_ArgumentCountError, "Too few arguments to function %s(), %d passed and %s %d expected", fname, argc, how, min);
    if (argc < min)
        phpn_throwf(&cls_ArgumentCountError, "Too few arguments to function %s(), %d passed in %s on line %d and %s %d expected",
                   fname, argc, phpn_files[PHPN_LOC_FILE(phpn_line)], PHPN_LOC_LINE(phpn_line), how, min);
    if (max >= 0 && argc > max)
        phpn_throwf(&cls_ArgumentCountError, "%s() expects %s %d argument%s, %d given", fname,
                   min == max ? "exactly" : "at most", max, max == 1 ? "" : "s", argc);
}

void phpn_argc_fail_at(const PFnInfo *fi, const char *fname, int argc, int min, int max, int loc) {
    if (argc >= min) phpn_argc_fail(fname, argc, min, max);
    const char *how = min == max || max == -2 ? "exactly" : "at least";
    bool internal = phpn_icall_depth >= 0 && (phpn_icall_depth == phpn_depth || phpn_icall_depth == phpn_depth - 1);
    char site[4200] = "";
    if (!internal)
        snprintf(site, sizeof site, " in %s on line %d", phpn_files[PHPN_LOC_FILE(phpn_line)], PHPN_LOC_LINE(phpn_line));
    if (fi) phpn_frame_push(fi, phpn_line);
    if (loc) phpn_line = loc;
    phpn_throwf(&cls_ArgumentCountError, "Too few arguments to function %s(), %d passed%s and %s %d expected", fname, argc, site, how, min);
}

/* a builtin function: "strlen() expects exactly 1 argument, 0 given" */
void phpn_bargc_fail(const char *fname, int argc, int min, int max) {
    if (argc < min)
        phpn_throwf(&cls_ArgumentCountError, "%s() expects %s %d argument%s, %d given", fname,
                   min == max ? "exactly" : "at least", min, min == 1 ? "" : "s", argc);
    if (max >= 0 && argc > max)
        phpn_throwf(&cls_ArgumentCountError, "%s() expects %s %d argument%s, %d given", fname,
                   min == max ? "exactly" : "at most", max, max == 1 ? "" : "s", argc);
}

/* ================= output ================= */

void phpn_echo(Value v) {
    phpn_dtor_point();
    if (v.t == T_STRING) { phpn_write(v.s->data, v.len); return; }
    if (v.t == T_INT) { char b[32]; phpn_write(b, phpn_fmt_int(b, v.i)); return; }
    Value s = phpn_to_str(v);
    phpn_write(s.s->data, s.len);
}

static void outf(Value *out, const char *s, size_t n) {
    if (out) phpn_concat_assign(out, phpn_str(s, n));
    else phpn_write(s, n);
}
static void outs(Value *out, const char *s) { outf(out, s, strlen(s)); }
static void outsp(Value *out, int n) { for (int i = 0; i < n; i++) outf(out, " ", 1); }

/* __debugInfo(): what var_dump() and print_r() show of an object (enums too, PHP 8.6) */
static bool debug_info(PObj *o, PArr **out) {
    const PMethodInfo *m = phpn_find_method(o->cls, "__debugInfo", 11);
    if (!m || m->is_static) return false;
    Value r = m->fn(phpn_obj_value(o), o->cls, 0, NULL);
    if (r.t == T_NULL) r = phpn_arr(0);
    if (r.t != T_ARRAY) phpn_fatal("__debugInfo() must return an array");
    *out = r.a;
    return true;
}

static void dump_entries(PArr *a, int level) {
    char b[64];
    for (uint32_t i = 0; i < a->used; i++) {
        PEntry *e = &a->e[i];
        if ((e->key.t == T_UNDEF)) continue;
        for (int k = 0; k < level + 1; k++) phpn_write(" ", 1);
        if (e->key.t == T_INT) phpn_write(b, (size_t)snprintf(b, sizeof b, "[%lld]=>\n", (long long)e->key.i));
        else if (e->key.len > 2 && e->key.s->data[0] == '\0') {
            /* a mangled property name ("\0Class\0name", "\0*\0name") as PHP shows a property */
            const char *k = e->key.s->data, *z = memchr(k + 1, '\0', e->key.len - 1);
            if (!z) { phpn_write("[\"", 2); phpn_write(k, e->key.len); phpn_write("\"]=>\n", 5); }
            else {
                phpn_write("[\"", 2); phpn_write(z + 1, (size_t)(k + e->key.len - z - 1)); phpn_write("\"", 1);
                if (z - k == 2 && k[1] == '*') phpn_write(":protected", 10);
                else { phpn_write(":\"", 2); phpn_write(k + 1, (size_t)(z - k - 1)); phpn_write("\":private", 9); }
                phpn_write("]=>\n", 4);
            }
        }
        else { phpn_write("[\"", 2); phpn_write(e->key.s->data, e->key.len); phpn_write("\"]=>\n", 5); }
        phpn_var_dump(e->val, level + 2);
    }
    if (level > 1) for (int i = 0; i < level - 1; i++) phpn_write(" ", 1);
    phpn_write("}\n", 2);
}

static void phpn_var_dump_object(PObj *o, int level);
void phpn_var_dump(Value v, int level) {
    char b[64];
    bool amp = false; /* an array element that is a reference held elsewhere too: "&" as PHP prints it */
    if (v.t == T_REF) { PBox *bx = phpn_box_of(v.p); amp = !bx || bx->rc > 1; v = *v.p; }
    if (level > 1) for (int i = 0; i < level - 1; i++) phpn_write(" ", 1);
    if (amp && (v.t == T_ARRAY || v.t == T_OBJECT) && phpn_rec_active(v.t == T_ARRAY ? (void *)v.a : (void *)v.o)) amp = false;
    if (amp) phpn_write("&", 1);
    switch (v.t) {
    case T_NULL: phpn_write("NULL\n", 5); break;
    case T_BOOL: phpn_write(v.i ? "bool(true)\n" : "bool(false)\n", v.i ? 11 : 12); break;
    case T_INT: phpn_write(b, (size_t)snprintf(b, sizeof b, "int(%lld)\n", (long long)v.i)); break;
    case T_FLOAT: {
        size_t n = phpn_fmt_double_prec(b, v.f, phpn_serialize_precision);
        phpn_write("float(", 6); phpn_write(b, n); phpn_write(")\n", 2);
        break;
    }
    case T_STRING: {
        int n = snprintf(b, sizeof b, "string(%u) \"", v.len);
        phpn_write(b, (size_t)n); phpn_write(v.s->data, v.len); phpn_write("\"\n", 2);
        break;
    }
    case T_ARRAY: {
        PArr *a = v.a;
        if (!phpn_rec_enter(a)) { phpn_write("*RECURSION*\n", 12); break; }
        phpn_write(b, (size_t)snprintf(b, sizeof b, "array(%u) {\n", a->count));
        for (uint32_t i = 0; i < a->used; i++) {
            PEntry *e = &a->e[i];
            if ((e->key.t == T_UNDEF)) continue;
            for (int k = 0; k < level + 1; k++) phpn_write(" ", 1);
            if (e->key.t == T_INT) phpn_write(b, (size_t)snprintf(b, sizeof b, "[%lld]=>\n", (long long)e->key.i));
            else { phpn_write("[\"", 2); phpn_write(e->key.s->data, e->key.len); phpn_write("\"]=>\n", 5); }
            phpn_var_dump(e->val, level + 2);
        }
        phpn_rec_leave(a);
        if (level > 1) for (int i = 0; i < level - 1; i++) phpn_write(" ", 1);
        phpn_write("}\n", 2);
        break;
    }
    case T_RESOURCE: {
        int n = snprintf(b, sizeof b, "resource(%u) of type (%s)\n", v.r->id, phpn_res_type(v.r));
        phpn_write(b, (size_t)n);
        break;
    }
    case T_OBJECT: {
        PObj *o = v.o;
        if (!phpn_rec_enter(o)) { phpn_write("*RECURSION*\n", 12); break; }
        phpn_var_dump_object(o, level);
        phpn_rec_leave(o);
        break;
    }
    default: {
        if (v.t != T_CLOSURE) break;
        if (!phpn_rec_enter(v.c)) { phpn_write("*RECURSION*\n", 12); break; }
        PArr *dbg = phpn_closure_debug_info(v);
        int n = snprintf(b, sizeof b, "object(Closure)#%u (%u) {\n", v.c->id, dbg->count);
        phpn_write(b, (size_t)n);
        dump_entries(dbg, level);
        phpn_rec_leave(v.c);
    }
    }
}

/* var_dump() of a lazy object: "lazy ghost " / "lazy proxy " before "object(", without initializing it */
static void dump_lazy_prefix(PObj *o) {
    if (o->lazy & OBJ_LAZY_PROXY) phpn_write("lazy proxy ", 11);
    else if (o->lazy & OBJ_LAZY) phpn_write("lazy ghost ", 11);
}

static void phpn_var_dump_object(PObj *o, int level) {
    char b[64];
    switch (T_OBJECT) {
    case T_OBJECT: {
        PClass *c = o->cls;
        PArr *dbg;
        bool has_dbg = debug_info(o, &dbg);
        if (o->lazy) dump_lazy_prefix(o);
        if (!has_dbg && (o->lazy & OBJ_LAZY_INIT)) { /* an initialized proxy shows its real instance */
            phpn_write("object(", 7); phpn_write(c->name, phpn_cname_len(c->name));
            phpn_write(b, (size_t)snprintf(b, sizeof b, ")#%u (1) {\n", o->id));
            for (int k = 0; k < level + 1; k++) phpn_write(" ", 1);
            phpn_write("[\"instance\"]=>\n", 15);
            phpn_var_dump(phpn_obj_value(phpn_lazy_instance(o)), level + 2);
            if (level > 1) for (int i = 0; i < level - 1; i++) phpn_write(" ", 1);
            phpn_write("}\n", 2);
            break;
        }
        if (c->flags & CLS_ENUM) {
            Value nm = o->props[0];
            phpn_write("enum(", 5); phpn_write(c->name, strlen(c->name)); phpn_write("::", 2);
            phpn_write(nm.s->data, nm.len);
            if (!has_dbg) { phpn_write(")\n", 2); break; }
            phpn_write(b, (size_t)snprintf(b, sizeof b, ") (%u) {\n", dbg->count));
            dump_entries(dbg, level);
            break;
        }
        if (has_dbg) {
            int n = snprintf(b, sizeof b, ")#%u (%u) {\n", o->id, dbg->count);
            phpn_write("object(", 7); phpn_write(c->name, phpn_cname_len(c->name)); phpn_write(b, (size_t)n);
            dump_entries(dbg, level);
            break;
        }
        if (c == &cls_Generator) {
            int n = snprintf(b, sizeof b, "object(Generator)#%u (0) {\n", o->id);
            phpn_write(b, (size_t)n);
            if (level > 1) for (int i = 0; i < level - 1; i++) phpn_write(" ", 1);
            phpn_write("}\n", 2);
            break;
        }
        uint32_t cnt = 0;
        for (int i = 0; i < c->n_props; i++) if (o->props[i].t != T_UNDEF) cnt++;
        if (o->dyn) cnt += o->dyn->count;
        int n = snprintf(b, sizeof b, ")#%u (%u) {\n", o->id, cnt);
        phpn_write("object(", 7); phpn_write(c->name, phpn_cname_len(c->name)); phpn_write(b, (size_t)n);
        for (int i = 0; i < c->n_props; i++) {
            const PPropInfo *p = &c->props[i];
            if (o->props[i].t == T_UNDEF && (!p->type || (p->pflags & PF_VIRTUAL))) continue; /* unset() untyped property: not shown, like PHP */
            for (int k = 0; k < level + 1; k++) phpn_write(" ", 1);
            phpn_write("[\"", 2); phpn_write(p->name, p->len); phpn_write("\"", 1);
            if (p->vis == VIS_PROTECTED) phpn_write(":protected", 10);
            else if (p->vis == VIS_PRIVATE) { phpn_write(":\"", 2); phpn_write(p->decl->name, strlen(p->decl->name)); phpn_write("\":private", 9); }
            phpn_write("]=>\n", 4);
            if (o->props[i].t == T_UNDEF) {
                for (int k = 0; k < level + 1; k++) phpn_write(" ", 1);
                phpn_write("uninitialized(", 14); phpn_write(p->type ? p->type : "mixed", strlen(p->type ? p->type : "mixed")); phpn_write(")\n", 2);
            } else phpn_var_dump(o->props[i], level + 2);
        }
        if (o->dyn) {
            for (uint32_t i = 0; i < o->dyn->used; i++) {
                PEntry *e = &o->dyn->e[i];
                if ((e->key.t == T_UNDEF)) continue;
                for (int k = 0; k < level + 1; k++) phpn_write(" ", 1);
                Value ks = phpn_to_str(e->key);
                phpn_write("[\"", 2); phpn_write(ks.s->data, ks.len); phpn_write("\"]=>\n", 5);
                phpn_var_dump(e->val, level + 2);
            }
        }
        if (level > 1) for (int i = 0; i < level - 1; i++) phpn_write(" ", 1);
        phpn_write("}\n", 2);
        break;
    }
    }
}

static void print_r_object(PObj *o, int indent, Value *out);
void phpn_print_r(Value v, int indent, Value *out) {
    if (v.t == T_ARRAY) {
        PArr *a = v.a;
        outs(out, "Array\n");
        if (!phpn_rec_enter(a)) { outs(out, " *RECURSION*"); return; }
        outsp(out, indent);
        outs(out, "(\n");
        for (uint32_t i = 0; i < a->used; i++) {
            PEntry *e = &a->e[i];
            if ((e->key.t == T_UNDEF)) continue;
            outsp(out, indent + 4);
            outs(out, "[");
            Value ks = phpn_to_str(e->key);
            outf(out, ks.s->data, ks.len);
            outs(out, "] => ");
            phpn_print_r(phpn_deref(e->val), indent + 8, out);
            outs(out, "\n");
        }
        phpn_rec_leave(a);
        outsp(out, indent);
        outs(out, ")\n");
        return;
    }
    if (v.t == T_CLOSURE) {
        outs(out, "Closure Object\n");
        if (!phpn_rec_enter(v.c)) { outs(out, " *RECURSION*"); return; }
        PArr *a = phpn_closure_debug_info(v);
        outsp(out, indent);
        outs(out, "(\n");
        for (uint32_t i = 0; i < a->used; i++) {
            PEntry *e = &a->e[i];
            if (e->key.t == T_UNDEF) continue;
            outsp(out, indent + 4);
            outs(out, "[");
            outf(out, e->key.s->data, e->key.len);
            outs(out, "] => ");
            phpn_print_r(phpn_deref(e->val), indent + 8, out);
            outs(out, "\n");
        }
        phpn_rec_leave(v.c);
        outsp(out, indent);
        outs(out, ")\n");
        return;
    }
    if (v.t == T_OBJECT) {
        PObj *o = v.o;
        PClass *c = o->cls;
        outs(out, c->name); /* an anonymous class: the part before NUL, as in PHP */
        if (c->flags & CLS_ENUM) {
            outs(out, " Enum");
            if (c->n_props > 1) { outs(out, ":"); outs(out, o->props[1].t == T_INT ? "int" : "string"); }
            outs(out, "\n");
        } else outs(out, " Object\n");
        if (!phpn_rec_enter(o)) { outs(out, " *RECURSION*"); return; }
        if ((o->lazy & OBJ_LAZY_INIT) && !phpn_find_method(c, "__debugInfo", 11)) { /* an initialized proxy: its instance */
            outsp(out, indent); outs(out, "(\n"); outsp(out, indent + 4); outs(out, "[instance] => ");
            phpn_print_r(phpn_obj_value(phpn_lazy_instance(o)), indent + 8, out);
            outs(out, "\n"); outsp(out, indent); outs(out, ")\n");
            phpn_rec_leave(o);
            return;
        }
        print_r_object(o, indent, out);
        phpn_rec_leave(o);
        return;
    }
    Value s = phpn_to_str(v);
    outf(out, s.s->data, s.len);
}

static void print_r_object(PObj *o, int indent, Value *out) {
    PClass *c = o->cls;
    {
        outsp(out, indent);
        outs(out, "(\n");
        PArr *dbg;
        if (debug_info(o, &dbg)) {
            for (uint32_t i = 0; i < dbg->used; i++) {
                PEntry *e = &dbg->e[i];
                if ((e->key.t == T_UNDEF)) continue;
                outsp(out, indent + 4);
                outs(out, "[");
                Value ks = phpn_to_str(e->key);
                const char *z = ks.len > 2 && ks.s->data[0] == '\0' ? memchr(ks.s->data + 1, '\0', ks.len - 1) : NULL;
                if (z) { /* a mangled property name */
                    const char *k = ks.s->data;
                    outf(out, z + 1, (size_t)(k + ks.len - z - 1));
                    if (z - k == 2 && k[1] == '*') outs(out, ":protected");
                    else { outs(out, ":"); outf(out, k + 1, (size_t)(z - k - 1)); outs(out, ":private"); }
                } else outf(out, ks.s->data, ks.len);
                outs(out, "] => ");
                phpn_print_r(phpn_deref(e->val), indent + 8, out);
                outs(out, "\n");
            }
            outsp(out, indent);
            outs(out, ")\n");
            return;
        }
        for (int i = 0; i < c->n_props; i++) {
            const PPropInfo *p = &c->props[i];
            if (o->props[i].t == T_UNDEF) continue;
            outsp(out, indent + 4);
            outs(out, "[");
            outf(out, p->name, p->len);
            if (p->vis == VIS_PROTECTED) outs(out, ":protected");
            else if (p->vis == VIS_PRIVATE) { outs(out, ":"); outs(out, p->decl->name); outs(out, ":private"); }
            outs(out, "] => ");
            phpn_print_r(phpn_pval(o->props[i]), indent + 8, out);
            outs(out, "\n");
        }
        if (o->dyn) {
            for (uint32_t i = 0; i < o->dyn->used; i++) {
                PEntry *e = &o->dyn->e[i];
                if ((e->key.t == T_UNDEF)) continue;
                outsp(out, indent + 4);
                outs(out, "[");
                Value ks = phpn_to_str(e->key);
                const char *z = ks.len > 2 && ks.s->data[0] == '\0' ? memchr(ks.s->data + 1, '\0', ks.len - 1) : NULL;
                if (z) { /* a mangled property name */
                    const char *k = ks.s->data;
                    outf(out, z + 1, (size_t)(k + ks.len - z - 1));
                    if (z - k == 2 && k[1] == '*') outs(out, ":protected");
                    else { outs(out, ":"); outf(out, k + 1, (size_t)(z - k - 1)); outs(out, ":private"); }
                } else outf(out, ks.s->data, ks.len);
                outs(out, "] => ");
                phpn_print_r(phpn_deref(e->val), indent + 8, out);
                outs(out, "\n");
            }
        }
        outsp(out, indent);
        outs(out, ")\n");
    }
}

void phpn_err_mod_zero(void) { phpn_throwf(&cls_DivisionByZeroError, "Modulo by zero"); __builtin_unreachable(); }
void phpn_err_div_zero(void) { phpn_throwf(&cls_DivisionByZeroError, "Division by zero"); __builtin_unreachable(); }
void phpn_err_shift_neg(void) { phpn_throwf(&cls_ArithmeticError, "Bit shift by negative number"); __builtin_unreachable(); }
void phpn_err_intdiv_min(void) { phpn_throwf(&cls_ArithmeticError, "Division of PHP_INT_MIN by -1 is not an integer"); __builtin_unreachable(); }

/* get_included_files() */
static Value incl_files; /* (array of paths, or T_NULL before the first include) */
void phpn_note_include(const char *path) {
    if (incl_files.t != T_ARRAY) {
        incl_files = phpn_arr(4);
        phpn_gc_add_root(&incl_files, sizeof incl_files);
    }
    Value p = phpn_str_cstr(path);
    phpn_arr_set(incl_files.a, p, p);
}
Value phpn_included_files(const char *main_file) {
    Value out = phpn_arr(4), m = phpn_str_cstr(main_file);
    phpn_arr_push(out.a, m);
    if (incl_files.t == T_ARRAY) FOREACH_RAW(incl_files.a, e) {
        if (!(e->key.len == m.len && memcmp(e->key.s->data, m.s->data, m.len) == 0)) phpn_arr_push(out.a, e->key);
    }
    return out;
}
