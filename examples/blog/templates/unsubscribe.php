<?php
/**
 * /unsubscribe?token=...: confirm (GET), done (POST), or a link that is not valid.
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $token
 * @var ?string $kind comments, moderation or approved (null: the token is not valid)
 * @var ?string $email
 * @var bool $done
 */
?>
<section class="panel narrow unsubscribe">
  <h1><?= t('unsubscribe.title') ?></h1>
  <?php if ($kind === null): ?>
    <p class="alert" role="alert"><?= t('unsubscribe.invalid') ?></p>
  <?php elseif ($done): ?>
    <p role="status"><?= $this->e(t('unsubscribe.done', email: (string)$email, what: t("unsubscribe.kind_$kind"))) ?></p>
    <?php if ($kind !== 'approved'): ?><p class="muted"><?= t('unsubscribe.again') ?> <a href="/admin/notifications"><?= t('notifications.title') ?></a></p><?php endif ?>
  <?php else: ?>
    <p><?= $this->e(t('unsubscribe.ask', email: (string)$email, what: t("unsubscribe.kind_$kind"))) ?></p>
    <form method="post" action="/unsubscribe?token=<?= $this->e(rawurlencode($token)) ?>">
      <button class="primary"><?= t('unsubscribe.button') ?></button>
    </form>
  <?php endif ?>
  <p><a href="/"><?= t('error.home') ?></a></p>
</section>
