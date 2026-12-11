<?php

declare(strict_types=1);

namespace Blog;

use Phpn\AppKey;
use Phpn\Encrypter;

/**
 * The application key (APP_KEY): it encrypts the 2FA secrets (users.totp_secret) and signs the session cookie.
 *
 * In production (APP_ENV=production, the container image) the blog refuses to start without one: a key made up at
 * start would change on every deploy and lock everybody with 2FA out. In development a missing key is generated and
 * written to .env in the working directory, with a warning.
 */
final class Keys
{
    /** the encrypter of APP_KEY (+ APP_PREVIOUS_KEYS); throws in production when APP_KEY is not set */
    public static function encrypter(Config $config): Encrypter
    {
        if ($config->appKey !== '') {
            return new Encrypter($config->appKey, $config->previousKeys);
        }
        if ($config->production) {
            throw new \RuntimeException('APP_KEY is not set (APP_ENV=production): refusing to start. Generate one with '
                . '`./blog key:generate --show` and set it as a secret (fly secrets set APP_KEY=...)');
        }
        $file = getcwd() . '/.env';
        $key = AppKey::writeEnv($file);
        putenv("APP_KEY=$key");
        fwrite(STDERR, "warning: APP_KEY was not set: generated one and wrote it to $file (development only — "
            . "set APP_KEY in production; without the same key the 2FA secrets cannot be decrypted)\n");
        return new Encrypter($key, $config->previousKeys);
    }

    /** the encrypter when a key is set (or, outside production, generated); null in production without APP_KEY */
    public static function optional(Config $config): ?Encrypter
    {
        return $config->appKey === '' && $config->production ? null : self::encrypter($config);
    }
}
