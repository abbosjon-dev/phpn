/* phpn module bcmath: arbitrary precision decimal arithmetic with the results of PHP's ext/bcmath (libbcmath).
 * The functions bcadd() ... and the class BcMath\Number are in lib/bcmath.php; they validate the arguments and call
 * __bc() here with well-formed number strings. Every operation is computed exactly and then truncated to the scale,
 * which gives libbcmath's digits; bcsqrt() follows libbcmath's Newton iteration step by step.
 * The operators of BcMath\Number (+ - * / % ** and comparisons) reach the class through phpn_obj_op_hook. */
#include "phpn.h"

#include <string.h>

/* A decimal: magnitude digits d[0..n) little-endian (no high zero digits; n == 0 is zero), value = ±d * 10^-scale */
typedef struct { bool neg; int n; int scale; uint8_t *d; } D;

static D d_new(int n) {
    D r = {false, n, 0, NULL};
    r.d = phpn_alloc_atomic((size_t)n + 1);
    memset(r.d, 0, (size_t)n + 1);
    return r;
}

static void d_norm(D *a) {
    while (a->n > 0 && a->d[a->n - 1] == 0) a->n--;
    if (a->n == 0) a->neg = false;
}

static D d_zero(void) { return d_new(0); }

static D d_from_int(int64_t v) {
    D r = d_new(20);
    uint64_t u = v < 0 ? (uint64_t)0 - (uint64_t)v : (uint64_t)v;
    int i = 0;
    while (u) { r.d[i++] = (uint8_t)(u % 10); u /= 10; }
    r.n = i;
    r.neg = v < 0 && i > 0;
    return r;
}

/* Parse "[+-]digits[.digits]" (either part may be empty); trailing fraction zeros are dropped. false: not well-formed */
static bool d_parse(const char *s, size_t len, D *out) {
    size_t i = 0;
    bool neg = false;
    if (i < len && (s[i] == '+' || s[i] == '-')) neg = s[i++] == '-';
    size_t is = i;
    while (i < len && s[i] >= '0' && s[i] <= '9') i++;
    size_t ie = i, fs = i, fe = i;
    if (i < len && s[i] == '.') {
        fs = ++i;
        while (i < len && s[i] >= '0' && s[i] <= '9') i++;
        fe = i;
    }
    if (i != len) return false;
    while (fe > fs && s[fe - 1] == '0') fe--;
    while (is < ie && s[is] == '0') is++;
    int n = (int)((ie - is) + (fe - fs));
    D r = d_new(n);
    int k = 0;
    for (size_t j = fe; j > fs; j--) r.d[k++] = (uint8_t)(s[j - 1] - '0');
    for (size_t j = ie; j > is; j--) r.d[k++] = (uint8_t)(s[j - 1] - '0');
    r.scale = (int)(fe - fs);
    r.neg = neg;
    d_norm(&r);
    *out = r;
    return true;
}

/* The same value with another scale: more digits are zeros, fewer are truncated (towards zero) */
static D d_rescale(D a, int scale) {
    if (scale == a.scale) return a;
    if (scale > a.scale) {
        int sh = scale - a.scale;
        if (a.n == 0) { D z = d_zero(); z.scale = scale; return z; }
        D r = d_new(a.n + sh);
        memcpy(r.d + sh, a.d, (size_t)a.n);
        r.scale = scale;
        r.neg = a.neg;
        return r;
    }
    int cut = a.scale - scale;
    D r = d_new(a.n > cut ? a.n - cut : 0);
    if (a.n > cut) memcpy(r.d, a.d + cut, (size_t)(a.n - cut));
    r.scale = scale;
    r.neg = a.neg;
    d_norm(&r);
    return r;
}

static int mag_cmp(const D *a, const D *b) { /* same scale */
    if (a->n != b->n) return a->n < b->n ? -1 : 1;
    for (int i = a->n - 1; i >= 0; i--)
        if (a->d[i] != b->d[i]) return a->d[i] < b->d[i] ? -1 : 1;
    return 0;
}

