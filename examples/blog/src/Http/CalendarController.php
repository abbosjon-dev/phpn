<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\ActivityLog;
use Blog\Post;
use Blog\Posts;
use Blog\Settings;
use Blog\SiteTime;
use Blog\View;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/**
 * /admin/calendar: the scheduled and the published posts of a month or a week, by day in the site's time zone.
 * Scheduled posts are moved to another day by drag and drop (admin.js posts to /admin/calendar/reschedule with the
 * X-CSRF-Token header and gets JSON back) or, without a mouse or without JavaScript, with the small form of each post
 * (a date and a time; the session's CSRF token). Moving keeps the post's time of day unless another one is given.
 */
final class CalendarController
{
    public const VIEWS = ['month', 'week'];

    public function __construct(private Posts $posts, private View $view, private Settings $settings, private ActivityLog $activity)
    {
    }

    /** GET /admin/calendar?view=month|week&date=Y-m-d */
    public function show(Context $c): Response
    {
        $time = SiteTime::fromSettings($this->settings);
        $view = in_array($c->input('view'), self::VIEWS, true) ? (string)$c->input('view') : 'month';
        $today = substr($time->now(), 0, 10);
        $date = self::date($c->input('date')) ?? $today;
        $anchor = new \DateTimeImmutable("$date 12:00:00", new \DateTimeZone('UTC')); // calendar arithmetic only
        if ($view === 'month') {
            $first = $anchor->modify('first day of this month');
            $start = $first->modify('-' . ((int)$first->format('N') - 1) . ' days');
            $last = $anchor->modify('last day of this month');
            $end = $last->modify('+' . (7 - (int)$last->format('N')) . ' days');
            $prev = $first->modify('-1 month')->format('Y-m-d');
            $next = $first->modify('+1 month')->format('Y-m-d');
        } else {
            $start = $anchor->modify('-' . ((int)$anchor->format('N') - 1) . ' days');
            $end = $start->modify('+6 days');
            $prev = $start->modify('-7 days')->format('Y-m-d');
            $next = $start->modify('+7 days')->format('Y-m-d');
        }
        $days = [];
        $lastDay = $end->format('Y-m-d');
        for ($d = $start; $d->format('Y-m-d') <= $lastDay; $d = $d->modify('+1 day')) {
            $days[$d->format('Y-m-d')] = [];
        }
        $from = $time->dayRange($start->format('Y-m-d'))[0];
        $to = $time->dayRange($end->format('Y-m-d'))[1];
        foreach ($this->posts->calendar($from, $to) as $post) {
            $local = $time->toLocal($post->scheduled() ? (string)$post->publishAt : (string)$post->publishedAt);
            $days[substr($local, 0, 10)][] = ['post' => $post, 'time' => substr($local, 11, 5)];
        }
        return $this->view->page($c, 'admin/calendar', [
            'title' => t('calendar.title'),
            'view' => $view,
            'date' => $date,
            'month' => (int)$anchor->format('n'),
            'year' => (int)$anchor->format('Y'),
            'days' => $days,
            'today' => $today,
            'prev' => $prev,
            'next' => $next,
            'time' => $time,
            'upcoming' => count($this->posts->upcoming(1000)),
        ]);
    }

    /**
     * POST /admin/calendar/reschedule: post (id), date (Y-m-d) and optionally time (H:i), both in the site's time
     * zone. JSON (Accept: application/json) answers {post, publish_at, date, time} or {error} with 422; the form is
     * redirected back to the calendar with a message.
     */
    public function reschedule(Context $c): Response
    {
        $json = str_contains((string)$c->request->header('accept', ''), 'application/json');
        $id = (string)$c->input('post', '');
        $post = (ctype_digit($id) ? $this->posts->find((int)$id) : null) ?? throw new HttpError(t('error.not_found'), 404);
        $time = SiteTime::fromSettings($this->settings);
        $back = '/admin/calendar?' . http_build_query(['view' => in_array($c->input('view'), self::VIEWS, true) ? $c->input('view') : 'month',
            'date' => self::date($c->input('back')) ?? self::date($c->input('date')) ?? substr($time->now(), 0, 10)]);
        $fail = function (string $message) use ($c, $json, $back): Response {
            if ($json) {
                return Response::json(['error' => $message], 422);
            }
            $c->session()?->flash($message);
            return Response::redirect($back, 303);
        };
        if (!$post->scheduled()) {
            return $fail(t('calendar.not_scheduled'));
        }
        $date = self::date($c->input('date'));
        $clock = (string)$c->input('time', '');
        $oldLocal = $time->toLocal((string)$post->publishAt);
        if ($clock === '') {
            $clock = substr($oldLocal, 11, 5); // the same time of day on the new day
        }
        $utc = $date !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $clock) ? $time->localToUtc($date, $clock) : null;
        if ($utc === null) {
            return $fail(t('calendar.bad_date'));
        }
        if ($utc <= \Blog\Database::now()) {
            return $fail(t('validation.publish_at_future'));
        }
        if ($utc === $post->publishAt) {
            return $json ? Response::json(self::answer($post, $time)) : Response::redirect($back, 303);
        }
        try {
            $moved = $this->posts->update($post, ['status' => Posts::SCHEDULED, 'publish_at' => $utc]);
        } catch (HttpError $e) {
            return $fail(implode(' ', $e->errors()) ?: $e->getMessage());
        }
        $this->activity->record($c, 'post.rescheduled', 'post', $post->id, $post->title,
            ['from' => Post::iso((string)$post->publishAt), 'to' => Post::iso((string)$moved->publishAt), 'calendar' => true]);
        $message = t('calendar.moved', title: $post->title, time: substr($time->toLocal((string)$moved->publishAt), 0, 16) . ' ' . $time->abbreviation((string)$moved->publishAt));
        if ($json) {
            return Response::json(self::answer($moved, $time) + ['message' => $message]);
        }
        $c->session()?->flash($message);
        return Response::redirect($back, 303);
    }

    /** @return array{post: int, publish_at: string, date: string, time: string} */
    private static function answer(Post $post, SiteTime $time): array
    {
        $local = $time->toLocal((string)$post->publishAt);
        return ['post' => $post->id, 'publish_at' => Post::iso((string)$post->publishAt), 'date' => substr($local, 0, 10), 'time' => substr($local, 11, 5)];
    }

    /** a valid "Y-m-d", or null */
    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
            && (int)$m[1] >= 2000 && (int)$m[1] <= 9999 ? $value : null;
    }
}
