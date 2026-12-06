<?php
// phpn background jobs (docs/server/queue-jobs.md) and the task scheduler (docs/server/scheduler.md).
//
//   final class SendReport extends Job
//   {
//       public int $tries = 3;
//       public int|array $backoff = [10, 60];
//       public function __construct(public int $userId) {}     // constructor-promoted public properties = the payload
//       public function handle(): void { ... }
//       public function failed(\Throwable $e): void { ... }   // optional: after the last attempt failed
//   }
//
//   Queue::use('database');                                  // jobs + failed_jobs tables (created on first use)
//   dispatch(new SendReport(7));                             // or Queue::push(...); ->delay(60), ->onQueue('mail')
//   // phpn queue:work [--once] [--queue=mail,default]       phpn queue:failed      phpn queue:retry 3|all
//
//   Schedule::job(new Cleanup())->daily()->at('03:00');
//   Schedule::call(fn () => ...)->everyFiveMinutes()->withoutOverlapping();
//   // phpn schedule:run (from system cron, every minute)   phpn schedule:work (a loop)   Schedule::attach($server)
//
// Jobs are stored as their class name + the JSON of their constructor arguments (read back from the public properties
// of the same names). A closure cannot be queued (there is no serialize() of code); Schedule::call() runs closures
// in the scheduler process itself.

namespace Phpn;

use Phpn\Queue\DatabaseQueue;
use Phpn\Queue\Driver;
use Phpn\Queue\Reserved;
use Phpn\Web\Db;

/** the time the queue and the scheduler see: real time, or a fake clock in tests (Clock::fake(), Clock::travel()) */
final class Clock
{
    public static ?int $fake = null;

    public static function now(): int
    {
        return self::$fake ?? time();
    }

    /** freeze the clock at $timestamp (unix seconds) */
    public static function fake(int $timestamp): void
    {
        self::$fake = $timestamp;
    }

    /** move a fake clock forward (and a real one... not) */
    public static function travel(int $seconds): void
    {
        self::$fake = (self::$fake ?? time()) + $seconds;
    }

    /** back to real time */
    public static function real(): void
    {
        self::$fake = null;
    }

    /** sleep — with a fake clock, the clock just moves forward */
    public static function sleep(int $seconds): void
    {
        if (self::$fake !== null) {
            self::$fake += $seconds;
        } elseif ($seconds > 0) {
            sleep($seconds);
        }
    }
}

/**
 * A queued job. Subclasses implement handle(); the constructor-promoted public properties are what is stored
 * (scalars and arrays: pass ids, not models). Options: $tries, $backoff, $queue (property defaults or at dispatch).
 */
abstract class Job
{
    /** attempts before the job counts as failed */
    public int $tries = 1;
    /** seconds before a retry: one number for every retry, or one per retry ([10, 60, 300]: the last one repeats) */
    public int|array $backoff = 0;
    /** queue name (null: 'default') */
    public ?string $queue = null;
    /** connection (null: the default one, Queue::use()) */
    public ?string $connection = null;
    /** seconds to wait before the first attempt (->delay(60)) */
    public int $delaySeconds = 0;
    /** the current attempt (1 = first), set by the worker */
    public int $attempt = 0;
    /** the stored job's id (database driver) */
    public int|string|null $jobId = null;

    abstract public function handle();

    /** called once, after the last attempt failed */
    public function failed(\Throwable $e): void
    {
    }

    /** run the first attempt no earlier than $seconds from now */
    public function delay(int $seconds): static
    {
        $this->delaySeconds = max(0, $seconds);
        return $this;
    }

    public function onQueue(string $queue): static
    {
        $this->queue = $queue;
        return $this;
    }

    public function onConnection(string $connection): static
    {
        $this->connection = $connection;
        return $this;
    }

    /** the attempt being run (1 = first) */
    public function attempts(): int
    {
        return $this->attempt;
    }

    /** seconds to wait after failed attempt number $attempt */
    public function backoffFor(int $attempt): int
    {
        $b = $this->backoff;
        if (is_array($b)) {
            if (!$b) {
                return 0;
            }
            $i = min(max($attempt, 1), count($b)) - 1;
            return (int)$b[$i];
        }
        return (int)$b;
    }

    /** the name shown by the worker */
    public function displayName(): string
    {
        return get_class($this);
    }
}

final class Queue
{
    /**
     * job class => [factory (array args => Job), serializer (Job => array args)]. Filled at compile time for every
     * class under app/ (and the entry file) that extends Phpn\Job — or with Queue::register().
     * @var array<string, array{0: \Closure, 1: \Closure}>
     */
    public static array $jobs = [];
    /** the default connection: 'sync' unless Queue::use() (PHPN_QUEUE overrides; under `phpn test` always sync) */
    public static string $default = '';
    /** @var array<string, Driver|null> connections; null value = sync */
    private static array $drivers = [];
    /** Queue::fake(): jobs are recorded, not run */
    public static ?array $fakes = null;
    /** worker output: fn (string $line) — default: echo */
    public static ?\Closure $log = null;
    /** true under `phpn test` (PHPN_TEST=1): Queue::use() is ignored, jobs run synchronously */
    public static ?bool $testing = null;

