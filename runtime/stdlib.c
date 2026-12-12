/* phpn standard library (part 2): files, streams, json_decode, date/time, UTF-8 (mb_*),
 * extra string/array/math functions, hashes (md5, sha1, sha256, crc32). */
#define _GNU_SOURCE
#include "phpn.h"

#include <ctype.h>
#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#if !defined(__ANDROID__) || __ANDROID_API__ >= 28
#ifndef _WIN32
#include <glob.h>
#endif
#endif
#include <limits.h>
#include <locale.h>
#include <utime.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <strings.h>
#include <sys/stat.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>
#include <wctype.h>
#ifndef _WIN32
#include <sys/utsname.h>
#include <sys/wait.h>
#if !defined(__EMSCRIPTEN__)
#include <sys/file.h>
#endif
#endif

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)
/* the elements of an array (one with references: a copy with plain values; see phpn_arr_plain) */
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

/* convert a string to a C string (NUL-terminated) */
static char *cstr(Value v) {
    v = S(v);
    char *p = phpn_alloc_atomic(v.len + 1);
    memcpy(p, v.s->data, v.len);
    p[v.len] = 0;
    return p;
}

static Value arr_arg(Value v, const char *fn, int n) {
    if (v.t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s(): Argument #%d must be of type array, %s given", fn, n, phpn_value_name(v));
    return v;
}

/* ===================== resources ===================== */

/* as in PHP's CLI: STDIN, STDOUT, STDERR are resources 1-3 (4 is the script's file), the first one opened is 5 */
static uint32_t next_res_id = 4;
static Value res_in, res_out, res_err;

Value phpn_res_new(FILE *fp, bool is_std) {
    PRes *r = phpn_alloc(sizeof(PRes));
    r->id = next_res_id++;
    r->kind = RES_STREAM;
    r->fp = fp;
    r->closed = false;
    r->is_std = is_std;
    Value v;
    v.t = T_RESOURCE;
    v.len = 0;
    v.r = r;
    return v;
}

const char *phpn_res_type(const PRes *r) {
    if (r->closed) return "Unknown";
    return r->kind == RES_FILTER ? "stream filter" : r->kind == RES_CONTEXT ? "stream-context" : r->kind == RES_PROC ? "process" : "stream";
}

/* ===================== stream contexts =====================
 * A context resource keeps its options (["wrapper"]["option"] = value) in wfilter and the notification callback
 * of its params in rfilter. Contexts are accepted (and their options ignored) by the file functions. */
static Value default_ctx = {0};
static Value ctx_new(void) {
    static bool rooted;
    if (!rooted) { rooted = true; phpn_gc_add_root(&default_ctx, sizeof(Value)); }
    Value r = phpn_res_new(NULL, false);
    r.r->kind = RES_CONTEXT;
    r.r->closed = false;
    r.r->wfilter = phpn_arr(4);
    r.r->rfilter = PHPN_NULL;
    return r;
}
static void ctx_set_options(PRes *c, Value opts) {
    FOREACH(opts.a, e) {
        Value w = phpn_deref(e->val);
        if (w.t != T_ARRAY) phpn_throwf(&cls_ValueError, "Options should have the form [\"wrappername\"][\"optionname\"] = $value");
        Value *old = phpn_arr_lookup(c->wfilter.a, e->key);
        Value cur = phpn_arr(4); /* a new array: the old one may be shared with what stream_context_get_options() returned */
        if (old && old->t == T_ARRAY) FOREACH(old->a, o) phpn_arr_set(cur.a, o->key, phpn_copy(phpn_deref(o->val)));
        FOREACH(w.a, o) phpn_arr_set(cur.a, o->key, phpn_copy(phpn_deref(o->val)));
        Value all = phpn_arr(c->wfilter.a->count + 1);
        FOREACH(c->wfilter.a, o) phpn_arr_set(all.a, o->key, phpn_copy(o->val));
        phpn_arr_set(all.a, e->key, cur);
        c->wfilter = all;
    }
}
static void ctx_set_params(PRes *c, Value params) {
    Value *n = phpn_arr_lookup(params.a, phpn_str_cstr("notification"));
    if (n && n->t != T_NULL) c->rfilter = phpn_copy(phpn_deref(*n));
    Value *op = phpn_arr_lookup(params.a, phpn_str_cstr("options"));
    if (op) {
        Value o = phpn_deref(*op);
        if (o.t != T_ARRAY) phpn_throwf(&cls_TypeError, "Invalid stream/context parameter");
        ctx_set_options(c, o);
    }
}
static PRes *ctx_arg(Value v, const char *fn, const char *pname) {
    v = phpn_deref(v);
    if (v.t != T_RESOURCE) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($%s) must be of type resource, %s given", fn, pname, phpn_value_name(v));
    if (v.r->closed || (v.r->kind != RES_CONTEXT && v.r->kind != RES_STREAM && v.r->kind != RES_SOCKET))
        phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($%s) must be a valid stream/context", fn, pname);
    if (v.r->kind != RES_CONTEXT && v.r->wfilter.t != T_ARRAY && v.r->kind != RES_STREAM) return NULL;
    return v.r;
}
/* ===================== user-space streams =====================
 * stream_wrapper_register() (lib/stream_wrapper.php) installs a hook and the schemes it serves; a file function given
 * a path with such a scheme (or a user-space stream resource, PRes.user) hands its arguments to the hook, which runs
 * the wrapper's methods with PHP's stream semantics (buffering, chunk size, eof, stat cache). */
static Value us_hook, us_schemes;
extern int phpn_ustream_line;
PHPN_BUILTIN(__ustream_setup) { /* (dispatch callable, [scheme => 1 user wrapper | 0 disabled built-in]) */
    (void)self_; (void)argc;
    static bool rooted;
    if (!rooted) { rooted = true; phpn_gc_add_root(&us_hook, sizeof(Value)); phpn_gc_add_root(&us_schemes, sizeof(Value)); }
    us_hook = ARG(0);
    us_schemes = phpn_copy(ARG(1));
    return PHPN_NULL;
}
Value phpn_ustream_call(const char *fn, int argc, Value *argv) {
    Value args = phpn_arr((uint32_t)argc);
    for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(phpn_deref(argv[i])));
    static int depth;
    int saved = phpn_ustream_line;
    if (depth == 0) phpn_ustream_line = phpn_line; /* a file function the wrapper code calls reports at the program's line */
    depth++;
    Value a[2] = {phpn_str_cstr(fn), args};
    Value r = phpn_call_value(us_hook, 2, a);
    depth--;
    phpn_ustream_line = saved;
    return r;
}
/* the scheme of a path is served by the hook (a user wrapper, or a built-in one that was unregistered) */
bool phpn_us_path(Value p) {
    if (us_schemes.t != T_ARRAY || us_schemes.a->count == 0) return false;
    p = phpn_deref(p);
    if (p.t != T_STRING) return false;
    const char *s = p.s->data;
    uint32_t i = 0;
    while (i < p.len && (isalnum((unsigned char)s[i]) || s[i] == '+' || s[i] == '-' || s[i] == '.')) i++;
    char lc[64];
    if (i > 1 && i < sizeof lc && i + 2 < p.len && s[i] == ':' && s[i + 1] == '/' && s[i + 2] == '/') {
        for (uint32_t k = 0; k < i; k++) lc[k] = (char)tolower((unsigned char)s[k]);
        lc[i] = 0;
    } else if (i + 1 < p.len && s[i] == ':' && i == 4 && strncasecmp(s, "data", 4) == 0) {
        strcpy(lc, "data");
    } else {
        strcpy(lc, "file"); /* a plain path: the file:// wrapper */
    }
    return phpn_arr_lookup(us_schemes.a, phpn_str_cstr(lc)) != NULL;
}
#define USTREAM(fn) do { if (argc > 0 && PHPN_USTREAM(phpn_deref(ARG(0)))) return phpn_ustream_call(fn, argc, argv); } while (0)
#define UPATH(fn) do { if (argc > 0 && phpn_us_path(ARG(0))) return phpn_ustream_call(fn, argc, argv); } while (0)
PHPN_BUILTIN(__ustream_new) { /* (mode, dir): a user-space stream resource; lib/stream_wrapper.php keeps its state by id */
    (void)self_; (void)argc;
    Value r = phpn_res_new(NULL, false);
    r.r->user = true;
    if (phpn_truthy(ARG(1))) r.r->kind = 77; /* RES_DIR (runtime/misc.c) */
    Value m = S(ARG(0));
    snprintf(r.r->mode, sizeof r.r->mode, "%s", m.s->data);
    return r;
}
PHPN_BUILTIN(__ustream_closed) { (void)self_; (void)argc; if (ARG(0).t == T_RESOURCE) ARG(0).r->closed = true; return PHPN_NULL; }

/* PHP makes the default context (a resource, so it takes an id) the first time a file function needs one */
void phpn_default_ctx(void) { if (default_ctx.t != T_RESOURCE) default_ctx = ctx_new(); }

PHPN_BUILTIN(stream_context_create) {
    (void)self_;
    Value c = ctx_new();
    if (HAS(0)) ctx_set_options(c.r, phpn_deref(ARG(0)));
    if (HAS(1)) ctx_set_params(c.r, phpn_deref(ARG(1)));
    return c;
}
PHPN_BUILTIN(stream_context_get_options) {
    (void)self_; (void)argc;
    PRes *c = ctx_arg(ARG(0), "stream_context_get_options", "stream_or_context");
    if (!c || c->kind != RES_CONTEXT) return phpn_arr(0);
    return phpn_copy(c->wfilter);
}
PHPN_BUILTIN(stream_context_set_option) {
    (void)self_;
    PRes *c = ctx_arg(ARG(0), "stream_context_set_option", "context");
    Value w = phpn_deref(ARG(1));
    if (w.t == T_ARRAY) {
        if (argc > 2 && ARG(2).t != T_NULL)
            phpn_throwf(&cls_ArgumentCountError, "stream_context_set_option(): Argument #3 ($option_name) must be null when argument #2 ($wrapper_or_options) is an array");
        if (argc > 3)
            phpn_throwf(&cls_ArgumentCountError, "stream_context_set_option(): Argument #4 ($value) cannot be provided when argument #2 ($wrapper_or_options) is an array");
        if (c && c->kind == RES_CONTEXT) ctx_set_options(c, w);
        return phpn_bool(true);
    }
    if (argc < 3 || ARG(2).t == T_NULL)
        phpn_throwf(&cls_ValueError, "stream_context_set_option(): Argument #3 ($option_name) cannot be null when argument #2 ($wrapper_or_options) is a string");
    if (argc < 4)
        phpn_throwf(&cls_ValueError, "stream_context_set_option(): Argument #4 ($value) must be provided when argument #2 ($wrapper_or_options) is a string");
    if (c && c->kind == RES_CONTEXT) {
        Value one = phpn_arr(1), opt = phpn_arr(1);
        phpn_arr_set(opt.a, S(phpn_deref(ARG(2))), phpn_copy(phpn_deref(ARG(3))));
        phpn_arr_set(one.a, S(w), opt);
        ctx_set_options(c, one);
    }
    return phpn_bool(true);
}
PHPN_BUILTIN(stream_context_set_options) {
    (void)self_; (void)argc;
    PRes *c = ctx_arg(ARG(0), "stream_context_set_options", "context");
    if (c && c->kind == RES_CONTEXT) ctx_set_options(c, phpn_deref(ARG(1)));
    return phpn_bool(true);
}
PHPN_BUILTIN(stream_context_set_params) {
    (void)self_; (void)argc;
    PRes *c = ctx_arg(ARG(0), "stream_context_set_params", "context");
    if (c && c->kind == RES_CONTEXT) ctx_set_params(c, phpn_deref(ARG(1)));
    return phpn_bool(true);
}
PHPN_BUILTIN(stream_context_get_params) {
    (void)self_; (void)argc;
    PRes *c = ctx_arg(ARG(0), "stream_context_get_params", "context");
    Value r = phpn_arr(2);
    if (c && c->kind == RES_CONTEXT && c->rfilter.t != T_NULL && c->rfilter.t != T_UNDEF)
        phpn_arr_set(r.a, phpn_str_cstr("notification"), phpn_copy(c->rfilter));
    phpn_arr_set(r.a, phpn_str_cstr("options"), c && c->kind == RES_CONTEXT ? phpn_copy(c->wfilter) : phpn_arr(0));
    return r;
}
PHPN_BUILTIN(stream_context_get_default) {
    (void)self_;
    if (default_ctx.t != T_RESOURCE) default_ctx = ctx_new();
    if (HAS(0)) ctx_set_options(default_ctx.r, phpn_deref(ARG(0)));
    return default_ctx;
}
PHPN_BUILTIN(stream_context_set_default) {
    (void)self_; (void)argc;
    if (default_ctx.t != T_RESOURCE) default_ctx = ctx_new();
    ctx_set_options(default_ctx.r, phpn_deref(ARG(0)));
    return default_ctx;
}

static void init_std(void) {
    if (res_in.t == T_RESOURCE) return;
    /* roots first: otherwise the GC on the next allocation would collect the previous resource */
    phpn_gc_add_root(&res_in, sizeof(Value));
    phpn_gc_add_root(&res_out, sizeof(Value));
    phpn_gc_add_root(&res_err, sizeof(Value));
    res_in = phpn_res_new(stdin, true);
    res_out = phpn_res_new(stdout, true);
    res_err = phpn_res_new(stderr, true);
    next_res_id -= 3;
    res_in.r->id = 1;
    res_out.r->id = 2;
    res_err.r->id = 3;
}
Value phpn_res_stdin(void) { init_std(); return res_in; }
Value phpn_res_stdout(void) { init_std(); return res_out; }
Value phpn_res_stderr(void) { init_std(); return res_err; }

static FILE *stream_arg(Value v, const char *fn) {
    if (v.t != T_RESOURCE) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($stream) must be of type resource, %s given", fn, phpn_value_name(v));
    if (v.r->closed) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($stream) must be an open stream resource", fn);
    if (v.r->fp == stdin) fflush(stdout); /* show output before an interactive prompt */
    if (!v.r->fp) phpn_throwf(&cls_TypeError, "%s(): supplied resource is not a valid stream resource", fn);
    return v.r->fp;
}
/* for reading: a pending read filter (stream_filter_append(..., STREAM_FILTER_READ)) runs first */
static FILE *stream_rarg(Value v, const char *fn) {
    if (v.t == T_RESOURCE && v.r->rfilter.t != T_NULL && !v.r->closed) {
        Value f = v.r->rfilter;
        v.r->rfilter = PHPN_NULL;
        phpn_call_value(f, 1, &v);
    }
    return stream_arg(v, fn);
}
/* for writing: a separate (unbuffered) FILE for sockets */
static FILE *stream_warg(Value v, const char *fn) {
    FILE *fp = stream_arg(v, fn);
    return v.r->wfp ? v.r->wfp : fp;
}

/* an anonymous temporary file in the temp directory PHP reports (TMPDIR, else /tmp): bionic's tmpfile()
 * uses /data/local/tmp, which apps (and qemu test runs) cannot write */
static FILE *phpn_tmpfp(void) {
    FILE *fp = NULL;
#ifndef _WIN32
    const char *dir = getenv("TMPDIR");
    if (!dir || !*dir) dir = "/tmp";
    char path[4096];
    snprintf(path, sizeof path, "%s/phpnXXXXXX", dir);
    int fd = mkstemp(path);
    if (fd >= 0) {
        unlink(path);
        fp = fdopen(fd, "w+b");
        if (!fp) close(fd);
    }
#endif
    if (!fp) fp = tmpfile();
    return fp;
}

PHPN_BUILTIN(fopen) { UPATH("fopen");
    phpn_default_ctx();
    (void)self_; (void)argc;
    char *path = cstr(ARG(0)), *mode = cstr(ARG(1));
    FILE *fp;
    if (strcmp(path, "php://stdin") == 0) return phpn_res_stdin();
    if (strcmp(path, "php://stdout") == 0 || strcmp(path, "php://output") == 0) return phpn_res_stdout();
    if (strcmp(path, "php://stderr") == 0) return phpn_res_stderr();
    if (strcmp(path, "php://memory") == 0 || strcmp(path, "php://temp") == 0) fp = phpn_tmpfp();
    else {
#ifdef _WIN32
        /* PHP opens files in binary mode unless 't' is given; the C runtime's default is text (\n -> \r\n) */
        char wmode[16];
        if (!strchr(mode, 'b') && !strchr(mode, 't') && strlen(mode) < sizeof wmode - 1) { snprintf(wmode, sizeof wmode, "%sb", mode); mode = wmode; }
#endif
        fp = fopen(path, mode);
    }
    if (!fp) {
        phpn_warn("fopen(): Failed to open stream: %s", strerror(errno));
        return FALSE_V;
    }
    Value r = phpn_res_new(fp, false);
    r.r->rw = strchr(mode, '+') ? 3 : mode[0] == 'r' ? 1 : 2;
    r.r->uri = ARG(0);
    snprintf(r.r->mode, sizeof r.r->mode, "%s", strncmp(path, "php://", 6) == 0 ? "w+b" : cstr(ARG(1)));
    return r;
}

PHPN_BUILTIN(stream_get_meta_data) { USTREAM("stream_get_meta_data");
    (void)self_; (void)argc;
    FILE *fp = stream_arg(ARG(0), "stream_get_meta_data");
    PRes *r = ARG(0).r;
    const char *uri = r->uri.t == T_STRING ? r->uri.s->data : r->is_std ? "php://stdio" : "";
    bool php = strncmp(uri, "php://", 6) == 0, mem = php && strcmp(uri, "php://memory") == 0, temp = php && strcmp(uri, "php://temp") == 0;
    Value a = phpn_arr(9);
#define META(k, v) phpn_arr_set(a.a, phpn_str_cstr(k), v)
    if (!mem && !temp && !r->pipe) { /* memory streams have no such entries */
        META("timed_out", phpn_bool(false));
        META("blocked", phpn_bool(true));
        META("eof", phpn_bool(fp && feof(fp)));
    }
    if (r->pipe || (r->pflags & 0x80)) { /* proc_open() pipes (STDIO) and stream_socket_pair() sockets: no wrapper or uri */
        if (r->pipe) {
            META("timed_out", phpn_bool(false));
            META("blocked", phpn_bool(true));
            META("eof", phpn_bool(fp && feof(fp)));
        }
        META("stream_type", phpn_str_cstr(r->pflags & 0x80 ? "generic_socket" : "STDIO"));
        META("mode", phpn_str_cstr(r->mode));
        META("unread_bytes", phpn_int(0));
        META("seekable", phpn_bool(false));
        return a;
    }
    META("wrapper_type", phpn_str_cstr(php ? "PHP" : "plainfile"));
    META("stream_type", phpn_str_cstr(mem ? "MEMORY" : temp ? "TEMP" : "STDIO"));
    META("mode", phpn_str_cstr(r->mode[0] ? r->mode : r->rw == 1 ? "r" : "w"));
    META("unread_bytes", phpn_int(0));
    META("seekable", phpn_bool(fp && !r->is_std));
    META("uri", phpn_str_cstr(uri));
#undef META
    return a;
}

PHPN_BUILTIN(fclose) { USTREAM("fclose");
    (void)self_; (void)argc;
    if (ARG(0).t == T_RESOURCE && ARG(0).r->kind == RES_SERVER && !ARG(0).r->closed) {
        close(ARG(0).r->fd);
        ARG(0).r->closed = true;
        return phpn_bool(true);
    }
    FILE *fp = stream_arg(ARG(0), "fclose");
    if (ARG(0).r->wfilter.t != T_NULL) { /* flush the write filters (closing) */
        Value a[3] = {ARG(0), phpn_str("", 0), phpn_bool(true)};
        Value f = ARG(0).r->wfilter;
        ARG(0).r->wfilter = PHPN_NULL;
        Value out = phpn_call_value(f, 3, a);
        out = S(out);
        if (out.len) fwrite(out.s->data, 1, out.len, ARG(0).r->wfp ? ARG(0).r->wfp : fp);
        fp = ARG(0).r->fp;
    }
    if (ARG(0).r->wfp) fclose(ARG(0).r->wfp);
    if (!ARG(0).r->is_std) fclose(fp);
    ARG(0).r->closed = true;
    return phpn_bool(true);
}

PHPN_BUILTIN(fgets) { USTREAM("fgets");
    (void)self_;
    FILE *fp = stream_rarg(ARG(0), "fgets");
    int64_t max = HAS(1) ? phpn_to_int(ARG(1)) - 1 : -1;
    Value out = phpn_str("", 0);
    char buf[4096];
    for (;;) {
        size_t want = sizeof buf;
        if (max >= 0) { int64_t left = max - (int64_t)out.len; if (left <= 0) break; if ((size_t)left + 1 < want) want = (size_t)left + 1; }
        if (!fgets(buf, (int)want, fp)) break;
        size_t n = strlen(buf);
        phpn_concat_assign(&out, phpn_str(buf, n));
        if (n && buf[n - 1] == '\n') break;
    }
    if (out.len == 0) return FALSE_V;
    return out;
}

PHPN_BUILTIN(fgetc) { USTREAM("fgetc");
    (void)self_; (void)argc;
    int c = fgetc(stream_rarg(ARG(0), "fgetc"));
    if (c == EOF) return FALSE_V;
    char ch = (char)c;
    return phpn_str(&ch, 1);
}

/* a pipe of proc_open(): what is available (at least one byte, or the end), as read(2) returns */
static size_t pipe_read(PRes *r, char *buf, size_t n) {
#ifdef _WIN32
    int c = fgetc(r->fp);
    if (c == EOF) return 0;
    buf[0] = (char)c;
    if (n == 1) return 1;
    DWORD avail = 0;
    PeekNamedPipe((HANDLE)_get_osfhandle(r->fd), NULL, 0, NULL, &avail, NULL);
    size_t want = n - 1 < avail ? n - 1 : avail;
    return 1 + (want ? fread(buf + 1, 1, want, r->fp) : 0);
#else
    return phpn_sock_read(r, buf, n);
#endif
}

PHPN_BUILTIN(fread) { USTREAM("fread");
    (void)self_; (void)argc;
    FILE *fp = stream_rarg(ARG(0), "fread");
    int64_t n = phpn_to_int(ARG(1));
    if (n <= 0) phpn_throwf(&cls_ValueError, "fread(): Argument #2 ($length) must be greater than 0");
    char *d;
    Value r = phpn_str_alloc((size_t)n, &d);
    size_t got = ARG(0).r->kind == RES_SOCKET ? phpn_sock_read(ARG(0).r, d, (size_t)n)
               : ARG(0).r->pipe ? pipe_read(ARG(0).r, d, (size_t)n) : fread(d, 1, (size_t)n, fp);
    return phpn_str(d, got);
}

PHPN_BUILTIN(fwrite) { USTREAM("fwrite");
    (void)self_;
    FILE *fp = stream_warg(ARG(0), "fwrite");
    Value s = S(ARG(1));
    size_t n = s.len;
    if (HAS(2)) { int64_t l = phpn_to_int(ARG(2)); if (l >= 0 && (size_t)l < n) n = (size_t)l; }
    if (ARG(0).r->wfilter.t != T_NULL) { /* stream filters: the filtered data is written, the input length reported */
        Value a[3] = {ARG(0), phpn_str(s.s->data, n), phpn_bool(false)};
        Value out = phpn_call_value(ARG(0).r->wfilter, 3, a);
        out = S(out);
        if (out.len) fwrite(out.s->data, 1, out.len, stream_warg(ARG(0), "fwrite"));
        return phpn_int((int64_t)n);
    }
    size_t w = fwrite(s.s->data, 1, n, fp);
    if (fp == stderr) fflush(stderr);
    return phpn_int((int64_t)w);
}

PHPN_BUILTIN(feof) { USTREAM("feof");
    (void)self_; (void)argc;
    FILE *fp = stream_rarg(ARG(0), "feof");
    if (ARG(0).r->kind == RES_SOCKET || ARG(0).r->pipe) return phpn_bool(feof(fp)); /* don't block on a socket or pipe */
    /* php://memory reports EOF only once a read went past the end (as C streams do); files and php://temp
       as soon as everything was read */
    Value uri = ARG(0).r->uri;
    if (uri.t == T_STRING && uri.len == 12 && memcmp(uri.s->data, "php://memory", 12) == 0) return phpn_bool(feof(fp));
    int c = fgetc(fp);
    if (c == EOF) return phpn_bool(true);
    ungetc(c, fp);
    return phpn_bool(false);
}

PHPN_BUILTIN(fflush) { USTREAM("fflush"); (void)self_; (void)argc; return phpn_bool(fflush(stream_warg(ARG(0), "fflush")) == 0); }
PHPN_BUILTIN(rewind) { USTREAM("rewind"); (void)self_; (void)argc; rewind(stream_arg(ARG(0), "rewind")); return phpn_bool(true); }
PHPN_BUILTIN(ftell) { USTREAM("ftell"); (void)self_; (void)argc; return phpn_int(ftell(stream_arg(ARG(0), "ftell"))); }
PHPN_BUILTIN(fseek) { USTREAM("fseek");
    (void)self_;
    int whence = HAS(2) ? (int)phpn_to_int(ARG(2)) : SEEK_SET;
    return phpn_int(fseek(stream_arg(ARG(0), "fseek"), (long)phpn_to_int(ARG(1)), whence) == 0 ? 0 : -1);
}

PHPN_BUILTIN(stream_get_contents) { USTREAM("stream_get_contents");
    (void)self_; (void)argc;
    FILE *fp = stream_rarg(ARG(0), "stream_get_contents");
    Value out = phpn_str("", 0);
    char buf[8192];
    size_t n;
    while ((n = fread(buf, 1, sizeof buf, fp)) > 0) phpn_concat_assign(&out, phpn_str(buf, n));
    return out;
}

/* stream filters (lib/stream_filter.php) */
PHPN_BUILTIN(__stream_filters) { /* (stream, write filter callable|null, read filter callable|null) */
    (void)self_; (void)argc;
    stream_arg(ARG(0), "stream_filter_append");
    ARG(0).r->wfilter = ARG(1);
    ARG(0).r->rfilter = ARG(2);
    return PHPN_NULL;
}
PHPN_BUILTIN(__stream_replace) { /* the unread rest of the stream becomes $data (read filters) */
    (void)self_; (void)argc;
    FILE *fp = stream_arg(ARG(0), "stream_filter_append");
    Value d = S(ARG(1));
    FILE *t = phpn_tmpfp();
    if (!t) return FALSE_V;
    fwrite(d.s->data, 1, d.len, t);
    rewind(t);
    if (!ARG(0).r->is_std) fclose(fp);
    ARG(0).r->fp = t;
    ARG(0).r->is_std = false;
    return phpn_bool(true);
}
PHPN_BUILTIN(__stream_rw) { /* 1 readable, 2 writable, 3 both */
    (void)self_; (void)argc;
    return phpn_int(ARG(0).t == T_RESOURCE && ARG(0).r->rw ? ARG(0).r->rw : 3);
}
PHPN_BUILTIN(__filter_resource) { /* the resource stream_filter_append() returns */
    (void)self_; (void)argc; (void)argv;
    Value r = phpn_res_new(NULL, false);
    r.r->kind = RES_FILTER;
    return r;
}

PHPN_BUILTIN(readline) {
    (void)self_;
    if (HAS(0)) { phpn_echo(ARG(0)); }
    fflush(stdout);
    char buf[8192];
    if (!fgets(buf, sizeof buf, stdin)) return FALSE_V;
    size_t n = strlen(buf);
    if (n && buf[n - 1] == '\n') n--;
    return phpn_str(buf, n);
}

/* ===================== files ===================== */

PHPN_BUILTIN(file_get_contents) { UPATH("file_get_contents");
    phpn_default_ctx();
    (void)self_; (void)argc;
    char *path = cstr(ARG(0));
    FILE *fp = strcmp(path, "php://stdin") == 0 ? stdin : fopen(path, "rb");
    if (!fp) {
        phpn_warn("file_get_contents(): Failed to open stream: %s", strerror(errno));
        return FALSE_V;
    }
    Value out = phpn_str("", 0);
    char buf[65536];
    size_t n;
    while ((n = fread(buf, 1, sizeof buf, fp)) > 0) phpn_concat_assign(&out, phpn_str(buf, n));
    if (fp != stdin) fclose(fp);
    return out;
}

PHPN_BUILTIN(file_put_contents) { UPATH("file_put_contents");
    phpn_default_ctx();
    (void)self_;
    char *path = cstr(ARG(0));
    int64_t flags = HAS(2) ? phpn_to_int(ARG(2)) : 0;
    FILE *fp = fopen(path, (flags & 8) ? "ab" : "wb");
    if (!fp) {
        phpn_warn("file_put_contents(): Failed to open stream: %s", strerror(errno));
        return FALSE_V;
    }
    Value data = ARG(1);
    size_t total = 0;
    if (data.t == T_ARRAY) {
        FOREACH(data.a, e) { Value s = S(e->val); total += fwrite(s.s->data, 1, s.len, fp); }
    } else {
        Value s = S(data);
        total = fwrite(s.s->data, 1, s.len, fp);
    }
    fclose(fp);
    return phpn_int((int64_t)total);
}

PHPN_BUILTIN(file) {
    (void)self_;
    int64_t flags = HAS(1) ? phpn_to_int(ARG(1)) : 0; /* 2 = IGNORE_NEW_LINES, 4 = SKIP_EMPTY_LINES */
    Value c = phpn_b_file_get_contents(NULL, 1, argv);
    if (c.t != T_STRING) return c;
    Value r = phpn_arr(8);
    uint32_t start = 0;
    while (start < c.len) {
        uint32_t i = start;
        while (i < c.len && c.s->data[i] != '\n') i++;
        uint32_t textEnd = i;                                  /* without \n */
        uint32_t end = (i < c.len && !(flags & 2)) ? i + 1 : i;  /* with \n */
        if (!((flags & 4) && textEnd == start)) phpn_arr_push(r.a, phpn_str(c.s->data + start, end - start));
        start = i + 1;
    }
    return r;
}

static bool stat_of(Value p, struct stat *st) { char *path = cstr(p); return stat(path, st) == 0; }

/* a file compiled into the program for dynamic includes exists even where the original is not on disk (another machine) */
static bool compiled_in(Value p) { Value s = phpn_to_str(p); return phpn_inc_table_len > 0 && phpn_inc_compiled(s.s->data, s.len); }
PHPN_BUILTIN(file_exists) { UPATH("file_exists"); (void)self_; (void)argc; struct stat st; return phpn_bool(stat_of(ARG(0), &st) || compiled_in(ARG(0))); }
PHPN_BUILTIN(is_file) { UPATH("is_file"); (void)self_; (void)argc; struct stat st; return phpn_bool(stat_of(ARG(0), &st) ? S_ISREG(st.st_mode) : compiled_in(ARG(0))); }
PHPN_BUILTIN(is_dir) { UPATH("is_dir"); (void)self_; (void)argc; struct stat st; return phpn_bool(stat_of(ARG(0), &st) && S_ISDIR(st.st_mode)); }
PHPN_BUILTIN(is_readable) { UPATH("is_readable"); (void)self_; (void)argc; return phpn_bool(access(cstr(ARG(0)), R_OK) == 0 || compiled_in(ARG(0))); }
PHPN_BUILTIN(is_writable) { UPATH("is_writable"); (void)self_; (void)argc; return phpn_bool(access(cstr(ARG(0)), W_OK) == 0); }
PHPN_BUILTIN(filesize) { UPATH("filesize");
    (void)self_; (void)argc;
    struct stat st;
    if (!stat_of(ARG(0), &st)) { phpn_warn("filesize(): stat failed for %s", cstr(ARG(0))); return FALSE_V; }
    return phpn_int((int64_t)st.st_size);
}
PHPN_BUILTIN(filemtime) { UPATH("filemtime");
    (void)self_; (void)argc;
    struct stat st;
    if (!stat_of(ARG(0), &st)) { phpn_warn("filemtime(): stat failed for %s", cstr(ARG(0))); return FALSE_V; }
    return phpn_int((int64_t)st.st_mtime);
}

/* mkdir($path, $mode, true): "File exists" when the directory is already there, else each missing component */
static int mkdir_p(char *path, mode_t mode) {
    size_t n = strlen(path);
    while (n > 1 && path[n - 1] == '/') path[--n] = 0;
    struct stat st;
    if (stat(path, &st) == 0) { errno = EEXIST; return -1; }
    for (char *p = path + 1; *p; p++) {
        if (*p == '/' && p[-1] != '/') {
            *p = 0;
            if (stat(path, &st) != 0 && mkdir(path, mode) != 0 && errno != EEXIST) { *p = '/'; return -1; }
            *p = '/';
        }
    }
    return mkdir(path, mode);
}

