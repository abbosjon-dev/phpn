/* phpn module intl_coll: collation sort keys for Collator (lib/intl_collator.php, docs/language/intl.md).
 *
 * The collation elements of the root collation and of the locale tailorings (runtime/intl/coll.h) are decoded from
 * ICU's sort keys by tools/gen-intl/coll.php; the key written here has ICU's format (primary compression, common
 * weight runs of the secondary and tertiary levels, the quaternary of "shifted", the BOCSU identical level), so
 * that Collator::getSortKey() gives the bytes ICU gives for the characters in the tables. Han characters get
 * primaries in code point order (ICU: radical-stroke order), code points outside the tables ICU's implicit weights
 * for unassigned characters. The input is NFD (the PHP side normalizes it). */
#include "phpn.h"

#include <stdlib.h>
#include <string.h>

#include "intl/coll.h"

#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

typedef struct { uint32_t p; uint16_t s, t; } CE;
typedef struct { CE *a; size_t n, cap; } CeBuf;
typedef struct { unsigned char *a; size_t n, cap; } Bytes;

static void ce_push(CeBuf *b, uint32_t p, uint16_t s, uint16_t t) {
    if (b->n == b->cap) {
        b->cap = b->cap ? b->cap * 2 : 64;
        b->a = (CE *)realloc(b->a, b->cap * sizeof(CE));
    }
    b->a[b->n].p = p; b->a[b->n].s = s; b->a[b->n].t = t;
    b->n++;
}

static void by_push(Bytes *b, unsigned char c) {
    if (b->n == b->cap) {
        b->cap = b->cap ? b->cap * 2 : 64;
        b->a = (unsigned char *)realloc(b->a, b->cap);
    }
    b->a[b->n++] = c;
}

/* appends the elements of an encoded list; returns the position after it */
static const unsigned char *ce_read(const unsigned char *d, CeBuf *out) {
    int n = *d++;
    for (int i = 0; i < n; i++) {
        int h = *d++, plen = h & 7;
        uint32_t p = 0;
        for (int k = 0; k < plen; k++) p |= (uint32_t)*d++ << (24 - 8 * k);
        uint16_t s = 0x0500, t = 0x0500;
        if (h & 8) { s = (uint16_t)(d[0] << 8 | d[1]); d += 2; }
        if (h & 16) { t = (uint16_t)(d[0] << 8 | d[1]); d += 2; }
        if (out) ce_push(out, p, s, t);
    }
    return d;
}

/* ---- tables ------------------------------------------------------------------------------------------------- */

static uint32_t *root_cp;
static const unsigned char **root_ce;

static void root_init(void) {
    if (root_cp) return;
    root_cp = (uint32_t *)malloc(COLL_ROOT_N * sizeof(uint32_t));
    root_ce = (const unsigned char **)malloc(COLL_ROOT_N * sizeof(*root_ce));
    const unsigned char *d = coll_root;
    uint32_t cp = (uint32_t)-1;
    for (int i = 0; i < COLL_ROOT_N; i++) {
        uint32_t delta = 0;
        int sh = 0;
        for (;;) {
            unsigned char b = *d++;
            delta |= (uint32_t)(b & 0x7F) << sh;
            sh += 7;
            if (!(b & 0x80)) break;
        }
        cp += delta;
        root_cp[i] = cp;
        root_ce[i] = d;
        d = ce_read(d, NULL);
    }
}

static const unsigned char *root_find(uint32_t cp) {
    int lo = 0, hi = COLL_ROOT_N - 1;
    while (lo <= hi) {
        int mid = (lo + hi) / 2;
        if (root_cp[mid] == cp) return root_ce[mid];
        if (root_cp[mid] < cp) lo = mid + 1; else hi = mid - 1;
    }
    return NULL;
}

typedef struct {
    const unsigned char *reorder; /* 256 lead bytes or NULL */
    int nchars, ncontr;
    uint32_t *cps;
    const unsigned char **chars;
    const unsigned char **contr; /* each: len, UTF-8, elements */
} Tailoring;

#define COLL_MAX_T 32
static Tailoring tails[COLL_MAX_T];
static bool tails_ok[COLL_MAX_T];

