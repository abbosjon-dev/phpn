/* phpn: serialize()/unserialize() (PHP's format), pack()/unpack() */
#define _GNU_SOURCE
#include "phpn.h"

#include <ctype.h>
#include <stdarg.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)
/* the elements of an array (one with references: a copy with plain values; see phpn_arr_plain) */
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

extern Value phpn_b___warn_caller(PClosure *, int, Value *);
static void warnf(const char *fmt, ...) __attribute__((format(printf, 1, 2)));
static void warnf(const char *fmt, ...) {
    char b[512];
    va_list ap;
    va_start(ap, fmt);
    vsnprintf(b, sizeof b, fmt, ap);
    va_end(ap);
    Value a[1] = {phpn_str_cstr(b)};
    phpn_b___warn_caller(NULL, 1, a);
}

/* ===================== serialize ===================== */

/* objs: the objects and the reference boxes already written, with their numbers (for r: and R:) */
typedef struct { Value out; const void **objs; int64_t *ids; size_t n, cap; int64_t counter; } Ser;

static void sput(Ser *s, const char *p, size_t n) { phpn_str_append_own(&s->out, p, n); }
static void sputs(Ser *s, const char *p) { sput(s, p, strlen(p)); }
static void sputf(Ser *s, const char *fmt, ...) __attribute__((format(printf, 2, 3)));
static void sputf(Ser *s, const char *fmt, ...) {
    char b[128];
    va_list ap;
    va_start(ap, fmt);
    int n = vsnprintf(b, sizeof b, fmt, ap);
    va_end(ap);
    sput(s, b, (size_t)n);
}
static void sstr(Ser *s, const char *p, size_t n) {
    sputf(s, "s:%zu:\"", n);
    sput(s, p, n);
    sput(s, "\";", 2);
}

static void ser(Ser *s, Value v);

static void ser_prop_key(Ser *s, const PPropInfo *p) {
    if (p->vis == VIS_PRIVATE) {
        size_t cl = strlen(p->decl->name);
        sputf(s, "s:%zu:\"", cl + p->len + 2);
        sput(s, "\0", 1);
        sput(s, p->decl->name, cl);
        sput(s, "\0", 1);
        sput(s, p->name, p->len);
        sput(s, "\";", 2);
    } else if (p->vis == VIS_PROTECTED) {
        sputf(s, "s:%u:\"", p->len + 3);
        sput(s, "\0*\0", 3);
        sput(s, p->name, p->len);
        sput(s, "\";", 2);
    } else {
        sstr(s, p->name, p->len);
    }
}

static void ser_array_body(Ser *s, PArr *a) {
    sputf(s, "%u:{", a->count);
    for (uint32_t i = 0; i < a->used; i++) { /* the elements as stored: a reference is written once, then as R: */
        PEntry *e = &a->e[i];
        if (e->key.t == T_UNDEF) continue;
        if (e->key.t == T_INT) sputf(s, "i:%lld;", (long long)e->key.i);
        else sstr(s, e->key.s->data, e->key.len);
        ser(s, e->val);
    }
    sput(s, "}", 1);
}

