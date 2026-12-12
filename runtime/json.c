/*
 * json_encode / json_decode / json_last_error(_msg), following PHP 8.3's ext/json (encoder, re2c scanner and bison
 * parser) rule by rule: flags, error codes and the order in which errors are found are the same.
 *
 * Speed: the encoder writes into one growing string buffer (no temporary strings, no per-token capacity checks), and
 * strings are scanned eight bytes at a time for the few characters that need escaping. The decoder lexes straight
 * from the input; a string without escapes is one exact-size copy, object keys repeat (every record of a list has the
 * same keys) so short keys are interned per call together with their hash, and arrays/objects are built with their
 * final size from the members collected on a stack.
 */
#include "phpn.h"

#include <errno.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

enum {
    J_HEX_TAG = 1, J_HEX_AMP = 2, J_HEX_APOS = 4, J_HEX_QUOT = 8, J_FORCE_OBJECT = 16, J_NUMERIC_CHECK = 32,
    J_UNESCAPED_SLASHES = 64, J_PRETTY_PRINT = 128, J_UNESCAPED_UNICODE = 256, J_PARTIAL_OUTPUT_ON_ERROR = 512,
    J_PRESERVE_ZERO_FRACTION = 1024, J_UNESCAPED_LINE_TERMINATORS = 2048,
    J_OBJECT_AS_ARRAY = 1, J_BIGINT_AS_STRING = 2,
    J_INVALID_UTF8_IGNORE = 1048576, J_INVALID_UTF8_SUBSTITUTE = 2097152, J_THROW_ON_ERROR = 4194304
};
enum {
    JE_NONE = 0, JE_DEPTH, JE_STATE_MISMATCH, JE_CTRL_CHAR, JE_SYNTAX, JE_UTF8, JE_RECURSION, JE_INF_OR_NAN,
    JE_UNSUPPORTED_TYPE, JE_INVALID_PROPERTY_NAME, JE_UTF16, JE_NON_BACKED_ENUM
};

static int json_error; /* json_last_error() */
/* PHP 8.6: where the last decoding error is (1-based line and column in characters; 0: no location) */
static uint64_t json_err_line, json_err_col;

static const char *json_msg(int code) {
    switch (code) {
    case JE_NONE: return "No error";
    case JE_DEPTH: return "Maximum stack depth exceeded";
    case JE_STATE_MISMATCH: return "State mismatch (invalid or malformed JSON)";
    case JE_CTRL_CHAR: return "Control character error, possibly incorrectly encoded";
    case JE_SYNTAX: return "Syntax error";
    case JE_UTF8: return "Malformed UTF-8 characters, possibly incorrectly encoded";
    case JE_RECURSION: return "Recursion detected";
    case JE_INF_OR_NAN: return "Inf and NaN cannot be JSON encoded";
    case JE_UNSUPPORTED_TYPE: return "Type is not supported";
    case JE_INVALID_PROPERTY_NAME: return "The decoded property name is invalid";
    case JE_UTF16: return "Single unpaired UTF-16 surrogate in unicode escape";
    case JE_NON_BACKED_ENUM: return "Non-backed enums have no default serialization";
    default: return "Unknown error";
    }
}

/* the error message, with " near location L:C" after a decoding error (PHP 8.6) */
static Value json_msg_loc(int code, uint64_t line, uint64_t col) {
    if (!code || !line || !col) return phpn_str_cstr(json_msg(code));
    char buf[160];
    int n = snprintf(buf, sizeof buf, "%s near location %llu:%llu", json_msg(code), (unsigned long long)line, (unsigned long long)col);
    return phpn_str(buf, (size_t)n);
}

__attribute__((noreturn)) static void json_throw_at(int code, uint64_t line, uint64_t col) {
    Value args[2] = {json_msg_loc(code, line, col), phpn_int(code)};
    Value ex = phpn_new(&cls_JsonException);
    if (cls_JsonException.ctor) cls_JsonException.ctor(ex, &cls_JsonException, 2, args);
    phpn_throw(ex);
}

__attribute__((noreturn)) static void json_throw(int code) {
    Value args[2] = {phpn_str_cstr(json_msg(code)), phpn_int(code)};
    Value ex = phpn_new(&cls_JsonException);
    if (cls_JsonException.ctor) cls_JsonException.ctor(ex, &cls_JsonException, 2, args);
    phpn_throw(ex);
}

/* eight bytes at a time: flags (high bit of a byte) every byte that is < n / == b; exact for the lowest flagged byte
 * (the borrows of the subtraction can only flag bytes above a real match) */
#define ONES 0x0101010101010101ULL
#define HIGHS 0x8080808080808080ULL
static inline uint64_t swar_eq(uint64_t x, unsigned b) { x ^= ONES * b; return (x - ONES) & ~x & HIGHS; }
static inline uint64_t swar_lt(uint64_t x, unsigned n) { return (x - ONES * n) & ~x & HIGHS; }
static inline uint64_t load8(const unsigned char *p) { uint64_t w; memcpy(&w, p, 8); return w; }
static inline unsigned first_byte(uint64_t m) {
#if defined(__BYTE_ORDER__) && __BYTE_ORDER__ == __ORDER_BIG_ENDIAN__
    return (unsigned)__builtin_clzll(m) >> 3;
#else
    return (unsigned)__builtin_ctzll(m) >> 3;
#endif
}

/* ======================= output buffer ======================= */

typedef struct { PBuf *b; size_t n, cap; } JOut;

static void jo_init(JOut *o, size_t cap) {
    o->b = phpn_alloc_string(sizeof(PBuf) + cap + 1);
    o->n = 0;
    o->cap = cap;
}

static __attribute__((noinline)) void jo_grow(JOut *o, size_t k) {
    size_t cap = o->cap * 2;
    if (cap < o->n + k) cap = o->n + k;
    if (cap > UINT32_MAX) {
        if (o->n + k > UINT32_MAX) phpn_fatal("String size overflow");
        cap = UINT32_MAX;
    }
    o->b = phpn_realloc(o->b, sizeof(PBuf) + cap + 1);
    o->cap = cap;
}

static inline char *jo_reserve(JOut *o, size_t k) {
    if (__builtin_expect(o->n + k > o->cap, 0)) jo_grow(o, k);
    return o->b->data + o->n;
}
static inline void jo_put(JOut *o, const char *s, size_t k) { memcpy(jo_reserve(o, k), s, k); o->n += k; }
static inline void jo_c(JOut *o, char c) { *jo_reserve(o, 1) = c; o->n++; }

