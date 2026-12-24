/* phpn module crypto: the symmetric primitives behind ext/sodium (lib/sodium.php) and openssl_encrypt() /
 * openssl_decrypt() (lib/openssl.php), in portable C so that every target has them (native, Windows, web, Android,
 * iOS) without libsodium or OpenSSL:
 *   ChaCha20, HChaCha20, XSalsa20 (Salsa20 + HSalsa20), Poly1305 (the 26-bit "donna" arithmetic)
 *   AES-128/192/256 (ECB, CBC with PKCS#7, CTR, GCM). On x86-64 CPUs with AES-NI the block function uses it; the
 *   portable code looks S-box bytes up with a scan of the whole table (no secret-dependent memory addresses) and
 *   GHASH multiplies bit by bit with masks, so neither leaks timing through the cache.
 *
 *   __aead(kind, encrypt, key, nonce, data, ad)   kind: 'xchacha20poly1305_ietf' | 'chacha20poly1305_ietf' |
 *                                                 'chacha20poly1305' | 'aes256gcm'
 *                                                 -> ciphertext . tag (16) | plaintext | false (forged / short)
 *   __secretbox(encrypt, key, nonce, data)        XSalsa20-Poly1305: tag (16) . ciphertext | plaintext | false
 *   __stream(kind, data, nonce, key, counter)     kind 'xchacha20' | 'xsalsa20': data XOR keystream (from block
 *                                                 counter)
 *   __aes(mode, encrypt, key, iv, data, pad)      mode 'ecb' | 'cbc' | 'ctr'; pad: PKCS#7 (ecb, cbc) -> string | false
 *   __aes_gcm(encrypt, key, iv, data, aad, tag)   encrypt: ciphertext . tag (16); decrypt: tag (1..16 bytes) is
 *                                                 checked -> plaintext | false
 * Lengths and arguments are checked by the PHP side. The test vectors are in tests/cases/89_crypto_*.php. */
#include "phpn.h"

#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define U8(v) ((const uint8_t *)phpn_sdata(v))

static uint32_t le32(const uint8_t *p) { return (uint32_t)p[0] | (uint32_t)p[1] << 8 | (uint32_t)p[2] << 16 | (uint32_t)p[3] << 24; }
static void st32(uint8_t *p, uint32_t v) { p[0] = (uint8_t)v; p[1] = (uint8_t)(v >> 8); p[2] = (uint8_t)(v >> 16); p[3] = (uint8_t)(v >> 24); }
static void st64(uint8_t *p, uint64_t v) { st32(p, (uint32_t)v); st32(p + 4, (uint32_t)(v >> 32)); }
#define ROTL32(x, n) (((x) << (n)) | ((x) >> (32 - (n))))

/* equal in constant time */
static int ct_eq(const uint8_t *a, const uint8_t *b, size_t n) {
    volatile uint8_t d = 0;
    for (size_t i = 0; i < n; i++) d |= a[i] ^ b[i];
    return d == 0;
}

static void wipe(void *p, size_t n) {
    volatile uint8_t *v = p;
    while (n--) *v++ = 0;
}

/* ===================== ChaCha20 / HChaCha20 ===================== */

#define QR(a, b, c, d) \
    a += b; d ^= a; d = ROTL32(d, 16); c += d; b ^= c; b = ROTL32(b, 12); \
    a += b; d ^= a; d = ROTL32(d, 8); c += d; b ^= c; b = ROTL32(b, 7)

static void chacha_rounds(uint32_t x[16]) {
    for (int i = 0; i < 10; i++) {
        QR(x[0], x[4], x[8], x[12]); QR(x[1], x[5], x[9], x[13]); QR(x[2], x[6], x[10], x[14]); QR(x[3], x[7], x[11], x[15]);
        QR(x[0], x[5], x[10], x[15]); QR(x[1], x[6], x[11], x[12]); QR(x[2], x[7], x[8], x[13]); QR(x[3], x[4], x[9], x[14]);
    }
}

static void chacha_init(uint32_t st[16], const uint8_t key[32]) {
    st[0] = 0x61707865; st[1] = 0x3320646e; st[2] = 0x79622d32; st[3] = 0x6b206574;
    for (int i = 0; i < 8; i++) st[4 + i] = le32(key + 4 * i);
}

/* HChaCha20(key, 16-byte input) -> 32-byte subkey (XChaCha20) */
static void hchacha20(uint8_t out[32], const uint8_t key[32], const uint8_t in[16]) {
    uint32_t x[16];
    chacha_init(x, key);
    for (int i = 0; i < 4; i++) x[12 + i] = le32(in + 4 * i);
    chacha_rounds(x);
    for (int i = 0; i < 4; i++) { st32(out + 4 * i, x[i]); st32(out + 16 + 4 * i, x[12 + i]); }
    wipe(x, sizeof x);
}

