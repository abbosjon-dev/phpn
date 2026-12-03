<?php
parse_str('a=1&b[]=2&b[]=3&c[x][y]=z&d+e=f%20g&bo%27sh=', $r);
var_dump($r);
var_dump(parse_url('https://ali:pw@example.com:8080/yo/l?q=1&x=2#bolim'));
var_dump(parse_url('/faqat/yol?a=b'), parse_url('http://h.uz', PHP_URL_HOST), parse_url('//h.uz/p'));
var_dump(rawurlencode('a b+c~'), rawurldecode('a%20b+c'));
