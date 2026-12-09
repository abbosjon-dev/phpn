<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Page $page
 */
if ($page->lastPage <= 1) {
    return;
}
?>
<nav class="pager" aria-label="pagination">
  <?php if ($page->hasPrevious()): ?>
    <a rel="prev" href="<?= $this->e($this->query($c, ['page' => $page->page - 1])) ?>"><?= t('pager.newer') ?></a>
  <?php else: ?>
    <span class="disabled"><?= t('pager.newer') ?></span>
  <?php endif ?>
  <span class="count"><?= t('pager.page', page: $page->page, pages: $page->lastPage) ?></span>
  <?php if ($page->hasNext()): ?>
    <a rel="next" href="<?= $this->e($this->query($c, ['page' => $page->page + 1])) ?>"><?= t('pager.older') ?></a>
  <?php else: ?>
    <span class="disabled"><?= t('pager.older') ?></span>
  <?php endif ?>
</nav>
