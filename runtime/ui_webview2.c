/* phpn UI: {webview} on Windows as a Microsoft Edge WebView2 (ui_pview.c hooks, installed by ui_win32.c).
 *
 * No build-time dependency: WebView2Loader.dll (next to the .exe, or PHPN_WEBVIEW2_LOADER) is loaded with
 * LoadLibrary when the first web view is drawn, and only if it is there and finds an installed WebView2 Runtime
 * (GetAvailableCoreWebView2BrowserVersionString) does the backend claim web views; otherwise supports() is false and
 * the app draws its fallback (the "Open in browser" card), as before. The COM interfaces are called from C through
 * their vtables: only the slots used here are named (their order is the one of WebView2.h, SDK 1.0.2903).
 *
 * Each web view is a child window ("box") of the app's window at the visible part of the widget's box; the WebView2
 * controller is parented to it with its bounds at the full box (offset by what is clipped away), so scrolling clips
 * it like the drawn content. Creation is asynchronous (environment, then controller, then the bridge script);
 * what arrives in between is applied when the controller is ready. Everything runs on the UI thread: WebView2's
 * callbacks are dispatched by the message pump in ui_plat_poll.
 *   url / html   Navigate / NavigateToString (a new value reloads)
 *   eval         ExecuteScript each time the value changes and after each load; its JSON result -> "result"
 *   bridge       window.phpn.postMessage(text) -> chrome.webview.postMessage -> WebMessageReceived -> "message"
 *   events       "load" (the URL) after a successful navigation, "error" (WebView2's error status) otherwise */
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>
#include <objbase.h>

#include "ui_platform.h"
#include "ui_image.h"

#include <stdarg.h>
#include <stddef.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

/* ---------- the WebView2 COM interfaces (vtable layouts of WebView2.h) ---------- */
typedef struct { INT64 value; } WvToken; /* EventRegistrationToken */

#define WV_IUNKNOWN(T)                                                                                                  \
    HRESULT(STDMETHODCALLTYPE *QueryInterface)(T *, REFIID, void **);                                                   \
    ULONG(STDMETHODCALLTYPE *AddRef)(T *);                                                                              \
    ULONG(STDMETHODCALLTYPE *Release)(T *)

typedef struct WvEnv WvEnv;
typedef struct WvController WvController;
typedef struct WvCore WvCore;
typedef struct WvNavArgs WvNavArgs;
typedef struct WvMsgArgs WvMsgArgs;

typedef struct {
    WV_IUNKNOWN(WvEnv);
    HRESULT(STDMETHODCALLTYPE *CreateCoreWebView2Controller)(WvEnv *, HWND, void *handler);
} WvEnvVtbl;
struct WvEnv { const WvEnvVtbl *lpVtbl; };

typedef struct {
    WV_IUNKNOWN(WvController);
    void *get_IsVisible;                                                    /* 3 */
    HRESULT(STDMETHODCALLTYPE *put_IsVisible)(WvController *, BOOL);        /* 4 */
    void *get_Bounds;                                                       /* 5 */
    HRESULT(STDMETHODCALLTYPE *put_Bounds)(WvController *, RECT);           /* 6 */
    void *slots7_11[5];                                                     /* zoom factor ... SetBoundsAndZoomFactor */
    HRESULT(STDMETHODCALLTYPE *MoveFocus)(WvController *, int);             /* 12 */
    void *slots13_21[9];                                                    /* focus / accelerator events, get_ParentWindow */
    HRESULT(STDMETHODCALLTYPE *put_ParentWindow)(WvController *, HWND);     /* 22 */
    HRESULT(STDMETHODCALLTYPE *NotifyParentWindowPositionChanged)(WvController *); /* 23 */
    HRESULT(STDMETHODCALLTYPE *Close)(WvController *);                      /* 24 */
    HRESULT(STDMETHODCALLTYPE *get_CoreWebView2)(WvController *, WvCore **); /* 25 */
} WvControllerVtbl;
struct WvController { const WvControllerVtbl *lpVtbl; };

