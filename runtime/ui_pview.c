/* phpn UI: platform views — native child views (a web view, a video player) over the software-rendered surface.
 *
 * Shared by every backend. Each frame the app (lib/Ui.php PlatformViews) reports the platform views it drew:
 *   __ui_pview(id, kind, x, y, w, h, props_json, hidden) -> bool (true: the backend shows it natively)
 *   __ui_pview_end()                                     -> views not reported since the last end are destroyed
 * The visible part of a view is its box clipped by the clip in force (scroll areas, lists, page transitions):
 * the drawing backends mirror __ui_clip / __ui_unclip into ui_pview_clip_push / pop. The table is a diff target:
 * a backend (ui_pview_hooks) gets create / update(changed bits) / destroy calls only when something changed, so a
 * frame where nothing moved costs a comparison per view.
 * A backend without a native implementation of a kind leaves supports() false; the app then draws a fallback (a
 * placeholder with an "Open in browser" action, a poster) and the view is still recorded with its rectangles,
 * which is what the headless tests check (__ui_pviews(), the "dump pviews" script command).
 * Native views report back through ui_pview_emit (any thread): {type: "pview", id, event, data} events that
 * __ui_poll hands out before the platform's own (load, message, ended, error ...).
 * __ui_open_url(url) opens a page in the system browser (the fallback's action). */
#include "phpn.h"
#include "ui_image.h"

#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#if !defined(_WIN32) && !defined(__EMSCRIPTEN__)
#include <pthread.h>
#define PV_LOCK() pthread_mutex_lock(&ev_mu)
#define PV_UNLOCK() pthread_mutex_unlock(&ev_mu)
static pthread_mutex_t ev_mu = PTHREAD_MUTEX_INITIALIZER;
#else
#define PV_LOCK() ((void)0)
#define PV_UNLOCK() ((void)0)
#endif
#if defined(__linux__) && !defined(__ANDROID__)
#include <signal.h>
#include <sys/wait.h>
#include <unistd.h>
#endif

UiPViewHooks ui_pview_hooks = {0};
bool (*ui_open_url_hook)(const char *url) = NULL;
void (*ui_pview_wake)(void) = NULL;
void (*ui_pview_input_hook)(int64_t id, const char *what, double x, double y, const char *text) = NULL;

/* ---------- the table of views ---------- */
#define PV_MAX 64
static UiPView views[PV_MAX];
static int n_views = 0;

static UiPView *find(int64_t id) {
    for (int i = 0; i < n_views; i++)
        if (views[i].id == id) return &views[i];
    return NULL;
}

static bool native_kind(const char *kind) { return ui_pview_hooks.supports && ui_pview_hooks.supports(kind); }

static void drop(int i) {
    UiPView *v = &views[i];
    if (v->native && ui_pview_hooks.destroy) ui_pview_hooks.destroy(v);
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] pview #%lld removed\n", (long long)v->id);
    free(v->props);
    views[i] = views[--n_views];
}

/* ---------- the clip stack (logical px) ---------- */
#define CLIP_MAX 32
static double clip_stack[CLIP_MAX][4];
static int clip_n = 0, clip_over = 0;
static double cx0 = -1e9, cy0 = -1e9, cx1 = 1e9, cy1 = 1e9;

void ui_pview_clip_push(double x, double y, double w, double h) {
    if (clip_n >= CLIP_MAX) { clip_over++; return; }
    clip_stack[clip_n][0] = cx0; clip_stack[clip_n][1] = cy0;
    clip_stack[clip_n][2] = cx1; clip_stack[clip_n][3] = cy1;
    clip_n++;
    if (x > cx0) cx0 = x;
    if (y > cy0) cy0 = y;
    if (x + w < cx1) cx1 = x + w;
    if (y + h < cy1) cy1 = y + h;
}

void ui_pview_clip_pop(void) {
    if (clip_over > 0) { clip_over--; return; }
    if (clip_n == 0) { cx0 = cy0 = -1e9; cx1 = cy1 = 1e9; return; }
    clip_n--;
    cx0 = clip_stack[clip_n][0]; cy0 = clip_stack[clip_n][1];
    cx1 = clip_stack[clip_n][2]; cy1 = clip_stack[clip_n][3];
}

/* ---------- builtins ---------- */
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

