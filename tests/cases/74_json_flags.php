<?php
// json_encode / json_decode: flags, error codes and messages, unicode escapes, invalid UTF-8, depth, big inputs
// (backslash escapes are spelled with \x5c so that the JSON text in this file is exactly what is decoded)
$u = "\x5cu";

function show($label, $v)
{
    echo $label, ': ', var_export($v, true), ' | ', json_last_error(), ' ', json_last_error_msg(), "\n";
}

// ---- encoding: strings
$strings = ["plain", "", "a\"b\x5cc/d", "\x00\x01\x1f\x7f\t\n\r\x08\x0c", "<a href='x'>&amp;</a>", "é ü ß", "日本語", "😀 𝄞",
    "\u{2028}x\u{2029}", "a\xffb", "\xe2\x82", "\xe2\x82x", "\xc0\x80", "\xed\xa0\x80", "\xf4\x90\x80\x80", "\xf0\x9f\x98",
    "\xf8\x88\x80\x80\x80", "\xe2\x28\xa1", "\xc3", str_repeat("abcdefgh", 9) . "\"" . str_repeat("é", 5) . "/end"];
$flagSets = [0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
    JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS, JSON_PARTIAL_OUTPUT_ON_ERROR];
foreach ($strings as $i => $s) {
    foreach ($flagSets as $f) {
        $r = json_encode($s, $f);
        echo "s$i/$f: ", $r === false ? 'false' : bin2hex($r), ' ', json_last_error(), "\n";
    }
}
// every single byte, alone and inside text
$all = '';
for ($c = 0; $c < 256; $c++) {
    $all .= chr($c);
    $r = json_encode('x' . chr($c) . 'y', JSON_INVALID_UTF8_SUBSTITUTE);
    echo $c, '=', $r, ' ';
}
echo "\n", json_encode($all, JSON_INVALID_UTF8_IGNORE), "\n";

