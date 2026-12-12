<?php
// phpn-test: compile-error
class A
{
    public static ?int $x = 1;
}

class B extends A
{
    public static int $x = 2;
}
