<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Environment file (.env): KEY=value lines, read once when the program starts.
 *
 *   APP_NAME="My app"        # double quotes: escapes (\n \" \\) and ${VAR} interpolation
 *   APP_KEY='raw $value'     # single quotes: taken as is
 *   export DB_URL=sqlite:app.db
 *   APP_DEBUG=true           # env('APP_DEBUG') -> true (true/false/null/empty are converted)
 *
 * Where: PHPN_ENV_FILE, else .env in the working directory, else .env in the project directory the program was
 * compiled from (so `phpn run` and `phpn test` find it). Variables already set in the real environment win
 * (systemd EnvironmentFile, docker -e, CI): the file only fills the gaps.
 */
final class Env
{
    private static bool $booted = false;
    /** @var array<string, string> what the .env file set (not overridden by the real environment) */
    public static array $loaded = [];
    /** the file that was read ('' — none) */
    public static string $file = '';

    /** load .env once ($projectDir: the project root known at compile time, a fallback for the working directory) */
    public static function boot(string $projectDir = ''): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        $explicit = getenv('PHPN_ENV_FILE');
        $candidates = $explicit !== false && $explicit !== '' ? [$explicit] : [(string)getcwd() . '/.env'];
        if ($projectDir !== '' && ($explicit === false || $explicit === '')) {
            $candidates[] = $projectDir . '/.env';
        }
        foreach ($candidates as $f) {
            if (is_file($f)) {
                self::load($f);
                return;
            }
        }
    }

    /** read a .env file: every variable not already in the environment is set (putenv), so getenv() sees it too */
    public static function load(string $path): void
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            return;
        }
        self::$file = $path;
        foreach (self::parse($text) as $k => $v) {
            if (getenv($k) === false) {
                putenv("$k=$v");
                self::$loaded[$k] = $v;
            }
        }
    }

    /** @return array<string, string> the variables of a .env text, in order */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $key)) {
                continue;
            }
            $raw = ltrim(substr($line, $eq + 1));
            if ($raw !== '' && $raw[0] === "'") {
                $end = strpos($raw, "'", 1);
                $val = $end === false ? substr($raw, 1) : substr($raw, 1, $end - 1);
            } elseif ($raw !== '' && $raw[0] === '"') {
                $val = '';
                $n = strlen($raw);
                for ($i = 1; $i < $n; $i++) {
                    $c = $raw[$i];
                    if ($c === '\\' && $i + 1 < $n) {
                        $i++;
                        $val .= match ($raw[$i]) { 'n' => "\n", 'r' => "\r", 't' => "\t", default => $raw[$i] };
                        continue;
                    }
                    if ($c === '"') {
                        break;
                    }
                    $val .= $c;
                }
                $val = self::interpolate($val, $out);
            } else {
                $hash = strpos($raw, ' #');
                $val = self::interpolate(rtrim($hash === false ? $raw : substr($raw, 0, $hash)), $out);
            }
            $out[$key] = $val;
        }
        return $out;
    }

    /** ${VAR} -> an earlier variable of the same file, else the environment */
    private static function interpolate(string $v, array $seen): string
    {
        if (!str_contains($v, '${')) {
            return $v;
        }
        return (string)preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_.]*)\}/', function (array $m) use ($seen): string {
            $e = getenv($m[1]);
            return $e !== false ? $e : (string)($seen[$m[1]] ?? '');
        }, $v);
    }

    /** env('APP_DEBUG', false): the variable, with "true"/"false"/"null"/"empty" converted; $default when unset */
    public static function get(string $key, mixed $default = null): mixed
    {
        self::boot();
        $v = getenv($key);
        if ($v === false) {
            return $default;
        }
        return match (strtolower($v)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => $v,
        };
    }
}

/**
 * Configuration: config/*.php files, each returning an array, are compiled into the program; a file is evaluated the
 * first time one of its keys is read (after .env is loaded, so env() calls in it see those values).
 *
 *   config/app.php:   return ['name' => env('APP_NAME', 'phpn'), 'mail' => ['from' => 'hi@example.com']];
 *   config('app.name')                    // 'phpn'
 *   config('app.mail.from', 'default')    // nested keys with dots; the default when missing
 *   config(['app.name' => 'Other']);      // set at runtime (tests)
 */
final class Config
{
    /** @var array<string, \Closure> file name -> fn (): array (filled in by the project bootstrap) */
    public static array $files = [];
    /** @var array<string, mixed> evaluated files and runtime overrides */
    private static array $items = [];

    private static function file(string $name): void
    {
        if (!array_key_exists($name, self::$items) && isset(self::$files[$name])) {
            Env::boot();
            $f = self::$files[$name];
            $v = $f();
            self::$items[$name] = is_array($v) ? $v : [];
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $parts = explode('.', $key);
        self::file($parts[0]);
        $cur = self::$items;
        foreach ($parts as $p) {
            if (!is_array($cur) || !array_key_exists($p, $cur)) {
                return $default;
            }
            $cur = $cur[$p];
        }
        return $cur;
    }

    public static function has(string $key): bool
    {
        $miss = new \stdClass();
        return self::get($key, $miss) !== $miss;
    }

    public static function set(string $key, mixed $value): void
    {
        $parts = explode('.', $key);
        self::file($parts[0]);
        self::$items = self::put(self::$items, $parts, $value);
    }

    /** @param list<string> $parts */
    private static function put(mixed $arr, array $parts, mixed $value): array
    {
        $arr = is_array($arr) ? $arr : [];
        $k = array_shift($parts);
        $arr[$k] = $parts === [] ? $value : self::put($arr[$k] ?? [], $parts, $value);
        return $arr;
    }

    /** @return array<string, mixed> every configuration file, evaluated */
    public static function all(): array
    {
        foreach (array_keys(self::$files) as $name) {
            self::file($name);
        }
        return self::$items;
    }
}
