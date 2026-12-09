<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Page $page
 * @var string $q
 */
?>
<h1 class="page-title"><?= t('search.heading') ?></h1>
<form class="search" action="/search" method="get" role="search">
  <input type="search" name="q" value="<?= $this->e($q) ?>" placeholder="<?= $this->e(t('search.placeholder')) ?>" autofocus>
  <button><?= t('search.button') ?></button>
</form>

<?php if ($q === ''): ?>
  <p class="hint"><?= $this->e(t('search.hint')) ?></p>
<?php elseif (!$page->items): ?>
  <p class="empty"><?= $this->e(t('search.none', q: $q)) ?></p>
<?php else: ?>
  <p class="result-count"><?= $this->e(t('search.results', n: $page->total, q: $q)) ?></p>
  <?php foreach ($page->items as $post): ?>
    <?= $this->partial('post-card', ['post' => $post]) ?>
  <?php endforeach ?>
  <?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
<?php endif ?>