typedef struct {
    WV_IUNKNOWN(WvCore);
    void *get_Settings;                                                                   /* 3 */
    HRESULT(STDMETHODCALLTYPE *get_Source)(WvCore *, LPWSTR *);                           /* 4 */
    HRESULT(STDMETHODCALLTYPE *Navigate)(WvCore *, LPCWSTR);                              /* 5 */
    HRESULT(STDMETHODCALLTYPE *NavigateToString)(WvCore *, LPCWSTR);                      /* 6 */
    void *slots7_14[8];                                                                   /* navigation starting ... history */
    HRESULT(STDMETHODCALLTYPE *add_NavigationCompleted)(WvCore *, void *, WvToken *);     /* 15 */
    HRESULT(STDMETHODCALLTYPE *remove_NavigationCompleted)(WvCore *, WvToken);            /* 16 */
    void *slots17_26[10];                                                                 /* frames, dialogs, permissions, process */
    HRESULT(STDMETHODCALLTYPE *AddScriptToExecuteOnDocumentCreated)(WvCore *, LPCWSTR, void *); /* 27 */
    void *RemoveScriptToExecuteOnDocumentCreated;                                         /* 28 */
    HRESULT(STDMETHODCALLTYPE *ExecuteScript)(WvCore *, LPCWSTR, void *);                 /* 29 */
    void *slots30_33[4];                                                                  /* CapturePreview ... PostWebMessageAsString */
    HRESULT(STDMETHODCALLTYPE *add_WebMessageReceived)(WvCore *, void *, WvToken *);      /* 34 */
    HRESULT(STDMETHODCALLTYPE *remove_WebMessageReceived)(WvCore *, WvToken);             /* 35 */
    void *slots36_42[7];                                                                  /* DevTools, history */
    HRESULT(STDMETHODCALLTYPE *Stop)(WvCore *);                                           /* 43 */
} WvCoreVtbl;
struct WvCore { const WvCoreVtbl *lpVtbl; };

typedef struct {
    WV_IUNKNOWN(WvNavArgs);
    HRESULT(STDMETHODCALLTYPE *get_IsSuccess)(WvNavArgs *, BOOL *);
    HRESULT(STDMETHODCALLTYPE *get_WebErrorStatus)(WvNavArgs *, int *);
} WvNavArgsVtbl;
struct WvNavArgs { const WvNavArgsVtbl *lpVtbl; };

typedef struct {
    WV_IUNKNOWN(WvMsgArgs);
    void *get_Source;
    void *get_WebMessageAsJson;
    HRESULT(STDMETHODCALLTYPE *TryGetWebMessageAsString)(WvMsgArgs *, LPWSTR *);
} WvMsgArgsVtbl;
struct WvMsgArgs { const WvMsgArgsVtbl *lpVtbl; };

_Static_assert(offsetof(WvControllerVtbl, get_CoreWebView2) == 25 * sizeof(void *), "ICoreWebView2Controller layout");
_Static_assert(offsetof(WvCoreVtbl, NavigateToString) == 6 * sizeof(void *), "ICoreWebView2 layout");
_Static_assert(offsetof(WvCoreVtbl, add_NavigationCompleted) == 15 * sizeof(void *), "ICoreWebView2 layout");
_Static_assert(offsetof(WvCoreVtbl, AddScriptToExecuteOnDocumentCreated) == 27 * sizeof(void *), "ICoreWebView2 layout");
_Static_assert(offsetof(WvCoreVtbl, ExecuteScript) == 29 * sizeof(void *), "ICoreWebView2 layout");
_Static_assert(offsetof(WvCoreVtbl, add_WebMessageReceived) == 34 * sizeof(void *), "ICoreWebView2 layout");
_Static_assert(offsetof(WvCoreVtbl, Stop) == 43 * sizeof(void *), "ICoreWebView2 layout");

/* ---------- state ---------- */
typedef struct Wv {
    int64_t id;
    HWND box;               /* the child window at the visible part */
    WvController *ctl;      /* NULL until created */
    WvCore *core;
    WvToken nav_tok, msg_tok;
    bool dead;              /* destroyed while the controller was being created */
    bool creating;          /* CreateCoreWebView2Controller is on its way */
    bool ready;             /* the bridge script is in place: props can be applied */
    bool loaded;            /* a page finished loading (eval may run) */
    bool hidden;
    RECT inner;             /* the controller's bounds in the box (physical px) */
    char *props;            /* the latest props JSON */
    char *url, *html, *eval; /* what was applied */
    struct Wv *next;        /* waiting for the environment */
} Wv;

