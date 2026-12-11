/* phpn module gd: the pixel work behind the GD-compatible image functions of lib/gd.php (docs/language/image.md).
 *
 * An image is a GdImage object whose property __d is a string this file owns: a 32-byte header (GdHdr) followed by
 * width * height pixels in GD's truecolor format (alpha << 24 | red << 16 | green << 8 | blue, alpha 0 = opaque,
 * 127 = transparent). The string is created here, stored only in that property (GdImage cannot be cloned) and changed
 * in place, so the pixels are ordinary garbage-collected memory: an image nobody references is freed with its object.
 *
 * Decoding: stb_image (JPEG baseline and progressive, PNG, GIF first frame, BMP, TGA). Encoding: stb_image_write
 * (JPEG, PNG, BMP) and a GIF writer below (median-cut palette, LZW). Resampling follows GD's gdImageCopyResampled
 * (area averaging weighted by alpha), alpha blending GD's gdAlphaBlend, so results match PHP's GD closely. */
#include "phpn.h"

#include <math.h>

/* the resampling must not fuse multiply-adds (arm64 compilers do by default): results would drift from GD's */
#if defined(__clang__)
#pragma STDC FP_CONTRACT OFF
#elif defined(__GNUC__)
#pragma GCC optimize("fp-contract=off")
#endif
#include <stdlib.h>
#include <string.h>

#define STB_IMAGE_IMPLEMENTATION
#define STB_IMAGE_STATIC
#define STBI_NO_HDR
#define STBI_NO_LINEAR
#define STBI_NO_PSD
#define STBI_NO_PIC
#define STBI_NO_PNM
#define STBI_NO_STDIO
#include "third_party/stb_image.h"

#define STB_IMAGE_WRITE_IMPLEMENTATION
#define STB_IMAGE_WRITE_STATIC
#define STBI_WRITE_NO_STDIO
#include "third_party/stb_image_write.h"

#define GD_MAGIC 0x47644931u /* "GdI1" */
enum { F_BLEND = 1, F_SAVEALPHA = 2, F_INTERLACE = 4 };

typedef struct {
    uint32_t magic, w, h, flags;
    int32_t transparent;
    uint32_t pad[3];
} GdHdr;

typedef struct { GdHdr *h; uint32_t *px; } Img;

#define A_(c) (((c) >> 24) & 0x7F)
#define R_(c) (((c) >> 16) & 0xFF)
#define G_(c) (((c) >> 8) & 0xFF)
#define B_(c) ((c) & 0xFF)
#define TC(a, r, g, b) ((uint32_t)(a) << 24 | (uint32_t)(r) << 16 | (uint32_t)(g) << 8 | (uint32_t)(b))

/* a new image string; *out receives its header and pixels (black, opaque, alpha blending on, as GD's truecolor) */
static Value img_new(uint32_t w, uint32_t h, Img *out) {
    uint64_t n = (uint64_t)w * h;
    if (w == 0 || h == 0 || n > (UINT32_MAX - sizeof(GdHdr)) / 4) phpn_throwf(&cls_Error, "Image of %ux%u pixels is too large", w, h);
    char *d;
    Value v = phpn_str_alloc(sizeof(GdHdr) + (size_t)n * 4, &d);
    memset(d, 0, sizeof(GdHdr) + (size_t)n * 4);
    GdHdr *hd = (GdHdr *)d;
    hd->magic = GD_MAGIC; hd->w = w; hd->h = h; hd->flags = F_BLEND; hd->transparent = -1;
    if (out) { out->h = hd; out->px = (uint32_t *)(d + sizeof(GdHdr)); }
    return v;
}

static Img img_of(Value obj) {
    obj = phpn_deref(obj);
    if (obj.t != T_OBJECT || strcmp(obj.o->cls->name, "GdImage") != 0) phpn_throwf(&cls_TypeError, "GdImage expected");
    Value *slot = phpn_prop_w(obj, "__d", 3, NULL, obj.o->cls);
    if (slot->t != T_STRING || slot->len < sizeof(GdHdr)) phpn_throwf(&cls_Error, "The image has been destroyed");
    Img im;
    im.h = (GdHdr *)slot->s->data;
    im.px = (uint32_t *)(slot->s->data + sizeof(GdHdr));
    if (im.h->magic != GD_MAGIC || (uint64_t)im.h->w * im.h->h * 4 + sizeof(GdHdr) != slot->len) phpn_throwf(&cls_Error, "Invalid image");
    return im;
}

static inline bool inside(const Img *im, int64_t x, int64_t y) { return x >= 0 && y >= 0 && x < im->h->w && y < im->h->h; }

/* GD's gdAlphaBlend: src drawn over dst */
static uint32_t alpha_blend(uint32_t dst, uint32_t src) {
    int sa = A_(src);
    if (sa == 0) return src;
    int da = A_(dst);
    if (sa == 127) return dst;
    if (da == 127) return src;
    int sw = 127 - sa, dw = (127 - da) * sa / 127, tw = sw + dw;
    int a = sa * da / 127;
    int r = (R_(src) * sw + R_(dst) * dw) / tw, g = (G_(src) * sw + G_(dst) * dw) / tw, b = (B_(src) * sw + B_(dst) * dw) / tw;
    return TC(a, r, g, b);
}

