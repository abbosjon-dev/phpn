<?php
/**
 * /admin/activity: who did what, newest first, filtered by action (or a group of actions), user, days and text;
 * the same entries as CSV.
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var array{action: string, user: string, from: string, to: string, q: string} $filters
 * @var Blog\Page $page
 * @var list<array{id: int, name: string, email: string}> $users
 * @var Blog\SiteTime $time
 * @var int $retention days (0: kept)
 * @var string $csv the CSV address of these filters
 */
$filtered = array_filter($filters, static fn (string $v): bool => $v !== '') !== [];
?>
<div class="admin-head">
  <h1><?= t('activity.title') ?> <small><?= $page->total ?></small></h1>
  <span class="head-actions">
    <a class="button" href="<?= $this->e($csv) ?>" download><?= t('activity.csv') ?></a>
    <a class="button" href="/admin/settings"><?= t('settings.title') ?></a>
    <a class="button" href="/admin/users"><?= t('users.title') ?></a>
  </span>
</div>

<form class="panel activity-filters" method="get" action="/admin/activity" role="search" aria-label="<?= $this->e(t('activity.filters')) ?>">
  <label><?= t('activity.filter_action') ?>
    <select name="action">
      <option value=""><?= t('activity.all_actions') ?></option>
      <?php foreach (Blog\ActivityLog::ACTIONS as $group => $actions): ?>
        <optgroup label="<?= $this->e(t("activity.group.$group")) ?>">
          <option value="<?= $group ?>"<?= $filters['action'] === $group ? ' selected' : '' ?>><?= $this->e(t('activity.all_of', group: t("activity.group.$group"))) ?></option>
          <?php foreach ($actions as $a): ?>
            <option value="<?= $a ?>"<?= $filters['action'] === $a ? ' selected' : '' ?>><?= $this->e(t("activity.action.$a")) ?></option>
          <?php endforeach ?>
        </optgroup>
      <?php endforeach ?>
    </select>
  </label>
  <label><?= t('activity.filter_user') ?>
    <select name="user">
      <option value=""><?= t('activity.all_users') ?></option>
      <option value="system"<?= $filters['user'] === 'system' ? ' selected' : '' ?>><?= t('activity.system') ?></option>
      <?php foreach ($users as $u): ?>
        <option value="<?= $u['id'] ?>"<?= $filters['user'] === (string)$u['id'] ? ' selected' : '' ?>><?= $this->e($u['name'] . ' <' . $u['email'] . '>') ?></option>
      <?php endforeach ?>
    </select>
  </label>
  <label><?= t('activity.filter_from') ?> <input type="date" name="from" value="<?= $this->e($filters['from']) ?>"></label>
  <label><?= t('activity.filter_to') ?> <input type="date" name="to" value="<?= $this->e($filters['to']) ?>"></label>
  <label class="grow"><?= t('activity.filter_q') ?> <input type="search" name="q" value="<?= $this->e($filters['q']) ?>" placeholder="<?= $this->e(t('activity.filter_q_hint')) ?>"></label>
  <span class="filter-buttons">
    <button class="primary"><?= t('activity.filter') ?></button>
    <?php if ($filtered): ?><a href="/admin/activity"><?= t('activity.reset') ?></a><?php endif ?>
  </span>
</form>

<p class="muted"><?= $this->e(t('activity.zone', zone: $time->offsetLabel())) ?> ·
  <?= $this->e($retention > 0 ? t('activity.retention', n: $retention) : t('activity.retention_off')) ?></p>

<?php if (!$page->items): ?>
  <p class="empty"><?= t($filtered ? 'activity.none_filtered' : 'activity.none') ?></p>
<?php else: ?>
  <div class="table-wrap">
  <table class="activity-table">
    <thead>
      <tr><th scope="col"><?= t('activity.col_time') ?></th><th scope="col"><?= t('activity.col_user') ?></th><th scope="col"><?= t('activity.col_action') ?></th>
        <th scope="col"><?= t('activity.col_subject') ?></th><th scope="col"><?= t('activity.col_ip') ?></th><th scope="col"><?= t('activity.col_agent') ?></th></tr>
    </thead>
    <tbody>
    <?php foreach ($page->items as $e): $local = $time->toLocal($e['created_at']); $group = explode('.', $e['action'])[0]; ?>
      <tr class="act-<?= $this->e($group) ?><?= $e['action'] === 'login.failed' ? ' warn' : '' ?>">
        <td class="nowrap"><time datetime="<?= Blog\Post::iso($e['created_at']) ?>" title="<?= $this->e($e['created_at']) ?> UTC"><?= $this->e($this->date($local)) ?><br><small class="muted"><?= substr($local, 11, 8) ?></small></time></td>
        <td><?php if ($e['user_id'] !== null): ?><strong><?= $this->e($e['user_name'] ?? $e['actor']) ?></strong><br><small class="muted"><?= $this->e($e['actor']) ?></small>
          <?php else: ?><span class="muted"><?= $this->e($e['actor']) ?></span><?php endif ?></td>
        <td><span class="badge act <?= $this->e(str_replace('.', '-', $e['action'])) ?>"><?= $this->e(t("activity.action.{$e['action']}")) ?></span></td>
        <td>
          <?php if ($e['subject_type'] === 'post' && $e['subject_id'] !== null && $e['action'] !== 'post.deleted'): ?>
            <a href="/admin/posts/<?= $e['subject_id'] ?>/edit"><?= $this->e($e['summary']) ?></a>
          <?php else: ?><?= $this->e($e['summary']) ?><?php endif ?>
          <?php if ($e['details']): ?>
            <br><small class="muted details"><?= $this->e(Blog\ActivityLog::describe($e['details'])) ?></small>
          <?php endif ?>
        </td>
        <td class="nowrap"><code><?= $this->e($e['ip']) ?></code></td>
        <td class="agent" title="<?= $this->e($e['user_agent']) ?>"><?= $this->e(mb_strimwidth($e['user_agent'], 0, 48, '…')) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  </div>
  <?= $this->partial('pager', ['c' => $c, 'page' => $page]) ?>
<?php endif ?>
