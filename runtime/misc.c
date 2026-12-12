/* phpn: sscanf, array_multisort, iterator_* on objects, get_class_vars, opendir/readdir, iconv */
#define _GNU_SOURCE
#include "phpn.h"

#include <ctype.h>
#include <dirent.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)
/* the elements of an array (one with references: a copy with plain values; see phpn_arr_plain) */
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

extern Value phpn_b___warn_caller(PClosure *, int, Value *);
static void warn_caller(const char *msg) {
    Value a[1] = {phpn_str_cstr(msg)};
    phpn_b___warn_caller(NULL, 1, a);
}

/* ===================== sscanf ===================== */

/* returns the list of converted values (NULL for the ones not reached); *ok = conversions done, -1 if the input ended first */
static Value do_sscanf(Value str, Value fmt, int *assigned) {
    const char *s = str.s->data, *se = s + str.len, *f = fmt.s->data, *fe = f + fmt.len;
    const char *s0 = s;
    Value r = phpn_arr(8);
    int done = 0;
    bool stop = false, input_end = false;
    while (f < fe) {
        if (isspace((unsigned char)*f)) {
            while (f < fe && isspace((unsigned char)*f)) f++;
            if (!stop) while (s < se && isspace((unsigned char)*s)) s++;
            continue;
        }
        if (*f != '%') {
            if (!stop && (s >= se || *s != *f)) { if (s >= se) input_end = true; stop = true; }
            else if (!stop) s++;
            f++;
            continue;
        }
        f++;
        if (f < fe && *f == '%') {
            if (!stop) { while (s < se && isspace((unsigned char)*s)) s++; if (s < se && *s == '%') s++; else stop = true; }
            f++;
            continue;
        }
        bool suppress = false;
        if (f < fe && *f == '*') { suppress = true; f++; }
        int width = 0;
        while (f < fe && isdigit((unsigned char)*f)) width = width * 10 + (*f++ - '0');
        while (f < fe && (*f == 'l' || *f == 'h' || *f == 'L')) f++;
        if (f >= fe) break;
        char c = *f++;
        char set[256];
        bool neg = false;
        if (c == '[') {
            memset(set, 0, sizeof set);
            if (f < fe && *f == '^') { neg = true; f++; }
            if (f < fe && *f == ']') { set[(unsigned char)']'] = 1; f++; }
            while (f < fe && *f != ']') {
                if (f + 2 < fe && f[1] == '-' && f[2] != ']') { for (int k = (unsigned char)f[0]; k <= (unsigned char)f[2]; k++) set[k] = 1; f += 3; }
                else set[(unsigned char)*f++] = 1;
            }
            if (f < fe) f++;
        }
        Value v = PHPN_NULL;
        if (c == 'n') {
            if (!suppress) phpn_arr_push(r.a, stop ? PHPN_NULL : phpn_int(s - s0));
            continue;
        }
        if (!stop) {
            if (c != 'c' && c != '[') while (s < se && isspace((unsigned char)*s)) s++;
            if (s >= se) { stop = true; input_end = true; }
        }
        if (!stop) {
            const char *lim = width > 0 && se - s > width ? s + width : se;
            const char *st = s;
            switch (c) {
            case 'd': case 'i': case 'u': case 'x': case 'X': case 'o': {
                int base = c == 'x' || c == 'X' ? 16 : c == 'o' ? 8 : 10;
                const char *q = s;
                bool negv = false;
                if (q < lim && (*q == '-' || *q == '+')) { negv = *q == '-'; q++; }
                if (c == 'i' && q < lim && *q == '0') {
                    if (q + 1 < lim && (q[1] == 'x' || q[1] == 'X')) { base = 16; q += 2; } else base = 8;
                } else if (base == 16 && q + 1 < lim && q[0] == '0' && (q[1] == 'x' || q[1] == 'X')) q += 2;
                const char *ds = q;
                uint64_t acc = 0;
                while (q < lim) {
                    int dgt = isdigit((unsigned char)*q) ? *q - '0' : isalpha((unsigned char)*q) ? tolower((unsigned char)*q) - 'a' + 10 : 99;
                    if (dgt >= base) break;
                    acc = acc * (uint64_t)base + (uint64_t)dgt;
                    q++;
                }
                if (q == ds && !(c == 'i' && base == 8 && ds > st)) { stop = true; break; }
                int64_t iv = negv ? -(int64_t)acc : (int64_t)acc;
                if (c == 'u' && iv < 0) {
                    char b[32];
                    snprintf(b, sizeof b, "%llu", (unsigned long long)iv);
                    v = phpn_str_cstr(b);
                } else v = phpn_int(iv);
                s = q;
                break;
            }
            case 'f': case 'e': case 'E': case 'g': {
                char b[128];
                size_t n = (size_t)(lim - s) < sizeof b - 1 ? (size_t)(lim - s) : sizeof b - 1;
                memcpy(b, s, n);
                b[n] = 0;
                char *end;
                double d = strtod(b, &end);
                if (end == b || (n > 0 && (b[0] == 'i' || b[0] == 'I' || b[0] == 'n' || b[0] == 'N'))) { stop = true; break; }
                v = phpn_float(d);
                s += end - b;
                break;
            }
            case 's': {
                const char *q = s;
                while (q < lim && !isspace((unsigned char)*q)) q++;
                v = phpn_str(s, (size_t)(q - s));
                s = q;
                break;
            }
            case 'c': {
                int n = width > 0 ? width : 1;
                if (se - s < n) n = (int)(se - s);
                v = phpn_str(s, (size_t)n);
                s += n;
                break;
            }
            case '[': {
                const char *q = s;
                while (q < lim && (set[(unsigned char)*q] != 0) != neg) q++;
                if (q == s) { stop = true; break; }
                v = phpn_str(s, (size_t)(q - s));
                s = q;
                break;
            }
            default:
                phpn_throwf(&cls_ValueError, "Bad scan conversion character \"%c\"", c);
            }
            if (!stop && !suppress) done++;
        }
        if (!suppress) phpn_arr_push(r.a, stop ? PHPN_NULL : v);
    }
    *assigned = (done == 0 && input_end) ? -1 : done;
    return r;
}