static Value jo_finish(JOut *o) {
    if (o->n <= 1) return phpn_str(o->b->data, o->n);
    if (o->n <= 1024 && o->cap - o->n >= 16) { /* small result: exact-size copy, the buffer is freed now */
        Value r = phpn_str(o->b->data, o->n);
        phpn_free(o->b);
        return r;
    }
    if (o->cap - o->n > o->n) { /* a large buffer that is mostly empty: give the rest back */
        o->b = phpn_realloc(o->b, sizeof(PBuf) + o->n + 1);
        o->cap = o->n;
    }
    PBuf *b = o->b;
    b->cap = (uint32_t)o->cap;
    b->used = (uint32_t)o->n;
    b->data[o->n] = 0;
    Value v;
    v.t = T_STRING;
    v.len = (uint32_t)o->n;
    v.s = b;
    return v;
}

/* ======================= encoder ======================= */

typedef struct {
    JOut o;
    int64_t flags;
    int depth, max_depth;
    int err;
    PObj **busy; /* objects being encoded (recursion detection) */
    int nbusy, capbusy;
    /* encoded member keys by string buffer: the records of a list share their key strings (literal keys, interned
     * json_decode keys). Holding the buffer pointer here keeps it alive, so it cannot be reused for another string. */
    struct { PBuf *s; uint32_t len, n; char out[40]; } kc[64];
} JE;

static const char hexd[] = "0123456789abcdef";

static bool je_value(JE *e, Value v);

static void je_indent(JE *e) {
    if (!(e->flags & J_PRETTY_PRINT)) return;
    size_t k = 1 + 4 * (size_t)e->depth;
    char *d = jo_reserve(&e->o, k);
    d[0] = '\n';
    memset(d + 1, ' ', k - 1);
    e->o.n += k;
}

static inline void je_u(JOut *o, unsigned cp) {
    char *d = jo_reserve(o, 6);
    d[0] = '\\'; d[1] = 'u';
    d[2] = hexd[(cp >> 12) & 15]; d[3] = hexd[(cp >> 8) & 15]; d[4] = hexd[(cp >> 4) & 15]; d[5] = hexd[cp & 15];
    o->n += 6;
}

/* PHP's php_next_utf8_char(): the code point at s (n bytes left, s[0] >= 0x80), or -1 for an invalid sequence;
 * *adv is the number of bytes consumed either way */
static int utf8_next(const unsigned char *s, size_t n, size_t *adv) {
#define LEAD(c) ((c) < 0x80 || ((c) >= 0xC2 && (c) <= 0xF4))
#define TRAIL(c) ((c) >= 0x80 && (c) <= 0xBF)
    unsigned c = s[0];
    if (c < 0xC2) { *adv = 1; return -1; }
    if (c < 0xE0) {
        if (n < 2) { *adv = 1; return -1; }
        if (!TRAIL(s[1])) { *adv = LEAD(s[1]) ? 1 : 2; return -1; }
        *adv = 2;
        return (int)(((c & 0x1F) << 6) | (s[1] & 0x3F));
    }
    if (c < 0xF0) {
        if (n < 3 || !TRAIL(s[1]) || !TRAIL(s[2])) {
            if (n < 2 || LEAD(s[1])) *adv = 1;
            else if (n < 3 || LEAD(s[2])) *adv = 2;
            else *adv = 3;
            return -1;
        }
        unsigned cp = ((c & 0x0F) << 12) | ((s[1] & 0x3Fu) << 6) | (s[2] & 0x3Fu);
        *adv = 3;
        if (cp < 0x800 || (cp >= 0xD800 && cp <= 0xDFFF)) return -1;
        return (int)cp;
    }
    if (c < 0xF5) {
        if (n < 4 || !TRAIL(s[1]) || !TRAIL(s[2]) || !TRAIL(s[3])) {
            if (n < 2 || LEAD(s[1])) *adv = 1;
            else if (n < 3 || LEAD(s[2])) *adv = 2;
            else if (n < 4 || LEAD(s[3])) *adv = 3;
            else *adv = 4;
            return -1;
        }
        unsigned cp = ((c & 0x07) << 18) | ((s[1] & 0x3Fu) << 12) | ((s[2] & 0x3Fu) << 6) | (s[3] & 0x3Fu);
        *adv = 4;
        if (cp < 0x10000 || cp > 0x10FFFF) return -1;
        return (int)cp;
    }
    *adv = 1;
    return -1;
#undef LEAD
#undef TRAIL
}

/* bytes that may need escaping: controls, '"', '\\', '/', non-ASCII, and <>&' (only with the JSON_HEX_* flags) */
static const uint8_t esc_special[256] = {
    [0 ... 0x1F] = 1, ['"'] = 1, ['\\'] = 1, ['/'] = 1, ['<'] = 2, ['>'] = 2, ['&'] = 2, ['\''] = 2, [0x80 ... 0xFF] = 1};

static void je_double(JE *e, double d);

