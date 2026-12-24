<?php
// phpn-test: web-jspi-only (ASYNCIFY: dead wasm locals keep a dropped generator; its finally blocks run later)
// what a finally block of a dropped generator throws comes out where the generator was dropped; a yield or a
// yield from there is an Error ("force-closed")

function throwing() {
    try {
        yield 1;
    } finally {
        echo "throwing: finally\n";
        throw new RuntimeException('from finally');
    }
}

$g = throwing();
$g->current();
try {
    unset($g);
    echo "next statement\n";
} catch (RuntimeException $e) {
    echo "caught: ", $e->getMessage(), "\n";
}

function yielding() {
    try {
        yield 1;
    } finally {
        echo "yielding: finally\n";
        yield 2;
        echo "not reached\n";
    }
}

function drop(): void {
    $g = yielding();
    $g->current();
}
try {
    drop();
    echo "after drop\n";
} catch (Error $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}

function inner() {
    yield 1;
}
function delegating() {
    try {
        yield from inner();
    } finally {
        echo "delegating: finally\n";
        yield from inner();
    }
}
try {
    $g = delegating();
    $g->current();
    unset($g);
    echo "next\n";
} catch (Error $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}

// an exception caught inside the finally block does not escape
function guarded() {
    try {
        yield 1;
    } finally {
        try {
            throw new LogicException('inside');
        } catch (LogicException $e) {
            echo "guarded: caught ", $e->getMessage(), "\n";
        }
    }
}
$g = guarded();
$g->current();
$g = null;
echo "done\n";
