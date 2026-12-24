<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Page $page
 * @var list<array{name: string, slug: string, count: int}> $tags
 * @var ?string $heading
 * @var ?string $feed a tag page: the tag's RSS feed
 */
?>
<?php if ($heading === null): ?>
  <section class="intro">
    <p><?= t('home.tagline') ?></p>
  </section>
<?php else: ?>
  <h1 class="page-title"><?= $this->e($heading) ?></h1>
  <?php if (!empty($feed)): ?>
    <p class="meta feed-link"><a href="<?= $this->e($feed) ?>"><?= t('tag.feed') ?></a> · <a href="<?= $this->e($c->url('/tags')) ?>"><?= t('tags.all') ?></a></p>
  <?php endif ?>
<?php endif ?>

<?php foreach ($page->items as $post): ?>
  <?= $this->partial('post-card', ['post' => $post, 'c' => $c]) ?>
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
        <a class="tag" href="<?= $this->e($c->url('/tags/' . rawurlencode($tag['slug']))) ?>"><?= $this->e($tag['name']) ?> <small><?= $tag['count'] ?></small></a>
      <?php endforeach ?>
    </p>
  </section>
<?php endif ?>
