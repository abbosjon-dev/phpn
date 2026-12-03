/* phpn: Windows (mingw-w64) uchun POSIX moslik qatlami. phpn.h orqali faqat _WIN32 da ulanadi. */
#ifndef PHPN_COMPAT_WIN_H
#define PHPN_COMPAT_WIN_H
#ifdef _WIN32
#include <direct.h>
#include <io.h>
#include <stdlib.h>
#include <string.h>

#define mkdir(p, m) _mkdir(p)
#define realpath(p, buf) _fullpath((buf), (p), PATH_MAX)
#ifndef PATH_MAX
#define PATH_MAX 4096
#endif

/* fnmatch: * va ? (glob() o'rnida ishlatiladi) */
#define FNM_NOMATCH 1
static inline int fnmatch(const char *p, const char *s, int flags) {
    (void)flags;
    const char *star = NULL, *ss = NULL;
    while (*s) {
        if (*p == '?' || *p == *s) { p++; s++; continue; }
        if (*p == '*') { star = p++; ss = s; continue; }
        if (star) { p = star + 1; s = ++ss; continue; }
        return FNM_NOMATCH;
    }
    while (*p == '*') p++;
    return *p ? FNM_NOMATCH : 0;
}

/* random()/srandom(): glibc'dagi kabi 31 bitli (xorshift64*) */
static unsigned long long phpn_win_rng = 0x9E3779B97F4A7C15ull;
static inline void srandom(unsigned int seed) { phpn_win_rng = seed * 0x9E3779B97F4A7C15ull + 1; }
static inline long random(void) {
    phpn_win_rng ^= phpn_win_rng >> 12; phpn_win_rng ^= phpn_win_rng << 25; phpn_win_rng ^= phpn_win_rng >> 27;
    return (long)((phpn_win_rng * 2685821657736338717ull) >> 33);
}
static inline int posix_memalign(void **p, size_t align, size_t n) {
    *p = _aligned_malloc(n, align);
    return *p ? 0 : 12;
}
static inline void *memmem(const void *h, size_t hn, const void *n, size_t nn) {
    if (!nn) return (void *)h;
    const char *a = (const char *)h, *b = (const char *)n;
    for (size_t i = 0; i + nn <= hn; i++)
        if (a[i] == b[0] && memcmp(a + i, b, nn) == 0) return (void *)(a + i);
    return NULL;
}
static inline int setenv(const char *k, const char *v, int overwrite) {
    if (!overwrite && getenv(k)) return 0;
    return _putenv_s(k, v) == 0 ? 0 : -1;
}
static inline int unsetenv(const char *k) { return _putenv_s(k, "") == 0 ? 0 : -1; }
#include <time.h>
#define gmtime_r(t, tm) (gmtime_s((tm), (t)) == 0 ? (tm) : NULL)
#define localtime_r(t, tm) (localtime_s((tm), (t)) == 0 ? (tm) : NULL)
static inline long phpn_win_gmtoff(time_t t) {
    struct tm g;
    gmtime_s(&g, &t);
    g.tm_isdst = -1;
    return (long)difftime(t, mktime(&g));
}
#define PHPN_TM_GMTOFF(tm, t) phpn_win_gmtoff(t)
#define PHPN_TM_ZONE(tm) (_tzname[(tm).tm_isdst > 0 ? 1 : 0])
#endif
#endif
