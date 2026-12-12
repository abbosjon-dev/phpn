<?php
/**
 * Every page: the header, the flash message, the page's content and the footer.
 *
 * @var App\View $this
 * @var App\Http\Context $c
 * @var string $content
 * @var ?string $title
 * @var string $description
 * @var ?string $canonical the page's absolute URL (search engines, link previews)
 * @var string $type Open Graph type: website or article
 * @var bool $noindex keep the page out of search engines
 * @var ?string $flash
 * @var string $siteTitle
 */
$user = $c->user();
$path = $c->request->path;
$locales = App\Http\App::locales();
?>
<!doctype html>
<html lang="<?= locale() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $this->e($title !== null ? "$title · $siteTitle" : $siteTitle) ?></title>
<meta name="description" content="<?= $this->e($description) ?>">
<?php if ($noindex): ?>
<meta name="robots" content="noindex, nofollow">
<?php endif ?>
<?php if ($canonical !== null): ?>
<link rel="canonical" href="<?= $this->e($canonical) ?>">
<meta property="og:url" content="<?= $this->e($canonical) ?>">
<?php endif ?>
<meta property="og:site_name" content="<?= $this->e($siteTitle) ?>">
<meta property="og:type" content="<?= $this->e($type) ?>">
<meta property="og:title" content="<?= $this->e($title ?? $siteTitle) ?>">
<meta property="og:description" content="<?= $this->e($description) ?>">
<meta name="twitter:card" content="summary">
<link rel="stylesheet" href="<?= $this->asset('style.css') ?>">
<link rel="icon" href="<?= $this->asset('favicon.svg') ?>" type="image/svg+xml">
<link rel="alternate" type="application/rss+xml" title="<?= $this->e($siteTitle) ?>" href="/feed.xml">
<link rel="alternate" type="application/atom+xml" title="<?= $this->e($siteTitle) ?>" href="/atom.xml">
</head>
<body>
<header class="site-header">
  <div class="bar">
    <a class="brand" href="/"><img src="<?= $this->asset('favicon.svg') ?>" alt="" width="26" height="26"><?= $this->e($siteTitle) ?></a>
    <nav>
      <a href="/"<?= $path === '/' ? ' aria-current="page"' : '' ?>><?= t('nav.home') ?></a>
      <?php if ($user !== null): ?>
        <a href="/admin"<?= str_starts_with($path, '/admin') ? ' aria-current="page"' : '' ?>><?= t('nav.admin') ?></a>
        <form action="/logout" method="post" class="inline"><?= $this->csrfField($c) ?><button class="link"><?= t('nav.logout') ?></button></form>
      <?php else: ?>
        <a href="/login"<?= $path === '/login' ? ' aria-current="page"' : '' ?>><?= t('nav.login') ?></a>
      <?php endif ?>
      <?php if (count($locales) > 1): ?>
        <span class="lang" aria-label="<?= $this->e(t('nav.language')) ?>">
          <?php foreach ($locales as $l): ?>
            <a href="?lang=<?= $l ?>"<?= $l === locale() ? ' aria-current="true"' : '' ?>><?= strtoupper($l) ?></a>
          <?php endforeach ?>
        </span>
      <?php endif ?>
    </nav>
  </div>
</header>
<main>
<?php if ($flash !== null): ?>
  <p class="flash" role="status"><?= $this->e($flash) ?></p>
<?php endif ?>
<?= $content ?>
</main>
<footer class="site-footer">
  <p><?= $this->e($siteTitle) ?> · <?= t('footer.built') ?></p>
</footer>
</body>
</html>
