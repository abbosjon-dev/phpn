<?php
// phpn: a GD-compatible subset (ext/gd) — create, decode (JPEG, PNG, GIF, BMP, TGA), resample, crop, scale, rotate,
// flip, draw rectangles, lines and fills, a few filters, encode (JPEG, PNG, GIF, BMP). The pixels and codecs are in
// C (runtime/mod_gd.c: stb_image, stb_image_write, a GIF writer); this file checks the arguments like PHP does.
// Module 'gd' in src/Driver.php (linked only when the program calls these functions). docs/language/image.md.
//
// Every image is truecolor inside: palette files (GIF, 8-bit PNG) give truecolor images, and imagecolorat() returns
// an RGB value where GD returns a palette index (also for imagecreate() images). No WebP or AVIF (as a PHP build
// whose GD lacks libwebp: imagewebp() and imagecreatefromwebp() do not exist).

final class GdImage
{
    /** @internal header + pixels, owned by runtime/mod_gd.c */
    public string $__d = '';
    /** @internal set while lib/gd.php makes an image */
    public static bool $__make = false;

    public function __construct()
    {
        if (!self::$__make) {
            throw new \Error('You cannot initialize a GdImage object except through helper functions');
        }
    }

    public function __clone()
    {
        throw new \Error('Trying to clone an uncloneable object of class GdImage');
    }

    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): array
    {
        throw new \Exception("Serialization of 'GdImage' is not allowed");
    }
}

/** @internal a GdImage around image data made by runtime/mod_gd.c */
function __gd_wrap(string $d): GdImage
{
    GdImage::$__make = true;
    try {
        $im = new GdImage();
    } finally {
        GdImage::$__make = false;
    }
    $im->__d = $d;
    return $im;
}

/** @internal */
function __gd_size(string $fn, int $width, int $height): void
{
    if ($width < 1 || $width > 2147483647) {
        throw new \ValueError("$fn(): Argument #1 (\$width) must be greater than 0");
    }
    if ($height < 1 || $height > 2147483647) {
        throw new \ValueError("$fn(): Argument #2 (\$height) must be greater than 0");
    }
    if ($width * $height > 0x3FFFFFF0) {
        __warn_caller("$fn(): Product of memory allocation multiplication would exceed INT_MAX, failing operation gracefully\n");
        throw new \Error("$fn(): image of {$width}x{$height} pixels is too large");
    }
}

function gd_info(): array
{
    return ['GD Version' => 'phpn (GD-compatible subset)', 'FreeType Support' => false, 'GIF Read Support' => true,
        'GIF Create Support' => true, 'JPEG Support' => true, 'PNG Support' => true, 'WBMP Support' => false,
        'XPM Support' => false, 'XBM Support' => false, 'WebP Support' => false, 'BMP Support' => true,
        'AVIF Support' => false, 'TGA Read Support' => true, 'JIS-mapped Japanese Font Support' => false];
}

function imagetypes(): int
{
    return IMG_GIF | IMG_JPG | IMG_PNG | IMG_BMP | IMG_TGA;
}

function imagecreatetruecolor(int $width, int $height): GdImage|false
{
    __gd_size('imagecreatetruecolor', $width, $height);
    return __gd_wrap(__gd_new($width, $height));
}

/**
 * A "palette" image: its pixels are truecolor in phpn, but as in GD the first color allocated becomes its background
 * and imageistruecolor() is false
 */
function imagecreate(int $width, int $height): GdImage|false
{
    __gd_size('imagecreate', $width, $height);
    $im = __gd_wrap(__gd_new($width, $height));
    __gd(1, $im, 8, true); // flag 8: made by imagecreate(); flag 16: a color was allocated
    return $im;
}

