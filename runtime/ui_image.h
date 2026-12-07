#ifndef PHPN_UI_IMAGE_H
#define PHPN_UI_IMAGE_H
#include <stdint.h>
/* RGBA (not premultiplied), backend cache: cache (e.g. a cairo surface) */
typedef struct { unsigned char *rgba; int w, h; void *cache; } UiImage;
UiImage *ui_image_get(int64_t id);
/* color: >= 0 — 0xRRGGBB, -1 — none, <= -100 — theme token (Theme::TEXT etc., set via __ui_palette) */
#include "phpn.h"
int64_t ui_color(Value v);
/* UI clock for animations, timers and gestures (__ui_now, seconds). Real time, unless a platform
 * turns on the virtual clock (headless scripts: time moves only with "wait" and swipe steps). */
extern bool ui_clock_virtual;
extern double ui_clock;

/* Clipboard and mouse cursor (ui_image.c, shared by all backends). The builtins __ui_clipboard_get/set keep an
 * in-memory clipboard (headless tests, mobile); a desktop backend installs hooks to the system clipboard. */
extern void (*ui_clipboard_set_hook)(const char *s, size_t n);
extern char *(*ui_clipboard_get_hook)(size_t *n); /* malloc'd UTF-8, or NULL: nothing to paste */
extern void (*ui_cursor_hook)(const char *name);   /* "default", "text" (I-beam), "pointer" (hand) */
void ui_clipboard_store(const char *s, size_t n);  /* also used by the "clipboard TEXT" script command */
/* Live resize: a desktop backend whose window system resizes in a nested loop (Win32 sizing, Cocoa live resize)
 * hands the "resize" event to the app right away (__ui_live callback: relayout and repaint), true if it was handled. */
bool ui_live_event(Value e);
/* IME: the app reports the caret rect of the focused text input (__ui_ime, logical px; w = h = 0 — no focus);
 * a backend positions its candidate / preedit window there. */
extern void (*ui_ime_hook)(int x, int y, int w, int h);
extern int ui_ime_rect[4];
/* Accessibility: the app publishes its semantic tree as JSON (__ui_a11y); a backend with a screen reader
 * bridge (web: hidden ARIA DOM mirror) installs this hook. Actions come back as {type:"a11y"} events. */
extern void (*ui_a11y_hook)(const char *json, size_t n);

/* Platform views (ui_pview.c): native child views (a web view, a video player) placed over the rendered surface.
 * The app reports every view drawn in a frame with its box (__ui_pview) and ends the frame with __ui_pview_end;
 * the clip in force (scroll areas, __ui_clip) gives the visible part. A backend that can show a kind natively
 * installs ui_pview_hooks; otherwise the app draws its own fallback and the views are only recorded (headless
 * tests read them with __ui_pviews). Coordinates are logical pixels in window space. */
typedef struct UiPView {
    int64_t id;
    char kind[16];          /* "webview", "video", "map" */
    double x, y, w, h;      /* the view's box */
    double vx, vy, vw, vh;  /* its visible part (the box inside the clip); vw = vh = 0: nothing visible */
    bool hidden;            /* covered by an overlay (dialog, sheet, menu) or clipped away */
    bool native;            /* shown by the backend (false: the app draws a fallback) */
    char *props;            /* the widget's attributes, a JSON object (url, html, src, controls ...) */
    void *handle;           /* backend data */
    bool seen;              /* reported in the current frame */
} UiPView;
enum { UI_PV_RECT = 1, UI_PV_PROPS = 2, UI_PV_VISIBILITY = 4 };
typedef struct {
    bool (*supports)(const char *kind);              /* can this kind be shown natively? */
    void (*create)(UiPView *v);                      /* a new view: create it (props, rect and visibility are set) */
    void (*update)(UiPView *v, int changed);         /* UI_PV_* bits */
    void (*destroy)(UiPView *v);                     /* gone from the frame (or the window closes) */
} UiPViewHooks;
extern UiPViewHooks ui_pview_hooks;
/* opens a URL in the system browser (__ui_open_url); NULL: the default for the platform (xdg-open, none) */
extern bool (*ui_open_url_hook)(const char *url);
/* a native view reports something (load, message, ended, error ...): queued for the app as
 * {type: "pview", id, event, data}; safe on any thread. ui_pview_wake (if set) wakes a blocking poll. */
void ui_pview_emit(int64_t id, const char *event, const char *data);
extern void (*ui_pview_wake)(void);
Value ui_pview_next_event(void); /* app thread: the oldest queued event, or PHPN_NULL */
/* the clip stack, mirrored by the drawing backends' __ui_clip / __ui_unclip (logical px) */
void ui_pview_clip_push(double x, double y, double w, double h);
void ui_pview_clip_pop(void);
void ui_pview_close_all(void); /* the window closes: destroy every native view */
void ui_pview_refresh(void);   /* the backend's own offset of the UI changed: every native view gets its rect again */
/* {map} as a MapKit map (ui_mapkit.m: iOS and macOS). ui_mapkit_create returns a retained MKMapView (a UIView /
 * NSView) that reports "move" ({lat, lng, zoom} after the user panned or zoomed it) and "marker" (the index of a
 * tapped marker) for view id; ui_mapkit_apply sets the props JSON ({lat, lng, zoom, markers}) for a box of w x h
 * points (after the view got that size); ui_mapkit_destroy releases it. Main thread only. */
void *ui_mapkit_create(int64_t id);
void ui_mapkit_apply(void *map, const char *props, double w, double h);
void ui_mapkit_destroy(void *map);
#endif