/* ChaCha20 XOR: nonce 12 bytes (IETF, 32-bit counter) or 8 bytes (original, 64-bit counter) */
static void chacha20_xor(uint8_t *out, const uint8_t *in, size_t n, const uint8_t key[32], const uint8_t *nonce, size_t nlen, uint64_t counter) {
    uint32_t st[16], x[16];
    uint8_t ks[64];
    chacha_init(st, key);
    while (n > 0) {
        if (nlen == 12) {
            st[12] = (uint32_t)counter;
            st[13] = le32(nonce); st[14] = le32(nonce + 4); st[15] = le32(nonce + 8);
        } else {
            st[12] = (uint32_t)counter; st[13] = (uint32_t)(counter >> 32);
            st[14] = le32(nonce); st[15] = le32(nonce + 4);
        }
        memcpy(x, st, sizeof x);
        chacha_rounds(x);
        for (int i = 0; i < 16; i++) st32(ks + 4 * i, x[i] + st[i]);
        size_t k = n < 64 ? n : 64;
        for (size_t i = 0; i < k; i++) out[i] = in[i] ^ ks[i];
        out += k; in += k; n -= k;
        counter++;
    }
    wipe(st, sizeof st); wipe(x, sizeof x); wipe(ks, sizeof ks);
}

/* ===================== Salsa20 / HSalsa20 ===================== */

static void salsa_rounds(uint32_t x[16]) {
    for (int i = 0; i < 10; i++) {
        x[4] ^= ROTL32(x[0] + x[12], 7); x[8] ^= ROTL32(x[4] + x[0], 9); x[12] ^= ROTL32(x[8] + x[4], 13); x[0] ^= ROTL32(x[12] + x[8], 18);
        x[9] ^= ROTL32(x[5] + x[1], 7); x[13] ^= ROTL32(x[9] + x[5], 9); x[1] ^= ROTL32(x[13] + x[9], 13); x[5] ^= ROTL32(x[1] + x[13], 18);
        x[14] ^= ROTL32(x[10] + x[6], 7); x[2] ^= ROTL32(x[14] + x[10], 9); x[6] ^= ROTL32(x[2] + x[14], 13); x[10] ^= ROTL32(x[6] + x[2], 18);
        x[3] ^= ROTL32(x[15] + x[11], 7); x[7] ^= ROTL32(x[3] + x[15], 9); x[11] ^= ROTL32(x[7] + x[3], 13); x[15] ^= ROTL32(x[11] + x[7], 18);
        x[1] ^= ROTL32(x[0] + x[3], 7); x[2] ^= ROTL32(x[1] + x[0], 9); x[3] ^= ROTL32(x[2] + x[1], 13); x[0] ^= ROTL32(x[3] + x[2], 18);
        x[6] ^= ROTL32(x[5] + x[4], 7); x[7] ^= ROTL32(x[6] + x[5], 9); x[4] ^= ROTL32(x[7] + x[6], 13); x[5] ^= ROTL32(x[4] + x[7], 18);
        x[11] ^= ROTL32(x[10] + x[9], 7); x[8] ^= ROTL32(x[11] + x[10], 9); x[9] ^= ROTL32(x[8] + x[11], 13); x[10] ^= ROTL32(x[9] + x[8], 18);
        x[12] ^= ROTL32(x[15] + x[14], 7); x[13] ^= ROTL32(x[12] + x[15], 9); x[14] ^= ROTL32(x[13] + x[12], 13); x[15] ^= ROTL32(x[14] + x[13], 18);
    }
}

static void salsa_init(uint32_t x[16], const uint8_t key[32], const uint8_t in[16]) {
    x[0] = 0x61707865; x[5] = 0x3320646e; x[10] = 0x79622d32; x[15] = 0x6b206574;
    for (int i = 0; i < 4; i++) {
        x[1 + i] = le32(key + 4 * i);
        x[11 + i] = le32(key + 16 + 4 * i);
        x[6 + i] = le32(in + 4 * i);
    }
}

static void hsalsa20(uint8_t out[32], const uint8_t key[32], const uint8_t in[16]) {
    uint32_t x[16];
    salsa_init(x, key, in);
    salsa_rounds(x);
    static const int idx[8] = {0, 5, 10, 15, 6, 7, 8, 9};
    for (int i = 0; i < 8; i++) st32(out + 4 * i, x[idx[i]]);
    wipe(x, sizeof x);
}

/* Salsa20 XOR with an 8-byte nonce, from block `counter` */
static void salsa20_xor(uint8_t *out, const uint8_t *in, size_t n, const uint8_t key[32], const uint8_t nonce[8], uint64_t counter) {
    uint32_t st[16], x[16];
    uint8_t blk[16], ks[64];
    memcpy(blk, nonce, 8);
    while (n > 0) {
        st64(blk + 8, counter);
        salsa_init(st, key, blk);
        memcpy(x, st, sizeof x);
        salsa_rounds(x);
        for (int i = 0; i < 16; i++) st32(ks + 4 * i, x[i] + st[i]);
        size_t k = n < 64 ? n : 64;
        for (size_t i = 0; i < k; i++) out[i] = in[i] ^ ks[i];
        out += k; in += k; n -= k;
        counter++;
    }
    wipe(st, sizeof st); wipe(x, sizeof x); wipe(ks, sizeof ks);
}

/* ===================== Poly1305 ===================== */

typedef struct { uint32_t r[5], h[5], pad[4]; } Poly;

