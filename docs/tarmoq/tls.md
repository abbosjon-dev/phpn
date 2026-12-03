# HTTPS (TLS)

| Target | Kutubxona | CA sertifikatlari |
|---|---|---|
| Linux, macOS | libcurl | tizim |
| Linux (`PHPN_TLS=mbedtls`) | mbedTLS | `/etc/ssl/certs/ca-certificates.crt` va boshqa standart fayllar |
| Android | mbedTLS | `/system/etc/security/cacerts` |
| Windows | mbedTLS | Windows `ROOT` sertifikatlar ombori |

Sertifikat va host nomi har doim tekshiriladi. Boshqa CA fayli: `PHPN_CA_FILE=/yol/ca.pem`.
Faqat sinov uchun: `PHPN_TLS_INSECURE=1` (tekshiruvsiz).

## mbedTLS'ni yig'ish

Bir marta, har target uchun (`~/.cache/phpn/<target>/mbedtls/` ga yoziladi):

```bash
curl -LO https://github.com/Mbed-TLS/mbedtls/releases/download/mbedtls-3.6.2/mbedtls-3.6.2.tar.bz2
tar xf mbedtls-3.6.2.tar.bz2
PHPN_TARGET=android-arm64 tools/build-mbedtls.sh mbedtls-3.6.2
PHPN_TARGET=windows-x64   tools/build-mbedtls.sh mbedtls-3.6.2
PHPN_TARGET=native        tools/build-mbedtls.sh mbedtls-3.6.2   # ixtiyoriy
```

mbedTLS yig'ilmagan bo'lsa Android/Windows'da `https://` so'rovi `FetchError` otadi, `http://` ishlayveradi.

Xato matnlari: `TLS: CA sertifikatlari topilmadi (PHPN_CA_FILE)`, `TLS handshake: <mbedTLS xatosi>`, yig'ilmagan bo'lsa `HTTPS bu platformada hali qo'llab-quvvatlanmaydi`.
