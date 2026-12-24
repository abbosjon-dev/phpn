<?php
/**
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var string $view month or week
 * @var string $date the day the view was asked for (Y-m-d)
 * @var int $month
 * @var int $year
 * @var array<string, list<array{post: Blog\Post, time: string}>> $days every day shown (Y-m-d, in the site's zone) => its posts
 * @var string $today
 * @var string $prev
 * @var string $next
 * @var Blog\SiteTime $time
 * @var int $upcoming scheduled posts in all
 */
$link = fn (array $q): string => '/admin/calendar?' . http_build_query($q + ['view' => $view, 'date' => $date]);
$weeks = array_chunk($days, 7, true);
$keys = array_keys($days);
$heading = $view === 'month'
    ? t('month_long.' . $month) . ' ' . $year
    : t('calendar.week_of', from: $this->date($keys[0]), to: $this->date($keys[count($keys) - 1]));
$csrf = $c->csrf();
?>
<div class="admin-head">
  <h1><?= t('calendar.title') ?> <small><?= $this->e($heading) ?></small></h1>
  <span class="head-actions">
    <a class="button" href="/admin"><?= t('admin.title') ?></a>
    <a class="button primary" href="/admin/posts/new">+ <?= t('admin.new_post') ?></a>
  </span>
</div>

<div class="calendar-bar">
  <nav class="calendar-nav" aria-label="<?= $this->e(t('calendar.navigation')) ?>">
    <a class="button" rel="prev" href="<?= $this->e($link(['date' => $prev])) ?>">← <?= t($view === 'month' ? 'calendar.prev_month' : 'calendar.prev_week') ?></a>
    <a class="button" href="<?= $this->e($link(['date' => $today])) ?>"><?= t('calendar.today') ?></a>
    <a class="button" rel="next" href="<?= $this->e($link(['date' => $next])) ?>"><?= t($view === 'month' ? 'calendar.next_month' : 'calendar.next_week') ?> →</a>
  </nav>
  <ul class="tabs calendar-views">
    <?php foreach (Blog\Http\CalendarController::VIEWS as $v): ?>
      <li><a href="<?= $this->e($link(['view' => $v])) ?>"<?= $v === $view ? ' aria-current="page"' : '' ?>><?= t("calendar.view_$v") ?></a></li>
    <?php endforeach ?>
  </ul>
  <p class="muted calendar-zone"><?= $this->e(t('calendar.zone', zone: $time->offsetLabel())) ?> · <?= $this->e(t('calendar.upcoming', n: $upcoming)) ?></p>
</div>

<p class="hint" id="calendar-help"><?= t('calendar.help') ?></p>
<p class="calendar-status" id="calendar-status" role="status" aria-live="polite"></p>

<table class="calendar <?= $view ?>" id="calendar" data-csrf="<?= $this->e($csrf) ?>" data-today="<?= $today ?>" data-failed="<?= $this->e(t('calendar.failed')) ?>"
  data-past="<?= $this->e(t('validation.publish_at_future')) ?>" aria-describedby="calendar-help">
  <caption class="sr-only"><?= $this->e($heading) ?></caption>
  <thead>
    <tr>
      <?php foreach (range(1, 7) as $wd): ?><th scope="col"><?= t("weekday.$wd") ?></th><?php endforeach ?>
    </tr>
  </thead>
  <tbody>
    <?php foreach ($weeks as $week): ?>
      <tr>
        <?php foreach ($week as $day => $items):
            $outside = $view === 'month' && (int)substr($day, 5, 2) !== $month;
            $past = $day < $today; ?>
          <td class="day<?= $outside ? ' outside' : '' ?><?= $day === $today ? ' today' : '' ?><?= $past ? ' past' : '' ?>" data-date="<?= $day ?>">
            <span class="day-number"><?php if ($day === $today): ?><span class="sr-only"><?= t('calendar.today') ?>: </span><?php endif ?><time datetime="<?= $day ?>"><?= $view === 'week' ? $this->e($this->date($day)) : (int)substr($day, 8, 2) ?></time></span>
            <ul class="day-posts">
              <?php foreach ($items as ['post' => $post, 'time' => $hm]): $scheduled = $post->scheduled(); ?>
                <li class="cal-post <?= $scheduled ? 'scheduled' : 'published' ?>"<?php if ($scheduled): ?> draggable="true" data-post="<?= $post->id ?>" data-time="<?= $hm ?>" tabindex="0" aria-describedby="calendar-help"<?php endif ?>>
                  <span class="cal-time"><?= $this->e($hm) ?></span>
                  <a href="/admin/posts/<?= $post->id ?>/edit" title="<?= $this->e($post->title) ?>"><?= $this->e($post->title) ?></a>
                  <span class="sr-only"><?= t($scheduled ? 'status.scheduled' : 'status.published') ?></span>
                  <?php if ($scheduled): ?>
                    <details class="cal-move">
                      <summary><?= t('calendar.reschedule') ?><span class="sr-only">: <?= $this->e($post->title) ?></span></summary>
                      <form method="post" action="/admin/calendar/reschedule">
                        <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
                        <input type="hidden" name="post" value="<?= $post->id ?>">
                        <input type="hidden" name="view" value="<?= $view ?>">
                        <input type="hidden" name="back" value="<?= $date ?>">
                        <label><?= t('calendar.new_date') ?> <input type="date" name="date" value="<?= $day ?>" min="<?= $today ?>" required></label>
                        <label><?= t('calendar.new_time') ?> <input type="time" name="time" value="<?= $hm ?>" step="60" required></label>
                        <button class="primary"><?= t('calendar.move') ?></button>
                      </form>
                    </details>
                  <?php endif ?>
                </li>
              <?php endforeach ?>
            </ul>
          </td>
        <?php endforeach ?>
      </tr>
    <?php endforeach ?>
  </tbody>
</table>

<p class="calendar-legend muted">
  <span class="cal-post scheduled legend"><?= t('status.scheduled') ?></span>
  <span class="cal-post published legend"><?= t('status.published') ?></span>
</p>
