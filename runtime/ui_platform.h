/* phpn UI: interface between the software renderer (ui_soft.c) and the platform layer (ui_headless.c, ui_android.c) */
#ifndef PHPN_UI_PLATFORM_H
#define PHPN_UI_PLATFORM_H
#include "phpn.h"

extern uint32_t *ui_px;     /* physical pixels, 0xAARRGGBB */
extern int ui_pw, ui_ph;    /* physical size */
extern double ui_scale;     /* logical -> physical (screen density) */
/* rectangles redrawn by the frame being presented (physical pixels, x0 y0 x1 y1, end exclusive):
 * ui_plat_present() may copy only these; the rest of ui_px is unchanged since the previous present */
#define UI_DAMAGE_MAX 16
extern int ui_damage[UI_DAMAGE_MAX][4];
extern int ui_damage_n;
void ui_invalidate_all(void); /* the next frame is drawn and presented whole (lost window contents) */

void ui_resize(int pw, int ph);
void ui_logical_size(int *w, int *h);
bool ui_write_png(const char *path);
Value ui_event(const char *type);
void ui_event_set(Value e, const char *k, Value v);
Value ui_pointer_event(const char *type, double px, double py); /* physical coordinates */

/* implemented by the platform */
bool ui_plat_open(const char *title, int w, int h);
void ui_plat_present(void);
Value ui_plat_poll(int timeout_ms);
void ui_plat_close(void);
void ui_plat_keyboard(bool show);
#endif