PHPN_BUILTIN_REF(sscanf) {
    (void)ref;
    if (argc < 2) phpn_throwf(&cls_ArgumentCountError, "sscanf() expects at least 2 arguments, %d given", argc);
    Value str = S(phpn_deref(argv[0])), fmt = S(phpn_deref(argv[1]));
    int assigned;
    Value r = do_sscanf(str, fmt, &assigned);
    if (argc == 2) return assigned == -1 ? PHPN_NULL : r;
    if ((uint32_t)(argc - 2) != r.a->count)
        phpn_throwf(&cls_ValueError, "Variable is not assigned by any conversion specifiers");
    for (int i = 2; i < argc; i++) {
        Value v = r.a->e[i - 2].val;
        if (argv[i].t == T_REF && v.t != T_NULL) phpn_assign(argv[i].p, v);
    }
    return phpn_int(assigned);
}

/* fscanf($stream, $format, &...$vars): sscanf() on the next line; false at the end of the stream */
Value phpn_b_fgets(PClosure *self_, int argc, Value *argv);
PHPN_BUILTIN_REF(fscanf) {
    (void)ref;
    if (argc < 2) phpn_throwf(&cls_ArgumentCountError, "fscanf() expects at least 2 arguments, %d given", argc);
    Value stream = phpn_deref(argv[0]);
    Value line = phpn_b_fgets(NULL, 1, &stream);
    if (line.t != T_STRING) return phpn_bool(false);
    Value fmt = S(phpn_deref(argv[1]));
    int assigned;
    Value r = do_sscanf(line, fmt, &assigned);
    if (argc == 2) return assigned == -1 ? PHPN_NULL : r;
    if ((uint32_t)(argc - 2) != r.a->count)
        phpn_throwf(&cls_ValueError, "Variable is not assigned by any conversion specifiers");
    for (int i = 2; i < argc; i++) {
        Value v = r.a->e[i - 2].val;
        if (argv[i].t == T_REF && v.t != T_NULL) phpn_assign(argv[i].p, v);
    }
    return phpn_int(assigned);
}

/* ===================== array_multisort ===================== */

typedef struct { Value *col; int order, flags; } MsCol;
static MsCol *ms_cols;
static int ms_ncols;
static Value **ms_vals; /* ms_vals[c][row] */

extern int phpn_natcmp_values(Value a, Value b, bool ci);

