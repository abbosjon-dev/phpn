/* phpn runtime: objects, classes and exceptions */
#include "phpn.h"

#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <strings.h>

PTry *phpn_try_top = NULL;
Value phpn_exception;
int phpn_line = 0;
PFrame phpn_frames[PHPN_MAX_DEPTH];
int phpn_depth = 0;
int phpn_silence = 0;

void phpn_depth_overflow(void) {
    phpn_depth = PHPN_MAX_DEPTH - 50; /* room to create the Error object */
    phpn_throwf(&cls_Error, "Maximum call stack size of %d frames reached. Infinite recursion?", PHPN_MAX_DEPTH);
}

/* An array in PHP getTrace() format from the current call stack */
Value phpn_build_trace(void) {
    PArr *arr = phpn_arr_new(phpn_depth > 0 ? (uint32_t)phpn_depth : 1);
    for (int i = phpn_depth - 1; i >= 0; i--) {
        PFrame *f = &phpn_frames[i];
        PArr *e = phpn_arr_new(5);
        unsigned loc = (unsigned)f->line;
        phpn_arr_set(e, phpn_str_cstr("file"), phpn_str_cstr(phpn_files[PHPN_LOC_FILE(loc)]));
        phpn_arr_set(e, phpn_str_cstr("line"), phpn_int(PHPN_LOC_LINE(loc)));
        phpn_arr_set(e, phpn_str_cstr("function"), phpn_str_cstr(f->fi->fn));
        if (f->fi->cls) {
            phpn_arr_set(e, phpn_str_cstr("class"), phpn_str_cstr(f->fi->cls));
            phpn_arr_set(e, phpn_str_cstr("type"), phpn_str_cstr(f->fi->type));
        }
        phpn_arr_push(arr, phpn_arr_value(e));
    }
    return phpn_arr_value(arr);
}
/* debug_backtrace(): the frames from the function that calls it outwards; with DEBUG_BACKTRACE_PROVIDE_OBJECT (1)
 * the $this of methods; the arguments are not kept (an empty "args" unless DEBUG_BACKTRACE_IGNORE_ARGS (2)) */
Value phpn_debug_backtrace(int options, int limit) {
    PArr *arr = phpn_arr_new(8);
    for (int i = phpn_depth - 1, n = 0; i >= 0 && (limit <= 0 || n < limit); i--, n++) {
        PFrame *f = &phpn_frames[i];
        PArr *e = phpn_arr_new(8);
        unsigned loc = (unsigned)f->line;
        phpn_arr_set(e, phpn_str_cstr("file"), phpn_str_cstr(phpn_files[PHPN_LOC_FILE(loc)]));
        phpn_arr_set(e, phpn_str_cstr("line"), phpn_int(PHPN_LOC_LINE(loc)));
        phpn_arr_set(e, phpn_str_cstr("function"), phpn_str_cstr(f->fi->fn));
        if (f->fi->cls) {
            phpn_arr_set(e, phpn_str_cstr("class"), phpn_str_cstr(f->fi->cls));
            if ((options & 1) && f->obj) phpn_arr_set(e, phpn_str_cstr("object"), phpn_obj_value(f->obj));
            phpn_arr_set(e, phpn_str_cstr("type"), phpn_str_cstr(f->fi->type));
        }
        if (!(options & 2)) phpn_arr_set(e, phpn_str_cstr("args"), phpn_arr(0));
        phpn_arr_push(arr, phpn_arr_value(e));
    }
    return phpn_arr_value(arr);
}

const char *phpn_file = "";
uint32_t phpn_next_obj_id = 1;

/* ===================== class hierarchy ===================== */

bool phpn_instanceof_cls(PClass *c, PClass *target) {
    for (PClass *k = c; k; k = k->parent) {
        if (k == target) return true;
    }
    if (target->flags & CLS_INTERFACE) {
        for (int i = 0; i < c->n_ifaces; i++)
            if (c->ifaces[i] == target) return true;
    }
    return false;
}

static bool can_access(int vis, PClass *decl, PClass *scope) {
    if (vis == VIS_PUBLIC) return true;
    if (!scope) return false;
    if (vis == VIS_PRIVATE) return scope == decl;
    return phpn_instanceof_cls(scope, decl) || phpn_instanceof_cls(decl, scope);
}

static const char *vis_name(int vis) { return vis == VIS_PRIVATE ? "private" : vis == VIS_PROTECTED ? "protected" : "public"; }

/* names given to compiled classes at run time (eval() of a precompiled class declared under another name) */
static struct { char *name; size_t len; PClass *cls; } *class_aliases;
static int n_class_aliases;

void phpn_class_alias_add(const char *name, size_t len, PClass *cls) {
    if (len && name[0] == '\\') { name++; len--; }
    class_aliases = realloc(class_aliases, sizeof *class_aliases * (size_t)(n_class_aliases + 1));
    char *copy = malloc(len + 1);
    memcpy(copy, name, len);
    copy[len] = 0;
    class_aliases[n_class_aliases].name = copy;
    class_aliases[n_class_aliases].len = len;
    class_aliases[n_class_aliases].cls = cls;
    n_class_aliases++;
}

/* lookup caches: direct-mapped, one pointer per slot (written and read whole, so threads see an old or a new entry),
   verified by name on every hit; only found entries are stored */
#define LOOKUP_CACHE 4096
static PClass *class_cache[LOOKUP_CACHE];
static const PMethodInfo *method_cache[LOOKUP_CACHE];

static inline uint32_t name_hash_ci(const char *s, size_t len, uint32_t h) {
    for (size_t i = 0; i < len; i++) h = (h ^ (unsigned char)(s[i] | 0x20)) * 16777619u;
    return h;
}

