/* phpn UI: dasturiy (software) renderer — Phpn\Ui'ning __ui_* primitivlari xotiradagi ARGB32 bufer ustida.
 * X11/cairo'siz ishlaydi: Android (ui_android.c) va headless rejim (ui_headless.c, testlar va skrinshotlar uchun).
 *
 * Shakllar signed-distance usulida anti-aliasing bilan chiziladi; matn — stb_truetype (glif keshi bilan).
 * Barcha koordinatalar mantiqiy pikselda; ui_scale (masalan, Android zichligi 2.75) bilan fizik pikselga o'tkaziladi. */
#include "phpn.h"
#include "ui_platform.h"
#include "ui_image.h"

#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define STB_TRUETYPE_IMPLEMENTATION
#define STBTT_STATIC
#include "third_party/stb_truetype.h"
#define STB_IMAGE_WRITE_IMPLEMENTATION
#define STB_IMAGE_WRITE_STATIC
#define STBIW_WINDOWS_UTF8
#include "third_party/stb_image_write.h"

#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

/* ---------- framebuffer ---------- */
uint32_t *ui_px = NULL;  /* 0xAARRGGBB */
int ui_pw = 0, ui_ph = 0; /* fizik o'lcham */
double ui_scale = 1.0;
static int LW, LH;        /* mantiqiy o'lcham */

void ui_resize(int pw, int ph) {
    if (pw < 1) pw = 1;
    if (ph < 1) ph = 1;
    if (pw == ui_pw && ph == ui_ph && ui_px) return;
    free(ui_px);
    ui_pw = pw;
    ui_ph = ph;
    ui_px = calloc((size_t)pw * (size_t)ph, 4);
    LW = (int)lround(pw / ui_scale);
    LH = (int)lround(ph / ui_scale);
}
void ui_logical_size(int *w, int *h) { *w = LW; *h = LH; }

/* kesish to'rtburchagi (fizik piksel): __ui_clip / __ui_unclip — ScrollView va ro'yxatlar uchun */
#define CLIP_MAX 32
static int clip_x0 = 0, clip_y0 = 0, clip_x1 = 1 << 30, clip_y1 = 1 << 30;
static int clip_stack[CLIP_MAX][4], clip_n = 0;

/* shaffoflik: rang alfa kanali (0xAARRGGBB, 0 = to'liq) va global __ui_opacity */
static double g_alpha = 1.0, g_opacity = 1.0;

static inline void blend(int x, int y, uint32_t rgb, double a) {
    a *= g_alpha * g_opacity;
    if (a <= 0.0 || x < clip_x0 || y < clip_y0 || x >= clip_x1 || y >= clip_y1 || x < 0 || y < 0 || x >= ui_pw || y >= ui_ph) return;
    if (a > 1.0) a = 1.0;
    uint32_t *p = &ui_px[(size_t)y * (size_t)ui_pw + (size_t)x];
    uint32_t d = *p;
    int ia = (int)(a * 256.0);
    int r = (int)((d >> 16) & 255), g = (int)((d >> 8) & 255), b = (int)(d & 255);
    int sr = (int)((rgb >> 16) & 255), sg = (int)((rgb >> 8) & 255), sb = (int)(rgb & 255);
    r += ((sr - r) * ia) >> 8;
    g += ((sg - g) * ia) >> 8;
    b += ((sb - b) * ia) >> 8;
    *p = 0xFF000000u | ((uint32_t)r << 16) | ((uint32_t)g << 8) | (uint32_t)b;
}

static inline double clamp01(double v) { return v < 0 ? 0 : v > 1 ? 1 : v; }

/* ---------- signed distance shakllar (fizik pikselda) ---------- */

