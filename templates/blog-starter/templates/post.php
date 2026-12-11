<?php
/**
 * One post: /posts/{slug}
 *
 * @var App\View $this
 * @var App\Http\Context $c
 * @var App\Post $post
 */
?>
<article class="post">
  <p class="back"><a href="/">← <?= t('post.back') ?></a></p>
  <h1><?= $this->e($post->title) ?><?php if (!$post->published): ?> <span class="badge draft"><?= t('admin.draft') ?></span><?php endif ?></h1>
  <p class="meta">
    <time datetime="<?= $this->e($post->createdAt) ?>"><?= $this->date($post->createdAt) ?></time>
    <?php if ($c->user() !== null): ?> · <a href="/admin/posts/<?= $post->id ?>/edit"><?= t('admin.edit') ?></a><?php endif ?>
  </p>
  <div class="prose">
    <?= $this->paragraphs($post->body) ?>
  </div>
</article>
