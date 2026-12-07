/* phpn UI: software renderer — Phpn\Ui's __ui_* primitives over an in-memory ARGB32 buffer.
 * Works without X11/cairo: Android (ui_android.c), iOS, Win32, Cocoa, the web (ui_web.c) and headless mode
 * (ui_headless.c, for tests and screenshots).
 *
 * Shapes are drawn with signed-distance anti-aliasing; text — stb_truetype (with a glyph cache).
 * All coordinates are in logical pixels; converted to physical pixels with ui_scale (e.g. Android density 2.75).
 *
 * Retained drawing with damage tracking: the __ui_* calls of a frame are recorded into a display list
 * (each operation with its bounding box, already clipped). __ui_present compares it with the previous
 * frame's list and rasterizes only the damaged rectangles: the boxes of operations that appeared,
 * disappeared or changed their order. A frame where nothing changed is neither rasterized nor presented;
 * a spinner repaints only its own square. The damaged rectangles are passed to the platform
 * (ui_damage / ui_damage_n), so a backend can copy only them (the web: putImageData with a dirty rect). */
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
int ui_pw = 0, ui_ph = 0; /* physical size */
double ui_scale = 1.0;
static int LW, LH;        /* logical size */
int ui_damage[UI_DAMAGE_MAX][4]; /* rectangles changed by the last present: x0, y0, x1, y1 (physical, end exclusive) */
int ui_damage_n = 0;
static bool full_damage = true; /* the next frame is rasterized whole (new buffer, expose) */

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
    full_damage = true;
}
void ui_logical_size(int *w, int *h) { *w = LW; *h = LH; }
void ui_invalidate_all(void) { full_damage = true; }

/* clip rectangle while recording (physical pixels): __ui_clip / __ui_unclip — for ScrollView and lists */
#define CLIP_MAX 32
static int clip_x0 = 0, clip_y0 = 0, clip_x1 = 1 << 30, clip_y1 = 1 << 30;
static int clip_stack[CLIP_MAX][4], clip_n = 0;
static double rec_opacity = 1.0; /* __ui_opacity while recording */

/* while rasterizing: the clip (operation box ∩ damaged rectangle, always inside the buffer),
 * the color's alpha channel (0xAARRGGBB, 0 = opaque) and the operation's opacity */
static int rc_x0 = 0, rc_y0 = 0, rc_x1 = 0, rc_y1 = 0;
static double g_alpha = 1.0, g_opacity = 1.0;

/* limit a pixel range to the raster clip; false — nothing left */
static inline bool lim(int *x0, int *y0, int *x1, int *y1) {
    if (*x0 < rc_x0) *x0 = rc_x0;
    if (*y0 < rc_y0) *y0 = rc_y0;
    if (*x1 > rc_x1) *x1 = rc_x1;
    if (*y1 > rc_y1) *y1 = rc_y1;
    return *x0 < *x1 && *y0 < *y1;
}

/* coverage a (0..1) -> blend weight 0..256 (with color alpha and opacity), -1: nothing to draw */
static inline int ialpha(double a) {
    a *= g_alpha * g_opacity;
    if (a <= 0.0) return -1;
    if (a > 1.0) a = 1.0;
    return (int)(a * 256.0);
}

static inline void mix(uint32_t *p, uint32_t rgb, int ia) {
    if (ia >= 256) { *p = 0xFF000000u | rgb; return; }
    uint32_t d = *p;
    int r = (int)((d >> 16) & 255), g = (int)((d >> 8) & 255), b = (int)(d & 255);
    int sr = (int)((rgb >> 16) & 255), sg = (int)((rgb >> 8) & 255), sb = (int)(rgb & 255);
    r += ((sr - r) * ia) >> 8;
    g += ((sg - g) * ia) >> 8;
    b += ((sb - b) * ia) >> 8;
    *p = 0xFF000000u | ((uint32_t)r << 16) | ((uint32_t)g << 8) | (uint32_t)b;
}

/* a run of pixels with one weight (the inside of a shape): a plain fill when opaque */
static void span(uint32_t *p, int n, uint32_t rgb, int ia) {
    if (ia >= 256) {
        uint32_t c = 0xFF000000u | rgb;
        for (int i = 0; i < n; i++) p[i] = c;
        return;
    }
    if (ia <= 0) return;
    int sr = (int)((rgb >> 16) & 255), sg = (int)((rgb >> 8) & 255), sb = (int)(rgb & 255);
    for (int i = 0; i < n; i++) {
        uint32_t d = p[i];
        int r = (int)((d >> 16) & 255), g = (int)((d >> 8) & 255), b = (int)(d & 255);
        r += ((sr - r) * ia) >> 8;
        g += ((sg - g) * ia) >> 8;
        b += ((sb - b) * ia) >> 8;
        p[i] = 0xFF000000u | ((uint32_t)r << 16) | ((uint32_t)g << 8) | (uint32_t)b;
    }
}

static inline void blend(int x, int y, uint32_t rgb, double a) {
    if (x < rc_x0 || y < rc_y0 || x >= rc_x1 || y >= rc_y1) return;
    int ia = ialpha(a);
    if (ia < 0) return;
    mix(&ui_px[(size_t)y * (size_t)ui_pw + (size_t)x], rgb, ia);
}

static inline double clamp01(double v) { return v < 0 ? 0 : v > 1 ? 1 : v; }

/* ---------- signed distance shapes (in physical pixels) ---------- */

/* rounded rectangle: center (cx,cy), half size (hx,hy), radius r */
static double sd_rrect(double px, double py, double cx, double cy, double hx, double hy, double r) {
    double qx = fabs(px - cx) - hx + r, qy = fabs(py - cy) - hy + r;
    double ox = qx > 0 ? qx : 0, oy = qy > 0 ? qy : 0;
    double in = (qx > qy ? qx : qy);
    return sqrt(ox * ox + oy * oy) + (in < 0 ? in : 0) - r;
}

