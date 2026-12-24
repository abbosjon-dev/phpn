/* mbstring: the mb_* functions over a character-encoding engine modelled on PHP's libmbfl.
 * A string is decoded to code points (MB_BAD marks a byte sequence that is invalid in its encoding), worked on, and
 * encoded back; a code point the target encoding lacks (or MB_BAD) becomes the substitute character, as set by
 * mb_substitute_character() ("none", "long" U+XXXX, "entity" &#xXXXX;, or a code point).
 * The encoding names and the conversion tables (runtime/mbdata.h) are generated from PHP 8.6 by
 * tools/gen-mbstring.php: single-byte encodings, the double-byte ones (Japanese, Chinese, Korean), simple and full
 * Unicode case mapping, East Asian width and the named HTML entities. Stateful encodings (ISO-2022-JP and its
 * relatives, ISO-2022-KR, HZ, UTF-7) and the Unicode encodings are written out below. */
#include "phpn.h"

#include <ctype.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

typedef struct { const char *name, *mime, *aliases; } MbName;
typedef struct {
    const char *name;
    const uint16_t *sb;                     /* single-byte: 256 code points (0xFFFF: none) */
    const uint16_t (*db)[2]; int ndb;      /* double-byte: (code, code point) sorted by code */
    const uint16_t (*db3)[2]; int ndb3;    /* EUC-JP 0x8F three-byte codes (low 16 bits) */
    const uint32_t (*over)[2]; int nover;  /* encoder: code points encoded otherwise (0xFFFFFF: not at all) */
    const uint32_t (*ascii)[2]; int nascii;/* bytes < 0x80 that do not decode to themselves */
} MbTable;
typedef struct { const char *name; uint32_t cp; } MbEntity;
typedef struct {
    const char *name, *base; int kind;      /* kind: 0 ISO-2022-JP, 1 JIS, 2 MS-like, 3 CP5022x */
    const uint32_t (*dec)[2]; int ndec;    /* (set << 16 | code, code point) the variant decodes otherwise than its base */
    const uint32_t (*enc)[2]; int nenc;    /* (code point, set << 16 | code) it encodes otherwise */
} MbJisVariant;

#include "mbdata.h"
#include "mbext.h"

/* the defaults when runtime/mod_mbext.c, mod_mbcns.c, mod_mbjis2004.c or mod_mbgb18030.c is not linked */
__attribute__((weak)) const MbExt *phpn_mb_ext(void) { return NULL; }
__attribute__((weak)) const MbCns *phpn_mb_cns(void) { return NULL; }
__attribute__((weak)) const MbJx *phpn_mb_jx(void) { return NULL; }
__attribute__((weak)) const MbGb *phpn_mb_gb(void) { return NULL; }

#define MB_BAD 0xFFFFFFFFu

enum {
    K_UTF8, K_ASCII, K_7BIT, K_8BIT, K_UCS4, K_UCS4BE, K_UCS4LE, K_UCS2, K_UCS2BE, K_UCS2LE, K_UTF32, K_UTF32BE,
    K_UTF32LE, K_UTF16, K_UTF16BE, K_UTF16LE, K_UTF7, K_UTF7IMAP, K_BASE64, K_UUENCODE, K_HTML, K_QPRINT, K_SB, K_DB,
    K_JIS, K_2022JP, K_2022KR, K_HZ, K_GB18030, K_JV, K_EUCTW, K_EUCJP2004, K_SJIS2004, K_2022JP2004
};

typedef struct { int kind; int tab; int flags; int mob; } MbKind;  /* mob: mobile emoji (mb_ext->mobile), -1 none */
enum { F_EUC3 = 1, F_JIS_KANA = 2, F_JIS_0212 = 4, F_CP5022X = 8, F_DEPRECATED = 16, F_NOWCHAR = 32, F_MACJP = 64, F_SJISWIN = 128 };

static MbKind mb_kinds[MB_N_NAMES];
static bool mb_ready;

static int table_index(const char *name) {
    for (int i = 0; i < MB_N_TABLES; i++) if (!strcmp(mb_tables[i].name, name)) return i;
    return -1;
}

static void mb_init(void) {
    if (mb_ready) return;
    mb_ready = true;
    for (int i = 0; i < MB_N_NAMES; i++) {
        const char *n = mb_names[i].name;
        MbKind k = {K_SB, table_index(n), 0, -1};
        if (!strncmp(n, "SJIS-Mobile", 11) || !strncmp(n, "UTF-8-Mobile", 12) || !strcmp(n, "ISO-2022-JP-MOBILE#KDDI")) k.mob = i;
        static const struct { const char *n; int kind; int flags; } fixed[] = {
            {"BASE64", K_BASE64, F_DEPRECATED | F_NOWCHAR}, {"UUENCODE", K_UUENCODE, F_DEPRECATED | F_NOWCHAR},
            {"HTML-ENTITIES", K_HTML, F_DEPRECATED}, {"Quoted-Printable", K_QPRINT, F_DEPRECATED | F_NOWCHAR},
            {"7bit", K_7BIT, 0}, {"8bit", K_8BIT, 0}, {"UCS-4", K_UCS4, 0}, {"UCS-4BE", K_UCS4BE, 0}, {"UCS-4LE", K_UCS4LE, 0},
            {"UCS-2", K_UCS2, 0}, {"UCS-2BE", K_UCS2BE, 0}, {"UCS-2LE", K_UCS2LE, 0}, {"UTF-32", K_UTF32, 0},
            {"UTF-32BE", K_UTF32BE, 0}, {"UTF-32LE", K_UTF32LE, 0}, {"UTF-16", K_UTF16, 0}, {"UTF-16BE", K_UTF16BE, 0},
            {"UTF-16LE", K_UTF16LE, 0}, {"UTF-8", K_UTF8, 0}, {"UTF-7", K_UTF7, 0}, {"UTF7-IMAP", K_UTF7IMAP, 0},
            {"ASCII", K_ASCII, 0}, {"ISO-2022-JP-2004", K_2022JP2004, 0},
            {"ISO-2022-KR", K_2022KR, 0}, {"HZ", K_HZ, 0}, {"GB18030", K_GB18030, 0}, {"GB18030-2022", K_GB18030, 1},
            {"EUC-TW", K_EUCTW, 0}, {"EUC-JP-2004", K_EUCJP2004, 0}, {"SJIS-2004", K_SJIS2004, 0},
        };
        for (size_t j = 0; j < sizeof fixed / sizeof fixed[0]; j++)
            if (!strcmp(fixed[j].n, n)) { k.kind = fixed[j].kind; k.flags = fixed[j].flags; k.tab = -1; }
        if (!strncmp(n, "UTF-8-Mobile", 12)) { k.kind = K_UTF8; k.tab = -1; }
        for (int j = 0; j < MB_N_JV; j++)
            if (!strcmp(mb_jv[j].name, n) || (!strcmp(n, "ISO-2022-JP-MOBILE#KDDI") && !strcmp(mb_jv[j].name, "ISO-2022-JP-KDDI"))) {
                k.kind = K_JV; k.flags = j; k.tab = table_index(mb_jv[j].base);
            }
        if (k.kind == K_SB && k.tab < 0) { /* table aliases */
            const char *t = !strcmp(n, "SJIS-win") || !strncmp(n, "SJIS-Mobile", 11) ? "CP932" : "ASCII";
            k.tab = table_index(t);
            if (k.tab < 0) k.kind = K_ASCII;
        }
        if (k.kind == K_SB && k.tab >= 0 && !mb_tables[k.tab].sb) k.kind = K_DB;
        if (k.kind == K_DB && mb_tables[k.tab].ndb3) k.flags |= F_EUC3;
        if (!strcmp(n, "SJIS-mac")) k.flags |= F_MACJP;
        if (!strcmp(n, "SJIS-win")) k.flags |= F_SJISWIN;
        if (k.kind == K_JIS || k.kind == K_2022JP) k.tab = table_index("eucJP-win");
        if (k.kind == K_2022JP) k.tab = table_index("EUC-JP");
        if (k.kind == K_2022KR) k.tab = table_index("EUC-KR");
        if (k.kind == K_HZ) k.tab = table_index("EUC-CN");
        if (k.kind == K_GB18030) k.tab = table_index("CP936");
        mb_kinds[i] = k;
    }
}

/* ---------------------------------------------------------------- state */

static int mb_internal = -1;           /* index in mb_names; -1: UTF-8 */
static bool mb_internal_set;           /* by mb_internal_encoding() or mbstring.internal_encoding: internal_encoding no longer counts */
static int mb_subst_mode = 1;          /* 0 none, 1 char, 2 long, 3 entity */
static uint32_t mb_subst_char = '?';
static int mb_detect_list[MB_N_NAMES], mb_detect_n = -1;
static int mb_utf8_idx = -1, mb_ascii_idx = -1;

static int mb_find(const char *s, size_t n) {
    mb_init();
    for (int i = 0; i < MB_N_NAMES; i++) {
        if (strlen(mb_names[i].name) == n && !strncasecmp(mb_names[i].name, s, n)) return i;
    }
    for (int i = 0; i < MB_N_NAMES; i++) {
        const char *a = mb_names[i].aliases;
        while (*a) {
            const char *e = strchr(a, '|');
            size_t l = e ? (size_t)(e - a) : strlen(a);
            if (l == n && !strncasecmp(a, s, n)) return i;
            a += l + (e ? 1 : 0);
        }
    }
    for (int i = 0; i < MB_N_NAMES; i++) /* the MIME names are accepted too */
        if (mb_names[i].mime && strlen(mb_names[i].mime) == n && !strncasecmp(mb_names[i].mime, s, n)) return i;
    return -1;
}
static int utf8_index(void) { if (mb_utf8_idx < 0) mb_utf8_idx = mb_find("UTF-8", 5); return mb_utf8_idx; }
static int ascii_index(void) { if (mb_ascii_idx < 0) mb_ascii_idx = mb_find("ASCII", 5); return mb_ascii_idx; }
static int internal_enc(void) { return mb_internal >= 0 ? mb_internal : utf8_index(); }

/* mbstring.language: the languages of libmbfl (name, short name, alias) and the detect order each starts with */
static const struct { const char *name, *code, *alias, *detect; } MB_LANGS[] = {
    {"uni", "uni", "universal", NULL}, {"neutral", "neutral", NULL, NULL},
    {"Japanese", "ja", NULL, "ASCII,JIS,UTF-8,EUC-JP,SJIS"}, {"Korean", "ko", NULL, "ASCII,UTF-8,EUC-KR,UHC"},
    {"Simplified Chinese", "zh-cn", NULL, "ASCII,UTF-8,EUC-CN,CP936,GB18030-2022"},
    {"Traditional Chinese", "zh-tw", NULL, "ASCII,UTF-8,EUC-TW,BIG-5"},
    {"Russian", "ru", NULL, "ASCII,UTF-8,KOI8-R,CP1251,CP866"}, {"Armenian", "hy", NULL, "ASCII,UTF-8,ArmSCII-8"},
    {"Turkish", "tr", NULL, "ASCII,UTF-8,CP1254,ISO-8859-9"}, {"Ukrainian", "ua", NULL, "ASCII,UTF-8,KOI8-U"},
    {"English", "en", NULL, NULL}, {"German", "de", "Deutsch", NULL},
};
static int mb_lang = 1; /* neutral */

/* the default detect order of the language (also what "auto" stands for) */
static int default_detect(int *out, int max) {
    const char *d = MB_LANGS[mb_lang].detect;
    if (!d) d = "ASCII,UTF-8";
    int n = 0;
    while (*d && n < max) {
        const char *c = strchr(d, ',');
        size_t l = c ? (size_t)(c - d) : strlen(d);
        int x = mb_find(d, l);
        if (x >= 0) out[n++] = x;
        d += l + (c ? 1 : 0);
    }
    return n;
}
/* mbstring.strict_detection */
static bool ini_strict(void) {
    const char *v = phpn_ini_str("mbstring.strict_detection");
    return v && (!strcasecmp(v, "1") || !strcasecmp(v, "on") || !strcasecmp(v, "yes") || !strcasecmp(v, "true") || atoi(v) != 0);
}
static void detect_populate(void) {
    if (mb_detect_n < 0) mb_detect_n = default_detect(mb_detect_list, MB_N_NAMES);
}

static void enc_deprecation(int e, const char *fn) {
    (void)fn;
    const char *n = mb_names[e].name, *m = NULL;
    if (!strcmp(n, "BASE64")) m = "Handling Base64 via mbstring is deprecated; use base64_encode/base64_decode instead";
    else if (!strcmp(n, "Quoted-Printable")) m = "Handling QPrint via mbstring is deprecated; use quoted_printable_encode/quoted_printable_decode instead";
    else if (!strcmp(n, "HTML-ENTITIES")) m = "Handling HTML entities via mbstring is deprecated; use htmlspecialchars, htmlentities, or mb_encode_numericentity/mb_decode_numericentity instead";
    else if (!strcmp(n, "UUENCODE")) m = "Handling Uuencode via mbstring is deprecated; use convert_uuencode/convert_uudecode instead";
    if (m) {
        char b[300];
        snprintf(b, sizeof b, "%s(): %s", fn, m);
        phpn_error(8192, b);
    }
}

/* PHP remembers the last encoding name it looked up: the deprecation is given when the name changes */
static char mb_last_name[64];
static void enc_deprecation_named(int e, const char *fn, Value name) {
    if (name.len < sizeof mb_last_name && !strcasecmp(mb_last_name, name.s->data)) return;
    snprintf(mb_last_name, sizeof mb_last_name, "%s", name.len < sizeof mb_last_name ? name.s->data : "");
    enc_deprecation(e, fn);
}

/* the encoding argument (null: the internal encoding) with PHP's ValueError */
static int enc_arg(Value v, const char *fn, int argn, const char *pname) {
    mb_init();
    if (v.t == T_NULL || v.t == T_UNDEF) return internal_enc();
    v = S(v);
    int e = mb_find(v.s->data, strlen(v.s->data));
    if (e < 0) phpn_throwf(&cls_ValueError, "%s(): Argument #%d ($%s) must be a valid encoding, \"%s\" given", fn, argn, pname, v.s->data);
    enc_deprecation_named(e, fn, v);
    return e;
}

/* ---------------------------------------------------------------- buffers */

typedef struct { uint32_t *a; size_t n, cap; } Cps;
typedef struct { char *d; size_t n, cap; } Buf;

static void cps_push(Cps *c, uint32_t v) {
    if (c->n == c->cap) { c->cap = c->cap ? c->cap * 2 : 64; PHPN_MEM_CHECK(c->cap * sizeof(uint32_t)); c->a = realloc(c->a, c->cap * sizeof(uint32_t)); }
    c->a[c->n++] = v;
}
static void buf_put(Buf *b, const void *s, size_t n) {
    if (b->n + n > b->cap) { b->cap = (b->n + n) * 2 + 32; PHPN_MEM_CHECK(b->cap); b->d = realloc(b->d, b->cap); }
    memcpy(b->d + b->n, s, n);
    b->n += n;
}
static void buf_c(Buf *b, int c) { char ch = (char)c; buf_put(b, &ch, 1); }
static Value buf_value(Buf *b) { Value v = phpn_str(b->d ? b->d : "", b->n); free(b->d); b->d = NULL; b->n = b->cap = 0; return v; }

/* ---------------------------------------------------------------- tables */

static uint32_t db_lookup(const MbTable *t, uint32_t code) {
    if (code > 0xFFFF) {
        if ((code >> 16) != 0x8F || !t->ndb3) return MB_BAD;
        uint16_t k = (uint16_t)code;
        int lo = 0, hi = t->ndb3 - 1;
        while (lo <= hi) { int m = (lo + hi) / 2; if (t->db3[m][0] == k) return t->db3[m][1]; if (t->db3[m][0] < k) lo = m + 1; else hi = m - 1; }
        return MB_BAD;
    }
    int lo = 0, hi = t->ndb - 1;
    while (lo <= hi) { int m = (lo + hi) / 2; if (t->db[m][0] == code) return t->db[m][1]; if (t->db[m][0] < code) lo = m + 1; else hi = m - 1; }
    return MB_BAD;
}
static bool db_lead(const MbTable *t, unsigned b) { /* some two-byte code starts with b */
    int lo = 0, hi = t->ndb - 1;
    uint32_t k = b << 8;
    while (lo <= hi) { int m = (lo + hi) / 2; if (t->db[m][0] < k) lo = m + 1; else hi = m - 1; }
    return lo < t->ndb && (t->db[lo][0] >> 8) == b;
}

/* encoder index: (code point, code) sorted by code point, lowest code first; built on first use */
typedef struct { uint32_t cp, code; } RevE;
static RevE *rev_tab[MB_N_TABLES];
static int rev_n[MB_N_TABLES];
static int rev_cmp(const void *a, const void *b) {
    const RevE *x = a, *y = b;
    return x->cp != y->cp ? (x->cp < y->cp ? -1 : 1) : (x->code < y->code ? -1 : x->code > y->code);
}
static uint32_t enc_lookup(int ti, uint32_t cp) { /* the code, or MB_BAD */
    const MbTable *t = &mb_tables[ti];
    if (t->sb) {
        /* as PHP, the highest byte of a code point two bytes decode to (ArmSCII-8's punctuation) */
        static uint8_t hi[MB_N_TABLES][128];
        static bool hi_ready[MB_N_TABLES];
        if (cp == 0xFFFF) return MB_BAD; /* the marker of the bytes that are no character */
        if (!hi_ready[ti]) {
            for (int b = 0x80; b < 256; b++) if (t->sb[b] < 0x80) hi[ti][t->sb[b]] = (uint8_t)b;
            hi_ready[ti] = true;
        }
        if (cp < 0x80 && hi[ti][cp]) return hi[ti][cp];
        if (cp < 0x80 && t->sb[cp] == cp) return cp;
        for (int b = 255; b >= 0; b--) if (t->sb[b] == cp) return (uint32_t)b;
        return MB_BAD;
    }
    for (int i = 0; i < t->nover; i++) if (t->over[i][0] == cp) return t->over[i][1] == 0xFFFFFF ? MB_BAD : t->over[i][1];
    if (cp < 0x80) {
        for (int i = 0; i < t->nascii; i++) if (t->ascii[i][0] == cp) goto table;
        return cp;
    }
table:
    if (!rev_tab[ti]) {
        int n = t->ndb + t->ndb3;
        RevE *r = malloc(sizeof(RevE) * (size_t)(n ? n : 1));
        for (int i = 0; i < t->ndb; i++) { r[i].cp = t->db[i][1]; r[i].code = t->db[i][0]; }
        for (int i = 0; i < t->ndb3; i++) { r[t->ndb + i].cp = t->db3[i][1]; r[t->ndb + i].code = 0x8F0000u | t->db3[i][0]; }
        qsort(r, (size_t)n, sizeof(RevE), rev_cmp);
        rev_n[ti] = n;
        rev_tab[ti] = r;
    }
    int lo = 0, hi = rev_n[ti] - 1;
    while (lo <= hi) {
        int m = (lo + hi) / 2;
        if (rev_tab[ti][m].cp < cp) lo = m + 1; else hi = m - 1;
    }
    if (lo < rev_n[ti] && rev_tab[ti][lo].cp == cp) return rev_tab[ti][lo].code;
    return MB_BAD;
}

/* (key, value) pairs sorted by key */
static uint32_t pairs_find(const uint32_t (*t)[2], int n, uint32_t key, bool *found) {
    int lo = 0, hi = n - 1;
    while (lo <= hi) {
        int m = (lo + hi) / 2;
        if (t[m][0] == key) { *found = true; return t[m][1]; }
        if (t[m][0] < key) lo = m + 1; else hi = m - 1;
    }
    *found = false;
    return 0;
}

/* ---------------------------------------------------------------- the tables in runtime/mod_mbext.c */

static void mb_ext_missing(int e) {
    phpn_throwf(&cls_Error, "The tables of encoding \"%s\" are not built into this program (phpn adds them when the source names the encoding)", mb_names[e].name);
}
static const MbExt *mb_ext_need(int e) {
    const MbExt *x = phpn_mb_ext();
    if (!x) mb_ext_missing(e);
    return x;
}
static const MbCns *cns_of(int e) { const MbCns *x = phpn_mb_cns(); if (!x) mb_ext_missing(e); return x; }
static const MbJx *jx_of(int e) { const MbJx *x = phpn_mb_jx(); if (!x) mb_ext_missing(e); return x; }
static const MbGb *gb_of(int e) { const MbGb *x = phpn_mb_gb(); if (!x) mb_ext_missing(e); return x; }

static const MbMobile *mob_cache[MB_N_NAMES];
static const MbMobile *mob_of(int e) {
    if (mb_kinds[e].mob < 0) return NULL;
    if (mob_cache[e]) return mob_cache[e];
    const MbExt *x = mb_ext_need(e);
    const char *n = !strcmp(mb_names[e].name, "ISO-2022-JP-MOBILE#KDDI") ? "ISO-2022-JP-KDDI" : mb_names[e].name;
    for (int j = 0; j < x->nmobile; j++) if (!strcmp(x->mobile[j].name, n)) return mob_cache[e] = &x->mobile[j];
    return NULL;
}

/* a mobile code: its code points (or MB_BAD) pushed, false if the code is not one of the emoji */
static bool mob_dec(const MbMobile *m, uint32_t key, Cps *o) {
    int lo = 0, hi = m->ndec - 1;
    while (lo <= hi) {
        int k = (lo + hi) / 2;
        if (m->dec[k][0] == key) {
            cps_push(o, m->dec[k][1]);
            if (m->dec[k][2]) cps_push(o, m->dec[k][2]);
            return true;
        }
        if (m->dec[k][0] < key) lo = k + 1; else hi = k - 1;
    }
    return false;
}