PHPN_BUILTIN(mkdir) { UPATH("mkdir");
    phpn_default_ctx();
    (void)self_;
    char *path = cstr(ARG(0));
    mode_t mode = HAS(1) ? (mode_t)phpn_to_int(ARG(1)) : 0777;
    bool rec = HAS(2) && phpn_truthy(ARG(2));
    int r = rec ? mkdir_p(path, mode) : mkdir(path, mode);
    if (r != 0) { phpn_warn("mkdir(): %s", strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
}
PHPN_BUILTIN(rmdir) { UPATH("rmdir");
    phpn_default_ctx();
    (void)self_; (void)argc;
    if (rmdir(cstr(ARG(0))) != 0) { phpn_warn("rmdir(): %s", strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
}
PHPN_BUILTIN(unlink) { UPATH("unlink");
    phpn_default_ctx();
    (void)self_; (void)argc;
    char *p = cstr(ARG(0));
    int rc = unlink(p);
#ifdef _WIN32
    /* Windows does not delete open files: resources that PHP's refcount closes immediately (e.g. $pdo = null)
     * stay open here until GC — collect, run destructors and retry */
    if (rc != 0 && (errno == EACCES || errno == EPERM)) {
        phpn_gc_collect();
        phpn_run_dtors();
        rc = unlink(p);
    }
#endif
    if (rc != 0) { phpn_warn("unlink(): %s", strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
}
PHPN_BUILTIN(rename) {
    if (phpn_us_path(ARG(0)) || phpn_us_path(ARG(1))) return phpn_ustream_call("rename", argc, argv);
    phpn_default_ctx();
    (void)self_; (void)argc;
    char *from = cstr(ARG(0)), *to = cstr(ARG(1));
    if (rename(from, to) != 0) { phpn_warn("rename(): %s", strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
}
PHPN_BUILTIN(copy) {
    if (phpn_us_path(ARG(0)) || phpn_us_path(ARG(1))) return phpn_ustream_call("copy", argc, argv);
    phpn_default_ctx();
    (void)self_; (void)argc;
    struct stat st;
    char *src = cstr(ARG(0));
    if (stat(src, &st) == 0) {
        if (S_ISDIR(st.st_mode)) { phpn_warn("copy(): The first argument to copy() function cannot be a directory"); return FALSE_V; }
        FILE *in = fopen(src, "rb");
        if (!in) { phpn_warn("copy(): Failed to open stream: %s", strerror(errno)); return FALSE_V; }
        char *dst = cstr(ARG(1));
        struct stat dt;
        if (stat(dst, &dt) == 0 && S_ISDIR(dt.st_mode)) { fclose(in); phpn_warn("copy(): The second argument to copy() function cannot be a directory"); return FALSE_V; }
        FILE *out = fopen(dst, "wb");
        if (!out) { int en = errno; fclose(in); phpn_warn("copy(): Failed to open stream: %s", strerror(en)); return FALSE_V; }
        char buf[65536];
        size_t n;
        bool ok = true;
        while ((n = fread(buf, 1, sizeof buf, in)) > 0) if (fwrite(buf, 1, n, out) != n) { ok = false; break; }
        fclose(in);
        if (fclose(out) != 0) ok = false;
        return phpn_bool(ok);
    }
    if (!compiled_in(ARG(0))) { phpn_warn("copy(): Failed to open stream: %s", strerror(errno)); return FALSE_V; }
    Value c = phpn_b_file_get_contents(NULL, 1, argv);
    if (c.t != T_STRING) return FALSE_V;
    Value a[2] = {ARG(1), c};
    return phpn_bool(phpn_b_file_put_contents(NULL, 2, a).t == T_INT);
}
/* touch($filename, $mtime = null, $atime = null): creates the file, then sets its times (atime defaults to mtime) */
PHPN_BUILTIN(touch) { UPATH("touch");
    (void)self_;
    char *p = cstr(ARG(0));
    struct stat st;
    if (stat(p, &st) != 0) {
        FILE *f = fopen(p, "ab");
        if (!f) { phpn_warn("touch(): Unable to create file %s because %s", p, strerror(errno)); return FALSE_V; }
        fclose(f);
    }
    if (HAS(1) || HAS(2)) {
        struct utimbuf t;
        t.modtime = HAS(1) ? (time_t)phpn_to_int(ARG(1)) : time(NULL);
        t.actime = HAS(2) ? (time_t)phpn_to_int(ARG(2)) : t.modtime;
        if (utime(p, &t) != 0) { phpn_warn("touch(): Utime failed: %s", strerror(errno)); return FALSE_V; }
    } else if (utime(p, NULL) != 0) {
        phpn_warn("touch(): Utime failed: %s", strerror(errno));
        return FALSE_V;
    }
    return phpn_bool(true);
}

static int cmpstr(const void *a, const void *b) { return strcmp(*(char *const *)a, *(char *const *)b); }

PHPN_BUILTIN(scandir) { UPATH("scandir");
    phpn_default_ctx();
    (void)self_;
    if (HAS(1) && (uint64_t)phpn_to_int(ARG(1)) > 2)
        phpn_throwf(&cls_ValueError, "scandir(): Argument #2 ($sorting_order) must be one of the SCANDIR_SORT_ASCENDING, SCANDIR_SORT_DESCENDING, or SCANDIR_SORT_NONE constants");
    char *path = cstr(ARG(0));
    DIR *d = opendir(path);
    if (!d) { int en = errno; phpn_warn("scandir(): Failed to open directory: %s", strerror(en)); phpn_warn("scandir(): (errno %d): %s", en, strerror(en)); return FALSE_V; }
    char **names = NULL;
    size_t n = 0, cap = 0;
    struct dirent *de;
    while ((de = readdir(d))) {
        if (n == cap) { cap = cap ? cap * 2 : 32; names = realloc(names, cap * sizeof(char *)); }
        names[n++] = strdup(de->d_name);
    }
    closedir(d);
    qsort(names, n, sizeof(char *), cmpstr);
    bool desc = HAS(1) && phpn_to_int(ARG(1)) == 1;
    Value r = phpn_arr((uint32_t)n);
    for (size_t i = 0; i < n; i++) {
        char *nm = names[desc ? n - 1 - i : i];
        phpn_arr_push(r.a, phpn_str_cstr(nm));
    }
    for (size_t i = 0; i < n; i++) free(names[i]);
    free(names);
    return r;
}

#if (defined(__ANDROID__) && __ANDROID_API__ < 28) || defined(_WIN32)
/* Android API < 28 has no glob(): fnmatch on the last path component */
#ifndef _WIN32
#include <fnmatch.h>
#endif
PHPN_BUILTIN(glob) {
    (void)self_; (void)argc;
    char *pat = cstr(ARG(0));
    char *slash = strrchr(pat, '/');
    const char *dir = ".", *mask = pat;
    if (slash) { *slash = 0; dir = *pat ? pat : "/"; mask = slash + 1; }
    Value r = phpn_arr(8);
    DIR *d = opendir(dir);
    if (!d) return r;
    char **names = NULL;
    size_t n = 0, cap = 0;
    struct dirent *de;
    while ((de = readdir(d))) {
        if (de->d_name[0] == '.' && mask[0] != '.') continue;
        if (fnmatch(mask, de->d_name, 0) != 0) continue;
        if (n == cap) { cap = cap ? cap * 2 : 16; names = realloc(names, cap * sizeof(char *)); }
        names[n++] = strdup(de->d_name);
    }
    closedir(d);
    qsort(names, n, sizeof(char *), cmpstr);
    for (size_t i = 0; i < n; i++) {
        char buf[PATH_MAX];
        snprintf(buf, sizeof buf, "%s/%s", slash ? dir : ".", names[i]);
        phpn_arr_push(r.a, phpn_str_cstr(slash ? buf : names[i]));
        free(names[i]);
    }
    free(names);
    return r;
}
#else
PHPN_BUILTIN(glob) {
    (void)self_; (void)argc;
    glob_t g;
    Value r = phpn_arr(8);
    if (glob(cstr(ARG(0)), 0, NULL, &g) == 0) {
        for (size_t i = 0; i < g.gl_pathc; i++) phpn_arr_push(r.a, phpn_str_cstr(g.gl_pathv[i]));
        globfree(&g);
    }
    return r;
}
#endif

PHPN_BUILTIN(realpath) {
    (void)self_; (void)argc;
    char buf[PATH_MAX];
    if (!realpath(cstr(ARG(0)), buf)) return FALSE_V;
    return phpn_str_cstr(buf);
}
PHPN_BUILTIN(getcwd) { (void)self_; (void)argc; (void)argv; char buf[PATH_MAX]; return getcwd(buf, sizeof buf) ? phpn_str_cstr(buf) : FALSE_V; }
PHPN_BUILTIN(chdir) { (void)self_; (void)argc; return phpn_bool(chdir(cstr(ARG(0))) == 0); }
PHPN_BUILTIN(sys_get_temp_dir) {
    (void)self_; (void)argc; (void)argv;
#ifdef _WIN32
    const char *t = getenv("TEMP");
    if (!t) t = getenv("TMP");
    if (!t) return phpn_str_cstr("C:\\Windows\\Temp");
    size_t n = strlen(t);
    while (n > 3 && (t[n - 1] == '\\' || t[n - 1] == '/')) n--; /* like PHP, without trailing \ */
    return phpn_str(t, n);
#else
    const char *t = getenv("TMPDIR");
    return phpn_str_cstr(t ? t : "/tmp");
#endif
}
PHPN_BUILTIN(tempnam) {
    (void)self_; (void)argc;
    Value dir = S(ARG(0)), pre = S(ARG(1));
    char tmpl[PATH_MAX];
    snprintf(tmpl, sizeof tmpl, "%.*s/%.*sXXXXXX", (int)dir.len, dir.s->data, (int)pre.len, pre.s->data);
    int fd = mkstemp(tmpl);
    if (fd < 0) return FALSE_V;
    close(fd);
    return phpn_str_cstr(tmpl);
}

PHPN_BUILTIN(pathinfo) {
    (void)self_;
    Value p = S(ARG(0));
    int64_t opt = HAS(1) ? phpn_to_int(ARG(1)) : 15;
    if (opt < 1 || opt > 15) phpn_throwf(&cls_ValueError, "pathinfo(): Argument #2 ($flags) must be one of the PATHINFO_* constants");
    if (opt < 15 && (opt & (opt - 1))) phpn_throwf(&cls_ValueError, "pathinfo(): Argument #2 ($flags) must be only one of the PATHINFO_* constants");
    const char *d = p.s->data;
    int64_t n = p.len;
    Value r = phpn_arr(4);
    int64_t slash = n - 1;
    while (slash >= 0 && d[slash] != '/') slash--;
    if (slash >= 0) phpn_arr_set(r.a, phpn_str_cstr("dirname"), slash == 0 ? phpn_str("/", 1) : phpn_str(d, (size_t)slash));
    else phpn_arr_set(r.a, phpn_str_cstr("dirname"), phpn_str(".", 1));
    Value base = phpn_str(d + slash + 1, (size_t)(n - slash - 1));
    phpn_arr_set(r.a, phpn_str_cstr("basename"), base);
    int64_t dot = (int64_t)base.len - 1;
    while (dot >= 0 && base.s->data[dot] != '.') dot--;
    if (dot >= 0) phpn_arr_set(r.a, phpn_str_cstr("extension"), phpn_str(base.s->data + dot + 1, base.len - (size_t)dot - 1));
    phpn_arr_set(r.a, phpn_str_cstr("filename"), dot >= 0 ? phpn_str(base.s->data, (size_t)dot) : base);
    if (opt == 15) return r;
    /* one part: that string, "" when the path has none */
    static const char *const part[] = {"dirname", "basename", "extension", "filename"};
    Value *v = phpn_arr_lookup(r.a, phpn_str_cstr(part[opt == 1 ? 0 : opt == 2 ? 1 : opt == 4 ? 2 : 3]));
    return v ? *v : phpn_str("", 0);
}

PHPN_BUILTIN(getenv) {
    (void)self_;
    if (!HAS(0)) {
        extern char **environ;
        Value r = phpn_arr(32);
        for (char **e = environ; *e; e++) {
            char *eq = strchr(*e, '=');
            if (eq) phpn_arr_set(r.a, phpn_str(*e, (size_t)(eq - *e)), phpn_str_cstr(eq + 1));
        }
        return r;
    }
    const char *v = getenv(cstr(ARG(0)));
    return v ? phpn_str_cstr(v) : FALSE_V;
}

/* putenv("NAME=value") — for this process and the programs it starts (e.g. PHPN_UI_SCRIPT in a UI test) */
PHPN_BUILTIN(putenv) {
    (void)self_; (void)argc;
    const char *s = cstr(ARG(0));
    if (!strchr(s, '=')) return FALSE_V;
#ifdef _WIN32
    return phpn_bool(_putenv(s) == 0);
#else
    return phpn_bool(putenv(strdup(s)) == 0); /* the string becomes part of the environment */
#endif
}

PHPN_BUILTIN(sleep) { (void)self_; (void)argc; sleep((unsigned)phpn_to_int(ARG(0))); return phpn_int(0); }

/* ===================== extra string functions ===================== */

static int64_t find_bytes(const char *h, size_t hn, const char *n, size_t nn, size_t from, bool ci) {
    if (nn == 0 || nn > hn) return -1;
    for (size_t i = from; i + nn <= hn; i++) {
        if (ci ? strncasecmp(h + i, n, nn) == 0 : memcmp(h + i, n, nn) == 0) return (int64_t)i;
    }
    return -1;
}

PHPN_BUILTIN(substr_count) {
    (void)self_; (void)argc;
    Value h = S(ARG(0)), n = S(ARG(1));
    if (n.len == 0) phpn_throwf(&cls_ValueError, "substr_count(): Argument #2 ($needle) must not be empty");
    int64_t hl = (int64_t)h.len, off = HAS(2) ? phpn_to_int(ARG(2)) : 0, end = hl;
    if (off < 0) off += hl;
    if (off < 0 || off > hl)
        phpn_throwf(&cls_ValueError, "substr_count(): Argument #3 ($offset) must be contained in argument #1 ($haystack)");
    if (HAS(3)) {
        int64_t len = phpn_to_int(ARG(3));
        if (len < 0) len += hl - off;
        if (len < 0 || len > hl - off)
            phpn_throwf(&cls_ValueError, "substr_count(): Argument #4 ($length) must be contained in argument #1 ($haystack)");
        end = off + len;
    }
    int64_t c = 0, p = off;
    while ((p = find_bytes(h.s->data, (size_t)end, n.s->data, n.len, (size_t)p, false)) >= 0) { c++; p += n.len; }
    return phpn_int(c);
}

static Value strstr_impl(int argc, Value *argv, bool ci) {
    Value h = S(ARG(0)), n = S(ARG(1));
    int64_t p = find_bytes(h.s->data, h.len, n.s->data, n.len, 0, ci);
    if (p < 0) return FALSE_V;
    if (HAS(2) && phpn_truthy(ARG(2))) return phpn_str(h.s->data, (size_t)p);
    return phpn_str(h.s->data + p, h.len - (size_t)p);
}
PHPN_BUILTIN(strstr) { (void)self_; return strstr_impl(argc, argv, false); }
PHPN_BUILTIN(stristr) { (void)self_; return strstr_impl(argc, argv, true); }
PHPN_BUILTIN(strrchr) {
    (void)self_;
    Value h = S(ARG(0)), n = S(ARG(1));
    char c = n.len ? n.s->data[0] : 0; /* an empty needle searches for "\0", as PHP */
    bool before = argc > 2 && phpn_truthy(ARG(2));
    for (int64_t i = (int64_t)h.len - 1; i >= 0; i--)
        if (h.s->data[i] == c) return before ? phpn_str(h.s->data, (size_t)i) : phpn_str(h.s->data + i, h.len - (size_t)i);
    return FALSE_V;
}

PHPN_BUILTIN(strtr) {
    (void)self_;
    Value s = S(ARG(0));
    if (argc == 3) {
        Value from = S(ARG(1)), to = S(ARG(2));
        size_t n = from.len < to.len ? from.len : to.len;
        unsigned char map[256];
        for (int i = 0; i < 256; i++) map[i] = (unsigned char)i;
        for (size_t i = 0; i < n; i++) map[(unsigned char)from.s->data[i]] = (unsigned char)to.s->data[i];
        char *d;
        Value r = phpn_str_alloc(s.len, &d);
        for (uint32_t i = 0; i < s.len; i++) d[i] = (char)map[(unsigned char)s.s->data[i]];
        return r;
    }
    PArr *pairs = arr_arg(ARG(1), "strtr", 2).a;
    Value out = phpn_str("", 0);
    uint32_t i = 0;
    while (i < s.len) {
        size_t best = 0;
        Value rep = PHPN_NULL;
        FOREACH(pairs, e) {
            Value k = S(e->key);
            if (k.len > best && k.len <= s.len - i && memcmp(s.s->data + i, k.s->data, k.len) == 0) { best = k.len; rep = e->val; }
        }
        if (best) { phpn_concat_assign(&out, S(rep)); i += (uint32_t)best; }
        else { phpn_concat_assign(&out, phpn_str(s.s->data + i, 1)); i++; }
    }
    return out;
}

PHPN_BUILTIN(str_ireplace) {
    (void)self_; (void)argc;
    Value search = S(ARG(0)), rep = S(ARG(1)), subj = S(ARG(2));
    if (!search.len) return subj;
    Value out = phpn_str("", 0);
    size_t pos = 0;
    int64_t p;
    while ((p = find_bytes(subj.s->data, subj.len, search.s->data, search.len, pos, true)) >= 0) {
        phpn_concat_assign(&out, phpn_str(subj.s->data + pos, (size_t)p - pos));
        phpn_concat_assign(&out, rep);
        pos = (size_t)p + search.len;
    }
    phpn_concat_assign(&out, phpn_str(subj.s->data + pos, subj.len - pos));
    return out;
}

PHPN_BUILTIN(wordwrap) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t width = HAS(1) ? phpn_to_int(ARG(1)) : 75;
    Value brk = HAS(2) ? S(ARG(2)) : phpn_str("\n", 1);
    bool cut = HAS(3) && phpn_truthy(ARG(3));
    Value out = phpn_str("", 0);
    int64_t linelen = 0, i = 0, n = s.len;
    const char *d = s.s->data;
    while (i < n) {
        int64_t j = i;
        while (j < n && d[j] != ' ' && d[j] != '\n') j++;
        int64_t wl = j - i;
        if (linelen > 0 && linelen + 1 + wl > width) { phpn_concat_assign(&out, brk); linelen = 0; }
        else if (linelen > 0) { phpn_concat_assign(&out, phpn_str(" ", 1)); linelen++; }
        while (cut && wl > width) {
            phpn_concat_assign(&out, phpn_str(d + i, (size_t)width));
            phpn_concat_assign(&out, brk);
            i += width; wl -= width;
        }
        phpn_concat_assign(&out, phpn_str(d + i, (size_t)wl));
        linelen += wl;
        i = j;
        if (i < n && d[i] == '\n') { phpn_concat_assign(&out, phpn_str("\n", 1)); linelen = 0; i++; }
        else if (i < n) i++;
    }
    return out;
}

PHPN_BUILTIN(nl2br) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        if (s.s->data[i] == '\n') phpn_concat_assign(&out, phpn_str("<br />\n", 7));
        else phpn_concat_assign(&out, phpn_str(s.s->data + i, 1));
    }
    return out;
}

/* PHP's php_tag_find: normalize "<a whatever>" / "</a>" to "<a>" and look it up in the allow set */
static bool st_tag_find(const char *tag, size_t len, const char *set) {
    if (len == 0) return false;
    char *norm = malloc(len + 2), *n = norm;
    const char *t = tag;
    int state = 0;
    bool done = false;
    char c = (char)tolower((unsigned char)*t);
    while (!done) {
        switch (c) {
            case '<': *(n++) = c; break;
            case '>': done = true; break;
            default:
                if (!isspace((unsigned char)c)) {
                    if (state == 0) state = 1;
                    if (c != '/' || (*(t - 1) != '<' && *(t + 1) != '>')) *(n++) = c;
                } else if (state == 1) done = true;
                break;
        }
        c = (char)tolower((unsigned char)*(++t));
    }
    *(n++) = '>';
    *n = '\0';
    bool found = strstr(set, norm) != NULL;
    free(norm);
    return found;
}

/* port of PHP's php_strip_tags_ex state machine (states: 0 text, 1 html tag, 2 php tag, 3 <! tag, 4 comment) */
static size_t st_strip(char *rbuf, const char *buf, size_t len, const char *allow) {
    const char *p = buf, *end = buf + len;
    char *rp = rbuf, c, lc = '\0';
    int br = 0, depth = 0, in_q = 0;
    char is_xml = 0;
    size_t tcap = 0, tlen = 0;
    char *tbuf = NULL;
#define TPUT(ch) do { if (allow) { if (tlen + 2 > tcap) { tcap = tcap ? tcap * 2 : 1024; tbuf = realloc(tbuf, tcap); } tbuf[tlen++] = (ch); } } while (0)
state_0:
    if (p >= end) goto finish;
    c = *p;
    switch (c) {
        case '\0': break;
        case '<':
            if (in_q) break;
            if (p + 1 < end && isspace((unsigned char)p[1])) { *(rp++) = c; break; }
            lc = '<';
            TPUT('<');
            p++;
            goto state_1;
        case '>':
            if (depth) { depth--; break; }
            if (in_q) break;
            *(rp++) = c;
            break;
        default: *(rp++) = c; break;
    }
    p++;
    goto state_0;
state_1:
    if (p >= end) goto finish;
    c = *p;
    switch (c) {
        case '\0': break;
        case '<':
            if (in_q) break;
            if (p + 1 < end && isspace((unsigned char)p[1])) goto reg_char_1;
            depth++;
            break;
        case '>':
            if (depth) { depth--; break; }
            if (in_q) break;
            lc = '>';
            if (is_xml && p >= buf + 1 && *(p - 1) == '-') break;
            in_q = is_xml = 0;
            if (allow) {
                TPUT('>');
                tbuf[tlen] = '\0';
                if (st_tag_find(tbuf, tlen, allow)) { memcpy(rp, tbuf, tlen); rp += tlen; }
                tlen = 0;
            }
            p++;
            goto state_0;
        case '"': case '\'':
            if (p != buf && (!in_q || *p == in_q)) in_q = in_q ? 0 : *p;
            goto reg_char_1;
        case '!':
            if (p >= buf + 1 && *(p - 1) == '<') { lc = c; p++; goto state_3; }
            goto reg_char_1;
        case '?':
            if (p >= buf + 1 && *(p - 1) == '<') { br = 0; p++; goto state_2; }
            goto reg_char_1;
        default:
        reg_char_1:
            TPUT(c);
            break;
    }
    p++;
    goto state_1;
state_2:
    if (p >= end) goto finish;
    c = *p;
    switch (c) {
        case '(': if (lc != '"' && lc != '\'') { lc = '('; br++; } break;
        case ')': if (lc != '"' && lc != '\'') { lc = ')'; br--; } break;
        case '>':
            if (depth) { depth--; break; }
            if (in_q) break;
            if (!br && p >= buf + 1 && lc != '"' && *(p - 1) == '?') { in_q = 0; tlen = 0; p++; goto state_0; }
            break;
        case '"': case '\'':
            if (p >= buf + 1 && *(p - 1) != '\\') {
                if (lc == c) lc = '\0';
                else if (lc != '\\') lc = c;
                if (p != buf && (!in_q || *p == in_q)) in_q = in_q ? 0 : *p;
            }
            break;
        case 'l': case 'L':
            if (p > buf + 4 && (*(p - 1) == 'm' || *(p - 1) == 'M') && (*(p - 2) == 'x' || *(p - 2) == 'X')
                && *(p - 3) == '?' && *(p - 4) == '<') { is_xml = 1; p++; goto state_1; }
            break;
        default: break;
    }
    p++;
    goto state_2;
state_3:
    if (p >= end) goto finish;
    c = *p;
    switch (c) {
        case '>':
            if (depth) { depth--; break; }
            if (in_q) break;
            in_q = 0; tlen = 0; p++;
            goto state_0;
        case '"': case '\'':
            if (p != buf && *(p - 1) != '\\' && (!in_q || *p == in_q)) in_q = in_q ? 0 : *p;
            break;
        case '-':
            if (p >= buf + 2 && *(p - 1) == '-' && *(p - 2) == '!') { p++; goto state_4; }
            break;
        case 'E': case 'e':
            if (p > buf + 6 && strncasecmp(p - 6, "doctyp", 6) == 0) { p++; goto state_1; }
            break;
        default: break;
    }
    p++;
    goto state_3;
state_4:
    while (p < end) {
        if (*p == '>' && !in_q && p >= buf + 2 && *(p - 1) == '-' && *(p - 2) == '-') { in_q = 0; tlen = 0; p++; goto state_0; }
        p++;
    }
finish:
#undef TPUT
    free(tbuf);
    return (size_t)(rp - rbuf);
}

PHPN_BUILTIN(strip_tags) {
    (void)self_;
    Value s = S(ARG(0));
    char *allow = NULL;
    if (argc > 1 && ARG(1).t == T_ARRAY) {
        size_t cap = 1, n = 0;
        allow = malloc(cap);
        FOREACH(ARG(1).a, e) {
            Value t = S(e->val);
            allow = realloc(allow, cap += t.len + 2);
            allow[n++] = '<';
            for (uint32_t i = 0; i < t.len; i++) allow[n++] = (char)tolower((unsigned char)t.s->data[i]);
            allow[n++] = '>';
        }
        allow[n] = '\0';
        if (n == 0) { free(allow); allow = NULL; }
    } else if (argc > 1 && ARG(1).t != T_NULL) {
        Value t = S(ARG(1));
        allow = malloc(t.len + 1);
        for (uint32_t i = 0; i < t.len; i++) allow[i] = (char)tolower((unsigned char)t.s->data[i]);
        allow[t.len] = '\0';
    }
    char *out = malloc(s.len + 1);
    size_t n = st_strip(out, s.s->data, s.len, allow);
    Value r = phpn_str(out, n);
    free(out);
    free(allow);
    return r;
}

PHPN_BUILTIN(addslashes) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c == '\'' || c == '"' || c == '\\') phpn_concat_assign(&out, phpn_str("\\", 1));
        if (c == 0) { phpn_concat_assign(&out, phpn_str("\\0", 2)); continue; }
        phpn_concat_assign(&out, phpn_str(&c, 1));
    }
    return out;
}

Value phpn_sprintf(int argc, Value *argv);
PHPN_BUILTIN(vsprintf) {
    (void)self_; (void)argc;
    PArr *a = arr_arg(ARG(1), "vsprintf", 2).a;
    Value *args = phpn_alloc(sizeof(Value) * (a->count + 1));
    int n = 0;
    args[n++] = ARG(0);
    FOREACH(a, e) args[n++] = e->val;
    return phpn_sprintf(n, args);
}

static int str_cmp_ci(Value a, Value b, int64_t n) {
    size_t la = a.len, lb = b.len;
    if (n >= 0) { if ((size_t)n < la) la = (size_t)n; if ((size_t)n < lb) lb = (size_t)n; }
    size_t m = la < lb ? la : lb;
    for (size_t i = 0; i < m; i++) {
        int x = tolower((unsigned char)a.s->data[i]), y = tolower((unsigned char)b.s->data[i]);
        if (x != y) return x < y ? -1 : 1;
    }
    return la == lb ? 0 : (la < lb ? -1 : 1);
}
PHPN_BUILTIN(strcasecmp) { (void)self_; (void)argc; return phpn_int(str_cmp_ci(S(ARG(0)), S(ARG(1)), -1)); }
PHPN_BUILTIN(strncasecmp) { (void)self_; (void)argc; return phpn_int(str_cmp_ci(S(ARG(0)), S(ARG(1)), phpn_to_int(ARG(2)))); }
PHPN_BUILTIN(strncmp) {
    (void)self_; (void)argc;
    Value a = S(ARG(0)), b = S(ARG(1));
    size_t n = (size_t)phpn_to_int(ARG(2));
    size_t la = a.len < n ? a.len : n, lb = b.len < n ? b.len : n;
    int r = memcmp(a.s->data, b.s->data, la < lb ? la : lb);
    if (r) return phpn_int(r < 0 ? -1 : 1);
    return phpn_int(la == lb ? 0 : (la < lb ? -1 : 1));
}

/* "natural order" comparison: "img12" > "img2", PHP's strnatcmp_ex (Martin Pool's algorithm): leading zeros are
 * skipped, whitespace is ignored, a run of digits starting with 0 compares as a fraction ("01" < "1") */
#define NAT_AT(p, end) ((p) < (end) ? *(p) : 0)
static int nat_right(const unsigned char **a, const unsigned char *ae, const unsigned char **b, const unsigned char *be) {
    int bias = 0;
    for (;; (*a)++, (*b)++) {
        bool da = *a < ae && isdigit(**a), db = *b < be && isdigit(**b);
        if (!da && !db) return bias;
        if (!da) return -1;
        if (!db) return 1;
        if (**a < **b) { if (!bias) bias = -1; }
        else if (**a > **b) { if (!bias) bias = 1; }
    }
}
static int nat_left(const unsigned char **a, const unsigned char *ae, const unsigned char **b, const unsigned char *be) {
    for (;; (*a)++, (*b)++) {
        bool da = *a < ae && isdigit(**a), db = *b < be && isdigit(**b);
        if (!da && !db) return 0;
        if (!da) return -1;
        if (!db) return 1;
        if (**a < **b) return -1;
        if (**a > **b) return 1;
    }
}
static int natcmp(Value av, Value bv, bool ci) {
    if (av.len == 0 || bv.len == 0) return av.len == bv.len ? 0 : (av.len > bv.len ? 1 : -1);
    const unsigned char *ap = (const unsigned char *)av.s->data, *bp = (const unsigned char *)bv.s->data;
    const unsigned char *ae = ap + av.len, *be = bp + bv.len;
    unsigned char ca = *ap, cb = *bp;
    while (ca == '0' && ap + 1 < ae && isdigit(ap[1])) ca = *++ap;
    while (cb == '0' && bp + 1 < be && isdigit(bp[1])) cb = *++bp;
    for (;;) {
        while (isspace(ca)) { ++ap; ca = NAT_AT(ap, ae); }
        while (isspace(cb)) { ++bp; cb = NAT_AT(bp, be); }
        if (isdigit(ca) && isdigit(cb)) {
            int r = (ca == '0' || cb == '0') ? nat_left(&ap, ae, &bp, be) : nat_right(&ap, ae, &bp, be);
            if (r) return r;
            if (ap >= ae && bp >= be) return 0;
            if (ap >= ae) return -1;
            if (bp >= be) return 1;
            ca = *ap; cb = *bp;
        }
        if (ci) { ca = (unsigned char)toupper(ca); cb = (unsigned char)toupper(cb); }
        if (ca < cb) return -1;
        if (ca > cb) return 1;
        ++ap; ++bp;
        if (ap >= ae && bp >= be) return 0;
        if (ap >= ae) return -1;
        if (bp >= be) return 1;
        ca = *ap; cb = *bp;
    }
}
int phpn_natcmp(Value a, Value b, bool ci) { return natcmp(a, b, ci); }
PHPN_BUILTIN(strnatcmp) { (void)self_; (void)argc; return phpn_int(natcmp(S(ARG(0)), S(ARG(1)), false)); }
PHPN_BUILTIN(strnatcasecmp) { (void)self_; (void)argc; return phpn_int(natcmp(S(ARG(0)), S(ARG(1)), true)); }

PHPN_BUILTIN(str_word_count) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t fmt = HAS(1) ? phpn_to_int(ARG(1)) : 0;
    Value r = phpn_arr(8);
    int64_t cnt = 0;
    uint32_t i = 0;
    while (i < s.len) {
        while (i < s.len && !(isalpha((unsigned char)s.s->data[i]) || s.s->data[i] == '\'' || s.s->data[i] == '-')) i++;
        uint32_t st = i;
        while (i < s.len && (isalpha((unsigned char)s.s->data[i]) || s.s->data[i] == '\'' || s.s->data[i] == '-')) i++;
        if (i > st) { cnt++; if (fmt == 1) phpn_arr_push(r.a, phpn_str(s.s->data + st, i - st)); else if (fmt == 2) phpn_arr_set(r.a, phpn_int(st), phpn_str(s.s->data + st, i - st)); }
    }
    return fmt ? r : phpn_int(cnt);
}

PHPN_BUILTIN(levenshtein) {
    (void)self_; (void)argc;
    Value a = S(ARG(0)), b = S(ARG(1));
    int64_t *prev = phpn_alloc_atomic(sizeof(int64_t) * (b.len + 1)), *cur = phpn_alloc_atomic(sizeof(int64_t) * (b.len + 1));
    for (uint32_t j = 0; j <= b.len; j++) prev[j] = j;
    for (uint32_t i = 1; i <= a.len; i++) {
        cur[0] = i;
        for (uint32_t j = 1; j <= b.len; j++) {
            int64_t c = prev[j - 1] + (a.s->data[i - 1] != b.s->data[j - 1]);
            if (prev[j] + 1 < c) c = prev[j] + 1;
            if (cur[j - 1] + 1 < c) c = cur[j - 1] + 1;
            cur[j] = c;
        }
        int64_t *t = prev; prev = cur; cur = t;
    }
    return phpn_int(prev[b.len]);
}

static size_t sim(const char *a, size_t la, const char *b, size_t lb) {
    size_t max = 0, pa = 0, pb = 0;
    for (size_t i = 0; i < la; i++)
        for (size_t j = 0; j < lb; j++) {
            size_t k = 0;
            while (i + k < la && j + k < lb && a[i + k] == b[j + k]) k++;
            if (k > max) { max = k; pa = i; pb = j; }
        }
    if (!max) return 0;
    return max + sim(a, pa, b, pb) + sim(a + pa + max, la - pa - max, b + pb + max, lb - pb - max);
}
/* similar_text($string1, $string2, &$percent = null) */
PHPN_BUILTIN_REF(similar_text) {
    (void)argc;
    Value a = S(ARG(0)), b = S(ARG(1));
    size_t n = (a.len + b.len) ? sim(a.s->data, a.len, b.s->data, b.len) : 0;
    if (ref) phpn_assign(ref, phpn_float(a.len + b.len ? (double)n * 2.0 * 100.0 / (double)(a.len + b.len) : 0.0));
    return phpn_int((int64_t)n);
}

/* ---------- encoding ---------- */

static const char B64[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";

PHPN_BUILTIN(str_rot13) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    char *d;
    Value r = phpn_str_alloc(s.len, &d);
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c >= 'a' && c <= 'z') c = (char)('a' + (c - 'a' + 13) % 26);
        else if (c >= 'A' && c <= 'Z') c = (char)('A' + (c - 'A' + 13) % 26);
        d[i] = c;
    }
    return r;
}