/** @internal imagecolorallocate() on an imagecreate() image: the first color fills it */
function __gd_first_color(GdImage $image, int $color): int
{
    $flags = __gd(0, $image)[2];
    if (($flags & 24) === 8) {
        __gd(1, $image, 16, true);
        __gd(1, $image, 1, false);
        __gd(5, $image, 0, 0, 0x7FFFFFFF, 0x7FFFFFFF, $color);
        __gd(1, $image, 1, (bool)($flags & 1));
    }
    return $color;
}

/** @internal the type of encoded image data by its first bytes */
function __gd_type(string $data): ?string
{
    return match (true) {
        str_starts_with($data, "\xFF\xD8\xFF") => 'JPEG',
        str_starts_with($data, "\x89PNG\r\n\x1a\n") => 'PNG',
        str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => 'GIF',
        str_starts_with($data, 'BM') => 'BMP',
        str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => 'WEBP',
        str_starts_with($data, "\0\0\1\0") || str_starts_with($data, "\0\0\2\0") => 'TGA',
        strlen($data) > 12 && substr($data, 4, 8) === 'ftypavif' => 'AVIF',
        default => null,
    };
}

function imagecreatefromstring(string $data): GdImage|false
{
    $type = __gd_type($data);
    if ($type === 'WEBP' || $type === 'AVIF') {
        __warn_caller("imagecreatefromstring(): No $type support in this PHP build");
        return false;
    }
    if ($type === null || $type === 'TGA') {
        __warn_caller('imagecreatefromstring(): Data is not in a recognized format');
        return false;
    }
    $d = __gd_decode($data);
    if ($d === false) {
        __warn_caller("imagecreatefromstring(): Passed data is not in \"$type\" format");
        __warn_caller("imagecreatefromstring(): Couldn't create GD Image Stream out of Data");
        return false;
    }
    return __gd_wrap($d);
}

/** @internal imagecreatefromjpeg() & co. */
function __gd_from_file(string $fn, string $type, string $filename): GdImage|false
{
    if (str_contains($filename, "\0")) {
        throw new \ValueError("$fn(): Argument #1 (\$filename) must not contain any null bytes");
    }
    $data = @file_get_contents($filename);
    if ($data === false) {
        __warn_caller("$fn($filename): Failed to open stream: No such file or directory");
        return false;
    }
    $actual = __gd_type($data);
    $d = $actual === $type || ($type === 'TGA' && $actual === null) ? __gd_decode($data) : false;
    if ($d === false) {
        __warn_caller("$fn(): \"$filename\" is not a valid $type file");
        return false;
    }
    return __gd_wrap($d);
}

function imagecreatefromjpeg(string $filename): GdImage|false
{
    return __gd_from_file('imagecreatefromjpeg', 'JPEG', $filename);
}

function imagecreatefrompng(string $filename): GdImage|false
{
    return __gd_from_file('imagecreatefrompng', 'PNG', $filename);
}

function imagecreatefromgif(string $filename): GdImage|false
{
    return __gd_from_file('imagecreatefromgif', 'GIF', $filename);
}

function imagecreatefrombmp(string $filename): GdImage|false
{
    return __gd_from_file('imagecreatefrombmp', 'BMP', $filename);
}

function imagecreatefromtga(string $filename): GdImage|false
{
    return __gd_from_file('imagecreatefromtga', 'TGA', $filename);
}

function imagesx(GdImage $image): int
{
    return __gd(0, $image)[0];
}

function imagesy(GdImage $image): int
{
    return __gd(0, $image)[1];
}

function imageistruecolor(GdImage $image): bool
{
    return !(__gd(0, $image)[2] & 8);
}

function imagepalettetotruecolor(GdImage $image): bool
{
    __gd(1, $image, 8, false);
    return true;
}

