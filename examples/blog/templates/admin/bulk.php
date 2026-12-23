<?php
/**
 * The confirmation step of a bulk action (posts: /admin/posts/bulk; comments: /admin/comments/bulk). The button
 * posts the same fields again with confirm=1 and the session's CSRF token.
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $action the action (posts: publish, unpublish, delete, tag; comments: approve, reject, spam)
 * @var string $formAction where the form posts
 * @var string $cancel where "back" leads
 * @var string $question what is asked (text)
 * @var string $button the button's label (text)
 * @var bool $danger the action cannot be undone (delete, reject)
 * @var list<string> $items the selected things, as escaped HTML
 * @var list<int> $ids
 * @var array<string, string> $hidden more fields to post again
 */
?>
<div class="admin-head">
  <h1><?= t('bulk.confirm_title') ?></h1>
  <a href="<?= $this->e($cancel) ?>"><?= t('admin.back') ?></a>
</div>

<section class="panel bulk-confirm">
  <p class="lead"><?= $this->e($question) ?></p>
  <?php if ($danger): ?><p class="alert" role="alert"><?= t('bulk.delete_warning') ?></p><?php endif ?>
  <ul class="bulk-posts">
    <?php foreach ($items as $item): ?>
      <li><?= $item /* escaped by the controller */ ?></li>
    <?php endforeach ?>
  </ul>
  <form method="post" action="<?= $this->e($formAction) ?>" class="form-actions">
    <?= $this->csrfField($c) ?>
    <input type="hidden" name="action" value="<?= $this->e($action) ?>">
    <?php foreach ($hidden as $name => $value): ?><input type="hidden" name="<?= $this->e($name) ?>" value="<?= $this->e($value) ?>"><?php endforeach ?>
    <input type="hidden" name="confirm" value="1">
    <?php foreach ($ids as $id): ?><input type="hidden" name="ids[]" value="<?= (int)$id ?>"><?php endforeach ?>
    <a href="<?= $this->e($cancel) ?>"><?= t('admin.back') ?></a>
    <button class="primary<?= $danger ? ' danger' : '' ?>"><?= $this->e($button) ?></button>
  </form>
</section>