    /**
     * choose the default connection: 'sync' (run at once, in the same process) or 'database' (jobs + failed_jobs
     * tables in $db — default: db() — run by `phpn queue:work`). $retryAfter: a job reserved longer than this
     * (seconds; a worker died) is handed out again.
     */
    public static function use(string $driver, ?Db $db = null, string $table = 'jobs', string $failedTable = 'failed_jobs',
                               int $retryAfter = 90, string $name = ''): void
    {
        $name = $name !== '' ? $name : $driver;
        self::$drivers[$name] = match ($driver) {
            'sync' => null,
            'database' => new DatabaseQueue($db, $table, $failedTable, $retryAfter),
            default => throw new \InvalidArgumentException("unknown queue driver: $driver (sync, database; or Queue::extend())"),
        };
        self::$default = $name;
    }

    /** a custom driver (Phpn\Queue\Driver): Queue::extend('redis', new RedisQueue(...)) */
    public static function extend(string $name, Driver $driver, bool $default = false): void
    {
        self::$drivers[$name] = $driver;
        if ($default) {
            self::$default = $name;
        }
    }

    /** the default connection's name */
    public static function defaultConnection(): string
    {
        if (self::isTesting()) {
            return 'sync';
        }
        if (self::$default === '') {
            $env = getenv('PHPN_QUEUE');
            self::$default = is_string($env) && $env !== '' ? $env : 'sync';
        }
        return self::$default;
    }

    private static function isTesting(): bool
    {
        if (self::$testing === null) {
            self::$testing = getenv('PHPN_TEST') === '1';
        }
        return self::$testing;
    }

    /** the driver of a connection (null: sync) */
    public static function connection(?string $name = null): ?Driver
    {
        $name ??= self::defaultConnection();
        if ($name === 'sync') {
            return null;
        }
        if (!array_key_exists($name, self::$drivers)) {
            if ($name === 'database') {
                self::$drivers[$name] = new DatabaseQueue(null);
            } else {
                throw new \RuntimeException("queue connection not configured: $name");
            }
        }
        return self::$drivers[$name];
    }

    /** register a job class by hand (classes under app/ are registered automatically) */
    public static function register(string $class, \Closure $make, \Closure $args): void
    {
        self::$jobs[ltrim($class, '\\')] = [$make, $args];
    }

    /** record jobs instead of running or storing them (tests): Queue::fake(); ... Queue::pushed(SendReport::class) */
    public static function fake(): void
    {
        self::$fakes = [];
    }

    /** @return list<Job> jobs pushed while faked (optionally of one class) */
    public static function pushed(?string $class = null): array
    {
        $out = [];
        foreach (self::$fakes ?? [] as $job) {
            if ($class === null || get_class($job) === ltrim($class, '\\')) {
                $out[] = $job;
            }
        }
        return $out;
    }

    /**
     * dispatch: sync runs the job now (a failure calls failed() and is rethrown; delay is ignored), a stored queue
     * keeps it for a worker. Returns the stored job's id (null for sync).
     */
    public static function push(Job $job, ?string $queue = null, ?int $delay = null): int|string|null
    {
        if ($queue !== null) {
            $job->queue = $queue;
        }
        if ($delay !== null) {
            $job->delaySeconds = $delay;
        }
        if (self::$fakes !== null) {
            self::$fakes[] = $job;
            return null;
        }
        $driver = self::connection(self::isTesting() ? 'sync' : $job->connection);
        if ($driver === null) {
            self::runSync($job);
            return null;
        }
        $id = $driver->push(self::serialize($job), $job->queue ?? 'default', Clock::now() + $job->delaySeconds);
        $job->jobId = $id;
        return $id;
    }

    /** push with a delay in seconds */
    public static function later(int $seconds, Job $job, ?string $queue = null): int|string|null
    {
        return self::push($job, $queue, $seconds);
    }

    /** run a job now, in this process (sync driver; dispatch_sync()) */
    public static function runSync(Job $job): mixed
    {
        $job->attempt = 1;
        try {
            return $job->handle();
        } catch (\Throwable $e) {
            $job->failed($e);
            throw $e;
        }
    }