/* php_json_escape_string(); false on invalid UTF-8 (the error is recorded) */
static bool je_string(JE *e, const char *str, size_t len, int64_t flags) {
    JOut *o = &e->o;
    if (len == 0) { jo_put(o, "\"\"", 2); return true; }
    if (flags & J_NUMERIC_CHECK) {
        int64_t iv; double dv; bool trailing;
        int t = phpn_numeric(str, len, &iv, &dv, &trailing);
        if (t && !trailing) {
            if (t == T_INT) { char b[24]; jo_put(o, b, phpn_fmt_int(b, iv)); return true; }
            if (isfinite(dv)) { je_double(e, dv); return true; }
        }
    }
    size_t checkpoint = o->n;
    const unsigned char *s = (const unsigned char *)str;
    /* worst case: \uXXXX for every byte (invalid bytes as �: 6 bytes each) plus the quotes */
    jo_reserve(o, len + 2);
    o->b->data[o->n++] = '"';
    const bool hex = (flags & (J_HEX_TAG | J_HEX_AMP | J_HEX_APOS | J_HEX_QUOT)) != 0;
    const bool raw_unicode = (flags & J_UNESCAPED_UNICODE) != 0;
    size_t i = 0, run = 0; /* s[run..i) is copied as is */
    while (i < len) {
        /* find the next byte that may need attention */
        if (!hex) {
            while (i + 8 <= len) {
                uint64_t w = load8(s + i);
                uint64_t m = swar_lt(w, 0x20) | swar_eq(w, '"') | swar_eq(w, '\\') | swar_eq(w, '/') | (w & HIGHS);
                if (m) { i += first_byte(m); goto found; }
                i += 8;
            }
            while (i < len && esc_special[s[i]] != 1) i++;
        } else {
            while (i < len && !esc_special[s[i]]) i++;
        }
        if (i >= len) break;
    found:;
        unsigned c = s[i];
        if (c >= 0x80) {
            size_t adv;
            int cp = utf8_next(s + i, len - i, &adv);
            if (cp >= 0 && raw_unicode && ((flags & J_UNESCAPED_LINE_TERMINATORS) || cp < 0x2028 || cp > 0x2029)) {
                i += adv; /* stays in the run */
                continue;
            }
            jo_put(o, (const char *)s + run, i - run);
            if (cp < 0) {
                if (flags & J_INVALID_UTF8_IGNORE) {
                } else if (flags & J_INVALID_UTF8_SUBSTITUTE) {
                    if (raw_unicode) jo_put(o, "\xef\xbf\xbd", 3);
                    else jo_put(o, "\\ufffd", 6);
                } else {
                    o->n = checkpoint;
                    e->err = JE_UTF8;
                    if (flags & J_PARTIAL_OUTPUT_ON_ERROR) jo_put(o, "null", 4);
                    return false;
                }
            } else if (cp >= 0x10000) {
                unsigned u = (unsigned)cp - 0x10000;
                je_u(o, 0xD800 | (u >> 10));
                je_u(o, 0xDC00 | (u & 0x3FF));
            } else je_u(o, (unsigned)cp);
            i += adv;
            run = i;
            continue;
        }
        const char *rep = NULL;
        size_t rn = 2;
        switch (c) {
        case '"': if (flags & J_HEX_QUOT) { rep = "\\u0022"; rn = 6; } else rep = "\\\""; break;
        case '\\': rep = "\\\\"; break;
        case '/': if (!(flags & J_UNESCAPED_SLASHES)) rep = "\\/"; break;
        case '\b': rep = "\\b"; break;
        case '\f': rep = "\\f"; break;
        case '\n': rep = "\\n"; break;
        case '\r': rep = "\\r"; break;
        case '\t': rep = "\\t"; break;
        case '<': if (flags & J_HEX_TAG) { rep = "\\u003C"; rn = 6; } break;
        case '>': if (flags & J_HEX_TAG) { rep = "\\u003E"; rn = 6; } break;
        case '&': if (flags & J_HEX_AMP) { rep = "\\u0026"; rn = 6; } break;
        case '\'': if (flags & J_HEX_APOS) { rep = "\\u0027"; rn = 6; } break;
        default: /* control character */
            jo_put(o, (const char *)s + run, i - run);
            je_u(o, c);
            run = ++i;
            continue;
        }
        if (!rep) { i++; continue; } /* nothing to escape after all: stays in the run */
        jo_put(o, (const char *)s + run, i - run);
        jo_put(o, rep, rn);
        run = ++i;
    }
    jo_put(o, (const char *)s + run, len - run);
    jo_c(o, '"');
    return true;
}

static void je_double(JE *e, double d) {
    char buf[64];
    size_t n = phpn_fmt_double_prec(buf, d, phpn_serialize_precision);
    bool dot = false;
    for (size_t k = 0; k < n; k++) {
        if (buf[k] == 'E') buf[k] = 'e'; /* json_encode(1e25) is 1.0e+25 */
        else if (buf[k] == '.') dot = true;
    }
    if ((e->flags & J_PRESERVE_ZERO_FRACTION) && !dot) { buf[n++] = '.'; buf[n++] = '0'; }
    jo_put(&e->o, buf, n);
}

static bool busy_has(JE *e, PObj *o) {
    for (int i = 0; i < e->nbusy; i++) if (e->busy[i] == o) return true;
    return false;
}
static void busy_push(JE *e, PObj *o) {
    if (e->nbusy == e->capbusy) {
        e->capbusy = e->capbusy ? e->capbusy * 2 : 16;
        e->busy = phpn_realloc(e->busy, (size_t)e->capbusy * sizeof(PObj *));
    }
    e->busy[e->nbusy++] = o;
}
static void busy_pop(JE *e, PObj *o) {
    for (int i = e->nbusy - 1; i >= 0; i--)
        if (e->busy[i] == o) { e->busy[i] = e->busy[--e->nbusy]; return; }
}

/* a member key of an object: escaped (without JSON_NUMERIC_CHECK); with partial output, an invalid one becomes "" */
static void je_key_str(JE *e, const char *k, size_t n) {
    if (!je_string(e, k, n, e->flags & ~(int64_t)J_NUMERIC_CHECK) && (e->flags & J_PARTIAL_OUTPUT_ON_ERROR)) {
        e->o.n -= 4;
        jo_put(&e->o, "\"\"", 2);
    }
    if (e->flags & J_PRETTY_PRINT) jo_put(&e->o, ": ", 2);
    else jo_c(&e->o, ':');
}

static void je_key(JE *e, Value k) {
    if (k.t != T_INT) {
        unsigned ci = (unsigned)((((uint64_t)(uintptr_t)k.s + k.len) * 0x9E3779B97F4A7C15ULL) >> 58);
        if (e->kc[ci].s == k.s && e->kc[ci].len == k.len) { jo_put(&e->o, e->kc[ci].out, e->kc[ci].n); return; }
        size_t start = e->o.n;
        int err = e->err;
        je_key_str(e, k.s->data, k.len);
        size_t n = e->o.n - start;
        if (e->err == err && n <= sizeof e->kc[ci].out) {
            e->kc[ci].s = k.s;
            e->kc[ci].len = k.len;
            e->kc[ci].n = (uint32_t)n;
            memcpy(e->kc[ci].out, e->o.b->data + start, n);
        }
        return;
    }
    char *d = jo_reserve(&e->o, 26);
    d[0] = '"';
    size_t n = phpn_fmt_int(d + 1, k.i);
    d[n + 1] = '"';
    e->o.n += n + 2;
    if (e->flags & J_PRETTY_PRINT) jo_put(&e->o, ": ", 2);
    else jo_c(&e->o, ':');
}

/* the end of an array or object: depth check after the members, as in PHP */
static bool je_close(JE *e, bool any, char close) {
    if (e->depth > e->max_depth) {
        e->err = JE_DEPTH;
        if (!(e->flags & J_PARTIAL_OUTPUT_ON_ERROR)) return false;
    }
    e->depth--;
    if (any) je_indent(e);
    jo_c(&e->o, close);
    return true;
}

