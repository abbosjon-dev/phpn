/* phpn module: curl (libcurl). PHP side — lib/curl.php (CurlHandle, curl_init/setopt/exec ...).
 * One function on the C side: __curl_perform(array $opts) performs the whole request. */
#include "phpn.h"

#include <curl/curl.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

typedef struct { char *d; size_t n, cap; } Buf;

static size_t on_data(char *p, size_t sz, size_t nm, void *ud) {
    Buf *b = ud;
    size_t n = sz * nm;
    if (b->n + n + 1 > b->cap) {
        b->cap = (b->n + n + 1) * 2;
        b->d = realloc(b->d, b->cap);
    }
    memcpy(b->d + b->n, p, n);
    b->n += n;
    return n;
}

static const char *cstr_of(Value v) {
    v = S(v);
    char *s = phpn_alloc_atomic(v.len + 1);
    memcpy(s, v.s->data, v.len);
    s[v.len] = 0;
    return s;
}

static void set_kv(PArr *a, const char *k, Value v) { phpn_arr_set(a, phpn_str_cstr(k), v); }

PHPN_BUILTIN(__curl_perform) {
    (void)self_; (void)argc;
    static bool inited = false;
    if (!inited) { curl_global_init(CURL_GLOBAL_DEFAULT); inited = true; }
    if (ARG(0).t != T_ARRAY) phpn_throwf(&cls_TypeError, "__curl_perform(): array expected");
    CURL *c = curl_easy_init();
    Buf body = {0}, head = {0};
    struct curl_slist *hdrs = NULL;
    char errbuf[CURL_ERROR_SIZE] = "";
    curl_easy_setopt(c, CURLOPT_WRITEFUNCTION, on_data);
    curl_easy_setopt(c, CURLOPT_WRITEDATA, &body);
    curl_easy_setopt(c, CURLOPT_HEADERFUNCTION, on_data);
    curl_easy_setopt(c, CURLOPT_HEADERDATA, &head);
    curl_easy_setopt(c, CURLOPT_ERRORBUFFER, errbuf);
    curl_easy_setopt(c, CURLOPT_NOSIGNAL, 1L);
    bool include_header = false;

    PArr *o = ARG(0).a;
    for (uint32_t i = 0; i < o->used; i++) {
        PEntry *e = &o->e[i];
        if (e->key.t != T_INT) continue;
        int opt = (int)e->key.i;
        Value v = phpn_deref(e->val);
        switch (opt) {
        case CURLOPT_HTTPHEADER:
            if (v.t == T_ARRAY)
                for (uint32_t j = 0; j < v.a->used; j++)
                    if (v.a->e[j].key.t != T_UNDEF) hdrs = curl_slist_append(hdrs, cstr_of(v.a->e[j].val));
            curl_easy_setopt(c, CURLOPT_HTTPHEADER, hdrs);
            break;
        case CURLOPT_POSTFIELDS: {
            Value s = S(v);
            curl_easy_setopt(c, CURLOPT_POSTFIELDSIZE_LARGE, (curl_off_t)s.len);
            curl_easy_setopt(c, CURLOPT_COPYPOSTFIELDS, (const char *)s.s->data);
            break;
        }
        case CURLOPT_HEADER: include_header = phpn_truthy(v); break;
        case 19913: break; /* CURLOPT_RETURNTRANSFER — handled on the PHP side */
        default:
            if (opt >= CURLOPTTYPE_OBJECTPOINT && opt < CURLOPTTYPE_FUNCTIONPOINT) {
                curl_easy_setopt(c, (CURLoption)opt, cstr_of(v));
            } else if (opt < CURLOPTTYPE_OBJECTPOINT) {
                curl_easy_setopt(c, (CURLoption)opt, (long)phpn_to_int(v));
            } else if (opt >= CURLOPTTYPE_OFF_T) {
                curl_easy_setopt(c, (CURLoption)opt, (curl_off_t)phpn_to_int(v));
            }
            break;
        }
    }

    CURLcode rc = curl_easy_perform(c);

    PArr *info = phpn_arr_new(16);
    const char *s = NULL; long l = 0; double d = 0; curl_off_t off = 0;
    curl_easy_getinfo(c, CURLINFO_EFFECTIVE_URL, &s); set_kv(info, "url", phpn_str_cstr(s ? s : ""));
    s = NULL; curl_easy_getinfo(c, CURLINFO_CONTENT_TYPE, &s); set_kv(info, "content_type", s ? phpn_str_cstr(s) : PHPN_NULL);
    curl_easy_getinfo(c, CURLINFO_RESPONSE_CODE, &l); set_kv(info, "http_code", phpn_int(l));
    curl_easy_getinfo(c, CURLINFO_HEADER_SIZE, &l); set_kv(info, "header_size", phpn_int(l));
    curl_easy_getinfo(c, CURLINFO_REQUEST_SIZE, &l); set_kv(info, "request_size", phpn_int(l));
    curl_easy_getinfo(c, CURLINFO_REDIRECT_COUNT, &l); set_kv(info, "redirect_count", phpn_int(l));
    curl_easy_getinfo(c, CURLINFO_TOTAL_TIME, &d); set_kv(info, "total_time", phpn_float(d));
    curl_easy_getinfo(c, CURLINFO_NAMELOOKUP_TIME, &d); set_kv(info, "namelookup_time", phpn_float(d));
    curl_easy_getinfo(c, CURLINFO_CONNECT_TIME, &d); set_kv(info, "connect_time", phpn_float(d));
    curl_easy_getinfo(c, CURLINFO_SIZE_DOWNLOAD_T, &off); set_kv(info, "size_download", phpn_float((double)off));
    curl_easy_getinfo(c, CURLINFO_SIZE_UPLOAD_T, &off); set_kv(info, "size_upload", phpn_float((double)off));
    s = NULL; curl_easy_getinfo(c, CURLINFO_PRIMARY_IP, &s); set_kv(info, "primary_ip", phpn_str_cstr(s ? s : ""));
    l = 0; curl_easy_getinfo(c, CURLINFO_PRIMARY_PORT, &l); set_kv(info, "primary_port", phpn_int(l));
    s = NULL; curl_easy_getinfo(c, CURLINFO_REDIRECT_URL, &s); set_kv(info, "redirect_url", phpn_str_cstr(s ? s : ""));

    PArr *r = phpn_arr_new(5);
    Value hv = phpn_str(head.d ? head.d : "", head.n);
    Value bv = phpn_str(body.d ? body.d : "", body.n);
    set_kv(r, "body", include_header ? phpn_concat(hv, bv) : bv);
    set_kv(r, "headers", hv);
    set_kv(r, "errno", phpn_int((int64_t)rc));
    set_kv(r, "error", phpn_str_cstr(rc == CURLE_OK ? "" : (errbuf[0] ? errbuf : curl_easy_strerror(rc))));
    set_kv(r, "info", phpn_arr_value(info));
    free(body.d);
    free(head.d);
    curl_slist_free_all(hdrs);
    curl_easy_cleanup(c);
    return phpn_arr_value(r);
}

