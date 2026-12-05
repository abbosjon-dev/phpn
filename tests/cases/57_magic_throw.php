<?php
// __get / __set that throw must not leave the object "inside" the magic method
class Lazy
{
    private array $data = [];
    public int $calls = 0;

    public function __get(string $name): mixed
    {
        $this->calls++;
        if ($name === 'bad') {
            throw new RuntimeException("no $name");
        }
        return $this->data[$name] ?? "<$name>";
    }

    public function __set(string $name, mixed $value): void
    {
        if ($value === null) {
            throw new InvalidArgumentException("null $name");
        }
        $this->data[$name] = $value;
    }
}

$o = new Lazy();
for ($i = 0; $i < 3; $i++) {
    try {
        echo $o->bad, "\n";
    } catch (RuntimeException $e) {
        echo 'caught: ', $e->getMessage(), "\n";
    }
}
try {
    $o->x = null;
} catch (InvalidArgumentException $e) {
    echo 'caught: ', $e->getMessage(), "\n";
}
$o->x = 'set';
echo $o->x, ' ', $o->y, ' calls=', $o->calls, "\n";

function nested(Lazy $o, int $n): string
{
    try {
        return $n > 0 ? nested($o, $n - 1) : $o->bad;
    } finally {
        $o->calls += 100;
    }
}
try {
    nested($o, 3);
} catch (RuntimeException $e) {
    echo 'nested: ', $e->getMessage(), ' ', $o->ok, ' calls=', $o->calls, "\n";
}