static bool je_array_items(JE *e, PArr *a);
static bool je_array(JE *e, PArr *a) {
    /* an array that contains itself (through a reference) */
    if (busy_has(e, (PObj *)a)) {
        e->err = JE_RECURSION;
        jo_put(&e->o, "null", 4);
        return false;
    }
    busy_push(e, (PObj *)a);
    bool ok = je_array_items(e, a);
    busy_pop(e, (PObj *)a);
    return ok;
}
static bool je_array_items(JE *e, PArr *a) {
    a = phpn_arr_plain(a);
    bool list = !(e->flags & J_FORCE_OBJECT);
    if (list && !(a->packed && a->count == a->used)) {
        int64_t i = 0;
        for (uint32_t k = 0; k < a->used; k++) {
            PEntry *en = &a->e[k];
            if (en->key.t == T_UNDEF) continue;
            if (en->key.t != T_INT || en->key.i != i) { list = false; break; }
            i++;
        }
    }
    jo_c(&e->o, list ? '[' : '{');
    e->depth++;
    bool any = false;
    const bool partial = (e->flags & J_PARTIAL_OUTPUT_ON_ERROR) != 0;
    for (uint32_t k = 0; k < a->used; k++) {
        PEntry *en = &a->e[k];
        if (en->key.t == T_UNDEF) continue;
        if (any) jo_c(&e->o, ',');
        any = true;
        je_indent(e);
        if (!list) je_key(e, en->key);
        if (!je_value(e, en->val) && !partial) return false;
    }
    return je_close(e, any, list ? ']' : '}');
}

/* public properties of a plain object, declared ones first, then dynamic ones */
static bool je_object_props(JE *e, PObj *o) {
    if (o->lazy) o = phpn_lazy_init(o); /* json_encode() initializes a lazy object (a proxy: its real instance) */
    if (busy_has(e, o)) {
        e->err = JE_RECURSION;
        jo_put(&e->o, "null", 4);
        return false;
    }
    busy_push(e, o);
    jo_c(&e->o, '{');
    e->depth++;
    bool any = false;
    const bool partial = (e->flags & J_PARTIAL_OUTPUT_ON_ERROR) != 0;
    for (int i = 0; i < o->cls->n_props; i++) {
        const PPropInfo *p = &o->cls->props[i];
        Value pv;
        if (p->vis != VIS_PUBLIC || !phpn_prop_value(o, i, &pv)) continue;
        if (any) jo_c(&e->o, ',');
        any = true;
        je_indent(e);
        je_key_str(e, p->name, p->len);
        if (!je_value(e, pv) && !partial) { busy_pop(e, o); return false; }
    }
    if (o->dyn) {
        PArr *d = o->dyn;
        for (uint32_t i = 0; i < d->used; i++) {
            PEntry *en = &d->e[i];
            if (en->key.t == T_UNDEF) continue;
            if (any) jo_c(&e->o, ',');
            any = true;
            je_indent(e);
            je_key(e, en->key);
            if (!je_value(e, en->val) && !partial) { busy_pop(e, o); return false; }
        }
    }
    busy_pop(e, o);
    return je_close(e, any, '}');
}

static PClass *json_serializable_class(void) {
    static PClass *c;
    static bool looked;
    if (!looked) { c = phpn_class_find("JsonSerializable", 16); looked = true; }
    return c;
}

static bool je_value(JE *e, Value v) {
    JOut *o = &e->o;
    switch (v.t) {
    case T_NULL: jo_put(o, "null", 4); return true;
    case T_BOOL: if (v.i) jo_put(o, "true", 4); else jo_put(o, "false", 5); return true;
    case T_INT: { char *d = jo_reserve(o, 24); o->n += phpn_fmt_int(d, v.i); return true; }
    case T_FLOAT:
        if (isfinite(v.f)) je_double(e, v.f);
        else { e->err = JE_INF_OR_NAN; jo_c(o, '0'); }
        return true;
    case T_STRING: return je_string(e, v.s->data, v.len, e->flags);
    case T_ARRAY: return je_array(e, v.a);
    case T_OBJECT: {
        PObj *ob = v.o;
        PClass *js = json_serializable_class();
        if (js && phpn_instanceof_cls(ob->cls, js)) {
            if (busy_has(e, ob)) {
                e->err = JE_RECURSION;
                if (e->flags & J_PARTIAL_OUTPUT_ON_ERROR) jo_put(o, "null", 4);
                return false;
            }
            const PMethodInfo *m = phpn_find_method(ob->cls, "jsonSerialize", 13);
            busy_push(e, ob);
            Value r = m && m->fn ? m->fn(v, ob->cls, 0, NULL) : PHPN_NULL;
            bool ok;
            if (r.t == T_OBJECT && r.o == ob) { busy_pop(e, ob); ok = je_object_props(e, ob); }
            else { ok = je_value(e, r); busy_pop(e, ob); }
            return ok;
        }
        if (ob->cls->flags & CLS_ENUM) {
            if (ob->cls->n_props < 2) { e->err = JE_NON_BACKED_ENUM; jo_c(o, '0'); return false; }
            return je_value(e, ob->props[1]);
        }
        PArr *pf;
        if (!ob->lazy && phpn_props_for(ob, &pf)) { /* ArrayObject: its elements, as an object */
            if (busy_has(e, ob)) {
                e->err = JE_RECURSION;
                jo_put(o, "null", 4);
                return false;
            }
            busy_push(e, ob);
            bool ok = je_object_props(e, phpn_cast(phpn_arr_value(pf), T_OBJECT).o);
            busy_pop(e, ob);
            return ok;
        }
        return je_object_props(e, ob);
    }
    case T_CLOSURE: /* a Closure object has no properties */
        if (e->depth + 1 > e->max_depth) {
            e->err = JE_DEPTH;
            if (!(e->flags & J_PARTIAL_OUTPUT_ON_ERROR)) return false;
        }
        jo_put(o, "{}", 2);
        return true;
    default:
        e->err = JE_UNSUPPORTED_TYPE;
        if (e->flags & J_PARTIAL_OUTPUT_ON_ERROR) jo_put(o, "null", 4);
        return false;
    }
}

PHPN_BUILTIN(json_encode) {
    (void)self_;
    JE e;
    memset(&e, 0, sizeof e);
    e.flags = argc > 1 ? phpn_to_int(argv[1]) : 0;
    int64_t depth = argc > 2 ? phpn_to_int(argv[2]) : 512;
    e.max_depth = depth > 0x7FFFFFFF ? 0x7FFFFFFF : depth < -0x7FFFFFFF ? -0x7FFFFFFF : (int)depth;
    jo_init(&e.o, 64);
    je_value(&e, argv[0]);
    if (!(e.flags & J_THROW_ON_ERROR) || (e.flags & J_PARTIAL_OUTPUT_ON_ERROR)) {
        json_error = e.err;
        json_err_line = json_err_col = 0;
        if (e.err && !(e.flags & J_PARTIAL_OUTPUT_ON_ERROR)) { phpn_free(e.o.b); return phpn_bool(false); }
    } else if (e.err) {
        phpn_free(e.o.b);
        json_throw(e.err);
    }
    if (e.busy) phpn_free(e.busy);
    return jo_finish(&e.o);
}

/* ======================= decoder ======================= */

enum { TK_EOI, TK_ERR, TK_LBRACE, TK_RBRACE, TK_LBRACK, TK_RBRACK, TK_COLON, TK_COMMA, TK_STR, TK_VAL };

