/* phpn module: TLS client (mbedTLS) — https:// transport for the http() client (Android, Windows; optional on native).
 * Certificate verification is enabled: the CA list comes from PHPN_CA_FILE, system files, the Android cacerts folder
 * or the Windows "ROOT" store. PHPN_TLS_INSECURE=1 — no verification (testing only). */
#include "phpn.h"

#include <pthread.h>
#include <stdlib.h>
#include <string.h>
#include <mbedtls/ssl.h>
#include <mbedtls/net_sockets.h>
#include <mbedtls/entropy.h>
#include <mbedtls/ctr_drbg.h>
#include <mbedtls/x509_crt.h>
#include <mbedtls/error.h>
#include <psa/crypto.h>
#ifdef _WIN32
#include <windows.h>
#include <wincrypt.h>
#endif

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

typedef struct {
    mbedtls_net_context net;
    mbedtls_ssl_context ssl;
    mbedtls_ssl_config conf;
} Tls;

static Tls **conns;
static size_t n_conns;
static mbedtls_entropy_context entropy;
static mbedtls_ctr_drbg_context drbg;
static mbedtls_x509_crt cas;
static int ca_count = -1;
/* mbedTLS is built without MBEDTLS_THREADING_C: every mbedTLS call is serialized by this lock (async requests run
 * on worker threads, see mod_fetch_thread.c); the workers never hold it while waiting for the network */
static pthread_mutex_t tls_mu = PTHREAD_MUTEX_INITIALIZER;
#define LOCK() pthread_mutex_lock(&tls_mu)
#define UNLOCK() pthread_mutex_unlock(&tls_mu)

static void load_cas(void) {
    if (ca_count >= 0) return;
    psa_crypto_init();
    mbedtls_entropy_init(&entropy);
    mbedtls_ctr_drbg_init(&drbg);
    mbedtls_ctr_drbg_seed(&drbg, mbedtls_entropy_func, &entropy, (const unsigned char *)"phpn", 4);
    mbedtls_x509_crt_init(&cas);
    ca_count = 0;
    const char *env = getenv("PHPN_CA_FILE");
    if (env && *env && mbedtls_x509_crt_parse_file(&cas, env) >= 0) ca_count++;
    static const char *files[] = {"/etc/ssl/certs/ca-certificates.crt", "/etc/pki/tls/certs/ca-bundle.crt",
                                  "/etc/ssl/cert.pem", "/etc/ssl/ca-bundle.pem", NULL};
    for (int i = 0; !ca_count && files[i]; i++)
        if (mbedtls_x509_crt_parse_file(&cas, files[i]) >= 0) ca_count++;
    if (!ca_count && mbedtls_x509_crt_parse_path(&cas, "/system/etc/security/cacerts") >= 0 && cas.version) ca_count++;
#ifdef _WIN32
    if (!ca_count) {
        HCERTSTORE st = CertOpenSystemStoreA(0, "ROOT");
        if (st) {
            PCCERT_CONTEXT c = NULL;
            while ((c = CertEnumCertificatesInStore(st, c)) != NULL)
                if (mbedtls_x509_crt_parse_der(&cas, c->pbCertEncoded, c->cbCertEncoded) == 0) ca_count++;
            CertCloseStore(st, 0);
        }
    }
#endif
}

static Value tls_err(const char *what, int rc) {
    char b[160];
    mbedtls_strerror(rc, b, sizeof b);
    char m[256];
    snprintf(m, sizeof m, "TLS %s: %s", what, b);
    return phpn_str_cstr(m);
}

static Tls *conn_arg(Value v) {
    int64_t i = phpn_to_int(v);
    if (i < 1 || (size_t)i > n_conns || !conns[i - 1]) phpn_throwf(&cls_Error, "TLS: closed connection");
    return conns[i - 1];
}

/* __tls_connect(host, port, timeout[, starttls]) -> int (connection) | string (error message)
 * starttls "smtp:<ehlo name>": read the SMTP greeting, EHLO, STARTTLS in plain text first (Phpn\Mail, lib/mail_tls.php) */
static Value tls_connect(Value *argv, int argc);

PHPN_BUILTIN(__tls_connect) {
    (void)self_;
    LOCK();
    load_cas();
    Value r = tls_connect(argv, argc);
    UNLOCK();
    return r;
}

