<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Page $page
 * @var list<array{id: int, author: string, body: string, created_at: string, status: string, post_title: string, post_slug: string}> $comments
 * @var int $pending comments waiting for moderation
 * @var array<int, array<string, string>> $translations post id => language => missing, outdated or current
 * @var Blog\SiteTime $time
 */
?>
<div class="admin-head">
  <h1><?= t('admin.title') ?> <small><?= $page->total ?></small></h1>
  <span class="head-actions">
    <a class="button" href="/admin/comments"><?= t('moderation.title') ?><?php if ($pending > 0): ?> <span class="badge pending"><?= $pending ?></span><?php endif ?></a>
    <a class="button" href="/admin/notifications"><?= t('notifications.title') ?></a>
    <a class="button" href="/admin/calendar"><?= t('calendar.title') ?></a>
    <a class="button" href="/admin/stats"><?= t('stats.title') ?></a>
    <a class="button" href="/admin/transfer"><?= t('transfer.title') ?></a>
    <a class="button" href="/admin/profile"><?= t('profile.title') ?></a>
    <a class="button" href="/admin/security"><?= t('security.title') ?></a>
    <?php if ($c->isAdmin()): ?>
      <a class="button" href="/admin/users"><?= t('users.title') ?></a>
      <a class="button" href="/admin/settings"><?= t('settings.title') ?></a>
      <a class="button" href="/admin/activity"><?= t('activity.title') ?></a>
    <?php endif ?>
    <a class="button primary" href="/admin/posts/new">+ <?= t('admin.new_post') ?></a>
  </span>
</div>

<form class="bulk-bar" id="bulk" method="post" action="/admin/posts/bulk" data-count="<?= $this->e(t('bulk.selected')) ?>">
  <?= $this->csrfField($c) ?>
  <span class="bulk-count" id="bulk-count" role="status" aria-live="polite"></span>
  <label><?= t('bulk.action') ?>
    <select name="action">
      <?php foreach (Blog\Http\AdminController::BULK_ACTIONS as $a): ?>
        <option value="<?= $a ?>"><?= t("bulk.$a") ?></option>
      <?php endforeach ?>
    </select>
  </label>
  <label class="bulk-tag"><?= t('bulk.tag_field') ?>
    <input name="tag" maxlength="50" placeholder="<?= $this->e(t('bulk.tag_hint')) ?>">
  </label>
  <button class="primary"><?= t('bulk.apply') ?></button>
</form>

<div class="admin-grid">
  <table class="posts-table">
    <thead>
      <tr><th class="select"><input type="checkbox" id="bulk-all" aria-label="<?= $this->e(t('bulk.select_all')) ?>" hidden></th><th><?= t('admin.col_title') ?></th><th><?= t('admin.col_status') ?></th><th><?= t('translations.column') ?></th><th><?= t('admin.col_date') ?></th><th class="num"><?= t('admin.col_comments') ?></th><th class="num"><?= t('admin.col_views') ?></th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($page->items as $post): ?>
      <tr>
        <td class="select"><input type="checkbox" name="ids[]" value="<?= $post->id ?>" form="bulk" aria-label="<?= $this->e(t('bulk.select', title: $post->title)) ?>"></td>
        <td><a href="/admin/posts/<?= $post->id ?>/edit"><?= $this->e($post->title) ?></a><br><small class="muted">/posts/<?= $this->e($post->slug) ?></small></td>
        <td><?= $this->partial('admin/status', ['post' => $post]) ?></td>
        <td class="tr-states">
          <?php foreach ($translations[$post->id] ?? [] as $l => $state): ?>
            <a class="badge tr-<?= $state ?>" href="/admin/posts/<?= $post->id ?>/edit#tab-<?= $l ?>" title="<?= $this->e(t("language.$l") . ': ' . t("translations.$state")) ?>"><?= strtoupper($l) ?><span class="sr-only"> <?= $this->e(t("translations.$state")) ?></span></a>
          <?php endforeach ?>
        </td>
        <?php $shown = $post->scheduled() ? $time->toLocal((string)$post->publishAt) : $post->date(); ?>
        <td><?= $this->date($shown) ?><?php if ($post->scheduled()): ?><br><small class="muted"><?= $this->e(substr($shown, 11, 5) . ' ' . $time->abbreviation((string)$post->publishAt)) ?></small><?php endif ?></td>
        <td class="num"><?= $post->commentCount ?><?php if ($post->pendingCount > 0): ?><br><a class="badge pending" href="/admin/comments" title="<?= $this->e(t('moderation.pending')) ?>">+<?= $post->pendingCount ?></a><?php endif ?></td>
        <td class="num"><?= $post->views ?></td>
        <td class="actions">
          <?php if ($post->published): ?><a href="/posts/<?= $this->e($post->slug) ?>"><?= t('admin.view') ?></a><?php else: ?><a href="/admin/posts/<?= $post->id ?>/preview"><?= t('preview.link') ?></a><?php endif ?>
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
    <p class="muted"><a href="/admin/comments"><?= $this->e(t('moderation.waiting', n: $pending)) ?></a></p>
    <?php foreach ($comments as $comment): ?>
      <div class="comment small">
        <p class="who"><strong><?= $this->e($comment['author']) ?></strong><?php if ($comment['status'] !== 'approved'): ?> <span class="badge <?= $comment['status'] ?>"><?= t("moderation.{$comment['status']}_one") ?></span><?php endif ?>
          <a class="muted" href="/posts/<?= $this->e($comment['post_slug']) ?>#comment-<?= $comment['id'] ?>"><?= $this->e(t('admin.on_post', title: $comment['post_title'])) ?></a></p>
        <p><?= $this->e(mb_strlen($comment['body']) > 120 ? mb_substr($comment['body'], 0, 119) . '…' : $comment['body']) ?></p>
        <?php if ($comment['status'] === 'pending'): ?>
          <form class="inline" method="post" action="/admin/comments/<?= $comment['id'] ?>/approve">
            <?= $this->csrfField($c) ?><input type="hidden" name="back" value="admin"><button class="link"><?= t('moderation.approve') ?></button>
          </form> ·
        <?php endif ?>
        <form class="inline" method="post" action="/admin/comments/<?= $comment['id'] ?>/delete" data-confirm="<?= $this->e(t('admin.confirm_delete_comment')) ?>">
          <?= $this->csrfField($c) ?><input type="hidden" name="back" value="admin"><button class="link danger"><?= t('admin.delete') ?></button>
        </form>
      </div>
    <?php endforeach ?>
    <?php if (!$comments): ?><p class="empty"><?= t('admin.no_comments') ?></p><?php endif ?>
  </aside>
</div>

<?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