/** @internal */
function __gd_rgb(string $fn, int $red, int $green, int $blue, ?int $alpha = null): int
{
    foreach ([2 => ['red', $red], 3 => ['green', $green], 4 => ['blue', $blue]] as $i => [$name, $v]) {
        if ($v < 0 || $v > 255) {
            throw new \ValueError("$fn(): Argument #$i (\$$name) must be between 0 and 255 (inclusive)");
        }
    }
    if ($alpha !== null && ($alpha < 0 || $alpha > 127)) {
        throw new \ValueError("$fn(): Argument #5 (\$alpha) must be between 0 and 127 (inclusive)");
    }
    return ($alpha ?? 0) << 24 | $red << 16 | $green << 8 | $blue;
}

function imagecolorallocate(GdImage $image, int $red, int $green, int $blue): int|false
{
    return __gd_first_color($image, __gd_rgb('imagecolorallocate', $red, $green, $blue));
}

function imagecolorallocatealpha(GdImage $image, int $red, int $green, int $blue, int $alpha): int|false
{
    return __gd_first_color($image, __gd_rgb('imagecolorallocatealpha', $red, $green, $blue, $alpha));
}

function imagecolorresolve(GdImage $image, int $red, int $green, int $blue): int
{
    return __gd_rgb('imagecolorresolve', $red, $green, $blue);
}

function imagecolorresolvealpha(GdImage $image, int $red, int $green, int $blue, int $alpha): int
{
    return __gd_rgb('imagecolorresolvealpha', $red, $green, $blue, $alpha);
}

function imagecolorexact(GdImage $image, int $red, int $green, int $blue): int
{
    return __gd_rgb('imagecolorexact', $red, $green, $blue);
}

function imagecolorexactalpha(GdImage $image, int $red, int $green, int $blue, int $alpha): int
{
    return __gd_rgb('imagecolorexactalpha', $red, $green, $blue, $alpha);
}

function imagecolorclosest(GdImage $image, int $red, int $green, int $blue): int
{
    return __gd_rgb('imagecolorclosest', $red, $green, $blue);
}

function imagecolorclosestalpha(GdImage $image, int $red, int $green, int $blue, int $alpha): int
{
    return __gd_rgb('imagecolorclosestalpha', $red, $green, $blue, $alpha);
}

function imagecolordeallocate(GdImage $image, int $color): bool
{
    return true;
}

function imagecolorstotal(GdImage $image): int
{
    return 0;
}

function imagecolorsforindex(GdImage $image, int $color): array
{
    return ['red' => ($color >> 16) & 0xFF, 'green' => ($color >> 8) & 0xFF, 'blue' => $color & 0xFF, 'alpha' => ($color >> 24) & 0x7F];
}

function imagecolorat(GdImage $image, int $x, int $y): int|false
{
    $c = __gd(3, $image, $x, $y);
    if ($c === null) {
        trigger_error("imagecolorat(): $x,$y is out of bounds", E_USER_NOTICE);
        return false;
    }
    return $c;
}

function imagesetpixel(GdImage $image, int $x, int $y, int $color): bool
{
    return __gd(4, $image, $x, $y, $color);
}

function imagefilledrectangle(GdImage $image, int $x1, int $y1, int $x2, int $y2, int $color): bool
{
    return __gd(5, $image, $x1, $y1, $x2, $y2, $color);
}

function imagerectangle(GdImage $image, int $x1, int $y1, int $x2, int $y2, int $color): bool
{
    if ($x1 > $x2) {
        [$x1, $x2] = [$x2, $x1];
    }
    if ($y1 > $y2) {
        [$y1, $y2] = [$y2, $y1];
    }
    __gd(7, $image, $x1, $y1, $x2, $y1, $color);
    if ($y2 > $y1) {
        __gd(7, $image, $x1, $y2, $x2, $y2, $color);
    }
    if ($y2 - $y1 > 1) {
        __gd(7, $image, $x1, $y1 + 1, $x1, $y2 - 1, $color);
        if ($x2 > $x1) {
            __gd(7, $image, $x2, $y1 + 1, $x2, $y2 - 1, $color);
        }
    }
    return true;
}

function imageline(GdImage $image, int $x1, int $y1, int $x2, int $y2, int $color): bool
{
    return __gd(7, $image, $x1, $y1, $x2, $y2, $color);
}

