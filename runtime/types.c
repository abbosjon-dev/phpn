/* phpn: type checks (parameters, return, typed properties) — following PHP 8 rules.
 * In non-strict mode scalar values are coerced automatically ("5" -> int 5),
 * with declare(strict_types=1) only the int -> float widening is allowed. */
#include "phpn.h"

#include <math.h>
#include <stdio.h>
#include <strings.h>

extern PClass cls_Traversable, cls_Stringable;

/* a method that can be called: an abstract one cannot (is_callable(['AbstractClass', 'm']) is false); a missing one
 * through __callStatic, or __call when there is an object (obj) */
static bool callable_method(PClass *c, const char *m, size_t n, bool obj) {
    const PMethodInfo *mi = c ? phpn_find_method(c, m, n) : NULL;
    if (mi && !phpn_method_visible(mi)) mi = NULL; /* (inaccessible: only __call / __callStatic can answer) */
    if (!mi) return c && ((obj && phpn_find_method(c, "__call", 6)) || phpn_find_method(c, "__callStatic", 12));
    return !mi->is_abstract;
}

bool phpn_is_callable_value(Value v) {
    if (v.t == T_CLOSURE) return true;
    {
        PClass *sc; Value st; const char *sm; size_t smn;
        if (v.t != T_OBJECT && phpn_callable_special(v, true, &sc, &st, &sm, &smn)) return sc && callable_method(sc, sm, smn, st.t == T_OBJECT);
    }
    if (v.t == T_OBJECT) return phpn_find_method(v.o->cls, "__invoke", 8) != NULL;
    if (v.t == T_STRING) {
        const char *dc = memmem(v.s->data, v.len, "::", 2);
        if (dc) {
            PClass *c = phpn_class_lookup(v.s->data, (size_t)(dc - v.s->data), false);
            return callable_method(c, dc + 2, v.len - (size_t)(dc - v.s->data) - 2, false);
        }
        if (phpn_no_dynamic_call(v.s->data, v.len)) return true; /* Error when called */
        for (int i = 0; i < phpn_func_table_len; i++)
            if (strlen(phpn_func_table[i].name) == v.len && strncasecmp(phpn_func_table[i].name, v.s->data, v.len) == 0) return true;
        return phpn_func_hook && phpn_func_hook(v.s->data, v.len);
    }
    if (v.t == T_ARRAY && v.a->count == 2) {
        Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
        if (a && b && b->t == T_STRING) {
            if (a->t == T_CLOSURE) return b->len == 8 && strncasecmp(b->s->data, "__invoke", 8) == 0;
            PClass *c = a->t == T_OBJECT ? a->o->cls : (a->t == T_STRING ? phpn_class_lookup(a->s->data, a->len, false) : NULL);
            return callable_method(c, b->s->data, b->len, a->t == T_OBJECT);
        }
    }
    return false;
}

/* why a value is not callable, as PHP's "must be a valid callback, ..." says it */
static void callable_why(Value v, char *why, size_t n) {
    if (v.t == T_STRING) {
        const char *dc = memmem(v.s->data, v.len, "::", 2);
        if (dc) {
            int cl = (int)(dc - v.s->data);
            PClass *c = phpn_class_lookup(v.s->data, (size_t)cl, false);
            if (!c) snprintf(why, n, "class \"%.*s\" not found", cl, v.s->data);
            else snprintf(why, n, "class %s does not have a method \"%.*s\"", c->name, (int)(v.len - (size_t)cl - 2), dc + 2);
            return;
        }
        snprintf(why, n, "function \"%.*s\" not found or invalid function name", (int)(v.len > 200 ? 200 : v.len), v.s->data);
        return;
    }
    if (v.t == T_ARRAY) {
        Value *a = phpn_arr_lookup(v.a, phpn_int(0)), *b = phpn_arr_lookup(v.a, phpn_int(1));
        if (v.a->count != 2 || !a || !b) { snprintf(why, n, "array callback must have exactly two members"); return; }
        Value av = phpn_deref(*a), bv = phpn_deref(*b);
        if (av.t != T_STRING && av.t != T_OBJECT) { snprintf(why, n, "first array member is not a valid class name or object"); return; }
        if (bv.t != T_STRING) { snprintf(why, n, "second array member is not a valid method"); return; }
        PClass *c = av.t == T_OBJECT ? av.o->cls : phpn_class_lookup(av.s->data, av.len, false);
        if (!c) { snprintf(why, n, "class \"%.*s\" not found", (int)av.len, av.s->data); return; }
        snprintf(why, n, "class %s does not have a method \"%.*s\"", c->name, (int)bv.len, bv.s->data);
        return;
    }
    snprintf(why, n, "no array or string given");
}

/* a function result passed to a by-reference parameter of a builtin (next(f())): PHP's notice, after the call */
Value phpn_byref_notice(Value v) {
    phpn_error(8, "Only variables should be passed by reference");
    return v;
}

