<?php
// PHP 8.6: "<" and ">" endianness modifiers on pack()/unpack() integer and float codes

foreach (['s<', 's>', 'S<', 'S>', 'l<', 'l>', 'L>', 'q<', 'q>', 'Q>'] as $f) {
    echo str_pad($f, 3), bin2hex(pack($f, -2)), ' ', bin2hex(pack($f . '2', 258, 1)), ' ', json_encode(unpack($f . 'x', pack($f, -2))), "\n";
}
echo bin2hex(pack('f>', 1.5)), ' ', bin2hex(pack('f<', 1.5)), ' ', bin2hex(pack('d>', -0.25)), ' ', bin2hex(pack('d<', -0.25)), "\n";
var_dump(unpack('f>a/d<b', pack('f>', 1.5) . pack('d<', -0.25)));
var_dump(unpack('s<a/S>b/n*c', "\x01\x80\x01\x80\x00\x05\x00\x06"));
var_dump(unpack('S>2v/C', "\x00\x01\x00\x02\x09"));
var_dump(unpack('s1<x', "\x01\x00"));
foreach (['n<', 'N>', 'v>', 'V<', 'J<', 'P>', 'g>', 'G<', 'e>', 'E<', 'c<', 'C>', 'i<', 'I>', 'a>', 'H<', 'x<'] as $f) {
    foreach ([fn () => pack($f, 1), fn () => unpack($f . 'name', "\x01\x02\x03\x04\x05\x06\x07\x08")] as $call) {
        try {
            $call();
            echo "$f: no error\n";
        } catch (ValueError $e) {
            echo "$f: ", $e->getMessage(), "\n";
        }
    }
}