static Tailoring *tailoring(int idx) {
    if (idx < 0 || idx >= COLL_MAX_T || !coll_tailorings[idx].name) return NULL;
    Tailoring *t = &tails[idx];
    if (tails_ok[idx]) return t;
    const unsigned char *d = coll_tailorings[idx].data;
    t->reorder = NULL;
    if (*d++) { t->reorder = d; d += 256; }
    t->nchars = d[0] << 8 | d[1];
    d += 2;
    t->cps = (uint32_t *)malloc((size_t)(t->nchars + 1) * sizeof(uint32_t));
    t->chars = (const unsigned char **)malloc((size_t)(t->nchars + 1) * sizeof(*t->chars));
    for (int i = 0; i < t->nchars; i++) {
        t->cps[i] = (uint32_t)d[0] << 24 | (uint32_t)d[1] << 16 | (uint32_t)d[2] << 8 | d[3];
        d += 4;
        t->chars[i] = d;
        d = ce_read(d, NULL);
    }
    t->ncontr = d[0] << 8 | d[1];
    d += 2;
    t->contr = (const unsigned char **)malloc((size_t)(t->ncontr + 1) * sizeof(*t->contr));
    for (int i = 0; i < t->ncontr; i++) {
        t->contr[i] = d;
        d = ce_read(d + 1 + d[0], NULL);
    }
    tails_ok[idx] = true;
    return t;
}

static const unsigned char *tail_find(Tailoring *t, uint32_t cp) {
    int lo = 0, hi = t->nchars - 1;
    while (lo <= hi) {
        int mid = (lo + hi) / 2;
        if (t->cps[mid] == cp) return t->chars[mid];
        if (t->cps[mid] < cp) lo = mid + 1; else hi = mid - 1;
    }
    return NULL;
}

/* the longest contraction of t matching s; its length in bytes (0: none) */
static size_t contr_match(Tailoring *t, const unsigned char *s, size_t n, const unsigned char **ces) {
    size_t best = 0;
    for (int i = 0; t && i < t->ncontr; i++) {
        size_t len = t->contr[i][0];
        if (len > best && len <= n && memcmp(t->contr[i] + 1, s, len) == 0) {
            best = len;
            *ces = t->contr[i] + 1 + len;
        }
    }
    return best;
}

static int digit_of(uint32_t cp) {
    for (size_t i = 0; i < sizeof(coll_zeros) / sizeof(coll_zeros[0]); i++) {
        if (cp >= coll_zeros[i] && cp < coll_zeros[i] + 10) return (int)(cp - coll_zeros[i]);
    }
    return -1;
}

static int u8_dec(const unsigned char *s, size_t n, size_t *i) {
    unsigned char c = s[*i];
    int len = c < 0x80 ? 1 : (c & 0xE0) == 0xC0 ? 2 : (c & 0xF0) == 0xE0 ? 3 : 4;
    if (*i + (size_t)len > n) { (*i)++; return 0xFFFD; }
    int cp = len == 1 ? c : len == 2 ? c & 0x1F : len == 3 ? c & 0x0F : c & 0x07;
    for (int k = 1; k < len; k++) cp = (cp << 6) | (s[*i + k] & 0x3F);
    *i += (size_t)len;
    return cp;
}

static bool is_han(uint32_t c) {
    return (c >= 0x3400 && c <= 0x4DBF) || (c >= 0x4E00 && c <= 0x9FFF) || (c >= 0xF900 && c <= 0xFAFF)
        || (c >= 0x20000 && c <= 0x3FFFF);
}

/* a 3-byte primary n steps of 2 after base (bytes 02..FF) */
static uint32_t primary_add(uint32_t base, uint32_t n) {
    uint32_t b1 = base >> 24, b2 = (base >> 16 & 0xFF) - 2, b3 = (base >> 8 & 0xFF) - 2;
    uint32_t v = (b1 * 254 + b2) * 254 + b3 + n * 2;
    b3 = v % 254; v /= 254;
    b2 = v % 254; v /= 254;
    return v << 24 | (b2 + 2) << 16 | (b3 + 2) << 8;
}

static uint32_t han_primary(uint32_t c) {
    uint32_t k;
    if (c >= 0x4E00 && c <= 0x9FFF) k = c - 0x4E00;
    else if (c >= 0x3400 && c <= 0x4DBF) k = 0x5200 + (c - 0x3400);
    else if (c >= 0xF900 && c <= 0xFAFF) k = 0x6C00 + (c - 0xF900);
    else k = 0x6E00 + (c - 0x20000);
    return primary_add(COLL_HAN_BASE, k);
}

/* ICU Collation::unassignedPrimaryFromCodePoint */
static uint32_t unassigned_primary(int32_t c) {
    c++;
    uint32_t p = 2 + (uint32_t)(c % 18) * 14;
    c /= 18;
    p |= (uint32_t)(2 + c % 254) << 8;
    c /= 254;
    p |= (uint32_t)(4 + c % 251) << 16;
    return p | 0xFEu << 24;
}