/* RFC 2045 quoted-printable, as PHP's php_quot_print_encode() (75-character lines, soft breaks "=\r\n") */
PHPN_BUILTIN(quoted_printable_encode) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    static const char hex[] = "0123456789ABCDEF";
    const unsigned char *str = (const unsigned char *)s.s->data;
    size_t length = s.len, lp = 0;
    char *out = phpn_alloc_atomic(3 * length + 3 * (3 * length / 75 + 1) + 1), *d = out;
    while (length--) {
        unsigned char c = *str++;
        if (c == '\r' && length > 0 && *str == '\n') {
            *d++ = '\r';
            *d++ = (char)*str++;
            length--;
            lp = 0;
        } else if (iscntrl(c) || c == 0x7f || (c & 0x80) || c == '=' || (c == ' ' && length > 0 && *str == '\r')) {
            if (((lp += 3) > 75 && c <= 0x7f) || (c > 0x7f && c <= 0xdf && lp + 3 > 75) || (c > 0xdf && c <= 0xef && lp + 6 > 75)
                || (c > 0xef && c <= 0xf4 && lp + 9 > 75)) {
                *d++ = '=';
                *d++ = '\r';
                *d++ = '\n';
                lp = 3;
            }
            *d++ = '=';
            *d++ = hex[c >> 4];
            *d++ = hex[c & 0xf];
        } else {
            if (++lp > 75) {
                *d++ = '=';
                *d++ = '\r';
                *d++ = '\n';
                lp = 1;
            }
            *d++ = (char)c;
        }
    }
    return phpn_str(out, (size_t)(d - out));
}

PHPN_BUILTIN(quoted_printable_decode) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    const char *in = s.s->data;
    size_t n = s.len, i = 0, j = 0;
    char *out = phpn_alloc_atomic(n + 1);
    while (i < n && in[i]) {
        if (in[i] == '=') {
            if (i + 2 < n && isxdigit((unsigned char)in[i + 1]) && isxdigit((unsigned char)in[i + 2])) {
                char h[3] = {in[i + 1], in[i + 2], 0};
                out[j++] = (char)strtol(h, NULL, 16);
                i += 3;
                continue;
            }
            size_t k = 1;
            while (i + k < n && (in[i + k] == ' ' || in[i + k] == '\t')) k++;
            if (i + k >= n || !in[i + k]) i += k;
            else if (in[i + k] == '\r' && i + k + 1 < n && in[i + k + 1] == '\n') i += k + 2;
            else if (in[i + k] == '\r' || in[i + k] == '\n') i += k + 1;
            else out[j++] = in[i++];
        } else {
            out[j++] = in[i++];
        }
    }
    return phpn_str(out, j);
}

PHPN_BUILTIN(base64_encode) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    size_t n = s.len, olen = (n + 2) / 3 * 4;
    char *d;
    Value r = phpn_str_alloc(olen, &d);
    const unsigned char *p = (const unsigned char *)s.s->data;
    size_t o = 0;
    for (size_t i = 0; i < n; i += 3) {
        uint32_t v = (uint32_t)p[i] << 16 | (i + 1 < n ? (uint32_t)p[i + 1] << 8 : 0) | (i + 2 < n ? p[i + 2] : 0);
        d[o++] = B64[v >> 18 & 63];
        d[o++] = B64[v >> 12 & 63];
        d[o++] = i + 1 < n ? B64[v >> 6 & 63] : '=';
        d[o++] = i + 2 < n ? B64[v & 63] : '=';
    }
    return r;
}

PHPN_BUILTIN(base64_decode) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    char *d;
    Value r = phpn_str_alloc(s.len, &d);
    uint32_t acc = 0;
    int bits = 0;
    size_t o = 0;
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        const char *pos = c ? strchr(B64, c) : NULL;
        if (c == '-' ) pos = B64 + 62;
        if (c == '_') pos = B64 + 63;
        if (!pos) continue;
        acc = acc << 6 | (uint32_t)(pos - B64);
        bits += 6;
        if (bits >= 8) { bits -= 8; d[o++] = (char)(acc >> bits & 0xFF); }
    }
    (void)r;
    return phpn_str(d, o);
}

PHPN_BUILTIN(bin2hex) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    char *d;
    Value r = phpn_str_alloc((size_t)s.len * 2, &d);
    for (uint32_t i = 0; i < s.len; i++) sprintf(d + i * 2, "%02x", (unsigned char)s.s->data[i]);
    return r;
}

PHPN_BUILTIN(hex2bin) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    if (s.len % 2) { phpn_warn("hex2bin(): Hexadecimal input string must have an even length"); return FALSE_V; }
    char *d;
    Value r = phpn_str_alloc(s.len / 2, &d);
    for (uint32_t i = 0; i < s.len / 2; i++) {
        unsigned v;
        if (sscanf(s.s->data + i * 2, "%2x", &v) != 1) return FALSE_V;
        d[i] = (char)v;
    }
    return r;
}

static Value urlenc(Value s, bool raw) {
    s = S(s);
    Value out = phpn_str("", 0);
    char buf[4];
    for (uint32_t i = 0; i < s.len; i++) {
        unsigned char c = (unsigned char)s.s->data[i];
        if ((c < 128 && isalnum(c)) || c == '-' || c == '_' || c == '.' || (raw && c == '~')) phpn_concat_assign(&out, phpn_str((char *)&c, 1));
        else if (c == ' ' && !raw) phpn_concat_assign(&out, phpn_str("+", 1));
        else { snprintf(buf, sizeof buf, "%%%02X", c); phpn_concat_assign(&out, phpn_str(buf, 3)); }
    }
    return out;
}
PHPN_BUILTIN(urlencode) { (void)self_; (void)argc; return urlenc(ARG(0), false); }
PHPN_BUILTIN(rawurlencode) { (void)self_; (void)argc; return urlenc(ARG(0), true); }
PHPN_BUILTIN(urldecode) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    char *d;
    Value r = phpn_str_alloc(s.len, &d);
    size_t o = 0;
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        unsigned v;
        if (c == '+') d[o++] = ' ';
        else if (c == '%' && i + 2 < s.len && sscanf(s.s->data + i + 1, "%2x", &v) == 1) { d[o++] = (char)v; i += 2; }
        else d[o++] = c;
    }
    (void)r;
    return phpn_str(d, o);
}
/* nested arrays become a[b][c]=v (brackets encoded, as in PHP); null values are skipped; true/false -> 1/0 */
static void hbq_add(Value *out, PArr *a, Value prefix, bool nested, int depth) {
    FOREACH(a, e) {
        Value v = phpn_deref(e->val);
        if (v.t == T_NULL) continue;
        Value name = urlenc(e->key, false);
        if (nested) {
            Value n = phpn_str("", 0);
            phpn_concat_assign(&n, prefix);
            phpn_concat_assign(&n, phpn_str("%5B", 3));
            phpn_concat_assign(&n, name);
            phpn_concat_assign(&n, phpn_str("%5D", 3));
            name = n;
        }
        if (v.t == T_ARRAY) {
            if (depth < 64) hbq_add(out, v.a, name, true, depth + 1);
            continue;
        }
        if (out->len) phpn_concat_assign(out, phpn_str("&", 1));
        phpn_concat_assign(out, name);
        phpn_concat_assign(out, phpn_str("=", 1));
        phpn_concat_assign(out, v.t == T_BOOL ? phpn_str(v.i ? "1" : "0", 1) : urlenc(v, false));
    }
}
PHPN_BUILTIN(http_build_query) {
    (void)self_; (void)argc;
    PArr *a = arr_arg(ARG(0), "http_build_query", 1).a;
    Value out = phpn_str("", 0);
    hbq_add(&out, a, phpn_str("", 0), false, 0);
    return out;
}

/* ---------- hashes ---------- */

typedef struct { uint32_t s[4]; uint64_t len; unsigned char buf[64]; size_t blen; } Md5;
#define ROL(x, c) (((x) << (c)) | ((x) >> (32 - (c))))
/* unrolled rounds (constant shifts and message indices): about 3x faster than a loop with table lookups */
#define MD5_F(x, y, z) ((z) ^ ((x) & ((y) ^ (z))))
#define MD5_G(x, y, z) ((y) ^ ((z) & ((x) ^ (y))))
#define MD5_H(x, y, z) ((x) ^ (y) ^ (z))
#define MD5_I(x, y, z) ((y) ^ ((x) | ~(z)))
#define MD5_STEP(f, a, b, c, d, x, k, r) ((a) += f((b), (c), (d)) + (x) + (uint32_t)(k), (a) = ROL((a), (r)) + (b))
static void md5_block(uint32_t *s, const unsigned char *p) {
    uint32_t w[16];
    for (int i = 0; i < 16; i++) w[i] = (uint32_t)p[i * 4] | (uint32_t)p[i * 4 + 1] << 8 | (uint32_t)p[i * 4 + 2] << 16 | (uint32_t)p[i * 4 + 3] << 24;
    uint32_t a = s[0], b = s[1], c = s[2], d = s[3];
    MD5_STEP(MD5_F, a, b, c, d, w[0], 0xd76aa478, 7);
    MD5_STEP(MD5_F, d, a, b, c, w[1], 0xe8c7b756, 12);
    MD5_STEP(MD5_F, c, d, a, b, w[2], 0x242070db, 17);
    MD5_STEP(MD5_F, b, c, d, a, w[3], 0xc1bdceee, 22);
    MD5_STEP(MD5_F, a, b, c, d, w[4], 0xf57c0faf, 7);
    MD5_STEP(MD5_F, d, a, b, c, w[5], 0x4787c62a, 12);
    MD5_STEP(MD5_F, c, d, a, b, w[6], 0xa8304613, 17);
    MD5_STEP(MD5_F, b, c, d, a, w[7], 0xfd469501, 22);
    MD5_STEP(MD5_F, a, b, c, d, w[8], 0x698098d8, 7);
    MD5_STEP(MD5_F, d, a, b, c, w[9], 0x8b44f7af, 12);
    MD5_STEP(MD5_F, c, d, a, b, w[10], 0xffff5bb1, 17);
    MD5_STEP(MD5_F, b, c, d, a, w[11], 0x895cd7be, 22);
    MD5_STEP(MD5_F, a, b, c, d, w[12], 0x6b901122, 7);
    MD5_STEP(MD5_F, d, a, b, c, w[13], 0xfd987193, 12);
    MD5_STEP(MD5_F, c, d, a, b, w[14], 0xa679438e, 17);
    MD5_STEP(MD5_F, b, c, d, a, w[15], 0x49b40821, 22);
    MD5_STEP(MD5_G, a, b, c, d, w[1], 0xf61e2562, 5);
    MD5_STEP(MD5_G, d, a, b, c, w[6], 0xc040b340, 9);
    MD5_STEP(MD5_G, c, d, a, b, w[11], 0x265e5a51, 14);
    MD5_STEP(MD5_G, b, c, d, a, w[0], 0xe9b6c7aa, 20);
    MD5_STEP(MD5_G, a, b, c, d, w[5], 0xd62f105d, 5);
    MD5_STEP(MD5_G, d, a, b, c, w[10], 0x02441453, 9);
    MD5_STEP(MD5_G, c, d, a, b, w[15], 0xd8a1e681, 14);
    MD5_STEP(MD5_G, b, c, d, a, w[4], 0xe7d3fbc8, 20);
    MD5_STEP(MD5_G, a, b, c, d, w[9], 0x21e1cde6, 5);
    MD5_STEP(MD5_G, d, a, b, c, w[14], 0xc33707d6, 9);
    MD5_STEP(MD5_G, c, d, a, b, w[3], 0xf4d50d87, 14);
    MD5_STEP(MD5_G, b, c, d, a, w[8], 0x455a14ed, 20);
    MD5_STEP(MD5_G, a, b, c, d, w[13], 0xa9e3e905, 5);
    MD5_STEP(MD5_G, d, a, b, c, w[2], 0xfcefa3f8, 9);
    MD5_STEP(MD5_G, c, d, a, b, w[7], 0x676f02d9, 14);
    MD5_STEP(MD5_G, b, c, d, a, w[12], 0x8d2a4c8a, 20);
    MD5_STEP(MD5_H, a, b, c, d, w[5], 0xfffa3942, 4);
    MD5_STEP(MD5_H, d, a, b, c, w[8], 0x8771f681, 11);
    MD5_STEP(MD5_H, c, d, a, b, w[11], 0x6d9d6122, 16);
    MD5_STEP(MD5_H, b, c, d, a, w[14], 0xfde5380c, 23);
    MD5_STEP(MD5_H, a, b, c, d, w[1], 0xa4beea44, 4);
    MD5_STEP(MD5_H, d, a, b, c, w[4], 0x4bdecfa9, 11);
    MD5_STEP(MD5_H, c, d, a, b, w[7], 0xf6bb4b60, 16);
    MD5_STEP(MD5_H, b, c, d, a, w[10], 0xbebfbc70, 23);
    MD5_STEP(MD5_H, a, b, c, d, w[13], 0x289b7ec6, 4);
    MD5_STEP(MD5_H, d, a, b, c, w[0], 0xeaa127fa, 11);
    MD5_STEP(MD5_H, c, d, a, b, w[3], 0xd4ef3085, 16);
    MD5_STEP(MD5_H, b, c, d, a, w[6], 0x04881d05, 23);
    MD5_STEP(MD5_H, a, b, c, d, w[9], 0xd9d4d039, 4);
    MD5_STEP(MD5_H, d, a, b, c, w[12], 0xe6db99e5, 11);
    MD5_STEP(MD5_H, c, d, a, b, w[15], 0x1fa27cf8, 16);
    MD5_STEP(MD5_H, b, c, d, a, w[2], 0xc4ac5665, 23);
    MD5_STEP(MD5_I, a, b, c, d, w[0], 0xf4292244, 6);
    MD5_STEP(MD5_I, d, a, b, c, w[7], 0x432aff97, 10);
    MD5_STEP(MD5_I, c, d, a, b, w[14], 0xab9423a7, 15);
    MD5_STEP(MD5_I, b, c, d, a, w[5], 0xfc93a039, 21);
    MD5_STEP(MD5_I, a, b, c, d, w[12], 0x655b59c3, 6);
    MD5_STEP(MD5_I, d, a, b, c, w[3], 0x8f0ccc92, 10);
    MD5_STEP(MD5_I, c, d, a, b, w[10], 0xffeff47d, 15);
    MD5_STEP(MD5_I, b, c, d, a, w[1], 0x85845dd1, 21);
    MD5_STEP(MD5_I, a, b, c, d, w[8], 0x6fa87e4f, 6);
    MD5_STEP(MD5_I, d, a, b, c, w[15], 0xfe2ce6e0, 10);
    MD5_STEP(MD5_I, c, d, a, b, w[6], 0xa3014314, 15);
    MD5_STEP(MD5_I, b, c, d, a, w[13], 0x4e0811a1, 21);
    MD5_STEP(MD5_I, a, b, c, d, w[4], 0xf7537e82, 6);
    MD5_STEP(MD5_I, d, a, b, c, w[11], 0xbd3af235, 10);
    MD5_STEP(MD5_I, c, d, a, b, w[2], 0x2ad7d2bb, 15);
    MD5_STEP(MD5_I, b, c, d, a, w[9], 0xeb86d391, 21);
    s[0] += a; s[1] += b; s[2] += c; s[3] += d;
}
static void md5(const unsigned char *p, size_t n, unsigned char out[16]) {
    uint32_t s[4] = {0x67452301, 0xefcdab89, 0x98badcfe, 0x10325476};
    size_t i = 0;
    for (; i + 64 <= n; i += 64) md5_block(s, p + i);
    unsigned char tail[128];
    size_t r = n - i;
    memset(tail, 0, r + 9 <= 64 ? 64 : 128);
    memcpy(tail, p + i, r);
    tail[r] = 0x80;
    size_t tl = r + 1 + 8 <= 64 ? 64 : 128;
    uint64_t bits = (uint64_t)n * 8;
    for (int k = 0; k < 8; k++) tail[tl - 8 + k] = (unsigned char)(bits >> (8 * k));
    md5_block(s, tail);
    if (tl == 128) md5_block(s, tail + 64);
    for (int k = 0; k < 4; k++) for (int j = 0; j < 4; j++) out[k * 4 + j] = (unsigned char)(s[k] >> (8 * j));
}

static void sha1(const unsigned char *p, size_t n, unsigned char out[20]) {
    uint32_t h[5] = {0x67452301, 0xEFCDAB89, 0x98BADCFE, 0x10325476, 0xC3D2E1F0};
    size_t total = ((n + 8) / 64 + 1) * 64;
    unsigned char *m = calloc(1, total);
    memcpy(m, p, n);
    m[n] = 0x80;
    uint64_t bits = (uint64_t)n * 8;
    for (int k = 0; k < 8; k++) m[total - 1 - k] = (unsigned char)(bits >> (8 * k));
    for (size_t off = 0; off < total; off += 64) {
        uint32_t w[80];
        for (int i = 0; i < 16; i++) w[i] = (uint32_t)m[off + i * 4] << 24 | (uint32_t)m[off + i * 4 + 1] << 16 | (uint32_t)m[off + i * 4 + 2] << 8 | m[off + i * 4 + 3];
        for (int i = 16; i < 80; i++) w[i] = ROL(w[i - 3] ^ w[i - 8] ^ w[i - 14] ^ w[i - 16], 1);
        uint32_t a = h[0], b = h[1], c = h[2], d = h[3], e = h[4];
        for (int i = 0; i < 80; i++) {
            uint32_t f, k;
            if (i < 20) { f = (b & c) | (~b & d); k = 0x5A827999; }
            else if (i < 40) { f = b ^ c ^ d; k = 0x6ED9EBA1; }
            else if (i < 60) { f = (b & c) | (b & d) | (c & d); k = 0x8F1BBCDC; }
            else { f = b ^ c ^ d; k = 0xCA62C1D6; }
            uint32_t t = ROL(a, 5) + f + e + k + w[i];
            e = d; d = c; c = ROL(b, 30); b = a; a = t;
        }
        h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e;
    }
    free(m);
    for (int i = 0; i < 5; i++) for (int j = 0; j < 4; j++) out[i * 4 + j] = (unsigned char)(h[i] >> (24 - 8 * j));
}

#define ROR(x, c) (((x) >> (c)) | ((x) << (32 - (c))))
static void sha256(const unsigned char *p, size_t n, unsigned char out[32]) {
    static const uint32_t K[64] = {
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be,
        0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa,
        0x5cb0a9dc, 0x76f988da, 0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967, 0x27b70a85,
        0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3,
        0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070, 0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f,
        0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2};
    uint32_t h[8] = {0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19};
    size_t total = ((n + 8) / 64 + 1) * 64;
    unsigned char *m = calloc(1, total);
    memcpy(m, p, n);
    m[n] = 0x80;
    uint64_t bits = (uint64_t)n * 8;
    for (int k = 0; k < 8; k++) m[total - 1 - k] = (unsigned char)(bits >> (8 * k));
    for (size_t off = 0; off < total; off += 64) {
        uint32_t w[64];
        for (int i = 0; i < 16; i++) w[i] = (uint32_t)m[off + i * 4] << 24 | (uint32_t)m[off + i * 4 + 1] << 16 | (uint32_t)m[off + i * 4 + 2] << 8 | m[off + i * 4 + 3];
        for (int i = 16; i < 64; i++) {
            uint32_t s0 = ROR(w[i - 15], 7) ^ ROR(w[i - 15], 18) ^ (w[i - 15] >> 3);
            uint32_t s1 = ROR(w[i - 2], 17) ^ ROR(w[i - 2], 19) ^ (w[i - 2] >> 10);
            w[i] = w[i - 16] + s0 + w[i - 7] + s1;
        }
        uint32_t a = h[0], b = h[1], c = h[2], d = h[3], e = h[4], f = h[5], g = h[6], hh = h[7];
        for (int i = 0; i < 64; i++) {
            uint32_t S1 = ROR(e, 6) ^ ROR(e, 11) ^ ROR(e, 25), ch = (e & f) ^ (~e & g);
            uint32_t t1 = hh + S1 + ch + K[i] + w[i];
            uint32_t S0 = ROR(a, 2) ^ ROR(a, 13) ^ ROR(a, 22), mj = (a & b) ^ (a & c) ^ (b & c);
            uint32_t t2 = S0 + mj;
            hh = g; g = f; f = e; e = d + t1; d = c; c = b; b = a; a = t1 + t2;
        }
        h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
    }
    free(m);
    for (int i = 0; i < 8; i++) for (int j = 0; j < 4; j++) out[i * 4 + j] = (unsigned char)(h[i] >> (24 - 8 * j));
}

/* slicing-by-8: eight table lookups per 8 input bytes instead of one per byte */
static uint32_t crc32_calc(const unsigned char *p, size_t n) {
    static uint32_t table[8][256];
    static bool init = false;
    if (!init) {
        for (uint32_t i = 0; i < 256; i++) {
            uint32_t c = i;
            for (int k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >> 1) : c >> 1;
            table[0][i] = c;
        }
        for (uint32_t i = 0; i < 256; i++)
            for (int t = 1; t < 8; t++) table[t][i] = table[0][table[t - 1][i] & 0xFF] ^ (table[t - 1][i] >> 8);
        init = true;
    }
    uint32_t c = 0xFFFFFFFF;
    while (n >= 8) {
        uint32_t lo = c ^ ((uint32_t)p[0] | (uint32_t)p[1] << 8 | (uint32_t)p[2] << 16 | (uint32_t)p[3] << 24);
        uint32_t hi = (uint32_t)p[4] | (uint32_t)p[5] << 8 | (uint32_t)p[6] << 16 | (uint32_t)p[7] << 24;
        c = table[7][lo & 0xFF] ^ table[6][(lo >> 8) & 0xFF] ^ table[5][(lo >> 16) & 0xFF] ^ table[4][lo >> 24] ^
            table[3][hi & 0xFF] ^ table[2][(hi >> 8) & 0xFF] ^ table[1][(hi >> 16) & 0xFF] ^ table[0][hi >> 24];
        p += 8;
        n -= 8;
    }
    while (n--) c = table[0][(c ^ *p++) & 0xFF] ^ (c >> 8);
    return c ^ 0xFFFFFFFF;
}

static Value hexout(const unsigned char *d, size_t n, bool raw) {
    if (raw) return phpn_str((const char *)d, n);
    char *o;
    Value r = phpn_str_alloc(n * 2, &o);
    static const char hx[] = "0123456789abcdef";
    for (size_t i = 0; i < n; i++) { o[i * 2] = hx[d[i] >> 4]; o[i * 2 + 1] = hx[d[i] & 15]; }
    return r;
}

/* XXH3 128-bit (seed 0, default secret): hash('xxh128') — twig names compiled template classes with it */
static const unsigned char xxh3_secret[192] = {
    0xb8, 0xfe, 0x6c, 0x39, 0x23, 0xa4, 0x4b, 0xbe, 0x7c, 0x01, 0x81, 0x2c, 0xf7, 0x21, 0xad, 0x1c,
    0xde, 0xd4, 0x6d, 0xe9, 0x83, 0x90, 0x97, 0xdb, 0x72, 0x40, 0xa4, 0xa4, 0xb7, 0xb3, 0x67, 0x1f,
    0xcb, 0x79, 0xe6, 0x4e, 0xcc, 0xc0, 0xe5, 0x78, 0x82, 0x5a, 0xd0, 0x7d, 0xcc, 0xff, 0x72, 0x21,
    0xb8, 0x08, 0x46, 0x74, 0xf7, 0x43, 0x24, 0x8e, 0xe0, 0x35, 0x90, 0xe6, 0x81, 0x3a, 0x26, 0x4c,
    0x3c, 0x28, 0x52, 0xbb, 0x91, 0xc3, 0x00, 0xcb, 0x88, 0xd0, 0x65, 0x8b, 0x1b, 0x53, 0x2e, 0xa3,
    0x71, 0x64, 0x48, 0x97, 0xa2, 0x0d, 0xf9, 0x4e, 0x38, 0x19, 0xef, 0x46, 0xa9, 0xde, 0xac, 0xd8,
    0xa8, 0xfa, 0x76, 0x3f, 0xe3, 0x9c, 0x34, 0x3f, 0xf9, 0xdc, 0xbb, 0xc7, 0xc7, 0x0b, 0x4f, 0x1d,
    0x8a, 0x51, 0xe0, 0x4b, 0xcd, 0xb4, 0x59, 0x31, 0xc8, 0x9f, 0x7e, 0xc9, 0xd9, 0x78, 0x73, 0x64,
    0xea, 0xc5, 0xac, 0x83, 0x34, 0xd3, 0xeb, 0xc3, 0xc5, 0x81, 0xa0, 0xff, 0xfa, 0x13, 0x63, 0xeb,
    0x17, 0x0d, 0xdd, 0x51, 0xb7, 0xf0, 0xda, 0x49, 0xd3, 0x16, 0x55, 0x26, 0x29, 0xd4, 0x68, 0x9e,
    0x2b, 0x16, 0xbe, 0x58, 0x7d, 0x47, 0xa1, 0xfc, 0x8f, 0xf8, 0xb8, 0xd1, 0x7a, 0xd0, 0x31, 0xce,
    0x45, 0xcb, 0x3a, 0x8f, 0x95, 0x16, 0x04, 0x28, 0xaf, 0xd7, 0xfb, 0xca, 0xbb, 0x4b, 0x40, 0x7e,
};
#define XP32_1 0x9E3779B1U
#define XP32_2 0x85EBCA77U
#define XP32_3 0xC2B2AE3DU
#define XP64_1 0x9E3779B185EBCA87ULL
#define XP64_2 0xC2B2AE3D27D4EB4FULL
#define XP64_3 0x165667B19E3779F9ULL
#define XP64_4 0x85EBCA77C2B2AE63ULL
#define XP64_5 0x27D4EB2F165667C5ULL
#define XPMX1 0x165667919E3779F9ULL
#define XPMX2 0x9FB21C651E98DF25ULL
typedef struct { uint64_t lo, hi; } X128;
static uint64_t xr64(const unsigned char *p) { uint64_t v = 0; for (int i = 7; i >= 0; i--) v = (v << 8) | p[i]; return v; }
static uint32_t xr32(const unsigned char *p) { return (uint32_t)p[0] | (uint32_t)p[1] << 8 | (uint32_t)p[2] << 16 | (uint32_t)p[3] << 24; }
static X128 xmul(uint64_t a, uint64_t b) { /* portable 64x64 -> 128 (no __int128 on 32-bit targets) */
    uint64_t lo_lo = (a & 0xFFFFFFFF) * (b & 0xFFFFFFFF), hi_lo = (a >> 32) * (b & 0xFFFFFFFF);
    uint64_t lo_hi = (a & 0xFFFFFFFF) * (b >> 32), hi_hi = (a >> 32) * (b >> 32);
    uint64_t cross = (lo_lo >> 32) + (hi_lo & 0xFFFFFFFF) + lo_hi;
    return (X128){(cross << 32) | (lo_lo & 0xFFFFFFFF), (hi_lo >> 32) + (cross >> 32) + hi_hi};
}
static uint64_t xfold(uint64_t a, uint64_t b) { X128 r = xmul(a, b); return r.lo ^ r.hi; }
static uint32_t xrotl32(uint32_t v, int r) { return (v << r) | (v >> (32 - r)); }
static uint64_t x64aval(uint64_t h) { h ^= h >> 33; h *= XP64_2; h ^= h >> 29; h *= XP64_3; h ^= h >> 32; return h; }
static uint64_t x3aval(uint64_t h) { h ^= h >> 37; h *= XPMX1; h ^= h >> 32; return h; }
static uint64_t xmix16(const unsigned char *in, const unsigned char *s) { return xfold(xr64(in) ^ xr64(s), xr64(in + 8) ^ xr64(s + 8)); }
static X128 xmix32(X128 acc, const unsigned char *a, const unsigned char *b, const unsigned char *s) {
    acc.lo += xmix16(a, s);
    acc.lo ^= xr64(b) + xr64(b + 8);
    acc.hi += xmix16(b, s + 16);
    acc.hi ^= xr64(a) + xr64(a + 8);
    return acc;
}
static void xacc512(uint64_t *acc, const unsigned char *in, const unsigned char *s) {
    for (int i = 0; i < 8; i++) {
        uint64_t dv = xr64(in + i * 8), dk = dv ^ xr64(s + i * 8);
        acc[i ^ 1] += dv;
        acc[i] += (uint64_t)(uint32_t)dk * (uint64_t)(uint32_t)(dk >> 32);
    }
}
static uint64_t xmerge(const uint64_t *acc, const unsigned char *s, uint64_t start) {
    for (int i = 0; i < 4; i++) start += xfold(acc[2 * i] ^ xr64(s + 16 * i), acc[2 * i + 1] ^ xr64(s + 16 * i + 8));
    return x3aval(start);
}
static X128 xxh128(const unsigned char *in, size_t len) {
    const unsigned char *s = xxh3_secret;
    X128 h;
    if (len == 0) {
        h.lo = x64aval(xr64(s + 64) ^ xr64(s + 72));
        h.hi = x64aval(xr64(s + 80) ^ xr64(s + 88));
        return h;
    }
    if (len <= 3) {
        uint32_t cl = ((uint32_t)in[0] << 16) | ((uint32_t)in[len >> 1] << 24) | (uint32_t)in[len - 1] | ((uint32_t)len << 8);
        uint32_t ch = xrotl32(__builtin_bswap32(cl), 13);
        h.lo = x64aval((uint64_t)cl ^ (uint64_t)(xr32(s) ^ xr32(s + 4)));
        h.hi = x64aval((uint64_t)ch ^ (uint64_t)(xr32(s + 8) ^ xr32(s + 12)));
        return h;
    }
    if (len <= 8) {
        uint64_t in64 = xr32(in) + ((uint64_t)xr32(in + len - 4) << 32);
        uint64_t keyed = in64 ^ (xr64(s + 16) ^ xr64(s + 24));
        X128 m = xmul(keyed, XP64_1 + ((uint64_t)len << 2));
        m.hi += m.lo << 1;
        m.lo ^= m.hi >> 3;
        m.lo ^= m.lo >> 35; m.lo *= XPMX2; m.lo ^= m.lo >> 28;
        m.hi = x3aval(m.hi);
        return m;
    }
    if (len <= 16) {
        uint64_t fl = xr64(s + 32) ^ xr64(s + 40), fh = xr64(s + 48) ^ xr64(s + 56);
        uint64_t lo = xr64(in), hi = xr64(in + len - 8);
        X128 m = xmul(lo ^ hi ^ fl, XP64_1);
        m.lo += (uint64_t)(len - 1) << 54;
        hi ^= fh;
        m.hi += hi + (uint64_t)(uint32_t)hi * (uint64_t)(XP32_2 - 1);
        m.lo ^= __builtin_bswap64(m.hi);
        h = xmul(m.lo, XP64_2);
        h.hi += m.hi * XP64_2;
        h.lo = x3aval(h.lo);
        h.hi = x3aval(h.hi);
        return h;
    }
    if (len <= 240) {
        X128 acc = {len * XP64_1, 0};
        if (len <= 128) {
            if (len > 32) {
                if (len > 64) {
                    if (len > 96) acc = xmix32(acc, in + 48, in + len - 64, s + 96);
                    acc = xmix32(acc, in + 32, in + len - 48, s + 64);
                }
                acc = xmix32(acc, in + 16, in + len - 32, s + 32);
            }
            acc = xmix32(acc, in, in + len - 16, s);
        } else {
            for (unsigned i = 32; i < 160; i += 32) acc = xmix32(acc, in + i - 32, in + i - 16, s + i - 32);
            acc.lo = x3aval(acc.lo);
            acc.hi = x3aval(acc.hi);
            for (unsigned i = 160; i <= len; i += 32) acc = xmix32(acc, in + i - 32, in + i - 16, s + 3 + i - 160);
            acc = xmix32(acc, in + len - 16, in + len - 32, s + 136 - 17 - 16);
        }
        h.lo = x3aval(acc.lo + acc.hi);
        h.hi = (uint64_t)0 - x3aval(acc.lo * XP64_1 + acc.hi * XP64_4 + len * XP64_2);
        return h;
    }
    uint64_t acc[8] = {XP32_3, XP64_1, XP64_2, XP64_3, XP64_4, XP32_2, XP64_5, XP32_1};
    size_t stripes = (sizeof xxh3_secret - 64) / 8, block = 64 * stripes, nb = (len - 1) / block;
    for (size_t n = 0; n < nb; n++) {
        for (size_t k = 0; k < stripes; k++) xacc512(acc, in + n * block + k * 64, s + k * 8);
        for (int i = 0; i < 8; i++) { uint64_t a = acc[i]; a ^= a >> 47; a ^= xr64(s + sizeof xxh3_secret - 64 + i * 8); a *= XP32_1; acc[i] = a; }
    }
    size_t last = ((len - 1) - block * nb) / 64;
    for (size_t k = 0; k < last; k++) xacc512(acc, in + nb * block + k * 64, s + k * 8);
    xacc512(acc, in + len - 64, s + sizeof xxh3_secret - 64 - 7);
    h.lo = xmerge(acc, s + 11, (uint64_t)len * XP64_1);
    h.hi = xmerge(acc, s + sizeof xxh3_secret - 64 - 11, ~((uint64_t)len * XP64_2));
    return h;
}
static void xxh128_digest(const unsigned char *p, size_t n, unsigned char out[16]) {
    X128 h = xxh128(p, n);
    for (int i = 0; i < 8; i++) { out[i] = (unsigned char)(h.hi >> (56 - 8 * i)); out[8 + i] = (unsigned char)(h.lo >> (56 - 8 * i)); }
}

