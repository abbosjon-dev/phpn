<?php

// a `return` inside a closure / method / generator of an included file returns from that function, not from the include

$size = function (int $x) {
    if ($x > 1) {
        return 'big';
    }
    return 'small';
};

$nested = function (array $xs) {
    $pick = function ($x) {
        foreach ([1, 2, 3] as $i) {
            if ($i === $x) {
                return "found $i";
            }
        }
        return 'none';
    };
    return array_map($pick, $xs);
};

$guarded = function (int $x) {
    try {
        if ($x === 0) {
            return 'zero';
        }
        return 'nonzero';
    } finally {
        echo "[finally $x]";
    }
};

$gen = function () {
    yield 1;
    return 'done';
};

class IncShape
{
    public function kind(int $sides): string
    {
        if ($sides === 3) {
            return 'triangle';
        }
        return 'polygon';
    }
}

function inc_sign(int $x): string
{
    $f = static function () use ($x) {
        return $x < 0 ? '-' : '+';
    };
    return $f();
}

if (!isset($early)) {
    return ['size' => $size, 'nested' => $nested];
}
echo "not reached\n";