static void ser_object(Ser *s, Value v) {
    PObj *o = v.o;
    PClass *c = o->cls;
    size_t cl = strlen(c->name);
    if (c->flags & CLS_ENUM) {
        Value name = o->props[0];
        sputf(s, "E:%zu:\"%s:%.*s\";", cl + 1 + name.len, c->name, (int)name.len, name.s->data);
        return;
    }
    const PMethodInfo *m = phpn_find_method(c, "__serialize", 11);
    if (m) {
        Value arr = m->fn(v, c, 0, NULL);
        if (arr.t != T_ARRAY) phpn_throwf(&cls_TypeError, "%s::__serialize() must return an array", c->name);
        sputf(s, "O:%zu:\"%s\":", cl, c->name);
        ser_array_body(s, arr.a);
        return;
    }
    static PClass *serializable;
    if (!serializable) serializable = phpn_class_find("Serializable", 12);
    if (serializable && phpn_instanceof_cls(c, serializable) && (m = phpn_find_method(c, "serialize", 9))) {
        /* the Serializable interface: C:<len>:"<class>":<len>:{<data>} */
        Value data = m->fn(v, c, 0, NULL);
        if (data.t == T_NULL) { sputs(s, "N;"); return; }
        if (data.t != T_STRING) phpn_throwf(&cls_Exception, "%s::serialize() must return a string or NULL", c->name);
        sputf(s, "C:%zu:\"%s\":%u:{", cl, c->name, data.len);
        sput(s, data.s->data, data.len);
        sput(s, "}", 1);
        return;
    }
    m = phpn_find_method(c, "__sleep", 7);
    Value names = m ? m->fn(v, c, 0, NULL) : PHPN_NULL;
    if (o->lazy) { /* a lazy object is initialized, unless ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE */
        PLazy *l = (o->lazy & OBJ_LAZY_INIT) ? NULL : phpn_lazy_info(o);
        o = l && (l->options & 8) ? o : phpn_lazy_init(o);
    }
    if (m) {
        if (names.t != T_ARRAY) {
            warnf("serialize(): __sleep should return an array only containing the names of instance-variables to serialize");
            sputs(s, "N;");
            return;
        }
        /* the names that are written: a declared property that is set, or a dynamic one; an uninitialized typed
         * property is left out silently, anything else with a warning (PHP 8) */
        uint32_t n_names = names.a->count, k = 0;
        int *slots = phpn_alloc_atomic(sizeof(int) * (n_names ? n_names : 1));
        uint32_t cnt = 0;
        FOREACH(names.a, e) {
            Value n = S(e->val);
            int found = -1;
            for (int i = 0; i < c->n_props; i++) {
                const PPropInfo *p = &c->props[i];
                if (p->len == n.len && memcmp(p->name, n.s->data, n.len) == 0 && (p->vis != VIS_PRIVATE || p->decl == c || found < 0)) found = i;
            }
            int st = -3; /* -3 skip, -2 dynamic, >= 0 slot */
            if (found >= 0 && o->props[found].t != T_UNDEF) st = found;
            else if (o->dyn && phpn_arr_lookup(o->dyn, n)) st = -2;
            else if (!(found >= 0 && c->props[found].type))
                warnf("serialize(): \"%.*s\" returned as member variable from __sleep() but does not exist", (int)n.len, n.s->data);
            slots[k++] = st;
            if (st != -3) cnt++;
        }
        sputf(s, "O:%zu:\"%s\":%u:{", cl, c->name, cnt);
        k = 0;
        FOREACH(names.a, e) {
            Value n = S(e->val);
            int st = slots[k++];
            if (st >= 0) {
                ser_prop_key(s, &c->props[st]);
                ser(s, o->props[st]);
            } else if (st == -2) {
                sstr(s, n.s->data, n.len);
                ser(s, *phpn_arr_lookup(o->dyn, n));
            }
        }
        sput(s, "}", 1);
        return;
    }
    uint32_t cnt = 0;
    for (int i = 0; i < c->n_props; i++) if (o->props[i].t != T_UNDEF) cnt++;
    if (o->dyn) cnt += o->dyn->count;
    sputf(s, "O:%zu:\"%s\":%u:{", cl, c->name, cnt);
    for (int i = 0; i < c->n_props; i++) {
        if (o->props[i].t == T_UNDEF) continue;
        ser_prop_key(s, &c->props[i]);
        ser(s, o->props[i]);
    }
    if (o->dyn) for (uint32_t i = 0; i < o->dyn->used; i++) {
        PEntry *e = &o->dyn->e[i];
        if (e->key.t == T_UNDEF) continue;
        if (e->key.t == T_INT) sputf(s, "i:%lld;", (long long)e->key.i);
        else sstr(s, e->key.s->data, e->key.len);
        ser(s, e->val);
    }
    sput(s, "}", 1);
}

static void ser_remember(Ser *s, const void *p) {
    if (s->n == s->cap) {
        s->cap = s->cap ? s->cap * 2 : 16;
        s->objs = phpn_realloc(s->objs, s->cap * sizeof(void *));
        s->ids = phpn_realloc(s->ids, s->cap * sizeof(int64_t));
    }
    s->objs[s->n] = p;
    s->ids[s->n++] = s->counter;
}

static void ser(Ser *s, Value v) {
    char b[64];
    s->counter++;
    bool is_ref = v.t == T_REF;
    if (is_ref) {
        /* a reference: written once, then R:n (like PHP's var_hash; a reference to an object counts as the object) */
        Value *p = v.p;
        v = *p;
        if (v.t != T_OBJECT) {
            for (size_t i = 0; i < s->n; i++) {
                if (s->objs[i] == p) { s->counter--; sputf(s, "R:%lld;", (long long)s->ids[i]); return; }
            }
            ser_remember(s, p);
        }
    }
    switch (v.t) {
    case T_NULL: case T_UNDEF: sputs(s, "N;"); return;
    case T_BOOL: sputs(s, v.i ? "b:1;" : "b:0;"); return;
    case T_INT: sputf(s, "i:%lld;", (long long)v.i); return;
    case T_FLOAT: {
        size_t n = phpn_fmt_double_prec(b, v.f, phpn_serialize_precision);
        sput(s, "d:", 2);
        sput(s, b, n);
        sput(s, ";", 1);
        return;
    }
    case T_STRING: sstr(s, v.s->data, v.len); return;
    case T_ARRAY: sput(s, "a:", 2); ser_array_body(s, v.a); return;
    case T_OBJECT: {
        for (size_t i = 0; i < s->n; i++) {
            if (s->objs[i] == v.o) {
                if (is_ref) s->counter--;
                sputf(s, is_ref ? "R:%lld;" : "r:%lld;", (long long)s->ids[i]);
                return;
            }
        }
        ser_remember(s, v.o);
        ser_object(s, v);
        return;
    }
    case T_CLOSURE: phpn_throwf(&cls_Exception, "Serialization of 'Closure' is not allowed");
    default: sputs(s, "i:0;");
    }
}

PHPN_BUILTIN(serialize) {
    (void)self_; (void)argc;
    Ser s = {phpn_str("", 0), NULL, NULL, 0, 0, 0};
    ser(&s, ARG(0));
    return phpn_str_own_finish(s.out);
}

/* ===================== unserialize ===================== */

typedef struct {
    const char *p, *start, *end;
    Value *vals; size_t n, cap; /* values by number, for r:/R: */
    /* per value number: the box that R: made of it, and where the value was stored (R: makes that slot a reference) */
    Value **boxes;
    struct ULoc { PArr *a; PObj *o; Value key; int slot; } *locs;
    Value allowed; /* T_BOOL or T_ARRAY of lowercase names */
    int depth, max_depth;
    Value *wakeups; size_t nw, capw;
} Uns;

