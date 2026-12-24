/*
 * phpn runtime — dynamic values (Value), arrays, strings and operations
 * for code compiled from a PHP-syntax language.
 *
 * Rules:
 *  - Strings are immutable. Several Values may share a buffer;
 *    `.=` writes in place only if the end of the buffer belongs to this value.
 *  - Arrays are copy-on-write: if `rc` (reference count) > 1, a copy is made
 *    before writing (phpn_sep). Memory is not freed yet (no GC).
 */
#ifndef PHPN_H
#define PHPN_H

/* PHP_OS / PHP_OS_FAMILY of the target (Android reports Linux, as PHP built for it does) */
#if defined(_WIN32)
#define PHPN_OS "WINNT"
#define PHPN_OS_FAMILY "Windows"
#elif defined(__APPLE__)
#define PHPN_OS "Darwin"
#define PHPN_OS_FAMILY "Darwin"
#else
#define PHPN_OS "Linux"
#define PHPN_OS_FAMILY "Linux"
#endif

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

/* small helpers of the generated code's hot paths: inlined even in a large program, where the compiler's
 * unit-growth limits would otherwise leave them as calls */
#define PHPN_INLINE static inline __attribute__((always_inline))

enum { T_NULL = 0, T_BOOL, T_INT, T_FLOAT, T_STRING, T_ARRAY, T_CLOSURE, T_OBJECT, T_RESOURCE,
       T_UNDEF, /* internal: marker for an uninitialized typed property / "default value" in named args */
       T_REF    /* internal: argument passed by reference (&) in a call (only inside argv) */ };

/* string bytes: cap/used are 32-bit like Value.len (strings are limited to 4 GB) */
typedef struct PBuf { uint32_t cap; uint32_t used; char data[]; } PBuf;
typedef struct PArr PArr;
typedef struct PClosure PClosure;
typedef struct PObj PObj;
typedef struct PClass PClass;
typedef struct PRes PRes;

typedef struct Value {
    uint32_t t;
    uint32_t len; /* strings only */
    union { int64_t i; double f; PBuf *s; PArr *a; PClosure *c; PObj *o; PRes *r; struct Value *p; };
} Value;

/* deleted element: key.t == T_UNDEF (no separate field — element is 40 bytes) */
typedef struct PEntry { Value key; Value val; uint64_t h; } PEntry;

struct PArr {
    int64_t rc;
    uint32_t used;  /* slots used in e[] (including deleted ones) */
    uint32_t count; /* live elements */
    uint32_t cap;
    uint32_t mask;  /* idx table size - 1 */
    bool packed;    /* keys 0..used-1: no idx, e[k] directly */
    bool refs;      /* some element may be a reference (val.t == T_REF to a PBox; in padding: size unchanged) */
    bool small;     /* the block has room after the header for PHPN_ARR_SMALL entries and an 8-slot index (in
                     * padding: size unchanged); e and idx point there until the array outgrows them */
    uint8_t iters;  /* by-reference foreach loops iterating it (phpn_ht_iters; 255: maybe more, stays set) (in padding) */
    uint32_t pos;   /* internal pointer for current()/next()/reset()/end(): slot in e[] (in padding: size unchanged) */
    uint32_t *idx;  /* 0 = empty, otherwise entry index + 1 */
    PEntry *e;
    int64_t next_index;
};

/* a small array (capacity PHPN_ARR_SMALL) is one block: the header, its entries and, in hash mode, its index. One
 * allocation instead of three, and a read of a key touches one block instead of three (the catalog rows and
 * records programs keep are mostly such arrays) */
#define PHPN_ARR_SMALL 4
#define PHPN_ARR_SMALL_IDX 8
static inline PEntry *phpn_arr_small_e(PArr *a) { return (PEntry *)(a + 1); }
static inline uint32_t *phpn_arr_small_idx(PArr *a) { return (uint32_t *)(phpn_arr_small_e(a) + PHPN_ARR_SMALL); }
/* a program with __destruct makes no small arrays: the eager destructor checks tell a dropped array's entries apart
 * from the array itself by block, which a one-block array defeats (an object it held would be destructed late) */
extern bool phpn_arr_no_small;
#ifdef PHPN_DTOR_PROGRAM
__attribute__((constructor)) static void phpn_dtor_program_init(void) { phpn_arr_no_small = true; }
#endif

typedef Value (*PCallFn)(PClosure *self, int argc, Value *argv);
struct PClosure {
    PCallFn fn;
    const char *name;
    Value this_;     /* $this for a closure created inside a method */
    PClass *scope;   /* class for visibility checks */
    PClass *called;  /* for static:: */
    int n;
    uint32_t id;     /* its object id (a Closure is an object in PHP) */
    Value cap[];
};

/* ---------- resources (file streams) ---------- */
#include <stdio.h>
#include <stdarg.h>
/* stream filters (lib/stream_filter.php): wfilter(res, data, closing) returns what to write; rfilter(res) filters the
   unread rest of the stream once, before the first read */
struct PRes { uint32_t id; int kind; FILE *fp; bool closed; bool is_std; FILE *wfp; int fd; Value wfilter; Value rfilter;
              int rw; /* fopen() mode: 1 read, 2 write, 3 both (0: not recorded) */
              Value uri; char mode[8]; /* fopen() arguments, for stream_get_meta_data() */
              /* a pipe of proc_open() (reads return what is available); a process (RES_PROC, runtime/mod_proc.c): its
                 pid (Windows: process handle in h), wait status, flags; extra: the process's pipes, or the object behind
                 a user-space stream (stream_wrapper_register(), lib/stream_wrapper.php: every operation goes there) */
              bool pipe; bool user; uint8_t pflags; int pstatus; int64_t pid; void *h; Value extra;
              /* 1 + the position fseek() / rewind() moved to (0: none since): feof() is false until a read, as in PHP */
              long seek_pos; };
enum { RES_STREAM = 1, RES_SOCKET, RES_SERVER, RES_FILTER, RES_CONTEXT, RES_PROC };
/* a user-space stream or directory (PRes.user): the builtin's call goes to lib/stream_wrapper.php */
Value phpn_ustream_call(const char *fn, int argc, Value *argv);
void phpn_default_ctx(void); /* runtime/stdlib.c: the default stream context, made on first use */
#define PHPN_USTREAM(v) ((v).t == T_RESOURCE && (v).r->user && !(v).r->closed)
bool phpn_us_path(Value p); /* the path's scheme is served by a user wrapper (or an unregistered built-in one) */
#define PHPN_USTREAM_ARG0(fn) do { if (argc > 0 && PHPN_USTREAM(phpn_deref(argv[0]))) return phpn_ustream_call(fn, argc, argv); } while (0)
#define PHPN_UPATH(fn) do { if (argc > 0 && phpn_us_path(argv[0])) return phpn_ustream_call(fn, argc, argv); } while (0)
/* the type get_resource_type() and var_dump() name ("stream", "stream-context", ...) */
const char *phpn_res_type(const PRes *r);
/* runtime/net.c: read from a socket (like PHP: available bytes, does not wait to fill) */
size_t phpn_sock_read(PRes *r, char *buf, size_t n);
Value phpn_res_new(FILE *fp, bool is_std);
Value phpn_res_stdin(void);
Value phpn_res_stdout(void);
Value phpn_res_stderr(void);

/* ---------- classes and objects ---------- */
enum { VIS_PUBLIC = 1, VIS_PROTECTED = 2, VIS_PRIVATE = 4 };
enum { CLS_ABSTRACT = 1, CLS_INTERFACE = 2, CLS_FINAL = 4, CLS_ENUM = 8, CLS_TRAIT = 16, CLS_HIDDEN_PROPS = 32,
       /* set by phpn_new() on the first instance: the class can be instantiated; it implements Throwable */
       CLS_NEW_CHECKED = 1 << 10, CLS_THROWABLE = 1 << 11,
       /* __destruct declared by the program (not phpn's lib): phpn_discard() checks for it */
       CLS_EAGER_DTOR = 1 << 12,
       /* #[\AllowDynamicProperties] on the class or a parent; a class of phpn's prelude or lib (internal in PHP) */
       CLS_ALLOW_DYN = 1 << 15, CLS_INTERNAL = 1 << 16,
       /* a class declared at run time by eval()'d code (runtime/mod_interp.c): the compiler's whole-program view of the
        * class hierarchy does not cover it, so calls bound at compile time check for it */
       CLS_INTERP = 1 << 13,
       /* an enum, a readonly class or an internal class PHP declares without dynamic properties: creating one is an Error */
       CLS_NO_DYN = 1 << 17 };

typedef Value (*PMethodFn)(Value self, PClass *called, int argc, Value *argv);
/* type descriptor (runtime/types.c) */
enum { TY_NULL = 1u << T_NULL, TY_BOOL = 1u << T_BOOL, TY_INT = 1u << T_INT, TY_FLOAT = 1u << T_FLOAT, TY_STRING = 1u << T_STRING,
       TY_ARRAY = 1u << T_ARRAY, TY_CLOSURE = 1u << T_CLOSURE, TY_OBJECT = 1u << T_OBJECT, TY_RESOURCE = 1u << T_RESOURCE,
       TY_FALSE = 1u << 16, TY_TRUE = 1u << 17, TY_CALLABLE = 1u << 18, TY_MIXED = 1u << 20 };
typedef struct PType { uint32_t mask; int ncls; PClass *const *cls; const char *name; } PType;

/* set_vis: visibility of writes when it differs (asymmetric visibility, PHP 8.4; a public readonly property is implicitly
 * protected(set)); get/set: property hooks (methods "$name::get" / "$name::set"); pflags: PF_* */
typedef struct PPropInfo { const char *name; uint32_t len; int vis; PClass *decl; bool readonly; const char *type; const PType *ty; bool strict;
                 int set_vis; int pflags; PMethodFn get; PMethodFn set;
                 int ord; /* declaration order in its class, static properties counted (Reflection); 0: unknown */ } PPropInfo;
enum { PF_GET = 1, PF_SET = 2, PF_VIRTUAL = 4 /* hooked property without a backing value */ };
#define PF_HOOKED (PF_GET | PF_SET | PF_VIRTUAL)
/* parameter of a method, for named arguments resolved at run time (flags: PARAM_OPTIONAL, PARAM_VARIADIC) */
/* with PARAM_DEFAULT, the default value follows the type's NUL (type "" when none is declared), encoded: "n" null,
 * "b0"/"b1", "i<int>", "f<float>", "s<string>", "a" empty array, "u" not a constant — recorded for Reflection and the
 * eval() interpreter only (phpn_param_def()) */
typedef struct { const char *name; int flags; const char *type; /* declared type or NULL (Reflection) */ } PParamInfo;
Value phpn_param_row(const PParamInfo *p);
#define PARAM_OPTIONAL 1
#define PARAM_VARIADIC 2
#define PARAM_DEFAULT 8
static inline const char *phpn_param_def(const PParamInfo *p) {
    return (p->flags & PARAM_DEFAULT) && p->type ? p->type + strlen(p->type) + 1 : NULL;
}
typedef struct { const char *name; PMethodFn fn; int vis; PClass *decl; bool is_static; bool is_abstract;
                 const PParamInfo *params; int n_params; const char *ret_type; /* declared return type or NULL */ } PMethodInfo;
/* info: a typed static property's type (the type source of a reference to it), NULL when it has none */
/* def: the declared default value (NULL: unknown); ord: as in PPropInfo */
typedef struct { const char *name; Value *slot; int vis; PClass *decl; int set_vis; const struct PPropInfo *info; Value *def; int ord; } PStaticInfo;
typedef struct { const char *name; Value (*get)(void); int vis; PClass *decl; } PConstInfo;

struct PClass {
    const char *name;
    PClass *parent;
    PClass **ifaces; int n_ifaces;          /* all interfaces (including inherited) */
    const PPropInfo *props; int n_props;    /* instance properties, order = slot */
    void (*init_props)(Value *props);
    const PMethodInfo *methods; int n_methods;
    const PStaticInfo *statics; int n_statics;
    const PConstInfo *consts; int n_consts;
    PMethodFn ctor;
    PMethodFn tostring;
    PMethodFn clone_hook;
    int flags;
    PMethodFn dtor;
    const char *const *traits; int n_traits; /* the traits the declaration uses (class_uses()) */
    /* runtime/object.c: __get, __set, __isset, __unset of the class, looked up on first use (bit k of magic_known) */
    const PMethodInfo *magic_m[4]; unsigned magic_known;
};

/* lazy: OBJ_LAZY* flags of a lazy object (PHP 8.4, runtime/lazy.c); in the padding after id, so PObj keeps its size */
struct PObj { PClass *cls; uint32_t id; uint32_t lazy; PArr *dyn; Value props[]; };

/* ---------- lazy objects (runtime/lazy.c) ----------
 * An uninitialized lazy object (ghost or proxy) has OBJ_LAZY set and its lazy properties are T_UNDEF, so the inline
 * fast paths of the generated code fall through to the runtime, which initializes the object first. An initialized
 * proxy (OBJ_LAZY_INIT) keeps all its slots T_UNDEF and the runtime forwards every property access to the real
 * instance. */
