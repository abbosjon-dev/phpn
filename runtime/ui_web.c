/* phpn UI: web platform (WebAssembly + <canvas>), for `phpn build --target web`.
 * The software renderer (ui_soft.c) draws into ui_px; present() copies it to the canvas with putImageData.
 * Events are queued in JavaScript (pointer, wheel, keyboard, resize) and taken one by one in poll();
 * while the queue is empty poll() sleeps with emscripten_sleep (ASYNCIFY, or JSPI with --jspi), so the PHP event loop
 * (Ui.php: while (true) { $e = poll(); ... }) runs unchanged and the browser stays responsive. */
#include "ui_platform.h"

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

EM_JS(void, web_ui_present, (uint32_t *px, int w, int h), {
    var canvas = Module['canvas'];
    if (canvas.width !== w || canvas.height !== h) { canvas.width = w; canvas.height = h; }
    var ctx = Module.phpnCtx || (Module.phpnCtx = canvas.getContext('2d'));
    // ui_px is 0xAARRGGBB (little endian: B G R A in memory) -> RGBA for ImageData
    var src = new Uint8Array(HEAPU8.buffer, px, w * h * 4);
    var img = Module.phpnImg;
    if (!img || img.width !== w || img.height !== h) img = Module.phpnImg = ctx.createImageData(w, h);
    var d = img.data;
    for (var i = 0; i < d.length; i += 4) {
        d[i] = src[i + 2]; d[i + 1] = src[i + 1]; d[i + 2] = src[i]; d[i + 3] = 255;
    }
    ctx.putImageData(img, 0, 0);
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
    } else {
        for (var i = 1; i < e.length && i < 4; i++) HEAPF64[(nums >> 3) + i - 1] = e[i];
    }
    return e[0];
});

/* write files (the SQLite database) back to IndexedDB — called while the app is idle */
EM_JS(void, web_persist, (void), {
    if (Module.phpnPersist) Module.phpnPersist();
});

EM_JS(void, web_ui_keyboard, (int show), {
    var input = Module.phpnInput;
    if (!input) return;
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
    return true;
}

void ui_plat_present(void) { web_ui_present(ui_px, ui_pw, ui_ph); }

void ui_plat_keyboard(bool show) { web_ui_keyboard(show ? 1 : 0); }

static double last_persist = 0;

Value ui_plat_poll(int timeout_ms) {
    double nums[3] = {0, 0, 0};
    char buf[1024];
    int waited = 0;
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
        default: break;
        }
        if (timeout_ms >= 0 && waited >= timeout_ms) return PHPN_NULL;
        double now = emscripten_get_now();
        if (now - last_persist > 1500) { last_persist = now; web_persist(); }
        /* yield to the browser (one frame); the PHP loop continues when we resume */
        emscripten_sleep(timeout_ms >= 0 && timeout_ms - waited < 16 ? (unsigned)(timeout_ms - waited) : 16);
        waited += 16;
    }
}

void ui_plat_close(void) {}
