<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\ActivityLog;
use Blog\Settings;
use Blog\SiteTime;
use Blog\Users;
use Blog\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/**
 * What only admins manage (App refuses editors with 403): the site's settings (time zone, how long the activity log
 * is kept), the users and their roles, and the activity log itself with its CSV export.
 */
final class ManageController
{
    /** the longest retention the settings accept (ten years) */
    public const RETENTION_MAX = 3650;

    public function __construct(private Users $users, private Settings $settings, private View $view, private ActivityLog $activity)
    {
    }

    private function time(): SiteTime
    {
        return SiteTime::fromSettings($this->settings);
    }

    /** GET /admin/activity?action=&user=&from=&to=&q=&page=: the log, newest first, 50 a page */
    public function activity(Context $c): Response
    {
        $filters = ActivityLog::filters($c->input(...));
        $time = $this->time();
        return $this->view->page($c, 'admin/activity', [
            'title' => t('activity.title'),
            'filters' => $filters,
            'page' => $this->activity->page($filters, $time, $c->page()),
            'users' => $this->activity->users(),
            'time' => $time,
            'retention' => ActivityLog::retention($this->settings),
            'csv' => '/admin/activity.csv' . (($q = http_build_query(array_filter($filters, static fn (string $v): bool => $v !== ''))) !== '' ? "?$q" : ''),
        ]);
    }

    /** GET /admin/activity.csv?...: the entries of the same filters as a CSV download (the export is logged too) */
    public function activityCsv(Context $c): Response
    {
        $filters = ActivityLog::filters($c->input(...));
        $csv = $this->activity->csv($filters, $this->time());
        $name = 'activity-' . gmdate('Ymd-His') . '.csv';
        $this->activity->record($c, 'activity.exported', null, null, $name, ['rows' => max(0, substr_count($csv, "\n") - 1)] + array_filter($filters, static fn (string $v): bool => $v !== ''));
        return new Response("\u{FEFF}" . $csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name\"",
            'Cache-Control' => 'private, no-store']);
    }

    /** GET /admin/settings: the site's time zone and the activity log's retention */
    public function settings(Context $c, array $old = [], array $errors = [], int $status = 200): Response
    {
        return $this->view->page($c, 'admin/settings', [
            'title' => t('settings.title'),
            'values' => $old + ['timezone' => $this->time()->name, 'retention' => (string)ActivityLog::retention($this->settings)],
            'errors' => $errors,
            'zones' => SiteTime::identifiers(),
            'time' => $this->time(),
        ], $status);
    }

    /** POST /admin/settings: timezone (an identifier), retention (days, 0: keep everything); changes are logged */
    public function saveSettings(Context $c): Response
    {
        $input = ['timezone' => trim((string)$c->input('timezone', '')), 'retention' => trim((string)$c->input('retention', ''))];
        $errors = [];
        if (!SiteTime::valid($input['timezone'])) {
            $errors['timezone'] = t('settings.bad_timezone');
        }
        if (!ctype_digit($input['retention']) || (int)$input['retention'] > self::RETENTION_MAX) {
            $errors['retention'] = t('settings.bad_retention', max: self::RETENTION_MAX);
        }
        if ($errors) {
            return $this->settings($c, $input, $errors, 422);
        }
        $before = ['timezone' => $this->time()->name, 'retention' => (string)ActivityLog::retention($this->settings)];
        $after = ['timezone' => $input['timezone'], 'retention' => (string)(int)$input['retention']];
        $diff = [];
        foreach ($after as $k => $v) {
            if ($before[$k] !== $v) {
                $diff[$k] = ['from' => $before[$k], 'to' => $v];
            }
        }
        if ($diff) {
            $this->settings->set([SiteTime::SETTING => $after['timezone'], ActivityLog::RETENTION_SETTING => $after['retention']]);
            $this->activity->record($c, 'settings.updated', 'settings', null, implode(', ', array_keys($diff)), $diff);
        }
        $c->session()?->flash(t('settings.saved'));
        return Response::redirect('/admin/settings', 303);
    }

    /** POST /admin/settings/prune: removes the entries older than the retention now (`blog activity:prune` does it from cron) */
    public function prune(Context $c): Response
    {
        $days = ActivityLog::retention($this->settings);
        $n = $this->activity->prune($days);
        $this->activity->record($c, 'activity.pruned', null, null, t('activity.pruned_summary', n: $n, days: $days), ['removed' => $n, 'days' => $days]);
        $c->session()?->flash($days > 0 ? t('settings.pruned', n: $n) : t('settings.prune_off'));
        return Response::redirect('/admin/settings', 303);
    }

    /** GET /admin/users: every account with its role */
    public function users(Context $c): Response
    {
        return $this->view->page($c, 'admin/users', [
            'title' => t('users.title'),
            'users' => $this->users->all(),
            'me' => (int)($c->user()['id'] ?? 0),
        ]);
    }

    /** POST /admin/users/{id}/role (role: admin or editor): the last admin cannot lose the role */
    public function saveRole(Context $c): Response
    {
        $id = $c->param('id');
        $user = (ctype_digit($id) ? $this->users->find((int)$id) : null) ?? throw new HttpError(t('error.not_found'), 404);
        $role = $c->input('role');
        if (!is_string($role) || !in_array($role, Users::ROLES, true)) {
            throw new HttpError(t('users.bad_role'), 422);
        }
        try {
            $old = $this->users->setRole($user['id'], $role);
        } catch (\DomainException) {
            $c->session()?->flash(t('users.last_admin'));
            return Response::redirect('/admin/users', 303);
        }
        if ($old !== null) {
            $this->activity->record($c, 'user.role_changed', 'user', $user['id'], $user['email'], ['from' => $old, 'to' => $role]);
            $c->session()?->flash(t('users.role_saved', name: $user['name'], role: t("users.role_$role")));
        }
        return Response::redirect('/admin/users', 303);
    }
}
