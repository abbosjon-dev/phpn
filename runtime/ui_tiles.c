/* phpn UI: background HTTP GET for map tiles ({map}, lib/View.php Map) — shared by every UI backend.
 *
 *   __ui_tile_fetch(url, user_agent) -> id (> 0), or 0: this build / run does not fetch over the network
 *   __ui_tile_done() -> [[id, status, body, max_age, error], ...]: the requests finished since the last call
 *
 * Each request runs on a worker thread (the web: the browser's fetch()) with plain C buffers; the app's event loop
 * picks the results up (a PhpnLoop task in lib/View.php), decodes and caches them. How a request is made depends
 * on the platform, all without a link-time dependency that a UI app would not have anyway:
 *   Linux, macOS  libcurl loaded with dlopen (libcurl.so.4 / libcurl.4.dylib), when it is there
 *   Windows       WinHTTP (a system DLL, loaded with LoadLibrary)
 *   Android       java.net.HttpURLConnection (runtime/android/pview/PlatformViews.java, set up by ui_android.c)
 *   iOS, macOS    NSURLSession (ui_mapkit.m installs it, replacing libcurl on macOS)
 *   web           fetch() (the tile server must allow CORS; tile.openstreetmap.org does)
 * The headless backend (tests) and scripted runs (PHPN_UI_SCRIPT) fetch nothing unless PHPN_UI_TILES=1;
 * PHPN_UI_TILES=0 turns fetching off everywhere. max_age: seconds from Cache-Control max-age / Expires, -1: none. */
#include "phpn.h"
#include "ui_image.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>

extern double ui_scale; /* ui_soft.c, ui_x11.c */

/* __ui_density() -> physical pixels per logical pixel (the map uses tiles of the next zoom level on dense screens) */
PHPN_BUILTIN(__ui_density) {
    (void)self_; (void)argc; (void)argv;
    return phpn_float(ui_scale > 0 ? ui_scale : 1.0);
}

int ui_tiles_offline = 0; /* set by the headless backend */
bool (*ui_http_prepare_hook)(void) = NULL;
bool (*ui_http_get_hook)(const char *url, const char *ua, UiHttpResult *r) = NULL;

/* ---------- the response's lifetime from its headers ---------- */
static const char *const months[12] = {"Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"};

static long days_from_civil(int y, int m, int d) { /* days since 1970-01-01 (proleptic Gregorian) */
    y -= m <= 2;
    long era = (y >= 0 ? y : y - 399) / 400;
    long yoe = y - era * 400;
    long doy = (153 * (m + (m > 2 ? -3 : 9)) + 2) / 5 + d - 1;
    long doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    return era * 146097 + doe - 719468;
}

/* "Wed, 21 Oct 2015 07:28:00 GMT" -> unix time, -1 when it is not one */
static long long http_date(const char *s) {
    char mon[4] = {0};
    int d, y, hh, mm, ss;
    const char *c = strchr(s, ',');
    if (sscanf(c ? c + 1 : s, " %d %3s %d %d:%d:%d", &d, mon, &y, &hh, &mm, &ss) != 6) return -1;
    for (int i = 0; i < 12; i++)
        if (!strcmp(mon, months[i])) return (long long)days_from_civil(y, i + 1, d) * 86400 + hh * 3600 + mm * 60 + ss;
    return -1;
}

static bool header_is(const char *line, size_t n, const char *name) {
    size_t k = strlen(name);
    if (n <= k || line[k] != ':') return false;
    for (size_t i = 0; i < k; i++) {
        char a = line[i], b = name[i];
        if (a >= 'A' && a <= 'Z') a = (char)(a + 32);
        if (a != b) return false;
    }
    return true;
}

void ui_http_header(UiHttpResult *r, const char *line, size_t n) {
    char v[160];
    if (header_is(line, n, "cache-control")) {
        snprintf(v, sizeof v, "%.*s", (int)(n - 14), line + 14);
        const char *m = strstr(v, "max-age=");
        if (m) r->max_age = atol(m + 8);
        if (strstr(v, "no-store") || strstr(v, "no-cache")) r->max_age = 0;
    } else if (header_is(line, n, "expires") && r->max_age < 0) {
        snprintf(v, sizeof v, "%.*s", (int)(n - 8), line + 8);
        long long t = http_date(v);
        if (t > 0) r->max_age = t > (long long)time(NULL) ? (long)(t - (long long)time(NULL)) : 0;
    }
}

