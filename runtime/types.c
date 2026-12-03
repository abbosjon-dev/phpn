/* phpn: tur tekshiruvi (parametrlar, return, typed xossalar) — PHP 8 qoidalari bo'yicha.
 * Strict bo'lmagan rejimda skalyar qiymatlar avtomatik o'zgartiriladi ("5" -> int 5),
 * declare(strict_types=1) bo'lsa faqat int -> float kengaytirishga ruxsat beriladi. */
#include "phpn.h"

#include <math.h>
#include <stdio.h>
#include <strings.h>

extern PClass cls_Traversable, cls_Stringable;

bool phpn_is_callable_value(Value v) {
    if (v.t == T_CLOSURE) return true;
    if (v.t == T_OBJECT) return phpn_find_method(v.o->cls, "__invoke", 8) != NULL;
    if (v.t == T_STRING) {
        const char *dc = memmem(v.s->data, v.len, "::", 2);
        if (dc) {
            PClass *c = phpn_class_lookup(v.s->data, (size_t)(dc - v.s->data), false);
            return c && phpn_find_method(c, dc + 2, v.len - (size_t)(dc - v.s->data) - 2);
        }
        for (int i = 0; i < phpn_func_table_len; i++)
            if (strlen(phpn_func_table[i].name) == v.len && strncasecmp(phpn_func_table[i].name, v.s->data, v.len) == 0) return true;
        return false;
    }
    if (v.t == T_ARRAY && v.a->count == 2) {
        Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
        if (a && b && b->t == T_STRING) {
            PClass *c = a->t == T_OBJECT ? a->o->cls : (a->t == T_STRING ? phpn_class_lookup(a->s->data, a->len, false) : NULL);
            return c && phpn_find_method(c, b->s->data, b->len);
        }
    }
    return false;
}

/* qiymat turga to'g'ridan-to'g'ri mos keladimi (o'zgartirishsiz) */
static bool matches(Value v, const PType *t) {
    if (t->mask & TY_MIXED) return true;
    if (v.t == T_BOOL) {
        if (t->mask & TY_BOOL) return true;
        if (v.i ? (t->mask & TY_TRUE) : (t->mask & TY_FALSE)) return true;
        return false;
    }
    if (v.t != T_BOOL && v.t != T_OBJECT && (t->mask & (1u << v.t))) return true;
    if (v.t == T_OBJECT) {
        if (t->mask & (1u << T_OBJECT)) return true;
        for (int i = 0; i < t->ncls; i++)
            if (t->cls[i] && phpn_instanceof_cls(v.o->cls, t->cls[i])) return true;
        if (t->mask & TY_CALLABLE) return phpn_is_callable_value(v);
        return false;
    }
    if (v.t == T_CLOSURE && (t->mask & TY_CALLABLE)) return true;
    if ((t->mask & TY_CALLABLE) && (v.t == T_STRING || v.t == T_ARRAY)) return phpn_is_callable_value(v);
    return false;
}

