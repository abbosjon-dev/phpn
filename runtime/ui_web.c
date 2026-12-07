/* phpn UI: web platform (WebAssembly + <canvas>), for `phpn build --target web`.
 * The software renderer (ui_soft.c) draws into ui_px; present() copies the damaged rectangles to the canvas with putImageData.
 * Events are queued in JavaScript (pointer, wheel, keyboard, resize) and taken one by one in poll();
 * while the queue is empty poll() sleeps with emscripten_sleep (ASYNCIFY, or JSPI with --jspi), so the PHP event loop
 * (Ui.php: while (true) { $e = poll(); ... }) runs unchanged and the browser stays responsive.
 * Text input, IME and accessibility extras live in runtime/web/ui_extras.js (a --pre-js): right / middle buttons and
 * touch, composition events, dropped files (written to /drop/), the caret rect for the input method, and the
 * accessibility mirror (invisible ARIA elements over the canvas, built from the app's semantic tree), and the
 * platform views (ui_pview.c): {webview} as an <iframe>, {video} as a <video> element, placed over the canvas at the
 * widget's box and clipped to its visible part; their load / message / play / ended reports come back as events. */
#include "ui_platform.h"
#include "ui_image.h"

#include <emscripten.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

/* ---------- JavaScript side ---------- */

EM_JS(void, web_ui_open, (const char *title, int w, int h), {
    var canvas = Module['canvas'] || document.getElementById('phpn-canvas'); /* set by the page: not renamed by Closure */
    Module['canvas'] = canvas;
    document.title = UTF8ToString(title);
    var q = Module.phpnEvents = [];
    var dpr = window.devicePixelRatio || 1;
    Module.phpnDpr = dpr;
    // full-window app on small screens and when installed (PWA window), otherwise the requested size
    var standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches;
    var fit = function () {
        var full = standalone || window.innerWidth < w + 32;
        var cw = full ? window.innerWidth : w;
        var ch = full || window.innerHeight < h + 32 ? window.innerHeight : h;
        canvas.style.width = cw + 'px';
        canvas.style.height = ch + 'px';
        return [cw, ch];
    };
    var size = fit();
    Module.phpnSize = size;
    // the app lays out at the size it asked for until it gets a resize event
    if (size[0] !== w || size[1] !== h) q.push([7, size[0], size[1]]);
    var pos = function (e) {
        var r = canvas.getBoundingClientRect();
        return [(e.clientX - r.left) * dpr, (e.clientY - r.top) * dpr];
    };
    var down = false;
    canvas.addEventListener('pointerdown', function (e) {
        down = true;
        canvas.setPointerCapture(e.pointerId);
        var p = pos(e); q.push([1, p[0], p[1]]);
        input.focus({preventScroll: true});
        e.preventDefault();
    });
    canvas.addEventListener('pointermove', function (e) {
        var p = pos(e); q.push([2, p[0], p[1]]);
    });
    canvas.addEventListener('pointerup', function (e) {
        down = false;
        var p = pos(e); q.push([3, p[0], p[1]]);
    });
    canvas.addEventListener('wheel', function (e) {
        var r = canvas.getBoundingClientRect();
        q.push([4, e.clientX - r.left, e.clientY - r.top, e.deltaY > 0 ? 1 : -1]);
        e.preventDefault();
    }, {passive: false});
    canvas.style.touchAction = 'none';
    // hidden input: keyboard (and the on-screen keyboard on phones), IME/composed text
    var input = document.createElement('input');
    input.setAttribute('autocapitalize', 'off');
    input.setAttribute('autocomplete', 'off');
    input.style.cssText = 'position:fixed;left:-1000px;top:0;opacity:0;width:1px;height:1px';
    document.body.appendChild(input);
    Module.phpnInput = input;
    var names = {Enter: 'Enter', Backspace: 'Backspace', Tab: 'Tab', Escape: 'Escape', ArrowLeft: 'Left',
        ArrowRight: 'Right', ArrowUp: 'Up', ArrowDown: 'Down', Delete: 'Delete', Home: 'Home', End: 'End'};
    input.addEventListener('keydown', function (e) {
        var n = names[e.key];
        if (n) { q.push([5, n, e.ctrlKey || e.metaKey ? 1 : 0]); e.preventDefault(); }
        else if ((e.ctrlKey || e.metaKey) && e.key.length === 1) { q.push([5, e.key.toLowerCase(), 1]); e.preventDefault(); }
    });
    input.addEventListener('input', function () {
        if (input.value !== '') { q.push([6, input.value]); input.value = ''; }
    });
    window.addEventListener('resize', function () {
        var s = fit();
        q.push([7, s[0], s[1]]);
    });
    window.addEventListener('popstate', function () { q.push([8]); history.pushState({phpn: 1}, ''); }); // browser "back" button
    history.pushState({phpn: 1}, '');
    Module.phpnHistory = 1;
});

