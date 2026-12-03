<?php

namespace Matn;

/** Oddiy matnli jadval chizuvchi */
final class Jadval
{
    private array $qatorlar = [];

    public function __construct(private array $sarlavhalar) {}

    public function qator(array $q): static
    {
        $this->qatorlar[] = array_map('strval', $q);
        return $this;
    }

    public function __toString(): string
    {
        $all = [$this->sarlavhalar, ...$this->qatorlar];
        $w = [];
        foreach ($all as $q) {
            foreach ($q as $i => $c) {
                $w[$i] = max($w[$i] ?? 0, mb_strlen($c));
            }
        }
        $chiz = '+' . implode('+', array_map(fn ($n) => str_repeat('-', $n + 2), $w)) . "+\n";
        $fmt = fn ($q) => '| ' . implode(' | ', array_map(fn ($c, $i) => mb_pad($c, $w[$i]), $q, array_keys($q))) . " |\n";
        $s = $chiz . $fmt($this->sarlavhalar) . $chiz;
        foreach ($this->qatorlar as $q) {
            $s .= $fmt($q);
        }
        return $s . $chiz;
    }
}
