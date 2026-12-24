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
int phpn_icall_depth = -1;
int phpn_silence = 0;
int phpn_silence_epoch = 0;
/* ini settings (runtime/ob.c): as in the production php.ini; zend.assertions is set by the generated code when the
 * program is compiled with assertions */
bool phpn_exception_ignore_args = true;
int phpn_exception_string_param_max_len = 0;
int phpn_assertions = -1;

char *phpn_stack_mark = NULL;

void phpn_depth_overflow(void) {
    phpn_depth = PHPN_MAX_DEPTH - 50; /* room to create the Error object */
    phpn_throwf(&cls_Error, "Maximum call stack size of %d frames reached. Infinite recursion?", PHPN_MAX_DEPTH);
}

Value *phpn_argv_insert(int argc, const Value *argv, int pos, const Value *v) {
    Value *r = phpn_alloc(sizeof(Value) * (size_t)(argc + 1));
    for (int i = 0, k = 0; i <= argc; i++) r[i] = i == pos ? *v : argv[k++];
    return r;
}

/* the arguments of a frame, as the "args" of a stack trace */
static Value frame_args(const PFrame *f) {
    PArr *a = phpn_arr_new(f->argc > 0 ? (uint32_t)f->argc : 1);
    for (int i = 0; i < f->argc; i++) {
        Value v = phpn_deref(f->argv[i]);
        if (v.t == T_UNDEF) continue; /* a skipped optional argument (named arguments) */
        if (f->fi->sensitive & (1ull << (i < 63 ? i : 63))) {
            PClass *c = phpn_class_find("SensitiveParameterValue", 23);
            if (c) {
                Value o = phpn_new(c), arg = phpn_copy(v);
                phpn_method_call_slow(o, "__construct", 11, NULL, c, 1, &arg);
                v = o;
            }
        }
        phpn_arr_push(a, phpn_copy(v));
    }
    return phpn_arr_value(a);
}

