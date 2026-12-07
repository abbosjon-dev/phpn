<?php
// a data file: phpn compiles it in because a dynamic include's path pattern matches it
return [
    'hello' => 'Hello',
    'months' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October',
        'November', 'December'],
    'formats' => ['L' => 'MM/DD/YYYY', 'LL' => 'MMMM D, YYYY', 'n' => 12, 'f' => 1.5, 'neg' => -3, 'yes' => true, 'none' => null],
    'plural' => static fn (int $n): string => $n === 1 ? 'one' : 'other',
    'file' => basename(__FILE__),
];
