<?php
/**
 * /admin/stats: posts per status and the most read posts.
 *
 * @var App\View $this
 * @var array<string, int> $counts status => number of posts
 * @var list<App\Post> $top
 */
?>
<div class="admin-head">
  <h1><?= t('stats.title') ?></h1>
  <a href="/admin"><?= t('admin.cancel') ?></a>
</div>

<div class="tiles">
  <?php foreach ($counts as $status => $n): ?>
    <div class="panel tile"><strong><?= $n ?></strong> <span class="muted"><?= t("status.$status") ?></span></div>
  <?php endforeach ?>
</div>

<h2><?= t('stats.top') ?></h2>
<table>
  <thead><tr><th><?= t('field.title') ?></th><th class="num"><?= t('admin.views') ?></th></tr></thead>
  <tbody>
  <?php foreach ($top as $post): ?>
    <tr><td><a href="/posts/<?= $this->e($post->slug) ?>"><?= $this->e($post->title) ?></a></td><td class="num"><?= $post->views ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php if (!$top): ?>
  <p class="empty"><?= t('stats.no_views') ?></p>
<?php endif ?>