/* Rows of a rounded rectangle, the run in the middle that needs no per-pixel distance:
 *  - away from the corners and the left/right edges (|px - cx| - hx + r <= min(qy, 0)) the distance depends
 *    only on the row: sd = qy - r, exactly what sd_rrect gives there;
 *  - in a row where qy - r <= t, every pixel with |px - cx| - hx + r <= min(0, r + t) has sd <= t
 *    (fill: t = -0.5, full coverage; outline: t = -(half width + 0.5), nothing to draw).
 * row_span gives the pixels with |px + 0.5 - cx| <= L, kept one pixel inside the exact bounds, so rounding never
 * changes a pixel; the pixels outside it (near the left/right edges) get the per-pixel distance. */
static void row_span(double cx, double L, int x0, int x1, int *s0, int *s1) {
    *s0 = *s1 = x1;
    if (L <= 1) return;
    int a = (int)ceil(cx - L - 0.5) + 1, b = (int)floor(cx + L - 0.5);
    if (a < x0) a = x0;
    if (b > x1) b = x1;
    if (a < b) { *s0 = a; *s1 = b; }
}

/* the run of a row and its distance (inner: the deep-inside run, where sd <= t) */
static void rrect_row_span(double cx, double hx, double r, double qy, double t, int x0, int x1, int *s0, int *s1, bool *inner) {
    *inner = qy - r <= t;
    row_span(cx, *inner ? hx - r + fmin(0, r + t) : hx - r + (qy < 0 ? qy : 0), x0, x1, s0, s1);
}

static void fill_rrect(double x, double y, double w, double h, double r, uint32_t rgb) {
    if (w <= 0 || h <= 0) return;
    if (r > w / 2) r = w / 2;
    if (r > h / 2) r = h / 2;
    double cx = x + w / 2, cy = y + h / 2, hx = w / 2, hy = h / 2;
    int x0 = (int)floor(x) - 1, y0 = (int)floor(y) - 1, x1 = (int)ceil(x + w) + 1, y1 = (int)ceil(y + h) + 1;
    if (!lim(&x0, &y0, &x1, &y1)) return;
    for (int j = y0; j < y1; j++) {
        double py = j + 0.5;
        double qy = fabs(py - cy) - hy + r;
        if (qy - r >= 0.5) continue; /* above or below the shape: sd >= qy - r for every pixel of the row */
        int s0, s1;
        bool inner;
        rrect_row_span(cx, hx, r, qy, -0.5, x0, x1, &s0, &s1, &inner);
        uint32_t *row = ui_px + (size_t)j * (size_t)ui_pw;
        for (int i = x0; i < s0; i++) {
            double d = sd_rrect(i + 0.5, py, cx, cy, hx, hy, r);
            if (d < 0.5) { int ia = ialpha(clamp01(0.5 - d)); if (ia >= 0) mix(row + i, rgb, ia); }
        }
        if (s0 < s1) {
            double d = inner ? -0.5 : qy - r; /* inner: sd <= -0.5, full coverage */
            if (d < 0.5) span(row + s0, s1 - s0, rgb, ialpha(clamp01(0.5 - d)));
        }
        for (int i = s1; i < x1; i++) {
            double d = sd_rrect(i + 0.5, py, cx, cy, hx, hy, r);
            if (d < 0.5) { int ia = ialpha(clamp01(0.5 - d)); if (ia >= 0) mix(row + i, rgb, ia); }
        }
    }
}

static void stroke_rrect(double x, double y, double w, double h, double r, double lw, uint32_t rgb) {
    if (r > w / 2) r = w / 2;
    if (r > h / 2) r = h / 2;
    double cx = x + w / 2, cy = y + h / 2, hl = lw / 2, hx = w / 2, hy = h / 2;
    int x0 = (int)floor(x - hl) - 1, y0 = (int)floor(y - hl) - 1, x1 = (int)ceil(x + w + hl) + 1, y1 = (int)ceil(y + h + hl) + 1;
    if (!lim(&x0, &y0, &x1, &y1)) return;
    for (int j = y0; j < y1; j++) {
        double py = j + 0.5;
        double qy = fabs(py - cy) - hy + r;
        if (qy - r - hl >= 0.5) continue; /* above or below the outline */
        int s0, s1;
        bool inner;
        rrect_row_span(cx, hx, r, qy, -(hl + 0.5), x0, x1, &s0, &s1, &inner);
        uint32_t *row = ui_px + (size_t)j * (size_t)ui_pw;
        for (int i = x0; i < s0; i++) {
            double d = fabs(sd_rrect(i + 0.5, py, cx, cy, hx, hy, r)) - hl;
            if (d < 0.5) { int ia = ialpha(clamp01(0.5 - d)); if (ia >= 0) mix(row + i, rgb, ia); }
        }
        if (s0 < s1 && !inner) { /* inner: inside the outline, nothing to draw */
            double d = fabs(qy - r) - hl;
            if (d < 0.5) span(row + s0, s1 - s0, rgb, ialpha(clamp01(0.5 - d)));
        }
        for (int i = s1; i < x1; i++) {
            double d = fabs(sd_rrect(i + 0.5, py, cx, cy, hx, hy, r)) - hl;
            if (d < 0.5) { int ia = ialpha(clamp01(0.5 - d)); if (ia >= 0) mix(row + i, rgb, ia); }
        }
    }
}

/* segment with round caps (capsule) */
static void line_box(double ax, double ay, double bx, double by, double lw, int *x0, int *y0, int *x1, int *y1) {
    double hl = lw / 2;
    if (hl < 0.5) hl = 0.5;
    *x0 = (int)floor(fmin(ax, bx) - hl) - 1, *x1 = (int)ceil(fmax(ax, bx) + hl) + 1;
    *y0 = (int)floor(fmin(ay, by) - hl) - 1, *y1 = (int)ceil(fmax(ay, by) + hl) + 1;
}

