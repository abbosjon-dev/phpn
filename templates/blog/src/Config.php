<?php

declare(strict_types=1);

namespace App;

/**
 * Settings, read once from the environment (a .env file in the working directory is loaded first; variables that
 * are already set win).
 *
 *   BLOG_TITLE       the site title
 *   DATABASE_PATH    the SQLite file (default blog.db)
 *   HOST, PORT       where `serve` listens (default 127.0.0.1:8080)
 *   ADMIN_EMAIL      the first admin account (default admin@example.com)
 *   ADMIN_PASSWORD   its password; generated and printed on the first start when empty
 *   SECURE_COOKIES   1: mark cookies Secure (behind HTTPS)
 *   LOG_REQUESTS     0: no request log
 *   APP_KEY          the application key: signs the session cookie (phpn new wrote one into .env)
 *   APP_PREVIOUS_KEYS  keys APP_KEY replaced, comma-separated: their cookies stay valid until removed
 *   APP_ENV          production: no start without APP_KEY (the Docker image); otherwise a missing key is generated
 */
final class Config
{
    public function __construct(
        public readonly string $title = '__APP_TITLE_PHP__',
        public readonly string $databasePath = 'blog.db',
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 8080,
        public readonly string $adminEmail = 'admin@example.com',
        public readonly string $adminPassword = '',
        public readonly bool $secureCookies = false,
        public readonly bool $logRequests = true,
        public readonly string $appKey = '',
        /** @var list<string> */
        public readonly array $previousKeys = [],
        public readonly bool $production = false,
    ) {
    }

    public static function fromEnv(): self
    {
        self::loadDotEnv(getcwd() . '/.env');
        return new self(
            title: self::env('BLOG_TITLE', '__APP_TITLE_PHP__'),
            databasePath: self::env('DATABASE_PATH', 'blog.db'),
            host: self::env('HOST', '127.0.0.1'),
            port: (int)self::env('PORT', '8080'),
            adminEmail: self::env('ADMIN_EMAIL', 'admin@example.com'),
            adminPassword: self::env('ADMIN_PASSWORD', ''),
            secureCookies: self::env('SECURE_COOKIES', '0') === '1',
            logRequests: self::env('LOG_REQUESTS', '1') === '1',
            appKey: trim(self::env('APP_KEY', '')),
            previousKeys: array_values(array_filter(array_map('trim', explode(',', self::env('APP_PREVIOUS_KEYS', ''))), fn (string $k) => $k !== '')),
            production: self::env('APP_ENV', '') === 'production',
        );
    }

    public static function env(string $name, string $default): string
    {
        $v = getenv($name);
        return $v === false || $v === '' ? $default : $v;
    }

    /** KEY=value lines; # comments; variables that are already set win */
    private static function loadDotEnv(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $value = trim((string)preg_replace('/\s+#.*$/', '', $value), "\"'");
            if (getenv($key) === false) {
                putenv("$key=$value");
            }
        }
    }
}
