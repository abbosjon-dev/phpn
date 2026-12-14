<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var array{draft: int, scheduled: int, published: int} $counts
 * @var int $maxImport the largest archive
 * @var int $maxUpload the largest image in it
 * @var list<string> $errors why an import was refused
 * @var array{created: list<string>, updated: list<string>, images: int}|null $result an import that went through
 */
?>
<div class="admin-head">
  <h1><?= t('transfer.title') ?></h1>
  <a href="/admin"><?= t('admin.cancel') ?></a>
</div>

<div class="transfer-grid">
  <section class="panel" id="export">
    <h2><?= t('export.heading') ?></h2>
    <p><?= $this->e(t('export.text', n: array_sum($counts))) ?></p>
    <ul class="transfer-layout">
      <li><code>manifest.json</code> <?= t('export.manifest') ?></li>
      <li><code>posts/&lt;slug&gt;.md</code> <?= t('export.posts') ?></li>
      <li><code>images/…</code> <?= t('export.images') ?></li>
    </ul>
    <form method="post" action="/admin/export">
      <?= $this->csrfField($c) ?>
      <button class="primary"><?= t('export.button') ?></button>
    </form>
  </section>

  <section class="panel" id="import">
    <h2><?= t('import.heading') ?></h2>
    <p><?= t('import.text') ?></p>
    <?php if ($errors): ?>
      <div class="alert" role="alert">
        <p><strong><?= t('import.failed') ?></strong></p>
        <ul class="import-errors">
          <?php foreach ($errors as $error): ?><li><?= $this->e($error) ?></li><?php endforeach ?>
        </ul>
      </div>
    <?php endif ?>
    <?php if ($result !== null): ?>
      <div class="flash import-result" role="status">
        <p><strong><?= $this->e(t('import.done', created: count($result['created']), updated: count($result['updated']), images: $result['images'])) ?></strong></p>
        <?php if ($result['created']): ?><p><?= t('import.created') ?> <?php foreach ($result['created'] as $slug): ?><a href="/posts/<?= $this->e($slug) ?>"><?= $this->e($slug) ?></a> <?php endforeach ?></p><?php endif ?>
        <?php if ($result['updated']): ?><p><?= t('import.updated') ?> <?php foreach ($result['updated'] as $slug): ?><a href="/posts/<?= $this->e($slug) ?>"><?= $this->e($slug) ?></a> <?php endforeach ?></p><?php endif ?>
      </div>
    <?php endif ?>
    <form method="post" action="/admin/import" enctype="multipart/form-data" class="upload-form">
      <?= $this->csrfField($c) ?>
      <label><?= t('import.choose') ?>
        <input type="file" name="archive" accept=".zip,application/zip" required>
      </label>
      <button class="primary"><?= t('import.button') ?></button>
      <p class="hint"><?= $this->e(t('import.hint', n: Blog\Uploads::megabytes($maxImport), image: Blog\Uploads::megabytes($maxUpload))) ?></p>
    </form>
  </section>
</div>
