<?php
/**
 * @var Blog\View $this
 * @var Blog\Post $post
 * @var ?Blog\Http\Context $c
 */
$tagUrl = static fn (string $slug): string => (isset($c) ? $c->url('/tags/') : '/tags/') . rawurlencode($slug);
?>
<article class="card<?= $post->cover !== null ? ' with-cover' : '' ?>">
  <?php if (($thumb = $post->coverImage(400)) !== null): ?>
    <a class="card-cover" href="<?= $this->e($post->path()) ?>" tabindex="-1" aria-hidden="true"><img src="<?= $this->e($thumb['url']) ?>" alt="" width="<?= $thumb['width'] ?>" height="<?= $thumb['height'] ?>" loading="lazy"></a>
  <?php endif ?>
  <h2><a href="<?= $this->e($post->path()) ?>"<?= $post->locale !== locale() ? ' lang="' . $post->locale . '"' : '' ?>><?= $this->e($post->title) ?></a></h2>
  <p class="meta">
    <time datetime="<?= Blog\Post::iso($post->date()) ?>"><?= $this->date($post->date()) ?></time>
    <?php if ($post->author !== null && $post->authorSlug !== null && empty($hideAuthor)): ?>· <a href="/authors/<?= $this->e($post->authorSlug) ?>"><?= $this->e($post->author) ?></a><?php endif ?>
    · <?= t('post.minutes', n: $post->minutes()) ?>
    · <?= t('post.comments', n: $post->commentCount) ?>
  </p>
  <p class="excerpt"><?= $this->e($post->excerpt()) ?></p>
  <p class="tags">
    <?php foreach ($post->tags as $tag): ?>
      <a class="tag" href="<?= $this->e($tagUrl($tag['slug'])) ?>">#<?= $this->e($tag['name']) ?></a>
    <?php endforeach ?>
  </p>
</article>
