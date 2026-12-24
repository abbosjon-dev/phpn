<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var ?Blog\Post $post
 * @var array{title: string, slug: string, tags: string, body: string, status: string, publish_at: string} $values
 * @var array<string, string> $errors
 * @var string $preview
 * @var list<array{id: int, name: string, original: string, width: int, height: int, size: int}> $images
 * @var int $maxUpload
 * @var array{title: string, slug: string, tags: string, body: string, status: string, publish_at: string, saved_at: string}|null $draft
 * @var bool $restored
 * @var list<array{id: int, name: string, alt: string, width: int, height: int, thumb: string}> $gallery
 * @var array<string, string> $states language => missing, outdated or current (the translations)
 * @var Blog\SiteTime $time the site's time zone: publish_at is in it
 */
$error = function (string $field) use ($errors): string {
    return isset($errors[$field]) ? '<span class="error" id="err-' . $field . '">' . $this->e($errors[$field]) . '</span>' : '';
};
$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
$key = $post !== null ? (string)$post->id : 'new';
$editUrl = $post !== null ? "/admin/posts/{$post->id}/edit" : '/admin/posts/new';
$savedAt = $draft !== null ? $this->date($draft['saved_at']) . ', ' . substr($draft['saved_at'], 11, 5) . ' UTC' : '';
$status = in_array($values['status'] ?? '', Blog\Posts::STATUSES, true) ? $values['status'] : Blog\Posts::DRAFT;
$cover = $post?->coverImage(400);
$default = Blog\Locales::DEFAULT;
// a tab with an error opens first; otherwise the default language
$open = $default;
foreach (Blog\Locales::others() as $l) {
    if ($open === $default && preg_grep("/^tr_{$l}_/", array_keys($errors)) && !array_intersect(['title', 'slug', 'body', 'tags', 'excerpt', 'seo_title', 'seo_description'], array_keys($errors))) {
        $open = $l;
    }
}
?>
<div class="admin-head">
  <h1><?= $this->e($post !== null ? $post->title : t('admin.new_post')) ?>
    <?php if ($post !== null): ?><?= $this->partial('admin/status', ['post' => $post]) ?><?php endif ?>
  </h1>
  <span>
    <?php if ($post !== null && $post->published): ?><a href="/posts/<?= $this->e($post->slug) ?>"><?= t('admin.view') ?> ↗</a> · <?php endif ?>
    <?php if ($post !== null && !$post->published): ?><a href="/admin/posts/<?= $post->id ?>/preview"><?= t('preview.link') ?> ↗</a> · <?php endif ?>
    <a href="/admin"><?= t('admin.cancel') ?></a>
  </span>
</div>

<?php if ($draft !== null): ?>
  <div class="draft-banner" role="alert">
    <p><?= $this->e(t($restored ? 'autosave.restored' : 'autosave.found', time: $savedAt)) ?></p>
    <?php if (!$restored): ?><a class="button primary" href="<?= $this->e($editUrl) ?>?draft=restore"><?= t('autosave.restore') ?></a><?php endif ?>
    <form method="post" action="/admin/drafts/discard" class="inline">
      <?= $this->csrfField($c) ?><input type="hidden" name="post" value="<?= $this->e($key) ?>">
      <button><?= t($restored ? 'autosave.discard_restored' : 'autosave.discard') ?></button>
    </form>
  </div>
<?php endif ?>

