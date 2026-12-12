<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Author $author the signed-in user's profile as saved
 * @var array{name: string, slug: string, bio: string, links: string} $values
 * @var array<string, string> $errors
 * @var int $maxUpload
 */
$error = function (string $field) use ($errors): string {
    return isset($errors[$field]) ? '<span class="error" id="err-' . $field . '">' . $this->e($errors[$field]) . '</span>' : '';
};
$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
?>
<div class="admin-head">
  <h1><?= t('profile.title') ?></h1>
  <span><a href="<?= $this->e($author->url()) ?>"><?= t('profile.view') ?> ↗</a> · <a href="/admin"><?= t('admin.cancel') ?></a></span>
</div>

<?php if ($errors): ?>
  <p class="alert" role="alert"><?= t('comment.errors') ?></p>
<?php endif ?>

<form class="profile-form panel" method="post" action="/admin/profile" enctype="multipart/form-data">
  <?= $this->csrfField($c) ?>
  <div class="profile-avatar">
    <?php if ($author->avatar !== null): ?>
      <img class="avatar" src="<?= $this->e($author->avatarUrl(256)) ?>" width="128" height="128" alt="<?= $this->e(t('profile.avatar')) ?>">
      <img class="avatar small" src="<?= $this->e($author->avatarUrl(64)) ?>" width="64" height="64" alt="">
    <?php else: ?>
      <span class="avatar initials" aria-hidden="true"><?= $this->e(mb_strtoupper(mb_substr($author->name, 0, 1))) ?></span>
    <?php endif ?>
    <label><?= t('profile.avatar') ?>
      <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif"<?= $invalid('avatar') ?>>
      <?= $error('avatar') ?>
    </label>
    <p class="hint"><?= $this->e(t('profile.avatar_hint', n: Blog\Uploads::megabytes($maxUpload))) ?></p>
    <?php if ($author->avatar !== null): ?>
      <label class="check"><input type="checkbox" name="remove_avatar" value="1"> <?= t('profile.remove_avatar') ?></label>
    <?php endif ?>
  </div>
  <div class="profile-fields">
    <label><?= t('profile.name') ?>
      <input name="name" value="<?= $this->e($values['name']) ?>" maxlength="100" required<?= $invalid('name') ?>>
      <?= $error('name') ?>
    </label>
    <label><?= t('admin.slug') ?>
      <input name="slug" value="<?= $this->e($values['slug']) ?>" maxlength="120" placeholder="<?= $this->e(t('profile.slug_hint')) ?>"<?= $invalid('slug') ?>>
      <?= $error('slug') ?>
    </label>
    <label><?= t('profile.bio') ?>
      <textarea name="bio" rows="8" maxlength="5000"<?= $invalid('bio') ?>><?= $this->e($values['bio']) ?></textarea>
      <?= $error('bio') ?>
    </label>
    <p class="hint"><?= t('profile.bio_hint') ?></p>
    <label><?= t('profile.links') ?>
      <textarea name="links" rows="4" placeholder="https://github.com/you"<?= $invalid('links') ?>><?= $this->e($values['links']) ?></textarea>
      <?= $error('links') ?>
    </label>
    <p class="hint"><?= $this->e(t('profile.links_hint', n: Blog\Authors::MAX_LINKS)) ?></p>
    <div class="form-actions"><span></span><button class="primary"><?= t('admin.save') ?></button></div>
  </div>
</form>
