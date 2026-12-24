<?php

declare(strict_types=1);

namespace Blog;

use Blog\Http\Context;
use Phpn\Http\Response;

/**
 * Plain PHP templates from templates/ (compiled into the binary). Inside a template, $this is the View: use
 * $this->e(), $this->date(), $this->asset(), $this->csrfField() and $this->partial().
 */
final class View
{
    /** @var ?\Closure(): int the number of comments waiting for moderation (the badge in the admin's header) */
    public ?\Closure $pending = null;

    public function __construct(private Config $config)
    {
    }

    /** pages search engines should not list: the admin, login, search results, errors */
    private const NOINDEX = ['login', 'login-2fa', 'search', 'error'];

    /**
     * A full HTML page: templates/$template.php inside templates/layout.php. $data['seo'] describes the page for
     * search engines and link previews (see the layout): canonical (a path), type (website, article, profile), image
     * (url, width, height, alt), card, article (published, modified, author, tags), feeds, jsonLd, noindex.
     * $data['scripts']: files of public/ the page loads (the admin always gets admin.js).
     */
    public function page(Context $c, string $template, array $data = [], int $status = 200): Response
    {
        $data['c'] = $c;
        $content = $this->render($template, $data);
        $flash = $c->session()?->takeFlash();
        $seo = (array)($data['seo'] ?? []);
        $seo['noindex'] = ($seo['noindex'] ?? false) || str_starts_with($template, 'admin/') || in_array($template, self::NOINDEX, true) || $status >= 400;
        $html = $this->render('layout', [
            'c' => $c,
            'content' => $content,
            'seo' => $seo,
            'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? null,
            'wide' => str_starts_with($template, 'admin/'),
            'flash' => $flash,
            'pending' => $c->user() !== null && $this->pending !== null ? ($this->pending)() : 0,
            'siteTitle' => $this->config->title,
            'scripts' => array_values(array_filter((array)($data['scripts'] ?? []), static fn (mixed $s): bool => is_string($s) && isset(Assets::TYPES[$s]))),
        ]);
        return Response::html($html, $status);
    }

    /** a template without the layout */
    public function partial(string $template, array $data = []): string
    {
        return $this->render($template, $data);
    }

    private function render(string $__template, array $__data): string
    {
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            include __DIR__ . '/../templates/' . $__template . '.php';
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string)ob_get_clean();
    }

    /**
     * The language switcher's link to $locale: the page's version in that language when it has one (alternates), the
     * language's home page for a page of posts without one, otherwise this page with ?lang= (the interface only).
     * @param array<string, string> $alternates language => path
     */
    public function languageLink(Context $c, string $locale, array $alternates): string
    {
        $localizable = Locales::localizable($c->request->path);
        if (isset($alternates[$locale])) {
            $path = $alternates[$locale];
        } elseif ($localizable && $locale !== Locales::DEFAULT) {
            $path = Locales::path($locale, '/');
        } elseif ($localizable) {
            $path = $c->request->path;
        } else {
            return $this->query($c, ['lang' => $locale]);
        }
        // an address without a prefix shows the interface in the remembered language: ?lang= sets it too
        return $locale === Locales::DEFAULT ? $path . '?lang=' . $locale : $path;
    }

    public function e(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** "2026-12-09 10:00:00" -> "Dec 9, 2026" (en) / "9-dekabr, 2026" (uz) */
    public function date(?string $stored): string
    {
        if ($stored === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $stored, $m)) {
            return '';
        }
        return t('date.format', day: (int)$m[3], month: t('month.' . (int)$m[2]), year: $m[1]);
    }

    /** URL of a file in public/, with its content hash for caching */
    public function asset(string $name): string
    {
        return "/assets/$name?v=" . Assets::version($name);
    }

    /**
     * A JSON-LD block. JSON_HEX_TAG / _AMP / _APOS / _QUOT write <, >, &, ' and " as \u00XX, so no text (a post
     * title with "</script>") can end the script element early.
     */
    public function jsonLd(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
        return "<script type=\"application/ld+json\">\n" . $json . "\n</script>";
    }

    public function csrfField(Context $c): string
    {
        return '<input type="hidden" name="_token" value="' . $this->e($c->csrf()) . '">';
    }

    /** the current URL with other query values (pagination links keep ?q= and friends) */
    public function query(Context $c, array $changes): string
    {
        $q = array_filter(array_merge($c->request->query, $changes), static fn ($v): bool => $v !== null && $v !== '' && $v !== 1);
        return $c->url($c->request->path) . ($q ? '?' . http_build_query($q) : '');
    }
}
