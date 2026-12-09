<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $email
 * @var ?string $error
 */
$next = (string)($c->request->query['next'] ?? $c->input('next', '/admin'));
?>
<section class="panel narrow">
  <h1><?= t('login.title') ?></h1>
  <?php if ($error !== null): ?>
    <p class="alert" role="alert"><?= $this->e($error) ?></p>
  <?php endif ?>
  <form method="post" action="/login">
    <?= $this->csrfField($c) ?>
    <input type="hidden" name="next" value="<?= $this->e($next) ?>">
    <label><?= t('login.email') ?>
      <input name="email" type="email" value="<?= $this->e($email) ?>" autocomplete="username" required autofocus>
    </label>
    <label><?= t('login.password') ?>
      <input name="password" type="password" autocomplete="current-password" required>
    </label>
    <button class="primary"><?= t('login.submit') ?></button>
  </form>
</section>