/* An array in PHP getTrace() format from the current call stack */
Value phpn_build_trace(void) {
    PArr *arr = phpn_arr_new(phpn_depth > 0 ? (uint32_t)phpn_depth : 1);
    for (int i = phpn_depth - 1; i >= 0; i--) {
        PFrame *f = &phpn_frames[i];
        PArr *e = phpn_arr_new(6);
        unsigned loc = (unsigned)f->line;
        /* called by a builtin: "[internal function]" (line 0: a fiber's function, called by the Fiber) */
        if (!(i > 0 && phpn_frames[i - 1].fi->internal) && loc != 0) {
            phpn_arr_set(e, phpn_str_cstr("file"), phpn_str_cstr(phpn_files[PHPN_LOC_FILE(loc)]));
            phpn_arr_set(e, phpn_str_cstr("line"), phpn_int(PHPN_LOC_LINE(loc)));
        }
        phpn_arr_set(e, phpn_str_cstr("function"), phpn_str_cstr(f->fi->fn));
        if (f->fi->cls) {
            phpn_arr_set(e, phpn_str_cstr("class"), phpn_str_cstr(f->fi->cls));
            phpn_arr_set(e, phpn_str_cstr("type"), phpn_str_cstr(f->fi->type));
        }
        if (!phpn_exception_ignore_args) phpn_arr_set(e, phpn_str_cstr("args"), frame_args(f));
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
        if (!(i > 0 && phpn_frames[i - 1].fi->internal) && loc != 0) {
            phpn_arr_set(e, phpn_str_cstr("file"), phpn_str_cstr(phpn_files[PHPN_LOC_FILE(loc)]));
            phpn_arr_set(e, phpn_str_cstr("line"), phpn_int(PHPN_LOC_LINE(loc)));
        }
        phpn_arr_set(e, phpn_str_cstr("function"), phpn_str_cstr(f->fi->fn));
        if (f->fi->cls) {
            phpn_arr_set(e, phpn_str_cstr("class"), phpn_str_cstr(f->fi->cls));
            if ((options & 1) && f->obj) phpn_arr_set(e, phpn_str_cstr("object"), phpn_obj_value(f->obj));
            phpn_arr_set(e, phpn_str_cstr("type"), phpn_str_cstr(f->fi->type));
        }
        if (!(options & 2)) phpn_arr_set(e, phpn_str_cstr("args"), frame_args(f));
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

static PClass *class_find(const char *name, size_t len);

/* class_alias($class, $alias, $autoload = true): another name for a class (aliases with names known at build time
 * are resolved by the compiler as well, see CodeGen::classAliases()) */
PHPN_BUILTIN(class_alias) {
    (void)self_;
    Value cn = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    Value an = argv[1].t == T_STRING ? argv[1] : phpn_to_str(argv[1]);
    bool load = argc < 3 || phpn_truthy(argv[2]);
    PClass *c = load ? phpn_class_lookup(cn.s->data, cn.len, false) : phpn_class_find(cn.s->data, cn.len);
    if (!c) {
        phpn_warn("Class \"%.*s\" not found", (int)cn.len, cn.s->data);
        return phpn_bool(false);
    }
    const char *a = an.s->data;
    size_t alen = an.len;
    if (alen && *a == '\\') { a++; alen--; }
    phpn_reserved_name_deprecation(a, alen, "a class alias");
    {
        static const char *const reserved[] = {"self", "static", "parent", "bool", "false", "float", "int", "null", "string", "true",
            "void", "never", "iterable", "object", "mixed", "array", "callable"};
        const char *sh = a + alen;
        while (sh > a && sh[-1] != '\\') sh--;
        size_t shn = (size_t)(a + alen - sh);
        for (size_t i = 0; i < sizeof reserved / sizeof *reserved; i++)
            if (strlen(reserved[i]) == shn && strncasecmp(reserved[i], sh, shn) == 0)
                phpn_fatal("Cannot use \"%.*s\" as a class alias as it is reserved", (int)alen, a);
    }
    if (class_find(a, alen)) {
        phpn_warn("Cannot redeclare class %.*s", (int)alen, a);
        return phpn_bool(false);
    }
    phpn_class_alias_add(a, alen, c);
    return phpn_bool(true);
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

/* the classes compiled into the program, and those declared at run time (aliases, eval()'d classes) */
static PClass *class_find(const char *name, size_t len) {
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
    if (memchr(name, 0, len)) /* the whole name of an anonymous class (get_class()) */
        for (int i = 0; i < phpn_class_table_len; i++) {
            PClass *c = phpn_class_table[i].cls;
            if (c && phpn_anon_name_len(c->name) == len && memcmp(c->name, name, len) == 0) return c;
        }
    return NULL;
}

/* ---- spl_autoload_register(): the loaders run, in order, for a class name that is not known (classes are
 * resolved at compile time; this covers names made at run time: new $name, class_exists(), eval()'d code) ---- */
static Value autoloaders; /* list of callables (T_NULL: none registered yet) */
static struct { const char *name; size_t len; } autoloading[64];
static int n_autoloading;

static bool valid_class_name(const char *s, size_t n) {
    if (!n) return false;
    for (size_t i = 0; i < n; i++) {
        unsigned char ch = (unsigned char)s[i];
        if (!(ch == '_' || ch == '\\' || ch >= 0x80 || (ch >= '0' && ch <= '9') || ((ch | 0x20) >= 'a' && (ch | 0x20) <= 'z'))) return false;
    }
    return true;
}

static PClass *autoload(const char *name, size_t len) {
    if (autoloaders.t != T_ARRAY || !autoloaders.a->count || !valid_class_name(name, len)) return NULL;
    for (int i = 0; i < n_autoloading; i++) /* a loader that needs the class it is loading: not again */
        if (autoloading[i].len == len && strncasecmp(autoloading[i].name, name, len) == 0) return NULL;
    if (n_autoloading >= 64) return NULL;
    Value nm = phpn_str(name, len);
    autoloading[n_autoloading].name = nm.s->data;
    autoloading[n_autoloading].len = len;
    n_autoloading++;
    PArr *loaders = autoloaders.a;
    loaders->rc++; /* a loader may (un)register loaders: the list as it was */
    PClass *c = NULL;
    PTry tr;
    PHPN_TRY(tr);
    if (PHPN_SETJMP(tr.jb) == 0) {
        for (uint32_t i = 0; i < loaders->used && !c; i++) {
            if (loaders->e[i].key.t == T_UNDEF) continue;
            Value arg = nm;
            phpn_call_value(loaders->e[i].val, 1, &arg);
            c = class_find(name, len);
        }
        phpn_try_top = tr.prev;
    } else {
        phpn_try_top = tr.prev;
        loaders->rc--;
        n_autoloading--;
        phpn_throw(phpn_exception);
    }
    loaders->rc--;
    n_autoloading--;
    return c;
}

PClass *phpn_class_find(const char *name, size_t len) {
    if (len && name[0] == '\\') { name++; len--; }
    return class_find(name, len);
}

PClass *phpn_class_lookup(const char *name, size_t len, bool fatal) {
    if (len && name[0] == '\\') { name++; len--; }
    PClass *c = class_find(name, len);
    if (!c && autoloaders.t == T_ARRAY) c = autoload(name, len);
    if (!c && fatal) phpn_throwf(&cls_Error, "Class \"%.*s\" not found", (int)len, name);
    return c;
}

/* two callables that name the same function or method (spl_autoload_register() keeps one of each) */
static bool same_callable(Value a, Value b) {
    if (a.t == T_STRING && b.t == T_STRING) {
        const char *x = a.s->data, *y = b.s->data;
        size_t xn = a.len, yn = b.len;
        if (xn && *x == '\\') { x++; xn--; }
        if (yn && *y == '\\') { y++; yn--; }
        return xn == yn && strncasecmp(x, y, xn) == 0;
    }
    if (a.t == T_ARRAY && b.t == T_ARRAY && a.a->count == 2 && b.a->count == 2) {
        Value *a0 = phpn_arr_lookup(a.a, phpn_int(0)), *a1 = phpn_arr_lookup(a.a, phpn_int(1));
        Value *b0 = phpn_arr_lookup(b.a, phpn_int(0)), *b1 = phpn_arr_lookup(b.a, phpn_int(1));
        if (!a0 || !a1 || !b0 || !b1) return false;
        Value x0 = phpn_deref(*a0), y0 = phpn_deref(*b0);
        bool same0 = (x0.t == T_OBJECT && y0.t == T_OBJECT && x0.o == y0.o) || (x0.t == T_STRING && y0.t == T_STRING && same_callable(x0, y0));
        return same0 && same_callable(phpn_deref(*a1), phpn_deref(*b1));
    }
    if (a.t == T_CLOSURE && b.t == T_CLOSURE) return a.c == b.c;
    if (a.t == T_OBJECT && b.t == T_OBJECT) return a.o == b.o;
    return false;
}

static bool autoload_find(Value f, uint32_t *at) {
    if (autoloaders.t != T_ARRAY) return false;
    PArr *a = autoloaders.a;
    for (uint32_t i = 0; i < a->used; i++)
        if (a->e[i].key.t != T_UNDEF && same_callable(a->e[i].val, f)) { *at = i; return true; }
    return false;
}

PHPN_BUILTIN(spl_autoload_register) {
    (void)self_;
    Value f = argc > 0 ? argv[0] : PHPN_NULL;
    if (f.t == T_NULL) f = phpn_str_cstr("spl_autoload");
    else if (!phpn_is_callable_value(f)) {
        if (f.t == T_STRING && !memmem(f.s->data, f.len, "::", 2))
            phpn_throwf(&cls_TypeError, "spl_autoload_register(): Argument #1 ($callback) must be a valid callback or null, function \"%.*s\" "
                        "not found or invalid function name", (int)f.len, f.s->data);
        phpn_throwf(&cls_TypeError, "spl_autoload_register(): Argument #1 ($callback) must be a valid callback or null, no array or string given");
    }
    if (argc > 1 && !phpn_truthy(argv[1]))
        phpn_error(8, "spl_autoload_register(): Argument #2 ($do_throw) has been ignored, spl_autoload_register() will always throw");
    bool prepend = argc > 2 && phpn_truthy(argv[2]);
    if (autoloaders.t != T_ARRAY) {
        static bool rooted;
        if (!rooted) { phpn_gc_add_root(&autoloaders, sizeof(Value)); rooted = true; }
        autoloaders = phpn_arr(4);
    }
    uint32_t at;
    if (autoload_find(f, &at)) return phpn_bool(true);
    phpn_sep(&autoloaders);
    Value nl = phpn_arr(autoloaders.a->count + 1);
    if (prepend) phpn_arr_push(nl.a, phpn_copy(f));
    for (uint32_t i = 0; i < autoloaders.a->used; i++)
        if (autoloaders.a->e[i].key.t != T_UNDEF) phpn_arr_push(nl.a, autoloaders.a->e[i].val);
    if (!prepend) phpn_arr_push(nl.a, phpn_copy(f));
    autoloaders = nl;
    return phpn_bool(true);
}

PHPN_BUILTIN(spl_autoload_unregister) {
    (void)self_; (void)argc;
    uint32_t at;
    if (!autoload_find(argv[0], &at)) return phpn_bool(false);
    Value nl = phpn_arr(autoloaders.a->count);
    for (uint32_t i = 0; i < autoloaders.a->used; i++)
        if (i != at && autoloaders.a->e[i].key.t != T_UNDEF) phpn_arr_push(nl.a, autoloaders.a->e[i].val);
    autoloaders = nl;
    return phpn_bool(true);
}

PHPN_BUILTIN(spl_autoload_functions) {
    (void)self_; (void)argc; (void)argv;
    if (autoloaders.t != T_ARRAY) return phpn_arr(0);
    return phpn_copy(autoloaders);
}

PHPN_BUILTIN(spl_autoload_call) {
    (void)self_; (void)argc;
    Value n = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    const char *s = n.s->data;
    size_t len = n.len;
    if (len && *s == '\\') { s++; len--; }
    if (!class_find(s, len)) autoload(s, len);
    return PHPN_NULL;
}

/* the default loader (spl_autoload_register() without a callback): PHP includes <class>.inc / <class>.php from the
 * include path; a compiled program has its classes already, so it finds nothing */
static Value autoload_exts;
PHPN_BUILTIN(spl_autoload) { (void)self_; (void)argc; (void)argv; return PHPN_NULL; }
PHPN_BUILTIN(spl_autoload_extensions) {
    (void)self_;
    if (autoload_exts.t != T_STRING) { phpn_gc_add_root(&autoload_exts, sizeof(Value)); autoload_exts = phpn_str_cstr(".inc,.php"); }
    if (argc > 0 && argv[0].t != T_NULL) autoload_exts = argv[0].t == T_STRING ? argv[0] : phpn_to_str(argv[0]);
    return autoload_exts;
}

bool phpn_instanceof_value(Value v, Value cls) {
    if (v.t != T_OBJECT) return false;
    if (cls.t == T_OBJECT) return phpn_instanceof_cls(v.o->cls, cls.o->cls);
    if (cls.t != T_STRING) phpn_throwf(&cls_Error, "Class name must be a valid object or a string");
    PClass *c = phpn_class_find(cls.s->data, cls.len);
    return c && phpn_instanceof_cls(v.o->cls, c);
}

PClass *phpn_class_of_object(Value v) {
    v = phpn_deref(v);
    if (v.t == T_OBJECT) return v.o->cls;
    phpn_throwf(&cls_TypeError, "Cannot use \"::class\" on %s", phpn_type_name(v));
}

Value phpn_object_class_name(Value v) {
    v = phpn_deref(v);
    if (v.t == T_CLOSURE) return phpn_str("Closure", 7);
    return phpn_class_name(phpn_class_of_object(v));
}

PClass *phpn_class_of_value(Value v) {
    if (v.t == T_OBJECT) return v.o->cls;
    if (v.t == T_STRING) return phpn_class_lookup(v.s->data, v.len, true);
    phpn_throwf(&cls_Error, "Cannot use value of type %s as class name", phpn_type_name(v));
}

/* self / parent in a closure created outside a class: from the class it is bound to */
PClass *phpn_dyn_scope_class(PClass *scope, int parent) {
    if (!scope) phpn_throwf(&cls_Error, "Cannot use \"%s\" when no class scope is active", parent ? "parent" : "self");
    if (parent && !scope->parent) phpn_throwf(&cls_Error, "Cannot use \"parent\" when current class scope has no parent");
    return parent ? scope->parent : scope;
}

/* Foo::{$name}: the name must be a string; "class" is the class name */
Value phpn_class_const_dyn(PClass *cls, Value name) {
    if (name.t != T_STRING) phpn_throwf(&cls_TypeError, "Cannot use value of type %s as class constant name", phpn_type_name(name));
    if (name.len == 5 && strncasecmp(name.s->data, "class", 5) == 0) return phpn_class_name(cls);
    char *n = phpn_alloc_atomic(name.len + 1);
    memcpy(n, name.s->data, name.len);
    n[name.len] = 0;
    return phpn_class_const(cls, n);
}

Value phpn_class_name(PClass *c) { return phpn_str(c->name, phpn_cname_len(c->name)); }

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
        phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($value) must be of type int, %s given", fn, phpn_value_name(v));
    }
    if (v.t == T_STRING) return v;
    if (v.t == T_INT || v.t == T_FLOAT || v.t == T_BOOL) return phpn_to_str(v);
    phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($value) must be of type string, %s given", fn, phpn_value_name(v));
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

static PObj *reinit_obj; /* clone with / __clone(): readonly properties of this object may be set again */

Value phpn_clone(Value v) {
    if (v.t == T_CLOSURE) { /* a copy of the closure: same function, bindings and captured values */
        PClosure *src = v.c;
        PClosure *c = phpn_alloc(sizeof(PClosure) + sizeof(Value) * (size_t)src->n);
        memcpy(c, src, sizeof(PClosure) + sizeof(Value) * (size_t)src->n);
        for (int i = 0; i < src->n; i++) c->cap[i] = phpn_copy(src->cap[i]);
        c->id = phpn_next_obj_id++;
        Value r = v;
        r.c = c;
        return r;
    }
    if (v.t != T_OBJECT)
        phpn_throwf(&cls_TypeError, "clone(): Argument #1 ($object) must be of type object, %s given", phpn_value_name(v));
    PObj *src = v.o;
    if (__builtin_expect(src->lazy != 0, 0)) {
        Value r;
        if (phpn_lazy_clone(src, &r)) return r;
    }
    PClass *c = src->cls;
    if (c->flags & CLS_ENUM || c == &cls_Generator) phpn_throwf(&cls_Error, "Trying to clone an uncloneable object of class %s", c->name);
    PObj *o = phpn_alloc(sizeof(PObj) + sizeof(Value) * (size_t)c->n_props);
    o->cls = c;
    o->id = phpn_next_obj_id++;
    o->dyn = src->dyn ? phpn_arr_dup(src->dyn) : NULL;
    for (int i = 0; i < c->n_props; i++) o->props[i] = phpn_slot_copy(src->props[i], true);
    if (c->dtor) phpn_gc_register_finalizer(o);
    Value r = phpn_obj_value(o);
    if (c->clone_hook) {
        PObj *saved = reinit_obj;
        reinit_obj = o;
        c->clone_hook(r, c, 0, NULL);
        reinit_obj = saved;
    }
    return r;
}

/* ===================== properties ===================== */

/* prevent __get/__set recursion: (object, name, kind) tuple */
typedef struct { PObj *o; const char *name; uint32_t len; int kind; } MagicGuard;
#define MAGIC_GUARDS_MAX 1024
static MagicGuard magic_guards[MAGIC_GUARDS_MAX];
int phpn_magic_guards_n = 0;
#define n_magic_guards phpn_magic_guards_n

#define REC_GUARD_KIND 1000
/* a lazy proxy and its real instance share their __get/__set/__isset/__unset guards (as in PHP) */
static PObj *guard_owner(PObj *o, int kind) {
    return kind != REC_GUARD_KIND && (o->lazy & OBJ_LAZY_PROXY) ? phpn_lazy_peek(o) : o;
}
static bool guard_active(PObj *o, const char *name, uint32_t len, int kind) {
    PObj *ow = NULL;
    for (int i = 0; i < n_magic_guards; i++) {
        MagicGuard *g = &magic_guards[i];
        if (g->kind != kind || g->len != len || (len != 0 && memcmp(g->name, name, len) != 0)) continue;
        if (g->o == o) return true;
        if (kind != REC_GUARD_KIND) {
            if (!ow) ow = guard_owner(o, kind);
            if (guard_owner(g->o, kind) == ow) return true;
        }
    }
    return false;
}

/* var_dump(), print_r(), var_export(), debug_zval_dump(): an array or object that is being shown already is a recursion.
 * The entries live with the __get/__set guards, so an exception out of the dump drops them as well */
bool phpn_rec_enter(const void *p) {
    if (guard_active((PObj *)p, NULL, 0, REC_GUARD_KIND)) return false;
    /* too deep to track: shown as a recursion, so that a cycle longer than the table cannot dump forever */
    if (n_magic_guards >= MAGIC_GUARDS_MAX) return false;
    MagicGuard *g = &magic_guards[n_magic_guards++];
    g->o = (PObj *)p; g->name = NULL; g->len = 0; g->kind = REC_GUARD_KIND;
    return true;
}
bool phpn_rec_active(const void *p) { return guard_active((PObj *)p, NULL, 0, REC_GUARD_KIND); }
void phpn_rec_leave(const void *p) {
    if (n_magic_guards > 0 && magic_guards[n_magic_guards - 1].o == p && magic_guards[n_magic_guards - 1].kind == REC_GUARD_KIND) n_magic_guards--;
}

/* calls the magic method if it exists and there is no recursion */
/* kind 0..3: __get, __set, __isset, __unset (a class's methods do not change once it is declared) */
static const PMethodInfo *magic_of(PClass *c, int kind, const char *mname) {
    if (!(c->magic_known & (1u << kind))) {
        c->magic_m[kind] = phpn_find_method(c, mname, strlen(mname));
        c->magic_known |= 1u << kind;
    }
    return c->magic_m[kind];
}

/* the property name passed to __get/__set/__isset/__unset as a string: the same names come again and again (a
 * constant at the access site), so the strings are kept in a small cache keyed by the name's address and checked by
 * content (strings are immutable) instead of being made anew on every call */
static struct { const char *p; uint32_t len; Value s; } magic_names[64];
static bool magic_names_rooted;

static Value magic_name(const char *name, uint32_t len) {
    size_t i = (((uintptr_t)name >> 3) ^ len) & 63;
    if (magic_names[i].p == name && magic_names[i].len == len && memcmp(magic_names[i].s.s->data, name, len) == 0)
        return magic_names[i].s;
    if (!magic_names_rooted) {
        phpn_gc_add_root(magic_names, sizeof magic_names);
        magic_names_rooted = true;
    }
    Value s = phpn_str(name, len);
    magic_names[i].p = name;
    magic_names[i].len = len;
    magic_names[i].s = s;
    return s;
}

static bool call_magic(PObj *o, const char *mname, int kind, const char *name, uint32_t len, int argc, Value *extra, Value *out) {
    const PMethodInfo *m = kind >= 0 && kind < 4 ? magic_of(o->cls, kind, mname) : phpn_find_method(o->cls, mname, strlen(mname));
    if (!m || guard_active(o, name, len, kind) || n_magic_guards >= MAGIC_GUARDS_MAX) return false;
    MagicGuard *g = &magic_guards[n_magic_guards++];
    g->o = o; g->name = name; g->len = len; g->kind = kind;
    Value args[2] = {magic_name(name, len), argc > 1 ? *extra : PHPN_NULL};
    Value r = m->fn(phpn_obj_value(o), o->cls, argc, args);
    n_magic_guards--;
    if (out) *out = r;
    return true;
}

/* Finds the property slot: -1 = undeclared (dynamic), -2 = access denied */
/* strict_types of the file running now (a write through a reference is checked by the rules of the writing code) */
static bool cur_strict(void) { return phpn_files_strict[PHPN_LOC_FILE(phpn_line)]; }

/* a slot that stops holding a reference (the reference stops being bound to the property's type) */
static void slot_release(Value *v, const PPropInfo *p) {
    if (v->t == T_REF) {
        PBox *b = phpn_box_of(v->p);
        if (b) { b->rc--; phpn_box_del_ty(b, p); }
    }
}

/* phpn_obj_props_each() passes references on (get_object_vars()); off: their values */
bool phpn_props_keep_refs;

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
    if (slot >= 0 && !(o->cls->props[slot].pflags & PF_HOOKED)) phpn_pc_set(cache, o->cls, slot);
    return slot;
}

static bool hook_active(PObj *o, const PPropInfo *p);

/* the object a property access on a lazy object works on. An uninitialized object is initialized for a lazy
 * property, or for a name it does not declare that no magic method handles; a property that is not lazy (skipped,
 * set without initialization) and a hooked one (its hook runs first) are accessed as they are. An initialized proxy
 * forwards everything to its real instance. */
Value phpn_lazy_target(Value obj, const char *name, uint32_t len, PClass *scope, int kind) {
    PObj *o = obj.o;
    if (!(o->lazy & OBJ_LAZY) || (o->lazy & OBJ_LAZY_RUNNING)) {
        if ((o->lazy & OBJ_LAZY_INIT) && (o->lazy & OBJ_LAZY_PROXY)) {
            /* an initialized proxy: a name its class does not declare (or that the scope may not see) goes to the
             * proxy's own magic method, unless that method is already running for the name (on the proxy or on the
             * real instance: the access then reads the real instance, GH-18038 / GH-21478) */
            int denied;
            int slot = find_prop(o->cls, name, len, scope, &denied);
            if (slot < 0) {
                static const char *const magic[] = {"__get", "__set", "__isset", "__unset"};
                const char *m = magic[kind & 3];
                if (phpn_find_method(o->cls, m, strlen(m)) && !guard_active(o, name, len, kind & 3)) return obj;
                if (kind == 4 && magic_of(o->cls, 2, "__isset") && !guard_active(o, name, len, 2)) return obj;
            }
        }
        if (o->lazy & OBJ_LAZY_INIT) {
            PObj *t = phpn_lazy_init(o);
            if (t != o) {
                Value tv = phpn_obj_value(t);
                return t->lazy ? phpn_lazy_target(tv, name, len, scope, kind) : tv;
            }
        }
        return obj;
    }
    PLazy *l = phpn_lazy_info(o);
    if (!l) return obj;
    int denied;
    int slot = find_prop(o->cls, name, len, scope, &denied);
    if (slot == -2) slot = denied;
    if (slot >= 0) {
        const PPropInfo *p = &o->cls->props[slot];
        if (!l->lazy[slot]) return obj;
        if ((p->pflags & PF_HOOKED) && !hook_active(o, p)) return obj;
    } else {
        static const char *const magic[] = {"__get", "__set", "__isset", "__unset"};
        const char *m = magic[kind & 3];
        if (phpn_find_method(o->cls, m, strlen(m)) && !guard_active(o, name, len, kind & 3)) return obj;
        /* kind 4: a quiet read (isset($o->p['k']), ??), which asks __isset first */
        if (kind == 4 && magic_of(o->cls, 2, "__isset") && !guard_active(o, name, len, 2)) return obj;
    }
    PObj *t = phpn_lazy_init(o);
    return phpn_obj_value(t);
}

#define LAZY_FIX(obj, name, len, scope, kind) \
    do { if ((obj).t == T_OBJECT && __builtin_expect((obj).o->lazy != 0, 0)) (obj) = phpn_lazy_target(obj, name, len, scope, kind); } while (0)

static Value non_object_read(Value obj, const char *name, uint32_t len, bool quiet) {
    /* a Closure is an object without properties */
    if (obj.t == T_CLOSURE) { if (!quiet) phpn_warn("Undefined property: Closure::$%.*s", (int)len, name); return PHPN_NULL; }
    if (!quiet) phpn_warn("Attempt to read property \"%.*s\" on %s", (int)len, name, phpn_value_name(obj));
    return PHPN_NULL;
}

/* inside a property's own hook, $this->prop is the backing value: (object, name) with guard kind 4 */
static bool hook_active(PObj *o, const PPropInfo *p) { return guard_active(o, p->name, p->len, 4); }

static Value call_hook(PMethodFn fn, Value obj, const PPropInfo *p, int argc, Value *argv) {
    if (n_magic_guards >= 64) return fn(obj, obj.o->cls, argc, argv);
    MagicGuard *g = &magic_guards[n_magic_guards++];
    g->o = obj.o; g->name = p->name; g->len = p->len; g->kind = 4;
    Value r = fn(obj, obj.o->cls, argc, argv);
    n_magic_guards--;
    return r;
}

/* a hooked property read: its get hook, or the backing value (*raw) */
static Value hooked_get(Value obj, int slot, bool *raw) {
    PObj *o = obj.o;
    const PPropInfo *p = &o->cls->props[slot];
    *raw = false;
    if (hook_active(o, p)) { *raw = true; return PHPN_NULL; }
    if (p->get) return call_hook(p->get, obj, p, 0, NULL);
    if (p->pflags & PF_VIRTUAL)
        phpn_throwf(&cls_Error, "Cannot read from set-only virtual property %s::$%s", o->cls->name, p->name);
    *raw = true;
    return PHPN_NULL;
}

/* __get for a property that is missing or inaccessible. In a quiet read (isset(), ??, empty()) __isset runs first,
 * as in PHP: when it says false, __get is not called and the value is null */
static bool magic_get(PObj *o, const char *name, uint32_t len, bool quiet, Value *r) {
    if (quiet) {
        Value isset;
        if (call_magic(o, "__isset", 2, name, len, 1, NULL, &isset) && !phpn_truthy(isset)) { *r = PHPN_NULL; return true; }
    }
    return call_magic(o, "__get", 0, name, len, 1, NULL, r);
}

/* $obj->name where the class declares a static property of that name: PHP's notice, then it is a dynamic property */
static void static_as_instance(PClass *c, const char *name, uint32_t len) {
    for (int i = 0; i < c->n_statics; i++)
        if (strlen(c->statics[i].name) == len && memcmp(c->statics[i].name, name, len) == 0) {
            char m[512];
            snprintf(m, sizeof m, "Accessing static property %s::$%.*s as non static", c->name, (int)len, name);
            phpn_error(8, m);
            return;
        }
}

static Value prop_get(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, bool quiet) {
    if (obj.t != T_OBJECT) return non_object_read(obj, name, len, quiet);
    LAZY_FIX(obj, name, len, scope, quiet ? 4 : 0);
    PObj *o = obj.o;
    int slot;
    if (!phpn_pc_get(cache, o->cls, &slot)) {
        int denied;
        slot = find_prop(o->cls, name, len, scope, &denied);
        if (slot == -2) {
            Value r;
            if (magic_get(o, name, len, quiet, &r)) return r;
            deny_prop(o->cls, denied);
        }
        if (slot >= 0 && !(o->cls->props[slot].pflags & PF_HOOKED)) phpn_pc_set(cache, o->cls, slot);
    }
    if (slot >= 0) {
        if (o->cls->props[slot].pflags & PF_HOOKED) {
            bool raw;
            Value r = hooked_get(obj, slot, &raw);
            if (!raw) return r;
        }
        Value v = o->props[slot];
        if (v.t == T_UNDEF) {
            if (!o->cls->props[slot].type) {
                /* an untyped property is undefined only after unset(): __get, else "Undefined property" (as PHP) */
                Value r;
                if (magic_get(o, name, len, quiet, &r)) return r;
                if (!quiet) phpn_warn("Undefined property: %s::$%.*s", o->cls->name, (int)len, name);
                return PHPN_NULL;
            }
            if (quiet) return PHPN_NULL;
            phpn_throwf(&cls_Error, "Typed property %s::$%s must not be accessed before initialization",
                        o->cls->props[slot].decl->name, o->cls->props[slot].name);
        }
        return phpn_pval(v);
    }
    if (!quiet && o->cls->n_statics && !phpn_find_method(o->cls, "__get", 5)) static_as_instance(o->cls, name, len); /* (silent with __get, as in PHP) */
    if (o->dyn) {
        Value *v = phpn_arr_lookup_cstr(o->dyn, name, len);
        if (v) return *v;
    }
    Value r;
    if (magic_get(o, name, len, quiet, &r)) return r;
    if (!quiet) phpn_warn("Undefined property: %s::$%.*s", o->cls->name, (int)len, name);
    return PHPN_NULL;
}

Value phpn_prop_get_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    return prop_get(obj, name, len, cache, scope, false);
}

