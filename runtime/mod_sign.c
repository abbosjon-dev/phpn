/* phpn module: digital signatures for JWTs (lib/Jwt.php: RS256 for FCM's OAuth2 token, ES256 for APNs).
 *   __phpn_sign(hash, pem_private_key, data)        -> signature (RSA: PKCS#1 v1.5; EC: DER ECDSA-Sig-Value)
 *   __phpn_verify(hash, pem_key, data, signature)   -> bool (a public key, or a private key's public half)
 * Web Push (lib/Push.php, RFC 8291 aes128gcm + VAPID) also needs raw P-256 keys, ECDH and AES-GCM:
 *   __phpn_p256(priv = '')                          -> priv (32 bytes) . public key (65 bytes, uncompressed point);
 *                                                      a new key pair without priv
 *   __phpn_ecdh(priv32, peer_public65)              -> the shared secret (the x coordinate, 32 bytes)
 *   __phpn_aes_gcm(encrypt, key16|32, iv12, data)   -> encrypt: ciphertext . tag (16); decrypt: plaintext | false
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
PHPN_BUILTIN(__phpn_p256) {
    (void)self_; (void)argc; (void)argv;
    phpn_throwf(err_class(), "P-256 keys (Web Push) are not available in this build (needs mbedTLS or OpenSSL)");
}
PHPN_BUILTIN(__phpn_ecdh) {
    (void)self_; (void)argc; (void)argv;
    phpn_throwf(err_class(), "ECDH (Web Push) is not available in this build (needs mbedTLS or OpenSSL)");
}
PHPN_BUILTIN(__phpn_aes_gcm) {
    (void)self_; (void)argc; (void)argv;
    phpn_throwf(err_class(), "AES-GCM (Web Push) is not available in this build (needs mbedTLS or OpenSSL)");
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

/* Web Push: raw P-256 with the (not deprecated) EC_GROUP / EC_POINT / BIGNUM functions, AES-GCM with EVP */
#include <openssl/bn.h>
#include <openssl/ec.h>
#include <openssl/obj_mac.h>
#include <openssl/rand.h>

PHPN_BUILTIN(__phpn_p256) {
    (void)self_;
    Value priv = argc > 0 ? S(ARG(0)) : phpn_str("", 0);
    if (priv.len != 0 && priv.len != 32) phpn_throwf(err_class(), "a P-256 private key is 32 bytes");
    EC_GROUP *g = EC_GROUP_new_by_curve_name(NID_X9_62_prime256v1);
    BIGNUM *d = BN_new();
    EC_POINT *q = g ? EC_POINT_new(g) : NULL;
    unsigned char out[97];
    bool ok = g && d && q;
    if (ok && priv.len) {
        ok = BN_bin2bn((const unsigned char *)phpn_sdata(priv), 32, d) != NULL && !BN_is_zero(d)
            && BN_cmp(d, EC_GROUP_get0_order(g)) < 0;
    } else if (ok) {
        do ok = BN_rand_range(d, EC_GROUP_get0_order(g)) == 1; while (ok && BN_is_zero(d));
    }
    ok = ok && EC_POINT_mul(g, q, d, NULL, NULL, NULL) == 1 && BN_bn2binpad(d, out, 32) == 32
        && EC_POINT_point2oct(g, q, POINT_CONVERSION_UNCOMPRESSED, out + 32, 65, NULL) == 65;
    EC_POINT_free(q);
    BN_clear_free(d);
    EC_GROUP_free(g);
    ERR_clear_error();
    if (!ok) phpn_throwf(err_class(), "invalid P-256 private key");
    return phpn_str((const char *)out, 97);
}

PHPN_BUILTIN(__phpn_ecdh) {
    (void)self_; (void)argc;
    Value priv = S(ARG(0)), peer = S(ARG(1));
    if (priv.len != 32 || peer.len != 65) phpn_throwf(err_class(), "ECDH needs a 32-byte private key and a 65-byte public key");
    EC_GROUP *g = EC_GROUP_new_by_curve_name(NID_X9_62_prime256v1);
    BIGNUM *d = BN_bin2bn((const unsigned char *)phpn_sdata(priv), 32, NULL);
    EC_POINT *p = g ? EC_POINT_new(g) : NULL, *r = g ? EC_POINT_new(g) : NULL;
    unsigned char pt[65];
    /* oct2point checks that the point is on the curve */
    bool ok = g && d && p && r && EC_POINT_oct2point(g, p, (const unsigned char *)phpn_sdata(peer), 65, NULL) == 1
        && EC_POINT_mul(g, r, NULL, p, d, NULL) == 1 && !EC_POINT_is_at_infinity(g, r)
        && EC_POINT_point2oct(g, r, POINT_CONVERSION_UNCOMPRESSED, pt, 65, NULL) == 65;
    EC_POINT_free(p);
    EC_POINT_free(r);
    BN_clear_free(d);
    EC_GROUP_free(g);
    ERR_clear_error();
    if (!ok) phpn_throwf(err_class(), "ECDH failed: invalid public key");
    return phpn_str((const char *)pt + 1, 32);
}