EM_JS(void, web_ui_size, (int *w, int *h, double *dpr), {
    HEAP32[w >> 2] = Module.phpnSize[0];
    HEAP32[h >> 2] = Module.phpnSize[1];
    HEAPF64[dpr >> 3] = Module.phpnDpr;
});

/* show one damaged rectangle: rgba (rw × rh, R G B A bytes, prepared in C) is wrapped as ImageData without a copy */
EM_JS(void, web_ui_present, (int w, int h, unsigned char *rgba, int x0, int y0, int rw, int rh), {
    var canvas = Module['canvas'];
    if (canvas.width !== w || canvas.height !== h) { canvas.width = w; canvas.height = h; }
    var ctx = Module.phpnCtx || (Module.phpnCtx = canvas.getContext('2d'));
    var img = new ImageData(new Uint8ClampedArray(HEAPU8.buffer, rgba, rw * rh * 4), rw, rh);
    ctx.putImageData(img, x0, y0);
});

/* next event: type (0 — none); numbers into nums[0..2]; text into buf */
EM_JS(int, web_ui_next, (double *nums, char *buf, int cap), {
    var q = Module.phpnEvents;
    if (!q || q.length === 0) return 0;
    var e = q.shift();
    // merge consecutive pointer moves
    while (e[0] === 2 && q.length && q[0][0] === 2) e = q.shift();
    if (e[0] === 5 || e[0] === 6) {
        stringToUTF8(e[1], buf, cap);
        HEAPF64[nums >> 3] = e[2] || 0;
    } else if (e[0] >= 9) { /* ui_extras.js: a string, then up to 4 numbers */
        stringToUTF8(String(e[1] || ''), buf, cap);
        for (var k = 2; k < e.length && k < 6; k++) HEAPF64[(nums >> 3) + k - 2] = e[k] || 0;
    } else {
        for (var i = 1; i < e.length && i < 4; i++) HEAPF64[(nums >> 3) + i - 1] = e[i];
    }
    return e[0];
});

/* write files (the SQLite database) back to IndexedDB — called while the app is idle */
EM_JS(void, web_persist, (void), {
    if (Module.phpnPersist) Module.phpnPersist();
});

/* ui_extras.js: input extras, the IME caret rect, the accessibility mirror */
EM_JS(void, web_ui_extras, (void), {
    if (Module['phpnInputExtras']) Module['phpnInputExtras'](Module['canvas'], Module.phpnInput, Module.phpnEvents);
});
EM_JS(void, web_ui_ime, (int x, int y, int w, int h), {
    if (Module['phpnImeRect']) Module['phpnImeRect'](x, y, w, h);
});
EM_JS(void, web_ui_a11y, (const char *json), {
    if (Module['phpnA11y']) Module['phpnA11y'](UTF8ToString(json));
});

/* platform views (ui_pview.c): <iframe> / <video> elements over the canvas (ui_extras.js: phpnPview) */
EM_JS(void, web_ui_pview, (int op, int id, const char *kind, const char *props, double x, double y, double w, double h,
                           double vx, double vy, double vw, double vh, int hidden), {
    if (Module['phpnPview']) Module['phpnPview'](op, id, UTF8ToString(kind), props ? UTF8ToString(props) : '', x, y, w, h, vx, vy, vw, vh, hidden);
});
EM_JS(int, web_ui_open_url, (const char *url), {
    return Module['phpnOpenUrl'] ? (Module['phpnOpenUrl'](UTF8ToString(url)) ? 1 : 0) : 0;
});

