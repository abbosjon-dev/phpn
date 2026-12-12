<?php
/**
 * One post: /posts/{slug}
 *
 * @var App\View $this
 * @var App\Http\Context $c
 * @var App\Post $post
 */
?>
<?php if (!$post->published): ?>
  <p class="preview-banner"><?= $this->e($post->status === 'scheduled'
      ? t('preview.scheduled', time: substr((string)$post->publishAt, 0, 16) . ' UTC') : t('preview.draft')) ?></p>
<?php endif ?>
<article class="post">
  <p class="back"><a href="/">← <?= t('post.back') ?></a></p>
  <h1><?= $this->e($post->title) ?><?php if (!$post->published): ?> <span class="badge <?= $post->status ?>"><?= t("status.{$post->status}") ?></span><?php endif ?></h1>
  <p class="meta">
    <time datetime="<?= $this->e($post->createdAt) ?>"><?= $this->date($post->createdAt) ?></time>
    <?php if ($c->user() !== null): ?> · <a href="/admin/posts/<?= $post->id ?>/edit"><?= t('admin.edit') ?></a><?php endif ?>
  </p>
  <div class="prose">
    <?= $this->paragraphs($post->body) ?>
  </div>
</article>