Value phpn_prop_get_quiet_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    return prop_get(obj, name, len, cache, scope, true);
}

/* asymmetric visibility: may this scope write the property? */
static bool can_set(const PPropInfo *p, PClass *scope) {
    return !p->set_vis || can_access(p->set_vis, p->decl, scope);
}

__attribute__((noreturn)) static void aviz_error(const PPropInfo *p, const char *op, PClass *scope) {
    const char *v = p->set_vis == VIS_PRIVATE ? "private(set)" : p->readonly ? "protected(set) readonly" : "protected(set)";
    phpn_throwf(&cls_Error, "Cannot %s %s property %s::$%s from %s%s", op, v, p->decl->name, p->name,
                scope ? "scope " : "global scope", scope ? scope->name : "");
}

/* checks a write to a declared property: set visibility, readonly. Returns false for an indirect write to an object
 * value the property may not change (the caller then works on a copy of the handle, like PHP) */
static bool check_write(PObj *o, int slot, PClass *scope, bool direct) {
    const PPropInfo *p = &o->cls->props[slot];
    Value cur = phpn_pval(o->props[slot]);
    if (!direct) {
        /* $o->p[] = 1, &$o->p: an object value is changed through its handle (the caller gets a copy) */
        if ((p->readonly || !can_set(p, scope)) && cur.t == T_OBJECT) return false;
        if (p->readonly && o != reinit_obj)
            phpn_throwf(&cls_Error, "Cannot indirectly modify readonly property %s::$%s", p->decl->name, p->name);
        if (!can_set(p, scope)) aviz_error(p, "indirectly modify", scope);
        return true;
    }
    if (p->readonly && cur.t != T_UNDEF && o != reinit_obj)
        phpn_throwf(&cls_Error, "Cannot modify readonly property %s::$%s", p->decl->name, p->name);
    if (!can_set(p, scope)) aviz_error(p, "modify", scope);
    return true;
}

