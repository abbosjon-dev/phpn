<?php
// phpn: getimagesize(), getimagesizefromstring(), image_type_to_mime_type(), image_type_to_extension(),
// exif_imagetype() and a minimal exif_read_data() (JPEG: IFD0, Exif, GPS tags, COM comments; TIFF headers are not read
// as images). Plain PHP: these read headers only and need no image library. Module 'imageinfo' in src/Driver.php;
// the pixel functions (imagecreatefromjpeg() ...) are lib/gd.php. docs/language/image.md.

/** @internal [type, width, height, extra keys] of an image from its first bytes; null when not recognized */
function __imginfo(string $d): ?array
{
    $n = strlen($d);
    if ($n >= 24 && str_starts_with($d, "\x89PNG\r\n\x1a\n") && substr($d, 12, 4) === 'IHDR') {
        $v = unpack('Nw/Nh', $d, 16);
        return [IMAGETYPE_PNG, $v['w'], $v['h'], ['bits' => ord($d[24])]];
    }
    if ($n >= 13 && (str_starts_with($d, 'GIF87a') || str_starts_with($d, 'GIF89a'))) {
        $v = unpack('vw/vh', $d, 6);
        return [IMAGETYPE_GIF, $v['w'], $v['h'], ['bits' => (ord($d[10]) & 7) + 1, 'channels' => 3]];
    }
    if ($n >= 4 && str_starts_with($d, "\xFF\xD8\xFF")) {
        $i = 2;
        while ($i + 4 <= $n) {
            if ($d[$i] !== "\xFF") {
                return null;
            }
            $m = ord($d[$i + 1]);
            if ($m === 0xFF) {
                $i++;
                continue;
            }
            if ($m === 0xD8 || $m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) {
                $i += 2;
                continue;
            }
            if ($m === 0xD9 || $m === 0xDA) {
                return null;
            }
            $len = unpack('n', $d, $i + 2)[1];
            if ($m >= 0xC0 && $m <= 0xCF && $m !== 0xC4 && $m !== 0xC8 && $m !== 0xCC) {
                if ($i + 10 > $n) {
                    return null;
                }
                $v = unpack('Cbits/nh/nw/Cch', $d, $i + 4);
                return [IMAGETYPE_JPEG, $v['w'], $v['h'], ['bits' => $v['bits'], 'channels' => $v['ch']]];
            }
            $i += 2 + $len;
        }
        return null;
    }
    if ($n >= 26 && str_starts_with($d, 'BM')) {
        $hs = unpack('V', $d, 14)[1];
        if ($hs === 12) {
            $v = unpack('vw/vh/vp/vbits', $d, 18);
        } else {
            $v = unpack('lw/lh/vp/vbits', $d, 18);
        }
        return [IMAGETYPE_BMP, abs($v['w']), abs($v['h']), ['bits' => $v['bits']]];
    }
    if ($n >= 30 && str_starts_with($d, 'RIFF') && substr($d, 8, 4) === 'WEBP') {
        $chunk = substr($d, 12, 4);
        if ($chunk === 'VP8 ' && substr($d, 23, 3) === "\x9D\x01\x2A") {
            $v = unpack('vw/vh', $d, 26);
            return [IMAGETYPE_WEBP, $v['w'] & 0x3FFF, $v['h'] & 0x3FFF, ['bits' => 8]];
        }
        if ($chunk === 'VP8L' && $d[20] === "\x2F") {
            $b = unpack('V', $d, 21)[1];
            return [IMAGETYPE_WEBP, ($b & 0x3FFF) + 1, (($b >> 14) & 0x3FFF) + 1, ['bits' => 8]];
        }
        if ($chunk === 'VP8X') {
            $w = ord($d[24]) | ord($d[25]) << 8 | ord($d[26]) << 16;
            $h = ord($d[27]) | ord($d[28]) << 8 | ord($d[29]) << 16;
            return [IMAGETYPE_WEBP, $w + 1, $h + 1, ['bits' => 8]];
        }
    }
    return null;
}

/** @internal the APPn segments of a JPEG ("APP0" => bytes ...), for getimagesize()'s $image_info */
function __imginfo_app(string $d): array
{
    $out = [];
    $n = strlen($d);
    $i = 2;
    while ($i + 4 <= $n && $d[$i] === "\xFF") {
        $m = ord($d[$i + 1]);
        if ($m === 0xDA || $m === 0xD9) {
            break;
        }
        $len = unpack('n', $d, $i + 2)[1];
        if ($m >= 0xE0 && $m <= 0xEF && !isset($out['APP' . ($m - 0xE0)])) {
            $out['APP' . ($m - 0xE0)] = substr($d, $i + 4, $len - 2);
        }
        $i += 2 + $len;
    }
    return $out;
}