static HMODULE loader = NULL;
static HRESULT(STDAPICALLTYPE *create_env)(PCWSTR, PCWSTR, void *, void *) = NULL;
static int state = 0;          /* 0: not tried, 1: available, -1: not available */
static WvEnv *env = NULL;
static bool env_pending = false;
static Wv *waiting = NULL;     /* views created before the environment was ready */
static HWND parent = NULL;
static ATOM box_class = 0;
#define WV_MAX 64
static Wv *live[WV_MAX]; /* the views by id (scripted input) */

static const wchar_t bridge[] = L"window.phpn=window.phpn||{postMessage:function(m){window.chrome.webview.postMessage(String(m));}};";

static void trace(const char *fmt, ...) {
    if (!getenv("PHPN_UI_TRACE")) return;
    va_list ap;
    va_start(ap, fmt);
    fputs("[ui] ", stderr);
    vfprintf(stderr, fmt, ap);
    fputc('\n', stderr);
    va_end(ap);
}

static wchar_t *widen(const char *s) {
    int n = MultiByteToWideChar(CP_UTF8, 0, s, -1, NULL, 0);
    wchar_t *w = malloc(sizeof(wchar_t) * (size_t)(n > 0 ? n : 1));
    if (n > 0) MultiByteToWideChar(CP_UTF8, 0, s, -1, w, n);
    else w[0] = 0;
    return w;
}

static char *narrow(const wchar_t *w) {
    int n = WideCharToMultiByte(CP_UTF8, 0, w ? w : L"", -1, NULL, 0, NULL, NULL);
    char *s = malloc((size_t)(n > 0 ? n : 1));
    if (n > 0) WideCharToMultiByte(CP_UTF8, 0, w ? w : L"", -1, s, n, NULL, NULL);
    else s[0] = 0;
    return s;
}

/* the string value of "key" in a flat JSON object (json_encode output), malloc'd; NULL: missing / not a string */
static char *json_str(const char *json, const char *key) {
    char pat[40];
    snprintf(pat, sizeof pat, "\"%s\":\"", key);
    const char *p = json ? strstr(json, pat) : NULL;
    if (!p) return NULL;
    p += strlen(pat);
    size_t cap = strlen(p) + 1, n = 0;
    char *out = malloc(cap);
    while (*p && *p != '"') {
        unsigned c = (unsigned char)*p++;
        if (c != '\\') { out[n++] = (char)c; continue; }
        c = (unsigned char)*p++;
        switch (c) {
        case 'n': out[n++] = '\n'; break;
        case 'r': out[n++] = '\r'; break;
        case 't': out[n++] = '\t'; break;
        case 'b': out[n++] = '\b'; break;
        case 'f': out[n++] = '\f'; break;
        case 'u': {
            unsigned u = 0;
            for (int i = 0; i < 4 && *p; i++, p++) u = u * 16 + (unsigned)(*p <= '9' ? *p - '0' : (*p | 32) - 'a' + 10);
            if (u >= 0xD800 && u < 0xDC00 && p[0] == '\\' && p[1] == 'u') {
                unsigned lo = 0;
                for (int i = 0; i < 4 && p[2 + i]; i++) lo = lo * 16 + (unsigned)(p[2 + i] <= '9' ? p[2 + i] - '0' : (p[2 + i] | 32) - 'a' + 10);
                if (lo >= 0xDC00 && lo < 0xE000) { u = 0x10000 + ((u - 0xD800) << 10) + (lo - 0xDC00); p += 6; }
            }
            if (u < 0x80) out[n++] = (char)u;
            else if (u < 0x800) { out[n++] = (char)(0xC0 | (u >> 6)); out[n++] = (char)(0x80 | (u & 63)); }
            else if (u < 0x10000) { out[n++] = (char)(0xE0 | (u >> 12)); out[n++] = (char)(0x80 | ((u >> 6) & 63)); out[n++] = (char)(0x80 | (u & 63)); }
            else { out[n++] = (char)(0xF0 | (u >> 18)); out[n++] = (char)(0x80 | ((u >> 12) & 63)); out[n++] = (char)(0x80 | ((u >> 6) & 63)); out[n++] = (char)(0x80 | (u & 63)); }
            break;
        }
        default: out[n++] = (char)c; /* \" \\ \/ */
        }
    }
    out[n] = 0;
    return out;
}