    /** JSON payload: {"job": class, "args": {...}} */
    public static function serialize(Job $job): string
    {
        $cls = get_class($job);
        $entry = self::$jobs[$cls] ?? throw new \RuntimeException(
            "job class $cls is not registered: declare it under app/ (e.g. app/Jobs) extending Phpn\\Job, or call Queue::register()");
        $args = ($entry[1])($job);
        return json_encode(['job' => $cls, 'args' => $args], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** payload -> job object */
    public static function unserialize(string $payload): Job
    {
        $p = json_decode($payload, true);
        if (!is_array($p) || !is_string($p['job'] ?? null)) {
            throw new \RuntimeException('invalid job payload');
        }
        $cls = $p['job'];
        $entry = self::$jobs[$cls] ?? throw new \RuntimeException("unknown job class: $cls (not compiled into this program)");
        $args = is_array($p['args'] ?? null) ? $p['args'] : [];
        return ($entry[0])($args);
    }

    /** jobs waiting on a queue */
    public static function size(string $queue = 'default', ?string $connection = null): int
    {
        $d = self::connection($connection);
        return $d === null ? 0 : $d->size($queue);
    }

    private static function say(string $line): void
    {
        $f = self::$log;
        $line = '[' . date('Y-m-d H:i:s', Clock::now()) . '] ' . $line;
        if ($f !== null) {
            $f($line);
        } else {
            echo $line, "\n";
        }
    }

    /**
     * The worker: takes jobs from the queues (comma-separated, in priority order) and runs them.
     * $once: one job at most; $stopWhenEmpty: return when nothing is due; $maxJobs / $maxTime: stop after that many
     * jobs / seconds (0: no limit); $sleep: seconds to wait when the queues are empty. Returns the number of jobs run.
     */
    public static function work(string $queue = 'default', bool $once = false, bool $stopWhenEmpty = false, int $sleep = 3,
                                int $maxJobs = 0, int $maxTime = 0, ?string $connection = null): int
    {
        $driver = self::connection($connection)
            ?? throw new \RuntimeException("the sync queue has no stored jobs to work on — use a stored queue: Queue::use('database')");
        $queues = array_values(array_filter(array_map('trim', explode(',', $queue)), fn ($q) => $q !== ''));
        if (!$queues) {
            $queues = ['default'];
        }
        $start = Clock::now();
        $done = 0;
        while (true) {
            $got = null;
            foreach ($queues as $q) {
                $got = $driver->pop($q, Clock::now());
                if ($got !== null) {
                    break;
                }
            }
            if ($got !== null) {
                self::process($driver, $got);
                $done++;
            }
            if ($once || ($maxJobs > 0 && $done >= $maxJobs) || ($maxTime > 0 && Clock::now() - $start >= $maxTime)) {
                break;
            }
            if ($got === null) {
                if ($stopWhenEmpty) {
                    break;
                }
                Clock::sleep($sleep);
            }
        }
        return $done;
    }

    /** run one reserved job: delete on success; on failure release it with its backoff, or move it to failed jobs */
    public static function process(Driver $driver, Reserved $r): void
    {
        try {
            $job = self::unserialize($r->payload);
        } catch (\Throwable $e) {
            $driver->fail($r, get_class($e) . ': ' . $e->getMessage(), Clock::now());
            self::say("#{$r->id} FAILED (cannot load: {$e->getMessage()})");
            return;
        }
        $job->attempt = $r->attempts;
        $job->jobId = $r->id;
        $name = $job->displayName();
        self::say("$name #{$r->id} RUNNING" . ($r->attempts > 1 ? " (attempt {$r->attempts})" : ''));
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $msg = get_class($e) . ': ' . $e->getMessage();
            if ($r->attempts >= max(1, $job->tries)) {
                $driver->fail($r, $msg, Clock::now());
                self::say("$name #{$r->id} FAILED: {$e->getMessage()}");
                try {
                    $job->failed($e);
                } catch (\Throwable $e2) {
                    self::say("$name #{$r->id} failed() threw: {$e2->getMessage()}");
                }
            } else {
                $wait = $job->backoffFor($r->attempts);
                $driver->release($r, Clock::now() + $wait);
                self::say("$name #{$r->id} RETRY in {$wait}s: {$e->getMessage()}");
            }
            return;
        } finally {
            Http\Server::terminate(); // e.g. the events the job broadcast
        }
        $driver->delete($r);
        self::say("$name #{$r->id} DONE");
    }

    /** @return list<array{id: int|string, queue: string, job: string, exception: string, failed_at: int}> */
    public static function failed(?string $connection = null): array
    {
        $d = self::connection($connection);
        return $d === null ? [] : $d->failed();
    }

    /** put failed jobs back on their queue: an id or 'all'; returns how many */
    public static function retry(int|string $id, ?string $connection = null): int
    {
        $d = self::connection($connection);
        return $d === null ? 0 : $d->retry($id, Clock::now());
    }

    /** delete failed jobs: an id or 'all' */
    public static function forget(int|string $id, ?string $connection = null): int
    {
        $d = self::connection($connection);
        return $d === null ? 0 : $d->forget($id);
    }

    /** remove every waiting job of a queue */
    public static function clear(string $queue = 'default', ?string $connection = null): int
    {
        $d = self::connection($connection);
        return $d === null ? 0 : $d->clear($queue);
    }

    /**
     * Command line of `phpn queue:* / schedule:*` (the program phpn compiles from the project):
     * queue:work [--once] [--stop-when-empty] [--queue=a,b] [--sleep=3] [--max-jobs=N] [--max-time=S] [--connection=x],
     * queue:failed, queue:retry <id|all>, queue:forget <id|all>, queue:clear [--queue=x],
     * schedule:run, schedule:work, schedule:list
     */
    public static function cli(array $argv): int
    {
        $cmd = $argv[1] ?? '';
        $opt = [];
        $pos = [];
        foreach (array_slice($argv, 2) as $a) {
            if (str_starts_with($a, '--')) {
                $kv = explode('=', substr($a, 2), 2);
                $opt[$kv[0]] = $kv[1] ?? '1';
            } else {
                $pos[] = $a;
            }
        }
        $conn = $opt['connection'] ?? null;
        if ($conn !== null && $conn !== '' && $conn !== self::defaultConnection() && $conn === 'database') {
            self::use('database');
        }
        try {
            switch ($cmd) {
                case 'queue:work':
                    $q = $opt['queue'] ?? 'default';
                    echo 'Processing jobs from the [' . $q . '] queue' . ($conn !== null ? " ($conn)" : '') . ".\n";
                    self::work($q, isset($opt['once']), isset($opt['stop-when-empty']), (int)($opt['sleep'] ?? 3),
                        (int)($opt['max-jobs'] ?? 0), (int)($opt['max-time'] ?? 0), $conn);
                    return 0;
                case 'queue:failed':
                    $rows = self::failed($conn);
                    if (!$rows) {
                        echo "No failed jobs.\n";
                        return 0;
                    }
                    foreach ($rows as $r) {
                        echo str_pad((string)$r['id'], 5), ' ', date('Y-m-d H:i:s', $r['failed_at']), '  ', str_pad($r['queue'], 10), ' ',
                            $r['job'], "\n      ", explode("\n", $r['exception'])[0], "\n";
                    }
                    return 0;
                case 'queue:retry':
                case 'queue:forget':
                    $id = $pos[0] ?? '';
                    if ($id === '') {
                        fwrite(STDERR, "usage: phpn $cmd <id|all>\n");
                        return 1;
                    }
                    $key = $id === 'all' ? 'all' : (int)$id;
                    $n = $cmd === 'queue:retry' ? self::retry($key, $conn) : self::forget($key, $conn);
                    echo $cmd === 'queue:retry' ? "$n failed job(s) pushed back onto the queue.\n" : "$n failed job(s) deleted.\n";
                    return $n > 0 || $id === 'all' ? 0 : 1;
                case 'queue:clear':
                    $n = self::clear($opt['queue'] ?? 'default', $conn);
                    echo "$n job(s) removed.\n";
                    return 0;
                case 'schedule:run':
                    $n = Schedule::run();
                    if ($n === 0) {
                        echo "No scheduled tasks are due.\n";
                    }
                    return 0;
                case 'schedule:work':
                    echo "Running the scheduler every minute (Ctrl+C to stop).\n";
                    Schedule::work();
                    return 0;
                case 'schedule:list':
                    $rows = Schedule::list();
                    if (!$rows) {
                        echo "No scheduled tasks.\n";
                    }
                    foreach ($rows as $r) {
                        echo str_pad($r['expression'], 16), ' ', str_pad($r['name'], 36), ' next: ', date('Y-m-d H:i', $r['next']), "\n";
                    }
                    return 0;
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
            return 1;
        }
        fwrite(STDERR, "unknown command: $cmd\n");
        return 1;
    }
}

/** five-field cron expressions: minute hour day-of-month month day-of-week (local time) */
final class Cron
{
    private const MACROS = [
        '@yearly' => '0 0 1 1 *', '@annually' => '0 0 1 1 *', '@monthly' => '0 0 1 * *', '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *', '@midnight' => '0 0 * * *', '@hourly' => '0 * * * *',
    ];
    private const NAMES = [
        3 => ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9,
            'oct' => 10, 'nov' => 11, 'dec' => 12],
        4 => ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6],
    ];
    private const RANGES = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];

    /** @var array<string, array> parsed expressions */
    private static array $cache = [];

    /**
     * parse: [minutes, hours, days, months, weekdays] (value => true; Sunday is 0, 7 is accepted for it),
     * plus 'domAny' / 'dowAny' (whether the field was "*"). Throws \InvalidArgumentException on a bad expression.
     */
    public static function parse(string $expr): array
    {
        $key = $expr;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $e = strtolower(trim($expr));
        $e = self::MACROS[$e] ?? $e;
        $parts = preg_split('/\s+/', $e);
        if (count($parts) !== 5) {
            throw new \InvalidArgumentException("cron expression needs 5 fields: $expr");
        }
        $out = [];
        foreach ($parts as $i => $field) {
            $out[$i] = self::field($field, $i, $expr);
        }
        if (isset($out[4][7])) {
            unset($out[4][7]);
            $out[4][0] = true;
        }
        $out['domAny'] = $parts[2] === '*' || $parts[2] === '?';
        $out['dowAny'] = $parts[4] === '*' || $parts[4] === '?';
        return self::$cache[$key] = $out;
    }

    private static function field(string $field, int $i, string $expr): array
    {
        [$lo, $hi] = self::RANGES[$i];
        $set = [];
        foreach (explode(',', $field) as $item) {
            $step = 1;
            if (str_contains($item, '/')) {
                [$item, $s] = explode('/', $item, 2);
                if (!ctype_digit($s) || (int)$s < 1) {
                    throw new \InvalidArgumentException("bad step '$s' in cron expression: $expr");
                }
                $step = (int)$s;
            }
            if ($item === '*' || $item === '?') {
                $from = $lo;
                $to = $i === 4 ? 6 : $hi;
            } elseif (str_contains($item, '-')) {
                [$a, $b] = explode('-', $item, 2);
                $from = self::value($a, $i, $expr);
                $to = self::value($b, $i, $expr);
            } else {
                $from = self::value($item, $i, $expr);
                $to = str_contains($field, '/') && $step > 1 ? $hi : $from; // "5/15": from 5 every 15
            }
            if ($from > $to) {
                throw new \InvalidArgumentException("bad range in cron expression: $expr");
            }
            for ($v = $from; $v <= $to; $v += $step) {
                $set[$v] = true;
            }
        }
        return $set;
    }

    private static function value(string $v, int $i, string $expr): int
    {
        if (isset(self::NAMES[$i][$v])) {
            return self::NAMES[$i][$v];
        }
        if (!ctype_digit($v)) {
            throw new \InvalidArgumentException("bad value '$v' in cron expression: $expr");
        }
        $n = (int)$v;
        [$lo, $hi] = self::RANGES[$i];
        if ($n < $lo || $n > $hi) {
            throw new \InvalidArgumentException("value $n out of range ($lo-$hi) in cron expression: $expr");
        }
        return $n;
    }

    public static function valid(string $expr): bool
    {
        try {
            self::parse($expr);
            return true;
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    /** whether the expression matches the minute of $time (local time). Day of month and day of week: either matches
     *  when both are restricted (as in Vixie cron) */
    public static function isDue(string $expr, int $time): bool
    {
        $c = self::parse($expr);
        [$min, $hour, $dom, $mon, $dow] = array_map('intval', explode(' ', date('i G j n w', $time)));
        if (!isset($c[0][$min]) || !isset($c[1][$hour]) || !isset($c[3][$mon])) {
            return false;
        }
        return self::dayMatches($c, $dom, $dow);
    }

    private static function dayMatches(array $c, int $dom, int $dow): bool
    {
        $d = isset($c[2][$dom]);
        $w = isset($c[4][$dow]);
        if ($c['domAny'] || $c['dowAny']) {
            return ($c['domAny'] || $d) && ($c['dowAny'] || $w);
        }
        return $d || $w;
    }

    /** the first matching minute strictly after $time (unix seconds) */
    public static function next(string $expr, int $time): int
    {
        $c = self::parse($expr);
        $t = $time - $time % 60 + 60;
        for ($guard = 0; $guard < 100000; $guard++) {
            [$y, $mon, $dom, $hour, $min, $dow] = array_map('intval', explode(' ', date('Y n j G i w', $t)));
            if (!isset($c[3][$mon])) {
                $t = mktime(0, 0, 0, $mon + 1, 1, $y);
                continue;
            }
            if (!self::dayMatches($c, $dom, $dow)) {
                $t = mktime(0, 0, 0, $mon, $dom + 1, $y);
                continue;
            }
            if (!isset($c[1][$hour])) {
                $t = mktime($hour + 1, 0, 0, $mon, $dom, $y);
                continue;
            }
            if (!isset($c[0][$min])) {
                $t += 60;
                continue;
            }
            return $t;
        }
        throw new \RuntimeException("cron expression never matches: $expr");
    }
}

/** one scheduled task: what to run and when (a cron expression built by the frequency methods) */
final class ScheduledTask
{
    /** @var list<string> minute hour day-of-month month day-of-week */
    private array $fields = ['*', '*', '*', '*', '*'];
    /** @var list<\Closure> */
    private array $filters = [];
    /** @var list<\Closure> */
    private array $rejects = [];
    public bool $overlap = true;
    public int $lockMinutes = 1440;
    public ?string $description = null;
    /** the last minute it ran in this process (tick()) */
    public int $lastRun = -1;

    public function __construct(public \Closure $action, public string $kind = 'call')
    {
    }

    public function expression(): string
    {
        return implode(' ', $this->fields);
    }

    /** a raw cron expression: '*\/5 * * * *' (also @hourly, @daily ...) */
    public function cron(string $expr): static
    {
        Cron::parse($expr);
        $e = strtolower(trim($expr));
        $macros = ['@yearly' => '0 0 1 1 *', '@annually' => '0 0 1 1 *', '@monthly' => '0 0 1 * *', '@weekly' => '0 0 * * 0',
            '@daily' => '0 0 * * *', '@midnight' => '0 0 * * *', '@hourly' => '0 * * * *'];
        $this->fields = preg_split('/\s+/', $macros[$e] ?? trim($expr));
        return $this;
    }

    private function set(int $pos, string|int $value): static
    {
        $this->fields[$pos] = (string)$value;
        return $this;
    }

    public function everyMinute(): static { return $this->cron('* * * * *'); }
    public function everyTwoMinutes(): static { return $this->cron('*/2 * * * *'); }
    public function everyFiveMinutes(): static { return $this->cron('*/5 * * * *'); }
    public function everyTenMinutes(): static { return $this->cron('*/10 * * * *'); }
    public function everyFifteenMinutes(): static { return $this->cron('*/15 * * * *'); }
    public function everyThirtyMinutes(): static { return $this->cron('0,30 * * * *'); }
    public function hourly(): static { return $this->cron('0 * * * *'); }

    public function hourlyAt(int $minute): static
    {
        return $this->cron("$minute * * * *");
    }

    public function everyTwoHours(): static { return $this->cron('0 */2 * * *'); }
    public function everySixHours(): static { return $this->cron('0 */6 * * *'); }
    public function daily(): static { return $this->cron('0 0 * * *'); }

    /** time of day 'HH:MM' (keeps the day fields: ->daily()->at('03:00'), ->weekly()->at('9:30')) */
    public function at(string $time): static
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m) || (int)$m[1] > 23 || (int)$m[2] > 59) {
            throw new \InvalidArgumentException("bad time (HH:MM): $time");
        }
        $this->fields[0] = (string)(int)$m[2];
        $this->fields[1] = (string)(int)$m[1];
        return $this;
    }

    public function dailyAt(string $time): static
    {
        return $this->daily()->at($time);
    }

    public function twiceDaily(int $first = 1, int $second = 13, int $minute = 0): static
    {
        return $this->cron("$minute $first,$second * * *");
    }

    public function weekly(): static { return $this->cron('0 0 * * 0'); }

    /** day of week: 0 (Sunday) .. 6, or a list '1,3' */
    public function weeklyOn(int|string $day, string $time = '0:00'): static
    {
        return $this->cron('0 0 * * ' . $day)->at($time);
    }

    public function monthly(): static { return $this->cron('0 0 1 * *'); }

    public function monthlyOn(int $day = 1, string $time = '0:00'): static
    {
        return $this->cron("0 0 $day * *")->at($time);
    }

    public function quarterly(): static { return $this->cron('0 0 1 1,4,7,10 *'); }
    public function yearly(): static { return $this->cron('0 0 1 1 *'); }
    public function weekdays(): static { return $this->set(4, '1-5'); }
    public function weekends(): static { return $this->set(4, '0,6'); }
    public function sundays(): static { return $this->set(4, 0); }
    public function mondays(): static { return $this->set(4, 1); }
    public function tuesdays(): static { return $this->set(4, 2); }
    public function wednesdays(): static { return $this->set(4, 3); }
    public function thursdays(): static { return $this->set(4, 4); }
    public function fridays(): static { return $this->set(4, 5); }
    public function saturdays(): static { return $this->set(4, 6); }

    /** days of week: ->days([1, 3, 5]) */
    public function days(array|int $days): static
    {
        return $this->set(4, implode(',', (array)$days));
    }

    /** run only when $fn() returns true */
    public function when(\Closure $fn): static
    {
        $this->filters[] = $fn;
        return $this;
    }

    /** skip when $fn() returns true */
    public function skip(\Closure $fn): static
    {
        $this->rejects[] = $fn;
        return $this;
    }

    /** do not start while the previous run is still going (a lock that expires after $minutes, for crashed runs) */
    public function withoutOverlapping(int $minutes = 1440): static
    {
        $this->overlap = false;
        $this->lockMinutes = $minutes;
        return $this;
    }

    /** the name shown by schedule:run / schedule:list (also the lock's key) */
    public function name(string $name): static
    {
        $this->description = $name;
        return $this;
    }

    public function description(string $name): static
    {
        return $this->name($name);
    }

    public function label(): string
    {
        return $this->description ?? $this->kind;
    }

    /** whether it is due in the minute of $time (expression and when()/skip() filters) */
    public function isDue(int $time): bool
    {
        if (!Cron::isDue($this->expression(), $time)) {
            return false;
        }
        foreach ($this->filters as $f) {
            if (!$f()) {
                return false;
            }
        }
        foreach ($this->rejects as $f) {
            if ($f()) {
                return false;
            }
        }
        return true;
    }

    public function nextRun(int $after): int
    {
        return Cron::next($this->expression(), $after);
    }

    /** the withoutOverlapping() lock's name (expression + name) */
    public function mutexKey(): string
    {
        return 'schedule-' . sha1($this->expression() . '|' . $this->label());
    }

    /** run now: returns false when skipped because the previous run still holds the lock */
    public function run(): bool
    {
        $key = $this->mutexKey();
        if (!$this->overlap && !Mutex::acquire($key, $this->lockMinutes * 60)) {
            return false;
        }
        try {
            ($this->action)();
        } finally {
            if (!$this->overlap) {
                Mutex::release($key);
            }
        }
        return true;
    }
}