static void poly_blocks(Poly *p, const uint8_t *m, size_t n, uint32_t hibit) {
    uint32_t r0 = p->r[0], r1 = p->r[1], r2 = p->r[2], r3 = p->r[3], r4 = p->r[4];
    uint32_t s1 = r1 * 5, s2 = r2 * 5, s3 = r3 * 5, s4 = r4 * 5;
    uint32_t h0 = p->h[0], h1 = p->h[1], h2 = p->h[2], h3 = p->h[3], h4 = p->h[4];
    while (n >= 16) {
        h0 += le32(m) & 0x3ffffff;
        h1 += (le32(m + 3) >> 2) & 0x3ffffff;
        h2 += (le32(m + 6) >> 4) & 0x3ffffff;
        h3 += (le32(m + 9) >> 6) & 0x3ffffff;
        h4 += (le32(m + 12) >> 8) | hibit;
        uint64_t d0 = (uint64_t)h0 * r0 + (uint64_t)h1 * s4 + (uint64_t)h2 * s3 + (uint64_t)h3 * s2 + (uint64_t)h4 * s1;
        uint64_t d1 = (uint64_t)h0 * r1 + (uint64_t)h1 * r0 + (uint64_t)h2 * s4 + (uint64_t)h3 * s3 + (uint64_t)h4 * s2;
        uint64_t d2 = (uint64_t)h0 * r2 + (uint64_t)h1 * r1 + (uint64_t)h2 * r0 + (uint64_t)h3 * s4 + (uint64_t)h4 * s3;
        uint64_t d3 = (uint64_t)h0 * r3 + (uint64_t)h1 * r2 + (uint64_t)h2 * r1 + (uint64_t)h3 * r0 + (uint64_t)h4 * s4;
        uint64_t d4 = (uint64_t)h0 * r4 + (uint64_t)h1 * r3 + (uint64_t)h2 * r2 + (uint64_t)h3 * r1 + (uint64_t)h4 * r0;
        uint32_t c = (uint32_t)(d0 >> 26); h0 = (uint32_t)d0 & 0x3ffffff;
        d1 += c; c = (uint32_t)(d1 >> 26); h1 = (uint32_t)d1 & 0x3ffffff;
        d2 += c; c = (uint32_t)(d2 >> 26); h2 = (uint32_t)d2 & 0x3ffffff;
        d3 += c; c = (uint32_t)(d3 >> 26); h3 = (uint32_t)d3 & 0x3ffffff;
        d4 += c; c = (uint32_t)(d4 >> 26); h4 = (uint32_t)d4 & 0x3ffffff;
        h0 += c * 5; c = h0 >> 26; h0 &= 0x3ffffff;
        h1 += c;
        m += 16;
        n -= 16;
    }
    p->h[0] = h0; p->h[1] = h1; p->h[2] = h2; p->h[3] = h3; p->h[4] = h4;
}

/* the one-shot Poly1305 MAC of m with a 32-byte one-time key */
static void poly1305(uint8_t mac[16], const uint8_t *m, size_t n, const uint8_t key[32]) {
    Poly p;
    p.r[0] = le32(key) & 0x3ffffff;
    p.r[1] = (le32(key + 3) >> 2) & 0x3ffff03;
    p.r[2] = (le32(key + 6) >> 4) & 0x3ffc0ff;
    p.r[3] = (le32(key + 9) >> 6) & 0x3f03fff;
    p.r[4] = (le32(key + 12) >> 8) & 0x00fffff;
    for (int i = 0; i < 5; i++) p.h[i] = 0;
    for (int i = 0; i < 4; i++) p.pad[i] = le32(key + 16 + 4 * i);
    size_t full = n & ~(size_t)15;
    poly_blocks(&p, m, full, 1u << 24);
    if (n > full) {
        uint8_t last[16] = {0};
        memcpy(last, m + full, n - full);
        last[n - full] = 1;
        poly_blocks(&p, last, 16, 0);
    }
    uint32_t h0 = p.h[0], h1 = p.h[1], h2 = p.h[2], h3 = p.h[3], h4 = p.h[4], c;
    c = h1 >> 26; h1 &= 0x3ffffff;
    h2 += c; c = h2 >> 26; h2 &= 0x3ffffff;
    h3 += c; c = h3 >> 26; h3 &= 0x3ffffff;
    h4 += c; c = h4 >> 26; h4 &= 0x3ffffff;
    h0 += c * 5; c = h0 >> 26; h0 &= 0x3ffffff;
    h1 += c;
    uint32_t g0 = h0 + 5; c = g0 >> 26; g0 &= 0x3ffffff;
    uint32_t g1 = h1 + c; c = g1 >> 26; g1 &= 0x3ffffff;
    uint32_t g2 = h2 + c; c = g2 >> 26; g2 &= 0x3ffffff;
    uint32_t g3 = h3 + c; c = g3 >> 26; g3 &= 0x3ffffff;
    uint32_t g4 = h4 + c - (1u << 26);
    uint32_t mask = (g4 >> 31) - 1; /* all ones when h >= p: take g */
    g0 &= mask; g1 &= mask; g2 &= mask; g3 &= mask; g4 &= mask;
    mask = ~mask;
    h0 = (h0 & mask) | g0; h1 = (h1 & mask) | g1; h2 = (h2 & mask) | g2; h3 = (h3 & mask) | g3; h4 = (h4 & mask) | g4;
    h0 = h0 | (h1 << 26);
    h1 = (h1 >> 6) | (h2 << 20);
    h2 = (h2 >> 12) | (h3 << 14);
    h3 = (h3 >> 18) | (h4 << 8);
    uint64_t f = (uint64_t)h0 + p.pad[0]; st32(mac, (uint32_t)f);
    f = (uint64_t)h1 + p.pad[1] + (f >> 32); st32(mac + 4, (uint32_t)f);
    f = (uint64_t)h2 + p.pad[2] + (f >> 32); st32(mac + 8, (uint32_t)f);
    f = (uint64_t)h3 + p.pad[3] + (f >> 32); st32(mac + 12, (uint32_t)f);
    wipe(&p, sizeof p);
}