static Value *prop_w(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, bool direct) {
    if (obj.t == T_CLOSURE) phpn_throwf(&cls_Error, "Cannot create dynamic property Closure::$%.*s", (int)len, name);
    if (obj.t != T_OBJECT) phpn_throwf(&cls_Error, "Attempt to assign property \"%.*s\" on %s", (int)len, name, phpn_value_name(obj));
    PObj *o = obj.o;
    int slot = lookup_slot(o, name, len, cache, scope);
    if (slot >= 0) {
        const PPropInfo *p = &o->cls->props[slot];
        if (!direct && (p->pflags & PF_HOOKED) && !hook_active(o, p)) {
            /* $o->hooked[] = 1, &$o->hooked: only an object value can be changed through a hooked property */
            if (!can_set(p, scope)) aviz_error(p, "indirectly modify", scope);
            bool raw;
            Value v = hooked_get(obj, slot, &raw);
            if (raw) v = phpn_pval(o->props[slot]);
            if (v.t != T_OBJECT) phpn_throwf(&cls_Error, "Indirect modification of %s::$%s is not allowed", o->cls->name, p->name);
            Value *tmp = phpn_alloc(sizeof(Value));
            *tmp = v;
            return tmp;
        }
        if (!check_write(o, slot, scope, direct)) {
            Value *tmp = phpn_alloc(sizeof(Value));
            *tmp = phpn_pval(o->props[slot]);
            return tmp;
        }
        if (o->props[slot].t == T_UNDEF) o->props[slot] = PHPN_NULL;
        return phpn_pslot(&o->props[slot]);
    }
    Value key = phpn_key_norm(phpn_str(name, len));
    if (o->cls != &cls_stdClass && !(o->cls->flags & CLS_ALLOW_DYN) && (!o->dyn || !phpn_arr_lookup(o->dyn, key))) {
        if (o->cls->flags & CLS_NO_DYN) phpn_throwf(&cls_Error, "Cannot create dynamic property %s::$%.*s", o->cls->name, (int)len, name);
        char m[512];
        snprintf(m, sizeof m, "Creation of dynamic property %s::$%.*s is deprecated", o->cls->name, (int)len, name);
        phpn_error(8192, m);
    }
    if (!o->dyn) o->dyn = phpn_arr_new(8);
    return phpn_arr_slot(o->dyn, key);
}

Value *phpn_retref;
int phpn_retref_depth = -1;

Value *phpn_retref_box(Value v) {
    Value *b = phpn_box();
    phpn_box_of(b)->rc = 0;
    *b = v;
    return b;
}

Value *phpn_retref_match(Value v, int depth) {
    Value *p = phpn_retref;
    if (!p || phpn_retref_depth != depth + 1) return NULL;
    phpn_retref = NULL;
    phpn_retref_depth = -1;
    if (p->t != v.t || p->len != v.len || p->i != v.i) return NULL; /* not the value this call returned */
    if (v.t == T_ARRAY && v.a->rc > 1) v.a->rc--; /* the copy that was returned is dropped */
    return p;
}

Value *phpn_retref_take(Value v, int notice) {
    Value *p = phpn_retref_match(v, phpn_depth);
    if (p) return p;
    if (notice == 1) phpn_error(8, "Only variables should be assigned by reference");
    else if (notice == 2) phpn_error(8, "Only variable references should be returned by reference");
    else if (notice == 3) phpn_error(8, "Attempting to set reference to non referenceable value");
    return phpn_retref_box(v);
}

/* $o->magic[] = v, &$o->magic: __get for a property that is not there or not accessible. A __get that returns by
 * reference gives the storage it returned; otherwise the change has no effect, as in PHP */
static Value *magic_get_w(PObj *o, const char *name, uint32_t len) {
    Value r;
    int d = phpn_depth;
    if (!call_magic(o, "__get", 0, name, len, 1, NULL, &r)) return NULL;
    Value *p = phpn_retref_match(r, d);
    if (p) return p;
    if (r.t != T_OBJECT) {
        char m[512];
        snprintf(m, sizeof m, "Indirect modification of overloaded property %s::$%.*s has no effect", o->cls->name, (int)len, name);
        phpn_error(8, m);
    }
    Value *tmp = phpn_alloc(sizeof(Value));
    *tmp = r;
    return tmp;
}

