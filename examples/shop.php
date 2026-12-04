<?php
// A small shop system: classes, interfaces, inheritance, exceptions
interface Discount { public function apply(float $amount): float; }

final class PercentDiscount implements Discount
{
    public function __construct(private float $percent) {}
    public function apply(float $amount): float { return $amount * $this->percent / 100; }
}

class OutOfStock extends RuntimeException
{
    public function __construct(public readonly string $product, int $available)
    {
        parent::__construct("'$product' is out of stock (available: $available)");
    }
}

abstract class Product
{
    private static int $nextId = 1;
    public readonly int $id;

    public function __construct(public readonly string $name, protected float $price, protected int $stock)
    {
        $this->id = self::$nextId++;
    }

    abstract public function kind(): string;
    public function price(): float { return $this->price; }

    public function take(int $n): void
    {
        if ($n > $this->stock) throw new OutOfStock($this->name, $this->stock);
        $this->stock -= $n;
    }
}

class Food extends Product { public function kind(): string { return "food"; } }
class Electronics extends Product
{
    public function __construct(string $name, float $price, int $stock, private int $warranty) { parent::__construct($name, $price, $stock); }
    public function kind(): string { return "electronics ({$this->warranty} mo warranty)"; }
}

class Cart implements Countable
{
    private array $lines = [];
    private ?Discount $discount = null;

    public function add(Product $p, int $n = 1): static
    {
        $p->take($n);
        $this->lines[$p->id] = [$p, ($this->lines[$p->id][1] ?? 0) + $n];
        return $this;
    }

    public function discount(Discount $d): static { $this->discount = $d; return $this; }
    public function count(): int { return array_sum(array_column($this->lines, 1)); }

    public function receipt(): string
    {
        $total = 0;
        $out = [];
        foreach ($this->lines as [$p, $n]) {
            $amount = $p->price() * $n;
            $total += $amount;
            $out[] = sprintf("%-10s %-28s %2d x %9s", $p->name, $p->kind(), $n, number_format($amount, 0, '.', ' '));
        }
        $d = $this->discount?->apply($total) ?? 0;
        $out[] = str_repeat('-', 56);
        $out[] = sprintf("%-44s %11s", "Discount:", number_format(-$d, 0, '.', ' '));
        $out[] = sprintf("%-44s %11s", "Total ({$this->count()} items):", number_format($total - $d, 0, '.', ' '));
        return implode("\n", $out);
    }
}

$bread = new Food("Bread", 4000, 50);
$phone = new Electronics("Phone", 3500000, 2, 12);
$cart = (new Cart)->add($bread, 3)->add($phone)->add($bread)->discount(new PercentDiscount(10));
echo $cart->receipt(), "\n";

try {
    $cart->add($phone, 5);
} catch (OutOfStock $e) {
    echo "Error: {$e->getMessage()} [{$e->product}]\n";
}
