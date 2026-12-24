<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Post $post
 * @var string $body the post's HTML, uploaded images with srcset
 * @var list<array{id: int, author: string, body: string, created_at: string}> $comments
 * @var array{author: string, email: string, body: string} $old
 * @var array<string, string> $errors
 * @var bool $held a comment was just sent and waits for moderation
 * @var bool $mail e-mail is on (MAIL_DRIVER): commenters may ask to be told when their comment is approved
 * @var bool $preview shown at /admin/posts/{id}/preview
 * @var list<array{id: int, name: string, alt: string, width: int, height: int, src: string, srcset: string, full: string}> $gallery
 * @var array<string, string> $alternates language => path of the post's versions (published posts with translations)
 */
$cover = $post->coverImage(1200);
$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
?>
<?php if (!$post->published || $preview): ?>
  <div class="preview-banner" role="note">
    <strong><?= t('preview.heading') ?></strong>
    <?= $this->e($post->scheduled() ? t('preview.scheduled', time: substr((string)$post->publishAt, 0, 16) . ' UTC') : ($post->published ? t('preview.published') : t('preview.draft'))) ?>
    <a href="/admin/posts/<?= $post->id ?>/edit"><?= t('preview.edit') ?></a>
  </div>
<?php endif ?>
<article class="post" lang="<?= $post->locale ?>">
  <header>
    <p class="back"><a href="<?= $this->e($c->url('/')) ?>">← <?= t('post.back') ?></a></p>
    <?php if (count($alternates) > 1): ?>
      <nav class="post-languages" aria-label="<?= $this->e(t('post.languages')) ?>">
        <span class="label"><?= t('post.read_in') ?></span>
        <?php foreach ($alternates as $l => $href): ?>
          <?php if ($l === $post->locale): ?>
            <span class="current" aria-current="true" lang="<?= $l ?>"><?= $this->e(t("language.$l")) ?></span>
          <?php else: ?>
            <a href="<?= $this->e($href) ?>" hreflang="<?= $l ?>" lang="<?= $l ?>" rel="alternate"><?= $this->e(t("language.$l")) ?></a>
          <?php endif ?>
        <?php endforeach ?>
      </nav>
    <?php endif ?>
    <h1><?= $this->e($post->title) ?><?php if ($post->scheduled()): ?> <span class="badge scheduled"><?= t('status.scheduled') ?></span><?php elseif (!$post->published): ?> <span class="badge draft"><?= t('post.draft') ?></span><?php endif ?></h1>
    <p class="meta">
      <time datetime="<?= Blog\Post::iso($post->date()) ?>"><?= $this->date($post->date()) ?></time>
      <?php if ($post->author !== null): ?> · <?= t('post.by_html', name: $post->authorSlug !== null
          ? '<a rel="author" href="/authors/' . $this->e($post->authorSlug) . '">' . $this->e($post->author) . '</a>' : $this->e($post->author)) ?><?php endif ?>
      · <?= t('post.minutes', n: $post->minutes()) ?>
      <?php if ($c->user() !== null): ?> · <a href="/admin/posts/<?= $post->id ?>/edit"><?= t('admin.edit') ?></a><?php endif ?>
    </p>
  </header>
  <?php if ($cover !== null): ?>
    <figure class="cover">
      <img src="<?= $this->e($cover['url']) ?>" srcset="<?= $this->e($post->coverSrcset()) ?>" sizes="(max-width: 760px) calc(100vw - 40px), 720px"
        width="<?= $post->coverWidth ?>" height="<?= $post->coverHeight ?>" alt="" fetchpriority="high">
    </figure>
  <?php endif ?>
  <div class="prose">
    <?= $body /* Markdown output is escaped by the renderer */ ?>
  </div>
  <?php if ($gallery): ?>
    <section class="gallery" id="gallery" aria-labelledby="gallery-heading" data-close="<?= $this->e(t('gallery.close')) ?>"
      data-prev="<?= $this->e(t('gallery.previous')) ?>" data-next="<?= $this->e(t('gallery.next')) ?>" data-counter="<?= $this->e(t('gallery.counter')) ?>">
      <h2 id="gallery-heading"><?= t('gallery.heading') ?> <small><?= count($gallery) ?></small></h2>
      <ul class="gallery-grid">
        <?php foreach ($gallery as $i => $img): ?>
          <li>
            <a href="<?= $this->e($img['full']) ?>" data-lightbox data-index="<?= $i ?>" aria-label="<?= $this->e(t('gallery.open', n: $i + 1, total: count($gallery))) ?>">
              <img src="<?= $this->e($img['src']) ?>" srcset="<?= $this->e($img['srcset']) ?>" sizes="(max-width: 560px) 50vw, 240px"
                width="<?= $img['width'] ?>" height="<?= $img['height'] ?>" alt="<?= $this->e($img['alt']) ?>" loading="lazy" decoding="async">
            </a>
          </li>
        <?php endforeach ?>
      </ul>
    </section>
  <?php endif ?>
  <p class="tags">
    <?php foreach ($post->tags as $tag): ?>
      <a class="tag" href="<?= $this->e($c->url('/tags/' . rawurlencode($tag['slug']))) ?>">#<?= $this->e($tag['name']) ?></a>
    <?php endforeach ?>
  </p>