#define JKEYS 128
/* an interned key; h == 0: an integer-like key (normalized when stored). next: the slot (+1) of the key that followed
 * this one last time, so the next key of a record with the same keys as the previous one is one compare */
typedef struct { Value key; uint64_t h; int next; } JKey;
typedef struct { Value key, val; uint64_t h; } JMember;

typedef struct {
    const unsigned char *p, *end;
    const unsigned char *tok, *start; /* the start of the last token (where an error is reported) / of the input */
    int depth, max_depth;
    int64_t flags;
    bool assoc;
    int err;
    Value tv;      /* the scalar of the last TK_STR / TK_VAL token */
    uint64_t th;   /* hash of an interned key token, 0 if none */
    JMember *st;   /* members of the open arrays/objects */
    uint32_t sn, scap;
    JKey keys[JKEYS];
    int first[16]; /* slot (+1) of the first key of the last object, by depth */
} JD;

static inline bool jd_ws(unsigned c) { return c == ' ' || c == '\t' || c == '\n' || c == '\r'; }
static inline int hexv(unsigned c) {
    if (c - '0' < 10) return (int)(c - '0');
    c |= 0x20;
    if (c - 'a' < 6) return (int)(c - 'a' + 10);
    return -1;
}
static int hex4(const unsigned char *p, const unsigned char *end) {
    if (end - p < 4) return -1;
    int a = hexv(p[0]), b = hexv(p[1]), c = hexv(p[2]), d = hexv(p[3]);
    if ((a | b | c | d) < 0) return -1;
    return a << 12 | b << 8 | c << 4 | d;
}

/* length of the valid UTF-8 sequence at s (s[0] >= 0x80), 0 if invalid (the scanner's UTF8 rule) */
static inline int utf8_valid(const unsigned char *s, const unsigned char *end) {
    unsigned c = s[0];
    ptrdiff_t n = end - s;
    if (c >= 0xC2 && c <= 0xDF) return n >= 2 && (s[1] & 0xC0) == 0x80 ? 2 : 0;
    if (c >= 0xE0 && c <= 0xEF) {
        if (n < 3 || (s[2] & 0xC0) != 0x80) return 0;
        unsigned lo = c == 0xE0 ? 0xA0 : 0x80, hi = c == 0xED ? 0x9F : 0xBF;
        return s[1] >= lo && s[1] <= hi ? 3 : 0;
    }
    if (c >= 0xF0 && c <= 0xF4) {
        if (n < 4 || (s[2] & 0xC0) != 0x80 || (s[3] & 0xC0) != 0x80) return 0;
        unsigned lo = c == 0xF0 ? 0x90 : 0x80, hi = c == 0xF4 ? 0x8F : 0xBF;
        return s[1] >= lo && s[1] <= hi ? 4 : 0;
    }
    return 0;
}

static void utf8_put(char *d, unsigned cp, size_t *n) {
    if (cp < 0x80) { d[0] = (char)cp; *n = 1; }
    else if (cp < 0x800) { d[0] = (char)(0xC0 | cp >> 6); d[1] = (char)(0x80 | (cp & 63)); *n = 2; }
    else if (cp < 0x10000) { d[0] = (char)(0xE0 | cp >> 12); d[1] = (char)(0x80 | (cp >> 6 & 63)); d[2] = (char)(0x80 | (cp & 63)); *n = 3; }
    else { d[0] = (char)(0xF0 | cp >> 18); d[1] = (char)(0x80 | (cp >> 12 & 63)); d[2] = (char)(0x80 | (cp >> 6 & 63)); d[3] = (char)(0x80 | (cp & 63)); *n = 4; }
}

static int jd_fail(JD *j, int code) { if (!j->err) j->err = code; return TK_ERR; }

/* a string token (j->p at the opening quote): the scanner's first pass (validation, in order) and the decoding */
static __attribute__((noinline)) int jd_string(JD *j) {
    const unsigned char *s = j->p + 1, *p = s, *end = j->end;
    bool plain = true; /* no escapes and no invalid bytes: the token is a copy of the input */
    for (;;) {
        while (p + 8 <= end) {
            uint64_t w = load8(p);
            uint64_t m = swar_lt(w, 0x20) | swar_eq(w, '"') | swar_eq(w, '\\') | (w & HIGHS);
            if (m) { p += first_byte(m); goto special; }
            p += 8;
        }
        while (p < end && *p >= 0x20 && *p != '"' && *p != '\\' && *p < 0x80) p++;
        if (p >= end) return jd_fail(j, JE_SYNTAX); /* unterminated (PHP 8.6; a control character error before) */
    special:;
        unsigned c = *p;
        if (c == '"') break;
        if (c < 0x20) return jd_fail(j, JE_CTRL_CHAR);
        if (c >= 0x80) {
            int k = utf8_valid(p, end);
            if (k) { p += k; continue; }
            if (!(j->flags & (J_INVALID_UTF8_IGNORE | J_INVALID_UTF8_SUBSTITUTE))) return jd_fail(j, JE_UTF8);
            plain = false;
            p++;
            continue;
        }
        /* backslash */
        plain = false;
        if (p + 1 >= end) return jd_fail(j, JE_SYNTAX);
        unsigned e = p[1];
        if (e == 'u') {
            int cp = hex4(p + 2, end);
            if (cp < 0) return jd_fail(j, JE_SYNTAX);
            if (cp >= 0xD800 && cp <= 0xDBFF) {
                int lo = p + 6 + 1 < end && p[6] == '\\' && p[7] == 'u' ? hex4(p + 8, end) : -1;
                if (lo < 0xDC00 || lo > 0xDFFF) return jd_fail(j, JE_UTF16);
                p += 12;
            } else if (cp >= 0xDC00 && cp <= 0xDFFF) {
                return jd_fail(j, JE_UTF16);
            } else p += 6;
            continue;
        }
        if (e == '"' || e == '\\' || e == '/' || e == 'b' || e == 'f' || e == 'n' || e == 'r' || e == 't') { p += 2; continue; }
        return jd_fail(j, JE_SYNTAX);
    }
    size_t n = (size_t)(p - s);
    j->p = p + 1;
    if (plain) { j->tv = phpn_str((const char *)s, n); return TK_STR; }
    /* second pass: decode (the result is never longer than the token, except invalid bytes as U+FFFD: 3 bytes each) */
    size_t cap = (j->flags & J_INVALID_UTF8_SUBSTITUTE) ? n * 3 : n;
    char *d0;
    Value r = phpn_str_alloc(cap, &d0);
    char *d = d0;
    const unsigned char *q = s;
    while (q < p) {
        unsigned c = *q;
        if (c == '\\') {
            unsigned e = q[1];
            if (e == 'u') {
                unsigned cp = (unsigned)hex4(q + 2, end);
                q += 6;
                if (cp >= 0xD800 && cp <= 0xDBFF) {
                    unsigned lo = (unsigned)hex4(q + 2, end);
                    cp = 0x10000 + ((cp - 0xD800) << 10) + (lo - 0xDC00);
                    q += 6;
                }
                size_t k;
                utf8_put(d, cp, &k);
                d += k;
                continue;
            }
            q += 2;
            switch (e) {
            case 'b': *d++ = '\b'; break;
            case 'f': *d++ = '\f'; break;
            case 'n': *d++ = '\n'; break;
            case 'r': *d++ = '\r'; break;
            case 't': *d++ = '\t'; break;
            default: *d++ = (char)e; break; /* " \ / */
            }
            continue;
        }
        if (c >= 0x80) {
            int k = utf8_valid(q, end);
            if (k) { memcpy(d, q, (size_t)k); d += k; q += k; continue; }
            if (j->flags & J_INVALID_UTF8_SUBSTITUTE) { memcpy(d, "\xef\xbf\xbd", 3); d += 3; }
            q++;
            continue;
        }
        *d++ = (char)c;
        q++;
    }
    size_t len = (size_t)(d - d0);
    if (len <= 1 || cap - len >= 16) {
        j->tv = phpn_str(d0, len); /* exact-size copy (or a shared one-character string) */
        phpn_free(r.s);
    } else {
        r.len = (uint32_t)len;
        r.s->used = (uint32_t)len;
        d0[len] = 0;
        j->tv = r;
    }
    return TK_STR;
}