static int ms_cmp_one(Value a, Value b, int flags) {
    int t = flags & ~8;
    if (t == 1) { double x = phpn_to_float(a), y = phpn_to_float(b); return x < y ? -1 : x > y; }
    if (t == 2 || t == 5) {
        Value x = S(a), y = S(b);
        int r = (flags & 8) ? strncasecmp(x.s->data, y.s->data, x.len < y.len ? x.len : y.len) : memcmp(x.s->data, y.s->data, x.len < y.len ? x.len : y.len);
        if (r) return r < 0 ? -1 : 1;
        return x.len < y.len ? -1 : x.len > y.len;
    }
    if (t == 6) {
        Value fa[2] = {S(a), S(b)};
        extern Value phpn_b_strnatcmp(PClosure *, int, Value *);
        extern Value phpn_b_strnatcasecmp(PClosure *, int, Value *);
        return (int)phpn_to_int((flags & 8) ? phpn_b_strnatcasecmp(NULL, 2, fa) : phpn_b_strnatcmp(NULL, 2, fa));
    }
    return phpn_cmp(a, b);
}
static int ms_cmp(const void *pa, const void *pb) {
    uint32_t a = *(const uint32_t *)pa, b = *(const uint32_t *)pb;
    for (int c = 0; c < ms_ncols; c++) {
        int r = ms_cmp_one(phpn_deref(ms_vals[c][a]), phpn_deref(ms_vals[c][b]), ms_cols[c].flags);
        if (r) return ms_cols[c].order == 3 ? -r : r;
    }
    return a < b ? -1 : a > b; /* stable */
}

PHPN_BUILTIN_REF(array_multisort) {
    (void)ref;
    int total = argc;
    Value **ptrs = phpn_alloc(sizeof(Value *) * (size_t)total);
    Value *vals = phpn_alloc(sizeof(Value) * (size_t)total);
    for (int i = 0; i < argc; i++) {
        ptrs[i] = argv[i].t == T_REF ? argv[i].p : NULL;
        vals[i] = phpn_deref(argv[i]);
    }
    MsCol *cols = phpn_alloc(sizeof(MsCol) * (size_t)total);
    int nc = 0;
    bool order_open = false, type_open = false; /* may the current array still take an order / a sort type flag */
    for (int i = 0; i < total; i++) {
        Value v = vals[i];
        if (v.t == T_ARRAY) {
            cols[nc].col = ptrs[i] ? ptrs[i] : &vals[i];
            cols[nc].order = 4;
            cols[nc].flags = 0;
            nc++;
            order_open = type_open = true;
            continue;
        }
        if (v.t == T_INT) {
            bool *open;
            switch (v.i & ~8) {
            case 3: case 4: open = &order_open; break;
            case 0: case 1: case 2: case 5: case 6: open = &type_open; break;
            default: phpn_throwf(&cls_ValueError, "array_multisort(): Argument #%d%s must be a valid sort flag", i + 1, i == 0 ? " ($array)" : "");
            }
            if (!*open)
                phpn_throwf(&cls_TypeError, "array_multisort(): Argument #%d%s must be an array or a sort flag that has not already been specified", i + 1, i == 0 ? " ($array)" : "");
            *open = false;
            if (open == &order_open) cols[nc - 1].order = (int)v.i;
            else cols[nc - 1].flags = (int)v.i;
            continue;
        }
        phpn_throwf(&cls_TypeError, "array_multisort(): Argument #%d%s must be an array or a sort flag", i + 1, i == 0 ? " ($array)" : "");
    }
    if (nc == 0) return phpn_bool(true);
    uint32_t n = vals[0].a->count;
    Value **rows = phpn_alloc(sizeof(Value *) * (size_t)nc);
    Value **keys = phpn_alloc(sizeof(Value *) * (size_t)nc);
    for (int c = 0; c < nc; c++) {
        Value a = *cols[c].col;
        if (a.a->count != n) phpn_throwf(&cls_ValueError, "Array sizes are inconsistent");
        rows[c] = phpn_alloc(sizeof(Value) * (n ? n : 1));
        keys[c] = phpn_alloc(sizeof(Value) * (n ? n : 1));
        uint32_t k = 0;
        FOREACH_RAW(a.a, e) { rows[c][k] = e->val; keys[c][k] = e->key; k++; } /* a reference stays one */
    }
    uint32_t *idx = phpn_alloc_atomic(sizeof(uint32_t) * (n ? n : 1));
    for (uint32_t i = 0; i < n; i++) idx[i] = i;
    ms_cols = cols;
    ms_ncols = nc;
    ms_vals = rows;
    qsort(idx, n, sizeof(uint32_t), ms_cmp);
    for (int c = 0; c < nc; c++) {
        Value out = phpn_arr(n);
        for (uint32_t i = 0; i < n; i++) {
            Value k = keys[c][idx[i]];
            if (k.t == T_STRING) phpn_arr_set(out.a, k, rows[c][idx[i]]);
            else phpn_arr_push(out.a, rows[c][idx[i]]);
        }
        phpn_arr_took_refs(out.a, cols[c].col->a);
        phpn_assign(cols[c].col, out);
    }
    return phpn_bool(true);
}

/* ===================== iterators ===================== */

