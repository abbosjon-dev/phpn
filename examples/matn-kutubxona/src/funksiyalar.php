<?php

namespace Matn;

function mb_pad(string $s, int $n): string
{
    return $s . str_repeat(' ', max(0, $n - mb_strlen($s)));
}

function som(int|float $n): string
{
    return number_format($n, 0, '.', ' ') . " so'm";
}
