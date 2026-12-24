/* phpn standard library: PHP's most commonly used functions */
#include "phpn.h"
#include <limits.h>

#include <ctype.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <strings.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i))
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)

static Value require_array(Value v, const char *fn, int n) {
    if (v.t != T_ARRAY)
        phpn_throwf(&cls_TypeError, "%s(): Argument #%d must be of type array, %s given", fn, n, phpn_value_name(v));
    return v;
}
#define ARR(i, fn) phpn_arr_plain(require_array(argv[i], fn, (i) + 1).a)
/* the elements of an array (one with references: a copy with plain values; see phpn_arr_plain) */
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

/* ===================== string functions ===================== */

PHPN_BUILTIN(strlen) { (void)self_; (void)argc; return phpn_int(S(ARG(0)).len); }

/* ASCII case mapping, 8 bytes per step: bytes in [lo, lo+25] get bit 0x20 flipped. Like PHP 8 (zend_string_toupper)
 * a string without such bytes is returned as is */
static Value ascii_case(Value s, unsigned char lo) {
    const unsigned char *p = (const unsigned char *)s.s->data;
    size_t n = s.len, i = 0;
    const uint64_t ones = 0x0101010101010101ULL, high = 0x8080808080808080ULL;
    /* x in [lo, lo+25] (for x < 0x80): ((x + (0x80 - lo)) & ~(x + (0x80 - lo - 26))) has bit 7 set */
    const uint64_t add1 = ones * (uint64_t)(0x80 - lo), add2 = ones * (uint64_t)(0x80 - lo - 26);
#define CASE_MASK(w) ((((w) & ~high) + add1) & ~(((w) & ~high) + add2) & ~(w) & high)
    for (; i + 8 <= n; i += 8) {
        uint64_t w; memcpy(&w, p + i, 8);
        if (CASE_MASK(w)) break;
    }
    for (; i < n; i++) if (p[i] >= lo && p[i] <= lo + 25) break;
    if (i >= n) return s;
    char *d; Value r = phpn_str_alloc(n, &d);
    memcpy(d, p, i);
    for (; i + 8 <= n; i += 8) {
        uint64_t w; memcpy(&w, p + i, 8);
        w ^= CASE_MASK(w) >> 2;
        memcpy(d + i, &w, 8);
    }
#undef CASE_MASK
    for (; i < n; i++) { unsigned char c = p[i]; d[i] = (char)(c >= lo && c <= lo + 25 ? c ^ 0x20 : c); }
    return r;
}

PHPN_BUILTIN(strtoupper) { (void)self_; (void)argc; return ascii_case(S(ARG(0)), 'a'); }

PHPN_BUILTIN(strtolower) { (void)self_; (void)argc; return ascii_case(S(ARG(0)), 'A'); }

PHPN_BUILTIN(ucfirst) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)); if (!s.len) return s;
    char *d; Value r = phpn_str_alloc(s.len, &d); memcpy(d, s.s->data, s.len);
    if (d[0] >= 'a' && d[0] <= 'z') d[0] -= 32;
    return r;
}

PHPN_BUILTIN(lcfirst) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)); if (!s.len) return s;
    char *d; Value r = phpn_str_alloc(s.len, &d); memcpy(d, s.s->data, s.len);
    if (d[0] >= 'A' && d[0] <= 'Z') d[0] += 32;
    return r;
}

PHPN_BUILTIN(ucwords) {
    (void)self_;
    Value s = S(ARG(0));
    Value delims = argc > 1 ? S(ARG(1)) : phpn_str(" \t\r\n\f\v", 6);
    char *d; Value r = phpn_str_alloc(s.len, &d); memcpy(d, s.s->data, s.len);
    bool start = true;
    for (uint32_t i = 0; i < s.len; i++) {
        char c = d[i];
        if (start && c >= 'a' && c <= 'z') d[i] = c - 32;
        start = memchr(delims.s->data, c, delims.len) != NULL;
    }
    return r;
}

static Value do_trim(int argc, Value *argv, int mode) {
    Value s = S(ARG(0));
    bool mask[256];
    phpn_charmask(HAS(1) ? S(ARG(1)) : phpn_str(" \n\r\t\v\f\0", 7) /* PHP 8.6: \f too */, mask,
                  mode == 3 ? "trim" : mode == 1 ? "ltrim" : "rtrim");
    uint32_t a = 0, b = s.len;
    const unsigned char *d = (const unsigned char *)s.s->data;
    if (mode & 1) while (a < b && mask[d[a]]) a++;
    if (mode & 2) while (b > a && mask[d[b - 1]]) b--;
    return phpn_str(s.s->data + a, b - a);
}
PHPN_BUILTIN(trim) { (void)self_; return do_trim(argc, argv, 3); }
PHPN_BUILTIN(ltrim) { (void)self_; return do_trim(argc, argv, 1); }
PHPN_BUILTIN(rtrim) { (void)self_; return do_trim(argc, argv, 2); }

PHPN_BUILTIN(str_repeat) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)); int64_t n = phpn_to_int(ARG(1));
    if (n < 0) phpn_throwf(&cls_ValueError, "str_repeat(): Argument #2 ($times) must be greater than or equal to 0");
    char *d; Value r = phpn_str_alloc((size_t)s.len * (size_t)n, &d);
    if (s.len == 1) memset(d, s.s->data[0], (size_t)n);
    else for (int64_t i = 0; i < n; i++) { memcpy(d, s.s->data, s.len); d += s.len; }
    return r;
}

PHPN_BUILTIN(substr) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t len = s.len, start = phpn_to_int(ARG(1));
    if (start < 0) { start += len; if (start < 0) start = 0; }
    if (start > len) return phpn_str("", 0);
    int64_t n = len - start;
    if (HAS(2) && ARG(2).t != T_NULL) {
        int64_t l = phpn_to_int(ARG(2));
        if (l < 0) { n = len - start + l; if (n < 0) n = 0; }
        else if (l < n) n = l;
    }
    return phpn_str(s.s->data + start, (size_t)n);
}

static int64_t find_sub(const char *h, size_t hn, const char *n, size_t nn, size_t from) {
    if (nn == 0) return from <= hn ? (int64_t)from : -1;
    if (nn > hn) return -1;
    if (nn == 1) { const char *q = from < hn ? memchr(h + from, n[0], hn - from) : NULL; return q ? (int64_t)(q - h) : -1; }
    /* memchr finds candidate first bytes with SIMD in libc (memmem is missing on mingw) */
    for (size_t i = from; i + nn <= hn; i++) {
        const char *q = memchr(h + i, n[0], hn - nn + 1 - i);
        if (!q) return -1;
        i = (size_t)(q - h);
        if (memcmp(h + i, n, nn) == 0) return (int64_t)i;
    }
    return -1;
}

PHPN_BUILTIN(strpos) {
    (void)self_;
    Value h = S(ARG(0)), n = S(ARG(1));
    int64_t off = HAS(2) ? phpn_to_int(ARG(2)) : 0;
    if (off < 0) off += h.len;
    if (off < 0 || off > (int64_t)h.len) phpn_throwf(&cls_ValueError, "strpos(): Argument #3 ($offset) must be contained in argument #1 ($haystack)");
    int64_t p = find_sub(h.s->data, h.len, n.s->data, n.len, (size_t)off);
    return p < 0 ? FALSE_V : phpn_int(p);
}

PHPN_BUILTIN(stripos) {
    (void)self_;
    int64_t off = HAS(2) ? phpn_to_int(ARG(2)) : 0, hl = (int64_t)S(ARG(0)).len;
    if (off < -hl || off > hl) phpn_throwf(&cls_ValueError, "stripos(): Argument #3 ($offset) must be contained in argument #1 ($haystack)");
    Value h = phpn_b_strtolower(NULL, 1, &ARG(0)), n = phpn_b_strtolower(NULL, 1, &ARG(1));
    Value a[3] = {h, n, phpn_int(off)};
    return phpn_b_strpos(NULL, 3, a);
}

PHPN_BUILTIN(strrpos_off); /* stdlib.c: with an offset */
PHPN_BUILTIN(strrpos) {
    (void)self_;
    if (argc > 2) return phpn_b_strrpos_off(NULL, argc, argv);
    Value h = S(ARG(0)), n = S(ARG(1));
    int64_t last = -1, p = 0;
    while ((p = find_sub(h.s->data, h.len, n.s->data, n.len, (size_t)p)) >= 0) { last = p; p++; if (p > (int64_t)h.len) break; }
    return last < 0 ? FALSE_V : phpn_int(last);
}

PHPN_BUILTIN(str_contains) {
    (void)self_; (void)argc;
    Value h = S(ARG(0)), n = S(ARG(1));
    return phpn_bool(find_sub(h.s->data, h.len, n.s->data, n.len, 0) >= 0);
}

PHPN_BUILTIN(str_starts_with) {
    (void)self_; (void)argc;
    Value h = S(ARG(0)), n = S(ARG(1));
    return phpn_bool(n.len <= h.len && memcmp(h.s->data, n.s->data, n.len) == 0);
}

PHPN_BUILTIN(str_ends_with) {
    (void)self_; (void)argc;
    Value h = S(ARG(0)), n = S(ARG(1));
    return phpn_bool(n.len <= h.len && memcmp(h.s->data + h.len - n.len, n.s->data, n.len) == 0);
}

/* the match positions are collected first (on the stack, then in a malloc'd array), so the result is allocated once
 * with its exact size */
static Value replace_one(Value subj, Value search, Value rep) {
    if (search.len == 0 || search.len > subj.len) return subj;
    uint32_t local[256], *pos = local, n = 0, cap = 256;
    int64_t p;
    size_t from = 0;
    while ((p = find_sub(subj.s->data, subj.len, search.s->data, search.len, from)) >= 0) {
        if (n == cap) {
            uint32_t *np = malloc(sizeof(uint32_t) * cap * 2);
            if (!np) phpn_fatal("Out of memory");
            memcpy(np, pos, sizeof(uint32_t) * n);
            if (pos != local) free(pos);
            pos = np;
            cap *= 2;
        }
        pos[n++] = (uint32_t)p;
        from = (size_t)p + search.len;
    }
    if (n == 0) return subj;
    size_t total = (size_t)subj.len + (size_t)n * rep.len - (size_t)n * search.len;
    if (total > UINT32_MAX) { if (pos != local) free(pos); phpn_fatal("String size overflow"); }
    char *d;
    Value out = phpn_str_alloc(total, &d);
    const char *src = subj.s->data;
    size_t last = 0;
    for (uint32_t k = 0; k < n; k++) {
        memcpy(d, src + last, pos[k] - last); d += pos[k] - last;
        memcpy(d, rep.s->data, rep.len); d += rep.len;
        last = (size_t)pos[k] + search.len;
    }
    memcpy(d, src + last, subj.len - last);
    if (pos != local) free(pos);
    return out;
}

static Value replace_in(Value subj, Value search, Value rep) {
    subj = S(subj);
    if (search.t == T_ARRAY) {
        uint32_t ri = 0;
        FOREACH(search.a, e) {
            Value r;
            if (rep.t == T_ARRAY) {
                r = phpn_str("", 0);
                uint32_t k = 0;
                FOREACH(rep.a, re) { if (k++ == ri) { r = S(re->val); break; } }
            } else r = S(rep);
            ri++;
            subj = replace_one(subj, S(e->val), r);
        }
        return subj;
    }
    return replace_one(subj, S(search), S(rep));
}

PHPN_BUILTIN(str_replace) {
    (void)self_; (void)argc;
    if (ARG(2).t == T_ARRAY) {
        Value r = phpn_arr(ARG(2).a->count);
        FOREACH(ARG(2).a, e) phpn_arr_set(r.a, e->key, replace_in(e->val, ARG(0), ARG(1)));
        return r;
    }
    return replace_in(ARG(2), ARG(0), ARG(1));
}

PHPN_BUILTIN(strrev) {
    (void)self_; (void)argc;
    Value s = S(ARG(0)); char *d; Value r = phpn_str_alloc(s.len, &d);
    for (uint32_t i = 0; i < s.len; i++) d[i] = s.s->data[s.len - 1 - i];
    return r;
}

PHPN_BUILTIN(str_split) {
    (void)self_;
    Value s = S(ARG(0)); int64_t n = HAS(1) ? phpn_to_int(ARG(1)) : 1;
    if (n < 1) phpn_throwf(&cls_ValueError, "str_split(): Argument #2 ($length) must be greater than 0");
    Value r = phpn_arr(8);
    if (s.len == 0) return r; /* PHP 8.2: an empty array */
    for (uint32_t i = 0; i < s.len; i += (uint32_t)n)
        phpn_arr_push(r.a, phpn_str(s.s->data + i, (size_t)(s.len - i < n ? s.len - i : n)));
    return r;
}

PHPN_BUILTIN(explode) {
    (void)self_;
    Value d = S(ARG(0)), s = S(ARG(1));
    if (d.len == 0) phpn_throwf(&cls_ValueError, "explode(): Argument #1 ($separator) must not be empty, use str_split() to split a string into characters");
    int64_t limit = HAS(2) ? phpn_to_int(ARG(2)) : INT64_MAX;
    if (limit == 0) limit = 1;
    if (d.len == 1 && limit == INT64_MAX) {
        const char *b = s.s->data, *e = b + s.len, *q;
        char c = d.s->data[0];
        uint32_t cnt = 1;
        for (const char *t = b; (q = memchr(t, c, (size_t)(e - t))) != NULL; t = q + 1) cnt++;
        Value r = phpn_arr(cnt);
        for (const char *t = b;; t = q + 1) {
            q = memchr(t, c, (size_t)(e - t));
            if (!q) { phpn_arr_push(r.a, phpn_str(t, (size_t)(e - t))); break; }
            phpn_arr_push(r.a, phpn_str(t, (size_t)(q - t)));
        }
        return r;
    }
    Value r = phpn_arr(8);
    size_t pos = 0;
    int64_t p;
    while ((limit < 0 || (int64_t)r.a->count < limit - 1) &&
           (p = find_sub(s.s->data, s.len, d.s->data, d.len, pos)) >= 0) {
        phpn_arr_push(r.a, phpn_str(s.s->data + pos, (size_t)p - pos));
        pos = (size_t)p + d.len;
    }
    phpn_arr_push(r.a, phpn_str(s.s->data + pos, s.len - pos));
    if (limit < 0) {
        int64_t keep = (int64_t)r.a->count + limit;
        Value t = phpn_arr(8);
        int64_t i = 0;
        FOREACH(r.a, e) { if (i++ < keep) phpn_arr_push(t.a, e->val); }
        return t;
    }
    return r;
}

