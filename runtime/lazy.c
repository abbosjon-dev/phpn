/* Lazy objects (PHP 8.4): ReflectionClass::newLazyGhost() / newLazyProxy() / resetAsLazy*() and friends.
 *
 * A lazy object is an ordinary PObj with flags in PObj.lazy (phpn.h) and a PLazy record (initializer, real instance,
 * which slots are lazy) found through a table keyed by the object. The table is weak: the garbage collector marks
 * the record of an object only while the object itself is alive (phpn_lazy_gc_mark, an ephemeron), and drops the
 * entries of dead objects (phpn_lazy_gc_sweep).
 *
 * Uninitialized, the lazy slots hold T_UNDEF: the inline caches of the generated code only read slots that are set,
 * so every access to a lazy property reaches the runtime (object.c: phpn_lazy_target()), which initializes the object
 * first. A ghost is initialized in place (the lazy slots get their default values, then the initializer runs on the
 * object; an exception restores the state from before). A proxy calls its factory and keeps the real instance; from
 * then on its own slots stay T_UNDEF and every property access is forwarded to the instance.
 *
 * The PHP side (validation, ReflectionException messages) is in lib/reflection.php. */
#include "phpn.h"
#include <stdio.h>
#include <stdlib.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

extern uint32_t phpn_next_obj_id;

/* ---------------- the table: open addressing keyed by the object pointer ---------------- */

typedef struct { PObj *o; PLazy *l; } LazyEnt;
#define TOMB ((PObj *)(uintptr_t)1)
static LazyEnt *tab;
static size_t tab_cap, tab_used, tab_live; /* used: live + tombstones */

static inline size_t hash_ptr(const void *p) {
    uintptr_t x = (uintptr_t)p >> 4;
    x ^= x >> 17;
    x *= 0x9E3779B97F4A7C15ull;
    return (size_t)(x ^ (x >> 29));
}

static void tab_rehash(size_t cap) {
    LazyEnt *old = tab;
    size_t ocap = tab_cap;
    tab = calloc(cap, sizeof *tab);
    if (!tab) { fprintf(stderr, "phpn: out of memory\n"); abort(); }
    tab_cap = cap;
    tab_used = tab_live = 0;
    for (size_t i = 0; i < ocap; i++) {
        if (!old[i].o || old[i].o == TOMB) continue;
        size_t h = hash_ptr(old[i].o) & (cap - 1);
        while (tab[h].o) h = (h + 1) & (cap - 1);
        tab[h] = old[i];
        tab_used++;
        tab_live++;
    }
    free(old);
}

static LazyEnt *tab_find(PObj *o) {
    if (!tab_cap) return NULL;
    size_t h = hash_ptr(o) & (tab_cap - 1);
    for (;;) {
        LazyEnt *e = &tab[h];
        if (!e->o) return NULL;
        if (e->o == o) return e;
        h = (h + 1) & (tab_cap - 1);
    }
}

static void tab_put(PObj *o, PLazy *l) {
    LazyEnt *e = tab_find(o);
    if (e) { e->l = l; return; }
    if ((tab_used + 1) * 4 >= tab_cap * 3) tab_rehash(tab_cap ? (tab_live * 4 >= tab_cap ? tab_cap * 2 : tab_cap) : 64);
    size_t h = hash_ptr(o) & (tab_cap - 1);
    while (tab[h].o && tab[h].o != TOMB) h = (h + 1) & (tab_cap - 1);
    if (!tab[h].o) tab_used++;
    tab[h].o = o;
    tab[h].l = l;
    tab_live++;
}

static void tab_del(PObj *o) {
    LazyEnt *e = tab_find(o);
    if (!e) return;
    e->o = TOMB;
    e->l = NULL;
    tab_live--;
}

PLazy *phpn_lazy_info(PObj *o) {
    LazyEnt *e = o->lazy ? tab_find(o) : NULL;
    return e ? e->l : NULL;
}

