<?php
/**
 * /admin/comments/settings: which new comments wait for approval, and the word blocklist.
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var array{mode: string, links: string, blocklist: string} $values
 * @var array<string, string> $errors
 * @var array{pending: int, approved: int, spam: int} $counts
 */
$error = function (string $field) use ($errors): string {
    return isset($errors[$field]) ? '<span class="error" id="err-' . $field . '">' . $this->e($errors[$field]) . '</span>' : '';
};
$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
?>
<div class="admin-head">
  <h1><?= t('moderation_settings.title') ?></h1>
  <span class="head-actions">
    <a class="button" href="/admin/comments"><?= t('moderation.title') ?><?php if ($counts['pending'] > 0): ?> <span class="badge pending"><?= $counts['pending'] ?></span><?php endif ?></a>
    <a class="button" href="/admin/notifications"><?= t('notifications.title') ?></a>
  </span>
</div>

<?php if ($errors): ?>
  <p class="alert" role="alert"><?= t('comment.errors') ?></p>
<?php endif ?>

<form class="panel settings-form" method="post" action="/admin/comments/settings">
  <?= $this->csrfField($c) ?>
  <fieldset class="modes"<?= $invalid('mode') ?>>
    <legend><?= t('moderation_settings.mode') ?></legend>
    <?php foreach (Blog\Moderation::MODES as $mode): ?>
      <label class="option">
        <input type="radio" name="mode" value="<?= $mode ?>"<?= $values['mode'] === $mode ? ' checked' : '' ?>>
        <span><strong><?= t("moderation_settings.mode_$mode") ?></strong>
          <small><?= t("moderation_settings.mode_{$mode}_hint") ?></small>
          <?php if ($mode === Blog\Moderation::LINKS): ?>
            <span class="links-field"><?= t('moderation_settings.links') ?>
              <input type="number" name="links" min="0" max="<?= Blog\Moderation::MAX_LINKS ?>" value="<?= $this->e($values['links']) ?>"<?= $invalid('links') ?>>
            </span>
            <?= $error('links') ?>
          <?php endif ?>
        </span>
      </label>
    <?php endforeach ?>
    <?= $error('mode') ?>
  </fieldset>

  <label for="blocklist"><?= t('moderation_settings.blocklist') ?></label>
  <textarea id="blocklist" name="blocklist" rows="7" placeholder="<?= $this->e(t('moderation_settings.blocklist_placeholder')) ?>"<?= $invalid('blocklist') ?>><?= $this->e($values['blocklist']) ?></textarea>
  <?= $error('blocklist') ?>
  <p class="hint"><?= $this->e(t('moderation_settings.blocklist_hint', n: Blog\Moderation::MAX_WORDS)) ?></p>
  <p class="hint"><?= t('moderation_settings.admins_hint') ?></p>

  <div class="form-actions"><a href="/admin/comments"><?= t('admin.back') ?></a><button class="primary"><?= t('admin.save') ?></button></div>
</form>