/* one SMTP reply in plain text (multi-line: "250-..." lines until "250 ..."); returns its code, or -1 */
static int smtp_reply(mbedtls_net_context *net, uint32_t tmo) {
    char line[1024];
    size_t n = 0;
    for (;;) {
        unsigned char ch;
        int rc = mbedtls_net_recv_timeout(net, &ch, 1, tmo);
        if (rc <= 0) return -1;
        if (ch == '\n') {
            line[n] = 0;
            if (n >= 4 && line[3] == '-') { n = 0; continue; }
            return n >= 3 ? atoi(line) : -1;
        }
        if (n < sizeof line - 1) line[n++] = (char)ch;
    }
}

static int smtp_send(mbedtls_net_context *net, const char *s) {
    size_t len = strlen(s), off = 0;
    while (off < len) {
        int rc = mbedtls_net_send(net, (const unsigned char *)s + off, len - off);
        if (rc <= 0) return -1;
        off += (size_t)rc;
    }
    return 0;
}

/* SMTP STARTTLS (RFC 3207) before the handshake; NULL on success, else an error message */
static const char *smtp_starttls(mbedtls_net_context *net, const char *ehlo, uint32_t tmo) {
    char cmd[300];
    if (smtp_reply(net, tmo) != 220) return "SMTP: no greeting";
    snprintf(cmd, sizeof cmd, "EHLO %.250s\r\n", ehlo);
    if (smtp_send(net, cmd) || smtp_reply(net, tmo) != 250) return "SMTP: EHLO refused";
    if (smtp_send(net, "STARTTLS\r\n") || smtp_reply(net, tmo) != 220) return "SMTP: STARTTLS refused";
    return NULL;
}

static Value tls_connect(Value *argv, int argc) {
    Value h = S(ARG(0));
    char host[256], port[16];
    snprintf(host, sizeof host, "%.*s", (int)h.len, h.s->data);
    snprintf(port, sizeof port, "%lld", (long long)phpn_to_int(ARG(1)));
    uint32_t tmo = (uint32_t)(phpn_to_float(ARG(2)) * 1000);
    Tls *t = calloc(1, sizeof *t);
    mbedtls_net_init(&t->net);
    mbedtls_ssl_init(&t->ssl);
    mbedtls_ssl_config_init(&t->conf);
    int rc = mbedtls_net_connect(&t->net, host, port, MBEDTLS_NET_PROTO_TCP);
    if (rc) { free(t); return tls_err("connect", rc); }
    if (argc > 3 && ARG(3).t == T_STRING && ARG(3).len > 5 && !memcmp(ARG(3).s->data, "smtp:", 5)) {
        char ehlo[256];
        snprintf(ehlo, sizeof ehlo, "%.*s", (int)ARG(3).len - 5, ARG(3).s->data + 5);
        const char *err = smtp_starttls(&t->net, ehlo, tmo ? tmo : 10000);
        if (err) { mbedtls_net_free(&t->net); free(t); return phpn_str_cstr(err); }
    }
    mbedtls_ssl_config_defaults(&t->conf, MBEDTLS_SSL_IS_CLIENT, MBEDTLS_SSL_TRANSPORT_STREAM, MBEDTLS_SSL_PRESET_DEFAULT);
    const char *ins = getenv("PHPN_TLS_INSECURE");
    if (ins && *ins == '1') {
        mbedtls_ssl_conf_authmode(&t->conf, MBEDTLS_SSL_VERIFY_NONE);
    } else {
        mbedtls_ssl_conf_authmode(&t->conf, MBEDTLS_SSL_VERIFY_REQUIRED);
        mbedtls_ssl_conf_ca_chain(&t->conf, &cas, NULL);
    }
    mbedtls_ssl_conf_rng(&t->conf, mbedtls_ctr_drbg_random, &drbg);
    mbedtls_ssl_conf_read_timeout(&t->conf, tmo ? tmo : 10000);
    mbedtls_ssl_setup(&t->ssl, &t->conf);
    mbedtls_ssl_set_hostname(&t->ssl, host);
    mbedtls_ssl_set_bio(&t->ssl, &t->net, mbedtls_net_send, NULL, mbedtls_net_recv_timeout);
    while ((rc = mbedtls_ssl_handshake(&t->ssl)) != 0) {
        if (rc != MBEDTLS_ERR_SSL_WANT_READ && rc != MBEDTLS_ERR_SSL_WANT_WRITE) {
            Value e = rc == MBEDTLS_ERR_X509_CERT_VERIFY_FAILED && !ca_count
                ? phpn_str_cstr("TLS: CA certificates not found (PHPN_CA_FILE)") : tls_err("handshake", rc);
            mbedtls_ssl_free(&t->ssl); mbedtls_ssl_config_free(&t->conf); mbedtls_net_free(&t->net); free(t);
            return e;
        }
    }
    for (size_t i = 0; i < n_conns; i++) if (!conns[i]) { conns[i] = t; return phpn_int((int64_t)i + 1); }
    conns = realloc(conns, (n_conns + 1) * sizeof *conns);
    conns[n_conns++] = t;
    return phpn_int((int64_t)n_conns);
}