void phpn_lazy_gc_mark(bool (*marked)(void *), void (*mark)(void *)) {
    if (!tab_live) return;
    for (bool again = true; again;) {
        again = false;
        for (size_t i = 0; i < tab_cap; i++) {
            LazyEnt *e = &tab[i];
            if (!e->o || e->o == TOMB || !e->l) continue;
            if (marked(e->o) && !marked(e->l)) {
                mark(e->l);
                again = true;
            }
        }
    }
}

void phpn_lazy_gc_sweep(bool (*marked)(void *)) {
    if (!tab_live) return;
    for (size_t i = 0; i < tab_cap; i++) {
        LazyEnt *e = &tab[i];
        if (!e->o || e->o == TOMB) continue;
        if (!marked(e->o)) { e->o = TOMB; e->l = NULL; tab_live--; }
    }
    if (tab_used > 16 && tab_live * 4 < tab_used) tab_rehash(tab_cap);
}

/* ---------------- state changes ---------------- */

/* the default values of the class's properties (T_UNDEF: none); a scratch object, as init_props may find the class
 * from the property array (interpreted classes) */
static Value *defaults(PClass *c) {
    PObj *tmp = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)(c->n_props ? c->n_props : 1));
    tmp->cls = c;
    for (int i = 0; i < c->n_props; i++) tmp->props[i].t = T_UNDEF;
    if (c->init_props) c->init_props(tmp->props);
    return tmp->props;
}

static PLazy *new_info(PClass *c) {
    PLazy *l = phpn_alloc(sizeof(PLazy) + (size_t)c->n_props + 1);
    l->init = PHPN_NULL;
    l->inst = PHPN_NULL;
    return l;
}

/* the object is an ordinary one from now on */
static void make_plain(PObj *o) {
    o->lazy = 0;
    tab_del(o);
}

static PObj *resolve(PObj *t) {
    while (t->lazy & OBJ_LAZY_INIT) {
        PLazy *l = phpn_lazy_info(t);
        if (!l || l->inst.t != T_OBJECT) break;
        t = l->inst.o;
    }
    return t;
}

PObj *phpn_lazy_peek(PObj *o) { return resolve(o); }

static bool is_lazy_obj(Value v) { return v.t == T_OBJECT && (v.o->lazy & OBJ_LAZY) && !(v.o->lazy & OBJ_LAZY_INIT); }

static void init_ghost(PObj *o, PLazy *l) {
    PClass *c = o->cls;
    int n = c->n_props;
    Value *saved = phpn_alloc(sizeof(Value) * (size_t)(n ? n : 1));
    memcpy(saved, o->props, sizeof(Value) * (size_t)n);
    PArr *saved_dyn = o->dyn;
    Value *defs = defaults(c);
    for (int i = 0; i < n; i++) if (l->lazy[i]) o->props[i] = defs[i];
    int flags = o->lazy;
    o->lazy = 0; /* initialized while the initializer runs (it may use the object freely) */
    Value self = phpn_obj_value(o);
    PTry tr;
    PHPN_TRY(tr);
    if (PHPN_SETJMP(tr.jb) == 0) {
        Value r = phpn_call_value(l->init, 1, &self);
        phpn_try_top = tr.prev;
        if (r.t != T_NULL) {
            memcpy(o->props, saved, sizeof(Value) * (size_t)n);
            o->dyn = saved_dyn;
            o->lazy = flags;
            phpn_throwf(&cls_TypeError, "Lazy object initializer must return NULL or no value");
        }
    } else {
        phpn_try_top = tr.prev;
        /* the object goes back to its state from before the initializer */
        memcpy(o->props, saved, sizeof(Value) * (size_t)n);
        o->dyn = saved_dyn;
        o->lazy = flags;
        phpn_throw(phpn_exception);
    }
    tab_del(o);
}

