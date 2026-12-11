<?php
/**
 * The home page: the published posts, newest first.
 *
 * @var App\View $this
 * @var list<App\Post> $posts
 */
?>
<p class="intro"><?= t('home.tagline') ?></p>

<?php foreach ($posts as $post): ?>
  <article class="card">
    <h2><a href="/posts/<?= $this->e($post->slug) ?>"><?= $this->e($post->title) ?></a></h2>
    <p class="meta"><time datetime="<?= $this->e($post->createdAt) ?>"><?= $this->date($post->createdAt) ?></time></p>
    <p class="excerpt"><?= $this->e($post->excerpt()) ?></p>
  </article>
<?php endforeach ?>
<?php if (!$posts): ?>
  <p class="empty"><?= t('home.empty') ?></p>
<?php endif ?>