enum { OBJ_LAZY = 1, OBJ_LAZY_PROXY = 2, OBJ_LAZY_INIT = 4, OBJ_LAZY_RUNNING = 8 };
typedef struct PLazy {
    Value init;      /* the initializer (ghost) or factory (proxy) */
    Value inst;      /* an initialized proxy: the real instance */
    int options;     /* ReflectionClass::SKIP_* */
    uint32_t n_lazy; /* slots still lazy; 0: the object is no longer lazy */
    uint8_t lazy[];  /* per slot: 1 when the property is lazy */
} PLazy;
PLazy *phpn_lazy_info(PObj *o);
/* initializes a lazy object: the object whose properties to use (the object itself, or the real instance of a proxy) */
PObj *phpn_lazy_init(PObj *o);
/* without initializing: the real instance of an initialized proxy, the object itself otherwise */
PObj *phpn_lazy_peek(PObj *o);
/* the real instance of an initialized proxy (itself perhaps a proxy: var_dump() shows each level), else o */
PObj *phpn_lazy_instance(PObj *o);
/* a property access on a lazy object (kind 0 read, 1 write, 2 isset, 3 unset): the object to access, after
 * initializing it when the access needs that (runtime/object.c) */
Value phpn_lazy_target(Value obj, const char *name, uint32_t len, PClass *scope, int kind);
/* clone of a lazy object (initializes it): true with *out set when it is a proxy (a new proxy of a clone of the instance) */
bool phpn_lazy_clone(PObj *src, Value *out);
static inline PObj *phpn_lazy_full(PObj *o) { return __builtin_expect(o->lazy != 0, 0) ? phpn_lazy_init(o) : o; }
/* the garbage collector: marks the data of the lazy objects that are alive (until nothing changes), then forgets the
 * dead ones (sweep) */
void phpn_lazy_gc_mark(bool (*marked)(void *), void (*mark)(void *));
void phpn_lazy_gc_sweep(bool (*marked)(void *));

/* __destruct when the last reference goes (runtime/gc.c, "eager __destruct"). While objects of a class with a
 * destructor declared by the program exist (phpn_eager_live), the places where a last reference may go report it:
 * a dropped value (overwritten or unset variable, property or element; a discarded call result or `new X;`), a
 * function return or an exception unwinding below phpn_dtor_watch. A check at the start of the next statement (or
 * before the next output) finds out which of those objects nothing references any more and runs their destructors. */
extern size_t phpn_eager_live;
extern int phpn_dtor_watch;
void phpn_dtor_drop_slow(Value old, bool strong);
void phpn_dtor_scope_exit(int depth);
void phpn_dtor_unwind_exit(int depth); /* (an exception: the innermost frame's first) */
void phpn_dtor_unwind(void);
void phpn_discard_slow(Value v);
void phpn_new_discard(PClass *c, int argc, Value *argv); /* `new X(...);` */
/* owning variables (src/Compiler/OwnVars.php): the old value an owning variable held the only reference to */
void phpn_own_release(Value v);
void phpn_own_release_arr(Value v); /* the objects of an owning array variable */
Value phpn_own_assign_arr(Value *dst, Value v);
Value phpn_own_dim_set(Value *base, Value key, Value v);
Value phpn_own_dim_append(Value *base, Value v);
void phpn_own_unset_dim(Value *base, Value key);
Value phpn_new_own(PClass *c); /* phpn_new() of `$x = new C(...)` (C's constructor keeps no $this) */
void phpn_new_release(PClass *c, int argc, Value *argv); /* `new X(...);` (a constructor that keeps no $this) */
/* holds no array, object or closure (nothing a __destruct check could destruct) */
#define PHPN_OWN_PLAIN(v) ((uint32_t)((v).t - T_ARRAY) > T_OBJECT - T_ARRAY)
static inline Value phpn_own_assign(Value *dst, Value v) { Value old = *dst; *dst = v; phpn_own_release(old); return v; }
/* old: the value a slot held before a write (strong: the slot was unset or set to null) */
static inline void phpn_dtor_drop(Value old, bool strong) {
    if (__builtin_expect((uint32_t)(old.t - T_ARRAY) <= T_OBJECT - T_ARRAY && phpn_eager_live != 0, 0)) phpn_dtor_drop_slow(old, strong);
}
/* the result of an expression statement is dropped (`$fail('msg');`, `Route::resource(...)->only(...);`) */
static inline void phpn_discard(Value v) {
    if (__builtin_expect((uint32_t)(v.t - T_ARRAY) <= T_OBJECT - T_ARRAY && phpn_eager_live != 0, 0)) phpn_discard_slow(v);
}

/* inline caches of property slots and methods, one per access site in the generated code. They are polymorphic:
 * a site that sees objects of a few classes (an interface method called on several implementations) keeps one
 * entry per class instead of looking the name up again on every class change. */
#define PHPN_IC_WAYS 4
typedef struct { PClass *cls[PHPN_IC_WAYS]; int slot[PHPN_IC_WAYS]; unsigned next; } PPropCache;
typedef struct { PClass *cls[PHPN_IC_WAYS]; const PMethodInfo *m[PHPN_IC_WAYS]; unsigned next; } PMethodCache;
static inline bool phpn_pc_get(const PPropCache *c, const PClass *k, int *slot) {
    if (!c) return false;
    for (int i = 0; i < PHPN_IC_WAYS; i++)
        if (c->cls[i] == k) { *slot = c->slot[i]; return true; }
    return false;
}
static inline void phpn_pc_set(PPropCache *c, PClass *k, int slot) {
    if (!c) return;
    unsigned i = c->next++ % PHPN_IC_WAYS;
    c->cls[i] = k;
    c->slot[i] = slot;
}
static inline bool phpn_mc_get(const PMethodCache *c, const PClass *k, const PMethodInfo **m) {
    if (!c) return false;
    for (int i = 0; i < PHPN_IC_WAYS; i++)
        if (c->cls[i] == k) { *m = c->m[i]; return true; }
    return false;
}
static inline void phpn_mc_set(PMethodCache *c, PClass *k, const PMethodInfo *m) {
    if (!c) return;
    unsigned i = c->next++ % PHPN_IC_WAYS;
    c->cls[i] = k;
    c->m[i] = m;
}

typedef struct { const char *name; PClass *cls; } PClassEntry;
extern const PClassEntry phpn_class_table[];
extern const int phpn_class_table_len;

/* standard classes from the prelude (defined in generated code) */
extern PClass cls_Throwable, cls_Exception, cls_Error, cls_TypeError, cls_ValueError, cls_ArithmeticError,
    cls_DivisionByZeroError, cls_ArgumentCountError, cls_UnhandledMatchError, cls_JsonException, cls_stdClass;