/* the mobile code of cp[*i] (a keycap or flag takes cp[*i + 1] too): the code, MB_BAD, or MOB_NONE (the base's) */
#define MOB_NONE 0xFFFFFFFEu
static uint32_t mob_enc(const MbMobile *m, const uint32_t *cp, size_t n, size_t *i, bool jis) {
    uint32_t c = cp[*i], lone = MB_BAD;
    bool first = false;
    for (int k = 0; k < m->npair; k++) {
        if (m->pair[k][0] != c) continue;
        if (!first) lone = m->pair[k][2];
        first = true;
        if (*i + 1 < n && m->pair[k][1] == cp[*i + 1]) { (*i)++; return m->pair[k][2]; }
    }
    /* a flag's first letter alone: invalid, except in ISO-2022-JP-KDDI (the flag it starts) */
    if (first && c >= 0x1F1E6 && c <= 0x1F1FF) return jis ? lone : MB_BAD;
    bool f;
    uint32_t r = pairs_find(m->enc, m->nenc, c, &f);
    return f ? r : MOB_NONE;
}

/* ---------------------------------------------------------------- decoding */

static void dec_utf8(const unsigned char *s, size_t n, Cps *o, const MbMobile *mob) {
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i];
        if (c < 0x80) { cps_push(o, c); i++; continue; }
        int need; uint32_t cp; unsigned lo = 0x80, hi = 0xBF;
        if (c >= 0xC2 && c <= 0xDF) { need = 1; cp = c & 0x1F; }
        else if (c >= 0xE0 && c <= 0xEF) { need = 2; cp = c & 0x0F; if (c == 0xE0) lo = 0xA0; if (c == 0xED) hi = 0x9F; }
        else if (c >= 0xF0 && c <= 0xF4) { need = 3; cp = c & 0x07; if (c == 0xF0) lo = 0x90; if (c == 0xF4) hi = 0x8F; }
        else { cps_push(o, MB_BAD); i++; continue; }
        i++;
        bool ok = true;
        for (int k = 0; k < need; k++) {
            if (i >= n || s[i] < lo || s[i] > hi) { ok = false; break; }
            cp = cp << 6 | (s[i] & 0x3F);
            lo = 0x80; hi = 0xBF;
            i++;
        }
        if (ok && mob && cp >= 0xE000 && cp < 0xF900 && mob_dec(mob, cp, o)) continue;
        cps_push(o, ok ? cp : MB_BAD);
    }
}

static void dec_utf16(const unsigned char *s, size_t n, Cps *o, int endian, bool ucs2) { /* endian 0 BE 1 LE 2 BOM */
    size_t i = 0;
    if (endian == 2) {
        endian = 0;
        if (n >= 2 && s[0] == 0xFF && s[1] == 0xFE) { endian = 1; i = 2; }
        else if (n >= 2 && s[0] == 0xFE && s[1] == 0xFF) i = 2;
    }
    while (i + 1 < n) {
        uint32_t w = endian ? (uint32_t)(s[i] | s[i + 1] << 8) : (uint32_t)(s[i] << 8 | s[i + 1]);
        i += 2;
        if (ucs2) { cps_push(o, w); continue; }
        if (w >= 0xD800 && w <= 0xDBFF) {
            if (i + 1 < n) {
                uint32_t w2 = endian ? (uint32_t)(s[i] | s[i + 1] << 8) : (uint32_t)(s[i] << 8 | s[i + 1]);
                if (w2 >= 0xDC00 && w2 <= 0xDFFF) { i += 2; cps_push(o, 0x10000 + ((w - 0xD800) << 10) + (w2 - 0xDC00)); continue; }
            }
            cps_push(o, MB_BAD);
        } else if (w >= 0xDC00 && w <= 0xDFFF) cps_push(o, MB_BAD);
        else cps_push(o, w);
    }
    if (i < n) cps_push(o, MB_BAD);
}

static void dec_utf32(const unsigned char *s, size_t n, Cps *o, int endian, bool ucs4) {
    size_t i = 0;
    if (endian == 2) {
        endian = 0;
        if (n >= 4 && s[0] == 0xFF && s[1] == 0xFE && !s[2] && !s[3]) { endian = 1; i = 4; }
        else if (n >= 4 && !s[0] && !s[1] && s[2] == 0xFE && s[3] == 0xFF) i = 4;
    }
    while (i + 3 < n) {
        uint32_t w = endian ? (uint32_t)s[i] | (uint32_t)s[i + 1] << 8 | (uint32_t)s[i + 2] << 16 | (uint32_t)s[i + 3] << 24
                            : (uint32_t)s[i] << 24 | (uint32_t)s[i + 1] << 16 | (uint32_t)s[i + 2] << 8 | s[i + 3];
        i += 4;
        if (ucs4) cps_push(o, w); /* as PHP: any value; the encoders reject what is no code point */
        else cps_push(o, w > 0x10FFFF || (w >= 0xD800 && w <= 0xDFFF) ? MB_BAD : w);
    }
    if (i < n) cps_push(o, MB_BAD);
}

static int b64v(unsigned c, bool imap) {
    if (c >= 'A' && c <= 'Z') return (int)c - 'A';
    if (c >= 'a' && c <= 'z') return (int)c - 'a' + 26;
    if (c >= '0' && c <= '9') return (int)c - '0' + 52;
    if (c == '+') return 62;
    if (c == (imap ? ',' : '/')) return 63;
    return -1;
}

/* UTF-7 / UTF7-IMAP: a base64 run ends with one error for leftover bits, a pending high surrogate, or (IMAP)
   a missing '-'; in IMAP, a non-'-' terminator is consumed with that error, and '&' before a non-base64 byte
   is an error with that byte; base64 is not allowed for what IMAP writes directly */
static void dec_utf7(const unsigned char *s, size_t n, Cps *o, bool imap) {
    size_t i = 0;
    unsigned shift = imap ? '&' : '+';
    while (i < n) {
        unsigned c = s[i];
        if (c != shift) {
            if (c >= 0x80 || (imap && (c < 0x20 || c > 0x7E))) cps_push(o, MB_BAD);
            else cps_push(o, c);
            i++;
            continue;
        }
        i++;
        if (i < n && s[i] == '-') { cps_push(o, shift); i++; continue; }
        if (imap && (i >= n || b64v(s[i], true) < 0)) { cps_push(o, MB_BAD); if (i < n) i++; continue; }
        uint32_t bits = 0, hi = 0; int nb = 0;
        while (i < n && b64v(s[i], imap) >= 0) {
            bits = (bits << 6 | (uint32_t)b64v(s[i], imap)) & 0xFFFFFF;
            nb += 6;
            i++;
            if (nb < 16) continue;
            nb -= 16;
            uint32_t w = bits >> nb & 0xFFFF;
            if (hi) {
                if (w >= 0xDC00 && w <= 0xDFFF) { cps_push(o, 0x10000 + ((hi - 0xD800) << 10) + (w - 0xDC00)); hi = 0; continue; }
                cps_push(o, MB_BAD);
                hi = 0;
            }
            if (w >= 0xD800 && w <= 0xDBFF) hi = w;
            else if ((w >= 0xDC00 && w <= 0xDFFF) || (imap && w >= 0x20 && w <= 0x7E && w != '&')) cps_push(o, MB_BAD);
            else cps_push(o, w);
        }
        bool bad = hi || nb >= 6 || (bits & ((1u << nb) - 1));
        if (i < n && s[i] == '-') i++;
        else if (imap) {
            /* at the end, leftover bits that are not zero are an error of their own */
            if (i >= n && nb > 0 && nb < 6 && (hi || (bits & ((1u << nb) - 1)))) cps_push(o, MB_BAD);
            bad = true;
            if (i < n) i++;
        }
        if (bad) cps_push(o, MB_BAD);
    }
}

static void dec_html(const unsigned char *s, size_t n, Cps *o) {
    size_t i = 0;
    while (i < n) {
        if (s[i] != '&') { cps_push(o, s[i] < 0x80 ? s[i] : s[i]); i++; continue; }
        size_t j = i + 1;
        if (j < n && s[j] == '#') {
            j++;
            bool hex = j < n && (s[j] == 'x' || s[j] == 'X');
            if (hex) j++;
            size_t st = j;
            uint64_t v = 0;
            while (j < n && (hex ? isxdigit(s[j]) : isdigit(s[j])) && j - st < 12) {
                v = v * (hex ? 16 : 10) + (uint64_t)(isdigit(s[j]) ? s[j] - '0' : (tolower(s[j]) - 'a' + 10));
                j++;
            }
            if (j > st && j < n && s[j] == ';' && v <= 0x10FFFF) { cps_push(o, (uint32_t)v); i = j + 1; continue; }
        } else {
            size_t st = j;
            while (j < n && isalnum(s[j]) && j - st < 16) j++;
            if (j > st && j < n && s[j] == ';') {
                for (int k = 0; k < MB_ENTITIES_N; k++)
                    if (strlen(mb_entities[k].name) == j - st && !memcmp(mb_entities[k].name, s + st, j - st)) { cps_push(o, mb_entities[k].cp); i = j + 1; goto next; }
                if (j - st == 4 && !memcmp(s + st, "quot", 4)) { cps_push(o, '"'); i = j + 1; continue; }
                if (j - st == 3 && !memcmp(s + st, "amp", 3)) { cps_push(o, '&'); i = j + 1; continue; }
                if (j - st == 2 && !memcmp(s + st, "lt", 2)) { cps_push(o, '<'); i = j + 1; continue; }
                if (j - st == 2 && !memcmp(s + st, "gt", 2)) { cps_push(o, '>'); i = j + 1; continue; }
            }
        }
        cps_push(o, '&');
        i++;
    next:;
    }
}

/* ISO-2022-JP family (JIS, ISO-2022-JP, -MS, CP5022x) */
static void dec_jis(int ti, int flags, const unsigned char *s, size_t n, Cps *o) {
    const MbTable *t = &mb_tables[ti];
    int mode = 0; /* 0 ASCII, 1 JIS-Roman, 2 JIS X 0208, 3 kana, 4 JIS X 0212 */
    bool so = false;
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i];
        if (c == 0x1B) {
            if (i + 2 < n && s[i + 1] == '(' && (s[i + 2] == 'B' || s[i + 2] == 'J' || s[i + 2] == 'I')) {
                mode = s[i + 2] == 'B' ? 0 : s[i + 2] == 'J' ? 1 : 3; i += 3; continue;
            }
            if (i + 2 < n && s[i + 1] == '$' && (s[i + 2] == '@' || s[i + 2] == 'B')) { mode = 2; i += 3; continue; }
            if (i + 3 < n && s[i + 1] == '$' && s[i + 2] == '(' && (s[i + 3] == '@' || s[i + 3] == 'B' || s[i + 3] == 'D')) {
                mode = s[i + 3] == 'D' ? 4 : 2; i += 4; continue;
            }
            cps_push(o, MB_BAD); i++; continue;
        }
        if (c == 0x0E && (flags & F_JIS_KANA)) { so = true; i++; continue; }
        if (c == 0x0F && (flags & F_JIS_KANA)) { so = false; i++; continue; }
        if (c >= 0x80) {
            if ((flags & F_JIS_KANA) && c >= 0xA1 && c <= 0xDF) cps_push(o, 0xFF61 + c - 0xA1);
            else cps_push(o, MB_BAD);
            i++;
            continue;
        }
        if (so && c >= 0x21 && c <= 0x5F) { cps_push(o, 0xFF61 + c - 0x21); i++; continue; }
        if (mode == 0 || c < 0x21 || c == 0x7F) { cps_push(o, c); i++; continue; }
        if (mode == 1) { cps_push(o, c == 0x5C ? 0xA5 : c == 0x7E ? 0x203E : c); i++; continue; }
        if (mode == 3) { cps_push(o, c <= 0x5F ? 0xFF61 + c - 0x21 : MB_BAD); i++; continue; }
        if (i + 1 >= n) { cps_push(o, MB_BAD); i++; continue; }
        unsigned c2 = s[i + 1];
        i += 2;
        if (c2 < 0x21 || c2 > 0x7E) { cps_push(o, MB_BAD); continue; }
        uint32_t code = (c | 0x80) << 8 | (c2 | 0x80);
        if (mode == 4) code |= 0x8F0000;
        cps_push(o, db_lookup(t, code));
    }
}

static void dec_db(int ti, int flags, const unsigned char *s, size_t n, Cps *o, const MbMobile *mob) {
    const MbTable *t = &mb_tables[ti];
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i];
        if (mob && c == 0x1B && mob->ndec && mob->dec[mob->ndec - 1][0] > 0x1B0000) {
            /* SJIS-Mobile#SOFTBANK's emoji escapes: ESC $ <page> then characters of that page up to SI */
            if (i + 2 >= n || s[i + 1] != '$') { cps_push(o, MB_BAD); i += i + 1 < n ? 2 : 1; continue; }
            unsigned page = s[i + 2];
            Cps probe = {0};
            bool any = false;
            for (unsigned q = 0x21; q < 0x80 && !any; q++) { any = mob_dec(mob, 0x1B0000u | page << 8 | q, &probe); }
            free(probe.a);
            i += 3;
            if (!any) { cps_push(o, MB_BAD); continue; }
            while (i < n) {
                unsigned q = s[i++];
                if (q == 0x0F) break;
                if (!mob_dec(mob, 0x1B0000u | page << 8 | q, o)) { cps_push(o, MB_BAD); break; }
            }
            continue;
        }
        if (c < 0x80) {
            uint32_t v = c;
            for (int k = 0; k < t->nascii; k++) if (t->ascii[k][0] == c) v = t->ascii[k][1] == 0xFFFFFF ? MB_BAD : t->ascii[k][1];
            cps_push(o, v);
            i++;
            continue;
        }
        if ((flags & F_EUC3) && c == 0x8F) { /* JIS X 0212: three bytes, good or bad; a truncated one ends the string */
            if (i + 2 < n) { cps_push(o, db_lookup(t, 0x8F0000u | (uint32_t)s[i + 1] << 8 | s[i + 2])); i += 3; }
            else { cps_push(o, MB_BAD); i = n; }
            continue;
        }
        if (mob && i + 1 < n && mob_dec(mob, c << 8 | s[i + 1], o)) { i += 2; continue; }
        if (flags & F_MACJP) { /* the codes that stand for several code points */
            int hit = -1;
            for (int q = 0; q < MB_MACJP_SEQ_N && hit < 0; q++) {
                uint32_t code = mb_macjp_seq[q][0];
                if (code == c || (code > 0xFF && i + 1 < n && code == (c << 8 | s[i + 1]))) hit = q;
            }
            if (hit >= 0) {
                for (int q = 1; q < 6 && mb_macjp_seq[hit][q]; q++) cps_push(o, mb_macjp_seq[hit][q]);
                i += mb_macjp_seq[hit][0] > 0xFF ? 2 : 1;
                continue;
            }
        }
        uint32_t v1 = db_lookup(t, c);
        if (i + 1 < n) {
            uint32_t v = db_lookup(t, c << 8 | s[i + 1]);
            if (v != MB_BAD) { cps_push(o, v); i += 2; continue; }
        }
        if (v1 != MB_BAD) { cps_push(o, v1); i++; continue; }
        cps_push(o, MB_BAD);
        /* an invalid two-byte code: whether the trail byte goes with it is the reference's (mb_badm/mb_badi) */
        if (i + 1 < n && mb_badm[ti]) {
            unsigned tr = s[i + 1];
            i += (mb_badm[ti][mb_badi[ti][c - 0x80]][tr >> 3] >> (tr & 7) & 1) ? 2 : 1;
        } else i += (db_lead(t, c) && i + 1 < n && s[i + 1] >= 0x40 && s[i + 1] != 0x7F) ? 2 : 1;
    }
}

/* HZ: ~{ and ~} switch GB 2312 on and off, ~~ is a tilde, ~ newline nothing; in GB 2312 a lead byte of a row that has
   characters takes the next byte with it, valid or not */
static void dec_hz(int ti, const unsigned char *s, size_t n, Cps *o) {
    const MbTable *t = &mb_tables[ti];
    bool gb = false;
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i];
        if (c == '~') {
            if (i + 1 >= n) break;
            unsigned d = s[i + 1];
            i += 2;
            if (d == '{' && !gb) gb = true;
            else if (d == '}' && gb) gb = false;
            else if (d == '~' && !gb) cps_push(o, '~');
            else if (d != '\n') cps_push(o, MB_BAD);
            continue;
        }
        if (!gb) { cps_push(o, c < 0x80 ? c : MB_BAD); i++; continue; }
        if (c < 0x21 || c > 0x7E || !db_lead(t, c | 0x80)) { cps_push(o, MB_BAD); i++; continue; }
        if (i + 1 >= n) { cps_push(o, MB_BAD); break; }
        unsigned d = s[i + 1];
        i += 2;
        /* PHP's HZ maps 0x212C to U+2225 rather than U+2016 */
        cps_push(o, d >= 0x21 && d <= 0x7E ? (c == 0x21 && d == 0x2C ? 0x2225 : db_lookup(t, (c | 0x80) << 8 | (d | 0x80))) : MB_BAD);
    }
}

/* ISO-2022-KR: ESC $ ) C (anywhere; it also ends SO), SO and SI around KS X 1001 */
static void dec_2022kr(int ti, const unsigned char *s, size_t n, Cps *o) {
    const MbTable *t = &mb_tables[ti];
    bool so = false;
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i];
        if (c == 0x1B) {
            size_t r = n - i - 1; /* bytes after ESC */
            if (r >= 3 && s[i + 2] == ')') {
                /* a four-byte escape: valid only as ESC $ ) C */
                if (s[i + 1] == '$' && s[i + 3] == 'C') so = false; else cps_push(o, MB_BAD);
                i += 4;
                continue;
            }
            cps_push(o, MB_BAD);
            i += r == 0 ? 1 : s[i + 1] == '$' ? (r >= 2 ? 3 : 2) : 2;
            continue;
        }
        if (c == 0x0E) { so = true; i++; continue; }
        if (c == 0x0F) { so = false; i++; continue; }
        if (c >= 0x80) { cps_push(o, MB_BAD); i++; continue; }
        if (!so) { cps_push(o, c); i++; continue; }
        if (c < 0x21 || c == 0x7F) { cps_push(o, MB_BAD); i++; continue; }
        if (i + 1 >= n) { cps_push(o, MB_BAD); break; }
        unsigned d = s[i + 1];
        i += 2;
        /* 0x2266 and 0x2267 (euro and registered sign, late additions to EUC-KR) are not decoded */
        cps_push(o, d >= 0x21 && d <= 0x7E && !(c == 0x22 && (d == 0x66 || d == 0x67)) ? db_lookup(t, (c | 0x80) << 8 | (d | 0x80)) : MB_BAD);
    }
}

static int euc_jp_table(void);
/* ---------------------------------------------------------------- EUC-TW, GB18030, JIS X 0213 (the tables of
   runtime/mod_mbext.c; the control flow is libmbfl's, so that invalid input decodes to the same errors) */

/* (key, value) pairs sorted by key: the value, or MB_BAD - 1 when the key is absent (0xFFFFFFFF values are MB_BAD) */
#define CJK_NONE 0xFFFFFFFEu
static uint32_t cjk_find(const uint32_t (*t)[2], int n, uint32_t key) {
    bool f;
    uint32_t v = pairs_find(t, n, key, &f);
    return f ? v : CJK_NONE;
}
static int bisec16(uint32_t w, const uint16_t *t, int n) { /* a sorted list of single values: the index, or -1 */
    int l = 0, r = n - 1;
    while (l <= r) { int p = (l + r) >> 1; if (w < t[p]) r = p - 1; else if (w > t[p]) l = p + 1; else return p; }
    return -1;
}
static int bisec_range(uint32_t w, const uint16_t *t, int n) { /* n ranges (low, high): the index, or -1 */
    int l = 0, r = n - 1;
    while (l <= r) { int p = (l + r) >> 1; if (w < t[2 * p]) r = p - 1; else if (w > t[2 * p + 1]) l = p + 1; else return p; }
    return -1;
}

static void dec_euctw(int e, const unsigned char *s, size_t n, Cps *o) {
    const MbCns *x = cns_of(e);
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i++];
        if (c < 0x80) { cps_push(o, c); continue; }
        if (((c >= 0xA1 && c <= 0xA6) || (c >= 0xC2 && c <= 0xFD)) && c != 0xC3 && i < n) {
            unsigned c2 = s[i++];
            uint32_t w = 0;
            if (c2 >= 0xA1 && c2 <= 0xFE) {
                unsigned k = (c - 0xA1) * 94 + (c2 - 0xA1);
                if ((int)k < x->nplane[0]) w = x->plane[0][k];
            }
            cps_push(o, w ? w : MB_BAD);
            continue;
        }
        if (c == 0x8E && i < n) {
            unsigned c2 = s[i++];
            if ((c2 == 0xA1 || c2 == 0xA2 || c2 == 0xAE) && i < n) {
                unsigned plane = c2 - 0xA1, c3 = s[i++];
                if (c3 >= 0xA1 && ((plane == 0 && ((c3 >= 0xA1 && c3 <= 0xA6) || (c3 >= 0xC2 && c3 <= 0xFD)) && c3 != 0xC3) || (plane == 1 && c3 <= 0xF2) || (plane == 13 && c3 <= 0xE7)) && i < n) {
                    unsigned c4 = s[i++];
                    if (c4 > 0xA0 && c4 < 0xFF) {
                        unsigned k = (c3 - 0xA1) * 94 + c4 - 0xA1;
                        int t = plane == 0 ? 0 : plane == 1 ? 1 : 2;
                        uint32_t w = (int)k < x->nplane[t] ? x->plane[t][k] : 0;
                        cps_push(o, w ? w : MB_BAD);
                        continue;
                    }
                }
            }
        }
        cps_push(o, MB_BAD);
    }
}