/**
 * A lock shared by processes on one machine (schedule:run started by cron while the last run still goes):
 * an atomic mkdir() in Mutex::$dir, with an expiry time for locks a crashed process left behind.
 */
final class Mutex
{
    /** where locks live (default: the system temp directory) */
    public static ?string $dir = null;

    private static function path(string $key): string
    {
        $dir = self::$dir ?? sys_get_temp_dir();
        return rtrim($dir, '/') . '/phpn-lock-' . preg_replace('/[^\w.-]/', '_', $key);
    }

    public static function acquire(string $key, int $seconds): bool
    {
        $p = self::path($key);
        for ($i = 0; $i < 2; $i++) {
            if (@mkdir($p, 0700)) {
                file_put_contents("$p/expires", (string)(Clock::now() + $seconds));
                return true;
            }
            $exp = (int)@file_get_contents("$p/expires");
            if ($exp > 0 && $exp > Clock::now()) {
                return false;
            }
            self::release($key); // expired (or half-written) — take it over
        }
        return false;
    }

    public static function release(string $key): void
    {
        $p = self::path($key);
        @unlink("$p/expires");
        @rmdir($p);
    }

    public static function locked(string $key): bool
    {
        return is_dir(self::path($key));
    }
}

/**
 * The scheduler: tasks with a frequency; `phpn schedule:run` (from the system cron every minute) runs the due ones.
 *
 *   Schedule::job(new Cleanup())->daily()->at('03:00');          // dispatched to the queue when due
 *   Schedule::call(fn () => prune())->everyFiveMinutes()->name('prune')->withoutOverlapping();
 *   Schedule::attach($server);                                    // opt-in: the HTTP server process runs them itself
 */
