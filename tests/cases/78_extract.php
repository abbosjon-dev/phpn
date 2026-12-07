<?php
// extract(): assigns the variables of the scope that the array's keys name

function show(array $opts): string
{
    $color = 'red';
    $size = null;
    $n = extract($opts);
    return "n=$n color=$color size=" . var_export($size, true) . ' weight=' . ($weight ?? '-');
}
echo show(['color' => 'blue', 'size' => 3, 'weight' => 'bold', 'unused' => 1, 5 => 'numeric']), "\n";
echo show([]), "\n";

function skip(array $opts): string
{
    $a = 'keep';
    $n = extract($opts, EXTR_SKIP);
    return "n=$n a=$a b=" . ($b ?? "-");
}
echo skip(['a' => 'new', 'b' => 'filled']), "\n";

function prefixed(array $opts): string
{
    $x = 'orig';
    $n = extract($opts, EXTR_PREFIX_ALL, 'p');
    return "n=$n x=$x p_x=$p_x p_y=$p_y";
}
echo prefixed(['x' => 1, 'y' => 2]), "\n";

function onlyExisting(array $opts): string
{
    $w = 0;
    $n = extract($opts, EXTR_IF_EXISTS);
    return "n=$n w=$w";
}
echo onlyExisting(['w' => 9, 'zz' => 1]), "\n";

$top = 'main';
extract(['top' => 'replaced', 'other' => 'x']);
echo "$top $other\n";
try {
    extract('nope');
} catch (TypeError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
