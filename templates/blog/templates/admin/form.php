<?php
/**
 * The editor: a new post (/admin/posts/new) or an existing one (/admin/posts/{id}/edit).
 *
 * @var App\View $this
 * @var App\Http\Context $c
 * @var ?App\Post $post
 * @var array<string, mixed> $values
 * @var array<string, string> $errors
 */
$error = fn (string $field): string => isset($errors[$field]) ? '<span class="error">' . $this->e($errors[$field]) . '</span>' : '';
$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true"' : '';
?>
<div class="admin-head">
  <h1><?= $this->e($post !== null ? $post->title : t('admin.new_post')) ?></h1>
  <span>
    <?php if ($post !== null): ?><a href="<?= $post->published ? '/posts/' . $this->e($post->slug) : "/admin/posts/{$post->id}/preview" ?>"><?= t($post->published ? 'admin.view' : 'admin.preview') ?></a> · <?php endif ?>
    <a href="/admin"><?= t('admin.cancel') ?></a>
  </span>
</div>

<form class="panel editor" method="post" action="<?= $post !== null ? "/admin/posts/{$post->id}" : '/admin/posts' ?>">
  <?= $this->csrfField($c) ?>
  <label><?= t('field.title') ?>
    <input name="title" value="<?= $this->e($values['title']) ?>" maxlength="200" required<?= $invalid('title') ?>>
    <?= $error('title') ?>
  </label>
  <label><?= t('field.body') ?>
    <textarea name="body" rows="16"<?= $invalid('body') ?>><?= $this->e($values['body']) ?></textarea>
    <?= $error('body') ?>
  </label>
  <fieldset class="status">
    <legend><?= t('admin.status') ?></legend>
    <?php foreach (App\Posts::STATUSES as $status): ?>
      <label class="check"><input type="radio" name="status" value="<?= $status ?>"<?= ($values['status'] ?? '') === $status ? ' checked' : '' ?>> <?= t("status.$status") ?></label>
    <?php endforeach ?>
    <label class="publish-at"><?= t('status.publish_at') ?>
      <input type="datetime-local" name="publish_at" value="<?= $this->e($values['publish_at'] ?? '') ?>"<?= $invalid('publish_at') ?>>
      <?= $error('publish_at') ?>
    </label>
    <?= $error('status') ?>
  </fieldset>
  <div class="form-actions">
    <span class="muted"><?= t('status.hint') ?></span>
    <button class="primary"><?= t('admin.save') ?></button>
  </div>
</form>
