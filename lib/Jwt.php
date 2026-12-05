<?php
// phpn JSON Web Tokens: HS256 (hash_hmac), RS256 / RS384 / RS512 and ES256 / ES384 (runtime/mod_sign.c:
// mbedTLS or OpenSSL). Used by Phpn\Push (FCM's OAuth2 service-account token: RS256; APNs provider token: ES256).
//
//   $jwt = Jwt::encode(['iss' => 'me', 'iat' => time()], file_get_contents('key.pem'), 'RS256', ['kid' => 'ABC']);
//   $claims = Jwt::decode($jwt, file_get_contents('public.pem'), 'RS256');   // throws if the signature is wrong

namespace Phpn;

final class Jwt
{
    /** base64url without padding */
    public static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function unb64(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return (string)base64_decode(strtr($data, '-_', '+/'));
    }

    /** header.claims.signature */
    public static function encode(array $claims, string $key, string $alg = 'HS256', array $header = []): string
    {
        $head = ['alg' => $alg, 'typ' => 'JWT'] + $header;
        $input = self::b64(json_encode($head, JSON_UNESCAPED_SLASHES)) . '.' . self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $input . '.' . self::b64(self::sign($input, $key, $alg));
    }

    /**
     * claims of a token; with $key the signature is checked (and 'exp' / 'nbf' against $now) — a mismatch throws.
     * Without $key nothing is verified (reading a token you just made, or one a trusted party handed you).
     */
    public static function decode(string $jwt, ?string $key = null, ?string $alg = null, ?int $now = null): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('malformed JWT');
        }
        $head = json_decode(self::unb64($parts[0]), true);
        $claims = json_decode(self::unb64($parts[1]), true);
        if (!is_array($head) || !is_array($claims)) {
            throw new \InvalidArgumentException('malformed JWT');
        }
        if ($key !== null) {
            $a = (string)($head['alg'] ?? '');
            if ($alg !== null && $a !== $alg) {
                throw new \RuntimeException("JWT algorithm $a, expected $alg");
            }
            if (!self::verify($parts[0] . '.' . $parts[1], self::unb64($parts[2]), $key, $a)) {
                throw new \RuntimeException('JWT signature does not match');
            }
            $now ??= time();
            if (isset($claims['exp']) && (int)$claims['exp'] < $now) {
                throw new \RuntimeException('JWT expired');
            }
            if (isset($claims['nbf']) && (int)$claims['nbf'] > $now) {
                throw new \RuntimeException('JWT not valid yet');
            }
        }
        return $claims;
    }

    /** [hash, EC coordinate size (0 = RSA, -1 = HMAC)] */
    private static function algo(string $alg): array
    {
        return match ($alg) {
            'HS256' => ['sha256', -1], 'HS384' => ['sha384', -1], 'HS512' => ['sha512', -1],
            'RS256' => ['sha256', 0], 'RS384' => ['sha384', 0], 'RS512' => ['sha512', 0],
            'ES256' => ['sha256', 32], 'ES384' => ['sha384', 48],
            default => throw new \InvalidArgumentException("unsupported JWT algorithm: $alg"),
        };
    }

    /** the JOSE signature of $data (ES*: r || s, not DER) */
    public static function sign(string $data, string $key, string $alg): string
    {
        [$hash, $size] = self::algo($alg);
        if ($size < 0) {
            return hash_hmac($hash, $data, $key, true);
        }
        $sig = __phpn_sign($hash, $key, $data);
        return $size > 0 ? self::derToRaw($sig, $size) : $sig;
    }

    public static function verify(string $data, string $signature, string $key, string $alg): bool
    {
        [$hash, $size] = self::algo($alg);
        if ($size < 0) {
            return hash_equals(hash_hmac($hash, $data, $key, true), $signature);
        }
        if ($size > 0) {
            if (strlen($signature) !== 2 * $size) {
                return false;
            }
            $signature = self::rawToDer($signature);
        }
        return __phpn_verify($hash, $key, $data, $signature);
    }

    /** DER ECDSA-Sig-Value (SEQUENCE { INTEGER r, INTEGER s }) -> r || s, each $size bytes */
    public static function derToRaw(string $der, int $size): string
    {
        $pos = 0;
        $len = strlen($der);
        if ($len < 8 || ord($der[0]) !== 0x30) {
            throw new \RuntimeException('bad ECDSA signature');
        }
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($k = 0; $k < 2; $k++) {
            if ($pos + 2 > $len || ord($der[$pos]) !== 0x02) {
                throw new \RuntimeException('bad ECDSA signature');
            }
            $n = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $n);
            $pos += 2 + $n;
            $int = ltrim($int, "\0");
            if (strlen($int) > $size) {
                throw new \RuntimeException('bad ECDSA signature');
            }
            $out .= str_pad($int, $size, "\0", STR_PAD_LEFT);
        }
        return $out;
    }

    /** r || s -> DER */
    public static function rawToDer(string $raw): string
    {
        $half = intdiv(strlen($raw), 2);
        $body = '';
        foreach ([substr($raw, 0, $half), substr($raw, $half)] as $int) {
            $int = ltrim($int, "\0");
            if ($int === '' || (ord($int[0]) & 0x80)) {
                $int = "\0" . $int;
            }
            $body .= "\x02" . chr(strlen($int)) . $int;
        }
        $n = strlen($body);
        return "\x30" . ($n < 128 ? chr($n) : "\x81" . chr($n)) . $body;
    }
}
