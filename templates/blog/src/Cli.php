<?php

declare(strict_types=1);

namespace App;

use App\Http\App;
use Phpn\AppKey;
use Phpn\Http\Request;
use Phpn\Http\Server;

/** The command line: ./__APP_NAME__ [serve] | migrate | user:create | key:generate | schedule:run | health */
final class Cli
{
    private const USAGE = <<<'TXT'
        Usage: __APP_NAME__ [command]

          serve [--host 127.0.0.1] [--port 8080]
                       (the default) migrate the database, create the first admin if there is none, start the server
          migrate      run the pending database migrations
          user:create <email> [name]
                       create an admin, or set a new password (read from ADMIN_PASSWORD or the terminal)
          key:generate [--show]
                       write a new application key (APP_KEY) to .env when it has none; --show only prints one
          schedule:run
                       publish the scheduled posts that are due (the server also does it before each request; for cron)
          health [--port 8080]
                       exit 0 when the server on this machine answers /health (container health checks)

        Settings come from the environment or a .env file: BLOG_TITLE, DATABASE_PATH (blog.db), HOST, PORT,
        ADMIN_EMAIL, ADMIN_PASSWORD, SECURE_COOKIES, LOG_REQUESTS, APP_KEY, APP_ENV.

        TXT;

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $command = $argv[1] ?? 'serve';
        $args = array_slice($argv, 2);
        if (str_starts_with($command, '--')) { // ./blog --port 9000
            [$command, $args] = ['serve', array_slice($argv, 1)];
        }
        try {
            return match ($command) {
                'serve' => self::serve($args),
                'migrate' => self::migrate(),
                'user:create' => self::createUser($args),
                'key:generate' => self::keyGenerate($args),
                'schedule:run' => self::scheduleRun(),
                'health' => self::health($args),
                'help', '-h' => self::help(0),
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

    /** a status line, on stderr: unbuffered, next to the request log (docker logs shows both) */
    private static function say(string $line): void
    {
        fwrite(STDERR, $line . "\n");
    }

    /** --name value or --name=value */
    private static function option(array $args, string $name, string $default): string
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

    private static function serve(array $args): int
    {
        $config = Config::fromEnv();
        $encrypter = Keys::encrypter($config);
        $db = new Database($config->databasePath);
        self::runMigrations($db);
        self::firstAdmin($config, $db);

        $host = self::option($args, 'host', $config->host);
        $port = (int)self::option($args, 'port', (string)$config->port);
        $app = new App($config, $db, $encrypter);
        $server = new Server();
        $server->log = $config->logRequests;
        $server->use(static fn (Request $r) => $app->handle($r));
        $server->listen($host, $port, onReady: static function (string $address): void {
            self::say("Listening on http://$address (Ctrl+C to stop)");
        });
        return 0;
    }

    private static function migrate(): int
    {
        self::runMigrations(new Database(Config::fromEnv()->databasePath));
        return 0;
    }

    /** publishes the scheduled posts that are due; running it twice (or next to the server) publishes each once */
    private static function scheduleRun(): int
    {
        $n = (new Posts(new Database(Config::fromEnv()->databasePath)))->publishDue();
        echo "Scheduled posts published: $n\n";
        return 0;
    }

    private static function runMigrations(Database $db): void
    {
        $ran = (new Migrator($db))->migrate();
        if ($ran) {
            self::say('Migrated: ' . implode(', ', $ran));
        }
    }

    /** the first start: an admin account (ADMIN_EMAIL / ADMIN_PASSWORD, or a generated password) and a first post */
    private static function firstAdmin(Config $config, Database $db): void
    {
        $users = new Users($db);
        if ($users->count() > 0) {
            return;
        }
        $password = $config->adminPassword !== '' ? $config->adminPassword : bin2hex(random_bytes(6));
        $users->save($config->adminEmail, 'Admin', $password);
        self::say("Admin account: {$config->adminEmail}" . ($config->adminPassword === '' ? " / password: $password (generated: write it down)" : ''));
        $posts = new Posts($db);
        locale(App::defaultLocale());
        if ($posts->count() === 0) {
            $posts->create(['title' => t('welcome.title'), 'body' => t('welcome.body'), 'published' => true]);
        }
    }

    private static function createUser(array $args): int
    {
        $email = $args[0] ?? '';
        if ($email === '' || str_starts_with($email, '-')) {
            return self::help(1, "user:create needs an e-mail address\n\n");
        }
        $config = Config::fromEnv();
        $password = $config->adminPassword;
        if ($password === '') {
            fwrite(STDERR, 'Password: ');
            $password = trim((string)fgets(STDIN));
        }
        $db = new Database($config->databasePath);
        (new Migrator($db))->migrate();
        $id = (new Users($db))->save($email, $args[1] ?? 'Admin', $password);
        echo "User #$id ($email) saved.\n";
        return 0;
    }

    private static function keyGenerate(array $args): int
    {
        if (in_array('--show', $args, true)) {
            echo AppKey::generate(), "\n";
            return 0;
        }
        $file = getcwd() . '/.env';
        $before = is_file($file) ? (string)file_get_contents($file) : '';
        AppKey::writeEnv($file);
        self::say($before !== (string)file_get_contents($file) ? "APP_KEY written to $file" : "$file already has an APP_KEY: kept it");
        return 0;
    }

    private static function health(array $args): int
    {
        $port = (int)self::option($args, 'port', (string)Config::fromEnv()->port);
        $sock = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 3);
        if ($sock === false) {
            fwrite(STDERR, "health: cannot connect to port $port\n");
            return 1;
        }
        fwrite($sock, "GET /health HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $reply = (string)stream_get_contents($sock);
        fclose($sock);
        $ok = str_starts_with($reply, 'HTTP/1.1 200');
        fwrite($ok ? STDOUT : STDERR, $ok ? "ok\n" : "health: unhealthy\n");
        return $ok ? 0 : 1;
    }
}
