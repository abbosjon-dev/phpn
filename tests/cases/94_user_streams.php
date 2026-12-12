<?php
// stream_wrapper_register(): a user wrapper over a global variable, directories, stat and the wrapper list
class VarStream
{
    public $context;
    private int $pos = 0;
    private string $name;
    public static array $vars = [];
    public static array $log = [];

    public function stream_open($path, $mode, $options, &$opened)
    {
        $this->name = parse_url($path, PHP_URL_HOST);
        if (str_contains($mode, 'w')) {
            self::$vars[$this->name] = '';
        } elseif (!isset(self::$vars[$this->name])) {
            return false;
        }
        if (str_contains($mode, 'a')) {
            $this->pos = strlen(self::$vars[$this->name]);
        }
        return true;
    }
    public function stream_read($count)
    {
        self::$log[] = "read $count";
        $r = substr(self::$vars[$this->name], $this->pos, $count);
        $this->pos += strlen($r);
        return $r;
    }
    public function stream_write($data)
    {
        $v = &self::$vars[$this->name];
        $v = substr($v, 0, $this->pos) . $data . substr($v, $this->pos + strlen($data));
        $this->pos += strlen($data);
        return strlen($data);
    }
    public function stream_tell() { return $this->pos; }
    public function stream_eof() { return $this->pos >= strlen(self::$vars[$this->name]); }
    public function stream_seek($offset, $whence)
    {
        $len = strlen(self::$vars[$this->name]);
        $p = match ($whence) { SEEK_SET => $offset, SEEK_CUR => $this->pos + $offset, SEEK_END => $len + $offset };
        if ($p < 0) {
            return false;
        }
        $this->pos = $p;
        return true;
    }
    public function stream_stat() { return ['size' => strlen(self::$vars[$this->name])]; }
    public function url_stat($path, $flags)
    {
        $n = parse_url($path, PHP_URL_HOST);
        return isset(self::$vars[$n]) ? ['mode' => 0100644, 'size' => strlen(self::$vars[$n])] : false;
    }
    public function unlink($path)
    {
        unset(self::$vars[parse_url($path, PHP_URL_HOST)]);
        return true;
    }
    private array $list = [];
    public function dir_opendir($path, $options)
    {
        $this->list = array_keys(self::$vars);
        return true;
    }
    public function dir_readdir() { return array_shift($this->list) ?? false; }
    public function dir_closedir() { return true; }
}

var_dump(stream_wrapper_register('var', 'VarStream'));
var_dump(in_array('var', stream_get_wrappers()));
var_dump(file_put_contents('var://one', "line 1\nline 2\nline 3\n"));
$f = fopen('var://one', 'r+');
var_dump(fgets($f), ftell($f), fread($f, 3), feof($f));
var_dump(fseek($f, 0, SEEK_END), ftell($f), fwrite($f, "line 4\n"));
rewind($f);
var_dump(stream_get_contents($f), feof($f));
var_dump(stream_get_meta_data($f)['wrapper_type']);
fclose($f);
var_dump(VarStream::$log);
var_dump(file('var://one', FILE_IGNORE_NEW_LINES));
file_put_contents('var://two', 'x');
file_put_contents('var://two', 'yz', FILE_APPEND);
var_dump(file_get_contents('var://two'));
var_dump(file_exists('var://two'), is_file('var://two'), filesize('var://one'), file_exists('var://none'));
var_dump(scandir('var://'));
$d = opendir('var://');
while (($e = readdir($d)) !== false) {
    echo "entry $e\n";
}
closedir($d);
var_dump(unlink('var://two'), file_exists('var://two'));
var_dump(@fopen('var://missing', 'r'));
var_dump(copy('var://one', 'var://three'), VarStream::$vars['three'] === VarStream::$vars['one']);
var_dump(stream_wrapper_register('var', 'VarStream'));
var_dump(stream_wrapper_unregister('var'), in_array('var', stream_get_wrappers()));
var_dump(@file_get_contents('var://one'));
try {
    stream_wrapper_register('bad', 'NoSuchClass');
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
