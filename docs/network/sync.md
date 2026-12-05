# Offline-first sync

`Phpn\Sync` keeps the rows of one or more models identical on every device and the server. Each device works on
its local SQLite database and keeps working without a network. Changes are recorded locally and pushed when the server
is reachable, and changes from other devices are pulled. When two devices edit the same row, the conflict is resolved
**per field**: the later write wins, and "later" is decided by a hybrid logical clock, so a wrong device clock does
not reorder edits.

```php
// server.php
Sync::serve($server, Task::class, '/api/sync', live: '/live');

// app (a store)
$sync = Sync::client('https://api.example.com', [Task::class], '/api/sync');
$sync->every(60)->start();                 // in the background: now, every minute, and retries with backoff
$sync->listen(ws('wss://api.example.com/live'));   // the server's "changed" ping starts a sync at once
// after a local write:
Task::create(title: 'Buy milk');
$sync->changed();                          // record the change now and push it in the background
// pull to refresh (blocking):
$r = $sync->sync();                        // ['sent' => 1, 'received' => 2, 'rejected' => 0]
```

`examples/tasks` uses it end to end: `app/Stores/TaskStore.php` (app), `server.php` (`/api/sync`) and
`tests/SyncTest.php`.

## Making a model syncable

The table needs a `uuid` column: the id that all devices agree on. The auto-increment `id` stays local, so it is
different on each device. To make deletions sync, give the table a `deleted_at` column and turn on soft deletes:

```php
// database/migrations/..._add_sync_columns_to_tasks_table.php
Schema::table('tasks', function (Blueprint $t) {
    $t->uuid()->nullable()->unique();
    $t->timestamp('updated_at')->nullable();
    $t->softDeletes();
});

class Task extends Model
{
    const SOFT_DELETES = true;          // delete() sets deleted_at: a tombstone that syncs
    public ?int $updated_at = null;
    public ?int $deleted_at = null;
    // ...
}
```

You do not need to set `uuid` yourself. Rows without one get a random UUID v4 the first time sync sees them.

Synced fields are all columns except `id`, `uuid` and `updated_at` (local bookkeeping), plus any columns passed in
`except:` (`new Client(..., except: ['draft'])`). `deleted_at` is synced like any other field. Without soft deletes,
a hard `delete()` also syncs: the row is removed everywhere, and the tombstone is kept only in the sync tables.

No model hooks are needed. Sync finds changes by comparing each row with its *shadow*, the copy stored at the last
sync. This catches creates, edits, soft and hard deletes, and bulk updates (`Task::where(...)->update(...)`), even
ones made with raw SQL. A change is stamped when it is found, so call `$sync->changed()` (or `scan()`) right after
local writes to stamp it with the time of the edit. `start()` and `sync()` scan too.

## Protocol

```text
 device (SQLite)                                        server
 ───────────────                                        ──────
 tasks ──scan()──► sync_rows (shadow: values + a clock per field)
                   sync_outbox (seq, uuid, changed fields + clocks)
                        │
                        │  POST /sync  {node, ops: [{op: "node:seq", table, uuid, data, clocks}]}
                        └──────────────────────────────────────────►  per op:
                                                                        seen op id? → the stored answer (idempotent)
                                                                        per field: incoming clock > stored clock? → write
                                                                        a changed row gets version = ++sequence
                           {results: [{op, accepted, rejected, version, row?}], cursor}
                        ◄──────────────────────────────────────────┘   (ws "changed" ping to the other devices)
 outbox rows ≤ seq removed; rejected fields take `row` (the server's winning values)
                        │
                        │  GET /sync?since=<cursor>&limit=200
                        └──────────────────────────────────────────►  rows with version > cursor (in scope)
                           {rows: [{table, uuid, data, clocks, version}], cursor, more}
                        ◄──────────────────────────────────────────┘
 scan() first (edits made meanwhile), then merge each row field by field; save the cursor; repeat while more
```

- **Cursor:** the server numbers every change from one sequence (`version`). A device stores the highest version it
  has pulled (per server) and asks only for what came after it. A pulled page can include the device's own changes
  coming back. Their clocks are equal to the ones it already has, so nothing is written.
- **Field-level last writer wins:** each field of each row has a clock stamp. An incoming value replaces the local
  one only when its stamp is later. Two devices that edit *different* fields of a task offline both keep their edits.
  When they edit the *same* field, the later edit wins on every device, whichever push reaches the server first.
- **Deletions:** `deleted_at` is a field with its own clock. A deletion wins over every older edit. Edits to other
  fields made after the deletion (by a device that had not seen it yet) do not bring the row back. Only a newer
  write of `deleted_at` itself does, for example `restore()`, which sets it to `null`.