PHPN_BUILTIN(__tls_write) {
    (void)self_; (void)argc;
    Tls *t = conn_arg(ARG(0));
    Value s = S(ARG(1));
    size_t off = 0;
    LOCK();
    while (off < s.len) {
        int rc = mbedtls_ssl_write(&t->ssl, (const unsigned char *)s.s->data + off, s.len - off);
        if (rc == MBEDTLS_ERR_SSL_WANT_WRITE || rc == MBEDTLS_ERR_SSL_WANT_READ) continue;
        if (rc < 0) { UNLOCK(); return phpn_bool(false); }
        off += (size_t)rc;
    }
    UNLOCK();
    return phpn_int((int64_t)off);
}

/* __tls_read(conn, max) -> string ('' — end) | false */
PHPN_BUILTIN(__tls_read) {
    (void)self_; (void)argc;
    Tls *t = conn_arg(ARG(0));
    int64_t max = phpn_to_int(ARG(1));
    if (max <= 0) max = 65536;
    char *buf = malloc((size_t)max);
    int rc;
    LOCK();
    do { rc = mbedtls_ssl_read(&t->ssl, (unsigned char *)buf, (size_t)max); }
    while (rc == MBEDTLS_ERR_SSL_WANT_READ || rc == MBEDTLS_ERR_SSL_WANT_WRITE);
    UNLOCK();
    Value r;
    if (rc == MBEDTLS_ERR_SSL_PEER_CLOSE_NOTIFY || rc == 0) r = phpn_str("", 0);
    else if (rc < 0) r = phpn_bool(false);
    else r = phpn_str(buf, (size_t)rc);
    free(buf);
    return r;
}

PHPN_BUILTIN(__tls_close) {
    (void)self_; (void)argc;
    int64_t i = phpn_to_int(ARG(0));
    if (i < 1 || (size_t)i > n_conns || !conns[i - 1]) return PHPN_NULL;
    Tls *t = conns[i - 1];
    LOCK();
    mbedtls_ssl_close_notify(&t->ssl);
    mbedtls_ssl_free(&t->ssl);
    mbedtls_ssl_config_free(&t->conf);
    mbedtls_net_free(&t->net);
    UNLOCK();
    free(t);
    conns[i - 1] = NULL;
    return PHPN_NULL;
}

/* ---- async https:// (mod_fetch_thread.c): runs on a worker thread, on a connected non-blocking socket.
 * mbedTLS calls happen under tls_mu; waiting for the socket (WANT_READ/WANT_WRITE) happens outside it. */
typedef struct FetchJob FetchJob;
typedef int (*FetchWait)(FetchJob *job, int fd, int wr);
extern int (*phpn_fetch_tls_hook)(FetchJob *job, int fd, FetchWait wait);
extern void (*phpn_fetch_tls_init)(void);
const char *phpn_fetch_job_host(FetchJob *j);
void phpn_fetch_job_error(FetchJob *j, const char *msg);
void phpn_fetch_job_append(FetchJob *j, const char *p, size_t n);
void phpn_fetch_job_request(FetchJob *j, const char **req, size_t *len);

static void job_err(FetchJob *job, const char *what, int rc) {
    char b[160], m[256];
    mbedtls_strerror(rc, b, sizeof b);
    snprintf(m, sizeof m, "TLS %s: %s", what, b);
    phpn_fetch_job_error(job, rc == MBEDTLS_ERR_X509_CERT_VERIFY_FAILED && !ca_count ? "TLS: CA certificates not found (PHPN_CA_FILE)" : m);
}