static bool class_allowed(Uns *u, const char *name, size_t len) {
    if (u->allowed.t == T_BOOL) return u->allowed.i != 0;
    FOREACH(u->allowed.a, e) {
        Value n = S(e->val);
        if (n.len == len && strncasecmp(n.s->data, name, len) == 0) return true;
    }
    return false;
}

static void push_val(Uns *u, Value v) {
    if (u->n == u->cap) {
        u->cap = u->cap ? u->cap * 2 : 32;
        u->vals = phpn_realloc(u->vals, u->cap * sizeof(Value));
        u->boxes = phpn_realloc(u->boxes, u->cap * sizeof(Value *));
        u->locs = phpn_realloc(u->locs, u->cap * sizeof(struct ULoc));
    }
    u->boxes[u->n] = NULL;
    u->locs[u->n] = (struct ULoc){NULL, NULL, PHPN_NULL, -1};
    u->vals[u->n++] = v;
}

/* Token matching as PHP's re2c scanner does it (ext/standard/var_unserializer.re): a token either matches as a whole or
 * not at all, and on a failure the parser is left where PHP reports the error ("Error at offset N"). */
static const char *m_uiv(const char *q, const char *end) {
    const char *b = q;
    while (q < end && isdigit((unsigned char)*q)) q++;
    return q > b ? q : NULL;
}
static const char *m_iv(const char *q, const char *end) {
    if (q < end && (*q == '+' || *q == '-')) q++;
    return m_uiv(q, end);
}
static const char *m_nv(const char *q, const char *end) { /* [+-]? ([0-9]* "." [0-9]+ | [0-9]+ "." [0-9]*) */
    if (q < end && (*q == '+' || *q == '-')) q++;
    const char *d = q;
    while (q < end && isdigit((unsigned char)*q)) q++;
    bool lead = q > d;
    if (q >= end || *q != '.') return NULL;
    q++;
    const char *f = q;
    while (q < end && isdigit((unsigned char)*q)) q++;
    return lead || q > f ? q : NULL;
}
static int64_t parse_iv_at(const char *q, const char *end) {
    bool neg = false;
    if (q < end && (*q == '-' || *q == '+')) { neg = *q == '-'; q++; }
    uint64_t v = 0;
    while (q < end && isdigit((unsigned char)*q)) v = v * 10 + (uint64_t)(*q++ - '0');
    return neg ? -(int64_t)v : (int64_t)v;
}
/* "X:" uiv <c1> [<c2>] at u->p: the end of the token or NULL */
static const char *m_head(Uns *u, char c1, char c2) {
    const char *q = m_uiv(u->p + 2, u->end);
    if (!q || q >= u->end || *q != c1) return NULL;
    q++;
    if (c2) { if (q >= u->end || *q != c2) return NULL; q++; }
    return q;
}
static bool expect(Uns *u, char c) {
    if (u->p < u->end && *u->p == c) { u->p++; return true; }
    return false;
}

static bool uns(Uns *u, Value *out, bool key);

/* the body of s:N:"..."; after the head (cur): PHP's positions on a failure */
static bool rd_str_body(Uns *u, const char *start, const char *cur, int64_t n, Value *out) {
    if (u->end - cur < n) { u->p = start + 2; return false; }
    const char *q = cur + n;
    if (q >= u->end || *q != '"') { u->p = q; return false; }
    if (q + 1 >= u->end || q[1] != ';') { u->p = q + 1; return false; }
    *out = phpn_str(cur, (size_t)n);
    u->p = q + 2;
    return true;
}

static bool uns_array_into(Uns *u, int64_t n, Value *arr, Value obj, PClass *cls) {
    for (int64_t i = 0; i < n; i++) {
        Value k, v;
        if (!uns(u, &k, true)) return false;
        if (k.t != T_INT && k.t != T_STRING) return false;
        size_t id = u->n;
        if (!uns(u, &v, false)) return false;
        if (i + 1 < n && u->p[-1] != ';' && u->p[-1] != '}') { u->p--; return false; }
        bool fresh = u->n > id; /* a new value (not R:): it is stored here */
        if (fresh && u->boxes[id]) { /* R: made it a reference while it was being read (a recursive array) */
            *u->boxes[id] = v;
            v = phpn_mkref(phpn_ref_hold(u->boxes[id]));
        }
        if (arr) {
            k = phpn_key_norm(k);
            phpn_arr_set(arr->a, k, v);
            if (v.t == T_REF) arr->a->refs = true;
            else if (fresh) u->locs[id] = (struct ULoc){arr->a, NULL, k, -1};
            continue;
        }
        /* object property: "\0Class\0name" (private), "\0*\0name" (protected), "name" */
        Value ks = S(k);
        const char *name = ks.s->data;
        size_t len = ks.len;
        PClass *scope = cls;
        if (len > 0 && name[0] == 0) {
            const char *z = memchr(name + 1, 0, len - 1);
            if (z) {
                if (!(z - name == 2 && name[1] == '*')) {
                    PClass *pc = phpn_class_lookup(name + 1, (size_t)(z - name - 1), false);
                    if (pc) scope = pc;
                }
                len -= (size_t)(z + 1 - name);
                name = z + 1;
            }
        }
        phpn_silence++;
        int slot = -1;
        for (int s = 0; s < cls->n_props; s++) {
            const PPropInfo *pp = &cls->props[s];
            if (pp->len == len && memcmp(pp->name, name, len) == 0 && (pp->vis != VIS_PRIVATE || pp->decl == scope)) { slot = s; break; }
        }
        if (slot < 0) for (int s = 0; s < cls->n_props; s++) {
            const PPropInfo *pp = &cls->props[s];
            if (pp->len == len && memcmp(pp->name, name, len) == 0) { slot = s; break; }
        }
        if (slot >= 0) {
            obj.o->props[slot] = v;
            if (v.t == T_REF) { PBox *b = phpn_box_of(v.p); if (b) phpn_box_add_ty(b, &cls->props[slot]); }
            else if (fresh) u->locs[id] = (struct ULoc){NULL, obj.o, PHPN_NULL, slot};
        } else {
            if (!obj.o->dyn) obj.o->dyn = phpn_arr_new(8);
            Value dk = phpn_key_norm(phpn_str(name, len));
            phpn_arr_set(obj.o->dyn, dk, v);
            if (v.t == T_REF) obj.o->dyn->refs = true;
            else if (fresh) u->locs[id] = (struct ULoc){obj.o->dyn, NULL, dk, -1};
        }
        phpn_silence--;
    }
    return true;
}

