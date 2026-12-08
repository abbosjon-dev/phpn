/* phpn module random: the engines and the algorithms of PHP's Random\Randomizer (ext/random), so that a seeded engine
 * gives the same numbers as PHP. The classes are in lib/random.php; an engine keeps its state in the private array
 * property $s: [kind, ...] (Mt19937: kind 1, mode, count, 624 words; PcgOneseq128XslRr64: 2, hi, lo;
 * Xoshiro256StarStar: 3, s0..s3; Secure: 4). Any other object is a user engine: its generate() is called. */
#include "phpn.h"

#include <float.h>
#include <math.h>
#include <string.h>

#define RANGE_ATTEMPTS 50
enum { K_MT = 1, K_PCG = 2, K_XOSHIRO = 3, K_SECURE = 4 };

typedef struct { uint64_t result; size_t size; } RResult;
typedef struct { Value obj; Value *s; int kind; } Engine;

static __attribute__((noreturn)) void broken(const char *msg) {
    PClass *c = phpn_class_lookup("Random\\BrokenRandomEngineError", 30, false);
    phpn_throwf(c ? c : &cls_Error, "%s", msg);
}

static Engine engine_of(Value obj) {
    Engine e = {obj, NULL, 0};
    if (obj.t != T_OBJECT) phpn_throwf(&cls_TypeError, "Random engine expected");
    const char *n = obj.o->cls->name;
    if (strcmp(n, "Random\\Engine\\Secure") == 0) e.kind = K_SECURE;
    else if (strncmp(n, "Random\\Engine\\", 14) == 0) {
        e.s = phpn_prop_w(obj, "s", 1, NULL, obj.o->cls);
        phpn_sep(e.s);
        if (e.s->t == T_ARRAY && e.s->a->count > 0 && e.s->a->packed) e.kind = (int)e.s->a->e[0].val.i;
    }
    return e;
}

static inline int64_t *W(Engine *e, uint32_t i) { return &e->s->a->e[i].val.i; }

/* ---- Mt19937 ---- */
#define MT_N 624
#define MT_M 397
#define hiBit(u) ((u) & 0x80000000U)
#define loBit(u) ((u) & 0x00000001U)
#define loBits(u) ((u) & 0x7FFFFFFFU)
#define mixBits(u, v) (hiBit(u) | loBits(v))
#define twist(m, u, v) (m ^ (mixBits(u, v) >> 1) ^ ((uint32_t)(-(int32_t)(loBit(v))) & 0x9908b0dfU))
#define twist_php(m, u, v) (m ^ (mixBits(u, v) >> 1) ^ ((uint32_t)(-(int32_t)(loBit(u))) & 0x9908b0dfU))

static void mt_reload(uint32_t *st, int mode) {
    uint32_t *p = st;
    if (mode == 0) {
        for (uint32_t i = MT_N - MT_M; i--; ++p) *p = twist(p[MT_M], p[0], p[1]);
        for (uint32_t i = MT_M; --i; ++p) *p = twist(p[MT_M - MT_N], p[0], p[1]);
        *p = twist(p[MT_M - MT_N], p[0], st[0]);
    } else {
        for (uint32_t i = MT_N - MT_M; i--; ++p) *p = twist_php(p[MT_M], p[0], p[1]);
        for (uint32_t i = MT_M; --i; ++p) *p = twist_php(p[MT_M - MT_N], p[0], p[1]);
        *p = twist_php(p[MT_M - MT_N], p[0], st[0]);
    }
}

static uint32_t mt_next(Engine *e) {
    int mode = (int)*W(e, 1);
    int64_t count = *W(e, 2);
    if (count >= MT_N) {
        uint32_t st[MT_N];
        for (int i = 0; i < MT_N; i++) st[i] = (uint32_t)*W(e, 3 + i);
        mt_reload(st, mode);
        for (int i = 0; i < MT_N; i++) *W(e, 3 + i) = st[i];
        count = 0;
    }
    uint32_t s1 = (uint32_t)*W(e, 3 + (uint32_t)count);
    *W(e, 2) = count + 1;
    s1 ^= (s1 >> 11);
    s1 ^= (s1 << 7) & 0x9d2c5680U;
    s1 ^= (s1 << 15) & 0xefc60000U;
    return s1 ^ (s1 >> 18);
}

