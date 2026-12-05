/* phpn date and time: time zone database, date()/mktime()/strtotime(), and the C part of the DateTime classes
 * (lib/DateTime.php).
 *
 * Time zones: the real zoneinfo database is read when the system has one — TZif files ($TZDIR, /usr/share/zoneinfo,
 * ...) or Android's tzdata bundle (/apex/com.android.tzdata/etc/tz/tzdata). Without it (Windows, browsers) the
 * table in tz_table.h is used: every identifier with the POSIX rule of its current offsets and DST, applied to all
 * dates (so offsets before a zone's last rule change can differ from PHP). */
#define _GNU_SOURCE
#include "phpn.h"

#include <ctype.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/time.h>
#include <time.h>

#include "tz_table.h"

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)

/* ===================== civil calendar ===================== */

static int64_t fdiv64(int64_t a, int64_t b) { return a / b - ((a % b != 0) && ((a < 0) != (b < 0))); }
static int64_t fmod64(int64_t a, int64_t b) { return a - fdiv64(a, b) * b; }

static int64_t days_from_civil(int64_t y, int64_t m, int64_t d) {
    y -= m <= 2;
    int64_t era = fdiv64(y, 400), yoe = y - era * 400;
    int64_t doy = (153 * (m + (m > 2 ? -3 : 9)) + 2) / 5 + d - 1;
    int64_t doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    return era * 146097 + doe - 719468;
}
static void civil_from_days(int64_t z, int64_t *y, int *m, int *d) {
    z += 719468;
    int64_t era = fdiv64(z, 146097), doe = z - era * 146097;
    int64_t yoe = (doe - doe / 1460 + doe / 36524 - doe / 146096) / 365;
    int64_t doy = doe - (365 * yoe + yoe / 4 - yoe / 100), mp = (5 * doy + 2) / 153;
    *d = (int)(doy - (153 * mp + 2) / 5 + 1);
    *m = (int)(mp < 10 ? mp + 3 : mp - 9);
    *y = yoe + era * 400 + (*m <= 2);
}
static bool is_leap(int64_t y) { return (y % 4 == 0 && y % 100 != 0) || y % 400 == 0; }
static int month_days(int64_t y, int m) {
    static const int md[] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
    return md[m - 1] + (m == 2 && is_leap(y));
}

typedef struct { int64_t y; int m, d, h, i, s, wday, yday; } DTm;

static void tm_from_local(int64_t secs, DTm *t) {
    int64_t days = fdiv64(secs, 86400), rem = secs - days * 86400;
    civil_from_days(days, &t->y, &t->m, &t->d);
    t->h = (int)(rem / 3600);
    t->i = (int)(rem / 60 % 60);
    t->s = (int)(rem % 60);
    t->wday = (int)fmod64(days + 4, 7);
    t->yday = (int)(days - days_from_civil(t->y, 1, 1));
}
/* fields may overflow (month 13, day 0, hour 25) like mktime() */
static int64_t local_from_fields(int64_t y, int64_t m, int64_t d, int64_t h, int64_t i, int64_t s) {
    y += fdiv64(m - 1, 12);
    m = fmod64(m - 1, 12) + 1;
    return (days_from_civil(y, m, 1) + d - 1) * 86400 + h * 3600 + i * 60 + s;
}

/* ===================== time zones ===================== */

typedef struct { int mode; int m, w, d; int32_t time; } TzRuleDate; /* mode: 'M', 'J' (1..365, no Feb 29), 'n' (0..365) */
typedef struct {
    char std[16], dst[16];
    int32_t stdoff, dstoff; /* seconds east of UTC */
    bool has_dst;
    TzRuleDate start, end;
} TzRule;
typedef struct { int32_t off; bool dst; char abbr[16]; } TzType;
typedef struct PTz {
    char name[64];
    int n;
    int64_t *at;
    uint8_t *idx;
    int ntypes;
    TzType *types;
    bool has_rule;
    TzRule rule;
    struct PTz *next;
} PTz;

static PTz *tz_cache;
static PTz tz_utc_zone = {.name = "UTC", .has_rule = true, .rule = {.std = "UTC"}};

static const char *rule_name(const char *p, char *out) {
    int n = 0;
    if (*p == '<') {
        p++;
        while (*p && *p != '>') { if (n < 15) out[n++] = *p; p++; }
        if (*p == '>') p++;
    } else {
        while (*p && isalpha((unsigned char)*p)) { if (n < 15) out[n++] = *p; p++; }
    }
    out[n] = 0;
    return p;
}
static const char *rule_hms(const char *p, int32_t *out) {
    int sign = 1;
    if (*p == '+') p++;
    else if (*p == '-') { sign = -1; p++; }
    int32_t h = 0, m = 0, s = 0;
    while (isdigit((unsigned char)*p)) h = h * 10 + (*p++ - '0');
    if (*p == ':') { p++; while (isdigit((unsigned char)*p)) m = m * 10 + (*p++ - '0'); }
    if (*p == ':') { p++; while (isdigit((unsigned char)*p)) s = s * 10 + (*p++ - '0'); }
    *out = sign * (h * 3600 + m * 60 + s);
    return p;
}
static const char *rule_date(const char *p, TzRuleDate *r) {
    memset(r, 0, sizeof *r);
    r->time = 7200;
    if (*p == 'M') {
        r->mode = 'M';
        r->m = (int)strtol(p + 1, (char **)&p, 10);
        if (*p == '.') r->w = (int)strtol(p + 1, (char **)&p, 10);
        if (*p == '.') r->d = (int)strtol(p + 1, (char **)&p, 10);
    } else if (*p == 'J') {
        r->mode = 'J';
        r->d = (int)strtol(p + 1, (char **)&p, 10);
    } else {
        r->mode = 'n';
        r->d = (int)strtol(p, (char **)&p, 10);
    }
    if (*p == '/') p = rule_hms(p + 1, &r->time);
    return p;
}
static bool parse_rule(const char *p, TzRule *r) {
    memset(r, 0, sizeof *r);
    p = rule_name(p, r->std);
    if (!r->std[0]) return false;
    int32_t off;
    p = rule_hms(p, &off);
    r->stdoff = -off;
    r->dstoff = r->stdoff;
    if (!*p) return true;
    p = rule_name(p, r->dst);
    if (!r->dst[0]) return true;
    r->has_dst = true;
    r->dstoff = r->stdoff + 3600;
    if (*p && *p != ',') { p = rule_hms(p, &off); r->dstoff = -off; }
    if (*p != ',') {
        /* no dates: the US rules (POSIX default) */
        r->start = (TzRuleDate){'M', 3, 2, 0, 7200};
        r->end = (TzRuleDate){'M', 11, 1, 0, 7200};
        return true;
    }
    p = rule_date(p + 1, &r->start);
    if (*p == ',') p = rule_date(p + 1, &r->end);
    return true;
}
/* local seconds (of year y) at which the rule date starts */
static int64_t rule_local(const TzRuleDate *r, int64_t y) {
    int64_t day;
    if (r->mode == 'M') {
        int64_t first = days_from_civil(y, r->m, 1);
        int wd = (int)fmod64(first + 4, 7);
        int64_t d = first + ((r->d - wd + 7) % 7) + (int64_t)(r->w - 1) * 7;
        int64_t last = first + month_days(y, r->m) - 1;
        while (d > last) d -= 7;
        day = d;
    } else if (r->mode == 'J') {
        day = days_from_civil(y, 1, 1) + r->d - 1 + (is_leap(y) && r->d >= 60);
    } else {
        day = days_from_civil(y, 1, 1) + r->d;
    }
    return day * 86400 + r->time;
}
static int32_t rule_offset(const TzRule *r, int64_t ts, bool *dst, const char **abbr) {
    if (!r->has_dst) { *dst = false; *abbr = r->std; return r->stdoff; }
    DTm t;
    tm_from_local(ts + r->stdoff, &t);
    int64_t s = rule_local(&r->start, t.y) - r->stdoff, e = rule_local(&r->end, t.y) - r->dstoff;
    bool in = s < e ? (ts >= s && ts < e) : !(ts >= e && ts < s);
    *dst = in;
    *abbr = in ? r->dst : r->std;
    return in ? r->dstoff : r->stdoff;
}

static uint32_t be32(const unsigned char *p) { return (uint32_t)p[0] << 24 | (uint32_t)p[1] << 16 | (uint32_t)p[2] << 8 | p[3]; }
static int64_t be64(const unsigned char *p) { return (int64_t)((uint64_t)be32(p) << 32 | be32(p + 4)); }

static PTz *tz_parse_tzif(const char *name, const unsigned char *d, size_t len) {
    if (len < 44 || memcmp(d, "TZif", 4) != 0) return NULL;
    int ver = d[4];
    const unsigned char *h = d;
    uint32_t isut = be32(h + 20), isstd = be32(h + 24), leap = be32(h + 28), timecnt = be32(h + 32), typecnt = be32(h + 36), charcnt = be32(h + 40);
    size_t tsz = 4;
    const unsigned char *p = h + 44;
    if (ver >= '2') {
        size_t skip = timecnt * 5 + typecnt * 6 + charcnt + leap * 8 + isstd + isut;
        if (44 + skip + 44 > len) return NULL;
        h = d + 44 + skip;
        if (memcmp(h, "TZif", 4) != 0) return NULL;
        isut = be32(h + 20); isstd = be32(h + 24); leap = be32(h + 28); timecnt = be32(h + 32); typecnt = be32(h + 36); charcnt = be32(h + 40);
        tsz = 8;
        p = h + 44;
    }
    size_t need = timecnt * (tsz + 1) + typecnt * 6 + charcnt + leap * (tsz + 4) + isstd + isut;
    if ((size_t)(p - d) + need > len || typecnt == 0) return NULL;
    PTz *z = calloc(1, sizeof(PTz));
    snprintf(z->name, sizeof z->name, "%s", name);
    z->n = (int)timecnt;
    z->at = malloc(sizeof(int64_t) * (timecnt + 1));
    z->idx = malloc(timecnt + 1);
    for (uint32_t i = 0; i < timecnt; i++) z->at[i] = tsz == 8 ? be64(p + i * 8) : (int64_t)(int32_t)be32(p + i * 4);
    p += timecnt * tsz;
    for (uint32_t i = 0; i < timecnt; i++) z->idx[i] = p[i] < typecnt ? p[i] : 0;
    p += timecnt;
    z->ntypes = (int)typecnt;
    z->types = calloc(typecnt, sizeof(TzType));
    const unsigned char *chars = p + typecnt * 6;
    for (uint32_t i = 0; i < typecnt; i++) {
        z->types[i].off = (int32_t)be32(p + i * 6);
        z->types[i].dst = p[i * 6 + 4] != 0;
        unsigned ai = p[i * 6 + 5];
        if (ai < charcnt) snprintf(z->types[i].abbr, sizeof z->types[i].abbr, "%.*s", (int)strnlen((const char *)chars + ai, charcnt - ai), chars + ai);
    }
    p = chars + charcnt + leap * (tsz + 4) + isstd + isut;
    if (tsz == 8 && p < d + len && *p == '\n') {
        const unsigned char *e = memchr(p + 1, '\n', (size_t)(d + len - p - 1));
        if (e && e > p + 1) {
            char rule[128];
            snprintf(rule, sizeof rule, "%.*s", (int)(e - p - 1), p + 1);
            z->has_rule = parse_rule(rule, &z->rule);
        }
    }
    return z;
}

static unsigned char *read_file(const char *path, size_t *len) {
    FILE *f = fopen(path, "rb");
    if (!f) return NULL;
    size_t cap = 4096, n = 0;
    unsigned char *b = malloc(cap);
    size_t r;
    while ((r = fread(b + n, 1, cap - n, f)) > 0) {
        n += r;
        if (n == cap) { cap *= 2; b = realloc(b, cap); }
    }
    fclose(f);
    *len = n;
    return b;
}

/* Android: one file with an index of TZif blobs ("tzdata2024a", index/data offsets, 52-byte entries) */
static PTz *tz_from_android(const char *name) {
    static const char *files[] = {"/apex/com.android.tzdata/etc/tz/tzdata", "/system/usr/share/zoneinfo/tzdata", "/data/misc/zoneinfo/current/tzdata"};
    for (size_t k = 0; k < sizeof files / sizeof *files; k++) {
        FILE *f = fopen(files[k], "rb");
        if (!f) continue;
        unsigned char hdr[24];
        if (fread(hdr, 1, 24, f) != 24 || memcmp(hdr, "tzdata", 6) != 0) { fclose(f); continue; }
        uint32_t index = be32(hdr + 12), data = be32(hdr + 16), final_ = be32(hdr + 20);
        if (final_ <= index) final_ = data;
        size_t ilen = data > index ? data - index : 0;
        unsigned char *ix = malloc(ilen ? ilen : 1);
        fseek(f, (long)index, SEEK_SET);
        if (fread(ix, 1, ilen, f) != ilen) { free(ix); fclose(f); continue; }
        PTz *z = NULL;
        for (size_t o = 0; o + 52 <= ilen; o += 52) {
            if (strncmp((const char *)ix + o, name, 40) != 0) continue;
            uint32_t start = be32(ix + o + 40), len = be32(ix + o + 44);
            unsigned char *blob = malloc(len ? len : 1);
            fseek(f, (long)(data + start), SEEK_SET);
            if (fread(blob, 1, len, f) == len) z = tz_parse_tzif(name, blob, len);
            free(blob);
            break;
        }
        free(ix);
        fclose(f);
        if (z) return z;
    }
    return NULL;
}

/* canonical spelling of a zone identifier (case-insensitive, like PHP) or NULL */
static int tz_table_find(const char *name) {
    int lo = 0, hi = PHPN_TZ_TABLE_LEN - 1;
    while (lo <= hi) {
        int mid = (lo + hi) / 2, c = strcasecmp(name, phpn_tz_table[mid].name);
        if (c == 0) return mid;
        if (c < 0) hi = mid - 1; else lo = mid + 1;
    }
    return -1;
}