/* a builtin's callable parameter (codegen wraps the argument): TypeError when the value cannot be called */
Value phpn_bcb(Value v, bool nullable, const char *fn, int argn, const char *pname) {
    if (v.t == T_CLOSURE || (v.t == T_NULL && nullable)) return v;
    {   /* self::m and the like: checked without the deprecation, which the call itself raises */
        PClass *sc; Value st; const char *sm; size_t smn;
        if (v.t != T_OBJECT && phpn_callable_special(v, false, &sc, &st, &sm, &smn) && sc && phpn_find_method(sc, sm, smn)) return v;
    }
    if (phpn_is_callable_value(v)) return v;
    char why[300];
    callable_why(v, why, sizeof why);
    phpn_throwf(&cls_TypeError, "%s(): Argument #%d ($%s) must be a valid callback%s, %s", fn, argn, pname, nullable ? " or null" : "", why);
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
        if (k && tr) return false; /* "12abc": PHP 8 rejects a leading-numeric string for a parameter (TypeError) */
        if (k) {
            if (k == T_INT && (m & TY_INT)) { *out = phpn_int(iv); return true; }
            if (m & TY_FLOAT) { *out = phpn_float(k == T_INT ? (double)iv : dv); return true; }
            if (k == T_FLOAT && (m & TY_INT) && isfinite(dv) && dv >= -9.2233720368547758e18 && dv < 9.2233720368547758e18) {
                if (dv != floor(dv)) {
                    char m[160];
                    snprintf(m, sizeof m, "Implicit conversion from float-string \"%.*s\" to int loses precision", (int)(v.len > 64 ? 64 : v.len), v.s->data);
                    phpn_error(8192, m);
                }
                *out = phpn_int((int64_t)dv);
                return true;
            }
        }
    }
    if (v.t == T_FLOAT && (m & TY_INT)) {
        if (isfinite(v.f) && v.f >= -9.2233720368547758e18 && v.f < 9.2233720368547758e18) {
            if (v.f != floor(v.f)) {
                char m[128], f[40];
                phpn_fmt_double(f, v.f, 17);
                snprintf(m, sizeof m, "Implicit conversion from float %s to int loses precision", f);
                phpn_error(8192, m);
            }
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
PObjTypeOk phpn_obj_type_ok[PHPN_OBJ_TYPE_OK];
#define obj_type_ok phpn_obj_type_ok

static bool check(Value v, const PType *t, bool strict, Value *out) {
    if (v.t == T_OBJECT) {
        size_t i = phpn_obj_type_slot(t, v.o->cls);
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

/* An argument of a built-in function whose parameter has a scalar or array type (the signature PHP declares): PHP's
 * coercion in weak mode, a TypeError otherwise. null for a scalar parameter is coerced with a deprecation (PHP 8.1). */
Value phpn_barg_slow(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname) {
    Value out;
    if (v.t == T_REF) v = *v.p;
    if (v.t == T_NULL && !(t->mask & TY_NULL) && !strict && (t->mask & (TY_INT | TY_FLOAT | TY_STRING | TY_BOOL))) {
        char m[300];
        snprintf(m, sizeof m, "%s(): Passing null to parameter #%d ($%s) of type %s is deprecated", fn, argn, pname, t->name);
        phpn_error(8192, m);
        if (t->mask & TY_INT) return phpn_int(0); /* string|int: the int is tried first */
        if (t->mask & TY_STRING) return phpn_str("", 0);
        if (t->mask & TY_FLOAT) return phpn_float(0);
        return phpn_bool(false);
    }
    if (check(v, t, strict, &out)) return out;
    phpn_throwf(&cls_TypeError, "%s(): Argument #%d ($%s) must be of type %s, %s given", fn, argn, pname, t->name,
                phpn_value_name(v));
}

/* For parameters, strict mode depends on the CALLING file (PHP rule).
 * At function entry phpn_line still points at the caller's statement. */
Value phpn_param_slow(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname, int decl) {
    (void)strict;
    unsigned loc = (unsigned)phpn_line;
    Value out;
    if ((t->mask & TY_CALLABLE) && decl) phpn_line = decl; /* a deprecated callable form: reported in the function */
    bool ok = check(v, t, phpn_files_strict[PHPN_LOC_FILE(loc)], &out);
    phpn_line = (int)loc;
    if (ok) return out;
    if (decl) phpn_line = decl; /* PHP: the error is raised in the function (its line), the message names the call */
    if (phpn_depth >= 2 && phpn_frames[phpn_depth - 2].fi->internal) {
        /* called by an internal function (array_map(), Fiber::start()): no call site in the message */
        if (pname)
            phpn_throwf(&cls_TypeError, "%s(): Argument #%d ($%s) must be of type %s, %s given", fn, argn, pname, t->name, phpn_value_name(v));
        phpn_throwf(&cls_TypeError, "%s(): Argument #%d must be of type %s, %s given", fn, argn, t->name, phpn_value_name(v));
    }
    if (pname)
        phpn_throwf(&cls_TypeError, "%s(): Argument #%d ($%s) must be of type %s, %s given, called in %s on line %u", fn, argn, pname,
                    t->name, phpn_value_name(v), phpn_files[PHPN_LOC_FILE(loc)], PHPN_LOC_LINE(loc));
    phpn_throwf(&cls_TypeError, "%s(): Argument #%d must be of type %s, %s given, called in %s on line %u", fn, argn,
                t->name, phpn_value_name(v), phpn_files[PHPN_LOC_FILE(loc)], PHPN_LOC_LINE(loc));
}

Value phpn_ret_slow(Value v, const PType *t, bool strict, const char *fn) {
    Value out;
    if (check(v, t, strict, &out)) return out;
    phpn_throwf(&cls_TypeError, "%s(): Return value must be of type %s, %s returned", fn, t->name, phpn_value_name(v));
}

void phpn_ret_none(const PType *t, const char *fn) {
    phpn_throwf(&cls_TypeError, "%s(): Return value must be of type %s, none returned", fn, t->name);
}

void phpn_never_returned(const char *fn) {
    phpn_throwf(&cls_TypeError, "%s(): never-returning function must not implicitly return", fn);
}

Value phpn_prop_check_slow(Value v, const PType *t, bool strict, const char *cls, const char *prop) {
    Value out;
    if (check(v, t, strict, &out)) return out;
    phpn_throwf(&cls_TypeError, "Cannot assign %s to property %s::$%s of type %s", phpn_value_name(v), cls, prop, t->name);
}

bool phpn_type_accepts(Value v, const PType *t, bool strict, Value *out) { return check(v, t, strict, out); }