/* strict bo'lmagan rejimda skalyar o'zgartirish. Muvaffaqiyatli bo'lsa true */
static bool coerce(Value v, const PType *t, bool strict, Value *out) {
    uint32_t m = t->mask;
    /* int -> float har doim (strict'da ham) */
    if (v.t == T_INT && (m & TY_FLOAT) && !(m & TY_INT)) { *out = phpn_float((double)v.i); return true; }
    if (strict) return false;
    if (v.t == T_NULL || v.t == T_ARRAY || v.t == T_RESOURCE || v.t == T_CLOSURE) return false;
    if (v.t == T_OBJECT) {
        if ((m & TY_STRING) && v.o->cls->tostring) { *out = phpn_obj_to_str(v); return true; }
        return false;
    }
    /* raqamli satrlar */
    if (v.t == T_STRING && (m & (TY_INT | TY_FLOAT))) {
        int64_t iv; double dv; bool tr;
        int k = phpn_numeric(v.s->data, v.len, &iv, &dv, &tr);
        if (k) {
            if (tr) phpn_warn("A non-numeric value encountered");
            if (k == T_INT && (m & TY_INT)) { *out = phpn_int(iv); return true; }
            if (m & TY_FLOAT) { *out = phpn_float(k == T_INT ? (double)iv : dv); return true; }
            if (k == T_FLOAT && (m & TY_INT) && isfinite(dv) && dv >= -9.2233720368547758e18 && dv < 9.2233720368547758e18) {
                if (dv != floor(dv) && !phpn_silence) fprintf(stderr, "PHP Deprecated:  Implicit conversion from float-string to int loses precision\n");
                *out = phpn_int((int64_t)dv);
                return true;
            }
        }
    }
    if (v.t == T_FLOAT && (m & TY_INT)) {
        if (isfinite(v.f) && v.f >= -9.2233720368547758e18 && v.f < 9.2233720368547758e18) {
            if (v.f != floor(v.f) && !phpn_silence) fprintf(stderr, "PHP Deprecated:  Implicit conversion from float %g to int loses precision\n", v.f);
            *out = phpn_int((int64_t)v.f);
            return true;
        }
        return false;
    }
    if (v.t == T_BOOL && (m & TY_INT)) { *out = phpn_int(v.i); return true; }
    if (v.t == T_BOOL && (m & TY_FLOAT)) { *out = phpn_float((double)v.i); return true; }
    if ((v.t == T_INT || v.t == T_FLOAT || v.t == T_BOOL) && (m & TY_STRING)) { *out = phpn_to_str(v); return true; }
    if ((v.t == T_INT || v.t == T_FLOAT || v.t == T_STRING) && (m & TY_BOOL)) { *out = phpn_bool(phpn_truthy(v)); return true; }
    return false;
}

static bool check(Value v, const PType *t, bool strict, Value *out) {
    if (matches(v, t)) { *out = v; return true; }
    return coerce(v, t, strict, out);
}

/* Parametrlar uchun strict rejim CHAQIRUVCHI faylga bog'liq (PHP qoidasi).
 * Funksiya boshida phpn_line hali chaqiruvchi statement'ni ko'rsatadi. */
Value phpn_param_slow(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname) {
    (void)strict;
    unsigned loc = (unsigned)phpn_line;
    Value out;
    if (check(v, t, phpn_files_strict[loc >> 24], &out)) return out;
    if (pname)
        phpn_throwf(&cls_TypeError, "%s(): Argument #%d ($%s) must be of type %s, %s given, called in %s on line %u", fn, argn, pname,
                    t->name, phpn_type_name(v), phpn_files[loc >> 24], loc & 0xFFFFFF);
    phpn_throwf(&cls_TypeError, "%s(): Argument #%d must be of type %s, %s given, called in %s on line %u", fn, argn,
                t->name, phpn_type_name(v), phpn_files[loc >> 24], loc & 0xFFFFFF);
}

Value phpn_ret_slow(Value v, const PType *t, bool strict, const char *fn) {
    Value out;
    if (check(v, t, strict, &out)) return out;
    phpn_throwf(&cls_TypeError, "%s(): Return value must be of type %s, %s returned", fn, t->name, phpn_type_name(v));
}

void phpn_ret_none(const PType *t, const char *fn) {
    phpn_throwf(&cls_TypeError, "%s(): Return value must be of type %s, none returned", fn, t->name);
}

void phpn_never_returned(const char *fn) {
    phpn_throwf(&cls_TypeError, "%s(): never-returning function must not implicitly return", fn);
}

Value phpn_prop_check(Value v, const PType *t, bool strict, const char *cls, const char *prop) {
    Value out;
    if (check(v, t, strict, &out)) return out;
    phpn_throwf(&cls_TypeError, "Cannot assign %s to property %s::$%s of type %s", phpn_type_name(v), cls, prop, t->name);
}