static bool same(const char *a, const char *b) { return (a ? a : "")[0] == (b ? b : "")[0] && !strcmp(a ? a : "", b ? b : ""); }

static void set_str(char **dst, const char *s) {
    free(*dst);
    *dst = s ? _strdup(s) : NULL;
}

/* ---------- COM handlers: a tiny object per callback kind (refcounted; any IID is answered with itself) ---------- */
typedef struct Handler { const void *lpVtbl; LONG refs; Wv *wv; } Handler;

static HRESULT STDMETHODCALLTYPE h_qi(Handler *h, REFIID iid, void **out) {
    (void)iid;
    *out = h;
    InterlockedIncrement(&h->refs);
    return S_OK;
}
static ULONG STDMETHODCALLTYPE h_addref(Handler *h) { return (ULONG)InterlockedIncrement(&h->refs); }
static ULONG STDMETHODCALLTYPE h_release(Handler *h) {
    LONG r = InterlockedDecrement(&h->refs);
    if (r == 0) free(h);
    return (ULONG)r;
}

typedef struct {
    HRESULT(STDMETHODCALLTYPE *QueryInterface)(Handler *, REFIID, void **);
    ULONG(STDMETHODCALLTYPE *AddRef)(Handler *);
    ULONG(STDMETHODCALLTYPE *Release)(Handler *);
    void *Invoke;
} HandlerVtbl;

static Handler *handler(const HandlerVtbl *vt, Wv *wv) {
    Handler *h = calloc(1, sizeof *h);
    h->lpVtbl = vt;
    h->refs = 1;
    h->wv = wv;
    return h;
}

static void apply(Wv *w);
static void controller_for(Wv *w);

static void free_wv(Wv *w) {
    free(w->props);
    free(w->url);
    free(w->html);
    free(w->eval);
    if (w->box) DestroyWindow(w->box);
    free(w);
}

/* ICoreWebView2CreateCoreWebView2EnvironmentCompletedHandler */
static HRESULT STDMETHODCALLTYPE env_done(Handler *h, HRESULT hr, WvEnv *e) {
    (void)h;
    env_pending = false;
    if (FAILED(hr) || !e) {
        trace("WebView2: no environment (0x%08lx)", (unsigned long)hr);
        state = -1;
        for (Wv *w = waiting, *nx; w; w = nx) {
            nx = w->next;
            if (!w->dead) ui_pview_emit(w->id, "error", "WebView2 is not available");
            else free_wv(w);
        }
        waiting = NULL;
        return S_OK;
    }
    e->lpVtbl->AddRef(e);
    env = e;
    trace("WebView2: environment ready");
    Wv *list = waiting;
    waiting = NULL;
    for (Wv *w = list, *nx; w; w = nx) {
        nx = w->next;
        w->next = NULL;
        if (w->dead) free_wv(w);
        else controller_for(w);
    }
    return S_OK;
}
static const HandlerVtbl env_vt = {h_qi, h_addref, h_release, (void *)env_done};

/* ICoreWebView2AddScriptToExecuteOnDocumentCreatedCompletedHandler: the bridge is in, the page can load */
static HRESULT STDMETHODCALLTYPE script_done(Handler *h, HRESULT hr, LPCWSTR id) {
    (void)hr; (void)id;
    Wv *w = h->wv;
    if (w->dead || !w->core) return S_OK;
    w->ready = true;
    apply(w);
    return S_OK;
}
static const HandlerVtbl script_vt = {h_qi, h_addref, h_release, (void *)script_done};