static PClass *incomplete_class(void) { return phpn_class_find("__PHP_Incomplete_Class", 22); }

/* one value at u->p; key: an array key or property name (only i: and s: are accepted, as PHP does without var_hash) */
static bool uns(Uns *u, Value *out, bool key) {
    const char *st = u->p, *end = u->end, *q;
    if (st >= end) return false;
    char t = *st;
    if (t == '}') { warnf("unserialize(): Unexpected end of serialized data"); return false; }
    if (st + 1 >= end) return false;
    if (t == 'N') {
        if (st[1] != ';') return false;
        u->p = st + 2;
        *out = PHPN_NULL;
        if (!key) push_val(u, *out);
        return true;
    }
    if (st[1] != ':') return false;
    switch (t) {
    case 'b':
        if (end - st < 4 || (st[2] != '0' && st[2] != '1') || st[3] != ';') return false;
        u->p = st + 4;
        *out = phpn_bool(st[2] == '1');
        if (!key) push_val(u, *out);
        return true;
    case 'i':
        q = m_iv(st + 2, end);
        if (!q || q >= end || *q != ';') return false;
        u->p = q + 1;
        *out = phpn_int(parse_iv_at(st + 2, end));
        if (!key) push_val(u, *out);
        return true;
    case 'd': {
        const char *b = st + 2;
        double d;
        if (end - b >= 4 && memcmp(b, "NAN;", 4) == 0) { d = NAN; q = b + 3; }
        else if (end - b >= 4 && memcmp(b, "INF;", 4) == 0) { d = INFINITY; q = b + 3; }
        else if (end - b >= 5 && memcmp(b, "-INF;", 5) == 0) { d = -INFINITY; q = b + 4; }
        else {
            const char *a = m_iv(b, end), *n = m_nv(b, end);
            q = n && (!a || n > a) ? n : a; /* the longest match */
            if (q && q < end && (*q == 'e' || *q == 'E')) { const char *x = m_iv(q + 1, end); if (x) q = x; }
            if (!q || q >= end || *q != ';') return false;
            char buf[128];
            size_t len = (size_t)(q - b);
            if (len >= sizeof buf) len = sizeof buf - 1;
            memcpy(buf, b, len);
            buf[len] = 0;
            d = strtod(buf, NULL);
        }
        if (q >= end || *q != ';') return false;
        u->p = q + 1;
        *out = phpn_float(d);
        if (!key) push_val(u, *out);
        return true;
    }
    case 's': case 'S': {
        if (!(q = m_head(u, ':', '"'))) return false;
        int64_t n = parse_iv_at(st + 2, end);
        if (t == 's') {
            if (!rd_str_body(u, st, q, n, out)) return false;
        } else {
            /* the old 'S' format: \hh escapes */
            if (end - q < n) { u->p = st + 2; return false; }
            char *buf = phpn_alloc_atomic((size_t)n + 1);
            const char *c = q;
            for (int64_t i = 0; i < n; i++) {
                if (c >= end) { u->p = c; return false; }
                if (*c == '\\') {
                    if (end - c < 3 || !isxdigit((unsigned char)c[1]) || !isxdigit((unsigned char)c[2])) { u->p = c; return false; }
                    char hx[3] = {c[1], c[2], 0};
                    buf[i] = (char)strtol(hx, NULL, 16);
                    c += 3;
                } else buf[i] = *c++;
            }
            if (c >= end || *c != '"') { u->p = c; return false; }
            if (c + 1 >= end || c[1] != ';') { u->p = c + 1; return false; }
            u->p = c + 2;
            *out = phpn_str(buf, (size_t)n);
            phpn_error(8192, "unserialize(): Unserializing the 'S' format is deprecated");
        }
        if (!key) push_val(u, *out);
        return true;
    }
    }
    if (key) {
        /* (PHP matches the token first and leaves the position after it) */
        if ((t == 'r' || t == 'R') && (q = m_uiv(st + 2, end)) && q < end && *q == ';') u->p = q + 1;
        else if (t == 'a' && (q = m_head(u, ':', '{'))) u->p = q;
        return false;
    }
    switch (t) {
    case 'a': {
        if (!(q = m_head(u, ':', '{'))) return false;
        u->p = q;
        int64_t n = parse_iv_at(st + 2, end);
        if (n < 0 || n > (end - q) / 2) return false;
        Value arr = phpn_arr((uint32_t)(n < 1024 ? n : 1024));
        size_t idx = u->n;
        push_val(u, arr);
        bool ok = true;
        if (n > 0) {
            if (u->max_depth > 0 && u->depth >= u->max_depth) {
                warnf("unserialize(): Maximum depth of %d exceeded. The depth limit can be changed using the max_depth unserialize() option or the unserialize_max_depth ini setting", u->max_depth);
                return false;
            }
            u->depth++;
            ok = uns_array_into(u, n, &arr, PHPN_NULL, NULL);
            u->depth--;
        }
        ok = ok && expect(u, '}');
        u->vals[idx] = arr;
        *out = arr;
        return ok;
    }
    case 'r': case 'R': {
        if (!(q = m_uiv(st + 2, end)) || q >= end || *q != ';') return false;
        u->p = q + 1;
        int64_t i = parse_iv_at(st + 2, end);
        if (i < 1 || (size_t)i > u->n) return false;
        *out = u->vals[i - 1];
        if (t == 'r') {
            if (out->t != T_OBJECT) return false;
            push_val(u, *out);
            return true;
        }
        /* R:n: a reference to value n — the slot that holds it becomes a reference, shared with this one */
        size_t j = (size_t)(i - 1);
        if (!u->boxes[j]) {
            struct ULoc *l = &u->locs[j];
            if (l->o) u->boxes[j] = phpn_slot_ref(&l->o->props[l->slot], &l->o->cls->props[l->slot]);
            else if (l->a) u->boxes[j] = phpn_arr_elem_box(l->a, l->key);
            else { /* not stored yet (being read, or the top-level value): its slot takes the box when it is stored */
                u->boxes[j] = phpn_box();
                *u->boxes[j] = *out;
                phpn_box_of(u->boxes[j])->rc = 0;
            }
        }
        *out = phpn_mkref(phpn_ref_hold(u->boxes[j]));
        return true;
    }
    case 'E': {
        if (!(q = m_head(u, ':', '"'))) return false;
        int64_t n = parse_iv_at(st + 2, end);
        if (end - q < n || n == 0) { u->p = st + 2; return false; }
        const char *z = q + n;
        if (z >= end || *z != '"') { u->p = z; return false; }
        if (z + 1 >= end || z[1] != ';') { u->p = z + 1; return false; }
        const char *c = memchr(q, ':', (size_t)n);
        if (!c) { warnf("unserialize(): Invalid enum name '%.*s' (missing colon)", (int)n, q); return false; }
        PClass *cls = phpn_class_lookup(q, (size_t)(c - q), false);
        if (!cls) { warnf("unserialize(): Class '%.*s' not found", (int)(c - q), q); return false; }
        if (!(cls->flags & CLS_ENUM)) { warnf("unserialize(): Class '%.*s' is not an enum", (int)(c - q), q); return false; }
        u->p = z + 2;
        char name[256];
        snprintf(name, sizeof name, "%.*s", (int)(z - c - 1), c + 1);
        *out = phpn_class_const(cls, name);
        push_val(u, *out);
        return true;
    }
    case 'O': case 'C': {
        if (!(q = m_head(u, ':', '"'))) return false;
        int64_t len = parse_iv_at(st + 2, end);
        if (end - q < len || len == 0) { u->p = st + 2; return false; }
        const char *z = q + len;
        if (z >= end || *z != '"') { u->p = z; return false; }
        if (z + 1 >= end || z[1] != ':') { u->p = z + 1; return false; }
        if (q[0] == 0 || q[0] == '\\') return false;
        Value name = phpn_str(q, (size_t)len);
        u->p = z;
        PClass *cls = class_allowed(u, name.s->data, name.len) ? phpn_class_lookup(name.s->data, name.len, false) : NULL;
        bool incomplete = cls == NULL || (cls->flags & (CLS_ABSTRACT | CLS_INTERFACE | CLS_ENUM | CLS_TRAIT));
        if (incomplete) cls = incomplete_class();
        if (!cls) cls = &cls_stdClass;
        /* elements (or the data length of C:) after `":` */
        const char *d = z + 2, *de = m_iv(d, end);
        int64_t n = de ? parse_iv_at(d, end) : 0;
        u->p = de ? de : d;
        if (t == 'C') {
            if (end - u->p < 2 || u->p[0] != ':') return false;
            if (u->p[1] != '{') { u->p++; return false; }
            u->p += 2;
            if (n < 0 || end - u->p <= n) {
                warnf("Insufficient data for unserializing - %lld required, %lld present", (long long)n, (long long)(end - u->p));
                return false;
            }
            if (u->p[n] != '}') { u->p += n; return false; }
            Value data = phpn_str(u->p, (size_t)n);
            u->p += n + 1;
            Value obj = phpn_new(cls);
            push_val(u, obj);
            const PMethodInfo *m = incomplete ? NULL : phpn_find_method(cls, "unserialize", 11);
            if (m) m->fn(obj, cls, 1, &data);
            *out = obj;
            return true;
        }
        if (z >= end - 2) { warnf("Bad unserialize data"); return false; }
        if (n < 0 || n > (end - z) / 2) return false;
        if (u->p >= end || *u->p != ':') return false;
        if (u->p + 1 >= end || u->p[1] != '{') { u->p++; return false; }
        u->p += 2;
        Value obj = phpn_new(cls);
        size_t idx = u->n;
        push_val(u, obj);
        if (incomplete) {
            phpn_silence++;
            phpn_prop_assign(obj, "__PHP_Incomplete_Class_Name", 27, NULL, NULL, name);
            phpn_silence--;
        }
        u->depth++;
        const PMethodInfo *um = incomplete ? NULL : phpn_find_method(cls, "__unserialize", 13);
        bool ok;
        if (um) {
            Value arr = phpn_arr((uint32_t)(n < 64 ? n : 64));
            ok = uns_array_into(u, n, &arr, PHPN_NULL, NULL) && expect(u, '}');
            if (ok) um->fn(obj, cls, 1, &arr);
        } else {
            ok = uns_array_into(u, n, NULL, obj, cls) && expect(u, '}');
            if (ok && !incomplete && phpn_find_method(cls, "__wakeup", 8)) {
                if (u->nw == u->capw) {
                    u->capw = u->capw ? u->capw * 2 : 8;
                    u->wakeups = phpn_realloc(u->wakeups, u->capw * sizeof(Value));
                }
                u->wakeups[u->nw++] = obj;
            }
        }
        u->depth--;
        u->vals[idx] = obj;
        *out = obj;
        return ok;
    }
    }
    return false;
}

