<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var Blog\Page $page
 * @var string $q
 * @var list<string> $words the query's words: marked in the titles and snippets
 */
use Blog\Search;
?>
<h1 class="page-title"><?= t('search.heading') ?></h1>
<form class="search" action="<?= $this->e($c->url('/search')) ?>" method="get" role="search">
  <input type="search" name="q" value="<?= $this->e($q) ?>" placeholder="<?= $this->e(t('search.placeholder')) ?>" aria-label="<?= $this->e(t('nav.search')) ?>" autofocus>
  <button><?= t('search.button') ?></button>
</form>

<p class="meta search-language"><?= $this->e(t('search.language', language: t('language.' . $c->contentLocale))) ?></p>

<?php if ($q === ''): ?>
  <p class="hint"><?= $this->e(t('search.hint')) ?></p>
<?php elseif (!$page->items): ?>
  <p class="empty"><?= $this->e(t('search.none', q: $q)) ?></p>
<?php else: ?>
  <p class="result-count"><?= $this->e(t('search.results', n: $page->total, q: $q)) ?></p>
  <?php foreach ($page->items as $post): ?>
    <article class="card result">
      <h2><a href="<?= $this->e($post->path()) ?>"><?= Search::highlight($post->title, $words) /* escaped */ ?></a></h2>
      <p class="meta">
        <time datetime="<?= Blog\Post::iso($post->date()) ?>"><?= $this->date($post->date()) ?></time>
        · <?= t('post.minutes', n: $post->minutes()) ?>
        · <?= t('post.comments', n: $post->commentCount) ?>
      </p>
      <p class="snippet"><?= Search::snippet($post->text(), $words) /* escaped */ ?></p>
      <p class="tags">
        <?php foreach ($post->tags as $tag): ?>
          <a class="tag" href="<?= $this->e($c->url('/tags/' . rawurlencode($tag['slug']))) ?>">#<?= Search::highlight($tag['name'], $words) ?></a>
        <?php endforeach ?>
      </p>
    </article>
  <?php endforeach ?>
  <?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
<?php endif ?>