<form class="editor" method="post" action="<?= $post !== null ? "/admin/posts/{$post->id}" : '/admin/posts' ?>" enctype="multipart/form-data"
  data-autosave="/admin/drafts" data-saved="<?= $this->e(t('autosave.saved_at')) ?>" data-saving="<?= $this->e(t('autosave.saving')) ?>"
  data-failed="<?= $this->e(t('autosave.failed')) ?>">
  <?= $this->csrfField($c) ?>
  <input type="hidden" name="post" value="<?= $this->e($key) ?>">
  <div class="locale-tabs" role="tablist" aria-label="<?= $this->e(t('translations.tabs')) ?>" data-tabs hidden>
    <?php foreach (Blog\Locales::ALL as $l): $state = $l === $default ? null : $states[$l]; ?>
      <button type="button" role="tab" id="tab-<?= $l ?>-label" aria-controls="tab-<?= $l ?>" aria-selected="<?= $l === $open ? 'true' : 'false' ?>"<?= $l === $open ? '' : ' tabindex="-1"' ?>>
        <span lang="<?= $l ?>"><?= $this->e(t("language.$l")) ?></span>
        <?php if ($state === null): ?><small class="muted"><?= t('translations.original') ?></small>
        <?php else: ?><span class="badge tr-<?= $state ?>"><?= t("translations.$state") ?></span><?php endif ?>
      </button>
    <?php endforeach ?>
  </div>

  <section class="locale-panel" id="tab-<?= $default ?>" role="tabpanel" aria-labelledby="tab-<?= $default ?>-label" data-locale="<?= $default ?>">
    <h2 class="panel-heading"><?= $this->e(t("language.$default")) ?> <small class="muted"><?= t('translations.original') ?></small></h2>
    <div class="fields">
      <label class="grow"><?= t('admin.title_field') ?>
        <input name="title" value="<?= $this->e($values['title']) ?>" maxlength="200" required<?= $invalid('title') ?>>
        <?= $error('title') ?>
      </label>
      <label><?= t('admin.slug') ?>
        <input name="slug" value="<?= $this->e($values['slug']) ?>" maxlength="220" placeholder="<?= $this->e(t('admin.slug_hint')) ?>"<?= $invalid('slug') ?>>
        <?= $error('slug') ?>
      </label>
      <label><?= t('admin.tags') ?>
        <input name="tags" value="<?= $this->e($values['tags']) ?>" placeholder="<?= $this->e(t('admin.tags_hint')) ?>"<?= $invalid('tags') ?>>
        <?= $error('tags') ?>
      </label>
    </div>
    <div class="split">
      <label><?= t('admin.body') ?>
        <textarea name="body" rows="22" data-preview="#preview" data-csrf="<?= $this->e($c->csrf()) ?>"<?= $invalid('body') ?>><?= $this->e($values['body']) ?></textarea>
        <?= $error('body') ?>
      </label>
      <div>
        <span class="label"><?= t('admin.preview') ?></span>
        <div class="prose preview" id="preview"><?= $preview ?></div>
      </div>
    </div>
    <?= $this->partial('admin/seo-fields', ['prefix' => '', 'values' => $values, 'errors' => $errors, 'open' => $values['excerpt'] !== '' || $values['seo_title'] !== '' || $values['seo_description'] !== '']) ?>
  </section>

  <?php foreach (Blog\Locales::others() as $l): $tr = $values['tr'][$l]; $p = "tr_{$l}_"; $state = $states[$l]; ?>
    <section class="locale-panel" id="tab-<?= $l ?>" role="tabpanel" aria-labelledby="tab-<?= $l ?>-label" data-locale="<?= $l ?>" lang="<?= $l ?>">
      <h2 class="panel-heading"><span><?= $this->e(t("language.$l")) ?></span> <span class="badge tr-<?= $state ?>" lang="<?= locale() ?>"><?= t("translations.$state") ?></span></h2>
      <div class="translation-state <?= $state ?>" lang="<?= locale() ?>">
        <p><?= $this->e(t("translations.{$state}_hint", language: t("language.$l"))) ?></p>
        <?php if ($state === Blog\Translations::OUTDATED && $post !== null): ?>
          <button class="confirm-translation" formaction="/admin/posts/<?= $post->id ?>/translations/<?= $l ?>/confirm" formmethod="post" formnovalidate><?= t('translations.confirm') ?></button>
        <?php endif ?>
        <?php if ($post !== null && $post->published && isset($post->alternates[$l])): ?>
          <a href="<?= $this->e(Blog\Locales::prefix($l) . '/posts/' . rawurlencode($post->alternates[$l])) ?>"><?= t('admin.view') ?> ↗</a>
        <?php endif ?>
      </div>
      <div class="fields">
        <label class="grow"><span lang="<?= locale() ?>"><?= t('admin.title_field') ?></span>
          <input name="<?= $p ?>title" value="<?= $this->e($tr['title']) ?>" maxlength="200" placeholder="<?= $this->e($values['title']) ?>"<?= $invalid($p . 'title') ?>>
          <?= $error($p . 'title') ?>
        </label>
        <label><span lang="<?= locale() ?>"><?= t('admin.slug') ?></span>
          <input name="<?= $p ?>slug" value="<?= $this->e($tr['slug']) ?>" maxlength="220" placeholder="<?= $this->e(t('admin.slug_hint')) ?>"<?= $invalid($p . 'slug') ?>>
          <?= $error($p . 'slug') ?>
        </label>
      </div>
      <div class="split">
        <label><span lang="<?= locale() ?>"><?= t('admin.body') ?></span>
          <textarea name="<?= $p ?>body" rows="22" data-preview="#preview-<?= $l ?>" data-csrf="<?= $this->e($c->csrf()) ?>"<?= $invalid($p . 'body') ?>><?= $this->e($tr['body']) ?></textarea>
          <?= $error($p . 'body') ?>
        </label>
        <div>
          <span class="label" lang="<?= locale() ?>"><?= t('admin.preview') ?></span>
          <div class="prose preview" id="preview-<?= $l ?>"><?= Blog\Markdown::toHtml($tr['body']) ?></div>
        </div>
      </div>
      <details class="original" lang="<?= $default ?>">
        <summary lang="<?= locale() ?>"><?= t('translations.show_original', language: t("language.$default")) ?></summary>
        <div class="prose small"><?= Blog\Markdown::toHtml((string)$values['body']) ?></div>
      </details>
      <?= $this->partial('admin/seo-fields', ['prefix' => $p, 'values' => $tr, 'errors' => $errors, 'open' => $tr['excerpt'] !== '' || $tr['seo_title'] !== '' || $tr['seo_description'] !== '']) ?>
      <p class="hint" lang="<?= locale() ?>"><?= t('translations.empty_hint') ?></p>
    </section>
  <?php endforeach ?>

  <div class="editor-extras">
    <fieldset class="cover-field" id="cover">
      <legend><?= t('cover.heading') ?></legend>
      <?php if ($cover !== null): ?>
        <img class="cover-thumb" src="<?= $this->e($cover['url']) ?>" alt="" width="<?= $cover['width'] ?>" height="<?= $cover['height'] ?>">
        <label class="check"><input type="checkbox" name="remove_cover" value="1"> <?= t('cover.remove') ?></label>
      <?php endif ?>
      <label><?= t($cover !== null ? 'cover.replace' : 'cover.choose') ?>
        <input type="file" name="cover" accept="image/jpeg,image/png,image/webp,image/gif"<?= $invalid('cover') ?>>
      </label>
      <?= $error('cover') ?>
      <p class="hint"><?= $this->e(t('cover.hint', n: Blog\Uploads::megabytes($maxUpload))) ?></p>
    </fieldset>
    <fieldset class="status-field" id="status">
      <legend><?= t('status.heading') ?></legend>
      <?php foreach (Blog\Posts::STATUSES as $s): ?>
        <label class="check"><input type="radio" name="status" value="<?= $s ?>"<?= $status === $s ? ' checked' : '' ?>> <?= t("status.$s") ?>
          <small class="muted"><?= t("status.{$s}_hint") ?></small></label>
      <?php endforeach ?>
      <label class="publish-at"><?= t('status.publish_at', zone: $time->abbreviation()) ?>
        <input type="datetime-local" name="publish_at" step="60" value="<?= $this->e($values['publish_at']) ?>"<?= $invalid('publish_at') ?>
          data-local="<?= $this->e(t('status.local_time')) ?>" data-offset="<?= $this->e((new DateTimeImmutable('now', new DateTimeZone($time->name)))->format('P')) ?>">
        <?= $error('publish_at') ?>
        <small class="muted" id="publish-at-local"><?= $this->e(t('status.zone_now', time: substr($time->now(), 0, 16), zone: $time->offsetLabel())) ?></small>
      </label>
      <?= $error('status') ?>
    </fieldset>
  </div>
  <div class="form-actions">
    <span></span>
    <span class="save-area">
      <span class="autosave" id="autosave" role="status" aria-live="polite"></span>
      <button class="primary"><?= t('admin.save') ?></button>
    </span>
  </div>