PClass *phpn_class_lookup(const char *name, size_t len, bool fatal) {
    if (len && name[0] == '\\') { name++; len--; }
    uint32_t slot = name_hash_ci(name, len, 2166136261u) & (LOOKUP_CACHE - 1);
    PClass *hit = __atomic_load_n(&class_cache[slot], __ATOMIC_RELAXED);
    if (hit && strncasecmp(hit->name, name, len) == 0 && hit->name[len] == 0) return hit;
    for (int i = 0; i < phpn_class_table_len; i++) {
        const char *n = phpn_class_table[i].name;
        if (strlen(n) == len && strncasecmp(n, name, len) == 0) {
            PClass *c = phpn_class_table[i].cls;
            if (c->name == n || strcmp(c->name, n) == 0) __atomic_store_n(&class_cache[slot], c, __ATOMIC_RELAXED);
            return c;
        }
    }
    for (int i = 0; i < n_class_aliases; i++)
        if (class_aliases[i].len == len && strncasecmp(class_aliases[i].name, name, len) == 0) return class_aliases[i].cls;
    if (fatal) phpn_throwf(&cls_Error, "Class \"%.*s\" not found", (int)len, name);
    return NULL;
}

PClass *phpn_class_of_value(Value v) {
    if (v.t == T_OBJECT) return v.o->cls;
    if (v.t == T_STRING) return phpn_class_lookup(v.s->data, v.len, true);
    phpn_throwf(&cls_Error, "Cannot use value of type %s as class name", phpn_type_name(v));
}

Value phpn_class_name(PClass *c) { return phpn_str_cstr(c->name); }

/* ===================== object creation ===================== */

/* enum case object (only from generated getters) */
Value phpn_enum_case_new(PClass *c) {
    PObj *o = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)c->n_props);
    o->cls = c;
    o->id = phpn_next_obj_id++;
    o->dyn = NULL;
    for (int i = 0; i < c->n_props; i++) o->props[i] = PHPN_NULL;
    return phpn_obj_value(o);
}

Value phpn_enum_arg(Value v, bool int_backed, const char *fn) {
    if (int_backed) {
        if (v.t == T_INT) return v;
        if (v.t == T_STRING) {
            int64_t iv; double dv; bool tr;
            if (phpn_numeric(v.s->data, v.len, &iv, &dv, &tr) == T_INT && !tr) return phpn_int(iv);
        }
        if (v.t == T_FLOAT && v.f == (double)(int64_t)v.f) return phpn_int((int64_t)v.f);
        if (v.t == T_BOOL) return phpn_int(v.i);
        phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($value) must be of type int, %s given", fn, phpn_type_name(v));
    }
    if (v.t == T_STRING) return v;
    if (v.t == T_INT || v.t == T_FLOAT || v.t == T_BOOL) return phpn_to_str(v);
    phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($value) must be of type string, %s given", fn, phpn_type_name(v));
}

void phpn_enum_from_fail(Value v, const char *enum_name) {
    if (v.t == T_STRING) phpn_throwf(&cls_ValueError, "\"%.*s\" is not a valid backing value for enum %s", (int)v.len, v.s->data, enum_name);
    phpn_throwf(&cls_ValueError, "%lld is not a valid backing value for enum %s", (long long)v.i, enum_name);
}

Value phpn_new(PClass *c) {
    int flags = c->flags;
    if (__builtin_expect(!(flags & CLS_NEW_CHECKED), 0)) { /* first instance: checks whose answer never changes */
        if (flags & CLS_ENUM) phpn_throwf(&cls_Error, "Cannot instantiate enum %s", c->name);
        if (flags & CLS_TRAIT) phpn_throwf(&cls_Error, "Cannot instantiate trait %s", c->name);
        if (flags & CLS_INTERFACE) phpn_throwf(&cls_Error, "Cannot instantiate interface %s", c->name);
        if (flags & CLS_ABSTRACT) phpn_throwf(&cls_Error, "Cannot instantiate abstract class %s", c->name);
        flags |= CLS_NEW_CHECKED | (phpn_instanceof_cls(c, &cls_Throwable) ? CLS_THROWABLE : 0);
        c->flags = flags;
    }
    PObj *o = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)c->n_props);
    o->cls = c;
    o->id = phpn_next_obj_id++;
    o->dyn = NULL;
    if (c->init_props) c->init_props(o->props);
    if (c->dtor) phpn_gc_register_finalizer(o);
    Value v = phpn_obj_value(o);
    if (flags & CLS_THROWABLE) {
        PClass *base = phpn_instanceof_cls(c, &cls_Exception) ? &cls_Exception : &cls_Error;
        *phpn_prop_w(v, "file", 4, NULL, base) = phpn_str_cstr(phpn_files[PHPN_LOC_FILE(phpn_line)]);
        *phpn_prop_w(v, "line", 4, NULL, base) = phpn_int(PHPN_LOC_LINE(phpn_line));
        *phpn_prop_w(v, "trace", 5, NULL, base) = phpn_build_trace();
    }
    return v;
}

Value phpn_clone(Value v) {
    if (v.t != T_OBJECT) phpn_throwf(&cls_Error, "__clone method called on non-object");
    PObj *src = v.o;
    PClass *c = src->cls;
    if (c->flags & CLS_ENUM || c == &cls_Generator) phpn_throwf(&cls_Error, "Trying to clone an uncloneable object of class %s", c->name);
    PObj *o = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)c->n_props);
    o->cls = c;
    o->id = phpn_next_obj_id++;
    o->dyn = src->dyn ? phpn_arr_dup(src->dyn) : NULL;
    for (int i = 0; i < c->n_props; i++) o->props[i] = phpn_copy(src->props[i]);
    if (c->dtor) phpn_gc_register_finalizer(o);
    Value r = phpn_obj_value(o);
    if (c->clone_hook) c->clone_hook(r, c, 0, NULL);
    return r;
}