static void numeric_ces(const int *dg, int len, CeBuf *out) {
    int start = 0;
    while (start < len - 1 && dg[start] == 0) start++;
    dg += start;
    len -= start;
    const uint32_t np = 0x0F000000u;
    if (len <= 7) {
        int32_t value = 0;
        for (int i = 0; i < len; i++) value = value * 10 + dg[i];
        if (value < 74) { ce_push(out, np | (uint32_t)(2 + value) << 16, 0x0500, 0x0500); return; }
        value -= 74;
        if (value < 40 * 254) {
            ce_push(out, np | (uint32_t)(76 + value / 254) << 16 | (uint32_t)(2 + value % 254) << 8, 0x0500, 0x0500);
            return;
        }
        value -= 40 * 254;
        if (value < 16 * 254 * 254) {
            ce_push(out, np | (uint32_t)(116 + value / (254 * 254)) << 16 | (uint32_t)(2 + (value / 254) % 254) << 8
                | (uint32_t)(2 + value % 254), 0x0500, 0x0500);
            return;
        }
    }
    int numPairs = (len + 1) / 2;
    uint32_t primary = np | (uint32_t)(132 - 4 + numPairs) << 16;
    while (len >= 2 && dg[len - 1] == 0 && dg[len - 2] == 0) len -= 2;
    uint32_t pair;
    int pos;
    if (len & 1) { pair = (uint32_t)dg[0]; pos = 1; } else { pair = (uint32_t)(dg[0] * 10 + dg[1]); pos = 2; }
    pair = 11 + 2 * pair;
    int shift = 8;
    while (pos < len) {
        if (shift == 0) {
            primary |= pair;
            ce_push(out, primary, 0x0500, 0x0500);
            primary = np;
            shift = 16;
        } else {
            primary |= pair << shift;
            shift -= 8;
        }
        pair = 11 + 2 * (uint32_t)(dg[pos] * 10 + dg[pos + 1]);
        pos += 2;
    }
    primary |= (pair - 1) << shift;
    ce_push(out, primary, 0x0500, 0x0500);
}

/* the collation elements of an NFD string */
static void elements(const unsigned char *s, size_t n, Tailoring *t, Tailoring *root, bool numeric, CeBuf *out) {
    size_t i = 0;
    while (i < n) {
        const unsigned char *ces = NULL;
        size_t m = contr_match(t, s + i, n - i, &ces);
        if (!m) m = contr_match(root, s + i, n - i, &ces);
        if (m) { ce_read(ces, out); i += m; continue; }
        size_t at = i;
        uint32_t cp = (uint32_t)u8_dec(s, n, &i);
        /* Thai / Lao prevowels sort after the consonant that follows them */
        if (((cp >= 0x0E40 && cp <= 0x0E44) || (cp >= 0x0EC0 && cp <= 0x0EC4)) && i < n) {
            size_t k = i;
            uint32_t nx = (uint32_t)u8_dec(s, n, &k);
            if ((nx >= 0x0E01 && nx <= 0x0E2E) || (nx >= 0x0E81 && nx <= 0x0EAE)) {
                const unsigned char *d1 = t ? tail_find(t, nx) : NULL, *d2 = t ? tail_find(t, cp) : NULL;
                if (!d1) d1 = root_find(nx);
                if (!d2) d2 = root_find(cp);
                if (d1 && d2) { ce_read(d1, out); ce_read(d2, out); i = k; continue; }
            }
        }
        if (numeric && digit_of(cp) >= 0) {
            int cap = 16, len = 0;
            int *dg = (int *)malloc((size_t)cap * sizeof(int));
            size_t j = at;
            while (j < n) {
                size_t k = j;
                int d = digit_of((uint32_t)u8_dec(s, n, &k));
                if (d < 0) break;
                if (len == cap) { cap *= 2; dg = (int *)realloc(dg, (size_t)cap * sizeof(int)); }
                dg[len++] = d;
                j = k;
            }
            numeric_ces(dg, len, out);
            free(dg);
            i = j;
            continue;
        }
        const unsigned char *d = t ? tail_find(t, cp) : NULL;
        if (!d) d = root_find(cp);
        if (d) { ce_read(d, out); continue; }
        if (is_han(cp)) ce_push(out, han_primary(cp), 0x0500, 0x0500);
        else if (cp != 0) ce_push(out, unassigned_primary((int32_t)cp), 0x0500, 0x0500);
    }
}

