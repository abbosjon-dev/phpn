<?php
// Checks the app's own frames ("shot" files: desktop-NAME.png) of a tools/desktop-gallery-demo.txt run, so a
// window of the wrong size or a scripted tap that missed fails the screenshots workflow visibly:
//   - every frame has the size the app asked for: 400x760 logical pixels times the screen's scale;
//   - each page reached by a tap differs from the page before it in most of its pixels (a tap on a bottom tab that
//     missed leaves the same page with at most a caret or a hover changed).
//   php tools/check-desktop-shots.php DIR
// Uses GD when available; without it, only the sizes and "not byte-identical" are checked.
$dir = rtrim($argv[1] ?? '.', '/');
// [frame, the frame it must differ from]
$pairs = [
    ['desktop-inputs-light.png', 'desktop-basics-light.png'],
    ['desktop-inputs-focus-light.png', 'desktop-basics-light.png'],
    ['desktop-overlays-light.png', 'desktop-inputs-focus-light.png'],
    ['desktop-lists-light.png', 'desktop-overlays-light.png'],
    ['desktop-basics-dark.png', 'desktop-lists-light.png'],
    ['desktop-inputs-dark.png', 'desktop-basics-dark.png'],
];
$fail = 0;
$size = null;
foreach (array_unique(array_merge(...$pairs)) as $f) {
    $info = @getimagesize("$dir/$f");
    if (!$info) {
        echo "FAIL $f: missing or not an image\n";
        $fail++;
        continue;
    }
    [$w, $h] = $info;
    $size ??= [$w, $h];
    if ($w * 760 !== $h * 400 || [$w, $h] !== $size) {
        echo "FAIL $f: {$w}x{$h}, expected 400x760 times the scale (like the first frame: {$size[0]}x{$size[1]})\n";
        $fail++;
    }
}

/** share of differing pixels (0..1), or null without GD */
function differ(string $a, string $b): ?float
{
    if (!function_exists('imagecreatefrompng')) {
        return null;
    }
    $ia = imagecreatefrompng($a);
    $ib = imagecreatefrompng($b);
    $w = min(imagesx($ia), imagesx($ib));
    $h = min(imagesy($ia), imagesy($ib));
    $n = 0;
    for ($y = 0; $y < $h; $y += 2) {
        for ($x = 0; $x < $w; $x += 2) {
            if (imagecolorat($ia, $x, $y) !== imagecolorat($ib, $x, $y)) {
                $n++;
            }
        }
    }
    return $n / (intdiv($w + 1, 2) * intdiv($h + 1, 2));
}

foreach ($pairs as [$f, $before]) {
    if (!is_file("$dir/$f") || !is_file("$dir/$before")) {
        continue;
    }
    $d = differ("$dir/$f", "$dir/$before");
    if ($d === null) {
        $same = md5_file("$dir/$f") === md5_file("$dir/$before");
        echo ($same ? 'FAIL' : 'ok  '), " $f vs $before: ", $same ? 'identical' : 'different', "\n";
        $fail += $same ? 1 : 0;
        continue;
    }
    $ok = $d >= 0.08;
    printf("%s %s vs %s: %.1f%% of the pixels differ%s\n", $ok ? 'ok  ' : 'FAIL', $f, $before, $d * 100,
        $ok ? '' : ' (the tap did not reach its page?)');
    $fail += $ok ? 0 : 1;
}
exit($fail ? 1 : 0);
