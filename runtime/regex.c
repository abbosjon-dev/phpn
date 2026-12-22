/* phpn: preg_* functions (based on PCRE2, same syntax as PHP) */
#include "phpn.h"

#ifdef PHPN_NO_PCRE
#define NOT_AVAILABLE(name) \
    PHPN_BUILTIN(name) { (void)self_; (void)argc; (void)argv; phpn_throwf(&cls_Error, #name "(): PCRE is not available in this build"); }
#define NOT_AVAILABLE_REF(name) \
    PHPN_BUILTIN_REF(name) { (void)ref; (void)argc; (void)argv; phpn_throwf(&cls_Error, #name "(): PCRE is not available in this build"); }
NOT_AVAILABLE_REF(preg_match)
NOT_AVAILABLE_REF(preg_match_all)
NOT_AVAILABLE(preg_replace)
NOT_AVAILABLE(preg_replace_callback)
NOT_AVAILABLE(preg_split)
NOT_AVAILABLE(preg_quote)
NOT_AVAILABLE(preg_grep)
#else

#define PCRE2_CODE_UNIT_WIDTH 8
#include <pcre2.h>
#include <stdlib.h>

#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
/* the elements of an array (one with references: a copy with plain values; see phpn_arr_plain) */
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

enum { PREG_PATTERN_ORDER = 1, PREG_SET_ORDER = 2, PREG_OFFSET_CAPTURE = 256, PREG_UNMATCHED_AS_NULL = 512,
       PREG_SPLIT_NO_EMPTY = 1, PREG_SPLIT_DELIM_CAPTURE = 2, PREG_SPLIT_OFFSET_CAPTURE = 4 };

typedef struct {
    char *key;
    size_t klen;
    pcre2_code *code;
    uint32_t ncap;
    bool utf;
    /* named groups: index -> name */
    char **names;
    bool jit;               /* JIT-compiled: pcre2_jit_match can be called directly */
    pcre2_match_data *md;   /* reused by the functions that run no PHP code while they use it (not preg_replace_callback) */
    pcre2_match_data *cb_md; /* a spare one for preg_replace_callback: taken while in use, so a nested call allocates its own */
    Value *name_keys;       /* the named groups' names as PHP strings (created once) */
    /* fast path for simple patterns, matched without PCRE2 (see analyze_simple): */
    uint8_t simple;         /* SIMPLE_LITERAL / SIMPLE_CLASS / 0 */
    bool plus;              /* SIMPLE_CLASS: one or more (else exactly one) */
    char *lit;              /* SIMPLE_LITERAL: the bytes */
    size_t lit_len;
    uint64_t set[4];        /* SIMPLE_CLASS: the bytes in the class */
} Regex;

enum { SIMPLE_LITERAL = 1, SIMPLE_CLASS };

/* compiled patterns: 1024 entries in sets of 4 (a pattern can sit in any slot of its set; the least recently used
 * one is replaced). It used to be one slot per hash value, so two patterns used in turn whose hashes collided
 * (likely with a hundred patterns in 512 slots) were compiled and JIT-compiled again on every call. A replaced
 * entry is not freed: a preg_* call further up the stack (a preg_replace_callback whose callback uses other
 * patterns) may still be using it. */
#define CACHE_SIZE 1024
#define CACHE_WAYS 4
static Regex *cache[CACHE_SIZE];
static uint32_t cache_used[CACHE_SIZE]; /* "time" of the last use, for the replacement */
static uint32_t cache_clock;

static uint64_t hashb(const char *s, size_t n) {
    uint64_t h = 1469598103934665603ULL;
    for (size_t i = 0; i < n; i++) { h ^= (unsigned char)s[i]; h *= 1099511628211ULL; }
    return h;
}

/* compile "/pattern/flags" (with a cache) */
/* preg_last_error(): PREG_NO_ERROR, INTERNAL (bad pattern), BACKTRACK_LIMIT, RECURSION_LIMIT, BAD_UTF8, BAD_UTF8_OFFSET, JIT_STACKLIMIT */
static int preg_err;
static Regex *compile_(Value pat, const char *fn);
static Regex *compile(Value pat, const char *fn) {
    preg_err = 0;
    Regex *r = compile_(pat, fn);
    if (!r) preg_err = 1;
    return r;
}
PHPN_BUILTIN(preg_last_error) { (void)self_; (void)argc; (void)argv; return phpn_int(preg_err); }
PHPN_BUILTIN(preg_last_error_msg) {
    (void)self_; (void)argc; (void)argv;
    static const char *msgs[] = {"No error", "Internal error", "Backtrack limit exhausted", "Recursion limit exhausted",
        "Malformed UTF-8 characters, possibly incorrectly encoded", "The offset did not correspond to the beginning of a valid UTF-8 code point",
        "JIT stack limit exhausted"};
    return phpn_str_cstr(msgs[preg_err >= 0 && preg_err <= 6 ? preg_err : 1]);
}

/* ---- simple patterns ----
 * A pattern that is only a literal string ("/, /", "/foo\.php/", a preg_quote()d string) or one character class
 * with an optional + ("/\s+/", "/[,;]/", "/[\s\/?=]+/") is matched with memchr/memcmp and a byte table instead
 * of PCRE2: no match setup per call, which is most of the cost for short matches in a loop (preg_split,
 * preg_match_all, preg_replace). Anything else (other syntax, flags other than m s D n, i on literals, Unicode
 * classes with /u) goes to PCRE2 as before. Matches never start in the middle of a UTF-8 character: a literal
 * starts with its own first byte, and a /u class must be ASCII and not negated. */
static bool is_alnum_c(unsigned char c) { return (c >= '0' && c <= '9') || (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z'); }
static void set_add(uint64_t *set, unsigned c) { set[c >> 6] |= 1ULL << (c & 63); }
static bool set_has(const uint64_t *set, unsigned c) { return (set[c >> 6] >> (c & 63)) & 1; }

/* \s \d \w and their negations (ASCII: PCRE2's default tables without UCP) into set; false for other escapes */
static bool add_class_escape(uint64_t *set, char e) {
    uint64_t t[4] = {0};
    switch (e | 0x20) {
    case 's': for (unsigned c = 9; c <= 13; c++) set_add(t, c); set_add(t, ' '); break;
    case 'd': for (unsigned c = '0'; c <= '9'; c++) set_add(t, c); break;
    case 'w':
        for (unsigned c = 0; c < 128; c++) if (is_alnum_c((unsigned char)c) || c == '_') set_add(t, c);
        break;
    default: return false;
    }
    bool neg = e >= 'A' && e <= 'Z';
    for (int k = 0; k < 4; k++) set[k] |= neg ? ~t[k] : t[k];
    return true;
}

/* one escaped character that stands for itself (or \n \t \r \f); -1 for anything else */
static int escaped_char(char e) {
    switch (e) {
    case 'n': return '\n';
    case 't': return '\t';
    case 'r': return '\r';
    case 'f': return '\f';
    }
    unsigned char u = (unsigned char)e;
    return u < 128 && !is_alnum_c(u) && u > ' ' ? u : -1;
}

/* /i: without /u PCRE2 folds ASCII letters only; with /u the class is ASCII, but k and s also match non-ASCII
 * characters (U+212A, U+017F): those stay with PCRE2 */
static bool fold_case(uint64_t *set, bool icase, bool utf) {
    if (!icase) return true;
    for (unsigned x = 'A'; x <= 'Z'; x++) {
        if (!set_has(set, x) && !set_has(set, x | 0x20)) continue;
        if (utf && (x == 'K' || x == 'S')) return false;
        set_add(set, x);
        set_add(set, x | 0x20);
    }
    return true;
}

static void analyze_simple(Regex *c, const char *p, size_t n, uint32_t opts) {
    bool utf = opts & PCRE2_UTF, icase = opts & PCRE2_CASELESS;
    if (opts & ~(uint32_t)(PCRE2_MULTILINE | PCRE2_DOTALL | PCRE2_DOLLAR_ENDONLY | PCRE2_NO_AUTO_CAPTURE | PCRE2_UTF | PCRE2_UCP | PCRE2_CASELESS)) return;
    if (n == 0 || c->ncap) return;
    /* a literal: every character stands for itself */
    if (!icase) {
        char *buf = malloc(n);
        size_t k = 0, i = 0;
        for (; i < n; i++) {
            unsigned char ch = (unsigned char)p[i];
            if (ch == '\\') {
                if (i + 1 >= n) break;
                int e = escaped_char(p[++i]);
                if (e < 0) break;
                buf[k++] = (char)e;
            } else if (strchr("^$.[]|()?*+{}", ch) || ch == 0) break;
            else buf[k++] = (char)ch;
        }
        if (i == n && k > 0) { c->simple = SIMPLE_LITERAL; c->lit = buf; c->lit_len = k; return; }
        free(buf);
    }
    /* one character class (or escape, or character) with an optional + */
    uint64_t set[4] = {0};
    size_t i = 0;
    bool neg_done = false;
    if (p[0] == '[') {
        bool neg = false;
        i = 1;
        if (i < n && p[i] == '^') { neg = true; i++; }
        bool first = true;
        for (;;) {
            if (i >= n) return;
            unsigned char ch = (unsigned char)p[i];
            if (ch == ']' && !first) { i++; break; }
            first = false;
            int lo;
            if (ch == '\\') {
                if (i + 1 >= n) return;
                char e = p[i + 1];
                i += 2;
                if ((e | 0x20) == 's' || (e | 0x20) == 'd' || (e | 0x20) == 'w') {
                    if (utf) return; /* /u: Unicode classes */
                    add_class_escape(set, e);
                    continue;
                }
                if ((lo = escaped_char(e)) < 0) return;
            } else {
                if (ch == '[' && i + 1 < n && (p[i + 1] == ':' || p[i + 1] == '.' || p[i + 1] == '=')) return;
                lo = ch;
                i++;
            }
            if (i + 1 < n && p[i] == '-' && p[i + 1] != ']') { /* a range */
                unsigned char hc = (unsigned char)p[i + 1];
                int hi;
                if (hc == '\\') {
                    if (i + 2 >= n || (hi = escaped_char(p[i + 2])) < 0) return;
                    i += 3;
                } else if (hc == '[') return;
                else { hi = hc; i += 2; }
                if (hi < lo) return;
                if (utf && hi >= 0x80) return;
                for (int x = lo; x <= hi; x++) set_add(set, (unsigned)x);
                continue;
            }
            if (utf && lo >= 0x80) return;
            set_add(set, (unsigned)lo);
        }
        if (!fold_case(set, icase, utf)) return; /* before the negation: [^a] with /i excludes A too */
        neg_done = true;
        if (neg) {
            if (utf) return;
            for (int k = 0; k < 4; k++) set[k] = ~set[k];
        }
    } else if (p[0] == '\\') {
        if (n < 2) return;
        char e = p[1];
        i = 2;
        if ((e | 0x20) == 's' || (e | 0x20) == 'd' || (e | 0x20) == 'w') {
            if (utf) return;
            add_class_escape(set, e);
        } else {
            int x = escaped_char(e);
            if (x < 0) return;
            set_add(set, (unsigned)x);
        }
    } else {
        unsigned char ch = (unsigned char)p[0];
        if (strchr("^$.[]|()?*+{}", ch) || ch == 0 || (utf && ch >= 0x80)) return;
        set_add(set, ch);
        i = 1;
    }
    bool plus = false;
    if (i < n && p[i] == '+') { plus = true; i++; }
    if (i != n) return;
    if (!neg_done && !fold_case(set, icase, utf)) return;
    memcpy(c->set, set, sizeof set);
    c->plus = plus;
    c->simple = SIMPLE_CLASS;
}

/* the fast-path match from off: leftmost, then longest for "+"; fills m->ov like PCRE2 would */
static int run_simple(Regex *re, const char *s, size_t len, size_t off, PCRE2_SIZE *ov) {
    if (re->simple == SIMPLE_LITERAL) {
        size_t ln = re->lit_len;
        const char *lit = re->lit;
        if (len - off < ln) return PCRE2_ERROR_NOMATCH;
        const char *p = s + off, *last = s + len - ln;
        while (p <= last) {
            p = memchr(p, lit[0], (size_t)(last - p) + 1);
            if (!p) return PCRE2_ERROR_NOMATCH;
            if (memcmp(p + 1, lit + 1, ln - 1) == 0) {
                ov[0] = (PCRE2_SIZE)(p - s);
                ov[1] = ov[0] + ln;
                return 1;
            }
            p++;
        }
        return PCRE2_ERROR_NOMATCH;
    }
    const uint64_t *set = re->set;
    const unsigned char *u = (const unsigned char *)s;
    size_t i = off;
    while (i < len && !set_has(set, u[i])) i++;
    if (i >= len) return PCRE2_ERROR_NOMATCH;
    size_t e = i + 1;
    if (re->plus) while (e < len && set_has(set, u[e])) e++;
    ov[0] = i;
    ov[1] = e;
    return 1;
}

/* strict UTF-8 as PCRE2 checks it (no overlong forms, surrogates or code points above U+10FFFF) */
static bool utf8_valid(const unsigned char *s, size_t n) {
    size_t i = 0;
    while (i < n) {
        if (i + 8 <= n) {
            uint64_t w;
            memcpy(&w, s + i, 8);
            if (!(w & 0x8080808080808080ULL)) { i += 8; continue; }
        }
        unsigned c = s[i];
        if (c < 0x80) { i++; continue; }
        if (c < 0xC2) return false;
        if (c < 0xE0) {
            if (i + 1 >= n || (s[i + 1] & 0xC0) != 0x80) return false;
            i += 2;
            continue;
        }
        if (c < 0xF0) {
            if (i + 2 >= n || (s[i + 1] & 0xC0) != 0x80 || (s[i + 2] & 0xC0) != 0x80) return false;
            if ((c == 0xE0 && s[i + 1] < 0xA0) || (c == 0xED && s[i + 1] >= 0xA0)) return false;
            i += 3;
            continue;
        }
        if (c < 0xF5) {
            if (i + 3 >= n || (s[i + 1] & 0xC0) != 0x80 || (s[i + 2] & 0xC0) != 0x80 || (s[i + 3] & 0xC0) != 0x80) return false;
            if ((c == 0xF0 && s[i + 1] < 0x90) || (c == 0xF4 && s[i + 1] >= 0x90)) return false;
            i += 4;
            continue;
        }
        return false;
    }
    return true;
}

static Regex *compile_(Value pat, const char *fn) {
    static Regex *last; /* the same pattern as the previous call (a loop): no hashing */
    pat = S(pat);
    if (last && last->klen == pat.len && memcmp(last->key, pat.s->data, pat.len) == 0) return last;
    size_t set = (size_t)(hashb(pat.s->data, pat.len) % (CACHE_SIZE / CACHE_WAYS)) * CACHE_WAYS, h = set;
    for (size_t k = set; k < set + CACHE_WAYS; k++) {
        Regex *c = cache[k];
        if (c && c->klen == pat.len && memcmp(c->key, pat.s->data, pat.len) == 0) {
            cache_used[k] = ++cache_clock;
            return last = c;
        }
        if (!c) { h = k; break; }                        /* a free slot (the set fills up from its start) */
        if (cache_used[k] < cache_used[h]) h = k;         /* else: the least recently used */
    }
    Regex *c;

    const char *p = pat.s->data;
    size_t n = pat.len, i = 0;
    while (i < n && (p[i] == ' ' || p[i] == '\t' || p[i] == '\n' || p[i] == '\r')) i++;
    if (i >= n) { phpn_warn("%s(): Empty regular expression", fn); return NULL; }
    char d = p[i];
    if ((d >= 'a' && d <= 'z') || (d >= 'A' && d <= 'Z') || (d >= '0' && d <= '9') || d == '\\') {
        phpn_warn("%s(): Delimiter must not be alphanumeric, backslash, or NUL", fn);
        return NULL;
    }
    char end = d == '(' ? ')' : d == '[' ? ']' : d == '{' ? '}' : d == '<' ? '>' : d;
    size_t start = ++i;
    int depth = 1;
    while (i < n) {
        if (p[i] == '\\' && i + 1 < n) { i += 2; continue; }
        if (end != d && p[i] == d) depth++;
        else if (p[i] == end && --depth == 0) break;
        i++;
    }
    if (i >= n) { phpn_warn("%s(): No ending delimiter '%c' found", fn, end); return NULL; }
    size_t plen = i - start;
    uint32_t opts = 0;
    bool utf = false;
    for (size_t k = i + 1; k < n; k++) {
        switch (p[k]) {
        case 'i': opts |= PCRE2_CASELESS; break;
        case 'm': opts |= PCRE2_MULTILINE; break;
        case 's': opts |= PCRE2_DOTALL; break;
        case 'x': opts |= PCRE2_EXTENDED; break;
        case 'u': opts |= PCRE2_UTF | PCRE2_UCP; utf = true; break;
        case 'U': opts |= PCRE2_UNGREEDY; break;
        case 'D': opts |= PCRE2_DOLLAR_ENDONLY; break;
        case 'A': opts |= PCRE2_ANCHORED; break;
        case 'n': opts |= PCRE2_NO_AUTO_CAPTURE; break;
        case 'J': opts |= PCRE2_DUPNAMES; break;
        case 'S': case 'X': break; /* no effect with PCRE2, as in PHP */
        case '\n': case '\r': case ' ': break;
        default: phpn_warn("%s(): Unknown modifier '%c'", fn, p[k]); return NULL;
        }
    }
    int err;
    PCRE2_SIZE eoff;
    pcre2_code *code = pcre2_compile((PCRE2_SPTR)(p + start), plen, opts, &err, &eoff, NULL);
    if (!code) {
        PCRE2_UCHAR msg[256];
        pcre2_get_error_message(err, msg, sizeof msg);
        phpn_warn("%s(): Compilation failed: %s at offset %zu", fn, (char *)msg, (size_t)eoff);
        return NULL;
    }
    int jit_rc = pcre2_jit_compile(code, PCRE2_JIT_COMPLETE);
    c = calloc(1, sizeof(Regex));
    c->jit = jit_rc == 0;
    c->key = malloc(pat.len);
    memcpy(c->key, pat.s->data, pat.len);
    c->klen = pat.len;
    c->code = code;
    c->utf = utf;
    pcre2_pattern_info(code, PCRE2_INFO_CAPTURECOUNT, &c->ncap);
    c->names = calloc(c->ncap + 1, sizeof(char *));
    uint32_t namecount, entsize;
    PCRE2_SPTR table;
    pcre2_pattern_info(code, PCRE2_INFO_NAMECOUNT, &namecount);
    pcre2_pattern_info(code, PCRE2_INFO_NAMEENTRYSIZE, &entsize);
    pcre2_pattern_info(code, PCRE2_INFO_NAMETABLE, &table);
    for (uint32_t k = 0; k < namecount; k++) {
        const unsigned char *e = table + k * entsize;
        uint32_t idx = (uint32_t)e[0] << 8 | e[1];
        if (idx <= c->ncap) c->names[idx] = strdup((const char *)e + 2);
    }
    analyze_simple(c, p + start, plen, opts);
    cache[h] = c;
    cache_used[h] = ++cache_clock;
    return last = c;
}

/* utf: the subject's UTF-8 validity, checked once per subject (0 not yet, 1 valid, 2 invalid). PCRE2 checks the
 * rest of the subject from the start offset on every call, which made preg_match_all/preg_replace/preg_split with
 * /u quadratic in the subject length; once the subject is known to be valid, later calls skip the check (as PHP
 * does) and can use the JIT directly. sov: the ovector of a fast-path match. */
typedef struct { pcre2_match_data *md; PCRE2_SIZE *ov; int rc; int utf; PCRE2_SIZE sov[2]; } Match;

/* one JIT stack for all matches (like PHP: 32 KB growing to 192 KB). Without it pcre2 puts a 32 KB stack on the
 * machine stack for every match, which costs time and fails on patterns that need more */
static pcre2_match_context *match_ctx(void) {
    static pcre2_match_context *ctx;
    static bool tried;
    if (!tried) {
        tried = true;
        ctx = pcre2_match_context_create(NULL);
        pcre2_jit_stack *js = pcre2_jit_stack_create(32 * 1024, 192 * 1024, NULL);
        if (ctx && js) pcre2_jit_stack_assign(ctx, NULL, js);
    }
    return ctx;
}

/* the name of group g as a PHP string (only called when re->names[g] is set) */
static Value name_key(Regex *re, uint32_t g) {
    if (!re->name_keys) {
        re->name_keys = calloc(re->ncap + 1, sizeof(Value));
        phpn_gc_add_root(re->name_keys, (re->ncap + 1) * sizeof(Value)); /* Regex entries live for the whole program */
        for (uint32_t k = 0; k <= re->ncap; k++)
            if (re->names[k]) re->name_keys[k] = phpn_str_cstr(re->names[k]);
    }
    return re->name_keys[g];
}

/* the Regex's own match data (see Regex.md) */
static pcre2_match_data *shared_md(Regex *re) {
    if (!re->md) re->md = pcre2_match_data_create_from_pattern(re->code, NULL);
    return re->md;
}

static int run(Regex *re, Value subj, size_t off, uint32_t opts, Match *m) {
    /* trusted: no UTF-8 check needed (a /u pattern on a subject already found valid, from a character boundary;
     * an invalid subject or offset goes through pcre2_match, which reports the error) */
    bool trusted = true;
    if (re->utf) {
        if (!m->utf) m->utf = utf8_valid((const unsigned char *)subj.s->data, subj.len) ? 1 : 2;
        trusted = m->utf == 1 && (off >= subj.len || ((unsigned char)subj.s->data[off] & 0xC0) != 0x80);
    }
    if (re->simple && trusted && !(opts & PCRE2_ANCHORED)) {
        m->ov = m->sov;
        return m->rc = run_simple(re, subj.s->data, subj.len, off, m->sov);
    }
    if (!m->md) m->md = pcre2_match_data_create_from_pattern(re->code, NULL);
    /* pcre2_jit_match skips pcre2_match's checks (so only for trusted subjects); PCRE2_ANCHORED (retry after an
     * empty match) is not a JIT match option */
    pcre2_match_context *ctx = match_ctx();
    if (re->jit && trusted && !(opts & PCRE2_ANCHORED))
        m->rc = pcre2_jit_match(re->code, (PCRE2_SPTR)subj.s->data, subj.len, off, opts, m->md, ctx);
    else
        m->rc = pcre2_match(re->code, (PCRE2_SPTR)subj.s->data, subj.len, off, opts | (trusted && re->utf ? PCRE2_NO_UTF_CHECK : 0), m->md, ctx);
    m->ov = pcre2_get_ovector_pointer(m->md);
    if (m->rc < -1) {
        preg_err = m->rc == PCRE2_ERROR_MATCHLIMIT ? 2 : m->rc == PCRE2_ERROR_DEPTHLIMIT ? 3 : m->rc == PCRE2_ERROR_BADUTFOFFSET ? 5
                 : m->rc == PCRE2_ERROR_JIT_STACKLIMIT ? 6 : (m->rc <= PCRE2_ERROR_UTF8_ERR1 && m->rc >= PCRE2_ERROR_UTF8_ERR21) ? 4 : 1;
        /* like PHP: no warning, the code is available through preg_last_error() */
        return -2;
    }
    return m->rc;
}

/* a single group value (with OFFSET_CAPTURE / UNMATCHED_AS_NULL) */
static Value group_val(Value subj, Match *m, uint32_t g, int64_t flags) {
    PCRE2_SIZE s = m->ov[2 * g], e = m->ov[2 * g + 1];
    Value v;
    bool unset = s == PCRE2_UNSET || (int)g >= m->rc;
    if (unset) v = (flags & PREG_UNMATCHED_AS_NULL) ? PHPN_NULL : phpn_str("", 0);
    else v = phpn_str(subj.s->data + s, e - s);
    if (flags & PREG_OFFSET_CAPTURE) {
        Value pair = phpn_arr(2);
        phpn_arr_push(pair.a, v);
        phpn_arr_push(pair.a, phpn_int(unset ? -1 : (int64_t)s));
        return pair;
    }
    return v;
}

/* PHP: trailing unmatched groups are dropped (unless UNMATCHED_AS_NULL) */
static Value match_array(Regex *re, Value subj, Match *m, int64_t flags) {
    Value arr = phpn_arr(re->ncap + 1);
    uint32_t last = re->ncap;
    if (!(flags & PREG_UNMATCHED_AS_NULL)) {
        last = (uint32_t)(m->rc > 0 ? m->rc - 1 : 0);
    }
    for (uint32_t g = 0; g <= last; g++) {
        Value v = group_val(subj, m, g, flags);
        /* as PHP: with duplicate names (J), an unmatched group does not replace the value of a matched one */
        if (re->names[g]) {
            bool unset = m->ov[2 * g] == PCRE2_UNSET || (int)g >= m->rc;
            Value k = name_key(re, g);
            if (!unset || !phpn_arr_lookup(arr.a, k)) phpn_arr_set(arr.a, k, v);
        }
        if (arr.a->packed) phpn_arr_push(arr.a, phpn_copy(v)); /* no named groups so far: keys 0, 1, 2... */
        else phpn_arr_set(arr.a, phpn_int(g), phpn_copy(v));
    }
    return arr;
}

static size_t advance(Regex *re, Value subj, size_t pos) {
    pos++;
    if (re->utf) while (pos < subj.len && ((unsigned char)subj.s->data[pos] & 0xC0) == 0x80) pos++;
    return pos;
}

PHPN_BUILTIN_REF(preg_match) {
    Regex *re = compile(argv[0], "preg_match");
    if (!re) return phpn_bool(false);
    Value subj = S(argv[1]);
    int64_t flags = argc > 2 ? phpn_to_int(argv[2]) : 0;
    int64_t off = argc > 3 ? phpn_to_int(argv[3]) : 0;
    if (off < 0) { off += subj.len; if (off < 0) off = 0; }
    if (off > (int64_t)subj.len) { if (ref) phpn_assign(ref, phpn_arr(1)); return phpn_bool(false); }
    Match m = {shared_md(re), NULL, 0};
    int rc = run(re, subj, (size_t)off, 0, &m);
    if (rc == -2) { if (ref) phpn_assign(ref, phpn_arr(1)); return phpn_bool(false); } /* like PHP: $matches = [] */
    if (!ref) return phpn_int(rc >= 0); /* preg_match($p, $s) without $matches (ref is NULL): no array to build */
    if (rc < 0) { phpn_assign(ref, phpn_arr(1)); return phpn_int(0); }
    phpn_assign(ref, match_array(re, subj, &m, flags));
    return phpn_int(1);
}

PHPN_BUILTIN_REF(preg_match_all) {
    Regex *re = compile(argv[0], "preg_match_all");
    if (!re) return phpn_bool(false);
    Value subj = S(argv[1]);
    int64_t flags = argc > 2 && argv[2].t != T_NULL ? phpn_to_int(argv[2]) : 0;
    bool set_order = flags & PREG_SET_ORDER;
    int64_t off = argc > 3 ? phpn_to_int(argv[3]) : 0;
    Match m = {shared_md(re), NULL, 0};
    if (!ref) set_order = true; /* only counting: set order without building the match arrays */
    Value result = ref ? phpn_arr(8) : PHPN_NULL;
    /* PATTERN_ORDER: an array per group (gnamed/gnum: those arrays, filled directly; nothing else holds them meanwhile) */
    PArr *gsmall[2 * 16], **gnamed = NULL, **gnum = NULL;
    if (!set_order) {
        gnamed = re->ncap < 16 ? gsmall : malloc(sizeof(PArr *) * 2 * (re->ncap + 1));
        gnum = gnamed + re->ncap + 1;
        for (uint32_t g = 0; g <= re->ncap; g++) {
            gnamed[g] = NULL;
            if (re->names[g]) { Value a = phpn_arr(8); gnamed[g] = a.a; phpn_arr_set(result.a, name_key(re, g), a); }
            Value a = phpn_arr(8);
            gnum[g] = a.a;
            phpn_arr_set(result.a, phpn_int(g), a);
        }
    }
    size_t pos = (size_t)(off < 0 ? 0 : off);
    int64_t count = 0;
    uint32_t extra = 0;
    bool failed = false;
    while (pos <= subj.len) {
        int rc = run(re, subj, pos, extra, &m);
        if (rc == PCRE2_ERROR_NOMATCH && extra) { extra = 0; pos = advance(re, subj, pos); continue; }
        if (rc < 0) { failed = rc == -2; break; }
        count++;
        if (!ref) {
        } else if (set_order) {
            phpn_arr_push(result.a, match_array(re, subj, &m, flags));
        } else {
            for (uint32_t g = 0; g <= re->ncap; g++) {
                Value v = group_val(subj, &m, g, flags);
                if (gnamed[g]) phpn_arr_push(gnamed[g], v);
                phpn_arr_push(gnum[g], phpn_copy(v));
            }
        }
        size_t s = m.ov[0], e = m.ov[1];
        if (e == s) { pos = e; extra = PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED; }
        else { pos = e; extra = 0; }
        if (pos >= subj.len && e == s && extra) break;
    }
    if (gnamed && gnamed != gsmall) free(gnamed);
    if (ref) phpn_assign(ref, result);
    return failed ? phpn_bool(false) : phpn_int(count);
}

/* replacement string: $1, ${1}, \1 */
static void append_replacement(Value *out, Value rep, Value subj, Match *m) {
    const char *r = rep.s->data;
    uint32_t n = rep.len, i = 0, run = 0;
    while (i < n) {
        char c = r[i];
        if ((c == '$' || c == '\\') && i + 1 < n) {
            uint32_t j = i + 1;
            bool brace = c == '$' && r[j] == '{';
            if (brace) j++;
            if (j < n && r[j] >= '0' && r[j] <= '9') {
                int g = r[j++] - '0';
                if (j < n && r[j] >= '0' && r[j] <= '9') g = g * 10 + (r[j++] - '0');
                if (brace) { if (j < n && r[j] == '}') j++; else { i++; continue; } }
                phpn_str_append_own(out, r + run, i - run);
                if (g < m->rc && m->ov[2 * g] != PCRE2_UNSET)
                    phpn_str_append_own(out, subj.s->data + m->ov[2 * g], m->ov[2 * g + 1] - m->ov[2 * g]);
                i = run = j;
                continue;
            }
            if (c == '\\' && r[j] == '\\') { phpn_str_append_own(out, r + run, i - run + 1); i = run = j + 1; continue; }
        }
        i++;
    }
    phpn_str_append_own(out, r + run, n - run);
}

static int64_t preg_cb_flags; /* preg_replace_callback*()'s $flags (PREG_OFFSET_CAPTURE, PREG_UNMATCHED_AS_NULL) */

/* replace in one string with one pattern; a callback if cb != NULL */
static Value replace_one(Regex *re, Value subj, Value rep, PCallable *cb, int64_t limit, int64_t *count) {
    /* without a callback no PHP code runs: the shared match data; with one, the spare (or a new one when a callback
     * re-enters with the same pattern) */
    Match m = {0};
    bool own_cb_md = false;
    if (!cb) m.md = shared_md(re);
    else if (re->cb_md) { m.md = re->cb_md; re->cb_md = NULL; own_cb_md = true; }
    Value out = phpn_str("", 0);
    size_t pos = 0, last = 0;
    uint32_t extra = 0;
    int64_t done = 0;
    bool failed = false;
    while (pos <= subj.len && (limit < 0 || done < limit)) {
        int rc = run(re, subj, pos, extra, &m);
        if (rc == PCRE2_ERROR_NOMATCH && extra) {
            extra = 0;
            pos = advance(re, subj, pos);
            continue;
        }
        if (rc < 0) { failed = rc == -2; break; }
        size_t s = m.ov[0], e = m.ov[1];
        phpn_str_append_own(&out, subj.s->data + last, s - last);
        if (cb) {
            Value arr = match_array(re, subj, &m, preg_cb_flags);
            Value rv = phpn_invoke(*cb, 1, &arr);
            if (rv.t != T_STRING) rv = phpn_to_str(rv);
            phpn_str_append_own(&out, rv.s->data, rv.len);
        } else append_replacement(&out, rep, subj, &m);
        last = e;
        done++;
        if (e == s) { pos = e; extra = PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED; }
        else { pos = e; extra = 0; }
    }
    if (cb) {
        if (own_cb_md || !re->cb_md) { if (re->cb_md) pcre2_match_data_free(re->cb_md); re->cb_md = m.md; }
        else pcre2_match_data_free(m.md);
    }
    if (failed) return PHPN_NULL; /* like PHP: null for a matching error (bad UTF-8, backtrack limit) */
    if (count) *count += done;
    if (done == 0) return subj;
    phpn_str_append_own(&out, subj.s->data + last, subj.len - last);
    return phpn_str_own_finish(out);
}

static int64_t preg_count; /* replacements made by the last preg_replace*() call (its $count) */

static Value replace_subject(Value pats, Value reps, PCallable *cb, Value subj, int64_t limit, const char *fn) {
    subj = S(subj);
    if (pats.t == T_ARRAY) {
        uint32_t ri = 0;
        FOREACH(pats.a, e) {
            Regex *re = compile(e->val, fn);
            if (!re) return PHPN_NULL;
            Value rep = phpn_str("", 0);
            if (!cb) {
                if (reps.t == T_ARRAY) {
                    uint32_t k = 0;
                    FOREACH(reps.a, re2) { if (k++ == ri) { rep = S(re2->val); break; } }
                } else rep = S(reps);
            }
            ri++;
            subj = replace_one(re, subj, rep, cb, limit, &preg_count);
            if (subj.t == T_NULL) return subj;
        }
        return subj;
    }
    Regex *re = compile(pats, fn);
    if (!re) return PHPN_NULL;
    return replace_one(re, subj, cb ? PHPN_NULL : S(reps), cb, limit, &preg_count);
}

PHPN_BUILTIN(__preg_count) { (void)self_; (void)argc; (void)argv; return phpn_int(preg_count); }

PHPN_BUILTIN(preg_replace) {
    (void)self_;
    preg_count = 0;
    int64_t limit = argc > 3 && argv[3].t != T_NULL ? phpn_to_int(argv[3]) : -1;
    if (argv[2].t == T_ARRAY) {
        Value r = phpn_arr(argv[2].a->count);
        FOREACH(argv[2].a, e) {
            Value v = replace_subject(argv[0], argv[1], NULL, e->val, limit, "preg_replace");
            if (v.t != T_NULL) phpn_arr_set(r.a, e->key, v); /* PHP leaves out subjects that failed */
        }
        return r;
    }
    return replace_subject(argv[0], argv[1], NULL, argv[2], limit, "preg_replace");
}

PHPN_BUILTIN(preg_replace_callback) {
    (void)self_;
    preg_count = 0;
    preg_cb_flags = argc > 5 ? phpn_to_int(argv[5]) : 0;
    PCallable cb = phpn_resolve_callable(argv[1]);
    int64_t limit = argc > 3 && argv[3].t != T_NULL ? phpn_to_int(argv[3]) : -1;
    if (argv[2].t == T_ARRAY) {
        Value r = phpn_arr(argv[2].a->count);
        FOREACH(argv[2].a, e) {
            Value v = replace_subject(argv[0], PHPN_NULL, &cb, e->val, limit, "preg_replace_callback");
            if (v.t != T_NULL) phpn_arr_set(r.a, e->key, v);
        }
        return r;
    }
    return replace_subject(argv[0], PHPN_NULL, &cb, argv[2], limit, "preg_replace_callback");
}

PHPN_BUILTIN(preg_split) {
    (void)self_;
    Regex *re = compile(argv[0], "preg_split");
    if (!re) return phpn_bool(false);
    Value subj = S(argv[1]);
    int64_t limit = argc > 2 && argv[2].t != T_NULL ? phpn_to_int(argv[2]) : -1;
    if (limit == 0) limit = -1;
    int64_t flags = argc > 3 ? phpn_to_int(argv[3]) : 0;
    bool no_empty = flags & PREG_SPLIT_NO_EMPTY, delim = flags & PREG_SPLIT_DELIM_CAPTURE, offc = flags & PREG_SPLIT_OFFSET_CAPTURE;
    Value r = phpn_arr(8);
    Match m = {shared_md(re), NULL, 0};
    size_t pos = 0, last = 0;
#define PUSH_PIECE(st, en)                                                           \
    do {                                                                             \
        if (!(no_empty && (en) == (st))) {                                           \
            Value pv = phpn_str(subj.s->data + (st), (en) - (st));                   \
            if (offc) { Value pr = phpn_arr(2); phpn_arr_push(pr.a, pv); phpn_arr_push(pr.a, phpn_int((int64_t)(st))); pv = pr; } \
            phpn_arr_push(r.a, pv);                                                  \
        }                                                                            \
    } while (0)
    while (pos <= subj.len) {
        if (limit > 0 && (int64_t)r.a->count >= limit - 1) break;
        int rc = run(re, subj, pos, 0, &m);
        if (rc == -2) return phpn_bool(false); /* a matching error (bad UTF-8, backtrack limit), like PHP */
        if (rc < 0) break;
        size_t s = m.ov[0], e = m.ov[1];
        if (e == s) {
            if (s >= subj.len) break;
            if (s == last && no_empty) { pos = advance(re, subj, pos); continue; }
            if (s == 0 && last == 0) { pos = advance(re, subj, pos); continue; }
        }
        PUSH_PIECE(last, s);
        if (delim) for (int g = 1; g < rc; g++) {
            if (m.ov[2 * g] == PCRE2_UNSET) continue;
            size_t gs = m.ov[2 * g], ge = m.ov[2 * g + 1];
            if (no_empty && gs == ge) continue;
            PUSH_PIECE(gs, ge);
        }
        last = e;
        pos = e == s ? advance(re, subj, e) : e;
    }
    PUSH_PIECE(last, (size_t)subj.len);
#undef PUSH_PIECE
    return r;
}

PHPN_BUILTIN(preg_quote) {
    (void)self_;
    Value s = S(argv[0]);
    char delim = argc > 1 && argv[1].t != T_NULL && S(argv[1]).len ? S(argv[1]).s->data[0] : 0;
    Value out = phpn_str("", 0);
    for (uint32_t i = 0; i < s.len; i++) {
        char c = s.s->data[i];
        if (c == 0) { phpn_concat_assign(&out, phpn_str("\\000", 4)); continue; }
        if (strchr(".\\+*?[^]$(){}=!<>|:-#/", c) || (delim && c == delim)) phpn_concat_assign(&out, phpn_str("\\", 1));
        phpn_concat_assign(&out, phpn_str(&c, 1));
    }
    return out;
}

PHPN_BUILTIN(preg_grep) {
    (void)self_;
    Regex *re = compile(argv[0], "preg_grep");
    if (!re) return phpn_bool(false);
    if (argv[1].t != T_ARRAY) phpn_throwf(&cls_TypeError, "preg_grep(): Argument #2 ($array) must be of type array");
    bool invert = argc > 2 && phpn_to_int(argv[2]) == 1;
    Value r = phpn_arr(8);
    Match m = {shared_md(re), NULL, 0};
    FOREACH(argv[1].a, e) {
        m.utf = 0; /* a new subject */
        int rc = run(re, S(e->val), 0, 0, &m);
        if (rc == -2) break; /* a matching error: PHP stops there */
        if ((rc >= 0) != invert) phpn_arr_set(r.a, e->key, phpn_copy(phpn_deref(e->val)));
    }
    return r;
}
#endif

/* preg_replace_callback_array(array $map, string|array $subject, int $limit = -1): each pattern => callback in order */
PHPN_BUILTIN(preg_replace_callback_array) {
    (void)self_;
    if (argv[0].t != T_ARRAY) phpn_throwf(&cls_TypeError, "preg_replace_callback_array(): Argument #1 ($pattern) must be of type array, %s given", phpn_value_name(argv[0]));
    int64_t limit = argc > 2 && argv[2].t != T_NULL ? phpn_to_int(argv[2]) : -1;
    preg_count = 0;
    preg_cb_flags = argc > 4 ? phpn_to_int(argv[4]) : 0;
    Value cur = phpn_copy(argv[1]);
    FOREACH(argv[0].a, pe) {
        Value pat = pe->key;
        PCallable cb = phpn_resolve_callable(pe->val);
        if (cur.t == T_ARRAY) {
            Value r = phpn_arr(cur.a->count);
            FOREACH(cur.a, e) phpn_arr_set(r.a, e->key, replace_subject(pat, PHPN_NULL, &cb, e->val, limit, "preg_replace_callback_array"));
            cur = r;
        } else {
            cur = replace_subject(pat, PHPN_NULL, &cb, cur, limit, "preg_replace_callback_array");
        }
        if (cur.t == T_NULL) return cur;
    }
    return cur;
}