/* ICoreWebView2ExecuteScriptCompletedHandler: the script's result as JSON */
static HRESULT STDMETHODCALLTYPE exec_done(Handler *h, HRESULT hr, LPCWSTR json) {
    Wv *w = h->wv;
    if (w->dead) return S_OK;
    if (FAILED(hr)) {
        char err[64];
        snprintf(err, sizeof err, "eval failed (0x%08lx)", (unsigned long)hr);
        ui_pview_emit(w->id, "error", err);
        return S_OK;
    }
    char *s = narrow(json);
    ui_pview_emit(w->id, "result", s);
    free(s);
    return S_OK;
}
static const HandlerVtbl exec_vt = {h_qi, h_addref, h_release, (void *)exec_done};

static void run_eval(Wv *w) {
    if (!w->core || !w->eval || !w->eval[0]) return;
    wchar_t *js = widen(w->eval);
    Handler *h = handler(&exec_vt, w);
    w->core->lpVtbl->ExecuteScript(w->core, js, h);
    h_release(h);
    free(js);
}

/* ICoreWebView2NavigationCompletedEventHandler */
static HRESULT STDMETHODCALLTYPE nav_done(Handler *h, WvCore *core, WvNavArgs *a) {
    Wv *w = h->wv;
    if (w->dead) return S_OK;
    BOOL ok = FALSE;
    a->lpVtbl->get_IsSuccess(a, &ok);
    if (ok) {
        LPWSTR src = NULL;
        core->lpVtbl->get_Source(core, &src);
        char *u = narrow(src);
        if (src) CoTaskMemFree(src);
        trace("pview #%lld WebView2 loaded %s", (long long)w->id, u);
        ui_pview_emit(w->id, "load", w->url ? w->url : u);
        free(u);
        w->loaded = true;
        run_eval(w);
    } else {
        int status = 0;
        a->lpVtbl->get_WebErrorStatus(a, &status);
        char err[64];
        snprintf(err, sizeof err, "navigation failed (WebView2 web error status %d)", status);
        ui_pview_emit(w->id, "error", err);
    }
    return S_OK;
}
static const HandlerVtbl nav_vt = {h_qi, h_addref, h_release, (void *)nav_done};

/* ICoreWebView2WebMessageReceivedEventHandler: window.phpn.postMessage(text) */
static HRESULT STDMETHODCALLTYPE msg_done(Handler *h, WvCore *core, WvMsgArgs *a) {
    (void)core;
    Wv *w = h->wv;
    if (w->dead) return S_OK;
    LPWSTR m = NULL;
    if (SUCCEEDED(a->lpVtbl->TryGetWebMessageAsString(a, &m)) && m) {
        char *s = narrow(m);
        ui_pview_emit(w->id, "message", s);
        free(s);
        CoTaskMemFree(m);
    }
    return S_OK;
}
static const HandlerVtbl msg_vt = {h_qi, h_addref, h_release, (void *)msg_done};

/* ICoreWebView2CreateCoreWebView2ControllerCompletedHandler */
static HRESULT STDMETHODCALLTYPE ctl_done(Handler *h, HRESULT hr, WvController *c) {
    Wv *w = h->wv;
    w->creating = false;
    if (w->dead) { /* destroyed meanwhile */
        if (SUCCEEDED(hr) && c) c->lpVtbl->Close(c);
        free_wv(w);
        return S_OK;
    }
    if (FAILED(hr) || !c) {
        char err[64];
        snprintf(err, sizeof err, "WebView2 controller failed (0x%08lx)", (unsigned long)hr);
        trace("pview #%lld %s", (long long)w->id, err);
        ui_pview_emit(w->id, "error", err);
        return S_OK;
    }
    c->lpVtbl->AddRef(c);
    w->ctl = c;
    c->lpVtbl->get_CoreWebView2(c, &w->core);
    c->lpVtbl->put_Bounds(c, w->inner);
    c->lpVtbl->put_IsVisible(c, !w->hidden);
    trace("pview #%lld native WebView2 at %ld,%ld %ldx%ld", (long long)w->id, w->inner.left, w->inner.top,
          w->inner.right - w->inner.left, w->inner.bottom - w->inner.top);
    if (!w->core) return S_OK;
    Handler *nh = handler(&nav_vt, w), *mh = handler(&msg_vt, w), *sh = handler(&script_vt, w);
    w->core->lpVtbl->add_NavigationCompleted(w->core, nh, &w->nav_tok);
    w->core->lpVtbl->add_WebMessageReceived(w->core, mh, &w->msg_tok);
    if (FAILED(w->core->lpVtbl->AddScriptToExecuteOnDocumentCreated(w->core, bridge, sh))) {
        w->ready = true; /* no bridge, but the page still loads */
        apply(w);
    }
    h_release(nh);
    h_release(mh);
    h_release(sh);
    return S_OK;
}
static const HandlerVtbl ctl_vt = {h_qi, h_addref, h_release, (void *)ctl_done};