static inline void set_px(Img *im, int64_t x, int64_t y, uint32_t c) {
    if (!inside(im, x, y)) return;
    uint32_t *p = &im->px[(size_t)y * im->h->w + (size_t)x];
    *p = (im->h->flags & F_BLEND) ? alpha_blend(*p, c) : c;
}

static inline uint32_t get_px(const Img *im, int64_t x, int64_t y) {
    return inside(im, x, y) ? im->px[(size_t)y * im->h->w + (size_t)x] : 0;
}

/* ---------- decoding ---------- */

/* __gd_decode(string $data): string|false — the image (header + pixels) of an encoded JPEG, PNG, GIF, BMP or TGA */
PHPN_BUILTIN(__gd_decode) {
    (void)self_; (void)argc;
    Value d = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    if (d.len == 0 || d.len > INT32_MAX) return phpn_bool(false);
    int w, h, ch;
    unsigned char *rgba = stbi_load_from_memory((const unsigned char *)d.s->data, (int)d.len, &w, &h, &ch, 4);
    if (!rgba) return phpn_bool(false);
    Img im;
    Value v = img_new((uint32_t)w, (uint32_t)h, &im);
    size_t n = (size_t)w * h;
    for (size_t i = 0; i < n; i++) {
        const unsigned char *p = rgba + i * 4;
        im.px[i] = TC(127 - (p[3] >> 1), p[0], p[1], p[2]);
    }
    stbi_image_free(rgba);
    return v;
}

/* ---------- encoding ---------- */

typedef struct { char *d; size_t n, cap; } Buf;

static void buf_put(Buf *b, const void *p, size_t n) {
    if (b->n + n > b->cap) {
        size_t c = b->cap ? b->cap * 2 : 4096;
        while (c < b->n + n) c *= 2;
        b->d = (char *)realloc(b->d, c);
        b->cap = c;
    }
    memcpy(b->d + b->n, p, n);
    b->n += n;
}
static void buf_byte(Buf *b, int c) { unsigned char x = (unsigned char)c; buf_put(b, &x, 1); }
static void stb_sink(void *ctx, void *data, int size) { buf_put((Buf *)ctx, data, (size_t)size); }

/* GIF: palette by median cut (exact when there are at most 256 colors), then LZW */
typedef struct { int lo, hi; } Box; /* range in the color list */

static uint32_t *g_cols;
static int g_axis;
static int cmp_axis(const void *a, const void *b) {
    uint32_t x = *(const uint32_t *)a, y = *(const uint32_t *)b;
    int sh = 16 - 8 * g_axis;
    return (int)((x >> sh) & 0xFF) - (int)((y >> sh) & 0xFF);
}

static int build_palette(const uint32_t *px, size_t n, uint32_t trans_rgb, bool has_trans, uint32_t *pal, int maxcol, bool *quantized) {
    /* distinct colors (RGB) with counts, through a hash table */
    size_t cap = 1024;
    while (cap < n * 2 && cap < (1u << 22)) cap <<= 1;
    uint32_t *keys = (uint32_t *)malloc(cap * sizeof(uint32_t));
    uint32_t *cnt = (uint32_t *)calloc(cap, sizeof(uint32_t));
    memset(keys, 0xFF, cap * sizeof(uint32_t));
    size_t distinct = 0;
    for (size_t i = 0; i < n; i++) {
        uint32_t c = px[i] & 0xFFFFFF;
        if (has_trans && c == trans_rgb) continue;
        size_t hsh = (c * 2654435761u) & (cap - 1);
        while (keys[hsh] != 0xFFFFFFFFu && keys[hsh] != c) hsh = (hsh + 1) & (cap - 1);
        if (keys[hsh] == 0xFFFFFFFFu) {
            keys[hsh] = c;
            if (++distinct * 2 > cap) { /* the table is full enough: give up exactness, sample the rest */
                break;
            }
        }
        cnt[hsh]++;
    }
    uint32_t *cols = (uint32_t *)malloc((distinct + 1) * sizeof(uint32_t));
    size_t k = 0;
    for (size_t i = 0; i < cap; i++) if (keys[i] != 0xFFFFFFFFu) cols[k++] = keys[i];
    int npal = 0;
    *quantized = k > (size_t)maxcol;
    if (k <= (size_t)maxcol) {
        for (size_t i = 0; i < k; i++) pal[npal++] = cols[i];
    } else {
        /* median cut: split the box with the widest channel range until maxcol boxes */
        Box boxes[256];
        int nb = 1;
        boxes[0].lo = 0; boxes[0].hi = (int)k;
        g_cols = cols;
        while (nb < maxcol) {
            int best = -1, bestr = -1, besta = 0;
            for (int i = 0; i < nb; i++) {
                if (boxes[i].hi - boxes[i].lo < 2) continue;
                int mn[3] = {255, 255, 255}, mx[3] = {0, 0, 0};
                for (int j = boxes[i].lo; j < boxes[i].hi; j++)
                    for (int a = 0; a < 3; a++) {
                        int v = (int)(cols[j] >> (16 - 8 * a)) & 0xFF;
                        if (v < mn[a]) mn[a] = v;
                        if (v > mx[a]) mx[a] = v;
                    }
                for (int a = 0; a < 3; a++)
                    if (mx[a] - mn[a] > bestr) { bestr = mx[a] - mn[a]; best = i; besta = a; }
            }
            if (best < 0 || bestr <= 0) break;
            g_axis = besta;
            qsort(cols + boxes[best].lo, (size_t)(boxes[best].hi - boxes[best].lo), sizeof(uint32_t), cmp_axis);
            int mid = (boxes[best].lo + boxes[best].hi) / 2;
            boxes[nb].lo = mid; boxes[nb].hi = boxes[best].hi;
            boxes[best].hi = mid;
            nb++;
        }
        for (int i = 0; i < nb; i++) {
            uint64_t s[3] = {0, 0, 0};
            int m = boxes[i].hi - boxes[i].lo;
            for (int j = boxes[i].lo; j < boxes[i].hi; j++)
                for (int a = 0; a < 3; a++) s[a] += (cols[j] >> (16 - 8 * a)) & 0xFF;
            pal[npal++] = (uint32_t)((s[0] / m) << 16 | (s[1] / m) << 8 | (s[2] / m));
        }
    }
    free(keys); free(cnt); free(cols);
    return npal;
}

