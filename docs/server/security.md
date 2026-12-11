# Encryption and the application key

phpn has symmetric cryptography built in, on every target (native, Windows, Android, the browser), without
libsodium or OpenSSL: ChaCha20, XChaCha20, XSalsa20, Poly1305 and AES are written in portable C
(`runtime/mod_crypto.c`; AES uses AES-NI when the CPU has it and a constant-time table scan otherwise). On top of
that:

- the **secret-key functions of ext/sodium** and **`openssl_encrypt()` / `openssl_decrypt()`** for AES, with the
  results, errors and warnings of PHP (the tests compare them with PHP byte for byte, official test vectors
  included);
- the **application key** (`APP_KEY`) and **`Phpn\Encrypter`**: versioned, authenticated encryption with key
  rotation, signed values (cookies) and signed URLs.

## The application key

`APP_KEY` is `base64:` followed by 32 random bytes:

```bash
phpn key:generate            # writes APP_KEY=base64:... into the project's .env (keeps an existing key)
phpn key:generate --show     # only prints a new key (for a secret store: fly secrets set, Kubernetes, CI)
phpn key:generate --rotate   # a new key; the old one moves to APP_PREVIOUS_KEYS
phpn key:generate --force    # replace the key (what it encrypted no longer decrypts)
phpn key:generate --env path/to/.env
```

`phpn new` writes a key into the new project's `.env` (owner-only permissions; `.gitignore` lists `.env`). In
code, `Phpn\AppKey::generate()` makes one and `AppKey::writeEnv($file)` writes it.

