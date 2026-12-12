<?php
/**
 * A post's status as a badge: Published, Scheduled (with the time, UTC) or Draft.
 *
 * @var Blog\View $this
 * @var Blog\Post $post
 */
?>
<?php if ($post->published): ?><span class="badge live"><?= t('admin.published_label') ?></span><?php elseif ($post->scheduled()): ?><span class="badge scheduled" title="<?= $this->e(substr((string)$post->publishAt, 0, 16)) ?> UTC"><?= t('status.scheduled') ?></span><?php else: ?><span class="badge draft"><?= t('admin.draft') ?></span><?php endif ?>