/* yumaloq to'rtburchak: markaz (cx,cy), yarim o'lcham (hx,hy), radius r */
static double sd_rrect(double px, double py, double cx, double cy, double hx, double hy, double r) {
    double qx = fabs(px - cx) - hx + r, qy = fabs(py - cy) - hy + r;
    double ox = qx > 0 ? qx : 0, oy = qy > 0 ? qy : 0;
    double in = (qx > qy ? qx : qy);
    return sqrt(ox * ox + oy * oy) + (in < 0 ? in : 0) - r;
}

static void fill_rrect(double x, double y, double w, double h, double r, uint32_t rgb) {
    if (w <= 0 || h <= 0) return;
    if (r > w / 2) r = w / 2;
    if (r > h / 2) r = h / 2;
    double cx = x + w / 2, cy = y + h / 2;
    int x0 = (int)floor(x) - 1, y0 = (int)floor(y) - 1, x1 = (int)ceil(x + w) + 1, y1 = (int)ceil(y + h) + 1;
    if (x0 < 0) x0 = 0;
    if (y0 < 0) y0 = 0;
    if (x1 > ui_pw) x1 = ui_pw;
    if (y1 > ui_ph) y1 = ui_ph;
    for (int j = y0; j < y1; j++) {
        double py = j + 0.5;
        for (int i = x0; i < x1; i++) {
            double d = sd_rrect(i + 0.5, py, cx, cy, w / 2, h / 2, r);
            if (d < 0.5) blend(i, j, rgb, clamp01(0.5 - d));
        }
    }
}

static void stroke_rrect(double x, double y, double w, double h, double r, double lw, uint32_t rgb) {
    if (r > w / 2) r = w / 2;
    if (r > h / 2) r = h / 2;
    double cx = x + w / 2, cy = y + h / 2, hl = lw / 2;
    int x0 = (int)floor(x - hl) - 1, y0 = (int)floor(y - hl) - 1, x1 = (int)ceil(x + w + hl) + 1, y1 = (int)ceil(y + h + hl) + 1;
    if (x0 < 0) x0 = 0;
    if (y0 < 0) y0 = 0;
    if (x1 > ui_pw) x1 = ui_pw;
    if (y1 > ui_ph) y1 = ui_ph;
    for (int j = y0; j < y1; j++)
        for (int i = x0; i < x1; i++) {
            double d = fabs(sd_rrect(i + 0.5, j + 0.5, cx, cy, w / 2, h / 2, r)) - hl;
            if (d < 0.5) blend(i, j, rgb, clamp01(0.5 - d));
        }
}

/* yumaloq uchli kesma (kapsula) */
static void draw_line(double ax, double ay, double bx, double by, double lw, uint32_t rgb) {
    double hl = lw / 2;
    if (hl < 0.5) hl = 0.5; /* juda ingichka chiziqlar ham ko'rinsin */
    int x0 = (int)floor(fmin(ax, bx) - hl) - 1, x1 = (int)ceil(fmax(ax, bx) + hl) + 1;
    int y0 = (int)floor(fmin(ay, by) - hl) - 1, y1 = (int)ceil(fmax(ay, by) + hl) + 1;
    if (x0 < 0) x0 = 0;
    if (y0 < 0) y0 = 0;
    if (x1 > ui_pw) x1 = ui_pw;
    if (y1 > ui_ph) y1 = ui_ph;
    double dx = bx - ax, dy = by - ay, l2 = dx * dx + dy * dy;
    double alpha = lw / 2 < 0.5 ? lw : 1.0;
    for (int j = y0; j < y1; j++)
        for (int i = x0; i < x1; i++) {
            double px = i + 0.5 - ax, py = j + 0.5 - ay;
            double t = l2 > 0 ? (px * dx + py * dy) / l2 : 0;
            t = t < 0 ? 0 : t > 1 ? 1 : t;
            double ex = px - t * dx, ey = py - t * dy;
            double d = sqrt(ex * ex + ey * ey) - hl;
            if (d < 0.5) blend(i, j, rgb, clamp01(0.5 - d) * alpha);
        }
}

