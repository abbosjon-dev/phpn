<?php
// Encoding and decoding (lib/gd.php, runtime/mod_gd.c: stb_image, stb_image_write, a GIF writer): file signatures,
// sizes, lossless round trips through PNG, colors through JPEG and GIF within a tolerance (encoders differ from
// libjpeg / libgd), output to a file, a stream and the output buffer, and getimagesize() on the results.

function pixels(GdImage $im): string
{
    $s = '';
    for ($y = 0; $y < imagesy($im); $y++) {
        for ($x = 0; $x < imagesx($im); $x++) {
            $s .= pack('N', imagecolorat($im, $x, $y));
        }
    }
    return md5($s);
}

/** within $tol of the expected red, green, blue (alpha ignored); works for palette images too */
function near(GdImage $im, int $x, int $y, int $rgb, int $tol): string
{
    $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
    $ok = abs($c['red'] - ($rgb >> 16 & 255)) <= $tol && abs($c['green'] - ($rgb >> 8 & 255)) <= $tol && abs($c['blue'] - ($rgb & 255)) <= $tol;
    return $ok ? 'ok' : sprintf('off (%d,%d,%d)', $c['red'], $c['green'], $c['blue']);
}

function encode(string $fn, GdImage $im, mixed ...$args): string
{
    ob_start();
    $r = $fn($im, null, ...$args);
    $out = ob_get_clean();
    if ($r !== true) {
        echo "$fn failed\n";
    }
    return $out;
}

// four 16x16 blocks of solid color (JPEG keeps them almost exactly), an alpha gradient row
$colors = [0xd02020, 0x20a040, 0x2040c0, 0xf0e0a0];
$im = imagecreatetruecolor(32, 32);
foreach ($colors as $i => $c) {
    imagefilledrectangle($im, ($i % 2) * 16, intdiv($i, 2) * 16, ($i % 2) * 16 + 15, intdiv($i, 2) * 16 + 15, $c);
}
$alpha = imagecreatetruecolor(128, 4);
imagealphablending($alpha, false);
for ($x = 0; $x < 128; $x++) {
    for ($y = 0; $y < 4; $y++) {
        imagesetpixel($alpha, $x, $y, ($x % 128) << 24 | ($y * 60) << 16 | (255 - $x) << 8 | $x * 2);
    }
}

// PNG: lossless; alpha only with imagesavealpha()
$png = encode('imagepng', $im);
echo 'png ', bin2hex(substr($png, 0, 8)), ' ', bin2hex(substr($png, 12, 4)), ' color type ', ord($png[25]), "\n";
print_r(getimagesizefromstring($png));
$back = imagecreatefromstring($png);
echo 'png round trip ', pixels($back) === pixels($im) ? 'same' : 'different', ' ', imageistruecolor($back) ? 'truecolor' : 'palette', "\n";
foreach ([0, 9, -1] as $q) {
    echo "png level $q ", pixels(imagecreatefromstring(encode('imagepng', $im, $q))) === pixels($im) ? 'same' : 'different', "\n";
}
$p = encode('imagepng', $alpha);
echo 'png without alpha: color type ', ord($p[25]), ' ', pixels(imagecreatefromstring($p)), "\n";
imagesavealpha($alpha, true);
$p = encode('imagepng', $alpha);
echo 'png with alpha: color type ', ord($p[25]), ' ', pixels(imagecreatefromstring($p)), "\n";

// JPEG: quality, signature, colors close to the original
foreach ([-1, 30, 95] as $q) {
    $j = encode('imagejpeg', $im, $q);
    $d = imagecreatefromstring($j);
    $res = [];
    foreach ($colors as $i => $c) {
        $res[] = near($d, ($i % 2) * 16 + 8, intdiv($i, 2) * 16 + 8, $c, $q === 30 ? 24 : 10);
    }
    echo "jpeg $q ", bin2hex(substr($j, 0, 3)), ' ', imagesx($d), 'x', imagesy($d), ' ', implode(' ', $res), "\n";
}
echo 'jpeg quality matters ', strlen(encode('imagejpeg', $im, 10)) < strlen(encode('imagejpeg', $im, 100)) ? 'yes' : 'no', "\n";
print_r(getimagesizefromstring(encode('imagejpeg', $im)));

