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
 *   COMMENT_MODERATION  1 (default): new comments wait for an admin's approval (/admin/comments); 0: shown at once.
 *                    Only the starting value: Admin, Comments, Settings changes it (hold all, first-time commenters,
 *                    comments with many links, or none) and keeps it in the database
 *   MAIL_DRIVER      log (.eml files in MAIL_DIR) or smtp (MAIL_HOST, MAIL_PORT, MAIL_ENCRYPTION, MAIL_USERNAME,
 *                    MAIL_PASSWORD, MAIL_FROM; docs/server/mail.md): comment notifications by e-mail. Unset: no e-mail
 *   MAIL_DIR         where the log driver writes its .eml files (default storage/mail)
 *   MAIL_QUEUE       database: messages wait in the mail_queue table and `blog queue:work` sends them; unset: sent
 *                    while the request waits
 *   TRUST_PROXY      1 behind a reverse proxy (Fly.io): the client address comes from Fly-Client-IP / X-Forwarded-For
 *   SECURE_COOKIES   1 to mark cookies Secure (default: on when APP_URL starts with https://)
 *   UPLOAD_DIR       where uploaded images are stored (default: uploads, next to the working directory; /data/uploads
 *                    in the container image)
 *   UPLOAD_MAX_MB    the largest image accepted, in megabytes (default 5)
 *   IMPORT_MAX_MB    the largest ZIP archive /admin/import accepts, in megabytes (default 50)
 *   VIEW_FLUSH_SECONDS  post views are counted in memory and written every N seconds (default 10; 0: at once)
 *   APP_KEY          the application key ("base64:" + 32 random bytes; `./blog key:generate`): encrypts the 2FA secrets
 *                    and signs the session cookie. Required with APP_ENV=production; in development one is generated
 *                    into .env when it is missing
 *   APP_PREVIOUS_KEYS  keys APP_KEY replaced, comma-separated, newest first: still accepted while data is re-encrypted
 *                    (`./blog secrets:reencrypt`, see README.md "Key rotation")
 *   APP_ENV          production (the container image) or development (default)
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
        public readonly bool $commentModeration = true,
        /** whether MAIL_DRIVER is set: comment notifications are e-mailed */
        public readonly bool $mail = false,
        /** '' (no mail), log or smtp */
        public readonly string $mailDriver = '',
        public readonly string $mailDir = 'storage/mail',
        /** MAIL_QUEUE=database: mail goes through the mail_queue table and `blog queue:work` */
        public readonly bool $mailQueue = false,
        public readonly bool $trustProxy = false,
        public readonly bool $secureCookies = false,
        public readonly string $uploadDir = 'uploads',
        public readonly int $uploadMaxBytes = 5 * 1048576,
        public readonly string $appKey = '',
        /** @var list<string> */
        public readonly array $previousKeys = [],
        public readonly bool $production = false,
        public readonly int $viewFlushSeconds = 10,
        public readonly int $importMaxBytes = 50 * 1048576,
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
            commentModeration: $env('COMMENT_MODERATION', '1') !== '0',
            mail: $env('MAIL_DRIVER') !== '',
            mailDriver: strtolower($env('MAIL_DRIVER')),
            mailDir: rtrim($env('MAIL_DIR', 'storage/mail'), '/') ?: '/',
            mailQueue: strtolower($env('MAIL_QUEUE')) === 'database',
            trustProxy: $env('TRUST_PROXY') === '1',
            secureCookies: $env('SECURE_COOKIES') !== '' ? $env('SECURE_COOKIES') === '1' : str_starts_with($appUrl, 'https://'),
            uploadDir: rtrim($env('UPLOAD_DIR', 'uploads'), '/') ?: '/',
            uploadMaxBytes: (int)round(max(0.01, min(100.0, (float)$env('UPLOAD_MAX_MB', '5'))) * 1048576),
            appKey: trim($env('APP_KEY')),
            previousKeys: array_values(array_filter(array_map('trim', explode(',', $env('APP_PREVIOUS_KEYS'))), fn (string $k) => $k !== '')),
            production: strtolower($env('APP_ENV')) === 'production',
            viewFlushSeconds: max(0, (int)$env('VIEW_FLUSH_SECONDS', '10')),
            importMaxBytes: (int)round(max(0.01, min(1024.0, (float)$env('IMPORT_MAX_MB', '50'))) * 1048576),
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
