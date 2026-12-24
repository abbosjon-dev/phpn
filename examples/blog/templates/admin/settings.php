<?php
/**
 * /admin/settings: the site's time zone (the editor, the calendar and the activity log use it) and how long the
 * activity log is kept.
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var array{timezone: string, retention: string} $values
 * @var array<string, string> $errors
 * @var list<string> $zones
 * @var Blog\SiteTime $time
 */
$error = fn (string $f): string => isset($errors[$f]) ? '<span class="error" id="err-' . $f . '">' . $this->e($errors[$f]) . '</span>' : '';
$invalid = fn (string $f): string => isset($errors[$f]) ? ' aria-invalid="true" aria-describedby="err-' . $f . '"' : '';
?>
<div class="admin-head">
  <h1><?= t('settings.title') ?></h1>
  <span class="head-actions">
    <a class="button" href="/admin/users"><?= t('users.title') ?></a>
    <a class="button" href="/admin/activity"><?= t('activity.title') ?></a>
    <a class="button" href="/admin/comments/settings"><?= t('moderation_settings.title') ?></a>
  </span>
</div>

<?php if ($errors): ?>
  <p class="alert" role="alert"><?= t('comment.errors') ?></p>
<?php endif ?>

<form class="panel settings-form" method="post" action="/admin/settings">
  <?= $this->csrfField($c) ?>
  <label><?= t('settings.timezone') ?>
    <select name="timezone"<?= $invalid('timezone') ?>>
      <?php foreach ($zones as $z): ?>
        <option<?= $z === $values['timezone'] ? ' selected' : '' ?>><?= $this->e($z) ?></option>
      <?php endforeach ?>
    </select>
    <?= $error('timezone') ?>
    <small class="muted"><?= $this->e(t('settings.timezone_hint', time: substr($time->now(), 0, 16), zone: $time->offsetLabel())) ?></small>
  </label>
  <label><?= t('settings.retention') ?>
    <input type="number" name="retention" min="0" max="<?= Blog\Http\ManageController::RETENTION_MAX ?>" value="<?= $this->e($values['retention']) ?>"<?= $invalid('retention') ?>>
    <?= $error('retention') ?>
    <small class="muted"><?= t('settings.retention_hint') ?></small>
  </label>
  <p class="form-actions"><span></span><button class="primary"><?= t('settings.save') ?></button></p>
</form>

<form class="panel" method="post" action="/admin/settings/prune" data-confirm="<?= $this->e(t('settings.prune_confirm')) ?>">
  <?= $this->csrfField($c) ?>
  <h2><?= t('settings.prune_heading') ?></h2>
  <p class="hint"><?= t('settings.prune_hint') ?></p>
  <button><?= t('settings.prune') ?></button>
</form>