static PTz *tz_get(const char *name) {
    if (strcasecmp(name, "UTC") == 0) return &tz_utc_zone;
    int ti = tz_table_find(name);
    if (ti < 0) return NULL;
    const char *canon = phpn_tz_table[ti].name;
    for (PTz *z = tz_cache; z; z = z->next) if (strcmp(z->name, canon) == 0) return z;
    PTz *z = NULL;
    static const char *dirs[] = {NULL, "/usr/share/zoneinfo", "/usr/lib/zoneinfo", "/usr/share/lib/zoneinfo", "/etc/zoneinfo"};
    char path[512];
    /* PHPN_TZ_EMBEDDED=1: only the compiled-in table (what Windows and WebAssembly use), for testing */
    const char *emb = getenv("PHPN_TZ_EMBEDDED");
    bool files = !(emb && *emb && strcmp(emb, "0") != 0);
#ifdef __ANDROID__
    if (files) z = tz_from_android(canon);
#endif
    for (size_t k = 0; files && !z && k < sizeof dirs / sizeof *dirs; k++) {
        const char *dir = k == 0 ? getenv("TZDIR") : dirs[k];
        if (!dir || !*dir) continue;
        snprintf(path, sizeof path, "%s/%s", dir, canon);
        size_t len;
        unsigned char *d = read_file(path, &len);
        if (!d) continue;
        z = tz_parse_tzif(canon, d, len);
        free(d);
    }
#ifndef __ANDROID__
    if (files && !z) z = tz_from_android(canon);
#endif
    if (!z) {
        z = calloc(1, sizeof(PTz));
        snprintf(z->name, sizeof z->name, "%s", canon);
        z->has_rule = parse_rule(phpn_tz_table[ti].rule, &z->rule);
    }
    snprintf(z->name, sizeof z->name, "%s", canon);
    z->next = tz_cache;
    tz_cache = z;
    return z;
}

/* offset at ts, and the start of the period it belongs to (*trans, INT64_MIN if unknown) */
static int32_t tz_info(const PTz *z, int64_t ts, bool *dst, const char **abbr, int64_t *trans) {
    *trans = INT64_MIN;
    if ((z->n == 0 || ts >= z->at[z->n - 1]) && z->has_rule) {
        int32_t off = rule_offset(&z->rule, ts, dst, abbr);
        if (z->rule.has_dst) {
            const TzRule *r = &z->rule;
            DTm t;
            tm_from_local(ts + r->stdoff, &t);
            int64_t best = z->n ? z->at[z->n - 1] : INT64_MIN;
            for (int64_t y = t.y - 1; y <= t.y; y++) {
                int64_t s = rule_local(&r->start, y) - r->stdoff, e = rule_local(&r->end, y) - r->dstoff;
                if (s <= ts && s > best) best = s;
                if (e <= ts && e > best) best = e;
            }
            *trans = best;
        } else if (z->n) {
            *trans = z->at[z->n - 1];
        }
        return off;
    }
    if (z->ntypes == 0) { *dst = false; *abbr = "UTC"; return 0; }
    const TzType *t;
    if (z->n == 0 || ts < z->at[0]) {
        t = &z->types[0];
    } else {
        int lo = 0, hi = z->n - 1;
        while (lo < hi) {
            int mid = (lo + hi + 1) / 2;
            if (z->at[mid] <= ts) lo = mid; else hi = mid - 1;
        }
        t = &z->types[z->idx[lo]];
        *trans = z->at[lo];
    }
    *dst = t->dst;
    *abbr = t->abbr;
    return t->off;
}
static int32_t tz_offset(const PTz *z, int64_t ts, bool *dst, const char **abbr) {
    int64_t tr;
    return tz_info(z, ts, dst, abbr, &tr);
}

/* ---------- a zone as PHP's DateTime sees it: type 1 (offset), 2 (abbreviation), 3 (identifier) ---------- */
typedef struct { int type; int32_t off; bool dst; char abbr[16]; PTz *tz; char name[64]; /* type 3: as spelled by the user */ } DZone;

static const struct { const char *name; int32_t off; bool dst; } ABBRS[] = {
    {"utc", 0, 0}, {"gmt", 0, 0}, {"z", 0, 0}, {"ut", 0, 0}, {"wet", 0, 0}, {"west", 3600, 1}, {"bst", 3600, 1}, {"ist", 3600, 1},
    {"cet", 3600, 0}, {"cest", 7200, 1}, {"met", 3600, 0}, {"mest", 7200, 1}, {"eet", 7200, 0}, {"eest", 10800, 1},
    {"msk", 10800, 0}, {"msd", 14400, 1}, {"est", -18000, 0}, {"edt", -14400, 1}, {"cst", -21600, 0}, {"cdt", -18000, 1},
    {"mst", -25200, 0}, {"mdt", -21600, 1}, {"pst", -28800, 0}, {"pdt", -25200, 1}, {"akst", -32400, 0}, {"akdt", -28800, 1},
    {"hst", -36000, 0}, {"ast", -14400, 0}, {"adt", -10800, 1}, {"nst", -12600, 0}, {"ndt", -9000, 1}, {"jst", 32400, 0},
    {"kst", 32400, 0}, {"hkt", 28800, 0}, {"sgt", 28800, 0}, {"awst", 28800, 0}, {"acst", 34200, 0}, {"acdt", 37800, 1},
    {"aest", 36000, 0}, {"aedt", 39600, 1}, {"nzst", 43200, 0}, {"nzdt", 46800, 1}, {"sast", 7200, 0}, {"cat", 7200, 0},
    {"eat", 10800, 0}, {"wat", 3600, 0}, {"pkt", 18000, 0}, {"wib", 25200, 0},
};

static int abbr_find(const char *s, size_t n) {
    char b[8];
    if (n == 0 || n >= sizeof b) return -1;
    for (size_t i = 0; i < n; i++) b[i] = (char)tolower((unsigned char)s[i]);
    b[n] = 0;
    for (size_t i = 0; i < sizeof ABBRS / sizeof *ABBRS; i++) if (strcmp(ABBRS[i].name, b) == 0) return (int)i;
    return -1;
}

