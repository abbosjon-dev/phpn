<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $status the list shown: pending, approved or spam
 * @var array{pending: int, approved: int, spam: int} $counts
 * @var Blog\Page $page comments with their post (Blog\Comments::moderation())
 */
?>
<div class="admin-head">
  <h1><?= t('moderation.title') ?></h1>
  <span class="head-actions">
    <a class="button" href="/admin"><?= t('admin.title') ?></a>
    <a class="button" href="/admin/security"><?= t('security.title') ?></a>
  </span>
</div>

<ul class="tabs">
  <?php foreach (Blog\Comments::STATUSES as $s): ?>
    <li><a href="/admin/comments?status=<?= $s ?>"<?= $s === $status ? ' aria-current="page"' : '' ?>><?= t("moderation.$s") ?> <small><?= $counts[$s] ?></small></a></li>
  <?php endforeach ?>
</ul>

<?php if ($status === Blog\Comments::PENDING && $page->items): ?>
  <p class="pending-note muted"><?= t('moderation.pending_text') ?></p>
<?php endif ?>

<?php if (!$page->items): ?>
  <p class="empty"><?= t("moderation.empty_$status") ?></p>
<?php endif ?>

<ul class="moderation">
  <?php foreach ($page->items as $comment): ?>
    <li id="comment-<?= $comment['id'] ?>">
      <p class="who">
        <strong><?= $this->e($comment['author']) ?></strong>
        <?php if ($comment['email'] !== null): ?><a class="muted" href="mailto:<?= $this->e($comment['email']) ?>"><?= $this->e($comment['email']) ?></a><?php endif ?>
        <span class="muted"><?= $this->date($comment['created_at']) ?> <?= $this->e(substr($comment['created_at'], 11, 5)) ?> UTC<?php if ($comment['ip'] !== null): ?> · <?= $this->e($comment['ip']) ?><?php endif ?></span>
        <span class="badge <?= $comment['status'] ?>"><?= t("moderation.{$comment['status']}_one") ?></span>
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
        <form method="post" action="/admin/comments/<?= $comment['id'] ?>/delete" data-confirm="<?= $this->e(t('admin.confirm_delete_comment')) ?>">
          <?= $this->csrfField($c) ?><input type="hidden" name="back" value="<?= $status ?>"><input type="hidden" name="page" value="<?= $page->page ?>">
          <button class="danger"><?= t('admin.delete') ?></button>
        </form>
      </div>
    </li>
  <?php endforeach ?>
</ul>

<?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
