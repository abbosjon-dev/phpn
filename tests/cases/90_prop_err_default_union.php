<?php
// phpn-test: compile-error
class A
{
    public ?int $ok = null;
    public float $f = 1;
    public int|string $x = 1.5 + 1;
}