/* the MAC input of the ChaCha20-Poly1305 constructions: IETF (RFC 8439) pads ad and ciphertext to 16 bytes, the
 * original libsodium construction does not and puts each length right after its part */
static void aead_mac(uint8_t tag[16], const uint8_t polykey[32], const uint8_t *ad, size_t adlen, const uint8_t *ct, size_t ctlen, int ietf) {
    size_t pad1 = ietf ? (16 - adlen % 16) % 16 : 0, pad2 = ietf ? (16 - ctlen % 16) % 16 : 0;
    size_t total = adlen + pad1 + ctlen + pad2 + 16;
    uint8_t *buf = calloc(1, total), *p = buf;
    if (!buf) phpn_throwf(&cls_Error, "out of memory");
    memcpy(p, ad, adlen); p += adlen + pad1;
    if (!ietf) { st64(p, adlen); p += 8; }
    memcpy(p, ct, ctlen); p += ctlen + pad2;
    if (ietf) { st64(p, adlen); p += 8; }
    st64(p, ctlen);
    poly1305(tag, buf, total, polykey);
    free(buf);
}

/* ===================== AES ===================== */

static const uint64_t SBOX[32] = {
    0xc56f6bf27b777c63ULL, 0x76abd7fe2b670130ULL, 0xf04759fa7dc982caULL, 0xc072a49cafa2d4adULL,
    0xccf73f362693fdb7ULL, 0x1531d871f1e5a534ULL, 0x9a059618c323c704ULL, 0x75b227ebe2801207ULL,
    0xa05a6e1b1a2c8309ULL, 0x842fe329b3d63b52ULL, 0x5bb1fc20ed00d153ULL, 0xcf584c4a39becb6aULL,
    0x85334d43fbaaefd0ULL, 0xa89f3c507f02f945ULL, 0xf5389d928f40a351ULL, 0xd2f3ff1021dab6bcULL,
    0x1744975fec130ccdULL, 0x73195d643d7ea7c4ULL, 0x88902a22dc4f8160ULL, 0xdb0b5ede14b8ee46ULL,
    0x5c2406490a3a32e0ULL, 0x79e4959162acd3c2ULL, 0xa94ed58d6d37c8e7ULL, 0x08ae7a65eaf4566cULL,
    0xc6b4a61c2e2578baULL, 0x8a8bbd4b1f74dde8ULL, 0x0ef6034866b53e70ULL, 0x9e1dc186b9573561ULL,
    0x948ed9691198f8e1ULL, 0xdf2855cee9871e9bULL, 0x6842e6bf0d89a18cULL, 0x16bb54b00f2d9941ULL,
};
static const uint64_t INV_SBOX[32] = {
    0x38a53630d56a0952ULL, 0xfbd7f3819ea340bfULL, 0x87ff2f9b8239e37cULL, 0xcbe9dec444438e34ULL,
    0x3d23c2a632947b54ULL, 0x4ec3fa420b954ceeULL, 0xb224d92866a12e08ULL, 0x25d18b6d49a25b76ULL,
    0x1698688664f6f872ULL, 0x92b6655dcc5ca4d4ULL, 0xdab9edfd5048706cULL, 0x849d8da75746155eULL,
    0x0ad3bc8c00abd890ULL, 0x0645b3b80558e4f7ULL, 0x020f3fca8f1e2cd0ULL, 0x6b8a130103bdafc1ULL,
    0xeadc674f4111913aULL, 0x73e6b4f0cecff297ULL, 0x8535ade72274ac96ULL, 0x6edf751ce837f9e2ULL,
    0x89c5291d711af147ULL, 0x1bbe18aa0e62b76fULL, 0x2079d2c64b3e56fcULL, 0xf45acd78fec0db9aULL,
    0x31c7078833a8dd1fULL, 0x5fec8027591012b1ULL, 0x0d4ab519a97f5160ULL, 0xef9cc9939f7ae52dULL,
    0xb0f52aae4d3be0a0ULL, 0x619953833cbbebc8ULL, 0x26d677ba7e042b17ULL, 0x7d0c2155631469e1ULL,
};

typedef struct { uint8_t rk[240]; int nr; } Aes;

/* table[x] without a secret-dependent address: every word of the table is read */
static uint8_t ct_lookup(const uint64_t t[32], uint8_t x) {
    uint64_t r = 0;
    uint32_t hi = x >> 3;
    for (uint32_t j = 0; j < 32; j++) {
        uint64_t m = (uint64_t)0 - (uint64_t)((((j ^ hi) - 1u) >> 31) & 1u);
        r |= t[j] & m;
    }
    return (uint8_t)(r >> ((x & 7) * 8));
}

static uint8_t xt(uint8_t x) { return (uint8_t)((x << 1) ^ (0x1b & (0u - (x >> 7)))); }

