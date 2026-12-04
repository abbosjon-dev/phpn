<?php
// First program with phpn: php examples/hello.php and bin/phpn run examples/hello.php behave the same

$name = $argv[1] ?? "World";
echo "Hello, $name!\n";

$products = [
    ['name' => 'Bread', 'price' => 4000, 'qty' => 2],
    ['name' => 'Milk', 'price' => 12000, 'qty' => 1],
    ['name' => 'Apple', 'price' => 15000, 'qty' => 3],
];

$total = array_sum(array_map(fn($p) => $p['price'] * $p['qty'], $products));

foreach ($products as $p) {
    printf("%-6s %2d x %8s UZS\n", $p['name'], $p['qty'], number_format($p['price'], 0, '.', ' '));
}
echo str_repeat('-', 28), "\n";
printf("%-11s %11s UZS\n", 'Total:', number_format($total, 0, '.', ' '));