static void fill_circle(double cx, double cy, double r, uint32_t rgb) {
    int x0 = (int)floor(cx - r) - 1, x1 = (int)ceil(cx + r) + 1, y0 = (int)floor(cy - r) - 1, y1 = (int)ceil(cy + r) + 1;
    if (x0 < 0) x0 = 0;
    if (y0 < 0) y0 = 0;
    if (x1 > ui_pw) x1 = ui_pw;
    if (y1 > ui_ph) y1 = ui_ph;
    for (int j = y0; j < y1; j++)
        for (int i = x0; i < x1; i++) {
            double dx = i + 0.5 - cx, dy = j + 0.5 - cy;
            double d = sqrt(dx * dx + dy * dy) - r;
            if (d < 0.5) blend(i, j, rgb, clamp01(0.5 - d));
        }
}

/* ---------- shriftlar (stb_truetype) ---------- */
typedef struct { stbtt_fontinfo info; unsigned char *data; bool ok; } Font;
static Font fonts[2]; /* 0 — oddiy, 1 — qalin */
static bool fonts_loaded = false;
static bool fake_bold = false;

static unsigned char *read_file(const char *path) {
    FILE *f = fopen(path, "rb");
    if (!f) return NULL;
    fseek(f, 0, SEEK_END);
    long n = ftell(f);
    fseek(f, 0, SEEK_SET);
    unsigned char *d = malloc((size_t)n);
    if (d && fread(d, 1, (size_t)n, f) != (size_t)n) { free(d); d = NULL; }
    fclose(f);
    return d;
}

static bool load_font(Font *ft, const char *path) {
    if (!path) return false;
    unsigned char *d = read_file(path);
    if (!d) return false;
    if (!stbtt_InitFont(&ft->info, d, stbtt_GetFontOffsetForIndex(d, 0))) { free(d); return false; }
    ft->data = d;
    ft->ok = true;
    return true;
}

static void ensure_fonts(void) {
    if (fonts_loaded) return;
    fonts_loaded = true;
    static const char *regular[] = {
        "/system/fonts/Roboto-Regular.ttf", "/system/fonts/NotoSans-Regular.ttf", "/system/fonts/DroidSans.ttf",
        "/usr/share/fonts/truetype/roboto/unhinted/RobotoTTF/Roboto-Regular.ttf",
        "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf", "/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf",
        "C:\\Windows\\Fonts\\segoeui.ttf", "C:\\Windows\\Fonts\\arial.ttf", "C:\\Windows\\Fonts\\tahoma.ttf",
        "/System/Library/Fonts/Supplemental/Arial.ttf", "/Library/Fonts/Arial.ttf", NULL};
    static const char *bold[] = {
        "/system/fonts/Roboto-Bold.ttf", "/system/fonts/NotoSans-Bold.ttf", "/system/fonts/DroidSans-Bold.ttf",
        "/usr/share/fonts/truetype/roboto/unhinted/RobotoTTF/Roboto-Bold.ttf",
        "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf", "/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf",
        "C:\\Windows\\Fonts\\segoeuib.ttf", "C:\\Windows\\Fonts\\arialbd.ttf", "C:\\Windows\\Fonts\\tahomabd.ttf",
        "/System/Library/Fonts/Supplemental/Arial Bold.ttf", "/Library/Fonts/Arial Bold.ttf", NULL};
    const char *env = getenv("PHPN_UI_FONT"), *envb = getenv("PHPN_UI_FONT_BOLD");
    if (!(env && load_font(&fonts[0], env)))
        for (int i = 0; regular[i] && !fonts[0].ok; i++) load_font(&fonts[0], regular[i]);
    if (!fonts[0].ok) phpn_throwf(&cls_Error, "UI: shrift topilmadi (PHPN_UI_FONT ni .ttf faylga yo'naltiring)");
    if (!(envb && load_font(&fonts[1], envb)) && !env)
        for (int i = 0; bold[i] && !fonts[1].ok; i++) load_font(&fonts[1], bold[i]);
    if (!fonts[1].ok) { fonts[1] = fonts[0]; fake_bold = true; }
}