/** @internal */
function __imginfo_result(?array $info): array|false
{
    if ($info === null) {
        return false;
    }
    [$type, $w, $h, $extra] = $info;
    return [0 => $w, 1 => $h, 2 => $type, 3 => "width=\"$w\" height=\"$h\""] + $extra
        + ['mime' => image_type_to_mime_type($type), 'width_unit' => 'px', 'height_unit' => 'px'];
}

function getimagesize(string $filename, &$image_info = null): array|false
{
    $d = @file_get_contents($filename, false, null, 0, 1 << 20);
    if ($d === false) {
        __warn_caller('getimagesize(' . $filename . '): Failed to open stream: No such file or directory');
        return false;
    }
    $info = __imginfo($d);
    $image_info = $info !== null && $info[0] === IMAGETYPE_JPEG ? __imginfo_app($d) : [];
    return __imginfo_result($info);
}

function getimagesizefromstring(string $string, &$image_info = null): array|false
{
    $info = __imginfo($string);
    $image_info = $info !== null && $info[0] === IMAGETYPE_JPEG ? __imginfo_app($string) : [];
    return __imginfo_result($info);
}

function image_type_to_mime_type(int $image_type): string
{
    return match ($image_type) {
        IMAGETYPE_GIF => 'image/gif', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_SWF, IMAGETYPE_SWC => 'application/x-shockwave-flash', IMAGETYPE_PSD => 'image/psd',
        IMAGETYPE_BMP => 'image/bmp', IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM => 'image/tiff',
        IMAGETYPE_IFF => 'image/iff', IMAGETYPE_WBMP => 'image/vnd.wap.wbmp', IMAGETYPE_JPC => 'application/octet-stream',
        IMAGETYPE_JP2 => 'image/jp2', IMAGETYPE_XBM => 'image/xbm', IMAGETYPE_ICO => 'image/vnd.microsoft.icon',
        IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_AVIF => 'image/avif', default => 'application/octet-stream',
    };
}

function image_type_to_extension(int $image_type, bool $include_dot = true): string|false
{
    $ext = match ($image_type) {
        IMAGETYPE_GIF => 'gif', IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_PNG => 'png', IMAGETYPE_SWF, IMAGETYPE_SWC => 'swf',
        IMAGETYPE_PSD => 'psd', IMAGETYPE_BMP => 'bmp', IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM => 'tiff',
        IMAGETYPE_JPC => 'jpc', IMAGETYPE_JP2 => 'jp2', IMAGETYPE_JPX => 'jpx', IMAGETYPE_JB2 => 'jb2',
        IMAGETYPE_IFF => 'iff', IMAGETYPE_WBMP => 'bmp', IMAGETYPE_XBM => 'xbm', IMAGETYPE_ICO => 'ico',
        IMAGETYPE_WEBP => 'webp', IMAGETYPE_AVIF => 'avif', default => null,
    };
    return $ext === null ? false : ($include_dot ? '.' : '') . $ext;
}

function exif_imagetype(string $filename): int|false
{
    $d = @file_get_contents($filename, false, null, 0, 1 << 16);
    if ($d === false) {
        __warn_caller('exif_imagetype(' . $filename . '): Failed to open stream: No such file or directory');
        return false;
    }
    return __imginfo($d)[0] ?? false;
}