static void draw_line(double ax, double ay, double bx, double by, double lw, uint32_t rgb) {
    double hl = lw / 2;
    if (hl < 0.5) hl = 0.5; /* so very thin lines stay visible */
    int x0, y0, x1, y1;
    line_box(ax, ay, bx, by, lw, &x0, &y0, &x1, &y1);
    if (!lim(&x0, &y0, &x1, &y1)) return;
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
    if (!lim(&x0, &y0, &x1, &y1)) return;
    for (int j = y0; j < y1; j++)
        for (int i = x0; i < x1; i++) {
            double dx = i + 0.5 - cx, dy = j + 0.5 - cy;
            double d = sqrt(dx * dx + dy * dy) - r;
            if (d < 0.5) blend(i, j, rgb, clamp01(0.5 - d));
        }
}

/* ---------- fonts (stb_truetype) ---------- */
typedef struct { stbtt_fontinfo info; unsigned char *data; bool ok; } Font;
static Font fonts[2]; /* 0 — regular, 1 — bold */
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
    if (!fonts[0].ok) phpn_throwf(&cls_Error, "UI: font not found (point PHPN_UI_FONT to a .ttf file)");
    if (!(envb && load_font(&fonts[1], envb)) && !env)
        for (int i = 0; bold[i] && !fonts[1].ok; i++) load_font(&fonts[1], bold[i]);
    if (!fonts[1].ok) { fonts[1] = fonts[0]; fake_bold = true; }
}

/* Fallback fonts for scripts the UI font lacks (Hebrew, Arabic, CJK...): a glyph from U+0590 up that the main font
 * does not have is taken from the first fallback that has it (loaded on first need). PHPN_UI_FONT_FALLBACK: a list of
 * .ttf/.ttc files separated by ';' used instead of the system list (reproducible rendering). Code points below U+0590
 * always use the main font. */
#define NFALLBACK 8
static Font fallback[NFALLBACK];
static int nfallback = -1;

static void ensure_fallback(void) {
    if (nfallback >= 0) return;
    nfallback = 0;
    static const char *paths[] = {
        "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
        "/usr/share/fonts/truetype/noto/NotoSansArabic-Regular.ttf", "/usr/share/fonts/truetype/noto/NotoNaskhArabic-Regular.ttf",
        "/usr/share/fonts/truetype/noto/NotoSansHebrew-Regular.ttf", "/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc",
        "/usr/share/fonts/truetype/freefont/FreeSans.ttf",
        "/system/fonts/NotoNaskhArabic-Regular.ttf", "/system/fonts/NotoSansHebrew-Regular.ttf", "/system/fonts/NotoSansCJK-Regular.ttc",
        "C:\\Windows\\Fonts\\segoeui.ttf", "C:\\Windows\\Fonts\\tahoma.ttf", "C:\\Windows\\Fonts\\msyh.ttc",
        "/System/Library/Fonts/SFArabic.ttf", "/System/Library/Fonts/Supplemental/Arial Unicode.ttf",
        "/System/Library/Fonts/ArialHB.ttc", NULL};
    char buf[2048];
    const char *env = getenv("PHPN_UI_FONT_FALLBACK");
    if (env && *env) {
        snprintf(buf, sizeof buf, "%s", env);
        for (char *t = strtok(buf, ";"); t && nfallback < NFALLBACK; t = strtok(NULL, ";"))
            if (load_font(&fallback[nfallback], t)) nfallback++;
        return;
    }
    for (int i = 0; paths[i] && nfallback < NFALLBACK; i++)
        if (load_font(&fallback[nfallback], paths[i])) nfallback++;
}

/* the font that draws code point cp */
static Font *font_for(uint32_t cp, int bold) {
    Font *f = &fonts[bold];
    if (cp < 0x590 || stbtt_FindGlyphIndex(&f->info, (int)cp)) return f;
    ensure_fallback();
    for (int i = 0; i < nfallback; i++)
        if (stbtt_FindGlyphIndex(&fallback[i].info, (int)cp)) return &fallback[i];
    return f;
}

/* glyph cache: (code point, size*4, bold) -> bitmap */
typedef struct Glyph { uint32_t cp; int size4; int bold; int w, h, xoff, yoff; unsigned char *bmp; struct Glyph *next; } Glyph;
#define GCACHE 2048
static Glyph *gcache[GCACHE];