PHPN_BUILTIN(unserialize) {
    (void)self_;
    Value s = S(ARG(0));
    Uns u = {s.s->data, s.s->data, s.s->data + s.len, NULL, 0, 0, NULL, NULL, phpn_bool(true), 0, 0, NULL, 0, 0};
    if (HAS(1) && ARG(1).t == T_ARRAY) {
        Value *a = phpn_arr_lookup(ARG(1).a, phpn_str_cstr("allowed_classes"));
        if (a) {
            if (a->t == T_ARRAY) u.allowed = *a;
            else if (a->t == T_BOOL) u.allowed = *a;
            else phpn_throwf(&cls_TypeError, "unserialize(): Option \"allowed_classes\" must be an array or of type bool, %s given", phpn_value_name(*a));
        }
        Value *md = phpn_arr_lookup(ARG(1).a, phpn_str_cstr("max_depth"));
        if (md) u.max_depth = (int)phpn_to_int(*md);
    }
    if (u.max_depth == 0) u.max_depth = 4096;
    if (s.len == 0) return FALSE_V;
    Value out;
    if (!uns(&u, &out, false)) {
        char msg[96];
        snprintf(msg, sizeof msg, "unserialize(): Error at offset %lld of %u bytes", (long long)(u.p - u.start), s.len);
        phpn_error(2, msg); /* a Warning since PHP 8.3 */
        return FALSE_V;
    }
    if (u.p != u.end) {
        /* PHP 8.3: the value is kept, the rest of the string reported */
        char msg[96];
        snprintf(msg, sizeof msg, "unserialize(): Extra data starting at offset %lld of %u bytes", (long long)(u.p - u.start), s.len);
        phpn_error(2, msg);
    }
    for (size_t i = 0; i < u.nw; i++) {
        const PMethodInfo *m = phpn_find_method(u.wakeups[i].o->cls, "__wakeup", 8);
        if (m) m->fn(u.wakeups[i], u.wakeups[i].o->cls, 0, NULL);
    }
    return out;
}

