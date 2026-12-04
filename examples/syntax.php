<?php
// References, named arguments, anonymous class, first-class callable, ArrayAccess

// 1) references: foreach (&$v), use (&$x), &$param
$prices = ['bread' => 4000, 'milk' => 12000, 'apple' => 15000];
foreach ($prices as &$price) {
    $price = (int)round($price * 1.12);    // VAT added — the array itself is modified
}
unset($price);

$total = 0;
$add = function (int $qty, int $price) use (&$total) { $total += $qty * $price; };
$add(2, $prices['bread']);
$add(3, $prices['apple']);

function discount(int &$amount, int $percent = 10): void { $amount -= intdiv($amount * $percent, 100); }
discount($total, percent: 5);            // named argument
echo "Prices: ", json_encode($prices), "\nTotal (with 5% discount): $total\n";

// 2) named arguments + constructor
final class User
{
    public function __construct(
        public string $name,
        public string $role = 'guest',
        public bool $active = true,
        public ?string $email = null,
    ) {}
}
$u = new User(name: 'Dilnoza', email: 'dilnoza@example.com');
echo json_encode($u), "\n";

// 3) anonymous class + interface
interface Formatter { public function __invoke(string $s): string; }
$brackets = new class('[', ']') implements Formatter {
    public function __construct(private string $left, private string $right) {}
    public function __invoke(string $s): string { return $this->left . $s . $this->right; }
};

// 4) first-class callable
$upper = strtoupper(...);
$reverse = strrev(...);
echo implode(' ', array_map($brackets, array_map($upper, ['php', 'native']))), ' ', $reverse('nphp'), "\n";

// 5) ArrayAccess
final class Cache implements ArrayAccess
{
    private array $d = [];
    public int $hit = 0;
    public function offsetExists(mixed $k): bool { return isset($this->d[$k]); }
    public function offsetGet(mixed $k): mixed { $this->hit++; return $this->d[$k] ?? null; }
    public function offsetSet(mixed $k, mixed $v): void { $this->d[$k] = $v; }
    public function offsetUnset(mixed $k): void { unset($this->d[$k]); }
}
$cache = new Cache;
$cache['user:1'] = $u;
echo $cache['user:1']->name, " | ", $cache['user:2']?->name ?? 'not found', " | ", isset($cache['user:1']) ? 'yes' : "no", " | hit=", $cache->hit, "\n";
