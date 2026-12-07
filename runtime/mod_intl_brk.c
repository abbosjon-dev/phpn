/* phpn module intl_brk: the boundaries of IntlBreakIterator (lib/intl_brk.php, docs/language/intl.md).
 *
 * The rules are ICU's compiled rule-based break iterator data (runtime/intl/brk.h: UAX #29 grapheme clusters, words
 * and sentences, UAX #14 lines, with ICU's tailorings), taken verbatim from ICU 74 by tools/gen-intl/brk.php. This
 * file runs ICU's forward state machine (RuleBasedBreakIterator::handleNext) over UTF-8 text with the character
 * categories of the rules' UCPTrie, so the boundaries and rule status values are ICU's. Runs of characters that
 * ICU segments with a dictionary (Thai, Lao, Khmer, Myanmar, Han / Kana words) are left as the rules give them. */
#include "phpn.h"

#include <stdlib.h>
#include <string.h>

#include "intl/brk.h"

#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

/* the rule variants of the linked locales, emitted into the program by Driver::intlExtraTables */
extern const char *const phpn_brk_extra_names[];
extern const uint32_t *const phpn_brk_extra_data[];
extern const uint32_t phpn_brk_extra_lens[];

static const uint32_t *const brk_root[5] = {brk_root_character, brk_root_word, brk_root_line, brk_root_sentence, brk_root_title};
static const uint32_t brk_root_lens[5] = {brk_root_character_len, brk_root_word_len, brk_root_line_len, brk_root_sentence_len,
    brk_root_title_len};

static uint32_t rd32(const unsigned char *p) { return (uint32_t)p[0] | (uint32_t)p[1] << 8 | (uint32_t)p[2] << 16 | (uint32_t)p[3] << 24; }
static uint32_t rd16(const unsigned char *p) { return (uint32_t)p[0] | (uint32_t)p[1] << 8; }

/* ---- the rules ----------------------------------------------------------------------------------------------- */

typedef struct {
    const unsigned char *table;  /* RBBIStateTable of the forward rules */
    uint32_t numStates, rowLen, dictStart, lookAheadSize, flags, catCount;
    /* UCPTrie (fast type) */
    const unsigned char *index, *data;
    uint32_t indexLength, dataLength, highStart, valueWidth;
} Rules;

/* checks the header of a blob (RBBIDataHeader, format 6) and its trie; false when it is not usable */
static bool rules_open(const unsigned char *b, size_t len, Rules *r) {
    if (len < 80 || rd32(b) != 0xb1a0 || b[4] != 6) return false;
    uint32_t total = rd32(b + 8), ft = rd32(b + 16), ftLen = rd32(b + 20), trie = rd32(b + 32), trieLen = rd32(b + 36);
    if (total > len || ft + ftLen > len || trie + trieLen > len || ftLen < 20 || trieLen < 16) return false;
    r->catCount = rd32(b + 12);
    r->table = b + ft;
    r->numStates = rd32(r->table);
    r->rowLen = rd32(r->table + 4);
    r->dictStart = rd32(r->table + 8);
    r->lookAheadSize = rd32(r->table + 12);
    r->flags = rd32(r->table + 16);
    if (20 + (uint64_t)r->numStates * r->rowLen > ftLen) return false;
    const unsigned char *t = b + trie;
    if (rd32(t) != 0x54726933) return false;
    uint32_t options = rd16(t + 4);
    if ((options >> 6 & 3) != 0 || (options & 0x38)) return false; /* fast type only */
    r->valueWidth = options & 7;
    if (r->valueWidth != 0 && r->valueWidth != 2) return false;
    r->indexLength = rd16(t + 6);
    r->dataLength = (options & 0xf000) << 4 | rd16(t + 8);
    r->highStart = rd16(t + 14) << 9;
    r->index = t + 16;
    r->data = r->index + 2 * r->indexLength;
    if (16 + 2 * (uint64_t)r->indexLength + (r->valueWidth == 2 ? 1 : 2) * (uint64_t)r->dataLength > trieLen) return false;
    return true;
}

static uint32_t trie_index(const Rules *r, uint32_t i) { return i < r->indexLength ? rd16(r->index + 2 * i) : 0; }