PHPN_BUILTIN(curl_version) {
    (void)self_; (void)argc; (void)argv;
    curl_version_info_data *v = curl_version_info(CURLVERSION_NOW);
    PArr *r = phpn_arr_new(4);
    set_kv(r, "version_number", phpn_int(v->version_num));
    set_kv(r, "version", phpn_str_cstr(v->version));
    set_kv(r, "host", phpn_str_cstr(v->host));
    set_kv(r, "ssl_version", phpn_str_cstr(v->ssl_version ? v->ssl_version : ""));
    return phpn_arr_value(r);
}

/* ---- async requests for http()->async() (lib/fetch_curl.php): one curl_multi handle, driven from the event loop.
 * __curl_async_start(method, url, ["k: v", ...], body|null, timeout) -> id
 * __curl_async_poll(id) -> null (in flight) | [status, raw headers, body, error ('' — ok)]  (the request is then freed)
 * __curl_async_cancel(id), __curl_async_wait(ms) — waits up to ms for socket activity (console programs) */
typedef struct {
    CURL *c;
    Buf body, head;
    struct curl_slist *hdrs;
    char err[CURL_ERROR_SIZE];
    bool done;
    CURLcode rc;
} AReq;

static CURLM *multi;
static AReq **areqs;
static size_t n_areqs;

static AReq *areq_get(int64_t id) { return id >= 1 && (size_t)id <= n_areqs ? areqs[id - 1] : NULL; }

static void areq_free(int64_t id) {
    AReq *q = areq_get(id);
    if (!q) return;
    curl_multi_remove_handle(multi, q->c);
    curl_easy_cleanup(q->c);
    curl_slist_free_all(q->hdrs);
    free(q->body.d);
    free(q->head.d);
    free(q);
    areqs[id - 1] = NULL;
}

/* advances all transfers and marks the finished ones */
static void multi_step(void) {
    int running = 0, left = 0;
    curl_multi_perform(multi, &running);
    CURLMsg *m;
    while ((m = curl_multi_info_read(multi, &left)) != NULL) {
        if (m->msg != CURLMSG_DONE) continue;
        for (size_t i = 0; i < n_areqs; i++)
            if (areqs[i] && areqs[i]->c == m->easy_handle) { areqs[i]->done = true; areqs[i]->rc = m->data.result; }
    }
}

