<?php
// phpn-test: compile-error
class A
{
    public readonly int $x;
}

class B extends A
{
    public int $x;
}
