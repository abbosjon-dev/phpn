<?php

declare(strict_types=1);

namespace Blog;

/**
 * The default picture of link previews (og:image, twitter:image) for pages without an image of their own: a
 * 1200 x 630 PNG with the site's logo (the star of public/favicon.svg), drawn once per process with the GD functions
 * (phpn's image module, which draws no text: the preview shows the title next to the picture) and kept in memory.
 */
final class OgImage
{
    public const WIDTH = 1200;
    public const HEIGHT = 630;
    /** the star of public/favicon.svg (a 64 x 64 box) */
    private const STAR = [[32, 12], [37, 26], [52, 27], [40, 36], [44, 51], [32, 43], [20, 51], [24, 36], [12, 27], [27, 26]];

    private static ?string $png = null;

    public static function png(): string
    {
        return self::$png ??= self::draw();
    }

    private static function draw(): string
    {
        $img = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        $bg = imagecolorallocate($img, 0xfa, 0xf8, 0xf5);
        $soft = imagecolorallocate($img, 0xfd, 0xee, 0xe6);
        $line = imagecolorallocate($img, 0xe7, 0xe2, 0xda);
        $accent = imagecolorallocate($img, 0xc2, 0x41, 0x0c);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $bg);
        // ruled lines, like a notebook page, and a soft band behind the logo
        for ($y = 45; $y < self::HEIGHT - 30; $y += 45) {
            imagefilledrectangle($img, 0, $y, self::WIDTH - 1, $y + 1, $line);
        }
        imagefilledrectangle($img, 0, 180, self::WIDTH - 1, 450, $soft);
        imagefilledrectangle($img, 0, self::HEIGHT - 24, self::WIDTH - 1, self::HEIGHT - 1, $accent);
        // the logo: an accent square with the white star, 4.5 times the favicon
        $size = 288;
        $x0 = intdiv(self::WIDTH - $size, 2);
        $y0 = intdiv(self::HEIGHT - 24 - $size, 2);
        imagefilledrectangle($img, $x0, $y0, $x0 + $size - 1, $y0 + $size - 1, $accent);
        self::polygon($img, array_map(static fn (array $p): array => [$x0 + (int)round($p[0] * 4.5), $y0 + (int)round($p[1] * 4.5)], self::STAR), $white);
        ob_start();
        imagepng($img, null, 9);
        return (string)ob_get_clean();
    }

    /**
     * A filled polygon, drawn line by line (even-odd rule).
     * @param list<array{int, int}> $points
     */
    private static function polygon(\GdImage $img, array $points, int $color): void
    {
        $ys = array_column($points, 1);
        $n = count($points);
        for ($y = min($ys); $y <= max($ys); $y++) {
            $xs = [];
            for ($i = 0; $i < $n; $i++) {
                [$x1, $y1] = $points[$i];
                [$x2, $y2] = $points[($i + 1) % $n];
                if (($y1 <= $y && $y2 > $y) || ($y2 <= $y && $y1 > $y)) {
                    $xs[] = (int)round($x1 + ($y - $y1) * ($x2 - $x1) / ($y2 - $y1));
                }
            }
            sort($xs);
            for ($i = 0; $i + 1 < count($xs); $i += 2) {
                imageline($img, $xs[$i], $y, $xs[$i + 1], $y, $color);
            }
        }
    }
}