final class Schedule
{
    /** @var list<ScheduledTask> */
    public static array $tasks = [];
    /** the minute tick() last ran (unix minute) */
    private static int $lastMinute = -1;
    /** output: fn (string $line) — default: echo */
    public static ?\Closure $log = null;

    /** run a closure in the scheduler process */
    public static function call(\Closure $fn, ?string $name = null): ScheduledTask
    {
        $t = new ScheduledTask($fn, 'closure');
        if ($name !== null) {
            $t->name($name);
        }
        self::$tasks[] = $t;
        return $t;
    }

    /** dispatch a job when due (onto $queue / $connection, or the job's own) */
    public static function job(Job $job, ?string $queue = null, ?string $connection = null): ScheduledTask
    {
        if ($connection !== null) {
            $job->connection = $connection;
        }
        $t = new ScheduledTask(function () use ($job, $queue): void {
            Queue::push(clone $job, $queue);
        }, get_class($job));
        self::$tasks[] = $t;
        return $t;
    }

    /** forget every task (tests) */
    public static function clear(): void
    {
        self::$tasks = [];
        self::$lastMinute = -1;
    }

    /** @return list<ScheduledTask> tasks due in the minute of $time */
    public static function due(?int $time = null): array
    {
        $time ??= Clock::now();
        $out = [];
        foreach (self::$tasks as $t) {
            if ($t->isDue($time)) {
                $out[] = $t;
            }
        }
        return $out;
    }

