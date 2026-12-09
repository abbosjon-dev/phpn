/* compact() in compiled code (module 'compact' in src/Driver.php: linked when the program or a package calls it) */
#include "phpn.h"
#include <string.h>

/* the elements of an array (one with references: a copy with plain values; see phpn_arr_plain) */
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

/* compact(): the scope's variables named by the arguments (strings or arrays of them, nested) */
static void compact_add(Value out, Value name, PhpnScope *sc, int depth) {
    name = phpn_deref(name);
    if (name.t == T_ARRAY) {
        if (depth > 64) return;
        FOREACH(name.a, e) compact_add(out, e->val, sc, depth + 1);
        return;
    }
    Value k = phpn_to_str(name);
    if (k.len == 4 && memcmp(k.s->data, "this", 4) == 0 && sc->self.t == T_OBJECT) {
        phpn_arr_set(out.a, k, phpn_copy(sc->self));
        return;
    }
    for (int i = 0; i < sc->n; i++) {
        if (strlen(sc->names[i]) == k.len && memcmp(sc->names[i], k.s->data, k.len) == 0) {
            Value v = phpn_deref(*sc->ptrs[i]);
            if (v.t != T_UNDEF) {
                phpn_arr_set(out.a, k, phpn_copy(v));
                return;
            }
            break;
        }
    }
    Value *d = phpn_dynvar_hook ? phpn_dynvar_hook(sc, k.s->data, k.len, false) : NULL;
    if (d && d->t != T_UNDEF) {
        phpn_arr_set(out.a, k, phpn_copy(phpn_deref(*d)));
        return;
    }
    phpn_warn("compact(): Undefined variable $%.*s", (int)k.len, k.s->data);
}

Value phpn_compact(int argc, Value *argv, PhpnScope *sc) {
    Value out = phpn_arr(argc);
    for (int i = 0; i < argc; i++) compact_add(out, argv[i], sc, 0);
    return out;
}

/* get_defined_vars(): the scope's variables that hold a value */
Value phpn_get_defined_vars(PhpnScope *sc) {
    Value out = phpn_arr(sc->n);
    for (int i = 0; i < sc->n; i++) {
        if (strcmp(sc->names[i], "this") == 0) continue;
        Value v = phpn_deref(*sc->ptrs[i]);
        if (!sc->names[i][0]) { /* the variables the scope does not declare (phpn_scope_dynvar): name => reference */
            if (v.t == T_ARRAY) {
                FOREACH(v.a, e) {
                    Value dv = phpn_deref(e->val);
                    if (dv.t != T_UNDEF) phpn_arr_set(out.a, e->key, phpn_copy(dv));
                }
            }
            continue;
        }
        if (v.t != T_UNDEF) phpn_arr_set(out.a, phpn_str_cstr(sc->names[i]), phpn_copy(v));
    }
    return out;
}