static Glyph *glyph(uint32_t cp, double px_size, int bold) {
    int size4 = (int)lround(px_size * 4);
    unsigned h = (cp * 2654435761u ^ (unsigned)size4 * 40503u ^ (unsigned)bold) & (GCACHE - 1);
    for (Glyph *g = gcache[h]; g; g = g->next)
        if (g->cp == cp && g->size4 == size4 && g->bold == bold) return g;
    Font *f = font_for(cp, bold);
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

/* text width (in physical pixels) */
static double text_advance_raw(const unsigned char *s, size_t n, double px_size, int bold) {
    Font *f = &fonts[bold];
    float sc = stbtt_ScaleForMappingEmToPixels(&f->info, (float)px_size);
    double w = 0;
    uint32_t prev = 0;
    for (size_t i = 0; i < n;) {
        uint32_t cp = utf8_next(s, n, &i);
        int adv, lsb;
        Font *gf = font_for(cp, bold);
        if (gf != f) { /* a fallback font: its own scale, no kerning across fonts */
            stbtt_GetCodepointHMetrics(&gf->info, (int)cp, &adv, &lsb);
            w += stbtt_ScaleForMappingEmToPixels(&gf->info, (float)px_size) * adv;
            prev = 0;
            continue;
        }
        stbtt_GetCodepointHMetrics(&f->info, (int)cp, &adv, &lsb);
        if (prev) w += sc * stbtt_GetCodepointKernAdvance(&f->info, (int)prev, (int)cp);
        w += sc * adv;
        prev = cp;
    }
    if (bold && fake_bold) w += px_size * 0.04 * (double)n / 4;
    return w;
}

/* glyph pixels of a text drawn at (0, 0): the box relative to the pen start and the top (see draw_text) */
static void text_extent_raw(const unsigned char *s, size_t n, double px_size, int bold, int ext[4]) {
    Font *f = &fonts[bold];
    float sc = stbtt_ScaleForMappingEmToPixels(&f->info, (float)px_size);
    int asc, desc, gap;
    stbtt_GetFontVMetrics(&f->info, &asc, &desc, &gap);
    double base = asc * sc, pen = 0;
    uint32_t prev = 0;
    int x0 = 1 << 30, y0 = 1 << 30, x1 = -(1 << 30), y1 = -(1 << 30);
    for (size_t i = 0; i < n;) {
        uint32_t cp = utf8_next(s, n, &i);
        Font *gf = font_for(cp, bold);
        if (gf != f) prev = 0;
        if (prev) pen += sc * stbtt_GetCodepointKernAdvance(&f->info, (int)prev, (int)cp);
        Glyph *g = glyph(cp, px_size, bold);
        if (g->w > 0 && g->h > 0) {
            int gx = (int)lround(pen) + g->xoff, gy = (int)lround(base) + g->yoff;
            if (gx < x0) x0 = gx;
            if (gy < y0) y0 = gy;
            if (gx + g->w + 1 > x1) x1 = gx + g->w + 1; /* + 1: the second pass of fake bold */
            if (gy + g->h > y1) y1 = gy + g->h;
        }
        int adv, lsb;
        stbtt_GetCodepointHMetrics(&gf->info, (int)cp, &adv, &lsb);
        pen += (gf == f ? sc : stbtt_ScaleForMappingEmToPixels(&gf->info, (float)px_size)) * adv;
        if (bold && fake_bold) pen += px_size * 0.01;
        prev = gf == f ? cp : 0;
    }
    ext[0] = x0; ext[1] = y0; ext[2] = x1; ext[3] = y1;
}

/* Cache of text metrics: layout measures the same strings every frame (__ui_text_width), and the display
 * list needs each text's box. Keyed by the exact bytes, size and weight. */
typedef struct { char *s; uint32_t n; int bold; double size, adv; bool has_ext; int ext[4]; } TextInfo;
#define TCACHE 4096 /* power of two; cleared when 3/4 full */
static TextInfo tcache[TCACHE];
static int tcache_n = 0;

static uint64_t hash_bytes(uint64_t h, const void *p, size_t n) {
    const unsigned char *b = p;
    for (size_t i = 0; i < n; i++) { h ^= b[i]; h *= 1099511628211ull; }
    return h;
}

static TextInfo *text_info(const unsigned char *s, size_t n, double px_size, int bold) {
    uint64_t h = hash_bytes(1469598103934665603ull, s, n);
    h = hash_bytes(h, &px_size, sizeof px_size) ^ (uint64_t)bold;
    for (unsigned i = (unsigned)(h ^ (h >> 29)) & (TCACHE - 1);; i = (i + 1) & (TCACHE - 1)) {
        TextInfo *t = &tcache[i];
        if (!t->s) {
            if (tcache_n >= TCACHE * 3 / 4) { /* full: start over */
                for (int k = 0; k < TCACHE; k++) free(tcache[k].s);
                memset(tcache, 0, sizeof tcache);
                tcache_n = 0;
                return text_info(s, n, px_size, bold);
            }
            t->s = malloc(n + 1);
            memcpy(t->s, s, n);
            t->n = (uint32_t)n;
            t->bold = bold;
            t->size = px_size;
            t->adv = text_advance_raw(s, n, px_size, bold);
            t->has_ext = false;
            tcache_n++;
            return t;
        }
        if (t->n == n && t->bold == bold && t->size == px_size && memcmp(t->s, s, n) == 0) return t;
    }
}

static double text_advance(const unsigned char *s, size_t n, double px_size, int bold) {
    return text_info(s, n, px_size, bold)->adv;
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
        Font *gf = font_for(cp, bold);
        if (gf != f) prev = 0;
        if (prev) pen += sc * stbtt_GetCodepointKernAdvance(&f->info, (int)prev, (int)cp);
        Glyph *g = glyph(cp, px_size, bold);
        int gx = (int)lround(pen) + g->xoff, gy = (int)lround(base) + g->yoff;
        if (gx + g->w + 1 > rc_x0 && gx < rc_x1 && gy + g->h > rc_y0 && gy < rc_y1)
            for (int passes = 0; passes < (bold && fake_bold ? 2 : 1); passes++)
                for (int j = 0; j < g->h; j++)
                    for (int k = 0; k < g->w; k++) {
                        unsigned char a = g->bmp[j * g->w + k];
                        if (a) blend(gx + k + passes, gy + j, rgb, a / 255.0);
                    }
        int adv, lsb;
        stbtt_GetCodepointHMetrics(&gf->info, (int)cp, &adv, &lsb);
        pen += (gf == f ? sc : stbtt_ScaleForMappingEmToPixels(&gf->info, (float)px_size)) * adv;
        if (bold && fake_bold) pen += px_size * 0.01;
        prev = gf == f ? cp : 0;
    }
}

/* __ui_image raster: bilinear scaling (8.8 fixed point), rounded corners. The source columns and weights are
 * computed once per column; inside a rounded image only the pixels near the left/right edges need the distance
 * (as in fill_rrect). */
