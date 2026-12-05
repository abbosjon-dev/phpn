# Background jobs (queue)

Work that should not hold up a request (sending mail or push notifications, building a report, calling a slow API)
goes into a job. A job is queued by the server and run later by a worker: `phpn queue:work`, or the server process
itself. (The app-side queue for requests made offline is a different thing: [Offline queue](../network/queue.md).)

```php
<?php
// app/Jobs/SendReport.php

namespace App\Jobs;

use Phpn\Job;

final class SendReport extends Job
{
    public int $tries = 3;                  // attempts before it counts as failed (default 1)
    public int|array $backoff = [10, 60];   // seconds before retry 1, 2, ... (the last value repeats)

    public function __construct(public int $userId, public string $format = 'pdf')
    {
    }

    public function handle(): void
    {
        $user = User::findOrFail($this->userId);
        // ... build and send the report
    }

    public function failed(\Throwable $e): void   // optional: after the last attempt failed
    {
        error_log("report for {$this->userId} failed: {$e->getMessage()}");
    }
}
```

```php
// server.php
use Phpn\Queue;

Queue::use('database');                       // jobs + failed_jobs tables in db(), created on first use

// a controller
dispatch(new SendReport($user->id));                          // or Queue::push(new SendReport(...))
dispatch((new SendReport($user->id, 'csv'))->delay(60));      // not before a minute from now
dispatch((new SendReport($user->id))->onQueue('reports'));    // a named queue
Queue::later(3600, new SendReport($user->id));
dispatch_sync(new SendReport($user->id));                     // run now, in this process
```

```bash
phpn queue:work                          # run jobs as they become due (Ctrl+C to stop)
phpn queue:work --queue=high,default     # queues in priority order
phpn queue:work --once                   # one job, then exit
phpn queue:work --stop-when-empty        # until nothing is due (a cron-driven worker)
phpn queue:failed                        # failed jobs: id, time, queue, class, error
phpn queue:retry 5                       # put failed job 5 back on its queue (or: all)
phpn queue:forget all                    # delete failed jobs
phpn queue:clear --queue=reports         # drop the waiting jobs of a queue
```

## How jobs are stored

phpn compiles PHP ahead of time and has no `serialize()` of closures or objects, so a job is stored as its **class
name and the JSON of its constructor arguments**: `{"job": "App\\Jobs\\SendReport", "args": {"userId": 7, "format": "csv"}}`.
When the program is compiled, every class under `app/` (and in the entry file) that extends `Phpn\Job` is registered
with a factory that calls its constructor by parameter name, and a serializer that reads the **public properties of
the same names** — so declare the payload as constructor-promoted public properties.

- Pass ids, strings, numbers, booleans and arrays — not models, closures or resources. Reload models in `handle()`.
- The worker is the same project compiled again: a job class must exist in the code the worker runs.
  A payload whose class is unknown (renamed, deleted) fails at once and shows up in `phpn queue:failed`.
- Classes outside `app/`: `Queue::register(MyJob::class, fn (array $a) => new MyJob($a['id']), fn (MyJob $j) => ['id' => $j->id])`.
- A closure cannot be queued. [`Schedule::call()`](scheduler.md) runs closures in the scheduler process.

## Drivers

| Driver | Meaning |
|---|---|
| `sync` | runs the job at once, in the same process (the default; always used under `phpn test`). A failure calls `failed()` and is rethrown; delays are ignored |
| `database` | `jobs` and `failed_jobs` tables (SQLite, PostgreSQL, MySQL), created on first use; `Queue::use('database', db: $db, table: 'jobs', failedTable: 'failed_jobs', retryAfter: 90)` |
| your own | implement `Phpn\Queue\Driver` (push, pop, delete, release, fail, size, failed, retry, forget, clear) and `Queue::extend('redis', new RedisQueue(...), default: true)` |

`PHPN_QUEUE=database` selects the default connection without code. Under `phpn test` (`PHPN_TEST=1`) every job runs
synchronously whatever `Queue::use()` says; to test a stored queue, set `Queue::$testing = false` first.

The database driver reserves a job with a compare-and-swap `UPDATE … WHERE id = ? AND reserved_at IS NULL`
(the same statement on all three databases): of several workers exactly one gets each job, without table locks.
A job reserved for longer than `retryAfter` seconds (its worker died) is handed out again — keep `retryAfter` longer
than your slowest job, or such a job may run twice.

## Retries and failures

A job that throws is retried until it has run `$tries` times, waiting `backoffFor($attempt)` seconds between attempts
(`$backoff`: one number, or one per retry). After the last attempt it moves to `failed_jobs` (with the exception
message) and `failed($e)` is called. `$this->attempts()` is the current attempt (1 = first).

## Testing

```php
Queue::fake();
post('/api/reports', ['user' => 7]);
expect(Queue::pushed(SendReport::class))->toHaveCount(1);
```

`Phpn\Clock::fake($timestamp)` / `Clock::travel($seconds)` move the time the queue (and the scheduler) see, so delays
and backoff can be tested without waiting; `Queue::work('default', stopWhenEmpty: true)` runs what is due.

## Running workers

- **In the server process** (small apps, development): `Schedule::attach($server, queue: true)` works the database
  queue between requests (up to 10 jobs a second) and runs the [scheduler](scheduler.md). Long jobs delay requests.
- **Separately**: `phpn queue:work` under systemd (`Restart=always`) or as a second Docker container. The command
  compiles the project (cached until a file changes) and loads `server.php` without listening, so `Queue::use()` and
  the database configured there apply. `--entry file.php` loads another file instead.
- No signal handling: stopping a worker in the middle of a job leaves the job reserved until `retryAfter` passes.
- There is no per-job timeout.