- **Idempotent pushes:** an op id is `<node>:<outbox seq>`. The server remembers the answer for each op id in
  `sync_ops` for 30 days, so a push that is repeated after a lost reply changes nothing. It gets the same answer
  plus `"duplicate": true`. The merge is idempotent anyway: equal clocks are accepted with no write.
- **Hybrid logical clock (HLC):** a stamp is `<wall ms>-<counter>-<node>`, for example
  `001700000001000-000002-phone`. Stamps compare as strings. A device's clock only moves forward, and it moves past
  every stamp the device receives. So an edit made *after seeing* another edit always gets a later stamp, even on a
  phone whose clock is an hour behind. The node id settles exact ties the same way everywhere. The server refuses
  ops stamped more than a day ahead of its own clock (`$hub->maxDrift`): a phone set to the year 2040 would
  otherwise win every conflict.
- **Validation:** before writing, the server checks the merged row against the model's `RULES`. An invalid op is
  rejected with `error: "invalid"` and the field errors.
- **Changes outside sync:** before each request, the server scans its own tables in the same way, so rows created
  or edited through the REST API or an admin script get a uuid and a version and reach the devices. Turn this off
  with `$hub->scanFirst = false` when every write goes through sync.

## Server

```php
$hub = Sync::serve($server, [Task::class, Project::class], '/sync',
    scope: fn (Request $r): array => ['user_id' => auth()->id()],   // optional
    live: '/live');                                                 // optional: ws ping after changes
```

| Parameter | Meaning |
|---|---|
| `$models` | model classes (or table names) served by this endpoint |
| `$path` | `GET $path` pulls, `POST $path` pushes (inside a `group()` it gets the group prefix) |
| `scope` | `fn (Request $r): array` with column => value pairs. Pull returns only matching rows. Push writes these values on new rows, ignores them in incoming data, and refuses ops for rows outside the scope (`error: "forbidden"`). Throw `HttpError` (for example 401) to refuse the request |
| `live` | a WebSocket path (`$server->ws('/live')`) that gets `{"type": "changed", "version": N}` after a push that changed something |
| `db` | the connection (default `db()`) |

`Sync::serve()` returns the `Hub`. `$hub->pull($since, $limit, $scope)` and `$hub->push($body, $scope)` can also be
called directly, for example from tests or your own controller.

## Device

`new Phpn\Sync\Client($server, $models, $path = '/sync', db: null, clock: null, node: '', except: [])`, or
`Sync::client($url, $models, $path)`.

| Method / property | Meaning |
|---|---|
| `sync()` | one blocking cycle: scan, push the outbox, pull all pages. Returns `['sent', 'received', 'rejected']`. Throws `FetchError` (offline: `status 0`) and schedules a retry |
| `start()` | the same cycle in the background (`http()->async()`). Returns `false` if a cycle is already running; another one then follows it |
| `changed()` | `scan()` + `start()`: call it after local writes |
| `scan()` | record local changes into the outbox now (returns how many rows changed) |
| `every($seconds)` | periodic sync, driven by the event loop (the UI loop, or `PhpnLoop::run()`). Retries after failures also run from here |
| `listen($ws)` | a `changed` (or `created` / `updated` / `deleted`) message starts a cycle, and so does a (re)connect |
| `online()` | the network is back: clear the backoff and start a cycle |
| `onSynced(fn (array $r))`, `onError(fn (string $msg))` | callbacks after each background cycle |
| `pending()` | changes waiting in the outbox |
| `cursor()` | the server version pulled so far |
| `syncing`, `last`, `error`, `offline`, `failures`, `retryAt` | state for the UI |
| `retryBase`, `retryMax` | backoff after `n` failures: `retryBase · 2^(n-1)` seconds, at most `retryMax` (1 s … 60 s) |
| `setServer($url)` | switch servers (the cursor is kept per server) |

`$server` can also be a closure `fn (string $method, string $path, array $query, ?array $body): array`. This is how
tests connect devices to an in-process server (see `tests/cases/56_sync/test.php`): throw `new FetchError('…', 0)`
from it to simulate no network.

A store that holds models in memory should reload them in `onSynced`, because a pull may have changed rows. For
writes, load the model fresh (`Task::find($id)`), since `save()` writes every column.

## Storage

Sync keeps its state in four tables in the same database. They are created on first use:

| Table | Side | Contents |
|---|---|---|
| `sync_rows` | both | the shadow: per (table, uuid) the synced values, a clock per field and (server) the version |
| `sync_outbox` | device | changes not yet acknowledged by the server |
| `sync_ops` | server | answers to recent op ids (repeated pushes) |
| `sync_state` | both | node id, clock, cursor per server, outbox sequence, server version |

Every request scans the whole table on both sides. This suits app-sized data, up to tens of thousands of rows per
user.
