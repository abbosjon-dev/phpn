<?php
// phpn-test: compile-error
interface Shape {}
enum Kind implements Shape, UnitEnum, Shape
{
    case A;
}