static inline Value phpn_obj_value(PObj *o) { Value v; v.t = T_OBJECT; v.len = 0; v.o = o; return v; }
Value phpn_new(PClass *c);
void phpn_ctor_access(PClass *k, PClass *scope);
PClass *phpn_closure_called(PClosure *c); /* new $cls(): a private / protected constructor */
Value phpn_enum_case_new(PClass *c);
Value phpn_enum_arg(Value v, bool int_backed, const char *fn);
__attribute__((noreturn)) void phpn_enum_from_fail(Value v, const char *enum_name);
const PMethodInfo *phpn_find_method(PClass *c, const char *name, size_t len);
Value phpn_prop_get_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
Value phpn_prop_get_quiet_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
/* $obj->name read: a declared property whose slot is in the site's inline cache is read directly */
static inline Value phpn_prop_get(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    int slot;
    if (cache && obj.t == T_OBJECT && phpn_pc_get(cache, obj.o->cls, &slot) && obj.o->props[slot].t != T_UNDEF) {
        Value v = obj.o->props[slot];
        return __builtin_expect(v.t == T_REF, 0) ? *v.p : v;
    }
    return phpn_prop_get_slow(obj, name, len, cache, scope);
}
static inline Value phpn_prop_get_quiet(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    int slot;
    if (cache && obj.t == T_OBJECT && phpn_pc_get(cache, obj.o->cls, &slot) && obj.o->props[slot].t != T_UNDEF) {
        Value v = obj.o->props[slot];
        return __builtin_expect(v.t == T_REF, 0) ? *v.p : v;
    }
    return phpn_prop_get_quiet_slow(obj, name, len, cache, scope);
}
Value *phpn_prop_w(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
Value phpn_prop_assign_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, Value v);
bool phpn_prop_isset(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
void phpn_prop_unset(Value obj, const char *name, uint32_t len, PClass *scope);
Value phpn_method_call_slow(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv);
/* $obj->name(...): an instance method found in the site's inline cache is called directly */
static inline Value phpn_method_call(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv) {
    const PMethodInfo *m;
    if (cache && obj.t == T_OBJECT && phpn_mc_get(cache, obj.o->cls, &m) && !m->is_static && !m->is_abstract)
        return m->fn(obj, obj.o->cls, argc, argv);
    return phpn_method_call_slow(obj, name, len, cache, scope, argc, argv);
}
Value phpn_static_call(PClass *cls, const char *name, uint32_t len, PClass *scope, Value this_, int argc, Value *argv);
/* static::name(...), $cls::name(...): a static method found in the site's inline cache (keyed by the class) is called
 * directly; the runtime fills the cache only with an accessible, static, non-abstract method */
Value phpn_static_call_slow(PClass *cls, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, Value this_, int argc, Value *argv);
static inline Value phpn_static_call_ic(PClass *cls, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, Value this_,
                                        int argc, Value *argv) {
    const PMethodInfo *m;
    if (phpn_mc_get(cache, cls, &m)) return m->fn((Value){.t = T_NULL}, cls, argc, argv);
    return phpn_static_call_slow(cls, name, len, cache, scope, this_, argc, argv);
}
/* named arguments mapped to positions by the signature of the method actually called (receiver not known at compile time) */
Value phpn_method_call_named(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv,
                             int nn, const char *const *names, Value *nvals);
Value phpn_static_call_named(PClass *cls, const char *name, uint32_t len, PClass *scope, Value this_, int argc, Value *argv,
                             int nn, const char *const *names, Value *nvals);
Value *phpn_static_prop(PClass *cls, const char *name, PClass *scope);
Value phpn_class_const(PClass *cls, const char *name);
Value phpn_class_const_dyn(PClass *cls, Value name);
PClass *phpn_dyn_scope_class(PClass *scope, int parent);
bool phpn_instanceof_cls(PClass *c, PClass *target);
static inline bool phpn_instanceof(Value v, PClass *target) {
    return v.t == T_OBJECT && (v.o->cls == target || phpn_instanceof_cls(v.o->cls, target));
}
/* a class by name; one that is not known runs the spl_autoload_register() loaders first */
PClass *phpn_class_lookup(const char *name, size_t len, bool fatal);
/* a class by name, without autoloading (instanceof, class_exists($n, false), phpn's own classes) */
PClass *phpn_class_find(const char *name, size_t len);
/* $v instanceof $cls with a class name or object made at run time: false for an unknown class (no autoloading) */
bool phpn_instanceof_value(Value v, Value cls);
bool phpn_callable_special(Value v, bool warn, PClass **cls, Value *this_, const char **m, size_t *mn);
PClass *phpn_class_of_value(Value v);
/* $v::class: the class of an object, TypeError otherwise */
PClass *phpn_class_of_object(Value v);
Value phpn_object_class_name(Value v);
Value phpn_clone(Value v);
/* clone($obj, ['prop' => $value]) (PHP 8.5): the properties are assigned in the caller's scope after __clone() */
Value phpn_clone_with(Value v, Value with, PClass *scope);
bool phpn_prop_value(PObj *o, int i, Value *out);
Value *phpn_prop_rw_slow(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
/* the declared property whose slot the last phpn_prop_rw() returned (NULL: a dynamic property, or none) */
extern const struct PPropInfo *phpn_rw_prop;
/* a static property for writing: checks its set visibility (asymmetric visibility) */
Value *phpn_static_prop_w(PClass *cls, const char *name, PClass *scope, bool direct);
/* #[\Deprecated] (E_USER_DEPRECATED) and #[\NoDiscard] (E_USER_WARNING) messages */
void phpn_user_deprecated(const char *msg);
const char *phpn_attr_message(const char *what, const char *attr, Value msg, Value since, bool strict);
void phpn_user_nodiscard(const char *msg);
void phpn_user_nodiscard_v(const char *base, Value msg, bool strict);
Value phpn_obj_to_str(Value v);
Value phpn_class_name(PClass *c);

Value phpn_get_object_vars(Value obj, PClass *scope);
Value phpn_get_object_vars_plain(Value obj, PClass *scope); /* the values of references (foreach over an object) */
extern bool phpn_props_keep_refs;
void phpn_escape(void *p);
Value phpn_slot_undef(Value obj, int slot); /* an uninitialized or unset() property read */
PHPN_INLINE Value phpn_slot_get(Value obj, int slot) {
    Value v = obj.o->props[slot];
    if (__builtin_expect(v.t == T_UNDEF, 0)) return phpn_slot_undef(obj, slot);
    return __builtin_expect(v.t == T_REF, 0) ? *v.p : v;
}
PHPN_INLINE Value phpn_slot_get_quiet(Value obj, int slot) {
    Value v = obj.o->props[slot];
    if (v.t == T_UNDEF) { v.t = T_NULL; v.len = 0; v.i = 0; }
    return __builtin_expect(v.t == T_REF, 0) ? *v.p : v;
}

/* Sequential walks over big arrays prefetch the entry `PHPN_PF_AHEAD` slots ahead: entries are 40 bytes, and between
 * two reads the interpreter runs enough instructions that the hardware prefetcher falls behind (eval()'d loop over a
 * 1M-element array: 24 -> 7.5 ns per element). rw: 0 read, 1 write. */
#define PHPN_PF_AHEAD 32
#if defined(__GNUC__) || defined(__clang__)
#define PHPN_PREFETCH_E(a, i, lim, rw)                                                                                 \
    do {                                                                                                               \
        if ((size_t)(i) + PHPN_PF_AHEAD < (size_t)(lim))                                                               \
            __builtin_prefetch((const void *)((uintptr_t)(a)->e + ((size_t)(i) + PHPN_PF_AHEAD) * sizeof(PEntry)), rw); \
    } while (0)
#else
#define PHPN_PREFETCH_E(a, i, lim, rw) ((void)0)
#endif

/* ---------- foreach iteration (array, object, Iterator) ---------- */
typedef struct { int kind; PArr *a; uint32_t i; Value obj; bool started; } PIter;
void phpn_iter_begin(PIter *it, Value v, PClass *scope);
bool phpn_iter_next_obj(PIter *it, Value *k, Value *v);
bool phpn_gen_iter_next(PIter *it, Value *k, Value *v);
static inline bool phpn_iter_next(PIter *it, Value *k, Value *v) {
    if (it->kind == 1) {
        PArr *a = it->a;
        PHPN_PREFETCH_E(a, it->i, a->used, 0);
        while (it->i < a->used) {
            PEntry *e = &a->e[it->i++];
            if ((e->key.t != T_UNDEF)) { *k = e->key; *v = e->val; if (__builtin_expect(v->t == T_REF, 0)) *v = *v->p; return true; }
        }
        return false;
    }
    if (it->kind == 2) return phpn_iter_next_obj(it, k, v);
    if (it->kind == 3) return phpn_gen_iter_next(it, k, v);
    return false;
}
static inline void phpn_iter_end(PIter *it) { if (it->kind == 1 && it->a->rc > 1) it->a->rc--; }

/* foreach ($a as &$v) over an array: an iterator registered with the array (PHP's HashTableIterator), whose position
 * the array's own operations move when they move, delete or compact elements, or duplicate the array. The loop keeps it
 * on its stack (the table phpn_ht_iters points to it); slot: its index there (UINT32_MAX: not registered). pos: the slot
 * the next fetch starts at. bound: the address of the loop's value variable ($v points into a->e while the element
 * is no reference): before the array moves its entries, that element becomes a reference and $v is pointed at its
 * box. next_copy: the iterators added for copies of the array (a circle; itself: none). serial / owner: a throw
 * drops the iterators registered after its try on the same stack (owner: the generator or fiber, NULL: main). copy:
 * an iterator of a copy (dropped with the one it copies) */
typedef struct PHtIter { PArr *a; uint32_t pos; uint32_t slot; struct PHtIter *next_copy; uint64_t serial; void *owner;
                         Value **bound; bool copy; } PHtIter;
extern PHtIter **phpn_ht_iters; /* the registered iterators (NULL: a free slot) */
extern uint32_t phpn_ht_iters_used;
extern uint64_t phpn_ht_iter_serial;
extern uint32_t phpn_ht_iters_cap;
void phpn_ht_iter_add_slow(PHtIter *it, PArr *a, Value **bound);
void phpn_ht_iter_del_slow(PHtIter *it);
extern struct PGen *phpn_cur_gen;
/* registers it (a loop's iterator: on top of the table, as loops nest) */
PHPN_INLINE void phpn_ht_iter_add(PHtIter *it, PArr *a, Value **bound) {
    uint32_t i = phpn_ht_iters_used;
    if (__builtin_expect(i == phpn_ht_iters_cap || a->iters == 255, 0)) { phpn_ht_iter_add_slow(it, a, bound); return; }
    phpn_ht_iters[i] = it;
    phpn_ht_iters_used = i + 1;
    it->slot = i;
    it->a = a;
    it->pos = 0;
    it->next_copy = it;
    it->serial = ++phpn_ht_iter_serial;
    it->owner = phpn_cur_gen;
    it->bound = bound;
    it->copy = false;
    a->iters++;
}
/* the loop ends */
PHPN_INLINE void phpn_ht_iter_del(PHtIter *it) {
    uint32_t i = it->slot;
    if (__builtin_expect(i + 1 == phpn_ht_iters_used && it->next_copy == it && it->a->iters != 255, 1)) {
        it->a->iters--;
        it->slot = UINT32_MAX;
        phpn_ht_iters_used = i;
        if (__builtin_expect(i != 0 && !phpn_ht_iters[i - 1], 0)) phpn_ht_iter_del_slow(NULL);
        return;
    }
    phpn_ht_iter_del_slow(it);
}
void phpn_ht_iter_switch(PHtIter *it, Value *arr);
void phpn_ht_iters_unwind(uint64_t serial);         /* a throw: the iterators of the frames it leaves */
void phpn_ht_iters_drop_owner(void *owner);         /* a generator / fiber stack goes */
void phpn_ht_iters_box_bound(PArr *a);              /* before a's entries move: the bound elements become references */
void phpn_ht_iters_clamp(PArr *a, uint32_t max);
void phpn_ht_iters_update(PArr *a, uint32_t from, uint32_t to);
uint32_t phpn_ht_iters_lower_pos(PArr *a, uint32_t start);
void phpn_ht_iters_move(PArr *from, PArr *to);      /* the iterators of `from` go to `to` (it replaced `from`) */
void phpn_ht_iters_advance(PArr *a, uint32_t step);
Value *phpn_fe_rw_last(Value *arr, Value *vp);
Value *phpn_ht_iters_capture(Value *p);
/* the storage a reference is taken to (see phpn_ht_iters_capture()) */
static inline Value *phpn_ref_src(Value *p) {
    if (__builtin_expect(phpn_ht_iters_used != 0, 0)) return phpn_ht_iters_capture(p);
    return p;
}
/* the array as PHP would keep it packed (each key is its slot): array functions move iterators as PHP does for it */
bool phpn_arr_php_packed(PArr *a);
/* a was replaced by r, built from the elements of a live[] marks (in order): its iterators go to r, each to the
 * element it was at (or the next one); one past php_used (PHP's end of a) keeps its distance to the end */
void phpn_ht_iters_remap(PArr *a, const bool *live, uint32_t php_used, PArr *r);      /* after the loop: $v stays a reference to the last element */
/* the slot of the next element, or UINT32_MAX at the end */
PHPN_INLINE uint32_t phpn_fe_rw_fetch(Value *arr, PHtIter *it) {
    if (__builtin_expect(it->a != arr->a, 0)) phpn_ht_iter_switch(it, arr);
    PArr *a = arr->a;
    uint32_t p = it->pos;
    while (p < a->used && a->e[p].key.t == T_UNDEF) p++;
    if (p >= a->used) return UINT32_MAX;
    it->pos = p + 1;
    return p;
}

/* ---------- generators (runtime/gen.c) ---------- */
typedef struct PGen {
    void *sp, *caller_sp;
    char *stack, *stack_top;
    struct PGen *caller_gen;
    struct PGen *deleg; /* the generator this one runs `yield from` on (runtime/gen.c resume()) */
    struct PTry *try_top;
    int state;
    bool has_exc, throw_in, moved, scanned;
    bool in_deleg; /* resumed: its delegate runs, it stays at its yield */
    bool threw;    /* a Fiber that ended with an exception */
    bool by_ref;   /* function &gen(): its yields give references (cur_val T_REF to a box), foreach (... as &$v) binds them */
    struct PGen *susp_gen; /* a Fiber suspended inside a generator that runs in it: that generator (for the GC) */
    Value (*body)(struct PGen *g);
    /* a stackless generator (the eval() interpreter's): step(g) runs the body on the caller's stack up to its next
     * yield (true, cur_key/cur_val set) or its end (false, retval set); its frame is the block [sp, stack_top) */
    bool (*step)(struct PGen *g);
    void *vm;
    Value this_;
    PClass *called;
    PClosure *closure;
    int argc;
    Value *argv;
    Value cur_key, cur_val, sent, retval, exception, pending_throw, obj;
    int64_t largest_key;
    const struct PFnInfo_ *fi; /* for stack traces: the generator function */
    int susp_line;     /* phpn_line where it stopped last (the line of its yield) */
    char *floor;       /* the stack overflow check's limit on its stack (see phpn_stack_mark) */
    char *mark;        /* phpn_stack_mark while it runs: lowered towards floor as its calls go deeper */
    size_t stack_size; /* the size of its stack */
    bool own_stack;    /* a Fiber's: mapped (or malloc'd) by runtime/gen.c, released by phpn_gen_release() */
    /* fin: its object (the Generator, or the Fiber) is finalizable (runtime/gc.c): dropped while suspended, it is
     * resumed with the unwind exit so that its pending finally blocks run (phpn_gen_finalize()); forced: that
     * happens now (a yield or Fiber::suspend() then throws) */
    bool fin, forced;
    int base_depth;    /* phpn_depth its body ran at when it last ran (its try blocks recorded depths from it) */
    struct PFrameRec *frames; int cap_frames; /* a suspended Fiber: its frames (phpn_frames), put back on resume */
#ifdef __EMSCRIPTEN__
    /* ASYNCIFY: the two sides of the switch (runtime/gen.c PCtx: an emscripten_fiber_t and the buffer that keeps
     * the wasm locals of that side while it is stopped); WebAssembly has no stack switching in assembly */
    void *fiber, *caller_fiber;
    int js_win[4]; /* while it is stopped: its engine stack check (see phpn_js_low), relative to its depth */
    bool overflow; /* the engine's stack ran out in it: it ends with a stack overflow Error (runtime/gen.c) */
#endif
} PGen;
/* the ini setting fiber.stack_size in bytes (0: the default of the target, runtime/gen.c) */
extern size_t phpn_fiber_stack_size;
/* the GC drops a garbage generator or fiber: what runtime/gen.c allocated outside the GC heap for it */
void phpn_gen_release(PGen *g);
#if defined(__EMSCRIPTEN__) && !defined(PHPN_WEB_JSPI)
/* ASYNCIFY: unwinds the wasm stack and calls scan() on the buffer that holds every wasm local (the GC's
 * replacement for emscripten_scan_registers(), whose buffer has a fixed size); and the locals a stopped side of a
 * generator or fiber switch keeps in its own buffer (false when it holds none) */
void phpn_web_scan_registers(void (*scan)(void *begin, void *end));
bool phpn_web_ctx_saved(void *ctx, char **lo, char **hi);
#endif
extern PGen *phpn_cur_gen;
extern PGen **phpn_gens;
extern size_t phpn_n_gens;
extern PClass cls_Generator;
Value phpn_gen_new(Value (*body)(PGen *), int argc, Value *argv, Value this_, PClass *called, PClosure *closure);
Value phpn_gen_new_step(bool (*step)(PGen *), int argc, Value *argv, Value this_, PClass *called, PClosure *closure);
Value phpn_gen_yield(PGen *g, Value key, Value val);
Value phpn_gen_yield_auto(PGen *g, Value val);
Value phpn_gen_yield_from(PGen *g, Value src);
/* a generator that can stop inside a try with finally (CodeGen::genFin()): its pending finally blocks run when it
 * is dropped while suspended, or at the end of the program */
Value phpn_gen_fin(Value gen);
/* runtime/gc.c's destructor of a finalizable Generator or Fiber object (PGen.fin) */
void phpn_gen_finalize(PObj *o);
/* the Fiber class (lib/fiber.php), once a fiber was made */
extern PClass *phpn_cls_fiber;
/* the program uses Fiber and has finally blocks: a started fiber is finalizable (runtime/gen.c) */
extern bool phpn_fiber_fin;
/* the unwind exit a dropped generator or fiber is resumed with: no catch block matches it, finally blocks run */
extern Value phpn_unwind_exit;
static inline bool phpn_is_unwind_exit(Value v) { return v.t == T_OBJECT && phpn_unwind_exit.t == T_OBJECT && v.o == phpn_unwind_exit.o; }
/* a finalizable object that needs no finalization any more (a generator or fiber that finished) */
void phpn_gc_forget_finalizer(PObj *o);
/* ex gets prev at the end of its chain of previous exceptions (unless prev is in it already) */
void phpn_exception_chain(Value ex, Value prev);
/* function &gen(): marks the new generator as one that yields by reference */
Value phpn_gen_by_ref(Value gen);
/* the storage the generator object's current yield refers to (a by-reference generator), or NULL */
Value *phpn_gen_cur_ref(Value gen);

/* ---------- type checks ---------- */
Value phpn_param_slow(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname, int decl);
Value phpn_ret_slow(Value v, const PType *t, bool strict, const char *fn);
__attribute__((noreturn)) void phpn_ret_none(const PType *t, const char *fn);
__attribute__((noreturn)) void phpn_never_returned(const char *fn);
Value phpn_prop_check_slow(Value v, const PType *t, bool strict, const char *cls, const char *prop);
/* v checked against t (coerced into *out unless strict); false: not accepted */
bool phpn_type_accepts(Value v, const PType *t, bool strict, Value *out);
bool phpn_is_callable_value(Value v);
/* decl: the function's location (the TypeError's line, as in PHP), 0 when unknown */
Value phpn_byref_notice(Value v);
Value phpn_bcb(Value v, bool nullable, const char *fn, int argn, const char *pname);
Value phpn_barg_slow(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname);
/* an argument of a built-in function (scalar and array parameter types only) */
static inline Value phpn_barg(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname) {
    if (t->mask & (1u << v.t)) return v;
    return phpn_barg_slow(v, t, strict, fn, argn, pname);
}
/* the (type, class) pairs known to pass (runtime/types.c): whether an object matches a type depends only on its class */
#define PHPN_OBJ_TYPE_OK 512
typedef struct { const PType *t; const PClass *c; } PObjTypeOk;
extern PObjTypeOk phpn_obj_type_ok[PHPN_OBJ_TYPE_OK];
static inline size_t phpn_obj_type_slot(const PType *t, const PClass *c) {
    return (((uintptr_t)t >> 3) ^ ((uintptr_t)c >> 4) * 31) & (PHPN_OBJ_TYPE_OK - 1);
}
/* a value that a type accepts as it is (no coercion), decided without a call: a scalar of a listed type, an object of
 * exactly the declared class, or of a class already seen to pass (interfaces, parent classes, `static`, object) */
PHPN_INLINE bool phpn_type_fast(Value v, const PType *t) {
    if (v.t != T_OBJECT) return (t->mask >> v.t) & 1; /* (bool: TY_BOOL is the bit of T_BOOL) */
    if (t->ncls == 1 && t->cls[0] == v.o->cls) return true;
    const PObjTypeOk *e = &phpn_obj_type_ok[phpn_obj_type_slot(t, v.o->cls)];
    return e->t == t && e->c == v.o->cls;
}
PHPN_INLINE Value phpn_param(Value v, const PType *t, bool strict, const char *fn, int argn, const char *pname, int decl) {
    if (__builtin_expect(phpn_type_fast(v, t), 1)) return v;
    return phpn_param_slow(v, t, strict, fn, argn, pname, decl);
}
PHPN_INLINE Value phpn_ret(Value v, const PType *t, bool strict, const char *fn) {
    if (__builtin_expect(phpn_type_fast(v, t), 1)) return v;
    return phpn_ret_slow(v, t, strict, fn);
}
/* a value assigned to a typed property */
PHPN_INLINE Value phpn_prop_check(Value v, const PType *t, bool strict, const char *cls, const char *prop) {
    if (__builtin_expect(phpn_type_fast(v, t), 1)) return v;
    return phpn_prop_check_slow(v, t, strict, cls, prop);
}

/* ---------- exceptions ---------- */
#include <setjmp.h>
extern int phpn_line;
extern int phpn_silence; /* @ operator: warnings are suppressed when > 0 */
/* error_reporting(level) called while silenced: PHP's error_reporting is then not restored when the @ ends */
extern int phpn_silence_epoch;
/* setjmp/longjmp: on Windows (mingw) a variant without SEH unwind — for jumping between generator stacks */
#ifdef _WIN32
#define PHPN_SETJMP(b) _setjmp((b), NULL)
#define PHPN_LONGJMP(b, v) longjmp((b), (v))
#else
#define PHPN_SETJMP(b) _setjmp(b)
#define PHPN_LONGJMP(b, v) _longjmp((b), (v))
#endif
/* sp, gen: the stack pointer of the function of the try and the generator or fiber whose stack it is on (native
 * targets: phpn_throw() clears the frames it unwinds, see there) */
typedef struct PTry { jmp_buf jb; struct PTry *prev; int depth; int silence; int guards; char *sp; struct PGen *gen; uint64_t iters; } PTry;
/* active __get/__set recursion guards (object.c); a throw drops the ones pushed after the try */
extern int phpn_magic_guards_n;
/* recursion protection of var_dump() & co. (object.c): false when p is being shown already; leave() after a true */
bool phpn_rec_enter(const void *p);
void phpn_rec_leave(const void *p);
bool phpn_rec_active(const void *p);
/* Call stack (for stack traces): every PHP function/method pushes a frame on entry */
/* internal: a builtin that calls back into PHP code (array_map(), usort(), ...): the frames it calls show as
 * "[internal function]" in a stack trace, as PHP shows the calls an internal function makes */
/* sensitive: bit i set when parameter i is #[\SensitiveParameter] (bit 63: that and every later argument) */
typedef struct PFnInfo_ { const char *fn, *cls, *type; int internal; unsigned long long sensitive; } PFnInfo;
/* argv/argc: the arguments, for the "args" of a stack trace (recorded when the program may show them, see
 * CodeGen::$traceArgs; argc 0 otherwise) */
typedef struct PFrameRec { const PFnInfo *fi; int line; PObj *obj; /* $this of a method (debug_backtrace()) */
                 const Value *argv; int argc;
                 char *sp; /* WebAssembly: the stack pointer of the function at its entry (its frame's lowest address;
                            * __destruct checks: where the frame of the function it calls ends, see frame_top_above()) */
               } PFrame;
/* the current stack pointer of the calling function (the lowest address of its frame) */
#if defined(__EMSCRIPTEN__)
#define PHPN_SP() ((char *)emscripten_stack_get_current())
#elif defined(__x86_64__)
#define PHPN_SP() ({ char *sp_; __asm__ volatile("mov %%rsp, %0" : "=r"(sp_)); sp_; })
#elif defined(__aarch64__)
#define PHPN_SP() ({ char *sp_; __asm__ volatile("mov %0, sp" : "=r"(sp_)); sp_; })
#else
#define PHPN_SP() ((char *)__builtin_frame_address(0))
#endif
/* the main scope's frame (phpn_main()): its stack pointer, and where it ends (main()'s stack pointer) */
extern char *phpn_main_sp, *phpn_main_top;
#define PHPN_MAX_DEPTH 100000
extern PFrame phpn_frames[PHPN_MAX_DEPTH];
extern int phpn_depth;
__attribute__((noreturn)) void phpn_depth_overflow(void);
/* Stack overflow check: while a Fiber or a generator runs on its own stack, a PHP call below phpn_stack_mark calls
 * phpn_stack_deeper() (runtime/gen.c), which moves the mark down as the calls go deeper, down to the stack's floor:
 * its lowest address plus a reserve (for builtins and for making the Error). A call below the floor throws
 * "Maximum call stack size of N bytes reached" (as PHP does in a fiber whose fiber.stack_size is used up) instead
 * of crashing. NULL on the main stack, where PHPN_MAX_DEPTH applies. The mark also records how deep a stack was
 * used (WebAssembly clears that part when the stack is given back, see stack_unmap()). */
extern char *phpn_stack_mark;
void phpn_stack_deeper(void);
#if defined(__EMSCRIPTEN__)
uintptr_t emscripten_stack_get_current(void);
#define PHPN_STACK_LOW() (phpn_stack_mark && emscripten_stack_get_current() < (uintptr_t)phpn_stack_mark)
/* WebAssembly: the JavaScript engine's own stack (wasm frames, ~1 MB in browsers and node) runs out before the C
 * stack in a deep recursion, and the engine's RangeError cannot be caught by wasm code. A PHP call outside the
 * depths [phpn_js_low, phpn_js_low + phpn_js_span) asks the engine whether it has room for more calls
 * (phpn_js_stack_check(), runtime/gen.c): if so the window moves that many calls deeper, else the call throws
 * PHP's stack overflow Error. Below the window, the calls came back up (see runtime/gen.c for what then).
 * Each fiber and generator keeps its own (PGen.js_win). */
extern int phpn_js_low;
extern unsigned phpn_js_span;
void phpn_js_stack_check(void);
#define PHPN_JS_LOW(d) __builtin_expect((unsigned)(d) - (unsigned)phpn_js_low >= phpn_js_span, 0)
#else
#define PHPN_STACK_LOW() ((uintptr_t)__builtin_frame_address(0) < (uintptr_t)phpn_stack_mark)
#endif
PHPN_INLINE int phpn_frame_push(const PFnInfo *fi, int line) {
    int d = phpn_depth;
    if (__builtin_expect(d >= PHPN_MAX_DEPTH, 0)) phpn_depth_overflow();
    if (__builtin_expect(PHPN_STACK_LOW(), 0)) phpn_stack_deeper();
#if defined(__EMSCRIPTEN__)
    if (PHPN_JS_LOW(d)) phpn_js_stack_check();
#endif
    phpn_frames[d].fi = fi;
#if defined(__EMSCRIPTEN__)
    phpn_frames[d].sp = PHPN_SP(); /* (native code: the checks do not use it) */
#endif
    phpn_frames[d].line = line;
    phpn_frames[d].obj = NULL;
    phpn_frames[d].argc = 0;
    phpn_depth = d + 1;
    return d;
}
PHPN_INLINE int phpn_frame_push_obj(const PFnInfo *fi, int line, PObj *obj) {
    int d = phpn_frame_push(fi, line);
    phpn_frames[d].obj = obj;
    return d;
}
PHPN_INLINE void phpn_frame_pop(int *d) {
    phpn_depth = *d;
    phpn_line = phpn_frames[*d].line;
    if (__builtin_expect(*d < phpn_dtor_watch, 0)) phpn_dtor_scope_exit(*d); /* its locals may have held the last reference */
}
#define PHPN_FRAME(fi) int phpn_fr_ __attribute__((cleanup(phpn_frame_pop))) = phpn_frame_push(fi, phpn_line)
#define PHPN_FRAME_OBJ(fi, o) int phpn_fr_ __attribute__((cleanup(phpn_frame_pop))) = phpn_frame_push_obj(fi, phpn_line, o)
#define PHPN_FRAME_ARGS(c, v) (phpn_frames[phpn_fr_].argv = (v), phpn_frames[phpn_fr_].argc = (c))
/* a builtin that takes a callback, around its call: its frame (with its arguments) */
#define PHPN_BUILTIN_FRAME(fi, c, v) int phpn_bfr_ __attribute__((cleanup(phpn_frame_pop))) = phpn_frame_push(fi, phpn_line); \
    phpn_frames[phpn_bfr_].argv = (v); phpn_frames[phpn_bfr_].argc = (c)
#if defined(__EMSCRIPTEN__) || !(defined(__x86_64__) || defined(__aarch64__))
#define PHPN_TRY_SP(tr) ((tr).sp = NULL, (tr).gen = NULL)
#else
#define PHPN_TRY_SP(tr) ((tr).sp = PHPN_SP(), (tr).gen = phpn_cur_gen)
#endif
#define PHPN_TRY(tr) do { (tr).prev = phpn_try_top; (tr).depth = phpn_depth; (tr).silence = phpn_silence; (tr).guards = phpn_magic_guards_n; \
    PHPN_TRY_SP(tr); (tr).iters = phpn_ht_iter_serial; phpn_try_top = &(tr); } while (0)
Value phpn_build_trace(void);
/* assert() compiled in (zend.assertions >= 0 at build time): desc is the description or the assertion's text */
Value phpn_assert(Value cond, Value desc);
/* argv with v inserted at pos (argc + 1 values), for the arguments of a stack trace frame */
Value *phpn_argv_insert(int argc, const Value *argv, int pos, const Value *v);
extern bool phpn_exception_ignore_args;
extern int phpn_exception_string_param_max_len, phpn_assertions;
Value phpn_debug_backtrace(int options, int limit);
extern PTry *phpn_try_top;
extern Value phpn_exception;
extern int phpn_line;
extern const char *phpn_file;
extern const char *const phpn_files[]; /* generated; phpn_line = file << PHPN_LOC_SHIFT | line */
extern const bool phpn_files_strict[];  /* declare(strict_types=1) */
__attribute__((noreturn)) void phpn_throw(Value ex);
__attribute__((noreturn)) void phpn_throwf(PClass *cls, const char *fmt, ...);
/* a builtin called by name with too few or too many arguments (max -1: no limit) */
__attribute__((noreturn)) void phpn_builtin_argc_error(const char *name, int argc, int min, int max);

/* refs: the wrapper takes T_REF arguments itself (a user function, a by-reference builtin); for the others a call by
 * name passes plain values */
typedef struct { const char *name; PCallFn fn; bool refs; } PFuncEntry;
/* Generated by the compiler */
extern const PFuncEntry phpn_func_table[];
extern const int phpn_func_table_len;
/* " name name ": the builtins left out of phpn_func_table because the program never names them except in direct calls
 * (CodeGen::$calledByName; NULL: none left out) — only for the error message of a call by a name made at run time */
extern const char *const phpn_func_pruned;
/* parameters of user functions and closures, for ReflectionFunction (empty unless the program uses it) */
#define PARAM_BYREF 4
/* uses: a closure's captured variables in the order of PClosure.cap, "&name" for use (&$name) */
/* file, line, statics: what var_dump() shows of a closure (filled in only when the program dumps values); statics are
   the static variables of its body (names and storage; the storage of one used by reference holds a T_REF) */
typedef struct { PCallFn fn; const char *name; const PParamInfo *params; int n_params; const char *const *uses; int n_uses;
                 const char *file; int line; const char *const *statics; Value *const *static_slots; int n_statics; } PUserFnInfo;
/* what var_dump() and print_r() show of a closure: name, file, line, static, this, parameter (or function, ...) */
PArr *phpn_closure_debug_info(Value cl);
extern const PUserFnInfo phpn_fn_infos[];
extern const int phpn_fn_infos_len;

/* ---------- constructors ---------- */
static inline Value phpn_null(void) { Value v; v.t = T_NULL; v.len = 0; v.i = 0; return v; }
static inline Value phpn_bool(bool b) { Value v; v.t = T_BOOL; v.len = 0; v.i = b ? 1 : 0; return v; }
static inline Value phpn_int(int64_t i) { Value v; v.t = T_INT; v.len = 0; v.i = i; return v; }
static inline Value phpn_float(double f) { Value v; v.t = T_FLOAT; v.len = 0; v.f = f; return v; }
#define PHPN_NULL phpn_null()

/* ---------- memory (runtime/gc.c) ---------- */
void *phpn_alloc(size_t n);          /* scanned, zeroed block */
void *phpn_alloc_atomic(size_t n);   /* contains no pointers (strings etc.) */
void *phpn_alloc_entries(size_t n);  /* PEntry[] (zeroed): only typed key/value payloads are scanned */
void *phpn_alloc_small_arr(size_t n); /* a one-block small array (zeroed): see phpn_arr_new() */
void *phpn_alloc_string(size_t n);   /* string buffer (PBuf): atomic; its last byte (NUL) keeps end pointers inside */
void *phpn_realloc(void *p, size_t n);
void phpn_free(void *p);
void phpn_gc_init(void);
void phpn_gc_add_root(void *p, size_t n);
/* get_included_files(): the main script, then each file an include ran, in order (runtime/phpn.c) */
void phpn_note_include(const char *path);
void phpn_charmask(Value chars, bool set[256], const char *fn); /* "a..z" character lists (runtime/stdlib.c) */
bool phpn_method_visible(const PMethodInfo *m); /* the running code may call it (runtime/phpn.c) */
Value phpn_included_files(const char *main_file);
void phpn_gc_add_const_root(void *p, size_t n); /* literal constants (never hold an object) */
void phpn_gc_add_global(Value *slot);           /* a global variable of the program (in symbol table order) */
size_t phpn_gc_collect_cycles(void);            /* gc_collect_cycles(): the objects and arrays of the garbage cycles */
size_t phpn_gc_collect_cycles_clean(void);      /* the same, called right after PHPN_CLOBBER_SAVED() */
void phpn_gc_collect(void);
void phpn_gc_shutdown(void);
void phpn_gc_register_finalizer(PObj *o);
void phpn_run_dtors(void);
size_t phpn_gc_live(void);
extern size_t phpn_mem_limit;
bool phpn_gc_set_limit(size_t lim);
void phpn_mem_check(size_t extra);
#define PHPN_MEM_CHECK(n) do { if (__builtin_expect(phpn_mem_limit != SIZE_MAX, 0)) phpn_mem_check(n); } while (0)
size_t phpn_gc_peak(void);
void phpn_gc_reset_peak(void);
void phpn_gc_enable(bool on);
bool phpn_gc_enabled(void);
bool phpn_gc_contains(const void *p);
extern size_t phpn_gc_freed_last;
extern volatile int phpn_dtor_pending;
extern void *phpn_gc_stack_bottom_hint;
extern int phpn_line;
/* a source location in an int (phpn_line, frames): 14 bits of file index (16384 files), 18 bits of line (Compiler\CodeGen::loc()) */
#define PHPN_LOC_SHIFT 18
#define PHPN_LOC_FILE(l) ((unsigned)(l) >> PHPN_LOC_SHIFT)
#define PHPN_LOC_LINE(l) ((int)((unsigned)(l) & ((1u << PHPN_LOC_SHIFT) - 1)))
/* at the start of every statement: line number and pending __destruct calls */
/* before a __destruct check from generated code: the callee-saved registers that hold nothing the function still
 * needs are zeroed (the compiler saves the live ones around it), so that a stale copy of a dropped object in one of
 * them does not look like a reference to the conservative scan */
#if defined(__x86_64__) && defined(_WIN32) && defined(PHPN_DTOR_PROGRAM)
/* (Windows x64 also keeps xmm6-xmm15 across calls: a Value copied through one of them is cleared as well, and the
 * compiler saves a live one in the frame, where the scan sees it. Only in a program with destructors: the 160 bytes
 * that every function with a check then saves would make deep recursion use up a generator's stack sooner) */
#define PHPN_CLOBBER_SAVED() __asm__ volatile("xorl %%ebx, %%ebx\n\txorl %%esi, %%esi\n\txorl %%edi, %%edi\n\txorl %%r12d, %%r12d\n\t" \
    "xorl %%r13d, %%r13d\n\txorl %%r14d, %%r14d\n\txorl %%r15d, %%r15d\n\t" \
    "xorps %%xmm6, %%xmm6\n\txorps %%xmm7, %%xmm7\n\txorps %%xmm8, %%xmm8\n\txorps %%xmm9, %%xmm9\n\txorps %%xmm10, %%xmm10\n\t" \
    "xorps %%xmm11, %%xmm11\n\txorps %%xmm12, %%xmm12\n\txorps %%xmm13, %%xmm13\n\txorps %%xmm14, %%xmm14\n\txorps %%xmm15, %%xmm15" \
    ::: "rbx", "rsi", "rdi", "r12", "r13", "r14", "r15", "xmm6", "xmm7", "xmm8", "xmm9", "xmm10", "xmm11", "xmm12", "xmm13", \
    "xmm14", "xmm15", "memory")
