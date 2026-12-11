<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var bool $enabled
 * @var int $remaining
 * @var ?string $secret pending setup: the new secret
 * @var ?string $uri
 * @var ?string $qr the otpauth URI as an SVG QR code
 * @var ?list<string> $codes new recovery codes, shown once
 * @var array<string, string> $errors
 */
$error = function (string $field) use ($errors): string {
    return isset($errors[$field]) ? '<span class="error" id="err-' . $field . '">' . $this->e($errors[$field]) . '</span>' : '';
};
$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
?>
<div class="admin-head">
  <h1><?= t('security.title') ?>
    <span class="badge <?= $enabled ? 'live' : 'draft' ?>"><?= t($enabled ? 'security.on' : 'security.off') ?></span>
  </h1>
  <a href="/admin"><?= t('admin.cancel') ?></a>
</div>

<div class="security">
<?php if ($codes !== null): ?>
  <section class="panel codes" id="codes">
    <h2><?= t('security.codes_heading') ?></h2>
    <p><?= t('security.codes_once') ?></p>
    <ul class="recovery-codes">
      <?php foreach ($codes as $code): ?><li><code><?= $this->e($code) ?></code></li><?php endforeach ?>
    </ul>
  </section>
<?php endif ?>

<?php if ($enabled): ?>
  <section class="panel">
    <h2><?= t('security.2fa') ?></h2>
    <p><?= t('security.enabled_text') ?></p>
    <p class="muted"><?= $this->e(t('security.remaining', n: $remaining)) ?></p>
  </section>
  <div class="security-forms">
    <form method="post" action="/admin/security/recovery-codes" class="panel">
      <h2><?= t('security.new_codes') ?></h2>
      <p class="muted"><?= t('security.new_codes_text') ?></p>
      <?= $this->csrfField($c) ?>
      <label><?= t('security.password') ?>
        <input name="password" type="password" autocomplete="current-password" required<?= $invalid('password') ?>>
        <?= $error('password') ?>
      </label>
      <button><?= t('security.new_codes') ?></button>
    </form>
    <form method="post" action="/admin/security/2fa/disable" class="panel">
      <h2><?= t('security.disable') ?></h2>
      <p class="muted"><?= t('security.disable_text') ?></p>
      <?= $this->csrfField($c) ?>
      <label><?= t('security.password') ?>
        <input name="password" type="password" autocomplete="current-password" required<?= $invalid('password') ?>>
        <?= $error('password') ?>
      </label>
      <button class="danger"><?= t('security.disable') ?></button>
    </form>
  </div>
<?php elseif ($secret !== null): ?>
  <section class="panel setup" id="setup">
    <h2><?= t('security.setup_heading') ?></h2>
    <div class="setup-grid">
      <div class="qr-box"><?= $qr ?></div>
      <div>
        <ol>
          <li><?= t('security.step_scan') ?></li>
          <li><?= t('security.step_manual') ?><br><code class="secret"><?= $this->e(trim(chunk_split($secret, 4, ' '))) ?></code></li>
          <li><?= t('security.step_code') ?></li>
        </ol>
        <form method="post" action="/admin/security/2fa/enable">
          <?= $this->csrfField($c) ?>
          <label><?= t('security.code') ?>
            <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus<?= $invalid('code') ?>>
            <?= $error('code') ?>
          </label>
          <button class="primary"><?= t('security.enable') ?></button>
        </form>
        <form method="post" action="/admin/security/2fa/cancel" class="inline">
          <?= $this->csrfField($c) ?><button class="link"><?= t('security.cancel') ?></button>
        </form>
        <details>
          <summary><?= t('security.uri') ?></summary>
          <code class="uri"><?= $this->e((string)$uri) ?></code>
        </details>
      </div>
    </div>
  </section>
<?php else: ?>
  <section class="panel">
    <h2><?= t('security.2fa') ?></h2>
    <p><?= t('security.off_text') ?></p>
    <form method="post" action="/admin/security/2fa/setup">
      <?= $this->csrfField($c) ?>
      <button class="primary"><?= t('security.setup') ?></button>
    </form>
  </section>
<?php endif ?>
</div>