</article>

<?php if ($post->published): ?>
<section class="comments" id="comments">
  <h2><?= t('comment.heading') ?> <small><?= count($comments) ?></small></h2>
  <?php foreach ($comments as $comment): ?>
    <div class="comment" id="comment-<?= $comment['id'] ?>">
      <p class="who"><strong><?= $this->e($comment['author']) ?></strong> <time><?= $this->date($comment['created_at']) ?></time></p>
      <div class="prose small"><?= Blog\Comments::render($comment['body']) /* escaped, URLs linked */ ?></div>
    </div>
  <?php endforeach ?>
  <?php if (!$comments): ?>
    <p class="empty"><?= t('comment.none') ?></p>
  <?php endif ?>

  <form class="comment-form" method="post" action="<?= $this->e($post->path()) ?>/comments#comment-form" id="comment-form" novalidate>
    <h3><?= t('comment.add') ?></h3>
    <?php if ($held): ?>
      <p class="flash" role="status"><?= t('comment.held') ?></p>
    <?php endif ?>
    <?php if ($errors): ?>
      <p class="alert" role="alert"><?= t('comment.errors') ?></p>
    <?php endif ?>
    <div class="row">
      <label><?= t('comment.author') ?>
        <input name="author" maxlength="80" value="<?= $this->e($old['author']) ?>"<?= $invalid('author') ?>>
        <?php if (isset($errors['author'])): ?><span class="error" id="err-author"><?= $this->e($errors['author']) ?></span><?php endif ?>
      </label>
      <label><?= t('comment.email') ?>
        <input name="email" type="email" maxlength="190" value="<?= $this->e($old['email']) ?>"<?= $invalid('email') ?>>
        <?php if (isset($errors['email'])): ?><span class="error" id="err-email"><?= $this->e($errors['email']) ?></span><?php endif ?>
      </label>
    </div>
    <label><?= t('comment.body') ?>
      <textarea name="body" rows="4" maxlength="2000"<?= $invalid('body') ?>><?= $this->e($old['body']) ?></textarea>
      <?php if (isset($errors['body'])): ?><span class="error" id="err-body"><?= $this->e($errors['body']) ?></span><?php endif ?>
    </label>
    <?php if ($mail): ?>
      <label class="check"><input type="checkbox" name="notify" value="1"<?= ($old['notify'] ?? '') === '1' ? ' checked' : '' ?>> <?= t('comment.notify') ?></label>
    <?php endif ?>
    <input type="hidden" name="_token" value="<?= $this->e($c->formToken()) ?>">
    <label class="hp" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
    <p class="hint"><?= $this->e(t('comment.hint')) ?></p>
    <button><?= t('comment.submit') ?></button>
  </form>
</section>
<?php endif ?>