/** @internal EXIF tag names by IFD: 0 IFD0, 1 Exif, 2 GPS */
function __exif_tags(): array
{
    return [
        0 => [0x100 => 'ImageWidth', 0x101 => 'ImageLength', 0x102 => 'BitsPerSample', 0x103 => 'Compression',
            0x106 => 'PhotometricInterpretation', 0x10E => 'ImageDescription', 0x10F => 'Make', 0x110 => 'Model',
            0x112 => 'Orientation', 0x115 => 'SamplesPerPixel', 0x11A => 'XResolution', 0x11B => 'YResolution',
            0x128 => 'ResolutionUnit', 0x131 => 'Software', 0x132 => 'DateTime', 0x13B => 'Artist', 0x13E => 'WhitePoint',
            0x13F => 'PrimaryChromaticities', 0x211 => 'YCbCrCoefficients', 0x213 => 'YCbCrPositioning',
            0x214 => 'ReferenceBlackWhite', 0x8298 => 'Copyright', 0x8769 => 'Exif_IFD_Pointer', 0x8825 => 'GPS_IFD_Pointer'],
        1 => [0x829A => 'ExposureTime', 0x829D => 'FNumber', 0x8822 => 'ExposureProgram', 0x8827 => 'ISOSpeedRatings',
            0x9000 => 'ExifVersion', 0x9003 => 'DateTimeOriginal', 0x9004 => 'DateTimeDigitized', 0x9010 => 'OffsetTime',
            0x9011 => 'OffsetTimeOriginal', 0x9012 => 'OffsetTimeDigitized', 0x9101 => 'ComponentsConfiguration',
            0x9201 => 'ShutterSpeedValue', 0x9202 => 'ApertureValue', 0x9203 => 'BrightnessValue', 0x9204 => 'ExposureBiasValue',
            0x9205 => 'MaxApertureValue', 0x9207 => 'MeteringMode', 0x9208 => 'LightSource', 0x9209 => 'Flash',
            0x920A => 'FocalLength', 0x9290 => 'SubSecTime', 0x9291 => 'SubSecTimeOriginal', 0x9292 => 'SubSecTimeDigitized',
            0xA000 => 'FlashPixVersion', 0xA001 => 'ColorSpace', 0xA002 => 'ExifImageWidth', 0xA003 => 'ExifImageLength',
            0xA217 => 'SensingMethod', 0xA401 => 'CustomRendered', 0xA402 => 'ExposureMode', 0xA403 => 'WhiteBalance',
            0xA404 => 'DigitalZoomRatio', 0xA405 => 'FocalLengthIn35mmFilm', 0xA406 => 'SceneCaptureType',
            0xA420 => 'ImageUniqueID', 0xA431 => 'BodySerialNumber', 0xA432 => 'LensSpecification', 0xA433 => 'LensMake',
            0xA434 => 'LensModel'],
        2 => [0 => 'GPSVersion', 1 => 'GPSLatitudeRef', 2 => 'GPSLatitude', 3 => 'GPSLongitudeRef', 4 => 'GPSLongitude',
            5 => 'GPSAltitudeRef', 6 => 'GPSAltitude', 7 => 'GPSTimeStamp', 0x12 => 'GPSMapDatum', 0x1D => 'GPSDateStamp'],
    ];
}

/** @internal the entries of one IFD of a TIFF block: [name => value], and the offsets of the sub-IFDs */
function __exif_ifd(string $t, int $off, bool $mm, int $kind, array &$sub): array
{
    $s = $mm ? 'n' : 'v';
    $l = $mm ? 'N' : 'V';
    $n = strlen($t);
    if ($off < 8 || $off + 2 > $n) {
        return [];
    }
    $count = unpack($s, $t, $off)[1];
    $out = [];
    for ($k = 0; $k < $count && $off + 2 + $k * 12 + 12 <= $n; $k++) {
        $e = $off + 2 + $k * 12;
        $tag = unpack($s, $t, $e)[1];
        $type = unpack($s, $t, $e + 2)[1];
        $cnt = unpack($l, $t, $e + 4)[1];
        $size = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1, 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8][$type] ?? 0;
        if ($size === 0 || $cnt > 65536) {
            continue;
        }
        $at = $size * $cnt <= 4 ? $e + 8 : unpack($l, $t, $e + 8)[1];
        if ($at + $size * $cnt > $n) {
            continue;
        }
        $vals = [];
        if ($type === 2) {
            $value = rtrim(substr($t, $at, $cnt), "\0");
        } elseif ($type === 7) {
            $value = substr($t, $at, $cnt);
        } else {
            for ($i = 0; $i < $cnt; $i++) {
                $p = $at + $i * $size;
                $vals[] = match ($type) {
                    1 => ord($t[$p]),
                    6 => unpack('c', $t, $p)[1],
                    3 => unpack($s, $t, $p)[1],
                    8 => (unpack($s, $t, $p)[1] + 0x8000) % 0x10000 - 0x8000,
                    4 => unpack($l, $t, $p)[1],
                    9 => (unpack($l, $t, $p)[1] + 0x80000000) % 0x100000000 - 0x80000000,
                    5 => unpack($l, $t, $p)[1] . '/' . unpack($l, $t, $p + 4)[1],
                    10 => ((unpack($l, $t, $p)[1] + 0x80000000) % 0x100000000 - 0x80000000) . '/'
                        . ((unpack($l, $t, $p + 4)[1] + 0x80000000) % 0x100000000 - 0x80000000),
                    11 => unpack($mm ? 'G' : 'g', $t, $p)[1],
                    12 => unpack($mm ? 'E' : 'e', $t, $p)[1],
                };
            }
            $value = $cnt === 1 ? $vals[0] : $vals;
        }
        $name = __exif_tags()[$kind][$tag] ?? sprintf('UndefinedTag:0x%04X', $tag);
        if ($kind === 0 && ($tag === 0x8769 || $tag === 0x8825) && is_int($value)) {
            $sub[$tag === 0x8769 ? 'EXIF' : 'GPS'] = $value;
        }
        $out[$name] = $value;
    }
    return $out;
}