PHPN_BUILTIN(iterator_to_array) {
    (void)self_;
    bool preserve = argc < 2 || phpn_truthy(ARG(1));
    Value it = ARG(0);
    if (it.t == T_ARRAY) {
        if (preserve) return phpn_copy(it);
        Value r = phpn_arr(it.a->count);
        FOREACH(it.a, e) phpn_arr_push(r.a, e->val);
        return r;
    }
    if (it.t != T_OBJECT) phpn_throwf(&cls_TypeError, "iterator_to_array(): Argument #1 ($iterator) must be of type Traversable|array, %s given", phpn_value_name(it));
    Value r = phpn_arr(8);
    PIter pi;
    phpn_iter_begin(&pi, it, NULL);
    Value k, v;
    while (phpn_iter_next(&pi, &k, &v)) {
        if (!preserve) { phpn_arr_push(r.a, v); continue; }
        if (k.t == T_NULL) k = phpn_str("", 0);
        else if (k.t == T_BOOL || k.t == T_FLOAT) k = phpn_int(phpn_to_int(k));
        else if (k.t != T_INT && k.t != T_STRING) phpn_throwf(&cls_TypeError, "Cannot access offset of type %s on array", phpn_type_name(k));
        phpn_arr_set(r.a, phpn_key_norm(k), v);
    }
    phpn_iter_end(&pi);
    return r;
}

PHPN_BUILTIN(iterator_count) {
    (void)self_; (void)argc;
    Value it = ARG(0);
    if (it.t == T_ARRAY) return phpn_int(it.a->count);
    if (it.t != T_OBJECT) phpn_throwf(&cls_TypeError, "iterator_count(): Argument #1 ($iterator) must be of type Traversable|array, %s given", phpn_value_name(it));
    PIter pi;
    phpn_iter_begin(&pi, it, NULL);
    Value k, v;
    int64_t n = 0;
    while (phpn_iter_next(&pi, &k, &v)) n++;
    phpn_iter_end(&pi);
    return phpn_int(n);
}

PHPN_BUILTIN(iterator_apply) {
    (void)self_;
    Value it = ARG(0), cb = ARG(1);
    Value args = HAS(2) ? ARG(2) : phpn_arr(0);
    if (args.t != T_ARRAY) phpn_throwf(&cls_TypeError, "iterator_apply(): Argument #3 ($args) must be of type ?array, %s given", phpn_value_name(args));
    PIter pi;
    phpn_iter_begin(&pi, it, NULL);
    Value k, v;
    int64_t n = 0;
    while (phpn_iter_next(&pi, &k, &v)) {
        n++;
        Value r = phpn_call_value(cb, (int)args.a->count, phpn_args_buf(args));
        if (!phpn_truthy(r)) break;
    }
    phpn_iter_end(&pi);
    return phpn_int(n);
}

/* ===================== get_class_vars ===================== */

PHPN_BUILTIN(get_class_vars) {
    (void)self_; (void)argc;
    Value n = S(ARG(0));
    PClass *c = phpn_class_lookup(n.s->data, n.len, false);
    if (!c) phpn_throwf(&cls_TypeError, "get_class_vars(): Argument #1 ($class) must be a valid class name, \"%.*s\" given", (int)n.len, n.s->data);
    Value r = phpn_arr(8);
    /* a scratch object: init_props may find the class from the property array (interpreted classes) */
    PObj *tmp = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)(c->n_props ? c->n_props : 1));
    tmp->cls = c;
    Value *props = tmp->props;
    for (int i = 0; i < c->n_props; i++) props[i].t = T_UNDEF;
    if (c->init_props) c->init_props(props);
    for (int i = 0; i < c->n_props; i++) {
        const PPropInfo *p = &c->props[i];
        if (p->vis != VIS_PUBLIC) continue;
        phpn_arr_set(r.a, phpn_str(p->name, p->len), props[i].t == T_UNDEF ? PHPN_NULL : props[i]);
    }
    for (int i = 0; i < c->n_statics; i++) {
        const PStaticInfo *s = &c->statics[i];
        if (s->vis != VIS_PUBLIC) continue;
        phpn_arr_set(r.a, phpn_str_cstr(s->name), s->slot->t == T_UNDEF ? PHPN_NULL : phpn_copy(phpn_pval(*s->slot)));
    }
    return r;
}

/* ===================== opendir / readdir ===================== */

#define RES_DIR 77
typedef struct { PRes r; Value names; uint32_t pos; } DirRes;
static Value last_dir;
static bool last_dir_root;

