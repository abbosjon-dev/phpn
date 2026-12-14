<?php
/**
 * The confirmation step of a bulk action: the selected posts and the same form again with confirm=1.
 *
 * @var App\View $this
 * @var App\Http\Context $c
 * @var string $action publish, unpublish or delete
 * @var list<App\Post> $posts
 */
$n = count($posts);
?>
<div class="admin-head">
  <h1><?= t('bulk.confirm_title') ?></h1>
  <a href="/admin"><?= t('admin.cancel') ?></a>
</div>
<p><strong><?= $this->e(t("bulk.confirm_$action", n: $n)) ?></strong></p>
<ul class="bulk-posts">
  <?php foreach ($posts as $post): ?><li><?= $this->e($post->title) ?> <small class="muted">/posts/<?= $this->e($post->slug) ?></small></li><?php endforeach ?>
</ul>
<form method="post" action="/admin/posts/bulk" class="form-actions">
  <?= $this->csrfField($c) ?>
  <input type="hidden" name="action" value="<?= $this->e($action) ?>">
  <input type="hidden" name="confirm" value="1">
  <?php foreach ($posts as $post): ?><input type="hidden" name="ids[]" value="<?= $post->id ?>"><?php endforeach ?>
  <a href="/admin"><?= t('admin.cancel') ?></a>
  <button class="primary"><?= $this->e(t("bulk.do_$action", n: $n)) ?></button>
</form>
