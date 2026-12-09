<?php
/**
 * @var Blog\View $this
 * @var int $status
 * @var string $message
 */
?>
<section class="panel narrow error-page">
  <p class="status"><?= $status ?></p>
  <h1><?= $this->e($message) ?></h1>
  <p><a href="/"><?= t('error.home') ?></a></p>
</section>
