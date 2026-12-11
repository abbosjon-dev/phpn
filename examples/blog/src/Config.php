<?php

declare(strict_types=1);

namespace Blog;

/**
 * Settings, read once from the environment (a .env file in the working directory is loaded first).
 *
 *   DATABASE_URL     sqlite:blog.db (default), sqlite:/data/blog.db or postgres://user:pass@host:5432/blog
 *   APP_URL          absolute base URL for links in the RSS feed (default: from the request's Host header)
 *   BLOG_TITLE       site title
 *   API_TOKEN        Bearer token for API writes (POST/PUT/PATCH/DELETE /api/posts); unset = writes disabled
 *   POSTS_PER_PAGE   posts per page (default 5)
 *   COMMENT_LIMIT    comments per client and window, e.g. "3/60" = 3 per 60 seconds (default)
 *   TRUST_PROXY      1 behind a reverse proxy (Fly.io): the client address comes from Fly-Client-IP / X-Forwarded-For
 *   SECURE_COOKIES   1 to mark cookies Secure (default: on when APP_URL starts with https://)
 *   UPLOAD_DIR       where uploaded images are stored (default: uploads, next to the working directory; /data/uploads
 *                    in the container image)
 *   UPLOAD_MAX_MB    the largest image accepted, in megabytes (default 5)
 */
final class Config
{
    public function __construct(
        public readonly string $databaseUrl = 'sqlite:blog.db',
        public readonly string $appUrl = '',
        public readonly string $title = 'phpn blog',
        public readonly string $apiToken = '',
        public readonly int $perPage = 5,
        public readonly int $commentLimit = 3,
        public readonly int $commentWindow = 60,
        public readonly bool $trustProxy = false,
        public readonly bool $secureCookies = false,
        public readonly string $uploadDir = 'uploads',
        public readonly int $uploadMaxBytes = 5 * 1048576,
    ) {
    }

    public static function fromEnv(): self
    {
        self::loadDotEnv(getcwd() . '/.env');
        $env = static fn (string $k, string $default = ''): string => ($v = getenv($k)) === false || $v === '' ? $default : $v;
        [$limit, $window] = array_map('intval', explode('/', $env('COMMENT_LIMIT', '3/60')) + [1 => '60']);
        $appUrl = rtrim($env('APP_URL'), '/');
        return new self(
            databaseUrl: $env('DATABASE_URL', 'sqlite:blog.db'),
            appUrl: $appUrl,
            title: $env('BLOG_TITLE', 'phpn blog'),
            apiToken: $env('API_TOKEN'),
            perPage: max(1, (int)$env('POSTS_PER_PAGE', '5')),
            commentLimit: max(1, $limit),
            commentWindow: max(1, $window),
            trustProxy: $env('TRUST_PROXY') === '1',
            secureCookies: $env('SECURE_COOKIES') !== '' ? $env('SECURE_COOKIES') === '1' : str_starts_with($appUrl, 'https://'),
            uploadDir: rtrim($env('UPLOAD_DIR', 'uploads'), '/') ?: '/',
            uploadMaxBytes: (int)round(max(0.01, min(100.0, (float)$env('UPLOAD_MAX_MB', '5'))) * 1048576),
        );
    }

    /** KEY=value lines; variables that are already set win */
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
            $value = trim($value, "\"'");
            if (getenv($key) === false) {
                putenv("$key=$value");
            }
        }
    }
}
