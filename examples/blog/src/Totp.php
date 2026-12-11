<?php

declare(strict_types=1);

namespace Blog;

/**
 * Time-based one-time passwords (RFC 6238 over RFC 4226 HOTP): HMAC-SHA-1, 30-second steps, 6 digits — what
 * authenticator apps expect from an otpauth://totp/ URI. Secrets are exchanged in Base32 (RFC 4648, no padding).
 */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** a new random secret: 20 bytes (160 bits, the HMAC-SHA-1 block size RFC 4226 recommends), Base32 */
    public static function secret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** the time step of a Unix time */
    public static function step(int $time): int
    {
        return intdiv($time, self::PERIOD);
    }

    /** the code for a Base32 secret at a Unix time */
    public static function code(string $secret, int $time, int $digits = self::DIGITS): string
    {
        return self::hotp(self::base32Decode($secret), self::step($time), $digits);
    }

    /** RFC 4226: HOTP(K, C) with dynamic truncation */
    public static function hotp(string $key, int $counter, int $digits = self::DIGITS): string
    {
        // the counter as an 8-byte big-endian integer
        $hmac = hash_hmac('sha1', pack('NN', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF), $key, true);
        $offset = ord($hmac[19]) & 0x0F;
        $value = ((ord($hmac[$offset]) & 0x7F) << 24) | (ord($hmac[$offset + 1]) << 16) | (ord($hmac[$offset + 2]) << 8) | ord($hmac[$offset + 3]);
        return str_pad((string)($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Checks a code against the steps around $time (±$window, for clocks that drift a little). Returns the matched
     * step, or null. Steps up to $lastStep are refused, so a code that was used once cannot be replayed.
     */
    public static function verify(string $secret, string $code, int $time, ?int $lastStep = null, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return null;
        }
        $key = self::base32Decode($secret);
        $now = self::step($time);
        $found = null;
        // every step is computed (no early exit), and compared in constant time
        for ($s = $now - $window; $s <= $now + $window; $s++) {
            if (hash_equals(self::hotp($key, $s), $code) && ($lastStep === null || $s > $lastStep)) {
                $found ??= $s;
            }
        }
        return $found;
    }

    /** otpauth://totp/Issuer:account?secret=...&issuer=... (Key Uri Format of Google Authenticator) */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return "otpauth://totp/$label?secret=$secret&issuer=" . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }
        return $bytes === '' ? '' : $out;
    }

    /** Base32 -> bytes; case, spaces, dashes and padding are ignored */
    public static function base32Decode(string $text): string
    {
        $text = strtoupper((string)preg_replace('/[\s=\-]+/', '', $text));
        $bits = '';
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $v = strpos(self::ALPHABET, $text[$i]);
            if ($v === false) {
                throw new \InvalidArgumentException('not a Base32 string');
            }
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
