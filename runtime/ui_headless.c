/* phpn UI: headless platform — no window, events from a script (PHPN_UI_SCRIPT), output to PNG.
 * For testing the Android renderer on a computer (and under qemu) and for screenshots.
 *
 * Script commands (one per line):
 *   tap X Y | down X Y | up X Y | move X Y | scroll X Y DY | wait MS | text TEXT | key Enter | resize W H | shot file.png | back | close
 * When the script ends — "close". If PHPN_UI_SHOT=file.png, the last frame is saved on close.
 * PHPN_UI_SCALE=2 — high density (like a phone screen). */
#include "ui_platform.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

static FILE *script = NULL;
static Value pending; /* tap: the "up" event is queued */
static bool has_pending = false, closed = false;
static int frames = 0;

bool ui_plat_open(const char *title, int w, int h) {
    (void)title;
    const char *s = getenv("PHPN_UI_SCALE");
    if (s && atof(s) > 0) ui_scale = atof(s);
    ui_resize((int)(w * ui_scale + 0.5), (int)(h * ui_scale + 0.5));
    const char *path = getenv("PHPN_UI_SCRIPT");
    if (path && !(script = fopen(path, "r"))) phpn_throwf(&cls_Error, "UI: failed to open script: %s", path);
    phpn_gc_add_root(&pending, sizeof pending);
    return true;
}

void ui_plat_present(void) { frames++; }

void ui_plat_keyboard(bool show) {
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] keyboard: %s\n", show ? "shown" : "hidden");
}

Value ui_plat_poll(int timeout_ms) {
    (void)timeout_ms;
    if (has_pending) { has_pending = false; return pending; }
    if (closed || !script) { closed = true; return ui_event("close"); }
    char line[4096];
    while (fgets(line, sizeof line, script)) {
        line[strcspn(line, "\r\n")] = 0;
        char cmd[32] = "";
        double a = 0, b = 0;
        int off = 0;
        if (sscanf(line, "%31s %n", cmd, &off) < 1 || cmd[0] == '#') continue;
        const char *rest = line + off;
        if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] %s\n", line);
        if (!strcmp(cmd, "tap") || !strcmp(cmd, "down") || !strcmp(cmd, "up") || !strcmp(cmd, "move")) {
            sscanf(rest, "%lf %lf", &a, &b);
            const char *type = !strcmp(cmd, "tap") ? "down" : cmd;
            Value e = ui_pointer_event(type, a * ui_scale, b * ui_scale);
            if (!strcmp(cmd, "tap")) { pending = ui_pointer_event("up", a * ui_scale, b * ui_scale); has_pending = true; }
            return e;
        }
        if (!strcmp(cmd, "scroll")) { /* scroll X Y DY — mouse wheel (DY>0 — down) */
            double dy = 1;
            sscanf(rest, "%lf %lf %lf", &a, &b, &dy);
            Value e = ui_event("scroll");
            ui_event_set(e, "x", phpn_float(a));
            ui_event_set(e, "y", phpn_float(b));
            ui_event_set(e, "dy", phpn_float(dy));
            return e;
        }
        if (!strcmp(cmd, "wait")) { /* wait MS — real time passes, for animations and timers */
            sscanf(rest, "%lf", &a);
            usleep((useconds_t)(a * 1000));
            return PHPN_NULL;
        }
        if (!strcmp(cmd, "text")) {
            Value e = ui_event("key");
            ui_event_set(e, "key", PHPN_NULL);
            ui_event_set(e, "ctrl", phpn_bool(false));
            ui_event_set(e, "text", phpn_str_cstr(rest));
            return e;
        }
        if (!strcmp(cmd, "key")) {
            Value e = ui_event("key");
            ui_event_set(e, "key", phpn_str_cstr(rest));
            ui_event_set(e, "ctrl", phpn_bool(false));
            return e;
        }
        if (!strcmp(cmd, "resize")) {
            sscanf(rest, "%lf %lf", &a, &b);
            ui_resize((int)(a * ui_scale + 0.5), (int)(b * ui_scale + 0.5));
            Value e = ui_event("resize");
            ui_event_set(e, "w", phpn_int((int64_t)a));
            ui_event_set(e, "h", phpn_int((int64_t)b));
            return e;
        }
        if (!strcmp(cmd, "shot")) {
            if (!ui_write_png(rest)) fprintf(stderr, "[ui] failed to write PNG: %s\n", rest);
            continue;
        }
        if (!strcmp(cmd, "back")) return ui_event("back"); /* Android "back" button */
        if (!strcmp(cmd, "close")) break;
        fprintf(stderr, "[ui] unknown command: %s\n", line);
    }
    closed = true;
    return ui_event("close");
}

void ui_plat_close(void) {
    const char *shot = getenv("PHPN_UI_SHOT");
    if (shot) ui_write_png(shot);
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] closed (%d frames)\n", frames);
    if (script) fclose(script);
    script = NULL;
}