PHPN_BUILTIN(md5) { (void)self_; Value s = S(ARG(0)); unsigned char d[16]; md5((const unsigned char *)s.s->data, s.len, d); return hexout(d, 16, HAS(1) && phpn_truthy(ARG(1))); }
PHPN_BUILTIN(sha1) { (void)self_; Value s = S(ARG(0)); unsigned char d[20]; sha1((const unsigned char *)s.s->data, s.len, d); return hexout(d, 20, HAS(1) && phpn_truthy(ARG(1))); }
PHPN_BUILTIN(crc32) { (void)self_; (void)argc; Value s = S(ARG(0)); return phpn_int(crc32_calc((const unsigned char *)s.s->data, s.len)); }
PHPN_BUILTIN(hash) {
    (void)self_;
    Value algo = S(ARG(0)), s = S(ARG(1));
    bool raw = HAS(2) && phpn_truthy(ARG(2));
    const unsigned char *p = (const unsigned char *)s.s->data;
    unsigned char d[64];
    if (strcasecmp(algo.s->data, "md5") == 0) { md5(p, s.len, d); return hexout(d, 16, raw); }
    if (strcasecmp(algo.s->data, "sha512") == 0) { phpn_sha512(p, s.len, d, 0); return hexout(d, 64, raw); }
    if (strcasecmp(algo.s->data, "sha384") == 0) { phpn_sha512(p, s.len, d, 1); return hexout(d, 48, raw); }
    if (strcasecmp(algo.s->data, "sha1") == 0) { sha1(p, s.len, d); return hexout(d, 20, raw); }
    if (strcasecmp(algo.s->data, "sha256") == 0) { sha256(p, s.len, d); return hexout(d, 32, raw); }
    if (strcasecmp(algo.s->data, "xxh128") == 0) { xxh128_digest(p, s.len, d); return hexout(d, 16, raw); }
    if (strcasecmp(algo.s->data, "crc32b") == 0) {
        uint32_t c = crc32_calc(p, s.len);
        unsigned char b[4] = {(unsigned char)(c >> 24), (unsigned char)(c >> 16), (unsigned char)(c >> 8), (unsigned char)c};
        return hexout(b, 4, raw);
    }
    phpn_throwf(&cls_ValueError, "hash(): Argument #1 ($algo) must be a valid hashing algorithm");
}

/* the OS CSPRNG: random_bytes(), random_int(), password_hash() salts, session ids, tokens */
void phpn_os_random(void *buf, size_t n) {
    unsigned char *p = buf;
#if defined(_WIN32)
    extern int rand_s(unsigned int *); /* msvcrt: RtlGenRandom */
    while (n > 0) {
        unsigned int v;
        if (rand_s(&v) != 0) phpn_throwf(&cls_Exception, "Could not gather sufficient random data");
        size_t k = n < sizeof v ? n : sizeof v;
        memcpy(p, &v, k);
        p += k;
        n -= k;
    }
#elif defined(__APPLE__)
    arc4random_buf(p, n);
#elif defined(__EMSCRIPTEN__)
    while (n > 0) { /* crypto.getRandomValues() */
        size_t k = n < 256 ? n : 256;
        if (getentropy(p, k) != 0) phpn_throwf(&cls_Exception, "Could not gather sufficient random data");
        p += k;
        n -= k;
    }
#else
    /* unbuffered (no stdio buffer that forked server workers would share), kept open across calls */
    static int fd = -1;
    if (fd < 0) fd = open("/dev/urandom", O_RDONLY);
    while (n > 0) {
        ssize_t k = fd < 0 ? -1 : read(fd, p, n);
        if (k < 0 && errno == EINTR) continue;
        if (k <= 0) phpn_throwf(&cls_Exception, "Could not gather sufficient random data");
        p += k;
        n -= (size_t)k;
    }
#endif
}

PHPN_BUILTIN(random_bytes) {
    (void)self_; (void)argc;
    int64_t n = phpn_to_int(ARG(0));
    if (n < 1) phpn_throwf(&cls_ValueError, "random_bytes(): Argument #1 ($length) must be greater than 0");
    char *d;
    Value r = phpn_str_alloc((size_t)n, &d);
    phpn_os_random(d, (size_t)n);
    return r;
}

static void sha512_full(const unsigned char *p, size_t n, unsigned char *d) { phpn_sha512(p, n, d, 0); }
static void sha384_full(const unsigned char *p, size_t n, unsigned char *d) { phpn_sha512(p, n, d, 1); }

/* hash_hmac(algo, data, key, binary = false): md5, sha1, sha256, sha384, sha512 */
PHPN_BUILTIN(hash_hmac) {
    (void)self_;
    Value algo = S(ARG(0)), msg = S(ARG(1)), key = S(ARG(2));
    bool raw = HAS(3) && phpn_truthy(ARG(3));
    void (*h)(const unsigned char *, size_t, unsigned char *);
    size_t dl, bl = 64;
    if (strcasecmp(algo.s->data, "sha256") == 0) { h = sha256; dl = 32; }
    else if (strcasecmp(algo.s->data, "sha1") == 0) { h = sha1; dl = 20; }
    else if (strcasecmp(algo.s->data, "md5") == 0) { h = md5; dl = 16; }
    else if (strcasecmp(algo.s->data, "sha512") == 0) { h = sha512_full; dl = 64; bl = 128; }
    else if (strcasecmp(algo.s->data, "sha384") == 0) { h = sha384_full; dl = 48; bl = 128; }
    else phpn_throwf(&cls_ValueError, "hash_hmac(): Argument #1 ($algo) must be a valid cryptographic hashing algorithm");
    unsigned char k[128] = {0}, d[64];
    if (key.len > bl) {
        h((const unsigned char *)key.s->data, key.len, k);
        memset(k + dl, 0, sizeof k - dl); /* sha384 computes 64 bytes */
    } else memcpy(k, key.s->data, key.len);
    size_t n = msg.len > dl ? msg.len : dl;
    unsigned char *buf = malloc(bl + n);
    for (size_t i = 0; i < bl; i++) buf[i] = k[i] ^ 0x36;
    memcpy(buf + bl, msg.s->data, msg.len);
    h(buf, bl + msg.len, d);
    for (size_t i = 0; i < bl; i++) buf[i] = k[i] ^ 0x5c;
    memcpy(buf + bl, d, dl);
    h(buf, bl + dl, d);
    free(buf);
    return hexout(d, dl, raw);
}

/* hash_equals(known, user): comparison time does not depend on where the strings differ */
PHPN_BUILTIN(hash_equals) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_STRING) phpn_throwf(&cls_TypeError, "hash_equals(): Argument #1 ($known_string) must be of type string, %s given", phpn_value_name(ARG(0)));
    if (ARG(1).t != T_STRING) phpn_throwf(&cls_TypeError, "hash_equals(): Argument #2 ($user_string) must be of type string, %s given", phpn_value_name(ARG(1)));
    Value a = ARG(0), b = ARG(1);
    if (a.len != b.len) return phpn_bool(false);
    volatile unsigned char r = 0;
    for (uint32_t i = 0; i < a.len; i++) r |= (unsigned char)(a.s->data[i] ^ b.s->data[i]);
    return phpn_bool(r == 0);
}

#include "third_party/crypt_blowfish.h"

/* crypt(string, salt): bcrypt ($2y$ / $2a$ / $2b$) only — what password_hash() and password_verify() use */
PHPN_BUILTIN(crypt) {
    (void)self_; (void)argc;
    Value pw = S(ARG(0)), salt = S(ARG(1));
    const char *fail = salt.len >= 2 && salt.s->data[0] == '*' && salt.s->data[1] == '0' ? "*1" : "*0";
    if (salt.len < 29 || memchr(pw.s->data, 0, pw.len)) return phpn_str(fail, 2);
    /* NUL-terminated copies (a string value is not always terminated at its length) */
    char out[7 + 22 + 31 + 1 + 1 + 1], st[30], *key = malloc((size_t)pw.len + 1);
    memcpy(key, pw.s->data, pw.len);
    key[pw.len] = 0;
    memcpy(st, salt.s->data, 29);
    st[29] = 0;
    char *r = phpn_crypt_blowfish(key, st, out);
    memset(key, 0, pw.len);
    free(key);
    if (r == NULL || r[0] != '$') return phpn_str(fail, 2);
    return phpn_str(r, strlen(r));
}

PHPN_BUILTIN(uniqid) {
    (void)self_;
    struct timeval tv;
    gettimeofday(&tv, NULL);
    Value pre = HAS(0) ? S(ARG(0)) : phpn_str("", 0);
    char buf[64];
    int n = snprintf(buf, sizeof buf, "%08lx%05lx", (long)tv.tv_sec, (long)tv.tv_usec);
    return phpn_concat(pre, phpn_str(buf, (size_t)n));
}

/* ===================== arrays ===================== */

static bool in_arrays(Value v, int argc, Value *argv, bool by_key, bool want_all) {
    for (int i = 1; i < argc; i++) {
        PArr *a = arr_arg(argv[i], by_key ? "array_diff_key" : "array_diff", i + 1).a;
        bool found = false;
        if (by_key) found = phpn_arr_lookup(a, v) != NULL;
        else {
            Value sv = S(v);
            FOREACH(a, e) { Value se = S(e->val); if (se.len == sv.len && memcmp(se.s->data, sv.s->data, sv.len) == 0) { found = true; break; } }
        }
        if (want_all && !found) return false;
        if (!want_all && found) return true;
    }
    return want_all;
}

static Value diff_impl(int argc, Value *argv, bool by_key, bool intersect) {
    PArr *a = arr_arg(argv[0], intersect ? "array_intersect" : "array_diff", 1).a;
    Value r = phpn_arr(a->count);
    FOREACH(a, e) {
        bool hit = in_arrays(by_key ? e->key : e->val, argc, argv, by_key, intersect);
        if (intersect ? hit : !hit) phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
    }
    return r;
}
PHPN_BUILTIN(array_diff) { (void)self_; return diff_impl(argc, argv, false, false); }
PHPN_BUILTIN(array_diff_key) { (void)self_; return diff_impl(argc, argv, true, false); }
PHPN_BUILTIN(array_intersect) { (void)self_; return diff_impl(argc, argv, false, true); }
PHPN_BUILTIN(array_intersect_key) { (void)self_; return diff_impl(argc, argv, true, true); }

PHPN_BUILTIN(array_pad) {
    (void)self_; (void)argc;
    PArr *a = arr_arg(ARG(0), "array_pad", 1).a;
    int64_t size = phpn_to_int(ARG(1));
    int64_t n = a->count, need = (size < 0 ? -size : size) - n;
    Value r = phpn_arr((uint32_t)(n + (need > 0 ? need : 0)));
    if (size < 0) for (int64_t i = 0; i < need; i++) phpn_arr_push(r.a, phpn_copy(ARG(2)));
    FOREACH(a, e) { if (e->key.t == T_INT) phpn_arr_push(r.a, phpn_copy(phpn_deref(e->val))); else phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val))); }
    if (size > 0) for (int64_t i = 0; i < need; i++) phpn_arr_push(r.a, phpn_copy(ARG(2)));
    return r;
}

PHPN_BUILTIN(array_count_values) {
    (void)self_; (void)argc;
    PArr *a = arr_arg(ARG(0), "array_count_values", 1).a;
    Value r = phpn_arr(a->count);
    FOREACH(a, e) {
        if (e->val.t != T_INT && e->val.t != T_STRING) { phpn_warn("array_count_values(): Can only count string and integer values, entry skipped"); continue; }
        Value *slot = phpn_arr_slot(r.a, phpn_key_norm(e->val));
        *slot = phpn_int(slot->t == T_INT ? slot->i + 1 : 1);
    }
    return r;
}

PHPN_BUILTIN(array_rand) {
    (void)self_;
    PArr *a = arr_arg(ARG(0), "array_rand", 1).a;
    int64_t n = HAS(1) ? phpn_to_int(ARG(1)) : 1;
    if (a->count == 0 || n < 1 || n > a->count) phpn_throwf(&cls_ValueError, "array_rand(): Argument #2 ($num) must be between 1 and the number of elements in argument #1 ($array)");
    Value keys = phpn_arr(a->count);
    FOREACH(a, e) phpn_arr_push(keys.a, e->key);
    if (n == 1) return keys.a->e[random() % keys.a->count].key;
    /* pick n while preserving order */
    Value r = phpn_arr((uint32_t)n);
    int64_t left = n, total = keys.a->count;
    for (int64_t i = 0; i < total && left; i++) {
        if (random() % (total - i) < left) { phpn_arr_push(r.a, keys.a->e[i].val); left--; }
    }
    return r;
}

PHPN_BUILTIN_REF(array_splice) {
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "array_splice(): Argument #1 ($array) must be of type array");
    phpn_sep(ref);
    PArr *a = ref->a;
    int64_t n = a->count, off = phpn_to_int(argv[0]);
    if (off < 0) { off += n; if (off < 0) off = 0; }
    if (off > n) off = n;
    int64_t len = argc > 1 && argv[1].t != T_NULL ? phpn_to_int(argv[1]) : n - off;
    if (len < 0) { len = n - off + len; if (len < 0) len = 0; }
    if (off + len > n) len = n - off;
    Value removed = phpn_arr((uint32_t)(len > 0 ? len : 1));
    PArr *r = phpn_arr_new(a->count);
    int64_t i = 0;
    FOREACH_RAW(a, e) {
        if (i == off && argc > 2) {
            Value rep = argv[2].t == T_OBJECT ? phpn_cast(argv[2], T_ARRAY) : argv[2]; /* (array) $obj */
            if (rep.t == T_ARRAY) { FOREACH(rep.a, re) phpn_arr_push(r, phpn_copy(re->val)); }
            else phpn_arr_push(r, phpn_copy(rep));
        }
        if (i >= off && i < off + len) phpn_arr_push(removed.a, phpn_copy(phpn_deref(e->val)));
        else if (e->key.t == T_INT) phpn_arr_push(r, e->val);
        else phpn_arr_set(r, e->key, e->val);
        i++;
    }
    if (off >= n && argc > 2) {
        Value rep = argv[2].t == T_OBJECT ? phpn_cast(argv[2], T_ARRAY) : argv[2];
        if (rep.t == T_ARRAY) { FOREACH(rep.a, re) phpn_arr_push(r, phpn_copy(re->val)); }
        else phpn_arr_push(r, phpn_copy(rep));
    }
    phpn_arr_took_refs(r, a);
    *ref = phpn_arr_value(r);
    return removed;
}

PHPN_BUILTIN_REF(array_walk) {
    if (ref->t == T_OBJECT) {
        /* an object: its properties, by reference (deprecated in PHP 8.6) */
        phpn_error(8192, "array_walk(): Passing an object for argument #1 $array to array_walk() is deprecated, call get_object_vars() first instead");
        PCallable ocb = phpn_resolve_callable(argv[0]);
        Value obj = *ref;
        PObjRefIter st;
        phpn_obj_ref_begin(obj, NULL, &st);
        Value key;
        Value *slot;
        while ((slot = phpn_obj_ref_next(obj, &st, NULL, &key))) {
            Value args[3] = {phpn_mkref(slot), key, argc > 1 ? argv[1] : PHPN_NULL};
            phpn_invoke(ocb, argc > 1 ? 3 : 2, args);
        }
        return phpn_bool(true);
    }
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "array_walk(): Argument #1 ($array) must be of type array");
    phpn_sep(ref);
    PCallable cb = phpn_resolve_callable(argv[0]);
    PArr *a = ref->a;
    bool byref = argv[0].t == T_CLOSURE || cb.m; /* function (&$v): the element itself (builtins get values) */
    for (uint32_t i = 0; i < a->used; i++) {
        if ((a->e[i].key.t == T_UNDEF)) continue;
        Value args[3] = {byref ? phpn_mkref(a->e[i].val.t == T_REF ? a->e[i].val.p : &a->e[i].val) : phpn_copy(phpn_deref(a->e[i].val)), a->e[i].key, argc > 1 ? argv[1] : PHPN_NULL};
        phpn_invoke(cb, argc > 1 ? 3 : 2, args);
        a = ref->a;
    }
    return phpn_bool(true);
}

/* ===================== math ===================== */

