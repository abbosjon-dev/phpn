/*
 * phpn runtime — PHP-sintaksisli tildan kompilyatsiya qilingan kod uchun
 * dinamik qiymatlar (Value), massivlar, satrlar va amallar.
 *
 * Qoidalar:
 *  - Satrlar o'zgarmas (immutable). Buferni bir nechta Value bo'lishishi mumkin;
 *    `.=` faqat buferning oxiri shu qiymatga tegishli bo'lsa joyida yoziladi.
 *  - Massivlar copy-on-write: `rc` (reference count) > 1 bo'lsa, yozishdan
 *    oldin nusxa olinadi (phpn_sep). Hozircha xotira bo'shatilmaydi (GC yo'q).
 */
#ifndef PHPN_H
#define PHPN_H

#ifdef _WIN32
#include "compat_win.h"
#else
#define PHPN_TM_GMTOFF(tm, t) ((tm).tm_gmtoff)
#define PHPN_TM_ZONE(tm) ((tm).tm_zone)
#endif
#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <string.h>
#include <setjmp.h>

enum { T_NULL = 0, T_BOOL, T_INT, T_FLOAT, T_STRING, T_ARRAY, T_CLOSURE, T_OBJECT, T_RESOURCE,
       T_UNDEF, /* ichki: qiymat berilmagan typed xossa / named args'da "standart qiymat" belgisi */
       T_REF    /* ichki: chaqiruvda havola (&) orqali uzatilgan argument (faqat argv ichida) */ };

typedef struct PBuf { size_t cap; size_t used; char data[]; } PBuf;
typedef struct PArr PArr;
typedef struct PClosure PClosure;
typedef struct PObj PObj;
typedef struct PClass PClass;
typedef struct PRes PRes;

typedef struct Value {
    uint32_t t;
    uint32_t len; /* faqat satrlar uchun */
    union { int64_t i; double f; PBuf *s; PArr *a; PClosure *c; PObj *o; PRes *r; struct Value *p; };
} Value;

/* o'chirilgan element: key.t == T_UNDEF (alohida maydon yo'q — element 40 bayt) */
typedef struct PEntry { Value key; Value val; uint64_t h; } PEntry;

struct PArr {
    int64_t rc;
    uint32_t used;  /* e[] da band qilingan joylar (o'chirilganlar bilan) */
    uint32_t count; /* tirik elementlar */
    uint32_t cap;
    uint32_t mask;  /* idx jadvali hajmi - 1 */
    bool packed;    /* kalitlar 0..used-1: idx yo'q, e[k] to'g'ridan-to'g'ri */
    uint32_t *idx;  /* 0 = bo'sh, aks holda entry indeksi + 1 */
    PEntry *e;
    int64_t next_index;
};

typedef Value (*PCallFn)(PClosure *self, int argc, Value *argv);
struct PClosure {
    PCallFn fn;
    const char *name;
    Value this_;     /* metod ichida yaratilgan closure uchun $this */
    PClass *scope;   /* ko'rinish (visibility) tekshiruvi uchun klass */
    PClass *called;  /* static:: uchun */
    int n;
    Value cap[];
};

/* ---------- resurslar (fayl oqimlari) ---------- */
#include <stdio.h>
struct PRes { uint32_t id; int kind; FILE *fp; bool closed; bool is_std; FILE *wfp; int fd; };
enum { RES_STREAM = 1, RES_SOCKET, RES_SERVER };
/* runtime/net.c: socketdan o'qish (PHP kabi: mavjud baytlar, to'ldirishni kutmaydi) */
size_t phpn_sock_read(PRes *r, char *buf, size_t n);
Value phpn_res_new(FILE *fp, bool is_std);
Value phpn_res_stdin(void);
Value phpn_res_stdout(void);
Value phpn_res_stderr(void);

/* ---------- klasslar va obyektlar ---------- */
enum { VIS_PUBLIC = 1, VIS_PROTECTED = 2, VIS_PRIVATE = 4 };
enum { CLS_ABSTRACT = 1, CLS_INTERFACE = 2, CLS_FINAL = 4, CLS_ENUM = 8, CLS_TRAIT = 16, CLS_HIDDEN_PROPS = 32 };