static bool proxy_compatible(PClass *proxy, PClass *real) {
    if (proxy == real) return true;
    if (!phpn_instanceof_cls(proxy, real)) return false;
    return proxy->n_props == real->n_props && proxy->dtor == real->dtor && proxy->clone_hook == real->clone_hook;
}

static void init_proxy(PObj *o, PLazy *l) {
    PClass *c = o->cls;
    int n = c->n_props;
    /* while the factory runs, the proxy is an ordinary object; what the factory changes in it is undone after */
    Value *saved = phpn_alloc(sizeof(Value) * (size_t)(n ? n : 1));
    memcpy(saved, o->props, sizeof(Value) * (size_t)n);
    PArr *saved_dyn = o->dyn;
    int flags = o->lazy;
    o->lazy = 0;
    Value self = phpn_obj_value(o);
    PTry tr;
    PHPN_TRY(tr);
    Value r;
    if (PHPN_SETJMP(tr.jb) == 0) {
        r = phpn_call_value(l->init, 1, &self);
        phpn_try_top = tr.prev;
    } else {
        phpn_try_top = tr.prev;
        memcpy(o->props, saved, sizeof(Value) * (size_t)n);
        o->dyn = saved_dyn;
        o->lazy = flags;
        phpn_throw(phpn_exception);
    }
    memcpy(o->props, saved, sizeof(Value) * (size_t)n);
    o->dyn = saved_dyn;
    o->lazy = flags;
    if (r.t != T_OBJECT)
        phpn_throwf(&cls_TypeError, "Lazy proxy factory must return an instance of a class compatible with %s, %s returned", c->name,
                    phpn_value_name(r));
    if (is_lazy_obj(r)) phpn_throwf(&cls_Error, "Lazy proxy factory must return a non-lazy object");
    if (!proxy_compatible(c, r.o->cls))
        phpn_throwf(&cls_TypeError, "The real instance class %s is not compatible with the proxy class %s. The proxy must be a instance of "
                    "the same class as the real instance, or a sub-class with no additional properties, and no overrides of the "
                    "__destructor or __clone methods.", r.o->cls->name, c->name);
    /* every access goes to the instance from now on: the proxy's own values are dropped */
    for (int i = 0; i < n; i++) { o->props[i].t = T_UNDEF; l->lazy[i] = 1; }
    o->dyn = NULL;
    l->inst = r;
    l->init = PHPN_NULL;
    o->lazy = OBJ_LAZY_PROXY | OBJ_LAZY_INIT;
}

PObj *phpn_lazy_init(PObj *o) {
    if (!o->lazy || (o->lazy & OBJ_LAZY_RUNNING)) return o;
    LazyEnt *e = tab_find(o);
    PLazy *l = e ? e->l : NULL;
    if (!l) { o->lazy = 0; return o; }
    if (!(o->lazy & OBJ_LAZY_INIT)) {
        if (!(o->lazy & OBJ_LAZY_PROXY)) {
            init_ghost(o, l);
            return o;
        }
        init_proxy(o, l);
    }
    /* an initialized proxy: its instance (which may be a lazy object itself) */
    return l->inst.t == T_OBJECT ? phpn_lazy_init(l->inst.o) : o;
}

PObj *phpn_lazy_instance(PObj *o) {
    PLazy *l = (o->lazy & OBJ_LAZY_INIT) ? phpn_lazy_info(o) : NULL;
    return l && l->inst.t == T_OBJECT ? l->inst.o : o;
}

/* markLazyObjectAsInitialized(): the lazy properties get their default values, no initializer runs */
static void mark_initialized(PObj *o) {
    PLazy *l = phpn_lazy_info(o);
    if (!l || !(o->lazy & OBJ_LAZY)) return;
    PClass *c = o->cls;
    int n = c->n_props;
    Value *defs = defaults(c);
    for (int i = 0; i < n; i++) if (l->lazy[i]) o->props[i] = defs[i];
    make_plain(o);
}

