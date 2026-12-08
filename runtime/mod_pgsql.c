/* phpn module: PostgreSQL (libpq). PHP side — lib/pdo_pgsql.php (PDO driver).
 * The query result is fetched in full and converted to a PHP array (same types as PDO pgsql:
 * int2/int4/int8 -> int, bool -> bool, the rest -> string). */
#include "phpn.h"

#include <libpq-fe.h>
#include <errno.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

typedef struct {
    PGconn *conn;
    char state[6];
    int status;
    char *msg;
} PgHandle;

static PgHandle **hs;
static size_t n_hs, cap_hs;

static PgHandle *h_arg(Value v) {
    int64_t i = phpn_to_int(v);
    if (i < 1 || (size_t)i > n_hs || !hs[i - 1]) phpn_throwf(&cls_Error, "pgsql: invalid connection handle");
    return hs[i - 1];
}

static char *cstr(Value v) {
    v = S(v);
    char *s = phpn_alloc_atomic(v.len + 1);
    memcpy(s, v.s->data, v.len);
    s[v.len] = 0;
    return s;
}

static Value str_trim_nl(const char *s) {
    size_t n = s ? strlen(s) : 0;
    while (n && (s[n - 1] == '\n' || s[n - 1] == ' ')) n--;
    return phpn_str(s ? s : "", n);
}

static void set_err(PgHandle *h, const char *state, int status, const char *msg) {
    snprintf(h->state, sizeof h->state, "%s", state && *state ? state : "HY000");
    h->status = status;
    free(h->msg);
    size_t n = msg ? strlen(msg) : 0;
    while (n && (msg[n - 1] == '\n' || msg[n - 1] == ' ')) n--;
    h->msg = malloc(n + 1);
    memcpy(h->msg, msg ? msg : "", n);
    h->msg[n] = 0;
}

/* server NOTICEs ("relation ... already exists, skipping") are dropped, as PHP's pdo_pgsql does */
static void pg_quiet_notice(void *arg, const char *msg) { (void)arg; (void)msg; }

/* __pg_connect(conninfo) -> int | [sqlstate, code, message] */
PHPN_BUILTIN(__pg_connect) {
    (void)self_; (void)argc;
    PGconn *c = PQconnectdb(cstr(ARG(0)));
    if (PQstatus(c) != CONNECTION_OK) {
        PArr *r = phpn_arr_new(3);
        phpn_arr_push(r, phpn_str_cstr("08006"));
        phpn_arr_push(r, phpn_int(PGRES_FATAL_ERROR));
        phpn_arr_push(r, str_trim_nl(PQerrorMessage(c)));
        PQfinish(c);
        return phpn_arr_value(r);
    }
    PQsetClientEncoding(c, "UTF8");
    PQsetNoticeProcessor(c, pg_quiet_notice, NULL);
    PgHandle *h = calloc(1, sizeof *h);
    h->conn = c;
    strcpy(h->state, "00000");
    for (size_t i = 0; i < n_hs; i++)
        if (!hs[i]) { hs[i] = h; return phpn_int((int64_t)i + 1); }
    if (n_hs == cap_hs) { cap_hs = cap_hs ? cap_hs * 2 : 8; hs = realloc(hs, cap_hs * sizeof *hs); }
    hs[n_hs++] = h;
    return phpn_int((int64_t)n_hs);
}

PHPN_BUILTIN(__pg_close) {
    (void)self_; (void)argc;
    int64_t i = phpn_to_int(ARG(0));
    if (i >= 1 && (size_t)i <= n_hs && hs[i - 1]) {
        PQfinish(hs[i - 1]->conn);
        free(hs[i - 1]->msg);
        free(hs[i - 1]);
        hs[i - 1] = NULL;
    }
    return PHPN_NULL;
}

/* PostgreSQL type OIDs (pg_type.h) */
enum { OID_BOOL = 16, OID_INT8 = 20, OID_INT2 = 21, OID_INT4 = 23, OID_OID = 26, OID_FLOAT4 = 700, OID_FLOAT8 = 701 };

static Value cell(PGresult *res, int row, int col) {
    if (PQgetisnull(res, row, col)) return PHPN_NULL;
    const char *s = PQgetvalue(res, row, col);
    int len = PQgetlength(res, row, col);
    switch (PQftype(res, col)) {
    case OID_BOOL: return phpn_bool(s[0] == 't');
    case OID_INT2: case OID_INT4: case OID_OID: return phpn_int(strtoll(s, NULL, 10));
    case OID_INT8: {
        char *end;
        errno = 0;
        long long v = strtoll(s, &end, 10);
        if (errno == 0 && *end == 0) return phpn_int(v);
        return phpn_str(s, (size_t)len);
    }
    case OID_FLOAT4: case OID_FLOAT8: return phpn_float(strtod(s, NULL)); /* PHP >= 8.4 returns floats */
    default: return phpn_str(s, (size_t)len);
    }
}

