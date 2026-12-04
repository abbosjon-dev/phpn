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
#endif