/* a large constant array literal, compiled as its serialized form (scalars and arrays only) */
Value phpn_const_blob(const char *p, size_t n) {
    Uns u = {p, p, p + n, NULL, 0, 0, NULL, NULL, phpn_bool(false), 0, 4096, NULL, 0, 0};
    Value out;
    if (!uns(&u, &out, false) || u.p != u.end) phpn_throwf(&cls_Error, "phpn: invalid constant array");
    return out;
}

/* ===================== pack / unpack ===================== */

static void put_uint(Value *out, uint64_t v, int size, bool big) {
    char b[8];
    for (int i = 0; i < size; i++) b[big ? size - 1 - i : i] = (char)(v >> (8 * i));
    phpn_str_append_own(out, b, (size_t)size);
}

static int code_size(char c) {
    switch (c) {
    case 'c': case 'C': return 1;
    case 's': case 'S': case 'n': case 'v': return 2;
    case 'i': case 'I': case 'l': case 'L': case 'N': case 'V': case 'f': case 'g': case 'G': return 4;
    case 'q': case 'Q': case 'J': case 'P': case 'd': case 'e': case 'E': return 8;
    }
    return 0;
}

/* PHP 8.6: an endianness modifier after the format code, "s<" / "L>" (little / big endian): 0 none, 1 little, 2 big.
 * Integer codes without inherent order (s S l L q Q) and the machine-order floats (f d) take one. */