</form>

<section class="panel images" id="images">
  <h2><?= t('upload.heading') ?></h2>
  <ul class="image-list" id="image-list">
    <?php foreach ($images as $img): $md = '![' . $img['original'] . '](/uploads/' . $img['name'] . ')'; ?>
      <li>
        <img src="/uploads/<?= $this->e($img['thumb']) ?>" alt="<?= $this->e($img['original']) ?>" width="<?= $img['width'] ?>" height="<?= $img['height'] ?>" loading="lazy">
        <span><strong><?= $this->e($img['original']) ?></strong><br><small class="muted"><?= $img['width'] ?>×<?= $img['height'] ?> · <?= $this->e(t('upload.kb', n: max(1, (int)round($img['size'] / 1024)))) ?></small>
          <code><?= $this->e($md) ?></code></span>
        <button type="button" class="link insert-image" data-markdown="<?= $this->e($md) ?>" hidden><?= t('upload.insert') ?></button>
      </li>
    <?php endforeach ?>
  </ul>
  <form method="post" action="/admin/uploads" enctype="multipart/form-data" class="upload-form" id="upload-form"
    data-uploading="<?= $this->e(t('upload.uploading')) ?>" data-inserted="<?= $this->e(t('upload.inserted')) ?>" data-insert="<?= $this->e(t('upload.insert')) ?>"
    data-max="<?= $maxUpload ?>" data-too-large="<?= $this->e(t('upload.too_large', n: Blog\Uploads::megabytes($maxUpload))) ?>">
    <?= $this->csrfField($c) ?>
    <input type="hidden" name="post" value="<?= $this->e($key) ?>">
    <label><?= t('upload.choose') ?>
      <input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/gif" required>
    </label>
    <button><?= t('upload.submit') ?></button>
    <p class="hint"><?= $this->e(t('upload.hint', n: Blog\Uploads::megabytes($maxUpload))) ?></p>
    <p class="upload-status" id="upload-status" role="status" aria-live="polite"></p>
  </form>
