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
  <a class="button primary" href="/admin/posts/new">+ <?= t('admin.new_post') ?></a>
</div>

<table>
  <thead>
    <tr><th><?= t('field.title') ?></th><th><?= t('admin.status') ?></th><th><?= t('admin.date') ?></th><th></th></tr>
  </thead>
  <tbody>
  <?php foreach ($posts as $post): ?>
    <tr>
      <td><a href="/admin/posts/<?= $post->id ?>/edit"><?= $this->e($post->title) ?></a><br><small class="muted">/posts/<?= $this->e($post->slug) ?></small></td>
      <td><span class="badge <?= $post->published ? 'live' : 'draft' ?>"><?= t($post->published ? 'admin.published' : 'admin.draft') ?></span></td>
      <td><?= $this->date($post->createdAt) ?></td>
      <td class="actions">
        <a href="/posts/<?= $this->e($post->slug) ?>"><?= t('admin.view') ?></a>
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
