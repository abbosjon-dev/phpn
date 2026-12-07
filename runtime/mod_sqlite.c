/* phpn module: SQLite (libsqlite3). PHP side — lib/pdo.php (PDO, PDOStatement, PDOException).
 * Connections and statements are passed around as integer handles (table index). */
#include "phpn.h"

#include <sqlite3.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

static sqlite3 **dbs;
static size_t n_dbs, cap_dbs;
static sqlite3_stmt **stmts;
static size_t n_stmts, cap_stmts;

/* statements a destructor finalized while their connection held an error: sqlite3_finalize() would reset that
 * error before PDO reads it (a GC can run a destructor between the failing call and the error read) */
static sqlite3_stmt **pending;
static size_t n_pending, cap_pending;

static void flush_pending(sqlite3 *db) {
    size_t k = 0;
    for (size_t i = 0; i < n_pending; i++) {
        if (!db || sqlite3_db_handle(pending[i]) == db) sqlite3_finalize(pending[i]);
        else pending[k++] = pending[i];
    }
    n_pending = k;
}

static size_t add_ptr(void ***arr, size_t *n, size_t *cap, void *p) {
    for (size_t i = 0; i < *n; i++) if (!(*arr)[i]) { (*arr)[i] = p; return i + 1; }
    if (*n == *cap) { *cap = *cap ? *cap * 2 : 16; *arr = realloc(*arr, *cap * sizeof(void *)); }
    (*arr)[(*n)++] = p;
    return *n;
}

static sqlite3 *db_arg(Value v) {
    int64_t i = phpn_to_int(v);
    if (i < 1 || (size_t)i > n_dbs || !dbs[i - 1]) phpn_throwf(&cls_Error, "SQLite: invalid connection handle");
    return dbs[i - 1];
}

static sqlite3_stmt *st_arg(Value v) {
    int64_t i = phpn_to_int(v);
    if (i < 1 || (size_t)i > n_stmts || !stmts[i - 1]) phpn_throwf(&cls_Error, "SQLite: invalid statement handle");
    return stmts[i - 1];
}

static char *cstr(Value v) {
    v = S(v);
    char *s = phpn_alloc_atomic(v.len + 1);
    memcpy(s, v.s->data, v.len);
    s[v.len] = 0;
    return s;
}

/* __sqlite_open(path, flags) -> int | string (error message) */
PHPN_BUILTIN(__sqlite_open) {
    (void)self_; (void)argc;
    sqlite3 *db = NULL;
    int flags = (int)phpn_to_int(ARG(1));
    if (!flags) flags = SQLITE_OPEN_READWRITE | SQLITE_OPEN_CREATE | SQLITE_OPEN_URI;
    /* a connection is only used by the thread that opened it: no per-connection mutex (each step locked and
     * unlocked one before) */
    flags |= SQLITE_OPEN_NOMUTEX;
    int rc = sqlite3_open_v2(cstr(ARG(0)), &db, flags, NULL);
    if (rc != SQLITE_OK) {
        Value e = phpn_str_cstr(db ? sqlite3_errmsg(db) : sqlite3_errstr(rc));
        sqlite3_close(db);
        return e;
    }
    sqlite3_busy_timeout(db, 5000);
    sqlite3_extended_result_codes(db, 0);
    return phpn_int((int64_t)add_ptr((void ***)&dbs, &n_dbs, &cap_dbs, db));
}

PHPN_BUILTIN(__sqlite_close) {
    (void)self_; (void)argc;
    int64_t i = phpn_to_int(ARG(0));
    if (i >= 1 && (size_t)i <= n_dbs && dbs[i - 1]) {
        flush_pending(dbs[i - 1]);
        sqlite3_close_v2(dbs[i - 1]);
        dbs[i - 1] = NULL;
    }
    return PHPN_NULL;
}

/* __sqlite_exec(db, sql) -> number of changed rows | false */
PHPN_BUILTIN(__sqlite_exec) {
    (void)self_; (void)argc;
    sqlite3 *db = db_arg(ARG(0));
    flush_pending(db);
    int before = sqlite3_total_changes(db);
    if (sqlite3_exec(db, cstr(ARG(1)), NULL, NULL, NULL) != SQLITE_OK) return phpn_bool(false);
    (void)before;
    return phpn_int(sqlite3_changes(db));
}

PHPN_BUILTIN(__sqlite_prepare) {
    (void)self_; (void)argc;
    sqlite3 *db = db_arg(ARG(0));
    flush_pending(db);
    Value sql = S(ARG(1));
    sqlite3_stmt *st = NULL;
    if (sqlite3_prepare_v2(db, sql.s->data, (int)sql.len, &st, NULL) != SQLITE_OK) return phpn_bool(false);
    if (!st) return phpn_bool(false); /* empty statement */
    return phpn_int((int64_t)add_ptr((void ***)&stmts, &n_stmts, &cap_stmts, st));
}