/* ---- PcgOneseq128XslRr64 (128-bit arithmetic on two halves, as php_random_uint128.h without __int128) ---- */
typedef struct { uint64_t hi, lo; } U128;
static U128 u128(uint64_t hi, uint64_t lo) { U128 r = {hi, lo}; return r; }
static U128 u128_add(U128 a, U128 b) { U128 r; r.lo = a.lo + b.lo; r.hi = a.hi + b.hi + (r.lo < a.lo); return r; }
static U128 u128_mul(U128 a, U128 b) {
    U128 r;
    const uint64_t x0 = a.lo & 0xffffffffULL, x1 = a.lo >> 32, y0 = b.lo & 0xffffffffULL, y1 = b.lo >> 32,
                   z0 = (((x1 * y0) + (x0 * y0 >> 32)) & 0xffffffffULL) + x0 * y1;
    r.hi = a.hi * b.lo + a.lo * b.hi;
    r.lo = a.lo * b.lo;
    r.hi += x1 * y1 + ((x1 * y0 + (x0 * y0 >> 32)) >> 32) + (z0 >> 32);
    return r;
}
static U128 pcg_step(U128 s) {
    return u128_add(u128_mul(s, u128(2549297995355413924ULL, 4865540595714422341ULL)), u128(6364136223846793005ULL, 1442695040888963407ULL));
}
static uint64_t pcg_rotr(U128 n) {
    const uint64_t v = n.hi ^ n.lo, s = n.hi >> 58U;
    return (v >> s) | (v << ((-s) & 63));
}

/* ---- Xoshiro256** ---- */
static inline uint64_t rotl(uint64_t x, int k) { return (x << k) | (x >> (64 - k)); }
static uint64_t xo_next(uint64_t *s) {
    const uint64_t r = rotl(s[1] * 5, 7) * 9, t = s[1] << 17;
    s[2] ^= s[0];
    s[3] ^= s[1];
    s[1] ^= s[2];
    s[0] ^= s[3];
    s[2] ^= t;
    s[3] = rotl(s[3], 45);
    return r;
}
static uint64_t splitmix64(uint64_t *seed) {
    uint64_t r = (*seed += 0x9e3779b97f4a7c15ULL);
    r = (r ^ (r >> 30)) * 0xbf58476d1ce4e5b9ULL;
    r = (r ^ (r >> 27)) * 0x94d049bb133111ebULL;
    return r ^ (r >> 31);
}

/* one call of the engine's generate() */
static RResult generate(Engine *e) {
    RResult r = {0, 8};
    switch (e->kind) {
    case K_MT: r.result = mt_next(e); r.size = 4; return r;
    case K_PCG: {
        U128 s = pcg_step(u128((uint64_t)*W(e, 1), (uint64_t)*W(e, 2)));
        *W(e, 1) = (int64_t)s.hi;
        *W(e, 2) = (int64_t)s.lo;
        r.result = pcg_rotr(s);
        return r;
    }
    case K_XOSHIRO: {
        uint64_t s[4];
        for (int i = 0; i < 4; i++) s[i] = (uint64_t)*W(e, 1 + i);
        r.result = xo_next(s);
        for (int i = 0; i < 4; i++) *W(e, 1 + i) = (int64_t)s[i];
        return r;
    }
    case K_SECURE: phpn_os_random(&r.result, 8); return r;
    default: break;
    }
    /* a user engine: the first 8 bytes of the string its generate() returns, little-endian */
    Value s = phpn_method_call_slow(e->obj, "generate", 8, NULL, NULL, 0, NULL);
    if (s.t != T_STRING) s = phpn_to_str(s);
    size_t n = s.len;
    if (n == 0) broken("A random engine must return a non-empty string");
    if (n > 8) n = 8;
    for (size_t i = 0; i < n; i++) r.result += (uint64_t)(unsigned char)s.s->data[i] << (8 * i);
    r.size = n;
    return r;
}