static void aes_key(Aes *a, const uint8_t *key, size_t klen) {
    int nk = (int)klen / 4;
    a->nr = nk + 6;
    int words = 4 * (a->nr + 1);
    memcpy(a->rk, key, klen);
    uint8_t rcon = 1;
    for (int i = nk; i < words; i++) {
        uint8_t t[4];
        memcpy(t, a->rk + 4 * (i - 1), 4);
        if (i % nk == 0) {
            uint8_t t0 = t[0];
            t[0] = (uint8_t)(ct_lookup(SBOX, t[1]) ^ rcon); t[1] = ct_lookup(SBOX, t[2]); t[2] = ct_lookup(SBOX, t[3]); t[3] = ct_lookup(SBOX, t0);
            rcon = xt(rcon);
        } else if (nk > 6 && i % nk == 4) {
            for (int j = 0; j < 4; j++) t[j] = ct_lookup(SBOX, t[j]);
        }
        for (int j = 0; j < 4; j++) a->rk[4 * i + j] = a->rk[4 * (i - nk) + j] ^ t[j];
    }
}

static void aes_enc_soft(const Aes *a, const uint8_t in[16], uint8_t out[16]) {
    uint8_t s[16], t[16];
    for (int i = 0; i < 16; i++) s[i] = in[i] ^ a->rk[i];
    for (int round = 1; round <= a->nr; round++) {
        for (int c = 0; c < 4; c++)
            for (int r = 0; r < 4; r++) t[r + 4 * c] = ct_lookup(SBOX, s[r + 4 * ((c + r) & 3)]);
        if (round != a->nr) {
            for (int c = 0; c < 4; c++) {
                uint8_t *col = t + 4 * c, a0 = col[0], a1 = col[1], a2 = col[2], a3 = col[3];
                col[0] = (uint8_t)(xt(a0) ^ xt(a1) ^ a1 ^ a2 ^ a3);
                col[1] = (uint8_t)(a0 ^ xt(a1) ^ xt(a2) ^ a2 ^ a3);
                col[2] = (uint8_t)(a0 ^ a1 ^ xt(a2) ^ xt(a3) ^ a3);
                col[3] = (uint8_t)(xt(a0) ^ a0 ^ a1 ^ a2 ^ xt(a3));
            }
        }
        for (int i = 0; i < 16; i++) s[i] = t[i] ^ a->rk[16 * round + i];
    }
    memcpy(out, s, 16);
}

static void aes_dec_soft(const Aes *a, const uint8_t in[16], uint8_t out[16]) {
    uint8_t s[16], t[16];
    for (int i = 0; i < 16; i++) s[i] = in[i] ^ a->rk[16 * a->nr + i];
    for (int round = a->nr - 1; round >= 0; round--) {
        for (int c = 0; c < 4; c++)
            for (int r = 0; r < 4; r++) t[r + 4 * ((c + r) & 3)] = ct_lookup(INV_SBOX, s[r + 4 * c]);
        for (int i = 0; i < 16; i++) s[i] = t[i] ^ a->rk[16 * round + i];
        if (round != 0) {
            for (int c = 0; c < 4; c++) {
                uint8_t *col = s + 4 * c, m9[4], m11[4], m13[4], m14[4];
                for (int j = 0; j < 4; j++) {
                    uint8_t x = col[j], x2 = xt(x), x4 = xt(x2), x8 = xt(x4);
                    m9[j] = x8 ^ x; m11[j] = x8 ^ x2 ^ x; m13[j] = x8 ^ x4 ^ x; m14[j] = x8 ^ x4 ^ x2;
                }
                col[0] = m14[0] ^ m11[1] ^ m13[2] ^ m9[3];
                col[1] = m9[0] ^ m14[1] ^ m11[2] ^ m13[3];
                col[2] = m13[0] ^ m9[1] ^ m14[2] ^ m11[3];
                col[3] = m11[0] ^ m13[1] ^ m9[2] ^ m14[3];
            }
        }
    }
    memcpy(out, s, 16);
}

#if (defined(__x86_64__) || defined(__i386__)) && (defined(__GNUC__) || defined(__clang__)) && !defined(__EMSCRIPTEN__)
#define PHPN_AESNI 1
#include <cpuid.h>
#include <emmintrin.h> /* (__m128i: clang modules, as Xcode builds, do not make it visible through wmmintrin.h) */
#include <wmmintrin.h>

static int has_aesni(void) {
    static int cached = -1;
    if (cached < 0) {
        unsigned a = 0, b = 0, c = 0, d = 0;
        cached = __get_cpuid(1, &a, &b, &c, &d) && (c & (1u << 25)) && (c & (1u << 19)) ? 1 : 0; /* AES, SSE4.1 */
    }
    return cached;
}

__attribute__((target("aes,sse2"))) static void aes_enc_ni(const Aes *a, const uint8_t in[16], uint8_t out[16]) {
    __m128i s = _mm_xor_si128(_mm_loadu_si128((const __m128i *)in), _mm_loadu_si128((const __m128i *)a->rk));
    for (int r = 1; r < a->nr; r++) s = _mm_aesenc_si128(s, _mm_loadu_si128((const __m128i *)(a->rk + 16 * r)));
    s = _mm_aesenclast_si128(s, _mm_loadu_si128((const __m128i *)(a->rk + 16 * a->nr)));
    _mm_storeu_si128((__m128i *)out, s);
}