static void controller_for(Wv *w) {
    Handler *h = handler(&ctl_vt, w);
    w->creating = true;
    HRESULT hr = env->lpVtbl->CreateCoreWebView2Controller(env, w->box, h);
    h_release(h);
    if (FAILED(hr)) {
        w->creating = false;
        char err[64];
        snprintf(err, sizeof err, "WebView2 controller failed (0x%08lx)", (unsigned long)hr);
        ui_pview_emit(w->id, "error", err);
    }
}

/* ---------- loading the runtime ---------- */
static void user_data_dir(wchar_t *out, size_t n) {
    /* %LOCALAPPDATA%\phpn\<exe name>.WebView2 (the default, next to the .exe, may not be writable) */
    wchar_t exe[MAX_PATH], *base;
    GetModuleFileNameW(NULL, exe, MAX_PATH);
    base = wcsrchr(exe, L'\\');
    base = base ? base + 1 : exe;
    wchar_t *dot = wcsrchr(base, L'.');
    if (dot) *dot = 0;
    const wchar_t *lad = _wgetenv(L"LOCALAPPDATA");
    if (lad && *lad) {
        _snwprintf(out, n, L"%ls\\phpn", lad);
        CreateDirectoryW(out, NULL);
        _snwprintf(out, n, L"%ls\\phpn\\%ls.WebView2", lad, base);
    } else {
        out[0] = 0;
    }
    out[n - 1] = 0;
}

static bool available(void) {
    if (state) return state > 0;
    state = -1;
    const char *opt = getenv("PHPN_WEBVIEW2"); /* 0: never; 1: also in scripted runs (tests draw the fallback) */
    if (opt && *opt == '0') return false;
    if (getenv("PHPN_UI_SCRIPT") && !(opt && *opt == '1')) return false;
    const char *path = getenv("PHPN_WEBVIEW2_LOADER");
    if (path && *path) {
        wchar_t *w = widen(path);
        loader = LoadLibraryW(w);
        free(w);
    }
    if (!loader) loader = LoadLibraryW(L"WebView2Loader.dll"); /* the .exe's directory first */
    if (!loader) {
        trace("WebView2: WebView2Loader.dll not found, web views are drawn as fallbacks");
        return false;
    }
    HRESULT(STDAPICALLTYPE * version)(PCWSTR, LPWSTR *) = (HRESULT(STDAPICALLTYPE *)(PCWSTR, LPWSTR *))(void *)GetProcAddress(loader, "GetAvailableCoreWebView2BrowserVersionString");
    create_env = (HRESULT(STDAPICALLTYPE *)(PCWSTR, PCWSTR, void *, void *))(void *)GetProcAddress(loader, "CreateCoreWebView2EnvironmentWithOptions");
    LPWSTR ver = NULL;
    if (!version || !create_env || FAILED(version(NULL, &ver)) || !ver) {
        trace("WebView2: no WebView2 Runtime installed, web views are drawn as fallbacks");
        if (ver) CoTaskMemFree(ver);
        return false;
    }
    char *v = narrow(ver);
    trace("WebView2: runtime %s", v);
    free(v);
    CoTaskMemFree(ver);
    HRESULT co = CoInitializeEx(NULL, COINIT_APARTMENTTHREADED); /* WebView2 needs a single-threaded apartment */
    if (FAILED(co) && co != RPC_E_CHANGED_MODE) return false;
    wchar_t dir[MAX_PATH];
    user_data_dir(dir, MAX_PATH);
    Handler *h = handler(&env_vt, NULL);
    HRESULT hr = create_env(NULL, dir[0] ? dir : NULL, NULL, h);
    h_release(h);
    if (FAILED(hr)) {
        trace("WebView2: CreateCoreWebView2EnvironmentWithOptions failed (0x%08lx)", (unsigned long)hr);
        return false;
    }
    env_pending = true;
    state = 1;
    return true;
}

