/* phpn module: TLS client (mbedTLS) — https:// transport for the http() client (Android, Windows; optional on native).
 * Certificate verification is enabled: the CA list comes from PHPN_CA_FILE, system files, the Android cacerts folder
 * or the Windows "ROOT" store. PHPN_TLS_INSECURE=1 — no verification (testing only). */
#include "phpn.h"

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

/* __tls_connect(host, port, timeout) -> int (connection) | string (error message) */
PHPN_BUILTIN(__tls_connect) {
    (void)self_; (void)argc;
    load_cas();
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
    while (off < s.len) {
        int rc = mbedtls_ssl_write(&t->ssl, (const unsigned char *)s.s->data + off, s.len - off);
        if (rc == MBEDTLS_ERR_SSL_WANT_WRITE || rc == MBEDTLS_ERR_SSL_WANT_READ) continue;
        if (rc < 0) return phpn_bool(false);
        off += (size_t)rc;
    }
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
    do { rc = mbedtls_ssl_read(&t->ssl, (unsigned char *)buf, (size_t)max); }
    while (rc == MBEDTLS_ERR_SSL_WANT_READ || rc == MBEDTLS_ERR_SSL_WANT_WRITE);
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
    mbedtls_ssl_close_notify(&t->ssl);
    mbedtls_ssl_free(&t->ssl);
    mbedtls_ssl_config_free(&t->conf);
    mbedtls_net_free(&t->net);
    free(t);
    conns[i - 1] = NULL;
    return PHPN_NULL;
}
