/* phpn UI: image loading (stb_image: PNG, JPEG, BMP, GIF first frame). Shared by all backends.
 * Images are kept in a table; drawing is backend-specific (ui_soft.c, ui_x11.c — __ui_image).
 * Also shared: theme palette, the UI clock, clipboard, mouse cursor and the live-resize callback. */
#include "phpn.h"
#include "ui_image.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/time.h>

#define STB_IMAGE_IMPLEMENTATION
#define STB_IMAGE_STATIC
#define STBI_NO_HDR
#define STBI_NO_LINEAR
#include "third_party/stb_image.h"

static UiImage *imgs;
static int n_imgs, cap_imgs;

UiImage *ui_image_get(int64_t id) {
    if (id < 1 || id > n_imgs || !imgs[id - 1].rgba) return NULL;
    return &imgs[id - 1];
}

static Value result(int id) {
    UiImage *im = &imgs[id - 1];
    Value r = phpn_arr(3);
    phpn_arr_push(r.a, phpn_int(id));
    phpn_arr_push(r.a, phpn_int(im->w));
    phpn_arr_push(r.a, phpn_int(im->h));
    return r;
}

static Value add(unsigned char *rgba, int w, int h) {
    if (n_imgs == cap_imgs) {
        cap_imgs = cap_imgs ? cap_imgs * 2 : 16;
        imgs = realloc(imgs, (size_t)cap_imgs * sizeof *imgs);
    }
    imgs[n_imgs] = (UiImage){rgba, w, h, NULL};
    n_imgs++;
    return result(n_imgs);
}

/* __ui_image_load(path) -> [id, width, height] | false */
PHPN_BUILTIN(__ui_image_load) {
    (void)self_; (void)argc;
    Value p = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    char path[4096];
    snprintf(path, sizeof path, "%.*s", (int)p.len, p.s->data);
    int w, h, ch;
    unsigned char *d = stbi_load(path, &w, &h, &ch, 4);
    if (!d) return phpn_bool(false);
    return add(d, w, h);
}

void (*ui_image_cache_free)(void *cache) = NULL;

/* __ui_image_free(id): the pixels are released (map tiles that scrolled away); the id is not reused */
PHPN_BUILTIN(__ui_image_free) {
    (void)self_; (void)argc;
    int64_t id = phpn_to_int(argv[0]);
    if (id < 1 || id > n_imgs) return PHPN_NULL;
    UiImage *im = &imgs[id - 1];
    if (im->cache && ui_image_cache_free) ui_image_cache_free(im->cache);
    stbi_image_free(im->rgba);
    *im = (UiImage){NULL, 0, 0, NULL};
    return PHPN_NULL;
}

/* __ui_image_from(bytes) -> [id, width, height] | false — PNG/JPEG in memory (e.g. from an HTTP response) */
PHPN_BUILTIN(__ui_image_from) {
    (void)self_; (void)argc;
    Value p = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    int w, h, ch;
    unsigned char *d = stbi_load_from_memory((const unsigned char *)p.s->data, (int)p.len, &w, &h, &ch, 4);
    if (!d) return phpn_bool(false);
    return add(d, w, h);
}

/* ---------- theme palette: token (-100 - i) -> color ---------- */
#define PALETTE_MAX 64
static int64_t palette[PALETTE_MAX];
static int n_palette;

int64_t ui_color(Value v) {
    int64_t c = phpn_to_int(v);
    if (c <= -100) {
        int64_t i = -100 - c;
        return i < n_palette ? palette[i] : 0xFF00FF;
    }
    return c;
}

/* __ui_palette([color, ...]) — the current theme (light/dark) */
PHPN_BUILTIN(__ui_palette) {
    (void)self_; (void)argc;
    Value a = phpn_deref(argv[0]);
    if (a.t != T_ARRAY) return PHPN_NULL;
    n_palette = 0;
    PIter it;
    phpn_iter_begin(&it, a, NULL);
    Value k, v;
    while (phpn_iter_next(&it, &k, &v) && n_palette < PALETTE_MAX) palette[n_palette++] = phpn_to_int(v);
    phpn_iter_end(&it);
    return PHPN_NULL;
}

bool ui_clock_virtual = false;
double ui_clock = 0;

/* __ui_now() — seconds, like microtime(true); the virtual clock in headless test runs */
PHPN_BUILTIN(__ui_now) {
    (void)self_; (void)argc; (void)argv;
    if (ui_clock_virtual) return phpn_float(ui_clock);
    struct timeval tv;
    gettimeofday(&tv, NULL);
    return phpn_float((double)tv.tv_sec + tv.tv_usec / 1e6);
}

