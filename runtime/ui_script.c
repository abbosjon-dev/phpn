/* phpn UI: scripted input (PHPN_UI_SCRIPT) for tests, demos and CI screenshots. Shared by the headless backend
 * (virtual clock) and the desktop backends X11, Win32 and Cocoa (real time, the events are mixed with native ones).
 *
 * Script commands (one per line, coordinates in logical pixels, "#" starts a comment):
 *   tap X Y | down X Y | up X Y | move X Y      pointer (tap = down + up)
 *   swipe X1 Y1 X2 Y2 [MS] | drag X1 Y1 X2 Y2 [MS]   down, a move every ~16 ms, up (a mouse drag is the same)
 *   scroll X Y DY                               mouse wheel, DY notches (> 0 — down)
 *   wheel X Y DX DY                             trackpad: smooth scrolling by DX, DY pixels (horizontal too)
 *   pinch X Y SCALE                             two-finger zoom (touch screens)
 *   text TEXT                                   typed text
 *   key [MOD+...]NAME                           a key: Enter, Tab, Escape, Backspace, Delete, Left, Right, Up, Down,
 *                                               Home, End, PageUp, PageDown, Space, or a letter; MOD: ctrl, shift,
 *                                               alt, cmd (= ctrl, the shortcut modifier). E.g. key ctrl+c, key shift+Tab
 *   clipboard TEXT                              put TEXT on the clipboard (the system one on desktop backends)
 *   wait MS | resize W H | shot FILE.png | back | close
 *   mark NAME                                   prints "[ui] mark NAME" (stderr, and the file PHPN_UI_MARKS if set)
 *   rclick X Y                                  right (secondary) mouse button click: down + up with button 3
 *   longpress X Y [MS]                          touch press held MS ms (default 600), then released
 *   drop X Y PATH...                            files dropped from the OS at X Y ("dragover", then "drop")
 *   compose TEXT [CARET]                        IME composition: TEXT is the preedit ("" cancels), CARET in chars
 *   commit TEXT                                 IME commit: ends the composition, TEXT is typed
 *   dump WHAT                                   asks the app to print state to stdout: a11y (the semantic tree),
 *                                               a11y-json (the tree as a platform bridge gets it, one line),
 *                                               ime (the caret rect reported to the input method)
 *   a11y ACTION LABEL|#ID                       an assistive technology action on a node: tap, focus, set=VALUE,
 *                                               increment, decrement, dismiss
 *   pview ID EVENT [DATA]                       a platform view (web view, video) reports EVENT (load, message, ended,
 *                                               error ...) with DATA, as its native view would; "dump pviews" prints
 *                                               the recorded views and their rectangles
 *   pview-tap ID X Y | pview-type ID TEXT       input into a native view (X Y inside its box): a click, typed text
 *                                               (macOS: AppKit events; Windows: SendInput) — a text field in a web page
 * Headless: the UI (animations, timers, toasts, long press, fling velocity — __ui_now) sees time move only with
 * "wait MS" (stepped frame by frame, as the event loop asks) and swipe steps, so a run does the same thing on a fast
 * machine, a busy CI runner or under qemu; "wait" also sleeps the same real time, so real I/O keeps going.
 * Desktop: real time; "resize" resizes the window, "shot" saves the app's frame (not the window frame).
 * When the script ends: "close". */
#include "ui_script.h"
#include "ui_image.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/time.h>
#include <unistd.h>
#ifdef __EMSCRIPTEN__
#include <emscripten.h>
#endif

static UiScriptHost host;
static FILE *script = NULL;
static bool active = false;
static Value pending; /* tap: the "up" event is queued */
static bool has_pending = false;
/* swipe in progress: moves left to send, then the "up" */
static struct { int i, n; double x1, y1, x2, y2, step, next_at; } sw;
static double wait_left = 0;  /* virtual clock: milliseconds of "wait" left */
static double wait_until = 0; /* real clock: end of the "wait" (ms) */
static double clock_ms = 0;   /* virtual time since the start */
static Value after;           /* longpress: the "up" sent once the hold time has passed */
static bool has_after = false;

static double now_ms(void) {
    struct timeval tv;
    gettimeofday(&tv, NULL);
    return tv.tv_sec * 1000.0 + tv.tv_usec / 1000.0;
}

static void advance(double ms) {
    clock_ms += ms;
    ui_clock = 1000000.0 + clock_ms / 1000.0;
}

static void real_sleep(double ms) {
#ifdef __EMSCRIPTEN__
    emscripten_sleep((unsigned)(ms + 0.5)); /* yields to JS, so fetch() promises and WebSocket events arrive */
#else
    usleep((useconds_t)(ms * 1000));
#endif
}