/* clone of a lazy object: initializes it; a proxy's clone is a new initialized proxy for a clone of the instance */
bool phpn_lazy_clone(PObj *src, Value *out) {
    phpn_lazy_init(src);
    if (!(src->lazy & OBJ_LAZY_INIT)) return false;
    PLazy *l = phpn_lazy_info(src);
    PClass *c = src->cls;
    Value inst = phpn_clone(l->inst);
    PObj *o = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)c->n_props);
    o->cls = c;
    o->id = phpn_next_obj_id++;
    o->dyn = NULL;
    PLazy *nl = new_info(c);
    for (int i = 0; i < c->n_props; i++) { o->props[i].t = T_UNDEF; nl->lazy[i] = 1; }
    nl->n_lazy = (uint32_t)c->n_props;
    nl->inst = inst;
    nl->options = l->options;
    o->lazy = OBJ_LAZY_PROXY | OBJ_LAZY_INIT;
    tab_put(o, nl);
    *out = phpn_obj_value(o);
    return true;
}

/* ---------------- builtins for lib/reflection.php ---------------- */

/* __lazy_state($obj): 0 not lazy, 1 uninitialized ghost, 2 uninitialized proxy, 3 initialized proxy */
PHPN_BUILTIN(__lazy_state) {
    (void)self_; (void)argc;
    Value v = ARG(0);
    if (v.t != T_OBJECT || !v.o->lazy) return phpn_int(0);
    if (v.o->lazy & OBJ_LAZY_INIT) return phpn_int(3);
    return phpn_int(v.o->lazy & OBJ_LAZY_PROXY ? 2 : 1);
}

/* __lazy_make($objectOrClass, $initializer, $options, $proxy, $class): a new lazy object of class $objectOrClass, or
 * $object made lazy again (its properties declared by $class and its parents are reset; dynamic ones are dropped) */
PHPN_BUILTIN(__lazy_make) {
    (void)self_; (void)argc;
    Value target = ARG(0);
    bool proxy = phpn_truthy(ARG(3));
    Value cn = S(ARG(4));
    PClass *rc = phpn_class_lookup(cn.s->data, cn.len, true);
    for (PClass *k = rc; k; k = k->parent) {
        if (!(k->flags & CLS_INTERNAL) || k == &cls_stdClass) continue;
        if (k == rc) phpn_throwf(&cls_Error, "Cannot make instance of internal class lazy: %s is internal", k->name);
        phpn_throwf(&cls_Error, "Cannot make instance of internal class lazy: %s inherits internal class %s", rc->name, k->name);
    }
    PObj *o;
    PClass *c;
    bool fresh = target.t != T_OBJECT;
    if (fresh) {
        c = rc;
        o = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)c->n_props);
        o->cls = c;
        o->id = phpn_next_obj_id++;
        o->dyn = NULL;
        if (c->init_props) c->init_props(o->props);
        if (c->dtor) phpn_gc_register_finalizer(o);
    } else {
        o = target.o;
        c = o->cls;
        if (o->lazy) make_plain(o);
        o->dyn = NULL;
    }
    PLazy *l = new_info(c);
    uint32_t n = 0;
    for (int i = 0; i < c->n_props; i++) {
        const PPropInfo *p = &c->props[i];
        if (p->pflags & PF_VIRTUAL) continue;
        if (!fresh) {
            if (i >= rc->n_props) continue; /* declared by a subclass of the reflected class: kept */
            /* an initialized readonly property of a final class cannot be overridden by a subclass: kept */
            if (p->readonly && (c->flags & CLS_FINAL) && o->props[i].t != T_UNDEF) continue;
        }
        o->props[i].t = T_UNDEF;
        l->lazy[i] = 1;
        n++;
    }
    if (!n) return phpn_obj_value(o); /* nothing to initialize: an ordinary object */
    l->n_lazy = n;
    l->init = ARG(1);
    l->options = (int)phpn_to_int(ARG(2));
    o->lazy = OBJ_LAZY | (proxy ? OBJ_LAZY_PROXY : 0);
    tab_put(o, l);
    return phpn_obj_value(o);
}

