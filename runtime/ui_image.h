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
#endif
