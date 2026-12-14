<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $action publish, unpublish, delete or tag
 * @var list<Blog\Post> $posts the selected posts
 * @var string $tag the tag to add (action tag)
 */
$n = count($posts);
?>
<div class="admin-head">
  <h1><?= t('bulk.confirm_title') ?></h1>
  <a href="/admin"><?= t('admin.cancel') ?></a>
</div>

<section class="panel bulk-confirm">
  <p class="lead"><?= $this->e(t("bulk.confirm_$action", n: $n, tag: $tag)) ?></p>
  <?php if ($action === 'delete'): ?><p class="alert" role="alert"><?= t('bulk.delete_warning') ?></p><?php endif ?>
  <ul class="bulk-posts">
    <?php foreach ($posts as $post): ?>
      <li><?= $this->e($post->title) ?> <?= $this->partial('admin/status', ['post' => $post]) ?> <small class="muted">/posts/<?= $this->e($post->slug) ?></small></li>
    <?php endforeach ?>
  </ul>
  <form method="post" action="/admin/posts/bulk" class="form-actions">
    <?= $this->csrfField($c) ?>
    <input type="hidden" name="action" value="<?= $this->e($action) ?>">
    <input type="hidden" name="tag" value="<?= $this->e($tag) ?>">
    <input type="hidden" name="confirm" value="1">
    <?php foreach ($posts as $post): ?><input type="hidden" name="ids[]" value="<?= $post->id ?>"><?php endforeach ?>
    <a href="/admin"><?= t('admin.cancel') ?></a>
    <button class="primary<?= $action === 'delete' ? ' danger' : '' ?>"><?= $this->e(t("bulk.do_$action", n: $n)) ?></button>
  </form>
</section>
