<?php
// Resampling, copying, cropping, flipping, rotating, scaling and filters (lib/gd.php, runtime/mod_gd.c). The
// resampler is libgd's, so the pixels must be identical to PHP's GD: they are compared through their MD5.

// GD's resampler and grayscale filter compute in floating point: a GD compiled with fused multiply-adds (clang's
// default on arm64, e.g. Homebrew's libgd that PHP uses on macOS) rounds a few pixels differently. phpn computes
// without fusing, as PHP's bundled GD and a libgd built for x86-64 do; the fused results (checked against libgd
// 2.3.3 built with -mfma -ffp-contract=on) are mapped to the unfused ones, so either GD build gives the same output.
const FUSED_MADD = [
    '33251f5fba0566892fdf85e40a3be626' => '0671896249148f0fd6f3af2ef7fdbead', // 97x61 part, blended
    'fb531e8fcae675f88f9a876ceff08120' => '64e066d59f3e89b348f1ddb2b2870f4f', // resampled 150x90
    'd91cbdd6c9433ea140f530d57b53dc2d' => 'ee603e29fa5817589f8cdab888d1c44f', // 150x90 part, blended
    'f7b1f9b5edf1fbed7beb2ae3f522f5b2' => '32622d795768288f9b78835a3a405467', // 33x61 part, blended
    '00213faa7f23a0a3623276e5825820f8' => 'ea3c68264b93e01e68c00986e54bb3b1', // filter grayscale
];

function pixels(GdImage $im): string
{
    $s = '';
    for ($y = 0; $y < imagesy($im); $y++) {
        for ($x = 0; $x < imagesx($im); $x++) {
            $s .= pack('N', imagecolorat($im, $x, $y));
        }
    }
    $h = md5($s);
    return FUSED_MADD[$h] ?? $h;
}

// a test picture with every channel and alpha changing
$im = imagecreatetruecolor(97, 61);
imagealphablending($im, false);
for ($y = 0; $y < 61; $y++) {
    for ($x = 0; $x < 97; $x++) {
        imagesetpixel($im, $x, $y, (($x * $y + $y) % 128) << 24 | (($x * 5) % 256) << 16 | (($y * 7) % 256) << 8 | (($x * $y) % 256));
    }
}
echo 'source ', pixels($im), "\n";

foreach ([[40, 25], [13, 9], [97, 61], [150, 90], [33, 61], [1, 1], [400, 3]] as [$w, $h]) {
    $t = imagecreatetruecolor($w, $h);
    imagealphablending($t, false);
    imagecopyresampled($t, $im, 0, 0, 0, 0, $w, $h, 97, 61);
    echo "resampled {$w}x{$h} ", pixels($t), "\n";
    $t = imagecreatetruecolor($w, $h);
    imagefilledrectangle($t, 0, 0, $w, $h, 0x204060);
    imagecopyresampled($t, $im, 3, 2, 5, 4, $w - 3, $h - 2, 80, 50); // blended over the background
    echo "  part, blended ", pixels($t), "\n";
}
$t = imagecreatetruecolor(30, 30);
imagecopyresized($t, $im, 0, 0, 0, 0, 30, 30, 97, 61);
echo 'resized ', pixels($t), "\n";
$t = imagecreatetruecolor(200, 150);
imagecopyresized($t, $im, 10, 10, 20, 20, 180, 130, 40, 30);
echo 'resized up ', pixels($t), "\n";
$t = imagecreatetruecolor(30, 30);
imagecopy($t, $im, 5, 5, 10, 10, 40, 40);
echo 'copy ', pixels($t), "\n";