static uint32_t range32(Engine *e, uint32_t umax) {
    uint32_t result = 0;
    size_t total = 0;
    do {
        RResult r = generate(e);
        result = result | (((uint32_t)r.result) << (total * 8));
        total += r.size;
    } while (total < sizeof(uint32_t));
    if (umax == UINT32_MAX) return result;
    umax++;
    if ((umax & (umax - 1)) == 0) return result & (umax - 1);
    uint32_t limit = UINT32_MAX - (UINT32_MAX % umax) - 1, count = 0;
    while (result > limit) {
        if (++count > RANGE_ATTEMPTS) broken("Failed to generate an acceptable random number in 50 attempts");
        result = 0;
        total = 0;
        do {
            RResult r = generate(e);
            result = result | (((uint32_t)r.result) << (total * 8));
            total += r.size;
        } while (total < sizeof(uint32_t));
    }
    return result % umax;
}

static uint64_t range64(Engine *e, uint64_t umax) {
    uint64_t result = 0;
    size_t total = 0;
    do {
        RResult r = generate(e);
        result = result | (total < 8 ? r.result << (total * 8) : 0);
        total += r.size;
    } while (total < sizeof(uint64_t));
    if (umax == UINT64_MAX) return result;
    umax++;
    if ((umax & (umax - 1)) == 0) return result & (umax - 1);
    uint64_t limit = UINT64_MAX - (UINT64_MAX % umax) - 1;
    uint32_t count = 0;
    while (result > limit) {
        if (++count > RANGE_ATTEMPTS) broken("Failed to generate an acceptable random number in 50 attempts");
        result = 0;
        total = 0;
        do {
            RResult r = generate(e);
            result = result | (total < 8 ? r.result << (total * 8) : 0);
            total += r.size;
        } while (total < sizeof(uint64_t));
    }
    return result % umax;
}

static int64_t range(Engine *e, int64_t min, int64_t max) {
    uint64_t umax = (uint64_t)max - (uint64_t)min;
    if (umax > UINT32_MAX) return (int64_t)(range64(e, umax) + (uint64_t)min);
    return (int64_t)(range32(e, (uint32_t)umax) + (uint64_t)min);
}