static void gif_encode(const Img *im, Buf *out) {
    uint32_t w = im->h->w, h = im->h->h;
    size_t n = (size_t)w * h;
    bool has_trans = im->h->transparent >= 0;
    uint32_t trans_rgb = has_trans ? (uint32_t)im->h->transparent & 0xFFFFFF : 0;
    uint32_t pal[256];
    bool quantized = false;
    int npal = build_palette(im->px, n, trans_rgb, has_trans, pal, has_trans ? 255 : 256, &quantized);
    int tindex = -1;
    if (has_trans) { tindex = npal; pal[npal++] = trans_rgb; }
    if (npal == 0) pal[npal++] = 0;
    int bits = 1;
    while ((1 << bits) < npal) bits++;
    /* map: a 15-bit cache of the nearest palette entry */
    int16_t *cache = (int16_t *)malloc(32768 * sizeof(int16_t));
    memset(cache, 0xFF, 32768 * sizeof(int16_t));
    unsigned char *idx = (unsigned char *)malloc(n ? n : 1);
    for (size_t i = 0; i < n; i++) {
        uint32_t c = im->px[i] & 0xFFFFFF;
        if (has_trans && c == trans_rgb) { idx[i] = (unsigned char)tindex; continue; }
        int best = -1;
        { /* nearest palette entry, cached per 15-bit color */
            int key = (int)((R_(c) >> 3) << 10 | (G_(c) >> 3) << 5 | (B_(c) >> 3));
            int ci = cache[key];
            if (ci >= 0 && (quantized || pal[ci] == c)) best = ci;
            else {
                int bd = INT32_MAX;
                for (int j = 0; j < npal; j++) {
                    if (j == tindex) continue;
                    int dr = (int)R_(pal[j]) - (int)R_(c), dg = (int)G_(pal[j]) - (int)G_(c), db = (int)B_(pal[j]) - (int)B_(c);
                    int d = dr * dr * 3 + dg * dg * 4 + db * db * 2;
                    if (d < bd) { bd = d; best = j; if (d == 0) break; }
                }
                cache[key] = (int16_t)best;
            }
        }
        idx[i] = (unsigned char)best;
    }
    free(cache);
    /* header, logical screen, global color table */
    buf_put(out, tindex >= 0 ? "GIF89a" : "GIF87a", 6); /* 89a only for the transparency extension, as GD */
    buf_byte(out, w & 0xFF); buf_byte(out, w >> 8); buf_byte(out, h & 0xFF); buf_byte(out, h >> 8);
    buf_byte(out, 0x80 | (bits - 1)); buf_byte(out, 0); buf_byte(out, 0);
    for (int j = 0; j < (1 << bits); j++) {
        uint32_t c = j < npal ? pal[j] : 0;
        buf_byte(out, (int)R_(c)); buf_byte(out, (int)G_(c)); buf_byte(out, (int)B_(c));
    }
    if (tindex >= 0) { /* graphic control extension */
        unsigned char gce[8] = {0x21, 0xF9, 4, 1, 0, 0, (unsigned char)tindex, 0};
        buf_put(out, gce, 8);
    }
    buf_byte(out, 0x2C);
    unsigned char desc[9] = {0, 0, 0, 0, (unsigned char)(w & 0xFF), (unsigned char)(w >> 8), (unsigned char)(h & 0xFF), (unsigned char)(h >> 8), 0};
    buf_put(out, desc, 9);
    /* LZW */
    int mcs = bits < 2 ? 2 : bits;
    buf_byte(out, mcs);
    int clear = 1 << mcs, eoi = clear + 1, next = eoi + 1, csize = mcs + 1;
    /* (prefix code << 8 | byte) -> code, open addressing */
#define HSIZE 16384
    int32_t *hkey = (int32_t *)malloc(HSIZE * sizeof(int32_t));
    int16_t *hval = (int16_t *)malloc(HSIZE * sizeof(int16_t));
    memset(hkey, 0xFF, HSIZE * sizeof(int32_t));
    unsigned char blk[256];
    int blen = 0;
    uint32_t acc = 0;
    int nbits = 0;
#define EMIT(code) do { acc |= (uint32_t)(code) << nbits; nbits += csize; \
        while (nbits >= 8) { blk[1 + blen++] = (unsigned char)(acc & 0xFF); acc >>= 8; nbits -= 8; \
            if (blen == 255) { blk[0] = 255; buf_put(out, blk, 256); blen = 0; } } } while (0)
    EMIT(clear);
    int prefix = n ? idx[0] : 0;
    for (size_t i = 1; i < n; i++) {
        int c = idx[i];
        int32_t key = prefix << 8 | c;
        uint32_t hp = ((uint32_t)key * 2654435761u) >> 18;
        while (hkey[hp] >= 0 && hkey[hp] != key) hp = (hp + 1) & (HSIZE - 1);
        if (hkey[hp] == key) { prefix = hval[hp]; continue; }
        EMIT(prefix);
        if (next < 4096) {
            hkey[hp] = key;
            hval[hp] = (int16_t)next++;
            if (next > (1 << csize) && csize < 12) csize++;
        } else {
            EMIT(clear);
            memset(hkey, 0xFF, HSIZE * sizeof(int32_t));
            next = eoi + 1;
            csize = mcs + 1;
        }
        prefix = c;
    }
    if (n) EMIT(prefix);
    EMIT(eoi);
    if (nbits > 0) { blk[1 + blen++] = (unsigned char)(acc & 0xFF); if (blen == 255) { blk[0] = 255; buf_put(out, blk, 256); blen = 0; } }
    if (blen) { blk[0] = (unsigned char)blen; buf_put(out, blk, (size_t)blen + 1); }
