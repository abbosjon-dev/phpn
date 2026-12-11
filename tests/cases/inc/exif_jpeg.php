<?php
// Test helper: puts an EXIF APP1 segment (TIFF, little or big endian) with the given IFD0 entries into a JPEG.
// $tags: [tag => [type, value]] where type 2 ASCII (string), 3 SHORT (int), 4 LONG (int), 5 RATIONAL ([num, den]);
// $exif: entries of the Exif sub-IFD (tag 0x8769), same format.
function exif_jpeg(string $jpeg, array $tags, array $exif = [], bool $motorola = false): string
{
    $s = $motorola ? 'n' : 'v';
    $l = $motorola ? 'N' : 'V';
    $ifd = function (array $entries, int $offset, ?int $next = null) use ($s, $l): string {
        ksort($entries);
        $n = count($entries);
        $dataAt = $offset + 2 + $n * 12 + 4;
        $head = pack($s, $n);
        $data = '';
        foreach ($entries as $tag => [$type, $value]) {
            [$count, $bytes] = match ($type) {
                2 => [strlen($value) + 1, $value . "\0"],
                3 => [1, pack($s, $value) . "\0\0"],
                4 => [1, pack($l, $value)],
                5 => [1, pack($l, $value[0]) . pack($l, $value[1])],
            };
            $head .= pack($s, $tag) . pack($s, $type) . pack($l, $count);
            if (strlen($bytes) <= 4) {
                $head .= str_pad($bytes, 4, "\0");
            } else {
                $head .= pack($l, $dataAt + strlen($data));
                $data .= $bytes;
                if (strlen($data) % 2) {
                    $data .= "\0";
                }
            }
        }
        return $head . pack($l, $next ?? 0) . $data;
    };
    $tiff = ($motorola ? 'MM' : 'II') . pack($s, 42) . pack($l, 8);
    if ($exif) {
        // the sub-IFD's offset depends on IFD0's length: lay IFD0 out once to measure it
        $tags[0x8769] = [4, 0];
        $len = strlen($ifd($tags, 8));
        $tags[0x8769] = [4, 8 + $len];
        $tiff .= $ifd($tags, 8) . $ifd($exif, 8 + $len);
    } else {
        $tiff .= $ifd($tags, 8);
    }
    $app1 = "Exif\0\0" . $tiff;
    return "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
}