/* ---- the sort key ------------------------------------------------------------------------------------------ */

static void commons(Bytes *o, int *count, bool higher, int low, int middle, int high, int max) {
    if (!*count) return;
    int c = *count - 1;
    while (c >= max) { by_push(o, (unsigned char)middle); c -= max; }
    by_push(o, (unsigned char)(higher ? high - c : low + c));
    *count = 0;
}

static void w16(Bytes *o, uint32_t w) {
    by_push(o, (unsigned char)(w >> 8));
    if (w & 0xFF) by_push(o, (unsigned char)(w & 0xFF));
}

/* BOCSU-1 (ICU bocsu.cpp) */
static void bocsu_diff(Bytes *o, int32_t diff) {
    unsigned char b[4];
    if (diff >= -80) {
        if (diff <= 80) { by_push(o, (unsigned char)(0x81 + diff)); return; }
        if (diff <= 10667) { by_push(o, (unsigned char)(0xD2 + diff / 253)); by_push(o, (unsigned char)(3 + diff % 253)); return; }
        if (diff <= 192785) {
            b[2] = (unsigned char)(3 + diff % 253); diff /= 253;
            b[1] = (unsigned char)(3 + diff % 253);
            b[0] = (unsigned char)(0xFC + diff / 253);
            for (int k = 0; k < 3; k++) by_push(o, b[k]);
            return;
        }
        b[3] = (unsigned char)(3 + diff % 253); diff /= 253;
        b[2] = (unsigned char)(3 + diff % 253); diff /= 253;
        b[1] = (unsigned char)(3 + diff % 253);
        b[0] = 0xFF;
        for (int k = 0; k < 4; k++) by_push(o, b[k]);
        return;
    }
    int32_t m;
#define NEGDIVMOD(n, d, m) do { (m) = (n) % (d); (n) /= (d); if ((m) < 0) { --(n); (m) += (d); } } while (0)
    if (diff >= -10668) {
        NEGDIVMOD(diff, 253, m);
        by_push(o, (unsigned char)(0x31 + diff)); by_push(o, (unsigned char)(3 + m));
        return;
    }
    if (diff >= -192786) {
        NEGDIVMOD(diff, 253, m); b[2] = (unsigned char)(3 + m);
        NEGDIVMOD(diff, 253, m); b[1] = (unsigned char)(3 + m);
        b[0] = (unsigned char)(0x07 + diff);
        for (int k = 0; k < 3; k++) by_push(o, b[k]);
        return;
    }
    NEGDIVMOD(diff, 253, m); b[3] = (unsigned char)(3 + m);
    NEGDIVMOD(diff, 253, m); b[2] = (unsigned char)(3 + m);
    NEGDIVMOD(diff, 253, m); b[1] = (unsigned char)(3 + m);
    b[0] = 3;
    for (int k = 0; k < 4; k++) by_push(o, b[k]);
#undef NEGDIVMOD
}

/* options: strength (bits 0..3: 0 primary, 1 secondary, 2 tertiary, 3 quaternary, 15 identical), case first (bits
 * 4..5: 0 off, 1 lower, 2 upper), numeric (bit 6), shifted (bit 7), French secondary (bit 8) */
