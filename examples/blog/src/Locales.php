<?php

declare(strict_types=1);

namespace Blog;

/**
 * The languages of the site. The interface has a translation for each (lang/<locale>.json); posts are written in the
 * default language and may have a translation per other language (post_translations, migration 019). Public pages
 * in the default language have plain addresses (/posts/hello); the others carry the language first (/uz/posts/salom).
 */
final class Locales
{
    public const DEFAULT = 'en';
    public const ALL = ['en', 'uz'];

    /** whether $locale is one of the site's languages */
    public static function valid(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::ALL, true);
    }

    /** the languages posts can be translated into (all but the default) */
    public static function others(): array
    {
        return array_values(array_filter(self::ALL, static fn (string $l): bool => $l !== self::DEFAULT));
    }

    /** "" for the default language, "/uz" for the others */
    public static function prefix(string $locale): string
    {
        return $locale === self::DEFAULT ? '' : "/$locale";
    }

    /** a site path in a language: path('uz', '/tags') = "/uz/tags", path('uz', '/') = "/uz" */
    public static function path(string $locale, string $path): string
    {
        $prefix = self::prefix($locale);
        return $prefix !== '' && $path === '/' ? $prefix : $prefix . $path;
    }

    /**
     * The language of a request path and the path without it: "/uz/posts/x" -> ["uz", "/posts/x"], "/uz" -> ["uz",
     * "/"]; paths without a language prefix (and "/en/...": the default language has none) -> [null, path].
     * @return array{?string, string}
     */
    public static function split(string $path): array
    {
        foreach (self::others() as $l) {
            if ($path === "/$l" || $path === "/$l/") {
                return [$l, '/'];
            }
            if (str_starts_with($path, "/$l/")) {
                return [$l, substr($path, strlen($l) + 1)];
            }
        }
        return [null, $path];
    }

    /** whether a path (without its language prefix) has versions per language: home, posts, tags, search, feeds */
    public static function localizable(string $path): bool
    {
        return $path === '/' || $path === '/tags' || $path === '/search' || $path === '/feed.xml' || $path === '/atom.xml'
            || preg_match('#^/(posts|tags)/[^/]+$#', $path) === 1 || preg_match('#^/posts/[^/]+/comments$#', $path) === 1;
    }
}