void ui_http_append(UiHttpResult *r, const void *p, size_t n) {
    if (r->len + n + 1 > r->cap) {
        size_t c = r->cap ? r->cap * 2 : 65536;
        while (c < r->len + n + 1) c *= 2;
        char *b = realloc(r->body, c);
        if (!b) return;
        r->body = b;
        r->cap = c;
    }
    memcpy(r->body + r->len, p, n);
    r->len += n;
}

#if defined(__EMSCRIPTEN__)
/* ---------- web: fetch(), polled (no threads) ---------- */
#include <emscripten.h>

EM_JS(int, web_tile_start, (const char *url), {
    var t = Module['phpnTiles'] || (Module['phpnTiles'] = {'n': 0, 'done': []});
    var id = ++t['n'];
    fetch(UTF8ToString(url), {'credentials': 'omit'}).then(function (r) {
        return r['arrayBuffer']().then(function (ab) {
            var cc = r['headers']['get']('cache-control') || '';
            var m = /max-age=(\d+)/.exec(cc);
            t['done'].push([id, r['status'], new Uint8Array(ab), m ? +m[1] : -1, '']);
        });
    }).catch(function (e) { t['done'].push([id, 0, new Uint8Array(0), -1, String((e && e['message']) || e)]); });
    return id;
});
EM_JS(int, web_tile_count, (void), { var t = Module['phpnTiles']; return t ? t['done'].length : 0; });
/* the first finished one: its fields into the out parameters, the body's length returned (copied by web_tile_take) */
EM_JS(int, web_tile_peek, (int *id, int *status, int *max_age, char *err, int errn), {
    var d = Module['phpnTiles']['done'][0];
    HEAP32[id >> 2] = d[0]; HEAP32[status >> 2] = d[1]; HEAP32[max_age >> 2] = d[3];
    stringToUTF8(d[4], err, errn);
    return d[2].length;
});
EM_JS(void, web_tile_take, (char *dst), {
    var d = Module['phpnTiles']['done'].shift();
    HEAPU8.set(d[2], dst);
});

static bool can_fetch(void) {
    const char *e = getenv("PHPN_UI_TILES");
    return !(e && *e == '0');
}

PHPN_BUILTIN(__ui_tile_fetch) {
    (void)self_; (void)argc;
    if (!can_fetch()) return phpn_int(0);
    Value u = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    char *url = malloc(u.len + 1);
    memcpy(url, u.s->data, u.len);
    url[u.len] = 0;
    int id = web_tile_start(url); /* the browser sends its own User-Agent */
    free(url);
    return phpn_int(id);
}

PHPN_BUILTIN(__ui_tile_done) {
    (void)self_; (void)argc; (void)argv;
    int n = web_tile_count();
    Value r = phpn_arr(n > 0 ? n : 1);
    for (int i = 0; i < n; i++) {
        int id = 0, status = 0, max_age = -1;
        char err[160] = {0};
        int len = web_tile_peek(&id, &status, &max_age, err, sizeof err);
        char *b = malloc((size_t)len + 1);
        web_tile_take(b);
        Value e = phpn_arr(5);
        phpn_arr_push(e.a, phpn_int(id));
        phpn_arr_push(e.a, phpn_int(status));
        phpn_arr_push(e.a, phpn_str(b, (size_t)len));
        phpn_arr_push(e.a, phpn_int(max_age));
        phpn_arr_push(e.a, phpn_str_cstr(err));
        phpn_arr_push(r.a, e);
        free(b);
    }
    return r;
}

#else
/* ---------- native: a worker thread per request ---------- */
#include <pthread.h>

#if defined(_WIN32)
#include <windows.h>
#elif !defined(__ANDROID__)
#include <dlfcn.h>
#endif

#if defined(_WIN32)
/* WinHTTP, loaded at run time (winhttp.dll is part of every Windows; no import library needed) */
typedef void *HINTERNET_;
static struct {
    HINTERNET_(WINAPI *Open)(LPCWSTR, DWORD, LPCWSTR, LPCWSTR, DWORD);
    HINTERNET_(WINAPI *Connect)(HINTERNET_, LPCWSTR, WORD, DWORD);
    HINTERNET_(WINAPI *OpenRequest)(HINTERNET_, LPCWSTR, LPCWSTR, LPCWSTR, LPCWSTR, LPCWSTR *, DWORD);
    BOOL(WINAPI *SendRequest)(HINTERNET_, LPCWSTR, DWORD, LPVOID, DWORD, DWORD, DWORD_PTR);
    BOOL(WINAPI *ReceiveResponse)(HINTERNET_, LPVOID);
    BOOL(WINAPI *QueryHeaders)(HINTERNET_, DWORD, LPCWSTR, LPVOID, LPDWORD, LPDWORD);
    BOOL(WINAPI *ReadData)(HINTERNET_, LPVOID, DWORD, LPDWORD);
    BOOL(WINAPI *CloseHandle)(HINTERNET_);
    BOOL(WINAPI *SetTimeouts)(HINTERNET_, int, int, int, int);
    BOOL(WINAPI *CrackUrl)(LPCWSTR, DWORD, DWORD, void *);
} wh;
static bool wh_loaded;