Keep the key secret and keep it: it is what decrypts the data encrypted with it. Set it in the environment of the
server (a secret of the platform, not a file in the image). Without `APP_KEY` the server helpers generate a key once
and store it in the database table `phpn_secrets` ([Authentication](auth.md#sessions-session)); set `APP_KEY` in production
so that the key is not in the same place as the data it protects.

## Encrypter

```php
use Phpn\Encrypter;

$e = Encrypter::fromEnv();                       // APP_KEY, plus APP_PREVIOUS_KEYS
$token = $e->encrypt('JBSWY3DPEHPK3PXP', "users.totp_secret:$id");   // "v2:..."
$e->decrypt($token, "users.totp_secret:$id");    // the value; Phpn\DecryptException when it does not decrypt
$e->tryDecrypt($token, 'another context');       // null instead of an exception
Encrypter::isPayload($value);                    // whether a stored value is already encrypted
```

A payload is `v2:` and, in base64url, a 4-byte key id, a random 24-byte nonce and the XChaCha20-Poly1305 ciphertext
with its 16-byte tag. The **context** is authenticated as associated data: a value copied into another column, row
or cookie does not decrypt. Use a context that names the place, with the row id where values must not move between
rows. The encryption, signing and key-id keys are derived from the application key with HMAC-SHA-256, so one
`APP_KEY` serves all of them.

`Phpn\Crypt` is the same for the application's key: `Crypt::encrypt($v, $context)`, `Crypt::decrypt($payload,
$context)` (null when it does not decrypt), `Crypt::encryptString()` / `decryptString()` (throws),
`Crypt::sign()` / `unsign()`, `Crypt::use($encrypter)` (tests). With the server helpers it uses the key of
`Security::key()`.

### Signed values and URLs

```php
$cookie = $e->sign((string)$userId, 'remember');   // "42.<HMAC-SHA-256, base64url>"
$e->unsign($cookie, 'remember');                   // "42", or null when the signature or the purpose is wrong

$url = $e->signUrl('/unsubscribe?list=news&user=7', time() + 7 * 86400);   // adds expires= and signature=
$e->verifyUrl($url);                                // false when changed, expired or signed with another key
```

The signature covers the path and the query (not the host), so the same link works behind any domain. The server
helpers have the same as cookies and middleware: `Cookie::attachSigned()` / `getSigned()`,
`Cookie::attachEncrypted()` / `getEncrypted()`, `URL::signedRoute()` and the `signed` middleware
([Authentication](auth.md#signed-urls)); the session cookie is signed too.

### Key rotation

When a key may have leaked, or as routine:

1. Make a new key and keep the old one as a previous key: `phpn key:generate --rotate` (in `.env`), or set
   `APP_KEY=<new>` and `APP_PREVIOUS_KEYS=<old>` in the environment (comma-separated, newest first).
2. Restart. Values made with a previous key still decrypt and signed cookies and URLs still verify;
   new values use the new key.
3. Re-encrypt what is stored: `$e->needsRotation($payload)` says whether a payload was made with a previous key (or
   the older `v1.` format); `$e->rotate($payload, $context)` returns it encrypted with the current key. Do it on
   read, in a command over the table, or both.
4. Remove the old key from `APP_PREVIOUS_KEYS`. Cookies and links it signed stop working then.

`examples/blog` does all of it: `users.totp_secret` encrypted with the user id as context, a migration that encrypts
the plain secrets of older versions, `./blog secrets:reencrypt` and a signed session cookie
([README](https://github.com/abbosjon-dev/phpn/blob/main/examples/blog/README.md#application-key)).

### In production

- Refuse to start without `APP_KEY` rather than making one up: a key generated at start changes on every deploy, and
  everything encrypted with the previous one is lost. The blog and the starter blog (`phpn new blog`) do that with
  `APP_ENV=production` and generate a key into `.env` (with a warning) only in development.
- Back the key up with the database; one without the other is useless for the encrypted columns.
- Encrypting a column makes it unsearchable: store a keyed hash next to it (`hash_hmac('sha256', $value,
  $e->deriveKey('users.email'))`) when you need lookups.

## ext/sodium (secret-key functions)

| Functions | |
|---|---|
| `sodium_crypto_secretbox()`, `_open()`, `_keygen()` | XSalsa20-Poly1305 (NaCl secretbox) |
| `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt()`, `_decrypt()`, `_keygen()` | XChaCha20-Poly1305 (24-byte nonce: random nonces are safe) |
| `sodium_crypto_aead_chacha20poly1305_ietf_*()`, `sodium_crypto_aead_chacha20poly1305_*()` | ChaCha20-Poly1305, IETF (RFC 8439) and original |
| `sodium_crypto_aead_aes256gcm_*()` | AES-256-GCM; `sodium_crypto_aead_aes256gcm_is_available()` is `true` on every target |
| `sodium_crypto_auth()`, `_verify()`, `_keygen()` | HMAC-SHA-512-256 |
| `sodium_crypto_stream()`, `_xor()`, `_keygen()`; `sodium_crypto_stream_xchacha20()`, `_xor()`, `_xor_ic()`, `_keygen()` | XSalsa20 and XChaCha20 key streams |
| `sodium_memcmp()`, `sodium_compare()`, `sodium_increment()`, `sodium_add()`, `sodium_memzero()` | constant-time helpers |
| `sodium_bin2hex()`, `sodium_hex2bin()`, `sodium_bin2base64()`, `sodium_base642bin()` (`SODIUM_BASE64_VARIANT_*`), `sodium_pad()`, `sodium_unpad()` | encoding |

The `SODIUM_CRYPTO_*_KEYBYTES` / `NPUBBYTES` / `ABYTES` constants are defined, `SodiumException` is thrown with PHP's
messages, and `extension_loaded('sodium')` is `true`. Random bytes come from `random_bytes()` (the OS CSPRNG).
The public-key functions (`crypto_box`, `crypto_sign`, `crypto_kx`), `crypto_pwhash` (Argon2) and
`crypto_generichash` are not available.

## openssl_encrypt() / openssl_decrypt()

```php
$iv = random_bytes(12);
$ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);   // $tag: 16 bytes
$plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);  // false when changed

$iv = random_bytes(openssl_cipher_iv_length('aes-256-cbc'));
$b64 = openssl_encrypt($plain, 'aes-256-cbc', $key, 0, $iv);                             // base64 without RAW_DATA
```

Ciphers: `aes-128/192/256-gcm`, `-cbc`, `-ctr` and `-ecb` (any letter case), with `OPENSSL_RAW_DATA`,
`OPENSSL_ZERO_PADDING` and PKCS#7 padding, `$tag_length` 1–16 for GCM, and PHP's warnings for short or long IVs.
Also `openssl_cipher_iv_length()`, `openssl_cipher_key_length()`, `openssl_get_cipher_methods()`,
`openssl_random_pseudo_bytes()`, `openssl_digest()` (md5, sha1, sha256, sha384, sha512) and `openssl_error_string()`.
Certificates, keys and signatures (`openssl_pkey_*`, `openssl_sign()`, `openssl_x509_*`) are not available.

Prefer an AEAD mode (GCM, or the sodium functions above) over CBC: CBC alone does not detect changes.