PHPN_BUILTIN(__phpn_aes_gcm) {
    (void)self_; (void)argc;
    bool enc = phpn_truthy(ARG(0));
    Value key = S(ARG(1)), iv = S(ARG(2)), data = S(ARG(3));
    if ((key.len != 16 && key.len != 32) || iv.len != 12) phpn_throwf(err_class(), "AES-GCM needs a 16- or 32-byte key and a 12-byte IV");
    if (!enc && data.len < 16) return phpn_bool(false);
    size_t n = enc ? data.len : data.len - 16;
    unsigned char *out = malloc(n + 16 + 1);
    if (!out) phpn_throwf(err_class(), "out of memory");
    EVP_CIPHER_CTX *c = EVP_CIPHER_CTX_new();
    const unsigned char *in = (const unsigned char *)phpn_sdata(data);
    int len = 0, fin = 0;
    bool ok = c && (enc ? EVP_EncryptInit_ex : EVP_DecryptInit_ex)(c, key.len == 16 ? EVP_aes_128_gcm() : EVP_aes_256_gcm(), NULL,
                                                                    (const unsigned char *)phpn_sdata(key), (const unsigned char *)phpn_sdata(iv)) == 1;
    if (ok && enc) {
        ok = EVP_EncryptUpdate(c, out, &len, in, (int)n) == 1 && EVP_EncryptFinal_ex(c, out + len, &fin) == 1
            && EVP_CIPHER_CTX_ctrl(c, EVP_CTRL_GCM_GET_TAG, 16, out + n) == 1;
    } else if (ok) {
        ok = EVP_DecryptUpdate(c, out, &len, in, (int)n) == 1
            && EVP_CIPHER_CTX_ctrl(c, EVP_CTRL_GCM_SET_TAG, 16, (void *)(in + n)) == 1
            && EVP_DecryptFinal_ex(c, out + len, &fin) == 1;
    }
    EVP_CIPHER_CTX_free(c);
    ERR_clear_error();
    Value r = ok ? phpn_str((const char *)out, enc ? n + 16 : n) : phpn_bool(false);
    free(out);
    if (!ok && enc) phpn_throwf(err_class(), "AES-GCM encryption failed");
    return r;
}

#else /* mbedTLS */

#include <pthread.h>
#include <mbedtls/ctr_drbg.h>
#include <mbedtls/ecdh.h>
#include <mbedtls/ecp.h>
#include <mbedtls/entropy.h>
#include <mbedtls/gcm.h>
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

/* Web Push: raw P-256 keys, ECDH, AES-GCM */
PHPN_BUILTIN(__phpn_p256) {
    (void)self_;
    Value priv = argc > 0 ? S(ARG(0)) : phpn_str("", 0);
    if (priv.len != 0 && priv.len != 32) phpn_throwf(err_class(), "a P-256 private key is 32 bytes");
    mbedtls_ecp_group grp;
    mbedtls_mpi d;
    mbedtls_ecp_point q;
    unsigned char out[97];
    size_t olen = 0;
    pthread_mutex_lock(&sign_mu);
    init_rng();
    mbedtls_ecp_group_init(&grp);
    mbedtls_mpi_init(&d);
    mbedtls_ecp_point_init(&q);
    int r = mbedtls_ecp_group_load(&grp, MBEDTLS_ECP_DP_SECP256R1);
    if (r == 0 && priv.len) {
        r = mbedtls_mpi_read_binary(&d, (const unsigned char *)phpn_sdata(priv), 32);
        if (r == 0) r = mbedtls_ecp_check_privkey(&grp, &d);
    } else if (r == 0) {
        r = mbedtls_ecp_gen_privkey(&grp, &d, mbedtls_ctr_drbg_random, &drbg);
    }
    if (r == 0) r = mbedtls_ecp_mul(&grp, &q, &d, &grp.G, mbedtls_ctr_drbg_random, &drbg);
    if (r == 0) r = mbedtls_mpi_write_binary(&d, out, 32);
    if (r == 0) r = mbedtls_ecp_point_write_binary(&grp, &q, MBEDTLS_ECP_PF_UNCOMPRESSED, &olen, out + 32, 65);
    mbedtls_ecp_point_free(&q);
    mbedtls_mpi_free(&d);
    mbedtls_ecp_group_free(&grp);
    pthread_mutex_unlock(&sign_mu);
    if (r != 0 || olen != 65) phpn_throwf(err_class(), "invalid P-256 private key");
    return phpn_str((const char *)out, 97);
}

