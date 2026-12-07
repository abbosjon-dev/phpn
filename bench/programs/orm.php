<?php
// ORM-like workload: a large live identity map of entity objects (with array attributes, string fields and
// relations), hydration from row arrays, closures for filters/maps/sorting, and a stream of short-lived query
// results. Allocation-heavy with a big live heap: what decides it is the memory manager (allocation and GC pauses).

final class Customer
{
    /** @var Order[] */
    public array $orders = [];

    public function __construct(public int $id, public string $name, public string $email, public array $tags)
    {
    }
}

final class Order
{
    public ?Customer $customer = null;
    /** @var array<int, array{sku: string, qty: int, price: float}> */
    public array $lines = [];

    public function __construct(public int $id, public string $status, public float $total, public array $meta)
    {
    }

    public function total(): float
    {
        $t = 0.0;
        foreach ($this->lines as $l) {
            $t += $l['qty'] * $l['price'];
        }
        return $t;
    }
}

final class Repository
{
    /** @var array<int, object> identity map */
    private array $map = [];

    public function __construct(private string $class, private \Closure $hydrate)
    {
    }

    public function load(array $row): object
    {
        return $this->map[$row['id']] ??= ($this->hydrate)($row);
    }

    public function find(int $id): ?object
    {
        return $this->map[$id] ?? null;
    }

    public function where(\Closure $pred): array
    {
        return array_values(array_filter($this->map, $pred));
    }

    public function count(): int
    {
        return count($this->map);
    }
}

$statuses = ['new', 'paid', 'shipped', 'cancelled'];
$customers = new Repository(Customer::class, fn (array $r) => new Customer($r['id'], $r['name'], $r['email'], $r['tags']));
$orders = new Repository(Order::class, fn (array $r) => new Order($r['id'], $r['status'], $r['total'], $r['meta']));

// hydrate: rows (short-lived arrays) -> entities (long-lived)
$seed = 12345;
$rand = function (int $n) use (&$seed): int {
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    return ($seed >> 8) % $n;
};
for ($i = 1; $i <= 20000; $i++) {
    $customers->load(['id' => $i, 'name' => "Customer $i", 'email' => "user$i@example.com",
        'tags' => ['t' . ($i % 7), 't' . ($i % 11)]]);
}
for ($i = 1; $i <= 80000; $i++) {
    $o = $orders->load(['id' => $i, 'status' => $statuses[$rand(4)], 'total' => 0.0,
        'meta' => ['source' => $i % 3 ? 'web' : 'app', 'note' => "order #$i"]]);
    $c = $customers->find(1 + $rand(20000));
    $o->customer = $c;
    $c->orders[] = $o;
    $n = 1 + $rand(4);
    for ($k = 0; $k < $n; $k++) {
        $o->lines[] = ['sku' => 'SKU-' . $rand(500), 'qty' => 1 + $rand(5), 'price' => (1 + $rand(9999)) / 100];
    }
    $o->total = $o->total();
}

// queries: each builds short-lived arrays of entities and derived rows
$checksum = 0;
for ($round = 0; $round < 6; $round++) {
    $status = $statuses[$round % 4];
    $hits = $orders->where(fn (Order $o) => $o->status === $status && $o->total > 50);
    usort($hits, fn (Order $a, Order $b) => $b->total <=> $a->total ?: $a->id <=> $b->id);
    $rows = array_map(fn (Order $o) => ['id' => $o->id, 'customer' => $o->customer->name,
        'total' => round($o->total, 2), 'lines' => count($o->lines)], array_slice($hits, 0, 2000));
    $checksum = ($checksum * 31 + count($hits) + $rows[0]['id'] + (int)$rows[0]['total']) % 1000000007;

    // per-customer aggregates
    $best = [];
    foreach ($customers->where(fn (Customer $c) => count($c->orders) > 3) as $c) {
        $sum = array_sum(array_map(fn (Order $o) => $o->total, $c->orders));
        $best[$c->email] = $sum;
    }
    arsort($best);
    $checksum = ($checksum * 31 + count($best) + (int)reset($best)) % 1000000007;

    // updates: replace some line arrays (old ones become garbage while the map stays live)
    for ($i = 1; $i <= 20000; $i++) {
        $o = $orders->find(1 + $rand(80000));
        $o->lines[0]['qty']++;
        $o->meta['touched'] = $round;
        $o->total = $o->total();
    }
}

echo "customers=", $customers->count(), " orders=", $orders->count(), "\n";
echo "checksum=$checksum\n";
