# HTTPS (TLS)

| Target | Library | CA certificates |
|---|---|---|
| Linux, macOS | libcurl | system |
| Linux (`PHPN_TLS=mbedtls`) | mbedTLS | `/etc/ssl/certs/ca-certificates.crt` and other standard files |
| Android | mbedTLS | `/system/etc/security/cacerts` |
| Windows | mbedTLS | Windows `ROOT` certificate store |
| iOS (experimental) | mbedTLS (`PHPN_TARGET=ios`) | `cacert.pem` bundled by `phpn ios` → [iOS](../platforms/ios.md#http-client) |

The certificate and host name are always verified. Another CA file: `PHPN_CA_FILE=/path/ca.pem`.
For testing only: `PHPN_TLS_INSECURE=1` (no verification).

## Building mbedTLS

Once per target (written to `~/.cache/phpn/<target>/mbedtls/`):

```bash
curl -LO https://github.com/Mbed-TLS/mbedtls/releases/download/mbedtls-3.6.2/mbedtls-3.6.2.tar.bz2
tar xf mbedtls-3.6.2.tar.bz2
PHPN_TARGET=android-arm64 tools/build-mbedtls.sh mbedtls-3.6.2
PHPN_TARGET=windows-x64   tools/build-mbedtls.sh mbedtls-3.6.2
PHPN_TARGET=native        tools/build-mbedtls.sh mbedtls-3.6.2   # optional
```

Without mbedTLS, an `https://` request on Android/Windows throws `FetchError`; `http://` keeps working.

Error messages: `TLS: CA certificates not found (PHPN_CA_FILE)`, `TLS handshake: <mbedTLS error>`, and, when mbedTLS is not built, `HTTPS is not supported on this platform yet`.