static int tls_job(FetchJob *job, int fd, FetchWait wait) {
    mbedtls_net_context net;
    mbedtls_ssl_context ssl;
    mbedtls_ssl_config conf;
    net.fd = fd; /* closed by the caller */
    LOCK();
    mbedtls_ssl_init(&ssl);
    mbedtls_ssl_config_init(&conf);
    mbedtls_ssl_config_defaults(&conf, MBEDTLS_SSL_IS_CLIENT, MBEDTLS_SSL_TRANSPORT_STREAM, MBEDTLS_SSL_PRESET_DEFAULT);
    const char *ins = getenv("PHPN_TLS_INSECURE");
    if (ins && *ins == '1') {
        mbedtls_ssl_conf_authmode(&conf, MBEDTLS_SSL_VERIFY_NONE);
    } else {
        mbedtls_ssl_conf_authmode(&conf, MBEDTLS_SSL_VERIFY_REQUIRED);
        mbedtls_ssl_conf_ca_chain(&conf, &cas, NULL);
    }
    mbedtls_ssl_conf_rng(&conf, mbedtls_ctr_drbg_random, &drbg);
    mbedtls_ssl_setup(&ssl, &conf);
    mbedtls_ssl_set_hostname(&ssl, phpn_fetch_job_host(job));
    mbedtls_ssl_set_bio(&ssl, &net, mbedtls_net_send, mbedtls_net_recv, NULL); /* the socket is non-blocking */
    UNLOCK();
    int rc, result = -1;
    /* handshake */
    for (;;) {
        LOCK(); rc = mbedtls_ssl_handshake(&ssl); UNLOCK();
        if (rc == 0) break;
        if (rc == MBEDTLS_ERR_SSL_WANT_READ || rc == MBEDTLS_ERR_SSL_WANT_WRITE) {
            if (wait(job, fd, rc == MBEDTLS_ERR_SSL_WANT_WRITE)) goto done;
            continue;
        }
        job_err(job, "handshake", rc);
        goto done;
    }
    /* request */
    const char *req = NULL;
    size_t len = 0, off = 0;
    phpn_fetch_job_request(job, &req, &len);
    while (off < len) {
        LOCK(); rc = mbedtls_ssl_write(&ssl, (const unsigned char *)req + off, len - off); UNLOCK();
        if (rc == MBEDTLS_ERR_SSL_WANT_READ || rc == MBEDTLS_ERR_SSL_WANT_WRITE) {
            if (wait(job, fd, rc == MBEDTLS_ERR_SSL_WANT_WRITE)) goto done;
            continue;
        }
        if (rc < 0) { job_err(job, "write", rc); goto done; }
        off += (size_t)rc;
    }
    /* response: until the server closes the connection (HTTP/1.0) */
    unsigned char buf[16384];
    for (;;) {
        LOCK(); rc = mbedtls_ssl_read(&ssl, buf, sizeof buf); UNLOCK();
        if (rc > 0) { phpn_fetch_job_append(job, (const char *)buf, (size_t)rc); continue; }
        if (rc == 0 || rc == MBEDTLS_ERR_SSL_PEER_CLOSE_NOTIFY) break;
        if (rc == MBEDTLS_ERR_SSL_WANT_READ || rc == MBEDTLS_ERR_SSL_WANT_WRITE) {
            if (wait(job, fd, rc == MBEDTLS_ERR_SSL_WANT_WRITE)) goto done;
            continue;
        }
#ifdef MBEDTLS_ERR_SSL_RECEIVED_NEW_SESSION_TICKET
        if (rc == MBEDTLS_ERR_SSL_RECEIVED_NEW_SESSION_TICKET) continue; /* TLS 1.3 */
#endif
        if (rc == MBEDTLS_ERR_NET_CONN_RESET) break; /* some servers close without close_notify */
        job_err(job, "read", rc);
        goto done;
    }
    result = 0;
done:
    LOCK();
    mbedtls_ssl_free(&ssl);
    mbedtls_ssl_config_free(&conf);
    UNLOCK();
    return result;
}

static void tls_job_init(void) {
    LOCK();
    load_cas();
    UNLOCK();
}

__attribute__((constructor)) static void tls_register_async(void) {
    phpn_fetch_tls_hook = tls_job;
    phpn_fetch_tls_init = tls_job_init;
}