static void draw_image(UiImage *im, double x, double y, double w, double h, double r, double alpha, bool cover) {
    if (w <= 0 || h <= 0) return;
    int px0 = (int)floor(x), py0 = (int)floor(y), px1 = (int)ceil(x + w), py1 = (int)ceil(y + h);
    if (!lim(&px0, &py0, &px1, &py1)) return;
    double sx = im->w / w, sy = im->h / h, ox = 0, oy = 0;
    if (cover) {
        double k = fmax(w / im->w, h / im->h);
        sx = sy = 1.0 / k;
        ox = (im->w - w / k) / 2;
        oy = (im->h - h / k) / 2;
    }
    int n = px1 - px0;
    static int *cols = NULL;
    static uint32_t *wxs = NULL;
    static int ccap = 0;
    if (n > ccap) {
        ccap = n;
        cols = realloc(cols, (size_t)ccap * 2 * sizeof *cols);
        wxs = realloc(wxs, (size_t)ccap * sizeof *wxs);
    }
    for (int px = px0; px < px1; px++) {
        double u = (px + 0.5 - x) * sx + ox - 0.5;
        int x0i = (int)floor(u);
        wxs[px - px0] = (uint32_t)lround((u - x0i) * 256);
        cols[(px - px0) * 2] = x0i < 0 ? 0 : x0i >= im->w ? im->w - 1 : x0i;
        cols[(px - px0) * 2 + 1] = x0i + 1 >= im->w ? im->w - 1 : x0i + 1 < 0 ? 0 : x0i + 1;
    }
    double cx = x + w / 2, cy = y + h / 2, hx = w / 2, hy = h / 2;
    for (int py = py0; py < py1; py++) {
        double v = (py + 0.5 - y) * sy + oy - 0.5;
        int y0i = (int)floor(v);
        uint32_t wy = (uint32_t)lround((v - y0i) * 256);
        int ya = y0i < 0 ? 0 : y0i >= im->h ? im->h - 1 : y0i, yb = y0i + 1 >= im->h ? im->h - 1 : y0i + 1 < 0 ? 0 : y0i + 1;
        const unsigned char *rowa = im->rgba + (size_t)ya * im->w * 4, *rowb = im->rgba + (size_t)yb * im->w * 4;
        int s0 = px1, s1 = px1;
        double span_cov = 1.0;
        if (r > 0) {
            double qy = fabs(py + 0.5 - cy) - hy + r;
            bool inner;
            rrect_row_span(cx, hx, r, qy, -0.5, px0, px1, &s0, &s1, &inner);
            span_cov = inner ? 1.0 : clamp01(0.5 - (qy - r));
        } else {
            s0 = px0;
        }
        uint32_t *out = ui_px + (size_t)py * (size_t)ui_pw;
        for (int px = px0; px < px1; px++) {
            double cov = 1.0;
            if (r > 0) cov = px >= s0 && px < s1 ? span_cov : clamp01(0.5 - sd_rrect(px + 0.5, py + 0.5, cx, cy, hx, hy, r));
            if (cov <= 0) continue;
            int xa = cols[(px - px0) * 2], xb = cols[(px - px0) * 2 + 1];
            uint32_t wx = wxs[px - px0];
            const unsigned char *p00 = rowa + (size_t)xa * 4, *p01 = rowa + (size_t)xb * 4;
            const unsigned char *p10 = rowb + (size_t)xa * 4, *p11 = rowb + (size_t)xb * 4;
            uint32_t c[4];
            for (int k = 0; k < 4; k++) { /* 8.8 fixed point: top and bottom rows across, then down */
                uint32_t t = p00[k] * (256 - wx) + p01[k] * wx, b = p10[k] * (256 - wx) + p11[k] * wx;
                c[k] = (t * (256 - wy) + b * wy + 32768) >> 16;
            }
            uint32_t rgb = (c[0] << 16) | (c[1] << 8) | c[2];
            int ia = c[3] == 255 && cov == 1.0 && alpha == 1.0 ? ialpha(1.0) : ialpha(c[3] / 255.0 * cov * alpha);
            if (ia >= 0) mix(out + px, rgb, ia);
        }
    }
}

/* ---------- display list and damage tracking ---------- */
enum { OP_CLEAR = 1, OP_FILL, OP_STROKE, OP_LINE, OP_CIRCLE, OP_TEXT, OP_IMAGE };

/* everything that decides an operation's pixels; two operations with equal keys draw the same.
 * bb: the box it may touch (shape ∩ clip ∩ buffer) — the clip itself is not needed beyond that. */
typedef struct {
    int32_t kind, flag; /* flag: bold (text), cover (image) */
    int32_t bb[4];
    double opacity;
    int64_t color, img;
    double f[7];
    uint32_t slen, pad;
} OpKey;
typedef struct { OpKey k; uint64_t h; uint32_t soff; int32_t next, used; } Op;
typedef struct { Op *ops; int n, cap; char *str; size_t sn, scap; } DList;
static DList lists[2];
static int cur_list = 0;

static Op *rec(int kind, int x0, int y0, int x1, int y1) {
    int c0 = clip_x0 > 0 ? clip_x0 : 0, c1 = clip_y0 > 0 ? clip_y0 : 0;
    int c2 = clip_x1 < ui_pw ? clip_x1 : ui_pw, c3 = clip_y1 < ui_ph ? clip_y1 : ui_ph;
    if (x0 < c0) x0 = c0;
    if (y0 < c1) y0 = c1;
    if (x1 > c2) x1 = c2;
    if (y1 > c3) y1 = c3;
    if (x0 >= x1 || y0 >= y1) return NULL; /* clipped away or off-screen: nothing to draw */
    DList *l = &lists[cur_list];
    if (l->n == l->cap) {
        l->cap = l->cap ? l->cap * 2 : 1024;
        l->ops = realloc(l->ops, (size_t)l->cap * sizeof *l->ops);
    }
    Op *o = &l->ops[l->n++];
    memset(o, 0, sizeof *o);
    o->k.kind = kind;
    o->k.bb[0] = x0; o->k.bb[1] = y0; o->k.bb[2] = x1; o->k.bb[3] = y1;
    o->k.opacity = rec_opacity;
    return o;
}

static void rec_str(Op *o, const char *s, size_t n) {
    DList *l = &lists[cur_list];
    if (l->sn + n > l->scap) {
        while (l->sn + n > l->scap) l->scap = l->scap ? l->scap * 2 : 16384;
        l->str = realloc(l->str, l->scap);
    }
    memcpy(l->str + l->sn, s, n);
    o->soff = (uint32_t)l->sn;
    o->k.slen = (uint32_t)n;
    l->sn += n;
}

static void rec_done(Op *o) {
    uint64_t h = hash_bytes(1469598103934665603ull, &o->k, sizeof o->k);
    if (o->k.slen) h = hash_bytes(h, lists[cur_list].str + o->soff, o->k.slen);
    o->h = h;
}

static bool op_eq(const DList *a, const Op *x, const DList *b, const Op *y) {
    return x->h == y->h && memcmp(&x->k, &y->k, sizeof x->k) == 0 &&
           (x->k.slen == 0 || memcmp(a->str + x->soff, b->str + y->soff, x->k.slen) == 0);
}