typedef struct { /* URL_COMPONENTS */
    DWORD dwStructSize;
    LPWSTR lpszScheme; DWORD dwSchemeLength; int nScheme;
    LPWSTR lpszHostName; DWORD dwHostNameLength; WORD nPort;
    LPWSTR lpszUserName; DWORD dwUserNameLength;
    LPWSTR lpszPassword; DWORD dwPasswordLength;
    LPWSTR lpszUrlPath; DWORD dwUrlPathLength;
    LPWSTR lpszExtraInfo; DWORD dwExtraInfoLength;
} WhUrl;

static wchar_t *wide(const char *s) {
    int n = MultiByteToWideChar(CP_UTF8, 0, s, -1, NULL, 0);
    wchar_t *w = malloc(sizeof(wchar_t) * (size_t)(n > 0 ? n : 1));
    if (n > 0) MultiByteToWideChar(CP_UTF8, 0, s, -1, w, n);
    else w[0] = 0;
    return w;
}

static bool win_prepare(void) {
    if (wh_loaded) return true;
    HMODULE m = LoadLibraryW(L"winhttp.dll");
    if (!m) return false;
#define WH(f) (*(FARPROC *)&wh.f = GetProcAddress(m, "WinHttp" #f)) != NULL
    if (!(WH(Open) && WH(Connect) && WH(OpenRequest) && WH(SendRequest) && WH(ReceiveResponse) && WH(QueryHeaders) &&
          WH(ReadData) && WH(CloseHandle) && WH(SetTimeouts) && WH(CrackUrl)))
        return false;
#undef WH
    return wh_loaded = true;
}

static bool win_get(const char *url, const char *ua, UiHttpResult *r) {
    wchar_t *wu = wide(url), *wua = wide(ua);
    HINTERNET_ ses = wh.Open(wua, 4 /* WINHTTP_ACCESS_TYPE_AUTOMATIC_PROXY (Windows 8.1+) */, NULL, NULL, 0);
    if (!ses) ses = wh.Open(wua, 0 /* WINHTTP_ACCESS_TYPE_DEFAULT_PROXY */, NULL, NULL, 0);
    HINTERNET_ con = NULL, req = NULL;
    bool ok = false;
    WhUrl c = {0};
    c.dwStructSize = sizeof c;
    c.dwHostNameLength = c.dwUrlPathLength = c.dwExtraInfoLength = c.dwSchemeLength = (DWORD)-1;
    if (!ses || !wh.CrackUrl(wu, 0, 0, &c)) { snprintf(r->err, sizeof r->err, "bad URL"); goto out; }
    wh.SetTimeouts(ses, 10000, 10000, 15000, 30000);
    wchar_t host[256];
    size_t hn = c.dwHostNameLength < 255 ? c.dwHostNameLength : 255;
    memcpy(host, c.lpszHostName, hn * sizeof(wchar_t));
    host[hn] = 0;
    con = wh.Connect(ses, host, c.nPort, 0);
    req = con ? wh.OpenRequest(con, L"GET", c.lpszUrlPath, NULL, NULL, NULL, c.nScheme == 2 /* https */ ? 0x00800000 /* SECURE */ : 0) : NULL;
    if (!req || !wh.SendRequest(req, NULL, 0, NULL, 0, 0, 0) || !wh.ReceiveResponse(req, NULL)) {
        snprintf(r->err, sizeof r->err, "WinHTTP error %lu", (unsigned long)GetLastError());
        goto out;
    }
    DWORD status = 0, sz = sizeof status, idx = 0;
    wh.QueryHeaders(req, 19 /* STATUS_CODE */ | 0x20000000 /* FLAG_NUMBER */, NULL, &status, &sz, &idx);
    r->status = (int)status;
    /* the raw headers (CRLF-separated) for Cache-Control / Expires */
    sz = 0;
    wh.QueryHeaders(req, 22 /* RAW_HEADERS_CRLF */, NULL, NULL, &sz, &idx);
    if (sz > 0) {
        wchar_t *hw = malloc(sz + sizeof(wchar_t));
        idx = 0;
        if (hw && wh.QueryHeaders(req, 22, NULL, hw, &sz, &idx)) {
            hw[sz / sizeof(wchar_t)] = 0;
            int n = WideCharToMultiByte(CP_UTF8, 0, hw, -1, NULL, 0, NULL, NULL);
            char *h = malloc((size_t)(n > 0 ? n : 1));
            if (h && n > 0) {
                WideCharToMultiByte(CP_UTF8, 0, hw, -1, h, n, NULL, NULL);
                for (char *l = h; *l;) {
                    size_t k = strcspn(l, "\r\n");
                    ui_http_header(r, l, k);
                    l += k;
                    while (*l == '\r' || *l == '\n') l++;
                }
            }
            free(h);
        }
        free(hw);
    }
    char buf[16384];
    DWORD got = 0;
    while (wh.ReadData(req, buf, sizeof buf, &got) && got > 0) ui_http_append(r, buf, got);
    ok = true;
out:
    if (req) wh.CloseHandle(req);
    if (con) wh.CloseHandle(con);
    if (ses) wh.CloseHandle(ses);
    free(wu);
    free(wua);
    return ok;
}