/* __ui_pview(id, kind, x, y, w, h, props_json, hidden) -> true when shown natively */
PHPN_BUILTIN(__ui_pview) {
    (void)self_; (void)argc;
    int64_t id = phpn_to_int(argv[0]);
    Value kind = S(argv[1]), props = S(argv[6]);
    double x = phpn_to_float(argv[2]), y = phpn_to_float(argv[3]), w = phpn_to_float(argv[4]), h = phpn_to_float(argv[5]);
    bool hidden = phpn_truthy(argv[7]);
    /* the visible part: the box inside the clip */
    double vx0 = fmax(x, cx0), vy0 = fmax(y, cy0), vx1 = fmin(x + w, cx1), vy1 = fmin(y + h, cy1);
    double vw = vx1 - vx0, vh = vy1 - vy0;
    if (vw <= 0.5 || vh <= 0.5) { vx0 = x; vy0 = y; vw = vh = 0; hidden = true; }
    UiPView *v = find(id);
    bool fresh = v == NULL;
    if (fresh) {
        if (n_views >= PV_MAX) return phpn_bool(false);
        v = &views[n_views++];
        memset(v, 0, sizeof *v);
        v->id = id;
        snprintf(v->kind, sizeof v->kind, "%.*s", (int)kind.len, kind.s->data);
        v->native = native_kind(v->kind);
    }
    v->seen = true;
    int changed = 0;
    if (fresh || v->x != x || v->y != y || v->w != w || v->h != h || v->vx != vx0 || v->vy != vy0 || v->vw != vw || v->vh != vh)
        changed |= UI_PV_RECT;
    if (fresh || !v->props || strlen(v->props) != props.len || memcmp(v->props, props.s->data, props.len) != 0) {
        changed |= UI_PV_PROPS;
        free(v->props);
        v->props = malloc(props.len + 1);
        memcpy(v->props, props.s->data, props.len);
        v->props[props.len] = 0;
    }
    if (fresh || v->hidden != hidden) changed |= UI_PV_VISIBILITY;
    v->x = x; v->y = y; v->w = w; v->h = h;
    v->vx = vx0; v->vy = vy0; v->vw = vw; v->vh = vh;
    v->hidden = hidden;
    if (changed && getenv("PHPN_UI_TRACE"))
        fprintf(stderr, "[ui] pview #%lld %s @%.0f,%.0f %.0fx%.0f visible %.0fx%.0f%s\n", (long long)id, v->kind, x, y, w, h, vw, vh,
                hidden ? " hidden" : "");
    if (v->native) {
        if (fresh) {
            if (ui_pview_hooks.create) ui_pview_hooks.create(v);
        } else if (changed && ui_pview_hooks.update) {
            ui_pview_hooks.update(v, changed);
        }
    }
    return phpn_bool(v->native);
}

/* __ui_pview_end() — the frame is complete: views it did not report are destroyed */
PHPN_BUILTIN(__ui_pview_end) {
    (void)self_; (void)argc; (void)argv;
    for (int i = n_views - 1; i >= 0; i--) {
        if (!views[i].seen) drop(i);
    }
    for (int i = 0; i < n_views; i++) views[i].seen = false;
    clip_n = clip_over = 0;
    cx0 = cy0 = -1e9;
    cx1 = cy1 = 1e9;
    return PHPN_NULL;
}

/* __ui_pview_native(kind) -> can this backend show the kind natively? */
PHPN_BUILTIN(__ui_pview_native) {
    (void)self_; (void)argc;
    Value k = S(argv[0]);
    char kind[16];
    snprintf(kind, sizeof kind, "%.*s", (int)k.len, k.s->data);
    return phpn_bool(native_kind(kind));
}

/* __ui_pviews() -> the recorded views, in creation order: [{id, kind, x, y, w, h, vx, vy, vw, vh, hidden, native, props}] */
PHPN_BUILTIN(__ui_pviews) {
    (void)self_; (void)argc; (void)argv;
    /* creation order: ids grow with creation (the table itself is unordered after removals) */
    int order[PV_MAX];
    for (int i = 0; i < n_views; i++) order[i] = i;
    for (int i = 1; i < n_views; i++)
        for (int j = i; j > 0 && views[order[j]].id < views[order[j - 1]].id; j--) {
            int t = order[j]; order[j] = order[j - 1]; order[j - 1] = t;
        }
    Value r = phpn_arr(n_views);
    for (int i = 0; i < n_views; i++) {
        UiPView *v = &views[order[i]];
        Value e = phpn_arr(16);
        phpn_arr_set(e.a, phpn_str_cstr("id"), phpn_int(v->id));
        phpn_arr_set(e.a, phpn_str_cstr("kind"), phpn_str_cstr(v->kind));
        const char *k[8] = {"x", "y", "w", "h", "vx", "vy", "vw", "vh"};
        double d[8] = {v->x, v->y, v->w, v->h, v->vx, v->vy, v->vw, v->vh};
        for (int j = 0; j < 8; j++) phpn_arr_set(e.a, phpn_str_cstr(k[j]), phpn_float(d[j]));
        phpn_arr_set(e.a, phpn_str_cstr("hidden"), phpn_bool(v->hidden));
        phpn_arr_set(e.a, phpn_str_cstr("native"), phpn_bool(v->native));
        phpn_arr_set(e.a, phpn_str_cstr("props"), phpn_str_cstr(v->props ? v->props : "{}"));
        phpn_arr_push(r.a, e);
    }
    return r;
}

