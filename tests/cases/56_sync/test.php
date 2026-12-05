<?php
// Phpn\Sync: one server and three devices in one process (separate in-memory SQLite databases, fake clocks, a fake
// network): field-level last-writer-wins, deletions as tombstones, idempotent pushes, hybrid logical clocks under
// clock skew, tables without soft deletes, changes made on the server outside sync, per-user scope, retry backoff.

use App\Models\Note;
use App\Models\Task;
use Phpn\Blueprint;
use Phpn\Http\Request;
use Phpn\Model;
use Phpn\Net\FetchError;
use Phpn\Schema;
use Phpn\Server;
use Phpn\Sync;
use Phpn\Sync\Client;
use Phpn\Sync\Hlc;
use Phpn\Sync\Hub;
use Phpn\Web\Db;

final class Clock
{
    public function __construct(public int $ms)
    {
    }
}

/** the fake network: devices can be cut off; dropReply loses the next answer after the server handled the request */
final class Net
{
    public array $offline = [];
    public bool $dropReply = false;
    public int $requests = 0;
}

final class Counter
{
    public int $n = 0;
}

function schema(Db $db, bool $owner = false): Db
{
    Schema::$db = $db;
    Schema::create('tasks', function (Blueprint $t) use ($owner) {
        $t->id();
        $t->uuid()->nullable()->unique();
        $t->string('title', 200)->default('');
        $t->boolean('done')->default(false);
        $t->string('priority', 10)->default('normal');
        if ($owner) {
            $t->string('owner', 40)->default('');
        }
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('notes', function (Blueprint $t) {
        $t->id();
        $t->uuid()->nullable();
        $t->string('body')->default('');
    });
    Schema::$db = null;
    return $db;
}

/** a transport that calls the server in-process: fn (method, path, query, body) => decoded JSON */
function transport(Server $server, Net $net, string $dev, array $headers = []): \Closure
{
    return function (string $method, string $path, array $query, ?array $body) use ($server, $net, $dev, $headers): array {
        if (isset($net->offline[$dev])) {
            throw new FetchError("Cannot connect: $dev is offline", 0);
        }
        $net->requests++;
        $res = $server->handle(new Request($method, $path, $query, $headers + ['content-type' => 'application/json'],
            $body !== null ? json_encode($body) : ''));
        if ($net->dropReply) {
            $net->dropReply = false;
            throw new FetchError('Connection reset', 0);
        }
        $data = json_decode($res->body, true);
        if ($res->status >= 400) {
            throw new FetchError((string)($data['error'] ?? "HTTP {$res->status}"), $res->status, $data);
        }
        return is_array($data) ? $data : [];
    };
}

final class Device
{
    public Db $db;
    public Clock $clock;
    public Client $sync;

    public function __construct(public string $name, Server $server, Net $net, int $ms, array $headers = [],
                                array $models = [Task::class, Note::class], string $path = '/sync')
    {
        $this->db = schema(new Db('sqlite::memory:'));
        $this->clock = new Clock($ms);
        $clock = $this->clock;
        $this->sync = new Client(transport($server, $net, $name, $headers), $models, $path, db: $this->db,
            clock: fn (): int => $clock->ms, node: $name);
    }

    /** runs $fn on this device: db() is its database, Model timestamps come from its clock */
    public function act(\Closure $fn): mixed
    {
        $prev = Db::$default;
        Db::$default = $this->db;
        Model::$now = intdiv($this->clock->ms, 1000);
        try {
            return $fn();
        } finally {
            Db::$default = $prev;
        }
    }

    public function sync(): string
    {
        $r = $this->act(fn () => $this->sync->sync());
        return "{$this->name} synced: sent {$r['sent']}, received {$r['received']}, rejected {$r['rejected']}";
    }

    public function task(string $title): ?Task
    {
        return $this->act(fn () => Task::withTrashed()->where('title', $title)->first());
    }

    public function show(): string
    {
        $out = [];
        foreach ($this->db->from('tasks')->orderBy('uuid')->all() as $r) {
            $out[] = $r['title'] . ($r['done'] ? ' [x]' : ' [ ]') . " {$r['priority']}" . ($r['deleted_at'] !== null ? ' (deleted)' : '');
        }
        foreach ($this->db->from('notes')->orderBy('uuid')->all() as $r) {
            $out[] = "note: {$r['body']}";
        }
        return str_pad($this->name, 6) . ': ' . ($out ? implode(' | ', $out) : '-');
    }
}

$ids = new Counter();
Sync::$uuidFactory = function () use ($ids): string {
    $ids->n++;
    return sprintf('id-%03d', $ids->n);
};

$net = new Net();
const T0 = 1700000000000; // ms
$srvClock = new Clock(T0);
$srvDb = schema(new Db('sqlite::memory:'));
$server = new Server(log: false);
$hub = Sync::serve($server, [Task::class, Note::class], db: $srvDb);
$hub->hlc->clock = fn (): int => $srvClock->ms;
$a = new Device('A', $server, $net, T0);
$b = new Device('B', $server, $net, T0);
$c = new Device('C', $server, $net, T0);
$all = [$a, $b, $c];

function advance(array $devices, Clock $srv, int $ms): void
{
    foreach ($devices as $d) {
        $d->clock->ms += $ms;
    }
    $srv->ms += $ms;
}

function serverRows(Db $db): string
{
    $out = [];
    foreach ($db->from('tasks')->orderBy('uuid')->all() as $r) {
        $out[] = $r['title'] . ($r['done'] ? ' [x]' : ' [ ]') . " {$r['priority']}" . ($r['deleted_at'] !== null ? ' (deleted)' : '');
    }
    return 'server: ' . implode(' | ', $out);
}

echo "-- hlc\n";
$h = new Hlc('n1', fn (): int => 5000);
$s1 = $h->now();
$s2 = $h->now();
echo $s1, ' < ', $s2, ': ', json_encode(Hlc::after($s2, $s1)), "\n";
$h->observe(Hlc::format(9000, 3, 'n2'));
$s3 = $h->now();
echo 'after observing 9000/3: ', $s3, ' ', json_encode(Hlc::after($s3, Hlc::format(9000, 3, 'n2'))), "\n";
echo 'parse: ', json_encode(Hlc::parse($s3)), "\n";
$uuid = (function (): string {
    $f = Sync::$uuidFactory;
    Sync::$uuidFactory = null;
    $u = Sync::uuid();
    Sync::$uuidFactory = $f;
    return $u;
})();
echo 'random uuid v4: ', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid), "\n";

echo "-- create on A, everyone pulls\n";
$a->act(fn () => Task::create(title: 'Buy milk'));
$a->act(fn () => Task::create(title: 'Call mom', priority: 'high'));
echo 'A pending: ', $a->act(fn () => $a->sync->scan()), ' rows, outbox ', $a->sync->pending(), "\n";
echo $a->sync(), "\n";
echo $b->sync(), "\n";
echo $c->sync(), "\n";
foreach ($all as $d) {
    echo $d->show(), "\n";
}
echo 'cursors: ', $a->sync->cursor(), ' ', $b->sync->cursor(), ' ', $c->sync->cursor(), ' server version ', $hub->version(), "\n";
echo 'nothing new: ', $b->sync(), "\n";

echo "-- offline edits of different fields of the same task merge\n";
$net->offline = ['A' => true, 'B' => true];
advance($all, $srvClock, 1000);
$a->act(fn () => $a->task('Buy milk')->update(title: 'Buy oat milk'));
advance($all, $srvClock, 1000);
$b->act(fn () => $b->task('Buy milk')->update(done: true));
try {
    $a->sync();
} catch (FetchError $e) {
    echo 'A offline: ', $e->getMessage(), ' (outbox ', $a->sync->pending(), ', retry in ', $a->sync->backoff(), "s)\n";
}
$net->offline = [];
echo $b->sync(), "\n";
echo $a->sync(), "\n";
echo $b->sync(), "\n";
echo $c->sync(), "\n";
foreach ($all as $d) {
    echo $d->show(), "\n";
}

echo "-- same field: the later edit wins, whatever order the pushes arrive in\n";
advance($all, $srvClock, 1000);
$a->act(fn () => $a->task('Call mom')->update(priority: 'low'));
advance($all, $srvClock, 1000);
$b->act(fn () => $b->task('Call mom')->update(priority: 'normal'));
echo $b->sync(), "\n"; // the later edit reaches the server first
echo $a->sync(), "\n"; // the earlier one arrives after it: rejected, A takes the server's value
echo $c->sync(), "\n";
foreach ($all as $d) {
    echo $d->show(), "\n";
}

echo "-- delete vs edit: the tombstone wins over older edits; newer edits of other fields do not bring the row back\n";
advance($all, $srvClock, 1000);
$net->offline = ['B' => true];
$b->act(fn () => $b->task('Buy oat milk')->update(title: 'Buy soy milk'));  // older than the delete
advance($all, $srvClock, 1000);
$a->act(fn () => $a->task('Buy oat milk')->delete());
echo $a->sync(), "\n";
advance($all, $srvClock, 1000);
$b->act(fn () => $b->task('Buy soy milk')->update(priority: 'high')); // newer, but made without seeing the delete
$net->offline = [];
echo $b->sync(), "\n";
echo $a->sync(), "\n";
echo $c->sync(), "\n";
foreach ($all as $d) {
    echo $d->show(), "\n";
}
echo "restore on C (deleted_at is a field too: a newer null wins)\n";
advance($all, $srvClock, 1000);
$c->act(fn () => $c->task('Buy soy milk')->restore());
echo $c->sync(), "\n";
echo $a->sync(), "\n";
echo $b->sync(), "\n";
foreach ($all as $d) {
    echo $d->show(), "\n";
}

echo "-- duplicate push (the reply was lost) is applied once\n";
advance($all, $srvClock, 1000);
$a->act(fn () => $a->task('Call mom')->update(done: true));
$v0 = $hub->version();
$net->dropReply = true;
try {
    $a->sync();
} catch (FetchError $e) {
    echo 'A lost the reply: ', $e->getMessage(), ', outbox still ', $a->sync->pending(), ', server version +', $hub->version() - $v0, "\n";
}
echo $a->sync(), "\n";
echo 'server version after the retry: +', $hub->version() - $v0, "\n";
$body = ['node' => 'Z', 'ops' => [['op' => 'Z:1', 'table' => 'tasks', 'uuid' => 'id-900', 'data' => ['title' => 'Once'],
    'clocks' => ['title' => Hlc::format($srvClock->ms, 0, 'Z')]]]];
$r1 = $hub->push($body);
$r2 = $hub->push($body);
echo 'first: ', json_encode($r1['results'][0]['accepted']), ' duplicate=', json_encode($r1['results'][0]['duplicate'] ?? false),
    ' / again: ', json_encode($r2['results'][0]['accepted']), ' duplicate=', json_encode($r2['results'][0]['duplicate'] ?? false),
    ' / same version: ', json_encode($r1['results'][0]['version'] === $r2['results'][0]['version']), "\n";
echo $b->sync(), "\n";
echo $b->show(), "\n";

echo "-- clock skew: B's clock is an hour behind, yet its edit made after seeing A's wins (HLC)\n";
$b->clock->ms -= 3600000;
echo $a->sync(), "\n";
advance($all, $srvClock, 1000);
$a->act(fn () => $a->task('Once')->update(title: 'Once (A)'));
echo $a->sync(), "\n";
echo $b->sync(), "\n";
advance($all, $srvClock, 1000);
$b->act(fn () => $b->task('Once (A)')->update(title: 'Once (B, later)'));
$stampA = $srvDb->sql("SELECT clocks FROM sync_rows WHERE uuid = 'id-900'")[0]['clocks'];
$b->act(fn () => $b->sync->scan()); // stamps the edit now (Client::changed() does this right after a local write)
$stampB = $b->sync->hlc->current();
echo 'B wall clock ', $b->clock->ms - T0, ' < A ', $a->clock->ms - T0, ' (ms after T0); A stamped ',
    Hlc::parse(json_decode($stampA, true)['title'])[0] - T0, '/', Hlc::parse(json_decode($stampA, true)['title'])[1],
    ', B stamps ', Hlc::parse($stampB)[0] - T0, '/', Hlc::parse($stampB)[1], "\n";
echo $b->sync(), "\n";
echo $a->sync(), "\n";
echo $a->show(), "\n";
echo serverRows($srvDb), "\n";
echo "a device clock days ahead is refused\n";
$far = $hub->push(['node' => 'Y', 'ops' => [['op' => 'Y:1', 'table' => 'tasks', 'uuid' => 'id-901', 'data' => ['title' => 'Future'],
    'clocks' => ['title' => Hlc::format($srvClock->ms + 2 * 86400000, 0, 'Y')]]]]);
echo json_encode($far['results'][0]['rejected']), ' ', $far['results'][0]['error'], "\n";
$bad = $hub->push(['node' => 'Y', 'ops' => [['op' => 'Y:2', 'table' => 'tasks', 'uuid' => 'id-902', 'data' => ['title' => '', 'priority' => 'urgent'],
    'clocks' => ['title' => Hlc::format($srvClock->ms, 0, 'Y'), 'priority' => Hlc::format($srvClock->ms, 0, 'Y')]]]]);
echo 'invalid row: ', $bad['results'][0]['error'], ' ', json_encode($bad['results'][0]['errors']), "\n";

echo "-- a table without soft deletes: hard deletes travel as tombstones\n";
$b->act(fn () => Note::create(body: 'shared note'));
$b->act(fn () => Note::create(body: 'scratch'));
echo $b->sync(), "\n";
echo $c->sync(), "\n";
echo $c->show(), "\n";
advance($all, $srvClock, 1000);
$c->act(fn () => Note::where('body', 'scratch')->delete());
echo $c->sync(), "\n";
echo $b->sync(), "\n";
echo $b->show(), "\n";
echo 'server notes: ', json_encode($srvDb->from('notes')->pluck('body')), "\n";

echo "-- edits made on the server outside sync (REST API) reach the devices\n";
advance($all, $srvClock, 1000);
Db::$default = $srvDb;
Model::$now = intdiv($srvClock->ms, 1000);
Task::where('title', 'Call mom')->first()->update(title: 'Call mom today');
Task::create(title: 'Made on the server');
Db::$default = null;
echo $c->sync(), "\n";
echo $c->show(), "\n";

echo "-- start(): background cycle, callbacks, backoff on failures\n";
$log = [];
$c->sync->onSynced(function (array $r) use (&$log) {
    $log[] = "synced: sent {$r['sent']}, received {$r['received']}";
});
$c->sync->onError(function (string $msg) use (&$log) {
    $log[] = "error: $msg";
});
$net->offline = ['C' => true];
$c->act(fn () => Task::create(title: 'Offline idea'));
foreach ([1, 2, 3] as $i) {
    $c->act(fn () => $c->sync->start());
    $log[] = "failures {$c->sync->failures}, next retry in {$c->sync->backoff()}s, offline " . json_encode($c->sync->offline);
}
$net->offline = [];
$c->act(fn () => $c->sync->online());
$c->sync->interval = 30;
$before = $net->requests;
$c->act(fn () => $c->sync->tick($c->sync->syncedAt + 10));
$log[] = 'tick after 10 s: ' . ($net->requests - $before) . ' requests';
$c->act(fn () => $c->sync->tick($c->sync->syncedAt + 31));
$log[] = 'tick after 31 s: ' . ($net->requests - $before) . ' requests';
$c->sync->interval = 0;
echo implode("\n", $log), "\n";
echo 'after online(): failures ', $c->sync->failures, ', outbox ', $c->sync->pending(), "\n";
echo $a->sync(), "\n";
echo $a->show(), "\n";

echo "-- per-user scope: each user pulls only their rows; the server sets owner on new rows\n";
$net2 = new Net();
$srv2 = new Server(log: false);
$db2 = schema(new Db('sqlite::memory:'), true);
Sync::serve($srv2, [Task::class], '/api/sync', db: $db2, scope: function (Request $r): array {
    $user = (string)$r->header('x-user', '');
    if ($user === '') {
        throw new \Phpn\Http\HttpError('Unauthorized', 401);
    }
    return ['owner' => $user];
});
$ann = new Device('ann', $srv2, $net2, 2000000, ['x-user' => 'ann'], [Task::class], '/api/sync');
$bob = new Device('bob', $srv2, $net2, 2000000, ['x-user' => 'bob'], [Task::class], '/api/sync');
$ann->act(fn () => Task::create(title: 'Ann task'));
$bob->act(fn () => Task::create(title: 'Bob task'));
echo $ann->sync(), "\n";
echo $bob->sync(), "\n";
echo $ann->sync(), "\n";
echo $ann->show(), "\n";
echo $bob->show(), "\n";
echo 'server owners: ', json_encode($db2->from('tasks')->orderBy('id')->pluck('owner')), "\n";
$steal = $srv2->handle(new Request('POST', '/api/sync', [], ['x-user' => 'bob', 'content-type' => 'application/json'], json_encode(['ops' => [
    ['op' => 'evil:1', 'table' => 'tasks', 'uuid' => (string)$db2->from('tasks')->where('owner', 'ann')->first()['uuid'],
        'data' => ['title' => 'Hacked'], 'clocks' => ['title' => Hlc::format(9000000, 0, 'evil')]]]])));
echo 'bob edits ann\'s row: ', json_decode($steal->body, true)['results'][0]['error'], "\n";
$anon = $srv2->handle(new Request('GET', '/api/sync', ['since' => '0'], []));
echo 'no user: ', $anon->status, ' ', $anon->body, "\n";
