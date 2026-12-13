<?php
// phpn-test: compile-error
trait Loud
{
    public function __toString(): string { return 'loud'; }
}

enum Level
{
    use Loud;
    case Low;
}
