<?php

declare(strict_types=1);

namespace App;

/**
 * The files of public/, compiled into the binary: each include has a path known at build time, so phpn embeds the
 * file. The binary needs no files next to it. Add a file: a line in TYPES and a case below.
 */
final class Assets
{
    public const TYPES = [
        'style.css' => 'text/css; charset=utf-8',
        'favicon.svg' => 'image/svg+xml',
    ];

    /** @var array<string, string> */
    private static array $cache = [];

    public static function get(string $name): ?string
    {
        if (!isset(self::TYPES[$name])) {
            return null;
        }
        if (!isset(self::$cache[$name])) {
            ob_start();
            switch ($name) {
                case 'style.css':
                    include __DIR__ . '/../public/style.css';
                    break;
                case 'favicon.svg':
                    include __DIR__ . '/../public/favicon.svg';
                    break;
            }
            self::$cache[$name] = (string)ob_get_clean();
        }
        return self::$cache[$name];
    }

    /** a short content hash, for cache-busting URLs */
    public static function version(string $name): string
    {
        return substr(md5(self::get($name) ?? ''), 0, 10);
    }
}
