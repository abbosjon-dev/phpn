<?php
// loops and floating-point arithmetic: Mandelbrot set, counting points inside
$w = 600;
$h = 400;
$maxIter = 200;
$inside = 0;
$iters = 0;
for ($y = 0; $y < $h; $y++) {
    $ci = 2.0 * $y / $h - 1.0;
    for ($x = 0; $x < $w; $x++) {
        $cr = 3.0 * $x / $w - 2.0;
        $zr = 0.0;
        $zi = 0.0;
        $i = 0;
        while ($i < $maxIter) {
            $zr2 = $zr * $zr;
            $zi2 = $zi * $zi;
            if ($zr2 + $zi2 > 4.0) {
                break;
            }
            $zi = 2.0 * $zr * $zi + $ci;
            $zr = $zr2 - $zi2 + $cr;
            $i++;
        }
        $iters += $i;
        if ($i === $maxIter) {
            $inside++;
        }
    }
}
echo "mandelbrot: inside=$inside iters=$iters\n";