static D mag_add(const D *a, const D *b) {
    int n = (a->n > b->n ? a->n : b->n) + 1;
    D r = d_new(n);
    int c = 0;
    for (int i = 0; i < n; i++) {
        int s = c + (i < a->n ? a->d[i] : 0) + (i < b->n ? b->d[i] : 0);
        r.d[i] = (uint8_t)(s % 10);
        c = s / 10;
    }
    r.scale = a->scale;
    d_norm(&r);
    return r;
}

static D mag_sub(const D *a, const D *b) { /* |a| >= |b| */
    D r = d_new(a->n);
    int c = 0;
    for (int i = 0; i < a->n; i++) {
        int s = a->d[i] - c - (i < b->n ? b->d[i] : 0);
        c = s < 0;
        r.d[i] = (uint8_t)(s + (c ? 10 : 0));
    }
    r.scale = a->scale;
    d_norm(&r);
    return r;
}

static D d_add(D a, D b, bool negate_b) {
    int sc = a.scale > b.scale ? a.scale : b.scale;
    a = d_rescale(a, sc);
    b = d_rescale(b, sc);
    bool bneg = b.n ? (b.neg != negate_b) : false;
    D r;
    if (a.neg == bneg) {
        r = mag_add(&a, &b);
        r.neg = a.neg;
    } else if (mag_cmp(&a, &b) >= 0) {
        r = mag_sub(&a, &b);
        r.neg = a.neg;
    } else {
        r = mag_sub(&b, &a);
        r.neg = bneg;
    }
    r.scale = sc;
    d_norm(&r);
    return r;
}

static D d_mul(D a, D b) {
    if (a.n == 0 || b.n == 0) { D z = d_zero(); z.scale = a.scale + b.scale; return z; }
    int n = a.n + b.n;
    uint64_t *acc = phpn_alloc_atomic(sizeof(uint64_t) * (size_t)n);
    memset(acc, 0, sizeof(uint64_t) * (size_t)n);
    for (int i = 0; i < a.n; i++) {
        uint32_t x = a.d[i];
        if (!x) continue;
        uint64_t *p = acc + i;
        for (int j = 0; j < b.n; j++) p[j] += x * b.d[j];
    }
    D r = d_new(n);
    uint64_t c = 0;
    for (int i = 0; i < n; i++) {
        uint64_t s = acc[i] + c;
        r.d[i] = (uint8_t)(s % 10);
        c = s / 10;
    }
    r.scale = a.scale + b.scale;
    r.neg = a.neg != b.neg;
    d_norm(&r);
    return r;
}

/* Integer magnitudes: q = a / b (truncated), *rem = a % b; b != 0 */
static D mag_divmod(D a, D b, D *rem) {
    D q = d_new(a.n);
    D r = d_new(b.n + 1);
    r.n = 0;
    for (int i = a.n - 1; i >= 0; i--) {
        /* r = r * 10 + a.d[i] */
        if (r.n > 0 || a.d[i]) {
            memmove(r.d + 1, r.d, (size_t)r.n);
            r.d[0] = a.d[i];
            r.n++;
            d_norm(&r);
        }
        int digit = 0;
        while (mag_cmp(&r, &b) >= 0) {
            int c = 0;
            for (int k = 0; k < r.n; k++) {
                int s = r.d[k] - c - (k < b.n ? b.d[k] : 0);
                c = s < 0;
                r.d[k] = (uint8_t)(s + (c ? 10 : 0));
            }
            d_norm(&r);
            digit++;
        }
        q.d[i] = (uint8_t)digit;
    }
    d_norm(&q);
    if (rem) *rem = r;
    return q;
}