#elif defined(__x86_64__) && defined(_WIN32)
#define PHPN_CLOBBER_SAVED() __asm__ volatile("xorl %%ebx, %%ebx\n\txorl %%esi, %%esi\n\txorl %%edi, %%edi\n\txorl %%r12d, %%r12d\n\t" \
    "xorl %%r13d, %%r13d\n\txorl %%r14d, %%r14d\n\txorl %%r15d, %%r15d" ::: "rbx", "rsi", "rdi", "r12", "r13", "r14", "r15", "memory")
#elif defined(__x86_64__)
#define PHPN_CLOBBER_SAVED() __asm__ volatile("xorl %%ebx, %%ebx\n\txorl %%r12d, %%r12d\n\txorl %%r13d, %%r13d\n\t" \
    "xorl %%r14d, %%r14d\n\txorl %%r15d, %%r15d" ::: "rbx", "r12", "r13", "r14", "r15", "memory")
#elif defined(__aarch64__) && defined(PHPN_DTOR_PROGRAM)
#define PHPN_CLOBBER_SAVED() __asm__ volatile("mov x19, xzr\n\tmov x20, xzr\n\tmov x21, xzr\n\tmov x22, xzr\n\tmov x23, xzr\n\t" \
    "mov x24, xzr\n\tmov x25, xzr\n\tmov x26, xzr\n\tmov x27, xzr\n\tmov x28, xzr\n\t" \
    "fmov d8, xzr\n\tfmov d9, xzr\n\tfmov d10, xzr\n\tfmov d11, xzr\n\tfmov d12, xzr\n\tfmov d13, xzr\n\tfmov d14, xzr\n\tfmov d15, xzr" \
    ::: "x19", "x20", "x21", "x22", "x23", "x24", "x25", "x26", "x27", "x28", "v8", "v9", "v10", "v11", "v12", "v13", "v14", "v15", "memory")