static void zone_offset_name(int32_t off, char *out, bool colon) {
    int32_t a = off < 0 ? -off : off;
    snprintf(out, 16, colon ? "%c%02d:%02d" : "%c%02d%02d", off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
}

/* "+05:30", "-0800", "+5" */
static bool parse_offset(const char *s, size_t n, int32_t *off) {
    if (n < 2 || (s[0] != '+' && s[0] != '-')) return false;
    int sign = s[0] == '-' ? -1 : 1;
    int h = 0, m = 0, sec = 0;
    size_t i = 1, dg = 0;
    while (i < n && isdigit((unsigned char)s[i]) && dg < 4) { i++; dg++; }
    if (dg == 0) return false;
    const char *d = s + 1;
    if (dg <= 2) {
        h = dg == 1 ? d[0] - '0' : (d[0] - '0') * 10 + d[1] - '0';
        if (i < n && s[i] == ':') {
            if (i + 3 > n || !isdigit((unsigned char)s[i + 1]) || !isdigit((unsigned char)s[i + 2])) return false;
            m = (s[i + 1] - '0') * 10 + s[i + 2] - '0';
            i += 3;
            if (i < n && s[i] == ':') {
                if (i + 3 > n) return false;
                sec = (s[i + 1] - '0') * 10 + s[i + 2] - '0';
                i += 3;
            }
        }
    } else if (dg == 3) {
        h = d[0] - '0'; m = (d[1] - '0') * 10 + d[2] - '0';
    } else {
        h = (d[0] - '0') * 10 + d[1] - '0'; m = (d[2] - '0') * 10 + d[3] - '0';
    }
    if (i != n) return false;
    *off = sign * (h * 3600 + m * 60 + sec);
    return true;
}

/* a zone from its PHP name, in timelib's order: offset, abbreviation (except "UTC"), identifier */
static bool zone_from_name(const char *name, size_t n, DZone *z) {
    memset(z, 0, sizeof *z);
    char buf[64];
    if (n == 0 || n >= sizeof buf) return false;
    memcpy(buf, name, n);
    buf[n] = 0;
    int32_t off;
    if (parse_offset(buf, n, &off)) { z->type = 1; z->off = off; return true; }
    int a = strcmp(buf, "UTC") == 0 ? -1 : abbr_find(buf, n);
    if (a >= 0) {
        z->type = 2;
        z->off = ABBRS[a].off;
        z->dst = ABBRS[a].dst;
        for (size_t i = 0; i < n; i++) z->abbr[i] = (char)toupper((unsigned char)buf[i]);
        z->abbr[n] = 0;
        return true;
    }
    z->type = 3;
    z->tz = tz_get(buf);
    snprintf(z->name, sizeof z->name, "%s", buf);
    return z->tz != NULL;
}
static Value zone_name(const DZone *z) {
    char b[16];
    if (z->type == 1) { zone_offset_name(z->off, b, true); return phpn_str_cstr(b); }
    if (z->type == 2) return phpn_str_cstr(z->abbr);
    return phpn_str_cstr(z->name[0] ? z->name : z->tz->name);
}
static int32_t zone_offset(const DZone *z, int64_t ts, bool *dst, const char **abbr) {
    if (z->type == 3) return tz_offset(z->tz, ts, dst, abbr);
    *dst = z->type == 2 && z->dst;
    *abbr = z->type == 2 ? z->abbr : NULL;
    return z->off;
}
/* wall clock -> UTC, like timelib: in a gap the earlier offset is used (02:30 -> 03:30 DST); in an overlap the
 * standard-time instant, unless the previous value was in DST (dst_hint) */
static int64_t zone_to_utc_h(const DZone *z, int64_t local, bool dst_hint) {
    if (z->type != 3) return local - z->off;
    bool cdst, adst, x;
    const char *a;
    int64_t ctr, atr, tr2;
    int32_t cur = tz_info(z->tz, local, &cdst, &a, &ctr);
    int32_t act = tz_info(z->tz, local - cur, &adst, &a, &atr);
    if (cur == act) {
        if (cur >= 0 && dst_hint && !cdst) {
            int32_t e = tz_info(z->tz, local - cur - 7200, &x, &a, &tr2);
            if (e != act && local - e < atr) { act = e; atr = tr2; }
        } else if (cur <= 0 && cdst && !dst_hint) {
            int32_t l = tz_info(z->tz, local - cur + 7200, &x, &a, &tr2);
            if (l != act && local - l >= tr2) { act = l; atr = tr2; }
        }
    }
    bool in_transition = atr != INT64_MIN && (local - act) >= (atr + (cur - act)) && (local - act) < atr;
    return (cur != act && !in_transition) ? local - act : local - cur;
}
static int64_t zone_to_utc(const DZone *z, int64_t local) { return zone_to_utc_h(z, local, false); }

/* ---------- default time zone ---------- */
static DZone def_zone;
static bool def_zone_init;
static DZone *default_zone(void) {
    if (!def_zone_init) {
        def_zone_init = true;
        def_zone.type = 3;
        def_zone.tz = &tz_utc_zone;
    }
    return &def_zone;
}

PHPN_BUILTIN(date_default_timezone_set) {
    (void)self_; (void)argc;
    Value t = S(ARG(0));
    DZone z;
    memset(&z, 0, sizeof z);
    if (!memchr(t.s->data, 0, t.len) && t.len < sizeof z.name) {
        memcpy(z.name, t.s->data, t.len);
        z.name[t.len] = 0;
        z.type = 3;
        z.tz = tz_get(z.name);
    }
    if (!z.tz) {
        char b[160];
        snprintf(b, sizeof b, "date_default_timezone_set(): Timezone ID '%.*s' is invalid", (int)(t.len > 100 ? 100 : t.len), t.s->data);
        Value a[1] = {phpn_str_cstr(b)};
        extern Value phpn_b___warn_caller(PClosure *, int, Value *);
        phpn_b___warn_caller(NULL, 1, a);
        return FALSE_V;
    }
    default_zone();
    def_zone = z;
    return phpn_bool(true);
}
PHPN_BUILTIN(date_default_timezone_get) {
    (void)self_; (void)argc; (void)argv;
    return zone_name(default_zone());
}

/* ===================== formatting ===================== */

static const char *DAYS[] = {"Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"};
static const char *MONTHS[] = {"January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"};

static int iso_p(int64_t y) { return (int)fmod64(y + fdiv64(y, 4) - fdiv64(y, 100) + fdiv64(y, 400), 7); }
static int iso_weeks(int64_t y) { return (iso_p(y) == 4 || iso_p(y - 1) == 3) ? 53 : 52; }
static int iso_week(const DTm *t, int64_t *year) {
    int64_t y = t->y;
    int wd = (t->wday + 6) % 7;
    int w = (t->yday - wd + 10) / 7;
    if (w < 1) { y--; w = iso_weeks(y); }
    else if (w > iso_weeks(y)) { y++; w = 1; }
    *year = y;
    return w;
}

static void put(Value *out, const char *s, int n) { if (n > 0) phpn_str_append_own(out, s, (size_t)n); }

/* date()/DateTime::format(): ts (UTC seconds), us (microseconds), zone */
static Value format_ts(Value fmt, int64_t ts, int us, const DZone *z) {
    bool dst = false;
    const char *abbr = NULL;
    int32_t off = zone_offset(z, ts, &dst, &abbr);
    DTm t;
    tm_from_local(ts + off, &t);
    Value out = phpn_str("", 0);
    char b[96];
    fmt = S(fmt);
    for (uint32_t i = 0; i < fmt.len; i++) {
        char c = fmt.s->data[i];
        int n = 0;
        int32_t a = off < 0 ? -off : off;
        switch (c) {
        case 'd': n = snprintf(b, sizeof b, "%02d", t.d); break;
        case 'D': n = snprintf(b, sizeof b, "%.3s", DAYS[t.wday]); break;
        case 'j': n = snprintf(b, sizeof b, "%d", t.d); break;
        case 'l': n = snprintf(b, sizeof b, "%s", DAYS[t.wday]); break;
        case 'N': n = snprintf(b, sizeof b, "%d", t.wday ? t.wday : 7); break;
        case 'S': { int d = t.d; const char *s = (d % 10 == 1 && d != 11) ? "st" : (d % 10 == 2 && d != 12) ? "nd" : (d % 10 == 3 && d != 13) ? "rd" : "th"; n = snprintf(b, sizeof b, "%s", s); break; }
        case 'w': n = snprintf(b, sizeof b, "%d", t.wday); break;
        case 'z': n = snprintf(b, sizeof b, "%d", t.yday); break;
        case 'W': { int64_t y; n = snprintf(b, sizeof b, "%02d", iso_week(&t, &y)); break; }
        case 'F': n = snprintf(b, sizeof b, "%s", MONTHS[t.m - 1]); break;
        case 'm': n = snprintf(b, sizeof b, "%02d", t.m); break;
        case 'M': n = snprintf(b, sizeof b, "%.3s", MONTHS[t.m - 1]); break;
        case 'n': n = snprintf(b, sizeof b, "%d", t.m); break;
        case 't': n = snprintf(b, sizeof b, "%d", month_days(t.y, t.m)); break;
        case 'L': n = snprintf(b, sizeof b, "%d", is_leap(t.y)); break;
        case 'o': { int64_t y; iso_week(&t, &y); n = snprintf(b, sizeof b, "%lld", (long long)y); break; }
        case 'X': case 'x':
            if (c == 'x' && t.y >= 0 && t.y < 10000) { n = snprintf(b, sizeof b, "%04lld", (long long)t.y); break; }
            n = snprintf(b, sizeof b, "%s%04lld", t.y < 0 ? "-" : "+", (long long)(t.y < 0 ? -t.y : t.y));
            break;
        case 'Y': n = t.y < 0 ? snprintf(b, sizeof b, "-%04lld", (long long)-t.y) : snprintf(b, sizeof b, "%04lld", (long long)t.y); break;
        case 'y': n = snprintf(b, sizeof b, "%02d", (int)fmod64(t.y, 100)); break;
        case 'a': n = snprintf(b, sizeof b, "%s", t.h < 12 ? "am" : "pm"); break;
        case 'A': n = snprintf(b, sizeof b, "%s", t.h < 12 ? "AM" : "PM"); break;
        case 'B': { int64_t x = fmod64(ts + 3600, 86400); n = snprintf(b, sizeof b, "%03d", (int)(x * 10 / 864)); break; }
        case 'g': n = snprintf(b, sizeof b, "%d", t.h % 12 ? t.h % 12 : 12); break;
        case 'G': n = snprintf(b, sizeof b, "%d", t.h); break;
        case 'h': n = snprintf(b, sizeof b, "%02d", t.h % 12 ? t.h % 12 : 12); break;
        case 'H': n = snprintf(b, sizeof b, "%02d", t.h); break;
        case 'i': n = snprintf(b, sizeof b, "%02d", t.i); break;
        case 's': n = snprintf(b, sizeof b, "%02d", t.s); break;
        case 'u': n = snprintf(b, sizeof b, "%06d", us); break;
        case 'v': n = snprintf(b, sizeof b, "%03d", us / 1000); break;
        case 'e': {
            Value zn = zone_name(z);
            put(&out, zn.s->data, (int)zn.len);
            break;
        }
        case 'I': n = snprintf(b, sizeof b, "%d", dst); break;
        case 'O': case 'P': case 'p':
            if (c == 'p' && off == 0) { n = snprintf(b, sizeof b, "Z"); break; }
            n = snprintf(b, sizeof b, c == 'O' ? "%c%02d%02d" : "%c%02d:%02d", off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
            break;
        case 'T':
            if (z->type == 1) n = snprintf(b, sizeof b, "%c%02d:%02d", off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
            else n = snprintf(b, sizeof b, "%s", abbr && *abbr ? abbr : "UTC");
            break;
        case 'Z': n = snprintf(b, sizeof b, "%d", off); break;
        case 'c':
            n = snprintf(b, sizeof b, "%04lld-%02d-%02dT%02d:%02d:%02d%c%02d:%02d", (long long)t.y, t.m, t.d, t.h, t.i, t.s, off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
            break;
        case 'r':
            n = snprintf(b, sizeof b, "%.3s, %02d %.3s %04lld %02d:%02d:%02d %c%02d%02d", DAYS[t.wday], t.d, MONTHS[t.m - 1], (long long)t.y, t.h, t.i, t.s, off < 0 ? '-' : '+', a / 3600, a % 3600 / 60);
            break;
        case 'U': n = snprintf(b, sizeof b, "%lld", (long long)ts); break;
        case '\\': if (i + 1 < fmt.len) { i++; b[0] = fmt.s->data[i]; n = 1; } break;
        default: b[0] = c; n = 1;
        }
        put(&out, b, n);
    }
    return phpn_str_own_finish(out);
}

static void now_ts(int64_t *ts, int *us) {
    struct timeval tv;
    gettimeofday(&tv, NULL);
    *ts = (int64_t)tv.tv_sec;
    *us = (int)tv.tv_usec;
}

PHPN_BUILTIN(date) {
    (void)self_;
    int64_t ts; int us;
    now_ts(&ts, &us);
    if (HAS(1)) ts = phpn_to_int(ARG(1));
    return format_ts(ARG(0), ts, 0, default_zone());
}
PHPN_BUILTIN(gmdate) {
    (void)self_;
    int64_t ts; int us;
    now_ts(&ts, &us);
    if (HAS(1)) ts = phpn_to_int(ARG(1));
    DZone u = {.type = 3, .tz = &tz_utc_zone};
    return format_ts(ARG(0), ts, 0, &u);
}

static void local_now(const DZone *z, int64_t ts, DTm *t) {
    bool d; const char *a;
    tm_from_local(ts + zone_offset(z, ts, &d, &a), t);
}

PHPN_BUILTIN(mktime) {
    (void)self_;
    DZone *z = default_zone();
    int64_t now; int us;
    now_ts(&now, &us);
    DTm t;
    local_now(z, now, &t);
    int64_t f[6] = {t.h, t.i, t.s, t.m, t.d, t.y};
    for (int i = 0; i < 6 && i < argc; i++) if (ARG(i).t != T_NULL) f[i] = phpn_to_int(ARG(i));
    if (argc > 5 && ARG(5).t != T_NULL) { if (f[5] >= 0 && f[5] < 70) f[5] += 2000; else if (f[5] >= 70 && f[5] <= 100) f[5] += 1900; }
    return phpn_int(zone_to_utc(z, local_from_fields(f[5], f[3], f[4], f[0], f[1], f[2])));
}

/* getdate(), localtime(): broken-down time in the default zone */
static void tm_of(int argc, Value *argv, DTm *t, int64_t *ts, bool *dst) {
    int us;
    now_ts(ts, &us);
    if (argc > 0 && ARG(0).t != T_NULL) *ts = phpn_to_int(ARG(0));
    const char *a;
    DZone *z = default_zone();
    tm_from_local(*ts + zone_offset(z, *ts, dst, &a), t);
}

PHPN_BUILTIN(getdate) {
    (void)self_;
    DTm t; int64_t ts; bool dst;
    tm_of(argc, argv, &t, &ts, &dst);
    Value r = phpn_arr(11);
    phpn_arr_set(r.a, phpn_str_cstr("seconds"), phpn_int(t.s));
    phpn_arr_set(r.a, phpn_str_cstr("minutes"), phpn_int(t.i));
    phpn_arr_set(r.a, phpn_str_cstr("hours"), phpn_int(t.h));
    phpn_arr_set(r.a, phpn_str_cstr("mday"), phpn_int(t.d));
    phpn_arr_set(r.a, phpn_str_cstr("wday"), phpn_int(t.wday));
    phpn_arr_set(r.a, phpn_str_cstr("mon"), phpn_int(t.m));
    phpn_arr_set(r.a, phpn_str_cstr("year"), phpn_int(t.y));
    phpn_arr_set(r.a, phpn_str_cstr("yday"), phpn_int(t.yday));
    phpn_arr_set(r.a, phpn_str_cstr("weekday"), phpn_str_cstr(DAYS[t.wday]));
    phpn_arr_set(r.a, phpn_str_cstr("month"), phpn_str_cstr(MONTHS[t.m - 1]));
    phpn_arr_set(r.a, phpn_int(0), phpn_int(ts));
    return r;
}

PHPN_BUILTIN(localtime) {
    (void)self_;
    DTm t; int64_t ts; bool dst;
    tm_of(argc, argv, &t, &ts, &dst);
    bool assoc = argc > 1 && phpn_truthy(ARG(1));
    static const char *keys[] = {"tm_sec", "tm_min", "tm_hour", "tm_mday", "tm_mon", "tm_year", "tm_wday", "tm_yday", "tm_isdst"};
    int64_t v[] = {t.s, t.i, t.h, t.d, t.m - 1, t.y - 1900, t.wday, t.yday, dst};
    Value r = phpn_arr(9);
    for (int i = 0; i < 9; i++) {
        if (assoc) phpn_arr_set(r.a, phpn_str_cstr(keys[i]), phpn_int(v[i]));
        else phpn_arr_push(r.a, phpn_int(v[i]));
    }
    return r;
}

/* strftime()/gmstrftime() (deprecated in PHP 8.1, still used): C locale */
static Value do_strftime(Value fmt, int64_t ts, const DZone *z) {
    bool dst; const char *abbr;
    int32_t off = zone_offset(z, ts, &dst, &abbr);
    DTm t;
    tm_from_local(ts + off, &t);
    fmt = S(fmt);
    Value out = phpn_str("", 0);
    char b[128];
    for (uint32_t i = 0; i < fmt.len; i++) {
        char c = fmt.s->data[i];
        if (c != '%' || i + 1 >= fmt.len) { put(&out, &c, 1); continue; }
        c = fmt.s->data[++i];
        int n = 0;
        int64_t iy;
        int32_t a = off < 0 ? -off : off;
        switch (c) {
        case 'a': n = snprintf(b, sizeof b, "%.3s", DAYS[t.wday]); break;
        case 'A': n = snprintf(b, sizeof b, "%s", DAYS[t.wday]); break;
        case 'd': n = snprintf(b, sizeof b, "%02d", t.d); break;
        case 'e': n = snprintf(b, sizeof b, "%2d", t.d); break;
        case 'j': n = snprintf(b, sizeof b, "%03d", t.yday + 1); break;
        case 'u': n = snprintf(b, sizeof b, "%d", t.wday ? t.wday : 7); break;
        case 'w': n = snprintf(b, sizeof b, "%d", t.wday); break;
        case 'U': n = snprintf(b, sizeof b, "%02d", (t.yday + 7 - t.wday) / 7); break;
        case 'W': n = snprintf(b, sizeof b, "%02d", (t.yday + 7 - (t.wday + 6) % 7) / 7); break;
        case 'V': n = snprintf(b, sizeof b, "%02d", iso_week(&t, &iy)); break;
        case 'G': iso_week(&t, &iy); n = snprintf(b, sizeof b, "%lld", (long long)iy); break;
        case 'g': iso_week(&t, &iy); n = snprintf(b, sizeof b, "%02d", (int)fmod64(iy, 100)); break;
        case 'b': case 'h': n = snprintf(b, sizeof b, "%.3s", MONTHS[t.m - 1]); break;
        case 'B': n = snprintf(b, sizeof b, "%s", MONTHS[t.m - 1]); break;
        case 'm': n = snprintf(b, sizeof b, "%02d", t.m); break;
        case 'y': n = snprintf(b, sizeof b, "%02d", (int)fmod64(t.y, 100)); break;
        case 'Y': n = snprintf(b, sizeof b, "%lld", (long long)t.y); break;
        case 'C': n = snprintf(b, sizeof b, "%02d", (int)fdiv64(t.y, 100)); break;
        case 'H': n = snprintf(b, sizeof b, "%02d", t.h); break;
        case 'k': n = snprintf(b, sizeof b, "%2d", t.h); break;
        case 'I': n = snprintf(b, sizeof b, "%02d", t.h % 12 ? t.h % 12 : 12); break;
        case 'l': n = snprintf(b, sizeof b, "%2d", t.h % 12 ? t.h % 12 : 12); break;
        case 'M': n = snprintf(b, sizeof b, "%02d", t.i); break;
        case 'p': n = snprintf(b, sizeof b, "%s", t.h < 12 ? "AM" : "PM"); break;
        case 'P': n = snprintf(b, sizeof b, "%s", t.h < 12 ? "am" : "pm"); break;
        case 'r': n = snprintf(b, sizeof b, "%02d:%02d:%02d %s", t.h % 12 ? t.h % 12 : 12, t.i, t.s, t.h < 12 ? "AM" : "PM"); break;
        case 'R': n = snprintf(b, sizeof b, "%02d:%02d", t.h, t.i); break;
        case 'S': n = snprintf(b, sizeof b, "%02d", t.s); break;
        case 'T': n = snprintf(b, sizeof b, "%02d:%02d:%02d", t.h, t.i, t.s); break;
        case 'X': n = snprintf(b, sizeof b, "%02d:%02d:%02d", t.h, t.i, t.s); break;
        case 'z': n = snprintf(b, sizeof b, "%c%02d%02d", off < 0 ? '-' : '+', a / 3600, a % 3600 / 60); break;
        case 'Z': n = snprintf(b, sizeof b, "%s", z->type == 1 ? "GMT" : abbr && *abbr ? abbr : "UTC"); break;
        case 'c': n = snprintf(b, sizeof b, "%.3s %.3s %2d %02d:%02d:%02d %lld", DAYS[t.wday], MONTHS[t.m - 1], t.d, t.h, t.i, t.s, (long long)t.y); break;
        case 'D': n = snprintf(b, sizeof b, "%02d/%02d/%02d", t.m, t.d, (int)fmod64(t.y, 100)); break;
        case 'x': n = snprintf(b, sizeof b, "%02d/%02d/%02d", t.m, t.d, (int)fmod64(t.y, 100)); break;
        case 'F': n = snprintf(b, sizeof b, "%lld-%02d-%02d", (long long)t.y, t.m, t.d); break;
        case 's': n = snprintf(b, sizeof b, "%lld", (long long)ts); break;
        case 'n': n = snprintf(b, sizeof b, "\n"); break;
        case 't': n = snprintf(b, sizeof b, "\t"); break;
        case '%': n = snprintf(b, sizeof b, "%%"); break;
        default: n = snprintf(b, sizeof b, "%%%c", c);
        }
        put(&out, b, n);
    }
    return phpn_str_own_finish(out);
}
PHPN_BUILTIN(strftime) {
    (void)self_;
    int64_t ts; int us;
    now_ts(&ts, &us);
    if (HAS(1)) ts = phpn_to_int(ARG(1));
    return do_strftime(ARG(0), ts, default_zone());
}
PHPN_BUILTIN(gmstrftime) {
    (void)self_;
    int64_t ts; int us;
    now_ts(&ts, &us);
    if (HAS(1)) ts = phpn_to_int(ARG(1));
    DZone u = {.type = 3, .tz = &tz_utc_zone};
    return do_strftime(ARG(0), ts, &u);
}


/* ===================== parsing date/time strings (strtotime, new DateTime, modify) =====================
 * A hand-written subset of PHP's timelib grammar with the same semantics: absolute parts (date, time, zone) fill the
 * fields, relative parts accumulate, then timelib's order of adjustments is applied (weekday, relative units,
 * first/last day of, business days). */

#define UNSET_I INT32_MIN
enum { SP_NONE, SP_NTH_WD, SP_LAST_WD, SP_WEEKDAYS };

typedef struct {
    int64_t y;
    int m, d, h, i, s, us;
    bool have_date, have_time, have_zone, have_rel, have_wd;
    int64_t ry, rm, rd, rh, ri, rs, rus;
    int wd, wd_behavior;
    int first_last; /* 1: first day of, 2: last day of */
    int special;
    int64_t special_amount;
    DZone zone;
    const char *err;
    int err_pos;
    char err_char;
} DP;

static void dp_init(DP *p) {
    memset(p, 0, sizeof *p);
    p->y = INT64_MIN;
    p->m = p->d = p->h = p->i = p->s = p->us = UNSET_I;
}
static void unhave_time(DP *p) { p->have_time = false; p->h = p->i = p->s = p->us = 0; }
static bool have_time(DP *p) {
    if (p->have_time) return false;
    p->have_time = true;
    p->h = p->i = p->s = p->us = 0;
    return true;
}

static const char *MONTH_NAMES[] = {"january", "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december"};
static int month_lookup(const char *w, size_t n) {
    static const char *extra[] = {"sept"};
    for (int i = 0; i < 12; i++) {
        size_t full = strlen(MONTH_NAMES[i]);
        if ((n == full || n == 3) && strncmp(w, MONTH_NAMES[i], n) == 0) return i + 1;
    }
    if (n == 4 && strncmp(w, extra[0], 4) == 0) return 9;
    return 0;
}
/* 0..6, or -1 */
static int weekday_lookup(const char *w, size_t n) {
    static const char *full[] = {"sunday", "monday", "tuesday", "wednesday", "thursday", "friday", "saturday"};
    static const struct { const char *s; int d; } ab[] = {{"sun", 0}, {"mon", 1}, {"tue", 2}, {"tues", 2}, {"wed", 3}, {"wednes", 3},
        {"thu", 4}, {"thur", 4}, {"thurs", 4}, {"fri", 5}, {"sat", 6}};
    for (int i = 0; i < 7; i++) if (n == strlen(full[i]) && strncmp(w, full[i], n) == 0) return i;
    for (size_t i = 0; i < sizeof ab / sizeof *ab; i++) if (n == strlen(ab[i].s) && strncmp(w, ab[i].s, n) == 0) return ab[i].d;
    return -1;
}
static int weekday_lookup_ci(const char *w, size_t n) {
    char b[16];
    if (n == 0 || n >= sizeof b) return -1;
    for (size_t i = 0; i < n; i++) b[i] = (char)tolower((unsigned char)w[i]);
    return weekday_lookup(b, n);
}
/* relative text: amount, behavior; returns false if not one */
static bool reltext_lookup(const char *w, size_t n, int64_t *amount, int *behavior) {
    static const char *nums[] = {"first", "second", "third", "fourth", "fifth", "sixth", "seventh", "eighth", "ninth", "tenth", "eleventh", "twelfth"};
    *behavior = 0;
    for (int i = 0; i < 12; i++) if (n == strlen(nums[i]) && strncmp(w, nums[i], n) == 0) { *amount = i + 1; return true; }
    if ((n == 4 && strncmp(w, "last", 4) == 0) || (n == 8 && strncmp(w, "previous", 8) == 0)) { *amount = -1; return true; }
    if (n == 4 && strncmp(w, "next", 4) == 0) { *amount = 1; return true; }
    if (n == 4 && strncmp(w, "this", 4) == 0) { *amount = 0; *behavior = 1; return true; }
    return false;
}
/* relative unit: 'u' us, 's', 'i', 'h', 'd', 'm', 'y', 'w' (weekday name, mult = day), 'W' (weekdays); mult */
static bool unit_lookup(const char *w, size_t n, char *unit, int64_t *mult) {
    static const struct { const char *s; char u; int64_t m; } U[] = {
        {"ms", 'u', 1000}, {"msec", 'u', 1000}, {"msecs", 'u', 1000}, {"millisecond", 'u', 1000}, {"milliseconds", 'u', 1000},
        {"µs", 'u', 1}, {"usec", 'u', 1}, {"usecs", 'u', 1}, {"microsecond", 'u', 1}, {"microseconds", 'u', 1},
        {"sec", 's', 1}, {"secs", 's', 1}, {"second", 's', 1}, {"seconds", 's', 1},
        {"min", 'i', 1}, {"mins", 'i', 1}, {"minute", 'i', 1}, {"minutes", 'i', 1},
        {"hour", 'h', 1}, {"hours", 'h', 1}, {"day", 'd', 1}, {"days", 'd', 1},
        {"week", 'd', 7}, {"weeks", 'd', 7}, {"fortnight", 'd', 14}, {"fortnights", 'd', 14}, {"forthnight", 'd', 14},
        {"month", 'm', 1}, {"months", 'm', 1}, {"year", 'y', 1}, {"years", 'y', 1},
        {"weekday", 'W', 1}, {"weekdays", 'W', 1},
    };
    for (size_t i = 0; i < sizeof U / sizeof *U; i++)
        if (n == strlen(U[i].s) && strncmp(w, U[i].s, n) == 0) { *unit = U[i].u; *mult = U[i].m; return true; }
    int wd = weekday_lookup(w, n);
    if (wd >= 0) { *unit = 'w'; *mult = wd; return true; }
    return false;
}

static void set_relative(DP *p, int64_t amount, int behavior, char unit, int64_t mult, bool keep_time) {
    p->have_rel = true;
    switch (unit) {
    case 'u': p->rus += amount * mult; break;
    case 's': p->rs += amount * mult; break;
    case 'i': p->ri += amount * mult; break;
    case 'h': p->rh += amount * mult; break;
    case 'd': p->rd += amount * mult; break;
    case 'm': p->rm += amount * mult; break;
    case 'y': p->ry += amount * mult; break;
    case 'w':
        p->have_wd = true;
        if (!keep_time) unhave_time(p);
        p->rd += (amount > 0 ? amount - 1 : amount) * 7;
        p->wd = (int)mult;
        p->wd_behavior = behavior;
        break;
    case 'W':
        if (!keep_time) unhave_time(p);
        p->special = SP_WEEKDAYS;
        p->special_amount += amount;
        break;
    }
}

static size_t word_len(const char *s) {
    size_t n = 0;
    while (isalpha((unsigned char)s[n])) n++;
    return n;
}
static const char *skip_sp(const char *s) {
    while (*s == ' ' || *s == '\t' || *s == ',') s++;
    return s;
}
static int digits(const char *s, int max) {
    int n = 0;
    while (n < max && isdigit((unsigned char)s[n])) n++;
    return n;
}
static int64_t num(const char *s, int n) {
    int64_t v = 0;
    for (int i = 0; i < n; i++) v = v * 10 + (s[i] - '0');
    return v;
}
static int frac_us(const char *s, int n) {
    int v = 0;
    for (int i = 0; i < 6; i++) v = v * 10 + (i < n ? s[i] - '0' : 0);
    return v;
}
static int64_t year2(int64_t y, int n) { return n <= 2 ? (y < 70 ? 2000 + y : 1900 + y) : y; }

/* time after the hour digits: ":MM[:SS[.frac]]" and am/pm; p points after the hour; returns end or NULL */
static const char *parse_time_rest(DP *dp, const char *p, int64_t h) {
    int n;
    int64_t mi = 0, se = 0;
    int us = 0;
    bool colon = *p == ':' || *p == '.';
    if (colon && (n = digits(p + 1, 2)) == 2) {
        mi = num(p + 1, 2);
        p += 3;
        if ((*p == ':' || *p == '.') && (n = digits(p + 1, 2)) == 2) {
            se = num(p + 1, 2);
            p += 3;
            if ((*p == '.' || *p == ',') && (n = digits(p + 1, 9)) > 0) { us = frac_us(p + 1, n); p += 1 + n; }
        }
    } else if (colon) {
        return NULL;
    }
    const char *q = p;
    while (*q == ' ' || *q == '\t') q++;
    if ((q[0] == 'a' || q[0] == 'p') && (q[1] == 'm' || (q[1] == '.' && q[2] == 'm')) && !isalpha((unsigned char)q[q[1] == '.' ? 3 + (q[3] == '.') : 2])) {
        if (h < 1 || h > 12) return NULL;
        bool pm = q[0] == 'p';
        h = h % 12 + (pm ? 12 : 0);
        p = q + (q[1] == '.' ? 3 + (q[3] == '.') : 2);
    } else if (!colon) {
        return NULL;
    }
    if (h > 24 || mi > 59 || se > 60) return NULL;
    if (!have_time(dp)) return NULL;
    dp->h = (int)h; dp->i = (int)mi; dp->s = (int)se; dp->us = us;
    return p;
}

static bool set_date(DP *dp, int64_t y, int m, int d) {
    if (dp->have_date) return false;
    dp->have_date = true;
    if (y != INT64_MIN) dp->y = y;
    if (m != UNSET_I) dp->m = m;
    if (d != UNSET_I) dp->d = d;
    return true;
}

/* zone at p: "Z", "UTC", abbreviation, identifier, "+02:00" ; returns end or NULL */
static const char *parse_zone(DP *dp, const char *p, const char *orig_base, const char *base) {
    const char *q = p;
    if (*q == '+' || *q == '-') {
        q++;
        while (isdigit((unsigned char)*q) || *q == ':') q++;
        int32_t off;
        if (!parse_offset(p, (size_t)(q - p), &off)) return NULL;
        if (dp->have_zone) return NULL;
        dp->have_zone = true;
        memset(&dp->zone, 0, sizeof dp->zone);
        dp->zone.type = 1;
        dp->zone.off = off;
        return q;
    }
    if (*q == '(') q++;
    const char *s = q;
    while (isalnum((unsigned char)*q) || *q == '/' || *q == '_' || (*q == '-' && q > s && memchr(s, '/', (size_t)(q - s)))
           || (*q == '+' && q > s && memchr(s, '/', (size_t)(q - s))))
        q++;
    size_t n = (size_t)(q - s);
    if (n == 0) return NULL;
    /* identifiers keep their case from the original string (table lookup is case-insensitive anyway) */
    const char *os = orig_base + (s - base);
    DZone z;
    if ((n == 3 && (strncmp(s, "utc", 3) == 0 || strncmp(s, "gmt", 3) == 0)) && (*q == '+' || *q == '-')) {
        const char *r = q + 1;
        while (isdigit((unsigned char)*r) || *r == ':') r++;
        int32_t off;
        if (parse_offset(q, (size_t)(r - q), &off)) {
            if (dp->have_zone) return NULL;
            dp->have_zone = true;
            memset(&dp->zone, 0, sizeof dp->zone);
            dp->zone.type = 1;
            dp->zone.off = off;
            return r;
        }
    }
    {
        char buf[64];
        if (n >= sizeof buf) return NULL;
        memcpy(buf, os, n);
        buf[n] = 0;
        if (!zone_from_name(buf, n, &z)) return NULL;
    }
    if (dp->have_zone) return NULL;
    dp->have_zone = true;
    dp->zone = z;
    if (*q == ')' && p[0] == '(') q++;
    return q;
}

static bool dp_parse(DP *dp, const char *orig, size_t len) {
    char *lc = phpn_alloc_atomic(len + 1);
    for (size_t i = 0; i < len; i++) lc[i] = (char)tolower((unsigned char)orig[i]);
    lc[len] = 0;
    const char *p = lc;
#define FAIL(msg) do { dp->err = (msg); dp->err_pos = (int)(p - lc); dp->err_char = orig[p - lc]; return false; } while (0)
    while (1) {
        while (*p == ' ' || *p == '\t' || *p == ',' || *p == '\n') p++;
        if (!*p) break;
        if (*p == '@' && (isdigit((unsigned char)p[1]) || (p[1] == '-' && isdigit((unsigned char)p[2])))) {
            const char *q = p + 1;
            int sign = 1;
            if (*q == '-') { sign = -1; q++; }
            int n = digits(q, 19);
            int64_t ts = num(q, n) * sign;
            q += n;
            int us = 0;
            if (*q == '.' && isdigit((unsigned char)q[1])) { int fn = digits(q + 1, 9); us = frac_us(q + 1, fn) * sign; q += 1 + fn; }
            if (dp->have_date || dp->have_time || dp->have_zone) FAIL("Double timezone specification");
            dp->have_rel = true;
            dp->have_date = dp->have_time = true;
            dp->y = 1970; dp->m = 1; dp->d = 1; dp->h = dp->i = dp->s = dp->us = 0;
            dp->rs += ts;
            dp->rus += us;
            dp->have_zone = true;
            memset(&dp->zone, 0, sizeof dp->zone);
            dp->zone.type = 1;
            p = q;
            continue;
        }
        if (isdigit((unsigned char)*p)) {
            int n = digits(p, 20);
            const char *q = p + n;
            int64_t v = num(p, n);
            /* ISO / GNU dates: YYYY-MM-DD, YYYY/MM/DD, YYYY-MM */
            if (n == 4 && (*q == '-' || *q == '/') && isdigit((unsigned char)q[1])) {
                int n2 = digits(q + 1, 2);
                const char *r = q + 1 + n2;
                if (*r == *q && isdigit((unsigned char)r[1])) {
                    int n3 = digits(r + 1, 2);
                    if (num(q + 1, n2) < 1 || num(q + 1, n2) > 12 || num(r + 1, n3) > 31) FAIL("Unexpected character");
                    if (!set_date(dp, v, (int)num(q + 1, n2), (int)num(r + 1, n3))) FAIL("Double date specification");
                    p = r + 1 + n3;
                    if (*p == 't' && isdigit((unsigned char)p[1])) p++;
                    continue;
                }
                if (*q == '-' && !isdigit((unsigned char)*r)) {
                    if (!set_date(dp, v, (int)num(q + 1, n2), 1)) FAIL("Double date specification");
                    p = r;
                    continue;
                }
            }
            /* YYYYMMDD[Thhmmss] */
            if (n == 8 && (*q == 't' || !isalnum((unsigned char)*q))) {
                if (!set_date(dp, num(p, 4), (int)num(p + 4, 2), (int)num(p + 6, 2))) FAIL("Double date specification");
                p = q;
                if (*p == 't' && digits(p + 1, 6) >= 4) {
                    int tn = digits(p + 1, 6);
                    if (!have_time(dp)) FAIL("Double time specification");
                    dp->h = (int)num(p + 1, 2); dp->i = (int)num(p + 3, 2); dp->s = tn >= 6 ? (int)num(p + 5, 2) : 0;
                    p += 1 + tn;
                } else if (*p == 't') {
                    p++;
                }
                continue;
            }
            /* MM/DD[/YYYY] (American) */
            if (n <= 2 && *q == '/' && isdigit((unsigned char)q[1])) {
                int n2 = digits(q + 1, 2);
                const char *r = q + 1 + n2;
                int64_t y = INT64_MIN;
                if (*r == '/' && isdigit((unsigned char)r[1])) {
                    int n3 = digits(r + 1, 4);
                    y = year2(num(r + 1, n3), n3);
                    r += 1 + n3;
                }
                if (!set_date(dp, y, (int)v, (int)num(q + 1, n2))) FAIL("Double date specification");
                p = r;
                continue;
            }
            /* DD-MM-YYYY, DD.MM.YYYY, DD.MM.YY */
            if (n <= 2 && (*q == '-' || *q == '.') && isdigit((unsigned char)q[1])) {
                int n2 = digits(q + 1, 2);
                const char *r = q + 1 + n2;
                if (*r == *q && isdigit((unsigned char)r[1])) {
                    int n3 = digits(r + 1, 4);
                    if (n3 == 4 || (*q == '.' && n3 == 2)) {
                        if (!set_date(dp, year2(num(r + 1, n3), n3), (int)num(q + 1, n2), (int)v)) FAIL("Double date specification");
                        p = r + 1 + n3;
                        continue;
                    }
                }
            }
            /* DD-Mon-YYYY */
            if (n <= 2 && *q == '-' && isalpha((unsigned char)q[1])) {
                size_t wl = word_len(q + 1);
                int mo = month_lookup(q + 1, wl);
                const char *r = q + 1 + wl;
                if (mo && *r == '-' && isdigit((unsigned char)r[1])) {
                    int n3 = digits(r + 1, 4);
                    if (!set_date(dp, year2(num(r + 1, n3), n3), mo, (int)v)) FAIL("Double date specification");
                    p = r + 1 + n3;
                    continue;
                }
            }
            /* time: HH:MM[:SS[.frac]] [am|pm], H am|pm */
            if (n <= 2) {
                const char *r = parse_time_rest(dp, q, v);
                if (r) { p = r; continue; }
            }
            /* N unit [ago] (also "+N" handled below), N monthname [year], Nth */
            {
                const char *r = q;
                if ((r[0] == 's' && r[1] == 't') || (r[0] == 'n' && r[1] == 'd') || (r[0] == 'r' && r[1] == 'd') || (r[0] == 't' && r[1] == 'h')) {
                    if (!isalpha((unsigned char)r[2])) r += 2;
                }
                const char *w = r;
                while (*w == ' ' || *w == '\t' || *w == '-' || *w == '.') w++;
                size_t wl = word_len(w);
                char unit;
                int64_t mult;
                if (wl && r == q && unit_lookup(w, wl, &unit, &mult) && (w == r || *r == ' ' || *r == '\t')) {
                    set_relative(dp, v, 1, unit, mult, true);
                    p = w + wl;
                    continue;
                }
                int mo = wl ? month_lookup(w, wl) : 0;
                if (mo && n <= 2) {
                    const char *e = w + wl;
                    if (*e == '.') e++;
                    const char *e2 = e;
                    while (*e2 == ' ' || *e2 == '\t' || *e2 == ',' || *e2 == '-' || *e2 == '.') e2++;
                    int64_t y = INT64_MIN;
                    int yn = digits(e2, 5);
                    if (yn == 4 && e2[4] != ':') { y = num(e2, 4); e = e2 + 4; }
                    if (!set_date(dp, y, mo, (int)v)) FAIL("Double date specification");
                    p = e;
                    continue;
                }
            }
            /* "2021" alone: HH MM (timelib reads a lone 4-digit number as a time) */
            if (n == 4 && !isalnum((unsigned char)*q) && num(p, 2) < 24 && num(p + 2, 2) < 60) {
                if (!have_time(dp)) FAIL("Double time specification");
                dp->h = (int)num(p, 2); dp->i = (int)num(p + 2, 2);
                p = q;
                continue;
            }
            FAIL("Unexpected character");
        }
        if ((*p == '+' || *p == '-') && isdigit((unsigned char)p[1])) {
            /* relative "+1 day" or a zone offset "+02:00" */
            int sign = *p == '-' ? -1 : 1;
            int n = digits(p + 1, 18);
            const char *q = p + 1 + n;
            const char *w = q;
            while (*w == ' ' || *w == '\t') w++;
            size_t wl = word_len(w);
            char unit;
            int64_t mult;
            if (wl && unit_lookup(w, wl, &unit, &mult)) {
                set_relative(dp, sign * num(p + 1, n), 1, unit, mult, true);
                p = w + wl;
                continue;
            }
            const char *r = parse_zone(dp, p, orig, lc);
            if (!r) FAIL("Unexpected character");
            p = r;
            continue;
        }
        if (*p == 't' && isdigit((unsigned char)p[1])) {
            int n = digits(p + 1, 6);
            const char *r = n <= 2 ? parse_time_rest(dp, p + 1 + n, num(p + 1, n)) : NULL;
            if (!r && n >= 4) {
                if (!have_time(dp)) FAIL("Double time specification");
                dp->h = (int)num(p + 1, 2); dp->i = (int)num(p + 3, 2); dp->s = n >= 6 ? (int)num(p + 5, 2) : 0;
                r = p + 1 + n;
            }
            if (!r) FAIL("Unexpected character");
            p = r;
            continue;
        }
        if (isalpha((unsigned char)*p) || *p == '(') {
            size_t wl = word_len(p);
            const char *w = p;
            const char *after = p + wl;
            if (wl == 3 && strncmp(w, "now", 3) == 0) { p = after; continue; }
            if ((wl == 5 && strncmp(w, "today", 5) == 0) || (wl == 8 && strncmp(w, "midnight", 8) == 0)) { unhave_time(dp); p = after; continue; }
            if (wl == 4 && strncmp(w, "noon", 4) == 0) { unhave_time(dp); have_time(dp); dp->h = 12; p = after; continue; }
            if (wl == 8 && strncmp(w, "tomorrow", 8) == 0) { dp->have_rel = true; unhave_time(dp); dp->rd += 1; p = after; continue; }
            if (wl == 9 && strncmp(w, "yesterday", 9) == 0) { dp->have_rel = true; unhave_time(dp); dp->rd -= 1; p = after; continue; }
            if (wl == 3 && strncmp(w, "ago", 3) == 0) {
                dp->ry = -dp->ry; dp->rm = -dp->rm; dp->rd = -dp->rd; dp->rh = -dp->rh; dp->ri = -dp->ri; dp->rs = -dp->rs; dp->rus = -dp->rus;
                dp->wd = -dp->wd;
                if (dp->wd == 0) dp->wd = -7;
                if (!dp->have_wd) dp->wd = 0;
                if (dp->special == SP_WEEKDAYS) dp->special_amount = -dp->special_amount;
                p = after;
                continue;
            }
            int64_t amount;
            int behavior;
            /* first/last day of */
            if (wl >= 4 && (strncmp(w, "first", 5) == 0 || strncmp(w, "last", 4) == 0) && (wl == 5 || wl == 4)) {
                const char *q = skip_sp(after);
                if (strncmp(q, "day", 3) == 0 && !isalpha((unsigned char)q[3])) {
                    const char *o = skip_sp(q + 3);
                    if (strncmp(o, "of", 2) == 0 && !isalpha((unsigned char)o[2])) {
                        dp->have_rel = true;
                        dp->first_last = w[0] == 'f' ? 1 : 2;
                        p = o + 2;
                        continue;
                    }
                }
            }
            if (reltext_lookup(w, wl, &amount, &behavior)) {
                const char *q = after;
                while (*q == ' ' || *q == '\t') q++;
                size_t ul = word_len(q);
                char unit;
                int64_t mult;
                if (ul && unit_lookup(q, ul, &unit, &mult)) {
                    const char *e = q + ul;
                    /* "<reltext> <weekday> of": nth weekday of the month */
                    if (unit == 'w') {
                        const char *o = e;
                        while (*o == ' ' || *o == '\t') o++;
                        if (strncmp(o, "of", 2) == 0 && !isalpha((unsigned char)o[2])) {
                            dp->have_rel = true;
                            if (amount > 0) { dp->special = SP_NTH_WD; set_relative(dp, amount, 1, unit, mult, false); }
                            else { dp->special = SP_LAST_WD; set_relative(dp, amount, behavior, unit, mult, false); }
                            p = o + 2;
                            continue;
                        }
                    }
                    if (unit == 'd' && mult == 7 && strncmp(q, "week", 4) == 0) {
                        /* "next week", "this week": also sets the weekday (Monday unless one was given) */
                        set_relative(dp, amount, behavior, unit, mult, false);
                        dp->wd_behavior = 2;
                        if (!dp->have_wd) { dp->have_wd = true; dp->wd = 1; }
                        p = e;
                        continue;
                    }
                    set_relative(dp, amount, behavior, unit, mult, false);
                    p = e;
                    continue;
                }
            }
            int wd = weekday_lookup(w, wl);
            if (wd >= 0) {
                dp->have_rel = true;
                dp->have_wd = true;
                unhave_time(dp);
                dp->wd = wd;
                if (dp->wd_behavior != 2) dp->wd_behavior = 1;
                p = after;
                if (*p == '.') p++;
                continue;
            }
            int mo = month_lookup(w, wl);
            if (mo) {
                const char *q = after;
                if (*q == '.') q++;
                const char *r = q;
                while (*r == ' ' || *r == '\t' || *r == '-' || *r == '.') r++;
                int dn = digits(r, 4);
                int day = UNSET_I;
                int64_t y = INT64_MIN;
                if (dn == 4 && r[4] != ':') {
                    y = num(r, 4); /* "June 2021" */
                    day = 1;
                    q = r + 4;
                } else if (dn >= 1 && dn <= 2 && r[dn] != ':') {
                    day = (int)num(r, dn);
                    q = r + dn;
                    if ((q[0] == 's' && q[1] == 't') || (q[0] == 'n' && q[1] == 'd') || (q[0] == 'r' && q[1] == 'd') || (q[0] == 't' && q[1] == 'h')) q += 2;
                    const char *e = q;
                    while (*e == ' ' || *e == '\t' || *e == ',' || *e == '-' || *e == '.') e++;
                    int yn = digits(e, 5);
                    if (yn == 4 && e[4] != ':') { y = num(e, 4); q = e + 4; }
                }
                if (!set_date(dp, y, mo, day)) FAIL("Double date specification");
                p = q;
                continue;
            }
            if ((wl == 2 && (strncmp(w, "am", 2) == 0 || strncmp(w, "pm", 2) == 0))) FAIL("Unexpected character");
            const char *r = parse_zone(dp, p, orig, lc);
            if (r) { p = r; continue; }
            p = w;
            FAIL("The timezone could not be found in the database");
        }
        FAIL("Unexpected character");
    }
#undef FAIL
    return true;
}

static void normalize(int64_t *y, int64_t *m, int64_t *d) {
    int64_t days = days_from_civil(*y + fdiv64(*m - 1, 12), fmod64(*m - 1, 12) + 1, 1) + *d - 1;
    int yy_m, yy_d;
    civil_from_days(days, y, &yy_m, &yy_d);
    *m = yy_m;
    *d = yy_d;
}

/* resolves a parsed string against a base time (ts/us in zone bz) -> ts/us and the zone of the result */
static void dp_resolve(DP *dp, int64_t base_ts, int base_us, const DZone *bz, int64_t *out_ts, int *out_us, DZone *out_zone) {
    DZone z = dp->have_zone ? dp->zone : *bz;
    bool bdst;
    const char *ab;
    int32_t boff = zone_offset(&z, base_ts, &bdst, &ab);
    DTm now;
    tm_from_local(base_ts + boff, &now);
    if (dp->have_date && !dp->have_time) dp->h = dp->i = dp->s = dp->us = 0;
    if (dp->y != INT64_MIN || dp->m != UNSET_I || dp->d != UNSET_I || dp->h != UNSET_I || dp->i != UNSET_I || dp->s != UNSET_I) {
        if (dp->us == UNSET_I) dp->us = 0;
    } else if (dp->us == UNSET_I) {
        dp->us = base_us;
    }
    int64_t y = dp->y != INT64_MIN ? dp->y : now.y;
    int64_t m = dp->m != UNSET_I ? dp->m : now.m, d = dp->d != UNSET_I ? dp->d : now.d;
    int64_t h = dp->h != UNSET_I ? dp->h : now.h, mi = dp->i != UNSET_I ? dp->i : now.i, s = dp->s != UNSET_I ? dp->s : now.s;
    int64_t us = dp->us;
    /* special early */
    if (dp->special == SP_NTH_WD) { d = 1; m += dp->rm; dp->rm = 0; }
    else if (dp->special == SP_LAST_WD) { d = 1; m += dp->rm + 1; dp->rm = 0; }
    normalize(&y, &m, &d);
    if (dp->have_wd) {
        int64_t cur = fmod64(days_from_civil(y, m, d) + 4, 7);
        int64_t wd = dp->wd;
        if (dp->wd_behavior == 2) {
            if (cur == 0 && wd != 0) wd -= 7;
            if (wd == 0 && cur != 0) wd = 7;
            d += wd - cur;
        } else {
            int64_t diff = wd - cur;
            if ((dp->rd < 0 && diff < 0) || (dp->rd >= 0 && diff <= -dp->wd_behavior)) diff += 7;
            if (wd >= 0) d += diff;
            else d -= 7 - (llabs(wd) - cur);
        }
        normalize(&y, &m, &d);
    }
    us += dp->rus;
    s += dp->rs;
    mi += dp->ri;
    h += dp->rh;
    d += dp->rd;
    m += dp->rm;
    y += dp->ry;
    if (dp->first_last == 1) { normalize(&y, &m, &d); d = 1; }
    else if (dp->first_last == 2) { y += fdiv64(m - 1, 12); m = fmod64(m - 1, 12) + 1; d = 0; m++; }
    /* microseconds / seconds carry */
    s += fdiv64(us, 1000000);
    us = fmod64(us, 1000000);
    int64_t secs = h * 3600 + mi * 60 + s;
    d += fdiv64(secs, 86400);
    secs = fmod64(secs, 86400);
    normalize(&y, &m, &d);
    if (dp->special == SP_WEEKDAYS && dp->special_amount == 0) {
        int64_t day = days_from_civil(y, m, d), w = fmod64(day + 4, 7);
        if (w == 6 || w == 0) {
            int mm, dd;
            civil_from_days(day + (w == 6 ? 2 : 1), &y, &mm, &dd);
            m = mm; d = dd;
        }
    } else if (dp->special == SP_WEEKDAYS) {
        int64_t day = days_from_civil(y, m, d);
        int64_t left = dp->special_amount, step = left > 0 ? 1 : -1;
        int64_t cwd = fmod64(day + 4, 7);
        /* starting on a weekend counts from the adjacent weekday, like timelib */
        if (cwd == 0 || cwd == 6) {
            if (step > 0) day += cwd == 6 ? 1 : 0; else day -= cwd == 0 ? 1 : 0;
            left -= 0;
        }
        while (left != 0) {
            day += step;
            int64_t w = fmod64(day + 4, 7);
            if (w != 0 && w != 6) left -= step;
        }
        int mm, dd;
        civil_from_days(day, &y, &mm, &dd);
        m = mm; d = dd;
    }
    int64_t local = days_from_civil(y, m, d) * 86400 + secs;
    *out_ts = zone_to_utc_h(&z, local, bdst);
    *out_us = (int)us;
    *out_zone = z;
}

PHPN_BUILTIN(strtotime) {
    (void)self_;
    Value s = S(ARG(0));
    int64_t base; int bus;
    now_ts(&base, &bus);
    if (HAS(1)) base = phpn_to_int(ARG(1));
    DP dp;
    dp_init(&dp);
    if (s.len == 0 || memchr(s.s->data, 0, s.len) || !dp_parse(&dp, s.s->data, s.len)) return FALSE_V;
    int64_t ts; int us; DZone z;
    dp_resolve(&dp, base, 0, default_zone(), &ts, &us, &z);
    return phpn_int(ts);
}

/* ===================== DateTime objects (lib/DateTime.php) =====================
 * The state lives in the public properties PHP shows for these classes (date, timezone_type, timezone — so
 * var_dump, print_r, json_encode, serialize and var_export match PHP). The exact instant of the last stored value is
 * cached by object, because a wall time in a DST overlap ("02:30" when clocks go back) is ambiguous. */

static Value P(Value o, const char *name) { return phpn_prop_get_quiet(o, name, (uint32_t)strlen(name), NULL, NULL); }
static void PSET(Value o, const char *name, Value v) { phpn_prop_assign(o, name, (uint32_t)strlen(name), NULL, NULL, v); }

static char dt_err[256];
static int dt_err_count;
static int dt_err_pos;
static char dt_err_msg[128];

static bool zone_from_props(Value type, Value name, DZone *z) {
    name = S(name);
    int t = (int)phpn_to_int(type);
    memset(z, 0, sizeof *z);
    if (t == 1) { z->type = 1; return parse_offset(name.s->data, name.len, &z->off); }
    if (t == 2) {
        int a = abbr_find(name.s->data, name.len);
        if (a < 0 || name.len >= sizeof z->abbr) return false;
        z->type = 2;
        z->off = ABBRS[a].off;
        z->dst = ABBRS[a].dst;
        memcpy(z->abbr, name.s->data, name.len);
        z->abbr[name.len] = 0;
        return true;
    }
    if (name.len >= 64) return false;
    char b[64];
    memcpy(b, name.s->data, name.len);
    b[name.len] = 0;
    z->type = 3;
    z->tz = tz_get(b);
    memcpy(z->name, b, name.len + 1);
    return z->tz != NULL;
}

/* keyed by the object and checked against the stored text (the object or the string can be freed by the GC and
 * their memory reused: the cache holds no reference) */
typedef struct { PObj *o; char date[40]; uint32_t len; int ztype; int32_t zoff; char zname[64]; int64_t ts; int us; } DtCache;
static bool dt_cache_hit(const DtCache *c, PObj *o, Value date, const DZone *z) {
    return c->o == o && c->len == date.len && date.len < sizeof c->date && memcmp(c->date, date.s->data, date.len) == 0 && c->ztype == z->type &&
           (z->type == 1 ? c->zoff == z->off : strcmp(c->zname, z->type == 2 ? z->abbr : z->name) == 0);
}
static DtCache dt_cache[512];
static DtCache *dt_slot(PObj *o) { return &dt_cache[((uintptr_t)o >> 4) % (sizeof dt_cache / sizeof *dt_cache)]; }

__attribute__((noreturn)) static void dt_uninit(Value o) {
    phpn_throwf(&cls_Error, "The %s object has not been correctly initialized by its constructor", o.o->cls->name);
}

static void state_load(Value o, int64_t *ts, int *us, DZone *z) {
    Value date = P(o, "date");
    if (date.t != T_STRING || !zone_from_props(P(o, "timezone_type"), P(o, "timezone"), z)) dt_uninit(o);
    DtCache *c = dt_slot(o.o);
    if (dt_cache_hit(c, o.o, date, z)) { *ts = c->ts; *us = c->us; return; }
    const char *s = date.s->data;
    int sign = 1;
    if (*s == '-') { sign = -1; s++; }
    long long y = 0;
    int m = 1, d = 1, h = 0, mi = 0, se = 0, u = 0;
    sscanf(s, "%lld-%d-%d %d:%d:%d.%d", &y, &m, &d, &h, &mi, &se, &u);
    int64_t local = local_from_fields(sign * y, m, d, h, mi, se);
    *ts = zone_to_utc(z, local);
    *us = u;
}

static void state_store(Value o, int64_t ts, int us, const DZone *z) {
    bool dst;
    const char *ab;
    DTm t;
    tm_from_local(ts + zone_offset(z, ts, &dst, &ab), &t);
    char b[96];
    int n = t.y < 0 ? snprintf(b, sizeof b, "-%04lld-%02d-%02d %02d:%02d:%02d.%06d", (long long)-t.y, t.m, t.d, t.h, t.i, t.s, us)
                    : snprintf(b, sizeof b, "%04lld-%02d-%02d %02d:%02d:%02d.%06d", (long long)t.y, t.m, t.d, t.h, t.i, t.s, us);
    Value date = phpn_str(b, (size_t)n);
    PSET(o, "date", date);
    PSET(o, "timezone_type", phpn_int(z->type));
    PSET(o, "timezone", zone_name(z));
    DtCache *c = dt_slot(o.o);
    c->o = o.o;
    c->len = n < (int)sizeof c->date ? (uint32_t)n : 0;
    memcpy(c->date, b, c->len);
    c->ztype = z->type;
    c->zoff = z->off;
    snprintf(c->zname, sizeof c->zname, "%s", z->type == 2 ? z->abbr : z->name);
    c->ts = ts; c->us = us;
}

static void norm_us(int64_t *ts, int64_t *us) {
    *ts += fdiv64(*us, 1000000);
    *us = fmod64(*us, 1000000);
}

static void dp_error(DP *dp, Value str) {
    dt_err_count = 1;
    dt_err_pos = dp->err_pos;
    snprintf(dt_err_msg, sizeof dt_err_msg, "%s", dp->err);
    snprintf(dt_err, sizeof dt_err, "Failed to parse time string (%.*s) at position %d (%c): %s", (int)(str.len > 100 ? 100 : str.len),
             str.s->data, dp->err_pos, dp->err_char ? dp->err_char : ' ', dp->err);
}

/* __dt_init($obj, $time, $tzobj): new DateTime($time, $tz) */
PHPN_BUILTIN(__dt_init) {
    (void)self_; (void)argc;
    Value o = ARG(0), str = S(ARG(1));
    DZone z = *default_zone();
    if (HAS(2) && ARG(2).t == T_OBJECT && !zone_from_props(P(ARG(2), "timezone_type"), P(ARG(2), "timezone"), &z)) dt_uninit(ARG(2));
    int64_t now; int nus;
    now_ts(&now, &nus);
    DP dp;
    dp_init(&dp);
    dt_err_count = 0;
    if (memchr(str.s->data, 0, str.len)) { dp.err = "Unexpected character"; dp.err_pos = (int)((char *)memchr(str.s->data, 0, str.len) - str.s->data); dp_error(&dp, str); return FALSE_V; }
    if (!dp_parse(&dp, str.s->data, str.len)) { dp_error(&dp, str); return FALSE_V; }
    int64_t ts; int us; DZone rz;
    dp_resolve(&dp, now, nus, &z, &ts, &us, &rz);
    int64_t u64 = us;
    norm_us(&ts, &u64);
    state_store(o, ts, (int)u64, &rz);
    return phpn_bool(true);
}
PHPN_BUILTIN(__dt_error) { (void)self_; (void)argc; (void)argv; return phpn_str_cstr(dt_err); }
PHPN_BUILTIN(__dt_last_errors) {
    (void)self_; (void)argc; (void)argv;
    if (!dt_err_count) return FALSE_V;
    Value r = phpn_arr(4), w = phpn_arr(0), e = phpn_arr(1);
    phpn_arr_set(e.a, phpn_int(dt_err_pos), phpn_str_cstr(dt_err_msg));
    phpn_arr_set(r.a, phpn_str_cstr("warning_count"), phpn_int(0));
    phpn_arr_set(r.a, phpn_str_cstr("warnings"), w);
    phpn_arr_set(r.a, phpn_str_cstr("error_count"), phpn_int(1));
    phpn_arr_set(r.a, phpn_str_cstr("errors"), e);
    return r;
}

PHPN_BUILTIN(__dt_format) {
    (void)self_; (void)argc;
    int64_t ts; int us; DZone z;
    state_load(ARG(0), &ts, &us, &z);
    return format_ts(ARG(1), ts, us, &z);
}

PHPN_BUILTIN(__dt_modify) {
    (void)self_; (void)argc;
    Value o = ARG(0), str = S(ARG(1));
    int64_t ts; int us; DZone z;
    state_load(o, &ts, &us, &z);
    DP dp;
    dp_init(&dp);
    dt_err_count = 0;
    if (memchr(str.s->data, 0, str.len) || !dp_parse(&dp, str.s->data, str.len)) {
        if (!dp.err) { dp.err = "Unexpected character"; }
        dp_error(&dp, str);
        return FALSE_V;
    }
    int64_t nts; int nus; DZone rz;
    dp_resolve(&dp, ts, us, &z, &nts, &nus, &rz);
    int64_t u64 = nus;
    norm_us(&nts, &u64);
    state_store(o, nts, (int)u64, &rz);
    return phpn_bool(true);
}

/* __dt_get($obj, what): 0 timestamp, 1 microseconds, 2 offset */
PHPN_BUILTIN(__dt_get) {
    (void)self_; (void)argc;
    int64_t ts; int us; DZone z;
    state_load(ARG(0), &ts, &us, &z);
    int64_t w = phpn_to_int(ARG(1));
    if (w == 0) return phpn_int(ts);
    if (w == 1) return phpn_int(us);
    bool d; const char *a;
    return phpn_int(zone_offset(&z, ts, &d, &a));
}

/* __dt_set_ts($obj, $ts, $us) */
PHPN_BUILTIN(__dt_set_ts) {
    (void)self_; (void)argc;
    int64_t ts; int us; DZone z;
    state_load(ARG(0), &ts, &us, &z);
    int64_t nts = phpn_to_int(ARG(1)), u = argc > 2 ? phpn_to_int(ARG(2)) : 0;
    norm_us(&nts, &u);
    state_store(ARG(0), nts, (int)u, &z);
    return PHPN_NULL;
}

/* __dt_set_tz($obj, $tzobj) */
PHPN_BUILTIN(__dt_set_tz) {
    (void)self_; (void)argc;
    int64_t ts; int us; DZone z, nz;
    state_load(ARG(0), &ts, &us, &z);
    if (!zone_from_props(P(ARG(1), "timezone_type"), P(ARG(1), "timezone"), &nz)) dt_uninit(ARG(1));
    state_store(ARG(0), ts, us, &nz);
    return PHPN_NULL;
}

/* __dt_set_fields($obj, mode, a, b, c, [d]): mode 0 setDate(y, m, d), 1 setTime(h, i, s, us), 2 setISODate(y, w, dow) */
PHPN_BUILTIN(__dt_set_fields) {
    (void)self_;
    int64_t ts; int us; DZone z;
    state_load(ARG(0), &ts, &us, &z);
    bool dst; const char *ab;
    int32_t off = zone_offset(&z, ts, &dst, &ab);
    DTm t;
    tm_from_local(ts + off, &t);
    int64_t mode = phpn_to_int(ARG(1)), a = phpn_to_int(ARG(2)), b = phpn_to_int(ARG(3)), c = argc > 4 ? phpn_to_int(ARG(4)) : 0;
    int64_t local, nus = us;
    if (mode == 0) local = local_from_fields(a, b, c, t.h, t.i, t.s);
    else if (mode == 1) {
        nus = argc > 5 ? phpn_to_int(ARG(5)) : 0;
        local = local_from_fields(t.y, t.m, t.d, a, b, c) + fdiv64(nus, 1000000);
        nus = fmod64(nus, 1000000);
    } else {
        /* ISO week date: Monday of week 1 is the Monday of the week with Jan 4 */
        int64_t jan4 = days_from_civil(a, 1, 4), wd = fmod64(jan4 + 3, 7); /* 0 = Monday */
        int64_t day = jan4 - wd + (b - 1) * 7 + (argc > 4 ? c : 1) - 1;
        local = day * 86400 + t.h * 3600 + t.i * 60 + t.s;
    }
    state_store(ARG(0), zone_to_utc_h(&z, local, dst), (int)nus, &z);
    return PHPN_NULL;
}

static int64_t ival(Value iv, const char *name) { return phpn_to_int(P(iv, name)); }

/* __dt_add($obj, $interval, $sign): y/m/d on the wall clock, h/i/s as elapsed time (timelib_add_wall) */
PHPN_BUILTIN(__dt_add) {
    (void)self_; (void)argc;
    Value o = ARG(0), iv = ARG(1);
    int64_t ts; int us; DZone z;
    state_load(o, &ts, &us, &z);
    int64_t bias = phpn_to_int(ARG(2)) * (ival(iv, "invert") ? -1 : 1);
    int64_t y = ival(iv, "y") * bias, m = ival(iv, "m") * bias, d = ival(iv, "d") * bias;
    double f = phpn_to_float(P(iv, "f"));
    if (y || m || d) {
        bool dst; const char *ab;
        int32_t off = zone_offset(&z, ts, &dst, &ab);
        DTm t;
        tm_from_local(ts + off, &t);
        ts = zone_to_utc_h(&z, local_from_fields(t.y + y, t.m + m, t.d + d, t.h, t.i, t.s), dst);
    }
    ts += bias * (ival(iv, "h") * 3600 + ival(iv, "i") * 60 + ival(iv, "s"));
    int64_t u = us + bias * (int64_t)llround(f * 1000000);
    norm_us(&ts, &u);
    state_store(o, ts, (int)u, &z);
    return PHPN_NULL;
}

/* __dt_diff($a, $b) -> [y, m, d, h, i, s, f, invert, days] */
PHPN_BUILTIN(__dt_diff) {
    (void)self_; (void)argc;
    int64_t t1, t2; int u1, u2; DZone z1, z2;
    state_load(ARG(0), &t1, &u1, &z1);
    state_load(ARG(1), &t2, &u2, &z2);
    int invert = 0;
    if (t2 < t1 || (t2 == t1 && u2 < u1)) {
        int64_t tt = t1; t1 = t2; t2 = tt;
        int uu = u1; u1 = u2; u2 = uu;
        DZone zz = z1; z1 = z2; z2 = zz;
        invert = 1;
    }
    bool same = z1.type == 3 && z2.type == 3 && z1.tz == z2.tz;
    bool d1, d2; const char *ab;
    int32_t o1 = same ? zone_offset(&z1, t1, &d1, &ab) : 0, o2 = same ? zone_offset(&z2, t2, &d2, &ab) : 0;
    if (!same && z1.type != 3 && z2.type != 3 && z1.off == z2.off) { o1 = o2 = z1.off; }
    DTm a, b;
    tm_from_local(t1 + o1, &a);
    tm_from_local(t2 + o2, &b);
    int64_t y = b.y - a.y, m = b.m - a.m, d = b.d - a.d, h = b.h - a.h, i = b.i - a.i, s = b.s - a.s, us = u2 - u1;
    int64_t elapsed = t2 - t1 - (u2 < u1);
    if (same && o1 != o2 && elapsed < 86400) {
        /* within a day across a DST change: the elapsed time */
        int64_t e = elapsed;
        int64_t eu = u2 - u1;
        if (eu < 0) eu += 1000000;
        y = m = d = 0;
        h = e / 3600; i = e / 60 % 60; s = e % 60; us = eu;
    } else {
        if (us < 0) { us += 1000000; s--; }
        while (s < 0) { s += 60; i--; }
        while (i < 0) { i += 60; h--; }
        while (h < 0) { h += 24; d--; }
        /* borrowed days (timelib): the months before the later date, or from the earlier date's month on when inverted */
        int64_t by = invert ? a.y : b.y, bm = invert ? a.m : b.m;
        while (d < 0) {
            if (invert) {
                d += month_days(by, (int)bm);
                if (++bm > 12) { bm = 1; by++; }
            } else {
                if (--bm < 1) { bm = 12; by--; }
                d += month_days(by, (int)bm);
            }
            m--;
        }
        while (m < 0) { m += 12; y--; }
    }
    /* full days between the two (wall clock), like timelib_diff_days */
    int64_t days;
    if (same || o1 == o2) {
        days = days_from_civil(b.y, b.m, b.d) - days_from_civil(a.y, a.m, a.d);
        int64_t sa = a.h * 3600 + a.i * 60 + a.s, sb = b.h * 3600 + b.i * 60 + b.s;
        if (days > 0 && (sb < sa || (sb == sa && u2 < u1))) days--;
        if (same && o1 != o2 && elapsed < 86400) days = 0;
    } else {
        days = elapsed / 86400;
    }
    Value r = phpn_arr(9);
    int64_t v[] = {y, m, d, h, i, s};
    for (int k = 0; k < 6; k++) phpn_arr_push(r.a, phpn_int(v[k]));
    phpn_arr_push(r.a, phpn_float((double)us / 1000000.0));
    phpn_arr_push(r.a, phpn_int(invert));
    phpn_arr_push(r.a, phpn_int(days));
    return r;
}

/* comparison of DateTimeInterface objects (==, <, <=>): called from phpn_cmp_slow/phpn_loose_eq_slow */
static bool is_dt(PClass *c) {
    for (int i = 0; i < c->n_ifaces; i++) if (strcmp(c->ifaces[i]->name, "DateTimeInterface") == 0) return true;
    return false;
}
bool phpn_dt_compare(Value a, Value b, int *res) {
    if (!is_dt(a.o->cls) || !is_dt(b.o->cls)) return false;
    int64_t t1, t2; int u1, u2; DZone z;
    state_load(a, &t1, &u1, &z);
    state_load(b, &t2, &u2, &z);
    *res = t1 != t2 ? (t1 < t2 ? -1 : 1) : (u1 != u2 ? (u1 < u2 ? -1 : 1) : 0);
    return true;
}

/* ---------- DateTime::createFromFormat ---------- */
PHPN_BUILTIN(__dt_from_format) {
    (void)self_; (void)argc;
    Value o = ARG(0), fmt = S(ARG(1)), str = S(ARG(2));
    DZone z = *default_zone();
    if (HAS(3) && ARG(3).t == T_OBJECT && !zone_from_props(P(ARG(3), "timezone_type"), P(ARG(3), "timezone"), &z)) dt_uninit(ARG(3));
    int64_t now; int nus;
    now_ts(&now, &nus);
    int64_t y = INT64_MIN, mo = UNSET_I, d = UNSET_I, h = UNSET_I, mi = UNSET_I, se = UNSET_I, us = UNSET_I, doy = UNSET_I;
    int pm = -1;
    bool reset = false, have_ts = false, have_zone = false;
    int64_t ts_val = 0;
    DZone pz;
    const char *f = fmt.s->data, *fe = f + fmt.len, *s = str.s->data, *se_ = s + str.len;
    dt_err_count = 0;
#define FERR(msg) do { dt_err_count = 1; dt_err_pos = (int)(s - str.s->data); snprintf(dt_err_msg, sizeof dt_err_msg, "%s", msg); \
    snprintf(dt_err, sizeof dt_err, "%s", msg); return FALSE_V; } while (0)
#define NUM(var, maxd) do { const char *q_ = s; int64_t v_ = 0; int neg_ = 0; if (q_ < se_ && (*q_ == '-' || *q_ == '+') && (maxd) > 4) { neg_ = *q_ == '-'; q_++; } \
    const char *st_ = q_; while (q_ < se_ && q_ - st_ < (maxd) && isdigit((unsigned char)*q_)) v_ = v_ * 10 + (*q_++ - '0'); \
    if (q_ == st_) FERR("Unexpected data found."); var = neg_ ? -v_ : v_; s = q_; } while (0)
    for (; f < fe; f++) {
        char c = *f;
        switch (c) {
        case 'd': case 'j': NUM(d, 2); break;
        case 'S': if (se_ - s >= 2) s += 2; else FERR("Unexpected data found."); break;
        case 'z': NUM(doy, 3); break;
        case 'm': case 'n': NUM(mo, 2); break;
        case 'Y': NUM(y, 4); break;
        case 'y': { int64_t v; const char *st = s; NUM(v, 2); y = s - st <= 2 ? year2(v, 2) : v; break; }
        case 'a': case 'A': {
            if (se_ - s < 2) FERR("A meridian could not be found");
            char a0 = (char)tolower((unsigned char)s[0]), a1 = (char)tolower((unsigned char)s[1]);
            if ((a0 != 'a' && a0 != 'p') || a1 != 'm') FERR("A meridian could not be found");
            pm = a0 == 'p';
            s += 2;
            break;
        }
        case 'g': case 'h': case 'G': case 'H': NUM(h, 2); break;
        case 'i': NUM(mi, 2); break;
        case 's': NUM(se, 2); break;
        case 'v': { const char *st = s; int64_t v; NUM(v, 3); if (s - st != 3) FERR("A three digit millisecond could not be found"); us = v * 1000; break; }
        case 'u': { const char *st = s; int64_t v; NUM(v, 6); int n = (int)(s - st); while (n++ < 6) v *= 10; us = v; break; }
        case 'D': case 'l': {
            const char *st = s;
            while (s < se_ && isalpha((unsigned char)*s)) s++;
            if (weekday_lookup_ci(st, (size_t)(s - st)) < 0) FERR("A textual day could not be found");
            break;
        }
        case 'M': case 'F': {
            const char *st = s;
            while (s < se_ && isalpha((unsigned char)*s)) s++;
            char b[16];
            size_t n = (size_t)(s - st);
            if (n == 0 || n >= sizeof b) FERR("A textual month could not be found");
            for (size_t k = 0; k < n; k++) b[k] = (char)tolower((unsigned char)st[k]);
            int m = month_lookup(b, n);
            if (!m) FERR("A textual month could not be found");
            mo = m;
            break;
        }
        case 'U': { int64_t v; const char *q = s; bool neg = false; if (q < se_ && *q == '-') { neg = true; q++; } s = q; NUM(v, 19); ts_val = neg ? -v : v; have_ts = true; break; }
        case 'e': case 'T': case 'O': case 'P': case 'p': {
            const char *st = s;
            if (s < se_ && (*s == '+' || *s == '-')) { s++; while (s < se_ && (isdigit((unsigned char)*s) || *s == ':')) s++; }
            else if (s < se_ && (*s == 'Z' || *s == 'z') && (s + 1 == se_ || !isalpha((unsigned char)s[1]))) s++;
            else while (s < se_ && (isalnum((unsigned char)*s) || *s == '/' || *s == '_' || *s == '-' || *s == '+')) s++;
            size_t n = (size_t)(s - st);
            char b[64];
            if (n == 0 || n >= sizeof b) FERR("The timezone could not be found in the database");
            memcpy(b, st, n);
            b[n] = 0;
            if (!zone_from_name(b, n, &pz)) FERR("The timezone could not be found in the database");
            if (pz.type == 3 && strcasecmp(b, "z") == 0) { memset(&pz, 0, sizeof pz); pz.type = 2; strcpy(pz.abbr, "Z"); }
            have_zone = true;
            break;
        }
        case '#': if (s < se_ && strchr(";:/.,-()", *s)) s++; else FERR("The separation symbol ([;:/.,-]) could not be found"); break;
        case ';': case ':': case '/': case '.': case ',': case '-': case '(': case ')':
            if (s < se_ && *s == c) s++; else FERR("The separation symbol could not be found");
            break;
        case ' ': if (s < se_ && (*s == ' ' || *s == '\t')) s++; else FERR("The separation symbol could not be found"); break;
        case '?': if (s < se_) s++; else FERR("Unexpected data found."); break;
        case '*': while (s < se_ && !strchr(" ,;:/.-()", *s)) s++; break;
        case '!': reset = true; y = INT64_MIN; mo = d = h = mi = se = us = UNSET_I; break;
        case '|': reset = true; break;
        case '+': s = se_; break;
        case '\\': f++; if (f < fe) { if (s < se_ && *s == *f) s++; else FERR("The escaped character could not be found"); } break;
        default: if (s < se_ && *s == c) s++; else FERR("The format separator does not match");
        }
    }
    if (s < se_) FERR("Trailing data");
#undef NUM
#undef FERR
    DZone rz = have_zone ? pz : z;
    if (have_ts) {
        DZone utc = {.type = 1};
        state_store(o, ts_val, us != UNSET_I ? (int)us : 0, have_zone ? &rz : &utc);
        return phpn_bool(true);
    }
    bool dst; const char *ab;
    DTm t;
    tm_from_local(now + zone_offset(&rz, now, &dst, &ab), &t);
    if (h != UNSET_I && pm >= 0) h = h % 12 + (pm ? 12 : 0);
    bool any_time = h != UNSET_I || mi != UNSET_I || se != UNSET_I || us != UNSET_I;
    int64_t Y = y != INT64_MIN ? y : (reset ? 1970 : t.y);
    int64_t M = mo != UNSET_I ? mo : (reset ? 1 : t.m), D = d != UNSET_I ? d : (reset ? 1 : t.d);
    int64_t H = h != UNSET_I ? h : (reset || any_time ? 0 : t.h), I = mi != UNSET_I ? mi : (reset || any_time ? 0 : t.i);
    int64_t SS = se != UNSET_I ? se : (reset || any_time ? 0 : t.s), U = us != UNSET_I ? us : (reset || any_time ? 0 : nus);
    if (doy != UNSET_I) { M = 1; D = doy + 1; }
    int64_t local = local_from_fields(Y, M, D, H, I, SS);
    state_store(o, zone_to_utc_h(&rz, local, dst), (int)U, &rz);
    return phpn_bool(true);
}

/* ---------- DateTimeZone ---------- */
PHPN_BUILTIN(__dt_tz_init) {
    (void)self_; (void)argc;
    Value n = S(ARG(1));
    DZone z;
    if (memchr(n.s->data, 0, n.len) || !zone_from_name(n.s->data, n.len, &z)) return FALSE_V;
    PSET(ARG(0), "timezone_type", phpn_int(z.type));
    PSET(ARG(0), "timezone", zone_name(&z));
    return phpn_bool(true);
}
/* __dt_tz_offset($tz, $ts) */
PHPN_BUILTIN(__dt_tz_offset) {
    (void)self_; (void)argc;
    DZone z;
    if (!zone_from_props(P(ARG(0), "timezone_type"), P(ARG(0), "timezone"), &z)) dt_uninit(ARG(0));
    bool d; const char *a;
    return phpn_int(zone_offset(&z, phpn_to_int(ARG(1)), &d, &a));
}
static Value trans_entry(int64_t ts, int32_t off, bool dst, const char *abbr) {
    Value e = phpn_arr(5);
    phpn_arr_set(e.a, phpn_str_cstr("ts"), phpn_int(ts));
    DZone u = {.type = 3, .tz = &tz_utc_zone};
    phpn_arr_set(e.a, phpn_str_cstr("time"), format_ts(phpn_str_cstr("Y-m-d\\TH:i:sP"), ts, 0, &u));
    phpn_arr_set(e.a, phpn_str_cstr("offset"), phpn_int(off));
    phpn_arr_set(e.a, phpn_str_cstr("isdst"), phpn_bool(dst));
    phpn_arr_set(e.a, phpn_str_cstr("abbr"), phpn_str_cstr(abbr ? abbr : ""));
    return e;
}
/* __dt_tz_transitions($tz, $begin, $end) */
PHPN_BUILTIN(__dt_tz_transitions) {
    (void)self_; (void)argc;
    DZone z;
    if (!zone_from_props(P(ARG(0), "timezone_type"), P(ARG(0), "timezone"), &z)) dt_uninit(ARG(0));
    int64_t begin = phpn_to_int(ARG(1)), end = phpn_to_int(ARG(2));
    Value r = phpn_arr(8);
    bool dst; const char *ab;
    int32_t off = zone_offset(&z, begin, &dst, &ab);
    phpn_arr_push(r.a, trans_entry(begin, off, dst, ab));
    if (z.type != 3) return r;
    /* walk transitions: explicit ones, then the rule's (two per year) */
    const PTz *tz = z.tz;
    for (int i = 0; i < tz->n; i++) {
        if (tz->at[i] <= begin || tz->at[i] >= end) continue;
        const TzType *t = &tz->types[tz->idx[i]];
        phpn_arr_push(r.a, trans_entry(tz->at[i], t->off, t->dst, t->abbr));
    }
    if (tz->has_rule && tz->rule.has_dst) {
        const TzRule *ru = &tz->rule;
        int64_t from = tz->n ? tz->at[tz->n - 1] : INT64_MIN;
        DTm tb, te;
        tm_from_local(begin, &tb);
        tm_from_local(end, &te);
        for (int64_t y = tb.y; y <= te.y && y <= tb.y + 200; y++) {
            int64_t s = rule_local(&ru->start, y) - ru->stdoff, e = rule_local(&ru->end, y) - ru->dstoff;
            int64_t first = s < e ? s : e, second = s < e ? e : s;
            int64_t pts[2] = {first, second};
            for (int k = 0; k < 2; k++) {
                if (pts[k] <= begin || pts[k] >= end || pts[k] <= from) continue;
                bool isd = pts[k] == s;
                phpn_arr_push(r.a, trans_entry(pts[k], isd ? ru->dstoff : ru->stdoff, isd, isd ? ru->dst : ru->std));
            }
        }
    }
    return r;
}
/* __dt_tz_list($group_mask) */
PHPN_BUILTIN(__dt_tz_list) {
    (void)self_; (void)argc;
    int64_t mask = phpn_to_int(ARG(0));
    static const char *groups[] = {"Africa/", "America/", "Antarctica/", "Arctic/", "Asia/", "Atlantic/", "Australia/", "Europe/", "Indian/", "Pacific/"};
    Value r = phpn_arr(450);
    for (int i = 0; i < PHPN_TZ_TABLE_LEN; i++) {
        const char *n = phpn_tz_table[i].name;
        if (mask == 4095) { phpn_arr_push(r.a, phpn_str_cstr(n)); continue; }
        if (!phpn_tz_table[i].canonical) continue;
        bool ok = false;
        if (strcmp(n, "UTC") == 0) ok = (mask & 1024) != 0;
        for (int g = 0; g < 10; g++) if (strncmp(n, groups[g], strlen(groups[g])) == 0 && (mask & (1 << g))) ok = true;
        if (ok) phpn_arr_push(r.a, phpn_str_cstr(n));
    }
    return r;
}

/* ---------- DateInterval ---------- */
/* __dt_interval_parse($spec) -> [y, m, d, h, i, s] or false (ISO 8601 duration: P1Y2M3DT4H5M6S, P2W, P0001-02-03T04:05:06) */
PHPN_BUILTIN(__dt_interval_parse) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    const char *p = s.s->data, *e = p + s.len;
    int64_t v[6] = {0};
    if (p >= e || *p != 'P') return FALSE_V;
    p++;
    if (p >= e) return FALSE_V;
    if (e - p == 17 && p[4] == '-' && p[10] == 'T') {
        if (sscanf(p, "%4lld-%2lld-%2lldT%2lld:%2lld:%2lld", (long long *)&v[0], (long long *)&v[1], (long long *)&v[2], (long long *)&v[3], (long long *)&v[4], (long long *)&v[5]) != 6) return FALSE_V;
    } else {
        bool t = false, any = false;
        while (p < e) {
            if (*p == 'T') { if (t) return FALSE_V; t = true; p++; continue; }
            if (!isdigit((unsigned char)*p)) return FALSE_V;
            int64_t n = 0;
            while (p < e && isdigit((unsigned char)*p)) n = n * 10 + (*p++ - '0');
            if (p >= e) return FALSE_V;
            char u = *p++;
            any = true;
            if (!t && u == 'Y') v[0] = n;
            else if (!t && u == 'M') v[1] = n;
            else if (!t && u == 'W') v[2] += n * 7;
            else if (!t && u == 'D') v[2] += n;
            else if (t && u == 'H') v[3] = n;
            else if (t && u == 'M') v[4] = n;
            else if (t && u == 'S') v[5] = n;
            else return FALSE_V;
        }
        if (!any) return FALSE_V;
    }
    Value r = phpn_arr(6);
    for (int i = 0; i < 6; i++) phpn_arr_push(r.a, phpn_int(v[i]));
    return r;
}
/* __dt_interval_from_string($str) -> [y, m, d, h, i, s, us] or false */
PHPN_BUILTIN(__dt_interval_from_string) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    DP dp;
    dp_init(&dp);
    if (memchr(s.s->data, 0, s.len) || !dp_parse(&dp, s.s->data, s.len)) { dp_error(&dp, s); return FALSE_V; }
    Value r = phpn_arr(7);
    int64_t v[] = {dp.ry, dp.rm, dp.rd, dp.rh, dp.ri, dp.rs, dp.rus};
    for (int i = 0; i < 7; i++) phpn_arr_push(r.a, phpn_int(v[i]));
    return r;
}