__attribute__((target("aes,sse2"))) static void aes_dec_ni(const Aes *a, const uint8_t in[16], uint8_t out[16]) {
    __m128i s = _mm_xor_si128(_mm_loadu_si128((const __m128i *)in), _mm_loadu_si128((const __m128i *)(a->rk + 16 * a->nr)));
    for (int r = a->nr - 1; r > 0; r--) s = _mm_aesdec_si128(s, _mm_aesimc_si128(_mm_loadu_si128((const __m128i *)(a->rk + 16 * r))));
    s = _mm_aesdeclast_si128(s, _mm_loadu_si128((const __m128i *)a->rk));
    _mm_storeu_si128((__m128i *)out, s);
}
#endif

static int soft_only(void) {
    static int v = -1;
    if (v < 0) { const char *e = getenv("PHPN_CRYPTO_SOFT"); v = e && *e == '1'; } /* tests: the portable code */
    return v;
}

static void aes_enc(const Aes *a, const uint8_t in[16], uint8_t out[16]) {
#ifdef PHPN_AESNI
    if (!soft_only() && has_aesni()) { aes_enc_ni(a, in, out); return; }
#endif
    aes_enc_soft(a, in, out);
}

static void aes_dec(const Aes *a, const uint8_t in[16], uint8_t out[16]) {
#ifdef PHPN_AESNI
    if (!soft_only() && has_aesni()) { aes_dec_ni(a, in, out); return; }
#endif
    aes_dec_soft(a, in, out);
}

/* counter mode, the last 4 bytes of the block are the (big-endian) counter when inc32, else all 16 */
static void aes_ctr(const Aes *a, uint8_t ctr[16], const uint8_t *in, uint8_t *out, size_t n, int inc32) {
    uint8_t ks[16];
    while (n > 0) {
        aes_enc(a, ctr, ks);
        size_t k = n < 16 ? n : 16;
        for (size_t i = 0; i < k; i++) out[i] = in[i] ^ ks[i];
        for (int i = 15; i >= (inc32 ? 12 : 0); i--)
            if (++ctr[i] != 0) break;
        in += k; out += k; n -= k;
    }
    wipe(ks, sizeof ks);
}

/* GHASH: y = (y ^ block) * H in GF(2^128), bit by bit with masks */
static void gf_mul(uint8_t y[16], const uint8_t h[16]) {
    uint64_t vh = 0, vl = 0, zh = 0, zl = 0, xh = 0, xl = 0;
    for (int i = 0; i < 8; i++) {
        vh = vh << 8 | h[i]; vl = vl << 8 | h[8 + i];
        xh = xh << 8 | y[i]; xl = xl << 8 | y[8 + i];
    }
    for (int i = 0; i < 128; i++) {
        uint64_t bit = i < 64 ? (xh >> (63 - i)) & 1 : (xl >> (127 - i)) & 1;
        uint64_t m = (uint64_t)0 - bit;
        zh ^= vh & m; zl ^= vl & m;
        uint64_t lsb = (uint64_t)0 - (vl & 1);
        vl = (vl >> 1) | (vh << 63);
        vh = (vh >> 1) ^ (0xe100000000000000ULL & lsb);
    }
    for (int i = 0; i < 8; i++) { y[i] = (uint8_t)(zh >> (56 - 8 * i)); y[8 + i] = (uint8_t)(zl >> (56 - 8 * i)); }
}

static void ghash(uint8_t y[16], const uint8_t h[16], const uint8_t *p, size_t n) {
    while (n > 0) {
        size_t k = n < 16 ? n : 16;
        for (size_t i = 0; i < k; i++) y[i] ^= p[i];
        gf_mul(y, h);
        p += k; n -= k;
    }
}

/* AES-GCM: out = ciphertext (encrypt) or plaintext (decrypt), tag = the full 16-byte tag over aad and ciphertext */
static void aes_gcm(const Aes *a, const uint8_t *iv, size_t ivlen, const uint8_t *aad, size_t aadlen, const uint8_t *in, uint8_t *out,
                    size_t n, int enc, uint8_t tag[16]) {
    uint8_t h[16] = {0}, j0[16] = {0}, ctr[16], y[16] = {0}, lens[16];
    aes_enc(a, h, h);
    if (ivlen == 12) {
        memcpy(j0, iv, 12);
        j0[15] = 1;
    } else {
        ghash(j0, h, iv, ivlen);
        memset(lens, 0, 8);
        uint64_t bits = (uint64_t)ivlen * 8;
        for (int i = 0; i < 8; i++) lens[8 + i] = (uint8_t)(bits >> (56 - 8 * i));
        ghash(j0, h, lens, 16);
    }
    ghash(y, h, aad, aadlen);
    if (!enc) ghash(y, h, in, n);
    memcpy(ctr, j0, 16);
    for (int i = 15; i >= 12; i--)
        if (++ctr[i] != 0) break;
    aes_ctr(a, ctr, in, out, n, 1);
    if (enc) ghash(y, h, out, n);
    uint64_t abits = (uint64_t)aadlen * 8, cbits = (uint64_t)n * 8;
    for (int i = 0; i < 8; i++) { lens[i] = (uint8_t)(abits >> (56 - 8 * i)); lens[8 + i] = (uint8_t)(cbits >> (56 - 8 * i)); }
    ghash(y, h, lens, 16);
    aes_enc(a, j0, tag);
    for (int i = 0; i < 16; i++) tag[i] ^= y[i];
    wipe(h, sizeof h);
}

