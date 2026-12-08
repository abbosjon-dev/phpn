/* phpn: type checks (parameters, return, typed properties) — following PHP 8 rules.
 * In non-strict mode scalar values are coerced automatically ("5" -> int 5),
 * with declare(strict_types=1) only the int -> float widening is allowed. */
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
        return phpn_func_hook && phpn_func_hook(v.s->data, v.len);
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

/* does the value match the type directly (without coercion) */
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

/* scalar coercion in non-strict mode. true on success */
static bool coerce(Value v, const PType *t, bool strict, Value *out) {
    uint32_t m = t->mask;
    /* int -> float always (in strict mode too) */
    if (v.t == T_INT && (m & TY_FLOAT) && !(m & TY_INT)) { *out = phpn_float((double)v.i); return true; }
    if (strict) return false;
    if (v.t == T_NULL || v.t == T_ARRAY || v.t == T_RESOURCE || v.t == T_CLOSURE) return false;
    if (v.t == T_OBJECT) {
        if ((m & TY_STRING) && v.o->cls->tostring) { *out = phpn_obj_to_str(v); return true; }
        return false;
    }
    /* numeric strings */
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

/* Whether an object of a class matches a type depends only on the class (instanceof, __invoke), so the positive
 * answers are kept in a small direct-mapped cache: interface and parent-class parameter types (`Shape $s`, the
 * return type `static`) then cost one probe instead of walking the class and interface lists on every call. */
static struct { const PType *t; const PClass *c; } obj_type_ok[512];

static bool check(Value v, const PType *t, bool strict, Value *out) {
    if (v.t == T_OBJECT) {
        size_t i = (((uintptr_t)t >> 3) ^ ((uintptr_t)v.o->cls >> 4) * 31) & 511;
        if (obj_type_ok[i].t == t && obj_type_ok[i].c == v.o->cls) { *out = v; return true; }
        if (matches(v, t)) {
            obj_type_ok[i].t = t;
            obj_type_ok[i].c = v.o->cls;
            *out = v;
            return true;
        }
        return coerce(v, t, strict, out);
    }
    if (matches(v, t)) { *out = v; return true; }
    return coerce(v, t, strict, out);
}

/* For parameters, strict mode depends on the CALLING file (PHP rule).
 * At function entry phpn_line still points at the caller's statement. */
Value phpn_param_slow(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname) {
    (void)strict;
    unsigned loc = (unsigned)phpn_line;
    Value out;
    if (check(v, t, phpn_files_strict[PHPN_LOC_FILE(loc)], &out)) return out;
    if (pname)
        phpn_throwf(&cls_TypeError, "%s(): Argument #%d ($%s) must be of type %s, %s given, called in %s on line %u", fn, argn, pname,
                    t->name, phpn_type_name(v), phpn_files[PHPN_LOC_FILE(loc)], PHPN_LOC_LINE(loc));
    phpn_throwf(&cls_TypeError, "%s(): Argument #%d must be of type %s, %s given, called in %s on line %u", fn, argn,
                t->name, phpn_type_name(v), phpn_files[PHPN_LOC_FILE(loc)], PHPN_LOC_LINE(loc));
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