PHPN_BUILTIN(opendir) {
    if (argc > 0 && phpn_us_path(ARG(0))) {
        Value r = phpn_ustream_call("opendir", argc, argv);
        if (r.t == T_RESOURCE) {
            if (!last_dir_root) { last_dir_root = true; phpn_gc_add_root(&last_dir, sizeof last_dir); }
            last_dir = r;
        }
        return r;
    }
    phpn_default_ctx();
    (void)self_; (void)argc;
    Value p = S(ARG(0));
    char *path = phpn_alloc_atomic(p.len + 1);
    memcpy(path, p.s->data, p.len);
    path[p.len] = 0;
    DIR *d = opendir(path);
    if (!d) {
        char b[512];
        snprintf(b, sizeof b, "opendir(): Failed to open directory: No such file or directory");
        warn_caller(b);
        return FALSE_V;
    }
    Value names = phpn_arr(16);
    struct dirent *de;
    while ((de = readdir(d))) phpn_arr_push(names.a, phpn_str_cstr(de->d_name));
    closedir(d);
    Value r = phpn_res_new(NULL, false);
    DirRes *dr = phpn_alloc(sizeof(DirRes));
    dr->r = *r.r;
    dr->r.kind = RES_DIR;
    dr->names = names;
    dr->pos = 0;
    r.r = &dr->r;
    if (!last_dir_root) { last_dir_root = true; phpn_gc_add_root(&last_dir, sizeof last_dir); }
    last_dir = r;
    return r;
}
static DirRes *dir_arg(int argc, Value *argv, const char *fn) {
    Value h = argc > 0 && ARG(0).t != T_NULL ? ARG(0) : last_dir;
    if (h.t != T_RESOURCE || h.r->kind != RES_DIR) {
        if (h.t == T_NULL) phpn_throwf(&cls_TypeError, "%s(): No resource supplied", fn);
        phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($dir_handle) must be a valid Directory resource", fn);
    }
    if (h.r->closed) phpn_throwf(&cls_TypeError, "%s(): supplied resource is not a valid Directory resource", fn);
    return (DirRes *)h.r;
}
PHPN_BUILTIN(readdir) { { Value h_ = argc > 0 && ARG(0).t != T_NULL ? ARG(0) : last_dir; if (PHPN_USTREAM(h_)) return phpn_ustream_call("readdir", 1, &h_); }
    (void)self_;
    DirRes *d = dir_arg(argc, argv, "readdir");
    if (d->pos >= d->names.a->count) return FALSE_V;
    return d->names.a->e[d->pos++].val;
}
PHPN_BUILTIN(rewinddir) { { Value h_ = argc > 0 && ARG(0).t != T_NULL ? ARG(0) : last_dir; if (PHPN_USTREAM(h_)) return phpn_ustream_call("rewinddir", 1, &h_); } (void)self_; dir_arg(argc, argv, "rewinddir")->pos = 0; return PHPN_NULL; }
PHPN_BUILTIN(closedir) { { Value h_ = argc > 0 && ARG(0).t != T_NULL ? ARG(0) : last_dir; if (PHPN_USTREAM(h_)) return phpn_ustream_call("closedir", 1, &h_); }
    (void)self_;
    DirRes *d = dir_arg(argc, argv, "closedir");
    d->r.closed = true;
    return PHPN_NULL;
}

/* ===================== iconv (UTF-8, ISO-8859-1, ISO-8859-15, Windows-1252, ASCII, UTF-16/32) ===================== */

enum { ENC_BAD, ENC_UTF8, ENC_LATIN1, ENC_LATIN9, ENC_CP1252, ENC_ASCII, ENC_UTF16LE, ENC_UTF16BE, ENC_UTF32LE, ENC_UTF32BE };
static int enc_lookup(const char *s, size_t n, bool *translit, bool *ignore) {
    char b[64];
    size_t k = 0;
    *translit = *ignore = false;
    for (size_t i = 0; i < n && k < sizeof b - 1; i++) b[k++] = (char)toupper((unsigned char)s[i]);
    b[k] = 0;
    char *sl = strstr(b, "//");
    if (sl) {
        if (strstr(sl, "TRANSLIT")) *translit = true;
        if (strstr(sl, "IGNORE")) *ignore = true;
        *sl = 0;
    }
    static const struct { const char *n; int e; } T[] = {
        {"UTF-8", ENC_UTF8}, {"UTF8", ENC_UTF8}, {"ISO-8859-1", ENC_LATIN1}, {"ISO8859-1", ENC_LATIN1}, {"LATIN1", ENC_LATIN1},
        {"ISO-8859-15", ENC_LATIN9}, {"LATIN9", ENC_LATIN9}, {"WINDOWS-1252", ENC_CP1252}, {"CP1252", ENC_CP1252},
        {"ASCII", ENC_ASCII}, {"US-ASCII", ENC_ASCII}, {"UTF-16LE", ENC_UTF16LE}, {"UTF-16BE", ENC_UTF16BE},
        {"UTF-32LE", ENC_UTF32LE}, {"UTF-32BE", ENC_UTF32BE}, {"UCS-2LE", ENC_UTF16LE}, {"UCS-2BE", ENC_UTF16BE},
    };
    for (size_t i = 0; i < sizeof T / sizeof *T; i++) if (strcmp(b, T[i].n) == 0) return T[i].e;
    return ENC_BAD;
}
static const uint16_t CP1252_HI[32] = {0x20AC, 0, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x02C6, 0x2030, 0x0160, 0x2039, 0x0152, 0, 0x017D, 0,
                                       0, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161, 0x203A, 0x0153, 0, 0x017E, 0x0178};
