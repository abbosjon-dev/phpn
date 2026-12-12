<?php
// phpn-test: compile-error
interface Limits
{
    final public const MAX = 10;
}

class Box implements Limits
{
    public const MAX = 20;
}
