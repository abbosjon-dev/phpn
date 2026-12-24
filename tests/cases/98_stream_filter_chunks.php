<?php
// read filters process the stream in 8 KB pieces (PHP's buckets), so memory stays bounded: a 3 MB file through two
// filters under a 2 MB memory_limit (php-src bug #78902); the user filter sees 8192-byte pieces, then the closing call
ini_set('memory_limit', '2M');
class counter extends php_user_filter
{
    public static array $calls = [];

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        $n = 0;
        while ($b = stream_bucket_make_writeable($in)) {
            $n += $b->datalen;
            $consumed += $b->datalen;
            $b->data = strtoupper($b->data);
            stream_bucket_append($out, $b);
        }
        self::$calls[] = $n . ($closing ? ' closing' : '');
        return PSFS_PASS_ON;
    }
}
stream_filter_register('counter', 'counter');
$name = tempnam(sys_get_temp_dir(), 'phpn98');
$fp = fopen($name, 'w');
for ($i = 0; $i < 3 * 1024; $i++) {
    fwrite($fp, str_repeat(chr(97 + $i % 26), 1023) . "\n");
}
fclose($fp);
$fp = fopen($name, 'r');
stream_filter_append($fp, 'counter');
stream_filter_append($fp, 'string.rot13');
$total = 0;
$crc = 0;
while (!feof($fp)) {
    $s = fread($fp, 100);
    $total += strlen($s);
    $crc = crc32($crc . $s);
}
fclose($fp);
echo $total, " ", $crc, "\n";
echo count(counter::$calls), " calls: ", implode(', ', array_unique(counter::$calls)), "\n";

// string.toupper alone, read 1 byte at a time (bug78902.phpt)
$fp = fopen($name, 'r');
stream_filter_append($fp, 'string.toupper');
$n = 0;
while (!feof($fp)) {
    $n += strlen(fread($fp, 1));
}
fclose($fp);
unlink($name);
var_dump($n);