/* ---- getFloat(): the γ-section algorithm (Frédéric Goualard), as ext/random/gammasection.c ---- */
static double gamma_low(double x) { return x - nextafter(x, -DBL_MAX); }
static double gamma_high(double x) { return nextafter(x, DBL_MAX) - x; }
static double gamma_max(double x, double y) { return (fabs(x) > fabs(y)) ? gamma_high(x) : gamma_low(y); }
static void splitint64(uint64_t v, double *vhi, double *vlo) { *vhi = (double)(v >> 2); *vlo = (double)(v & UINT64_C(0x3)); }
static uint64_t ceilint(double a, double b, double g) {
    double s = b / g - a / g, e;
    if (fabs(a) <= fabs(b)) e = -a / g - (s - b / g);
    else e = b / g - (s + a / g);
    double si = ceil(s);
    return (s != si) ? (uint64_t)si : (uint64_t)si + (e > 0);
}
static double gs_closed_open(Engine *en, double min, double max) {
    double g = gamma_max(min, max);
    uint64_t hi = ceilint(min, max, g);
    if (max <= min || hi < 1) return NAN;
    uint64_t k = 1 + range64(en, hi - 1);
    double k_hi, k_lo;
    if (fabs(min) <= fabs(max)) {
        if (k == hi) return min;
        splitint64(k, &k_hi, &k_lo);
        return 0x1p+2 * (max * 0x1p-2 - k_hi * g) - k_lo * g;
    }
    splitint64(k - 1, &k_hi, &k_lo);
    return 0x1p+2 * (min * 0x1p-2 + k_hi * g) + k_lo * g;
}
static double gs_closed_closed(Engine *en, double min, double max) {
    double g = gamma_max(min, max);
    uint64_t hi = ceilint(min, max, g);
    if (max < min) return NAN;
    uint64_t k = range64(en, hi);
    double k_hi, k_lo;
    if (fabs(min) <= fabs(max)) {
        if (k == hi) return min;
        splitint64(k, &k_hi, &k_lo);
        return 0x1p+2 * (max * 0x1p-2 - k_hi * g) - k_lo * g;
    }
    if (k == hi) return max;
    splitint64(k, &k_hi, &k_lo);
    return 0x1p+2 * (min * 0x1p-2 + k_hi * g) + k_lo * g;
}
static double gs_open_closed(Engine *en, double min, double max) {
    double g = gamma_max(min, max);
    uint64_t hi = ceilint(min, max, g);
    if (max <= min || hi < 1) return NAN;
    uint64_t k = range64(en, hi - 1);
    double k_hi, k_lo;
    if (fabs(min) <= fabs(max)) {
        splitint64(k, &k_hi, &k_lo);
        return 0x1p+2 * (max * 0x1p-2 - k_hi * g) - k_lo * g;
    }
    if (k == (hi - 1)) return max;
    splitint64(k + 1, &k_hi, &k_lo);
    return 0x1p+2 * (min * 0x1p-2 + k_hi * g) + k_lo * g;
}
static double gs_open_open(Engine *en, double min, double max) {
    double g = gamma_max(min, max);
    uint64_t hi = ceilint(min, max, g);
    if (max <= min || hi < 2) return NAN;
    uint64_t k = 1 + range64(en, hi - 2);
    double k_hi, k_lo;
    splitint64(k, &k_hi, &k_lo);
    if (fabs(min) <= fabs(max)) return 0x1p+2 * (max * 0x1p-2 - k_hi * g) - k_lo * g;
    return 0x1p+2 * (min * 0x1p-2 + k_hi * g) + k_lo * g;
}

/* __rnd_seed($engine, $seed, $mode): the engine's state from an int or string seed (validated by lib/random.php) */
PHPN_BUILTIN(__rnd_seed) {
    (void)self_; (void)argc;
    Value obj = argv[0], seed = argv[1];
    const char *n = obj.o->cls->name + 14;
    Value *sp = phpn_prop_w(obj, "s", 1, NULL, obj.o->cls);
    Value s = phpn_arr(8);
    if (strcmp(n, "Mt19937") == 0) {
        uint32_t st[MT_N];
        st[0] = (uint32_t)seed.i;
        for (uint32_t i = 1; i < MT_N; i++) st[i] = (1812433253U * (st[i - 1] ^ (st[i - 1] >> 30)) + i);
        int mode = (int)phpn_to_int(argv[2]);
        mt_reload(st, mode);
        phpn_arr_push(s.a, phpn_int(K_MT));
        phpn_arr_push(s.a, phpn_int(mode));
        phpn_arr_push(s.a, phpn_int(0));
        for (int i = 0; i < MT_N; i++) phpn_arr_push(s.a, phpn_int(st[i]));
    } else if (strcmp(n, "PcgOneseq128XslRr64") == 0) {
        U128 sd;
        if (seed.t == T_STRING) {
            uint64_t t[2];
            for (int i = 0; i < 2; i++) {
                t[i] = 0;
                for (int j = 0; j < 8; j++) t[i] += (uint64_t)(unsigned char)seed.s->data[i * 8 + j] << (j * 8);
            }
            sd = u128(t[0], t[1]);
        } else if (seed.t == T_INT) {
            sd = u128(0, (uint64_t)seed.i);
        } else {
            uint64_t t[2];
            phpn_os_random(t, sizeof t);
            sd = u128(t[0], t[1]);
        }
        U128 st = pcg_step(u128(0, 0));
        st = pcg_step(u128_add(st, sd));
        phpn_arr_push(s.a, phpn_int(K_PCG));
        phpn_arr_push(s.a, phpn_int((int64_t)st.hi));
        phpn_arr_push(s.a, phpn_int((int64_t)st.lo));
    } else if (strcmp(n, "Xoshiro256StarStar") == 0) {
        uint64_t t[4];
        if (seed.t == T_STRING) {
            for (int i = 0; i < 4; i++) {
                t[i] = 0;
                for (int j = 0; j < 8; j++) t[i] += (uint64_t)(unsigned char)seed.s->data[i * 8 + j] << (j * 8);
            }
        } else if (seed.t == T_INT) {
            uint64_t sv = (uint64_t)seed.i;
            for (int i = 0; i < 4; i++) t[i] = splitmix64(&sv);
        } else {
            do phpn_os_random(t, sizeof t); while (t[0] == 0 && t[1] == 0 && t[2] == 0 && t[3] == 0);
        }
        phpn_arr_push(s.a, phpn_int(K_XOSHIRO));
        for (int i = 0; i < 4; i++) phpn_arr_push(s.a, phpn_int((int64_t)t[i]));
    } else {
        phpn_arr_push(s.a, phpn_int(K_SECURE));
    }
    *sp = s;
    return PHPN_NULL;
}