#undef EMIT
    buf_byte(out, 0);
    buf_byte(out, 0x3B);
    free(hkey);
    free(hval);
#undef HSIZE
    free(idx);
}

/* __gd_encode(GdImage $im, int $type, int $quality): string|false — IMAGETYPE_GIF 1, JPEG 2, PNG 3, BMP 6 */
PHPN_BUILTIN(__gd_encode) {
    (void)self_; (void)argc;
    Img im = img_of(argv[0]);
    int type = (int)phpn_to_int(argv[1]);
    int q = (int)phpn_to_int(argv[2]);
    uint32_t w = im.h->w, h = im.h->h;
    size_t n = (size_t)w * h;
    Buf out = {NULL, 0, 0};
    int ok = 0;
    if (type == 1) {
        gif_encode(&im, &out);
        ok = 1;
    } else {
        bool alpha = type == 3 && (im.h->flags & F_SAVEALPHA);
        int comp = alpha ? 4 : 3;
        unsigned char *raw = (unsigned char *)malloc(n * (size_t)comp);
        for (size_t i = 0; i < n; i++) {
            uint32_t c = im.px[i];
            unsigned char *p = raw + i * (size_t)comp;
            p[0] = (unsigned char)R_(c); p[1] = (unsigned char)G_(c); p[2] = (unsigned char)B_(c);
            if (alpha) { int a = (int)A_(c); p[3] = (unsigned char)(255 - ((a << 1) + (a >> 6))); }
        }
        if (type == 2) ok = stbi_write_jpg_to_func(stb_sink, &out, (int)w, (int)h, 3, raw, q < 0 ? 75 : q < 1 ? 1 : q > 100 ? 100 : q);
        else if (type == 3) {
            stbi_write_png_compression_level = q < 0 ? 8 : q < 1 ? 1 : q > 9 ? 9 : q;
            ok = stbi_write_png_to_func(stb_sink, &out, (int)w, (int)h, comp, raw, (int)w * comp);
        } else if (type == 6) ok = stbi_write_bmp_to_func(stb_sink, &out, (int)w, (int)h, 3, raw);
        free(raw);
    }
    if (!ok) { free(out.d); return phpn_bool(false); }
    Value r = phpn_str(out.d ? out.d : "", out.n);
    free(out.d);
    return r;
}

/* __gd_new(int $w, int $h): string */
PHPN_BUILTIN(__gd_new) {
    (void)self_; (void)argc;
    return img_new((uint32_t)phpn_to_int(argv[0]), (uint32_t)phpn_to_int(argv[1]), NULL);
}

/* ---------- operations ---------- */