/* the character category of c (UCPTRIE_FAST_GET) */
static uint32_t category(const Rules *r, uint32_t c) {
    uint32_t i;
    if (c <= 0xffff) i = trie_index(r, c >> 6) + (c & 63);
    else if (c > 0x10ffff) i = r->dataLength - 1;
    else if (c >= r->highStart) i = r->dataLength - 2;
    else {
        uint32_t i1 = (c >> 14) + 1024 - 4;
        uint32_t i3Block = trie_index(r, trie_index(r, i1) + ((c >> 9) & 31));
        uint32_t i3 = (c >> 4) & 31, block;
        if (!(i3Block & 0x8000)) block = trie_index(r, i3Block + i3);
        else {
            i3Block = (i3Block & 0x7fff) + (i3 & ~7u) + (i3 >> 3);
            i3 &= 7;
            block = (trie_index(r, i3Block) << (2 + 2 * i3)) & 0x30000;
            block |= trie_index(r, i3Block + 1 + i3);
        }
        i = block + (c & 15);
    }
    if (i >= r->dataLength) return 0;
    uint32_t v = r->valueWidth == 2 ? r->data[i] : rd16(r->data + 2 * i);
    return v < r->catCount ? v : 0;
}

/* row fields: 0 accepting, 1 lookahead, 2 tags index, 3 + category next state */
static uint32_t row_get(const Rules *r, uint32_t state, uint32_t field) {
    const unsigned char *row = r->table + 20 + (size_t)state * r->rowLen;
    if (r->flags & 4) return row[field];
    return rd16(row + 2 * field);
}

/* decodes one code point of UTF-8 at s[*i] (ill-formed: U+FFFD for one byte) */
static uint32_t u8_next(const unsigned char *s, size_t n, size_t *i) {
    unsigned char c = s[*i];
    if (c < 0x80) { (*i)++; return c; }
    int len; uint32_t cp, min;
    if (c >= 0xC2 && c <= 0xDF) { len = 2; cp = c & 0x1F; min = 0x80; }
    else if ((c & 0xF0) == 0xE0) { len = 3; cp = c & 0x0F; min = 0x800; }
    else if (c >= 0xF0 && c <= 0xF4) { len = 4; cp = c & 0x07; min = 0x10000; }
    else { (*i)++; return 0xFFFD; }
    if (*i + (size_t)len > n) { (*i)++; return 0xFFFD; }
    for (int k = 1; k < len; k++) {
        if ((s[*i + k] & 0xC0) != 0x80) { (*i)++; return 0xFFFD; }
        cp = (cp << 6) | (s[*i + k] & 0x3F);
    }
    if (cp < min || cp > 0x10FFFF || (cp >= 0xD800 && cp <= 0xDFFF)) { (*i)++; return 0xFFFD; }
    *i += (size_t)len;
    return cp;
}

/* RuleBasedBreakIterator::handleNext from pos: the next boundary (n at the end of the text) and its tags index */
static size_t handle_next(const Rules *r, const unsigned char *s, size_t n, size_t pos, int32_t *look, uint32_t *tags) {
    size_t initial = pos, result = pos, at = pos;
    *tags = 0;
    for (uint32_t k = 0; k < r->lookAheadSize; k++) look[k] = -1;
    uint32_t state = 1, cat = 0;
    int mode = 1; /* 0 start, 1 run, 2 end */
    bool have = at < n;
    if (r->flags & 2) { cat = 2; mode = 0; }
    for (;;) {
        if (!have) {
            if (mode == 2) break;
            mode = 2;
            cat = 1;
        }
        if (mode == 1) {
            uint32_t c = u8_next(s, n, &at);
            cat = category(r, c);
        }
        state = cat < r->catCount ? row_get(r, state, 3 + cat) : 0;
        if (state >= r->numStates) state = 0;
        uint32_t accepting = row_get(r, state, 0);
        if (accepting == 1) {
            if (mode != 0) result = at;
            *tags = row_get(r, state, 2);
        } else if (accepting > 1) {
            if (accepting < r->lookAheadSize && look[accepting] >= 0) {
                *tags = row_get(r, state, 2);
                return (size_t)look[accepting];
            }
        }
        uint32_t rule = row_get(r, state, 1);
        if (rule > 1 && rule < r->lookAheadSize) look[rule] = (int32_t)at;
        if (state == 0) break;
        if (mode == 1) have = at < n;
        else if (mode == 0) mode = 1;
    }
    if (result == initial) {
        size_t k = initial;
        u8_next(s, n, &k);
        result = k;
        *tags = 0;
    }
    return result;
}

