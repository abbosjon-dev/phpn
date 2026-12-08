<?php
// service: a long-running server-like workload. A large live heap (a product catalog and user sessions) stays for the
// whole run, and a stream of short requests parses input, builds arrays, objects and strings that die at the end of
// the request, reads the catalog and now and then updates a session. Allocation-heavy with a big old heap and little
// that survives: what decides it is the garbage collector (marking cost and pauses).

final class Product
{
    public function __construct(public int $id, public string $name, public float $price, public array $attrs)
    {
    }
}

final class Session
{
    /** @var int[] */
    public array $cart = [];
    /** @var string[] */
    public array $history = [];

    public function __construct(public string $id, public int $user)
    {
    }
}

final class View
{
    public function __construct(public array $rows, public string $title)
    {
    }

    public function render(): string
    {
        $html = "<h1>{$this->title}</h1><ul>";
        foreach ($this->rows as $r) {
            $html .= "<li data-id=\"{$r['id']}\">{$r['label']}: {$r['price']}</li>";
        }
        return $html . '</ul>';
    }
}

$seed = 4242;
$rnd = function (int $n) use (&$seed): int {
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    return ($seed >> 8) % $n;
};

$colors = ['red', 'green', 'blue', 'black'];
$products = [];
for ($i = 0; $i < 150000; $i++) {
    $products[$i] = new Product($i, "product-$i", ($i % 997) / 10 + 1,
        ['color' => $colors[$i % 4], 'size' => $i % 50, 'tags' => ['t' . ($i % 13), 't' . ($i % 17)]]);
}
$sessions = [];
for ($i = 0; $i < 30000; $i++) {
    $sessions["s$i"] = new Session("s$i", $i);
}

$checksum = 0;
for ($req = 0; $req < 50000; $req++) {
    $query = 'sid=s' . $rnd(30000) . '&page=' . $rnd(100) . '&q=' . str_repeat(chr(97 + $rnd(26)), 1 + $rnd(8));
    parse_str($query, $params);
    $s = $sessions[$params['sid']];
    $rows = [];
    for ($k = 0; $k < 12; $k++) {
        $p = $products[$rnd(150000)];
        $rows[] = ['id' => $p->id, 'label' => strtoupper($p->name) . ' / ' . $p->attrs['color'],
            'price' => number_format($p->price * 1.2, 2)];
    }
    usort($rows, fn (array $a, array $b) => $a['id'] <=> $b['id']);
    $html = (new View($rows, "Page {$params['page']} for {$s->id}"))->render();
    $json = json_encode(['user' => $s->user, 'ids' => array_column($rows, 'id'), 'q' => $params['q']]);
    $checksum = ($checksum * 31 + strlen($html) + strlen($json) + $rows[0]['id']) % 1000000007;
    if ($req % 16 === 0) { // the session changes now and then: a store into the old heap
        $s->cart[] = $rows[0]['id'];
        if (count($s->cart) > 4) {
            array_shift($s->cart);
        }
        $s->history[] = $params['q'];
        if (count($s->history) > 8) {
            array_shift($s->history);
        }
    }
}

$carts = 0;
foreach ($sessions as $s) {
    $carts += count($s->cart) + count($s->history);
}
echo "service: products=", count($products), " sessions=", count($sessions), " carts=$carts checksum=$checksum\n";