/* ===================== properties ===================== */

/* prevent __get/__set recursion: (object, name, kind) tuple */
typedef struct { PObj *o; const char *name; uint32_t len; int kind; } MagicGuard;
static MagicGuard magic_guards[64];
int phpn_magic_guards_n = 0;
#define n_magic_guards phpn_magic_guards_n

static bool guard_active(PObj *o, const char *name, uint32_t len, int kind) {
    for (int i = 0; i < n_magic_guards; i++) {
        MagicGuard *g = &magic_guards[i];
        if (g->o == o && g->kind == kind && g->len == len && memcmp(g->name, name, len) == 0) return true;
    }
    return false;
}

/* calls the magic method if it exists and there is no recursion */
static bool call_magic(PObj *o, const char *mname, int kind, const char *name, uint32_t len, int argc, Value *extra, Value *out) {
    const PMethodInfo *m = phpn_find_method(o->cls, mname, strlen(mname));
    if (!m || guard_active(o, name, len, kind) || n_magic_guards >= 64) return false;
    MagicGuard *g = &magic_guards[n_magic_guards++];
    g->o = o; g->name = name; g->len = len; g->kind = kind;
    Value args[2] = {phpn_str(name, len), argc > 1 ? *extra : PHPN_NULL};
    Value r = m->fn(phpn_obj_value(o), o->cls, argc, args);
    n_magic_guards--;
    if (out) *out = r;
    return true;
}

/* Finds the property slot: -1 = undeclared (dynamic), -2 = access denied */
static int find_prop(PClass *c, const char *name, uint32_t len, PClass *scope, int *denied_slot) {
    *denied_slot = -1;
    if (scope) {
        for (int i = 0; i < c->n_props; i++) {
            const PPropInfo *p = &c->props[i];
            if (p->decl == scope && p->vis == VIS_PRIVATE && p->len == len && memcmp(p->name, name, len) == 0) return i;
        }
    }
    for (int i = c->n_props - 1; i >= 0; i--) {
        const PPropInfo *p = &c->props[i];
        if (p->len != len || memcmp(p->name, name, len) != 0) continue;
        if (p->vis == VIS_PRIVATE && p->decl != c && p->decl != scope) continue; /* parent class's private property */
        if (!can_access(p->vis, p->decl, scope)) { *denied_slot = i; return -2; }
        return i;
    }
    return -1;
}

static void deny_prop(PClass *c, int slot) {
    const PPropInfo *p = &c->props[slot];
    phpn_throwf(&cls_Error, "Cannot access %s property %s::$%s", vis_name(p->vis), c->name, p->name);
}

static int lookup_slot(PObj *o, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    int cslot;
    if (phpn_pc_get(cache, o->cls, &cslot)) return cslot;
    int denied;
    int slot = find_prop(o->cls, name, len, scope, &denied);
    if (slot == -2) deny_prop(o->cls, denied);
    if (slot >= 0) phpn_pc_set(cache, o->cls, slot);
    return slot;
}

static Value non_object_read(Value obj, const char *name, uint32_t len, bool quiet) {
    if (!quiet) phpn_warn("Attempt to read property \"%.*s\" on %s", (int)len, name, phpn_type_name(obj));
    return PHPN_NULL;
}

static Value prop_get(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, bool quiet) {
    if (obj.t != T_OBJECT) return non_object_read(obj, name, len, quiet);
    PObj *o = obj.o;
    int slot;
    if (!phpn_pc_get(cache, o->cls, &slot)) {
        int denied;
        slot = find_prop(o->cls, name, len, scope, &denied);
        if (slot == -2) {
            Value r;
            if (call_magic(o, "__get", 0, name, len, 1, NULL, &r)) return r;
            deny_prop(o->cls, denied);
        }
        if (slot >= 0) phpn_pc_set(cache, o->cls, slot);
    }
    if (slot >= 0) {
        Value v = o->props[slot];
        if (v.t == T_UNDEF) {
            if (quiet) return PHPN_NULL;
            phpn_throwf(&cls_Error, "Typed property %s::$%s must not be accessed before initialization",
                        o->cls->props[slot].decl->name, o->cls->props[slot].name);
        }
        return v;
    }
    if (o->dyn) {
        Value *v = phpn_arr_lookup(o->dyn, phpn_key_norm(phpn_str(name, len)));
        if (v) return *v;
    }
    Value r;
    if (call_magic(o, "__get", 0, name, len, 1, NULL, &r)) return r;
    if (!quiet) phpn_warn("Undefined property: %s::$%.*s", o->cls->name, (int)len, name);
    return PHPN_NULL;
}

Value phpn_prop_get_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    return prop_get(obj, name, len, cache, scope, false);
}

Value phpn_prop_get_quiet_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    return prop_get(obj, name, len, cache, scope, true);
}

Value *phpn_prop_w(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    if (obj.t != T_OBJECT) phpn_throwf(&cls_Error, "Attempt to assign property \"%.*s\" on %s", (int)len, name, phpn_type_name(obj));
    PObj *o = obj.o;
    int slot = lookup_slot(o, name, len, cache, scope);
    if (slot >= 0) {
        const PPropInfo *p = &o->cls->props[slot];
        if (p->readonly) {
            if (o->props[slot].t != T_UNDEF)
                phpn_throwf(&cls_Error, "Cannot modify readonly property %s::$%s", o->cls->name, p->name);
            if (scope != p->decl)
                phpn_throwf(&cls_Error, "Cannot initialize readonly property %s::$%s from %s", o->cls->name, p->name,
                            scope ? "scope " : "global scope");
        }
        if (o->props[slot].t == T_UNDEF) o->props[slot] = PHPN_NULL;
        return &o->props[slot];
    }
    if (!o->dyn) {
        if (o->cls != &cls_stdClass)
            if (!phpn_silence) fprintf(stderr, "PHP Deprecated:  Creation of dynamic property %s::$%.*s is deprecated\n", o->cls->name, (int)len, name);
        o->dyn = phpn_arr_new(8);
    }
    return phpn_arr_slot(o->dyn, phpn_key_norm(phpn_str(name, len)));
}