/* __pg_query(h, sql, ?array params) -> ['cols' => [...], 'rows' => [[...]], 'affected' => n] | false */
PHPN_BUILTIN(__pg_query) {
    (void)self_;
    PgHandle *h = h_arg(ARG(0));
    Value p = argc > 2 ? phpn_deref(ARG(2)) : PHPN_NULL;
    int np = 0;
    const char **vals = NULL;
    if (p.t == T_ARRAY && p.a->count) {
        vals = phpn_alloc(sizeof(char *) * p.a->count);
        PIter it;
        phpn_iter_begin(&it, p, NULL);
        Value k, v;
        while (phpn_iter_next(&it, &k, &v)) {
            v = phpn_deref(v);
            if (v.t == T_NULL) vals[np++] = NULL;
            else if (v.t == T_BOOL) vals[np++] = v.i ? "t" : "f";
            else vals[np++] = cstr(v);
        }
        phpn_iter_end(&it);
    }
    PGresult *res = PQexecParams(h->conn, cstr(ARG(1)), np, NULL, vals, NULL, NULL, 0);
    ExecStatusType st = PQresultStatus(res);
    if (st != PGRES_COMMAND_OK && st != PGRES_TUPLES_OK && st != PGRES_EMPTY_QUERY) {
        const char *state = PQresultErrorField(res, PG_DIAG_SQLSTATE);
        set_err(h, state, (int)st, res ? PQresultErrorMessage(res) : PQerrorMessage(h->conn));
        PQclear(res);
        return phpn_bool(false);
    }
    strcpy(h->state, "00000");
    int nc = PQnfields(res), nr = PQntuples(res);
    PArr *cols = phpn_arr_new((uint32_t)(nc ? nc : 1));
    for (int c = 0; c < nc; c++) phpn_arr_push(cols, phpn_str_cstr(PQfname(res, c)));
    PArr *rows = phpn_arr_new((uint32_t)(nr ? nr : 1));
    for (int r = 0; r < nr; r++) {
        PArr *row = phpn_arr_new((uint32_t)(nc ? nc : 1));
        for (int c = 0; c < nc; c++) phpn_arr_push(row, cell(res, r, c));
        phpn_arr_push(rows, phpn_arr_value(row));
    }
    const char *aff = PQcmdTuples(res);
    PArr *out = phpn_arr_new(4);
    phpn_arr_set(out, phpn_str_cstr("cols"), phpn_arr_value(cols));
    phpn_arr_set(out, phpn_str_cstr("rows"), phpn_arr_value(rows));
    phpn_arr_set(out, phpn_str_cstr("affected"), phpn_int(aff && *aff ? strtoll(aff, NULL, 10) : 0));
    PQclear(res);
    return phpn_arr_value(out);
}

/* __pg_error(h) -> [sqlstate, code, message] */
PHPN_BUILTIN(__pg_error) {
    (void)self_; (void)argc;
    PgHandle *h = h_arg(ARG(0));
    PArr *r = phpn_arr_new(3);
    phpn_arr_push(r, phpn_str_cstr(h->state));
    phpn_arr_push(r, phpn_int(h->status));
    phpn_arr_push(r, phpn_str_cstr(h->msg ? h->msg : ""));
    return phpn_arr_value(r);
}

PHPN_BUILTIN(__pg_escape) {
    (void)self_; (void)argc;
    PgHandle *h = h_arg(ARG(0));
    Value s = S(ARG(1));
    char *buf = phpn_alloc_atomic(s.len * 2 + 1);
    size_t n = PQescapeStringConn(h->conn, buf, s.s->data, s.len, NULL);
    return phpn_str(buf, n);
}

PHPN_BUILTIN(__pg_version) {
    (void)self_; (void)argc;
    PgHandle *h = h_arg(ARG(0));
    const char *v = PQparameterStatus(h->conn, "server_version");
    return phpn_str_cstr(v ? v : "");
}

PHPN_BUILTIN(__pg_client_version) {
    (void)self_; (void)argc; (void)argv;
    char buf[32];
    int v = PQlibVersion();
    snprintf(buf, sizeof buf, "%d.%d", v / 10000, v % 100);
    return phpn_str_cstr(buf);
}
