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

<?php if ($posts): ?>
<form class="bulk-bar" id="bulk" method="post" action="/admin/posts/bulk">
  <?= $this->csrfField($c) ?>
  <label><?= t('bulk.action') ?>
    <select name="action">
      <?php foreach (App\Http\AdminController::BULK_ACTIONS as $a): ?><option value="<?= $a ?>"><?= t("bulk.$a") ?></option><?php endforeach ?>
    </select>
  </label>
  <button><?= t('bulk.apply') ?></button>
</form>
<?php endif ?>

<table>
  <thead>
    <tr><th class="select"></th><th><?= t('field.title') ?></th><th><?= t('admin.status') ?></th><th><?= t('admin.date') ?></th><th class="num"><?= t('admin.views') ?></th><th></th></tr>
  </thead>
  <tbody>
  <?php foreach ($posts as $post): ?>
    <tr>
      <td class="select"><input type="checkbox" name="ids[]" value="<?= $post->id ?>" form="bulk" aria-label="<?= $this->e(t('bulk.select', title: $post->title)) ?>"></td>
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