Value phpn_prop_assign(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, Value v) {
    if (obj.t == T_OBJECT) {
        int denied, slot;
        if (!phpn_pc_get(cache, obj.o->cls, &slot)) slot = find_prop(obj.o->cls, name, len, scope, &denied);
        if (slot >= 0 && obj.o->cls->props[slot].ty) {
            const PPropInfo *p = &obj.o->cls->props[slot];
            v = phpn_prop_check(v, p->ty, p->strict, p->decl->name, p->name);
        }
    }
    int cached_slot;
    if (obj.t == T_OBJECT && !phpn_pc_get(cache, obj.o->cls, &cached_slot)) {
        PObj *o = obj.o;
        int denied;
        int slot = find_prop(o->cls, name, len, scope, &denied);
        bool dyn_exists = slot == -1 && o->dyn && phpn_arr_lookup(o->dyn, phpn_key_norm(phpn_str(name, len)));
        if ((slot == -2 || (slot == -1 && !dyn_exists)) && call_magic(o, "__set", 1, name, len, 2, &v, NULL)) return v;
    }
    Value *slot = phpn_prop_w(obj, name, len, cache, scope);
    return phpn_assign(slot, v);
}

bool phpn_prop_isset(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    if (obj.t != T_OBJECT) return false;
    PObj *o = obj.o;
    int denied;
    int slot = find_prop(o->cls, name, len, scope, &denied);
    (void)cache;
    if (slot >= 0) return o->props[slot].t != T_UNDEF && o->props[slot].t != T_NULL;
    if (slot == -1 && o->dyn) {
        Value *v = phpn_arr_lookup(o->dyn, phpn_key_norm(phpn_str(name, len)));
        if (v) return v->t != T_NULL;
    }
    Value r;
    if (call_magic(o, "__isset", 2, name, len, 1, NULL, &r)) return phpn_truthy(r);
    return false;
}

void phpn_prop_unset(Value obj, const char *name, uint32_t len, PClass *scope) {
    if (obj.t != T_OBJECT) return;
    PObj *o = obj.o;
    int denied;
    int slot = find_prop(o->cls, name, len, scope, &denied);
    if (slot == -2) {
        if (call_magic(o, "__unset", 3, name, len, 1, NULL, NULL)) return;
        deny_prop(o->cls, denied);
    }
    if (slot == -1 && !(o->dyn && phpn_arr_lookup(o->dyn, phpn_key_norm(phpn_str(name, len))))) {
        call_magic(o, "__unset", 3, name, len, 1, NULL, NULL);
        return;
    }
    if (slot >= 0) {
        if (o->cls->props[slot].readonly) phpn_throwf(&cls_Error, "Cannot unset readonly property %s::$%s", o->cls->name, name);
        o->props[slot].t = T_UNDEF;
        return;
    }
    if (o->dyn) phpn_arr_del(o->dyn, phpn_key_norm(phpn_str(name, len)));
}

/* Iterate over all visible properties (for var_dump, foreach, get_object_vars) */
void phpn_obj_props_each(Value obj, PClass *scope, bool all, void (*cb)(void *ctx, Value key, Value val, int vis, PClass *decl), void *ctx) {
    PObj *o = obj.o;
    PClass *c = o->cls;
    for (int i = 0; i < c->n_props; i++) {
        const PPropInfo *p = &c->props[i];
        if (!all) {
            if (!can_access(p->vis, p->decl, scope)) continue;
            if (p->vis == VIS_PRIVATE && p->decl != scope) continue;
            if (o->props[i].t == T_UNDEF) continue;
        }
        cb(ctx, phpn_str(p->name, p->len), o->props[i], p->vis, p->decl);
    }
    if (o->dyn) {
        for (uint32_t i = 0; i < o->dyn->used; i++) {
            PEntry *e = &o->dyn->e[i];
            if ((e->key.t != T_UNDEF)) cb(ctx, e->key, e->val, VIS_PUBLIC, c);
        }
    }
}

/* ===================== methods ===================== */

const PMethodInfo *phpn_find_method(PClass *c, const char *name, size_t len) {
    if (len == 0) return NULL;
    uint32_t slot = name_hash_ci(name, len, (uint32_t)((uintptr_t)c >> 4) * 2654435761u) & (LOOKUP_CACHE - 1);
    const PMethodInfo *hit = __atomic_load_n(&method_cache[slot], __ATOMIC_RELAXED);
    if (hit && hit >= c->methods && hit < c->methods + c->n_methods && strncasecmp(hit->name, name, len) == 0 && hit->name[len] == 0)
        return hit;
    unsigned char f = (unsigned char)name[0] | 0x20; /* the same transform on both sides: equal names pass, most others not */
    for (int i = 0; i < c->n_methods; i++) {
        const PMethodInfo *m = &c->methods[i];
        if (((unsigned char)m->name[0] | 0x20) != f) continue;
        if (strlen(m->name) == len && strncasecmp(m->name, name, len) == 0) {
            __atomic_store_n(&method_cache[slot], m, __ATOMIC_RELAXED);
            return m;
        }
    }
    return NULL;
}