static int pack_endian(const char **pf, const char *fe, char code) {
    if (*pf >= fe || (**pf != '<' && **pf != '>')) return 0;
    char m = *(*pf)++;
    if (strchr("sSlLqQfd", code)) return m == '<' ? 1 : 2;
    if (strchr("nNvVJPgGeE", code))
        phpn_throwf(&cls_ValueError, "Endianness modifier '%c' cannot be applied to format code '%c' which already has inherent endianness", m, code);
    if (strchr("xX@aAZhHcCiI", code)) phpn_throwf(&cls_ValueError, "Endianness modifier is not supported for format code '%c'", code);
    return 0; /* an unknown code: its own error follows */
}

PHPN_BUILTIN(pack) {
    (void)self_;
    Value fmt = S(ARG(0));
    const char *f = fmt.s->data, *fe = f + fmt.len;
    int ai = 1;
    Value out = phpn_str("", 0);
    while (f < fe) {
        char c = *f++;
        int endian = pack_endian(&f, fe, c);
        int64_t count = 1;
        bool star = false;
        if (f < fe && *f == '*') { star = true; f++; }
        else if (f < fe && isdigit((unsigned char)*f)) { count = 0; while (f < fe && isdigit((unsigned char)*f)) count = count * 10 + (*f++ - '0'); }
        switch (c) {
        case 'a': case 'A': case 'Z': case 'h': case 'H': {
            if (ai >= argc) phpn_throwf(&cls_ValueError, "Type %c: not enough arguments", c);
            Value s = S(ARG(ai));
            ai++;
            if (c == 'h' || c == 'H') {
                int64_t nib = star ? (int64_t)s.len : count;
                if (nib > (int64_t)s.len) { warnf("pack(): Type %c: not enough characters in string", c); nib = s.len; }
                for (int64_t i = 0; i < nib; i += 2) {
                    int hi = 0, lo = 0;
                    for (int k = 0; k < 2; k++) {
                        if (i + k >= nib) break;
                        char ch = s.s->data[i + k];
                        int v = isdigit((unsigned char)ch) ? ch - '0' : (tolower((unsigned char)ch) >= 'a' && tolower((unsigned char)ch) <= 'f') ? tolower((unsigned char)ch) - 'a' + 10 : -1;
                        if (v < 0) { warnf("pack(): Type %c: illegal hex digit %c", c, ch); v = 0; }
                        if (k == 0) hi = v; else lo = v;
                    }
                    char byte = c == 'H' ? (char)(hi << 4 | lo) : (char)(lo << 4 | hi);
                    phpn_str_append_own(&out, &byte, 1);
                }
                break;
            }
            int64_t n = star ? (int64_t)s.len + (c == 'Z') : count;
            for (int64_t i = 0; i < n; i++) {
                char ch;
                if (c == 'Z' && i == n - 1) ch = 0;
                else ch = i < (int64_t)s.len ? s.s->data[i] : (c == 'A' ? ' ' : 0);
                phpn_str_append_own(&out, &ch, 1);
            }
            break;
        }
        case 'x':
            for (int64_t i = 0; i < (star ? 0 : count); i++) phpn_str_append_own(&out, "\0", 1);
            break;
        case 'X': {
            int64_t n = star ? 0 : count;
            if (n > (int64_t)out.len) { warnf("pack(): Type X: outside of string"); n = out.len; }
            out.len -= (uint32_t)n;
            out.s->used = out.len;
            break;
        }
        case '@': {
            int64_t pos = star ? out.len : count;
            if (pos > (int64_t)out.len) while ((int64_t)out.len < pos) phpn_str_append_own(&out, "\0", 1);
            else { out.len = (uint32_t)pos; out.s->used = out.len; }
            break;
        }
        default: {
            int sz = code_size(c);
            if (!sz) phpn_throwf(&cls_ValueError, "Type %c: unknown format code", c);
            int64_t n = star ? argc - ai : count;
            if (ai + n > argc) phpn_throwf(&cls_ValueError, "Type %c: too few arguments", c);
            for (int64_t i = 0; i < n; i++) {
                Value v = ARG(ai++);
                if (c == 'f' || c == 'g' || c == 'G') {
                    float fl = (float)phpn_to_float(v);
                    uint32_t bits;
                    memcpy(&bits, &fl, 4);
                    put_uint(&out, bits, 4, c == 'G' || endian == 2);
                } else if (c == 'd' || c == 'e' || c == 'E') {
                    double d = phpn_to_float(v);
                    uint64_t bits;
                    memcpy(&bits, &d, 8);
                    put_uint(&out, bits, 8, c == 'E' || endian == 2);
                } else {
                    put_uint(&out, (uint64_t)phpn_to_int(v), sz, c == 'n' || c == 'N' || c == 'J' || endian == 2);
                }
            }
        }
        }
    }
    if (ai < argc) warnf("pack(): %d arguments unused", argc - ai);
    return phpn_str_own_finish(out);
}

static uint64_t get_uint(const unsigned char *p, int size, bool big) {
    uint64_t v = 0;
    for (int i = 0; i < size; i++) v |= (uint64_t)p[big ? size - 1 - i : i] << (8 * i);
    return v;
}

