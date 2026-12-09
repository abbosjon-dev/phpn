<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Page $page
 * @var list<array{name: string, slug: string, count: int}> $tags
 * @var ?string $heading
 */
?>
<?php if ($heading === null): ?>
  <section class="intro">
    <p><?= t('home.tagline') ?></p>
  </section>
<?php else: ?>
  <h1 class="page-title"><?= $this->e($heading) ?></h1>
<?php endif ?>

<?php foreach ($page->items as $post): ?>
  <?= $this->partial('post-card', ['post' => $post]) ?>
<?php endforeach ?>
<?php if (!$page->items): ?>
  <p class="empty"><?= t('home.empty') ?></p>
<?php endif ?>

<?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>

<?php if ($tags): ?>
  <section class="tag-cloud" aria-label="<?= $this->e(t('home.tags')) ?>">
    <h2><?= t('home.tags') ?></h2>
    <p>
      <?php foreach ($tags as $tag): ?>
        <a class="tag" href="/tags/<?= $this->e($tag['slug']) ?>"><?= $this->e($tag['name']) ?> <small><?= $tag['count'] ?></small></a>
      <?php endforeach ?>
    </p>
  </section>
<?php endif ?>