static void raster_op(const DList *l, const Op *o, const int *d) {
    rc_x0 = o->k.bb[0] > d[0] ? o->k.bb[0] : d[0];
    rc_y0 = o->k.bb[1] > d[1] ? o->k.bb[1] : d[1];
    rc_x1 = o->k.bb[2] < d[2] ? o->k.bb[2] : d[2];
    rc_y1 = o->k.bb[3] < d[3] ? o->k.bb[3] : d[3];
    if (rc_x0 >= rc_x1 || rc_y0 >= rc_y1) return;
    g_opacity = o->k.opacity;
    uint32_t al = (uint32_t)((o->k.color >> 24) & 0xFF);
    g_alpha = al ? al / 255.0 : 1.0;
    uint32_t rgb = (uint32_t)(o->k.color & 0xFFFFFF);
    const double *f = o->k.f;
    switch (o->k.kind) {
    case OP_CLEAR: {
        uint32_t c = 0xFF000000u | rgb;
        for (int j = rc_y0; j < rc_y1; j++) {
            uint32_t *p = ui_px + (size_t)j * (size_t)ui_pw;
            for (int i = rc_x0; i < rc_x1; i++) p[i] = c;
        }
        break;
    }
    case OP_FILL: fill_rrect(f[0], f[1], f[2], f[3], f[4], rgb); break;
    case OP_STROKE: stroke_rrect(f[0], f[1], f[2], f[3], f[4], f[5], rgb); break;
    case OP_LINE: draw_line(f[0], f[1], f[2], f[3], f[4], rgb); break;
    case OP_CIRCLE: fill_circle(f[0], f[1], f[2], rgb); break;
    case OP_TEXT: draw_text(f[0], f[1], (const unsigned char *)l->str + o->soff, o->k.slen, f[2], o->k.flag, rgb); break;
    case OP_IMAGE: {
        UiImage *im = ui_image_get(o->k.img);
        g_alpha = 1.0;
        if (im) draw_image(im, f[0], f[1], f[2], f[3], f[4], f[5], o->k.flag != 0);
        break;
    }
    }
}

/* damaged rectangles: overlapping ones are merged, so no pixel is drawn twice */
static int64_t rect_area(const int *r) { return (int64_t)(r[2] - r[0]) * (r[3] - r[1]); }
static void rect_union(int *a, const int *b) {
    if (b[0] < a[0]) a[0] = b[0];
    if (b[1] < a[1]) a[1] = b[1];
    if (b[2] > a[2]) a[2] = b[2];
    if (b[3] > a[3]) a[3] = b[3];
}
static bool rect_touch(const int *a, const int *b) { return a[0] <= b[2] && b[0] <= a[2] && a[1] <= b[3] && b[1] <= a[3]; }

static void damage_add(const int *r) {
    int u[4] = {r[0], r[1], r[2], r[3]};
    for (;;) { /* absorb every rectangle it touches (the union may touch more) */
        bool merged = false;
        for (int i = 0; i < ui_damage_n; i++)
            if (rect_touch(u, ui_damage[i])) {
                rect_union(u, ui_damage[i]);
                ui_damage[i][0] = ui_damage[ui_damage_n - 1][0]; ui_damage[i][1] = ui_damage[ui_damage_n - 1][1];
                ui_damage[i][2] = ui_damage[ui_damage_n - 1][2]; ui_damage[i][3] = ui_damage[ui_damage_n - 1][3];
                ui_damage_n--;
                i--;
                merged = true;
            }
        if (merged) continue;
        if (ui_damage_n < UI_DAMAGE_MAX) break;
        /* no room: merge with the rectangle that grows the least */
        int best = 0;
        int64_t bestg = -1;
        for (int i = 0; i < ui_damage_n; i++) {
            int t[4] = {u[0], u[1], u[2], u[3]};
            rect_union(t, ui_damage[i]);
            int64_t g = rect_area(t) - rect_area(ui_damage[i]) - rect_area(u);
            if (bestg < 0 || g < bestg) { bestg = g; best = i; }
        }
        rect_union(u, ui_damage[best]);
        ui_damage[best][0] = ui_damage[ui_damage_n - 1][0]; ui_damage[best][1] = ui_damage[ui_damage_n - 1][1];
        ui_damage[best][2] = ui_damage[ui_damage_n - 1][2]; ui_damage[best][3] = ui_damage[ui_damage_n - 1][3];
        ui_damage_n--;
    }
    memcpy(ui_damage[ui_damage_n++], u, sizeof u);
}

/* compare the new list with the old one: which boxes changed */
static void diff(const DList *o, DList *n) {
    static int32_t *heads = NULL;
    static int hcap = 0;
    int hs = 64;
    while (hs < o->n * 2) hs *= 2;
    if (hs > hcap) { free(heads); heads = malloc((size_t)hs * sizeof *heads); hcap = hs; }
    for (int i = 0; i < hs; i++) heads[i] = -1;
    for (int i = o->n - 1; i >= 0; i--) { /* chains in ascending order */
        Op *p = &o->ops[i];
        unsigned b = (unsigned)(p->h ^ (p->h >> 32)) & (unsigned)(hs - 1);
        p->next = heads[b];
        p->used = 0;
        heads[b] = i;
    }
    /* match each new operation with an unused equal old one, in order; an operation whose match is out of
     * order is damaged too (so any two operations that swapped places get at least one box redrawn) */
    int last = -1;
    for (int j = 0; j < n->n; j++) {
        Op *q = &n->ops[j];
        unsigned b = (unsigned)(q->h ^ (q->h >> 32)) & (unsigned)(hs - 1);
        int any = -1, ord = -1;
        for (int i = heads[b]; i >= 0; i = o->ops[i].next) {
            Op *p = &o->ops[i];
            if (p->used || !op_eq(o, p, n, q)) continue;
            if (any < 0) any = i;
            if (i > last) { ord = i; break; }
        }
        if (ord >= 0) {
            o->ops[ord].used = 1;
            last = ord;
        } else {
            if (any >= 0) o->ops[any].used = 1;
            damage_add(q->k.bb);
        }
    }
    for (int i = 0; i < o->n; i++)
        if (!o->ops[i].used) damage_add(o->ops[i].k.bb);
}

