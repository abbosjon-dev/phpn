<?php

declare(strict_types=1);

/**
 * Draws docs/screenshots/size-speed.png (php-gd) from bench/size_speed.json: binary sizes before and after the size
 * work (left) and the eval() interpreter benchmarks before and after the speed work next to PHP 8.6 (right).
 * See docs/internals/performance.md, "Size and speed round".
 *
 *   php tools/size-speed-chart.php [bench/size_speed.json] [out.png]
 *
 * The JSON: {"size": {"program": [bytes before, bytes after], ...},
 *            "speed": {"program": {"phpn before": ms, "phpn": ms, "php 8.6": ms}, ...}}
 */

$root = dirname(__DIR__);
$in = $argv[1] ?? "$root/bench/size_speed.json";
$png = $argv[2] ?? "$root/docs/screenshots/size-speed.png";
$data = json_decode((string)file_get_contents($in), true);
if (!is_array($data) || !function_exists('imagecreatetruecolor')) {
    fwrite(STDERR, "usage: php tools/size-speed-chart.php [size_speed.json] [out.png] (needs php-gd)\n");
    exit(1);
}
$font = null;
foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/TTF/DejaVuSans.ttf',
    "$root/runtime/web/DejaVuSans.ttf"] as $f) {
    if (is_file($f) && function_exists('imagettftext')) {
        $font = $f;
        break;
    }
}

$W = 1100;
$barH = 14;
$gap = 3;
$groupGap = 16;
$top = 78;
$rows = max(count($data['size']), count($data['speed']));
$H = $top + $rows * (3 * ($barH + $gap) + $groupGap) + 60;
$im = imagecreatetruecolor($W, $H);
imageantialias($im, true);
$white = imagecolorallocate($im, 255, 255, 255);
$ink = imagecolorallocate($im, 0x1F, 0x29, 0x37);
$muted = imagecolorallocate($im, 0x6B, 0x72, 0x80);
$grid = imagecolorallocate($im, 0xE5, 0xE7, 0xEB);
$axis = imagecolorallocate($im, 0x9C, 0xA3, 0xAF);
$colors = [
    'before' => imagecolorallocate($im, 0xC4, 0xB5, 0xFD),
    'after' => imagecolorallocate($im, 0x7C, 0x3A, 0xED),
    'php' => imagecolorallocate($im, 0x4F, 0x5B, 0x93),
];
imagefilledrectangle($im, 0, 0, $W, $H, $white);
$text = function (int $x, int $y, string $s, int $color, float $size = 10, string $align = 'left') use ($im, $font) {
    if ($font === null) {
        $w = strlen($s) * imagefontwidth(3);
        $x = $align === 'right' ? $x - $w : ($align === 'center' ? $x - intdiv($w, 2) : $x);
        imagestring($im, 3, $x, $y - 11, $s, $color);
        return;
    }
    $b = imagettfbbox($size, 0, $font, $s);
    $w = $b[2] - $b[0];
    $x = $align === 'right' ? $x - $w : ($align === 'center' ? $x - intdiv($w, 2) : $x);
    imagettftext($im, $size, 0, $x, $y, $color, $font, $s);
};

/** one panel: groups of bars [[label, value, color key, value text], ...] on a linear scale from 0 to $max */
$panel = function (int $left, int $plotW, string $title, string $sub, array $groups, float $max, float $step,
    callable $tick) use ($im, $text, $ink, $muted, $grid, $axis, $colors, $barH, $gap, $groupGap, $top, $H) {
    $text($left, 24, $title, $ink, 12);
    $text($left, 44, $sub, $muted, 9);
    $plotBottom = $H - 48;
    $xOf = fn (float $v) => $left + (int)round(min($v, $max) / $max * $plotW);
    for ($t = 0.0; $t <= $max + 1e-9; $t += $step) {
        $x = $xOf($t);
        imageline($im, $x, $top - 6, $x, $plotBottom, $t == 0.0 ? $axis : $grid);
        $text($x, $plotBottom + 16, $tick($t), $muted, 9, 'center');
    }
    $y = $top;
    foreach ($groups as $name => $bars) {
        $gh = count($bars) * ($barH + $gap) - $gap;
        $text($left - 8, $y + intdiv($gh, 2) + 5, $name, $ink, 10, 'right');
        foreach ($bars as [$v, $c, $label]) {
            imagefilledrectangle($im, $left, $y, max($left + 2, $xOf($v)), $y + $barH - 1, $colors[$c]);
            $text($xOf($v) + 4, $y + $barH - 3, $label, $muted, 8);
            $y += $barH + $gap;
        }
        $y += $groupGap + (3 - count($bars)) * ($barH + $gap) - $gap;
    }
};

$size = [];
$maxKb = 0.0;
foreach ($data['size'] as $name => [$before, $after]) {
    $size[$name] = [[$before / 1024, 'before', sprintf('%.0f KB', $before / 1024)],
        [$after / 1024, 'after', sprintf('%.0f KB', $after / 1024)]];
    $maxKb = max($maxKb, $before / 1024);
}
$panel(130, 330, 'Binary size (smaller = better)', 'phpn build -O2, x86-64 Linux, stripped', $size,
    ceil($maxKb / 500) * 500, 500, fn (float $t) => sprintf('%.0f KB', $t));

$speed = [];
$maxRel = 1.0;
foreach ($data['speed'] as $name => $r) {
    $php = $r['php 8.6'];
    $speed[$name] = [[$r['phpn before'] / $php, 'before', sprintf('%.0f ms', $r['phpn before'])],
        [$r['phpn'] / $php, 'after', sprintf('%.0f ms', $r['phpn'])],
        [1.0, 'php', sprintf('%.0f ms', $php)]];
    $maxRel = max($maxRel, $r['phpn before'] / $php);
}
$panel(660, 340, 'eval() interpreter: CPU time vs PHP 8.6', 'bench/interp, min of 15 interleaved runs, shorter = faster', $speed,
    ceil($maxRel * 2) / 2, 0.5, fn (float $t) => sprintf('%.1f×', $t));

$lx = 130;
$ly = $H - 14;
foreach (['before' => 'phpn before', 'after' => 'phpn after', 'php' => 'PHP 8.6 (no JIT)'] as $c => $label) {
    imagefilledrectangle($im, $lx, $ly - 9, $lx + 11, $ly + 1, $colors[$c]);
    $text($lx + 16, $ly, $label, $ink, 9);
    $lx += 40 + (int)(strlen($label) * 6.2);
}
@mkdir(dirname($png), 0777, true);
imagepng($im, $png);
echo "chart: $png\n";