/* glif keshi: (kod nuqtasi, o'lcham*4, qalin) -> bitmap */
typedef struct Glyph { uint32_t cp; int size4; int bold; int w, h, xoff, yoff; unsigned char *bmp; struct Glyph *next; } Glyph;
#define GCACHE 2048
static Glyph *gcache[GCACHE];

static Glyph *glyph(uint32_t cp, double px_size, int bold) {
    int size4 = (int)lround(px_size * 4);
    unsigned h = (cp * 2654435761u ^ (unsigned)size4 * 40503u ^ (unsigned)bold) & (GCACHE - 1);
    for (Glyph *g = gcache[h]; g; g = g->next)
        if (g->cp == cp && g->size4 == size4 && g->bold == bold) return g;
    Font *f = &fonts[bold];
    float sc = stbtt_ScaleForMappingEmToPixels(&f->info, (float)(size4 / 4.0));
    Glyph *g = calloc(1, sizeof *g);
    g->cp = cp;
    g->size4 = size4;
    g->bold = bold;
    g->bmp = stbtt_GetCodepointBitmapSubpixel(&f->info, sc, sc, 0, 0, (int)cp, &g->w, &g->h, &g->xoff, &g->yoff);
    g->next = gcache[h];
    gcache[h] = g;
    return g;
}

static uint32_t utf8_next(const unsigned char *s, size_t n, size_t *i) {
    uint32_t c = s[(*i)++];
    int extra = c >= 0xF0 ? 3 : c >= 0xE0 ? 2 : c >= 0xC0 ? 1 : 0;
    if (extra) c &= (uint32_t)(0x3F >> extra);
    while (extra-- > 0 && *i < n) c = (c << 6) | (s[(*i)++] & 0x3F);
    return c;
}

/* matn kengligi (fizik pikselda) */
static double text_advance(const unsigned char *s, size_t n, double px_size, int bold) {
    Font *f = &fonts[bold];
    float sc = stbtt_ScaleForMappingEmToPixels(&f->info, (float)px_size);
    double w = 0;
    uint32_t prev = 0;
    for (size_t i = 0; i < n;) {
        uint32_t cp = utf8_next(s, n, &i);
        int adv, lsb;
        stbtt_GetCodepointHMetrics(&f->info, (int)cp, &adv, &lsb);
        if (prev) w += sc * stbtt_GetCodepointKernAdvance(&f->info, (int)prev, (int)cp);
        w += sc * adv;
        prev = cp;
    }
    if (bold && fake_bold) w += px_size * 0.04 * (double)n / 4;
    return w;
}

static void draw_text(double x, double y_top, const unsigned char *s, size_t n, double px_size, int bold, uint32_t rgb) {
    Font *f = &fonts[bold];
    float sc = stbtt_ScaleForMappingEmToPixels(&f->info, (float)px_size);
    int asc, desc, gap;
    stbtt_GetFontVMetrics(&f->info, &asc, &desc, &gap);
    double base = y_top + asc * sc;
    double pen = x;
    uint32_t prev = 0;
    for (size_t i = 0; i < n;) {
        uint32_t cp = utf8_next(s, n, &i);
        if (prev) pen += sc * stbtt_GetCodepointKernAdvance(&f->info, (int)prev, (int)cp);
        Glyph *g = glyph(cp, px_size, bold);
        int gx = (int)lround(pen) + g->xoff, gy = (int)lround(base) + g->yoff;
        for (int passes = 0; passes < (bold && fake_bold ? 2 : 1); passes++)
            for (int j = 0; j < g->h; j++)
                for (int k = 0; k < g->w; k++) {
                    unsigned char a = g->bmp[j * g->w + k];
                    if (a) blend(gx + k + passes, gy + j, rgb, a / 255.0);
                }
        int adv, lsb;
        stbtt_GetCodepointHMetrics(&f->info, (int)cp, &adv, &lsb);
        pen += sc * adv;
        if (bold && fake_bold) pen += px_size * 0.01;
        prev = cp;
    }
}

