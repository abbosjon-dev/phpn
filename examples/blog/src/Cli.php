<?php

declare(strict_types=1);

namespace Blog;

use Blog\Http\App;
use Phpn\AppKey;
use Phpn\Http\Request;
use Phpn\Http\Server;

/** The command line: ./blog serve | migrate | seed | user:create | key:generate | schedule:run | activity:prune | health */
final class Cli
{
    private const USAGE = <<<'TXT'
        Usage: blog <command> [options]

          serve [--host 127.0.0.1] [--port 8080] [--workers 1] [--migrate]
                                 start the web server (PORT, HOST, WEB_CONCURRENCY in the environment work too)
          migrate                run the pending database migrations
          migrate:status         list the migrations and when they ran
          seed                   demo content and an admin account (ADMIN_EMAIL, ADMIN_PASSWORD; a password is
                                 generated and printed when ADMIN_PASSWORD is not set)
          user:create <email> [name] [--role admin|editor]
                                 create a user (an admin unless --role editor), or set a new password (read
                                 from BLOG_PASSWORD or stdin) and, with --role, the role
          schedule:run           publish the scheduled posts that are due (the feeds and the sitemap follow) and
                                 prune the activity log; safe to run every minute from cron, and twice at once
          activity:prune [--days N]
                                 remove activity log entries older than the retention setting (or N days)
          user:2fa-off <email>   turn off two-factor authentication of an account (lost authenticator and codes)
          2fa:code <secret> [--time T] [--digits N]
                                 the TOTP code of a Base32 secret now (or at Unix time T), to check an authenticator
          key:generate [--show] [--force] [--rotate]
                                 write a new application key (APP_KEY) to .env; --show only prints one, --rotate
                                 replaces the key and keeps the old one in APP_PREVIOUS_KEYS
          secrets:reencrypt      encrypt the stored 2FA secrets with the current APP_KEY (after a key rotation)
          health [--port 8080]   exit 0 when the server on this machine answers /api/health (container checks)
          queue:work [--once] [--sleep 2]
                                 send the e-mails waiting in the mail queue (MAIL_QUEUE=database); --once: the
                                 messages due now, then exit
          mail:test <address>    send a test e-mail with MAIL_DRIVER (log: an .eml file in MAIL_DIR; smtp)

        Database: DATABASE_URL (default sqlite:blog.db), e.g. sqlite:/data/blog.db or postgres://user:pass@host/blog
        Key: APP_KEY (required with APP_ENV=production; generated into .env in development), APP_PREVIOUS_KEYS
        Mail: MAIL_DRIVER (log, smtp), MAIL_DIR, MAIL_QUEUE=database, MAIL_HOST, MAIL_PORT, MAIL_ENCRYPTION, MAIL_FROM