/* a / b truncated to scale digits (b != 0) */
static D d_div(D a, D b, int scale) {
    /* a/b = (A / B) * 10^(sb - sa); q = trunc(A * 10^(scale + sb - sa) / B) */
    D A = a, B = b;
    A.scale = B.scale = 0;
    A.neg = B.neg = false;
    int e = scale + b.scale - a.scale;
    if (e > 0) { A.scale = -e; A = d_rescale(A, 0); }
    else if (e < 0) { B.scale = e; B = d_rescale(B, 0); }
    D q = mag_divmod(A, B, NULL);
    q.scale = scale;
    q.neg = a.neg != b.neg;
    d_norm(&q);
    return q;
}

static int d_cmp(D a, D b) {
    if (a.neg != b.neg) return a.neg ? -1 : 1;
    int sc = a.scale > b.scale ? a.scale : b.scale;
    a = d_rescale(a, sc);
    b = d_rescale(b, sc);
    int c = mag_cmp(&a, &b);
    return a.neg ? -c : c;
}

/* number of digits before the decimal point (at least 1) */
static int d_intlen(D a) { return a.n - a.scale > 1 ? a.n - a.scale : 1; }

/* a ** e exactly (e >= 0) */
static D d_pow(D a, int64_t e) {
    D r = d_from_int(1), base = a;
    while (e > 0) {
        if (e & 1) r = d_mul(r, base);
        e >>= 1;
        if (e) base = d_mul(base, base);
    }
    return r;
}

/* rem = a - trunc(a / b) * b */
static D d_mod(D a, D b) {
    D q = d_div(a, b, 0);
    return d_add(a, d_mul(q, b), true);
}

/* bc_sqrt(): Newton's iteration with libbcmath's scales (num >= 0) */
static D d_sqrt(D num, int scale) {
    if (num.n == 0) return d_zero();
    D one = d_from_int(1);
    int c1 = d_cmp(num, one);
    if (c1 == 0) return one;
    int rscale = scale > num.scale ? scale : num.scale;
    D guess, guess1, half;
    d_parse("0.5", 3, &half);
    half.scale = 1; /* declared "0.5" */
    int cscale;
    if (c1 < 0) {
        guess = one;
        cscale = num.scale;
    } else {
        guess = d_pow(d_from_int(10), d_intlen(num) / 2);
        cscale = 3;
    }
    for (;;) {
        guess1 = guess;
        guess = d_div(num, guess, cscale);
        guess = d_add(guess, guess1, false);
        int s = guess.scale;
        int ms = cscale > s ? cscale : s;
        if (ms < 1) ms = 1;
        int ps = s + 1 < ms ? s + 1 : ms;
        guess = d_rescale(d_mul(guess, half), ps);
        D diff = d_add(guess, guess1, true);
        D t = d_rescale(diff, cscale);
        if (t.n == 0 || (t.n == 1 && t.d[0] == 1)) {
            if (cscale < rscale + 1) cscale = cscale * 3 < rscale + 1 ? cscale * 3 : rscale + 1;
            else break;
        }
    }
    return d_rescale(guess, rscale);
}

enum { RM_HALF_AWAY = 0, RM_HALF_TOWARDS, RM_HALF_EVEN, RM_HALF_ODD, RM_TOWARDS, RM_AWAY, RM_NEG_INF, RM_POS_INF };