/* GD's gdImageCopyResampled, with libgd's single-precision arithmetic (results match PHP's GD bit for bit) */
static void copy_resampled(Img *dst, const Img *src, int dstX, int dstY, int srcX, int srcY, int dstW, int dstH, int srcW, int srcH) {
    for (int y = dstY; y < dstY + dstH; y++) {
        if (y < 0 || (uint32_t)y >= dst->h->h) continue;
        float sy1 = (float)(((double)y - dstY) * srcH / dstH);
        float sy2 = (float)(((double)(y + 1) - dstY) * srcH / dstH);
        for (int x = dstX; x < dstX + dstW; x++) {
            if (x < 0 || (uint32_t)x >= dst->h->w) continue;
            float sx1 = (float)(((double)x - dstX) * srcW / dstW);
            float sx2 = (float)(((double)(x + 1) - dstX) * srcW / dstW);
            float spixels = 0, red = 0, green = 0, blue = 0, alpha = 0, alpha_sum = 0, contrib_sum = 0;
            float sy = sy1;
            do {
                float yportion;
                if ((long)sy == (long)sy1) {
                    yportion = 1.0f - (sy - (long)sy);
                    if (yportion > sy2 - sy1) yportion = sy2 - sy1;
                    sy = (float)(long)sy;
                } else if (sy == floorf(sy2)) {
                    yportion = sy2 - (long)sy2;
                } else {
                    yportion = 1.0f;
                }
                float sx = sx1;
                do {
                    float xportion;
                    if (floorf(sx) == (long)sx1) {
                        xportion = 1.0f - (sx - (long)sx);
                        if (xportion > sx2 - sx1) xportion = sx2 - sx1;
                        sx = (float)(long)sx;
                    } else if (sx == floorf(sx2)) {
                        xportion = sx2 - (long)sx2;
                    } else {
                        xportion = 1.0f;
                    }
                    float pc = xportion * yportion;
                    uint32_t p = get_px(src, (int64_t)sx + srcX, (int64_t)sy + srcY);
                    float af = (127 - (int)A_(p)) * pc;
                    red += R_(p) * af; green += G_(p) * af; blue += B_(p) * af;
                    alpha += A_(p) * pc;
                    alpha_sum += af;
                    contrib_sum += pc;
                    spixels += xportion * yportion;
                    sx += 1.0f;
                } while (sx < sx2);
                sy += 1.0f;
            } while (sy < sy2);
            if (spixels != 0.0f) { red /= spixels; green /= spixels; blue /= spixels; alpha /= spixels; }
            if (alpha_sum != 0.0f) {
                if (contrib_sum != 0.0f) alpha_sum /= contrib_sum;
                red /= alpha_sum; green /= alpha_sum; blue /= alpha_sum;
            }
            /* rounded to the closest channel value, as libgd */
            red = red >= 255.5 ? 255 : red + 0.5;
            green = green >= 255.5 ? 255 : green + 0.5;
            blue = blue >= 255.5 ? 255 : blue + 0.5;
            alpha = alpha >= 127.5 ? 127 : alpha + 0.5;
            set_px(dst, x, y, TC((int)alpha, (int)red, (int)green, (int)blue));
        }
    }
}

/* bilinear sample at (fx, fy) in pixel-center coordinates; out of the image: bg */
static uint32_t bilinear(const Img *s, double fx, double fy, uint32_t bg, bool clamp) {
    double x0f = floor(fx), y0f = floor(fy);
    double dx = fx - x0f, dy = fy - y0f;
    int64_t x0 = (int64_t)x0f, y0 = (int64_t)y0f;
    double acc[4] = {0, 0, 0, 0};
    double wts[4] = {(1 - dx) * (1 - dy), dx * (1 - dy), (1 - dx) * dy, dx * dy};
    int64_t xs[4] = {x0, x0 + 1, x0, x0 + 1}, ys[4] = {y0, y0, y0 + 1, y0 + 1};
    for (int i = 0; i < 4; i++) {
        int64_t x = xs[i], y = ys[i];
        uint32_t c;
        if (clamp) {
            if (x < 0) x = 0;
            if (y < 0) y = 0;
            if (x >= s->h->w) x = s->h->w - 1;
            if (y >= s->h->h) y = s->h->h - 1;
            c = s->px[(size_t)y * s->h->w + (size_t)x];
        } else {
            c = inside(s, x, y) ? s->px[(size_t)y * s->h->w + (size_t)x] : bg;
        }
        acc[0] += wts[i] * A_(c); acc[1] += wts[i] * R_(c); acc[2] += wts[i] * G_(c); acc[3] += wts[i] * B_(c);
    }
    return TC((int)(acc[0] + 0.5), (int)(acc[1] + 0.5), (int)(acc[2] + 0.5), (int)(acc[3] + 0.5));
}

