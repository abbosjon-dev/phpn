<?php
/**
 * /admin/stats: posts per status, comments by moderation status, the most read posts, the scheduled posts and the
 * comments a day of the last 30 days (an SVG chart made on the server, with the numbers as a table for screen
 * readers and copying).
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var array{draft: int, scheduled: int, published: int} $posts
 * @var array{pending: int, approved: int, spam: int} $comments
 * @var list<Blog\Post> $top
 * @var list<Blog\Post> $upcoming
 * @var list<array{day: string, count: int}> $days
 */
$total = array_sum(array_column($days, 'count'));
$label = t('stats.chart_label', n: $total);
?>
<div class="admin-head">
  <h1><?= t('stats.title') ?></h1>
  <a href="/admin"><?= t('admin.cancel') ?></a>
</div>

<section class="stat-tiles" aria-label="<?= $this->e(t('stats.overview')) ?>">
  <div class="tile"><span class="tile-value"><?= $posts['published'] ?></span><span class="tile-label"><?= t('stats.published') ?></span></div>
  <div class="tile"><span class="tile-value"><?= $posts['scheduled'] ?></span><span class="tile-label"><?= t('stats.scheduled') ?></span></div>
  <div class="tile"><span class="tile-value"><?= $posts['draft'] ?></span><span class="tile-label"><?= t('stats.drafts') ?></span></div>
  <a class="tile<?= $comments['pending'] > 0 ? ' attention' : '' ?>" href="/admin/comments"><span class="tile-value"><?= $comments['pending'] ?></span><span class="tile-label"><?= t('stats.pending') ?></span></a>
  <div class="tile"><span class="tile-value"><?= $comments['approved'] ?></span><span class="tile-label"><?= t('stats.approved') ?></span></div>
</section>

<section class="panel chart-panel" id="comments-per-day">
  <h2><?= t('stats.chart_heading') ?> <small class="muted"><?= $this->e(t('stats.chart_total', n: $total)) ?></small></h2>
  <div class="chart-wrap">
    <?= Blog\Stats::chart($days, $label, fn (string $day, int $n): string => $this->date($day) . ': ' . t('stats.comments_n', n: $n)) ?>
  </div>
  <details class="chart-data">
    <summary><?= t('stats.as_table') ?></summary>
    <table>
      <thead><tr><th><?= t('admin.col_date') ?></th><th class="num"><?= t('admin.col_comments') ?></th></tr></thead>
      <tbody>
      <?php foreach (array_reverse($days) as $d): ?>
        <tr><td><?= $this->date($d['day']) ?></td><td class="num"><?= $d['count'] ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table>
  </details>
</section>

<div class="stats-grid">
  <section class="panel" id="top-posts">
    <h2><?= t('stats.top_heading') ?></h2>
    <?php if ($top): $most = max(1, $top[0]->views); ?>
      <ol class="top-posts">
        <?php foreach ($top as $post): ?>
          <li>
            <a href="/posts/<?= $this->e($post->slug) ?>"><?= $this->e($post->title) ?></a>
            <span class="views"><?= $this->e(t('stats.views', n: $post->views)) ?></span>
            <svg class="meter" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true"><rect class="track" width="100" height="6" rx="3"/><rect class="fill" width="<?= max(2, (int)round(100 * $post->views / $most)) ?>" height="6" rx="3"/></svg>
          </li>
        <?php endforeach ?>
      </ol>
    <?php else: ?>
      <p class="empty"><?= t('stats.no_views') ?></p>
    <?php endif ?>
    <p class="hint"><?= t('stats.views_hint') ?></p>
  </section>

  <section class="panel" id="scheduled">
    <h2><?= t('stats.upcoming_heading') ?></h2>
    <?php if ($upcoming): ?>
      <ul class="upcoming">
        <?php foreach ($upcoming as $post): ?>
          <li><a href="/admin/posts/<?= $post->id ?>/edit"><?= $this->e($post->title) ?></a>
            <time datetime="<?= Blog\Post::iso((string)$post->publishAt) ?>"><?= $this->date($post->publishAt) ?>, <?= $this->e(substr((string)$post->publishAt, 11, 5)) ?> UTC</time></li>
        <?php endforeach ?>
      </ul>
    <?php else: ?>
      <p class="empty"><?= t('stats.no_upcoming') ?></p>
    <?php endif ?>
  </section>
</div>
