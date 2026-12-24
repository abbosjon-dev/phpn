<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $content
 * @var ?string $title
 * @var ?string $description
 * @var ?string $flash
 * @var bool $wide
 * @var string $siteTitle
 * @var int $pending comments waiting for moderation (signed in only; the badge next to "Comments")
 * @var list<string> $scripts scripts of public/ this page needs (gallery.js: the lightbox)
 * @var array{canonical?: string, type?: string, image?: ?array{url: string, width: int, height: int, alt?: string}, card?: ?string,
 *   article?: array{published: string, modified: string, author: ?string, tags: list<string>}, feeds?: list<array{title: string, href: string}>,
 *   jsonLd?: ?array, noindex: bool, alternates?: array<string, string>} $seo alternates: language => path of every version of
 *   the page (hreflang links, x-default: the default language; the language switcher goes there)
 */
$user = $c->user();
$path = $c->request->path;
$base = $c->baseUrl();
$pageTitle = $title !== null ? "$title · $siteTitle" : $siteTitle;
$metaDescription = $description ?? t('home.tagline');
$canonical = isset($seo['canonical']) ? $base . $seo['canonical'] : null;
// link previews: the page's own picture, or the default one (/og-image.png, drawn from the site's title)
$image = ($seo['image'] ?? null) ?? ['url' => '/og-image.png', 'width' => 1200, 'height' => 630, 'alt' => $siteTitle];
$card = ($seo['card'] ?? null) ?? 'summary_large_image';
$alternates = $seo['alternates'] ?? [];
?>
<!doctype html>
<html lang="<?= locale() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $this->e($pageTitle) ?></title>
<meta name="description" content="<?= $this->e($metaDescription) ?>">
<?php if ($seo['noindex']): ?>
<meta name="robots" content="noindex, nofollow">
<?php endif ?>
<?php if ($canonical !== null): ?>
<link rel="canonical" href="<?= $this->e($canonical) ?>">
<?php endif ?>
<meta property="og:site_name" content="<?= $this->e($siteTitle) ?>">
<meta property="og:type" content="<?= $this->e($seo['type'] ?? 'website') ?>">
<meta property="og:title" content="<?= $this->e($title ?? $siteTitle) ?>">
<meta property="og:description" content="<?= $this->e($metaDescription) ?>">
<?php if ($canonical !== null): ?>
<meta property="og:url" content="<?= $this->e($canonical) ?>">
<?php endif ?>
<meta property="og:image" content="<?= $this->e($base . $image['url']) ?>">
<meta property="og:image:width" content="<?= (int)$image['width'] ?>">
<meta property="og:image:height" content="<?= (int)$image['height'] ?>">
<meta property="og:image:alt" content="<?= $this->e($image['alt'] ?? $title ?? $siteTitle) ?>">
<meta property="og:locale" content="<?= $c->contentLocale === 'uz' ? 'uz_UZ' : 'en_US' ?>">
<?php foreach ($alternates as $l => $href): if ($l !== $c->contentLocale): ?>
<meta property="og:locale:alternate" content="<?= $l === 'uz' ? 'uz_UZ' : 'en_US' ?>">
<?php endif; endforeach ?>
<?php if (isset($seo['article'])): ?>
<meta property="article:published_time" content="<?= $this->e($seo['article']['published']) ?>">
<meta property="article:modified_time" content="<?= $this->e($seo['article']['modified']) ?>">
<?php if ($seo['article']['author'] !== null): ?>
<meta property="article:author" content="<?= $this->e($seo['article']['author']) ?>">
<?php endif ?>
<?php foreach ($seo['article']['tags'] as $tag): ?>
<meta property="article:tag" content="<?= $this->e($tag) ?>">
<?php endforeach ?>
<?php endif ?>
<meta name="twitter:card" content="<?= $this->e($card) ?>">
<meta name="twitter:title" content="<?= $this->e($title ?? $siteTitle) ?>">
<meta name="twitter:description" content="<?= $this->e($metaDescription) ?>">
<meta name="twitter:image" content="<?= $this->e($base . $image['url']) ?>">
<link rel="stylesheet" href="<?= $this->asset('style.css') ?>">
<link rel="icon" href="<?= $this->asset('favicon.svg') ?>" type="image/svg+xml">
<?php if (count($alternates) > 1): ?>
<?php foreach ($alternates as $l => $href): ?>
<link rel="alternate" hreflang="<?= $l ?>" href="<?= $this->e($base . $href) ?>">
<?php endforeach ?>
<?php if (isset($alternates[Blog\Locales::DEFAULT])): ?>
<link rel="alternate" hreflang="x-default" href="<?= $this->e($base . $alternates[Blog\Locales::DEFAULT]) ?>">
<?php endif ?>
<?php endif ?>
<link rel="alternate" type="application/rss+xml" title="<?= $this->e($siteTitle) ?> (RSS)" href="<?= $this->e($base . $c->url('/feed.xml')) ?>">
<link rel="alternate" type="application/atom+xml" title="<?= $this->e($siteTitle) ?> (Atom)" href="<?= $this->e($base . $c->url('/atom.xml')) ?>">
<?php foreach ($seo['feeds'] ?? [] as $feed): ?>
<link rel="alternate" type="application/rss+xml" title="<?= $this->e($feed['title']) ?>" href="<?= $this->e($base . $feed['href']) ?>">
<?php endforeach ?>
<?php if (!empty($seo['jsonLd'])): ?>
<?= $this->jsonLd($seo['jsonLd']) ?>

