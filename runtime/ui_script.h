/* phpn UI: scripted input (PHPN_UI_SCRIPT) — one player shared by the headless backend and the desktop backends
 * (X11, Win32, Cocoa). The commands are listed in ui_script.c. */
#ifndef PHPN_UI_SCRIPT_H
#define PHPN_UI_SCRIPT_H
#include "phpn.h"

typedef struct {
    /* true (headless): time moves only with "wait" and swipe steps (the virtual __ui_now clock);
     * false (desktop): real time, the caller waits for native events between script steps */
    bool virtual_clock;
    /* pointer event at logical coordinates (NULL: a plain {type, x, y, button} array) */
    Value (*pointer)(const char *type, double x, double y);
    /* "resize W H" (logical): true — the player emits the "resize" event itself (headless);
     * false — the window was resized and the native resize event follows (desktop) */
    bool (*resize)(int w, int h);
    /* "shot FILE.png" — save the current frame */
    bool (*shot)(const char *path);
} UiScriptHost;

/* opens PHPN_UI_SCRIPT (throws if it is set but cannot be read); false: no script */
bool ui_script_start(const UiScriptHost *host);
/* a script is being played (after its end: one "close" event, then false) */
bool ui_script_active(void);
/* The next scripted event, or PHPN_NULL. *wait_ms: how long the caller may wait for native events before asking
 * again (desktop: the rest of a "wait" or the next swipe step, at most timeout_ms; 0 — ask again at once). */
Value ui_script_poll(int timeout_ms, int *wait_ms);
void ui_script_stop(void);

/* event helpers shared with the backends: {"type": type} and e[k] = v */
Value ui_script_event(const char *type);
void ui_script_set(Value e, const char *k, Value v);
#endif
