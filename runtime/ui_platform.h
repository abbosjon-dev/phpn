/* phpn UI: dasturiy renderer (ui_soft.c) va platforma qatlami (ui_headless.c, ui_android.c) orasidagi interfeys */
#ifndef PHPN_UI_PLATFORM_H
#define PHPN_UI_PLATFORM_H
#include "phpn.h"

extern uint32_t *ui_px;     /* fizik piksellar, 0xAARRGGBB */
extern int ui_pw, ui_ph;    /* fizik o'lcham */
extern double ui_scale;     /* mantiqiy -> fizik (ekran zichligi) */

void ui_resize(int pw, int ph);
void ui_logical_size(int *w, int *h);
bool ui_write_png(const char *path);
Value ui_event(const char *type);
void ui_event_set(Value e, const char *k, Value v);
Value ui_pointer_event(const char *type, double px, double py); /* fizik koordinatalar */

/* platforma amalga oshiradi */
bool ui_plat_open(const char *title, int w, int h);
void ui_plat_present(void);
Value ui_plat_poll(int timeout_ms);
void ui_plat_close(void);
void ui_plat_keyboard(bool show);
#endif
