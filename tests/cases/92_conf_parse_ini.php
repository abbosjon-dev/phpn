<?php
// parse_ini_string(): a port of the Zend INI scanner and parser
$ini = <<<'INI'
; comment
[first]
one = 1
five = 5.5
animal = BIRD
path = "/usr/local/bin"
URL = "http://www.example.com/~username"
yes_val = yes
none_val = NoNe
null_val = null
quoted = "a \"b\" c"
expr = E_ALL & ~E_DEPRECATED
neg = -3
hex = 0x1A
[second]
phpversion[] = "5.0"
phpversion[] = "5.1"
urls[svn] = "http://svn.php.net"
urls[git] = "http://git.php.net"
raw = some raw value ; trailing
INI;
var_dump(parse_ini_string($ini));
var_dump(parse_ini_string($ini, true, INI_SCANNER_TYPED));
var_dump(parse_ini_string($ini, true, INI_SCANNER_RAW));
putenv('PHPN_INI_TEST=from-env');
var_dump(parse_ini_string("a = \${PHPN_INI_TEST}\nb = \${PHPN_INI_UNSET:-fallback}\nc = \"x\${PHPN_INI_TEST}y\""));
var_dump(parse_ini_string("a = 1\nb = (2\n"));
var_dump(parse_ini_string("[sec\nx=1"));
var_dump(parse_ini_string("a=1", false, 99));
var_dump(parse_ini_file(__DIR__ . '/no-such-file.ini'));
try { parse_ini_file(''); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