void ui_pview_refresh(void) {
    for (int i = 0; i < n_views; i++)
        if (views[i].native && ui_pview_hooks.update) ui_pview_hooks.update(&views[i], UI_PV_RECT);
}

void ui_pview_close_all(void) {
    while (n_views > 0) drop(n_views - 1);
}

/* ---------- events from native views ---------- */
typedef struct { int64_t id; char *event, *data; } PvEvent;
#define EVQ_MAX 128
static PvEvent evq[EVQ_MAX];
static int evq_head = 0, evq_n = 0;

static char *dup_str(const char *s) {
    size_t n = s ? strlen(s) : 0;
    char *r = malloc(n + 1);
    if (r) { if (n) memcpy(r, s, n); r[n] = 0; }
    return r;
}

void ui_pview_emit(int64_t id, const char *event, const char *data) {
    PV_LOCK();
    if (evq_n == EVQ_MAX) { /* full: drop the oldest */
        free(evq[evq_head].event);
        free(evq[evq_head].data);
        evq_head = (evq_head + 1) % EVQ_MAX;
        evq_n--;
    }
    PvEvent *e = &evq[(evq_head + evq_n) % EVQ_MAX];
    e->id = id;
    e->event = dup_str(event);
    e->data = dup_str(data);
    evq_n++;
    PV_UNLOCK();
    if (ui_pview_wake) ui_pview_wake();
}

Value ui_pview_next_event(void) {
    PV_LOCK();
    if (evq_n == 0) { PV_UNLOCK(); return PHPN_NULL; }
    PvEvent e = evq[evq_head];
    evq_head = (evq_head + 1) % EVQ_MAX;
    evq_n--;
    PV_UNLOCK();
    Value r = phpn_arr(4);
    phpn_arr_set(r.a, phpn_str_cstr("type"), phpn_str_cstr("pview"));
    phpn_arr_set(r.a, phpn_str_cstr("id"), phpn_int(e.id));
    phpn_arr_set(r.a, phpn_str_cstr("event"), phpn_str_cstr(e.event ? e.event : ""));
    phpn_arr_set(r.a, phpn_str_cstr("data"), phpn_str_cstr(e.data ? e.data : ""));
    free(e.event);
    free(e.data);
    return r;
}

/* ---------- opening a URL in the system browser ---------- */
static bool default_open(const char *url) {
#if defined(__linux__) && !defined(__ANDROID__)
    if (getenv("PHPN_UI_SCRIPT") && !getenv("PHPN_UI_OPEN_URLS")) return true; /* scripted runs open nothing */
    pid_t p = fork();
    if (p < 0) return false;
    if (p == 0) {
        /* a grandchild runs xdg-open, so the app never waits for (or leaves a zombie of) the browser */
        if (fork() == 0) {
            setsid();
            execlp("xdg-open", "xdg-open", url, (char *)NULL);
            _exit(127);
        }
        _exit(0);
    }
    int st;
    waitpid(p, &st, 0);
    return true;
#else
    (void)url;
    return false;
#endif
}

/* __ui_open_url(url) -> bool: the page in the system browser (or the URL's handler: mailto:, a video player ...) */
PHPN_BUILTIN(__ui_open_url) {
    (void)self_; (void)argc;
    Value u = S(argv[0]);
    char *url = malloc(u.len + 1);
    memcpy(url, u.s->data, u.len);
    url[u.len] = 0;
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] open url: %s\n", url);
    bool ok = ui_open_url_hook ? ui_open_url_hook(url) : default_open(url);
    free(url);
    return phpn_bool(ok);
}