Value *phpn_prop_w(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    LAZY_FIX(obj, name, len, scope, 0);
    if (obj.t == T_OBJECT) {
        PObj *o = obj.o;
        int slot;
        if (!phpn_pc_get(cache, o->cls, &slot) && magic_of(o->cls, 0, "__get")) {
            int denied;
            slot = find_prop(o->cls, name, len, scope, &denied);
            if (slot == -2 || (slot == -1 && !(o->dyn && phpn_arr_lookup_cstr(o->dyn, name, len)))) {
                Value *p = magic_get_w(o, name, len);
                if (p) return p;
            }
        }
    }
    return prop_w(obj, name, len, cache, scope, false);
}

/* $o->p += 1, $o->p++, $o->p .= 's': a read, then a direct write (hooked properties are compiled as get + assign) */
const PPropInfo *phpn_rw_prop;

Value *phpn_rw_magic_slot;
static struct { Value obj; Value name; PClass *scope; Value v; bool dim; } rw_magic; /* a GC root */

void phpn_prop_rw_flush(void) {
    Value obj = rw_magic.obj, name = rw_magic.name, v = *phpn_rw_magic_slot;
    PClass *scope = rw_magic.scope;
    bool dim = rw_magic.dim;
    phpn_rw_magic_slot = NULL;
    rw_magic.obj = rw_magic.name = PHPN_NULL; /* v stays: the expression's result is read from it */
    rw_magic.dim = false;
    if (dim) { phpn_dim_assign_slow(&obj, name, v, false); return; }
    phpn_prop_assign_slow(obj, name.s->data, name.len, NULL, scope, v);
}

/* $obj[k] op= v on an ArrayAccess object: offsetGet(k), then offsetSet(k, result) in phpn_rw_end() */
Value *phpn_dim_rwop_slow(Value *base, Value key) {
    if (base->t == T_STRING) phpn_throwf(&cls_Error, "Cannot use assign-op operators with string offsets");
    if (strcmp(base->o->cls->name, "WeakMap") == 0) return phpn_dim_rw(base, key);
    static bool rooted;
    if (!rooted) { phpn_gc_add_root(&rw_magic, sizeof rw_magic); rooted = true; }
    Value obj = *base;
    Value r = phpn_dim_get(obj, key);
    rw_magic.obj = obj;
    rw_magic.name = key;
    rw_magic.scope = NULL;
    rw_magic.dim = true;
    rw_magic.v = phpn_copy(phpn_deref(r));
    phpn_rw_magic_slot = &rw_magic.v;
    return phpn_rw_magic_slot;
}

Value *phpn_prop_rw_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    LAZY_FIX(obj, name, len, scope, 0);
    phpn_rw_prop = NULL;
    if (obj.t == T_OBJECT) {
        int denied, slot;
        if (!phpn_pc_get(cache, obj.o->cls, &slot)) slot = find_prop(obj.o->cls, name, len, scope, &denied);
        /* zend_std_get_property_ptr_ptr(): with __get, a property that is missing, unset or inaccessible is read with
           __get and written back with __set (zend_assign_op_overloaded_property()) */
        if (magic_of(obj.o->cls, 0, "__get")
            && (slot == -2 || (slot == -1 && !(obj.o->dyn && phpn_arr_lookup_cstr(obj.o->dyn, name, len)))
                || (slot >= 0 && obj.o->props[slot].t == T_UNDEF && !obj.o->cls->props[slot].type
                    && !(obj.o->cls->props[slot].pflags & PF_HOOKED)))) {
            Value r;
            if (call_magic(obj.o, "__get", 0, name, len, 1, NULL, &r)) {
                static bool rooted;
                if (!rooted) { phpn_gc_add_root(&rw_magic, sizeof rw_magic); rooted = true; }
                rw_magic.dim = false;
                rw_magic.obj = obj;
                rw_magic.name = phpn_str(name, len);
                rw_magic.scope = scope;
                rw_magic.v = phpn_deref(r);
                phpn_rw_magic_slot = &rw_magic.v;
                return phpn_rw_magic_slot;
            }
        }
        if (slot >= 0) phpn_rw_prop = &obj.o->cls->props[slot];
        if (slot >= 0 && obj.o->props[slot].t == T_UNDEF && obj.o->cls->props[slot].type && !(obj.o->cls->props[slot].pflags & PF_HOOKED))
            phpn_throwf(&cls_Error, "Typed property %s::$%s must not be accessed before initialization",
                        obj.o->cls->props[slot].decl->name, obj.o->cls->props[slot].name);
        /* $o->x .= v, $o->x++ on a property that does not exist: read as null with PHP's warning */
        bool unset_slot = slot >= 0 && obj.o->props[slot].t == T_UNDEF && !obj.o->cls->props[slot].type
            && !(obj.o->cls->props[slot].pflags & PF_HOOKED);
        if (((slot == -1 && !(obj.o->dyn && phpn_arr_lookup_cstr(obj.o->dyn, name, len))) || unset_slot)
            && !magic_of(obj.o->cls, 0, "__get"))
            phpn_warn("Undefined property: %s::$%.*s", obj.o->cls->name, (int)len, name);
    }
    return prop_w(obj, name, len, cache, scope, true);
}

Value phpn_prop_assign_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, Value v) {
    LAZY_FIX(obj, name, len, scope, 1);
    if (obj.t == T_OBJECT) {
        int denied, slot;
        bool cached = phpn_pc_get(cache, obj.o->cls, &slot);
        if (!cached) slot = find_prop(obj.o->cls, name, len, scope, &denied);
        if (slot >= 0) {
            const PPropInfo *p = &obj.o->cls->props[slot];
            if ((p->pflags & PF_HOOKED) && !hook_active(obj.o, p)) {
                if (!can_set(p, scope)) aviz_error(p, "modify", scope);
                if (p->set) {
                    call_hook(p->set, obj, p, 1, &v);
                    return v;
                }
                if (p->pflags & PF_VIRTUAL)
                    phpn_throwf(&cls_Error, "Cannot write to get-only virtual property %s::$%s", obj.o->cls->name, p->name);
            } else {
                /* an untyped property after unset(): __set, as for a property that is not there */
                if (obj.o->props[slot].t == T_UNDEF && !p->type && call_magic(obj.o, "__set", 1, name, len, 2, &v, NULL)) return v;
                check_write(obj.o, slot, scope, true);
            }
            if (p->ty) v = phpn_prop_check(v, p->ty, p->strict, p->decl->name, p->name);
        } else if (!cached) {
            /* not declared (or not accessible): __set, unless it is a dynamic property that exists */
            PObj *o = obj.o;
            if (o->cls->n_statics && !phpn_find_method(o->cls, "__set", 5)) static_as_instance(o->cls, name, len);
            bool dyn_exists = slot == -1 && o->dyn && phpn_arr_lookup_cstr(o->dyn, name, len);
            if (!dyn_exists && call_magic(o, "__set", 1, name, len, 2, &v, NULL)) return v;
        }
    }
    Value *slot = prop_w(obj, name, len, cache, scope, true);
    return phpn_assign(slot, phpn_rchk(slot, v, cur_strict()));
}

/* the declared slot that $obj->name names for a reference (-1: none, the property is dynamic or magic); checks the
 * visibility, readonly and set visibility (an "indirect modification"), and hooks */
static int ref_slot(PObj *o, const char *name, uint32_t len, PPropCache *cache, PClass *scope, bool *magic) {
    int denied;
    *magic = false;
    int slot;
    if (!phpn_pc_get(cache, o->cls, &slot)) {
        slot = find_prop(o->cls, name, len, scope, &denied);
        if (slot == -2) {
            if (magic_of(o->cls, 0, "__get")) { *magic = true; return -1; }
            deny_prop(o->cls, denied);
        }
        if (slot >= 0 && !(o->cls->props[slot].pflags & PF_HOOKED)) phpn_pc_set(cache, o->cls, slot);
    }
    if (slot < 0) {
        Value key = phpn_key_norm(phpn_str(name, len));
        if (!(o->dyn && phpn_arr_lookup(o->dyn, key)) && magic_of(o->cls, 0, "__get")) *magic = true;
        return -1;
    }
    const PPropInfo *p = &o->cls->props[slot];
    if ((p->pflags & PF_HOOKED) && !hook_active(o, p)) return -3;
    /* an object value the scope may not change: a copy of the handle (phpn_prop_w()) */
    if ((p->readonly || !can_set(p, scope)) && phpn_pval(o->props[slot]).t == T_OBJECT) return -3;
    if (p->readonly && o != reinit_obj)
        phpn_throwf(&cls_Error, "Cannot indirectly modify readonly property %s::$%s", p->decl->name, p->name);
    if (!can_set(p, scope)) aviz_error(p, "indirectly modify", scope);
    return slot;
}

Value *phpn_prop_ref(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    if (obj.t != T_OBJECT) phpn_throwf(&cls_Error, "Attempt to modify property \"%.*s\" on %s", (int)len, name, phpn_value_name(obj));
    LAZY_FIX(obj, name, len, scope, 0); /* a lazy property is initialized first */
    PObj *o = obj.o;
    bool magic;
    int slot = ref_slot(o, name, len, cache, scope, &magic);
    if (slot == -3 || magic) return phpn_prop_w(obj, name, len, cache, scope); /* hooks, __get: what they give */
    if (slot >= 0) {
        const PPropInfo *p = &o->cls->props[slot];
        Value *s = &o->props[slot];
        if (s->t == T_UNDEF) {
            if (p->ty && !(p->ty->mask & TY_NULL) && !(p->ty->mask & TY_MIXED))
                phpn_throwf(&cls_Error, "Cannot access uninitialized non-nullable property %s::$%s by reference", p->decl->name, p->name);
            *s = PHPN_NULL;
        }
        return phpn_slot_ref(s, p->ty ? p : NULL);
    }
    Value key = phpn_key_norm(phpn_str(name, len));
    if (o->cls != &cls_stdClass && (!o->dyn || !phpn_arr_lookup(o->dyn, key))) {
        if (o->cls->flags & CLS_NO_DYN) phpn_throwf(&cls_Error, "Cannot create dynamic property %s::$%.*s", o->cls->name, (int)len, name);
        char m[512];
        snprintf(m, sizeof m, "Creation of dynamic property %s::$%.*s is deprecated", o->cls->name, (int)len, name);
        phpn_error(8192, m);
    }
    if (!o->dyn) o->dyn = phpn_arr_new(8);
    Value d;
    d.t = T_ARRAY; d.len = 0; d.a = o->dyn;
    Value *r = phpn_dim_ref(&d, key);
    o->dyn = d.a;
    return r;
}