/* __rnd_generate($engine): Engine::generate() of the built-in engines */
PHPN_BUILTIN(__rnd_generate) {
    (void)self_; (void)argc;
    Engine e = engine_of(argv[0]);
    RResult r = generate(&e);
    char *d;
    Value out = phpn_str_alloc(r.size, &d);
    for (size_t i = 0; i < r.size; i++) d[i] = (char)((r.result >> (i * 8)) & 0xff);
    return out;
}

/* __rnd_jump($engine, $op, $advance): PcgOneseq128XslRr64::jump() (op 0), Xoshiro256StarStar::jump() / jumpLong() (1, 2) */
PHPN_BUILTIN(__rnd_jump) {
    (void)self_; (void)argc;
    Engine e = engine_of(argv[0]);
    int op = (int)argv[1].i;
    if (op == 0) {
        uint64_t advance = (uint64_t)argv[2].i;
        U128 cur_mult = u128(2549297995355413924ULL, 4865540595714422341ULL), cur_plus = u128(6364136223846793005ULL, 1442695040888963407ULL),
             acc_mult = u128(0, 1), acc_plus = u128(0, 0);
        while (advance > 0) {
            if (advance & 1) {
                acc_mult = u128_mul(acc_mult, cur_mult);
                acc_plus = u128_add(u128_mul(acc_plus, cur_mult), cur_plus);
            }
            cur_plus = u128_mul(u128_add(cur_mult, u128(0, 1)), cur_plus);
            cur_mult = u128_mul(cur_mult, cur_mult);
            advance /= 2;
        }
        U128 st = u128_add(u128_mul(acc_mult, u128((uint64_t)*W(&e, 1), (uint64_t)*W(&e, 2))), acc_plus);
        *W(&e, 1) = (int64_t)st.hi;
        *W(&e, 2) = (int64_t)st.lo;
        return PHPN_NULL;
    }
    static const uint64_t jmp[2][4] = {{0x180ec6d33cfd0abaULL, 0xd5a61266f0c9392cULL, 0xa9582618e03fc9aaULL, 0x39abdc4529b1661cULL},
                                       {0x76e15d3efefdcbbfULL, 0xc5004e441c522fb3ULL, 0x77710069854ee241ULL, 0x39109bb02acbe635ULL}};
    uint64_t st[4], acc[4] = {0, 0, 0, 0};
    for (int i = 0; i < 4; i++) st[i] = (uint64_t)*W(&e, 1 + i);
    for (int i = 0; i < 4; i++) {
        for (int j = 0; j < 64; j++) {
            if (jmp[op - 1][i] & 1ULL << j)
                for (int k = 0; k < 4; k++) acc[k] ^= st[k];
            xo_next(st);
        }
    }
    for (int i = 0; i < 4; i++) *W(&e, 1 + i) = (int64_t)acc[i];
    return PHPN_NULL;
}