#elif defined(__aarch64__)
#define PHPN_CLOBBER_SAVED() __asm__ volatile("mov x19, xzr\n\tmov x20, xzr\n\tmov x21, xzr\n\tmov x22, xzr\n\tmov x23, xzr\n\t" \
    "mov x24, xzr\n\tmov x25, xzr\n\tmov x26, xzr\n\tmov x27, xzr\n\tmov x28, xzr" ::: "x19", "x20", "x21", "x22", "x23", \
    "x24", "x25", "x26", "x27", "x28", "memory")
#else
#define PHPN_CLOBBER_SAVED() ((void)0)
#endif
/* phpn_run_dtors() right after PHPN_CLOBBER_SAVED(): the caller keeps nothing in registers, so a __destruct check
 * need not scan the registers nor the runtime's own frames below the caller */
void phpn_run_dtors_clean(void);
#define PHPN_DTOR_POINT() do { if (__builtin_expect(phpn_dtor_pending, 0)) { PHPN_CLOBBER_SAVED(); phpn_run_dtors_clean(); } } while (0)
/* The same with what the calling function's frame holds that is alive (its variables, $this, the arrays its
 * foreach loops iterate...: words, CodeGen::liveWords()). The frame's other words are stale copies (temporaries of
 * earlier statements: Value arguments passed by reference to a copy and results returned through memory on
 * Windows x64 and WebAssembly, the -O0 temporaries and spill slots of WebAssembly): one that points to an object the
 * check is about (a candidate) or to what the program dropped does not keep it alive (see runtime/gc.c). */
void phpn_run_dtors_live(char *sp, const uintptr_t *live, size_t n);
size_t phpn_gc_collect_cycles_live(char *sp, const uintptr_t *live, size_t n);
#if defined(__EMSCRIPTEN__)
#define PHPN_SP_NOW() ((char *)emscripten_stack_get_current())
#else
#define PHPN_SP_NOW() PHPN_SP()
#endif
void phpn_dtor_end_of_script(void);
void phpn_gc_mark_destructed(void);
#define PHPN_LIVE_CHECK(...) do { if (__builtin_expect(phpn_dtor_pending, 0)) { PHPN_CLOBBER_SAVED(); \
    const uintptr_t phpn_lv_[] = {0, __VA_ARGS__}; phpn_run_dtors_live(PHPN_SP_NOW(), phpn_lv_, sizeof phpn_lv_ / sizeof phpn_lv_[0]); } } while (0)
#define PHPN_STMT_L(l, ...) do { phpn_line = (l); PHPN_LIVE_CHECK(__VA_ARGS__); } while (0)
#define PHPN_GC_CYCLES_L(...) ({ PHPN_CLOBBER_SAVED(); const uintptr_t phpn_lv_[] = {0, __VA_ARGS__}; \
    phpn_gc_collect_cycles_live(PHPN_SP_NOW(), phpn_lv_, sizeof phpn_lv_ / sizeof phpn_lv_[0]); })
#define PHPN_STMT(l) do { phpn_line = (l); if (__builtin_expect(phpn_dtor_pending, 0)) { PHPN_CLOBBER_SAVED(); phpn_run_dtors_clean(); } } while (0)
/* before output (echo, print, var_dump...): destructors due run first, as PHP ran them before the output started */
static inline void phpn_dtor_point(void) { if (__builtin_expect(phpn_dtor_pending, 0)) phpn_run_dtors(); }
void phpn_echo(Value v);
static inline void phpn_echo_v(Value v) { if (__builtin_expect(phpn_dtor_pending, 0)) { PHPN_CLOBBER_SAVED(); phpn_run_dtors_clean(); } phpn_echo(v); }
void phpn_write(const char *s, size_t n);
static inline void phpn_echo_lit(const char *s, size_t n) {
    if (__builtin_expect(phpn_dtor_pending, 0)) { PHPN_CLOBBER_SAVED(); phpn_run_dtors_clean(); }
    phpn_write(s, n);
}

Value phpn_str(const char *s, size_t n);
Value phpn_str_cstr(const char *s);
Value phpn_str_alloc(size_t n, char **out); /* writable string of length n */
void phpn_os_random(void *buf, size_t n); /* OS CSPRNG (throws Exception on failure) */
void phpn_sha512(const unsigned char *m, size_t n, unsigned char out[64], int sha384); /* runtime/sys.c */
static inline const char *phpn_sdata(Value v) { return v.s->data; }

/* ---------- arrays ---------- */
PArr *phpn_arr_new(uint32_t cap);
PArr *phpn_arr_new_hash(uint32_t cap); /* starts in hash mode (for string keys) */
Value phpn_arr(uint32_t cap);
/* a constant array literal, built once (CodeGen: CA[]) and shared by every evaluation: its reference count (and that
 * of the arrays in it) is pinned high, so a write to any copy separates it first */
#define PHPN_RC_PINNED (INT64_MAX / 4)
Value phpn_const_arr(Value *slot, Value v);
/* `[]`: one shared, pinned empty array (as PHP's immutable empty array); a write separates it first */
extern Value phpn_empty_arr_v;
static inline Value phpn_arr_empty(void) { return phpn_empty_arr_v; }
static inline Value phpn_arr_value(PArr *a) { Value v; v.t = T_ARRAY; v.len = 0; v.a = a; return v; }
PArr *phpn_arr_dup(PArr *a);
Value *phpn_arr_lookup(PArr *a, Value key);
Value *phpn_arr_lookup_cstr(PArr *a, const char *s, size_t n); /* the key a string names, without making it */
/* r was built from the elements of `from` as stored (a sort, array_shift() ...): it keeps their references; while
 * `from` stays alive (shared), each reference gains r as a holder */