function imagefill(GdImage $image, int $x, int $y, int $color): bool
{
    return __gd(6, $image, $x, $y, $color);
}

function imagecolortransparent(GdImage $image, ?int $color = null): int
{
    if ($color === null) {
        return __gd(0, $image)[3];
    }
    return __gd(2, $image, $color);
}

function imagealphablending(GdImage $image, bool $enable): bool
{
    return __gd(1, $image, 1, $enable);
}

function imagesavealpha(GdImage $image, bool $enable): bool
{
    return __gd(1, $image, 2, $enable);
}

/** recorded only: JPEG and PNG output are never interlaced / progressive */
function imageinterlace(GdImage $image, ?bool $enable = null): bool
{
    if ($enable !== null) {
        __gd(1, $image, 4, $enable);
    }
    return (bool)(__gd(0, $image)[2] & 4);
}

function imagecopy(GdImage $dst_image, GdImage $src_image, int $dst_x, int $dst_y, int $src_x, int $src_y, int $src_width, int $src_height): bool
{
    return __gd(8, $dst_image, $src_image, $dst_x, $dst_y, $src_x, $src_y, $src_width, $src_height);
}

function imagecopyresampled(GdImage $dst_image, GdImage $src_image, int $dst_x, int $dst_y, int $src_x, int $src_y,
    int $dst_width, int $dst_height, int $src_width, int $src_height): bool
{
    return __gd(9, $dst_image, $src_image, $dst_x, $dst_y, $src_x, $src_y, $dst_width, $dst_height, $src_width, $src_height);
}

function imagecopyresized(GdImage $dst_image, GdImage $src_image, int $dst_x, int $dst_y, int $src_x, int $src_y,
    int $dst_width, int $dst_height, int $src_width, int $src_height): bool
{
    return __gd(10, $dst_image, $src_image, $dst_x, $dst_y, $src_x, $src_y, $dst_width, $dst_height, $src_width, $src_height);
}

function imageflip(GdImage $image, int $mode): bool
{
    if ($mode < 1 || $mode > 3) {
        throw new \ValueError('imageflip(): Argument #2 ($mode) must be one of IMG_FLIP_VERTICAL, IMG_FLIP_HORIZONTAL, or IMG_FLIP_BOTH');
    }
    // IMG_FLIP_HORIZONTAL 1, IMG_FLIP_VERTICAL 2, IMG_FLIP_BOTH 3 — the same bits as runtime/mod_gd.c
    return __gd(11, $image, $mode);
}

/** counter-clockwise; multiples of 90 degrees are exact, other angles are sampled bilinearly */
function imagerotate(GdImage $image, float $angle, int $background_color, bool $ignore_transparent = false): GdImage|false
{
    return __gd_wrap(__gd(12, $image, $angle, $background_color));
}

function imagecrop(GdImage $image, array $rectangle): GdImage|false
{
    $r = [];
    foreach (['x', 'y', 'width', 'height'] as $k) {
        if (!isset($rectangle[$k])) {
            throw new \ValueError("imagecrop(): Argument #2 (\$rectangle) must have a \"$k\" key");
        }
        $r[$k] = (int)$rectangle[$k];
    }
    if ($r['width'] <= 0 || $r['height'] <= 0) {
        __warn_caller("imagecrop(): one parameter to a memory allocation multiplication is negative or zero, failing operation gracefully\n");
        return false;
    }
    return __gd_wrap(__gd(13, $image, $r['x'], $r['y'], $r['width'], $r['height']));
}

/**
 * A resized copy; a negative width or height keeps the aspect ratio (as PHP: integer division). Shrinking averages
 * the covered pixels (as imagecopyresampled()), enlarging is bilinear, IMG_NEAREST_NEIGHBOUR picks pixels.
 */