static const PMethodInfo *resolve_method(PClass *c, const char *name, size_t len, PClass *scope, bool *denied) {
    *denied = false;
    /* the calling class's private method takes precedence */
    if (scope && scope != c && phpn_instanceof_cls(c, scope)) {
        const PMethodInfo *pm = phpn_find_method(scope, name, len);
        if (pm && pm->vis == VIS_PRIVATE && pm->decl == scope) return pm;
    }
    const PMethodInfo *m = phpn_find_method(c, name, len);
    if (m && !can_access(m->vis, m->decl, scope)) *denied = true;
    return m;
}

Value phpn_method_call_slow(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv) {
    if (obj.t != T_OBJECT) {
        if (obj.t == T_CLOSURE && len == 8 && strncasecmp(name, "__invoke", 8) == 0) return phpn_call_value(obj, argc, argv);
        if (obj.t == T_CLOSURE && len == 4 && strncasecmp(name, "call", 4) == 0 && argc >= 1)
            return phpn_call_value(phpn_closure_rebind(obj, argv[0], argv[0], true), argc - 1, argv + 1);
        if (obj.t == T_CLOSURE && len == 6 && strncasecmp(name, "bindto", 6) == 0 && argc >= 1)
            return phpn_closure_rebind(obj, argv[0], argc > 1 ? argv[1] : PHPN_NULL, argc > 1);
        phpn_throwf(&cls_Error, "Call to a member function %.*s() on %s", (int)len, name, phpn_type_name(obj));
    }
    PObj *o = obj.o;
    const PMethodInfo *m;
    if (!phpn_mc_get(cache, o->cls, &m)) {
        bool denied;
        m = resolve_method(o->cls, name, len, scope, &denied);
        if (!m) {
            const PMethodInfo *magic = phpn_find_method(o->cls, "__call", 6);
            if (magic) {
                Value args = phpn_arr((uint32_t)argc);
                for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(argv[i]));
                Value margs[2] = {phpn_str(name, len), args};
                return magic->fn(obj, o->cls, 2, margs);
            }
            phpn_throwf(&cls_Error, "Call to undefined method %s::%.*s()", o->cls->name, (int)len, name);
        }
        if (denied) {
            /* an inaccessible method goes to __call when there is one (as in PHP) */
            const PMethodInfo *magic = phpn_find_method(o->cls, "__call", 6);
            if (magic) {
                Value args = phpn_arr((uint32_t)argc);
                for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(argv[i]));
                Value margs[2] = {phpn_str(name, len), args};
                return magic->fn(obj, o->cls, 2, margs);
            }
            phpn_throwf(&cls_Error, "Call to %s method %s::%s() from %s%s", vis_name(m->vis), o->cls->name, m->name,
                        scope ? "scope " : "global scope", scope ? scope->name : "");
        }
        phpn_mc_set(cache, o->cls, m);
    }
    if (m->is_abstract) phpn_throwf(&cls_Error, "Cannot call abstract method %s::%s()", m->decl->name, m->name);
    return m->fn(m->is_static ? PHPN_NULL : obj, o->cls, argc, argv);
}

Value phpn_static_call(PClass *cls, const char *name, uint32_t len, PClass *scope, Value this_, int argc, Value *argv) {
    bool denied;
    const PMethodInfo *m = resolve_method(cls, name, len, scope, &denied);
    if (!m) {
        const PMethodInfo *magic = phpn_find_method(cls, "__callStatic", 12);
        if (magic) {
            Value args = phpn_arr((uint32_t)argc);
            for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(argv[i]));
            Value margs[2] = {phpn_str(name, len), args};
            return magic->fn(PHPN_NULL, cls, 2, margs);
        }
        phpn_throwf(&cls_Error, "Call to undefined method %s::%.*s()", cls->name, (int)len, name);
    }
    if (denied) {
        const PMethodInfo *magic = phpn_find_method(cls, "__callStatic", 12);
        if (magic) {
            Value args = phpn_arr((uint32_t)argc);
            for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(argv[i]));
            Value margs[2] = {phpn_str(name, len), args};
            return magic->fn(PHPN_NULL, cls, 2, margs);
        }
        phpn_throwf(&cls_Error, "Call to %s method %s::%s() from %s%s", vis_name(m->vis), cls->name, m->name,
                    scope ? "scope " : "global scope", scope ? scope->name : "");
    }
    if (m->is_abstract) phpn_throwf(&cls_Error, "Cannot call abstract method %s::%s()", m->decl->name, m->name);
    if (m->is_static) return m->fn(PHPN_NULL, cls, argc, argv);
    if (this_.t == T_OBJECT && phpn_instanceof_cls(this_.o->cls, m->decl)) return m->fn(this_, this_.o->cls, argc, argv);
    phpn_throwf(&cls_Error, "Non-static method %s::%s() cannot be called statically", m->decl->name, m->name);
}

/* ---- named arguments by the called method's own signature ---- */

/* argv for m: positional arguments, then each named one at its parameter's position; skipped optional parameters
   are T_UNDEF (the method uses the default), unknown names go to a variadic parameter as string keys */
