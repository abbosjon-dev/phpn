<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Author $author
 * @var Blog\Page $page the author's published posts
 * @var string $feed the author's RSS feed
 */
?>
<section class="author-profile">
  <?php if ($author->avatar !== null): ?>
    <img class="avatar" src="<?= $this->e($author->avatarUrl(256)) ?>" srcset="<?= $this->e($author->avatarUrl(64)) ?> 64w, <?= $this->e($author->avatarUrl(256)) ?> 256w"
      sizes="128px" width="128" height="128" alt="<?= $this->e($author->name) ?>">
  <?php else: ?>
    <span class="avatar initials" aria-hidden="true"><?= $this->e(mb_strtoupper(mb_substr($author->name, 0, 1))) ?></span>
  <?php endif ?>
  <div>
    <p class="kicker"><?= t('author.kicker') ?></p>
    <h1><?= $this->e($author->name) ?></h1>
    <?php if ($author->bio !== ''): ?>
      <div class="prose bio"><?= $author->bioHtml() /* Markdown output is escaped by the renderer */ ?></div>
    <?php endif ?>
    <?php if ($author->links): ?>
      <ul class="author-links">
        <?php foreach ($author->links as $link): ?>
          <li><a href="<?= $this->e($link) ?>" rel="me nofollow noopener"><?= $this->e(Blog\Author::linkLabel($link)) ?></a></li>
        <?php endforeach ?>
      </ul>
    <?php endif ?>
    <p class="meta feed-link"><a href="<?= $this->e($feed) ?>"><?= t('author.feed') ?></a></p>
    <?php if ($c->user() !== null && $c->user()['id'] === $author->id): ?>
      <p class="meta"><a href="/admin/profile"><?= t('profile.edit') ?></a></p>
    <?php endif ?>
  </div>
</section>

<h2 class="section-title"><?= t('author.posts', n: $page->total) ?></h2>
<?php foreach ($page->items as $post): ?>
  <?= $this->partial('post-card', ['post' => $post, 'hideAuthor' => true]) ?>
<?php endforeach ?>
<?php if (!$page->items): ?>
  <p class="empty"><?= t('author.no_posts') ?></p>
<?php endif ?>

<?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