/* GB18030 (v 0) and GB18030-2022 (v 1): one-, two- and four-byte codes; ti is CP936's table */
static uint32_t gb_two(const MbGb *x, int v, int ti, unsigned code) {
    uint32_t w = cjk_find(x->dec2[v], x->ndec2[v], code);
    return w != CJK_NONE ? w : db_lookup(&mb_tables[ti], code);
}
static void dec_gb(int e, int v, int ti, const unsigned char *s, size_t n, Cps *o) {
    const MbGb *x = gb_of(e);
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i++];
        if (c < 0x80) { cps_push(o, c); continue; }
        if (c == 0x80 || c == 0xFF) { cps_push(o, MB_BAD); continue; }
        if (i == n) { cps_push(o, MB_BAD); break; }
        unsigned c2 = s[i++];
        if (((c >= 0x81 && c <= 0x84) || (c >= 0x90 && c <= 0xE3)) && c2 >= 0x30 && c2 <= 0x39) {
            if (i >= n) { cps_push(o, MB_BAD); break; }
            unsigned c3 = s[i++];
            if (!(c3 >= 0x81 && c3 <= 0xFE && i < n)) { cps_push(o, MB_BAD); continue; }
            unsigned c4 = s[i++];
            if (!(c4 >= 0x30 && c4 <= 0x39)) { cps_push(o, MB_BAD); continue; }
            if (c >= 0x90) {
                uint32_t w = ((((c - 0x90) * 10 + (c2 - 0x30)) * 126 + (c3 - 0x81))) * 10 + (c4 - 0x30) + 0x10000;
                cps_push(o, w > 0x10FFFF ? MB_BAD : w);
                continue;
            }
            uint32_t lin = (((c - 0x81) * 10 + (c2 - 0x30)) * 126 + (c3 - 0x81)) * 10 + (c4 - 0x30);
            if (lin > 39419) { cps_push(o, MB_BAD); continue; }
            uint32_t w = cjk_find(x->dec4[v], x->ndec4[v], lin);
            if (w == CJK_NONE) {
                int r = bisec_range(lin, x->lin, x->nlin);
                w = r < 0 ? MB_BAD : lin + x->ofs[r];
            }
            cps_push(o, w);
            continue;
        }
        if (c2 >= 0x40 && c2 != 0x7F && c2 != 0xFF) cps_push(o, gb_two(x, v, ti, c << 8 | c2));
        else cps_push(o, MB_BAD);
    }
}

/* JIS X 0213: the code point at an index, or 0 */
static uint32_t jx_at(const MbJx *x, unsigned idx) {
    uint32_t w = (int)idx < x->nucs ? x->ucs[idx] : 0;
    if (!w) { int k = bisec16(idx, x->u5_key, x->nu5); if (k >= 0) w = x->u5_cp[k] + 0x20000u; }
    return w;
}
/* a combining pair (key: the plane 1 code, or the index with b): true and both code points pushed */
static bool jx_pair(const MbJx *x, unsigned key, bool b, Cps *o) {
    int k = bisec16(key, b ? x->u2_key_b : x->u2_key, x->nu2);
    if (k < 0) return false;
    cps_push(o, x->u2_tbl[2 * k]);
    cps_push(o, x->u2_tbl[2 * k + 1]);
    return true;
}
/* plane 1, row and column 0x21-0x7E */
static void jx_plane1(const MbJx *x, unsigned c, unsigned c2, Cps *o) {
    unsigned w1 = c << 8 | c2;
    if (((w1 >= 0x2477 && w1 <= 0x247B) || (w1 >= 0x2577 && w1 <= 0x257E) || w1 == 0x2678 || w1 == 0x2B44 || (w1 >= 0x2B48 && w1 <= 0x2B4F) || (w1 >= 0x2B65 && w1 <= 0x2B66)) && jx_pair(x, w1, false, o)) return;
    uint32_t w = jx_at(x, (c - 0x21) * 94 + c2 - 0x21);
    cps_push(o, w ? w : MB_BAD);
}
/* plane 2, row and column 0-based */
static void jx_plane2(const MbJx *x, unsigned s1, unsigned s2, Cps *o) {
    if (((s1 <= 4 && s1 != 1) || s1 == 7 || (s1 >= 11 && s1 <= 14) || (s1 >= 77 && s1 < 94)) && s2 < 94) {
        int k = 0;
        while (k < x->np2 && x->p2row[k] != s1) k++;
        uint32_t w = jx_at(x, (unsigned)(94 + k) * 94 + s2);
        cps_push(o, w ? w : MB_BAD);
    } else cps_push(o, MB_BAD);
}

static void dec_eucjp2004(int e, const unsigned char *s, size_t n, Cps *o) {
    const MbJx *x = jx_of(e);
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i++];
        if (c <= 0x7F) { cps_push(o, c); continue; }
        if (c >= 0xA1 && c <= 0xFE) {
            if (i == n) { cps_push(o, MB_BAD); break; }
            unsigned c2 = s[i++];
            if (c2 <= 0xA0 || c2 == 0xFF) { cps_push(o, MB_BAD); continue; }
            jx_plane1(x, c - 0x80, c2 - 0x80, o);
            continue;
        }
        if (c == 0x8E && i < n) {
            unsigned c2 = s[i++];
            cps_push(o, c2 >= 0xA1 && c2 <= 0xDF ? 0xFEC0 + c2 : MB_BAD);
            continue;
        }
        if (c == 0x8F && i < n) {
            unsigned c2 = s[i++];
            if ((c2 == 0xA1 || (c2 >= 0xA3 && c2 <= 0xA5) || c2 == 0xA8 || (c2 >= 0xAC && c2 <= 0xAF) || (c2 >= 0xEE && c2 <= 0xFE)) && i < n) {
                unsigned c3 = s[i++];
                if (c3 < 0xA1 || c3 == 0xFF) { cps_push(o, MB_BAD); continue; }
                jx_plane2(x, c2 - 0xA1, c3 - 0xA1, o);
                continue;
            }
        }
        cps_push(o, MB_BAD);
    }
}

static void dec_sjis2004(int e, const unsigned char *s, size_t n, Cps *o) {
    const MbJx *x = jx_of(e);
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i++];
        if (c <= 0x7F) { cps_push(o, c == 0x5C ? 0xA5 : c == 0x7E ? 0x203E : c); continue; }
        if (c >= 0xA1 && c <= 0xDF) { cps_push(o, 0xFEC0 + c); continue; }
        if (i == n) { cps_push(o, MB_BAD); break; }
        unsigned c2 = s[i++];
        /* libmbfl's index: lead rows of 188, trail 0x40-0x7E and 0x80-0xFC */
        uint32_t t1 = c >= 0x81 && c <= 0x9F ? (c - 0x81) * 188 : c >= 0xE0 && c <= 0xFC ? (c - 0xC1) * 188 : 0xFFFF;
        uint32_t t2 = c2 >= 0x40 && c2 <= 0x7E ? c2 - 0x40 : c2 >= 0x80 && c2 <= 0xFC ? c2 - 0x41 : 0xFFFF;
        uint32_t w1 = t1 + t2;
        if (w1 >= 0x170 && w1 <= 0x3F1 && jx_pair(x, w1, true, o)) continue;
        uint32_t w = w1 < 0xFFFF ? jx_at(x, w1) : 0;
        if (w) { cps_push(o, w); continue; }
        if (c == 0x80 || c == 0xA0 || c >= 0xFD) i--;
        cps_push(o, MB_BAD);
    }
}

/* ISO-2022-JP-2004: ESC ( B ASCII, ESC $ B JIS X 0208, ESC $ ( Q and ESC $ ( P the planes of JIS X 0213 */
static void dec_2022jp2004(int e, const unsigned char *s, size_t n, Cps *o) {
    const MbJx *x = jx_of(e);
    int jt = euc_jp_table();
    int state = 0; /* 0 ASCII, 1 JIS X 0208, 2 plane 1, 3 plane 2 */
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i++];
        if (c > 0x7F) { cps_push(o, MB_BAD); continue; }
        if (c == 0x1B) {
            if (n - i < 2) { cps_push(o, MB_BAD); break; }
            unsigned c2 = s[i++], c3 = s[i++];
            if (c2 == '$') {
                if (c3 == 'B') state = 1;
                else if (c3 == '(') {
                    if (i == n) { cps_push(o, MB_BAD); break; }
                    unsigned c4 = s[i++];
                    if (c4 == 'Q') state = 2; else if (c4 == 'P') state = 3; else cps_push(o, MB_BAD);
                } else cps_push(o, MB_BAD);
            } else if (c2 == '(') {
                if (c3 == 'B') state = 0; else cps_push(o, MB_BAD);
            } else { i--; cps_push(o, MB_BAD); }
            continue;
        }
        if (state >= 1 && c > 0x20 && c < 0x7F) {
            if (i == n) { cps_push(o, MB_BAD); break; }
            unsigned c2 = s[i++];
            if (c2 < 0x21 || c2 > 0x7E) { cps_push(o, MB_BAD); continue; }
            if (state == 2) jx_plane1(x, c, c2, o);
            else if (state == 3) jx_plane2(x, c - 0x21, c2 - 0x21, o);
            else cps_push(o, db_lookup(&mb_tables[jt], (c | 0x80) << 8 | (c2 | 0x80)));
            continue;
        }
        cps_push(o, c);
    }
}

static void dec_jv(int v, int ti, const unsigned char *s, size_t n, Cps *o, bool *strict);
static void mb_decode(int e, const unsigned char *s, size_t n, Cps *o) {
    MbKind k = mb_kinds[e];
    switch (k.kind) {
    case K_UTF8: dec_utf8(s, n, o, mob_of(e)); break;
    case K_ASCII: case K_7BIT: for (size_t i = 0; i < n; i++) cps_push(o, s[i] < 0x80 ? s[i] : MB_BAD); break;
    case K_8BIT: case K_BASE64: case K_UUENCODE: case K_QPRINT: for (size_t i = 0; i < n; i++) cps_push(o, s[i]); break;
    case K_UCS4: dec_utf32(s, n, o, 2, true); break;
    case K_UCS4BE: dec_utf32(s, n, o, 0, true); break;
    case K_UCS4LE: dec_utf32(s, n, o, 1, true); break;
    case K_UTF32: dec_utf32(s, n, o, 2, false); break;
    case K_UTF32BE: dec_utf32(s, n, o, 0, false); break;
    case K_UTF32LE: dec_utf32(s, n, o, 1, false); break;
    case K_UCS2: dec_utf16(s, n, o, 2, true); break;
    case K_UCS2BE: dec_utf16(s, n, o, 0, true); break;
    case K_UCS2LE: dec_utf16(s, n, o, 1, true); break;
    case K_UTF16: dec_utf16(s, n, o, 2, false); break;
    case K_UTF16BE: dec_utf16(s, n, o, 0, false); break;
    case K_UTF16LE: dec_utf16(s, n, o, 1, false); break;
    case K_UTF7: dec_utf7(s, n, o, false); break;
    case K_UTF7IMAP: dec_utf7(s, n, o, true); break;
    case K_HTML: dec_html(s, n, o); break;
    case K_SB: { const uint16_t *t = mb_tables[k.tab].sb; for (size_t i = 0; i < n; i++) cps_push(o, t[s[i]] == 0xFFFF ? MB_BAD : t[s[i]]); break; }
    case K_DB: dec_db(k.tab, k.flags, s, n, o, mob_of(e)); break;
    case K_JIS: case K_2022JP: dec_jis(k.tab, k.kind == K_JIS ? k.flags : 0, s, n, o); break;
    case K_2022KR: dec_2022kr(k.tab, s, n, o); break;
    case K_JV: dec_jv(k.flags, k.tab, s, n, o, NULL); break;
    case K_HZ: dec_hz(k.tab, s, n, o); break;
    case K_GB18030: dec_gb(e, k.flags, k.tab, s, n, o); break;
    case K_EUCTW: dec_euctw(e, s, n, o); break;
    case K_EUCJP2004: dec_eucjp2004(e, s, n, o); break;
    case K_SJIS2004: dec_sjis2004(e, s, n, o); break;
    case K_2022JP2004: dec_2022jp2004(e, s, n, o); break;
    }
}

/* ---------------------------------------------------------------- encoding */

typedef struct { int mode; uint32_t subst; size_t errors; } ErrMode;
static void mb_encode_cps(int e, const uint32_t *cp, size_t n, Buf *b, ErrMode *em);

static void put_hex(Buf *b, uint32_t v) { char t[16]; snprintf(t, sizeof t, "%X", v); buf_put(b, t, strlen(t)); }

/* the substitute of a code point the encoding lacks (or MB_BAD), as PHP's mb_illegal_output() */
static size_t enc_marker(uint32_t cp, const ErrMode *em, uint32_t *marker) {
    size_t m = 0;
    if (em->mode == 0) return 0;
    if (cp == MB_BAD || em->mode == 1) marker[m++] = em->subst;
    else {
        char t[16];
        if (em->mode == 2) { marker[m++] = 'U'; marker[m++] = '+'; }
        else { marker[m++] = '&'; marker[m++] = '#'; marker[m++] = 'x'; }
        snprintf(t, sizeof t, "%X", cp);
        for (char *p = t; *p; p++) marker[m++] = (uint32_t)*p;
        if (em->mode == 3) marker[m++] = ';';
    }
    return m;
}
static void enc_error(int e, uint32_t cp, Buf *b, ErrMode *em) {
    em->errors++;
    if (em->mode == 0) return;
    uint32_t marker[16];
    size_t m = enc_marker(cp, em, marker);
    ErrMode sub = *em;
    if (em->mode == 1 && em->subst != '?') sub.subst = '?'; else sub.mode = 0;
    mb_encode_cps(e, marker, m, b, &sub);
}

static void put_u16(Buf *b, uint32_t w, bool le) { unsigned char t[2] = {(unsigned char)(le ? w : w >> 8), (unsigned char)(le ? w >> 8 : w)}; buf_put(b, t, 2); }
static void put_u32(Buf *b, uint32_t w, bool le) {
    unsigned char t[4];
    for (int k = 0; k < 4; k++) t[le ? k : 3 - k] = (unsigned char)(w >> (8 * k));
    buf_put(b, t, 4);
}
static void put_utf8(Buf *b, uint32_t cp) {
    unsigned char t[4]; int n;
    if (cp < 0x80) { t[0] = (unsigned char)cp; n = 1; }
    else if (cp < 0x800) { t[0] = (unsigned char)(0xC0 | cp >> 6); t[1] = (unsigned char)(0x80 | (cp & 63)); n = 2; }
    else if (cp < 0x10000) { t[0] = (unsigned char)(0xE0 | cp >> 12); t[1] = (unsigned char)(0x80 | (cp >> 6 & 63)); t[2] = (unsigned char)(0x80 | (cp & 63)); n = 3; }
    else { t[0] = (unsigned char)(0xF0 | cp >> 18); t[1] = (unsigned char)(0x80 | (cp >> 12 & 63)); t[2] = (unsigned char)(0x80 | (cp >> 6 & 63)); t[3] = (unsigned char)(0x80 | (cp & 63)); n = 4; }
    buf_put(b, t, (size_t)n);
}
static void put_code(Buf *b, uint32_t code) {
    if (code > 0xFFFF) buf_c(b, (int)(code >> 16));
    if (code > 0xFF) buf_c(b, (int)(code >> 8 & 0xFF));
    buf_c(b, (int)(code & 0xFF));
}