static Value *bind_params(const PParamInfo *params, int np, const char *cname, const char *fname, int argc, Value *argv, int nn,
                          const char *const *names, Value *nvals, int *out_argc) {
    bool variadic = np > 0 && (params[np - 1].flags & PARAM_VARIADIC);
    int fixed = variadic ? np - 1 : np;
    int cap = (argc > np ? argc : np) + 1;
    Value *out = phpn_alloc(sizeof(Value) * (size_t)cap);
    bool *set = phpn_alloc((size_t)cap);
    for (int i = 0; i < argc; i++) { out[i] = argv[i]; set[i] = true; }
    int last = argc - 1;
    Value bag = PHPN_NULL;
    for (int k = 0; k < nn; k++) {
        int idx = -1;
        for (int i = 0; i < fixed; i++)
            if (strcmp(params[i].name, names[k]) == 0) { idx = i; break; }
        if (idx < 0) {
            if (!variadic) phpn_throwf(&cls_Error, "Unknown named parameter $%s", names[k]);
            if (bag.t == T_NULL) bag = phpn_arr(4);
            phpn_arr_set(bag.a, phpn_str(names[k], strlen(names[k])), phpn_copy(nvals[k]));
            continue;
        }
        if (set[idx]) phpn_throwf(&cls_Error, "Named parameter $%s overwrites previous argument", names[k]);
        out[idx] = nvals[k];
        set[idx] = true;
        if (idx > last) last = idx;
    }
    int n = last + 1;
    if (bag.t != T_NULL && n < fixed) n = fixed; /* the bag goes to the variadic position */
    for (int i = argc; i < n; i++) {
        if (set[i]) continue;
        if (!(params[i].flags & PARAM_OPTIONAL)) {
            if (cname) phpn_throwf(&cls_ArgumentCountError, "%s::%s(): Argument #%d ($%s) not passed", cname, fname, i + 1, params[i].name);
            phpn_throwf(&cls_ArgumentCountError, "%s(): Argument #%d ($%s) not passed", fname, i + 1, params[i].name);
        }
        out[i].t = T_UNDEF; out[i].len = 0; out[i].i = 0;
    }
    if (bag.t != T_NULL) { bag.len = PHPN_NAMED_BAG; out[n++] = bag; }
    *out_argc = n;
    return out;
}
static Value *bind_named(const PMethodInfo *m, int argc, Value *argv, int nn, const char *const *names, Value *nvals, int *out_argc) {
    return bind_params(m->params, m->n_params, m->decl->name, m->name, argc, argv, nn, names, nvals, out_argc);
}

/* __call / __callStatic: named arguments become string keys of the arguments array (as in PHP) */
static Value magic_named(const PMethodInfo *magic, Value this_, PClass *cls, const char *name, uint32_t len, int argc, Value *argv,
                         int nn, const char *const *names, Value *nvals) {
    Value args = phpn_arr((uint32_t)(argc + nn));
    for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(argv[i]));
    for (int k = 0; k < nn; k++) phpn_arr_set(args.a, phpn_str(names[k], strlen(names[k])), phpn_copy(nvals[k]));
    Value margs[2] = {phpn_str(name, len), args};
    return magic->fn(this_, cls, 2, margs);
}

Value phpn_method_call_named(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv,
                             int nn, const char *const *names, Value *nvals) {
    if (obj.t != T_OBJECT) phpn_throwf(&cls_Error, "Call to a member function %.*s() on %s", (int)len, name, phpn_type_name(obj));
    PObj *o = obj.o;
    const PMethodInfo *m;
    if (!phpn_mc_get(cache, o->cls, &m)) {
        bool denied;
        m = resolve_method(o->cls, name, len, scope, &denied);
        if (!m) {
            const PMethodInfo *magic = phpn_find_method(o->cls, "__call", 6);
            if (magic) return magic_named(magic, obj, o->cls, name, len, argc, argv, nn, names, nvals);
            phpn_throwf(&cls_Error, "Call to undefined method %s::%.*s()", o->cls->name, (int)len, name);
        }
        const PMethodInfo *dmagic = denied ? phpn_find_method(o->cls, "__call", 6) : NULL;
        if (dmagic) return magic_named(dmagic, obj, o->cls, name, len, argc, argv, nn, names, nvals);
        if (denied) phpn_throwf(&cls_Error, "Call to %s method %s::%s() from %s%s", vis_name(m->vis), o->cls->name, m->name,
                                scope ? "scope " : "global scope", scope ? scope->name : "");
        phpn_mc_set(cache, o->cls, m);
    }
    if (m->is_abstract) phpn_throwf(&cls_Error, "Cannot call abstract method %s::%s()", m->decl->name, m->name);
    int n;
    Value *args = bind_named(m, argc, argv, nn, names, nvals, &n);
    return m->fn(m->is_static ? PHPN_NULL : obj, o->cls, n, args);
}

/* the named arguments of a PHPN_NAMED_BAG at the end of argv (phpn_args_spread_named()) */
static bool split_bag(int *argc, Value *argv, int *nn, const char ***names, Value **nvals) {
    if (*argc == 0 || argv[*argc - 1].t != T_ARRAY || argv[*argc - 1].len != PHPN_NAMED_BAG) return false;
    PArr *b = argv[--*argc].a;
    *names = phpn_alloc(sizeof(char *) * (b->count + 1));
    *nvals = phpn_alloc(sizeof(Value) * (b->count + 1));
    *nn = 0;
    for (uint32_t i = 0; i < b->used; i++) {
        PEntry *e = &b->e[i];
        if (e->key.t != T_STRING) continue;
        char *nm = phpn_alloc_atomic(e->key.len + 1); /* string data is not always NUL-terminated */
        memcpy(nm, e->key.s->data, e->key.len); nm[e->key.len] = 0;
        (*names)[*nn] = nm;
        (*nvals)[(*nn)++] = e->val;
    }
    return true;
}

Value phpn_method_call_spread(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv) {
    int nn; const char **names; Value *nvals;
    if (split_bag(&argc, argv, &nn, &names, &nvals)) return phpn_method_call_named(obj, name, len, NULL, scope, argc, argv, nn, names, nvals);
    return phpn_method_call(obj, name, len, cache, scope, argc, argv);
}

