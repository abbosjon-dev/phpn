<?php

namespace App\Stores;

use Phpn\Store;

/** Data for the Lists tab: a long list (virtual), favorites, swipe to delete, pull to refresh */
class GalleryStore extends Store
{
    public const NAMES = ['Apple', 'Banana', 'Cherry', 'Date', 'Elderberry', 'Fig', 'Grape', 'Kiwi', 'Lemon', 'Mango', 'Orange', 'Pear'];
    public const COLORS = ['#EF4444', '#F59E0B', '#10B981', '#0EA5E9', '#6366F1', '#EC4899'];

    /** @var list<array{id: int, name: string, color: string, fav: bool}> */
    public array $items = [];
    public string $filter = 'all';
    public int $refreshed = 0;
    /** what the user did, newest last ('pressed: primary', 'fruit: "kiwi"' ...) — read by tests/UiTest.php */
    public array $events = [];
    private int $next = 1;

    public function __construct(int $count = 1000)
    {
        for ($i = 0; $i < $count; $i++) {
            $this->items[] = $this->make();
        }
    }

    private function make(): array
    {
        $id = $this->next++;
        return [
            'id' => $id,
            'name' => self::NAMES[($id - 1) % count(self::NAMES)] . ' #' . $id,
            'color' => self::COLORS[($id - 1) % count(self::COLORS)],
            'fav' => $id % 7 === 0,
        ];
    }

    public function event(string $what): void
    {
        $this->events[] = $what;
    }

    /** the list shown: all items or the favorites */
    public function visible(): array
    {
        if ($this->filter === 'fav') {
            return array_values(array_filter($this->items, fn ($it) => $it['fav']));
        }
        return $this->items;
    }

    public function find(int $id): ?array
    {
        foreach ($this->items as $it) {
            if ($it['id'] === $id) {
                return $it;
            }
        }
        return null;
    }

    public function favorites(): int
    {
        return count(array_filter($this->items, fn ($it) => $it['fav']));
    }

    public function toggle(int $id): void
    {
        foreach ($this->items as $i => $it) {
            if ($it['id'] === $id) {
                $this->items[$i]['fav'] = !$it['fav'];
            }
        }
    }

    public function remove(int $id): void
    {
        $this->items = array_values(array_filter($this->items, fn ($it) => $it['id'] !== $id));
    }

    /** pull to refresh: three new items on top; returns how many were added */
    public function refresh(): int
    {
        $new = [$this->make(), $this->make(), $this->make()];
        $this->items = array_merge(array_reverse($new), $this->items);
        $this->refreshed++;
        return count($new);
    }
}
