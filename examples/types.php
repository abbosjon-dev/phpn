<?php
declare(strict_types=1);

// Type checking: parameters, return types, typed properties, union and nullable types
final class Account
{
    private array $history = [];

    public function __construct(
        public readonly string $owner,
        private int|float $balance = 0,
        public ?string $note = null,
    ) {}

    public function deposit(int|float $amount): static
    {
        if ($amount <= 0) throw new InvalidArgumentException("Amount must be positive");
        $this->balance += $amount;
        $this->history[] = "+$amount";
        return $this;
    }

    public function balance(): float { return $this->balance; }   // int -> float automatically

    public function history(): string { return implode(' ', $this->history); }
}

function transfer(Account $from, Account $to, int $amount): bool { return true; }

$a = (new Account('Abbos'))->deposit(150_000)->deposit(2.5);
printf("%s: %.1f UZS [%s]\n", $a->owner, $a->balance(), $a->history());
var_dump($a->balance());

$errors = [
    'string given'     => fn() => $a->deposit("1000"),
    'null given'       => fn() => transfer($a, null, 5),
    'readonly'         => fn() => $a->owner = 'Someone',
    'property type'    => fn() => $a->note = 123,
    'wrong class'      => fn() => transfer($a, new stdClass, 5),
];
foreach ($errors as $label => $f) {
    try {
        $f();
    } catch (TypeError | Error $e) {
        echo str_pad($label, 18), "→ ", get_class($e), ": ", preg_replace('/, called in .*/', '', $e->getMessage()), "\n";
    }
}
