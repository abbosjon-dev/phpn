<?php
/**
 * The excerpt and the search engine fields of one language of the editor (a disclosure, open when one is filled in).
 *
 * @var Blog\View $this
 * @var string $prefix the field names' prefix: "" (the default language) or "tr_uz_"
 * @var array{excerpt: string, seo_title: string, seo_description: string} $values
 * @var array<string, string> $errors
 * @var bool $open
 */
$err = fn (string $f): string => isset($errors[$prefix . $f]) ? '<span class="error" id="err-' . $prefix . $f . '">' . $this->e($errors[$prefix . $f]) . '</span>' : '';
$inv = fn (string $f): string => isset($errors[$prefix . $f]) ? ' aria-invalid="true" aria-describedby="err-' . $prefix . $f . '"' : '';
$open = $open || isset($errors[$prefix . 'excerpt']) || isset($errors[$prefix . 'seo_title']) || isset($errors[$prefix . 'seo_description']);
?>
<details class="seo-fields"<?= $open ? ' open' : '' ?>>
  <summary lang="<?= locale() ?>"><?= t('seo.heading') ?></summary>
  <label><span lang="<?= locale() ?>"><?= t('field.excerpt') ?></span>
    <textarea name="<?= $prefix ?>excerpt" rows="2" maxlength="500"<?= $inv('excerpt') ?>><?= $this->e($values['excerpt']) ?></textarea>
    <?= $err('excerpt') ?>
    <small class="muted" lang="<?= locale() ?>"><?= t('seo.excerpt_hint') ?></small>
  </label>
  <div class="row">
    <label><span lang="<?= locale() ?>"><?= t('field.seo_title') ?></span>
      <input name="<?= $prefix ?>seo_title" value="<?= $this->e($values['seo_title']) ?>" maxlength="200"<?= $inv('seo_title') ?>>
      <?= $err('seo_title') ?>
    </label>
    <label><span lang="<?= locale() ?>"><?= t('field.seo_description') ?></span>
      <input name="<?= $prefix ?>seo_description" value="<?= $this->e($values['seo_description']) ?>" maxlength="300"<?= $inv('seo_description') ?>>
      <?= $err('seo_description') ?>
    </label>
  </div>
  <small class="muted" lang="<?= locale() ?>"><?= t('seo.hint') ?></small>
</details>
