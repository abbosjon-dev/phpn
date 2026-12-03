/* phpn moduli: MySQL/MariaDB (libmariadb). PHP qismi — lib/pdo_mysql.php (PDO drayveri).
 * PHP'ning pdo_mysql (mysqlnd, emulyatsiya qilingan prepare) turlari bilan bir xil:
 * butun sonlar -> int, FLOAT/DOUBLE -> float, DECIMAL va qolganlari -> satr. */
#include "phpn.h"

#include <mysql.h>
#include <errno.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

static MYSQL **hs;
static size_t n_hs, cap_hs;

static MYSQL *h_arg(Value v) {
    int64_t i = phpn_to_int(v);
    if (i < 1 || (size_t)i > n_hs || !hs[i - 1]) phpn_throwf(&cls_Error, "mysql: invalid connection handle");
    return hs[i - 1];
}

static char *cstr_or_null(Value v) {
    v = phpn_deref(v);
    if (v.t == T_NULL) return NULL;
    v = S(v);
    char *s = phpn_alloc_atomic(v.len + 1);
    memcpy(s, v.s->data, v.len);
    s[v.len] = 0;
    return s;
}

static Value err_triple(MYSQL *m) {
    PArr *r = phpn_arr_new(3);
    phpn_arr_push(r, phpn_str_cstr(mysql_sqlstate(m)));
    phpn_arr_push(r, phpn_int(mysql_errno(m)));
    phpn_arr_push(r, phpn_str_cstr(mysql_error(m)));
    return phpn_arr_value(r);
}

/* __my_connect(host, user, pass, db, port, socket, charset) -> int | [sqlstate, errno, xabar] */
PHPN_BUILTIN(__my_connect) {
    (void)self_; (void)argc;
    MYSQL *m = mysql_init(NULL);
    char *charset = cstr_or_null(ARG(6));
    mysql_options(m, MYSQL_SET_CHARSET_NAME, charset ? charset : "utf8mb4");
    if (!mysql_real_connect(m, cstr_or_null(ARG(0)), cstr_or_null(ARG(1)), cstr_or_null(ARG(2)), cstr_or_null(ARG(3)),
                            (unsigned)phpn_to_int(ARG(4)), cstr_or_null(ARG(5)), CLIENT_MULTI_RESULTS)) {
        Value e = err_triple(m);
        mysql_close(m);
        return e;
    }
    for (size_t i = 0; i < n_hs; i++)
        if (!hs[i]) { hs[i] = m; return phpn_int((int64_t)i + 1); }
    if (n_hs == cap_hs) { cap_hs = cap_hs ? cap_hs * 2 : 8; hs = realloc(hs, cap_hs * sizeof *hs); }
    hs[n_hs++] = m;
    return phpn_int((int64_t)n_hs);
}

PHPN_BUILTIN(__my_close) {
    (void)self_; (void)argc;
    int64_t i = phpn_to_int(ARG(0));
    if (i >= 1 && (size_t)i <= n_hs && hs[i - 1]) {
        mysql_close(hs[i - 1]);
        hs[i - 1] = NULL;
    }
    return PHPN_NULL;
}

static Value cell(const MYSQL_FIELD *f, const char *s, unsigned long len) {
    if (!s) return PHPN_NULL;
    switch (f->type) {
    case MYSQL_TYPE_TINY: case MYSQL_TYPE_SHORT: case MYSQL_TYPE_LONG: case MYSQL_TYPE_INT24:
    case MYSQL_TYPE_LONGLONG: case MYSQL_TYPE_YEAR: {
        char *end;
        errno = 0;
        if ((f->flags & UNSIGNED_FLAG) && s[0] != '-') {
            unsigned long long u = strtoull(s, &end, 10);
            if (errno == 0 && *end == 0 && u <= (unsigned long long)INT64_MAX) return phpn_int((int64_t)u);
            return phpn_str(s, len);
        }
        long long v = strtoll(s, &end, 10);
        if (errno == 0 && *end == 0) return phpn_int(v);
        return phpn_str(s, len);
    }
    case MYSQL_TYPE_FLOAT: case MYSQL_TYPE_DOUBLE: return phpn_float(strtod(s, NULL));
    default: return phpn_str(s, len);
    }
}

/* __my_query(h, sql) -> ['cols', 'rows', 'affected', 'insert_id'] | false */
PHPN_BUILTIN(__my_query) {
    (void)self_; (void)argc;
    MYSQL *m = h_arg(ARG(0));
    Value q = S(ARG(1));
    if (mysql_real_query(m, q.s->data, q.len)) return phpn_bool(false);
    PArr *cols = phpn_arr_new(1), *rows = phpn_arr_new(1);
    MYSQL_RES *res = mysql_store_result(m);
    int64_t affected;
    if (res) {
        unsigned nc = mysql_num_fields(res);
        MYSQL_FIELD *fs = mysql_fetch_fields(res);
        for (unsigned c = 0; c < nc; c++) phpn_arr_push(cols, phpn_str(fs[c].name, fs[c].name_length));
        MYSQL_ROW r;
        while ((r = mysql_fetch_row(res))) {
            unsigned long *lens = mysql_fetch_lengths(res);
            PArr *row = phpn_arr_new(nc ? nc : 1);
            for (unsigned c = 0; c < nc; c++) phpn_arr_push(row, cell(&fs[c], r[c], lens[c]));
            phpn_arr_push(rows, phpn_arr_value(row));
        }
        affected = (int64_t)mysql_num_rows(res);
        mysql_free_result(res);
    } else {
        if (mysql_field_count(m)) return phpn_bool(false);
        affected = (int64_t)mysql_affected_rows(m);
    }
    /* qolgan natijalarni (masalan, CALL) o'tkazib yuborish */
    while (mysql_more_results(m) && mysql_next_result(m) == 0) {
        MYSQL_RES *x = mysql_store_result(m);
        if (x) mysql_free_result(x);
    }
    PArr *out = phpn_arr_new(4);
    phpn_arr_set(out, phpn_str_cstr("cols"), phpn_arr_value(cols));
    phpn_arr_set(out, phpn_str_cstr("rows"), phpn_arr_value(rows));
    phpn_arr_set(out, phpn_str_cstr("affected"), phpn_int(affected));
    phpn_arr_set(out, phpn_str_cstr("insert_id"), phpn_int((int64_t)mysql_insert_id(m)));
    return phpn_arr_value(out);
}

PHPN_BUILTIN(__my_error) {
    (void)self_; (void)argc;
    return err_triple(h_arg(ARG(0)));
}

PHPN_BUILTIN(__my_escape) {
    (void)self_; (void)argc;
    MYSQL *m = h_arg(ARG(0));
    Value s = S(ARG(1));
    char *buf = phpn_alloc_atomic(s.len * 2 + 1);
    unsigned long n = mysql_real_escape_string(m, buf, s.s->data, s.len);
    return phpn_str(buf, n);
}

PHPN_BUILTIN(__my_version) {
    (void)self_; (void)argc;
    return phpn_str_cstr(mysql_get_server_info(h_arg(ARG(0))));
}

PHPN_BUILTIN(__my_client_version) {
    (void)self_; (void)argc; (void)argv;
    return phpn_str_cstr(mysql_get_client_info());
}