</section>

<section class="panel gallery-editor" id="gallery">
  <h2><?= t('gallery.heading') ?> <?php if ($gallery): ?><small><?= count($gallery) ?></small><?php endif ?></h2>
  <?php if ($post === null): ?>
    <p class="hint"><?= t('gallery.save_first') ?></p>
  <?php else: ?>
    <?php if ($gallery): ?>
      <form method="post" action="/admin/posts/<?= $post->id ?>/gallery/save" id="gallery-form" data-moved="<?= $this->e(t('gallery.moved')) ?>">
        <?= $this->csrfField($c) ?>
        <ol class="gallery-list" id="gallery-list">
          <?php foreach ($gallery as $i => $img): ?>
            <li data-id="<?= $img['id'] ?>">
              <img src="/uploads/<?= $this->e($img['thumb']) ?>" alt="" width="<?= $img['width'] ?>" height="<?= $img['height'] ?>" loading="lazy">
              <label class="alt"><?= t('gallery.alt') ?>
                <input name="alt[<?= $img['id'] ?>]" value="<?= $this->e($img['alt']) ?>" maxlength="<?= Blog\Uploads::ALT_MAX ?>" placeholder="<?= $this->e(t('gallery.alt_hint')) ?>">
              </label>
              <label class="position"><?= t('gallery.position') ?>
                <input type="number" name="position[<?= $img['id'] ?>]" value="<?= $i + 1 ?>" min="1" max="<?= Blog\Uploads::GALLERY_MAX ?>">
              </label>
              <span class="move" hidden>
                <button type="button" class="link move-up" aria-label="<?= $this->e(t('gallery.up')) ?>" title="<?= $this->e(t('gallery.up')) ?>">↑</button>
                <button type="button" class="link move-down" aria-label="<?= $this->e(t('gallery.down')) ?>" title="<?= $this->e(t('gallery.down')) ?>">↓</button>
              </span>
              <label class="check remove"><input type="checkbox" name="remove[]" value="<?= $img['id'] ?>"> <?= t('gallery.remove') ?></label>
            </li>
          <?php endforeach ?>
        </ol>
        <p class="form-actions"><span class="hint"><?= t('gallery.order_hint') ?></span><button class="primary"><?= t('gallery.save') ?></button></p>
      </form>
    <?php else: ?>
      <p class="empty"><?= t('gallery.empty') ?></p>
    <?php endif ?>
    <form method="post" action="/admin/posts/<?= $post->id ?>/gallery" enctype="multipart/form-data" class="upload-form" id="gallery-upload">
      <?= $this->csrfField($c) ?>
      <label><?= t('gallery.choose') ?>
        <input type="file" name="images[]" multiple accept="image/jpeg,image/png,image/webp,image/gif" required>
      </label>
      <button><?= t('gallery.add') ?></button>
      <p class="hint"><?= $this->e(t('gallery.hint', n: Blog\Uploads::megabytes($maxUpload), max: Blog\Uploads::GALLERY_BATCH)) ?></p>
    </form>
  <?php endif ?>
</section>