static bool pv_supports(const char *kind) { return !strcmp(kind, "webview") || !strcmp(kind, "video"); }
static void pv_send(int op, UiPView *v) {
    web_ui_pview(op, (int)v->id, v->kind, op == 3 ? NULL : v->props, v->x, v->y, v->w, v->h, v->vx, v->vy, v->vw, v->vh, v->hidden ? 1 : 0);
}
static void pv_create(UiPView *v) { pv_send(1, v); }
static void pv_update(UiPView *v, int changed) { (void)changed; pv_send(2, v); }
static void pv_destroy(UiPView *v) { pv_send(3, v); }
static bool open_url(const char *url) { return web_ui_open_url(url) != 0; }

static void ime_hook(int x, int y, int w, int h) { web_ui_ime(x, y, w, h); }
static void a11y_hook(const char *json, size_t n) { (void)n; web_ui_a11y(json); }

EM_JS(void, web_ui_keyboard, (int show), {
    var input = Module.phpnInput;
    if (!input) return;
    /* a screen reader is in the accessibility mirror (ui_extras.js): its text field keeps the focus */
    var a = document.activeElement;
    if (a && a.closest && a.closest('#phpn-a11y')) return;
    if (show) input.focus({preventScroll: true}); else input.blur();
});

/* ---------- platform interface ---------- */

bool ui_plat_open(const char *title, int w, int h) {
    web_ui_open(title, w, h);
    int cw = w, ch = h;
    double dpr = 1;
    web_ui_size(&cw, &ch, &dpr);
    ui_scale = dpr > 0 ? dpr : 1;
    ui_resize((int)(cw * ui_scale + 0.5), (int)(ch * ui_scale + 0.5));
    web_ui_extras();
    ui_ime_hook = ime_hook;
    ui_a11y_hook = a11y_hook;
    ui_pview_hooks = (UiPViewHooks){.supports = pv_supports, .create = pv_create, .update = pv_update, .destroy = pv_destroy};
    ui_open_url_hook = open_url;
    return true;
}

/* only the damaged rectangles go to the canvas: a blinking cursor or a spinner costs a few thousand pixels,
 * not the whole (3x density) screen. ui_px is 0xAARRGGBB (B G R A in memory) -> R G B A for ImageData. */
void ui_plat_present(void) {
    static uint32_t *rgba = NULL;
    static size_t cap = 0;
    static int cw = 0, ch = 0;
    int all[4] = {0, 0, ui_pw, ui_ph};
    bool resized = cw != ui_pw || ch != ui_ph; /* a new canvas size clears it: copy everything */
    cw = ui_pw;
    ch = ui_ph;
    int n = resized ? 1 : ui_damage_n;
    for (int k = 0; k < n; k++) {
        const int *d = resized ? all : ui_damage[k];
        int rw = d[2] - d[0], rh = d[3] - d[1];
        if (rw <= 0 || rh <= 0) continue;
        size_t need = (size_t)rw * (size_t)rh;
        if (need > cap) {
            free(rgba);
            cap = need;
            rgba = malloc(cap * 4);
            if (!rgba) { cap = 0; return; }
        }
        uint32_t *o = rgba;
        for (int y = d[1]; y < d[3]; y++) {
            const uint32_t *s = ui_px + (size_t)y * (size_t)ui_pw + d[0];
            for (int x = 0; x < rw; x++) {
                uint32_t p = s[x];
                o[x] = (p & 0xFF00FF00u) | ((p >> 16) & 0xFFu) | ((p & 0xFFu) << 16) | 0xFF000000u;
            }
            o += rw;
        }
        web_ui_present(ui_pw, ui_ph, (unsigned char *)rgba, d[0], d[1], rw, rh);
    }
}

void ui_plat_keyboard(bool show) { web_ui_keyboard(show ? 1 : 0); }

static double last_persist = 0;
static double last_return = 0; /* when the previous poll returned: the start of the app's current frame */

static Value poll_events(int timeout_ms);

/* The timeout counts from the previous return, not from now: the app asks for the next animation frame in
 * 16 ms, and the time it spent drawing this one is part of those 16 ms (otherwise a 20 ms frame
 * would wait 16 ms more and animate at 27 fps instead of 50). It still yields to the browser at least once. */
Value ui_plat_poll(int timeout_ms) {
    Value e = poll_events(timeout_ms);
    last_return = emscripten_get_now();
    return e;
}