static double strtod_n(const char *s, size_t n) {
    char buf[128];
    char *b = n < sizeof buf ? buf : phpn_alloc_atomic(n + 1);
    memcpy(b, s, n);
    b[n] = 0;
    return strtod(b, NULL);
}

/* a number token (j->p at '-' or a digit); "-" without digits is a syntax error */
static __attribute__((noinline)) int jd_number(JD *j) {
    const unsigned char *s = j->p, *p = s, *end = j->end;
    bool neg = false;
    if (*p == '-') { neg = true; p++; }
    if (p >= end || *p - '0' > 9u) return jd_fail(j, JE_SYNTAX);
    uint64_t m = 0;
    int digits = 0, dropped = 0; /* significant digits kept in m / not kept (m would overflow) */
    const unsigned char *ds = p;
    if (*p == '0') p++;
    else
        while (p < end && *p - '0' <= 9u) {
            if (m < 1000000000000000000ULL) { m = m * 10 + (uint64_t)(*p - '0'); digits++; }
            else dropped++;
            p++;
        }
    size_t intlen = (size_t)(p - ds);
    bool flt = false;
    int frac = 0;
    if (p + 1 < end && *p == '.' && p[1] - '0' <= 9u) {
        flt = true;
        p++;
        while (p < end && *p - '0' <= 9u) {
            if (m < 1000000000000000000ULL) { m = m * 10 + (uint64_t)(*p - '0'); frac++; }
            else if (*p != '0') dropped++; /* a nonzero digit we cannot keep: not exact */
            p++;
        }
    }
    long ex = 0;
    if (p < end && (*p | 0x20) == 'e') {
        const unsigned char *q = p + 1;
        bool eneg = false;
        if (q < end && (*q == '+' || *q == '-')) { eneg = *q == '-'; q++; }
        if (q < end && *q - '0' <= 9u) {
            flt = true;
            while (q < end && *q - '0' <= 9u) { if (ex < 100000) ex = ex * 10 + (*q - '0'); q++; }
            if (eneg) ex = -ex;
            p = q;
        }
    }
    j->p = p;
    if (!flt) {
        /* the scanner: 19 digits are compared with LONG_MIN's, more are a "big int" */
        bool big = intlen > 19 || (intlen == 19 && !(memcmp(ds, "9223372036854775808", 19) < 0 ||
                                                       (neg && memcmp(ds, "9223372036854775808", 19) == 0)));
        if (!big) {
            uint64_t v = m;
            if (intlen == 19) { /* m kept only 19 digits' worth up to 10^18: recompute */
                v = 0;
                for (size_t k = 0; k < 19; k++) v = v * 10 + (uint64_t)(ds[k] - '0');
            }
            j->tv = phpn_int(neg ? (int64_t)(0 - v) : (int64_t)v);
            return TK_VAL;
        }
        if (j->flags & J_BIGINT_AS_STRING) { j->tv = phpn_str((const char *)s, (size_t)(p - s)); return TK_STR; }
        j->tv = phpn_float(strtod_n((const char *)s, (size_t)(p - s)));
        return TK_VAL;
    }
    double d;
    if (!dropped && phpn_dec_to_double(m, (int)(ex - frac), &d)) j->tv = phpn_float(neg ? -d : d);
    else j->tv = phpn_float(strtod_n((const char *)s, (size_t)(p - s)));
    return TK_VAL;
}

static int jd_lex(JD *j) {
    const unsigned char *p = j->p, *end = j->end;
    while (p < end && jd_ws(*p)) p++;
    j->p = p;
    j->tok = p;
    if (p >= end) return TK_EOI;
    switch (*p) {
    case '{': j->p++; return TK_LBRACE;
    case '}': j->p++; return TK_RBRACE;
    case '[': j->p++; return TK_LBRACK;
    case ']': j->p++; return TK_RBRACK;
    case ':': j->p++; return TK_COLON;
    case ',': j->p++; return TK_COMMA;
    case '"': return jd_string(j);
    case '-': case '0': case '1': case '2': case '3': case '4': case '5': case '6': case '7': case '8': case '9':
        return jd_number(j);
    case 't': if (end - p >= 4 && memcmp(p, "true", 4) == 0) { j->p += 4; j->tv = phpn_bool(true); return TK_VAL; } break;
    case 'f': if (end - p >= 5 && memcmp(p, "false", 5) == 0) { j->p += 5; j->tv = phpn_bool(false); return TK_VAL; } break;
    case 'n': if (end - p >= 4 && memcmp(p, "null", 4) == 0) { j->p += 4; j->tv = PHPN_NULL; return TK_VAL; } break;
    }
    if (*p < 0x20) return jd_fail(j, JE_CTRL_CHAR); /* e.g. a NUL byte before the end */
    if (*p >= 0x80) return jd_fail(j, utf8_valid(p, end) ? JE_SYNTAX : JE_UTF8); /* outside a string */
    return jd_fail(j, JE_SYNTAX);
}

