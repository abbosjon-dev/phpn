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
 */
$user = $c->user();
$path = $c->request->path;
?>
<!doctype html>
<html lang="<?= locale() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $this->e($title !== null ? "$title · $siteTitle" : $siteTitle) ?></title>
<meta name="description" content="<?= $this->e($description ?? t('home.tagline')) ?>">
<link rel="stylesheet" href="<?= $this->asset('style.css') ?>">
<link rel="icon" href="<?= $this->asset('favicon.svg') ?>" type="image/svg+xml">
<link rel="alternate" type="application/rss+xml" title="<?= $this->e($siteTitle) ?> (RSS)" href="<?= $this->e($c->baseUrl()) ?>/feed.xml">
<link rel="alternate" type="application/atom+xml" title="<?= $this->e($siteTitle) ?> (Atom)" href="<?= $this->e($c->baseUrl()) ?>/atom.xml">
</head>
<body>
<header class="site-header">
  <div class="bar<?= $wide ? ' wide' : '' ?>">
    <a class="brand" href="/"><span class="logo" aria-hidden="true">✶</span><?= $this->e($siteTitle) ?></a>
    <nav>
      <form class="search-mini" action="/search" method="get" role="search">
        <input type="search" name="q" placeholder="<?= $this->e(t('search.placeholder')) ?>" aria-label="<?= $this->e(t('nav.search')) ?>">
      </form>
      <a href="/feed.xml"><?= t('nav.rss') ?></a>
      <?php if ($user !== null): ?>
        <a href="/admin"<?= str_starts_with($path, '/admin') ? ' aria-current="page"' : '' ?>><?= t('nav.admin') ?></a>
        <form action="/logout" method="post" class="inline"><?= $this->csrfField($c) ?><button class="link"><?= t('nav.logout') ?></button></form>
      <?php else: ?>
        <a href="/login"><?= t('nav.login') ?></a>
      <?php endif ?>
      <span class="lang" aria-label="<?= $this->e(t('nav.language')) ?>">
        <?php foreach (Blog\Http\App::LOCALES as $l): ?>
          <a href="<?= $this->e($this->query($c, ['lang' => $l])) ?>"<?= $l === locale() ? ' aria-current="true"' : '' ?>><?= strtoupper($l) ?></a>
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
</body>
</html>