bool phpn_obj_ref_begin(Value obj, PClass *scope, PObjRefIter *st) {
    if (obj.o->lazy) obj.o = phpn_lazy_init(obj.o); /* foreach by reference initializes a lazy object */
    PClass *c = obj.o->cls;
    st->pos = 0;
    st->iter = c == &cls_Generator || phpn_find_method(c, "getIterator", 11) || (phpn_find_method(c, "valid", 5) && phpn_find_method(c, "current", 7));
    if (st->iter) {
        phpn_iter_begin(&st->it, obj, scope);
        /* a generator (also one that getIterator() returned) must yield by reference */
        if (st->it.kind == 3 && !((PGen *)(intptr_t)st->it.obj.o->props[0].i)->by_ref)
            phpn_throwf(&cls_Exception, "You can only iterate a generator by-reference if it declared that it yields by-reference");
    }
    return true;
}

Value *phpn_obj_ref_next(Value obj, PObjRefIter *st, PClass *scope, Value *key) {
    if (st->iter) {
        Value v;
        if (!phpn_iter_next(&st->it, key, &v)) { phpn_iter_end(&st->it); return NULL; }
        if (st->it.kind == 3) { /* function &gen(): the storage it yielded */
            Value *r = phpn_gen_cur_ref(st->it.obj);
            if (r) return r;
        }
        return phpn_retref_box(phpn_copy(v));
    }
    uint32_t *pos = &st->pos;
    PObj *o = obj.o->lazy ? phpn_lazy_init(obj.o) : obj.o; /* a proxy: its real instance */
    PClass *c = o->cls;
    while (*pos < (uint32_t)c->n_props) {
        int i = (int)(*pos)++;
        const PPropInfo *p = &c->props[i];
        if (!can_access(p->vis, p->decl, scope) || (p->vis == VIS_PRIVATE && p->decl != scope)) continue;
        if ((p->pflags & PF_VIRTUAL) || o->props[i].t == T_UNDEF) continue;
        if (p->readonly) phpn_throwf(&cls_Error, "Cannot acquire reference to readonly property %s::$%s", p->decl->name, p->name);
        *key = phpn_str(p->name, p->len);
        return phpn_slot_ref(&o->props[i], p->ty ? p : NULL);
    }
    if (!o->dyn) return NULL;
    for (uint32_t j = *pos - (uint32_t)c->n_props; j < o->dyn->used; j++) {
        if (o->dyn->e[j].key.t == T_UNDEF) continue;
        *pos = (uint32_t)c->n_props + j + 1;
        *key = o->dyn->e[j].key;
        Value d;
        d.t = T_ARRAY; d.len = 0; d.a = o->dyn;
        Value *r = phpn_dim_ref(&d, *key);
        o->dyn = d.a;
        return r;
    }
    return NULL;
}

Value phpn_prop_bind(Value obj, const char *name, uint32_t len, PClass *scope, Value *src, bool strict) {
    if (obj.t != T_OBJECT) phpn_throwf(&cls_Error, "Attempt to modify property \"%.*s\" on %s", (int)len, name, phpn_value_name(obj));
    LAZY_FIX(obj, name, len, scope, 1);
    PObj *o = obj.o;
    int denied;
    int slot = find_prop(o->cls, name, len, scope, &denied);
    Value key = phpn_key_norm(phpn_str(name, len));
    if (slot == -2 || (slot == -1 && !(o->dyn && phpn_arr_lookup(o->dyn, key)) && (magic_of(o->cls, 0, "__get") || magic_of(o->cls, 1, "__set")))) {
        if (magic_of(o->cls, 0, "__get")) magic_get_w(o, name, len);
        else if (slot == -2) deny_prop(o->cls, denied);
        phpn_throwf(&cls_Error, "Cannot assign by reference to overloaded object");
    }
    if (slot >= 0) {
        const PPropInfo *p = &o->cls->props[slot];
        if ((p->pflags & PF_HOOKED) && !hook_active(o, p))
            phpn_throwf(&cls_Error, "Cannot assign by reference to overloaded object");
        if (p->readonly) phpn_throwf(&cls_Error, "Cannot indirectly modify readonly property %s::$%s", p->decl->name, p->name);
        if (!can_set(p, scope)) aviz_error(p, "indirectly modify", scope);
        phpn_slot_bind(&o->props[slot], src, p->ty ? p : NULL, strict);
        return *phpn_pslot(&o->props[slot]);
    }
    if (o->cls != &cls_stdClass && (!o->dyn || !phpn_arr_lookup(o->dyn, key))) {
        if (o->cls->flags & CLS_NO_DYN) phpn_throwf(&cls_Error, "Cannot create dynamic property %s::$%.*s", o->cls->name, (int)len, name);
        char m[512];
        snprintf(m, sizeof m, "Creation of dynamic property %s::$%.*s is deprecated", o->cls->name, (int)len, name);
        phpn_error(8192, m);
    }
    if (!o->dyn) o->dyn = phpn_arr_new(8);
    Value d;
    d.t = T_ARRAY; d.len = 0; d.a = o->dyn;
    Value r = phpn_dim_bind(&d, key, true, src);
    o->dyn = d.a;
    return r;
}

bool phpn_prop_isset(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    if (obj.t != T_OBJECT) return false;
    LAZY_FIX(obj, name, len, scope, 2);
    PObj *o = obj.o;
    int denied;
    int slot = find_prop(o->cls, name, len, scope, &denied);
    (void)cache;
    if (slot >= 0 && (o->cls->props[slot].pflags & PF_HOOKED)) {
        bool raw;
        Value v = hooked_get(obj, slot, &raw);
        if (!raw) return v.t != T_NULL;
    }
    if (slot >= 0 && (o->props[slot].t != T_UNDEF || o->cls->props[slot].type))
        return o->props[slot].t != T_UNDEF && phpn_pval(o->props[slot]).t != T_NULL;
    if (slot == -1 && o->dyn) {
        Value *v = phpn_arr_lookup_cstr(o->dyn, name, len);
        if (v) return v->t != T_NULL;
    }
    Value r;
    if (call_magic(o, "__isset", 2, name, len, 1, NULL, &r)) return phpn_truthy(r);
    return false;
}

/* array_column's read of an object row: a property that exists (null included) seen from outside the class, or what
 * __get gives when __isset says it exists; false when there is none */
bool phpn_prop_column(Value obj, const char *name, uint32_t len, Value *out) {
    LAZY_FIX(obj, name, len, NULL, 2);
    PObj *o = obj.o;
    int denied;
    int slot = find_prop(o->cls, name, len, NULL, &denied);
    if (slot >= 0 && !(o->cls->props[slot].pflags & PF_HOOKED)) {
        if (o->props[slot].t == T_UNDEF) return false;
        *out = phpn_copy(phpn_deref(o->props[slot]));
        return true;
    }
    if (slot == -1 && o->dyn) {
        Value *v = phpn_arr_lookup_cstr(o->dyn, name, len);
        if (v) { *out = phpn_copy(phpn_deref(*v)); return true; }
    }
    if (slot >= 0) { /* hooked */
        if (!phpn_prop_isset(obj, name, len, NULL, NULL)) return false;
        *out = phpn_prop_get_quiet_slow(obj, name, len, NULL, NULL);
        return true;
    }
    Value r;
    if (!call_magic(o, "__isset", 2, name, len, 1, NULL, &r) || !phpn_truthy(r)) return false;
    *out = phpn_prop_get_quiet_slow(obj, name, len, NULL, NULL);
    return true;
}

void phpn_prop_unset(Value obj, const char *name, uint32_t len, PClass *scope) {
    if (obj.t != T_OBJECT) return;
    LAZY_FIX(obj, name, len, scope, 3);
    PObj *o = obj.o;
    int denied;
    int slot = find_prop(o->cls, name, len, scope, &denied);
    if (slot == -2) {
        if (call_magic(o, "__unset", 3, name, len, 1, NULL, NULL)) return;
        deny_prop(o->cls, denied);
    }
    if (slot == -1 && !(o->dyn && phpn_arr_lookup_cstr(o->dyn, name, len))) {
        call_magic(o, "__unset", 3, name, len, 1, NULL, NULL);
        return;
    }
    if (slot >= 0) {
        const PPropInfo *p = &o->cls->props[slot];
        if ((p->pflags & PF_HOOKED) && !hook_active(o, p)) phpn_throwf(&cls_Error, "Cannot unset hooked property %s::$%s", o->cls->name, p->name);
        if (p->readonly && o->props[slot].t != T_UNDEF) phpn_throwf(&cls_Error, "Cannot unset readonly property %s::$%s", p->decl->name, name);
        if (!can_set(p, scope)) aviz_error(p, "unset", scope);
        Value old = o->props[slot];
        slot_release(&o->props[slot], p);
        o->props[slot] = (Value){.t = T_UNDEF}; /* no stale reference for the collector */
        phpn_dtor_drop(old.t == T_REF ? *old.p : old, true);
        return;
    }
    if (o->dyn) {
        Value key = phpn_key_norm(phpn_str(name, len));
        Value *pv = phpn_eager_live ? phpn_arr_lookup(o->dyn, key) : NULL;
        Value old = pv ? *pv : PHPN_NULL;
        phpn_arr_del(o->dyn, key);
        phpn_dtor_drop(old, true);
    }
}