Value phpn_static_call_spread(PClass *cls, const char *name, uint32_t len, PClass *scope, Value this_, int argc, Value *argv) {
    int nn; const char **names; Value *nvals;
    if (split_bag(&argc, argv, &nn, &names, &nvals)) return phpn_static_call_named(cls, name, len, scope, this_, argc, argv, nn, names, nvals);
    return phpn_static_call(cls, name, len, scope, this_, argc, argv);
}

Value *phpn_spread_bind(PClass *cls, const char *name, int *argc, Value *argv) {
    int nn; const char **names; Value *nvals;
    if (!split_bag(argc, argv, &nn, &names, &nvals)) return argv;
    const PMethodInfo *m = phpn_find_method(cls, name, strlen(name));
    if (!m) return argv;
    return bind_named(m, *argc, argv, nn, names, nvals, argc);
}

/* $callable(...$assoc): string keys bound by the signature of what is called */
Value phpn_call_value_spread(Value callee, int argc, Value *argv) {
    int nn; const char **names; Value *nvals;
    if (!split_bag(&argc, argv, &nn, &names, &nvals)) return phpn_call_value(callee, argc, argv);
    if (nn == 0) return phpn_call_value(callee, argc, argv);
    if (callee.t == T_ARRAY && callee.a->count == 2) {
        Value t = phpn_dim_get(callee, phpn_int(0)), mn = phpn_dim_get(callee, phpn_int(1));
        if (t.t == T_REF) t = *t.p;
        if (mn.t == T_REF) mn = *mn.p;
        if (mn.t == T_STRING) {
            if (t.t == T_OBJECT) return phpn_method_call_named(t, mn.s->data, mn.len, NULL, NULL, argc, argv, nn, names, nvals);
            if (t.t == T_STRING) {
                PClass *c = phpn_class_of_value(t);
                return phpn_static_call_named(c, mn.s->data, mn.len, NULL, PHPN_NULL, argc, argv, nn, names, nvals);
            }
        }
    }
    PCallable c = phpn_resolve_callable(callee);
    if (c.m) {
        int n; Value *args = bind_named(c.m, argc, argv, nn, names, nvals, &n);
        return phpn_invoke(c, n, args);
    }
    for (int i = 0; i < phpn_fn_infos_len; i++) {
        const PUserFnInfo *f = &phpn_fn_infos[i];
        if (f->fn != c.fn) continue;
        int n; Value *args = bind_params(f->params, f->n_params, NULL, f->name, argc, argv, nn, names, nvals, &n);
        return phpn_invoke(c, n, args);
    }
    phpn_throwf(&cls_Error, "Named arguments are not supported for this callable");
}

/* new X(...$args) */
void phpn_ctor_spread(Value obj, PClass *cls, int argc, Value *argv) {
    int nn; const char **names; Value *nvals;
    if (!split_bag(&argc, argv, &nn, &names, &nvals)) {
        if (cls->ctor) cls->ctor(obj, cls, argc, argv);
        return;
    }
    const PMethodInfo *m = phpn_find_method(cls, "__construct", 11);
    if (!m || !m->fn) {
        if (nn) phpn_throwf(&cls_Error, "Unknown named parameter $%s", names[0]);
        return;
    }
    int n;
    Value *args = bind_named(m, argc, argv, nn, names, nvals, &n);
    m->fn(obj, cls, n, args);
}

Value phpn_static_call_named(PClass *cls, const char *name, uint32_t len, PClass *scope, Value this_, int argc, Value *argv,
                             int nn, const char *const *names, Value *nvals) {
    bool denied;
    const PMethodInfo *m = resolve_method(cls, name, len, scope, &denied);
    if (!m) {
        const PMethodInfo *magic = phpn_find_method(cls, "__callStatic", 12);
        if (magic) return magic_named(magic, PHPN_NULL, cls, name, len, argc, argv, nn, names, nvals);
        phpn_throwf(&cls_Error, "Call to undefined method %s::%.*s()", cls->name, (int)len, name);
    }
    const PMethodInfo *dmagic = denied ? phpn_find_method(cls, "__callStatic", 12) : NULL;
    if (dmagic) return magic_named(dmagic, PHPN_NULL, cls, name, len, argc, argv, nn, names, nvals);
    if (denied) phpn_throwf(&cls_Error, "Call to %s method %s::%s() from %s%s", vis_name(m->vis), cls->name, m->name,
                            scope ? "scope " : "global scope", scope ? scope->name : "");
    if (m->is_abstract) phpn_throwf(&cls_Error, "Cannot call abstract method %s::%s()", m->decl->name, m->name);
    int n;
    Value *args = bind_named(m, argc, argv, nn, names, nvals, &n);
    if (m->is_static) return m->fn(PHPN_NULL, cls, n, args);
    if (this_.t == T_OBJECT && phpn_instanceof_cls(this_.o->cls, m->decl)) return m->fn(this_, this_.o->cls, n, args);
    phpn_throwf(&cls_Error, "Non-static method %s::%s() cannot be called statically", m->decl->name, m->name);
}

Value *phpn_static_prop(PClass *cls, const char *name, PClass *scope) {
    for (int i = 0; i < cls->n_statics; i++) {
        const PStaticInfo *s = &cls->statics[i];
        if (strcmp(s->name, name) == 0) {
            if (!can_access(s->vis, s->decl, scope))
                phpn_throwf(&cls_Error, "Cannot access %s property %s::$%s", vis_name(s->vis), cls->name, name);
            return s->slot;
        }
    }
    phpn_throwf(&cls_Error, "Access to undeclared static property %s::$%s", cls->name, name);
}

