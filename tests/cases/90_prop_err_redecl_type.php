<?php
// phpn-test: compile-error
class A
{
    public int $x;
}

class B extends A
{
    public $y;
    public string $x;
}
