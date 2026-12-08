/* phpn UI: headless platform — no window, events from a script (PHPN_UI_SCRIPT), output to PNG.
 * For testing the Android renderer on a computer (and under qemu) and for screenshots.
 *
 * The script commands are listed in ui_script.c (tap, swipe, scroll, wheel, text, key ctrl+c, clipboard, wait,
 * resize, shot, mark, back, close ...). Virtual clock: the UI (animations, timers, toasts, long press, fling
 * velocity — __ui_now) sees time move only with "wait MS" and swipe steps, so a run does the same thing on a fast
 * machine, a busy CI runner or under qemu. The clipboard is in memory (__ui_clipboard_get/set).
 * When the script ends — "close". If PHPN_UI_SHOT=file.png, the last frame is saved on close.
 * PHPN_UI_SCALE=2 — high density (like a phone screen).
 * Platform views (ui_pview.c) are recorded with their rectangles ("dump pviews"), none is native: the app draws
 * its fallbacks — unless PHPN_UI_PVIEW_NATIVE lists kinds ("webview,video") to test the native code path, where
 * the app draws only the backdrop under the (imaginary) native view. __ui_open_url opens nothing. */
#include "ui_platform.h"
#include "ui_image.h"
#include "ui_script.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

static int frames = 0;

/* the virtual clock starts at a fixed point, so even time-based drawing (spinner phase) is reproducible */
__attribute__((constructor)) static void clock_init(void) {
    ui_clock_virtual = true;
    ui_clock = 1000000.0;
    ui_tiles_offline = 1; /* map tiles: no network in tests (PHPN_UI_TILES=1 turns it on) */
}

static Value pointer(const char *type, double x, double y) { return ui_pointer_event(type, x * ui_scale, y * ui_scale); }

static bool resize(int w, int h) {
    ui_resize((int)(w * ui_scale + 0.5), (int)(h * ui_scale + 0.5));
    return true;
}

static bool pv_supports(const char *kind) {
    const char *list = getenv("PHPN_UI_PVIEW_NATIVE");
    if (!list || !*list) return false;
    size_t n = strlen(kind);
    for (const char *p = list; (p = strstr(p, kind)); p += n)
        if ((p == list || p[-1] == ',') && (p[n] == 0 || p[n] == ',')) return true;
    return false;
}

static bool open_url(const char *url) {
    fprintf(stderr, "[ui] open url: %s\n", url);
    return true;
}

bool ui_plat_open(const char *title, int w, int h) {
    (void)title;
    ui_pview_hooks.supports = pv_supports;
    ui_open_url_hook = open_url;
    const char *s = getenv("PHPN_UI_SCALE");
    if (s && atof(s) > 0) ui_scale = atof(s);
    ui_resize((int)(w * ui_scale + 0.5), (int)(h * ui_scale + 0.5));
    ui_script_start(&(UiScriptHost){.virtual_clock = true, .pointer = pointer, .resize = resize, .shot = ui_write_png});
    return true;
}

void ui_plat_present(void) { frames++; }

void ui_plat_keyboard(bool show) {
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] keyboard: %s\n", show ? "shown" : "hidden");
}

Value ui_plat_poll(int timeout_ms) {
    if (!ui_script_active()) return ui_event("close");
    int wait = 0;
    return ui_script_poll(timeout_ms, &wait);
}

void ui_plat_close(void) {
    const char *shot = getenv("PHPN_UI_SHOT");
    if (shot) ui_write_png(shot);
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] closed (%d frames)\n", frames);
    ui_script_stop();
}

/* notify() (mod_notify.c): headless runs (tests, screenshots) print the notification instead of showing it */
bool phpn_platform_notify(const char *title, const char *body, int id) {
    (void)id;
    fprintf(stderr, "[notification] %s: %s\n", title, body);
    return true;
}