/* round to precision digits after the point (negative: before it) */
static D d_round(D a, int64_t precision, int mode) {
    if (precision >= a.scale) return a;
    /* q = trunc(a * 10^precision), the dropped part decides */
    int64_t cut = a.scale - precision; /* digits dropped, > 0 */
    if (cut > (int64_t)a.n + 1) cut = (int64_t)a.n + 1;
    D q = d_new(a.n > cut ? a.n - (int)cut : 0);
    if (a.n > cut) memcpy(q.d, a.d + cut, (size_t)(a.n - cut));
    d_norm(&q);
    /* the first dropped digit and whether any other dropped digit is nonzero */
    int first = cut - 1 < a.n ? a.d[cut - 1] : 0;
    bool rest = false;
    for (int i = 0; i < cut - 1 && i < a.n; i++) if (a.d[i]) { rest = true; break; }
    bool any = first || rest, up = false;
    int last = q.n ? q.d[0] : 0;
    switch (mode) {
    case RM_HALF_AWAY: up = first >= 5; break;
    case RM_HALF_TOWARDS: up = first > 5 || (first == 5 && rest); break;
    case RM_HALF_EVEN: up = first > 5 || (first == 5 && (rest || last % 2 == 1)); break;
    case RM_HALF_ODD: up = first > 5 || (first == 5 && (rest || last % 2 == 0)); break;
    case RM_TOWARDS: up = false; break;
    case RM_AWAY: up = any; break;
    case RM_NEG_INF: up = any && a.neg; break;
    case RM_POS_INF: up = any && !a.neg; break;
    }
    if (up) {
        D one = d_from_int(1);
        q = mag_add(&q, &one);
    }
    q.neg = a.neg;
    d_norm(&q);
    /* back to the value: q * 10^-precision */
    if (precision >= 0) { q.scale = (int)precision; return q; }
    if (q.n == 0) return d_zero();
    int64_t sh = -precision;
    D r = d_new(q.n + (int)sh);
    memcpy(r.d + sh, q.d, (size_t)q.n);
    r.neg = q.neg;
    return r;
}

static D d_floor_ceil(D a, bool floor) {
    D t = d_rescale(a, 0);
    bool frac = d_cmp(t, a) != 0;
    if (frac && (floor ? a.neg : !a.neg)) t = d_add(t, d_from_int(1), floor);
    return t;
}

/* num2str_ex: exactly scale digits after the point; the sign only when the shown digits are not all zero */
static Value d_str(D a, int scale) {
    a = d_rescale(a, scale);
    int il = a.n - scale > 0 ? a.n - scale : 0;
    size_t len = (size_t)(a.neg ? 1 : 0) + (size_t)(il ? il : 1) + (scale ? (size_t)scale + 1 : 0);
    char *o;
    Value r = phpn_str_alloc(len, &o);
    if (a.neg) *o++ = '-';
    if (!il) *o++ = '0';
    for (int i = il - 1; i >= 0; i--) *o++ = (char)('0' + a.d[i + scale]);
    if (scale) {
        *o++ = '.';
        for (int i = scale - 1; i >= 0; i--) *o++ = (char)('0' + (i < a.n ? a.d[i] : 0));
    }
    return r;
}

static D arg_num(Value v) {
    D r;
    if (v.t == T_INT) return d_from_int(v.i);
    if (v.t != T_STRING || !d_parse(v.s->data, v.len, &r)) return d_zero();
    return r;
}

enum { BC_CHECK = 0, BC_ADD, BC_SUB, BC_MUL, BC_DIV, BC_MOD, BC_POW, BC_SQRT, BC_CMP, BC_ROUND, BC_FLOOR, BC_CEIL,
       BC_POWMOD, BC_INFO };

/* __bc($op, $a, $b, $scale, $extra = 0, $c = ''): $a, $b, $c are well-formed numbers (strings or ints). The result is a
 * string with exactly $scale digits after the point, or false (division by zero, negative power of zero,
 * square root of a negative number). BC_CHECK: whether $a is well-formed; BC_CMP: -1/0/1 ($scale < 0: exact);
 * BC_ROUND: $extra is the precision, $scale the RoundingMode case index; BC_INFO: [digits after the point,
 * the same without trailing zeros, is integer, is zero, is negative] */