static const char b64c[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";

/* UTF-7 writes only RFC 2152's set D (and space, tab, CR, LF, NUL) directly; base64 is closed with '-' before a
   character that could be read as part of it, and always at the end. UTF7-IMAP writes 0x20-0x7E directly ('&' as
   "&-") and always closes with '-'. Substitutes go through the same state. */
typedef struct { Buf *b; bool imap, in; uint32_t bits; int nb; } U7Enc;
static void u7_put(U7Enc *st, uint32_t c) {
    Buf *b = st->b;
    bool direct = st->imap ? (c >= 0x20 && c <= 0x7E)
        : (c < 0x80 && (isalnum((int)c) || (c && strchr("'(),-./:? \t\r\n", (int)c)) || c == 0));
    if (direct) {
        if (st->in) {
            if (st->nb) { int v = (int)(st->bits << (6 - st->nb) & 63); buf_c(b, v == 63 && st->imap ? ',' : b64c[v]); }
            st->nb = 0; st->bits = 0;
            if (st->imap || isalnum((int)c) || c == '/' || c == '-' || c == 0) buf_c(b, '-');
            st->in = false;
        }
        buf_c(b, (int)c);
        if (st->imap && c == '&') buf_c(b, '-');
        return;
    }
    if (!st->in) { buf_c(b, st->imap ? '&' : '+'); st->in = true; }
    uint32_t units[2]; int nu = 0;
    if (c >= 0x10000) { units[nu++] = 0xD800 + ((c - 0x10000) >> 10); units[nu++] = 0xDC00 + ((c - 0x10000) & 0x3FF); }
    else units[nu++] = c;
    for (int u = 0; u < nu; u++) {
        st->bits = st->bits << 16 | units[u];
        st->nb += 16;
        while (st->nb >= 6) { st->nb -= 6; int v = (int)(st->bits >> st->nb & 63); buf_c(b, v == 63 && st->imap ? ',' : b64c[v]); }
        st->bits &= (1u << st->nb) - 1;
    }
}
static void enc_utf7(int e, const uint32_t *cp, size_t n, Buf *b, ErrMode *em, bool imap) {
    (void)e;
    U7Enc st = {b, imap, false, 0, 0};
    for (size_t i = 0; i < n; i++) {
        uint32_t c = cp[i];
        if (c == MB_BAD || c > 0x10FFFF) { /* as PHP, a surrogate code point is written as it is */
            em->errors++;
            uint32_t marker[16];
            size_t m = enc_marker(c, em, marker);
            for (size_t k = 0; k < m; k++) u7_put(&st, marker[k]);
            continue;
        }
        u7_put(&st, c);
    }
    if (st.in) {
        if (st.nb) { int v = (int)(st.bits << (6 - st.nb) & 63); buf_c(b, v == 63 && imap ? ',' : b64c[v]); }
        buf_c(b, '-');
    }
}

static void enc_jis(int e, int ti, int flags, bool is_jis, const uint32_t *cp, size_t n, Buf *b, ErrMode *em) {
    int mode = 0; /* 0 ASCII, 1 Roman, 2 0208, 3 kana, 4 0212 */
    for (size_t i = 0; i < n; i++) {
        uint32_t c = cp[i];
        int want; uint32_t code = 0;
        if (c < 0x80) want = 0;
        else if (c == 0xA5 || c == 0x203E) { want = 1; code = c == 0xA5 ? 0x5C : 0x7E; }
        else if (c >= 0xFF61 && c <= 0xFF9F && is_jis && (flags & F_JIS_KANA)) { want = 3; code = c - 0xFF61 + 0x21; }
        else {
            uint32_t k = c == MB_BAD ? MB_BAD : enc_lookup(ti, c);
            if (k != MB_BAD && k >= 0xA1A1 && k <= 0xFEFE) { want = 2; code = k & 0x7F7F; }
            else if (k != MB_BAD && (k >> 16) == 0x8F && is_jis && (flags & F_JIS_0212)) { want = 4; code = k & 0x7F7F; }
            else {
                if (mode != 0 && c != MB_BAD && em->mode != 0) { buf_put(b, "\x1B(B", 3); mode = 0; }
                enc_error(e, c, b, em);
                continue;
            }
        }
        if (want != mode) {
            static const char *esc[] = {"\x1B(B", "\x1B(J", "\x1B$B", "\x1B(I", "\x1B$(D"};
            buf_put(b, esc[want], strlen(esc[want]));
            mode = want;
        }
        if (want == 2 || want == 4) { buf_c(b, (int)(code >> 8)); buf_c(b, (int)(code & 0xFF)); }
        else buf_c(b, (int)(want == 0 ? c : code));
    }
    if (mode != 0) buf_put(b, "\x1B(B", 3);
}

/* ---------------------------------------------------------------- the ISO-2022-JP family
 * ISO-2022-JP, JIS, ISO-2022-JP-MS, CP50220/1/2 and ISO-2022-JP-KDDI share a state machine; their character sets come
 * from a base EUC table with the differences generated into mbdata.h (mb_jv). Sets: 0 ASCII, 1 JIS X 0201 Roman,
 * 2 JIS X 0201 kana, 3 JIS X 0208, 4 JIS X 0212, 5 user-defined (ESC $ ( ?); the encoder also has 6, kana between SO
 * and SI (CP50222). */
enum { JV_2022JP, JV_JIS, JV_MS, JV_50220, JV_50221, JV_50222, JV_KDDI };


static int euc_jp_ti = -2;
static int euc_jp_table(void) { if (euc_jp_ti == -2) euc_jp_ti = table_index("EUC-JP"); return euc_jp_ti; }

static uint32_t jv_dec(int v, int ti, int set, unsigned l, unsigned t) {
    const MbJisVariant *jv = &mb_jv[v];
    bool f;
    uint32_t r = pairs_find(jv->dec, jv->ndec, (uint32_t)set << 16 | l << 8 | t, &f);
    if (f) return r;
    if (t < 0x21 || t > 0x7E) return MB_BAD;
    if (set == 3) {
        if (l <= 0x7E) return db_lookup(&mb_tables[ti], (l | 0x80) << 8 | (t | 0x80));
        return jv->kind == 3 && l <= 0x92 ? 0xE000 + (l - 0x7F) * 94 + t - 0x21 : MB_BAD;
    }
    if (set == 4) return jv->kind != 2 ? db_lookup(&mb_tables[euc_jp_table()], 0x8F0000u | (l | 0x80) << 8 | (t | 0x80)) : MB_BAD;
    return v == JV_MS && l <= 0x34 ? 0xE000 + (l - 0x21) * 94 + t - 0x21 : MB_BAD;
}

/* the set << 16 | code of a code point, or MB_BAD */
static uint32_t jv_enc(int v, int ti, uint32_t cp) {
    const MbJisVariant *jv = &mb_jv[v];
    bool f;
    uint32_t r = pairs_find(jv->enc, jv->nenc, cp, &f);
    if (f) return r;
    if (cp < 0x80) return cp;
    if (cp >= 0xE000 && cp < 0xE758 && (v == JV_MS || jv->kind == 3)) {
        uint32_t k = cp - 0xE000;
        return v == JV_MS ? 5u << 16 | (k / 94 + 0x21) << 8 | (k % 94 + 0x21) : 3u << 16 | (k / 94 + 0x7F) << 8 | (k % 94 + 0x21);
    }
    if (cp > 0xFFFF) return MB_BAD;
    uint32_t k = enc_lookup(ti, cp);
    if (k == MB_BAD) return MB_BAD;
    if (k <= 0xFFFF && (k >> 8) >= 0xA1 && (k & 0xFF) >= 0xA1) return 3u << 16 | (k & 0x7F7F);
    if ((k >> 16) == 0x8F && jv->kind == 1) return 4u << 16 | (k & 0x7F7F);
    return MB_BAD;
}

/* decoding; *strict (if given): mb_check_encoding()'s verdict for ISO-2022-JP and JIS, which also want the escapes
   that variant has, SO / SI in their places and ASCII at the end */
static void dec_jv(int v, int ti, const unsigned char *s, size_t n, Cps *o, bool *strict) {
    const MbMobile *mob = v == JV_KDDI ? mob_of(mb_find("ISO-2022-JP-KDDI", 16)) : NULL;
    bool famb = v == JV_MS || v == JV_KDDI;   /* consumes a bad escape whole; ESC ( J is ASCII; no SO / SI */
    bool ok = true;
    int set = 0;                              /* 0 ASCII, 1 Roman, 2 kana, 3 0208, 4 0212, 5 user, 7 ESC ( H */
    bool so = false;
    size_t i = 0;
    while (i < n) {
        unsigned c = s[i];
        if (c == 0x1B) {
            if (so) ok = false;
            if (i + 1 >= n) { cps_push(o, MB_BAD); ok = false; break; }
            unsigned c1 = s[i + 1];
            int ns = -1, len = 0;
            if (c1 == '(') {
                if (i + 2 >= n) { cps_push(o, MB_BAD); ok = false; break; }
                unsigned c2 = s[i + 2];
                len = 3;
                if (c2 == 'B') ns = 0;
                else if (c2 == 'J') ns = famb ? 0 : 1;
                else if (c2 == 'I') ns = 2;
                else if (c2 == 'H' && !famb) ns = 7;
            } else if (c1 == '$') {
                if (i + 2 >= n) { cps_push(o, MB_BAD); ok = false; break; }
                unsigned c2 = s[i + 2];
                len = 3;
                if (c2 == '@' || c2 == 'B') ns = 3;
                else if (c2 == '(') {
                    if (i + 3 >= n) { cps_push(o, MB_BAD); ok = false; break; }
                    unsigned c3 = s[i + 3];
                    len = 4;
                    if (c3 == '@' || c3 == 'B') ns = 3;
                    else if (c3 == 'D' && !famb) ns = 4;
                    else if (c3 == '?' && v == JV_MS) ns = 5;
                }
            } else len = 2;
            if (ns < 0) {
                cps_push(o, MB_BAD);
                ok = false;
                if (famb) { i += (size_t)len; continue; }
                /* the bytes after ESC that were read are ASCII, the one that did not fit is read again */
                for (int k = 1; k < len - 1; k++) cps_push(o, s[i + k]);
                i += (size_t)len - 1;
                continue;
            }
            if (v == JV_2022JP && (ns == 2 || ns == 4 || ns == 7 || (len == 4 && ns == 3))) ok = false;
            set = ns;
            so = false;
            i += (size_t)len;
            continue;
        }
        if (!famb && (c == 0x0E || c == 0x0F)) {
            if (v == JV_2022JP || (c == 0x0E ? so || set != 0 : !so)) ok = false;
            so = c == 0x0E;
            set = c == 0x0E ? 2 : 0;
            i++;
            continue;
        }
        if (c >= 0xA1 && c <= 0xDF) {
            cps_push(o, 0xFF61 + c - 0xA1);
            if (v == JV_2022JP) ok = false;
            i++;
            continue;
        }
        bool two = (set == 3 || set == 4 || set == 5) && c >= 0x21
            && (c <= 0x7E || (famb && c == 0x7F && set != 4) || (mb_jv[v].kind == 3 && set != 5 && c >= 0x7F && c <= 0x97));
        if (c >= 0x80 && !two) { cps_push(o, MB_BAD); ok = false; i++; continue; }
        if (two) {
            if (i + 1 >= n) { cps_push(o, MB_BAD); ok = false; break; }
            if (mob && mob_dec(mob, (uint32_t)set << 16 | c << 8 | s[i + 1], o)) { i += 2; continue; }
            uint32_t cp = jv_dec(v, ti, set, c, s[i + 1]);
            if (cp == MB_BAD) ok = false;
            cps_push(o, cp);
            i += 2;
            continue;
        }
        if (set == 1) cps_push(o, c == 0x5C ? 0xA5 : c == 0x7E ? 0x203E : c);
        else if (set == 2 && c >= 0x21 && c <= 0x5F) cps_push(o, 0xFF61 + c - 0x21);
        else cps_push(o, c);
        i++;
    }
    if (set != 0 && set != 7) ok = false;
    if (strict) *strict = ok;
}

typedef struct { int e, v, ti, mode; Buf *b; ErrMode *em; } JvEnc;
static const char *const jv_esc[] = {"\x1B(B", "\x1B(J", "\x1B(I", "\x1B$B", "\x1B$(D", "\x1B$(?"};

/* set while mb_strcut re-encodes JIS: PHP's encoder there writes half-width kana as two bytes 0x00, code
   in the JIS X 0208 mode */
static bool jv_cut_kana;
static void jv_out(JvEnc *st, uint32_t r) {
    int set = (int)(r >> 16);
    if (set == 2 && st->v == JV_50222) set = 6;
    if (set == 2 && st->v == JV_JIS && jv_cut_kana) {
        if (st->mode != 3) { buf_put(st->b, jv_esc[3], 3); st->mode = 3; }
        buf_c(st->b, 0); buf_c(st->b, (int)(r & 0xFF));
        return;
    }
    if (set != st->mode) {
        if (st->mode == 6) buf_c(st->b, 0x0F);
        if (set == 6) buf_c(st->b, 0x0E);
        else if (set != 0 || st->mode != 6) buf_put(st->b, jv_esc[set], strlen(jv_esc[set]));
        st->mode = set;
    }
    if (r & 0xFF00) buf_c(st->b, (int)(r >> 8 & 0xFF));
    buf_c(st->b, (int)(r & 0xFF));
}

static size_t enc_marker(uint32_t cp, const ErrMode *em, uint32_t *marker);
static void jv_put(JvEnc *st, uint32_t cp);
static void jv_error(JvEnc *st, uint32_t cp) {
    st->em->errors++;
    uint32_t marker[16];
    size_t m = enc_marker(cp, st->em, marker);
    ErrMode *saved = st->em, sub = *saved;
    if (saved->mode == 1 && saved->subst != '?') sub.subst = '?'; else sub.mode = 0;
    st->em = &sub;
    for (size_t k = 0; k < m; k++) jv_put(st, marker[k]);
    st->em = saved;
}
static void jv_put(JvEnc *st, uint32_t cp) {
    uint32_t r = cp == MB_BAD ? MB_BAD : jv_enc(st->v, st->ti, cp);
    if (r == MB_BAD) { jv_error(st, cp); return; }
    jv_out(st, r);
}

static void enc_jv(int e, int v, int ti, const uint32_t *cp, size_t n, Buf *b, ErrMode *em) {
    JvEnc st = {e, v, ti, 0, b, em};
    const MbMobile *mob = mob_of(e);
    for (size_t i = 0; i < n; i++) {
        uint32_t c = cp[i];
        if (mob && c != MB_BAD) {
            uint32_t r = mob_enc(mob, cp, n, &i, true);
            if (r != MOB_NONE) { if (r == MB_BAD) jv_error(&st, c); else jv_out(&st, r); continue; }
        }
        if (v == JV_50220 && c >= 0xFF61 && c <= 0xFF9F) { /* half-width kana as full-width, with the voiced marks that follow */
            uint32_t r = jv_enc(v, ti, c);
            if (i + 1 < n && (cp[i + 1] == 0xFF9E || cp[i + 1] == 0xFF9F)) {
                bool d = cp[i + 1] == 0xFF9E;
                if (d && c == 0xFF73) { r = 3u << 16 | 0x2574; i++; }
                else if ((d && c >= 0xFF76 && c <= 0xFF84) || (c >= 0xFF8A && c <= 0xFF8E)) { r += d ? 1 : 2; i++; }
            }
            jv_out(&st, r);
            continue;
        }
        jv_put(&st, c);
    }
    if (st.mode == 6) buf_c(b, 0x0F);
    else if (st.mode != 0) buf_put(b, "\x1B(B", 3);
}

/* SJIS-Mobile#*: as PHP, the substitute of an invalid code point is encoded by a nested call that does not end the
   text, so a keycap digit it ends with waits in the shared state: the next substitute starts with it, or it is lost */
typedef struct { int e, ti; const MbMobile *mob; Buf *b; uint32_t pend; } MobSt;
static void mob_sjis_put(MobSt *st, const uint32_t *a, size_t n, ErrMode *em, bool end) {
    uint32_t tmp[24];
    const uint32_t *t = a;
    if (!end && st->pend && n < 23) { tmp[0] = st->pend; memcpy(tmp + 1, a, n * sizeof(uint32_t)); t = tmp; n++; st->pend = 0; }
    for (size_t i = 0; i < n; i++) {
        uint32_t c = t[i];
        if (!end && i + 1 == n && c != MB_BAD) {
            bool first = false;
            for (int k = 0; k < st->mob->npair; k++) if (st->mob->pair[k][0] == c) first = true;
            if (first) { st->pend = c; break; }
        }
        uint32_t r = c == MB_BAD ? MB_BAD : mob_enc(st->mob, t, n, &i, false);
        if (r == MOB_NONE) r = enc_lookup(st->ti, c);
        if (r != MB_BAD) { put_code(st->b, r); continue; }
        em->errors++;
        uint32_t marker[16];
        size_t m = enc_marker(c, em, marker);
        ErrMode sub = *em;
        if (em->mode == 1 && em->subst != '?') sub.subst = '?'; else sub.mode = 0;
        if (m) mob_sjis_put(st, marker, m, &sub, false);
    }
}

/* the stateful encoders whose substitutes go through their own state (HZ, ISO-2022-KR) */
typedef struct StEnc { int e, ti, mode; Buf *b; ErrMode *em; void (*put)(struct StEnc *, uint32_t); } StEnc;
static void st_error(StEnc *st, uint32_t cp) {
    st->em->errors++;
    uint32_t marker[16];
    size_t m = enc_marker(cp, st->em, marker);
    ErrMode *saved = st->em, sub = *saved;
    if (saved->mode == 1 && saved->subst != '?') sub.subst = '?'; else sub.mode = 0;
    st->em = &sub;
    for (size_t k = 0; k < m; k++) st->put(st, marker[k]);
    st->em = saved;
}
static uint32_t st_gl_code(StEnc *st, uint32_t cp) { /* the two GL bytes of a 94x94 character, or MB_BAD */
    uint32_t k = cp == MB_BAD ? MB_BAD : enc_lookup(st->ti, cp);
    return k != MB_BAD && k <= 0xFFFF && (k >> 8) >= 0xA1 && (k & 0xFF) >= 0xA1 ? k & 0x7F7F : MB_BAD;
}
static void hz_put(StEnc *st, uint32_t cp) {
    if (cp < 0x80) {
        if (st->mode) { buf_put(st->b, "~}", 2); st->mode = 0; }
        if (cp == '~') buf_put(st->b, "~~", 2); else buf_c(st->b, (int)cp);
        return;
    }
    uint32_t k = cp == 0x2016 ? MB_BAD : st_gl_code(st, cp);
    if (k == MB_BAD) { st_error(st, cp); return; }
    if (!st->mode) { buf_put(st->b, "~{", 2); st->mode = 1; }
    buf_c(st->b, (int)(k >> 8)); buf_c(st->b, (int)(k & 0xFF));
}
static void kr_put(StEnc *st, uint32_t cp) {
    if (cp < 0x80) {
        if (st->mode) { buf_c(st->b, 0x0F); st->mode = 0; }
        buf_c(st->b, (int)cp);
        return;
    }
    uint32_t k = st_gl_code(st, cp);
    if (k == MB_BAD && cp >= 0x2121 && cp <= 0x8080) k = cp; /* as PHP: an unmapped code point there goes out as is */
    if (k == MB_BAD) { st_error(st, cp); return; }
    if (!st->mode) { buf_c(st->b, 0x0E); st->mode = 1; }
    buf_c(st->b, (int)(k >> 8)); buf_c(st->b, (int)(k & 0xFF));
}

/* ---------------------------------------------------------------- EUC-TW, GB18030, JIS X 0213: encoding */

/* the inverse of a decoding table, lowest code first: built on first use */
typedef struct { RevE *r; int n; } CjkRev;
static CjkRev cns_rev, jx_rev;
static uint32_t rev_find(const CjkRev *v, uint32_t cp) {
    int lo = 0, hi = v->n - 1;
    while (lo <= hi) { int m = (lo + hi) / 2; if (v->r[m].cp < cp) lo = m + 1; else hi = m - 1; }
    return lo < v->n && v->r[lo].cp == cp ? v->r[lo].code : MB_BAD;
}
static void rev_add(RevE **r, int *n, int *cap, uint32_t cp, uint32_t code) {
    if (*n == *cap) { *cap = *cap ? *cap * 2 : 4096; *r = realloc(*r, sizeof(RevE) * (size_t)*cap); }
    (*r)[*n].cp = cp; (*r)[(*n)++].code = code;
}

/* EUC-TW: plane << 16 | row << 8 | column, or a byte < 0x80; MB_BAD none */
static uint32_t cns_code(const MbCns *x, uint32_t cp) {
    uint32_t o = cjk_find(x->enc, x->nenc, cp);
    if (o != CJK_NONE) return o;
    if (cp < 0x80) return cp;
    if (!cns_rev.r) {
        static const int planes[3] = {1, 2, 14};
        int n = 0, cap = 0;
        RevE *r = NULL;
        for (int t = 0; t < 3; t++)
            for (int k = 0; k < x->nplane[t]; k++)
                if (x->plane[t][k]) rev_add(&r, &n, &cap, x->plane[t][k], (uint32_t)planes[t] << 16 | (uint32_t)(k / 94 + 0x21) << 8 | (uint32_t)(k % 94 + 0x21));
        qsort(r, (size_t)n, sizeof(RevE), rev_cmp);
        cns_rev.n = n;
        cns_rev.r = r;
    }
    return rev_find(&cns_rev, cp);
}

/* JIS X 0213: libmbfl's code of cp[*i] (a combining pair takes cp[*i + 1] too), MB_BAD none */
static uint32_t jx_code(const MbJx *x, const uint32_t *cp, size_t n, size_t *i) {
    uint32_t w = cp[*i];
    if (w == MB_BAD) return MB_BAD;
    if (w == 0xE6 || (w >= 0x254 && w <= 0x2E9) || (w >= 0x304B && w <= 0x3053) || (w >= 0x30AB && w <= 0x30C8) || w == 0x31F7) {
        for (int k = 0; k < x->nu2; k++) {
            if (w != x->u2_tbl[2 * k]) continue;
            if (*i + 1 < n) {
                uint32_t w2 = cp[*i + 1];
                if ((w == 0x254 || w == 0x28C || w == 0x259 || w == 0x25A) && w2 == 0x301) k++;
                if (w2 == x->u2_tbl[2 * k + 1]) { (*i)++; return x->u2_key[k]; }
            }
            return x->u2_fb[k];
        }
    }
    uint32_t o = cjk_find(x->enc, x->nenc, w);
    if (o != CJK_NONE) return o;
    if (!jx_rev.r) {
        int n2 = 0, cap = 0;
        RevE *r = NULL;
        for (uint32_t c = 0; c < 0x80; c++) rev_add(&r, &n2, &cap, c, c);
        for (uint32_t c = 0xFF61; c <= 0xFF9F; c++) rev_add(&r, &n2, &cap, c, c - 0xFEC0);
        for (int k = 0; k < x->nucs; k++) {
            uint32_t c = jx_at(x, (unsigned)k);
            if (!c) continue;
            uint32_t s = k < 94 * 94 ? (uint32_t)(k / 94 + 0x21) << 8 | (uint32_t)(k % 94 + 0x21) : (uint32_t)(k / 94 - 94 + 0x7F) << 8 | (uint32_t)(k % 94 + 0x21);
            rev_add(&r, &n2, &cap, c, s);
        }
        qsort(r, (size_t)n2, sizeof(RevE), rev_cmp);
        jx_rev.n = n2;
        jx_rev.r = r;
    }
    return rev_find(&jx_rev, w);
}

static void enc_euctw(int e, const uint32_t *cp, size_t n, Buf *b, ErrMode *em) {
    const MbCns *x = cns_of(e);
    for (size_t i = 0; i < n; i++) {
        uint32_t s = cp[i] == MB_BAD ? MB_BAD : cns_code(x, cp[i]);
        if (s == MB_BAD) { enc_error(e, cp[i], b, em); continue; }
        unsigned plane = s >> 16;
        if (s < 0x80) buf_c(b, (int)s);
        else if (plane <= 1) { buf_c(b, (int)((s >> 8 & 0xFF) | 0x80)); buf_c(b, (int)((s & 0xFF) | 0x80)); }
        else { unsigned char t[4] = {0x8E, (unsigned char)(0xA0 + plane), (unsigned char)((s >> 8 & 0xFF) | 0x80), (unsigned char)((s & 0xFF) | 0x80)}; buf_put(b, t, 4); }
    }
}

static void put_gb4(Buf *b, uint32_t lin, unsigned lead) {
    unsigned char t[4];
    t[3] = (unsigned char)(0x30 + lin % 10); lin /= 10;
    t[2] = (unsigned char)(0x81 + lin % 126); lin /= 126;
    t[1] = (unsigned char)(0x30 + lin % 10); lin /= 10;
    t[0] = (unsigned char)(lead + lin);
    buf_put(b, t, 4);
}
static void enc_gb(int e, int v, int ti, const uint32_t *cp, size_t n, Buf *b, ErrMode *em) {
    const MbGb *x = gb_of(e);
    for (size_t i = 0; i < n; i++) {
        uint32_t w = cp[i];
        if (w < 0x80) { buf_c(b, (int)w); continue; }
        if (w == MB_BAD) { enc_error(e, w, b, em); continue; }
        uint32_t o = cjk_find(x->enc[v], x->nenc[v], w);
        if (o == CJK_NONE && w >= 0x10000) {
            if (w <= 0x10FFFF) { put_gb4(b, w - 0x10000, 0x90); continue; }
            o = MB_BAD;
        }
        if (o == CJK_NONE) o = enc_lookup(ti, w);
        if (o == MB_BAD && w <= 0xFFFF) {
            int r = bisec_range(w, x->uni[v], x->nuni[v]);
            if (r >= 0) { put_gb4(b, w - x->uofs[v][r], 0x81); continue; }
        }
        if (o == MB_BAD) enc_error(e, w, b, em);
        else if (o > 0xFFFFFF) { buf_c(b, (int)(o >> 24)); put_code(b, o & 0xFFFFFF); }
        else put_code(b, o);
    }
}

static void enc_eucjp2004(int e, bool sjis, const uint32_t *cp, size_t n, Buf *b, ErrMode *em) {
    const MbJx *x = jx_of(e);
    for (size_t i = 0; i < n; i++) {
        uint32_t c = cp[i], s = jx_code(x, cp, n, &i);
        if (s == MB_BAD) { enc_error(e, c, b, em); continue; }
        if (sjis) {
            if (s <= 0xFF) { buf_c(b, (int)s); continue; }
            unsigned c1 = s >> 8 & 0xFF, c2 = s & 0xFF;
            unsigned s1 = ((c1 - 1) >> 1) + (c1 < 0x5F ? 0x71 : 0xB1), s2 = c2;
            if (c1 & 1) { if (c2 < 0x60) s2--; s2 += 0x20; } else s2 += 0x7E;
            buf_c(b, (int)s1); buf_c(b, (int)s2);
        } else if (s <= 0x7F) buf_c(b, (int)s);
        else if (s <= 0xFF) { buf_c(b, 0x8E); buf_c(b, (int)s); }
        else if (s <= 0x7EFF) { buf_c(b, (int)((s >> 8) + 0x80)); buf_c(b, (int)((s & 0xFF) + 0x80)); }
        else { buf_c(b, 0x8F); buf_c(b, (int)((x->p2row[(s >> 8) - 0x7F] + 0x21) | 0x80)); buf_c(b, (int)((s & 0xFF) | 0x80)); }
    }
}

/* ISO-2022-JP-2004: mode 0 ASCII, 2 plane 1, 3 plane 2 */
static void j4_out(StEnc *st, uint32_t cp, uint32_t s) {
    const MbJx *x = jx_of(st->e);
    if (s == MB_BAD || (s > 0x7F && s <= 0xFF)) { st_error(st, cp); return; }
    if (s <= 0x7F) {
        if (st->mode != 0) { buf_put(st->b, "\x1B(B", 3); st->mode = 0; }
        buf_c(st->b, (int)s);
    } else if (s <= 0x7EFF) {
        if (st->mode != 2) { buf_put(st->b, "\x1B$(Q", 4); st->mode = 2; }
        buf_c(st->b, (int)(s >> 8)); buf_c(st->b, (int)(s & 0xFF));
    } else {
        if (st->mode != 3) { buf_put(st->b, "\x1B$(P", 4); st->mode = 3; }
        buf_c(st->b, x->p2row[(s >> 8) - 0x7F] + 0x21); buf_c(st->b, (int)(s & 0xFF));
    }
}
static void j4_put(StEnc *st, uint32_t cp) {
    size_t i = 0;
    j4_out(st, cp, jx_code(jx_of(st->e), &cp, 1, &i));
}
static void enc_2022jp2004(int e, const uint32_t *cp, size_t n, Buf *b, ErrMode *em) {
    const MbJx *x = jx_of(e);
    StEnc st = {e, -1, 0, b, em, j4_put};
    for (size_t i = 0; i < n; i++) {
        uint32_t c = cp[i];
        j4_out(&st, c, jx_code(x, cp, n, &i));
    }
    if (st.mode != 0) buf_put(b, "\x1B(B", 3);
}

static void mb_encode_cps(int e, const uint32_t *cp, size_t n, Buf *b, ErrMode *em) {
    MbKind k = mb_kinds[e];
    switch (k.kind) {
    case K_UTF8: {
        const MbMobile *mob = mob_of(e);
        for (size_t i = 0; i < n; i++) {
            uint32_t c = cp[i];
            if (mob && c != MB_BAD) {
                uint32_t r = mob_enc(mob, cp, n, &i, false);
                if (r != MOB_NONE) { if (r == MB_BAD) enc_error(e, c, b, em); else put_utf8(b, r); continue; }
            }
            /* the mobile UTF-8 variants write a surrogate code point as it is, as PHP */
            if (c > 0x10FFFF || (!mob && c >= 0xD800 && c <= 0xDFFF)) enc_error(e, c, b, em); else put_utf8(b, c);
        }
        return;
    }
    case K_ASCII: case K_7BIT:
        for (size_t i = 0; i < n; i++) { if (cp[i] < 0x80) buf_c(b, (int)cp[i]); else enc_error(e, cp[i], b, em); }
        return;
    case K_8BIT: case K_BASE64: case K_UUENCODE: case K_QPRINT:
        for (size_t i = 0; i < n; i++) { if (cp[i] < 0x100) buf_c(b, (int)cp[i]); else enc_error(e, cp[i], b, em); }
        return;
    case K_UCS4: case K_UCS4BE: case K_UCS4LE:
        for (size_t i = 0; i < n; i++) { if (cp[i] == MB_BAD) enc_error(e, cp[i], b, em); else put_u32(b, cp[i], k.kind == K_UCS4LE); }
        return;
    case K_UTF32: case K_UTF32BE: case K_UTF32LE:
        /* as PHP, a surrogate code point (from UCS-2 or UCS-4) is written as it is */
        for (size_t i = 0; i < n; i++) { uint32_t c = cp[i]; if (c > 0x10FFFF) enc_error(e, c, b, em); else put_u32(b, c, k.kind == K_UTF32LE); }
        return;
    case K_UCS2: case K_UCS2BE: case K_UCS2LE:
        for (size_t i = 0; i < n; i++) { if (cp[i] > 0xFFFF) enc_error(e, cp[i], b, em); else put_u16(b, cp[i], k.kind == K_UCS2LE); }
        return;
    case K_UTF16: case K_UTF16BE: case K_UTF16LE: {
        bool le = k.kind == K_UTF16LE;
        for (size_t i = 0; i < n; i++) {
            uint32_t c = cp[i];
            if (c > 0x10FFFF) enc_error(e, c, b, em); /* a surrogate code point is written as it is, as PHP */
            else if (c >= 0x10000) { put_u16(b, 0xD800 + ((c - 0x10000) >> 10), le); put_u16(b, 0xDC00 + ((c - 0x10000) & 0x3FF), le); }
            else put_u16(b, c, le);
        }
        return;
    }
    case K_UTF7: enc_utf7(e, cp, n, b, em, false); return;
    case K_UTF7IMAP: enc_utf7(e, cp, n, b, em, true); return;
    case K_HTML:
        for (size_t i = 0; i < n; i++) {
            uint32_t c = cp[i];
            if (c == MB_BAD) { enc_error(e, c, b, em); continue; }
            if (c < 0x80) { buf_c(b, (int)c); continue; }
            const char *name = NULL;
            for (int j = 0; j < MB_ENTITIES_N; j++) if (mb_entities[j].cp == c) { name = mb_entities[j].name; break; }
            buf_c(b, '&');
            if (name) buf_put(b, name, strlen(name));
            else { char t[16]; snprintf(t, sizeof t, "#%u", c); buf_put(b, t, strlen(t)); }
            buf_c(b, ';');
        }
        return;
    case K_SB:
        for (size_t i = 0; i < n; i++) {
            uint32_t code = cp[i] == MB_BAD ? MB_BAD : enc_lookup(k.tab, cp[i]);
            if (code == MB_BAD) enc_error(e, cp[i], b, em); else buf_c(b, (int)code);
        }
        return;
    case K_GB18030: enc_gb(e, k.flags, k.tab, cp, n, b, em); return;
    case K_EUCTW: enc_euctw(e, cp, n, b, em); return;
    case K_EUCJP2004: enc_eucjp2004(e, false, cp, n, b, em); return;
    case K_SJIS2004: enc_eucjp2004(e, true, cp, n, b, em); return;
    case K_2022JP2004: enc_2022jp2004(e, cp, n, b, em); return;
    case K_DB: {
        const MbMobile *mob = mob_of(e);
        if (mob) { MobSt st = {e, k.tab, mob, b, 0}; mob_sjis_put(&st, cp, n, em, true); return; }
        for (size_t i = 0; i < n; i++) {
            uint32_t c = cp[i];
            if (mob && c != MB_BAD) {
                uint32_t r = mob_enc(mob, cp, n, &i, false);
                if (r != MOB_NONE) { if (r == MB_BAD) enc_error(e, c, b, em); else put_code(b, r); continue; }
            }
            /* SJIS-win is CP932 but for YEN SIGN and OVERLINE, which it encodes as their full-width forms */
            if ((k.flags & F_SJISWIN) && (c == 0xA5 || c == 0x203E)) { put_code(b, c == 0xA5 ? 0x818F : 0x8150); continue; }
            if ((k.flags & F_MACJP) && c != MB_BAD) { /* the sequences one code stands for: the longest that matches */
                int best = -1, blen = 0, pre = 0;
                for (int q = 0; q < MB_MACJP_SEQ_N; q++) {
                    if (mb_macjp_seq[q][1] != c) continue;
                    int len = 1, m = 1;
                    while (len < 5 && mb_macjp_seq[q][len + 1]) len++;
                    while (m < len && i + (size_t)m < n && cp[i + (size_t)m] == mb_macjp_seq[q][m + 1]) m++;
                    if (m == len && len > blen) { best = q; blen = len; }
                    if (m > pre) pre = m;
                }
                if (best >= 0) { put_code(b, mb_macjp_seq[best][0]); i += (size_t)blen - 1; continue; }
                if (pre > 0 && enc_lookup(k.tab, c) == MB_BAD) {
                    /* a partial sequence of a prefix that is nothing alone: each of its code points is invalid, and
                       so is the one that broke it off */
                    size_t stop = i + (size_t)pre + (pre > 1 && i + (size_t)pre < n ? 1 : 0);
                    for (; i < stop; i++) enc_error(e, cp[i], b, em);
                    i--;
                    continue;
                }
            }
            uint32_t code = c == MB_BAD ? MB_BAD : enc_lookup(k.tab, c);
            if (code == MB_BAD) enc_error(e, c, b, em); else put_code(b, code);
        }
        return;
    }
    case K_JIS: enc_jis(e, k.tab, k.flags, true, cp, n, b, em); return;
    case K_2022JP: enc_jis(e, k.tab, 0, false, cp, n, b, em); return;
    case K_JV: enc_jv(e, k.flags, k.tab, cp, n, b, em); return;
    case K_HZ: case K_2022KR: {
        StEnc st = {e, k.tab, 0, b, em, k.kind == K_HZ ? hz_put : kr_put};
        if (k.kind == K_2022KR && n) buf_put(b, "\x1B$)C", 4);
        for (size_t i = 0; i < n; i++) st.put(&st, cp[i]);
        if (st.mode) { if (k.kind == K_HZ) buf_put(b, "~}", 2); else buf_c(b, 0x0F); }
        return;
    }
    }
}

/* ---------------------------------------------------------------- conversion helpers */

static ErrMode cur_err(void) { ErrMode m = {mb_subst_mode, mb_subst_char, 0}; return m; }

static Cps decode_v(Value s, int e) { Cps c = {0}; mb_decode(e, (const unsigned char *)s.s->data, s.len, &c); return c; }
static Value encode_v(const uint32_t *cp, size_t n, int e) {
    Buf b = {0};
    ErrMode m = cur_err();
    mb_encode_cps(e, cp, n, &b, &m);
    return buf_value(&b);
}

static const char b64tab[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
static void base64_enc(const unsigned char *s, size_t n, Buf *b) {
    size_t col = 0;
    for (size_t i = 0; i < n; i += 3) {
        uint32_t v = (uint32_t)s[i] << 16 | (i + 1 < n ? (uint32_t)s[i + 1] << 8 : 0) | (i + 2 < n ? s[i + 2] : 0);
        char t[4] = {b64tab[v >> 18], b64tab[v >> 12 & 63], i + 1 < n ? b64tab[v >> 6 & 63] : '=', i + 2 < n ? b64tab[v & 63] : '='};
        if (col == 76) { buf_put(b, "\r\n", 2); col = 0; }
        buf_put(b, t, 4);
        col += 4;
    }
}
static void base64_dec(const unsigned char *s, size_t n, Buf *b) {
    uint32_t bits = 0; int nb = 0;
    for (size_t i = 0; i < n; i++) {
        int v = b64v(s[i], false);
        if (v < 0) continue;
        bits = bits << 6 | (uint32_t)v; nb += 6;
        if (nb >= 8) { nb -= 8; buf_c(b, (int)(bits >> nb & 0xFF)); }
    }
}
static void qprint_enc(const unsigned char *s, size_t n, Buf *b) {
    size_t col = 0;
    for (size_t i = 0; i < n; i++) {
        unsigned c = s[i];
        if (c == '\r' && i + 1 < n && s[i + 1] == '\n') { buf_put(b, "\r\n", 2); i++; col = 0; continue; }
        if (c == '\n') { buf_put(b, "\r\n", 2); col = 0; continue; }
        if (col >= 72) { buf_put(b, "=\r\n", 3); col = 0; }
        if (c >= 0x80 || c == '=' || (c < 0x20 && c != '\t')) { char t[4]; snprintf(t, sizeof t, "=%02X", c); buf_put(b, t, 3); col += 3; }
        else { buf_c(b, (int)c); col++; }
    }
}
static void qprint_dec(const unsigned char *s, size_t n, Buf *b) {
    for (size_t i = 0; i < n; i++) {
        if (s[i] == '=' && i + 2 < n + 0 && i + 2 <= n - 1 + 1 && i + 2 < n + 1 && i + 1 < n) {
            if (s[i + 1] == '\r' && i + 2 < n && s[i + 2] == '\n') { i += 2; continue; }
            if (s[i + 1] == '\n') { i += 1; continue; }
            if (i + 2 < n && isxdigit(s[i + 1]) && isxdigit(s[i + 2])) {
                char t[3] = {(char)s[i + 1], (char)s[i + 2], 0};
                buf_c(b, (int)strtol(t, NULL, 16));
                i += 2;
                continue;
            }
        }
        buf_c(b, s[i]);
    }
}
static void uu_dec(const unsigned char *s, size_t n, Buf *b) {
    size_t i = 0;
    /* skip the "begin" line */
    if (n >= 6 && !memcmp(s, "begin ", 6)) { while (i < n && s[i] != '\n') i++; i++; }
    while (i < n) {
        int len = (s[i] - 0x20) & 63;
        if (len == 0) break;
        i++;
        int got = 0;
        while (got < len && i + 3 < n + 1) {
            uint32_t v = 0;
            for (int k = 0; k < 4; k++) v = v << 6 | (uint32_t)(((i + k < n ? s[i + k] : 0x20) - 0x20) & 63);
            unsigned char t[3] = {(unsigned char)(v >> 16), (unsigned char)(v >> 8), (unsigned char)v};
            for (int k = 0; k < 3 && got < len; k++, got++) buf_c(b, t[k]);
            i += 4;
        }
        while (i < n && s[i] != '\n') i++;
        i++;
    }
}

/* the whole conversion of a string (byte transforms included) */
/* the conversion errors of mb_convert_encoding() so far (mb_get_info('illegal_chars')) */
static int64_t mb_illegal_chars;

static Value convert_str(Value s, int to, int from) {
    MbKind kt = mb_kinds[to], kf = mb_kinds[from];
    if (kf.flags & F_NOWCHAR) {
        Buf b = {0};
        if (kf.kind == K_BASE64) base64_dec((const unsigned char *)s.s->data, s.len, &b);
        else if (kf.kind == K_QPRINT) qprint_dec((const unsigned char *)s.s->data, s.len, &b);
        else uu_dec((const unsigned char *)s.s->data, s.len, &b);
        Value raw = buf_value(&b);
        if (kt.flags & F_NOWCHAR) return convert_str(raw, to, mb_find("8bit", 4));
        return raw;
    }
    if (kt.flags & F_NOWCHAR) {
        Value bytes = s;
        if (kt.kind == K_UUENCODE) {
            /* as PHP: nothing for an empty string, and no "`\nend\n" trailer */
            Buf b = {0};
            if (bytes.len == 0) return phpn_str("", 0);
            buf_put(&b, "begin 0644 filename\n", 20);
            const unsigned char *p = (const unsigned char *)bytes.s->data;
            for (size_t i = 0; i < bytes.len; i += 45) {
                size_t l = bytes.len - i < 45 ? bytes.len - i : 45;
                buf_c(&b, (int)(0x20 + l));
                for (size_t j = 0; j < l; j += 3) {
                    uint32_t v = (uint32_t)p[i + j] << 16 | (j + 1 < l ? (uint32_t)p[i + j + 1] << 8 : 0) | (j + 2 < l ? p[i + j + 2] : 0);
                    for (int k = 3; k >= 0; k--) { int c = (int)(v >> (6 * k) & 63); buf_c(&b, c ? c + 0x20 : '`'); }
                }
                buf_c(&b, '\n');
            }
            return buf_value(&b);
        }
        Buf b = {0};
        if (kt.kind == K_BASE64) base64_enc((const unsigned char *)bytes.s->data, bytes.len, &b);
        else qprint_enc((const unsigned char *)bytes.s->data, bytes.len, &b);
        return buf_value(&b);
    }
    Cps c = decode_v(s, from);
    Buf b = {0};
    ErrMode m = cur_err();
    mb_encode_cps(to, c.a, c.n, &b, &m);
    mb_illegal_chars += (int64_t)m.errors;
    free(c.a);
    return buf_value(&b);
}

/* the string in the encoding, as code points (internal API for the functions below) */
static Cps str_cps(Value s, int e) { return decode_v(S(s), e); }

/* ---------------------------------------------------------------- encoding lists */

/* "A, B" or [A, B] -> encoding indexes; "auto" expands to the detect order */
static int parse_list(Value v, int *out, int max, const char *fn, int argn, const char *pname, bool allow_empty) {
    int n = 0;
    Value names = phpn_arr(4);
    /* array entries are converted to strings one at a time: PHP stops at the first invalid name */
    if (v.t == T_ARRAY) { FOREACH(v.a, e) phpn_arr_push(names.a, e->val); }
    else {
        Value l = S(v);
        uint32_t st = 0;
        for (uint32_t i = 0; i <= l.len; i++) {
            if (i == l.len || l.s->data[i] == ',') {
                uint32_t a = st, b = i;
                while (a < b && (l.s->data[a] == ' ' || l.s->data[a] == '\t')) a++;
                while (b > a && (l.s->data[b - 1] == ' ' || l.s->data[b - 1] == '\t')) b--;
                if (b > a || l.len) phpn_arr_push(names.a, phpn_str(l.s->data + a, b - a));
                st = i + 1;
            }
        }
        if (l.len == 0) names = phpn_arr(0);
    }
    FOREACH(names.a, e) {
        Value s = S(e->val);
        if (s.len == 4 && !strncasecmp(s.s->data, "auto", 4)) {
            int d[16], nd = default_detect(d, 16);
            for (int k = 0; k < nd && n < max; k++) out[n++] = d[k];
            continue;
        }
        int x = mb_find(s.s->data, s.len);
        if (x < 0) phpn_throwf(&cls_ValueError, "%s(): Argument #%d ($%s) contains invalid encoding \"%s\"", fn, argn, pname, s.s->data);
        if (n < max) out[n++] = x;
    }
    if (n == 0 && !allow_empty) phpn_throwf(&cls_ValueError, "%s(): Argument #%d ($%s) must specify at least one encoding", fn, argn, pname);
    return n;
}

/* UTF-7 for mb_check_encoding(): outside base64, only set D, set O (less '\\' and '~') and NUL, TAB, CR, LF;
   an empty base64 run must end with '-' */
static bool utf7_direct_ok(Value s) {
    const unsigned char *p = (const unsigned char *)s.s->data;
    for (size_t i = 0; i < s.len;) {
        unsigned ch = p[i++];
        if (ch == '+') {
            size_t st = i;
            while (i < s.len && b64v(p[i], false) >= 0) i++;
            if (i < s.len && p[i] == '-') i++;
            else if (i == st && i < s.len) return false;
        } else if (!(ch == 0 || ch == '\t' || ch == '\n' || ch == '\r' || (ch >= 0x20 && ch <= 0x7D && ch != '\\'))) return false;
    }
    return true;
}

/* mb_detect_encoding()'s choice, as PHP's mb_guess_encoding(): each candidate gets demerits (1000 for an invalid
   sequence, 500 when the encoding's own check fails, 40 for a supplementary code point, 6 for ASCII punctuation, 30
   for a rare code point, 1 otherwise), weighted by its place in the list when the order counts; the fewest win, the
   first of equals. Strict: a candidate with an invalid sequence is out. -1: none. */
static bool cp_rare(uint32_t c) {
    return (mb_rare_bits[mb_rare_idx[c >> 8]][(c >> 5) & 7] >> (c & 31)) & 1;
}
static bool check_str(Value s, int e);
static int detect(Value s, const int *list0, int n0, bool strict, bool order) {
    int list[MB_N_NAMES * 2], n = 0;
    for (int i = 0; i < n0 && n < MB_N_NAMES * 2; i++) { /* byte encodings (BASE64, QPrint, 7bit, ...) are never detected */
        int kd = mb_kinds[list0[i]].kind;
        if (!(mb_kinds[list0[i]].flags & F_NOWCHAR) && kd != K_HTML && kd != K_7BIT && kd != K_8BIT) list[n++] = list0[i];
    }
    if (n == 0) return -1;
    if (n == 1) return !strict || check_str(s, list[0]) ? list[0] : -1;
    if (s.len == 0) return list[0];
    int best = -1;
    uint64_t best_d = 0;
    for (int i = 0; i < n; i++) {
        int e = list[i];
        MbKind k = mb_kinds[e];
        uint64_t d = 0;
        if (k.kind == K_UTF7 || k.kind == K_UTF7IMAP || (k.kind == K_JV && (k.flags == JV_2022JP || k.flags == JV_JIS))) {
            if (!check_str(s, e)) { if (strict) continue; d += 500; }
        }
        const unsigned char *p = (const unsigned char *)s.s->data;
        size_t len = s.len;
        if (k.kind == K_UTF8 && k.mob < 0 && len >= 3 && p[0] == 0xEF && p[1] == 0xBB && p[2] == 0xBF) { p += 3; len -= 3; }
        else if (k.kind == K_UTF16BE && len >= 2 && p[0] == 0xFE && p[1] == 0xFF) { p += 2; len -= 2; }
        else if (k.kind == K_UTF16LE && len >= 2 && p[0] == 0xFF && p[1] == 0xFE) { p += 2; len -= 2; }
        Cps c = {0};
        mb_decode(e, p, len, &c);
        bool out = false;
        for (size_t j = 0; j < c.n && !out; j++) {
            uint32_t w = c.a[j];
            if (w == MB_BAD) { if (strict) out = true; else d += 1000; }
            else d += w > 0xFFFF ? 40 : w >= 0x21 && w <= 0x2F ? 6 : cp_rare(w) ? 30 : 1;
        }
        free(c.a);
        if (out) continue;
        double mul = order ? 1.0 + ((0.3 * i) / n) : 1.0, dd = (double)d * mul;
        d = dd < (double)UINT64_MAX ? (uint64_t)dd : UINT64_MAX;
        if (best < 0 || d < best_d) { best = e; best_d = d; }
    }
    return best;
}

/* ---------------------------------------------------------------- the functions: encodings and settings */

PHPN_BUILTIN(mb_internal_encoding) {
    (void)self_;
    mb_init();
    if (!HAS(0)) return phpn_str_cstr(mb_names[internal_enc()].name);
    Value v = S(ARG(0));
    int e = mb_find(v.s->data, strlen(v.s->data));
    if (e < 0)
        phpn_throwf(&cls_ValueError, "mb_internal_encoding(): Argument #1 ($encoding) must be a valid encoding, \"%s\" given", v.s->data);
    mb_internal = e;
    mb_internal_set = true;
    return phpn_bool(true);
}

PHPN_BUILTIN(mb_substitute_character) {
    (void)self_;
    if (!HAS(0)) {
        if (mb_subst_mode == 0) return phpn_str_cstr("none");
        if (mb_subst_mode == 2) return phpn_str_cstr("long");
        if (mb_subst_mode == 3) return phpn_str_cstr("entity");
        return phpn_int(mb_subst_char);
    }
    Value v = ARG(0);
    if (v.t == T_STRING) {
        if (!strcasecmp(v.s->data, "none")) { mb_subst_mode = 0; return phpn_bool(true); }
        if (!strcasecmp(v.s->data, "long")) { mb_subst_mode = 2; return phpn_bool(true); }
        if (!strcasecmp(v.s->data, "entity")) { mb_subst_mode = 3; return phpn_bool(true); }
        /* a numeric string is a code point */
        char *end;
        long long x = strtoll(v.s->data, &end, 10);
        if (v.len == 0 || *end) phpn_throwf(&cls_ValueError, "mb_substitute_character(): Argument #1 ($substitute_character) must be \"none\", \"long\", \"entity\" or a valid codepoint");
        v = phpn_int(x);
    }
    int64_t c = v.t == T_BOOL ? (int64_t)v.i : phpn_to_int(v);
    if (c < 0 || c >= 0x110000 || (c >= 0xD800 && c <= 0xDFFF))
        phpn_throwf(&cls_ValueError, "mb_substitute_character(): Argument #1 ($substitute_character) is not a valid codepoint");
    mb_subst_mode = 1;
    mb_subst_char = (uint32_t)c;
    return phpn_bool(true);
}

PHPN_BUILTIN(mb_list_encodings) {
    (void)self_; (void)argc; (void)argv;
    Value r = phpn_arr(MB_N_NAMES);
    for (int i = 0; i < MB_N_NAMES; i++) phpn_arr_push(r.a, phpn_str_cstr(mb_names[i].name));
    return r;
}

PHPN_BUILTIN(mb_encoding_aliases) {
    (void)self_; (void)argc;
    int e = enc_arg(ARG(0), "mb_encoding_aliases", 1, "encoding");
    Value r = phpn_arr(4);
    const char *a = mb_names[e].aliases;
    while (*a) {
        const char *x = strchr(a, '|');
        size_t l = x ? (size_t)(x - a) : strlen(a);
        phpn_arr_push(r.a, phpn_str(a, l));
        a += l + (x ? 1 : 0);
    }
    return r;
}

PHPN_BUILTIN(mb_preferred_mime_name) {
    (void)self_; (void)argc;
    Value v = S(ARG(0));
    int e = mb_find(v.s->data, strlen(v.s->data));
    if (e < 0) phpn_throwf(&cls_ValueError, "mb_preferred_mime_name(): Argument #1 ($encoding) must be a valid encoding, \"%s\" given", v.s->data);
    enc_deprecation_named(e, "mb_preferred_mime_name", v);
    if (!mb_names[e].mime) {
        char m[200];
        snprintf(m, sizeof m, "mb_preferred_mime_name(): No MIME preferred name corresponding to \"%s\"", v.s->data);
        phpn_error(2, m);
        return FALSE_V;
    }
    return phpn_str_cstr(mb_names[e].mime);
}

PHPN_BUILTIN(mb_detect_order) {
    (void)self_;
    mb_init();
    detect_populate();
    if (!HAS(0)) {
        Value r = phpn_arr((uint32_t)mb_detect_n);
        for (int i = 0; i < mb_detect_n; i++) phpn_arr_push(r.a, phpn_str_cstr(mb_names[mb_detect_list[i]].name));
        return r;
    }
    int l[MB_N_NAMES * 2];
    int n = parse_list(ARG(0), l, MB_N_NAMES * 2, "mb_detect_order", 1, "encoding", false);
    int k = 0;
    for (int i = 0; i < n && k < MB_N_NAMES; i++) mb_detect_list[k++] = l[i];
    mb_detect_n = k;
    return phpn_bool(true);
}

/* the arrays being walked by mb_convert_encoding() / mb_check_encoding() (as PHP's GC_PROTECT_RECURSION: an array met
 * again inside itself, through a reference, is recursive) */
static PArr **rec_path;
static uint32_t rec_n, rec_cap;
static bool rec_has(PArr *a) {
    for (uint32_t i = 0; i < rec_n; i++) if (rec_path[i] == a) return true;
    return false;
}
static void rec_push(PArr *a) {
    if (rec_n == rec_cap) { rec_cap = rec_cap ? rec_cap * 2 : 16; rec_path = realloc(rec_path, rec_cap * sizeof *rec_path); }
    rec_path[rec_n++] = a;
}
static void rec_unprotect(PArr *a) {
    for (uint32_t i = rec_n; i-- > 0;) if (rec_path[i] == a) { rec_path[i] = NULL; return; }
}

Value phpn_b_mb_convert_encoding(PClosure *self_, int argc, Value *argv);
/* php_mb_convert_encoding_recursive(): NULL for a recursive array (warned) */
static PArr *conv_array(PArr *in, int argc, Value *argv) {
    if (rec_has(in)) {
        rec_unprotect(in); /* as PHP: the array is no longer protected */
        phpn_error(2, "mb_convert_encoding(): Cannot convert recursively referenced values");
        return NULL;
    }
    rec_push(in);
    uint32_t depth = rec_n;
    PArr *r = phpn_arr(in->count).a;
    for (uint32_t i = 0; i < in->used; i++) {
        PEntry *e = &in->e[i];
        if (e->key.t == T_UNDEF) continue;
        Value key = e->key, val = phpn_deref(e->val);
        if (key.t == T_STRING) {
            Value a[3] = {key, ARG(1), HAS(2) ? ARG(2) : PHPN_NULL};
            key = phpn_b_mb_convert_encoding(NULL, HAS(2) ? 3 : 2, a);
            if (key.t != T_STRING) continue; /* detection failed (warned): the entry goes */
        }
        if (val.t == T_OBJECT) { phpn_error(2, "mb_convert_encoding(): Object is not supported"); continue; }
        if (val.t == T_STRING) {
            Value a[3] = {val, ARG(1), HAS(2) ? ARG(2) : PHPN_NULL};
            val = phpn_b_mb_convert_encoding(NULL, HAS(2) ? 3 : 2, a);
            if (val.t != T_STRING) continue;
        } else if (val.t == T_ARRAY) {
            PArr *c = conv_array(val.a, argc, argv);
            val = c ? phpn_arr_value(c) : phpn_arr(0);
        } else val = phpn_copy(val);
        phpn_arr_set(r, key, val);
    }
    rec_n = depth - 1;
    return r;
}

/* php_mb_check_encoding_recursive() */
static bool check_str(Value s, int e);
static bool check_array(PArr *in, int e) {
    if (rec_has(in)) {
        phpn_error(2, "mb_check_encoding(): Cannot not handle circular references");
        return false;
    }
    rec_push(in);
    uint32_t depth = rec_n;
    bool ok = true;
    for (uint32_t i = 0; i < in->used; i++) {
        PEntry *x = &in->e[i];
        if (x->key.t == T_UNDEF) continue;
        Value v = phpn_deref(x->val);
        /* as PHP: an invalid key ends the walk; an invalid value does not (its "break" leaves only the switch) */
        if (x->key.t == T_STRING && !check_str(x->key, e)) { ok = false; break; }
        if (v.t == T_STRING) { if (!check_str(v, e)) ok = false; }
        else if (v.t == T_ARRAY) { if (!check_array(v.a, e)) ok = false; }
        else if (v.t != T_INT && v.t != T_FLOAT && v.t != T_BOOL && v.t != T_NULL) ok = false;
    }
    rec_n = depth - 1;
    return ok;
}

PHPN_BUILTIN(mb_convert_encoding) {
    (void)self_;
    mb_init();
    Value tov = S(ARG(0).t == T_ARRAY ? ARG(1) : ARG(1));
    int to = mb_find(tov.s->data, strlen(tov.s->data)); /* as PHP: the name ends at a NUL byte */
    if (to < 0) phpn_throwf(&cls_ValueError, "mb_convert_encoding(): Argument #2 ($to_encoding) must be a valid encoding, \"%s\" given", tov.s->data);
    enc_deprecation_named(to, "mb_convert_encoding", tov);
    int from[MB_N_NAMES * 2], nf;
    if (HAS(2)) nf = parse_list(ARG(2), from, MB_N_NAMES * 2, "mb_convert_encoding", 3, "from_encoding", false);
    else { from[0] = internal_enc(); nf = 1; }
    if (ARG(0).t == T_ARRAY) {
        rec_n = 0;
        PArr *r = conv_array(ARG(0).a, argc, argv);
        return r ? phpn_arr_value(r) : phpn_arr(0);
    }
    Value s = S(ARG(0));
    int f = from[0];
    if (nf > 1) {
        f = detect(s, from, nf, ini_strict(), true);
        if (f < 0) { phpn_error(2, "mb_convert_encoding(): Unable to detect character encoding"); return FALSE_V; }
    }
    return convert_str(s, to, f);
}

/* mb_check_encoding() of one string */
static bool check_str(Value s, int e) {
    MbKind k = mb_kinds[e];
    if (k.flags & F_NOWCHAR) return true;
    if (k.kind == K_JV) {
        Cps c = {0};
        bool ok;
        dec_jv(k.flags, k.tab, (const unsigned char *)s.s->data, s.len, &c, &ok);
        if (k.flags != JV_2022JP && k.flags != JV_JIS) { ok = true; for (size_t i = 0; i < c.n; i++) if (c.a[i] == MB_BAD) { ok = false; break; } }
        free(c.a);
        return ok;
    }
    Cps c = decode_v(s, e);
    bool ok = true;
    for (size_t i = 0; i < c.n; i++) if (c.a[i] == MB_BAD) { ok = false; break; }
    if (ok && k.kind == K_UTF7) ok = utf7_direct_ok(s);
    if (ok && (k.kind == K_UTF7 || k.kind == K_UTF7IMAP || k.kind == K_HZ || k.kind == K_2022KR || k.kind == K_2022JP || k.kind == K_JIS || (k.kind == K_DB && k.mob < 0))) {
        /* stateful and multi-byte encodings: what decodes must encode back to the same bytes */
        ErrMode m = {0, 0, 0};
        Buf b = {0};
        mb_encode_cps(e, c.a, c.n, &b, &m);
        if (m.errors) ok = false;
        free(b.d);
    }
    free(c.a);
    return ok;
}

PHPN_BUILTIN(mb_check_encoding) {
    (void)self_;
    mb_init();
    if (argc == 0 || ARG(0).t == T_NULL) { phpn_error(8192, "mb_check_encoding(): Calling mb_check_encoding() without argument is deprecated"); return phpn_bool(true); }
    int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_check_encoding", 2, "encoding");
    if (ARG(0).t == T_ARRAY) {
        rec_n = 0;
        return phpn_bool(check_array(ARG(0).a, e));
    }
    return phpn_bool(check_str(S(ARG(0)), e));
}

PHPN_BUILTIN(mb_scrub) {
    (void)self_;
    int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_scrub", 2, "encoding");
    return convert_str(S(ARG(0)), e, e);
}

PHPN_BUILTIN(mb_detect_encoding) {
    (void)self_;
    mb_init();
    Value s = S(ARG(0));
    int l[MB_N_NAMES * 2], n;
    if (HAS(1)) n = parse_list(ARG(1), l, MB_N_NAMES * 2, "mb_detect_encoding", 2, "encodings", false);
    else {
        detect_populate();
        n = mb_detect_n;
        memcpy(l, mb_detect_list, sizeof(int) * (size_t)n);
    }
    if (n == 0) phpn_throwf(&cls_ValueError, "mb_detect_encoding(): Argument #2 ($encodings) must specify at least one encoding");
    bool strict = argc > 2 ? phpn_truthy(ARG(2)) : ini_strict();
    /* the order counts, unless the list is mb_list_encodings()'s */
    bool order = !(HAS(1) && ARG(1).t == T_ARRAY && n == MB_N_NAMES);
    int r = n == 1 && mb_kinds[l[0]].kind == K_UTF8 && l[0] == utf8_index() && check_str(s, l[0]) ? l[0] : detect(s, l, n, strict, order);
    if (r < 0) return FALSE_V;
    return phpn_str_cstr(mb_names[r].name);
}

/* ---------------------------------------------------------------- string functions */

/* the code points of a string argument in encoding e */
#define CPS_OF(v, e) str_cps(v, e)

/* mb_get_strlen() of PHP: fixed-width encodings count bytes / width, others their decoded code points */
static int64_t mb_len(Value s, int e) {
    switch (mb_kinds[e].kind) {
    case K_8BIT: case K_ASCII: case K_SB: case K_7BIT: return (int64_t)s.len;
    case K_UCS2: case K_UCS2BE: case K_UCS2LE: return (int64_t)(s.len / 2);
    case K_UCS4: case K_UCS4BE: case K_UCS4LE: case K_UTF32: case K_UTF32BE: case K_UTF32LE: return (int64_t)(s.len / 4);
    default: break;
    }
    Cps c = decode_v(s, e);
    size_t n = c.n;
    free(c.a);
    return (int64_t)n;
}
PHPN_BUILTIN(mb_strlen) {
    (void)self_;
    int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_strlen", 2, "encoding");
    return phpn_int(mb_len(S(ARG(0)), e));
}

static void range_of(int64_t len, int64_t start, bool has_len, int64_t l, int64_t *from, int64_t *cnt) {
    if (start < 0) { start += len; if (start < 0) start = 0; }
    if (start > len) { *from = len; *cnt = 0; return; }
    int64_t c = len - start;
    if (has_len) { if (l < 0) { c = len - start + l; if (c < 0) c = 0; } else if (l < c) c = l; }
    *from = start; *cnt = c;
}

PHPN_BUILTIN(mb_substr) {
    (void)self_;
    if (phpn_to_int(ARG(1)) == INT64_MIN) phpn_throwf(&cls_ValueError, "mb_substr(): Argument #2 ($start) must be between %lld and %lld", (long long)(INT64_MIN + 1), (long long)INT64_MAX);
    if (HAS(2) && phpn_to_int(ARG(2)) == INT64_MIN) phpn_throwf(&cls_ValueError, "mb_substr(): Argument #3 ($length) must be between %lld and %lld", (long long)(INT64_MIN + 1), (long long)INT64_MAX);
    int e = enc_arg(argc > 3 ? ARG(3) : PHPN_NULL, "mb_substr", 4, "encoding");
    Value s = S(ARG(0));
    MbKind k = mb_kinds[e];
    int64_t from, cnt;
    if (k.kind == K_8BIT || k.kind == K_ASCII || k.kind == K_SB || k.kind == K_7BIT) {
        range_of((int64_t)s.len, phpn_to_int(ARG(1)), HAS(2), HAS(2) ? phpn_to_int(ARG(2)) : 0, &from, &cnt);
        return phpn_str(s.s->data + from, (size_t)cnt);
    }
    Cps c = decode_v(s, e);
    range_of((int64_t)c.n, phpn_to_int(ARG(1)), HAS(2), HAS(2) ? phpn_to_int(ARG(2)) : 0, &from, &cnt);
    Value r = encode_v(c.a + from, (size_t)cnt, e);
    free(c.a);
    return r;
}

PHPN_BUILTIN(mb_str_split) {
    (void)self_;
    int64_t len = HAS(1) ? phpn_to_int(ARG(1)) : 1;
    if (len < 1) phpn_throwf(&cls_ValueError, "mb_str_split(): Argument #2 ($length) must be greater than 0");
    if (len > 0xFFFFFFFFLL / 4) phpn_throwf(&cls_ValueError, "mb_str_split(): Argument #2 ($length) is too large");
    int e = enc_arg(argc > 2 ? ARG(2) : PHPN_NULL, "mb_str_split", 3, "encoding");
    Value s = S(ARG(0));
    Value r = phpn_arr(8);
    MbKind k = mb_kinds[e];
    if (k.kind == K_8BIT || k.kind == K_ASCII || k.kind == K_SB || k.kind == K_7BIT) {
        for (size_t i = 0; i < s.len; i += (size_t)len) phpn_arr_push(r.a, phpn_str(s.s->data + i, s.len - i < (size_t)len ? s.len - i : (size_t)len));
        return r;
    }
    if (mb_mblen[e]) { /* split the bytes by the lead-byte table, as PHP */
        const uint8_t *t = mb_mblen[e];
        const unsigned char *p = (const unsigned char *)s.s->data;
        size_t i = 0;
        while (i < s.len) {
            size_t st = i;
            for (int64_t q = 0; q < len && i < s.len; q++) i += t[p[i]];
            if (i > s.len) i = s.len;
            phpn_arr_push(r.a, phpn_str(s.s->data + st, i - st));
        }
        return r;
    }
    Cps c = decode_v(s, e);
    for (size_t i = 0; i < c.n; i += (size_t)len) {
        size_t m = c.n - i < (size_t)len ? c.n - i : (size_t)len;
        phpn_arr_push(r.a, encode_v(c.a + i, m, e));
    }
    free(c.a);
    return r;
}

/* ---- case mapping */

static int case_prop(uint32_t c) { /* 0 other, 1 cased, 2 case-ignorable */
    int lo = 0, hi = MB_CASE_PROP_N - 1;
    while (lo <= hi) {
        int m = (lo + hi) / 2;
        if (c < mb_case_prop[m][0]) hi = m - 1; else if (c > mb_case_prop[m][1]) lo = m + 1; else return (int)mb_case_prop[m][2];
    }
    return 0;
}
static uint32_t case_simple(uint32_t c, int mode) { /* 0 upper 1 lower 2 title 3 fold */
    int lo = 0, hi = MB_CASE_SIMPLE_N - 1;
    while (lo <= hi) {
        int m = (lo + hi) / 2;
        if (mb_case_simple[m][0] == c) return mb_case_simple[m][1 + mode];
        if (mb_case_simple[m][0] < c) lo = m + 1; else hi = m - 1;
    }
    return c;
}
static void case_full(uint32_t c, int mode, Cps *o) {
    int lo = 0, hi = MB_CASE_FULL_N - 1;
    while (lo <= hi) {
        int m = (lo + hi) / 2;
        uint32_t k = mb_case_full[m][0], km = mb_case_full[m][1];
        if (k == c && km == (uint32_t)mode) {
            for (int j = 2; j < 5 && mb_case_full[m][j]; j++) cps_push(o, mb_case_full[m][j]);
            return;
        }
        if (k < c || (k == c && km < (uint32_t)mode)) lo = m + 1; else hi = m - 1;
    }
    cps_push(o, case_simple(c, mode));
}
static bool is_cased(uint32_t c) { return case_prop(c) == 1; }
static bool is_ignorable(uint32_t c) { return case_prop(c) == 2; }

/* modes: MB_CASE_UPPER 0, LOWER 1, TITLE 2, FOLD 3, UPPER_SIMPLE 4, LOWER_SIMPLE 5, TITLE_SIMPLE 6, FOLD_SIMPLE 7 */
static Cps convert_case(const uint32_t *in, size_t n, int mode, bool turkish) {
    Cps o = {0};
    bool title = false;
    /* PHP converts 64 code points at a time and looks back for final sigma only through the current chunk and what
       is left of the previous chunk's output in its buffer */
    size_t cur = 0, prev = 0, prevn = 0;
    bool have_prev = false;
    for (size_t i = 0; i < n; i++) {
        uint32_t w = in[i];
        if (i && i % 64 == 0) { prev = cur; prevn = o.n - cur; cur = o.n; have_prev = true; }
        if (w == MB_BAD) { cps_push(&o, w); continue; }
        if (turkish && (w == 'i' || w == 'I' || w == 0x130 || w == 0x131)) {
            if ((mode == 0 || mode == 4 || ((mode == 2 || mode == 6) && !title)) && w == 'i') { cps_push(&o, 0x130); goto prop; }
            bool low = mode == 3 || mode == 7 || mode == 1 || mode == 5 || ((mode == 2 || mode == 6) && title);
            if (low && w == 'I') { cps_push(&o, 0x131); goto prop; }
            if (low && w == 0x130) { cps_push(&o, 'i'); goto prop; }
        }
        switch (mode) {
        case 0: case 3: case_full(w, mode, &o); break;
        case 4: cps_push(&o, case_simple(w, 0)); break;
        case 5: cps_push(&o, case_simple(w, 1)); break;
        case 7: cps_push(&o, case_simple(w, 3)); break;
        case 1: case 2: {
            bool lower = mode == 1 || title;
            if (lower && w == 0x3A3) {
                size_t j = i, cstart = i - i % 64;
                bool before = false, after = false, found = false;
                while (j-- > cstart) { if (in[j] == MB_BAD || !is_ignorable(in[j])) { before = in[j] != MB_BAD && is_cased(in[j]); found = true; break; } }
                if (!found && have_prev) {
                    size_t written = o.n - cur;
                    for (size_t k = prevn; k-- > written;) {
                        uint32_t q = o.a[prev + k];
                        if (q != MB_BAD && is_cased(q)) { before = true; break; }
                        if (q == MB_BAD || !is_ignorable(q)) break;
                    }
                }
                for (j = i + 1; j < n; j++) { if (in[j] == MB_BAD || !is_ignorable(in[j])) { after = in[j] != MB_BAD && is_cased(in[j]); break; } }
                if (before && !after) { cps_push(&o, 0x3C2); break; }
            }
            case_full(w, lower ? 1 : 2, &o);
            break;
        }
        case 6: cps_push(&o, title ? case_simple(w, 1) : case_simple(w, 2)); break;
        }
    prop:
        if ((mode == 2 || mode == 6) && !is_ignorable(w)) title = is_cased(w);
    }
    return o;
}

static bool enc_turkish(int e) { return !strcmp(mb_names[e].name, "ISO-8859-9"); }

static Value case_fn(Value s, int mode, int e) {
    Cps c = decode_v(S(s), e);
    Cps o = convert_case(c.a, c.n, mode, enc_turkish(e));
    Value r = encode_v(o.a, o.n, e);
    free(c.a); free(o.a);
    return r;
}

PHPN_BUILTIN(mb_strtoupper) { (void)self_; int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_strtoupper", 2, "encoding"); return case_fn(ARG(0), 0, e); }
PHPN_BUILTIN(mb_strtolower) { (void)self_; int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_strtolower", 2, "encoding"); return case_fn(ARG(0), 1, e); }
PHPN_BUILTIN(mb_convert_case) {
    (void)self_;
    int64_t mode = phpn_to_int(ARG(1));
    int e = enc_arg(argc > 2 ? ARG(2) : PHPN_NULL, "mb_convert_case", 3, "encoding");
    if (mode < 0 || mode > 7) phpn_throwf(&cls_ValueError, "mb_convert_case(): Argument #2 ($mode) must be one of the MB_CASE_* constants");
    return case_fn(ARG(0), (int)mode, e);
}

static Value first_fn(int argc, Value *argv, bool upper, const char *fn) {
    int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, fn, 2, "encoding");
    Cps c = decode_v(S(ARG(0)), e);
    if (c.n == 0) { free(c.a); return S(ARG(0)); }
    Cps o = {0};
    if (c.a[0] == MB_BAD) cps_push(&o, MB_BAD);
    else if (upper) case_full(c.a[0], 2, &o);
    else case_full(c.a[0], 1, &o);
    for (size_t i = 1; i < c.n; i++) cps_push(&o, c.a[i]);
    Value r = encode_v(o.a, o.n, e);
    free(c.a); free(o.a);
    return r;
}
PHPN_BUILTIN(mb_ucfirst) { (void)self_; return first_fn(argc, argv, true, "mb_ucfirst"); }
PHPN_BUILTIN(mb_lcfirst) { (void)self_; return first_fn(argc, argv, false, "mb_lcfirst"); }

/* ---- searching */

static void fold_cps(Cps *c, int e) {
    Cps o = convert_case(c->a, c->n, 7, enc_turkish(e));
    free(c->a);
    *c = o;
}

/* ---- searching, as PHP's mb_find_strpos(): UTF-8 strings are searched as bytes, other encodings (and the folded
   strings of the case-insensitive variants) after a conversion to UTF-8 that marks each error with a 0xFF byte */

static void badutf8_cps(const uint32_t *a, size_t n, Buf *b) {
    for (size_t i = 0; i < n; i++) {
        uint32_t c = a[i];
        if (c == MB_BAD || c > 0x10FFFF) buf_c(b, 0xFF);
        else put_utf8(b, c);
    }
}
/* the string as searched: raw (UTF-8, unless `conv`) or converted; `fold`: simple case folding first */
static Buf search_form(Value s, int e, bool fold, bool conv) {
    Buf b = {0};
    if (!fold && !conv && mb_kinds[e].kind == K_UTF8) { buf_put(&b, s.s->data, s.len); return b; }
    Cps c = decode_v(s, e);
    if (fold) fold_cps(&c, e);
    badutf8_cps(c.a, c.n, &b);
    free(c.a);
    return b;
}
static int64_t u8_count(const unsigned char *p, size_t n) { /* mb_fast_strlen_utf8: the bytes that are not continuations */
    int64_t r = 0;
    for (size_t i = 0; i < n; i++) if ((signed char)p[i] >= -64) r++;
    return r;
}
/* offset_to_pointer_utf8(): -1 for an offset outside the string */
static int64_t u8_offset(const unsigned char *p, int64_t start, int64_t end, int64_t off) {
    const uint8_t *t = mb_mblen[utf8_index()];
    if (off < 0) {
        int64_t pos = end;
        while (off < 0) {
            if (pos <= start) return -1;
            unsigned char c = p[--pos];
            if (c < 0x80 || (c & 0xC0) != 0x80) off++;
        }
        return pos;
    }
    int64_t pos = start;
    while (off-- > 0) {
        if (pos >= end) return -1;
        pos += t ? t[p[pos]] : 1;
    }
    return pos > end ? end : pos;
}
static int64_t mem_find(const unsigned char *h, int64_t from, int64_t to, const unsigned char *nd, size_t nn) {
    if (nn == 0) return from <= to ? from : -1;
    for (int64_t i = from; i + (int64_t)nn <= to; i++) if (h[i] == nd[0] && memcmp(h + i, nd, nn) == 0) return i;
    return -1;
}
static int64_t mem_rfind(const unsigned char *h, int64_t from, int64_t to, const unsigned char *nd, size_t nn) {
    if (nn == 0) return to >= from ? to : -1;
    for (int64_t i = to - (int64_t)nn; i >= from; i--) if (h[i] == nd[0] && memcmp(h + i, nd, nn) == 0) return i;
    return -1;
}
/* the character position of the needle, -1 not found, -2 bad offset */
static int64_t find_strpos(Buf *h, Buf *nd, int64_t off, bool rev) {
    const unsigned char *hp = (const unsigned char *)h->d, *np = (const unsigned char *)nd->d;
    int64_t hl = (int64_t)h->n;
    int64_t op = u8_offset(hp, 0, hl, off);
    if (op < 0) return -2;
    if (hl < (int64_t)nd->n) return -1;
    int64_t f;
    if (!rev) f = mem_find(hp, op, hl, np, nd->n);
    else if (off >= 0) f = mem_rfind(hp, op, hl, np, nd->n);
    else {
        int64_t nl = u8_count(np, nd->n);
        int64_t q = u8_offset(hp, op, hl, nl);
        if (q < 0) q = hl;
        f = mem_rfind(hp, 0, q, np, nd->n);
    }
    return f < 0 ? -1 : u8_count(hp, (size_t)f);
}
static int64_t pos_impl(int argc, Value *argv, bool ci, bool rev, const char *fn) {
    int e = enc_arg(argc > 3 ? ARG(3) : PHPN_NULL, fn, 4, "encoding");
    int64_t off = argc > 2 && ARG(2).t != T_NULL ? phpn_to_int(ARG(2)) : 0;
    Buf h = search_form(S(ARG(0)), e, ci, false), nd = search_form(S(ARG(1)), e, ci, false);
    int64_t r = find_strpos(&h, &nd, off, rev);
    free(h.d); free(nd.d);
    if (r == -2) phpn_throwf(&cls_ValueError, "%s(): Argument #3 ($offset) must be contained in argument #1 ($haystack)", fn);
    return r;
}
PHPN_BUILTIN(mb_strpos) { (void)self_; int64_t r = pos_impl(argc, argv, false, false, "mb_strpos"); return r < 0 ? FALSE_V : phpn_int(r); }
PHPN_BUILTIN(mb_stripos) { (void)self_; int64_t r = pos_impl(argc, argv, true, false, "mb_stripos"); return r < 0 ? FALSE_V : phpn_int(r); }
PHPN_BUILTIN(mb_strrpos) { (void)self_; int64_t r = pos_impl(argc, argv, false, true, "mb_strrpos"); return r < 0 ? FALSE_V : phpn_int(r); }
PHPN_BUILTIN(mb_strripos) { (void)self_; int64_t r = pos_impl(argc, argv, true, true, "mb_strripos"); return r < 0 ? FALSE_V : phpn_int(r); }

static Value strstr_impl(int argc, Value *argv, bool ci, bool rev, const char *fn) {
    int e = enc_arg(argc > 3 ? ARG(3) : PHPN_NULL, fn, 4, "encoding");
    Buf h = search_form(S(ARG(0)), e, ci, false), nd = search_form(S(ARG(1)), e, ci, false);
    int64_t n = find_strpos(&h, &nd, 0, rev);
    free(h.d); free(nd.d);
    if (n < 0) return FALSE_V;
    Value enc = phpn_str_cstr(mb_names[e].name);
    bool part = argc > 2 && phpn_truthy(ARG(2));
    Value a[4] = {S(ARG(0)), phpn_int(part ? 0 : n), part ? phpn_int(n) : PHPN_NULL, enc};
    return phpn_b_mb_substr(NULL, 4, a);
}
PHPN_BUILTIN(mb_strstr) { (void)self_; return strstr_impl(argc, argv, false, false, "mb_strstr"); }
PHPN_BUILTIN(mb_stristr) { (void)self_; return strstr_impl(argc, argv, true, false, "mb_stristr"); }
PHPN_BUILTIN(mb_strrchr) { (void)self_; return strstr_impl(argc, argv, false, true, "mb_strrchr"); }
PHPN_BUILTIN(mb_strrichr) { (void)self_; return strstr_impl(argc, argv, true, true, "mb_strrichr"); }

PHPN_BUILTIN(mb_substr_count) {
    (void)self_;
    Value hs = S(ARG(0)), ns = S(ARG(1));
    if (ns.len == 0) phpn_throwf(&cls_ValueError, "mb_substr_count(): Argument #2 ($needle) must not be empty");
    int e = enc_arg(argc > 2 ? ARG(2) : PHPN_NULL, "mb_substr_count", 3, "encoding");
    Buf h = search_form(hs, e, false, true), nd = search_form(ns, e, false, true);
    if (nd.n == 0) { free(h.d); free(nd.d); phpn_throwf(&cls_ValueError, "mb_substr_count(): Argument #2 ($needle) must not be empty"); }
    int64_t n = 0, p = 0;
    while ((p = mem_find((const unsigned char *)h.d, p, (int64_t)h.n, (const unsigned char *)nd.d, nd.n)) >= 0) { n++; p += (int64_t)nd.n; }
    free(h.d); free(nd.d);
    return phpn_int(n);
}

/* ---- width */

static int cp_width(uint32_t c) {
    int lo = 0, hi = MB_WIDE_N - 1;
    while (lo <= hi) {
        int m = (lo + hi) / 2;
        if (c < mb_wide[m][0]) hi = m - 1; else if (c > mb_wide[m][1]) lo = m + 1; else return 2;
    }
    return 1;
}
static int64_t width_of(const uint32_t *a, size_t n) { int64_t w = 0; for (size_t i = 0; i < n; i++) w += cp_width(a[i]); return w; }

PHPN_BUILTIN(mb_strwidth) {
    (void)self_;
    int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_strwidth", 2, "encoding");
    Cps c = decode_v(S(ARG(0)), e);
    int64_t w = width_of(c.a, c.n);
    free(c.a);
    return phpn_int(w);
}

PHPN_BUILTIN(mb_strimwidth) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t from = phpn_to_int(ARG(1)), width = phpn_to_int(ARG(2));
    Value marker = argc > 3 ? S(ARG(3)) : phpn_str("", 0);
    int e = enc_arg(argc > 4 ? ARG(4) : PHPN_NULL, "mb_strimwidth", 5, "encoding");
    Cps c = decode_v(s, e);
    if (from != 0) {
        if (from < 0) from += (int64_t)c.n;
        if (from < 0 || from > (int64_t)c.n) { free(c.a); phpn_throwf(&cls_ValueError, "mb_strimwidth(): Argument #2 ($start) is out of range"); }
    }
    if (width < 0) {
        phpn_error(8192, "mb_strimwidth(): passing a negative integer to argument #3 ($width) is deprecated");
        width += width_of(c.a, c.n);
        if (from > 0) width -= width_of(c.a, (size_t)from);
        if (width < 0) { free(c.a); phpn_throwf(&cls_ValueError, "mb_strimwidth(): Argument #3 ($width) is out of range"); }
    }
    int64_t rest = width_of(c.a + from, c.n - (size_t)from);
    Value r;
    if (rest <= width) r = encode_v(c.a + from, c.n - (size_t)from, e);
    else {
        Cps m = decode_v(marker, e);
        int64_t mw = width_of(m.a, m.n);
        free(m.a);
        if (width <= mw) r = marker;
        else {
            int64_t avail = width - mw, w = 0;
            size_t k = (size_t)from;
            while (k < c.n && w + cp_width(c.a[k]) <= avail) { w += cp_width(c.a[k]); k++; }
            r = phpn_concat(encode_v(c.a + from, k - (size_t)from, e), marker);
        }
    }
    free(c.a);
    return r;
}

PHPN_BUILTIN(mb_str_pad) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t len = phpn_to_int(ARG(1));
    Value pad = HAS(2) ? S(ARG(2)) : phpn_str(" ", 1);
    int64_t type = HAS(3) ? phpn_to_int(ARG(3)) : 1;
    int e = enc_arg(argc > 4 ? ARG(4) : PHPN_NULL, "mb_str_pad", 5, "encoding");
    if (len < 0 || len <= mb_len(s, e)) return s;
    if (pad.len == 0) phpn_throwf(&cls_ValueError, "mb_str_pad(): Argument #3 ($pad_string) must not be empty");
    if (type < 0 || type > 2) phpn_throwf(&cls_ValueError, "mb_str_pad(): Argument #4 ($pad_type) must be STR_PAD_LEFT, STR_PAD_RIGHT, or STR_PAD_BOTH");
    if (mb_len(pad, e) == 0) phpn_throwf(&cls_ValueError, "mb_str_pad(): Argument #3 ($pad_string) must not be empty");
    Cps c = decode_v(s, e), p = decode_v(pad, e);
    if ((int64_t)c.n >= len) { free(c.a); free(p.a); return s; }
    int64_t total = len - (int64_t)c.n, left = type == 0 ? total : type == 2 ? total / 2 : 0, right = total - left;
    Cps o = {0};
    for (int64_t i = 0; i < left; i++) cps_push(&o, p.a[(size_t)i % p.n]);
    for (size_t i = 0; i < c.n; i++) cps_push(&o, c.a[i]);
    for (int64_t i = 0; i < right; i++) cps_push(&o, p.a[(size_t)i % p.n]);
    Value r = encode_v(o.a, o.n, e);
    free(c.a); free(p.a); free(o.a);
    return r;
}

/* ---- trim */

static bool is_space(uint32_t c) {
    return c == ' ' || (c >= 0x09 && c <= 0x0D) || c == 0x00 || c == 0x85 || c == 0xA0 || c == 0x1680 || (c >= 0x2000 && c <= 0x200A)
        || c == 0x2028 || c == 0x2029 || c == 0x202F || c == 0x205F || c == 0x3000 || c == 0x180E;
}
static Value trim_impl(int argc, Value *argv, int mode, const char *fn) {
    int e = enc_arg(argc > 2 ? ARG(2) : PHPN_NULL, fn, 3, "encoding");
    Cps c = decode_v(S(ARG(0)), e), set = {0};
    bool custom = argc > 1 && ARG(1).t != T_NULL;
    if (custom) set = decode_v(S(ARG(1)), e);
    #define IN_SET(x) (custom ? ({ bool f_ = false; for (size_t j_ = 0; j_ < set.n; j_++) if (set.a[j_] == (x)) { f_ = true; break; } f_; }) : is_space(x))
    size_t a = 0, b = c.n;
    if (mode != 2) while (a < b && IN_SET(c.a[a])) a++;
    if (mode != 1) while (b > a && IN_SET(c.a[b - 1])) b--;
    #undef IN_SET
    Value r = encode_v(c.a + a, b - a, e);
    free(c.a); free(set.a);
    return r;
}
PHPN_BUILTIN(mb_trim) { (void)self_; return trim_impl(argc, argv, 0, "mb_trim"); }
PHPN_BUILTIN(mb_ltrim) { (void)self_; return trim_impl(argc, argv, 1, "mb_ltrim"); }
PHPN_BUILTIN(mb_rtrim) { (void)self_; return trim_impl(argc, argv, 2, "mb_rtrim"); }

PHPN_BUILTIN(mb_strrev) { /* phpn extension */
    (void)self_; (void)argc;
    int e = internal_enc();
    Cps c = decode_v(S(ARG(0)), e);
    for (size_t i = 0; i < c.n / 2; i++) { uint32_t t = c.a[i]; c.a[i] = c.a[c.n - 1 - i]; c.a[c.n - 1 - i] = t; }
    Value r = encode_v(c.a, c.n, e);
    free(c.a);
    return r;
}

/* ---- code points */

/* the encodings mb_ord() and mb_chr() take: not BASE64, UUENCODE, HTML-ENTITIES, Quoted-Printable, UTF-7, UTF7-IMAP
   or the ISO-2022-JP family (ISO-2022-KR and HZ are taken) */
static bool unicode_kind(int e) {
    int k = mb_kinds[e].kind;
    return !(mb_kinds[e].flags & F_NOWCHAR) && k != K_HTML && k != K_UTF7 && k != K_UTF7IMAP && k != K_JV && k != K_JIS
        && k != K_2022JP && k != K_2022JP2004;
}

PHPN_BUILTIN(mb_ord) {
    (void)self_;
    Value s = S(ARG(0));
    int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_ord", 2, "encoding");
    if (s.len == 0) phpn_throwf(&cls_ValueError, "mb_ord(): Argument #1 ($string) must not be empty");
    if (!unicode_kind(e)) phpn_throwf(&cls_ValueError, "mb_ord() does not support the \"%s\" encoding", mb_names[e].name);
    Cps c = decode_v(s, e);
    uint32_t v = c.n ? c.a[0] : MB_BAD;
    free(c.a);
    return v == MB_BAD ? FALSE_V : phpn_int(v);
}

PHPN_BUILTIN(mb_chr) {
    (void)self_;
    int64_t cp = phpn_to_int(ARG(0));
    int e = enc_arg(argc > 1 ? ARG(1) : PHPN_NULL, "mb_chr", 2, "encoding");
    if (!unicode_kind(e)) phpn_throwf(&cls_ValueError, "mb_chr() does not support the \"%s\" encoding", mb_names[e].name);
    if (cp < 0 || cp > 0x10FFFF || (cp >= 0xD800 && cp <= 0xDFFF)) {
        int k = mb_kinds[e].kind;
        if (!(cp >= 0xD800 && cp <= 0xDFFF && (k == K_UCS2 || k == K_UCS2BE || k == K_UCS2LE || k == K_UCS4 || k == K_UCS4BE || k == K_UCS4LE))) return FALSE_V;
    }
    uint32_t c = (uint32_t)cp;
    if (mb_kinds[e].kind == K_7BIT && c >= 0x80 && c <= 0xFF) return phpn_str("", 0); /* as PHP */
    Buf b = {0};
    ErrMode m = {0, 0, 0};
    mb_encode_cps(e, &c, 1, &b, &m);
    if (m.errors || b.n == 0) { free(b.d); return FALSE_V; }
    return buf_value(&b);
}

/* mb_strcut of the stateful encodings, as PHP does it: the decoder takes the bytes before `start`
   (its state carries over, what it had output is dropped), then the bytes are fed one by one while
   the re-encoded and closed output still fits in the length; the first length-20 bytes go in at once.
   The decoder state after j bytes is modelled by decoding the prefix: the code points it shares with
   the whole string are out, the rest is what closing the stream adds (an error there is dropped
   from the final output). */
typedef struct { int e; const unsigned char *p; int64_t len; Cps all; size_t c0; bool drop; } Cut;
static size_t cut_prefix(Cut *c, int64_t j, Cps *t) {
    *t = (Cps){0};
    mb_decode(c->e, c->p, (size_t)j, t);
    size_t k = 0;
    while (k < t->n && k < c->all.n && t->a[k] == c->all.a[k]) k++;
    /* at the end of the string, a last error is what closing the stream reports */
    if (j == c->len && k == t->n && k > 0 && t->a[k - 1] == MB_BAD) {
        int kd = mb_kinds[c->e].kind;
        bool imap = kd == K_UTF7IMAP;
        /* except in UTF-7, where a byte that is wrong in itself is reported at once */
        if (!((kd == K_UTF7 || imap) && j > 0 && b64v(c->p[j - 1], imap) < 0 && c->p[j - 1] != (imap ? '&' : '+'))) k--;
    }
    /* what the next few bytes change was still pending (an incomplete sequence) */
    for (int64_t m = j + 1; m <= j + 4 && m < c->len && k > 0; m++) {
        Cps u = {0};
        mb_decode(c->e, c->p, (size_t)m, &u);
        size_t q = 0;
        while (q < k && q < u.n && u.a[q] == t->a[q]) q++;
        k = q;
        free(u.a);
    }
    return k;
}
static Buf cut_out(Cut *c, int64_t j, bool final) {
    Cps t;
    size_t k = cut_prefix(c, j, &t);
    size_t t_n = t.n;
    Cps seg = {0};
    for (size_t i = c->c0; i < t.n; i++) {
        if (t.a[i] == MB_BAD && (c->drop || (final && i >= k))) continue;
        if (t.a[i] == MB_BAD && i > k && t.a[i - 1] == MB_BAD) continue; /* closing the stream reports one error */
        cps_push(&seg, t.a[i]);
    }
    free(t.a);
    Buf o = {0};
    ErrMode em = {c->drop ? 0 : 1, '?', 0};
    jv_cut_kana = true;
    mb_encode_cps(c->e, seg.a, seg.n, &o, &em);
    jv_cut_kana = false;
    /* PHP's ISO-2022-KR encoder writes its header when the stream closes, even with nothing in it */
    if (final && o.n == 0 && t_n > c->c0 && mb_kinds[c->e].kind == K_2022KR) buf_put(&o, "\x1B$)C", 4);
    free(seg.a);
    return o;
}
static Value strcut_stateful(int e, const unsigned char *p, int64_t len, int64_t from, int64_t l) {
    if (l > len - from) l = len - from;
    if (l <= 0) return phpn_str("", 0);
    Cut c = {e, p, len, {0}, 0, mb_kinds[e].kind == K_JV && !strcmp(mb_names[e].name, "ISO-2022-JP")};
    mb_decode(e, p, (size_t)len, &c.all);
    Cps t;
    c.c0 = cut_prefix(&c, from, &t);
    free(t.a);
    int64_t k = 0;
    if (l >= 20) {
        Buf o = cut_out(&c, from + l - 20, false);
        if ((int64_t)o.n <= l) k = l - 20;
        free(o.d);
    }
    while (from + k < len) {
        Buf o = cut_out(&c, from + k + 1, false);
        bool fits = (int64_t)o.n <= l;
        free(o.d);
        if (!fits) break;
        k++;
    }
    Buf r = cut_out(&c, from + k, true);
    free(c.all.a);
    return buf_value(&r);
}

/* mb_strcut(string, start, length = null, encoding = null): a byte range, moved back to character boundaries */
PHPN_BUILTIN(mb_strcut) {
    (void)self_;
    Value s = S(ARG(0));
    int e = enc_arg(argc > 3 ? ARG(3) : PHPN_NULL, "mb_strcut", 4, "encoding");
    int64_t len = (int64_t)s.len, from = phpn_to_int(ARG(1));
    int64_t l = HAS(2) && ARG(2).t != T_NULL ? phpn_to_int(ARG(2)) : len;
    if (from < 0) { from += len; if (from < 0) from = 0; }
    if (l < 0) { l = len - from + l; if (l < 0) l = 0; }
    if (from > len || l == 0) return phpn_str("", 0);
    MbKind k = mb_kinds[e];
    const unsigned char *p = (const unsigned char *)s.s->data;
    /* as PHP: the encoding's own cut (UTF-8, UTF-16), fixed-width units, the lead-byte table, then decoding */
    if (k.kind == K_UTF8) {
        int64_t a = from;
        while (a > 0 && a < len && (p[a] & 0xC0) == 0x80) a--;
        int64_t b = a + l;
        if (b >= len) return phpn_str(s.s->data + a, (size_t)(len - a));
        while (b > a && (p[b] & 0xC0) == 0x80) b--;
        return phpn_str(s.s->data + a, (size_t)(b - a));
    }
    if (k.kind == K_UTF16 || k.kind == K_UTF16BE || k.kind == K_UTF16LE) {
        bool le = k.kind == K_UTF16LE;
        if (k.kind == K_UTF16) {
            if (l < 2 || len < 2) return phpn_str("", 0);
            if (p[0] == 0xFF && p[1] == 0xFE) { le = true; if (from < 2) from = 2; }
            else if (p[0] == 0xFE && p[1] == 0xFF && from < 2) from = 2;
            if (from > len) return phpn_str("", 0);
        }
        if (l > len - from) l = len - from;
        from &= ~1LL;
        l &= ~1LL;
        if (l < 2 || len - from < 2) return phpn_str("", 0);
        int64_t b = from + l;
        if (b > len) b = len;
        unsigned hi = le ? p[b - 1] : p[b - 2];
        if (hi >= 0xD8 && hi <= 0xDB) b -= 2;
        return phpn_str(s.s->data + from, (size_t)(b - from));
    }
    int unit = 0;
    switch (k.kind) {
    case K_UCS4: case K_UCS4BE: case K_UCS4LE: case K_UTF32: case K_UTF32BE: case K_UTF32LE: unit = 4; break;
    case K_UCS2: case K_UCS2BE: case K_UCS2LE: unit = 2; break;
    case K_8BIT: case K_ASCII: case K_SB: case K_7BIT: case K_UUENCODE: unit = 1; break;
    }
    if (unit) {
        int64_t a = from / unit * unit;
        if (l > len - a) l = len - a;
        return phpn_str(s.s->data + a, (size_t)(l / unit * unit));
    }
    if (mb_mblen[e] || k.kind == K_GB18030) {
        /* lead-byte lengths; GB18030 has four-byte codes, told by the second byte */
        const uint8_t *t = mb_mblen[e];
        #define CHLEN(i) (t ? (int64_t)t[p[i]] : p[i] >= 0x81 && p[i] <= 0xFE && (i) + 1 < len && p[(i) + 1] >= 0x30 && p[(i) + 1] <= 0x39 ? 4 : p[i] >= 0x81 && p[i] <= 0xFE ? 2 : 1)
        int64_t q = from, a = 0, m = 0;
        while (a < q) { m = CHLEN(a); a += m; }
        if (a > q) a -= m;
        int64_t b;
        if (k.kind == K_GB18030) {
            if (l > len - from) l = len - from;
            int64_t z = a + l;
            b = a;
            while (b < z) { m = CHLEN(b); b += m; }
            if (b > z) b -= m;
        } else if (l >= len - a) b = len;
        else {
            int64_t z = a + l;
            b = a;
            while (b < z) { m = CHLEN(b); b += m; }
            if (b > z) b -= m;
        }
        #undef CHLEN
        return phpn_str(s.s->data + a, (size_t)(b - a));
    }
    return strcut_stateful(e, p, len, from, l);
}

/* ---- numeric entities */

static Value numeric_entity(int argc, Value *argv, bool encode) {
    const char *fn = encode ? "mb_encode_numericentity" : "mb_decode_numericentity";
    int e = enc_arg(argc > 2 ? ARG(2) : PHPN_NULL, fn, 3, "encoding");
    bool hex = encode && argc > 3 && phpn_truthy(ARG(3));
    Value map = ARG(1);
    uint32_t n = map.a->count;
    if (n % 4) phpn_throwf(&cls_ValueError, "%s(): Argument #2 ($map) must have a multiple of 4 elements", fn);
    /* as PHP: the map entries are converted to integers and truncated to 32 bits */
    uint32_t *m = malloc(sizeof(uint32_t) * (n ? n : 1));
    uint32_t k = 0;
    FOREACH(map.a, x) {
        Value v = phpn_deref(x->val);
        int64_t iv = 0; double dv; bool tr;
        if (v.t == T_STRING) {
            int r = phpn_numeric(v.s->data, v.len, &iv, &dv, &tr);
            if (!r) { free(m); phpn_throwf(&cls_ValueError, "%s(): Argument #2 ($map) must only be composed of values of type int", fn); }
            iv = phpn_to_int(v);
        } else if (v.t == T_INT || v.t == T_FLOAT || v.t == T_BOOL || v.t == T_NULL) iv = phpn_to_int(v);
        else { free(m); phpn_throwf(&cls_ValueError, "%s(): Argument #2 ($map) must only be composed of values of type int", fn); }
        m[k++] = (uint32_t)iv;
    }
    Cps c = decode_v(S(ARG(0)), e), o = {0};
    if (encode) {
        for (size_t i = 0; i < c.n; i++) {
            uint32_t w = c.a[i];
            bool done = false;
            /* as PHP, an invalid sequence (0xFFFFFFFF, like libmbfl's MBFL_BAD_INPUT) is matched too */
            for (uint32_t j = 0; j + 3 < n; j += 4) {
                if (w >= m[j] && w <= m[j + 1]) {
                    uint32_t v = (w + m[j + 2]) & m[j + 3];
                    char t[32];
                    snprintf(t, sizeof t, hex ? "&#x%X;" : "&#%u;", (unsigned)v);
                    for (char *q = t; *q; q++) cps_push(&o, (uint32_t)*q);
                    done = true;
                    break;
                }
            }
            if (!done) cps_push(&o, w);
        }
    } else {
        /* ported from PHP's html_numeric_entity_decode: "&#x" takes lowercase x only; at most 8 hex
           or 10 decimal digits; decimal values that would overflow 32 bits are left alone */
        size_t i = 0;
        while (i < c.n) {
            if (c.a[i] != '&') { cps_push(&o, c.a[i++]); continue; }
            size_t p = i, p2 = i + 1;
            if (p2 < c.n && c.a[p2] == '#') {
                p2++;
                bool hx = p2 < c.n && c.a[p2] == 'x';
                if (hx) p2++;
                size_t st = p2;
                while (p2 < c.n && (hx ? (c.a[p2] < 0x80 && isxdigit((int)c.a[p2])) : (c.a[p2] >= '0' && c.a[p2] <= '9'))) p2++;
                size_t len = p2 - p;
                bool ok = hx ? len >= 4 && len <= 11 : len >= 3 && len <= 12;
                uint32_t value = 0, w = 0;
                bool hit = false;
                if (ok) {
                    for (size_t q = st; q < p2; q++) {
                        uint32_t d = c.a[q];
                        if (hx) value = value * 16 + (d <= '9' ? d - '0' : d >= 'a' ? 10 + d - 'a' : 10 + d - 'A');
                        else {
                            if (value > 0x19999999) { ok = false; break; }
                            value = value * 10 + (d - '0');
                        }
                    }
                }
                if (ok)
                    for (uint32_t q = 0; q + 3 < n; q += 4) {
                        w = value - m[q + 2];
                        if (w >= m[q] && w <= m[q + 1]) { hit = true; break; }
                    }
                if (hit) {
                    cps_push(&o, w);
                    if (p2 < c.n && c.a[p2] == ';') p2++;
                } else
                    for (size_t q = p; q < p2; q++) cps_push(&o, c.a[q]);
                i = p2;
            } else {
                cps_push(&o, '&');
                i = p2;
            }
        }
    }
    free(m);
    Value r = encode_v(o.a, o.n, e);
    free(c.a); free(o.a);
    return r;
}
PHPN_BUILTIN(mb_encode_numericentity) { (void)self_; return numeric_entity(argc, argv, true); }
PHPN_BUILTIN(mb_decode_numericentity) { (void)self_; return numeric_entity(argc, argv, false); }

/* ---- helpers for lib/mbstring.php */

/* __mb_conv(string, to, from): conversion without diagnostics (both names already valid) */
PHPN_BUILTIN(__mb_conv) {
    (void)self_; (void)argc;
    mb_init();
    Value t = S(ARG(1)), f = S(ARG(2));
    int to = mb_find(t.s->data, t.len), from = mb_find(f.s->data, f.len);
    if (to < 0 || from < 0) return S(ARG(0));
    return convert_str(S(ARG(0)), to, from);
}
/* __mb_enc(name|null): the canonical name, or false */
PHPN_BUILTIN(__mb_enc) {
    (void)self_; (void)argc;
    mb_init();
    if (ARG(0).t == T_NULL) return phpn_str_cstr(mb_names[internal_enc()].name);
    Value v = S(ARG(0));
    int e = mb_find(v.s->data, v.len);
    return e < 0 ? FALSE_V : phpn_str_cstr(mb_names[e].name);
}
/* __mb_cps(string, enc): list of code points (-1 for invalid bytes); __mb_from_cps(list, enc): the string */
PHPN_BUILTIN(__mb_cps) {
    (void)self_; (void)argc;
    mb_init();
    Value v = S(ARG(1));
    int e = mb_find(v.s->data, v.len);
    if (e < 0) e = utf8_index();
    Cps c = decode_v(S(ARG(0)), e);
    Value r = phpn_arr((uint32_t)c.n);
    for (size_t i = 0; i < c.n; i++) phpn_arr_push(r.a, phpn_int(c.a[i] == MB_BAD ? -1 : (int64_t)c.a[i]));
    free(c.a);
    return r;
}
PHPN_BUILTIN(__mb_from_cps) {
    (void)self_; (void)argc;
    mb_init();
    Value v = S(ARG(1));
    int e = mb_find(v.s->data, v.len);
    if (e < 0) e = utf8_index();
    Cps c = {0};
    FOREACH(ARG(0).a, x) { int64_t q = phpn_to_int(x->val); cps_push(&c, q < 0 ? MB_BAD : (uint32_t)q); }
    Value r = encode_v(c.a, c.n, e);
    free(c.a);
    return r;
}
/* __mb_detect(string, list, strict) */
PHPN_BUILTIN(__mb_detect) {
    (void)self_; (void)argc;
    mb_init();
    int l[MB_N_NAMES * 2];
    int n = parse_list(ARG(1), l, MB_N_NAMES * 2, "mb_convert_variables", 2, "from_encoding", false);
    int r = detect(S(ARG(0)), l, n, phpn_truthy(ARG(2)), true);
    if (r < 0 && !ini_strict()) r = detect(S(ARG(0)), l, n, false, true);
    return r < 0 ? FALSE_V : phpn_str_cstr(mb_names[r].name);
}
/* ---------------------------------------------------------------- ini settings */

/* __mb_lang(): mb_language() — the language of mbstring.language (lib/mbstring.php) */
PHPN_BUILTIN(__mb_lang) { (void)self_; (void)argc; (void)argv; return phpn_str_cstr(MB_LANGS[mb_lang].name); }

static void ini_internal_set(const char *v) {
    int e = v[0] ? mb_find(v, strlen(v)) : -1;
    if (e < 0) {
        char m[300];
        snprintf(m, sizeof m, "ini_set(): Unknown encoding \"%s\" in ini setting", v);
        phpn_error(2, m);
        e = utf8_index();
    }
    mb_internal = e;
}
/* PHP's php_get_internal_encoding(): internal_encoding, else default_charset, else UTF-8 */
static const char *ini_internal_encoding(void) {
    const char *v = phpn_ini_str("internal_encoding");
    if (!v || !v[0]) v = phpn_ini_str("default_charset");
    return v && v[0] ? v : "UTF-8";
}

/* ini_set() of an mbstring setting or of one mbstring follows (runtime/ob.c), the new value already stored: false
 * if it is refused (ini_set() then puts the old value back) */
bool phpn_mb_ini_set(const char *name, const char *v, size_t len) {
    mb_init();
    char m[400];
    if (!strcmp(name, "internal_encoding") || !strcmp(name, "default_charset") || !strcmp(name, "input_encoding")
        || !strcmp(name, "output_encoding")) {
        if (!mb_internal_set) ini_internal_set(ini_internal_encoding());
        return true;
    }
    if (!strcmp(name, "mbstring.internal_encoding")) {
        phpn_error(8192, "ini_set(): Use of mbstring.internal_encoding is deprecated");
        mb_internal_set = len > 0;
        ini_internal_set(len ? v : ini_internal_encoding());
        return true;
    }
    if (!strcmp(name, "mbstring.http_input") || !strcmp(name, "mbstring.http_output")) {
        snprintf(m, sizeof m, "ini_set(): Use of %s is deprecated", name);
        phpn_error(8192, m);
        if (!len || (len == 4 && !memcmp(v, "pass", 4))) return true;
        if (!strcmp(name, "mbstring.http_output")) return mb_find(v, len) >= 0;
        /* http_input: an encoding list, as detect_order */
    } else if (!strcmp(name, "mbstring.language")) {
        for (size_t i = 0; i < sizeof MB_LANGS / sizeof *MB_LANGS; i++)
            if (!strcasecmp(v, MB_LANGS[i].name) || !strcasecmp(v, MB_LANGS[i].code) || (MB_LANGS[i].alias && !strcasecmp(v, MB_LANGS[i].alias))) {
                mb_lang = (int)i;
                return true;
            }
        mb_lang = 1;
        return false;
    } else if (!strcmp(name, "mbstring.substitute_character")) {
        if (!strcasecmp(v, "none")) mb_subst_mode = 0;
        else if (!strcasecmp(v, "long")) mb_subst_mode = 2;
        else if (!strcasecmp(v, "entity")) mb_subst_mode = 3;
        else {
            mb_subst_mode = 1;
            if (len) {
                char *end;
                long c = strtol(v, &end, 0);
                if (!*end) mb_subst_char = (uint32_t)(int)c;
            }
        }
        return true;
    } else if (strcmp(name, "mbstring.detect_order") != 0) {
        return true;
    }
    /* mbstring.detect_order (and mbstring.http_input): a list of encodings, "auto" the language's */
    const char *p = v, *end = v + len;
    if (len > 2 && v[0] == '"' && v[len - 1] == '"') { p++; end--; }
    if (p == end) return false;
    int l[MB_N_NAMES * 2], n = 0;
    while (1) {
        const char *c = memchr(p, ',', (size_t)(end - p)), *q = c ? c : end;
        while (p < q && (*p == ' ' || *p == '\t')) p++;
        const char *r = q;
        while (r > p && (r[-1] == ' ' || r[-1] == '\t')) r--;
        size_t nl = (size_t)(r - p);
        if (nl == 4 && !strncasecmp(p, "auto", 4)) {
            n += default_detect(l + n, MB_N_NAMES * 2 - n);
        } else {
            int x = mb_find(p, nl);
            if (x < 0) {
                snprintf(m, sizeof m, "ini_set(): INI setting contains invalid encoding \"%.*s\"", (int)strnlen(p, nl), p);
                phpn_error(2, m);
                return false;
            }
            if (n < MB_N_NAMES * 2) l[n++] = x;
        }
        if (!c) break;
        p = c + 1;
    }
    if (n == 0) return false;
    if (!strcmp(name, "mbstring.detect_order")) {
        if (n > MB_N_NAMES) n = MB_N_NAMES;
        memcpy(mb_detect_list, l, sizeof(int) * (size_t)n);
        mb_detect_n = n;
    }
    return true;
}

/* __mb_illegal(): mb_get_info('illegal_chars') */
/* ---- mb_convert_variables(): the walk of lib/mbstring.php (as PHP's mb_recursive_convert_variable()) ----
 * The arrays and objects on the path of the walk are protected (as PHP's GC_PROTECT_RECURSION): one met again
 * inside itself is a recursive reference. */
static const void **mbv_path;
static uint32_t mbv_n, mbv_cap;
static const void *mbv_id(Value v) {
    v = phpn_deref(v);
    return v.t == T_ARRAY ? (const void *)v.a : v.t == T_OBJECT ? (const void *)v.o : NULL;
}
static bool mbv_push(const void *p) {
    for (uint32_t i = 0; i < mbv_n; i++) if (mbv_path[i] == p) return false;
    if (mbv_n == mbv_cap) { mbv_cap = mbv_cap ? mbv_cap * 2 : 16; mbv_path = realloc(mbv_path, mbv_cap * sizeof *mbv_path); }
    mbv_path[mbv_n++] = p;
    return true;
}
/* __mb_protect($v): the depth of the path before $v was added to it, -1 if $v is on it already */
PHPN_BUILTIN_REF(__mb_protect) {
    (void)argc; (void)argv;
    uint32_t d = mbv_n;
    const void *p = mbv_id(*ref); /* (by reference: an array passed by value would be shared, and separated later) */
    if (p && !mbv_push(p)) return phpn_int(-1);
    return phpn_int(d);
}
/* __mb_unprotect_to($depth): the path back to that depth */
PHPN_BUILTIN(__mb_unprotect_to) {
    (void)self_; (void)argc;
    int64_t d = ARG(0).t == T_INT ? ARG(0).i : 0;
    if (d >= 0 && (uint64_t)d < mbv_n) mbv_n = (uint32_t)d;
    return PHPN_NULL;
}

/* a slot that is a reference to a string becomes a plain string (as PHP replaces the converted entry itself, the
 * reference is not written through: bug #26639) */
static void mbv_unref_slot(Value *slot, const PPropInfo *p) {
    if (slot->t != T_REF || slot->p->t != T_STRING) return;
    PBox *b = phpn_box_of(slot->p);
    Value v = *slot->p;
    if (b) { phpn_box_del_ty(b, p); b->rc--; }
    *slot = v;
}
/* __mb_unref_strs(&$array): separates the array, its references to strings become plain strings; gives its keys
 * (array_keys($array) would share the array, so that the next write separates it again) */
PHPN_BUILTIN_REF(__mb_unref_strs) {
    (void)argc; (void)argv;
    if (ref->t != T_ARRAY) return phpn_arr(0);
    phpn_sep(ref);
    PArr *a = ref->a;
    Value keys = phpn_arr(a->count);
    for (uint32_t i = 0; i < a->used; i++) if (a->e[i].key.t != T_UNDEF) {
        mbv_unref_slot(&a->e[i].val, NULL);
        phpn_arr_push(keys.a, phpn_copy(a->e[i].key));
    }
    return keys;
}
/* __mb_unref_props($object): the same for the properties of an object */
PHPN_BUILTIN(__mb_unref_props) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_OBJECT) return PHPN_NULL;
    PObj *o = ARG(0).o;
    if (o->lazy) return PHPN_NULL;
    for (int i = 0; i < o->cls->n_props; i++) mbv_unref_slot(&o->props[i], o->cls->props[i].ty ? &o->cls->props[i] : NULL);
    if (o->dyn) {
        if (o->dyn->rc > 1) { o->dyn->rc--; o->dyn = phpn_arr_dup(o->dyn); }
        for (uint32_t i = 0; i < o->dyn->used; i++) if (o->dyn->e[i].key.t != T_UNDEF) mbv_unref_slot(&o->dyn->e[i].val, NULL);
    }
    return PHPN_NULL;
}

