<?php
parse_str('a=1&b[]=2&b[]=3&c[x][y]=z&d+e=f%20g&it%27s=', $r);
var_dump($r);
var_dump(parse_url('https://ali:pw@example.com:8080/pa/th?q=1&x=2#section'));
var_dump(parse_url('/only/path?a=b'), parse_url('http://h.uz', PHP_URL_HOST), parse_url('//h.uz/p'));
var_dump(rawurlencode('a b+c~'), rawurldecode('a%20b+c'));
