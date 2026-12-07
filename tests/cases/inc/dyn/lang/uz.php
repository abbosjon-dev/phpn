<?php
$suffix = '!';   // a variable of the including scope
return [
    'hello' => 'Salom' . $suffix,
    'months' => ['yanvar', 'fevral', 'mart', 'aprel', 'may', 'iyun', 'iyul', 'avgust', 'sentabr', 'oktabr', 'noyabr', 'dekabr'],
    'plural' => static fn (int $n): string => 'ta',
    'file' => basename(__FILE__),
];
