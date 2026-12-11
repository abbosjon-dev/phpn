<?php

declare(strict_types=1);

namespace App;

use Phpn\AppKey;
use Phpn\Encrypter;

/**
 * The application key (APP_KEY, "base64:" + 32 random bytes): it signs the session cookie. `phpn new` wrote one
 * into .env; `./__APP_NAME__ key:generate --show` prints a new one.
 *
 * With APP_ENV=production (the Docker image) the blog does not start without it. Otherwise a missing key is
 * generated and written to .env in the working directory, with a warning.
 */
final class Keys
{
    public static function encrypter(Config $config): Encrypter
    {
        if ($config->appKey !== '') {
            return new Encrypter($config->appKey, $config->previousKeys);
        }
        if ($config->production) {
            throw new \RuntimeException('APP_KEY is not set (APP_ENV=production): refusing to start. '
                . 'Make one with `__APP_NAME__ key:generate --show` and pass it as APP_KEY');
        }
        $file = getcwd() . '/.env';
        $key = AppKey::writeEnv($file);
        putenv("APP_KEY=$key");
        fwrite(STDERR, "warning: APP_KEY was not set: generated one and wrote it to $file (set APP_KEY in production)\n");
        return new Encrypter($key, $config->previousKeys);
    }
}