static Value poll_events(int timeout_ms) {
    double nums[5] = {0, 0, 0, 0, 0};
    char buf[8192];
    double start = last_return > 0 ? last_return : emscripten_get_now();
    bool yielded = false;
    for (;;) {
        int t = web_ui_next(nums, buf, (int)sizeof buf);
        switch (t) {
        case 1: return ui_pointer_event("down", nums[0], nums[1]);
        case 2: return ui_pointer_event("move", nums[0], nums[1]);
        case 3: return ui_pointer_event("up", nums[0], nums[1]);
        case 4: {
            Value e = ui_event("scroll");
            ui_event_set(e, "x", phpn_float(nums[0]));
            ui_event_set(e, "y", phpn_float(nums[1]));
            ui_event_set(e, "dy", phpn_float(nums[2]));
            return e;
        }
        case 5: {
            Value e = ui_event("key");
            ui_event_set(e, "key", phpn_str_cstr(buf));
            ui_event_set(e, "ctrl", phpn_bool(nums[0] != 0));
            return e;
        }
        case 6: {
            Value e = ui_event("key");
            ui_event_set(e, "key", PHPN_NULL);
            ui_event_set(e, "ctrl", phpn_bool(false));
            ui_event_set(e, "text", phpn_str_cstr(buf));
            return e;
        }
        case 7: {
            ui_resize((int)(nums[0] * ui_scale + 0.5), (int)(nums[1] * ui_scale + 0.5));
            Value e = ui_event("resize");
            ui_event_set(e, "w", phpn_int((int64_t)nums[0]));
            ui_event_set(e, "h", phpn_int((int64_t)nums[1]));
            return e;
        }
        case 8: return ui_event("back");
        case 9: { /* IME composition */
            Value e = ui_event("compose");
            ui_event_set(e, "text", phpn_str_cstr(buf));
            ui_event_set(e, "caret", phpn_int((int64_t)nums[0]));
            return e;
        }
        case 10: return ui_pointer_event("dragover", nums[0], nums[1]);
        case 11: return ui_event("dragleave");
        case 12: { /* dropped files: paths in /drop/ */
            Value e = ui_pointer_event("drop", nums[0], nums[1]);
            Value paths = phpn_arr(4);
            for (char *s = buf, *nl; *s; s = nl ? nl + 1 : s + strlen(s)) {
                nl = strchr(s, '\n');
                phpn_arr_push(paths.a, phpn_str(s, nl ? (size_t)(nl - s) : strlen(s)));
                if (!nl) break;
            }
            ui_event_set(e, "paths", paths);
            return e;
        }
        case 13: { /* accessibility action from the mirror: "action\nvalue", node id */
            Value e = ui_event("a11y");
            char *nl = strchr(buf, '\n');
            if (nl) *nl = 0;
            ui_event_set(e, "action", phpn_str_cstr(buf));
            if (nl && nl[1]) ui_event_set(e, "value", phpn_str_cstr(nl + 1));
            ui_event_set(e, "id", phpn_int((int64_t)nums[0]));
            return e;
        }
        case 15: { /* a platform view's report: "event\ndata", view id */
            char *nl = strchr(buf, '\n');
            if (nl) *nl = 0;
            ui_pview_emit((int64_t)nums[0], buf, nl ? nl + 1 : "");
            return ui_pview_next_event();
        }
        case 14: { /* a pointer with a secondary button or a touch */
            Value e = ui_pointer_event(buf, nums[0], nums[1]);
            if (nums[2] > 1) ui_event_set(e, "button", phpn_int((int64_t)nums[2]));
            if (nums[3] != 0) ui_event_set(e, "touch", phpn_bool(true));
            return e;
        }
        default: break;
        }
        double now = emscripten_get_now();
        if (timeout_ms >= 0 && yielded && now - start >= timeout_ms) return PHPN_NULL;
        if (now - last_persist > 1500) { last_persist = now; web_persist(); }
        /* yield to the browser (at most one frame); the PHP loop continues when we resume */
        double left = timeout_ms < 0 ? 16 : timeout_ms - (now - start);
        emscripten_sleep(left > 16 ? 16 : left > 0 ? (unsigned)left : 0);
        yielded = true;
    }
}

void ui_plat_close(void) {}