void phpn_arr_took_refs(PArr *r, PArr *from);
/* iterates the elements as stored (a reference stays T_REF), unlike FOREACH */
#define FOREACH_RAW(A_, E_) for (PEntry *E_ = (A_)->e, *E_##_end = (A_)->e + (A_)->used; E_ < E_##_end; E_++) if (E_->key.t != T_UNDEF)
/* the element (created when missing) becomes a reference: returns its box's value (unserialize()'s R:) */
Value *phpn_arr_elem_box(PArr *a, Value key);
Value *phpn_arr_slot(PArr *a, Value key);
void phpn_arr_set(PArr *a, Value key, Value val);
void phpn_arr_push(PArr *a, Value val);
bool phpn_arr_del(PArr *a, Value key);
Value phpn_key_norm(Value k);

/* literal builders */
void phpn_lit_set(Value *arr, Value key, Value val);
void phpn_lit_push(Value *arr, Value val);
/* Result of an array literal: the temporary's stack slot is cleared (the store survives
 * optimisation) so a stale copy does not keep the array alive for the conservative scan
 * once the array itself is dropped; it matters for prompt __destruct of its elements. */
static inline Value phpn_tmp_take(Value *t) { Value r = *t; t->p = NULL; __asm__ volatile("" : : "r"(t) : "memory"); return r; }
void phpn_lit_set_k(Value *arr, Value key, uint64_t h, Value val);
/* ['a' => v1, 'b' => v2]: an array literal whose keys are distinct constant strings K[k[i]] (hashes KH[k[i]]); the
 * index table, the same for every array of the literal, is made at the first call (idx) and copied. vals are cleared */
typedef struct PShape { uint32_t n, isz; uint32_t *idx; const uint32_t *k; } PShape;
Value phpn_arr_shape(PShape *sh, const Value *K, const uint64_t *KH, Value *vals);
void phpn_lit_spread(Value *arr, Value src);
void phpn_args_spread(Value *arr, Value src);
/* f(...$assoc) where the callee is found at run time: string keys are named arguments, kept in a PHPN_NAMED_BAG
   array after the positional ones; the *_spread calls below bind them by the called method's signature */
void phpn_args_spread_named(Value *arr, Value src);
Value phpn_method_call_spread(Value obj, const char *name, uint32_t len, PMethodCache *cache, PClass *scope, int argc, Value *argv);
Value phpn_static_call_spread(PClass *cls, const char *name, uint32_t len, PClass *scope, Value this_, int argc, Value *argv);
void phpn_ctor_spread(Value obj, PClass *cls, int argc, Value *argv);
Value *phpn_spread_bind(PClass *cls, const char *name, int *argc, Value *argv); /* for a direct call */
Value phpn_call_value_spread(Value callee, int argc, Value *argv);
/* named arguments to a variadic parameter: passed with this marker in the array's len field */
#define PHPN_NAMED_BAG 0x4E414D45u
void phpn_variadic_push(Value *arr, Value v);
Value *phpn_args_buf(Value arr);

/* ---------- references (&) ---------- */
/* A box: the storage of a variable used by reference, or of an array element that is a reference (the element holds
 * T_REF to the box's value). `rc` approximates PHP's refcount of the reference: the variables bound to it plus the
 * array elements that hold it (an element of an array the collector freed is not subtracted). An element reference
 * with rc 1 is copied as a plain value when its array is duplicated, as PHP does. */
#define PHPN_BOX_MAGIC 0x584f42524e504850ULL
/* ty, ty2: typed properties the reference is bound to (its "type sources"): a write through the reference must give a
 * value of their types (PHP keeps every source; phpn the first two) */
typedef struct PBox { uint64_t magic; int64_t rc; Value v; const PPropInfo *ty, *ty2; } PBox;
void phpn_box_add_ty(PBox *b, const PPropInfo *p);
void phpn_box_del_ty(PBox *b, const PPropInfo *p);
Value *phpn_box(void);                            /* new "box" for a reference (one holder) */
/* the box of a variable pointer, or NULL when it points elsewhere (an object property, a static, the C stack) */
static inline PBox *phpn_box_of(Value *p) {
    PBox *b = (PBox *)(void *)((char *)p - offsetof(PBox, v));
    return b->magic == PHPN_BOX_MAGIC ? b : NULL;
}
/* a variable binds to p ($x = &...): returns p */
static inline Value *phpn_ref_hold(Value *p) { PBox *b = phpn_box_of(p); if (b) b->rc++; return p; }
/* the variable whose binding *h recorded is rebound, unset or goes out of scope (also a cleanup function) */
static inline void phpn_ref_release(Value **h) {
    if (*h) { PBox *b = phpn_box_of(*h); if (b) b->rc--; *h = NULL; }
}
/* A property slot or a static property may hold a reference too (T_REF to a box), like an array element: the storage
 * of such a slot is its box's value */
static inline Value *phpn_pslot(Value *s) { return __builtin_expect(s->t == T_REF, 0) ? s->p : s; }
void phpn_slot_undef_rw(Value obj, int slot);
static inline Value *phpn_pslot_rw(Value obj, int slot) {
    Value *s = &obj.o->props[slot];
    if (__builtin_expect(s->t == T_UNDEF, 0)) phpn_slot_undef_rw(obj, slot);
    return phpn_pslot(s);
}
static inline Value phpn_pval(Value v) { return __builtin_expect(v.t == T_REF, 0) ? *v.p : v; }
/* the slot becomes a reference (a box that takes over its value, held by the slot); ty: the slot's typed property */
Value *phpn_slot_ref(Value *slot, const PPropInfo *ty);
/* slot = &src: the slot shares the storage of src (the value is checked against ty first, when given) */
void phpn_slot_bind(Value *slot, Value *src, const PPropInfo *ty, bool strict);
/* the value of a slot when its object is copied (clone, (array)): a reference that only the slot holds is copied as its
 * value, any other stays shared (PHP's rule for references of refcount 1). hold: the copy counts as a holder (clone;
 * not for the arrays of (array) and get_object_vars(), which PHP builds from the property table without one) */
Value phpn_slot_copy(Value v, bool hold);
/* $r = &$obj->p / f($obj->p) by reference: the property becomes a reference; returns its box's value */
Value *phpn_prop_ref(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope);
/* foreach ($obj as &$v): the properties visible from scope, each made a reference (next: its box's value and its name
 * in *key, NULL at the end). A Traversable object is iterated by value (each value in a new box) */
typedef struct { uint32_t pos; bool iter; PIter it; } PObjRefIter;
bool phpn_obj_ref_begin(Value obj, PClass *scope, PObjRefIter *st);
Value *phpn_obj_ref_next(Value obj, PObjRefIter *st, PClass *scope, Value *key);
/* $obj->p = &$x */
Value phpn_prop_bind(Value obj, const char *name, uint32_t len, PClass *scope, Value *src, bool strict);
/* Cls::$s: the slot itself (a reference is not followed), for $x = &Cls::$s and Cls::$s = &$x */
Value *phpn_static_prop_raw(PClass *cls, const char *name, PClass *scope, bool write);
/* a read (or read-modify-write) of a static property: only a typed one without a default value is T_UNDEF, until
 * it is assigned */
__attribute__((noreturn)) void phpn_static_uninit(Value *p);
static inline Value *phpn_static_init_chk(Value *p) { if (__builtin_expect(p->t == T_UNDEF, 0)) phpn_static_uninit(p); return p; }
/* the type of a typed static property (NULL: untyped) */
const PPropInfo *phpn_static_info(PClass *cls, const char *name);
/* a value written through a reference bound to a typed property: checked (and coerced) for that type. op: 0 an
 * assignment, 1 an increment, 2 a decrement (their overflow messages) */
Value phpn_ref_check(PBox *b, Value v, int strict, int op);
/* strict argument of phpn_ref_check: the strict_types of the file running now */
#define PHPN_STRICT_CUR (-1)
static inline Value phpn_rchk(Value *p, Value v, int strict) {
    PBox *b = phpn_box_of(p);
    if (__builtin_expect(b && b->ty, 0)) v = phpn_ref_check(b, v, strict, 0);
    return v;
}
static inline Value phpn_rchk_op(Value *p, Value v, int strict, int op) {
    PBox *b = phpn_box_of(p);
    if (__builtin_expect(b && b->ty, 0)) v = phpn_ref_check(b, v, strict, op);
    return v;
}
/* ++/-- (op 1/2) of the property slot p that changed the type of its value (old): checked against the property's type
 * (an int that overflows to a float: PHP's "past its maximal value" error). info: the property (NULL: a static
 * property, found by its slot) */
Value phpn_prop_incdec_chk(Value *p, Value old, Value v, int strict, int op, const struct PPropInfo *info);
/* a compound assignment ($o->p += v) to the property slot p: the result is checked against the property's type.
 * info: the property (NULL: none known) */
static inline Value phpn_pchk(Value *p, Value v, int strict, const struct PPropInfo *info) {
    PBox *b = phpn_box_of(p);
    if (__builtin_expect(b && b->ty, 0)) return phpn_ref_check(b, v, strict, 0);
    if (info && info->ty) return phpn_prop_check(v, info->ty, strict != 0, info->decl->name, info->name);
    return v;
}
static inline Value phpn_pchk_op(Value *p, Value old, Value v, int strict, int op, const struct PPropInfo *info) {
    PBox *b = phpn_box_of(p);
    if (__builtin_expect(b && b->ty, 0)) return phpn_ref_check(b, v, strict, op);
    if (__builtin_expect(old.t != v.t, 0)) return phpn_prop_incdec_chk(p, old, v, strict, op, info);
    return v;
}
/* $r = &$a[k] / $r = &$a[]: the element becomes a reference (created when missing); returns its box's value */
Value *phpn_dim_ref(Value *base, Value key);
Value *phpn_dim_append_ref(Value *base);
/* $a[k] = &$x / $a[] = &$x (append when has_key is false): the element shares the storage of src */
Value phpn_dim_bind(Value *base, Value key, bool has_key, Value *src);
/* [&$x, 'k' => &$y] */
void phpn_lit_ref(Value *arr, Value key, bool has_key, Value *src);
/* an array whose elements are plain values: a itself, or a copy without references (for code that only reads) */
PArr *phpn_arr_deref_dup(PArr *a);
static inline PArr *phpn_arr_plain(PArr *a) { return __builtin_expect(a->refs, 0) ? phpn_arr_deref_dup(a) : a; }
static inline Value phpn_mkref(Value *p) { Value v; v.t = T_REF; v.len = 0; v.p = p; return v; }
PHPN_INLINE Value phpn_deref(Value v) { return v.t == T_REF ? *v.p : v; }
/* function &f(): its return records the storage it returns (phpn_retref) and phpn_depth inside the function, so that
 * the caller of `$x = &f()` (the depth below) binds to that storage; the value is returned as well */
extern Value *phpn_retref;
extern int phpn_retref_depth;
static inline Value phpn_retref_ret(Value *p, Value v) { phpn_retref = p; phpn_retref_depth = phpn_depth; return v; }
/* a new box that holds v and no variable yet: what a by-reference return of a temporary gives */
Value *phpn_retref_box(Value v);
/* the storage the call that gave v (made at phpn_depth `depth`) returned by reference, or NULL */
Value *phpn_retref_match(Value v, int depth);
/* `$x = &call()`: the storage call() returned by reference, or a new box with the value. notice 1: PHP's "Only
 * variables should be assigned by reference" when it returned a value; 2: "Only variable references should be returned
 * by reference" (return f() in a function that returns by reference); 3: "Attempting to set reference to non referenceable
 * value" ([&$x] = f()); 0: none */
Value *phpn_retref_take(Value v, int notice);
/* reference parameter from argv[i]: the caller's storage if T_REF, otherwise argv itself */
Value *phpn_ref_arg(int argc, Value *argv, int i);
/* a by-reference parameter of a function called by an internal function (array_reduce(), call_user_func_array(), ...):
 * a value instead of a reference warns as in PHP; framed: the callee has pushed its own frame already */
Value *phpn_ref_arg_w(int argc, Value *argv, int i, const char *fn, const char *pname, int framed);
/* phpn_depth when call_user_func_array() calls its callback (-1: none), see phpn_ref_arg_w() */
extern int phpn_cufa_depth;
Value phpn_closure_from_callable(Value callable);
/* variadic by-reference parameter (&...$vars): written back to the caller's variables when the function returns */
typedef struct { Value *arr; int argc; Value *argv; int from; } PhpnVarRefs;
Value *phpn_varvar(Value name, int n, const char *const *names, Value **ptrs, bool write);
/* extract(), compact(), func_get_args(), ...: functions that cannot be called through a callable */
bool phpn_no_dynamic_call(const char *s, size_t n);
/* $obj->$name(): $name itself (a string), or Error "Method name must be a string" */
Value phpn_method_name(Value v);
/* $this in code that has no object: Error "Using $this when not in object context" */
__attribute__((noreturn)) Value *phpn_no_this(void);
/* the variables of a scope, for code that runs in it: a file loaded by a dynamic include, eval() code */
typedef struct PhpnScope { int n; const char *const *names; Value **ptrs; Value self; PClass *cls; } PhpnScope;
/* the eval() interpreter (runtime/mod_interp.c, linked only into programs that use it): hooks the core calls when
 * code, a function or a class constant is not part of the compiled program (NULL without the interpreter) */