    private static function say(string $line): void
    {
        $f = self::$log;
        $line = '[' . date('Y-m-d H:i:s', Clock::now()) . '] ' . $line;
        if ($f !== null) {
            $f($line);
        } else {
            echo $line, "\n";
        }
    }

    /** run every task due now (once); returns how many ran. A task that throws is reported, the others still run */
    public static function run(?int $time = null): int
    {
        $time ??= Clock::now();
        $n = 0;
        foreach (self::due($time) as $t) {
            try {
                if ($t->run()) {
                    self::say('Ran: ' . $t->label());
                    $n++;
                } else {
                    self::say('Skipped (still running): ' . $t->label());
                }
            } catch (\Throwable $e) {
                self::say('Failed: ' . $t->label() . ' — ' . get_class($e) . ': ' . $e->getMessage());
            }
        }
        return $n;
    }

    /** call often (e.g. every second): runs the due tasks once per minute */
    public static function tick(): int
    {
        $now = Clock::now();
        $minute = intdiv($now, 60);
        if ($minute === self::$lastMinute) {
            return 0;
        }
        self::$lastMinute = $minute;
        return self::run($now);
    }

    /** a loop: the due tasks at the start of every minute ($minutes > 0: stop after that many minutes — tests) */
    public static function work(int $minutes = 0): void
    {
        $done = 0;
        while ($minutes === 0 || $done < $minutes) {
            self::tick();
            $done++;
            if ($minutes > 0 && $done >= $minutes) {
                break;
            }
            Clock::sleep(60 - Clock::now() % 60);
        }
    }