/* ===================== builtins ===================== */

static Value str_of(const uint8_t *p, size_t n) { return phpn_str((const char *)p, n); }

static uint8_t *buf_alloc(size_t n) {
    uint8_t *p = malloc(n ? n : 1);
    if (!p) phpn_throwf(&cls_Error, "out of memory");
    return p;
}

/* ChaCha20-Poly1305 with a 32-byte key and a 12- or 8-byte nonce (counter 0: the Poly1305 key, then 1, 2, ...) */
static Value chacha_aead(int enc, const uint8_t key[32], const uint8_t *nonce, size_t nlen, const uint8_t *in, size_t n,
                         const uint8_t *ad, size_t adlen, int ietf) {
    uint8_t zero[32] = {0}, polykey[32], tag[16];
    chacha20_xor(polykey, zero, 32, key, nonce, nlen, 0);
    Value r;
    if (enc) {
        char *o;
        r = phpn_str_alloc(n + 16, &o);
        chacha20_xor((uint8_t *)o, in, n, key, nonce, nlen, 1);
        aead_mac((uint8_t *)o + n, polykey, ad, adlen, (uint8_t *)o, n, ietf);
    } else {
        if (n < 16) { wipe(polykey, 32); return phpn_bool(false); }
        n -= 16;
        aead_mac(tag, polykey, ad, adlen, in, n, ietf);
        if (!ct_eq(tag, in + n, 16)) { wipe(polykey, 32); return phpn_bool(false); }
        char *o;
        r = phpn_str_alloc(n, &o);
        chacha20_xor((uint8_t *)o, in, n, key, nonce, nlen, 1);
    }
    wipe(polykey, 32);
    return r;
}

PHPN_BUILTIN(__aead) {
    (void)self_; (void)argc;
    Value kind = S(ARG(0)), key = S(ARG(2)), nonce = S(ARG(3)), data = S(ARG(4)), ad = S(ARG(5));
    int enc = phpn_truthy(ARG(1));
    const char *k = phpn_sdata(kind);
    if (strcmp(k, "xchacha20poly1305_ietf") == 0) {
        uint8_t sub[32], n12[12] = {0};
        hchacha20(sub, U8(key), U8(nonce));
        memcpy(n12 + 4, U8(nonce) + 16, 8);
        Value r = chacha_aead(enc, sub, n12, 12, U8(data), data.len, U8(ad), ad.len, 1);
        wipe(sub, sizeof sub);
        return r;
    }
    if (strcmp(k, "chacha20poly1305_ietf") == 0) return chacha_aead(enc, U8(key), U8(nonce), 12, U8(data), data.len, U8(ad), ad.len, 1);
    if (strcmp(k, "chacha20poly1305") == 0) return chacha_aead(enc, U8(key), U8(nonce), 8, U8(data), data.len, U8(ad), ad.len, 0);
    if (strcmp(k, "aes256gcm") == 0) {
        Aes a;
        aes_key(&a, U8(key), 32);
        uint8_t tag[16];
        size_t n = data.len;
        if (!enc) {
            if (n < 16) return phpn_bool(false);
            n -= 16;
        }
        uint8_t *o = buf_alloc(n);
        aes_gcm(&a, U8(nonce), 12, U8(ad), ad.len, U8(data), o, n, enc, tag);
        wipe(&a, sizeof a);
        Value r;
        if (enc) {
            char *w;
            r = phpn_str_alloc(n + 16, &w);
            memcpy(w, o, n);
            memcpy(w + n, tag, 16);
        } else {
            r = ct_eq(tag, U8(data) + n, 16) ? str_of(o, n) : phpn_bool(false);
            wipe(o, n);
        }
        free(o);
        return r;
    }
    phpn_throwf(&cls_ValueError, "unknown AEAD: %s", k);
}

/* XSalsa20-Poly1305 (crypto_secretbox): the first 32 bytes of the keystream are the Poly1305 key */
PHPN_BUILTIN(__secretbox) {
    (void)self_; (void)argc;
    int enc = phpn_truthy(ARG(0));
    Value key = S(ARG(1)), nonce = S(ARG(2)), data = S(ARG(3));
    uint8_t sub[32], polykey[32], tag[16];
    hsalsa20(sub, U8(key), U8(nonce));
    const uint8_t *n8 = U8(nonce) + 16;
    size_t n = data.len;
    if (!enc && n < 16) { wipe(sub, 32); return phpn_bool(false); }
    if (!enc) n -= 16;
    /* keystream block 0: 32 bytes of Poly1305 key, then the first 32 bytes of the message */
    uint8_t *buf = buf_alloc(n + 32), *src = buf_alloc(n + 32);
    memset(src, 0, 32);
    memcpy(src + 32, enc ? U8(data) : U8(data) + 16, n);
    salsa20_xor(buf, src, n + 32, sub, n8, 0);
    memcpy(polykey, buf, 32);
    Value r;
    if (enc) {
        char *o;
        r = phpn_str_alloc(n + 16, &o);
        poly1305((uint8_t *)o, buf + 32, n, polykey);
        memcpy(o + 16, buf + 32, n);
    } else {
        poly1305(tag, U8(data) + 16, n, polykey);
        r = ct_eq(tag, U8(data), 16) ? str_of(buf + 32, n) : phpn_bool(false);
    }
    wipe(buf, n + 32); wipe(src, n + 32); wipe(sub, 32); wipe(polykey, 32);
    free(buf); free(src);
    return r;
}