PHPN_BUILTIN(atan) { (void)self_; (void)argc; return phpn_float(atan(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(atan2) { (void)self_; (void)argc; return phpn_float(atan2(phpn_to_float(ARG(0)), phpn_to_float(ARG(1)))); }
PHPN_BUILTIN(asin) { (void)self_; (void)argc; return phpn_float(asin(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(acos) { (void)self_; (void)argc; return phpn_float(acos(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(log10) { (void)self_; (void)argc; return phpn_float(log10(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(log2) { (void)self_; (void)argc; return phpn_float(log2(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(hypot) { (void)self_; (void)argc; return phpn_float(hypot(phpn_to_float(ARG(0)), phpn_to_float(ARG(1)))); }
PHPN_BUILTIN(deg2rad) { (void)self_; (void)argc; return phpn_float(phpn_to_float(ARG(0)) * M_PI / 180.0); }
PHPN_BUILTIN(rad2deg) { (void)self_; (void)argc; return phpn_float(phpn_to_float(ARG(0)) * 180.0 / M_PI); }
void phpn_mt_seed(uint32_t s); /* builtins.c: PHP-compatible MT19937 */
PHPN_BUILTIN(mt_srand) { (void)self_; phpn_mt_seed(HAS(0) ? (uint32_t)phpn_to_int(ARG(0)) : (uint32_t)(time(NULL) ^ ((uint32_t)getpid() << 16))); return PHPN_NULL; }
PHPN_BUILTIN(mt_getrandmax) { (void)self_; (void)argc; (void)argv; return phpn_int(2147483647); }

static Value base_to_str(uint64_t v, int base) {
    char buf[70];
    int i = 69;
    buf[i] = 0;
    do { int d = (int)(v % (uint64_t)base); buf[--i] = (char)(d < 10 ? '0' + d : 'a' + d - 10); v /= (uint64_t)base; } while (v);
    return phpn_str_cstr(buf + i);
}
/* PHP's _php_math_basetozval: surrounding whitespace and a 0x / 0o / 0b prefix are skipped, other invalid
 * characters are ignored with a deprecation */
static Value str_to_base(Value s, int base) {
    s = S(s);
    const char *p = s.s->data, *e = p + s.len;
    while (p < e && isspace((unsigned char)*p)) p++;
    while (p < e && isspace((unsigned char)e[-1])) e--;
    if (e - p >= 2 && p[0] == '0') {
        char x = (char)tolower((unsigned char)p[1]);
        if ((base == 16 && x == 'x') || (base == 8 && x == 'o') || (base == 2 && x == 'b')) p += 2;
    }
    double acc = 0;
    int64_t iacc = 0;
    bool overflow = false;
    int invalid = 0;
    for (; p < e; p++) {
        int c = tolower((unsigned char)*p), d;
        if (c >= '0' && c <= '9') d = c - '0';
        else if (c >= 'a' && c <= 'z') d = c - 'a' + 10;
        else { invalid++; continue; }
        if (d >= base) { invalid++; continue; }
        if (!overflow) {
            int64_t t;
            if (__builtin_mul_overflow(iacc, base, &t) || __builtin_add_overflow(t, d, &t)) {
                overflow = true;
                acc = (double)iacc;
                phpn_error(8, "Input number is larger than PHP_INT_MAX, precision has been lost in conversion");
            } else {
                iacc = t;
                continue;
            }
        }
        acc = acc * base + d;
    }
    if (invalid) phpn_error(8192, "Invalid characters passed for attempted conversion, these have been ignored");
    return overflow ? phpn_float(acc) : phpn_int(iacc);
}
PHPN_BUILTIN(bindec) { (void)self_; (void)argc; return str_to_base(ARG(0), 2); }
PHPN_BUILTIN(hexdec) { (void)self_; (void)argc; return str_to_base(ARG(0), 16); }
PHPN_BUILTIN(octdec) { (void)self_; (void)argc; return str_to_base(ARG(0), 8); }
PHPN_BUILTIN(decbin) { (void)self_; (void)argc; return base_to_str((uint64_t)phpn_to_int(ARG(0)), 2); }
PHPN_BUILTIN(dechex) { (void)self_; (void)argc; return base_to_str((uint64_t)phpn_to_int(ARG(0)), 16); }
PHPN_BUILTIN(decoct) { (void)self_; (void)argc; return base_to_str((uint64_t)phpn_to_int(ARG(0)), 8); }
PHPN_BUILTIN(base_convert) {
    (void)self_; (void)argc;
    Value v = str_to_base(ARG(0), (int)phpn_to_int(ARG(1)));
    return base_to_str(v.t == T_INT ? (uint64_t)v.i : (uint64_t)v.f, (int)phpn_to_int(ARG(2)));
}

/* JSON: runtime/json.c */

static void utf8_put(Value *out, uint32_t cp) {
    char b[4];
    int n;
    if (cp < 0x80) { b[0] = (char)cp; n = 1; }
    else if (cp < 0x800) { b[0] = (char)(0xC0 | cp >> 6); b[1] = (char)(0x80 | (cp & 63)); n = 2; }
    else if (cp < 0x10000) { b[0] = (char)(0xE0 | cp >> 12); b[1] = (char)(0x80 | (cp >> 6 & 63)); b[2] = (char)(0x80 | (cp & 63)); n = 3; }
    else { b[0] = (char)(0xF0 | cp >> 18); b[1] = (char)(0x80 | (cp >> 12 & 63)); b[2] = (char)(0x80 | (cp >> 6 & 63)); b[3] = (char)(0x80 | (cp & 63)); n = 4; }
    phpn_str_append_own(out, b, (size_t)n);
}

/* ===================== date and time: runtime/datetime.c ===================== */

PHPN_BUILTIN(checkdate) {
    (void)self_; (void)argc;
    int64_t m = phpn_to_int(ARG(0)), d = phpn_to_int(ARG(1)), y = phpn_to_int(ARG(2));
    static const int md[] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
    if (m < 1 || m > 12 || d < 1 || y < 1) return phpn_bool(false);
    int max = md[m - 1] + (m == 2 && ((y % 4 == 0 && y % 100) || y % 400 == 0));
    return phpn_bool(d <= max);
}

/* ===================== UTF-8 (mb_*) ===================== */

static int utf8_decode(const unsigned char *s, size_t n, size_t *i, uint32_t *cp) {
    unsigned char c = s[*i];
    int len = c < 0x80 ? 1 : (c >> 5) == 6 ? 2 : (c >> 4) == 14 ? 3 : (c >> 3) == 30 ? 4 : 1;
    if (*i + (size_t)len > n) len = 1;
    uint32_t v = len == 1 ? c : len == 2 ? (c & 31) : len == 3 ? (c & 15) : (c & 7);
    for (int k = 1; k < len; k++) {
        if ((s[*i + k] & 0xC0) != 0x80) { len = 1; v = c; break; }
        v = v << 6 | (s[*i + k] & 63);
    }
    *cp = v;
    *i += (size_t)len;
    return len;
}

/* starting byte positions by code point */
static size_t *char_offsets(Value s, size_t *count) {
    size_t *offs = phpn_alloc_atomic(sizeof(size_t) * (s.len + 1));
    size_t i = 0, n = 0;
    uint32_t cp;
    while (i < s.len) { offs[n++] = i; utf8_decode((const unsigned char *)s.s->data, s.len, &i, &cp); }
    offs[n] = s.len;
    *count = n;
    return offs;
}

PHPN_BUILTIN(mb_strlen) { (void)self_; (void)argc; size_t n; char_offsets(S(ARG(0)), &n); return phpn_int((int64_t)n); }

PHPN_BUILTIN(mb_substr) {
    (void)self_;
    Value s = S(ARG(0));
    size_t n;
    size_t *o = char_offsets(s, &n);
    int64_t len = (int64_t)n, start = phpn_to_int(ARG(1));
    if (start < 0) { start += len; if (start < 0) start = 0; }
    if (start > len) return phpn_str("", 0);
    int64_t cnt = len - start;
    if (HAS(2)) { int64_t l = phpn_to_int(ARG(2)); if (l < 0) { cnt = len - start + l; if (cnt < 0) cnt = 0; } else if (l < cnt) cnt = l; }
    return phpn_str(s.s->data + o[start], o[start + cnt] - o[start]);
}

PHPN_BUILTIN(mb_str_split) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t k = HAS(1) ? phpn_to_int(ARG(1)) : 1;
    if (k < 1) phpn_throwf(&cls_ValueError, "mb_str_split(): Argument #2 ($length) must be greater than 0");
    size_t n;
    size_t *o = char_offsets(s, &n);
    Value r = phpn_arr((uint32_t)n);
    for (size_t i = 0; i < n; i += (size_t)k) {
        size_t e = i + (size_t)k < n ? i + (size_t)k : n;
        phpn_arr_push(r.a, phpn_str(s.s->data + o[i], o[e] - o[i]));
    }
    return r;
}

/* Unicode upper/lower case table (Latin-1, Latin Extended-A, Greek, Cyrillic — including Uzbek letters).
 * Does not depend on the platform's towupper (no ICU in the Android static binary). */
static uint32_t case_map(uint32_t c, bool upper) {
    if (c < 0x80) return upper ? (uint32_t)toupper((int)c) : (uint32_t)tolower((int)c);
    if (c >= 0xC0 && c <= 0xDE && c != 0xD7) return upper ? c : c + 0x20;
    if (c >= 0xE0 && c <= 0xFE && c != 0xF7) return upper ? c - 0x20 : c;
    if (c == 0xFF) return upper ? 0x178 : c;
    if (c == 0x178) return upper ? c : 0xFF;
    if ((c >= 0x100 && c <= 0x12F) || (c >= 0x132 && c <= 0x137) || (c >= 0x14A && c <= 0x177))
        return upper ? (c & ~1u) : (c | 1u);
    if ((c >= 0x139 && c <= 0x148) || (c >= 0x179 && c <= 0x17E))
        return upper ? ((c & 1u) ? c : c - 1) : ((c & 1u) ? c + 1 : c);
    if ((c >= 0x391 && c <= 0x3A1) || (c >= 0x3A3 && c <= 0x3AB)) return upper ? c : c + 0x20;
    if ((c >= 0x3B1 && c <= 0x3C1) || (c >= 0x3C3 && c <= 0x3CB)) return upper ? c - 0x20 : c;
    if (c == 0x3C2) return upper ? 0x3A3 : c;
    if (c >= 0x400 && c <= 0x40F) return upper ? c : c + 0x50;
    if (c >= 0x450 && c <= 0x45F) return upper ? c - 0x50 : c;
    if (c >= 0x410 && c <= 0x42F) return upper ? c : c + 0x20;
    if (c >= 0x430 && c <= 0x44F) return upper ? c - 0x20 : c;
    if ((c >= 0x460 && c <= 0x481) || (c >= 0x48A && c <= 0x4BF) || (c >= 0x4D0 && c <= 0x52F))
        return upper ? (c & ~1u) : (c | 1u);
    if (c >= 0x4C1 && c <= 0x4CE) return upper ? ((c & 1u) ? c : c - 1) : ((c & 1u) ? c + 1 : c);
    return upper ? (uint32_t)towupper((wint_t)c) : (uint32_t)towlower((wint_t)c);
}

static Value mb_case(Value s, int mode) {
    s = S(s);
    Value out = phpn_str("", 0);
    size_t i = 0;
    uint32_t cp;
    bool word_start = true;
    while (i < s.len) {
        utf8_decode((const unsigned char *)s.s->data, s.len, &i, &cp);
        uint32_t r = cp;
        if (mode == 0) r = case_map(cp, true);
        else if (mode == 1) r = case_map(cp, false);
        else r = case_map(cp, word_start);
        word_start = iswspace((wint_t)cp) || cp == '-';
        utf8_put(&out, r);
    }
    return out;
}
PHPN_BUILTIN(mb_strtoupper) { (void)self_; (void)argc; return mb_case(ARG(0), 0); }
PHPN_BUILTIN(mb_strtolower) { (void)self_; (void)argc; return mb_case(ARG(0), 1); }
PHPN_BUILTIN(mb_convert_case) { (void)self_; (void)argc; return mb_case(ARG(0), (int)phpn_to_int(ARG(1))); }

PHPN_BUILTIN(mb_strpos) {
    (void)self_;
    Value h = S(ARG(0)), n = S(ARG(1));
    size_t cnt;
    size_t *o = char_offsets(h, &cnt);
    int64_t off = HAS(2) ? phpn_to_int(ARG(2)) : 0;
    if (off < 0) off += (int64_t)cnt;
    if (off < 0 || off > (int64_t)cnt) phpn_throwf(&cls_ValueError, "mb_strpos(): Argument #3 ($offset) must be contained in argument #1 ($haystack)");
    int64_t p = find_bytes(h.s->data, h.len, n.s->data, n.len, o[off], false);
    if (p < 0) return FALSE_V;
    for (size_t i = 0; i <= cnt; i++) if ((int64_t)o[i] == p) return phpn_int((int64_t)i);
    return FALSE_V;
}

PHPN_BUILTIN(mb_substr_count) {
    (void)self_; (void)argc;
    return phpn_b_substr_count(NULL, 2, argv);
}

PHPN_BUILTIN(mb_str_pad) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t len = phpn_to_int(ARG(1));
    Value pad = HAS(2) ? S(ARG(2)) : phpn_str(" ", 1);
    int64_t type = HAS(3) ? phpn_to_int(ARG(3)) : 1;
    size_t sn, pn;
    char_offsets(s, &sn);
    size_t *po = char_offsets(pad, &pn);
    if ((int64_t)sn >= len || pn == 0) return s;
    int64_t total = len - (int64_t)sn, left = type == 0 ? total : type == 2 ? total / 2 : 0, right = total - left;
    Value out = phpn_str("", 0);
    for (int64_t i = 0; i < left; i++) { size_t k = (size_t)i % pn; phpn_concat_assign(&out, phpn_str(pad.s->data + po[k], po[k + 1] - po[k])); }
    phpn_concat_assign(&out, s);
    for (int64_t i = 0; i < right; i++) { size_t k = (size_t)i % pn; phpn_concat_assign(&out, phpn_str(pad.s->data + po[k], po[k + 1] - po[k])); }
    return out;
}

PHPN_BUILTIN(mb_internal_encoding) { (void)self_; return argc > 0 ? phpn_bool(true) : phpn_str("UTF-8", 5); }

PHPN_BUILTIN(mb_strrev) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    size_t n;
    size_t *o = char_offsets(s, &n);
    Value out = phpn_str("", 0);
    for (size_t i = n; i > 0; i--) phpn_concat_assign(&out, phpn_str(s.s->data + o[i - 1], o[i] - o[i - 1]));
    return out;
}

/* setlocale(): PHP's LC_* constants are glibc's numbers (src/Compiler/Builtins.php); mapped to the C library's.
 * The C library's LC_NUMERIC stays "C" (phpn formats numbers with the C library, PHP with its own locale-independent
 * code), the name set for it is remembered and reported. */
static char *php_lc_numeric;
static int lc_native(int64_t c) {
    switch (c) {
    case 0: return LC_CTYPE; case 1: return LC_NUMERIC; case 2: return LC_TIME; case 3: return LC_COLLATE;
    case 4: return LC_MONETARY;
#ifdef LC_MESSAGES
    case 5: return LC_MESSAGES;
#endif
    case 6: return LC_ALL;
    default: return -1;
    }
}
static const char *try_locale(int cat, Value v) {
    v = phpn_deref(v);
    Value s = S(v);
    char *name = cstr(s);
    if (s.len >= 255) phpn_throwf(&cls_ValueError, "setlocale(): Argument #2 ($locales) must be less than 255 characters");
    if (strcmp(name, "0") == 0) {
        if (cat == LC_NUMERIC && php_lc_numeric) return php_lc_numeric;
        return setlocale(cat, NULL);
    }
#ifdef __EMSCRIPTEN__
    /* emscripten's libc accepts any name; it has only the C locales, as a system without other locales installed */
    if (*name && strcmp(name, "C") && strcmp(name, "POSIX") && strcmp(name, "C.UTF-8") && strcmp(name, "C.utf8")) return NULL;
#endif
    const char *r = setlocale(cat, name);
    if (r && (cat == LC_NUMERIC || cat == LC_ALL)) {
        const char *num = cat == LC_NUMERIC ? r : setlocale(LC_NUMERIC, NULL);
        free(php_lc_numeric);
        php_lc_numeric = num ? strdup(num) : NULL;
        if (cat == LC_NUMERIC) {
            static char keep[256];
            snprintf(keep, sizeof keep, "%s", r);
            r = keep;
        }
        setlocale(LC_NUMERIC, "C");
    }
    return r;
}
PHPN_BUILTIN(setlocale) {
    (void)self_;
    int cat = lc_native(phpn_to_int(ARG(0)));
    Value l = phpn_deref(ARG(1));
    if (l.t == T_ARRAY && argc > 2)
        phpn_throwf(&cls_ArgumentCountError, "setlocale() expects exactly 2 arguments when argument #2 ($locales) is an array, %d given", argc);
    for (int i = 1; i < argc; i++) {
        Value v = phpn_deref(ARG(i));
        if (v.t == T_ARRAY) {
            FOREACH(v.a, e) {
                if (cat < 0) return FALSE_V;
                const char *r = try_locale(cat, e->val);
                if (r) return phpn_str_cstr(r);
            }
            continue;
        }
        if (cat < 0) return FALSE_V;
        const char *r = try_locale(cat, v);
        if (r) return phpn_str_cstr(r);
    }
    return FALSE_V;
}
PHPN_BUILTIN(localeconv) {
    (void)self_; (void)argc; (void)argv;
    if (php_lc_numeric) setlocale(LC_NUMERIC, php_lc_numeric);
    struct lconv *lc = localeconv();
    Value r = phpn_arr(18);
#define LS(k, v) phpn_arr_set(r.a, phpn_str_cstr(k), phpn_str_cstr((v) ? (v) : ""))
#define LI(k, v) phpn_arr_set(r.a, phpn_str_cstr(k), phpn_int((v) == CHAR_MAX ? 127 : (int64_t)(v)))
    LS("decimal_point", lc->decimal_point); LS("thousands_sep", lc->thousands_sep);
    LS("int_curr_symbol", lc->int_curr_symbol); LS("currency_symbol", lc->currency_symbol);
    LS("mon_decimal_point", lc->mon_decimal_point); LS("mon_thousands_sep", lc->mon_thousands_sep);
    LS("positive_sign", lc->positive_sign); LS("negative_sign", lc->negative_sign);
    LI("int_frac_digits", lc->int_frac_digits); LI("frac_digits", lc->frac_digits);
    LI("p_cs_precedes", lc->p_cs_precedes); LI("p_sep_by_space", lc->p_sep_by_space);
    LI("n_cs_precedes", lc->n_cs_precedes); LI("n_sep_by_space", lc->n_sep_by_space);
    LI("p_sign_posn", lc->p_sign_posn); LI("n_sign_posn", lc->n_sign_posn);
    Value g = phpn_arr(4), mg = phpn_arr(4);
    for (const char *p = lc->grouping; p && *p && *p != CHAR_MAX; p++) phpn_arr_push(g.a, phpn_int(*p));
    for (const char *p = lc->mon_grouping; p && *p && *p != CHAR_MAX; p++) phpn_arr_push(mg.a, phpn_int(*p));
    phpn_arr_set(r.a, phpn_str_cstr("grouping"), g);
    phpn_arr_set(r.a, phpn_str_cstr("mon_grouping"), mg);
    setlocale(LC_NUMERIC, "C");
#undef LS
#undef LI
    return r;
}

/* called at runtime startup */
void phpn_stdlib_init(void) {
    if (!setlocale(LC_CTYPE, "C.UTF-8")) setlocale(LC_CTYPE, "en_US.UTF-8");
}

/* ===================== HTML entities (flags as in PHP) =====================
 * ENT_COMPAT 2 / ENT_QUOTES 3 / ENT_NOQUOTES 0, ENT_IGNORE 4, ENT_SUBSTITUTE 8, ENT_DISALLOWED 128,
 * document type: ENT_HTML401 0, ENT_XML1 16, ENT_XHTML 32, ENT_HTML5 48. UTF-8 only. */

#include "html_entities.h"

enum { DOC_HTML401 = 0, DOC_XML1 = 16, DOC_XHTML = 32, DOC_HTML5 = 48 };
#define ENT_FLAG_IGNORE 4
#define ENT_FLAG_SUBSTITUTE 8
#define ENT_FLAG_DISALLOWED 128
#define ENT_DEFAULT_FLAGS (3 | ENT_FLAG_SUBSTITUTE)

/* strict UTF-8 decoding as PHP's get_next_char(): returns false on an invalid sequence, *adv = bytes to skip */
static bool html_next_char(const unsigned char *s, size_t n, size_t pos, uint32_t *cp, size_t *adv) {
#define LEAD(c) ((c) < 0x80 || ((c) >= 0xC2 && (c) <= 0xF4))
#define TRAIL(c) ((c) >= 0x80 && (c) <= 0xBF)
    unsigned char c = s[pos];
    size_t avail = n - pos;
    if (c < 0x80) { *cp = c; *adv = 1; return true; }
    if (c < 0xC2) { *adv = 1; return false; }
    if (c < 0xE0) {
        if (avail < 2) { *adv = 1; return false; }
        if (!TRAIL(s[pos + 1])) { *adv = LEAD(s[pos + 1]) ? 1 : 2; return false; }
        *cp = ((uint32_t)(c & 0x1F) << 6) | (s[pos + 1] & 0x3F); *adv = 2; return true;
    }
    if (c < 0xF0) {
        if (avail < 3 || !TRAIL(s[pos + 1]) || !TRAIL(s[pos + 2])) {
            if (avail < 2 || LEAD(s[pos + 1])) *adv = 1;
            else if (avail < 3 || LEAD(s[pos + 2])) *adv = 2;
            else *adv = 3;
            return false;
        }
        *cp = ((uint32_t)(c & 0x0F) << 12) | ((uint32_t)(s[pos + 1] & 0x3F) << 6) | (s[pos + 2] & 0x3F);
        *adv = 3;
        return !(*cp < 0x800 || (*cp >= 0xD800 && *cp <= 0xDFFF));
    }
    if (c < 0xF5) {
        if (avail < 4 || !TRAIL(s[pos + 1]) || !TRAIL(s[pos + 2]) || !TRAIL(s[pos + 3])) {
            if (avail < 2 || LEAD(s[pos + 1])) *adv = 1;
            else if (avail < 3 || LEAD(s[pos + 2])) *adv = 2;
            else if (avail < 4 || LEAD(s[pos + 3])) *adv = 3;
            else *adv = 4;
            return false;
        }
        *cp = ((uint32_t)(c & 0x07) << 18) | ((uint32_t)(s[pos + 1] & 0x3F) << 12) | ((uint32_t)(s[pos + 2] & 0x3F) << 6) | (s[pos + 3] & 0x3F);
        *adv = 4;
        return !(*cp < 0x10000 || *cp > 0x10FFFF);
    }
    *adv = 1;
    return false;
#undef LEAD
#undef TRAIL
}

static bool cp_allowed(uint32_t c, int doc) {
    switch (doc) {
    case DOC_HTML401:
        return (c >= 0x20 && c <= 0x7E) || c == 0x0A || c == 0x09 || c == 0x0D || (c >= 0xA0 && c <= 0x10FFFF);
    case DOC_HTML5:
        return (c >= 0x20 && c <= 0x7E) || (c >= 0x09 && c <= 0x0D && c != 0x0B) || (c >= 0xA0 && c <= 0xD7FF)
            || (c >= 0xE000 && c <= 0x10FFFF && (c & 0xFFFF) < 0xFFFE && (c < 0xFDD0 || c > 0xFDEF));
    default: /* XHTML, XML1 */
        return (c >= 0x20 && c <= 0xD7FF) || c == 0x0A || c == 0x09 || c == 0x0D || (c >= 0xE000 && c <= 0x10FFFF && c != 0xFFFE && c != 0xFFFF);
    }
}

static const PEntDec *ent_find(const PEntDec *t, size_t n, const char *name, size_t len) {
    size_t lo = 0, hi = n;
    while (lo < hi) {
        size_t mid = (lo + hi) / 2;
        int r = strncmp(t[mid].name, name, len);
        if (r == 0 && t[mid].name[len] != 0) r = 1;
        if (r == 0) return &t[mid];
        if (r < 0) lo = mid + 1; else hi = mid;
    }
    return NULL;
}

/* a named entity of this document type: decoded code points (cp2 == 0: one code point) */
static bool ent_named(int doc, const char *name, size_t len, uint32_t *cp1, uint32_t *cp2) {
    *cp2 = 0;
    if (doc == DOC_XML1 || (doc == DOC_XHTML && len == 4 && memcmp(name, "apos", 4) == 0)) {
        static const struct { const char *n; uint32_t c; } basic[] = {{"amp", '&'}, {"lt", '<'}, {"gt", '>'}, {"quot", '"'}, {"apos", '\''}};
        for (size_t i = 0; i < 5; i++)
            if (strlen(basic[i].n) == len && memcmp(basic[i].n, name, len) == 0) { *cp1 = basic[i].c; return true; }
        return false;
    }
    const PEntDec *e = doc == DOC_HTML5 ? ent_find(ent_dec_5, sizeof ent_dec_5 / sizeof *ent_dec_5, name, len)
                                        : ent_find(ent_dec_401, sizeof ent_dec_401 / sizeof *ent_dec_401, name, len);
    if (!e) return false;
    *cp1 = e->cp1;
    *cp2 = e->cp2;
    return true;
}

/* "&#123;" / "&#x1F;" at s[i] (after '&'): code point and the position after ';' */
static bool ent_numeric(const char *s, size_t n, size_t i, uint32_t *cp, size_t *end) {
    if (i >= n || s[i] != '#') return false;
    i++;
    bool hex = i < n && (s[i] == 'x' || s[i] == 'X');
    if (hex) i++;
    size_t st = i;
    uint64_t v = 0;
    while (i < n && (hex ? isxdigit((unsigned char)s[i]) : isdigit((unsigned char)s[i]))) {
        int d = isdigit((unsigned char)s[i]) ? s[i] - '0' : (tolower((unsigned char)s[i]) - 'a' + 10);
        v = v * (hex ? 16 : 10) + (uint64_t)d;
        if (v > 0x10FFFF) v = 0x110000;
        i++;
    }
    if (i == st || i >= n || s[i] != ';' || v > 0x10FFFF) return false;
    *cp = (uint32_t)v;
    *end = i + 1;
    return true;
}

/* "&name;" at s[i] (after '&'): name bounds and the position after ';' */
static bool ent_name_span(const char *s, size_t n, size_t i, size_t *len, size_t *end) {
    size_t st = i;
    while (i < n && isalnum((unsigned char)s[i])) i++;
    if (i == st || i >= n || s[i] != ';') return false;
    *len = i - st;
    *end = i + 1;
    return true;
}

static const PEntEnc *ent_enc_find(const PEntEnc *t, size_t n, uint32_t cp1, uint32_t cp2) {
    size_t lo = 0, hi = n;
    while (lo < hi) {
        size_t mid = (lo + hi) / 2;
        if (t[mid].cp1 < cp1 || (t[mid].cp1 == cp1 && t[mid].cp2 < cp2)) lo = mid + 1; else hi = mid;
    }
    return lo < n && t[lo].cp1 == cp1 && t[lo].cp2 == cp2 ? &t[lo] : NULL;
}

static Value html_escape(Value sv, int64_t flags, bool double_encode, bool all, const char *fn) {
    sv = S(sv);
    const char *s = sv.s->data;
    const unsigned char *u = (const unsigned char *)s;
    size_t n = sv.len;
    int doc = (int)(flags & 48);
    Value out = phpn_str("", 0);
    size_t i = 0;
    (void)fn;
    /* htmlspecialchars: runs of ASCII bytes other than & < > " ' are copied unchanged, at once (a string without
     * any of them is returned as it is) */
    bool runs = !all && !(flags & ENT_FLAG_DISALLOWED);
    while (i < n) {
        if (runs) {
            size_t j = i;
            while (j < n && u[j] < 0x80 && u[j] != '&' && u[j] != '<' && u[j] != '>' && u[j] != '"' && u[j] != '\'') j++;
            if (j == n && i == 0) return sv;
            if (j > i) {
                phpn_str_append_own(&out, s + i, j - i);
                i = j;
                continue;
            }
        }
        uint32_t cp;
        size_t adv;
        bool ok = html_next_char(u, n, i, &cp, &adv);
        if (!ok) {
            if (flags & ENT_FLAG_IGNORE) { i += adv; continue; }
            if (flags & ENT_FLAG_SUBSTITUTE) { phpn_str_append_own(&out, "\xEF\xBF\xBD", 3); i += adv; continue; }
            return phpn_str("", 0);
        }
        size_t at = i;
        i += adv;
        if ((flags & ENT_FLAG_DISALLOWED) && !cp_allowed(cp, doc)) { phpn_str_append_own(&out, "\xEF\xBF\xBD", 3); continue; }
        switch (cp) {
        case '&': {
            if (!double_encode) {
                uint32_t c1, c2;
                size_t len, end;
                if (ent_numeric(s, n, i, &c1, &end)) { /* any code point up to U+10FFFF counts (as PHP) */
                    phpn_str_append_own(&out, s + at, end - at); i = end; continue;
                }
                if (ent_name_span(s, n, i, &len, &end) && ent_named(doc, s + i, len, &c1, &c2)) {
                    phpn_str_append_own(&out, s + at, end - at); i = end; continue;
                }
            }
            phpn_str_append_own(&out, "&amp;", 5);
            continue;
        }
        case '<': phpn_str_append_own(&out, "&lt;", 4); continue;
        case '>': phpn_str_append_own(&out, "&gt;", 4); continue;
        case '"':
            if (flags & 2) { phpn_str_append_own(&out, "&quot;", 6); continue; }
            break;
        case '\'':
            if ((flags & 3) == 3) {
                if (doc == DOC_HTML401 || (all && doc == DOC_XHTML)) phpn_str_append_own(&out, "&#039;", 6); /* XHTML entities: the HTML 4 table */
                else phpn_str_append_own(&out, "&apos;", 6);
                continue;
            }
            break;
        default:
            if (all && doc != DOC_XML1) {
                const PEntEnc *t = doc == DOC_HTML5 ? ent_enc_5 : ent_enc_401;
                size_t tn = doc == DOC_HTML5 ? sizeof ent_enc_5 / sizeof *ent_enc_5 : sizeof ent_enc_401 / sizeof *ent_enc_401;
                const PEntEnc *e = NULL;
                if (i < n) { /* two-code-point entity (HTML5) */
                    uint32_t cp2;
                    size_t adv2;
                    if (html_next_char(u, n, i, &cp2, &adv2) && (e = ent_enc_find(t, tn, cp, cp2)) != NULL) i += adv2;
                }
                if (!e) e = ent_enc_find(t, tn, cp, 0);
                if (e) {
                    phpn_str_append_own(&out, "&", 1);
                    phpn_str_append_own(&out, e->name, strlen(e->name));
                    phpn_str_append_own(&out, ";", 1);
                    continue;
                }
            }
        }
        phpn_str_append_own(&out, s + at, adv);
    }
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(htmlspecialchars) {
    (void)self_;
    return html_escape(ARG(0), HAS(1) ? phpn_to_int(ARG(1)) : ENT_DEFAULT_FLAGS, !(argc > 3) || phpn_truthy(ARG(3)), false, "htmlspecialchars");
}

PHPN_BUILTIN(htmlentities) {
    (void)self_;
    return html_escape(ARG(0), HAS(1) ? phpn_to_int(ARG(1)) : ENT_DEFAULT_FLAGS, !(argc > 3) || phpn_truthy(ARG(3)), true, "htmlentities");
}

/* get_html_translation_table($table = HTML_SPECIALCHARS, $flags = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401):
 * character => entity in code point order, as ext/standard/html.c (UTF-8) */
PHPN_BUILTIN(get_html_translation_table) {
    (void)self_;
    bool all = HAS(0) && phpn_to_int(ARG(0)) != 0;
    int64_t flags = HAS(1) ? phpn_to_int(ARG(1)) : ENT_DEFAULT_FLAGS;
    int doc = (int)(flags & 48);
    if (doc == DOC_XML1) all = false;
    const char *apos = doc == DOC_HTML401 || (all && doc == DOC_XHTML) ? "&#039;" : "&apos;";
    struct { uint32_t cp; const char *ent; } sp[] = {{'"', "&quot;"}, {'&', "&amp;"}, {'\'', apos}, {'<', "&lt;"}, {'>', "&gt;"}};
    const PEntEnc *t = NULL;
    size_t tn = 0;
    if (all) {
        if (doc == DOC_HTML5) { t = ent_enc_5; tn = sizeof ent_enc_5 / sizeof *ent_enc_5; }
        else { t = ent_enc_401; tn = sizeof ent_enc_401 / sizeof *ent_enc_401; }
    }
    Value r = phpn_arr(all ? (uint32_t)tn + 5 : 5);
    size_t i = 0, j = 0;
    while (i < 5 || j < tn) {
        if (i < 5 && (j >= tn || sp[i].cp <= t[j].cp1)) {
            uint32_t c = sp[i].cp;
            const char *e = sp[i].ent;
            i++;
            if ((c == '\'' && !(flags & 1)) || (c == '"' && !(flags & 2))) continue;
            char k = (char)c;
            phpn_arr_set(r.a, phpn_str(&k, 1), phpn_str_cstr(e));
            continue;
        }
        Value key = phpn_str("", 0);
        utf8_put(&key, t[j].cp1);
        if (t[j].cp2) utf8_put(&key, t[j].cp2);
        Value ent = phpn_str("&", 1);
        phpn_concat_assign(&ent, phpn_str_cstr(t[j].name));
        phpn_concat_assign(&ent, phpn_str(";", 1));
        phpn_arr_set(r.a, phpn_str_own_finish(key), ent);
        j++;
    }
    return r;
}

static Value html_unescape(Value sv, int64_t flags, bool all) {
    sv = S(sv);
    const char *s = sv.s->data;
    size_t n = sv.len;
    int doc = (int)(flags & 48);
    if (!memchr(s, '&', n)) return sv;
    Value out = phpn_str("", 0);
    size_t i = 0;
    while (i < n) {
        const char *amp = memchr(s + i, '&', n - i);
        if (!amp) { phpn_str_append_own(&out, s + i, n - i); break; }
        size_t a = (size_t)(amp - s);
        phpn_str_append_own(&out, s + i, a - i);
        i = a + 1;
        uint32_t c1 = 0, c2 = 0;
        size_t end = 0, len;
        bool ok = false;
        if (ent_numeric(s, n, i, &c1, &end)) {
            ok = (all || (c1 == '&' || c1 == '<' || c1 == '>' || c1 == '"' || c1 == '\''))
                && cp_allowed(c1, doc) && !(c1 >= 0xD800 && c1 <= 0xDFFF) && !(doc == DOC_HTML5 && c1 == 0x0D);
        } else if (ent_name_span(s, n, i, &len, &end)) {
            if (all) ok = ent_named(doc, s + i, len, &c1, &c2);
            else {
                static const struct { const char *n; uint32_t c; } sp[] = {{"amp", '&'}, {"lt", '<'}, {"gt", '>'}, {"quot", '"'}, {"apos", '\''}};
                for (size_t k = 0; k < 5; k++)
                    if (strlen(sp[k].n) == len && memcmp(sp[k].n, s + i, len) == 0 && (k < 4 || doc != DOC_HTML401)) { c1 = sp[k].c; ok = true; }
            }
        }
        if (ok && ((c1 == '\'' && !(flags & 1)) || (c1 == '"' && !(flags & 2)))) ok = false;
        if (!ok) { phpn_str_append_own(&out, "&", 1); continue; }
        utf8_put(&out, c1);
        if (c2) utf8_put(&out, c2);
        i = end;
    }
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(html_entity_decode) { (void)self_; return html_unescape(ARG(0), HAS(1) ? phpn_to_int(ARG(1)) : ENT_DEFAULT_FLAGS, true); }
PHPN_BUILTIN(htmlspecialchars_decode) { (void)self_; return html_unescape(ARG(0), HAS(1) ? phpn_to_int(ARG(1)) : ENT_DEFAULT_FLAGS, false); }

/* ===================== more string functions ===================== */

/* clamp PHP-style (offset, length) to [0, n]: false when the offset is out of range */
static bool span_args(size_t n, int argc, Value *argv, int oi, size_t *st, size_t *len) {
    int64_t off = argc > oi ? phpn_to_int(argv[oi]) : 0;
    if (off < 0) { off += (int64_t)n; if (off < 0) off = 0; }
    if (off > (int64_t)n) return false;
    int64_t l = (int64_t)n - off;
    if (argc > oi + 1 && argv[oi + 1].t != T_NULL) {
        int64_t x = phpn_to_int(argv[oi + 1]);
        if (x < 0) { l += x; if (l < 0) l = 0; } else if (x < l) l = x;
    }
    *st = (size_t)off;
    *len = (size_t)l;
    return true;
}

static Value span_impl(int argc, Value *argv, bool accept) {
    Value s = S(ARG(0)), m = S(ARG(1));
    size_t st, len;
    if (!span_args(s.len, argc, argv, 2, &st, &len)) return phpn_int(0);
    bool set[256] = {false};
    for (uint32_t i = 0; i < m.len; i++) set[(unsigned char)m.s->data[i]] = true;
    size_t k = 0;
    while (k < len && set[(unsigned char)s.s->data[st + k]] == accept) k++;
    return phpn_int((int64_t)k);
}
PHPN_BUILTIN(strspn) { (void)self_; return span_impl(argc, argv, true); }
PHPN_BUILTIN(strcspn) { (void)self_; return span_impl(argc, argv, false); }

PHPN_BUILTIN(strpbrk) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), m = S(ARG(1));
    for (uint32_t i = 0; i < s.len; i++)
        if (memchr(m.s->data, s.s->data[i], m.len)) return phpn_str(s.s->data + i, s.len - i);
    return FALSE_V;
}

static Value rpos_impl(int argc, Value *argv, bool ci, const char *fn) {
    Value h = S(ARG(0)), nd = S(ARG(1));
    int64_t off = argc > 2 ? phpn_to_int(ARG(2)) : 0, hn = h.len, nn = nd.len;
    if (off > hn || off < -hn) phpn_throwf(&cls_ValueError, "%s(): Argument #3 ($offset) must be contained in argument #1 ($haystack)", fn);
    int64_t from = 0, to = hn - nn; /* candidate start positions (as PHP's strrpos) */
    if (off >= 0) from = off;
    else if (-off >= nn) to = hn + off;
    for (int64_t p = to; p >= from; p--) {
        bool eq = ci ? strncasecmp(h.s->data + p, nd.s->data, (size_t)nn) == 0 : memcmp(h.s->data + p, nd.s->data, (size_t)nn) == 0;
        if (eq) return phpn_int(p);
    }
    return FALSE_V;
}
PHPN_BUILTIN(strripos) { (void)self_; return rpos_impl(argc, argv, true, "strripos"); }
PHPN_BUILTIN(strrpos_off) { (void)self_; return rpos_impl(argc, argv, false, "strrpos"); }

static Value substr_replace_one(Value s, Value rep, int64_t start, bool has_len, int64_t l) {
    s = S(s); rep = S(rep);
    int64_t n = s.len;
    if (start < 0) { start += n; if (start < 0) start = 0; } else if (start > n) start = n;
    int64_t len = has_len ? l : n;
    if (len < 0) { len = n - start + len; if (len < 0) len = 0; }
    if (len > n - start) len = n - start;
    Value out = phpn_str("", 0);
    phpn_str_append_own(&out, s.s->data, (size_t)start);
    phpn_str_append_own(&out, rep.s->data, rep.len);
    phpn_str_append_own(&out, s.s->data + start + len, (size_t)(n - start - len));
    return phpn_str_own_finish(out);
}

/* substr_replace(string|array $string, string|array $replace, array|int $offset, array|int|null $length = null) */
PHPN_BUILTIN(substr_replace) {
    (void)self_;
    bool has_len = argc > 3 && ARG(3).t != T_NULL;
    if (ARG(0).t != T_ARRAY) {
        Value rep = ARG(1);
        if (rep.t == T_ARRAY) { rep = phpn_str("", 0); FOREACH(ARG(1).a, e) { rep = e->val; break; } }
        if (ARG(2).t == T_ARRAY || (has_len && ARG(3).t == T_ARRAY))
            phpn_throwf(&cls_TypeError, "substr_replace(): Argument #3 ($offset) cannot be an array when working on a single string");
        return substr_replace_one(ARG(0), rep, phpn_to_int(ARG(2)), has_len, has_len ? phpn_to_int(ARG(3)) : 0);
    }
    Value r = phpn_arr(ARG(0).a->count);
    uint32_t ri = 0, oi = 0, li = 0;
    FOREACH(ARG(0).a, e) {
        Value rep = ARG(1), off = ARG(2), len = has_len ? ARG(3) : PHPN_NULL;
        if (rep.t == T_ARRAY) { Value x = phpn_str("", 0); uint32_t k = 0; FOREACH(ARG(1).a, q) { if (k++ == ri) { x = q->val; break; } } rep = x; ri++; }
        if (off.t == T_ARRAY) { Value x = phpn_int(0); uint32_t k = 0; FOREACH(ARG(2).a, q) { if (k++ == oi) { x = q->val; break; } } off = x; oi++; }
        bool hl = has_len;
        if (len.t == T_ARRAY) { Value x = PHPN_NULL; uint32_t k = 0; FOREACH(ARG(3).a, q) { if (k++ == li) { x = q->val; break; } } hl = x.t != T_NULL; len = x; li++; }
        phpn_arr_set(r.a, e->key, substr_replace_one(e->val, rep, phpn_to_int(off), hl, hl ? phpn_to_int(len) : 0));
    }
    return r;
}

PHPN_BUILTIN(substr_compare) {
    (void)self_;
    Value a = S(ARG(0)), b = S(ARG(1));
    int64_t off = phpn_to_int(ARG(2)), n = a.len;
    if (off < 0) { off += n; if (off < 0) off = 0; }
    if (off > n) phpn_throwf(&cls_ValueError, "substr_compare(): Argument #3 ($offset) must be contained in argument #1 ($main_str)");
    bool has_len = argc > 3 && ARG(3).t != T_NULL;
    int64_t len = has_len ? phpn_to_int(ARG(3)) : (int64_t)(n - off > (int64_t)b.len ? n - off : (int64_t)b.len);
    if (has_len && len < 0) phpn_throwf(&cls_ValueError, "substr_compare(): Argument #4 ($length) must be greater than or equal to 0");
    bool ci = argc > 4 && phpn_truthy(ARG(4));
    size_t la = (size_t)(n - off) < (size_t)len ? (size_t)(n - off) : (size_t)len, lb = b.len < (size_t)len ? b.len : (size_t)len;
    size_t m = la < lb ? la : lb;
    int r = ci ? strncasecmp(a.s->data + off, b.s->data, m) : memcmp(a.s->data + off, b.s->data, m);
    if (r == 0) r = (int)((int64_t)la - (int64_t)lb);
    return phpn_int(r < 0 ? -1 : r > 0 ? 1 : 0);
}

PHPN_BUILTIN(stripslashes) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c == '\\') {
            if (++i >= s.len) break;
            c = s.s->data[i] == '0' ? '\0' : s.s->data[i];
        }
        phpn_str_append_own(&out, &c, 1);
    }
    return phpn_str_own_finish(out);
}

/* "a..z" ranges in a character list (addcslashes, trim) */
static void charmask(Value m, bool set[256]) {
    memset(set, 0, 256);
    const unsigned char *p = (const unsigned char *)m.s->data;
    for (uint32_t i = 0; i < m.len; i++) {
        if (i + 3 < m.len && p[i + 1] == '.' && p[i + 2] == '.' && p[i + 3] >= p[i]) {
            for (unsigned c = p[i]; c <= p[i + 3]; c++) set[c] = true;
            i += 3;
        } else set[p[i]] = true;
    }
}

PHPN_BUILTIN(addcslashes) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    bool set[256];
    charmask(S(ARG(1)), set);
    Value out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        unsigned char c = (unsigned char)s.s->data[i];
        if (!set[c]) { phpn_str_append_own(&out, (const char *)&c, 1); continue; }
        char b[8];
        int k;
        if (c < 32 || c > 126) {
            const char *esc = c == '\n' ? "\\n" : c == '\t' ? "\\t" : c == '\r' ? "\\r" : c == '\a' ? "\\a" : c == '\v' ? "\\v" : c == '\b' ? "\\b" : c == '\f' ? "\\f" : NULL;
            k = esc ? snprintf(b, sizeof b, "%s", esc) : snprintf(b, sizeof b, "\\%03o", c);
        } else k = snprintf(b, sizeof b, "\\%c", c);
        phpn_str_append_own(&out, b, (size_t)k);
    }
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(stripcslashes) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    const char *d = s.s->data;
    for (uint32_t i = 0; i < s.len; i++) {
        char c = d[i];
        if (c == '\\' && i + 1 < s.len) {
            c = d[++i];
            switch (c) {
            case 'n': c = '\n'; break;
            case 't': c = '\t'; break;
            case 'r': c = '\r'; break;
            case 'a': c = '\a'; break;
            case 'v': c = '\v'; break;
            case 'b': c = '\b'; break;
            case 'f': c = '\f'; break;
            case 'x':
                if (i + 1 < s.len && isxdigit((unsigned char)d[i + 1])) {
                    int v = 0, k = 0;
                    while (k < 2 && i + 1 < s.len && isxdigit((unsigned char)d[i + 1])) { char h = d[++i]; v = v * 16 + (isdigit((unsigned char)h) ? h - '0' : (tolower((unsigned char)h) - 'a' + 10)); k++; }
                    c = (char)v;
                }
                break;
            default:
                if (c >= '0' && c <= '7') {
                    int v = c - '0', k = 1;
                    while (k < 3 && i + 1 < s.len && d[i + 1] >= '0' && d[i + 1] <= '7') { v = v * 8 + (d[++i] - '0'); k++; }
                    c = (char)v;
                }
            }
        }
        phpn_str_append_own(&out, &c, 1);
    }
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(quotemeta) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (strchr(".\\+*?[^]$()", c) && c) phpn_str_append_own(&out, "\\", 1);
        phpn_str_append_own(&out, &c, 1);
    }
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(chunk_split) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t len = argc > 1 ? phpn_to_int(ARG(1)) : 76;
    Value end = argc > 2 ? S(ARG(2)) : phpn_str("\r\n", 2);
    if (len < 1) phpn_throwf(&cls_ValueError, "chunk_split(): Argument #2 ($length) must be greater than 0");
    Value out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i += (uint32_t)len) {
        size_t k = s.len - i < (uint64_t)len ? s.len - i : (size_t)len;
        phpn_str_append_own(&out, s.s->data + i, k);
        phpn_str_append_own(&out, end.s->data, end.len);
    }
    return phpn_str_own_finish(out);
}

/* strtok(string, token) / strtok(token): the string being tokenized is kept between calls */
static Value tok_str;
static uint32_t tok_pos;
static bool tok_rooted;
PHPN_BUILTIN(strtok) {
    (void)self_;
    if (!tok_rooted) { phpn_gc_add_root(&tok_str, sizeof tok_str); tok_rooted = true; }
    Value delim;
    if (argc >= 2) { tok_str = S(ARG(0)); tok_pos = 0; delim = S(ARG(1)); }
    else delim = S(ARG(0));
    if (tok_str.t != T_STRING) return FALSE_V;
    const char *d = tok_str.s->data;
    uint32_t n = tok_str.len, i = tok_pos;
    while (i < n && memchr(delim.s->data, d[i], delim.len)) i++;
    if (i >= n) { tok_pos = n; return FALSE_V; }
    uint32_t st = i;
    while (i < n && !memchr(delim.s->data, d[i], delim.len)) i++;
    tok_pos = i < n ? i + 1 : n;
    return phpn_str(d + st, i - st);
}

PHPN_BUILTIN(soundex) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    static const char code[] = "01230120022455012623010202"; /* A..Z */
    char out[5] = {0};
    int k = 0;
    char last = 0;
    for (uint32_t i = 0; i < s.len && k < 4; i++) {
        int c = toupper((unsigned char)s.s->data[i]);
        if (c < 'A' || c > 'Z') continue;
        char cd = code[c - 'A'];
        if (k == 0) { out[k++] = (char)c; last = cd; }
        else if (cd != last) { if (cd != '0') out[k++] = cd; last = cd; }
    }
    while (k < 4) out[k++] = '0';
    return phpn_str(out, 4);
}

PHPN_BUILTIN(vprintf) {
    (void)self_; (void)argc;
    Value s = phpn_b_vsprintf(NULL, 2, argv);
    phpn_echo(s);
    return phpn_int(s.len);
}

PHPN_BUILTIN(fprintf) {
    (void)self_;
    Value s = phpn_sprintf(argc - 1, argv + 1);
    Value a[2] = {ARG(0), s};
    phpn_b_fwrite(NULL, 2, a);
    return phpn_int(s.len);
}

PHPN_BUILTIN(vfprintf) {
    (void)self_; (void)argc;
    Value s = phpn_b_vsprintf(NULL, 2, argv + 1);
    Value a[2] = {ARG(0), s};
    phpn_b_fwrite(NULL, 2, a);
    return phpn_int(s.len);
}

/* ISO-8859-1 <-> UTF-8 */
PHPN_BUILTIN(utf8_encode) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) utf8_put(&out, (unsigned char)s.s->data[i]);
    return phpn_str_own_finish(out);
}
PHPN_BUILTIN(utf8_decode) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    size_t i = 0;
    while (i < s.len) {
        uint32_t cp;
        size_t adv;
        char c = html_next_char((const unsigned char *)s.s->data, s.len, i, &cp, &adv) && cp < 256 ? (char)cp : '?';
        phpn_str_append_own(&out, &c, 1);
        i += adv;
    }
    return phpn_str_own_finish(out);
}

/* version_compare(): PHP's algorithm (canonicalize, then compare part by part) */
static int vc_order(const char *s, size_t n) {
    static const struct { const char *n; int o; } spec[] = {{"dev", 0}, {"alpha", 1}, {"a", 1}, {"beta", 2}, {"b", 2}, {"RC", 3}, {"rc", 3}, {"#", 4}, {"pl", 5}, {"p", 5}};
    for (size_t i = 0; i < sizeof spec / sizeof *spec; i++) {
        size_t l = strlen(spec[i].n);
        if (n >= l && strncmp(s, spec[i].n, l) == 0) return spec[i].o;
    }
    return -6;
}
static char *vc_canon(Value v) {
    v = S(v);
    char *o = phpn_alloc_atomic(v.len * 2 + 1);
    size_t k = 0;
    const char *p = v.s->data;
    for (uint32_t i = 0; i < v.len; i++) {
        char c = p[i];
        bool special = c == '-' || c == '_' || c == '+';
        if (special) { if (k && o[k - 1] != '.') o[k++] = '.'; continue; }
        if (k && o[k - 1] != '.' && i > 0) {
            char pc = p[i - 1];
            bool pd = isdigit((unsigned char)pc), cd = isdigit((unsigned char)c);
            if (c != '.' && pc != '.' && pc != '-' && pc != '_' && pc != '+' && pd != cd) o[k++] = '.';
        }
        if (c == '.' && k && o[k - 1] == '.') continue;
        o[k++] = c;
    }
    o[k] = 0;
    return o;
}
static int vc_cmp_part(const char *a, size_t an, const char *b, size_t bn) {
    bool ad = an && isdigit((unsigned char)a[0]), bd = bn && isdigit((unsigned char)b[0]);
    if (ad && bd) {
        long long x = strtoll(a, NULL, 10), y = strtoll(b, NULL, 10);
        return (x > y) - (x < y);
    }
    if (!ad && !bd) { int x = vc_order(a, an), y = vc_order(b, bn); return (x > y) - (x < y); }
    if (ad) { int y = vc_order(b, bn); return y >= 4 ? -1 : 1; } /* number vs "pl"/"#": special wins; vs dev/alpha/beta/RC: number wins */
    int x = vc_order(a, an);
    return x >= 4 ? 1 : -1;
}
static int vc_compare(Value av, Value bv) {
    char *a = vc_canon(av), *b = vc_canon(bv);
    if (!*a || !*b) return !*a && !*b ? 0 : (*a ? 1 : -1);
    const char *p = a, *q = b;
    int r = 0;
    while (*p && *q && r == 0) {
        const char *pe = strchr(p, '.'), *qe = strchr(q, '.');
        size_t pn = pe ? (size_t)(pe - p) : strlen(p), qn = qe ? (size_t)(qe - q) : strlen(q);
        r = vc_cmp_part(p, pn, q, qn);
        p += pn + (pe ? 1 : 0);
        q += qn + (qe ? 1 : 0);
    }
    if (r == 0) {
        if (*p) r = isdigit((unsigned char)*p) ? 1 : vc_cmp_part(p, strcspn(p, "."), "#", 1);
        else if (*q) r = isdigit((unsigned char)*q) ? -1 : vc_cmp_part("#", 1, q, strcspn(q, "."));
    }
    return r;
}
PHPN_BUILTIN(version_compare) {
    (void)self_;
    int r = vc_compare(ARG(0), ARG(1));
    if (argc < 3 || ARG(2).t == T_NULL) return phpn_int(r);
    Value op = S(ARG(2));
    const char *o = op.s->data;
    if (!strcmp(o, "<") || !strcmp(o, "lt")) return phpn_bool(r < 0);
    if (!strcmp(o, "<=") || !strcmp(o, "le")) return phpn_bool(r <= 0);
    if (!strcmp(o, ">") || !strcmp(o, "gt")) return phpn_bool(r > 0);
    if (!strcmp(o, ">=") || !strcmp(o, "ge")) return phpn_bool(r >= 0);
    if (!strcmp(o, "==") || !strcmp(o, "eq")) return phpn_bool(r == 0);
    if (!strcmp(o, "!=") || !strcmp(o, "<>") || !strcmp(o, "ne")) return phpn_bool(r != 0);
    phpn_throwf(&cls_ValueError, "version_compare(): Argument #3 ($operator) must be a valid comparison operator");
}

PHPN_BUILTIN(escapeshellarg) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
#ifdef _WIN32
    phpn_str_append_own(&out, "\"", 1);
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c == '"' || c == '%' || c == '!') c = ' ';
        phpn_str_append_own(&out, &c, 1);
    }
    phpn_str_append_own(&out, "\"", 1);