/* Iterate over the properties visible from scope (foreach, get_object_vars: get hooks are called, virtual properties
 * without one are skipped), or over all of them (raw values; virtual properties have none) */
void phpn_obj_props_each(Value obj, PClass *scope, bool all, void (*cb)(void *ctx, Value key, Value val, int vis, PClass *decl), void *ctx) {
    if (obj.o->lazy) obj = phpn_obj_value(all ? phpn_lazy_peek(obj.o) : phpn_lazy_init(obj.o));
    PObj *o = obj.o;
    PClass *c = o->cls;
    for (int i = 0; i < c->n_props; i++) {
        const PPropInfo *p = &c->props[i];
        Value v = o->props[i];
        if (v.t == T_REF && !phpn_props_keep_refs) v = *v.p;
        if (!all) {
            if (!can_access(p->vis, p->decl, scope)) continue;
            if (p->vis == VIS_PRIVATE && p->decl != scope) continue;
            if (p->get && !hook_active(o, p)) v = call_hook(p->get, obj, p, 0, NULL);
            else if (p->pflags & PF_VIRTUAL) continue;
            if (v.t == T_UNDEF) continue;
        } else if (p->pflags & PF_VIRTUAL) {
            continue;
        }
        cb(ctx, phpn_str(p->name, p->len), v, p->vis, p->decl);
    }
    if (o->dyn) {
        for (uint32_t i = 0; i < o->dyn->used; i++) {
            PEntry *e = &o->dyn->e[i];
            if ((e->key.t != T_UNDEF)) cb(ctx, e->key, e->val.t == T_REF && !phpn_props_keep_refs ? *e->val.p : e->val, VIS_PUBLIC, c);
        }
    }
}

/* the value of declared property i as var_export()/json_encode() see it: through its get hook. false: none */
bool phpn_prop_value(PObj *o, int i, Value *out) {
    const PPropInfo *p = &o->cls->props[i];
    if ((p->pflags & PF_VIRTUAL) && !p->get) return false;
    if (p->pflags & PF_HOOKED) {
        bool raw;
        Value v = hooked_get(phpn_obj_value(o), i, &raw);
        if (!raw) { *out = v; return true; }
    }
    *out = phpn_pval(o->props[i]);
    return out->t != T_UNDEF;
}

Value phpn_clone_with(Value v, Value with, PClass *scope) {
    if (v.t != T_OBJECT)
        phpn_throwf(&cls_TypeError, "clone(): Argument #1 ($object) must be of type object, %s given", phpn_value_name(v));
    if (with.t != T_ARRAY)
        phpn_throwf(&cls_TypeError, "clone(): Argument #2 ($withProperties) must be of type array, %s given", phpn_value_name(with));
    Value r = phpn_clone(v);
    PObj *saved = reinit_obj;
    reinit_obj = r.o;
    PArr *a = with.a;
    for (uint32_t i = 0; i < a->used; i++) {
        PEntry *e = &a->e[i];
        if (e->key.t == T_UNDEF) continue;
        Value k = e->key.t == T_STRING ? e->key : phpn_to_str(e->key);
        PTry tr;
        PHPN_TRY(tr);
        if (PHPN_SETJMP(tr.jb) == 0) {
            phpn_prop_assign(r, k.s->data, k.len, NULL, scope, phpn_copy(phpn_deref(e->val)));
            phpn_try_top = tr.prev;
        } else {
            phpn_try_top = tr.prev;
            reinit_obj = saved;
            phpn_throw(phpn_exception);
        }
    }
    reinit_obj = saved;
    return r;
}

/* ===================== methods ===================== */

/* m (NUL-terminated) equals the len bytes of name, ASCII case-insensitively (method names) */
static inline bool name_eq_ci(const char *m, const char *name, size_t len) {
    for (size_t i = 0; i < len; i++) {
        unsigned char a = (unsigned char)m[i], b = (unsigned char)name[i];
        if (a == b) {
            if (a == 0) return false; /* a NUL in name: m ends here */
            continue;
        }
        if (a - 'A' < 26u) a |= 0x20;
        if (b - 'A' < 26u) b |= 0x20;
        if (a != b) return false;
    }
    return m[len] == 0;
}

/* static:: / self:: in a closure created outside a class: the class it was bound to (Closure::bind(), call()) */
PClass *phpn_closure_called(PClosure *c) {
    PClass *k = c->called ? c->called : c->scope;
    if (!k) phpn_throwf(&cls_Error, "Cannot use \"static\" when no class scope is active");
    return k;
}

/* new $cls(...): the constructor must be accessible from the scope (a private or protected one) */
void phpn_ctor_access(PClass *k, PClass *scope) {
    const PMethodInfo *m = phpn_find_method(k, "__construct", 11);
    if (!m || m->vis == VIS_PUBLIC) return;
    PClass *d = m->decl ? m->decl : k;
    bool ok = scope && (m->vis == VIS_PRIVATE ? scope == d : (phpn_instanceof_cls(scope, d) || phpn_instanceof_cls(d, scope)));
    if (!ok) phpn_throwf(&cls_Error, "Call to %s %s::__construct() from %s%s", vis_name(m->vis), k->name,
                         scope ? "scope " : "global scope", scope ? scope->name : "");
}

