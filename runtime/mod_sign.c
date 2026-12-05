/* phpn module: digital signatures for JWTs (lib/Jwt.php: RS256 for FCM's OAuth2 token, ES256 for APNs).
 *   __phpn_sign(hash, pem_private_key, data)        -> signature (RSA: PKCS#1 v1.5; EC: DER ECDSA-Sig-Value)
 *   __phpn_verify(hash, pem_key, data, signature)   -> bool (a public key, or a private key's public half)
 * hash: sha256 | sha384 | sha512. Backends: mbedTLS (the prebuilt library the tls module uses — Android, Windows,
 * native when ~/.cache/phpn/native/mbedtls exists), OpenSSL's libcrypto (native, -DPHPN_SIGN_OPENSSL) or none
 * (-DPHPN_SIGN_NONE: web, iOS, targets without mbedTLS — the functions throw). */
#include "phpn.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

#if defined(__EMSCRIPTEN__) || defined(PHPN_IOS)
#ifndef PHPN_SIGN_NONE
#define PHPN_SIGN_NONE 1
#endif
#endif

static PClass *err_class(void) {
    PClass *c = phpn_class_lookup("RuntimeException", 16, false);
    return c ? c : &cls_Exception;
}

/* a NUL-terminated copy (PEM parsers want the terminator) */
__attribute__((unused)) static char *dup0(Value v, size_t *len) {
    v = S(v);
    char *p = malloc(v.len + 1);
    if (!p) phpn_throwf(err_class(), "out of memory");
    memcpy(p, phpn_sdata(v), v.len);
    p[v.len] = 0;
    if (len) *len = v.len;
    return p;
}

#if defined(PHPN_SIGN_NONE)

PHPN_BUILTIN(__phpn_sign) {
    (void)self_; (void)argc; (void)argv;
    phpn_throwf(err_class(), "RSA/ECDSA signing is not available in this build: it needs mbedTLS for the target "
                             "(PHPN_TARGET=<target> tools/build-mbedtls.sh <mbedtls-source>)");
}
PHPN_BUILTIN(__phpn_verify) {
    (void)self_; (void)argc; (void)argv;
    phpn_throwf(err_class(), "RSA/ECDSA verification is not available in this build (needs mbedTLS for the target)");
}

#elif defined(PHPN_SIGN_OPENSSL)

#include <openssl/err.h>
#include <openssl/evp.h>
#include <openssl/pem.h>

static const EVP_MD *md_of(Value h) {
    h = S(h);
    const char *s = phpn_sdata(h);
    if (h.len == 6 && !memcmp(s, "sha256", 6)) return EVP_sha256();
    if (h.len == 6 && !memcmp(s, "sha384", 6)) return EVP_sha384();
    if (h.len == 6 && !memcmp(s, "sha512", 6)) return EVP_sha512();
    phpn_throwf(err_class(), "unsupported hash for signing: %.*s (sha256, sha384, sha512)", (int)h.len, s);
}

static EVP_PKEY *load_key(Value pem, bool private_key) {
    size_t n;
    char *p = dup0(pem, &n);
    BIO *b = BIO_new_mem_buf(p, (int)n);
    EVP_PKEY *k = private_key ? PEM_read_bio_PrivateKey(b, NULL, NULL, NULL) : PEM_read_bio_PUBKEY(b, NULL, NULL, NULL);
    if (!k && !private_key) { /* a private key also verifies */
        BIO_free(b);
        b = BIO_new_mem_buf(p, (int)n);
        k = PEM_read_bio_PrivateKey(b, NULL, NULL, NULL);
    }
    BIO_free(b);
    free(p);
    if (!k) {
        char buf[256];
        ERR_error_string_n(ERR_get_error(), buf, sizeof buf);
        phpn_throwf(err_class(), "cannot read the %s key (PEM): %s", private_key ? "private" : "public", buf);
    }
    return k;
}

PHPN_BUILTIN(__phpn_sign) {
    (void)self_; (void)argc;
    const EVP_MD *md = md_of(ARG(0));
    EVP_PKEY *k = load_key(ARG(1), true);
    Value data = S(ARG(2));
    EVP_MD_CTX *ctx = EVP_MD_CTX_new();
    size_t n = 0;
    Value out = PHPN_NULL;
    bool ok = ctx && EVP_DigestSignInit(ctx, NULL, md, NULL, k) == 1
        && EVP_DigestSign(ctx, NULL, &n, (const unsigned char *)phpn_sdata(data), data.len) == 1;
    if (ok) {
        unsigned char *sig = malloc(n);
        ok = sig && EVP_DigestSign(ctx, sig, &n, (const unsigned char *)phpn_sdata(data), data.len) == 1;
        if (ok) out = phpn_str((const char *)sig, n);
        free(sig);
    }
    EVP_MD_CTX_free(ctx);
    EVP_PKEY_free(k);
    if (!ok) phpn_throwf(err_class(), "signing failed");
    return out;
}

PHPN_BUILTIN(__phpn_verify) {
    (void)self_; (void)argc;
    const EVP_MD *md = md_of(ARG(0));
    EVP_PKEY *k = load_key(ARG(1), false);
    Value data = S(ARG(2)), sig = S(ARG(3));
    EVP_MD_CTX *ctx = EVP_MD_CTX_new();
    bool ok = ctx && EVP_DigestVerifyInit(ctx, NULL, md, NULL, k) == 1
        && EVP_DigestVerify(ctx, (const unsigned char *)phpn_sdata(sig), sig.len,
                            (const unsigned char *)phpn_sdata(data), data.len) == 1;
    EVP_MD_CTX_free(ctx);
    EVP_PKEY_free(k);
    ERR_clear_error();
    return phpn_bool(ok);
}