/* ---------- clipboard, mouse cursor, live resize ---------- */
void (*ui_clipboard_set_hook)(const char *s, size_t n) = NULL;
char *(*ui_clipboard_get_hook)(size_t *n) = NULL;
void (*ui_cursor_hook)(const char *name) = NULL;
static char *clip_mem = NULL;
static size_t clip_len = 0;

void ui_clipboard_store(const char *s, size_t n) {
    free(clip_mem);
    clip_mem = malloc(n + 1);
    memcpy(clip_mem, s, n);
    clip_mem[n] = 0;
    clip_len = n;
    if (ui_clipboard_set_hook) ui_clipboard_set_hook(s, n);
}

/* __ui_clipboard_set(text) — copy (Ctrl/Cmd+C, X) */
PHPN_BUILTIN(__ui_clipboard_set) {
    (void)self_; (void)argc;
    Value v = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    ui_clipboard_store(v.s->data, v.len);
    return PHPN_NULL;
}

/* __ui_clipboard_get() -> string — paste (Ctrl/Cmd+V); "" when there is no text */
PHPN_BUILTIN(__ui_clipboard_get) {
    (void)self_; (void)argc; (void)argv;
    if (ui_clipboard_get_hook) {
        size_t n = 0;
        char *t = ui_clipboard_get_hook(&n);
        if (!t) return phpn_str("", 0);
        Value r = phpn_str(t, n);
        free(t);
        return r;
    }
    return phpn_str(clip_mem ? clip_mem : "", clip_mem ? clip_len : 0);
}

/* __ui_cursor(name) — mouse cursor shape over the window: "default", "text", "pointer" */
PHPN_BUILTIN(__ui_cursor) {
    (void)self_; (void)argc;
    Value v = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    char name[32];
    snprintf(name, sizeof name, "%.*s", (int)v.len, v.s->data);
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] cursor: %s\n", name);
    if (ui_cursor_hook) ui_cursor_hook(name);
    return PHPN_NULL;
}

static Value live_cb;
static bool live_set = false, live_busy = false;

/* __ui_live(callable) — called with a "resize" event during a native live resize */
PHPN_BUILTIN(__ui_live) {
    (void)self_; (void)argc;
    if (!live_set) phpn_gc_add_root(&live_cb, sizeof live_cb);
    live_cb = argv[0];
    live_set = true;
    return PHPN_NULL;
}

bool ui_live_event(Value e) {
    if (!live_set || live_busy || live_cb.t == T_NULL) return false;
    live_busy = true;
    phpn_call_value(live_cb, 1, &e);
    live_busy = false;
    return true;
}

/* ---------- IME caret rect, accessibility tree ---------- */
void (*ui_ime_hook)(int x, int y, int w, int h) = NULL;
void (*ui_a11y_hook)(const char *json, size_t n) = NULL;
int ui_ime_rect[4] = {0, 0, 0, 0};
static char *a11y_last = NULL;
static size_t a11y_last_len = 0;

/* __ui_ime(x, y, w, h) — caret rect of the focused text input (logical px), for the IME candidate window;
 * w = 0 and h = 0: no text input has focus */
PHPN_BUILTIN(__ui_ime) {
    (void)self_; (void)argc;
    int r[4];
    for (int i = 0; i < 4; i++) {
        Value v = argv[i];
        r[i] = v.t == T_INT ? (int)v.i : v.t == T_FLOAT ? (int)v.f : 0;
    }
    memcpy(ui_ime_rect, r, sizeof r);
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] ime: %d %d %d %d\n", r[0], r[1], r[2], r[3]);
    if (ui_ime_hook) ui_ime_hook(r[0], r[1], r[2], r[3]);
    return PHPN_NULL;
}

/* __ui_a11y(json) — publishes the semantic tree (JSON) to the platform accessibility layer; unchanged trees are
 * not sent twice. __ui_a11y('') -> true when this platform has an accessibility bridge (the app then builds trees). */
PHPN_BUILTIN(__ui_a11y) {
    (void)self_; (void)argc;
    Value v = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    if (v.len == 0) return phpn_bool(ui_a11y_hook != NULL);
    if (!ui_a11y_hook) return phpn_bool(false);
    if (a11y_last && a11y_last_len == v.len && memcmp(a11y_last, v.s->data, v.len) == 0) return phpn_bool(true);
    free(a11y_last);
    a11y_last = malloc(v.len + 1);
    memcpy(a11y_last, v.s->data, v.len);
    a11y_last[v.len] = 0;
    a11y_last_len = v.len;
    ui_a11y_hook(a11y_last, v.len);
    return phpn_bool(true);
}
