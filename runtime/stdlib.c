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
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <strings.h>
#include <sys/stat.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>
#include <wctype.h>

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)
#define FOREACH(A_, E_) for (PEntry *E_ = (A_)->e, *E_##_end = (A_)->e + (A_)->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

/* convert a string to a C string (NUL-terminated) */
static char *cstr(Value v) {
    v = S(v);
    char *p = phpn_alloc_atomic(v.len + 1);
    memcpy(p, v.s->data, v.len);
    p[v.len] = 0;
    return p;
}

static Value arr_arg(Value v, const char *fn, int n) {
    if (v.t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s(): Argument #%d must be of type array, %s given", fn, n, phpn_type_name(v));
    return v;
}

/* ===================== resources ===================== */

static uint32_t next_res_id = 1;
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

static void init_std(void) {
    if (res_in.t == T_RESOURCE) return;
    /* roots first: otherwise the GC on the next allocation would collect the previous resource */
    phpn_gc_add_root(&res_in, sizeof(Value));
    phpn_gc_add_root(&res_out, sizeof(Value));
    phpn_gc_add_root(&res_err, sizeof(Value));
    res_in = phpn_res_new(stdin, true);
    res_out = phpn_res_new(stdout, true);
    res_err = phpn_res_new(stderr, true);
}
Value phpn_res_stdin(void) { init_std(); return res_in; }
Value phpn_res_stdout(void) { init_std(); return res_out; }
Value phpn_res_stderr(void) { init_std(); return res_err; }

static FILE *stream_arg(Value v, const char *fn) {
    if (v.t != T_RESOURCE) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($stream) must be of type resource, %s given", fn, phpn_type_name(v));
    if (v.r->closed) phpn_throwf(&cls_TypeError, "%s(): supplied resource is not a valid stream resource", fn);
    if (v.r->fp == stdin) fflush(stdout); /* show output before an interactive prompt */
    if (!v.r->fp) phpn_throwf(&cls_TypeError, "%s(): supplied resource is not a valid stream resource", fn);
    return v.r->fp;
}
/* for writing: a separate (unbuffered) FILE for sockets */
static FILE *stream_warg(Value v, const char *fn) {
    FILE *fp = stream_arg(v, fn);
    return v.r->wfp ? v.r->wfp : fp;
}

PHPN_BUILTIN(fopen) {
    (void)self_; (void)argc;
    char *path = cstr(ARG(0)), *mode = cstr(ARG(1));
    FILE *fp;
    if (strcmp(path, "php://stdin") == 0) return phpn_res_stdin();
    if (strcmp(path, "php://stdout") == 0 || strcmp(path, "php://output") == 0) return phpn_res_stdout();
    if (strcmp(path, "php://stderr") == 0) return phpn_res_stderr();
    if (strcmp(path, "php://memory") == 0 || strcmp(path, "php://temp") == 0) fp = tmpfile();
    else fp = fopen(path, mode);
    if (!fp) {
        phpn_warn("fopen(%s): Failed to open stream: %s", path, strerror(errno));
        return FALSE_V;
    }
    return phpn_res_new(fp, false);
}

PHPN_BUILTIN(fclose) {
    (void)self_; (void)argc;
    if (ARG(0).t == T_RESOURCE && ARG(0).r->kind == RES_SERVER && !ARG(0).r->closed) {
        close(ARG(0).r->fd);
        ARG(0).r->closed = true;
        return phpn_bool(true);
    }
    FILE *fp = stream_arg(ARG(0), "fclose");
    if (ARG(0).r->wfp) fclose(ARG(0).r->wfp);
    if (!ARG(0).r->is_std) fclose(fp);
    ARG(0).r->closed = true;
    return phpn_bool(true);
}

PHPN_BUILTIN(fgets) {
    (void)self_;
    FILE *fp = stream_arg(ARG(0), "fgets");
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

PHPN_BUILTIN(fgetc) {
    (void)self_; (void)argc;
    int c = fgetc(stream_arg(ARG(0), "fgetc"));
    if (c == EOF) return FALSE_V;
    char ch = (char)c;
    return phpn_str(&ch, 1);
}

PHPN_BUILTIN(fread) {
    (void)self_; (void)argc;
    FILE *fp = stream_arg(ARG(0), "fread");
    int64_t n = phpn_to_int(ARG(1));
    if (n <= 0) phpn_throwf(&cls_ValueError, "fread(): Argument #2 ($length) must be greater than 0");
    char *d;
    Value r = phpn_str_alloc((size_t)n, &d);
    size_t got = ARG(0).r->kind == RES_SOCKET ? phpn_sock_read(ARG(0).r, d, (size_t)n) : fread(d, 1, (size_t)n, fp);
    return phpn_str(d, got);
}

PHPN_BUILTIN(fwrite) {
    (void)self_;
    FILE *fp = stream_warg(ARG(0), "fwrite");
    Value s = S(ARG(1));
    size_t n = s.len;
    if (HAS(2)) { int64_t l = phpn_to_int(ARG(2)); if (l >= 0 && (size_t)l < n) n = (size_t)l; }
    size_t w = fwrite(s.s->data, 1, n, fp);
    if (fp == stderr) fflush(stderr);
    return phpn_int((int64_t)w);
}

PHPN_BUILTIN(feof) {
    (void)self_; (void)argc;
    FILE *fp = stream_arg(ARG(0), "feof");
    if (ARG(0).r->kind == RES_SOCKET) return phpn_bool(feof(fp)); /* don't block on a socket */
    int c = fgetc(fp);
    if (c == EOF) return phpn_bool(true);
    ungetc(c, fp);
    return phpn_bool(false);
}

PHPN_BUILTIN(fflush) { (void)self_; (void)argc; return phpn_bool(fflush(stream_warg(ARG(0), "fflush")) == 0); }
PHPN_BUILTIN(rewind) { (void)self_; (void)argc; rewind(stream_arg(ARG(0), "rewind")); return phpn_bool(true); }
PHPN_BUILTIN(ftell) { (void)self_; (void)argc; return phpn_int(ftell(stream_arg(ARG(0), "ftell"))); }
PHPN_BUILTIN(fseek) {
    (void)self_;
    int whence = HAS(2) ? (int)phpn_to_int(ARG(2)) : SEEK_SET;
    return phpn_int(fseek(stream_arg(ARG(0), "fseek"), (long)phpn_to_int(ARG(1)), whence) == 0 ? 0 : -1);
}

PHPN_BUILTIN(stream_get_contents) {
    (void)self_; (void)argc;
    FILE *fp = stream_arg(ARG(0), "stream_get_contents");
    Value out = phpn_str("", 0);
    char buf[8192];
    size_t n;
    while ((n = fread(buf, 1, sizeof buf, fp)) > 0) phpn_concat_assign(&out, phpn_str(buf, n));
    return out;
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

PHPN_BUILTIN(file_get_contents) {
    (void)self_; (void)argc;
    char *path = cstr(ARG(0));
    FILE *fp = strcmp(path, "php://stdin") == 0 ? stdin : fopen(path, "rb");
    if (!fp) {
        phpn_warn("file_get_contents(%s): Failed to open stream: %s", path, strerror(errno));
        return FALSE_V;
    }
    Value out = phpn_str("", 0);
    char buf[65536];
    size_t n;
    while ((n = fread(buf, 1, sizeof buf, fp)) > 0) phpn_concat_assign(&out, phpn_str(buf, n));
    if (fp != stdin) fclose(fp);
    return out;
}

PHPN_BUILTIN(file_put_contents) {
    (void)self_;
    char *path = cstr(ARG(0));
    int64_t flags = HAS(2) ? phpn_to_int(ARG(2)) : 0;
    FILE *fp = fopen(path, (flags & 8) ? "ab" : "wb");
    if (!fp) {
        phpn_warn("file_put_contents(%s): Failed to open stream: %s", path, strerror(errno));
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

PHPN_BUILTIN(file_exists) { (void)self_; (void)argc; struct stat st; return phpn_bool(stat_of(ARG(0), &st)); }
PHPN_BUILTIN(is_file) { (void)self_; (void)argc; struct stat st; return phpn_bool(stat_of(ARG(0), &st) && S_ISREG(st.st_mode)); }
PHPN_BUILTIN(is_dir) { (void)self_; (void)argc; struct stat st; return phpn_bool(stat_of(ARG(0), &st) && S_ISDIR(st.st_mode)); }
PHPN_BUILTIN(is_readable) { (void)self_; (void)argc; return phpn_bool(access(cstr(ARG(0)), R_OK) == 0); }
PHPN_BUILTIN(is_writable) { (void)self_; (void)argc; return phpn_bool(access(cstr(ARG(0)), W_OK) == 0); }
PHPN_BUILTIN(filesize) {
    (void)self_; (void)argc;
    struct stat st;
    if (!stat_of(ARG(0), &st)) { phpn_warn("filesize(): stat failed"); return FALSE_V; }
    return phpn_int((int64_t)st.st_size);
}
PHPN_BUILTIN(filemtime) { (void)self_; (void)argc; struct stat st; return stat_of(ARG(0), &st) ? phpn_int((int64_t)st.st_mtime) : FALSE_V; }

static int mkdir_p(char *path, mode_t mode) {
    for (char *p = path + 1; *p; p++) {
        if (*p == '/') { *p = 0; mkdir(path, mode); *p = '/'; }
    }
    return mkdir(path, mode);
}

PHPN_BUILTIN(mkdir) {
    (void)self_;
    char *path = cstr(ARG(0));
    mode_t mode = HAS(1) ? (mode_t)phpn_to_int(ARG(1)) : 0777;
    bool rec = HAS(2) && phpn_truthy(ARG(2));
    int r = rec ? mkdir_p(path, mode) : mkdir(path, mode);
    if (r != 0) { phpn_warn("mkdir(): %s", strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
}
PHPN_BUILTIN(rmdir) { (void)self_; (void)argc; return phpn_bool(rmdir(cstr(ARG(0))) == 0); }
PHPN_BUILTIN(unlink) {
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
    if (rc != 0) { phpn_warn("unlink(%s): %s", p, strerror(errno)); return FALSE_V; }
    return phpn_bool(true);
}
PHPN_BUILTIN(rename) { (void)self_; (void)argc; return phpn_bool(rename(cstr(ARG(0)), cstr(ARG(1))) == 0); }
PHPN_BUILTIN(copy) {
    (void)self_; (void)argc;
    Value c = phpn_b_file_get_contents(NULL, 1, argv);
    if (c.t != T_STRING) return FALSE_V;
    Value a[2] = {ARG(1), c};
    return phpn_bool(phpn_b_file_put_contents(NULL, 2, a).t == T_INT);
}
PHPN_BUILTIN(touch) {
    (void)self_; (void)argc;
    FILE *f = fopen(cstr(ARG(0)), "ab");
    if (!f) return FALSE_V;
    fclose(f);
    return phpn_bool(true);
}

static int cmpstr(const void *a, const void *b) { return strcmp(*(char *const *)a, *(char *const *)b); }

PHPN_BUILTIN(scandir) {
    (void)self_;
    char *path = cstr(ARG(0));
    DIR *d = opendir(path);
    if (!d) { phpn_warn("scandir(%s): Failed to open directory: %s", path, strerror(errno)); return FALSE_V; }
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
    (void)self_; (void)argc;
    Value p = S(ARG(0));
    const char *d = p.s->data;
    int64_t n = p.len;
    Value r = phpn_arr(4);
    int64_t slash = n - 1;
    while (slash >= 0 && d[slash] != '/') slash--;
    if (slash >= 0) phpn_arr_set(r.a, phpn_str_cstr("dirname"), slash == 0 ? phpn_str("/", 1) : phpn_str(d, (size_t)slash));
    else phpn_arr_set(r.a, phpn_str_cstr("dirname"), phpn_str(".", 1));
    Value base = phpn_str(d + slash + 1, (size_t)(n - slash - 1));
    phpn_arr_set(r.a, phpn_str_cstr("basename"), base);
    int64_t dot = base.len - 1;
    while (dot >= 0 && base.s->data[dot] != '.') dot--;
    if (dot >= 0) phpn_arr_set(r.a, phpn_str_cstr("extension"), phpn_str(base.s->data + dot + 1, base.len - (size_t)dot - 1));
    phpn_arr_set(r.a, phpn_str_cstr("filename"), dot >= 0 ? phpn_str(base.s->data, (size_t)dot) : base);
    return r;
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
    if (n.len == 0) phpn_throwf(&cls_ValueError, "substr_count(): Argument #2 ($needle) cannot be empty");
    int64_t c = 0, p = 0;
    while ((p = find_bytes(h.s->data, h.len, n.s->data, n.len, (size_t)p, false)) >= 0) { c++; p += n.len; }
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
    (void)self_; (void)argc;
    Value h = S(ARG(0)), n = S(ARG(1));
    if (!n.len) return FALSE_V;
    for (int64_t i = (int64_t)h.len - 1; i >= 0; i--)
        if (h.s->data[i] == n.s->data[0]) return phpn_str(h.s->data + i, h.len - (size_t)i);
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

PHPN_BUILTIN(htmlspecialchars) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        switch (s.s->data[i]) {
        case '&': phpn_concat_assign(&out, phpn_str("&amp;", 5)); break;
        case '<': phpn_concat_assign(&out, phpn_str("&lt;", 4)); break;
        case '>': phpn_concat_assign(&out, phpn_str("&gt;", 4)); break;
        case '"': phpn_concat_assign(&out, phpn_str("&quot;", 6)); break;
        case '\'': phpn_concat_assign(&out, phpn_str("&#039;", 6)); break;
        default: phpn_concat_assign(&out, phpn_str(s.s->data + i, 1));
        }
    }
    return out;
}

PHPN_BUILTIN(strip_tags) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)), out = phpn_str("", 0);
    bool in = false;
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c == '<') in = true;
        else if (c == '>' && in) in = false;
        else if (!in) phpn_concat_assign(&out, phpn_str(&c, 1));
    }
    return out;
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

/* "natural order" comparison: "img12" > "img2" */
static int natcmp(Value a, Value b, bool ci) {
    size_t i = 0, j = 0;
    const unsigned char *x = (const unsigned char *)a.s->data, *y = (const unsigned char *)b.s->data;
    while (i < a.len && j < b.len) {
        if (isdigit(x[i]) && isdigit(y[j])) {
            while (i < a.len && x[i] == '0') i++;
            while (j < b.len && y[j] == '0') j++;
            size_t si = i, sj = j;
            while (i < a.len && isdigit(x[i])) i++;
            while (j < b.len && isdigit(y[j])) j++;
            size_t li = i - si, lj = j - sj;
            if (li != lj) return li < lj ? -1 : 1;
            int r = memcmp(x + si, y + sj, li);
            if (r) return r < 0 ? -1 : 1;
            continue;
        }
        int cx = ci ? tolower(x[i]) : x[i], cy = ci ? tolower(y[j]) : y[j];
        if (cx != cy) return cx < cy ? -1 : 1;
        i++; j++;
    }
    if (i < a.len) return 1;
    if (j < b.len) return -1;
    return 0;
}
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
PHPN_BUILTIN(similar_text) { (void)self_; (void)argc; Value a = S(ARG(0)), b = S(ARG(1)); return phpn_int((int64_t)sim(a.s->data, a.len, b.s->data, b.len)); }

/* ---------- encoding ---------- */

static const char B64[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";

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
PHPN_BUILTIN(http_build_query) {
    (void)self_; (void)argc;
    PArr *a = arr_arg(ARG(0), "http_build_query", 1).a;
    Value out = phpn_str("", 0);
    bool first = true;
    FOREACH(a, e) {
        if (!first) phpn_concat_assign(&out, phpn_str("&", 1));
        first = false;
        phpn_concat_assign(&out, urlenc(e->key, false));
        phpn_concat_assign(&out, phpn_str("=", 1));
        phpn_concat_assign(&out, urlenc(e->val, false));
    }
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
    unsigned char tail[128] = {0};
    size_t r = n - i;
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

PHPN_BUILTIN(md5) { (void)self_; Value s = S(ARG(0)); unsigned char d[16]; md5((const unsigned char *)s.s->data, s.len, d); return hexout(d, 16, HAS(1) && phpn_truthy(ARG(1))); }
PHPN_BUILTIN(sha1) { (void)self_; Value s = S(ARG(0)); unsigned char d[20]; sha1((const unsigned char *)s.s->data, s.len, d); return hexout(d, 20, HAS(1) && phpn_truthy(ARG(1))); }
PHPN_BUILTIN(crc32) { (void)self_; (void)argc; Value s = S(ARG(0)); return phpn_int(crc32_calc((const unsigned char *)s.s->data, s.len)); }
PHPN_BUILTIN(hash) {
    (void)self_;
    Value algo = S(ARG(0)), s = S(ARG(1));
    bool raw = HAS(2) && phpn_truthy(ARG(2));
    const unsigned char *p = (const unsigned char *)s.s->data;
    unsigned char d[32];
    if (strcasecmp(algo.s->data, "md5") == 0) { md5(p, s.len, d); return hexout(d, 16, raw); }
    if (strcasecmp(algo.s->data, "sha1") == 0) { sha1(p, s.len, d); return hexout(d, 20, raw); }
    if (strcasecmp(algo.s->data, "sha256") == 0) { sha256(p, s.len, d); return hexout(d, 32, raw); }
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

/* hash_hmac(algo, data, key, binary = false): md5, sha1, sha256 */
PHPN_BUILTIN(hash_hmac) {
    (void)self_;
    Value algo = S(ARG(0)), msg = S(ARG(1)), key = S(ARG(2));
    bool raw = HAS(3) && phpn_truthy(ARG(3));
    void (*h)(const unsigned char *, size_t, unsigned char *);
    size_t dl;
    if (strcasecmp(algo.s->data, "sha256") == 0) { h = sha256; dl = 32; }
    else if (strcasecmp(algo.s->data, "sha1") == 0) { h = sha1; dl = 20; }
    else if (strcasecmp(algo.s->data, "md5") == 0) { h = md5; dl = 16; }
    else phpn_throwf(&cls_ValueError, "hash_hmac(): Argument #1 ($algo) must be a valid cryptographic hashing algorithm");
    unsigned char k[64] = {0}, d[32];
    if (key.len > 64) h((const unsigned char *)key.s->data, key.len, k);
    else memcpy(k, key.s->data, key.len);
    size_t n = msg.len > dl ? msg.len : dl;
    unsigned char *buf = malloc(64 + n);
    for (int i = 0; i < 64; i++) buf[i] = k[i] ^ 0x36;
    memcpy(buf + 64, msg.s->data, msg.len);
    h(buf, 64 + msg.len, d);
    for (int i = 0; i < 64; i++) buf[i] = k[i] ^ 0x5c;
    memcpy(buf + 64, d, dl);
    h(buf, 64 + dl, d);
    free(buf);
    return hexout(d, dl, raw);
}

/* hash_equals(known, user): comparison time does not depend on where the strings differ */
PHPN_BUILTIN(hash_equals) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_STRING) phpn_throwf(&cls_TypeError, "hash_equals(): Argument #1 ($known_string) must be of type string, %s given", phpn_type_name(ARG(0)));
    if (ARG(1).t != T_STRING) phpn_throwf(&cls_TypeError, "hash_equals(): Argument #2 ($user_string) must be of type string, %s given", phpn_type_name(ARG(1)));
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
        if (intersect ? hit : !hit) phpn_arr_set(r.a, e->key, phpn_copy(e->val));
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
    FOREACH(a, e) { if (e->key.t == T_INT) phpn_arr_push(r.a, phpn_copy(e->val)); else phpn_arr_set(r.a, e->key, phpn_copy(e->val)); }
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
    FOREACH(a, e) {
        if (i == off && argc > 2) {
            Value rep = argv[2];
            if (rep.t == T_ARRAY) { FOREACH(rep.a, re) phpn_arr_push(r, phpn_copy(re->val)); }
            else phpn_arr_push(r, phpn_copy(rep));
        }
        if (i >= off && i < off + len) phpn_arr_push(removed.a, e->val);
        else if (e->key.t == T_INT) phpn_arr_push(r, e->val);
        else phpn_arr_set(r, e->key, e->val);
        i++;
    }
    if (off >= n && argc > 2) {
        Value rep = argv[2];
        if (rep.t == T_ARRAY) { FOREACH(rep.a, re) phpn_arr_push(r, phpn_copy(re->val)); }
        else phpn_arr_push(r, phpn_copy(rep));
    }
    *ref = phpn_arr_value(r);
    return removed;
}

PHPN_BUILTIN_REF(array_walk) {
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "array_walk(): Argument #1 ($array) must be of type array");
    phpn_sep(ref);
    PCallable cb = phpn_resolve_callable(argv[0]);
    PArr *a = ref->a;
    for (uint32_t i = 0; i < a->used; i++) {
        if ((a->e[i].key.t == T_UNDEF)) continue;
        Value args[3] = {phpn_copy(a->e[i].val), a->e[i].key, argc > 1 ? argv[1] : PHPN_NULL};
        phpn_invoke(cb, argc > 1 ? 3 : 2, args);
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
static Value str_to_base(Value s, int base) {
    s = S(s);
    double acc = 0;
    int64_t iacc = 0;
    bool overflow = false;
    for (uint32_t i = 0; i < s.len; i++) {
        int c = tolower((unsigned char)s.s->data[i]), d;
        if (c >= '0' && c <= '9') d = c - '0';
        else if (c >= 'a' && c <= 'z') d = c - 'a' + 10;
        else continue;
        if (d >= base) continue;
        if (!overflow && (__builtin_mul_overflow(iacc, base, &iacc) || __builtin_add_overflow(iacc, d, &iacc))) overflow = true;
        acc = acc * base + d;
    }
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

/* ===================== JSON decoding ===================== */

static int json_err = 0;
/* keys: short object keys repeat (every record of a list has the same ones), so they share one string per decode */
#define JKEYS 64
typedef struct {
    const char *p, *end;
    int depth, max_depth;
    bool assoc;
    bool err;
    Value keys[JKEYS];
    Value *st;           /* members of the open arrays/objects: key, value pairs */
    uint32_t sn, scap;
} JP;

static void jws(JP *j) { while (j->p < j->end && (*j->p == ' ' || *j->p == '\t' || *j->p == '\n' || *j->p == '\r')) j->p++; }
static Value jval(JP *j);

static void utf8_put(Value *out, uint32_t cp) {
    char b[4];
    int n;
    if (cp < 0x80) { b[0] = (char)cp; n = 1; }
    else if (cp < 0x800) { b[0] = (char)(0xC0 | cp >> 6); b[1] = (char)(0x80 | (cp & 63)); n = 2; }
    else if (cp < 0x10000) { b[0] = (char)(0xE0 | cp >> 12); b[1] = (char)(0x80 | (cp >> 6 & 63)); b[2] = (char)(0x80 | (cp & 63)); n = 3; }
    else { b[0] = (char)(0xF0 | cp >> 18); b[1] = (char)(0x80 | (cp >> 12 & 63)); b[2] = (char)(0x80 | (cp >> 6 & 63)); b[3] = (char)(0x80 | (cp & 63)); n = 4; }
    phpn_str_append_own(out, b, (size_t)n);
}

static Value jstr(JP *j) {
    j->p++; /* " */
    Value out = phpn_str("", 0);
    const char *run = j->p;
    while (j->p < j->end && *j->p != '"') {
        unsigned char c = (unsigned char)*j->p;
        if (c < 0x20) { j->err = true; return PHPN_NULL; }
        if (c != '\\') { j->p++; continue; }
        phpn_str_append_own(&out, run, (size_t)(j->p - run));
        j->p++;
        if (j->p >= j->end) { j->err = true; return PHPN_NULL; }
        char e = *j->p++;
        switch (e) {
        case '"': phpn_str_append_own(&out, "\"", 1); break;
        case '\\': phpn_str_append_own(&out, "\\", 1); break;
        case '/': phpn_str_append_own(&out, "/", 1); break;
        case 'b': phpn_str_append_own(&out, "\b", 1); break;
        case 'f': phpn_str_append_own(&out, "\f", 1); break;
        case 'n': phpn_str_append_own(&out, "\n", 1); break;
        case 'r': phpn_str_append_own(&out, "\r", 1); break;
        case 't': phpn_str_append_own(&out, "\t", 1); break;
        case 'u': {
            unsigned cp;
            if (j->end - j->p < 4 || sscanf(j->p, "%4x", &cp) != 1) { j->err = true; return PHPN_NULL; }
            j->p += 4;
            if (cp >= 0xD800 && cp < 0xDC00 && j->end - j->p >= 6 && j->p[0] == '\\' && j->p[1] == 'u') {
                unsigned lo;
                if (sscanf(j->p + 2, "%4x", &lo) == 1 && lo >= 0xDC00 && lo < 0xE000) { cp = 0x10000 + ((cp - 0xD800) << 10) + (lo - 0xDC00); j->p += 6; }
            }
            utf8_put(&out, cp);
            break;
        }
        default: j->err = true; return PHPN_NULL;
        }
        run = j->p;
    }
    if (j->p >= j->end) { j->err = true; return PHPN_NULL; }
    if (out.len == 0) out = phpn_str(run, (size_t)(j->p - run)); /* no escapes: one exact-size copy */
    else { phpn_str_append_own(&out, run, (size_t)(j->p - run)); out = phpn_str_own_finish(out); }
    j->p++;
    return out;
}

static Value jnum(JP *j) {
    const char *s = j->p;
    if (*j->p == '-') j->p++;
    if (j->p >= j->end || !isdigit((unsigned char)*j->p)) { j->err = true; return PHPN_NULL; }
    if (*j->p == '0' && j->p + 1 < j->end && isdigit((unsigned char)j->p[1])) { j->err = true; return PHPN_NULL; }
    while (j->p < j->end && isdigit((unsigned char)*j->p)) j->p++;
    bool flt = false;
    if (j->p < j->end && *j->p == '.') {
        flt = true; j->p++;
        if (j->p >= j->end || !isdigit((unsigned char)*j->p)) { j->err = true; return PHPN_NULL; }
        while (j->p < j->end && isdigit((unsigned char)*j->p)) j->p++;
    }
    if (j->p < j->end && (*j->p == 'e' || *j->p == 'E')) {
        flt = true; j->p++;
        if (j->p < j->end && (*j->p == '+' || *j->p == '-')) j->p++;
        if (j->p >= j->end || !isdigit((unsigned char)*j->p)) { j->err = true; return PHPN_NULL; }
        while (j->p < j->end && isdigit((unsigned char)*j->p)) j->p++;
    }
    size_t n = (size_t)(j->p - s);
    if (!flt && n <= 18) { /* fits in int64 without overflow checks */
        const char *q = s;
        bool neg = *q == '-';
        if (neg) q++;
        int64_t v = 0;
        while (q < j->p) v = v * 10 + (*q++ - '0');
        return phpn_int(neg ? -v : v);
    }
    char buf[128];
    if (n >= sizeof buf) n = sizeof buf - 1;
    memcpy(buf, s, n);
    buf[n] = 0;
    if (!flt) {
        errno = 0;
        long long v = strtoll(buf, NULL, 10);
        if (errno != ERANGE) return phpn_int(v);
    }
    return phpn_float(strtod(buf, NULL));
}

/* an object key: like jstr, but a short key without escapes seen before in this decode reuses that string */
static Value jkey(JP *j) {
    const char *b = j->p + 1, *e = b;
    while (e < j->end && *e != '"' && *e != '\\' && (unsigned char)*e >= 0x20) e++;
    size_t n = (size_t)(e - b);
    if (e >= j->end || *e != '"' || n < 2 || n > 24) return jstr(j);
    uint32_t h = (uint32_t)n * 0x9E3779B1u;
    for (size_t i = 0; i < n; i++) h = (h ^ (unsigned char)b[i]) * 0x01000193u;
    Value *slot = &j->keys[(h >> 7) & (JKEYS - 1)];
    j->p = e + 1;
    if (slot->t == T_STRING && slot->len == n && memcmp(slot->s->data, b, n) == 0) return *slot;
    *slot = phpn_str(b, n);
    return *slot;
}

static Value jval(JP *j) {
    jws(j);
    if (j->p >= j->end) { j->err = true; return PHPN_NULL; }
    char c = *j->p;
    if (c == '"') return jstr(j);
    if (c == '-' || isdigit((unsigned char)c)) return jnum(j);
    if (j->end - j->p >= 4 && memcmp(j->p, "true", 4) == 0) { j->p += 4; return phpn_bool(true); }
    if (j->end - j->p >= 5 && memcmp(j->p, "false", 5) == 0) { j->p += 5; return phpn_bool(false); }
    if (j->end - j->p >= 4 && memcmp(j->p, "null", 4) == 0) { j->p += 4; return PHPN_NULL; }
    if (c == '[' || c == '{') {
        if (++j->depth > j->max_depth) { json_err = 1; j->err = true; return PHPN_NULL; }
        bool obj = c == '{';
        j->p++;
        /* members are collected on j->st first, so the array is created with its final size (and inner objects
         * get their ids before the outer one, like in PHP) */
        uint32_t base = j->sn;
        Value r = PHPN_NULL;
        bool made = false; /* stdClass: PHP creates it once the first member's value is parsed (object ids) */
        jws(j);
        char close = obj ? '}' : ']';
        if (j->p < j->end && *j->p == close) j->p++;
        else for (;;) {
            jws(j);
            Value key = PHPN_NULL;
            if (obj) {
                if (j->p >= j->end || *j->p != '"') { j->err = true; return PHPN_NULL; }
                key = jkey(j);
                if (j->err) return PHPN_NULL;
                jws(j);
                if (j->p >= j->end || *j->p != ':') { j->err = true; return PHPN_NULL; }
                j->p++;
            }
            Value v = jval(j);
            if (j->err) return PHPN_NULL;
            if (j->sn == j->scap) {
                j->scap = j->scap ? j->scap * 2 : 64;
                j->st = phpn_realloc(j->st, (size_t)j->scap * 2 * sizeof(Value));
            }
            j->st[2 * j->sn] = key;
            j->st[2 * j->sn + 1] = v;
            j->sn++;
            if (obj && !j->assoc && !made) { r = phpn_new(&cls_stdClass); made = true; }
            jws(j);
            if (j->p < j->end && *j->p == ',') { j->p++; continue; }
            if (j->p < j->end && *j->p == close) { j->p++; break; }
            j->err = true;
            return PHPN_NULL;
        }
        j->depth--;
        uint32_t n = j->sn - base;
        Value *kv = j->st + 2 * (size_t)base;
        if (!obj) {
            r = phpn_arr(n);
            for (uint32_t i = 0; i < n; i++) phpn_arr_push(r.a, kv[2 * i + 1]);
        } else if (j->assoc) {
            r = phpn_arr(n);
            for (uint32_t i = 0; i < n; i++) phpn_arr_set(r.a, kv[2 * i], kv[2 * i + 1]);
        } else {
            if (!made) r = phpn_new(&cls_stdClass);
            for (uint32_t i = 0; i < n; i++) {
                Value key = kv[2 * i];
                if (r.o->cls->n_props == 0) { /* stdClass: straight into the dynamic properties, no key copy */
                    if (!r.o->dyn) r.o->dyn = phpn_arr_new(n);
                    *phpn_arr_slot(r.o->dyn, phpn_key_norm(key)) = kv[2 * i + 1];
                } else *phpn_prop_w(r, key.s->data, key.len, NULL, NULL) = kv[2 * i + 1];
            }
        }
        j->sn = base;
        return r;
    }
    j->err = true;
    return PHPN_NULL;
}

PHPN_BUILTIN(json_decode) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t flags = argc > 3 ? phpn_to_int(ARG(3)) : 0;
    bool assoc = (HAS(1) && phpn_truthy(ARG(1))) || (flags & 1);
    JP j = {s.s->data, s.s->data + s.len, 0, HAS(2) ? (int)phpn_to_int(ARG(2)) : 512, assoc, false, {{0}}, NULL, 0, 0};
    json_err = 0;
    Value v = jval(&j);
    if (j.st) phpn_free(j.st);
    if (!j.err) { jws(&j); if (j.p != j.end) j.err = true; }
    if (s.len == 0) j.err = true;
    if (j.err) {
        if (!json_err) json_err = 4;
        if (flags & 4194304) phpn_throwf(&cls_JsonException, json_err == 1 ? "Maximum stack depth exceeded" : "Syntax error");
        return PHPN_NULL;
    }
    return v;
}
PHPN_BUILTIN(json_last_error) { (void)self_; (void)argc; (void)argv; return phpn_int(json_err); }
PHPN_BUILTIN(json_last_error_msg) {
    (void)self_; (void)argc; (void)argv;
    return phpn_str_cstr(json_err == 0 ? "No error" : json_err == 1 ? "Maximum stack depth exceeded" : "Syntax error");
}

/* ===================== date and time ===================== */

static char cur_tz[64] = "UTC";
static void tz_init(void) {
    static bool done = false;
    if (done) return;
    done = true;
    setenv("TZ", cur_tz, 1);
    tzset();
}

PHPN_BUILTIN(date_default_timezone_set) {
    (void)self_; (void)argc;
    Value t = S(ARG(0));
    snprintf(cur_tz, sizeof cur_tz, "%.*s", (int)t.len, t.s->data);
    setenv("TZ", cur_tz, 1);
    tzset();
    return phpn_bool(true);
}
PHPN_BUILTIN(date_default_timezone_get) { (void)self_; (void)argc; (void)argv; tz_init(); return phpn_str_cstr(cur_tz); }

static const char *DAYS[] = {"Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"};
static const char *MONTHS[] = {"January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"};

/* ISO-8601 week number and year (strftime %V/%G is missing in the Windows CRT) */
static int iso_p(int y) { return (y + y / 4 - y / 100 + y / 400) % 7; }
static int iso_weeks(int y) { return (iso_p(y) == 4 || iso_p(y - 1) == 3) ? 53 : 52; }
static int iso_week(const struct tm *tm, int *year) {
    int y = tm->tm_year + 1900, wd = (tm->tm_wday + 6) % 7;
    int w = (tm->tm_yday - wd + 10) / 7;
    if (w < 1) { y--; w = iso_weeks(y); }
    else if (w > iso_weeks(y)) { y++; w = 1; }
    *year = y;
    return w;
}

static Value format_date(Value fmt, time_t t, bool gmt) {
    tz_init();
    struct tm tm;
    if (gmt) gmtime_r(&t, &tm); else localtime_r(&t, &tm);
    Value out = phpn_str("", 0);
    char b[64];
    fmt = S(fmt);
    for (uint32_t i = 0; i < fmt.len; i++) {
        char c = fmt.s->data[i];
        int n = 0;
        long off = gmt ? 0 : PHPN_TM_GMTOFF(tm, t);
        switch (c) {
        case 'd': n = snprintf(b, sizeof b, "%02d", tm.tm_mday); break;
        case 'D': n = snprintf(b, sizeof b, "%.3s", DAYS[tm.tm_wday]); break;
        case 'j': n = snprintf(b, sizeof b, "%d", tm.tm_mday); break;
        case 'l': n = snprintf(b, sizeof b, "%s", DAYS[tm.tm_wday]); break;
        case 'N': n = snprintf(b, sizeof b, "%d", tm.tm_wday ? tm.tm_wday : 7); break;
        case 'S': { int d = tm.tm_mday; const char *s = (d % 10 == 1 && d != 11) ? "st" : (d % 10 == 2 && d != 12) ? "nd" : (d % 10 == 3 && d != 13) ? "rd" : "th"; n = snprintf(b, sizeof b, "%s", s); break; }
        case 'w': n = snprintf(b, sizeof b, "%d", tm.tm_wday); break;
        case 'z': n = snprintf(b, sizeof b, "%d", tm.tm_yday); break;
        case 'W': { int y; n = snprintf(b, sizeof b, "%02d", iso_week(&tm, &y)); break; }
        case 'F': n = snprintf(b, sizeof b, "%s", MONTHS[tm.tm_mon]); break;
        case 'm': n = snprintf(b, sizeof b, "%02d", tm.tm_mon + 1); break;
        case 'M': n = snprintf(b, sizeof b, "%.3s", MONTHS[tm.tm_mon]); break;
        case 'n': n = snprintf(b, sizeof b, "%d", tm.tm_mon + 1); break;
        case 't': { static const int md[] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31}; int y = tm.tm_year + 1900; int d = md[tm.tm_mon] + (tm.tm_mon == 1 && ((y % 4 == 0 && y % 100) || y % 400 == 0)); n = snprintf(b, sizeof b, "%d", d); break; }
        case 'L': { int y = tm.tm_year + 1900; n = snprintf(b, sizeof b, "%d", (y % 4 == 0 && y % 100) || y % 400 == 0); break; }
        case 'o': { int y; iso_week(&tm, &y); n = snprintf(b, sizeof b, "%d", y); break; }
        case 'Y': n = snprintf(b, sizeof b, "%d", tm.tm_year + 1900); break;
        case 'y': n = snprintf(b, sizeof b, "%02d", (tm.tm_year + 1900) % 100); break;
        case 'a': n = snprintf(b, sizeof b, "%s", tm.tm_hour < 12 ? "am" : "pm"); break;
        case 'A': n = snprintf(b, sizeof b, "%s", tm.tm_hour < 12 ? "AM" : "PM"); break;
        case 'g': n = snprintf(b, sizeof b, "%d", tm.tm_hour % 12 ? tm.tm_hour % 12 : 12); break;
        case 'G': n = snprintf(b, sizeof b, "%d", tm.tm_hour); break;
        case 'h': n = snprintf(b, sizeof b, "%02d", tm.tm_hour % 12 ? tm.tm_hour % 12 : 12); break;
        case 'H': n = snprintf(b, sizeof b, "%02d", tm.tm_hour); break;
        case 'i': n = snprintf(b, sizeof b, "%02d", tm.tm_min); break;
        case 's': n = snprintf(b, sizeof b, "%02d", tm.tm_sec); break;
        case 'u': n = snprintf(b, sizeof b, "000000"); break;
        case 'v': n = snprintf(b, sizeof b, "000"); break;
        case 'e': n = snprintf(b, sizeof b, "%s", gmt ? "UTC" : cur_tz); break;
        case 'I': n = snprintf(b, sizeof b, "%d", tm.tm_isdst > 0); break;
        case 'O': case 'P': case 'p': {
            if (c == 'p' && off == 0) { n = snprintf(b, sizeof b, "Z"); break; }
            long a = off < 0 ? -off : off;
            n = snprintf(b, sizeof b, c == 'O' ? "%c%02ld%02ld" : "%c%02ld:%02ld", off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
            break;
        }
        case 'T': n = snprintf(b, sizeof b, "%s", gmt ? "GMT" : PHPN_TM_ZONE(tm)); break;
        case 'Z': n = snprintf(b, sizeof b, "%ld", off); break;
        case 'c': {
            long a = off < 0 ? -off : off;
            n = snprintf(b, sizeof b, "%04d-%02d-%02dT%02d:%02d:%02d%c%02ld:%02ld", tm.tm_year + 1900, tm.tm_mon + 1, tm.tm_mday, tm.tm_hour, tm.tm_min, tm.tm_sec, off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
            break;
        }
        case 'r': {
            long a = off < 0 ? -off : off;
            n = snprintf(b, sizeof b, "%.3s, %02d %.3s %04d %02d:%02d:%02d %c%02ld%02ld", DAYS[tm.tm_wday], tm.tm_mday, MONTHS[tm.tm_mon], tm.tm_year + 1900, tm.tm_hour, tm.tm_min, tm.tm_sec, off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
            break;
        }
        case 'U': n = snprintf(b, sizeof b, "%lld", (long long)t); break;
        case '\\': if (i + 1 < fmt.len) { i++; b[0] = fmt.s->data[i]; n = 1; } break;
        default: b[0] = c; n = 1;
        }
        if (n > 0) phpn_concat_assign(&out, phpn_str(b, (size_t)n));
    }
    return out;
}

PHPN_BUILTIN(date) { (void)self_; return format_date(ARG(0), HAS(1) ? (time_t)phpn_to_int(ARG(1)) : time(NULL), strcmp(cur_tz, "UTC") == 0); }
PHPN_BUILTIN(gmdate) { (void)self_; return format_date(ARG(0), HAS(1) ? (time_t)phpn_to_int(ARG(1)) : time(NULL), true); }

PHPN_BUILTIN(mktime) {
    (void)self_;
    tz_init();
    time_t now = time(NULL);
    struct tm tm;
    localtime_r(&now, &tm);
    if (HAS(0)) tm.tm_hour = (int)phpn_to_int(ARG(0));
    if (HAS(1)) tm.tm_min = (int)phpn_to_int(ARG(1));
    if (HAS(2)) tm.tm_sec = (int)phpn_to_int(ARG(2));
    if (HAS(3)) tm.tm_mon = (int)phpn_to_int(ARG(3)) - 1;
    if (HAS(4)) tm.tm_mday = (int)phpn_to_int(ARG(4));
    if (HAS(5)) tm.tm_year = (int)phpn_to_int(ARG(5)) - 1900;
    tm.tm_isdst = -1;
    return phpn_int((int64_t)mktime(&tm));
}

PHPN_BUILTIN(checkdate) {
    (void)self_; (void)argc;
    int64_t m = phpn_to_int(ARG(0)), d = phpn_to_int(ARG(1)), y = phpn_to_int(ARG(2));
    static const int md[] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
    if (m < 1 || m > 12 || d < 1 || y < 1) return phpn_bool(false);
    int max = md[m - 1] + (m == 2 && ((y % 4 == 0 && y % 100) || y % 400 == 0));
    return phpn_bool(d <= max);
}

/* strtotime: ISO dates, @timestamp, now/today/tomorrow/yesterday/midnight and "+N unit" */
PHPN_BUILTIN(strtotime) {
    (void)self_;
    tz_init();
    char *s = cstr(ARG(0));
    time_t base = HAS(1) ? (time_t)phpn_to_int(ARG(1)) : time(NULL);
    struct tm tm;
    localtime_r(&base, &tm);
    char *p = s;
    bool any = false;
    while (*p) {
        while (*p == ' ' || *p == ',') p++;
        if (!*p) break;
        int y, mo, d, h, mi, sec, n;
        if (*p == '@') { long long ts = strtoll(p + 1, &p, 10); time_t t = (time_t)ts; localtime_r(&t, &tm); any = true; continue; }
        if (sscanf(p, "%4d-%2d-%2d%n", &y, &mo, &d, &n) == 3 || sscanf(p, "%4d/%2d/%2d%n", &y, &mo, &d, &n) == 3) {
            tm.tm_year = y - 1900; tm.tm_mon = mo - 1; tm.tm_mday = d; tm.tm_hour = tm.tm_min = tm.tm_sec = 0;
            p += n; any = true;
            if (*p == 'T' || *p == ' ') {
                int n2 = 0;
                sec = 0;
                if (sscanf(p + 1, "%2d:%2d:%2d%n", &h, &mi, &sec, &n2) >= 2 || sscanf(p + 1, "%2d:%2d%n", &h, &mi, &n2) == 2) {
                    tm.tm_hour = h; tm.tm_min = mi; tm.tm_sec = sec; p += 1 + n2;
                }
            }
            continue;
        }
        if (sscanf(p, "%2d:%2d:%2d%n", &h, &mi, &sec, &n) == 3 || (sec = 0, sscanf(p, "%2d:%2d%n", &h, &mi, &n) == 2)) {
            tm.tm_hour = h; tm.tm_min = mi; tm.tm_sec = sec; p += n; any = true; continue;
        }
        if (strncasecmp(p, "now", 3) == 0) { p += 3; any = true; continue; }
        if (strncasecmp(p, "today", 5) == 0 || strncasecmp(p, "midnight", 8) == 0) { p += tolower(*p) == 't' ? 5 : 8; tm.tm_hour = tm.tm_min = tm.tm_sec = 0; any = true; continue; }
        if (strncasecmp(p, "tomorrow", 8) == 0) { p += 8; tm.tm_mday++; tm.tm_hour = tm.tm_min = tm.tm_sec = 0; any = true; continue; }
        if (strncasecmp(p, "yesterday", 9) == 0) { p += 9; tm.tm_mday--; tm.tm_hour = tm.tm_min = tm.tm_sec = 0; any = true; continue; }
        int sign = 1;
        if (*p == '+' || *p == '-') { sign = *p == '-' ? -1 : 1; p++; }
        else if (strncasecmp(p, "next ", 5) == 0) { p += 5; n = 0; }
        long amount = 1;
        if (isdigit((unsigned char)*p)) amount = strtol(p, &p, 10);
        while (*p == ' ') p++;
        amount *= sign;
        const char *u = p;
        while (*p && isalpha((unsigned char)*p)) p++;
        size_t ul = (size_t)(p - u);
        if (ul == 0) { free(NULL); return phpn_bool(false); }
        if (strncasecmp(u, "sec", 3) == 0) tm.tm_sec += (int)amount;
        else if (strncasecmp(u, "min", 3) == 0) tm.tm_min += (int)amount;
        else if (strncasecmp(u, "hour", 4) == 0) tm.tm_hour += (int)amount;
        else if (strncasecmp(u, "day", 3) == 0) tm.tm_mday += (int)amount;
        else if (strncasecmp(u, "week", 4) == 0 && !(ul > 4 && strncasecmp(u, "weekday", 7) == 0)) tm.tm_mday += (int)amount * 7;
        else if (strncasecmp(u, "fortnight", 9) == 0) tm.tm_mday += (int)amount * 14;
        else if (strncasecmp(u, "month", 5) == 0) tm.tm_mon += (int)amount;
        else if (strncasecmp(u, "year", 4) == 0) tm.tm_year += (int)amount;
        else return phpn_bool(false);
        any = true;
        if (strncasecmp(p, " ago", 4) == 0) { p += 4; /* "ago" — reverses the sign (simplified) */ }
    }
    if (!any) return phpn_bool(false);
    tm.tm_isdst = -1;
    return phpn_int((int64_t)mktime(&tm));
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

/* called at runtime startup */
void phpn_stdlib_init(void) {
    if (!setlocale(LC_CTYPE, "C.UTF-8")) setlocale(LC_CTYPE, "en_US.UTF-8");
}