PHPN_BUILTIN(unpack) {
    (void)self_;
    Value fmt = S(ARG(0)), data = S(ARG(1));
    int64_t pos = HAS(2) ? phpn_to_int(ARG(2)) : 0;
    if (pos < 0 || pos > (int64_t)data.len) phpn_throwf(&cls_ValueError, "unpack(): Argument #3 ($offset) must be contained in argument #2 ($data)");
    const unsigned char *d = (const unsigned char *)data.s->data + pos;
    int64_t len = (int64_t)data.len - pos, at = 0;
    const char *f = fmt.s->data, *fe = f + fmt.len;
    Value r = phpn_arr(8);
    while (f < fe) {
        char c = *f++;
        int endian = pack_endian(&f, fe, c);
        int64_t count = 1;
        bool star = false;
        if (f < fe && *f == '*') { star = true; f++; }
        else if (f < fe && isdigit((unsigned char)*f)) { count = 0; while (f < fe && isdigit((unsigned char)*f)) count = count * 10 + (*f++ - '0'); }
        const char *ns = f;
        while (f < fe && *f != '/') f++;
        Value name = phpn_str(ns, (size_t)(f - ns));
        if (f < fe) f++;
        switch (c) {
        case 'a': case 'A': case 'Z': case 'h': case 'H': {
            int64_t n = star ? len - at : count;
            if (c == 'h' || c == 'H') {
                int64_t bytes = (n + 1) / 2;
                if (star) { bytes = len - at; n = bytes * 2; }
                if (at + bytes > len) { warnf("unpack(): Type %c: not enough input, need %lld, have %lld", c, (long long)bytes, (long long)(len - at)); return FALSE_V; }
                char *buf;
                Value s = phpn_str_alloc((size_t)n, &buf);
                for (int64_t i = 0; i < n; i++) {
                    unsigned char b = d[at + i / 2];
                    int nib = (i % 2 == 0) == (c == 'H') ? b >> 4 : b & 15;
                    buf[i] = "0123456789abcdef"[nib];
                }
                at += bytes;
                phpn_arr_set(r.a, phpn_key_norm(name.len ? name : phpn_int(1)), s);
                break;
            }
            if (at + n > len) { warnf("unpack(): Type %c: not enough input, need %lld, have %lld", c, (long long)n, (long long)(len - at)); return FALSE_V; }
            int64_t sl = n;
            if (c == 'A') { while (sl > 0 && (d[at + sl - 1] == ' ' || d[at + sl - 1] == 0 || d[at + sl - 1] == '\t' || d[at + sl - 1] == '\r' || d[at + sl - 1] == '\n')) sl--; }
            else if (c == 'Z') { const void *z = memchr(d + at, 0, (size_t)n); if (z) sl = (const unsigned char *)z - (d + at); }
            phpn_arr_set(r.a, phpn_key_norm(name.len ? name : phpn_int(1)), phpn_str((const char *)d + at, (size_t)sl));
            at += n;
            break;
        }
        case 'x': at += star ? 0 : count; if (at > len) { warnf("unpack(): Type x: outside of string"); return FALSE_V; } break;
        case 'X': {
            int64_t n = star ? 0 : count;
            if (n > at) { warnf("unpack(): Type X: outside of string"); n = at; }
            at -= n;
            break;
        }
        case '@': at = star ? at : count; if (at > len) { warnf("unpack(): Type @: outside of string"); return FALSE_V; } break;
        default: {
            int sz = code_size(c);
            if (!sz) phpn_throwf(&cls_ValueError, "Type %c: unknown format code", c);
            int64_t n = star ? (len - at) / sz : count;
            for (int64_t i = 0; i < n; i++) {
                if (at + sz > len) {
                    warnf("unpack(): Type %c: not enough input, need %d, have %lld", c, sz, (long long)(len - at));
                    return FALSE_V;
                }
                const unsigned char *p = d + at;
                Value v;
                switch (c) {
                case 'c': v = phpn_int((int8_t)p[0]); break;
                case 'C': v = phpn_int(p[0]); break;
                case 's': v = phpn_int((int16_t)get_uint(p, 2, endian == 2)); break;
                case 'S': v = phpn_int((uint16_t)get_uint(p, 2, endian == 2)); break;
                case 'v': v = phpn_int((uint16_t)get_uint(p, 2, false)); break;
                case 'n': v = phpn_int((uint16_t)get_uint(p, 2, true)); break;
                case 'i': case 'l': v = phpn_int((int32_t)get_uint(p, 4, endian == 2)); break;
                case 'I': case 'L': case 'V': v = phpn_int((uint32_t)get_uint(p, 4, endian == 2)); break;
                case 'N': v = phpn_int((uint32_t)get_uint(p, 4, true)); break;
                case 'q': case 'Q': case 'P': v = phpn_int((int64_t)get_uint(p, 8, endian == 2)); break;
                case 'J': v = phpn_int((int64_t)get_uint(p, 8, true)); break;
                case 'f': case 'g': case 'G': { uint32_t b = (uint32_t)get_uint(p, 4, c == 'G' || endian == 2); float fl; memcpy(&fl, &b, 4); v = phpn_float(fl); break; }
                default: { uint64_t b = get_uint(p, 8, c == 'E' || endian == 2); double db; memcpy(&db, &b, 8); v = phpn_float(db); break; }
                }
                Value key;
                if (name.len == 0) key = phpn_int(i + 1);
                else if (star || count != 1) {
                    char kb[32];
                    int kn = snprintf(kb, sizeof kb, "%lld", (long long)(i + 1));
                    key = phpn_concat(name, phpn_str(kb, (size_t)kn));
                } else key = name;
                phpn_arr_set(r.a, phpn_key_norm(key), v);
                at += sz;
            }
        }
        }
    }
    return r;
}