extern Value (*phpn_eval_hook)(Value code, PhpnScope *sc);
/* include of a file on disk that was not compiled in; a variable a compiled scope does not declare (extract()) */
extern Value (*phpn_include_file_hook)(Value path, int kind, PhpnScope *sc);
extern Value *(*phpn_dynvar_hook)(PhpnScope *sc, const char *name, size_t len, bool create);
Value *phpn_scope_dynvar(PhpnScope *sc, const char *name, size_t len, bool create);
extern PClosure *(*phpn_func_hook)(const char *name, size_t len);
extern bool (*phpn_class_const_hook)(PClass *cls, const char *name, Value *out);
/* generated for interpreter builds: the parameters of the builtins (defaults encoded as described in
 * CodeGen::interpBuiltinTable()), the main script's variables (for `global`), the index of "eval()'d code" in phpn_files */
typedef struct { const char *name; const PParamInfo *params; const char *const *defaults; int n_params; } PInterpBuiltin;
typedef struct { const char *name; Value *slot; Value **boxed; } PInterpGlobal;
extern const PInterpBuiltin phpn_interp_builtins[];
extern const int phpn_interp_builtins_len;
extern const PInterpGlobal phpn_interp_globals[];
extern const int phpn_interp_globals_len;
extern const int phpn_interp_file;
void phpn_interp_init(void);
typedef Value (*PUnitFn)(PhpnScope *sc);
/* generated: files compiled in for dynamic includes (by real path) and eval() code compiled in at build time */
typedef struct { const char *path; PUnitFn fn; bool *once; } PIncEntry;
typedef struct { const char *code; uint32_t len; PUnitFn fn; const char *skel; uint32_t skel_len; const char *const *classes; int n_classes; } PEvalEntry;
extern const PIncEntry phpn_inc_table[];
extern const int phpn_inc_table_len;
extern const PEvalEntry phpn_eval_table[];
extern const int phpn_eval_table_len;
Value *phpn_scope_var(PhpnScope *sc, const char *name);

Value phpn_scope_this(PhpnScope *sc);
Value phpn_include_dyn(Value path, int kind, const char *from, PhpnScope *sc);
Value phpn_eval_dyn(Value code, PhpnScope *sc);
Value phpn_extract(Value arr, Value flags, Value prefix, PhpnScope *sc);
Value phpn_compact(int argc, Value *argv, PhpnScope *sc);
Value phpn_get_defined_vars(PhpnScope *sc);
Value phpn_const_blob(const char *p, size_t n);
bool phpn_inc_compiled(const char *path, size_t len);
void phpn_class_alias_add(const char *name, size_t len, PClass *cls);
Value phpn_closure_rebind(Value cl, Value newThis, Value newScope, bool hasScope);
Value phpn_closure_this(PClosure *self);
void phpn_varrefs_writeback(PhpnVarRefs *r);
Value phpn_func_get_arg(Value args, Value n);
/* constants looked up by a run-time name: constant(), defined(), define($expr, ...) */
typedef struct { const char *name; Value *slot; } PhpnConstSlot;
extern const PhpnConstSlot phpn_const_slots[];   /* the program's constants (generated) */
extern const int phpn_const_slots_len;
extern Value (*phpn_builtin_const_fn)(const char *name, size_t len);
Value phpn_const_dyn_get(Value name);
Value phpn_const_dyn_get2(Value name, Value fallback);
bool phpn_const_dyn_defined(Value name);
Value phpn_const_dyn_define(Value name, Value v, bool warn);
void phpn_reserved_name_deprecation(const char *s, size_t n, const char *class_type);

/* copy-on-write */
PHPN_INLINE Value phpn_copy(Value v) { if (v.t == T_ARRAY) v.a->rc++; return v; }
/* a by-reference argument a generator keeps (T_REF): the caller's box; storage that is not a box (that may not outlive
 * the call: an argument array, a temporary) is copied into a new box */
static inline Value phpn_gen_refarg(Value *p) {
    PBox *b = phpn_box_of(p);
    if (b) { b->rc++; return (Value){.t = T_REF, .len = 0, .p = p}; }
    Value *nb = phpn_retref_box(phpn_copy(*p));
    phpn_box_of(nb)->rc = 1;
    return (Value){.t = T_REF, .len = 0, .p = nb};
}
/* a function's static variable used by reference: its storage becomes a box (the static holds T_REF to it) */
static inline Value *phpn_static_box(Value *s) {
    if (s->t != T_REF) { Value *b = phpn_box(); *b = *s; *s = phpn_mkref(b); }
    return s->p;
}
static inline void phpn_sep(Value *v) {
    if (v->t == T_ARRAY && v->a->rc > 1) { v->a->rc--; v->a = phpn_arr_dup(v->a); }
}
Value phpn_assign_drop(Value *dst, Value v);
static inline Value phpn_assign(Value *dst, Value v) {
    if (__builtin_expect((uint32_t)(dst->t - T_ARRAY) <= T_OBJECT - T_ARRAY && phpn_eager_live != 0, 0)) return phpn_assign_drop(dst, v);
    if (dst->t == T_ARRAY && dst->a->rc > 1) dst->a->rc--;
    *dst = v;
    return v;
}
/* an assignment to a variable that may be bound to a typed property by reference */
static inline Value phpn_rassign(Value *dst, Value v, bool strict) { return phpn_assign(dst, phpn_rchk(dst, v, strict)); }
/* $obj->name = v and $obj->name += v / ++ with the slot in the site's inline cache (a declared, accessible property
 * without hooks): written in place when nothing else applies — the slot is initialized and not a reference, the
 * property is neither readonly nor has asymmetric visibility, and the value matches its type without coercion.
 * Everything else (lazy objects, __set after unset(), coercion, errors) takes the runtime path. */
static inline Value phpn_prop_assign(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope, Value v) {
    int slot;
    if (cache && obj.t == T_OBJECT && obj.o->lazy == 0 && phpn_pc_get(cache, obj.o->cls, &slot)) {
        Value *s = &obj.o->props[slot];
        const PPropInfo *p = &obj.o->cls->props[slot];
        if (s->t != T_UNDEF && s->t != T_REF && !p->readonly && !p->set_vis && (!p->ty || phpn_type_fast(v, p->ty)))
            return phpn_assign(s, v);
    }
    return phpn_prop_assign_slow(obj, name, len, cache, scope, v);
}
/* $o->p op= v / $o->p++ where __get gives the value (a missing or inaccessible property): phpn_prop_rw() returns
   phpn_rw_magic_slot holding what __get returned, and phpn_rw_end() then passes the new value to __set (or writes it) */
extern Value *phpn_rw_magic_slot;
void phpn_prop_rw_flush(void);
static inline void phpn_rw_end(Value *p) { if (__builtin_expect(p == phpn_rw_magic_slot, 0)) phpn_prop_rw_flush(); }
static inline Value *phpn_prop_rw(Value obj, const char *name, uint32_t len, PPropCache *cache, PClass *scope) {
    int slot;
    if (cache && obj.t == T_OBJECT && obj.o->lazy == 0 && phpn_pc_get(cache, obj.o->cls, &slot)) {
        Value *s = &obj.o->props[slot];
        const PPropInfo *p = &obj.o->cls->props[slot];
        if (s->t != T_UNDEF && !p->readonly && !p->set_vis) {
            phpn_rw_prop = p;
            return phpn_pslot(s);
        }
    }
    return phpn_prop_rw_slow(obj, name, len, cache, scope);
}

/* index access */
Value phpn_dim_get_slow(Value base, Value key);
/* $a[$i] read: inline path for a packed array + int key */
static inline Value phpn_dim_get(Value base, Value key) {
    if (base.t == T_ARRAY && key.t == T_INT && base.a->packed && (uint64_t)key.i < base.a->used) {
        Value v = base.a->e[key.i].val;
        return __builtin_expect(v.t == T_REF, 0) ? *v.p : v;
    }
    return phpn_dim_get_slow(base, key);
}
Value phpn_dim_get_quiet(Value base, Value key);
Value *phpn_dim_w_slow(Value *base, Value key);
Value phpn_dim_assign_slow(Value *base, Value key, Value v, bool append);
Value *phpn_dim_append_w_slow(Value *base);
Value *phpn_dim_rw_slow(Value *base, Value key);
/* the base of $s[k]++ (op 1) or $s[k]->p = v (op 2): an Error when it is a string */
_Noreturn void phpn_stroff_error(int op);
static inline Value *phpn_stroff_chk(Value *base, int op) {
    if (__builtin_expect(base->t == T_STRING, 0)) phpn_stroff_error(op);
    return base;
}
/* $a[$i] = v: inline for a packed array that needs no copy */
static inline Value *phpn_dim_w(Value *base, Value key) {
    if (base->t == T_ARRAY && key.t == T_INT) {
        PArr *a = base->a;
        if (a->packed && a->rc == 1 && (uint64_t)key.i < a->used) {
            Value *v = &a->e[key.i].val;
            return __builtin_expect(v->t == T_REF, 0) ? v->p : v;
        }
    }
    return phpn_dim_w_slow(base, key);
}
/* $a[] = v: append to a packed array, inline if there is room */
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
/* $x[k] = v / $x[] = v (array or ArrayAccess object) */
static inline Value phpn_dim_assign(Value *base, Value key, Value v) {
    if (base->t != T_OBJECT && base->t != T_STRING) { Value *p = phpn_dim_w(base, key); return phpn_assign(p, phpn_rchk(p, v, PHPN_STRICT_CUR)); }
    return phpn_dim_assign_slow(base, key, v, false);
}
static inline Value phpn_dim_append_assign(Value *base, Value v) {
    if (base->t != T_OBJECT && base->t != T_STRING) return phpn_assign(phpn_dim_append_w(base), v);
    return phpn_dim_assign_slow(base, PHPN_NULL, v, true);
}
bool phpn_isset_dim(Value base, Value key);
/* $a[k] = $b / $a[] = $b where $b may be a reference to $a: as PHP, $a is fetched for writing (separated) before $b
 * is read, so $a can get itself */
Value phpn_dim_assign_cv(Value *base, Value key, bool has_key, Value *src);

/* $a['name'] with a constant string key that is not an integer string ("12" would become the key 12): the compiler
 * passes the key's hash (phpn_hash_str, computed once at startup), so a hash array is probed without normalizing
 * and hashing the key again. Everything else (packed arrays, objects, strings, misses) takes the generic path. */
uint64_t phpn_hash_str(const char *s, size_t n);
static inline Value *phpn_arr_lookup_k(PArr *a, Value k, uint64_t h) {
    if (a->packed) return NULL;
    uint32_t p = (uint32_t)h & a->mask;
    for (;;) {
        uint32_t s = a->idx[p];
        if (!s) return NULL;
        PEntry *e = &a->e[s - 1];
        if (e->h == h && e->key.t == T_STRING && e->key.len == k.len && (e->key.s == k.s || memcmp(e->key.s->data, k.s->data, k.len) == 0))
            return __builtin_expect(e->val.t == T_REF, 0) ? e->val.p : &e->val;
        p = (p + 1) & a->mask;
    }
}
/* inline part of a read with a constant key: the probe finds that very key string (keys of array literals and of
 * $a['k'] = ... are the program's string constants) holding a plain value; anything else (an equal key in another
 * string, a deleted entry, a reference, a miss, not an array) is decided out of line */
PHPN_INLINE Value *phpn_arr_probe_k(Value base, Value k, uint64_t h) {
    if (base.t != T_ARRAY || base.a->packed) return NULL;
    PArr *a = base.a;
    for (uint32_t p = (uint32_t)h & a->mask;; p = (p + 1) & a->mask) {
        uint32_t s = a->idx[p];
        if (!s) return NULL;
        PEntry *e = &a->e[s - 1];
        if (e->key.s == k.s) /* (an element that is a reference: its box's value) */
            return e->key.t == T_STRING && e->key.len == k.len ? (__builtin_expect(e->val.t == T_REF, 0) ? e->val.p : &e->val) : NULL;
        if (e->h == h) return NULL;
    }
}
Value phpn_dim_get_k_slow(Value base, Value key, uint64_t h);
Value phpn_dim_get_quiet_k_slow(Value base, Value key, uint64_t h);
bool phpn_isset_dim_k_slow(Value base, Value key, uint64_t h);
PHPN_INLINE Value phpn_dim_get_k(Value base, Value key, uint64_t h) {
    Value *v = phpn_arr_probe_k(base, key, h);
    return v ? *v : phpn_dim_get_k_slow(base, key, h);
}
PHPN_INLINE Value phpn_dim_get_quiet_k(Value base, Value key, uint64_t h) {
    Value *v = phpn_arr_probe_k(base, key, h);
    return v ? *v : phpn_dim_get_quiet_k_slow(base, key, h);
}
PHPN_INLINE bool phpn_isset_dim_k(Value base, Value key, uint64_t h) {
    Value *v = phpn_arr_probe_k(base, key, h);
    return v ? v->t != T_NULL : phpn_isset_dim_k_slow(base, key, h);
}
static inline Value *phpn_dim_w_k(Value *base, Value key, uint64_t h) {
    if (base->t == T_ARRAY && base->a->rc == 1) {
        Value *v = phpn_arr_lookup_k(base->a, key, h);
        if (v) return v;
    }
    return phpn_dim_w_slow(base, key);
}
/* $a[k] += v, $a[k]++ (read and write): a missing key warns before it is added */
static inline Value *phpn_dim_rw(Value *base, Value key) {
    if (base->t == T_ARRAY && key.t == T_INT) {
        PArr *a = base->a;
        if (a->packed && a->rc == 1 && (uint64_t)key.i < a->used) {
            Value *v = &a->e[key.i].val;
            return __builtin_expect(v->t == T_REF, 0) ? v->p : v;
        }
    }
    return phpn_dim_rw_slow(base, key);
}
static inline Value *phpn_dim_rw_k(Value *base, Value key, uint64_t h) {
    if (base->t == T_ARRAY && base->a->rc == 1) {
        Value *v = phpn_arr_lookup_k(base->a, key, h);
        if (v) return v;
    }
    return phpn_dim_rw_slow(base, key);
}
/* $a[k] op= v (the outermost element of a compound assignment): as phpn_dim_rw(), but on an ArrayAccess object
   offsetGet() gives the value in phpn_rw_magic_slot and phpn_rw_end() passes the result to offsetSet() (as PHP) */