    /**
     * opt-in: the HTTP server process runs the scheduler (checked every second; in multi-process mode only worker 1),
     * and with $queue also works the stored queue between requests (at most $batch jobs per second).
     */
    public static function attach(Http\Server $server, bool $queue = false, int $batch = 10, string $queues = 'default'): void
    {
        $server->every(1.0, function () use ($server, $queue, $batch, $queues): void {
            if ($server->worker > 1) {
                return;
            }
            self::tick();
            if ($queue && Queue::connection() !== null) {
                Queue::work($queues, false, true, 0, $batch);
            }
        });
    }

    /** @return list<array{expression: string, name: string, next: int}> */
    public static function list(?int $time = null): array
    {
        $time ??= Clock::now();
        $out = [];
        foreach (self::$tasks as $t) {
            $out[] = ['expression' => $t->expression(), 'name' => $t->label(), 'next' => $t->nextRun($time)];
        }
        return $out;
    }
}

namespace Phpn\Queue;

use Phpn\Blueprint;
use Phpn\Schema;
use Phpn\Web\Db;

/** a job a worker has reserved */
final class Reserved
{
    public function __construct(public int|string $id, public string $queue, public string $payload, public int $attempts)
    {
    }
}

/** a stored queue (database, or your own: Queue::extend()) */
interface Driver
{
    /** store a payload, runnable from $availableAt (unix seconds); returns its id */
    public function push(string $payload, string $queue, int $availableAt): int|string;

    /** reserve the next due job of $queue (attempts already counts this attempt), or null */
    public function pop(string $queue, int $now): ?Reserved;

    public function delete(Reserved $job): void;

    /** back onto the queue, runnable from $availableAt */
    public function release(Reserved $job, int $availableAt): void;

    /** move to the failed jobs */
    public function fail(Reserved $job, string $error, int $now): void;

    public function size(string $queue): int;

    /** @return list<array{id: int|string, queue: string, job: string, exception: string, failed_at: int}> */
    public function failed(): array;

    public function retry(int|string $id, int $now): int;

    public function forget(int|string $id): int;

    public function clear(string $queue): int;
}

/**
 * Jobs in SQL tables (SQLite, PostgreSQL, MySQL), created on first use. A job is reserved with a compare-and-swap
 * UPDATE (… WHERE id = ? AND reserved_at matches what was read): of several workers exactly one gets it, without
 * table locks. A reservation older than $retryAfter seconds (the worker died) is handed out again.
 */
final class DatabaseQueue implements Driver
{
    private bool $ready = false;

    public function __construct(private ?Db $db = null, public string $table = 'jobs', public string $failedTable = 'failed_jobs',
                                public int $retryAfter = 90)
    {
    }

    public function db(): Db
    {
        $db = $this->db ?? Db::$default ?? \db();
        if (!$this->ready) {
            $this->ready = true;
            $prev = Schema::$db;
            Schema::$db = $db;
            try {
                if (!Schema::hasTable($this->table)) {
                    Schema::create($this->table, function (Blueprint $t): void {
                        $t->id();
                        $t->string('queue', 100);
                        $t->text('payload');
                        $t->integer('attempts')->default(0);
                        $t->bigInteger('reserved_at')->nullable();
                        $t->bigInteger('available_at');
                        $t->bigInteger('created_at');
                        $t->index(['queue', 'available_at']);
                    });
                }
                if (!Schema::hasTable($this->failedTable)) {
                    Schema::create($this->failedTable, function (Blueprint $t): void {
                        $t->id();
                        $t->string('queue', 100);
                        $t->text('payload');
                        $t->text('exception');
                        $t->bigInteger('failed_at');
                    });
                }
            } finally {
                Schema::$db = $prev;
            }
        }
        return $db;
    }