/* mb_recursive_find_strings(): the strings of a value appended to b; false for a recursive reference */
static bool mbv_collect(Value v, Buf *b) {
    v = phpn_deref(v);
    if (v.t == T_STRING) { buf_put(b, v.s->data, v.len); return true; }
    if (v.t != T_ARRAY && v.t != T_OBJECT) return true;
    const void *id = mbv_id(v);
    if (!mbv_push(id)) return false;
    uint32_t d = mbv_n;
    bool ok = true;
    if (v.t == T_ARRAY) {
        PArr *a = v.a;
        for (uint32_t i = 0; ok && i < a->used; i++) if (a->e[i].key.t != T_UNDEF) ok = mbv_collect(a->e[i].val, b);
    } else {
        PObj *o = v.o->lazy ? NULL : v.o;
        if (o) {
            for (int i = 0; ok && i < o->cls->n_props; i++) if (!(o->cls->props[i].pflags & PF_VIRTUAL)) ok = mbv_collect(o->props[i], b);
            if (o->dyn) for (uint32_t i = 0; ok && i < o->dyn->used; i++) if (o->dyn->e[i].key.t != T_UNDEF) ok = mbv_collect(o->dyn->e[i].val, b);
        }
    }
    mbv_n = d - 1;
    return ok;
}
/* __mb_collect(array $vars): the strings of the values joined, false for a recursive reference */
PHPN_BUILTIN(__mb_collect) {
    (void)self_; (void)argc;
    Buf b = {0};
    mbv_n = 0;
    bool ok = true;
    if (ARG(0).t == T_ARRAY) {
        PArr *a = ARG(0).a;
        for (uint32_t i = 0; ok && i < a->used; i++) if (a->e[i].key.t != T_UNDEF) ok = mbv_collect(a->e[i].val, &b);
    }
    mbv_n = 0;
    Value r = ok ? phpn_str(b.d ? b.d : "", b.n) : FALSE_V;
    free(b.d);
    return r;
}

PHPN_BUILTIN(__mb_illegal) { (void)self_; (void)argc; (void)argv; return phpn_int(mb_illegal_chars); }
/* __mb_width(cp) */
PHPN_BUILTIN(__mb_width) { (void)self_; (void)argc; return phpn_int(cp_width((uint32_t)phpn_to_int(ARG(0)))); }