static void sort_key(const unsigned char *s, size_t n, Tailoring *t, Tailoring *root, int opts, Bytes *o) {
    int strength = opts & 15, caseFirst = opts >> 4 & 3;
    bool numeric = opts & 64, shifted = opts & 128, french = opts & 256;
    CeBuf ce = {0};
    elements(s, n, t, root, numeric, &ce);
    const unsigned char *reorder = t ? t->reorder : NULL;
    /* shifted: variable elements (and the ignorables after them) leave levels 1-3 */
    unsigned char *var = (unsigned char *)calloc(ce.n + 1, 1);
    if (shifted) {
        bool after = false;
        for (size_t i = 0; i < ce.n; i++) {
            if (ce.a[i].p != 0 && ce.a[i].p <= COLL_VARIABLE_TOP) { var[i] = 1; after = true; }
            else if (ce.a[i].p == 0 && after) var[i] = 2;
            else if (ce.a[i].p != 0) after = false;
        }
    }
    /* primary */
    unsigned int prev = 0;
    bool prevComp = false;
    for (size_t i = 0; i < ce.n; i++) {
        uint32_t p = ce.a[i].p;
        if (!p || var[i]) continue;
        unsigned int orig = p >> 24, l = reorder ? reorder[orig] : orig;
        if (l == prev && prevComp) {
            /* same compressible lead: the lead byte is left out */
        } else {
            if (prevComp) by_push(o, l < prev ? 0x03 : 0xFF);
            by_push(o, (unsigned char)l);
        }
        for (int k = 16; k >= 0 && (p & ((1u << (k + 8)) - 1)); k -= 8) by_push(o, (unsigned char)(p >> k));
        prev = l;
        prevComp = coll_compressible[orig];
    }
    if (strength >= 1) {
        by_push(o, 0x01);
        int count = 0;
        for (size_t j = 0; j < ce.n; j++) {
            size_t i = french ? ce.n - 1 - j : j;
            uint16_t w = ce.a[i].s;
            if (!w || var[i]) continue;
            if (w == 0x0500) { count++; continue; }
            commons(o, &count, w > 0x0500, 0x05, 0x25, 0x45, 0x21);
            w16(o, w);
        }
        commons(o, &count, false, 0x05, 0x25, 0x45, 0x21);
    }
    if (strength >= 2) {
        by_push(o, 0x01);
        int low = 0x05, mid = 0x65, high = 0xC5, max = 0x61;
        uint32_t common = 0x0500;
        if (caseFirst == 1) { mid = 0x25; high = 0x45; max = 0x21; }
        else if (caseFirst == 2) { low = 0x85; mid = 0xA5; max = 0x21; common = 0x8500; }
        int count = 0;
        for (size_t i = 0; i < ce.n; i++) {
            uint32_t w = ce.a[i].t;
            if (!w || var[i]) continue;
            if (caseFirst == 0) w &= 0x3F3F;
            else if (caseFirst == 2) {
                static const uint32_t swap[4] = {0x8000, 0x4000, 0, 0};
                w = (w & 0x3FFF) | swap[w >> 14];
            }
            if (w == common) { count++; continue; }
            if (caseFirst == 0) w += 0xC000;
            else if (caseFirst == 1) w += 0x4000;
            commons(o, &count, w > common, low, mid, high, max);
            w16(o, w);
        }
        commons(o, &count, false, low, mid, high, max);
    }
    if (strength >= 3) {
        by_push(o, 0x01);
        if (shifted) {
            int count = 0;
            for (size_t i = 0; i < ce.n; i++) {
                uint32_t p = ce.a[i].p;
                if (var[i] == 1) {
                    commons(o, &count, false, 0x1C, 0x8C, 0xFC, 0x71);
                    by_push(o, (unsigned char)(p >> 24));
                    for (int k = 16; k >= 0 && (p & ((1u << (k + 8)) - 1)); k -= 8) by_push(o, (unsigned char)(p >> k));
                } else if (!var[i]) count++;
            }
            commons(o, &count, false, 0x1C, 0x8C, 0xFC, 0x71);
        }
    }
    if (strength == 15) {
        by_push(o, 0x01);
        int32_t prevc = 0;
        size_t i = 0;
        while (i < n) {
            int32_t c = u8_dec(s, n, &i);
            if (prevc < 0x4E00 || prevc >= 0xA000) prevc = (prevc & ~0x7F) - (-80);
            else prevc = 0x9FFF - 10667;
            bocsu_diff(o, c - prevc);
            prevc = c;
        }
    }
    free(var);
    free(ce.a);
}

/* __coll_tailoring(string $name): int — the index of a tailoring, -1 for the root */
PHPN_BUILTIN(__coll_tailoring) {
    (void)self_; (void)argc;
    Value name = S(argv[0]);
    for (int i = 1; coll_tailorings[i].name; i++) {
        if (strlen(coll_tailorings[i].name) == name.len && memcmp(coll_tailorings[i].name, phpn_sdata(name), name.len) == 0) return phpn_int(i);
    }
    return phpn_int(-1);
}

/* __coll_key(string $nfd, int $tailoring, int $options): string */
PHPN_BUILTIN(__coll_key) {
    (void)self_; (void)argc;
    Value s = S(argv[0]);
    root_init();
    Tailoring *root = tailoring(0);
    int64_t ti = phpn_to_int(argv[1]);
    Tailoring *t = ti > 0 ? tailoring((int)ti) : NULL;
    Bytes o = {0};
    sort_key((const unsigned char *)phpn_sdata(s), s.len, t, root, (int)phpn_to_int(argv[2]), &o);
    Value r = phpn_str(o.a ? (const char *)o.a : "", o.n);
    free(o.a);
    return r;
}