/* memcmp(a, b, n) == 0 for short n, inline */
static inline bool eqn(const unsigned char *a, const unsigned char *b, size_t n) {
    while (n >= 8) { if (load8(a) != load8(b)) return false; a += 8; b += 8; n -= 8; }
    if (n >= 4) { uint32_t x, y, z, w; memcpy(&x, a, 4); memcpy(&y, b, 4); memcpy(&z, a + n - 4, 4); memcpy(&w, b + n - 4, 4); return x == y && z == w; }
    while (n--) if (*a++ != *b++) return false;
    return true;
}

/* the next token when it is usually the punctuation c (returned as tk): no full lexer call for it */
static inline int jd_punct(JD *j, unsigned char c, int tk) {
    const unsigned char *p = j->p;
    while (p < j->end && jd_ws(*p)) p++;
    j->p = p;
    j->tok = p;
    if (p < j->end && *p == c) { j->p = p + 1; return tk; }
    return jd_lex(j);
}

/* where an object key is expected: a short plain key seen before in this decode is reused with its hash. *prev is
 * the slot of the previous key of this object (-1 at the first one). */
static int jd_lex_key(JD *j, int *prev) {
    const unsigned char *p = j->p, *end = j->end;
    while (p < end && jd_ws(*p)) p++;
    j->p = p;
    j->tok = p;
    j->th = 0;
    if (p >= end || *p != '"') { *prev = -1; return jd_lex(j); }
    const unsigned char *b = p + 1;
    int *link = *prev >= 0 ? &j->keys[*prev].next : &j->first[j->depth & 15];
    if (*link) { /* the key that followed last time? */
        JKey *k = &j->keys[*link - 1];
        size_t n = k->key.len;
        if ((size_t)(end - b) > n && b[n] == '"' && eqn(b, (const unsigned char *)k->key.s->data, n)) {
            j->p = b + n + 1;
            j->tv = k->key;
            j->th = k->h;
            *prev = *link - 1;
            return TK_STR;
        }
    }
    const unsigned char *e = b;
    const unsigned char *lim = end - b > 32 ? b + 32 : end;
    uint32_t h = 0x811C9DC5u;
    while (e < lim && *e != '"' && *e != '\\' && *e >= 0x20 && *e < 0x80) h = (h ^ *e++) * 0x01000193u;
    if (e >= lim || *e != '"') { *prev = -1; return jd_string(j); }
    size_t n = (size_t)(e - b);
    int si = (int)((h ^ (h >> 15)) & (JKEYS - 1)), free_si = -1;
    for (int w = 0; w < 4; w++, si = (si + 1) & (JKEYS - 1)) { /* 4 slots per hash: no ping-pong between colliding keys */
        JKey *k = &j->keys[si];
        if (k->key.t != T_STRING) { if (free_si < 0) free_si = si; continue; }
        if (k->key.len == n && memcmp(k->key.s->data, b, n) == 0) { free_si = -2; break; }
    }
    if (free_si >= 0) si = free_si;
    else if (free_si == -1) si = (int)((h ^ (h >> 15)) & (JKEYS - 1));
    JKey *slot = &j->keys[si];
    j->p = e + 1;
    if (free_si != -2) {
        slot->key = phpn_str((const char *)b, n);
        Value norm = phpn_key_norm(slot->key);
        slot->h = norm.t == T_STRING ? phpn_hash_str((const char *)b, n) : 0;
        slot->next = 0;
    }
    *link = si + 1;
    *prev = si;
    j->tv = slot->key;
    j->th = slot->h;
    return TK_STR;
}

static __attribute__((noinline)) void jd_grow(JD *j) {
    j->scap = j->scap ? j->scap * 2 : 64;
    j->st = phpn_realloc(j->st, (size_t)j->scap * sizeof(JMember));
}

static inline void jd_push(JD *j, Value k, Value v, uint64_t h) {
    if (__builtin_expect(j->sn == j->scap, 0)) jd_grow(j);
    JMember *m = &j->st[j->sn++];
    m->key = k;
    m->val = v;
    m->h = h;
}

/* the members of an object into a new hash array (phpn_arr_new_hash(n): room for all of them). An interned key (with
 * its hash) is stored directly; a duplicate key keeps its first position and takes the last value, as in PHP. */
static void members_into(PArr *a, JMember *m, uint32_t n) {
    for (uint32_t i = 0; i < n; i++) {
        uint64_t h = m[i].h;
        Value k = m[i].key;
        if (!h) { phpn_arr_set(a, k, m[i].val); continue; }
        uint32_t p = (uint32_t)h & a->mask;
        PEntry *e = NULL;
        for (;;) {
            uint32_t sl = a->idx[p];
            if (!sl) break;
            PEntry *x = &a->e[sl - 1];
            if (x->h == h && x->key.t == T_STRING && x->key.len == k.len && (x->key.s == k.s || memcmp(x->key.s->data, k.s->data, k.len) == 0)) {
                e = x;
                break;
            }
            p = (p + 1) & a->mask;
        }
        if (e) { e->val = m[i].val; continue; }
        if (a->used == a->cap) { phpn_arr_set(a, k, m[i].val); continue; } /* after integer keys that grew it */
        a->idx[p] = a->used + 1;
        e = &a->e[a->used++];
        e->key = k;
        e->val = m[i].val;
        e->h = h;
        a->count++;
    }
}

static Value jd_value(JD *j, int tk);

static Value jd_array(JD *j) {
    if (++j->depth >= j->max_depth) { j->err = JE_DEPTH; return PHPN_NULL; }
    uint32_t base = j->sn;
    int tk = jd_lex(j);
    if (tk != TK_RBRACK)
        for (;;) {
            Value v = jd_value(j, tk);
            if (j->err) return PHPN_NULL;
            jd_push(j, PHPN_NULL, v, 0);
            tk = jd_punct(j, ',', TK_COMMA);
            if (tk == TK_COMMA) { tk = jd_lex(j); continue; }
            if (tk == TK_RBRACK) break;
            jd_fail(j, JE_SYNTAX);
            return PHPN_NULL;
        }
    j->depth--;
    uint32_t n = j->sn - base;
    PArr *a = phpn_arr_new(n);
    JMember *m = j->st + base;
    for (uint32_t i = 0; i < n; i++) {
        PEntry *e = &a->e[i];
        e->key = phpn_int(i);
        e->val = m[i].val;
        e->h = 0;
    }
    a->used = a->count = n;
    if (n) a->next_index = n;
    j->sn = base;
    return phpn_arr_value(a);
}

