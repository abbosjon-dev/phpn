<?php
// the mbstring ini settings: internal_encoding, mbstring.internal_encoding, mbstring.language,
// mbstring.substitute_character, mbstring.detect_order, mbstring.strict_detection
set_error_handler(function ($no, $msg) {
    echo "[$no] $msg\n";
    return true;
});

var_dump(mb_internal_encoding());
var_dump(ini_set('internal_encoding', 'ISO-8859-1'));
var_dump(mb_internal_encoding(), mb_strlen("\xc3\xb6"));
ini_set('mbstring.internal_encoding', 'UTF-8');
var_dump(mb_internal_encoding(), mb_strlen("\xc3\xb6"));
ini_set('internal_encoding', 'ISO-8859-2'); // no effect: mbstring.internal_encoding is set
var_dump(mb_internal_encoding());
ini_set('mbstring.internal_encoding', '');
var_dump(mb_internal_encoding());
mb_internal_encoding('UTF-8');
ini_set('internal_encoding', 'ISO-8859-3'); // no effect: mb_internal_encoding() was called
var_dump(mb_internal_encoding());
ini_set('internal_encoding', 'no-such-encoding');
var_dump(ini_get('internal_encoding'));
ini_set('internal_encoding', '');
mb_internal_encoding('UTF-8');

var_dump(mb_language());
var_dump(ini_set('mbstring.language', 'ja'), mb_language(), ini_get('mbstring.language'));
var_dump(ini_set('mbstring.language', 'Klingon'), mb_language(), ini_get('mbstring.language'));
mb_language('English');
var_dump(mb_language(), ini_get('mbstring.language'));
try {
    mb_language('Klingon');
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
mb_language('neutral');

var_dump(ini_set('mbstring.substitute_character', 'none'), mb_substitute_character());
var_dump(mb_convert_encoding("a\xffb", 'UTF-8', 'UTF-8'));
ini_set('mbstring.substitute_character', '0x2A');
var_dump(mb_substitute_character(), mb_convert_encoding("a\xffb", 'UTF-8', 'UTF-8'));
ini_set('mbstring.substitute_character', 'long');
var_dump(mb_substitute_character());
ini_set('mbstring.substitute_character', '63');

var_dump(ini_set('mbstring.detect_order', 'UTF-8, ISO-8859-1'), mb_detect_order());
var_dump(ini_set('mbstring.detect_order', 'UTF-8,bogus'), mb_detect_order(), ini_get('mbstring.detect_order'));
var_dump(ini_set('mbstring.detect_order', ','));
var_dump(mb_detect_encoding("caf\xe9"));
var_dump(ini_set('mbstring.detect_order', 'auto'), mb_detect_order());

var_dump(mb_convert_encoding("\xff", 'ASCII', ['UTF-8', 'UTF-16']) !== false);
ini_set('mbstring.strict_detection', '1');
var_dump(mb_convert_encoding("\xff", 'ASCII', ['UTF-8', 'UTF-16']));
var_dump(mb_convert_encoding(["S\xF6k", 'abc', 'k' => 'v'], 'UTF-8', 'UTF-8,UTF-16'));
var_dump(mb_trim("\u{3000}x\u{3000}", encoding: 'UTF-8'), mb_ltrim(characters: 'x', string: 'xxy'));

var_dump(ini_set('mbstring.encoding_translation', '1'));
var_dump(ini_get('mbstring.http_output_conv_mimetypes'));
var_dump(mb_parse_str("\x80=\xff&ok=1", $r), $r);
