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
    public function __construct(private Config $config)
    {
    }

    /** a full HTML page: templates/$template.php inside templates/layout.php */
    public function page(Context $c, string $template, array $data = [], int $status = 200): Response
    {
        $data['c'] = $c;
        $content = $this->render($template, $data);
        $flash = $c->session()?->takeFlash();
        $html = $this->render('layout', [
            'c' => $c,
            'content' => $content,
            'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? null,
            'wide' => str_starts_with($template, 'admin/'),
            'flash' => $flash,
            'siteTitle' => $this->config->title,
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

    public function csrfField(Context $c): string
    {
        return '<input type="hidden" name="_token" value="' . $this->e($c->csrf()) . '">';
    }

    /** the current URL with other query values (pagination links keep ?q= and friends) */
    public function query(Context $c, array $changes): string
    {
        $q = array_filter(array_merge($c->request->query, $changes), static fn ($v): bool => $v !== null && $v !== '' && $v !== 1);
        return $c->request->path . ($q ? '?' . http_build_query($q) : '');
    }
}