#elif !defined(__ANDROID__)
/* libcurl through dlopen: the few calls and option numbers of its stable ABI (curl/curl.h) */
static void *curl_lib;
static int (*c_global_init)(long);
static void *(*c_easy_init)(void);
static int (*c_easy_setopt)(void *, int, ...);
static int (*c_easy_perform)(void *);
static int (*c_easy_getinfo)(void *, int, ...);
static void (*c_easy_cleanup)(void *);
static const char *(*c_easy_strerror)(int);
enum {
    C_URL = 10002, C_USERAGENT = 10018, C_WRITEDATA = 10001, C_WRITEFUNCTION = 20011, C_HEADERDATA = 10029,
    C_HEADERFUNCTION = 20079, C_FOLLOWLOCATION = 52, C_TIMEOUT = 13, C_CONNECTTIMEOUT = 78, C_NOSIGNAL = 99,
    C_ACCEPT_ENCODING = 10102, C_INFO_RESPONSE_CODE = 0x200002
};

static bool curl_prepare(void) {
    if (curl_lib) return true;
    static const char *const names[] = {
#ifdef __APPLE__
        "/usr/lib/libcurl.4.dylib", "libcurl.4.dylib", "libcurl.dylib",
#else
        "libcurl.so.4", "libcurl-gnutls.so.4", "libcurl-nss.so.4", "libcurl.so",
#endif
    };
    for (size_t i = 0; i < sizeof names / sizeof *names && !curl_lib; i++) curl_lib = dlopen(names[i], RTLD_NOW | RTLD_LOCAL);
    if (!curl_lib) return false;
#define SYM(v, n) (*(void **)&v = dlsym(curl_lib, n)) != NULL
    if (!(SYM(c_global_init, "curl_global_init") && SYM(c_easy_init, "curl_easy_init") && SYM(c_easy_setopt, "curl_easy_setopt") &&
          SYM(c_easy_perform, "curl_easy_perform") && SYM(c_easy_getinfo, "curl_easy_getinfo") &&
          SYM(c_easy_cleanup, "curl_easy_cleanup") && SYM(c_easy_strerror, "curl_easy_strerror"))) {
        dlclose(curl_lib);
        curl_lib = NULL;
        return false;
    }
#undef SYM
    c_global_init(3 /* CURL_GLOBAL_ALL; not thread-safe: here, on the app thread, before any worker */);
    return true;
}

static size_t curl_body(char *p, size_t sz, size_t n, void *ud) {
    ui_http_append((UiHttpResult *)ud, p, sz * n);
    return sz * n;
}

static size_t curl_head(char *p, size_t sz, size_t n, void *ud) {
    size_t k = sz * n;
    while (k > 0 && (p[k - 1] == '\r' || p[k - 1] == '\n')) k--;
    ui_http_header((UiHttpResult *)ud, p, k);
    return sz * n;
}