    private function exec(string $sql, array $args = []): int
    {
        $st = $this->db()->pdo->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }

    private function rows(string $sql, array $args = []): array
    {
        $st = $this->db()->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function push(string $payload, string $queue, int $availableAt): int|string
    {
        $db = $this->db();
        $this->exec("INSERT INTO \"{$this->table}\" (\"queue\", \"payload\", \"attempts\", \"available_at\", \"created_at\") VALUES (?, ?, 0, ?, ?)",
            [$queue, $payload, $availableAt, \Phpn\Clock::now()]);
        return (int)$db->pdo->lastInsertId();
    }

    public function pop(string $queue, int $now): ?Reserved
    {
        for ($try = 0; $try < 5; $try++) {
            $rows = $this->rows("SELECT \"id\", \"payload\", \"attempts\", \"reserved_at\" FROM \"{$this->table}\" WHERE \"queue\" = ?"
                . " AND ((\"reserved_at\" IS NULL AND \"available_at\" <= ?) OR \"reserved_at\" <= ?) ORDER BY \"available_at\", \"id\" LIMIT 1",
                [$queue, $now, $now - $this->retryAfter]);
            if (!$rows) {
                return null;
            }
            $r = $rows[0];
            $id = (int)$r['id'];
            $was = $r['reserved_at'];
            $n = $was === null
                ? $this->exec("UPDATE \"{$this->table}\" SET \"reserved_at\" = ?, \"attempts\" = \"attempts\" + 1 WHERE \"id\" = ? AND \"reserved_at\" IS NULL", [$now, $id])
                : $this->exec("UPDATE \"{$this->table}\" SET \"reserved_at\" = ?, \"attempts\" = \"attempts\" + 1 WHERE \"id\" = ? AND \"reserved_at\" = ?", [$now, $id, (int)$was]);
            if ($n === 1) {
                return new Reserved($id, $queue, (string)$r['payload'], (int)$r['attempts'] + 1);
            }
            // another worker took it — look again
        }
        return null;
    }

    public function delete(Reserved $job): void
    {
        $this->exec("DELETE FROM \"{$this->table}\" WHERE \"id\" = ?", [$job->id]);
    }

    public function release(Reserved $job, int $availableAt): void
    {
        $this->exec("UPDATE \"{$this->table}\" SET \"reserved_at\" = NULL, \"available_at\" = ? WHERE \"id\" = ?", [$availableAt, $job->id]);
    }

    public function fail(Reserved $job, string $error, int $now): void
    {
        $db = $this->db();
        Db::transaction(function () use ($job, $error, $now): void {
            $this->exec("INSERT INTO \"{$this->failedTable}\" (\"queue\", \"payload\", \"exception\", \"failed_at\") VALUES (?, ?, ?, ?)",
                [$job->queue, $job->payload, $error, $now]);
            $this->exec("DELETE FROM \"{$this->table}\" WHERE \"id\" = ?", [$job->id]);
        }, $db);
    }

    public function size(string $queue): int
    {
        $r = $this->rows("SELECT COUNT(*) AS n FROM \"{$this->table}\" WHERE \"queue\" = ?", [$queue]);
        return (int)($r[0]['n'] ?? 0);
    }

    public function failed(): array
    {
        $out = [];
        foreach ($this->rows("SELECT * FROM \"{$this->failedTable}\" ORDER BY \"id\"") as $r) {
            $p = json_decode((string)$r['payload'], true);
            $out[] = ['id' => (int)$r['id'], 'queue' => (string)$r['queue'], 'job' => (string)(is_array($p) ? ($p['job'] ?? '?') : '?'),
                'exception' => (string)$r['exception'], 'failed_at' => (int)$r['failed_at']];
        }
        return $out;
    }

    public function retry(int|string $id, int $now): int
    {
        $rows = $id === 'all'
            ? $this->rows("SELECT * FROM \"{$this->failedTable}\" ORDER BY \"id\"")
            : $this->rows("SELECT * FROM \"{$this->failedTable}\" WHERE \"id\" = ?", [(int)$id]);
        $n = 0;
        foreach ($rows as $r) {
            Db::transaction(function () use ($r, $now): void {
                $this->exec("INSERT INTO \"{$this->table}\" (\"queue\", \"payload\", \"attempts\", \"available_at\", \"created_at\") VALUES (?, ?, 0, ?, ?)",
                    [(string)$r['queue'], (string)$r['payload'], $now, $now]);
                $this->exec("DELETE FROM \"{$this->failedTable}\" WHERE \"id\" = ?", [(int)$r['id']]);
            }, $this->db());
            $n++;
        }
        return $n;
    }

    public function forget(int|string $id): int
    {
        return $id === 'all'
            ? $this->exec("DELETE FROM \"{$this->failedTable}\"")
            : $this->exec("DELETE FROM \"{$this->failedTable}\" WHERE \"id\" = ?", [(int)$id]);
    }

    public function clear(string $queue): int
    {
        return $this->exec("DELETE FROM \"{$this->table}\" WHERE \"queue\" = ?", [$queue]);
    }
}