/* end of a frame: rasterize what changed, then show it (present: false — only rasterize, e.g. for a PNG) */
static void flush(bool present) {
    DList *n = &lists[cur_list], *o = &lists[cur_list ^ 1];
    if (n->n == 0) return;
    /* rectangles drawn by a flush that was not presented (a PNG taken mid-frame) go out with this one */
    static int unshown[UI_DAMAGE_MAX][4];
    static int unshown_n = 0;
    ui_damage_n = 0;
    for (int i = 0; i < unshown_n; i++) damage_add(unshown[i]);
    unshown_n = 0;
    /* partial redraw needs a frame that starts by clearing the whole buffer (App::render does) */
    bool cleared = n->ops[0].k.kind == OP_CLEAR && n->ops[0].k.bb[0] == 0 && n->ops[0].k.bb[1] == 0 &&
                   n->ops[0].k.bb[2] == ui_pw && n->ops[0].k.bb[3] == ui_ph;
    if (full_damage || !cleared || o->n == 0 || getenv("PHPN_UI_FULL_REDRAW")) {
        int all[4] = {0, 0, ui_pw, ui_ph};
        damage_add(all);
        full_damage = !cleared; /* without a clear the old pixels show through: keep drawing everything */
    } else {
        diff(o, n);
        int64_t a = 0;
        for (int i = 0; i < ui_damage_n; i++) a += rect_area(ui_damage[i]);
        if (a * 10 > (int64_t)ui_pw * ui_ph * 7) { /* most of the screen: one rectangle */
            ui_damage_n = 0;
            int all[4] = {0, 0, ui_pw, ui_ph};
            damage_add(all);
        }
    }
    for (int r = 0; r < ui_damage_n; r++) {
        const int *d = ui_damage[r];
        for (int i = 0; i < n->n; i++) {
            const int *bb = n->ops[i].k.bb;
            if (bb[0] < d[2] && d[0] < bb[2] && bb[1] < d[3] && d[1] < bb[3]) raster_op(n, &n->ops[i], d);
        }
    }
    g_opacity = 1.0;
    g_alpha = 1.0;
    cur_list ^= 1;
    lists[cur_list].n = 0;
    lists[cur_list].sn = 0;
    if (!present) {
        memcpy(unshown, ui_damage, sizeof ui_damage);
        unshown_n = ui_damage_n;
    } else if (ui_damage_n > 0) {
        ui_plat_present();
    }
}

/* ---------- __ui_* builtins ---------- */
#define SC(v) (phpn_to_float(v) * ui_scale)

PHPN_BUILTIN(__ui_open) {
    (void)self_; (void)argc;
    Value title = S(argv[0]);
    char t[256];
    snprintf(t, sizeof t, "%.*s", (int)title.len, title.s->data);
    int w = (int)phpn_to_int(argv[1]), h = (int)phpn_to_int(argv[2]);
    ensure_fonts();
    if (!ui_plat_open(t, w, h)) phpn_throwf(&cls_Error, "UI: failed to open window");
    return phpn_bool(true);
}

/* __ui_opacity(0..1) — overall opacity of subsequent drawing (for animations) */
PHPN_BUILTIN(__ui_opacity) {
    (void)self_; (void)argc;
    double o = phpn_to_float(argv[0]);
    rec_opacity = o < 0 ? 0 : o > 1 ? 1 : o;
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_clear) {
    (void)self_; (void)argc;
    /* the clear ignores the clip and the opacity */
    int c0 = clip_x0, c1 = clip_y0, c2 = clip_x1, c3 = clip_y1;
    clip_x0 = clip_y0 = 0;
    clip_x1 = clip_y1 = 1 << 30;
    Op *o = rec(OP_CLEAR, 0, 0, ui_pw, ui_ph);
    clip_x0 = c0; clip_y0 = c1; clip_x1 = c2; clip_y1 = c3;
    if (o) {
        o->k.opacity = 1.0;
        o->k.color = ui_color(argv[0]) & 0xFFFFFF;
        rec_done(o);
    }
    return PHPN_NULL;
}