Value *phpn_dim_rwop_slow(Value *base, Value key);
static inline Value *phpn_dim_rwop(Value *base, Value key) {
    return __builtin_expect(base->t == T_OBJECT || base->t == T_STRING, 0) ? phpn_dim_rwop_slow(base, key) : phpn_dim_rw(base, key);
}
static inline Value *phpn_dim_rwop_append(Value *base) {
    return __builtin_expect(base->t == T_OBJECT, 0) ? phpn_dim_rwop_slow(base, PHPN_NULL) : phpn_dim_append_w(base);
}
static inline Value *phpn_dim_rwop_k(Value *base, Value key, uint64_t h) {
    return __builtin_expect(base->t == T_OBJECT || base->t == T_STRING, 0) ? phpn_dim_rwop_slow(base, key) : phpn_dim_rw_k(base, key, h);
}
static inline Value phpn_dim_assign_k(Value *base, Value key, uint64_t h, Value v) {
    if (base->t != T_OBJECT && base->t != T_STRING) { Value *p = phpn_dim_w_k(base, key, h); return phpn_assign(p, phpn_rchk(p, v, PHPN_STRICT_CUR)); }
    return phpn_dim_assign_slow(base, key, v, false);
}
void phpn_unset_dim(Value *base, Value key);

/* ---------- conversions ---------- */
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
const char *phpn_value_name(Value v);
size_t phpn_fmt_double(char *buf, double d, int precision);
/* with the value of an ini setting: -1 shortest (see runtime/phpn.c) */
size_t phpn_fmt_double_prec(char *buf, double d, int precision);
extern int phpn_precision, phpn_serialize_precision;
/* exact decimal rounding without snprintf/strtod (runtime/phpn.c); the bool functions return false out of range */
bool phpn_dec_scale_round(double x, int s, uint64_t *out);       /* x * 10^s rounded to an integer, ties to even */
bool phpn_dec_to_double(uint64_t n, int k, double *out);        /* strtod("<n>e<k>") */
bool phpn_dec_digits(double x, int prec, uint64_t *n, int *e10); /* the digits of "%.*e" */
size_t phpn_fmt_fixed(char *buf, size_t cap, double v, int prec); /* snprintf(buf, cap, "%.*f", prec, v) */
size_t phpn_fmt_int(char *buf, int64_t v);

/* ---------- operations ---------- */
Value phpn_add_slow(Value a, Value b);
Value phpn_sub_slow(Value a, Value b);
Value phpn_mul_slow(Value a, Value b);
/* Fast paths: int/int (overflows to float, like PHP), float/float and mixed float/int */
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
void phpn_lossy_int(Value orig, double f);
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

/* ---- for type inference: unboxed int64_t / double operations ---- */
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
/* $x .= b where $x may be a reference bound to a typed property (the result is checked before it is stored) */
static inline Value phpn_rconcat_assign(Value *dst, Value b, bool strict) {
    PBox *bx = phpn_box_of(dst);
    if (__builtin_expect(bx && bx->ty, 0)) return phpn_assign(dst, phpn_ref_check(bx, phpn_concat(*dst, b), strict, 0));
    return phpn_concat_assign(dst, b);
}
Value phpn_concat_assign_n(Value *dst, int n, Value *parts); /* $x .= a . b . c without the temporary a . b . c */
void phpn_str_append(Value *dst, const char *s, size_t n); /* .= with raw bytes, no temporary string */
/* Appending to a string the caller owns exclusively: a builder that started from "" (phpn_str("", 0)) and that no
 * other Value has seen yet. Growing reallocates the buffer in place or frees the old one at once (no garbage left
 * for the GC). Never use it on a string that came from outside the builder (an argument, a variable, a constant). */
void phpn_str_append_own_slow(Value *dst, const char *s, size_t n);
Value phpn_str_own_finish(Value v); /* end of an owned builder: a small result is moved to an exact-size block */
static inline void phpn_str_append_own(Value *dst, const char *s, size_t n) {
    PBuf *b = dst->s;
    size_t need = (size_t)dst->len + n;
    if (__builtin_expect(dst->t == T_STRING && b->cap >= need && b->used == dst->len, 1)) {
        if (n) { memcpy(b->data + dst->len, s, n); b->used = (uint32_t)need; dst->len = (uint32_t)need; }
        return;
    }
    phpn_str_append_own_slow(dst, s, n);
}

int phpn_cmp_slow(Value a, Value b);
static inline int phpn_cmp(Value a, Value b) {
    if (a.t == T_INT && b.t == T_INT) return (a.i > b.i) - (a.i < b.i);
    /* float: PHP's ZEND_THREEWAY_COMPARE — result is 1 with NAN (< <= > >= all false) */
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
bool phpn_strict_eq_slow(Value a, Value b);
static inline bool phpn_strict_eq(Value a, Value b) {
    if (a.t != b.t) return false;
    switch (a.t) {
    case T_NULL: return true;
    case T_BOOL: case T_INT: return a.i == b.i;
    case T_FLOAT: return a.f == b.f;
    default: return phpn_strict_eq_slow(a, b);
    }
}

Value phpn_cast(Value v, int type);
bool phpn_props_for(PObj *o, PArr **out);
Value phpn_props_array(Value v);
/* DateTimeInterface objects compare by instant (runtime/datetime.c); false if a or b is not one */
bool phpn_dt_compare(Value a, Value b, int *res);
/* Objects with their own operators (BcMath\\Number, runtime/mod_bcmath.c): op is "+", "-", "*", "/", "%", "**",
 * "<=>" (*res: int) or "==" (*res: bool); false if the operands are not such objects */
extern bool (*phpn_obj_op_hook)(const char *op, Value a, Value b, Value *res);

/* ---------- callable values ---------- */
Value phpn_closure_new(PCallFn fn, const char *name, int n, Value *caps);
Value phpn_closure_bound(PCallFn fn, Value this_, PClass *scope, PClass *called, int n, Value *caps);
typedef struct { PCallFn fn; PClosure *self; const PMethodInfo *m; Value this_; PClass *called; bool refs; } PCallable;
PCallable phpn_resolve_callable(Value v);
/* a call from the runtime (a builtin calling a callback): the depth it is made at, -1 otherwise. A user function
 * called with too few arguments then has no call site to name ("1 passed and exactly 2 expected"). */
extern int phpn_icall_depth;
static inline Value phpn_invoke(PCallable c, int argc, Value *argv) {
    phpn_icall_depth = phpn_depth;
    Value r = c.m ? c.m->fn(c.this_, c.called, argc, argv) : c.fn(c.self, argc, argv);
    phpn_icall_depth = -1;
    return r;
}
Value phpn_call_value(Value callee, int argc, Value *argv);
void phpn_argc_fail(const char *fname, int argc, int min, int max);
void phpn_bargc_fail(const char *fname, int argc, int min, int max);
static inline void phpn_bargc_check(const char *fname, int argc, int min, int max) {
    if (__builtin_expect(argc < min || (max >= 0 && argc > max), 0)) phpn_bargc_fail(fname, argc, min, max);
}
PHPN_INLINE void phpn_argc_check(const char *fname, int argc, int min, int max) {
    if (__builtin_expect(argc < min || (max >= 0 && argc > max), 0)) phpn_argc_fail(fname, argc, min, max);
}
/* as phpn_argc_check(), and "Too few arguments" is thrown at loc (the function's declaration, as in PHP); fi: the frame
 * of the function, pushed first when the caller has not pushed it yet */
void phpn_argc_fail_at(const PFnInfo *fi, const char *fname, int argc, int min, int max, int loc);
PHPN_INLINE void phpn_argc_check_at(const PFnInfo *fi, const char *fname, int argc, int min, int max, int loc) {
    if (__builtin_expect(argc < min || (max >= 0 && argc > max), 0)) phpn_argc_fail_at(fi, fname, argc, min, max, loc);
}

/* ---------- I/O and errors ---------- */
void phpn_echo(Value v);
void phpn_write(const char *s, size_t n);
/* output buffering, error/exception handlers, shutdown functions (runtime/ob.c) */
extern int phpn_ob_level;
void phpn_ob_write(const char *s, size_t n);
void phpn_ob_end_all(void);
void phpn_ob_discard_all(void); /* every buffer dropped (handlers told), unless a handler is running */
int phpn_error_dispatch(int level, const char *msg, size_t len, int loc); /* 2 handled, 1 hidden, 0 print */
void phpn_error(int level, const char *msg);
const char *phpn_ini_str(const char *name);
bool phpn_mb_ini_set(const char *name, const char *v, size_t len);
bool phpn_uncaught_handler(Value ex);
void phpn_run_shutdown(void);
__attribute__((noreturn)) void phpn_fatal(const char *fmt, ...);
/* a fatal error (level E_ERROR, E_USER_ERROR, ...): printed with its location and, while fatal_error_backtraces is on
 * (phpn_fatal_backtraces), the stack trace as PHP 8.5+ prints it; recorded for error_get_last(). Allocates nothing
 * while printing (it can be called from the allocator at the memory limit). phpn_fatal_oom: the next one is the
 * memory limit error, reported as PHP 8.6 does (output buffers discarded, only the innermost frame in the trace) */
void phpn_print_fatal(int level, const char *msg, size_t len, int loc);
extern bool phpn_fatal_backtraces;
extern bool phpn_fatal_oom;
/* the builtin the program's code is calling (set around the call by the generated code, NULL after it), at call
 * depth phpn_cur_builtin_depth: a fatal error inside it shows it as the innermost frame, as PHP does; its
 * arguments when the trace may show them (zend.exception_ignore_args off at build time) */
extern const char *phpn_cur_builtin;
extern int phpn_cur_builtin_depth;
extern const Value *phpn_cur_builtin_argv;
extern int phpn_cur_builtin_argc;
/* error_get_last() after a fatal error: its level, message, location and (if not null) trace */
void phpn_error_last_set(int level, const char *msg, size_t len, int loc, Value trace);
__attribute__((noreturn)) void phpn_exit(Value v);
/* terminate the process; in library mode (Android) returns to the caller via longjmp */
__attribute__((noreturn)) void phpn_terminate(int code);
extern jmp_buf *phpn_exit_jmp;
extern int phpn_exit_code;
void phpn_warn(const char *fmt, ...);
/* vsnprintf() that writes the whole name of an anonymous class given to %s; phpn_anon_name_len(): that name's length */
int phpn_vfmt(char *buf, size_t cap, const char *fmt, va_list ap);
size_t phpn_anon_name_len(const char *p);
static inline size_t phpn_cname_len(const char *n) { size_t a = phpn_anon_name_len(n); return a ? a : strlen(n); }
Value phpn_undef_var(const char *name); /* reading a variable the scope never assigns */
/* prints an error the way PHP does: "PHP Warning:  msg in f on line n" on stderr (log_errors), or with
 * PHPN_DISPLAY_ERRORS=1 in the environment "\nWarning: msg in f on line n\n" in the output (display_errors=1) */
void phpn_print_error(const char *kind, const char *msg, size_t len, const char *file, long line);
void phpn_print_error_loc(const char *kind, const char *msg, size_t len, int loc);
void phpn_init(int argc, char **argv);
Value phpn_argv_value(void);
__attribute__((noreturn)) void phpn_match_error(Value v);
void phpn_shutdown(void);

/* ---------- debug output ---------- */
void phpn_var_dump(Value v, int level);
void phpn_print_r(Value v, int indent, Value *out);
void phpn_obj_props_each(Value obj, PClass *scope, bool all, void (*cb)(void *ctx, Value key, Value val, int vis, PClass *decl), void *ctx);

/* builtin function prototype */
#define PHPN_BUILTIN(name) Value phpn_b_##name(PClosure *self_, int argc, Value *argv)
#define PHPN_BUILTIN_REF(name) Value phpn_br_##name(Value *ref, int argc, Value *argv)

#endif