typedef Value (*PMethodFn)(Value self, PClass *called, int argc, Value *argv);
/* tur deskriptori (runtime/types.c) */
enum { TY_NULL = 1u << T_NULL, TY_BOOL = 1u << T_BOOL, TY_INT = 1u << T_INT, TY_FLOAT = 1u << T_FLOAT, TY_STRING = 1u << T_STRING,
       TY_ARRAY = 1u << T_ARRAY, TY_CLOSURE = 1u << T_CLOSURE, TY_OBJECT = 1u << T_OBJECT, TY_RESOURCE = 1u << T_RESOURCE,
       TY_FALSE = 1u << 16, TY_TRUE = 1u << 17, TY_CALLABLE = 1u << 18, TY_MIXED = 1u << 20 };
typedef struct PType { uint32_t mask; int ncls; PClass *const *cls; const char *name; } PType;

typedef struct { const char *name; uint32_t len; int vis; PClass *decl; bool readonly; const char *type; const PType *ty; bool strict; } PPropInfo;
typedef struct { const char *name; PMethodFn fn; int vis; PClass *decl; bool is_static; bool is_abstract; } PMethodInfo;
typedef struct { const char *name; Value *slot; int vis; PClass *decl; } PStaticInfo;
typedef struct { const char *name; Value (*get)(void); int vis; PClass *decl; } PConstInfo;

struct PClass {
    const char *name;
    PClass *parent;
    PClass **ifaces; int n_ifaces;          /* barcha interfeyslar (meros bilan) */
    const PPropInfo *props; int n_props;    /* instance xossalar, tartib = slot */
    void (*init_props)(Value *props);
    const PMethodInfo *methods; int n_methods;
    const PStaticInfo *statics; int n_statics;
    const PConstInfo *consts; int n_consts;
    PMethodFn ctor;
    PMethodFn tostring;
    PMethodFn clone_hook;
    int flags;
    PMethodFn dtor;
};

struct PObj { PClass *cls; uint32_t id; PArr *dyn; Value props[]; };

typedef struct { PClass *cls; int slot; } PPropCache;
typedef struct { PClass *cls; const PMethodInfo *m; } PMethodCache;

typedef struct { const char *name; PClass *cls; } PClassEntry;
extern const PClassEntry phpn_class_table[];
extern const int phpn_class_table_len;

/* prelude'dagi standart klasslar (generatsiya qilingan kodda aniqlanadi) */
extern PClass cls_Throwable, cls_Exception, cls_Error, cls_TypeError, cls_ValueError, cls_ArithmeticError,
    cls_DivisionByZeroError, cls_ArgumentCountError, cls_UnhandledMatchError, cls_JsonException, cls_stdClass;

