/* phpn UI: image loading (stb_image: PNG, JPEG, BMP, GIF first frame). Shared by all backends.
 * Images are kept in a table; drawing is backend-specific (ui_soft.c, ui_x11.c — __ui_image). */
#include "phpn.h"
#include "ui_image.h"

#include <stdlib.h>
#include <string.h>
#include <sys/time.h>

#define STB_IMAGE_IMPLEMENTATION
#define STB_IMAGE_STATIC
#define STBI_NO_HDR
#define STBI_NO_LINEAR
#include "third_party/stb_image.h"

static UiImage *imgs;
static int n_imgs, cap_imgs;

UiImage *ui_image_get(int64_t id) {
    if (id < 1 || id > n_imgs || !imgs[id - 1].rgba) return NULL;
    return &imgs[id - 1];
}

static Value result(int id) {
    UiImage *im = &imgs[id - 1];
    Value r = phpn_arr(3);
    phpn_arr_push(r.a, phpn_int(id));
    phpn_arr_push(r.a, phpn_int(im->w));
    phpn_arr_push(r.a, phpn_int(im->h));
    return r;
}

static Value add(unsigned char *rgba, int w, int h) {
    if (n_imgs == cap_imgs) {
        cap_imgs = cap_imgs ? cap_imgs * 2 : 16;
        imgs = realloc(imgs, (size_t)cap_imgs * sizeof *imgs);
    }
    imgs[n_imgs] = (UiImage){rgba, w, h, NULL};
    n_imgs++;
    return result(n_imgs);
}

/* __ui_image_load(path) -> [id, width, height] | false */
PHPN_BUILTIN(__ui_image_load) {
    (void)self_; (void)argc;
    Value p = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    char path[4096];
    snprintf(path, sizeof path, "%.*s", (int)p.len, p.s->data);
    int w, h, ch;
    unsigned char *d = stbi_load(path, &w, &h, &ch, 4);
    if (!d) return phpn_bool(false);
    return add(d, w, h);
}

/* __ui_image_from(bytes) -> [id, width, height] | false — PNG/JPEG in memory (e.g. from an HTTP response) */
PHPN_BUILTIN(__ui_image_from) {
    (void)self_; (void)argc;
    Value p = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    int w, h, ch;
    unsigned char *d = stbi_load_from_memory((const unsigned char *)p.s->data, (int)p.len, &w, &h, &ch, 4);
    if (!d) return phpn_bool(false);
    return add(d, w, h);
}

/* ---------- theme palette: token (-100 - i) -> color ---------- */
#define PALETTE_MAX 64
static int64_t palette[PALETTE_MAX];
static int n_palette;

int64_t ui_color(Value v) {
    int64_t c = phpn_to_int(v);
    if (c <= -100) {
        int64_t i = -100 - c;
        return i < n_palette ? palette[i] : 0xFF00FF;
    }
    return c;
}

/* __ui_palette([color, ...]) — the current theme (light/dark) */
PHPN_BUILTIN(__ui_palette) {
    (void)self_; (void)argc;
    Value a = phpn_deref(argv[0]);
    if (a.t != T_ARRAY) return PHPN_NULL;
    n_palette = 0;
    PIter it;
    phpn_iter_begin(&it, a, NULL);
    Value k, v;
    while (phpn_iter_next(&it, &k, &v) && n_palette < PALETTE_MAX) palette[n_palette++] = phpn_to_int(v);
    phpn_iter_end(&it);
    return PHPN_NULL;
}

bool ui_clock_virtual = false;
double ui_clock = 0;

/* __ui_now() — seconds, like microtime(true); the virtual clock in headless test runs */
PHPN_BUILTIN(__ui_now) {
    (void)self_; (void)argc; (void)argv;
    if (ui_clock_virtual) return phpn_float(ui_clock);
    struct timeval tv;
    gettimeofday(&tv, NULL);
    return phpn_float((double)tv.tv_sec + tv.tv_usec / 1e6);
}
