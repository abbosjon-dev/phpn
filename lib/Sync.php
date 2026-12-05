<?php
// phpn Sync: offline-first sync of models between devices and a server (docs/network/sync.md).
//
//   // server.php — GET /sync (pull) and POST /sync (push) for these models
//   Sync::serve($server, [Task::class], live: '/live');                 // scope: fn (Request $r) => ['user_id' => ...]
//
//   // app — local SQLite, changes are found by comparing rows with the last synced copy (no hooks needed)
//   $sync = Sync::client('https://api.example.com', [Task::class]);
//   $sync->every(60)->start();          // async: now, every minute, and again after a failure (backoff)
//   $sync->listen(ws('wss://api.example.com/live'));                    // a "changed" message from the server -> sync
//   $sync->sync();                      // blocking (pull to refresh): ['sent' => 1, 'received' => 2, 'rejected' => 0]
//
// A model table needs a `uuid` column (the id every device agrees on); `deleted_at` (soft deletes) makes deletions sync
// as tombstones. Conflicts are resolved per field: last writer wins, ordered by a hybrid logical clock (Hlc).

namespace Phpn;

use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Sync\Client;
use Phpn\Sync\Hub;
use Phpn\Web\Db;

final class Sync
{
    /** makes the ids of new rows (tests: a predictable sequence); null — random UUID v4 */
    public static ?\Closure $uuidFactory = null;

    /**
     * Server: GET $path?since=<cursor> (pull) and POST $path (push) for the models.
     * $scope(Request): column => value the rows of this request belong to (e.g. ['user_id' => $user->id]):
     * pull returns only those rows, push forces the values on new rows and refuses rows of others (403 per op).
     * $live: a WebSocket path that gets {"type": "changed", "version": N} after a push changed something.
     */
    public static function serve(Http\Server $server, string|array $models, string $path = '/sync', ?\Closure $scope = null,
                                 string $live = '', ?Db $db = null): Hub
    {
        $hub = new Hub(is_array($models) ? $models : [$models], $db, $scope, $live);
        $server->get($path, fn (Request $r): Response => $hub->handlePull($r));
        $server->post($path, fn (Request $r): Response => $hub->handlePush($r));
        return $hub;
    }

    /** a device: Sync::client('https://api.example.com', [Task::class]) — see Phpn\Sync\Client */
    public static function client(string|Net\Client|\Closure $server, string|array $models, string $path = '/sync', ?Db $db = null): Client
    {
        return new Client($server, is_array($models) ? $models : [$models], $path, $db);
    }

