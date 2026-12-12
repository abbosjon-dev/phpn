<?php
/**
 * /admin: every post, drafts too.
 *
 * @var App\View $this
 * @var App\Http\Context $c
 * @var list<App\Post> $posts
 */
?>
<div class="admin-head">
  <h1><?= t('admin.title') ?> <small><?= count($posts) ?></small></h1>
  <span>
    <a class="button" href="/admin/stats"><?= t('stats.title') ?></a>
    <a class="button primary" href="/admin/posts/new">+ <?= t('admin.new_post') ?></a>
  </span>
</div>

<table>
  <thead>
    <tr><th><?= t('field.title') ?></th><th><?= t('admin.status') ?></th><th><?= t('admin.date') ?></th><th class="num"><?= t('admin.views') ?></th><th></th></tr>
  </thead>
  <tbody>
  <?php foreach ($posts as $post): ?>
    <tr>
      <td><a href="/admin/posts/<?= $post->id ?>/edit"><?= $this->e($post->title) ?></a><br><small class="muted">/posts/<?= $this->e($post->slug) ?></small></td>
      <td><span class="badge <?= $post->published ? 'live' : $post->status ?>"><?= t($post->published ? 'admin.published' : "status.{$post->status}") ?></span></td>
      <td><?= $this->date($post->publishAt ?? $post->createdAt) ?><?php if ($post->publishAt !== null): ?><br><small class="muted"><?= substr($post->publishAt, 11, 5) ?> UTC</small><?php endif ?></td>
      <td class="num"><?= $post->views ?></td>
      <td class="actions">
        <?php if ($post->published): ?><a href="/posts/<?= $this->e($post->slug) ?>"><?= t('admin.view') ?></a><?php else: ?><a href="/admin/posts/<?= $post->id ?>/preview"><?= t('admin.preview') ?></a><?php endif ?>
        <form method="post" action="/admin/posts/<?= $post->id ?>/delete" class="inline">
          <?= $this->csrfField($c) ?><button class="link danger"><?= t('admin.delete') ?></button>
        </form>
      </td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php if (!$posts): ?>
  <p class="empty"><?= t('home.empty') ?></p>
<?php endif ?>