static const struct { uint16_t cp; uint8_t b; } LATIN9[] = {{0x20AC, 0xA4}, {0x0160, 0xA6}, {0x0161, 0xA8}, {0x017D, 0xB4}, {0x017E, 0xB8},
                                                         {0x0152, 0xBC}, {0x0153, 0xBD}, {0x0178, 0xBE}};

/* next code point of the input; -1 = invalid, -2 = end */
static int32_t dec_next(int enc, const unsigned char **pp, const unsigned char *e) {
    const unsigned char *p = *pp;
    if (p >= e) return -2;
    switch (enc) {
    case ENC_UTF8: {
        unsigned c = p[0];
        int len = c < 0x80 ? 1 : (c >> 5) == 6 ? 2 : (c >> 4) == 14 ? 3 : (c >> 3) == 30 ? 4 : 0;
        if (!len || p + len > e) { *pp = p + 1; return -1; }
        uint32_t v = len == 1 ? c : len == 2 ? (c & 31) : len == 3 ? (c & 15) : (c & 7);
        for (int k = 1; k < len; k++) {
            if ((p[k] & 0xC0) != 0x80) { *pp = p + 1; return -1; }
            v = v << 6 | (p[k] & 63);
        }
        if ((len == 2 && v < 0x80) || (len == 3 && v < 0x800) || (len == 4 && (v < 0x10000 || v > 0x10FFFF)) || (v >= 0xD800 && v <= 0xDFFF)) { *pp = p + 1; return -1; }
        *pp = p + len;
        return (int32_t)v;
    }
    case ENC_LATIN1: *pp = p + 1; return p[0];
    case ENC_LATIN9: {
        *pp = p + 1;
        for (size_t i = 0; i < sizeof LATIN9 / sizeof *LATIN9; i++) if (LATIN9[i].b == p[0]) return LATIN9[i].cp;
        return p[0];
    }
    case ENC_CP1252: *pp = p + 1; if (p[0] >= 0x80 && p[0] < 0xA0) return CP1252_HI[p[0] - 0x80] ? CP1252_HI[p[0] - 0x80] : -1; return p[0];
    case ENC_ASCII: *pp = p + 1; return p[0] < 0x80 ? p[0] : -1;
    case ENC_UTF16LE: case ENC_UTF16BE: {
        if (p + 2 > e) { *pp = e; return -1; }
        uint32_t u = enc == ENC_UTF16LE ? (uint32_t)(p[0] | p[1] << 8) : (uint32_t)(p[0] << 8 | p[1]);
        *pp = p + 2;
        if (u >= 0xD800 && u < 0xDC00 && p + 4 <= e) {
            uint32_t l = enc == ENC_UTF16LE ? (uint32_t)(p[2] | p[3] << 8) : (uint32_t)(p[2] << 8 | p[3]);
            if (l >= 0xDC00 && l < 0xE000) { *pp = p + 4; return (int32_t)(0x10000 + ((u - 0xD800) << 10) + (l - 0xDC00)); }
        }
        return (u >= 0xD800 && u < 0xE000) ? -1 : (int32_t)u;
    }
    default: {
        if (p + 4 > e) { *pp = e; return -1; }
        uint32_t u = enc == ENC_UTF32LE ? (uint32_t)(p[0] | p[1] << 8 | p[2] << 16 | (uint32_t)p[3] << 24) : ((uint32_t)p[0] << 24 | p[1] << 16 | p[2] << 8 | p[3]);
        *pp = p + 4;
        return u > 0x10FFFF ? -1 : (int32_t)u;
    }
    }
}

