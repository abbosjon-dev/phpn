<?php
// GD-compatible image functions (lib/gd.php, runtime/mod_gd.c): images, colors, pixels, drawing, alpha blending and
// the errors PHP's GD gives. Output is compared with PHP built with GD.

function px(GdImage $im, int $x, int $y): string
{
    return sprintf('%08x', imagecolorat($im, $x, $y));
}

$im = imagecreatetruecolor(20, 10);
var_dump($im, imagesx($im), imagesy($im), imageistruecolor($im), px($im, 0, 0));

// colors are packed integers on truecolor images
$red = imagecolorallocate($im, 255, 0, 0);
$half = imagecolorallocatealpha($im, 0, 0, 255, 64);
var_dump($red, $half, imagecolorsforindex($im, $half), imagecolorresolvealpha($im, 1, 2, 3, 4), imagecolorexact($im, 9, 8, 7));

// pixels, rectangles (corners in any order, clipped), lines, fills
imagesetpixel($im, 1, 1, $red);
imagesetpixel($im, 100, 100, $red); // outside: ignored
echo px($im, 1, 1), ' ', px($im, 2, 1), "\n";
imagefilledrectangle($im, 15, 8, 10, 2, 0x00ff00);
echo px($im, 10, 2), ' ', px($im, 15, 8), ' ', px($im, 16, 8), ' ', px($im, 9, 2), "\n";
imagefilledrectangle($im, -5, -5, 2, 0, 0xffffff);
echo px($im, 0, 0), ' ', px($im, 2, 0), ' ', px($im, 3, 0), "\n";
$l = imagecreatetruecolor(12, 8);
imageline($l, 0, 0, 11, 7, 0xffffff);
imageline($l, 0, 7, 11, 3, 0xff);
imagerectangle($l, 2, 1, 9, 6, 0xff0000);
for ($y = 0; $y < 8; $y++) {
    for ($x = 0; $x < 12; $x++) {
        $c = imagecolorat($l, $x, $y);
        echo $c === 0 ? '.' : ($c === 0xffffff ? 'w' : ($c === 0xff ? 'b' : ($c === 0xff0000 ? 'r' : '?')));
    }
    echo "\n";
}
imagefill($l, 5, 3, 0x123456);
imagefill($l, 0, 7, 0x00ff00);
echo px($l, 5, 3), ' ', px($l, 3, 2), ' ', px($l, 0, 6), ' ', px($l, 11, 0), "\n";

// alpha blending (on by default) and replacing
$t = imagecreatetruecolor(3, 1);
imagesetpixel($t, 0, 0, 0x40ff0000);
imagealphablending($t, false);
imagesetpixel($t, 1, 0, 0x40ff0000);
imagesetpixel($t, 2, 0, 0x7f000000);
imagealphablending($t, true);
imagesetpixel($t, 2, 0, 0x2000ff00);
echo px($t, 0, 0), ' ', px($t, 1, 0), ' ', px($t, 2, 0), "\n";
imagefilledrectangle($t, 0, 0, 2, 0, 0x50ffffff);
echo px($t, 0, 0), ' ', px($t, 1, 0), ' ', px($t, 2, 0), "\n";
var_dump(imagesavealpha($t, true), imagealphablending($t, false));

// transparent color
var_dump(imagecolortransparent($t), imagecolortransparent($t, 0x123456), imagecolortransparent($t));

// imagecreate(): the first color allocated is the background
$p = imagecreate(4, 4);
var_dump(imageistruecolor($p));
imagecolorallocate($p, 10, 20, 30);
imagecolorallocate($p, 200, 0, 0);
print_r(imagecolorsforindex($p, imagecolorat($p, 2, 2)));

// imagecopy: offsets, clipping and the source's transparent color
$src = imagecreatetruecolor(4, 4);
imagefilledrectangle($src, 0, 0, 3, 3, 0x336699);
imagesetpixel($src, 1, 1, 0xabcdef);
imagecolortransparent($src, 0xabcdef);
$dst = imagecreatetruecolor(5, 5);
imagefilledrectangle($dst, 0, 0, 4, 4, 0xffffff);
var_dump(imagecopy($dst, $src, 2, 2, 0, 0, 4, 4));
for ($y = 0; $y < 5; $y++) {
    for ($x = 0; $x < 5; $x++) {
        echo imagecolorat($dst, $x, $y) === 0xffffff ? 'w' : (imagecolorat($dst, $x, $y) === 0x336699 ? 's' : '?');
    }
    echo "\n";
}

// errors
foreach ([
    fn () => imagecreatetruecolor(0, 5),
    fn () => imagecreatetruecolor(5, -1),
    fn () => imagecolorallocate($im, 256, 0, 0),
    fn () => imagecolorallocate($im, 0, -1, 0),
    fn () => imagecolorallocatealpha($im, 0, 0, 0, 128),
    fn () => imageflip($im, 7),
    fn () => imagejpeg($im, null, 101),
    fn () => imagepng($im, null, 10),
    fn () => imagescale($im, -1, -1),
    fn () => imagecrop($im, ['x' => 0, 'y' => 0, 'height' => 3]),
    fn () => new GdImage(),
    fn () => clone $im,
] as $f) {
    try {
        $f();
        echo "no error\n";
    } catch (\Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
var_dump(@imagecolorat($im, 20, 0), @imagecolorat($im, -1, 3));
var_dump(@imagecreatefromstring('not an image'), @imagecreatefromstring(''));
var_dump(@imagecrop($im, ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 3]));
var_dump(extension_loaded('gd'), function_exists('imagecreatefromjpeg'));
var_dump(imagetypes() & (IMG_JPG | IMG_PNG | IMG_GIF), gd_info()['JPEG Support']);
// WebP and AVIF are optional in a GD build (phpn has neither, PHP linked against a system libgd usually has both),
// so only check that the ways of asking agree
foreach (['WebP' => IMG_WEBP, 'AVIF' => IMG_AVIF] as $name => $bit) {
    $has = function_exists('image' . strtolower($name));
    var_dump($has === (bool)(imagetypes() & $bit) && $has === gd_info()["$name Support"]
        && $has === function_exists('imagecreatefrom' . strtolower($name)));
}
var_dump(imagedestroy($l));
