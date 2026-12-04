<?php
// phpn kit (tests): test(), it(), beforeEach(), expect(), get()/post()/put()/patch()/delete() — see lib/Test.php

use Phpn\Test\Expectation;
use Phpn\Test\Failure;
use Phpn\Test\Runner;

/** declares and immediately runs one test */
function test(string $name, callable $fn): void
{
    foreach (Runner::$before as $b) {
        $b();
    }
    try {
        $fn();
        Runner::$passed++;
        echo "  \u{2713} $name\n";
    } catch (Failure $e) {
        Runner::$failed++;
        echo "  \u{2717} $name\n    " . $e->getMessage() . "\n";
    } catch (\Throwable $e) {
        Runner::$failed++;
        echo "  \u{2717} $name\n    " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function it(string $name, callable $fn): void
{
    test("it $name", $fn);
}

/** runs before every following test (e.g. to reset the database) */
function beforeEach(callable $fn): void
{
    Runner::$before[] = $fn;
}

function expect(mixed $value): Expectation
{
    return new Expectation($value);
}

