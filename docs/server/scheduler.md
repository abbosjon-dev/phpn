# Task scheduler

Recurring work (cleanups, digests, reminders) is declared in code; one system cron entry, `phpn schedule:work`, or the
server process itself runs what is due each minute.

```php
// server.php (or routes/console.php)
use App\Jobs\Cleanup;
use App\Jobs\SendDigest;
use Phpn\Schedule;

Schedule::job(new Cleanup())->daily()->at('03:00');                   // dispatched to the queue when due
Schedule::job(new SendDigest())->weeklyOn(1, '8:30')->name('digest'); // Mondays 08:30
Schedule::call(fn () => db()->sql('DELETE FROM sessions WHERE expires < ?', [time()]))
    ->everyFifteenMinutes()->name('prune sessions')->withoutOverlapping();
Schedule::call(fn () => backup())->cron('*/5 * * * *')->when(fn () => getenv('BACKUPS') === '1');
```

```bash
phpn schedule:run     # run the tasks due now, once (for the system cron)
phpn schedule:work    # stay in the foreground and run them every minute
phpn schedule:list    # expression, name and next run of every task
```

System cron (every minute):

```
* * * * * cd /srv/myapp && phpn schedule:run >> /var/log/myapp-schedule.log 2>&1
```

Or in the HTTP server process (opt-in; in multi-process mode only worker 1 runs it):

```php
Schedule::attach($server);                // the scheduler
Schedule::attach($server, queue: true);   // the scheduler and the database queue (docs: queue-jobs.md)
```

`phpn schedule:*` compiles the project (cached until a file changes) and loads `server.php` without listening
(plus `routes/console.php` if it exists; `--entry file.php` for another file), so define tasks at the top level of
those files.

## Frequencies

| Method | Cron |
|---|---|
| `everyMinute()`, `everyTwoMinutes()`, `everyFiveMinutes()`, `everyTenMinutes()`, `everyFifteenMinutes()`, `everyThirtyMinutes()` | `* * * * *`, `*/2 …`, `*/5 …`, `*/10 …`, `*/15 …`, `0,30 …` |
| `hourly()`, `hourlyAt(17)`, `everyTwoHours()`, `everySixHours()` | `0 * * * *`, `17 * * * *`, `0 */2 * * *`, `0 */6 * * *` |
| `daily()`, `dailyAt('13:00')`, `twiceDaily(1, 13)` | `0 0 * * *`, `0 13 * * *`, `0 1,13 * * *` |
| `weekly()`, `weeklyOn(1, '8:00')`, `monthly()`, `monthlyOn(4, '15:00')`, `quarterly()`, `yearly()` | `0 0 * * 0`, `0 8 * * 1`, `0 0 1 * *`, `0 15 4 * *`, `0 0 1 1,4,7,10 *`, `0 0 1 1 *` |
| `at('03:00')` | sets the time of day of the frequency before it: `daily()->at('03:00')` |
| `weekdays()`, `weekends()`, `mondays()` … `sundays()`, `days([1, 3])` | restricts the day of week |
| `cron('*/5 9-17 * * 1-5')` | any five-field expression |

Constraints: `when(fn () => bool)` runs only when it returns true, `skip(fn () => bool)` skips when it returns true.
`withoutOverlapping($minutes = 1440)` does not start a task while its previous run still holds the lock (an atomic
`mkdir` in the temp directory — `Mutex::$dir` — shared by the processes of one machine; the lock expires after
`$minutes` in case a run crashed). `name('…')` is what the log and `schedule:list` show.

A task that throws is reported (`Failed: name — Exception: message`) and the other due tasks still run.

## Cron expressions

`Phpn\Cron` parses standard five-field expressions in local time (`date_default_timezone_set()` / `TZ`):
minute (0-59), hour (0-23), day of month (1-31), month (1-12 or `jan`-`dec`), day of week (0-7 or `sun`-`sat`;
0 and 7 are Sunday). Fields take `*`, numbers, ranges `1-5`, steps `*/15`, `10-30/5`, lists `1,15`, and the macros
`@hourly`, `@daily` / `@midnight`, `@weekly`, `@monthly`, `@yearly` / `@annually`. As in Vixie cron, when both the day
of month and the day of week are restricted, a day matching **either** is due.

```php
Cron::isDue('30 9 * * 1-5', time());     // is this minute due?
Cron::next('0 0 1 * *', time());         // the next matching minute (unix seconds)
Cron::valid('61 * * * *');               // false
```

## Testing

```php
Clock::fake(mktime(2, 59, 0, 3, 7, 2026));
Schedule::tick();                         // runs what is due in this minute (once per minute)
Clock::travel(60);
expect(Schedule::due())->toHaveCount(1);
```

`Schedule::run($time)` runs the tasks due at `$time`, `Schedule::due($time)` lists them, `Schedule::work(3)` loops for
three minutes (a fake clock moves instead of sleeping), `Schedule::clear()` forgets every task.