/* __brk_run(string $rules, string $text): ?array — [offset, tags index, offset, tags index, ...] of all the
 * boundaries (0 first, strlen last); null when the rules are not usable */
PHPN_BUILTIN(__brk_run) {
    (void)self_; (void)argc;
    Value rv = S(argv[0]), tv = S(argv[1]);
    /* the blob is read in place: copy it when it is not 4-byte aligned */
    Rules r;
    if (!rules_open((const unsigned char *)phpn_sdata(rv), rv.len, &r)) return phpn_null();
    const unsigned char *s = (const unsigned char *)phpn_sdata(tv);
    size_t n = tv.len;
    int32_t *look = (int32_t *)malloc(sizeof(int32_t) * (r.lookAheadSize + 1));
    Value res = phpn_arr(16);
    phpn_dim_append_assign(&res, phpn_int(0));
    phpn_dim_append_assign(&res, phpn_int(0));
    size_t pos = 0;
    while (pos < n) {
        uint32_t tags;
        size_t next = handle_next(&r, s, n, pos, look, &tags);
        if (next <= pos) next = pos + 1;
        if (next > n) next = n;
        phpn_dim_append_assign(&res, phpn_int((int64_t)next));
        phpn_dim_append_assign(&res, phpn_int((int64_t)tags));
        pos = next;
    }
    free(look);
    return res;
}

static bool id_eq(const char *a, const char *b, size_t blen) {
    if (strlen(a) != blen) return false;
    for (size_t i = 0; i < blen; i++) {
        char x = a[i], y = b[i];
        if (x >= 'A' && x <= 'Z') x = (char)(x + 32);
        if (y >= 'A' && y <= 'Z') y = (char)(y + 32);
        if (x != y) return false;
    }
    return true;
}

/* __brk_rules(string $locale, int $type): array — [rules, valid locale, actual locale] of a break iterator type
 * (0 character, 1 word, 2 line, 3 sentence) for a locale id (language_Script_REGION, no keywords) */
PHPN_BUILTIN(__brk_rules) {
    (void)self_; (void)argc;
    Value lv = S(argv[0]);
    int type = (int)phpn_to_int(argv[1]);
    if (type < 0 || type > 4) type = 0;
    const char *id = phpn_sdata(lv);
    size_t len = lv.len;
    int found = -1;
    while (len > 0 && found < 0) {
        for (int i = 0; brk_locales[i][0]; i++) {
            if (id_eq(brk_locales[i][0], id, len)) { found = i; break; }
        }
        if (found >= 0) break;
        while (len > 0 && id[len - 1] != '_') len--;
        if (len > 0) len--;
    }
    const uint32_t *data = brk_root[type];
    uint32_t dlen = brk_root_lens[type];
    const char *valid = "", *actual = "";
    if (found >= 0) {
        valid = brk_locales[found][0];
        /* title: the root rules, no actual locale */
        actual = type == 4 ? "" : brk_locales[found][1 + 2 * type];
        const char *variant = type == 4 ? "" : brk_locales[found][2 + 2 * type];
        if (*variant) {
            for (int i = 0; phpn_brk_extra_names[i]; i++) {
                if (strcmp(phpn_brk_extra_names[i], variant) == 0) {
                    data = phpn_brk_extra_data[i];
                    dlen = phpn_brk_extra_lens[i];
                    break;
                }
            }
        }
    }
    Value res = phpn_arr(3);
    phpn_dim_append_assign(&res, phpn_str((const char *)data, dlen));
    phpn_dim_append_assign(&res, phpn_str_cstr(valid));
    phpn_dim_append_assign(&res, phpn_str_cstr(actual));
    return res;
}
