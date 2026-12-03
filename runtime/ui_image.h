#ifndef PHPN_UI_IMAGE_H
#define PHPN_UI_IMAGE_H
#include <stdint.h>
/* RGBA (premultiplied emas), backend keshi: cache (masalan, cairo surface) */
typedef struct { unsigned char *rgba; int w, h; void *cache; } UiImage;
UiImage *ui_image_get(int64_t id);
/* rang: >= 0 — 0xRRGGBB, -1 — yo'q, <= -100 — mavzu tokeni (Theme::TEXT va h.k., __ui_palette bilan beriladi) */
#include "phpn.h"
int64_t ui_color(Value v);
#endif