Value phpn_class_const(PClass *cls, const char *name) {
    for (int i = 0; i < cls->n_consts; i++)
        if (strcmp(cls->consts[i].name, name) == 0) return cls->consts[i].get();
    Value v;
    if (phpn_class_const_hook && phpn_class_const_hook(cls, name, &v)) return v;
    phpn_throwf(&cls_Error, "Undefined constant %s::%s", cls->name, name);
}

Value phpn_obj_to_str(Value v) {
    PClass *c = v.o->cls;
    if (!c->tostring) phpn_throwf(&cls_Error, "Object of class %s could not be converted to string", c->name);
    Value s = c->tostring(v, c, 0, NULL);
    if (s.t != T_STRING) phpn_throwf(&cls_TypeError, "%s::__toString(): Return value must be of type string, %s returned", c->name, phpn_type_name(s));
    return s;
}

/* ===================== helpers ===================== */

void phpn_escape(void *p) { __asm__ volatile("" : : "r"(p) : "memory"); }

void phpn_slot_undef(Value obj, int slot) {
    const PPropInfo *p = &obj.o->cls->props[slot];
    phpn_throwf(&cls_Error, "Typed property %s::$%s must not be accessed before initialization", p->decl->name, p->name);
}

/* ===================== foreach ===================== */

void phpn_iter_begin(PIter *it, Value v, PClass *scope) {
    it->kind = 0;
    it->i = 0;
    it->started = false;
    for (int depth = 0; depth < 32; depth++) {
        if (v.t == T_ARRAY) {
            it->kind = 1;
            it->a = v.a;
            v.a->rc++;
            return;
        }
        if (v.t == T_OBJECT && v.o->cls == &cls_Generator) {
            it->kind = 3; /* generator: directly, without method calls */
            it->obj = v;
            return;
        }
        if (v.t == T_OBJECT) {
            PClass *c = v.o->cls;
            const PMethodInfo *gi = phpn_find_method(c, "getIterator", 11);
            /* an IteratorAggregate (even with methods named current() / next(), as IntlBreakIterator) */
            bool isIterator = false;
            for (int k = 0; k < c->n_ifaces; k++)
                if (strcmp(c->ifaces[k]->name, "Iterator") == 0) isIterator = true;
            if (gi && (phpn_find_method(c, "current", 7) == NULL || !isIterator)) {
                v = gi->fn(v, c, 0, NULL);
                continue;
            }
            if (phpn_find_method(c, "valid", 5) && phpn_find_method(c, "current", 7)) {
                it->kind = 2;
                it->obj = v;
                return;
            }
            Value arr = phpn_get_object_vars(v, scope);
            it->kind = 1;
            it->a = arr.a;
            return;
        }
        if (v.t == T_NULL) phpn_warn("foreach() argument must be of type array|object, null given");
        else phpn_warn("foreach() argument must be of type array|object, %s given", phpn_type_name(v));
        return;
    }
}

static Value call0(Value obj, const char *name) {
    const PMethodInfo *m = phpn_find_method(obj.o->cls, name, strlen(name));
    if (!m) phpn_throwf(&cls_Error, "Call to undefined method %s::%s()", obj.o->cls->name, name);
    return m->fn(obj, obj.o->cls, 0, NULL);
}

bool phpn_iter_next_obj(PIter *it, Value *k, Value *v) {
    if (!it->started) { it->started = true; call0(it->obj, "rewind"); }
    else call0(it->obj, "next");
    if (!phpn_truthy(call0(it->obj, "valid"))) return false;
    *v = call0(it->obj, "current");
    *k = call0(it->obj, "key");
    return true;
}

/* ===================== exceptions ===================== */

static void print_uncaught(Value ex) {
    fflush(stdout);
    PClass *c = ex.o->cls;
    PClass *base = phpn_instanceof_cls(c, &cls_Exception) ? &cls_Exception : &cls_Error;
    phpn_try_top = NULL;
    Value file = phpn_to_str(phpn_prop_get_quiet(ex, "file", 4, NULL, base));
    long long line = (long long)phpn_to_int(phpn_prop_get_quiet(ex, "line", 4, NULL, base));
    /* like PHP: "Uncaught " + (string)$ex — __toString (with the previous chain) */
    Value s = PHPN_NULL;
    PTry tr;
    PHPN_TRY(tr);
    if (PHPN_SETJMP(tr.jb) == 0) {
        s = phpn_to_str(ex);
        phpn_try_top = NULL;
    } else {
        phpn_try_top = NULL;
        s = phpn_str_cstr(c->name);
    }
    fprintf(stderr, "PHP Fatal error:  Uncaught %.*s\n  thrown in %.*s on line %lld\n",
            (int)s.len, s.s->data, (int)file.len, file.s->data, line);
}

void phpn_throw(Value ex) {
    if (!phpn_instanceof(ex, &cls_Throwable)) phpn_throwf(&cls_Error, "Can only throw objects");
    if (!phpn_try_top) {
        if (phpn_uncaught_handler(ex)) phpn_terminate(0); /* set_exception_handler(): PHP exits with 0 after it */
        print_uncaught(ex);
        phpn_terminate(255);
    }
    phpn_exception = ex;
    phpn_depth = phpn_try_top->depth;
    phpn_silence = phpn_try_top->silence;
    n_magic_guards = phpn_try_top->guards; /* an exception out of __get/__set ends its guard */
    PHPN_LONGJMP(phpn_try_top->jb, 1);
}

void phpn_throwf(PClass *cls, const char *fmt, ...) {
    char buf[1024];
    va_list ap;
    va_start(ap, fmt);
    vsnprintf(buf, sizeof buf, fmt, ap);
    va_end(ap);
    Value msg = phpn_str_cstr(buf);
    Value ex = phpn_new(cls);
    if (cls->ctor) cls->ctor(ex, cls, 1, &msg);
    phpn_throw(ex);
}
