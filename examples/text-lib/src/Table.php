<?php

namespace Text;

/** A simple plain-text table renderer */
final class Table
{
    private array $rows = [];

    public function __construct(private array $headers) {}

    public function row(array $r): static
    {
        $this->rows[] = array_map('strval', $r);
        return $this;
    }

    public function __toString(): string
    {
        $all = [$this->headers, ...$this->rows];
        $w = [];
        foreach ($all as $r) {
            foreach ($r as $i => $c) {
                $w[$i] = max($w[$i] ?? 0, mb_strlen($c));
            }
        }
        $line = '+' . implode('+', array_map(fn ($n) => str_repeat('-', $n + 2), $w)) . "+\n";
        $fmt = fn ($r) => '| ' . implode(' | ', array_map(fn ($c, $i) => mb_pad($c, $w[$i]), $r, array_keys($r))) . " |\n";
        $s = $line . $fmt($this->headers) . $line;
        foreach ($this->rows as $r) {
            $s .= $fmt($r);
        }
        return $s . $line;
    }
}