#else
    phpn_str_append_own(&out, "'", 1);
    for (uint32_t i = 0; i < s.len; i++) {
        if (s.s->data[i] == '\'') phpn_str_append_own(&out, "'\\''", 4);
        else phpn_str_append_own(&out, s.s->data + i, 1);
    }
    phpn_str_append_own(&out, "'", 1);
#endif
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(escapeshellcmd) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c && strchr("&#;`|*?~<>^()[]{}$\\,\x0A\xFF'\"", c)) phpn_str_append_own(&out, "\\", 1);
        phpn_str_append_own(&out, &c, 1);
    }
    return phpn_str_own_finish(out);
}

/* PHP's php_fgetcsv() (ext/standard/file.c), byte by byte: the record in buf (a line, with its line end); a field
   whose enclosure stays open continues on the next line of the stream (fgets_args: the arguments of fgets(), or
   NULL for str_getcsv()). NULL return: a blank line. */
static size_t csv_trail(const char *p, size_t len) { /* length without the trailing "\r\n", "\n" or "\r" */
    if (len && p[len - 1] == '\n') return len >= 2 && p[len - 2] == '\r' ? len - 2 : len - 1;
    if (len && p[len - 1] == '\r') return len - 1;
    return len;
}
typedef struct { char *d; size_t n, cap; } CsvBuf;
static void cb_put(CsvBuf *b, const char *s, size_t n) {
    if (b->n + n + 1 > b->cap) { b->cap = (b->n + n + 1) * 2; b->d = realloc(b->d, b->cap); }
    memcpy(b->d + b->n, s, n);
    b->n += n;
}
static bool csv_record(Value line, int fgets_argc, Value *fgets_args, char delimiter, char enclosure, int esc, Value *out) {
    Value bufv = line;
    const char *buf = bufv.s->data;
    size_t buf_len = bufv.len;
    const char *bptr = buf, *limit = buf + csv_trail(buf, buf_len), *line_end = limit;
    size_t line_end_len = buf_len - (size_t)(limit - buf);
    CsvBuf t = {0};
    Value values = phpn_arr(4);
    bool first = true;
    int inc;
    do {
        t.n = 0;
        size_t comp_end;
        inc = bptr < limit ? 1 : 0;
        if (inc == 1) {
            const char *tmp = bptr;
            while (tmp < limit && *tmp != delimiter && isspace((unsigned char)*tmp)) tmp++;
            if (tmp < limit && *tmp == enclosure) bptr = tmp;
        }
        if (first && bptr == line_end) { free(t.d); return false; }
        first = false;
        if (inc != 0 && *bptr == enclosure) {
            int state = 0;
            bptr++;
            const char *hunk = bptr;
            for (;;) {
                if (inc == 0) {
                    if (state == 2) { cb_put(&t, hunk, (size_t)(bptr - hunk - 1)); hunk = bptr; goto quit2; }
                    if (state == 1) { cb_put(&t, hunk, (size_t)(bptr - hunk)); hunk = bptr; }
                    if (hunk != line_end) { cb_put(&t, hunk, (size_t)(bptr - hunk)); hunk = bptr; }
                    cb_put(&t, line_end, line_end_len); /* the embedded line end */
                    Value more = fgets_args ? phpn_b_fgets(NULL, fgets_argc, fgets_args) : FALSE_V;
                    if (more.t != T_STRING) {
                        if (bptr > limit) { if (hunk == bptr) --hunk; --bptr; }
                        goto quit2;
                    }
                    bufv = more;
                    buf = bufv.s->data;
                    buf_len = bufv.len;
                    bptr = hunk = buf;
                    line_end = limit = buf + csv_trail(buf, buf_len);
                    line_end_len = buf_len - (size_t)(limit - buf);
                    state = 0;
                } else if (state == 1) { /* escaped */
                    bptr++;
                    state = 0;
                } else if (state == 2) { /* an embedded enclosure, or the real one */
                    if (*bptr != enclosure) { cb_put(&t, hunk, (size_t)(bptr - hunk - 1)); hunk = bptr; goto quit2; }
                    cb_put(&t, hunk, (size_t)(bptr - hunk));
                    bptr++;
                    hunk = bptr;
                    state = 0;
                } else {
                    if (*bptr == enclosure) state = 2;
                    else if (esc >= 0 && *bptr == (char)esc) state = 1;
                    bptr++;
                }
                inc = bptr < limit ? 1 : 0;
            }
        quit2:
            while (inc != 0 && *bptr != delimiter) { bptr++; inc = bptr < limit ? 1 : 0; }
            cb_put(&t, hunk, (size_t)(bptr - hunk));
            bptr += inc;
            comp_end = t.n;
        } else {
            const char *hunk = bptr;
            while (inc != 0 && *bptr != delimiter) { bptr++; inc = bptr < limit ? 1 : 0; }
            cb_put(&t, hunk, (size_t)(bptr - hunk));
            comp_end = csv_trail(t.d ? t.d : "", t.n);
            if (bptr < limit && *bptr == delimiter) bptr++;
        }
        phpn_arr_push(values.a, phpn_str(t.d ? t.d : "", comp_end));
    } while (inc > 0);
    free(t.d);
    *out = values;
    return true;
}
static Value csv_blank(void) { Value r = phpn_arr(1); phpn_arr_push(r.a, PHPN_NULL); return r; }
/* the separator, enclosure and escape arguments (from argument index first); an escape that is not given is
   deprecated (its default changes) — unless no_escape_deprecation (SplFileObject passes its own) */
static void csv_opts(const char *fn, int argc, Value *argv, int first, char *sep, char *enc, int *esc) {
    *sep = ','; *enc = '"'; *esc = '\\';
    if (argc > first && ARG(first).t != T_NULL) { Value v = S(ARG(first)); if (v.len != 1) phpn_throwf(&cls_ValueError, "%s(): Argument #%d ($separator) must be a single character", fn, first + 1); *sep = v.s->data[0]; }
    if (argc > first + 1 && ARG(first + 1).t != T_NULL) { Value v = S(ARG(first + 1)); if (v.len != 1) phpn_throwf(&cls_ValueError, "%s(): Argument #%d ($enclosure) must be a single character", fn, first + 2); *enc = v.s->data[0]; }
    if (argc > first + 2 && ARG(first + 2).t != T_UNDEF) {
        Value v = S(ARG(first + 2));
        if (v.len > 1) phpn_throwf(&cls_ValueError, "%s(): Argument #%d ($escape) must be empty or a single character", fn, first + 3);
        *esc = v.len ? (unsigned char)v.s->data[0] : -1;
    } else {
        char m[160];
        snprintf(m, sizeof m, "%s(): the $escape parameter must be provided as its default value will change", fn);
        phpn_error(8192, m);
    }
}
PHPN_BUILTIN(str_getcsv) {
    (void)self_;
    char sep, enc; int esc;
    Value s = S(ARG(0));
    csv_opts("str_getcsv", argc, argv, 1, &sep, &enc, &esc);
    Value r;
    if (!csv_record(s, 0, NULL, sep, enc, esc, &r)) return csv_blank();
    return r;
}
/* __csv_record(line, stream|null, sep, enc, esc|""): one record for SplFileObject (lib/spl_file.php) */
PHPN_BUILTIN(__csv_record) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), e = S(ARG(4));
    Value r, fa[1] = {ARG(1)};
    bool st = ARG(1).t == T_RESOURCE;
    if (!csv_record(s, 1, st ? fa : NULL, S(ARG(2)).s->data[0], S(ARG(3)).s->data[0], e.len ? (unsigned char)e.s->data[0] : -1, &r)) return csv_blank();
    return r;
}

/* fgetcsv(stream, length = null, separator, enclosure, escape) */
PHPN_BUILTIN(fgetcsv) {
    (void)self_;
    char sep, enc; int esc;
    if (!PHPN_USTREAM(phpn_deref(ARG(0)))) stream_rarg(ARG(0), "fgetcsv");
    csv_opts("fgetcsv", argc, argv, 2, &sep, &enc, &esc);
    int64_t len = argc > 1 && ARG(1).t != T_NULL ? phpn_to_int(ARG(1)) : 0;
    if (len < 0 || len == INT64_MAX) phpn_throwf(&cls_ValueError, "fgetcsv(): Argument #2 ($length) must be between 0 and %lld", (long long)(INT64_MAX - 1));
    Value fa[2] = {ARG(0), phpn_int(len + 1)};
    Value line = phpn_b_fgets(NULL, len > 0 ? 2 : 1, fa);
    if (line.t != T_STRING) return FALSE_V;
    Value r;
    if (!csv_record(line, 1, fa, sep, enc, esc, &r)) return csv_blank();
    return r;
}

/* fputcsv(stream, fields, separator, enclosure, escape, eol = "\n") */
PHPN_BUILTIN(fputcsv) {
    (void)self_;
    char sep, enc; int esc;
    if (!PHPN_USTREAM(phpn_deref(ARG(0)))) stream_warg(ARG(0), "fputcsv");
    PArr *a0 = arr_arg(ARG(1), "fputcsv", 2).a; (void)a0;
    csv_opts("fputcsv", argc, argv, 2, &sep, &enc, &esc);
    Value eol = argc > 5 && ARG(5).t != T_NULL ? S(ARG(5)) : phpn_str("\n", 1);
    PArr *a = arr_arg(ARG(1), "fputcsv", 2).a;
    Value out = phpn_str("", 0);
    bool first = true;
    FOREACH(a, e) {
        if (!first) phpn_str_append_own(&out, &sep, 1);
        first = false;
        Value f = S(e->val);
        bool quote = false;
        for (uint32_t i = 0; i < f.len && !quote; i++) {
            char c = f.s->data[i];
            quote = c == sep || c == enc || c == '\n' || c == '\r' || c == '\t' || c == ' ' || (esc >= 0 && c == (char)esc);
        }
        if (!quote) { phpn_str_append_own(&out, f.s->data, f.len); continue; }
        phpn_str_append_own(&out, &enc, 1);
        bool escaped = false;
        for (uint32_t i = 0; i < f.len; i++) { /* as php_fputcsv() */
            char c = f.s->data[i];
            if (esc >= 0 && c == (char)esc) escaped = true;
            else if (!escaped && c == enc) phpn_str_append_own(&out, &enc, 1);
            else escaped = false;
            phpn_str_append_own(&out, &c, 1);
        }
        phpn_str_append_own(&out, &enc, 1);
    }
    phpn_str_append_own(&out, eol.s->data, eol.len);
    out = phpn_str_own_finish(out);
    Value w[2] = {ARG(0), out};
    return phpn_b_fwrite(NULL, 2, w);
}

/* ===================== more array functions ===================== */

/* element passed to a callback: by reference when the callback is a closure or a method (they handle T_REF; a
   builtin called by name expects plain values) */
static Value walk_arg(Value cbv, PCallable cb, Value *slot) {
    return cbv.t == T_CLOSURE || cb.m ? phpn_mkref(slot) : phpn_copy(*slot);
}

static void walk_rec(Value cbv, PCallable cb, Value *arr, int argc, Value *argv) {
    phpn_sep(arr);
    PArr *a = arr->a, *guard = a;
    /* an array that contains itself (through a reference) */
    if (!phpn_rec_enter(guard)) phpn_throwf(&cls_Error, "Recursion detected");
    for (uint32_t i = 0; i < a->used; i++) {
        if (a->e[i].key.t == T_UNDEF) continue;
        Value *slot = &a->e[i].val;
        if (slot->t == T_REF) slot = slot->p;
        if (slot->t == T_ARRAY) { walk_rec(cbv, cb, slot, argc, argv); a = arr->a; continue; }
        Value args[3] = {walk_arg(cbv, cb, slot), a->e[i].key, argc > 1 ? argv[1] : PHPN_NULL};
        phpn_invoke(cb, argc > 1 ? 3 : 2, args);
        a = arr->a;
    }
    phpn_rec_leave(guard);
}

PHPN_BUILTIN_REF(array_walk_recursive) {
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "array_walk_recursive(): Argument #1 ($array) must be of type array, %s given", phpn_value_name(*ref));
    PCallable cb = phpn_resolve_callable(argv[0]);
    walk_rec(argv[0], cb, ref, argc, argv);
    return phpn_bool(true);
}

static Value replace_impl(int argc, Value *argv, bool recursive, const char *fn) {
    PArr *base = arr_arg(argv[0], fn, 1).a;
    Value r = phpn_arr_value(phpn_arr_dup(base));
    for (int i = 1; i < argc; i++) {
        FOREACH(arr_arg(argv[i], fn, i + 1).a, e) {
            Value *cur = recursive ? phpn_arr_lookup(r.a, e->key) : NULL;
            if (cur && cur->t == T_ARRAY && e->val.t == T_ARRAY) {
                Value two[2] = {*cur, e->val};
                phpn_arr_set(r.a, e->key, replace_impl(2, two, true, fn));
            } else phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
        }
    }
    return r;
}
PHPN_BUILTIN(array_replace) { (void)self_; return replace_impl(argc, argv, false, "array_replace"); }
PHPN_BUILTIN(array_replace_recursive) { (void)self_; return replace_impl(argc, argv, true, "array_replace_recursive"); }

static void merge_rec_into(PArr *r, PArr *src) {
    FOREACH(src, e) {
        if (e->key.t == T_INT) { phpn_arr_push(r, phpn_copy(phpn_deref(e->val))); continue; }
        Value *cur = phpn_arr_lookup(r, e->key);
        if (!cur) { phpn_arr_set(r, e->key, phpn_copy(phpn_deref(e->val))); continue; }
        Value m;
        if (cur->t == T_ARRAY) m = phpn_arr_value(phpn_arr_dup(cur->a));
        else { m = phpn_arr(4); phpn_arr_push(m.a, phpn_copy(*cur)); }
        if (e->val.t == T_ARRAY) merge_rec_into(m.a, e->val.a);
        else phpn_arr_push(m.a, phpn_copy(phpn_deref(e->val)));
        phpn_arr_set(r, e->key, m);
    }
}
PHPN_BUILTIN(array_merge_recursive) {
    (void)self_;
    Value r = phpn_arr(8);
    for (int i = 0; i < argc; i++) merge_rec_into(r.a, arr_arg(argv[i], "array_merge_recursive", i + 1).a);
    return r;
}

PHPN_BUILTIN(array_change_key_case) {
    (void)self_;
    PArr *a = arr_arg(ARG(0), "array_change_key_case", 1).a;
    int64_t mode = argc > 1 ? phpn_to_int(ARG(1)) : 0;
    if (mode != 0 && mode != 1) phpn_throwf(&cls_ValueError, "array_change_key_case(): Argument #2 ($case) must be either CASE_LOWER or CASE_UPPER");
    bool upper = mode == 1;
    Value r = phpn_arr(a->count);
    FOREACH(a, e) {
        Value k = e->key;
        if (k.t == T_STRING) {
            char *d;
            Value nk = phpn_str_alloc(k.len, &d);
            for (uint32_t i = 0; i < k.len; i++) d[i] = (char)(upper ? toupper((unsigned char)k.s->data[i]) : tolower((unsigned char)k.s->data[i]));
            k = nk;
        }
        phpn_arr_set(r.a, k, phpn_copy(phpn_deref(e->val)));
    }
    return r;
}

static bool str_eq_vals(Value a, Value b) {
    a = S(a); b = S(b);
    return a.len == b.len && memcmp(a.s->data, b.s->data, a.len) == 0;
}

/* array_diff_assoc / array_intersect_assoc: key and (string) value */
static Value assoc_impl(int argc, Value *argv, bool intersect, const char *fn) {
    PArr *a = arr_arg(argv[0], fn, 1).a;
    for (int i = 1; i < argc; i++) arr_arg(argv[i], fn, i + 1);
    Value r = phpn_arr(a->count);
    FOREACH(a, e) {
        bool in_all = true, in_any = false;
        for (int i = 1; i < argc; i++) {
            Value *o = phpn_arr_lookup(argv[i].a, e->key);
            bool hit = o && str_eq_vals(*o, e->val);
            in_any |= hit;
            in_all &= hit;
        }
        if (intersect ? in_all : !in_any) phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
    }
    return r;
}
PHPN_BUILTIN(array_diff_assoc) { (void)self_; return assoc_impl(argc, argv, false, "array_diff_assoc"); }
PHPN_BUILTIN(array_intersect_assoc) { (void)self_; return assoc_impl(argc, argv, true, "array_intersect_assoc"); }

/* the callback forms of array_diff / array_intersect. vmode: 0 values ignored, 1 compared as strings, 2 by a user
 * callback; kmode: 0 keys ignored, 1 compared as keys, 2 by a user callback. The value callback comes before the
 * key callback, both after the arrays. */
static Value ucmp_impl(int argc, Value *argv, int vmode, int kmode, bool intersect, const char *fn) {
    int ncb = (vmode == 2) + (kmode == 2), narr = argc - ncb;
    if (narr < 1) phpn_throwf(&cls_ArgumentCountError, "%s() expects at least %d arguments, %d given", fn, ncb + 1, argc);
    PCallable vcb = {0}, kcb = {0};
    if (vmode == 2) vcb = phpn_resolve_callable(argv[narr]);
    if (kmode == 2) kcb = phpn_resolve_callable(argv[argc - 1]);
    PArr *a = arr_arg(argv[0], fn, 1).a;
    for (int i = 1; i < narr; i++) arr_arg(argv[i], fn, i + 1);
    Value r = phpn_arr(a->count);
    FOREACH(a, e) {
        bool in_all = true, in_any = false;
        Value ev = phpn_deref(e->val);
        for (int i = 1; i < narr; i++) {
            bool hit = false;
            if (kmode == 1) {
                Value *o = phpn_arr_lookup(argv[i].a, e->key);
                if (o) {
                    if (vmode == 1) hit = str_eq_vals(*o, ev);
                    else {
                        Value args[2] = {phpn_copy(ev), phpn_copy(phpn_deref(*o))};
                        hit = phpn_to_int(phpn_invoke(vcb, 2, args)) == 0;
                    }
                }
            } else {
                FOREACH(argv[i].a, o) {
                    Value ov = phpn_deref(o->val);
                    bool vok = true;
                    if (vmode == 1) vok = str_eq_vals(ov, ev);
                    else if (vmode == 2) {
                        Value args[2] = {phpn_copy(ev), phpn_copy(ov)};
                        vok = phpn_to_int(phpn_invoke(vcb, 2, args)) == 0;
                    }
                    if (!vok) continue;
                    if (kmode == 2) {
                        Value args[2] = {e->key, o->key};
                        if (phpn_to_int(phpn_invoke(kcb, 2, args)) != 0) continue;
                    }
                    hit = true;
                    break;
                }
            }
            in_any |= hit;
            in_all &= hit;
        }
        if (intersect ? in_all : !in_any) phpn_arr_set(r.a, e->key, phpn_copy(ev));
    }
    return r;
}
PHPN_BUILTIN(array_udiff) { (void)self_; return ucmp_impl(argc, argv, 2, 0, false, "array_udiff"); }
PHPN_BUILTIN(array_uintersect) { (void)self_; return ucmp_impl(argc, argv, 2, 0, true, "array_uintersect"); }
PHPN_BUILTIN(array_diff_ukey) { (void)self_; return ucmp_impl(argc, argv, 0, 2, false, "array_diff_ukey"); }
PHPN_BUILTIN(array_intersect_ukey) { (void)self_; return ucmp_impl(argc, argv, 0, 2, true, "array_intersect_ukey"); }
PHPN_BUILTIN(array_diff_uassoc) { (void)self_; return ucmp_impl(argc, argv, 1, 2, false, "array_diff_uassoc"); }
PHPN_BUILTIN(array_intersect_uassoc) { (void)self_; return ucmp_impl(argc, argv, 1, 2, true, "array_intersect_uassoc"); }
PHPN_BUILTIN(array_udiff_assoc) { (void)self_; return ucmp_impl(argc, argv, 2, 1, false, "array_udiff_assoc"); }
PHPN_BUILTIN(array_uintersect_assoc) { (void)self_; return ucmp_impl(argc, argv, 2, 1, true, "array_uintersect_assoc"); }
PHPN_BUILTIN(array_udiff_uassoc) { (void)self_; return ucmp_impl(argc, argv, 2, 2, false, "array_udiff_uassoc"); }
PHPN_BUILTIN(array_uintersect_uassoc) { (void)self_; return ucmp_impl(argc, argv, 2, 2, true, "array_uintersect_uassoc"); }

/* PHP 8.4: array_find, array_find_key, array_any, array_all — callback(value, key) */
static Value find_impl(int argc, Value *argv, int mode, const char *fn) {
    (void)argc;
    PArr *a = arr_arg(ARG(0), fn, 1).a;
    PCallable cb = phpn_resolve_callable(ARG(1));
    FOREACH(a, e) {
        Value args[2] = {phpn_copy(phpn_deref(e->val)), e->key};
        bool t = phpn_truthy(phpn_invoke(cb, 2, args));
        if (mode == 3 ? !t : t) {
            switch (mode) {
            case 0: return phpn_copy(phpn_deref(e->val));
            case 1: return e->key;
            case 2: return phpn_bool(true);
            default: return phpn_bool(false);
            }
        }
    }
    return mode == 2 ? phpn_bool(false) : mode == 3 ? phpn_bool(true) : PHPN_NULL;
}
PHPN_BUILTIN(array_find) { (void)self_; return find_impl(argc, argv, 0, "array_find"); }
PHPN_BUILTIN(array_find_key) { (void)self_; return find_impl(argc, argv, 1, "array_find_key"); }
PHPN_BUILTIN(array_any) { (void)self_; return find_impl(argc, argv, 2, "array_any"); }
PHPN_BUILTIN(array_all) { (void)self_; return find_impl(argc, argv, 3, "array_all"); }

/* array_first() / array_last() (PHP 8.5): the first / last value, null for an empty array */
PHPN_BUILTIN(array_first) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_ARRAY) phpn_throwf(&cls_TypeError, "array_first(): Argument #1 ($array) must be of type array, %s given", phpn_value_name(ARG(0)));
    FOREACH(ARG(0).a, e) return phpn_copy(phpn_deref(e->val));
    return PHPN_NULL;
}
PHPN_BUILTIN(array_last) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_ARRAY) phpn_throwf(&cls_TypeError, "array_last(): Argument #1 ($array) must be of type array, %s given", phpn_value_name(ARG(0)));
    PArr *a = ARG(0).a;
    for (int64_t i = (int64_t)a->used - 1; i >= 0; i--) if (a->e[i].key.t != T_UNDEF) return phpn_copy(phpn_deref(a->e[i].val));
    return PHPN_NULL;
}

/* natsort / natcasesort: keys are kept */
static int nat_ci;
static int nat_entry_cmp(const void *x, const void *y) {
    const PEntry *a = x, *b = y;
    int r = natcmp(S(phpn_deref(a->val)), S(phpn_deref(b->val)), nat_ci != 0);
    return r ? r : (a->h > b->h) - (a->h < b->h); /* stable: original order */
}
static Value natsort_impl(Value *ref, bool ci, const char *fn) {
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($array) must be of type array, %s given", fn, phpn_value_name(*ref));
    PArr *a = ref->a;
    uint32_t n = a->count, k = 0;
    PEntry *v = phpn_alloc(sizeof(PEntry) * (n ? n : 1));
    FOREACH_RAW(a, e) { v[k] = *e; v[k].h = k; k++; } /* as stored: a reference stays one */
    int saved = nat_ci;
    nat_ci = ci;
    qsort(v, n, sizeof(PEntry), nat_entry_cmp);
    nat_ci = saved;
    PArr *r = phpn_arr_new(n);
    for (uint32_t i = 0; i < n; i++) phpn_arr_set(r, v[i].key, phpn_copy(v[i].val));
    phpn_free(v);
    phpn_arr_took_refs(r, a);
    if (a->rc > 1) a->rc--;
    *ref = phpn_arr_value(r);
    return phpn_bool(true);
}
PHPN_BUILTIN_REF(natsort) { (void)argc; (void)argv; return natsort_impl(ref, false, "natsort"); }
PHPN_BUILTIN_REF(natcasesort) { (void)argc; (void)argv; return natsort_impl(ref, true, "natcasesort"); }