/* date_parse($str) */
PHPN_BUILTIN(date_parse) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    DP dp;
    dp_init(&dp);
    bool ok = !memchr(s.s->data, 0, s.len) && dp_parse(&dp, s.s->data, s.len);
    if (dp.have_date && !dp.have_time && ok) { /* fields stay as parsed */ }
    Value r = phpn_arr(16);
#define FLD(k, v, unset) phpn_arr_set(r.a, phpn_str_cstr(k), (unset) ? FALSE_V : phpn_int(v))
    FLD("year", dp.y, dp.y == INT64_MIN);
    FLD("month", dp.m, dp.m == UNSET_I);
    FLD("day", dp.d, dp.d == UNSET_I);
    FLD("hour", dp.h, dp.h == UNSET_I);
    FLD("minute", dp.i, dp.i == UNSET_I);
    FLD("second", dp.s, dp.s == UNSET_I);
#undef FLD
    phpn_arr_set(r.a, phpn_str_cstr("fraction"), dp.us == UNSET_I ? FALSE_V : phpn_float(dp.us / 1000000.0));
    phpn_arr_set(r.a, phpn_str_cstr("warning_count"), phpn_int(0));
    phpn_arr_set(r.a, phpn_str_cstr("warnings"), phpn_arr(0));
    Value errs = phpn_arr(1);
    if (!ok) phpn_arr_set(errs.a, phpn_int(dp.err_pos), phpn_str_cstr(dp.err));
    phpn_arr_set(r.a, phpn_str_cstr("error_count"), phpn_int(ok ? 0 : 1));
    phpn_arr_set(r.a, phpn_str_cstr("errors"), errs);
    phpn_arr_set(r.a, phpn_str_cstr("is_localtime"), phpn_bool(dp.have_zone));
    if (dp.have_zone) {
        phpn_arr_set(r.a, phpn_str_cstr("zone_type"), phpn_int(dp.zone.type));
        if (dp.zone.type == 3) phpn_arr_set(r.a, phpn_str_cstr("tz_id"), zone_name(&dp.zone));
        else {
            phpn_arr_set(r.a, phpn_str_cstr("zone"), phpn_int(dp.zone.off - (dp.zone.type == 2 && dp.zone.dst ? 3600 : 0)));
            phpn_arr_set(r.a, phpn_str_cstr("is_dst"), phpn_bool(dp.zone.type == 2 && dp.zone.dst));
            if (dp.zone.type == 2) phpn_arr_set(r.a, phpn_str_cstr("tz_abbr"), phpn_str_cstr(dp.zone.abbr));
        }
    }
    if (dp.have_rel) {
        Value rel = phpn_arr(8);
        int64_t v[] = {dp.ry, dp.rm, dp.rd, dp.rh, dp.ri, dp.rs};
        const char *k[] = {"year", "month", "day", "hour", "minute", "second"};
        for (int i = 0; i < 6; i++) phpn_arr_set(rel.a, phpn_str_cstr(k[i]), phpn_int(v[i]));
        if (dp.have_wd) phpn_arr_set(rel.a, phpn_str_cstr("weekday"), phpn_int(dp.wd));
        if (dp.special == SP_WEEKDAYS) phpn_arr_set(rel.a, phpn_str_cstr("weekdays"), phpn_int(dp.special_amount));
        if (dp.first_last == 1) phpn_arr_set(rel.a, phpn_str_cstr("first_day_of_month"), phpn_bool(true));
        if (dp.first_last == 2) phpn_arr_set(rel.a, phpn_str_cstr("last_day_of_month"), phpn_bool(true));
        phpn_arr_set(r.a, phpn_str_cstr("relative"), rel);
    }
    return r;
}