/* ---------- the platform view hooks ---------- */
static LRESULT CALLBACK box_proc(HWND h, UINT m, WPARAM wp, LPARAM lp) {
    if (m == WM_ERASEBKGND) return 1;
    if (m == WM_SIZE) { /* WebView2 keeps its own bounds (put_Bounds) */
        return 0;
    }
    return DefWindowProcW(h, m, wp, lp);
}

static void place(Wv *w, UiPView *v) {
    double s = ui_scale;
    int bx = (int)(v->vx * s + 0.5), by = (int)(v->vy * s + 0.5);
    int bw = (int)(v->vw * s + 0.5), bh = (int)(v->vh * s + 0.5);
    int ix = (int)((v->x - v->vx) * s + 0.5), iy = (int)((v->y - v->vy) * s + 0.5);
    w->inner = (RECT){ix, iy, ix + (int)(v->w * s + 0.5), iy + (int)(v->h * s + 0.5)};
    w->hidden = v->hidden || bw <= 0 || bh <= 0;
    SetWindowPos(w->box, HWND_TOP, bx, by, bw > 0 ? bw : 1, bh > 0 ? bh : 1, SWP_NOACTIVATE | (w->hidden ? SWP_HIDEWINDOW : SWP_SHOWWINDOW));
    if (w->ctl) {
        w->ctl->lpVtbl->put_Bounds(w->ctl, w->inner);
        w->ctl->lpVtbl->put_IsVisible(w->ctl, !w->hidden);
        w->ctl->lpVtbl->NotifyParentWindowPositionChanged(w->ctl);
    }
}

/* the props of the view (url / html / eval) onto the WebView2, once its bridge script is in place */
static void apply(Wv *w) {
    if (!w->ready || !w->core) return;
    char *url = json_str(w->props, "url"), *html = json_str(w->props, "html"), *ev = json_str(w->props, "eval");
    if (url && url[0]) {
        if (!same(url, w->url)) {
            set_str(&w->url, url);
            set_str(&w->html, NULL);
            w->loaded = false;
            wchar_t *wu = widen(url);
            HRESULT hr = w->core->lpVtbl->Navigate(w->core, wu);
            free(wu);
            if (FAILED(hr)) ui_pview_emit(w->id, "error", "invalid URL");
        }
    } else if (!same(html, w->html) || w->url) {
        set_str(&w->url, NULL);
        set_str(&w->html, html ? html : "");
        w->loaded = false;
        wchar_t *wh = widen(html ? html : "");
        w->core->lpVtbl->NavigateToString(w->core, wh);
        free(wh);
    }
    if (!same(ev, w->eval)) {
        set_str(&w->eval, ev);
        if (w->loaded) run_eval(w);
    }
    free(url);
    free(html);
    free(ev);
}

static bool wv_supports(const char *kind) { return !strcmp(kind, "webview") && parent && available(); }

static void wv_create(UiPView *v) {
    if (!box_class) {
        WNDCLASSEXW wc = {0};
        wc.cbSize = sizeof wc;
        wc.lpfnWndProc = box_proc;
        wc.hInstance = GetModuleHandleW(NULL);
        wc.hCursor = LoadCursorW(NULL, (LPCWSTR)IDC_ARROW);
        wc.lpszClassName = L"PhpnWebViewBox";
        box_class = RegisterClassExW(&wc);
    }
    Wv *w = calloc(1, sizeof *w);
    w->id = v->id;
    w->props = _strdup(v->props ? v->props : "{}");
    w->box = CreateWindowExW(0, L"PhpnWebViewBox", L"", WS_CHILD | WS_CLIPCHILDREN, 0, 0, 1, 1, parent, NULL, GetModuleHandleW(NULL), NULL);
    v->handle = w;
    for (int i = 0; i < WV_MAX; i++)
        if (!live[i]) { live[i] = w; break; }
    place(w, v);
    if (env) controller_for(w);
    else if (env_pending) { w->next = waiting; waiting = w; }
    else ui_pview_emit(w->id, "error", "WebView2 is not available");
}