Value ui_script_event(const char *type) {
    Value r = phpn_arr(8);
    phpn_arr_set(r.a, phpn_str_cstr("type"), phpn_str_cstr(type));
    return r;
}
void ui_script_set(Value e, const char *k, Value v) { phpn_arr_set(e.a, phpn_str_cstr(k), v); }

static Value pointer(const char *type, double x, double y) {
    if (host.pointer) return host.pointer(type, x, y);
    Value e = ui_script_event(type);
    ui_script_set(e, "x", phpn_float(x));
    ui_script_set(e, "y", phpn_float(y));
    ui_script_set(e, "button", phpn_int(1));
    return e;
}

static Value key_event(const char *key, const char *text, bool ctrl, bool shift, bool alt) {
    Value e = ui_script_event("key");
    ui_script_set(e, "key", key ? phpn_str_cstr(key) : PHPN_NULL);
    ui_script_set(e, "ctrl", phpn_bool(ctrl));
    ui_script_set(e, "shift", phpn_bool(shift));
    ui_script_set(e, "alt", phpn_bool(alt));
    if (text) ui_script_set(e, "text", phpn_str_cstr(text));
    return e;
}

/* "key ctrl+shift+Left" -> a key event */
static Value parse_key(const char *spec) {
    bool ctrl = false, shift = false, alt = false;
    char buf[64];
    snprintf(buf, sizeof buf, "%s", spec);
    char *name = buf, *plus;
    while ((plus = strchr(name, '+')) && plus[1]) {
        *plus = 0;
        if (!strcasecmp(name, "ctrl") || !strcasecmp(name, "control") || !strcasecmp(name, "cmd") ||
            !strcasecmp(name, "command") || !strcasecmp(name, "meta"))
            ctrl = true;
        else if (!strcasecmp(name, "shift")) shift = true;
        else if (!strcasecmp(name, "alt") || !strcasecmp(name, "option")) alt = true;
        else fprintf(stderr, "[ui] unknown key modifier: %s\n", name);
        name = plus + 1;
    }
    if (!strcasecmp(name, "Space")) return ctrl || alt ? key_event("Space", NULL, ctrl, shift, alt) : key_event(NULL, " ", false, shift, false);
    if (name[0] && !name[1]) { /* a letter: with ctrl/cmd a shortcut (key "c"), else typed text */
        char t[2] = {name[0], 0};
        if (ctrl || alt) {
            t[0] = (char)(t[0] >= 'A' && t[0] <= 'Z' ? t[0] - 'A' + 'a' : t[0]);
            return key_event(t, NULL, ctrl, shift, alt);
        }
        return key_event(NULL, t, false, shift, false);
    }
    return key_event(name, NULL, ctrl, shift, alt);
}

bool ui_script_start(const UiScriptHost *h) {
    host = *h;
    const char *path = getenv("PHPN_UI_SCRIPT");
    if (!path || !*path) return false;
    if (!(script = fopen(path, "r"))) phpn_throwf(&cls_Error, "UI: failed to open script: %s", path);
    phpn_gc_add_root(&pending, sizeof pending);
    phpn_gc_add_root(&after, sizeof after);
    active = true;
    return true;
}

bool ui_script_active(void) { return active; }

void ui_script_stop(void) {
    if (script) fclose(script);
    script = NULL;
    active = false;
}

