<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $status the list shown: pending, approved or spam
 * @var array{pending: int, approved: int, spam: int} $counts
 * @var Blog\Page $page comments with their post (Blog\Comments::moderation())
 * @var string $mode the moderation mode (Blog\Moderation::MODES)
 */
?>
<div class="admin-head">
  <h1><?= t('moderation.title') ?></h1>
  <span class="head-actions">
    <a class="button" href="/admin"><?= t('admin.title') ?></a>
    <a class="button" href="/admin/comments/settings"><?= t('moderation_settings.title') ?></a>
    <a class="button" href="/admin/notifications"><?= t('notifications.title') ?></a>
  </span>
</div>

<ul class="tabs">
  <?php foreach (Blog\Comments::STATUSES as $s): ?>
    <li><a href="/admin/comments?status=<?= $s ?>"<?= $s === $status ? ' aria-current="page"' : '' ?>><?= t("moderation.$s") ?> <small><?= $counts[$s] ?></small></a></li>
  <?php endforeach ?>
</ul>

<p class="muted mode-note"><?= $this->e(t("moderation.mode_$mode")) ?> <a href="/admin/comments/settings"><?= t('moderation.change') ?></a></p>

<?php if ($status === Blog\Comments::PENDING && $page->items): ?>
  <p class="pending-note muted"><?= t('moderation.pending_text') ?></p>
<?php endif ?>

<?php if ($page->items): ?>
<form class="bulk-bar" id="bulk-comments" method="post" action="/admin/comments/bulk" data-count="<?= $this->e(t('bulk.selected')) ?>">
  <?= $this->csrfField($c) ?><input type="hidden" name="back" value="<?= $status ?>"><input type="hidden" name="page" value="<?= $page->page ?>">
  <label class="select-all"><input type="checkbox" class="bulk-all" hidden> <span class="bulk-count" role="status" aria-live="polite"></span></label>
  <label><?= t('bulk.action_comments') ?>
    <select name="action">
      <?php foreach (Blog\Http\AdminController::COMMENT_BULK_ACTIONS as $a): ?>
        <option value="<?= $a ?>"><?= t("bulk.comments_$a") ?></option>
      <?php endforeach ?>
    </select>
  </label>
  <button class="primary"><?= t('bulk.apply') ?></button>
</form>
<?php endif ?>

<?php if (!$page->items): ?>
  <p class="empty"><?= t("moderation.empty_$status") ?></p>
<?php endif ?>

<ul class="moderation">
  <?php foreach ($page->items as $comment): ?>
    <li id="comment-<?= $comment['id'] ?>">
      <input class="pick" type="checkbox" name="ids[]" value="<?= $comment['id'] ?>" form="bulk-comments" aria-label="<?= $this->e(t('bulk.select_comment', name: $comment['author'])) ?>">
      <p class="who">
        <strong><?= $this->e($comment['author']) ?></strong>
        <?php if ($comment['email'] !== null): ?><a class="muted" href="mailto:<?= $this->e($comment['email']) ?>"><?= $this->e($comment['email']) ?></a><?php endif ?>
        <span class="muted"><?= $this->date($comment['created_at']) ?> <?= $this->e(substr($comment['created_at'], 11, 5)) ?> UTC<?php if ($comment['ip'] !== null): ?> · <?= $this->e($comment['ip']) ?><?php endif ?></span>
        <span class="badge <?= $comment['status'] ?>"><?= t("moderation.{$comment['status']}_one") ?></span>
        <?php if ($comment['reason'] !== null && $comment['status'] !== 'approved'): ?><span class="reason muted"><?= $this->e(t("moderation.reason_{$comment['reason']}")) ?></span><?php endif ?>
      </p>
      <p class="muted"><?= t('moderation.on') ?> <a href="/posts/<?= $this->e($comment['post_slug']) ?><?= $comment['status'] === 'approved' ? '#comment-' . $comment['id'] : '' ?>"><?= $this->e($comment['post_title']) ?></a></p>
      <div class="body prose small"><?= Blog\Comments::render($comment['body']) /* escaped, URLs linked */ ?></div>
      <div class="buttons">
        <?php if ($comment['status'] !== 'approved'): ?>
          <form method="post" action="/admin/comments/<?= $comment['id'] ?>/approve">
            <?= $this->csrfField($c) ?><input type="hidden" name="back" value="<?= $status ?>"><input type="hidden" name="page" value="<?= $page->page ?>">
            <button class="approve"><?= t($comment['status'] === 'spam' ? 'moderation.not_spam' : 'moderation.approve') ?></button>
          </form>
        <?php endif ?>
        <?php if ($comment['status'] !== 'spam'): ?>
          <form method="post" action="/admin/comments/<?= $comment['id'] ?>/spam">
            <?= $this->csrfField($c) ?><input type="hidden" name="back" value="<?= $status ?>"><input type="hidden" name="page" value="<?= $page->page ?>">
            <button><?= t('moderation.spam_button') ?></button>
          </form>
        <?php endif ?>
        <?php $reject = $comment['status'] === 'pending'; ?>
        <form method="post" action="/admin/comments/<?= $comment['id'] ?>/<?= $reject ? 'reject' : 'delete' ?>" data-confirm="<?= $this->e(t('admin.confirm_delete_comment')) ?>">
          <?= $this->csrfField($c) ?><input type="hidden" name="back" value="<?= $status ?>"><input type="hidden" name="page" value="<?= $page->page ?>">
          <button class="danger"><?= t($reject ? 'moderation.reject' : 'admin.delete') ?></button>
        </form>
      </div>
    </li>
  <?php endforeach ?>
</ul>

<?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