/* __ui_rect(x, y, w, h, fill(-1 = none), radius = 0, border = -1, border_width = 1) */
PHPN_BUILTIN(__ui_rect) {
    (void)self_;
    double x = SC(argv[0]), y = SC(argv[1]), w = SC(argv[2]), h = SC(argv[3]);
    double r = argc > 5 ? SC(argv[5]) : 0;
    int64_t fill = ui_color(argv[4]);
    if (fill >= 0 && w > 0 && h > 0) {
        Op *o = rec(OP_FILL, (int)floor(x) - 1, (int)floor(y) - 1, (int)ceil(x + w) + 1, (int)ceil(y + h) + 1);
        if (o) {
            o->k.color = fill;
            o->k.f[0] = x; o->k.f[1] = y; o->k.f[2] = w; o->k.f[3] = h; o->k.f[4] = r;
            rec_done(o);
        }
    }
    int64_t border = argc > 6 ? ui_color(argv[6]) : -1;
    if (border >= 0) {
        double lw = (argc > 7 ? phpn_to_float(argv[7]) : 1.0) * ui_scale, hl = lw / 2;
        Op *o = rec(OP_STROKE, (int)floor(x - hl) - 1, (int)floor(y - hl) - 1, (int)ceil(x + w + hl) + 1, (int)ceil(y + h + hl) + 1);
        if (o) {
            o->k.color = border;
            o->k.f[0] = x; o->k.f[1] = y; o->k.f[2] = w; o->k.f[3] = h; o->k.f[4] = r; o->k.f[5] = lw;
            rec_done(o);
        }
    }
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_line) {
    (void)self_;
    double ax = SC(argv[0]), ay = SC(argv[1]), bx = SC(argv[2]), by = SC(argv[3]);
    double lw = (argc > 5 ? phpn_to_float(argv[5]) : 1.0) * ui_scale;
    int x0, y0, x1, y1;
    line_box(ax, ay, bx, by, lw, &x0, &y0, &x1, &y1);
    Op *o = rec(OP_LINE, x0, y0, x1, y1);
    if (o) {
        o->k.color = ui_color(argv[4]);
        o->k.f[0] = ax; o->k.f[1] = ay; o->k.f[2] = bx; o->k.f[3] = by; o->k.f[4] = lw;
        rec_done(o);
    }
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_circle) {
    (void)self_; (void)argc;
    double cx = SC(argv[0]), cy = SC(argv[1]), r = SC(argv[2]);
    Op *o = rec(OP_CIRCLE, (int)floor(cx - r) - 1, (int)floor(cy - r) - 1, (int)ceil(cx + r) + 1, (int)ceil(cy + r) + 1);
    if (o) {
        o->k.color = ui_color(argv[3]);
        o->k.f[0] = cx; o->k.f[1] = cy; o->k.f[2] = r;
        rec_done(o);
    }
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_text) {
    (void)self_;
    Value s = S(argv[2]);
    double x = SC(argv[0]), y = SC(argv[1]), size = SC(argv[3]);
    int bold = argc > 5 && phpn_truthy(argv[5]);
    if (s.len == 0) return PHPN_NULL;
    TextInfo *t = text_info((const unsigned char *)s.s->data, s.len, size, bold);
    if (!t->has_ext) { text_extent_raw((const unsigned char *)s.s->data, s.len, size, bold, t->ext); t->has_ext = true; }
    if (t->ext[0] >= t->ext[2]) return PHPN_NULL; /* only spaces */
    /* glyphs land at lround(pen) / lround(base): up to a pixel from the box measured at (0, 0) */
    Op *o = rec(OP_TEXT, (int)floor(x) + t->ext[0] - 2, (int)floor(y) + t->ext[1] - 2, (int)ceil(x) + t->ext[2] + 2, (int)ceil(y) + t->ext[3] + 2);
    if (o) {
        o->k.color = ui_color(argv[4]);
        o->k.flag = bold;
        o->k.f[0] = x; o->k.f[1] = y; o->k.f[2] = size;
        rec_str(o, s.s->data, s.len);
        rec_done(o);
    }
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
    flush(true);
    return PHPN_NULL;
}

bool ui_write_png(const char *path) {
    flush(false); /* drawn but not presented yet */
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
    Value e = ui_pview_next_event(); /* platform views (web view loaded, message, video ended) come first */
    if (e.t != T_NULL) return e;
    e = ui_plat_poll((int)phpn_to_int(argv[0]));
    if (e.t == T_ARRAY) {
        /* the window lost its contents (Android resume, uncovered X window) or got a new size: draw it all */
        Value *t = phpn_arr_lookup(e.a, phpn_str_cstr("type"));
        if (t && t->t == T_STRING && t->len == 6 && (!memcmp(t->s->data, "expose", 6) || !memcmp(t->s->data, "resize", 6)))
            full_damage = true;
    }
    return e;
}

PHPN_BUILTIN(__ui_close) {
    (void)self_; (void)argc; (void)argv;
    flush(false);
    ui_pview_close_all();
    ui_plat_close();
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_keyboard) {
    (void)self_; (void)argc;
    ui_plat_keyboard(phpn_truthy(argv[0]));
    return PHPN_NULL;
}

/* event arrays (for the platform parts) */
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

/* __ui_clip(x, y, w, h) — subsequent drawing stays inside this rectangle (nested: intersection) */
PHPN_BUILTIN(__ui_clip) {
    (void)self_; (void)argc;
    if (clip_n < CLIP_MAX) {
        clip_stack[clip_n][0] = clip_x0; clip_stack[clip_n][1] = clip_y0;
        clip_stack[clip_n][2] = clip_x1; clip_stack[clip_n][3] = clip_y1;
        clip_n++;
    }
    ui_pview_clip_push(phpn_to_float(argv[0]), phpn_to_float(argv[1]), phpn_to_float(argv[2]), phpn_to_float(argv[3]));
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
    ui_pview_clip_pop();
    if (clip_n > 0) {
        clip_n--;
        clip_x0 = clip_stack[clip_n][0]; clip_y0 = clip_stack[clip_n][1];
        clip_x1 = clip_stack[clip_n][2]; clip_y1 = clip_stack[clip_n][3];
    } else {
        clip_x0 = clip_y0 = 0; clip_x1 = clip_y1 = 1 << 30;
    }
    return PHPN_NULL;
}

/* __ui_image(id, x, y, w, h, radius=0, alpha=1, cover=false) — bilinear scaling, rounded corners */
PHPN_BUILTIN(__ui_image) {
    (void)self_;
    int64_t id = phpn_to_int(argv[0]);
    UiImage *im = ui_image_get(id);
    if (!im) return phpn_bool(false);
    double s = ui_scale;
    double x = phpn_to_float(argv[1]) * s, y = phpn_to_float(argv[2]) * s;
    double w = phpn_to_float(argv[3]) * s, h = phpn_to_float(argv[4]) * s;
    double r = argc > 5 ? phpn_to_float(argv[5]) * s : 0, alpha = argc > 6 ? phpn_to_float(argv[6]) : 1.0;
    bool cover = argc > 7 && phpn_truthy(argv[7]); /* fill: the excess is cropped (from the center) */
    if (w <= 0 || h <= 0) return phpn_bool(true);
    Op *o = rec(OP_IMAGE, (int)floor(x), (int)floor(y), (int)ceil(x + w), (int)ceil(y + h));
    if (o) {
        o->k.img = id;
        o->k.flag = cover;
        o->k.f[0] = x; o->k.f[1] = y; o->k.f[2] = w; o->k.f[3] = h; o->k.f[4] = r; o->k.f[5] = alpha;
        rec_done(o);
    }
    return phpn_bool(true);
}