/* the Randomizer methods: __rnd($engine, $op, $a, $b, $c) (arguments validated by lib/random.php) */
enum { OP_NEXT_INT = 1, OP_GET_INT, OP_NEXT_FLOAT, OP_GET_FLOAT, OP_GET_BYTES, OP_SHUFFLE_ARRAY, OP_SHUFFLE_BYTES,
       OP_PICK_KEYS, OP_BYTES_FROM };

PHPN_BUILTIN(__rnd) {
    (void)self_;
    Engine e = engine_of(argv[0]);
    int op = (int)argv[1].i;
    Value a = argc > 2 ? argv[2] : PHPN_NULL, b = argc > 3 ? argv[3] : PHPN_NULL, c = argc > 4 ? argv[4] : PHPN_NULL;
    switch (op) {
    case OP_NEXT_INT: {
        RResult r = generate(&e);
        if (r.size > 8) phpn_throwf(phpn_class_lookup("Random\\RandomException", 22, true), "Generated value exceeds size of int");
        return phpn_int((int64_t)(r.result >> 1));
    }
    case OP_GET_INT: {
        int64_t min = a.i, max = b.i;
        if (e.kind == K_MT && *W(&e, 1) != 0) {
            /* MT_RAND_PHP: the legacy scaling */
            uint64_t r = (uint64_t)mt_next(&e) >> 1;
            uint64_t offset = (uint64_t)((double)((double)max - min + 1.0) * (r / (2147483647 + 1.0)));
            return phpn_int((int64_t)(offset + (uint64_t)min));
        }
        return phpn_int(range(&e, min, max));
    }
    case OP_NEXT_FLOAT: {
        uint64_t result = 0;
        size_t total = 0;
        do {
            RResult r = generate(&e);
            result = result | (total < 8 ? r.result << (total * 8) : 0);
            total += r.size;
        } while (total < sizeof(uint64_t));
        return phpn_float((1.0 / (double)(1ULL << 53)) * (double)(result >> 11));
    }
    case OP_GET_FLOAT: {
        double min = a.f, max = b.f;
        switch ((int)c.i) {
        case 0: return phpn_float(gs_closed_open(&e, min, max));
        case 1: return phpn_float(gs_closed_closed(&e, min, max));
        case 2: return phpn_float(gs_open_closed(&e, min, max));
        default: return phpn_float(gs_open_open(&e, min, max));
        }
    }
    case OP_GET_BYTES: {
        size_t length = (size_t)a.i, total = 0;
        char *d;
        Value out = phpn_str_alloc(length, &d);
        while (total < length) {
            RResult r = generate(&e);
            for (size_t i = 0; i < r.size; i++) {
                d[total++] = (char)(r.result & 0xff);
                r.result >>= 8;
                if (total >= length) break;
            }
        }
        return out;
    }
    case OP_SHUFFLE_ARRAY: {
        /* a list of the values, shuffled as php_array_data_shuffle() does */
        PArr *src = phpn_arr_plain(a.a);
        Value r = phpn_arr(src->count ? src->count : 1);
        for (uint32_t i = 0; i < src->used; i++)
            if (src->e[i].key.t != T_UNDEF) phpn_arr_push(r.a, phpn_copy(src->e[i].val));
        int64_t n_left = r.a->count;
        if (n_left < 1) return r;
        while (--n_left) {
            int64_t j = range(&e, 0, n_left);
            if (j != n_left) {
                Value t = r.a->e[n_left].val;
                r.a->e[n_left].val = r.a->e[j].val;
                r.a->e[j].val = t;
            }
        }
        return r;
    }
    case OP_SHUFFLE_BYTES: {
        Value s = a;
        if (s.len < 2) return s;
        char *d;
        Value out = phpn_str_alloc(s.len, &d);
        memcpy(d, s.s->data, s.len);
        int64_t n_left = s.len;
        while (--n_left) {
            int64_t j = range(&e, 0, n_left);
            if (j != n_left) { char t = d[n_left]; d[n_left] = d[j]; d[j] = t; }
        }
        return out;
    }
    case OP_PICK_KEYS: {
        PArr *ht = a.a;
        int64_t num_req = b.i, num_avail = ht->count;
        Value ret = phpn_arr(num_req > 0 ? (uint32_t)num_req : 1);
        if (num_req == 1) {
            if (num_avail < (int64_t)(ht->used - (ht->used >> 1))) {
                int64_t randval = range(&e, 0, num_avail - 1), i = 0;
                for (uint32_t k = 0; k < ht->used; k++) {
                    if (ht->e[k].key.t == T_UNDEF) continue;
                    if (i++ == randval) { phpn_arr_push(ret.a, ht->e[k].key); return ret; }
                }
            }
            for (;;) {
                int64_t randval = range(&e, 0, (int64_t)ht->used - 1);
                if (ht->e[randval].key.t != T_UNDEF) { phpn_arr_push(ret.a, ht->e[randval].key); return ret; }
            }
        }
        bool negative = false;
        if (num_req > (num_avail >> 1)) { negative = true; num_req = num_avail - num_req; }
        uint8_t *bits = phpn_alloc_atomic((size_t)num_avail / 8 + 1);
        memset(bits, 0, (size_t)num_avail / 8 + 1);
        int64_t i = num_req;
        int failures = 0;
        while (i) {
            int64_t rv = range(&e, 0, num_avail - 1);
            if (bits[rv >> 3] & (1u << (rv & 7))) {
                if (++failures > RANGE_ATTEMPTS) broken("Failed to generate an acceptable random number in 50 attempts");
            } else {
                bits[rv >> 3] |= (uint8_t)(1u << (rv & 7));
                i--;
                failures = 0;
            }
        }
        i = 0;
        for (uint32_t k = 0; k < ht->used; k++) {
            if (ht->e[k].key.t == T_UNDEF) continue;
            if ((bool)(bits[i >> 3] & (1u << (i & 7))) ^ negative) phpn_arr_push(ret.a, ht->e[k].key);
            i++;
        }
        return ret;
    }
    case OP_BYTES_FROM: {
        Value src = a;
        size_t source_length = src.len, max_offset = source_length - 1, length = (size_t)b.i, total = 0;
        char *d;
        Value out = phpn_str_alloc(length, &d);
        if (max_offset > 0xff) {
            while (total < length) d[total++] = src.s->data[range(&e, 0, (int64_t)max_offset)];
            return out;
        }
        uint64_t mask = max_offset;
        mask |= mask >> 1;
        mask |= mask >> 2;
        mask |= mask >> 4;
        mask *= 0x0101010101010101ULL;
        int failures = 0;
        while (total < length) {
            RResult r = generate(&e);
            uint64_t offsets = r.result & mask;
            for (size_t i = 0; i < r.size; i++) {
                uint64_t offset = offsets & 0xff;
                offsets >>= 8;
                if (offset > max_offset) {
                    if (++failures > RANGE_ATTEMPTS) broken("Failed to generate an acceptable random number in 50 attempts");
                    continue;
                }
                failures = 0;
                d[total++] = src.s->data[offset];
                if (total >= length) break;
            }
        }
        return out;
    }
    default: break;
    }
    return PHPN_NULL;
}