    /** a new row id: random UUID v4 (or Sync::$uuidFactory) */
    public static function uuid(): string
    {
        $f = self::$uuidFactory;
        if ($f !== null) {
            return (string)$f();
        }
        $h = bin2hex(random_bytes(16));
        $variant = dechex(8 + (hexdec($h[16]) & 3));
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-' . $variant . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    /** the sync tables (created when missing): shadow rows, outbox, applied ops, state */
    public static function install(Db $db): void
    {
        $db->pdo->exec('CREATE TABLE IF NOT EXISTS sync_rows (tbl VARCHAR(64) NOT NULL, uuid VARCHAR(64) NOT NULL, data TEXT NOT NULL,'
            . ' clocks TEXT NOT NULL, version BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (tbl, uuid))');
        $db->pdo->exec('CREATE TABLE IF NOT EXISTS sync_outbox (seq BIGINT NOT NULL PRIMARY KEY, tbl VARCHAR(64) NOT NULL,'
            . ' uuid VARCHAR(64) NOT NULL, data TEXT NOT NULL, clocks TEXT NOT NULL)');
        $db->pdo->exec('CREATE TABLE IF NOT EXISTS sync_ops (op VARCHAR(160) NOT NULL PRIMARY KEY, result TEXT NOT NULL, at BIGINT NOT NULL)');
        $db->pdo->exec('CREATE TABLE IF NOT EXISTS sync_state (k VARCHAR(160) NOT NULL PRIMARY KEY, v TEXT NOT NULL)');
        if ($db->driver !== 'mysql') {
            $db->pdo->exec('CREATE INDEX IF NOT EXISTS sync_rows_version ON sync_rows (version)');
        }
    }

    /** a value from sync_state */
    public static function state(Db $db, string $key, string $default = ''): string
    {
        $rows = $db->sql('SELECT v FROM sync_state WHERE k = ?', [$key]);
        return $rows ? (string)$rows[0]['v'] : $default;
    }

    public static function setState(Db $db, string $key, string $value): void
    {
        if ($db->sql('SELECT k FROM sync_state WHERE k = ?', [$key])) {
            $db->sql('UPDATE sync_state SET v = ? WHERE k = ?', [$value, $key]);
        } else {
            $db->sql('INSERT INTO sync_state (k, v) VALUES (?, ?)', [$key, $value]);
        }
    }

    /** JSON for the sync tables (unicode kept as is) */
    public static function json(mixed $v): string
    {
        return (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

namespace Phpn\Sync;

use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Model;
use Phpn\Net\FetchError;
use Phpn\Sync;
use Phpn\Web\Db;

/**
 * Hybrid logical clock: "<wall ms, 15 digits>-<counter, 6 digits>-<node>". Stamps compare as strings (strcmp) and
 * only grow: a device whose wall clock is behind still stamps its next change after every stamp it has seen,
 * so an edit made after receiving another one always wins over it, whatever the clocks say.
 */
final class Hlc
{
    public int $ms = 0;
    public int $n = 0;

    /** $clock: () => wall time in milliseconds (tests: a fake clock per device) */
    public function __construct(public string $node, public ?\Closure $clock = null)
    {
    }

    public function wall(): int
    {
        $c = $this->clock;
        return $c !== null ? (int)$c() : (int)floor(microtime(true) * 1000);
    }

    /** a new stamp, later than every stamp made or observed before */
    public function now(): string
    {
        $w = $this->wall();
        if ($w > $this->ms) {
            $this->ms = $w;
            $this->n = 0;
        } else {
            $this->n++;
        }
        return self::format($this->ms, $this->n, $this->node);
    }

    /** moves the clock past a stamp received from elsewhere */
    public function observe(string $stamp): void
    {
        [$ms, $n] = self::parse($stamp);
        if ($ms > $this->ms || ($ms === $this->ms && $n > $this->n)) {
            $this->ms = $ms;
            $this->n = $n;
        }
    }

    /** the clock as a stamp (saved between runs) */
    public function current(): string
    {
        return self::format($this->ms, $this->n, $this->node);
    }

    public function restore(string $stamp): void
    {
        if ($stamp !== '') {
            $this->observe($stamp);
        }
    }

    public static function format(int $ms, int $n, string $node): string
    {
        return sprintf('%015d-%06d-%s', $ms, $n, $node);
    }

    /** @return array{0: int, 1: int, 2: string} [ms, counter, node] */
    public static function parse(string $stamp): array
    {
        $p = explode('-', $stamp, 3);
        return [(int)$p[0], (int)($p[1] ?? 0), $p[2] ?? ''];
    }

    /** a is later than b */
    public static function after(string $a, string $b): bool
    {
        return strcmp($a, $b) > 0;
    }
}

/**
 * One synced table on one side (device or server): the shadow copy in sync_rows (values and a clock per field as of
 * the last sync) finds local changes (scan()) and decides which incoming values win (merge()).
 */
final class Replica
{
    public string $table;
    /** the table has a deleted_at column (soft deletes); otherwise deletions are kept only as shadow tombstones */
    public bool $soft = false;
    private bool $hasUpdatedAt = false;
    /** @var list<string> */
    private array $fieldList = [];
    /** server: gives the next change number (version) for a changed row */
    public ?\Closure $bump = null;

    /** $model: a Phpn\Model class or a table name; $except: columns that stay local (never sent or applied) */
    public function __construct(public Db $db, public string $model, public Hlc $hlc, public array $except = [])
    {
        $this->table = class_exists($model) && is_subclass_of($model, Model::class) ? $model::table() : $model;
    }

    /** the synced columns (all but id, uuid, updated_at and $except) plus deleted_at */
    public function fields(): array
    {
        if ($this->fieldList) {
            return $this->fieldList;
        }
        $cols = [];
        foreach ($this->db->columnInfo($this->table) as $c) {
            $cols[] = $c['name'];
        }
        if (!in_array('uuid', $cols, true)) {
            throw new \RuntimeException("sync: table {$this->table} needs a uuid column (Schema: \$t->uuid()->nullable()->unique())");
        }
        $this->soft = in_array('deleted_at', $cols, true);
        $this->hasUpdatedAt = in_array('updated_at', $cols, true);
        $out = [];
        foreach ($cols as $c) {
            if (!in_array($c, ['id', 'uuid', 'updated_at'], true) && !in_array($c, $this->except, true)) {
                $out[] = $c;
            }
        }
        if (!$this->soft) {
            $out[] = 'deleted_at';
        }
        return $this->fieldList = $out;
    }

    /** the synced values of a table row */
    private function values(array $row): array
    {
        $out = [];
        foreach ($this->fields() as $f) {
            $out[$f] = $row[$f] ?? null;
        }
        return $out;
    }

    public function find(string $uuid): ?array
    {
        return $this->db->from($this->table)->where('uuid', $uuid)->first();
    }

    /** @return array{data: array, clocks: array, version: int}|null */
    public function shadow(string $uuid): ?array
    {
        $rows = $this->db->sql('SELECT data, clocks, version FROM sync_rows WHERE tbl = ? AND uuid = ?', [$this->table, $uuid]);
        return $rows ? self::decode($rows[0]) : null;
    }

    /** @return array<string, array{data: array, clocks: array, version: int}> uuid -> shadow */
    private function shadows(): array
    {
        $out = [];
        foreach ($this->db->sql('SELECT uuid, data, clocks, version FROM sync_rows WHERE tbl = ?', [$this->table]) as $r) {
            $out[(string)$r['uuid']] = self::decode($r);
        }
        return $out;
    }

    public static function decode(array $r): array
    {
        $d = json_decode((string)$r['data'], true);
        $c = json_decode((string)$r['clocks'], true);
        return ['data' => is_array($d) ? $d : [], 'clocks' => is_array($c) ? $c : [], 'version' => (int)$r['version']];
    }

    private function saveShadow(string $uuid, array $data, array $clocks, int $version, bool $exists): void
    {
        ksort($clocks);
        if ($exists) {
            $this->db->sql('UPDATE sync_rows SET data = ?, clocks = ?, version = ? WHERE tbl = ? AND uuid = ?',
                [Sync::json($data), Sync::json($clocks), $version, $this->table, $uuid]);
        } else {
            $this->db->sql('INSERT INTO sync_rows (tbl, uuid, data, clocks, version) VALUES (?, ?, ?, ?, ?)',
                [$this->table, $uuid, Sync::json($data), Sync::json($clocks), $version]);
        }
    }

    private function nextVersion(int $current): int
    {
        $b = $this->bump;
        return $b !== null ? (int)$b() : $current;
    }

    /**
     * Local changes since the last scan: rows whose values differ from the shadow (new rows, edits, soft deletes) and
     * rows that disappeared (hard deletes -> deleted_at tombstone). Every changed field gets a new clock stamp.
     * Rows without a uuid get one. @return list<array{table: string, uuid: string, data: array, clocks: array}>
     */
    public function scan(): array
    {
        $this->fields();
        $shadows = $this->shadows();
        $seen = [];
        $changes = [];
        foreach ($this->db->from($this->table)->all() as $row) {
            $uuid = (string)($row['uuid'] ?? '');
            if ($uuid === '') {
                $uuid = Sync::uuid();
                $this->db->from($this->table)->where('id', $row['id'])->update(['uuid' => $uuid]);
            }
            $seen[$uuid] = true;
            $vals = $this->values($row);
            $sh = $shadows[$uuid] ?? null;
            $changed = [];
            foreach ($vals as $f => $v) {
                if ($sh === null || !array_key_exists($f, $sh['data']) || Sync::json($sh['data'][$f]) !== Sync::json($v)) {
                    $changed[$f] = $v;
                }
            }
            if ($changed) {
                $changes[] = $this->record($uuid, $vals, $changed, $sh);
            }
        }
        foreach ($shadows as $uuid => $sh) {
            if (!isset($seen[$uuid]) && ($sh['data']['deleted_at'] ?? null) === null) {
                // removed from the table (a hard delete): a tombstone
                $vals = $sh['data'];
                $vals['deleted_at'] = Model::freshTimestamp();
                $changes[] = $this->record((string)$uuid, $vals, ['deleted_at' => $vals['deleted_at']], $sh);
            }
        }
        return $changes;
    }

    private function record(string $uuid, array $vals, array $changed, ?array $sh): array
    {
        $stamp = $this->hlc->now();
        $clocks = $sh['clocks'] ?? [];
        $cc = [];
        foreach ($changed as $f => $v) {
            $clocks[$f] = $stamp;
            $cc[$f] = $stamp;
        }
        $this->saveShadow($uuid, $vals, $clocks, $this->nextVersion($sh['version'] ?? 0), $sh !== null);
        return ['table' => $this->table, 'uuid' => $uuid, 'data' => $changed, 'clocks' => $cc];
    }

    /**
     * Applies incoming values field by field: a value wins when its clock is later than the one this side has.
     * Equal clocks mean the value is already here (a repeated push, an own change coming back) — accepted, no write.
     * Unknown columns are ignored. @return array{accepted: list<string>, rejected: list<string>, changed: bool}
     */
    public function merge(string $uuid, array $data, array $clocks): array
    {
        $fields = $this->fields();
        $sh = $this->shadow($uuid);
        $have = $sh['clocks'] ?? [];
        $set = [];
        $accepted = [];
        $rejected = [];
        foreach ($data as $f => $v) {
            if (!is_string($f) || !in_array($f, $fields, true)) {
                continue;
            }
            $c = (string)($clocks[$f] ?? '');
            if ($c === '') {
                $rejected[] = $f;
                continue;
            }
            $this->hlc->observe($c);
            $mine = (string)($have[$f] ?? '');
            if (Hlc::after($c, $mine)) {
                $set[$f] = $v;
                $have[$f] = $c;
                $accepted[] = $f;
            } elseif ($c === $mine) {
                $accepted[] = $f;
            } else {
                $rejected[] = $f;
            }
        }
        if (!$set) {
            return ['accepted' => $accepted, 'rejected' => $rejected, 'changed' => false];
        }
        $merged = $set + ($sh['data'] ?? []);
        $vals = $this->write($uuid, $set, $merged);
        $this->saveShadow($uuid, $vals, $have, $this->nextVersion($sh['version'] ?? 0), $sh !== null);
        return ['accepted' => $accepted, 'rejected' => $rejected, 'changed' => true];
    }

    /** writes the winning values to the table; returns the row's synced values as stored */
    private function write(string $uuid, array $set, array $merged): array
    {
        $q = $this->db->from($this->table);
        $row = $this->find($uuid);
        $gone = !$this->soft && ($merged['deleted_at'] ?? null) !== null;
        if ($gone) {
            if ($row !== null) {
                $q->where('id', $row['id'])->delete();
            }
            $vals = [];
            foreach ($this->fields() as $f) {
                $vals[$f] = $merged[$f] ?? null;
            }
            return $vals;
        }
        $cols = $this->soft ? $set : array_diff_key($set, ['deleted_at' => true]);
        if ($this->hasUpdatedAt) {
            $cols['updated_at'] = Model::freshTimestamp();
        }
        if ($row !== null) {
            if ($cols) {
                $q->where('id', $row['id'])->update($cols);
            }
        } else {
            $new = ['uuid' => $uuid];
            foreach ($merged as $f => $v) {
                if ($f !== 'deleted_at' || $this->soft) {
                    $new[$f] = $v;
                }
            }
            if ($this->hasUpdatedAt) {
                $new['updated_at'] = Model::freshTimestamp();
            }
            $q->create($new);
        }
        $row = $this->find($uuid);
        return $this->values($row ?? $merged);
    }
}

/**
 * Server side of the protocol (made by Sync::serve()):
 *   GET  /sync?since=<cursor>&limit=500 -> {rows: [{table, uuid, data, clocks, version}], cursor, more}
 *   POST /sync {node, ops: [{op, table, uuid, data, clocks}]} -> {results: [{op, accepted, rejected, version, row?}], cursor}
 * Every change gets the next number of one server-wide sequence (the version); a device pulls what is after its cursor.
 * Ops are remembered by id (sync_ops), so a push repeated after a lost reply changes nothing and gets the same answer.
 */
final class Hub
{
    public Hlc $hlc;
    /** @var array<string, Replica> table -> replica */
    private array $replicas = [];
    /** @var list<string> */
    private array $models;
    private bool $ready = false;
    /** look for changes made outside sync (REST API, admin scripts) before each request */
    public bool $scanFirst = true;
    /** clocks further ahead of the server's wall clock than this (ms) are refused — a device with a broken clock */
    public int $maxDrift = 86400000;
    /** how long op ids are remembered for repeated pushes (seconds) */
    public int $keepOps = 2592000;
    public int $maxLimit = 1000;

    public function __construct(array $models, public ?Db $db = null, public ?\Closure $scope = null, public string $live = '',
                                ?\Closure $clock = null)
    {
        $this->models = $models;
        $this->hlc = new Hlc('server', $clock);
    }

    public function db(): Db
    {
        return $this->db ?? \db();
    }

    /** @return array<string, Replica> */
    public function replicas(): array
    {
        if (!$this->ready) {
            $db = $this->db();
            Sync::install($db);
            foreach ($this->models as $m) {
                $r = new Replica($db, $m, $this->hlc);
                $r->bump = fn (): int => $this->bump();
                $r->fields();
                $this->replicas[$r->table] = $r;
            }
            $this->ready = true;
        }
        return $this->replicas;
    }

    private function bump(): int
    {
        $v = (int)Sync::state($this->db(), 'version', '0') + 1;
        Sync::setState($this->db(), 'version', (string)$v);
        return $v;
    }

    public function version(): int
    {
        $this->replicas();
        return (int)Sync::state($this->db(), 'version', '0');
    }

    /** runs $fn in a transaction with the server clock loaded and saved */
    private function locked(\Closure $fn): mixed
    {
        $reps = $this->replicas();
        return Db::transaction(function (Db $db) use ($fn, $reps) {
            $this->hlc->restore(Sync::state($db, 'hlc'));
            if ($this->scanFirst) {
                foreach ($reps as $r) {
                    $r->scan();
                }
            }
            $out = $fn($db);
            Sync::setState($db, 'hlc', $this->hlc->current());
            return $out;
        }, $this->db());
    }

    /** rows changed after $since (only the scope's rows); at most $limit per page */
    public function pull(int $since, int $limit = 500, array $scope = []): array
    {
        $limit = max(1, min($limit, $this->maxLimit));
        return $this->locked(function (Db $db) use ($since, $limit, $scope): array {
            $tables = array_keys($this->replicas);
            $rows = [];
            $cursor = $since;
            // rows of other scopes are skipped but still move the cursor
            $batch = $db->sql('SELECT tbl, uuid, data, clocks, version FROM sync_rows WHERE version > ? ORDER BY version LIMIT ' . $limit, [$since]);
            foreach ($batch as $r) {
                $cursor = (int)$r['version'];
                if (!in_array((string)$r['tbl'], $tables, true)) {
                    continue;
                }
                $s = Replica::decode($r);
                if (!self::inScope($s['data'], $scope)) {
                    continue;
                }
                $rows[] = ['table' => (string)$r['tbl'], 'uuid' => (string)$r['uuid'], 'data' => $s['data'], 'clocks' => $s['clocks'],
                    'version' => $s['version']];
            }
            $more = count($batch) === $limit;
            return ['rows' => $rows, 'cursor' => $cursor, 'more' => $more];
        });
    }

    private static function inScope(array $data, array $scope): bool
    {
        foreach ($scope as $col => $v) {
            $have = $data[$col] ?? null; // a missing column is NULL (e.g. a guest's rows: ['user_id' => null])
            if ($have === null ? $v !== null : $v === null || (string)$have !== (string)$v) {
                return false;
            }
        }
        return true;
    }

    /** applies a device's changes; @param array $body {node, ops: [...]} */
    public function push(array $body, array $scope = []): array
    {
        $ops = is_array($body['ops'] ?? null) ? $body['ops'] : [];
        $changed = false;
        $result = $this->locked(function (Db $db) use ($ops, $scope, &$changed): array {
            $db->sql('DELETE FROM sync_ops WHERE at < ?', [time() - $this->keepOps]);
            $results = [];
            foreach ($ops as $op) {
                if (!is_array($op)) {
                    continue;
                }
                $id = (string)($op['op'] ?? '');
                if ($id !== '') {
                    $seen = $db->sql('SELECT result FROM sync_ops WHERE op = ?', [$id]);
                    if ($seen) {
                        $r = json_decode((string)$seen[0]['result'], true);
                        $results[] = (is_array($r) ? $r : []) + ['duplicate' => true];
                        continue;
                    }
                }
                $r = $this->apply($op, $scope);
                if ($r['changed']) {
                    $changed = true;
                }
                unset($r['changed']);
                if ($id !== '') {
                    $db->sql('INSERT INTO sync_ops (op, result, at) VALUES (?, ?, ?)', [$id, Sync::json($r), time()]);
                }
                $results[] = $r;
            }
            return ['results' => $results, 'cursor' => (int)Sync::state($db, 'version', '0')];
        });
        if ($changed && $this->live !== '') {
            \broadcast($this->live, ['type' => 'changed', 'version' => $result['cursor']]);
        }
        return $result;
    }

    private function apply(array $op, array $scope): array
    {
        $table = (string)($op['table'] ?? '');
        $uuid = (string)($op['uuid'] ?? '');
        $out = ['op' => (string)($op['op'] ?? ''), 'table' => $table, 'uuid' => $uuid, 'accepted' => [], 'rejected' => [], 'changed' => false];
        $rep = $this->replicas[$table] ?? null;
        $data = is_array($op['data'] ?? null) ? $op['data'] : [];
        $clocks = is_array($op['clocks'] ?? null) ? $op['clocks'] : [];
        if ($rep === null || $uuid === '' || strlen($uuid) > 64) {
            $out['rejected'] = array_keys($data);
            $out['error'] = 'unknown table or uuid';
            return $out;
        }
        $limit = $this->hlc->wall() + $this->maxDrift;
        foreach ($clocks as $c) {
            if (Hlc::parse((string)$c)[0] > $limit) {
                $out['rejected'] = array_keys($data);
                $out['error'] = 'clock too far ahead';
                return $out;
            }
        }
        $sh = $rep->shadow($uuid);
        foreach ($scope as $col => $v) {
            unset($data[$col], $clocks[$col]); // set by the server, not by devices
        }
        if ($sh !== null && !self::inScope($sh['data'], $scope)) {
            $out['rejected'] = array_keys($data);
            $out['error'] = 'forbidden';
            return $out;
        }
        if ($sh === null && $scope) {
            $stamp = $this->hlc->now();
            foreach ($scope as $col => $v) {
                if ($v !== null) { // NULL is the column's default already: nothing to send back to the device
                    $data[$col] = $v;
                    $clocks[$col] = $stamp;
                }
            }
        }
        // the row as it would be after the merge must pass the model's RULES
        $cls = $rep->model;
        if (class_exists($cls) && is_subclass_of($cls, Model::class) && $cls::RULES) {
            $row = $rep->find($uuid) ?? [];
            foreach ($data as $f => $v) {
                if (Hlc::after((string)($clocks[$f] ?? ''), (string)($sh['clocks'][$f] ?? ''))) {
                    $row[$f] = $v;
                }
            }
            $m = $cls::hydrate($row);
            if (!$m->validate()) {
                $out['rejected'] = array_keys($data);
                $out['error'] = 'invalid';
                $out['errors'] = $m->errors();
                return $out;
            }
        }
        $m = $rep->merge($uuid, $data, $clocks);
        $out['accepted'] = $m['accepted'];
        $out['rejected'] = $m['rejected'];
        $out['changed'] = $m['changed'];
        $s = $rep->shadow($uuid);
        $out['version'] = $s['version'] ?? 0;
        if ($m['rejected'] && $s !== null) {
            $out['row'] = ['data' => $s['data'], 'clocks' => $s['clocks']]; // the winning values, for the device to take
        }
        return $out;
    }

    public function handlePull(Request $r): Response
    {
        $scope = $this->scopeOf($r);
        return Response::json($this->pull((int)$r->query('since', 0), (int)$r->query('limit', 500), $scope));
    }

    public function handlePush(Request $r): Response
    {
        $scope = $this->scopeOf($r);
        $body = $r->json();
        if (!is_array($body)) {
            throw new HttpError('Expected a JSON body {"ops": [...]}', 400);
        }
        return Response::json($this->push($body, $scope));
    }

    private function scopeOf(Request $r): array
    {
        $f = $this->scope;
        return $f !== null ? (array)$f($r) : [];
    }
}

/**
 * Device side: local changes go to an outbox (sync_outbox), a cycle pushes them and pulls what changed on the server
 * after the saved cursor. sync() blocks; start() runs in the background (http()->async()) and retries with backoff.
 */
final class Client
{
    public Hlc $hlc;
    public ?\Phpn\Net\Client $http = null;
    private ?\Closure $transport = null;
    /** @var array<string, Replica> */
    private array $replicas = [];
    /** @var list<string> */
    private array $models;
    private bool $ready = false;
    private string $key = '';

    /** a background cycle is running */
    public bool $syncing = false;
    /** the result of the last finished cycle: ['sent' => n, 'received' => n, 'rejected' => n] */
    public array $last = [];
    /** the last error message ('' after a successful cycle) and whether it was a network failure */
    public string $error = '';
    public bool $offline = false;
    /** consecutive failed cycles; the next try waits retryBase * 2^(failures-1) seconds (at most retryMax) */
    public int $failures = 0;
    public float $retryBase = 1.0;
    public float $retryMax = 60.0;
    /** when the next retry is due (microtime), 0 — none */
    public float $retryAt = 0;
    /** periodic sync interval (seconds), 0 — off (see every()) */
    public float $interval = 0;
    /** when the last cycle started / finished successfully (microtime) */
    public float $startedAt = 0;
    public float $syncedAt = 0;
    /** ops per push request, rows per pull page */
    public int $batch = 200;
    private bool $again = false;
    private bool $ticking = false;
    private array $run = [];
    /** @var list<\Closure> */
    private array $onSynced = [];
    /** @var list<\Closure> */
    private array $onError = [];

    /**
     * $server: base URL ('https://api.example.com'), an http() client, or a transport for tests:
     *   fn (string $method, string $path, array $query, ?array $body): array  — throws FetchError(…, 0) when offline.
     * $db: the local database (default db()); $clock: () => ms (tests); $node: this device's id (default: random, saved).
     */
    public function __construct(string|\Phpn\Net\Client|\Closure $server, array $models, public string $path = '/sync',
                                public ?Db $db = null, ?\Closure $clock = null, string $node = '', public array $except = [])
    {
        $this->setServer($server);
        $this->models = $models;
        $this->hlc = new Hlc($node, $clock);
    }

    /** points the device at another server (each server keeps its own cursor; the outbox goes to whichever is set) */
    public function setServer(string|\Phpn\Net\Client|\Closure $server): static
    {
        $this->transport = null;
        $this->http = null;
        if ($server instanceof \Closure) {
            $this->transport = $server;
            $this->key = $this->path;
        } elseif ($server instanceof \Phpn\Net\Client) {
            $this->http = $server;
            $this->key = $server->base . $this->path;
        } else {
            $this->http = \Phpn\Net\Client::for($server);
            $this->key = $server . $this->path;
        }
        return $this;
    }

    public function db(): Db
    {
        return $this->db ?? \db();
    }

    /** @return array<string, Replica> */
    private function replicas(): array
    {
        if (!$this->ready) {
            $db = $this->db();
            Sync::install($db);
            if ($this->hlc->node === '') {
                $node = Sync::state($db, 'node');
                if ($node === '') {
                    $node = substr(str_replace('-', '', Sync::uuid()), 0, 12);
                    Sync::setState($db, 'node', $node);
                }
                $this->hlc->node = $node;
            }
            $this->hlc->restore(Sync::state($db, 'hlc'));
            foreach ($this->models as $m) {
                $r = new Replica($db, $m, $this->hlc, $this->except);
                $r->fields();
                $this->replicas[$r->table] = $r;
            }
            $this->ready = true;
        }
        return $this->replicas;
    }

    public function node(): string
    {
        $this->replicas();
        return $this->hlc->node;
    }

    /** records local changes into the outbox; returns how many rows changed */
    public function scan(): int
    {
        $db = $this->db();
        $n = 0;
        foreach ($this->replicas() as $r) {
            foreach ($r->scan() as $c) {
                $seq = (int)Sync::state($db, 'seq', '0') + 1;
                Sync::setState($db, 'seq', (string)$seq);
                $db->sql('INSERT INTO sync_outbox (seq, tbl, uuid, data, clocks) VALUES (?, ?, ?, ?, ?)',
                    [$seq, $c['table'], $c['uuid'], Sync::json($c['data']), Sync::json($c['clocks'])]);
                $n++;
            }
        }
        if ($n > 0) {
            Sync::setState($db, 'hlc', $this->hlc->current());
        }
        return $n;
    }

    /** changes waiting to be pushed */
    public function pending(): int
    {
        $this->replicas();
        return (int)($this->db()->sql('SELECT COUNT(*) AS n FROM sync_outbox')[0]['n'] ?? 0);
    }

    /** the server version this device has pulled up to */
    public function cursor(): int
    {
        $this->replicas();
        return (int)Sync::state($this->db(), "cursor:{$this->key}", '0');
    }

    /** the outbox as push ops (oldest first) */
    private function outbox(): array
    {
        $ops = [];
        foreach ($this->db()->sql('SELECT seq, tbl, uuid, data, clocks FROM sync_outbox ORDER BY seq LIMIT ' . $this->batch) as $r) {
            $ops[] = ['op' => $this->hlc->node . ':' . (int)$r['seq'], 'seq' => (int)$r['seq'], 'table' => (string)$r['tbl'],
                'uuid' => (string)$r['uuid'], 'data' => json_decode((string)$r['data'], true) ?? [],
                'clocks' => json_decode((string)$r['clocks'], true) ?? []];
        }
        return $ops;
    }

    private function pushBody(array $ops): array
    {
        $out = [];
        foreach ($ops as $op) {
            unset($op['seq']);
            $out[] = $op;
        }
        return ['node' => $this->hlc->node, 'ops' => $out];
    }

    /** the server answered a push: the sent ops leave the outbox; rejected fields take the server's winning values */
    private function pushed(array $ops, array $res): void
    {
        $db = $this->db();
        $max = 0;
        foreach ($ops as $op) {
            $max = max($max, (int)$op['seq']);
        }
        $db->sql('DELETE FROM sync_outbox WHERE seq <= ?', [$max]);
        $this->run['sent'] += count($ops);
        foreach ((array)($res['results'] ?? []) as $r) {
            if (!is_array($r) || !($r['rejected'] ?? [])) {
                continue;
            }
            $this->run['rejected'] += count((array)$r['rejected']);
            $rep = $this->replicas[(string)($r['table'] ?? '')] ?? null;
            $row = $r['row'] ?? null;
            if ($rep !== null && is_array($row)) {
                $m = $rep->merge((string)$r['uuid'], (array)($row['data'] ?? []), (array)($row['clocks'] ?? []));
                if ($m['changed']) {
                    $this->run['received']++;
                }
            }
        }
        Sync::setState($db, 'hlc', $this->hlc->current());
    }

    /** a pull page arrived; returns whether more pages follow */
    private function pulled(array $res): bool
    {
        $db = $this->db();
        $before = $this->cursor();
        // edits made while the request was in flight are recorded first, so the merge compares against them
        if ($this->scan() > 0) {
            $this->again = true;
        }
        foreach ((array)($res['rows'] ?? []) as $row) {
            $rep = is_array($row) ? $this->replicas[(string)($row['table'] ?? '')] ?? null : null;
            if ($rep === null) {
                continue;
            }
            $m = $rep->merge((string)$row['uuid'], (array)($row['data'] ?? []), (array)($row['clocks'] ?? []));
            if ($m['changed']) {
                $this->run['received']++;
            }
        }
        if (isset($res['cursor'])) {
            Sync::setState($db, "cursor:{$this->key}", (string)(int)$res['cursor']);
        }
        Sync::setState($db, 'hlc', $this->hlc->current());
        return (bool)($res['more'] ?? false) && (int)($res['cursor'] ?? 0) > $before;
    }

    private function call(string $method, array $query, ?array $body): array
    {
        $t = $this->transport;
        if ($t !== null) {
            $r = $t($method, $this->path, $query, $body);
        } elseif ($method === 'GET') {
            $r = $this->http->get($this->path, $query);
        } else {
            $r = $this->http->post($this->path, $body);
        }
        return is_array($r) ? $r : [];
    }

    /**
     * One blocking cycle: scan, push the outbox, pull until up to date.
     * @return array{sent: int, received: int, rejected: int}  Throws FetchError (and schedules a retry) on failure.
     */
    public function sync(): array
    {
        $this->begin();
        try {
            $this->scan();
            while ($ops = $this->outbox()) {
                $this->pushed($ops, $this->call('POST', [], $this->pushBody($ops)));
                if (count($ops) < $this->batch) {
                    break;
                }
            }
            do {
                $more = $this->pulled($this->call('GET', ['since' => $this->cursor(), 'limit' => $this->batch], null));
            } while ($more);
        } catch (\Throwable $e) {
            $this->fail($e);
            throw $e;
        }
        $this->succeed();
        return $this->last;
    }

    /**
     * A background cycle (non-blocking with an http() server; a transport closure runs it at once).
     * Returns false when one is already running — it runs again right after that one.
     */
    public function start(): bool
    {
        if ($this->syncing) {
            $this->again = true;
            return false;
        }
        $this->syncing = true;
        $this->again = false;
        if ($this->http === null) {
            try {
                $this->sync();
            } catch (\Throwable $e) {
            }
            $this->syncing = false;
            $this->notify();
            return true;
        }
        $this->begin();
        try {
            $this->scan();
        } catch (\Throwable $e) {
            $this->fail($e);
            $this->syncing = false;
            $this->notify();
            return true;
        }
        $this->pushAsync();
        return true;
    }

    private function pushAsync(): void
    {
        $ops = $this->outbox();
        if (!$ops) {
            $this->pullAsync();
            return;
        }
        $this->http->async()->post($this->path, $this->pushBody($ops))
            ->then(function ($res) use ($ops) {
                try {
                    $this->pushed($ops, is_array($res) ? $res : []);
                } catch (\Throwable $e) {
                    $this->stopped($e);
                    return;
                }
                if (count($ops) >= $this->batch) {
                    $this->pushAsync();
                } else {
                    $this->pullAsync();
                }
            })
            ->catch(function (\Throwable $e) {
                $this->stopped($e);
            });
    }

    private function pullAsync(): void
    {
        $this->http->async()->get($this->path, ['since' => $this->cursor(), 'limit' => $this->batch])
            ->then(function ($res) {
                try {
                    $more = $this->pulled(is_array($res) ? $res : []);
                } catch (\Throwable $e) {
                    $this->stopped($e);
                    return;
                }
                if ($more) {
                    $this->pullAsync();
                    return;
                }
                $this->succeed();
                $this->syncing = false;
                $this->notify();
                if ($this->again) {
                    $this->start();
                }
            })
            ->catch(function (\Throwable $e) {
                $this->stopped($e);
            });
    }

    private function stopped(\Throwable $e): void
    {
        $this->fail($e);
        $this->syncing = false;
        $this->notify();
    }

    private function begin(): void
    {
        $this->replicas();
        $this->run = ['sent' => 0, 'received' => 0, 'rejected' => 0];
        $this->startedAt = microtime(true);
    }

    private function succeed(): void
    {
        $this->last = $this->run;
        $this->error = '';
        $this->offline = false;
        $this->failures = 0;
        $this->retryAt = 0;
        $this->syncedAt = microtime(true);
    }

    private function fail(\Throwable $e): void
    {
        $this->error = $e->getMessage();
        $this->offline = $e instanceof FetchError && $e->offline();
        $this->failures++;
        $this->retryAt = microtime(true) + $this->backoff();
    }

    /** seconds before the next retry after the current number of failures */
    public function backoff(): float
    {
        if ($this->failures <= 0) {
            return 0.0;
        }
        return min($this->retryMax, $this->retryBase * (2 ** min(30, $this->failures - 1)));
    }

    private function notify(): void
    {
        $fns = $this->error === '' ? $this->onSynced : $this->onError;
        foreach ($fns as $f) {
            $f($this->error === '' ? $this->last : $this->error);
        }
    }

    /** after each successful background cycle: fn (array $result) */
    public function onSynced(\Closure $fn): static
    {
        $this->onSynced[] = $fn;
        return $this;
    }

    /** after each failed background cycle: fn (string $message) — a retry is already scheduled */
    public function onError(\Closure $fn): static
    {
        $this->onError[] = $fn;
        return $this;
    }

    /** local data changed: record it now (its clock is the edit time) and push in the background */
    public function changed(): bool
    {
        $this->replicas();
        $this->scan();
        return $this->start();
    }

    /** the network is back (or the server said hello): forget the backoff and sync */
    public function online(): bool
    {
        $this->failures = 0;
        $this->retryAt = 0;
        return $this->start();
    }

    /**
     * Periodic sync every $seconds (0 — only retries after failures), driven by the event loop (the UI loop, or
     * PhpnLoop::run() in console programs). Failed cycles retry with exponential backoff either way.
     */
    public function every(float $seconds): static
    {
        $this->interval = $seconds;
        if (!$this->ticking) {
            $this->ticking = true;
            \PhpnLoop::$tasks[] = fn (): bool => $this->tick();
        }
        return $this;
    }

    /** one loop pass: starts a cycle when a retry or the periodic sync is due */
    public function tick(?float $now = null): bool
    {
        if ($this->syncing) {
            return false;
        }
        $now ??= microtime(true);
        $due = ($this->retryAt > 0 && $now >= $this->retryAt)
            || ($this->interval > 0 && $this->retryAt == 0 && $now - max($this->startedAt, $this->syncedAt) >= $this->interval);
        if ($due) {
            $this->start();
        }
        return false;
    }

    /**
     * Live updates: a WebSocket message from the server ({"type": "changed"}, or created / updated / deleted) starts a
     * cycle; (re)connecting counts as the network coming back.
     */
    public function listen(\Phpn\Net\Ws $ws): static
    {
        $ws->on(function ($m) {
            if (is_array($m) && in_array($m['type'] ?? '', ['changed', 'created', 'updated', 'deleted'], true)) {
                if (($m['type'] ?? '') === 'changed' && (int)($m['version'] ?? 0) > 0 && (int)$m['version'] <= $this->cursor()) {
                    return; // already have it
                }
                $this->start();
            }
        });
        $ws->onOpen(function () {
            $this->online();
        });
        return $this;
    }
}