/* __sqlite_bind(stmt, 1 | ":name", value) */
PHPN_BUILTIN(__sqlite_bind) {
    (void)self_; (void)argc;
    sqlite3_stmt *st = st_arg(ARG(0));
    int idx;
    Value p = ARG(1);
    if (p.t == T_INT) {
        idx = (int)p.i;
    } else {
        Value s = S(p);
        char *name = phpn_alloc_atomic(s.len + 2);
        if (s.len && (s.s->data[0] == ':' || s.s->data[0] == '@' || s.s->data[0] == '$')) {
            memcpy(name, s.s->data, s.len); name[s.len] = 0;
        } else {
            name[0] = ':'; memcpy(name + 1, s.s->data, s.len); name[s.len + 1] = 0;
        }
        idx = sqlite3_bind_parameter_index(st, name);
    }
    if (idx < 1 || idx > sqlite3_bind_parameter_count(st)) return phpn_bool(false);
    Value v = phpn_deref(ARG(2));
    int rc;
    switch (v.t) {
    case T_NULL: rc = sqlite3_bind_null(st, idx); break;
    case T_BOOL: case T_INT: rc = sqlite3_bind_int64(st, idx, v.i); break;
    case T_FLOAT: rc = sqlite3_bind_double(st, idx, v.f); break;
    default: { Value s = S(v); rc = sqlite3_bind_text(st, idx, s.s->data, (int)s.len, SQLITE_TRANSIENT); }
    }
    return phpn_bool(rc == SQLITE_OK);
}

/* 1 — row available, 0 — done, false — error */
PHPN_BUILTIN(__sqlite_step) {
    (void)self_; (void)argc;
    int rc = sqlite3_step(st_arg(ARG(0)));
    if (rc == SQLITE_ROW) return phpn_int(1);
    if (rc == SQLITE_DONE) return phpn_int(0);
    return phpn_bool(false);
}

PHPN_BUILTIN(__sqlite_row) {
    (void)self_; (void)argc;
    sqlite3_stmt *st = st_arg(ARG(0));
    int n = sqlite3_column_count(st);
    PArr *r = phpn_arr_new((uint32_t)(n > 0 ? n : 1));
    for (int i = 0; i < n; i++) {
        Value v;
        switch (sqlite3_column_type(st, i)) {
        case SQLITE_INTEGER: v = phpn_int(sqlite3_column_int64(st, i)); break;
        case SQLITE_FLOAT: v = phpn_float(sqlite3_column_double(st, i)); break;
        case SQLITE_NULL: v = PHPN_NULL; break;
        default: {
            const void *d = sqlite3_column_blob(st, i);
            v = phpn_str(d ? d : "", (size_t)sqlite3_column_bytes(st, i));
        }
        }
        phpn_arr_push(r, v);
    }
    return phpn_arr_value(r);
}

PHPN_BUILTIN(__sqlite_columns) {
    (void)self_; (void)argc;
    sqlite3_stmt *st = st_arg(ARG(0));
    int n = sqlite3_column_count(st);
    PArr *r = phpn_arr_new((uint32_t)(n > 0 ? n : 1));
    for (int i = 0; i < n; i++) phpn_arr_push(r, phpn_str_cstr(sqlite3_column_name(st, i)));
    return phpn_arr_value(r);
}

PHPN_BUILTIN(__sqlite_reset) {
    (void)self_; (void)argc;
    sqlite3_stmt *st = st_arg(ARG(0));
    sqlite3_reset(st);
    sqlite3_clear_bindings(st);
    return PHPN_NULL;
}

PHPN_BUILTIN(__sqlite_finalize) {
    (void)self_; (void)argc;
    int64_t i = phpn_to_int(ARG(0));
    if (i >= 1 && (size_t)i <= n_stmts && stmts[i - 1]) {
        sqlite3_stmt *st = stmts[i - 1];
        stmts[i - 1] = NULL;
        if (sqlite3_errcode(sqlite3_db_handle(st)) != SQLITE_OK) {
            if (n_pending == cap_pending) {
                cap_pending = cap_pending ? cap_pending * 2 : 8;
                pending = realloc(pending, cap_pending * sizeof *pending);
            }
            pending[n_pending++] = st;
        } else {
            sqlite3_finalize(st);
        }
    }
    return PHPN_NULL;
}

/* __sqlite_error(db) -> [code, message] */
PHPN_BUILTIN(__sqlite_error) {
    (void)self_; (void)argc;
    sqlite3 *db = db_arg(ARG(0));
    PArr *r = phpn_arr_new(2);
    phpn_arr_push(r, phpn_int(sqlite3_errcode(db)));
    phpn_arr_push(r, phpn_str_cstr(sqlite3_errmsg(db)));
    return phpn_arr_value(r);
}

PHPN_BUILTIN(__sqlite_last_id) { (void)self_; (void)argc; return phpn_int(sqlite3_last_insert_rowid(db_arg(ARG(0)))); }
PHPN_BUILTIN(__sqlite_changes) { (void)self_; (void)argc; return phpn_int(sqlite3_changes(db_arg(ARG(0)))); }
PHPN_BUILTIN(__sqlite_version) { (void)self_; (void)argc; (void)argv; return phpn_str_cstr(sqlite3_libversion()); }
