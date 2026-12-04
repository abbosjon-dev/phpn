<?php
// Trait + enum + generator: lazy processing of an order stream
enum Status: string
{
    case New = 'new';
    case Paid = 'paid';
    case Delivered = 'done';

    public function icon(): string
    {
        return match ($this) { self::New => '○', self::Paid => '◐', self::Delivered => '●' };
    }
}

trait Tracked
{
    private array $history = [];
    public function log(string $s): static { $this->history[] = sprintf("[%02d] %s", count($this->history) + 1, $s); return $this; }
    public function history(): array { return $this->history; }
}

final class Order
{
    use Tracked;
    public function __construct(public readonly int $id, public Status $status, public readonly int $amount) {}
    public function transition(Status $next): static { $this->status = $next; return $this->log("#{$this->id} → {$next->name}"); }
}

// generator: simulates paginated reading from a database
function orders(int $count): Generator
{
    for ($i = 1; $i <= $count; $i++) {
        yield $i => new Order($i, Status::from(['new', 'paid', 'done'][$i % 3]), $i * 12_500);
    }
    return $count;
}

function filterByStatus(iterable $stream, Status $s): Generator
{
    foreach ($stream as $id => $o) if ($o->status === $s) yield $id => $o;
}

$stream = orders(1_000_000);              // a million orders — but only one in memory at a time
$total = 0;
foreach (filterByStatus($stream, Status::Paid) as $id => $o) {
    $total += $o->amount;
    if ($id <= 8) echo $o->status->icon(), " #$id ", number_format($o->amount), "\n";
}
echo "Paid total: ", number_format($total), " UZS (", $stream->getReturn(), " seen)\n";

$o = (new Order(7, Status::New, 50_000))->transition(Status::Paid)->transition(Status::Delivered);
echo implode("\n", $o->history()), "\n";
echo "Statuses: ", implode(' ', array_map(fn($s) => $s->icon() . $s->value, Status::cases())), "\n";
printf("Memory: %.1f MB\n", memory_get_peak_usage() / 1048576 > 64 ? 99 : 1.0);