static void wv_update(UiPView *v, int changed) {
    Wv *w = v->handle;
    if (!w) return;
    if (changed & UI_PV_PROPS) {
        set_str(&w->props, v->props ? v->props : "{}");
        apply(w);
    }
    if (changed & (UI_PV_RECT | UI_PV_VISIBILITY)) place(w, v);
}

static void wv_destroy(UiPView *v) {
    Wv *w = v->handle;
    v->handle = NULL;
    if (!w) return;
    for (int i = 0; i < WV_MAX; i++)
        if (live[i] == w) live[i] = NULL;
    w->dead = true;
    if (w->ctl) {
        if (w->core) {
            w->core->lpVtbl->remove_NavigationCompleted(w->core, w->nav_tok);
            w->core->lpVtbl->remove_WebMessageReceived(w->core, w->msg_tok);
            w->core->lpVtbl->Stop(w->core);
            w->core->lpVtbl->Release(w->core);
        }
        w->ctl->lpVtbl->Close(w->ctl);
        w->ctl->lpVtbl->Release(w->ctl);
        free_wv(w);
        return;
    }
    /* the controller is still on its way: ctl_done (or env_done) frees it; hide the box now */
    if (w->box) ShowWindow(w->box, SW_HIDE);
    bool queued = false;
    for (Wv *q = waiting; q; q = q->next) queued |= q == w;
    if (!queued && !w->creating) free_wv(w);
}

/* scripted input (ui_script.c "pview-tap ID X Y", "pview-type ID TEXT"): real input with SendInput, so it goes the
 * way a user's does (the window to the foreground, the cursor on the point, a click, Unicode key strokes) */
static void wv_input(int64_t id, const char *what, double x, double y, const char *text) {
    Wv *w = NULL;
    for (int i = 0; i < WV_MAX && !w; i++)
        if (live[i] && live[i]->id == id) w = live[i];
    if (!w || !w->ctl) {
        fprintf(stderr, "[ui] %s: view #%lld is not a native web view (yet)\n", what, (long long)id);
        return;
    }
    SetForegroundWindow(parent);
    if (!strcmp(what, "tap")) {
        POINT pt = {w->inner.left + (LONG)(x * ui_scale + 0.5), w->inner.top + (LONG)(y * ui_scale + 0.5)};
        ClientToScreen(w->box, &pt);
        SetCursorPos(pt.x, pt.y);
        INPUT in[2] = {0};
        in[0].type = in[1].type = INPUT_MOUSE;
        in[0].mi.dwFlags = MOUSEEVENTF_LEFTDOWN;
        in[1].mi.dwFlags = MOUSEEVENTF_LEFTUP;
        UINT sent = SendInput(2, in, sizeof(INPUT));
        fprintf(stderr, "[ui] pview-tap #%lld at %.0f,%.0f (screen %ld,%ld): %u input events sent\n", (long long)id, x, y, pt.x, pt.y, sent);
        return;
    }
    w->ctl->lpVtbl->MoveFocus(w->ctl, 0 /* COREWEBVIEW2_MOVE_FOCUS_REASON_PROGRAMMATIC */);
    wchar_t *t = widen(text ? text : "");
    size_t n = wcslen(t);
    INPUT *in = calloc(n * 2 + 1, sizeof(INPUT));
    for (size_t i = 0; i < n; i++)
        for (int up = 0; up < 2; up++) {
            INPUT *k = &in[i * 2 + up];
            k->type = INPUT_KEYBOARD;
            k->ki.wScan = t[i];
            k->ki.dwFlags = KEYEVENTF_UNICODE | (up ? KEYEVENTF_KEYUP : 0);
        }
    UINT sent = n ? SendInput((UINT)(n * 2), in, sizeof(INPUT)) : 0;
    fprintf(stderr, "[ui] pview-type #%lld: %u of %u key events sent\n", (long long)id, sent, (unsigned)(n * 2));
    free(in);
    free(t);
}

/* the app's window: web views are its child windows (ui_win32.c calls this once the window exists) */
void ui_webview2_install(HWND window) {
    parent = window;
    ui_pview_hooks = (UiPViewHooks){.supports = wv_supports, .create = wv_create, .update = wv_update, .destroy = wv_destroy};
    ui_pview_input_hook = wv_input;
}