<?php endif ?>
</head>
<body>
<header class="site-header">
  <div class="bar<?= $wide ? ' wide' : '' ?>">
    <a class="brand" href="<?= $this->e($c->url('/')) ?>"><span class="logo" aria-hidden="true">✶</span><?= $this->e($siteTitle) ?></a>
    <nav>
      <form class="search-mini" action="<?= $this->e($c->url('/search')) ?>" method="get" role="search">
        <input type="search" name="q" placeholder="<?= $this->e(t('search.placeholder')) ?>" aria-label="<?= $this->e(t('nav.search')) ?>">
      </form>
      <a href="<?= $this->e($c->url('/tags')) ?>"<?= str_starts_with($path, '/tags') ? ' aria-current="page"' : '' ?>><?= t('nav.tags') ?></a>
      <a href="<?= $this->e($c->url('/feed.xml')) ?>"><?= t('nav.rss') ?></a>
      <?php if ($user !== null): ?>
        <a href="/admin"<?= str_starts_with($path, '/admin') && !str_starts_with($path, '/admin/comments') ? ' aria-current="page"' : '' ?>><?= t('nav.admin') ?></a>
        <a class="nav-comments" href="/admin/comments"<?= str_starts_with($path, '/admin/comments') ? ' aria-current="page"' : '' ?>><?= t('nav.comments') ?><?php if ($pending > 0): ?> <span class="badge pending" title="<?= $this->e(t('moderation.waiting', n: $pending)) ?>"><?= $pending ?></span><?php endif ?></a>
        <form action="/logout" method="post" class="inline"><?= $this->csrfField($c) ?><button class="link"><?= t('nav.logout') ?></button></form>
      <?php else: ?>
        <a href="/login"><?= t('nav.login') ?></a>
      <?php endif ?>
      <span class="lang" aria-label="<?= $this->e(t('nav.language')) ?>">
        <?php foreach (Blog\Http\App::LOCALES as $l): ?>
          <a href="<?= $this->e($this->languageLink($c, $l, $alternates)) ?>" hreflang="<?= $l ?>" lang="<?= $l ?>" title="<?= $this->e(t("language.$l")) ?>"<?= $l === locale() ? ' aria-current="true"' : '' ?>><?= strtoupper($l) ?></a>
        <?php endforeach ?>
      </span>
    </nav>
  </div>
</header>
<main class="<?= $wide ? 'wide' : '' ?>">
<?php if ($flash !== null): ?>
  <p class="flash" role="status"><?= $this->e($flash) ?></p>
<?php endif ?>
<?= $content ?>
</main>
<footer class="site-footer">
  <p><?= $this->e($siteTitle) ?> · <?= t('footer.built') ?> · <a href="/api/posts">JSON API</a></p>
</footer>
<?php if ($wide): ?><script src="<?= $this->asset('admin.js') ?>" defer></script><?php endif ?>
<?php foreach ($scripts as $script): ?><script src="<?= $this->asset($script) ?>" defer></script><?php endforeach ?>
</body>
</html>