#else /* mbedTLS */

#include <pthread.h>
#include <mbedtls/ctr_drbg.h>
#include <mbedtls/entropy.h>
#include <mbedtls/error.h>
#include <mbedtls/md.h>
#include <mbedtls/pk.h>
#include <psa/crypto.h>

/* mbedTLS is built without MBEDTLS_THREADING_C: our calls are serialized (the DRBG is shared) */
static pthread_mutex_t sign_mu = PTHREAD_MUTEX_INITIALIZER;
static mbedtls_entropy_context entropy;
static mbedtls_ctr_drbg_context drbg;
static bool ready;

static void init_rng(void) {
    if (ready) return;
    psa_crypto_init();
    mbedtls_entropy_init(&entropy);
    mbedtls_ctr_drbg_init(&drbg);
    mbedtls_ctr_drbg_seed(&drbg, mbedtls_entropy_func, &entropy, (const unsigned char *)"phpn-sign", 9);
    ready = true;
}

static mbedtls_md_type_t md_of(Value h, size_t *hlen) {
    h = S(h);
    const char *s = phpn_sdata(h);
    if (h.len == 6 && !memcmp(s, "sha256", 6)) { *hlen = 32; return MBEDTLS_MD_SHA256; }
    if (h.len == 6 && !memcmp(s, "sha384", 6)) { *hlen = 48; return MBEDTLS_MD_SHA384; }
    if (h.len == 6 && !memcmp(s, "sha512", 6)) { *hlen = 64; return MBEDTLS_MD_SHA512; }
    phpn_throwf(err_class(), "unsupported hash for signing: %.*s (sha256, sha384, sha512)", (int)h.len, s);
}

/* hash, parse the key; on failure an error message in err */
static int prepare(Value hname, Value pem, Value data, bool private_key, mbedtls_pk_context *pk, unsigned char *hash,
                   mbedtls_md_type_t *md, char *err, size_t errn) {
    size_t hlen;
    *md = md_of(hname, &hlen);
    data = S(data);
    int r = mbedtls_md(mbedtls_md_info_from_type(*md), (const unsigned char *)phpn_sdata(data), data.len, hash);
    if (r != 0) { snprintf(err, errn, "hashing failed"); return r; }
    size_t n;
    char *p = dup0(pem, &n);
    mbedtls_pk_init(pk);
    if (private_key) {
        r = mbedtls_pk_parse_key(pk, (const unsigned char *)p, n + 1, NULL, 0, mbedtls_ctr_drbg_random, &drbg);
    } else {
        r = mbedtls_pk_parse_public_key(pk, (const unsigned char *)p, n + 1);
        if (r != 0) {
            mbedtls_pk_free(pk);
            mbedtls_pk_init(pk);
            r = mbedtls_pk_parse_key(pk, (const unsigned char *)p, n + 1, NULL, 0, mbedtls_ctr_drbg_random, &drbg);
        }
    }
    free(p);
    if (r != 0) {
        char buf[160];
        mbedtls_strerror(r, buf, sizeof buf);
        snprintf(err, errn, "cannot read the %s key (PEM): %s", private_key ? "private" : "public", buf);
        mbedtls_pk_free(pk);
    }
    return r;
}

PHPN_BUILTIN(__phpn_sign) {
    (void)self_; (void)argc;
    mbedtls_pk_context pk;
    unsigned char hash[64];
    unsigned char sig[MBEDTLS_PK_SIGNATURE_MAX_SIZE];
    size_t slen = 0;
    mbedtls_md_type_t md;
    char err[256] = "";
    pthread_mutex_lock(&sign_mu);
    init_rng();
    int r = prepare(ARG(0), ARG(1), ARG(2), true, &pk, hash, &md, err, sizeof err);
    if (r == 0) {
        r = mbedtls_pk_sign(&pk, md, hash, 0, sig, sizeof sig, &slen, mbedtls_ctr_drbg_random, &drbg);
        if (r != 0) {
            char buf[160];
            mbedtls_strerror(r, buf, sizeof buf);
            snprintf(err, sizeof err, "signing failed: %s", buf);
        }
        mbedtls_pk_free(&pk);
    }
    pthread_mutex_unlock(&sign_mu);
    if (r != 0) phpn_throwf(err_class(), "%s", err);
    return phpn_str((const char *)sig, slen);
}

PHPN_BUILTIN(__phpn_verify) {
    (void)self_; (void)argc;
    mbedtls_pk_context pk;
    unsigned char hash[64];
    mbedtls_md_type_t md;
    char err[256] = "";
    Value sig = S(ARG(3));
    pthread_mutex_lock(&sign_mu);
    init_rng();
    int r = prepare(ARG(0), ARG(1), ARG(2), false, &pk, hash, &md, err, sizeof err);
    bool ok = false;
    if (r == 0) {
        ok = mbedtls_pk_verify(&pk, md, hash, 0, (const unsigned char *)phpn_sdata(sig), sig.len) == 0;
        mbedtls_pk_free(&pk);
    }
    pthread_mutex_unlock(&sign_mu);
    if (r != 0) phpn_throwf(err_class(), "%s", err);
    return phpn_bool(ok);
}

#endif