/* ---------- __ui_* builtinlar ---------- */
#define SC(v) (phpn_to_float(v) * ui_scale)
static uint32_t colc(int64_t c) {
    uint32_t al = (uint32_t)((c >> 24) & 0xFF);
    g_alpha = al ? al / 255.0 : 1.0;
    return (uint32_t)(c & 0xFFFFFF);
}
static uint32_t col(Value v) { return colc(ui_color(v)); }

PHPN_BUILTIN(__ui_open) {
    (void)self_; (void)argc;
    Value title = S(argv[0]);
    char t[256];
    snprintf(t, sizeof t, "%.*s", (int)title.len, title.s->data);
    int w = (int)phpn_to_int(argv[1]), h = (int)phpn_to_int(argv[2]);
    ensure_fonts();
    if (!ui_plat_open(t, w, h)) phpn_throwf(&cls_Error, "UI: oyna ochilmadi");
    return phpn_bool(true);
}

/* __ui_opacity(0..1) — keyingi chizishlarning umumiy shaffofligi (animatsiyalar uchun) */
PHPN_BUILTIN(__ui_opacity) {
    (void)self_; (void)argc;
    double o = phpn_to_float(argv[0]);
    g_opacity = o < 0 ? 0 : o > 1 ? 1 : o;
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_clear) {
    (void)self_; (void)argc;
    uint32_t c = 0xFF000000u | col(argv[0]);
    size_t n = (size_t)ui_pw * (size_t)ui_ph;
    for (size_t i = 0; i < n; i++) ui_px[i] = c;
    return PHPN_NULL;
}

/* __ui_rect(x, y, w, h, fill(-1 = yo'q), radius = 0, border = -1, border_width = 1) */
PHPN_BUILTIN(__ui_rect) {
    (void)self_;
    double x = SC(argv[0]), y = SC(argv[1]), w = SC(argv[2]), h = SC(argv[3]);
    double r = argc > 5 ? SC(argv[5]) : 0;
    int64_t fill = ui_color(argv[4]);
    if (fill >= 0) fill_rrect(x, y, w, h, r, colc(fill));
    if (argc > 6 && ui_color(argv[6]) >= 0) {
        double lw = (argc > 7 ? phpn_to_float(argv[7]) : 1.0) * ui_scale;
        stroke_rrect(x, y, w, h, r, lw, col(argv[6]));
    }
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_line) {
    (void)self_;
    draw_line(SC(argv[0]), SC(argv[1]), SC(argv[2]), SC(argv[3]), (argc > 5 ? phpn_to_float(argv[5]) : 1.0) * ui_scale, col(argv[4]));
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_circle) {
    (void)self_; (void)argc;
    fill_circle(SC(argv[0]), SC(argv[1]), SC(argv[2]), col(argv[3]));
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_text) {
    (void)self_;
    Value s = S(argv[2]);
    draw_text(SC(argv[0]), SC(argv[1]), (const unsigned char *)s.s->data, s.len, SC(argv[3]), argc > 5 && phpn_truthy(argv[5]), col(argv[4]));
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_text_width) {
    (void)self_;
    ensure_fonts();
    Value s = S(argv[0]);
    double w = text_advance((const unsigned char *)s.s->data, s.len, SC(argv[1]), argc > 2 && phpn_truthy(argv[2]));
    return phpn_float(w / ui_scale);
}

PHPN_BUILTIN(__ui_present) {
    (void)self_; (void)argc; (void)argv;
    ui_plat_present();
    return PHPN_NULL;
}

