<?php
// phpn-test: compile-error
class A
{
    public $x;
}

class B extends A
{
    public int $x;
}