// crop (pixels outside the source stay black), flip, rotate by multiples of 90 degrees
foreach ([['x' => 3, 'y' => 4, 'width' => 20, 'height' => 10], ['x' => 90, 'y' => 55, 'width' => 20, 'height' => 10], ['x' => -4, 'y' => -2, 'width' => 8, 'height' => 8]] as $r) {
    $c = imagecrop($im, $r);
    echo 'crop ', imagesx($c), 'x', imagesy($c), ' ', pixels($c), "\n";
}
foreach ([IMG_FLIP_HORIZONTAL, IMG_FLIP_VERTICAL, IMG_FLIP_BOTH] as $mode) {
    $c = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => 97, 'height' => 61]);
    imageflip($c, $mode);
    echo "flip $mode ", pixels($c), "\n";
}
foreach ([0, 90, 180, 270, -90, 450, 360] as $a) {
    $r = imagerotate($im, $a, 0);
    echo "rotate $a ", imagesx($r), 'x', imagesy($r), ' ', pixels($r), "\n";
}
// other angles: the size of the result (GD's bounding box) and the middle pixel, roughly. PHP's bundled GD sizes
// the box as ceil(max - floor(min)), a system libgd 2.3 as ceil(max - min): where the two differ (here -10 and
// 123.5) only check that the size is one of them
function rotated_sizes(int $w, int $h, float $a): array
{
    $c = cos($a * M_PI / 180);
    $s = sin($a * M_PI / 180);
    $xs = [0, $w * $c, $w * $c - $h * $s, -$h * $s];
    $ys = [0, $w * $s, $w * $s + $h * $c, $h * $c];
    return [
        (int)ceil(max($xs) - floor(min($xs))) . 'x' . (int)ceil(max($ys) - floor(min($ys))),
        (int)ceil(max($xs) - min($xs)) . 'x' . (int)ceil(max($ys) - min($ys)),
    ];
}
$sq = imagecreatetruecolor(100, 50);
imagefilledrectangle($sq, 0, 0, 99, 49, 0xff8000);
foreach ([10, -10, 30, 45, 123.5, -200] as $a) {
    $r = imagerotate($sq, $a, 0x0000ff);
    $mid = imagecolorsforindex($r, imagecolorat($r, intdiv(imagesx($r), 2), intdiv(imagesy($r), 2)));
    $corner = imagecolorat($r, 0, 0);
    $size = imagesx($r) . 'x' . imagesy($r);
    $sizes = rotated_sizes(100, 50, $a);
    if ($sizes[0] !== $sizes[1]) {
        $size = in_array($size, $sizes, true) ? 'a GD size' : "$size (not " . implode(' or ', $sizes) . ')';
    }
    echo "rotate $a $size middle ", $mid['red'] > 240 && abs($mid['green'] - 128) < 4 && $mid['blue'] < 8 ? 'orange' : 'other',
        ' corner ', $corner === 0x0000ff ? 'background' : 'other', "\n";
}

// imagescale: sizes (a negative side keeps the aspect ratio, by integer division), nearest neighbour exactly
$big = imagecreatetruecolor(1001, 751);
foreach ([[400, -1], [-1, 300], [10, 20], [1, -1], [2000, -1], [0, 5]] as [$w, $h]) {
    try {
        $s = imagescale($big, $w, $h);
        echo "scale $w,$h ", imagesx($s), 'x', imagesy($s), "\n";
    } catch (ValueError $e) {
        echo "scale $w,$h ", $e->getMessage(), "\n";
    }
}
echo 'scale nearest ', pixels(imagescale($im, 194, 122, IMG_NEAREST_NEIGHBOUR)), "\n";
// shrinking a two-color picture: the halves keep their colors, the seam is in between
$two = imagecreatetruecolor(400, 200);
imagefilledrectangle($two, 0, 0, 199, 199, 0xff0000);
imagefilledrectangle($two, 200, 0, 399, 199, 0x0000ff);
$s = imagescale($two, 100);
echo 'scale halves ', imagesx($s), 'x', imagesy($s), ' ', sprintf('%06x %06x', imagecolorat($s, 10, 25), imagecolorat($s, 90, 25)), "\n";
$s = imagescale($two, 800);
echo 'scale up ', imagesx($s), 'x', imagesy($s), ' ', sprintf('%06x %06x', imagecolorat($s, 10, 25), imagecolorat($s, 790, 25)), "\n";

// filters
foreach (['negate' => [IMG_FILTER_NEGATE], 'grayscale' => [IMG_FILTER_GRAYSCALE], 'brightness' => [IMG_FILTER_BRIGHTNESS, 40],
    'darker' => [IMG_FILTER_BRIGHTNESS, -70], 'contrast' => [IMG_FILTER_CONTRAST, -30], 'contrast2' => [IMG_FILTER_CONTRAST, 50]] as $name => $args) {
    $c = imagecrop($im, ['x' => 3, 'y' => 4, 'width' => 40, 'height' => 30]);
    var_dump(imagefilter($c, ...$args));
    echo "filter $name ", pixels($c), "\n";
    $c = imagecrop($im, ['x' => 3, 'y' => 4, 'width' => 40, 'height' => 30]);
    imagealphablending($c, false);
    imagefilter($c, ...$args);
    echo "  without blending ", pixels($c), "\n";
}