/* flood fill (4-connected) of the area of (x, y)'s color, without alpha blending (as gdImageFill) */
static void flood(Img *im, int x, int y, uint32_t c) {
    uint32_t w = im->h->w, h = im->h->h;
    uint32_t old = im->px[(size_t)y * w + x];
    if (old == c) return;
    size_t cap = 1024, top = 0;
    int32_t *st = (int32_t *)malloc(cap * 2 * sizeof(int32_t));
    st[top * 2] = x; st[top * 2 + 1] = y; top++;
    while (top) {
        top--;
        int px = st[top * 2], py = st[top * 2 + 1];
        uint32_t *row = im->px + (size_t)py * w;
        if (row[px] != old) continue;
        int l = px, r = px;
        while (l > 0 && row[l - 1] == old) l--;
        while ((uint32_t)r + 1 < w && row[r + 1] == old) r++;
        for (int i = l; i <= r; i++) row[i] = c;
        for (int dy = -1; dy <= 1; dy += 2) {
            int ny = py + dy;
            if (ny < 0 || (uint32_t)ny >= h) continue;
            uint32_t *nr = im->px + (size_t)ny * w;
            bool in = false;
            for (int i = l; i <= r; i++) {
                if (nr[i] == old) {
                    if (!in) {
                        if (top == cap) { cap *= 2; st = (int32_t *)realloc(st, cap * 2 * sizeof(int32_t)); }
                        st[top * 2] = i; st[top * 2 + 1] = ny; top++;
                        in = true;
                    }
                } else in = false;
            }
        }
    }
    free(st);
}

static inline int clampi(double v, int lo, int hi) { return v < lo ? lo : v > hi ? hi : (int)v; }

enum {
    OP_INFO = 0, OP_FLAGS, OP_TRANSPARENT, OP_GET, OP_SET, OP_FILLRECT, OP_FILL, OP_LINE, OP_COPY, OP_RESAMPLED,
    OP_RESIZED, OP_FLIP, OP_ROTATE, OP_CROP, OP_SCALE, OP_FILTER
};