/**
 * The EXIF data of a JPEG file: FILE, COMPUTED, IFD0, COMMENT, EXIF and GPS sections (flat, or one array each with
 * $as_arrays). Tags phpn has no name for are listed as "UndefinedTag:0x...."; thumbnails and maker notes are not read.
 */
function exif_read_data($file, ?string $required_sections = null, bool $as_arrays = false, bool $read_thumbnail = false): array|false
{
    $name = is_string($file) ? $file : 'stream';
    $d = is_resource($file) ? stream_get_contents($file) : @file_get_contents($file);
    if ($d === false) {
        __warn_caller('exif_read_data(' . basename($name) . '): Unable to open file');
        return false;
    }
    $info = __imginfo($d);
    if ($info === null || $info[0] !== IMAGETYPE_JPEG) {
        __warn_caller('exif_read_data(' . basename($name) . '): File not supported');
        return false;
    }
    $sec = ['IFD0' => [], 'COMMENT' => [], 'EXIF' => [], 'GPS' => []];
    $motorola = 0;
    $n = strlen($d);
    $i = 2;
    while ($i + 4 <= $n && $d[$i] === "\xFF") {
        $m = ord($d[$i + 1]);
        if ($m === 0xDA || $m === 0xD9) {
            break;
        }
        $len = unpack('n', $d, $i + 2)[1];
        $body = substr($d, $i + 4, $len - 2);
        if ($m === 0xFE) {
            $sec['COMMENT'][] = $body;
        } elseif ($m === 0xE1 && str_starts_with($body, "Exif\0\0") && strlen($body) >= 14 && $sec['IFD0'] === []) {
            $t = substr($body, 6);
            $mm = substr($t, 0, 2) === 'MM';
            $motorola = (int)$mm;
            $sub = [];
            $sec['IFD0'] = __exif_ifd($t, unpack($mm ? 'N' : 'V', $t, 4)[1], $mm, 0, $sub);
            $none = [];
            if (isset($sub['EXIF'])) {
                $sec['EXIF'] = __exif_ifd($t, $sub['EXIF'], $mm, 1, $none);
            }
            if (isset($sub['GPS'])) {
                $sec['GPS'] = __exif_ifd($t, $sub['GPS'], $mm, 2, $none);
            }
        }
        $i += 2 + $len;
    }
    $found = array_keys(array_filter($sec, fn ($s) => $s !== []));
    if ($required_sections !== null) {
        foreach (preg_split('/[\s,]+/', strtoupper($required_sections), -1, PREG_SPLIT_NO_EMPTY) as $want) {
            if (!in_array($want, $found, true) && !($want === 'ANY_TAG' && $sec['IFD0'] !== [])) {
                return false;
            }
        }
    }
    [, $w, $h, $extra] = $info;
    $result = [
        'FILE' => ['FileName' => basename($name), 'FileDateTime' => is_string($file) ? (int)@filemtime($file) : 0,
            'FileSize' => $n, 'FileType' => IMAGETYPE_JPEG, 'MimeType' => 'image/jpeg',
            'SectionsFound' => implode(', ', array_merge($sec['IFD0'] !== [] ? ['ANY_TAG'] : [], $found))],
        'COMPUTED' => ['html' => "width=\"$w\" height=\"$h\"", 'Height' => $h, 'Width' => $w,
            'IsColor' => (int)(($extra['channels'] ?? 3) >= 3)] + ($sec['IFD0'] !== [] ? ['ByteOrderMotorola' => $motorola] : []),
    ];
    foreach ($sec as $k => $s) {
        if ($s !== []) {
            $result[$k] = $s;
        }
    }
    if ($as_arrays) {
        return $result;
    }
    $flat = $result['FILE'] + ['COMPUTED' => $result['COMPUTED']];
    foreach (['IFD0', 'COMMENT', 'EXIF', 'GPS'] as $k) {
        if (!isset($result[$k])) {
            continue;
        }
        if ($k === 'COMMENT') {
            $flat['COMMENT'] = $result[$k];
        } else {
            $flat += $result[$k];
        }
    }
    return $flat;
}
