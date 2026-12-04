<?php

namespace App\Stores;

use App\Models\Task;
use Phpn\Net\FetchError;
use Phpn\Net\Ws;
use Phpn\Store;

/** App state: data in SQLite (db()), server sync via http(), live updates via ws() */
class TaskStore extends Store
{
    /** @var list<Task> */
    public array $tasks = [];
    public string $filter = 'all';
    public string $server = 'http://127.0.0.1:8080';
    public string $syncedAt = '';
    public bool $live = false;
    private ?Ws $ws = null;

    public function __construct()
    {
        $this->load();
    }

    public function load(): void
    {
        $this->tasks = Task::latest()->get();
    }

    /** form data: ['title' => ..., 'priority' => ..., 'due' => ...] */
    public function add(array $data): void
    {
        Task::create(title: $data['title'], priority: $data['priority'] ?? 'normal', due: $data['due'] ?? '');
        $this->load();
        toast(t('toast.added', title: $data['title']));
    }

    public function toggle(int $id): void
    {
        $task = $this->find($id);
        $task->update(done: !$task->done);
        $this->load();
    }

    public function remove(int $id): void
    {
        $this->find($id)?->delete();
        $this->load();
        toast(t('toast.deleted'));
    }

    public function clearDone(): void
    {
        Task::where('done', true)->delete();
        $this->load();
    }

    /** merge with the server list: missing tasks are copied both ways */
    public function sync(): string
    {
        $api = http($this->server);
        $remote = $api->get('/api/tasks', cache: true);
        if ($api->offline) {
            return t('sync.offline', n: count($remote));
        }
        $remoteTitles = array_column($remote, 'title');
        $sent = 0;
        foreach ($this->tasks as $task) {
            if (!in_array($task->title, $remoteTitles, true)) {
                $api->post('/api/tasks', ['title' => $task->title, 'priority' => $task->priority, 'due' => $task->due]);
                $sent++;
            }
        }
        $localTitles = array_map(fn ($task) => $task->title, $this->tasks);
        $received = 0;
        foreach ($remote as $row) {
            if (!in_array($row['title'], $localTitles, true)) {
                Task::create(title: $row['title'], done: $row['done'], priority: $row['priority'] ?? 'normal', due: $row['due'] ?? '');
                $received++;
            }
        }
        $this->load();
        $this->syncedAt = date('H:i');
        return t('sync.done', sent: $sent, received: $received);
    }

    /** WebSocket: sync right away when the server reports a change */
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
            toast("Server: {$event['type']}");
            try {
                $this->sync();
            } catch (FetchError $e) {
            }
        });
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