PHPN_BUILTIN(__phpn_ecdh) {
    (void)self_; (void)argc;
    Value priv = S(ARG(0)), peer = S(ARG(1));
    if (priv.len != 32 || peer.len != 65) phpn_throwf(err_class(), "ECDH needs a 32-byte private key and a 65-byte public key");
    mbedtls_ecp_group grp;
    mbedtls_mpi d, z;
    mbedtls_ecp_point p;
    unsigned char out[32];
    pthread_mutex_lock(&sign_mu);
    init_rng();
    mbedtls_ecp_group_init(&grp);
    mbedtls_mpi_init(&d);
    mbedtls_mpi_init(&z);
    mbedtls_ecp_point_init(&p);
    int r = mbedtls_ecp_group_load(&grp, MBEDTLS_ECP_DP_SECP256R1);
    if (r == 0) r = mbedtls_mpi_read_binary(&d, (const unsigned char *)phpn_sdata(priv), 32);
    if (r == 0) r = mbedtls_ecp_point_read_binary(&grp, &p, (const unsigned char *)phpn_sdata(peer), 65);
    if (r == 0) r = mbedtls_ecp_check_pubkey(&grp, &p);
    if (r == 0) r = mbedtls_ecdh_compute_shared(&grp, &z, &p, &d, mbedtls_ctr_drbg_random, &drbg);
    if (r == 0) r = mbedtls_mpi_write_binary(&z, out, 32);
    mbedtls_ecp_point_free(&p);
    mbedtls_mpi_free(&z);
    mbedtls_mpi_free(&d);
    mbedtls_ecp_group_free(&grp);
    pthread_mutex_unlock(&sign_mu);
    if (r != 0) phpn_throwf(err_class(), "ECDH failed: invalid public key");
    return phpn_str((const char *)out, 32);
}

PHPN_BUILTIN(__phpn_aes_gcm) {
    (void)self_; (void)argc;
    bool enc = phpn_truthy(ARG(0));
    Value key = S(ARG(1)), iv = S(ARG(2)), data = S(ARG(3));
    if ((key.len != 16 && key.len != 32) || iv.len != 12) phpn_throwf(err_class(), "AES-GCM needs a 16- or 32-byte key and a 12-byte IV");
    if (!enc && data.len < 16) return phpn_bool(false);
    size_t n = enc ? data.len : data.len - 16;
    unsigned char *out = malloc(n + 16 + 1);
    if (!out) phpn_throwf(err_class(), "out of memory");
    const unsigned char *in = (const unsigned char *)phpn_sdata(data);
    mbedtls_gcm_context g;
    mbedtls_gcm_init(&g);
    int r = mbedtls_gcm_setkey(&g, MBEDTLS_CIPHER_ID_AES, (const unsigned char *)phpn_sdata(key), (unsigned)key.len * 8);
    if (r == 0 && enc) {
        r = mbedtls_gcm_crypt_and_tag(&g, MBEDTLS_GCM_ENCRYPT, n, (const unsigned char *)phpn_sdata(iv), 12, NULL, 0, in, out, 16, out + n);
    } else if (r == 0) {
        r = mbedtls_gcm_auth_decrypt(&g, n, (const unsigned char *)phpn_sdata(iv), 12, NULL, 0, in + n, 16, in, out);
    }
    mbedtls_gcm_free(&g);
    Value v = r == 0 ? phpn_str((const char *)out, enc ? n + 16 : n) : phpn_bool(false);
    free(out);
    if (r != 0 && enc) phpn_throwf(err_class(), "AES-GCM encryption failed");
    return v;
}

#endif