// ---- encoding: numbers, arrays, objects
show('numbers', json_encode([0, -1, PHP_INT_MAX, PHP_INT_MIN, 1.0, -0.0, 0.1, 0.1 + 0.2, 1e15, 1e16, 1e22, 1e25, 1.5e-5, 3.0e-10, 100.0, 2 ** 53 + 1.0]));
show('zero fraction', json_encode([1.0, -0.0, 2.5, 1e25, 100.0], JSON_PRESERVE_ZERO_FRACTION));
show('nan', json_encode(NAN));
show('inf in array', json_encode([1, INF]));
show('inf partial', json_encode([1, -INF, 'x'], JSON_PARTIAL_OUTPUT_ON_ERROR));
show('numeric check', json_encode(['1', '1.5', 'abc', '1e3', ' 12', '12 ', '0x1A', '1e999', '-0', '.5', '5.', '1_000', ''], JSON_NUMERIC_CHECK));
show('numeric check + zero fraction', json_encode(['1.0', '5.', '7'], JSON_NUMERIC_CHECK | JSON_PRESERVE_ZERO_FRACTION));
show('numeric check keys', json_encode(['12' => '12', 'x' => '3.5'], JSON_NUMERIC_CHECK));
show('list', json_encode([1, 2, 3]));
show('not a list', json_encode([1 => 'a', 2 => 'b']));
show('holes', json_encode([0 => 'a', 2 => 'b']));
$a = [1, 2, 3];
unset($a[1]);
show('unset', json_encode($a));
unset($a[2]);
show('unset last', json_encode($a));
show('force object', json_encode([1, 2, [], [3]], JSON_FORCE_OBJECT));
show('nested', json_encode(['a' => ['b' => ['c' => [1, [2, [3]]]]], 'd' => [], 'e' => new stdClass]));
show('pretty', json_encode(['a' => [], 'b' => new stdClass, 'c' => [1, ['x' => 2, 'y' => [true, null]]], 'd' => 'é/'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
show('pretty empty', json_encode([], JSON_PRETTY_PRINT));
show('pretty scalar', json_encode(5, JSON_PRETTY_PRINT));
show('pretty force', json_encode([[1, 2], []], JSON_PRETTY_PRINT | JSON_FORCE_OBJECT));
show('int keys', json_encode([5 => 1, -3 => 2, 'k' => 3]));
show('bad key', json_encode(["k\xff" => 1, 'ok' => 2]));
show('bad key partial', json_encode(["k\xff" => 1, 'ok' => 2], JSON_PARTIAL_OUTPUT_ON_ERROR));
show('bad value partial', json_encode(['a' => "x\xff", 'b' => 1], JSON_PARTIAL_OUTPUT_ON_ERROR));
show('depth ok', json_encode([[1]], 0, 2));
show('depth', json_encode([[1]], 0, 1));
show('depth empty', json_encode([[]], 0, 1));
show('depth partial', json_encode([[1], 2], JSON_PARTIAL_OUTPUT_ON_ERROR, 1));
show('depth 0', json_encode([], 0, 0));
show('depth 0 scalar', json_encode('x', 0, 0));
show('nan before utf8', json_encode([NAN, "\xff"]));

class Pub { public $a = 1; protected $b = 2; private $c = 3; public $d; public ?int $typed; public $arr = ['x' => 'y']; }
class Ser implements JsonSerializable
{
    public function __construct(public $v) {}
    public function jsonSerialize(): mixed { return $this->v; }
}
class SerThis implements JsonSerializable
{
    public $q = 5;
    private $hidden = 6;
    public function jsonSerialize(): mixed { return $this; }
}
enum Suit: string { case Hearts = 'H'; case Spades = 'S'; }
enum Num: int { case One = 1; }
enum Pure { case A; }
show('object', json_encode(new Pub));
$o = new Pub;
$o->dyn = 'x';
$o->{'0'} = 'zero';
show('dynamic props', json_encode($o));
$s = new stdClass;
$s->{''} = 'empty';
$s->{'a b'} = [1];
show('stdClass', json_encode($s));
show('serializable', json_encode([new Ser(new Ser([1, 'x' => new Ser(null)])), new SerThis, new Ser('é')]));
show('enums', json_encode([Suit::Hearts, Num::One, 'k' => Suit::Spades]));
show('pure enum', json_encode([Pure::A]));
show('pure enum partial', json_encode([Pure::A, 1], JSON_PARTIAL_OUTPUT_ON_ERROR));
$r = new stdClass;
$r->self = $r;
show('recursion', json_encode($r));
show('recursion partial', json_encode($r, JSON_PARTIAL_OUTPUT_ON_ERROR));
$pair = new stdClass;
$pair->x = new stdClass;
show('shared, not recursive', json_encode([$pair->x, $pair->x, $pair]));
$res = fopen('php://memory', 'r');
show('resource', json_encode([$res]));
show('resource partial', json_encode([$res, 1], JSON_PARTIAL_OUTPUT_ON_ERROR));
show('closure', json_encode(['f' => fn () => 1]));
try {
    json_encode("\xff", JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    echo get_class($e), ': ', $e->getMessage(), ' ', $e->getCode(), "\n";
}
show('after throw (unchanged)', json_last_error());
json_decode('[');
json_encode(1, JSON_THROW_ON_ERROR);
show('throw flag keeps the old error', json_last_error());
show('throw + partial', json_encode(NAN, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));

// ---- decoding
$docs = ['"' . $u . 'd83d' . $u . 'de00 ' . $u . '00e9 ' . $u . '0041 ' . $u . '00FF"', '"' . $u . 'd83d"', '"' . $u . 'de00x"',
    '"' . $u . 'd800' . $u . '0041"', '"' . $u . '00G1"', '"' . $u . '0000"', '"a' . $u . '0000b"', '"' . $u . '20AC' . $u . '2028"',
    "\"\x5c/\x5cb\x5cf\x5cn\x5cr\x5ct\x5c\"\x5c\x5c\"", "\"\x5cx\"", "\"a\xffb\"", "\"\xe2\x82\"", "\"\xc0\x80\"", "\"\xed\xa0\x80\"",
    "\"\xf4\x90\x80\x80\"", "\"é😀\"", '"abc', "[\"a\x01\"]", "[1]\x00", "\x00", "\t\n\r [1]\r\n", '[1]   x', ' ', '[1,]', '[1 2]',
    '{"a" 1}', '{"a":}', '{,}', '[,1]', '{"a":1,}', 'true false', 'TRUE', 'nul', '01', '-', '1.', '.5', '1e', '1E+2', '-01', '[-]',
    '-0', '-0.0', '-0e0', '1E400', '-1e400', '0.1e-2', '12345.6789e-3', '0.30000000000000004', '1.7976931348623157e308',
    '2.2250738585072014e-308', '4.9e-324', '1e22', '1e23', '9007199254740993', '123456789012345678', '1234567890123456789',
    '9223372036854775807', '-9223372036854775808', '-9223372036854775809', '9223372036854775808', '123456789012345678901234567890',
    '0.000001234567890123456789', '1234567890123456789012.5', '[1.5, -2.25e2, 3E-2]', ' [ 1 , 2 ] ', '{"a":1,"a":2}', '{"":1}',
    '{"' . $u . '0000ab":1}', '{"0":1,"1":2,"-5":3,"05":4,"x":{"":2,"1":3}}', '[[],{},[[]],{"a":{}}]', '{"a' . $u . '00e9":"b"}',
    '[12345678901234567890]', '{"k":12345678901234567890}', '[1, "' . $u . 'd800"]', "[1 \"\xff\"]", '{"a":1 x', '{"' . $u . '0000a":1 x'];
foreach ($docs as $i => $d) {
    $r = json_decode($d);
    $e = json_last_error();
    echo "d$i ", bin2hex($d), ': ', var_export($r, true), " $e\n";
    $r = json_decode($d, true, 512, JSON_INVALID_UTF8_SUBSTITUTE | JSON_BIGINT_AS_STRING);
    $e = json_last_error();
    echo '  S: ', bin2hex(serialize($r)), " $e\n";
    $r = json_decode($d, true, 512, JSON_INVALID_UTF8_IGNORE);
    $e = json_last_error();
    echo '  I: ', bin2hex(serialize($r)), " $e ", json_last_error_msg(), "\n";
    echo '  V: ', var_export(json_validate($d), true), ' ', json_last_error(), "\n";
}
foreach (['1', '[]', '[1]', '[[]]', '[[1]]', '{}', '{"a":1}', '{"a":{}}', '[{"a":[]}]', '[[\xff]]'] as $d) {
    foreach ([1, 2, 3] as $depth) {
        $r = json_decode($d, true, $depth);
        echo json_last_error(), ' ';
    }
    echo "<- $d\n";
}
print_r(json_decode('{"a":{"b":[]}}', false, 512, JSON_OBJECT_AS_ARRAY));
var_dump(json_decode('{"a":{"b":[]}}', null, 512, JSON_OBJECT_AS_ARRAY));
print_r(json_decode('{"a":1}', 0));
var_dump(json_decode('{"a":1}', 'yes'));
print_r(json_decode('{"0":1,"x":{"":2,"1":3}}'));
print_r(json_decode('{"k":12345678901234567890}', false, 512, JSON_BIGINT_AS_STRING));
try {
    json_decode('[1]', false, 0);
} catch (ValueError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
try {
    json_decode('{', false, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    echo get_class($e), ': ', $e->getMessage(), ' ', $e->getCode(), "\n";
}
try {
    json_decode('', false, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    echo get_class($e), ': ', $e->getMessage(), ' ', $e->getCode(), "\n";
}
try {
    json_validate('[]', 512, JSON_BIGINT_AS_STRING);
} catch (ValueError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
show('validate empty', json_validate(''));
show('validate depth', json_validate('[[1]]', 2));
show('validate bad name', json_validate('{"' . $u . '0000a":1}'));

// ---- round trips of big and generated data
$big = [];
for ($i = 0; $i < 3000; $i++) {
    $big[] = ['id' => $i, 'name' => "user $i é", 'f' => $i / 7, 'neg' => -$i * 1000003, 'ok' => $i % 3 == 0, 'n' => null,
        'tags' => ['t' . ($i % 5), "q\"$i\x5c"], 'nested' => ['k' . ($i % 4) => [$i, (string)$i]]];
}
$j = json_encode($big);
echo strlen($j), ' ', crc32($j), "\n";
$back = json_decode($j, true);
var_dump($back === $big);
$obj = json_decode($j);
echo $obj[2999]->name, ' ', $obj[17]->tags[1], ' ', json_encode($obj[5]->nested), "\n";
echo crc32(json_encode($obj)), ' ', crc32(json_encode($big, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)), "\n";
$long = str_repeat("0123456789abcdef\"\x5c/\n", 20000) . str_repeat('é', 30000);
var_dump(json_decode(json_encode($long)) === $long, json_decode(json_encode($long, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === $long);
$floats = [];
mt_srand(7);
for ($i = 0; $i < 2000; $i++) {
    $floats[] = mt_rand() / mt_getrandmax() * (float)('1e' . mt_rand(-30, 30));
    $floats[] = mt_rand(-999999, 999999) / 100;
}
$fj = json_encode($floats);
echo crc32($fj), ' ', var_export(json_decode($fj) === $floats, true), "\n";
$deep = str_repeat('[', 600) . str_repeat(']', 600);
show('deep default', json_decode($deep));
show('deep enough', json_decode($deep, true, 601) !== null);