/* __lazy_init($obj, $markOnly): initializeLazyObject() (the object, or the real instance of a proxy) /
 * markLazyObjectAsInitialized() */
PHPN_BUILTIN(__lazy_init) {
    (void)self_; (void)argc;
    Value v = ARG(0);
    if (v.t != T_OBJECT || !v.o->lazy) return v;
    if (phpn_truthy(ARG(1))) {
        if (v.o->lazy & OBJ_LAZY_INIT) return phpn_obj_value(resolve(v.o));
        mark_initialized(v.o);
        return v;
    }
    return phpn_obj_value(phpn_lazy_init(v.o));
}

/* __lazy_initializer($obj): the initializer of an uninitialized lazy object, else null */
PHPN_BUILTIN(__lazy_initializer) {
    (void)self_; (void)argc;
    Value v = ARG(0);
    if (v.t != T_OBJECT || !(v.o->lazy & OBJ_LAZY) || (v.o->lazy & OBJ_LAZY_INIT)) return PHPN_NULL;
    PLazy *l = phpn_lazy_info(v.o);
    return l ? l->init : PHPN_NULL;
}

/* __lazy_prop($obj, $class, $name, $op, $value): the slot of $class's property $name in $obj, then
 *   op 0: skipLazyInitialization() (default value), 1: setRawValueWithoutLazyInitialization($value), 2: isLazy()
 * Returns -1 when the class has no such (non-static, non-virtual) instance property: -2 virtual; otherwise op 2's
 * answer (0/1) or 0. */
PHPN_BUILTIN(__lazy_prop) {
    (void)self_; (void)argc;
    Value ov = ARG(0);
    Value cn = S(ARG(1)), nm = S(ARG(2));
    int op = (int)phpn_to_int(ARG(3));
    PClass *dc = phpn_class_lookup(cn.s->data, cn.len, true);
    PObj *o = ov.o;
    if (o->lazy & OBJ_LAZY_INIT) o = resolve(o); /* an initialized proxy: its real instance */
    PClass *c = o->cls;
    int slot = -1;
    for (int i = c->n_props - 1; i >= 0; i--) {
        const PPropInfo *p = &c->props[i];
        if (p->len != nm.len || memcmp(p->name, nm.s->data, nm.len) != 0) continue;
        if (p->vis == VIS_PRIVATE && p->decl != dc) continue;
        slot = i;
        break;
    }
    if (slot < 0) return phpn_int(-1);
    const PPropInfo *p = &c->props[slot];
    if (p->pflags & PF_VIRTUAL) return phpn_int(-2);
    PLazy *l = (o->lazy & OBJ_LAZY) && !(o->lazy & OBJ_LAZY_INIT) ? phpn_lazy_info(o) : NULL;
    if (op == 2) {
        return phpn_int(l && l->lazy[slot] ? 1 : 0);
    }
    Value v;
    if (op == 0) {
        if (!l || !l->lazy[slot]) return phpn_int(0);
        v = defaults(o->cls)[slot];
    } else {
        if (p->readonly && o->props[slot].t != T_UNDEF)
            phpn_throwf(&cls_Error, "Cannot modify readonly property %s::$%s", p->decl->name, p->name);
        v = phpn_copy(phpn_deref(ARG(4)));
        if (p->ty) v = phpn_prop_check(v, p->ty, p->strict, p->decl->name, p->name);
    }
    o->props[slot] = v;
    if (l && l->lazy[slot]) {
        l->lazy[slot] = 0;
        if (--l->n_lazy == 0) make_plain(o); /* every property is set: no longer lazy */
    }
    return phpn_int(0);
}
