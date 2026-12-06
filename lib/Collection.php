<?php
// Phpn\Collection — a list (or map) of items with chainable helpers; what model queries return:
//
//   $posts = Post::where('published', true)->get();           // Collection of Post
//   $posts->pluck('title');  $posts->keyBy('id');  $posts->groupBy('author_id');  $posts->sum('views');
//   $posts->filter(fn (Post $p) => $p->views > 10)->sortByDesc('views')->take(3)->map(fn (Post $p) => $p->title)->all();
//   count($posts);  $posts[0];  foreach ($posts as $p) { ... }  json_encode($posts);   // works like an array
//   $posts->load('comments');  $posts->loadMissing('author');  $posts->modelKeys();     // model helpers
//
// Collection::make([1, 2, 3]) (or collect([1, 2, 3])) wraps any array. Methods return new collections; the original
// is not changed (except push(), put(), forget(), transform()). ->all() is the plain PHP array.

namespace Phpn;

class Collection implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @param array<array-key, mixed> $items */
    public function __construct(protected array $items = [])
    {
    }

    /** a collection of $items (an array, a Collection or any iterable) */
    public static function make(mixed $items = []): static
    {
        return new static(self::arrayOf($items));
    }

    /** $n items made by $fn(1), $fn(2) ... (no $fn: the numbers 1..$n) */
    public static function times(int $n, ?\Closure $fn = null): static
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = $fn !== null ? $fn($i) : $i;
        }
        return new static($out);
    }

    private static function arrayOf(mixed $items): array
    {
        if (is_array($items)) {
            return $items;
        }
        if ($items instanceof Collection) {
            return $items->all();
        }
        if ($items instanceof \Traversable) {
            return iterator_to_array($items);
        }
        return $items === null ? [] : [$items];
    }

    /**
     * a value of $item by key: an array key, an object property, a model attribute / accessor / relation;
     * 'author.name' goes deeper; a Closure is called with the item
     */
    public static function dataGet(mixed $item, mixed $key, mixed $default = null): mixed
    {
        if ($key === null) {
            return $item;
        }
        if ($key instanceof \Closure) {
            return $key($item);
        }
        foreach (explode('.', (string)$key) as $seg) {
            if (is_array($item)) {
                if (!array_key_exists($seg, $item)) {
                    return $default;
                }
                $item = $item[$seg];
            } elseif ($item instanceof Collection) {
                if (!$item->has($seg)) {
                    return $default;
                }
                $item = $item[$seg];
            } elseif (is_object($item)) {
                if (!isset($item->$seg) && !property_exists($item, $seg)) {
                    return $default;
                }
                $item = $item->$seg;
            } else {
                return $default;
            }
        }
        return $item;
    }

    /** the items as a PHP array (keys kept) */
    public function all(): array
    {
        return $this->items;
    }

    /** the items with models / collections / resources turned into arrays (what JSON shows) */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            $out[$k] = $v instanceof JsonResource ? $v->resolve() : (is_object($v) && method_exists($v, 'toArray') ? $v->toArray() : $v);
        }
        return $out;
    }

    public function jsonSerialize(): mixed
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            $out[$k] = $v instanceof \JsonSerializable ? $v->jsonSerialize() : (is_object($v) && method_exists($v, 'toArray') ? $v->toArray() : $v);
        }
        return $out;
    }

    public function toJson(int $flags = 0): string
    {
        return (string)json_encode($this->jsonSerialize(), $flags);
    }

    // ---- array access, foreach, count() ----

    public function count(): int
    {
        return count($this->items);
    }

    public function getIterator(): \Iterator
    {
        foreach ($this->items as $k => $v) {
            yield $k => $v;
        }
    }

    public function offsetExists(mixed $key): bool
    {
        return isset($this->items[$key]);
    }

    public function offsetGet(mixed $key): mixed
    {
        return $this->items[$key];
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        if ($key === null) {
            $this->items[] = $value;
        } else {
            $this->items[$key] = $value;
        }
    }

    public function offsetUnset(mixed $key): void
    {
        unset($this->items[$key]);
    }

    public function isEmpty(): bool
    {
        return !$this->items;
    }

    public function isNotEmpty(): bool
    {
        return (bool)$this->items;
    }

    // ---- reading ----

    /** the first item (the first that passes $fn), or $default */
    public function first(?\Closure $fn = null, mixed $default = null): mixed
    {
        foreach ($this->items as $k => $v) {
            if ($fn === null || $fn($v, $k)) {
                return $v;
            }
        }
        return $default;
    }

    /** the last item (the last that passes $fn), or $default */
    public function last(?\Closure $fn = null, mixed $default = null): mixed
    {
        foreach (array_reverse($this->items, true) as $k => $v) {
            if ($fn === null || $fn($v, $k)) {
                return $v;
            }
        }
        return $default;
    }

    /** the first item whose $key matches (see where()) */
    public function firstWhere(string $key, mixed $op = null, mixed $value = "\0phpn:none"): mixed
    {
        return $this->where($key, $op, $value)->first();
    }

    /** the item at key $key, or $default */
    public function get(mixed $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->items) ? $this->items[$key] : $default;
    }

    public function has(mixed $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    public function keys(): static
    {
        return new static(array_keys($this->items));
    }

    /** the items re-indexed 0, 1, 2 ... */
    public function values(): static
    {
        return new static(array_values($this->items));
    }

    /** contains(3), contains('status', 'done'), contains(fn ($v) => $v > 2) */
    public function contains(mixed $key, mixed $op = null, mixed $value = "\0phpn:none"): bool
    {
        if ($key instanceof \Closure) {
            foreach ($this->items as $k => $v) {
                if ($key($v, $k)) {
                    return true;
                }
            }
            return false;
        }
        if ($op === null && $value === "\0phpn:none") {
            foreach ($this->items as $v) {
                if ($v instanceof Model && $key instanceof Model ? $v->is($key) : (!is_object($v) && $v == $key)) {
                    return true;
                }
            }
            return false;
        }
        return $this->where((string)$key, $op, $value)->isNotEmpty();
    }

    public function doesntContain(mixed $key, mixed $op = null, mixed $value = "\0phpn:none"): bool
    {
        return !$this->contains($key, $op, $value);
    }

    /** every item passes $fn */
    public function every(\Closure $fn): bool
    {
        foreach ($this->items as $k => $v) {
            if (!$fn($v, $k)) {
                return false;
            }
        }
        return true;
    }

    /** the key of the first item equal to $value (or passing $fn); false if none */
    public function search(mixed $value): mixed
    {
        foreach ($this->items as $k => $v) {
            if ($value instanceof \Closure ? $value($v, $k) : $v == $value) {
                return $k;
            }
        }
        return false;
    }

    // ---- transforming (new collections) ----

    /** $fn($item, $key) for every item; keys are kept */
    public function map(\Closure $fn): static
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            $out[$k] = $fn($v, $k);
        }
        return new static($out);
    }

    /** $fn($item, $key) returns [key => value] pairs that make up the new collection */
    public function mapWithKeys(\Closure $fn): static
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            foreach ($fn($v, $k) as $nk => $nv) {
                $out[$nk] = $nv;
            }
        }
        return new static($out);
    }

    /** map() whose results (arrays / collections) are joined into one list */
    public function flatMap(\Closure $fn): static
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            foreach (self::arrayOf($fn($v, $k)) as $x) {
                $out[] = $x;
            }
        }
        return new static($out);
    }

    /** replaces every item with $fn($item, $key) in place */
    public function transform(\Closure $fn): static
    {
        foreach ($this->items as $k => $v) {
            $this->items[$k] = $fn($v, $k);
        }
        return $this;
    }

    /** calls $fn($item, $key) for every item until it returns false; returns the collection */
    public function each(\Closure $fn): static
    {
        foreach ($this->items as $k => $v) {
            if ($fn($v, $k) === false) {
                break;
            }
        }
        return $this;
    }

    /** the items $fn keeps (no $fn: the truthy ones); keys are kept — values() re-indexes */
    public function filter(?\Closure $fn = null): static
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            if ($fn === null ? (bool)$v : $fn($v, $k)) {
                $out[$k] = $v;
            }
        }
        return new static($out);
    }

    /** the items $fn does not keep */
    public function reject(\Closure $fn): static
    {
        return $this->filter(fn ($v, $k) => !$fn($v, $k));
    }

    /** where('status', 'done'), where('views', '>', 10) — compares Collection::dataGet($item, $key); the result is a list */
    public function where(string $key, mixed $op = null, mixed $value = "\0phpn:none"): static
    {
        if ($value === "\0phpn:none") {
            [$op, $value] = ['=', $op];
        }
        $out = [];
        foreach ($this->items as $v) {
            $x = self::dataGet($v, $key);
            $ok = match ((string)$op) {
                '=', '==' => $x == $value,
                '===' => $x === $value,
                '!=', '<>' => $x != $value,
                '!==' => $x !== $value,
                '<' => $x < $value,
                '<=' => $x <= $value,
                '>' => $x > $value,
                '>=' => $x >= $value,
                default => throw new \InvalidArgumentException("where(): unknown operator $op"),
            };
            if ($ok) {
                $out[] = $v;
            }
        }
        return new static($out);
    }

    public function whereIn(string $key, mixed $values): static
    {
        $values = self::arrayOf($values);
        return $this->filter(fn ($v) => in_array(self::dataGet($v, $key), $values))->values();
    }

    public function whereNotIn(string $key, mixed $values): static
    {
        $values = self::arrayOf($values);
        return $this->reject(fn ($v) => in_array(self::dataGet($v, $key), $values))->values();
    }

    public function whereNull(string $key): static
    {
        return $this->filter(fn ($v) => self::dataGet($v, $key) === null)->values();
    }

    public function whereNotNull(string $key): static
    {
        return $this->filter(fn ($v) => self::dataGet($v, $key) !== null)->values();
    }

    /** the values of one key: pluck('title'), pluck('title', 'id') (keyed by id), pluck('author.name') */
    public function pluck(string $value, ?string $key = null): static
    {
        $out = [];
        foreach ($this->items as $v) {
            $x = self::dataGet($v, $value);
            if ($key === null) {
                $out[] = $x;
            } else {
                $out[(string)self::dataGet($v, $key)] = $x;
            }
        }
        return new static($out);
    }

    /** the items keyed by a key (or by what $fn returns): keyBy('id') — a later item with the same key wins */
    public function keyBy(string|\Closure $key): static
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            $out[(string)($key instanceof \Closure ? $key($v, $k) : self::dataGet($v, $key))] = $v;
        }
        return new static($out);
    }

    /** groupBy('status') -> ['done' => Collection, 'open' => Collection]; groups keep the original order */
    public function groupBy(string|\Closure $key): static
    {
        $groups = [];
        foreach ($this->items as $k => $v) {
            $g = $key instanceof \Closure ? $key($v, $k) : self::dataGet($v, $key);
            $g = is_bool($g) ? (int)$g : (string)$g;
            $groups[$g][] = $v;
        }
        $out = [];
        foreach ($groups as $g => $list) {
            $out[$g] = new static($list);
        }
        return new static($out);
    }

    /** countBy('status') -> ['done' => 3, 'open' => 2] (no key: counts equal values) */
    public function countBy(string|\Closure|null $key = null): static
    {
        $out = [];
        foreach ($this->items as $k => $v) {
            $g = $key === null ? $v : ($key instanceof \Closure ? $key($v, $k) : self::dataGet($v, $key));
            $g = is_bool($g) ? (int)$g : (string)$g;
            $out[$g] = ($out[$g] ?? 0) + 1;
        }
        return new static($out);
    }

    /** [passing, failing] — two collections */
    public function partition(\Closure $fn): array
    {
        $yes = [];
        $no = [];
        foreach ($this->items as $k => $v) {
            if ($fn($v, $k)) {
                $yes[$k] = $v;
            } else {
                $no[$k] = $v;
            }
        }
        return [new static($yes), new static($no)];
    }

    /** sorted by a key or by what $fn returns (stable; keys are kept — values() re-indexes) */
    public function sortBy(string|\Closure $key, bool $descending = false): static
    {
        $keyed = [];
        $i = 0;
        foreach ($this->items as $k => $v) {
            $keyed[] = [$key instanceof \Closure ? $key($v, $k) : self::dataGet($v, $key), $i++, $k, $v];
        }
        usort($keyed, function (array $a, array $b) use ($descending): int {
            $c = $descending ? $b[0] <=> $a[0] : $a[0] <=> $b[0];
            return $c !== 0 ? $c : $a[1] <=> $b[1];
        });
        $out = [];
        foreach ($keyed as $e) {
            $out[$e[2]] = $e[3];
        }
        return new static($out);
    }

    public function sortByDesc(string|\Closure $key): static
    {
        return $this->sortBy($key, true);
    }

    /** sorted values (or by a comparison function $fn($a, $b)); keys are kept */
    public function sort(?\Closure $fn = null): static
    {
        $items = $this->items;
        if ($fn !== null) {
            uasort($items, $fn);
        } else {
            asort($items);
        }
        return new static($items);
    }

    public function sortDesc(): static
    {
        $items = $this->items;
        arsort($items);
        return new static($items);
    }

    /** sorted by key */
    public function sortKeys(bool $descending = false): static
    {
        $items = $this->items;
        if ($descending) {
            krsort($items);
        } else {
            ksort($items);
        }
        return new static($items);
    }

    public function reverse(): static
    {
        return new static(array_reverse($this->items, true));
    }

    /** without repeated values (or repeated values of a key / of what $fn returns); the first one is kept */
    public function unique(string|\Closure|null $key = null): static
    {
        $seen = [];
        $out = [];
        foreach ($this->items as $k => $v) {
            $x = $key === null ? $v : ($key instanceof \Closure ? $key($v, $k) : self::dataGet($v, $key));
            $id = $x instanceof Model ? get_class($x) . '#' . $x->id : (is_scalar($x) || $x === null ? var_export($x, true) : serialize($x));
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $out[$k] = $v;
            }
        }
        return new static($out);
    }

    /** the first $n items (a negative $n: the last ones) */
    public function take(int $n): static
    {
        return new static($n < 0 ? array_slice($this->items, $n, null, true) : array_slice($this->items, 0, $n, true));
    }

    /** without the first $n items */
    public function skip(int $n): static
    {
        return new static(array_slice($this->items, $n, null, true));
    }

    public function slice(int $offset, ?int $length = null): static
    {
        return new static(array_slice($this->items, $offset, $length, true));
    }

    /** lists of $size items: chunk(3) -> Collection of Collections */
    public function chunk(int $size): static
    {
        $out = [];
        foreach (array_chunk($this->items, max(1, $size), true) as $c) {
            $out[] = new static($c);
        }
        return new static($out);
    }

    /** page $page of $perPage items */
    public function forPage(int $page, int $perPage): static
    {
        return $this->slice(max(0, ($page - 1) * $perPage), $perPage);
    }

    /** nested arrays / collections flattened into one list ($depth levels; 0 — all) */
    public function flatten(int $depth = 0): static
    {
        return new static(self::flat($this->items, $depth));
    }

    private static function flat(array $items, int $depth): array
    {
        $out = [];
        foreach ($items as $v) {
            $v = $v instanceof Collection ? $v->all() : $v;
            if (!is_array($v)) {
                $out[] = $v;
            } elseif ($depth === 1) {
                foreach ($v as $x) {
                    $out[] = $x;
                }
            } else {
                foreach (self::flat($v, $depth - 1) as $x) {
                    $out[] = $x;
                }
            }
        }
        return $out;
    }

    /** a collection of collections / arrays joined into one list */
    public function collapse(): static
    {
        return $this->flatten(1);
    }

    /** only the given keys */
    public function only(mixed ...$keys): static
    {
        $keys = count($keys) === 1 && is_array($keys[0]) ? $keys[0] : $keys;
        return new static(array_intersect_key($this->items, array_flip($keys)));
    }

    /** without the given keys */
    public function except(mixed ...$keys): static
    {
        $keys = count($keys) === 1 && is_array($keys[0]) ? $keys[0] : $keys;
        return new static(array_diff_key($this->items, array_flip($keys)));
    }

    /** array_merge(): string keys of $items replace, numeric keys are appended */
    public function merge(mixed $items): static
    {
        return new static(array_merge($this->items, self::arrayOf($items)));
    }

    /** $items appended as new list items */
    public function concat(mixed $items): static
    {
        $out = $this->items;
        foreach (self::arrayOf($items) as $v) {
            $out[] = $v;
        }
        return new static($out);
    }

    /** the values that are not in $items */
    public function diff(mixed $items): static
    {
        return new static(array_diff($this->items, self::arrayOf($items)));
    }

    /** the values that are also in $items */
    public function intersect(mixed $items): static
    {
        return new static(array_intersect($this->items, self::arrayOf($items)));
    }

    /** [key => value] swapped */
    public function flip(): static
    {
        return new static(array_flip($this->items));
    }

    /** $fn($carry, $item, $key) over all items */
    public function reduce(\Closure $fn, mixed $initial = null): mixed
    {
        $carry = $initial;
        foreach ($this->items as $k => $v) {
            $carry = $fn($carry, $v, $k);
        }
        return $carry;
    }

    /** $fn($this) — the result */
    public function pipe(\Closure $fn): mixed
    {
        return $fn($this);
    }

    /** calls $fn($this) and returns the collection (for debugging a chain) */
    public function tap(\Closure $fn): static
    {
        $fn($this);
        return $this;
    }

    /** when($cond, fn ($c) => ...) — $fn's result when $cond is truthy, otherwise the collection */
    public function when(mixed $cond, \Closure $fn, ?\Closure $otherwise = null): static
    {
        if ($cond) {
            return $fn($this, $cond) ?? $this;
        }
        return $otherwise !== null ? ($otherwise($this, $cond) ?? $this) : $this;
    }

    // ---- aggregates ----

    /** sum of the items (or of a key / of what $fn returns) */
    public function sum(string|\Closure|null $key = null): int|float
    {
        $s = 0;
        foreach ($this->items as $v) {
            $s += self::num(self::dataGet($v, $key));
        }
        return $s;
    }

    /** average (null for an empty collection) */
    public function avg(string|\Closure|null $key = null): int|float|null
    {
        return $this->items ? $this->sum($key) / count($this->items) : null;
    }

    public function average(string|\Closure|null $key = null): int|float|null
    {
        return $this->avg($key);
    }

    public function min(string|\Closure|null $key = null): mixed
    {
        $out = null;
        foreach ($this->items as $v) {
            $x = self::dataGet($v, $key);
            if ($x !== null && ($out === null || $x < $out)) {
                $out = $x;
            }
        }
        return $out;
    }

    public function max(string|\Closure|null $key = null): mixed
    {
        $out = null;
        foreach ($this->items as $v) {
            $x = self::dataGet($v, $key);
            if ($x !== null && ($out === null || $x > $out)) {
                $out = $x;
            }
        }
        return $out;
    }

    /** the middle value (the mean of the two middle ones for an even count); null when empty */
    public function median(string|\Closure|null $key = null): int|float|null
    {
        $vals = [];
        foreach ($this->items as $v) {
            $x = self::dataGet($v, $key);
            if ($x !== null) {
                $vals[] = self::num($x);
            }
        }
        if (!$vals) {
            return null;
        }
        sort($vals);
        $n = count($vals);
        $mid = intdiv($n, 2);
        return $n % 2 === 1 ? $vals[$mid] : ($vals[$mid - 1] + $vals[$mid]) / 2;
    }

    private static function num(mixed $v): int|float
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return (int)$v;
        }
        return is_numeric($v) ? $v + 0 : 0;
    }

    /** implode(', ') of the values, or implode('title', ', ') of a key */
    public function implode(string $glueOrKey, ?string $glue = null): string
    {
        if ($glue === null) {
            return implode($glueOrKey, array_map(fn ($v) => (string)$v, $this->items));
        }
        return implode($glue, array_map(fn ($v) => (string)self::dataGet($v, $glueOrKey), $this->items));
    }

    /** "a, b and c" */
    public function join(string $glue, string $finalGlue = ''): string
    {
        $items = array_values(array_map(fn ($v) => (string)$v, $this->items));
        if ($finalGlue === '' || count($items) < 2) {
            return implode($glue, $items);
        }
        $last = array_pop($items);
        return implode($glue, $items) . $finalGlue . $last;
    }

    // ---- changing in place ----

    /** appends items (in place); returns the collection */
    public function push(mixed ...$values): static
    {
        foreach ($values as $v) {
            $this->items[] = $v;
        }
        return $this;
    }

    /** adds an item at the front (in place) */
    public function prepend(mixed $value): static
    {
        array_unshift($this->items, $value);
        return $this;
    }

    /** sets a key (in place) */
    public function put(mixed $key, mixed $value): static
    {
        $this->items[$key] = $value;
        return $this;
    }

    /** removes keys (in place) */
    public function forget(mixed ...$keys): static
    {
        foreach ($keys as $k) {
            unset($this->items[$k]);
        }
        return $this;
    }

    /** removes and returns the last item */
    public function pop(): mixed
    {
        return array_pop($this->items);
    }

    /** removes and returns the first item */
    public function shift(): mixed
    {
        return array_shift($this->items);
    }

    /** removes and returns the item at $key */
    public function pull(mixed $key, mixed $default = null): mixed
    {
        $v = $this->get($key, $default);
        unset($this->items[$key]);
        return $v;
    }

    // ---- models ----

    /** the ids of the models */
    public function modelKeys(): array
    {
        $out = [];
        foreach ($this->items as $m) {
            $out[] = $m->id;
        }
        return $out;
    }

    /** the model with this id (from the collection, no query), or $default */
    public function find(mixed $id, mixed $default = null): mixed
    {
        foreach ($this->items as $m) {
            if ($m instanceof Model && $m->id == $id) {
                return $m;
            }
        }
        return $default;
    }

    /** eager loads relations into every model: $posts->load('comments', ['author' => fn ($q) => ...]) */
    public function load(string|array ...$relations): static
    {
        if ($this->items) {
            Model::loadRelations(array_values($this->items), ...$relations);
        }
        return $this;
    }

    /** load() only the relations that are not loaded yet */
    public function loadMissing(string|array ...$relations): static
    {
        if ($this->items) {
            Model::loadMissingRelations(array_values($this->items), ...$relations);
        }
        return $this;
    }

    /** adds <relation>_count to every model (one query): $posts->loadCount('comments') */
    public function loadCount(string|array ...$relations): static
    {
        if ($this->items) {
            Model::loadCounts(array_values($this->items), ...$relations);
        }
        return $this;
    }

    /** makeHidden() on every model */
    public function makeHidden(string ...$cols): static
    {
        foreach ($this->items as $m) {
            $m->makeHidden(...$cols);
        }
        return $this;
    }

    /** makeVisible() on every model */
    public function makeVisible(string ...$cols): static
    {
        foreach ($this->items as $m) {
            $m->makeVisible(...$cols);
        }
        return $this;
    }

    /** append() on every model */
    public function append(string ...$attrs): static
    {
        foreach ($this->items as $m) {
            $m->append(...$attrs);
        }
        return $this;
    }
}