Value ui_script_poll(int timeout_ms, int *wait_ms) {
    *wait_ms = 0;
    if (!active) return PHPN_NULL;
    if (has_pending) { has_pending = false; return pending; }
    if (host.virtual_clock && wait_left > 0) {
        /* one frame of the wait: as long as the event loop would block (next animation frame or timer) */
        double step = timeout_ms > 0 ? timeout_ms : 1;
        if (step > wait_left) step = wait_left;
        wait_left -= step;
        advance(step);
        real_sleep(step);
        return PHPN_NULL;
    }
    if (!host.virtual_clock && wait_until > 0) {
        double left = wait_until - now_ms();
        if (left > 0) {
            *wait_ms = timeout_ms >= 0 && timeout_ms < left ? timeout_ms : (int)(left + 0.999);
            return PHPN_NULL;
        }
        wait_until = 0;
    }
    if (has_after) { has_after = false; return after; }
    if (sw.n > 0) {
        if (!host.virtual_clock) {
            double left = sw.next_at - now_ms();
            if (left > 0) {
                *wait_ms = (int)(left + 0.999);
                return PHPN_NULL;
            }
            sw.next_at += sw.step;
        }
        if (sw.i < sw.n) {
            sw.i++;
            if (host.virtual_clock) advance(sw.step);
            return pointer("move", sw.x1 + (sw.x2 - sw.x1) * sw.i / sw.n, sw.y1 + (sw.y2 - sw.y1) * sw.i / sw.n);
        }
        sw.n = 0;
        return pointer("up", sw.x2, sw.y2);
    }
    char line[4096];
    while (script && fgets(line, sizeof line, script)) {
        line[strcspn(line, "\r\n")] = 0;
        char cmd[32] = "";
        double a = 0, b = 0;
        int off = 0;
        if (sscanf(line, "%31s %n", cmd, &off) < 1 || cmd[0] == '#') continue;
        const char *rest = line + off;
        if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] %s\n", line);
        if (!strcmp(cmd, "tap") || !strcmp(cmd, "down") || !strcmp(cmd, "up") || !strcmp(cmd, "move")) {
            sscanf(rest, "%lf %lf", &a, &b);
            bool tap = !strcmp(cmd, "tap");
            Value e = pointer(tap ? "down" : cmd, a, b);
            if (tap) { pending = pointer("up", a, b); has_pending = true; }
            return e;
        }
        if (!strcmp(cmd, "swipe") || !strcmp(cmd, "drag")) {
            double ms = 300;
            sscanf(rest, "%lf %lf %lf %lf %lf", &sw.x1, &sw.y1, &sw.x2, &sw.y2, &ms);
            sw.n = ms > 16 ? (int)(ms / 16) : 1;
            sw.i = 0;
            sw.step = ms / sw.n;
            sw.next_at = now_ms() + sw.step;
            return pointer("down", sw.x1, sw.y1);
        }
        if (!strcmp(cmd, "rclick")) { /* rclick X Y — secondary button (context menu) */
            sscanf(rest, "%lf %lf", &a, &b);
            Value e = pointer("down", a, b);
            ui_script_set(e, "button", phpn_int(3));
            pending = pointer("up", a, b);
            ui_script_set(pending, "button", phpn_int(3));
            has_pending = true;
            return e;
        }
        if (!strcmp(cmd, "longpress")) { /* longpress X Y [MS] — a touch held still */
            double ms = 600;
            sscanf(rest, "%lf %lf %lf", &a, &b, &ms);
            Value e = pointer("down", a, b);
            ui_script_set(e, "touch", phpn_bool(true));
            after = pointer("up", a, b);
            ui_script_set(after, "touch", phpn_bool(true));
            has_after = true;
            if (host.virtual_clock) wait_left = ms;
            else wait_until = now_ms() + ms;
            return e;
        }
        if (!strcmp(cmd, "drop")) { /* drop X Y PATH... — OS file drop */
            int n = 0;
            sscanf(rest, "%lf %lf %n", &a, &b, &n);
            Value paths = phpn_arr(4);
            char buf[4096];
            snprintf(buf, sizeof buf, "%s", rest + n);
            for (char *t = strtok(buf, " \t"); t; t = strtok(NULL, " \t")) phpn_arr_push(paths.a, phpn_str_cstr(t));
            Value e = ui_script_event("dragover");
            ui_script_set(e, "x", phpn_float(a));
            ui_script_set(e, "y", phpn_float(b));
            pending = ui_script_event("drop");
            ui_script_set(pending, "x", phpn_float(a));
            ui_script_set(pending, "y", phpn_float(b));
            ui_script_set(pending, "paths", paths);
            has_pending = true;
            return e;
        }
        if (!strcmp(cmd, "compose")) { /* compose TEXT [CARET] — IME preedit; a trailing number is the caret */
            char buf[4096];
            snprintf(buf, sizeof buf, "%s", rest);
            long caret = -1;
            char *sp = strrchr(buf, ' ');
            if (sp && sp[1]) {
                char *end;
                long c = strtol(sp + 1, &end, 10);
                if (!*end) { caret = c; *sp = 0; }
            }
            if (!strcmp(buf, "\"\"")) buf[0] = 0;
            Value e = ui_script_event("compose");
            ui_script_set(e, "text", phpn_str_cstr(buf));
            ui_script_set(e, "caret", phpn_int(caret));
            return e;
        }
        if (!strcmp(cmd, "commit")) return key_event(NULL, rest, false, false, false);
        if (!strcmp(cmd, "dump")) {
            Value e = ui_script_event("dump");
            ui_script_set(e, "what", phpn_str_cstr(rest));
            return e;
        }
        if (!strcmp(cmd, "a11y")) { /* a11y ACTION TARGET — TARGET: a label, or #ID */
            char act[64] = "";
            int n = 0;
            sscanf(rest, "%63s %n", act, &n);
            Value e = ui_script_event("a11y");
            char *eq = strchr(act, '=');
            if (eq) { *eq = 0; ui_script_set(e, "value", phpn_str_cstr(eq + 1)); }
            ui_script_set(e, "action", phpn_str_cstr(act));
            const char *t = rest + n;
            if (t[0] == '#') ui_script_set(e, "id", phpn_int(atoll(t + 1)));
            else ui_script_set(e, "label", phpn_str_cstr(t));
            return e;
        }
        if (!strcmp(cmd, "pview")) { /* pview ID EVENT [DATA] — queued like a native view's report */
            char ev[64] = "";
            long long id = 0;
            int n = 0;
            if (sscanf(rest, "%lld %63s %n", &id, ev, &n) >= 2) ui_pview_emit(id, ev, rest + n);
            continue;
        }
        if (!strcmp(cmd, "pview-tap") || !strcmp(cmd, "pview-type")) { /* input into a native view */
            long long id = 0;
            double px = 0, py = 0;
            int n = 0;
            bool tap = !strcmp(cmd, "pview-tap");
            if (tap ? sscanf(rest, "%lld %lf %lf", &id, &px, &py) == 3 : sscanf(rest, "%lld %n", &id, &n) >= 1) {
                if (ui_pview_input_hook) ui_pview_input_hook(id, tap ? "tap" : "type", px, py, tap ? NULL : rest + n);
                else fprintf(stderr, "[ui] %s: no native views here\n", cmd);
            }
            continue;
        }
        if (!strcmp(cmd, "pinch")) { /* pinch X Y SCALE — two-finger zoom (touch screens) */
            double scale = 1;
            sscanf(rest, "%lf %lf %lf", &a, &b, &scale);
            Value e = ui_script_event("pinch");
            ui_script_set(e, "x", phpn_float(a));
            ui_script_set(e, "y", phpn_float(b));
            ui_script_set(e, "scale", phpn_float(scale));
            return e;
        }
        if (!strcmp(cmd, "mark")) {
            fprintf(stderr, "[ui] mark %s\n", rest);
            fflush(stderr);
            /* PHPN_UI_MARKS=FILE: marks appended to a file too (screenshot drivers; stderr may not reach them) */
            const char *mf = getenv("PHPN_UI_MARKS");
            FILE *f = mf && *mf ? fopen(mf, "a") : NULL;
            if (f) { fprintf(f, "[ui] mark %s\n", rest); fclose(f); }
            continue;
        }
        if (!strcmp(cmd, "scroll")) { /* scroll X Y DY — mouse wheel (DY>0 — down) */
            double dy = 1;
            sscanf(rest, "%lf %lf %lf", &a, &b, &dy);
            Value e = ui_script_event("scroll");
            ui_script_set(e, "x", phpn_float(a));
            ui_script_set(e, "y", phpn_float(b));
            ui_script_set(e, "dy", phpn_float(dy));
            return e;
        }
        if (!strcmp(cmd, "wheel")) { /* wheel X Y DX DY — trackpad pixels; scroll events count 56 px per notch */
            double dx = 0, dy = 0;
            sscanf(rest, "%lf %lf %lf %lf", &a, &b, &dx, &dy);
            Value e = ui_script_event("scroll");
            ui_script_set(e, "x", phpn_float(a));
            ui_script_set(e, "y", phpn_float(b));
            ui_script_set(e, "dx", phpn_float(dx / 56.0));
            ui_script_set(e, "dy", phpn_float(dy / 56.0));
            ui_script_set(e, "smooth", phpn_bool(true));
            return e;
        }
        if (!strcmp(cmd, "wait")) { /* wait MS — time passes (virtual and real), for animations, timers and I/O */
            sscanf(rest, "%lf", &a);
            if (a <= 0) return PHPN_NULL; /* just a frame */
            if (host.virtual_clock) wait_left = a;
            else wait_until = now_ms() + a;
            return ui_script_poll(timeout_ms, wait_ms);
        }
        if (!strcmp(cmd, "text")) return key_event(NULL, rest, false, false, false);
        if (!strcmp(cmd, "key")) return parse_key(rest);
        if (!strcmp(cmd, "clipboard")) {
            ui_clipboard_store(rest, strlen(rest));
            continue;
        }
        if (!strcmp(cmd, "resize")) {
            sscanf(rest, "%lf %lf", &a, &b);
            if (host.resize && host.resize((int)a, (int)b)) {
                Value e = ui_script_event("resize");
                ui_script_set(e, "w", phpn_int((int64_t)a));
                ui_script_set(e, "h", phpn_int((int64_t)b));
                return e;
            }
            continue;
        }
        if (!strcmp(cmd, "shot")) {
            if (!host.shot || !host.shot(rest)) fprintf(stderr, "[ui] failed to write PNG: %s\n", rest);
            continue;
        }
        if (!strcmp(cmd, "back")) return ui_script_event("back"); /* Android "back" button */
        if (!strcmp(cmd, "close")) break;
        fprintf(stderr, "[ui] unknown command: %s\n", line);
    }
    ui_script_stop();
    return ui_script_event("close");
}
