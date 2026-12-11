<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Page $page
 * @var list<array{id: int, author: string, body: string, created_at: string, post_title: string, post_slug: string}> $comments
 */
?>
<div class="admin-head">
  <h1><?= t('admin.title') ?> <small><?= $page->total ?></small></h1>
  <span class="head-actions">
    <a class="button" href="/admin/security"><?= t('security.title') ?></a>
    <a class="button primary" href="/admin/posts/new">+ <?= t('admin.new_post') ?></a>
  </span>
</div>

<div class="admin-grid">
  <table class="posts-table">
    <thead>
      <tr><th><?= t('admin.col_title') ?></th><th><?= t('admin.col_status') ?></th><th><?= t('admin.col_date') ?></th><th class="num"><?= t('admin.col_comments') ?></th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($page->items as $post): ?>
      <tr>
        <td><a href="/admin/posts/<?= $post->id ?>/edit"><?= $this->e($post->title) ?></a><br><small class="muted">/posts/<?= $this->e($post->slug) ?></small></td>
        <td><span class="badge <?= $post->published ? 'live' : 'draft' ?>"><?= t($post->published ? 'admin.published_label' : 'admin.draft') ?></span></td>
        <td><?= $this->date($post->date()) ?></td>
        <td class="num"><?= $post->commentCount ?></td>
        <td class="actions">
          <a href="/posts/<?= $this->e($post->slug) ?>"><?= t('admin.view') ?></a>
          <form method="post" action="/admin/posts/<?= $post->id ?>/delete" data-confirm="<?= $this->e(t('admin.confirm_delete')) ?>">
            <?= $this->csrfField($c) ?><button class="link danger"><?= t('admin.delete') ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>

  <aside class="panel" id="comments">
    <h2><?= t('admin.recent_comments') ?></h2>
    <?php foreach ($comments as $comment): ?>
      <div class="comment small">
        <p class="who"><strong><?= $this->e($comment['author']) ?></strong>
          <a class="muted" href="/posts/<?= $this->e($comment['post_slug']) ?>#comment-<?= $comment['id'] ?>"><?= $this->e(t('admin.on_post', title: $comment['post_title'])) ?></a></p>
        <p><?= $this->e(Blog\Markdown::excerpt($comment['body'], 120)) ?></p>
        <form method="post" action="/admin/comments/<?= $comment['id'] ?>/delete" data-confirm="<?= $this->e(t('admin.confirm_delete_comment')) ?>">
          <?= $this->csrfField($c) ?><button class="link danger"><?= t('admin.delete') ?></button>
        </form>
      </div>
    <?php endforeach ?>
    <?php if (!$comments): ?><p class="empty"><?= t('admin.no_comments') ?></p><?php endif ?>
  </aside>
</div>

<?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