bool ui_write_png(const char *path) {
    unsigned char *rgba = malloc((size_t)ui_pw * (size_t)ui_ph * 4);
    if (!rgba) return false;
    for (size_t i = 0, n = (size_t)ui_pw * (size_t)ui_ph; i < n; i++) {
        uint32_t p = ui_px[i];
        rgba[i * 4] = (unsigned char)(p >> 16);
        rgba[i * 4 + 1] = (unsigned char)(p >> 8);
        rgba[i * 4 + 2] = (unsigned char)p;
        rgba[i * 4 + 3] = 255;
    }
    int ok = stbi_write_png(path, ui_pw, ui_ph, 4, rgba, ui_pw * 4);
    free(rgba);
    return ok != 0;
}

PHPN_BUILTIN(__ui_save_png) {
    (void)self_; (void)argc;
    Value p = S(argv[0]);
    char path[4096];
    snprintf(path, sizeof path, "%.*s", (int)p.len, p.s->data);
    return phpn_bool(ui_write_png(path));
}

PHPN_BUILTIN(__ui_size) {
    (void)self_; (void)argc; (void)argv;
    Value r = phpn_arr(2);
    phpn_arr_push(r.a, phpn_int(LW));
    phpn_arr_push(r.a, phpn_int(LH));
    return r;
}

PHPN_BUILTIN(__ui_poll) {
    (void)self_; (void)argc;
    return ui_plat_poll((int)phpn_to_int(argv[0]));
}

PHPN_BUILTIN(__ui_close) {
    (void)self_; (void)argc; (void)argv;
    ui_plat_close();
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_keyboard) {
    (void)self_; (void)argc;
    ui_plat_keyboard(phpn_truthy(argv[0]));
    return PHPN_NULL;
}

/* hodisa massivlari (platforma qismlari uchun) */
Value ui_event(const char *type) {
    Value r = phpn_arr(8);
    phpn_arr_set(r.a, phpn_str_cstr("type"), phpn_str_cstr(type));
    return r;
}
void ui_event_set(Value e, const char *k, Value v) { phpn_arr_set(e.a, phpn_str_cstr(k), v); }
Value ui_pointer_event(const char *type, double px, double py) {
    Value e = ui_event(type);
    ui_event_set(e, "x", phpn_float(px / ui_scale));
    ui_event_set(e, "y", phpn_float(py / ui_scale));
    ui_event_set(e, "button", phpn_int(1));
    return e;
}

/* __ui_clip(x, y, w, h) — keyingi chizishlar shu to'rtburchak ichida (ichma-ich: kesishma) */
PHPN_BUILTIN(__ui_clip) {
    (void)self_; (void)argc;
    if (clip_n < CLIP_MAX) {
        clip_stack[clip_n][0] = clip_x0; clip_stack[clip_n][1] = clip_y0;
        clip_stack[clip_n][2] = clip_x1; clip_stack[clip_n][3] = clip_y1;
        clip_n++;
    }
    int x0 = (int)floor(phpn_to_float(argv[0]) * ui_scale), y0 = (int)floor(phpn_to_float(argv[1]) * ui_scale);
    int x1 = (int)ceil((phpn_to_float(argv[0]) + phpn_to_float(argv[2])) * ui_scale);
    int y1 = (int)ceil((phpn_to_float(argv[1]) + phpn_to_float(argv[3])) * ui_scale);
    if (x0 > clip_x0) clip_x0 = x0;
    if (y0 > clip_y0) clip_y0 = y0;
    if (x1 < clip_x1) clip_x1 = x1;
    if (y1 < clip_y1) clip_y1 = y1;
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_unclip) {
    (void)self_; (void)argc; (void)argv;
    if (clip_n > 0) {
        clip_n--;
        clip_x0 = clip_stack[clip_n][0]; clip_y0 = clip_stack[clip_n][1];
        clip_x1 = clip_stack[clip_n][2]; clip_y1 = clip_stack[clip_n][3];
    } else {
        clip_x0 = clip_y0 = 0; clip_x1 = clip_y1 = 1 << 30;
    }
    return PHPN_NULL;
}

