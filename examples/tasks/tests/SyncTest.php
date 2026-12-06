<?php
// phpn test  — offline-first sync (Phpn\Sync, /api/sync in server.php): two devices with their own SQLite databases
// talk to the in-process server; a device can be switched offline.

require __DIR__ . '/../server.php';

use App\Models\Task;
use Phpn\Migrator;
use Phpn\Model;
use Phpn\Net\FetchError;
use Phpn\Sync\Client;
use Phpn\Web\Db;

final class Device
{
    public Db $db;
    public Client $sync;
    public bool $offline = false;
    public int $ms;

    public function __construct(public string $name, public Db $server)
    {
        $this->db = new Db('sqlite::memory:');
        Migrator::migrate($this->db); // database/migrations, as on the phone
        $this->ms = 1700000000000;
        $this->sync = new Client(function (string $method, string $path, array $query, ?array $body): array {
            if ($this->offline) {
                throw new FetchError('Cannot connect', 0);
            }
            $prev = Db::$default;
            Db::$default = $this->server; // the server code runs on its own database
            try {
                $res = call($method, $path . ($query ? '?' . http_build_query($query) : ''), $body);
            } finally {
                Db::$default = $prev;
            }
            return json_decode($res->body, true) ?? [];
        }, [Task::class], '/api/sync', db: $this->db, clock: fn (): int => $this->ms, node: $name);
    }

    /** runs $fn with this device's database as db() */
    public function on(\Closure $fn): mixed
    {
        $prev = Db::$default;
        Db::$default = $this->db;
        try {
            return $fn();
        } finally {
            Db::$default = $prev;
        }
    }

    public function titles(): array
    {
        return $this->on(fn () => Task::query()->orderBy('title')->get()->map(fn (Task $t) => $t->title . ($t->done ? ' (done)' : ''))->all());
    }

    public function task(string $title): ?Task
    {
        return $this->on(fn () => Task::where('title', $title)->first());
    }
}

$serverDb = db();
$phone = new Device('phone', $serverDb);
$laptop = new Device('laptop', $serverDb);

test('a task created offline reaches the server and the other device', function () use ($phone, $laptop) {
    $phone->offline = true;
    $phone->on(fn () => Task::create(title: 'Buy milk', priority: 'high'));
    expect(fn () => $phone->on(fn () => $phone->sync->sync()))->toThrow(FetchError::class);
    expect($phone->sync->pending())->toBe(1);
    $phone->offline = false;
    expect($phone->on(fn () => $phone->sync->sync()))->toBe(['sent' => 1, 'received' => 0, 'rejected' => 0]);
    expect(get('/api/tasks'))->toHaveStatus(200)->toHaveJson([['title' => 'Buy milk', 'priority' => 'high']]);
    expect($laptop->on(fn () => $laptop->sync->sync())['received'])->toBe(1);
    expect($laptop->titles())->toBe(['Buy milk']);
});

test('offline edits of different fields merge; the same field keeps the later edit', function () use ($phone, $laptop) {
    $phone->offline = $laptop->offline = true;
    $phone->ms += 1000;
    $phone->on(fn () => $phone->task('Buy milk')->update(title: 'Buy oat milk', priority: 'low'));
    $phone->on(fn () => $phone->sync->scan());
    $laptop->ms += 2000;
    $laptop->on(fn () => $laptop->task('Buy milk')->update(done: true, priority: 'normal'));
    $laptop->on(fn () => $laptop->sync->scan());
    $phone->offline = $laptop->offline = false;
    $laptop->on(fn () => $laptop->sync->sync());
    expect($phone->on(fn () => $phone->sync->sync())['rejected'])->toBe(1); // priority: the laptop's edit is later
    $laptop->on(fn () => $laptop->sync->sync());
    foreach ([$phone, $laptop] as $d) {
        $t = $d->task('Buy oat milk');
        expect($t->done)->toBeTrue();
        expect($t->priority)->toBe('normal');
    }
});

test('REST API edits on the server reach the devices; device deletions reach the API', function () use ($phone, $laptop) {
    $id = json_decode(post('/api/tasks', ['title' => 'From the web'])->body, true)['id'];
    expect($phone->on(fn () => $phone->sync->sync())['received'])->toBe(1);
    expect($phone->titles())->toBe(['Buy oat milk (done)', 'From the web']);
    $phone->ms += 1000;
    $phone->on(fn () => $phone->task('From the web')->delete());
    $phone->on(fn () => $phone->sync->sync());
    expect(get("/api/tasks/$id"))->toHaveStatus(404);
    $laptop->on(fn () => $laptop->sync->sync());
    expect($laptop->titles())->toBe(['Buy oat milk (done)']);
});

test('a repeated push changes nothing', function () use ($phone) {
    $phone->ms += 1000;
    $phone->on(fn () => $phone->task('Buy oat milk')->update(title: 'Buy milk again'));
    $phone->on(fn () => $phone->sync->scan());
    $op = ['op' => 'phone:x', 'table' => 'tasks', 'uuid' => (string)$phone->db->from('tasks')->where('title', 'Buy milk again')->first()['uuid'],
        'data' => ['title' => 'Buy milk again'], 'clocks' => ['title' => \Phpn\Sync\Hlc::format($phone->ms, 0, 'phone')]];
    $first = json_decode(post('/api/sync', ['ops' => [$op]])->body, true);
    $again = json_decode(post('/api/sync', ['ops' => [$op]])->body, true);
    expect($again['results'][0]['duplicate'])->toBeTrue();
    expect($again['cursor'])->toBe($first['cursor']);
    expect(get('/api/sync?since=0')->body)->toContain('Buy milk again');
});

test('sync rejects rows that break the model rules', function () {
    $r = post('/api/sync', ['ops' => [['op' => 'x:1', 'table' => 'tasks', 'uuid' => 'bad-1', 'data' => ['title' => '', 'priority' => 'urgent'],
        'clocks' => ['title' => '001700000000000-000000-x', 'priority' => '001700000000000-000000-x']]]]);
    expect($r)->toHaveStatus(200)->toHaveJson(['results' => [['error' => 'invalid']]]);
});
