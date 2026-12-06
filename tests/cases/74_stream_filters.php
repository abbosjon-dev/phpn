<?php
// stream_filter_register/append/prepend/remove, php_user_filter, built-in string.* / convert.* filters

class Strtoupper_filter extends php_user_filter
{
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $bucket->data = strtoupper($bucket->data);
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}

class Wrap_filter extends php_user_filter
{
    private string $buf = '';

    public function onCreate(): bool
    {
        echo "create {$this->filtername} ", json_encode($this->params), "\n";
        return true;
    }

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $this->buf .= $bucket->data;
            $consumed += $bucket->datalen;
        }
        if ($closing) {
            stream_bucket_append($out, stream_bucket_new($this->stream, '[' . $this->buf . ']'));
            return PSFS_PASS_ON;
        }
        return PSFS_FEED_ME;
    }

    public function onClose(): void
    {
        if ($this->filtername === "wrap.y") {
            echo "close {$this->filtername}\n";
        }
    }
}

var_dump(stream_filter_register('strtoupper', 'Strtoupper_filter'));
var_dump(stream_filter_register('strtoupper', 'Strtoupper_filter'));
var_dump(stream_filter_register('wrap.*', 'Wrap_filter'));
var_dump(in_array('strtoupper', stream_get_filters(), true));

$fp = fopen('php://memory', 'w+');
$f = stream_filter_append($fp, 'strtoupper', STREAM_FILTER_WRITE);
var_dump(is_resource($f), get_resource_type($f));
fwrite($fp, "Line1\n");
fwrite($fp, "Word - 2\n");
stream_filter_remove($f);
fwrite($fp, "Easy As 123\n");
rewind($fp);
echo stream_get_contents($fp);

// read filters
$fp = fopen('php://temp', 'w+');
fwrite($fp, "hello world\nsecond line\n");
rewind($fp);
stream_filter_append($fp, 'string.toupper', STREAM_FILTER_READ);
echo fgets($fp);
echo fread($fp, 100);
fclose($fp);

$fp = fopen('php://temp', 'w+');
fwrite($fp, "abc");
rewind($fp);
stream_filter_append($fp, 'string.rot13', STREAM_FILTER_READ);
stream_filter_append($fp, 'wrap.x', STREAM_FILTER_READ, ['k' => 1]);
echo stream_get_contents($fp), "\n";

// write chain with a buffering filter, flushed on fclose
$file = sys_get_temp_dir() . '/phpn_sf_' . getmypid() . '.txt';
$fp = fopen($file, 'w');
stream_filter_append($fp, 'wrap.y');
stream_filter_prepend($fp, 'string.tolower');
fwrite($fp, 'ABC');
fwrite($fp, 'DEF');
fclose($fp);
echo file_get_contents($file), "\n";
$fp = fopen($file, 'w');
stream_filter_append($fp, 'convert.base64-encode');
fwrite($fp, 'Hello, ');
fwrite($fp, 'world!');
fclose($fp);
echo file_get_contents($file), "\n";
$fp = fopen($file, 'r');
stream_filter_append($fp, 'convert.base64-decode');
echo fgets($fp), "\n";
fclose($fp);
unlink($file);
var_dump(@stream_filter_append(fopen('php://memory', 'r'), 'nope.filter'));

$f = fopen('php://memory', 'w+');
$g = fopen('php://memory', 'w+');
var_dump((int)$f !== (int)$g, is_int((int)$f), get_resource_id($f) === (int)$f);

$fp = fopen('php://temp', 'r+');
var_dump(stream_get_meta_data($fp));
$fp = fopen('php://memory', 'r');
var_dump(stream_get_meta_data($fp)['stream_type']);
$f = sys_get_temp_dir() . '/phpn_meta_' . getmypid();
file_put_contents($f, 'x');
$fp = fopen($f, 'r');
$m = stream_get_meta_data($fp);
var_dump($m['mode'], $m['wrapper_type'], $m['uri'] === $f, $m['seekable']);
fread($fp, 10);
var_dump(stream_get_meta_data($fp)['eof']);
fclose($fp);
unlink($f);

$f = fopen("php://memory", "w+");
fwrite($f, "abc");
rewind($f);
fread($f, 100);
var_dump(feof($f));
rewind($f);
fread($f, 3);
var_dump(feof($f));
rewind($f);
fgets($f);
var_dump(feof($f));
fwrite($f, "x\ny\n");
rewind($f);
fgets($f);
fgets($f);
var_dump(feof($f));
var_dump(fgets($f), feof($f));
$g = fopen("php://temp", "w+");
fwrite($g, "q\n");
rewind($g);
fgets($g);
var_dump(feof($g));
rewind($g);
stream_get_contents($g);
var_dump(feof($g));
