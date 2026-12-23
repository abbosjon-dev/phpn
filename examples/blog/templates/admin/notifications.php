<?php
/**
 * /admin/notifications: the e-mails the signed-in user gets.
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var array{comments: bool, moderation: bool} $prefs
 * @var ?string $mail the mail driver (log, smtp), null when e-mail is off
 * @var ?array{waiting: int, failed: int, sent: int} $queue the mail queue (MAIL_QUEUE=database)
 * @var string $email
 */
?>
<div class="admin-head">
  <h1><?= t('notifications.title') ?></h1>
  <span class="head-actions">
    <a class="button" href="/admin/comments"><?= t('moderation.title') ?></a>
    <a class="button" href="/admin/comments/settings"><?= t('moderation_settings.title') ?></a>
  </span>
</div>

<?php if ($mail === null): ?>
  <p class="alert" role="note"><?= t('notifications.mail_off') ?></p>
<?php else: ?>
  <p class="muted"><?= $this->e(t('notifications.mail_on', email: $email, driver: $mail)) ?>
    <?php if ($queue !== null): ?><?= $this->e(t('notifications.queue', waiting: $queue['waiting'], failed: $queue['failed'], sent: $queue['sent'])) ?><?php endif ?></p>
<?php endif ?>

<form class="panel settings-form" method="post" action="/admin/notifications">
  <?= $this->csrfField($c) ?>
  <fieldset>
    <legend><?= t('notifications.legend') ?></legend>
    <label class="option">
      <input type="checkbox" name="comments" value="1"<?= $prefs['comments'] ? ' checked' : '' ?>>
      <span><strong><?= t('notifications.comments') ?></strong><small><?= t('notifications.comments_hint') ?></small></span>
    </label>
    <label class="option">
      <input type="checkbox" name="moderation" value="1"<?= $prefs['moderation'] ? ' checked' : '' ?>>
      <span><strong><?= t('notifications.moderation') ?></strong><small><?= t('notifications.moderation_hint') ?></small></span>
    </label>
  </fieldset>
  <p class="hint"><?= t('notifications.unsubscribe_hint') ?></p>
  <div class="form-actions"><a href="/admin"><?= t('admin.cancel') ?></a><button class="primary"><?= t('admin.save') ?></button></div>
</form>