static const char *translit(uint32_t cp) {
    switch (cp) {
    case 0x20AC: return "EUR";
    case 0x2018: case 0x2019: case 0x201A: return "'";
    case 0x201C: case 0x201D: case 0x201E: return "\"";
    case 0x2013: case 0x2014: return "-";
    case 0x2026: return "...";
    case 0x2122: return "TM";
    case 0xA9: return "(C)";
    case 0xAE: return "(R)";
    case 0xAB: return "<<";
    case 0xBB: return ">>";
    case 0xA0: return " ";
    case 0xDF: return "ss";
    case 0xC6: return "AE";
    case 0xE6: return "ae";
    case 0x152: return "OE";
    case 0x153: return "oe";
    }
    return NULL;
}

/* appends cp in enc; false if it cannot be represented */
static bool enc_put(Value *out, int enc, uint32_t cp) {
    char b[4];
    switch (enc) {
    case ENC_UTF8:
        if (cp < 0x80) { b[0] = (char)cp; phpn_str_append_own(out, b, 1); }
        else if (cp < 0x800) { b[0] = (char)(0xC0 | cp >> 6); b[1] = (char)(0x80 | (cp & 63)); phpn_str_append_own(out, b, 2); }
        else if (cp < 0x10000) { b[0] = (char)(0xE0 | cp >> 12); b[1] = (char)(0x80 | (cp >> 6 & 63)); b[2] = (char)(0x80 | (cp & 63)); phpn_str_append_own(out, b, 3); }
        else { b[0] = (char)(0xF0 | cp >> 18); b[1] = (char)(0x80 | (cp >> 12 & 63)); b[2] = (char)(0x80 | (cp >> 6 & 63)); b[3] = (char)(0x80 | (cp & 63)); phpn_str_append_own(out, b, 4); }
        return true;
    case ENC_LATIN1: if (cp > 0xFF) return false; b[0] = (char)cp; phpn_str_append_own(out, b, 1); return true;
    case ENC_LATIN9:
        for (size_t i = 0; i < sizeof LATIN9 / sizeof *LATIN9; i++) if (LATIN9[i].cp == cp) { b[0] = (char)LATIN9[i].b; phpn_str_append_own(out, b, 1); return true; }
        if (cp > 0xFF || cp == 0xA4 || cp == 0xA6 || cp == 0xA8 || cp == 0xB4 || cp == 0xB8 || cp == 0xBC || cp == 0xBD || cp == 0xBE) return false;
        b[0] = (char)cp; phpn_str_append_own(out, b, 1); return true;
    case ENC_CP1252:
        if (cp < 0x80 || (cp >= 0xA0 && cp <= 0xFF)) { b[0] = (char)cp; phpn_str_append_own(out, b, 1); return true; }
        for (int i = 0; i < 32; i++) if (CP1252_HI[i] && CP1252_HI[i] == cp) { b[0] = (char)(0x80 + i); phpn_str_append_own(out, b, 1); return true; }
        return false;
    case ENC_ASCII: if (cp > 0x7F) return false; b[0] = (char)cp; phpn_str_append_own(out, b, 1); return true;
    case ENC_UTF16LE: case ENC_UTF16BE: {
        uint32_t units[2];
        int n = 1;
        if (cp >= 0x10000) { units[0] = 0xD800 + ((cp - 0x10000) >> 10); units[1] = 0xDC00 + ((cp - 0x10000) & 0x3FF); n = 2; }
        else units[0] = cp;
        for (int k = 0; k < n; k++) {
            if (enc == ENC_UTF16LE) { b[0] = (char)(units[k] & 0xFF); b[1] = (char)(units[k] >> 8); }
            else { b[0] = (char)(units[k] >> 8); b[1] = (char)(units[k] & 0xFF); }
            phpn_str_append_own(out, b, 2);
        }
        return true;
    }
    default:
        if (enc == ENC_UTF32LE) { b[0] = (char)cp; b[1] = (char)(cp >> 8); b[2] = (char)(cp >> 16); b[3] = (char)(cp >> 24); }
        else { b[0] = (char)(cp >> 24); b[1] = (char)(cp >> 16); b[2] = (char)(cp >> 8); b[3] = (char)cp; }
        phpn_str_append_own(out, b, 4);
        return true;
    }
}