        TXT;

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        $args = array_slice($argv, 2);
        try {
            return match ($command) {
                'serve' => self::serve($args),
                'migrate' => self::migrate(),
                'migrate:status' => self::status(),
                'seed' => self::seed(),
                'user:create' => self::createUser($args),
                'schedule:run' => self::scheduleRun(),
                'activity:prune' => self::activityPrune($args),
                'user:2fa-off' => self::twoFactorOff($args),
                '2fa:code' => self::totpCode($args),
                'key:generate' => self::keyGenerate($args),
                'secrets:reencrypt' => self::reencrypt(),
                'health' => self::health($args),
                'queue:work' => self::queueWork($args),
                'mail:test' => self::mailTest($args),
                'help', '--help', '-h' => self::help(0),
                default => self::help(1, "Unknown command: $command\n\n"),
            };
        } catch (\Throwable $e) {
            fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    private static function help(int $code, string $prefix = ''): int
    {
        fwrite($code === 0 ? STDOUT : STDERR, $prefix . self::USAGE);
        return $code;
    }

    /** --name value or --name=value */
    private static function option(array $args, string $name, ?string $default = null): ?string
    {
        foreach ($args as $i => $a) {
            if ($a === "--$name") {
                return $args[$i + 1] ?? $default;
            }
            if (str_starts_with($a, "--$name=")) {
                return substr($a, strlen($name) + 3);
            }
        }
        return $default;
    }

    private static function env(string $name, string $default): string
    {
        $v = getenv($name);
        return $v === false || $v === '' ? $default : $v;
    }

    private static function serve(array $args): int
    {
        $config = Config::fromEnv();
        $host = (string)self::option($args, 'host', self::env('HOST', '127.0.0.1'));
        $port = (int)self::option($args, 'port', self::env('PORT', '8080'));
        $workers = max(1, (int)self::option($args, 'workers', self::env('WEB_CONCURRENCY', '1')));
        $encrypter = Keys::encrypter($config); // before the fork: every worker uses the same key
        if (in_array('--migrate', $args, true)) {
            self::runMigrations(new Database($config->databaseUrl), $config);
        }

        $server = new Server();
        $server->log = self::env('LOG_REQUESTS', '1') === '1';
        // each worker process opens its own database connection (after the fork)
        $app = null;
        $server->use(static function (Request $r) use (&$app, $config, $encrypter) {
            $app ??= new App($config, new Database($config->databaseUrl), $encrypter);
            return $app->handle($r);
        });
        $server->listen($host, $port, onReady: static function (string $address) use ($workers, $config): void {
            fwrite(STDERR, "blog: http://$address (" . ($workers > 1 ? "$workers workers, " : '')
                . preg_replace('/:\/\/[^@]*@/', '://***@', $config->databaseUrl) . ")\n");
        }, workers: $workers);
        return 0;
    }

    private static function migrate(): int
    {
        $config = Config::fromEnv();
        self::runMigrations(new Database($config->databaseUrl), $config);
        return 0;
    }

    private static function runMigrations(Database $db, Config $config): void
    {
        $ran = (new Migrator($db, Keys::optional($config)))->migrate();
        echo $ran ? 'Migrated: ' . implode(', ', $ran) . "\n" : "Nothing to migrate.\n";
        if (in_array('005_posts_full_text_search', $ran, true)) {
            echo $db->fullText() ? "Search: SQLite FTS5\n" : "Search: LIKE (no FTS5 in this SQLite / PostgreSQL)\n";
        }
    }

    private static function status(): int
    {
        foreach ((new Migrator(new Database(Config::fromEnv()->databaseUrl)))->status() as $name => $at) {
            printf("%-40s %s\n", $name, $at ?? 'pending');
        }
        return 0;
    }

    private static function seed(): int
    {
        $db = new Database(Config::fromEnv()->databaseUrl);
        $result = (new Seeder($db))->run(self::env('ADMIN_EMAIL', 'admin@example.com'), getenv('ADMIN_PASSWORD') ?: null);
        if ($result === null) {
            echo "The database already has posts: nothing seeded.\n";
            return 0;
        }
        echo "Seeded {$result['posts']} posts and {$result['comments']} comments.\n";
        if ($result['translations'] > 0) {
            echo "Translations: {$result['translations']} (" . implode(', ', Locales::others()) . ").\n";
        }
        echo "Admin: {$result['email']}" . ($result['generated'] ? " / password: {$result['password']} (generated: write it down)" : '') . "\n";
        return 0;
    }

    /** the arguments that are not options (--name value, --name=value, --flag) */
    private static function positional(array $args, array $withValue): array
    {
        $out = [];
        for ($i = 0; $i < count($args); $i++) {
            if (str_starts_with($args[$i], '--')) {
                if (in_array(substr($args[$i], 2), $withValue, true)) {
                    $i++; // its value
                }
                continue;
            }
            $out[] = $args[$i];
        }
        return $out;
    }

    private static function createUser(array $args): int
    {
        $role = self::option($args, 'role');
        $args = self::positional($args, ['role']);
        $email = $args[0] ?? '';
        if ($email === '' || str_starts_with($email, '-')) {
            return self::help(1, "user:create needs an e-mail address\n\n");
        }
        if ($role !== null && !in_array($role, Users::ROLES, true)) {
            return self::help(1, "user:create: --role is admin or editor\n\n");
        }
        $password = getenv('BLOG_PASSWORD');
        if ($password === false || $password === '') {
            fwrite(STDERR, 'Password: ');
            $password = trim((string)fgets(STDIN));
        }
        $db = new Database(Config::fromEnv()->databaseUrl);
        $users = new Users($db);
        $existing = $users->findByEmail($email);
        $id = $users->save($email, $args[1] ?? 'Admin', $password, $role);
        $user = $users->find($id);
        $log = new ActivityLog($db);
        if ($existing === null) {
            $log->system('cli', 'user.created', 'user', $id, (string)$user['email'], ['role' => $user['role']]);
        } else {
            $log->system('cli', 'user.updated', 'user', $id, (string)$user['email'], ['password' => true]);
            if ($existing['role'] !== $user['role']) {
                $log->system('cli', 'user.role_changed', 'user', $id, (string)$user['email'], ['from' => $existing['role'], 'to' => $user['role']]);
            }
        }
        echo "User #$id ($email, {$user['role']}) saved.\n";
        return 0;
    }

    /**
     * Publishes the scheduled posts that are due (each logged, the feed and sitemap caches dropped) and prunes the
     * activity log. Running it twice, or at the same time as a server that does the same before requests, publishes
     * each post once.
     */
    private static function scheduleRun(): int
    {
        $db = new Database(Config::fromEnv()->databaseUrl);
        $log = new ActivityLog($db);
        $published = (new Posts($db))->publishDue();
        foreach ($published as $p) {
            $log->system('scheduler', 'post.published', 'post', $p['id'], $p['title'], ['scheduled_for' => Post::iso($p['publish_at'])]);
            echo "Published #{$p['id']}: {$p['title']} (scheduled for " . Post::iso($p['publish_at']) . ")\n";
        }
        $days = ActivityLog::retention(new Settings($db));
        $pruned = $log->prune($days);
        if ($pruned > 0) {
            $log->system('scheduler', 'activity.pruned', null, null, "$pruned entries older than $days days", ['removed' => $pruned, 'days' => $days]);
        }
        echo 'Scheduled posts published: ' . count($published) . "; activity log entries pruned: $pruned.\n";
        return 0;
    }

    private static function activityPrune(array $args): int
    {
        $db = new Database(Config::fromEnv()->databaseUrl);
        $given = self::option($args, 'days');
        if ($given !== null && !ctype_digit($given)) {
            return self::help(1, "activity:prune: --days takes a number of days\n\n");
        }
        $days = $given !== null ? (int)$given : ActivityLog::retention(new Settings($db));
        if ($days === 0) {
            echo "Retention is 0 (keep everything): nothing pruned.\n";
            return 0;
        }
        $log = new ActivityLog($db);
        $n = $log->prune($days);
        $log->system('cli', 'activity.pruned', null, null, "$n entries older than $days days", ['removed' => $n, 'days' => $days]);
        echo "Pruned $n activity log entries older than $days days.\n";
        return 0;
    }

    private static function twoFactorOff(array $args): int
    {
        $db = new Database(Config::fromEnv()->databaseUrl);
        $user = (new Users($db))->findByEmail($args[0] ?? '');
        if ($user === null) {
            fwrite(STDERR, 'No user with the e-mail address ' . ($args[0] ?? '') . "\n");
            return 1;
        }
        (new TwoFactor($db))->disable($user['id']);
        echo "Two-factor authentication of {$user['email']} is off.\n";
        return 0;
    }

    private static function keyGenerate(array $args): int
    {
        $key = AppKey::generate();
        if (in_array('--show', $args, true)) {
            echo "$key\n";
            return 0;
        }
        $file = getcwd() . '/.env';
        $had = is_file($file) && preg_match('/^[ \t]*APP_KEY[ \t]*=[ \t]*[^\s#]/m', (string)file_get_contents($file));
        $rotate = in_array('--rotate', $args, true);
        $written = AppKey::writeEnv($file, $key, in_array('--force', $args, true), $rotate);
        if ($written !== $key) {
            fwrite(STDERR, "$file already has an APP_KEY: kept it (--rotate makes a new one and keeps the old one in APP_PREVIOUS_KEYS)\n");
            return 1;
        }
        echo ($had ? ($rotate ? 'New APP_KEY written, the old one moved to APP_PREVIOUS_KEYS' : 'APP_KEY replaced') : 'APP_KEY written')
            . " in $file" . ($rotate ? ": run ./blog secrets:reencrypt next" : '') . "\n";
        return 0;
    }

    private static function reencrypt(): int
    {
        $config = Config::fromEnv();
        $db = new Database($config->databaseUrl);
        [$plain, $rotated] = $db->transaction(fn (Database $db): array => TwoFactor::encryptStored($db, Keys::encrypter($config)));
        echo "2FA secrets: $rotated re-encrypted with the current key" . ($plain ? ", $plain encrypted" : '') . ".\n";
        if ($config->previousKeys !== []) {
            echo "Once every server runs with the new key, APP_PREVIOUS_KEYS can be removed (old session cookies then stop working).\n";
        }
        return 0;
    }

    /** delivers the mail queue: a loop (SIGTERM / Ctrl-C ends it), or once with --once */
    private static function queueWork(array $args): int
    {
        $config = Config::fromEnv();
        if ($config->mailDriver === '') {
            fwrite(STDERR, "queue:work: MAIL_DRIVER is not set: nothing can be sent\n");
            return 1;
        }
        $mailer = new Mailer(new Database($config->databaseUrl), $config);
        $log = static function (string $line): void {
            echo '[' . gmdate('Y-m-d H:i:s') . "] $line\n";
        };
        $sleep = max(1, (int)self::option($args, 'sleep', '2'));
        $once = in_array('--once', $args, true);
        do {
            [$sent, $failed] = $mailer->work(50, $log);
            if ($once) {
                $c = $mailer->queueCounts();
                echo "Sent $sent, failed $failed; waiting {$c['waiting']}, given up {$c['failed']}.\n";
                return $failed > 0 ? 1 : 0;
            }
            if ($sent + $failed === 0) {
                sleep($sleep);
            }
        } while (true);
    }

    private static function mailTest(array $args): int
    {
        $to = $args[0] ?? '';
        if ($to === '' || str_starts_with($to, '-')) {
            return self::help(1, "mail:test needs an e-mail address\n\n");
        }
        $config = Config::fromEnv();
        if ($config->mailDriver === '') {
            fwrite(STDERR, "mail:test: MAIL_DRIVER is not set (log or smtp)\n");
            return 1;
        }
        $message = (new \Phpn\MailMessage())->to($to)->subject("Test e-mail from {$config->title}")
            ->text("This is a test e-mail from {$config->title} (MAIL_DRIVER={$config->mailDriver}).\n");
        $where = (new Mailer(null, $config))->deliver($message);
        echo "Sent to $to: $where\n";
        return 0;
    }

    private static function totpCode(array $args): int
    {
        $secret = $args[0] ?? '';
        if ($secret === '' || str_starts_with($secret, '-')) {
            return self::help(1, "2fa:code needs a Base32 secret\n\n");
        }
        $time = self::option($args, 'time');
        $digits = (int)self::option($args, 'digits', (string)Totp::DIGITS);
        echo Totp::code($secret, $time !== null ? (int)$time : time(), max(6, min(8, $digits))), "\n";
        return 0;
    }

    private static function health(array $args): int
    {
        $port = (int)self::option($args, 'port', self::env('PORT', '8080'));
        $sock = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 3);
        if ($sock === false) {
            fwrite(STDERR, "health: cannot connect to port $port\n");
            return 1;
        }
        fwrite($sock, "GET /api/health HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $reply = (string)stream_get_contents($sock);
        fclose($sock);
        $ok = str_starts_with($reply, 'HTTP/1.1 200');
        fwrite($ok ? STDOUT : STDERR, ($ok ? substr($reply, (int)strpos($reply, "\r\n\r\n") + 4) : "health: unhealthy\n"));
        return $ok ? 0 : 1;
    }
}
