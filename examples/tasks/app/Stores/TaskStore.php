<?php

namespace App\Stores;

use App\Models\Task;
use Phpn\Net\FetchError;
use Phpn\Net\Ws;
use Phpn\Store;
use Phpn\Sync;
use Phpn\Sync\Client as SyncClient;

/**
 * App state: data in SQLite (db()), offline-first sync with the server (Phpn\Sync: /api/sync), live updates via ws().
 * Every local change is recorded at once and pushed in the background; offline, it waits in the outbox and goes out
 * on the next successful sync (retries with backoff, every minute, on a server ping, or pull to refresh).
 */
class TaskStore extends Store
{
    /** @var list<Task> */
    public array $tasks = [];
    public string $filter = 'all';
    public string $server = 'http://127.0.0.1:8080';
    public string $syncedAt = '';
    public bool $live = false;
    /** sync in the background after every change, every minute and when the app starts */
    public bool $autoSync = true;
    /** startSync(): in progress / the last result message */
    public bool $syncing = false;
    public string $syncResult = '';
    private ?Ws $ws = null;
    private ?SyncClient $sync = null;
    private string $syncServer = '';
    /** ids of the tasks a "due today" notification was shown for (this run of the app) */
    private array $reminded = [];

    public function __construct()
    {
        $this->load();
        if ($this->autoSync) {
            $this->engine()->every(60)->start();
        }
    }

    public function load(): void
    {
        $this->tasks = Task::latest()->get()->all();
        $this->remindDue();
    }

    /** a local notification (notify(): Android, iOS, web, desktop) for each open task due today — once per task */
    private function remindDue(): void
    {
        $today = date('Y-m-d');
        foreach ($this->tasks as $task) {
            if (!$task->done && $task->due === $today && !isset($this->reminded[$task->id])) {
                $this->reminded[$task->id] = true;
                notify(t('reminder.title'), $task->title, $task->id);
            }
        }
    }

    /** the sync client for the current server address (Settings can change it) */
    public function engine(): SyncClient
    {
        if ($this->sync === null) {
            $this->sync = Sync::client($this->server, [Task::class], '/api/sync')
                ->onSynced(function (array $r) {
                    $this->synced($r);
                })
                ->onError(function (string $message) {
                    $this->syncing = false;
                    $this->syncResult = $this->sync->offline ? t('sync.unreachable') : t('sync.error', message: $message);
                    $this->notify();
                });
            $this->syncServer = $this->server;
        } elseif ($this->syncServer !== $this->server) {
            $this->sync->setServer($this->server);
            $this->syncServer = $this->server;
        }
        return $this->sync;
    }

    private function synced(array $r): void
    {
        $this->load();
        $this->syncing = false;
        $this->syncedAt = date('H:i');
        $this->syncResult = t('sync.done', sent: $r['sent'], received: $r['received']);
        $this->notify();
    }

    /** after a local write: reload the list, record the change (stamped now) and push it in the background */
    private function changed(): void
    {
        $this->load();
        if ($this->autoSync) {
            $this->engine()->changed();
        }
    }

    /** form data: ['title' => ..., 'priority' => ..., 'due' => ...] */
    public function add(array $data): void
    {
        Task::create(title: $data['title'], priority: $data['priority'] ?? 'normal', due: $data['due'] ?? '');
        $this->changed();
        toast(t('toast.added', title: $data['title']));
    }

    public function toggle(int $id): void
    {
        $task = Task::find($id); // fresh from the database: a background sync may have changed it
        $task?->update(done: !$task->done);
        $this->changed();
    }

    /** due date: 'Y-m-d', or null / '' — none */
    public function setDue(int $id, ?string $due): void
    {
        Task::find($id)?->update(due: (string)$due);
        $this->changed();
    }

    public function remove(int $id): void
    {
        Task::find($id)?->delete(); // soft delete: the deletion syncs to the other devices
        $this->changed();
        toast(t('toast.deleted'));
    }

    public function clearDone(): void
    {
        Task::where('done', true)->delete();
        $this->changed();
    }

    /** one blocking sync cycle (pull to refresh): push the outbox, pull what changed; returns a message */
    public function sync(): string
    {
        try {
            $r = $this->engine()->sync();
        } catch (FetchError $e) {
            if ($e->offline()) {
                return t('sync.offline', n: $this->engine()->pending());
            }
            throw $e;
        }
        $this->load();
        $this->syncedAt = date('H:i');
        return t('sync.done', sent: $r['sent'], received: $r['received']);
    }

    /** sync() without freezing the screen: runs in the background, the result goes to $syncResult */
    public function startSync(): void
    {
        if ($this->syncing) {
            return;
        }
        $this->syncing = true;
        $this->engine()->online(); // forget the retry backoff: the user asked now
    }

    /** WebSocket: the server pings after every change, the sync client pulls right away */
    public function setLive(bool $on): void
    {
        $this->live = $on;
        if (!$on) {
            $this->ws?->close();
            $this->ws = null;
            return;
        }
        $url = preg_replace('#^http#', 'ws', $this->server) . '/live';
        $this->ws = ws($url)->on(function ($event) {
            if (is_array($event) && ($event['type'] ?? '') !== 'changed') {
                toast("Server: {$event['type']}");
            }
        });
        $this->engine()->listen($this->ws);
    }

    public function connected(): bool
    {
        return $this->ws?->connected ?? false;
    }

    public function find(int $id): ?Task
    {
        return first($this->tasks, fn ($task) => $task->id === $id);
    }

    public function visible(): array
    {
        return match ($this->filter) {
            'active' => filter($this->tasks, fn ($task) => !$task->done),
            'done' => filter($this->tasks, fn ($task) => $task->done),
            default => $this->tasks,
        };
    }

    public function remaining(): int
    {
        return count(filter($this->tasks, fn ($task) => !$task->done));
    }

    public function progress(): float
    {
        return $this->tasks ? 1 - $this->remaining() / count($this->tasks) : 0.0;
    }
}