// GIF: up to 256 colors, exact here; the transparent color
$g = encode('imagegif', $im);
echo 'gif ', substr($g, 0, 6), ' ', bin2hex(substr($g, -1)), "\n";
$d = imagecreatefromstring($g);
$res = [];
foreach ($colors as $i => $c) {
    $res[] = near($d, ($i % 2) * 16 + 8, intdiv($i, 2) * 16 + 8, $c, 8);
}
echo 'gif ', imagesx($d), 'x', imagesy($d), ' ', implode(' ', $res), "\n";
$many = imagecreatetruecolor(64, 64); // 4096 colors: quantized
for ($y = 0; $y < 64; $y++) {
    for ($x = 0; $x < 64; $x++) {
        imagesetpixel($many, $x, $y, ($x * 4) << 16 | ($y * 4) << 8 | 128);
    }
}
$d = imagecreatefromstring(encode('imagegif', $many));
echo 'gif quantized ', near($d, 10, 10, 40 << 16 | 40 << 8 | 128, 24), ' ', near($d, 60, 50, 240 << 16 | 200 << 8 | 128, 24), "\n";
$t = imagecreatetruecolor(8, 8);
imagefilledrectangle($t, 0, 0, 7, 7, 0x00ff00);
imagefilledrectangle($t, 2, 2, 5, 5, 0xff00ff);
imagecolortransparent($t, 0x00ff00);
$d = imagecreatefromstring(encode('imagegif', $t));
$c = imagecolorsforindex($d, imagecolorat($d, 0, 0));
echo 'gif transparent ', $c['alpha'] === 127 || imagecolortransparent($d) === imagecolorat($d, 0, 0) ? 'yes' : 'no', ' ', near($d, 3, 3, 0xff00ff, 8), "\n";

// BMP
$b = encode('imagebmp', $im);
echo 'bmp ', substr($b, 0, 2), ' ', pixels(imagecreatefromstring($b)) === pixels($im) ? 'same' : 'different', "\n";

// files and streams
$dir = sys_get_temp_dir() . '/phpn-88-image-' . getmypid();
@mkdir($dir);
var_dump(imagepng($im, "$dir/a.png"), imagejpeg($im, "$dir/a.jpg", 90), imagegif($im, "$dir/a.gif"), imagebmp($im, "$dir/a.bmp"));
foreach (['png', 'jpg', 'gif', 'bmp'] as $ext) {
    $s = getimagesize("$dir/a.$ext");
    echo "$ext: $s[0]x$s[1] type $s[2] $s[mime] ", filesize("$dir/a.$ext") > 30 ? 'written' : 'empty', "\n";
}
echo 'from png ', pixels(imagecreatefrompng("$dir/a.png")) === pixels($im) ? 'same' : 'different', "\n";
echo 'from jpeg ', near(imagecreatefromjpeg("$dir/a.jpg"), 4, 4, $colors[0], 10), "\n";
echo 'from gif ', near(imagecreatefromgif("$dir/a.gif"), 20, 20, $colors[3], 8), "\n";
echo 'from bmp ', pixels(imagecreatefrombmp("$dir/a.bmp")) === pixels($im) ? 'same' : 'different', "\n";
$f = fopen("$dir/s.png", 'w');
var_dump(imagepng($im, $f));
fclose($f);
echo 'stream ', file_get_contents("$dir/s.png") === $png ? 'same bytes' : 'different', "\n";
var_dump(@imagecreatefrompng("$dir/a.jpg"), @imagecreatefromjpeg("$dir/missing.jpg"), @imagecreatefromgif("$dir/a.png"));
foreach (glob("$dir/*") as $f) {
    unlink($f);
}
rmdir($dir);

// what is not an image, or not supported
var_dump(@imagecreatefromstring("\x89PNG\r\n\x1a\n" . str_repeat("\0", 20)));
var_dump(@imagecreatefromstring('RIFF' . pack('V', 30) . 'WEBPVP8 ' . str_repeat("\0", 20)));
var_dump(@imagecreatefromstring("\xFF\xD8\xFF\xE0" . str_repeat('x', 40)));