/* __ui_image(id, x, y, w, h, radius=0, alpha=1, cover=false) — bilinear masshtab, yumaloq burchaklar */
PHPN_BUILTIN(__ui_image) {
    g_alpha = 1.0;
    (void)self_;
    UiImage *im = ui_image_get(phpn_to_int(argv[0]));
    if (!im) return phpn_bool(false);
    double s = ui_scale;
    double x = phpn_to_float(argv[1]) * s, y = phpn_to_float(argv[2]) * s;
    double w = phpn_to_float(argv[3]) * s, h = phpn_to_float(argv[4]) * s;
    double r = argc > 5 ? phpn_to_float(argv[5]) * s : 0, alpha = argc > 6 ? phpn_to_float(argv[6]) : 1.0;
    bool cover = argc > 7 && phpn_truthy(argv[7]); /* to'ldirish: ortiqchasi kesiladi (markazdan) */
    if (w <= 0 || h <= 0) return phpn_bool(true);
    int px0 = (int)floor(x), py0 = (int)floor(y), px1 = (int)ceil(x + w), py1 = (int)ceil(y + h);
    if (px0 < clip_x0) px0 = clip_x0;
    if (py0 < clip_y0) py0 = clip_y0;
    if (px1 > clip_x1) px1 = clip_x1;
    if (py1 > clip_y1) py1 = clip_y1;
    if (px0 < 0) px0 = 0;
    if (py0 < 0) py0 = 0;
    if (px1 > ui_pw) px1 = ui_pw;
    if (py1 > ui_ph) py1 = ui_ph;
    double sx = im->w / w, sy = im->h / h, ox = 0, oy = 0;
    if (cover) {
        double k = fmax(w / im->w, h / im->h);
        sx = sy = 1.0 / k;
        ox = (im->w - w / k) / 2;
        oy = (im->h - h / k) / 2;
    }
    for (int py = py0; py < py1; py++) {
        double v = (py + 0.5 - y) * sy + oy - 0.5;
        int y0i = (int)floor(v);
        double fy = v - y0i;
        int ya = y0i < 0 ? 0 : y0i >= im->h ? im->h - 1 : y0i, yb = y0i + 1 >= im->h ? im->h - 1 : y0i + 1 < 0 ? 0 : y0i + 1;
        for (int px = px0; px < px1; px++) {
            double cov = 1.0;
            if (r > 0) cov = clamp01(0.5 - sd_rrect(px + 0.5, py + 0.5, x + w / 2, y + h / 2, w / 2, h / 2, r));
            if (cov <= 0) continue;
            double u = (px + 0.5 - x) * sx + ox - 0.5;
            int x0i = (int)floor(u);
            double fx = u - x0i;
            int xa = x0i < 0 ? 0 : x0i >= im->w ? im->w - 1 : x0i, xb = x0i + 1 >= im->w ? im->w - 1 : x0i + 1 < 0 ? 0 : x0i + 1;
            const unsigned char *p00 = im->rgba + ((size_t)ya * im->w + xa) * 4, *p01 = im->rgba + ((size_t)ya * im->w + xb) * 4;
            const unsigned char *p10 = im->rgba + ((size_t)yb * im->w + xa) * 4, *p11 = im->rgba + ((size_t)yb * im->w + xb) * 4;
            double c[4];
            for (int k = 0; k < 4; k++)
                c[k] = (p00[k] * (1 - fx) + p01[k] * fx) * (1 - fy) + (p10[k] * (1 - fx) + p11[k] * fx) * fy;
            uint32_t rgb = ((uint32_t)lround(c[0]) << 16) | ((uint32_t)lround(c[1]) << 8) | (uint32_t)lround(c[2]);
            blend(px, py, rgb, c[3] / 255.0 * cov * alpha);
        }
    }
    return phpn_bool(true);
}
