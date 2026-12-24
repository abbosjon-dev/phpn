# Images (GD subset)

phpn has a built-in subset of PHP's GD extension: the functions that ordinary code uses to read photos, make
thumbnails, crop, rotate, draw simple shapes and write JPEG, PNG or GIF. The same code runs on phpn and on PHP built
with `ext/gd`. The image module is optional: it is linked only when the program calls an image function (or names
`GdImage`). It works on every target: Linux, macOS, Windows, Android and WebAssembly. There is nothing to install,
because the codecs are compiled in.

```php
$src = imagecreatefromjpeg('photo.jpg');
$exif = @exif_read_data('photo.jpg');
if (($exif['Orientation'] ?? 1) === 6) {
    $src = imagerotate($src, -90, 0);          // turn it upright (clockwise)
}
$thumb = imagescale($src, 400);                // 400 px wide, aspect ratio kept
imagejpeg($thumb, 'photo-400.jpg', 82);        // no EXIF in the result

$w = imagesx($src);
$h = imagesy($src);
$square = imagecreatetruecolor(200, 200);
$side = min($w, $h);
imagecopyresampled($square, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 200, 200, $side, $side);
header('Content-Type: image/png');
imagepng($square);                             // to the output (and output buffers)
```

## Functions

| Group | Functions |
|---|---|
| Create, read | `imagecreatetruecolor`, `imagecreate`, `imagecreatefromstring`, `imagecreatefromjpeg`, `imagecreatefrompng`, `imagecreatefromgif`, `imagecreatefrombmp`, `imagecreatefromtga` |
| Write | `imagejpeg` (quality -1 to 100, -1 is 75), `imagepng` (level -1 to 9), `imagegif`, `imagebmp`: to a file name, an open stream, or the output when the file is `null` |
| Size, info | `imagesx`, `imagesy`, `imageistruecolor`, `imagetypes`, `gd_info`, `getimagesize`, `getimagesizefromstring` (with `$image_info`: the JPEG APPn segments), `image_type_to_mime_type`, `image_type_to_extension`, `exif_imagetype` |
| Resize, transform | `imagecopyresampled`, `imagecopyresized`, `imagecopy`, `imagescale`, `imagecrop`, `imagerotate`, `imageflip`, `imagefilter` (`IMG_FILTER_NEGATE`, `GRAYSCALE`, `BRIGHTNESS`, `CONTRAST`) |
| Colors, pixels | `imagecolorallocate`, `imagecolorallocatealpha`, `imagecolorresolve(alpha)`, `imagecolorexact(alpha)`, `imagecolorclosest(alpha)`, `imagecolorsforindex`, `imagecolorat`, `imagesetpixel`, `imagecolortransparent`, `imagecolordeallocate` |
| Drawing | `imagefilledrectangle`, `imagerectangle`, `imageline`, `imagefill` (flood fill), `imagealphablending`, `imagesavealpha`, `imageinterlace` |
| Misc | `imagedestroy` (does nothing, as in PHP 8: the memory goes with the object), `imagepalettetotruecolor` |
| EXIF | `exif_read_data` (JPEG: the IFD0, Exif and GPS tags, comments; flat or with `$as_arrays`; `$required_sections`) |

The `IMG_*`, `IMG_FILTER_*`, `IMG_FLIP_*`, `PNG_*` and `IMAGETYPE_*` constants have PHP's values, and
`extension_loaded('gd')` is true. Errors follow PHP: `ValueError` for bad sizes, colors, qualities, crop rectangles
and flip modes, warnings for data that is not an image ("Data is not in a recognized format").

## Same results as PHP

- `imagecopyresampled()` is libgd's area-averaging resampler with its single-precision arithmetic. Results are
  identical to PHP's GD, pixel for pixel, on every target (the tests compare MD5 sums of the pixels).
  `imagecopyresized()`, `imagecopy()`, `imagecrop()`, `imageflip()`, `imagerotate()` by multiples of 90 degrees,
  the four filters, alpha blending (`gdAlphaBlend`) and PNG round trips are also identical. phpn computes without
  fused multiply-adds, as PHP's bundled GD and an x86-64 libgd do; a libgd compiled with them (clang's default on
  arm64, e.g. Homebrew's on macOS, which PHP there links against) rounds a few pixels of upscaling and of
  `IMG_FILTER_GRAYSCALE` differently.