/* __stream(kind, data, nonce, key, counter): XChaCha20 (IETF block counter) or XSalsa20 keystream XOR data */
PHPN_BUILTIN(__stream) {
    (void)self_; (void)argc;
    Value kind = S(ARG(0)), data = S(ARG(1)), nonce = S(ARG(2)), key = S(ARG(3));
    uint64_t counter = (uint64_t)phpn_to_int(ARG(4));
    uint8_t sub[32];
    char *o;
    Value r = phpn_str_alloc(data.len, &o);
    if (strcmp(phpn_sdata(kind), "xchacha20") == 0) {
        hchacha20(sub, U8(key), U8(nonce));
        chacha20_xor((uint8_t *)o, U8(data), data.len, sub, U8(nonce) + 16, 8, counter);
    } else {
        hsalsa20(sub, U8(key), U8(nonce));
        salsa20_xor((uint8_t *)o, U8(data), data.len, sub, U8(nonce) + 16, counter);
    }
    wipe(sub, sizeof sub);
    return r;
}

/* __aes(mode, encrypt, key (16/24/32), iv, data, pad) -> string | false (a length that is not whole blocks, bad padding) */
PHPN_BUILTIN(__aes) {
    (void)self_; (void)argc;
    Value mode = S(ARG(0)), key = S(ARG(2)), iv = S(ARG(3)), data = S(ARG(4));
    int enc = phpn_truthy(ARG(1)), pad = phpn_truthy(ARG(5));
    const char *m = phpn_sdata(mode);
    Aes a;
    aes_key(&a, U8(key), key.len);
    const uint8_t *in = U8(data);
    size_t n = data.len;
    Value r = phpn_bool(false);
    if (strcmp(m, "ctr") == 0) {
        uint8_t ctr[16];
        memcpy(ctr, U8(iv), 16);
        char *o;
        r = phpn_str_alloc(n, &o);
        aes_ctr(&a, ctr, in, (uint8_t *)o, n, 0);
        wipe(&a, sizeof a);
        return r;
    }
    int cbc = strcmp(m, "cbc") == 0;
    uint8_t chain[16] = {0}, blk[16];
    if (cbc) memcpy(chain, U8(iv), 16);
    if (enc) {
        size_t total = pad ? (n / 16 + 1) * 16 : n;
        if (total % 16) { wipe(&a, sizeof a); return r; }
        char *o;
        r = phpn_str_alloc(total, &o);
        for (size_t off = 0; off < total; off += 16) {
            for (size_t i = 0; i < 16; i++) blk[i] = off + i < n ? in[off + i] : (uint8_t)(total - n);
            if (cbc) for (int i = 0; i < 16; i++) blk[i] ^= chain[i];
            aes_enc(&a, blk, (uint8_t *)o + off);
            if (cbc) memcpy(chain, o + off, 16);
        }
    } else {
        if (n % 16 || (pad && n == 0)) { wipe(&a, sizeof a); return r; }
        uint8_t *o = buf_alloc(n);
        for (size_t off = 0; off < n; off += 16) {
            aes_dec(&a, in + off, o + off);
            if (cbc) {
                for (int i = 0; i < 16; i++) o[off + i] ^= chain[i];
                memcpy(chain, in + off, 16);
            }
        }
        size_t len = n;
        if (pad) {
            uint8_t p = o[n - 1];
            int ok = p >= 1 && p <= 16;
            for (size_t i = 0; ok && i < p; i++) ok = o[n - 1 - i] == p;
            len = ok ? n - p : (size_t)-1;
        }
        if (len != (size_t)-1) r = str_of(o, len);
        wipe(o, n);
        free(o);
    }
    wipe(&a, sizeof a);
    wipe(blk, sizeof blk);
    return r;
}

/* __aes_gcm(encrypt, key, iv, data, aad, tag) */
PHPN_BUILTIN(__aes_gcm) {
    (void)self_; (void)argc;
    int enc = phpn_truthy(ARG(0));
    Value key = S(ARG(1)), iv = S(ARG(2)), data = S(ARG(3)), aad = S(ARG(4)), want = S(ARG(5));
    Aes a;
    aes_key(&a, U8(key), key.len);
    uint8_t tag[16];
    uint8_t *o = buf_alloc(data.len);
    aes_gcm(&a, U8(iv), iv.len, U8(aad), aad.len, U8(data), o, data.len, enc, tag);
    wipe(&a, sizeof a);
    Value r;
    if (enc) {
        char *w;
        r = phpn_str_alloc(data.len + 16, &w);
        memcpy(w, o, data.len);
        memcpy(w + data.len, tag, 16);
    } else {
        r = want.len >= 1 && want.len <= 16 && ct_eq(tag, U8(want), want.len) ? str_of(o, data.len) : phpn_bool(false);
        wipe(o, data.len);
    }
    free(o);
    return r;
}
