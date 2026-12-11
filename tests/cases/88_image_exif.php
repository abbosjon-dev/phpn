<?php
// getimagesize(), getimagesizefromstring(), image_type_to_*(), exif_imagetype() and exif_read_data() (lib/imageinfo.php),
// and turning a photo upright from its EXIF Orientation with imagerotate() / imageflip().
require_once __DIR__ . '/inc/exif_jpeg.php';

/** a JPEG without COM segments (PHP's GD writes a "CREATOR: gd-jpeg" comment, phpn none) */
function strip_comments(string $jpeg): string
{
    $out = substr($jpeg, 0, 2);
    $i = 2;
    while ($i + 4 <= strlen($jpeg) && $jpeg[$i] === "\xFF" && $jpeg[$i + 1] !== "\xDA") {
        $len = unpack('n', $jpeg, $i + 2)[1];
        if ($jpeg[$i + 1] !== "\xFE") {
            $out .= substr($jpeg, $i, $len + 2);
        }
        $i += $len + 2;
    }
    return $out . substr($jpeg, $i);
}

// a 4x2 picture: red top-left corner, blue top-right, green bottom-left, white bottom-right
$im = imagecreatetruecolor(32, 16);
imagefilledrectangle($im, 0, 0, 15, 7, 0xff0000);
imagefilledrectangle($im, 16, 0, 31, 7, 0x0000ff);
imagefilledrectangle($im, 0, 8, 15, 15, 0x00ff00);
imagefilledrectangle($im, 16, 8, 31, 15, 0xffffff);
ob_start();
imagejpeg($im, null, 95);
$jpeg = strip_comments(ob_get_clean());

$dir = sys_get_temp_dir() . '/phpn-88-exif-' . getmypid();
@mkdir($dir);
$ifd0 = [0x10F => [2, 'phpn'], 0x110 => [2, 'Model X'], 0x11A => [5, [72, 1]], 0x128 => [3, 2], 0x131 => [2, 'test'],
    0x132 => [2, '2026:01:02 03:04:05'], 0xC4A5 => [4, 7]];
$exif = [0x9003 => [2, '2026:01:02 03:04:05'], 0xA002 => [4, 32], 0xA003 => [4, 16], 0x829A => [5, [1, 250]], 0x8827 => [3, 100]];
foreach ([false, true] as $mm) {
    file_put_contents("$dir/x.jpg", exif_jpeg($jpeg, $ifd0 + [0x112 => [3, 6]], $exif, $mm));
    $d = exif_read_data("$dir/x.jpg");
    unset($d['FileDateTime'], $d['FileSize']); // the size depends on the JPEG encoder
    var_dump($d);
}
$d = exif_read_data("$dir/x.jpg", 'IFD0', true);
var_dump(array_keys($d), $d['IFD0']['Orientation'], $d['EXIF']['ExposureTime']);
var_dump(exif_read_data("$dir/x.jpg", 'GPS'));
var_dump(exif_imagetype("$dir/x.jpg"));
var_dump(getimagesize("$dir/x.jpg", $info), array_keys($info), substr($info['APP1'], 0, 6) === "Exif\0\0");

// no EXIF at all
file_put_contents("$dir/plain.jpg", $jpeg);
$d = exif_read_data("$dir/plain.jpg");
unset($d['FileDateTime'], $d['FileSize']); // the size depends on the JPEG encoder
var_dump($d, isset($d['Orientation']));

// not a JPEG
imagepng($im, "$dir/x.png");
var_dump(@exif_read_data("$dir/x.png"), exif_imagetype("$dir/x.png"), @exif_imagetype("$dir/missing.png"));

// Orientation 1-8: what a gallery does with them
function upright(GdImage $im, int $orientation): GdImage
{
    if (in_array($orientation, [2, 4, 5, 7], true)) { // mirrored
        imageflip($im, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
    }
    return match ($orientation) {
        3 => imagerotate($im, 180, 0),
        6, 7 => imagerotate($im, -90, 0), // clockwise
        5, 8 => imagerotate($im, 90, 0),
        default => $im,
    };
}
function corners(GdImage $im): string
{
    $name = fn (int $x, int $y) => match (true) {
        ($c = imagecolorsforindex($im, imagecolorat($im, $x, $y))) && $c['red'] > 200 && $c['green'] > 200 => 'W',
        $c['red'] > 200 => 'R', $c['green'] > 200 => 'G', $c['blue'] > 200 => 'B', default => '?',
    };
    $w = imagesx($im) - 2;
    $h = imagesy($im) - 2;
    return $name(1, 1) . $name($w, 1) . $name(1, $h) . $name($w, $h) . ' ' . imagesx($im) . 'x' . imagesy($im);
}
for ($o = 1; $o <= 8; $o++) {
    file_put_contents("$dir/o.jpg", exif_jpeg($jpeg, [0x112 => [3, $o]]));
    $orientation = exif_read_data("$dir/o.jpg")['Orientation'] ?? 1;
    echo "orientation $orientation: ", corners(upright(imagecreatefromjpeg("$dir/o.jpg"), $orientation)), "\n";
}
foreach (glob("$dir/*") as $f) {
    unlink($f);
}
rmdir($dir);

// sizes from headers only: WebP (all three kinds), BMP, unknown data
$vp8l = 'RIFF' . pack('V', 30) . 'WEBPVP8L' . pack('V', 10) . "\x2F" . pack('V', 99 | (49 << 14) | (1 << 28)) . "\0\0\0\0\0";
$vp8 = 'RIFF' . pack('V', 30) . 'WEBPVP8 ' . pack('V', 10) . "\0\0\0\x9D\x01\x2A" . pack('v', 120) . pack('v', 80) . "\0\0\0\0";
$vp8x = 'RIFF' . pack('V', 30) . 'WEBPVP8X' . pack('V', 10) . "\x10\0\0\0" . "\x63\0\0" . "\x31\0\0" . "\0\0\0\0";
foreach ([$vp8l, $vp8, $vp8x] as $w) {
    print_r(getimagesizefromstring($w));
}
var_dump(getimagesizefromstring(str_repeat('not an image ', 4)));
foreach ([IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_BMP, IMAGETYPE_WEBP, IMAGETYPE_AVIF, IMAGETYPE_ICO, IMAGETYPE_TIFF_II, 999] as $t) {
    var_dump(image_type_to_mime_type($t), image_type_to_extension($t), image_type_to_extension($t, false));
}