static Value jd_object(JD *j) {
    if (++j->depth >= j->max_depth) { j->err = JE_DEPTH; return PHPN_NULL; }
    uint32_t base = j->sn;
    Value r = PHPN_NULL;
    bool made = false; /* stdClass: PHP creates it once the first member's value is parsed (object ids) */
    int prev = -1;
    int tk = jd_lex_key(j, &prev);
    if (tk != TK_RBRACE)
        for (;;) {
            if (tk != TK_STR) { jd_fail(j, JE_SYNTAX); return PHPN_NULL; }
            Value key = j->tv;
            uint64_t h = j->th;
            if (jd_punct(j, ':', TK_COLON) != TK_COLON) { jd_fail(j, JE_SYNTAX); return PHPN_NULL; }
            Value v = jd_value(j, jd_lex(j));
            if (j->err) return PHPN_NULL;
            if (!j->assoc) {
                if (!made) { r = phpn_new(&cls_stdClass); made = true; }
                if (key.len > 0 && key.s->data[0] == 0) { j->err = JE_INVALID_PROPERTY_NAME; return PHPN_NULL; }
            }
            jd_push(j, key, v, h);
            tk = jd_punct(j, ',', TK_COMMA);
            if (tk == TK_COMMA) { tk = jd_lex_key(j, &prev); continue; }
            if (tk == TK_RBRACE) break;
            jd_fail(j, JE_SYNTAX);
            return PHPN_NULL;
        }
    j->depth--;
    uint32_t n = j->sn - base;
    JMember *m = j->st + base;
    if (j->assoc) {
        PArr *a = phpn_arr_new_hash(n);
        members_into(a, m, n);
        r = phpn_arr_value(a);
    } else {
        if (!made) r = phpn_new(&cls_stdClass);
        if (n) {
            if (!r.o->dyn) r.o->dyn = phpn_arr_new_hash(n);
            members_into(r.o->dyn, m, n);
        }
    }
    j->sn = base;
    return r;
}

static Value jd_value(JD *j, int tk) {
    switch (tk) {
    case TK_STR: case TK_VAL: return j->tv;
    case TK_LBRACK: return jd_array(j);
    case TK_LBRACE: return jd_object(j);
    default: jd_fail(j, JE_SYNTAX); return PHPN_NULL;
    }
}

/* line and column (in characters, UTF-8 continuation bytes folded) of p, both 1-based, as PHP's scanner counts them:
 * only "\n" ends a line ("\r" is plain whitespace; raw newlines can only be whitespace between tokens before p) */
static void json_locate(const unsigned char *start, const unsigned char *p) {
    uint64_t line = 1;
    const unsigned char *ls = start;
    for (const unsigned char *q = start; q < p; q++) {
        if (*q == '\n') { line++; ls = q + 1; }
    }
    uint64_t col = 1;
    for (const unsigned char *q = ls; q < p; q++)
        if ((*q & 0xC0) != 0x80) col++;
    json_err_line = line;
    json_err_col = col;
}

/* parses s (not empty); *err is the error code (0: none) */
static Value json_parse(Value s, int64_t flags, int depth, int *err) {
    JD *j = phpn_alloc(sizeof(JD)); /* scanned by the GC: holds the interned keys and the member stack */
    j->p = (const unsigned char *)s.s->data;
    j->start = j->tok = j->p;
    j->end = j->p + s.len;
    j->max_depth = depth;
    j->flags = flags;
    j->assoc = (flags & J_OBJECT_AS_ARRAY) != 0;
    Value v = jd_value(j, jd_lex(j));
    if (!j->err && jd_lex(j) != TK_EOI) jd_fail(j, JE_SYNTAX);
    *err = j->err;
    if (*err) json_locate(j->start, j->tok);
    else json_err_line = json_err_col = 0;
    if (j->st) phpn_free(j->st);
    phpn_free(j);
    return *err ? PHPN_NULL : v;
}

PHPN_BUILTIN(json_decode) {
    (void)self_;
    Value s = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    int64_t flags = argc > 3 ? phpn_to_int(argv[3]) : 0;
    int64_t depth = argc > 2 ? phpn_to_int(argv[2]) : 512;
    if (!(flags & J_THROW_ON_ERROR)) json_error = JE_NONE, json_err_line = json_err_col = 0;
    if (s.len == 0) {
        if (flags & J_THROW_ON_ERROR) json_throw(JE_SYNTAX);
        json_error = JE_SYNTAX;
        return PHPN_NULL;
    }
    if (depth <= 0) phpn_throwf(&cls_ValueError, "json_decode(): Argument #3 ($depth) must be greater than 0");
    if (depth > 0x7FFFFFFF) phpn_throwf(&cls_ValueError, "json_decode(): Argument #3 ($depth) must be less than %d", 0x7FFFFFFF);
    if (argc > 1 && argv[1].t != T_NULL) { /* the bool $associative overrides JSON_OBJECT_AS_ARRAY */
        if (phpn_truthy(argv[1])) flags |= J_OBJECT_AS_ARRAY;
        else flags &= ~(int64_t)J_OBJECT_AS_ARRAY;
    }
    int err;
    uint64_t line0 = json_err_line, col0 = json_err_col;
    Value v = json_parse(s, flags, (int)depth, &err);
    if (flags & J_THROW_ON_ERROR) { /* json_last_error() keeps describing the previous call */
        uint64_t line = json_err_line, col = json_err_col;
        json_err_line = line0;
        json_err_col = col0;
        if (err) json_throw_at(err, line, col);
    } else if (err) {
        json_error = err;
    }
    return v;
}

PHPN_BUILTIN(json_validate) {
    (void)self_;
    Value s = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    int64_t depth = argc > 1 ? phpn_to_int(argv[1]) : 512;
    int64_t flags = argc > 2 ? phpn_to_int(argv[2]) : 0;
    if (flags != 0 && flags != J_INVALID_UTF8_IGNORE)
        phpn_throwf(&cls_ValueError, "json_validate(): Argument #3 ($flags) must be a valid flag (allowed flags: JSON_INVALID_UTF8_IGNORE)");
    if (s.len == 0) { json_error = JE_SYNTAX; json_err_line = json_err_col = 0; return phpn_bool(false); }
    json_error = JE_NONE;
    if (depth <= 0) phpn_throwf(&cls_ValueError, "json_validate(): Argument #2 ($depth) must be greater than 0");
    if (depth > 0x7FFFFFFF) phpn_throwf(&cls_ValueError, "json_validate(): Argument #2 ($depth) must be less than %d", 0x7FFFFFFF);
    int err;
    json_parse(s, flags | J_OBJECT_AS_ARRAY, (int)depth, &err); /* as arrays: a validator accepts any property name */
    json_error = err;
    return phpn_bool(err == 0);
}

PHPN_BUILTIN(json_last_error) { (void)self_; (void)argc; (void)argv; return phpn_int(json_error); }
PHPN_BUILTIN(json_last_error_msg) { (void)self_; (void)argc; (void)argv; return json_msg_loc(json_error, json_err_line, json_err_col); }