PHPN_BUILTIN(iconv) {
    (void)self_; (void)argc;
    Value from = S(ARG(0)), to = S(ARG(1)), str = S(ARG(2));
    bool t1, i1, tr, ig;
    int fe = enc_lookup(from.s->data, from.len, &t1, &i1), te = enc_lookup(to.s->data, to.len, &tr, &ig);
    if (fe == ENC_BAD || te == ENC_BAD) {
        char b[256];
        snprintf(b, sizeof b, "iconv(): Wrong encoding, conversion from \"%.*s\" to \"%.*s\" is not allowed", (int)from.len, from.s->data, (int)to.len, to.s->data);
        warn_caller(b);
        return FALSE_V;
    }
    const unsigned char *p = (const unsigned char *)str.s->data, *e = p + str.len;
    Value out = phpn_str("", 0);
    int32_t cp;
    while ((cp = dec_next(fe, &p, e)) != -2) {
        if (cp == -1) {
            if (ig) continue;
            warn_caller("iconv(): Detected an illegal character in input string");
            return FALSE_V;
        }
        if (enc_put(&out, te, (uint32_t)cp)) continue;
        if (tr) {
            const char *t = translit((uint32_t)cp);
            if (t) { while (*t) enc_put(&out, te, (unsigned char)*t++); continue; }
            enc_put(&out, te, '?');
            continue;
        }
        if (ig) continue;
        warn_caller("iconv(): Detected an illegal character in input string");
        return FALSE_V;
    }
    return phpn_str_own_finish(out);
}

static int enc_of(int argc, Value *argv, int i, const char *fn) {
    if (!HAS(i)) return ENC_UTF8;
    Value n = S(ARG(i));
    bool t, ig;
    int e = enc_lookup(n.s->data, n.len, &t, &ig);
    if (e == ENC_BAD) {
        char b[160];
        snprintf(b, sizeof b, "%s(): Wrong encoding, conversion from \"%.*s\" to \"UCS-4LE\" is not allowed", fn, (int)n.len, n.s->data);
        warn_caller(b);
    }
    return e;
}
/* code point offsets of s in enc */
static size_t cp_offsets(Value s, int enc, size_t **offs) {
    size_t *o = phpn_alloc_atomic(sizeof(size_t) * (s.len + 1));
    const unsigned char *b = (const unsigned char *)s.s->data, *p = b, *e = b + s.len;
    size_t n = 0;
    while (p < e) { o[n++] = (size_t)(p - b); dec_next(enc, &p, e); }
    o[n] = s.len;
    *offs = o;
    return n;
}
PHPN_BUILTIN(iconv_strlen) {
    (void)self_;
    int enc = enc_of(argc, argv, 1, "iconv_strlen");
    if (enc == ENC_BAD) return FALSE_V;
    size_t *o;
    return phpn_int((int64_t)cp_offsets(S(ARG(0)), enc, &o));
}
PHPN_BUILTIN(iconv_substr) {
    (void)self_;
    int enc = enc_of(argc, argv, 3, "iconv_substr");
    if (enc == ENC_BAD) return FALSE_V;
    Value s = S(ARG(0));
    size_t *o;
    int64_t n = (int64_t)cp_offsets(s, enc, &o), off = phpn_to_int(ARG(1));
    if (off < 0) { off += n; if (off < 0) off = 0; }
    if (off > n) return phpn_str("", 0);
    int64_t len = HAS(2) ? phpn_to_int(ARG(2)) : n - off;
    if (len < 0) { len = n - off + len; if (len < 0) len = 0; }
    if (off + len > n) len = n - off;
    return phpn_str(s.s->data + o[off], o[off + len] - o[off]);
}
static Value iconv_pos(int argc, Value *argv, bool rev, const char *fn) {
    int enc = enc_of(argc, argv, rev ? 2 : 3, fn);
    if (enc == ENC_BAD) return FALSE_V;
    Value h = S(ARG(0)), nd = S(ARG(1));
    if (nd.len == 0) return FALSE_V;
    size_t *o;
    int64_t n = (int64_t)cp_offsets(h, enc, &o), off = !rev && HAS(2) ? phpn_to_int(ARG(2)) : 0;
    if (off < 0) off += n;
    if (off < 0 || off > n) phpn_throwf(&cls_ValueError, "%s(): Argument #3 ($offset) must be contained in argument #1 ($haystack)", fn);
    int64_t found = -1;
    for (int64_t i = off; i < n; i++) {
        if (h.len - o[i] >= nd.len && memcmp(h.s->data + o[i], nd.s->data, nd.len) == 0) { found = i; if (!rev) break; }
    }
    return found < 0 ? FALSE_V : phpn_int(found);
}
PHPN_BUILTIN(iconv_strpos) { (void)self_; return iconv_pos(argc, argv, false, "iconv_strpos"); }
PHPN_BUILTIN(iconv_strrpos) { (void)self_; return iconv_pos(argc, argv, true, "iconv_strrpos"); }
PHPN_BUILTIN(iconv_get_encoding) { (void)self_; (void)argc; (void)argv; return phpn_str_cstr("UTF-8"); }
PHPN_BUILTIN(iconv_set_encoding) { (void)self_; (void)argc; (void)argv; return phpn_bool(true); }
