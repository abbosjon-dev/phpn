<?php
// fopen() modes, php://input, unserialize() error offsets, include bookkeeping
set_error_handler(function ($no, $msg) { echo "[$no] $msg\n"; return true; });
$f = sys_get_temp_dir() . '/phpn_97_std_io_' . getmypid() . '.txt';
@unlink($f);
foreach (['x', 'x', 'c+', 'rt', 'a+t', 'w+b', 'Q'] as $m) {
    $h = fopen($f, $m);
    echo $m, ': ', $h === false ? 'false' : 'ok', "\n";
    if ($h) { fwrite($h, $m); fclose($h); }
}
echo file_get_contents($f), "\n";
unlink($f);
$in = fopen('php://input', 'r');
var_dump(fread($in, 10), fseek($in, -1, SEEK_SET));

foreach (['i:5x;', 'a:2:{i:0;i:1;}', 's:5:"ab";', 'O:1:"A":1:{s:1:"a";i:2;', 'i:+5;', 's:-1:"x";', 'b:2;',
          'd:.5;', 'd:1e3;', 'a:1:{N;i:1;}', 'O:8:"stdClass":1:{s:1:"a"}', 'x', '}', 'a:1:{i:0;i:1;', 'r:1;',
          'O:8:"stdClass":x:{}', 'a:2:{i:0;i:1;i:1;i:2', 'E:3:"A:B";'] as $t) {
    var_dump(unserialize($t));
}

// a plain include marks the file for include_once; get_included_files() lists each file once
include __DIR__ . '/inc/97_once.php';
include_once __DIR__ . '/inc/97_once.php';
include __DIR__ . '/inc/97_once.php';
echo implode(',', array_map('basename', get_included_files())), "\n";

// implode() reads the elements it was given when __toString() appends to the array
class AppendOnString implements Stringable {
    public function __toString(): string {
        global $grown;
        $grown[] = str_repeat('y', 32);
        return 'X';
    }
}
$grown = [new AppendOnString, 2, 3, 4];
echo 'implode: ', implode(',', $grown), ' count=', count($grown), "\n";

// Serializable classes with __serialize(): __serialize() wins
class LegacySer implements Serializable {
    public $x = 1;
    public function serialize() { return "abc"; }
    public function unserialize($data) { $this->x = $data; }
    public function __serialize(): array { return ['x' => $this->x]; }
    public function __unserialize(array $d): void { $this->x = $d['x']; }
}
class LegacyNull implements Serializable {
    public function serialize() { return null; }
    public function unserialize($data) {}
    public function __serialize(): array { return []; }
    public function __unserialize(array $d): void {}
}
echo serialize([new LegacySer, new LegacyNull]), "\n";