- `imagerotate()` by other angles gives an image of the same size as PHP's bundled GD (its bounding box,
  `ceil(max - floor(min))`) with the background color outside. A PHP linked against a system libgd 2.3 sizes the
  box as `ceil(max - min)`, which can be one pixel smaller. The pixels are sampled bilinearly, so they can differ slightly from GD's.
- `imagescale()` gives GD's sizes: a negative side keeps the aspect ratio, using integer division. Shrinking averages
  the covered pixels (as `imagecopyresampled()`), which is sharper and cleaner than GD's default bilinear filter.
  Enlarging is bilinear. `IMG_NEAREST_NEIGHBOUR` picks pixels and matches GD exactly. The other modes are treated
  as the default.

## Differences and limitations

- **Codecs.** Reading uses [stb_image](https://github.com/nothings/stb): baseline and progressive JPEG (not CMYK or
  12-bit), PNG (all bit depths, read as 8 bits), the first frame of a GIF, BMP and TGA. Writing uses
  stb_image_write for baseline JPEG (4:2:0 below quality 91, 4:4:4 above), PNG (8-bit RGB, or RGBA after
  `imagesavealpha($im, true)`) and 24-bit BMP, plus phpn's own GIF writer (median-cut palette of up to 256 colors,
  no dithering). The bytes are not the same as libjpeg's, libpng's or libgd's, so file sizes and JPEG pixels differ a
  little from PHP's, as they do between two JPEG libraries. Nothing is copied into the output: no EXIF, ICC
  profile or comments.
- **No WebP and no AVIF.** libwebp is too large to bundle. As with a PHP build whose GD has no WebP,
  `imagewebp()` and `imagecreatefromwebp()` do not exist, `imagetypes()` has no `IMG_WEBP`, and
  `imagecreatefromstring()` of WebP data warns "No WEBP support in this PHP build". `getimagesize()` still reads
  WebP sizes from the headers.
- **Truecolor only.** Every image stores 32-bit pixels. `imagecreate()` images behave like GD's palette images in
  the common case: the first color allocated becomes the background and `imageistruecolor()` is false. However,
  `imagecolorat()` returns the RGB value (GD returns a palette index), and so do images read from GIF and 8-bit PNG
  files. `imagecolorsforindex(imagecolorat(...))` gives the same colors on both. `imagecolorstotal()` is 0.
- `imagebmp()` writes 24 bits without alpha (GD writes 32 bits for images with transparent pixels).
- No text or fonts (`imagettftext`, `imagestring`), no polygons, arcs or ellipses, no `imagecopymerge`, no
  `imagesetthickness`, brushes or styles, no `imageaffine`, and only the four filters listed. Calls to functions
  that do not exist fail at build time, as any undefined function does.
- `exif_read_data()` reads JPEG files only (not TIFF). It reads no thumbnails or maker notes, and `COMPUTED` has
  only `html`, `Width`, `Height`, `IsColor` and `ByteOrderMotorola`. Tags without a name in phpn's table appear as
  `UndefinedTag:0x....`.
- Memory: an image takes 4 bytes a pixel (a 24-megapixel photo is 96 MB while it is open), and it is freed with its
  `GdImage` object by the garbage collector. Check `getimagesize()` before opening very large uploads.

## Binary size

On Linux x86-64, a program that decodes, scales and writes JPEG, PNG and GIF is about 200 KB larger than the same
program without images. That covers the codecs, the pixel operations and the PHP part of the functions. The header
readers (`getimagesize()`, `image_type_to_*()`, `exif_read_data()`) are written in PHP and do not need the codecs. A
program that only uses them grows by about 90 KB, most of it `exif_read_data()`.

## Example

[examples/blog](https://github.com/abbosjon-dev/phpn/tree/main/examples/blog) makes 400 and 1200 pixel wide copies of
every uploaded JPEG and PNG. It turns them upright from the EXIF orientation, strips the metadata and serves them
through `srcset`: see `src/Uploads.php`.