PHPN_BUILTIN(__bc) {
    (void)self_;
    int op = (int)argv[0].i;
    Value av = argv[1];
    if (op == BC_CHECK) {
        D t;
        return phpn_bool(av.t == T_INT || (av.t == T_STRING && d_parse(av.s->data, av.len, &t)));
    }
    D a = arg_num(av), b = argc > 2 ? arg_num(argv[2]) : d_zero();
    int64_t scale = argc > 3 ? argv[3].i : 0;
    int64_t extra = argc > 4 ? argv[4].i : 0;
    int sc = scale < 0 ? 0 : (int)scale;
    switch (op) {
    case BC_ADD: return d_str(d_add(a, b, false), sc);
    case BC_SUB: return d_str(d_add(a, b, true), sc);
    case BC_MUL: return d_str(d_mul(a, b), sc);
    case BC_DIV:
        if (b.n == 0) return phpn_bool(false);
        return d_str(d_div(a, b, sc), sc);
    case BC_MOD:
        if (b.n == 0) return phpn_bool(false);
        return d_str(d_mod(a, b), sc);
    case BC_POW: {
        if (extra == 0) return d_str(d_from_int(1), sc);
        if (a.n == 0) return extra < 0 ? phpn_bool(false) : d_str(d_zero(), sc);
        if (extra > 0) return d_str(d_pow(a, extra), sc);
        return d_str(d_div(d_from_int(1), d_pow(a, extra == INT64_MIN ? INT64_MAX : -extra), sc), sc);
    }
    case BC_SQRT:
        if (a.neg) return phpn_bool(false);
        return d_str(d_sqrt(a, sc), sc);
    case BC_CMP:
        if (scale >= 0) { a = d_rescale(a, sc); b = d_rescale(b, sc); }
        return phpn_int(d_cmp(a, b));
    case BC_ROUND: {
        D r = d_round(a, extra, (int)scale);
        return d_str(r, extra > 0 ? (int)extra : 0);
    }
    case BC_FLOOR: return d_str(d_floor_ceil(a, true), 0);
    case BC_CEIL: return d_str(d_floor_ceil(a, false), 0);
    case BC_POWMOD: {
        D m = arg_num(argv[5]);
        D one = d_from_int(1);
        D am = m;
        am.neg = false;
        if (d_cmp(am, one) == 0) return d_str(d_zero(), sc);
        D r = one, base = a;
        /* exponent b >= 0 integer: square and multiply on its binary digits */
        D e = b;
        D two = d_from_int(2);
        while (e.n) {
            D rem;
            D q = mag_divmod(e, two, &rem);
            if (rem.n) r = d_mod(d_mul(r, base), m);
            base = d_mod(d_mul(base, base), m);
            e = q;
        }
        return d_str(r, sc);
    }
    case BC_INFO: {
        D t;
        if (av.t == T_INT) t = d_from_int(av.i);
        else if (!d_parse(av.s->data, av.len, &t)) return phpn_bool(false);
        int full = 0;
        if (av.t == T_STRING) {
            const char *dot = memchr(av.s->data, '.', av.len);
            if (dot) full = (int)(av.s->data + av.len - dot - 1);
        }
        Value r = phpn_arr(5);
        phpn_arr_push(r.a, phpn_int(full));
        phpn_arr_push(r.a, phpn_int(t.scale));
        phpn_arr_push(r.a, phpn_bool(t.scale == 0));
        phpn_arr_push(r.a, phpn_bool(t.n == 0));
        phpn_arr_push(r.a, phpn_bool(t.neg));
        return r;
    }
    }
    return phpn_bool(false);
}

/* BcMath\Number as an operand of + - * / % ** and of comparisons: BcMath\Number::__op() decides */
static PClass *number_cls;

static bool bc_op_hook(const char *op, Value a, Value b, Value *res) {
    if (!number_cls) number_cls = phpn_class_lookup("BcMath\\Number", 13, false);
    if (!number_cls) return false;
    Value obj;
    if (phpn_instanceof(a, number_cls)) obj = a;
    else if (phpn_instanceof(b, number_cls)) obj = b;
    else return false;
    Value args[3] = {phpn_str(op, strlen(op)), a, b};
    Value r = phpn_method_call_slow(obj, "__op", 4, NULL, number_cls, 3, args);
    if (r.t == T_NULL) return false;
    *res = r;
    return true;
}

__attribute__((constructor)) static void bc_register(void) { phpn_obj_op_hook = bc_op_hook; }