/* __gd(int $op, GdImage $im, ...): the operations on images (lib/gd.php checks the arguments) */
PHPN_BUILTIN(__gd) {
    (void)self_;
    int op = (int)phpn_to_int(argv[0]);
    Img im = img_of(argv[1]);
#define I(k) (argc > (k) ? phpn_to_int(argv[k]) : 0)
    switch (op) {
    case OP_INFO: {
        Value r = phpn_arr(4);
        phpn_arr_push(r.a, phpn_int(im.h->w));
        phpn_arr_push(r.a, phpn_int(im.h->h));
        phpn_arr_push(r.a, phpn_int(im.h->flags));
        phpn_arr_push(r.a, phpn_int(im.h->transparent));
        return r;
    }
    case OP_FLAGS: { /* (mask, on) */
        uint32_t m = (uint32_t)I(2);
        if (I(3)) im.h->flags |= m; else im.h->flags &= ~m;
        return phpn_bool(true);
    }
    case OP_TRANSPARENT:
        im.h->transparent = (int32_t)I(2);
        return phpn_int(im.h->transparent);
    case OP_GET:
        if (!inside(&im, I(2), I(3))) return phpn_null();
        return phpn_int(im.px[(size_t)I(3) * im.h->w + (size_t)I(2)]);
    case OP_SET:
        set_px(&im, I(2), I(3), (uint32_t)I(4));
        return phpn_bool(true);
    case OP_FILLRECT: {
        int64_t x1 = I(2), y1 = I(3), x2 = I(4), y2 = I(5);
        uint32_t c = (uint32_t)I(6);
        if (x1 > x2) { int64_t t = x1; x1 = x2; x2 = t; }
        if (y1 > y2) { int64_t t = y1; y1 = y2; y2 = t; }
        if (x1 < 0) x1 = 0;
        if (y1 < 0) y1 = 0;
        if (x2 >= im.h->w) x2 = (int64_t)im.h->w - 1;
        if (y2 >= im.h->h) y2 = (int64_t)im.h->h - 1;
        for (int64_t y = y1; y <= y2; y++)
            for (int64_t x = x1; x <= x2; x++) set_px(&im, x, y, c);
        return phpn_bool(true);
    }
    case OP_FILL:
        if (inside(&im, I(2), I(3))) flood(&im, (int)I(2), (int)I(3), (uint32_t)I(4));
        return phpn_bool(true);
    case OP_LINE: { /* Bresenham */
        int64_t x0 = I(2), y0 = I(3), x1 = I(4), y1 = I(5);
        uint32_t c = (uint32_t)I(6);
        int64_t dx = llabs(x1 - x0), sx = x0 < x1 ? 1 : -1, dy = -llabs(y1 - y0), sy = y0 < y1 ? 1 : -1, err = dx + dy;
        for (int64_t guard = 0; guard < 1 << 24; guard++) {
            set_px(&im, x0, y0, c);
            if (x0 == x1 && y0 == y1) break;
            int64_t e2 = 2 * err;
            if (e2 >= dy) { err += dy; x0 += sx; }
            if (e2 <= dx) { err += dx; y0 += sy; }
        }
        return phpn_bool(true);
    }
    case OP_COPY: { /* (src, dx, dy, sx, sy, w, h) */
        Img s = img_of(argv[2]);
        int64_t dx = I(3), dy = I(4), sx = I(5), sy = I(6), w = I(7), h = I(8);
        if (s.px == im.px) { /* the same image: copy through a temporary */
            size_t bytes = (size_t)s.h->w * s.h->h * 4;
            uint32_t *tmp = (uint32_t *)malloc(bytes);
            memcpy(tmp, s.px, bytes);
            s.px = tmp;
            for (int64_t y = 0; y < h; y++)
                for (int64_t x = 0; x < w; x++) {
                    uint32_t c = get_px(&s, sx + x, sy + y);
                    if ((int32_t)c != s.h->transparent) set_px(&im, dx + x, dy + y, c);
                }
            free(tmp);
            return phpn_bool(true);
        }
        for (int64_t y = 0; y < h; y++)
            for (int64_t x = 0; x < w; x++) {
                if (!inside(&im, dx + x, dy + y)) continue;
                uint32_t c = get_px(&s, sx + x, sy + y);
                if ((int32_t)c != s.h->transparent) set_px(&im, dx + x, dy + y, c);
            }
        return phpn_bool(true);
    }
    case OP_RESAMPLED: { /* (src, dx, dy, sx, sy, dw, dh, sw, sh) */
        Img s = img_of(argv[2]);
        int dw = (int)I(7), dh = (int)I(8), sw = (int)I(9), sh = (int)I(10);
        if (dw == 0 || dh == 0) return phpn_bool(true);
        if (s.px == im.px) {
            size_t bytes = (size_t)s.h->w * s.h->h * 4;
            uint32_t *tmp = (uint32_t *)malloc(bytes);
            memcpy(tmp, s.px, bytes);
            s.px = tmp;
            copy_resampled(&im, &s, (int)I(3), (int)I(4), (int)I(5), (int)I(6), dw, dh, sw, sh);
            free(tmp);
        } else {
            copy_resampled(&im, &s, (int)I(3), (int)I(4), (int)I(5), (int)I(6), dw, dh, sw, sh);
        }
        return phpn_bool(true);
    }
    case OP_RESIZED: { /* nearest neighbour, as gdImageCopyResized */
        Img s = img_of(argv[2]);
        int64_t dx = I(3), dy = I(4), sx = I(5), sy = I(6), dw = I(7), dh = I(8), sw = I(9), sh = I(10);
        if (dw <= 0 || dh <= 0) return phpn_bool(true);
        for (int64_t y = 0; y < dh; y++)
            for (int64_t x = 0; x < dw; x++) {
                /* as gdImageCopyResized: the last source pixel that starts before the end of this one */
                uint32_t c = get_px(&s, sx + ((x + 1) * sw + dw - 1) / dw - 1, sy + ((y + 1) * sh + dh - 1) / dh - 1);
                if ((int32_t)c != s.h->transparent) set_px(&im, dx + x, dy + y, c);
            }
        return phpn_bool(true);
    }
    case OP_FLIP: { /* 1 horizontal, 2 vertical, 3 both */
        int mode = (int)I(2);
        uint32_t w = im.h->w, h = im.h->h;
        if (mode & 1)
            for (uint32_t y = 0; y < h; y++) {
                uint32_t *row = im.px + (size_t)y * w;
                for (uint32_t x = 0; x < w / 2; x++) { uint32_t t = row[x]; row[x] = row[w - 1 - x]; row[w - 1 - x] = t; }
            }
        if (mode & 2)
            for (uint32_t y = 0; y < h / 2; y++) {
                uint32_t *a = im.px + (size_t)y * w, *b = im.px + (size_t)(h - 1 - y) * w;
                for (uint32_t x = 0; x < w; x++) { uint32_t t = a[x]; a[x] = b[x]; b[x] = t; }
            }
        return phpn_bool(true);
    }
    case OP_ROTATE: { /* (angle, bg): counter-clockwise, as imagerotate() */
        double ang = phpn_to_float(argv[2]);
        uint32_t bg = (uint32_t)I(3);
        uint32_t w = im.h->w, h = im.h->h;
        double a = fmod(ang, 360.0);
        if (a < 0) a += 360.0;
        Img d;
        Value r;
        if (a == 0 || a == 90 || a == 180 || a == 270) {
            bool swap = a == 90 || a == 270;
            r = img_new(swap ? h : w, swap ? w : h, &d);
            d.h->transparent = im.h->transparent;
            uint32_t dw = d.h->w;
            for (uint32_t y = 0; y < h; y++)
                for (uint32_t x = 0; x < w; x++) {
                    uint32_t c = im.px[(size_t)y * w + x], nx, ny;
                    if (a == 0) { nx = x; ny = y; }
                    else if (a == 90) { nx = y; ny = w - 1 - x; }
                    else if (a == 180) { nx = w - 1 - x; ny = h - 1 - y; }
                    else { nx = h - 1 - y; ny = x; }
                    d.px[(size_t)ny * dw + nx] = c;
                }
            return r;
        }
        /* any angle: the bounding box as GD computes it, then bilinear sampling of the inverse rotation */
        double rad = ang * M_PI / 180.0, cs = cos(rad), sn = sin(rad);
        double ex[4][2] = {{0, 0}, {(double)w, 0}, {(double)w, (double)h}, {0, (double)h}};
        double mnx = 1e18, mny = 1e18, mxx = -1e18, mxy = -1e18;
        for (int i = 0; i < 4; i++) {
            double px = ex[i][0] * cs - ex[i][1] * sn, py = ex[i][0] * sn + ex[i][1] * cs;
            if (px < mnx) mnx = px;
            if (px > mxx) mxx = px;
            if (py < mny) mny = py;
            if (py > mxy) mxy = py;
        }
        uint32_t nw = (uint32_t)ceil(mxx - floor(mnx)), nh = (uint32_t)ceil(mxy - floor(mny));
        if (nw < 1) nw = 1;
        if (nh < 1) nh = 1;
        r = img_new(nw, nh, &d);
        d.h->transparent = im.h->transparent;
        /* the image turns counter-clockwise on screen (y down): dst = R(-angle) * src about the centers */
        double cx = w / 2.0, cy = h / 2.0, ncx = nw / 2.0, ncy = nh / 2.0;
        for (uint32_t y = 0; y < nh; y++)
            for (uint32_t x = 0; x < nw; x++) {
                double ox = x + 0.5 - ncx, oy = y + 0.5 - ncy;
                double sx = ox * cs - oy * sn + cx - 0.5, sy = ox * sn + oy * cs + cy - 0.5;
                uint32_t c;
                if (sx < -1 || sy < -1 || sx > w || sy > h) c = bg;
                else c = bilinear(&im, sx, sy, bg, false);
                d.px[(size_t)y * nw + x] = c;
            }
        return r;
    }
    case OP_CROP: { /* (x, y, w, h): uncovered pixels stay black, as GD */
        int64_t cx = I(2), cy = I(3), cw = I(4), ch = I(5);
        Img d;
        Value r = img_new((uint32_t)cw, (uint32_t)ch, &d);
        d.h->flags = F_BLEND | F_SAVEALPHA | (im.h->flags & 8); /* as gdImageCrop */
        d.h->transparent = im.h->transparent;
        for (int64_t y = 0; y < ch; y++)
            for (int64_t x = 0; x < cw; x++)
                if (inside(&im, cx + x, cy + y)) d.px[(size_t)y * (size_t)cw + (size_t)x] = im.px[(size_t)(cy + y) * im.h->w + (size_t)(cx + x)];
        return r;
    }
    case OP_SCALE: { /* (w, h, mode): area averaging when shrinking, bilinear when enlarging; mode 16 (nearest) */
        uint32_t nw = (uint32_t)I(2), nh = (uint32_t)I(3);
        int mode = (int)I(4);
        Img d;
        Value r = img_new(nw, nh, &d);
        d.h->transparent = im.h->transparent;
        uint32_t w = im.h->w, h = im.h->h;
        if (mode == 16) {
            for (uint32_t y = 0; y < nh; y++)
                for (uint32_t x = 0; x < nw; x++)
                    d.px[(size_t)y * nw + x] = im.px[(size_t)((uint64_t)y * h / nh) * w + (size_t)((uint64_t)x * w / nw)];
        } else if (nw <= w && nh <= h) {
            uint32_t fl = d.h->flags;
            d.h->flags &= ~(uint32_t)F_BLEND;
            copy_resampled(&d, &im, 0, 0, 0, 0, (int)nw, (int)nh, (int)w, (int)h);
            d.h->flags = fl;
        } else {
            for (uint32_t y = 0; y < nh; y++)
                for (uint32_t x = 0; x < nw; x++) {
                    double sx = (x + 0.5) * w / nw - 0.5, sy = (y + 0.5) * h / nh - 0.5;
                    d.px[(size_t)y * nw + x] = bilinear(&im, sx, sy, 0, true);
                }
        }
        return r;
    }
    case OP_FILTER: { /* (type, arg1): IMG_FILTER_NEGATE 0, GRAYSCALE 1, BRIGHTNESS 2, CONTRAST 3 */
        int type = (int)I(2);
        double arg = argc > 3 ? phpn_to_float(argv[3]) : 0;
        size_t n = (size_t)im.h->w * im.h->h;
        double contrast = (100.0 - arg) / 100.0;
        contrast *= contrast;
        for (size_t i = 0; i < n; i++) {
            uint32_t c = im.px[i];
            int a = (int)A_(c), rr = (int)R_(c), gg = (int)G_(c), bb = (int)B_(c);
            if (type == 0) { rr = 255 - rr; gg = 255 - gg; bb = 255 - bb; }
            else if (type == 1) { rr = gg = bb = (int)(.299 * rr + .587 * gg + .114 * bb); }
            else if (type == 2) { rr = clampi(rr + arg, 0, 255); gg = clampi(gg + arg, 0, 255); bb = clampi(bb + arg, 0, 255); }
            else if (type == 3) {
                double f[3] = {rr / 255.0, gg / 255.0, bb / 255.0};
                for (int k = 0; k < 3; k++) f[k] = ((f[k] - 0.5) * contrast + 0.5) * 255.0;
                rr = clampi(f[0], 0, 255); gg = clampi(f[1], 0, 255); bb = clampi(f[2], 0, 255);
            }
            /* GD sets the new color with gdImageSetPixel(): blended, except for the grayscale filter */
            uint32_t nc = TC(a, rr, gg, bb);
            im.px[i] = type != 1 && (im.h->flags & F_BLEND) ? alpha_blend(im.px[i], nc) : nc;
        }
        return phpn_bool(true);
    }
    }
#undef I
    return phpn_bool(false);
}