function imagescale(GdImage $image, int $width, int $height = -1, int $mode = IMG_BILINEAR_FIXED): GdImage|false
{
    if ($width < 0 && $height < 0) {
        throw new \ValueError('Argument #2 ($width) and argument #3 ($height) cannot be both negative');
    }
    [$sw, $sh] = __gd(0, $image);
    if ($height < 0) {
        $height = intdiv($width * $sh, $sw);
    }
    if ($width < 0) {
        $width = intdiv($height * $sw, $sh);
    }
    if ($width <= 0) {
        throw new \ValueError('imagescale(): Argument #2 ($width) must be between 1 and 2147483647');
    }
    if ($height <= 0) {
        throw new \ValueError('imagescale(): Argument #3 ($height) must be between 1 and 2147483647');
    }
    return __gd_wrap(__gd(14, $image, $width, $height, $mode));
}

/** IMG_FILTER_NEGATE, IMG_FILTER_GRAYSCALE, IMG_FILTER_BRIGHTNESS, IMG_FILTER_CONTRAST; other filters: false */
function imagefilter(GdImage $image, int $filter, mixed ...$args): bool
{
    if ($filter < 0 || $filter > 3) {
        if ($filter > 12) {
            throw new \ValueError('imagefilter(): Argument #2 ($filter) must be one of the IMG_FILTER_* constants');
        }
        __warn_caller('imagefilter(): this filter is not supported by phpn');
        return false;
    }
    return __gd(15, $image, $filter, (int)($args[0] ?? 0));
}

/** @internal writes encoded image data to $file (a path or a stream) or to the output */
function __gd_out(string $fn, string|false $bytes, $file): bool
{
    if ($bytes === false) {
        return false;
    }
    if ($file === null) {
        echo $bytes;
        return true;
    }
    if (is_resource($file)) {
        return fwrite($file, $bytes) === strlen($bytes);
    }
    if (!is_string($file)) {
        throw new \TypeError("$fn(): Argument #2 (\$file) must be a file name or a stream resource, " . get_debug_type($file) . ' given');
    }
    if (str_contains($file, "\0")) {
        throw new \ValueError("$fn(): Argument #2 (\$file) must not contain any null bytes");
    }
    if (@file_put_contents($file, $bytes) !== strlen($bytes)) {
        __warn_caller("$fn($file): Failed to open stream: Permission denied");
        return false;
    }
    return true;
}

/** baseline JPEG (4:2:0 below quality 91, 4:4:4 above), no metadata; quality -1 is 75 as in GD */
function imagejpeg(GdImage $image, $file = null, int $quality = -1): bool
{
    if ($quality < -1 || $quality > 100) {
        throw new \ValueError('imagejpeg(): Argument #3 ($quality) must be at between -1 and 100');
    }
    return __gd_out('imagejpeg', __gd_encode($image, IMAGETYPE_JPEG, $quality), $file);
}

/** 8-bit RGB, or RGBA after imagesavealpha($image, true); $quality: the zlib effort (0-9) */
function imagepng(GdImage $image, $file = null, int $quality = -1, int $filters = -1): bool
{
    if ($quality < -1 || $quality > 9) {
        throw new \ValueError('imagepng(): Argument #3 ($quality) must be between -1 and 9');
    }
    return __gd_out('imagepng', __gd_encode($image, IMAGETYPE_PNG, $quality), $file);
}

/** at most 256 colors (median cut); the imagecolortransparent() color becomes the transparent index */
function imagegif(GdImage $image, $file = null): bool
{
    return __gd_out('imagegif', __gd_encode($image, IMAGETYPE_GIF, 0), $file);
}

/** 24-bit, uncompressed */
function imagebmp(GdImage $image, $file = null, bool $compressed = true): bool
{
    return __gd_out('imagebmp', __gd_encode($image, IMAGETYPE_BMP, 0), $file);
}

/** no effect since PHP 8.0 (the memory goes with the object) */
function imagedestroy(GdImage $image): bool
{
    return true;
}
