<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var list<array{name: string, slug: string, count: int, lastmod: string}> $tags every tag with published posts, by name
 */
// w1 .. w5: the most used tags are set larger (the CSP allows no inline styles)
$max = $tags ? max(array_column($tags, 'count')) : 1;
?>
<h1 class="page-title"><?= t('tags.title') ?> <small class="muted"><?= count($tags) ?></small></h1>
<?php if (!$tags): ?>
  <p class="empty"><?= t('tags.empty') ?></p>
<?php else: ?>
  <ul class="tag-index">
    <?php foreach ($tags as $tag): ?>
      <li>
        <a class="w<?= 1 + (int)floor(4 * ($tag['count'] - 1) / max(1, $max - 1)) ?>" href="<?= $this->e($c->url('/tags/' . rawurlencode($tag['slug']))) ?>">#<?= $this->e($tag['name']) ?></a>
        <span class="count"><?= t('tags.posts', n: $tag['count']) ?></span>
      </li>
    <?php endforeach ?>
  </ul>
<?php endif ?>
