<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var ?Blog\Post $post
 * @var array{title: string, slug: string, tags: string, body: string, published: bool} $values
 * @var array<string, string> $errors
 * @var string $preview
 */
$error = function (string $field) use ($errors): string {
    return isset($errors[$field]) ? '<span class="error" id="err-' . $field . '">' . $this->e($errors[$field]) . '</span>' : '';
};
$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
?>
<div class="admin-head">
  <h1><?= $this->e($post !== null ? $post->title : t('admin.new_post')) ?>
    <?php if ($post !== null): ?><span class="badge <?= $post->published ? 'live' : 'draft' ?>"><?= t($post->published ? 'admin.published_label' : 'admin.draft') ?></span><?php endif ?>
  </h1>
  <span>
    <?php if ($post !== null): ?><a href="/posts/<?= $this->e($post->slug) ?>"><?= t('admin.view') ?> ↗</a> · <?php endif ?>
    <a href="/admin"><?= t('admin.cancel') ?></a>
  </span>
</div>

<form class="editor" method="post" action="<?= $post !== null ? "/admin/posts/{$post->id}" : '/admin/posts' ?>">
  <?= $this->csrfField($c) ?>
  <div class="fields">
    <label class="grow"><?= t('admin.title_field') ?>
      <input name="title" value="<?= $this->e($values['title']) ?>" maxlength="200" required<?= $invalid('title') ?>>
      <?= $error('title') ?>
    </label>
    <label><?= t('admin.slug') ?>
      <input name="slug" value="<?= $this->e($values['slug']) ?>" maxlength="220" placeholder="<?= $this->e(t('admin.slug_hint')) ?>"<?= $invalid('slug') ?>>
      <?= $error('slug') ?>
    </label>
    <label><?= t('admin.tags') ?>
      <input name="tags" value="<?= $this->e($values['tags']) ?>" placeholder="<?= $this->e(t('admin.tags_hint')) ?>"<?= $invalid('tags') ?>>
      <?= $error('tags') ?>
    </label>
  </div>
  <div class="split">
    <label><?= t('admin.body') ?>
      <textarea name="body" rows="22" data-preview="#preview" data-csrf="<?= $this->e($c->csrf()) ?>"<?= $invalid('body') ?>><?= $this->e($values['body']) ?></textarea>
      <?= $error('body') ?>
    </label>
    <div>
      <span class="label"><?= t('admin.preview') ?></span>
      <div class="prose preview" id="preview"><?= $preview ?></div>
    </div>
  </div>
  <div class="form-actions">
    <label class="check"><input type="checkbox" name="published" value="1"<?= $values['published'] ? ' checked' : '' ?>> <?= t('admin.publish') ?></label>
    <button class="primary"><?= t('admin.save') ?></button>
  </div>
</form>
