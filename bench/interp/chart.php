<?php

declare(strict_types=1);

/**
 * Renders the eval() interpreter benchmark results (bench/interp/run.php --json) as docs/screenshots/interp-speed.png
 * (php-gd): one group of bars per program, time relative to PHP 8.3 without JIT (shorter = faster).
 *
 *   php bench/interp/run.php --bin OLD_BINS --json bench/interp/results.json
 *   php bench/interp/chart.php bench/interp/results.json [out.png]
 */

$in = $argv[1] ?? __DIR__ . '/results.json';
$png = $argv[2] ?? dirname(__DIR__, 2) . '/docs/screenshots/interp-speed.png';
$results = json_decode((string)file_get_contents($in), true);
if (!is_array($results) || !function_exists('imagecreatetruecolor')) {
    fwrite(STDERR, "usage: php bench/interp/chart.php results.json [out.png] (needs php-gd)\n");
    exit(1);
}

$engines = [];
foreach ($results as $r) {
    foreach (array_keys($r) as $e) {
        $engines[$e] = true;
    }
}
$engines = array_keys($engines);
$palette = ['php 8.3' => [0x77, 0x7B, 0xB4], 'php 8.6' => [0x4F, 0x5B, 0x93], 'phpn before' => [0xC4, 0xB5, 0xFD],
    'phpn' => [0x7C, 0x3A, 0xED]];
$labels = ['php 8.3' => 'PHP 8.3', 'php 8.6' => 'PHP 8.6', 'phpn before' => 'phpn, AST interpreter (before)',
    'phpn' => 'phpn, bytecode VM'];
$font = null;
foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/TTF/DejaVuSans.ttf',
    dirname(__DIR__, 2) . '/runtime/web/DejaVuSans.ttf'] as $f) {
    if (is_file($f) && function_exists('imagettftext')) {
        $font = $f;
        break;
    }
}

$barH = 14;
$gap = 3;
$groupGap = 18;
$left = 90;
$right = 70;
$top = 64;
$plotW = 640;
$groupH = count($engines) * ($barH + $gap) - $gap;
$H = $top + count($results) * ($groupH + $groupGap) + 64;
$W = $left + $plotW + $right;
$im = imagecreatetruecolor($W, $H);
imageantialias($im, true);
$white = imagecolorallocate($im, 255, 255, 255);
$ink = imagecolorallocate($im, 0x1F, 0x29, 0x37);
$muted = imagecolorallocate($im, 0x6B, 0x72, 0x80);
$grid = imagecolorallocate($im, 0xE5, 0xE7, 0xEB);
$axis = imagecolorallocate($im, 0x9C, 0xA3, 0xAF);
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

// linear scale of time relative to PHP 8.3
$max = 1.0;
foreach ($results as $r) {
    foreach ($r as $ms) {
        $max = max($max, $ms / $r['php 8.3']);
    }
}
$max = ceil($max);
$xOf = fn (float $rel) => $left + (int)round(min($rel, $max) / $max * $plotW);
$text($left, 22, 'eval() interpreter: CPU time relative to PHP 8.3 without JIT (shorter = faster)', $ink, 12);
$text($left, 42, 'bench/interp, x86-64 Linux, median of 5 runs, startup included', $muted, 9);
$plotBottom = $H - 52;
for ($t = 0; $t <= $max; $t++) {
    $x = $xOf((float)$t);
    imageline($im, $x, $top - 6, $x, $plotBottom, $t === 1 ? $axis : $grid);
    $text($x, $plotBottom + 16, $t . '×', $muted, 9, 'center');
}
$y = $top;
foreach ($results as $name => $r) {
    $text($left - 10, $y + intdiv($groupH, 2) + 5, $name, $ink, 10, 'right');
    foreach ($engines as $e) {
        if (isset($r[$e])) {
            $rel = $r[$e] / $r['php 8.3'];
            [$cr, $cg, $cb] = $palette[$e] ?? [0x99, 0x99, 0x99];
            imagefilledrectangle($im, $left, $y, max($left + 2, $xOf($rel)), $y + $barH - 1, imagecolorallocate($im, $cr, $cg, $cb));
            $text($xOf($rel) + 4, $y + $barH - 3, sprintf('%.0f ms', $r[$e]), $muted, 8);
        }
        $y += $barH + $gap;
    }
    $y += $groupGap - $gap;
}
$lx = $left;
$ly = $H - 18;
foreach ($engines as $e) {
    [$cr, $cg, $cb] = $palette[$e] ?? [0x99, 0x99, 0x99];
    imagefilledrectangle($im, $lx, $ly - 9, $lx + 11, $ly + 1, imagecolorallocate($im, $cr, $cg, $cb));
    $label = $labels[$e] ?? $e;
    $text($lx + 16, $ly, $label, $ink, 9);
    $lx += 34 + (int)(strlen($label) * 6.2);
}
@mkdir(dirname($png), 0777, true);
imagepng($im, $png);
echo "chart: $png\n";