static bool curl_get(const char *url, const char *ua, UiHttpResult *r) {
    void *h = c_easy_init();
    if (!h) { snprintf(r->err, sizeof r->err, "curl_easy_init failed"); return false; }
    c_easy_setopt(h, C_URL, url);
    c_easy_setopt(h, C_USERAGENT, ua);
    c_easy_setopt(h, C_WRITEFUNCTION, curl_body);
    c_easy_setopt(h, C_WRITEDATA, (void *)r);
    c_easy_setopt(h, C_HEADERFUNCTION, curl_head);
    c_easy_setopt(h, C_HEADERDATA, (void *)r);
    c_easy_setopt(h, C_FOLLOWLOCATION, 1L);
    c_easy_setopt(h, C_CONNECTTIMEOUT, 10L);
    c_easy_setopt(h, C_TIMEOUT, 30L);
    c_easy_setopt(h, C_NOSIGNAL, 1L);
    c_easy_setopt(h, C_ACCEPT_ENCODING, "");
    int rc = c_easy_perform(h);
    long code = 0;
    if (rc == 0) c_easy_getinfo(h, C_INFO_RESPONSE_CODE, &code);
    else snprintf(r->err, sizeof r->err, "%s", c_easy_strerror(rc));
    r->status = (int)code;
    c_easy_cleanup(h);
    return rc == 0;
}
#endif

typedef struct Job {
    int id;
    char *url, *ua;
    UiHttpResult r;
    struct Job *next;
} Job;

static pthread_mutex_t mu = PTHREAD_MUTEX_INITIALIZER;
static Job *done_head = NULL, *done_tail = NULL; /* under mu */
static int next_id = 0;
static int ready = 0; /* 0: not tried, 1: can fetch, -1: cannot */

static void *worker(void *arg) {
    Job *j = arg;
    if (!ui_http_get_hook(j->url, j->ua, &j->r) && !j->r.err[0]) snprintf(j->r.err, sizeof j->r.err, "request failed");
    pthread_mutex_lock(&mu);
    if (done_tail) done_tail->next = j;
    else done_head = j;
    done_tail = j;
    pthread_mutex_unlock(&mu);
    return NULL;
}

static bool can_fetch(void) {
    if (ready) return ready > 0;
    const char *e = getenv("PHPN_UI_TILES");
    bool forced = e && *e == '1';
    ready = -1;
    if (e && *e == '0') return false;
    if (!forced && (ui_tiles_offline || getenv("PHPN_UI_SCRIPT"))) return false; /* tests: no network */
    if (!ui_http_get_hook) { /* the platform's default */
#if defined(_WIN32)
        if (win_prepare()) ui_http_get_hook = win_get;
#elif !defined(__ANDROID__)
        if (curl_prepare()) ui_http_get_hook = curl_get;
#endif
    }
    if (ui_http_prepare_hook && !ui_http_prepare_hook()) ui_http_get_hook = NULL;
    if (ui_http_get_hook) ready = 1;
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] map tiles: %s\n", ready > 0 ? "fetching enabled" : "no HTTP client, drawing the grid");
    return ready > 0;
}

PHPN_BUILTIN(__ui_tile_fetch) {
    (void)self_; (void)argc;
    if (!can_fetch()) return phpn_int(0);
    Value u = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    Value a = argv[1].t == T_STRING ? argv[1] : phpn_to_str(argv[1]);
    Job *j = calloc(1, sizeof *j);
    j->url = malloc(u.len + 1);
    memcpy(j->url, u.s->data, u.len);
    j->url[u.len] = 0;
    j->ua = malloc(a.len + 1);
    memcpy(j->ua, a.s->data, a.len);
    j->ua[a.len] = 0;
    j->r.max_age = -1;
    j->id = ++next_id;
    int id = j->id;
    pthread_t t;
    pthread_attr_t at;
    pthread_attr_init(&at);
    pthread_attr_setdetachstate(&at, PTHREAD_CREATE_DETACHED);
    pthread_attr_setstacksize(&at, 256 * 1024);
    if (pthread_create(&t, &at, worker, j) != 0) {
        snprintf(j->r.err, sizeof j->r.err, "no thread");
        worker(j);
    }
    pthread_attr_destroy(&at);
    return phpn_int(id);
}

PHPN_BUILTIN(__ui_tile_done) {
    (void)self_; (void)argc; (void)argv;
    pthread_mutex_lock(&mu);
    Job *list = done_head;
    done_head = done_tail = NULL;
    pthread_mutex_unlock(&mu);
    Value r = phpn_arr(4);
    while (list) {
        Job *j = list;
        list = j->next;
        Value e = phpn_arr(5);
        phpn_arr_push(e.a, phpn_int(j->id));
        phpn_arr_push(e.a, phpn_int(j->r.status));
        phpn_arr_push(e.a, phpn_str(j->r.body ? j->r.body : "", j->r.len));
        phpn_arr_push(e.a, phpn_int(j->r.max_age));
        phpn_arr_push(e.a, phpn_str_cstr(j->r.err));
        phpn_arr_push(r.a, e);
        free(j->r.body);
        free(j->url);
        free(j->ua);
        free(j);
    }
    return r;
}
#endif