const PMethodInfo *phpn_find_method(PClass *c, const char *name, size_t len) {
    if (len == 0) return NULL;
    uint32_t slot = name_hash_ci(name, len, (uint32_t)((uintptr_t)c >> 4) * 2654435761u) & (LOOKUP_CACHE - 1);
    const PMethodInfo *hit = __atomic_load_n(&method_cache[slot], __ATOMIC_RELAXED);
    if (hit && hit >= c->methods && hit < c->methods + c->n_methods && name_eq_ci(hit->name, name, len))
        return hit;
    unsigned char f = (unsigned char)name[0] | 0x20; /* the same transform on both sides: equal names pass, most others not */
    for (int i = 0; i < c->n_methods; i++) {
        const PMethodInfo *m = &c->methods[i];
        if (((unsigned char)m->name[0] | 0x20) != f) continue;
        if (name_eq_ci(m->name, name, len)) {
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
    if (m && !can_access(m->vis, m->decl, scope)) {
        /* a protected method is checked against the class that declared it first (PHP's root prototype class) */
        PClass *root = m->decl;
        if (m->vis == VIS_PROTECTED)
            for (PClass *p = root->parent; p; p = p->parent) {
                const PMethodInfo *pm = phpn_find_method(p, name, len);
                if (!pm || pm->vis == VIS_PRIVATE) break;
                root = pm->decl;
                p = root;
            }
        if (root == m->decl || !can_access(m->vis, root, scope)) *denied = true;
    }
    return m;
}

Value phpn_method_call_slow(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv) {
    if (obj.t != T_OBJECT) {
        if (obj.t == T_CLOSURE && len == 8 && strncasecmp(name, "__invoke", 8) == 0) return phpn_call_value(obj, argc, argv);
        if (obj.t == T_CLOSURE && len == 4 && strncasecmp(name, "call", 4) == 0 && argc >= 1)
            return phpn_call_value(phpn_closure_rebind(obj, argv[0], argv[0], true), argc - 1, argv + 1);
        if (obj.t == T_CLOSURE && len == 6 && strncasecmp(name, "bindto", 6) == 0 && argc >= 1)
            return phpn_closure_rebind(obj, argv[0], argc > 1 ? argv[1] : PHPN_NULL, argc > 1);
        phpn_throwf(&cls_Error, "Call to a member function %.*s() on %s", (int)len, name, phpn_value_name(obj));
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
        /* Foo::m() from a method of a Foo object: __call (as in PHP), else __callStatic */
        const PMethodInfo *magic = this_.t == T_OBJECT && phpn_instanceof_cls(this_.o->cls, cls) ? phpn_find_method(cls, "__call", 6) : NULL;
        if (magic) {
            Value args = phpn_arr((uint32_t)argc);
            for (int i = 0; i < argc; i++) phpn_arr_push(args.a, phpn_copy(argv[i]));
            Value margs[2] = {phpn_str(name, len), args};
            return magic->fn(this_, this_.o->cls, 2, margs);
        }
        magic = phpn_find_method(cls, "__callStatic", 12);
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

Value phpn_static_call_slow(PClass *cls, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, Value this_, int argc, Value *argv) {
    bool denied;
    const PMethodInfo *m = resolve_method(cls, name, len, scope, &denied);
    if (m && !denied && m->is_static && !m->is_abstract) phpn_mc_set(cache, cls, m);
    return phpn_static_call(cls, name, len, scope, this_, argc, argv);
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
    if (obj.t != T_OBJECT) phpn_throwf(&cls_Error, "Call to a member function %.*s() on %s", (int)len, name, phpn_value_name(obj));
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
        (*nvals)[(*nn)++] = phpn_deref(e->val);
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

static Value *static_slot(PClass *cls, const char *name, PClass *scope) {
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

Value *phpn_static_prop(PClass *cls, const char *name, PClass *scope) { return phpn_pslot(static_slot(cls, name, scope)); }

void phpn_static_uninit(Value *p) {
    for (int k = 0; k < phpn_class_table_len; k++) {
        PClass *c = phpn_class_table[k].cls;
        for (int i = 0; c && i < c->n_statics; i++)
            if (c->statics[i].slot == p)
                phpn_throwf(&cls_Error, "Typed static property %s::$%s must not be accessed before initialization",
                            c->statics[i].decl->name, c->statics[i].name);
    }
    phpn_throwf(&cls_Error, "Typed static property must not be accessed before initialization");
}

const PPropInfo *phpn_static_info(PClass *cls, const char *name) {
    for (int i = 0; i < cls->n_statics; i++)
        if (strcmp(cls->statics[i].name, name) == 0) return cls->statics[i].info;
    return NULL;
}

Value *phpn_static_prop_raw(PClass *cls, const char *name, PClass *scope, bool write) {
    if (write) phpn_static_prop_w(cls, name, scope, false);
    return static_slot(cls, name, scope);
}

/* a write to a static property: also checks its set visibility (PHP 8.5 static asymmetric visibility) */
Value *phpn_static_prop_w(PClass *cls, const char *name, PClass *scope, bool direct) {
    Value *slot = phpn_static_prop(cls, name, scope);
    for (int i = 0; i < cls->n_statics; i++) {
        const PStaticInfo *s = &cls->statics[i];
        if (strcmp(s->name, name) != 0) continue;
        if (s->set_vis && !can_access(s->set_vis, s->decl, scope))
            phpn_throwf(&cls_Error, "Cannot %s %s(set) property %s::$%s from %s%s", direct ? "modify" : "indirectly modify",
                        vis_name(s->set_vis), s->decl->name, name, scope ? "scope " : "global scope", scope ? scope->name : "");
        break;
    }
    return slot;
}

void phpn_user_deprecated(const char *msg) { phpn_error(16384, msg); }

/* the message of #[\Deprecated($message, $since)] whose arguments are not literal strings: "<what> is deprecated[ since
   <since>][, <message>]"; the arguments are checked as the attribute's constructor checks them (?string) */
static Value attr_str_arg(Value v, const char *attr, int n, const char *name, bool strict) {
    v = phpn_deref(v);
    if (v.t == T_NULL || v.t == T_STRING) return v;
    if (!strict && (v.t == T_INT || v.t == T_FLOAT || v.t == T_BOOL)) return phpn_to_str(v);
    phpn_throwf(&cls_TypeError, "%s::__construct(): Argument #%d ($%s) must be of type ?string, %s given", attr, n, name,
                v.t == T_OBJECT ? v.o->cls->name : phpn_type_name(v));
    return v;
}
const char *phpn_attr_message(const char *what, const char *attr, Value msg, Value since, bool strict) {
    static char buf[2048];
    msg = attr_str_arg(msg, attr, 1, "message", strict);
    since = attr_str_arg(since, attr, 2, "since", strict);
    int n = snprintf(buf, sizeof buf, "%s is deprecated", what);
    if (since.t == T_STRING && since.len && n < (int)sizeof buf)
        n += snprintf(buf + n, sizeof buf - (size_t)n, " since %.*s", (int)since.len, since.s->data);
    if (msg.t == T_STRING && msg.len && n < (int)sizeof buf)
        snprintf(buf + n, sizeof buf - (size_t)n, ", %.*s", (int)msg.len, msg.s->data);
    return buf;
}
void phpn_user_nodiscard(const char *msg) { phpn_error(512, msg); }
/* the #[\NoDiscard($message)] warning when $message is not a literal string: checked as the constructor checks it */
void phpn_user_nodiscard_v(const char *base, Value msg, bool strict) {
    static char buf[2048];
    msg = attr_str_arg(msg, "NoDiscard", 1, "message", strict);
    if (msg.t == T_STRING && msg.len) snprintf(buf, sizeof buf, "%s, %.*s", base, (int)msg.len, msg.s->data);
    else snprintf(buf, sizeof buf, "%s", base);
    phpn_error(512, buf);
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
    if (s.t != T_STRING) phpn_throwf(&cls_TypeError, "%s::__toString(): Return value must be of type string, %s returned", c->name, phpn_value_name(s));
    return s;
}

/* ===================== helpers ===================== */

void phpn_escape(void *p) { __asm__ volatile("" : : "r"(p) : "memory"); }

/* $this->p .= v / $this->p++ on an unset() or uninitialized property (the slot reads as null afterwards) */
void phpn_slot_undef_rw(Value obj, int slot) {
    const PPropInfo *p = &obj.o->cls->props[slot];
    if (p->type) phpn_slot_undef(obj, slot);
    if (!magic_of(obj.o->cls, 0, "__get")) phpn_warn("Undefined property: %s::$%s", obj.o->cls->name, p->name);
    obj.o->props[slot] = PHPN_NULL;
}

Value phpn_slot_undef(Value obj, int slot) {
    const PPropInfo *p = &obj.o->cls->props[slot];
    if (!p->type) {
        Value r;
        if (magic_get(obj.o, p->name, p->len, false, &r)) return r;
        phpn_warn("Undefined property: %s::$%s", obj.o->cls->name, p->name);
        return PHPN_NULL;
    }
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
            Value arr = phpn_get_object_vars_plain(v, scope);
            it->kind = 1;
            it->a = arr.a;
            return;
        }
        if (v.t == T_CLOSURE) return; /* an object without properties: nothing to iterate */
        if (v.t == T_NULL) phpn_warn("foreach() argument must be of type array|object, null given");
        else phpn_warn("foreach() argument must be of type array|object, %s given", phpn_value_name(v));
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
    if (strcmp(c->name, "ParseError") == 0 || strcmp(c->name, "CompileError") == 0) {
        /* as PHP: an uncaught ParseError / CompileError is reported as the parse or compile error itself */
        Value msg = phpn_to_str(phpn_prop_get_quiet(ex, "message", 7, NULL, base));
        char *fname = malloc(file.len + 1);
        if (!fname) return;
        memcpy(fname, file.s->data, file.len);
        fname[file.len] = 0;
        phpn_print_error(c->name[0] == 'P' ? "Parse error" : "Fatal error", msg.s->data, msg.len, fname, (long)line);
        free(fname);
        return;
    }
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
    size_t mlen = s.len + 32;
    char *m = malloc(mlen);
    char *fname = malloc(file.len + 1);
    if (!m || !fname) return;
    int n = snprintf(m, mlen, "Uncaught %.*s\n  thrown", (int)s.len, s.s->data);
    memcpy(fname, file.s->data, file.len);
    fname[file.len] = 0;
    phpn_print_error("Fatal error", m, n > 0 ? (size_t)n : 0, fname, (long)line);
    free(m);
    free(fname);
}

/* The frames an exception unwinds are left as they were: the stale copies of the objects their destructors just
 * released (and of any other block) would be found again by the conservative stack scan in the uninitialized slots
 * of the frames that the next calls make there, which a __destruct check does not see as stale (only the checking
 * function's own frame is exact) and which would delay a destructor. A return does not leave them: the check after
 * it clears the dead stack below its frame (gc.c clear_dead_stack()). So the unwound frames, from the try's function
 * down to phpn_throw()'s caller, are cleared before the jump, when they are on the same stack. */
#if defined(__has_feature)
#if __has_feature(address_sanitizer)
#define PHPN_ASAN_BUILD 1
#endif
#endif
#if !defined(__EMSCRIPTEN__) && (defined(__x86_64__) || defined(__aarch64__)) && !defined(__SANITIZE_ADDRESS__) \
    && !defined(PHPN_ASAN_BUILD) /* (AddressSanitizer: the frames' red zones are poisoned) */
#define PHPN_CLEAR_UNWOUND 1
static __attribute__((noinline)) void clear_unwound(char *lo, const PTry *t) {
    char *hi = t->sp;
    if (t->gen == phpn_cur_gen && hi > lo && (size_t)(hi - lo) <= ((size_t)64 << 20)) memset(lo, 0, (size_t)(hi - lo));
}
#endif

void phpn_throw(Value ex) {
    if (!phpn_instanceof(ex, &cls_Throwable) && !phpn_is_unwind_exit(ex))
        phpn_throwf(&cls_Error, ex.t == T_OBJECT ? "Cannot throw objects that do not implement Throwable" : "Can only throw objects");
    if (!phpn_try_top) {
        if (phpn_uncaught_handler(ex)) { phpn_run_shutdown(); phpn_gc_shutdown(); phpn_terminate(0); } /* set_exception_handler(): PHP exits with 0 after it */
        print_uncaught(ex);
        phpn_run_shutdown(); /* then the destructors, as PHP runs them after an uncaught exception */
        phpn_gc_shutdown();
        phpn_terminate(255);
    }
    phpn_exception = ex;
    phpn_cur_builtin = NULL; /* the builtin (if any) is left: a later fatal error is not inside it */
    phpn_depth = phpn_try_top->depth;
    phpn_dtor_unwind();
    if (phpn_depth < phpn_dtor_watch) { /* the frames it unwinds drop their locals */
        phpn_dtor_unwind_exit(phpn_depth);
#if defined(PHPN_CLEAR_UNWOUND)
        clear_unwound((char *)__builtin_dwarf_cfa(), phpn_try_top);
#endif
    }
    phpn_silence = phpn_try_top->silence;
    n_magic_guards = phpn_try_top->guards; /* an exception out of __get/__set ends its guard */
    if (phpn_ht_iters_used) phpn_ht_iters_unwind(phpn_try_top->iters); /* the by-reference foreach loops it leaves */
    PHPN_LONGJMP(phpn_try_top->jb, 1);
}

void phpn_builtin_argc_error(const char *name, int argc, int min, int max) {
    bool few = argc < min;
    int n = few ? min : max;
    phpn_throwf(&cls_ArgumentCountError, "%s() expects %s %d argument%s, %d given", name,
                min == max ? "exactly" : few ? "at least" : "at most", n, n == 1 ? "" : "s", argc);
}

void phpn_throwf(PClass *cls, const char *fmt, ...) {
    char buf[1024];
    va_list ap;
    va_start(ap, fmt);
    int n = phpn_vfmt(buf, sizeof buf, fmt, ap);
    va_end(ap);
    Value msg = phpn_str(buf, (size_t)n);
    Value ex = phpn_new(cls);
    if (cls->ctor) cls->ctor(ex, cls, 1, &msg);
    phpn_throw(ex);
}