/* internal array pointer: current(), key(), next(), prev(), reset(), end() */
static PArr *ptr_arr(Value v, const char *fn) {
    if (v.t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($array) must be of type array, %s given", fn, phpn_value_name(v));
    return v.a;
}
static uint32_t ptr_live(PArr *a, uint32_t p) { while (p < a->used && a->e[p].key.t == T_UNDEF) p++; return p; }
PHPN_BUILTIN(current) {
    (void)self_; (void)argc;
    PArr *a = ptr_arr(ARG(0), "current");
    uint32_t p = ptr_live(a, a->pos);
    return p < a->used ? phpn_copy(phpn_deref(a->e[p].val)) : FALSE_V;
}
PHPN_BUILTIN(key) {
    (void)self_; (void)argc;
    PArr *a = ptr_arr(ARG(0), "key");
    uint32_t p = ptr_live(a, a->pos);
    return p < a->used ? a->e[p].key : PHPN_NULL;
}
static PArr *ptr_ref(Value *ref, const char *fn) {
    ptr_arr(*ref, fn);
    phpn_sep(ref);
    return ref->a;
}
PHPN_BUILTIN_REF(next) {
    (void)argc; (void)argv;
    PArr *a = ptr_ref(ref, "next");
    uint32_t p = ptr_live(a, a->pos);
    a->pos = p < a->used ? ptr_live(a, p + 1) : a->used;
    return a->pos < a->used ? phpn_copy(phpn_deref(a->e[a->pos].val)) : FALSE_V;
}
PHPN_BUILTIN_REF(prev) {
    (void)argc; (void)argv;
    PArr *a = ptr_ref(ref, "prev");
    uint32_t p = ptr_live(a, a->pos);
    if (p >= a->used) return FALSE_V; /* already past either end */
    while (p > 0) {
        p--;
        if (a->e[p].key.t != T_UNDEF) { a->pos = p; return phpn_copy(phpn_deref(a->e[p].val)); }
    }
    a->pos = a->used;
    return FALSE_V;
}
PHPN_BUILTIN_REF(reset) {
    (void)argc; (void)argv;
    PArr *a = ptr_ref(ref, "reset");
    a->pos = ptr_live(a, 0);
    return a->pos < a->used ? phpn_copy(phpn_deref(a->e[a->pos].val)) : FALSE_V;
}
PHPN_BUILTIN_REF(end) {
    (void)argc; (void)argv;
    PArr *a = ptr_ref(ref, "end");
    uint32_t p = a->used;
    while (p > 0 && a->e[p - 1].key.t == T_UNDEF) p--;
    if (p == 0) { a->pos = a->used; return FALSE_V; }
    a->pos = p - 1;
    return phpn_copy(phpn_deref(a->e[p - 1].val));
}

PHPN_BUILTIN(is_countable) { (void)self_; (void)argc; Value v = ARG(0); return phpn_bool(v.t == T_ARRAY || (v.t == T_OBJECT && phpn_find_method(v.o->cls, "count", 5) && phpn_class_find("Countable", 9) && phpn_instanceof_cls(v.o->cls, phpn_class_find("Countable", 9)))); }
PHPN_BUILTIN(is_iterable) { (void)self_; (void)argc; Value v = ARG(0); PClass *t = v.t == T_OBJECT ? phpn_class_find("Traversable", 11) : NULL; return phpn_bool(v.t == T_ARRAY || (t && phpn_instanceof_cls(v.o->cls, t))); }
PHPN_BUILTIN(is_scalar) { (void)self_; (void)argc; uint32_t t = ARG(0).t; return phpn_bool(t == T_INT || t == T_FLOAT || t == T_STRING || t == T_BOOL); }

/* settype($var, "int"): the variable is converted in place */
PHPN_BUILTIN_REF(settype) {
    (void)argc;
    Value t = S(argv[0]);
    const char *n = t.s->data;
    Value v = *ref, r;
    Value one[1] = {v};
    if (!strcmp(n, "int") || !strcmp(n, "integer")) r = phpn_int(phpn_to_int(v));
    else if (!strcmp(n, "float") || !strcmp(n, "double")) r = phpn_float(phpn_to_float(v));
    else if (!strcmp(n, "string")) r = S(v);
    else if (!strcmp(n, "bool") || !strcmp(n, "boolean")) r = phpn_bool(phpn_truthy(v));
    else if (!strcmp(n, "array")) { if (v.t == T_ARRAY) r = v; else if (v.t == T_NULL) r = phpn_arr(0); else { r = phpn_arr(1); phpn_arr_push(r.a, phpn_copy(v)); } }
    else if (!strcmp(n, "null")) r = PHPN_NULL;
    else { (void)one; phpn_throwf(&cls_ValueError, "settype(): Argument #2 ($type) must be a valid type"); }
    *ref = r;
    return phpn_bool(true);
}

/* ===================== more math ===================== */

PHPN_BUILTIN(sinh) { (void)self_; (void)argc; return phpn_float(sinh(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(cosh) { (void)self_; (void)argc; return phpn_float(cosh(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(tanh) { (void)self_; (void)argc; return phpn_float(tanh(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(asinh) { (void)self_; (void)argc; return phpn_float(asinh(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(acosh) { (void)self_; (void)argc; return phpn_float(acosh(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(atanh) { (void)self_; (void)argc; return phpn_float(atanh(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(log1p) { (void)self_; (void)argc; return phpn_float(log1p(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(expm1) { (void)self_; (void)argc; return phpn_float(expm1(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(fdiv) { (void)self_; (void)argc; return phpn_float(phpn_to_float(ARG(0)) / phpn_to_float(ARG(1))); }
/* clamp() (PHP 8.6): $value limited to [$min, $max] with PHP's comparison (any types) */
PHPN_BUILTIN(clamp) {
    (void)self_; (void)argc;
    Value v = ARG(0), lo = ARG(1), hi = ARG(2);
    if (lo.t == T_FLOAT && isnan(lo.f)) phpn_throwf(&cls_ValueError, "clamp(): Argument #2 ($min) must not be NAN");
    if (hi.t == T_FLOAT && isnan(hi.f)) phpn_throwf(&cls_ValueError, "clamp(): Argument #3 ($max) must not be NAN");
    if (phpn_cmp(hi, lo) < 0) phpn_throwf(&cls_ValueError, "clamp(): Argument #2 ($min) must be smaller than or equal to argument #3 ($max)");
    if (phpn_cmp(hi, v) < 0) return phpn_copy(hi);
    if (phpn_cmp(v, lo) < 0) return phpn_copy(lo);
    return phpn_copy(v);
}
/* fpow() (PHP 8.4): IEEE 754 power, always a float (pow(0, -1) is INF, no DivisionByZeroError) */
PHPN_BUILTIN(fpow) { (void)self_; (void)argc; return phpn_float(pow(phpn_to_float(ARG(0)), phpn_to_float(ARG(1)))); }
PHPN_BUILTIN(lcg_value) { (void)self_; (void)argc; (void)argv; uint64_t r; phpn_os_random(&r, sizeof r); return phpn_float((double)(r >> 11) / 9007199254740992.0); }

/* ===================== more UTF-8 (mb_*) ===================== */

static int64_t mb_pos_impl(int argc, Value *argv, bool ci, bool rev, const char *fn) {
    Value h = S(ARG(0)), nd = S(ARG(1));
    if (ci) { h = mb_case(h, 1); nd = mb_case(nd, 1); }
    size_t cnt;
    size_t *o = char_offsets(h, &cnt);
    int64_t off = argc > 2 && ARG(2).t != T_NULL ? phpn_to_int(ARG(2)) : 0;
    if (off > (int64_t)cnt || off < -(int64_t)cnt)
        phpn_throwf(&cls_ValueError, "%s(): Argument #3 ($offset) must be contained in argument #1 ($haystack)", fn);
    if (!rev) {
        if (off < 0) off += (int64_t)cnt;
        int64_t p = find_bytes(h.s->data, h.len, nd.s->data, nd.len, o[off], false);
        if (p < 0) return -1;
        for (size_t i = 0; i <= cnt; i++) if ((int64_t)o[i] == p) return (int64_t)i;
        return -1;
    }
    /* last occurrence: start at or after the offset (offset >= 0), or ending before -offset characters from the end */
    size_t nn;
    char_offsets(nd, &nn);
    int64_t from = off >= 0 ? off : 0, to = (int64_t)cnt - (int64_t)nn;
    if (off < 0 && -off >= (int64_t)nn) to = (int64_t)cnt + off;
    for (int64_t i = to; i >= from; i--) {
        if (i < 0) break;
        if (o[i] + nd.len <= h.len && memcmp(h.s->data + o[i], nd.s->data, nd.len) == 0) return i;
    }
    return -1;
}
PHPN_BUILTIN(mb_stripos) { (void)self_; int64_t r = mb_pos_impl(argc, argv, true, false, "mb_stripos"); return r < 0 ? FALSE_V : phpn_int(r); }
PHPN_BUILTIN(mb_strrpos) { (void)self_; int64_t r = mb_pos_impl(argc, argv, false, true, "mb_strrpos"); return r < 0 ? FALSE_V : phpn_int(r); }
PHPN_BUILTIN(mb_strripos) { (void)self_; int64_t r = mb_pos_impl(argc, argv, true, true, "mb_strripos"); return r < 0 ? FALSE_V : phpn_int(r); }

PHPN_BUILTIN(mb_strstr) {
    (void)self_;
    Value h = S(ARG(0)), nd = S(ARG(1));
    int64_t p = find_bytes(h.s->data, h.len, nd.s->data, nd.len, 0, false);
    if (p < 0) return FALSE_V;
    bool before = argc > 2 && phpn_truthy(ARG(2));
    return before ? phpn_str(h.s->data, (size_t)p) : phpn_str(h.s->data + p, h.len - (size_t)p);
}
/* mb_stristr / mb_strrchr / mb_strrichr: find the character position, then split the original string there */
static Value mb_strstr_impl(int argc, Value *argv, bool ci, bool rev, const char *fn) {
    Value a[2] = { ARG(0), ARG(1) };
    int64_t c = mb_pos_impl(2, a, ci, rev, fn);
    if (c < 0) return FALSE_V;
    Value h = S(ARG(0));
    size_t cnt;
    size_t p = char_offsets(h, &cnt)[c];
    bool before = argc > 2 && phpn_truthy(ARG(2));
    return before ? phpn_str(h.s->data, p) : phpn_str(h.s->data + p, h.len - p);
}
PHPN_BUILTIN(mb_stristr) { (void)self_; return mb_strstr_impl(argc, argv, true, false, "mb_stristr"); }
PHPN_BUILTIN(mb_strrchr) { (void)self_; return mb_strstr_impl(argc, argv, false, true, "mb_strrchr"); }
PHPN_BUILTIN(mb_strrichr) { (void)self_; return mb_strstr_impl(argc, argv, true, true, "mb_strrichr"); }

PHPN_BUILTIN(mb_ord) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    if (s.len == 0) phpn_throwf(&cls_ValueError, "mb_ord(): Argument #1 ($string) must not be empty");
    uint32_t cp;
    size_t adv;
    return html_next_char((const unsigned char *)s.s->data, s.len, 0, &cp, &adv) ? phpn_int(cp) : FALSE_V;
}
PHPN_BUILTIN(mb_chr) {
    (void)self_; (void)argc;
    int64_t c = phpn_to_int(ARG(0));
    if (c < 0 || c > 0x10FFFF || (c >= 0xD800 && c <= 0xDFFF)) return FALSE_V;
    Value out = phpn_str("", 0);
    utf8_put(&out, (uint32_t)c);
    return out;
}

/* display width: East Asian wide/fullwidth characters count 2 (as mbstring) */
static int cp_width(uint32_t c) {
    if ((c >= 0x1100 && c <= 0x115F) || (c >= 0x2E80 && c <= 0x303E) || (c >= 0x3041 && c <= 0x33FF) || (c >= 0x3400 && c <= 0x4DBF)
        || (c >= 0x4E00 && c <= 0x9FFF) || (c >= 0xA000 && c <= 0xA4CF) || (c >= 0xAC00 && c <= 0xD7A3) || (c >= 0xF900 && c <= 0xFAFF)
        || (c >= 0xFE30 && c <= 0xFE4F) || (c >= 0xFF00 && c <= 0xFF60) || (c >= 0xFFE0 && c <= 0xFFE6) || (c >= 0x1F300 && c <= 0x1F64F)
        || (c >= 0x1F900 && c <= 0x1F9FF) || (c >= 0x20000 && c <= 0x3FFFD))
        return 2;
    return 1;
}
PHPN_BUILTIN(mb_strwidth) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    size_t i = 0;
    int64_t w = 0;
    uint32_t cp;
    while (i < s.len) { utf8_decode((const unsigned char *)s.s->data, s.len, &i, &cp); w += cp_width(cp); }
    return phpn_int(w);
}
PHPN_BUILTIN(mb_strimwidth) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t start = phpn_to_int(ARG(1)), width = phpn_to_int(ARG(2));
    Value marker = argc > 3 ? S(ARG(3)) : phpn_str("", 0);
    size_t cnt;
    size_t *o = char_offsets(s, &cnt);
    if (start < 0) start += (int64_t)cnt;
    if (start < 0 || start > (int64_t)cnt) phpn_throwf(&cls_ValueError, "mb_strimwidth(): Argument #2 ($start) is out of range");
    int64_t total = 0;
    uint32_t cp;
    for (size_t k = (size_t)start; k < cnt; k++) { size_t i = o[k]; utf8_decode((const unsigned char *)s.s->data, s.len, &i, &cp); total += cp_width(cp); }
    if (width < 0) width += total;
    if (total <= width) return phpn_str(s.s->data + o[start], s.len - o[start]);
    int64_t mw = 0;
    { size_t i = 0; while (i < marker.len) { utf8_decode((const unsigned char *)marker.s->data, marker.len, &i, &cp); mw += cp_width(cp); } }
    int64_t avail = width - mw, w = 0;
    size_t k = (size_t)start;
    while (k < cnt) {
        size_t i = o[k];
        utf8_decode((const unsigned char *)s.s->data, s.len, &i, &cp);
        if (w + cp_width(cp) > avail) break;
        w += cp_width(cp);
        k++;
    }
    Value out = phpn_str(s.s->data + o[start], o[k] - o[start]);
    return phpn_concat(out, marker);
}

static Value mb_first(Value s, bool upper) {
    s = S(s);
    if (s.len == 0) return s;
    size_t i = 0;
    uint32_t cp;
    utf8_decode((const unsigned char *)s.s->data, s.len, &i, &cp);
    Value out = phpn_str("", 0);
    utf8_put(&out, case_map(cp, upper));
    phpn_str_append_own(&out, s.s->data + i, s.len - i);
    return phpn_str_own_finish(out);
}
PHPN_BUILTIN(mb_ucfirst) { (void)self_; (void)argc; return mb_first(ARG(0), true); }
PHPN_BUILTIN(mb_lcfirst) { (void)self_; (void)argc; return mb_first(ARG(0), false); }

/* mb_trim family (PHP 8.4): Unicode white space, or the given characters */
static bool mb_is_space(uint32_t c) {
    return c == ' ' || (c >= 0x09 && c <= 0x0D) || c == 0x00 || c == 0x85 || c == 0xA0 || c == 0x1680 || (c >= 0x2000 && c <= 0x200A)
        || c == 0x2028 || c == 0x2029 || c == 0x202F || c == 0x205F || c == 0x3000 || c == 0x180E;
}
static Value mb_trim_impl(int argc, Value *argv, int mode) {
    Value s = S(ARG(0));
    Value chars = argc > 1 && ARG(1).t != T_NULL ? S(ARG(1)) : PHPN_NULL;
    size_t cn = 0, *co = chars.t == T_STRING ? char_offsets(chars, &cn) : NULL;
    size_t cnt;
    size_t *o = char_offsets(s, &cnt);
    #define IN_SET(k) ({ size_t i_ = o[k]; uint32_t c_; utf8_decode((const unsigned char *)s.s->data, s.len, &i_, &c_); bool r_ = false; \
        if (!co) r_ = mb_is_space(c_); else for (size_t j_ = 0; j_ < cn && !r_; j_++) r_ = co[j_ + 1] - co[j_] == o[k + 1] - o[k] && memcmp(chars.s->data + co[j_], s.s->data + o[k], o[k + 1] - o[k]) == 0; r_; })
    size_t a = 0, b = cnt;
    if (mode != 2) while (a < b && IN_SET(a)) a++;
    if (mode != 1) while (b > a && IN_SET(b - 1)) b--;
    #undef IN_SET
    return phpn_str(s.s->data + o[a], o[b] - o[a]);
}
PHPN_BUILTIN(mb_trim) { (void)self_; return mb_trim_impl(argc, argv, 0); }
PHPN_BUILTIN(mb_ltrim) { (void)self_; return mb_trim_impl(argc, argv, 1); }
PHPN_BUILTIN(mb_rtrim) { (void)self_; return mb_trim_impl(argc, argv, 2); }

static bool utf8_valid(Value s) {
    size_t i = 0;
    while (i < s.len) {
        uint32_t cp;
        size_t adv;
        if (!html_next_char((const unsigned char *)s.s->data, s.len, i, &cp, &adv)) return false;
        i += adv;
    }
    return true;
}

static int enc_kind(Value e) { /* 0 UTF-8, 1 ISO-8859-1, 2 ASCII, -1 unsupported */
    e = S(e);
    char b[32];
    size_t n = e.len < sizeof b - 1 ? e.len : sizeof b - 1;
    for (size_t i = 0; i < n; i++) b[i] = (char)toupper((unsigned char)e.s->data[i]);
    b[n] = 0;
    if (!strcmp(b, "UTF-8") || !strcmp(b, "UTF8")) return 0;
    if (!strcmp(b, "ISO-8859-1") || !strcmp(b, "LATIN1") || !strcmp(b, "ISO8859-1") || !strcmp(b, "WINDOWS-1252") || !strcmp(b, "CP1252")) return 1;
    if (!strcmp(b, "ASCII") || !strcmp(b, "US-ASCII")) return 2;
    return -1;
}

PHPN_BUILTIN(mb_check_encoding) {
    (void)self_;
    if (argc == 0 || ARG(0).t == T_NULL) return phpn_bool(true);
    int k = argc > 1 && ARG(1).t != T_NULL ? enc_kind(ARG(1)) : 0;
    if (k < 0) phpn_throwf(&cls_ValueError, "mb_check_encoding(): Argument #2 ($encoding) must be a valid encoding (phpn supports UTF-8, ISO-8859-1, ASCII)");
    if (ARG(0).t == T_ARRAY) {
        FOREACH(ARG(0).a, e) {
            Value a[2] = {e->key, argc > 1 ? ARG(1) : PHPN_NULL}, b[2] = {e->val, a[1]};
            if (!phpn_truthy(phpn_b_mb_check_encoding(NULL, 2, a)) || !phpn_truthy(phpn_b_mb_check_encoding(NULL, 2, b))) return phpn_bool(false);
        }
        return phpn_bool(true);
    }
    Value s = S(ARG(0));
    if (k == 1) return phpn_bool(true);
    if (k == 2) { for (uint32_t i = 0; i < s.len; i++) if ((unsigned char)s.s->data[i] > 127) return phpn_bool(false); return phpn_bool(true); }
    return phpn_bool(utf8_valid(s));
}

/* mb_detect_encoding(string, encodings = "ASCII, UTF-8"): the first candidate the string is valid in */
PHPN_BUILTIN(mb_detect_encoding) {
    (void)self_;
    Value s = S(ARG(0));
    Value list = argc > 1 && ARG(1).t != T_NULL ? ARG(1) : phpn_str("ASCII, UTF-8", 12);
    Value names = phpn_arr(4);
    if (list.t == T_ARRAY) { FOREACH(list.a, e) phpn_arr_push(names.a, S(e->val)); }
    else {
        Value l = S(list);
        uint32_t st = 0;
        for (uint32_t i = 0; i <= l.len; i++) {
            if (i == l.len || l.s->data[i] == ',') {
                uint32_t a = st, b = i;
                while (a < b && l.s->data[a] == ' ') a++;
                while (b > a && l.s->data[b - 1] == ' ') b--;
                if (b - a == 4 && strncasecmp(l.s->data + a, "auto", 4) == 0) {  /* mbstring.language neutral: ASCII, UTF-8 */
                    phpn_arr_push(names.a, phpn_str("ASCII", 5));
                    phpn_arr_push(names.a, phpn_str("UTF-8", 5));
                } else if (b > a) phpn_arr_push(names.a, phpn_str(l.s->data + a, b - a));
                st = i + 1;
            }
        }
    }
    bool ascii = true;
    for (uint32_t i = 0; i < s.len; i++) if ((unsigned char)s.s->data[i] > 127) { ascii = false; break; }
    FOREACH(names.a, e) {
        int k = enc_kind(e->val);
        if (k < 0) phpn_throwf(&cls_ValueError, "mb_detect_encoding(): Argument #2 ($encodings) contains invalid encoding \"%.*s\"", (int)e->val.len, e->val.s->data);
        if ((k == 2 && ascii) || (k == 0 && utf8_valid(s)) || k == 1)
            return phpn_str_cstr(k == 0 ? "UTF-8" : k == 1 ? "ISO-8859-1" : "ASCII");
    }
    if (!(argc > 2 && phpn_truthy(ARG(2)))) { /* not strict: the closest candidate (the first one) */
        FOREACH(names.a, e) { int k = enc_kind(e->val); return phpn_str_cstr(k == 0 ? "UTF-8" : k == 1 ? "ISO-8859-1" : "ASCII"); }
    }
    return FALSE_V;
}

/* mb_convert_encoding(string, to, from = UTF-8): UTF-8, ISO-8859-1 (Latin-1) and ASCII */
PHPN_BUILTIN(mb_convert_encoding) {
    (void)self_;
    int to = enc_kind(ARG(1));
    int from = argc > 2 && ARG(2).t != T_NULL ? (ARG(2).t == T_ARRAY ? 0 : enc_kind(ARG(2))) : 0;
    if (to < 0 || from < 0) phpn_throwf(&cls_ValueError, "mb_convert_encoding(): phpn supports only UTF-8, ISO-8859-1 and ASCII");
    if (ARG(0).t == T_ARRAY) {
        Value r = phpn_arr(ARG(0).a->count);
        FOREACH(ARG(0).a, e) { Value a[3] = {e->val, ARG(1), argc > 2 ? ARG(2) : PHPN_NULL}; phpn_arr_set(r.a, e->key, phpn_b_mb_convert_encoding(NULL, 3, a)); }
        return r;
    }
    Value s = S(ARG(0)), out = phpn_str("", 0);
    size_t i = 0;
    while (i < s.len) {
        uint32_t cp;
        size_t adv = 1;
        if (from == 0) { if (!html_next_char((const unsigned char *)s.s->data, s.len, i, &cp, &adv)) cp = '?'; }
        else cp = (unsigned char)s.s->data[i];
        if (from == 2 && cp > 127) cp = '?';
        i += adv;
        if (to == 0) utf8_put(&out, cp);
        else { char c = (char)(cp < (to == 1 ? 256u : 128u) ? cp : '?'); phpn_str_append_own(&out, &c, 1); }
    }
    return phpn_str_own_finish(out);
}

/* ===================== classes ===================== */

PHPN_BUILTIN(get_class_methods) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : phpn_class_lookup(S(ARG(0)).s->data, S(ARG(0)).len, true);
    Value r = phpn_arr((uint32_t)c->n_methods);
    for (int i = 0; i < c->n_methods; i++)
        if (c->methods[i].vis == VIS_PUBLIC && strncmp(c->methods[i].name, "__phpn", 6) != 0 && c->methods[i].name[0] != '$') phpn_arr_push(r.a, phpn_str_cstr(c->methods[i].name));
    return r;
}

PHPN_BUILTIN(class_implements) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    if (!c) return FALSE_V;
    Value r = phpn_arr((uint32_t)c->n_ifaces);
    for (int i = 0; i < c->n_ifaces; i++) { Value n = phpn_str_cstr(c->ifaces[i]->name); phpn_arr_set(r.a, n, n); }
    return r;
}

PHPN_BUILTIN(class_parents) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    if (!c) return FALSE_V;
    Value r = phpn_arr(4);
    for (PClass *p = c->parent; p; p = p->parent) { Value n = phpn_str_cstr(p->name); phpn_arr_set(r.a, n, n); }
    return r;
}

PHPN_BUILTIN(class_uses) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    if (!c) return FALSE_V;
    Value r = phpn_arr(4);
    for (int i = 0; i < c->n_traits; i++) { Value n = phpn_str_cstr(c->traits[i]); phpn_arr_set(r.a, n, n); }
    return r;
}

PHPN_BUILTIN(enum_exists) { (void)self_; Value n = S(ARG(0)); PClass *c = argc > 1 && !phpn_truthy(ARG(1)) ? phpn_class_find(n.s->data, n.len) : phpn_class_lookup(n.s->data, n.len, false); return phpn_bool(c && (c->flags & CLS_ENUM)); }
PHPN_BUILTIN(trait_exists) { (void)self_; Value n = S(ARG(0)); PClass *c = argc > 1 && !phpn_truthy(ARG(1)) ? phpn_class_find(n.s->data, n.len) : phpn_class_lookup(n.s->data, n.len, false); return phpn_bool(c && (c->flags & CLS_TRAIT)); }

PHPN_BUILTIN(spl_object_hash) {
    (void)self_; (void)argc;
    char b[40];
    if (ARG(0).t == T_CLOSURE) {  /* a Closure is an object in PHP: its address (the GC does not move) */
        snprintf(b, sizeof b, "%032llx", (unsigned long long)(uintptr_t)ARG(0).c);
        return phpn_str(b, 32);
    }
    if (ARG(0).t != T_OBJECT) phpn_throwf(&cls_TypeError, "spl_object_hash(): Argument #1 ($object) must be of type object, %s given", phpn_value_name(ARG(0)));
    snprintf(b, sizeof b, "%032x", (unsigned)ARG(0).o->id);
    return phpn_str(b, 32);
}

/* ===================== date ===================== */

static int days_in_month(int m, int y) {
    static const int md[] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
    return md[m - 1] + (m == 2 && ((y % 4 == 0 && y % 100) || y % 400 == 0));
}
PHPN_BUILTIN(cal_days_in_month) {
    (void)self_; (void)argc;
    int64_t m = phpn_to_int(ARG(1)), y = phpn_to_int(ARG(2));
    if (m < 1 || m > 12) phpn_throwf(&cls_ValueError, "cal_days_in_month(): Argument #2 ($month) must be between 1 and 12 (inclusive)");
    return phpn_int(days_in_month((int)m, (int)y));
}

PHPN_BUILTIN(gmmktime) {
    (void)self_;
    time_t now = time(NULL);
    struct tm tm;
    gmtime_r(&now, &tm);
    int64_t f[6] = {tm.tm_hour, tm.tm_min, tm.tm_sec, tm.tm_mon + 1, tm.tm_mday, tm.tm_year + 1900};
    for (int i = 0; i < 6 && i < argc; i++) if (ARG(i).t != T_NULL) f[i] = phpn_to_int(ARG(i));
    /* days from civil (proleptic Gregorian), months/days may overflow as in mktime */
    int64_t y = f[5], m = f[3] - 1;
    y += m >= 0 ? m / 12 : (m - 11) / 12;
    m = ((m % 12) + 12) % 12 + 1;
    int64_t yy = y - (m <= 2), era = (yy >= 0 ? yy : yy - 399) / 400, yoe = yy - era * 400;
    int64_t doy = (153 * (m + (m > 2 ? -3 : 9)) + 2) / 5, doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    int64_t days = era * 146097 + doe - 719468 + (f[4] - 1);
    return phpn_int(days * 86400 + f[0] * 3600 + f[1] * 60 + f[2]);
}

PHPN_BUILTIN(date);
PHPN_BUILTIN(idate) {
    (void)self_;
    Value f = S(ARG(0));
    if (f.len != 1) phpn_throwf(&cls_ValueError, "idate(): Argument #1 ($format) must be one character");
    Value a[2] = {f, argc > 1 && ARG(1).t != T_NULL ? ARG(1) : phpn_int((int64_t)time(NULL))};
    char c = f.s->data[0];
    if (!strchr("BdhHiILmNostUwWyYzZ", c)) phpn_throwf(&cls_ValueError, "idate(): Argument #1 ($format) must be a valid date format character");
    if (c == 'B') { int64_t t = phpn_to_int(a[1]); return phpn_int((((t + 3600) % 86400 + 86400) % 86400) * 10 / 864); }
    return phpn_int(phpn_to_int(phpn_b_date(NULL, 2, a)));
}

/* ===================== files and system ===================== */

static Value file_hash(Value path, int algo, bool raw) {
    Value one[1] = {path};
    Value c = phpn_b_file_get_contents(NULL, 1, one);
    if (c.t != T_STRING) return FALSE_V;
    Value a[2] = {c, phpn_bool(raw)};
    return algo == 0 ? phpn_b_md5(NULL, 2, a) : phpn_b_sha1(NULL, 2, a);
}
PHPN_BUILTIN(md5_file) { (void)self_; return file_hash(ARG(0), 0, argc > 1 && phpn_truthy(ARG(1))); }
PHPN_BUILTIN(sha1_file) { (void)self_; return file_hash(ARG(0), 1, argc > 1 && phpn_truthy(ARG(1))); }
PHPN_BUILTIN(hash_file) {
    (void)self_;
    Value one[1] = {ARG(1)};
    Value c = phpn_b_file_get_contents(NULL, 1, one);
    if (c.t != T_STRING) return FALSE_V;
    Value a[3] = {ARG(0), c, phpn_bool(argc > 2 && phpn_truthy(ARG(2)))};
    return phpn_b_hash(NULL, 3, a);
}
PHPN_BUILTIN(hash_algos) {
    (void)self_; (void)argc; (void)argv;
    Value r = phpn_arr(4);
    phpn_arr_push(r.a, phpn_str_cstr("md5"));
    phpn_arr_push(r.a, phpn_str_cstr("sha1"));
    phpn_arr_push(r.a, phpn_str_cstr("sha256"));
    phpn_arr_push(r.a, phpn_str_cstr("crc32b"));
    phpn_arr_push(r.a, phpn_str_cstr("xxh128"));
    return r;
}

PHPN_BUILTIN(readfile) {
    (void)self_;
    Value one[1] = {ARG(0)};
    Value c = phpn_b_file_get_contents(NULL, 1, one);
    if (c.t != T_STRING) return FALSE_V;
    phpn_echo(c);
    return phpn_int(c.len);
}

PHPN_BUILTIN(tmpfile) {
    (void)self_; (void)argc; (void)argv;
    FILE *fp = phpn_tmpfp();
    return fp ? phpn_res_new(fp, false) : FALSE_V;
}

static Value stat_array(struct stat *st) {
    static const char *keys[] = {"dev", "ino", "mode", "nlink", "uid", "gid", "rdev", "size", "atime", "mtime", "ctime", "blksize", "blocks"};
#ifdef _WIN32
    int64_t v[] = {st->st_dev, st->st_ino, st->st_mode, st->st_nlink, st->st_uid, st->st_gid, st->st_rdev, st->st_size, st->st_atime, st->st_mtime, st->st_ctime, -1, -1};
#else
    int64_t v[] = {(int64_t)st->st_dev, (int64_t)st->st_ino, st->st_mode, (int64_t)st->st_nlink, st->st_uid, st->st_gid, (int64_t)st->st_rdev,
                   (int64_t)st->st_size, (int64_t)st->st_atime, (int64_t)st->st_mtime, (int64_t)st->st_ctime, (int64_t)st->st_blksize, (int64_t)st->st_blocks};
#endif
    Value r = phpn_arr(26);
    for (int i = 0; i < 13; i++) phpn_arr_push(r.a, phpn_int(v[i]));
    for (int i = 0; i < 13; i++) phpn_arr_set(r.a, phpn_str_cstr(keys[i]), phpn_int(v[i]));
    return r;
}
PHPN_BUILTIN(stat) { UPATH("stat");
    (void)self_; (void)argc;
    struct stat st;
    char *p = cstr(ARG(0));
    if (stat(p, &st) != 0) { phpn_warn("stat(): stat failed for %s", p); return FALSE_V; }
    return stat_array(&st);
}
PHPN_BUILTIN(fstat) { USTREAM("fstat");
    (void)self_; (void)argc;
    struct stat st;
    FILE *fp = stream_arg(ARG(0), "fstat");
    fflush(fp);
    if (fstat(fileno(fp), &st) != 0) return FALSE_V;
    return stat_array(&st);
}
PHPN_BUILTIN(fileperms) { UPATH("fileperms");
    (void)self_; (void)argc;
    struct stat st;
    return stat(cstr(ARG(0)), &st) == 0 ? phpn_int(st.st_mode) : FALSE_V;
}
PHPN_BUILTIN(is_link) { UPATH("is_link");
    (void)self_; (void)argc;
#ifdef _WIN32
    (void)argv;
    return phpn_bool(false);
#else
    struct stat st;
    return phpn_bool(lstat(cstr(ARG(0)), &st) == 0 && S_ISLNK(st.st_mode));
#endif
}
PHPN_BUILTIN(clearstatcache) { /* nothing is cached, but the stat cache of user wrappers (lib/stream_wrapper.php) */
    if (us_schemes.t == T_ARRAY) phpn_ustream_call("clearstatcache", argc, argv);
    return PHPN_NULL;
}

/* fileinode(), fileowner(), ...: one stat() field, false (with PHP's warning) when the file does not exist */
static Value stat_field(Value p, const char *fn, int field) {
    struct stat st;
    char *path = cstr(p);
    if (stat(path, &st) != 0) { phpn_warn("%s(): stat failed for %s", fn, path); return FALSE_V; }
    switch (field) {
        case 0: return phpn_int((int64_t)st.st_ino);
        case 1: return phpn_int((int64_t)st.st_uid);
        case 2: return phpn_int((int64_t)st.st_gid);
        case 3: return phpn_int((int64_t)st.st_atime);
        default: return phpn_int((int64_t)st.st_ctime);
    }
}
PHPN_BUILTIN(fileinode) { UPATH("fileinode"); (void)self_; (void)argc; return stat_field(ARG(0), "fileinode", 0); }
PHPN_BUILTIN(fileowner) { UPATH("fileowner"); (void)self_; (void)argc; return stat_field(ARG(0), "fileowner", 1); }
PHPN_BUILTIN(filegroup) { UPATH("filegroup"); (void)self_; (void)argc; return stat_field(ARG(0), "filegroup", 2); }
PHPN_BUILTIN(fileatime) { UPATH("fileatime"); (void)self_; (void)argc; return stat_field(ARG(0), "fileatime", 3); }
PHPN_BUILTIN(filectime) { UPATH("filectime"); (void)self_; (void)argc; return stat_field(ARG(0), "filectime", 4); }
PHPN_BUILTIN(filetype) { UPATH("filetype");
    (void)self_; (void)argc;
    struct stat st;
    char *path = cstr(ARG(0));
#ifdef _WIN32
    if (stat(path, &st) != 0) { phpn_warn("filetype(): Lstat failed for %s", path); return FALSE_V; }
#else
    if (lstat(path, &st) != 0) { phpn_warn("filetype(): Lstat failed for %s", path); return FALSE_V; }
    if (S_ISLNK(st.st_mode)) return phpn_str_cstr("link");
    if (S_ISSOCK(st.st_mode)) return phpn_str_cstr("socket");
    if (S_ISBLK(st.st_mode)) return phpn_str_cstr("block");
#endif
    if (S_ISDIR(st.st_mode)) return phpn_str_cstr("dir");
    if (S_ISREG(st.st_mode)) return phpn_str_cstr("file");
    if (S_ISCHR(st.st_mode)) return phpn_str_cstr("char");
    if (S_ISFIFO(st.st_mode)) return phpn_str_cstr("fifo");
    return phpn_str_cstr("unknown");
}
PHPN_BUILTIN(lstat) { UPATH("lstat");
    (void)self_; (void)argc;
    struct stat st;
    char *p = cstr(ARG(0));
#ifdef _WIN32
    if (stat(p, &st) != 0) { phpn_warn("lstat(): Lstat failed for %s", p); return FALSE_V; }
#else
    if (lstat(p, &st) != 0) { phpn_warn("lstat(): Lstat failed for %s", p); return FALSE_V; }
#endif
    return stat_array(&st);
}
PHPN_BUILTIN(readlink) {
    (void)self_; (void)argc;
    char *p = cstr(ARG(0));
#ifdef _WIN32
    phpn_warn("readlink(): not supported on this platform (%s)", p);
    return FALSE_V;
#else
    char buf[4096];
    ssize_t n = readlink(p, buf, sizeof buf);
    if (n < 0) { phpn_warn("readlink(): %s", strerror(errno)); return FALSE_V; }
    return phpn_str(buf, (size_t)n);
#endif
}
/* symlink(), link(), linkinfo(): ext/standard/link.c (the warning is strerror(errno)) */
static char *path_arg(Value v, const char *fn, int n, const char *pname) {
    Value s = S(phpn_deref(v));
    if (memchr(s.s->data, 0, s.len)) phpn_throwf(&cls_ValueError, "%s(): Argument #%d ($%s) must not contain any null bytes", fn, n, pname);
    return cstr(s);
}
PHPN_BUILTIN(symlink) {
    (void)self_; (void)argc;
    char *target = path_arg(ARG(0), "symlink", 1, "target"), *lnk = path_arg(ARG(1), "symlink", 2, "link");
    if (!*lnk) { phpn_warn("symlink(): No such file or directory"); return FALSE_V; }
#ifdef _WIN32
    (void)target;
    phpn_warn("symlink(): %s", strerror(ENOSYS));
    return FALSE_V;
#else
    if (symlink(target, lnk) != 0) { phpn_warn("symlink(): %s", strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
#endif
}
PHPN_BUILTIN(link) {
    (void)self_; (void)argc;
    char *target = path_arg(ARG(0), "link", 1, "target"), *lnk = path_arg(ARG(1), "link", 2, "link");
    if (!*lnk || !*target) { phpn_warn("link(): No such file or directory"); return FALSE_V; }
#ifdef _WIN32
    phpn_warn("link(): %s", strerror(ENOSYS));
    return FALSE_V;
#else
    if (link(target, lnk) != 0) { phpn_warn("link(): %s", strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
#endif
}
PHPN_BUILTIN(linkinfo) {
    (void)self_; (void)argc;
    char *p = path_arg(ARG(0), "linkinfo", 1, "path");
    if (!*p) phpn_throwf(&cls_ValueError, "linkinfo(): Argument #1 ($path) must not be empty");
    struct stat st;
#ifdef _WIN32
    int rc = stat(p, &st);
#else
    int rc = lstat(p, &st);
#endif
    if (rc != 0) { phpn_warn("linkinfo(): %s", strerror(errno)); return phpn_int(-1); }
    return phpn_int((int64_t)st.st_dev);
}
PHPN_BUILTIN(umask) {
    (void)self_;
    static int cur = -1;
    if (cur < 0) { cur = (int)umask(022); umask((mode_t)cur); }
    int old = cur;
    if (HAS(0)) { cur = (int)(phpn_to_int(ARG(0)) & 0777); umask((mode_t)cur); }
    return phpn_int(old);
}
#ifndef _WIN32
#include <pwd.h>
#include <grp.h>
#include <fnmatch.h>
#endif
/* chown(), chgrp(), lchown(), lchgrp(): a user / group name or id */
static Value chown_impl(int argc, Value *argv, const char *fn, bool group, bool l) {
    (void)argc;
    char *p = path_arg(ARG(0), fn, 1, "filename");
    Value who = phpn_deref(ARG(1));
#ifdef _WIN32
    (void)p; (void)who; (void)group; (void)l;
    return phpn_bool(true);
#else
    long id;
    if (who.t == T_INT) id = (long)who.i;
    else if (who.t == T_STRING) {
        char *nm = cstr(who);
        if (group) { struct group *g = getgrnam(nm); if (!g) { phpn_warn("%s(): Unable to find gid for %s", fn, nm); return FALSE_V; } id = (long)g->gr_gid; }
        else { struct passwd *pw = getpwnam(nm); if (!pw) { phpn_warn("%s(): Unable to find uid for %s", fn, nm); return FALSE_V; } id = (long)pw->pw_uid; }
    } else {
        phpn_throwf(&cls_TypeError, "%s(): Argument #2 ($%s) must be of type string|int, %s given", fn, group ? "group" : "user", phpn_value_name(who));
    }
    int rc = group ? (l ? lchown(p, (uid_t)-1, (gid_t)id) : chown(p, (uid_t)-1, (gid_t)id))
                   : (l ? lchown(p, (uid_t)id, (gid_t)-1) : chown(p, (uid_t)id, (gid_t)-1));
    if (rc != 0) { phpn_warn("%s(): %s", fn, strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
#endif
}
PHPN_BUILTIN(chown) { UPATH("chown"); (void)self_; return chown_impl(argc, argv, "chown", false, false); }
PHPN_BUILTIN(chgrp) { UPATH("chgrp"); (void)self_; return chown_impl(argc, argv, "chgrp", true, false); }
PHPN_BUILTIN(lchown) { UPATH("lchown"); (void)self_; return chown_impl(argc, argv, "lchown", false, true); }
PHPN_BUILTIN(lchgrp) { (void)self_; return chown_impl(argc, argv, "lchgrp", true, true); }
PHPN_BUILTIN(fnmatch) {
    (void)self_;
    char *pat = path_arg(ARG(0), "fnmatch", 1, "pattern");
    char *s = path_arg(ARG(1), "fnmatch", 2, "filename");
    int flags = HAS(2) ? (int)phpn_to_int(ARG(2)) : 0;
    if (strlen(pat) >= 4096) { phpn_warn("fnmatch(): Filename exceeds the maximum allowed length of %d characters", 4096); return FALSE_V; }
    return phpn_bool(fnmatch(pat, s, flags) == 0);
}
PHPN_BUILTIN(is_executable) { UPATH("is_executable");
    (void)self_; (void)argc;
    struct stat st;
    char *p = cstr(ARG(0));
#ifdef _WIN32
    size_t n = strlen(p);
    return phpn_bool(stat(p, &st) == 0 && S_ISREG(st.st_mode) && n > 4 && (strcasecmp(p + n - 4, ".exe") == 0 || strcasecmp(p + n - 4, ".bat") == 0));
#else
    return phpn_bool(stat(p, &st) == 0 && !S_ISDIR(st.st_mode) && access(p, X_OK) == 0);
#endif
}
PHPN_BUILTIN(ftruncate) { USTREAM("ftruncate");
    (void)self_; (void)argc;
    FILE *fp = stream_arg(ARG(0), "ftruncate");
    int64_t size = phpn_to_int(ARG(1));
    if (size < 0) phpn_throwf(&cls_ValueError, "ftruncate(): Argument #2 ($size) must be greater than or equal to 0");
    fflush(fp);
#ifdef _WIN32
    return phpn_bool(_chsize_s(_fileno(fp), size) == 0);
#else
    return phpn_bool(ftruncate(fileno(fp), (off_t)size) == 0);
#endif
}
PHPN_BUILTIN(fpassthru) { USTREAM("fpassthru");
    (void)self_; (void)argc;
    FILE *fp = stream_rarg(ARG(0), "fpassthru");
    char buf[8192];
    size_t n, total = 0;
    while ((n = fread(buf, 1, sizeof buf, fp)) > 0) { phpn_echo(phpn_str(buf, n)); total += n; }
    return phpn_int((int64_t)total);
}

/* stream buffering knobs: phpn streams are C stdio streams with their own buffering */
PHPN_BUILTIN(stream_set_chunk_size) { USTREAM("stream_set_chunk_size"); (void)self_; (void)argc; stream_arg(ARG(0), "stream_set_chunk_size"); return phpn_int(8192); }
PHPN_BUILTIN(stream_set_write_buffer) { USTREAM("stream_set_write_buffer"); (void)self_; (void)argc; stream_arg(ARG(0), "stream_set_write_buffer"); return phpn_int(0); }
PHPN_BUILTIN(stream_set_read_buffer) { USTREAM("stream_set_read_buffer"); (void)self_; (void)argc; stream_arg(ARG(0), "stream_set_read_buffer"); return phpn_int(0); }
PHPN_BUILTIN(stream_is_local) { USTREAM("stream_is_local"); (void)self_; (void)argc; return phpn_bool(true); }
PHPN_BUILTIN(stream_supports_lock) { USTREAM("stream_supports_lock");
    (void)self_; (void)argc;
    Value uri = ARG(0).t == T_RESOURCE ? ARG(0).r->uri : PHPN_NULL;
    return phpn_bool(ARG(0).t == T_RESOURCE && !ARG(0).r->is_std && !(uri.t == T_STRING && uri.len > 6 && memcmp(uri.s->data, "php://", 6) == 0));
}
PHPN_BUILTIN(stream_isatty) { USTREAM("stream_isatty"); (void)self_; (void)argc; FILE *fp = stream_arg(ARG(0), "stream_isatty"); return phpn_bool(isatty(fileno(fp))); }
PHPN_BUILTIN(fsync) { USTREAM("fsync");
    (void)self_; (void)argc;
    FILE *fp = stream_warg(ARG(0), "fsync");
    if (fflush(fp) != 0) return phpn_bool(false);
#if defined(_WIN32) || defined(__EMSCRIPTEN__)
    return phpn_bool(true);
#else
    return phpn_bool(fsync(fileno(fp)) == 0);
#endif
}
PHPN_BUILTIN(stream_copy_to_stream) { if (PHPN_USTREAM(phpn_deref(ARG(0))) || PHPN_USTREAM(phpn_deref(ARG(1)))) return phpn_ustream_call("stream_copy_to_stream", argc, argv);
    (void)self_;
    FILE *in = stream_rarg(ARG(0), "stream_copy_to_stream");
    int64_t max = HAS(2) && ARG(2).t != T_NULL ? phpn_to_int(ARG(2)) : -1;
    if (HAS(3)) fseek(in, (long)phpn_to_int(ARG(3)), SEEK_SET);
    char buf[8192];
    int64_t total = 0;
    while (max < 0 || total < max) {
        size_t want = max < 0 || max - total > (int64_t)sizeof buf ? sizeof buf : (size_t)(max - total);
        size_t n = fread(buf, 1, want, in);
        if (n == 0) break;
        Value a[2] = {ARG(1), phpn_str(buf, n)};
        if (phpn_b_fwrite(NULL, 2, a).t != T_INT) return phpn_bool(false);
        total += (int64_t)n;
    }
    return phpn_int(total);
}
/* stream_get_line($stream, $length, $ending): like fgets, but the ending is any string and is not returned */
PHPN_BUILTIN(stream_get_line) { USTREAM("stream_get_line");
    (void)self_;
    FILE *fp = stream_rarg(ARG(0), "stream_get_line");
    int64_t max = phpn_to_int(ARG(1));
    if (max <= 0) max = 8192;
    Value end = HAS(2) ? S(ARG(2)) : phpn_str("", 0);
    Value out = phpn_str("", 0);
    int c;
    while ((int64_t)out.len < max && (c = fgetc(fp)) != EOF) {
        char ch = (char)c;
        phpn_str_append_own(&out, &ch, 1);
        if (end.len && out.len >= end.len && memcmp(out.s->data + out.len - end.len, end.s->data, end.len) == 0) {
            out.len -= end.len;
            return phpn_str(out.s->data, out.len);
        }
    }
    if (out.len == 0) return FALSE_V;
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(flock) { USTREAM("flock");
    (void)self_; (void)argc;
    FILE *fp = stream_arg(ARG(0), "flock");
#if defined(_WIN32) || defined(__EMSCRIPTEN__)
    (void)fp;
    return phpn_bool(true);
#else
    int op = (int)phpn_to_int(ARG(1)), how = (op & 3) == 1 ? LOCK_SH : (op & 3) == 2 ? LOCK_EX : LOCK_UN;
    if (op & 4) how |= LOCK_NB;
    return phpn_bool(flock(fileno(fp), how) == 0);
#endif
}

/* exec(), shell_exec(), system(), passthru(): /bin/sh -c (cmd.exe on Windows); not available in the browser */
#ifdef _WIN32
#define phpn_popen _popen
#define phpn_pclose _pclose
#else
#define phpn_popen popen
#define phpn_pclose pclose
#endif
static Value run_cmd(Value cmd, int mode, Value *lines, int *status) { /* mode: 0 capture, 1 echo lines (system), 2 echo raw (passthru) */
    fflush(stdout);
    FILE *p = phpn_popen(cstr(cmd), "r");
    if (!p) return FALSE_V;
    Value out = phpn_str("", 0);
    char buf[4096];
    size_t n;
    while ((n = fread(buf, 1, sizeof buf, p)) > 0) {
        if (mode == 2) { phpn_write(buf, n); continue; }
        phpn_str_append_own(&out, buf, n);
    }
    int st = phpn_pclose(p);
#ifndef _WIN32
    if (st != -1 && WIFEXITED(st)) st = WEXITSTATUS(st);
#endif
    if (status) *status = st;
    out = phpn_str_own_finish(out);
    if (lines) {
        uint32_t s0 = 0;
        for (uint32_t i = 0; i <= out.len; i++) {
            if (i == out.len || out.s->data[i] == '\n') {
                if (i == out.len && i == s0) break;
                uint32_t e = i;
                while (e > s0 && (out.s->data[e - 1] == ' ' || out.s->data[e - 1] == '\t' || out.s->data[e - 1] == '\r')) e--;
                phpn_arr_push(lines->a, phpn_str(out.s->data + s0, e - s0));
                s0 = i + 1;
            }
        }
    }
    return out;
}
PHPN_BUILTIN(shell_exec) {
    (void)self_; (void)argc;
    Value r = run_cmd(ARG(0), 0, NULL, NULL);
    if (r.t == T_STRING && r.len == 0) return PHPN_NULL;
    return r;
}
/* __exec(cmd, mode): [output|false, lines, exit status] — exec()/system()/passthru() with their by-reference
   parameters are in lib/std.php; mode 0 captures, 1 also echoes (system), 2 echoes raw output only (passthru) */
PHPN_BUILTIN(__exec) {
    (void)self_; (void)argc;
    int mode = (int)phpn_to_int(ARG(1));
    Value lines = phpn_arr(8);
    int st = -1;
    Value r = run_cmd(ARG(0), mode == 2 ? 2 : 0, mode == 2 ? NULL : &lines, &st);
    if (mode == 1 && r.t == T_STRING) phpn_echo(r);
    Value res = phpn_arr(3);
    phpn_arr_push(res.a, r);
    phpn_arr_push(res.a, lines);
    phpn_arr_push(res.a, phpn_int(st));
    return res;
}

PHPN_BUILTIN(php_sapi_name) { (void)self_; (void)argc; (void)argv; return phpn_str("cli", 3); }
/* the version string is PHP_VERSION in src/Compiler/Builtins.php */
PHPN_BUILTIN(phpversion) { (void)self_; return argc > 0 && argv[0].t != T_NULL ? FALSE_V : phpn_str_cstr("8.6.0"); }
PHPN_BUILTIN(php_uname) {
    (void)self_;
    char mode = argc > 0 && ARG(0).t == T_STRING && ARG(0).len ? ARG(0).s->data[0] : 'a';
#if defined(_WIN32)
    const char *sys = "Windows NT", *rel = "", *mach = "x86_64";
    char host[256] = "localhost";
#else
    struct utsname u;
    char host[256] = "localhost";
    const char *sys = "Unknown", *rel = "", *mach = "", *ver = "";
    if (uname(&u) == 0) { sys = u.sysname; rel = u.release; mach = u.machine; ver = u.version; snprintf(host, sizeof host, "%s", u.nodename); }
#endif
    switch (mode) {
    case 's': return phpn_str_cstr(sys);
    case 'n': return phpn_str_cstr(host);
    case 'r': return phpn_str_cstr(rel);
    case 'm': return phpn_str_cstr(mach);
#if !defined(_WIN32)
    case 'v': return phpn_str_cstr(ver);
    default: {
        char b[1024];
        snprintf(b, sizeof b, "%s %s %s %s %s", sys, host, rel, ver, mach);
        return phpn_str_cstr(b);
    }
#else
    default: {
        char b[512];
        snprintf(b, sizeof b, "%s %s %s %s", sys, host, rel, mach);
        return phpn_str_cstr(b);
    }
#endif
    }
}
PHPN_BUILTIN(gethostname) {
    (void)self_; (void)argc; (void)argv;
#ifdef _WIN32
    const char *h = getenv("COMPUTERNAME");
    return h ? phpn_str_cstr(h) : FALSE_V;
#else
    char b[256];
    if (gethostname(b, sizeof b) != 0) return FALSE_V;
    b[sizeof b - 1] = 0;
    return phpn_str_cstr(b);
#endif
}

/* error_log(message): to stderr (message_type 3: append to the file in the 3rd argument) */
PHPN_BUILTIN(error_log) {
    (void)self_;
    Value m = S(ARG(0));
    if (argc > 2 && phpn_to_int(ARG(1)) == 3) {
        FILE *f = fopen(cstr(ARG(2)), "ab");
        if (!f) return FALSE_V;
        fwrite(m.s->data, 1, m.len, f);
        fclose(f);
        return phpn_bool(true);
    }
    fflush(stdout);
    fwrite(m.s->data, 1, m.len, stderr);
    fputc('\n', stderr);
    fflush(stderr);
    return phpn_bool(true);
}

/* error_reporting(): runtime/ob.c */

/* json_validate(): runtime/json.c */

/* ===================== dynamic include / eval() =====================
 * The compiler turns every file a dynamic include may load, and every eval() code known at build time, into a
 * function that takes the caller's variables (PhpnScope) and lists them in phpn_inc_table / phpn_eval_table. */

Value *phpn_scope_var(PhpnScope *sc, const char *name) {
    for (int i = 0; i < sc->n; i++) if (strcmp(sc->names[i], name) == 0) return sc->ptrs[i];
    Value *d = phpn_dynvar_hook ? phpn_dynvar_hook(sc, name, strlen(name), true) : NULL;
    return d ? d : phpn_box();
}

Value phpn_scope_this(PhpnScope *sc) {
    if (sc->self.t != T_OBJECT) phpn_throwf(&cls_Error, "Using $this when not in object context");
    return sc->self;
}

/* "/a/./b//c/../d" -> "/a/b/d"; backslashes count as slashes (Windows paths) */
static size_t inc_norm(const char *in, size_t n, char *out, size_t cap) {
    size_t o = 0;
    for (size_t i = 0; i < n && o + 1 < cap; i++) {
        char c = in[i] == '\\' ? '/' : in[i];
        if (c == '/' && o > 0 && out[o - 1] == '/') continue;
        out[o++] = c;
        if (c == '/' || i + 1 == n) {
            /* the segment that just ended: "." is dropped, ".." drops the one before it */
            size_t end = c == '/' ? o - 1 : o, st = end;
            while (st > 0 && out[st - 1] != '/') st--;
            if (end - st == 1 && out[st] == '.') o = st;
            else if (end - st == 2 && out[st] == '.' && out[st + 1] == '.' && st > 1) {
                size_t prev = st - 1;
                while (prev > 0 && out[prev - 1] != '/') prev--;
                o = prev;
            }
        }
    }
    if (o > 1 && out[o - 1] == '/') o--;
    out[o] = 0;
    return o;
}

/* the table's paths, normalized once (a program with packages has thousands; Blade includes a file per view render) */
static char **inc_norms;
static size_t *inc_norm_lens;

static int inc_lookup(const char *norm) {
    if (!inc_norms && phpn_inc_table_len > 0) {
        char **ns = malloc(sizeof(char *) * (size_t)phpn_inc_table_len);
        size_t *ls = malloc(sizeof(size_t) * (size_t)phpn_inc_table_len);
        char b[PATH_MAX];
        for (int i = 0; i < phpn_inc_table_len; i++) {
            const char *p = phpn_inc_table[i].path;
            ls[i] = inc_norm(p, strlen(p), b, sizeof b);
            ns[i] = malloc(ls[i] + 1);
            memcpy(ns[i], b, ls[i] + 1);
        }
        inc_norm_lens = ls;
        inc_norms = ns;
    }
    size_t n = strlen(norm);
    for (int i = 0; i < phpn_inc_table_len; i++)
        if (inc_norm_lens[i] == n && memcmp(norm, inc_norms[i], n) == 0) return i;
    return -1;
}

static int inc_find(const char *path, size_t len) {
    char a[PATH_MAX], r[PATH_MAX];
    inc_norm(path, len, a, sizeof a);
    int i = inc_lookup(a);
    if (i < 0 && realpath(a, r)) {   /* through symbolic links */
        inc_norm(r, strlen(r), a, sizeof a);
        i = inc_lookup(a);
    }
    return i;
}

static bool inc_absolute(const char *p, size_t n) {
    return (n > 0 && (p[0] == '/' || p[0] == '\\')) || (n > 2 && p[1] == ':' && (p[2] == '/' || p[2] == '\\'));
}

/* the unit for a path as include resolves it: absolute, else against the working directory, then the including file's directory */
static int inc_resolve(const char *p, size_t n, const char *from) {
    if (n == 0 || n >= PATH_MAX - 1) return -1;
    if (inc_absolute(p, n)) return inc_find(p, n);
    char buf[PATH_MAX * 2];
    char cwd[PATH_MAX];
    if (getcwd(cwd, sizeof cwd)) {
        int k = snprintf(buf, sizeof buf, "%s/%.*s", cwd, (int)n, p);
        int i = k > 0 && k < PATH_MAX ? inc_find(buf, (size_t)k) : -1;
        if (i >= 0) return i;
    }
    const char *slash = from ? strrchr(from, '/') : NULL;
    if (slash) {
        int k = snprintf(buf, sizeof buf, "%.*s/%.*s", (int)(slash - from), from, (int)n, p);
        if (k > 0 && k < PATH_MAX) return inc_find(buf, (size_t)k);
    }
    return -1;
}

bool phpn_inc_compiled(const char *path, size_t len) {
    return len > 0 && len < PATH_MAX - 1 && inc_absolute(path, len) && inc_find(path, len) >= 0;
}

Value phpn_include_dyn(Value path, int kind, const char *from, PhpnScope *sc) {
    static const char *const names[] = {"include", "include_once", "require", "require_once"};
    Value p = phpn_to_str(path);
    const char *fn = names[kind & 3];
    if (memchr(p.s->data, 0, p.len)) phpn_throwf(&cls_ValueError, "%s(): Argument #1 ($filename) must not contain any null bytes", fn);
    int i = inc_resolve(p.s->data, p.len, from);
    if (i >= 0) {
        const PIncEntry *e = &phpn_inc_table[i];
        if ((kind & 1) && e->once && *e->once) return phpn_bool(true);
        if (e->once) *e->once = true;
        return e->fn(sc);
    }
    struct stat st;
    bool exists = p.len > 0 && stat(p.s->data, &st) == 0 && S_ISREG(st.st_mode);
    if (exists && phpn_include_file_hook) return phpn_include_file_hook(p, kind, sc);  /* the eval() interpreter */
    if (exists) {
        /* on disk, but phpn compiles the files an include can load at build time */
        const char *why = "the file was not compiled into the program: phpn compiles the files a dynamic include can load at "
                          "build time; list it in phpn.json \"extra\": {\"phpn\": {\"include\": [...]}}";
        if (kind >= 2) phpn_throwf(&cls_Error, "Failed opening required '%.*s' (%s)", (int)p.len, p.s->data, why);
        phpn_warn("%s(): Failed opening '%.*s' for inclusion (%s)", fn, (int)p.len, p.s->data, why);
        return phpn_bool(false);
    }
    if (p.len == 0) phpn_throwf(&cls_ValueError, "Path must not be empty");
    phpn_warn("%s(): Failed to open stream: No such file or directory", fn);
    if (kind >= 2) phpn_throwf(&cls_Error, "Failed opening required '%.*s' (include_path='.:/usr/share/php')", (int)p.len, p.s->data);
    phpn_warn("%s(): Failed opening '%.*s' for inclusion (include_path='.:/usr/share/php')", fn, (int)p.len, p.s->data);
    return phpn_bool(false);
}

/* ---- eval(): code compiled in at build time, matched exactly or up to the names of the classes it declares ---- */

static bool ev_ident(unsigned char c) { return isalnum(c) || c == '_' || c >= 0x80; }

/* names declared by `class|interface|trait Name` in PHP code, outside strings and comments, in order of appearance
 * (BuildHooks::evalSkeleton is the same at build time) */
static int ev_decls(const char *s, size_t n, const char **name, size_t *nlen, int max) {
    int k = 0;
    size_t i = 0;
    bool php = true;
    while (i < n) {
        if (!php) {
            size_t j = i;
            while (j + 1 < n && !(s[j] == '<' && s[j + 1] == '?')) j++;
            if (j + 1 >= n) break;
            i = j + 2;
            if (i + 3 <= n && strncasecmp(s + i, "php", 3) == 0) i += 3;
            else if (i < n && s[i] == '=') i++;
            php = true;
            continue;
        }
        char c = s[i];
        if (c == '\'' || c == '"' || c == '`') {
            for (i++; i < n && s[i] != c; i++) if (s[i] == '\\') i++;
            i++;
        } else if (c == '?' && i + 1 < n && s[i + 1] == '>') {
            php = false;
            i += 2;
        } else if ((c == '#' && !(i + 1 < n && s[i + 1] == '[')) || (c == '/' && i + 1 < n && s[i + 1] == '/')) {
            while (i < n && s[i] != '\n' && !(s[i] == '?' && i + 1 < n && s[i + 1] == '>')) i++;
        } else if (c == '/' && i + 1 < n && s[i + 1] == '*') {
            for (i += 2; i + 1 < n && !(s[i] == '*' && s[i + 1] == '/'); i++);
            i += 2;
        } else if (ev_ident((unsigned char)c)) {
            size_t st = i;
            while (i < n && ev_ident((unsigned char)s[i])) i++;
            size_t len = i - st;
            bool kw = (len == 5 && strncasecmp(s + st, "class", 5) == 0) || (len == 9 && strncasecmp(s + st, "interface", 9) == 0)
                || (len == 5 && strncasecmp(s + st, "trait", 5) == 0);
            size_t b = st;
            while (b > 0 && isspace((unsigned char)s[b - 1])) b--;
            bool member = b > 0 && (s[b - 1] == ':' || s[b - 1] == '>' || s[b - 1] == '$');
            if (kw && !member && i < n && isspace((unsigned char)s[i])) {
                size_t j = i;
                while (j < n && isspace((unsigned char)s[j])) j++;
                size_t ns = j;
                while (j < n && ev_ident((unsigned char)s[j])) j++;
                size_t nl = j - ns;
                bool reserved = (nl == 7 && strncasecmp(s + ns, "extends", 7) == 0) || (nl == 10 && strncasecmp(s + ns, "implements", 10) == 0);
                if (nl > 0 && !isdigit((unsigned char)s[ns]) && !reserved && k < max) {
                    bool dup = false;
                    for (int q = 0; q < k; q++) dup = dup || (nlen[q] == nl && memcmp(name[q], s + ns, nl) == 0);
                    if (!dup) { name[k] = s + ns; nlen[k] = nl; k++; }
                }
                i = j;
            }
        } else {
            i++;
        }
    }
    return k;
}

/* the code with each declared name (as a whole identifier) replaced by "\1<index>\1" */
static Value ev_skeleton(const char *s, size_t n, const char **name, const size_t *nlen, int k) {
    Value out = phpn_str("", 0);
    size_t i = 0, run = 0;
    while (i < n) {
        if (!ev_ident((unsigned char)s[i])) { i++; continue; }
        size_t st = i;
        while (i < n && ev_ident((unsigned char)s[i])) i++;
        int hit = -1;
        if (!isdigit((unsigned char)s[st]))
            for (int q = 0; q < k && hit < 0; q++) if (nlen[q] == i - st && memcmp(name[q], s + st, nlen[q]) == 0) hit = q;
        if (hit < 0) continue;
        if (st > run) phpn_str_append_own(&out, s + run, st - run);
        char tag[16];
        int tl = snprintf(tag, sizeof tag, "\001%d\001", hit);
        phpn_str_append_own(&out, tag, (size_t)tl);
        run = i;
    }
    if (n > run) phpn_str_append_own(&out, s + run, n - run);
    return out;
}

Value phpn_eval_dyn(Value code, PhpnScope *sc) {
    Value c = phpn_to_str(code);
    for (int i = 0; i < phpn_eval_table_len; i++) {
        const PEvalEntry *e = &phpn_eval_table[i];
        if (e->len == c.len && memcmp(e->code, c.s->data, c.len) == 0) return e->fn(sc);
    }
    const char *name[32];
    size_t nlen[32];
    int k = phpn_eval_table_len ? ev_decls(c.s->data, c.len, name, nlen, 32) : 0;
    if (k > 0) {
        Value sk = ev_skeleton(c.s->data, c.len, name, nlen, k);
        for (int i = 0; i < phpn_eval_table_len; i++) {
            const PEvalEntry *e = &phpn_eval_table[i];
            if (e->n_classes != k || e->skel_len != sk.len || memcmp(e->skel, sk.s->data, sk.len) != 0) continue;
            /* the same code declaring other class names: those names become aliases of the compiled classes */
            for (int q = 0; q < k; q++) {
                PClass *cls = phpn_class_find(e->classes[q], strlen(e->classes[q]));
                if (cls && !phpn_class_find(name[q], nlen[q])) phpn_class_alias_add(name[q], nlen[q], cls);
            }
            return e->fn(sc);
        }
    }
    if (phpn_eval_hook) return phpn_eval_hook(code, sc);
    phpn_throwf(&cls_Error, "eval(): this code was not compiled into the program. phpn compiles ahead of time, so eval() runs "
                            "only code known at build time: a constant string, or code a build hook produced (such as twig "
                            "templates); see docs/language/eval-include.md");
}

Value (*phpn_eval_hook)(Value code, PhpnScope *sc);
Value (*phpn_include_file_hook)(Value path, int kind, PhpnScope *sc);
/* variables a compiled scope does not declare (made by extract() for a dynamically included file, or by interpreted
 * code): the scope's variable named "" holds them (name => reference). CodeGen::collectScope() declares it in every
 * scope with a dynamic include or eval(), so `extract($data); include $view;` works without the interpreter too */
Value *phpn_scope_dynvar(PhpnScope *sc, const char *name, size_t len, bool create) {
    if (!sc || len == 0) return NULL;
    for (int i = 0; i < sc->n; i++) {
        if (sc->names[i][0]) continue;
        Value *tab = sc->ptrs[i];
        if (tab->t != T_ARRAY) {
            if (!create) return NULL;
            *tab = phpn_arr(4);
        }
        Value key = phpn_str(name, len);
        Value *hit = phpn_arr_lookup(tab->a, key);
        if (hit) return hit; /* a reference: phpn_arr_lookup() gives its box */
        if (!create) return NULL;
        Value *box = phpn_box();
        phpn_arr_set(tab->a, key, phpn_mkref(box));
        return box;
    }
    return NULL;
}

Value *(*phpn_dynvar_hook)(PhpnScope *sc, const char *name, size_t len, bool create) = phpn_scope_dynvar;
PClosure *(*phpn_func_hook)(const char *name, size_t len);
bool (*phpn_class_const_hook)(PClass *cls, const char *name, Value *out);

/* extract($array, $flags, $prefix): the compiler passes every variable of the scope (they are all known at compile
 * time); a key naming none of them would create a variable the code never reads, so it only counts */
static bool ex_valid(const char *s, size_t n) {
    if (n == 0 || isdigit((unsigned char)s[0])) return false;
    for (size_t i = 0; i < n; i++) if (!ev_ident((unsigned char)s[i])) return false;
    return !(n == 4 && memcmp(s, "this", 4) == 0);
}

Value phpn_extract(Value arr, Value flagsV, Value prefix, PhpnScope *sc) {
    if (arr.t != T_ARRAY) phpn_throwf(&cls_TypeError, "extract(): Argument #1 ($array) must be of type array, %s given", phpn_value_name(arr));
    int64_t flags = phpn_to_int(flagsV);
    if (flags & 256) phpn_throwf(&cls_Error, "extract(): EXTR_REFS is not supported by phpn");
    if (flags < 0 || flags > 6) phpn_throwf(&cls_ValueError, "extract(): Argument #2 ($flags) must be a valid extract type");
    Value pre = prefix.t == T_NULL ? phpn_str("", 0) : phpn_to_str(prefix);
    if (flags >= 2 && flags <= 5 && prefix.t == T_NULL)
        phpn_throwf(&cls_ValueError, "extract(): Argument #3 ($prefix) is required when using this extract type");
    int64_t count = 0;
    char name[256];
    FOREACH(arr.a, e) {
        Value k = e->key.t == T_STRING ? e->key : phpn_to_str(e->key);
        bool numeric = e->key.t != T_STRING;
        if (k.len >= sizeof name - pre.len - 2) continue;
        Value *slot = NULL;
        for (int i = 0; i < sc->n && !numeric; i++)
            if (strlen(sc->names[i]) == k.len && memcmp(sc->names[i], k.s->data, k.len) == 0) slot = sc->ptrs[i];
        bool exists = slot && slot->t != T_NULL && slot->t != T_UNDEF;
        bool prefixed = flags == 3 || (flags == 2 && exists) || (flags == 5 && exists) || (flags == 4 && (numeric || !ex_valid(k.s->data, k.len)));
        if ((flags == 6 || flags == 5) && !exists) continue;
        if (flags == 1 && exists) continue;
        size_t n;
        if (prefixed) n = (size_t)snprintf(name, sizeof name, "%.*s_%.*s", (int)pre.len, pre.s->data, (int)k.len, k.s->data);
        else if (numeric) continue;
        else { memcpy(name, k.s->data, k.len); n = k.len; name[n] = 0; }
        if (!ex_valid(name, n)) continue;
        if (prefixed) {
            slot = NULL;
            for (int i = 0; i < sc->n; i++)
                if (strlen(sc->names[i]) == n && memcmp(sc->names[i], name, n) == 0) slot = sc->ptrs[i];
        }
        if (!slot && phpn_dynvar_hook) slot = phpn_dynvar_hook(sc, name, n, true);
        if (slot) phpn_assign(slot, phpn_copy(phpn_deref(e->val)));
        count++;
    }
    return phpn_int(count);
}
