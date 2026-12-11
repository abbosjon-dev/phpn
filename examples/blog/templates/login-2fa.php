<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var ?string $error
 */
?>
<section class="panel narrow">
  <h1><?= t('login.2fa_title') ?></h1>
  <p><?= t('login.2fa_text') ?></p>
  <?php if ($error !== null): ?>
    <p class="alert" role="alert"><?= $this->e($error) ?></p>
  <?php endif ?>
  <form method="post" action="/login/2fa">
    <?= $this->csrfField($c) ?>
    <label><?= t('login.2fa_code') ?>
      <input name="code" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" maxlength="20" required autofocus>
    </label>
    <p class="hint"><?= t('login.2fa_hint') ?></p>
    <button class="primary"><?= t('login.2fa_submit') ?></button>
  </form>
</section>
