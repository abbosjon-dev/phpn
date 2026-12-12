<?php

declare(strict_types=1);

namespace App;

use App\Http\Context;
use Phpn\Http\Response;

/**
 * Plain PHP templates from templates/ (compiled into the binary: phpn.json "include"). Inside a template, $this is
 * the View: $this->e(), $this->date(), $this->paragraphs(), $this->asset(), $this->csrfField().
 */
final class View
{
    public function __construct(private Config $config)
    {
    }

    /**
     * A full HTML page: templates/$template.php inside templates/layout.php. For search engines and link previews,
     * $data may also hold description, canonical (a path), type (website or article) and noindex; the admin, the
     * login and error pages are never indexed.
     */
    public function page(Context $c, string $template, array $data = [], int $status = 200): Response
    {
        $data['c'] = $c;
        $content = $this->render($template, $data);
        $html = $this->render('layout', [
            'c' => $c,
            'content' => $content,
            'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? t('home.tagline'),
            'canonical' => isset($data['canonical']) ? $c->baseUrl() . $data['canonical'] : null,
            'type' => $data['type'] ?? 'website',
            'noindex' => ($data['noindex'] ?? false) || str_starts_with($template, 'admin/') || $template === 'login' || $status >= 400,
            'flash' => $c->session()?->takeFlash(),
            'siteTitle' => $this->config->title,
        ]);
        return Response::html($html, $status);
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

    /** HTML-escaped text */
    public function e(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** "2026-12-09 10:00:00" -> "December 9, 2026" (en) / "9 dekabr 2026" (uz) */
    public function date(string $stored): string
    {
        $ts = strtotime($stored . ' UTC');
        return $ts === false ? '' : \Phpn\I18n::date($ts, 'long');
    }

    /** plain text -> <p> paragraphs (blank lines) with <br> line breaks, escaped */
    public function paragraphs(string $text): string
    {
        $out = '';
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $p) {
            $out .= '<p>' . nl2br($this->e(trim($p)), false) . "</p>\n";
        }
        return $out;
    }

    /** the URL of a file in public/, with its content hash for caching */
    public function asset(string $name): string
    {
        return "/assets/$name?v=" . Assets::version($name);
    }

    public function csrfField(Context $c): string
    {
        return '<input type="hidden" name="_token" value="' . $this->e($c->csrf()) . '">';
    }
}