static inline Value phpn_obj_value(PObj *o) { Value v; v.t = T_OBJECT; v.len = 0; v.o = o; return v; }
Value phpn_new(PClass *c);
Value phpn_enum_case_new(PClass *c);
Value phpn_enum_arg(Value v, bool int_backed, const char *fn);
__attribute__((noreturn)) void phpn_enum_from_fail(Value v, const char *enum_name);
const PMethodInfo *phpn_find_method(PClass *c, const char *name, size_t len);
Value phpn_prop_get(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
Value phpn_prop_get_quiet(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
Value *phpn_prop_w(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
Value phpn_prop_assign(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, Value v);
bool phpn_prop_isset(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
void phpn_prop_unset(Value obj, const char *name, uint32_t len, PClass *scope);
Value phpn_method_call(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv);
Value phpn_static_call(PClass *cls, const char *name, uint32_t len, PClass *scope, Value this_, int argc, Value *argv);
Value *phpn_static_prop(PClass *cls, const char *name, PClass *scope);
Value phpn_class_const(PClass *cls, const char *name);
bool phpn_instanceof_cls(PClass *c, PClass *target);
static inline bool phpn_instanceof(Value v, PClass *target) { return v.t == T_OBJECT && phpn_instanceof_cls(v.o->cls, target); }
PClass *phpn_class_lookup(const char *name, size_t len, bool fatal);
PClass *phpn_class_of_value(Value v);
Value phpn_clone(Value v);
Value phpn_obj_to_str(Value v);
Value phpn_class_name(PClass *c);

Value phpn_get_object_vars(Value obj, PClass *scope);
void phpn_escape(void *p);
__attribute__((noreturn)) void phpn_slot_undef(Value obj, int slot);
static inline Value phpn_slot_get(Value obj, int slot) {
    Value v = obj.o->props[slot];
    if (__builtin_expect(v.t == T_UNDEF, 0)) phpn_slot_undef(obj, slot);
    return v;
}
static inline Value phpn_slot_get_quiet(Value obj, int slot) {
    Value v = obj.o->props[slot];
    if (v.t == T_UNDEF) { v.t = T_NULL; v.len = 0; v.i = 0; }
    return v;
}

/* ---------- foreach iteratsiyasi (massiv, obyekt, Iterator) ---------- */
typedef struct { int kind; PArr *a; uint32_t i; Value obj; bool started; } PIter;
void phpn_iter_begin(PIter *it, Value v, PClass *scope);
bool phpn_iter_next_obj(PIter *it, Value *k, Value *v);
bool phpn_gen_iter_next(PIter *it, Value *k, Value *v);
static inline bool phpn_iter_next(PIter *it, Value *k, Value *v) {
    if (it->kind == 1) {
        PArr *a = it->a;
        while (it->i < a->used) {
            PEntry *e = &a->e[it->i++];
            if ((e->key.t != T_UNDEF)) { *k = e->key; *v = e->val; return true; }
        }
        return false;
    }
    if (it->kind == 2) return phpn_iter_next_obj(it, k, v);
    if (it->kind == 3) return phpn_gen_iter_next(it, k, v);
    return false;
}
static inline void phpn_iter_end(PIter *it) { if (it->kind == 1 && it->a->rc > 1) it->a->rc--; }

/* ---------- generatorlar (runtime/gen.c) ---------- */
typedef struct PGen {
    void *sp, *caller_sp;
    char *stack, *stack_top;
    struct PGen *caller_gen;
    struct PTry *try_top;
    int state;
    bool has_exc, throw_in, moved, scanned;
    Value (*body)(struct PGen *g);
    Value this_;
    PClass *called;
    PClosure *closure;
    int argc;
    Value *argv;
    Value cur_key, cur_val, sent, retval, exception, pending_throw, obj;
    int64_t largest_key;
    const struct PFnInfo_ *fi; /* stack trace uchun: generator funksiyasi */
} PGen;
extern PGen *phpn_cur_gen;
extern PGen **phpn_gens;
extern size_t phpn_n_gens;
extern PClass cls_Generator;
Value phpn_gen_new(Value (*body)(PGen *), int argc, Value *argv, Value this_, PClass *called, PClosure *closure);
Value phpn_gen_yield(PGen *g, Value key, Value val);
Value phpn_gen_yield_auto(PGen *g, Value val);
Value phpn_gen_yield_from(PGen *g, Value src);

/* ---------- tur tekshiruvi ---------- */
Value phpn_param_slow(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname);
Value phpn_ret_slow(Value v, const PType *t, bool strict, const char *fn);
__attribute__((noreturn)) void phpn_ret_none(const PType *t, const char *fn);
__attribute__((noreturn)) void phpn_never_returned(const char *fn);
Value phpn_prop_check(Value v, const PType *t, bool strict, const char *cls, const char *prop);
bool phpn_is_callable_value(Value v);
static inline Value phpn_param(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname) {
    if (v.t != T_OBJECT && v.t != T_BOOL && (t->mask & (1u << v.t))) return v;
    return phpn_param_slow(v, t, strict, fn, argn, pname);
}
static inline Value phpn_ret(Value v, const PType *t, bool strict, const char *fn) {
    if (v.t != T_OBJECT && v.t != T_BOOL && (t->mask & (1u << v.t))) return v;
    return phpn_ret_slow(v, t, strict, fn);
}

/* ---------- exception'lar ---------- */
#include <setjmp.h>
extern int phpn_line;
extern int phpn_silence; /* @ operatori: > 0 bo'lsa ogohlantirishlar chiqmaydi */
/* setjmp/longjmp: Windows'da (mingw) SEH unwind'siz variant — generator steklari orasida sakrash uchun */
#ifdef _WIN32
#define PHPN_SETJMP(b) _setjmp((b), NULL)
#define PHPN_LONGJMP(b, v) longjmp((b), (v))
#else
#define PHPN_SETJMP(b) _setjmp(b)
#define PHPN_LONGJMP(b, v) _longjmp((b), (v))
#endif
typedef struct PTry { jmp_buf jb; struct PTry *prev; int depth; int silence; } PTry;
/* Chaqiruvlar steki (stack trace uchun): har bir PHP funksiya/metod kirishda frame qo'shadi */
typedef struct PFnInfo_ { const char *fn, *cls, *type; } PFnInfo;
typedef struct { const PFnInfo *fi; int line; } PFrame;
#define PHPN_MAX_DEPTH 100000
extern PFrame phpn_frames[PHPN_MAX_DEPTH];
extern int phpn_depth;
__attribute__((noreturn)) void phpn_depth_overflow(void);
static inline int phpn_frame_push(const PFnInfo *fi, int line) {
    int d = phpn_depth;
    if (__builtin_expect(d >= PHPN_MAX_DEPTH, 0)) phpn_depth_overflow();
    phpn_frames[d].fi = fi;
    phpn_frames[d].line = line;
    phpn_depth = d + 1;
    return d;
}
static inline void phpn_frame_pop(int *d) { phpn_depth = *d; phpn_line = phpn_frames[*d].line; }
#define PHPN_FRAME(fi) int phpn_fr_ __attribute__((cleanup(phpn_frame_pop))) = phpn_frame_push(fi, phpn_line)
#define PHPN_TRY(tr) do { (tr).prev = phpn_try_top; (tr).depth = phpn_depth; (tr).silence = phpn_silence; phpn_try_top = &(tr); } while (0)
Value phpn_build_trace(void);
extern PTry *phpn_try_top;
extern Value phpn_exception;
extern int phpn_line;
extern const char *phpn_file;
extern const char *const phpn_files[]; /* generatsiya qilinadi; phpn_line = fayl<<24 | qator */
extern const bool phpn_files_strict[];  /* declare(strict_types=1) */
__attribute__((noreturn)) void phpn_throw(Value ex);
__attribute__((noreturn)) void phpn_throwf(PClass *cls, const char *fmt, ...);

typedef struct { const char *name; PCallFn fn; } PFuncEntry;
/* Kompilyator tomonidan generatsiya qilinadi */
extern const PFuncEntry phpn_func_table[];
extern const int phpn_func_table_len;

/* ---------- konstruktorlar ---------- */
static inline Value phpn_null(void) { Value v; v.t = T_NULL; v.len = 0; v.i = 0; return v; }
static inline Value phpn_bool(bool b) { Value v; v.t = T_BOOL; v.len = 0; v.i = b ? 1 : 0; return v; }
static inline Value phpn_int(int64_t i) { Value v; v.t = T_INT; v.len = 0; v.i = i; return v; }
static inline Value phpn_float(double f) { Value v; v.t = T_FLOAT; v.len = 0; v.f = f; return v; }
#define PHPN_NULL phpn_null()

/* ---------- xotira (runtime/gc.c) ---------- */
void *phpn_alloc(size_t n);          /* ichi skanerlanadigan, nollangan blok */
void *phpn_alloc_atomic(size_t n);   /* ichida ko'rsatkich yo'q (satrlar va h.k.) */
void *phpn_realloc(void *p, size_t n);
void phpn_free(void *p);
void phpn_gc_init(void);
void phpn_gc_add_root(void *p, size_t n);
void phpn_gc_collect(void);
void phpn_gc_shutdown(void);
void phpn_gc_register_finalizer(PObj *o);
void phpn_run_dtors(void);
size_t phpn_gc_live(void);
size_t phpn_gc_peak(void);
void phpn_gc_enable(bool on);
bool phpn_gc_enabled(void);
extern size_t phpn_gc_freed_last;
extern volatile int phpn_dtor_pending;
extern void *phpn_gc_stack_bottom_hint;
extern int phpn_line;
/* har bir statement boshida: qator raqami va kutilayotgan __destruct'lar */
#define PHPN_STMT(l) do { phpn_line = (l); if (__builtin_expect(phpn_dtor_pending, 0)) phpn_run_dtors(); } while (0)

Value phpn_str(const char *s, size_t n);
Value phpn_str_cstr(const char *s);
Value phpn_str_alloc(size_t n, char **out); /* uzunligi n bo'lgan yozsa bo'ladigan satr */
static inline const char *phpn_sdata(Value v) { return v.s->data; }

/* ---------- massivlar ---------- */
PArr *phpn_arr_new(uint32_t cap);
Value phpn_arr(uint32_t cap);
static inline Value phpn_arr_value(PArr *a) { Value v; v.t = T_ARRAY; v.len = 0; v.a = a; return v; }
PArr *phpn_arr_dup(PArr *a);
Value *phpn_arr_lookup(PArr *a, Value key);
Value *phpn_arr_slot(PArr *a, Value key);
void phpn_arr_set(PArr *a, Value key, Value val);
void phpn_arr_push(PArr *a, Value val);
bool phpn_arr_del(PArr *a, Value key);
Value phpn_key_norm(Value k);

/* literal quruvchilar */
void phpn_lit_set(Value *arr, Value key, Value val);
void phpn_lit_push(Value *arr, Value val);
void phpn_lit_spread(Value *arr, Value src);
void phpn_args_spread(Value *arr, Value src);
/* nomli argumentlar variadic parametrga: massiv len maydonida shu belgi bilan uzatiladi */
#define PHPN_NAMED_BAG 0x4E414D45u
void phpn_variadic_push(Value *arr, Value v);
Value *phpn_args_buf(Value arr);

/* ---------- havolalar (&) ---------- */
Value *phpn_box(void);                            /* havola uchun yangi "quti" */
static inline Value phpn_mkref(Value *p) { Value v; v.t = T_REF; v.len = 0; v.p = p; return v; }
static inline Value phpn_deref(Value v) { return v.t == T_REF ? *v.p : v; }
/* argv[i] dan havola parametri: T_REF bo'lsa chaqiruvchining xotirasi, aks holda argv'ning o'zi */
Value *phpn_ref_arg(int argc, Value *argv, int i);
Value phpn_closure_from_callable(Value callable);

/* copy-on-write */
static inline Value phpn_copy(Value v) { if (v.t == T_ARRAY) v.a->rc++; return v; }
static inline void phpn_sep(Value *v) {
    if (v->t == T_ARRAY && v->a->rc > 1) { v->a->rc--; v->a = phpn_arr_dup(v->a); }
}
static inline Value phpn_assign(Value *dst, Value v) {
    if (dst->t == T_ARRAY && dst->a->rc > 1) dst->a->rc--;
    *dst = v;
    return v;
}

/* indeks bilan ishlash */
Value phpn_dim_get_slow(Value base, Value key);
/* $a[$i] o'qish: packed massiv + int kalit uchun inline yo'l */
static inline Value phpn_dim_get(Value base, Value key) {
    if (base.t == T_ARRAY && key.t == T_INT && base.a->packed && (uint64_t)key.i < base.a->used) return base.a->e[key.i].val;
    return phpn_dim_get_slow(base, key);
}
Value phpn_dim_get_quiet(Value base, Value key);
Value *phpn_dim_w_slow(Value *base, Value key);
Value phpn_dim_assign_slow(Value *base, Value key, Value v, bool append);
Value *phpn_dim_append_w_slow(Value *base);
/* $a[$i] = v: packed, nusxa olish shart bo'lmagan massiv uchun inline */
static inline Value *phpn_dim_w(Value *base, Value key) {
    if (base->t == T_ARRAY && key.t == T_INT) {
        PArr *a = base->a;
        if (a->packed && a->rc == 1 && (uint64_t)key.i < a->used) return &a->e[key.i].val;
    }
    return phpn_dim_w_slow(base, key);
}
/* $a[] = v: packed massiv oxiriga, joy bo'lsa inline */
static inline Value *phpn_dim_append_w(Value *base) {
    if (base->t == T_ARRAY) {
        PArr *a = base->a;
        if (a->packed && a->rc == 1 && a->used < a->cap && (int64_t)a->used == (a->next_index == INT64_MIN ? 0 : a->next_index)) {
            PEntry *e = &a->e[a->used];
            e->key = phpn_int(a->used);
            e->val = phpn_null();
            e->h = 0;
            a->used++;
            a->count++;
            a->next_index = a->used;
            return &e->val;
        }
    }
    return phpn_dim_append_w_slow(base);
}
/* $x[k] = v / $x[] = v (massiv yoki ArrayAccess obyekt) */
static inline Value phpn_dim_assign(Value *base, Value key, Value v) {
    if (base->t != T_OBJECT) return phpn_assign(phpn_dim_w(base, key), v);
    return phpn_dim_assign_slow(base, key, v, false);
}
static inline Value phpn_dim_append_assign(Value *base, Value v) {
    if (base->t != T_OBJECT) return phpn_assign(phpn_dim_append_w(base), v);
    return phpn_dim_assign_slow(base, PHPN_NULL, v, true);
}
bool phpn_isset_dim(Value base, Value key);
void phpn_unset_dim(Value *base, Value key);

/* ---------- konvertatsiyalar ---------- */
bool phpn_truthy_slow(Value v);
static inline bool phpn_truthy(Value v) {
    switch (v.t) {
    case T_NULL: return false;
    case T_BOOL: case T_INT: return v.i != 0;
    case T_FLOAT: return v.f != 0.0;
    default: return phpn_truthy_slow(v);
    }
}
int64_t phpn_to_int(Value v);
double phpn_to_float(Value v);
Value phpn_to_str(Value v);
Value phpn_to_number(Value v, const char *op, Value other, bool left);
int phpn_numeric(const char *s, size_t n, int64_t *iv, double *dv, bool *trailing);
const char *phpn_type_name(Value v);
size_t phpn_fmt_double(char *buf, double d, int precision);
size_t phpn_fmt_int(char *buf, int64_t v);

/* ---------- amallar ---------- */
Value phpn_add_slow(Value a, Value b);
Value phpn_sub_slow(Value a, Value b);
Value phpn_mul_slow(Value a, Value b);
/* Tezkor yo'llar: int/int (to'lib ketsa — float, PHP kabi) va float/float, float/int aralash */
#define PHPN_FAST_FLOAT(a, b, op)                                                         \
    if (a.t == T_FLOAT && b.t == T_FLOAT) return phpn_float(a.f op b.f);                  \
    if (a.t == T_FLOAT && b.t == T_INT) return phpn_float(a.f op (double)b.i);            \
    if (a.t == T_INT && b.t == T_FLOAT) return phpn_float((double)a.i op b.f);
static inline Value phpn_add(Value a, Value b) {
    int64_t r;
    if (__builtin_expect(a.t == T_INT && b.t == T_INT, 1)) {
        if (!__builtin_add_overflow(a.i, b.i, &r)) return phpn_int(r);
        return phpn_float((double)a.i + (double)b.i);
    }
    PHPN_FAST_FLOAT(a, b, +)
    return phpn_add_slow(a, b);
}
static inline Value phpn_sub(Value a, Value b) {
    int64_t r;
    if (__builtin_expect(a.t == T_INT && b.t == T_INT, 1)) {
        if (!__builtin_sub_overflow(a.i, b.i, &r)) return phpn_int(r);
        return phpn_float((double)a.i - (double)b.i);
    }
    PHPN_FAST_FLOAT(a, b, -)
    return phpn_sub_slow(a, b);
}
static inline Value phpn_mul(Value a, Value b) {
    int64_t r;
    if (__builtin_expect(a.t == T_INT && b.t == T_INT, 1)) {
        if (!__builtin_mul_overflow(a.i, b.i, &r)) return phpn_int(r);
        return phpn_float((double)a.i * (double)b.i);
    }
    PHPN_FAST_FLOAT(a, b, *)
    return phpn_mul_slow(a, b);
}
Value phpn_div_slow(Value a, Value b);
static inline Value phpn_div(Value a, Value b) {
    if (a.t == T_FLOAT && b.t == T_FLOAT && b.f != 0) return phpn_float(a.f / b.f);
    if (a.t == T_FLOAT && b.t == T_INT && b.i != 0) return phpn_float(a.f / (double)b.i);
    if (a.t == T_INT && b.t == T_INT && b.i != 0 && b.i != -1 && a.i % b.i == 0) return phpn_int(a.i / b.i);
    return phpn_div_slow(a, b);
}
Value phpn_mod_slow(Value a, Value b);
static inline Value phpn_mod(Value a, Value b) {
    if (a.t == T_INT && b.t == T_INT && b.i > 0) return phpn_int(a.i % b.i);
    return phpn_mod_slow(a, b);
}
Value phpn_pow(Value a, Value b);
Value phpn_neg(Value a);
Value phpn_plus(Value a);
Value phpn_band_slow(Value a, Value b);
Value phpn_bor_slow(Value a, Value b);
Value phpn_bxor_slow(Value a, Value b);
Value phpn_bnot(Value a);
Value phpn_shl_slow(Value a, Value b);
Value phpn_shr_slow(Value a, Value b);
static inline Value phpn_band(Value a, Value b) { return a.t == T_INT && b.t == T_INT ? phpn_int(a.i & b.i) : phpn_band_slow(a, b); }
static inline Value phpn_bor(Value a, Value b) { return a.t == T_INT && b.t == T_INT ? phpn_int(a.i | b.i) : phpn_bor_slow(a, b); }
static inline Value phpn_bxor(Value a, Value b) { return a.t == T_INT && b.t == T_INT ? phpn_int(a.i ^ b.i) : phpn_bxor_slow(a, b); }
static inline Value phpn_shl(Value a, Value b) {
    return a.t == T_INT && b.t == T_INT && b.i >= 0 && b.i < 64 ? phpn_int((int64_t)((uint64_t)a.i << b.i)) : phpn_shl_slow(a, b);
}
static inline Value phpn_shr(Value a, Value b) {
    return a.t == T_INT && b.t == T_INT && b.i >= 0 && b.i < 64 ? phpn_int(a.i >> b.i) : phpn_shr_slow(a, b);
}
Value phpn_inc_slow(Value a);
Value phpn_dec_slow(Value a);
static inline Value phpn_inc(Value a) {
    if (a.t == T_INT && a.i != INT64_MAX) return phpn_int(a.i + 1);
    if (a.t == T_FLOAT) return phpn_float(a.f + 1);
    return phpn_inc_slow(a);
}
static inline Value phpn_dec(Value a) {
    if (a.t == T_INT && a.i != INT64_MIN) return phpn_int(a.i - 1);
    if (a.t == T_FLOAT) return phpn_float(a.f - 1);
    return phpn_dec_slow(a);
}

/* ---- tur chiqarish (type inference) uchun: o'ralmagan int64_t / double amallari ---- */
__attribute__((noreturn)) void phpn_err_mod_zero(void);
__attribute__((noreturn)) void phpn_err_div_zero(void);
__attribute__((noreturn)) void phpn_err_shift_neg(void);
__attribute__((noreturn)) void phpn_err_intdiv_min(void);
static inline double phpn_tof(Value v) { return v.t == T_FLOAT ? v.f : v.t == T_INT ? (double)v.i : phpn_to_float(v); }
static inline Value phpn_add_ii(int64_t a, int64_t b) {
    int64_t r;
    return __builtin_add_overflow(a, b, &r) ? phpn_float((double)a + (double)b) : phpn_int(r);
}
static inline Value phpn_sub_ii(int64_t a, int64_t b) {
    int64_t r;
    return __builtin_sub_overflow(a, b, &r) ? phpn_float((double)a - (double)b) : phpn_int(r);
}
static inline Value phpn_mul_ii(int64_t a, int64_t b) {
    int64_t r;
    return __builtin_mul_overflow(a, b, &r) ? phpn_float((double)a * (double)b) : phpn_int(r);
}
static inline int64_t phpn_mod_ii(int64_t a, int64_t b) {
    if (__builtin_expect(b == 0, 0)) phpn_err_mod_zero();
    return b == -1 ? 0 : a % b;
}
static inline double phpn_div_ff(double a, double b) {
    if (__builtin_expect(b == 0, 0)) phpn_err_div_zero();
    return a / b;
}
static inline int64_t phpn_intdiv_ii(int64_t a, int64_t b) {
    if (__builtin_expect(b == 0, 0)) phpn_err_div_zero();
    if (__builtin_expect(a == INT64_MIN && b == -1, 0)) phpn_err_intdiv_min();
    return a / b;
}
static inline int64_t phpn_shl_ii(int64_t a, int64_t b) {
    if (__builtin_expect(b < 0, 0)) phpn_err_shift_neg();
    return b >= 64 ? 0 : (int64_t)((uint64_t)a << b);
}
static inline int64_t phpn_shr_ii(int64_t a, int64_t b) {
    if (__builtin_expect(b < 0, 0)) phpn_err_shift_neg();
    return b >= 64 ? (a < 0 ? -1 : 0) : a >> b;
}

Value phpn_concat(Value a, Value b);
Value phpn_concat_n(int n, Value *parts);
Value phpn_concat_assign(Value *dst, Value b);

int phpn_cmp_slow(Value a, Value b);
static inline int phpn_cmp(Value a, Value b) {
    if (a.t == T_INT && b.t == T_INT) return (a.i > b.i) - (a.i < b.i);
    /* float: PHP'dagi ZEND_THREEWAY_COMPARE — NAN bilan natija 1 (< <= > >= hammasi false) */
    if (a.t == T_FLOAT && b.t == T_FLOAT) return a.f == b.f ? 0 : (a.f < b.f ? -1 : 1);
    if (a.t == T_FLOAT && b.t == T_INT) { double y = (double)b.i; return a.f == y ? 0 : (a.f < y ? -1 : 1); }
    if (a.t == T_INT && b.t == T_FLOAT) { double x = (double)a.i; return x == b.f ? 0 : (x < b.f ? -1 : 1); }
    return phpn_cmp_slow(a, b);
}
bool phpn_loose_eq_slow(Value a, Value b);
static inline bool phpn_loose_eq(Value a, Value b) {
    if (a.t == T_INT && b.t == T_INT) return a.i == b.i;
    return phpn_loose_eq_slow(a, b);
}
bool phpn_strict_eq(Value a, Value b);

Value phpn_cast(Value v, int type);

/* ---------- chaqiriladigan qiymatlar ---------- */
Value phpn_closure_new(PCallFn fn, const char *name, int n, Value *caps);
Value phpn_closure_bound(PCallFn fn, Value this_, PClass *scope, PClass *called, int n, Value *caps);
typedef struct { PCallFn fn; PClosure *self; const PMethodInfo *m; Value this_; PClass *called; } PCallable;
PCallable phpn_resolve_callable(Value v);
static inline Value phpn_invoke(PCallable c, int argc, Value *argv) { return c.m ? c.m->fn(c.this_, c.called, argc, argv) : c.fn(c.self, argc, argv); }
Value phpn_call_value(Value callee, int argc, Value *argv);
void phpn_argc_check(const char *fname, int argc, int min, int max);

/* ---------- I/O va xatolar ---------- */
void phpn_echo(Value v);
void phpn_write(const char *s, size_t n);
__attribute__((noreturn)) void phpn_fatal(const char *fmt, ...);
__attribute__((noreturn)) void phpn_exit(Value v);
/* jarayonni tugatish; kutubxona rejimida (Android) chaqiruvchiga longjmp bilan qaytadi */
__attribute__((noreturn)) void phpn_terminate(int code);
extern jmp_buf *phpn_exit_jmp;
extern int phpn_exit_code;
void phpn_warn(const char *fmt, ...);
void phpn_init(int argc, char **argv);
Value phpn_argv_value(void);
__attribute__((noreturn)) void phpn_match_error(Value v);
void phpn_shutdown(void);

/* ---------- debug chiqarish ---------- */
void phpn_var_dump(Value v, int level);
void phpn_print_r(Value v, int indent, Value *out);
void phpn_obj_props_each(Value obj, PClass *scope, bool all, void (*cb)(void *ctx, Value key, Value val, int vis, PClass *decl), void *ctx);

/* builtin funksiya prototipi */
#define PHPN_BUILTIN(name) Value phpn_b_##name(PClosure *self_, int argc, Value *argv)
#define PHPN_BUILTIN_REF(name) Value phpn_br_##name(Value *ref, int argc, Value *argv)

#endif
