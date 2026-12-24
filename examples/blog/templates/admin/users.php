<?php
/**
 * /admin/users: every account and its role (admin: everything; editor: posts, the calendar and comments).
 *
 * @var Blog\View $this
 * @var Blog\Http\Context $c
 * @var list<array{id: int, email: string, name: string, role: string, created_at: string, two_factor: bool}> $users
 * @var int $me the signed-in user
 */
?>
<div class="admin-head">
  <h1><?= t('users.title') ?> <small><?= count($users) ?></small></h1>
  <span class="head-actions">
    <a class="button" href="/admin/settings"><?= t('settings.title') ?></a>
    <a class="button" href="/admin/activity"><?= t('activity.title') ?></a>
  </span>
</div>
<p class="hint"><?= t('users.hint') ?></p>
<table class="posts-table users-table">
  <thead><tr><th scope="col"><?= t('users.col_name') ?></th><th scope="col"><?= t('users.col_role') ?></th><th scope="col"><?= t('users.col_2fa') ?></th><th scope="col"><?= t('users.col_since') ?></th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): ?>
    <tr>
      <td><strong><?= $this->e($u['name']) ?></strong><?= $u['id'] === $me ? ' <small class="muted">(' . t('users.you') . ')</small>' : '' ?><br><small class="muted"><?= $this->e($u['email']) ?></small></td>
      <td>
        <form class="inline role-form" method="post" action="/admin/users/<?= $u['id'] ?>/role">
          <?= $this->csrfField($c) ?>
          <label class="sr-only" for="role-<?= $u['id'] ?>"><?= $this->e(t('users.role_of', name: $u['name'])) ?></label>
          <select id="role-<?= $u['id'] ?>" name="role">
            <?php foreach (Blog\Users::ROLES as $role): ?>
              <option value="<?= $role ?>"<?= $u['role'] === $role ? ' selected' : '' ?>><?= t("users.role_$role") ?></option>
            <?php endforeach ?>
          </select>
          <button><?= t('users.save_role') ?></button>
        </form>
      </td>
      <td><?= $u['two_factor'] ? '<span class="badge live">' . t('users.2fa_on') . '</span>' : '<span class="badge draft">' . t('users.2fa_off') . '</span>' ?></td>
      <td><?= $this->e($this->date($u['created_at'])) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<p class="hint"><?= t('users.cli_hint') ?></p>