PHPN_BUILTIN(__curl_async_start) {
    (void)self_; (void)argc;
    static bool inited = false;
    if (!inited) { curl_global_init(CURL_GLOBAL_DEFAULT); inited = true; }
    if (!multi) multi = curl_multi_init();
    AReq *q = calloc(1, sizeof *q);
    q->c = curl_easy_init();
    CURL *c = q->c;
    curl_easy_setopt(c, CURLOPT_URL, cstr_of(ARG(1)));
    curl_easy_setopt(c, CURLOPT_CUSTOMREQUEST, cstr_of(ARG(0)));
    Value m = S(ARG(0));
    if (m.len == 4 && !memcmp(m.s->data, "HEAD", 4)) curl_easy_setopt(c, CURLOPT_NOBODY, 1L);
    if (ARG(2).t == T_ARRAY)
        for (uint32_t j = 0; j < ARG(2).a->used; j++)
            if (ARG(2).a->e[j].key.t != T_UNDEF) q->hdrs = curl_slist_append(q->hdrs, cstr_of(ARG(2).a->e[j].val));
    if (q->hdrs) curl_easy_setopt(c, CURLOPT_HTTPHEADER, q->hdrs);
    if (ARG(3).t != T_NULL) {
        Value b = S(ARG(3));
        curl_easy_setopt(c, CURLOPT_POSTFIELDSIZE_LARGE, (curl_off_t)b.len);
        curl_easy_setopt(c, CURLOPT_COPYPOSTFIELDS, (const char *)b.s->data);
    }
    double tmo = phpn_to_float(ARG(4));
    if (tmo > 0) curl_easy_setopt(c, CURLOPT_TIMEOUT_MS, (long)(tmo * 1000));
    curl_easy_setopt(c, CURLOPT_FOLLOWLOCATION, 1L);
    curl_easy_setopt(c, CURLOPT_NOSIGNAL, 1L);
    curl_easy_setopt(c, CURLOPT_WRITEFUNCTION, on_data);
    curl_easy_setopt(c, CURLOPT_WRITEDATA, &q->body);
    curl_easy_setopt(c, CURLOPT_HEADERFUNCTION, on_data);
    curl_easy_setopt(c, CURLOPT_HEADERDATA, &q->head);
    curl_easy_setopt(c, CURLOPT_ERRORBUFFER, q->err);
    curl_multi_add_handle(multi, c);
    size_t slot = n_areqs;
    for (size_t i = 0; i < n_areqs; i++) if (!areqs[i]) { slot = i; break; }
    if (slot == n_areqs) { areqs = realloc(areqs, (n_areqs + 1) * sizeof *areqs); n_areqs++; }
    areqs[slot] = q;
    multi_step(); /* starts connecting right away */
    return phpn_int((int64_t)slot + 1);
}

PHPN_BUILTIN(__curl_async_poll) {
    (void)self_; (void)argc;
    int64_t id = phpn_to_int(ARG(0));
    AReq *q = areq_get(id);
    if (!q) return phpn_str_cstr("request not found");
    if (!q->done) multi_step();
    if (!q->done) return PHPN_NULL;
    long status = 0;
    curl_easy_getinfo(q->c, CURLINFO_RESPONSE_CODE, &status);
    PArr *r = phpn_arr_new(4);
    phpn_arr_push(r, phpn_int(q->rc == CURLE_OK ? status : 0));
    phpn_arr_push(r, phpn_str(q->head.d ? q->head.d : "", q->head.n));
    phpn_arr_push(r, phpn_str(q->body.d ? q->body.d : "", q->body.n));
    phpn_arr_push(r, phpn_str_cstr(q->rc == CURLE_OK ? "" : (q->err[0] ? q->err : curl_easy_strerror(q->rc))));
    areq_free(id);
    return phpn_arr_value(r);
}

PHPN_BUILTIN(__curl_async_cancel) {
    (void)self_; (void)argc;
    areq_free(phpn_to_int(ARG(0)));
    return PHPN_NULL;
}

PHPN_BUILTIN(__curl_async_wait) {
    (void)self_; (void)argc;
    int ms = (int)phpn_to_int(ARG(0));
    if (multi) {
        int fds = 0;
#if LIBCURL_VERSION_NUM >= 0x074200
        curl_multi_poll(multi, NULL, 0, ms > 0 ? ms : 0, &fds); /* sleeps even when no socket is open yet */
#else
        curl_multi_wait(multi, NULL, 0, ms > 0 ? ms : 0, &fds);
#endif
        multi_step();
    }
    return PHPN_NULL;
}