PHPN_BUILTIN(implode) {
    (void)self_;
    Value glue, arr;
    if (argc == 1) { glue = phpn_str("", 0); arr = ARG(0); }
    else if (ARG(0).t == T_ARRAY) { arr = ARG(0); glue = S(ARG(1)); }
    else { glue = S(ARG(0)); arr = ARG(1); }
    if (argc == 1 && (arr.t == T_OBJECT || arr.t == T_CLOSURE || arr.t == T_RESOURCE))
        phpn_throwf(&cls_TypeError, "implode(): Argument #1 ($separator) must be of type array|string, %s given", phpn_value_name(arr));
    if (arr.t == T_NULL || (argc == 1 && arr.t != T_ARRAY))
        phpn_throwf(&cls_TypeError, "implode(): If argument #1 ($separator) is of type string, argument #2 ($array) must be of type array, %s given",
                    argc == 1 ? "null" : phpn_value_name(arr));
    if (arr.t != T_ARRAY) phpn_throwf(&cls_TypeError, "implode(): Argument #2 ($array) must be of type ?array, %s given", phpn_value_name(arr));
    {
        size_t total = 0;
        uint32_t cnt = 0;
        bool simple = true;
        FOREACH(arr.a, e) {
            if (e->val.t == T_STRING) total += e->val.len;
            else if (e->val.t == T_INT) { char ib[24]; total += phpn_fmt_int(ib, e->val.i); }
            else { simple = false; break; }
            cnt++;
        }
        if (simple) {
            if (cnt == 0) return phpn_str("", 0);
            if (cnt == 1) FOREACH(arr.a, e) return e->val.t == T_STRING ? e->val : phpn_to_str(e->val);
            total += (size_t)glue.len * (cnt - 1);
            if (total > UINT32_MAX) phpn_fatal("String size overflow");
            char *d;
            Value out = phpn_str_alloc(total, &d);
            bool first = true;
            FOREACH(arr.a, e) {
                if (!first) { memcpy(d, glue.s->data, glue.len); d += glue.len; }
                first = false;
                if (e->val.t == T_STRING) { memcpy(d, e->val.s->data, e->val.len); d += e->val.len; }
                else d += phpn_fmt_int(d, e->val.i);
            }
            return out;
        }
    }
    Value out = phpn_str("", 0);
    bool first = true;
    /* __toString() may change the array (a global, a reference): it separates, implode() reads the elements it was given */
    arr.a->rc++;
    FOREACH(arr.a, e) {
        if (!first) phpn_str_append_own(&out, glue.s->data, glue.len);
        Value v = e->val.t == T_STRING ? e->val : phpn_to_str(e->val);
        phpn_str_append_own(&out, v.s->data, v.len);
        first = false;
    }
    arr.a->rc--;
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(ord) { (void)self_; (void)argc; Value s = S(ARG(0)); return phpn_int(s.len ? (unsigned char)s.s->data[0] : 0); }

PHPN_BUILTIN(chr) {
    (void)self_; (void)argc;
    int64_t c = phpn_to_int(ARG(0)) % 256; if (c < 0) c += 256;
    char ch = (char)c; return phpn_str(&ch, 1);
}

PHPN_BUILTIN(str_pad) {
    (void)self_;
    Value s = S(ARG(0)); int64_t len = phpn_to_int(ARG(1));
    Value pad = HAS(2) ? S(ARG(2)) : phpn_str(" ", 1);
    int64_t type = HAS(3) ? phpn_to_int(ARG(3)) : 1;
    if (len <= (int64_t)s.len) return s;
    if (pad.len == 0) phpn_throwf(&cls_ValueError, "str_pad(): Argument #3 ($pad_string) must be a non-empty string");
    int64_t total = len - s.len, left = 0, right = 0;
    if (type == 0) left = total; else if (type == 2) { left = total / 2; right = total - left; } else right = total;
    char *d; Value r = phpn_str_alloc((size_t)len, &d);
    for (int64_t i = 0; i < left; i++) d[i] = pad.s->data[i % pad.len];
    memcpy(d + left, s.s->data, s.len);
    for (int64_t i = 0; i < right; i++) d[left + s.len + i] = pad.s->data[i % pad.len];
    return r;
}

PHPN_BUILTIN(strcmp) {
    (void)self_; (void)argc;
    Value a = S(ARG(0)), b = S(ARG(1));
    size_t n = a.len < b.len ? a.len : b.len;
    int r = memcmp(a.s->data, b.s->data, n);
    if (r) return phpn_int(r < 0 ? -1 : 1);
    return phpn_int(a.len == b.len ? 0 : (a.len < b.len ? -1 : 1));
}

/* ---------- sprintf ---------- */

static void pad_into(Value *out, const char *s, size_t n, int width, bool left, char padc, bool numeric) {
    int padn = width > (int)n ? width - (int)n : 0;
    if (left) {
        phpn_str_append_own(out, s, n);
        for (int i = 0; i < padn; i++) phpn_str_append_own(out, padc == '0' ? "0" : &padc, 1);
        return;
    }
    if (numeric && padc == '0' && n && (s[0] == '-' || s[0] == '+')) {
        phpn_str_append_own(out, s, 1);
        s++; n--;
    }
    for (int i = 0; i < padn; i++) phpn_str_append_own(out, &padc, 1);
    phpn_str_append_own(out, s, n);
}

/* PHP exponent: "1.5e+3" (not zero-padded) */
static size_t fix_exp(char *buf, size_t n) {
    char *e = memchr(buf, 'e', n);
    if (!e) e = memchr(buf, 'E', n);
    if (!e) return n;
    char *p = e + 1;
    if (*p == '+' || *p == '-') p++;
    char *q = p;
    while (*q == '0' && q[1]) q++;
    memmove(p, q, strlen(q) + 1);
    return strlen(buf);
}

/* the highest argument number a format uses (PHP reports it when arguments are missing) */
static int sprintf_max_arg(const char *f, uint32_t n) {
    int argi = 1, mx = 0;
    for (uint32_t i = 0; i < n; i++) {
        if (f[i] != '%') continue;
        if (++i >= n) break;
        if (f[i] == '%') continue;
        uint32_t j = i; int v = 0;
        while (j < n && isdigit((unsigned char)f[j])) { v = v * 10 + (f[j] - '0'); j++; }
        int a;
        if (j < n && j > i && f[j] == '$') { a = v; i = j + 1; } else a = argi++;
        while (i < n && strchr("-+0 '", f[i])) { if (f[i] == '\'') i++; i++; }
        while (i < n && (isdigit((unsigned char)f[i]) || f[i] == '.')) i++;
        if (a > mx) mx = a;
    }
    return mx;
}

Value phpn_sprintf(int argc, Value *argv) {
    Value fmt = S(ARG(0));
    Value out = phpn_str("", 0);
    const char *f = fmt.s->data;
    uint32_t n = fmt.len, i = 0;
    int argi = 1;
    while (i < n) {
        char c = f[i];
        if (c != '%') {
            const char *pc = memchr(f + i, '%', n - i);
            uint32_t j = pc ? (uint32_t)(pc - f) : n;
            phpn_str_append_own(&out, f + i, j - i);
            i = j;
            continue;
        }
        i++;
        if (i >= n) phpn_throwf(&cls_ValueError, "Missing format specifier at end of string");
        if (f[i] == '%') { phpn_str_append_own(&out, "%", 1); i++; continue; }
        /* argnum$ */
        int argnum = -1;
        {
            uint32_t j = i; int v = 0;
            while (j < n && isdigit((unsigned char)f[j])) { v = v * 10 + (f[j] - '0'); j++; }
            if (j < n && j > i && f[j] == '$') { argnum = v; i = j + 1; }
        }
        bool left = false, plus = false;
        char padc = ' ';
        for (;;) {
            if (i >= n) break;
            if (f[i] == '-') { left = true; i++; }
            else if (f[i] == '+') { plus = true; i++; }
            else if (f[i] == '0') { padc = '0'; i++; }
            else if (f[i] == ' ') { padc = ' '; i++; }
            else if (f[i] == '\'' && i + 1 < n) { padc = f[i + 1]; i += 2; }
            else break;
        }
        int width = 0, prec = -1;
        while (i < n && isdigit((unsigned char)f[i])) width = width * 10 + (f[i++] - '0');
        if (i < n && f[i] == '.') { i++; prec = 0; while (i < n && isdigit((unsigned char)f[i])) prec = prec * 10 + (f[i++] - '0'); }
        if (i >= n) phpn_throwf(&cls_ValueError, "Missing format specifier at end of string");
        char spec = f[i++];
        int ai = argnum > 0 ? argnum : argi++;
        if (ai >= argc) {
            int mx = sprintf_max_arg(f, n);
            phpn_throwf(&cls_ArgumentCountError, "%d arguments are required, %d given", (mx > ai ? mx : ai) + 1, argc);
        }
        Value a = ARG(ai);
        char buf[512];
        size_t bl = 0;
        switch (spec) {
        case 'd': case 'i': {
            int64_t v = phpn_to_int(a);
            bl = plus && v >= 0 ? 1 + phpn_fmt_int(buf + 1, v) : phpn_fmt_int(buf, v);
            if (plus && v >= 0) buf[0] = '+';
            pad_into(&out, buf, bl, width, left, padc, true);
            break;
        }
        case 'u': case 'x': case 'X': case 'o': { /* unsigned in base 10, 16, 8 (no snprintf) */
            uint64_t v = (uint64_t)phpn_to_int(a);
            unsigned base = spec == 'u' ? 10 : spec == 'o' ? 8 : 16;
            const char *dig = spec == 'X' ? "0123456789ABCDEF" : "0123456789abcdef";
            char t[24];
            int k = 24;
            do { t[--k] = dig[v % base]; v /= base; } while (v);
            pad_into(&out, t + k, (size_t)(24 - k), width, left, padc, true);
            break;
        }
        case 'b': {
            uint64_t v = (uint64_t)phpn_to_int(a);
            char t[65]; int k = 64; t[k] = 0;
            do { t[--k] = (char)('0' + (v & 1)); v >>= 1; } while (v);
            pad_into(&out, t + k, (size_t)(64 - k), width, left, padc, true);
            break;
        }
        case 'c': { char ch = (char)phpn_to_int(a); phpn_str_append_own(&out, &ch, 1); break; }
        case 'f': case 'F': {
            double v = phpn_to_float(a);
            if (v == 0) v = 0.0; /* PHP prints -0.0 without its sign (but -0.0004 as "-0.00") */
            if (plus && v >= 0) { buf[0] = '+'; bl = 1 + phpn_fmt_fixed(buf + 1, sizeof buf - 1, v, prec < 0 ? 6 : prec); }
            else bl = phpn_fmt_fixed(buf, sizeof buf, v, prec < 0 ? 6 : prec);
            pad_into(&out, buf, bl, width, left, padc, true);
            break;
        }
        case 'e': case 'E': {
            double v = phpn_to_float(a);
            if (v == 0) v = 0.0;
            bl = (size_t)snprintf(buf, sizeof buf, spec == 'e' ? (plus && v >= 0 ? "+%.*e" : "%.*e") : (plus && v >= 0 ? "+%.*E" : "%.*E"), prec < 0 ? 6 : prec, v);
            bl = fix_exp(buf, bl);
            pad_into(&out, buf, bl, width, left, padc, true);
            break;
        }
        case 'g': case 'G': {
            double v = phpn_to_float(a);
            bl = (size_t)snprintf(buf, sizeof buf, spec == 'g' ? "%.*g" : "%.*G", prec < 0 ? 6 : (prec == 0 ? 1 : prec), v);
            bl = fix_exp(buf, bl);
            pad_into(&out, buf, bl, width, left, padc, true);
            break;
        }
        case 's': {
            Value s = S(a);
            size_t len = s.len;
            if (prec >= 0 && (size_t)prec < len) len = (size_t)prec;
            pad_into(&out, s.s->data, len, width, left, padc, false);
            break;
        }
        default:
            phpn_throwf(&cls_ValueError, "Unknown format specifier \"%c\"", spec);
        }
    }
    return phpn_str_own_finish(out);
}

PHPN_BUILTIN(sprintf) { (void)self_; return phpn_sprintf(argc, argv); }
PHPN_BUILTIN(printf) { (void)self_; Value s = phpn_sprintf(argc, argv); phpn_echo(s); return phpn_int(s.len); }

/* ===================== math ===================== */

static double php_intpow10(int power) {
    static const double powers[] = {1e0, 1e1, 1e2, 1e3, 1e4, 1e5, 1e6, 1e7, 1e8, 1e9, 1e10, 1e11,
                                    1e12, 1e13, 1e14, 1e15, 1e16, 1e17, 1e18, 1e19, 1e20, 1e21, 1e22};
    if (power < 0 || power > 22) return pow(10.0, (double)power);
    return powers[power];
}

/* rounding modes: PHP_ROUND_HALF_UP .. PHP_ROUND_HALF_ODD (1..4) and, for RoundingMode (PHP 8.4), these */
enum { ROUND_HALF_UP = 1, ROUND_HALF_DOWN, ROUND_HALF_EVEN, ROUND_HALF_ODD, ROUND_CEILING, ROUND_FLOOR, ROUND_TOWARD_ZERO, ROUND_AWAY_FROM_ZERO };

static inline double round_edge(double integral, double exponent, int places, double add) {
    return places > 0 ? fabs((integral + copysign(add, integral)) / exponent) : fabs((integral + copysign(add, integral)) * exponent);
}

/* PHP 8.4's php_round_helper: rounds the integral part (the value scaled by 10^places) in a mode */
static double round_helper(double integral, double value, double exponent, int places, int mode) {
    double a = fabs(value), edge;
    switch (mode) {
    case ROUND_HALF_UP:
        edge = round_edge(integral, exponent, places, 0.5);
        return a >= edge ? integral + copysign(1.0, integral) : integral;
    case ROUND_HALF_DOWN:
        edge = round_edge(integral, exponent, places, 0.5);
        return a > edge ? integral + copysign(1.0, integral) : integral;
    case ROUND_CEILING:
        edge = round_edge(integral, exponent, places, 0.0);
        return value > 0.0 && a > edge ? integral + 1.0 : integral;
    case ROUND_FLOOR:
        edge = round_edge(integral, exponent, places, 0.0);
        return value < 0.0 && a > edge ? integral - 1.0 : integral;
    case ROUND_TOWARD_ZERO:
        return integral;
    case ROUND_AWAY_FROM_ZERO:
        edge = round_edge(integral, exponent, places, 0.0);
        return a > edge ? integral + copysign(1.0, integral) : integral;
    case ROUND_HALF_EVEN:
    case ROUND_HALF_ODD: {
        edge = round_edge(integral, exponent, places, 0.5);
        if (a > edge) return integral + copysign(1.0, integral);
        if (a == edge) {
            bool even = fmod(integral, 2.0) == 0.0;
            if (even == (mode == ROUND_HALF_ODD)) return integral + copysign(1.0, integral);
        }
        return integral;
    }
    }
    return integral;
}

/* PHP 8.4+'s _php_math_round: the scaled value's integral part, corrected when one more is exactly the value
 * (0.285 * 1e10 == 2849999999.9999995), then rounded by round_helper() */
static double php_round_mode(double value, int64_t places64, int mode) {
    if (!isfinite(value) || value == 0.0) return value;
    int places = places64 < INT_MIN + 1 ? INT_MIN + 1 : places64 > INT_MAX ? INT_MAX : (int)places64;
    if (places == 0 && value == trunc(value)) return value;
    double exponent = php_intpow10(abs(places)), tmp, tmp2;
    if (value >= 0.0) {
        tmp = floor(places > 0 ? value * exponent : value / exponent);
        tmp2 = tmp + 1.0;
    } else {
        tmp = ceil(places > 0 ? value * exponent : value / exponent);
        tmp2 = tmp - 1.0;
    }
    if ((places > 0 ? tmp2 / exponent : tmp2 * exponent) == value) tmp = tmp2;
    if (fabs(tmp) >= 1e16) return value; /* beyond the precision: rounding is pointless */
    tmp = round_helper(tmp, value, exponent, places, mode);
    if (abs(places) < 23) {
        tmp = places > 0 ? tmp / exponent : tmp * exponent;
    } else {
        char buf[40];
        snprintf(buf, 39, "%15fe%d", tmp, -places);
        buf[39] = 0;
        tmp = strtod(buf, NULL);
        if (!isfinite(tmp)) return value;
    }
    return tmp;
}

static double php_round(double value, int64_t places) { return php_round_mode(value, places, ROUND_HALF_UP); }

PHPN_BUILTIN(round) {
    (void)self_;
    Value v = phpn_to_number(ARG(0), "round", PHPN_NULL, true);
    int64_t p = HAS(1) ? phpn_to_int(ARG(1)) : 0;
    int mode = ROUND_HALF_UP;
    if (argc > 2 && ARG(2).t == T_OBJECT) { /* RoundingMode::* (PHP 8.4) */
        static const char *const cases[] = {"HalfAwayFromZero", "HalfTowardsZero", "HalfEven", "HalfOdd",
                                            "PositiveInfinity", "NegativeInfinity", "TowardsZero", "AwayFromZero"};
        Value name = strcmp(ARG(2).o->cls->name, "RoundingMode") == 0 ? phpn_prop_get_slow(ARG(2), "name", 4, NULL, NULL) : PHPN_NULL;
        mode = 0;
        for (int i = 0; name.t == T_STRING && i < 8; i++)
            if (strlen(cases[i]) == name.len && memcmp(cases[i], name.s->data, name.len) == 0) mode = i + 1;
        if (!mode) phpn_throwf(&cls_TypeError, "round(): Argument #3 ($mode) must be of type RoundingMode|int, %s given", phpn_value_name(ARG(2)));
    } else if (argc > 2) {
        int64_t m = phpn_to_int(ARG(2));
        if (m < ROUND_HALF_UP || m > ROUND_AWAY_FROM_ZERO)
            phpn_throwf(&cls_ValueError, "round(): Argument #3 ($mode) must be a valid rounding mode (RoundingMode::*)");
        mode = (int)m;
    }
    if (v.t == T_INT && p >= 0) return phpn_float((double)v.i);
    return phpn_float(php_round_mode(phpn_to_float(v), p, mode));
}

PHPN_BUILTIN(floor) { (void)self_; (void)argc; return phpn_float(floor(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(ceil) { (void)self_; (void)argc; return phpn_float(ceil(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(sqrt) { (void)self_; (void)argc; return phpn_float(sqrt(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(sin) { (void)self_; (void)argc; return phpn_float(sin(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(cos) { (void)self_; (void)argc; return phpn_float(cos(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(tan) { (void)self_; (void)argc; return phpn_float(tan(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(log) {
    (void)self_;
    double v = log(phpn_to_float(ARG(0)));
    if (HAS(1)) v /= log(phpn_to_float(ARG(1)));
    return phpn_float(v);
}
PHPN_BUILTIN(exp) { (void)self_; (void)argc; return phpn_float(exp(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(pi) { (void)self_; (void)argc; (void)argv; return phpn_float(M_PI); }
PHPN_BUILTIN(fmod) { (void)self_; (void)argc; return phpn_float(fmod(phpn_to_float(ARG(0)), phpn_to_float(ARG(1)))); }
PHPN_BUILTIN(is_nan) { (void)self_; (void)argc; return phpn_bool(isnan(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(is_infinite) { (void)self_; (void)argc; return phpn_bool(isinf(phpn_to_float(ARG(0)))); }
PHPN_BUILTIN(is_finite) { (void)self_; (void)argc; return phpn_bool(isfinite(phpn_to_float(ARG(0)))); }

PHPN_BUILTIN(abs) {
    (void)self_; (void)argc;
    Value v = phpn_to_number(ARG(0), "abs", PHPN_NULL, true);
    if (v.t == T_INT) return v.i == INT64_MIN ? phpn_float(-(double)v.i) : phpn_int(v.i < 0 ? -v.i : v.i);
    return phpn_float(fabs(v.f));
}

PHPN_BUILTIN(intdiv) {
    (void)self_; (void)argc;
    int64_t a = phpn_to_int(ARG(0)), b = phpn_to_int(ARG(1));
    if (b == 0) phpn_throwf(&cls_DivisionByZeroError, "Division by zero");
    if (a == INT64_MIN && b == -1) phpn_throwf(&cls_ArithmeticError, "Division of PHP_INT_MIN by -1 is not an integer");
    return phpn_int(a / b);
}

PHPN_BUILTIN(pow) { (void)self_; (void)argc; return phpn_pow(ARG(0), ARG(1)); }

static Value minmax(int argc, Value *argv, int dir, const char *fn) {
    Value *items = argv;
    int n = argc;
    Value best = PHPN_NULL;
    bool have = false;
    if (argc == 1) {
        if (ARG(0).t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($value) must be of type array, %s given", fn, phpn_value_name(ARG(0)));
        if (ARG(0).a->count == 0) phpn_throwf(&cls_ValueError, "%s(): Argument #1 ($value) must contain at least one element", fn);
        FOREACH(ARG(0).a, e) {
            if (!have || phpn_cmp(phpn_deref(e->val), best) * dir > 0) { best = e->val; have = true; }
        }
        return phpn_copy(best);
    }
    for (int i = 0; i < n; i++)
        if (!have || phpn_cmp(items[i], best) * dir > 0) { best = items[i]; have = true; }
    return phpn_copy(best);
}
PHPN_BUILTIN(max) { (void)self_; return minmax(argc, argv, 1, "max"); }
PHPN_BUILTIN(min) { (void)self_; return minmax(argc, argv, -1, "min"); }

PHPN_BUILTIN(number_format) {
    (void)self_;
    double v = phpn_to_float(ARG(0));
    int64_t dec = HAS(1) ? phpn_to_int(ARG(1)) : 0;
    if (dec > INT_MAX || dec < INT_MIN) /* PHP 8.6 */
        phpn_throwf(&cls_ValueError, "number_format(): Argument #2 ($decimals) must be between %d and %d", INT_MIN, INT_MAX);
    Value dp = HAS(2) ? S(ARG(2)) : PHPN_NULL, ts = HAS(3) ? S(ARG(3)) : PHPN_NULL;
    const char *dps = dp.t == T_STRING ? dp.s->data : ".", *tss = ts.t == T_STRING ? ts.s->data : ",";
    size_t dpl = dp.t == T_STRING ? dp.len : 1, tsl = ts.t == T_STRING ? ts.len : 1;
    v = php_round(v, dec); /* a negative $decimals rounds to tens, hundreds, ... */
    if (dec < 0) dec = 0;
    bool neg = v < 0;
    char buf[512];
    size_t bl = phpn_fmt_fixed(buf, sizeof buf, fabs(v), (int)dec);
    if (neg) { bool allzero = true; for (char *p = buf; *p; p++) if (*p >= '1' && *p <= '9') allzero = false; if (allzero) neg = false; }
    char *dot = memchr(buf, '.', bl);
    size_t intlen = dot ? (size_t)(dot - buf) : bl, fraclen = dot && dec > 0 ? bl - (size_t)(dot + 1 - buf) : 0;
    /* the result is built in place: its length is known */
    size_t total = (neg ? 1 : 0) + intlen + (intlen ? (intlen - 1) / 3 : 0) * tsl + (dec > 0 && dot ? dpl + fraclen : 0);
    char *o;
    Value out = phpn_str_alloc(total, &o);
    if (neg) *o++ = '-';
    for (size_t i = 0; i < intlen;) {
        if (i && (intlen - i) % 3 == 0) { memcpy(o, tss, tsl); o += tsl; }
        size_t run = (intlen - i) % 3 ? (intlen - i) % 3 : 3; /* digits up to the next separator */
        memcpy(o, buf + i, run);
        o += run;
        i += run;
    }
    if (dec > 0 && dot) { memcpy(o, dps, dpl); o += dpl; memcpy(o, dot + 1, fraclen); }
    return out;
}

/* rand()/mt_rand()/shuffle(): the same Mersenne Twister (MT19937) and range reduction as PHP,
 * so a program that calls mt_srand($seed) gets the same sequence as under PHP */
#define MT_N 624
#define MT_M 397
#define MT_TWIST(m, u, v) ((m) ^ ((((u) & 0x80000000U) | ((v) & 0x7FFFFFFFU)) >> 1) ^ ((uint32_t)(-(int32_t)((v) & 1U)) & 0x9908b0dfU))
static uint32_t mt_state[MT_N];
static int mt_count = MT_N;
static bool rand_seeded = false;
static void mt_reload(void) {
    uint32_t *p = mt_state;
    int i;
    for (i = MT_N - MT_M; i--; ++p) *p = MT_TWIST(p[MT_M], p[0], p[1]);
    for (i = MT_M; --i; ++p) *p = MT_TWIST(p[MT_M - MT_N], p[0], p[1]);
    *p = MT_TWIST(p[MT_M - MT_N], p[0], mt_state[0]);
    mt_count = 0;
}
void phpn_mt_seed(uint32_t s) {
    mt_state[0] = s;
    for (uint32_t i = 1; i < MT_N; i++) mt_state[i] = 1812433253U * (mt_state[i - 1] ^ (mt_state[i - 1] >> 30)) + i;
    mt_reload();
    rand_seeded = true;
}
static void seed(void) {
    if (!rand_seeded) {
        struct timeval tv; gettimeofday(&tv, NULL);
        srandom((unsigned)(tv.tv_sec ^ tv.tv_usec ^ getpid()));
        phpn_mt_seed((uint32_t)(tv.tv_sec ^ tv.tv_usec ^ ((uint32_t)getpid() << 16)));
    }
}
/* random_int(): the OS CSPRNG (not tied to mt_srand()), like PHP */
static uint32_t sys_next(void) {
    uint32_t v;
    phpn_os_random(&v, sizeof v);
    return v;
}
static uint32_t mt_next(void) {
    seed();
    if (mt_count >= MT_N) mt_reload();
    uint32_t s1 = mt_state[mt_count++];
    s1 ^= s1 >> 11;
    s1 ^= (s1 << 7) & 0x9d2c5680U;
    s1 ^= (s1 << 15) & 0xefc60000U;
    return s1 ^ (s1 >> 18);
}
static int64_t rand_range_with(uint32_t (*next)(void), int64_t lo, int64_t hi) {
    uint64_t umax = (uint64_t)hi - (uint64_t)lo;
    if (umax <= UINT32_MAX) {
        uint32_t m = (uint32_t)umax, r = next();
        if (m == UINT32_MAX) return (int64_t)((uint64_t)lo + r);
        m++;
        if ((m & (m - 1)) != 0) {
            uint32_t limit = UINT32_MAX - (UINT32_MAX % m) - 1;
            while (r > limit) r = next();
        }
        return (int64_t)((uint64_t)lo + r % m);
    }
    uint64_t r = next();
    r |= (uint64_t)next() << 32;
    if (umax == UINT64_MAX) return (int64_t)((uint64_t)lo + r);
    umax++;
    if ((umax & (umax - 1)) != 0) {
        uint64_t limit = UINT64_MAX - (UINT64_MAX % umax) - 1;
        while (r > limit) { r = next(); r |= (uint64_t)next() << 32; }
    }
    return (int64_t)((uint64_t)lo + r % umax);
}
static int64_t rand_range(int64_t lo, int64_t hi) { return rand_range_with(mt_next, lo, hi); }
PHPN_BUILTIN(rand) {
    (void)self_;
    if (argc >= 2) {
        int64_t lo = phpn_to_int(ARG(0)), hi = phpn_to_int(ARG(1));
        if (hi < lo) { int64_t t = lo; lo = hi; hi = t; }
        return phpn_int(rand_range(lo, hi));
    }
    return phpn_int((int64_t)(mt_next() >> 1));
}
PHPN_BUILTIN(random_int) {
    (void)self_; (void)argc;
    int64_t lo = phpn_to_int(ARG(0)), hi = phpn_to_int(ARG(1));
    if (lo > hi) phpn_throwf(&cls_ValueError, "random_int(): Argument #1 ($min) must be less than or equal to argument #2 ($max)");
    return phpn_int(rand_range_with(sys_next, lo, hi));
}

PHPN_BUILTIN(microtime) {
    (void)self_;
    struct timeval tv; gettimeofday(&tv, NULL);
    if (HAS(0) && phpn_truthy(ARG(0))) return phpn_float((double)tv.tv_sec + tv.tv_usec / 1e6);
    char buf[64];
    int n = snprintf(buf, sizeof buf, "%.8f %ld", tv.tv_usec / 1e6, (long)tv.tv_sec);
    return phpn_str(buf, (size_t)n);
}
PHPN_BUILTIN(time) { (void)self_; (void)argc; (void)argv; return phpn_int((int64_t)time(NULL)); }
PHPN_BUILTIN(hrtime) {
    (void)self_;
    struct timespec ts; clock_gettime(CLOCK_MONOTONIC, &ts);
    if (HAS(0) && phpn_truthy(ARG(0))) return phpn_int((int64_t)ts.tv_sec * 1000000000LL + ts.tv_nsec);
    Value r = phpn_arr(2);
    phpn_arr_push(r.a, phpn_int(ts.tv_sec));
    phpn_arr_push(r.a, phpn_int(ts.tv_nsec));
    return r;
}
PHPN_BUILTIN(usleep) { (void)self_; (void)argc; usleep((useconds_t)phpn_to_int(ARG(0))); return PHPN_NULL; }

/* ===================== types ===================== */

PHPN_BUILTIN(intval) {
    (void)self_;
    if (HAS(1) && ARG(0).t == T_STRING) {
        int base = (int)phpn_to_int(ARG(1));
        Value s = ARG(0);
        char *tmp = phpn_alloc_atomic(s.len + 1); memcpy(tmp, s.s->data, s.len); tmp[s.len] = 0;
        int64_t v = strtoll(tmp, NULL, base);
        phpn_free(tmp);
        return phpn_int(v);
    }
    return phpn_int(phpn_to_int(ARG(0)));
}
PHPN_BUILTIN(floatval) { (void)self_; (void)argc; return phpn_float(phpn_to_float(ARG(0))); }
PHPN_BUILTIN(strval) { (void)self_; (void)argc; return phpn_to_str(ARG(0)); }
PHPN_BUILTIN(boolval) { (void)self_; (void)argc; return phpn_bool(phpn_truthy(ARG(0))); }
PHPN_BUILTIN(is_int) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_INT); }
PHPN_BUILTIN(is_float) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_FLOAT); }
PHPN_BUILTIN(is_string) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_STRING); }
PHPN_BUILTIN(is_bool) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_BOOL); }
PHPN_BUILTIN(is_array) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_ARRAY); }
PHPN_BUILTIN(is_null) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_NULL); }
/* is_callable($value, $syntax_only = false, &$callable_name = null): the name as PHP's zend_get_callable_name() */
PHPN_BUILTIN_REF(is_callable) {
    Value v = ARG(0);
    bool syntax = argc > 1 && phpn_truthy(argv[1]);
    if (ref) {
        Value name;
        if (v.t == T_STRING) name = v;
        else if (v.t == T_CLOSURE) name = phpn_str_cstr(v.c->name && v.c->name[0] == '{' ? v.c->name : "Closure::__invoke");
        else if (v.t == T_OBJECT) name = phpn_concat(phpn_str_cstr(v.o->cls->name), phpn_str_cstr("::__invoke"));
        else if (v.t == T_ARRAY && v.a->count == 2) {
            Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
            if (a && b && (a->t == T_STRING || a->t == T_OBJECT || a->t == T_CLOSURE) && b->t == T_STRING) {
                Value cn = a->t == T_STRING ? *a : phpn_str_cstr(a->t == T_CLOSURE ? "Closure" : a->o->cls->name);
                name = phpn_concat(phpn_concat(cn, phpn_str_cstr("::")), *b);
            } else name = phpn_str_cstr("Array");
        } else if (v.t == T_ARRAY) name = phpn_str_cstr("Array");
        else name = phpn_to_str(v);
        phpn_assign(ref, name);
    }
    if (syntax) {
        if (v.t == T_STRING || v.t == T_CLOSURE) return phpn_bool(true);
        if (v.t == T_OBJECT) return phpn_bool(phpn_find_method(v.o->cls, "__invoke", 8) != NULL);
        if (v.t == T_ARRAY && v.a->count == 2) {
            Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
            return phpn_bool(a && b && (a->t == T_STRING || a->t == T_OBJECT || a->t == T_CLOSURE) && b->t == T_STRING);
        }
        return phpn_bool(false);
    }
    return phpn_bool(phpn_is_callable_value(v));
}

/* ===================== object functions ===================== */

PHPN_BUILTIN(is_object) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_OBJECT || ARG(0).t == T_CLOSURE); }

PHPN_BUILTIN(get_class) {
    (void)self_; (void)argc;
    if (ARG(0).t == T_CLOSURE) return phpn_str("Closure", 7);
    if (ARG(0).t != T_OBJECT) phpn_throwf(&cls_TypeError, "get_class(): Argument #1 ($object) must be of type object, %s given", phpn_value_name(ARG(0)));
    return phpn_class_name(ARG(0).o->cls);
}

PHPN_BUILTIN(get_parent_class) {
    (void)self_; (void)argc;
    PClass *c = phpn_class_of_value(ARG(0));
    return c->parent ? phpn_str_cstr(c->parent->name) : phpn_bool(false);
}

PHPN_BUILTIN(method_exists) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    if (!c) return phpn_bool(false);
    Value n = S(ARG(1));
    return phpn_bool(n.len && n.s->data[0] != '$' && phpn_find_method(c, n.s->data, n.len) != NULL); /* not property hooks */
}

/* __new_without_ctor($class): an instance whose constructor is not called (DateTime::createFromFormat(),
   ReflectionClass::newInstanceWithoutConstructor()) */
PHPN_BUILTIN(__new_without_ctor) {
    (void)self_; (void)argc;
    Value n = S(ARG(0));
    return phpn_new(phpn_class_lookup(n.s->data, n.len, true));
}

/* __method_info($classOrObject, $name): what ReflectionMethod reports (lib/reflection.php), or null */
PHPN_BUILTIN(__method_info) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    if (!c) return PHPN_NULL;
    Value n = S(ARG(1));
    const PMethodInfo *m = phpn_find_method(c, n.s->data, n.len);
    if (!m) return PHPN_NULL;
    Value ps = phpn_arr((uint32_t)m->n_params);
    for (int k = 0; k < m->n_params; k++) phpn_arr_push(ps.a, phpn_param_row(&m->params[k]));
    Value r = phpn_arr(8);
    phpn_arr_set(r.a, phpn_str_cstr("name"), phpn_str_cstr(m->name));
    phpn_arr_set(r.a, phpn_str_cstr("class"), phpn_str_cstr(m->decl->name));
    phpn_arr_set(r.a, phpn_str_cstr("static"), phpn_bool(m->is_static));
    phpn_arr_set(r.a, phpn_str_cstr("abstract"), phpn_bool(m->is_abstract));
    phpn_arr_set(r.a, phpn_str_cstr("vis"), phpn_int(m->vis));
    phpn_arr_set(r.a, phpn_str_cstr("params"), ps);
    phpn_arr_set(r.a, phpn_str_cstr("returnType"), m->ret_type ? phpn_str_cstr(m->ret_type) : PHPN_NULL);
    return r;
}

PHPN_BUILTIN(debug_backtrace) {
    (void)self_;
    return phpn_debug_backtrace(argc > 0 ? (int)phpn_to_int(ARG(0)) : 1, argc > 1 ? (int)phpn_to_int(ARG(1)) : 0);
}

/* __class_members($classOrObject): the properties and methods for ReflectionClass::getProperties() / getMethods()
   (lib/reflection.php): [name, visibility, static, declaring class, abstract] rows, those the class declares first,
   then its parent's and so on, as PHP lists them; a parent's private properties are left out */
typedef struct { int ord, seq; } MemberRow;
static int member_row_cmp(const void *a, const void *b) {
    const MemberRow *x = a, *y = b;
    return x->ord != y->ord ? (x->ord < y->ord ? -1 : 1) : (x->seq < y->seq ? -1 : x->seq > y->seq);
}

/* __static_prop($class, $name, $op, $value): a static property the class has (its own, or a parent's that is not
 * private) for Reflection (lib/reflection.php), any visibility. op 0: [] when it is uninitialized (a typed one without
 * a value yet), else [value]; op 1: assigns $value (checked against its type, coercive); null: no such property */
PHPN_BUILTIN(__static_prop) {
    (void)self_;
    PClass *c = ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL;
    if (!c) return PHPN_NULL;
    Value n = S(ARG(1));
    for (int i = 0; i < c->n_statics; i++) {
        const PStaticInfo *p = &c->statics[i];
        if (strlen(p->name) != n.len || memcmp(p->name, n.s->data, n.len) != 0) continue;
        if (p->vis == VIS_PRIVATE && p->decl != c) return PHPN_NULL;
        Value *slot = phpn_pslot(p->slot);
        if (phpn_to_int(ARG(2)) == 0) {
            Value r = phpn_arr(1);
            if (slot->t != T_UNDEF) phpn_arr_push(r.a, phpn_copy(*slot));
            return r;
        }
        Value v = argc > 3 ? phpn_copy(ARG(3)) : PHPN_NULL;
        PBox *b = phpn_box_of(slot);
        if (b && b->ty) v = phpn_ref_check(b, v, 0, 0);
        else if (p->info && p->info->ty) v = phpn_prop_check(v, p->info->ty, false, p->decl->name, p->name);
        phpn_assign(slot, v);
        return phpn_bool(true);
    }
    return PHPN_NULL;
}

PHPN_BUILTIN(__class_members) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    if (!c) return PHPN_NULL;
    Value props = phpn_arr(8), methods = phpn_arr(8);
    char *seen_m = calloc((size_t)c->n_methods + 1, 1);
    /* the default values of the properties (an object's slots before its constructor) */
    /* in a scratch object: the init_props of an eval()'d class finds its class through the object */
    PObj *scratch = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)(c->n_props ? c->n_props : 1));
    scratch->cls = c;
    Value *defs = scratch->props;
    for (int i = 0; i < c->n_props; i++) defs[i].t = T_UNDEF;
    if (c->init_props) c->init_props(defs);
    /* the rows of one class level, sorted by declaration order (static and instance properties mixed, as in PHP) */
    MemberRow *lrows = malloc(sizeof(MemberRow) * (size_t)(c->n_props + c->n_statics + 1));
    for (PClass *lvl = c; lvl; lvl = lvl->parent) {
        int nl = 0;
        Value level = phpn_arr(8); /* the rows (reachable for the GC while they are sorted) */
        for (int i = 0; i < c->n_props; i++) {
            const PPropInfo *p = &c->props[i];
            if (p->decl != lvl || (p->vis == VIS_PRIVATE && lvl != c)) continue;
            /* [name, visibility, static, declaring class, type, readonly, has default, default, set visibility, flags] */
            Value row = phpn_arr(10);
            phpn_arr_push(row.a, phpn_str(p->name, p->len)); phpn_arr_push(row.a, phpn_int(p->vis));
            phpn_arr_push(row.a, phpn_bool(false)); phpn_arr_push(row.a, phpn_str_cstr(lvl->name));
            phpn_arr_push(row.a, p->type ? phpn_str_cstr(p->type) : PHPN_NULL); phpn_arr_push(row.a, phpn_bool(p->readonly));
            bool has_def = defs[i].t != T_UNDEF && !(p->pflags & PF_VIRTUAL);
            phpn_arr_push(row.a, phpn_bool(has_def)); phpn_arr_push(row.a, has_def ? phpn_copy(phpn_pval(defs[i])) : PHPN_NULL);
            phpn_arr_push(row.a, phpn_int(p->set_vis)); phpn_arr_push(row.a, phpn_int(p->pflags));
            lrows[nl] = (MemberRow){p->ord, nl};
            phpn_arr_push(level.a, row);
            nl++;
        }
        for (int i = 0; i < c->n_statics; i++) {
            const PStaticInfo *p = &c->statics[i];
            if (p->decl != lvl || (p->vis == VIS_PRIVATE && lvl != c)) continue;
            Value row = phpn_arr(10);
            phpn_arr_push(row.a, phpn_str_cstr(p->name)); phpn_arr_push(row.a, phpn_int(p->vis));
            phpn_arr_push(row.a, phpn_bool(true)); phpn_arr_push(row.a, phpn_str_cstr(lvl->name));
            phpn_arr_push(row.a, p->info && p->info->type ? phpn_str_cstr(p->info->type) : PHPN_NULL);
            phpn_arr_push(row.a, phpn_bool(false));
            /* its declared default value (when not known: its current value) */
            Value sv = p->def ? *p->def : p->slot ? phpn_pval(*p->slot) : (Value){.t = T_UNDEF};
            phpn_arr_push(row.a, phpn_bool(sv.t != T_UNDEF)); phpn_arr_push(row.a, sv.t != T_UNDEF ? phpn_copy(sv) : PHPN_NULL);
            phpn_arr_push(row.a, phpn_int(p->set_vis)); phpn_arr_push(row.a, phpn_int(0));
            lrows[nl] = (MemberRow){p->ord, nl};
            phpn_arr_push(level.a, row);
            nl++;
        }
        qsort(lrows, (size_t)nl, sizeof(MemberRow), member_row_cmp);
        for (int i = 0; i < nl; i++) phpn_arr_push(props.a, phpn_copy(level.a->e[lrows[i].seq].val));
        for (int i = 0; i < c->n_methods; i++) {
            const PMethodInfo *m = &c->methods[i];
            if (seen_m[i] || m->decl != lvl || strncmp(m->name, "__phpn", 6) == 0) continue;
            seen_m[i] = 1;
            Value row = phpn_arr(5);
            phpn_arr_push(row.a, phpn_str_cstr(m->name)); phpn_arr_push(row.a, phpn_int(m->vis));
            phpn_arr_push(row.a, phpn_bool(m->is_static)); phpn_arr_push(row.a, phpn_str_cstr(m->decl->name));
            phpn_arr_push(row.a, phpn_bool(m->is_abstract));
            phpn_arr_push(methods.a, row);
        }
    }
    for (int i = 0; i < c->n_methods; i++) { /* from interfaces and traits */
        const PMethodInfo *m = &c->methods[i];
        if (seen_m[i] || strncmp(m->name, "__phpn", 6) == 0) continue;
        Value row = phpn_arr(5);
        phpn_arr_push(row.a, phpn_str_cstr(m->name)); phpn_arr_push(row.a, phpn_int(m->vis));
        phpn_arr_push(row.a, phpn_bool(m->is_static)); phpn_arr_push(row.a, phpn_str_cstr(m->decl ? m->decl->name : c->name));
        phpn_arr_push(row.a, phpn_bool(m->is_abstract));
        phpn_arr_push(methods.a, row);
    }
    free(seen_m);
    free(lrows);
    /* class constants (and enum cases): [name, visibility, declaring class] */
    Value consts = phpn_arr(c->n_consts);
    for (int i = 0; i < c->n_consts; i++) {
        const PConstInfo *k = &c->consts[i];
        if (strncmp(k->name, "__phpn", 6) == 0 || (k->vis == VIS_PRIVATE && k->decl && k->decl != c)) continue;
        Value row = phpn_arr(3);
        phpn_arr_push(row.a, phpn_str_cstr(k->name)); phpn_arr_push(row.a, phpn_int(k->vis));
        phpn_arr_push(row.a, phpn_str_cstr(k->decl ? k->decl->name : c->name));
        phpn_arr_push(consts.a, row);
    }
    Value r = phpn_arr(3);
    phpn_arr_set(r.a, phpn_str_cstr("props"), props);
    phpn_arr_set(r.a, phpn_str_cstr("methods"), methods);
    phpn_arr_set(r.a, phpn_str_cstr("consts"), consts);
    return r;
}

/* __class_name($class): the declared name of a class (through an alias, in its declared case), null when unknown */
PHPN_BUILTIN(__class_name) {
    (void)self_; (void)argc;
    Value n = S(ARG(0));
    PClass *c = phpn_class_lookup(n.s->data, n.len, false);
    return c ? phpn_str_cstr(c->name) : PHPN_NULL;
}

/* __class_flags($class): the CLS_* flags of a class (lib/reflection.php), -1 when there is no such class */
PHPN_BUILTIN(__class_flags) {
    (void)self_; (void)argc;
    Value n = S(ARG(0));
    PClass *c = phpn_class_lookup(n.s->data, n.len, false);
    return phpn_int(c ? c->flags & 0xffff : -1);
}

PHPN_BUILTIN(property_exists) {
    (void)self_; (void)argc;
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    if (!c) return phpn_bool(false);
    Value n = S(ARG(1));
    for (int i = 0; i < c->n_props; i++) if (c->props[i].len == n.len && memcmp(c->props[i].name, n.s->data, n.len) == 0) return phpn_bool(true);
    for (int i = 0; i < c->n_statics; i++) if (strlen(c->statics[i].name) == n.len && memcmp(c->statics[i].name, n.s->data, n.len) == 0) return phpn_bool(true);
    if (ARG(0).t == T_OBJECT && ARG(0).o->dyn) return phpn_bool(phpn_arr_lookup(ARG(0).o->dyn, phpn_key_norm(n)) != NULL);
    return phpn_bool(false);
}

/* class_exists($name, $autoload = true) & co.: the spl_autoload_register() loaders run for an unknown name */
static PClass *exists_lookup(int argc, Value *argv) {
    Value n = S(ARG(0));
    return argc > 1 && !phpn_truthy(ARG(1)) ? phpn_class_find(n.s->data, n.len) : phpn_class_lookup(n.s->data, n.len, false);
}
PHPN_BUILTIN(class_exists) { (void)self_; PClass *c = exists_lookup(argc, argv); return phpn_bool(c && !(c->flags & (CLS_INTERFACE | CLS_TRAIT))); }
PHPN_BUILTIN(interface_exists) { (void)self_; PClass *c = exists_lookup(argc, argv); return phpn_bool(c && (c->flags & CLS_INTERFACE)); }

PHPN_BUILTIN(is_a) {
    (void)self_;
    Value v = ARG(0);
    Value cn = S(ARG(1));
    PClass *target = phpn_class_find(cn.s->data, cn.len); /* no autoloading for the class asked about, as in PHP */
    if (!target) return phpn_bool(false);
    if (v.t == T_OBJECT) return phpn_bool(phpn_instanceof_cls(v.o->cls, target));
    if (v.t == T_STRING && HAS(2) && phpn_truthy(ARG(2))) { PClass *c = phpn_class_lookup(v.s->data, v.len, false); return phpn_bool(c && phpn_instanceof_cls(c, target)); }
    return phpn_bool(false);
}

PHPN_BUILTIN(is_subclass_of) {
    (void)self_; (void)argc;
    Value cn = S(ARG(1));
    PClass *target = phpn_class_find(cn.s->data, cn.len); /* no autoloading for the class asked about, as in PHP */
    PClass *c = ARG(0).t == T_OBJECT ? ARG(0).o->cls : (ARG(0).t == T_STRING ? phpn_class_lookup(ARG(0).s->data, ARG(0).len, false) : NULL);
    return phpn_bool(c && target && c != target && phpn_instanceof_cls(c, target));
}

/* the properties with mangled names ("\0Class\0name", "\0*\0name"), as the (array) cast gives them */
PHPN_BUILTIN(get_mangled_object_vars) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_OBJECT)
        phpn_throwf(&cls_TypeError, "get_mangled_object_vars(): Argument #1 ($object) must be of type object, %s given", phpn_value_name(ARG(0)));
    return phpn_props_array(ARG(0));
}

PHPN_BUILTIN(spl_object_id) {
    (void)self_; (void)argc;
    /* a Closure has no object id: a number from its address, above the ids of objects */
    if (ARG(0).t == T_CLOSURE) return phpn_int((int64_t)(((uintptr_t)ARG(0).c >> 3) | ((uint64_t)1 << 40)));
    return phpn_int(ARG(0).t == T_OBJECT ? ARG(0).o->id : 0);
}

static void gov_cb(void *ctx, Value key, Value val, int vis, PClass *decl) {
    (void)vis; (void)decl;
    PArr *a = ((Value *)ctx)->a;
    Value c = phpn_slot_copy(val, false); /* a property that is a reference shared elsewhere stays one in the array */
    phpn_arr_set(a, key, c);
    if (c.t == T_REF) a->refs = true;
}

static Value object_vars(Value obj, PClass *scope, bool refs) {
    if (obj.t != T_OBJECT) phpn_throwf(&cls_TypeError, "get_object_vars(): Argument #1 ($object) must be of type object, %s given", phpn_value_name(obj));
    Value r = phpn_arr(8);
    bool saved = phpn_props_keep_refs;
    phpn_props_keep_refs = refs;
    phpn_obj_props_each(obj, scope, false, gov_cb, &r);
    phpn_props_keep_refs = saved;
    return r;
}
Value phpn_get_object_vars(Value obj, PClass *scope) { return object_vars(obj, scope, true); }
Value phpn_get_object_vars_plain(Value obj, PClass *scope) { return object_vars(obj, scope, false); }

/* iterator_to_array: runtime/misc.c */
PHPN_BUILTIN(is_numeric) {
    (void)self_; (void)argc;
    Value v = ARG(0);
    if (v.t == T_INT || v.t == T_FLOAT) return phpn_bool(true);
    if (v.t != T_STRING) return phpn_bool(false);
    int64_t iv; double dv; bool tr;
    return phpn_bool(phpn_numeric(v.s->data, v.len, &iv, &dv, &tr) && !tr);
}
PHPN_BUILTIN(gettype) {
    (void)self_; (void)argc;
    static const char *names[] = {"NULL", "boolean", "integer", "double", "string", "array", "object", "object", "resource", "NULL"};
    return phpn_str_cstr(names[ARG(0).t]);
}
PHPN_BUILTIN(get_debug_type) { (void)self_; (void)argc; return phpn_str_cstr(phpn_type_name(ARG(0))); }

PHPN_BUILTIN(var_dump) {
    (void)self_;
    phpn_dtor_point();
    for (int i = 0; i < argc; i++) phpn_var_dump(ARG(i), 1);
    return PHPN_NULL;
}

PHPN_BUILTIN(print_r) {
    (void)self_;
    if (HAS(1) && phpn_truthy(ARG(1))) {
        Value out = phpn_str("", 0);
        phpn_print_r(ARG(0), 0, &out);
        return out;
    }
    phpn_dtor_point();
    phpn_print_r(ARG(0), 0, NULL);
    return phpn_bool(true);
}

/* ===================== array functions ===================== */

/* count($a, COUNT_RECURSIVE): an array that contains itself is counted once, with PHP's warning */
static int64_t count_recursive(PArr *a) {
    if (!phpn_rec_enter(a)) {
        phpn_warn("count(): Recursion detected");
        return 0;
    }
    int64_t n = a->count;
    for (uint32_t i = 0; i < a->used; i++) {
        PEntry *e = &a->e[i];
        if (e->key.t == T_UNDEF) continue;
        Value v = phpn_deref(e->val);
        if (v.t == T_ARRAY) n += count_recursive(v.a);
    }
    phpn_rec_leave(a);
    return n;
}

PHPN_BUILTIN(count) {
    (void)self_; (void)argc;
    Value v = ARG(0);
    if (v.t == T_OBJECT) {
        const PMethodInfo *m = phpn_find_method(v.o->cls, "count", 5);
        if (m) return phpn_int(phpn_to_int(m->fn(v, v.o->cls, 0, NULL)));
    }
    if (v.t != T_ARRAY) phpn_throwf(&cls_TypeError, "count(): Argument #1 ($value) must be of type Countable|array, %s given", phpn_value_name(v));
    if (HAS(1) && phpn_to_int(ARG(1)) == 1) {
        return phpn_int(count_recursive(v.a));
    }
    return phpn_int(v.a->count);
}

PHPN_BUILTIN(array_keys) {
    (void)self_;
    PArr *a = ARR(0, "array_keys");
    Value r = phpn_arr(a->count);
    if (argc > 1) { /* array_keys($array, $filter_value, $strict) */
        bool strict = argc > 2 && phpn_truthy(ARG(2));
        FOREACH(a, e) if (strict ? phpn_strict_eq(e->val, ARG(1)) : phpn_loose_eq(phpn_deref(e->val), ARG(1))) phpn_arr_push(r.a, e->key);
        return r;
    }
    FOREACH(a, e) phpn_arr_push(r.a, e->key);
    return r;
}

/* an element copied into r as PHP's zval_add_ref() copies it: a reference something else holds too stays one, shared */
static Value add_ref_val(PArr *r, Value v) {
    PBox *bx = v.t == T_REF ? phpn_box_of(v.p) : NULL;
    if (bx && bx->rc > 1) { bx->rc++; r->refs = true; return v; }
    return phpn_copy(phpn_deref(v));
}

PHPN_BUILTIN(array_values) {
    (void)self_; (void)argc;
    PArr *a = require_array(argv[0], "array_values", 1).a;
    Value r = phpn_arr(a->count);
    FOREACH_RAW(a, e) phpn_arr_push(r.a, add_ref_val(r.a, e->val));
    return r;
}

PHPN_BUILTIN(in_array) {
    (void)self_;
    PArr *a = ARR(1, "in_array");
    bool strict = HAS(2) && phpn_truthy(ARG(2));
    FOREACH(a, e) if (strict ? phpn_strict_eq(e->val, ARG(0)) : phpn_loose_eq(phpn_deref(e->val), ARG(0))) return phpn_bool(true);
    return phpn_bool(false);
}

PHPN_BUILTIN(array_search) {
    (void)self_;
    PArr *a = ARR(1, "array_search");
    bool strict = HAS(2) && phpn_truthy(ARG(2));
    FOREACH(a, e) if (strict ? phpn_strict_eq(e->val, ARG(0)) : phpn_loose_eq(phpn_deref(e->val), ARG(0))) return e->key;
    return phpn_bool(false);
}

PHPN_BUILTIN(array_key_exists) {
    (void)self_; (void)argc;
    PArr *a = ARR(1, "array_key_exists");
    if (ARG(0).t == T_NULL)
        phpn_error(8192, "Using null as the key parameter for array_key_exists() is deprecated, use an empty string instead");
    return phpn_bool(phpn_arr_lookup(a, phpn_key_norm(ARG(0))) != NULL);
}

PHPN_BUILTIN(array_key_first) {
    (void)self_; (void)argc;
    PArr *a = ARR(0, "array_key_first");
    FOREACH(a, e) return e->key;
    return PHPN_NULL;
}

PHPN_BUILTIN(array_key_last) {
    (void)self_; (void)argc;
    PArr *a = ARR(0, "array_key_last");
    for (int64_t i = (int64_t)a->used - 1; i >= 0; i--) if ((a->e[i].key.t != T_UNDEF)) return a->e[i].key;
    return PHPN_NULL;
}

PHPN_BUILTIN(array_is_list) {
    (void)self_; (void)argc;
    PArr *a = ARR(0, "array_is_list");
    int64_t i = 0;
    FOREACH(a, e) { if (e->key.t != T_INT || e->key.i != i) return phpn_bool(false); i++; }
    return phpn_bool(true);
}

/* array_sum / array_product: an entry that is not a number is skipped with a warning (a non-numeric string counts
 * as 0, a resource as its id), as PHP does for compatibility instead of a TypeError */
static Value binop_entries(PArr *a, bool mul, const char *fn) {
    Value s = phpn_int(mul ? 1 : 0);
    FOREACH(a, e) {
        Value v = phpn_deref(e->val);
        bool bad = false;
        if (v.t == T_ARRAY || v.t == T_OBJECT || v.t == T_CLOSURE) {
            phpn_warn("%s(): %s is not supported on type %s", fn, mul ? "Multiplication" : "Addition",
                      v.t == T_OBJECT ? v.o->cls->name : phpn_type_name(v));
            continue;
        }
        if (v.t == T_RESOURCE) { v = phpn_int(v.r->id); bad = true; }
        else if (v.t == T_STRING) {
            int64_t iv; double dv; bool tr;
            if (!phpn_numeric(v.s->data, v.len, &iv, &dv, &tr)) { v = phpn_int(0); bad = true; }
        }
        s = mul ? phpn_mul(s, v) : phpn_add(s, v);
        if (bad) phpn_warn("%s(): %s is not supported on type %s", fn, mul ? "Multiplication" : "Addition", e->val.t == T_RESOURCE ? "resource" : "string");
    }
    return s;
}
PHPN_BUILTIN(array_sum) { (void)self_; (void)argc; return binop_entries(ARR(0, "array_sum"), false, "array_sum"); }
PHPN_BUILTIN(array_product) { (void)self_; (void)argc; return binop_entries(ARR(0, "array_product"), true, "array_product"); }

PHPN_BUILTIN(array_reverse) {
    (void)self_;
    PArr *a = require_array(argv[0], "array_reverse", 1).a;
    bool pk = HAS(1) && phpn_truthy(ARG(1));
    Value r = phpn_arr(a->count);
    for (int64_t i = (int64_t)a->used - 1; i >= 0; i--) {
        PEntry *e = &a->e[i];
        if ((e->key.t == T_UNDEF)) continue;
        Value v = add_ref_val(r.a, e->val);
        if (e->key.t == T_INT && !pk) phpn_arr_push(r.a, v);
        else phpn_arr_set(r.a, e->key, v);
    }
    return r;
}

PHPN_BUILTIN(array_merge) {
    (void)self_;
    Value r = phpn_arr(8);
    for (int i = 0; i < argc; i++) {
        FOREACH(ARR(i, "array_merge"), e) {
            if (e->key.t == T_INT) phpn_arr_push(r.a, phpn_copy(phpn_deref(e->val)));
            else phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
        }
    }
    return r;
}

PHPN_BUILTIN(array_slice) {
    (void)self_;
    PArr *a = ARR(0, "array_slice");
    int64_t n = a->count, off = phpn_to_int(ARG(1));
    int64_t len = HAS(2) && ARG(2).t != T_NULL ? phpn_to_int(ARG(2)) : n;
    bool pk = HAS(3) && phpn_truthy(ARG(3));
    if (off < 0) { off += n; if (off < 0) off = 0; }
    if (off > n) off = n;
    if (len < 0) { len = n - off + len; if (len < 0) len = 0; }
    if (off + len > n) len = n - off;
    Value r = phpn_arr((uint32_t)(len > 0 ? len : 8));
    if (len <= 0) return r;
    /* a list without holes: the slice starts at entry `off` (no walk over the entries before it) */
    uint32_t p = 0;
    int64_t i = 0;
    if (a->packed && a->count == a->used) p = (uint32_t)(i = off);
    for (; p < a->used && i < off + len; p++) {
        PEntry *e = &a->e[p];
        if (e->key.t == T_UNDEF) continue;
        if (i >= off) {
            if (e->key.t == T_INT && !pk) phpn_arr_push(r.a, phpn_copy(phpn_deref(e->val)));
            else phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
        }
        i++;
    }
    return r;
}

/* range() follows PHP 8.3's rules. An input is classified as R_LONG, R_DOUBLE, R_STRING (a non-numeric string: its
 * first byte) or R_DIGIT (a one-byte numeric string: a character or a number, depending on the other input);
 * 0 means an exception was thrown */
enum { R_LONG = 1, R_DOUBLE, R_STRING, R_DIGIT };
static int range_input(Value v, int argn, int64_t *l, double *d) {
    static const char *names[] = {"", "start", "end"};
    switch (v.t) {
    case T_INT: *l = v.i; *d = (double)v.i; return R_LONG;
    case T_FLOAT:
        *d = v.f;
    check_double:
        if (isinf(*d)) phpn_throwf(&cls_ValueError, "range(): Argument #%d ($%s) must be a finite number, INF provided", argn, names[argn]);
        if (isnan(*d)) phpn_throwf(&cls_ValueError, "range(): Argument #%d ($%s) must be a finite number, NAN provided", argn, names[argn]);
        return R_DOUBLE;
    case T_STRING: {
        if (v.len == 0) {
            phpn_warn("range(): Argument #%d ($%s) must not be empty, casted to 0", argn, names[argn]);
            *l = 0; *d = 0;
            return R_LONG;
        }
        int64_t iv; double dv; bool tr;
        int t = phpn_numeric(v.s->data, v.len, &iv, &dv, &tr);
        if (t && !tr) {
            if (t == T_FLOAT) { *d = dv; goto check_double; }
            *l = iv; *d = (double)iv;
            return v.len == 1 ? R_DIGIT : R_LONG;
        }
        if (v.len != 1) phpn_warn("range(): Argument #%d ($%s) must be a single byte, subsequent bytes are ignored", argn, names[argn]);
        *l = 0; *d = 0;
        return R_STRING;
    }
    default:
        *l = phpn_to_int(v); *d = (double)*l;
        return R_LONG;
    }
}

PHPN_BUILTIN(range) {
    (void)self_;
    Value us = ARG(0), ue = ARG(1);
    bool step_is_double = false, step_neg = false;
    double step_d = 1.0;
    int64_t step = 1;
    if (HAS(2)) {
        Value st = ARG(2);
        if (st.t == T_STRING) st = phpn_to_number(st, "range", PHPN_NULL, true);
        if (st.t == T_FLOAT) {
            step_d = st.f;
            if (isinf(step_d)) phpn_throwf(&cls_ValueError, "range(): Argument #3 ($step) must be a finite number, INF provided");
            if (isnan(step_d)) phpn_throwf(&cls_ValueError, "range(): Argument #3 ($step) must be a finite number, NAN provided");
            if (step_d < 0) { step_neg = true; step_d = -step_d; }
            step = step_d >= 9.2233720368547758e18 ? 0 : (int64_t)step_d;
            if ((double)step != step_d) step_is_double = true;
        } else {
            step = phpn_to_int(st);
            if (step < 0) {
                if (step == INT64_MIN) phpn_throwf(&cls_ValueError, "range(): Argument #3 ($step) must be greater than %lld", (long long)step);
                step_neg = true;
                step = -step;
            }
            step_d = (double)step;
        }
        if (step_d == 0.0) phpn_throwf(&cls_ValueError, "range(): Argument #3 ($step) cannot be 0");
    }
    int64_t sl, el; double sd, ed;
    int stt = range_input(us, 1, &sl, &sd), ett = range_input(ue, 2, &el, &ed);
    Value r = phpn_arr(16);
    if (stt >= R_STRING || ett >= R_STRING) {
        if (stt < R_STRING || ett < R_STRING) {
            if (stt < R_STRING) {
                if (ett != R_DIGIT) phpn_warn("range(): Argument #1 ($start) must be a single byte string if argument #2 ($end) is a single byte string, argument #2 ($end) converted to 0");
                ett = R_LONG;
            } else {
                if (stt != R_DIGIT) phpn_warn("range(): Argument #2 ($end) must be a single byte string if argument #1 ($start) is a single byte string, argument #1 ($start) converted to 0");
                stt = R_LONG;
            }
            goto numeric;
        }
        if (step_is_double) {
            if (stt == R_STRING || ett == R_STRING)
                phpn_warn("range(): Argument #3 ($step) must be of type int when generating an array of characters, inputs converted to 0");
            stt = ett = R_LONG;
            goto numeric;
        }
        int lo = (unsigned char)us.s->data[0], hi = (unsigned char)ue.s->data[0];
        if (lo > hi) {
            if (lo - hi < step) goto boundary;
            for (; lo >= hi; lo -= (int)step) { char ch = (char)lo; phpn_arr_push(r.a, phpn_str(&ch, 1)); }
        } else if (hi > lo) {
            if (step_neg) goto negative;
            if (hi - lo < step) goto boundary;
            for (; lo <= hi; lo += (int)step) { char ch = (char)lo; phpn_arr_push(r.a, phpn_str(&ch, 1)); }
        } else {
            char ch = (char)lo;
            phpn_arr_push(r.a, phpn_str(&ch, 1));
        }
        return r;
    }
numeric:
    if (stt == R_DOUBLE || ett == R_DOUBLE || step_is_double) {
        if (stt != R_DOUBLE && ett != R_DOUBLE && stt == R_LONG && ett == R_LONG) { sd = (double)sl; ed = (double)el; }
        if (sd > ed) {
            if (sd - ed < step_d) goto boundary;
            double sz = (sd - ed) / step_d + 1;
            if (sz >= 1073741824.0)
                phpn_throwf(&cls_ValueError, "The supplied range exceeds the maximum array size by %.1f elements: start=%.1f, end=%.1f, step=%.1f. Max size: %.0f", sz - 1073741824.0, ed, sd, step_d, 1073741824.0);
            uint32_t size = (uint32_t)round(sz);
            double el_ = sd;
            for (uint32_t i = 0; i < size && el_ >= ed; ++i, el_ = sd - (i * step_d)) phpn_arr_push(r.a, phpn_float(el_));
        } else if (ed > sd) {
            if (step_neg) goto negative;
            if (ed - sd < step_d) goto boundary;
            double sz = (ed - sd) / step_d + 1;
            if (sz >= 1073741824.0)
                phpn_throwf(&cls_ValueError, "The supplied range exceeds the maximum array size by %.1f elements: start=%.1f, end=%.1f, step=%.1f. Max size: %.0f", sz - 1073741824.0, sd, ed, step_d, 1073741824.0);
            uint32_t size = (uint32_t)round(sz);
            double el_ = sd;
            for (uint32_t i = 0; i < size && el_ <= ed; ++i, el_ = sd + (i * step_d)) phpn_arr_push(r.a, phpn_float(el_));
        } else phpn_arr_push(r.a, phpn_float(sd));
        return r;
    }
    {
        uint64_t ustep = (uint64_t)step;
        if (sl > el) {
            if ((uint64_t)sl - (uint64_t)el < ustep) goto boundary;
            uint64_t cs = ((uint64_t)sl - (uint64_t)el) / ustep;
            if (cs >= 1073741824ULL - 1)
                phpn_throwf(&cls_ValueError, "The supplied range exceeds the maximum array size by %llu elements: start=%lld, end=%lld, step=%lld. Calculated size: %llu. Maximum size: %llu.",
                            (unsigned long long)(cs - (1073741824ULL - 1)), (long long)el, (long long)sl, (long long)ustep, (unsigned long long)cs, 1073741824ULL);
            for (uint64_t i = 0; i <= cs; ++i) phpn_arr_push(r.a, phpn_int((int64_t)((uint64_t)sl - i * ustep)));
        } else if (el > sl) {
            if (step_neg) goto negative;
            if ((uint64_t)el - (uint64_t)sl < ustep) goto boundary;
            uint64_t cs = ((uint64_t)el - (uint64_t)sl) / ustep;
            if (cs >= 1073741824ULL - 1)
                phpn_throwf(&cls_ValueError, "The supplied range exceeds the maximum array size by %llu elements: start=%lld, end=%lld, step=%lld. Calculated size: %llu. Maximum size: %llu.",
                            (unsigned long long)(cs - (1073741824ULL - 1)), (long long)sl, (long long)el, (long long)ustep, (unsigned long long)cs, 1073741824ULL);
            for (uint64_t i = 0; i <= cs; ++i) phpn_arr_push(r.a, phpn_int((int64_t)((uint64_t)sl + i * ustep)));
        } else phpn_arr_push(r.a, phpn_int(sl));
        return r;
    }
negative:
    phpn_throwf(&cls_ValueError, "range(): Argument #3 ($step) must be greater than 0 for increasing ranges");
boundary:
    phpn_throwf(&cls_ValueError, "range(): Argument #3 ($step) must be less than the range spanned by argument #1 ($start) and argument #2 ($end)");
}

PHPN_BUILTIN(array_map) {
    (void)self_;
    bool zip = ARG(0).t == T_NULL;
    if (zip && argc == 2) { ARR(1, "array_map"); return phpn_copy(ARG(1)); }
    PCallable cb = zip ? (PCallable){0} : phpn_resolve_callable(ARG(0));
    if (argc == 2) {
        PArr *a = ARR(1, "array_map");
        Value r = phpn_arr(a->count);
        FOREACH(a, e) {
            Value arg = phpn_copy(phpn_deref(e->val));
            phpn_arr_set(r.a, e->key, phpn_invoke(cb, 1, &arg));
        }
        return r;
    }
    /* multiple arrays: merge by index */
    int na = argc - 1;
    uint32_t maxn = 0;
    for (int i = 0; i < na; i++) { PArr *a = ARR(i + 1, "array_map"); if (a->count > maxn) maxn = a->count; }
    Value r = phpn_arr(maxn);
    Value *args = phpn_alloc(sizeof(Value) * (size_t)na);
    uint32_t *pos = phpn_alloc_atomic(sizeof(uint32_t) * (size_t)(na > 0 ? na : 1));
    memset(pos, 0, sizeof(uint32_t) * (size_t)(na > 0 ? na : 1)); /* atomic blocks are not zeroed */
    for (uint32_t k = 0; k < maxn; k++) {
        for (int i = 0; i < na; i++) {
            PArr *a = ARG(i + 1).a;
            while (pos[i] < a->used && (a->e[pos[i]].key.t == T_UNDEF)) pos[i]++;
            args[i] = pos[i] < a->used ? phpn_copy(phpn_deref(a->e[pos[i]++].val)) : PHPN_NULL;
        }
        if (zip) {
            Value t = phpn_arr((uint32_t)na);
            for (int i = 0; i < na; i++) phpn_arr_push(t.a, args[i]);
            phpn_arr_push(r.a, t);
        } else {
            phpn_arr_push(r.a, phpn_invoke(cb, na, args));
        }
    }
    phpn_free(pos);
    return r;
}

PHPN_BUILTIN(array_filter) {
    (void)self_;
    PArr *a = ARR(0, "array_filter");
    Value r = phpn_arr(a->count);
    int64_t mode = HAS(2) ? phpn_to_int(ARG(2)) : 0;
    if (mode < 0 || mode > 2) /* PHP 8.6 */
        phpn_throwf(&cls_ValueError, "array_filter(): Argument #3 ($mode) must be one of ARRAY_FILTER_USE_VALUE, ARRAY_FILTER_USE_KEY, or ARRAY_FILTER_USE_BOTH");
    if (!HAS(1) || ARG(1).t == T_NULL) {
        FOREACH(a, e) if (phpn_truthy(e->val)) phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
        return r;
    }
    PCallable cb = phpn_resolve_callable(ARG(1));
    FOREACH(a, e) {
        Value args[2];
        int n = 1;
        if (mode == 2) args[0] = e->key;              /* ARRAY_FILTER_USE_KEY */
        else if (mode == 1) { args[0] = phpn_copy(phpn_deref(e->val)); args[1] = e->key; n = 2; } /* USE_BOTH */
        else args[0] = phpn_copy(phpn_deref(e->val));
        if (phpn_truthy(phpn_invoke(cb, n, args))) phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
    }
    return r;
}

PHPN_BUILTIN(array_reduce) {
    (void)self_;
    PArr *a = ARR(0, "array_reduce");
    PCallable cb = phpn_resolve_callable(ARG(1));
    Value acc = HAS(2) ? phpn_copy(ARG(2)) : PHPN_NULL;
    FOREACH(a, e) { Value args[2] = {acc, phpn_copy(phpn_deref(e->val))}; acc = phpn_invoke(cb, 2, args); }
    return acc;
}

PHPN_BUILTIN(array_flip) {
    (void)self_; (void)argc;
    PArr *a = ARR(0, "array_flip");
    Value r = phpn_arr(a->count);
    FOREACH(a, e) {
        if (e->val.t != T_INT && e->val.t != T_STRING) { phpn_warn("array_flip(): Can only flip string and integer values, entry skipped"); continue; }
        phpn_arr_set(r.a, e->val, e->key);
    }
    return r;
}

PHPN_BUILTIN(array_unique) {
    (void)self_; (void)argc;
    PArr *a = ARR(0, "array_unique");
    Value r = phpn_arr(a->count);
    PArr *seen = phpn_arr_new(a->count);
    FOREACH(a, e) {
        /* an int's decimal string is a canonical integer key again: use the int, without the string round trip */
        Value k = e->val.t == T_INT ? e->val : S(e->val);
        if (phpn_arr_lookup(seen, phpn_key_norm(k))) continue;
        phpn_arr_set(seen, k, phpn_bool(true));
        phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
    }
    return r;
}

PHPN_BUILTIN(array_fill) {
    (void)self_; (void)argc;
    int64_t start = phpn_to_int(ARG(0)), n = phpn_to_int(ARG(1));
    if (n < 0) phpn_throwf(&cls_ValueError, "array_fill(): Argument #2 ($count) must be greater than or equal to 0");
    if (n > 2147483647) phpn_throwf(&cls_ValueError, "array_fill(): Argument #2 ($count) is too large");
    Value r = phpn_arr((uint32_t)(n ? n : 8));
    for (int64_t i = 0; i < n; i++) phpn_arr_set(r.a, phpn_int(start + i), phpn_copy(ARG(2)));
    return r;
}

PHPN_BUILTIN(array_fill_keys) {
    (void)self_; (void)argc;
    PArr *k = ARR(0, "array_fill_keys");
    Value r = phpn_arr(k->count);
    FOREACH(k, e) phpn_arr_set(r.a, e->val, phpn_copy(ARG(1)));
    return r;
}

PHPN_BUILTIN(array_combine) {
    (void)self_; (void)argc;
    PArr *k = ARR(0, "array_combine"), *v = ARR(1, "array_combine");
    if (k->count != v->count) phpn_throwf(&cls_ValueError, "array_combine(): Argument #1 ($keys) and argument #2 ($values) must have the same number of elements");
    Value r = phpn_arr(k->count);
    uint32_t j = 0;
    FOREACH(k, e) {
        while ((v->e[j].key.t == T_UNDEF)) j++;
        Value kv = phpn_deref(e->val); /* a key that is not an int is used as a string (a resource as "Resource id #1") */
        if (kv.t != T_INT) kv = phpn_key_norm(phpn_to_str(kv));
        phpn_arr_set(r.a, kv, phpn_copy(phpn_deref(v->e[j++].val)));
    }
    return r;
}

PHPN_BUILTIN(array_chunk) {
    (void)self_;
    PArr *a = ARR(0, "array_chunk");
    int64_t size = phpn_to_int(ARG(1));
    bool pk = HAS(2) && phpn_truthy(ARG(2));
    if (size < 1) phpn_throwf(&cls_ValueError, "array_chunk(): Argument #2 ($length) must be greater than 0");
    Value r = phpn_arr(8), cur = PHPN_NULL;
    FOREACH(a, e) {
        if (cur.t == T_NULL) cur = phpn_arr((uint32_t)size);
        if (pk) phpn_arr_set(cur.a, e->key, phpn_copy(phpn_deref(e->val))); else phpn_arr_push(cur.a, phpn_copy(phpn_deref(e->val)));
        if ((int64_t)cur.a->count == size) { phpn_arr_push(r.a, cur); cur = PHPN_NULL; }
    }
    if (cur.t != T_NULL) phpn_arr_push(r.a, cur);
    return r;
}

bool phpn_prop_column(Value obj, const char *name, uint32_t len, Value *out); /* object.c */
static bool column_fetch(Value row, Value col, Value *out) {
    if (row.t == T_ARRAY) {
        Value *p = phpn_arr_lookup(row.a, phpn_key_norm(col));
        if (!p) return false;
        *out = phpn_copy(phpn_deref(*p));
        return true;
    }
    if (row.t != T_OBJECT) return false;
    Value n = phpn_to_str(col);
    return phpn_prop_column(row, n.s->data, (uint32_t)n.len, out);
}

PHPN_BUILTIN(array_column) {
    (void)self_;
    PArr *a = ARR(0, "array_column");
    Value r = phpn_arr(a->count);
    FOREACH(a, e) {
        Value row = phpn_deref(e->val), v;
        if (row.t != T_ARRAY && row.t != T_OBJECT) continue;
        if (ARG(1).t == T_NULL) v = phpn_copy(row);
        else if (!column_fetch(row, ARG(1), &v)) continue;
        if (HAS(2) && ARG(2).t != T_NULL) {
            Value k;
            if (column_fetch(row, ARG(2), &k) && (k.t == T_INT || k.t == T_STRING)) { phpn_arr_set(r.a, phpn_key_norm(k), v); continue; }
        }
        phpn_arr_push(r.a, v);
    }
    return r;
}

/* ---------- sorting (stable merge sort) ---------- */

typedef struct { int mode; bool by_key; bool reverse; PCallable cb; int64_t flags; } SortCtx;

int phpn_natcmp(Value a, Value b, bool ci); /* stdlib.c */

/* SORT_REGULAR 0, SORT_NUMERIC 1, SORT_STRING 2, SORT_LOCALE_STRING 5, SORT_NATURAL 6, | SORT_FLAG_CASE 8 */
static int sort_flag_cmp(int64_t flags, Value x, Value y) {
    bool ci = (flags & 8) != 0;
    switch (flags & ~8) {
    case 1: { double a = phpn_to_float(x), b = phpn_to_float(y); return (a > b) - (a < b); }
    case 2: case 5: {
        Value a = S(x), b = S(y);
        size_t n = a.len < b.len ? a.len : b.len;
        int r = ci ? strncasecmp(a.s->data, b.s->data, n) : memcmp(a.s->data, b.s->data, n);
        if (r == 0) r = (a.len > b.len) - (a.len < b.len);
        return (r > 0) - (r < 0);
    }
    case 6: return phpn_natcmp(S(x), S(y), ci);
    default: return phpn_cmp(x, y);
    }
}

static int sort_cmp(SortCtx *c, PEntry *a, PEntry *b) {
    Value x = c->by_key ? a->key : phpn_deref(a->val), y = c->by_key ? b->key : phpn_deref(b->val);
    int r;
    if (c->mode == 1) {
        Value args[2] = {phpn_copy(x), phpn_copy(y)};
        Value res = phpn_invoke(c->cb, 2, args);
        int64_t v = res.t == T_INT || res.t == T_BOOL ? res.i : phpn_to_int(res);
        r = (v > 0) - (v < 0);
    } else r = c->flags ? sort_flag_cmp(c->flags, x, y) : phpn_cmp(x, y);
    return c->reverse ? -r : r;
}

static void msort(SortCtx *c, PEntry *v, PEntry *tmp, uint32_t n) {
    if (n < 2) return;
    if (n <= 12) {
        for (uint32_t i = 1; i < n; i++) {
            PEntry x = v[i];
            int64_t j = (int64_t)i - 1;
            while (j >= 0 && sort_cmp(c, &v[j], &x) > 0) { v[j + 1] = v[j]; j--; }
            v[j + 1] = x;
        }
        return;
    }
    uint32_t m = n / 2;
    msort(c, v, tmp, m);
    msort(c, v + m, tmp, n - m);
    uint32_t i = 0, j = m, k = 0;
    while (i < m && j < n) tmp[k++] = sort_cmp(c, &v[j], &v[i]) < 0 ? v[j++] : v[i++];
    while (i < m) tmp[k++] = v[i++];
    while (j < n) tmp[k++] = v[j++];
    memcpy(v, tmp, sizeof(PEntry) * n);
}

/* msort() for arrays whose sort operands (values, or keys for ksort) are all ints, compared with SORT_REGULAR: the
 * same algorithm and tie rules with the comparison inlined, so the result is identical */
#define SORT_OP(e) (by_key ? (e).key.i : (e).val.i)
#define SORT_GT(a, b) (rev ? SORT_OP(a) < SORT_OP(b) : SORT_OP(a) > SORT_OP(b))
static void msort_int(PEntry *v, PEntry *tmp, uint32_t n, bool by_key, bool rev) {
    if (n < 2) return;
    if (n <= 12) {
        for (uint32_t i = 1; i < n; i++) {
            PEntry x = v[i];
            int64_t j = (int64_t)i - 1;
            while (j >= 0 && SORT_GT(v[j], x)) { v[j + 1] = v[j]; j--; }
            v[j + 1] = x;
        }
        return;
    }
    uint32_t m = n / 2;
    msort_int(v, tmp, m, by_key, rev);
    msort_int(v + m, tmp, n - m, by_key, rev);
    if (!SORT_GT(v[m - 1], v[m])) return; /* already in order: the merge below would copy both halves unchanged */
    uint32_t i = 0, j = m, k = 0;
    while (i < m && j < n) tmp[k++] = SORT_GT(v[i], v[j]) ? v[j++] : v[i++];
    while (i < m) tmp[k++] = v[i++];
    while (j < n) tmp[k++] = v[j++];
    memcpy(v, tmp, sizeof(PEntry) * n);
}
#undef SORT_OP
#undef SORT_GT

static void do_sort(Value *ref, const char *fn, SortCtx c, bool keep_keys) {
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($array) must be of type array, %s given", fn, phpn_value_name(*ref));
    PArr *a = ref->a;
    uint32_t n = a->count;
    if (a->iters) phpn_ht_iters_box_bound(a); /* (a foreach by reference over it: see phpn_ht_iters_move() below) */
    PEntry *v = phpn_alloc(sizeof(PEntry) * (n ? n : 1));
    PEntry *tmp = phpn_alloc(sizeof(PEntry) * (n ? n : 1));
    uint32_t k = 0;
    bool all_int = c.mode == 0 && c.flags == 0;
    FOREACH_RAW(a, e) { /* the elements as stored: a reference stays one */
        v[k++] = *e;
        if ((c.by_key ? e->key.t : e->val.t) != T_INT) all_int = false;
    }
    if (all_int) msort_int(v, tmp, n, c.by_key, c.reverse);
    else msort(&c, v, tmp, n);
    PArr *r = phpn_arr_new(n);
    for (uint32_t i = 0; i < n; i++) {
        if (keep_keys) phpn_arr_set(r, v[i].key, v[i].val);
        else phpn_arr_push(r, v[i].val);
    }
    phpn_free(v); phpn_free(tmp);
    phpn_arr_took_refs(r, a);
    if (a->rc > 1) a->rc--;
    /* PHP sorts in place: a foreach by reference goes on at the same position of the sorted array */
    if (a->iters) phpn_ht_iters_move(a, r);
    *ref = phpn_arr_value(r);
}

#define SORT_FN(name, bykey, rev, keep)                                        \
    PHPN_BUILTIN_REF(name) {                                                   \
        SortCtx c = {0, bykey, rev, {0, 0}, argc > 0 ? phpn_to_int(argv[0]) : 0}; \
        do_sort(ref, #name, c, keep);                                          \
        return phpn_bool(true);                                                \
    }
SORT_FN(sort, false, false, false)
SORT_FN(rsort, false, true, false)
SORT_FN(asort, false, false, true)
SORT_FN(arsort, false, true, true)
SORT_FN(ksort, true, false, true)
SORT_FN(krsort, true, true, true)

#define USORT_FN(name, bykey, keep)                                            \
    PHPN_BUILTIN_REF(name) {                                                   \
        (void)argc;                                                            \
        SortCtx c = {1, bykey, false, phpn_resolve_callable(argv[0])};         \
        do_sort(ref, #name, c, keep);                                          \
        return phpn_bool(true);                                                \
    }
USORT_FN(usort, false, false)
USORT_FN(uasort, false, true)
USORT_FN(uksort, true, true)

PHPN_BUILTIN_REF(shuffle) {
    (void)argc; (void)argv;
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "shuffle(): Argument #1 ($array) must be of type array");
    PArr *a = ref->a;
    uint32_t n = a->count, k = 0;
    if (a->iters) phpn_ht_iters_box_bound(a);
    Value *v = phpn_alloc(sizeof(Value) * (n ? n : 1));
    FOREACH_RAW(a, e) v[k++] = e->val;
    for (int64_t i = (int64_t)n - 1; i > 0; i--) { int64_t j = rand_range(0, i); Value t = v[i]; v[i] = v[j]; v[j] = t; }
    PArr *r = phpn_arr_new(n);
    for (uint32_t i = 0; i < n; i++) phpn_arr_push(r, v[i]);
    phpn_free(v);
    phpn_arr_took_refs(r, a);
    if (a->rc > 1) a->rc--;
    if (a->iters) {
        bool *live = phpn_alloc_atomic(a->used + 1);
        for (uint32_t i = 0; i < a->used; i++) live[i] = a->e[i].key.t != T_UNDEF;
        phpn_ht_iters_remap(a, live, a->used, r);
    }
    *ref = phpn_arr_value(r);
    return phpn_bool(true);
}

static void ref_array(Value *ref, const char *fn) {
    if (ref->t == T_NULL) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($array) must be of type array, null given", fn);
    if (ref->t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($array) must be of type array, %s given", fn, phpn_value_name(*ref));
    phpn_sep(ref);
}

PHPN_BUILTIN_REF(array_push) {
    ref_array(ref, "array_push");
    for (int i = 0; i < argc; i++) phpn_arr_push(ref->a, phpn_copy(argv[i]));
    return phpn_int(ref->a->count);
}

/* removes the index slot of entry i of a hash array (linear probing: the entries after it in the probe run move back) */
static void arr_unindex(PArr *a, uint32_t i) {
    uint32_t p = (uint32_t)a->e[i].h & a->mask;
    while (a->idx[p] && a->idx[p] != i + 1) p = (p + 1) & a->mask;
    if (!a->idx[p]) return;
    uint32_t j = p;
    for (;;) {
        j = (j + 1) & a->mask;
        if (!a->idx[j]) break;
        uint32_t k = (uint32_t)a->e[a->idx[j] - 1].h & a->mask;
        if (p <= j ? (p < k && k <= j) : (p < k || k <= j)) continue;
        a->idx[p] = a->idx[j];
        p = j;
    }
    a->idx[p] = 0;
}

/* array_pop(): the last element goes in place (its slot and the deleted ones after it are freed, as PHP's nNumUsed) */
PHPN_BUILTIN_REF(array_pop) {
    (void)argc; (void)argv;
    ref_array(ref, "array_pop");
    PArr *a = ref->a;
    int64_t i = (int64_t)a->used - 1;
    while (i >= 0 && a->e[i].key.t == T_UNDEF) i--;
    if (i < 0) return PHPN_NULL;
    if (a->iters) phpn_ht_iters_box_bound(a); /* $v of a foreach by reference bound to it keeps it */
    PEntry *e = &a->e[i];
    Value v;
    if (e->val.t == T_REF) {
        v = phpn_copy(*e->val.p);
        PBox *bx = phpn_box_of(e->val.p);
        if (bx) bx->rc--;
    } else v = e->val;
    if (e->key.t == T_INT && e->key.i == a->next_index - 1) a->next_index--;
    if (!a->packed) for (int64_t j = (int64_t)a->used - 1; j >= i; j--) arr_unindex(a, (uint32_t)j);
    e->key.t = T_UNDEF;
    a->count--;
    a->used = (uint32_t)i;
    a->pos = 0;
    if (a->iters) phpn_ht_iters_clamp(a, a->used); /* as PHP's nNumUsed */
    return v;
}

/* array_shift() with a foreach by reference over the array: its iterators move as PHP moves them (a packed array is
 * compacted in place, an iterator at an element that moves goes with it; a hash is rehashed when an integer key is
 * renumbered), then to r */
static void shift_iters(PArr *a, PArr *r) {
    uint32_t used = a->used, f = 0;
    while (a->e[f].key.t == T_UNDEF) f++;
    uint32_t nu = used;
    if (f == used - 1) { /* the last slot goes: PHP's nNumUsed comes back past the deleted ones before it */
        nu = f;
        while (nu && a->e[nu - 1].key.t == T_UNDEF) nu--;
        phpn_ht_iters_clamp(a, nu);
    }
    if (phpn_arr_php_packed(a)) {
        uint32_t k = 0, ip = phpn_ht_iters_lower_pos(a, 0);
        for (uint32_t idx = 0; idx < nu; idx++) {
            if (idx == f || a->e[idx].key.t == T_UNDEF) continue;
            if (idx != k && idx == ip) {
                phpn_ht_iters_update(a, idx, k);
                ip = phpn_ht_iters_lower_pos(a, ip + 1);
            }
            k++;
        }
        phpn_ht_iters_move(a, r);
        return;
    }
    bool *live = phpn_alloc_atomic(used + 1);
    for (uint32_t i = 0; i < used; i++) live[i] = i != f && a->e[i].key.t != T_UNDEF;
    phpn_ht_iters_remap(a, live, nu, r);
}

PHPN_BUILTIN_REF(array_shift) {
    (void)argc; (void)argv;
    ref_array(ref, "array_shift");
    PArr *a = ref->a;
    Value first = PHPN_NULL;
    bool got = false;
    if (a->iters) phpn_ht_iters_box_bound(a);
    PArr *r = phpn_arr_new(a->count);
    FOREACH_RAW(a, e) {
        if (!got) { first = phpn_copy(phpn_deref(e->val)); got = true; continue; }
        if (e->key.t == T_INT) phpn_arr_push(r, e->val); else phpn_arr_set(r, e->key, e->val);
    }
    phpn_arr_took_refs(r, a);
    if (got && a->iters) shift_iters(a, r);
    *ref = phpn_arr_value(r);
    return first;
}

PHPN_BUILTIN_REF(array_unshift) {
    ref_array(ref, "array_unshift");
    PArr *a = ref->a;
    if (a->iters) phpn_ht_iters_box_bound(a);
    PArr *r = phpn_arr_new(a->count + (uint32_t)argc);
    for (int i = 0; i < argc; i++) phpn_arr_push(r, phpn_copy(argv[i]));
    FOREACH_RAW(a, e) { if (e->key.t == T_INT) phpn_arr_push(r, e->val); else phpn_arr_set(r, e->key, e->val); }
    phpn_arr_took_refs(r, a);
    if (a->iters) { phpn_ht_iters_advance(a, (uint32_t)argc); phpn_ht_iters_move(a, r); } /* as PHP */
    *ref = phpn_arr_value(r);
    return phpn_int(r->count);
}

/* ===================== functions ===================== */

PHPN_BUILTIN(call_user_func) {
    (void)self_;
    /* the arguments are values: a by-reference parameter warns (phpn_ref_arg_w()) and gets a copy, as in PHP */
    Value *args = phpn_alloc(sizeof(Value) * (argc > 1 ? argc - 1 : 1));
    for (int i = 1; i < argc; i++) args[i - 1] = argv[i].t == T_REF ? phpn_copy(phpn_deref(argv[i])) : argv[i];
    int saved = phpn_cufa_depth;
    phpn_cufa_depth = phpn_depth;
    Value r = phpn_call_value(ARG(0), argc - 1, args);
    phpn_cufa_depth = saved;
    return r;
}

PHPN_BUILTIN(call_user_func_array) {
    (void)self_; (void)argc;
    PArr *a = require_array(argv[1], "call_user_func_array", 2).a; /* (its references stay references) */
    Value *args = phpn_alloc(sizeof(Value) * (a->count + 1));
    int n = 0;
    Value bag = PHPN_NULL;
    /* (not FOREACH: the elements that are references stay references) */
    for (PEntry *e = a->e, *end = a->e + a->used; e < end; e++) {
        if (e->key.t == T_UNDEF) continue;
        if (e->key.t == T_STRING) {
            /* string keys are named arguments */
            if (bag.t == T_NULL) bag = phpn_arr(4);
            phpn_arr_set(bag.a, e->key, phpn_copy(phpn_deref(e->val)));
        } else {
            if (bag.t != T_NULL) phpn_throwf(&cls_Error, "Cannot use positional argument after named argument during unpacking");
            /* an element that is a reference reaches a by-reference parameter as that reference */
            args[n++] = e->val.t == T_REF ? e->val : phpn_copy(e->val);
        }
    }
    if (bag.t != T_NULL) {
        bag.len = PHPN_NAMED_BAG;
        args[n++] = bag;
        return phpn_call_value_spread(ARG(0), n, args);
    }
    int saved = phpn_cufa_depth;
    phpn_cufa_depth = phpn_depth;
    Value r = phpn_call_value(ARG(0), n, args);
    phpn_cufa_depth = saved;
    return r;
}

PHPN_BUILTIN(function_exists) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    for (int i = 0; i < phpn_func_table_len; i++) {
        const char *name = phpn_func_table[i].name;
        if (strlen(name) == s.len && strncasecmp(name, s.s->data, s.len) == 0) return phpn_bool(true);
    }
    return phpn_bool(phpn_func_hook && phpn_func_hook(s.s->data, s.len));
}

/* JSON: runtime/json.c */

/* ===================== var_export ===================== */

static void vx_spaces(Value *out, int n) { for (int i = 0; i < n; i++) phpn_concat_assign(out, phpn_str(" ", 1)); }

static void vx_str(Value *out, Value s) {
    phpn_concat_assign(out, phpn_str("'", 1));
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c == 0) { phpn_concat_assign(out, phpn_str("' . \"\\0\" . '", 12)); continue; } /* like PHP */
        if (c == '\'' || c == '\\') phpn_concat_assign(out, phpn_str("\\", 1));
        phpn_concat_assign(out, phpn_str(&c, 1));
    }
    phpn_concat_assign(out, phpn_str("'", 1));
}

static void vx(Value *out, Value v, int level) {
    char buf[64];
    switch (v.t) {
    case T_NULL: phpn_concat_assign(out, phpn_str("NULL", 4)); return;
    case T_BOOL: phpn_concat_assign(out, v.i ? phpn_str("true", 4) : phpn_str("false", 5)); return;
    case T_INT:
        if (v.i == INT64_MIN) { phpn_concat_assign(out, phpn_str("-9223372036854775807-1", 22)); return; } /* like PHP */
        phpn_concat_assign(out, phpn_str(buf, (size_t)snprintf(buf, sizeof buf, "%lld", (long long)v.i)));
        return;
    case T_FLOAT: {
        size_t n = phpn_fmt_double_prec(buf, v.f, phpn_serialize_precision);
        if (isfinite(v.f) && !memchr(buf, '.', n) && !memchr(buf, 'E', n)) { buf[n++] = '.'; buf[n++] = '0'; }
        phpn_concat_assign(out, phpn_str(buf, n));
        return;
    }
    case T_STRING: vx_str(out, v); return;
    case T_ARRAY: {
        PArr *ra = v.a;
        if (!phpn_rec_enter(ra)) {
            phpn_concat_assign(out, phpn_str("NULL", 4));
            phpn_warn("var_export does not handle circular references");
            return;
        }
        if (level > 1) { phpn_concat_assign(out, phpn_str("\n", 1)); vx_spaces(out, level - 1); }
        phpn_concat_assign(out, phpn_str("array (\n", 8));
        FOREACH(v.a, e) {
            vx_spaces(out, level + 1);
            if (e->key.t == T_INT) phpn_concat_assign(out, phpn_str(buf, (size_t)snprintf(buf, sizeof buf, "%lld", (long long)e->key.i)));
            else vx_str(out, e->key);
            phpn_concat_assign(out, phpn_str(" => ", 4));
            vx(out, e->val, level + 2);
            phpn_concat_assign(out, phpn_str(",\n", 2));
        }
        phpn_rec_leave(ra);
        if (level > 1) vx_spaces(out, level - 1);
        phpn_concat_assign(out, phpn_str(")", 1));
        return;
    }
    case T_OBJECT: {
        /* \Foo::__set_state(array(...)), (object) array(...) for stdClass, \Enum::Case; a lazy object is initialized */
        PObj *o = v.o->lazy ? phpn_lazy_init(v.o) : v.o;
        PClass *c = v.o->cls;
        if (!(c->flags & CLS_ENUM) && !phpn_rec_enter(o)) {
            phpn_concat_assign(out, phpn_str("NULL", 4));
            phpn_warn("var_export does not handle circular references");
            return;
        }
        if (level > 1) { phpn_concat_assign(out, phpn_str("\n", 1)); vx_spaces(out, level - 1); }
        if (c->flags & CLS_ENUM) {
            phpn_concat_assign(out, phpn_str("\\", 1));
            phpn_concat_assign(out, phpn_str_cstr(c->name));
            phpn_concat_assign(out, phpn_str("::", 2));
            phpn_concat_assign(out, o->props[0]);
            return;
        }
        if (c == &cls_stdClass) phpn_concat_assign(out, phpn_str("(object) array(\n", 16));
        else {
            phpn_concat_assign(out, phpn_str("\\", 1));
            phpn_concat_assign(out, phpn_str_cstr(c->name));
            phpn_concat_assign(out, phpn_str("::__set_state(array(\n", 21));
        }
        PArr *pf;
        bool has_pf = c != &cls_stdClass && phpn_props_for(o, &pf);
        if (has_pf) { /* ArrayObject: its elements */
            FOREACH(pf, e) {
                vx_spaces(out, level + 2);
                vx(out, e->key, level + 2);
                phpn_concat_assign(out, phpn_str(" => ", 4));
                vx(out, e->val, level + 2);
                phpn_concat_assign(out, phpn_str(",\n", 2));
            }
        } else
        for (int i = 0; i < c->n_props; i++) {
            Value pv;
            if (!phpn_prop_value(o, i, &pv)) continue;
            vx_spaces(out, level + 2);
            vx_str(out, phpn_str(c->props[i].name, c->props[i].len));
            phpn_concat_assign(out, phpn_str(" => ", 4));
            vx(out, pv, level + 2);
            phpn_concat_assign(out, phpn_str(",\n", 2));
        }
        if (o->dyn && !has_pf) FOREACH(o->dyn, e) {
            vx_spaces(out, level + 2);
            /* property names are strings in PHP ('0' => ...), even when they look like integers */
            if (e->key.t == T_INT) vx_str(out, phpn_str(buf, (size_t)snprintf(buf, sizeof buf, "%lld", (long long)e->key.i)));
            else vx_str(out, e->key);
            phpn_concat_assign(out, phpn_str(" => ", 4));
            vx(out, e->val, level + 2);
            phpn_concat_assign(out, phpn_str(",\n", 2));
        }
        phpn_rec_leave(o);
        if (level > 1) vx_spaces(out, level - 1);
        phpn_concat_assign(out, phpn_str(c == &cls_stdClass ? ")" : "))", c == &cls_stdClass ? 1 : 2));
        return;
    }
    default:
        phpn_concat_assign(out, phpn_str("\\Closure::__set_state(array(\n))", 31));
    }
}

PHPN_BUILTIN(var_export) {
    (void)self_;
    Value out = phpn_str("", 0);
    vx(&out, ARG(0), 1);
    if (HAS(1) && phpn_truthy(ARG(1))) return out;
    phpn_echo(out);
    return PHPN_NULL;
}

/* ===================== file paths ===================== */

PHPN_BUILTIN(basename) {
    (void)self_;
    Value p = S(ARG(0));
    const char *d = p.s->data;
    int64_t end = p.len;
    while (end > 1 && d[end - 1] == '/') end--;
    int64_t start = end;
    while (start > 0 && d[start - 1] != '/') start--;
    Value r = phpn_str(d + start, (size_t)(end - start));
    if (HAS(1)) {
        Value suf = S(ARG(1));
        if (suf.len < r.len && memcmp(r.s->data + r.len - suf.len, suf.s->data, suf.len) == 0) r = phpn_str(r.s->data, r.len - suf.len);
    }
    return r;
}

PHPN_BUILTIN(dirname) {
    (void)self_;
    Value p = S(ARG(0));
    int64_t levels = argc > 1 ? phpn_to_int(ARG(1)) : 1;
    if (levels < 1) phpn_throwf(&cls_ValueError, "dirname(): Argument #2 ($levels) must be greater than or equal to 1");
    const char *d = p.s->data;
    int64_t end = p.len;
    for (int64_t i = 0; i < levels; i++) {
        if (end == 0 || (end == 1 && d[0] == '/')) break;
        while (end > 1 && d[end - 1] == '/') end--;
        while (end > 0 && d[end - 1] != '/') end--;
        if (end == 0) return phpn_str(".", 1);
        while (end > 1 && d[end - 1] == '/') end--;
    }
    return phpn_str(d, (size_t)end);
}

/* ===================== memory ===================== */

PHPN_BUILTIN(memory_get_usage) { (void)self_; (void)argc; (void)argv; return phpn_int((int64_t)phpn_gc_live()); }
PHPN_BUILTIN(memory_get_peak_usage) { (void)self_; (void)argc; (void)argv; return phpn_int((int64_t)phpn_gc_peak()); }
PHPN_BUILTIN(memory_reset_peak_usage) { (void)self_; (void)argc; (void)argv; phpn_gc_reset_peak(); return PHPN_NULL; }
PHPN_BUILTIN(gc_collect_cycles) {
    (void)self_; (void)argc; (void)argv;
    return phpn_int((int64_t)phpn_gc_collect_cycles());
}
PHPN_BUILTIN(gc_enable) { (void)self_; (void)argc; (void)argv; phpn_gc_enable(true); return PHPN_NULL; }
PHPN_BUILTIN(gc_disable) { (void)self_; (void)argc; (void)argv; phpn_gc_enable(false); return PHPN_NULL; }
PHPN_BUILTIN(gc_enabled) { (void)self_; (void)argc; (void)argv; return phpn_bool(phpn_gc_enabled()); }
